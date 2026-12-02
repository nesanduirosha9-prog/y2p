<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use app\services\WorkloadNotifier;
use PDO;

// ScheduleRequestModel: the Coordinator's side of the schedule requests
// (050, 064), Phase C. The staff side (create, edit, cancel) is Part 2's
// TimetableSessionModel (Phase B).
//
// An approved request runs in one room from a start Monday for N TEACHING
// weeks (a break in between is skipped, not counted), and in each of them
// only on teaching days. Those dated "occurrences" are worked out from the
// academic calendar (occurrences()) when the Coordinator approves, and each
// one from today on is saved as a DUTY linked to the request (065, Phase
// C2). From then on the duties are the sessions: the board staffs and
// cancels them like any duty, and everything that asks "when does it run"
// reads them (approvedBetween()), so a cancelled week is gone everywhere.
//
//   pending()          the term's requests waiting for a decision (Duties tab)
//   startWeeks()       the Mondays the Coordinator may start one on
//   occurrences()      the dated sessions a request would get
//   approvedBetween()  the approved requests' sessions (their duties) in a
//                      date range: the requester is busy then
//                      (DutyAllocator, Who's free, the staff calendar) and
//                      the room is taken (roomBusy(), GroupPlacer, duty rooms)
//   roomOptions()      the rooms an approval may pick, free or why not
//   approve() reject() the decision, each in one transaction with a row lock
//   closeIfOver()      after a board cancel: no session left -> 'cancelled'
//
// approve() and reject() return ['code' => 200 | 404 | 409 | 422, …], like
// TimetableSessionModel's request writes, so the controller has one reply().
class ScheduleRequestModel
{
    /** The room types a session type may use (GroupPlacer::DEFAULT_ROOMS: practicals in labs). */
    public const ROOM_TYPES = [
        'lecture'   => ['lecture_hall'],
        'tutorial'  => ['lecture_hall', 'lab'],
        'practical' => ['lab'],
        'lab'       => ['lab'],          // old rows (050's ENUM still has it)
    ];

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    /**
     * The term's pending requests, oldest first, each with its slots:
     *   ['id', 'requester', 'requester_name', 'course', 'course_name', 'year',
     *    'session_type', 'weeks', 'description', 'created_at', 'students',
     *    'slots' => [['day_of_week', 'start_hour', 'duration_hours', 'label'], …],
     *    'staff' => [['code', 'name'], …] (the instructors named, 065),
     *    'start_weeks' => startWeeks()]
     */
    public function pending(array $term): array
    {
        $rows = $this->fetch("r.term_id = :term AND r.status = 'pending'", ['term' => $term['id']]);
        $workload = new CourseWorkloadModel();
        foreach ($rows as &$r) {
            $r['students']    = $workload->course($term, $r['course'])['students'] ?? null;
            $r['start_weeks'] = self::startWeeks($term, $r['weeks']);
        }
        return $rows;
    }

    /** One request with its slots, or null. $lock: SELECT … FOR UPDATE (inside a transaction). */
    public function find(string $id, bool $lock = false): ?array
    {
        return $this->fetch('r.id = :id', ['id' => $id], $lock)[0] ?? null;
    }

