<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use app\core\Uuid;
use DateTimeImmutable;
use PDO;
use PDOException;

// LeaveRequestModel: leave_requests + leave_days (migration 009).
//
// Leave is approved on paper outside the system, so there is no approval
// step here: a request is recorded as soon as it is saved. It counts as
// upcoming until its last day has passed, then as history.
//
// Staff side (instructor/LeaveController):
//   forRequester() read   create() create   updateUpcoming() update   deleteOwn() delete
//   dateProblems()   which days and hours may be taken (Phase 9 step 2): working
//                    days of the semester (AcademicCalendar), 8:00-17:00,
//                    never time that has already started
//   coverOptions()   per day: what the leave leaves uncovered (sessions,
//                    duties) and which colleagues are free to cover it
//   passedDays()     the days of a leave that have started: an edit keeps them
// My Workload overview (instructor/WorkloadController):
//   forRequester() + coveredBy() read — leave taken and covers owed
// Coordinator / In-Charge side (coordinator/LeaveRequestsController):
//   forInstructors() read — the Upcoming / History tabs of the Leave Requests page
//
// Every record comes back in one shape, with its per-day covers attached:
//   ['id', 'requester_code', 'requester_name', 'requester_rank', 'leave_type',
//    'start_date', 'end_date', 'time_from', 'time_to', 'reason', 'created_at',
//    'days' => [['date', 'cover_code', 'cover_name'], ...]]
//
// Clashes (two leaves on one day for one person, one person covering two
// leaves on one day) are enforced by unique keys on leave_days. conflicts()
// checks the same rules up front so the user gets a readable message; the
// keys stay as the backstop for two submissions racing each other.
class LeaveRequestModel
{
    public const TYPES = ['sick', 'other'];

    /** The teaching day, as everywhere in Workload (DutyModel: 8 AM - 5 PM). */
    public const DAY_START = '08:00';
    public const DAY_END = '17:00';

    /** Every request made by one staff member, newest first. */
    public function forRequester(string $code): array
    {
        return $this->fetch('WHERE r.requester_code = :code', ['code' => $code]);
    }

    /**
     * Leave that $code is covering on at least one day, newest first. `days`
     * still lists every day of the leave; the caller picks out the ones whose
     * cover_code is $code.
     */
    public function coveredBy(string $code): array
    {
        return $this->fetch(
            'WHERE r.id IN (SELECT leave_id FROM leave_days WHERE cover_code = :code)',
            ['code' => $code]
        );
    }

    /**
     * Every instructor's (junior's) request, newest first. Leave is for
     * instructors only, so a lecturer's row (none can be made any more)
     * is left out.
     */
    public function forInstructors(): array
    {
        return $this->fetch("WHERE s.academic_rank = 'junior'", []);
    }

    public function find(string $id): ?array
    {
        return $this->fetch('WHERE r.id = :id', ['id' => $id])[0] ?? null;
    }

