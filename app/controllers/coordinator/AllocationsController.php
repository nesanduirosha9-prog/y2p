<?php

namespace app\controllers\coordinator;

use app\controllers\WorkloadGuards;
use app\core\Controller;
use app\core\Request;
use app\core\Response;
use app\models\AllocationWriter;
use app\models\CourseWorkloadModel;
use app\models\CoverModel;
use app\models\WorkloadRules;
use app\services\AllocationSuggester;

// AllocationsController (Coordinator only): the JSON writes behind the
// Workload → Courses matrix. js/workload_matrix.js calls these with fetch().
// A matrix row is one course, so every endpoint names the course by its code.
//
//   POST   /workload/allocations                 assign()     {course_code, staff_code}
//   POST   /workload/allocations/move            move()       {course_code, from, to}
//   DELETE /workload/allocations/{course}/{staff} unassign()
//   PUT    /workload/courses/{code}/type         setType()    {type: 'practicals' … | null}
//   PUT    /workload/courses/{code}/target       setTarget()  {target: 1..20 | null}
//   PUT    /workload/courses/{code}/hours        setHours()   {lecture_hours, coursework_hours,
//                                                              students, tal_code, tal_share}
//   POST   /workload/staff/{code}/pause          pause()      {reason?}
//   DELETE /workload/staff/{code}/pause          unpause()
//   POST   /workload/courses/{code}/copy-settings copyOne()   (Phase 8)
//   POST   /workload/courses/copy-settings       copyAll()    (Phase 8)
//   GET    /workload/allocations/suggestion      suggestion() "Suggest allocation" (read only)
//
// SEMESTER TERMS (Phase 8): every matrix write acts on the CURRENT term
// (currentTerm()), which is also the only term whose rows the checks below
// read. No endpoint takes a term from the request, so a past term cannot be
// written. With no published term every one of them answers 409 "No semester
// is published" before reading anything. Pausing is about a person, not a
// term, so pause() / unpause() work regardless.
//
// There is no "add row" or "delete row": every course of the semester is a
// row (see CourseWorkloadModel). What the Coordinator sets about a row are
// its settings, the spreadsheet's per-course columns: type, target, weekly
// hours, students and TAL. null for any of them means "back to the default".
// setType() and setHours() answer with the row as it is after the save
// ({course: …}), worked out by the model, so the page never has to repeat
// the hour formulas to show the new numbers.
//
// Every write takes the matrix lock (lock(): GET_LOCK('staffsync_matrix'))
// right after finding the current term, before it reads the matrix, so two
// Coordinators never decide on the same stale numbers.
//
// Every method starts with guardJson(..., 'position', 'coordinator'): the
// In-Charge sees the same matrix read-only, so they (and everyone else) get
// a 401 here.
//
// The browser already checks most of these rules (blockReason() in the JS),
// but that check is only advisory: anyone can call these URLs directly. So
// each endpoint re-reads the matrix from the database and re-checks
// everything itself, with the same rules (WorkloadRules::blockReason()),
// before it changes anything. Answers:
//   400 the request itself is wrong (bad value, not a junior staff member)
//   404 the course is not a matrix row, or the person is not on it
//   409 allowed in principle, but not now (already on it, overloaded, paused,
//       the course has no type yet, no semester is published, nothing to copy)
//   500 the database refused the save
// Response::json() exits, so nothing after a json() call runs; the `return`
// after each one is only there to make that visible.
class AllocationsController extends Controller
{
    use WorkloadGuards;

    /** The lock lock() takes (WorkloadGuards), and what a 409 says while another writer holds it. */
    private const LOCK_NAME = 'staffsync_matrix';
    private const LOCK_BUSY = 'Someone else is changing the allocations right now. Try again.';

    /** POST /workload/allocations: put one person on one course. */
    public function assign(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);

        $body   = $request->getBody();
        $course = strtoupper($this->text($body, 'course_code'));
        $code   = strtoupper($this->text($body, 'staff_code'));

        $model   = new CourseWorkloadModel();
        $courses = $model->courses($term);
        $load    = WorkloadRules::staffLoad($model->roster(), $courses, [], (new CoverModel())->forTerm($term, $courses));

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

        if (!(new AllocationWriter())->assign($course, $code, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not save.'], 500);
            return;
        }
        $response->json(['success' => true, 'matrix' => $this->matrix($term)]);
    }

