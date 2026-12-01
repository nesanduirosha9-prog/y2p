<?php

namespace app\services;

use app\models\WorkloadRules;

// AllocationSuggester: "Suggest allocation" on the Workload page. Advice
// only: nothing is saved here; each step the Coordinator applies is a normal
// assign or move, checked again like any other.
//
// plan() works on COPIES of the matrix's numbers and goes in two parts:
//   1. Fill gaps. Round after round, every course with a type that is below
//      its target gets ONE more person per round (the courses missing the
//      most first, then by code): the lightest person who may take it
//      (WorkloadRules::blockReason(): active, not paused, would not be
//      overloaded). Their hours count from then on, so the next pick sees
//      them. Rounds stop when a round adds nobody.
//      Courses still short afterwards are listed in `unfilled`; courses with
//      no type cannot be filled at all (no hours are known), so they are
//      listed in `untyped` instead.
//   2. Even out, at most 6 moves. The heaviest person in the "over" or
//      "heavy" band hands one course they are really on today to the
//      lightest person who may take it, would not become heavy by it, and
//      would still have fewer hours than the giver. Then the bands are
//      worked out again.
// Ties always go to the lower code, so the same matrix gives the same plan.
//
// A port, line for line, of suggestPlan() in workload_matrix.js, which did
// this in the browser until 2026-11-29; now there is one copy of the rules.
class AllocationSuggester
{
    /** Even-out moves at most, so the plan stays short enough to read. */
    private const MAX_MOVES = 6;

    /**
     * The plan for the matrix rows $courses (CourseWorkloadModel::courses())
     * and the roster $roster:
     *   ['steps'    => [['kind' => 'fill', 'course' => 'CS2201', 'to' => 'MAT'],
     *                   ['kind' => 'move', 'course' => 'CS1101', 'from' => 'MAB', 'to' => 'MYB'], …],
     *    'unfilled' => [['course' => 'CS2203', 'missing' => 1], …],
     *    'untyped'  => ['CS3303', …]]
     * $covers are the term's cover items (CoverModel::forTerm()), so the
     * projected loads are the ones the page shows.
     */
    public static function plan(array $roster, array $courses, array $covers = []): array
    {
        // Projected load per person (copies: nothing real changes).
        $proj = [];
        foreach (WorkloadRules::staffLoad($roster, $courses, [], $covers) as $l) {
            $proj[$l['code']] = $l;
        }
        $onCourse = [];   // course code => [staff code => true], projected
        foreach ($courses as $c) {
            $onCourse[$c['code']] = array_fill_keys($c['instructors'], true);
        }
        // A real closure, capturing $onCourse BY REFERENCE (&): it must see
        // the projected lists as the plan grows. (An arrow function `fn`
        // would copy $onCourse once, when it is created, and keep counting
        // the original lists.)
        $missing = function (array $c) use (&$onCourse): int {
            return $c['target'] - count($onCourse[$c['code']]);
        };
        $byHoursThenCode = fn($a, $b) => $a['hours'] <=> $b['hours'] ?: strcmp($a['code'], $b['code']);
        $steps = [];

        // 1. Fill gaps, one place per course per round.
        $addedThisRound = true;
        while ($addedThisRound) {
            $addedThisRound = false;
            $short = array_values(array_filter($courses, fn($c) => $c['type'] !== null && $missing($c) > 0));
            usort($short, fn($a, $b) => $missing($b) <=> $missing($a) ?: strcmp($a['code'], $b['code']));
            foreach ($short as $c) {
                $median = WorkloadRules::medianHours($proj);
                $free = array_values(array_filter($proj, fn($l) => !isset($onCourse[$c['code']][$l['code']])
                                                               && WorkloadRules::blockReason($l, $c, $median) === ''));
                if ($free === []) {
                    continue;
                }
                usort($free, $byHoursThenCode);
                $pick = $free[0]['code'];
                $steps[] = ['kind' => 'fill', 'course' => $c['code'], 'to' => $pick];
                $onCourse[$c['code']][$pick] = true;
                $proj[$pick]['hours'] += $c['hours'];
                $proj[$pick]['courses']++;
                $addedThisRound = true;
            }
        }
        $unfilled = [];
        $untyped = [];
        foreach ($courses as $c) {
            if ($missing($c) > 0) {
                if ($c['type'] !== null) {
                    $unfilled[] = ['course' => $c['code'], 'missing' => $missing($c)];
                } else {
                    $untyped[] = $c['code'];
                }
            }
        }

        // 2. Even out.
        $isHeavy = fn(float $hours, float $median) => in_array(WorkloadRules::band($hours, $median), ['over', 'heavy'], true);
        for ($moves = 0; $moves < self::MAX_MOVES; $moves++) {
            $median = WorkloadRules::medianHours($proj);
            $usable = array_values(array_filter($proj, fn($l) => $l['active'] && !$l['paused']));
            $heavy  = array_values(array_filter($usable, fn($l) => $isHeavy((float) $l['hours'], $median)));
            usort($heavy, fn($a, $b) => $b['hours'] <=> $a['hours'] ?: strcmp($a['code'], $b['code']));
            $found = null;
            foreach ($heavy as $from) {
                foreach ($courses as $c) {
                    // Only a course they are really on today (not one a fill
                    // just suggested), so the move can be applied as it stands.
                    if ($c['type'] === null || !in_array($from['code'], $c['instructors'], true)
                        || !isset($onCourse[$c['code']][$from['code']])) {
                        continue;
                    }
                    $takers = array_values(array_filter($usable, fn($l) => !isset($onCourse[$c['code']][$l['code']])
                        && WorkloadRules::blockReason($l, $c, $median) === ''
                        && !$isHeavy($l['hours'] + $c['hours'], $median)
                        && $l['hours'] + $c['hours'] < $from['hours']));
                    if ($takers !== []) {
                        usort($takers, $byHoursThenCode);
                        $found = ['course' => $c, 'from' => $from['code'], 'to' => $takers[0]['code']];
                        break;
                    }
                }
                if ($found !== null) {
                    break;
                }
            }
            if ($found === null) {
                break;
            }
            $c = $found['course'];
            $steps[] = ['kind' => 'move', 'course' => $c['code'], 'from' => $found['from'], 'to' => $found['to']];
            unset($onCourse[$c['code']][$found['from']]);
            $onCourse[$c['code']][$found['to']] = true;
            $proj[$found['from']]['hours'] -= $c['hours'];
            $proj[$found['to']]['hours'] += $c['hours'];
            // (usable / heavy are taken afresh from $proj next time round.)
        }

        return ['steps' => $steps, 'unfilled' => $unfilled, 'untyped' => $untyped];
    }
}
