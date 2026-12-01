-- 050_schedule_requests.sql — sample schedule requests for the current term
-- (Semester 1 2025/26, seed 030), drawn on MKA's timetable. Every slot is
-- one MKA has free (MKA's sessions, seed 016: Mon 8 CS2201, Mon 16 CS2203,
-- Tue 10 CS2203, Fri 13 IS1103).
--
--   q1  CS2201 lab       pending   Wed 9-11 + Thu 14-15, 6 weeks
--   q2  CS2203 tutorial  pending   Wed 14-15, 4 weeks
--   q3  IS1103 lab       rejected  Thu 9-10 by the Coordinator, with a reason
--
-- Re-runnable: deleting the requests also deletes their slots (CASCADE).
DELETE FROM timetable_schedule_requests;

SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 1);
SET @q1 = UUID(), @q2 = UUID(), @q3 = UUID();

INSERT INTO timetable_schedule_requests
    (id, term_id, requester_code, course_code, session_type, for_how_many_weeks, description, status, decided_by, decided_at, decision_note) VALUES
    (@q1, @term, 'MKA', 'CS2201', 'lab',      6, 'Extra lab hours before the mid-semester test', 'pending',  NULL,  NULL, NULL),
    (@q2, @term, 'MKA', 'CS2203', 'tutorial', 4, 'Second tutorial group',                        'pending',  NULL,  NULL, NULL),
    (@q3, @term, 'MKA', 'IS1103', 'lab',      2, 'Make-up lab',                                  'rejected', 'MKA', NOW() - INTERVAL 1 DAY,
     'No lab free at that hour');

INSERT INTO timetable_schedule_request_slots (request_id, day_of_week, start_hour, duration_hours) VALUES
    (@q1, 'wed',  9, 2),
    (@q1, 'thu', 14, 1),
    (@q2, 'wed', 14, 1),
    (@q3, 'thu',  9, 1);
