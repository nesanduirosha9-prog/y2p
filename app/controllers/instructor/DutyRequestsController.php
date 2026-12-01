<?php

namespace app\controllers\instructor;

use app\controllers\WorkloadGuards;
use app\core\Clock;
use app\core\Controller;
use app\core\Database;
use app\core\Request;
use app\core\Response;
use app\models\AcademicCalendar;
use app\models\AvailabilityModel;
use app\models\CourseWorkloadModel;
use app\models\DutyModel;
use app\models\DutyRequestModel;
use app\models\TermModel;
use app\services\WorkloadNotifier;
use PDO;

// DutyRequestsController (academic staff): asking for support staff for a
// timetable session, from the Assign Staff panel on the staff timetable
// (js/instructor/timetable.js). The Coordinator decides at the top of
// Workload → Duties (coordinator\DutyDecisionsController::approve() / reject()).
//
//   GET    /workload/requests/session?course=CS2201&day=mon&start=8
//                                   session()  what the panel needs for one session
//   POST   /workload/requests       store()    send a request
//   DELETE /workload/requests/{id}  destroy()  withdraw your own pending request
//
// WHO may ask for a course (decided 2026-11-28):
//   - its lecturers (course_staff, role 'lecturer'): the request is in their
//     own name;
//   - its instructors (Workload's course_support_staff): the request is sent
//     ON BEHALF of the lecturer in charge, who is named as the requester and
//     is told.
// Anyone else gets 403. guardJson() first: only academic staff (401).
//
// A request is always for one timetable session: its time (start, length)
// and room come from the session, and the sender ticks which of its dates.
// Every check runs before anything is saved; the Coordinators (and the
// lecturer, for a request sent in their name) are told after the commit.
//
// SEMESTER TERMS (Phase 8): all three endpoints work in the CURRENT term
// (currentTerm(): 409 "No semester is published" when there is none). A
// request's dates must fall from today to the term's end, it is saved in the
// term (DutyRequestModel::create()), and "your requests" lists this term's.
class DutyRequestsController extends Controller
{
    use WorkloadGuards;

    /**
     * GET /workload/requests/session?course=…&day=…&start=…: for the panel.
     *   {session: {course, course_name, day, start_hour, duration_hours, session_type, room},
     *    lecturer: {code, name}, on_behalf: bool,
     *    category, categories, title,
     *    dates: ['2026-11-30', …]      that session's dates from today to the semester end
     *    staff: [{code, name, free}]   active juniors, free = free in that weekly slot
     *    mine:  […]                    this course's requests you sent or that are in your name}
     */
    public function session(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'role', 'academic_staff')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $q = $request->getQueryParams();
        $s = $this->findSession($response, strtoupper((string) ($q['course'] ?? '')), (string) ($q['day'] ?? ''), (string) ($q['start'] ?? ''));
        $lecturer = $this->requesterFor($response, $s['course']);
        $this->insideTeachingDay($response, $s);

        // The session's dates: every such weekday from today to the end of
        // the teaching weeks that is a teaching day. A break, a vacation or a
        // holiday has no session to ask help for (AcademicCalendar).
        $dates = [];
        $day = new \DateTimeImmutable(Clock::today());
        $end = $term['end'];
        while ($day->format('Y-m-d') <= $end) {
            $iso = $day->format('Y-m-d');
            if (strtolower($day->format('D')) === $s['day'] && AcademicCalendar::isTeachingDay($term, $iso)) {
                $dates[] = $iso;
            }
            $day = $day->modify('+1 day');
        }

        // Active juniors, and whether each is free in that weekly slot
        // (Who's free's rule: the sessions of the courses they are on that
        // their type attends). Leave and duties depend on the date, so the
        // Coordinator's preview checks those per date.
        $model  = new CourseWorkloadModel();
        $roster = array_values(array_filter($model->roster(), fn($p) => $p['active']));
        $grid   = (new AvailabilityModel())->grid($roster, $model->courses($term), $term);
        $slots  = DutyModel::slotsFor($s['start_hour'], $s['duration_hours']);
        $staff  = [];
        foreach ($roster as $p) {
            $free = $grid[$p['code']][$s['day']] ?? [];
            $staff[] = ['code' => $p['code'], 'name' => $p['name'], 'free' => array_diff($slots, $free) === []];
        }

