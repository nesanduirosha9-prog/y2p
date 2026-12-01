-- 043_duty_requests.sql — pending requests for the Coordinator's Duties tab,
-- each for a real timetable session (seed 005) on dates that session runs on,
-- with the people some of them named and the dates they ticked.
--
-- Dates are relative to this week's Monday (@mon) and fall in the NEXT weeks
-- (@mon + 7 is next Monday), so "Approve" never tries to book a past date
-- whatever day the database is seeded on. Keep every date on the session's
-- weekday.
--
--   r1  SCS2314 Tue 8-10 practical (LABA)  practical   sent by its lecturer PRM
--       next Tuesday · 3 people, PRM named MAB and TSS
--   r2  IS1210 Fri 1-3 PM practical (LABA) practical   sent by MAD, an instructor
--       of IS1210, ON BEHALF of the lecturer PJO
--       next Friday and the one after (two ticked dates) · 2 people, MYB named
--   r3  IS1208 Wed 1-3 PM tutorial (S203)  tutorial    sent by its lecturer DKA
--       next Wednesday · 2 people, nobody named · "Two groups in parallel"
--   r4  IS1213 Fri 10-12 lecture (S203)    assessment  sent by its lecturer PJO
--       next Friday · 4 people, MNA and MEQ named (the course's instructors)
-- (Lecturers are the demo accounts standing in for the real ones, seed 004.)
--
-- Times follow the teaching day (DutyModel): from 8 AM, ending by 5 PM, never
-- through the 12-1 PM lunch break.
--
-- Re-runnable: deleting the requests also removes their named staff and dates
-- (CASCADE); any duty created from them keeps existing with request_id NULL.
DELETE FROM duty_requests;

SET @mon = CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY;
-- Every row belongs to the CURRENT term, Semester 2 2025/26 (seed 030); the
-- archived 2024/25 term's rows are in seed 046.
SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);
SET @r1 = UUID(), @r2 = UUID(), @r3 = UUID(), @r4 = UUID();

INSERT INTO duty_requests
    (id, term_id, requester_code, sent_by_code, course_code, category, title, room_code, start_hour, duration_hours, headcount, note) VALUES
    (@r1, @term, 'PRM', 'PRM', 'SCS2314', 'practical',  'Middleware Lab Test',        'LABA',   8,  2, 3, NULL),
    (@r2, @term, 'PJO', 'MAD', 'IS1210',  'practical',  'Database Lab Support',       'LABA',   13, 2, 2, NULL),
    (@r3, @term, 'DKA', 'DKA', 'IS1208',  'tutorial',   'SAD Tutorial Support',       'S203',   13, 2, 2, 'Two groups in parallel'),
    (@r4, @term, 'PJO', 'PJO', 'IS1213',  'assessment', 'In-class Assessment',        'S203',   10, 2, 4, NULL);

INSERT INTO duty_request_dates (request_id, duty_date) VALUES
    (@r1, @mon + INTERVAL 8 DAY),
    (@r2, @mon + INTERVAL 11 DAY), (@r2, @mon + INTERVAL 18 DAY),
    (@r3, @mon + INTERVAL 9 DAY),
    (@r4, @mon + INTERVAL 11 DAY);

INSERT INTO duty_request_staff (request_id, staff_code) VALUES
    (@r1, 'MAB'), (@r1, 'TSS'),
    (@r2, 'MYB'),
    (@r4, 'MNA'), (@r4, 'MEQ');
