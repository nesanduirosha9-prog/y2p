<?php
// workload/free.php: the Who's free tab.
// Part of workload_distribution.php (split out on 2026-11-29, unchanged);
// it uses that view's variables ($canEdit, $panel(), $schedulerData, ...).
?>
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
