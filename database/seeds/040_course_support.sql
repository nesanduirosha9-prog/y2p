-- 040_course_support.sql — the Coordinator's settings per course: the parts
-- of the department's workload spreadsheet that are not the instructors.
--
-- A course only has a row when something differs from its default, and a
-- NULL column means "use the default" (see migration 040):
--   type and weekly hours  default to the course's timetable sessions
--   target                 defaults to WorkloadRules::DEFAULT_TARGET (4)
--   students, TAL          default to none
--
-- Every semester-2 course (seed 003: the real Semester 2 time table) is a
-- row of the matrix. The demo's rows (h/wk = hours per week, from seed 005's
-- timetable unless set here); the other courses have no row:
--
--   course   type                      from       weekly hours                students
--   SCS1312  Practicals                timetable  coursework 4 (2 groups x 2) 230
--   IS1213   Coordination (Lecture)    SET        lecture 2                   110   TAL: TSS, 0.3
--   IS1208   Tutorials                 timetable  coursework 2                110
--   SCS2315  Practicals                timetable  coursework SET to 2 (of 8)  220   target 5
--   IS1214   Practicals                timetable  coursework 2                110
--   SCS2312  Tutorials                 timetable  coursework 2                220
--   SCS3314  Assignment Marking        SET        -                           200
--   SCS2313  Not set                   -          -                           220
--   SCS3315  Not set                   -          -                           200
--   IS4101   Coordination (Projects)   SET        lecture SET to 4             25
--   IS1209   Assignment Marking        SET        -                           110   target 2
--   IS1210   Practicals                timetable  coursework 2                110
--   IS2201   Not set                   -          -                           105
--   IS3217   Not set                   -          -                           100
--
-- Why these:
--   - IS1213 and IS1209 have only lectures on the timetable, so the type
--     cannot be guessed and is set by hand (and they need only 2 people).
--   - SCS2315's four Wednesday practicals are 8 h a week; each instructor
--     takes one of them, so coursework is set to 2. Shows that a saved value
--     beats the timetable.
--   - IS4101 is the final-year project: its 4 h/wk is typed in, like the
--     spreadsheet's project rows (its timetable has a 2 h tutorial).
--   - IS1213's TAL is the spreadsheet's own example: 0.3 of 2 lecture hours
--     a week = 15 x 3 x 2 x 0.3 = 27 hours for the semester.
--   - Lecture-only courses stay "Not set" so the page has something to flag.
-- Students are not printed on the time table: assumed.
--
-- Re-runnable: deletes every row first (every term's; seed 046 runs after
-- this and puts the archived term's rows back).
DELETE FROM course_support;

-- Every row belongs to the CURRENT term, Semester 2 2025/26 (seed 030); the
-- archived 2024/25 term's rows are in seed 046.
SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);

INSERT INTO course_support
    (term_id, course_code, support_type, target_staff, lecture_hours, coursework_hours, students, tal_code, tal_share, set_by)
VALUES
    (@term, 'SCS1312', NULL,                 NULL, NULL, NULL, 230, NULL,  NULL, 'MKA'),
    (@term, 'IS1213',  'coord_lecture',      2,    NULL, NULL, 110, 'TSS', 0.30, 'MKA'),
    (@term, 'IS1208',  NULL,                 NULL, NULL, NULL, 110, NULL,  NULL, 'MKA'),
    (@term, 'SCS2315', NULL,                 5,    NULL, 2.0,  220, NULL,  NULL, 'MKA'),
    (@term, 'IS1214',  NULL,                 NULL, NULL, NULL, 110, NULL,  NULL, 'MKA'),
    (@term, 'SCS2312', NULL,                 NULL, NULL, NULL, 220, NULL,  NULL, 'MKA'),
    (@term, 'SCS3314', 'assignment_marking', NULL, NULL, NULL, 200, NULL,  NULL, 'MKA'),
    (@term, 'SCS2313', NULL,                 NULL, NULL, NULL, 220, NULL,  NULL, 'MKA'),
    (@term, 'SCS3315', NULL,                 NULL, NULL, NULL, 200, NULL,  NULL, 'MKA'),
    (@term, 'IS4101',  'coord_projects',     NULL, 4.0,  NULL,  25, NULL,  NULL, 'MKA'),
    (@term, 'IS1209',  'assignment_marking', 2,    NULL, NULL, 110, NULL,  NULL, 'MKA'),
    (@term, 'IS1210',  NULL,                 NULL, NULL, NULL, 110, NULL,  NULL, 'MKA'),
    (@term, 'IS2201',  NULL,                 NULL, NULL, NULL, 105, NULL,  NULL, 'MKA'),
    (@term, 'IS3217',  NULL,                 NULL, NULL, NULL, 100, NULL,  NULL, 'MKA');
