<?php

namespace app\models;

// WorkloadRules: the department workload spreadsheet's RULES, and nothing
// else. Every method is static and runs no SQL: plain arithmetic over the
// rows CourseWorkloadModel reads, so the same rules give the same answer in
// the controllers (which re-check a request), the models and the tests.
//
//   Types        SUPPORT_TYPES (the sheet's P/T/AM), ATTENDS (which sessions
//                each type attends), defaultType() (from the timetable),
//                typeLabel()
//   Hours        hoursFor() / talHours() / markingHours(): the ONLY place the
//                sheet's formulas live. Per person, for the whole semester:
//                  Practicals              weeks x coursework hours a week
//                  Tutorials               weeks x coursework hours a week x 2 (preparation)
//                  Assignment Marking      students / 30 x 2, rounded
//                  Coordination (Lecture)  weeks x lecture hours a week
//                  Coordination (Projects) weeks x lecture hours a week
//                  TAL/TI lecturer         weeks x lecture hours a week x 3 (1 h lecture +
//                                          2 h preparation) x their share
//                "weeks" is the row's term's number of teaching weeks
//                (SEMESTER_WEEKS = 15 only when a row does not say). Every
//                instructor on a course gets the course's full hours; they
//                are not split between them (the same as the spreadsheet).
//   Load         staffLoad() (the "Workload Allocation" sheet: per person,
//                hours and count per type), medianHours(), blockReason() (why
//                someone may not take another course: inactive, paused,
//                would be overloaded at OVERLOAD x the median)
//
// Moved out of CourseWorkloadModel on 2026-11-29 unchanged (SETTING_COLUMNS
// is now public, for AllocationWriter and CourseWorkloadModel), so each file has
// one job: WorkloadRules (rules), CourseWorkloadModel (reads),
// AllocationWriter (writes), TermWorkload (a new term).
class WorkloadRules
{
    /**
     * The spreadsheet's P/T/AM dropdown: what the instructors on a course do.
     * Key (as stored in course_support.support_type) => label on the page.
     */
    public const SUPPORT_TYPES = [
        'practicals'         => 'Practicals',
        'tutorials'          => 'Tutorials',
        'assignment_marking' => 'Assignment Marking',
        'coord_lecture'      => 'Coordination (Lecture)',
        'coord_projects'     => 'Coordination (Projects)',
    ];

    /**
     * Which timetable sessions the instructors of a course attend, by the
     * course's type. THE rule behind both "who is busy when" (Who's free,
     * AvailabilityModel::grid()) and "what is in my calendar"
     * (CourseWorkloadModel::sessionsForInstructor()), so the two always agree. Everyone the
     * Coordinator puts on a course counts as busy in these sessions, even if
     * only one of them ends up taking a given tutorial (decided 2026-11-28).
     * Assignment Marking and Coordination are done outside the timetable:
     * no sessions.
     */
    public const ATTENDS = [
        'practicals' => ['lab', 'practical'],
        'tutorials'  => ['tutorial'],
    ];

    /** What a course with no type shows. */
    public const NOT_SET = 'Not set';

    /**
     * The columns of the "Workload Allocation" sheet, in its order: the TAL
     * lectures first, then the five types. staffLoad()'s by_type uses these
     * keys ('not_set' is added for a course whose type is not chosen yet).
     */
    public const LOAD_COLUMNS = [
        'lectures'           => 'Lectures',
        'practicals'         => 'Practicals',
        'tutorials'          => 'Tutorials',
        'assignment_marking' => 'Assignment Marking',
        'coord_lecture'      => 'Coordination (Lecture)',
        'coord_projects'     => 'Coordination (Projects)',
    ];

    // The numbers inside the spreadsheet's formulas, named so each formula
    // reads like the sentence it stands for.
    // Teaching weeks when a row does not say (every row from courses() says:
    // its term's `weeks`, so a 14-week term counts 14, not 15).
    public const SEMESTER_WEEKS     = 15;
    public const TUTORIAL_FACTOR    = 2;   // a tutorial hour counts double (preparation)
    public const LECTURE_FACTOR     = 3;   // a lecture hour is 1 h teaching + 2 h preparation
    public const STUDENTS_PER_BATCH = 30;  // marking is counted per 30 students ...
    public const HOURS_PER_BATCH    = 2;   // ... at 2 hours each

