<?php

namespace app\controllers;

use app\core\Controller;
use app\core\Request;
use app\core\Response;
use app\models\TermModel;
use app\models\WorkReportModel;

// WorkReportsController: the JSON writes and the CSV of the monthly work
// reports (Phase 9 step 4, guide 11-PHASE9.md §5). The pages that show them
// are rendered by their own controllers: My Workload (the instructor's
// Monthly reports tab), My Courses (the lecturer's panel), Evaluations
// (Coordinator and In-Charge). The rules are all in WorkReportModel.
//
//   PUT  /reports                  instructor  save a draft      {course, month, items[]}
//   POST /reports/submit           instructor  save and submit   {course, month, items[]}
//   POST /reports/{id}/evaluate    lecturer    ticks and comment {acknowledged[], comment}
//   GET  /reports/export?term=&month=   Coordinator, In-Charge   CSV
//
// Who: an instructor is junior academic staff, a lecturer senior academic
// staff (the In-Charge included). Signed out 401; the wrong kind of staff 403.
class WorkReportsController extends Controller
{
    /** PUT /reports */
    public function save(Request $request, Response $response)
    {
        $this->write($request, $response, false);
    }

    /** POST /reports/submit */
    public function submit(Request $request, Response $response)
    {
        $this->write($request, $response, true);
    }

    /** POST /reports/{id}/evaluate */
    public function evaluate(Request $request, Response $response, array $params)
    {
        if (!$this->guardRank($response, 'senior', 'Only a lecturer evaluates monthly reports.')) {
            return;
        }
        $body = $request->getBody();
        $ticks = $body['acknowledged'] ?? [];
        if (!is_array($ticks) || array_filter($ticks, fn($p) => !is_int($p) && !ctype_digit((string) $p))) {
            $response->json(['success' => false, 'message' => 'acknowledged must be a list of item numbers.'], 400);
            return;
        }
        $comment = is_string($body['comment'] ?? null) ? $body['comment'] : '';
        $this->answer($response, fn() => [
            'report' => (new WorkReportModel())->evaluate($_SESSION['staff_code'], (string) ($params['id'] ?? ''), $ticks, $comment),
        ]);
    }

    /** GET /reports/export — every report of a term (one month or all) as CSV. */
    public function export(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator', 'in_charge')) {
            return;
        }
        $q = $request->getQueryParams();
        $term = TermModel::pick($q['term'] ?? null, false);
        if ($term === null) {
            $response->json(['success' => false, 'message' => 'No such semester.'], 404);
            return;
        }
        $month = preg_match('/^\d{4}-\d{2}$/', $q['month'] ?? '') ? $q['month'] : null;

        $cell = function ($v) {
            $t = (string) ($v ?? '');
            if (preg_match('/^[=+\-@]/', $t)) {
                $t = "'" . $t;        // no formulas in Excel
            }
            return '"' . str_replace('"', '""', $t) . '"';
        };
        $lines = [implode(',', array_map($cell, ['Month', 'Course', 'Course name', 'Staff code', 'Staff name', 'Status',
            'Items', 'Acknowledged', 'Work', 'Evaluated by', 'Comment', 'Submitted at', 'Evaluated at']))];
        foreach ((new WorkReportModel())->forReview($term, $month) as $r) {
            $lines[] = implode(',', array_map($cell, [
                $r['month'], $r['course_code'], $r['course_name'], $r['staff_code'], $r['staff_name'],
                $r['status'] === 'none' ? 'not started' : $r['status'],
                count($r['items']), $r['status'] === 'evaluated' ? $r['acknowledged'] : '',
                implode(' | ', array_map(fn($i) => ($i['acknowledged'] ? '[x] ' : '') . $i['description'], $r['items'])),
                $r['evaluated_by'], $r['comment'], $r['submitted_at'], $r['evaluated_at'],
            ]));
        }
        $name = 'monthly-reports-' . strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', TermModel::label($term))) . ($month ? '-' . $month : '') . '.csv';
        $response->setHeader('Content-Disposition', 'attachment; filename="' . $name . '"');
        $response->send("\u{FEFF}" . implode("\r\n", $lines), 200, 'text/csv; charset=utf-8');
    }

    // ------------------------------------------------------------------

    private function write(Request $request, Response $response, bool $submit): void
    {
        if (!$this->guardRank($response, 'junior', 'Monthly reports are written by instructors.')) {
            return;
        }
        $body = $request->getBody();
        $items = $body['items'] ?? null;
        if (!is_array($items)) {
            $response->json(['success' => false, 'message' => 'items must be a list.'], 400);
            return;
        }
        $course = strtoupper(is_string($body['course'] ?? null) ? trim($body['course']) : '');
        $month = is_string($body['month'] ?? null) ? trim($body['month']) : '';
        $me = $_SESSION['staff_code'];
        $this->answer($response, function () use ($me, $course, $month, $items, $submit) {
            $model = new WorkReportModel();
            $term = TermModel::current();
            TermModel::assertWritable($term);       // no published term: 409
            return ['report' => $submit
                ? $model->submit($me, $term, $course, $month, array_values($items))
                : $model->saveDraft($me, $term, $course, $month, array_values($items))];
        });
    }

    /** Signed-in academic staff of $rank, else 401 / 403. */
    private function guardRank(Response $response, string $rank, string $message): bool
    {
        if (!$this->guardJson($response, 'role', 'academic_staff')) {
            return false;
        }
        if (($_SESSION['academic_rank'] ?? null) !== $rank) {
            $response->json(['success' => false, 'message' => $message], 403);
            return false;
        }
        return true;
    }

    /** Runs $work and answers its result, or the model's error with its status. */
    private function answer(Response $response, callable $work): void
    {
        try {
            $response->json(['success' => true] + $work());
        } catch (\InvalidArgumentException $e) {
            $response->json(['success' => false, 'message' => $e->getMessage()], 400);
        } catch (\DomainException $e) {
            $code = in_array($e->getCode(), [403, 404, 409], true) ? $e->getCode() : 409;
            $response->json(['success' => false, 'message' => $e->getMessage()], $code);
        }
    }
}
