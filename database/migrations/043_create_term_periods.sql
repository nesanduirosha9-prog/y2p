-- 043_create_term_periods.sql
-- The academic calendar of each semester term (Phase 9, step 1b). A term
-- (030) says only where it starts; this table says what every week of it is,
-- as the university's Academic Calendar does:
--
--   teaching     lectures, labs, tutorials: the weeks the hours count
--   break        no teaching: mid-semester break, a conference week, a
--                vacation (Christmas, Sinhala & Hindu New Year)
--   study_leave  the week before the exams
--   exams        the examination weeks
--   evaluation   project evaluation weeks
--   holiday      ONE day off (a Poya day, Christmas Day), inside any week
--
-- One row per run of equal weeks: "16-Nov-2026 to 20-Dec-2026, teaching" is
-- one row, as on the printed calendar. A week period starts on a Monday and
-- ends on a Sunday, and the week periods of a term never overlap; holidays
-- are single days and may fall in any week. Those two rules need the other
-- rows, so the model checks them (AcademicCalendar::validate()) and an
-- integrity test re-checks them; the CHECKs below hold what one row can say.
--
-- Teaching weeks are counted from these rows, and terms.weeks is kept equal
-- to that count: the semester hours use it (WorkloadRules: hours per week x
-- teaching weeks).
--
-- Written by the Coordinator or the In-Charge on the Academic Calendar page
-- (coordinator/CalendarController), which replaces a term's rows on save:
-- `created_by` / `created_at` say who last saved them, and when.
--
-- 043 was free in Part 1's block (staff_busy_slots was removed, 2026-11-28).
--
-- On delete:
--   term   -> refused while it has a calendar (RESTRICT, like every Part 1 row)
--   staff  -> keep the rows, forget who saved them (SET NULL)
CREATE TABLE term_periods (
    id          CHAR(36)     NOT NULL PRIMARY KEY,
    term_id     CHAR(36)     NOT NULL,
    from_date   DATE         NOT NULL,
    `to_date`     DATE         NOT NULL,
    kind        ENUM('teaching','break','study_leave','exams','evaluation','holiday') NOT NULL,
    name        VARCHAR(80)  NULL,
    created_by  VARCHAR(12)  NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_term_periods_term (term_id, from_date),
    CONSTRAINT fk_term_period_term FOREIGN KEY (term_id)    REFERENCES terms(id)   ON DELETE RESTRICT,
    CONSTRAINT fk_term_period_by   FOREIGN KEY (created_by) REFERENCES staff(code) ON DELETE SET NULL,
    CONSTRAINT chk_term_period_order   CHECK (from_date <= `to_date`),
    -- a holiday is one weekday; every other period is whole weeks, Monday to Sunday
    CONSTRAINT chk_term_period_shape   CHECK (
        (kind = 'holiday' AND from_date = `to_date` AND WEEKDAY(from_date) < 5)
        OR (kind <> 'holiday' AND WEEKDAY(from_date) = 0 AND WEEKDAY(`to_date`) = 6)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
