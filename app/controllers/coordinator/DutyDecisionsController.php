<?php

namespace app\controllers\coordinator;

use app\controllers\WorkloadGuards;
use app\core\Clock;
use app\core\Controller;
use app\core\Database;
use app\core\Request;
use app\core\Response;
use app\models\AcademicCalendar;
use app\models\DutyModel;
use app\models\DutyRequestModel;
use app\models\ScheduleRequestModel;
use app\services\DutyAllocator;
use app\services\WorkloadNotifier;

// DutyDecisionsController (Coordinator only): the Coordinator's answer to the
// lecturers' duty requests, at the top of Workload → Duties.
//
//   POST   /workload/requests/approve          approve()  {ids: […]}  turn requests into duties and fill them
//   POST   /workload/requests/{id}/reject      reject()   {note?}     say no, with a reason
//
// Approve works like the board's actions (coordinator\DutyBoardController):
// guardJson, the current term, the board lock ('staffsync_duties', so an
// approval and an Auto-allocate never pick the same person twice), one
// transaction for every request approved, then notifications after the
// commit. Each request is locked (DutyRequestModel::lockPending()), so two
// approvals at once create its duties only once. Only the dates from today
// to the end of the term are booked; the rest come back in `skipped`.
// (Part of DutiesController until 2026-11-29.)
class DutyDecisionsController extends Controller
{
    use WorkloadGuards;
    use DutyResponses;

    /** The lock lock() takes (WorkloadGuards), and what a 409 says while another writer holds it. */
    private const LOCK_NAME = 'staffsync_duties';
    private const LOCK_BUSY = 'Someone else is allocating right now. Try again.';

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
        // A grouped request (the Assign Staff bar's groups) is approved as one:
        // approving any group approves all of them.
        $reqModel = new DutyRequestModel();
        $all = [];
        foreach ($ids as $id) {
            foreach ($reqModel->groupIds($id) as $g) {
                $all[$g] = true;
            }
        }
        $ids = array_keys($all);
        $this->lock($response);

        // The allocator needs every week the requests run in.
        $requests = (new DutyRequestModel())->pending();
        $wanted   = array_values(array_filter($requests, fn($r) => in_array($r['id'], $ids, true)));
        $from = Clock::today();
        $to   = $from;
        foreach ($wanted as $r) {
            foreach ($r['dates'] as $date) {
                $from = min($from, $date);
                $to   = max($to, $date);
            }
        }
        $alloc = DutyAllocator::load($from, $to);

