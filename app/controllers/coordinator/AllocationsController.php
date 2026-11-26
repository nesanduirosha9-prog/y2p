<?php

namespace app\controllers\coordinator;

use app\core\Controller;
use app\core\Request;
use app\core\Response;
use app\models\CourseModel;
use app\models\CourseWorkloadModel;

// AllocationsController (Coordinator only): the JSON writes behind the
// Workload → Courses matrix. js/workload_matrix.js calls these with fetch().
//
//   POST   /workload/allocations                     assign()            {engagement_id, staff_code}
//   POST   /workload/allocations/move                move()              {engagement_id, from, to}
//   DELETE /workload/allocations/{engagement}/{staff} unassign()
//   POST   /workload/engagements                     createEngagement()  {course_code, engagement_type, hours, target}
//   PUT    /workload/engagements/{id}                updateEngagement()  {hours, target}
//   DELETE /workload/engagements/{id}                deleteEngagement()
//   POST   /workload/staff/{code}/pause              pause()             {reason?}
//   DELETE /workload/staff/{code}/pause              unpause()
//
// Every method starts with guardJson(..., 'position', 'coordinator'): the
// In-Charge sees the same matrix read-only, so they (and everyone else) get
// a 401 here.
//
// The browser already checks most of these rules (blockReason() in the JS),
// but that check is only advisory: anyone can call these URLs directly. So
// each endpoint re-reads the matrix from the database and re-checks
// everything itself, with the same rules (CourseWorkloadModel::blockReason()),
// before it changes anything. Answers:
//   400 the request itself is wrong (bad value, not a junior staff member)
//   404 the row or the person on it does not exist
//   409 allowed in principle, but not now (already on it, overloaded, paused, duplicate)
//   500 the database refused the save
// Response::json() exits, so nothing after a json() call runs; the `return`
// after each one is only there to make that visible.
class AllocationsController extends Controller
{
    /** POST /workload/allocations: put one person on one row. */
    public function assign(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $body = $request->getBody();
        $id   = $this->text($body, 'engagement_id');
        $code = strtoupper($this->text($body, 'staff_code'));

        $model   = new CourseWorkloadModel();
        $courses = $model->courses(CourseWorkloadModel::semesterNumber());
        $load    = CourseWorkloadModel::staffLoad($model->roster(), $courses, []);

        $row = $this->findRow($courses, $id);
        if ($row === null) {
            $response->json(['success' => false, 'message' => 'Engagement not found.'], 404);
            return;
        }
        $person = $this->findPerson($load, $code);
        if ($person === null) {
            $response->json(['success' => false, 'message' => 'Not a junior staff member.'], 400);
            return;
        }
        $why = $this->cannotJoin($person, $row, $load);
        if ($why !== '') {
            $response->json(['success' => false, 'message' => $why], 409);
            return;
        }

        if (!$model->assign($id, $code, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not save.'], 500);
            return;
        }
        $response->json(['success' => true]);
    }

    /** DELETE /workload/allocations/{engagement}/{staff}: take one person off one row. */
    public function unassign(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $id   = $params['engagement'] ?? '';
        $code = strtoupper($params['staff'] ?? '');

        $model = new CourseWorkloadModel();
        $row   = $this->findRow($model->courses(CourseWorkloadModel::semesterNumber()), $id);
        if ($row === null) {
            $response->json(['success' => false, 'message' => 'Engagement not found.'], 404);
            return;
        }
        // Removing is always allowed, even for someone inactive or paused.
        if (!in_array($code, $row['instructors'], true)) {
            $response->json(['success' => false, 'message' => 'That person is not on ' . $this->label($row) . '.'], 404);
            return;
        }

        if (!$model->unassign($id, $code, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not save.'], 500);
            return;
        }
        $response->json(['success' => true]);
    }

    /**
     * POST /workload/allocations/move: the rebalance panel's "Apply". $from's
     * place on the row goes to $to, in one transaction. $from is checked as
     * in unassign(), $to as in assign().
     */
    public function move(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $body = $request->getBody();
        $id   = $this->text($body, 'engagement_id');
        $from = strtoupper($this->text($body, 'from'));
        $to   = strtoupper($this->text($body, 'to'));

        $model   = new CourseWorkloadModel();
        $courses = $model->courses(CourseWorkloadModel::semesterNumber());
        $load    = CourseWorkloadModel::staffLoad($model->roster(), $courses, []);

        $row = $this->findRow($courses, $id);
        if ($row === null) {
            $response->json(['success' => false, 'message' => 'Engagement not found.'], 404);
            return;
        }
        if ($from === $to) {
            $response->json(['success' => false, 'message' => 'Pick two different people.'], 400);
            return;
        }
        if (!in_array($from, $row['instructors'], true)) {
            $response->json(['success' => false, 'message' => 'That person is not on ' . $this->label($row) . '.'], 404);
            return;
        }
        $person = $this->findPerson($load, $to);
        if ($person === null) {
            $response->json(['success' => false, 'message' => 'Not a junior staff member.'], 400);
            return;
        }
        $why = $this->cannotJoin($person, $row, $load);
        if ($why !== '') {
            $response->json(['success' => false, 'message' => $why], 409);
            return;
        }

        if (!$model->move($id, $from, $to, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not save.'], 500);
            return;
        }
        $response->json(['success' => true]);
    }

    /** POST /workload/engagements: add a row (course x type) to the matrix. */
    public function createEngagement(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $body   = $request->getBody();
        $course = strtoupper($this->text($body, 'course_code'));
        $type   = $this->text($body, 'engagement_type');
        $hours  = $this->hours($body);
        $target = $this->target($body);

        if (!array_key_exists($type, CourseWorkloadModel::ENGAGEMENTS)) {
            $response->json(['success' => false, 'message' => 'Unknown engagement type.'], 400);
            return;
        }
        if ($hours === null || $target === null) {
            $response->json(['success' => false, 'message' => 'Hours must be more than 0 and at most 20; target must be 1 to 20.'], 400);
            return;
        }
        // Only courses of the semester the matrix shows.
        $found = (new CourseModel())->findByCode($course);
        if ($found === null || (int) $found['semester'] !== CourseWorkloadModel::semesterNumber()) {
            $response->json(['success' => false, 'message' => 'Course not found in this semester.'], 400);
            return;
        }

        $id = (new CourseWorkloadModel())->createEngagement($course, $type, $hours, $target);
        if ($id === null) {
            $response->json(['success' => false, 'message' => $course . ' already has a ' . CourseWorkloadModel::ENGAGEMENTS[$type] . ' row.'], 409);
            return;
        }
        $response->json(['success' => true, 'id' => $id]);
    }

    /** PUT /workload/engagements/{id}: change a row's hours and target headcount. */
    public function updateEngagement(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $id     = $params['id'] ?? '';
        $body   = $request->getBody();
        $hours  = $this->hours($body);
        $target = $this->target($body);

        if ($hours === null || $target === null) {
            $response->json(['success' => false, 'message' => 'Hours must be more than 0 and at most 20; target must be 1 to 20.'], 400);
            return;
        }
        $model = new CourseWorkloadModel();
        if ($this->findRow($model->courses(CourseWorkloadModel::semesterNumber()), $id) === null) {
            $response->json(['success' => false, 'message' => 'Engagement not found.'], 404);
            return;
        }

        if (!$model->updateEngagement($id, $hours, $target)) {
            $response->json(['success' => false, 'message' => 'Engagement not found.'], 404);
            return;
        }
        $response->json(['success' => true]);
    }

    /** DELETE /workload/engagements/{id}: remove a row (everyone on it is taken off and logged). */
    public function deleteEngagement(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $id    = $params['id'] ?? '';
        $model = new CourseWorkloadModel();
        if ($this->findRow($model->courses(CourseWorkloadModel::semesterNumber()), $id) === null) {
            $response->json(['success' => false, 'message' => 'Engagement not found.'], 404);
            return;
        }

        if (!$model->deleteEngagement($id, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not delete.'], 500);
            return;
        }
        $response->json(['success' => true]);
    }

    /** POST /workload/staff/{code}/pause: no new allocations or duties for this person for now. */
    public function pause(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $code   = strtoupper($params['code'] ?? '');
        $reason = $this->text($request->getBody(), 'reason');

        $model = new CourseWorkloadModel();
        if ($this->findPerson($model->roster(), $code) === null) {
            $response->json(['success' => false, 'message' => 'Not a junior staff member.'], 400);
            return;
        }
        if (mb_strlen($reason) > 120) {   // allocation_pauses.reason is VARCHAR(120)
            $response->json(['success' => false, 'message' => 'Reason must be 120 characters or fewer.'], 400);
            return;
        }

        if (!$model->pause($code, $reason === '' ? null : $reason, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => $code . ' is already paused.'], 409);
            return;
        }
        $response->json(['success' => true]);
    }

    /** DELETE /workload/staff/{code}/pause: allocatable again. */
    public function unpause(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $code  = strtoupper($params['code'] ?? '');
        $model = new CourseWorkloadModel();
        if ($this->findPerson($model->roster(), $code) === null) {
            $response->json(['success' => false, 'message' => 'Not a junior staff member.'], 400);
            return;
        }

        if (!$model->unpause($code)) {
            $response->json(['success' => false, 'message' => $code . ' is not paused.'], 404);
            return;
        }
        $response->json(['success' => true]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * A body value as a trimmed string, or '' when it is missing or not a
     * string (an array or number sent where text was expected), so the checks
     * below always compare plain strings.
     */
    private function text(array $body, string $key): string
    {
        return is_string($body[$key] ?? null) ? trim($body[$key]) : '';
    }

    /**
     * Weekly hours per person, 0 < h <= 20, rounded to one decimal place
     * (the column is DECIMAL(3,1)); null if missing or out of range.
     */
    private function hours(array $body): ?float
    {
        $h = filter_var($body['hours'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($h === false || $h <= 0 || $h > 20) {
            return null;
        }
        return round($h, 1);
    }

    /** Target headcount, a whole number 1..20; null if missing or out of range. */
    private function target(array $body): ?int
    {
        $t = filter_var($body['target'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
        return $t === false ? null : $t;
    }

    /** The row with this engagement id from courses(), or null. */
    private function findRow(array $courses, string $id): ?array
    {
        foreach ($courses as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }
        return null;
    }

    /** The roster (or load) entry for this staff code, or null if they are not a junior. */
    private function findPerson(array $people, string $code): ?array
    {
        foreach ($people as $p) {
            if ($p['code'] === $code) {
                return $p;
            }
        }
        return null;
    }

    /** "CS2201 Practicals", for messages. */
    private function label(array $row): string
    {
        return $row['code'] . ' ' . CourseWorkloadModel::ENGAGEMENTS[$row['engagement']];
    }

    /**
     * Why $person may not join $row, as a sentence for the 409, or '' if they
     * may. Already on it, or the same blockReason() the browser shows.
     */
    private function cannotJoin(array $person, array $row, array $load): string
    {
        if (in_array($person['code'], $row['instructors'], true)) {
            return $person['code'] . ' is already on ' . $this->label($row) . '.';
        }
        $why = CourseWorkloadModel::blockReason($person, $row, CourseWorkloadModel::medianHours($load));
        if ($why !== '') {
            return $person['code'] . " can't be assigned: " . lcfirst($why) . '.';
        }
        return '';
    }
}
