-- 041_create_course_support_staff.sql
-- Who is allocated to each course for a semester: the name chips in each
-- row of the Workload matrix, and what the Staff load panel and My Workload
-- count. One row per (term, course, person).
--
-- PER TERM (Phase 8, 2026-11-28): term_id says which semester (terms, 030).
-- A new term starts with nobody on any course; people are never copied from
-- an earlier term. Only the CURRENT term is written; an archived term's rows
-- stay as they were, so its matrix can still be looked at.
--
-- The primary key (term_id, course_code, staff_code) means a person is on a
-- course at most once per term; a course has one matrix row per term, so
-- that is the whole rule.
-- idx_support_staff_staff makes "everything this person is on" fast (the
-- Staff load panel and My Workload ask that per person);
-- idx_support_staff_course serves the course foreign key.
--
-- `note` is the small role label shown in the chip tooltip ("Lab Lead").
-- `assigned_by` / `assigned_at` record which Coordinator placed them and when.
--
-- Why a table of its own and not course_staff's instructor rows: course_staff
-- also belongs to the officer's Course Details page, and
-- CourseModel::writeStaff() deletes and re-inserts every course_staff row on
-- each officer save. This table is only ever written by the Workload code,
-- so the Coordinator's allocations survive that. The Workload code then
-- keeps course_staff's 'instructor' rows equal to this table, in the same
-- transaction, because the timetable and course pages read instructors from
-- course_staff (decision D2). course_staff has no term (yet: Part 2), so it
-- mirrors the CURRENT term's rows only; publishing a new term empties those
-- instructor rows (CourseWorkloadModel::onTermPublished()).
--
-- Removing someone DELETEs their row: this table holds only the term's
-- current allocation. The event itself is written to allocation_log (048), which is
-- where history lives.
--
-- On delete:
--   term          -> refused (RESTRICT): terms are archived, never deleted
--   course gone   -> its allocations go too (CASCADE)
--   staff gone    -> CASCADE, but in practice a member with rows here is
--                    deactivated rather than deleted (StaffModel counts
--                    every FK to staff.code as history)
--   assigner gone -> keep the allocation, forget who made it (SET NULL)
CREATE TABLE course_support_staff (
    term_id     CHAR(36)    NOT NULL,
    course_code VARCHAR(20) NOT NULL,
    staff_code  VARCHAR(12) NOT NULL,
    note        VARCHAR(60) NULL,
    assigned_by VARCHAR(12) NULL,
    assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (term_id, course_code, staff_code),
    INDEX idx_support_staff_staff (staff_code),
    INDEX idx_support_staff_course (course_code),
    CONSTRAINT fk_ss_term        FOREIGN KEY (term_id)     REFERENCES terms(id)     ON DELETE RESTRICT,
    CONSTRAINT fk_ss_course      FOREIGN KEY (course_code) REFERENCES courses(code) ON DELETE CASCADE,
    CONSTRAINT fk_ss_staff       FOREIGN KEY (staff_code)  REFERENCES staff(code)   ON DELETE CASCADE,
    CONSTRAINT fk_ss_assigned_by FOREIGN KEY (assigned_by) REFERENCES staff(code)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
