<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use app\core\Uuid;
use app\services\WorkloadNotifier;
use PDO;

// DutyModel: the Duty Scheduler (Workload → This week / Requests / Who's free).
//
// Two jobs:
//   1. the TIME RULES every part of the scheduler shares (constants and
//      slotsFor() below, Phase 2);
//   2. the duty tables: duties (046) and who is on each one,
//      duty_assignments (047).
//      Reads:  between() / find()  one duty in the shape js/scheduler.js
//              draws (it began as the prototype's fixture shape), plus
//              the keys the server needs.
//      Writes: create()  a new duty (by hand, or one week of an approved
//              request);
//              cancel()  an upcoming duty is called off: a 'cancelled'
//              History row for everyone on it, then the duty is deleted;
//              addAssignment() / removeAssignment()  put someone on a duty
//              or take them off, and write the History row for it;
//              releaseFuture()  takes a deactivated member off every duty
//              from today on.
//      Each write also queues a notification for the person it affects
//      (WorkloadNotifier); the controller sends them after the commit.
//      The writes take the caller's PDO and never open a transaction: the
//      controller (coordinator/DutyBoardController, coordinator/DutyDecisionsController) opens one around a whole
//      action, so e.g. a cover swap's remove + add happen together or not at
//      all. Same pattern as AllocationWriter's doAssign()/doUnassign().
//
// PER TERM (Phase 8, 2026-11-28): every duty belongs to a semester term
// (duties.term_id, terms 030). create() puts a new duty in the CURRENT term;
// cancel() / addAssignment() / removeAssignment() refuse a duty of any other
// term (assertCurrent(): \DomainException, which the controller turns into a
// 409), so a past term's duties never change. The reads stay by DATE (the
// board and the calendars ask for a week), and every duty carries its term,
// which its History rows copy.
//
// The teaching day, the rules the Timetable Officer's session form uses
// (timetable_officer/TimetableSessionsController DAY_START / LUNCH), except
// the end: the officer's classes may run to 7 PM (Phase E, real evening
// classes), duties and schedule requests still end by 5 PM:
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
     *    'week_no' => 1, 'weeks' => 1, 'series' => null,
     *    'term_id' => '…202611', 'term_label' => 'Semester 1 2026/27']
     * `assigned` and `via` list people in the order they were put on it.
     *
     * @param string $from 'YYYY-MM-DD'
     * @param string $to   'YYYY-MM-DD'
     */
    public function between(string $from, string $to): array
    {
        return $this->fetch('d.duty_date BETWEEN :from AND :to', ['from' => $from, 'to' => $to]);
    }

    /**
     * $staff's duties dated $from..$to (their My Workload page), in the
     * between() shape plus how THEY got on it:
     *   [... duty keys ..., 'my_how' => 'cover', 'my_note' => 'covering MKO (Sick leave)']
     */
    public function forStaff(string $staff, string $from, string $to): array
    {
        $out = [];
        foreach ($this->between($from, $to) as $d) {
            if (!in_array($staff, $d['assigned'], true)) {
                continue;
            }
            $via = (array) $d['via'];
            $d['my_how']  = $via[$staff]['how'] ?? 'auto';
            $d['my_note'] = $via[$staff]['note'] ?? '';
            $out[] = $d;
        }
        return $out;
    }

    /**
     * $staff's duties dated $from..$to, for their own calendar (Part 2's
     * staff timetable). The same shape as TimetableSessionModel::
     * forStaffManager() plus the date, so the calendar can draw them next to
     * the timetable sessions:
     *   ['course_code' => 'CS2202', 'course_name' => 'SQL Lab Assessment',
     *    'day_of_week' => 'fri', 'start_hour' => 9, 'duration_hours' => 1,
     *    'session_type' => 'duty', 'date' => '2026-11-27', 'room' => 'LAB-A']
     * course_name carries the duty's title (that is what the cell shows).
     */
    public function calendarFor(string $staff, string $from, string $to): array
    {
        $out = [];
        foreach ($this->between($from, $to) as $d) {
            if (!in_array($staff, $d['assigned'], true)) {
                continue;
            }
            $out[] = [
                'course_code'    => $d['course'],
                'course_name'    => $d['duty'],
                'day_of_week'    => strtolower((new \DateTimeImmutable($d['date']))->format('D')),   // 'Fri' -> 'fri'
                'start_hour'     => $d['start_hour'],
                'duration_hours' => $d['duration_hours'],
                'session_type'   => 'duty',
                'date'           => $d['date'],
                'room'           => $d['room'],
            ];
        }
        return $out;
    }

    /** The date of the latest duty there is ('YYYY-MM-DD'), or null if there are none. */
    public function lastDate(): ?string
    {
        $date = Database::getConnection()->query("SELECT MAX(duty_date) FROM duties")->fetchColumn();
        return $date === null || $date === false ? null : $date;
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

        // 1. The duties, with the course title, the requester's name and the
        //    term they belong to.
        $stmt = $pdo->prepare(
            "SELECT d.id, d.request_id, d.schedule_request_id, d.requester_code, r.name AS requester_name,
                    d.course_code, c.title AS course_name, d.title, d.room_code,
                    d.duty_date, d.start_hour, d.duration_hours, d.headcount,
                    d.week_no, d.weeks, d.term_id, t.academic_year, t.semester,
                    q.group_no, q.group_size,
                    (SELECT COUNT(*) FROM duty_requests g WHERE g.group_id = q.group_id) AS group_count
             FROM duties d
             JOIN courses c ON c.code = d.course_code
             JOIN staff   r ON r.code = d.requester_code
             JOIN terms   t ON t.id = d.term_id
             LEFT JOIN duty_requests q ON q.id = d.request_id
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
                // request share it (a duty request, or an approved schedule
                // request, Phase C2). Null for a duty created by hand.
                'series'         => $r['request_id'] ?? $r['schedule_request_id'],
                // Set when it is a week of an approved extra session
                // (schedule request, 065): the requester teaches it.
                'session_request' => $r['schedule_request_id'],
                // Made from one group of a split class (duty_requests 051):
                // ['no' => 2, 'of' => 3, 'size' => 30], drawn "G2/3" on the
                // card. Null for anything else.
                'group'          => $r['group_no'] === null ? null
                    : ['no' => (int) $r['group_no'], 'of' => (int) $r['group_count'], 'size' => $r['group_size'] === null ? null : (int) $r['group_size']],
                'term_id'        => $r['term_id'],
                'term_label'     => TermModel::label($r),
            ];
        }
        return $duties;
    }

    // ------------------------------------------------------------------
    // Writes. Each expects the caller's open transaction on $pdo.
    // ------------------------------------------------------------------

    /**
     * Saves a new duty and returns it in the between()/find() shape, with
     * nobody on it yet. $d:
     *   ['request_id' => null or the request's id, 'requester' => 'PRM',
     *    'schedule_request_id' => (optional) the approved schedule request it is a week of,
     *    'course' => 'CS2201', 'title' => 'Lab Test', 'room' => 'LAB-A' or '',
     *    'date' => '2026-12-01', 'start_hour' => 10, 'duration_hours' => 2,
     *    'headcount' => 3, 'week_no' => 1, 'weeks' => 1]
     * A duty added by hand has no request (request_id null, week 1 of 1).
     * The caller has checked the values; the CHECKs in 046 (8 AM to 5 PM,
     * not through 12-1) refuse anything that slips through.
     * The duty goes into the CURRENT term.
     * @throws \DomainException no published term
     */
    public function create(PDO $pdo, array $d, string $actor): array
    {
        $term = TermModel::current();
        TermModel::assertWritable($term);

        $id = Uuid::v4();
        $pdo->prepare(
            "INSERT INTO duties (id, term_id, request_id, schedule_request_id, requester_code, course_code, title, room_code,
                                 duty_date, start_hour, duration_hours, headcount, week_no, weeks, created_by)
             VALUES (:id, :term, :request, :schedreq, :requester, :course, :title, :room,
                     :date, :start, :duration, :headcount, :week_no, :weeks, :by)"
        )->execute([
            'id'        => $id,
            'term'      => $term['id'],
            'request'   => $d['request_id'],
            'schedreq'  => $d['schedule_request_id'] ?? null,
            'requester' => $d['requester'],
            'course'    => $d['course'],
            'title'     => $d['title'],
            'room'      => $d['room'] === '' ? null : $d['room'],
            'date'      => $d['date'],
            'start'     => $d['start_hour'],
            'duration'  => $d['duration_hours'],
            'headcount' => $d['headcount'],
            'week_no'   => $d['week_no'],
            'weeks'     => $d['weeks'],
            'by'        => $actor,
        ]);

        // Read back through the same connection, so the new row is visible
        // inside the caller's transaction.
        return $this->find($id);
    }

    /**
     * Calls off an upcoming duty. Everyone on it gets a History row with
     * how = 'cancelled' (so History shows "cancelled", never a duty that was
     * done), then the duty is deleted; its duty_assignments rows go with it
     * (ON DELETE CASCADE). Returns the codes of the people who were on it,
     * so the controller can tell them. $note is the History row's note
     * ('calendar change' when the academic calendar closed that day).
     * @throws \DomainException the duty is not in the current term
     */
    public function cancel(PDO $pdo, array $duty, string $actor, string $note = 'duty cancelled'): array
    {
        self::assertCurrent($duty);
        foreach ($duty['assigned'] as $code) {
            $this->logDutyEvent($duty, $code, 'cancelled', $note, $actor);
            WorkloadNotifier::queue($code, 'Duty cancelled', WorkloadNotifier::dutyLine($duty), 'warning');
        }
        $pdo->prepare("DELETE FROM duties WHERE id = :id")->execute(['id' => $duty['id']]);
        return $duty['assigned'];
    }

    /**
     * The ids of $requestId's duties dated $from or later, in date order:
     * "this and the remaining weeks" of a weekly request. $requestId is a
     * duty request's or a schedule request's id (the `series` key); both are
     * UUIDs, so one can never match the other's column.
     */
    public function seriesFrom(string $requestId, string $from): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT id FROM duties
             WHERE (request_id = :request OR schedule_request_id = :request2) AND duty_date >= :from
             ORDER BY duty_date, start_hour"
        );
        $stmt->execute(['request' => $requestId, 'request2' => $requestId, 'from' => $from]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Puts $code on $duty and writes the History row.
     * $how: 'auto' | 'requested' | 'manual' | 'cover' | 'replacement'
     * (History also gets 'removed' and 'cancelled', from the methods below).
     * The caller has already checked they are not on it: a second INSERT for
     * the same person would break the primary key (duty_id, staff_code).
     *
     * @param array $duty a duty in the between()/find() shape
     * @throws \DomainException the duty is not in the current term
     */
    public function addAssignment(PDO $pdo, array $duty, string $code, string $how, string $note, string $actor): void
    {
        self::assertCurrent($duty);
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
        WorkloadNotifier::queue($code, 'Duty assigned', WorkloadNotifier::dutyLine($duty) . ($note === '' ? '' : ' — ' . $note));
    }

    /**
     * Takes $code off $duty and writes a 'removed' History row with $note
     * (e.g. "removed by hand", "Sick leave — covered by MEQ"). Returns false,
     * and changes nothing, if they were not on it.
     * @throws \DomainException the duty is not in the current term
     */
    public function removeAssignment(PDO $pdo, array $duty, string $code, string $note, string $actor): bool
    {
        self::assertCurrent($duty);
        $del = $pdo->prepare("DELETE FROM duty_assignments WHERE duty_id = :duty AND staff_code = :staff");
        $del->execute(['duty' => $duty['id'], 'staff' => $code]);
        if ($del->rowCount() === 0) {
            return false;
        }

        $this->logDutyEvent($duty, $code, 'removed', $note, $actor);
        WorkloadNotifier::queue($code, 'Taken off a duty', WorkloadNotifier::dutyLine($duty) . ($note === '' ? '' : ' — ' . $note), 'warning');
        return true;
    }

    /**
     * For a deactivated account (called from CourseWorkloadModel::
     * releaseStaff()): takes $staff off every duty of the current term dated
     * today or later. Past duties keep them, because they did do those, and
     * so do other terms' duties (those cannot be changed). With no published
     * term there is nothing to release.
     */
    public function releaseFuture(PDO $pdo, string $staff, string $actor): void
    {
        $term = TermModel::current();
        if ($term === null) {
            return;
        }
        $stmt = $pdo->prepare(
            "SELECT a.duty_id
             FROM duty_assignments a
             JOIN duties d ON d.id = a.duty_id
             WHERE a.staff_code = :staff AND d.term_id = :term AND d.duty_date >= :today"
        );
        $stmt->execute(['staff' => $staff, 'term' => $term['id'], 'today' => Clock::today()]);

        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $dutyId) {
            $duty = $this->find($dutyId);
            $this->removeAssignment($pdo, $duty, $staff, 'account deactivated', $actor);
        }
    }

    /**
     * The guard for changing a duty: there must be a published term (the
     * shared TermModel::assertWritable()), and the duty must belong to it.
     * A past term's duty is never changed, even one dated in the future.
     * @throws \DomainException
     */
    private static function assertCurrent(array $duty): void
    {
        $term = TermModel::current();
        TermModel::assertWritable($term);
        if ($duty['term_id'] !== $term['id']) {
            throw new \DomainException('This duty belongs to ' . $duty['term_label']
                . ', not the current semester, so it can\'t be changed.');
        }
    }

    /**
     * One kind = 'duty' History row, filed under the duty's own term. The
     * event is dated on the DUTY's date, not today, so History files it under
     * the week the duty happens in.
     * The course, lecturer, title and time are copied in, so the row still
     * reads correctly if the duty is changed or deleted later.
     */
    private function logDutyEvent(array $duty, string $code, string $how, string $note, string $actor): void
    {
        (new AllocationLogModel())->record([
            'term_id'        => $duty['term_id'],
            'term_label'     => $duty['term_label'],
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
