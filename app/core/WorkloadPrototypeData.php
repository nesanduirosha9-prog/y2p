<?php

namespace app\core;

// WorkloadPrototypeData — fixture data that has no table yet: the teaching
// calendar, and the roster / courses / evaluations the Evaluations screens
// and the Activity Log still read.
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
//   STILL HERE:
//     calendar(), week(), day(), weekInfo(), currentSemester(), teachingWeeks()
//                                    -> now read the academic calendar
//                                       (term_periods, AcademicCalendar, Phase 9
//                                       step 1b); kept here as the shape the
//                                       Evaluations pages and History read
//     staff(), courses(), ENGAGEMENTS -> used by evaluationAssignments() (Part 4)
//                                       and AuditPrototypeData (Part 3)
//     evaluationAssignments(), evaluations(), simulatedEvaluation(),
//     writtenEvaluations()           -> EvaluationModel (Part 4)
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
     * Junior staff eligible for allocation — the spreadsheet's NameLists sheet.
     * `active` is its column G; `paused` is column H (temporarily deactivated),
     * a different axis from staff.status, which is registration approval.
     */
    public static function staff(): array
    {
        return [
            ['code' => 'TSR', 'name' => 'T. S. Rathnayake',     'active' => true,  'paused' => false],
            ['code' => 'BMC', 'name' => 'B. M. Cooray',          'active' => true,  'paused' => false],
            ['code' => 'PRL', 'name' => 'P. R. Liyanage',        'active' => true,  'paused' => false],
            ['code' => 'NNE', 'name' => 'N. N. Ekanayake',       'active' => true,  'paused' => false],
            ['code' => 'WDI', 'name' => 'W. D. Illangasinghe',   'active' => true,  'paused' => false],
            ['code' => 'NJN', 'name' => 'N. J. Nanayakkara',     'active' => true,  'paused' => false],
            ['code' => 'DUH', 'name' => 'D. U. Hettiarachchi',   'active' => true,  'paused' => false],
            ['code' => 'TSH', 'name' => 'T. Sharnitha',          'active' => true,  'paused' => false],
            ['code' => 'WIJ', 'name' => 'W. I. Jayawardena',     'active' => true,  'paused' => false],
            ['code' => 'AMJ', 'name' => 'A. M. Jayasuriya',      'active' => true,  'paused' => false],
            ['code' => 'GLS', 'name' => 'G. L. Samaranayake',    'active' => true,  'paused' => false],
            ['code' => 'MAS', 'name' => 'M. A. Senanayake',      'active' => true,  'paused' => false],
            ['code' => 'MVT', 'name' => 'M. V. Thennakoon',      'active' => true,  'paused' => false],
            ['code' => 'ADM', 'name' => 'A. D. Meegoda',         'active' => true,  'paused' => false],
            ['code' => 'AYS', 'name' => 'A. Y. Samarasinghe',    'active' => true,  'paused' => false],
            ['code' => 'UPE', 'name' => 'U. P. Ekanayake',       'active' => true,  'paused' => false],
            ['code' => 'KST', 'name' => 'K. S. Thilakarathne',   'active' => true,  'paused' => true],
            ['code' => 'JRA', 'name' => 'J. R. Amarasekara',     'active' => false, 'paused' => false],
        ];
    }

    /**
     * The semester allocation — the spreadsheet's Workload sheet.
     * One row per course x engagement type, which is why the same course code
     * can appear twice with different engagements.
     */
    public static function courses(): array
    {
        return [
            ['code' => 'CS 1308',  'name' => 'Foundations of Algorithms',              'year' => 1, 'program' => 'CS', 'lecturer' => 'DKF', 'lecturer_name' => 'Dr. K. Fernando',       'engagement' => 'tutorial',           'hours' => 2, 'target' => 5, 'instructors' => ['TSR', 'BMC', 'PRL', 'NNE', 'WDI'], 'notes' => []],
            ['code' => 'CS 1309',  'name' => 'Database Management Systems',            'year' => 1, 'program' => 'CS', 'lecturer' => 'ENO', 'lecturer_name' => 'Dr. E. Osei',           'engagement' => 'practical',          'hours' => 3, 'target' => 5, 'instructors' => ['NJN', 'DUH', 'TSH', 'WIJ'],        'notes' => ['DUH' => 'Lab Lead', 'TSH' => 'Lab Setup Lead']],
            ['code' => 'CS 1310',  'name' => 'Object Oriented Modelling and Programming', 'year' => 1, 'program' => 'CS', 'lecturer' => 'LNC', 'lecturer_name' => 'Dr. L. Nanayakkara', 'engagement' => 'practical',          'hours' => 3, 'target' => 5, 'instructors' => ['GLS', 'ADM', 'AYS', 'MVT', 'UPE'], 'notes' => []],
            ['code' => 'CS 1311',  'name' => 'Internet and Web Technologies',          'year' => 1, 'program' => 'CS', 'lecturer' => 'GSR', 'lecturer_name' => 'Prof. G. Ranasinghe',   'engagement' => 'practical',          'hours' => 3, 'target' => 4, 'instructors' => ['UPE', 'MVT', 'ADM', 'PRL'],        'notes' => []],
            ['code' => 'CS 1312',  'name' => 'Operating System Concepts',              'year' => 1, 'program' => 'CS', 'lecturer' => 'CIK', 'lecturer_name' => 'Dr. C. Iddamalgoda',    'engagement' => 'practical',          'hours' => 3, 'target' => 5, 'instructors' => ['TSH', 'MVT', 'NNE', 'BMC', 'MAS'], 'notes' => []],
            ['code' => 'EN 1203',  'name' => 'Aesthetic Studies',                      'year' => 1, 'program' => 'CS', 'lecturer' => 'SDA', 'lecturer_name' => 'Dr. S. D. Abeywardena', 'engagement' => 'coordination_lecture', 'hours' => 1, 'target' => 5, 'instructors' => ['JRA', 'NJN', 'DUH', 'KST'],      'notes' => []],

            ['code' => 'IS 1208',  'name' => 'Systems Analysis and Design',            'year' => 1, 'program' => 'IS', 'lecturer' => 'CRW', 'lecturer_name' => 'Dr. C. Wickramasinghe', 'engagement' => 'tutorial',           'hours' => 2, 'target' => 3, 'instructors' => ['AMJ', 'KST'],                      'notes' => []],
            ['code' => 'IS 1209',  'name' => 'IT Project Management',                  'year' => 1, 'program' => 'IS', 'lecturer' => 'DGS', 'lecturer_name' => 'Dr. D. G. Silva',       'engagement' => 'practical',          'hours' => 3, 'target' => 4, 'instructors' => ['ADM', 'UPE'],                      'notes' => []],
            ['code' => 'IS 1210',  'name' => 'Database Systems',                       'year' => 1, 'program' => 'IS', 'lecturer' => 'ENO', 'lecturer_name' => 'Dr. E. Osei',           'engagement' => 'practical',          'hours' => 3, 'target' => 4, 'instructors' => ['WDI', 'KST', 'JRA'],               'notes' => []],
            ['code' => 'IS 1211',  'name' => 'Computer Networks',                      'year' => 1, 'program' => 'IS', 'lecturer' => 'CIK', 'lecturer_name' => 'Dr. C. Iddamalgoda',    'engagement' => 'practical',          'hours' => 3, 'target' => 5, 'instructors' => ['NNE', 'ADM', 'WIJ', 'TSH', 'MAS'], 'notes' => []],
            ['code' => 'IS 1212',  'name' => 'Probability and Statistics',             'year' => 1, 'program' => 'IS', 'lecturer' => 'NPK', 'lecturer_name' => 'Dr. N. P. Karunaratne', 'engagement' => 'tutorial',           'hours' => 2, 'target' => 4, 'instructors' => ['GLS', 'AMJ'],                      'notes' => []],
            ['code' => 'IS 1214',  'name' => 'Data Structures and Algorithms',         'year' => 1, 'program' => 'IS', 'lecturer' => 'NAS', 'lecturer_name' => 'Dr. N. A. Silva',       'engagement' => 'practical',          'hours' => 3, 'target' => 6, 'instructors' => ['DUH', 'AMJ', 'PRL', 'WDI'],        'notes' => []],

            ['code' => 'CS 2310',  'name' => 'Digital Signal Processing',              'year' => 2, 'program' => 'CS', 'lecturer' => 'ASA', 'lecturer_name' => 'Dr. A. S. Alahakoon',   'engagement' => 'assignment_marking', 'hours' => 2, 'target' => 4, 'instructors' => ['BMC', 'GLS'],                      'notes' => []],
            ['code' => 'CS 2311',  'name' => 'Cryptography and Information Security',  'year' => 2, 'program' => 'CS', 'lecturer' => 'TNK', 'lecturer_name' => 'Dr. T. N. Kumara',      'engagement' => 'practical',          'hours' => 3, 'target' => 5, 'instructors' => ['NJN', 'DUH', 'GLS'],               'notes' => []],
            ['code' => 'CS 2312',  'name' => 'Computational Models',                   'year' => 2, 'program' => 'CS', 'lecturer' => 'MIE', 'lecturer_name' => 'Dr. M. Ieshan',         'engagement' => 'tutorial',           'hours' => 2, 'target' => 5, 'instructors' => ['WDI', 'KST'],                      'notes' => []],
            ['code' => 'CS 2313',  'name' => 'Computer System Architecture',           'year' => 2, 'program' => 'CS', 'lecturer' => 'KGG', 'lecturer_name' => 'Dr. K. G. Gunawardena', 'engagement' => 'assignment_marking', 'hours' => 2, 'target' => 3, 'instructors' => ['TSR', 'NNE'],                      'notes' => []],
            ['code' => 'CS 2314',  'name' => 'Middleware Architecture',                'year' => 2, 'program' => 'CS', 'lecturer' => 'CRC', 'lecturer_name' => 'Dr. C. R. Chandrasiri',  'engagement' => 'assignment_marking', 'hours' => 2, 'target' => 4, 'instructors' => ['NNE', 'JRA', 'BMC'],               'notes' => []],
            ['code' => 'CS 2315',  'name' => 'Electronics and Physical Computing',     'year' => 2, 'program' => 'CS', 'lecturer' => 'HBE', 'lecturer_name' => 'Dr. H. B. Ekanayake',    'engagement' => 'tutorial',           'hours' => 2, 'target' => 5, 'instructors' => ['MAS', 'BMC', 'NJN'],               'notes' => []],

            ['code' => 'IS 2208',  'name' => 'Information Systems Management',         'year' => 2, 'program' => 'IS', 'lecturer' => 'GSR', 'lecturer_name' => 'Prof. G. Ranasinghe',   'engagement' => 'assignment_marking', 'hours' => 2, 'target' => 3, 'instructors' => ['UPE', 'WIJ', 'NNE'],               'notes' => []],
            ['code' => 'IS 2209',  'name' => 'Data Management and Governance',         'year' => 2, 'program' => 'IS', 'lecturer' => 'YSR', 'lecturer_name' => 'Dr. Y. S. Rajapaksha',  'engagement' => 'tutorial',           'hours' => 2, 'target' => 6, 'instructors' => ['WIJ', 'AYS', 'JRA', 'GLS'],        'notes' => []],
            ['code' => 'IS 2210',  'name' => 'Applied Data Science',                   'year' => 2, 'program' => 'IS', 'lecturer' => 'KTK', 'lecturer_name' => 'Dr. K. T. Kariyawasam',  'engagement' => 'tutorial',           'hours' => 2, 'target' => 4, 'instructors' => ['WDI', 'DUH', 'TSR', 'WIJ'],        'notes' => []],
            ['code' => 'IS 2211',  'name' => 'UI/UX Design',                           'year' => 2, 'program' => 'IS', 'lecturer' => 'DGS', 'lecturer_name' => 'Dr. D. G. Silva',       'engagement' => 'practical',          'hours' => 3, 'target' => 4, 'instructors' => ['TSR', 'PRL'],                      'notes' => []],
            ['code' => 'IS 2212',  'name' => 'Cloud Infrastructure and Applications',  'year' => 2, 'program' => 'IS', 'lecturer' => 'KMT', 'lecturer_name' => 'Dr. K. M. Thilina',     'engagement' => 'assignment_marking', 'hours' => 2, 'target' => 4, 'instructors' => ['DUH', 'WDI', 'WIJ'],               'notes' => []],

            ['code' => 'CS 3205',  'name' => 'Software Engineering',                   'year' => 3, 'program' => 'CS', 'lecturer' => 'NHP', 'lecturer_name' => 'Dr. N. H. Perera',      'engagement' => 'coordination_project', 'hours' => 2, 'target' => 5, 'instructors' => ['ADM', 'MVT'],                    'notes' => []],
            ['code' => 'IS 3202',  'name' => 'Enterprise Systems',                     'year' => 3, 'program' => 'IS', 'lecturer' => 'SMG', 'lecturer_name' => 'Dr. S. M. Gamage',      'engagement' => 'coordination_project', 'hours' => 2, 'target' => 4, 'instructors' => ['AYS', 'MAS', 'AMJ'],             'notes' => []],
        ];
    }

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

    /**
     * Who must be evaluated, and by whom: every junior staff member on a
     * course, by that course's lecturer in charge, once per teaching week.
     * Inactive and paused staff are not working, so nobody is due to
     * evaluate them.
     */
    public static function evaluationAssignments(): array
    {
        $staff = [];
        foreach (self::staff() as $s) {
            $staff[$s['code']] = $s;
        }

        $out = [];
        foreach (self::courses() as $c) {
            foreach ($c['instructors'] as $code) {
                $s = $staff[$code] ?? null;
                if (!$s || !$s['active'] || $s['paused']) {
                    continue;
                }
                $out[] = [
                    'staff_code'    => $code,
                    'staff_name'    => $s['name'],
                    'course_code'   => $c['code'],
                    'course_name'   => $c['name'],
                    'lecturer'      => $c['lecturer'],
                    'lecturer_name' => $c['lecturer_name'],
                ];
            }
        }
        return $out;
    }

    /**
     * Submitted evaluations, one per (staff, course, week). An evaluation is
     * exactly what the lecturer's form collects: a 1–5 star `rating` and an
     * optional `comment`. Names live on evaluationAssignments(), so each
     * record carries only its keys, its week and date, and those two fields —
     * this list covers a whole academic year.
     *
     * Most come from simulatedEvaluation() — the same rule the lecturers'
     * Evaluation History uses, so both pages agree on which weeks were missed.
     * The hand-written ones below carry comments and replace the generated
     * record for their week.
     */
    public static function evaluations(): array
    {
        $records = [];

        foreach (self::teachingWeeks() as $tw) {
            $week = $tw['start'];
            foreach (self::evaluationAssignments() as $a) {
                $sim = self::simulatedEvaluation($a['course_code'], $a['staff_code'], $week);
                if ($sim === null) {
                    continue;   // not evaluated this week
                }
                $records[$a['staff_code'] . '|' . $a['course_code'] . '|' . $week] = [
                    'staff_code'  => $a['staff_code'],
                    'course_code' => $a['course_code'],
                    'week'        => $week,
                    'date'        => $sim['date'],
                    'rating'      => $sim['rating'],
                ];
            }
        }

        foreach (self::writtenEvaluations() as $e) {
            $info = self::weekInfo($e['date']);
            if ($info === null) {
                continue;
            }
            unset($e['id']);
            $e['week'] = $info['start'];
            $records[$e['staff_code'] . '|' . $e['course_code'] . '|' . $e['week']] = $e;
        }

        // Every past teaching week × every assignment is a couple of thousand records; the real endpoint should return one period
        // at a time instead.
        return array_values($records);
    }

    /**
     * Every teaching week from the first semester up to and including the
     * current one, oldest first: [['start', 'number', 'semester', 'year',
     * 'label'], ...]. Future weeks are left out — nothing can be due yet.
     */
    public static function teachingWeeks(): array
    {
        $cal = self::calendar();
        $out = [];
        foreach ($cal['semesters'] as $sem) {
            foreach ($sem['teaching'] as $i => $start) {
                $n = $i + 1;
                if ($start > $cal['current']) {
                    break 2;
                }
                $out[] = [
                    'start'    => $start,
                    'number'   => $n,
                    'semester' => $sem['name'],
                    'year'     => $sem['year'],
                    'label'    => 'Week ' . $n . ' · ' . $sem['name'],
                ];
            }
        }
        return $out;
    }

    /**
     * The prototype's stand-in for "did this lecturer evaluate this person on
     * this course that week?": deterministic, so the same week always gives
     * the same answer on every page. About one in ten past weeks comes back
     * null (a week the lecturer forgot); the current week, still in progress,
     * is about half done. Otherwise ['date' => ISO, 'rating' => 3..5]. No
     * comment — most weekly evaluations in practice are a rating alone.
     */
    public static function simulatedEvaluation(string $courseCode, string $staffCode, string $weekStart): ?array
    {
        $rate = $weekStart === self::calendar()['current'] ? 50 : 90;
        $h = crc32($courseCode . '|' . $staffCode . '|' . $weekStart);
        if ($h % 100 >= $rate) {
            return null;
        }

        $date = (new \DateTimeImmutable($weekStart))->modify('+' . ($h % 5) . ' days')->format('Y-m-d');
        return ['date' => $date, 'rating' => 3 + (($h >> 7) % 3)];
    }

    /** Evaluations that came with a comment — shown in full in the detail panel. */
    private static function writtenEvaluations(): array
    {
        return [
            ['id' => 'eval-001', 'staff_code' => 'TSR', 'course_code' => 'CS 1308', 'date' => self::day(-8), 'rating' => 5, 'comment' => 'Exceptional algorithm demonstration; students consistently praise his step-by-step trace explanations. Could encourage quieter students to join in more during group tutorials.'],
            ['id' => 'eval-002', 'staff_code' => 'BMC', 'course_code' => 'CS 2310', 'date' => self::day(-11), 'rating' => 4, 'comment' => 'Strong command of MATLAB and the Fourier transform practicals, and proactive in lab setup. Should finish grading a day or two earlier when batches are large.'],
            ['id' => 'eval-003', 'staff_code' => 'DUH', 'course_code' => 'IS 1214',  'date' => self::day(-13), 'rating' => 5, 'comment' => 'Very approachable and patient with first-year students struggling with C pointers. Needs to follow the automated grading rubric more strictly.'],
            ['id' => 'eval-004', 'staff_code' => 'AMJ', 'course_code' => 'IS 1208',  'date' => self::day(-18), 'rating' => 4, 'comment' => 'Well-versed in UML modelling and agile case studies. Arrived late to two practical sessions because of a timetable clash, which should be resolved before next semester.'],
            ['id' => 'eval-005', 'staff_code' => 'WIJ', 'course_code' => 'IS 2209',  'date' => self::day(-21), 'rating' => 5, 'comment' => 'Took over two tutorial groups at short notice without any drop in quality. Carrying one of the heaviest loads in the department — watch for burnout.'],
            ['id' => 'eval-006', 'staff_code' => 'NJN', 'course_code' => 'CS 2311', 'date' => self::day(-24), 'rating' => 4, 'comment' => 'Deep practical knowledge of the OpenSSL toolchain. Some students found the explanations terse.'],
            ['id' => 'eval-007', 'staff_code' => 'PRL', 'course_code' => 'IS 2211',  'date' => self::day(-27), 'rating' => 5, 'comment' => 'Ran the Figma critique sessions entirely unaided. Ready for a heavier allocation next semester.'],
            ['id' => 'eval-008', 'staff_code' => 'TSH', 'course_code' => 'CS 1309', 'date' => self::day(-25), 'rating' => 3, 'comment' => 'Lab setup is always ready ahead of the session, but missed two marking deadlines. Needs a clearer handover when on leave.'],
        ];
    }
}
