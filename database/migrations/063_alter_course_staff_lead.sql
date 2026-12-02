-- 063_alter_course_staff_lead.sql
-- The lead lecturer of a course: the first lecturer printed on the time table
-- (SCS2314 "DKA/CRC" -> DKA). Duty requests, the Workload page and the
-- allocation log name the lead as "the course's lecturer"; before this they
-- took the lowest code (CRC), since course_staff had no order.
--   is_lead     1 on at most one row per course, and only on a lecturer row.
--   lead_course a stored copy of course_code on the lead's row, NULL on every
--               other row. Its UNIQUE key allows one lead per course (a
--               UNIQUE key allows any number of NULLs).
-- Existing courses get their lowest-code lecturer as lead, so none is left
-- without one; seed 004 then sets the printed lead.
-- (063: after the work reports and covers, 060–062.)
ALTER TABLE course_staff
    ADD COLUMN is_lead TINYINT(1) NOT NULL DEFAULT 0 AFTER assignment_role,
    ADD COLUMN lead_course VARCHAR(20) AS (IF(is_lead = 1, course_code, NULL)) STORED,
    ADD UNIQUE KEY uq_cs_one_lead (lead_course),
    ADD CONSTRAINT chk_cs_lead_is_lecturer CHECK (is_lead = 0 OR assignment_role = 'lecturer');

UPDATE course_staff cs
JOIN (SELECT course_code, MIN(staff_code) AS staff_code
      FROM course_staff
      WHERE assignment_role = 'lecturer'
      GROUP BY course_code) first_l
  ON first_l.course_code = cs.course_code AND first_l.staff_code = cs.staff_code
SET cs.is_lead = 1;
