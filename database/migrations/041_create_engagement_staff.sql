-- 041_create_engagement_staff.sql
-- Who is allocated to each row of the Workload matrix for the semester: one
-- row per (engagement, person). These are the name chips in each matrix row,
-- and what the Staff load panel and My Workload count.
--
-- The primary key (engagement_id, staff_code) means a person can be on a row
-- at most once. The same person CAN be on two rows of one course (CS1101
-- practicals and CS1101 tutorials), because those are different engagements.
-- idx_engagement_staff_staff makes "everything this person is on" fast (the
-- Staff load panel and My Workload ask that per person).
--
-- `note` is the small role label shown in the chip tooltip ("Lab Lead").
-- `assigned_by` / `assigned_at` record which Coordinator placed them and when.
--
-- Removing someone DELETEs their row: this table holds only the CURRENT
-- allocation. The event itself is written to allocation_log (048), which is
-- where history lives.
--
-- On delete:
--   engagement gone -> its allocations go too (CASCADE)
--   staff gone      -> CASCADE, but in practice a member with rows here is
--                      deactivated rather than deleted (StaffModel counts
--                      every FK to staff.code as history)
--   assigner gone   -> keep the allocation, forget who made it (SET NULL)
--
-- Kept in step with course_staff (instructor rows) by the Workload code in the
-- same transaction, because the timetable and course pages read instructors
-- from course_staff.
CREATE TABLE engagement_staff (
    engagement_id CHAR(36)    NOT NULL,
    staff_code    VARCHAR(12) NOT NULL,
    note          VARCHAR(60) NULL,
    assigned_by   VARCHAR(12) NULL,
    assigned_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (engagement_id, staff_code),
    INDEX idx_engagement_staff_staff (staff_code),
    CONSTRAINT fk_es_engagement  FOREIGN KEY (engagement_id) REFERENCES course_engagements(id) ON DELETE CASCADE,
    CONSTRAINT fk_es_staff       FOREIGN KEY (staff_code)    REFERENCES staff(code)            ON DELETE CASCADE,
    CONSTRAINT fk_es_assigned_by FOREIGN KEY (assigned_by)   REFERENCES staff(code)            ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
