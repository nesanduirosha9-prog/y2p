<?php

namespace app\models;

use app\core\Database;
use app\core\Uuid;
use app\core\WorkloadPrototypeData;
use PDO;
use PDOException;

// CourseWorkloadModel: the Coordinator's semester allocation matrix
// (Workload → Courses). Tables: course_engagements (040), engagement_staff
// (041), allocation_pauses (042), plus the lecturer rows of course_staff.
//
// Each method replaces one WorkloadPrototypeData method and returns exactly
// the shape that method returned, so the view and workload_matrix.js do not
// change:
//   roster()    replaces staff()      the junior staff who can be allocated
//   courses()   replaces courses()    one row per course x engagement type
//   staffLoad() replaces staffLoad()  courses / hours / duties per person
//
// staffLoad(), medianHours() and blockReason() are static and run no SQL:
// they are plain arithmetic over what roster() and courses() returned, so
// the controller can re-check an assignment with the SAME rules the browser
// used (workload_matrix.js computeLoad() / medianLoad() / blockReason()), and
// the duty allocator (Phase 3) can reuse the load numbers.
//
// Writes (called by coordinator/AllocationsController, Coordinator only):
//   assign() / unassign() / move()       people on a row
//   createEngagement() / updateEngagement() / deleteEngagement()   the rows
//   pause() / unpause()                  allocation_pauses
//   releaseStaff()                       for StaffModel::deactivate()
// Every change to who is on a row, in one transaction:
//   - engagement_staff is changed,
//   - course_staff is kept in step (decision D2): being on any row of a
//     course makes you an 'instructor' of it there; leaving your last row of
//     that course removes the instructor row. The timetable and course pages
//     read instructors from course_staff;
//   - one allocation_log row is written per person (kind = 'course'), so the
//     History tab can show it even after the row itself is gone.
// The real work is in doAssign() / doUnassign(), which run inside a
// transaction the caller has already opened. That is how move() can do both
// halves atomically, and how releaseStaff() can run inside deactivate()'s.
// The controller validates first (who, which row, overloaded?); these methods
// only report whether the database change happened.
class CourseWorkloadModel
{
    /**
     * The five kinds of support a course can need: the matrix's Engagement
     * filter and row labels. The keys are exactly the ENUM values of
     * course_engagements.engagement_type (migration 040).
     */
    public const ENGAGEMENTS = [
        'practical'            => 'Practicals',
        'tutorial'             => 'Tutorials',
        'assignment_marking'   => 'Assignment Marking',
        'coordination_lecture' => 'Coordination (Lecture)',
        'coordination_project' => 'Coordination (Projects)',
    ];

    /**
     * A person whose weekly hours would reach this multiple of the median is
     * "overloaded" and cannot be given another row. MUST stay equal to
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
     * Every engagement row of one semester, one entry per course x type:
     *   ['id' => '7f0c…', 'code' => 'CS2201', 'name' => 'Data Structures & Algorithms',
     *    'year' => 2, 'program' => 'CS', 'lecturer' => 'PRM',
     *    'lecturer_name' => 'Prof. R. Munasinghe', 'engagement' => 'practical',
     *    'hours' => 3.0, 'target' => 3,
     *    'instructors' => ['MAB', 'TSS'], 'notes' => {'MAB': 'Lab Lead'}]
     *
     * Two queries (the rows, then everyone on them), joined up in PHP, so the
     * number of queries does not grow with the number of rows.
     */
    public function courses(int $semester): array
    {
        $pdo = Database::getConnection();

        // 1. The rows. "The lecturer" is the course's lecturer in course_staff,
        //    the lowest code when a course has two (CS3301 has DSC and PKA).
        $stmt = $pdo->prepare(
            "SELECT e.id, c.code, c.title, c.year_of_study, c.department,
                    e.engagement_type, e.hours_per_week, e.target_staff,
                    l.code AS lecturer, l.name AS lecturer_name
             FROM course_engagements e
             JOIN courses c ON c.code = e.course_code
             LEFT JOIN staff l ON l.code = (
                 SELECT MIN(cs.staff_code) FROM course_staff cs
                 WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer')
             WHERE c.semester = :sem
             ORDER BY c.department, c.year_of_study, c.code, e.engagement_type"
        );
        $stmt->execute(['sem' => $semester]);

        $courses = [];   // engagement id => row, so step 2 can find each row
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $courses[$r['id']] = [
                'id'            => $r['id'],
                'code'          => $r['code'],
                'name'          => $r['title'],
                'year'          => (int) $r['year_of_study'],
                'program'       => strtoupper($r['department']),
                'lecturer'      => $r['lecturer'] ?? '',
                'lecturer_name' => $r['lecturer_name'] ?? '',
                'engagement'    => $r['engagement_type'],
                // A number, not the "3.0" string MySQL returns for DECIMAL:
                // the JS adds hours up, and "3.0" + 2 would concatenate.
                'hours'         => (float) $r['hours_per_week'],
                'target'        => (int) $r['target_staff'],
                // Every row starts with these, so a row nobody is on yet still
                // has the keys the JS reads.
                'instructors'   => [],
                'notes'         => [],
            ];
        }

        // 2. Everyone on those rows, oldest allocation first.
        $stmt = $pdo->prepare(
            "SELECT es.engagement_id, es.staff_code, es.note
             FROM engagement_staff es
             JOIN course_engagements e ON e.id = es.engagement_id
             JOIN courses c ON c.code = e.course_code
             WHERE c.semester = :sem
             ORDER BY es.assigned_at, es.staff_code"
        );
        $stmt->execute(['sem' => $semester]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = $r['engagement_id'];
            $courses[$id]['instructors'][] = $r['staff_code'];
            if ($r['note'] !== null) {
                $courses[$id]['notes'][$r['staff_code']] = $r['note'];
            }
        }

        // notes as an object, so an empty one is {} in the JSON rather than [].
        foreach ($courses as $id => $c) {
            $courses[$id]['notes'] = (object) $c['notes'];
        }

        return array_values($courses);
    }

