-- 041_engagement_staff.sql — who supports each engagement row of the
-- Workload matrix (seeded in 040). Mirrors and extends the instructor rows of
-- 004_course_staff.sql.
--
-- Rows are found by (course_code, engagement_type), because seed 040 makes
-- new UUIDs on every run, so no id is hard-coded here. The JOIN on staff
-- skips any code that does not exist instead of failing the whole seed.
--
-- The demo is mostly full but uneven, to have something to show:
--   - four rows are short of their target (CS1101 practical 2/3, CS2202 2/3,
--     CS4401 2/3, IS3301 1/2) -> "Needs N more"; the other 13 are full
--   - MAD, MKA and MKO (8 h/week) are "heavy" and TSS (2 h) is "under-used"
--     against the 6 h median, so Suggest Rebalance has a move to offer: it
--     pairs someone at >= 1.25 x median with someone at <= 0.6 x median
--     (BAND in workload_matrix.js). That is why CS2201 practical has MKO, not
--     TSS: with TSS there, the lightest people had 5 h, nobody was
--     under-used, and the rebalance panel had nothing to suggest.
--
-- The second half of the list (marked "fill") was chosen against the
-- timetable, because Phase 2 counts an instructor as busy during every
-- session of their course: nobody added here gets a teaching clash with the
-- duties of seed 044 (including MAT's Tuesday cover) or with the people named
-- in seed 043.
--
-- The last two statements make course_staff's instructor rows match the
-- matrix exactly (decision D2: the matrix is where instructors are decided,
-- and the timetable and course pages read them from course_staff):
--   1. delete every 'instructor' row (lecturer rows are never touched),
--   2. give everyone on an engagement an 'instructor' row for its course.
-- Without step 1, an instructor added by clicking in the app would survive a
-- plain `--seed`, because seed 004 only INSERT IGNOREs and never deletes.
-- Every instructor that seed 004 lists is also on a row below, so step 1
-- loses none of them. INSERT IGNORE skips a person who is also the course's
-- lecturer (same key). course_staff belongs to Part 2's pages, so Part 2
-- knows this seed sets its instructor rows (TSS, AMD, ... appear as
-- instructors on Course Details).
--
-- Re-runnable: deletes every allocation and every instructor row first.
DELETE FROM engagement_staff;

INSERT INTO engagement_staff (engagement_id, staff_code, note, assigned_by)
SELECT e.id, v.staff, v.note, 'MKA'
FROM (
              SELECT 'CS1101' AS course, 'practical' AS type, 'MKA' AS staff, 'Lab Lead' AS note
    UNION ALL SELECT 'CS1101', 'practical',            'TMF', NULL
    UNION ALL SELECT 'CS1101', 'tutorial',             'TSS', NULL
    UNION ALL SELECT 'CS1102', 'tutorial',             'MEM', NULL
    UNION ALL SELECT 'CS1103', 'practical',            'MKA', NULL
    UNION ALL SELECT 'CS2201', 'practical',            'MAB', 'Lab Lead'
    UNION ALL SELECT 'CS2201', 'practical',            'MKO', NULL   -- was TSS; see the header (rebalance demo)
    UNION ALL SELECT 'CS2201', 'assignment_marking',   'MEQ', NULL
    UNION ALL SELECT 'CS2202', 'practical',            'MYD', NULL
    UNION ALL SELECT 'CS2202', 'practical',            'AMD', NULL
    UNION ALL SELECT 'CS2203', 'practical',            'MKO', NULL
    UNION ALL SELECT 'CS3301', 'coordination_project', 'MNA', NULL
    UNION ALL SELECT 'CS3302', 'practical',            'MAT', NULL
    UNION ALL SELECT 'CS3302', 'practical',            'MAD', NULL
    UNION ALL SELECT 'CS3303', 'assignment_marking',   'MEQ', NULL
    UNION ALL SELECT 'CS4401', 'coordination_project', 'MAB', NULL
    UNION ALL SELECT 'CS4401', 'coordination_project', 'MKO', NULL
    UNION ALL SELECT 'IS1101', 'tutorial',             'MAD', NULL
    UNION ALL SELECT 'IS1103', 'practical',            'MYB', NULL
    UNION ALL SELECT 'IS1103', 'practical',            'TMF', NULL
    UNION ALL SELECT 'IS2201', 'tutorial',             'MYB', NULL
    UNION ALL SELECT 'IS3301', 'coordination_lecture', 'MAD', NULL
    UNION ALL SELECT 'IS4401', 'coordination_project', 'MYB', NULL
    -- fill: bring every row except the four above up to its target
    UNION ALL SELECT 'CS1101', 'tutorial',             'MEM', NULL
    UNION ALL SELECT 'CS1102', 'tutorial',             'MNA', NULL
    UNION ALL SELECT 'CS1103', 'practical',            'MYD', NULL
    UNION ALL SELECT 'CS2201', 'practical',            'AMD', NULL
    UNION ALL SELECT 'CS2201', 'assignment_marking',   'MAT', NULL
    UNION ALL SELECT 'CS2203', 'practical',            'MEQ', NULL
    UNION ALL SELECT 'CS3301', 'coordination_project', 'MEM', NULL
    UNION ALL SELECT 'CS3303', 'assignment_marking',   'MNA', NULL
    UNION ALL SELECT 'IS1101', 'tutorial',             'MAT', NULL
    UNION ALL SELECT 'IS2201', 'tutorial',             'MKA', NULL
    UNION ALL SELECT 'IS4401', 'coordination_project', 'MAD', NULL
) AS v
JOIN course_engagements e ON e.course_code = v.course AND e.engagement_type = v.type
JOIN staff s ON s.code = v.staff;

DELETE FROM course_staff WHERE assignment_role = 'instructor';

INSERT IGNORE INTO course_staff (course_code, staff_code, assignment_role)
SELECT e.course_code, es.staff_code, 'instructor'
FROM engagement_staff es
JOIN course_engagements e ON e.id = es.engagement_id;
