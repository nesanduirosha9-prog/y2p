<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use DateTimeImmutable;
use PDO;
use PDOException;

// AcademicCalendar: what a date means in a semester term. The ONLY place in
// Workload that answers "is this a teaching day?", "which week is this?",
// "when does teaching end?" (Phase 9, step 1b).
//
// A term (030) has a start Monday; its weeks come from term_periods (043),
// as on the university's printed Academic Calendar: teaching, break (a
// mid-semester break, a conference week, a vacation), study leave, exams,
// project evaluation, plus one-day holidays. A term with no periods (a
// database from before 043, or a term nobody has set up) falls back to the
// old rule: `weeks` teaching weeks in a row from the start.
//
// Reads (static; a term is a TermModel::shape() array, or any array with
// id / start_date / weeks):
//   weeks($term)          every week: from, to, kind, name, number (teaching)
//   teachingWeeks($term)  the teaching weeks only, numbered 1..n
//   holidays($term)       ['YYYY-MM-DD' => 'Esala Full Moon Poya', ...]
//   teachingEnd($term)    the Friday of the last teaching week
//   termEnd($term)        the Friday of the last working week (exams and
//                         project evaluation included): the term's last day
//   week($term, $date)    the week a date is in, or null outside the term
//   isTeachingDay / isWorkingDay ($term, $date)
//   whyNot($term, $date, 'teaching'|'working')  null, or the reason in words
//   weeksDone($term, $today)  teaching weeks finished before today
//   label($term, $date)   "Week 7", "Christmas & New Year Vacation", "Exams"
// Writes: validate(), preview() and save() are in CalendarWriter.
class AcademicCalendar
{
    /** Every kind a period may be. */
    public const KINDS = ['teaching', 'break', 'study_leave', 'exams', 'evaluation', 'holiday'];
    /** The kinds a whole week may be (a holiday is one day). */
    public const WEEK_KINDS = ['teaching', 'break', 'study_leave', 'exams', 'evaluation'];
    /** Weeks in which people work: duties and leave are possible. */
    public const WORKING = ['teaching', 'study_leave', 'exams', 'evaluation'];
    public const LABELS = [
        'teaching'    => 'Teaching',
        'break'       => 'Break',
        'study_leave' => 'Study leave',
        'exams'       => 'Exams',
        'evaluation'  => 'Project evaluation',
        'holiday'     => 'Holiday',
    ];

    /** term_id => its term_periods rows (from_date order); null = not loaded yet. */
    private static ?array $rows = null;
    /** Memo of weeks(), per term id + start + weeks. */
    private static array $weeksMemo = [];

    /** Forget what was read (after a save, and between tests). */
    public static function reset(): void
    {
        self::$rows = null;
        self::$weeksMemo = [];
    }

    /**
     * The term as it WOULD be with $periods (rows like term_periods': from_date,
     * to_date, kind, name), without saving anything: every read above then
     * answers for that version. CalendarWriter::preview() compares the two.
     */
    public static function withPeriods(array $term, array $periods, ?string $start = null): array
    {
        self::periods($term);                       // load the saved ones first
        $draft = $term;
        $draft['id'] = 'preview:' . ($term['id'] ?? '') . ':' . md5(json_encode([$periods, $start]));
        $draft['start_date'] = $start ?? $term['start_date'];
        self::$rows[$draft['id']] = array_map(fn($p) => $p + ['created_by' => null, 'created_at' => null], $periods);
        return $draft;
    }

