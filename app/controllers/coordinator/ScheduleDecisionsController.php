<?php

namespace app\controllers\coordinator;

use app\controllers\WorkloadGuards;
use app\core\Clock;
use app\core\Controller;
use app\core\Request;
use app\core\Response;
use app\core\Database;
use app\models\AcademicCalendar;
use app\models\CourseWorkloadModel;
use app\models\DutyModel;
use app\models\ScheduleRequestModel;
use app\services\DutyAllocator;
use app\services\WorkloadNotifier;

// ScheduleDecisionsController (Coordinator only): the answer to the staff's
// schedule requests (extra weekly sessions, sent from their Timetable tab),
// in Workload → Duties under "Session requests". Phase C.
//
//   GET  /workload/schedule-requests/{id}/rooms?starts_on=…  rooms()    the rooms for that start week
//   POST /workload/schedule-requests/{id}/approve            approve()  {room_code, starts_on, headcount}
//                                                                       -> {request, duties, state, extra}
//   POST /workload/schedule-requests/{id}/reject             reject()   {note}
// and, on the board, for the duties an approval made (Phase C2):
//   GET  /workload/duties/{id}/suggest                       suggest()  who to put on it, saving nothing
//   POST /workload/duties/{id}/confirm                       confirm()  {codes, scope: 'one' | 'series'}
//
// The rules are in ScheduleRequestModel and DutyAllocator; this checks who
// is asking, takes the board lock for every write (a duty approval and a
// schedule approval both book rooms and people, so they never run at the
// same time) and tells the people affected after the commit.
//
// Why Fill works differently on these duties: an extra session repeats every
// week, and the course's own instructors should take it if they can. So the
// board asks for a suggestion first (the course's instructors first, then
// the fewest duties that week, DutyAllocator::ranked()), the Coordinator
// ticks or unticks, and confirms for this week only or every remaining week.
class ScheduleDecisionsController extends Controller
{
    use WorkloadGuards;
    use DutyResponses;

    /** The duty board's lock (DutyDecisionsController): rooms are booked by both. */
    private const LOCK_NAME = 'staffsync_duties';
    private const LOCK_BUSY = 'Someone else is allocating right now. Try again.';

    /**
     * GET …/{id}/rooms?starts_on=YYYY-MM-DD: the start weeks the request may
     * have and, for the one picked (the first when none is sent), how many
     * sessions it gets and every room of the right kind, free or why not.
     */
    public function rooms(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $model = new ScheduleRequestModel();
        $req   = $model->find($params['id'] ?? '');
        if ($req === null || $req['term_id'] !== $term['id'] || $req['status'] !== 'pending') {
            $response->json(['success' => false, 'message' => 'That request is not waiting for a decision.'], 404);
            return;
        }

        $weeks = ScheduleRequestModel::startWeeks($term, $req['weeks']);
        if ($weeks === []) {
            $response->json(['success' => false, 'message' => 'No teaching week is left this semester.'], 409);
            return;
        }
        $startsOn = (string) ($request->getBody()['starts_on'] ?? '');
        if (!in_array($startsOn, array_column($weeks, 'monday'), true)) {
            $startsOn = $weeks[0]['monday'];
        }
        $dates = ScheduleRequestModel::occurrences($term, $startsOn, $req['weeks'], $req['slots']);

        $response->json([
            'success'   => true,
            'starts_on' => $startsOn,
            'weeks'     => $weeks,
            'dates'     => array_column($dates, 'date'),
            'rooms'     => $model->roomOptions($term, $req, $startsOn),
        ]);
    }