    /** DELETE /workload/allocations/{course}/{staff}: take one person off one course. */
    public function unassign(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);

        $course = strtoupper($params['course'] ?? '');
        $code   = strtoupper($params['staff'] ?? '');

        $model = new CourseWorkloadModel();
        $row   = $this->findRow($model->courses($term), $course);
        if ($row === null) {
            $response->json(['success' => false, 'message' => 'Course not found in the matrix.'], 404);
            return;
        }
        // Removing is always allowed, even for someone inactive or paused, and
        // even when the course has no type.
        if (!in_array($code, $row['instructors'], true)) {
            $response->json(['success' => false, 'message' => 'That person is not on ' . $this->label($row) . '.'], 404);
            return;
        }

        if (!(new AllocationWriter())->unassign($course, $code, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not save.'], 500);
            return;
        }
        $response->json(['success' => true, 'matrix' => $this->matrix($term)]);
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

        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);

        $body   = $request->getBody();
        $course = strtoupper($this->text($body, 'course_code'));
        $from   = strtoupper($this->text($body, 'from'));
        $to     = strtoupper($this->text($body, 'to'));

        $model   = new CourseWorkloadModel();
        $courses = $model->courses($term);
        $load    = WorkloadRules::staffLoad($model->roster(), $courses, [], (new CoverModel())->forTerm($term, $courses));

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

