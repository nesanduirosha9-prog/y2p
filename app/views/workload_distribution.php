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
// The tabs' markup is in views/workload/ (allocations, hours, duties, free,
// duty_drawers, history), one file each; this file is the frame around them.
//
// This view is a SHELL. Every row, pill and number is rendered by
// js/workload_matrix.js, js/scheduler.js and js/workload_history.js from the
// JSON payloads at the bottom, which WorkloadController::distribution() builds. js/workload_hub.js
// switches the tabs.
//
// $viewClass / $canEdit come from
// WorkloadController::COPY. $tabs lists the tabs this position may see; $tab is
// the one to open on (?tab=).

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
        <!-- Before History (after Who's free for the Coordinator): the hours behind the Allocations figures -->
        <button type="button" class="sched-nav-tab" data-tab="hours" role="tab">
            <i class="fa-solid fa-clock"></i>
            <span>Course hours</span>
        </button>
        <button type="button" class="sched-nav-tab" data-tab="history" role="tab">
            <i class="fa-solid fa-clock-rotate-left"></i>
            <span>History</span>
        </button>
    </nav>
    <?php endif; ?>

    <!-- The matrix: two tabs (workload_matrix.js, workload_hours.js, workload_suggest.js) -->
    <div class="<?= htmlspecialchars($viewClass) ?> wm-page" id="wmPage" data-can-edit="<?= $canEdit ? '1' : '0' ?>">

<?php require __DIR__ . '/workload/allocations.php'; ?>

<?php require __DIR__ . '/workload/hours.php'; ?>
    </div>

    <?php if ($schedulerData): ?>
    <div class="sched-page" id="schedPage">

<?php require __DIR__ . '/workload/duties.php'; ?>

<?php require __DIR__ . '/workload/free.php'; ?>

<?php require __DIR__ . '/workload/duty_drawers.php'; ?>
    </div>
    <?php endif; ?>

<?php require __DIR__ . '/workload/history.php'; ?>
</div>

<script src="/js/period_nav.js"></script>
<script type="application/json" id="histData"><?= json_encode($historyData) ?></script>
<!-- Before the matrix and scheduler scripts: they announce their state as they
     start, and History has to be listening. -->
<script src="/js/workload_history.js"></script>
<script type="application/json" id="wmData"><?= json_encode($matrixData) ?></script>
<script src="/js/workload_matrix.js"></script>
<script src="/js/workload_hours.js"></script>
<script src="/js/workload_suggest.js"></script>
<?php if ($schedulerData): ?>
    <script type="application/json" id="schedData"><?= json_encode($schedulerData) ?></script>
    <script src="/js/scheduler.js"></script>
    <script src="/js/duty_requests.js"></script>
    <script src="/js/session_requests.js"></script>
    <script src="/js/whos_free.js"></script>
<?php endif; ?>
<!-- Last: its first show() fires hub:tab, which scheduler.js must already hear. -->
<script src="/js/workload_hub.js"></script>
<script src="/js/term_picker.js"></script>
