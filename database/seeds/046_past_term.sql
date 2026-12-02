-- 046_past_term.sql — the ARCHIVED term's Workload: Semester 2 2024/25
-- (seed 030, from 2025-11-17; its calendar is seed 043). It gives the term
-- picker a past term to show, and "Copy settings from last time" something
-- to copy. It has the same courses as now: the catalogue (seed 003) is the
-- Semester 2 time table, and the time table is taken to be the same as then.
--
-- It looks as if that term was archived the normal way (TermModel::publish()
-- -> TermWorkload::onTermPublished()):
--   course_support   a row for EVERY semester-2 course, its frozen_* columns
--                    filled with what the timetable gave then (computed below
--                    the way onTermPublished() does), plus the Coordinator's
--                    settings as they were set then on the demo's courses.
--                    An archived term reads setting ?? frozen_* and never
--                    the timetable.
--   course_support_staff  who was on each course (other people than now)
--   duty_requests / duties / duty_assignments  three duties of Dec 2025 -
--                    Jan 2026, one of them from an approved request
--   allocation_log   that term's History, with term_label 'Semester 2 2024/25'
-- course_staff is NOT touched: its instructor rows mirror the current term
-- only (seed 041).
--
-- Differences from now, on purpose:
--   course   set THEN                                    so it showed
--   SCS2315  coursework 3 h/wk (now 2)                   Practicals, 2 lec, 3 cw
--   SCS2313  Tutorials, coursework 2 h/wk (now Not set)  Tutorials, 2 lec, 2 cw
--   IS2201   Practicals, coursework 2 h/wk (now Not set) Practicals, 2 lec, 2 cw
--   students a little lower everywhere
-- So "Copy settings from last time" on SCS2313 brings back Tutorials and 2 h,
-- and on SCS2315 brings back 3 h. SCS1312, IS1208, ... had only students set:
-- copying them copies the students, and the type keeps following the NEW
-- timetable, because only what was SET is copied, never frozen_*.
--
-- Titles differ from the current term's seeded requests and duties, so the
-- tests that look a request up by its title still find exactly one.
--
-- Runs AFTER 040-045, which delete their tables (every term) first; it only
-- inserts. The DELETEs below just make this file safe to run on its own.
SET @past  = (SELECT id FROM terms WHERE academic_year = '2024/25' AND semester = 2);
SET @label = 'Semester 2 2024/25';

DELETE FROM allocation_log       WHERE term_id = @past;
DELETE FROM duties               WHERE term_id = @past;
DELETE FROM duty_requests        WHERE term_id = @past;
DELETE FROM course_support_staff WHERE term_id = @past;
DELETE FROM course_support       WHERE term_id = @past;

-- 1a. Every semester-2 course, frozen as onTermPublished() freezes it: the
--     type its sessions suggest (a lab or practical -> practicals, else a
--     tutorial -> tutorials, else none), its lecture hours a week, and its
--     lab + practical + tutorial hours a week. DISTINCT first: a practical
--     in three labs at once counts once.
INSERT INTO course_support (term_id, course_code, frozen_type, frozen_lecture_hours, frozen_coursework_hours)
SELECT @past, c.code,
       CASE WHEN SUM(t.session_type IN ('lab', 'practical')) > 0 THEN 'practicals'
            WHEN SUM(t.session_type = 'tutorial') > 0            THEN 'tutorials'
            ELSE NULL END,
       COALESCE(SUM(CASE WHEN t.session_type = 'lecture'  THEN t.duration_hours END), 0),
       COALESCE(SUM(CASE WHEN t.session_type <> 'lecture' THEN t.duration_hours END), 0)
FROM courses c
LEFT JOIN (SELECT DISTINCT course_code, session_type, day_of_week, start_hour, duration_hours
           FROM timetable_sessions WHERE semester = 2) t ON t.course_code = c.code
WHERE c.semester = 2
GROUP BY c.code;

