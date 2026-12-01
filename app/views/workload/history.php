<?php
// workload/history.php: the History tab.
// Part of workload_distribution.php (split out on 2026-11-29, unchanged);
// it uses that view's variables ($canEdit, $panel(), $schedulerData, ...).
?>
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
                    <button type="button" class="seg-btn" data-kind="cover">Covers</button>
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
