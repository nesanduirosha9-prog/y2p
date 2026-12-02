<?php

namespace app\services;

use app\models\AcademicCalendar;
use app\models\AvailabilityModel;
use app\models\CourseWorkloadModel;
use app\models\CoverModel;
use app\models\WorkloadRules;
use app\models\DutyModel;
use app\models\ScheduleRequestModel;
use app\models\TermModel;

// DutyAllocator: who can take a duty, and who should. A port of
// assignLowestWorkloadForWeek() from the department's spreadsheet script:
// same rules, same order. Since 2026-11-29 the ONLY copy of these rules: the
// page draws their answers (DutyBoardState: problems, covers, "Can we fill
// it?", the "Add staff" list); until then scheduler.js had a JS copy
// (reasonsAgainst(), evaluate(), dutyProblems(), usableCover()).
//
// For one duty:
//   1. the date must be a weekday (Monday to Friday)
//   2. keep only staff free in EVERY slot of the duty   (AvailabilityModel,
//      plus the sessions they cover (Phase 9) and their approved extra
//      sessions from schedule requests (Phase C), both by date)
//   3. drop anyone on leave that date                   (leave)
//   4. drop anyone inactive or temporarily paused       (roster)
//   5. drop anyone already on another duty that date at an overlapping slot
//   6. sort by fewest duties that week, then fewest course hours, then code
//   7. take the first (headcount - already assigned)
// Plus: someone on a duty who is on leave can be swapped for the cover they
// named on their leave, if the cover passes the same checks.
//
// A PURE RULES CLASS: load() reads everything once, and after that no method
// runs SQL. The class keeps its own copy of the duties; the controller calls
// apply() / remove() after each database write, so a run of picks in one
// request (Auto-allocate week) sees its own earlier picks. That is what keeps
// the spread even: once MEM is picked for Monday, MEM has 1 duty that week
// and Tuesday's duty prefers someone with 0.
class DutyAllocator
{
    private array $staff = [];        // code => ['code', 'name', 'active', 'paused']
    private array $availability;      // code => ['mon' => ['8-9', …], …]  free slots
    private array $leave;             // AvailabilityModel::leaveBetween() rows
    private array $duties = [];       // id => duty (DutyModel shape)
    private array $hours = [];        // code => weekly course hours
    private ?array $term;             // whose academic calendar says which days teach (null: every weekday)
    private array $covers = [];      // CoverModel::forTerm() items: sessions someone covers on a date
    private array $extra = [];       // ScheduleRequestModel::approvedBetween(): approved extra sessions, by date

    /**
     * $term: the term whose academic calendar decides the days (AcademicCalendar).
     * On a day that doesn't teach (a break, study leave, exams, evaluation,
     * a holiday) no session runs, so the timetable makes nobody busy; and a
     * duty can't be held on a day nobody works. Null keeps the old rule:
     * every weekday teaches.
     * $covers: the term's cover items (CoverModel::forTerm()). Someone
     * covering a colleague's session is busy at that date and time.
     * $extra: approved schedule requests' dated sessions (Phase C). The
     * requester is busy then, like in their own sessions.
     */
    public function __construct(array $roster, array $availability, array $leave, array $duties, array $load, ?array $term = null, array $covers = [], array $extra = [])
    {
        $this->term = $term;
        $this->covers = $covers;
        $this->extra = $extra;
        foreach ($roster as $s) {
            $this->staff[$s['code']] = $s;
        }
        foreach ($duties as $d) {
            $this->duties[$d['id']] = $d;
        }
        foreach ($load as $l) {
            $this->hours[$l['code']] = (float) $l['hours'];
        }
        $this->availability = $availability;
        $this->leave = $leave;
    }

