<?php

namespace app\services;

use app\core\Clock;
use app\core\Database;
use app\models\AcademicCalendar;
use app\models\DutyModel;
use app\models\ScheduleRequestModel;
use PDO;

// GroupPlacer: where the groups of a staff request can sit in ONE week, and
// who can staff them. Used by the timetable's Assign Staff bar
// (instructor\DutyRequestsController::plan() to suggest, store() to re-check).
//
// A class of S students is split into G equal groups (sizes within 1). Each
// group needs its own room, with enough seats, and `per` staff. Groups at the
// same time need different rooms and different people; groups at different
// times can share people.
//
// 1. CANDIDATE TIMES this week (Mon-Fri of the chosen date's week): every
//    teaching day from today on, every start hour whose period (start +
//    length) ends by 5 PM and doesn't cross the 12-1 lunch hour, where the
//    cohort (the course's department, semester and year) has no OTHER
//    course's session. Tiers, lower is better:
//      0  the clicked session (mode 'session' only; must be used)
//      1  overlaps another of this course's own sessions (the cohort is
//         free for it, and its room is the course's own)
//      2  any other free time
//    Mode 'extra' never uses the clicked session's own time.
// 2. CAPACITY of a time = min(free rooms of the allowed type with seats >=
//    group size, floor(free staff / per)). Free room: no other course's
//    session, duty or approved schedule request's session in it then
//    (Phase C); the course's twins and its own duties don't count
//    (roomFree(), the same rule as RequestRoomCheck). Free staff: DutyAllocator
//    (free every hour, not on leave, active, not paused, not booked).
// 3. FEWEST TIMES FIRST: k = 1, 2, 3 non-overlapping times whose capacities
//    add up to G. Stop at the first k that works.
// 4. SCORE: tier total, then closeness to the clicked session, then rooms
//    on fewer floors, then fewer empty seats. Keep the best MAX_OPTIONS.
// 5. FILL: best time first; per time, rooms halls-before-labs then smallest;
//    staff dealt in turns from DutyAllocator::ranked(), counting earlier
//    times' picks (picked once = below everyone else).
//
// The rules were tested on the design mockup (placer_test.js: 17 scenarios,
// invariants on every option) before this port; keep them in step.
class GroupPlacer
{
    public const MAX_GROUPS  = 10;
    public const MAX_SLOTS   = 3;
    public const MAX_OPTIONS = 10;
    public const ROOMS = ['halls' => 'Lecture halls', 'labs' => 'Labs', 'both' => 'Lecture halls + labs'];
    public const DEFAULT_ROOMS = ['practical' => 'labs', 'tutorial' => 'both', 'assessment' => 'both'];

    private array $course;      // ['code', 'department', 'semester', 'year', 'instructors' => [codes]]
    private array $session;     // ['day', 'start_hour', 'duration_hours', 'room']
    private array $exclude;     // never offered as staff (the lecturer, the sender)
    private array $family;      // the course and its twins (RequestRoomCheck::family()): never block its rooms
    private array $week = [];   // 'mon' => ['date' => '2026-12-07', 'why' => null | 'reason']
    private array $sessions;    // this semester's timetable rows
    private array $rooms = [];  // code => ['type' => 'lab', 'capacity' => 30]
    private array $duties;      // DutyModel::between() for the week
    private array $extra;       // ScheduleRequestModel::approvedBetween() for the week
    private DutyAllocator $alloc;
    private array $freeCache = [];

