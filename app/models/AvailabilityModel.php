<?php

namespace app\models;

use app\core\Database;
use PDO;

// AvailabilityModel: when each junior staff member is free (Workload → Who's
// free), and who is on leave. Who's free (js/whos_free.js) draws both, and
// the server-side allocator (DutyAllocator) decides with them.
//
// Reads only.
//
// grid()          free slots per person per weekday. Everyone starts FREE in
//                 every slot (decision D4), and this takes slots away:
//                   timetable_sessions (005): for every course the
//                      Coordinator put someone on, the sessions its TYPE
//                      attends (WorkloadRules::ATTENDS): Practicals ->
//                      its lab/practical sessions, Tutorials -> its tutorial
//                      sessions. Everyone on the course is busy then, even
//                      if only one of them takes a given tutorial (decided
//                      2026-11-28: what the Coordinator assigns makes you
//                      busy). Assignment Marking and Coordination are done
//                      outside the timetable, so they make nobody busy.
//                 The same rule fills the instructor's own calendar
//                 (CourseWorkloadModel::sessionsForInstructor()). The course's
//                 type and its instructors come from
//                 CourseWorkloadModel::courses(), the rows Workload shows.
//                 Duties are shown on top of this by the page ("On duty").
// leaveBetween()  approved leave, one entry per leave DAY, read from
//                 leave_requests + leave_days (009). Kept in this Part 1 file
//                 so LeaveRequestModel is not edited while Q10 (who owns
//                 leave) is open. leave_requests has no status column, so
//                 every leave row counts as approved.
//
// Both return the shapes js/scheduler.js reads (#schedData availability and
// leave), the same ones the prototype's fixture had, so the script was
// switched to real data without changing it.
class AvailabilityModel
{
    /**
     * Free slot labels per person per weekday:
     *   ['MAB' => ['mon' => ['8-9', '9-10', '1-2', …], 'tue' => [...], …], …]
     *
     * @param array      $roster  CourseWorkloadModel::roster() (each has 'code')
     * @param array      $courses CourseWorkloadModel::courses() for $term
     *                            (each has 'code', 'type', 'instructors')
     * @param array|null $term    the term (TermModel): only its semester's
     *                            sessions count. An archived term, or none
     *                            (no published term), has no sessions, so
     *                            everyone is free in the timetable's terms.
     */
    public function grid(array $roster, array $courses, ?array $term): array
    {
        $pdo = Database::getConnection();

        // $busy[code][day][hour] = true for every busy hour.
        // (There are no personal "busy hours": decided 2026-11-28, a person's
        // week is what the Coordinator assigned, plus duties and leave.)
        $busy = [];

        // The sessions each course's type attends.
        // First: course code => its instructors and the session types they
        // attend (only courses whose type attends sessions at all).
        $attending = [];
        foreach ($courses as $c) {
            $types = WorkloadRules::ATTENDS[$c['type'] ?? ''] ?? null;
            if ($types !== null) {
                $attending[$c['code']] = ['staff' => $c['instructors'], 'types' => $types];
            }
        }

        // Then every session of the term's semester (read by semester number
        // until Part 2 gives sessions a term_id; an archived term keeps no
        // sessions). One row = one session, which can last several hours. A
        // session makes the course's instructors busy only if its session
        // type is one the course's type attends. A twin course's shared
        // classes are its own (course_sessions, migration 066).
        $sessions = [];
        if ($term !== null && $term['status'] !== 'archived') {
            $stmt = $pdo->prepare(
                "SELECT course_code, session_type, day_of_week, start_hour, duration_hours
                 FROM course_sessions
                 WHERE semester = :sem"
            );
            $stmt->execute([':sem' => $term['semester']]);
            $sessions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        foreach ($sessions as $r) {
            $course = $attending[$r['course_code']] ?? null;
            if ($course === null || !in_array($r['session_type'], $course['types'], true)) {
                continue;
            }
            $start = (int) $r['start_hour'];
            $end   = $start + (int) $r['duration_hours'];
            foreach ($course['staff'] as $code) {
                for ($hour = $start; $hour < $end; $hour++) {
                    $busy[$code][$r['day_of_week']][$hour] = true;
                }
            }
        }

        // Turn "busy hours" into "free slot labels" for everyone on the roster.
        // Looping over SLOT_HOURS means hours that are not slots (the lunch
        // hour, anything outside 8 AM–5 PM) are simply never looked at.
        $grid = [];
        foreach ($roster as $person) {
            $code = $person['code'];
            foreach (array_keys(DutyModel::WEEKDAYS) as $day) {
                $free = [];
                foreach (DutyModel::SLOT_HOURS as $label => $hour) {
                    if (empty($busy[$code][$day][$hour])) {
                        $free[] = $label;
                    }
                }
                $grid[$code][$day] = $free;
            }
        }
        return $grid;
    }

    /**
     * Leave between two dates (inclusive), one entry per leave day:
     *   ['code' => 'MKO', 'from' => '2026-11-24', 'to' => '2026-11-24',
     *    'reason' => 'Sick', 'cover' => ['2026-11-24' => 'MAT'],
     *    'time_from' => null, 'time_to' => null]     // '09:00' / '12:00' for part of a day
     *
     * Why one entry per DAY and not one per request: leave days are picked
     * dates, not a range (Monday and Wednesday off, Tuesday at work), and
     * scheduler.js tests "on leave" with from <= date <= to.
     *
     * @param string $from 'YYYY-MM-DD'
     * @param string $to   'YYYY-MM-DD'
     */
    public function leaveBetween(string $from, string $to): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT r.requester_code, r.leave_type, r.time_from, r.time_to,
                    d.leave_date, d.cover_code
             FROM leave_days d
             JOIN leave_requests r ON r.id = d.leave_id
             WHERE d.leave_date BETWEEN :from AND :to
             ORDER BY d.leave_date, r.requester_code"
        );
        $stmt->execute([':from' => $from, ':to' => $to]);

        $leave = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $date = $r['leave_date'];
            $leave[] = [
                'code'      => $r['requester_code'],
                'from'      => $date,
                'to'        => $date,
                // The page adds " leave", so this reads "Sick leave".
                'reason'    => $r['leave_type'] === 'sick' ? 'Sick' : 'Other',
                'cover'     => $r['cover_code'] === null ? [] : [$date => $r['cover_code']],
                // '09:00:00' -> '09:00'; NULL means the whole day.
                'time_from' => $r['time_from'] === null ? null : substr($r['time_from'], 0, 5),
                'time_to'   => $r['time_to'] === null ? null : substr($r['time_to'], 0, 5),
            ];
        }
        return $leave;
    }
}
