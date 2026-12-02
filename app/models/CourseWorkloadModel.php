<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use PDO;

// CourseWorkloadModel: READS for the Coordinator's semester allocation matrix
// (Workload → Allocations / Course hours) and My Workload. It follows the
// department's workload spreadsheet:
//   "Workload" sheet             one row per course: its type (P/T/AM) and
//                                who instructs it
//   "Course Workload" sheet      per course: lecture and coursework hours a
//                                week, students, the TAL/TI lecturer
//   "Workload Allocation" sheet  per person: hours and count per type, total
//
// One matrix row per COURSE of a term (every course in `courses`, 003, of the
// term's semester). Stored by Part 1:
//   course_support (040)        the Coordinator's settings for a course: type,
//                               target, weekly hours, students, TAL. Every
//                               column is NULL until changed, and NULL means
//                               "use the default" (mostly: the timetable)
//   course_support_staff (041)  who is allocated to each course
//   allocation_pauses (042)     who is temporarily paused
// plus, read only: the lecturer rows of course_staff and the sessions in
// timetable_sessions.
//
// PER TERM (Phase 8, guide 09). Every row of 040 and 041 belongs to one
// semester term (terms, 030; TermModel). The reads take the term:
//   - the current or a draft term: every catalogue course of its semester,
//     with that term's settings and the timetable as the default;
//   - an ARCHIVED term: only the rows it has, and the values frozen when it
//     was archived (frozen_*) as the default. The timetable is never read for
//     the past, so a later timetable cannot change it.
//
//   roster()                the junior staff who can be allocated
//   courses() / course()    one row per course, with its settings, defaults and hours
//   sessionsForInstructor() the timetable sessions a person's courses attend
//   forStaff()              one person's rows, for My Workload
//   previousSettings()      what "Copy settings from last time" would copy
//   semesterNumber/Start/End()  the current term in short
//
// The rules the rows are worked out with are in WorkloadRules; every write is
// in AllocationWriter; a new term's hook is TermWorkload. (One class until
// 2026-11-29; split so each file has one job.)
class CourseWorkloadModel
{
    // The current term in short, for code that only needs one of its
    // numbers. Since Phase 8 they read TermModel::current() (the published
    // term in `terms`), not the fixture calendar.
    //
    // With NO published term there is no semester: the number falls back to
    // 1, and the start and end to today and yesterday, so "from today to the
    // end of the semester" is empty and nothing can be booked. Every writer
    // refuses anyway (TermModel::assertWritable()).

    /** 1 or 2: the current term's semester. */
    public static function semesterNumber(): int
    {
        return TermModel::current()['semester'] ?? 1;
    }

    /** The first day of the current term ('YYYY-MM-DD'). */
    public static function semesterStart(): string
    {
        return TermModel::current()['start_date'] ?? Clock::today();
    }

    /** The last teaching day of the current term ('YYYY-MM-DD'): the Friday of its final week. */
    public static function semesterEnd(): string
    {
        return TermModel::current()['end'] ?? Clock::daysFromToday(-1);
    }

    // ------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------

    /**
     * Junior academic staff, one entry each:
     *   ['code' => 'MAB', 'name' => 'Mr. A. Balasuriya', 'active' => true, 'paused' => false]
     *
     * Inactive (deactivated) members are kept, with active = false, so old
     * History rows can still show their names; the matrix will not let anyone
     * assign them. Pending sign-ups have no rank yet and are left out.
     */
    public function roster(): array
    {
        $rows = Database::getConnection()->query(
            "SELECT s.code, s.name,
                    (s.status = 'active')      AS active,
                    (p.staff_code IS NOT NULL) AS paused
             FROM staff s
             LEFT JOIN allocation_pauses p ON p.staff_code = s.code
             WHERE s.role = 'academic_staff' AND s.academic_rank = 'junior'
               AND s.status IN ('active', 'inactive')
             ORDER BY s.code"
        )->fetchAll(PDO::FETCH_ASSOC);

        $roster = [];
        foreach ($rows as $r) {
            $roster[] = [
                'code'   => $r['code'],
                'name'   => $r['name'],
                // MySQL returns "1"/"0" strings; the JS tests !l.active.
                'active' => (bool) $r['active'],
                'paused' => (bool) $r['paused'],
            ];
        }
        return $roster;
    }