    /**
     * Everything needed to decide for duties dated $from..$to. It loads the
     * WHOLE weeks those dates fall in (Monday to Friday), because "fewest
     * duties that week" and "already booked that day" look at the other
     * duties of the week.
     * The courses (who is on what, hence who is busy when, and their hours)
     * are the CURRENT term's: duties are only ever allocated in it. With no
     * published term there are none; every duty write refuses anyway
     * (DutyModel::assertCurrent()).
     */
    public static function load(string $from, string $to): self
    {
        $term     = TermModel::current();
        $workload = new CourseWorkloadModel();
        $roster   = $workload->roster();
        $courses  = $term === null ? [] : $workload->courses($term);

        $monday = self::weekOf($from);
        $friday = (new \DateTimeImmutable(self::weekOf($to)))->modify('+4 days')->format('Y-m-d');

        $availability = new AvailabilityModel();
        $covers       = $term === null ? [] : (new CoverModel())->forTerm($term, $courses);

        return new self(
            $roster,
            $availability->grid($roster, $courses, $term),
            $availability->leaveBetween($monday, $friday),
            (new DutyModel())->between($monday, $friday),
            // Course hours only: the fairness rule counts duties itself.
            // Covers count (Phase 9), as on the matrix.
            WorkloadRules::staffLoad($roster, $courses, [], $covers),
            $term,
            $covers,
            $term === null ? [] : (new ScheduleRequestModel())->approvedBetween($monday, $friday, $term)
        );
    }

    // ------------------------------------------------------------------
    // Date helpers
    // ------------------------------------------------------------------

    /** 'mon' … 'fri' for a 'YYYY-MM-DD' date, or null for a weekend. */
    public static function weekdayKey(string $iso): ?string
    {
        $key = strtolower((new \DateTimeImmutable($iso))->format('D'));   // 'Mon' -> 'mon'
        return isset(DutyModel::WEEKDAYS[$key]) ? $key : null;
    }

    /** The Monday of the week $iso falls in. */
    public static function weekOf(string $iso): string
    {
        $day = new \DateTimeImmutable($iso);
        // format('N'): 1 = Monday … 7 = Sunday.
        return $day->modify('-' . ((int) $day->format('N') - 1) . ' days')->format('Y-m-d');
    }

    // ------------------------------------------------------------------
    // The checks, one per rule
    // ------------------------------------------------------------------

    /** The leave entry covering $code on $iso, or null. */
    private function leaveOn(string $code, string $iso): ?array
    {
        foreach ($this->leave as $l) {
            if ($l['code'] === $code && $iso >= $l['from'] && $iso <= $l['to']) {
                return $l;
            }
        }
        return null;
    }

    /** Is $code on leave on $iso? */
    public function onLeave(string $code, string $iso): bool
    {
        return $this->leaveOn($code, $iso) !== null;
    }

    /** 'Sick leave' / 'Other leave', or '' if not on leave. */
    public function leaveReason(string $code, string $iso): string
    {
        $l = $this->leaveOn($code, $iso);
        return $l ? $l['reason'] . ' leave' : '';
    }

    /** Does the timetable run on $iso (a teaching day of the term)? */
    private function teaches(string $iso): bool
    {
        return $this->term === null || AcademicCalendar::isTeachingDay($this->term, $iso);
    }

