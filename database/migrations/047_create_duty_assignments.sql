-- 047_create_duty_assignments.sql
-- Who is on each duty, and HOW they got there. These are the name chips on
-- each card of the "This week" board, and the junior staff member's
-- "My duties" list on My Workload.
--
-- `how` records the route onto the duty:
--   auto         picked by the allocator (lowest load, free, not on leave)
--   requested    named by the lecturer on the duty request
--   manual       added by hand by the Coordinator
--   cover        swapped in for someone on leave (the cover named on that
--                leave day)
--   replacement  picked after someone was taken off the duty
-- `note` is the human reason shown in the tooltip and in History ("named by
-- DEP", "covering MKO (Sick leave)"). `how` and `note` are copied into
-- allocation_log (048) when the row is written, so History keeps them after
-- this row is gone.
--
-- The primary key (duty_id, staff_code) stops the same person being on one
-- duty twice. It does NOT stop one person being on two duties at the same
-- time: that clash rule needs both duties' dates and hours, so the allocator
-- in PHP checks it (and a Coordinator may still add someone by hand on
-- purpose). idx_duty_assignments_staff serves "all duties of this person"
-- (load per week, My duties, clash checks).
--
-- Taking someone off a duty DELETEs their row: this table holds only the
-- current assignment, and the removal is written to allocation_log.
--
-- On delete:
--   duty gone     -> its assignments go too (CASCADE)
--   staff gone    -> CASCADE (in practice members are deactivated instead)
--   assigner gone -> keep the assignment, forget who made it (SET NULL)
CREATE TABLE duty_assignments (
    duty_id     CHAR(36)     NOT NULL,
    staff_code  VARCHAR(12)  NOT NULL,
    how         ENUM('auto','requested','manual','cover','replacement') NOT NULL,
    note        VARCHAR(255) NULL,
    assigned_by VARCHAR(12)  NULL,
    assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (duty_id, staff_code),
    INDEX idx_duty_assignments_staff (staff_code),
    CONSTRAINT fk_da_duty  FOREIGN KEY (duty_id)     REFERENCES duties(id)  ON DELETE CASCADE,
    CONSTRAINT fk_da_staff FOREIGN KEY (staff_code)  REFERENCES staff(code) ON DELETE CASCADE,
    CONSTRAINT fk_da_by    FOREIGN KEY (assigned_by) REFERENCES staff(code) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
