<?php

namespace app\controllers\coordinator;

use app\core\Controller;
use app\core\Database;
use app\core\Request;
use app\core\Response;
use app\core\WorkloadPrototypeData;
use app\models\DutyModel;
use app\models\CourseWorkloadModel;
use app\models\DutyRequestModel;
use app\models\RoomModel;
use app\models\TermModel;
use app\services\DutyAllocator;
use app\services\WorkloadNotifier;
use PDO;

// DutiesController (Coordinator only): the JSON writes behind Workload →
// Duties: the duty board and the lecturers' requests above it.
// js/scheduler.js calls these with fetch().
//
//   POST   /workload/duties                    add()           {course_code, title, date, start_hour,
//                                                                duration_hours, headcount, room_code?}
//                                                               a duty added by hand (no request behind it)
//   POST   /workload/duties/{id}/cancel        cancel()        {scope: 'one' | 'series'}  call off an upcoming duty
//   POST   /workload/requests/approve          approve()       {ids: […]}  turn requests into duties and fill them
//   POST   /workload/requests/{id}/reject      reject()        {note?}     say no, with a reason
//   POST   /workload/duties/allocate-week      allocateWeek()  {week?}  leave covers first, then fill every short duty
//   POST   /workload/duties/{id}/fill          fill()          fill one duty
//   POST   /workload/duties/{id}/staff         addStaff()      {staff_code}  add by hand (overrides the rules)
//   DELETE /workload/duties/{id}/staff/{code}  removeStaff()   take someone off by hand
//   POST   /workload/duties/{id}/cover         cover()         {staff_code}  swap them for their leave cover
//   POST   /workload/duties/{id}/replace       replace()       {staff_code}  drop someone with a problem, pick a replacement
//
// Every action, in this order:
//   1. guardJson(): only the Coordinator (401 for everyone else);
//   2. lock(): GET_LOCK('staffsync_duties') so two allocations can't run at
//      the same time and put the same person on two duties (decision D7).
//      MariaDB releases the lock when the request ends and PHP closes the
//      connection, so no RELEASE_LOCK is needed;
//   3. checks: 404 no such duty / not on it, 409 past duty / already on it /
//      no usable cover / nothing to replace them for, 400 a bad body;
//   4. DutyAllocator::load(): the rules, with everything read AFTER taking
//      the lock, so nobody else can change it while this request decides;
//   5. the writes, inside ONE transaction: all saved, or none;
//   6. respond(): the duties it touched, re-read from the database, plus
//      what happened ({results, removed, swaps, warnings}).
//   7. after the commit, WorkloadNotifier::flush() tells the people
//      affected (a rollback discards the messages instead).
// The browser previews the same rules (scheduler.js), but this is where they
// are enforced: anyone can call these URLs directly.
//
// A duty dated before today is history: it can't be changed (409), the
// board doesn't show it, and Auto-allocate only looks at today and later.
//
// SEMESTER TERMS (Phase 8): every action works in the CURRENT term only.
// currentTerm() answers 409 "No semester is published" before anything else
// when there is none; openDuty() answers 409 for a duty of another term (one
// dated in the future is still refused); Auto-allocate leaves other terms'
// duties alone; new duties and approved requests go into the current term
// (DutyModel / DutyRequestModel). The models refuse the same things again, so
// a mistake here could not change a past term either.
// Response::json() exits, so nothing after a json() call runs; the `return`
// after each one is only there to make that visible.
class DutiesController extends Controller
{
    /** POST /workload/duties/{id}/fill: add the best people to one duty. */
    public function fill(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);
        $duty = $this->openDuty($response, $params['id'] ?? '');

