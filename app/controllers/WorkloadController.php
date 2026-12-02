<?php

namespace app\controllers;

use app\core\Clock;
use app\core\Controller;
use app\core\Request;
use app\core\WorkloadPrototypeData;
use app\models\AcademicCalendar;
use app\models\AllocationLogModel;
use app\models\AvailabilityModel;
use app\models\CourseWorkloadModel;
use app\models\CoverModel;
use app\models\WorkloadRules;
use app\models\DutyModel;
use app\models\DutyRequestModel;
use app\models\RoomModel;
use app\models\ScheduleRequestModel;
use app\models\TermModel;
use app\services\DutyBoardState;

// WorkloadController: the department-wide workload screens.
//
// Replaces coordinator/WorkloadController and in_charge/WorkloadController,
// which differed only in the position they guarded, four strings of page copy,
// and which 20-line view they rendered — and both of those views set the same
// two flags and required the same components/workload_matrix.php.
//
// distribution() — GET /workload/distribution[?tab=…]. One page, two jobs:
//   allocations             the semester allocation matrix (By course / By
//                           staff). Coordinator and In-Charge; the wording
//                           differs on purpose (the Coordinator allocates, the
//                           In-Charge oversees) and lives in self::COPY below.
//   hours                   Course hours: weekly hours, students, TAL per
//                           course. Set up once a semester, so the last tab.
//                           (The old ?tab=courses opens "allocations".)
//   duties / free           the Duty Scheduler, Coordinator only:
//                           duties = the lecturers' pending requests on top,
//                           the board of UPCOMING duties below (a week picker,
//                           today onward); free = Who's free. (The old
//                           ?tab=week and ?tab=requests open "duties".)
//   history                 every allocation over time — duties (auto,
//                           manual, cover, replacement) and course changes.
//                           Both positions; read-only.
//
// Data: the Courses matrix reads the database through CourseWorkloadModel
// (Part 1, Phase 1; since Phase 1R it follows the department's workload
// spreadsheet: a type per course and semester hours per person). The scheduler's people, free slots and leave come from
// the database too (Phase 2: CourseWorkloadModel::roster(), AvailabilityModel,
// DutyModel's time rules), and so do the duties (Phase 3: DutyModel::
// between()) and the lecturers' requests (Phase 4: DutyRequestModel::
// pending()), and History reads allocation_log (Phase 5:
// AllocationLogModel::history()). The week helpers (week(), weekInfo()) are
// still the fixture calendar's (Part 3's).
//
// SEMESTER TERMS (Phase 8, 2026-11-28; guide 09). ?term=<id> picks which
// semester the page shows (TermModel::pick(): an unknown id, or a draft for
// someone who may not see drafts, shows the current term). Only the CURRENT
// term can be changed: any other term renders read-only for both positions,
// like the In-Charge's page (no edit controls, no Duties / Who's free tabs;
// its duties show in History), with History limited to that term's weeks.
// With no published term the page opens empty and read-only.
//
// Note this is NOT instructor/WorkloadController, which is the personal
// "My Workload" page at /workload — a different screen for a different reader.
class WorkloadController extends Controller
{
    // Page copy for the distribution matrix, keyed by $_SESSION['position'].
    // Kept verbatim from the two controllers and two views this replaces,
    // including the wrapper CSS class: workload_matrix.css styles
    // .coordinator-workload-view and .in-charge-workload-view separately.
    private const COPY = [
        'coordinator' => [
            'title'        => 'Workload — StaffSync',
            'pageTitle'    => 'Workload',
            'viewClass'    => 'coordinator-workload-view',
        ],
        'in_charge' => [
            'title'        => 'Department Workload Distribution — StaffSync',
            'pageTitle'    => 'Workload',
            'viewClass'    => 'in-charge-workload-view',
        ],
    ];

    public function __construct()
    {
        $this->setLayout('dashboard');
    }

