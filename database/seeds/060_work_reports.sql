-- 060_work_reports.sql
-- Monthly work reports (migrations 060, 061) for the current term,
-- Semester 2 2025/26 (from Mon 5 Oct 2026). The demo date is Wed 2 Dec 2026,
-- so October and November are the months written so far:
--   SCS1312 (CIK): MAB October evaluated; MAB, MKA November submitted; TMF November draft
--   IS1210  (ENO): MKA October evaluated; MAD November submitted
--   IS1214  (MIE): MAT October submitted (not evaluated yet); MAT November draft
-- Report ids are fixed so the items can point at them.
DELETE FROM work_report_items;
DELETE FROM work_reports;

SET @term = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2);

INSERT INTO work_reports (id, term_id, course_code, staff_code, month, status, submitted_at, evaluated_by, evaluated_at, comment) VALUES
    ('00000000-0000-4000-8000-000000050001', @term, 'SCS1312', 'MAB', '2026-10', 'evaluated', '2026-10-30 16:10:00', 'CIK', '2026-11-03 10:20:00',
        'Labs ran smoothly. Please keep the marking sheets with the attendance.'),
    ('00000000-0000-4000-8000-000000050002', @term, 'SCS1312', 'MAB', '2026-11', 'submitted', '2026-11-27 15:45:00', NULL, NULL, NULL),
    ('00000000-0000-4000-8000-000000050003', @term, 'SCS1312', 'MKA', '2026-11', 'submitted', '2026-11-28 09:05:00', NULL, NULL, NULL),
    ('00000000-0000-4000-8000-000000050004', @term, 'SCS1312', 'TMF', '2026-11', 'draft',     NULL, NULL, NULL, NULL),
    ('00000000-0000-4000-8000-000000050005', @term, 'IS1210',  'MKA', '2026-10', 'evaluated', '2026-10-31 11:00:00', 'ENO', '2026-11-04 14:30:00',
        'Good support in the practicals.'),
    ('00000000-0000-4000-8000-000000050006', @term, 'IS1210',  'MAD', '2026-11', 'submitted', '2026-11-30 17:20:00', NULL, NULL, NULL),
    ('00000000-0000-4000-8000-000000050007', @term, 'IS1214',  'MAT', '2026-10', 'submitted', '2026-11-02 08:40:00', NULL, NULL, NULL),
    ('00000000-0000-4000-8000-000000050008', @term, 'IS1214',  'MAT', '2026-11', 'draft',     NULL, NULL, NULL, NULL);

INSERT INTO work_report_items (report_id, position, description, acknowledged) VALUES
    ('00000000-0000-4000-8000-000000050001', 1, 'Ran the weekly practical sessions (weeks 1–4)', 1),
    ('00000000-0000-4000-8000-000000050001', 2, 'Prepared the lab worksheet on loops and arrays', 1),
    ('00000000-0000-4000-8000-000000050001', 3, 'Marked the first in-lab exercise', 0),
    ('00000000-0000-4000-8000-000000050002', 1, 'Ran the weekly practical sessions (weeks 5–8)', NULL),
    ('00000000-0000-4000-8000-000000050002', 2, 'Marked the mid-semester lab test', NULL),
    ('00000000-0000-4000-8000-000000050003', 1, 'Supervised the Monday practical group', NULL),
    ('00000000-0000-4000-8000-000000050003', 2, 'Answered student questions on the course forum', NULL),
    ('00000000-0000-4000-8000-000000050004', 1, 'Helped in the Thursday practical', NULL),
    ('00000000-0000-4000-8000-000000050005', 1, 'Set up the lab machines for the first practical', 1),
    ('00000000-0000-4000-8000-000000050005', 2, 'Supervised the practicals (weeks 1–4)', 1),
    ('00000000-0000-4000-8000-000000050006', 1, 'Supervised the practicals (weeks 5–8)', NULL),
    ('00000000-0000-4000-8000-000000050006', 2, 'Prepared the practical test environment', NULL),
    ('00000000-0000-4000-8000-000000050007', 1, 'Ran the practical sessions (weeks 1–4)', NULL),
    ('00000000-0000-4000-8000-000000050008', 1, 'Ran the practical sessions (weeks 5–8)', NULL);
