<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use PDO;

// StaffWeekModel: one person's week, by date, for the staff Timetable tab
// (Phase D). The tab is each staff member's calendar: the previous/next
// arrows and the date picker load another week (GET /timetable/week).
//
// forStaff() reads, for the Monday–Friday of one week:
//   days   whether each day teaches (AcademicCalendar): a break, a holiday,
//          study leave or the exams have no timetable sessions
//   items  everything on the person's calendar that week, by date:
//            session  their own classes (lecturer, or instructor by their
//                     course's type), on teaching days only; marked
//                     `covered_by` when a colleague covers it (their leave)
//            cover    a colleague's session they cover (Phase 9)
//            extra    an approved schedule request's session, in its room,
//                     only in the weeks it runs (Phase C)
//            duty     a duty they are on (the Coordinator's board)
//   leave  their leave days that week
// Their schedule requests themselves (pending, rejected) are not here: the
// page has them already (requestedSlotsData) and draws them on top.
//
// Reads only.
class StaffWeekModel
{
    private const KEYS = ['mon', 'tue', 'wed', 'thu', 'fri'];

    /**
     * $code's week containing $date, in the current term (none published:
     * only duties and leave):
     *   ['week'  => ['from' => Monday, 'to' => Friday, 'label' => 'Week 7' | 'Christmas & New Year Vacation' | null],
     *    'today' => Clock::today(),
     *    'days'  => ['mon' => ['date', 'teaching' => bool, 'why' => null | 'Thu 24 Dec is a holiday (…).'], …],
     *    'items' => [['kind', 'date', 'day', 'start_hour', 'end_hour', 'course', 'title', 'room', 'type', …], …],
     *    'leave' => ['2026-12-08' => ['reason' => 'Sick', 'time_from' => null, 'time_to' => null], …]]
     * A session item also has 'with': the twin course it is taught with
     * ('ENH1303', migration 066), or null.
     */
    public function forStaff(string $code, string $date, ?array $term = null): array
    {
        $term ??= TermModel::current();
        $monday = AcademicCalendar::mondayOf($date);
        $friday = (new \DateTimeImmutable($monday))->modify('+4 days')->format('Y-m-d');

        $days = [];
        foreach (self::KEYS as $i => $key) {
            $d = (new \DateTimeImmutable($monday))->modify("+$i days")->format('Y-m-d');
            $why = $term === null ? 'No semester is published.' : AcademicCalendar::whyNot($term, $d, 'teaching');
            $days[$key] = ['date' => $d, 'teaching' => $why === null, 'why' => $why];
        }

        $items = [];
        $covers = [];
        if ($term !== null) {
            $workload = new CourseWorkloadModel();
            $courses  = $workload->courses($term);
            $covers   = array_values(array_filter((new CoverModel())->forTerm($term, $courses),
                fn($c) => $c['date'] >= $monday && $c['date'] <= $friday && ($c['from'] === $code || $c['to'] === $code)));
            $items = array_merge(
                $this->sessions($code, $term, $days, $covers),
                $this->covers($code, $covers),
                $this->extras($code, $term, $monday, $friday)
            );
        }
        $items = array_merge($items, $this->duties($code, $monday, $friday));
        usort($items, fn($a, $b) => [$a['date'], $a['start_hour'], $a['course']] <=> [$b['date'], $b['start_hour'], $b['course']]);

        $leave = [];
        foreach ((new AvailabilityModel())->leaveBetween($monday, $friday) as $l) {
            if ($l['code'] === $code) {
                $leave[$l['from']] = ['reason' => $l['reason'], 'time_from' => $l['time_from'], 'time_to' => $l['time_to']];
            }
        }

        return [
            'week'  => ['from' => $monday, 'to' => $friday,
                        'label' => $term === null ? null : AcademicCalendar::label($term, $monday)],
            'today' => Clock::today(),
            'days'  => $days,
            'items' => $items,
            'leave' => $leave,
        ];
    }

