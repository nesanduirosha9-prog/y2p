-- 043_term_periods.sql — each term's calendar (migration 043), from the
-- UCSC Academic Calendar 2025/2026 (issued 11 Feb 2026).
--
-- One row per run of equal weeks (Monday to Sunday), as the printed calendar
-- has them, plus one row per public holiday on a weekday inside the term
-- (the national holidays of the 2025-2027 calendars: Poya days, Christmas,
-- Thai Pongal, National Day, Good Friday, the New Year, Hadji, Milad-un-Nabi,
-- Id-ul-Fitr; the "public institutions only" days are not included).
-- Holidays that fall on a weekend are left out: they change nothing.
--
-- Every term has 15 teaching weeks, so terms.weeks (seed 030) is 15.
-- 2024/25 is not on the printed calendar: Semester 1 2024/25 is assumed (the
-- same pattern as 2025/26, no holidays), and Semester 2 2024/25 is printed
-- only from 8 Dec 2025 (its first three weeks, from 17 Nov, are assumed).
-- Semester 1 2026/27 (a draft) is assumed the same way, from the printed
-- start of the next academic year, 19 Apr 2027.
--
-- created_by is NULL: these came from the printed calendar, not from a save
-- on the Academic Calendar page.
-- Each term is found by its year and semester, not by seed 030's fixed id:
-- a semester created on the page ("New academic year", e.g. Semester 1
-- 2026/27 before this seed ran again) keeps its own id, and seed 030 updates
-- that row in place (its ON DUPLICATE KEY on year + semester).
SET @s124 = (SELECT id FROM terms WHERE academic_year = '2024/25' AND semester = 1),   -- archived, assumed
    @s224 = (SELECT id FROM terms WHERE academic_year = '2024/25' AND semester = 2),   -- archived
    @s125 = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 1),   -- archived
    @s225 = (SELECT id FROM terms WHERE academic_year = '2025/26' AND semester = 2),   -- published
    @s126 = (SELECT id FROM terms WHERE academic_year = '2026/27' AND semester = 1);   -- draft, assumed
