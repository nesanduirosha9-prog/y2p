<?php
// workload/hours.php: the Course hours tab and (Coordinator) the hours editor.
// Part of workload_distribution.php (split out on 2026-11-29, unchanged);
// it uses that view's variables ($canEdit, $panel(), $schedulerData, ...).
// (PHP's `use` lines are per file, so this one imports what it needs itself.)
use app\models\WorkloadRules;
?>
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
                            <?php foreach (WorkloadRules::SUPPORT_TYPES as $key => $label): ?>
                                <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                            <option value="none"><?= htmlspecialchars(WorkloadRules::NOT_SET) ?></option>
                        </select>
                    </div>
                    <button type="button" class="btn-ghost wm-clear" id="wmHoursClear" hidden>
                        <i class="fa-solid fa-xmark"></i> Clear
                    </button>
                    <?php if ($canEdit): ?>
                    <!-- Phase 8: every course's settings from the last time it
                         ran (POST /workload/courses/copy-settings). Shown by
                         workload_hours.js only when some course has them. -->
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
                 the Course hours view; workload_hours.js fills it and saves it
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
                             ran; workload_hours.js shows it when there are any. -->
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
