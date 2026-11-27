<?php

namespace app\models;

use app\core\Database;
use app\core\WorkloadPrototypeData;
use PDO;
use PDOException;

// CourseWorkloadModel: the Coordinator's semester allocation matrix
// (Workload → Courses).
//
// One matrix row per COURSE. The rows are not stored: they come from the
// Timetable Officer's timetable_sessions (005). A course is a row when it has
// sessions this semester, and from those sessions come:
//   session type   its Practical, Lab or Tutorial sessions (a course has only
//                  one of the three), or Lecture when it has none of them
//   hours          the weekly hours of those sessions, per instructor
// Stored here (Part 1's tables):
//   course_support (040)        the target headcount, only when the
//                               Coordinator changed it from DEFAULT_TARGET
//   course_support_staff (041)  who is allocated to each course
//   allocation_pauses (042)     who is temporarily paused
// plus the lecturer rows of course_staff (read only).
//
// Reads (each returns exactly the shape the matching WorkloadPrototypeData
// method returned, plus the new keys, so workload_matrix.js stays small):
//   roster()    the junior staff who can be allocated
//   courses()   one row per course, with its session type, hours and target
//   staffLoad() courses / hours / duties per person
// staffLoad(), medianHours() and blockReason() are static and run no SQL:
// plain arithmetic over what roster() and courses() returned, so the
// controller re-checks an assignment with the SAME rules the browser used
// (workload_matrix.js computeLoad() / medianLoad() / blockReason()).
//
// Writes (called by coordinator/AllocationsController, Coordinator only):
//   assign() / unassign() / move()   who is on a course
//   setTarget()                      a course's target headcount
//   pause() / unpause()              allocation_pauses
//   releaseStaff()                   for StaffModel::deactivate()
// Every change to who is on a course, in one transaction:
//   - course_support_staff is changed,
//   - course_staff is kept in step (decision D2): being on a course makes
//     you its 'instructor' there; leaving it removes that row. The timetable
//     and course pages read instructors from course_staff;
//   - one allocation_log row is written (kind = 'course'), so the History tab
//     can show it even after the allocation itself is gone.
// The real work is in doAssign() / doUnassign(), which run inside a
// transaction the caller has already opened. That is how move() does both
// halves atomically, and how releaseStaff() runs inside deactivate()'s.
// The controller validates first (who, which course, overloaded?); these
// methods only report whether the database change happened.
class CourseWorkloadModel
{
    /** The matrix's "Session type" filter and labels. */
    public const SESSION_TYPES = [
        'practical' => 'Practical',
        'lab'       => 'Lab',
        'tutorial'  => 'Tutorial',
        'lecture'   => 'Lecture',
    ];

    /**
     * The three types instructors support. A course has sessions of only one
     * of them: that rule belongs to the Timetable Officer's session form (Part
     * 2), which should refuse a second one, not to this page. If the timetable
     * ever holds more than one anyway, this order decides which the row shows.
     */
    public const SUPPORT_TYPES = ['practical', 'lab', 'tutorial'];

    /**
     * How many instructors a course needs when the Coordinator has not set a
     * number for it. THE place to change the default: every course without a
     * course_support row follows this value.
     */
    public const DEFAULT_TARGET = 4;

    /**
     * A person whose weekly hours would reach this multiple of the median is
     * "overloaded" and cannot be given another course. MUST stay equal to
     * BAND.overload in app/public/js/workload_matrix.js: change both or neither.
     */
    public const OVERLOAD = 1.5;

    /**
     * 1 or 2: the current semester. Reads the fixture calendar until Part 3's
     * CalendarModel exists; this is the one place that swap happens.
     */
    public static function semesterNumber(): int
    {
        $name = WorkloadPrototypeData::currentSemester()['name'];   // 'Semester 1'
        return str_ends_with($name, '2') ? 2 : 1;
    }

    /**
     * A course's session type from the session types it has on the timetable,
     * e.g. ['lecture', 'lab'] -> 'lab'. The first of SUPPORT_TYPES it has, or
     * 'lecture' if it has none of them.
     */
    public static function pickSessionType(array $typesOnTimetable): string
    {
        foreach (self::SUPPORT_TYPES as $type) {
            if (in_array($type, $typesOnTimetable, true)) {
                return $type;
            }
        }
        return 'lecture';
    }

