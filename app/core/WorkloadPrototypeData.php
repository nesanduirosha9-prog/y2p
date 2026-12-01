<?php

namespace app\core;

// WorkloadPrototypeData — what is left of the fixtures: the teaching-week
// helpers (now read from the academic calendar) and the engagement labels
// the Activity Log's fixture still reads.
//
// WHY THIS FILE EXISTS
// The Workload Matrix, the Duty Scheduler and the Evaluations dashboard used
// to carry ~600 lines of literal arrays inside their views, and they
// disagreed. This file gave them one roster, one set of courses and one
// calendar while the backend was built, one method at a time, each method
// the shape its model would return.
//
// HOW IT DIES (what is left, and who replaces it)
//   DONE in Part 1 (Workload), and deleted from this file:
//     availability(), leave()        -> AvailabilityModel::grid() / leaveBetween()
//     requests(), duties()           -> DutyRequestModel / DutyModel
//     staffLoad()                    -> WorkloadRules::staffLoad()
//     allocationHistory()            -> AllocationLogModel::history()
//     SLOTS, SLOT_HOURS, WEEKDAYS    -> DutyModel constants
//     evaluationAssignments(), evaluations(), simulatedEvaluation(),
//     writtenEvaluations(), teachingWeeks(), staff(), courses()
//                                    -> WorkReportModel (monthly work reports,
//                                       Phase 9, 2026-12-01)
//   STILL HERE:
//     calendar(), week(), day(), weekInfo(), currentSemester(), semesterOf()
//                                    -> read the academic calendar
//                                       (term_periods, AcademicCalendar, Phase 9
//                                       step 1b); the shape History reads
//     ENGAGEMENTS                    -> AuditPrototypeData (Part 3)
//
// Nothing here writes anywhere.
class WorkloadPrototypeData
{
    // The five engagement types from the spreadsheet's P/T/AM column. Keys are
    // what the future course_staff.engagement_type ENUM should hold.
    public const ENGAGEMENTS = [
        'practical'             => 'Practicals',
        'tutorial'              => 'Tutorials',
        'assignment_marking'    => 'Assignment Marking',
        'coordination_lecture'  => 'Coordination (Lecture)',
        'coordination_project'  => 'Coordination (Projects)',
    ];

    /**
     * The active week: the one today falls in, Monday to Friday. Everything
     * dated "this week" across the prototype hangs off this, so the demo
     * always opens on the real current week.
     */
    public static function week(): array
    {
        $from = self::day(0);
        $to = self::day(4);
        $info = self::weekInfo($from);
        return [
            'number' => $info['number'] ?? 0,
            'from'   => $from,
            'to'     => $to,
            'label'  => (new \DateTimeImmutable($from))->format('j M') . ' – ' . (new \DateTimeImmutable($to))->format('j M Y'),
        ];
    }

    /**
     * An ISO date relative to this week's Monday: day(0) is Monday, day(4)
     * Friday, day(-7) last Monday. Fixtures use it instead of literal dates
     * so they stay "this week" whenever the demo is opened.
     */
    public static function day(int $offset): string
    {
        $today = new \DateTimeImmutable(Clock::today());
        $monday = $today->modify('-' . ((int)$today->format('N') - 1) . ' days');
        return $monday->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');
    }

    /** The semester the current week belongs to (the latest one started). */
    public static function currentSemester(): array
    {
        $cal = self::calendar();
        $found = $cal['semesters'][0];
        foreach ($cal['semesters'] as $sem) {
            if ($sem['start'] <= $cal['current']) {
                $found = $sem;
            }
        }
        return $found;
    }

    // ------------------------------------------------------------------

