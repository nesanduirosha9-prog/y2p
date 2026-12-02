-- 060_create_work_reports.sql
-- Monthly work reports (Phase 9 step 4; replaces the weekly star ratings,
-- decided 2026-11-30). Once a month an instructor lists, per course they
-- support, the work they did that month and submits it; a lecturer of the
-- course then ticks what they acknowledge and writes one comment. No ratings.
--
-- One row per term + course + instructor + month (the UNIQUE key): a report
-- is edited in place until it is evaluated.
--   status   draft      the instructor is still writing it (only they see it)
--            submitted  sent to the course's lecturers (submitted_at)
--            evaluated  a lecturer ticked the items and commented (evaluated_by,
--                       evaluated_at, comment); nothing changes after this
--   month    'YYYY-MM' of the work, from the term's first month to its term_end
--
-- 060–061: Part 1 builds the evaluations since 2026-11-30. Moved out of 050–059
-- (Part 4's block), where the timetable's schedule requests now are.
-- term_id RESTRICT, like Part 1's other term tables: a term with reports is
-- never deleted. Deleting a course or a person takes their reports with them
-- (CASCADE, as duties 046); a deleted evaluator leaves the report evaluated.
CREATE TABLE work_reports (
    id            CHAR(36)    NOT NULL PRIMARY KEY,
    term_id       CHAR(36)    NOT NULL,
    course_code   VARCHAR(20) NOT NULL,
    staff_code    VARCHAR(12) NOT NULL,
    month         CHAR(7)     NOT NULL,
    status        ENUM('draft','submitted','evaluated') NOT NULL DEFAULT 'draft',
    submitted_at  DATETIME    NULL,
    evaluated_by  VARCHAR(12) NULL,
    evaluated_at  DATETIME    NULL,
    comment       TEXT        NULL,
    created_at    TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_work_report (term_id, course_code, staff_code, month),
    KEY idx_work_reports_staff (staff_code),
    KEY idx_work_reports_course (course_code),
    CONSTRAINT fk_wr_term      FOREIGN KEY (term_id)      REFERENCES terms(id),
    CONSTRAINT fk_wr_course    FOREIGN KEY (course_code)  REFERENCES courses(code) ON DELETE CASCADE,
    CONSTRAINT fk_wr_staff     FOREIGN KEY (staff_code)   REFERENCES staff(code)   ON DELETE CASCADE,
    CONSTRAINT fk_wr_evaluator FOREIGN KEY (evaluated_by) REFERENCES staff(code)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
