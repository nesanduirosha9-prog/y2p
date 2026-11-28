-- 040_course_support.sql — the Coordinator's settings per course: the parts
-- of the department's workload spreadsheet that are not the instructors.
--
-- A course only has a row when something differs from its default, and a
-- NULL column means "use the default" (see migration 040):
--   type and weekly hours  default to the course's timetable sessions
--   target                 defaults to CourseWorkloadModel::DEFAULT_TARGET (4)
--   students, TAL          default to none
--
-- Every semester-1 course is a row of the matrix. What the demo shows
-- (h/wk = hours per week, from seed 016's timetable unless set here):
--
--   course  type                      from     weekly hours           students
--   CS1101  Practicals                timetable coursework 3 (lab)   230
--   CS1102  Coordination (Lecture)    SET      lecture 2              230   TAL: TSS, 0.3
--   CS1103  Tutorials                 timetable coursework 1         230
--   CS2201  Practicals                timetable coursework SET to 2  220   target 5
--   CS2202  Practicals                timetable coursework 1         220
--   CS2203  Tutorials                 timetable coursework 2         220
--   CS3301  Assignment Marking        SET      -                     200
--   CS3302  Not set                   -        -                     200
--   CS3303  Not set                   -        -                     200
--   CS4401  Coordination (Projects)   SET      lecture SET to 4       50
--   IS1101  Assignment Marking        SET      -                     110   target 2
--   IS1103  Practicals                timetable coursework 3         110
--   IS2201  Not set                   -        -                     105
--   IS3301  Not set                   -        -                     100
--   IS4401  Coordination (Projects)   SET      lecture SET to 4       25
--
-- Why these:
--   - CS1102 and IS1101 have only lectures on the timetable, so the type
--     cannot be guessed and is set by hand (and they need only 2 people).
--   - CS2201's timetable has a 2 h lab and a 1 h tutorial; the Coordinator
--     counts only the lab, so coursework is set to 2 instead of the 3 the
--     timetable gives. Shows that a saved value beats the timetable.
--   - CS4401 / IS4401 are final-year projects with no sessions yet: their
--     4 h/wk is typed in, like the spreadsheet's project rows.
--   - CS1102's TAL is the spreadsheet's own example: 0.3 of 2 lecture hours
--     a week = 15 x 3 x 2 x 0.3 = 27 hours for the semester.
--   - Four courses stay "Not set" so the page has something to flag.
--
-- Re-runnable: deletes every row first (every term's; seed 046 runs after
-- this and puts the archived term's rows back).
DELETE FROM course_support;

-- Every row belongs to the CURRENT term, Semester 1 2026/27 (seed 030); the
-- archived 2025/26 term's rows are in seed 046.
SET @term = (SELECT id FROM terms WHERE academic_year = '2026/27' AND semester = 1);

INSERT INTO course_support
    (term_id, course_code, support_type, target_staff, lecture_hours, coursework_hours, students, tal_code, tal_share, set_by)
VALUES
    (@term, 'CS1101', NULL,                 NULL, NULL, NULL, 230, NULL,  NULL, 'MKA'),
    (@term, 'CS1102', 'coord_lecture',      2,    NULL, NULL, 230, 'TSS', 0.30, 'MKA'),
    (@term, 'CS1103', NULL,                 NULL, NULL, NULL, 230, NULL,  NULL, 'MKA'),
    (@term, 'CS2201', NULL,                 5,    NULL, 2.0,  220, NULL,  NULL, 'MKA'),
    (@term, 'CS2202', NULL,                 NULL, NULL, NULL, 220, NULL,  NULL, 'MKA'),
    (@term, 'CS2203', NULL,                 NULL, NULL, NULL, 220, NULL,  NULL, 'MKA'),
    (@term, 'CS3301', 'assignment_marking', NULL, NULL, NULL, 200, NULL,  NULL, 'MKA'),
    (@term, 'CS3302', NULL,                 NULL, NULL, NULL, 200, NULL,  NULL, 'MKA'),
    (@term, 'CS3303', NULL,                 NULL, NULL, NULL, 200, NULL,  NULL, 'MKA'),
    (@term, 'CS4401', 'coord_projects',     NULL, 4.0,  NULL,  50, NULL,  NULL, 'MKA'),
    (@term, 'IS1101', 'assignment_marking', 2,    NULL, NULL, 110, NULL,  NULL, 'MKA'),
    (@term, 'IS1103', NULL,                 NULL, NULL, NULL, 110, NULL,  NULL, 'MKA'),
    (@term, 'IS2201', NULL,                 NULL, NULL, NULL, 105, NULL,  NULL, 'MKA'),
    (@term, 'IS3301', NULL,                 NULL, NULL, NULL, 100, NULL,  NULL, 'MKA'),
    (@term, 'IS4401', 'coord_projects',     NULL, 4.0,  NULL,  25, NULL,  NULL, 'MKA');
