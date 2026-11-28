<?php

// workload_distribution.php — the Workload page, for the Coordinator and the
// Department In-Charge.
//
// Two jobs on one page, as tabs:
//   Allocations   the semester allocation, following the department's
//                 workload spreadsheet, in two views: By course (type and
//                 instructors) and By staff (hours and count per type). One
//                 row per course of the semester.
//   Course hours  the spreadsheet's "Course Workload" sheet: weekly hours,
//                 students, TAL. Set up once a semester, so it is the last tab.
//   (Both positions; only the Coordinator edits.)
//   Duties      the lecturers' requests waiting for approval on top (Request
//               sheet), then the board of UPCOMING duties, a week at a time
//               (Main sheet); duties can be added by hand and cancelled
//   Who's free  the availability every duty is checked against (Mon–Fri sheets)
//   History     every allocation over time: duties and course changes
// Duties / Who's free used to be a separate Duty Scheduler page and are
// Coordinator only. History is read-only, so the In-Charge has it too. Matrix = org chart for the term; duties = shift rota for
// the week.
//
// This view is a SHELL. Every row, pill and number is rendered by
// js/workload_matrix.js, js/scheduler.js and js/workload_history.js from the
// JSON payloads at the bottom, which WorkloadController::distribution() builds. js/workload_hub.js
// switches the tabs.
//
// $viewClass / $canEdit come from
// WorkloadController::COPY. $tabs lists the tabs this position may see; $tab is
// the one to open on (?tab=).

use app\models\CourseWorkloadModel;

// Server-side first paint of the active tab, so nothing flashes before
// workload_hub.js runs.
$panel = fn(string ...$t) => in_array($tab, $t, true) ? '' : 'hidden';
?>