    /** Is $code free in every one of $slots on weekday $day? */
    public function freeForAll(string $code, string $day, array $slots): bool
    {
        $free = $this->availability[$code][$day] ?? null;
        if ($free === null) {
            return false;   // not on the grid at all: never free
        }
        foreach ($slots as $slot) {
            if (!in_array($slot, $free, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Is $code already on ANOTHER duty on $iso whose slots overlap $slots?
     * $exceptId is the duty being checked, so it never clashes with itself.
     */
    public function clashesOn(string $code, string $iso, array $slots, string $exceptId): bool
    {
        foreach ($this->duties as $d) {
            if ($d['id'] !== $exceptId
                && $d['date'] === $iso
                && in_array($code, $d['assigned'], true)
                && array_intersect($d['slots'], $slots)) {
                return true;
            }
        }
        return false;
    }

    /** How many duties $code has in the week $iso falls in. */
    public function dutyCount(string $code, string $iso): int
    {
        $week = self::weekOf($iso);
        $n = 0;
        foreach ($this->duties as $d) {
            if (in_array($code, $d['assigned'], true) && self::weekOf($d['date']) === $week) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Whose session $code covers on $iso during any of $slots (the code of
     * the colleague on leave), or null. Covering makes them busy then
     * (Phase 9), like their own sessions.
     */
    public function coveringOn(string $code, string $iso, array $slots): ?string
    {
        foreach ($this->covers as $c) {
            if ($c['to'] !== $code || $c['date'] !== $iso) {
                continue;
            }
            foreach ($slots as $slot) {
                $hour = DutyModel::SLOT_HOURS[$slot] ?? null;
                if ($hour !== null && $hour >= $c['start_hour'] && $hour < $c['end_hour']) {
                    return $c['from'];
                }
            }
        }
        return null;
    }

    /**
     * The approved extra session (schedule request) $code holds on $iso
     * during any of $slots, as "SCS3313 practical", or null.
     */
    public function extraSessionOn(string $code, string $iso, array $slots): ?string
    {
        foreach ($this->extra as $e) {
            if ($e['code'] !== $code || $e['date'] !== $iso) {
                continue;
            }
            foreach ($slots as $slot) {
                $hour = DutyModel::SLOT_HOURS[$slot] ?? null;
                if ($hour !== null && $hour >= $e['start_hour'] && $hour < $e['end_hour']) {
                    return $e['course'] . ' ' . $e['type'];
                }
            }
        }
        return null;
    }

    /** The cover $code named on their leave for $iso, or null. */
    public function coverFor(string $code, string $iso): ?string
    {
        $l = $this->leaveOn($code, $iso);
        return $l['cover'][$iso] ?? null;
    }

    /** The cover for $code on $duty, but only if they can actually take it. */
    public function usableCover(string $code, array $duty): ?string
    {
        $cover = $this->coverFor($code, $duty['date']);
        if ($cover === null || in_array($cover, $duty['assigned'], true)) {
            return null;
        }
        return $this->reasonsAgainst($cover, $duty) === [] ? $cover : null;
    }

    /**
     * Every reason $code can't take $duty, in the allocator's order (the first
     * one is what the page shows). [] means they can.
     */
    public function reasonsAgainst(string $code, array $duty): array
    {
        $s   = $this->staff[$code] ?? null;
        $day = self::weekdayKey($duty['date']);
        $out = [];

        if (!$s || !$s['active']) {
            $out[] = 'Inactive';
        } elseif ($s['paused']) {
            $out[] = 'Temporarily paused';
        }
        if ($this->onLeave($code, $duty['date'])) {
            $out[] = $this->leaveReason($code, $duty['date']);
        }
        if ($day !== null && $this->teaches($duty['date']) && !$this->freeForAll($code, $day, $duty['slots'])) {
            $out[] = 'Not free for every slot';
        }
        $covering = $this->coveringOn($code, $duty['date'], $duty['slots']);
        if ($covering !== null) {
            $out[] = "Covering $covering's session";
        }
        $extra = $this->extraSessionOn($code, $duty['date'], $duty['slots']);
        if ($extra !== null) {
            $out[] = "Has an extra $extra";
        }
        if ($this->clashesOn($code, $duty['date'], $duty['slots'], $duty['id'])) {
            $out[] = 'Already booked that day';
        }
        return $out;
    }

    /**
     * Who to add to $duty, without changing anything:
     *   ['picked' => ['MEM', 'TSS'], 'rejected' => [['code' => 'MAB', 'why' => 'Not free for every slot'], …],
     *    'fatal' => null]       // or a message when the duty can't be filled at all
     */
    public function evaluate(array $duty): array
    {
        if (self::weekdayKey($duty['date']) === null) {
            return ['picked' => [], 'rejected' => [], 'fatal' => 'That date falls on a weekend — duties are Monday to Friday.'];
        }
        // A holiday, a break or a vacation: nobody works, so nobody can be put on it.
        $closed = $this->term === null ? null : AcademicCalendar::whyNot($this->term, $duty['date'], 'working');
        if ($closed !== null) {
            return ['picked' => [], 'rejected' => [], 'fatal' => $closed];
        }

        $eligible = [];
        $rejected = [];
        foreach ($this->staff as $code => $s) {
            $code = (string) $code;    // array keys that look like numbers become ints
            if (in_array($code, $duty['assigned'], true)) {
                continue;              // already on it
            }
            $why = $this->reasonsAgainst($code, $duty);
            if ($why) {
                $rejected[] = ['code' => $code, 'why' => $why[0]];
                continue;
            }
            $eligible[] = [
                'code'   => $code,
                'duties' => $this->dutyCount($code, $duty['date']),
                'hours'  => $this->hours[$code] ?? 0.0,
            ];
        }

        // The fairness rule: fewest duties that week, then fewest course
        // hours, then code. <=> on two arrays compares them item by item.
        usort($eligible, fn($a, $b) => [$a['duties'], $a['hours'], $a['code']] <=> [$b['duties'], $b['hours'], $b['code']]);

        $need = max(0, $duty['headcount'] - count($duty['assigned']));
        return [
            'picked'   => array_column(array_slice($eligible, 0, $need), 'code'),
            'rejected' => $rejected,
            'fatal'    => null,
        ];
    }

    /**
     * Everyone who can take $duty (reasonsAgainst() is empty), best first,
     * for the Assign Staff bar's staff lists:
     *   1. not picked yet in this request ($used: code => times picked in
     *      earlier groups of the same request; picked once drops you below
     *      everyone else, decided 2026-12-01)
     *   2. the course's own instructors ($courseStaff)
     *   3. fewest duties that week (counting $used), then fewest course
     *      hours, then code: the fairness rule of evaluate()
     * $exclude: codes never listed (the lecturer and whoever is asking).
     *   [['code' => 'MEQ', 'name' => 'Ms. E. Qadir', 'duties' => 0, 'hours' => 4.0, 'course' => true], …]
     */
    public function ranked(array $duty, array $courseStaff = [], array $used = [], array $exclude = []): array
    {
        $rows = [];
        foreach ($this->staff as $code => $s) {
            $code = (string) $code;
            if (in_array($code, $exclude, true) || $this->reasonsAgainst($code, $duty) !== []) {
                continue;
            }
            $rows[] = [
                'code'   => $code,
                'name'   => $s['name'],
                'duties' => $this->dutyCount($code, $duty['date']),
                'hours'  => $this->hours[$code] ?? 0.0,
                'course' => in_array($code, $courseStaff, true),
            ];
        }
        usort($rows, fn($a, $b) =>
            [($used[$a['code']] ?? 0) > 0, !$a['course'], $a['duties'] + ($used[$a['code']] ?? 0), $a['hours'], $a['code']]
            <=>
            [($used[$b['code']] ?? 0) > 0, !$b['course'], $b['duties'] + ($used[$b['code']] ?? 0), $b['hours'], $b['code']]);
        return $rows;
    }

    /**
     * What is wrong with the people already on $duty: code => problem, for
     * those who have one, in the order the board shows them; the Replace note
     * is built from it.
     */
    public function problems(array $duty): array
    {
        $day = self::weekdayKey($duty['date']);
        $out = [];
        foreach ($duty['assigned'] as $code) {
            $s = $this->staff[$code] ?? null;
            if ($this->clashesOn($code, $duty['date'], $duty['slots'], $duty['id'])) {
                $out[$code] = 'double-booked';
            } elseif ($this->onLeave($code, $duty['date'])) {
                $out[$code] = $this->leaveReason($code, $duty['date']);
            } elseif ($day !== null && $this->teaches($duty['date']) && !$this->freeForAll($code, $day, $duty['slots'])) {
                $out[$code] = 'not free for every slot';
            } elseif (($covering = $this->coveringOn($code, $duty['date'], $duty['slots'])) !== null) {
                $out[$code] = "covering $covering's session";
            } elseif ($s && !$s['active']) {
                $out[$code] = 'inactive';
            } elseif ($s && $s['paused']) {
                $out[$code] = 'paused';
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Keeping the allocator's copy in step with the database
    // ------------------------------------------------------------------

    /** The allocator's current copy of one duty, or null. */
    public function duty(string $id): ?array
    {
        return $this->duties[$id] ?? null;
    }

    /**
     * After DutyModel::create(): a new duty joins the allocator's copy, so
     * the next picks (and "already booked that day", "fewest duties that
     * week") count it. Approving a weekly request adds one per week.
     */
    public function addDuty(array $duty): void
    {
        $this->duties[$duty['id']] = $duty;
    }

    /** After addAssignment(): $code is now on the duty. */
    public function apply(string $dutyId, string $code): void
    {
        $this->duties[$dutyId]['assigned'][] = $code;
    }

    /** After removeAssignment(): $code is no longer on the duty. */
    public function remove(string $dutyId, string $code): void
    {
        $this->duties[$dutyId]['assigned'] = array_values(array_diff($this->duties[$dutyId]['assigned'], [$code]));
    }
}
