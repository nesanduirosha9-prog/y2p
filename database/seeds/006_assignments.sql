-- 006_assignments.sql — a handful of demo weekly-topic rows (EER
-- `Assignment`) for a couple of sessions, showing the 1:N relationship to
-- timetable_sessions (one row per week of term, not one per session).

INSERT IGNORE INTO assignments (room_code, day_of_week, start_hour, week_num, title) VALUES
    ('LABA',     'mon', 8, 1, 'The shell and system calls'),
    ('LABA',     'mon', 8, 2, 'Processes and fork()'),
    ('LABA',     'mon', 8, 3, 'Threads and synchronisation'),
    ('S104',     'tue', 10, 1, 'Asymptotic notation'),
    ('S104',     'tue', 10, 2, 'Divide and conquer');
