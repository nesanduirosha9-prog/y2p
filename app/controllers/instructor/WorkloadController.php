<?php

namespace app\controllers\instructor;

use app\core\Clock;
use app\core\Controller;
use app\core\Request;
use app\core\WorkloadPrototypeData;
use app\models\AcademicCalendar;
use app\models\CourseWorkloadModel;
use app\models\CoverModel;
use app\models\WorkloadRules;
use app\models\DutyModel;
use app\models\LeaveRequestModel;
use app\models\NotificationModel;
use app\models\TermModel;
use app\models\WorkReportModel;

// WorkloadController (instructor): the "My Workload" page (GET /workload),
// a junior's own workload statement for the current semester. Phase 6.
//
// Overview tab
//   - this semester: their row of the Coordinator's "Workload Allocation"
//     (WorkloadRules::staffLoad(): hours and count per type, total
//     hours, tasks): the same numbers the Coordinator sees;
//   - per course: role, the sessions they attend, hours per week, so far
//     and for the semester (forStaff());
//   - their duties this semester (counted separately: the spreadsheet's
//     total does not include duties);
//   - their own leave, and the days they cover for colleagues: leave days
//     that name them as cover, plus duties they were swapped onto as cover.
// Assigned Work tab
//   - My duties (upcoming first, then past) and My assigned courses.
//     (No personal "busy hours": decided 2026-11-28. Everything a person has
//     belongs on their calendar, and Who's free uses only what the
//     Coordinator assigned, duties and leave.)
// Monthly reports tab (Phase 9): per course, per month, the work they did;
// saved and submitted through WorkReportsController (WorkReportModel).
//
// SEMESTER TERMS (Phase 8, 2026-11-28). ?term=<id> shows a past semester,
// read only (TermModel::pick(); drafts are not offered here, only on the
// Coordinator's Workload page, so a draft id shows the current term). Every
// figure then comes from that term: its courses and hours (frozen when it
// was archived), its duties, and the leave and covering inside its dates.
// The page has no writes, so nothing else changes. With no published term it
// opens with an empty statement.
//
// "So far" for a course is its hours per week x finished teaching weeks,
// less the hours of its sessions that fell on the member's own leave. Only
// work done every week (Practicals, Tutorials, TAL lectures) has a "so far";
// Assignment Marking and Coordination show their semester hours only.
class WorkloadController extends Controller
{
    public function __construct()
    {
        $this->setLayout('dashboard');
    }

    public function index(Request $request)
    {
        // Guard lives on Controller now — see app/core/Controller.php.
        $denied = $this->requireRole('academic_staff');
        if ($denied !== null) {
            return $denied;
        }

        $academicRank = $_SESSION['academic_rank'] ?? 'junior';
        $position = $_SESSION['position'] ?? null;

        // Senior lecturers without administrative roles do not use My Workload
        if ($academicRank === 'senior' && $position !== 'coordinator' && $position !== 'in_charge') {
            $this->redirect('/courses');
            return '';
        }

        $me   = $_SESSION['staff_code'];
        $term = TermModel::pick($request->getQueryParams()['term'] ?? null, false);

        // That term's courses, and its duties: dated from its start to its end
        // (or the latest duty, for one that runs past the end), and filed
        // under it.
        $courses = [];
        $duties  = [];
        if ($term !== null) {
            $courses = (new CourseWorkloadModel())->forStaff($me, $term);
            $dutyModel = new DutyModel();
            $until  = max($term['term_end'], $dutyModel->lastDate() ?? '');
            $duties = array_values(array_filter($dutyModel->forStaff($me, $term['start_date'], $until),
                                                fn($d) => $d['term_id'] === $term['id']));
        }

        // Monthly reports (Phase 9, WorkReportModel): an instructor's tab.
        // A senior opening this page (the In-Charge) has none. Only the
        // current term can be written to; a past term's reports are read only.
        $reports = $term !== null && $academicRank === 'junior'
            ? (new WorkReportModel())->forInstructor($me, $term) : [];

        return $this->render('instructor/workload', [
            'title' => 'My Workload',
            'css_file' => ['/css/directory.css', '/css/instructor/workload.css', '/css/term_picker.css', '/css/work_reports.css'],
            'active' => 'workload',
            'pageTitle' => 'My Workload',
            'assignedCourses' => $courses,
            'duties' => $duties,
            // The Monthly reports tab (js/instructor/work_reports.js).
            'reportData' => [
                'reports'   => $reports,
                'canEdit'   => $academicRank === 'junior' && $term !== null && $term['status'] === 'published',
                'maxItems'  => WorkReportModel::MAX_ITEMS,
                'maxLength' => WorkReportModel::MAX_LENGTH,
            ],
            // Leave is for instructors only: the In-Charge (a senior) may open
            // this page, but gets no "Manage leave" link.
            'canTakeLeave' => $academicRank === 'junior',
            'overview' => $this->overview($me, $term, $courses, $duties, $reports),
            // The term picker and banner (views/components/term_picker.php):
            // published and archived terms only.
            'term'          => $term,
            'isCurrentTerm' => $term !== null && $term['status'] === 'published',
            'terms'         => TermModel::all(false),
            'notificationCount' => (new NotificationModel())->unreadCount($me),
        ]);
    }

