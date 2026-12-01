-- 044_duties.sql — this week's "This week" board, plus one leave day that
-- clashes with it.
--
-- Four duties, Monday to Friday of the current week (@mon = this Monday):
--   d1 Mon 13-15 SCS1310  3 needed, 3 on  -> full, no problems: TMF, MEM
--                                           and MNA are all free then
--   d2 Tue  8-10 SCS2314  2 needed, 1 on  -> short by 1, AND its one person
--                                           (MKO) is on leave that day
--   d3 Thu 13-15 IS2211   2 needed, 0 on  -> short, for "Fill" / Auto-allocate
--   d4 Fri 15-16 SCS1309  2 needed, 0 on  -> short
-- Each requester is the lecturer of that course in 004_course_staff.sql.
--
-- The leave conflict: MKO is on sick leave on Tuesday with MEQ named as the
-- cover, so the board can show "Use MEQ". The date was picked so that seed
-- 009's leave_days unique keys are never hit: MKO never takes leave in 009,
-- and MEQ never covers there. MEQ is free on Tuesday 8-10: none of their
-- courses has a session they attend then (Who's free rule: the sessions
-- their course type attends; MEQ's is SCS2312's tutorial, Mon 10-12; Coordination (Lecture), IS1213,
-- attends no session).
--
-- Re-runnable: deleting the duties removes their assignments (CASCADE). The
-- leave row needs no delete of its own, because seed 009 runs first and
-- deletes every leave request (leave_days CASCADE).
DELETE FROM duties;

SET @mon = CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY;
-- Every row belongs to the CURRENT term, Semester 2 2025/26 (seed 030); the
-- archived 2024/25 term's rows are in seed 046.
SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);
SET @d1 = UUID(), @d2 = UUID(), @d3 = UUID(), @d4 = UUID();

INSERT INTO duties (id, term_id, request_id, requester_code, course_code, title, room_code, duty_date, start_hour, duration_hours, headcount, created_by) VALUES
    (@d1, @term, NULL, 'DAD', 'SCS1310', 'OOP Lab Assessment',          'LABA', @mon,                  13, 2, 3, 'MKA'),
    (@d2, @term, NULL, 'PRM', 'SCS2314', 'Middleware Practical Supervision', 'W002', @mon + INTERVAL 1 DAY, 8,  2, 2, 'MKA'),
    (@d3, @term, NULL, 'DLO', 'IS2211',  'UI/UX Lab Quiz',              'LABB', @mon + INTERVAL 3 DAY, 13, 2, 2, 'MKA'),
    (@d4, @term, NULL, 'DLW', 'SCS1309', 'SQL Lab Assessment',          'LABC', @mon + INTERVAL 4 DAY, 15, 1, 2, 'MKA');

INSERT INTO duty_assignments (duty_id, staff_code, how, note, assigned_by) VALUES
    (@d1, 'TMF', 'auto',      NULL,           'MKA'),
    (@d1, 'MEM', 'auto',      NULL,           'MKA'),
    (@d1, 'MNA', 'auto',      NULL,           'MKA'),
    (@d2, 'MKO', 'requested', 'named by PRM', 'MKA');

SET @lv = UUID();

INSERT INTO leave_requests (id, requester_code, leave_type, start_date, end_date, reason, created_at) VALUES
    (@lv, 'MKO', 'sick', @mon + INTERVAL 1 DAY, @mon + INTERVAL 1 DAY, 'Fever', NOW() - INTERVAL 1 DAY);

INSERT INTO leave_days (leave_id, requester_code, leave_date, cover_code) VALUES
    (@lv, 'MKO', @mon + INTERVAL 1 DAY, 'MEQ');
