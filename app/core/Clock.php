<?php

namespace app\core;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

// Clock: "today" and "now" for Workload, Leave and the duties.
//
// What a date means depends on the academic calendar (a teaching week, a
// break, exams), so every date rule has to be testable on any day, and the
// demo has to work on a day of our choosing. Part 1 therefore never asks the
// machine directly (date('Y-m-d'), new DateTimeImmutable('today'), SQL
// CURDATE() / NOW()); it asks this class, and binds the answer into SQL.
//
// Where the date comes from (the first that is set wins):
//   1. set()       a test fixes it inside one PHP run;
//   2. APP_TODAY   a constant the test runner defines (a prepended file);
//   3. DEMO_TODAY  config.php: a demo on a fixed day (the top bar says so);
//   4. the machine's date.
//
// Only the DATE is replaced. now() is that date at the real time of day, to
// the microsecond, so time still moves within a day and History's rows keep
// their order. Security timestamps (OTP codes, sign-in) keep the real clock
// on purpose: they are not Part 1's and must not be fooled.
final class Clock
{
    private static ?string $fixed = null;

    /** A test fixes today ('YYYY-MM-DD'); null goes back to the normal source. */
    public static function set(?string $isoDate): void
    {
        self::$fixed = $isoDate === null ? null : self::checked($isoDate, 'Clock::set()');
    }

    /** The replaced date, or null when the machine's date is used. */
    public static function overriddenDate(): ?string
    {
        if (self::$fixed !== null) {
            return self::$fixed;
        }
        foreach (['APP_TODAY', 'DEMO_TODAY'] as $name) {
            if (defined($name) && (string) constant($name) !== '') {
                return self::checked((string) constant($name), $name);
            }
        }
        return null;
    }

    public static function isOverridden(): bool
    {
        return self::overriddenDate() !== null;
    }

    /** Today, 'YYYY-MM-DD'. */
    public static function today(): string
    {
        return self::overriddenDate() ?? date('Y-m-d');
    }

    /** Today moved by $days ('-1' = yesterday), 'YYYY-MM-DD'. */
    public static function daysFromToday(int $days): string
    {
        return (new DateTimeImmutable(self::today()))
            ->modify(($days >= 0 ? '+' : '') . $days . ' days')
            ->format('Y-m-d');
    }

    /** Now: today's date at the real time of day, with microseconds. */
    public static function now(): DateTimeImmutable
    {
        $real = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', microtime(true)))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $date = self::overriddenDate();
        if ($date === null) {
            return $real;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        return $real->setDate($y, $m, $d);
    }

    /** now() for a DATETIME / TIMESTAMP column: 'YYYY-MM-DD HH:MM:SS'. */
    public static function nowSql(): string
    {
        return self::now()->format('Y-m-d H:i:s');
    }

    /** now() for a TIMESTAMP(6) column (allocation_log.occurred_at). */
    public static function nowSqlMicro(): string
    {
        return self::now()->format('Y-m-d H:i:s.u');
    }

    /** A wrong date stops the app with a clear message, not a silent "today". */
    private static function checked(string $iso, string $from): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
        if (!$d || $d->format('Y-m-d') !== $iso) {
            throw new RuntimeException("$from must be a date like 2026-07-08, not '$iso'.");
        }
        return $iso;
    }
}