DELETE FROM term_periods WHERE term_id IN (@s124, @s224, @s125, @s225, @s126);
INSERT INTO term_periods (id, term_id, from_date, `to_date`, kind, name)
SELECT UUID(), t, f, e, k, n FROM (
    -- Semester 1 2024/25 (assumed): 7 + 8 teaching weeks
              SELECT @s124 AS t, DATE('2025-05-26') AS f, DATE('2025-07-13') AS e, 'teaching' AS k, NULL AS n
    UNION ALL SELECT @s124, '2025-07-14', '2025-07-20', 'break',       'Mid Semester Break'
    UNION ALL SELECT @s124, '2025-07-21', '2025-09-14', 'teaching',    NULL
    UNION ALL SELECT @s124, '2025-09-15', '2025-09-21', 'study_leave', 'Study Leave'
    UNION ALL SELECT @s124, '2025-09-22', '2025-10-19', 'exams',       'First Semester Examination'
    UNION ALL SELECT @s124, '2025-10-20', '2025-11-02', 'evaluation',  'Project Evaluation'

    -- Semester 2 2024/25: 5 (3 assumed + 2 printed) + 10 teaching weeks
    UNION ALL SELECT @s224, '2025-11-17', '2025-12-21', 'teaching',    NULL
    UNION ALL SELECT @s224, '2025-12-22', '2025-12-28', 'break',       'Christmas & New Year Vacation'
    UNION ALL SELECT @s224, '2025-12-29', '2026-03-08', 'teaching',    NULL
    UNION ALL SELECT @s224, '2026-03-09', '2026-03-15', 'study_leave', 'Study Leave'
    UNION ALL SELECT @s224, '2026-03-16', '2026-04-05', 'exams',       'Second Semester Examination'
    UNION ALL SELECT @s224, '2026-04-06', '2026-04-19', 'break',       'Sinhala & Hindu New Year Vacation'
    UNION ALL SELECT @s224, '2026-04-20', '2026-04-26', 'evaluation',  'Project Evaluation (2nd & 4th year)'
    UNION ALL SELECT @s224, '2025-12-04', '2025-12-04', 'holiday',     'Unduvap Full Moon Poya'
    UNION ALL SELECT @s224, '2025-12-25', '2025-12-25', 'holiday',     'Christmas Day'
    UNION ALL SELECT @s224, '2026-01-15', '2026-01-15', 'holiday',     'Tamil Thai Pongal Day'
    UNION ALL SELECT @s224, '2026-02-04', '2026-02-04', 'holiday',     'National Day'
    UNION ALL SELECT @s224, '2026-03-02', '2026-03-02', 'holiday',     'Medin Full Moon Poya'
    UNION ALL SELECT @s224, '2026-04-01', '2026-04-01', 'holiday',     'Bak Full Moon Poya'
    UNION ALL SELECT @s224, '2026-04-03', '2026-04-03', 'holiday',     'Good Friday'
    UNION ALL SELECT @s224, '2026-04-13', '2026-04-13', 'holiday',     'Sinhala & Tamil New Year Eve'
    UNION ALL SELECT @s224, '2026-04-14', '2026-04-14', 'holiday',     'Sinhala & Tamil New Year'

    -- Semester 1 2025/26: 7 + mid-semester break + 8 teaching weeks
    UNION ALL SELECT @s125, '2026-04-27', '2026-06-14', 'teaching',    NULL
    UNION ALL SELECT @s125, '2026-06-15', '2026-06-21', 'break',       'Mid Semester Break'
    UNION ALL SELECT @s125, '2026-06-22', '2026-08-16', 'teaching',    NULL
    UNION ALL SELECT @s125, '2026-08-17', '2026-08-23', 'study_leave', 'Study Leave'
    UNION ALL SELECT @s125, '2026-08-24', '2026-09-20', 'exams',       'First Semester Examination'
    UNION ALL SELECT @s125, '2026-09-21', '2026-10-04', 'evaluation',  'Project Evaluation (2nd, 3rd & 4th year)'
    UNION ALL SELECT @s125, '2026-05-01', '2026-05-01', 'holiday',     'Labour Day'
    UNION ALL SELECT @s125, '2026-05-28', '2026-05-28', 'holiday',     'Hadji Festival Day'
    UNION ALL SELECT @s125, '2026-06-29', '2026-06-29', 'holiday',     'Poson Full Moon Poya'
    UNION ALL SELECT @s125, '2026-07-29', '2026-07-29', 'holiday',     'Esala Full Moon Poya'
    UNION ALL SELECT @s125, '2026-08-26', '2026-08-26', 'holiday',     'Milad-un-Nabi'
    UNION ALL SELECT @s125, '2026-08-27', '2026-08-27', 'holiday',     'Nikini Full Moon Poya'

    -- Semester 2 2025/26: 4 + ICTer week + vacation + 5 + Christmas + 6 teaching weeks
    UNION ALL SELECT @s225, '2026-10-05', '2026-11-01', 'teaching',    NULL
    UNION ALL SELECT @s225, '2026-11-02', '2026-11-08', 'break',       'ICTer Conference'
    UNION ALL SELECT @s225, '2026-11-09', '2026-11-15', 'break',       'Vacation'
    UNION ALL SELECT @s225, '2026-11-16', '2026-12-20', 'teaching',    NULL
    UNION ALL SELECT @s225, '2026-12-21', '2027-01-03', 'break',       'Christmas & New Year Vacation'
    UNION ALL SELECT @s225, '2027-01-04', '2027-02-14', 'teaching',    NULL
    UNION ALL SELECT @s225, '2027-02-15', '2027-02-21', 'study_leave', 'Study Leave'
    UNION ALL SELECT @s225, '2027-02-22', '2027-03-21', 'exams',       'Second Semester Examination'
    UNION ALL SELECT @s225, '2027-03-22', '2027-04-04', 'evaluation',  'Project Evaluation (2nd, 3rd & 4th year)'
    UNION ALL SELECT @s225, '2027-04-05', '2027-04-18', 'break',       'Sinhala & Hindu New Year Vacation'
    UNION ALL SELECT @s225, '2026-11-24', '2026-11-24', 'holiday',     'Il Full Moon Poya'
    UNION ALL SELECT @s225, '2026-12-23', '2026-12-23', 'holiday',     'Unduvap Full Moon Poya'
    UNION ALL SELECT @s225, '2026-12-25', '2026-12-25', 'holiday',     'Christmas Day'
    UNION ALL SELECT @s225, '2027-01-15', '2027-01-15', 'holiday',     'Tamil Thai Pongal Day'
    UNION ALL SELECT @s225, '2027-01-22', '2027-01-22', 'holiday',     'Duruthu Full Moon Poya'
    UNION ALL SELECT @s225, '2027-02-04', '2027-02-04', 'holiday',     'National Day'
    UNION ALL SELECT @s225, '2027-03-10', '2027-03-10', 'holiday',     'Id-ul-Fitr'
    UNION ALL SELECT @s225, '2027-03-22', '2027-03-22', 'holiday',     'Medin Full Moon Poya'
    UNION ALL SELECT @s225, '2027-03-26', '2027-03-26', 'holiday',     'Good Friday'
    UNION ALL SELECT @s225, '2027-04-13', '2027-04-13', 'holiday',     'Sinhala & Tamil New Year Eve'
    UNION ALL SELECT @s225, '2027-04-14', '2027-04-14', 'holiday',     'Sinhala & Tamil New Year'

    -- Semester 1 2026/27 (assumed: 2025/26's pattern from the printed 19 Apr
    -- 2027 start, no holidays yet): 7 + mid-semester break + 8 teaching weeks
    UNION ALL SELECT @s126, '2027-04-19', '2027-06-06', 'teaching',    NULL
    UNION ALL SELECT @s126, '2027-06-07', '2027-06-13', 'break',       'Mid Semester Break'
    UNION ALL SELECT @s126, '2027-06-14', '2027-08-08', 'teaching',    NULL
    UNION ALL SELECT @s126, '2027-08-09', '2027-08-15', 'study_leave', 'Study Leave'
    UNION ALL SELECT @s126, '2027-08-16', '2027-09-12', 'exams',       'First Semester Examination'
    UNION ALL SELECT @s126, '2027-09-13', '2027-09-26', 'evaluation',  'Project Evaluation (2nd, 3rd & 4th year)'
) AS calendar;
