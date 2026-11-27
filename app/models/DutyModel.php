<?php

namespace app\models;

use app\core\Database;
use PDO;

// DutyModel: the Duty Scheduler (Workload → This week / Requests / Who's free).
//
// Two jobs:
//   1. the TIME RULES every part of the scheduler shares (constants and
//      slotsFor() below, Phase 2);
//   2. the duty tables: duties (046) and who is on each one,
//      duty_assignments (047).
//      Reads:  between() / find()  one duty in exactly the shape
//              WorkloadPrototypeData::duties() had, so js/scheduler.js
//              keeps working, plus the keys the server needs.
//      Writes: addAssignment() / removeAssignment()  put someone on a duty
//              or take them off, and write the History row for it;
//              releaseFuture()  takes a deactivated member off every duty
//              from today on.
//      The writes take the caller's PDO and never open a transaction: the
//      controller (coordinator/DutiesController) opens one around a whole
//      action, so e.g. a cover swap's remove + add happen together or not at
//      all. Same pattern as CourseWorkloadModel's doAssign()/doUnassign().
//
// The teaching day, the same rules the Timetable Officer's session form uses
// (timetable_officer/TimetableSessionsController DAY_START / LUNCH / DAY_END):
//   - nothing starts before 8 AM
//   - 12–1 PM is the lunch break: nothing runs in it
//   - everything ends by 5 PM
// So the day has 8 one-hour slots: 8-9 … 11-12, then 1-2 … 4-5.
//
// The database stores times as hours (start_hour 13, duration_hours 2) and
// the page shows slot labels ('1-2', '2-3'). SLOT_HOURS converts between them.
class DutyModel
{
    public const DAY_START = 8;   // first hour of the day (8 AM)
    public const LUNCH     = 12;  // the 12–1 PM hour: never a slot
    public const DAY_END   = 17;  // everything ends by 5 PM

    /** The day's slots, in order. These are the columns of Who's free. */
    public const SLOTS = ['8-9', '9-10', '10-11', '11-12', '1-2', '2-3', '3-4', '4-5'];

    /** Slot label => the 24-hour clock hour it starts at. */
    public const SLOT_HOURS = [
        '8-9'   => 8,
        '9-10'  => 9,
        '10-11' => 10,
        '11-12' => 11,
        '1-2'   => 13,
        '2-3'   => 14,
        '3-4'   => 15,
        '4-5'   => 16,
    ];

    /** Weekday key (as stored in day_of_week) => name shown on the page. */
    public const WEEKDAYS = [
        'mon' => 'Monday',
        'tue' => 'Tuesday',
        'wed' => 'Wednesday',
        'thu' => 'Thursday',
        'fri' => 'Friday',
    ];

    /**
     * The slot labels a time block covers.
     * slotsFor(10, 2) => ['10-11', '11-12']
     * An hour with no slot (the 12 o'clock lunch hour, or anything outside
     * 8 AM–5 PM) is skipped, so slotsFor(11, 3) => ['11-12', '1-2'].
     */
    public static function slotsFor(int $start, int $duration): array
    {
        $labelOf = array_flip(self::SLOT_HOURS);   // 13 => '1-2'

        $labels = [];
        for ($hour = $start; $hour < $start + $duration; $hour++) {
            if (isset($labelOf[$hour])) {
                $labels[] = $labelOf[$hour];
            }
        }
        return $labels;
    }

    // ------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------

    /**
     * Every duty dated $from..$to (inclusive), in date and start-time order.
     * One duty:
     *   ['id' => '9b1e…', 'requester' => 'DSC', 'requester_name' => 'Dr. Sarah Chen',
     *    'course' => 'CS1101', 'course_name' => 'Introduction to Programming',
     *    'duty' => 'Programming Lab Assessment', 'room' => 'LAB-A',
     *    'date' => '2026-11-23', 'slots' => ['10-11', '11-12'],
     *    'start_hour' => 10, 'duration_hours' => 2, 'headcount' => 3,
     *    'assigned' => ['TMF', 'MEM', 'MNA'],
     *    'via' => {'TMF': {'how': 'auto', 'note': ''}, …},
     *    'week_no' => 1, 'weeks' => 1, 'series' => null]
     * `assigned` and `via` list people in the order they were put on it.
     *
     * @param string $from 'YYYY-MM-DD'
     * @param string $to   'YYYY-MM-DD'
     */
    public function between(string $from, string $to): array
    {
        return $this->fetch('d.duty_date BETWEEN :from AND :to', ['from' => $from, 'to' => $to]);
    }

    /** One duty by its id, in the same shape, or null if there is none. */
    public function find(string $id): ?array
    {
        $rows = $this->fetch('d.id = :id', ['id' => $id]);
        return $rows[0] ?? null;
    }

