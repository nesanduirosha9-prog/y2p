-- 009_leave_requests.sql — demo leave for instructors (junior staff), some
-- upcoming and some already taken (history), with full-day and part-day
-- examples. Leave is for instructors only, so no lecturer has any.
--
-- Dates are relative to this week's Monday (@mon, from CURDATE(): the app's
-- Clock when a demo date is set), so upcoming vs history always splits
-- sensibly whenever the database is reseeded, and every day is a weekday.
-- On the demo date (Wed 2 Dec 2026, week 7 of Semester 2 2025/26) every day
-- is a teaching day and no holiday: the next three weeks, then (after the
-- Christmas vacation, 21 Dec - 3 Jan) 4-5 Jan 2027, and the past leave in
-- late October. Covers are the same rank as the requester, free all day
-- (none of the sessions their courses attend that day, seed 041), and no one
-- covers or takes two leaves on the same day — the unique keys on leave_days
-- would reject the seed otherwise.

DELETE FROM leave_requests;

SET @mon = CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY;

SET @l1 = UUID(), @l2 = UUID(), @l3 = UUID(), @l4 = UUID(), @l5 = UUID(),
    @l6 = UUID(), @l7 = UUID();

INSERT INTO leave_requests
    (id, requester_code, leave_type, start_date, end_date, time_from, time_to, reason, created_at) VALUES
    (@l1, 'TMF', 'sick',  @mon + INTERVAL 10 DAY,     @mon + INTERVAL 10 DAY,     '09:00', '12:00', 'Medical appointment',        NOW() - INTERVAL 1 DAY),
    (@l2, 'TMF', 'other', @mon + INTERVAL 14 DAY,     @mon + INTERVAL 16 DAY,  NULL,    NULL,    'Curriculum research',        NOW() - INTERVAL 2 DAY),
    (@l3, 'MEM', 'other', @mon + INTERVAL 7 DAY,      @mon + INTERVAL 8 DAY,   NULL,    NULL,    'Attending ICTer conference', NOW() - INTERVAL 6 DAY),
    (@l4, 'MAB', 'sick',  @mon - INTERVAL 35 DAY,     @mon - INTERVAL 33 DAY,  NULL,    NULL,    'Fever recovery',             NOW() - INTERVAL 37 DAY),
    (@l5, 'MYD', 'other', @mon + INTERVAL 9 DAY,      @mon + INTERVAL 9 DAY,   NULL,    NULL,    'Personal matter',            NOW() - INTERVAL 4 DAY),
    (@l6, 'MKA', 'other', @mon + INTERVAL 11 DAY,     @mon + INTERVAL 11 DAY,     '13:00', '16:00', 'Graduation ceremony',        NOW() - INTERVAL 5 HOUR),
    (@l7, 'MNA', 'other', @mon + INTERVAL 35 DAY,     @mon + INTERVAL 36 DAY,  NULL,    NULL,    'Family wedding',             NOW() - INTERVAL 3 HOUR);

INSERT INTO leave_days (leave_id, requester_code, leave_date, cover_code) VALUES
    (@l1, 'TMF', @mon + INTERVAL 10 DAY, 'MEM'),
    (@l2, 'TMF', @mon + INTERVAL 14 DAY, 'MNA'),
    (@l2, 'TMF', @mon + INTERVAL 15 DAY, 'MNA'),
    (@l2, 'TMF', @mon + INTERVAL 16 DAY, 'MYB'),
    (@l3, 'MEM', @mon + INTERVAL 7 DAY,  'MAT'),
    (@l3, 'MEM', @mon + INTERVAL 8 DAY,  'MAT'),
    (@l4, 'MAB', @mon - INTERVAL 35 DAY, 'MNA'),
    (@l4, 'MAB', @mon - INTERVAL 34 DAY, 'MYD'),
    (@l4, 'MAB', @mon - INTERVAL 33 DAY, 'MAT'),
    (@l5, 'MYD', @mon + INTERVAL 9 DAY,  'MNA'),
    (@l6, 'MKA', @mon + INTERVAL 11 DAY, 'MAT'),
    (@l7, 'MNA', @mon + INTERVAL 35 DAY, 'MAT'),
    (@l7, 'MNA', @mon + INTERVAL 36 DAY, 'MAD');
