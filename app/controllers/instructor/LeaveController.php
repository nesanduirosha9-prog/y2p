<?php

namespace app\controllers\instructor;

use app\core\Clock;
use app\core\Controller;
use app\core\Request;
use app\core\Response;
use app\models\AcademicCalendar;
use app\models\LeaveRequestModel;
use app\models\NotificationModel;
use app\models\TermModel;
use DateTime;
use DateTimeImmutable;
use PDOException;

// LeaveController (instructors): the personal "Leave" page and its CRUD.
// Leave is approved on paper outside the system; saving here only records it
// (for history and workload planning), so there is no approval step.
// Leave is for instructors (academic_rank 'junior') only: lecturers, the
// In-Charge included, are sent to My Courses, and their JSON calls get 403.
// 1. index()   — GET /leave, the member's own leave + who may cover them.
// 2. store()   — POST /leave, records leave with a cover per day.
// 3. update()  — PUT /leave/{id}, edits it until its last day: the days that
//                have started stay as they were (Phase 9 step 2).
// 4. destroy() — DELETE /leave/{id}, cancels (deletes) it before its first day.
// 5. coverOptions() — GET /leave/cover-options?dates=…&from=&to=&leave=, per
//                day: what needs covering and who is free to (Phase 9 step 2).
// The days must be working days of the semester (AcademicCalendar), the
// hours inside 8:00-17:00, and nothing may have started already
// (LeaveRequestModel::dateProblems(): 400). Every cover must be free to
// cover (LeaveRequestModel::coverOptions(): 409).
// Each change tells the affected cover staff (notifyCovers()).
//
// JSON body for store/update:
//   { leave_type: 'sick'|'other', reason: string|null,
//     time_from: 'HH:MM'|null, time_to: 'HH:MM'|null,
//     days: [{ date: 'YYYY-MM-DD', cover_code: 'ABC' }, ...] }
class LeaveController extends Controller
{
    private const MAX_DAYS = 31;

    public function __construct()
    {
        $this->setLayout('dashboard');
    }

    public function index(Request $request)
    {
        // Guard lives on Controller now — see app/core/Controller.php.
        $denied = $this->requireRole('academic_staff');
        if ($denied !== null) {
            return $denied;
        }
        // Lecturers have no Leave page: to their own page, as My Workload does.
        if (!self::isInstructor()) {
            $this->redirect('/courses');
            return '';
        }

        $me = $_SESSION['staff_code'];
        $leave = new LeaveRequestModel();
        $tab = ($request->getQueryParams()['tab'] ?? '') === 'history' ? 'history' : 'upcoming';

        return $this->render('instructor/leave', [
            'title' => 'Leave Management',
            // staff.css for the tab bar, shared with the Leave Requests page.
            'css_file' => ['/css/directory.css', '/css/workload_matrix.css', '/css/coordinator/staff.css', '/css/instructor/leave.css', '/css/leave_tables.css'],
            'active' => 'leave',
            'pageTitle' => 'Leave',
            'tab' => $tab,
            'notificationCount' => (new NotificationModel())->unreadCount($me),
            'leaveData' => [
                'today' => Clock::today(),
                // The time now (Clock), so today's hours offer only times still ahead.
                'now' => Clock::now()->format('H:i'),
                'rank' => $_SESSION['academic_rank'] ?? null,
                'records' => $leave->forRequester($me),
                'covers' => $leave->coverCandidates($me),
                'dayStart' => LeaveRequestModel::DAY_START,
                'dayEnd' => LeaveRequestModel::DAY_END,
                // The semester's calendar for the date picker: the days leave
                // may be taken, and why the others can't (AcademicCalendar).
                'calendar' => self::calendarFor(TermModel::current()),
            ],
        ]);
    }

