-- 030_terms.sql — the semester terms (migration 030).
--
--   id ends in  term                 start       weeks  status
--   …202511     Semester 1 2025/26   2025-09-22  15     archived   (its Workload: seed 046)
--   …202512     Semester 2 2025/26   2026-02-23  15     archived   (no Workload rows: the
--                                                                  seeded courses are all
--                                                                  semester 1)
--   …202611     Semester 1 2026/27   2026-08-24  15     published  = the current term
--   …202612     Semester 2 2026/27   2027-02-22  15     draft      (being built by TMO;
--                                                                  no semester-2 courses yet)
-- The dates are the ones the fixture calendar used, all four of its
-- semesters, so nothing moves: WorkloadPrototypeData::calendar() now builds
-- its semesters from this table, and Evaluations' fixture weeks (Part 4) still
-- fall in Semester 2 2025/26.
--
-- FIXED ids, so the other seeds (040-046) and the tests can name a term:
--   SET @term = (SELECT id FROM terms WHERE academic_year = '2026/27' AND semester = 1);
--
-- Re-runnable WITHOUT deleting: the Workload tables point at these rows and
-- refuse a delete (RESTRICT). So:
--   1. any published term is archived first, so step 2 never meets a second
--      published term (the UNIQUE key on is_current would refuse it);
--   2. the three rows are inserted, or reset to these values if they exist.
-- A test that adds a term of its own must delete it (and its rows) itself;
-- `php database/migrate.php --fresh --seed` always starts clean.
UPDATE terms SET status = 'archived' WHERE status = 'published';

INSERT INTO terms (id, academic_year, semester, start_date, weeks, status, copied_from_id,
                   created_by, submitted_by, submitted_at, decided_by, published_at, return_reason)
VALUES
    ('00000000-0000-4000-8000-000000202511', '2025/26', 1, '2025-09-22', 15, 'archived', NULL,
     'TMO', 'TMO', '2025-09-08 10:00:00', 'DSC', '2025-09-10 14:00:00', NULL),
    ('00000000-0000-4000-8000-000000202512', '2025/26', 2, '2026-02-23', 15, 'archived', NULL,
     'TMO', 'TMO', '2026-02-09 10:00:00', 'DSC', '2026-02-11 14:00:00', NULL),
    ('00000000-0000-4000-8000-000000202611', '2026/27', 1, '2026-08-24', 15, 'published',
     '00000000-0000-4000-8000-000000202511',
     'TMO', 'TMO', '2026-08-10 10:00:00', 'DSC', '2026-08-12 14:00:00', NULL),
    ('00000000-0000-4000-8000-000000202612', '2026/27', 2, '2027-02-22', 15, 'draft',
     '00000000-0000-4000-8000-000000202611',
     'TMO', NULL, NULL, NULL, NULL, NULL)
ON DUPLICATE KEY UPDATE
    academic_year  = VALUES(academic_year),
    semester       = VALUES(semester),
    start_date     = VALUES(start_date),
    weeks          = VALUES(weeks),
    status         = VALUES(status),
    copied_from_id = VALUES(copied_from_id),
    created_by     = VALUES(created_by),
    submitted_by   = VALUES(submitted_by),
    submitted_at   = VALUES(submitted_at),
    decided_by     = VALUES(decided_by),
    published_at   = VALUES(published_at),
    return_reason  = VALUES(return_reason);