    /**
     * Who may cover for $code: active academic staff of the same rank,
     * excluding $code. Also the whitelist the controller validates against.
     */
    public function coverCandidates(string $code): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT code, name FROM staff
             WHERE role = 'academic_staff' AND status = 'active' AND code <> :code
               AND academic_rank = (SELECT academic_rank FROM staff WHERE code = :code2)
             ORDER BY name"
        );
        $stmt->execute(['code' => $code, 'code2' => $code]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Why these leave days or hours can't be taken, in words; [] when they can.
     * $dates are the NEW days (an edit's days that have started are not
     * checked again: passedDays()). $term is the current one (null: none is
     * published). $now is the Clock's (app\core\Clock::now()).
     * Per day:
     *   - not before today;
     *   - a working day of the semester (AcademicCalendar): a weekday of a
     *     teaching, study leave, exam or evaluation week, not a holiday, from
     *     its start to its last day. A break or a holiday needs no leave;
     *   - today: the leave must not have started (a full day starts at 8:00;
     *     a part-day one at its start time).
     * The hours, if given: inside 8:00-17:00 (the times are checked as HH:MM
     * by the controller first).
     */
    public function dateProblems(?array $term, array $dates, ?string $timeFrom, ?string $timeTo, DateTimeImmutable $now): array
    {
        if ($dates === []) {
            return [];                              // nothing new to check (an edit of the started days only)
        }
        if ($term === null) {
            return ["No semester is published, so leave can't be recorded yet."];
        }
        $out = [];
        if ($timeFrom !== null && ($timeFrom < self::DAY_START || $timeTo > self::DAY_END)) {
            $out[] = 'Leave hours must be inside the teaching day, 8:00 to 17:00.';
        }
        $today = $now->format('Y-m-d');
        $clock = $now->format('H:i');
        foreach ($dates as $date) {
            $label = (new DateTimeImmutable($date))->format('D j M');
            if ($date < $today) {
                $out[] = "$label has passed.";
                continue;
            }
            $why = AcademicCalendar::whyNot($term, $date, 'working');
            if ($why !== null) {
                $week = AcademicCalendar::week($term, $date);
                $closed = $week !== null && (int) (new DateTimeImmutable($date))->format('N') <= 5;   // a holiday, a break
                $out[] = $why . ($closed ? ' Nobody works then, so no leave is needed.' : '');
                continue;
            }
            if ($date === $today && ($timeFrom ?? self::DAY_START) <= $clock) {
                $out[] = $timeFrom === null
                    ? "Today's working day started at 8:00: choose hours still ahead, or a later day."
                    : "$timeFrom has already passed today: start later, or choose a later day.";
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * The days of $record that have started by $now, so an edit keeps them as
     * they were: every day before today, and today once its leave has begun
     * (8:00 for a full day, else its start time). ['YYYY-MM-DD' => cover code].
     */
    public function passedDays(array $record, DateTimeImmutable $now): array
    {
        $today = $now->format('Y-m-d');
        $started = ($record['time_from'] ?? self::DAY_START) <= $now->format('H:i');
        $out = [];
        foreach ($record['days'] as $d) {
            if ($d['date'] < $today || ($d['date'] === $today && $started)) {
                $out[$d['date']] = $d['cover_code'];
            }
        }
        return $out;
    }

    /**
     * For each of $dates: what $me's leave would leave uncovered, and who may
     * cover it.
     *   [['date' => '2026-07-14', 'label' => 'Tue 14 Jul',
     *     'covering' => [['what' => 'CS2201 lab', 'from' => 8, 'to' => 10], …],   (their sessions and duties in the leave hours)
     *     'options'  => [['code', 'name', 'available' => bool, 'why' => null | 'Busy in their own sessions, 8–10'], …]], …]
     * Every colleague of the same rank (coverCandidates()) is listed; one is
     * NOT available if they are paused, on leave that day, already covering
     * someone that day, or busy at any of the covered hours: in their own
     * sessions (a teaching day; Who's free's rule, AvailabilityModel::grid())
     * or on a duty. A day with nothing to cover still needs a cover; then only
     * the leave and covering rules apply. $ignoreLeave: the leave being edited.
     * A session counts whole: if the leave overlaps part of it (9:30-12:00 and
     * a lab 8-10), the cover takes the whole session, so they must be free for
     * all of it.
     */
    public function coverOptions(string $me, array $dates, ?string $timeFrom, ?string $timeTo, ?string $ignoreLeave = null): array
    {
        $term = TermModel::current();
        // Real dates only: createFromFormat() alone would read 2026-02-30 as 2 Mar.
        $dates = array_values(array_unique(array_filter($dates, function ($d) {
            $p = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $d);
            return $p !== false && $p->format('Y-m-d') === $d;
        })));
        sort($dates);
        if ($term === null || $dates === []) {
            return [];
        }
        $hourOf = fn(string $hhmm) => (int) substr($hhmm, 0, 2) + (int) substr($hhmm, 3, 2) / 60;
        $leaveFrom = $timeFrom === null ? 8.0 : $hourOf($timeFrom);
        $leaveTo = $timeTo === null ? 17.0 : $hourOf($timeTo);

        $workload = new CourseWorkloadModel();
        $roster = $workload->roster();
        $grid = (new AvailabilityModel())->grid($roster, $workload->courses($term), $term);
        $paused = array_column(array_filter($roster, fn($s) => $s['paused']), 'code');
        $names = array_column($roster, 'name', 'code');
        $mySessions = $workload->sessionsForInstructor($me, $term);
        $duties = (new DutyModel())->between($dates[0], end($dates));

        // Who is on leave, and who is covering whom, on these dates (other leave than $ignoreLeave).
        $in = implode(',', array_fill(0, count($dates), '?'));
        $stmt = Database::getConnection()->prepare(
            "SELECT leave_date, requester_code, cover_code FROM leave_days
             WHERE leave_id <> ? AND leave_date IN ($in)"
        );
        $stmt->execute(array_merge([$ignoreLeave ?? ''], $dates));
        $onLeave = [];
        $covering = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $onLeave[$r['leave_date']][$r['requester_code']] = true;
            $covering[$r['leave_date']][$r['cover_code']] = $r['requester_code'];
        }

        $hours = fn(float $a, float $b) => self::hourLabel($a) . '–' . self::hourLabel($b);
        $out = [];
        foreach ($dates as $date) {
            $day = strtolower((new DateTimeImmutable($date))->format('D'));
            $teaching = AcademicCalendar::isTeachingDay($term, $date);

            // What needs covering: their sessions (on a teaching day) and duties, inside the leave hours.
            $items = [];
            if ($teaching) {
                foreach ($mySessions as $s) {
                    $a = (int) $s['start_hour'];
                    $b = $a + (int) $s['duration_hours'];
                    if ($s['day_of_week'] === $day && $a < $leaveTo && $b > $leaveFrom) {
                        $items[] = ['what' => $s['course_code'] . ' ' . $s['session_type'], 'from' => $a, 'to' => $b];
                    }
                }
            }
            foreach ($duties as $d) {
                $a = (int) $d['start_hour'];
                $b = $a + (int) $d['duration_hours'];
                if ($d['date'] === $date && in_array($me, $d['assigned'], true) && $a < $leaveTo && $b > $leaveFrom) {
                    $items[] = ['what' => 'Duty: ' . $d['duty'], 'from' => $a, 'to' => $b];
                }
            }
            $slots = [];
            foreach ($items as $it) {
                $slots = array_merge($slots, DutyModel::slotsFor($it['from'], $it['to'] - $it['from']));
            }
            $slots = array_values(array_unique($slots));

            $options = [];
            foreach ($this->coverCandidates($me) as $c) {
                $code = $c['code'];
                $why = null;
                if (in_array($code, $paused, true)) {
                    $why = 'Temporarily paused';
                } elseif (isset($onLeave[$date][$code])) {
                    $why = 'On leave that day';
                } elseif (isset($covering[$date][$code])) {
                    $why = 'Already covering ' . ($names[$covering[$date][$code]] ?? $covering[$date][$code]);
                } elseif ($slots !== []) {
                    // Their own sessions (Who's free's rule), on a teaching day.
                    $free = $grid[$code][$day] ?? DutyModel::SLOTS;
                    $busy = $teaching ? array_values(array_diff($slots, $free)) : [];
                    if ($busy !== []) {
                        $why = 'Busy in their own sessions then (' . implode(', ', array_map([self::class, 'slotLabel'], $busy)) . ')';
                    } else {
                        foreach ($duties as $d) {
                            if ($d['date'] === $date && in_array($code, $d['assigned'], true) && array_intersect($d['slots'], $slots)) {
                                $why = 'On a duty then: ' . $d['duty'] . ' (' . $hours((int) $d['start_hour'], (int) $d['start_hour'] + (int) $d['duration_hours']) . ')';
                                break;
                            }
                        }
                    }
                }
                $options[] = ['code' => $code, 'name' => $c['name'], 'available' => $why === null, 'why' => $why];
            }
            // The free ones first, then by name.
            usort($options, fn($x, $y) => [!$x['available'], $x['name']] <=> [!$y['available'], $y['name']]);

            $out[] = [
                'date'     => $date,
                'label'    => (new DateTimeImmutable($date))->format('D j M'),
                'covering' => array_map(fn($it) => $it + ['hours' => $hours($it['from'], $it['to'])], $items),
                'options'  => $options,
            ];
        }
        return $out;
    }

    /** 8 -> '8:00', 13 -> '13:00', 9.5 -> '9:30'. */
    private static function hourLabel(float $h): string
    {
        return (int) $h . ':' . str_pad((string) (int) round(($h - (int) $h) * 60), 2, '0', STR_PAD_LEFT);
    }

    /** '1-2' -> '13:00–14:00' (a slot, in the 24-hour clock the form uses). */
    private static function slotLabel(string $slot): string
    {
        $start = DutyModel::SLOT_HOURS[$slot];
        return self::hourLabel($start) . '–' . self::hourLabel($start + 1);
    }

    /**
     * Readable reasons $days cannot be booked by $me; [] when they can.
     * $days = [['date' => 'Y-m-d', 'cover_code' => 'ABC'], ...].
     * $ignoreId is the request being edited, so it does not clash with itself.
     *
     * Checks, per date: $me is not already on leave, $me is not covering
     * someone, the cover is not covering someone else, the cover is not on
     * leave.
     */
    public function conflicts(string $me, array $days, ?string $ignoreId = null): array
    {
        $coverOn = array_column($days, 'cover_code', 'date');
        $dates = array_keys($coverOn);
        $in = implode(',', array_fill(0, count($dates), '?'));

        $stmt = Database::getConnection()->prepare(
            "SELECT d.leave_date, d.requester_code, d.cover_code,
                    rq.name AS requester_name, cv.name AS cover_name
             FROM leave_days d
             JOIN staff rq ON rq.code = d.requester_code
             JOIN staff cv ON cv.code = d.cover_code
             WHERE d.leave_id <> ? AND d.leave_date IN ($in)"
        );
        $stmt->execute(array_merge([$ignoreId ?? ''], $dates));

        $problems = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $on = date('D j M', strtotime($row['leave_date']));
            $cover = $coverOn[$row['leave_date']];

            if ($row['requester_code'] === $me) {
                $problems[] = "You already have leave on {$on}.";
            }
            if ($row['cover_code'] === $me) {
                $problems[] = "You are covering {$row['requester_name']} on {$on}.";
            }
            if ($row['cover_code'] === $cover) {
                $problems[] = "{$row['cover_name']} is already covering {$row['requester_name']} on {$on}.";
            }
            if ($row['requester_code'] === $cover) {
                $problems[] = "{$row['requester_name']} is on leave on {$on}.";
            }
        }
        return array_values(array_unique($problems));
    }

    /**
     * Records a request and its days in one transaction; returns the new id.
     * A clash that slipped past conflicts() surfaces as a PDOException with
     * SQLSTATE 23000 — the caller turns that into a 409.
     *
     * $d = ['leave_type', 'reason', 'time_from', 'time_to'] (reason and the
     * times may be null). $days must be sorted by date.
     */
    public function create(string $me, array $d, array $days): string
    {
        $pdo = Database::getConnection();
        $id = Uuid::v4();

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                "INSERT INTO leave_requests
                    (id, requester_code, leave_type, start_date, end_date, time_from, time_to, reason)
                 VALUES (:id, :me, :type, :start, :end, :tf, :tt, :reason)"
            )->execute($this->requestParams($d, $days) + ['id' => $id, 'me' => $me]);

            $this->insertDays($pdo, $id, $me, $days);
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /**
     * Replaces a request's fields and days. Only the requester may do this,
     * and only until its last day (Phase 9: a leave that has started can
     * still change its later days; the controller keeps the started ones,
     * passedDays()); returns false otherwise. The row is locked first so two
     * edits of the same request cannot interleave.
     */
    public function updateUpcoming(string $id, string $me, array $d, array $days): bool
    {
        $pdo = Database::getConnection();

        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare(
                "SELECT 1 FROM leave_requests
                 WHERE id = :id AND requester_code = :me AND end_date >= :today FOR UPDATE"
            );
            $lock->execute(['id' => $id, 'me' => $me, 'today' => Clock::today()]);
            if (!$lock->fetchColumn()) {
                $pdo->rollBack();
                return false;
            }

            $pdo->prepare(
                "UPDATE leave_requests
                 SET leave_type = :type, start_date = :start, end_date = :end,
                     time_from = :tf, time_to = :tt, reason = :reason
                 WHERE id = :id"
            )->execute($this->requestParams($d, $days) + ['id' => $id]);

            $pdo->prepare("DELETE FROM leave_days WHERE leave_id = :id")->execute(['id' => $id]);
            $this->insertDays($pdo, $id, $me, $days);
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            throw $e;
        }
        return true;
    }

    /**
     * Cancel = delete. Only the requester's own request, and only before its
     * first day. leave_days go with it (ON DELETE CASCADE).
     */
    public function deleteOwn(string $id, string $me): bool
    {
        $stmt = Database::getConnection()->prepare(
            "DELETE FROM leave_requests
             WHERE id = :id AND requester_code = :me AND start_date > :today"
        );
        return $stmt->execute(['id' => $id, 'me' => $me, 'today' => Clock::today()]) && $stmt->rowCount() > 0;
    }

    // --- internals -----------------------------------------------------------

    private function requestParams(array $d, array $days): array
    {
        return [
            'type' => $d['leave_type'],
            'start' => $days[0]['date'],
            'end' => $days[count($days) - 1]['date'],
            'tf' => $d['time_from'],
            'tt' => $d['time_to'],
            'reason' => $d['reason'],
        ];
    }

    private function insertDays(PDO $pdo, string $id, string $me, array $days): void
    {
        $stmt = $pdo->prepare(
            "INSERT INTO leave_days (leave_id, requester_code, leave_date, cover_code)
             VALUES (:id, :me, :date, :cover)"
        );
        foreach ($days as $day) {
            $stmt->execute(['id' => $id, 'me' => $me, 'date' => $day['date'], 'cover' => $day['cover_code']]);
        }
    }

    /** Requests matching $where, each with its days attached. */
    private function fetch(string $where, array $params): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "SELECT r.id, r.requester_code, s.name AS requester_name, s.academic_rank AS requester_rank,
                    r.leave_type, r.start_date, r.end_date,
                    TIME_FORMAT(r.time_from, '%H:%i') AS time_from,
                    TIME_FORMAT(r.time_to, '%H:%i') AS time_to,
                    r.reason, r.created_at
             FROM leave_requests r
             JOIN staff s ON s.code = r.requester_code
             $where
             ORDER BY r.created_at DESC"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $ids = array_column($rows, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $dayStmt = $pdo->prepare(
            "SELECT d.leave_id, d.leave_date, d.cover_code, c.name AS cover_name
             FROM leave_days d
             JOIN staff c ON c.code = d.cover_code
             WHERE d.leave_id IN ($in)
             ORDER BY d.leave_date"
        );
        $dayStmt->execute($ids);

        $days = [];
        foreach ($dayStmt->fetchAll(PDO::FETCH_ASSOC) as $day) {
            $days[$day['leave_id']][] = [
                'date' => $day['leave_date'],
                'cover_code' => $day['cover_code'],
                'cover_name' => $day['cover_name'],
            ];
        }
        foreach ($rows as &$row) {
            $row['days'] = $days[$row['id']] ?? [];
        }
        unset($row);

        return $rows;
    }
}
