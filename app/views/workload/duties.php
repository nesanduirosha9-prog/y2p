<?php
// workload/duties.php: the Duties tab: duty requests and session requests waiting for approval, then the board of upcoming duties.
// Part of workload_distribution.php (split out on 2026-11-29, unchanged);
// it uses that view's variables ($canEdit, $panel(), $schedulerData, ...).
?>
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

            <!-- Schedule requests: extra weekly sessions the staff asked for on
                 their Timetable tab (Phase C, js/session_requests.js). Hidden when none is waiting. -->
            <div class="dir-card sched-card sched-requests-card" id="sessionRequestsCard" hidden>
                <div class="sched-panel-header">
                    <div>
                        <h3>Session requests (<span id="sessionRequestsCount">0</span>)</h3>
                        <p class="page-head-sub">Extra weekly sessions asked for on the staff Timetable tab. Approving picks the start week and a free room; it then shows on the requester's timetable for those weeks only. Rejecting tells them why.</p>
                    </div>
                </div>
                <div class="dir-scroll">
                    <table class="dir-table" id="sessionRequestsTable">
                        <thead>
                            <tr>
                                <th style="width:120px;">Requested by</th>
                                <th style="min-width:220px;">Course</th>
                                <th style="min-width:170px;">Slots</th>
                                <th style="width:110px;">Weeks</th>
                                <th style="width:110px;">Students</th>
                                <th style="width:170px;text-align:right;"></th>
                            </tr>
                        </thead>
                        <tbody id="sessionRequestsBody"></tbody>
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
                <p class="dir-empty" id="dutyEmpty" hidden>No upcoming duties or extra sessions this week. Approve a request or add a duty by hand.</p>
            </div>
        </section>
