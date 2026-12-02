-- 045_allocation_log.sql — History tab demo data. Three groups of rows:
--   1. every current allocation (course_support_staff, seed 041), logged as
--      'allocated' at the start of the semester;
--   2. one row per person on this week's seeded duties (seed 044), so that
--      every current duty assignment has its log row, as the real code will
--      always write one;
--   3. a few past duties (the last two weeks, and one in October), which exist only here (their
--      duties rows were never seeded), to show that History outlives the
--      duty itself.
--
-- Groups 1 and 2 copy course names, lecturer names, titles and hours out of
-- the live tables, the same snapshot the application writes. Group 3 has
-- them typed in, because there is no live row to copy from. "Lecturer" means:
-- for a course row, the course's lead lecturer in course_staff (is_lead);
-- for a duty row, the lecturer who requested the duty.
--
-- 2026-10-05 is the start of Semester 2 2025/26, the current term (seed 030).
-- Every row here is that term's (term_id, and term_label as a snapshot); the
-- archived 2024/25 term's History is in seed 046.
--
-- Re-runnable: deletes every log row first (every term's; seed 046 runs
-- after this). This seed is the ONLY place anything deletes from
-- allocation_log; the application only inserts.
DELETE FROM allocation_log;

SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);
SET @label = 'Semester 2 2025/26';

-- 1. Semester-start allocations. The title is the course's type label,
--    found the same way the matrix finds it (CourseWorkloadModel::courses()):
--    the type saved in course_support (seed 040) if there is one, else
--    Practicals when the course has a lab or practical session, else
--    Tutorials when it has a tutorial, else Not set.
INSERT INTO allocation_log (id, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, actor_code)
SELECT UUID(), @term, @label, 'course', '2026-10-05', ss.staff_code, 'allocated', 'semester start',
       c.code, c.title, l.code, l.name,
       CASE
           WHEN sup.support_type = 'practicals'         THEN 'Practicals'
           WHEN sup.support_type = 'tutorials'          THEN 'Tutorials'
           WHEN sup.support_type = 'assignment_marking' THEN 'Assignment Marking'
           WHEN sup.support_type = 'coord_lecture'      THEN 'Coordination (Lecture)'
           WHEN sup.support_type = 'coord_projects'     THEN 'Coordination (Projects)'
           WHEN EXISTS (SELECT 1 FROM timetable_sessions t WHERE t.course_code = c.code AND t.semester = c.semester AND t.session_type IN ('lab', 'practical')) THEN 'Practicals'
           WHEN EXISTS (SELECT 1 FROM timetable_sessions t WHERE t.course_code = c.code AND t.semester = c.semester AND t.session_type = 'tutorial')            THEN 'Tutorials'
           ELSE 'Not set'
       END,
       'MKA'
FROM course_support_staff ss
JOIN courses c ON c.code = ss.course_code
LEFT JOIN course_support sup ON sup.term_id = ss.term_id AND sup.course_code = c.code
LEFT JOIN staff l ON l.code = (SELECT cs.staff_code FROM course_staff cs
                               WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer'
                               ORDER BY cs.is_lead DESC, cs.staff_code LIMIT 1)
WHERE ss.term_id = @term;

-- 2. This week's seeded duty assignments, one row per person.
INSERT INTO allocation_log (id, occurred_at, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title,
                            start_hour, duration_hours, duty_id, actor_code)
SELECT UUID(), da.assigned_at, d.term_id, @label, 'duty', d.duty_date, da.staff_code, da.how, da.note,
       c.code, c.title, l.code, l.name, d.title,
       d.start_hour, d.duration_hours, d.id, da.assigned_by
FROM duty_assignments da
JOIN duties d  ON d.id = da.duty_id
JOIN courses c ON c.code = d.course_code
LEFT JOIN staff l ON l.code = d.requester_code
WHERE d.term_id = @term;

-- 3. Past duties: Thursday of last week (MAB, MEQ), Thursday the week before
--    (TMF), and Monday five weeks ago, when MAB was on sick leave (seed 009)
--    and MNA covered. Nobody here had a session of their own then. (On the
--    demo date: 26 Nov, 19 Nov, 26 Oct 2026; Tue 24 Nov is Il Full Moon Poya.)
SET @mon = CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY;

INSERT INTO allocation_log (id, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, start_hour, duration_hours, actor_code) VALUES
    (UUID(), @term, @label, 'duty', @mon - INTERVAL 4 DAY,  'MAB', 'auto',   NULL,                        'SCS2315', 'Electronics and Physical Computing', 'HBE', 'Dr. B. Karunaratne',   'Lab Assessment',          10, 2, 'MKA'),
    (UUID(), @term, @label, 'duty', @mon - INTERVAL 4 DAY,  'MEQ', 'auto',   NULL,                        'SCS2315', 'Electronics and Physical Computing', 'HBE', 'Dr. B. Karunaratne',   'Lab Assessment',          10, 2, 'MKA'),
    (UUID(), @term, @label, 'duty', @mon - INTERVAL 35 DAY, 'MNA', 'cover',  'covering MAB (Sick leave)', 'SCS3314', 'Database Programming',               'JSG', 'Prof. G. Senaratne',  'Project Progress Review', 13, 2, 'MKA'),
    (UUID(), @term, @label, 'duty', @mon - INTERVAL 11 DAY, 'TMF', 'manual', 'added by hand',             'IS1210',  'Database Systems',                   'ENO', 'Dr. W. Wanigasekara',  'Lab Quiz',                9,  1, 'MKA');