        $category = DutyRequestModel::categoryFor($s['session_type']);
        $response->json([
            'success'    => true,
            'session'    => $s,
            'lecturer'   => $lecturer,
            'on_behalf'  => $lecturer['code'] !== $_SESSION['staff_code'],
            'category'   => $category,
            'categories' => DutyRequestModel::CATEGORIES,
            'title'      => DutyRequestModel::CATEGORIES[$category] . ' — ' . $s['course_name'],
            'dates'      => $dates,
            'staff'      => $staff,
            'mine'       => (new DutyRequestModel())->forCourse($s['course'], $_SESSION['staff_code']),
        ]);
    }

    /**
     * POST /workload/requests: send a request for one session.
     *   {course_code, day_of_week, start_hour, category, title, dates: [], headcount, staff: [], note?}
     * Answers {success, request} (the saved request, in the panel's shape).
     */
    public function store(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'role', 'academic_staff')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $body = $request->getBody();
        $s = $this->findSession($response, strtoupper($this->text($body, 'course_code')), $this->text($body, 'day_of_week'), (string) ($body['start_hour'] ?? ''));
        $lecturer = $this->requesterFor($response, $s['course']);
        $this->insideTeachingDay($response, $s);

        // Every check first; nothing is saved unless all of them pass.
        $category = $this->text($body, 'category');
        if (!isset(DutyRequestModel::CATEGORIES[$category])) {
            $this->bad($response, 'Pick a category: ' . implode(', ', DutyRequestModel::CATEGORIES) . '.');
        }
        $title = $this->text($body, 'title');
        if (mb_strlen($title) < 3 || mb_strlen($title) > 150) {
            $this->bad($response, 'The title must be 3 to 150 characters.');
        }

        // Dates: at least one; each a real date, on the session's weekday,
        // from today to the end of the teaching weeks, a teaching day (not a
        // break or a holiday); no repeats.
        $dates = $body['dates'] ?? null;
        if (!is_array($dates) || $dates === []) {
            $this->bad($response, 'Tick at least one date.');
        }
        $end = $term['end'];
        foreach ($dates as $date) {
            $d = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
            if ($d === false || $d->format('Y-m-d') !== $date || strtolower($d->format('D')) !== $s['day']
                || $date < Clock::today() || $date > $end) {
                $this->bad($response, 'Every date must be a ' . DutyModel::WEEKDAYS[$s['day']] . ' this session runs on, from today to the end of the semester.');
            }
            $closed = AcademicCalendar::whyNot($term, $date, 'teaching');
            if ($closed !== null) {
                $this->bad($response, $closed . ' The session does not run then.');
            }
        }
        if (count(array_unique($dates)) !== count($dates)) {
            $this->bad($response, 'A date is ticked twice.');
        }
        sort($dates);

        // Named staff: optional; each an active junior, no repeats.
        $named = $body['staff'] ?? [];
        if (!is_array($named) || array_filter($named, fn($c) => !is_string($c)) !== []) {
            $this->bad($response, 'staff must be a list of staff codes.');
        }
        $named = array_map('strtoupper', $named);
        $active = array_column(array_filter((new CourseWorkloadModel())->roster(), fn($p) => $p['active']), 'code');
        foreach ($named as $code) {
            if (!in_array($code, $active, true)) {
                $this->bad($response, $code . " isn't an active junior staff member.");
            }
        }
        if (count(array_unique($named)) !== count($named)) {
            $this->bad($response, 'Someone is named twice.');
        }

        $headcount = filter_var($body['headcount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
        if ($headcount === false) {
            $this->bad($response, 'People needed must be a whole number from 1 to 20.');
        }
        if ($headcount < count($named)) {
            $this->bad($response, 'People needed must be at least the ' . count($named) . ' you named.');
        }
        $note = $this->text($body, 'note');
        if (mb_strlen($note) > 255) {
            $this->bad($response, 'The note must be 255 characters or fewer.');
        }

        $me    = $_SESSION['staff_code'];
        $model = new DutyRequestModel();
        $pdo   = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $id = $model->create($pdo, [
                'requester'      => $lecturer['code'],
                'sent_by'        => $me,
                'course'         => $s['course'],
                'category'       => $category,
                'title'          => $title,
                'room'           => $s['room'],
                'start_hour'     => $s['start_hour'],
                'duration_hours' => $s['duration_hours'],
                'headcount'      => $headcount,
                'note'           => $note,
            ], $dates, $named);

            // Who to tell: every Coordinator, and the lecturer when someone
            // else sent it in their name.
            $line = $title . ' · ' . $s['course'] . ' · ' . count($dates) . ' date' . (count($dates) === 1 ? '' : 's')
                . ' from ' . (new \DateTimeImmutable($dates[0]))->format('D j M') . ' · ' . $headcount . ' people'
                . ($lecturer['code'] !== $me ? ' (sent by ' . $me . ' for ' . $lecturer['code'] . ')' : '');
            foreach ($this->coordinators() as $code) {
                WorkloadNotifier::queue($code, 'New duty request', $line);
            }
            if ($lecturer['code'] !== $me) {
                WorkloadNotifier::queue($lecturer['code'], 'Duty request sent in your name', $line);
            }
            $pdo->commit();
            WorkloadNotifier::flush();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();
            $response->json(['success' => false, 'message' => 'Could not save. Nothing was changed.'], 500);
            return;
        }

        $response->json(['success' => true, 'request' => $model->find($id)]);
    }

    /**
     * DELETE /workload/requests/{id}: withdraw a request while it is still
     * pending. Only its sender or the lecturer it is for (404 otherwise, so
     * nobody learns about other people's requests). The Coordinators are told.
     */
    public function destroy(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'role', 'academic_staff')) {
            return;
        }
        $term = $this->currentTerm($response);
        if ($term === null) {
            return;
        }
        $model = new DutyRequestModel();
        $id    = $params['id'] ?? '';
        $req   = $model->find($id);
        if ($req === null || !$model->cancelOwn($id, $_SESSION['staff_code'])) {
            $response->json(['success' => false, 'message' => 'No pending request of yours with that id.'], 404);
            return;
        }

        foreach ($this->coordinators() as $code) {
            WorkloadNotifier::queue($code, 'Duty request withdrawn', $req['duty'] . ' · ' . $req['course'] . ' (by ' . $_SESSION['staff_code'] . ')');
        }
        WorkloadNotifier::flush();
        $response->json(['success' => true, 'request' => $model->find($id)]);
    }

    // ------------------------------------------------------------------
    // Helpers. Each answers the error itself (json() ends the request).
    // ------------------------------------------------------------------

    /**
     * The timetable session of $course on $day at $start this semester:
     *   ['course', 'course_name', 'day', 'start_hour', 'duration_hours', 'session_type', 'room']
     * 400 for a malformed day/hour, 404 if there is no such session.
     */
    private function findSession(Response $response, string $course, string $day, string $start): array
    {
        $hour = filter_var($start, FILTER_VALIDATE_INT);
        if ($course === '' || !isset(DutyModel::WEEKDAYS[$day]) || $hour === false) {
            $this->bad($response, 'Say which session: course, day (mon … fri) and start hour.');
        }
        $stmt = Database::getConnection()->prepare(
            "SELECT ts.course_code, c.title, ts.day_of_week, ts.start_hour, ts.duration_hours, ts.session_type, ts.room_code
             FROM timetable_sessions ts JOIN courses c ON c.code = ts.course_code
             WHERE ts.course_code = :course AND ts.day_of_week = :day AND ts.start_hour = :start AND ts.semester = :sem
             ORDER BY ts.room_code LIMIT 1"
        );
        $stmt->execute(['course' => $course, 'day' => $day, 'start' => $hour, 'sem' => CourseWorkloadModel::semesterNumber()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            $response->json(['success' => false, 'message' => 'There is no such session on the timetable.'], 404);
        }
        return [
            'course'         => $row['course_code'],
            'course_name'    => $row['title'],
            'day'            => $row['day_of_week'],
            'start_hour'     => (int) $row['start_hour'],
            'duration_hours' => (int) $row['duration_hours'],
            'session_type'   => $row['session_type'],
            'room'           => $row['room_code'] ?? '',
        ];
    }

    /**
     * A request copies the session's hours, and duties are booked inside the
     * teaching day only (DutyModel::DAY_START .. DAY_END, as the
     * duty_requests CHECK requires). A session outside it (the real time
     * table has a 5-7 PM practical) gets a 409 that says so, instead of
     * failing on the CHECK.
     */
    private function insideTeachingDay(Response $response, array $s): void
    {
        $end = $s['start_hour'] + $s['duration_hours'];
        if ($s['start_hour'] < DutyModel::DAY_START || $end > DutyModel::DAY_END) {
            $response->json(['success' => false, 'message' => sprintf(
                'This session runs %d:00–%d:00, outside the teaching day (8:00–17:00): duties can only be booked inside it.',
                $s['start_hour'], $end)], 409);
        }
    }

    /**
     * The lecturer a request for $course is in the name of:
     *   - the caller, if they are one of its lecturers;
     *   - else, if they are one of its instructors, the lecturer in charge
     *     (its first lecturer by code);
     *   - else 403 (and 409 if the course has no lecturer to send it for).
     */
    private function requesterFor(Response $response, string $course): array
    {
        $me  = $_SESSION['staff_code'];
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            "SELECT s.code, s.name FROM course_staff cs JOIN staff s ON s.code = cs.staff_code
             WHERE cs.course_code = :course AND cs.assignment_role = 'lecturer' ORDER BY s.code"
        );
        $stmt->execute(['course' => $course]);
        $lecturers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($lecturers as $l) {
            if ($l['code'] === $me) {
                return $l;
            }
        }

        // An instructor of the course in the CURRENT term: someone who was on
        // it only in an archived term may not ask for it now.
        $stmt = $pdo->prepare(
            "SELECT 1 FROM course_support_staff
             WHERE term_id = :term AND course_code = :course AND staff_code = :me"
        );
        $stmt->execute(['term' => TermModel::current()['id'] ?? '', 'course' => $course, 'me' => $me]);
        if ($stmt->fetchColumn() === false) {
            $response->json(['success' => false, 'message' => "Only this course's lecturers and instructors can ask for staff for it."], 403);
        }
        if ($lecturers === []) {
            $response->json(['success' => false, 'message' => 'This course has no lecturer in charge to send the request for.'], 409);
        }
        return $lecturers[0];
    }

    /** The codes of every active Workload Coordinator (they get new requests). */
    private function coordinators(): array
    {
        return Database::getConnection()->query(
            "SELECT code FROM staff WHERE position = 'coordinator' AND status = 'active'"
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Answers 400 with $message (json() ends the request). */
    private function bad(Response $response, string $message): void
    {
        $response->json(['success' => false, 'message' => $message], 400);
    }

}