    /**
     * How many instructors a course needs when the Coordinator has not set a
     * number for it. THE place to change the default: every course without a
     * target of its own follows this value.
     */
    public const DEFAULT_TARGET = 4;

    /**
     * A person whose semester hours would reach this multiple of the median
     * is "overloaded" and cannot be given another course. Since 2026-11-29 the
     * page draws the bands this file works out (band()), so this is the only copy.
     */
    public const OVERLOAD = 1.5;

    /**
     * The other two load bands, as multiples of the median (with OVERLOAD:
     * at or above 1.5 x is "over", at or above 1.25 x "heavy", at or below
     * 0.6 x "under", else "ok"). Moved here from workload_matrix.js's BAND on
     * 2026-11-29, so the page draws the bands the server works out (band()).
     */
    public const BAND_HEAVY = 1.25;
    public const BAND_LIGHT = 0.6;

    /**
     * The Coordinator's settings: the course_support columns
     * AllocationWriter::setType() / setTarget() / setHours() may write and
     * "Copy settings" copies. AllocationWriter::saveSettings() refuses any
     * other name, because the names are put into the SQL text (values never are).
     */
    public const SETTING_COLUMNS = [
        'support_type', 'target_staff', 'lecture_hours', 'coursework_hours', 'students', 'tal_code', 'tal_share',
    ];

    // ------------------------------------------------------------------
    // Types and hours
    // ------------------------------------------------------------------

    /**
     * The type a course gets when the Coordinator has not chosen one, from
     * the session types it has on the timetable:
     *   a lab or practical session  -> 'practicals'
     *   else a tutorial session     -> 'tutorials'
     *   else (lectures only, none)  -> null, "Not set": only the Coordinator
     *                                  can tell marking from coordination
     * e.g. ['lecture', 'lab'] -> 'practicals'.
     */
    public static function defaultType(array $sessionTypes): ?string
    {
        if (in_array('lab', $sessionTypes, true) || in_array('practical', $sessionTypes, true)) {
            return 'practicals';
        }
        if (in_array('tutorial', $sessionTypes, true)) {
            return 'tutorials';
        }
        return null;
    }

    /** 'practicals' -> 'Practicals', null -> 'Not set'. */
    public static function typeLabel(?string $type): string
    {
        return $type === null ? WorkloadRules::NOT_SET : WorkloadRules::SUPPORT_TYPES[$type];
    }

    /** Marking hours for a semester: students / 30 x 2, rounded (the sheet's ROUND(K/30*2, 0)). */
    public static function markingHours(int $students): float
    {
        return (float) round($students / WorkloadRules::STUDENTS_PER_BATCH * WorkloadRules::HOURS_PER_BATCH);
    }

    /**
     * The hours ONE instructor on course row $c earns for the semester,
     * from its type. A course with no type earns nothing yet.
     */
    public static function hoursFor(array $c): float
    {
        $weeks = $c['weeks'] ?? WorkloadRules::SEMESTER_WEEKS;

        $hours = match ($c['type']) {
            'practicals'         => $weeks * $c['coursework_hours'],
            'tutorials'          => $weeks * $c['coursework_hours'] * WorkloadRules::TUTORIAL_FACTOR,
            'assignment_marking' => WorkloadRules::markingHours($c['students'] ?? 0),
            'coord_lecture',
            'coord_projects'     => $weeks * $c['lecture_hours'],
            default              => 0.0,
        };
        return round($hours, 1);
    }

    /**
     * The hours course row $c's TAL/TI lecturer earns for their share of the
     * lectures: weeks x lecture hours a week x 3 x share (weeks = the row's term's). 0 if it has no TAL.
     */
    public static function talHours(array $c): float
    {
        if ($c['tal'] === '' || $c['tal_share'] === null) {
            return 0.0;
        }
        return round(($c['weeks'] ?? WorkloadRules::SEMESTER_WEEKS) * $c['lecture_hours'] * WorkloadRules::LECTURE_FACTOR * $c['tal_share'], 1);
    }

