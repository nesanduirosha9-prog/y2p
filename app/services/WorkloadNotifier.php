<?php

namespace app\services;

use app\models\NotificationModel;

// WorkloadNotifier: tells people about Workload changes that affect them
// (put on or taken off a duty, a duty cancelled, a course allocation, a
// lecturer's request approved or rejected).
//
// HOW IT WORKS: an outbox that waits for the save.
//   - While an action runs, the code that changes something calls queue():
//     "tell MAB: Added to duty: …". Nothing is sent yet.
//   - After the transaction COMMITS, the controller calls flush(): the
//     messages go out, ONE notification per person per kind (an
//     Auto-allocate that puts MAB on three duties sends MAB one message with
//     three lines, not three messages).
//   - If the transaction is ROLLED BACK, the controller calls discard():
//     nothing was saved, so nobody is told anything.
// The outbox is a static array, so it lives for one request only.
//
// Sending uses Part 3's NotificationModel::send() (the bell icon on every
// page), which the team contract allows today. When Part 3 adds
// NotificationService, only send() below changes.
//
// A notification failing must never undo or fail the action it is about:
// the change is already saved. So flush() catches any error, writes it to
// the PHP error log, and carries on.
class WorkloadNotifier
{
    /** [code => [title => ['type' => 'info', 'lines' => ['…', '…']]]] */
    private static array $outbox = [];

    /**
     * Adds one line for $code under $title. $type is the notification's
     * colour: 'info' | 'success' | 'warning'.
     */
    public static function queue(string $code, string $title, string $line, string $type = 'info'): void
    {
        if ($code === '') {
            return;
        }
        if (!isset(self::$outbox[$code][$title])) {
            self::$outbox[$code][$title] = ['type' => $type, 'lines' => []];
        }
        self::$outbox[$code][$title]['lines'][] = $line;
    }

    /** Sends everything queued (after the commit) and empties the outbox. */
    public static function flush(): void
    {
        $outbox = self::$outbox;
        self::$outbox = [];

        try {
            $model = new NotificationModel();
            foreach ($outbox as $code => $byTitle) {
                foreach ($byTitle as $title => $n) {
                    $model->send([$code], $n['type'], $title, implode("\n", $n['lines']));
                }
            }
        } catch (\Throwable $e) {
            error_log('WorkloadNotifier: could not send notifications: ' . $e->getMessage());
        }
    }

    /** Forgets everything queued (after a rollback: nothing happened). */
    public static function discard(): void
    {
        self::$outbox = [];
    }

    /** How many people have something waiting (for tests). */
    public static function pendingCount(): int
    {
        return count(self::$outbox);
    }

    /**
     * One duty as a readable line:
     *   "Data Structures Lab Test · CS2201 · Tue 1 Dec, 10:00–12:00 · LAB-A"
     *
     * @param array $duty a duty in DutyModel's between()/find() shape
     */
    public static function dutyLine(array $duty): string
    {
        $date  = (new \DateTimeImmutable($duty['date']))->format('D j M');
        $start = (int) $duty['start_hour'];
        $end   = $start + (int) $duty['duration_hours'];
        $time  = sprintf('%d:00–%d:00', $start, $end);

        $parts = [$duty['duty'], $duty['course'], $date . ', ' . $time];
        if (($duty['room'] ?? '') !== '') {
            $parts[] = $duty['room'];
        }
        return implode(' · ', $parts);
    }
}
