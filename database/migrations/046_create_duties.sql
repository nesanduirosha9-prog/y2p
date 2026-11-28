-- 046_create_duties.sql
-- One dated duty on the Coordinator's "This week" board: the spreadsheet's
-- Main sheet. A duty is one job on one day (a lab test, a viva panel) that
-- needs `headcount` people from start_hour for duration_hours. Who is on it
-- is in duty_assignments (047).
--
-- Duties are created by approving a duty request (044): a request that runs
-- for `weeks` weeks becomes that many duty rows, one per week, each with its
-- own duty_date and week_no (1 of 3, 2 of 3, ...). They can also be created
-- by hand later, with request_id NULL.
--
-- Why copy requester, course, title, room and times from the request instead
-- of reading them through request_id:
--   - a duty must still make sense if its request is ever removed, which is
--     why request_id is SET NULL rather than CASCADE;
--   - a hand-made duty has no request at all;
--   - each week is its own row, so a change to one week's duty (its people,
--     or deleting it) never affects the other weeks.
--
-- Times follow the same rule as duty_requests: whole hours, starting 8:00 or
-- later, ending by 17:00, and not through the 12-1 PM lunch break
-- (chk_duty_hours). "No weekends" is checked in PHP: on MariaDB 10.4 the
-- CHECKs here are kept to plain column comparisons.
-- chk_duty_week keeps week_no inside 1..weeks.
--
-- PER TERM (Phase 8, 2026-11-28): term_id is the semester the duty belongs
-- to (terms, 030): the term its request was sent in, or the current term for
-- one added by hand. Only the current term's duties are written; an archived
-- term's duties stay, and show in that term's History.
-- idx_duties_date serves the board, which always reads one week of dates;
-- idx_duties_term (term_id, duty_date) serves "this term's duties".
--
-- On delete:
--   term                     -> refused (RESTRICT): terms are never deleted
--   request gone             -> keep the duty, unlink it (SET NULL)
--   requester / course gone  -> the duty goes too (CASCADE)
--   room / creator gone      -> keep the duty, forget them (SET NULL)
-- History is not lost when a duty is deleted: allocation_log (048) keeps its
-- own copy of the course, title and time.
CREATE TABLE duties (
    id             CHAR(36)         NOT NULL PRIMARY KEY,
    term_id        CHAR(36)         NOT NULL,
    request_id     CHAR(36)         NULL,
    requester_code VARCHAR(12)      NOT NULL,
    course_code    VARCHAR(20)      NOT NULL,
    title          VARCHAR(150)     NOT NULL,
    room_code      VARCHAR(20)      NULL,
    duty_date      DATE             NOT NULL,
    start_hour     TINYINT          NOT NULL,
    duration_hours TINYINT          NOT NULL DEFAULT 1,
    headcount      TINYINT UNSIGNED NOT NULL,
    week_no        TINYINT UNSIGNED NOT NULL DEFAULT 1,
    weeks          TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_by     VARCHAR(12)      NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_duties_date (duty_date),
    INDEX idx_duties_term (term_id, duty_date),
    CONSTRAINT fk_duty_term      FOREIGN KEY (term_id)        REFERENCES terms(id)         ON DELETE RESTRICT,
    CONSTRAINT fk_duty_request   FOREIGN KEY (request_id)     REFERENCES duty_requests(id) ON DELETE SET NULL,
    CONSTRAINT fk_duty_requester FOREIGN KEY (requester_code) REFERENCES staff(code)       ON DELETE CASCADE,
    CONSTRAINT fk_duty_course    FOREIGN KEY (course_code)    REFERENCES courses(code)     ON DELETE CASCADE,
    CONSTRAINT fk_duty_room      FOREIGN KEY (room_code)      REFERENCES rooms(code)       ON DELETE SET NULL,
    CONSTRAINT fk_duty_creator   FOREIGN KEY (created_by)     REFERENCES staff(code)       ON DELETE SET NULL,
    CONSTRAINT chk_duty_hours    CHECK (start_hour >= 8 AND duration_hours >= 1 AND start_hour + duration_hours <= 17
                                        AND (start_hour + duration_hours <= 12 OR start_hour >= 13)),
    CONSTRAINT chk_duty_week     CHECK (week_no BETWEEN 1 AND weeks)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
