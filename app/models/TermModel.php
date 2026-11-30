<?php

namespace app\models;

use app\core\Clock;
use app\core\Database;
use app\services\WorkloadNotifier;
use PDO;

// TermModel: the semester terms (terms, migration 030). One term = one
// semester of one academic year = one version of the timetable.
//
// OWNER: Part 2 (Timetable). Part 1 (Workload) wrote this first, as a
// stand-in, with only what Workload needs. Part 2 adds the rest of the flow:
// createFrom() (a new draft copied from a past term), submit(), approve()
// (which calls publish() below, then notifies everyone) and sendBack().
//
//   current()         the published term, the one every page uses
//   find() / all()    one term / every term, newest first
//   pick()            the term a page shows for ?term=<id> (term pickers)
//   label() / end()   "Semester 1 2025/26" / its last teaching day
//   termEnd()         its last working day (after the exams and evaluation)
//   assertWritable()  the guard every Workload writer calls first
//   publish()         makes a draft the current term (old one -> archived)
//
// Every method returns a term in the same shape (see shape()):
//   ['id' => '…', 'academic_year' => '2025/26', 'semester' => 1,
//    'start_date' => '2026-04-27', 'weeks' => 15, 'status' => 'published',
//    'label' => 'Semester 1 2025/26', 'end' => '2026-08-14',
//    'term_end' => '2026-10-02']
// `end` and `term_end` come from the term's academic calendar
// (AcademicCalendar, term_periods): teaching may be split by breaks, and
// study leave, exams and project evaluation follow it.
//
// All static: there is one list of terms for the whole app, and callers ask
// "which term is it?" from many places (models, controllers, the fixture
// calendar), so `TermModel::current()` reads better than creating an object
// each time.
class TermModel
{
    /** Status => what a page shows next to the term's name. */
    public const STATUSES = [
        'draft'            => 'Draft',
        'pending_approval' => 'Waiting for approval',
        'published'        => 'Current',
        'archived'         => 'Archived',
    ];

    /** The columns every query reads (the rest are Part 2's flow). */
    private const COLUMNS = 'id, academic_year, semester, start_date, weeks, status, copied_from_id, published_at';

    /**
     * The current term, cached for the rest of the request: a page asks for
     * it many times (every semester*() helper does) and it does not change
     * while one request runs, except through publish(), which clears it.
     * $currentLoaded tells "not read yet" apart from "read, and there is none".
     */
    private static ?array $current = null;
    private static bool $currentLoaded = false;

    /** The published term, or null if no term is published. */
    public static function current(): ?array
    {
        if (!self::$currentLoaded) {
            $row = Database::getConnection()
                ->query("SELECT " . self::COLUMNS . " FROM terms WHERE status = 'published'")
                ->fetch(PDO::FETCH_ASSOC);
            self::$current = $row ? self::shape($row) : null;
            self::$currentLoaded = true;
        }
        return self::$current;
    }

    /** One term by id, or null if there is no such term. */
    public static function find(string $id): ?array
    {
        $stmt = Database::getConnection()->prepare("SELECT " . self::COLUMNS . " FROM terms WHERE id = :id");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? self::shape($row) : null;
    }

    /**
     * Every term, newest first (the term pickers). Without $withDrafts, only
     * the published and archived ones: drafts and terms waiting for approval
     * are for the officer, the Coordinators and the In-Charge.
     */
    public static function all(bool $withDrafts = true): array
    {
        $sql = "SELECT " . self::COLUMNS . " FROM terms"
             . ($withDrafts ? "" : " WHERE status IN ('published', 'archived')")
             . " ORDER BY start_date DESC";
        $rows = Database::getConnection()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        return array_map([self::class, 'shape'], $rows);
    }

    /**
     * The term a page shows when it is asked for ?term=$id: that term if it
     * exists and this reader may see it, else the current term (null if none
     * is published). Drafts and terms waiting for approval are only for
     * $withDrafts readers (the Coordinators and the In-Charge); anyone else
     * asking for one simply gets the current term, as for an unknown id.
     */
    public static function pick(?string $id, bool $withDrafts): ?array
    {
        $term = ($id === null || $id === '') ? null : self::find($id);
        if ($term !== null && ($withDrafts || in_array($term['status'], ['published', 'archived'], true))) {
            return $term;
        }
        return self::current();
    }

    /** "Semester 1 2026/27". */
    public static function label(array $term): string
    {
        return 'Semester ' . $term['semester'] . ' ' . $term['academic_year'];
    }

    /**
     * The term's last teaching day ('YYYY-MM-DD'): the Friday of its last
     * teaching week, from its academic calendar (breaks skipped). A term with
     * no calendar: start + weeks*7 - 3 days, the Friday of week `weeks`.
     */
    public static function end(array $term): string
    {
        return AcademicCalendar::teachingEnd($term);
    }

    /**
     * The term's last working day: the Friday of its last teaching, study
     * leave, exam or project evaluation week. Duties may be booked up to it.
     */
    public static function termEnd(array $term): string
    {
        return AcademicCalendar::termEnd($term);
    }

