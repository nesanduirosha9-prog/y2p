# Database

The schema lives here as ordered SQL files. There is **one shared schema** in
git; each person runs it against **their own local `staffsync_db`**. Nobody
keeps a private database or a private copy of the schema.

## First-time setup

```bash
cp config.php.example config.php     # then edit if your MySQL isn't root / no-password
sudo /opt/lampp/lampp startmysql     # XAMPP MySQL
php database/migrate.php --seed       # build the schema + load sample data
```

`php` above is your CLI PHP; if it isn't on PATH use `/opt/lampp/bin/php`.

## Everyday use

| Command | What it does |
|---|---|
| `php database/migrate.php` | Apply migrations that haven't run yet |
| `php database/migrate.php --status` | List every migration as `[x]` applied / `[ ]` pending |
| `php database/migrate.php --seed` | Apply pending migrations, then re-run all seeds |
| `php database/migrate.php --fresh --seed` | Drop the whole database and rebuild from zero |

**After every `git pull`, run `php database/migrate.php`** — a teammate may have
added a table.

The app itself (`app/core/Database.php`) no longer creates any tables. If you
skip the migrate step, the first page that touches the DB will tell you to run it.

## How it works

- Files in `migrations/` run in **filename order**.
- Each applied file is recorded in a `schema_migrations` table, so re-running
  `migrate.php` only applies what's new.
- `seeds/` files are sample data. They're written to be **re-runnable**
  (upsert or clear-then-insert) and only run with `--seed` or `--fresh`.

## Naming convention

```
migrations/<NNN>_create_<table>.sql
seeds/<NNN>_<table>.sql
```

