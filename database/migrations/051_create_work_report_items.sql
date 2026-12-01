-- 051_create_work_report_items.sql
-- The lines of a monthly work report (050), in the instructor's order
-- (position 1, 2, …), e.g. "Ran the Week 6 lab on linked lists".
--
-- acknowledged is NULL until the report is evaluated; then 1 (the lecturer
-- ticked it) or 0. The instructor never sees it (only the status).
-- Saving a draft replaces all its items; deleting a report takes its items
-- with it (CASCADE).
CREATE TABLE work_report_items (
    report_id     CHAR(36)     NOT NULL,
    position      SMALLINT     NOT NULL,
    description   VARCHAR(500) NOT NULL,
    acknowledged  TINYINT(1)   NULL,
    PRIMARY KEY (report_id, position),
    CONSTRAINT fk_wri_report FOREIGN KEY (report_id) REFERENCES work_reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
