-- 044_create_duty_requests.sql
-- A lecturer asking for support staff for a dated job: the spreadsheet's
-- Request sheet. Sent from the lecturer's "Assign Staff" panel on the
-- timetable, listed on the Coordinator's Workload → Requests tab, and either
-- approved (duties are created and people allocated) or rejected.
--
-- A request can repeat: it runs `weeks` times, every 7 days from
-- `first_date` (a weekly lab, three in-class assessments). Approving it
-- creates one `duties` row per week (046), so the request itself is never
-- edited into a duty; it stays here as the record of what was asked for.
--
-- `headcount` is the TOTAL number of people needed, including anyone the
-- lecturer named. Named people are rows in duty_request_staff (045), because
-- one request can name several.
--
-- Times are whole hours on the 24-hour clock, the same as timetable_sessions,
-- and follow the same teaching day (DutyModel): start at 8:00 or later, end by
-- 17:00, and never run through the 12-1 PM lunch break, so a request either
-- ends by 12:00 or starts at 13:00 or later (chk_dreq_hours). "Not on a
-- weekend" and "not after the semester ends" need the calendar, so PHP
-- checks them, not a CHECK constraint.
--
-- `status`:
--   pending    waiting for the Coordinator (the only state the Requests tab lists)
--   approved   duties were created from it
--   rejected   the Coordinator said no (decision_note says why)
--   cancelled  the lecturer withdrew it while it was still pending
-- decided_by / decided_at / decision_note record the Coordinator's answer.
-- idx_duty_requests_status (status, first_date) serves the Requests tab's
-- "pending, soonest first" list.
--
-- Keyed by a UUID: two requests can be identical in every column (the same
-- lab test asked for twice), so there is no natural key.
--
-- On delete:
--   requester / course gone -> the request goes too (CASCADE)
--   room gone               -> keep the request, room unknown (SET NULL)
--   deciding Coordinator gone -> keep the decision, forget who (SET NULL)
CREATE TABLE duty_requests (
    id             CHAR(36)         NOT NULL PRIMARY KEY,
    requester_code VARCHAR(12)      NOT NULL,
    course_code    VARCHAR(20)      NOT NULL,
    title          VARCHAR(150)     NOT NULL,
    room_code      VARCHAR(20)      NULL,
    first_date     DATE             NOT NULL,
    weeks          TINYINT UNSIGNED NOT NULL DEFAULT 1,
    start_hour     TINYINT          NOT NULL,
    duration_hours TINYINT          NOT NULL DEFAULT 1,
    headcount      TINYINT UNSIGNED NOT NULL,
    note           VARCHAR(255)     NULL,
    status         ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    decided_by     VARCHAR(12)      NULL,
    decided_at     DATETIME         NULL,
    decision_note  VARCHAR(255)     NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_duty_requests_status (status, first_date),
    CONSTRAINT fk_dreq_requester  FOREIGN KEY (requester_code) REFERENCES staff(code)   ON DELETE CASCADE,
    CONSTRAINT fk_dreq_course     FOREIGN KEY (course_code)    REFERENCES courses(code) ON DELETE CASCADE,
    CONSTRAINT fk_dreq_room       FOREIGN KEY (room_code)      REFERENCES rooms(code)   ON DELETE SET NULL,
    CONSTRAINT fk_dreq_decider    FOREIGN KEY (decided_by)     REFERENCES staff(code)   ON DELETE SET NULL,
    CONSTRAINT chk_dreq_weeks     CHECK (weeks BETWEEN 1 AND 15),
    CONSTRAINT chk_dreq_headcount CHECK (headcount BETWEEN 1 AND 20),
    CONSTRAINT chk_dreq_hours     CHECK (start_hour >= 8 AND duration_hours >= 1 AND start_hour + duration_hours <= 17
                                         AND (start_hour + duration_hours <= 12 OR start_hour >= 13))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