    /**
     * POST …/{id}/approve {room_code, starts_on, headcount}: approve it. Each
     * of its sessions from today on becomes a duty (headcount: the people
     * needed on each, at least the instructors it named; 0 for a lecture the
     * requester just teaches). The requester and the named instructors are told.
     */
    public function approve(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $body = $request->getBody();
        $room = $this->text($body, 'room_code');
        $from = $this->text($body, 'starts_on');
        if ($room === '' || $from === '') {
            $response->json(['success' => false, 'message' => 'Pick a start week and a room.'], 422);
            return;
        }
        $need = filter_var($body['headcount'] ?? 0, FILTER_VALIDATE_INT);
        if ($need === false) {
            $response->json(['success' => false, 'message' => 'People needed must be a whole number from 0 to 20.'], 422);
            return;
        }
        $this->lock($response);

        $result = (new ScheduleRequestModel())->approve($term, $params['id'] ?? '', $room, $from, $need, $_SESSION['staff_code']);
        if ($result['code'] === 200) {
            $r = $result['request'];
            WorkloadNotifier::queue($r['requester'], 'Schedule request approved',
                $this->line($r) . ' in ' . $r['room'] . ', from the week of '
                . (new \DateTimeImmutable($r['starts_on']))->format('D j M') . ' for ' . $r['weeks'] . ' week' . ($r['weeks'] === 1 ? '' : 's'),
                'success');
            WorkloadNotifier::flush();
            // Its sessions, for Who's free (schedulerData.extraSessions); the
            // board gets the duties themselves.
            $extra = array_values(array_filter(
                (new ScheduleRequestModel())->approvedBetween(AcademicCalendar::mondayOf(Clock::today()), '9999-12-31', $term),
                fn($x) => $x['request_id'] === $r['id']));
            $this->respond($response, $result['duties'], ['request' => $r, 'extra' => $extra]);
            return;
        }
        $this->reply($response, $result);
    }

    /**
     * GET /workload/duties/{id}/suggest: who to put on an extra session's
     * duty, best first, saving nothing. Only people free for this week's
     * session are listed (DutyAllocator::ranked(): the course's instructors
     * first, then the fewest duties that week); `weeks_free` says in how
     * many of the remaining weeks (this one included) each is free too.
     *   {need, weeks, people: [{code, name, course, duties, hours, weeks_free}], picked: [codes]}
     */
    public function suggest(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        [$duty, $series, $alloc] = $this->sessionDuty($response, $term, $params['id'] ?? '');

        $instructors = (new CourseWorkloadModel())->course($term, $duty['course'])['instructors'] ?? [];
        $people = $alloc->ranked($alloc->duty($duty['id']), $instructors, [], array_merge([$duty['requester']], $duty['assigned']));
        foreach ($people as &$p) {
            $p['weeks_free'] = count(array_filter($series, fn($id) => $this->canTake($alloc, $p['code'], $id)));
        }
        unset($p);
        $need = max(0, $duty['headcount'] - count($duty['assigned']));
        $response->json([
            'success' => true,
            'need'    => $need,
            'weeks'   => count($series),
            'people'  => $people,
            'picked'  => array_column(array_slice($people, 0, $need), 'code'),
        ]);
    }

