-- 050_create_schedule_requests.sql
-- Schedule requests: an academic staff member asks for one or more weekly
-- timetable slots for a course; the Coordinator approves (which turns each
-- slot into a timetable_sessions row) or rejects.
--
-- These two tables used to sit at the bottom of 005_create_timetable_sessions.sql.
-- migrate.php runs a filename only once, so every database that had run 005
-- before they were appended never got them; they also used INT ids, had no
-- term and nowhere to record the decision. They now live here, and 005 no
-- longer creates them (the one exception to "never edit a pushed migration":
-- left in 005, --fresh would create them twice and fail).
--
-- DROP first, so a database that already has the old INT version from 005
-- gets this one without needing --fresh. Old rows are demo data only.
--
--   timetable_schedule_requests       one request: course, who asked, the
--                                     term, how many weeks, the status and
--                                     the Coordinator's decision
--   timetable_schedule_request_slots  the weekly slots it asks for
--
-- Status: pending -> approved | rejected (by the Coordinator), or
--         pending -> cancelled (withdrawn by the requester). Rows are kept.
--
-- On delete:
--   term      -> refused while it has requests (RESTRICT, like duty_requests)
--   requester -> the requests go too (CASCADE)
--   course    -> the requests go too (CASCADE)
--   decider   -> keep the request, forget who decided (SET NULL)
--   request   -> its slots go too (CASCADE)
DROP TABLE IF EXISTS timetable_schedule_request_slots;
DROP TABLE IF EXISTS timetable_schedule_requests;

CREATE TABLE timetable_schedule_requests (
    id                 CHAR(36)     NOT NULL PRIMARY KEY,
    term_id            CHAR(36)     NOT NULL,
    requester_code     VARCHAR(12)  NOT NULL,
    course_code        VARCHAR(20)  NOT NULL,
    session_type       ENUM('lecture','tutorial','lab','practical') NOT NULL DEFAULT 'lecture',
    for_how_many_weeks TINYINT      NOT NULL DEFAULT 1,
    description        TEXT         NULL,
    status             ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    decided_by         VARCHAR(12)  NULL,
    decided_at         DATETIME     NULL,
    decision_note      VARCHAR(255) NULL,
    created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_schedreq_term_status (term_id, status),
    INDEX idx_schedreq_requester (requester_code),
    CONSTRAINT fk_schedreq_term      FOREIGN KEY (term_id)        REFERENCES terms(id)   ON DELETE RESTRICT,
    CONSTRAINT fk_schedreq_requester FOREIGN KEY (requester_code) REFERENCES staff(code) ON DELETE CASCADE,
    CONSTRAINT fk_schedreq_course    FOREIGN KEY (course_code)    REFERENCES courses(code) ON DELETE CASCADE,
    CONSTRAINT fk_schedreq_decider   FOREIGN KEY (decided_by)     REFERENCES staff(code) ON DELETE SET NULL,
    CONSTRAINT chk_schedreq_weeks    CHECK (for_how_many_weeks BETWEEN 1 AND 52)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A slot is identified by its request + day + start hour (no surrogate id):
-- one request can't ask for the same slot twice. Hours follow the teaching
-- day, as in duty_requests (044): start from 8 AM, end by 5 PM.
CREATE TABLE timetable_schedule_request_slots (
    request_id     CHAR(36) NOT NULL,
    day_of_week    ENUM('mon','tue','wed','thu','fri') NOT NULL,
    start_hour     TINYINT  NOT NULL,
    duration_hours TINYINT  NOT NULL DEFAULT 1,
    PRIMARY KEY (request_id, day_of_week, start_hour),
    CONSTRAINT fk_schedreq_slots FOREIGN KEY (request_id) REFERENCES timetable_schedule_requests(id) ON DELETE CASCADE,
    CONSTRAINT chk_schedreq_slot_hours CHECK (
        start_hour BETWEEN 8 AND 16 AND duration_hours >= 1 AND start_hour + duration_hours <= 17
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