    /**
     * The date picker's calendar: the current term's first and last working
     * day, and every weekday between them that is not a working day, with
     * the reason ("Wed 29 Jul is a holiday (Esala Full Moon Poya).").
     * Null with no published term.
     */
    private static function calendarFor(?array $term): ?array
    {
        if ($term === null) {
            return null;
        }
        $closed = [];
        $last = $term['term_end'];
        for ($d = new DateTimeImmutable(max($term['start_date'], Clock::today())); $d->format('Y-m-d') <= $last; $d = $d->modify('+1 day')) {
            $iso = $d->format('Y-m-d');
            if ((int) $d->format('N') <= 5 && ($why = AcademicCalendar::whyNot($term, $iso, 'working')) !== null) {
                $closed[$iso] = $why;
            }
        }
        return ['label' => $term['label'], 'first' => $term['start_date'], 'last' => $last, 'closed' => (object) $closed];
    }

    /** GET /leave/cover-options?dates=2026-07-14,2026-07-15&from=09:00&to=12:00&leave=<id being edited> */
    public function coverOptions(Request $request, Response $response)
    {
        if (!$this->guardInstructor($response)) {
            return;
        }
        $q = $request->getQueryParams();
        $str = fn(string $k) => is_string($q[$k] ?? null) ? $q[$k] : null;   // an array (?from[]=) is ignored
        $dates = array_slice(array_filter(explode(',', (string) $str('dates'))), 0, self::MAX_DAYS);
        [$from, $to] = [$str('from'), $str('to')];
        $hhmm = '/^([01]\d|2[0-3]):[0-5]\d$/';
        if ($from !== null && $from !== '' && (!preg_match($hhmm, $from) || !preg_match($hhmm, (string) $to) || $from >= $to)) {
            $response->json(['success' => false, 'message' => 'The end time must be after the start time.'], 400);
            return;
        }
        $from = $from === '' ? null : $from;
        $to = $from === null ? null : $to;
        $response->json(['success' => true, 'days' => (new LeaveRequestModel())->coverOptions(
            $_SESSION['staff_code'], $dates, $from, $to, $str('leave') ?: null)]);
    }

    /** POST /leave */
    public function store(Request $request, Response $response)
    {
        if (!$this->guardInstructor($response)) {
            return;
        }

        $me = $_SESSION['staff_code'];
        $leave = new LeaveRequestModel();
        [$data, $days, $error] = $this->readRequest($request, $leave, $me);
        if ($error !== null) {
            $response->json(['success' => false, 'message' => $error], 400);
            return;
        }
        // The days and hours: working days, 8:00-17:00, nothing started (400).
        $problems = $leave->dateProblems(TermModel::current(), array_column($days, 'date'), $data['time_from'], $data['time_to'], Clock::now());
        if ($problems !== []) {
            $response->json(['success' => false, 'message' => implode(' ', $problems)], 400);
            return;
        }
        // Every cover free to cover what the leave leaves (409).
        $why = $this->coverProblem($leave, $me, $days, $data, null);
        if ($why !== null) {
            $response->json(['success' => false, 'message' => $why], 409);
            return;
        }

        $clashes = $leave->conflicts($me, $days);
        if ($clashes !== []) {
            $response->json(['success' => false, 'message' => implode(' ', $clashes)], 409);
            return;
        }

        try {
            $id = $leave->create($me, $data, $days);
        } catch (PDOException $e) {
            $this->failSave($response, $e);
            return;
        }

        $record = $leave->find($id);
        $this->notifyCovers(null, $record);
        $response->json(['success' => true, 'record' => $record]);
    }

    /** PUT /leave/{id} */
    public function update(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardInstructor($response)) {
            return;
        }

        $me = $_SESSION['staff_code'];
        $id = $params['id'] ?? '';
        $leave = new LeaveRequestModel();
        $was = $leave->find($id);
        $started = $was !== null && $was['requester_code'] === $me ? $leave->passedDays($was, Clock::now()) : [];
        [$data, $days, $error] = $this->readRequest($request, $leave, $me, $started);
        if ($error !== null) {
            $response->json(['success' => false, 'message' => $error], 400);
            return;
        }

