-- 050_schedule_requests.sql — sample schedule requests for the current term
-- (Semester 2 2025/26, seed 030). Each requester is the course's lead lecturer
-- (seed 004). Every slot is free on the time table (seed 005) for:
--   - every lecturer of the course,
--   - the whole year (CS and IS together, since shared classes are seeded
--     under one code),
--   - and at least one lab or room.
-- The three requests are in different years and don't clash with each other
-- or with the reschedule in seed 014 (year 1, Thu 15-17).
--
--   q1  SCS3313 practical  TLV  pending   Thu 13-15, 6 weeks  (LABD, LABE, 3YRLAB free)
--   q2  IS2211  tutorial   DGS  approved  Mon 15-16, 4 weeks  in S102, from this week
--       (064: room + start Monday; it runs on this week's and the next
--       three teaching weeks' Mondays, so the Christmas break is skipped)
--   q3  SCS2314 practical  DKA  rejected  Fri 13-15, 2 weeks  (LABD, LABE free)
-- q2 and q3 were decided by the Coordinator (MKA); q3 with a reason.
--
-- q2's weeks are duties (065, Phase C2): approving makes one per session,
-- so the seed does too (below), with 1 person needed and nobody on yet, so
-- the board shows it short with Fill.
--
-- Re-runnable: deleting the requests also deletes their slots (CASCADE);
-- their duties only lose the link (SET NULL), so they are deleted first.
DELETE FROM duties WHERE schedule_request_id IS NOT NULL;
DELETE FROM timetable_schedule_requests;

SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);
-- This week's Monday (the seeds' clock follows the app's: migrate.php).
SET @mon  = CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY;
SET @q1 = UUID(), @q2 = UUID(), @q3 = UUID();

INSERT INTO timetable_schedule_requests
    (id, term_id, requester_code, course_code, session_type, for_how_many_weeks, description,
     status, decided_by, decided_at, decision_note, room_code, starts_on, created_at) VALUES
    (@q1, @term, 'TLV', 'SCS3313', 'practical', 6, 'Extra practical for the model-tuning assignment',
     'pending',  NULL,  NULL,                   NULL,                   NULL,   NULL, NOW() - INTERVAL 1 DAY),
    (@q2, @term, 'DGS', 'IS2211',  'tutorial',  4, 'A second tutorial group: the class is too large for one',
     'approved', 'MKA', NOW() - INTERVAL 3 DAY, NULL,                   'S102', @mon, NOW() - INTERVAL 5 DAY),
    (@q3, @term, 'DKA', 'SCS2314', 'practical', 2, 'Make-up practical for the session lost to the power cut',
     'rejected', 'MKA', NOW() - INTERVAL 2 DAY,
     'Friday afternoons are kept free for the second-year group projects. Please use the Tuesday practical.',
     NULL, NULL, NOW() - INTERVAL 4 DAY);

INSERT INTO timetable_schedule_request_slots (request_id, day_of_week, start_hour, duration_hours) VALUES
    (@q1, 'thu', 13, 2),
    (@q2, 'mon', 15, 1),
    (@q3, 'fri', 13, 2);

-- q2's sessions, as ScheduleRequestModel::approve() makes them: the first 4
-- teaching weeks from @mon (a Monday inside a teaching period; a break week
-- isn't counted), and in them only a Monday that isn't a holiday. One duty
-- each, in S102, week_no 1..4 of 4.
INSERT INTO duties (id, term_id, request_id, schedule_request_id, requester_code, course_code, title, room_code,
                    duty_date, start_hour, duration_hours, headcount, week_no, weeks, created_by)
SELECT UUID(), @term, NULL, @q2, 'DGS', 'IS2211', 'Extra tutorial', 'S102', w.monday, 15, 1, 1, w.n, 4, 'MKA'
FROM (
    SELECT m.monday, ROW_NUMBER() OVER (ORDER BY m.monday) AS n
    FROM (SELECT @mon + INTERVAL k WEEK AS monday
          FROM (SELECT 0 k UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
                UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) ks) m
    WHERE EXISTS (SELECT 1 FROM term_periods p
                  WHERE p.term_id = @term AND p.kind = 'teaching' AND m.monday BETWEEN p.from_date AND p.to_date)
) w
WHERE w.n <= 4
  AND NOT EXISTS (SELECT 1 FROM term_periods h
                  WHERE h.term_id = @term AND h.kind = 'holiday' AND w.monday BETWEEN h.from_date AND h.to_date);
