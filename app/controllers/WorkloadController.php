<?php

namespace app\controllers;

use app\core\Controller;
use app\core\Request;
use app\core\WorkloadPrototypeData;
use app\models\AvailabilityModel;
use app\models\CourseWorkloadModel;
use app\models\DutyModel;

// WorkloadController: the department-wide workload screens.
//
// Replaces coordinator/WorkloadController and in_charge/WorkloadController,
// which differed only in the position they guarded, four strings of page copy,
// and which 20-line view they rendered — and both of those views set the same
// two flags and required the same components/workload_matrix.php.
//
// distribution() — GET /workload/distribution[?tab=…]. One page, two jobs:
//   courses                 the semester allocation matrix. Coordinator and
//                           In-Charge; the wording differs on purpose (the
//                           Coordinator allocates, the In-Charge oversees) and
//                           lives in self::COPY below.
//   week / requests / free  the Duty Scheduler — one dated duty at a time.
//                           Coordinator only. It used to be its own page at
//                           /workload/scheduler, which now redirects here.
//   history                 every allocation over time — duties (auto,
//                           manual, cover, replacement) and course changes.
//                           Both positions; read-only.
//
// Data: the Courses matrix reads the database through CourseWorkloadModel
// (Part 1, Phase 1; since Phase 1R it follows the department's workload
// spreadsheet: a type per course and semester hours per person). The scheduler's people, free slots and leave come from
// the database too (Phase 2: CourseWorkloadModel::roster(), AvailabilityModel,
// DutyModel's time rules), and so do the duties (Phase 3: DutyModel::
// between()). Still fixture: the Requests tab's requests (Phase 4) and
// History's earlier weeks (Phase 5).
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
            ? ['courses', 'week', 'requests', 'free', 'history']
            : ['courses', 'history'];
        $tab = $request->getQueryParams()['tab'] ?? 'courses';
        if (!in_array($tab, $tabs, true)) {
            $tab = 'courses';
        }

        // The matrix, from the database: every course of the semester with its
        // settings and hours (CourseWorkloadModel::courses()).
        $model   = new CourseWorkloadModel();
        $roster  = $model->roster();
        $courses = $model->courses(CourseWorkloadModel::semesterNumber());

        // This week's duties, from the database. Loaded once: they count
        // towards everyone's load, and History shows them as this week's rows.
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
            // data of their own, so swapping a fixture for a model is a change
            // to this class alone.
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
                // Dates edits made this session in the History tab.
                'today'       => WorkloadPrototypeData::week()['from'],
            ],
            'schedulerData' => $isCoordinator ? $this->schedulerData($roster, $courses, $weekDuties) : null,
            // Everything before this week, plus this week's duties as they
            // ship. On the Coordinator's page js/scheduler.js then replaces
            // the latter live, and js/workload_matrix.js adds course edits.
            'historyData' => [
                // Earlier weeks: still the fixture until Phase 5 reads
                // allocation_log.
                'records'  => WorkloadPrototypeData::allocationHistory(),
                // This week: the real duties.
                'duties'   => $weekDuties,
                'week'     => $week,
                'calendar' => WorkloadPrototypeData::calendar(),
                // Only used to show names. Real staff for this week's rows,
                // plus the fixture's people for the fixture records above,
                // until Phase 5 (then: $roster alone).
                'staff'    => array_merge($roster, WorkloadPrototypeData::staff()),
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
        $week = WorkloadPrototypeData::week();

        // Leave is needed from this Monday to the end of the semester: the
        // Requests tab checks weekly requests that run weeks ahead. The last
        // teaching day is the Friday of the final week: start + weeks*7 - 3.
        $sem    = WorkloadPrototypeData::currentSemester();
        $semEnd = (new \DateTimeImmutable($sem['start']))
            ->modify('+' . ($sem['weeks'] * 7 - 3) . ' days')
            ->format('Y-m-d');
        // max(): if today is past the semester, still cover this week.
        $until = max($semEnd, $week['to']);

        return [
            'week'         => $week,
            'requests'     => WorkloadPrototypeData::requests(),   // Phase 4
            // This week AND later weeks: the board shows this week only, but
            // later duties still block those dates in the Requests preview.
            'duties'       => (new DutyModel())->between($week['from'], $until),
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
            // Duties dated before this are past: read-only on the board.
            'today'        => date('Y-m-d'),
        ];
    }
}
