-- 049_create_duty_request_dates.sql
-- The dates a duty request (044) asks for: the ones the sender ticked in the
-- Assign Staff panel, each a date the request's timetable session runs on
-- (e.g. Tue 1 Dec and Tue 15 Dec, skipping the 8th). One row per date.
-- Approving the request creates one duty per row (046).
--
-- The primary key (request_id, duty_date) means a date is listed once per
-- request. When a request is deleted its dates go too (CASCADE); a request is
-- normally never deleted, only its status changes.
--
-- (049 was Part 1's last free number. It had been pencilled in for an
-- optional leave-cover feature that was never needed; the dates of a request
-- are its use, decided 2026-11-28.)
CREATE TABLE duty_request_dates (
    request_id CHAR(36) NOT NULL,
    duty_date  DATE     NOT NULL,
    PRIMARY KEY (request_id, duty_date),
    CONSTRAINT fk_drd_request FOREIGN KEY (request_id) REFERENCES duty_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
