<?php

// calendar.php — the Academic Calendar page (coordinator/CalendarController),
// for the Coordinator and the In-Charge. Phase 9, step 1b.
//
// One semester's weeks, as the university's printed Academic Calendar has
// them: each week is Teaching, a Break (a mid-semester break, a conference
// week, a vacation), Study leave, Exams or Project evaluation, plus the
// holidays. When the university re-issues its calendar, it is changed here:
//   - change what a week is, or its name;
//   - insert a week (a closure: the later weeks move one week on) or remove one;
//   - add or remove a holiday.
// Weeks that have passed can't change. Save shows first what the change does
// (the teaching weeks, so the semester hours; the duties, request dates and
// leave days it cancels), then Apply saves it.
//
// $calendarData: CalendarController::payload(), drawn by js/academic_calendar.js.
$termBase = '/calendar';
$termTab = null;
$termDraftEditable = true;
?>

<div class="cal-page" id="calPage">
    <?php require __DIR__ . '/components/term_picker.php'; ?>

    <?php if ($calendarData !== null): ?>
    <div class="cal-summary" id="calSummary" aria-live="polite"></div>

    <div class="cal-grid">
        <section class="cal-card">
            <div class="cal-card-head">
                <div>
                    <h2>Weeks</h2>
                    <p class="cal-hint">One row per week, Monday to Sunday. Teaching weeks are numbered; the semester hours count them.</p>
                </div>
                <div class="cal-start" id="calStartWrap" hidden>
                    <label for="calStart">Starts on (a Monday)</label>
                    <input type="date" id="calStart" class="wm-select">
                </div>
            </div>
            <div class="dir-scroll">
                <table class="dir-table cal-weeks">
                    <thead>
                        <tr><th>Week of</th><th>What it is</th><th>Name</th><th class="num">Teaching week</th><th class="num"><span class="sr-only">Actions</span></th></tr>
                    </thead>
                    <tbody id="calWeeks"></tbody>
                </table>
            </div>
            <div class="cal-card-foot">
                <button type="button" class="btn-secondary-sm" id="calAddWeek"><i class="fa-solid fa-plus"></i> Add a week at the end</button>
            </div>
        </section>

        <section class="cal-card">
            <div class="cal-card-head">
                <div>
                    <h2>Holidays</h2>
                    <p class="cal-hint">Single days off (a Poya day, Christmas Day). Nobody works then: no sessions, duties or leave.</p>
                </div>
            </div>
            <div class="dir-scroll">
                <table class="dir-table cal-holidays">
                    <thead><tr><th>Date</th><th>Name</th><th class="num"><span class="sr-only">Remove</span></th></tr></thead>
                    <tbody id="calHolidays"></tbody>
                </table>
            </div>
            <div class="cal-card-foot cal-add-holiday" id="calAddHoliday">
                <input type="date" id="calHolidayDate" class="wm-select" aria-label="Holiday date">
                <input type="text" id="calHolidayName" class="wm-select" maxlength="80" placeholder="Name, e.g. Esala Full Moon Poya" aria-label="Holiday name">
                <button type="button" class="btn-secondary-sm" id="calHolidayAdd"><i class="fa-solid fa-plus"></i> Add</button>
            </div>
            <p class="cal-error" id="calHolidayError" hidden></p>
        </section>
    </div>

    <div class="cal-actions" id="calActions">
        <p class="cal-dirty" id="calDirty" hidden><i class="fa-solid fa-pen"></i> Unsaved changes</p>
        <button type="button" class="btn-secondary" id="calUndo" disabled>Undo changes</button>
        <button type="button" class="btn-primary" id="calReview" disabled>Review and save</button>
    </div>

    <!-- What the change does, before it is saved (CalendarController::preview) -->
    <div class="side-drawer-overlay" id="calDrawer" hidden>
        <div class="side-drawer side-drawer--wide" role="dialog" aria-modal="true" aria-labelledby="calDrawerTitle">
            <div class="side-drawer-header">
                <div>
                    <h3 class="side-drawer-title" id="calDrawerTitle">Review the change</h3>
                    <p class="side-drawer-subtitle">Nothing is saved until you apply it.</p>
                </div>
                <button type="button" class="side-drawer-close" data-close aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="side-drawer-body" id="calPreview"></div>
            <div class="side-drawer-footer">
                <button type="button" class="btn-drawer-cancel" data-close>Back to editing</button>
                <button type="button" class="btn-drawer-submit" id="calApply">Apply</button>
            </div>
        </div>
    </div>

    <script type="application/json" id="calData"><?= json_encode($calendarData) ?></script>
    <script src="/js/academic_calendar.js"></script>
    <?php endif; ?>
</div>
<script src="/js/term_picker.js"></script>
