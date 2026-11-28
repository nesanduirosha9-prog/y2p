<?php

namespace app\models;

use app\core\Database;
use app\services\WorkloadNotifier;
use PDO;
use PDOException;

// CourseWorkloadModel: the Coordinator's semester allocation matrix
// (Workload → Courses). It follows the department's workload spreadsheet:
//   "Workload" sheet             one row per course: its type (P/T/AM) and
//                                who instructs it
//   "Course Workload" sheet      per course: lecture and coursework hours a
//                                week, students, the TAL/TI lecturer
//   "Workload Allocation" sheet  per person: hours and count per type, total
//
// One matrix row per COURSE of the current semester (every course in
// `courses`, 003). Stored by Part 1:
//   course_support (040)        the Coordinator's settings for a course: type,
//                               target, weekly hours, students, TAL. Every
//                               column is NULL until changed, and NULL means
//                               "use the default" (mostly: the timetable)
//   course_support_staff (041)  who is allocated to each course
//   allocation_pauses (042)     who is temporarily paused
// plus, read only: the lecturer rows of course_staff and the sessions in
// timetable_sessions.
//
// PER TERM (Phase 8, 2026-11-28; guide 09). Every row of 040 and 041 belongs
// to one semester term (terms, 030; TermModel). The reads take the term:
//   - the current or a draft term: every catalogue course of its semester,
//     with that term's settings and the timetable as the default, as before;
//   - an ARCHIVED term: only the rows it has, and the values frozen when it
//     was archived (frozen_*) as the default. The timetable is never read for
//     the past, so a later timetable cannot change it.
// The writes always go to the CURRENT term (TermModel::current()), after
// TermModel::assertWritable(), which throws \DomainException (-> 409) when no
// term is published. No write ever takes a term from the request.
//   copySettings()     "Copy settings from last time": what the Coordinator
//                      SET the last time a course ran; never the people
//   onTermPublished()  TermModel::publish()'s hook: freeze the old term,
//                      empty the instructor mirror, cancel its pending requests
//
// HOURS are per person, for the whole semester, using the spreadsheet's own
// formulas (hoursFor() and talHours() below, the ONLY place they live):
//   Practicals              15 x coursework hours a week
//   Tutorials               15 x coursework hours a week x 2 (preparation)
//   Assignment Marking      students / 30 x 2, rounded
//   Coordination (Lecture)  15 x lecture hours a week
//   Coordination (Projects) 15 x lecture hours a week
//   TAL/TI lecturer         15 x lecture hours a week x 3 (1 h lecture +
//                           2 h preparation) x their share
// Every instructor on a course gets the course's full hours; they are not
// split between them (the same as the spreadsheet).
//
// Reads:
//   roster()    the junior staff who can be allocated
//   courses()   one row per course, with its settings, defaults and hours
//   staffLoad() per person: tasks, hours (also per type), duties
// staffLoad(), medianHours() and blockReason() are static and run no SQL:
// plain arithmetic over what roster() and courses() returned, so the
// controller re-checks an assignment with the SAME rules the browser used
// (workload_matrix.js computeLoad() / medianLoad() / blockReason()).
//
// Writes (called by coordinator/AllocationsController, Coordinator only):
//   assign() / unassign() / move()      who is on a course
//   setType() / setTarget() / setHours() a course's settings
//   copySettings()                      settings from the last time it ran
//   pause() / unpause()                 allocation_pauses
//   releaseStaff()                      for StaffModel::deactivate()
// Every change to who is on a course, in one transaction:
//   - course_support_staff is changed,
//   - course_staff is kept in step (decision D2): being on a course makes
//     you its 'instructor' there; leaving it removes that row. The timetable
//     and course pages read instructors from course_staff;
//   - one allocation_log row is written (kind = 'course'), so the History tab
//     can show it even after the allocation itself is gone;
//   - the person is told (WorkloadNotifier), but only once the transaction
//     has committed: flush() after commit, discard() after a rollback.
// The real work is in doAssign() / doUnassign(), which run inside a
// transaction the caller has already opened. That is how move() does both
// halves atomically, and how releaseStaff() runs inside deactivate()'s.
// The controller validates first (who, which course, overloaded?); these
// methods only report whether the database change happened.
class CourseWorkloadModel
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
     * (sessionsForInstructor()), so the two always agree. Everyone the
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
    public const SEMESTER_WEEKS     = 15;  // teaching weeks in a semester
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
     * is "overloaded" and cannot be given another course. MUST stay equal to
     * BAND.overload in app/public/js/workload_matrix.js: change both or neither.
     */
    public const OVERLOAD = 1.5;

    /**
     * The course_support columns setType() / setTarget() / setHours() may
     * write. saveSettings() refuses any other name, because the names are
     * put into the SQL text (values never are).
     */
    private const SETTING_COLUMNS = [
        'support_type', 'target_staff', 'lecture_hours', 'coursework_hours', 'students', 'tal_code', 'tal_share',
    ];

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
        return TermModel::current()['start_date'] ?? date('Y-m-d');
    }

    /** The last teaching day of the current term ('YYYY-MM-DD'): the Friday of its final week. */
    public static function semesterEnd(): string
    {
        return TermModel::current()['end'] ?? date('Y-m-d', strtotime('-1 day'));
    }

    // ------------------------------------------------------------------
    // Types and hours: the spreadsheet's rules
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
        return $type === null ? self::NOT_SET : self::SUPPORT_TYPES[$type];
    }

    /** Marking hours for a semester: students / 30 x 2, rounded (the sheet's ROUND(K/30*2, 0)). */
    public static function markingHours(int $students): float
    {
        return (float) round($students / self::STUDENTS_PER_BATCH * self::HOURS_PER_BATCH);
    }

    /**
     * The hours ONE instructor on course row $c earns for the semester,
     * from its type. A course with no type earns nothing yet.
     */
    public static function hoursFor(array $c): float
    {
        $weeks = self::SEMESTER_WEEKS;

        $hours = match ($c['type']) {
            'practicals'         => $weeks * $c['coursework_hours'],
            'tutorials'          => $weeks * $c['coursework_hours'] * self::TUTORIAL_FACTOR,
            'assignment_marking' => self::markingHours($c['students'] ?? 0),
            'coord_lecture',
            'coord_projects'     => $weeks * $c['lecture_hours'],
            default              => 0.0,
        };
        return round($hours, 1);
    }

    /**
     * The hours course row $c's TAL/TI lecturer earns for their share of the
     * lectures: 15 x lecture hours a week x 3 x share. 0 if it has no TAL.
     */
    public static function talHours(array $c): float
    {
        if ($c['tal'] === '' || $c['tal_share'] === null) {
            return 0.0;
        }
        return round(self::SEMESTER_WEEKS * $c['lecture_hours'] * self::LECTURE_FACTOR * $c['tal_share'], 1);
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
     *    'lecturer' => 'PRM', 'lecturer_name' => 'Prof. R. Munasinghe',      the first lecturer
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

        // 2. The lecturers in charge, from course_staff, in code order. Every
        //    course's (a short list); step 4 picks the ones it needs.
        //    (course_staff has no term yet, so an archived term shows today's
        //    lecturers until Part 2 makes it per term.)
        $lecturers = [];   // course code => [['code' => 'HND', 'name' => …], …]
        $rows = $pdo->query(
            "SELECT cs.course_code, s.code, s.name
             FROM course_staff cs
             JOIN staff s ON s.code = cs.staff_code
             WHERE cs.assignment_role = 'lecturer'
             ORDER BY cs.course_code, s.code"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $lecturers[$r['course_code']][] = ['code' => $r['code'], 'name' => $r['name']];
        }

        // 3. Weekly hours per course and session type, from the timetable;
        //    not for an archived term (it has its frozen values). DISTINCT
        //    first, so a lab taught in two rooms at the same time counts once:
        //    an instructor attends one of the groups, not both.
        $hoursByType = [];   // course code => [session type => hours a week]
        if (!$archived) {
            $stmt = $pdo->prepare(
                "SELECT t.course_code, t.session_type, SUM(t.duration_hours) AS hours
                 FROM (SELECT DISTINCT course_code, session_type, day_of_week, start_hour, duration_hours
                       FROM timetable_sessions WHERE semester = :sem) t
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
                $defaultType         = self::defaultType(array_keys($types));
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

                'target'            => $r['target_staff'] === null ? self::DEFAULT_TARGET : (int) $r['target_staff'],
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
            $row['lecture_sem']    = self::SEMESTER_WEEKS * $row['lecture_hours'];
            $row['coursework_sem'] = self::SEMESTER_WEEKS * $row['coursework_hours'];
            $row['marking_sem']    = self::markingHours($row['students'] ?? 0);
            $row['hours']          = self::hoursFor($row);
            $row['tal_hours']      = self::talHours($row);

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
     */
    public function sessionsForInstructor(string $staff, array $term): array
    {
        if ($term['status'] === 'archived') {
            return [];
        }
        $attends = self::ATTENDS;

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
            "SELECT DISTINCT ts.course_code, c.title, ts.day_of_week, ts.start_hour, ts.duration_hours, ts.session_type
             FROM timetable_sessions ts
             JOIN courses c ON c.code = ts.course_code
             WHERE ts.semester = :sem AND ts.course_code IN (" . implode(', ', $placeholders) . ")
             ORDER BY FIELD(ts.day_of_week, 'mon', 'tue', 'wed', 'thu', 'fri'), ts.start_hour"
        );
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!in_array($row['session_type'], $wanted[$row['course_code']], true)) {
                continue;
            }
            $out[] = [
                'course_code'    => $row['course_code'],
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
             WHERE cs.assignment_role = 'lecturer' AND cs.course_code IN ($in) ORDER BY s.code"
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
                'type_label'        => self::typeLabel($c['type']),
            ];

            if (in_array($staff, $c['instructors'], true)) {
                $mySessions = $sessions[$c['code']] ?? [];
                $notes = (array) $c['notes'];
                $rows[] = $base + [
                    'role'          => $notes[$staff] ?? self::typeLabel($c['type']),
                    'is_tal'        => false,
                    'hours'         => $c['hours'],
                    'per_week'      => $weekly($c['type']) ? round($c['hours'] / self::SEMESTER_WEEKS, 1) : null,
                    'sessions'      => $mySessions,
                    'session_hours' => (float) array_sum(array_column($mySessions, 'duration_hours')),
                ];
            }
            if ($c['tal'] === $staff) {
                $rows[] = $base + [
                    'role'          => 'TAL/TI lecturer (' . $c['tal_share'] . ')',
                    'is_tal'        => true,
                    'hours'         => $c['tal_hours'],
                    'per_week'      => round($c['tal_hours'] / self::SEMESTER_WEEKS, 1),
                    'sessions'      => [],
                    'session_hours' => 0.0,
                ];
            }
        }
        return $rows;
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
     * People not in $roster (for example a senior on a course) are ignored.
     */
    public static function staffLoad(array $roster, array $courses, array $weekDuties): array
    {
        // One empty {hours, count} per column, plus 'not_set'.
        $emptyByType = [];
        foreach (array_keys(self::LOAD_COLUMNS) as $key) {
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
                'by_type' => $emptyByType,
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

        // Adding many decimals can leave 52.00000001; round once at the end.
        foreach ($load as $code => $l) {
            $load[$code]['hours'] = round($l['hours'], 1);
        }

        return array_values($load);
    }

    /**
     * Median semester hours of the ACTIVE people in $load: the reference the
     * load bands are cut from. Same as medianLoad() in workload_matrix.js.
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
     * server's copy of blockReason() in workload_matrix.js, whose comment says
     * the browser check is advisory and the server must re-check.
     * A course with no type is refused first: until it has one, nobody can
     * tell how many hours joining it would add.
     */
    public static function blockReason(array $l, array $c, float $median): string
    {
        if ($c['type'] === null) {
            return "Choose the course's type first";   // no type = no hours to count
        }
        if (!$l['active']) {
            return 'Inactive';
        }
        if ($l['paused']) {
            return 'Temporarily paused';
        }
        if ($median > 0 && $l['hours'] + $c['hours'] >= $median * self::OVERLOAD) {
            return 'Would be overloaded';
        }
        return '';
    }

    // ------------------------------------------------------------------
    // Writes: who is on a course
    // ------------------------------------------------------------------

    /**
     * Puts $staff on course $course in the current term. False if the course
     * does not exist or the save failed.
     * @throws \DomainException no published term (every writer below too)
     */
    public function assign(string $course, string $staff, string $actor): bool
    {
        $term = $this->writableTerm();
        $pdo  = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->courseSnapshot($pdo, $course, $term);
            if ($snap === null) {
                $pdo->rollBack();
                return false;
            }
            $this->doAssign($pdo, $snap, $staff, $actor);
            $pdo->commit();
            WorkloadNotifier::flush();
            return true;
        } catch (PDOException $e) {
            // e.g. two clicks racing: the second INSERT hits the primary key.
            $pdo->rollBack();
            WorkloadNotifier::discard();
            return false;
        }
    }

    /** Takes $staff off course $course. False if they were not on it. */
    public function unassign(string $course, string $staff, string $actor, string $note = ''): bool
    {
        $term = $this->writableTerm();
        $pdo  = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->courseSnapshot($pdo, $course, $term);
            if ($snap === null || !$this->doUnassign($pdo, $snap, $staff, $actor, $note)) {
                $pdo->rollBack();
                WorkloadNotifier::discard();
                return false;
            }
            $pdo->commit();
            WorkloadNotifier::flush();
            return true;
        } catch (PDOException $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();
            return false;
        }
    }

    /**
     * Moves $from's place on a course to $to: the "Even out" suggestion's
     * Apply. Both halves in ONE transaction, so the course is never left
     * half-moved: if either part fails, neither happens.
     */
    public function move(string $course, string $from, string $to, string $actor): bool
    {
        $term = $this->writableTerm();
        $pdo  = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $snap = $this->courseSnapshot($pdo, $course, $term);
            if ($snap === null || !$this->doUnassign($pdo, $snap, $from, $actor, 'moved to ' . $to)) {
                $pdo->rollBack();
                WorkloadNotifier::discard();
                return false;
            }
            $this->doAssign($pdo, $snap, $to, $actor);
            $pdo->commit();
            WorkloadNotifier::flush();
            return true;
        } catch (PDOException $e) {
            $pdo->rollBack();
            WorkloadNotifier::discard();
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Writes: a course's settings (course_support)
    // ------------------------------------------------------------------

    /**
     * Sets a course's type: one of SUPPORT_TYPES' keys, or null for "back to
     * the default" (what the timetable gives). The controller checks the key.
     */
    public function setType(string $course, ?string $type, string $actor): void
    {
        $this->saveSettings($this->writableTerm(), $course, ['support_type' => $type], $actor);
    }

    /**
     * Sets how many instructors $course needs. $target = null means "back to
     * the default", DEFAULT_TARGET. The controller checks the course and the
     * range.
     */
    public function setTarget(string $course, ?int $target, string $actor): void
    {
        $this->saveSettings($this->writableTerm(), $course, ['target_staff' => $target], $actor);
    }

    /**
     * Sets a course's "Course Workload" figures, all five at once:
     *   ['lecture_hours' => 2.0, 'coursework_hours' => null, 'students' => 230,
     *    'tal_code' => 'TSS', 'tal_share' => 0.3]
     * null means "back to the default" (the timetable's hours, no students
     * entered, no TAL). The controller checks every value first.
     */
    public function setHours(string $course, array $values, string $actor): void
    {
        $this->saveSettings($this->writableTerm(), $course, [
            'lecture_hours'    => $values['lecture_hours'],
            'coursework_hours' => $values['coursework_hours'],
            'students'         => $values['students'],
            'tal_code'         => $values['tal_code'],
            'tal_share'        => $values['tal_share'],
        ], $actor);
    }

    /**
     * Saves some columns of $course's course_support row in $term, creating
     * the row if it has none. $values is column => value, for example
     * ['support_type' => 'tutorials'].
     *
     * Two statements:
     *   1. INSERT ... ON DUPLICATE KEY UPDATE: "insert, or update if the
     *      course already has a row in this term" ((term_id, course_code) is
     *      the primary key). Only the columns in $values change; the others
     *      keep what they had.
     *   2. If every setting is now NULL, the row holds nothing but defaults,
     *      so it is deleted (a row exists only when something was changed).
     * No transaction: each statement is safe on its own, and step 2 can run
     * again at any time without harm.
     *
     * The column NAMES are written into the SQL text, which is why each one
     * must be in SETTING_COLUMNS: they come from this class, never from the
     * request. The VALUES are bound as usual.
     */
    private function saveSettings(array $term, string $course, array $values, string $actor): void
    {
        $columns = array_keys($values);
        foreach ($columns as $column) {
            if (!in_array($column, self::SETTING_COLUMNS, true)) {
                throw new \InvalidArgumentException('Not a course setting: ' . $column);
            }
        }

        // e.g. "support_type" -> ":support_type" and "support_type = VALUES(support_type)"
        $placeholders = array_map(fn($col) => ':' . $col, $columns);
        $updates      = array_map(fn($col) => $col . ' = VALUES(' . $col . ')', $columns);

        $pdo = Database::getConnection();
        $pdo->prepare(
            "INSERT INTO course_support (term_id, course_code, set_by, " . implode(', ', $columns) . ")
             VALUES (:term, :course, :by, " . implode(', ', $placeholders) . ")
             ON DUPLICATE KEY UPDATE set_by = VALUES(set_by), " . implode(', ', $updates)
        )->execute(['term' => $term['id'], 'course' => $course, 'by' => $actor] + $values);

        // (A row with frozen values is never deleted; only an archived term
        // has those, and nothing writes to an archived term.)
        $pdo->prepare(
            "DELETE FROM course_support
             WHERE term_id = :term AND course_code = :course
               AND support_type IS NULL AND target_staff IS NULL
               AND lecture_hours IS NULL AND coursework_hours IS NULL
               AND students IS NULL AND tal_code IS NULL AND tal_share IS NULL
               AND frozen_type IS NULL AND frozen_lecture_hours IS NULL AND frozen_coursework_hours IS NULL"
        )->execute(['term' => $term['id'], 'course' => $course]);
    }

    // ------------------------------------------------------------------
    // Writes: a new term (Phase 8)
    // ------------------------------------------------------------------

    /**
     * "Copy settings from last time": for course $course, or for every course
     * of the current term when $course is null, copies what the Coordinator
     * SET the most recent earlier time the course ran (previousSettings()):
     * type, target, lecture / coursework hours, students, TAL and share.
     *
     * The seven columns are copied as they were, NULL included: a value that
     * followed the timetable then follows the NEW timetable now. The frozen_*
     * values are never copied. Nobody is allocated: people are never copied.
     * A TAL who is no longer an active junior, or is paused, is left out (with
     * a note), the same people setHours() would refuse.
     *
     * Overwrites the current term's settings of those courses, in ONE
     * transaction: all of them change, or (on an error) none.
     * Returns:
     *   ['copied'  => ['CS3302' => 'Semester 1 2025/26', …],   course => from
     *    'nothing' => ['CS3303', …],      no earlier term had anything set
     *    'notes'   => ['TSS is paused, so CS1102 was copied without its TAL.']]
     * The controller checks that $course is a row of the current term.
     * @throws \DomainException no published term
     */
    public function copySettings(?string $course, string $actor): array
    {
        $term     = $this->writableTerm();
        $previous = $this->previousSettings($term);
        $codes    = $course !== null ? [$course] : array_column($this->courses($term), 'code');

        // Who may be a TAL: active juniors who are not paused (roster()).
        $usable = [];
        foreach ($this->roster() as $r) {
            $usable[$r['code']] = $r['active'] && !$r['paused'];
        }

        $out = ['copied' => [], 'nothing' => [], 'notes' => []];
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            foreach ($codes as $code) {
                if (!isset($previous[$code])) {
                    $out['nothing'][] = $code;
                    continue;
                }
                $p = $previous[$code];
                $values = [];
                foreach (self::SETTING_COLUMNS as $column) {
                    $values[$column] = $p[$column];
                }
                if ($values['tal_code'] !== null && !($usable[$values['tal_code']] ?? false)) {
                    $out['notes'][] = $values['tal_code'] . ' is no longer available as a TAL, so '
                                    . $code . ' was copied without its TAL.';
                    $values['tal_code']  = null;
                    $values['tal_share'] = null;
                }
                $this->saveSettings($term, $code, $values, $actor);
                $out['copied'][$code] = $p['term_label'];
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $out;
    }

    /**
     * TermModel::publish()'s hook: closes the old term's Workload and opens
     * the new one, inside publish()'s transaction (hence $pdo, and no
     * transaction of its own). Runs BEFORE the statuses change, so $old is
     * still the published term and courses($old) still reads the timetable.
     *   1. FREEZE $old: for every course of it, write what the TIMETABLE
     *      gives it now (the defaults its settings override: the type its
     *      sessions suggest, its lecture and coursework hours a week) into
     *      frozen_*, inserting a row for a course that had none. From now on
     *      the archived term reads `setting ?? frozen`, which is exactly what
     *      the matrix showed, and never the timetable again.
     *   2. Cancel $old's still-pending duty requests: the semester they were
     *      for is over ("The semester ended before it was decided.").
     *   3. course_staff's instructor rows mirror the current term (D2): empty
     *      them and rebuild them from $new's allocations, which for a new
     *      term is nobody.
     * Nothing else is deleted, and no History row is touched.
     * $old is null the very first time a term is published.
     * Returns what it did, for the caller or a test:
     *   ['frozen' => 15, 'cancelled' => 2, 'instructors' => 0]
     */
    public function onTermPublished(PDO $pdo, ?array $old, array $new): array
    {
        $done = ['frozen' => 0, 'cancelled' => 0, 'instructors' => 0];

        if ($old !== null) {
            // 1. Freeze.
            $freeze = $pdo->prepare(
                "INSERT INTO course_support (term_id, course_code, frozen_type, frozen_lecture_hours, frozen_coursework_hours)
                 VALUES (:term, :course, :type, :lecture, :coursework)
                 ON DUPLICATE KEY UPDATE frozen_type = VALUES(frozen_type),
                                         frozen_lecture_hours = VALUES(frozen_lecture_hours),
                                         frozen_coursework_hours = VALUES(frozen_coursework_hours)"
            );
            // The timetable's type per course (defaultType() of its session
            // types), the default a Coordinator's type overrides.
            $stmt = $pdo->prepare("SELECT DISTINCT course_code, session_type FROM timetable_sessions WHERE semester = :sem");
            $stmt->execute(['sem' => $old['semester']]);
            $sessionTypes = [];   // course code => ['lecture', 'lab', …]
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $sessionTypes[$r['course_code']][] = $r['session_type'];
            }

            foreach ($this->courses($old) as $c) {
                $freeze->execute([
                    'term'       => $old['id'],
                    'course'     => $c['code'],
                    'type'       => self::defaultType($sessionTypes[$c['code']] ?? []),
                    'lecture'    => $c['timetable_lecture_hours'],
                    'coursework' => $c['timetable_coursework_hours'],
                ]);
                $done['frozen']++;
            }

            // 2. Its pending requests.
            $cancel = $pdo->prepare(
                "UPDATE duty_requests
                 SET status = 'cancelled', decided_at = NOW(),
                     decision_note = 'The semester ended before it was decided.'
                 WHERE term_id = :term AND status = 'pending'"
            );
            $cancel->execute(['term' => $old['id']]);
            $done['cancelled'] = $cancel->rowCount();
        }

        // 3. The instructor mirror follows the new current term.
        $pdo->exec("DELETE FROM course_staff WHERE assignment_role = 'instructor'");
        $mirror = $pdo->prepare(
            "INSERT IGNORE INTO course_staff (course_code, staff_code, assignment_role)
             SELECT course_code, staff_code, 'instructor' FROM course_support_staff WHERE term_id = :term"
        );
        $mirror->execute(['term' => $new['id']]);
        $done['instructors'] = $mirror->rowCount();

        return $done;
    }

    // ------------------------------------------------------------------
    // Writes: pausing a member
    // ------------------------------------------------------------------

    /** Pauses $staff (no new allocations or duties). False if already paused. */
    public function pause(string $staff, ?string $reason, string $actor): bool
    {
        try {
            Database::getConnection()->prepare(
                "INSERT INTO allocation_pauses (staff_code, reason, paused_by) VALUES (:staff, :reason, :by)"
            )->execute(['staff' => $staff, 'reason' => $reason, 'by' => $actor]);
            return true;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {   // already has a pause row
                return false;
            }
            throw $e;
        }
    }

    /** Resumes $staff. False if they were not paused. */
    public function unpause(string $staff): bool
    {
        $stmt = Database::getConnection()->prepare("DELETE FROM allocation_pauses WHERE staff_code = :staff");
        $stmt->execute(['staff' => $staff]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Takes a member off every course and every duty from today on, logging
     * 'account deactivated' for each.
     * For StaffModel::deactivate(): it runs INSIDE that method's transaction
     * (hence the $pdo parameter and no transaction of its own), so the
     * deactivation and the release succeed or fail together.
     */
    public function releaseStaff(PDO $pdo, string $staff, string $actor): void
    {
        // The current term's courses only: past terms keep who was on them.
        // With no published term there is nothing current to release.
        $term = TermModel::current();
        if ($term !== null) {
            $stmt = $pdo->prepare("SELECT course_code FROM course_support_staff WHERE term_id = :term AND staff_code = :staff");
            $stmt->execute(['term' => $term['id'], 'staff' => $staff]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $course) {
                $snap = $this->courseSnapshot($pdo, $course, $term);
                $this->doUnassign($pdo, $snap, $staff, $actor, 'account deactivated');
            }
        }

        // And every duty from today on (Phase 3). Past duties keep them.
        (new DutyModel())->releaseFuture($pdo, $staff, $actor);
    }

    // ------------------------------------------------------------------
    // Helpers for the writes. Each one expects the caller's transaction.
    // ------------------------------------------------------------------

    /**
     * The term every write goes to: the current one. Throws (-> 409) if no
     * term is published, through the one shared guard.
     * @throws \DomainException
     */
    private function writableTerm(): array
    {
        $term = TermModel::current();
        TermModel::assertWritable($term);
        return $term;
    }

    /**
     * What "Copy settings from last time" would copy, per course: the
     * settings of the most recent EARLIER term (by start date, published or
     * archived, never a draft) in which the Coordinator set something for it.
     *   ['CS3302' => ['support_type' => 'tutorials', 'target_staff' => null, …,
     *                 'term_label' => 'Semester 1 2025/26'], …]
     * A course whose earlier rows hold only frozen values (nothing was set)
     * is left out: there is nothing to copy.
     */
    private function previousSettings(array $term): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT sup.course_code, sup." . implode(', sup.', self::SETTING_COLUMNS) . ",
                    t.academic_year, t.semester
             FROM course_support sup
             JOIN terms t ON t.id = sup.term_id
             WHERE t.start_date < :start AND t.status IN ('published', 'archived')
               AND (sup." . implode(' IS NOT NULL OR sup.', self::SETTING_COLUMNS) . " IS NOT NULL)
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

    /**
     * What the History entry needs to know about a course, copied at the
     * moment of the change: code, title, the lecturer, its type label in
     * $term right now ("Practicals", or "Not set"), and the term. Null if the
     * course does not exist.
     */
    private function courseSnapshot(PDO $pdo, string $course, array $term): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT c.code, c.title, l.code AS lecturer, l.name AS lecturer_name,
                    sup.support_type
             FROM courses c
             LEFT JOIN course_support sup ON sup.term_id = :term AND sup.course_code = c.code
             LEFT JOIN staff l ON l.code = (
                 SELECT MIN(cs.staff_code) FROM course_staff cs
                 WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer')
             WHERE c.code = :course"
        );
        $stmt->execute(['term' => $term['id'], 'course' => $course]);
        $snap = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($snap === false) {
            return null;
        }

        // The saved type, else the timetable's default, the same as courses().
        $type = $snap['support_type'];
        if ($type === null) {
            $types = $pdo->prepare(
                "SELECT DISTINCT session_type FROM timetable_sessions WHERE course_code = :course AND semester = :sem"
            );
            $types->execute(['course' => $course, 'sem' => $term['semester']]);
            $type = self::defaultType($types->fetchAll(PDO::FETCH_COLUMN));
        }
        $snap['type_label'] = self::typeLabel($type);
        $snap['term_id']    = $term['id'];
        $snap['term_label'] = $term['label'];
        return $snap;
    }

    /**
     * Adds the allocation, the matching course_staff instructor row, and the
     * History entry. Throws PDOException if they are already on the course
     * (primary key), which makes the caller roll everything back.
     */
    private function doAssign(PDO $pdo, array $snap, string $staff, string $actor): void
    {
        $pdo->prepare(
            "INSERT INTO course_support_staff (term_id, course_code, staff_code, assigned_by) VALUES (:term, :course, :staff, :by)"
        )->execute(['term' => $snap['term_id'], 'course' => $snap['code'], 'staff' => $staff, 'by' => $actor]);

        // IGNORE: if they are this course's lecturer, that row stays as it is.
        $pdo->prepare(
            "INSERT IGNORE INTO course_staff (course_code, staff_code, assignment_role)
             VALUES (:course, :staff, 'instructor')"
        )->execute(['course' => $snap['code'], 'staff' => $staff]);

        $this->logCourseEvent($snap, $staff, 'added', null, $actor);
        WorkloadNotifier::queue($staff, 'Course allocation',
            'Added to ' . $snap['code'] . ' ' . $snap['title'] . ' (' . $snap['type_label'] . ') for this semester', 'success');
    }

    /**
     * Removes the allocation and their course_staff instructor row, and
     * writes the History entry. Returns false (and changes nothing) if they
     * were not on the course.
     */
    private function doUnassign(PDO $pdo, array $snap, string $staff, string $actor, string $note): bool
    {
        $del = $pdo->prepare("DELETE FROM course_support_staff WHERE term_id = :term AND course_code = :course AND staff_code = :staff");
        $del->execute(['term' => $snap['term_id'], 'course' => $snap['code'], 'staff' => $staff]);
        if ($del->rowCount() === 0) {
            return false;
        }

        // Only the 'instructor' row: if they are also the lecturer, keep that.
        $pdo->prepare(
            "DELETE FROM course_staff
             WHERE course_code = :course AND staff_code = :staff AND assignment_role = 'instructor'"
        )->execute(['course' => $snap['code'], 'staff' => $staff]);

        $this->logCourseEvent($snap, $staff, 'removed', $note === '' ? null : $note, $actor);
        WorkloadNotifier::queue($staff, 'Course allocation',
            'Removed from ' . $snap['code'] . ' ' . $snap['title'] . ($note === '' ? '' : ' — ' . $note), 'warning');
        return true;
    }

    /** One kind = 'course' History row, with the course and lecturer copied in. */
    private function logCourseEvent(array $snap, string $staff, string $how, ?string $note, string $actor): void
    {
        (new AllocationLogModel())->record([
            'term_id'       => $snap['term_id'],
            'term_label'    => $snap['term_label'],
            'kind'          => 'course',
            'event_date'    => date('Y-m-d'),   // PHP and MySQL share a timezone (Database::init)
            'staff_code'    => $staff,
            'how'           => $how,
            'note'          => $note,
            'course_code'   => $snap['code'],
            'course_name'   => $snap['title'],
            'lecturer_code' => $snap['lecturer'],
            'lecturer_name' => $snap['lecturer_name'],
            'title'         => $snap['type_label'],
            'actor_code'    => $actor,
        ]);
    }
}
