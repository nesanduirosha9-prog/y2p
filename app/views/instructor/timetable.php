<?php

use app\core\ViewHelpers;

$days = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday'];
// Rows 8 AM to 7 PM: the real time table has practicals until 7 PM. Requests
// may only use 8 AM to 5 PM, so the 5 and 6 PM cells are not requestable.
$hours = [8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18];
$requestableUntil = 16;

// The week shown first (StaffWeekModel, Phase D): the Clock's week. Its dates
// head the columns; js/instructor/timetable.js draws its items and loads
// other weeks (GET /timetable/week) when the mini calendar changes week.
$week = $week ?? null;
$dayDate = fn(string $key) => new DateTime($week['days'][$key]['date'] ?? 'monday this week');

// Group the flat $requests rows (one per slot) into one entry per request:
//   [['request_id', 'course_code', 'session_type', 'status', 'description', 'weeks',
//     'decided_by', 'decided_by_name', 'decided_at', 'decision_note', 'room_code', 'starts_on',
//     'instructors' => ['MEM', …] (named, C2),
//     'slots' => [['day_of_week' => 'mon', 'start_hour' => 14, 'duration_hours' => 1], …]], …]
$requestGroups = [];
foreach ($requests as $rs) {
    $id = $rs['request_id'];
    if (!isset($requestGroups[$id])) {
        $requestGroups[$id] = [
            'request_id'      => $id,
            'course_code'     => $rs['course_code'],
            'session_type'    => $rs['session_type'],
            'status'          => $rs['status'],
            'description'     => $rs['description'],
            'weeks'           => (int) $rs['weeks'],
            'decided_by'      => $rs['decided_by'],
            'decided_by_name' => $rs['decided_by_name'],
            'decided_at'      => $rs['decided_at'],
            'decision_note'   => $rs['decision_note'],
            'room_code'       => $rs['room_code'],
            'starts_on'       => $rs['starts_on'],
            'instructors'     => $rs['instructors'] ? explode(',', $rs['instructors']) : [],
            'slots'           => [],
        ];
    }
    $requestGroups[$id]['slots'][] = [
        'day_of_week'    => $rs['day_of_week'],
        'start_hour'     => (int) $rs['start_hour'],
        'duration_hours' => (int) $rs['duration_hours'],
    ];
}
$requestGroups = array_values($requestGroups); // reindex to a plain numeric array
?>

<div class="tt-view">
    <div class="tt-grid-card">
        <div class="tt-grid" id="timetableGrid" style="position: relative;">
            <svg id="connectionLines" style="position: absolute; top:0; left:0; width:100%; height:100%; pointer-events: none; z-index: 50; overflow: visible;opacity:0.5"></svg>
            <!-- Top-Left intersection: Calendar icon injected here -->
            <!-- <div class="tt-grid-corner">
                <div class="calendar-picker-wrap" title="Select week">
                    <i class="fa-solid fa-calendar-days"></i>
                    <input type="date" id="weekPicker" aria-label="Select week">
                </div>
            </div> -->

    <div class="tt-grid-corner">
        <div class="calendar-picker-wrap" title="Select week" id="calendarPickerWrap">
            <i class="fa-solid fa-calendar-days"></i>
            <input type="date" id="weekPicker" aria-label="Select week" style="display:none;">
        </div>
     <?php require_once \app\core\Application::$ROOT_DIR . '/views/components/mini_calendar.php'; ?>
    </div>

            <?php foreach ($days as $dayKey => $label): ?>
                <div class="tt-grid-day-head" data-day-key="<?= $dayKey ?>">
                    <span class="tt-day-abbr"><?= strtoupper(substr($label, 0, 3)) ?></span>
                    <span class="tt-day-num"><?= $dayDate($dayKey)->format('j') ?></span>
                </div>
            <?php endforeach; ?>

            <?php foreach ($hours as $rowIndex => $h): ?>
                <div class="tt-grid-time <?= $h === 12 ? 'tt-time-lunch' : '' ?>" style="grid-column: 1; grid-row: <?= $rowIndex + 2 ?>;">
                    <span><?= ViewHelpers::hourLabel($h) ?></span>
                </div>
                <?php foreach ($days as $dayKey => $dayLabel): ?>
                    <!-- An empty cell; the week's blocks are drawn over it by timetable.js. -->
                    <div class="tt-cell <?= $h === 12 ? 'tt-cell-lunch' : '' ?>"
                         style="grid-column: <?= array_search($dayKey, array_keys($days)) + 2 ?>; grid-row: <?= $rowIndex + 2 ?>;"
                         <?php if ($h <= $requestableUntil): ?>data-day-of-week="<?= $dayKey ?>" data-start-hour="<?= $h ?>"<?php endif; ?>></div>
                <?php endforeach; ?>
            <?php endforeach; ?>

                    <!------------------------------>

            <?php
                $lunchRowIndex = array_search(12, $hours) + 2;
                $dayColumnSpan = count($days);
            ?>
            <div id="staffFabContainer"
                 style="grid-column: 2 / span <?= $dayColumnSpan ?>; grid-row: <?= $lunchRowIndex ?>;">
                <button type="button" id="staffFab" title="Assign staff" aria-label="Assign staff">
                    <i class="fa-solid fa-user-tie"></i>
                </button>
                <!-- The Assign Staff bar: filled by js/instructor/staff_request.js -->
                <div id="assignBar" class="assign-bar" hidden></div>
            </div>
            <!-- The Assign Staff bar's suggestions and their joining lines -->
            <svg id="assignLines" aria-hidden="true"></svg>
        </div>
    </div>
</div>

<!-- This person's schedule requests, and what the request panel offers
     (null when no term is published: then no new requests). -->
<script id="requestedSlotsData" type="application/json">
<?= json_encode($requestGroups, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
</script>
<!-- The first week of the calendar (StaffWeekModel::forStaff(), Phase D). -->
<script id="weekData" type="application/json">
<?= json_encode($week, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
</script>
<script id="requestFormData" type="application/json">
<?= json_encode($requestForm, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
</script>
<?php require_once \app\core\Application::$ROOT_DIR . '/views/components/slot_request_panel.php'; ?>
<?php require_once \app\core\Application::$ROOT_DIR . '/views/components/staff_request_popup.php'; ?>

<script src="/js/instructor/timetable.js"></script>
<!-- The Assign Staff bar and its settings popup (staff requests, groups) -->
<script src="/js/instructor/staff_request.js"></script>
<script src="/js/instructor/mini-calendar.js"></script>