        $before = $leave->find($id);
        if ($before === null || $before['requester_code'] !== $me) {
            $response->json(['success' => false, 'message' => 'This leave can no longer be edited.'], 409);
            return;
        }
        // The days that have started stay as they were, and so do the hours.
        $passed = $leave->passedDays($before, Clock::now());
        $coverOn = array_column($days, 'cover_code', 'date');
        foreach ($passed as $date => $cover) {
            if (($coverOn[$date] ?? null) !== $cover) {
                $response->json(['success' => false, 'message' => (new DateTimeImmutable($date))->format('D j M')
                    . ' has already started, so it stays as it was (with its cover).'], 409);
                return;
            }
        }
        if ($passed !== [] && ($data['time_from'] !== $before['time_from'] || $data['time_to'] !== $before['time_to'])) {
            $response->json(['success' => false, 'message' => "The hours can't change once the leave has started."], 409);
            return;
        }
        // The other days are checked like new ones.
        $fresh = array_values(array_filter($days, fn($d) => !isset($passed[$d['date']])));
        $problems = $leave->dateProblems(TermModel::current(), array_column($fresh, 'date'), $data['time_from'], $data['time_to'], Clock::now());
        if ($problems !== []) {
            $response->json(['success' => false, 'message' => implode(' ', $problems)], 400);
            return;
        }
        $why = $fresh === [] ? null : $this->coverProblem($leave, $me, $fresh, $data, $id);
        if ($why !== null) {
            $response->json(['success' => false, 'message' => $why], 409);
            return;
        }

        $clashes = $leave->conflicts($me, $days, $id);
        if ($clashes !== []) {
            $response->json(['success' => false, 'message' => implode(' ', $clashes)], 409);
            return;
        }

        try {
            $ok = $leave->updateUpcoming($id, $me, $data, $days);
        } catch (PDOException $e) {
            $this->failSave($response, $e);
            return;
        }
        if (!$ok) {
            $response->json(['success' => false, 'message' => 'This leave can no longer be edited: it has ended.'], 409);
            return;
        }

