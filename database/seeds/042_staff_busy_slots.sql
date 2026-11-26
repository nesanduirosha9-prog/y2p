-- 042_staff_busy_slots.sql — a few standing weekly commitments outside the
-- timetable, for the "Who's free" tab and the allocator. One row = one busy
-- hour (start_hour on the 24-hour clock, 8..15), so a two-hour meeting is
-- two rows. Everyone not listed is free except for the sessions they teach,
-- which AvailabilityModel adds from the timetable.
--
-- MAB's Tuesday 10-11 meeting is deliberate: seed 043 has a lecturer naming
-- MAB for a Tuesday 10-12 lab test, to show a named person going on with a
-- problem the board then flags.
--
-- Re-runnable: deletes every busy slot first.
DELETE FROM staff_busy_slots;

INSERT INTO staff_busy_slots (staff_code, day_of_week, start_hour, reason) VALUES
    ('TMF', 'mon', 8,  'MSc lecture'),
    ('TMF', 'mon', 9,  'MSc lecture'),
    ('MEM', 'wed', 13, 'Research group'),
    ('MEM', 'wed', 14, 'Research group'),
    ('MAB', 'tue', 10, 'Department meeting'),
    ('MYB', 'thu', 8,  'MSc lecture'),
    ('MYB', 'thu', 9,  'MSc lecture'),
    ('MYB', 'thu', 10, 'MSc lecture'),
    ('MAD', 'fri', 14, 'Student counselling'),
    ('MAD', 'fri', 15, 'Student counselling');