    public function __construct(array $term, array $course, array $session, string $dateInWeek, array $exclude)
    {
        $this->course  = $course;
        $this->session = $session;
        $this->exclude = $exclude;

        $monday = DutyAllocator::weekOf($dateInWeek);
        $friday = (new \DateTimeImmutable($monday))->modify('+4 days')->format('Y-m-d');
        $day = new \DateTimeImmutable($monday);
        foreach (array_keys(DutyModel::WEEKDAYS) as $key) {
            $iso = $day->format('Y-m-d');
            $why = null;
            if ($iso < Clock::today()) {
                $why = 'This day has passed.';
            } elseif ($iso > $term['end']) {
                $why = 'After the last teaching week.';
            } elseif (!AcademicCalendar::isTeachingDay($term, $iso)) {
                $why = AcademicCalendar::whyNot($term, $iso, 'teaching') ?? 'Not a teaching day.';
            }
            $this->week[$key] = ['date' => $iso, 'why' => $why];
            $day = $day->modify('+1 day');
        }

        $pdo  = Database::getConnection();
        $this->family = RequestRoomCheck::family($pdo, $course['code']);
        $stmt = $pdo->prepare(
            "SELECT course_code, room_code, day_of_week, start_hour, duration_hours, department, semester, year_of_study
             FROM course_sessions WHERE semester = :sem"
        );
        $stmt->execute(['sem' => $course['semester']]);
        $this->sessions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($pdo->query("SELECT code, type, capacity FROM rooms")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $this->rooms[$r['code']] = ['type' => $r['type'], 'capacity' => (int) $r['capacity']];
        }
        $this->duties = (new DutyModel())->between($monday, $friday);
        $this->extra  = (new ScheduleRequestModel())->approvedBetween($monday, $friday, $term);
        $this->alloc  = DutyAllocator::load($monday, $friday);
    }

    /** The week: [['day' => 'mon', 'date' => '2026-12-07', 'ok' => true, 'why' => null], …] */
    public function week(): array
    {
        $out = [];
        foreach ($this->week as $day => $w) {
            $out[] = ['day' => $day, 'date' => $w['date'], 'ok' => $w['why'] === null, 'why' => $w['why']];
        }
        return $out;
    }

    /** The date of weekday $day in this week. */
    public function dateOf(string $day): string
    {
        return $this->week[$day]['date'];
    }

    // ------------------------------------------------------------------
    // Rules for one time and one room
    // ------------------------------------------------------------------

    /** Why a period can't be used ('… crosses the 12–1 lunch hour'), or null. */
    public static function periodProblem(int $start, int $len): ?string
    {
        $label = fn($h) => ($h % 12 === 0 ? 12 : $h % 12) . ($h >= 12 ? ' PM' : ' AM');
        if ($len < 1 || $len > 4) {
            return 'The length must be 1 to 4 hours.';
        }
        if ($start < DutyModel::DAY_START || $start === DutyModel::LUNCH) {
            return 'A period starts from 8 AM, never at 12.';
        }
        if ($start + $len > 17) {
            return $label($start) . ' + ' . $len . ' h runs past 5 PM.';
        }
        if ($start < DutyModel::LUNCH && $start + $len > DutyModel::LUNCH) {
            return $label($start) . ' + ' . $len . ' h crosses the 12–1 lunch hour.';
        }
        return null;
    }

    private static function overlap(int $a, int $la, int $b, int $lb): bool
    {
        return $a < $b + $lb && $b < $a + $la;
    }