    /**
     * Requests matching $where, with their slots. The slots are read in a
     * second query (one per request would be N+1).
     */
    private function fetch(string $where, array $params, bool $lock = false): array
    {
        $pdo  = Database::getConnection();
        $stmt = $pdo->prepare(
            "SELECT r.id, r.term_id, r.requester_code AS requester, s.name AS requester_name,
                    r.course_code AS course, c.title AS course_name, c.year_of_study AS year,
                    r.session_type, r.for_how_many_weeks AS weeks, r.description, r.status,
                    r.room_code AS room, r.starts_on, r.decided_by, r.decided_at, r.decision_note, r.created_at
             FROM timetable_schedule_requests r
             JOIN staff s   ON s.code = r.requester_code
             JOIN courses c ON c.code = r.course_code
             WHERE $where
             ORDER BY r.created_at, r.id" . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $ids  = array_column($rows, 'id');
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $slot = $pdo->prepare(
            "SELECT request_id, day_of_week, start_hour, duration_hours
             FROM timetable_schedule_request_slots
             WHERE request_id IN ($in)
             ORDER BY FIELD(day_of_week, 'mon', 'tue', 'wed', 'thu', 'fri'), start_hour"
        );
        $slot->execute($ids);
        $slots = [];
        foreach ($slot->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $one = ['day_of_week' => $s['day_of_week'], 'start_hour' => (int) $s['start_hour'],
                    'duration_hours' => (int) $s['duration_hours']];
            $slots[$s['request_id']][] = $one + ['label' => TimetableSessionModel::slotLabel($one)];
        }
        $named = $pdo->prepare(
            "SELECT n.request_id, n.staff_code AS code, s.name
             FROM timetable_schedule_request_staff n JOIN staff s ON s.code = n.staff_code
             WHERE n.request_id IN ($in)
             ORDER BY n.staff_code"
        );
        $named->execute($ids);
        $staff = [];
        foreach ($named->fetchAll(PDO::FETCH_ASSOC) as $n) {
            $staff[$n['request_id']][] = ['code' => $n['code'], 'name' => $n['name']];
        }
        foreach ($rows as &$r) {
            $r['weeks'] = (int) $r['weeks'];
            $r['year']  = (int) $r['year'];
            $r['slots'] = $slots[$r['id']] ?? [];
            $r['staff'] = $staff[$r['id']] ?? [];
        }
        return $rows;
    }

    /**
     * The Mondays a request for $weeks weeks may start on:
     *   [['monday' => '2026-11-30', 'number' => 7, 'runs' => 6], …]
     * Every teaching week whose Friday is today or later (the week has a day
     * left), as long as the request still fits in the term from it. When it
     * fits from none (fewer weeks are left than it asks for), only the first
     * is offered, and `runs` says how many weeks it will really get.
     */
    public static function startWeeks(array $term, int $weeks): array
    {
        $today = Clock::today();
        $left  = array_values(array_filter(AcademicCalendar::teachingWeeks($term), fn($w) => $w['friday'] >= $today));
        $out = [];
        foreach ($left as $i => $w) {
            $runs = min($weeks, count($left) - $i);
            if ($runs === $weeks || $i === 0) {
                $out[] = ['monday' => $w['from'], 'number' => $w['number'], 'runs' => $runs];
            }
        }
        return $out;
    }

    /**
     * The dated sessions of a request that starts on $startsOn and runs for
     * $weeks teaching weeks:
     *   [['date' => '2026-12-07', 'day_of_week' => 'mon', 'start_hour' => 15, 'duration_hours' => 1], …]
     * Break weeks are skipped (they don't count towards $weeks), and a day of
     * a teaching week that doesn't teach (a holiday) has no session.
     */
    public static function occurrences(array $term, string $startsOn, int $weeks, array $slots): array
    {
        $offset = ['mon' => 0, 'tue' => 1, 'wed' => 2, 'thu' => 3, 'fri' => 4];
        $out = [];
        $taken = 0;
        foreach (AcademicCalendar::teachingWeeks($term) as $w) {
            if ($w['from'] < $startsOn) {
                continue;
            }
            if ($taken++ === $weeks) {
                break;
            }
            $monday = new \DateTimeImmutable($w['from']);
            foreach ($slots as $s) {
                $date = $monday->modify('+' . $offset[$s['day_of_week']] . ' days')->format('Y-m-d');
                if (AcademicCalendar::isTeachingDay($term, $date)) {
                    $out[] = ['date' => $date, 'day_of_week' => $s['day_of_week'],
                              'start_hour' => (int) $s['start_hour'], 'duration_hours' => (int) $s['duration_hours']];
                }
            }
        }
        usort($out, fn($a, $b) => [$a['date'], $a['start_hour']] <=> [$b['date'], $b['start_hour']]);
        return $out;
    }

    /**
     * The approved requests' sessions dated $from..$to, in $term (the current
     * one when null; none without a published term): their duties (C2), so a
     * week the Coordinator cancelled is not here. The request's status is not
     * checked: a request whose remaining weeks were all cancelled is
     * 'cancelled', and its weeks that were held still show (past duties stay).
     *   [['request_id', 'duty_id', 'code' (the requester), 'requester_name', 'course', 'type',
     *     'room', 'date', 'start_hour', 'end_hour'], …]
     */
    public function approvedBetween(string $from, string $to, ?array $term = null): array
    {
        $term ??= TermModel::current();
        if ($term === null) {
            return [];
        }
        $stmt = Database::getConnection()->prepare(
            "SELECT d.schedule_request_id, d.id, r.requester_code, s.name, d.course_code, r.session_type,
                    d.room_code, d.duty_date, d.start_hour, d.duration_hours
             FROM duties d
             JOIN timetable_schedule_requests r ON r.id = d.schedule_request_id
             JOIN staff s ON s.code = r.requester_code
             WHERE d.term_id = :term AND d.duty_date BETWEEN :from AND :to
             ORDER BY d.duty_date, d.start_hour, d.id"
        );
        $stmt->execute(['term' => $term['id'], 'from' => $from, 'to' => $to]);
        return array_map(fn($d) => [
            'request_id' => $d['schedule_request_id'], 'duty_id' => $d['id'],
            'code' => $d['requester_code'], 'requester_name' => $d['name'],
            'course' => $d['course_code'], 'type' => $d['session_type'], 'room' => $d['room_code'],
            'date' => $d['duty_date'], 'start_hour' => (int) $d['start_hour'],
            'end_hour' => (int) $d['start_hour'] + (int) $d['duration_hours'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Why $room can't be used at $o (['date', 'day_of_week', 'start_hour',
     * 'duration_hours']), in words, or null when it is free:
     *   - another course's timetable class in it then (this semester);
     *   - a duty in it that date at an overlapping time, which includes
     *     another approved request's session (those are duties, C2).
     * $course: the request's own course (its own classes don't count);
     * $ignoreId: the request itself (its own sessions don't count).
     */
    public function roomBusy(array $term, string $room, array $o, string $course, string $ignoreId): ?string
    {
        $pdo   = Database::getConnection();
        $start = $o['start_hour'];
        $end   = $start + $o['duration_hours'];
        $label = (new \DateTimeImmutable($o['date']))->format('D j M');

        $stmt = $pdo->prepare(
            "SELECT course_code FROM timetable_sessions
             WHERE room_code = :room AND semester = :sem AND day_of_week = :day AND course_code <> :course
               AND start_hour < :end AND :start < start_hour + duration_hours
             LIMIT 1"
        );
        $stmt->execute(['room' => $room, 'sem' => (int) $term['semester'], 'day' => $o['day_of_week'],
                        'course' => $course, 'start' => $start, 'end' => $end]);
        if (($c = $stmt->fetchColumn()) !== false) {
            return "$c's class on $label";
        }

        $stmt = $pdo->prepare(
            "SELECT course_code, schedule_request_id FROM duties
             WHERE room_code = :room AND duty_date = :date
               AND start_hour < :end AND :start < start_hour + duration_hours
               AND (schedule_request_id IS NULL OR schedule_request_id <> :ignore)
             LIMIT 1"
        );
        $stmt->execute(['room' => $room, 'date' => $o['date'], 'start' => $start, 'end' => $end, 'ignore' => $ignoreId]);
        if (($d = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            return $d['schedule_request_id'] !== null
                ? "an approved {$d['course_code']} extra session on $label"
                : "a duty for {$d['course_code']} on $label";
        }
        return null;
    }

    /**
     * The rooms an approval of $req starting on $startsOn may pick, best
     * first (free, then the fewest spare seats):
     *   [['code', 'type', 'capacity', 'free' => true, 'why' => null], …]
     * Only rooms of the session type's kind (ROOM_TYPES) with a seat for
     * every student of the course this term (when that's entered). A room is
     * free when no occurrence from today on is taken (roomBusy()); `why`
     * names the first one that is.
     */
    public function roomOptions(array $term, array $req, string $startsOn): array
    {
        $dates = array_values(array_filter(
            self::occurrences($term, $startsOn, $req['weeks'], $req['slots']),
            fn($o) => $o['date'] >= Clock::today()
        ));
        $students = (new CourseWorkloadModel())->course($term, $req['course'])['students'] ?? null;
        $types    = self::ROOM_TYPES[$req['session_type']] ?? ['lecture_hall', 'lab'];

        $out = [];
        foreach ((new RoomModel())->all() as $room) {
            if (!in_array($room['type'], $types, true) || ($students !== null && (int) $room['capacity'] < $students)) {
                continue;
            }
            $why = null;
            foreach ($dates as $o) {
                $why = $this->roomBusy($term, $room['code'], $o, $req['course'], $req['id']);
                if ($why !== null) {
                    break;
                }
            }
            $out[] = ['code' => $room['code'], 'type' => $room['type'], 'capacity' => (int) $room['capacity'],
                      'free' => $why === null, 'why' => $why === null ? null : 'Taken: ' . $why];
        }
        usort($out, fn($a, $b) => [!$a['free'], $a['capacity'], $a['code']] <=> [!$b['free'], $b['capacity'], $b['code']]);
        return $out;
    }

    // ------------------------------------------------------------------
    // Deciding
    // ------------------------------------------------------------------

    /**
     * Approves request $id of $term: in room $room, from the Monday
     * $startsOn, needing $headcount people on each session (never fewer than
     * the instructors it named; 0 for a lecture the requester just teaches). One transaction; the row is locked first, so a
     * requester's edit or cancel (TimetableSessionModel::lockOwnPending()) or
     * a second Coordinator waits, and then sees it decided. Checked again,
     * under the lock: still pending; no slot through the lunch break (a duty
     * can't be, 046); $startsOn is one of startWeeks(); at least one
     * occurrence from today on (a request for this week only, on a day that
     * has passed, has none); the room is of the right kind, big enough
     * and free (roomOptions()); and no slot clashes any more with a class
     * or another request (the Phase B check, TimetableSessionModel).
     *
     * Then each occurrence from today on becomes a duty (C2): "Extra
     * tutorial", in the room, headcount = max($headcount, named instructors),
     * numbered by teaching week ("week 2 of 4"), with the named instructors
     * on it as 'requested'. Nobody else is put on: the board's Fill suggests
     * people and the Coordinator confirms (ScheduleDecisionsController).
     *   ['code' => 200, 'request' => find(), 'duties' => [ids]] or ['code' => 404 | 409 | 422, 'message']
     */
    public function approve(array $term, string $id, string $room, string $startsOn, int $headcount, string $by): array
    {
        if ($headcount < 0 || $headcount > 20) {
            return ['code' => 422, 'message' => 'People needed must be 0 to 20.'];
        }
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $req = $this->lockPending($term, $id);
            if (isset($req['code'])) {
                $pdo->rollBack();
                return $req;
            }
            foreach ($req['slots'] as $s) {
                if ($s['start_hour'] < DutyModel::LUNCH + 1 && $s['start_hour'] + $s['duration_hours'] > DutyModel::LUNCH) {
                    $pdo->rollBack();
                    return ['code' => 422, 'message' => $s['label'] . " runs through the 12–1 lunch break. Reject it and ask {$req['requester']} to split it."];
                }
            }

            $weeks = array_column(self::startWeeks($term, $req['weeks']), 'monday');
            if (!in_array($startsOn, $weeks, true)) {
                $pdo->rollBack();
                return ['code' => 422, 'message' => $weeks === []
                    ? 'No teaching week is left this semester.'
                    : 'Pick a start week from the list.'];
            }
            $future = array_filter(self::occurrences($term, $startsOn, $req['weeks'], $req['slots']),
                                   fn($o) => $o['date'] >= Clock::today());
            if ($future === []) {
                $pdo->rollBack();
                return ['code' => 422, 'message' => 'From that week on, none of its sessions is left on a teaching day. Pick a later week.'];
            }
            $option = null;
            foreach ($this->roomOptions($term, $req, $startsOn) as $o) {
                if ($o['code'] === $room) {
                    $option = $o;
                }
            }
            if ($option === null) {
                $pdo->rollBack();
                return ['code' => 422, 'message' => "$room isn't a room this " . $req['session_type'] . ' can use.'];
            }
            if (!$option['free']) {
                $pdo->rollBack();
                return ['code' => 409, 'message' => "$room is no longer free: " . lcfirst($option['why']) . '. Pick another room.'];
            }
            $clash = $this->slotClash($term, $req);
            if ($clash !== null) {
                $pdo->rollBack();
                return ['code' => 409, 'message' => $clash];
            }

            $pdo->prepare(
                "UPDATE timetable_schedule_requests
                 SET status = 'approved', room_code = :room, starts_on = :starts,
                     decided_by = :by, decided_at = :now, decision_note = NULL
                 WHERE id = :id"
            )->execute(['room' => $room, 'starts' => $startsOn, 'by' => $by, 'now' => Clock::nowSql(), 'id' => $id]);
            $created = $this->createDuties($pdo, $term, $req, $room, $startsOn, $headcount, $by);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            WorkloadNotifier::discard();
            throw $e;
        }
        return ['code' => 200, 'request' => $this->find($id), 'duties' => $created];
    }

    /**
     * approve()'s writes: one duty per occurrence from today on, the named
     * instructors on each. Returns the new duties' ids. Inside approve()'s
     * transaction (DutyModel's writes never open their own).
     */
    private function createDuties(PDO $pdo, array $term, array $req, string $room, string $startsOn, int $headcount, string $by): array
    {
        $all   = self::occurrences($term, $startsOn, $req['weeks'], $req['slots']);
        // Teaching week of each date, counted from the start week: 1, 2, …
        $weeks = array_values(array_unique(array_map(fn($o) => AcademicCalendar::mondayOf($o['date']), $all)));
        $named = array_column($req['staff'], 'code');
        $duty  = new DutyModel();
        $ids   = [];
        foreach ($all as $o) {
            if ($o['date'] < Clock::today()) {
                continue;
            }
            $d = $duty->create($pdo, [
                'request_id'          => null,
                'schedule_request_id' => $req['id'],
                'requester'           => $req['requester'],
                'course'              => $req['course'],
                'title'               => 'Extra ' . $req['session_type'],
                'room'                => $room,
                'date'                => $o['date'],
                'start_hour'          => $o['start_hour'],
                'duration_hours'      => $o['duration_hours'],
                'headcount'           => max($headcount, count($named)),
                'week_no'             => array_search(AcademicCalendar::mondayOf($o['date']), $weeks, true) + 1,
                'weeks'               => count($weeks),
            ], $by);
            foreach ($named as $code) {
                $duty->addAssignment($pdo, $d, $code, 'requested', 'named by ' . $req['requester'], $by);
                $d['assigned'][] = $code;
            }
            $ids[] = $d['id'];
        }
        return $ids;
    }

    /**
     * After the board cancelled some of request $id's sessions: when none is
     * left from today on, the request is over, so it is marked 'cancelled'
     * (the requester's panel drops it, and its slots no longer block new
     * requests). Its weeks already held stay as past duties. Returns true
     * when it was closed. Inside the caller's transaction.
     */
    public function closeIfOver(PDO $pdo, string $id): bool
    {
        $left = $pdo->prepare("SELECT 1 FROM duties WHERE schedule_request_id = :id AND duty_date >= :today LIMIT 1");
        $left->execute(['id' => $id, 'today' => Clock::today()]);
        if ($left->fetchColumn() !== false) {
            return false;
        }
        $stmt = $pdo->prepare("UPDATE timetable_schedule_requests SET status = 'cancelled' WHERE id = :id AND status = 'approved'");
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Rejects request $id of $term with $note (up to 255 characters; the
     * requester is told it). Same lock as approve().
     *   ['code' => 200, 'request' => find()] or ['code' => 404 | 409 | 422, 'message']
     */
    public function reject(array $term, string $id, string $note, string $by): array
    {
        if ($note === '') {
            return ['code' => 422, 'message' => 'Say why, so the requester knows.'];
        }
        if (mb_strlen($note) > 255) {
            return ['code' => 422, 'message' => 'The reason must be 255 characters or fewer.'];
        }
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $req = $this->lockPending($term, $id);
            if (isset($req['code'])) {
                $pdo->rollBack();
                return $req;
            }
            $pdo->prepare(
                "UPDATE timetable_schedule_requests
                 SET status = 'rejected', decided_by = :by, decided_at = :now, decision_note = :note
                 WHERE id = :id"
            )->execute(['by' => $by, 'now' => Clock::nowSql(), 'note' => $note, 'id' => $id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['code' => 200, 'request' => $this->find($id)];
    }

    /**
     * The request, locked (FOR UPDATE), if it is pending in $term; else
     * ['code' => 404] (no such request in this term) or 409 (decided or
     * withdrawn already).
     */
    private function lockPending(array $term, string $id): array
    {
        $req = $this->find($id, true);
        if ($req === null || $req['term_id'] !== $term['id']) {
            return ['code' => 404, 'message' => 'There is no such request this semester.'];
        }
        if ($req['status'] !== 'pending') {
            return ['code' => 409, 'message' => 'This request was already ' . ($req['status'] === 'cancelled' ? 'withdrawn' : $req['status']) . '.'];
        }
        return $req;
    }

    /**
     * Phase B's clash check, run again at approval for every slot: a class or
     * another open request may have been added since the request was sent
     * (two sent at the same moment could both pass it).
     */
    private function slotClash(array $term, array $req): ?string
    {
        $course = ['code' => $req['course'], 'year_of_study' => $req['year']];
        $tt = new TimetableSessionModel();
        foreach ($req['slots'] as $s) {
            $why = $tt->requestClash($s, $req['requester'], $course, $term, $req['id']);
            if ($why !== null) {
                return $s['label'] . ' now clashes with ' . $why . '.';
            }
        }
        return null;
    }
}
