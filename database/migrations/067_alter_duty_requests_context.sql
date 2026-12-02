-- 067_alter_duty_requests_context.sql
-- What the sender chose in the Assign Staff popup that the Coordinator
-- needs to judge a request from the timetable (Part 1, staff-request audit):
--
--   seating        'full' or 'half': the seats each group's room was counted
--                  with. Half seats (spaced seating, for an assessment) is
--                  the popup's "Auto from seats · Half seats"; a typed number
--                  of groups always counts full seats. NULL for a request
--                  sent before this migration, from the older panel, or
--                  with Groups = 1 (the class's own room: seats don't count).
--   session_day    the timetable session the sender clicked ('mon' … 'fri')
--   session_start  and its start hour. With course_code they find the
--                  session in course_sessions (066), so the Duties tab can
--                  say "the Tue 8 AM session", and, when the request's own
--                  period or room differs from the session's ("staff 7–10
--                  for the 8–10 session", "in E402: E401 was taken"), why.
--                  For an extra sitting it is the session it was asked from.
--                  NULL only for a request sent before this migration or
--                  from the older panel.
--
-- group_size (051) is now saved for a single-group request too (the class
-- size); 051's CHECK only ties group_id and group_no, so it needs no change.
--
-- Plain columns, no foreign key: a timetable session is keyed by its room,
-- day and hour (005), and the timetable can be edited after the request is
-- sent. A session that has gone simply isn't found, and the tab shows the
-- request without the comparison.
ALTER TABLE duty_requests
    ADD COLUMN seating       ENUM('full','half') NULL AFTER group_size,
    ADD COLUMN session_day   ENUM('mon','tue','wed','thu','fri') NULL AFTER seating,
    ADD COLUMN session_start TINYINT NULL AFTER session_day,
    ADD CONSTRAINT chk_dreq_session CHECK (
        (session_day IS NULL AND session_start IS NULL)
        OR (session_day IS NOT NULL AND session_start BETWEEN 0 AND 23)
    );