    /**
     * Load per roster member: the "Workload Allocation" sheet's row, plus
     * this week's duties.
     *   ['code', 'name', 'active', 'paused',
     *    'courses' => 3,      total tasks: courses they instruct + courses they lecture as TAL
     *    'hours'   => 105.0,  total semester hours
     *    'duties'  => 1,      duties this week
     *    'by_type' => ['lectures' => ['hours' => 0.0, 'count' => 0], 'practicals' => [...], …]]
     *
     * $weekDuties is DutyModel::between() for this week; each duty needs an
     * 'assigned' list.
     *
     * $covers is CoverModel::forTerm() (Phase 9 step 3): each item's hours
     * leave 'from' (on leave) and go to 'to' (covering), under the course's
     * type, so the two totals change by the same amount and the sum of all
     * hours stays the same. Each row then also has
     *    'covering'   => [['code' => 'AMAL', 'hours' => 6.0], …]   whose work they took
     *    'covered_by' => [['code' => 'NML',  'hours' => 6.0], …]   who took theirs
     * The task counts don't change (a cover is not a course of their own).
     * People not in $roster (for example a senior on a course) are ignored.
     */
    public static function staffLoad(array $roster, array $courses, array $weekDuties, array $covers = []): array
    {
        // One empty {hours, count} per column, plus 'not_set'.
        $emptyByType = [];
        foreach (array_keys(WorkloadRules::LOAD_COLUMNS) as $key) {
            $emptyByType[$key] = ['hours' => 0.0, 'count' => 0];
        }
        $emptyByType['not_set'] = ['hours' => 0.0, 'count' => 0];

        $load = [];
        foreach ($roster as $s) {
            $load[$s['code']] = [
                'code'    => $s['code'],
                'name'    => $s['name'],
                'active'  => $s['active'],
                'paused'  => $s['paused'],
                'courses' => 0,
                'hours'   => 0.0,
                'duties'  => 0,
                'by_type'    => $emptyByType,
                'covering'   => [],
                'covered_by' => [],
            ];
        }

        foreach ($courses as $c) {
            // Each instructor: the course's hours, under its type.
            $column = $c['type'] ?? 'not_set';
            foreach ($c['instructors'] as $code) {
                if (isset($load[$code])) {
                    $load[$code]['courses']++;
                    $load[$code]['hours'] += $c['hours'];
                    $load[$code]['by_type'][$column]['count']++;
                    $load[$code]['by_type'][$column]['hours'] += $c['hours'];
                }
            }
            // The TAL: their lecture hours, under Lectures.
            if ($c['tal'] !== '' && isset($load[$c['tal']])) {
                $load[$c['tal']]['courses']++;
                $load[$c['tal']]['hours'] += $c['tal_hours'];
                $load[$c['tal']]['by_type']['lectures']['count']++;
                $load[$c['tal']]['by_type']['lectures']['hours'] += $c['tal_hours'];
            }
        }

        foreach ($weekDuties as $d) {
            foreach ($d['assigned'] as $code) {
                if (isset($load[$code])) {
                    $load[$code]['duties']++;
                }
            }
        }

        // Covers: the hours move from the person on leave to their cover.
        // Either side may be outside $roster; then only the other side moves.
        foreach ($covers as $cv) {
            $column = $cv['type'] ?? 'not_set';
            if (isset($load[$cv['from']])) {
                $load[$cv['from']]['hours'] -= $cv['hours'];
                $load[$cv['from']]['by_type'][$column]['hours'] -= $cv['hours'];
                $load[$cv['from']]['covered_by'][$cv['to']] = ($load[$cv['from']]['covered_by'][$cv['to']] ?? 0) + $cv['hours'];
            }
            if (isset($load[$cv['to']])) {
                $load[$cv['to']]['hours'] += $cv['hours'];
                $load[$cv['to']]['by_type'][$column]['hours'] += $cv['hours'];
                $load[$cv['to']]['covering'][$cv['from']] = ($load[$cv['to']]['covering'][$cv['from']] ?? 0) + $cv['hours'];
            }
        }

        // Adding many decimals can leave 52.00000001; round once at the end.
        // The cover maps ['AMAL' => 6.0] become lists, so the JSON is always
        // an array (an empty PHP map would be [] and a full one {}).
        $asList = function (array $byCode): array {
            $list = [];
            foreach ($byCode as $code => $hours) {
                $list[] = ['code' => (string) $code, 'hours' => round($hours, 1)];
            }
            return $list;
        };
        foreach ($load as $code => $l) {
            $load[$code]['hours'] = round($l['hours'], 1);
            foreach ($l['by_type'] as $key => $t) {
                $load[$code]['by_type'][$key]['hours'] = round($t['hours'], 1);
            }
            $load[$code]['covering'] = $asList($l['covering']);
            $load[$code]['covered_by'] = $asList($l['covered_by']);
        }

        return array_values($load);
    }

