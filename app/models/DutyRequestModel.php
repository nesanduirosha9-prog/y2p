<?php

namespace app\models;

use app\core\Database;
use app\core\Uuid;
use PDO;

// DutyRequestModel: requests for support staff for a timetable session
// (duty_requests, 044; the people named, duty_request_staff, 045; the dates
// ticked, duty_request_dates, 049).
//
// Sent from the Assign Staff panel on the staff timetable by a course's
// lecturer, or by one of its instructors on behalf of the lecturer in charge
// (instructor\DutyRequestsController). Decided at the top of the
// Coordinator's Workload → Duties tab (coordinator\DutiesController).
//
//   create()       a new request with its dates and named staff
//   pending()      every request still waiting (the Coordinator's list)
//   forCourse()    one course's requests that a person sent or that are in
//                  their name, any status (the panel's "your requests")
//   lockPending()  one pending request, locked for the approving transaction
//   markApproved() / reject() / cancelOwn()  change the status
//
// A request is never deleted: its status changes (pending → approved /
// rejected / cancelled), with who decided, when, and why. The duties an
// approval creates point back to it through duties.request_id.
class DutyRequestModel
{
    /** The request categories (044) => what the page shows. */
    public const CATEGORIES = [
        'practical'  => 'Practical support',
        'tutorial'   => 'Tutorial support',
        'assessment' => 'Assessment / invigilation',
    ];

    /**
     * The category a request from a session starts with, from the session's
     * type: lab/practical -> practical, tutorial -> tutorial, a lecture ->
     * assessment (an in-class test or invigilation). The sender can change it.
     */
    public static function categoryFor(string $sessionType): string
    {
        return match ($sessionType) {
            'lab', 'practical' => 'practical',
            'tutorial'         => 'tutorial',
            default            => 'assessment',
        };
    }

    /**
     * Saves a new request, its dates and its named staff, inside the caller's
     * transaction. Returns the new id. $r:
     *   ['requester' => 'PRM', 'sent_by' => 'MAB', 'course' => 'CS2201',
     *    'category' => 'practical', 'title' => '…', 'room' => 'LAB-B' or '',
     *    'start_hour' => 8, 'duration_hours' => 2, 'headcount' => 3, 'note' => '']
     * The controller has checked every value first.
     */
    public function create(PDO $pdo, array $r, array $dates, array $named): string
    {
        $id = Uuid::v4();
        $pdo->prepare(
            "INSERT INTO duty_requests (id, requester_code, sent_by_code, course_code, category, title, room_code,
                                        start_hour, duration_hours, headcount, note)
             VALUES (:id, :requester, :sent_by, :course, :category, :title, :room,
                     :start, :duration, :headcount, :note)"
        )->execute([
            'id'        => $id,
            'requester' => $r['requester'],
            'sent_by'   => $r['sent_by'],
            'course'    => $r['course'],
            'category'  => $r['category'],
            'title'     => $r['title'],
            'room'      => $r['room'] === '' ? null : $r['room'],
            'start'     => $r['start_hour'],
            'duration'  => $r['duration_hours'],
            'headcount' => $r['headcount'],
            'note'      => $r['note'] === '' ? null : $r['note'],
        ]);

