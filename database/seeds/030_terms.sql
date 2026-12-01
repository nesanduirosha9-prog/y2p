-- 030_terms.sql — the semester terms (migration 030), on the university's
-- real Academic Calendar (UCSC Academic Calendar 2025/2026, issued 11 Feb
-- 2026). Each term's weeks (teaching, breaks, exams ...) are seed 043.
--
--   id ends in  term                 start       teaching weeks  status
--   …202511     Semester 1 2024/25   2025-05-26  15   archived   (no Workload rows)
--   …202512     Semester 2 2024/25   2025-11-17  15   archived   (its Workload: seed 046)
--   …202611     Semester 1 2025/26   2026-04-27  15   archived   (no Workload rows: the
--                                                                catalogue, seed 003, is
--                                                                the Semester 2 time table)
--   …202612     Semester 2 2025/26   2026-10-05  15   published  = the current term
--   …202711     Semester 1 2026/27   2027-04-19  15   draft      (the next semester,
--                                                                being built by TMO)
-- Semester 2 2025/26 runs to 4 Apr 2027 and is still 2025/26: the next
-- academic year starts on 19 Apr 2027 (the printed calendar).
-- 2025/26 is the printed calendar. 2024/25 is not on it: Semester 1 2024/25 is
-- ASSUMED (the same pattern as 2025/26's, ending before Semester 2), and
-- Semester 2 2024/25 is printed only from 8 Dec 2025, so its first three
-- teaching weeks (from 17 Nov) are assumed too. Semester 1 2026/27 starts on
-- the printed "Start the Next Academic Year" (19 Apr 2027); its weeks are
-- ASSUMED (2025/26's pattern) until the 2026/27 calendar is issued.
--
-- The demo and the tests run on Wed 2 Dec 2026 (DEMO_TODAY / APP_TODAY,
-- app\core\Clock): week 7 of Semester 2 2025/26. Without a demo date the
-- real date is used. The ids are the old ones, so the tests still name them.
--
-- FIXED ids, so the other seeds (040-046) and the tests can name a term:
--   SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);
--
-- Re-runnable WITHOUT deleting: the Workload tables point at these rows and
-- refuse a delete (RESTRICT). So:
--   1. any published term is archived first, so step 2 never meets a second
--      published term (the UNIQUE key on is_current would refuse it);
--   2. the five rows are inserted, or reset to these values if they exist.
-- A test that adds a term of its own must delete it (and its rows) itself;
-- `php database/migrate.php --fresh --seed` always starts clean.
UPDATE terms SET status = 'archived' WHERE status = 'published';

INSERT INTO terms (id, academic_year, semester, start_date, weeks, status, copied_from_id,
                   created_by, submitted_by, submitted_at, decided_by, published_at, return_reason)
VALUES
    ('00000000-0000-4000-8000-000000202511', '2024/25', 1, '2025-05-26', 15, 'archived', NULL,
     'TMO', 'TMO', '2025-05-12 10:00:00', 'DSC', '2025-05-14 14:00:00', NULL),
    ('00000000-0000-4000-8000-000000202512', '2024/25', 2, '2025-11-17', 15, 'archived', NULL,
     'TMO', 'TMO', '2025-11-03 10:00:00', 'DSC', '2025-11-05 14:00:00', NULL),
    ('00000000-0000-4000-8000-000000202611', '2025/26', 1, '2026-04-27', 15, 'archived',
     '00000000-0000-4000-8000-000000202511',
     'TMO', 'TMO', '2026-04-13 10:00:00', 'DSC', '2026-04-15 14:00:00', NULL),
    ('00000000-0000-4000-8000-000000202612', '2025/26', 2, '2026-10-05', 15, 'published',
     '00000000-0000-4000-8000-000000202512',
     'TMO', 'TMO', '2026-09-21 10:00:00', 'DSC', '2026-09-23 14:00:00', NULL),
    ('00000000-0000-4000-8000-000000202711', '2026/27', 1, '2027-04-19', 15, 'draft',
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