    /**
     * The shared query behind between() and find(). $where is always one of
     * the two fixed strings above, never user input; the VALUES go in
     * $params, so the query stays a prepared statement.
     */
    private function fetch(string $where, array $params): array
    {
        $pdo = Database::getConnection();

        // 1. The duties, with the course title and the requester's name.
        $stmt = $pdo->prepare(
            "SELECT d.id, d.request_id, d.requester_code, r.name AS requester_name,
                    d.course_code, c.title AS course_name, d.title, d.room_code,
                    d.duty_date, d.start_hour, d.duration_hours, d.headcount,
                    d.week_no, d.weeks
             FROM duties d
             JOIN courses c ON c.code = d.course_code
             JOIN staff   r ON r.code = d.requester_code
             WHERE $where
             ORDER BY d.duty_date, d.start_hour, d.id"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return [];
        }

        // 2. Who is on them. One placeholder per duty id (:d0, :d1, …), so
        // every id is still bound as a value, never pasted into the SQL.
        $placeholders = [];
        $ids = [];
        foreach ($rows as $i => $r) {
            $placeholders[] = ':d' . $i;
            $ids['d' . $i] = $r['id'];
        }
        $stmt = $pdo->prepare(
            "SELECT duty_id, staff_code, how, note
             FROM duty_assignments
             WHERE duty_id IN (" . implode(', ', $placeholders) . ")
             ORDER BY assigned_at, staff_code"
        );
        $stmt->execute($ids);

        // duty id => [code, …] and duty id => [code => {how, note}]
        $assigned = [];
        $via = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $assigned[$a['duty_id']][] = $a['staff_code'];
            $via[$a['duty_id']][$a['staff_code']] = ['how' => $a['how'], 'note' => $a['note'] ?? ''];
        }

        $duties = [];
        foreach ($rows as $r) {
            $id = $r['id'];
            $duties[] = [
                'id'             => $id,
                'requester'      => $r['requester_code'],
                'requester_name' => $r['requester_name'],
                'course'         => $r['course_code'],
                'course_name'    => $r['course_name'],
                'duty'           => $r['title'],
                'room'           => $r['room_code'] ?? '',
                'date'           => $r['duty_date'],
                'slots'          => self::slotsFor((int) $r['start_hour'], (int) $r['duration_hours']),
                'start_hour'     => (int) $r['start_hour'],
                'duration_hours' => (int) $r['duration_hours'],
                'headcount'      => (int) $r['headcount'],
                'assigned'       => $assigned[$id] ?? [],
                // (object) so an empty list is sent as {} in JSON, not [].
                'via'            => (object) ($via[$id] ?? []),
                'week_no'        => (int) $r['week_no'],
                'weeks'          => (int) $r['weeks'],
                // The request this duty came from: the weeks of one weekly
                // request share it. Null for a duty created by hand.
                'series'         => $r['request_id'],
            ];
        }
        return $duties;
    }

    // ------------------------------------------------------------------
    // Writes. Each expects the caller's open transaction on $pdo.
    // ------------------------------------------------------------------

    /**
     * Puts $code on $duty and writes the History row.
     * $how: 'auto' | 'requested' | 'manual' | 'cover' | 'replacement'.
     * The caller has already checked they are not on it: a second INSERT for
     * the same person would break the primary key (duty_id, staff_code).
     *
     * @param array $duty a duty in the between()/find() shape
     */
    public function addAssignment(PDO $pdo, array $duty, string $code, string $how, string $note, string $actor): void
    {
        $pdo->prepare(
            "INSERT INTO duty_assignments (duty_id, staff_code, how, note, assigned_by)
             VALUES (:duty, :staff, :how, :note, :by)"
        )->execute([
            'duty'  => $duty['id'],
            'staff' => $code,
            'how'   => $how,
            'note'  => $note === '' ? null : $note,
            'by'    => $actor,
        ]);

        $this->logDutyEvent($duty, $code, $how, $note, $actor);
    }

    /**
     * Takes $code off $duty and writes a 'removed' History row with $note
     * (e.g. "removed by hand", "Sick leave — covered by MEQ"). Returns false,
     * and changes nothing, if they were not on it.
     */
    public function removeAssignment(PDO $pdo, array $duty, string $code, string $note, string $actor): bool
    {
        $del = $pdo->prepare("DELETE FROM duty_assignments WHERE duty_id = :duty AND staff_code = :staff");
        $del->execute(['duty' => $duty['id'], 'staff' => $code]);
        if ($del->rowCount() === 0) {
            return false;
        }

        $this->logDutyEvent($duty, $code, 'removed', $note, $actor);
        return true;
    }

    /**
     * For a deactivated account (called from CourseWorkloadModel::
     * releaseStaff()): takes $staff off every duty dated today or later.
     * Past duties keep them, because they did do those.
     */
    public function releaseFuture(PDO $pdo, string $staff, string $actor): void
    {
        $stmt = $pdo->prepare(
            "SELECT a.duty_id
             FROM duty_assignments a
             JOIN duties d ON d.id = a.duty_id
             WHERE a.staff_code = :staff AND d.duty_date >= CURDATE()"
        );
        $stmt->execute(['staff' => $staff]);

        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $dutyId) {
            $duty = $this->find($dutyId);
            $this->removeAssignment($pdo, $duty, $staff, 'account deactivated', $actor);
        }
    }

    /**
     * One kind = 'duty' History row. The event is dated on the DUTY's date,
     * not today, so History files it under the week the duty happens in.
     * The course, lecturer, title and time are copied in, so the row still
     * reads correctly if the duty is changed or deleted later.
     */
    private function logDutyEvent(array $duty, string $code, string $how, string $note, string $actor): void
    {
        (new AllocationLogModel())->record([
            'kind'           => 'duty',
            'event_date'     => $duty['date'],
            'staff_code'     => $code,
            'how'            => $how,
            'note'           => $note === '' ? null : $note,
            'course_code'    => $duty['course'],
            'course_name'    => $duty['course_name'],
            'lecturer_code'  => $duty['requester'],
            'lecturer_name'  => $duty['requester_name'],
            'title'          => $duty['duty'],
            'start_hour'     => $duty['start_hour'],
            'duration_hours' => $duty['duration_hours'],
            'duty_id'        => $duty['id'],
            'actor_code'     => $actor,
        ]);
    }
}
