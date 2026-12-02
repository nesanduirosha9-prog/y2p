<?php

namespace app\controllers\instructor;

use app\controllers\WorkloadGuards;
use app\core\Clock;
use app\core\Controller;
use app\core\Database;
use app\core\Request;
use app\core\Response;
use app\core\Uuid;
use app\models\AcademicCalendar;
use app\models\AvailabilityModel;
use app\models\CourseWorkloadModel;
use app\models\DutyModel;
use app\models\DutyRequestModel;
use app\models\TermModel;
use app\services\GroupPlacer;
use app\services\WorkloadNotifier;
use PDO;

// DutyRequestsController (academic staff): asking for support staff for a
// timetable session, from the Assign Staff panel on the staff timetable
// (js/instructor/timetable.js). The Coordinator decides at the top of
// Workload → Duties (coordinator\DutyDecisionsController::approve() / reject()).
//
//   GET    /workload/requests/session?course=CS2201&day=mon&start=8
//                                   session()  what the panel needs for one session
//   GET    /workload/requests/plan?course=…&day=…&start=…&date=…&mode=…
//                                   plan()     the Assign Staff bar's settings popup:
//                                              defaults, the week, and where the groups
//                                              can sit (GroupPlacer) with who can staff them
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
     * GET /workload/requests/plan: everything the Assign Staff bar's settings
     * popup shows, for one clicked session and one week.
     *   course, day, start   the clicked session (its key on the timetable)
     *   date                 any date in the chosen week (default: today)
     *   mode                 'session' (staff for this session) | 'extra' (an extra sitting)
     * Optional settings (each defaults as shown in `defaults`):
     *   category, rooms (halls|labs|both), pstart, len (the period),
     *   students, groups, auto (1 = Auto from seats), seat (1 | 0.5),
     *   per (staff per group), staff_n (staff when Groups = 1)
     * Answers:
     *   {session, lecturer, on_behalf, week: [{day, date, ok, why}],
     *    moved_from: null | 'the passed date' (no week chosen: opened on next week),
     *    students_known: false when the course has no student count,
     *    categories, rooms_options, defaults: {…}, settings: {…the values used…},
     *    groups, size, single: {date, start_hour, duration_hours, room, free, why} | null,
     *    options: [{slots: [{day, date, start_hour, duration_hours, tier, free, groups}]}],
     *    why: null | 'why nothing places', staff: {code: {name, duties, course}}}
     */
    public function plan(Request $request, Response $response)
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
        $course   = $this->courseInfo($response, $term, $s['course']);
        $mode     = ($q['mode'] ?? '') === 'extra' ? 'extra' : 'session';
        $picked   = $this->isoDate((string) ($q['date'] ?? ''));   // a week chosen in the mini calendar, or null
        $date     = $picked ?? Clock::today();

        $place = fn($d) => new GroupPlacer($term, $course, [
            'day' => $s['day'], 'start_hour' => $s['start_hour'], 'duration_hours' => $s['duration_hours'], 'room' => $s['room'],
        ], $d, [$_SESSION['staff_code'], $lecturer['code']]);
        $placer = $place($date);
        // No week chosen and the session's day has already passed this week
        // (G7): nothing could be asked for, so open on next week instead,
        // and say so. A week the sender picked is kept as it is.
        $movedFrom = null;
        $thisWeek  = array_column($placer->week(), 'date', 'day');
        if ($picked === null && ($thisWeek[$s['day']] ?? '9999') < Clock::today()) {
            $movedFrom = $thisWeek[$s['day']];
            $date      = (new \DateTimeImmutable(Clock::today()))->modify('+7 days')->format('Y-m-d');
            $placer    = $place($date);
        }

        // Defaults, then the settings the popup sent (each clamped).
        $category = DutyRequestModel::categoryFor($s['session_type']);
        $students = $course['students'] ?? 0;
        $roomSeats = $placer->seats($s['room'], 1);
        $staffN = !$course['target_is_default'] ? $course['target']
            : ($students > 0 ? max(1, min(20, (int) ceil(min($students, $roomSeats ?: $students) / 15))) : 2);
        $defaults = [
            'category' => $category,
            'title'    => DutyRequestModel::CATEGORIES[$category] . ' — ' . $s['course_name'],
            'rooms'    => GroupPlacer::DEFAULT_ROOMS[$category],
            'students' => $students,
            'start'    => $s['start_hour'],
            'len'      => $s['duration_hours'],
            'groups'   => $mode === 'extra' ? 2 : 1,
            'auto'     => $mode === 'extra',
            'seat'     => 1,
            'per'      => 2,
            'staff_n'  => $staffN,
        ];
        $int = fn($k, $min, $max, $d) => ($v = filter_var($q[$k] ?? null, FILTER_VALIDATE_INT)) === false || $v === null ? $d : max($min, min($max, $v));
        $cat = isset(DutyRequestModel::CATEGORIES[$q['category'] ?? '']) ? $q['category'] : $defaults['category'];
        $cfg = [
            'mode'     => $mode,
            'category' => $cat,
            'rooms'    => isset(GroupPlacer::ROOMS[$q['rooms'] ?? '']) ? $q['rooms'] : GroupPlacer::DEFAULT_ROOMS[$cat],
            'start'    => $int('pstart', 8, 16, $defaults['start']),
            'len'      => $int('len', 1, 4, $defaults['len']),
            'students' => $int('students', 1, 2000, max(1, $students)),
            'auto'     => isset($q['auto']) ? $q['auto'] === '1' : $defaults['auto'],
            'seat'     => ($q['seat'] ?? '') === '0.5' ? 0.5 : 1,
            'per'      => $int('per', 1, 20, $defaults['per']),
            'staff_n'  => $int('staff_n', 1, 20, $defaults['staff_n']),
        ];
        $cfg['groups'] = $int('groups', $mode === 'extra' ? 2 : 1, GroupPlacer::MAX_GROUPS, $defaults['groups']);
        if (!$cfg['auto']) {
            $cfg['seat'] = 1;   // Half seats belongs to Auto from seats (decided 2026-12-01)
        }

        $single  = null;
        $options = [];
        $why     = null;
        $size    = $cfg['students'];
        if ($cfg['auto']) {
            $r = $placer->auto($cfg);
            $cfg['groups'] = $r['groups'];
            [$size, $options, $why] = [$r['size'], $r['options'], $r['why']];
        } elseif ($cfg['groups'] > 1) {
            $r = $placer->place($cfg['groups'], $cfg);
            [$size, $options, $why] = [$r['size'], $r['options'], $r['why']];
        }
        if ($mode === 'session' && $cfg['groups'] === 1) {
            $single = $placer->single($cfg['start'], $cfg['len']);
            $single['free'] = array_column($single['free'], 'code');
            $why = $single['why'];
        }

        // Names and loads of everyone listed anywhere, for the popup.
        $staff = [];
        $probeSlots = $single ? [[$single['date'], $single['start_hour'], $single['duration_hours']]] : [];
        foreach ($options as $o) {
            foreach ($o['slots'] as $sl) {
                $probeSlots[] = [$sl['date'], $sl['start_hour'], $sl['duration_hours']];
            }
        }
        foreach ($probeSlots as [$d, $h, $l]) {
            foreach ($placer->freeStaff($d, $h, $l) as $row) {
                $staff[$row['code']] = ['name' => $row['name'], 'duties' => $row['duties'], 'course' => $row['course']];
            }
        }

        $response->json([
            'success'       => true,
            'session'       => $s,
            'lecturer'      => $lecturer,
            'on_behalf'     => $lecturer['code'] !== $_SESSION['staff_code'],
            'week'          => $placer->week(),
            'moved_from'    => $movedFrom,                       // the passed date, when it opened on next week
            'students_known' => ($course['students'] ?? 0) > 0,  // false: the course has no student count (G6)
            'categories'    => DutyRequestModel::CATEGORIES,
            'rooms_options' => GroupPlacer::ROOMS,
            'default_rooms' => GroupPlacer::DEFAULT_ROOMS,
            'defaults'      => $defaults,
            'settings'      => $cfg,
            'groups'        => $cfg['groups'],
            'size'          => $size,
            'room_seats'    => $roomSeats,
            'single'        => $single,
            'options'       => $options,
            'why'           => $why,
            'staff'         => $staff,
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
        if (isset($body['groups'])) {
            $this->storeGroups($response, $term, $body, $s, $lecturer);
            return;
        }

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
        $this->notAskedYet($response, $s['course'], array_map(fn($d) => [$d, $s['start_hour'], $s['duration_hours']], $dates));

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
     * POST /workload/requests with `groups` (the Assign Staff bar): one week,
     * one or more groups, each saved as its own request with its room, time,
     * date, staff count and named staff. Several groups share a group_id and
     * are decided as one.
     *   {course_code, day_of_week, start_hour,       the clicked session
     *    kind: 'session' | 'extra', category, title, note?, seating?: 'full' | 'half',
     *    groups: [{day, start_hour, duration_hours, room, size, headcount, staff: [codes]}, …]}
     * Every group is checked again here (GroupPlacer: time, students free,
     * room free and big enough, staff free); nothing is saved unless all pass.
     */
    private function storeGroups(Response $response, array $term, array $body, array $s, array $lecturer): void
    {
        $kind = ($body['kind'] ?? '') === 'extra' ? 'extra' : 'session';
        $category = $this->text($body, 'category');
        if (!isset(DutyRequestModel::CATEGORIES[$category])) {
            $this->bad($response, 'Pick a category: ' . implode(', ', DutyRequestModel::CATEGORIES) . '.');
        }
        $title = $this->text($body, 'title');
        if (mb_strlen($title) < 3 || mb_strlen($title) > 150) {
            $this->bad($response, 'The title must be 3 to 150 characters.');
        }
        $note = $this->text($body, 'note');
        if (mb_strlen($note) > 255) {
            $this->bad($response, 'The note must be 255 characters or fewer.');
        }
        $groups = $body['groups'];
        if (!is_array($groups) || $groups === [] || count($groups) > GroupPlacer::MAX_GROUPS || !array_is_list($groups)) {
            $this->bad($response, 'Send 1 to ' . GroupPlacer::MAX_GROUPS . ' groups.');
        }
        if ($kind === 'extra' && count($groups) < 2) {
            $this->bad($response, 'An extra session has at least 2 groups.');
        }
        $date = $this->isoDate((string) ($body['date'] ?? '')) ?? Clock::today();

        $course = $this->courseInfo($response, $term, $s['course']);
        $placer = new GroupPlacer($term, $course, [
            'day' => $s['day'], 'start_hour' => $s['start_hour'], 'duration_hours' => $s['duration_hours'], 'room' => $s['room'],
        ], $date, [$_SESSION['staff_code'], $lecturer['code']]);
        $active = array_column(array_filter((new CourseWorkloadModel())->roster(), fn($p) => $p['active']), 'code');
        $single = $kind === 'session' && count($groups) === 1;
        // Seats each group's room was counted with (067): half for spaced
        // seating. Groups = 1 keeps the class in its own room, where seats
        // aren't counted, so it has none.
        $seating = $single ? null : (($body['seating'] ?? 'full') === 'half' ? 'half' : 'full');

        $clean = [];
        foreach ($groups as $i => $g) {
            $n = 'Group ' . ($i + 1);
            $day   = is_array($g) ? (string) ($g['day'] ?? '') : '';
            $start = filter_var($g['start_hour'] ?? null, FILTER_VALIDATE_INT);
            $len   = filter_var($g['duration_hours'] ?? null, FILTER_VALIDATE_INT);
            $room  = strtoupper((string) ($g['room'] ?? ''));
            $size  = filter_var($g['size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000]]);
            $head  = filter_var($g['headcount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
            $named = $g['staff'] ?? [];
            if (!isset(DutyModel::WEEKDAYS[$day]) || $start === false || $len === false || $size === false) {
                $this->bad($response, "$n: say the day, start hour, length and size.");
            }
            if ($head === false) {
                $this->bad($response, "$n: staff needed must be a whole number from 1 to 20.");
            }
            if (!is_array($named) || array_filter($named, fn($c) => !is_string($c)) !== []) {
                $this->bad($response, "$n: staff must be a list of staff codes.");
            }
            $named = array_map('strtoupper', $named);
            if (count(array_unique($named)) !== count($named)) {
                $this->bad($response, "$n: someone is named twice.");
            }
            if ($head < count($named)) {
                $this->bad($response, "$n: staff needed must be at least the " . count($named) . ' named.');
            }
            // Groups = 1 for a session: the class stays in its room, over a
            // period that overlaps the session (seats don't count).
            if ($single) {
                $plan = $placer->single($start, $len);
                if ($plan['why'] !== null || $plan['start_hour'] !== $start || $plan['room'] !== $room) {
                    $this->bad($response, $plan['why'] ?? 'That period or room changed. Open the settings again.');
                }
            } elseif (($p = $placer->groupProblem($day, $start, $len, $room, $size)) !== null) {
                $this->bad($response, "$n: $p");
            } elseif ($seating === 'half' && $size > $placer->seats($room, 0.5)) {
                $this->bad($response, "$n: $room seats " . $placer->seats($room, 0.5) . " with half seats, not $size.");
            }
            $iso = $placer->dateOf($day);
            foreach ($named as $code) {
                if (!in_array($code, $active, true)) {
                    $this->bad($response, "$n: $code isn't an active junior staff member.");
                }
                if (($why = $placer->staffProblem($code, $iso, $start, $len)) !== '') {
                    $this->bad($response, "$n: $code can't take it ($why).");
                }
            }
            $clean[] = ['day' => $day, 'date' => $iso, 'start' => $start, 'len' => $len, 'room' => $room,
                        'size' => $size, 'head' => $head, 'named' => $named];
        }
        // Asked already? A pending request of this course on one of these
        // dates at an overlapping time would be staffed twice if both were
        // approved, so the sender withdraws the old one first.
        $this->notAskedYet($response, $s['course'], array_map(fn($g) => [$g['date'], $g['start'], $g['len']], $clean));
        // Groups at overlapping times on the same date: different rooms, different people.
        foreach ($clean as $i => $a) {
            foreach ($clean as $j => $b) {
                if ($j <= $i || $a['date'] !== $b['date'] || !($a['start'] < $b['start'] + $b['len'] && $b['start'] < $a['start'] + $a['len'])) {
                    continue;
                }
                if ($a['room'] === $b['room']) {
                    $this->bad($response, 'Groups ' . ($i + 1) . ' and ' . ($j + 1) . " are in {$a['room']} at the same time.");
                }
                if ($both = array_intersect($a['named'], $b['named'])) {
                    $this->bad($response, implode(', ', $both) . ' is named for two groups at the same time.');
                }
            }
        }

        $me      = $_SESSION['staff_code'];
        $model   = new DutyRequestModel();
        $groupId = count($clean) > 1 ? Uuid::v4() : null;
        $ids     = [];
        $pdo     = Database::getConnection();
        $pdo->beginTransaction();
        try {
            foreach ($clean as $i => $g) {
                $ids[] = $model->create($pdo, [
                    'requester'      => $lecturer['code'],
                    'sent_by'        => $me,
                    'course'         => $s['course'],
                    'category'       => $category,
                    'kind'           => $kind,
                    'group_id'       => $groupId,
                    'group_no'       => $groupId === null ? null : $i + 1,
                    'group_size'     => $g['size'],   // Groups = 1 too: the class size the Coordinator sees
                    'seating'        => $seating,
                    'session_day'    => $s['day'],    // the session clicked (067)
                    'session_start'  => $s['start_hour'],
                    'title'          => $title,
                    'room'           => $g['room'],
                    'start_hour'     => $g['start'],
                    'duration_hours' => $g['len'],
                    'headcount'      => $g['head'],
                    'note'           => $note,
                ], [$g['date']], $g['named']);
            }
            $staffTotal = array_sum(array_column($clean, 'head'));
            $line = $title . ' · ' . $s['course'] . ' · '
                . ($groupId === null ? '' : count($clean) . ' groups · ')
                . (new \DateTimeImmutable($clean[0]['date']))->format('D j M') . ' · ' . $staffTotal . ' people'
                . ($kind === 'extra' ? ' (extra session)' : '')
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
        $response->json(['success' => true, 'requests' => array_map(fn($id) => $model->find($id), $ids)]);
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
        // A grouped request is withdrawn as one.
        foreach ($model->groupIds($id) as $other) {
            if ($other !== $id) {
                $model->cancelOwn($other, $_SESSION['staff_code']);
            }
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
             FROM course_sessions ts JOIN courses c ON c.code = ts.course_code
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
     *     (its lead lecturer, course_staff.is_lead);
     *   - else 403 (and 409 if the course has no lecturer to send it for).
     */
    private function requesterFor(Response $response, string $course): array
    {
        $me  = $_SESSION['staff_code'];
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            "SELECT s.code, s.name FROM course_staff cs JOIN staff s ON s.code = cs.staff_code
             WHERE cs.course_code = :course AND cs.assignment_role = 'lecturer'
             ORDER BY cs.is_lead DESC, s.code"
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

    /**
     * The course as GroupPlacer needs it: its cohort (department, semester,
     * year), students and staff target this term, and its instructors.
     */
    private function courseInfo(Response $response, array $term, string $code): array
    {
        $stmt = Database::getConnection()->prepare("SELECT department, semester, year_of_study FROM courses WHERE code = :c");
        $stmt->execute(['c' => $code]);
        $c = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($c === false) {
            $response->json(['success' => false, 'message' => 'There is no such course.'], 404);
        }
        $row = (new CourseWorkloadModel())->course($term, $code) ?? [];
        return [
            'code'              => $code,
            'department'        => $c['department'],
            'semester'          => (int) $c['semester'],
            'year'              => (int) $c['year_of_study'],
            'students'          => $row['students'] ?? null,
            'target'            => $row['target'] ?? 2,
            'target_is_default' => $row['target_is_default'] ?? true,
            'instructors'       => $row['instructors'] ?? [],
        ];
    }

    /**
     * 409 if $course already has a PENDING request (this term) on one of
     * $periods' dates at an overlapping time. $periods: [[date, start, len], …].
     * The message names the old request so the sender can find and withdraw it.
     */
    private function notAskedYet(Response $response, string $course, array $periods): void
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT q.title, q.start_hour, q.duration_hours
             FROM duty_requests q JOIN duty_request_dates d ON d.request_id = q.id
             WHERE q.course_code = :course AND q.status = 'pending' AND q.term_id = :term AND d.duty_date = :date
               AND q.start_hour < :end AND q.start_hour + q.duration_hours > :start
             LIMIT 1"
        );
        foreach ($periods as [$date, $start, $len]) {
            $stmt->execute(['course' => $course, 'term' => TermModel::current()['id'] ?? '', 'date' => $date, 'start' => $start, 'end' => $start + $len]);
            if (($old = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $response->json(['success' => false, 'message' => sprintf(
                    '%s already has a request waiting for the Coordinator on %s, %d:00–%d:00 ("%s"). Withdraw it first, or wait for the decision.',
                    $course, (new \DateTimeImmutable($date))->format('D j M'), $old['start_hour'],
                    $old['start_hour'] + $old['duration_hours'], $old['title'])], 409);
            }
        }
    }

    /** $value if it is a real 'YYYY-MM-DD' date, else null. */
    private function isoDate(string $value): ?string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d !== false && $d->format('Y-m-d') === $value ? $value : null;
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