-- 1b. The settings as set then (NULL = it followed the timetable).
UPDATE course_support cs
JOIN (
              SELECT 'SCS1312' AS course, NULL AS type, NULL AS target, NULL AS lec, NULL AS cw, 225 AS students, NULL AS tal, NULL AS share
    UNION ALL SELECT 'IS1213',  'coord_lecture',      2,    NULL, NULL, 105, 'TSS', 0.30
    UNION ALL SELECT 'IS1208',  NULL,                 NULL, NULL, NULL, 105, NULL,  NULL
    UNION ALL SELECT 'SCS2315', NULL,                 NULL, NULL, 3.0,  215, NULL,  NULL
    UNION ALL SELECT 'IS1214',  NULL,                 NULL, NULL, NULL, 105, NULL,  NULL
    UNION ALL SELECT 'SCS2312', NULL,                 NULL, NULL, NULL, 215, NULL,  NULL
    UNION ALL SELECT 'SCS3314', 'assignment_marking', NULL, NULL, NULL, 195, NULL,  NULL
    UNION ALL SELECT 'SCS2313', 'tutorials',          NULL, NULL, 2.0,  215, NULL,  NULL
    UNION ALL SELECT 'SCS3315', NULL,                 NULL, NULL, NULL, 190, NULL,  NULL
    UNION ALL SELECT 'IS4101',  'coord_projects',     NULL, 4.0,  NULL,  20, NULL,  NULL
    UNION ALL SELECT 'IS1209',  'assignment_marking', 2,    NULL, NULL, 100, NULL,  NULL
    UNION ALL SELECT 'IS1210',  NULL,                 NULL, NULL, NULL, 100, NULL,  NULL
    UNION ALL SELECT 'IS2201',  'practicals',         NULL, NULL, 2.0,  100, NULL,  NULL
    UNION ALL SELECT 'IS3217',  NULL,                 NULL, NULL, NULL,  95, NULL,  NULL
) AS v ON v.course = cs.course_code
SET cs.support_type = v.type, cs.target_staff = v.target, cs.lecture_hours = v.lec,
    cs.coursework_hours = v.cw, cs.students = v.students, cs.tal_code = v.tal, cs.tal_share = v.share,
    cs.set_by = 'MKA', cs.set_at = '2025-11-10 10:00:00'
WHERE cs.term_id = @past;

-- 2. Who was on each course at the end of that term. Nobody on the courses
--    that were Not set. MAD was also on SCS2312 at first, but was removed on
--    2025-12-08 (see the log below).
INSERT INTO course_support_staff (term_id, course_code, staff_code, note, assigned_by, assigned_at)
SELECT @past, v.course, v.staff, v.note, 'MKA', '2025-11-17 09:00:00'
FROM (
              SELECT 'SCS1312' AS course, 'MAB' AS staff, 'Lab Lead' AS note
    UNION ALL SELECT 'SCS1312', 'TMF', NULL
    UNION ALL SELECT 'SCS1312', 'MYB', NULL
    UNION ALL SELECT 'IS1213',  'MNA', NULL
    UNION ALL SELECT 'IS1213',  'MEQ', NULL
    UNION ALL SELECT 'IS1208',  'MYD', NULL
    UNION ALL SELECT 'IS1208',  'MAT', NULL
    UNION ALL SELECT 'SCS2315', 'MKO', 'Lab Lead'
    UNION ALL SELECT 'SCS2315', 'MEQ', NULL
    UNION ALL SELECT 'SCS2315', 'AMD', NULL
    UNION ALL SELECT 'IS1214',  'MEM', NULL
    UNION ALL SELECT 'IS1214',  'MAT', NULL
    UNION ALL SELECT 'IS1214',  'MKA', NULL
    UNION ALL SELECT 'SCS2312', 'MKO', NULL
    UNION ALL SELECT 'SCS2313', 'MYB', NULL
    UNION ALL SELECT 'SCS2313', 'MNA', NULL
    UNION ALL SELECT 'IS1209',  'MAD', NULL
    UNION ALL SELECT 'IS1210',  'TMF', NULL
    UNION ALL SELECT 'IS1210',  'MKA', NULL
    UNION ALL SELECT 'IS1210',  'MYD', NULL
    UNION ALL SELECT 'IS2201',  'MEM', NULL
    UNION ALL SELECT 'IS2201',  'AMD', NULL
) AS v
JOIN staff s ON s.code = v.staff;

-- 3. One approved request (from DAD, naming AMD) and the three duties of
--    December 2025 / January 2026: teaching days (not the 4 Dec Poya, not the
--    Christmas vacation 22-28 Dec). Times follow the teaching day (8-17,
--    never through 12-1).
SET @pr = UUID(), @p1 = UUID(), @p2 = UUID(), @p3 = UUID();

INSERT INTO duty_requests
    (id, term_id, requester_code, sent_by_code, course_code, category, title, room_code, start_hour, duration_hours, headcount,
     status, decided_by, decided_at, created_at) VALUES
    (@pr, @past, 'DAD', 'DAD', 'SCS2315', 'assessment', 'Electronics Mid-semester Lab Test', 'LABA', 10, 2, 3,
     'approved', 'MKA', '2025-12-03 11:00:00', '2025-12-01 09:30:00');
INSERT INTO duty_request_dates (request_id, duty_date) VALUES (@pr, '2025-12-10');
INSERT INTO duty_request_staff (request_id, staff_code) VALUES (@pr, 'AMD');

