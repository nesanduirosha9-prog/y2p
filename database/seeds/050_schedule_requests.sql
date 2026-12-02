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
--   q2  IS2211  tutorial   DGS  approved  Mon 15-16, 4 weeks  (S102, E205, … free)
--   q3  SCS2314 practical  DKA  rejected  Fri 13-15, 2 weeks  (LABD, LABE free)
-- q2 and q3 were decided by the Coordinator (MKA); q3 with a reason.
--
-- Re-runnable: deleting the requests also deletes their slots (CASCADE).
DELETE FROM timetable_schedule_requests;

SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);
SET @q1 = UUID(), @q2 = UUID(), @q3 = UUID();

INSERT INTO timetable_schedule_requests
    (id, term_id, requester_code, course_code, session_type, for_how_many_weeks, description,
     status, decided_by, decided_at, decision_note, created_at) VALUES
    (@q1, @term, 'TLV', 'SCS3313', 'practical', 6, 'Extra practical for the model-tuning assignment',
     'pending',  NULL,  NULL,                   NULL,                   NOW() - INTERVAL 1 DAY),
    (@q2, @term, 'DGS', 'IS2211',  'tutorial',  4, 'A second tutorial group: the class is too large for one',
     'approved', 'MKA', NOW() - INTERVAL 3 DAY, NULL,                   NOW() - INTERVAL 5 DAY),
    (@q3, @term, 'DKA', 'SCS2314', 'practical', 2, 'Make-up practical for the session lost to the power cut',
     'rejected', 'MKA', NOW() - INTERVAL 2 DAY,
     'Friday afternoons are kept free for the second-year group projects. Please use the Tuesday practical.',
     NOW() - INTERVAL 4 DAY);

INSERT INTO timetable_schedule_request_slots (request_id, day_of_week, start_hour, duration_hours) VALUES
    (@q1, 'thu', 13, 2),
    (@q2, 'mon', 15, 1),
    (@q3, 'fri', 13, 2);