<div class="wm-hub" id="wmHub" data-tab="<?= htmlspecialchars($tab) ?>">

    <?php
    // Which semester (Phase 8): the picker and, for any term but the current
    // one, a read-only banner. $term / $isCurrentTerm / $terms come from
    // WorkloadController::distribution(); the tab is kept when switching.
    $termBase = '/workload/distribution';
    $termTab  = $tab;
    require __DIR__ . '/components/term_picker.php';
    ?>

    <?php if (count($tabs) > 1): ?>
    <nav class="sched-nav-tabs hub-tabs" id="hubTabs" role="tablist">
        <button type="button" class="sched-nav-tab" data-tab="allocations" role="tab">
            <i class="fa-solid fa-table-cells"></i>
            <span>Allocations</span>
        </button>
        <?php if ($schedulerData): ?>
        <button type="button" class="sched-nav-tab" data-tab="duties" role="tab">
            <i class="fa-solid fa-calendar-week"></i>
            <span>Duties</span>
            <span class="sched-tab-count" id="requestsTabCount" hidden></span>
        </button>
        <button type="button" class="sched-nav-tab" data-tab="free" role="tab">
            <i class="fa-solid fa-table-list"></i>
            <span>Who's free</span>
        </button>
        <?php endif; ?>
        <button type="button" class="sched-nav-tab" data-tab="history" role="tab">
            <i class="fa-solid fa-clock-rotate-left"></i>
            <span>History</span>
        </button>
        <!-- Last: set up once a semester (weekly hours, students, TAL), not used every day -->
        <button type="button" class="sched-nav-tab" data-tab="hours" role="tab">
            <i class="fa-solid fa-clock"></i>
            <span>Course hours</span>
        </button>
    </nav>
    <?php endif; ?>

    <!-- The matrix: two tabs, one script (workload_matrix.js) -->
    <div class="<?= htmlspecialchars($viewClass) ?> wm-page" id="wmPage" data-can-edit="<?= $canEdit ? '1' : '0' ?>">

        <!-- Allocations: who instructs which course this semester -->
        <section data-hub-panel="allocations" <?= $panel('allocations') ?>>

            <!-- Toolbar: view switch, filters, search -->
            <div class="wm-toolbar">
                <div class="wm-toolbar-inner">
                    <div class="seg wm-view-seg" id="wmViewSeg" role="group" aria-label="View mode">
                        <button type="button" class="seg-btn active" data-view="course">
                            <i class="fa-solid fa-book-open"></i> By course
                        </button>
                        <button type="button" class="seg-btn" data-view="staff">
                            <i class="fa-solid fa-user-group"></i> By staff
                        </button>
                    </div>

                    <div class="search-box wm-search">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <input type="text" id="wmSearch" placeholder="Search course, lecturer or staff code…" autocomplete="off">
                    </div>

                    <div class="wm-filter-group">
                        <label class="wm-filter-label" for="wmYear">Year</label>
                        <select class="wm-select" id="wmYear">
                            <option value="all">All years</option>
                            <option value="1">1st year</option>
                            <option value="2">2nd year</option>
                            <option value="3">3rd year</option>
                            <option value="4">4th year</option>
                        </select>
                    </div>

                    <div class="wm-filter-group">
                        <label class="wm-filter-label" for="wmProgram">Programme</label>
                        <select class="wm-select" id="wmProgram">
                            <option value="all">All</option>
                            <option value="CS">CS</option>
                            <option value="IS">IS</option>
                        </select>
                    </div>

                    <div class="wm-filter-group">
                        <label class="wm-filter-label" for="wmType">Type</label>
                        <select class="wm-select" id="wmType">
                            <option value="all">All types</option>
                            <?php foreach (CourseWorkloadModel::SUPPORT_TYPES as $key => $label): ?>
                                <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                            <option value="none"><?= htmlspecialchars(CourseWorkloadModel::NOT_SET) ?></option>
                        </select>
                    </div>

                    <!-- Staff load: opens the load drawer. It replaces the old always-on
                         rail of bars, which stopped scaling once every junior member
                         was on it. Shows the picked member when the table is filtered. -->
                    <div class="wm-staff-filter">
                        <button type="button" class="wm-staff-trigger" id="wmStaffBtn" aria-haspopup="dialog">
                            <span id="wmStaffBtnLabel">Staff load</span>
                            <i class="fa-solid fa-chevron-down wm-staff-caret"></i>
                        </button>
                        <button type="button" class="wm-staff-clear" id="wmStaffClear" hidden aria-label="Show all staff" title="Show all staff">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>

                    <button type="button" class="btn-ghost wm-clear" id="wmClearFilters" hidden>
                        <i class="fa-solid fa-xmark"></i> Clear
                    </button>

                    <?php if ($canEdit): ?>
                        <button type="button" class="btn-primary wm-balance-btn" id="wmBalanceBtn" title="Suggest who could fill every course to its target, then even out the load">
                            Suggest allocation
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- The matrix itself -->
            <div class="dir-card wm-matrix-card">
                <div class="wm-table-head-note" id="wmResultCount"></div>
                <div class="dir-scroll">
                    <table class="dir-table wm-table" id="wmTable">
                        <thead id="wmThead"></thead>
                        <tbody id="wmTbody"></tbody>
                    </table>
                </div>
                <p class="dir-empty" id="wmEmpty" hidden>Nothing matches those filters.</p>
            </div>

            <!-- One backdrop for both drawers; only one is ever open -->
            <div class="wm-drawer-backdrop" id="wmDrawerBackdrop" hidden></div>

            <!-- Assign drawer: opens from a row's "+" when the Coordinator adds staff -->
            <aside class="wm-drawer" id="wmDrawer" hidden aria-labelledby="wmDrawerTitle">
                <div class="wm-drawer-head">
                    <div>
                        <span class="wm-drawer-tag" id="wmDrawerTag">Assign staff</span>
                        <h3 class="wm-drawer-title" id="wmDrawerTitle">—</h3>
                        <p class="wm-drawer-sub" id="wmDrawerSub">—</p>
                    </div>
                    <button type="button" class="wm-drawer-close" data-drawer-close aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <!-- Target headcount editor (Coordinator only; filled by workload_matrix.js) -->
                <div class="wm-drawer-target" id="wmDrawerTarget" hidden></div>
                <div class="wm-drawer-search">
                    <div class="search-box">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <input type="text" id="wmDrawerSearch" placeholder="Filter staff…" autocomplete="off">
                    </div>
                    <p class="wm-drawer-hint">Sorted by current load — lightest first, so the fair pick is the top one.</p>
                </div>
                <div class="wm-drawer-body" id="wmDrawerBody"></div>
            </aside>

            <!-- Load drawer: everyone's semester hours; picking a member filters the table -->
            <aside class="wm-drawer" id="wmLoadDrawer" hidden aria-labelledby="wmLoadTitle">
                <div class="wm-drawer-head">
                    <div>
                        <span class="wm-drawer-tag">Staff load</span>
                        <h3 class="wm-drawer-title" id="wmLoadTitle">Semester hours from course allocations</h3>
                        <p class="wm-drawer-sub" id="wmLoadSub">—</p>
                    </div>
                    <button type="button" class="wm-drawer-close" data-drawer-close aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="wm-drawer-search">
                    <div class="search-box">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <input type="text" id="wmLoadSearch" placeholder="Filter staff…" autocomplete="off">
                    </div>
                    <div class="wm-band-filter" id="wmLoadBand" role="group" aria-label="Load band">
                        <button type="button" class="wm-band-btn is-active" data-band="all">All</button>
                        <button type="button" class="wm-band-btn" data-band="over"><span class="wm-band-dot band-over"></span>Overloaded</button>
                        <button type="button" class="wm-band-btn" data-band="heavy"><span class="wm-band-dot band-heavy"></span>Heavy</button>
                        <button type="button" class="wm-band-btn" data-band="ok"><span class="wm-band-dot band-ok"></span>Balanced</button>
                        <button type="button" class="wm-band-btn" data-band="under"><span class="wm-band-dot band-under"></span>Under-used</button>
                    </div>
                    <p class="wm-drawer-hint">Heaviest first. Pick someone to filter the table to their rows.</p>
                </div>
                <div class="wm-drawer-body" id="wmLoadBody"></div>
            </aside>

            <!-- Allocation suggestions: fill gaps, then even out (side drawer — components.css) -->
            <div class="side-drawer-overlay" id="wmBalanceModal" hidden>
                <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="wmBalanceTitle">
                    <div class="side-drawer-header">
                        <div>
                            <h3 class="side-drawer-title" id="wmBalanceTitle">Suggested allocation</h3>
                            <p class="side-drawer-subtitle">Fill every course to its target, then even out the semester load</p>
                        </div>
                        <button type="button" class="side-drawer-close" id="wmBalanceClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                    </div>
                    <div class="side-drawer-body" id="wmBalanceBody"></div>
                    <div class="side-drawer-footer">
                        <button type="button" class="btn-drawer-cancel" id="wmBalanceDismiss">Close</button>
                        <button type="button" class="btn-drawer-submit" id="wmBalanceApplyAll" hidden>Apply all</button>
                    </div>
                </div>
            </div>

        </section>

        <!-- Course hours: the "Course Workload" sheet. Set up once a semester. -->
        <section data-hub-panel="hours" <?= $panel('hours') ?>>
            <div class="wm-toolbar">
                <div class="wm-toolbar-inner">
                    <div class="search-box wm-search">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <input type="text" id="wmHoursSearch" placeholder="Search course, lecturer or TAL…" autocomplete="off">
                    </div>
                    <div class="wm-filter-group">
                        <label class="wm-filter-label" for="wmHoursYear">Year</label>
                        <select class="wm-select" id="wmHoursYear">
                            <option value="all">All years</option>
                            <option value="1">1st year</option>
                            <option value="2">2nd year</option>
                            <option value="3">3rd year</option>
                            <option value="4">4th year</option>
                        </select>
                    </div>
                    <div class="wm-filter-group">
                        <label class="wm-filter-label" for="wmHoursProgram">Programme</label>
                        <select class="wm-select" id="wmHoursProgram">
                            <option value="all">All</option>
                            <option value="CS">CS</option>
                            <option value="IS">IS</option>
                        </select>
                    </div>
                    <div class="wm-filter-group">
                        <label class="wm-filter-label" for="wmHoursType">Type</label>
                        <select class="wm-select" id="wmHoursType">
                            <option value="all">All types</option>
                            <?php foreach (CourseWorkloadModel::SUPPORT_TYPES as $key => $label): ?>
                                <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                            <option value="none"><?= htmlspecialchars(CourseWorkloadModel::NOT_SET) ?></option>
                        </select>
                    </div>
                    <button type="button" class="btn-ghost wm-clear" id="wmHoursClear" hidden>
                        <i class="fa-solid fa-xmark"></i> Clear
                    </button>
                    <?php if ($canEdit): ?>
                    <!-- Phase 8: every course's settings from the last time it
                         ran (POST /workload/courses/copy-settings). Shown by
                         workload_matrix.js only when some course has them. -->
                    <button type="button" class="btn-ghost wm-copy-all" id="wmCopyAll" hidden
                            title="Type, target, weekly hours, students and TAL as set the last time each course ran. Nobody is allocated.">
                        <i class="fa-solid fa-clock-rotate-left"></i> Copy all from last time
                    </button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="dir-card wm-matrix-card">
                <div class="wm-table-head-note" id="wmHoursCount"></div>
                <div class="dir-scroll">
                    <table class="dir-table wm-table" id="wmHoursTable">
                        <thead id="wmHoursThead"></thead>
                        <tbody id="wmHoursTbody"></tbody>
                    </table>
                </div>
                <p class="dir-empty" id="wmHoursEmpty" hidden>Nothing matches those filters.</p>
            </div>

            <?php if ($canEdit): ?>
            <!-- Course hours editor (Coordinator only): the "Course Workload"
                 sheet's figures for one course. Opened from a row's pencil in
                 the Course hours view; workload_matrix.js fills it and saves it
                 with PUT /workload/courses/{code}/hours. An EMPTY box means "use
                 the default" (the timetable's hours / no students entered). -->
            <div class="side-drawer-overlay" id="wmHoursModal" hidden>
                <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="wmHoursTitle">
                    <div class="side-drawer-header">
                        <div>
                            <h3 class="side-drawer-title" id="wmHoursTitle">Course hours</h3>
                            <p class="side-drawer-subtitle" id="wmHoursSub">—</p>
                        </div>
                        <button type="button" class="side-drawer-close" id="wmHoursClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                    </div>
                    <form class="side-drawer-body" id="wmHoursForm" novalidate>
                        <!-- Phase 8: this course's settings from the last time it
                             ran; workload_matrix.js shows it when there are any. -->
                        <div class="wm-copy-row" id="wmHoursCopyRow" hidden>
                            <button type="button" class="btn-ghost" id="wmHoursCopy">
                                <i class="fa-solid fa-clock-rotate-left"></i> Copy from <span id="wmHoursCopyFrom"></span>
                            </button>
                            <p class="wm-hours-hint">Brings back the type, target, hours, students and TAL set for this course then. Nobody is allocated.</p>
                        </div>
                        <div class="form-row">
                            <label for="wmHoursLecture">Lecture hours a week</label>
                            <input type="number" id="wmHoursLecture" min="0" max="40" step="0.5">
                            <p class="wm-hours-hint" id="wmHoursLectureHint"></p>
                        </div>
                        <div class="form-row">
                            <label for="wmHoursCoursework">Coursework hours a week</label>
                            <input type="number" id="wmHoursCoursework" min="0" max="40" step="0.5">
                            <p class="wm-hours-hint" id="wmHoursCourseworkHint"></p>
                        </div>
                        <div class="form-row">
                            <label for="wmHoursStudents">Number of students</label>
                            <input type="number" id="wmHoursStudents" min="0" max="2000" step="1">
                            <p class="wm-hours-hint">Used for assignment marking: 2 hours per 30 students.</p>
                        </div>
                        <div class="form-row">
                            <label for="wmHoursTal">TAL/TI lecturer</label>
                            <select id="wmHoursTal"></select>
                            <p class="wm-hours-hint">A junior who gives part of the lectures.</p>
                        </div>
                        <div class="form-row" id="wmHoursShareRow">
                            <label for="wmHoursShare">Their share of the lectures</label>
                            <input type="number" id="wmHoursShare" min="0.05" max="1" step="0.05" placeholder="e.g. 0.3">
                        </div>
                        <!-- Live preview of the semester figures; the saved ones come back from the server -->
                        <div class="wm-hours-preview" id="wmHoursPreview" aria-live="polite"></div>
                        <p class="wm-hours-error" id="wmHoursError" role="alert" hidden></p>
                    </form>
                    <div class="side-drawer-footer">
                        <button type="button" class="btn-drawer-cancel" id="wmHoursCancel">Cancel</button>
                        <button type="submit" class="btn-drawer-submit" id="wmHoursSave" form="wmHoursForm">Save</button>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </section>
    </div>

    <?php if ($schedulerData): ?>
    <div class="sched-page" id="schedPage">

        <!-- Duties: the requests waiting for approval, then the board -->
        <section class="sched-view-panel" id="panelDuties" data-hub-panel="duties" <?= $panel('duties') ?>>

            <!-- Requests from lecturers. Hidden when none is waiting. -->
            <div class="dir-card sched-card sched-requests-card" id="requestsCard" hidden>
                <div class="sched-panel-header">
                    <div>
                        <h3>Waiting for approval (<span id="requestsCount">0</span>)</h3>
                        <p class="page-head-sub">Approving books the named staff for every week requested and allocates the open places. Rejecting tells the lecturer why.</p>
                    </div>
                    <div class="sched-batch-actions">
                        <button type="button" class="btn-primary" id="batchApproveBtn" disabled>
                            <i class="fa-solid fa-check"></i> <span>Approve selected (<span id="selectedCount">0</span>)</span>
                        </button>
                    </div>
                </div>
                <div class="dir-scroll">
                    <table class="dir-table" id="requestsTable">
                        <thead>
                            <tr>
                                <th style="width:42px;"><input type="checkbox" id="selectAllRequests" aria-label="Select all requests"></th>
                                <th style="width:120px;">Requested by</th>
                                <th style="min-width:220px;">Duty</th>
                                <th style="width:150px;">When</th>
                                <th style="width:170px;">Time</th>
                                <th style="min-width:160px;">Staff</th>
                                <th style="width:170px;">Can we fill it?</th>
                                <th style="width:170px;text-align:right;"></th>
                            </tr>
                        </thead>
                        <tbody id="requestsBody"></tbody>
                    </table>
                </div>
            </div>

            <!-- The board: upcoming duties only, one week at a time -->
            <div class="dir-card sched-card">
                <div class="sched-panel-header">
                    <div>
                        <h3 id="weekHeading">Duties</h3>
                        <p class="page-head-sub">Upcoming duties only: once a day has passed, its duties are in History. Auto-allocate swaps in leave covers and fills every gap with the least-loaded staff who are free.</p>
                    </div>
                    <div class="sched-board-actions">
                        <div class="sched-week-nav" role="group" aria-label="Week">
                            <button type="button" class="sched-week-btn" id="weekPrev" aria-label="Previous week"><i class="fa-solid fa-chevron-left"></i></button>
                            <span class="sched-week-label" id="weekLabel">—</span>
                            <button type="button" class="sched-week-btn" id="weekNext" aria-label="Next week"><i class="fa-solid fa-chevron-right"></i></button>
                        </div>
                        <button type="button" class="btn-outline" id="addDutyBtn">
                            <i class="fa-solid fa-plus"></i> Add duty
                        </button>
                        <button type="button" class="btn-primary" id="autoAllocateBtn">
                            Auto-allocate week
                        </button>
                    </div>
                </div>
                <div class="dir-scroll">
                    <table class="dir-table duty-table">
                        <thead>
                            <tr>
                                <th style="width:110px;">Date</th>
                                <th style="width:150px;">Time</th>
                                <th style="width:110px;">Course</th>
                                <th style="min-width:200px;">Duty</th>
                                <th style="width:110px;">Requested by</th>
                                <th style="min-width:260px;">Assigned staff</th>
                                <th style="width:80px;">Staff</th>
                                <th style="width:200px;text-align:right;"></th>
                            </tr>
                        </thead>
                        <tbody id="dutyGrid"></tbody>
                    </table>
                </div>
                <p class="dir-empty" id="dutyEmpty" hidden>No upcoming duties this week. Approve a request or add one by hand.</p>
            </div>
        </section>

        <!-- Who's free -->
        <section class="sched-view-panel" id="panelAvailability" data-hub-panel="free" <?= $panel('free') ?>>
            <div class="dir-card sched-card">
                <div class="sched-panel-header">
                    <div>
                        <h3>Who's free</h3>
                        <p class="page-head-sub">
                            The weekly availability every allocation is checked against. Pick one person to see their whole week.
                        </p>
                    </div>
                    <div class="sched-avail-controls">
                        <div class="sched-combo" id="availStaffCombo">
                            <button type="button" class="sched-combo-trigger" id="availStaffBtn" aria-haspopup="listbox" aria-expanded="false">
                                <i class="fa-solid fa-user"></i>
                                <span id="availStaffLabel">All staff</span>
                                <i class="fa-solid fa-chevron-down sched-combo-caret"></i>
                            </button>
                            <div class="sched-combo-pop" id="availStaffPop" hidden>
                                <div class="search-box">
                                    <i class="fa-solid fa-magnifying-glass"></i>
                                    <input type="text" id="availStaffSearch" placeholder="Search name or code…" autocomplete="off">
                                </div>
                                <div class="sched-combo-list" id="availStaffList" role="listbox"></div>
                            </div>
                        </div>
                        <div class="seg" id="availDaySeg" role="group" aria-label="Weekday"></div>
                    </div>
                </div>
                <div class="sched-legend">
                    <span class="legend-item"><span class="avail-swatch is-free"></span> Free</span>
                    <span class="legend-item"><span class="avail-swatch is-busy"></span> Busy — unavailable, on leave or on duty (hover to see which)</span>
                </div>
                <div class="dir-scroll">
                    <table class="dir-table avail-table" id="availTable">
                        <thead id="availHead"></thead>
                        <tbody id="availBody"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- The three panels below are side drawers (components.css).
             Allocation explanation: why these people, and who was ruled out -->
        <div class="side-drawer-overlay" id="allocModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="allocModalTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="allocModalTitle">Allocation result</h3>
                        <p class="side-drawer-subtitle">Who was picked, and who was ruled out</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="allocModalClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="side-drawer-body" id="allocModalBody"></div>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-cancel" id="allocModalDismiss">Close</button>
                </div>
            </div>
        </div>

        <!-- Manual add/remove picker -->
        <div class="side-drawer-overlay" id="swapModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="swapModalTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="swapModalTitle">Add staff</h3>
                        <p class="side-drawer-subtitle">Free and least-busy staff first</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="swapModalClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="side-drawer-body" id="swapModalBody"></div>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-submit" id="swapModalDismiss">Done</button>
                </div>
            </div>
        </div>

        <!-- Invite preview — the spreadsheet's previewEmail(), shown honestly -->
        <div class="side-drawer-overlay" id="inviteModal" hidden>
            <div class="side-drawer side-drawer--wide" role="dialog" aria-modal="true" aria-labelledby="inviteModalTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="inviteModalTitle">Invite preview</h3>
                        <p class="side-drawer-subtitle">The email and calendar invite the assigned staff will get</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="inviteModalClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="side-drawer-body" id="inviteModalBody"></div>
                <div class="side-drawer-footer sched-invite-foot">
                    <p class="sched-invite-note">
                        <i class="fa-solid fa-circle-info"></i>
                        Preview only — sending mail and creating the calendar event are backend work, not wired up yet.
                    </p>
                    <button type="button" class="btn-drawer-cancel" id="inviteModalDismiss">Close</button>
                </div>
            </div>
        </div>

        <!-- Add a duty by hand (no lecturer request behind it) -->
        <div class="side-drawer-overlay" id="addDutyModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="addDutyTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="addDutyTitle">Add a duty</h3>
                        <p class="side-drawer-subtitle">Saved with nobody on it; then Fill it or add people with +</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="addDutyClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <form class="side-drawer-body" id="addDutyForm" novalidate>
                    <div class="form-row">
                        <label for="addDutyCourse">Course</label>
                        <select id="addDutyCourse" required></select>
                        <p class="wm-hours-hint" id="addDutyFor"></p>
                    </div>
                    <div class="form-row">
                        <label for="addDutyName">Title</label>
                        <input type="text" id="addDutyName" maxlength="150" placeholder="e.g. Lab Test Invigilation" required>
                    </div>
                    <div class="form-row">
                        <label for="addDutyDate">Date</label>
                        <input type="date" id="addDutyDate" required>
                        <p class="wm-hours-hint">A weekday from today on.</p>
                    </div>
                    <div class="sched-form-pair">
                        <div class="form-row">
                            <label for="addDutyStart">Starts</label>
                            <select id="addDutyStart"></select>
                        </div>
                        <div class="form-row">
                            <label for="addDutyLength">Hours</label>
                            <select id="addDutyLength"></select>
                        </div>
                    </div>
                    <p class="wm-hours-hint">Duties run between 8:00 and 17:00, never through the 12–1 lunch break.</p>
                    <div class="sched-form-pair">
                        <div class="form-row">
                            <label for="addDutyHeadcount">People needed</label>
                            <input type="number" id="addDutyHeadcount" min="1" max="20" step="1" value="2">
                        </div>
                        <div class="form-row">
                            <label for="addDutyRoom">Room</label>
                            <select id="addDutyRoom"></select>
                        </div>
                    </div>
                    <p class="wm-hours-error" id="addDutyError" role="alert" hidden></p>
                </form>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-cancel" id="addDutyCancel">Cancel</button>
                    <button type="submit" class="btn-drawer-submit" id="addDutySave" form="addDutyForm">Add duty</button>
                </div>
            </div>
        </div>

        <!-- Cancel an upcoming duty: the confirm step, with "this week / the remaining weeks" -->
        <div class="side-drawer-overlay" id="cancelDutyModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="cancelDutyTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="cancelDutyTitle">Cancel this duty?</h3>
                        <p class="side-drawer-subtitle">It is removed from the board and shows as "cancelled" in History</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="cancelDutyClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="side-drawer-body" id="cancelDutyBody"></div>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-cancel" id="cancelDutyKeep">Keep it</button>
                    <button type="button" class="btn-drawer-submit sched-btn-danger" id="cancelDutyConfirm">Cancel duty</button>
                </div>
            </div>
        </div>

        <!-- Reject a request: the confirm step, with the reason the lecturer is told -->
        <div class="side-drawer-overlay" id="rejectModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="rejectTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="rejectTitle">Reject this request?</h3>
                        <p class="side-drawer-subtitle" id="rejectSub">—</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="rejectClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <form class="side-drawer-body" id="rejectForm" novalidate>
                    <div class="form-row">
                        <label for="rejectNote">Reason (the lecturer is told)</label>
                        <textarea id="rejectNote" rows="3" maxlength="255" placeholder="e.g. No instructors are free that week"></textarea>
                    </div>
                </form>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-cancel" id="rejectKeep">Keep it</button>
                    <button type="submit" class="btn-drawer-submit sched-btn-danger" id="rejectConfirm" form="rejectForm">Reject request</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- History: every allocation this semester, from allocation_log -->
    <section class="hist-page" data-hub-panel="history" <?= $panel('history') ?>>

        <!-- One toolbar: when (period picker), then what (search, kind, grouping) -->
        <div class="wm-toolbar hist-toolbar">
            <div id="histPeriodNav"></div>
            <div class="wm-toolbar-inner">
                <div class="search-box wm-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="histSearch" placeholder="Search staff, course or lecturer…" autocomplete="off">
                </div>

                <div class="seg" id="histKindSeg" role="group" aria-label="Kind">
                    <button type="button" class="seg-btn active" data-kind="all">All</button>
                    <button type="button" class="seg-btn" data-kind="duty">Duties</button>
                    <button type="button" class="seg-btn" data-kind="course">Course changes</button>
                </div>

                <div class="wm-filter-group">
                    <label class="wm-filter-label" for="histGroup">Group by</label>
                    <select class="wm-select" id="histGroup">
                        <option value="none">No grouping</option>
                        <option value="week">Week</option>
                        <option value="date">Day</option>
                        <option value="course">Course</option>
                        <option value="lecturer">Lecturer</option>
                        <option value="staff">Staff member</option>
                    </select>
                </div>

                <button type="button" class="btn-ghost wm-clear" id="histClear" hidden>
                    <i class="fa-solid fa-xmark"></i> Clear
                </button>

                <button type="button" class="btn-outline hist-export" id="histExport" title="Download what is shown, as a CSV file">
                    <i class="fa-solid fa-file-arrow-down"></i> Export CSV
                </button>
            </div>
        </div>

        <div class="dir-card">
            <div class="wm-table-head-note" id="histCount"></div>
            <div class="dir-scroll">
                <table class="dir-table hist-table" id="histTable">
                    <!-- Click a heading to sort by it; click again to reverse. -->
                    <thead id="histHead">
                        <tr>
                            <!-- Shares of the width, not pixels, so the columns spread across the card. -->
                            <th style="width:14%;"><button type="button" class="hist-sort" data-sort="date">Date</button></th>
                            <th style="width:22%;"><button type="button" class="hist-sort" data-sort="staff">Staff</button></th>
                            <th style="width:15%;"><button type="button" class="hist-sort" data-sort="course">Course</button></th>
                            <th style="width:14%;"><button type="button" class="hist-sort" data-sort="lecturer">Lecturer</button></th>
                            <th style="width:22%;">What</th>
                            <th style="width:13%;"><button type="button" class="hist-sort" data-sort="how">How</button></th>
                        </tr>
                    </thead>
                    <tbody id="histBody"></tbody>
                </table>
            </div>
            <p class="dir-empty" id="histEmpty" hidden>Nothing allocated in this period.</p>
        </div>
    </section>
</div>

<script src="/js/period_nav.js"></script>
<script type="application/json" id="histData"><?= json_encode($historyData) ?></script>
<!-- Before the matrix and scheduler scripts: they announce their state as they
     start, and History has to be listening. -->
<script src="/js/workload_history.js"></script>
<script type="application/json" id="wmData"><?= json_encode($matrixData) ?></script>
<script src="/js/workload_matrix.js"></script>
<?php if ($schedulerData): ?>
    <script type="application/json" id="schedData"><?= json_encode($schedulerData) ?></script>
    <script src="/js/scheduler.js"></script>
<?php endif; ?>
<!-- Last: its first show() fires hub:tab, which scheduler.js must already hear. -->
<script src="/js/workload_hub.js"></script>
<script src="/js/term_picker.js"></script>