    public function distribution(Request $request)
    {
        $denied = $this->requirePosition('coordinator', 'in_charge');
        if ($denied !== null) {
            return $denied;
        }

        // The guard above already limited this to the two keys in self::COPY,
        // so the lookup cannot miss.
        $position = $_SESSION['position'];
        $copy = self::COPY[$position];

        $isCoordinator = $position === 'coordinator';

        // Which semester: ?term=<id>, else the current one. Both positions may
        // look at drafts (to plan staffing early). Only the current term is
        // ever editable.
        $term      = TermModel::pick($request->getQueryParams()['term'] ?? null, true);
        $isCurrent = $term !== null && $term['status'] === 'published';
        $canEdit   = $isCoordinator && $isCurrent;

        // Only the Coordinator runs duties, so only they get the duty tabs,
        // and only in the current term (a past term's duties are in History).
        // History is read-only oversight, so the In-Charge sees it too.
        // An unknown or forbidden ?tab= falls back to the matrix.
        // The order is the tab bar's: Course hours sits before History.
        $tabs = $canEdit
            ? ['allocations', 'duties', 'free', 'hours', 'history']
            : ['allocations', 'hours', 'history'];
        $tab = $request->getQueryParams()['tab'] ?? 'allocations';
        // Renamed or merged tabs: old links still open the right one.
        $renamed = ['courses' => 'allocations', 'week' => 'duties', 'requests' => 'duties'];
        $tab = $renamed[$tab] ?? $tab;
        if (!in_array($tab, $tabs, true)) {
            $tab = 'allocations';
        }

        // The matrix, from the database: every course of the term with its
        // settings and hours (CourseWorkloadModel::courses()).
        $model   = new CourseWorkloadModel();
        $roster  = $model->roster();
        $courses = $term === null ? [] : $model->courses($term);
        // Covers move hours from the person on leave to their cover (Phase 9):
        // every total on the page counts them (CoverModel::forTerm()).
        $covers  = $term === null ? [] : (new CoverModel())->forTerm($term, $courses);

        // This week (Mon-Fri), for the History tab's live changes.
        $week = WorkloadPrototypeData::week();

        return $this->render('workload_distribution', [
            'title' => $copy['title'],
            'css_file' => ['/css/directory.css', '/css/workload_matrix.css', '/css/scheduler.css', '/css/workload_history.css', '/css/term_picker.css'],
            'active' => 'workload-dist',
            'pageTitle' => $copy['pageTitle'],
            'viewClass' => $copy['viewClass'],
            'tabs' => $tabs,
            'tab' => $tab,
            // The term picker and the banner (views/components/term_picker.php):
            // the term shown, whether it is the current one, and every term
            // these two positions may pick, drafts included.
            'term'          => $term,
            'isCurrentTerm' => $isCurrent,
            'terms'         => TermModel::all(true),
            // The Coordinator allocates; the In-Charge oversees. Same matrix,
            // but only one of them gets the assign/unassign controls, and only
            // in the current term.
            'canEdit' => $canEdit,
            // One payload per half, rendered client-side by
            // js/workload_matrix.js and js/scheduler.js. The views carry no
            // data of their own: everything they show comes from these
            // payloads, which are built from the models.
            'matrixData' => [
                'courses'     => $courses,
                'staff'       => $roster,
                // What the page draws from the load rules (each person's load
                // and band, the median, who may not join which course):
                // WorkloadRules::matrixState(). Every matrix write's answer
                // carries it again, with the rows.
                'state'       => WorkloadRules::matrixState($roster, $courses, $covers),
                // Labels: the type dropdown (P/T/AM), the By staff view's
                // columns, and what a course with no type shows.
                'supportTypes' => WorkloadRules::SUPPORT_TYPES,
                'loadColumns'  => WorkloadRules::LOAD_COLUMNS,
                'notSet'       => WorkloadRules::NOT_SET,
                // The numbers inside the hour formulas. Only the Course hours
                // drawer uses them, to preview the figures while typing; the
                // saved figures always come back from the server.
                'formula' => [
                    'weeks'            => $term['weeks'] ?? WorkloadRules::SEMESTER_WEEKS,   // the term's
                    'tutorialFactor'   => WorkloadRules::TUTORIAL_FACTOR,
                    'lectureFactor'    => WorkloadRules::LECTURE_FACTOR,
                    'studentsPerBatch' => WorkloadRules::STUDENTS_PER_BATCH,
                    'hoursPerBatch'    => WorkloadRules::HOURS_PER_BATCH,
                ],
                // So the page can say "Reset to default (4)".
                'defaultTarget' => WorkloadRules::DEFAULT_TARGET,
                'canEdit'     => $canEdit,
                // Dates course changes made on this page in the History tab
                // (the day, and the Monday of its week).
                'today'       => Clock::today(),
                'week'        => $week['from'],
            ],
            'schedulerData' => $canEdit ? $this->schedulerData($term, $roster, $courses, $covers) : null,
            // Everything before this week, plus this week's duties as they
            // ship. On the Coordinator's page js/scheduler.js then replaces
            // the latter live, and js/workload_matrix.js adds course edits.
            'historyData' => [
                // Every event of this semester from the log (Phase 5). Who
                // was on a duty shows once its day has passed; removals,
                // cancellations and course changes show at once.
                // Only the shown term's rows (by its id).
                'records'  => $term === null ? [] : (new AllocationLogModel())->history($term, Clock::today(), $courses),
                // The weeks the period picker steps through. The current
                // term keeps the whole calendar (as before Phase 8); any
                // other term gets only its own weeks, so History opens on
                // that term's last week and cannot wander into another one.
                'calendar' => $isCurrent || $term === null ? WorkloadPrototypeData::calendar() : self::termCalendar($term),
                'today'    => Clock::today(),
                // Only used to show names; roster() keeps inactive members,
                // so a deactivated person's old rows still show their name.
                'staff'    => $roster,
            ],
        ]);
    }

