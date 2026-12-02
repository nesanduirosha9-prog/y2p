-- 064_alter_schedule_requests_decision.sql
-- What the Coordinator picks when approving a schedule request (050), in the
-- Duties tab (Phase C):
--   room_code  the room every occurrence is held in
--   starts_on  the Monday of the first week it runs
-- The request then runs for `for_how_many_weeks` TEACHING weeks from
-- starts_on (a break week in between is skipped, not counted), and on each
-- of those weeks only on teaching days (AcademicCalendar: a holiday has no
-- session). The dated occurrences are worked out from the calendar, never
-- stored (ScheduleRequestModel::occurrences()).
--
-- Both stay NULL until approval; a pending, rejected or cancelled request
-- has neither. "Approved -> both set" and "starts_on is a Monday" are
-- checked in PHP (approve() sets them together). No CHECK keeps the pair
-- together: a deleted room sets room_code to NULL on its own (below).
--
-- On delete:
--   room -> keep the request, forget the room (SET NULL); the requester's
--           calendar then shows it without a room
ALTER TABLE timetable_schedule_requests
    ADD COLUMN room_code VARCHAR(20) NULL AFTER decision_note,
    ADD COLUMN starts_on DATE        NULL AFTER room_code,
    ADD INDEX idx_schedreq_room (room_code),
    ADD CONSTRAINT fk_schedreq_room FOREIGN KEY (room_code) REFERENCES rooms(code) ON DELETE SET NULL;
