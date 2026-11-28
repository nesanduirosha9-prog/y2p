-- 048_create_allocation_log.sql
-- Every allocation event, append-only: the History tab of the Workload page.
-- One row per person per event: "MAB was allocated to CS2201 (Lab)",
-- "TSS was auto-allocated to the Data Structures Lab Test on 3 Dec",
-- "MKO was removed (on leave), covered by MAT".
--
-- Append-only: the application only ever INSERTs here, never UPDATEs or
-- DELETEs (the only DELETE is in the demo seed, to make it re-runnable). The
-- current-state tables (course_support_staff, duty_assignments) are free to
-- delete rows because the event that changed them is written here in the
-- same transaction.
--
-- Snapshots instead of joins: course name, lecturer code and name, title and
-- hours are COPIED into each row, and there is deliberately NO foreign key to
-- courses or duties (duty_id is a plain column, kept only for the integrity
-- check that every current duty assignment has a log row). So History still
-- reads correctly after a course or a duty is deleted, renamed or retimed,
-- or the officer changes a course's sessions. staff_code does have an FK,
-- because a member with history is never deleted, only deactivated.
--
-- What the columns mean for each kind:
--   kind = 'course'  a matrix change.  how = allocated (semester start)
--                    | added | removed.  title = the course's type
--                    at that moment ("Practicals"), event_date = the day it
--                    happened, start_hour/duration_hours NULL.
--   kind = 'duty'    a duty change.    how = auto | requested | manual |
--                    cover | replacement | removed | cancelled (the
--                    duty_assignments.how values, plus removed, plus
--                    cancelled: the Coordinator cancelled an upcoming duty
--                    and the duty itself was deleted, one row per person who
--                    was on it). title = the duty title,
--                    event_date = the DUTY's date (so History groups it by
--                    the week it happens in), duty_id and hours set.
-- `note` is the human reason ("covering MAB (Sick leave)", "account
-- deactivated"). `actor_code` is who did it (NULL for a system action).
--
-- `occurred_at` is when the row was written, to the MICROSECOND
-- (TIMESTAMP(6)). One action often writes several rows in the same second,
-- e.g. a move logs "removed" and then "added", so a whole-second timestamp
-- could not say which came first. Each record() call is its own INSERT
-- statement, and MariaDB takes CURRENT_TIMESTAMP(6) per statement, so rows
-- written one after another get increasing times. Ordering by occurred_at
-- therefore replays events in the order the code wrote them.
--
-- PER TERM (Phase 8, 2026-11-28): term_id is the semester the event belongs
-- to (terms, 030), and term_label a copy of its name at that moment
-- ("Semester 1 2026/27"), like the other snapshots. History shows one term at
-- a time, by term_id. The FK to terms is safe for an append-only log: terms
-- are never deleted (RESTRICT says so).
--
-- This is the workload domain's own history. It is not the department-wide
-- activity log (Part 3's audit_log / AuditService, which records who did what
-- across the whole system); the write endpoints call that too once it exists.
--
-- Keyed by a UUID: two events can be identical in every column.
-- idx_alog_term (term_id, event_date) serves History (one term, by date),
-- idx_alog_date the week/month filters, idx_alog_staff the "group by staff
-- member" view and My Workload's history.
--
-- On delete:
--   term       -> refused (RESTRICT)
--   staff gone -> CASCADE (in practice members with history are deactivated)
--   actor gone -> keep the event, forget who did it (SET NULL)
CREATE TABLE allocation_log (
    id             CHAR(36)     NOT NULL PRIMARY KEY,
    occurred_at    TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    term_id        CHAR(36)     NOT NULL,
    term_label     VARCHAR(30)  NOT NULL,
    kind           ENUM('duty','course') NOT NULL,
    event_date     DATE         NOT NULL,
    staff_code     VARCHAR(12)  NOT NULL,
    how            ENUM('allocated','added','removed','auto','requested','manual','cover','replacement','cancelled') NOT NULL,
    note           VARCHAR(255) NULL,
    course_code    VARCHAR(20)  NOT NULL,
    course_name    VARCHAR(150) NOT NULL,
    lecturer_code  VARCHAR(12)  NULL,
    lecturer_name  VARCHAR(120) NULL,
    title          VARCHAR(150) NOT NULL,
    start_hour     TINYINT      NULL,
    duration_hours TINYINT      NULL,
    duty_id        CHAR(36)     NULL,
    actor_code     VARCHAR(12)  NULL,
    INDEX idx_alog_term (term_id, event_date),
    INDEX idx_alog_date (event_date),
    INDEX idx_alog_staff (staff_code),
    CONSTRAINT fk_alog_term  FOREIGN KEY (term_id)    REFERENCES terms(id)   ON DELETE RESTRICT,
    CONSTRAINT fk_alog_staff FOREIGN KEY (staff_code) REFERENCES staff(code) ON DELETE CASCADE,
    CONSTRAINT fk_alog_actor FOREIGN KEY (actor_code) REFERENCES staff(code) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
