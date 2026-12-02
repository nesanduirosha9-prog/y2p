<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use app\core\Uuid;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use PDO;

// AcademicYearImport: sets up a NEW academic year's semesters, as drafts,
// from the Academic Calendar page ("New academic year", Phase 9 step 1b).
// Two ways in:
//
//   copy   last year's pattern a year on: every week of the year before
//          (teaching, breaks, study leave, exams, evaluation, with their
//          names) from a new start Monday. Holidays are not copied: Poya
//          days and most other holidays move every year.
//   paste  the issued calendar's rows, one per line: from, to, what.
//          "27.04.2026  14.06.2026  Semester I - Teaching (7 weeks)" or
//          "2026-06-15, 2026-06-21, Mid Semester Break" or a one-day row
//          "29 Jun 2026  Poson Full Moon Poya" (a holiday). What a row is
//          comes from its words; which semester from "Semester I/II",
//          "1st/2nd semester", a line naming only the semester, or, when no
//          line names one, the order (teaching again after the exams is
//          Semester 2).
//
//   plan()  the body -> what would be saved (each semester's weeks and
//           holidays, its figures, whether it is new or replaces a draft),
//           with notes and a token; nothing is saved.
//   save()  the same plan, saved in one transaction if it still matches
//           the token: a new term per semester (status draft), or the
//           draft's start and calendar replaced. A semester that is waiting
//           for approval, published or archived is never touched.
//   defaults()  what the page's form starts with: the year after the
//           current one, copied from the current one, starting the Monday
//           after it ends.
//
// A calendar here is CalendarWriter's: ['start' => Monday,
// 'weeks' => [['kind', 'name'], …], 'holidays' => ['YYYY-MM-DD' => name]].
class AcademicYearImport
{
    public const MODES = ['copy', 'paste'];
    private const MAX_TEXT = 20000;
    private const NAME_MAX = 80;
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
                            'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /**
     * The form's starting values:
     *   year    '2026/27'  the year after the current term's (or the newest term's)
     *   source  '2025/26'  the year copied from
     *   start   the Monday after the source year's last week
     *   years   every academic year that has a term, newest first (the copy picker)
     * All null when there is no term at all (then only paste can be used).
     */
    public static function defaults(): array
    {
        $terms = TermModel::all(true);
        $years = array_values(array_unique(array_column($terms, 'academic_year')));
        rsort($years);
        $base = TermModel::current() ?? ($terms[0] ?? null);
        if ($base === null) {
            return ['year' => null, 'source' => null, 'start' => null, 'years' => []];
        }
        $source = $base['academic_year'];
        return ['year' => self::nextYear($source), 'source' => $source,
                'start' => self::mondayAfter(self::yearTerms($source)), 'years' => $years];
    }

    /**
     * What saving the body would do, without saving:
     *   year, mode, source (copy)
     *   semesters  [{semester, label, start, last_day, weeks: [{from, to, kind, name, number}],
     *                periods: [{from, to, kind, name, weeks}], holidays: [{date, name}],
     *                teaching_weeks, teaching_end, term_end,
     *                action: 'create' | 'replace', replaces: null | term id}]
     *   notes      things worth knowing (holidays not copied, a gap read as a break …)
     *   token      what save() checks
     * @throws InvalidArgumentException the body is wrong (400), with the reason
     * @throws DomainException a semester of that year can't be replaced (409)
     */
    public function plan(array $body): array
    {
        $year = self::str($body, 'year');
        if (!self::validYear($year)) {
            throw new InvalidArgumentException('Give the academic year as 2026/27 (the second year is the next one).');
        }
        $mode = self::str($body, 'mode');
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Choose how to set up the year: copy last year, or paste the calendar.');
        }

        $notes = [];
        $source = null;
        if ($mode === 'copy') {
            [$cals, $source, $notes] = $this->fromCopy($year, self::str($body, 'source'), self::str($body, 'start'));
        } else {
            [$cals, $notes] = $this->fromPaste(is_string($body['text'] ?? null) ? $body['text'] : '');
        }

        // The year's terms as they are now: a draft may be replaced, nothing else.
        $existing = [];
        foreach (TermModel::all(true) as $t) {
            if ($t['academic_year'] === $year) {
                $existing[(int) $t['semester']] = $t;
            }
        }
        $semesters = [];
        foreach ($cals as $sem => $cal) {
            $old = $existing[$sem] ?? null;
            if ($old !== null && $old['status'] !== 'draft') {
                $state = $old['status'] === 'published' ? 'current' : strtolower(TermModel::STATUSES[$old['status']]);
                throw new DomainException("Semester $sem $year is already $state: only a draft can be replaced. Change its calendar on its own page.");
            }
            $semesters[$sem] = $this->describe($year, $sem, $cal, $old);
        }
        ksort($semesters);
        $this->checkOverlaps($semesters);

        foreach ($existing as $sem => $t) {
            if (!isset($semesters[$sem])) {
                $notes[] = TermModel::label($t) . ' already exists and is not in this calendar: it stays as it is.';
            }
        }

        $plan = ['year' => $year, 'mode' => $mode, 'source' => $source,
                 'semesters' => array_values($semesters), 'notes' => array_values(array_unique($notes))];
        $plan['token'] = sha1(json_encode([$year, array_map(fn($s) => [$s['semester'], $s['start'], $s['weeks'], $s['holidays'], $s['replaces']], $plan['semesters']),
                                          array_map(fn($t) => [$t['id'], $t['status'], $t['start_date'], $t['weeks'], AcademicCalendar::periods($t)], $existing)]));
        return $plan;
    }

    /**
     * Saves the plan of $body as drafts, if it still matches $token (the
     * preview the page showed). Returns the plan, with each semester's term id.
     * @throws DomainException 409: something changed since the preview, or a term can't be replaced
     */
    public function save(array $body, string $token, string $by): array
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $plan = $this->plan($body);
            if (!hash_equals($plan['token'], $token)) {
                throw new DomainException('Something changed since the preview. Preview again.');
            }
            $now = Clock::nowSql();
            $insertPeriod = $pdo->prepare(
                "INSERT INTO term_periods (id, term_id, from_date, `to_date`, kind, name, created_by, created_at)
                 VALUES (:id, :term, :from, :to, :kind, :name, :by, :at)"
            );
            foreach ($plan['semesters'] as $i => $s) {
                if ($s['replaces'] !== null) {
                    $id = $s['replaces'];
                    // Only while it is still a draft (another page may have just sent it for approval).
                    $upd = $pdo->prepare("UPDATE terms SET start_date = :start, weeks = :weeks WHERE id = :id AND status = 'draft'");
                    $upd->execute(['start' => $s['start'], 'weeks' => $s['teaching_weeks'], 'id' => $id]);
                    if ($upd->rowCount() === 0 && TermModel::find($id)['status'] !== 'draft') {
                        throw new DomainException($s['label'] . ' is no longer a draft. Preview again.');
                    }
                    $pdo->prepare("DELETE FROM term_periods WHERE term_id = ?")->execute([$id]);
                } else {
                    $id = Uuid::v4();
                    $pdo->prepare(
                        "INSERT INTO terms (id, academic_year, semester, start_date, weeks, status, created_by, created_at)
                         VALUES (:id, :year, :sem, :start, :weeks, 'draft', :by, :at)"
                    )->execute(['id' => $id, 'year' => $plan['year'], 'sem' => $s['semester'], 'start' => $s['start'],
                                'weeks' => $s['teaching_weeks'], 'by' => $by, 'at' => $now]);
                }
                foreach (CalendarWriter::periods($s['calendar']) as $row) {
                    $insertPeriod->execute(['id' => Uuid::v4(), 'term' => $id, 'from' => $row['from_date'], 'to' => $row['to_date'],
                                            'kind' => $row['kind'], 'name' => $row['name'], 'by' => $by, 'at' => $now]);
                }
                $plan['semesters'][$i]['id'] = $id;
            }
            $pdo->commit();
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_terms_year_semester')) {   // someone else just created it
                throw new DomainException('A semester of ' . ($body['year'] ?? 'that year') . ' was just created by someone else. Preview again.');
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            AcademicCalendar::reset();
            TermModel::forget();
        }
        return $plan;
    }

    // --- copy ------------------------------------------------------------------

    /** [[semester => calendar], source year, notes] */
    private function fromCopy(string $year, string $source, string $start): array
    {
        $source = $source === '' ? self::previousYear($year) : $source;
        if (!self::validYear($source)) {
            throw new InvalidArgumentException('Choose the academic year to copy.');
        }
        if ($source === $year) {
            throw new InvalidArgumentException("A year can't be copied onto itself.");
        }
        $terms = self::yearTerms($source);
        if ($terms === []) {
            throw new InvalidArgumentException("There is no $source to copy: paste the issued calendar instead.");
        }
        $first = reset($terms);
        $start = $start === '' ? self::mondayAfter($terms) : $start;
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        if (!$d || $d->format('Y-m-d') !== $start || $d->format('N') !== '1') {
            throw new InvalidArgumentException('The year must start on a Monday.');
        }
        // Every semester moves by the same number of weeks, so the gaps between them stay.
        $shift = (int) (new DateTimeImmutable($first['start_date']))->diff($d)->format('%r%a');

        $cals = [];
        foreach ($terms as $sem => $t) {
            $cals[$sem] = [
                'start'    => (new DateTimeImmutable($t['start_date']))->modify(($shift >= 0 ? '+' : '') . $shift . ' days')->format('Y-m-d'),
                'weeks'    => array_map(fn($w) => ['kind' => $w['kind'], 'name' => $w['kind'] === 'teaching' ? null : $w['name']],
                                        AcademicCalendar::weeks($t)),
                'holidays' => [],
            ];
        }
        $notes = ["The weeks are $source's, from " . $d->format('D j M Y') . '.',
                  "Holidays are not copied: Poya days and most other holidays move every year. Add them on each semester's page once the list is out."];
        if (count($terms) === 1) {
            $notes[] = "$source has only Semester " . array_key_first($terms) . ': only that one is set up.';
        }
        return [$cals, $source, $notes];
    }

    // --- paste -----------------------------------------------------------------

    /** [[semester => calendar], notes] from the pasted rows. */
    private function fromPaste(string $text): array
    {
        if (trim($text) === '') {
            throw new InvalidArgumentException('Paste the calendar\'s rows first: one per line, from, to and what.');
        }
        if (strlen($text) > self::MAX_TEXT) {
            throw new InvalidArgumentException('That is too long for one academic year: paste only its rows.');
        }

        $rows = [];        // ['line', 'from', 'to', 'what', 'kind', 'sem' (null = not said)]
        $notes = [];
        $sem = null;       // the semester the last line named
        $skipped = [];     // lines with no date and no semester
        $markers = [];     // one-date rows naming a kind of week ("Semester I commences")
        foreach (preg_split('/\R/', $text) as $n => $line) {
            $n++;
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$dates, $what] = self::datesIn($line);
            $named = self::semesterIn($what);
            if ($dates === []) {
                if ($named !== null) {
                    $sem = $named;                              // a heading: "Semester II"
                } else {
                    $skipped[] = $n;                            // a title, a column heading …
                }
                continue;
            }
            if (count($dates) > 2) {
                throw new InvalidArgumentException("Line $n has more than two dates: one row per line (from, to, what).");
            }
            $from = $dates[0];
            $to = $dates[1] ?? $dates[0];
            if ($to < $from) {
                throw new InvalidArgumentException("Line $n ends before it starts.");
            }
            $sem = $named ?? $sem;
            $days = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
            $kind = self::kindOf($what, $days);
            if ($kind === null) {
                throw new InvalidArgumentException("Line $n: can't tell what \"" . self::cut($what === '' ? $line : $what)
                    . '" is. Say Teaching, Break or Vacation, Study leave, Exams, Evaluation, or Holiday.');
            }
            if ($kind === 'marker') {
                $markers[] = $n;                                // a day that marks something, not a week
                continue;
            }
            if ($kind === 'holiday') {
                // A holiday row of a few days ("Sinhala and Tamil New Year 13.04.2027 14.04.2027") is one holiday per day.
                for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
                    $rows[] = ['line' => $n, 'from' => $d->format('Y-m-d'), 'to' => $d->format('Y-m-d'), 'what' => $what, 'kind' => 'holiday', 'sem' => null];
                }
                continue;
            }
            $rows[] = ['line' => $n, 'from' => $from, 'to' => $to, 'what' => $what, 'kind' => $kind, 'sem' => $sem];
        }
        if ($markers !== []) {
            $notes[] = (count($markers) > 1 ? 'Lines ' : 'Line ') . implode(', ', $markers) . (count($markers) > 1 ? ' are one day each and name' : ' is one day and names')
                     . ' a kind of week (e.g. "Semester I commences"): skipped. The week rows say what each week is.';
        }
        if ($skipped !== []) {
            $notes[] = (count($skipped) > 1 ? 'Lines ' : 'Line ') . implode(', ', $skipped) . (count($skipped) > 1 ? ' have' : ' has') . ' no date: skipped (headings and titles).';
        }
        $weekRows = array_values(array_filter($rows, fn($r) => $r['kind'] !== 'holiday'));
        if ($weekRows === []) {
            throw new InvalidArgumentException('No week rows found: each line needs a from date, a to date and what it is.');
        }

        // Which semester each week row is in.
        if (array_filter(array_column($weekRows, 'sem')) === []) {
            // Nothing says: by order. Teaching again after the semester's
            // exams (or evaluation: at least two weeks of them, not a "mid"
            // semester test) is the next semester.
            $s = 1;
            $examDays = 0;
            $examLine = null;
            $split = null;
            usort($weekRows, fn($a, $b) => $a['from'] <=> $b['from']);
            foreach ($weekRows as &$r) {
                if ($r['kind'] === 'teaching') {
                    if ($examDays >= 14) {
                        $s++;
                        $split ??= [$r['line'], $examLine];
                    }
                    $examDays = 0;
                }
                if (in_array($r['kind'], ['exams', 'evaluation'], true) && !preg_match('/\bmid/i', $r['what'])) {
                    $examDays += (int) (new DateTimeImmutable($r['from']))->diff(new DateTimeImmutable($r['to']))->days + 1;
                    $examLine = $r['line'];
                }
                $r['sem'] = $s;
            }
            unset($r);
            $notes[] = 'No line names a semester, so they were told apart by order: '
                     . ($split === null ? 'it is all one semester (Semester 1).'
                        : "Semester 2 starts at line {$split[0]}, the teaching after the exams on line {$split[1]}.")
                     . ' If that is wrong, put a line "Semester I" / "Semester II" before each semester\'s rows.';
        } else {
            $s = null;
            foreach ($weekRows as &$r) {
                $r['sem'] = $r['sem'] ?? $s;
                if ($r['sem'] === null) {
                    throw new InvalidArgumentException("Line {$r['line']}: which semester? Put a line \"Semester 1\" (or I) before its rows.");
                }
                $s = $r['sem'];
            }
            unset($r);
        }
        if (max(array_column($weekRows, 'sem')) > 2) {
            throw new InvalidArgumentException('Those rows read as more than two semesters: paste one academic year (or name each row\'s semester).');
        }

        $cals = [];
        foreach ([1, 2] as $sem) {
            $mine = array_values(array_filter($weekRows, fn($r) => $r['sem'] === $sem));
            if ($mine !== []) {
                $cals[$sem] = $this->weeksFromRows($sem, $mine, $notes);
            }
        }

        // Holidays: in the semester whose weeks hold the date.
        foreach (array_filter($rows, fn($r) => $r['kind'] === 'holiday') as $h) {
            $label = (new DateTimeImmutable($h['from']))->format('D j M Y');
            $name = self::nameOf($h['what']) ?? 'Holiday';
            if ((int) (new DateTimeImmutable($h['from']))->format('N') >= 6) {
                $notes[] = "Line {$h['line']}: $label is a weekend, so the holiday changes nothing: left out.";
                continue;
            }
            $placed = false;
            foreach ($cals as $sem => $cal) {
                $last = (new DateTimeImmutable($cal['start']))->modify('+' . (count($cal['weeks']) * 7 - 1) . ' days')->format('Y-m-d');
                if ($h['from'] >= $cal['start'] && $h['from'] <= $last) {
                    if (isset($cals[$sem]['holidays'][$h['from']])) {
                        throw new InvalidArgumentException("Line {$h['line']}: $label is listed twice.");
                    }
                    $cals[$sem]['holidays'][$h['from']] = $name;
                    $placed = true;
                    break;
                }
            }
            if (!$placed) {
                $notes[] = "Line {$h['line']}: $label is outside both semesters' weeks: left out.";
            }
        }
        foreach ($cals as &$cal) {
            ksort($cal['holidays']);
        }
        unset($cal);
        return [$cals, $notes];
    }

    /** One semester's rows -> its calendar (Monday-to-Sunday weeks; a gap is an unnamed break). */
    private function weeksFromRows(int $sem, array $rows, array &$notes): array
    {
        // Each row covers whole weeks: from its Monday to its Sunday. A row
        // starting on a weekend starts the next Monday.
        $spans = [];
        foreach ($rows as $r) {
            $f = new DateTimeImmutable($r['from']);
            $f = (int) $f->format('N') >= 6 ? $f->modify('next monday') : $f->modify('-' . ((int) $f->format('N') - 1) . ' days');
            $t = new DateTimeImmutable($r['to']);
            $t = $t->modify('+' . (7 - (int) $t->format('N')) . ' days');
            if ($t < $f) {
                throw new InvalidArgumentException("Line {$r['line']} is a weekend only: a row needs at least one weekday.");
            }
            $spans[] = ['line' => $r['line'], 'from' => $f->format('Y-m-d'), 'to' => $t->format('Y-m-d'), 'kind' => $r['kind'],
                        'name' => $r['kind'] === 'teaching' ? null : self::nameOf($r['what'])];
        }
        usort($spans, fn($a, $b) => $a['from'] <=> $b['from']);
        $start = $spans[0]['from'];
        $end = max(array_column($spans, 'to'));
        $span = (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;
        if ($span > CalendarWriter::MAX_WEEKS * 7) {
            $lastLine = array_values(array_filter($spans, fn($x) => $x['to'] === $end))[0]['line'];
            throw new InvalidArgumentException("Semester $sem would run from " . self::day($start) . ' (line ' . $spans[0]['line'] . ') to '
                . self::day($end) . " (line $lastLine): more than " . CalendarWriter::MAX_WEEKS . ' weeks. Check the years.');
        }

        $weeks = [];
        $gaps = [];
        for ($m = new DateTimeImmutable($start); $m->format('Y-m-d') <= $end; $m = $m->modify('+7 days')) {
            $iso = $m->format('Y-m-d');
            $hit = array_values(array_filter($spans, fn($s) => $s['from'] <= $iso && $iso <= $s['to']));
            if (count($hit) > 1) {
                throw new InvalidArgumentException("Lines {$hit[0]['line']} and {$hit[1]['line']} overlap (the week of "
                    . $m->format('j M Y') . '): each week can be only one thing. A one-day holiday goes on a line of its own.');
            }
            if ($hit === []) {
                $gaps[] = $m->format('j M');
                $weeks[] = ['kind' => 'break', 'name' => null];
            } else {
                $weeks[] = ['kind' => $hit[0]['kind'], 'name' => $hit[0]['name']];
            }
        }
        if ($gaps !== []) {
            $notes[] = "Semester $sem: no row covers the week" . (count($gaps) > 1 ? 's' : '') . ' of ' . implode(', ', $gaps)
                     . ': ' . (count($gaps) > 1 ? 'they are breaks' : 'it is a break') . ' with no name.';
        }
        if (!in_array('teaching', array_column($weeks, 'kind'), true)) {
            throw new InvalidArgumentException("Semester $sem has no teaching rows: say which rows are teaching.");
        }
        return ['start' => $start, 'weeks' => $weeks, 'holidays' => []];
    }

    // --- checks and figures ------------------------------------------------------

    /** A semester's plan row; checks its size. */
    private function describe(string $year, int $sem, array $cal, ?array $old): array
    {
        $label = "Semester $sem $year";
        if (count($cal['weeks']) > CalendarWriter::MAX_WEEKS) {
            throw new InvalidArgumentException("$label would have " . count($cal['weeks']) . ' weeks: a semester can have at most ' . CalendarWriter::MAX_WEEKS . '.');
        }
        $term = AcademicCalendar::withPeriods(['id' => 'new:' . $year . ':' . $sem, 'start_date' => $cal['start'], 'weeks' => 0],
                                              CalendarWriter::periods($cal), $cal['start']);
        $teaching = count(AcademicCalendar::teachingWeeks($term));
        if ($teaching > 30) {
            throw new InvalidArgumentException("$label would have $teaching teaching weeks: at most 30.");
        }
        $periods = [];
        foreach (CalendarWriter::periods(['start' => $cal['start'], 'weeks' => $cal['weeks'], 'holidays' => []]) as $p) {
            $periods[] = ['from' => $p['from_date'], 'to' => $p['to_date'], 'kind' => $p['kind'], 'name' => $p['name'],
                          'weeks' => intdiv((int) (new DateTimeImmutable($p['from_date']))->diff(new DateTimeImmutable($p['to_date']))->days + 1, 7)];
        }
        $weeks = AcademicCalendar::weeks($term);
        return [
            'semester'       => $sem,
            'label'          => $label,
            'start'          => $cal['start'],
            'last_day'       => end($weeks)['to'],
            'weeks'          => array_map(fn($w) => array_intersect_key($w, array_flip(['from', 'to', 'kind', 'name', 'number'])), $weeks),
            'periods'        => $periods,
            'holidays'       => array_map(fn($d, $n) => ['date' => $d, 'name' => $n], array_keys($cal['holidays']), $cal['holidays']),
            'teaching_weeks' => $teaching,
            'teaching_end'   => AcademicCalendar::teachingEnd($term),
            'term_end'       => AcademicCalendar::termEnd($term),
            'action'         => $old === null ? 'create' : 'replace',
            'replaces'       => $old['id'] ?? null,
            'calendar'       => $cal,
        ];
    }

    /** No two semesters' weeks may overlap: the new ones with each other, and with every other term. */
    private function checkOverlaps(array $semesters): void
    {
        if (isset($semesters[1], $semesters[2]) && $semesters[2]['start'] <= $semesters[1]['last_day']) {
            throw new InvalidArgumentException('Semester 2 starts (' . self::day($semesters[2]['start']) . ') before Semester 1\'s last week ends ('
                . self::day($semesters[1]['last_day']) . ').');
        }
        $replaced = array_filter(array_column($semesters, 'replaces'));
        foreach (TermModel::all(true) as $t) {
            if (in_array($t['id'], $replaced, true)) {
                continue;
            }
            $w = AcademicCalendar::weeks($t);
            if ($w === []) {
                continue;
            }
            $from = $w[0]['from'];
            $to = end($w)['to'];
            foreach ($semesters as $s) {
                if ($s['start'] <= $to && $from <= $s['last_day']) {
                    throw new InvalidArgumentException($s['label'] . ' (' . self::day($s['start']) . ' – ' . self::day($s['last_day'])
                        . ') overlaps ' . TermModel::label($t) . ' (' . self::day($from) . ' – ' . self::day($to) . '). Start it later.');
                }
            }
        }
    }

    // --- reading the rows -------------------------------------------------------

    /**
     * The dates in a line, in order (ISO strings), and the line without them.
     * Day first: 27.04.2026, 27/04/2026, 27-04-2026; also 2026-04-27,
     * 2026/04/27, 27 Apr 2026, 27th April 2026, 27-Apr-2026, April 27, 2026,
     * and a range in one month, 19 - 25 April 2027 (two dates). A weekday in
     * front ("Wednesday, 19 May 2027", "Mon 19.04.2027") goes with the date.
     */
    public static function datesIn(string $line): array
    {
        $mon = '(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)';
        $wd = '(?:(?:mon|tue|tues|wed|thu|thur|thurs|fri|sat|sun)(?:day|sday|nesday|rsday|urday)?\.?,?\s+)?';
        $ord = '(?:st|nd|rd|th)?';
        $m3 = fn($name) => self::MONTHS[strtolower(substr($name, 0, 3))];
        // Each pattern -> the [y, m, d] of every date it matched.
        $patterns = [
            '/\b' . $wd . '(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})\b/i'                 => fn($m) => [[$m[1], $m[2], $m[3]]],
            '/\b' . $wd . '(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})\b/i'               => fn($m) => [[$m[3], $m[2], $m[1]]],
            '/\b' . $wd . '(\d{1,2})' . $ord . '\s*[-–]\s*(\d{1,2})' . $ord . '[\s-]+' . $mon . '\.?[\s,-]+(\d{4})\b/iu'
                => fn($m) => [[$m[4], $m3($m[3]), $m[1]], [$m[4], $m3($m[3]), $m[2]]],
            '/\b' . $wd . '(\d{1,2})' . $ord . '[\s-]+' . $mon . '\.?[\s,-]+(\d{4})\b/i' => fn($m) => [[$m[3], $m3($m[2]), $m[1]]],
            '/\b' . $wd . $mon . '\.?\s+(\d{1,2})' . $ord . ',?\s+(\d{4})\b/i'       => fn($m) => [[$m[3], $m3($m[1]), $m[2]]],
        ];
        $found = [];
        foreach ($patterns as $re => $ymd) {
            $line = preg_replace_callback($re, function ($m) use ($ymd, &$found) {
                $marks = '';
                foreach ($ymd($m) as [$y, $mo, $d]) {
                    [$y, $mo, $d] = [(int) $y, (int) $mo, (int) $d];
                    if (!checkdate($mo, $d, $y)) {
                        throw new InvalidArgumentException('"' . trim($m[0]) . '" is not a date.');
                    }
                    $found[] = sprintf('%04d-%02d-%02d', $y, $mo, $d);
                    $marks .= "\x01" . (count($found) - 1) . "\x01 ";
                }
                return $marks;
            }, $line);
        }
        // Keep the dates in the order they appear in the line.
        preg_match_all("/\x01(\d+)\x01/", $line, $order);
        $dates = array_map(fn($i) => $found[(int) $i], $order[1]);
        // The words, without the dates and the separators around them ("27.04 - 14.06 Teaching", "… to …").
        $what = preg_replace("/\x01\d+\x01/", ' ', $line);
        $what = preg_replace('/^[\s\-–—:,;|]*(?:(?:to|till|until)\b[\s\-–—:,;|]*)?|[\s\-–—:,;|]+$/iu', '', $what);
        $what = trim(preg_replace('/\s+/u', ' ', $what));
        return [$dates, $what];
    }

    /** 1, 2 or null: the semester a line names. */
    public static function semesterIn(string $what): ?int
    {
        $w = strtolower($what);
        if (preg_match('/\bsem(?:ester)?\.?\s*(ii|2)\b|\b(2nd|second)\s+sem(?:ester)?\b/', $w)) {
            return 2;
        }
        if (preg_match('/\bsem(?:ester)?\.?\s*(i|1)\b|\b(1st|first)\s+sem(?:ester)?\b/', $w)) {
            return 1;
        }
        return null;
    }

    /**
     * What a row is, from its words and how many days it spans:
     *   a kind of week (teaching, break, study_leave, exams, evaluation);
     *   'holiday'  a day or a few off: holiday words (Poya, Christmas Day …),
     *              a short closure, or a short row naming nothing else
     *              ("Sinhala and Tamil New Year", two days);
     *   'marker'   one day naming a kind of week ("Semester I commences",
     *              "Exam results"): not a week, skipped;
     *   null       can't tell (a longer row naming nothing).
     * Holiday words over more than 4 days ("Vesak holidays", a week) are a break.
     */
    public static function kindOf(string $what, int $days): ?string
    {
        $w = strtolower($what);
        $short = $days <= 4;
        if (preg_match('/holiday|poya|full moon|christmas day|national day|good friday|thai pongal|deepavali|vesak|labour day|milad|ramazan|id-ul|eid|hadji|maha shivarathri/', $w)) {
            return $short ? 'holiday' : 'break';
        }
        $rules = [
            'study_leave' => '/study\s*leave/',
            'exams'       => '/exam/',
            'evaluation'  => '/evaluation|viva|presentations?\b/',
            'break'       => '/vacation|break|recess|conference|icter|closed|closure|no\s+lectures?/',
            'teaching'    => '/teaching|lectures?|academic\s+activit|commence|semester\s*(i{1,2}|1|2)\b|(1st|2nd|first|second)\s+semester|\bweeks?\b/',
        ];
        foreach ($rules as $kind => $re) {
            if (preg_match($re, $w)) {
                if ($kind === 'break' && $short) {
                    return 'holiday';                   // "University closed" for a day or two
                }
                return $days === 1 ? 'marker' : $kind;
            }
        }
        return $short && trim($w) !== '' ? 'holiday' : null;
    }

    /** A row's name as the week list shows it: its words, without the semester, week counts and separators. */
    public static function nameOf(string $what): ?string
    {
        $n = preg_replace('/\(\s*\d+\s*weeks?\s*\)|\b\d+\s*weeks?\b/i', ' ', $what);
        // "Semester I - Teaching" -> "Teaching"; "First Semester Examination" stays as printed.
        $n = preg_replace('/^\s*sem(?:ester)?\.?\s*(ii|i|1|2)\b\s*[-–—:,]?/iu', ' ', $n);
        $n = trim(preg_replace('/\s+/', ' ', $n), " \t-–—:,;|");
        $n = preg_replace('/^(to|till|until)\s+/i', '', $n);
        if ($n === '') {
            return null;
        }
        return mb_substr($n, 0, self::NAME_MAX);
    }

    // --- years ----------------------------------------------------------------

    public static function validYear(string $y): bool
    {
        return (bool) preg_match('#^(\d{4})/(\d{2})$#', $y, $m) && (((int) $m[1] + 1) % 100) === (int) $m[2];
    }

    /** '2025/26' -> '2026/27' */
    public static function nextYear(string $y): string
    {
        $first = (int) substr($y, 0, 4) + 1;
        return $first . '/' . sprintf('%02d', ($first + 1) % 100);
    }

    /** '2026/27' -> '2025/26' */
    public static function previousYear(string $y): string
    {
        $first = (int) substr($y, 0, 4) - 1;
        return $first . '/' . sprintf('%02d', ($first + 1) % 100);
    }

    /** [semester => term] of an academic year, semester order. */
    private static function yearTerms(string $year): array
    {
        $out = [];
        foreach (TermModel::all(true) as $t) {
            if ($t['academic_year'] === $year) {
                $out[(int) $t['semester']] = $t;
            }
        }
        ksort($out);
        return $out;
    }

    /** The Monday after the last week of these terms (null for none). */
    private static function mondayAfter(array $terms): ?string
    {
        $last = null;
        foreach ($terms as $t) {
            $w = AcademicCalendar::weeks($t);
            if ($w !== [] && ($last === null || end($w)['to'] > $last)) {
                $last = end($w)['to'];
            }
        }
        return $last === null ? null : (new DateTimeImmutable($last))->modify('+1 day')->format('Y-m-d');
    }

    /** A string field of the body ('' when missing or not a string). */
    private static function str(array $body, string $key): string
    {
        return is_string($body[$key] ?? null) ? trim($body[$key]) : '';
    }

    private static function day(string $iso): string
    {
        return (new DateTimeImmutable($iso))->format('D j M Y');
    }

    private static function cut(string $s): string
    {
        return mb_strlen($s) > 60 ? mb_substr($s, 0, 57) . '…' : $s;
    }
}
