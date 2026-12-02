<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use app\services\WorkloadNotifier;
use PDO;
use PDOException;

// AllocationWriter: every WRITE behind the Coordinator's allocation matrix.
// Called by coordinator/AllocationsController (Coordinator only), and
// releaseStaff() by Part 3's StaffModel::deactivate().
//
//   assign() / unassign() / move()       who is on a course
//   setType() / setTarget() / setHours() a course's settings (course_support)
//   copySettings()                       settings from the last time it ran
//   pause() / unpause()                  allocation_pauses
//   releaseStaff()                       for StaffModel::deactivate()
//
// Every write goes to the CURRENT term (writableTerm(): TermModel::current()
// after TermModel::assertWritable(), which throws \DomainException -> 409
// when no term is published). No write ever takes a term from the request.
//
// Every change to who is on a course, in one transaction:
//   - course_support_staff is changed,
//   - course_staff is kept in step (decision D2): being on a course makes
//     you its 'instructor' there; leaving it removes that row. The timetable
//     and course pages read instructors from course_staff;
//   - one allocation_log row is written (kind = 'course'), so the History tab
//     can show it even after the allocation itself is gone;
//   - the person is told (WorkloadNotifier), but only once the transaction
//     has committed: flush() after commit, discard() after a rollback.
// The real work is in doAssign() / doUnassign(), which run inside a
// transaction the caller has already opened. That is how move() does both
// halves atomically, and how releaseStaff() runs inside deactivate()'s.
// The controller validates first (who, which course, overloaded?) with
// WorkloadRules; these methods only report whether the database change
// happened.
//
// The matrix reads it needs (the rows, the roster, the earlier settings)
// come from CourseWorkloadModel; courseSnapshot() and releaseStaff() run
// their own small SELECTs inside the write's transaction. (Part of
// CourseWorkloadModel until 2026-11-29.)
class AllocationWriter
{
    /** The reads every write needs: the term's rows, the roster. */
    private CourseWorkloadModel $reads;

    public function __construct()
    {
        $this->reads = new CourseWorkloadModel();
    }

    // ------------------------------------------------------------------
    // Writes: who is on a course
    // ------------------------------------------------------------------