    /**
     * The Overview tab: the workload statement for $term (null = no term is
     * published: an empty statement).
     *   semester  name, week number, weeks done / total, dates
     *   load      their staffLoad() row: hours and count per type, total, tasks
     *   courses   per course: role, sessions, per week, so far, semester, latest report
     *   soFar     work done every week, so far / for the semester
     *   duties    how many this semester, how many still to come, their hours
     *   leave     own leave this semester (live)
     *   covering  days covering for colleagues: leave days naming them as
     *             cover, and duties they were swapped onto as cover (live)
     */
    private function overview(string $me, ?array $term, array $courses, array $duties, array $reports): array
    {
        // No published term: a term of 0 weeks that ended yesterday, so every
        // date check below is simply false.
        $term ??= ['id' => null, 'status' => 'none', 'label' => 'No semester is published',
                   'start_date' => Clock::today(), 'weeks' => 0,
                   'end' => Clock::daysFromToday(-1), 'term_end' => Clock::daysFromToday(-1)];
        $start = new \DateTimeImmutable($term['start_date']);
        $end   = new \DateTimeImmutable($term['term_end']);   // its last working day (exams, evaluation included)
        $today = new \DateTimeImmutable(Clock::today());
        $todayIso = $today->format('Y-m-d');

        // Finished teaching weeks: a week counts once its Friday has passed
        // (every week, for a past term). Breaks don't count (AcademicCalendar).
        $weeksDone = AcademicCalendar::weeksDone($term, $todayIso);
        // "Week 7", or "Mid Semester Break" / "Exams": only the current term
        // has a this-week.
        $info = $term['status'] === 'published' ? WorkloadPrototypeData::weekInfo($todayIso) : null;
        $period = $term['status'] === 'published' && $info === null ? AcademicCalendar::label($term, $todayIso) : null;
        // Leave and covers count up to the term's last working day.
        $inSemester = fn(string $iso) => $iso >= $term['start_date'] && $iso <= $term['term_end'];
        // '09:30' -> 9.5
        $hourOf = fn(string $hhmm) => (int) substr($hhmm, 0, 2) + (int) substr($hhmm, 3, 2) / 60;

        // The term's covers (CoverModel): the sessions that move from someone
        // on leave to their cover. Counted in the load below, and listed
        // under their leave ("−4 h") and under Covering for colleagues.
        $termCourses = $term['id'] === null ? [] : (new CourseWorkloadModel())->courses($term);
        $covers = $term['id'] === null ? [] : (new CoverModel())->forTerm($term, $termCourses);
        $h12 = fn($h) => $h > 12 ? $h - 12 : $h;   // 13 -> 1, as the timetable shows it
        $coverText = fn(array $c) => $c['course'] . ' ' . $c['session'] . ' ' . $h12($c['start_hour']) . '–' . $h12($c['end_hour']) . ' (' . $c['hours'] . ' h)';

        // Own leave this semester (live), and the session hours it took out,
        // per course row: a session on a past leave day (overlapping a part-
        // day leave's hours) was missed.
        $leaveModel = new LeaveRequestModel();
        $leave = [];
        $missedSession = [];   // row index => session hours missed
        foreach ($leaveModel->forRequester($me) as $l) {
            $days = array_values(array_filter($l['days'], fn($d) => $inSemester($d['date'])));
            if (!$days) {
                continue;
            }
            foreach ($days as $d) {
                if ($d['date'] >= $todayIso || !AcademicCalendar::isTeachingDay($term, $d['date'])) {
                    continue;               // not missed yet, or no session ran that day
                }
                $weekday = strtolower((new \DateTimeImmutable($d['date']))->format('D'));
                foreach ($courses as $i => $c) {
                    foreach ($c['sessions'] as $s) {
                        if ($s['day'] !== $weekday) {
                            continue;
                        }
                        $from = $s['start_hour'];
                        $to   = $s['start_hour'] + $s['duration_hours'];
                        if ($l['time_from'] && ($to <= $hourOf($l['time_from']) || $from >= $hourOf($l['time_to']))) {
                            continue;       // a part-day leave that misses this session
                        }
                        $missedSession[$i] = ($missedSession[$i] ?? 0) + $s['duration_hours'];
                    }
                }
            }
            $leave[] = [
                'type'     => $l['leave_type'] === 'sick' ? 'Sick leave' : 'Other',
                'from'     => $days[0]['date'],
                'to'       => end($days)['date'],
                'days'     => count($days),
                'hours'    => $l['time_from'] ? substr($l['time_from'], 0, 5) . ' – ' . substr($l['time_to'], 0, 5) : 'Full day',
                'covers'   => array_values(array_filter(array_unique(array_column($days, 'cover_code')))),
                // The course hours that moved to the covers on these days.
                'moved'    => round(array_sum(array_column(array_filter($covers,
                    fn($c) => $c['from'] === $me && in_array($c['date'], array_column($days, 'date'), true)), 'hours')), 1),
                'upcoming' => end($days)['date'] >= $todayIso,
            ];
        }
        usort($leave, fn($a, $b) => strcmp($a['from'], $b['from']));

        // Covering for colleagues: leave days that name them as cover …
        $covering = [];
        foreach ($leaveModel->coveredBy($me) as $l) {
            foreach ($l['days'] as $d) {
                if ($d['cover_code'] !== $me || !$inSemester($d['date'])) {
                    continue;
                }
                // The sessions of theirs that day that are now mine.
                $mine = array_filter($covers, fn($c) => $c['to'] === $me && $c['from'] === $l['requester_code'] && $c['date'] === $d['date']);
                $covering[] = [
                    'date'     => $d['date'],
                    'for_code' => $l['requester_code'],
                    'for_name' => $l['requester_name'],
                    'what'     => $mine ? implode(', ', array_map($coverText, $mine)) : 'Named as cover (no sessions that day)',
                    'hours'    => $l['time_from'] ? substr($l['time_from'], 0, 5) . ' – ' . substr($l['time_to'], 0, 5) : 'Full day',
                    'upcoming' => $d['date'] >= $todayIso,
                ];
            }
        }
        // … and duties they were swapped onto as cover ("covering MKO (Sick leave)").
        foreach ($duties as $d) {
            if ($d['my_how'] !== 'cover') {
                continue;
            }
            preg_match('/covering (\w+)/', $d['my_note'], $m);
            $covering[] = [
                'date'     => $d['date'],
                'for_code' => $m[1] ?? '',
                'for_name' => $m[1] ?? '',
                'what'     => $d['duty'] . ' · ' . $d['course'],
                'hours'    => sprintf('%02d:00 – %02d:00', $d['start_hour'], $d['start_hour'] + $d['duration_hours']),
                'upcoming' => $d['date'] >= $todayIso,
            ];
        }
        usort($covering, fn($a, $b) => strcmp($a['date'], $b['date']));

        // Per course row.
        $rows = [];
        foreach ($courses as $i => $c) {
            // The newest month with a report written for this course.
            $latest = null;
            foreach ($reports as $r) {               // newest month first
                if ($r['course'] === $c['code'] && $r['status'] !== 'none') {
                    $latest = ['status' => $r['status'], 'month' => $r['month_label']];
                    break;
                }
            }
            // Missed session hours, in this course's own hours: a tutorial hour
            // counts double (preparation), so missing it takes off 2.
            $missed = 0.0;
            if ($c['per_week'] !== null && $c['session_hours'] > 0) {
                $missed = round(($missedSession[$i] ?? 0) * $c['per_week'] / $c['session_hours'], 1);
            }
            $rows[] = [
                'code'     => $c['code'],
                'name'     => $c['name'],
                'role'     => $c['role'],
                'type'     => $c['type_label'],
                'schedule' => self::schedule($c['sessions']),
                'weekly'   => $c['per_week'],
                'done'     => $c['per_week'] === null ? null : max(0, round($c['per_week'] * $weeksDone - $missed, 1)),
                'missed'   => $missed,
                'planned'  => $c['hours'],
                'latest'   => $latest,
            ];
        }

        $weekly = array_filter($rows, fn($r) => $r['weekly'] !== null);
        $load = null;
        foreach (WorkloadRules::staffLoad((new CourseWorkloadModel())->roster(), $termCourses, [], $covers) as $l) {
            if ($l['code'] === $me) {
                $load = $l;
            }
        }

        return [
            'semester'     => $term['label'],
            'week'         => $info['number'] ?? null,
            'period'       => $period,
            'weeks'        => $term['weeks'],
            'weeksDone'    => $weeksDone,
            'dates'        => $start->format('j M') . ' – ' . $end->format('j M Y'),
            // Their "Workload Allocation" row (null for someone not on the roster, e.g. a senior).
            'load'         => $load,
            'loadColumns'  => WorkloadRules::LOAD_COLUMNS,
            'courses'      => $rows,
            'total'        => $load['hours'] ?? array_sum(array_column($rows, 'planned')),
            'tasks'        => $load['courses'] ?? count($rows),
            'soFar'        => array_sum(array_column($weekly, 'done')),
            'soFarOf'      => array_sum(array_column($weekly, 'planned')),
            'missed'       => array_sum(array_column($rows, 'missed')),
            'duties'       => count($duties),
            'dutiesNext'   => count(array_filter($duties, fn($d) => $d['date'] >= $todayIso)),
            'dutyHours'    => array_sum(array_column($duties, 'duration_hours')),
            'leave'        => $leave,
            'leaveDays'    => array_sum(array_column($leave, 'days')),
            'covering'     => $covering,
        ];
    }

    /** "Mon 8:00–9:00 · Thu 9:00–11:00" for a course's sessions, or "" for none. */
    private static function schedule(array $sessions): string
    {
        return implode(' · ', array_map(fn($s) => ucfirst($s['day']) . ' ' . $s['start_hour'] . ':00–' . ($s['start_hour'] + $s['duration_hours']) . ':00', $sessions));
    }
}
