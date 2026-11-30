-- 046_past_term.sql — the ARCHIVED term's Workload: Semester 1 2024/25
-- (seed 030, from 2025-05-26; its calendar is seed 043. Its dates moved 17
-- weeks back on 2026-11-30, with the real calendar: same weekdays, same weeks). It gives the term picker a past
-- term to show, and "Copy settings from last time" something to copy.
--
-- It looks as if that term was archived the normal way (TermModel::publish()
-- -> TermWorkload::onTermPublished()):
--   course_support   a row for EVERY semester-1 course, with the Coordinator's
--                    settings as they were set then, and the frozen_* columns
--                    filled with what the timetable gave then (the same
--                    timetable as now). An archived term reads
--                    setting ?? frozen_* and never the timetable.
--   course_support_staff  who was on each course (other people than now)
--   duty_requests / duties / duty_assignments  three June 2025 duties,
--                    one of them from an approved request
--   allocation_log   that term's History, with term_label 'Semester 1 2024/25'
-- course_staff is NOT touched: its instructor rows mirror the current term
-- only (seed 041).
--
-- Differences from now, on purpose:
--   course  set THEN                                    so it showed
--   CS2201  coursework 3 h/wk (now 2)                   Practicals, 2 lec, 3 cw
--   CS3302  Tutorials, coursework 2 h/wk (now Not set)  Tutorials, 0 lec, 2 cw
--   IS2201  Practicals, coursework 2 h/wk (now Not set) Practicals, 0 lec, 2 cw
--   students a little lower everywhere
-- So "Copy settings from last time" on CS3302 brings back Tutorials and 2 h,
-- and on CS2201 brings back 3 h. CS1101, CS1103, ... had only students set:
-- copying them copies the students, and the type keeps following the NEW
-- timetable, because only what was SET is copied, never frozen_*.
--
-- Titles differ from the current term's seeded requests and duties, so the
-- tests that look a request up by its title still find exactly one.
--
-- Runs AFTER 040-045, which delete their tables (every term) first; it only
-- inserts. The DELETEs below just make this file safe to run on its own.
SET @past  = (SELECT id FROM terms WHERE academic_year = '2024/25' AND semester = 1);
SET @label = 'Semester 1 2024/25';

DELETE FROM allocation_log       WHERE term_id = @past;
DELETE FROM duties               WHERE term_id = @past;
DELETE FROM duty_requests        WHERE term_id = @past;
DELETE FROM course_support_staff WHERE term_id = @past;
DELETE FROM course_support       WHERE term_id = @past;

-- 1. Every course of that term: settings as set then (NULL = it followed the
--    timetable), then what the timetable gave (type, lecture h/wk, coursework
--    h/wk): the frozen defaults.
INSERT INTO course_support
    (term_id, course_code, support_type, target_staff, lecture_hours, coursework_hours, students, tal_code, tal_share,
     frozen_type, frozen_lecture_hours, frozen_coursework_hours, set_by, set_at)
VALUES
    (@past, 'CS1101', NULL,                 NULL, NULL, NULL, 225, NULL,  NULL, 'practicals',         0.0, 3.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'CS1102', 'coord_lecture',      2,    NULL, NULL, 225, 'TSS', 0.30, NULL,                 2.0, 0.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'CS1103', NULL,                 NULL, NULL, NULL, 225, NULL,  NULL, 'tutorials',          0.0, 1.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'CS2201', NULL,                 NULL, NULL, 3.0,  215, NULL,  NULL, 'practicals',         2.0, 2.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'CS2202', NULL,                 NULL, NULL, NULL, 215, NULL,  NULL, 'practicals',         0.0, 1.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'CS2203', NULL,                 NULL, NULL, NULL, 215, NULL,  NULL, 'tutorials',          3.0, 2.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'CS3301', 'assignment_marking', NULL, NULL, NULL, 195, NULL,  NULL, NULL,                 0.0, 0.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'CS3302', 'tutorials',          NULL, NULL, 2.0,  190, NULL,  NULL, NULL,                 0.0, 0.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'CS3303', NULL,                 NULL, NULL, NULL, 190, NULL,  NULL, NULL,                 0.0, 0.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'CS4401', 'coord_projects',     NULL, 4.0,  NULL,  45, NULL,  NULL, NULL,                 0.0, 0.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'IS1101', 'assignment_marking', 2,    NULL, NULL, 100, NULL,  NULL, NULL,                 1.0, 0.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'IS1103', NULL,                 NULL, NULL, NULL, 100, NULL,  NULL, 'practicals',         0.0, 3.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'IS2201', 'practicals',         NULL, NULL, 2.0,  100, NULL,  NULL, NULL,                 0.0, 0.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'IS3301', NULL,                 NULL, NULL, NULL,  95, NULL,  NULL, NULL,                 0.0, 0.0, 'MKA', '2025-05-19 10:00:00'),
    (@past, 'IS4401', 'coord_projects',     NULL, 4.0,  NULL,  20, NULL,  NULL, NULL,                 0.0, 0.0, 'MKA', '2025-05-19 10:00:00');

