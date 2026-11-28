-- 041_course_support_staff.sql — who supports each course in the Workload
-- matrix (the spreadsheet's Instructor 1..8 columns). Every semester-1
-- course is a row; its type and hours are seed 040's settings, else the
-- timetable (seed 016). What each person on a row earns for the semester
-- (CourseWorkloadModel::hoursFor()):
--
--   CS1101 Practicals 3 h/wk -> 45 h · CS1102 Coordination (Lecture) 2 h -> 30 h
--   CS1103 Tutorials 1 h -> 30 h     · CS2201 Practicals 2 h -> 30 h
--   CS2202 Practicals 1 h -> 15 h    · CS2203 Tutorials 2 h -> 60 h
--   IS1101 Assignment Marking 110 students -> 7 h · IS1103 Practicals 3 h -> 45 h
--   plus TSS, CS1102's TAL lecturer at 0.3: 27 h
--
-- The demo is deliberately uneven, to have something to show:
--   - four rows are full (CS1101 4/4, CS1102 2/2, CS2202 4/4, IS1103 4/4)
--     and four are short (CS1103 1/4, CS2201 3/5, CS2203 2/4, IS1101 1/2),
--     so "Suggest allocation" has gaps to fill; the courses with no
--     timetable sessions have nobody yet;
--   - semester loads: MKA 105, TMF/MEQ/MKO 90, MAB 75, MAD 52,
--     MEM/MYD/AMD/MYB 45, MNA 30, TSS 27, MAT 15; median 45 h. MKA, TMF,
--     MEQ, MKO and MAB are at or above 1.5 x median (overloaded) and MAT
--     and TSS at or below 0.6 x median (under-used), so there is load to
--     even out.
-- A Coordinator (MKA) is junior staff too, so they can be allocated.
--
-- The last two statements make course_staff's instructor rows match the
-- matrix exactly (decision D2: the matrix is where instructors are decided,
-- and the timetable and course pages read them from course_staff):
--   1. delete every 'instructor' row (lecturer rows are never touched),
--   2. give everyone in this table an 'instructor' row for their course.
-- Without step 1, an instructor added by clicking in the app would survive a
-- plain `--seed`, because seed 004 only INSERT IGNOREs and never deletes.
-- Step 1 also clears the instructors seed 004 gave to courses nobody is
-- allocated to here, so they show as empty rows. INSERT IGNORE skips a person who
-- is also the course's lecturer (same key). course_staff belongs to Part 2's
-- pages, so Part 2 knows this seed sets its instructor rows.
--
-- The JOIN on staff skips any code that does not exist instead of failing
-- the whole seed. Re-runnable: deletes every allocation and every instructor
-- row first.
DELETE FROM course_support_staff;

-- Every row belongs to the CURRENT term, Semester 1 2026/27 (seed 030); the
-- archived 2025/26 term's rows are in seed 046.
SET @term = (SELECT id FROM terms WHERE academic_year = '2026/27' AND semester = 1);

INSERT INTO course_support_staff (term_id, course_code, staff_code, note, assigned_by)
SELECT @term, v.course, v.staff, v.note, 'MKA'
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

-- Instructor rows are set from the matrix (D2): clear them, then rebuild from
-- the CURRENT term only. course_staff has no term, so it mirrors the current
-- term's allocations, never a past term's.
DELETE FROM course_staff WHERE assignment_role = 'instructor';

INSERT IGNORE INTO course_staff (course_code, staff_code, assignment_role)
SELECT course_code, staff_code, 'instructor'
FROM course_support_staff
WHERE term_id = @term;
