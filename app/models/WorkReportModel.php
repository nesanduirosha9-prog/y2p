<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use app\core\Uuid;
use DateTimeImmutable;
use PDO;

// WorkReportModel: monthly work reports (Phase 9 steps 4–5, guide
// 11-PHASE9.md §5). They replace the weekly star ratings.
//
// Once a month an instructor lists, per course they support, the work they
// did and submits it. A lecturer of the course ticks what they acknowledge
// and writes one comment. Tables 050 work_reports and 051 work_report_items.
//
// Who sees what (every reader goes through one of these):
//   forInstructor()  the instructor: their items and the status, NEVER the
//                    ticks or the comment
//   forLecturer()    a lecturer: the submitted reports of their courses, with
//                    their ticks and comment
//   forReview()      Coordinator, In-Charge: everything, plus who hasn't
//                    submitted
//
// Errors are exceptions the controller turns into an answer:
//   \InvalidArgumentException  400  bad input (unknown month, empty item, …)
//   \DomainException           its code: 403 (not your course), 404, or 409
//                              (the term is closed, already evaluated, …)
class WorkReportModel
{
    public const MAX_ITEMS  = 30;
    public const MAX_LENGTH = 500;     // one item, as the column (051)
    public const MAX_COMMENT = 2000;

    // ------------------------------------------------------------------
    // Months
    // ------------------------------------------------------------------

    /**
     * The months of $term, 'YYYY-MM', from the month it starts in to the
     * month of its term_end (exams and project evaluation included). With
     * $upToToday, only up to the current month: nobody reports on a month
     * that hasn't started.
     */
    public static function months(array $term, bool $upToToday = true): array
    {
        $last = substr($term['term_end'], 0, 7);
        if ($upToToday) {
            $last = min($last, substr(Clock::today(), 0, 7));
        }
        $out = [];
        $m = new DateTimeImmutable(substr($term['start_date'], 0, 7) . '-01');
        while ($m->format('Y-m') <= $last) {
            $out[] = $m->format('Y-m');
            $m = $m->modify('+1 month');
        }
        return $out;
    }

    /** '2026-11' -> 'November 2026'. */
    public static function monthLabel(string $ym): string
    {
        return (new DateTimeImmutable($ym . '-01'))->format('F Y');
    }

    // ------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------

    /**
     * The instructor's reports in $term: one entry per course they support
     * per month so far, newest month first, whether written or not:
     *   ['course' => 'SCS1312', 'course_name' => '…', 'lecturer' => 'DSC', 'lecturer_name' => '…',
     *    'month' => '2026-11', 'month_label' => 'November 2026',
     *    'id' => '…' or null, 'status' => 'none' | 'draft' | 'submitted' | 'evaluated',
     *    'submitted_at' => '…' or null, 'items' => ['Ran the labs', …]]
     * No ticks, no comment, no evaluator: the instructor only sees the status.
     */
    public function forInstructor(string $me, array $term): array
    {
        $saved = [];
        foreach ($this->reports(['r.term_id = :term', 'r.staff_code = :me'], ['term' => $term['id'], 'me' => $me]) as $r) {
            $saved[$r['course_code'] . '|' . $r['month']] = $r;
        }
        $courses = $this->coursesOf($me, $term);
        $out = [];
        foreach (array_reverse(self::months($term)) as $month) {
            foreach ($courses as $c) {
                $r = $saved[$c['code'] . '|' . $month] ?? null;
                $out[] = [
                    'course'        => $c['code'],
                    'course_name'   => $c['name'],
                    'lecturer'      => $c['lecturer'] ?? '',
                    'lecturer_name' => $c['lecturer_name'] ?? '',
                    'month'         => $month,
                    'month_label'   => self::monthLabel($month),
                    'id'            => $r['id'] ?? null,
                    'status'        => $r['status'] ?? 'none',
                    'submitted_at'  => $r['submitted_at'] ?? null,
                    'items'         => $r ? array_column($r['items'], 'description') : [],
                ];
            }
        }
        return $out;
    }

