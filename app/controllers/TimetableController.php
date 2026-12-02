<?php

namespace app\controllers;

use app\core\Clock;
use app\core\Controller;
use app\core\Request;
use app\core\Response;
use app\models\CourseModel;
use app\models\CourseWorkloadModel;
use app\models\NotificationModel;
use app\models\RoomModel;
use app\models\StaffWeekModel;
use app\models\TermModel;
use app\models\TimetableSessionModel;
use app\services\WorkloadNotifier;

// TimetableController: the weekly schedule grid at /timetable.
//
// Replaces instructor/TimetableController and
// timetable_officer/TimetableController, which parsed the same three filters
// with the same defaults and whitelists and called the same two models — they
// differed only in the role they guarded, four strings of page copy, and one
// extra query on the officer's side.
//
// The two views stay separate and genuinely differ: the officer's grid is
// editable (it assigns rooms and sessions to slots), the academic staff one is
// read-only. Only the controller merged.
//
// NOTE (pre-existing, unchanged): the staff view shows the whole department's
// grid, not just the sessions this person teaches.
class TimetableController extends Controller
{
    // View and page copy, keyed by $_SESSION['role']. Kept verbatim from the
    // two controllers this replaces — including css_file being a bare string
    // for the officer and an array for academic staff, which the dashboard
    // layout normalises with (array) either way.
    private const COPY = [
        'timetable_officer' => [
            'view'      => 'timetable_officer/timetable',
            'title'     => 'Timetable Management',
            'css_file'  => '/css/timetable_officer/timetable.css',
            'pageTitle' => 'Timetable Management',
        ],
        'academic_staff' => [
            'view'      => 'instructor/timetable',
            'title'     => 'My Timetable',
            'css_file'  => ['/css/timetable.css', '/css/instructor/timetable.css', '/css/instructor/staff_request.css'],
            'pageTitle' => 'My Timetable',
        ],
    ];

    public function __construct()
    {
        $this->setLayout('dashboard');
    }

    // public function index(Request $request)
    // {
    //     // Both roles may see a timetable; which one they see is decided below.
    //     // Anyone else (there is no third role today) gets the 403 page.
    //     $denied = $this->requireRole('academic_staff', 'timetable_officer');
    //     if ($denied !== null) {
    //         return $denied;
    //     }

    //     // The guard above already limited this to the two keys in self::COPY.
    //     $role = $_SESSION['role'];
    //     $copy = self::COPY[$role];

    //     // Read + validate the dept/semester/year filters from ?query.
    //     // $dept = $request->getQueryParams()['dept'] ?? 'cs';
    //     // $sem = (int)($request->getQueryParams()['sem'] ?? 1);
    //     // $year = (int)($request->getQueryParams()['year'] ?? 1);

    //     // $dept = in_array($dept, ['cs', 'is'], true) ? $dept : 'cs';
    //     // $sem = in_array($sem, [1, 2], true) ? $sem : 1;
    //     // $year = in_array($year, [1, 2, 3, 4], true) ? $year : 1;

    //     $params = [
    //         'title' => $copy['title'],
    //         'css_file' => $copy['css_file'],
    //         'active' => 'timetable',
    //         'pageTitle' => $copy['pageTitle'],
    //         'notificationCount' => (new NotificationModel())->unreadCount($_SESSION['staff_code']),
    //         'dept' => $dept,
    //         'sem' => $sem,
    //         'year' => $year,
    //         'courses' => (new CourseModel())->forDeptYear($dept, $year),
    //         'sessions' => (new TimetableSessionModel())->forDeptSemYear($dept, $sem, $year),
    //     ];

    //     // Only the officer's grid assigns rooms to slots, so only the officer
    //     // pays for that query — as before the merge.
    //     if ($role === 'timetable_officer') {
    //         $params['rooms'] = (new RoomModel())->all();
    //     }