    /**
     * Load per roster member: how many engagement rows they are on, their
     * weekly hours from those rows, and how many duties they have this week.
     *   ['code', 'name', 'active', 'paused', 'courses' => 2, 'hours' => 5.0, 'duties' => 1]
     *
     * A port of WorkloadPrototypeData::staffLoad() with its inputs passed in.
     * $weekDuties is [] until Phase 3; each duty needs an 'assigned' list.
     * People not in $roster (for example a senior on a row) are ignored.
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
     * Why load entry $l may not join row $c, or '' if they may. The server's
     * copy of blockReason() in workload_matrix.js, whose comment says the
     * browser check is advisory and the server must re-check.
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
    // Writes: people on a row
    // ------------------------------------------------------------------

    /** Puts $staff on engagement $engagementId. False if the row does not exist or the save failed. */
    public function assign(string $engagementId, string $staff, string $actor): bool
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->engagementSnapshot($pdo, $engagementId);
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

    /** Takes $staff off engagement $engagementId. False if they were not on it. */
    public function unassign(string $engagementId, string $staff, string $actor, string $note = ''): bool
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->engagementSnapshot($pdo, $engagementId);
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
     * Moves a row's place from $from to $to: the rebalance panel's "Apply".
     * Both halves in ONE transaction, so the row is never left half-moved:
     * if either part fails, neither happens.
     */
    public function move(string $engagementId, string $from, string $to, string $actor): bool
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->engagementSnapshot($pdo, $engagementId);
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
    // Writes: the rows themselves
    // ------------------------------------------------------------------

    /**
     * Adds a row (course x type) and returns its new id, or null if that
     * course already has a row of that type. The controller checks the course
     * and the ranges first; the CHECK constraints in 040 are the backstop.
     */
    public function createEngagement(string $course, string $type, float $hours, int $target): ?string
    {
        $id = Uuid::v4();
        try {
            Database::getConnection()->prepare(
                "INSERT INTO course_engagements (id, course_code, engagement_type, hours_per_week, target_staff)
                 VALUES (:id, :course, :type, :hours, :target)"
            )->execute(['id' => $id, 'course' => $course, 'type' => $type, 'hours' => $hours, 'target' => $target]);
        } catch (PDOException $e) {
            // 1062 = duplicate key: uq_engagement_course_type. Anything else
            // (a missing course, a failed CHECK) is a real error: let it surface.
            if (($e->errorInfo[1] ?? null) === 1062) {
                return null;
            }
            throw $e;
        }
        return $id;
    }

    /** Changes a row's hours and target. False if the row does not exist. */
    public function updateEngagement(string $id, float $hours, int $target): bool
    {
        $pdo = Database::getConnection();
        $pdo->prepare(
            "UPDATE course_engagements SET hours_per_week = :hours, target_staff = :target WHERE id = :id"
        )->execute(['id' => $id, 'hours' => $hours, 'target' => $target]);

        // Not rowCount(): MySQL counts CHANGED rows, so saving the same values
        // again would report 0. Ask whether the row exists instead.
        $check = $pdo->prepare("SELECT 1 FROM course_engagements WHERE id = :id");
        $check->execute(['id' => $id]);
        return (bool) $check->fetchColumn();
    }

