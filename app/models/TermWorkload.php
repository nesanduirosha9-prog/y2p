<?php

namespace app\models;

use app\core\Clock;
use app\services\WorkloadNotifier;
use PDO;

// TermWorkload: what Workload does when a new semester term is published.
// TermModel::publish() (Part 2's Approve) calls onTermPublished() inside its
// transaction, BEFORE the statuses change. See guide 09 §4.
// (Part of CourseWorkloadModel until 2026-11-29.)
class TermWorkload
{
    /**
     * TermModel::publish()'s hook: closes the old term's Workload and opens
     * the new one, inside publish()'s transaction (hence $pdo, and no
     * transaction of its own). Runs BEFORE the statuses change, so $old is
     * still the published term and courses($old) still reads the timetable.
     *   1. FREEZE $old: for every course of it, write what the TIMETABLE
     *      gives it now (the defaults its settings override: the type its
     *      sessions suggest, its lecture and coursework hours a week) into
     *      frozen_*, inserting a row for a course that had none. From now on
     *      the archived term reads `setting ?? frozen`, which is exactly what
     *      the matrix showed, and never the timetable again.
     *   2. Cancel $old's still-pending duty requests: the semester they were
     *      for is over ("The semester ended before it was decided."). Their
     *      lecturer and sender are told: queued here, sent by publish()
     *      after the commit (WorkloadNotifier).
     *   2b. Write $old's passed covers into allocation_log (kind 'cover',
     *      AllocationLogModel::freezeCovers()): History keeps showing them.
     *   3. course_staff's instructor rows mirror the current term (D2): empty
     *      them and rebuild them from $new's allocations, which for a new
     *      term is nobody.
     * Nothing else is deleted, and no existing History row is touched.
     * $old is null the very first time a term is published.
     * Returns what it did, for the caller or a test:
     *   ['frozen' => 15, 'cancelled' => 2, 'covers' => 6, 'instructors' => 0]
     */
    public function onTermPublished(PDO $pdo, ?array $old, array $new): array
    {
        $done = ['frozen' => 0, 'cancelled' => 0, 'covers' => 0, 'instructors' => 0];

        if ($old !== null) {
            // 1. Freeze.
            $freeze = $pdo->prepare(
                "INSERT INTO course_support (term_id, course_code, frozen_type, frozen_lecture_hours, frozen_coursework_hours)
                 VALUES (:term, :course, :type, :lecture, :coursework)
                 ON DUPLICATE KEY UPDATE frozen_type = VALUES(frozen_type),
                                         frozen_lecture_hours = VALUES(frozen_lecture_hours),
                                         frozen_coursework_hours = VALUES(frozen_coursework_hours)"
            );
            // The timetable's type per course (defaultType() of its session
            // types), the default a Coordinator's type overrides.
            $stmt = $pdo->prepare("SELECT DISTINCT course_code, session_type FROM timetable_sessions WHERE semester = :sem");
            $stmt->execute(['sem' => $old['semester']]);
            $sessionTypes = [];   // course code => ['lecture', 'lab', …]
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $sessionTypes[$r['course_code']][] = $r['session_type'];
            }

            foreach ((new CourseWorkloadModel())->courses($old) as $c) {
                $freeze->execute([
                    'term'       => $old['id'],
                    'course'     => $c['code'],
                    'type'       => WorkloadRules::defaultType($sessionTypes[$c['code']] ?? []),
                    'lecture'    => $c['timetable_lecture_hours'],
                    'coursework' => $c['timetable_coursework_hours'],
                ]);
                $done['frozen']++;
            }

            // 2. Its pending requests: the lecturer it was for and the sender
            //    are told (queued now, sent once publish() has committed).
            $pending = $pdo->prepare(
                "SELECT q.requester_code, q.sent_by_code, q.title, q.course_code
                 FROM duty_requests q WHERE q.term_id = :term AND q.status = 'pending'"
            );
            $pending->execute(['term' => $old['id']]);
            foreach ($pending->fetchAll(PDO::FETCH_ASSOC) as $q) {
                $line = $q['title'] . ' (' . $q['course_code'] . '): ' . TermModel::label($old)
                      . ' ended before it was decided, so it was cancelled.';
                foreach (array_unique(array_filter([$q['requester_code'], $q['sent_by_code']])) as $code) {
                    WorkloadNotifier::queue($code, 'Duty request cancelled', $line, 'warning');
                }
            }
            $cancel = $pdo->prepare(
                "UPDATE duty_requests
                 SET status = 'cancelled', decided_at = :now,
                     decision_note = 'The semester ended before it was decided.'
                 WHERE term_id = :term AND status = 'pending'"
            );
            $cancel->execute(['term' => $old['id'], 'now' => Clock::nowSql()]);
            $done['cancelled'] = $cancel->rowCount();

            // 2b. Its passed covers go into the log (Phase 9): once archived
            //     it keeps no sessions to work them out from, and History
            //     must still show "Covering for MAB".
            $done['covers'] = (new AllocationLogModel())->freezeCovers($old, Clock::today());
        }

        // 3. The instructor mirror follows the new current term.
        $pdo->exec("DELETE FROM course_staff WHERE assignment_role = 'instructor'");
        $mirror = $pdo->prepare(
            "INSERT IGNORE INTO course_staff (course_code, staff_code, assignment_role)
             SELECT course_code, staff_code, 'instructor' FROM course_support_staff WHERE term_id = :term"
        );
        $mirror->execute(['term' => $new['id']]);
        $done['instructors'] = $mirror->rowCount();

        return $done;
    }
}
