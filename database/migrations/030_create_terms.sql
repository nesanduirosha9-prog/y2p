-- 030_create_terms.sql
-- One row per SEMESTER TERM: one semester of one academic year, which is also
-- one version of the timetable ("Semester 1 2026/27"). Everything that
-- belongs to a semester points at its term, so a new semester gets new rows
-- and the old semester's rows are never overwritten
-- (implementation/TERMS-PROPOSAL.md).
--
-- OWNER: Part 2 (Timetable). Part 1 (Workload) created this table first, as a
-- stand-in, so Workload could give its own tables a term_id (migrations 040,
-- 041, 044, 046, 048). It is number 030, the first of Part 2's block, so it
-- runs before them. Part 2 takes it over and builds the screens (New
-- timetable, Start from, Send for approval, Approve). If Part 2 edits 005 so
-- timetable sessions reference a term, this CREATE must move to a file that
-- runs before 005.
--
-- The life of a term (status):
--   draft             the officer is building it; only the officer edits it,
--                     the Coordinators and the In-Charge may look at it
--   pending_approval  sent for approval; locked except for its dates
--   published         the CURRENT term: every page uses it
--   archived          a past term: read only, for everybody, for ever
-- Publishing (TermModel::publish(), called by Part 2's Approve) turns the old
-- published term into archived and this one into published, in one
-- transaction.
--
-- At most ONE published term: is_current is 1 for the published term and NULL
-- for every other. A UNIQUE key allows any number of NULLs but only one 1, so
-- the database itself refuses a second published term. It is a generated
-- column (PERSISTENT = stored, so it can be indexed): nobody writes it, it
-- always follows status.
--
-- start_date is the Monday of week 1; the term runs `weeks` teaching weeks, so
-- its last teaching day is the Friday of the final week
-- (start_date + weeks*7 - 3 days, TermModel::end()).
--
-- Keyed by a UUID: (academic_year, semester) is also unique, but the id is
-- what every other table stores, so a corrected year label never has to be
-- copied into them.
-- On delete: terms are never deleted (archived instead), and the Workload
-- tables refuse it anyway (their term_id foreign keys are RESTRICT).
--   copied_from term gone -> just "built from scratch" (SET NULL)
--   a staff account gone  -> who created / sent / approved it is unknown (SET NULL)
CREATE TABLE terms (
    id             CHAR(36)         NOT NULL PRIMARY KEY,
    academic_year  CHAR(7)          NOT NULL,
    semester       TINYINT UNSIGNED NOT NULL,
    start_date     DATE             NOT NULL,
    weeks          TINYINT UNSIGNED NOT NULL DEFAULT 15,
    status         ENUM('draft','pending_approval','published','archived') NOT NULL DEFAULT 'draft',
    is_current     TINYINT AS (IF(status = 'published', 1, NULL)) PERSISTENT,
    copied_from_id CHAR(36)         NULL,
    created_by     VARCHAR(12)      NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    submitted_by   VARCHAR(12)      NULL,
    submitted_at   DATETIME         NULL,
    decided_by     VARCHAR(12)      NULL,
    published_at   DATETIME         NULL,
    return_reason  VARCHAR(255)     NULL,
    UNIQUE KEY uq_terms_year_semester (academic_year, semester),
    UNIQUE KEY uq_terms_one_current (is_current),
    CONSTRAINT fk_term_copied_from FOREIGN KEY (copied_from_id) REFERENCES terms(id)   ON DELETE SET NULL,
    CONSTRAINT fk_term_created_by  FOREIGN KEY (created_by)     REFERENCES staff(code) ON DELETE SET NULL,
    CONSTRAINT fk_term_submitted   FOREIGN KEY (submitted_by)   REFERENCES staff(code) ON DELETE SET NULL,
    CONSTRAINT fk_term_decided     FOREIGN KEY (decided_by)     REFERENCES staff(code) ON DELETE SET NULL,
    CONSTRAINT chk_term_semester   CHECK (semester IN (1, 2)),
    CONSTRAINT chk_term_weeks      CHECK (weeks BETWEEN 1 AND 30),
    CONSTRAINT chk_term_monday     CHECK (WEEKDAY(start_date) = 0),
    CONSTRAINT chk_term_year       CHECK (academic_year REGEXP '^[0-9]{4}/[0-9]{2}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