    /**
     * Median semester hours of the ACTIVE people in $load: the reference the
     * load bands are cut from. The page draws the median this returns (matrixState()).
     */
    public static function medianHours(array $load): float
    {
        $hours = [];
        foreach ($load as $l) {
            if ($l['active']) {
                $hours[] = (float) $l['hours'];
            }
        }
        sort($hours);

        $n = count($hours);
        if ($n === 0) {
            return 0.0;
        }
        if ($n % 2 === 1) {
            return $hours[intdiv($n, 2)];                          // odd: the middle one
        }
        return ($hours[$n / 2 - 1] + $hours[$n / 2]) / 2;          // even: mean of the two middle ones
    }

    /**
     * Why load entry $l may not join course row $c, or '' if they may. The
     * only copy of this rule: the page shows these reasons (matrixState()'s
     * blocks), and AllocationsController checks them again on every assign.
     * A course with no type is refused first: until it has one, nobody can
     * tell how many hours joining it would add.
     */
    public static function blockReason(array $l, array $c, float $median): string
    {
        if ($c['type'] === null) {
            return 'Choose the course’s type first';   // no type = no hours to count (the page's wording, ’ included)
        }
        if (!$l['active']) {
            return 'Inactive';
        }
        if ($l['paused']) {
            return 'Temporarily paused';
        }
        if ($median > 0 && $l['hours'] + $c['hours'] >= $median * WorkloadRules::OVERLOAD) {
            return 'Would be overloaded';
        }
        return '';
    }

    /**
     * Which band $hours falls into against the median: 'over', 'heavy',
     * 'under' or 'ok' (the coloured dot next to each person). A median of 0
     * (nobody has hours yet) makes everyone 'ok'.
     */
    public static function band(float $hours, float $median): string
    {
        if ($median == 0) {
            return 'ok';
        }
        if ($hours >= $median * self::OVERLOAD) {
            return 'over';
        }
        if ($hours >= $median * self::BAND_HEAVY) {
            return 'heavy';
        }
        if ($hours <= $median * self::BAND_LIGHT) {
            return 'under';
        }
        return 'ok';
    }

    /**
     * What the matrix page draws from the load rules, for the rows in
     * $courses (CourseWorkloadModel::courses()) and the people in $roster:
     *   ['load'   => [staffLoad() rows (course hours only, no duties), each + 'band'],
     *    'median' => 45.0,
     *    'blocks' => ['CS2201' => ['MAT' => 'Would be overloaded', …], …]]   only non-empty reasons
     * Sent with the page and with every matrix write's answer, so the page
     * never works a load, a band or a block reason out itself.
     * $covers is CoverModel::forTerm(): the loads, the median, the bands and
     * the "Would be overloaded" blocks all count the covers (Phase 9 step 3).
     */
    public static function matrixState(array $roster, array $courses, array $covers = []): array
    {
        $load   = self::staffLoad($roster, $courses, [], $covers);
        $median = self::medianHours($load);
        $blocks = [];
        foreach ($courses as $c) {
            $why = [];
            foreach ($load as $l) {
                $reason = self::blockReason($l, $c, $median);
                if ($reason !== '') {
                    $why[$l['code']] = $reason;
                }
            }
            $blocks[$c['code']] = (object) $why;
        }
        foreach ($load as &$l) {
            $l['band'] = self::band((float) $l['hours'], $median);
        }
        unset($l);
        return ['load' => $load, 'median' => $median, 'blocks' => (object) $blocks];
    }
}