        $record = $leave->find($id);
        $this->notifyCovers($before, $record);
        $response->json(['success' => true, 'record' => $record]);
    }

    /** DELETE /leave/{id} — cancelling a request deletes it. */
    public function destroy(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardInstructor($response)) {
            return;
        }

        $me = $_SESSION['staff_code'];
        $id = $params['id'] ?? '';
        $leave = new LeaveRequestModel();
        $record = $leave->find($id);

        if (!$record || !$leave->deleteOwn($id, $me)) {
            $response->json(['success' => false, 'message' => 'This leave can no longer be cancelled. Leave can be cancelled up to the day before it starts.'], 409);
            return;
        }

        $this->notifyCovers($record, null);
        $response->json(['success' => true]);
    }

    // --- internals -----------------------------------------------------------

    /**
     * The first cover in $days who is not free to cover that day, in words
     * ("Mr. A. Tissera can't cover Tue 14 Jul: Busy in their own sessions then
     * (8:00–9:00)."), or null when every one is (LeaveRequestModel::coverOptions()).
     */
    private function coverProblem(LeaveRequestModel $leave, string $me, array $days, array $data, ?string $ignoreLeave): ?string
    {
        $coverOn = array_column($days, 'cover_code', 'date');
        foreach ($leave->coverOptions($me, array_keys($coverOn), $data['time_from'], $data['time_to'], $ignoreLeave) as $day) {
            foreach ($day['options'] as $o) {
                if ($o['code'] === $coverOn[$day['date']] && !$o['available']) {
                    return "{$o['name']} can't cover {$day['label']}: {$o['why']}.";
                }
            }
        }
        return null;
    }

    /** Is the signed-in member an instructor (junior)? Only they take leave. */
    private static function isInstructor(): bool
    {
        return ($_SESSION['academic_rank'] ?? null) === 'junior';
    }

    /**
     * The JSON actions' guard: signed in as academic staff (401 otherwise,
     * from guardJson()), and an instructor (403: a lecturer is known, but
     * leave is not theirs to record).
     */
    private function guardInstructor(Response $response): bool
    {
        if (!$this->guardJson($response, 'role', 'academic_staff')) {
            return false;
        }
        if (!self::isInstructor()) {
            $response->json(['success' => false, 'message' => 'Leave is for instructors.'], 403);
            return false;
        }
        return true;
    }

    /**
     * Validates the JSON body shared by store() and update().
     * Returns [$data, $days, null] on success, or [null, null, $message].
     */
    private function readRequest(Request $request, LeaveRequestModel $leave, string $me, array $keep = []): array
    {
        $body = $request->getBody();
        $fail = fn(string $message) => [null, null, $message];

        $type = $body['leave_type'] ?? '';
        if (!in_array($type, LeaveRequestModel::TYPES, true)) {
            return $fail('Choose a leave type.');
        }

        $reason = trim((string)($body['reason'] ?? ''));
        if (mb_strlen($reason) > 500) {
            return $fail('Keep the reason under 500 characters.');
        }

        $timeFrom = $body['time_from'] ?? null;
        $timeTo = $body['time_to'] ?? null;
        if ($timeFrom !== null || $timeTo !== null) {
            $hhmm = '/^([01]\d|2[0-3]):[0-5]\d$/';
            if (!preg_match($hhmm, (string)$timeFrom) || !preg_match($hhmm, (string)$timeTo) || $timeFrom >= $timeTo) {
                return $fail('The end time must be after the start time.');
            }
        }

        $rawDays = $body['days'] ?? null;
        if (!is_array($rawDays) || $rawDays === []) {
            return $fail('Pick at least one date.');
        }
        if (count($rawDays) > self::MAX_DAYS) {
            return $fail('A single request can include at most ' . self::MAX_DAYS . ' days.');
        }

        $covers = array_column($leave->coverCandidates($me), 'name', 'code');
        // (Past days, weekends, holidays, breaks: dateProblems(), after this.)
        $days = [];
        foreach ($rawDays as $day) {
            $date = is_array($day) ? (string)($day['date'] ?? '') : '';
            $cover = is_array($day) ? (string)($day['cover_code'] ?? '') : '';

            $parsed = DateTime::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                return $fail('One of the dates is not valid.');
            }
            if (isset($days[$date])) {
                return $fail('The same date is listed twice.');
            }
            // ($keep: an edited leave's started days may keep their cover, even one
            //  who has since been deactivated; update() checks they are unchanged.)
            if (!isset($covers[$cover]) && ($keep[$date] ?? null) !== $cover) {
                return $fail('Choose a cover person for ' . $parsed->format('D j M') . '.');
            }
            $days[$date] = ['date' => $date, 'cover_code' => $cover];
        }
        ksort($days);

        return [[
            'leave_type' => $type,
            'reason' => $reason === '' ? null : $reason,
            'time_from' => $timeFrom,
            'time_to' => $timeTo,
        ], array_values($days), null];
    }

    /**
     * Tells cover staff what changed between two versions of a leave ($before
     * null = just recorded, $after null = cancelled): each cover whose dates
     * changed gets their new dates, each cover who was dropped is told they
     * are no longer needed. Someone whose dates did not change hears nothing.
     */
    private function notifyCovers(?array $before, ?array $after): void
    {
        $datesOf = function (?array $record): array {
            $by = [];
            foreach ($record['days'] ?? [] as $day) {
                $by[$day['cover_code']][] = date('D j M', strtotime($day['date']));
            }
            return $by;
        };
        $old = $datesOf($before);
        $new = $datesOf($after);
        $name = ($after ?? $before)['requester_name'];
        $notifications = new NotificationModel();

        foreach ($new as $cover => $dates) {
            if (($old[$cover] ?? null) === $dates) {
                continue;
            }
            $notifications->send([$cover], 'info', 'You are covering a leave',
                "You are covering {$name} on " . implode(', ', $dates) . '.');
        }
        foreach (array_diff_key($old, $new) as $cover => $dates) {
            $notifications->send([$cover], 'info', 'Leave cover no longer needed',
                "You no longer need to cover {$name} on " . implode(', ', $dates) . '.');
        }
    }

    /** A unique-key clash means another submission got there first. */
    private function failSave(Response $response, PDOException $e): void
    {
        if ($e->getCode() === '23000') {
            $response->json(['success' => false, 'message' => 'One of these dates was just taken — you or a cover person already has leave or a cover on it. Reload and try again.'], 409);
            return;
        }
        $response->json(['success' => false, 'message' => 'Could not save the leave request.'], 500);
    }
}
