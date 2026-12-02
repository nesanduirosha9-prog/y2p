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
// The page, top to bottom (all drawn by js/academic_calendar.js from
// $calendarData, CalendarController::payload()), in the Workload page's
// look (toolbar cards, the same tab bar, tables):
//   the summary   the semester's facts in one line, a strip of every week
//                 tinted by kind (click a week to open it), the legend
//   Weeks tab     a table grouped into periods like the printed calendar;
//                 a period that has fully passed starts folded
//   Holidays tab  a table, each with the week it falls in; add one on top
//   the save bar  only while there are unsaved changes
//
// "New academic year" (top right, js/academic_year_new.js): the next year's
// semesters as drafts, copied from last year or pasted from the issued
// calendar; a preview first, then Save as drafts. Shown even when no
// semester is published yet, so a new installation can start here.
$termBase = '/calendar';
$termTab = null;
$termDraftEditable = true;
?>

<div class="cal-page" id="calPage">
    <div class="cal-topbar">
        <?php require __DIR__ . '/components/term_picker.php'; ?>
        <button type="button" class="btn-secondary cal-newyear-btn" id="nyOpen">
            <i class="fa-solid fa-calendar-plus"></i> New academic year
        </button>
    </div>

    <?php if ($calendarData !== null): ?>
    <!-- The semester in one line, and its weeks as a strip (click a week to open it) -->
    <section class="wm-toolbar-card cal-summary" aria-label="The semester at a glance">
        <div class="cal-summary-head">
            <h2 id="calTitle"></h2>
            <p class="cal-facts" id="calFacts"></p>
        </div>
        <div class="cal-strip-wrap">
            <div class="cal-months" id="calMonths" aria-hidden="true"></div>
            <div class="cal-strip" id="calStrip"></div>
        </div>
        <div class="cal-legend" id="calLegend"></div>
    </section>

    <nav class="sched-nav-tabs hub-tabs" id="calTabs" role="tablist">
        <button type="button" class="sched-nav-tab active" data-cal-tab="weeks" role="tab" aria-selected="true">
            <i class="fa-regular fa-calendar"></i> Weeks
        </button>
        <button type="button" class="sched-nav-tab" data-cal-tab="holidays" role="tab" aria-selected="false">
            <i class="fa-regular fa-star"></i> Holidays <span class="sched-tab-count" id="calHolidayCount" hidden></span>
        </button>
    </nav>

    <!-- Weeks: grouped into periods like the printed calendar -->
    <section class="cal-panel" id="calPanelWeeks" aria-labelledby="calWeeksTitle">
        <div class="wm-toolbar-card cal-panel-bar">
            <p class="cal-hint" id="calWeeksTitle">Monday to Sunday. Teaching weeks are numbered, and the semester hours count them.</p>
            <div class="cal-panel-tools">
                <label class="cal-start" id="calStartWrap" hidden>
                    <span>Starts on</span>
                    <input type="date" id="calStart" class="wm-select" min="2000-01-03" step="7">
                </label>
                <button type="button" class="btn-ghost cal-fold-btn" id="calExpandAll">Show all weeks</button>
            </div>
        </div>
        <div class="wm-matrix-card">
            <div class="dir-scroll">
                <table class="dir-table wm-table cal-table">
                    <thead>
                        <tr>
                            <th class="cal-col-week">Week</th>
                            <th class="cal-col-dates">Dates</th>
                            <th class="cal-col-kind">What it is</th>
                            <th>Holidays</th>
                            <th class="cal-col-actions"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody id="calWeeks"></tbody>
                </table>
            </div>
            <div class="cal-table-foot" id="calWeeksFoot">
                <button type="button" class="btn-secondary-sm" id="calAddWeek"><i class="fa-solid fa-plus"></i> Add a week at the end</button>
                <span class="cal-hint">For a closure, use <i class="fa-regular fa-calendar-plus"></i> on the week it starts: the later weeks move one week on.</span>
            </div>
        </div>
    </section>

    <!-- Holidays: single days off -->
    <section class="cal-panel" id="calPanelHolidays" aria-label="Holidays" hidden>
        <div class="wm-toolbar-card cal-panel-bar cal-add-holiday" id="calAddHoliday">
            <input type="date" id="calHolidayDate" class="wm-select" aria-label="Holiday date">
            <input type="text" id="calHolidayName" class="wm-select" maxlength="80" placeholder="Name, e.g. Esala Full Moon Poya" aria-label="Holiday name">
            <button type="button" class="btn-secondary-sm" id="calHolidayAdd"><i class="fa-solid fa-plus"></i> Add holiday</button>
            <p class="cal-error" id="calHolidayError" hidden></p>
        </div>
        <div class="wm-matrix-card">
            <div class="wm-table-head-note">Single days off. Nobody works then: no sessions, duties or leave.</div>
            <div class="dir-scroll">
                <table class="dir-table wm-table cal-table">
                    <thead>
                        <tr>
                            <th class="cal-col-dates">Date</th>
                            <th>Holiday</th>
                            <th>Falls in</th>
                            <th class="cal-col-actions"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody id="calHolidays"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- Only while something is unsaved -->
    <div class="cal-savebar" id="calSavebar" hidden role="region" aria-label="Unsaved changes">
        <p><i class="fa-solid fa-pen"></i> <span id="calDirtyText">Unsaved changes</span></p>
        <div>
            <button type="button" class="btn-secondary" id="calUndo">Undo changes</button>
            <button type="button" class="btn-primary" id="calReview">Review and save</button>
        </div>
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

    <!-- New academic year: copy last year, or paste the issued calendar (CalendarController::newYear*) -->
    <div class="side-drawer-overlay" id="nyDrawer" hidden>
        <div class="side-drawer side-drawer--wide" role="dialog" aria-modal="true" aria-labelledby="nyTitle">
            <div class="side-drawer-header">
                <div>
                    <h3 class="side-drawer-title" id="nyTitle">New academic year</h3>
                    <p class="side-drawer-subtitle">Its semesters are saved as drafts: change them here any time before they are published.</p>
                </div>
                <button type="button" class="side-drawer-close" data-close aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="side-drawer-body">
                <div class="ny-form" id="nyForm">
                    <label class="ny-field">
                        <span>Academic year</span>
                        <input type="text" id="nyYear" class="wm-select" maxlength="7" placeholder="2026/27" autocomplete="off">
                    </label>
                    <div class="ny-modes" role="tablist" aria-label="How to set it up">
                        <button type="button" class="ny-mode" role="tab" data-mode="copy" aria-selected="true">
                            <i class="fa-regular fa-copy"></i>
                            <strong>Copy last year</strong>
                            <small>The same weeks a year on. Change them later if the issued calendar differs.</small>
                        </button>
                        <button type="button" class="ny-mode" role="tab" data-mode="paste" aria-selected="false">
                            <i class="fa-regular fa-paste"></i>
                            <strong>Paste the issued calendar</strong>
                            <small>Its rows, one per line: from, to and what. Copy them straight from the PDF or a spreadsheet.</small>
                        </button>
                    </div>
                    <div class="ny-panel" id="nyCopy">
                        <label class="ny-field">
                            <span>Copy the weeks of</span>
                            <select id="nySource" class="wm-select"></select>
                        </label>
                        <label class="ny-field">
                            <span>Semester 1 starts on (a Monday)</span>
                            <input type="date" id="nyStart" class="wm-select" min="2000-01-03" step="7">
                        </label>
                        <p class="cal-hint ny-wide">Both semesters move by the same number of weeks. Holidays are not copied: they move every year, so add them on each semester's page.</p>
                    </div>
                    <div class="ny-panel" id="nyPaste" hidden>
                        <label class="ny-field ny-wide">
                            <span>The calendar's rows</span>
                            <textarea id="nyText" class="wm-select" rows="10" spellcheck="false" placeholder="Semester I
