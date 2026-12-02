-- 065_alter_duties_schedule_request.sql
-- Phase C2: an approved schedule request (050, 064) becomes real duties.
--
-- On approval, each dated session of the request (ScheduleRequestModel::
-- occurrences(): N teaching weeks from starts_on, teaching days only) is
-- saved as one `duties` row that points back at the request. From then on
-- those rows ARE the request's sessions: the board staffs and cancels them
-- like every other duty, and the requester's busy time, the room booking
-- and the staff calendar read them (ScheduleRequestModel::approvedBetween()).
-- Cancelling one week deletes that week's row, so the session is gone
-- everywhere at once.
--
--   duties.schedule_request_id         the request a duty was made from;
--                                      NULL for a hand-made duty or one from a
--                                      duty request (duties.request_id, 044).
--                                      A duty has at most one of the two.
--   timetable_schedule_request_staff   the instructors the requester named
--                                      (optional; the course's instructors
--                                      this term). They go on every week's
--                                      duty as 'requested', like a duty
--                                      request's named staff (045).
--
-- On delete:
--   request -> its duties stay as plain duties (SET NULL), as with
--              duties.request_id; its named staff go (CASCADE)
--   staff   -> they are no longer named (CASCADE)
ALTER TABLE duties
    ADD COLUMN schedule_request_id CHAR(36) NULL AFTER request_id,
    ADD INDEX idx_duties_schedreq (schedule_request_id, duty_date),
    ADD CONSTRAINT fk_duty_schedreq FOREIGN KEY (schedule_request_id)
        REFERENCES timetable_schedule_requests(id) ON DELETE SET NULL,
    ADD CONSTRAINT chk_duty_one_source CHECK (request_id IS NULL OR schedule_request_id IS NULL);

CREATE TABLE timetable_schedule_request_staff (
    request_id CHAR(36)    NOT NULL,
    staff_code VARCHAR(12) NOT NULL,
    PRIMARY KEY (request_id, staff_code),
    INDEX idx_schedreq_staff_code (staff_code),
    CONSTRAINT fk_srs_request FOREIGN KEY (request_id) REFERENCES timetable_schedule_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_srs_staff   FOREIGN KEY (staff_code) REFERENCES staff(code)                    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
