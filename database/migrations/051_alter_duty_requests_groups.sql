-- 051_alter_duty_requests_groups.sql
-- Staff requests made from the timetable's Assign Staff bar can split a class
-- into groups, each in its own room (and, when the rooms or staff at one time
-- are not enough, at up to three different times in the same week). Each
-- group is saved as one duty_requests row; these columns tie them together.
--
--   kind        'session' = staff for a session on the timetable (its own
--                           time, or groups of it in more rooms);
--               'extra'   = an extra sitting this week at a free time.
--               Existing rows are 'session'.
--   group_id    shared by every group of one request; NULL for a request
--               that is a single group (every row before this migration).
--   group_no    1..10, the group's number within the request ("G2").
--   group_size  how many students that group seats.
--
-- A grouped request is decided as one: approving, rejecting or withdrawing
-- any group does the same to the others (DutyDecisionsController,
-- DutyRequestsController::destroy()).
ALTER TABLE duty_requests
    ADD COLUMN kind       ENUM('session','extra') NOT NULL DEFAULT 'session' AFTER category,
    ADD COLUMN group_id   CHAR(36)          NULL AFTER kind,
    ADD COLUMN group_no   TINYINT UNSIGNED  NULL AFTER group_id,
    ADD COLUMN group_size SMALLINT UNSIGNED NULL AFTER group_no,
    ADD INDEX idx_duty_requests_group (group_id),
    ADD CONSTRAINT chk_dreq_group CHECK (
        (group_id IS NULL AND group_no IS NULL)
        OR (group_id IS NOT NULL AND group_no BETWEEN 1 AND 10)
    );