Teaching (7 weeks)&#9;19.04.2027&#9;06.06.2027
Mid Semester Break&#9;07.06.2027&#9;13.06.2027
…
Semester II
Teaching&#9;27.09.2027&#9;24.10.2027
…
Poson Full Moon Poya&#9;18.06.2027"></textarea>
                        </label>
                        <p class="cal-hint ny-wide">Dates as 19.04.2027, 2027-04-19 or 19 Apr 2027. A line "Semester I" / "Semester II" starts each semester's rows. A row of one to four days is a holiday (one per weekday), unless it names a kind of week ("Semester I commences": skipped). Weeks run Monday to Sunday; lines without a date are skipped.</p>
                    </div>
                    <p class="cal-error" id="nyError" hidden></p>
                </div>
                <div class="ny-result" id="nyResult" hidden></div>
            </div>
            <div class="side-drawer-footer">
                <button type="button" class="btn-drawer-cancel" id="nyBack" data-close>Cancel</button>
                <button type="button" class="btn-drawer-submit" id="nyPreview">Preview</button>
                <button type="button" class="btn-drawer-submit" id="nySave" hidden>Save as drafts</button>
            </div>
        </div>
    </div>
    <script type="application/json" id="nyData"><?= json_encode($newYear) ?></script>
    <script src="/js/academic_year_new.js"></script>
</div>
<script src="/js/term_picker.js"></script>