        $addDate = $pdo->prepare("INSERT INTO duty_request_dates (request_id, duty_date) VALUES (:id, :date)");
        foreach ($dates as $date) {
            $addDate->execute(['id' => $id, 'date' => $date]);
        }
        $addStaff = $pdo->prepare("INSERT INTO duty_request_staff (request_id, staff_code) VALUES (:id, :code)");
        foreach ($named as $code) {
            $addStaff->execute(['id' => $id, 'code' => $code]);
        }
        return $id;
    }

    /**
     * Every pending request, earliest first:
     *   ['id' => '…', 'requester' => 'PRM', 'requester_name' => 'Prof. R. Munasinghe',
     *    'sent_by' => 'MAD', 'sent_by_name' => 'Mr. A. Dias',     (who sent it; = requester if the lecturer did)
     *    'course' => 'CS2201', 'course_name' => '…', 'category' => 'practical',
     *    'duty' => 'Data Structures Lab Test', 'room' => 'LAB-B',
     *    'dates' => ['2026-11-30', …],                           (the ticked dates, in order)
     *    'date' => '2026-11-30', 'weeks' => 1,                   (the first date and how many dates)
     *    'slots' => ['8-9', '9-10'], 'start_hour' => 8, 'duration_hours' => 2,
     *    'requested_staff' => ['MAB', 'TSS'], 'headcount' => 3, 'note' => '',
     *    'on_course' => 4,                                       (instructors the Coordinator put on the course)
     *    'status' => 'pending', 'decision_note' => '', 'allocated' => []]
     */
    public function pending(): array
    {
        return $this->fetch("q.status = 'pending'", []);
    }

    /**
     * $course's requests that $staff sent or that were sent in their name,
     * newest first, any status. For an approved one, 'allocated' lists who
     * is on its duties now.
     */
    public function forCourse(string $course, string $staff): array
    {
        $rows = $this->fetch(
            "q.course_code = :course AND (q.requester_code = :me OR q.sent_by_code = :me2)",
            ['course' => $course, 'me' => $staff, 'me2' => $staff]
        );
        return array_reverse($rows);   // fetch() is oldest first
    }

    /**
     * One pending request, LOCKED (SELECT … FOR UPDATE) until the caller's
     * transaction ends, or null if it is not pending any more.
     * Call it inside a transaction.
     */
    public function lockPending(string $id): ?array
    {
        $rows = $this->fetch("q.id = :id AND q.status = 'pending'", ['id' => $id], true);
        return $rows[0] ?? null;
    }

    /** One request by id, any status, in the pending() shape, or null. */
    public function find(string $id): ?array
    {
        $rows = $this->fetch('q.id = :id', ['id' => $id]);
        return $rows[0] ?? null;
    }

    /** Marks a request approved by $by, now. Inside the caller's transaction. */
    public function markApproved(PDO $pdo, string $id, string $by): void
    {
        $pdo->prepare(
            "UPDATE duty_requests
             SET status = 'approved', decided_by = :by, decided_at = NOW()
             WHERE id = :id AND status = 'pending'"
        )->execute(['id' => $id, 'by' => $by]);
    }

    /**
     * Rejects a pending request, with an optional reason the sender and the
     * lecturer are told. Returns false (and changes nothing) if it was not pending.
     */
    public function reject(string $id, string $by, ?string $note): bool
    {
        $stmt = Database::getConnection()->prepare(
            "UPDATE duty_requests
             SET status = 'rejected', decided_by = :by, decided_at = NOW(), decision_note = :note
             WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute(['id' => $id, 'by' => $by, 'note' => $note]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Withdraws a pending request. Only its sender or the lecturer it is for
     * may: false (nothing changed) for anyone else, or if it was not pending.
     */
    public function cancelOwn(string $id, string $staff): bool
    {
        $stmt = Database::getConnection()->prepare(
            "UPDATE duty_requests
             SET status = 'cancelled', decided_at = NOW()
             WHERE id = :id AND status = 'pending' AND (requester_code = :me OR sent_by_code = :me2)"
        );
        $stmt->execute(['id' => $id, 'me' => $staff, 'me2' => $staff]);
        return $stmt->rowCount() === 1;
    }

    /**
     * The shared query. $where is always one of the fixed strings above,
     * never user input; the VALUES go in $params. $forUpdate adds FOR UPDATE.
     */
    private function fetch(string $where, array $params, bool $forUpdate = false): array
    {
        $pdo = Database::getConnection();

        // 1. The requests, with names, the course title, and how many
        //    instructors the Coordinator has put on the course.
        $stmt = $pdo->prepare(
            "SELECT q.id, q.requester_code, r.name AS requester_name, q.sent_by_code, sb.name AS sent_by_name,
                    q.course_code, c.title AS course_name, q.category, q.title, q.room_code,
                    q.start_hour, q.duration_hours, q.headcount, q.note, q.status, q.decision_note,
                    (SELECT MIN(d.duty_date) FROM duty_request_dates d WHERE d.request_id = q.id) AS first_date,
                    (SELECT COUNT(*) FROM course_support_staff ss WHERE ss.course_code = q.course_code) AS on_course
             FROM duty_requests q
             JOIN staff r    ON r.code = q.requester_code
             LEFT JOIN staff sb ON sb.code = q.sent_by_code
             JOIN courses c  ON c.code = q.course_code
             WHERE $where
             ORDER BY first_date, q.start_hour, q.created_at, q.id" . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return [];
        }

        // 2. Their dates, named staff and (for approved ones) who is on the
        //    duties now. One placeholder per request id (:r0, :r1, …).
        $placeholders = [];
        $ids = [];
        foreach ($rows as $i => $r) {
            $placeholders[] = ':r' . $i;
            $ids['r' . $i] = $r['id'];
        }
        $in = implode(', ', $placeholders);

        $dates = [];   // request id => ['2026-11-30', …]
        $stmt = $pdo->prepare("SELECT request_id, duty_date FROM duty_request_dates WHERE request_id IN ($in) ORDER BY duty_date");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $dates[$d['request_id']][] = $d['duty_date'];
        }

        $named = [];   // request id => [code, …]
        $stmt = $pdo->prepare("SELECT request_id, staff_code FROM duty_request_staff WHERE request_id IN ($in) ORDER BY staff_code");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $n) {
            $named[$n['request_id']][] = $n['staff_code'];
        }

        $allocated = [];   // request id => [code, …] on its duties
        $stmt = $pdo->prepare(
            "SELECT DISTINCT d.request_id, a.staff_code
             FROM duties d JOIN duty_assignments a ON a.duty_id = d.id
             WHERE d.request_id IN ($in) ORDER BY a.staff_code"
        );
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $allocated[$a['request_id']][] = $a['staff_code'];
        }

        $out = [];
        foreach ($rows as $r) {
            $myDates = $dates[$r['id']] ?? [];
            $out[] = [
                'id'              => $r['id'],
                'requester'       => $r['requester_code'],
                'requester_name'  => $r['requester_name'],
                'sent_by'         => $r['sent_by_code'] ?? $r['requester_code'],
                'sent_by_name'    => $r['sent_by_name'] ?? $r['requester_name'],
                'course'          => $r['course_code'],
                'course_name'     => $r['course_name'],
                'category'        => $r['category'],
                'duty'            => $r['title'],
                'room'            => $r['room_code'] ?? '',
                'dates'           => $myDates,
                'date'            => $myDates[0] ?? '',
                'weeks'           => count($myDates),
                'slots'           => DutyModel::slotsFor((int) $r['start_hour'], (int) $r['duration_hours']),
                'start_hour'      => (int) $r['start_hour'],
                'duration_hours'  => (int) $r['duration_hours'],
                'requested_staff' => $named[$r['id']] ?? [],
                'headcount'       => (int) $r['headcount'],
                'note'            => $r['note'] ?? '',
                'on_course'       => (int) $r['on_course'],
                'status'          => $r['status'],
                'decision_note'   => $r['decision_note'] ?? '',
                'allocated'       => $allocated[$r['id']] ?? [],
            ];
        }
        return $out;
    }
}
