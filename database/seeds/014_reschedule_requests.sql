-- 014_reschedule_requests.sql — a demo reschedule request against a real
-- seeded session: SCS1308's Tue 10:00 lecture in S104 (seed 005), moved to
-- Thu 15:00 in weeks 5 and 6. requested_by must be academic_rank='senior'
-- (DKF, the course's lead lecturer, seed 004); confirmed_by must be
-- position='coordinator' (MKA). Both are enforced at the app layer, matching
-- the EER's Requests/Confirms.
-- Thu 15-17 is free for S104, for both SCS1308 lecturers (DKF, NNE) and for
-- the whole first year (the only such two hours in the week). The schedule
-- requests in seed 050 are in other years.

DELETE FROM reschedule_requests;

INSERT INTO reschedule_requests (id, room_code, day_of_week, start_hour, requested_by_code, confirmed_by_code, requested_day, requested_start_hour, target_weeks, status) VALUES
    (UUID(), 'S104', 'tue', 10, 'DKF', 'MKA', 'thu', 15, '5,6', 'confirmed');
