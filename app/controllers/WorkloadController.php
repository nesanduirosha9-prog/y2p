<?php

namespace app\controllers;

use app\core\Controller;
use app\core\Request;
use app\core\WorkloadPrototypeData;
use app\models\AllocationLogModel;
use app\models\AvailabilityModel;
use app\models\CourseWorkloadModel;
use app\models\DutyModel;
use app\models\DutyRequestModel;
use app\models\RoomModel;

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
// AllocationLogModel::history()). Still fixture: the academic calendar
// (Part 3's).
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

        // Only the Coordinator runs duties, so only they get the duty tabs.
        // History is read-only oversight, so the In-Charge sees it too.
        // An unknown or forbidden ?tab= falls back to the matrix.
        $tabs = $isCoordinator
            ? ['allocations', 'duties', 'free', 'history', 'hours']
            : ['allocations', 'history', 'hours'];
        $tab = $request->getQueryParams()['tab'] ?? 'allocations';
        // Renamed or merged tabs: old links still open the right one.
        $renamed = ['courses' => 'allocations', 'week' => 'duties', 'requests' => 'duties'];
        $tab = $renamed[$tab] ?? $tab;
        if (!in_array($tab, $tabs, true)) {
            $tab = 'allocations';
        }

        // The matrix, from the database: every course of the semester with its
        // settings and hours (CourseWorkloadModel::courses()).
        $model   = new CourseWorkloadModel();
        $roster  = $model->roster();
        $courses = $model->courses(CourseWorkloadModel::semesterNumber());

        // This week's duties, from the database. Loaded once: they count
        // towards everyone's load (and the scheduler's).
        $week       = WorkloadPrototypeData::week();
        $weekDuties = (new DutyModel())->between($week['from'], $week['to']);

        return $this->render('workload_distribution', [
            'title' => $copy['title'],
            'css_file' => ['/css/directory.css', '/css/workload_matrix.css', '/css/scheduler.css', '/css/workload_history.css'],
            'active' => 'workload-dist',
            'pageTitle' => $copy['pageTitle'],
            'viewClass' => $copy['viewClass'],
            'tabs' => $tabs,
            'tab' => $tab,
            // The Coordinator allocates; the In-Charge oversees. Same matrix,
            // but only one of them gets the assign/unassign controls.
            'canEdit' => $isCoordinator,
            // One payload per half, rendered client-side by
            // js/workload_matrix.js and js/scheduler.js. The views carry no
            // data of their own: everything they show comes from these
            // payloads, which are built from the models.
            'matrixData' => [
                'courses'     => $courses,
                'staff'       => $roster,
                // Semester hours (also per type) plus this week's duty count,
                // per person: the "Workload Allocation" sheet's rows.
                'load'        => CourseWorkloadModel::staffLoad($roster, $courses, $weekDuties),
                // Labels: the type dropdown (P/T/AM), the By staff view's
                // columns, and what a course with no type shows.
                'supportTypes' => CourseWorkloadModel::SUPPORT_TYPES,
                'loadColumns'  => CourseWorkloadModel::LOAD_COLUMNS,
                'notSet'       => CourseWorkloadModel::NOT_SET,
                // The numbers inside the hour formulas. Only the Course hours
                // drawer uses them, to preview the figures while typing; the
                // saved figures always come back from the server.
                'formula' => [
                    'weeks'            => CourseWorkloadModel::SEMESTER_WEEKS,
                    'tutorialFactor'   => CourseWorkloadModel::TUTORIAL_FACTOR,
                    'lectureFactor'    => CourseWorkloadModel::LECTURE_FACTOR,
                    'studentsPerBatch' => CourseWorkloadModel::STUDENTS_PER_BATCH,
                    'hoursPerBatch'    => CourseWorkloadModel::HOURS_PER_BATCH,
                ],
                // So the page can say "Reset to default (4)".
                'defaultTarget' => CourseWorkloadModel::DEFAULT_TARGET,
                'canEdit'     => $isCoordinator,
                // Dates course changes made on this page in the History tab
                // (the day, and the Monday of its week).
                'today'       => date('Y-m-d'),
                'week'        => $week['from'],
            ],
            'schedulerData' => $isCoordinator ? $this->schedulerData($roster, $courses, $weekDuties) : null,
            // Everything before this week, plus this week's duties as they
            // ship. On the Coordinator's page js/scheduler.js then replaces
            // the latter live, and js/workload_matrix.js adds course edits.
            'historyData' => [
                // Every event of this semester from the log (Phase 5). Who
                // was on a duty shows once its day has passed; removals,
                // cancellations and course changes show at once.
                'records'  => (new AllocationLogModel())->history(CourseWorkloadModel::semesterStart(), date('Y-m-d')),
                'calendar' => WorkloadPrototypeData::calendar(),
                'today'    => date('Y-m-d'),
                // Only used to show names; roster() keeps inactive members,
                // so a deactivated person's old rows still show their name.
                'staff'    => $roster,
            ],
        ]);
    }

    // js/scheduler.js runs the real allocation rules from CurrentViews/script.js
    // against this payload, so the algorithm is written and testable before the
    // backend exists — the port becomes a translation, not a design exercise.
    //
    // $roster, $courses and $weekDuties are the ones distribution() already
    // loaded, passed in so each is queried once per page.
    private function schedulerData(array $roster, array $courses, array $weekDuties): array
    {
        $week     = WorkloadPrototypeData::week();
        $requests = (new DutyRequestModel())->pending();
        $duties   = new DutyModel();

        // How far ahead the board and its checks look: to the end of the
        // semester (the Friday of the final week: start + weeks*7 - 3), or
        // further if a duty or a pending request runs later than that.
        $sem    = WorkloadPrototypeData::currentSemester();
        $semEnd = (new \DateTimeImmutable($sem['start']))
            ->modify('+' . ($sem['weeks'] * 7 - 3) . ' days')
            ->format('Y-m-d');
        $until = max($semEnd, $week['to'], $duties->lastDate() ?? $week['to']);
        foreach ($requests as $r) {
            $until = max($until, end($r['dates']) ?: $until);   // the request's last ticked date
        }

        return [
            'week'         => $week,
            // The weeks the board's picker steps through: this one, then each
            // later week up to $until.
            'weeks'        => $this->weeksFrom($week['from'], $until),
            'requests'     => $requests,
            // From this Monday on: the board shows today onward, but the
            // earlier days of this week still count for "fewest duties this
            // week", and later duties block those dates in the request checks.
            'duties'       => $duties->between($week['from'], $until),
            'staff'        => $roster,
            // Semester course hours plus this week's duty count. The
            // allocator's tie-break uses only `hours` ("fewest course hours");
            // its "fewest duties this week" rule reads the duties themselves.
            'load'         => CourseWorkloadModel::staffLoad($roster, $courses, $weekDuties),
            'availability' => (new AvailabilityModel())->grid($roster, $courses, CourseWorkloadModel::semesterNumber()),
            'leave'        => (new AvailabilityModel())->leaveBetween($week['from'], $until),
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
            'today'        => date('Y-m-d'),
        ];
    }

    /**
     * The Monday-to-Friday weeks from $monday to the week $until falls in:
     *   [['from' => '2026-11-23', 'to' => '2026-11-27', 'number' => 14, 'label' => '23 Nov – 27 Nov 2026'], …]
     * number is the teaching week (null outside the semester).
     */
    private function weeksFrom(string $monday, string $until): array
    {
        $weeks = [];
        $day = new \DateTimeImmutable($monday);
        while ($day->format('Y-m-d') <= $until) {
            $friday  = $day->modify('+4 days');
            $info    = WorkloadPrototypeData::weekInfo($day->format('Y-m-d'));
            $weeks[] = [
                'from'   => $day->format('Y-m-d'),
                'to'     => $friday->format('Y-m-d'),
                'number' => $info['number'] ?? null,
                'label'  => $day->format('j M') . ' – ' . $friday->format('j M Y'),
            ];
            $day = $day->modify('+7 days');
        }
        return $weeks;
    }
}
