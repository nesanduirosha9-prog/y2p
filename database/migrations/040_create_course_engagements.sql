-- 040_create_course_engagements.sql
-- The rows of the Coordinator's Workload matrix (Workload → Courses): one row
-- per course × type of support. Each row has its own weekly hours per person
-- and its own target headcount, and a course can need more than one type
-- (CS2201 has practicals AND assignment marking), so one course can have
-- several rows here.
--
-- Why a new table and not extra columns on course_staff:
--   - course_staff is keyed by (course_code, staff_code), so it cannot hold
--     two kinds of support for the same course, nor a row that nobody has
--     been assigned to yet (a row with a target of 3 and 0 people).
--   - CourseModel::writeStaff() deletes and re-inserts every course_staff
--     row each time the officer saves a course, which would wipe any extra
--     column we added.
-- Who is on each row lives in engagement_staff (041).
--
-- `engagement_type` uses exactly the keys of WorkloadPrototypeData::ENGAGEMENTS,
-- so the matrix filter and the JS labels keep working unchanged.
-- One row per type per course (uq_engagement_course_type): the matrix shows a
-- course × type once, with a headcount, never two duplicate rows.
--
-- Keyed by a UUID (app\core\Uuid::v4()) because the id travels in URLs
-- (/workload/allocations/{id}/...) and is referenced by engagement_staff;
-- (course_code, engagement_type) is still enforced unique.
--
-- Deleting a course removes its engagements (CASCADE): a row for a course
-- that no longer exists means nothing. History is not lost, because
-- allocation_log (048) keeps its own copy of the course name.
CREATE TABLE course_engagements (
    id              CHAR(36)         NOT NULL PRIMARY KEY,
    course_code     VARCHAR(20)      NOT NULL,
    engagement_type ENUM('practical','tutorial','assignment_marking','coordination_lecture','coordination_project') NOT NULL,
    hours_per_week  DECIMAL(3,1)     NOT NULL,          -- per person, e.g. 3 or 1.5
    target_staff    TINYINT UNSIGNED NOT NULL,          -- how many people the row needs
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_engagement_course_type (course_code, engagement_type),
    CONSTRAINT fk_engagement_course FOREIGN KEY (course_code) REFERENCES courses(code) ON DELETE CASCADE,
    CONSTRAINT chk_engagement_hours  CHECK (hours_per_week > 0 AND hours_per_week <= 20),
    CONSTRAINT chk_engagement_target CHECK (target_staff BETWEEN 1 AND 20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
