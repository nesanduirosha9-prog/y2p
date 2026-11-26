-- 045_allocation_log.sql — History tab demo data. Three groups of rows:
--   1. every current allocation (engagement_staff, seed 041), logged as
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
-- 2026-08-24 is the start of 2026/27 Semester 1 in the fixture calendar
-- (WorkloadPrototypeData::calendar()).
--
-- Re-runnable: deletes every log row first. This seed is the ONLY place
-- anything deletes from allocation_log; the application only inserts.
DELETE FROM allocation_log;

-- 1. Semester-start allocations.
INSERT INTO allocation_log (id, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, engagement_id, actor_code)
SELECT UUID(), 'course', '2026-08-24', es.staff_code, 'allocated', 'semester start',
       c.code, c.title, l.code, l.name,
       CASE e.engagement_type
           WHEN 'practical'            THEN 'Practicals'
           WHEN 'tutorial'             THEN 'Tutorials'
           WHEN 'assignment_marking'   THEN 'Assignment Marking'
           WHEN 'coordination_lecture' THEN 'Coordination (Lecture)'
           ELSE 'Coordination (Projects)'
       END,
       e.id, 'MKA'
FROM engagement_staff es
JOIN course_engagements e ON e.id = es.engagement_id
JOIN courses c ON c.code = e.course_code
LEFT JOIN staff l ON l.code = (SELECT MIN(cs.staff_code) FROM course_staff cs
                               WHERE cs.course_code = c.code AND cs.assignment_role = 'lecturer');

-- 2. This week's seeded duty assignments, one row per person.
INSERT INTO allocation_log (id, occurred_at, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title,
                            start_hour, duration_hours, duty_id, actor_code)
SELECT UUID(), da.assigned_at, 'duty', d.duty_date, da.staff_code, da.how, da.note,
       c.code, c.title, l.code, l.name, d.title,
       d.start_hour, d.duration_hours, d.id, da.assigned_by
FROM duty_assignments da
JOIN duties d  ON d.id = da.duty_id
JOIN courses c ON c.code = d.course_code
LEFT JOIN staff l ON l.code = d.requester_code;

-- 3. Past duties (last two weeks).
SET @mon = CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY;

INSERT INTO allocation_log (id, kind, event_date, staff_code, how, note,
                            course_code, course_name, lecturer_code, lecturer_name, title, start_hour, duration_hours, actor_code) VALUES
    (UUID(), 'duty', @mon - INTERVAL 7 DAY,  'MAB', 'auto',   NULL,                        'CS2201', 'Data Structures & Algorithms', 'PRM', 'Prof. R. Munasinghe',  'Lab Assessment',          10, 2, 'MKA'),
    (UUID(), 'duty', @mon - INTERVAL 7 DAY,  'MEQ', 'auto',   NULL,                        'CS2201', 'Data Structures & Algorithms', 'PRM', 'Prof. R. Munasinghe',  'Lab Assessment',          10, 2, 'MKA'),
    (UUID(), 'duty', @mon - INTERVAL 5 DAY,  'MNA', 'cover',  'covering MAB (Sick leave)', 'CS3301', 'Software Engineering',         'DSC', 'Dr. S. Chandrasekara', 'Project Progress Review', 13, 2, 'MKA'),
    (UUID(), 'duty', @mon - INTERVAL 14 DAY, 'TMF', 'manual', 'added by hand',             'IS1103', 'Spreadsheet Applications',     'DLO', 'Dr. L. Obeyesekere',   'Lab Quiz',                9,  1, 'MKA');