    /** The term's term_periods rows; [] if it has none, or the table is missing. */
    public static function periods(array $term): array
    {
        if (self::$rows === null) {
            self::$rows = [];
            try {
                $stmt = Database::getConnection()->query(
                    "SELECT term_id, from_date, `to_date`, kind, name, created_by, created_at
                     FROM term_periods ORDER BY from_date, kind"
                );
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    self::$rows[$r['term_id']][] = $r;
                }
            } catch (PDOException $e) {
                // A database migrated before 043: every term uses the old rule.
            }
        }
        return self::$rows[$term['id'] ?? ''] ?? [];
    }

    /**
     * Every week of the term, Monday to Sunday, in order:
     *   ['from' => Monday, 'to' => Sunday, 'friday' => Friday, 'kind' => 'teaching',
     *    'name' => null | 'Mid Semester Break', 'number' => 1..n for teaching, else null]
     * A Monday no period covers (a gap) counts as a break with no name.
     */
    public static function weeks(array $term): array
    {
        $key = ($term['id'] ?? '') . '|' . $term['start_date'] . '|' . ($term['weeks'] ?? 0);
        if (isset(self::$weeksMemo[$key])) {
            return self::$weeksMemo[$key];
        }

        $spans = array_values(array_filter(self::periods($term), fn($p) => $p['kind'] !== 'holiday'));
        $out = [];
        $monday = new DateTimeImmutable($term['start_date']);
        $n = 0;
        if ($spans === []) {
            // The old rule: `weeks` teaching weeks in a row.
            for ($i = 0; $i < (int) ($term['weeks'] ?? 0); $i++, $monday = $monday->modify('+7 days')) {
                $out[] = self::weekRow($monday, 'teaching', null, ++$n);
            }
        } else {
            $last = max(array_column($spans, 'to_date'));
            for (; $monday->format('Y-m-d') <= $last; $monday = $monday->modify('+7 days')) {
                $iso = $monday->format('Y-m-d');
                $span = null;
                foreach ($spans as $p) {
                    if ($p['from_date'] <= $iso && $iso <= $p['to_date']) {
                        $span = $p;
                        break;
                    }
                }
                $kind = $span['kind'] ?? 'break';
                $out[] = self::weekRow($monday, $kind, $span['name'] ?? null, $kind === 'teaching' ? ++$n : null);
            }
        }
        return self::$weeksMemo[$key] = $out;
    }

    private static function weekRow(DateTimeImmutable $monday, string $kind, ?string $name, ?int $number): array
    {
        return [
            'from'   => $monday->format('Y-m-d'),
            'to'     => $monday->modify('+6 days')->format('Y-m-d'),
            'friday' => $monday->modify('+4 days')->format('Y-m-d'),
            'kind'   => $kind,
            'name'   => $name,
            'number' => $number,
        ];
    }

    /** The teaching weeks only (each with its number). */
    public static function teachingWeeks(array $term): array
    {
        return array_values(array_filter(self::weeks($term), fn($w) => $w['kind'] === 'teaching'));
    }

    /** ['YYYY-MM-DD' => name] of the term's holidays. */
    public static function holidays(array $term): array
    {
        $out = [];
        foreach (self::periods($term) as $p) {
            if ($p['kind'] === 'holiday') {
                $out[$p['from_date']] = $p['name'] ?? 'Holiday';
            }
        }
        return $out;
    }

    /** The Friday of the last teaching week; the day before the start if none. */
    public static function teachingEnd(array $term): string
    {
        $t = self::teachingWeeks($term);
        return $t === [] ? self::dayBefore($term['start_date']) : end($t)['friday'];
    }

    /**
     * The term's last working day: the Friday of its last teaching, study
     * leave, exam or evaluation week (a closing vacation doesn't count).
     */
    public static function termEnd(array $term): string
    {
        $end = null;
        foreach (self::weeks($term) as $w) {
            if (in_array($w['kind'], self::WORKING, true)) {
                $end = $w['friday'];
            }
        }
        return $end ?? self::dayBefore($term['start_date']);
    }

    /** The week of the term $date falls in, or null outside it. */
    public static function week(array $term, string $date): ?array
    {
        $monday = self::mondayOf($date);
        foreach (self::weeks($term) as $w) {
            if ($w['from'] === $monday) {
                return $w;
            }
        }
        return null;
    }

    public static function isTeachingDay(array $term, string $date): bool
    {
        return self::whyNot($term, $date, 'teaching') === null;
    }

    public static function isWorkingDay(array $term, string $date): bool
    {
        return self::whyNot($term, $date, 'working') === null;
    }

    /**
     * Why $date is not a teaching (or working) day of the term, in words for
     * the page, or null when it is one:
     *   "Sat 11 Jul is a weekend."
     *   "Wed 29 Jul is a holiday (Esala Full Moon Poya)."
     *   "Mon 15 Jun is in the Mid Semester Break."
     *   "Mon 24 Aug is in the exams, not a teaching week."
     *   "Mon 5 Oct is after the semester (its last day is Fri 2 Oct)."
     */
    public static function whyNot(array $term, string $date, string $need = 'working'): ?string
    {
        $day = new DateTimeImmutable($date);
        $label = $day->format('D j M');
        if ((int) $day->format('N') >= 6) {
            return "$label is a weekend.";
        }
        $week = self::week($term, $date);
        if ($week === null) {
            if ($date < $term['start_date']) {
                return "$label is before the semester (it starts " . self::pretty($term['start_date']) . ').';
            }
            return "$label is after the semester (its last day is " . self::pretty(self::termEnd($term)) . ').';
        }
        $holidays = self::holidays($term);
        if (isset($holidays[$date])) {
            return "$label is a holiday ({$holidays[$date]}).";
        }
        $ok = $need === 'teaching' ? ['teaching'] : self::WORKING;
        if (in_array($week['kind'], $ok, true)) {
            return null;
        }
        $what = $week['name'] !== null ? 'the ' . $week['name'] : 'the ' . strtolower(self::LABELS[$week['kind']]);
        if ($week['kind'] === 'break') {
            return "$label is in $what.";
        }
        return "$label is in $what, not a teaching week.";
    }

    /** Teaching weeks whose Friday is before $today. */
    public static function weeksDone(array $term, string $today): int
    {
        return count(array_filter(self::teachingWeeks($term), fn($w) => $w['friday'] < $today));
    }

    /** "Week 7", the period's name ("Christmas & New Year Vacation"), its kind ("Exams"), or null outside. */
    public static function label(array $term, string $date): ?string
    {
        $w = self::week($term, $date);
        if ($w === null) {
            return null;
        }
        if ($w['number'] !== null) {
            return 'Week ' . $w['number'];
        }
        return $w['name'] ?? self::LABELS[$w['kind']];
    }

    /** Who last saved the term's calendar, and when (null: from the seed / never saved). */
    public static function lastChange(array $term): ?array
    {
        $latest = null;
        foreach (self::periods($term) as $p) {
            if ($p['created_by'] !== null && ($latest === null || $p['created_at'] > $latest['at'])) {
                $latest = ['by' => $p['created_by'], 'at' => $p['created_at']];
            }
        }
        return $latest;
    }

    // --- helpers ---------------------------------------------------------------

    public static function mondayOf(string $date): string
    {
        $d = new DateTimeImmutable($date);
        return $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d');
    }

    private static function dayBefore(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    }

    private static function pretty(string $date): string
    {
        return (new DateTimeImmutable($date))->format('D j M');
    }

    /** Today's view of the term, for a page header: the week label, or null. */
    public static function todayLabel(array $term): ?string
    {
        return self::label($term, Clock::today());
    }
}
