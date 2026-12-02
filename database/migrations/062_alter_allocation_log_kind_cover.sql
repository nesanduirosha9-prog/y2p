-- 062_alter_allocation_log_kind_cover.sql
-- History's cover rows (Phase 9 step 3): "Covering for MAB (Sick leave)".
-- While a term is current they are worked out when read, from the leave
-- (AllocationLogModel::coverRows()). An archived term keeps no sessions, so
-- when it is archived they are written into the log as kind = 'cover'
-- (TermWorkload::onTermPublished() -> AllocationLogModel::freezeCovers()),
-- like every other snapshot the log keeps. how = 'cover'; staff_code is the
-- colleague who covered; the title names the person on leave.
-- (062: after the work reports, 060–061; out of the 050s, which the timetable uses.)
ALTER TABLE allocation_log
    MODIFY kind ENUM('duty','course','cover') NOT NULL;