    /**
     * Every matrix row of term $term (a TermModel term), one per course:
     *   ['code' => 'CS2201', 'name' => 'Data Structures & Algorithms', 'year' => 2, 'program' => 'CS',
     *    'lecturer' => 'PRM', 'lecturer_name' => 'Prof. R. Munasinghe',      the lead lecturer
     *    'lecturers' => ['PRM'],                                              all of them ("A/B")
     *    'type' => 'practicals', 'type_is_default' => true,                   null = Not set
     *    'lecture_hours' => 2.0, 'lecture_hours_is_default' => true,          per week
     *    'coursework_hours' => 2.0, 'coursework_hours_is_default' => false,   per week
     *    'timetable_lecture_hours' => 2.0, 'timetable_coursework_hours' => 3.0,
     *                           what the timetable gives, even when overridden
     *                           (the hours editor shows it for an empty box)
     *    'students' => 220,                                                   null = not entered
     *    'tal' => '', 'tal_name' => '', 'tal_share' => null,                  the TAL/TI lecturer
     *    'lecture_sem' => 30.0, 'coursework_sem' => 30.0, 'marking_sem' => 15.0,
     *    'hours' => 30.0,       each instructor's semester hours (hoursFor)
     *    'tal_hours' => 0.0,    the TAL's semester hours (talHours)
     *    'target' => 5, 'target_is_default' => false, 'has_sessions' => true,
     *    'instructors' => ['MAB', 'MKO'], 'notes' => {'MAB': 'Lab Lead'},
     *    'copy_from' => 'Semester 1 2025/26']   the term "Copy settings from last
     *                           time" would copy from; null if none, and always
     *                           null outside the current term
     *
     * The *_is_default flags say the value came from the default (the
     * timetable, or DEFAULT_TARGET), so the page can show it as such.
     *
     * The current or a draft term lists every catalogue course of its
     * semester; an archived term lists the rows it has (after the freeze, every
     * course that ran), and its defaults are the frozen_* values instead of
     * the timetable. The timetable is read by the term's semester number
     * until Part 2 gives sessions a term_id.
     *
     * Five queries (the courses, their lecturers, their session hours, the
     * people, the earlier terms' settings), joined up in PHP, so the number of
     * queries does not grow with the rows.
     */
    public function courses(array $term): array
    {
        $pdo      = Database::getConnection();
        $archived = $term['status'] === 'archived';

        // 1. The courses, with this term's settings (all NULL when a course
        //    has no course_support row) and the TAL's name.
        $columns = "c.code, c.title, c.year_of_study, c.department,
                    sup.support_type, sup.target_staff, sup.lecture_hours, sup.coursework_hours,
                    sup.students, sup.tal_code, sup.tal_share, tal.name AS tal_name,
                    sup.frozen_type, sup.frozen_lecture_hours, sup.frozen_coursework_hours";
        if ($archived) {
            // Only what the term itself recorded.
            $stmt = $pdo->prepare(
                "SELECT $columns
                 FROM course_support sup
                 JOIN courses c ON c.code = sup.course_code
                 LEFT JOIN staff tal ON tal.code = sup.tal_code
                 WHERE sup.term_id = :term
                 ORDER BY c.department, c.year_of_study, c.code"
            );
            $stmt->execute(['term' => $term['id']]);
        } else {
            // Every catalogue course of the term's semester.
            $stmt = $pdo->prepare(
                "SELECT $columns
                 FROM courses c
                 LEFT JOIN course_support sup ON sup.term_id = :term AND sup.course_code = c.code
                 LEFT JOIN staff tal ON tal.code = sup.tal_code
                 WHERE c.semester = :sem
                 ORDER BY c.department, c.year_of_study, c.code"
            );
            $stmt->execute(['term' => $term['id'], 'sem' => $term['semester']]);
        }
        $courseRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 2. The lecturers in charge, from course_staff: the lead first
        //    (is_lead, migration 063), then by code. Every course's (a short
        //    list); step 4 picks the ones it needs.
        //    (course_staff has no term yet, so an archived term shows today's
        //    lecturers until Part 2 makes it per term.)
        $lecturers = [];   // course code => [['code' => 'HND', 'name' => …], …]
        $rows = $pdo->query(
            "SELECT cs.course_code, s.code, s.name
             FROM course_staff cs
             JOIN staff s ON s.code = cs.staff_code
             WHERE cs.assignment_role = 'lecturer'
             ORDER BY cs.course_code, cs.is_lead DESC, s.code"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $lecturers[$r['course_code']][] = ['code' => $r['code'], 'name' => $r['name']];
        }

        // 3. Weekly hours per course and session type, from the timetable;
        //    not for an archived term (it has its frozen values). DISTINCT
        //    first, so a lab taught in two rooms at the same time counts once:
        //    an instructor attends one of the groups, not both. A twin course
        //    counts the classes it shares with its IS course (course_sessions,
        //    migration 066).
        $hoursByType = [];   // course code => [session type => hours a week]
        if (!$archived) {
            $stmt = $pdo->prepare(
                "SELECT t.course_code, t.session_type, SUM(t.duration_hours) AS hours
                 FROM (SELECT DISTINCT course_code, session_type, day_of_week, start_hour, duration_hours
                       FROM course_sessions WHERE semester = :sem) t
                 GROUP BY t.course_code, t.session_type"
            );
            $stmt->execute(['sem' => $term['semester']]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $hoursByType[$r['course_code']][$r['session_type']] = (float) $r['hours'];
            }
        }

        // 3b. What "Copy settings from last time" would copy, per course
        //     (previousSettings()): only for the current term.
        $previous = $term['status'] === 'published' ? $this->previousSettings($term) : [];

        $courses = [];   // course code => row, so step 4 can find each row
        foreach ($courseRows as $r) {
            $code  = $r['code'];
            $types = $hoursByType[$code] ?? [];       // [] = no sessions this semester
            $lects = $lecturers[$code] ?? [];

            // The defaults, used for every setting left at NULL: what the
            // timetable says, or for an archived term what was frozen.
            if ($archived) {
                $timetableLecture    = (float) ($r['frozen_lecture_hours'] ?? 0);
                $timetableCoursework = (float) ($r['frozen_coursework_hours'] ?? 0);
                $defaultType         = $r['frozen_type'];
                $hasSessions         = $timetableLecture + $timetableCoursework > 0;
            } else {
                $timetableLecture    = $types['lecture'] ?? 0.0;
                $timetableCoursework = ($types['lab'] ?? 0.0) + ($types['practical'] ?? 0.0) + ($types['tutorial'] ?? 0.0);
                $defaultType         = WorkloadRules::defaultType(array_keys($types));
                $hasSessions         = $types !== [];
            }

            $row = [
                'code'          => $code,
                'name'          => $r['title'],
                'year'          => (int) $r['year_of_study'],
                'program'       => strtoupper($r['department']),
                'lecturer'      => $lects[0]['code'] ?? '',
                'lecturer_name' => $lects[0]['name'] ?? '',
                'lecturers'     => array_column($lects, 'code'),

                'type'            => $r['support_type'] ?? $defaultType,
                'type_is_default' => $r['support_type'] === null,

                // Numbers, not strings: the JS adds hours up, and "3" + 2
                // would concatenate.
                'lecture_hours'               => $r['lecture_hours'] === null ? $timetableLecture : (float) $r['lecture_hours'],
                'lecture_hours_is_default'    => $r['lecture_hours'] === null,
                'coursework_hours'            => $r['coursework_hours'] === null ? $timetableCoursework : (float) $r['coursework_hours'],
                'coursework_hours_is_default' => $r['coursework_hours'] === null,
                'timetable_lecture_hours'     => $timetableLecture,
                'timetable_coursework_hours'  => $timetableCoursework,
                'students'                    => $r['students'] === null ? null : (int) $r['students'],

                'tal'       => $r['tal_code'] ?? '',
                'tal_name'  => $r['tal_name'] ?? '',
                'tal_share' => $r['tal_share'] === null ? null : (float) $r['tal_share'],

                'target'            => $r['target_staff'] === null ? WorkloadRules::DEFAULT_TARGET : (int) $r['target_staff'],
                'target_is_default' => $r['target_staff'] === null,
                'has_sessions'      => $hasSessions,
                // Every row starts with these, so a row nobody is on yet still
                // has the keys the JS reads.
                'instructors' => [],
                'notes'       => [],
                'copy_from'   => isset($previous[$code]) ? $previous[$code]['term_label'] : null,
            ];

            // The "Course Workload" sheet's semester columns, then the hours
            // each person on this course earns.
            // The term's own number of teaching weeks (terms.weeks).
            $row['weeks']          = (int) $term['weeks'];
            $row['lecture_sem']    = $row['weeks'] * $row['lecture_hours'];
            $row['coursework_sem'] = $row['weeks'] * $row['coursework_hours'];
            $row['marking_sem']    = WorkloadRules::markingHours($row['students'] ?? 0);
            $row['hours']          = WorkloadRules::hoursFor($row);
            $row['tal_hours']      = WorkloadRules::talHours($row);

            $courses[$code] = $row;
        }

        // 4. Everyone on those courses in this term, oldest allocation first.
        $stmt = $pdo->prepare(
            "SELECT ss.course_code, ss.staff_code, ss.note
             FROM course_support_staff ss
             WHERE ss.term_id = :term
             ORDER BY ss.assigned_at, ss.staff_code"
        );
        $stmt->execute(['term' => $term['id']]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($courses[$r['course_code']])) {
                continue;   // not a course of this term's list (cannot happen after the freeze)
            }
            $courses[$r['course_code']]['instructors'][] = $r['staff_code'];
            if ($r['note'] !== null) {
                $courses[$r['course_code']]['notes'][$r['staff_code']] = $r['note'];
            }
        }

