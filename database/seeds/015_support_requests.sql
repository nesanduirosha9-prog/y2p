-- 015_support_requests.sql — demo rows matching the shapes already designed
-- in app/views/instructor/requests.php, on courses the requester instructs
-- this term (Semester 2 2025/26, seed 041); the labs are the courses' real
-- practical rooms (seed 005).

DELETE FROM support_requests;

INSERT INTO support_requests (id, course_code, requested_by_code, support_type, preferred_staff_code, notes, status) VALUES
    (UUID(), 'IS1210',  'TMF', 'lab_assistant',     NULL,  'Need one more assistant for the Friday 1:00 PM practical in LABC.', 'pending'),
    (UUID(), 'SCS1312', 'TMF', 'technical_support', 'MKA', 'Help setting up the lab machines in LABA to LABE before Monday''s practical.', 'approved');
