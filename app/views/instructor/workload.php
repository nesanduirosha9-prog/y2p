<?php

// My Workload (GET /workload, instructor\WorkloadController): a junior's own
// workload statement for this semester. Phase 6.
//   Overview       their row of the Coordinator's "Workload Allocation" (hours
//                  and count per type), hours by course (per week / so far /
//                  semester), their duties, their leave, the days they cover
//   Assigned Work  My duties, My assigned courses
//   Monthly reports  the work done per course per month (Phase 9, WorkReportModel)
use app\core\Clock;
use app\core\ViewHelpers;

// $assignedCourses  CourseWorkloadModel::forStaff()
// $duties           DutyModel::forStaff() for this semester (+ my_how, my_note)
// $overview         WorkloadController::overview()
// $reportData       WorkReportModel::forInstructor() + canEdit, limits (js/instructor/work_reports.js)
// $canTakeLeave     an instructor (junior): leave is theirs only
$ov = $overview;
$fmtH = fn($h) => rtrim(rtrim(number_format((float) $h, 1), '0'), '.');
$fmtDate = fn($iso) => (new DateTimeImmutable($iso))->format('D j M');
$fmtRange = fn($from, $to) => $from === $to ? $fmtDate($from) : $fmtDate($from) . ' – ' . $fmtDate($to);
$plural = fn($n, $word) => $n . ' ' . $word . ($n == 1 ? '' : 's');
$today = Clock::today();
$HOW = ['auto' => 'Auto-allocated', 'requested' => 'Requested', 'manual' => 'Added by the Coordinator',
        'cover' => 'Cover', 'replacement' => 'Replacement'];
$upcoming = array_values(array_filter($duties, fn($d) => $d['date'] >= $today));
$past = array_reverse(array_values(array_filter($duties, fn($d) => $d['date'] < $today)));
$typeLabels = array_values(array_unique(array_column($assignedCourses, 'type_label')));
?>