    /**
     * The submitted and evaluated reports of the courses $lecturer teaches in
     * $term, newest month first, each with its items, ticks and comment
     * (shape: reports()).
     */
    public function forLecturer(string $lecturer, array $term): array
    {
        $mine = array_column(array_filter(
            (new CourseWorkloadModel())->courses($term),
            fn($c) => in_array($lecturer, $c['lecturers'], true)
        ), 'code');
        if ($mine === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($mine), '?'));
        return $this->reports(
            ['r.term_id = ?', "r.status IN ('submitted', 'evaluated')", "r.course_code IN ($in)"],
            array_merge([$term['id']], $mine)
        );
    }

    /**
     * Everything in $term for the Coordinator and the In-Charge: every
     * report (drafts included, so they can see work in progress), plus one
     * 'none' row per course instructor who hasn't started that month's
     * report. $month narrows it to one month.
     * Rows: reports()'s shape; a 'none' row has id null and no items.
     */
    public function forReview(array $term, ?string $month = null): array
    {
        $where = ['r.term_id = :term'];
        $args = ['term' => $term['id']];
        if ($month !== null) {
            $where[] = 'r.month = :month';
            $args['month'] = $month;
        }
        $rows = $this->reports($where, $args);

        $have = [];
        foreach ($rows as $r) {
            $have[$r['course_code'] . '|' . $r['staff_code'] . '|' . $r['month']] = true;
        }
        $names = array_column((new CourseWorkloadModel())->roster(), 'name', 'code');
        $courses = (new CourseWorkloadModel())->courses($term);
        foreach ($month === null ? self::months($term) : [$month] as $m) {
            foreach ($courses as $c) {
                foreach ($c['instructors'] as $code) {
                    if (!isset($have[$c['code'] . '|' . $code . '|' . $m])) {
                        $rows[] = $this->emptyRow($c, $code, $names[$code] ?? $code, $m);
                    }
                }
            }
        }
        usort($rows, fn($a, $b) => [$b['month'], $a['course_code'], $a['staff_code']] <=> [$a['month'], $b['course_code'], $b['staff_code']]);
        return $rows;
    }

    // ------------------------------------------------------------------
    // Writes
    // ------------------------------------------------------------------

    /** Saves the instructor's items without sending them. Returns forInstructor()'s entry. */
    public function saveDraft(string $me, array $term, string $course, string $month, array $items): array
    {
        return $this->write($me, $term, $course, $month, $items, false);
    }

    /**
     * Saves and submits: the course's lecturers can now evaluate it, and are
     * told. A submitted report can still be edited (and submitted again)
     * until it is evaluated.
     */
    public function submit(string $me, array $term, string $course, string $month, array $items): array
    {
        return $this->write($me, $term, $course, $month, $items, true);
    }

    /**
     * A lecturer of the report's course evaluates it: $acknowledged are the
     * item positions they tick (the rest become 0), $comment their one
     * comment (may be empty). Once per report.
     *
     * The grace period: the term may already be archived (the next one is
     * published while project evaluation runs), so this is allowed until the
     * term's term_end, not only while it is current.
     */
    public function evaluate(string $lecturer, string $reportId, array $acknowledged, string $comment): array
    {
        $comment = trim($comment);
        if (mb_strlen($comment) > self::MAX_COMMENT) {
            throw new \InvalidArgumentException('The comment is too long (at most ' . self::MAX_COMMENT . ' characters).');
        }
        $ticks = array_map('intval', $acknowledged);

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM work_reports WHERE id = :id FOR UPDATE");
            $stmt->execute(['id' => $reportId]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                throw new \DomainException('That report does not exist.', 404);
            }
            $term = TermModel::find($r['term_id']);
            // Open: the current term, or an archived one until its term_end.
            if ($term === null || !in_array($term['status'], ['published', 'archived'], true)
                || ($term['status'] === 'archived' && Clock::today() > $term['term_end'])) {
                throw new \DomainException(($term ? TermModel::label($term) : 'That semester') . ' is closed: its reports can no longer be evaluated.', 409);
            }
            $course = $this->course($term, $r['course_code']);
            if ($course === null || !in_array($lecturer, $course['lecturers'], true)) {
                throw new \DomainException('Only a lecturer of ' . $r['course_code'] . ' can evaluate this report.', 403);
            }
            if ($r['status'] === 'draft') {
                throw new \DomainException('This report has not been submitted yet.', 409);
            }
            if ($r['status'] === 'evaluated') {
                throw new \DomainException('This report has already been evaluated.', 409);
            }

            $pdo->prepare("UPDATE work_report_items SET acknowledged = 0 WHERE report_id = :id")->execute(['id' => $reportId]);
            if ($ticks) {
                $in = implode(',', array_fill(0, count($ticks), '?'));
                $pdo->prepare("UPDATE work_report_items SET acknowledged = 1 WHERE report_id = ? AND position IN ($in)")
                    ->execute(array_merge([$reportId], $ticks));
            }
            $pdo->prepare(
                "UPDATE work_reports
                 SET status = 'evaluated', evaluated_by = :by, evaluated_at = :at, comment = :comment
                 WHERE id = :id"
            )->execute(['by' => $lecturer, 'at' => Clock::nowSql(), 'comment' => $comment === '' ? null : $comment, 'id' => $reportId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        // After the commit; a failed notification never undoes the evaluation.
        $this->notify([$r['staff_code']], 'success', 'Monthly report evaluated',
            'Your ' . (new DateTimeImmutable($r['month'] . '-01'))->format('F') . ' report for ' . $r['course_code'] . ' was evaluated.');

        return $this->reports(['r.id = :id'], ['id' => $reportId])[0];
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function write(string $me, array $term, string $course, string $month, array $items, bool $submit): array
    {
        TermModel::assertWritable($term);             // the current term only
        $c = $this->course($term, $course);
        if ($c === null || !in_array($me, $c['instructors'], true)) {
            throw new \DomainException('You are not an instructor of ' . $course . ' this semester.', 403);
        }
        if (!in_array($month, self::months($term), true)) {
            throw new \InvalidArgumentException('Pick a month of this semester, up to the current one.');
        }
        $items = $this->cleanItems($items);
        if ($submit && $items === []) {
            throw new \InvalidArgumentException('Add at least one piece of work before submitting.');
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT id, status FROM work_reports
                 WHERE term_id = :term AND course_code = :course AND staff_code = :me AND month = :month
                 FOR UPDATE"
            );
            $stmt->execute(['term' => $term['id'], 'course' => $course, 'me' => $me, 'month' => $month]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($r && $r['status'] === 'evaluated') {
                throw new \DomainException('This report has been evaluated: it can no longer be changed.', 409);
            }
            // A submitted report stays submitted when edited: the lecturer sees the change.
            $status = $submit || ($r && $r['status'] === 'submitted') ? 'submitted' : 'draft';
            if ($r) {
                $id = $r['id'];
                $pdo->prepare(
                    "UPDATE work_reports SET status = :status,
                            submitted_at = IF(:submit, :at, submitted_at)
                     WHERE id = :id"
                )->execute(['status' => $status, 'submit' => (int) $submit, 'at' => Clock::nowSql(), 'id' => $id]);
                $pdo->prepare("DELETE FROM work_report_items WHERE report_id = :id")->execute(['id' => $id]);
            } else {
                $id = Uuid::v4();
                $pdo->prepare(
                    "INSERT INTO work_reports (id, term_id, course_code, staff_code, month, status, submitted_at)
                     VALUES (:id, :term, :course, :me, :month, :status, :at)"
                )->execute(['id' => $id, 'term' => $term['id'], 'course' => $course, 'me' => $me, 'month' => $month,
                            'status' => $status, 'at' => $submit ? Clock::nowSql() : null]);
            }
            $ins = $pdo->prepare("INSERT INTO work_report_items (report_id, position, description) VALUES (:id, :pos, :text)");
            foreach ($items as $i => $text) {
                $ins->execute(['id' => $id, 'pos' => $i + 1, 'text' => $text]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        if ($submit) {
            $this->notify($c['lecturers'], 'info', 'Monthly report submitted',
                $me . ' submitted the ' . self::monthLabel($month) . ' report for ' . $course . '.');
        }
        foreach ($this->forInstructor($me, $term) as $row) {
            if ($row['course'] === $course && $row['month'] === $month) {
                return $row;
            }
        }
        throw new \LogicException('saved report not found');
    }

    /** Trimmed, empty lines dropped, at most MAX_ITEMS of at most MAX_LENGTH. */
    private function cleanItems(array $items): array
    {
        $out = [];
        foreach ($items as $text) {
            if (!is_string($text)) {
                throw new \InvalidArgumentException('Each piece of work must be text.');
            }
            $text = trim(preg_replace('/\s+/u', ' ', $text));
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > self::MAX_LENGTH) {
                throw new \InvalidArgumentException('Each piece of work can be at most ' . self::MAX_LENGTH . ' characters.');
            }
            $out[] = $text;
        }
        if (count($out) > self::MAX_ITEMS) {
            throw new \InvalidArgumentException('A report can list at most ' . self::MAX_ITEMS . ' pieces of work.');
        }
        return $out;
    }

    /** The courses $me supports in $term (CourseWorkloadModel::courses()' instructors). */
    private function coursesOf(string $me, array $term): array
    {
        return array_values(array_filter((new CourseWorkloadModel())->courses($term),
            fn($c) => in_array($me, $c['instructors'], true)));
    }

    /** One course row of $term, or null. */
    private function course(array $term, string $code): ?array
    {
        foreach ((new CourseWorkloadModel())->courses($term) as $c) {
            if ($c['code'] === $code) {
                return $c;
            }
        }
        return null;
    }

    /**
     * Report rows matching $where (ANDed), each with its items:
     *   ['id', 'term_id', 'course_code', 'course_name', 'staff_code', 'staff_name', 'month', 'month_label',
     *    'status', 'submitted_at', 'evaluated_by', 'evaluated_by_name', 'evaluated_at', 'comment',
     *    'items' => [['position' => 1, 'description' => '…', 'acknowledged' => true|false|null], …],
     *    'acknowledged' => 2]   how many items are ticked
     */
    private function reports(array $where, array $args): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "SELECT r.id, r.term_id, r.course_code, c.title AS course_name, r.staff_code, s.name AS staff_name,
                    r.month, r.status, r.submitted_at, r.evaluated_by, e.name AS evaluated_by_name,
                    r.evaluated_at, r.comment
             FROM work_reports r
             JOIN courses c ON c.code = r.course_code
             JOIN staff s   ON s.code = r.staff_code
             LEFT JOIN staff e ON e.code = r.evaluated_by
             WHERE " . implode(' AND ', $where) . "
             ORDER BY r.month DESC, r.course_code, r.staff_code"
        );
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $items = [];
        $in = implode(',', array_fill(0, count($rows), '?'));
        $q = $pdo->prepare("SELECT report_id, position, description, acknowledged FROM work_report_items
                            WHERE report_id IN ($in) ORDER BY report_id, position");
        $q->execute(array_column($rows, 'id'));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $i) {
            $items[$i['report_id']][] = [
                'position'     => (int) $i['position'],
                'description'  => $i['description'],
                'acknowledged' => $i['acknowledged'] === null ? null : (bool) $i['acknowledged'],
            ];
        }
        foreach ($rows as &$r) {
            $r['month_label'] = self::monthLabel($r['month']);
            $r['items'] = $items[$r['id']] ?? [];
            $r['acknowledged'] = count(array_filter($r['items'], fn($i) => $i['acknowledged'] === true));
        }
        unset($r);
        return $rows;
    }

    /** forReview()'s row for an instructor who hasn't started a month's report. */
    private function emptyRow(array $c, string $code, string $name, string $month): array
    {
        return [
            'id' => null, 'term_id' => null, 'course_code' => $c['code'], 'course_name' => $c['name'],
            'staff_code' => $code, 'staff_name' => $name, 'month' => $month, 'month_label' => self::monthLabel($month),
            'status' => 'none', 'submitted_at' => null, 'evaluated_by' => null, 'evaluated_by_name' => null,
            'evaluated_at' => null, 'comment' => null, 'items' => [], 'acknowledged' => 0,
        ];
    }

    /** Part 3's bell (NotificationModel::send()). Never fails the action. */
    private function notify(array $codes, string $type, string $title, string $body): void
    {
        try {
            (new NotificationModel())->send($codes, $type, $title, $body);
        } catch (\Throwable $e) {
            error_log('work report notification: ' . $e->getMessage());
        }
    }
}
