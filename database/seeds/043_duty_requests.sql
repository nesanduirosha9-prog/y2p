-- 043_duty_requests.sql — pending requests for the Coordinator's Duties tab,
-- each for a real timetable session (seed 016) on dates that session runs on,
-- with the people some of them named and the dates they ticked.
--
-- Dates are relative to this week's Monday (@mon) and fall in the NEXT weeks
-- (@mon + 7 is next Monday), so "Approve" never tries to book a past date
-- whatever day the database is seeded on. Keep every date on the session's
-- weekday.
--
--   r1  CS2201 Mon 8-10 lab (LAB-B)      practical   sent by its lecturer PRM
--       next Monday · 3 people, PRM named MAB and TSS
--   r2  IS1103 Fri 1-2 PM lab (LAB-C)    practical   sent by MAD, an instructor
--       of IS1103, ON BEHALF of the lecturer DLO
--       next Friday and the one after (two ticked dates) · 2 people, MYB named
--   r3  CS2203 Thu 10-11 tutorial        tutorial    sent by its lecturer DEP
--       next Thursday · 2 people, nobody named · "Two groups in parallel"
--   r4  CS1102 Tue 10-12 lecture (LT-301) assessment sent by its lecturer PJO
--       next Tuesday · 4 people, MNA and MEQ named (the course's instructors)
--
-- Times follow the teaching day (DutyModel): from 8 AM, ending by 5 PM, never
-- through the 12-1 PM lunch break.
--
-- Re-runnable: deleting the requests also removes their named staff and dates
-- (CASCADE); any duty created from them keeps existing with request_id NULL.
DELETE FROM duty_requests;

SET @mon = CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY;
-- Every row belongs to the CURRENT term, Semester 1 2026/27 (seed 030); the
-- archived 2025/26 term's rows are in seed 046.
SET @term = (SELECT id FROM terms WHERE academic_year = '2026/27' AND semester = 1);
SET @r1 = UUID(), @r2 = UUID(), @r3 = UUID(), @r4 = UUID();

INSERT INTO duty_requests
    (id, term_id, requester_code, sent_by_code, course_code, category, title, room_code, start_hour, duration_hours, headcount, note) VALUES
    (@r1, @term, 'PRM', 'PRM', 'CS2201', 'practical',  'Data Structures Lab Test',   'LAB-B',  8,  2, 3, NULL),
    (@r2, @term, 'DLO', 'MAD', 'IS1103', 'practical',  'Spreadsheet Lab Support',    'LAB-C',  13, 1, 2, NULL),
    (@r3, @term, 'DEP', 'DEP', 'CS2203', 'tutorial',   'OS Tutorial Support',        NULL,     10, 1, 2, 'Two groups in parallel'),
    (@r4, @term, 'PJO', 'PJO', 'CS1102', 'assessment', 'In-class Assessment',        'LT-301', 10, 2, 4, NULL);

INSERT INTO duty_request_dates (request_id, duty_date) VALUES
    (@r1, @mon + INTERVAL 7 DAY),
    (@r2, @mon + INTERVAL 11 DAY), (@r2, @mon + INTERVAL 18 DAY),
    (@r3, @mon + INTERVAL 10 DAY),
    (@r4, @mon + INTERVAL 8 DAY);

INSERT INTO duty_request_staff (request_id, staff_code) VALUES
    (@r1, 'MAB'), (@r1, 'TSS'),
    (@r2, 'MYB'),
    (@r4, 'MNA'), (@r4, 'MEQ');