    /**
     * Does the cohort have ANOTHER course's session overlapping this period?
     * The sessions come from course_sessions (migration 066): a class an IS
     * course shares with an SCS twin also keeps the twin's year busy.
     */
    public function cohortBusy(string $day, int $start, int $len): bool
    {
        foreach ($this->sessions as $s) {
            if ($s['day_of_week'] === $day && $s['course_code'] !== $this->course['code']
                && $s['department'] === $this->course['department']
                && (int) $s['year_of_study'] === (int) $this->course['year']
                && self::overlap((int) $s['start_hour'], (int) $s['duration_hours'], $start, $len)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Is $room free that date and period: no session, duty or approved extra
     * session of ANOTHER course in it? "Another" is outside the course's
     * family (RequestRoomCheck::family(): the course and its twins), the same
     * rule Approve checks. So a twin's own classroom, which the timetable
     * keeps under its host's code, is free for it, and so is a room holding
     * the course's own earlier duty (asking again for the same class).
     */
    public function roomFree(string $room, string $date, string $day, int $start, int $len): bool
    {
        foreach ($this->sessions as $s) {
            if ($s['room_code'] === $room && $s['day_of_week'] === $day && !in_array($s['course_code'], $this->family, true)
                && self::overlap((int) $s['start_hour'], (int) $s['duration_hours'], $start, $len)) {
                return false;
            }
        }
        foreach ($this->duties as $d) {
            if ($d['room'] === $room && $d['date'] === $date && !in_array($d['course'], $this->family, true)
                && self::overlap($d['start_hour'], $d['duration_hours'], $start, $len)) {
                return false;
            }
        }
        foreach ($this->extra as $e) {
            if ($e['room'] === $room && $e['date'] === $date && !in_array($e['course'], $this->family, true)
                && self::overlap($e['start_hour'], $e['end_hour'] - $e['start_hour'], $start, $len)) {
                return false;
            }
        }
        return true;
    }

    /** Is $room one the lecturer allowed ('halls' | 'labs' | 'both')? */
    private function roomAllowed(string $room, string $rooms): bool
    {
        $type = $this->rooms[$room]['type'] ?? null;
        return $type !== null && ($rooms === 'both' || ($rooms === 'labs') === ($type === 'lab'));
    }

    /** Seats a room offers: its capacity, or half of it for spaced seating. */
    public function seats(string $room, float $seat): int
    {
        return (int) floor(($this->rooms[$room]['capacity'] ?? 0) * $seat);
    }

    public function roomExists(string $room): bool
    {
        return isset($this->rooms[$room]);
    }

    /** Staff free for that date and period, best first (DutyAllocator::ranked()). */
    public function freeStaff(string $date, int $start, int $len, array $used = []): array
    {
        $key = $date . '|' . $start . '|' . $len . '|' . json_encode($used);
        if (!isset($this->freeCache[$key])) {
            $probe = ['id' => '__probe', 'date' => $date, 'slots' => DutyModel::slotsFor($start, $len), 'assigned' => []];
            $this->freeCache[$key] = $this->alloc->ranked($probe, $this->course['instructors'], $used, $this->exclude);
        }
        return $this->freeCache[$key];
    }

    /** Why $code can't take that date and period ('' if they can). */
    public function staffProblem(string $code, string $date, int $start, int $len): string
    {
        $probe = ['id' => '__probe', 'date' => $date, 'slots' => DutyModel::slotsFor($start, $len), 'assigned' => []];
        return $this->alloc->reasonsAgainst($code, $probe)[0] ?? '';
    }

    /**
     * Why one group can't sit at that date, period and room, or null. Used by
     * store() to re-check what the page sends. $own: the clicked session's
     * class staying in its own room (Groups = 1), where seats don't count.
     */
    public function groupProblem(string $day, int $start, int $len, string $room, int $size, bool $own = false): ?string
    {
        if (!isset($this->week[$day])) {
            return 'Pick a weekday.';
        }
        if ($this->week[$day]['why'] !== null) {
            return DutyModel::WEEKDAYS[$day] . ': ' . $this->week[$day]['why'];
        }
        if (($p = self::periodProblem($start, $len)) !== null) {
            return $p;
        }
        if ($this->week[$day]['date'] === Clock::today() && $start <= (int) Clock::now()->format('G')) {
            return 'That time today has already started.';
        }
        if ($this->cohortBusy($day, $start, $len)) {
            return 'The students have another class then.';
        }
        if (!isset($this->rooms[$room])) {
            return $room . ' is not a room.';
        }
        if (!$this->roomFree($room, $this->week[$day]['date'], $day, $start, $len)) {
            return $room . ' is taken then.';
        }
        if (!$own && $size > $this->rooms[$room]['capacity']) {
            return $room . ' seats ' . $this->rooms[$room]['capacity'] . ', not ' . $size . '.';
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Groups = 1: the clicked session's class in its own room
    // ------------------------------------------------------------------

    /**
     * Staff for the clicked session itself, over Start + Length. When the
     * length is longer than the session and Start is the session's, the extra
     * hours go AFTER it, else BEFORE it (decided 2026-12-01). If its room is
     * taken for the extra hours, another free room of the same type.
     *   ['date', 'day', 'start_hour', 'duration_hours', 'room', 'free' => [ranked rows], 'why' => null]
     */
    public function single(int $start, int $len): array
    {
        $s = $this->session;
        $windows = [$start];
        if ($len > $s['duration_hours'] && $start === $s['start_hour']) {
            $windows[] = $s['start_hour'] - ($len - $s['duration_hours']);   // before
        }
        $label = fn($h) => ($h % 12 === 0 ? 12 : $h % 12) . ($h >= 12 ? ' PM' : ' AM');
        $reasons = [];   // one per window tried, so the lecturer sees why each failed
        foreach ($windows as $n => $w) {
            $tag = count($windows) > 1 ? ($n === 0 ? 'After the session' : 'Before it') . ' (' . $label($w) . '–' . $label($w + $len) . '): ' : '';
            if (!self::overlap($w, $len, $s['start_hour'], $s['duration_hours'])) {
                $reasons[] = $tag . 'The period must overlap the session.';
                continue;
            }
            $why = null;
            $rooms = [$s['room']];
            foreach ($this->rooms as $code => $r) {
                if ($code !== $s['room'] && $r['type'] === ($this->rooms[$s['room']]['type'] ?? '')) {
                    $rooms[] = $code;
                }
            }
            foreach ($rooms as $room) {
                if ($room === '' || !isset($this->rooms[$room])) {
                    continue;
                }
                $p = $this->groupProblem($s['day'], $w, $len, $room, 0, true);
                if ($p === null) {
                    $date = $this->week[$s['day']]['date'];
                    return ['date' => $date, 'day' => $s['day'], 'start_hour' => $w, 'duration_hours' => $len,
                            'room' => $room, 'free' => $this->freeStaff($date, $w, $len), 'why' => null];
                }
                $why = $why ?? $p;
                if (str_contains($p, 'taken')) {
                    continue;      // try the next room
                }
                break;             // a time problem: no room helps
            }
            $reasons[] = $tag . ($why ?? 'No room is free.');
        }
        return ['date' => $this->week[$s['day']]['date'] ?? '', 'day' => $s['day'], 'start_hour' => $start,
                'duration_hours' => $len, 'room' => $s['room'], 'free' => [], 'why' => implode(' ', $reasons) ?: 'No time fits.'];
    }

    // ------------------------------------------------------------------
    // Groups >= 2
    // ------------------------------------------------------------------

    /**
     * Placements for G groups. $cfg: mode ('session'|'extra'), start, len,
     * students, seat (1 | 0.5), rooms ('halls'|'labs'|'both'), per.
     *   ['size' => 54, 'options' => [['slots' => [slot, …]], …], 'why' => null | 'reason']
     * slot: ['day', 'date', 'start_hour', 'duration_hours', 'tier',
     *        'free' => [codes, best first], 'groups' => [['no', 'room', 'seats', 'size', 'staff' => [codes]], …]]
     */
    public function place(int $G, array $cfg): array
    {
        $students = $cfg['students'];
        $size = (int) ceil($students / max(1, $G));
        if ($G > $students) {
            return ['size' => $size, 'options' => [], 'why' => "$G groups is more than the $students students. Lower Groups."];
        }
        $s = $this->session;
        if ($cfg['mode'] === 'session' && ($p = self::periodProblem($cfg['start'], $cfg['len'])) !== null) {
            return ['size' => $size, 'options' => [], 'why' => "This session's period: $p Change Start or Length."];
        }

        // 1-2. Candidate times and what each can hold.
        $ref = array_search($s['day'], array_keys(DutyModel::WEEKDAYS), true) * 10 + $s['start_hour'];
        $cands = [];
        foreach ($this->week as $day => $w) {
            if ($w['why'] !== null) {
                continue;
            }
            for ($h = DutyModel::DAY_START; $h <= 16; $h++) {
                $onSession = $day === $s['day'] && self::overlap($h, $cfg['len'], $s['start_hour'], $s['duration_hours']);
                if ($cfg['mode'] === 'session' && $onSession && $h !== $cfg['start']) {
                    continue;   // only the chosen period on the clicked session
                }
                if ($cfg['mode'] === 'extra' && $onSession) {
                    continue;   // an extra sitting is at another time
                }
                if (self::periodProblem($h, $cfg['len']) !== null || $this->cohortBusy($day, $h, $cfg['len'])) {
                    continue;
                }
                if ($w['date'] === Clock::today() && $h <= (int) Clock::now()->format('G')) {
                    continue;
                }
                $tier = $onSession ? 0 : ($this->courseSessionAt($day, $h, $cfg['len']) ? 1 : 2);
                $rooms = [];
                foreach (array_keys($this->rooms) as $room) {
                    if ($this->roomAllowed($room, $cfg['rooms']) && $this->seats($room, $cfg['seat']) >= $size
                        && $this->roomFree($room, $w['date'], $day, $h, $cfg['len'])) {
                        $rooms[] = $room;
                    }
                }
                // halls before labs, then the smallest that fits, then code
                usort($rooms, fn($a, $b) => [$this->rooms[$a]['type'] === 'lab', $this->rooms[$a]['capacity'], $a]
                                        <=> [$this->rooms[$b]['type'] === 'lab', $this->rooms[$b]['capacity'], $b]);
                $free = $this->freeStaff($w['date'], $h, $cfg['len']);
                $cap  = min(count($rooms), intdiv(count($free), max(1, $cfg['per'])));
                $dist = abs(array_search($day, array_keys(DutyModel::WEEKDAYS), true) * 10 + $h - $ref);
                $cands[] = ['day' => $day, 'date' => $w['date'], 'start' => $h, 'tier' => $tier,
                            'rooms' => $rooms, 'cap' => $cap, 'dist' => $dist];
            }
        }
        $must = null;
        foreach ($cands as $i => $c) {
            if ($c['tier'] === 0) {
                $must = $i;
            }
        }
        if ($cfg['mode'] === 'session' && $must === null) {
            return ['size' => $size, 'options' => [], 'why' => $this->sessionWhy($cfg)];
        }
        $cands = array_values(array_filter($cands, fn($c) => $c['cap'] > 0));
        usort($cands, fn($a, $b) => [$a['tier'], $a['dist']] <=> [$b['tier'], $b['dist']]);
        $hasMust = $cfg['mode'] !== 'session' || array_filter($cands, fn($c) => $c['tier'] === 0) !== [];
        if (!$hasMust) {
            return ['size' => $size, 'options' => [], 'why' => $this->why($G, $size, $cfg, true)];
        }

        // 3. Fewest times first.
        for ($k = 1; $k <= self::MAX_SLOTS; $k++) {
            $found = [];
            $this->combos($cands, $k, 0, [], $G, $cfg, $found);
            if ($found) {
                $options = [];
                foreach (array_slice($found, 0, 40) as $combo) {
                    $options[] = $this->build($combo, $G, $cfg);
                }
                // 4. Score.
                usort($options, fn($a, $b) => $a['score'] <=> $b['score']);
                $options = array_map(fn($o) => ['slots' => $o['slots']], array_slice($options, 0, self::MAX_OPTIONS));
                return ['size' => $size, 'options' => $options, 'why' => null];
            }
        }
        return ['size' => $size, 'options' => [], 'why' => $this->why($G, $size, $cfg)];
    }

    /** Does one of this course's own sessions overlap that period? (tier 1) */
    private function courseSessionAt(string $day, int $start, int $len): bool
    {
        foreach ($this->sessions as $s) {
            if ($s['course_code'] === $this->course['code'] && $s['day_of_week'] === $day
                && self::overlap((int) $s['start_hour'], (int) $s['duration_hours'], $start, $len)) {
                return true;
            }
        }
        return false;
    }

    /** Depth-first: every set of $k non-overlapping times holding >= $G groups. */
    private function combos(array $cands, int $k, int $from, array $chosen, int $G, array $cfg, array &$found): void
    {
        if (count($found) >= 400) {
            return;   // enough to choose the best from (they come best-first)
        }
        if (count($chosen) === $k) {
            $hasMust = $cfg['mode'] !== 'session' || array_filter($chosen, fn($c) => $c['tier'] === 0) !== [];
            if ($hasMust && array_sum(array_column($chosen, 'cap')) >= $G) {
                $found[] = $chosen;
            }
            return;
        }
        for ($i = $from; $i < count($cands); $i++) {
            foreach ($chosen as $c) {
                if ($c['date'] === $cands[$i]['date'] && self::overlap($c['start'], $cfg['len'], $cands[$i]['start'], $cfg['len'])) {
                    continue 2;   // the same students can't be in two places
                }
            }
            $chosen[] = $cands[$i];
            $this->combos($cands, $k, $i + 1, $chosen, $G, $cfg, $found);
            array_pop($chosen);
        }
    }

    /** 5. Fill one set of times: sizes, rooms, staff; with its score. */
    private function build(array $combo, int $G, array $cfg): array
    {
        usort($combo, fn($a, $b) => [$a['tier'], $a['dist']] <=> [$b['tier'], $b['dist']]);
        $sizes = [];
        for ($i = 0; $i < $G; $i++) {
            $sizes[] = intdiv($cfg['students'], $G) + ($i < $cfg['students'] % $G ? 1 : 0);
        }
        $used = [];
        $slots = [];
        $g = 0;
        $floors = [];
        $empty = 0;
        foreach ($combo as $c) {
            if ($g >= $G) {
                break;
            }
            $take = min($c['cap'], $G - $g);
            $free = array_column($this->freeStaff($c['date'], $c['start'], $cfg['len'], $used), 'code');
            $groups = [];
            for ($j = 0; $j < $take; $j++, $g++) {
                $room = $c['rooms'][$j];
                $groups[] = ['no' => $g + 1, 'room' => $room, 'seats' => $this->seats($room, $cfg['seat']),
                             'size' => $sizes[$g], 'staff' => []];
                $floors[preg_replace('/\d\d$/', '', $room)] = true;
                $empty += $this->seats($room, $cfg['seat']) - $sizes[$g];
            }
            foreach (array_slice($free, 0, $take * $cfg['per']) as $i => $code) {
                $groups[$i % $take]['staff'][] = $code;
                $used[$code] = ($used[$code] ?? 0) + 1;
            }
            $slots[] = ['day' => $c['day'], 'date' => $c['date'], 'start_hour' => $c['start'],
                        'duration_hours' => $cfg['len'], 'tier' => $c['tier'], 'free' => $free, 'groups' => $groups];
        }
        $score = [array_sum(array_column($combo, 'tier')), array_sum(array_column($combo, 'dist')), count($floors), $empty];
        return ['slots' => $slots, 'score' => $score];
    }

    /** Why the clicked session's own period can't take any group. */
    private function sessionWhy(array $cfg): string
    {
        $s = $this->session;
        $w = $this->week[$s['day']];
        if ($w['why'] !== null) {
            return DutyModel::WEEKDAYS[$s['day']] . ' ' . (new \DateTimeImmutable($w['date']))->format('j M') . ': ' . $w['why'];
        }
        if ($this->cohortBusy($s['day'], $cfg['start'], $cfg['len'])) {
            return 'The students have another class during the longer period. Change Start or Length.';
        }
        return 'This session cannot be used at that time.';
    }

    /** Why nothing places, with advice that is actually possible. */
    private function why(int $G, int $size, array $cfg, bool $atSession = false): string
    {
        $biggest = 0;
        foreach (array_keys($this->rooms) as $room) {
            if ($this->roomAllowed($room, $cfg['rooms'])) {
                $biggest = max($biggest, $this->seats($room, $cfg['seat']));
            }
        }
        $word = ['labs' => 'lab', 'halls' => 'lecture hall', 'both' => 'room'][$cfg['rooms']];
        if ($biggest < $size) {
            $fixes = [];
            if ($G < self::MAX_GROUPS && empty($cfg['auto'])) {
                $fixes[] = 'raise Groups';
            }
            if ($cfg['seat'] < 1) {
                $fixes[] = 'use full seats';
            }
            if ($cfg['rooms'] !== 'both') {
                $fixes[] = 'allow more room types';
            }
            return ($G >= self::MAX_GROUPS ? 'Even at ' . self::MAX_GROUPS . ' groups, groups' : 'Groups') . " of $size don't fit: the largest $word seats $biggest."
                . ($fixes ? ' Try to ' . implode(', or ', $fixes) . '.' : '');
        }
        if ($atSession) {
            return 'No free ' . $word . ' or not enough free staff during this session for even one group. Try fewer staff per group or more room types.';
        }
        return 'Not enough free rooms or staff this week within ' . self::MAX_SLOTS . ' time slots. Try fewer staff per group, more room types, or another week.';
    }

    /**
     * Auto from seats: the smallest G that places, from $min (1 in mode
     * 'session', when the session's own room seats everyone) to MAX_GROUPS.
     *   ['groups' => G, 'size', 'options', 'why']
     */
    public function auto(array $cfg): array
    {
        $min = $cfg['mode'] === 'session' ? 1 : 2;
        $last = ['size' => 0, 'options' => [], 'why' => 'No placement.'];
        for ($g = $min; $g <= self::MAX_GROUPS; $g++) {
            if ($g === 1) {
                if ($this->session['room'] !== '' && $this->seats($this->session['room'], $cfg['seat']) >= $cfg['students']) {
                    return ['groups' => 1, 'size' => $cfg['students'], 'options' => [], 'why' => null];
                }
                continue;
            }
            $last = $this->place($g, ['auto' => true] + $cfg);
            if ($last['options']) {
                return ['groups' => $g] + $last;
            }
        }
        return ['groups' => self::MAX_GROUPS] + $last;
    }
}
