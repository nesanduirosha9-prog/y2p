-- 043_create_staff_busy_slots.sql
-- Weekly hours a member is NOT available for duties, for reasons the
-- timetable does not know about: a postgraduate class they attend, a standing
-- meeting, a counselling hour. Used by the "Who's free" tab and by the
-- allocator's rule that a person must be free for every hour of a duty.
--
-- Stored as BUSY slots, not free slots (the spreadsheet kept TRUE/FALSE for
-- every slot). With busy slots:
--   - a new member is free by default and has no rows at all,
--   - only the exceptions are stored (a few rows per person, not 40),
--   - "is X free on Tue 10-11?" is just "is there no row?".
-- AvailabilityModel still hands the page the FREE slots per weekday, which is
-- the shape the JS already expects.
--
-- Timetable sessions a member teaches are added on top at read time from
-- timetable_sessions + course_staff. They are never copied in here, so this
-- table cannot drift out of step when the officer moves a session.
--
-- One row = one busy hour. A two-hour meeting is two rows (start_hour 13 and
-- 14). start_hour is one of the eight one-hour slots of the teaching day
-- (DutyModel::SLOTS / SLOT_HOURS): 8..11 ('8-9' ... '11-12') and 13..16
-- ('1-2' ... '4-5'), on the 24-hour clock like timetable_sessions. 12 is the
-- 12-1 PM lunch break, which is never a slot (chk_busy_hour). day_of_week
-- uses the same ENUM as timetable_sessions, so the two can be compared
-- directly.
--
-- The primary key (staff_code, day_of_week, start_hour) means the same hour
-- cannot be stored twice for one person. If the member is removed, their busy
-- slots go too (CASCADE).
CREATE TABLE staff_busy_slots (
    staff_code  VARCHAR(12) NOT NULL,
    day_of_week ENUM('mon','tue','wed','thu','fri') NOT NULL,
    start_hour  TINYINT     NOT NULL,             -- 8 = 8-9 ... 16 = 4-5, never 12
    reason      VARCHAR(80) NULL,                 -- shown on the Who's free grid
    PRIMARY KEY (staff_code, day_of_week, start_hour),
    CONSTRAINT fk_busy_staff FOREIGN KEY (staff_code) REFERENCES staff(code) ON DELETE CASCADE,
    CONSTRAINT chk_busy_hour CHECK (start_hour BETWEEN 8 AND 16 AND start_hour <> 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
