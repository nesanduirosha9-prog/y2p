<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use app\core\Uuid;
use app\services\WorkloadNotifier;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use PDO;

// CalendarWriter: changes a term's academic calendar (term_periods, 043), from
// the Academic Calendar page (coordinator/CalendarController), Phase 9 step 1b.
// The Coordinator or the In-Charge edits the weeks and holidays when the
// university re-issues its calendar (a closure week, a holiday declared).
//
//   parse()    the page's edit -> a calendar, or InvalidArgumentException (400)
//              / DomainException (409) with the reason
//   preview()  what the change would do: teaching weeks (so the hours), the new
//              ends, and everything already booked on a day that stops being a
//              working day (duties, leave days) or a teaching day (the dates
//              of pending duty requests), with a token for save(). An
//              approved schedule request's weeks are duties (C2): one on a
//              day that stops TEACHING is listed with the duties
//   save()     the same, applied in ONE transaction: the term's rows replaced,
//              terms.weeks = the teaching weeks (the hours follow), those
//              duties cancelled (History: "calendar change"), those request
//              dates and leave days removed, and the people told after the
//              commit (WorkloadNotifier). An extra session's lost week is not
//              moved to a later one; its requester is told.
//
// A calendar here: ['start' => Monday, 'weeks' => [['kind', 'name'], …] (one per
// week, in order from the start), 'holidays' => ['YYYY-MM-DD' => name, …]].
class CalendarWriter
{
    public const MAX_WEEKS = 40;
    private const NAME_MAX = 80;

    /**
     * The page's body -> a calendar.
     *   { start_date?: 'YYYY-MM-DD' (a draft only), weeks: [{kind, name}], holidays: [{date, name}] }
     * @throws InvalidArgumentException a value is wrong (400)
     * @throws DomainException the term can't be changed that way (409)
     */
    public function parse(array $term, array $body, string $today): array
    {
        if ($term['status'] === 'archived') {
            throw new DomainException(TermModel::label($term) . " is archived: its calendar can't be changed.");
        }
        $published = $term['status'] === 'published';

        // The start: a draft may move it; the current term has started.
        $start = $term['start_date'];
        if (!$published && isset($body['start_date']) && $body['start_date'] !== $term['start_date']) {
            $start = (string) $body['start_date'];
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $start);
            if (!$d || $d->format('Y-m-d') !== $start || $d->format('N') !== '1') {
                throw new InvalidArgumentException('The semester must start on a Monday.');
            }
        }

        $rawWeeks = $body['weeks'] ?? null;
        if (!is_array($rawWeeks) || $rawWeeks === []) {
            throw new InvalidArgumentException('The calendar needs at least one week.');
        }
        if (count($rawWeeks) > self::MAX_WEEKS) {
            throw new InvalidArgumentException('A semester can have at most ' . self::MAX_WEEKS . ' weeks.');
        }
        $weeks = [];
        foreach (array_values($rawWeeks) as $i => $w) {
            $kind = is_array($w) ? (string) ($w['kind'] ?? '') : '';
            if (!in_array($kind, AcademicCalendar::WEEK_KINDS, true)) {
                throw new InvalidArgumentException('Week ' . ($i + 1) . ': choose what kind of week it is.');
            }
            $name = trim((string) ($w['name'] ?? ''));
            if (mb_strlen($name) > self::NAME_MAX) {
                throw new InvalidArgumentException('Week ' . ($i + 1) . ': keep the name under ' . self::NAME_MAX . ' characters.');
            }
            $weeks[] = ['kind' => $kind, 'name' => $name === '' || $kind === 'teaching' ? null : $name];
        }
        if (!in_array('teaching', array_column($weeks, 'kind'), true)) {
            throw new InvalidArgumentException('The semester needs at least one teaching week.');
        }

