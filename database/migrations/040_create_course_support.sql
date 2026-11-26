-- 040_create_course_support.sql
-- The Coordinator's setting for each row of the Workload matrix: how many
-- instructors a course needs (its target headcount).
--
-- A matrix row is one COURSE, and it is not stored here: the rows come from
-- the Timetable Officer's timetable_sessions (005). A course appears in the
-- matrix when it has sessions this semester, and its session type and weekly
-- hours are read from those sessions:
--   session type  the course's Practical, Lab or Tutorial sessions (a course
--                 has only one of the three), or Lecture if it has none
--   hours         the weekly hours of those sessions, per instructor
-- So the only thing the Coordinator decides about a row is the target, and
-- that is all this table holds.
--
-- A row exists ONLY when the Coordinator has changed the target. No row
-- means the default, CourseWorkloadModel::DEFAULT_TARGET (4). Storing only
-- the exceptions is what makes the default easy to change: edit that one
-- constant and every course still on the default follows; "reset to
-- default" is just deleting the row.
--
-- Keyed by course_code: one setting per course, so the natural key is the
-- course itself (no UUID needed). If the officer deletes the course, its
-- setting goes with it (CASCADE). If the Coordinator who set it is removed,
-- the setting stays and only "set by" is forgotten (SET NULL).
--
-- Who is on each row lives in course_support_staff (041).
--
-- The constraints are prefixed csup_, not support_: constraint names must be
-- unique across the whole database, and support_requests (015) already has
-- fk_support_course.
CREATE TABLE course_support (
    course_code  VARCHAR(20)      NOT NULL PRIMARY KEY,
    target_staff TINYINT UNSIGNED NOT NULL,
    set_by       VARCHAR(12)      NULL,
    set_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_csup_course FOREIGN KEY (course_code) REFERENCES courses(code) ON DELETE CASCADE,
    CONSTRAINT fk_csup_set_by FOREIGN KEY (set_by)      REFERENCES staff(code)   ON DELETE SET NULL,
    CONSTRAINT chk_csup_target CHECK (target_staff BETWEEN 1 AND 20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