The schema was rebuilt from scratch to match `docs/eer_diagram.drawio` (see
that file's revision notes for why) — every table now gets one migration and
one seed file, numbered in dependency order (`001` has no foreign keys into
anything else; every later file only references tables numbered before it).
The old per-owner index-range convention (`<NNN>_<owner>_<description>.sql`)
no longer applies now that the whole schema is a single coordinated design;
a new table still just takes the next free number.

## Rules

1. **Never edit a migration once it's pushed/merged.** Someone has already run
   it — your edit won't re-apply. To change a table, add a **new** migration
   with `ALTER TABLE`.
2. **One change per file.** One `CREATE TABLE`, or one set of related `ALTER`s.
3. **Common tables are shared.** Discuss `0xx_common_*` changes with everyone
   before merging — they affect all four features.
4. Migrations use plain `CREATE TABLE` / `ALTER TABLE` (no `IF NOT EXISTS`) —
   the `schema_migrations` tracking table already stops double-runs, and a hard
   failure on a repeat is a useful signal.

## Current tables

No table uses an auto-increment id — every primary key is either a real
natural/business key (`staff.code`, `courses.code`, `rooms.code`, a
timetable slot's `(room_code, day_of_week, start_hour)`) or, where no
attribute is genuinely unique, a generated UUID. See each migration file's
header comment for the reasoning behind its specific key.

| Table | Migration | Notes |
|---|---|---|
| `staff` | `001_create_staff.sql` | Merges the old `users`+`lecturers`+`instructors`; PK `code` |
| `rooms` | `002_create_rooms.sql` | PK `code` |
| `courses` | `003_create_courses.sql` | PK `code` |
| `course_staff` | `004_create_course_staff.sql` | Replaces `course_lecturers`+`course_instructors`; `assignment_role` per course |
| `timetable_sessions` | `005_create_timetable_sessions.sql` | PK `(room_code, day_of_week, start_hour)` — makes double-booking impossible |
| `assignments` | `006_create_assignments.sql` | Weekly topic per session |
| `notifications` | `007_create_notifications.sql` | PK is a UUID; no `is_read` here |
| `notification_recipients` | `008_create_notification_recipients.sql` | Per-recipient `is_read` |
| `leave_requests` | `009_create_leave_requests.sql` | PK is a UUID |
| `leave_days` | `009_create_leave_requests.sql` | One row per leave date + its cover; unique keys stop double leave / double cover on a day |
| `workload_tasks` | `010_create_workload_tasks.sql` | PK is a UUID |
| `chat_rooms` | `011_create_chat_rooms.sql` | PK is a UUID; scoped to a course |
| `chat_participants` | `012_create_chat_participants.sql` | Chat membership |
| `messages` | `013_create_messages.sql` | PK is a UUID |
| `reschedule_requests` | `014_create_reschedule_requests.sql` | PK is a UUID |
| `support_requests` | `015_create_support_requests.sql` | PK is a UUID |
| `terms` | `030_create_terms.sql` *(Phase 8)* | One row per semester = one timetable version: year, semester, start date, weeks, status `draft` → `pending_approval` → `published` → `archived`. Only one can be published (the current term). Created by Part 1 as a stand-in; Part 2 owns it. Seed `030_terms.sql` has fixed ids |
| `course_support` | `040_create_course_support.sql` | Workload: one row per course the Coordinator has set up: type (practicals / tutorials / assignment marking / coordination), target headcount, weekly hours, students, TAL/TI lecturer and share. NULL = the default (the type follows the timetable). PK `course_code`. The matrix lists every course of the semester |
| `course_support_staff` | `041_create_course_support_staff.sql` | Workload: who is allocated to each course; PK `(course_code, staff_code)` |
| `allocation_pauses` | `042_create_allocation_pauses.sql` | A row = the member is temporarily paused from new allocations; PK `staff_code` |
| *(043 is not used)* | — | It was `staff_busy_slots` (personal weekly busy hours), removed on 2026-11-28 before it was merged. Rebuild with `--fresh --seed` |
| `duty_requests` | `044_create_duty_requests.sql` | A request for support staff on one timetable session, sent by its lecturer or by an instructor on the lecturer's behalf (`sent_by_code`); category, headcount, status (pending / approved / rejected / cancelled) and the decision; PK is a UUID |
| `duty_request_staff` | `045_create_duty_request_staff.sql` | Instructors named on a duty request; PK `(request_id, staff_code)` |
| `duties` | `046_create_duties.sql` | One dated duty on the board: one per date of an approved request, or added by the Coordinator (`request_id` NULL). A cancelled duty is deleted, and History keeps a 'cancelled' row; PK is a UUID |
| *(Phase 8)* | 040, 041, 044, 046, 048 edited in place | Each gets `term_id` (FK `terms`, RESTRICT): Workload settings, allocations, requests, duties and History belong to one semester. `course_support` also gets `frozen_*` (a past term's type and hours, written when it's archived). Seed `046_past_term.sql` fills the archived 2025/26 term. Rebuild with `--fresh --seed` |
| `duty_assignments` | `047_create_duty_assignments.sql` | Who is on each duty and how (auto / requested / manual / cover / replacement); PK `(duty_id, staff_code)` |
| `allocation_log` | `048_create_allocation_log.sql` | Append-only Workload history with snapshot names (no FK to courses/duties); PK is a UUID |
| `duty_request_dates` | `049_create_duty_request_dates.sql` | The dates ticked on a duty request (one row each); PK `(request_id, duty_date)` |
| `timetable_schedule_requests` | `050_create_schedule_requests.sql` | A staff member asks for weekly timetable slots for a course; the Coordinator approves or rejects. UUID PK, `term_id` (RESTRICT), session type, weeks, status (pending / approved / rejected / cancelled) and the decision (`decided_by`, `decided_at`, `decision_note`). Moved out of 005, which had them appended with INT ids |
| `timetable_schedule_request_slots` | `050_create_schedule_requests.sql` | The weekly slots of a schedule request; PK `(request_id, day_of_week, start_hour)`, hours 8 AM to 5 PM |
| *(051)* `duty_requests` groups | `051_alter_duty_requests_groups.sql` | Adds `kind` (session / extra), `group_id`, `group_no`, `group_size`: the Assign Staff bar saves one request per group, linked by `group_id`, and a group is approved, rejected or withdrawn as one |
| *(066)* `courses.taught_with` + view `course_sessions` | `066_alter_courses_taught_with.sql` | Twin courses: an SCS course taught together with an IS course (ENH1303 with EN1203) names it in `taught_with`. The shared class is stored once, under the IS code. The view `course_sessions` lists every session once per course that attends it (the twin's copy carries the twin's code, department and year; `row_course` is the stored course). Course and year queries read the view; room queries read `timetable_sessions` |

Not every page reads from these tables yet. Until 2026-12-02 this section
said there was no hardcoded data in the Timetable Officer's screens, which
wasn't true: the timetable page had a fixed year list (2024/2025), made-up
past-year grids with old course codes, and a "Publish" button that only
wrote to the browser's localStorage. Those are gone now. The year list comes
from `terms`, and any year other than the current one says its time table
is not kept, because `timetable_sessions` holds a single live time table
with no term column.

Pages that still show fixed sample data:
- **Messages** (`MessagesController`): the conversations are PHP arrays.
- **Requests** (`/instructor/requests`, not in the sidebar): static rows.
  Nothing reads `support_requests` (015).

The other pages read the database. They render against an empty database,
and `--seed` loads the sample rows.

## Seeded accounts

`seeds/001_staff.sql` loads one login per role/position so every dashboard
can be exercised without registering a new account. **Every seeded account
shares the same placeholder password: `Password123!`** (bcrypt hash baked
into the seed file — see its header comment).

`role`/`academic_rank` are the base identity; `position` is an **additive**
extra on top of `academic_staff` (a Coordinator is still `academic_rank =
'junior'`, an In-Charge is still `'senior'`) — see `001_create_staff.sql`'s
header for the full reasoning, and `016_alter_staff_registration.sql` for
the `status`/`phone` columns added for the registration-approval workflow.

| Role / position | Dashboard | Email | Name |
|---|---|---|---|
| Timetable Officer | `/timetable` | `tmo@ucsc.cmb.ac.lk` | T. M. Officer |
| Coordinator (`academic_staff`, junior + `position=coordinator`) | `/instructor/timetable` + **Staff** tab | `mka@ucsc.cmb.ac.lk` | Mr. Kwame Addo |
| In-Charge (`academic_staff`, senior + `position=in_charge`) | `/instructor/timetable` + **Staff** + **Accounts** tabs | `dsc@ucsc.cmb.ac.lk` | Dr. Sarah Chen |
| Lecturer / junior staff (`academic_staff`, junior, no position) | `/instructor/timetable` | `mad@`, `mab@`, `mat@`, `mko@`, `mem@`, `meq@`, `mna@`, `tmf@`, `myd@`, `myb@` `ucsc.cmb.ac.lk` | Ato Baidoo, Adom Boateng, Atta Tetteh, Kojo Amoah, Efua Mensah, Esi Quaye, Nana Ama, Thilini Fernando, Yaa Darko, Yaw Bediako |
| Senior Lecturer (`academic_staff`, senior, no position) | `/instructor/timetable` | `dad@`, `dep@`, `dfa@`, `dka@`, `dlo@`, `dlw@`, `pdn@`, `pjo@`, `pka@`, `prm@` `ucsc.cmb.ac.lk` | Amara Diallo, Elena Petrov, Fatima Ahmed, Kofi Anning, Linda Osei, Liu Wei, David Nkrumah, James Osei, Kweku Asante, Richard Mensah |

New self-registrations via `/signup` are **not** in this table — they land
with `status = 'pending'` and no role until a Coordinator or In-Charge
approves them from `/coordinator/staff`.

## Seeing the data

XAMPP bundles phpMyAdmin: <http://localhost/phpmyadmin> → `staffsync_db`.
CLI: `/opt/lampp/bin/mysql -u root staffsync_db`
