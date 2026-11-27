-- 043_duty_requests.sql — pending lecturer requests for the Coordinator's
-- Requests tab, with the instructors some of them named.
--
-- Dates are relative to this week's Monday (@mon) and all fall in NEXT week
-- (Tue..Fri = @mon + 8..11 days), so "Approve" never tries to book a past
-- date whatever day the database is seeded on. Keep any new offset on a
-- weekday: 5, 6, 12 and 13 are weekends.
--
-- Each requester is the lecturer of that course in 004_course_staff.sql.
-- Two requests repeat (IS2201 for 3 weeks, CS4401 for 2), so approving them
-- creates several duties. MAB is named for a Tuesday 10-12 test although seed
-- 042 has MAB in a meeting Tue 10-11: named staff go on anyway and the board
-- shows the problem.
--
-- Times follow the teaching day (DutyModel): nothing starts before 8 AM and
-- no request runs through the 12-1 PM lunch break. The CS4401 vivas are a
-- morning panel, 8-12.
--
-- Re-runnable: deleting the requests also removes their named staff
-- (duty_request_staff CASCADE); any duty created from them keeps existing
-- with request_id set to NULL.
DELETE FROM duty_requests;

SET @mon = CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY;
SET @r1 = UUID(), @r2 = UUID(), @r3 = UUID(), @r4 = UUID();

INSERT INTO duty_requests
    (id, requester_code, course_code, title, room_code, first_date, weeks, start_hour, duration_hours, headcount, note) VALUES
    (@r1, 'PRM', 'CS2201', 'Data Structures Lab Test',             'LAB-A',  @mon + INTERVAL 8 DAY,  1, 10, 2, 3, NULL),
    (@r2, 'DKA', 'IS2201', 'Systems Analysis In-class Assessment', 'LT-201', @mon + INTERVAL 9 DAY,  3, 13, 2, 2, NULL),
    (@r3, 'DEP', 'CS2203', 'OS Practical Evaluation',              'LAB-B',  @mon + INTERVAL 10 DAY, 1, 8,  2, 3, 'Two lab groups in parallel'),
    (@r4, 'DSC', 'CS4401', 'Final Year Project Progress Vivas',    'LT-401', @mon + INTERVAL 11 DAY, 2, 8,  4, 4, 'Morning panel');

INSERT INTO duty_request_staff (request_id, staff_code) VALUES
    (@r1, 'MAB'), (@r1, 'TSS'),
    (@r2, 'MYB'),
    (@r4, 'MAB'), (@r4, 'MKO');