INSERT INTO duties (id, term_id, request_id, requester_code, course_code, title, room_code, duty_date, start_hour, duration_hours, headcount, created_by, created_at) VALUES
    (@p1, @past, @pr,  'DAD', 'SCS2315', 'Electronics Mid-semester Lab Test', 'LABA', '2025-12-10', 10, 2, 3, 'MKA', '2025-12-03 11:00:00'),
    (@p2, @past, NULL, 'PJO', 'IS1210',  'Database Practical Test',           'LABB', '2025-12-18', 13, 2, 2, 'MKA', '2025-12-12 09:00:00'),
    (@p3, @past, NULL, 'DLW', 'SCS1309', 'SQL Lab Viva',                      'LABC', '2026-01-09', 9,  1, 2, 'MKA', '2026-01-05 09:00:00');

INSERT INTO duty_assignments (duty_id, staff_code, how, note, assigned_by, assigned_at) VALUES
    (@p1, 'AMD', 'requested', 'named by DAD',                'MKA', '2025-12-03 11:00:00'),
    (@p1, 'MKO', 'auto',      NULL,                          'MKA', '2025-12-03 11:00:00'),
    (@p1, 'MEQ', 'auto',      NULL,                          'MKA', '2025-12-03 11:00:00'),
    (@p2, 'TMF', 'auto',      NULL,                          'MKA', '2025-12-12 09:00:00'),
    (@p2, 'MYD', 'cover',     'covering MKA (Annual leave)', 'MKA', '2025-12-16 08:30:00'),
    (@p3, 'MEM', 'manual',    'added by hand',               'MKA', '2026-01-05 09:00:00'),
    (@p3, 'MAT', 'auto',      NULL,                          'MKA', '2026-01-05 09:00:00');

-- 4. That term's History, the same snapshots the application writes.
--    a. The term-start allocations: everyone in step 2, plus MAD on SCS2312.
--       The title is the type label of the effective type then.
INSERT INTO allocation_log (id, occurred_at, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, actor_code)
SELECT UUID(), '2025-11-17 09:00:00', @past, @label, 'course', '2025-11-17', a.staff_code, 'allocated', 'semester start',
       c.code, c.title, l.code, l.name,
       CASE COALESCE(sup.support_type, sup.frozen_type)
           WHEN 'practicals'         THEN 'Practicals'
           WHEN 'tutorials'          THEN 'Tutorials'
           WHEN 'assignment_marking' THEN 'Assignment Marking'
           WHEN 'coord_lecture'      THEN 'Coordination (Lecture)'
           WHEN 'coord_projects'     THEN 'Coordination (Projects)'
           ELSE 'Not set'
       END,
       'MKA'
FROM (SELECT course_code, staff_code FROM course_support_staff WHERE term_id = @past
      UNION ALL SELECT 'SCS2312', 'MAD') AS a
JOIN courses c ON c.code = a.course_code
LEFT JOIN course_support sup ON sup.term_id = @past AND sup.course_code = c.code
LEFT JOIN staff l ON l.code = (SELECT cs.staff_code FROM course_staff cs
                               WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer'
                               ORDER BY cs.is_lead DESC, cs.staff_code LIMIT 1)
JOIN staff s ON s.code = a.staff_code;

--    b. MAD taken off SCS2312 three weeks in.
INSERT INTO allocation_log (id, occurred_at, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, actor_code)
SELECT UUID(), '2025-12-08 10:15:00', @past, @label, 'course', '2025-12-08', 'MAD', 'removed', 'too many tasks this term',
       c.code, c.title, l.code, l.name, 'Tutorials', 'MKA'
FROM courses c
LEFT JOIN staff l ON l.code = (SELECT cs.staff_code FROM course_staff cs
                               WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer'
                               ORDER BY cs.is_lead DESC, cs.staff_code LIMIT 1)
WHERE c.code = 'SCS2312';

--    c. One row per person on each of that term's duties (event_date = the duty's date).
INSERT INTO allocation_log (id, occurred_at, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title,
                            start_hour, duration_hours, duty_id, actor_code)
SELECT UUID(), da.assigned_at, @past, @label, 'duty', d.duty_date, da.staff_code, da.how, da.note,
       c.code, c.title, l.code, l.name, d.title,
       d.start_hour, d.duration_hours, d.id, da.assigned_by
FROM duty_assignments da
JOIN duties d  ON d.id = da.duty_id
JOIN courses c ON c.code = d.course_code
LEFT JOIN staff l ON l.code = d.requester_code
WHERE d.term_id = @past;