    /**
     * POST /workload/duties/{id}/confirm {codes, scope}: puts the people the
     * Coordinator ticked on this week's session ('one') or on this and every
     * remaining week ('series'). Each must be free for this week (409
     * otherwise: the suggestion is stale). In a later week, anyone who can't
     * take it then (leave, a class, another duty) or a week already full is
     * skipped, and said so in `warnings`.
     */
    public function confirm(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $body  = $request->getBody();
        $scope = $this->text($body, 'scope') ?: 'one';
        $codes = $body['codes'] ?? null;
        if (!in_array($scope, ['one', 'series'], true)
            || !is_array($codes) || $codes === [] || array_filter($codes, fn($c) => !is_string($c)) !== []) {
            $response->json(['success' => false, 'message' => "Tick at least one person; scope is 'one' or 'series'."], 400);
            return;
        }
        $codes = array_values(array_unique($codes));
        $this->lock($response);
        [$duty, $series, $alloc] = $this->sessionDuty($response, $term, $params['id'] ?? '');

        $first = $alloc->duty($duty['id']);
        if (count($codes) > $first['headcount'] - count($first['assigned'])) {
            $response->json(['success' => false, 'message' => 'Only ' . max(0, $first['headcount'] - count($first['assigned']))
                . ' place(s) are open. Use + to add more by hand.'], 409);
            return;
        }
        foreach ($codes as $code) {
            if (!$this->canTake($alloc, $code, $duty['id'])) {
                $why = $alloc->reasonsAgainst($code, $first)[0] ?? 'already on it';
                $response->json(['success' => false, 'message' => "$code can't take this week's session ($why). Open Fill again."], 409);
                return;
            }
        }

        $ids      = $scope === 'series' ? $series : [$duty['id']];
        $warnings = [];
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            foreach ($ids as $id) {
                $date = (new \DateTimeImmutable($alloc->duty($id)['date']))->format('D j M');
                foreach ($codes as $code) {
                    $d = $alloc->duty($id);
                    if (in_array($code, $d['assigned'], true)) {
                        continue;
                    }
                    if (count($d['assigned']) >= $d['headcount']) {
                        $warnings[] = "$date is full, so $code was not added.";
                        continue;
                    }
                    if (!$this->canTake($alloc, $code, $id)) {
                        $warnings[] = "$code was not added on $date: " . lcfirst($alloc->reasonsAgainst($code, $d)[0]) . '.';
                        continue;
                    }
                    $this->addPicks($pdo, $alloc, $id, [$code], 'auto', '');
                }
            }
            $pdo->commit();
            WorkloadNotifier::flush();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();
            $this->saveFailed($response);
            return;
        }
        $this->respond($response, $ids, ['warnings' => $warnings]);
    }

    /**
     * The extra session's duty $id with the ids of its weeks from it on, and
     * the allocator loaded for all of them; or a 404 / 409 answer (json()
     * ends the request): no such duty, not an extra session's, in the past,
     * or of another term.
     *   [duty, [ids], DutyAllocator]
     */
    private function sessionDuty(Response $response, array $term, string $id): array
    {
        $model = new DutyModel();
        $duty  = $model->find($id);
        if ($duty === null) {
            $response->json(['success' => false, 'message' => 'Duty not found.'], 404);
        }
        if ($duty['session_request'] === null) {
            $response->json(['success' => false, 'message' => 'That duty is not an extra session. Use Fill.'], 409);
        }
        if ($duty['date'] < Clock::today() || $duty['term_id'] !== $term['id']) {
            $response->json(['success' => false, 'message' => 'That session is not upcoming in this semester.'], 409);
        }
        $series = $model->seriesFrom($duty['session_request'], $duty['date']);
        $last   = $model->find(end($series));
        return [$duty, $series, DutyAllocator::load($duty['date'], $last['date'])];
    }

    /** Can $code take duty $id: not on it yet, and no rule against it (DutyAllocator). */
    private function canTake(DutyAllocator $alloc, string $code, string $id): bool
    {
        $d = $alloc->duty($id);
        return $d !== null && !in_array($code, $d['assigned'], true) && $alloc->reasonsAgainst($code, $d) === [];
    }

    /** POST …/{id}/reject {note}: say no, with a reason; the requester is told. */
    public function reject(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $note = $this->text($request->getBody(), 'note');

        $result = (new ScheduleRequestModel())->reject($term, $params['id'] ?? '', $note, $_SESSION['staff_code']);
        if ($result['code'] === 200) {
            $r = $result['request'];
            WorkloadNotifier::queue($r['requester'], 'Schedule request rejected', $this->line($r) . ': ' . $note, 'warning');
            WorkloadNotifier::flush();
        }
        $this->reply($response, $result);
    }

    /** "SCS3313 practical, Thu 13:00–15:00" */
    private function line(array $r): string
    {
        return $r['course'] . ' ' . $r['session_type'] . ', ' . implode(', ', array_column($r['slots'], 'label'));
    }

    /** The model's ['code' => …] as the JSON answer. */
    private function reply(Response $response, array $result): void
    {
        $code = $result['code'];
        unset($result['code']);
        $response->json(['success' => $code === 200] + $result, $code);
    }
}
