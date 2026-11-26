-- 042_create_allocation_pauses.sql
-- "Temporarily paused" members: the spreadsheet's NameLists column H. A
-- paused member is still an active account and keeps the allocations they
-- already have, but gets no NEW course allocations or duties for a while
-- (exam period, study leave, a heavy research month). The matrix shows them
-- with a "paused" badge and the allocator skips them.
--
-- A row exists = paused; deleting the row resumes them. That is why
-- staff_code alone is the primary key: a person is either paused or not, so
-- there is at most one row each, and no separate on/off column to keep in
-- step.
--
-- Not the same as staff.status = 'inactive' (023). That is a deactivated
-- account: they cannot log in and are taken off everything. A pause is a
-- short, reversible Workload setting only the Coordinator changes.
--
-- `reason` is optional free text shown in the badge tooltip.
-- `paused_by` / `paused_at` record which Coordinator paused them and when.
--
-- On delete:
--   staff gone  -> the pause goes too (CASCADE)
--   pauser gone -> keep the pause, forget who set it (SET NULL)
CREATE TABLE allocation_pauses (
    staff_code VARCHAR(12)  NOT NULL PRIMARY KEY,
    reason     VARCHAR(120) NULL,
    paused_by  VARCHAR(12)  NULL,
    paused_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_pause_staff FOREIGN KEY (staff_code) REFERENCES staff(code) ON DELETE CASCADE,
    CONSTRAINT fk_pause_by    FOREIGN KEY (paused_by)  REFERENCES staff(code) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