    //     return $this->render($copy['view'], $params);
    // }
    public function index(Request $request)
    {
    $denied = $this->requireRole('academic_staff', 'timetable_officer');

    if ($denied !== null) {
        return $denied;
    }

    $role = $_SESSION['role'];
    $copy = self::COPY[$role];

    // The semester defaults to the current term's (Phase E): every real
    // session is in semester 2, so opening on 1 showed an empty grid.
    $currentSem = CourseWorkloadModel::semesterNumber();
    $dept = $request->getQueryParams()['dept'] ?? 'cs';
    $sem = (int) ($request->getQueryParams()['sem'] ?? $currentSem);
    $year = (int) ($request->getQueryParams()['year'] ?? 1);

    $dept = in_array($dept, ['cs', 'is'], true) ? $dept : 'cs';
    $sem = in_array($sem, [1, 2], true) ? $sem : $currentSem;
    $year = in_array($year, [1, 2, 3, 4], true) ? $year : 1;

    $sessionModel = new TimetableSessionModel();

    $requests = []; // officers have none — only academic staff send schedule requests
    $requestForm = null;
    if ($role === 'academic_staff') {
        // Their calendar (Phase D): the week of today (Clock), by date. The
        // page draws it and loads other weeks from GET /timetable/week
        // (StaffWeekModel: their classes on teaching days, covers, approved
        // extra sessions, duties, leave). No weekly template any more.
        $me   = $_SESSION['staff_code'];
        $term = \app\models\TermModel::current();
        $sessions = [];
        $week = (new StaffWeekModel())->forStaff($me, Clock::today(), $term);
        $requests = $sessionModel->getRequestsForStaff($_SESSION['staff_code']);

        // What the request panel offers: the courses they teach this term,
        // the types, and the most weeks they may ask for.
        if ($term !== null) {
            $requestForm = [
                'courses'   => $sessionModel->requestableCourses($me, $term),
                'types'     => TimetableSessionModel::REQUEST_TYPES,
                'weeksLeft' => TimetableSessionModel::requestWeeksLeft($term),
            ];
        }

        // Merge schedule requests into the standard sessions array
        // $requestedSessions = [];
        // foreach ($requests as $req) {
        //     $requestedSessions[] = [
        //         'day_of_week'    => $req['day_of_week'],
        //         'start_hour'     => (int) $req['start_hour'],
        //         'duration_hours' => (int) $req['duration_hours'],
        //         'session_type'   => 'request', // special type for CSS styling
        //         'course_code'    => 'Request ' . ucfirst($req['status']),
        //         'course_name'    => $req['description'] ?: 'Awaiting review',
        //         'location'       => 'ID: #' . $req['request_id'],
        //         'is_request'     => true,
        //         'request_id'     => $req['request_id'] // Important for JS SVG lines
        //     ];
        // }
    } else {
        $sessions = $sessionModel->forDeptSemYear($dept, $sem, $year);
    }

        $params = [
            'title' => $copy['title'],
            'css_file' => $copy['css_file'],
            'active' => 'timetable',
            'pageTitle' => $copy['pageTitle'],
            'notificationCount' => (new NotificationModel())->unreadCount($_SESSION['staff_code']),
            'dept' => $dept,
            'sem' => $sem,
            'year' => $year,
            'courses' => (new CourseModel())->forDeptSemYear($dept, $sem, $year),
            'sessions' => $sessions,
            'requests' => $requests,
            'requestForm' => $requestForm,
            'week' => $week ?? null,
        ];

    if ($role === 'timetable_officer') {
        $params['rooms'] = (new \app\models\RoomModel())->all();
        // The Academic Year list: the years in `terms`, newest first, and the
        // current term's. Sessions are one live time table (no term column
        // yet), so only the current year has a grid; the page says so for
        // the others.
        $current = TermModel::current();
        $params['currentYear'] = $current['academic_year'] ?? null;
        $params['currentTerm'] = $current === null ? null : TermModel::label($current);
        $params['academicYears'] = array_values(array_unique(array_column(TermModel::all(), 'academic_year')));
    }

    return $this->render($copy['view'], $params);
    }

