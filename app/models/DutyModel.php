<?php

namespace app\models;

// DutyModel: the Duty Scheduler (Workload → This week / Requests / Who's free).
//
// For now (Phase 2) this class holds only the TIME RULES that every part of
// the scheduler shares. The duty queries (duties 046, duty_assignments 047)
// are added in Phase 3.
//
// The teaching day, the same rules the Timetable Officer's session form uses
// (timetable_officer/TimetableSessionsController DAY_START / LUNCH / DAY_END):
//   - nothing starts before 8 AM
//   - 12–1 PM is the lunch break: nothing runs in it
//   - everything ends by 5 PM
// So the day has 8 one-hour slots: 8-9 … 11-12, then 1-2 … 4-5.
//
// The database stores times as hours (start_hour 13, duration_hours 2) and
// the page shows slot labels ('1-2', '2-3'). SLOT_HOURS converts between them.
class DutyModel
{
    public const DAY_START = 8;   // first hour of the day (8 AM)
    public const LUNCH     = 12;  // the 12–1 PM hour: never a slot
    public const DAY_END   = 17;  // everything ends by 5 PM

    /** The day's slots, in order. These are the columns of Who's free. */
    public const SLOTS = ['8-9', '9-10', '10-11', '11-12', '1-2', '2-3', '3-4', '4-5'];

    /** Slot label => the 24-hour clock hour it starts at. */
    public const SLOT_HOURS = [
        '8-9'   => 8,
        '9-10'  => 9,
        '10-11' => 10,
        '11-12' => 11,
        '1-2'   => 13,
        '2-3'   => 14,
        '3-4'   => 15,
        '4-5'   => 16,
    ];

    /** Weekday key (as stored in day_of_week) => name shown on the page. */
    public const WEEKDAYS = [
        'mon' => 'Monday',
        'tue' => 'Tuesday',
        'wed' => 'Wednesday',
        'thu' => 'Thursday',
        'fri' => 'Friday',
    ];

    /**
     * The slot labels a time block covers.
     * slotsFor(10, 2) => ['10-11', '11-12']
     * An hour with no slot (the 12 o'clock lunch hour, or anything outside
     * 8 AM–5 PM) is skipped, so slotsFor(11, 3) => ['11-12', '1-2'].
     */
    public static function slotsFor(int $start, int $duration): array
    {
        $labelOf = array_flip(self::SLOT_HOURS);   // 13 => '1-2'

        $labels = [];
        for ($hour = $start; $hour < $start + $duration; $hour++) {
            if (isset($labelOf[$hour])) {
                $labels[] = $labelOf[$hour];
            }
        }
        return $labels;
    }
}
