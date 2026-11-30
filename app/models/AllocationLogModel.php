<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use app\core\Uuid;
use PDO;

// AllocationLogModel: allocation_log (migration 048), the Workload page's
// History tab.
//
// The log is APPEND-ONLY: this class only ever INSERTs. Nothing in the
// application UPDATEs or DELETEs a log row, so History is a record of what
// happened that nobody can edit afterwards. The tables that hold the CURRENT
// state (course_support_staff, duty_assignments) delete rows freely, because
// every change to them writes its event here first.
//
// record() uses the shared Database::getConnection(), the same PDO object
// the caller is using, so when a model calls it inside an open transaction
// the log row commits or rolls back together with the change it describes.
//
// Writers: AllocationWriter (matrix changes, kind = 'course') and
// DutyModel (duty changes, kind = 'duty').
// Reader: history(), the History tab's records (Phase 5).
//
// PER TERM (Phase 8, 2026-11-28): every row belongs to a semester term
// (term_id, terms 030) and keeps a copy of its name (term_label, "Semester 1
// 2026/27"), like the other snapshots. The writer passes them: the course's
// current term, or the duty's own term. history() reads ONE term by its id,
// so an archived term's History is still there, unchanged, after the next
// term is published.
class AllocationLogModel
{
    /**
     * Writes one event. $r needs term_id, term_label, kind, event_date,
     * staff_code, how, course_code, course_name and title; every other column
     * is optional and stored as NULL when left out. The id is generated here.
     */
    public function record(array $r): void
    {
        $optional = [
            'note'           => null,
            'lecturer_code'  => null,
            'lecturer_name'  => null,
            'start_hour'     => null,
            'duration_hours' => null,
            'duty_id'        => null,
            'actor_code'     => null,
        ];

        // + keeps the left side's keys: the values given in $r win, and any
        // optional column $r did not mention falls back to NULL.
        // occurred_at from the Clock (not the column's default), so a change
        // made on a demo or test date is filed under that date's week.
        $params = ['id' => Uuid::v4(), 'occurred_at' => Clock::nowSqlMicro()] + $r + $optional;

        Database::getConnection()->prepare(
            "INSERT INTO allocation_log (id, occurred_at, term_id, term_label, kind, event_date, staff_code, how, note,
                    course_code, course_name, lecturer_code, lecturer_name, title,
                    start_hour, duration_hours, duty_id, actor_code)
             VALUES (:id, :occurred_at, :term_id, :term_label, :kind, :event_date, :staff_code, :how, :note,
                    :course_code, :course_name, :lecturer_code, :lecturer_name, :title,
                    :start_hour, :duration_hours, :duty_id, :actor_code)"
        )->execute($params);
    }

    /** The kinds of duty event that show as soon as they happen (see history()). */
    private const CHANGES = ['removed', 'cancelled'];

    /**
     * The History tab's records for term $term (a TermModel term), one per
     * log row:
     *   ['kind' => 'duty', 'date' => '2026-11-24', 'week' => '2026-11-23',
     *    'staff' => 'MKO', 'course' => 'CS2203', 'course_name' => 'Operating Systems',
     *    'lecturer' => 'DEP', 'lecturer_name' => '…', 'title' => 'OS Practical Supervision',
     *    'slots' => ['8-9', '9-10'], 'how' => 'requested', 'note' => 'named by DEP',
     *    'at' => '2026-11-27 18:04:18.041133', 'happened' => '2026-11-27']
     *
     * WHAT shows (decided 2026-11-28):
     *   - course rows (allocated / added / removed): always, at once;
     *   - who was on a duty (auto, requested, manual, cover, replacement):
     *     only once the duty's day has passed (its date is before $today),
     *     because an upcoming duty still lives on the Duties tab;
     *   - a removal or a cancellation: at once, even for an upcoming duty.
     *
     * WHERE it is filed (`week`, which History's week picker uses): the
     * Monday of the row's `date`, except for a change to an UPCOMING duty,
     * which is filed under the week it HAPPENED (`happened`, from
     * occurred_at), because History's week picker never goes into the
     * future. Its `date` still says the duty's own date.
     *
     * `at` (occurred_at, to the microsecond) orders events of the same day.
     * Only rows of $term, by its id (until Phase 8: every row dated from the
     * semester start). $today is the REAL today, also for a past term, so
     * the rules above still say what had happened by now. Read only: nothing
     * here changes the log.
     */
    public function history(array $term, string $today): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT kind, event_date, staff_code, how, note, course_code, course_name,
                    lecturer_code, lecturer_name, title, start_hour, duration_hours, occurred_at
             FROM allocation_log
             WHERE term_id = :term
             ORDER BY event_date, occurred_at"
        );
        $stmt->execute(['term' => $term['id']]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $isChange = in_array($r['how'], self::CHANGES, true);

            // Who was on a duty: not until its day has passed.
            if ($r['kind'] === 'duty' && !$isChange && $r['event_date'] >= $today) {
                continue;
            }

            $happened = substr($r['occurred_at'], 0, 10);           // '2026-11-27'
            // A change to an upcoming duty is filed under the week it happened.
            $filedOn  = $r['event_date'] > $today ? $happened : $r['event_date'];

            $out[] = [
                'kind'          => $r['kind'],
                'date'          => $r['event_date'],
                'week'          => self::mondayOf($filedOn),
                'staff'         => $r['staff_code'],
                'course'        => $r['course_code'],
                'course_name'   => $r['course_name'],
                'lecturer'      => $r['lecturer_code'] ?? '',
                'lecturer_name' => $r['lecturer_name'] ?? '',
                'title'         => $r['title'],
                'slots'         => $r['start_hour'] === null ? [] : DutyModel::slotsFor((int) $r['start_hour'], (int) $r['duration_hours']),
                'how'           => $r['how'],
                'note'          => $r['note'] ?? '',
                'at'            => $r['occurred_at'],
                'happened'      => $happened,
            ];
        }
        return $out;
    }

    /** The Monday of the week $iso falls in ('YYYY-MM-DD'). */
    private static function mondayOf(string $iso): string
    {
        $day = new \DateTimeImmutable($iso);
        return $day->modify('-' . ((int) $day->format('N') - 1) . ' days')->format('Y-m-d');
    }
}