    /**
     * Puts $staff on course $course in the current term. False if the course
     * does not exist or the save failed.
     * @throws \DomainException no published term (every writer below too)
     */
    public function assign(string $course, string $staff, string $actor): bool
    {
        $term = $this->writableTerm();
        $pdo  = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->courseSnapshot($pdo, $course, $term);
            if ($snap === null) {
                $pdo->rollBack();
                return false;
            }
            $this->doAssign($pdo, $snap, $staff, $actor);
            $pdo->commit();
            WorkloadNotifier::flush();
            return true;
        } catch (PDOException $e) {
            // e.g. two clicks racing: the second INSERT hits the primary key.
            $pdo->rollBack();
            WorkloadNotifier::discard();
            return false;
        }
    }

    /** Takes $staff off course $course. False if they were not on it. */
    public function unassign(string $course, string $staff, string $actor, string $note = ''): bool
    {
        $term = $this->writableTerm();
        $pdo  = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->courseSnapshot($pdo, $course, $term);
            if ($snap === null || !$this->doUnassign($pdo, $snap, $staff, $actor, $note)) {
                $pdo->rollBack();
                WorkloadNotifier::discard();
                return false;
            }
            $pdo->commit();
            WorkloadNotifier::flush();
            return true;
        } catch (PDOException $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();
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
        $term = $this->writableTerm();
        $pdo  = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->courseSnapshot($pdo, $course, $term);
            if ($snap === null || !$this->doUnassign($pdo, $snap, $from, $actor, 'moved to ' . $to)) {
                $pdo->rollBack();
                WorkloadNotifier::discard();
                return false;
            }
            $this->doAssign($pdo, $snap, $to, $actor);
            $pdo->commit();
            WorkloadNotifier::flush();
            return true;
        } catch (PDOException $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Writes: a course's settings (course_support)
    // ------------------------------------------------------------------

    /**
     * Sets a course's type: one of SUPPORT_TYPES' keys, or null for "back to
     * the default" (what the timetable gives). The controller checks the key.
     */
    public function setType(string $course, ?string $type, string $actor): void
    {
        $this->saveSettings($this->writableTerm(), $course, ['support_type' => $type], $actor);
    }

    /**
     * Sets how many instructors $course needs. $target = null means "back to
     * the default", DEFAULT_TARGET. The controller checks the course and the
     * range.
     */
    public function setTarget(string $course, ?int $target, string $actor): void
    {
        $this->saveSettings($this->writableTerm(), $course, ['target_staff' => $target], $actor);
    }

    /**
     * Sets a course's "Course Workload" figures, all five at once:
     *   ['lecture_hours' => 2.0, 'coursework_hours' => null, 'students' => 230,
     *    'tal_code' => 'TSS', 'tal_share' => 0.3]
     * null means "back to the default" (the timetable's hours, no students
     * entered, no TAL). The controller checks every value first.
     */
    public function setHours(string $course, array $values, string $actor): void
    {
        $this->saveSettings($this->writableTerm(), $course, [
            'lecture_hours'    => $values['lecture_hours'],
            'coursework_hours' => $values['coursework_hours'],
            'students'         => $values['students'],
            'tal_code'         => $values['tal_code'],
            'tal_share'        => $values['tal_share'],
        ], $actor);
    }

    /**
     * Saves some columns of $course's course_support row in $term, creating
     * the row if it has none. $values is column => value, for example
     * ['support_type' => 'tutorials'].
     *
     * Two statements:
     *   1. INSERT ... ON DUPLICATE KEY UPDATE: "insert, or update if the
     *      course already has a row in this term" ((term_id, course_code) is
     *      the primary key). Only the columns in $values change; the others
     *      keep what they had.
     *   2. If every setting is now NULL, the row holds nothing but defaults,
     *      so it is deleted (a row exists only when something was changed).
     * No transaction: each statement is safe on its own, and step 2 can run
     * again at any time without harm.
     *
     * The column NAMES are written into the SQL text, which is why each one
     * must be in SETTING_COLUMNS: they come from this class, never from the
     * request. The VALUES are bound as usual.
     */
    private function saveSettings(array $term, string $course, array $values, string $actor): void
    {
        $columns = array_keys($values);
        foreach ($columns as $column) {
            if (!in_array($column, WorkloadRules::SETTING_COLUMNS, true)) {
                throw new \InvalidArgumentException('Not a course setting: ' . $column);
            }
        }

        // e.g. "support_type" -> ":support_type" and "support_type = VALUES(support_type)"
        $placeholders = array_map(fn($col) => ':' . $col, $columns);
        $updates      = array_map(fn($col) => $col . ' = VALUES(' . $col . ')', $columns);

        $pdo = Database::getConnection();
        $pdo->prepare(
            "INSERT INTO course_support (term_id, course_code, set_by, " . implode(', ', $columns) . ")
             VALUES (:term, :course, :by, " . implode(', ', $placeholders) . ")
             ON DUPLICATE KEY UPDATE set_by = VALUES(set_by), " . implode(', ', $updates)
        )->execute(['term' => $term['id'], 'course' => $course, 'by' => $actor] + $values);

        // (A row with frozen values is never deleted; only an archived term
        // has those, and nothing writes to an archived term.)
        $pdo->prepare(
            "DELETE FROM course_support
             WHERE term_id = :term AND course_code = :course
               AND support_type IS NULL AND target_staff IS NULL
               AND lecture_hours IS NULL AND coursework_hours IS NULL
               AND students IS NULL AND tal_code IS NULL AND tal_share IS NULL
               AND frozen_type IS NULL AND frozen_lecture_hours IS NULL AND frozen_coursework_hours IS NULL"
        )->execute(['term' => $term['id'], 'course' => $course]);
    }

    // ------------------------------------------------------------------
    // Writes: "Copy settings from last time" (Phase 8)
    // ------------------------------------------------------------------

    /**
     * "Copy settings from last time": for course $course, or for every course
     * of the current term when $course is null, copies what the Coordinator
     * SET the most recent earlier time the course ran (previousSettings()):
     * type, target, lecture / coursework hours, students, TAL and share.
     *
     * The seven columns are copied as they were, NULL included: a value that
     * followed the timetable then follows the NEW timetable now. The frozen_*
     * values are never copied. Nobody is allocated: people are never copied.
     * A TAL who is no longer an active junior, or is paused, is left out (with
     * a note), the same people setHours() would refuse.
     *
     * Overwrites the current term's settings of those courses, in ONE
     * transaction: all of them change, or (on an error) none.
     * Returns:
     *   ['copied'  => ['CS3302' => 'Semester 1 2025/26', …],   course => from
     *    'nothing' => ['CS3303', …],      no earlier term had anything set
     *    'notes'   => ['TSS is paused, so CS1102 was copied without its TAL.']]
     * The controller checks that $course is a row of the current term.
     * @throws \DomainException no published term
     */
    public function copySettings(?string $course, string $actor): array
    {
        $term     = $this->writableTerm();
        $previous = $this->reads->previousSettings($term);
        $codes    = $course !== null ? [$course] : array_column($this->reads->courses($term), 'code');

        // Who may be a TAL: active juniors who are not paused (roster()).
        $usable = [];
        foreach ($this->reads->roster() as $r) {
            $usable[$r['code']] = $r['active'] && !$r['paused'];
        }

        $out = ['copied' => [], 'nothing' => [], 'notes' => []];
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            foreach ($codes as $code) {
                if (!isset($previous[$code])) {
                    $out['nothing'][] = $code;
                    continue;
                }
                $p = $previous[$code];
                $values = [];
                foreach (WorkloadRules::SETTING_COLUMNS as $column) {
                    $values[$column] = $p[$column];
                }
                if ($values['tal_code'] !== null && !($usable[$values['tal_code']] ?? false)) {
                    $out['notes'][] = $values['tal_code'] . ' is no longer available as a TAL, so '
                                    . $code . ' was copied without its TAL.';
                    $values['tal_code']  = null;
                    $values['tal_share'] = null;
                }
                $this->saveSettings($term, $code, $values, $actor);
                $out['copied'][$code] = $p['term_label'];
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $out;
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
        // The current term's courses only: past terms keep who was on them.
        // With no published term there is nothing current to release.
        $term = TermModel::current();
        if ($term !== null) {
            $stmt = $pdo->prepare("SELECT course_code FROM course_support_staff WHERE term_id = :term AND staff_code = :staff");
            $stmt->execute(['term' => $term['id'], 'staff' => $staff]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $course) {
                $snap = $this->courseSnapshot($pdo, $course, $term);
                $this->doUnassign($pdo, $snap, $staff, $actor, 'account deactivated');
            }
        }

        // And every duty from today on (Phase 3). Past duties keep them.
        (new DutyModel())->releaseFuture($pdo, $staff, $actor);
    }

    // ------------------------------------------------------------------
    // Helpers for the writes. Each one expects the caller's transaction.
    // ------------------------------------------------------------------

    /**
     * The term every write goes to: the current one. Throws (-> 409) if no
     * term is published, through the one shared guard.
     * @throws \DomainException
     */
    private function writableTerm(): array
    {
        $term = TermModel::current();
        TermModel::assertWritable($term);
        return $term;
    }

    /**
     * What the History entry needs to know about a course, copied at the
     * moment of the change: code, title, the lecturer, its type label in
     * $term right now ("Practicals", or "Not set"), and the term. Null if the
     * course does not exist.
     */
    private function courseSnapshot(PDO $pdo, string $course, array $term): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT c.code, c.title, l.code AS lecturer, l.name AS lecturer_name,
                    sup.support_type
             FROM courses c
             LEFT JOIN course_support sup ON sup.term_id = :term AND sup.course_code = c.code
             LEFT JOIN staff l ON l.code = (
                 SELECT cs.staff_code FROM course_staff cs
                 WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer'
                 ORDER BY cs.is_lead DESC, cs.staff_code LIMIT 1)
             WHERE c.code = :course"
        );
        $stmt->execute(['term' => $term['id'], 'course' => $course]);
        $snap = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($snap === false) {
            return null;
        }

        // The saved type, else the timetable's default, the same as courses().
        $type = $snap['support_type'];
        if ($type === null) {
            $types = $pdo->prepare(
                "SELECT DISTINCT session_type FROM timetable_sessions WHERE course_code = :course AND semester = :sem"
            );
            $types->execute(['course' => $course, 'sem' => $term['semester']]);
            $type = WorkloadRules::defaultType($types->fetchAll(PDO::FETCH_COLUMN));
        }
        $snap['type_label'] = WorkloadRules::typeLabel($type);
        $snap['term_id']    = $term['id'];
        $snap['term_label'] = $term['label'];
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
            "INSERT INTO course_support_staff (term_id, course_code, staff_code, assigned_by) VALUES (:term, :course, :staff, :by)"
        )->execute(['term' => $snap['term_id'], 'course' => $snap['code'], 'staff' => $staff, 'by' => $actor]);

        // IGNORE: if they are this course's lecturer, that row stays as it is.
        $pdo->prepare(
            "INSERT IGNORE INTO course_staff (course_code, staff_code, assignment_role)
             VALUES (:course, :staff, 'instructor')"
        )->execute(['course' => $snap['code'], 'staff' => $staff]);

        $this->logCourseEvent($snap, $staff, 'added', null, $actor);
        WorkloadNotifier::queue($staff, 'Course allocation',
            'Added to ' . $snap['code'] . ' ' . $snap['title'] . ' (' . $snap['type_label'] . ') for this semester', 'success');
    }

    /**
     * Removes the allocation and their course_staff instructor row, and
     * writes the History entry. Returns false (and changes nothing) if they
     * were not on the course.
     */
    private function doUnassign(PDO $pdo, array $snap, string $staff, string $actor, string $note): bool
    {
        $del = $pdo->prepare("DELETE FROM course_support_staff WHERE term_id = :term AND course_code = :course AND staff_code = :staff");
        $del->execute(['term' => $snap['term_id'], 'course' => $snap['code'], 'staff' => $staff]);
        if ($del->rowCount() === 0) {
            return false;
        }

        // Only the 'instructor' row: if they are also the lecturer, keep that.
        $pdo->prepare(
            "DELETE FROM course_staff
             WHERE course_code = :course AND staff_code = :staff AND assignment_role = 'instructor'"
        )->execute(['course' => $snap['code'], 'staff' => $staff]);

        $this->logCourseEvent($snap, $staff, 'removed', $note === '' ? null : $note, $actor);
        WorkloadNotifier::queue($staff, 'Course allocation',
            'Removed from ' . $snap['code'] . ' ' . $snap['title'] . ($note === '' ? '' : ' — ' . $note), 'warning');
        return true;
    }

    /** One kind = 'course' History row, with the course and lecturer copied in. */
    private function logCourseEvent(array $snap, string $staff, string $how, ?string $note, string $actor): void
    {
        (new AllocationLogModel())->record([
            'term_id'       => $snap['term_id'],
            'term_label'    => $snap['term_label'],
            'kind'          => 'course',
            'event_date'    => Clock::today(),
            'staff_code'    => $staff,
            'how'           => $how,
            'note'          => $note,
            'course_code'   => $snap['code'],
            'course_name'   => $snap['title'],
            'lecturer_code' => $snap['lecturer'],
            'lecturer_name' => $snap['lecturer_name'],
            'title'         => $snap['type_label'],
            'actor_code'    => $actor,
        ]);
    }
}
