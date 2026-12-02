-- 066_alter_courses_taught_with.sql
-- Twin courses: an SCS course taught together with an IS course (ENH1303 with
-- EN1203, SCS2301 with IS2201, ...). The time table prints their shared class
-- once, and timetable_sessions can hold it only once (its key is room, day,
-- hour), so it is stored under the IS code. Before this, the SCS twin had no
-- sessions at all: the CS grid missed the class, the CS students looked free
-- in it, and the twin's staff had nothing on their calendar.
--
--   courses.taught_with  on the SCS twin: the course whose sessions it shares
--                        (NULL for every other course). A course can't be
--                        its own twin. Renaming the IS course follows it;
--                        deleting it leaves the twin with NULL.
--
--   course_sessions      a view: every session once per course that attends
--                        it. The stored rows as they are, plus each twin's
--                        copy of its partner's rows, with the twin's code,
--                        department and year. row_course is the course the
--                        row is stored under (the one to edit).
-- Queries that ask "the sessions of course X" or "the classes of year Y in
-- department D" read course_sessions. Queries about a room read
-- timetable_sessions: a room holds the shared class once.
-- (066: after Phase C2's 065.)
ALTER TABLE courses
    ADD COLUMN taught_with VARCHAR(20) NULL AFTER semester,
    ADD CONSTRAINT fk_courses_taught_with FOREIGN KEY (taught_with) REFERENCES courses(code)
        ON DELETE SET NULL ON UPDATE CASCADE,
    ADD CONSTRAINT chk_courses_not_own_twin CHECK (taught_with IS NULL OR taught_with <> code);

CREATE VIEW course_sessions AS
    SELECT ts.course_code, ts.course_code AS row_course,
           ts.room_code, ts.day_of_week, ts.start_hour, ts.duration_hours, ts.session_type,
           ts.department, ts.semester, ts.year_of_study
    FROM timetable_sessions ts
    UNION ALL
    SELECT twin.code, ts.course_code,
           ts.room_code, ts.day_of_week, ts.start_hour, ts.duration_hours, ts.session_type,
           twin.department, ts.semester, twin.year_of_study
    FROM timetable_sessions ts
    JOIN courses twin ON twin.taught_with = ts.course_code;
