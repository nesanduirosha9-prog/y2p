-- 041_course_support_staff.sql — who supports each course in the Workload
-- matrix. The matrix has one row per course that has timetable sessions
-- (seed 016); its session type and weekly hours come from those sessions:
--
--   CS1101 Lab 3 h · CS1102 Lecture 2 h · CS1103 Tutorial 1 h ·
--   CS2201 Lab 2 h · CS2202 Lab 1 h · CS2203 Tutorial 2 h ·
--   IS1101 Lecture 1 h · IS1103 Lab 3 h
--
-- (CS2201's seeded timetable, seed 016, has both a lab and a tutorial
-- session. Keeping a course to one type is the officer's timetable form's
-- job (Part 2 handover); the matrix just shows the first by priority, Lab.)
--
-- The demo is deliberately uneven, to have something to show:
--   - four rows are full (CS1101 4/4, CS1102 2/2, CS2202 4/4, IS1103 4/4)
--     and four are short (CS1103 1/4, CS2201 3/5, CS2203 2/4, IS1101 1/2),
--     so "Suggest allocation" has gaps to fill;
--   - loads (hours/week): MKA 7, TMF 6, MAB 5, MAD/MEQ/MKO 4, AMD/MEM/MYB 3,
--     MNA/MYD 2, MAT 1, TSS 0; median 3 h. MKA, TMF and MAB are at or above
--     1.5 x median (overloaded) and TSS and MAT at or below 0.6 x median
--     (under-used), so it also has load to even out.
-- A Coordinator (MKA) is junior staff too, so they can be allocated.
--
-- The last two statements make course_staff's instructor rows match the
-- matrix exactly (decision D2: the matrix is where instructors are decided,
-- and the timetable and course pages read them from course_staff):
--   1. delete every 'instructor' row (lecturer rows are never touched),
--   2. give everyone in this table an 'instructor' row for their course.
-- Without step 1, an instructor added by clicking in the app would survive a
-- plain `--seed`, because seed 004 only INSERT IGNOREs and never deletes.
-- Courses with no timetable sessions are not in the matrix, so step 1 also
-- clears the instructors seed 004 gave them. INSERT IGNORE skips a person who
-- is also the course's lecturer (same key). course_staff belongs to Part 2's
-- pages, so Part 2 knows this seed sets its instructor rows.
--
-- The JOIN on staff skips any code that does not exist instead of failing
-- the whole seed. Re-runnable: deletes every allocation and every instructor
-- row first.
DELETE FROM course_support_staff;

INSERT INTO course_support_staff (course_code, staff_code, note, assigned_by)
SELECT v.course, v.staff, v.note, 'MKA'
FROM (
              SELECT 'CS1101' AS course, 'MKA' AS staff, 'Lab Lead' AS note
    UNION ALL SELECT 'CS1101', 'TMF', NULL
    UNION ALL SELECT 'CS1101', 'MEM', NULL
    UNION ALL SELECT 'CS1101', 'MAB', NULL
    UNION ALL SELECT 'CS1102', 'MNA', NULL
    UNION ALL SELECT 'CS1102', 'MEQ', NULL
    UNION ALL SELECT 'CS1103', 'MYD', NULL
    UNION ALL SELECT 'CS2201', 'MAB', 'Lab Lead'
    UNION ALL SELECT 'CS2201', 'MKO', NULL
    UNION ALL SELECT 'CS2201', 'AMD', NULL
    UNION ALL SELECT 'CS2202', 'MYD', NULL
    UNION ALL SELECT 'CS2202', 'AMD', NULL
    UNION ALL SELECT 'CS2202', 'MAT', NULL
    UNION ALL SELECT 'CS2202', 'MKA', NULL
    UNION ALL SELECT 'CS2203', 'MKO', NULL
    UNION ALL SELECT 'CS2203', 'MEQ', NULL
    UNION ALL SELECT 'IS1101', 'MAD', NULL
    UNION ALL SELECT 'IS1103', 'MYB', NULL
    UNION ALL SELECT 'IS1103', 'TMF', NULL
    UNION ALL SELECT 'IS1103', 'MAD', NULL
    UNION ALL SELECT 'IS1103', 'MKA', NULL
) AS v
JOIN staff s ON s.code = v.staff;

-- Instructor rows are set from the matrix (D2): clear them, then rebuild.
DELETE FROM course_staff WHERE assignment_role = 'instructor';

INSERT IGNORE INTO course_staff (course_code, staff_code, assignment_role)
SELECT course_code, staff_code, 'instructor'
FROM course_support_staff;
