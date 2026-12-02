-- 010_workload_tasks.sql — demo workload tasks assigned to seeded staff.
-- Each task is on a course its staff member instructs this term
-- (Semester 2 2025/26, seed 041) and falls on that course's practical day.
-- Not read by any page: Part 1's duties (seeds 043–044) replace it.

DELETE FROM workload_tasks;

INSERT INTO workload_tasks (id, title, task_type, course_code, assigned_staff_code, hours, due_date, status) VALUES
    (UUID(), 'Operating System Concepts Practical Supervision', 'Lab Supervisor',     'SCS1312', 'MKA', 4.0, '2026-11-23', 'completed'),
    (UUID(), 'Database Systems Practical Marking',             'Practical Grading',  'IS1210',  'TMF', 3.0, '2026-12-11', 'assigned');