    /**
     * Junior academic staff, one entry each:
     *   ['code' => 'MAB', 'name' => 'Mr. A. Balasuriya', 'active' => true, 'paused' => false]
     *
     * Inactive (deactivated) members are kept, with active = false, so old
     * History rows can still show their names; the matrix will not let anyone
     * assign them. Pending sign-ups have no rank yet and are left out.
     */
    public function roster(): array
    {
        $rows = Database::getConnection()->query(
            "SELECT s.code, s.name,
                    (s.status = 'active')      AS active,
                    (p.staff_code IS NOT NULL) AS paused
             FROM staff s
             LEFT JOIN allocation_pauses p ON p.staff_code = s.code
             WHERE s.role = 'academic_staff' AND s.academic_rank = 'junior'
               AND s.status IN ('active', 'inactive')
             ORDER BY s.code"
        )->fetchAll(PDO::FETCH_ASSOC);

        $roster = [];
        foreach ($rows as $r) {
            $roster[] = [
                'code'   => $r['code'],
                'name'   => $r['name'],
                // MySQL returns "1"/"0" strings; the JS tests !l.active.
                'active' => (bool) $r['active'],
                'paused' => (bool) $r['paused'],
            ];
        }
        return $roster;
    }

    /**
     * Every matrix row of one semester, one per course:
     *   ['code' => 'CS2201', 'name' => 'Data Structures & Algorithms', 'year' => 2,
     *    'program' => 'CS', 'lecturer' => 'PRM', 'lecturer_name' => 'Prof. R. Munasinghe',
     *    'session_type' => 'lab', 'hours' => 2.0, 'target' => 5, 'target_is_default' => false,
     *    'has_sessions' => true,
     *    'instructors' => ['MAB', 'MKO'], 'notes' => {'MAB': 'Lab Lead'}]
     *
     * A course is a row when it has timetable sessions this semester. A course
     * that has lost all its sessions but still has people allocated stays as
     * a row too (has_sessions = false), so those allocations never become
     * invisible; the page flags it.
     *
     * Three queries (the courses, their session hours, the people), joined
     * up in PHP, so the number of queries does not grow with the rows.
     */
    public function courses(int $semester): array
    {
        $pdo = Database::getConnection();

        // 1. The courses. "The lecturer" is the course's lecturer in
        //    course_staff, the lowest code when a course has two.
        $stmt = $pdo->prepare(
            "SELECT c.code, c.title, c.year_of_study, c.department,
                    l.code AS lecturer, l.name AS lecturer_name,
                    sup.target_staff
             FROM courses c
             LEFT JOIN course_support sup ON sup.course_code = c.code
             LEFT JOIN staff l ON l.code = (
                 SELECT MIN(cs.staff_code) FROM course_staff cs
                 WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer')
             WHERE c.semester = :sem
               AND (EXISTS (SELECT 1 FROM timetable_sessions t
                            WHERE t.course_code = c.code AND t.semester = :sem2)
                    OR EXISTS (SELECT 1 FROM course_support_staff ss
                               WHERE ss.course_code = c.code))
             ORDER BY c.department, c.year_of_study, c.code"
        );
        $stmt->execute(['sem' => $semester, 'sem2' => $semester]);
        $courseRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 2. Weekly hours per course and session type. DISTINCT first, so a
        //    lab taught in two rooms at the same time counts once: an
        //    instructor attends one of the groups, not both.
        $stmt = $pdo->prepare(
            "SELECT t.course_code, t.session_type, SUM(t.duration_hours) AS hours
             FROM (SELECT DISTINCT course_code, session_type, day_of_week, start_hour, duration_hours
                   FROM timetable_sessions WHERE semester = :sem) t
             GROUP BY t.course_code, t.session_type"
        );
        $stmt->execute(['sem' => $semester]);
        $hoursByType = [];   // course code => [session type => hours]
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hoursByType[$r['course_code']][$r['session_type']] = (float) $r['hours'];
        }

        $courses = [];   // course code => row, so step 3 can find each row
        foreach ($courseRows as $r) {
            $types = $hoursByType[$r['code']] ?? [];          // [] = no sessions any more
            $type = self::pickSessionType(array_keys($types));

            $courses[$r['code']] = [
                'code'              => $r['code'],
                'name'              => $r['title'],
                'year'              => (int) $r['year_of_study'],
                'program'           => strtoupper($r['department']),
                'lecturer'          => $r['lecturer'] ?? '',
                'lecturer_name'     => $r['lecturer_name'] ?? '',
                'session_type'      => $type,
                // A number, not a string: the JS adds hours up, and "3" + 2
                // would concatenate.
                'hours'             => $types[$type] ?? 0.0,
                'target'            => $r['target_staff'] === null ? self::DEFAULT_TARGET : (int) $r['target_staff'],
                'target_is_default' => $r['target_staff'] === null,
                'has_sessions'      => $types !== [],
                // Every row starts with these, so a row nobody is on yet still
                // has the keys the JS reads.
                'instructors'       => [],
                'notes'             => [],
            ];
        }

        // 3. Everyone on those courses, oldest allocation first.
        $stmt = $pdo->prepare(
            "SELECT ss.course_code, ss.staff_code, ss.note
             FROM course_support_staff ss
             JOIN courses c ON c.code = ss.course_code
             WHERE c.semester = :sem
             ORDER BY ss.assigned_at, ss.staff_code"
        );
        $stmt->execute(['sem' => $semester]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($courses[$r['course_code']])) {
                continue;   // cannot happen (step 1 includes every course with people), but be safe
            }
            $courses[$r['course_code']]['instructors'][] = $r['staff_code'];
            if ($r['note'] !== null) {
                $courses[$r['course_code']]['notes'][$r['staff_code']] = $r['note'];
            }
        }

