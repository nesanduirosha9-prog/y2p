<?php

namespace app\services;

use app\models\ScheduleRequestModel;
use PDO;

// RequestRoomCheck: is a duty request's room still free on its dates?
//
// A request from the Assign Staff bar (a group of a split class, or an extra
// sitting) names a room that was free when it was sent, but a request holds
// nothing: by the time the Coordinator decides, someone else may have booked
// it. Used by:
//   coordinator\DutyDecisionsController::approve()  skip the request
//   DutyBoardState::check()                         warn on the Duties tab first
// so the warning and the approval can never disagree.
//
// A room is NOT free when, on one of the request's dates, at an overlapping
// time, it has
//   - a duty of another course,
//   - an approved schedule request's session of another course (Phase C),
//   - a timetable class of another course (this course's semester).
// "Another course" means outside the course's FAMILY: the course and its
// twins (courses.taught_with, 066). Twins sit in the same class, and the
// timetable keeps that class under one code only (the host), so without
// this an SCS twin would find its own classroom "taken" by its IS host.
// The course's own duties don't block either: the same course in the same
// room at the same time is the same class (asking again for more people).
//
// A plain request for a session's own room (not grouped, not extra) is not
// checked at all: more people for an existing session share its room on
// purpose.
class RequestRoomCheck
{
    /**
     * The course and every course that shares its classes: its host (the
     * course it is taught with), and the host's other twins.
     *   family($pdo, 'SCS2301') -> ['IS2201', 'SCS2301']
     */
    public static function family(PDO $pdo, string $course): array
    {
        $stmt = $pdo->prepare(
            "SELECT code FROM courses
             WHERE code = :c1 OR taught_with = :c2
                OR code = (SELECT taught_with FROM courses WHERE code = :c3)
                OR taught_with = (SELECT taught_with FROM courses WHERE code = :c4)"
        );
        $stmt->execute(['c1' => $course, 'c2' => $course, 'c3' => $course, 'c4' => $course]);
        $codes = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return $codes === [] ? [$course] : $codes;
    }

    /**
     * Why $req's room can't be booked now, or null. $req is a request in
     * DutyRequestModel's shape (room, group_id, kind, course, dates,
     * start_hour, duration_hours). Duties created earlier in the caller's
     * transaction count: the queries run on the same connection.
     */
    public static function problem(PDO $pdo, array $req): ?string
    {
        if ($req['room'] === '' || ($req['group_id'] === null && $req['kind'] !== 'extra') || $req['dates'] === []) {
            return null;
        }
        $family = self::family($pdo, $req['course']);
        $start  = $req['start_hour'];
        $end    = $start + $req['duration_hours'];

        $duty = $pdo->prepare(
            "SELECT course_code FROM duties WHERE room_code = :room AND duty_date = :date
             AND start_hour < :end AND start_hour + duration_hours > :start"
        );
        $class = $pdo->prepare(
            "SELECT course_code FROM timetable_sessions
             WHERE room_code = :room AND day_of_week = :day
               AND semester = (SELECT semester FROM courses WHERE code = :course)
               AND start_hour < :end AND start_hour + duration_hours > :start"
        );
        $extra = (new ScheduleRequestModel())->approvedBetween(min($req['dates']), max($req['dates']));

        foreach ($req['dates'] as $date) {
            $label = (new \DateTimeImmutable($date))->format('D j M');
            foreach ($extra as $e) {
                if ($e['room'] === $req['room'] && $e['date'] === $date && !in_array($e['course'], $family, true)
                    && $e['start_hour'] < $end && $start < $e['end_hour']) {
                    return $req['room'] . ' has an approved ' . $e['course'] . ' ' . $e['type'] . ' on ' . $label . ' at that time';
                }
            }
            $duty->execute(['room' => $req['room'], 'date' => $date, 'start' => $start, 'end' => $end]);
            foreach ($duty->fetchAll(PDO::FETCH_COLUMN) as $c) {
                if (!in_array($c, $family, true)) {
                    return $req['room'] . ' is already booked on ' . $label . ' at that time';
                }
            }
            $class->execute(['room' => $req['room'], 'day' => strtolower((new \DateTimeImmutable($date))->format('D')),
                             'course' => $req['course'], 'start' => $start, 'end' => $end]);
            foreach ($class->fetchAll(PDO::FETCH_COLUMN) as $c) {
                if (!in_array($c, $family, true)) {
                    return $req['room'] . ' has a ' . $c . ' class on ' . $label . ' at that time';
                }
            }
        }
        return null;
    }
}
