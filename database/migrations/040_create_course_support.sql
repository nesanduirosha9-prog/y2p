-- 040_create_course_support.sql
-- The Coordinator's settings for one course: the columns of the department's
-- workload spreadsheet that are NOT the list of instructors.
--   "Workload" sheet         P/T/AM: what the instructors do on the course
--   "Course Workload" sheet  lecture and coursework hours per week, number of
--                            students, and the TAL/TI lecturer with their share
--   (the matrix itself)      how many instructors the course needs
-- From these, CourseWorkloadModel::hoursFor() / talHours() work out each
-- person's hours for the semester, exactly as the spreadsheet's formulas do.
--
-- A matrix row is one COURSE of the current semester, and the rows are not
-- stored here: every course in `courses` (003) for the semester is a row.
--
-- EVERY setting column is NULL-able, and NULL means "use the default":
--   support_type      NULL = from the timetable: a lab or practical session
--                     makes it Practicals, a tutorial makes it Tutorials,
--                     anything else leaves it "Not set"
--   target_staff      NULL = CourseWorkloadModel::DEFAULT_TARGET (4)
--   lecture_hours     NULL = the weekly hours of its lecture sessions
--   coursework_hours  NULL = the weekly hours of its lab, practical and
--                     tutorial sessions
--   students          NULL = not entered yet (marking then counts 0 hours)
--   tal_code          NULL = no TAL/TI lecturer on this course
--   tal_share         the TAL's part of the lectures, 0.3 = 30 %
-- So a row exists ONLY when the Coordinator has changed something, and holds
-- only what they changed. "Reset to default" is setting the column back to
-- NULL; when every setting is NULL again the row is deleted.
--
-- support_type values (the spreadsheet's dropdown):
--   practicals          Practicals
--   tutorials           Tutorials
--   assignment_marking  Assignment Marking
--   coord_lecture       Coordination (Lecture)
--   coord_projects      Coordination (Projects)
--
-- Keyed by course_code: one settings row per course, so the natural key is
-- the course itself (no UUID needed).
-- On delete:
--   course gone        -> its settings go too (CASCADE)
--   TAL's account gone -> the course just has no TAL any more (SET NULL)
--   setter gone        -> keep the settings, forget who set them (SET NULL)
--
-- Who is on each row lives in course_support_staff (041).
--
-- The CHECKs are plain column comparisons (MariaDB 10.4 enforces those). A
-- NULL passes a CHECK, which is what "use the default" needs.
--
-- The constraints are prefixed csup_, not support_: constraint names must be
-- unique across the whole database, and support_requests (015) already has
-- fk_support_course.
CREATE TABLE course_support (
    course_code      VARCHAR(20)       NOT NULL PRIMARY KEY,
    support_type     ENUM('practicals','tutorials','assignment_marking','coord_lecture','coord_projects') NULL,
    target_staff     TINYINT UNSIGNED  NULL,
    lecture_hours    DECIMAL(3,1)      NULL,
    coursework_hours DECIMAL(3,1)      NULL,
    students         SMALLINT UNSIGNED NULL,
    tal_code         VARCHAR(12)       NULL,
    tal_share        DECIMAL(3,2)      NULL,
    set_by           VARCHAR(12)       NULL,
    set_at           TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_csup_course     FOREIGN KEY (course_code) REFERENCES courses(code) ON DELETE CASCADE,
    CONSTRAINT fk_csup_tal        FOREIGN KEY (tal_code)    REFERENCES staff(code)   ON DELETE SET NULL,
    CONSTRAINT fk_csup_set_by     FOREIGN KEY (set_by)      REFERENCES staff(code)   ON DELETE SET NULL,
    CONSTRAINT chk_csup_target    CHECK (target_staff BETWEEN 1 AND 20),
    CONSTRAINT chk_csup_lecture   CHECK (lecture_hours BETWEEN 0 AND 40),
    CONSTRAINT chk_csup_coursework CHECK (coursework_hours BETWEEN 0 AND 40),
    CONSTRAINT chk_csup_students  CHECK (students <= 2000),
    CONSTRAINT chk_csup_tal_share CHECK (tal_share > 0 AND tal_share <= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