        // notes as an object, so an empty one is {} in the JSON rather than [].
        foreach ($courses as $code => $c) {
            $courses[$code]['notes'] = (object) $c['notes'];
        }

        return array_values($courses);
    }

    /** One matrix row by course code, or null if it is not a course of $term. */
    public function course(array $term, string $code): ?array
    {
        foreach ($this->courses($term) as $c) {
            if ($c['code'] === $code) {
                return $c;
            }
        }
        return null;
    }

    /**
     * The timetable sessions $staff should see in their own calendar as an
     * INSTRUCTOR: for every course of $term they are on, the sessions that
     * match the course's type:
     *   Practicals  -> its lab and practical sessions
     *   Tutorials   -> its tutorial sessions
     *   Assignment Marking / Coordination / Not set -> none (that work is
     *                  done outside the timetable)
     * Same shape as TimetableSessionModel::forStaffManager() (Part 2), so
     * their staff timetable can simply add these to the sessions it shows:
     *   ['course_code' => 'CS1101', 'course_name' => '…', 'day_of_week' => 'mon',
     *    'start_hour' => 8, 'duration_hours' => 2, 'session_type' => 'lab']
     * An archived term has none: its sessions are not kept (until Part 2
     * gives sessions a term_id), only its frozen hours.
     * A twin course's shared classes are its own (course_sessions, migration
     * 066); 'row_course' is the course the row is stored under.
     */
    public function sessionsForInstructor(string $staff, array $term): array
    {
        if ($term['status'] === 'archived') {
            return [];
        }
        $attends = WorkloadRules::ATTENDS;

        $wanted = [];   // course code => session types to show
        foreach ($this->courses($term) as $c) {
            if (in_array($staff, $c['instructors'], true) && isset($attends[$c['type'] ?? ''])) {
                $wanted[$c['code']] = $attends[$c['type']];
            }
        }
        if ($wanted === []) {
            return [];
        }

        // Every session of those courses; keep the matching types in PHP.
        // One placeholder per course code (:c0, :c1, …).
        $placeholders = [];
        $params = ['sem' => $term['semester']];
        foreach (array_keys($wanted) as $i => $code) {
            $placeholders[] = ':c' . $i;
            $params['c' . $i] = $code;
        }
        $stmt = Database::getConnection()->prepare(
            "SELECT DISTINCT ts.course_code, ts.row_course, c.title, ts.day_of_week, ts.start_hour, ts.duration_hours, ts.session_type
             FROM course_sessions ts
             JOIN courses c ON c.code = ts.course_code
             WHERE ts.semester = :sem AND ts.course_code IN (" . implode(', ', $placeholders) . ")
             ORDER BY FIELD(ts.day_of_week, 'mon', 'tue', 'wed', 'thu', 'fri'), ts.start_hour, ts.course_code"
        );
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!in_array($row['session_type'], $wanted[$row['course_code']], true)) {
                continue;
            }
            $out[] = [
                'course_code'    => $row['course_code'],
                'row_course'     => $row['row_course'],
                'course_name'    => $row['title'],
                'day_of_week'    => $row['day_of_week'],
                'start_hour'     => (int) $row['start_hour'],
                'duration_hours' => (int) $row['duration_hours'],
                'session_type'   => $row['session_type'],
            ];
        }
        return $out;
    }

    /**
     * $staff's courses in term $term, for their My Workload page: one row per
     * course they instruct, and one per course they lecture as TAL/TI.
     *   ['code' => 'CS1101', 'name' => '…', 'credits' => 3, 'year' => 1, 'program' => 'CS',
     *    'lecturers' => [['code' => 'DSC', 'name' => '…']],
     *    'other_instructors' => [['code' => 'MKA', 'name' => '…'], …],
     *    'type' => 'practicals', 'type_label' => 'Practicals',
     *    'role' => 'Lab Lead',          the allocation's note, else the type label,
     *                                   or "TAL/TI lecturer (0.3)" for a TAL row
     *    'is_tal' => false,
     *    'hours' => 45.0,               this semester (hoursFor(), or talHours() for a TAL row)
     *    'per_week' => 3.0,             hours / 15 for work done every week (Practicals,
     *                                   Tutorials, TAL lectures); null for Marking / Coordination
     *    'sessions' => [['day' => 'mon', 'start_hour' => 8, 'duration_hours' => 1, 'session_type' => 'lab'], …],
     *                                   the sessions they attend (ATTENDS), [] for Marking / Coordination
     *    'session_hours' => 3.0]        those sessions' hours a week
     * The numbers are the same ones the Coordinator's By staff view adds up.
     */
    public function forStaff(string $staff, array $term): array
    {
        $pdo     = Database::getConnection();
        $courses = $this->courses($term);
        $names   = array_column($this->roster(), 'name', 'code');

        // The courses this person is on, as instructor or as TAL.
        $mine = array_values(array_filter($courses, fn($c) => in_array($staff, $c['instructors'], true) || $c['tal'] === $staff));
        if ($mine === []) {
            return [];
        }

        // Credits and every lecturer's name, for those courses (one query each).
        $placeholders = [];
        $params = [];
        foreach ($mine as $i => $c) {
            $placeholders[] = ':c' . $i;
            $params['c' . $i] = $c['code'];
        }
        $in = implode(', ', $placeholders);
        $stmt = $pdo->prepare("SELECT code, credits FROM courses WHERE code IN ($in)");
        $stmt->execute($params);
        $credits = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'credits', 'code');

        $stmt = $pdo->prepare(
            "SELECT cs.course_code, s.code, s.name FROM course_staff cs JOIN staff s ON s.code = cs.staff_code
             WHERE cs.assignment_role = 'lecturer' AND cs.course_code IN ($in)
             ORDER BY cs.is_lead DESC, s.code"
        );
        $stmt->execute($params);
        $lecturers = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $lecturers[$l['course_code']][] = ['code' => $l['code'], 'name' => $l['name']];
        }

        // The sessions they attend, grouped by course.
        $sessions = [];
        foreach ($this->sessionsForInstructor($staff, $term) as $s) {
            $sessions[$s['course_code']][] = [
                'day'            => $s['day_of_week'],
                'start_hour'     => $s['start_hour'],
                'duration_hours' => $s['duration_hours'],
                'session_type'   => $s['session_type'],
            ];
        }

        $weekly = fn(?string $type) => in_array($type, ['practicals', 'tutorials'], true);
        $rows = [];
        foreach ($mine as $c) {
            $base = [
                'code'              => $c['code'],
                'name'              => $c['name'],
                'credits'           => (int) ($credits[$c['code']] ?? 0),
                'year'              => $c['year'],
                'program'           => $c['program'],
                'lecturers'         => $lecturers[$c['code']] ?? [],
                'other_instructors' => array_map(fn($code) => ['code' => $code, 'name' => $names[$code] ?? $code],
                                                 array_values(array_diff($c['instructors'], [$staff]))),
                'type'              => $c['type'],
                'type_label'        => WorkloadRules::typeLabel($c['type']),
            ];

            if (in_array($staff, $c['instructors'], true)) {
                $mySessions = $sessions[$c['code']] ?? [];
                $notes = (array) $c['notes'];
                $rows[] = $base + [
                    'role'          => $notes[$staff] ?? WorkloadRules::typeLabel($c['type']),
                    'is_tal'        => false,
                    'hours'         => $c['hours'],
                    'per_week'      => $weekly($c['type']) ? round($c['hours'] / $c['weeks'], 1) : null,
                    'sessions'      => $mySessions,
                    'session_hours' => (float) array_sum(array_column($mySessions, 'duration_hours')),
                ];
            }
            if ($c['tal'] === $staff) {
                $rows[] = $base + [
                    'role'          => 'TAL/TI lecturer (' . $c['tal_share'] . ')',
                    'is_tal'        => true,
                    'hours'         => $c['tal_hours'],
                    'per_week'      => round($c['tal_hours'] / $c['weeks'], 1),
                    'sessions'      => [],
                    'session_hours' => 0.0,
                ];
            }
        }
        return $rows;
    }

    /**
     * What "Copy settings from last time" would copy, per course: the
     * settings of the most recent EARLIER term (by start date, published or
     * archived, never a draft) in which the Coordinator set something for it.
     *   ['CS3302' => ['support_type' => 'tutorials', 'target_staff' => null, …,
     *                 'term_label' => 'Semester 1 2025/26'], …]
     * A course whose earlier rows hold only frozen values (nothing was set)
     * is left out: there is nothing to copy. (Used by courses() for
     * copy_from, and by AllocationWriter::copySettings().)
     */
    public function previousSettings(array $term): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT sup.course_code, sup." . implode(', sup.', WorkloadRules::SETTING_COLUMNS) . ",
                    t.academic_year, t.semester
             FROM course_support sup
             JOIN terms t ON t.id = sup.term_id
             WHERE t.start_date < :start AND t.status IN ('published', 'archived')
               AND (sup." . implode(' IS NOT NULL OR sup.', WorkloadRules::SETTING_COLUMNS) . " IS NOT NULL)
             ORDER BY t.start_date DESC"
        );
        $stmt->execute(['start' => $term['start_date']]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // Newest first, so the first row per course is the latest.
            if (!isset($out[$r['course_code']])) {
                $r['term_label'] = TermModel::label($r);
                $out[$r['course_code']] = $r;
            }
        }
        return $out;
    }
}