    // The Duties tab's payload. The allocation rules run only on the server
    // (DutyAllocator, ported from the department's Apps Script); the page
    // draws their answers (`state`, from DutyBoardState).
    //
    // $term (always the current one: only the Coordinator's current term has
    // a scheduler), $roster and $courses are the ones distribution() already
    // loaded, passed in so each is queried once per page.
    private function schedulerData(array $term, array $roster, array $courses, array $covers): array
    {
        $week     = WorkloadPrototypeData::week();
        $requests = (new DutyRequestModel())->pending();
        $duties   = new DutyModel();

        // How far ahead the board and its checks look: to the term's last
        // working day (term_end: after the exams and project evaluation,
        // when invigilation and evaluation duties happen), or further if a
        // duty or a pending request runs later than that
        // (DutyBoardState::range(), the same range every answer uses).
        $until = DutyBoardState::range($term['term_end'], $requests)['to'];

        return [
            'week'         => $week,
            // The weeks the board's picker steps through: this one, then each
            // later week up to $until (a break or exam week by its name).
            'weeks'        => $this->weeksFrom($term, $week['from'], $until),
            // The weekdays of that range that don't teach, by date: Who's
            // free shows a break or a holiday as closed, and an exam or
            // evaluation day without the timetable's sessions.
            'calendarDays' => self::calendarDays($term, $week['from'], $until),
            // Add duty: the last date it may take (the term's last working day).
            'termEnd'      => $term['term_end'],
            'requests'     => $requests,
            // Schedule requests (extra weekly sessions from the staff
            // Timetable tab) waiting for a decision: the "Session requests"
            // list (js/session_requests.js, Phase C).
            'sessionRequests' => (new ScheduleRequestModel())->pending($term),
            // What the board draws from the allocation rules: each duty's
            // problems and usable covers, each request's "Can we fill it?"
            // (DutyBoardState, worked out with DutyAllocator). Every action's
            // answer carries it again.
            'state'        => DutyBoardState::forBoard($term['term_end']),
            // From this Monday on: the board shows today onward, but the
            // earlier days of this week still count for "fewest duties this
            // week", and later duties block those dates in the request checks.
            'duties'       => $duties->between($week['from'], $until),
            'staff'        => $roster,
            'availability' => (new AvailabilityModel())->grid($roster, $courses, $term),
            'leave'        => (new AvailabilityModel())->leaveBetween($week['from'], $until),
            // Sessions someone covers for a colleague on leave, from this Monday
            // on: Who's free shows the cover busy then (CoverModel::forTerm()).
            'covers'       => array_values(array_map(
                fn($c) => ['date' => $c['date'], 'from' => $c['from'], 'to' => $c['to'],
                            'start_hour' => $c['start_hour'], 'end_hour' => $c['end_hour']],
                array_filter($covers, fn($c) => $c['date'] >= $week['from'] && $c['date'] <= $until)
            )),
            // Approved extra sessions from this Monday on: Who's free shows the
            // requester busy then (ScheduleRequestModel::approvedBetween()).
            'extraSessions' => (new ScheduleRequestModel())->approvedBetween($week['from'], $until, $term),
            'slots'        => DutyModel::SLOTS,
            'slotHours'    => DutyModel::SLOT_HOURS,
            'weekdays'     => DutyModel::WEEKDAYS,
            // Request categories ('practical' => 'Practical support', …).
            'categories'   => DutyRequestModel::CATEGORIES,
            // For "+ Add duty": the courses (with the lecturer the duty is
            // for) and the rooms.
            'courses'      => array_map(fn($c) => [
                'code'          => $c['code'],
                'name'          => $c['name'],
                'lecturer'      => $c['lecturer'],
                'lecturer_name' => $c['lecturer_name'],
            ], $courses),
            'rooms'        => array_map(fn($r) => ['code' => $r['code'], 'type' => $r['type'], 'capacity' => (int) $r['capacity']],
                                        (new RoomModel())->all()),
            // Duties dated before this are past: not on the board any more.
            'today'        => Clock::today(),
        ];
    }

