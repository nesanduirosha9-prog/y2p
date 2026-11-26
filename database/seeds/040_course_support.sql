-- 040_course_support.sql — the Coordinator's target headcount overrides.
--
-- Only courses whose target differs from the default have a row; every other
-- course uses CourseWorkloadModel::DEFAULT_TARGET (4). For the demo:
--   CS1102, IS1101  Lecture-only courses, so they need fewer people: 2
--   CS2201          a large lab: 5
-- (The matrix rows themselves come from timetable_sessions, seed 016; this
-- table only changes how many people a row needs.)
--
-- Re-runnable: deletes every override first.
DELETE FROM course_support;

INSERT INTO course_support (course_code, target_staff, set_by) VALUES
    ('CS1102', 2, 'MKA'),
    ('IS1101', 2, 'MKA'),
    ('CS2201', 5, 'MKA');