        // notes as an object, so an empty one is {} in the JSON rather than [].
        foreach ($courses as $code => $c) {
            $courses[$code]['notes'] = (object) $c['notes'];
        }

        return array_values($courses);
    }

    /**
     * Load per roster member: how many courses they are on, their weekly
     * hours from those courses, and how many duties they have this week.
     *   ['code', 'name', 'active', 'paused', 'courses' => 2, 'hours' => 5.0, 'duties' => 1]
     *
     * $weekDuties is DutyModel::between() for this week; each duty needs an
     * 'assigned' list.
     * People not in $roster (for example a senior on a course) are ignored.
     */
    public static function staffLoad(array $roster, array $courses, array $weekDuties): array
    {
        $load = [];
        foreach ($roster as $s) {
            $load[$s['code']] = [
                'code'    => $s['code'],
                'name'    => $s['name'],
                'active'  => $s['active'],
                'paused'  => $s['paused'],
                'courses' => 0,
                'hours'   => 0.0,
                'duties'  => 0,
            ];
        }

        foreach ($courses as $c) {
            foreach ($c['instructors'] as $code) {
                if (isset($load[$code])) {
                    $load[$code]['courses']++;
                    $load[$code]['hours'] += $c['hours'];
                }
            }
        }

        foreach ($weekDuties as $d) {
            foreach ($d['assigned'] as $code) {
                if (isset($load[$code])) {
                    $load[$code]['duties']++;
                }
            }
        }

        return array_values($load);
    }

    /**
     * Median weekly hours of the ACTIVE people in $load: the reference the
     * load bands are cut from. Same as medianLoad() in workload_matrix.js.
     */
    public static function medianHours(array $load): float
    {
        $hours = [];
        foreach ($load as $l) {
            if ($l['active']) {
                $hours[] = (float) $l['hours'];
            }
        }
        sort($hours);

        $n = count($hours);
        if ($n === 0) {
            return 0.0;
        }
        if ($n % 2 === 1) {
            return $hours[intdiv($n, 2)];                          // odd: the middle one
        }
        return ($hours[$n / 2 - 1] + $hours[$n / 2]) / 2;          // even: mean of the two middle ones
    }

    /**
     * Why load entry $l may not join course row $c, or '' if they may. The
     * server's copy of blockReason() in workload_matrix.js, whose comment says
     * the browser check is advisory and the server must re-check.
     */
    public static function blockReason(array $l, array $c, float $median): string
    {
        if (!$l['active']) {
            return 'Inactive';
        }
        if ($l['paused']) {
            return 'Temporarily paused';
        }
        if ($median > 0 && $l['hours'] + $c['hours'] >= $median * self::OVERLOAD) {
            return 'Would be overloaded';
        }
        return '';
    }

    // ------------------------------------------------------------------
    // Writes: who is on a course
    // ------------------------------------------------------------------

    /** Puts $staff on course $course. False if the course does not exist or the save failed. */
    public function assign(string $course, string $staff, string $actor): bool
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->courseSnapshot($pdo, $course);
            if ($snap === null) {
                $pdo->rollBack();
                return false;
            }
            $this->doAssign($pdo, $snap, $staff, $actor);
            $pdo->commit();
            return true;
        } catch (PDOException $e) {
            // e.g. two clicks racing: the second INSERT hits the primary key.
            $pdo->rollBack();
            return false;
        }
    }

    /** Takes $staff off course $course. False if they were not on it. */
    public function unassign(string $course, string $staff, string $actor, string $note = ''): bool
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->courseSnapshot($pdo, $course);
            if ($snap === null || !$this->doUnassign($pdo, $snap, $staff, $actor, $note)) {
                $pdo->rollBack();
                return false;
            }
            $pdo->commit();
            return true;
        } catch (PDOException $e) {
            $pdo->rollBack();
            return false;
        }
    }

    /**
     * Moves $from's place on a course to $to: the "Even out" suggestion's
     * Apply. Both halves in ONE transaction, so the course is never left
     * half-moved: if either part fails, neither happens.
     */
    public function move(string $course, string $from, string $to, string $actor): bool
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->courseSnapshot($pdo, $course);
            if ($snap === null || !$this->doUnassign($pdo, $snap, $from, $actor, 'moved to ' . $to)) {
                $pdo->rollBack();
                return false;
            }
            $this->doAssign($pdo, $snap, $to, $actor);
            $pdo->commit();
            return true;
        } catch (PDOException $e) {
            $pdo->rollBack();
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Writes: a course's target headcount
    // ------------------------------------------------------------------

    /**
     * Sets how many instructors $course needs. $target = null means "back to
     * the default": the override row is deleted, so the course follows
     * DEFAULT_TARGET again. The controller checks the course and the range.
     */
    public function setTarget(string $course, ?int $target, string $actor): void
    {
        $pdo = Database::getConnection();
        if ($target === null) {
            $pdo->prepare("DELETE FROM course_support WHERE course_code = :course")->execute(['course' => $course]);
            return;
        }
        // One statement for "insert, or update if the course already has a
        // row": the primary key is course_code, so a second save updates it.
        $pdo->prepare(
            "INSERT INTO course_support (course_code, target_staff, set_by)
             VALUES (:course, :target, :by)
             ON DUPLICATE KEY UPDATE target_staff = VALUES(target_staff), set_by = VALUES(set_by)"
        )->execute(['course' => $course, 'target' => $target, 'by' => $actor]);
    }

    // ------------------------------------------------------------------
    // Writes: pausing a member
    // ------------------------------------------------------------------

    /** Pauses $staff (no new allocations or duties). False if already paused. */
    public function pause(string $staff, ?string $reason, string $actor): bool
    {
        try {
            Database::getConnection()->prepare(
                "INSERT INTO allocation_pauses (staff_code, reason, paused_by) VALUES (:staff, :reason, :by)"
            )->execute(['staff' => $staff, 'reason' => $reason, 'by' => $actor]);
            return true;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {   // already has a pause row
                return false;
            }
            throw $e;
        }
    }

    /** Resumes $staff. False if they were not paused. */
    public function unpause(string $staff): bool
    {
        $stmt = Database::getConnection()->prepare("DELETE FROM allocation_pauses WHERE staff_code = :staff");
        $stmt->execute(['staff' => $staff]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Takes a member off every course and every duty from today on, logging
     * 'account deactivated' for each.
     * For StaffModel::deactivate(): it runs INSIDE that method's transaction
     * (hence the $pdo parameter and no transaction of its own), so the
     * deactivation and the release succeed or fail together.
     */
    public function releaseStaff(PDO $pdo, string $staff, string $actor): void
    {
        $stmt = $pdo->prepare("SELECT course_code FROM course_support_staff WHERE staff_code = :staff");
        $stmt->execute(['staff' => $staff]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $course) {
            $snap = $this->courseSnapshot($pdo, $course);
            $this->doUnassign($pdo, $snap, $staff, $actor, 'account deactivated');
        }

        // And every duty from today on (Phase 3). Past duties keep them.
        (new DutyModel())->releaseFuture($pdo, $staff, $actor);
    }

    // ------------------------------------------------------------------
    // Helpers for the writes. Each one expects the caller's transaction.
    // ------------------------------------------------------------------

    /**
     * What the History entry needs to know about a course, copied at the
     * moment of the change: code, title, the lecturer, and its session type
     * label right now ("Lab"). Null if the course does not exist.
     */
    private function courseSnapshot(PDO $pdo, string $course): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT c.code, c.title, c.semester, l.code AS lecturer, l.name AS lecturer_name
             FROM courses c
             LEFT JOIN staff l ON l.code = (
                 SELECT MIN(cs.staff_code) FROM course_staff cs
                 WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer')
             WHERE c.code = :course"
        );
        $stmt->execute(['course' => $course]);
        $snap = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($snap === false) {
            return null;
        }

        $types = $pdo->prepare(
            "SELECT DISTINCT session_type FROM timetable_sessions WHERE course_code = :course AND semester = :sem"
        );
        $types->execute(['course' => $course, 'sem' => $snap['semester']]);
        $snap['type'] = self::pickSessionType($types->fetchAll(PDO::FETCH_COLUMN));
        return $snap;
    }

    /**
     * Adds the allocation, the matching course_staff instructor row, and the
     * History entry. Throws PDOException if they are already on the course
     * (primary key), which makes the caller roll everything back.
     */
    private function doAssign(PDO $pdo, array $snap, string $staff, string $actor): void
    {
        $pdo->prepare(
            "INSERT INTO course_support_staff (course_code, staff_code, assigned_by) VALUES (:course, :staff, :by)"
        )->execute(['course' => $snap['code'], 'staff' => $staff, 'by' => $actor]);

        // IGNORE: if they are this course's lecturer, that row stays as it is.
        $pdo->prepare(
            "INSERT IGNORE INTO course_staff (course_code, staff_code, assignment_role)
             VALUES (:course, :staff, 'instructor')"
        )->execute(['course' => $snap['code'], 'staff' => $staff]);

        $this->logCourseEvent($snap, $staff, 'added', null, $actor);
    }

    /**
     * Removes the allocation and their course_staff instructor row, and
     * writes the History entry. Returns false (and changes nothing) if they
     * were not on the course.
     */
    private function doUnassign(PDO $pdo, array $snap, string $staff, string $actor, string $note): bool
    {
        $del = $pdo->prepare("DELETE FROM course_support_staff WHERE course_code = :course AND staff_code = :staff");
        $del->execute(['course' => $snap['code'], 'staff' => $staff]);
        if ($del->rowCount() === 0) {
            return false;
        }

        // Only the 'instructor' row: if they are also the lecturer, keep that.
        $pdo->prepare(
            "DELETE FROM course_staff
             WHERE course_code = :course AND staff_code = :staff AND assignment_role = 'instructor'"
        )->execute(['course' => $snap['code'], 'staff' => $staff]);

        $this->logCourseEvent($snap, $staff, 'removed', $note === '' ? null : $note, $actor);
        return true;
    }

    /** One kind = 'course' History row, with the course and lecturer copied in. */
    private function logCourseEvent(array $snap, string $staff, string $how, ?string $note, string $actor): void
    {
        (new AllocationLogModel())->record([
            'kind'          => 'course',
            'event_date'    => date('Y-m-d'),   // PHP and MySQL share a timezone (Database::init)
            'staff_code'    => $staff,
            'how'           => $how,
            'note'          => $note,
            'course_code'   => $snap['code'],
            'course_name'   => $snap['title'],
            'lecturer_code' => $snap['lecturer'],
            'lecturer_name' => $snap['lecturer_name'],
            'title'         => self::SESSION_TYPES[$snap['type']],
            'actor_code'    => $actor,
        ]);
    }
}
