<?php

namespace app\controllers\instructor;

use app\core\Clock;
use app\core\Controller;
use app\core\Request;
use app\models\CourseWorkloadModel;
use app\models\TermModel;
use app\models\WorkReportModel;

// CoursesController (academic staff): "My Courses", for lecturers.
//
// Phase 9 (2026-12-01): read from the database, no fixtures. A lecturer
// (senior academic staff, the In-Charge included) sees the courses they teach
// in a term, the instructors on each (CourseWorkloadModel::courses()), and
// their instructors' monthly work reports (WorkReportModel::forLecturer()):
// per month, the items with a checkbox each and one comment, sent to
// POST /reports/{id}/evaluate (WorkReportsController).
//
// Which term: ?term=<id> among the OPEN ones, else the current one. Open =
// the current term, plus an archived term until its term_end (the grace
// period: project evaluation runs while the next term is already published).
//
// An instructor (junior) has their courses on My Workload, so they are sent
// there.
class CoursesController extends Controller
{
    public function __construct()
    {
        $this->setLayout('dashboard');
    }

    public function index(Request $request)
    {
        $denied = $this->requireRole('academic_staff');
        if ($denied !== null) {
            return $denied;
        }
        if (($_SESSION['academic_rank'] ?? 'junior') !== 'senior') {
            $this->redirect('/workload');
            return '';
        }
        $me = $_SESSION['staff_code'];

        $terms = self::openTerms();
        $want  = $request->getQueryParams()['term'] ?? null;
        $term  = null;
        foreach ($terms as $t) {
            if ($t['id'] === $want) {
                $term = $t;
            }
        }
        $term ??= $terms[0] ?? null;

        $courses = [];
        $reports = [];
        $months  = [];
        if ($term !== null) {
            $workload = new CourseWorkloadModel();
            $names = array_column($workload->roster(), 'name', 'code');
            foreach ($workload->courses($term) as $c) {
                if (!in_array($me, $c['lecturers'], true)) {
                    continue;
                }
                $courses[] = [
                    'code'        => $c['code'],
                    'name'        => $c['name'],
                    'year'        => $c['year'],
                    'program'     => $c['program'],
                    'lecturers'   => $c['lecturers'],
                    'instructors' => array_map(fn($code) => ['code' => $code, 'name' => $names[$code] ?? $code], $c['instructors']),
                ];
            }
            $reports = (new WorkReportModel())->forLecturer($me, $term);
            foreach (array_reverse(WorkReportModel::months($term)) as $m) {
                $months[] = ['value' => $m, 'label' => WorkReportModel::monthLabel($m)];
            }
        }

        return $this->render('instructor/my_courses', [
            'title'     => 'My Courses — StaffSync',
            'css_file'  => ['/css/directory.css', '/css/courses.css', '/css/work_reports.css'],
            'active'    => 'courses',
            'pageTitle' => 'My Courses',
            'term'      => $term,
            'terms'     => $terms,
            'courses'   => $courses,
            // js/instructor/courses.js draws the reports from this.
            'reportData' => [
                'courses'    => $courses,
                'reports'    => $reports,
                'months'     => $months,
                'maxComment' => WorkReportModel::MAX_COMMENT,
            ],
        ]);
    }

    /** The current term first, then archived terms still before their term_end. */
    private static function openTerms(): array
    {
        $today = Clock::today();
        $open = array_filter(TermModel::all(false),
            fn($t) => $t['status'] === 'published' || ($t['status'] === 'archived' && $today <= $t['term_end']));
        usort($open, fn($a, $b) => ($a['status'] === 'published' ? 0 : 1) <=> ($b['status'] === 'published' ? 0 : 1)
            ?: strcmp($b['start_date'], $a['start_date']));
        return array_values($open);
    }
}