    /**
     * A calendar with only $term in it, in WorkloadPrototypeData::calendar()'s
     * shape, for History on a past (or draft) term: PeriodNav lists every
     * teaching week up to `current`, and `current` is the Monday of the
     * term's last week, so the picker holds exactly that term's weeks and
     * opens on the last one.
     */
    private static function termCalendar(array $term): array
    {
        $semester = WorkloadPrototypeData::semesterOf($term);   // with its teaching Mondays
        return [
            'current'   => end($semester['teaching']) ?: $term['start_date'],   // its last teaching week
            'semesters' => [$semester],
        ];
    }

    /**
     * The weekdays from $from to $until that are not teaching days, by date:
     *   ['2026-07-29' => ['working' => false, 'why' => 'Wed 29 Jul is a holiday (Esala Full Moon Poya).'],
     *    '2026-08-24' => ['working' => true,  'why' => 'Mon 24 Aug is in the First Semester Examination, not a teaching week.']]
     */
    private static function calendarDays(array $term, string $from, string $until): array
    {
        $out = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $until; $d = $d->modify('+1 day')) {
            $iso = $d->format('Y-m-d');
            if ((int) $d->format('N') >= 6 || AcademicCalendar::isTeachingDay($term, $iso)) {
                continue;
            }
            $working = AcademicCalendar::isWorkingDay($term, $iso);
            $out[$iso] = [
                'working' => $working,
                'why'     => AcademicCalendar::whyNot($term, $iso, $working ? 'teaching' : 'working'),
            ];
        }
        return $out;
    }

    /**
     * The Monday-to-Friday weeks from $monday to the week $until falls in:
     *   [['from' => '2026-07-06', 'to' => '2026-07-10', 'number' => 10, 'period' => null, 'label' => '6 Jul – 10 Jul 2026'],
     *    ['from' => '2026-08-24', …, 'number' => null, 'period' => 'First Semester Examination', …], …]
     * number is the teaching week; period names any other week of the term
     * (null for a teaching week, or outside the term).
     */
    private function weeksFrom(array $term, string $monday, string $until): array
    {
        $weeks = [];
        $day = new \DateTimeImmutable($monday);
        while ($day->format('Y-m-d') <= $until) {
            $friday  = $day->modify('+4 days');
            $week    = AcademicCalendar::week($term, $day->format('Y-m-d'));
            $weeks[] = [
                'from'   => $day->format('Y-m-d'),
                'to'     => $friday->format('Y-m-d'),
                'number' => $week['number'] ?? null,
                'period' => $week !== null && $week['number'] === null
                    ? ($week['name'] ?? AcademicCalendar::LABELS[$week['kind']]) : null,
                'label'  => $day->format('j M') . ' – ' . $friday->format('j M Y'),
            ];
            $day = $day->modify('+7 days');
        }
        return $weeks;
    }
}
