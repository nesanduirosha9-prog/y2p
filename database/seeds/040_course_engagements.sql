-- 040_course_engagements.sql — demo rows for the Workload matrix: which
-- kinds of support each seeded course needs, with the weekly hours per
-- person and the target headcount. Every seeded course is semester 1, the
-- current semester in the fixture calendar, so all of them appear.
--
-- Some courses have two rows (CS1101 practicals + tutorials, CS2201
-- practicals + assignment marking) to show that a course can need more than
-- one type of support. Who is on each row is seeded in 041.
--
-- Re-runnable: deletes every engagement first. That also removes the
-- allocations in engagement_staff (ON DELETE CASCADE), which seed 041 then
-- re-creates. The ids are fresh UUID()s on every run, so seed 041 finds the
-- rows by (course_code, engagement_type) instead of by id.
DELETE FROM course_engagements;

INSERT INTO course_engagements (id, course_code, engagement_type, hours_per_week, target_staff) VALUES
    (UUID(), 'CS1101', 'practical',            3, 3),
    (UUID(), 'CS1101', 'tutorial',             2, 2),
    (UUID(), 'CS1102', 'tutorial',             2, 2),
    (UUID(), 'CS1103', 'practical',            3, 2),
    (UUID(), 'CS2201', 'practical',            3, 3),
    (UUID(), 'CS2201', 'assignment_marking',   2, 2),
    (UUID(), 'CS2202', 'practical',            3, 3),
    (UUID(), 'CS2203', 'practical',            3, 2),
    (UUID(), 'CS3301', 'coordination_project', 2, 2),
    (UUID(), 'CS3302', 'practical',            3, 2),
    (UUID(), 'CS3303', 'assignment_marking',   2, 2),
    (UUID(), 'CS4401', 'coordination_project', 2, 3),
    (UUID(), 'IS1101', 'tutorial',             2, 2),
    (UUID(), 'IS1103', 'practical',            3, 2),
    (UUID(), 'IS2201', 'tutorial',             2, 2),
    (UUID(), 'IS3301', 'coordination_lecture', 1, 2),
    (UUID(), 'IS4401', 'coordination_project', 2, 2);
