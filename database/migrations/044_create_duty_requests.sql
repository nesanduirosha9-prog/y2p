-- 044_create_duty_requests.sql
-- A request for support staff for a timetable session: the spreadsheet's
-- Request sheet. Sent from the "Assign Staff" panel on the staff timetable
-- (click a session), listed at the top of the Coordinator's Workload → Duties
-- tab, and either approved (duties are created and people allocated) or
-- rejected. There is no separate "support request": asking for more people
-- for a session is always a duty request.
--
-- WHO sends it (decided 2026-11-28): the course's lecturers, or the course's
-- instructors ON BEHALF of the lecturer in charge.
--   requester_code  the lecturer the request is for (the lecturer in charge);
--                   the board shows it as "Requested by"
--   sent_by_code    who actually sent it: the lecturer themself, or an
--                   instructor of the course. Both are told the decision.
--
-- WHAT it is for: `category`, picked from the session's type and changeable:
--   practical   extra people for a lab or practical session
--   tutorial    extra people for a tutorial session
--   assessment  an in-class assessment, lab test, viva or invigilation
--
-- WHEN: the session's time (start_hour, duration_hours) on the DATES the
-- sender ticked, one or several, each a date that session runs on. The dates
-- are rows in duty_request_dates (049). Approving creates one `duties` row
-- per date (046), so the request itself is never edited into a duty; it
-- stays here as the record of what was asked for.
--
-- `headcount` is the TOTAL number of people needed per date, including anyone
-- the sender named. Named people are rows in duty_request_staff (045).
--
-- Times are whole hours on the 24-hour clock, the same as timetable_sessions,
-- and follow the same teaching day (DutyModel): start at 8:00 or later, end by
-- 17:00, and never run through the 12-1 PM lunch break (chk_dreq_hours).
-- "Not on a weekend", "not in the past" and "a date that session runs on"
-- need the calendar and the timetable, so PHP checks them.
--
-- `status`:
--   pending    waiting for the Coordinator (the only state the Duties tab lists)
--   approved   duties were created from it
--   rejected   the Coordinator said no (decision_note says why)
--   cancelled  the sender (or the lecturer) withdrew it while it was pending
-- decided_by / decided_at / decision_note record the Coordinator's answer.
--
-- PER TERM (Phase 8, 2026-11-28): term_id is the semester the request was
-- sent in (terms, 030). Its dates already fall inside that term, but the
-- column makes "this term's requests" a plain filter, and lets an archived
-- term be read by id. Only the current term's requests are listed and
-- approved; publishing a new term cancels the old term's pending ones.
-- idx_duty_requests_term (term_id, status) serves the Coordinator's list
-- ("pending, this term"); idx_duty_requests_course serves "the requests for
-- this course" in the panel.
--
-- Keyed by a UUID: two requests can be identical in every column (the same
-- lab test asked for twice), so there is no natural key.
--
-- On delete:
--   term                      -> refused (RESTRICT): terms are never deleted
--   requester / course gone   -> the request goes too (CASCADE)
--   sender / room gone        -> keep the request, forget them (SET NULL)
--   deciding Coordinator gone -> keep the decision, forget who (SET NULL)
CREATE TABLE duty_requests (
    id             CHAR(36)         NOT NULL PRIMARY KEY,
    term_id        CHAR(36)         NOT NULL,
    requester_code VARCHAR(12)      NOT NULL,
    sent_by_code   VARCHAR(12)      NULL,
    course_code    VARCHAR(20)      NOT NULL,
    category       ENUM('practical','tutorial','assessment') NOT NULL,
    title          VARCHAR(150)     NOT NULL,
    room_code      VARCHAR(20)      NULL,
    start_hour     TINYINT          NOT NULL,
    duration_hours TINYINT          NOT NULL DEFAULT 1,
    headcount      TINYINT UNSIGNED NOT NULL,
    note           VARCHAR(255)     NULL,
    status         ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    decided_by     VARCHAR(12)      NULL,
    decided_at     DATETIME         NULL,
    decision_note  VARCHAR(255)     NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_duty_requests_term (term_id, status),
    INDEX idx_duty_requests_course (course_code),
    CONSTRAINT fk_dreq_term       FOREIGN KEY (term_id)        REFERENCES terms(id)     ON DELETE RESTRICT,
    CONSTRAINT fk_dreq_requester  FOREIGN KEY (requester_code) REFERENCES staff(code)   ON DELETE CASCADE,
    CONSTRAINT fk_dreq_sender     FOREIGN KEY (sent_by_code)   REFERENCES staff(code)   ON DELETE SET NULL,
    CONSTRAINT fk_dreq_course     FOREIGN KEY (course_code)    REFERENCES courses(code) ON DELETE CASCADE,
    CONSTRAINT fk_dreq_room       FOREIGN KEY (room_code)      REFERENCES rooms(code)   ON DELETE SET NULL,
    CONSTRAINT fk_dreq_decider    FOREIGN KEY (decided_by)     REFERENCES staff(code)   ON DELETE SET NULL,
    CONSTRAINT chk_dreq_headcount CHECK (headcount BETWEEN 1 AND 20),
    CONSTRAINT chk_dreq_hours     CHECK (start_hour >= 8 AND duration_hours >= 1 AND start_hour + duration_hours <= 17
                                         AND (start_hour + duration_hours <= 12 OR start_hour >= 13))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