<div class="wk-container">
    <?php
    // Which semester (Phase 8): the picker and, for a past term, a read-only
    // banner. $term / $isCurrentTerm / $terms come from WorkloadController.
    $termBase = '/workload';
    $termTab  = null;
    require __DIR__ . '/../components/term_picker.php';
    ?>

    <!-- Tab Bar -->
    <div class="wk-tabs" id="wkTabs">
        <button type="button" class="wk-tab active" data-tab="overview">
            <i class="fa-solid fa-chart-bar"></i> Overview
        </button>
        <button type="button" class="wk-tab" data-tab="assigned">
            <i class="fa-solid fa-layer-group"></i> Assigned Work
            <?php if ($upcoming): ?><span class="wk-tab-dot show" title="<?= count($upcoming) ?> upcoming dut<?= count($upcoming) === 1 ? 'y' : 'ies' ?>"></span><?php endif; ?>
        </button>
        <button type="button" class="wk-tab" data-tab="reports">
            <i class="fa-solid fa-file-lines"></i> Monthly reports
        </button>
    </div>

    <div class="wk-body" id="wk-panel-overview">

        <!-- The semester, and four numbers for it -->
        <div class="wk-sem-head">
            <h2><?= htmlspecialchars($ov['semester']) ?></h2>
            <?php if ($ov['week']): ?>
                <span class="wk-sem-week">Week <?= $ov['week'] ?> of <?= $ov['weeks'] ?></span>
            <?php elseif ($ov['period']): ?>
                <!-- Not a teaching week (AcademicCalendar): its name -->
                <span class="wk-sem-week"><?= htmlspecialchars($ov['period']) ?></span>
            <?php endif; ?>
            <span class="wk-sem-dates"><?= htmlspecialchars($ov['dates']) ?></span>
        </div>

        <div class="wk-stats">
            <div class="wk-stat-card tone-blue">
                <span class="wk-stat-icon"><i class="fa-regular fa-clock"></i></span>
                <div>
                    <p class="wk-stat-num"><?= $fmtH($ov['total']) ?> h</p>
                    <p class="wk-stat-name">This semester · <?= $plural($ov['tasks'], 'task') ?></p>
                </div>
            </div>
            <div class="wk-stat-card tone-green">
                <span class="wk-stat-icon"><i class="fa-solid fa-check"></i></span>
                <div>
                    <?php if ($ov['soFarOf'] > 0): ?>
                        <p class="wk-stat-num"><?= $fmtH($ov['soFar']) ?> <small>/ <?= $fmtH($ov['soFarOf']) ?> h</small></p>
                        <p class="wk-stat-name" title="Practicals, tutorials and lectures: finished weeks, less sessions missed on leave">Weekly work so far</p>
                    <?php else: ?>
                        <p class="wk-stat-num"><span class="wk-dash">—</span></p>
                        <p class="wk-stat-name">No weekly sessions this semester</p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="wk-stat-card tone-amber">
                <span class="wk-stat-icon"><i class="fa-regular fa-calendar-check"></i></span>
                <div>
                    <p class="wk-stat-num"><?= $ov['duties'] ?> <small><?= $ov['duties'] === 1 ? 'duty' : 'duties' ?></small></p>
                    <p class="wk-stat-name"><?= $ov['dutiesNext'] ?> to come · <?= $fmtH($ov['dutyHours']) ?> h</p>
                </div>
            </div>
            <div class="wk-stat-card tone-purple">
                <span class="wk-stat-icon"><i class="fa-solid fa-people-arrows"></i></span>
                <div>
                    <p class="wk-stat-num"><?= $plural($ov['leaveDays'], 'day') ?> <small>leave</small></p>
                    <p class="wk-stat-name">Covering others <?= $plural(count($ov['covering']), 'time') ?></p>
                </div>
            </div>
        </div>

        <!-- Their row of the Coordinator's "Workload Allocation" -->
        <?php if ($ov['load']): ?>
        <div class="wk-table-card">
            <div class="wk-table-header">
                <div>
                    <p>Your workload this semester</p>
                    <span class="wk-table-header-hint">The same figures the Workload Coordinator sees: hours (and how many) per kind of work</span>
                </div>
            </div>
            <div class="dir-scroll">
                <table class="dir-table wk-hours-table" id="wkLoadTable">
                    <thead>
                        <tr>
                            <?php foreach ($ov['loadColumns'] as $label): ?>
                                <th class="num"><?= htmlspecialchars($label) ?></th>
                            <?php endforeach; ?>
                            <th class="num">Total</th>
                            <th class="num">Tasks</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <?php foreach (array_keys($ov['loadColumns']) as $key): $t = $ov['load']['by_type'][$key]; ?>
                                <td class="num"><?= $t['count'] ? $fmtH($t['hours']) . ' h <span class="wk-count">(' . $t['count'] . ')</span>' : '<span class="wk-dash">—</span>' ?></td>
                            <?php endforeach; ?>
                            <td class="num"><strong><?= $fmtH($ov['load']['hours']) ?> h</strong></td>
                            <td class="num"><?= (int) $ov['load']['courses'] ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- Where the hours go, per course -->
        <div class="wk-table-card">
            <div class="wk-table-header">
                <p>Hours by course</p>
            </div>
            <?php if ($ov['courses']): ?>
            <div class="dir-scroll">
                <table class="dir-table wk-hours-table">
                    <thead>
                        <tr>
                            <th>Course</th>
                            <th>Role</th>
                            <th>When</th>
                            <th class="num">Per week</th>
                            <th class="num" title="Finished weeks only, less sessions that fell on your leave">So far</th>
                            <th class="num">Semester</th>
                            <th>Latest report</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ov['courses'] as $c): ?>
                            <tr>
                                <td>
                                    <div class="lec-identity">
                                        <?= ViewHelpers::codeBadge($c['code'], 'course', $c['name']) ?>
                                        <span class="lec-name"><?= htmlspecialchars($c['name']) ?></span>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($c['role']) ?><?php if ($c['role'] !== $c['type']): ?><span class="wk-sub"><?= htmlspecialchars($c['type']) ?></span><?php endif; ?></td>
                                <td><?= $c['schedule'] !== '' ? htmlspecialchars($c['schedule']) : '<span class="wk-dash">Outside the timetable</span>' ?></td>
                                <td class="num"><?= $c['weekly'] === null ? '<span class="wk-dash">—</span>' : $fmtH($c['weekly']) . ' h' ?></td>
                                <td class="num" <?= $c['missed'] ? 'title="' . $fmtH($c['missed']) . ' h missed while on leave"' : '' ?>>
                                    <?= $c['done'] === null ? '<span class="wk-dash">—</span>' : $fmtH($c['done']) . ' h' ?>
                                </td>
                                <td class="num"><?= $fmtH($c['planned']) ?> h</td>
                                <td>
                                    <?php if ($c['latest']): ?>
                                        <span class="wr-status wr-status-<?= htmlspecialchars($c['latest']['status']) ?>"><?= htmlspecialchars(ucfirst($c['latest']['status'])) ?></span>
                                        <span class="wk-sub"><?= htmlspecialchars($c['latest']['month']) ?></span>
                                    <?php else: ?>
                                        <span class="wk-dash">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="wk-total-row">
                            <td colspan="4">Total</td>
                            <td class="num"><?= $fmtH($ov['soFar']) ?> h</td>
                            <td class="num"><?= $fmtH(array_sum(array_column($ov['courses'], 'planned'))) ?> h</td>
                            <td></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <p class="dir-empty">You are not on any course this semester yet.</p>
            <?php endif; ?>
        </div>

        <div class="wk-overview-pair">
            <!-- Own leave this semester (leave_requests) -->
            <div class="wk-table-card">
                <div class="wk-table-header">
                    <p>Your leave</p>
                    <?php if ($canTakeLeave): ?><a href="/leave" class="link-action">Manage leave</a><?php endif; ?>
                </div>
                <?php if ($ov['leave']): ?>
                    <div class="dir-scroll">
                        <table class="dir-table">
                            <thead><tr><th>Dates</th><th>Hours</th><th>Covered by</th><th class="num">Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($ov['leave'] as $l): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($fmtRange($l['from'], $l['to'])) ?></td>
                                        <td><?= htmlspecialchars($l['hours']) ?></td>
                                        <td>
                                            <div class="tag-row">
                                                <?php foreach ($l['covers'] as $code): ?>
                                                    <?= ViewHelpers::codeBadge($code, 'staff') ?>
                                                <?php endforeach; ?>
                                            </div>
                                            <?php if ($l['moved'] > 0): ?><span class="wk-sub">−<?= htmlspecialchars((string) $l['moved']) ?> h moved to the cover</span><?php endif; ?>
                                        </td>
                                        <td class="num"><span class="wk-state <?= $l['upcoming'] ? 'is-upcoming' : '' ?>"><?= $l['upcoming'] ? 'Upcoming' : 'Taken' ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="dir-empty">No leave this semester.</p>
                <?php endif; ?>
            </div>

            <!-- Covering for colleagues: named on their leave, or swapped onto their duty -->
            <div class="wk-table-card">
                <div class="wk-table-header">
                    <p>Covering for colleagues</p>
                </div>
                <?php if ($ov['covering']): ?>
                    <div class="dir-scroll">
                        <table class="dir-table" id="wkCoveringTable">
                            <thead><tr><th>Date</th><th>For</th><th>What</th><th>Hours</th><th class="num">Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($ov['covering'] as $cv): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($fmtDate($cv['date'])) ?></td>
                                        <td>
                                            <div class="lec-identity">
                                                <?= ViewHelpers::codeBadge($cv['for_code'], 'staff', $cv['for_name']) ?>
                                                <?php if ($cv['for_name'] !== $cv['for_code']): ?><span class="lec-name"><?= htmlspecialchars($cv['for_name']) ?></span><?php endif; ?>
                                            </div>
                                        </td>
                                        <td><?= htmlspecialchars($cv['what']) ?></td>
                                        <td><?= htmlspecialchars($cv['hours']) ?></td>
                                        <td class="num"><span class="wk-state <?= $cv['upcoming'] ? 'is-upcoming' : '' ?>"><?= $cv['upcoming'] ? 'Upcoming' : 'Done' ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="dir-empty">Nobody has named you as their cover this semester.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="wk-body" id="wk-panel-assigned" hidden>
        <!-- My duties: what the Workload Coordinator put you on this semester -->
        <div class="wk-table-card">
            <div class="wk-table-header">
                <div>
                    <p><i class="fa-regular fa-calendar-check" style="color:#1a3a6b;margin-right:6px;"></i>My duties</p>
                    <span class="wk-table-header-hint">Dated duties you are on this semester. They also show in your timetable, on their dates.</span>
                </div>
                <span class="wk-table-header-hint" id="wkDutyCount"><?= count($upcoming) ?> to come · <?= count($past) ?> done</span>
            </div>
            <?php if ($duties): ?>
            <div class="dir-scroll">
                <table class="dir-table" id="wkDutiesTable">
                    <thead>
                        <tr>
                            <th style="width: 130px;">Date</th>
                            <th style="width: 120px;">Time</th>
                            <th style="width: 110px;">Course</th>
                            <th style="min-width: 200px;">Duty</th>
                            <th style="width: 110px;">Lecturer</th>
                            <th style="min-width: 170px;">How</th>
                            <th style="width: 100px;" class="num">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_merge($upcoming, $past) as $d): $isPast = $d['date'] < $today; ?>
                            <tr class="<?= $isPast ? 'wk-row-past' : '' ?>">
                                <td style="white-space: nowrap;"><?= htmlspecialchars($fmtDate($d['date'])) ?></td>
                                <td style="white-space: nowrap;"><?= sprintf('%d:00 – %d:00', $d['start_hour'], $d['start_hour'] + $d['duration_hours']) ?></td>
                                <td><?= ViewHelpers::codeBadge($d['course'], 'course', $d['course_name']) ?></td>
                                <td>
                                    <strong><?= htmlspecialchars($d['duty']) ?></strong>
                                    <?php if ($d['room'] !== ''): ?><span class="wk-sub"><?= htmlspecialchars($d['room']) ?></span><?php endif; ?>
                                </td>
                                <td><?= ViewHelpers::codeBadge($d['requester'], 'lecturer', $d['requester_name']) ?></td>
                                <td>
                                    <?php // A duty cover says whose place it took: "Covering for MKO". ?>
                                    <?= htmlspecialchars($d['my_how'] === 'cover' && preg_match('/^covering (\S+)/', $d['my_note'], $m)
                                        ? 'Covering for ' . $m[1] : ($HOW[$d['my_how']] ?? $d['my_how'])) ?>
                                    <?php if ($d['my_note'] !== ''): ?><span class="wk-sub"><?= htmlspecialchars($d['my_note']) ?></span><?php endif; ?>
                                </td>
                                <td class="num"><span class="wk-state <?= $isPast ? '' : 'is-upcoming' ?>"><?= $isPast ? 'Done' : 'Upcoming' ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <p class="dir-empty">No duties this semester.</p>
            <?php endif; ?>
        </div>

        <!-- Assigned Courses Table -->
        <div class="wk-table-card">
            <div class="wk-table-header">
                <div>
                    <p><i class="fa-solid fa-book-open" style="color:#1a3a6b;margin-right:6px;"></i>My Assigned Courses</p>
                    <span class="wk-table-header-hint">Courses the Workload Coordinator put you on this semester</span>
                </div>
                <span class="wk-table-header-hint" id="wkAssignedCoursesCount"><?= $plural(count($assignedCourses), 'assigned course') ?></span>
            </div>

            <div class="dir-controls" style="margin-bottom: 0;">
                <div class="search-box">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="wkCourseSearch" placeholder="Search courses, staff..." autocomplete="off">
                </div>

                <div class="seg" id="wkProgramFilter" role="group" aria-label="Filter by program">
                    <button type="button" class="seg-btn active" data-value="">All Programs</button>
                    <button type="button" class="seg-btn" data-value="CS">CS</button>
                    <button type="button" class="seg-btn" data-value="IS">IS</button>
                </div>

                <div class="seg seg-dark" id="wkYearFilter" role="group" aria-label="Filter by year">
                    <button type="button" class="seg-btn active" data-value="">All Years</button>
                    <button type="button" class="seg-btn" data-value="1">Year 1</button>
                    <button type="button" class="seg-btn" data-value="2">Year 2</button>
                    <button type="button" class="seg-btn" data-value="3">Year 3</button>
                    <button type="button" class="seg-btn" data-value="4">Year 4</button>
                </div>

                <div class="session-dropdown-wrapper">
                    <label for="wkSessionTypeFilter" class="session-filter-label">
                        <i class="fa-solid fa-layer-group"></i> Type:
                    </label>
                    <div class="session-select-box">
                        <select id="wkSessionTypeFilter" class="session-dropdown">
                            <option value="">All types</option>
                            <?php foreach ($typeLabels as $label): ?>
                                <option value="<?= htmlspecialchars($label) ?>"><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <i class="fa-solid fa-chevron-down select-chevron"></i>
                    </div>
                </div>
            </div>

            <div class="dir-scroll">
                <table class="dir-table" id="instructorAssignedCoursesTable">
                    <thead>
                        <tr>
                            <th style="width: 120px;">Course Code</th>
                            <th style="min-width: 220px;">Course Name</th>
                            <th style="width: 150px;">Role</th>
                            <th style="width: 90px;">Year</th>
                            <th style="width: 90px;">Program</th>
                            <th style="min-width: 130px;">Lecturers</th>
                            <th style="min-width: 150px;">Other Instructors</th>
                            <th style="width: 120px; text-align: right;">This semester</th>
                        </tr>
                    </thead>
                    <tbody id="assignedCoursesTbody">
                        <?php foreach ($assignedCourses as $ac): ?>
                            <?php
                            $lecCodes = array_column($ac['lecturers'], 'code');
                            $lecNames = array_column($ac['lecturers'], 'name');
                            $instCodes = array_column($ac['other_instructors'], 'code');
                            $instNames = array_column($ac['other_instructors'], 'name');
                            $when = implode(' · ', array_map(fn($x) => ucfirst($x['day']) . ' ' . $x['start_hour'] . ':00–' . ($x['start_hour'] + $x['duration_hours']) . ':00', $ac['sessions']));
                            $searchStr = strtolower($ac['code'] . ' ' . $ac['name'] . ' ' . $ac['role'] . ' ' . $ac['type_label'] . ' ' . implode(' ', $lecCodes) . ' ' . implode(' ', $lecNames) . ' ' . implode(' ', $instCodes) . ' ' . implode(' ', $instNames));
                            ?>
                            <tr class="assigned-course-row"
                                data-code="<?= htmlspecialchars($ac['code']) ?>"
                                data-name="<?= htmlspecialchars($ac['name']) ?>"
                                data-year="<?= (int) $ac['year'] ?>"
                                data-program="<?= htmlspecialchars($ac['program']) ?>"
                                data-sessions="<?= htmlspecialchars($ac['type_label']) ?>"
                                data-search="<?= htmlspecialchars($searchStr) ?>">
                                <td><?= ViewHelpers::codeBadge($ac['code'], 'course', $ac['name']) ?></td>
                                <td>
                                    <strong><?= htmlspecialchars($ac['name']) ?></strong>
                                    <div class="course-sessions-hint" style="font-size: 11.5px; color: #64748b; margin-top: 2px;">
                                        <i class="fa-regular fa-clock"></i> <?= $when !== '' ? htmlspecialchars($when) : 'Outside the timetable' ?>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($ac['role']) ?><?php if ($ac['role'] !== $ac['type_label']): ?><span class="wk-sub"><?= htmlspecialchars($ac['type_label']) ?></span><?php endif; ?></td>
                                <td><span class="pill pill-year-<?= (int) $ac['year'] ?>">Year <?= (int) $ac['year'] ?></span></td>
                                <td><span class="pill pill-muted"><?= htmlspecialchars($ac['program']) ?></span></td>
                                <td>
                                    <div class="tag-row">
                                        <?php foreach ($ac['lecturers'] as $lec): ?>
                                            <?= ViewHelpers::codeBadge($lec['code'], 'lecturer', $lec['name']) ?>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td>
                                    <div class="tag-row">
                                        <?php if ($ac['other_instructors']): ?>
                                            <?php foreach ($ac['other_instructors'] as $o): ?>
                                                <?= ViewHelpers::codeBadge($o['code'], 'staff', $o['name']) ?>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <span style="color: #94a3b8; font-size: 13px;">—</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td style="text-align: right; font-weight: 700; color: #1a3a6b;">
                                    <?= $fmtH($ac['hours']) ?> h
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="dir-empty" id="wkCoursesEmptyMsg" style="<?= $assignedCourses ? 'display: none; ' : '' ?>padding: 24px; text-align: center; color: #64748b;"><?= $assignedCourses ? 'No assigned courses match your filter criteria.' : 'You are not on any course this semester yet.' ?></p>
            </div>
            <p class="wk-footnote"><i class="fa-regular fa-circle-question"></i> Hours are for the whole semester, worked out the department's way (e.g. a practical's weekly hours × 15, a tutorial's × 2 for preparation). Duties are counted separately.</p>
        </div>
    </div>

    <div class="wk-body" id="wk-panel-reports" hidden>
        <!-- Monthly reports (Phase 9): per course, per month, the work done.
             Drawn by js/instructor/work_reports.js from #wrData. -->
        <div class="wk-table-card">
            <div class="wk-table-header">
                <p><i class="fa-solid fa-file-lines" style="color:#1a3a6b;margin-right:6px;"></i>Monthly reports</p>
                <span class="wk-table-header-hint">
                    <?= $reportData['canEdit']
                        ? 'List the work you did each month, per course, and submit it to the course\'s lecturer.'
                        : 'Read only.' ?>
                </span>
            </div>
            <div id="wrList" class="wr-list"></div>
        </div>
        <script type="application/json" id="wrData"><?= json_encode($reportData, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    </div>
</div>

<script src="/js/instructor/workload.js"></script>
<script src="/js/instructor/work_reports.js"></script>
<script src="/js/term_picker.js"></script>