        if (!(new AllocationWriter())->move($course, $from, $to, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'Could not save.'], 500);
            return;
        }
        $response->json(['success' => true, 'matrix' => $this->matrix($term)]);
    }

    /**
     * PUT /workload/courses/{code}/type: what the instructors on a course do,
     * the spreadsheet's P/T/AM column. {"type": "tutorials"} sets it;
     * {"type": null} goes back to what the timetable gives. Answers with the
     * updated row: changing the type changes everyone's hours on it.
     */
    public function setType(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);

        $course = strtoupper($params['code'] ?? '');
        $body   = $request->getBody();

        // Like target: the key must be sent, as a type or as null.
        if (!array_key_exists('type', $body)) {
            $response->json(['success' => false, 'message' => 'Send a type, or null for the default.'], 400);
            return;
        }
        $type = $body['type'];
        if ($type !== null && !(is_string($type) && isset(WorkloadRules::SUPPORT_TYPES[$type]))) {
            $response->json(['success' => false, 'message' => 'Type must be one of: ' . implode(', ', WorkloadRules::SUPPORT_TYPES) . '.'], 400);
            return;
        }

        $model = new CourseWorkloadModel();
        if ($model->course($term, $course) === null) {
            $response->json(['success' => false, 'message' => 'Course not found in the matrix.'], 404);
            return;
        }

        (new AllocationWriter())->setType($course, $type, $_SESSION['staff_code']);
        $response->json(['success' => true, 'course' => $model->course($term, $course), 'matrix' => $this->matrix($term)]);
    }

    /**
     * PUT /workload/courses/{code}/hours: the spreadsheet's "Course Workload"
     * figures for one course, all five at once (the drawer saves them
     * together):
     *   {"lecture_hours": 2, "coursework_hours": null, "students": 230,
     *    "tal_code": "TSS", "tal_share": 0.3}
     * null means "back to the default": the timetable's hours, no students
     * entered, no TAL. Every value is checked before anything is saved.
     * Answers with the updated row.
     */
    public function setHours(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);

        $course = strtoupper($params['code'] ?? '');
        $body   = $request->getBody();

        foreach (['lecture_hours', 'coursework_hours', 'students', 'tal_code', 'tal_share'] as $key) {
            if (!array_key_exists($key, $body)) {
                $response->json(['success' => false, 'message' => 'Send lecture_hours, coursework_hours, students, tal_code and tal_share (null for the default).'], 400);
                return;
            }
        }

        // Hours a week: null, or 0 to 40 in steps of half an hour.
        $lecture    = $this->hoursValue($body['lecture_hours']);
        $coursework = $this->hoursValue($body['coursework_hours']);
        if ($lecture === false || $coursework === false) {
            $response->json(['success' => false, 'message' => 'Hours a week must be a number from 0 to 40, in steps of 0.5.'], 400);
            return;
        }

        // Students: null, or a whole number from 0 to 2000.
        $students = null;
        if ($body['students'] !== null) {
            $students = filter_var($body['students'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2000]]);
            if ($students === false) {
                $response->json(['success' => false, 'message' => 'Students must be a whole number from 0 to 2000.'], 400);
                return;
            }
        }

        $model = new CourseWorkloadModel();
        $row   = $model->course($term, $course);
        if ($row === null) {
            $response->json(['success' => false, 'message' => 'Course not found in the matrix.'], 404);
            return;
        }

        // The TAL/TI lecturer: none (null or ""), or an active junior with a
        // share. A share without a TAL, or a TAL without a share, is refused.
        $tal   = strtoupper(is_string($body['tal_code']) ? trim($body['tal_code']) : '');
        $share = $body['tal_share'];
        if ($tal === '') {
            if ($share !== null) {
                $response->json(['success' => false, 'message' => 'A share needs a TAL/TI lecturer.'], 400);
                return;
            }
        } else {
            $person = $this->findPerson($model->roster(), $tal);
            if ($person === null || !$person['active']) {
                $response->json(['success' => false, 'message' => 'The TAL/TI lecturer must be an active junior staff member.'], 400);
                return;
            }
            // A pause means no NEW work: refuse a paused person unless they
            // are already this course's TAL (then other fields can still be edited).
            if ($person['paused'] && $row['tal'] !== $tal) {
                $response->json(['success' => false, 'message' => $tal . ' is temporarily paused.'], 409);
                return;
            }
            // Share: 0.05 to 1, at most two decimals (0.3 = 30 % of the lectures).
            if (!(is_int($share) || is_float($share)) || $share < 0.05 || $share > 1 || round($share, 2) != $share) {
                $response->json(['success' => false, 'message' => 'The TAL share must be a number from 0.05 to 1 (for example 0.3).'], 400);
                return;
            }
        }

        (new AllocationWriter())->setHours($course, [
            'lecture_hours'    => $lecture,
            'coursework_hours' => $coursework,
            'students'         => $students,
            'tal_code'         => $tal === '' ? null : $tal,
            'tal_share'        => $tal === '' ? null : (float) $share,
        ], $_SESSION['staff_code']);

        $response->json(['success' => true, 'course' => $model->course($term, $course), 'matrix' => $this->matrix($term)]);
    }

    /**
     * PUT /workload/courses/{code}/target: how many instructors a course
     * needs. {"target": 3} sets it; {"target": null} goes back to the default
     * (WorkloadRules::DEFAULT_TARGET). Answers with the row's new target.
     */
    public function setTarget(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);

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
        if ($this->findRow($model->courses($term), $course) === null) {
            $response->json(['success' => false, 'message' => 'Course not found in the matrix.'], 404);
            return;
        }

        (new AllocationWriter())->setTarget($course, $target, $_SESSION['staff_code']);
        $response->json([
            'success'           => true,
            'target'            => $target ?? WorkloadRules::DEFAULT_TARGET,
            'target_is_default' => $target === null,
            'matrix'            => $this->matrix($term),
        ]);
    }

    /**
     * POST /workload/courses/{code}/copy-settings: "Copy settings from last
     * time" for one course (AllocationWriter::copySettings()). What the
     * Coordinator set the last time it ran is copied; nobody is allocated.
     * Answers with the row after the copy, the term it came from, and any
     * notes (a TAL left out).
     */
    public function copyOne(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);

        $course = strtoupper($params['code'] ?? '');
        $model  = new CourseWorkloadModel();
        $row    = $model->course($term, $course);
        if ($row === null) {
            $response->json(['success' => false, 'message' => 'Course not found in the matrix.'], 404);
            return;
        }
        // copy_from is null when no earlier term set anything for it.
        if ($row['copy_from'] === null) {
            $response->json(['success' => false, 'message' => 'Nothing was set for ' . $course . ' in an earlier semester, so there is nothing to copy.'], 409);
            return;
        }

        $result = (new AllocationWriter())->copySettings($course, $_SESSION['staff_code']);
        $response->json([
            'success' => true,
            'course'  => $model->course($term, $course),
            'from'    => $result['copied'][$course],
            'notes'   => $result['notes'],
            'matrix'  => $this->matrix($term),
        ]);
    }

    /**
     * POST /workload/courses/copy-settings: the same for every course of the
     * current term, in one transaction. Answers with every row after the
     * copy, which courses were copied (and from which term), which had
     * nothing to copy, and any notes.
     */
    public function copyAll(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }

        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);

        $model = new CourseWorkloadModel();
        if (array_filter(array_column($model->courses($term), 'copy_from')) === []) {
            $response->json(['success' => false, 'message' => 'No earlier semester has settings to copy.'], 409);
            return;
        }

        $result = (new AllocationWriter())->copySettings(null, $_SESSION['staff_code']);
        $response->json([
            'success' => true,
            'courses' => $model->courses($term),
            'copied'  => $result['copied'],
            'nothing' => $result['nothing'],
            'notes'   => $result['notes'],
            'matrix'  => $this->matrix($term),
        ]);
    }

    /**
     * GET /workload/allocations/suggestion: "Suggest allocation"
     * (AllocationSuggester::plan()): people for the courses below target,
     * then moves that even out the load. Advice only: nothing is saved; each
     * step the Coordinator applies is an ordinary assign or move. Read only,
     * so no lock.
     *   {steps: [{kind: 'fill', course, to} | {kind: 'move', course, from, to}], unfilled: [{course, missing}], untyped: [codes]}
     */
    public function suggestion(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $model   = new CourseWorkloadModel();
        $courses = $model->courses($term);
        $covers  = (new CoverModel())->forTerm($term, $courses);   // the loads the page shows
        $response->json(['success' => true] + AllocationSuggester::plan($model->roster(), $courses, $covers));
    }

    /** POST /workload/staff/{code}/pause: no new allocations or duties for this person for now. */
    public function pause(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $this->lock($response);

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

        if (!(new AllocationWriter())->pause($code, $reason === '' ? null : $reason, $_SESSION['staff_code'])) {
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
        $this->lock($response);

        $code  = strtoupper($params['code'] ?? '');
        $model = new CourseWorkloadModel();
        if ($this->findPerson($model->roster(), $code) === null) {
            $response->json(['success' => false, 'message' => 'Not a junior staff member.'], 400);
            return;
        }

        if (!(new AllocationWriter())->unpause($code)) {
            $response->json(['success' => false, 'message' => $code . ' is not paused.'], 404);
            return;
        }
        $response->json(['success' => true]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * The matrix as it is now, for a write's answer: every row of $term
     * (CourseWorkloadModel::courses()) and what the page draws from the load
     * rules (WorkloadRules::matrixState(): each person's load and band, the
     * median, why each person may not join each course). The page replaces
     * its rows and state with it, so it never works these out itself.
     */
    private function matrix(array $term): ?array
    {
        // Worked out AFTER the change was committed and the people were
        // told: if this fails, the change still stands, so the answer must
        // still say so (null: the page asks for a reload); the error goes to
        // the PHP log.
        try {
            $model   = new CourseWorkloadModel();
            $courses = $model->courses($term);
            return ['courses' => $courses, 'state' => WorkloadRules::matrixState($model->roster(), $courses, (new CoverModel())->forTerm($term, $courses))];
        } catch (\Throwable $e) {
            error_log('matrix state after a saved change: ' . $e->getMessage());
            return null;
        }
    }


    /**
     * An hours-a-week value from the body: null stays null (the default), a
     * number from 0 to 40 in steps of 0.5 becomes a float, anything else is
     * false. JSON numbers arrive as int or float; a string is refused.
     */
    private function hoursValue($value)
    {
        if ($value === null) {
            return null;
        }
        if (!(is_int($value) || is_float($value)) || $value < 0 || $value > 40) {
            return false;
        }
        // Steps of half an hour: twice the value must be a whole number.
        if (floor($value * 2) != $value * 2) {
            return false;
        }
        return (float) $value;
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

    /** "CS2201 (Practicals)", for messages. */
    private function label(array $row): string
    {
        return $row['code'] . ' (' . WorkloadRules::typeLabel($row['type']) . ')';
    }

    /**
     * Why $person may not join $row, as a sentence for the 409, or '' if they
     * may: the course has no type yet, they are already on it, or the same
     * blockReason() the browser shows.
     */
    private function cannotJoin(array $person, array $row, array $load): string
    {
        if ($row['type'] === null) {
            return 'Choose ' . $row['code'] . "'s type first: until it has one, its hours are not known.";
        }
        if (in_array($person['code'], $row['instructors'], true)) {
            return $person['code'] . ' is already on ' . $this->label($row) . '.';
        }
        $why = WorkloadRules::blockReason($person, $row, WorkloadRules::medianHours($load));
        if ($why !== '') {
            return $person['code'] . " can't be assigned: " . lcfirst($why) . '.';
        }
        return '';
    }
}