        $model    = new DutyModel();
        $created  = [];
        $results  = [];
        $approved = [];
        $skipped  = [];
        $notices  = [];   // group id (or request id) => ['req' => first approved member, 'duties' => count]

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $checkedGroups = [];
            $skipGroups    = [];
            foreach ($ids as $id) {
                $req = $reqModel->lockPending($id);
                if ($req === null) {
                    $skipped[] = 'A request was already decided, so it was skipped.';
                    continue;
                }
                // Rooms of the Assign Staff bar's requests (groups, extra
                // sessions) were free when sent, but a request holds nothing:
                // check again. One group's room taken skips the whole request.
                $gid = $req['group_id'];
                if ($gid !== null && isset($skipGroups[$gid])) {
                    continue;
                }
                if ($gid !== null && !isset($checkedGroups[$gid])) {
                    $checkedGroups[$gid] = true;
                    foreach ($reqModel->groupIds($id) as $member) {
                        $m = $reqModel->find($member);
                        if ($m !== null && $m['status'] === 'pending' && ($why = $this->roomProblem($pdo, $m)) !== null) {
                            $skipGroups[$gid] = true;
                            $skipped[] = $m['duty'] . ' (group ' . $m['group_no'] . '): ' . $why . ', so the whole request was skipped.';
                            break;
                        }
                    }
                    if (isset($skipGroups[$gid])) {
                        continue;
                    }
                } elseif ($gid === null && ($why = $this->roomProblem($pdo, $req)) !== null) {
                    $skipped[] = $req['duty'] . ': ' . $why . ', so it was skipped.';
                    continue;
                }
                // Only the request's teaching days from today on: a request is
                // for one of the course's sessions, which run only on teaching
                // days (AcademicCalendar). A date that has passed while the
                // request waited, or that became a break or a holiday since
                // (the panel refuses those; an old request may still have
                // one), is simply not booked.
                $dates = array_values(array_filter($req['dates'],
                    fn($d) => $d >= Clock::today() && AcademicCalendar::isTeachingDay($term, $d)));
                if ($dates === []) {
                    $skipped[] = $req['duty'] . ' has no teaching day left between today and the end of the teaching weeks, so it was skipped.';
                    continue;
                }
                if (count($dates) < count($req['dates'])) {
                    $skipped[] = $req['duty'] . ': ' . (count($req['dates']) - count($dates)) . ' of its dates had passed or are no longer teaching days, so only '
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
                // A grouped request is told once, with every group's duties
                // counted. Keyed by the group, not by group 1: before Phase F
                // only group 1 sent the notice, so nobody was told when group
                // 1 had been decided earlier or had no date left.
                $key = $gid ?? $req['id'];
                $notices[$key] ??= ['req' => $req, 'duties' => 0];
                $notices[$key]['duties'] += count($dates);
            }
            foreach ($notices as $n) {
                $this->tellRequester($n['req'], 'Duty request approved',
                    $n['req']['duty'] . ' · ' . $n['req']['course'] . ': ' . $n['duties'] . ' dut' . ($n['duties'] === 1 ? 'y' : 'ies') . ' scheduled', 'success');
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

        // A grouped request is rejected as one (the requester is told once),
        // in one transaction (Phase F): before, the other groups were
        // rejected one by one after the first, so a failure part-way left a
        // request half rejected.
        $model = new DutyRequestModel();
        $req   = $model->find($id);
        $pdo   = Database::getConnection();
        $pdo->beginTransaction();
        try {
            if ($req === null || !$model->reject($id, $_SESSION['staff_code'], $note === '' ? null : $note)) {
                $pdo->rollBack();
                $response->json(['success' => false, 'message' => 'That request is not waiting for a decision.'], 404);
                return;
            }
            foreach ($model->groupIds($id) as $other) {
                if ($other !== $id) {
                    $model->reject($other, $_SESSION['staff_code'], $note === '' ? null : $note);
                }
            }
            $this->tellRequester($req, 'Duty request rejected',
                $req['duty'] . ' · ' . $req['course'] . ($note === '' ? '' : ': ' . $note), 'warning');
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();
            $this->saveFailed($response);
            return;
        }
        WorkloadNotifier::flush();

        $response->json(['success' => true, 'rejected' => $id, 'state' => self::boardState()]);
    }

    /**
     * Queues the same message for a request's sender and the lecturer it is
     * for (once if they are the same person: the lecturer sent it).
     */
    /**
     * Why a grouped or extra-session request's room can't be booked now, or
     * null. Its room must have no duty at an overlapping time on any of its
     * dates (duties created earlier in this approval included: same
     * transaction), no approved schedule request's session in it then
     * (Phase C), and, for an extra session, no other course's timetable
     * class then. A plain request for a session's own room is not checked:
     * more people for an existing session share its room on purpose.
     */
    private function roomProblem(\PDO $pdo, array $req): ?string
    {
        if ($req['room'] === '' || ($req['group_id'] === null && $req['kind'] !== 'extra')) {
            return null;
        }
        $end = $req['start_hour'] + $req['duration_hours'];
        $duty = $pdo->prepare(
            "SELECT 1 FROM duties WHERE room_code = :room AND duty_date = :date
             AND start_hour < :end AND start_hour + duration_hours > :start LIMIT 1"
        );
        $class = $pdo->prepare(
            "SELECT course_code FROM timetable_sessions WHERE room_code = :room AND day_of_week = :day AND course_code <> :course
             AND start_hour < :end AND start_hour + duration_hours > :start LIMIT 1"
        );
        $extra = $req['dates'] === [] ? []
            : (new ScheduleRequestModel())->approvedBetween(min($req['dates']), max($req['dates']));
        foreach ($req['dates'] as $date) {
            $label = (new \DateTimeImmutable($date))->format('D j M');
            foreach ($extra as $e) {
                if ($e['room'] === $req['room'] && $e['date'] === $date
                    && $e['start_hour'] < $end && $req['start_hour'] < $e['end_hour']) {
                    return $req['room'] . ' has an approved ' . $e['course'] . ' ' . $e['type'] . ' on ' . $label . ' at that time';
                }
            }
            $duty->execute(['room' => $req['room'], 'date' => $date, 'start' => $req['start_hour'], 'end' => $end]);
            if ($duty->fetchColumn() !== false) {
                return $req['room'] . ' is already booked on ' . $label . ' at that time';
            }
            $class->execute(['room' => $req['room'], 'day' => strtolower((new \DateTimeImmutable($date))->format('D')),
                             'course' => $req['course'], 'start' => $req['start_hour'], 'end' => $end]);
            if (($c = $class->fetchColumn()) !== false) {
                return $req['room'] . ' has a ' . $c . ' class on ' . $label . ' at that time';
            }
        }
        return null;
    }

    private function tellRequester(array $req, string $title, string $line, string $type): void
    {
        foreach (array_unique([$req['requester'], $req['sent_by']]) as $code) {
            WorkloadNotifier::queue($code, $title, $line, $type);
        }
    }
}
