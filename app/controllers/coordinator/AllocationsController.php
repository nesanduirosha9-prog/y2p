<?php

namespace app\controllers\coordinator;

use app\core\Controller;
use app\core\Request;
use app\core\Response;
use app\models\CourseWorkloadModel;

// AllocationsController (Coordinator only): the JSON writes behind the
// Workload → Courses matrix. js/workload_matrix.js calls these with fetch().
// A matrix row is one course, so every endpoint names the course by its code.
//
//   POST   /workload/allocations                 assign()     {course_code, staff_code}
//   POST   /workload/allocations/move            move()       {course_code, from, to}
//   DELETE /workload/allocations/{course}/{staff} unassign()
//   PUT    /workload/courses/{code}/target       setTarget()  {target: 1..20 | null}
//   POST   /workload/staff/{code}/pause          pause()      {reason?}
//   DELETE /workload/staff/{code}/pause          unpause()
//
// There is no "add row" or "delete row": the rows come from the officer's
// timetable (see CourseWorkloadModel). The only thing the Coordinator sets
// about a row is its target headcount.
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
//   404 the course is not a matrix row, or the person is not on it
//   409 allowed in principle, but not now (already on it, overloaded, paused,
//       the course has no timetable sessions any more)
//   500 the database refused the save
// Response::json() exits, so nothing after a json() call runs; the `return`
// after each one is only there to make that visible.
class AllocationsController extends Controller
{
    /** POST /workload/allocations: put one person on one course. */
    public function assign(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $body   = $request->getBody();
        $course = strtoupper($this->text($body, 'course_code'));
        $code   = strtoupper($this->text($body, 'staff_code'));

        $model   = new CourseWorkloadModel();
        $courses = $model->courses(CourseWorkloadModel::semesterNumber());
        $load    = CourseWorkloadModel::staffLoad($model->roster(), $courses, []);

        $row = $this->findRow($courses, $course);
        if ($row === null) {
            $response->json(['success' => false, 'message' => 'Course not found in the matrix.'], 404);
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

        if (!$model->assign($course, $code, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not save.'], 500);
            return;
        }
        $response->json(['success' => true]);
    }

    /** DELETE /workload/allocations/{course}/{staff}: take one person off one course. */
    public function unassign(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $course = strtoupper($params['course'] ?? '');
        $code   = strtoupper($params['staff'] ?? '');

        $model = new CourseWorkloadModel();
        $row   = $this->findRow($model->courses(CourseWorkloadModel::semesterNumber()), $course);
        if ($row === null) {
            $response->json(['success' => false, 'message' => 'Course not found in the matrix.'], 404);
            return;
        }
        // Removing is always allowed, even for someone inactive or paused, and
        // even when the course has lost its timetable sessions.
        if (!in_array($code, $row['instructors'], true)) {
            $response->json(['success' => false, 'message' => 'That person is not on ' . $this->label($row) . '.'], 404);
            return;
        }

        if (!$model->unassign($course, $code, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not save.'], 500);
            return;
        }
        $response->json(['success' => true]);
    }

    /**
     * POST /workload/allocations/move: an "Even out" suggestion's Apply.
     * $from's place on the course goes to $to, in one transaction. $from is
     * checked as in unassign(), $to as in assign().
     */
    public function move(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $body   = $request->getBody();
        $course = strtoupper($this->text($body, 'course_code'));
        $from   = strtoupper($this->text($body, 'from'));
        $to     = strtoupper($this->text($body, 'to'));

        $model   = new CourseWorkloadModel();
        $courses = $model->courses(CourseWorkloadModel::semesterNumber());
        $load    = CourseWorkloadModel::staffLoad($model->roster(), $courses, []);

        $row = $this->findRow($courses, $course);
        if ($row === null) {
            $response->json(['success' => false, 'message' => 'Course not found in the matrix.'], 404);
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

        if (!$model->move($course, $from, $to, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not save.'], 500);
            return;
        }
        $response->json(['success' => true]);
    }

    /**
     * PUT /workload/courses/{code}/target: how many instructors a course
     * needs. {"target": 3} sets it; {"target": null} goes back to the default
     * (CourseWorkloadModel::DEFAULT_TARGET). Answers with the row's new target.
     */
    public function setTarget(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $course = strtoupper($params['code'] ?? '');
        $body   = $request->getBody();

        // The key must be sent, either as a number or as null: a missing key
        // is a mistake, not a request to reset.
        if (!array_key_exists('target', $body)) {
            $response->json(['success' => false, 'message' => 'Send a target (1 to 20), or null for the default.'], 400);
            return;
        }
        $target = null;
        if ($body['target'] !== null) {
            $target = filter_var($body['target'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
            if ($target === false) {
                $response->json(['success' => false, 'message' => 'Target must be a whole number from 1 to 20.'], 400);
                return;
            }
        }

        $model = new CourseWorkloadModel();
        if ($this->findRow($model->courses(CourseWorkloadModel::semesterNumber()), $course) === null) {
            $response->json(['success' => false, 'message' => 'Course not found in the matrix.'], 404);
            return;
        }

        $model->setTarget($course, $target, $_SESSION['staff_code']);
        $response->json([
            'success'           => true,
            'target'            => $target ?? CourseWorkloadModel::DEFAULT_TARGET,
            'target_is_default' => $target === null,
        ]);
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

    /** The matrix row for this course code from courses(), or null. */
    private function findRow(array $courses, string $code): ?array
    {
        foreach ($courses as $c) {
            if ($c['code'] === $code) {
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

    /** "CS2201 (Lab)", for messages. */
    private function label(array $row): string
    {
        return $row['code'] . ' (' . CourseWorkloadModel::SESSION_TYPES[$row['session_type']] . ')';
    }

    /**
     * Why $person may not join $row, as a sentence for the 409, or '' if they
     * may: the course has no sessions, they are already on it, or the same
     * blockReason() the browser shows.
     */
    private function cannotJoin(array $person, array $row, array $load): string
    {
        if (!$row['has_sessions']) {
            return $row['code'] . ' has no timetable sessions this semester, so nobody new can be assigned.';
        }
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
