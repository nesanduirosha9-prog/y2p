<?php

// instructor/leave.php — "Leave" page (LeaveController).
// The member's own leave and the Request / Edit Leave panel. Leave is
// approved on paper, so this only records it: no status, upcoming until its
// last day passes, then history.
//
// One page in the Workload pages' look (2026-12-01; it had two tabs): one
// toolbar (type, date range, Request leave) over two table cards, Upcoming
// then History. Every row renders client-side by /js/instructor/leave.js
// (cells from /js/leave_cells.js) from $leaveData, which
// LeaveController::index() builds from LeaveRequestModel:
//   today    server date, splits Upcoming from History
//   rank     the member's rank — covers share it, and so their badge style
//   records  the member's leave, each with its per-day covers
//   covers   who may cover (same rank, active, not the member); per day the
//            form asks GET /leave/cover-options who is free (Phase 9 step 2)
//   calendar the semester's working days (closed days with the reason),
//            now / dayStart / dayEnd for the hour pickers
// $tab: ?tab=history (old links) scrolls to History.
?>

<div class="lr-page lv-page" id="lvPage" data-open="<?= htmlspecialchars($tab) ?>">

    <!-- One page (2026-12-01): the filters once, then Upcoming, then History -->
    <div class="wm-toolbar-card lv-toolbar" data-filters>
        <label class="lr-filter">
            <span>Type</span>
            <select class="wm-select" data-filter="type">
                <option value="all">All types</option>
                <option value="sick">Sick leave</option>
                <option value="other">Other</option>
            </select>
        </label>
        <label class="lr-filter">
            <span>From</span>
            <input type="date" class="wm-select" data-filter="from">
        </label>
        <label class="lr-filter">
            <span>To</span>
            <input type="date" class="wm-select" data-filter="to">
        </label>
        <button type="button" class="btn-ghost" data-clear hidden>Clear filters</button>
        <button type="button" class="btn-primary lv-toolbar-end" id="requestLeaveBtn"><i class="fa-solid fa-plus"></i> Request leave</button>
    </div>

    <section class="wm-matrix-card lv-section" id="lvUpcoming" aria-labelledby="lvUpcomingTitle">
        <div class="lv-section-head">
            <h3 id="lvUpcomingTitle">Upcoming <span class="lv-count" data-count="upcoming"></span></h3>
            <p data-summary="upcoming">Cancel up to the day before it starts; change it until its last day.</p>
        </div>
        <div class="dir-scroll">
            <table class="dir-table wm-table lv-table">
                <thead>
                    <tr>
                        <th class="lv-col-dates">Dates</th>
                        <th class="lv-col-type">Type</th>
                        <th class="lv-col-hours">Hours</th>
                        <th>Days and cover</th>
                        <th>Reason</th>
                            <th class="lv-col-actions"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody data-rows="upcoming"></tbody>
            </table>
        </div>
    </section>

    <section class="wm-matrix-card lv-section" id="lvHistory" aria-labelledby="lvHistoryTitle">
        <div class="lv-section-head">
            <h3 id="lvHistoryTitle">History <span class="lv-count" data-count="history"></span></h3>
            <p data-summary="history">Leave whose last day has passed.</p>
        </div>
        <div class="dir-scroll">
            <table class="dir-table wm-table lv-table">
                <thead>
                    <tr>
                        <th class="lv-col-dates">Dates</th>
                        <th class="lv-col-type">Type</th>
                        <th class="lv-col-hours">Hours</th>
                        <th>Days and cover</th>
                        <th>Reason</th>
                        <th class="lv-col-actions"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody data-rows="history"></tbody>
            </table>
        </div>
    </section>

        <!-- Request Leave panel — .floating-panel (components.css) opens it over the page -->
        <aside class="lv-side-panel floating-panel" id="lvRequestPanel" hidden>
            <div class="lv-panel-header">
                <div class="lv-panel-header-left">
                    <button type="button" class="lv-btn-back" id="lvBackBtn" aria-label="Back to leave overview" title="Back">
                        <i class="fa-solid fa-arrow-left"></i>
                    </button>
                    <div>
                        <h2 id="lvPanelTitle">Request Leave</h2>
                        <p id="lvPanelSub">Select dates and a cover for each day</p>
                    </div>
                </div>
                <button type="button" class="modal-close" id="closeLeaveModal" title="Close" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="lv-panel-body">
                <div class="lv-form-row-2">
                    <div class="form-group">
                        <label class="lv-field-label"><i class="fa-solid fa-layer-group"></i> Leave Type</label>
                        <div class="req-select-wrapper">
                            <select class="req-select" id="lvType">
                                <option value="">Select type&hellip;</option>
                                <option value="sick">Sick Leave</option>
                                <option value="other">Other</option>
                            </select>
                            <i class="fa-solid fa-chevron-down chevron"></i>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="lv-field-label"><i class="fa-regular fa-pen-to-square"></i> Reason <span class="lv-optional" style="font-weight: 400; color: #94a3b8; font-size: 11px;">(Optional)</span></label>
                        <input type="text" class="req-input" id="lvReason" placeholder="Reason (optional)..." autocomplete="off">
                    </div>
                </div>

                <div class="form-group full-width">
                    <div class="lv-section-header">
                        <label class="lv-field-label"><i class="fa-regular fa-calendar-days"></i> Select Dates</label>
                        <span class="lv-selected-count-badge" id="lvDateCountBadge" style="display: none;">0 Days</span>
                    </div>
                    <div class="lv-calendar-card">
                        <?php require \app\core\Application::$ROOT_DIR . '/views/components/calendar.php'; ?>
                        <div class="lv-time-range-bar">
                            <div class="lv-time-bar-top">
                                <label class="lv-time-bar-label"><i class="fa-regular fa-clock"></i> Leave Hours</label>
                                <div class="lv-seg" id="lvDurationSeg" role="group" aria-label="Leave hours">
                                    <button type="button" class="lv-seg-btn active" data-duration="full">Full Day</button>
                                    <button type="button" class="lv-seg-btn" data-duration="partial">Specific Time</button>
                                </div>
                            </div>
                            <div class="lv-time-inputs-row" id="lvTimeInputsRow" hidden>
                                <div class="lv-time-group">
                                    <div class="lv-time-box">
                                        <span class="lv-time-tag">From</span>
                                        <select class="lv-time-clean-input" id="lvTimeFrom" aria-label="From"></select>
                                    </div>
                                    <span class="lv-time-divider"><i class="fa-solid fa-arrow-right"></i></span>
                                    <div class="lv-time-box">
                                        <span class="lv-time-tag">To</span>
                                        <select class="lv-time-clean-input" id="lvTimeTo" aria-label="To"></select>
                                    </div>
                                </div>
                                <div class="lv-time-summary-chip" id="lvTimePreviewText">
                                    <i class="fa-regular fa-clock"></i> 8:00 AM &ndash; 12:00 PM <strong>(4 hrs)</strong>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="lv-selected-dates" id="lvSelectedDates"></div>
                </div>

                <!-- Per-Day Cover Staff Assignment (Instructors Only, Mandatory) -->
                <div class="form-group full-width">
                    <div class="lv-section-header">
                        <label class="lv-field-label" style="margin: 0;">
                            <i class="fa-solid fa-user-shield"></i> Cover Staff by Date <span class="lv-required" style="color: #ef4444; font-size: 11px; font-weight: 700;">* Required</span>
                        </label>
                        <button type="button" class="lv-apply-all-btn" id="lvApplyAllBtn" style="display: none;">
                            <i class="fa-solid fa-clone"></i> Apply to all days
                        </button>
                    </div>
                    <p class="lv-field-hint" style="font-size: 11.5px; color: #64748b; margin-top: 3px; margin-bottom: 8px;">
                        Each day shows what you would miss. Only colleagues who are free at those hours can be chosen; the others are greyed out with the reason.
                    </p>
                    <div id="lvPerDayCoverContainer">
                        <div class="lv-no-dates-cover-hint" id="lvNoDatesCoverHint">
                            <i class="fa-regular fa-calendar-check"></i> Select dates from the calendar above to assign cover instructors.
                        </div>
                    </div>
                </div>
            </div>
            <div class="lv-panel-footer">
                <div class="btn-row">
                    <button type="button" class="btn-outline" id="cancelLeaveModal">Cancel</button>
                    <button type="button" class="btn-primary-sm lv-submit-btn" id="submitLeaveRequest" disabled>
                        <i class="fa-solid fa-paper-plane"></i> <span id="lvSubmitLabel">Submit</span>
                    </button>
                </div>
            </div>
        </aside>
</div>

<script type="application/json" id="leaveData"><?= json_encode($leaveData) ?></script>
<script src="/js/leave_cells.js"></script>
<script src="/js/instructor/leave.js"></script>

