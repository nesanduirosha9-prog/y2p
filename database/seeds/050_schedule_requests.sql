-- 050_schedule_requests.sql — sample schedule requests for the current term
-- (Semester 2 2025/26, seed 030), drawn on MKA's timetable. Every slot is
-- one MKA has free (MKA's sessions, seed 005: Mon 8-12 SCS1312/IS1210,
-- Tue 10-12 IS1214, Thu 8-10 IS1214/SCS1312, Fri 13-15 IS1210).
--
--   q1  SCS1312 lab      pending   Wed 9-11 + Thu 14-15, 6 weeks
--   q2  IS1214 tutorial  pending   Wed 14-15, 4 weeks
--   q3  IS1210 lab       rejected  Thu 11-12 by the Coordinator, with a reason
--
-- Re-runnable: deleting the requests also deletes their slots (CASCADE).
DELETE FROM timetable_schedule_requests;

SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);
SET @q1 = UUID(), @q2 = UUID(), @q3 = UUID();

INSERT INTO timetable_schedule_requests
    (id, term_id, requester_code, course_code, session_type, for_how_many_weeks, description, status, decided_by, decided_at, decision_note) VALUES
    (@q1, @term, 'MKA', 'SCS1312', 'lab',      6, 'Extra lab hours before the mid-semester test', 'pending',  NULL,  NULL, NULL),
    (@q2, @term, 'MKA', 'IS1214', 'tutorial', 4, 'Second tutorial group',                        'pending',  NULL,  NULL, NULL),
    (@q3, @term, 'MKA', 'IS1210', 'lab',      2, 'Make-up lab',                                  'rejected', 'MKA', NOW() - INTERVAL 1 DAY,
     'No lab free at that hour');

INSERT INTO timetable_schedule_request_slots (request_id, day_of_week, start_hour, duration_hours) VALUES
    (@q1, 'wed',  9, 2),
    (@q1, 'thu', 14, 1),
    (@q2, 'wed', 14, 1),
    (@q3, 'thu', 11, 1);