    /**
     * Their classes on this week's teaching days: the courses they lecture,
     * plus the sessions their instructor courses attend (the same two lists
     * the page used before Phase D; a session in both shows once). The rooms
     * come from one more query: a practical can run in several labs at once.
     */
    private function sessions(string $code, array $term, array $days, array $covers): array
    {
        if ($term['status'] === 'archived') {
            return [];
        }
        // Keyed by the course the row is stored under: a class an IS course
        // shares with its SCS twin (migration 066) is one class, even for
        // someone on both courses. 'with' lists the other course's code.
        $weekly = [];
        $add = function (array $s, string $role) use (&$weekly): void {
            $key = $s['row_course'] . '|' . $s['day_of_week'] . '|' . $s['start_hour'];
            if (!isset($weekly[$key])) {
                $weekly[$key] = $s + ['role' => $role, 'with' => []];
            }
            foreach ([$s['course_code'], $s['row_course']] as $other) {
                if ($other !== $weekly[$key]['course_code'] && !in_array($other, $weekly[$key]['with'], true)) {
                    $weekly[$key]['with'][] = $other;
                }
            }
        };
        foreach ((new TimetableSessionModel())->forLecturer($code, (int) $term['semester']) as $s) {
            $add($s, 'lecturer');
        }
        foreach ((new CourseWorkloadModel())->sessionsForInstructor($code, $term) as $s) {
            $add($s, 'instructor');
        }
        $rooms = $this->rooms((int) $term['semester']);

        $out = [];
        foreach ($weekly as $key => $s) {
            $day = $days[$s['day_of_week']] ?? null;
            if ($day === null || !$day['teaching']) {
                continue;
            }
            $end = $s['start_hour'] + $s['duration_hours'];
            $coveredBy = null;
            foreach ($covers as $c) {
                if ($c['from'] === $code && $c['date'] === $day['date']
                    && in_array($c['course'], [$s['course_code'], ...$s['with']], true)
                    && $c['start_hour'] < $end && $s['start_hour'] < $c['end_hour']) {
                    $coveredBy = $c['to'];
                }
            }
            $out[] = [
                'kind'       => 'session',
                'date'       => $day['date'],
                'day'        => $s['day_of_week'],
                'start_hour' => $s['start_hour'],
                'end_hour'   => $end,
                'course'     => $s['course_code'],
                'with'       => $s['with'] === [] ? null : implode(', ', $s['with']),
                'title'      => $s['course_name'],
                'room'       => $rooms[$key] ?? null,
                'type'       => $s['session_type'],
                'role'       => $s['role'],
                'covered_by' => $coveredBy,
            ];
        }
        return $out;
    }

    /** 'SCS1309|wed|13' => 'LABA, LABB, LABC' for the semester's sessions. */
    private function rooms(int $semester): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT CONCAT(course_code, '|', day_of_week, '|', start_hour) AS k,
                    GROUP_CONCAT(room_code ORDER BY room_code SEPARATOR ', ') AS rooms
             FROM timetable_sessions WHERE semester = :sem
             GROUP BY course_code, day_of_week, start_hour"
        );
        $stmt->execute(['sem' => $semester]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** A colleague's sessions they cover this week (named on the colleague's leave). */
    private function covers(string $code, array $covers): array
    {
        $out = [];
        foreach ($covers as $c) {
            if ($c['to'] !== $code) {
                continue;
            }
            $out[] = [
                'kind'       => 'cover',
                'date'       => $c['date'],
                'day'        => strtolower((new \DateTimeImmutable($c['date']))->format('D')),
                'start_hour' => $c['start_hour'],
                'end_hour'   => $c['end_hour'],
                'course'     => $c['course'],
                'title'      => 'Covering ' . $c['from'] . ' (' . $c['leave_type'] . ')',
                'room'       => null,
                'type'       => $c['session'],
                'for'        => $c['from'],
            ];
        }
        return $out;
    }

    /** Their approved extra sessions (schedule requests) that fall in this week. */
    private function extras(string $code, array $term, string $monday, string $friday): array
    {
        $out = [];
        foreach ((new ScheduleRequestModel())->approvedBetween($monday, $friday, $term) as $x) {
            if ($x['code'] !== $code) {
                continue;
            }
            $out[] = [
                'kind'       => 'extra',
                'date'       => $x['date'],
                'day'        => strtolower((new \DateTimeImmutable($x['date']))->format('D')),
                'start_hour' => $x['start_hour'],
                'end_hour'   => $x['end_hour'],
                'course'     => $x['course'],
                'title'      => 'Extra ' . $x['type'],
                'room'       => $x['room'],
                'type'       => $x['type'],
                'request_id' => $x['request_id'],
            ];
        }
        return $out;
    }

    /** The duties they are on this week (any working day: also exam invigilation). */
    private function duties(string $code, string $monday, string $friday): array
    {
        $out = [];
        foreach ((new DutyModel())->forStaff($code, $monday, $friday) as $d) {
            $out[] = [
                'kind'       => 'duty',
                'date'       => $d['date'],
                'day'        => strtolower((new \DateTimeImmutable($d['date']))->format('D')),
                'start_hour' => (int) $d['start_hour'],
                'end_hour'   => (int) $d['start_hour'] + (int) $d['duration_hours'],
                'course'     => $d['course'],
                'title'      => $d['duty'],
                'room'       => $d['room'] ?: null,
                'type'       => 'duty',
            ];
        }
        return $out;
    }
}
