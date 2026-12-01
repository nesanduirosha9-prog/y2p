-- 041_course_support_staff.sql — who supports each course in the Workload
-- matrix (the spreadsheet's Instructor 1..8 columns). Every semester-2
-- course is a row; its type and hours are seed 040's settings, else the
-- timetable (seed 005). What each person on a row earns for the semester
-- (WorkloadRules::hoursFor()):
--
--   SCS1312 Practicals 4 h/wk -> 60 h · IS1213 Coordination (Lecture) 2 h -> 30 h
--   IS1208 Tutorials 2 h -> 60 h      · SCS2315 Practicals 2 h (set) -> 30 h
--   IS1214 Practicals 2 h -> 30 h     · SCS2312 Tutorials 2 h -> 60 h
--   IS1209 Assignment Marking 110 students -> 7 h · IS1210 Practicals 2 h -> 30 h
--   plus TSS, IS1213's TAL lecturer at 0.3: 27 h
--
-- The demo is deliberately uneven, to have something to show:
--   - three rows are full (SCS1312 4/4, IS1213 2/2, IS1210 4/4) and five
--     are short (IS1208 1/4, SCS2315 3/5, IS1214 3/4, SCS2312 2/4, IS1209
--     1/2), so "Suggest allocation" has gaps to fill; the other courses
--     have nobody yet;
--   - semester loads: MKA 120, TMF/MAB/MEQ/MKO 90, MEM/MYD/AMD 60, MAD 37,
--     MNA/MAT/MYB 30, TSS 27; median 60 h. MKA, TMF, MAB, MEQ and MKO are
--     at or above 1.5 x median (overloaded) and MNA, MAT, MYB and TSS at or
--     below 0.6 x median (under-used), so there is load to even out.
--   - nobody is on two sessions at the same time: SCS1312 is Monday 8-12,
--     SCS2315 all of Wednesday, SCS2312 Monday 10-12, IS1208 Wednesday 1-3,
--     IS1214 Thursday 8-10, IS1210 Friday 1-3 (IS1213 is Coordination
--     (Lecture): it attends no session).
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

-- Every row belongs to the CURRENT term, Semester 2 2025/26 (seed 030); the
-- archived 2024/25 term's rows are in seed 046.
SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);

INSERT INTO course_support_staff (term_id, course_code, staff_code, note, assigned_by)
SELECT @term, v.course, v.staff, v.note, 'MKA'
FROM (
              SELECT 'SCS1312' AS course, 'MKA' AS staff, 'Lab Lead' AS note
    UNION ALL SELECT 'SCS1312', 'TMF', NULL
    UNION ALL SELECT 'SCS1312', 'MEM', NULL
    UNION ALL SELECT 'SCS1312', 'MAB', NULL
    UNION ALL SELECT 'IS1213',  'MNA', NULL
    UNION ALL SELECT 'IS1213',  'MEQ', NULL
    UNION ALL SELECT 'IS1208',  'MYD', NULL
    UNION ALL SELECT 'SCS2315', 'MAB', 'Lab Lead'
    UNION ALL SELECT 'SCS2315', 'MKO', NULL
    UNION ALL SELECT 'SCS2315', 'AMD', NULL
    UNION ALL SELECT 'IS1214',  'AMD', NULL
    UNION ALL SELECT 'IS1214',  'MAT', NULL
    UNION ALL SELECT 'IS1214',  'MKA', NULL
    UNION ALL SELECT 'SCS2312', 'MKO', NULL
    UNION ALL SELECT 'SCS2312', 'MEQ', NULL
    UNION ALL SELECT 'IS1209',  'MAD', NULL
    UNION ALL SELECT 'IS1210',  'MYB', NULL
    UNION ALL SELECT 'IS1210',  'TMF', NULL
    UNION ALL SELECT 'IS1210',  'MAD', NULL
    UNION ALL SELECT 'IS1210',  'MKA', NULL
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
