<?php

namespace app\models;

use app\core\Clock;
use DateTimeImmutable;

// CoverModel: the work that moves to a cover (Phase 9 step 3, guide
// 11-PHASE9.md §4).
//
// When an instructor is on leave, the colleague who covers them takes their
// sessions that day. Each such session is one "cover item": its hours leave
// the person on leave and go to the cover, so the totals stay the same.
//
// Reads only. The leave comes through AvailabilityModel::leaveBetween() (the
// one place Part 1 reads leave, Q10); the sessions through
// CourseWorkloadModel::sessionsForInstructor() (the same rule as their
// timetable and Who's free: WorkloadRules::ATTENDS).
//
// Used by WorkloadRules::staffLoad() (the totals), My Workload ("Covering for
// colleagues", "Covered by"), Who's free and the duty allocator (busy while
// covering) and AllocationLogModel::history() ("Covering for X").

class CoverModel
{
    /**
     * Every cover item of term $term, by date:
     *   ['date'       => '2026-11-23',
     *    'from'       => 'AMAL',        on leave
     *    'to'         => 'NML',         covering
     *    'leave_type' => 'Sick leave',  or 'Other leave'
     *    'course'     => 'CS2201',
     *    'type'       => 'practicals',  the course's type for this term
     *    'session'    => 'lab',         the session's type in the timetable
     *    'start_hour' => 8, 'end_hour' => 10,
     *    'hours'      => 2.0,           in the course's own hours: a tutorial hour counts 2
     *    'passed'     => true]          the day is before today
     *
     * A leave day takes out the sessions of that weekday, on a teaching day,
     * that overlap the leave's hours (a whole-day leave takes them all), the
     * same rule as My Workload's "missed" sessions. Days with nothing to
     * cover give no item.
     *
     * Every booked cover counts, also future ones: the semester's hours are
     * a plan, and the plan changed when the cover was agreed. 'passed' is for
     * History, which shows only what has happened.
     *
     * $courses is CourseWorkloadModel::courses($term) when the caller already
     * has it (saves the queries). An archived term gives [] (its sessions are
     * not kept; its hours are frozen).
     */
    public function forTerm(array $term, ?array $courses = null): array
    {
        if ($term['status'] === 'archived') {
            return [];
        }
        $workload = new CourseWorkloadModel();
        $courses ??= $workload->courses($term);
        $courseByCode = array_column($courses, null, 'code');
        $today = Clock::today();
        // '09:30' -> 9.5
        $hourOf = fn(string $hhmm) => (int) substr($hhmm, 0, 2) + (int) substr($hhmm, 3, 2) / 60;

        $sessionsOf = [];   // person on leave => their sessions (read once each)
        $weeklyOf = [];     // person on leave => course => their session hours a week
        $items = [];
        foreach ((new AvailabilityModel())->leaveBetween($term['start_date'], $term['term_end']) as $l) {
            $date = $l['from'];          // leaveBetween() gives one row per day
            $cover = $l['cover'][$date] ?? null;
            if ($cover === null || !AcademicCalendar::isTeachingDay($term, $date)) {
                continue;                // no sessions run on a break, exam week or holiday
            }
            $me = $l['code'];
            if (!isset($sessionsOf[$me])) {
                $sessionsOf[$me] = $workload->sessionsForInstructor($me, $term);
                $weeklyOf[$me] = [];
                foreach ($sessionsOf[$me] as $s) {
                    $weeklyOf[$me][$s['course_code']] = ($weeklyOf[$me][$s['course_code']] ?? 0) + $s['duration_hours'];
                }
            }

            $weekday = strtolower((new DateTimeImmutable($date))->format('D'));
            $leaveFrom = $l['time_from'] === null ? 0.0 : $hourOf($l['time_from']);
            $leaveTo = $l['time_to'] === null ? 24.0 : $hourOf($l['time_to']);
            foreach ($sessionsOf[$me] as $s) {
                $start = $s['start_hour'];
                $end = $start + $s['duration_hours'];
                $c = $courseByCode[$s['course_code']] ?? null;
                if ($s['day_of_week'] !== $weekday || $end <= $leaveFrom || $start >= $leaveTo || $c === null) {
                    continue;            // another day, outside a part-day leave, or no course row
                }
                // The course's hours a week for one instructor, shared out over
                // their sessions: a 2 h tutorial is 4 h (TUTORIAL_FACTOR), a 2 h lab 2 h.
                // per_week is rounded as My Workload rounds it, so both agree.
                $perWeek = round($c['hours'] / max(1, $c['weeks']), 1);
                $items[] = [
                    'date'       => $date,
                    'from'       => $me,
                    'to'         => $cover,
                    'leave_type' => $l['reason'] . ' leave',
                    'course'     => $s['course_code'],
                    'type'       => $c['type'],
                    'session'    => $s['session_type'],
                    'start_hour' => $start,
                    'end_hour'   => $end,
                    'hours'      => round($s['duration_hours'] * $perWeek / $weeklyOf[$me][$s['course_code']], 1),
                    'passed'     => $date < $today,
                ];
            }
        }
        return $items;
    }
}
