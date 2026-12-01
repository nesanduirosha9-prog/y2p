<?php

namespace app\controllers;

use app\core\Controller;
use app\core\Request;
use app\models\TermModel;
use app\models\WorkReportModel;

// EvaluationsController: /evaluations, the monthly work reports for the
// Coordinator and the In-Charge (Phase 9, guide 11-PHASE9.md §5).
//
// Since 2026-11-30 an "evaluation" is a lecturer's read of an instructor's
// monthly work report (ticks + one comment), not a weekly star rating. This
// page is the oversight: every report of a term, per month, with its status
// (not started / draft / submitted / evaluated), the counts, each report's
// items, ticks and comment, and a CSV (GET /reports/export,
// WorkReportsController). Everything comes from WorkReportModel::forReview().
//
// Anyone else is sent where their part is: a lecturer evaluates on My
// Courses (/courses), an instructor writes on My Workload (/courses sends
// them on to /workload).
class EvaluationsController extends Controller
{
    private const POSITIONS = ['coordinator', 'in_charge'];

    public function __construct()
    {
        $this->setLayout('dashboard');
    }

    public function index(Request $request)
    {
        // Every reader of this screen is academic staff; a Timetable Officer
        // has no evaluations to see and is refused here.
        $denied = $this->requireRole('academic_staff');
        if ($denied !== null) {
            return $denied;
        }
        if (!in_array($_SESSION['position'] ?? '', self::POSITIONS, true)) {
            $this->redirect('/courses');
            return '';
        }

        // ?term=<id> (published or archived; drafts have no reports), else the current one.
        $term = TermModel::pick($request->getQueryParams()['term'] ?? null, false);
        $months = [];
        if ($term !== null) {
            foreach (array_reverse(WorkReportModel::months($term)) as $m) {
                $months[] = ['value' => $m, 'label' => WorkReportModel::monthLabel($m)];
            }
        }

        return $this->render('evaluations', [
            'title'     => 'Monthly Reports — StaffSync',
            'css_file'  => ['/css/directory.css', '/css/workload_matrix.css', '/css/term_picker.css', '/css/work_reports.css'],
            'active'    => 'evaluations',
            'pageTitle' => 'Monthly Reports',
            'viewClass' => 'eval-view',
            // The term picker and banner (views/components/term_picker.php).
            'term'          => $term,
            'isCurrentTerm' => $term !== null && $term['status'] === 'published',
            'terms'         => TermModel::all(false),
            // js/evaluations.js draws the page from this.
            'evalData' => [
                'termId'  => $term['id'] ?? null,
                'months'  => $months,
                'reports' => $term === null ? [] : (new WorkReportModel())->forReview($term),
            ],
        ]);
    }
}
