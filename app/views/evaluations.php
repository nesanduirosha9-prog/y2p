<?php

// evaluations.php — Monthly Reports at /evaluations (EvaluationsController):
// the Coordinator's and the In-Charge's view of every instructor's monthly
// work report (Phase 9).
//
// A shell: js/evaluations.js draws the counts and the table from #evData
// (WorkReportModel::forReview(): every report of the term, plus a "not
// started" row for each course instructor who hasn't begun one). A row opens
// to show the items, the lecturer's ticks and comment. CSV: /reports/export.

?>

<div class="<?= htmlspecialchars($viewClass) ?> eval-page" id="evalPage">
    <?php
    $termBase = '/evaluations';
    $termTab  = null;
    require __DIR__ . '/components/term_picker.php';
    ?>

    <div class="wm-toolbar">
        <div class="wm-toolbar-inner">
            <div class="search-box">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input type="text" id="evSearch" placeholder="Search course, instructor, work…" autocomplete="off">
            </div>
            <label class="session-filter-label" for="evMonth">Month</label>
            <select id="evMonth" class="wm-select">
                <option value="">All months</option>
                <?php foreach ($evalData['months'] as $i => $m): ?>
                    <option value="<?= htmlspecialchars($m['value']) ?>"<?= $i === 0 ? ' selected' : '' ?>><?= htmlspecialchars($m['label']) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="seg" id="evStatus" role="group" aria-label="Status">
                <button type="button" class="seg-btn active" data-status="">All</button>
                <button type="button" class="seg-btn" data-status="none">Not started</button>
                <button type="button" class="seg-btn" data-status="draft">Draft</button>
                <button type="button" class="seg-btn" data-status="submitted">Submitted</button>
                <button type="button" class="seg-btn" data-status="evaluated">Evaluated</button>
            </div>
            <a class="btn-secondary" id="evCsv" href="#"><i class="fa-solid fa-file-csv"></i> CSV</a>
        </div>
    </div>

    <div class="wr-counts" id="evCounts"></div>

    <div class="dir-card">
        <div class="dir-scroll">
            <table class="dir-table" id="evTable">
                <thead>
                    <tr>
                        <th style="width:130px;">Month</th>
                        <th>Course</th>
                        <th>Instructor</th>
                        <th style="width:120px;">Status</th>
                        <th class="num" style="width:90px;">Items</th>
                        <th class="num" style="width:120px;">Acknowledged</th>
                        <th style="width:140px;">Evaluated by</th>
                    </tr>
                </thead>
                <tbody id="evBody"></tbody>
            </table>
            <p class="dir-empty" id="evEmpty" hidden>No reports match.</p>
        </div>
    </div>
</div>

<script type="application/json" id="evData"><?= json_encode($evalData, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="/js/evaluations.js"></script>
<script src="/js/term_picker.js"></script>