-- 2. Who was on each course at the end of that term. Nobody on the two
--    courses that were Not set (CS3303, IS3301). MAD was also on CS2203 at
--    first, but was removed on 2025-06-16 (see the log below).
INSERT INTO course_support_staff (term_id, course_code, staff_code, note, assigned_by, assigned_at)
SELECT @past, v.course, v.staff, v.note, 'MKA', '2025-05-26 09:00:00'
FROM (
              SELECT 'CS1101' AS course, 'MAB' AS staff, 'Lab Lead' AS note
    UNION ALL SELECT 'CS1101', 'TMF', NULL
    UNION ALL SELECT 'CS1101', 'MYB', NULL
    UNION ALL SELECT 'CS1102', 'MNA', NULL
    UNION ALL SELECT 'CS1102', 'MEQ', NULL
    UNION ALL SELECT 'CS1103', 'MYD', NULL
    UNION ALL SELECT 'CS1103', 'MAT', NULL
    UNION ALL SELECT 'CS2201', 'MKO', 'Lab Lead'
    UNION ALL SELECT 'CS2201', 'MEQ', NULL
    UNION ALL SELECT 'CS2201', 'AMD', NULL
    UNION ALL SELECT 'CS2202', 'MEM', NULL
    UNION ALL SELECT 'CS2202', 'MAT', NULL
    UNION ALL SELECT 'CS2202', 'MKA', NULL
    UNION ALL SELECT 'CS2203', 'MKO', NULL
    UNION ALL SELECT 'CS3302', 'MYB', NULL
    UNION ALL SELECT 'CS3302', 'MNA', NULL
    UNION ALL SELECT 'IS1101', 'MAD', NULL
    UNION ALL SELECT 'IS1103', 'TMF', NULL
    UNION ALL SELECT 'IS1103', 'MKA', NULL
    UNION ALL SELECT 'IS1103', 'MYD', NULL
    UNION ALL SELECT 'IS2201', 'MEM', NULL
    UNION ALL SELECT 'IS2201', 'AMD', NULL
) AS v
JOIN staff s ON s.code = v.staff;

-- 3. One approved request (from PRM, naming AMD) and the three duties of
--    October 2025. Dates are on the right weekdays; times follow the teaching
--    day (8-17, never through 12-1).
SET @pr = UUID(), @p1 = UUID(), @p2 = UUID(), @p3 = UUID();

INSERT INTO duty_requests
    (id, term_id, requester_code, sent_by_code, course_code, category, title, room_code, start_hour, duration_hours, headcount,
     status, decided_by, decided_at, created_at) VALUES
    (@pr, @past, 'PRM', 'PRM', 'CS2201', 'assessment', 'DSA Mid-semester Lab Test', 'LAB-B', 10, 2, 3,
     'approved', 'MKA', '2025-06-04 11:00:00', '2025-06-02 09:30:00');
INSERT INTO duty_request_dates (request_id, duty_date) VALUES (@pr, '2025-06-11');
INSERT INTO duty_request_staff (request_id, staff_code) VALUES (@pr, 'AMD');

INSERT INTO duties (id, term_id, request_id, requester_code, course_code, title, room_code, duty_date, start_hour, duration_hours, headcount, created_by, created_at) VALUES
    (@p1, @past, @pr,  'PRM', 'CS2201', 'DSA Mid-semester Lab Test',  'LAB-B', '2025-06-11', 10, 2, 3, 'MKA', '2025-06-04 11:00:00'),
    (@p2, @past, NULL, 'DLO', 'IS1103', 'Spreadsheet Practical Test', 'LAB-C', '2025-06-19', 13, 2, 2, 'MKA', '2025-06-13 09:00:00'),
    (@p3, @past, NULL, 'DLW', 'CS2202', 'SQL Lab Viva',               'LAB-A', '2025-06-27', 9,  1, 2, 'MKA', '2025-06-23 09:00:00');

INSERT INTO duty_assignments (duty_id, staff_code, how, note, assigned_by, assigned_at) VALUES
    (@p1, 'AMD', 'requested', 'named by PRM',                'MKA', '2025-06-04 11:00:00'),
    (@p1, 'MKO', 'auto',      NULL,                          'MKA', '2025-06-04 11:00:00'),
    (@p1, 'MEQ', 'auto',      NULL,                          'MKA', '2025-06-04 11:00:00'),
    (@p2, 'TMF', 'auto',      NULL,                          'MKA', '2025-06-13 09:00:00'),
    (@p2, 'MYD', 'cover',     'covering MKA (Annual leave)', 'MKA', '2025-06-17 08:30:00'),
    (@p3, 'MEM', 'manual',    'added by hand',               'MKA', '2025-06-23 09:00:00'),
    (@p3, 'MAT', 'auto',      NULL,                          'MKA', '2025-06-23 09:00:00');

-- 4. That term's History, the same snapshots the application writes.
--    a. The term-start allocations: everyone in step 2, plus MAD on CS2203.
--       The title is the type label of the effective type then.
INSERT INTO allocation_log (id, occurred_at, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, actor_code)
SELECT UUID(), '2025-05-26 09:00:00', @past, @label, 'course', '2025-05-26', a.staff_code, 'allocated', 'semester start',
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
      UNION ALL SELECT 'CS2203', 'MAD') AS a
JOIN courses c ON c.code = a.course_code
LEFT JOIN course_support sup ON sup.term_id = @past AND sup.course_code = c.code
LEFT JOIN staff l ON l.code = (SELECT MIN(cs.staff_code) FROM course_staff cs
                               WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer')
JOIN staff s ON s.code = a.staff_code;

--    b. MAD taken off CS2203 three weeks in.
INSERT INTO allocation_log (id, occurred_at, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, actor_code)
SELECT UUID(), '2025-06-16 10:15:00', @past, @label, 'course', '2025-06-16', 'MAD', 'removed', 'too many tasks this term',
       c.code, c.title, l.code, l.name, 'Tutorials', 'MKA'
FROM courses c
LEFT JOIN staff l ON l.code = (SELECT MIN(cs.staff_code) FROM course_staff cs
                               WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer')
WHERE c.code = 'CS2203';

--    c. One row per person on each October duty (event_date = the duty's date).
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
