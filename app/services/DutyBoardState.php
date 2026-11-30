<?php

namespace app\services;

use app\core\WorkloadPrototypeData;
use app\models\DutyModel;
use app\models\DutyRequestModel;

// DutyBoardState: everything on the Duties tab that comes from the
// allocation RULES, worked out on the server with DutyAllocator (the rules
// every board action is decided by), so the page only draws it:
//   problems   per duty: who on it cannot do it, and why ("Sick leave",
//              "double-booked", "not free for every slot", "inactive", "paused")
//   covers     per duty: for each of those people, the leave cover who can
//              take their place, if there is one
//   checks     per pending request, per date: "Can we fill it?" (how many
//              would be filled, and which named people cannot do it)
//   candidates one duty's "Add staff" list: everyone, with every reason the
//              allocator would skip them, and their duties that week
//
// Until 2026-11-29 the page worked these out itself with a JavaScript copy of
// the rules (scheduler.js evaluate(), reasonsAgainst(), dutyProblems(),
// usableCover(), checkRequest()), kept equal to DutyAllocator by a parity
// test. Now there is one copy of the rules, in PHP.
//
// The board's range is the same one the page shows: from this week's Monday
// to the end of the term, or further if a duty or a pending request runs
// later (range()). DutyAllocator::load() reads the whole weeks of it, so
// "already booked that day" and "duties that week" see every duty.
class DutyBoardState
{
    /**
     * The board's range: ['from' => this Monday, 'to' => the last day the board can show].
     * $termEnd is the current term's last working day (TermModel term_end: exams and project evaluation included).
     */
    public static function range(string $termEnd, array $requests): array
    {
        $week  = WorkloadPrototypeData::week();
        $until = max($termEnd, $week['to'], (new DutyModel())->lastDate() ?? $week['to']);
        foreach ($requests as $r) {
            $until = max($until, end($r['dates']) ?: $until);   // the request's last ticked date
        }
        return ['from' => $week['from'], 'to' => $until];
    }

    /**
     * The rule-driven state of the whole board, for the page:
     *   ['problems' => [duty id => [code => why]],
     *    'covers'   => [duty id => [code => cover code]],   only usable covers
     *    'checks'   => [request id => [['date', 'fatal', 'filled', 'problems' => [['code', 'why']]], …]]]
     * Empty lists are sent as {} (objects), so the page can always look a
     * key up.
     */
    public static function forBoard(string $termEnd): array
    {
        $requests = (new DutyRequestModel())->pending();
        $range    = self::range($termEnd, $requests);
        $alloc    = DutyAllocator::load($range['from'], $range['to']);

        $problems = [];
        $covers   = [];
        foreach ((new DutyModel())->between($range['from'], $range['to']) as $d) {
            $duty = $alloc->duty($d['id']) ?? $d;
            $p = $alloc->problems($duty);
            if ($p === []) {
                continue;
            }
            $problems[$d['id']] = (object) $p;
            $c = [];
            foreach (array_keys($p) as $code) {
                $cover = $alloc->usableCover($code, $duty);
                if ($cover !== null) {
                    $c[$code] = $cover;
                }
            }
            $covers[$d['id']] = (object) $c;
        }

        $checks = [];
        foreach ($requests as $r) {
            $checks[$r['id']] = self::check($alloc, $r);
        }

        return ['problems' => (object) $problems, 'covers' => (object) $covers, 'checks' => (object) $checks];
    }

    /**
     * "Can we fill it?" for one request, one entry per date it asks for: a
     * probe duty with the named people already on it goes through the
     * allocator, exactly as Approve will run it.
     *   filled   the named people who can do it + the people it would pick
     *   problems the named people who cannot, with the first reason
     *   fatal    the allocator's refusal (a weekend), or null
     */
    private static function check(DutyAllocator $alloc, array $r): array
    {
        $named = $r['requested_staff'];
        $out = [];
        foreach ($r['dates'] as $date) {
            $probe  = ['id' => '_probe', 'date' => $date, 'slots' => $r['slots'], 'headcount' => $r['headcount'], 'assigned' => $named];
            $result = $alloc->evaluate($probe);
            if ($result['fatal']) {
                $out[] = ['date' => $date, 'fatal' => $result['fatal'], 'filled' => 0, 'problems' => []];
                continue;
            }
            $problems = [];
            foreach ($named as $code) {
                $why = $alloc->reasonsAgainst($code, $probe)[0] ?? null;
                if ($why !== null) {
                    $problems[] = ['code' => $code, 'why' => $why];
                }
            }
            $out[] = ['date' => $date, 'fatal' => null, 'problems' => $problems,
                      'filled' => count($named) - count($problems) + count($result['picked'])];
        }
        return $out;
    }

    /**
     * One duty's "Add staff" list: every junior on the roster, with every
     * reason the allocator would skip them and their duties that week;
     * whoever is free first, then the fewest duties, then by code (the
     * order the allocator would pick them in).
     *   [['code' => 'MAB', 'name' => '…', 'already' => false, 'reasons' => [], 'duties' => 1], …]
     * Null if there is no such duty on the board.
     */
    public static function candidates(string $termEnd, string $dutyId, array $roster): ?array
    {
        $range = self::range($termEnd, (new DutyRequestModel())->pending());
        $alloc = DutyAllocator::load($range['from'], $range['to']);
        $duty  = $alloc->duty($dutyId);
        if ($duty === null) {
            return null;
        }
        $rows = [];
        foreach ($roster as $s) {
            $rows[] = [
                'code'    => $s['code'],
                'name'    => $s['name'],
                'already' => in_array($s['code'], $duty['assigned'], true),
                'reasons' => $alloc->reasonsAgainst($s['code'], $duty),
                'duties'  => $alloc->dutyCount($s['code'], $duty['date']),
            ];
        }
        usort($rows, fn($a, $b) => count($a['reasons']) <=> count($b['reasons'])
                                 ?: $a['duties'] <=> $b['duties']
                                 ?: strcmp($a['code'], $b['code']));
        return $rows;
    }
}
