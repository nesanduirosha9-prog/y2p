-- 045_allocation_log.sql — History tab demo data. Three groups of rows:
--   1. every current allocation (course_support_staff, seed 041), logged as
--      'allocated' at the start of the semester;
--   2. one row per person on this week's seeded duties (seed 044), so that
--      every current duty assignment has its log row, as the real code will
--      always write one;
--   3. a few duties from the last two weeks, which exist only here (their
--      duties rows were never seeded), to show that History outlives the
--      duty itself.
--
-- Groups 1 and 2 copy course names, lecturer names, titles and hours out of
-- the live tables, the same snapshot the application writes. Group 3 has
-- them typed in, because there is no live row to copy from. "Lecturer" means:
-- for a course row, the course's lecturer in course_staff (the lowest code if
-- it has two); for a duty row, the lecturer who requested the duty.
--
-- 2026-08-24 is the start of Semester 1 2026/27, the current term (seed 030).
-- Every row here is that term's (term_id, and term_label as a snapshot); the
-- archived 2025/26 term's History is in seed 046.
--
-- Re-runnable: deletes every log row first (every term's; seed 046 runs
-- after this). This seed is the ONLY place anything deletes from
-- allocation_log; the application only inserts.
DELETE FROM allocation_log;

SET @term = (SELECT id FROM terms WHERE academic_year = '2026/27' AND semester = 1);
SET @label = 'Semester 1 2026/27';

-- 1. Semester-start allocations. The title is the course's type label,
--    found the same way the matrix finds it (CourseWorkloadModel::courses()):
--    the type saved in course_support (seed 040) if there is one, else
--    Practicals when the course has a lab or practical session, else
--    Tutorials when it has a tutorial, else Not set.
INSERT INTO allocation_log (id, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, actor_code)
SELECT UUID(), @term, @label, 'course', '2026-08-24', ss.staff_code, 'allocated', 'semester start',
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
LEFT JOIN staff l ON l.code = (SELECT MIN(cs.staff_code) FROM course_staff cs
                               WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer')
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

-- 3. Past duties (last two weeks).
SET @mon = CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY;

INSERT INTO allocation_log (id, term_id, term_label, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, start_hour, duration_hours, actor_code) VALUES
    (UUID(), @term, @label, 'duty', @mon - INTERVAL 7 DAY,  'MAB', 'auto',   NULL,                        'CS2201', 'Data Structures & Algorithms', 'PRM', 'Prof. R. Munasinghe',  'Lab Assessment',          10, 2, 'MKA'),
    (UUID(), @term, @label, 'duty', @mon - INTERVAL 7 DAY,  'MEQ', 'auto',   NULL,                        'CS2201', 'Data Structures & Algorithms', 'PRM', 'Prof. R. Munasinghe',  'Lab Assessment',          10, 2, 'MKA'),
    (UUID(), @term, @label, 'duty', @mon - INTERVAL 5 DAY,  'MNA', 'cover',  'covering MAB (Sick leave)', 'CS3301', 'Software Engineering',         'DSC', 'Dr. S. Chandrasekara', 'Project Progress Review', 13, 2, 'MKA'),
    (UUID(), @term, @label, 'duty', @mon - INTERVAL 14 DAY, 'TMF', 'manual', 'added by hand',             'IS1103', 'Spreadsheet Applications',     'DLO', 'Dr. L. Obeyesekere',   'Lab Quiz',                9,  1, 'MKA');