    /**
     * The guard every Workload writer calls before it changes anything.
     * Workload only ever changes the CURRENT term, so it throws when:
     *   - there is no term (nothing is published),
     *   - the term is archived (the past is read only, for everybody),
     *   - the term is not published yet (a draft is only a preview here).
     * The controller turns the exception into a 409 with its message.
     *
     * (Part 2's own writers edit DRAFT sessions, so they need a different
     * rule; they add their own check.)
     *
     * @throws \DomainException
     */
    public static function assertWritable(?array $term): void
    {
        if ($term === null) {
            throw new \DomainException('No semester is published, so nothing can be changed yet.');
        }
        if ($term['status'] === 'archived') {
            throw new \DomainException(self::label($term) . ' is archived: it can\'t be changed.');
        }
        if ($term['status'] !== 'published') {
            throw new \DomainException(self::label($term) . ' is not published yet: only the current semester can be changed.');
        }
    }

    /**
     * Makes term $id the current term. Part 2's Approve calls this (a
     * Coordinator or the In-Charge approving a timetable IS publishing it);
     * nothing else may change a term's status to or from 'published'.
     *
     * In ONE transaction (the caller's, if one is open, so Part 2's Approve
     * and its notifications commit together):
     *   1. lock the term and check it is a draft or waiting for approval;
     *   2. lock the term that is current now (there may be none);
     *   3. Part 1's hook: TermWorkload::onTermPublished() freezes the
     *      old term's Workload figures, empties the instructor rows in
     *      course_staff and cancels the old term's pending duty requests;
     *   4. the old term -> archived, THEN this term -> published. That order
     *      matters: the database allows only one published term
     *      (uq_terms_one_current), so for a moment there is none, never two.
     * If anything fails, everything is rolled back and nothing has changed.
     * Notifications (the cancelled requests' people) go out after the commit:
     * here if publish() opened the transaction, otherwise the caller calls
     * WorkloadNotifier::flush() after its own commit (discard() on rollback).
     *
     * @throws \DomainException  no such term, or it is already published / archived
     */
    public static function publish(PDO $pdo, string $id, string $by): void
    {
        // Only start (and later commit) a transaction if the caller has not.
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }

        try {
            // 1. The term to publish. FOR UPDATE: a second approval running at
            //    the same moment waits here, then sees it is already published.
            $stmt = $pdo->prepare("SELECT " . self::COLUMNS . " FROM terms WHERE id = :id FOR UPDATE");
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new \DomainException('That semester does not exist.');
            }
            $new = self::shape($row);
            if (!in_array($new['status'], ['draft', 'pending_approval'], true)) {
                throw new \DomainException(self::label($new) . ' is ' . strtolower(self::STATUSES[$new['status']]) . ': only a draft can be published.');
            }

            // 2. The term that is current until now (none the very first time).
            $row = $pdo->query("SELECT " . self::COLUMNS . " FROM terms WHERE status = 'published' FOR UPDATE")
                       ->fetch(PDO::FETCH_ASSOC);
            $old = $row ? self::shape($row) : null;

            // 3. Part 1 closes the old term's Workload before it is archived.
            (new TermWorkload())->onTermPublished($pdo, $old, $new);

            // 4. Old first, then new (only one published term at any time).
            if ($old !== null) {
                $pdo->prepare("UPDATE terms SET status = 'archived' WHERE id = :id")
                    ->execute(['id' => $old['id']]);
            }
            $pdo->prepare(
                "UPDATE terms SET status = 'published', decided_by = :by, published_at = :now, return_reason = NULL
                 WHERE id = :id"
            )->execute(['by' => $by, 'id' => $id, 'now' => Clock::nowSql()]);

            if ($ownTransaction) {
                $pdo->commit();
                // Saved: now tell the people the hook queued messages for
                // (their pending requests were cancelled). If the caller owns
                // the transaction, the caller flushes after ITS commit.
                WorkloadNotifier::flush();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            WorkloadNotifier::discard();   // nothing was saved: tell nobody
            throw $e;
        } finally {
            // Whatever happened, read the current term afresh next time.
            self::$currentLoaded = false;
            self::$current = null;
        }
    }

    /** Read the current term afresh next time (after a write that changes it: its calendar, its weeks). */
    public static function forget(): void
    {
        self::$currentLoaded = false;
        self::$current = null;
    }

    /** A terms row as every method returns it: numbers as ints, plus label and end. */
    private static function shape(array $row): array
    {
        $term = [
            'id'             => $row['id'],
            'academic_year'  => $row['academic_year'],
            'semester'       => (int) $row['semester'],
            'start_date'     => $row['start_date'],
            'weeks'          => (int) $row['weeks'],
            'status'         => $row['status'],
            'copied_from_id' => $row['copied_from_id'],
            'published_at'   => $row['published_at'],
        ];
        $term['label']    = self::label($term);
        $term['end']      = self::end($term);
        $term['term_end'] = self::termEnd($term);
        return $term;
    }
}