        $first = new DateTimeImmutable($start);
        $lastSunday = $first->modify('+' . (count($weeks) * 7 - 1) . ' days')->format('Y-m-d');
        $holidays = [];
        foreach ((array) ($body['holidays'] ?? []) as $h) {
            $date = is_array($h) ? (string) ($h['date'] ?? '') : '';
            $name = is_array($h) ? trim((string) ($h['name'] ?? '')) : '';
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$d || $d->format('Y-m-d') !== $date) {
                throw new InvalidArgumentException('One of the holidays has no valid date.');
            }
            $label = $d->format('D j M Y');
            if ((int) $d->format('N') >= 6) {
                throw new InvalidArgumentException("$label is a weekend: only a weekday can be a holiday.");
            }
            if ($date < $start || $date > $lastSunday) {
                throw new InvalidArgumentException("$label is outside the semester's weeks.");
            }
            if (isset($holidays[$date])) {
                throw new InvalidArgumentException("$label is listed twice.");
            }
            if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
                throw new InvalidArgumentException("Give the holiday on $label a name (up to " . self::NAME_MAX . ' characters).');
            }
            $holidays[$date] = $name;
        }
        ksort($holidays);

        // The current term: what has already happened stays as it was. A week
        // that has started (its Monday is before today) can't change: some of
        // its days are past. A closure later this week is recorded as holidays.
        if ($published) {
            $old = AcademicCalendar::weeks($term);
            foreach ($old as $i => $w) {
                if ($w['from'] >= $today) {
                    break;                          // weeks starting today or later may change
                }
                $new = $weeks[$i] ?? null;
                if ($new === null || $new['kind'] !== $w['kind'] || $new['name'] !== ($w['kind'] === 'teaching' ? null : $w['name'])) {
                    throw new DomainException('The week of ' . (new DateTimeImmutable($w['from']))->format('j M')
                        . " has started: weeks that have started can't change (record a closure later this week as holidays)."); 
                }
            }
            $past = fn(array $list) => array_filter($list, fn($d) => $d < $today, ARRAY_FILTER_USE_KEY);
            if ($past(AcademicCalendar::holidays($term)) != $past($holidays)) {
                throw new DomainException("Holidays that have passed can't change.");
            }
        }

        return ['start' => $start, 'weeks' => $weeks, 'holidays' => $holidays];
    }

    /** A calendar as term_periods rows: runs of equal weeks, then the holidays. */
    public static function periods(array $cal): array
    {
        $rows = [];
        $monday = new DateTimeImmutable($cal['start']);
        foreach ($cal['weeks'] as $w) {
            $last = $rows === [] ? null : count($rows) - 1;
            if ($last !== null && $rows[$last]['kind'] === $w['kind'] && $rows[$last]['name'] === $w['name']) {
                $rows[$last]['to_date'] = $monday->modify('+6 days')->format('Y-m-d');
            } else {
                $rows[] = ['from_date' => $monday->format('Y-m-d'), 'to_date' => $monday->modify('+6 days')->format('Y-m-d'),
                           'kind' => $w['kind'], 'name' => $w['name']];
            }
            $monday = $monday->modify('+7 days');
        }
        foreach ($cal['holidays'] as $date => $name) {
            $rows[] = ['from_date' => $date, 'to_date' => $date, 'kind' => 'holiday', 'name' => $name];
        }
        return $rows;
    }

    /**
     * What saving $cal would do, without changing anything:
     *   teaching_weeks / old_weeks, teaching_end / term_end (and the old ones),
     *   hours_note  "15 → 14 teaching weeks: every course's semester hours drop to 14 × its weekly hours." or null
     *   duties      [['id', 'title', 'date', 'people' => [...], 'why']]   upcoming duties on a day nobody works now
     *   requests    [['id', 'title', 'date', 'why', 'all' => bool]]      pending request dates that stop being teaching days
     *   leave       [['leave_id', 'requester', 'requester_name', 'date', 'cover', 'why']]
     *   token       what save() checks, so it applies exactly what was previewed
     * Only the current term has bookings; a draft's preview lists none.
     */
    public function preview(array $term, array $cal, string $today): array
    {
        $new = AcademicCalendar::withPeriods($term, self::periods($cal), $cal['start']);
        $newWeeks = count(AcademicCalendar::teachingWeeks($new));
        $oldWeeks = (int) $term['weeks'];
        $out = [
            'teaching_weeks'   => $newWeeks,
            'old_weeks'        => $oldWeeks,
            'teaching_end'     => AcademicCalendar::teachingEnd($new),
            'term_end'         => AcademicCalendar::termEnd($new),
            'old_teaching_end' => $term['end'],
            'old_term_end'     => $term['term_end'],
            'hours_note'       => $newWeeks === $oldWeeks ? null
                : "$oldWeeks → $newWeeks teaching weeks: every course's semester hours "
                  . ($newWeeks < $oldWeeks ? 'drop' : 'rise') . " to $newWeeks × its weekly hours.",
            'duties'   => [],
            'requests' => [],
            'leave'    => [],
        ];

        if ($term['status'] === 'published') {
            // Upcoming duties of this term on a day that is no longer a working day.
            $until = max($term['term_end'], $out['term_end'], (new DutyModel())->lastDate() ?? $today);
            foreach ((new DutyModel())->between($today, $until) as $d) {
                if ($d['term_id'] !== $term['id']) {
                    continue;
                }
                // An extra session's week (approved schedule request, C2) is
                // a class: it stops on any day that no longer teaches.
                $why = AcademicCalendar::whyNot($new, $d['date'], $d['session_request'] !== null ? 'teaching' : 'working');
                if ($why !== null) {
                    $out['duties'][] = ['id' => $d['id'], 'title' => $d['duty'], 'course' => $d['course'], 'date' => $d['date'],
                                        'requester' => $d['requester'], 'people' => $d['assigned'], 'why' => $why,
                                        'session_request' => $d['session_request']];
                }
            }
            // Pending requests: a date that is no longer a teaching day (no session runs then).
            foreach ((new DutyRequestModel())->pending() as $r) {
                $lost = [];
                foreach ($r['dates'] as $date) {
                    if ($date >= $today && ($why = AcademicCalendar::whyNot($new, $date, 'teaching')) !== null) {
                        $lost[$date] = $why;
                    }
                }
                $future = array_filter($r['dates'], fn($d) => $d >= $today);
                foreach ($lost as $date => $why) {
                    $out['requests'][] = ['id' => $r['id'], 'title' => $r['duty'], 'requester' => $r['requester'],
                                          'sent_by' => $r['sent_by'], 'date' => $date, 'why' => $why,
                                          'all' => count($lost) === count($future)];
                }
            }
            // Leave days from today on that fall on a day nobody works now.
            $stmt = Database::getConnection()->prepare(
                "SELECT d.leave_id, d.requester_code, s.name, d.leave_date, d.cover_code
                 FROM leave_days d JOIN staff s ON s.code = d.requester_code
                 WHERE d.leave_date >= :today AND d.leave_date BETWEEN :start AND :end
                 ORDER BY d.leave_date, d.requester_code"
            );
            $stmt->execute(['today' => $today, 'start' => $cal['start'],
                            'end' => max($term['term_end'], $out['term_end'])]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $why = AcademicCalendar::whyNot($new, $l['leave_date'], 'working');
                if ($why !== null) {
                    $out['leave'][] = ['leave_id' => $l['leave_id'], 'requester' => $l['requester_code'], 'requester_name' => $l['name'],
                                       'date' => $l['leave_date'], 'cover' => $l['cover_code'], 'why' => $why];
                }
            }
        }

        $out['token'] = sha1(json_encode([$term['id'], $cal, AcademicCalendar::periods($term),
            array_map(fn($d) => [$d['id'], $d['date']], $out['duties']),
            array_map(fn($r) => [$r['id'], $r['date']], $out['requests']),
            array_map(fn($l) => [$l['leave_id'], $l['date']], $out['leave'])]));
        return $out;
    }

    /**
     * Applies $cal to $term, in one transaction, if nothing changed since the
     * preview the page showed ($token). Returns that preview. The caller
     * holds the duty and matrix locks, flushes WorkloadNotifier after this
     * returns, and discards it on an exception.
     * @throws DomainException 409: the preview is stale
     */
    public function save(array $term, array $cal, string $token, string $by, string $today): array
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $p = $this->preview($term, $cal, $today);
            if (!hash_equals($p['token'], $token)) {
                throw new DomainException('Something changed since the preview (a duty, a request or a leave). Preview again.');
            }

            $pdo->prepare("DELETE FROM term_periods WHERE term_id = :term")->execute(['term' => $term['id']]);
            $insert = $pdo->prepare(
                "INSERT INTO term_periods (id, term_id, from_date, `to_date`, kind, name, created_by, created_at)
                 VALUES (:id, :term, :from, :to, :kind, :name, :by, :at)"
            );
            foreach (self::periods($cal) as $row) {
                $insert->execute(['id' => Uuid::v4(), 'term' => $term['id'], 'from' => $row['from_date'], 'to' => $row['to_date'],
                                  'kind' => $row['kind'], 'name' => $row['name'], 'by' => $by, 'at' => Clock::nowSql()]);
            }
            // The hours use terms.weeks (WorkloadRules): it follows the teaching weeks.
            $pdo->prepare("UPDATE terms SET weeks = :weeks, start_date = :start WHERE id = :id")
                ->execute(['weeks' => $p['teaching_weeks'], 'start' => $cal['start'], 'id' => $term['id']]);

            $this->cancelDuties($pdo, $p['duties'], $by);
            $this->dropRequestDates($pdo, $p['requests']);
            $this->dropLeaveDays($pdo, $p['leave']);
            $this->tellEveryone($term, $p);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            AcademicCalendar::reset();
            TermModel::forget();
        }
        return $p;
    }

    // --- the bookings a change closes -----------------------------------------------

    /**
     * Each duty on a closed day: cancelled the usual way (History "calendar
     * change"), its lecturer told too. An extra session's week is not moved
     * to a later week: it is dropped, and a request left with no week from
     * today on is closed (ScheduleRequestModel::closeIfOver()).
     */
    private function cancelDuties(PDO $pdo, array $duties, string $by): void
    {
        $model    = new DutyModel();
        $sessions = [];
        foreach ($duties as $d) {
            $duty = $model->find($d['id']);
            if ($duty === null) {
                continue;
            }
            $model->cancel($pdo, $duty, $by, 'calendar change');     // tells the people on it
            WorkloadNotifier::queue($duty['requester'], $duty['session_request'] !== null ? 'Extra session cancelled' : 'Duty cancelled',
                WorkloadNotifier::dutyLine($duty) . ' — ' . $d['why'] . ' (the academic calendar changed)', 'warning');
            if ($duty['session_request'] !== null) {
                $sessions[$duty['session_request']] = true;
            }
        }
        foreach (array_keys($sessions) as $id) {
            (new ScheduleRequestModel())->closeIfOver($pdo, $id);
        }
    }

    /** Request dates that are no longer teaching days go; a request left with no date is cancelled. */
    private function dropRequestDates(PDO $pdo, array $lost): void
    {
        $delete = $pdo->prepare("DELETE FROM duty_request_dates WHERE request_id = :id AND duty_date = :date");
        $byRequest = [];
        foreach ($lost as $r) {
            $delete->execute(['id' => $r['id'], 'date' => $r['date']]);
            $byRequest[$r['id']][] = $r;
        }
        foreach ($byRequest as $id => $rows) {
            $left = (int) $this->one($pdo, "SELECT COUNT(*) FROM duty_request_dates WHERE request_id = ? AND duty_date >= ?", [$id, Clock::today()]);
            $dates = implode(', ', array_map(fn($r) => (new DateTimeImmutable($r['date']))->format('D j M'), $rows));
            if ($left === 0) {
                $pdo->prepare(
                    "UPDATE duty_requests SET status = 'cancelled', decided_at = :now,
                            decision_note = 'Its dates are no longer teaching days: the academic calendar changed.'
                     WHERE id = :id AND status = 'pending'"
                )->execute(['now' => Clock::nowSql(), 'id' => $id]);
            }
            $line = '"' . $rows[0]['title'] . '": ' . $dates . ($left === 0
                ? ' are no longer teaching days, so the request was cancelled (the academic calendar changed).'
                : ' removed from the request: no longer teaching days (the academic calendar changed).');
            foreach (array_unique([$rows[0]['requester'], $rows[0]['sent_by']]) as $code) {
                WorkloadNotifier::queue($code, $left === 0 ? 'Duty request cancelled' : 'Duty request dates removed', $line, 'warning');
            }
        }
    }

    /** Leave days on closed days go; a leave left with no day is deleted, else its dates are re-set. */
    private function dropLeaveDays(PDO $pdo, array $lost): void
    {
        $delete = $pdo->prepare("DELETE FROM leave_days WHERE leave_id = :id AND leave_date = :date");
        $byLeave = [];
        foreach ($lost as $l) {
            $delete->execute(['id' => $l['leave_id'], 'date' => $l['date']]);
            $byLeave[$l['leave_id']][] = $l;
        }
        foreach ($byLeave as $id => $rows) {
            $range = $pdo->prepare("SELECT MIN(leave_date), MAX(leave_date) FROM leave_days WHERE leave_id = ?");
            $range->execute([$id]);
            [$from, $to] = $range->fetch(PDO::FETCH_NUM);
            if ($from === null) {
                $pdo->prepare("DELETE FROM leave_requests WHERE id = ?")->execute([$id]);
            } else {
                $pdo->prepare("UPDATE leave_requests SET start_date = ?, end_date = ? WHERE id = ?")->execute([$from, $to, $id]);
            }
            foreach ($rows as $l) {
                $line = 'Your leave on ' . (new DateTimeImmutable($l['date']))->format('D j M') . ' was removed: ' . $l['why']
                      . ' Nobody works then, so no leave is needed (the academic calendar changed).';
                WorkloadNotifier::queue($l['requester'], 'Leave day removed', $line, 'info');
                WorkloadNotifier::queue($l['cover'], 'Leave cover no longer needed',
                    'You no longer need to cover ' . $l['requester_name'] . ' on ' . (new DateTimeImmutable($l['date']))->format('D j M')
                    . ': ' . $l['why'], 'info');
            }
        }
    }

    /** Every active academic staff member: what changed, in one line. */
    private function tellEveryone(array $term, array $p): void
    {
        $line = TermModel::label($term) . "'s academic calendar changed: {$p['teaching_weeks']} teaching weeks, teaching ends "
              . (new DateTimeImmutable($p['teaching_end']))->format('D j M Y') . ', the semester ends '
              . (new DateTimeImmutable($p['term_end']))->format('D j M Y') . '.';
        $codes = Database::getConnection()->query(
            "SELECT code FROM staff WHERE role = 'academic_staff' AND status = 'active'"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($codes as $code) {
            WorkloadNotifier::queue($code, 'Academic calendar changed', $line, 'info');
        }
    }

    private function one(PDO $pdo, string $sql, array $params): mixed
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }
}
