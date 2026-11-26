-- 045_create_duty_request_staff.sql
-- The instructors a lecturer NAMED on a duty request ("I'd like MAB and TSS
-- for this lab test"): `requested_staff` in the Requests tab's JS. One row
-- per (request, person), because one request can name several people and a
-- column on duty_requests could hold only one.
--
-- Named people are counted inside duty_requests.headcount, not on top of it
-- (PHP checks headcount >= the number named). When the Coordinator approves,
-- the named people go onto each duty FIRST (duty_assignments.how =
-- 'requested'), even if one of them clashes or is on leave: the lecturer
-- asked for them by name, and the board then shows the problem with its usual
-- "Use cover / Replace" fix. The allocator fills the rest of the headcount.
--
-- The primary key (request_id, staff_code) stops the same person being named
-- twice on one request.
--
-- On delete:
--   request gone -> its named people go too (CASCADE)
--   staff gone   -> drop them from the request (CASCADE); the request
--                   itself stays and the allocator fills the gap
CREATE TABLE duty_request_staff (
    request_id CHAR(36)    NOT NULL,
    staff_code VARCHAR(12) NOT NULL,
    PRIMARY KEY (request_id, staff_code),
    CONSTRAINT fk_drs_request FOREIGN KEY (request_id) REFERENCES duty_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_drs_staff   FOREIGN KEY (staff_code) REFERENCES staff(code)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