    /**
     * Deletes a row. Everyone on it is taken off first through doUnassign(),
     * so each gets a 'removed' History entry and course_staff stays in step;
     * then the row goes. False if it does not exist.
     */
    public function deleteEngagement(string $id, string $actor): bool
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->engagementSnapshot($pdo, $id);
            if ($snap === null) {
                $pdo->rollBack();
                return false;
            }
            foreach ($this->staffOn($pdo, $id) as $staff) {
                $this->doUnassign($pdo, $snap, $staff, $actor, 'engagement removed');
            }
            $pdo->prepare("DELETE FROM course_engagements WHERE id = :id")->execute(['id' => $id]);
            $pdo->commit();
            return true;
        } catch (PDOException $e) {
            $pdo->rollBack();
            return false;
        }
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
     * Takes a member off every row, logging 'account deactivated' for each.
     * For StaffModel::deactivate(): it runs INSIDE that method's transaction
     * (hence the $pdo parameter and no transaction of its own), so the
     * deactivation and the release succeed or fail together.
     */
    public function releaseStaff(PDO $pdo, string $staff, string $actor): void
    {
        $stmt = $pdo->prepare("SELECT engagement_id FROM engagement_staff WHERE staff_code = :staff");
        $stmt->execute(['staff' => $staff]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $engagementId) {
            $snap = $this->engagementSnapshot($pdo, $engagementId);
            $this->doUnassign($pdo, $snap, $staff, $actor, 'account deactivated');
        }
    }

    // ------------------------------------------------------------------
    // Helpers for the writes. Each one expects the caller's transaction.
    // ------------------------------------------------------------------

    /**
     * What the History entry needs to know about a row, copied at the moment
     * of the change: course code and title, the lecturer, and the row's label
     * ("Practicals"). Null if the row does not exist.
     */
    private function engagementSnapshot(PDO $pdo, string $id): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT e.id, e.engagement_type, c.code, c.title,
                    l.code AS lecturer, l.name AS lecturer_name
             FROM course_engagements e
             JOIN courses c ON c.code = e.course_code
             LEFT JOIN staff l ON l.code = (
                 SELECT MIN(cs.staff_code) FROM course_staff cs
                 WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer')
             WHERE e.id = :id"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Staff codes currently on one row. */
    private function staffOn(PDO $pdo, string $engagementId): array
    {
        $stmt = $pdo->prepare("SELECT staff_code FROM engagement_staff WHERE engagement_id = :id");
        $stmt->execute(['id' => $engagementId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Adds the allocation, the matching course_staff instructor row, and the
     * History entry. Throws PDOException if they are already on the row
     * (primary key), which makes the caller roll everything back.
     */
    private function doAssign(PDO $pdo, array $snap, string $staff, string $actor): void
    {
        $pdo->prepare(
            "INSERT INTO engagement_staff (engagement_id, staff_code, assigned_by) VALUES (:id, :staff, :by)"
        )->execute(['id' => $snap['id'], 'staff' => $staff, 'by' => $actor]);

        // IGNORE: they may already be an instructor of this course through
        // another row, or its lecturer; either way that row stays as it is.
        $pdo->prepare(
            "INSERT IGNORE INTO course_staff (course_code, staff_code, assignment_role)
             VALUES (:course, :staff, 'instructor')"
        )->execute(['course' => $snap['code'], 'staff' => $staff]);

        $this->logCourseEvent($snap, $staff, 'added', null, $actor);
    }

    /**
     * Removes the allocation; if that was their last row of this course,
     * removes their course_staff instructor row too; writes the History
     * entry. Returns false (and changes nothing) if they were not on the row.
     */
    private function doUnassign(PDO $pdo, array $snap, string $staff, string $actor, string $note): bool
    {
        $del = $pdo->prepare("DELETE FROM engagement_staff WHERE engagement_id = :id AND staff_code = :staff");
        $del->execute(['id' => $snap['id'], 'staff' => $staff]);
        if ($del->rowCount() === 0) {
            return false;
        }

        // Asked AFTER the delete, so the row just removed is not counted.
        $left = $pdo->prepare(
            "SELECT COUNT(*) FROM engagement_staff es
             JOIN course_engagements e ON e.id = es.engagement_id
             WHERE es.staff_code = :staff AND e.course_code = :course"
        );
        $left->execute(['staff' => $staff, 'course' => $snap['code']]);
        if ((int) $left->fetchColumn() === 0) {
            // Only the 'instructor' row: if they are also the lecturer, keep that.
            $pdo->prepare(
                "DELETE FROM course_staff
                 WHERE course_code = :course AND staff_code = :staff AND assignment_role = 'instructor'"
            )->execute(['course' => $snap['code'], 'staff' => $staff]);
        }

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
            'title'         => self::ENGAGEMENTS[$snap['engagement_type']],
            'engagement_id' => $snap['id'],
            'actor_code'    => $actor,
        ]);
    }
}
