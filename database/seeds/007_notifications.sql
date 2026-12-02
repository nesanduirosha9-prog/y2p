-- 007_notifications.sql — sample notification feed. Ids are captured into
-- session variables so 008_notification_recipients.sql (run right after, on
-- the same connection within migrate.php) can attach recipients to them
-- without a second lookup. Re-runnable: clears both tables first (no
-- natural key to upsert a UUID on), then rebuilds.
-- The text matches the seeded data: Semester 2 2025/26 (current), its
-- courses, rooms and lecturers (seeds 003–005) and its calendar (043).

DELETE FROM notification_recipients;
DELETE FROM notifications;

SET @notif_timetable_updated = UUID();
SET @notif_lecturer_added    = UUID();
SET @notif_venue_conflict    = UUID();
SET @notif_new_semester      = UUID();
SET @notif_vacation          = UUID();

INSERT INTO notifications (id, type, title, body, created_at) VALUES
    (@notif_timetable_updated, 'info',    'Timetable Updated',       'IS2211 now has a tutorial on Mondays, 3:00–4:00 PM, for 4 weeks (schedule request approved by the Coordinator).', NOW() - INTERVAL 3 DAY),
    (@notif_lecturer_added,    'success', 'Lead Lecturer Assigned',  'Mr. Amod Pathirana is the lead lecturer of IS4116 — Business Intelligence Systems.',                              NOW() - INTERVAL 2 HOUR),
    (@notif_venue_conflict,    'warning', 'Venue Conflict Detected', 'S203 is already booked on Monday, 10:00 AM–12:00 PM, for the IS1210 lecture. The second booking was refused.',  NOW() - INTERVAL 1 DAY),
    (@notif_new_semester,      'info',    'Next Semester Draft',     'The Semester 1, 2026/27 timetable is a draft. Teaching starts on 19 April 2027; finalise it before then.',    NOW() - INTERVAL 2 DAY),
    (@notif_vacation,          'info',    'Christmas Vacation',      'No classes from 21 December 2026 to 3 January 2027. Teaching resumes on Monday, 4 January.',                   NOW() - INTERVAL 10 MINUTE);