        $alloc  = DutyAllocator::load($duty['date'], $duty['date']);
        $result = $alloc->evaluate($alloc->duty($duty['id']));

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $this->addPicks($pdo, $alloc, $duty['id'], $result['picked'], 'auto', '');
            $pdo->commit();
            WorkloadNotifier::flush();      // saved: now tell the people affected
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();    // nothing saved: tell nobody
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, [$duty['id']], [
            'results' => [['duty_id' => $duty['id']] + $result],
        ]);
    }

    /**
     * POST /workload/duties/allocate-week {week?}: the whole week in one go,
     * today and later only. `week` is the Monday of the week on the board
     * ('YYYY-MM-DD'); without it, the current week.
     *   1. Covers first: anyone on a duty who is on leave that day is swapped
     *      for the cover they named, if that cover can take it.
     *   2. Then every duty with places left is filled, one after another in
     *      date and time order. One at a time on purpose: each pick counts
     *      towards the next duty's "fewest duties this week".
     */
    public function allocateWeek(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);

        $week = WorkloadPrototypeData::week();
        $asked = $this->text($request->getBody(), 'week');
        if ($asked !== '') {
            $monday = \DateTimeImmutable::createFromFormat('!Y-m-d', $asked);
            if ($monday === false || $monday->format('Y-m-d') !== $asked || $monday->format('N') !== '1') {
                $response->json(['success' => false, 'message' => 'week must be a Monday, as YYYY-MM-DD.'], 400);
                return;
            }
            $week = ['from' => $asked, 'to' => $monday->modify('+4 days')->format('Y-m-d')];
        }
        $today = date('Y-m-d');
        $from  = max($today, $week['from']);

        // The duties to work on, in date/time order. Empty if the week is over.
        $ids = [];
        if ($from <= $week['to']) {
            foreach ((new DutyModel())->between($from, $week['to']) as $d) {
                if ($d['term_id'] === $term['id']) {   // never another term's duty
                    $ids[] = $d['id'];
                }
            }
        }

        $alloc   = DutyAllocator::load($week['from'], $week['to']);
        $removed = [];
        $swaps   = [];
        $results = [];

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            // 1. Covers.
            foreach ($ids as $id) {
                foreach ($alloc->duty($id)['assigned'] as $code) {
                    $duty = $alloc->duty($id);      // re-read: a swap changes it
                    if (!$alloc->onLeave($code, $duty['date'])) {
                        continue;
                    }
                    $cover = $alloc->usableCover($code, $duty);
                    if ($cover !== null) {
                        $removed[] = $this->swapInCover($pdo, $alloc, $id, $code, $cover);
                        $swaps[]   = $code . ' → ' . $cover . ' on ' . $duty['course'];
                    }
                }
            }

            // 2. Fill.
            foreach ($ids as $id) {
                $duty = $alloc->duty($id);
                if (count($duty['assigned']) >= $duty['headcount']) {
                    continue;
                }
                $result = $alloc->evaluate($duty);
                $this->addPicks($pdo, $alloc, $id, $result['picked'], 'auto', '');
                $results[] = ['duty_id' => $id] + $result;
            }
            $pdo->commit();
            WorkloadNotifier::flush();      // saved: now tell the people affected
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();    // nothing saved: tell nobody
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, $ids, [
            'results' => $results,
            'removed' => $removed,
            'swaps'   => $swaps,
        ]);
    }

    /**
     * POST /workload/duties/{id}/staff {staff_code}: add someone by hand.
     * The Coordinator may override the rules, so this is allowed even if the
     * person is busy, on leave or already booked. The reasons come back as
     * warnings, and the board shows the problem on the duty.
     */
    public function addStaff(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);
        $duty = $this->openDuty($response, $params['id'] ?? '');
        $code = strtoupper($this->text($request->getBody(), 'staff_code'));

        if (!$this->isJunior($code)) {
            $response->json(['success' => false, 'message' => 'Not a junior staff member.'], 400);
            return;
        }
        if (in_array($code, $duty['assigned'], true)) {
            $response->json(['success' => false, 'message' => $code . ' is already on this duty.'], 409);
            return;
        }

        $alloc = DutyAllocator::load($duty['date'], $duty['date']);
        $why   = $alloc->reasonsAgainst($code, $alloc->duty($duty['id']));

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            (new DutyModel())->addAssignment($pdo, $duty, $code, 'manual', 'added by hand', $_SESSION['staff_code']);
            $pdo->commit();
            WorkloadNotifier::flush();      // saved: now tell the people affected
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();    // nothing saved: tell nobody
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, [$duty['id']], [
            'warnings' => $why ? [$code . ': ' . implode(' · ', $why)] : [],
        ]);
    }

    /** DELETE /workload/duties/{id}/staff/{code}: take someone off by hand. */
    public function removeStaff(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);
        $duty = $this->openDuty($response, $params['id'] ?? '');
        $code = strtoupper($params['code'] ?? '');

        if (!in_array($code, $duty['assigned'], true)) {
            $response->json(['success' => false, 'message' => $code . ' is not on this duty.'], 404);
            return;
        }

        $note = 'removed by hand';
        $pdo  = Database::getConnection();
        $pdo->beginTransaction();
        try {
            (new DutyModel())->removeAssignment($pdo, $duty, $code, $note, $_SESSION['staff_code']);
            $pdo->commit();
            WorkloadNotifier::flush();      // saved: now tell the people affected
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();    // nothing saved: tell nobody
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, [$duty['id']], [
            'removed' => [['duty_id' => $duty['id'], 'code' => $code, 'note' => $note]],
        ]);
    }

    /**
     * POST /workload/duties/{id}/cover {staff_code}: the "Use <cover>" button.
     * staff_code is the person on leave; they are swapped for the cover they
     * named, if that cover can take the duty.
     */
    public function cover(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);
        $duty = $this->openDuty($response, $params['id'] ?? '');
        $code = strtoupper($this->text($request->getBody(), 'staff_code'));

        if (!in_array($code, $duty['assigned'], true)) {
            $response->json(['success' => false, 'message' => $code . ' is not on this duty.'], 404);
            return;
        }

        $alloc = DutyAllocator::load($duty['date'], $duty['date']);
        $cover = $alloc->usableCover($code, $alloc->duty($duty['id']));
        if ($cover === null) {
            $response->json(['success' => false, 'message' => 'No usable cover for ' . $code . ' on this duty. Use Replace instead.'], 409);
            return;
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $removed = $this->swapInCover($pdo, $alloc, $duty['id'], $code, $cover);
            $pdo->commit();
            WorkloadNotifier::flush();      // saved: now tell the people affected
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();    // nothing saved: tell nobody
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, [$duty['id']], [
            'removed' => [$removed],
            'swaps'   => [$code . ' → ' . $cover . ' on ' . $duty['course']],
        ]);
    }

    /**
     * POST /workload/duties/{id}/replace {staff_code}: someone on the duty
     * can't do it and has no usable cover. Take them off (the note says why)
     * and let the rules pick a replacement.
     */
    public function replace(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);
        $duty = $this->openDuty($response, $params['id'] ?? '');
        $code = strtoupper($this->text($request->getBody(), 'staff_code'));

        if (!in_array($code, $duty['assigned'], true)) {
            $response->json(['success' => false, 'message' => $code . ' is not on this duty.'], 404);
            return;
        }

        // Only someone with a problem can be replaced (the board shows the
        // Replace button only for them). For anyone else the rules would just
        // pick the same person again, so the right action is a plain remove.
        $alloc    = DutyAllocator::load($duty['date'], $duty['date']);
        $problems = $alloc->problems($alloc->duty($duty['id']));
        if (!isset($problems[$code])) {
            $response->json(['success' => false, 'message' => 'Nothing is wrong with ' . $code . ' on this duty. Remove them by hand instead.'], 409);
            return;
        }
        $note = $problems[$code] . ' — replaced';

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            (new DutyModel())->removeAssignment($pdo, $duty, $code, $note, $_SESSION['staff_code']);
            $alloc->remove($duty['id'], $code);

            // Picked AFTER the removal, so the rules fill the place they left.
            $result = $alloc->evaluate($alloc->duty($duty['id']));
            $this->addPicks($pdo, $alloc, $duty['id'], $result['picked'], 'replacement', 'replacing ' . $code);
            $pdo->commit();
            WorkloadNotifier::flush();      // saved: now tell the people affected
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();    // nothing saved: tell nobody
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, [$duty['id']], [
            'results' => [['duty_id' => $duty['id']] + $result],
            'removed' => [['duty_id' => $duty['id'], 'code' => $code, 'note' => $note]],
        ]);
    }


    /**
     * POST /workload/duties: a duty added by hand, with no lecturer request
     * behind it. Body:
     *   {course_code, title, date, start_hour, duration_hours, headcount, room_code?}
     * It is saved with nobody on it; the Coordinator then uses Fill, + or
     * Auto-allocate as for any other duty. The "requested by" lecturer is the
     * course's lecturer in charge (or the Coordinator, if it has none).
     */
    public function add(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $body = $request->getBody();

        // Every check first; nothing is saved unless all of them pass.
        $courseCode = strtoupper($this->text($body, 'course_code'));
        $course = (new CourseWorkloadModel())->course($term, $courseCode);
        if ($course === null) {
            $response->json(['success' => false, 'message' => 'Pick a course of this semester.'], 400);
            return;
        }

        $title = $this->text($body, 'title');
        if (mb_strlen($title) < 3 || mb_strlen($title) > 150) {
            $response->json(['success' => false, 'message' => 'The title must be 3 to 150 characters.'], 400);
            return;
        }

        $date = $this->text($body, 'date');
        $day  = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($day === false || $day->format('Y-m-d') !== $date
            || DutyAllocator::weekdayKey($date) === null || $date < date('Y-m-d')) {
            $response->json(['success' => false, 'message' => 'Pick a weekday from today on.'], 400);
            return;
        }

        $why = $this->timeProblem($body['start_hour'] ?? null, $body['duration_hours'] ?? null);
        if ($why !== '') {
            $response->json(['success' => false, 'message' => $why], 400);
            return;
        }
        $start    = (int) $body['start_hour'];
        $duration = (int) $body['duration_hours'];

        $headcount = filter_var($body['headcount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
        if ($headcount === false) {
            $response->json(['success' => false, 'message' => 'People needed must be a whole number from 1 to 20.'], 400);
            return;
        }

        $room = strtoupper($this->text($body, 'room_code'));
        if ($room !== '' && !(new RoomModel())->exists($room)) {
            $response->json(['success' => false, 'message' => 'No room ' . $room . '.'], 400);
            return;
        }

        $this->lock($response);
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $duty = (new DutyModel())->create($pdo, [
                'request_id'     => null,
                'requester'      => $course['lecturer'] !== '' ? $course['lecturer'] : $_SESSION['staff_code'],
                'course'         => $course['code'],
                'title'          => $title,
                'room'           => $room,
                'date'           => $date,
                'start_hour'     => $start,
                'duration_hours' => $duration,
                'headcount'      => $headcount,
                'week_no'        => 1,
                'weeks'          => 1,
            ], $_SESSION['staff_code']);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, [$duty['id']], []);
    }

    /**
     * POST /workload/duties/{id}/cancel {scope}: an upcoming duty is called
     * off. scope 'one' (the default) cancels this duty only; 'series'
     * cancels it and every later week of the same request.
     * Each cancelled duty: a 'cancelled' History row for everyone on it,
     * then the duty is deleted (DutyModel::cancel()). The people on it and
     * the lecturer who asked for it are told.
     */
    public function cancel(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $this->lock($response);
        $duty  = $this->openDuty($response, $params['id'] ?? '');
        $scope = $this->text($request->getBody(), 'scope');
        if ($scope === '') {
            $scope = 'one';
        }
        if (!in_array($scope, ['one', 'series'], true)) {
            $response->json(['success' => false, 'message' => "scope must be 'one' or 'series'."], 400);
            return;
        }

        // Which duties: this one, or this one and the later weeks of its request.
        $model = new DutyModel();
        $ids = [$duty['id']];
        if ($scope === 'series' && $duty['series'] !== null) {
            $ids = $model->seriesFrom($duty['series'], $duty['date']);
        }

        $cancelled = [];
        $removed   = [];
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            foreach ($ids as $id) {
                $d = $model->find($id);
                foreach ($model->cancel($pdo, $d, $_SESSION['staff_code']) as $code) {
                    $removed[] = ['duty_id' => $id, 'code' => $code, 'note' => 'duty cancelled', 'how' => 'cancelled'];
                }
                $cancelled[] = $d;
                WorkloadNotifier::queue($d['requester'], 'Duty cancelled',
                    WorkloadNotifier::dutyLine($d) . ' — cancelled by the Workload Coordinator', 'warning');
            }
            $pdo->commit();
            WorkloadNotifier::flush();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();
            $this->saveFailed($response);
            return;
        }

        // The duties are gone, so the answer is what they WERE (for History)
        // and their ids (for the board to drop).
        $response->json([
            'success'   => true,
            'cancelled' => array_column($cancelled, 'id'),
            'snapshots' => $cancelled,
            'removed'   => $removed,
        ]);
    }

    /**
     * POST /workload/requests/approve {ids: […]}: turns each pending request
     * into its dated duties (one per date the sender ticked, from today on)
     * and fills them:
     *   1. the staff the lecturer named go on first, even if the rules would
     *      reject them (the board then shows the problem with its usual fix);
     *   2. the open places are filled by the allocator, one duty after
     *      another, so each pick counts towards the next.
     * A request that is no longer pending, or has no date left from today on,
     * is skipped, with a message. The sender and the lecturer it is for are
     * both told. All of it in one transaction.
     */
    public function approve(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $ids = $request->getBody()['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || array_filter($ids, fn($id) => !is_string($id)) !== []) {
            $response->json(['success' => false, 'message' => 'Send the ids of the requests to approve.'], 400);
            return;
        }
        $this->lock($response);

        // The allocator needs every week the requests run in.
        $requests = (new DutyRequestModel())->pending();
        $wanted   = array_values(array_filter($requests, fn($r) => in_array($r['id'], $ids, true)));
        $from = date('Y-m-d');
        $to   = $from;
        foreach ($wanted as $r) {
            foreach ($r['dates'] as $date) {
                $from = min($from, $date);
                $to   = max($to, $date);
            }
        }
        $alloc = DutyAllocator::load($from, $to);

        $model    = new DutyModel();
        $reqModel = new DutyRequestModel();
        $created  = [];
        $results  = [];
        $approved = [];
        $skipped  = [];

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            foreach ($ids as $id) {
                $req = $reqModel->lockPending($id);
                if ($req === null) {
                    $skipped[] = 'A request was already decided, so it was skipped.';
                    continue;
                }
                // Only the dates from today to the end of the semester, on a
                // weekday. A date that has passed while the request waited, or
                // one after the semester (the panel refuses those; an old
                // request may still have one), is simply not booked.
                $semesterEnd = $term['end'];
                $dates = array_values(array_filter($req['dates'],
                    fn($d) => $d >= date('Y-m-d') && $d <= $semesterEnd && DutyAllocator::weekdayKey($d) !== null));
                if ($dates === []) {
                    $skipped[] = $req['duty'] . ' has no date left between today and the end of the semester, so it was skipped.';
                    continue;
                }
                if (count($dates) < count($req['dates'])) {
                    $skipped[] = $req['duty'] . ': ' . (count($req['dates']) - count($dates)) . ' of its dates had passed or fall after the semester, so only '
                        . count($dates) . ' ' . (count($dates) === 1 ? 'was' : 'were') . ' booked.';
                }

                foreach ($dates as $k => $date) {
                    $duty = $model->create($pdo, [
                        'request_id'     => $req['id'],
                        'requester'      => $req['requester'],
                        'course'         => $req['course'],
                        'title'          => $req['duty'],
                        'room'           => $req['room'],
                        'date'           => $date,
                        'start_hour'     => $req['start_hour'],
                        'duration_hours' => $req['duration_hours'],
                        'headcount'      => $req['headcount'],
                        'week_no'        => $k + 1,          // "date 2 of 3" on the board
                        'weeks'          => count($dates),
                    ], $_SESSION['staff_code']);
                    $alloc->addDuty($duty);

                    // 1. The named staff, first.
                    foreach ($req['requested_staff'] as $code) {
                        $model->addAssignment($pdo, $alloc->duty($duty['id']), $code, 'requested', 'named by ' . $req['requester'], $_SESSION['staff_code']);
                        $alloc->apply($duty['id'], $code);
                    }
                    // 2. The open places.
                    $result = $alloc->evaluate($alloc->duty($duty['id']));
                    $this->addPicks($pdo, $alloc, $duty['id'], $result['picked'], 'auto', '');

                    $created[] = $duty['id'];
                    $results[] = ['duty_id' => $duty['id']] + $result;
                }

                $reqModel->markApproved($pdo, $req['id'], $_SESSION['staff_code']);
                $approved[] = $req['id'];
                $this->tellRequester($req, 'Duty request approved',
                    $req['duty'] . ' · ' . $req['course'] . ': ' . count($dates) . ' dut' . (count($dates) === 1 ? 'y' : 'ies') . ' scheduled', 'success');
            }
            $pdo->commit();
            WorkloadNotifier::flush();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, $created, [
            'results'  => $results,
            'approved' => $approved,
            'skipped'  => $skipped,
        ]);
    }

    /**
     * POST /workload/requests/{id}/reject {note?}: says no to a pending
     * request. The note (up to 255 characters) is the reason the lecturer is
     * told. 404 if the request is not pending.
     */
    public function reject(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $id   = $params['id'] ?? '';
        $note = $this->text($request->getBody(), 'note');
        if (mb_strlen($note) > 255) {
            $response->json(['success' => false, 'message' => 'The reason must be 255 characters or fewer.'], 400);
            return;
        }

        $model = new DutyRequestModel();
        $req   = $model->find($id);
        if ($req === null || !$model->reject($id, $_SESSION['staff_code'], $note === '' ? null : $note)) {
            $response->json(['success' => false, 'message' => 'That request is not waiting for a decision.'], 404);
            return;
        }

        $this->tellRequester($req, 'Duty request rejected',
            $req['duty'] . ' · ' . $req['course'] . ($note === '' ? '' : ': ' . $note), 'warning');
        WorkloadNotifier::flush();

        $response->json(['success' => true, 'rejected' => $id]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Takes the board lock, waiting up to 5 seconds. If another allocation
     * still holds it, answers 409 (and json() ends the request).
     */
    private function lock(Response $response): void
    {
        $got = Database::getConnection()->query("SELECT GET_LOCK('staffsync_duties', 5)")->fetchColumn();
        if ((int) $got !== 1) {
            $response->json(['success' => false, 'message' => 'Someone else is allocating right now. Try again.'], 409);
        }
    }

    /**
     * The duty with this id, if it exists and is not in the past. Otherwise
     * answers 404 / 409 (and json() ends the request).
     */
    private function openDuty(Response $response, string $id): array
    {
        $duty = (new DutyModel())->find($id);
        if ($duty === null) {
            $response->json(['success' => false, 'message' => 'Duty not found.'], 404);
        }
        if ($duty['date'] < date('Y-m-d')) {
            $response->json(['success' => false, 'message' => 'That duty is in the past.'], 409);
        }
        if ($duty['term_id'] !== (TermModel::current()['id'] ?? null)) {
            $response->json(['success' => false, 'message' => 'That duty belongs to ' . $duty['term_label'] . ', not the current semester.'], 409);
        }
        return $duty;
    }

    /**
     * The term every action works in: the current one. With no published
     * term this answers 409 (TermModel::assertWritable()'s message) and
     * returns null.
     */
    private function currentTerm(Response $response): ?array
    {
        $term = TermModel::current();
        try {
            TermModel::assertWritable($term);
        } catch (\DomainException $e) {
            $response->json(['success' => false, 'message' => $e->getMessage()], 409);
            return null;
        }
        return $term;
    }

    /** Saves each picked person onto the duty and into the allocator's copy. */
    private function addPicks(PDO $pdo, DutyAllocator $alloc, string $dutyId, array $picked, string $how, string $note): void
    {
        $model = new DutyModel();
        foreach ($picked as $code) {
            $model->addAssignment($pdo, $alloc->duty($dutyId), $code, $how, $note, $_SESSION['staff_code']);
            $alloc->apply($dutyId, $code);
        }
    }

    /**
     * Swaps $code (on leave) for $cover on one duty: off with "Sick leave —
     * covered by MEQ", on with "covering MKO (Sick leave)". The same notes
     * scheduler.js writes. Returns the `removed` entry for the response.
     */
    private function swapInCover(PDO $pdo, DutyAllocator $alloc, string $dutyId, string $code, string $cover): array
    {
        $model  = new DutyModel();
        $duty   = $alloc->duty($dutyId);
        $reason = $alloc->leaveReason($code, $duty['date']);
        $offNote = ($reason !== '' ? $reason : 'On leave') . ' — covered by ' . $cover;
        $onNote  = 'covering ' . $code . ($reason !== '' ? ' (' . $reason . ')' : '');

        $model->removeAssignment($pdo, $duty, $code, $offNote, $_SESSION['staff_code']);
        $alloc->remove($dutyId, $code);
        $model->addAssignment($pdo, $alloc->duty($dutyId), $cover, 'cover', $onNote, $_SESSION['staff_code']);
        $alloc->apply($dutyId, $cover);

        return ['duty_id' => $dutyId, 'code' => $code, 'note' => $offNote];
    }

    /**
     * The answer to every successful action: the duties it touched, fresh
     * from the database, plus $extra. Empty lists are left out.
     */
    private function respond(Response $response, array $dutyIds, array $extra): void
    {
        $model  = new DutyModel();
        $duties = [];
        foreach ($dutyIds as $id) {
            $duty = $model->find($id);
            if ($duty !== null) {
                $duties[] = $duty;
            }
        }

        $out = ['success' => true, 'duties' => $duties];
        foreach ($extra as $key => $list) {
            if ($list !== []) {
                $out[$key] = $list;
            }
        }
        $response->json($out);
    }

    /** Is $code an active or inactive junior on the roster? (Any junior can be added by hand.) */
    private function isJunior(string $code): bool
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT 1 FROM staff
             WHERE code = :code AND role = 'academic_staff' AND academic_rank = 'junior'
               AND status IN ('active', 'inactive')"
        );
        $stmt->execute(['code' => $code]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Why this start hour and length can't be a duty, or '' if they can.
     * The teaching day (DutyModel): from 8 AM, ending by 5 PM, never through
     * the 12-1 lunch break. Whole hours only.
     */
    private function timeProblem($start, $duration): string
    {
        $start    = filter_var($start, FILTER_VALIDATE_INT);
        $duration = filter_var($duration, FILTER_VALIDATE_INT);
        if ($start === false || $duration === false || $duration < 1) {
            return 'Pick a start time and a length in whole hours.';
        }
        if ($start < DutyModel::DAY_START || $start + $duration > DutyModel::DAY_END) {
            return 'Duties run between 8:00 and 17:00.';
        }
        if ($start < DutyModel::LUNCH + 1 && $start + $duration > DutyModel::LUNCH) {
            return "Duties can't run through the 12–1 lunch break.";
        }
        return '';
    }

    /**
     * Queues the same message for a request's sender and the lecturer it is
     * for (once if they are the same person: the lecturer sent it).
     */
    private function tellRequester(array $req, string $title, string $line, string $type): void
    {
        foreach (array_unique([$req['requester'], $req['sent_by']]) as $code) {
            WorkloadNotifier::queue($code, $title, $line, $type);
        }
    }

    private function saveFailed(Response $response): void
    {
        $response->json(['success' => false, 'message' => 'Could not save. Nothing was changed.'], 500);
    }

    /** A trimmed string from the JSON body, or '' if it is missing or not a string. */
    private function text(array $body, string $key): string
    {
        return is_string($body[$key] ?? null) ? trim($body[$key]) : '';
    }
}
