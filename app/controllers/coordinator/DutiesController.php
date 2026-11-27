<?php

namespace app\controllers\coordinator;

use app\core\Controller;
use app\core\Database;
use app\core\Request;
use app\core\Response;
use app\core\WorkloadPrototypeData;
use app\models\DutyModel;
use app\services\DutyAllocator;
use PDO;

// DutiesController (Coordinator only): the JSON writes behind Workload →
// This week, the duty board. js/scheduler.js calls these with fetch().
//
//   POST   /workload/duties/allocate-week      allocateWeek()  leave covers first, then fill every short duty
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
// The browser previews the same rules (scheduler.js), but this is where they
// are enforced: anyone can call these URLs directly.
//
// A duty dated before today is history: it can't be changed (409), and
// Auto-allocate only looks at today and later.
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
        $this->lock($response);
        $duty = $this->openDuty($response, $params['id'] ?? '');

        $alloc  = DutyAllocator::load($duty['date'], $duty['date']);
        $result = $alloc->evaluate($alloc->duty($duty['id']));

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $this->addPicks($pdo, $alloc, $duty['id'], $result['picked'], 'auto', '');
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, [$duty['id']], [
            'results' => [['duty_id' => $duty['id']] + $result],
        ]);
    }

    /**
     * POST /workload/duties/allocate-week: the whole week in one go, today
     * and later only.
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
        $this->lock($response);

        $week  = WorkloadPrototypeData::week();
        $today = date('Y-m-d');
        $from  = max($today, $week['from']);

        // The duties to work on, in date/time order. Empty if the week is over.
        $ids = [];
        if ($from <= $week['to']) {
            foreach ((new DutyModel())->between($from, $week['to']) as $d) {
                $ids[] = $d['id'];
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
        } catch (\Throwable $e) {
            $pdo->rollBack();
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
        } catch (\Throwable $e) {
            $pdo->rollBack();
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
        } catch (\Throwable $e) {
            $pdo->rollBack();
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
        } catch (\Throwable $e) {
            $pdo->rollBack();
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
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $this->saveFailed($response);
            return;
        }

        $this->respond($response, [$duty['id']], [
            'results' => [['duty_id' => $duty['id']] + $result],
            'removed' => [['duty_id' => $duty['id'], 'code' => $code, 'note' => $note]],
        ]);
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
        return $duty;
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