    /**
     * Teaching weeks, as the Evaluations page and the lecturers' Evaluation
     * History navigate them (week / month / semester / academic year). A
     * lecturer evaluates each of their junior staff once per teaching week.
     *
     * `current` is the Monday of the active week — the same week the Duty
     * Scheduler shows (see week()), so "this week" means one thing everywhere.
     *
     * The semesters come from the `terms` table (migration 030, Phase 8):
     * every published or archived term, oldest first (a draft is not on the
     * calendar until it is published; a page showing one builds its own,
     * WorkloadController::termCalendar()). Each carries `teaching`, the
     * Mondays of its teaching weeks from its academic calendar
     * (AcademicCalendar): week n is teaching[n-1], so breaks are skipped.
     * If the terms table is missing or empty (a database built before Phase
     * 8), the fixed list below is used instead: seed 030's four semesters.
     */
    public static function calendar(): array
    {
        return [
            // Not week()['from']: week() asks weekInfo(), which asks this.
            'current'   => self::day(0),
            // If today falls between semesters, "this week" has no teaching
            // week and the pages show their empty states.
            'semesters' => self::termSemesters() ?? [
                self::semesterOf(['id' => null, 'academic_year' => '2024/25', 'semester' => 1, 'start_date' => '2025-05-26', 'weeks' => 15]),
                self::semesterOf(['id' => null, 'academic_year' => '2024/25', 'semester' => 2, 'start_date' => '2025-11-17', 'weeks' => 15]),
                self::semesterOf(['id' => null, 'academic_year' => '2025/26', 'semester' => 1, 'start_date' => '2026-04-27', 'weeks' => 15]),
            ],
        ];
    }

    /**
     * calendar()'s semesters from the `terms` table (published and archived),
     * oldest first; null if the table is missing (a database migrated before
     * 030) or has no such rows.
     */
    private static function termSemesters(): ?array
    {
        try {
            $rows = Database::getConnection()
                ->query("SELECT id, academic_year, semester, start_date, weeks FROM terms
                         WHERE status IN ('published', 'archived') ORDER BY start_date")
                ->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return null;
        }
        if (!$rows) {
            return null;
        }
        return array_map([self::class, 'semesterOf'], $rows);
    }

    /**
     * One term in calendar()'s shape ('2025/26' -> id '2025-26-S1'):
     *   ['id', 'name' => 'Semester 1', 'year' => '2025/26', 'start', 'weeks',
     *    'teaching' => ['2026-04-27', '2026-05-04', ...]]   (week n = teaching[n-1])
     * Public: WorkloadController builds a one-term calendar with it.
     */
    public static function semesterOf(array $term): array
    {
        return [
            'id'       => str_replace('/', '-', $term['academic_year']) . '-S' . $term['semester'],
            'name'     => 'Semester ' . $term['semester'],
            'year'     => $term['academic_year'],
            'start'    => $term['start_date'],
            'weeks'    => (int) $term['weeks'],
            'teaching' => array_column(\app\models\AcademicCalendar::teachingWeeks($term), 'from'),
        ];
    }

    /**
     * The teaching week an ISO date falls in, or null outside term:
     * ['start' => Monday ISO, 'number' => 1..15, 'semester' => 'Semester 2',
     *  'year' => '2025/26', 'label' => 'Week 5 · Semester 2'].
     */
    public static function weekInfo(string $iso): ?array
    {
        $day = new \DateTimeImmutable($iso);
        $monday = $day->modify('-' . ((int)$day->format('N') - 1) . ' days')->format('Y-m-d');

        // A break, study leave, exam or evaluation week has no number: null,
        // as outside term (AcademicCalendar::label() names those weeks).
        foreach (self::calendar()['semesters'] as $sem) {
            $i = array_search($monday, $sem['teaching'], true);
            if ($i !== false) {
                $n = $i + 1;
                return [
                    'start'    => $monday,
                    'number'   => $n,
                    'semester' => $sem['name'],
                    'year'     => $sem['year'],
                    'label'    => 'Week ' . $n . ' · ' . $sem['name'],
                ];
            }
        }
        return null;
    }
}