    /**
     * GET /timetable/week?date=YYYY-MM-DD (academic staff, JSON): their
     * calendar for the week containing that date (default: today, Clock).
     * StaffWeekModel::forStaff() has the shape. 400 for a date that isn't one.
     */
    public function week(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'role', 'academic_staff')) {
            return;
        }
        $date = (string) ($request->getQueryParams()['date'] ?? Clock::today());
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            $response->json(['success' => false, 'message' => 'Send a date as YYYY-MM-DD.'], 400);
            return;
        }
        $response->json(['success' => true] + (new StaffWeekModel())->forStaff($_SESSION['staff_code'], $date));
    }

    // ---- Schedule requests (JSON, js/instructor/timetable.js) --------------
    // Academic staff only: they ask for extra weekly slots for a course they
    // teach; the Coordinators decide in the Duties tab. The model checks
    // everything and answers ['code' => …]; reply() sends it.

    /** POST /timetable/scheduleRequest {course_code, session_type, for_how_many_weeks, description, slots} */
    public function scheduleRequest(Request $request)
    {
        $term = $this->requestTerm();
        if (isset($term['code'])) {
            return $this->reply($term);
        }
        $me    = $_SESSION['staff_code'];
        $model = new TimetableSessionModel();

        $clean = $model->cleanScheduleRequest($request->getBody(), $me, $term);
        if ($clean['code'] !== 200) {
            return $this->reply($clean);
        }
        $saved = $model->session_request_create($clean, $me, $term);

        // After the commit: tell every Coordinator (they decide in the Duties tab).
        if ($saved['code'] === 200) {
            $line = $clean['course_code'] . ' · ' . TimetableSessionModel::REQUEST_TYPES[$clean['session_type']]
                . ' · ' . implode(', ', array_map([TimetableSessionModel::class, 'slotLabel'], $clean['slots']))
                . ' · ' . $clean['weeks'] . ' week' . ($clean['weeks'] === 1 ? '' : 's') . ' · from ' . $me;
            foreach ($this->coordinators() as $code) {
                WorkloadNotifier::queue($code, 'New schedule request', $line);
            }
            WorkloadNotifier::flush();
        }
        return $this->reply($saved);
    }

    /** POST /timetable/updateScheduleRequest {request_id, session_type, for_how_many_weeks, description, slots} */
    public function updateScheduleRequest(Request $request)
    {
        $term = $this->requestTerm();
        if (isset($term['code'])) {
            return $this->reply($term);
        }
        $body = $request->getBody();
        if (!self::isUuid($body['request_id'] ?? null)) {
            return $this->reply(['code' => 400, 'message' => 'Invalid or missing request_id.']);
        }
        unset($body['course_code']);   // the course of a request never changes
        return $this->reply((new TimetableSessionModel())
            ->session_request_update($body['request_id'], $body, $_SESSION['staff_code'], $term));
    }

    /** POST /timetable/deleteScheduleRequest {request_id}: withdraws it (status 'cancelled', the row stays). */
    public function deleteScheduleRequest(Request $request)
    {
        $term = $this->requestTerm();
        if (isset($term['code'])) {
            return $this->reply($term);
        }
        $body = $request->getBody();
        if (!self::isUuid($body['request_id'] ?? null)) {
            return $this->reply(['code' => 400, 'message' => 'Invalid or missing request_id.']);
        }
        return $this->reply((new TimetableSessionModel())
            ->session_request_delete($body['request_id'], $_SESSION['staff_code'], $term));
    }

    /**
     * The guard all three share: academic staff only, and a published term
     * to request in. The term, or a failure in the model's ['code' => …] shape.
     */
    private function requestTerm(): array
    {
        if ($this->requireRole('academic_staff') !== null) {
            return ['code' => 403, 'message' => 'Only academic staff send schedule requests.'];
        }
        return \app\models\TermModel::current()
            ?? ['code' => 409, 'message' => 'No term is published, so there is nothing to request slots in.'];
    }

    /** Sends a model result as JSON: {status: 'success', id?} or {status: 'error', message}. */
    private function reply(array $result): string
    {
        http_response_code($result['code']);
        if ($result['code'] === 200) {
            return json_encode(['status' => 'success'] + (isset($result['id']) ? ['id' => $result['id']] : []));
        }
        return json_encode(['status' => 'error', 'message' => $result['message']]);
    }

    /** The codes of every active Workload Coordinator (they get new requests). */
    private function coordinators(): array
    {
        return \app\core\Database::getConnection()->query(
            "SELECT code FROM staff WHERE position = 'coordinator' AND status = 'active'"
        )->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** True if $value looks like a UUID (schedule request ids, migration 050). */
    private static function isUuid($value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }
}
