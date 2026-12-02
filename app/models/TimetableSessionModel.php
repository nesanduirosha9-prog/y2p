<?php

namespace app\models;

use app\core\Database;
use app\core\Uuid;
use PDO;

// TimetableSessionModel: reads/writes the scheduled class sessions that
// render as blocks on the weekly grid. A session's key is now
// (room_code, day_of_week, start_hour) instead of a surrogate id — a room
// physically can't host two sessions at once, so that combination doubles
// as a "no double-booking" constraint at the database level. It only catches
// two sessions STARTING together, though — overlapping multi-hour sessions
// and cohort clashes are caught by findClash() before every write.
class TimetableSessionModel
{
    /**
     * Sessions for a department + semester + year, as a flat list:
     *   [['day' => 'mon', 'start' => 8, 'duration' => 1, 'code' => 'CS1101',
     *     'title' => '...', 'location' => '...', 'type' => 'lab'], ...]
     *
     * Shape matches what timetable/index.php expects (was TimetableController::sessions()).
     * `location` is now the room's own code (joined from `rooms`).
     * Twin courses (migration 066), read through the course_sessions view:
     *   'owner' the course the row is stored under. On the SCS twin's grid a
     *           shared class shows under the twin's code with owner = the IS
     *           course: it is edited there, so the grid shows it read-only.
     *   'twin'  the other course of a shared class ('ENH1303' on EN1203's
     *           block, 'EN1203' on ENH1303's), else null.
     */
    public function forDeptSemYear(string $dept, int $sem, int $year): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "SELECT cs.day_of_week, cs.start_hour, cs.duration_hours,
                    cs.room_code, cs.session_type, c.code, c.title, cs.row_course,
                    (SELECT MIN(t.code) FROM courses t WHERE t.taught_with = cs.course_code) AS twin
             FROM course_sessions cs
             JOIN courses c ON c.code = cs.course_code
             WHERE cs.department = :dept AND cs.semester = :sem AND cs.year_of_study = :year
             ORDER BY cs.day_of_week, cs.start_hour"
        );
        $stmt->execute(['dept' => $dept, 'sem' => $sem, 'year' => $year]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $shared = $row['row_course'] !== $row['code'];
            $out[] = [
                'day' => $row['day_of_week'],
                'start' => (int) $row['start_hour'],
                'duration' => (int) $row['duration_hours'],
                'code' => $row['code'],
                'title' => $row['title'],
                'location' => $row['room_code'],
                'type' => $row['session_type'],
                'owner' => $row['row_course'],
                'twin' => $shared ? $row['row_course'] : $row['twin'],
            ];
        }
        return $out;
    }

    /**
     * The sessions of every course $staffCode LECTURES (course_staff role
     * 'lecturer') in semester $semester, for their own timetable. Same shape
     * as forStaffManager(). The courses they instruct come from
     * CourseWorkloadModel::sessionsForInstructor() (TimetableController
     * merges the two).
     * A twin course's shared classes count as its own (course_sessions,
     * migration 066); 'row_course' is the course the row is stored under, so
     * someone lecturing both twins can show the one class once.
     */
    public function forLecturer(string $staffCode, int $semester): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT DISTINCT ts.course_code, ts.row_course, c.title, ts.day_of_week, ts.start_hour, ts.duration_hours, ts.session_type
             FROM course_sessions ts
             JOIN courses c ON c.code = ts.course_code
             JOIN course_staff cs ON cs.course_code = ts.course_code
                                 AND cs.staff_code = :staff AND cs.assignment_role = 'lecturer'
             WHERE ts.semester = :sem
             ORDER BY FIELD(ts.day_of_week, 'mon', 'tue', 'wed', 'thu', 'fri'), ts.start_hour, ts.course_code"
        );
        $stmt->execute(['staff' => $staffCode, 'sem' => $semester]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'course_code'    => $row['course_code'],
                'row_course'     => $row['row_course'],
                'course_name'    => $row['title'],
                'day_of_week'    => $row['day_of_week'],
                'start_hour'     => (int) $row['start_hour'],
                'duration_hours' => (int) $row['duration_hours'],
                'session_type'   => $row['session_type'],
            ];
        }
        return $out;
    }

    /**
     * Sessions whose managed_by_code is $staffCode: the Timetable Officer who
     * scheduled them (migration 005), NOT who teaches them. The staff
     * timetable used this until 2026-12-02; it now shows forLecturer() plus
     * the courses the person instructs.
     */
    public function forStaffManager(string $staffCode): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "SELECT ts.course_code, c.title, ts.day_of_week, ts.start_hour, ts.duration_hours, ts.session_type
             FROM timetable_sessions ts
             JOIN courses c ON c.code = ts.course_code
             WHERE ts.managed_by_code = :staffCode
             ORDER BY ts.day_of_week, ts.start_hour"
        );
        $stmt->execute(['staffCode' => $staffCode]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'course_code'    => $row['course_code'],
                'course_name'    => $row['title'],
                'day_of_week'    => $row['day_of_week'],
                'start_hour'     => (int) $row['start_hour'],
                'duration_hours' => (int) $row['duration_hours'],
                'session_type'   => $row['session_type'],
            ];
        }
        return $out;
    }

    /**
     * Insert a scheduled session. $data keys:
     *   room_code, course_code, department, semester, year_of_study,
     *   day_of_week, start_hour, duration_hours, session_type, managed_by_code
     * Returns true on success; fails (unique constraint) if the room is
     * already booked for that day/hour. Called by
     * TimetableSessionsController::store(), after findClash() has passed.
     */
    public function create(array $data): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "INSERT INTO timetable_sessions
                (room_code, day_of_week, start_hour, course_code, department,
                 semester, year_of_study, duration_hours, session_type, managed_by_code)
             VALUES
                (:room_code, :day_of_week, :start_hour, :course_code, :department,
                 :semester, :year_of_study, :duration_hours, :session_type, :managed_by_code)"
        );
        return $stmt->execute([
            'room_code' => $data['room_code'],
            'day_of_week' => $data['day_of_week'],
            'start_hour' => $data['start_hour'],
            'course_code' => $data['course_code'],
            'department' => $data['department'],
            'semester' => $data['semester'],
            'year_of_study' => $data['year_of_study'],
            'duration_hours' => $data['duration_hours'],
            'session_type' => $data['session_type'],
            'managed_by_code' => $data['managed_by_code'] ?? null,
        ]);
    }



    // ---- Schedule requests, staff side (migration 050) --------------------
    // An academic staff member asks for extra weekly slots for a course they
    // teach. Each method below returns ['code' => HTTP status, …]: 200 with
    // the result, or 403/404/409/422 with a 'message' the page shows as is.
    // The Coordinator approves or rejects in the Duties tab (Phase C).

    /** The types a request may ask for, as the panel's select shows them. */
    public const REQUEST_TYPES = ['lecture' => 'Lecture', 'tutorial' => 'Tutorial', 'practical' => 'Practical'];

    /**
     * The courses $staff may request slots for: the ones they lecture or
     * instruct (course_staff) in the term's semester, each with the
     * instructors the request may name (Phase C2): the course's instructors
     * this term from Allocations (CourseWorkloadModel), $staff left out.
     *   [['code' => 'SCS2201', 'title' => '…', 'year_of_study' => 2,
     *     'instructors' => [['code' => 'MEM', 'name' => '…'], …]], …]
     */
    public function requestableCourses(string $staff, array $term): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT c.code, c.title, c.year_of_study
             FROM course_staff cs
             JOIN courses c ON c.code = cs.course_code
             WHERE cs.staff_code = :staff AND c.semester = :sem
             ORDER BY c.code"
        );
        $stmt->execute(['staff' => $staff, 'sem' => (int) $term['semester']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $workload = array_column((new CourseWorkloadModel())->courses($term), null, 'code');
        $names    = Database::getConnection()->query("SELECT code, name FROM staff")->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_map(fn($c) => [
            'code' => $c['code'], 'title' => $c['title'], 'year_of_study' => (int) $c['year_of_study'],
            'instructors' => array_values(array_map(
                fn($code) => ['code' => $code, 'name' => $names[$code] ?? $code],
                array_filter($workload[$c['code']]['instructors'] ?? [], fn($code) => $code !== $staff))),
        ], $rows);
    }

    /** The term's teaching weeks not over yet (their Friday is today or later): the most a request may ask for. */
    public static function requestWeeksLeft(array $term): int
    {
        $today = \app\core\Clock::today();
        return count(array_filter(AcademicCalendar::teachingWeeks($term), fn($w) => $w['friday'] >= $today));
    }

    /**
     * Checks a request's fields, as sent by the panel, and returns them clean:
     *   ['code' => 200, 'course_code', 'year_of_study', 'session_type', 'weeks', 'description',
     *    'slots' => [['day_of_week' => 'mon', 'start_hour' => 10, 'duration_hours' => 2], …],
     *    'instructors' => ['MEM', …]]
     * or ['code' => 422, 'message' => '…'] for the first problem found.
     * $ignoreId is the request being edited, so it never clashes with itself.
     */
    public function cleanScheduleRequest(array $body, string $staff, array $term, ?string $ignoreId = null): array
    {
        $bad = fn(string $message) => ['code' => 422, 'message' => $message];

        // 1. A course this person teaches this semester.
        $courseCode = is_string($body['course_code'] ?? null) ? $body['course_code'] : '';
        $course = null;
        foreach ($this->requestableCourses($staff, $term) as $c) {
            if ($c['code'] === $courseCode) {
                $course = $c;
            }
        }
        if ($course === null) {
            return $bad($courseCode === '' ? 'Pick a course.' : "You don't teach $courseCode this semester.");
        }

        // 2. A type from the list.
        $type = $body['session_type'] ?? null;
        if (!is_string($type) || !isset(self::REQUEST_TYPES[$type])) {
            return $bad('Pick a type: lecture, tutorial or practical.');
        }

        // 3. 1 to N weeks, N = the teaching weeks left this term.
        $left  = self::requestWeeksLeft($term);
        $weeks = filter_var($body['for_how_many_weeks'] ?? null, FILTER_VALIDATE_INT);
        if ($left === 0) {
            return $bad('No teaching weeks are left this term.');
        }
        if ($weeks === false || $weeks < 1 || $weeks > $left) {
            return $bad("Weeks must be 1 to $left (the teaching weeks left this term).");
        }

        // 4. The description: optional, at most 1000 characters.
        $description = trim(is_string($body['description'] ?? null) ? $body['description'] : '');
        if (mb_strlen($description) > 1000) {
            return $bad('The description is too long (1000 characters at most).');
        }

        // 4b. The instructors named (optional, C2): the course's instructors this term.
        $named = $body['instructors'] ?? [];
        $may   = array_column($course['instructors'], 'code');
        if (!is_array($named) || array_filter($named, fn($c) => !is_string($c) || !in_array($c, $may, true)) !== []) {
            return $bad("Name only the course's instructors this term.");
        }

        // 5. The slots: 1 to 10, each Mon–Fri, starting 8:00–16:00 and ending by 17:00.
        $raw = $body['slots'] ?? null;
        if (!is_array($raw) || $raw === [] || count($raw) > 10) {
            return $bad('Pick 1 to 10 slots on the grid.');
        }
        $slots = [];
        foreach ($raw as $s) {
            $day   = is_array($s) ? ($s['day_of_week'] ?? null) : null;
            $start = is_array($s) ? filter_var($s['start_hour'] ?? null, FILTER_VALIDATE_INT) : false;
            $dur   = is_array($s) ? filter_var($s['duration_hours'] ?? 1, FILTER_VALIDATE_INT) : false;
            if (!in_array($day, ['mon', 'tue', 'wed', 'thu', 'fri'], true) || $start === false || $dur === false
                || $start < 8 || $start > 16 || $dur < 1 || $start + $dur > 17) {
                return $bad('Each slot must be Monday to Friday, start from 8:00 and end by 17:00.');
            }
            // The 12–1 lunch break holds no class (and an approved request's
            // weeks become duties, which can't run through it: 046).
            if ($start < 13 && $start + $dur > 12) {
                return $bad("Nothing can be held in the 12:00–13:00 lunch break.");
            }
            $slots[] = ['day_of_week' => $day, 'start_hour' => $start, 'duration_hours' => $dur];
        }
        usort($slots, fn($a, $b) => [self::DAY_ORDER[$a['day_of_week']], $a['start_hour']] <=> [self::DAY_ORDER[$b['day_of_week']], $b['start_hour']]);
        for ($i = 1; $i < count($slots); $i++) {
            $p = $slots[$i - 1];
            if ($p['day_of_week'] === $slots[$i]['day_of_week'] && $p['start_hour'] + $p['duration_hours'] > $slots[$i]['start_hour']) {
                return $bad(self::slotLabel($slots[$i]) . ' overlaps another slot of this request.');
            }
        }

        // 6. No slot on a class or an open request it would clash with.
        foreach ($slots as $s) {
            $clash = $this->requestClash($s, $staff, $course, $term, $ignoreId);
            if ($clash !== null) {
                return $bad(self::slotLabel($s) . " clashes with $clash.");
            }
        }

        return ['code' => 200, 'course_code' => $course['code'], 'year_of_study' => $course['year_of_study'],
                'session_type' => $type, 'weeks' => $weeks, 'description' => $description, 'slots' => $slots,
                'instructors' => array_values(array_unique($named))];
    }

    /**
     * What slot $s would clash with, in words, or null. The same rules as
     * seed_clashes.sql's schedule request checks:
     *   - a class this semester of the requester or of the course's lecturers;
     *   - a class this semester of the course's year (IS and CS together);
     *   - an open (pending/approved) request of the same year or the same requester.
     * Classes come from the course_sessions view (migration 066): a twin's
     * lecturers are busy in the class it shares with its IS course.
     * Public: ScheduleRequestModel::approve() runs it again under its lock.
     */
    public function requestClash(array $s, string $staff, array $course, array $term, ?string $ignoreId): ?string
    {
        $pdo = Database::getConnection();
        $at  = ['day' => $s['day_of_week'], 'start' => $s['start_hour'], 'end' => $s['start_hour'] + $s['duration_hours']];

        $stmt = $pdo->prepare(
            "SELECT x.course_code, x.year_of_study = :year AS same_year
             FROM course_sessions x
             WHERE x.semester = :sem AND x.day_of_week = :day
               AND x.start_hour < :end AND :start < x.start_hour + x.duration_hours
               AND (x.year_of_study = :year2
                    OR EXISTS (SELECT 1 FROM course_staff l
                               WHERE l.course_code = x.course_code AND l.assignment_role = 'lecturer'
                                 AND (l.staff_code = :staff
                                      OR l.staff_code IN (SELECT staff_code FROM course_staff
                                                          WHERE course_code = :course AND assignment_role = 'lecturer'))))
             ORDER BY same_year DESC
             LIMIT 1"
        );
        $stmt->execute($at + ['sem' => (int) $term['semester'], 'year' => $course['year_of_study'],
                              'year2' => $course['year_of_study'], 'staff' => $staff, 'course' => $course['code']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row['same_year']
                ? "a Year {$course['year_of_study']} class ({$row['course_code']})"
                : "a class of yours or of the course's lecturers ({$row['course_code']})";
        }

        $stmt = $pdo->prepare(
            "SELECT r.course_code, r.status
             FROM timetable_schedule_requests r
             JOIN timetable_schedule_request_slots s ON s.request_id = r.id
             JOIN courses c ON c.code = r.course_code
             WHERE r.term_id = :term AND r.status IN ('pending', 'approved') AND r.id <> :ignore
               AND s.day_of_week = :day AND s.start_hour < :end AND :start < s.start_hour + s.duration_hours
               AND (c.year_of_study = :year OR r.requester_code = :staff)
             LIMIT 1"
        );
        $stmt->execute($at + ['term' => $term['id'], 'ignore' => $ignoreId ?? '',
                              'year' => $course['year_of_study'], 'staff' => $staff]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return ($row['status'] === 'approved' ? 'an' : 'a') . " {$row['status']} request for {$row['course_code']}";
    }

    /**
     * Saves a new request from cleanScheduleRequest()'s output, with its
     * slots, in one transaction. ['code' => 200, 'id' => uuid] or 500.
     */
    public function session_request_create(array $clean, string $staff, array $term): array
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $id = Uuid::v4();
            $pdo->prepare(
                "INSERT INTO timetable_schedule_requests
                    (id, term_id, course_code, requester_code, session_type, for_how_many_weeks, description)
                 VALUES (:id, :term, :course, :staff, :type, :weeks, :description)"
            )->execute([
                'id' => $id, 'term' => $term['id'], 'course' => $clean['course_code'], 'staff' => $staff,
                'type' => $clean['session_type'], 'weeks' => $clean['weeks'],
                'description' => $clean['description'] === '' ? null : $clean['description'],
            ]);
            $this->insertRequestSlots($pdo, $id, $clean['slots']);
            $this->insertRequestStaff($pdo, $id, $clean['instructors']);
            $pdo->commit();
            return ['code' => 200, 'id' => $id];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            error_log('Failed to create schedule request: ' . $e->getMessage());
            return ['code' => 500, 'message' => 'Could not save the request. Nothing was changed.'];
        }
    }

    /**
     * Edits the requester's own PENDING request in the current term: its
     * type, weeks, description and slots (the course stays). The row is
     * locked first, so a Coordinator's decision can't land in between.
     */
    public function session_request_update(string $id, array $body, string $staff, array $term): array
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $fail = $this->lockOwnPending($pdo, $id, $staff, $term);
            if ($fail !== null) {
                $pdo->rollBack();
                return $fail;
            }
            $course = $pdo->prepare("SELECT course_code FROM timetable_schedule_requests WHERE id = :id");
            $course->execute(['id' => $id]);
            $clean = $this->cleanScheduleRequest(['course_code' => $course->fetchColumn()] + $body, $staff, $term, $id);
            if ($clean['code'] !== 200) {
                $pdo->rollBack();
                return $clean;
            }

            $pdo->prepare(
                "UPDATE timetable_schedule_requests
                 SET session_type = :type, for_how_many_weeks = :weeks, description = :description
                 WHERE id = :id"
            )->execute([
                'id' => $id, 'type' => $clean['session_type'], 'weeks' => $clean['weeks'],
                'description' => $clean['description'] === '' ? null : $clean['description'],
            ]);
            $pdo->prepare("DELETE FROM timetable_schedule_request_slots WHERE request_id = :id")->execute(['id' => $id]);
            $this->insertRequestSlots($pdo, $id, $clean['slots']);
            $pdo->prepare("DELETE FROM timetable_schedule_request_staff WHERE request_id = :id")->execute(['id' => $id]);
            $this->insertRequestStaff($pdo, $id, $clean['instructors']);
            $pdo->commit();
            return ['code' => 200];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            error_log('Failed to update schedule request: ' . $e->getMessage());
            return ['code' => 500, 'message' => 'Could not save the request. Nothing was changed.'];
        }
    }

    /**
     * Withdraws the requester's own PENDING request: status 'cancelled'. The
     * row and its slots are kept (the history), and the pages leave it out.
     */
    public function session_request_delete(string $id, string $staff, array $term): array
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $fail = $this->lockOwnPending($pdo, $id, $staff, $term);
            if ($fail !== null) {
                $pdo->rollBack();
                return $fail;
            }
            $pdo->prepare("UPDATE timetable_schedule_requests SET status = 'cancelled' WHERE id = :id")
                ->execute(['id' => $id]);
            $pdo->commit();
            return ['code' => 200];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            error_log('Failed to cancel schedule request: ' . $e->getMessage());
            return ['code' => 500, 'message' => 'Could not cancel the request. Nothing was changed.'];
        }
    }

    /**
     * Locks request $id (FOR UPDATE, inside the caller's transaction) and
     * returns null if $staff may change it, else the failure: 404 no such
     * request, 403 someone else's, 409 decided/cancelled or another term.
     */
    private function lockOwnPending(PDO $pdo, string $id, string $staff, array $term): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT requester_code, term_id, status FROM timetable_schedule_requests WHERE id = :id FOR UPDATE"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['code' => 404, 'message' => 'Schedule request not found.'];
        }
        if ($row['requester_code'] !== $staff) {
            return ['code' => 403, 'message' => 'This is not your request.'];
        }
        if ($row['term_id'] !== $term['id']) {
            return ['code' => 409, 'message' => 'This request belongs to another term.'];
        }
        if ($row['status'] !== 'pending') {
            return ['code' => 409, 'message' => "This request is already {$row['status']}, so it can't be changed."];
        }
        return null;
    }

    private function insertRequestSlots(PDO $pdo, string $id, array $slots): void
    {
        $stmt = $pdo->prepare(
            "INSERT INTO timetable_schedule_request_slots (request_id, day_of_week, start_hour, duration_hours)
             VALUES (:id, :day, :start, :dur)"
        );
        foreach ($slots as $s) {
            $stmt->execute(['id' => $id, 'day' => $s['day_of_week'], 'start' => $s['start_hour'], 'dur' => $s['duration_hours']]);
        }
    }

    /** The instructors a request names (065), to go on each week's duty once approved. */
    private function insertRequestStaff(PDO $pdo, string $id, array $codes): void
    {
        $stmt = $pdo->prepare("INSERT INTO timetable_schedule_request_staff (request_id, staff_code) VALUES (:id, :code)");
        foreach ($codes as $code) {
            $stmt->execute(['id' => $id, 'code' => $code]);
        }
    }

    private const DAY_ORDER = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5];

    /** "Mon 10:00–12:00". */
    public static function slotLabel(array $s): string
    {
        return ucfirst($s['day_of_week']) . ' ' . sprintf('%d:00–%d:00', $s['start_hour'], $s['start_hour'] + $s['duration_hours']);
    }

    /**
     * This person's requests in the current term, one row per slot
     * (pending, approved and rejected; withdrawn ones are left out), with the
     * instructors it names ('MEM,TSS' or null, C2), the
     * decision: who decided (code and name), when, the note, and for an
     * approved one the room and the start Monday (064, Phase C).
     * No published term -> none.
     */
    public function getRequestsForStaff(string $staffCode): array
    {
        $termId = TermModel::current()['id'] ?? null;
        if ($termId === null) {
            return [];
        }

        $stmt = Database::getConnection()->prepare(
            "SELECT r.id AS request_id, r.course_code, r.session_type, r.status, r.description,
                    r.for_how_many_weeks AS weeks, r.decision_note, r.decided_by, d.name AS decided_by_name,
                    r.decided_at, r.room_code, r.starts_on, s.day_of_week, s.start_hour, s.duration_hours,
                    (SELECT GROUP_CONCAT(n.staff_code ORDER BY n.staff_code)
                     FROM timetable_schedule_request_staff n WHERE n.request_id = r.id) AS instructors
             FROM timetable_schedule_requests r
             JOIN timetable_schedule_request_slots s ON s.request_id = r.id
             LEFT JOIN staff d ON d.code = r.decided_by
             WHERE r.requester_code = :staff_code AND r.term_id = :term_id AND r.status <> 'cancelled'
             ORDER BY r.created_at, FIELD(s.day_of_week, 'mon', 'tue', 'wed', 'thu', 'fri'), s.start_hour"
        );
        $stmt->execute(['staff_code' => $staffCode, 'term_id' => $termId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** True if a session starts in this room at this day/hour. */
    public function exists(string $room, string $day, int $hour): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "SELECT 1 FROM timetable_sessions WHERE room_code = :room AND day_of_week = :day AND start_hour = :hour"
        );
        $stmt->execute(['room' => $room, 'day' => $day, 'hour' => $hour]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * The first session $d would overlap: same day, overlapping hours, and
     * either the same room (double-booked hall) or the same cohort — dept +
     * semester + year (students in two classes at once). The primary key alone
     * only stops two sessions *starting* in one room at the same hour.
     * $ignore is the original key of the session being edited, so it never
     * clashes with itself. Returns ['course_code','room_code','start_hour'] or null.
     *
     * Phase E:
     *   - Cohorts come from the course_sessions view (migration 066), so a
     *     class an IS course shares with its SCS twin also keeps the twin's
     *     year busy, and a session of the IS course is checked against the
     *     twin's year too (its students attend it).
     *   - The course's own rows at the same start and length in OTHER rooms
     *     are not a clash: a practical held in LABA, LABB and LABC is three
     *     rows of one class. The same room still is (the key would refuse it).
     */
    public function findClash(array $d, ?array $ignore = null): ?array
    {
        $pdo = Database::getConnection();

        // The years the session's students come from: its own, plus each SCS
        // twin that shares this course's classes.
        $cohorts = [[$d['department'], (int) $d['year_of_study']]];
        $twins = $pdo->prepare("SELECT department, year_of_study FROM courses WHERE taught_with = :course");
        $twins->execute(['course' => $d['course_code']]);
        foreach ($twins->fetchAll(PDO::FETCH_NUM) as [$dept, $year]) {
            $cohorts[] = [$dept, (int) $year];
        }
        $cohortSql = [];
        $params = [
            'day' => $d['day_of_week'],
            'start_hour' => $d['start_hour'],
            'end_hour' => $d['start_hour'] + $d['duration_hours'],
            'room' => $d['room_code'],
            'sem' => $d['semester'],
            'course' => $d['course_code'],
            's_start' => $d['start_hour'],
            's_len' => $d['duration_hours'],
            's_room' => $d['room_code'],
        ];
        foreach ($cohorts as $i => [$dept, $year]) {
            $cohortSql[] = "(department = :dept$i AND year_of_study = :year$i)";
            $params["dept$i"] = $dept;
            $params["year$i"] = $year;
        }

        $sql = "SELECT course_code, room_code, start_hour
                FROM course_sessions
                WHERE day_of_week = :day
                  AND start_hour < :end_hour
                  AND start_hour + duration_hours > :start_hour
                  AND (room_code = :room
                       OR (semester = :sem AND (" . implode(' OR ', $cohortSql) . ")))
                  AND NOT (row_course = :course AND start_hour = :s_start
                           AND duration_hours = :s_len AND room_code <> :s_room)";
        if ($ignore !== null) {
            $sql .= " AND NOT (room_code = :i_room AND day_of_week = :i_day AND start_hour = :i_hour)";
            $params += [
                'i_room' => $ignore['room_code'],
                'i_day' => $ignore['day_of_week'],
                'i_hour' => $ignore['start_hour'],
            ];
        }

        $stmt = $pdo->prepare($sql . " LIMIT 1");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Rewrite a session, including its key (room/day/hour) — i.e. move it.
     * $key is the session's ORIGINAL key. Relies on migrations 018/019
     * (ON UPDATE CASCADE) when the session has assignments or reschedule
     * requests. Caller checks exists() and findClash() first.
     */
    public function update(array $key, array $d): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "UPDATE timetable_sessions
                SET room_code = :room_code, day_of_week = :day_of_week, start_hour = :start_hour,
                    course_code = :course_code, duration_hours = :duration_hours,
                    session_type = :session_type, managed_by_code = :managed_by_code
              WHERE room_code = :k_room AND day_of_week = :k_day AND start_hour = :k_hour"
        );
        return $stmt->execute([
            'room_code' => $d['room_code'],
            'day_of_week' => $d['day_of_week'],
            'start_hour' => $d['start_hour'],
            'course_code' => $d['course_code'],
            'duration_hours' => $d['duration_hours'],
            'session_type' => $d['session_type'],
            'managed_by_code' => $d['managed_by_code'] ?? null,
            'k_room' => $key['room_code'],
            'k_day' => $key['day_of_week'],
            'k_hour' => $key['start_hour'],
        ]);
    }

    /** Delete one session (its assignments/reschedule requests cascade). False if no row matched. */
    public function delete(string $room, string $day, int $hour): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "DELETE FROM timetable_sessions WHERE room_code = :room AND day_of_week = :day AND start_hour = :hour"
        );
        return $stmt->execute(['room' => $room, 'day' => $day, 'hour' => $hour]) && $stmt->rowCount() > 0;
    }
}
