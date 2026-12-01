<?php

// instructor/my_courses.php — My Courses, for lecturers (Phase 9: from the
// database; instructor\CoursesController).
//   Courses          the courses they teach this term and the instructors on each
//   Monthly reports  their instructors' submitted reports: per month, tick the
//                    items you acknowledge, write one comment, save
//                    (js/instructor/courses.js, from #wrData)
//
// $term, $terms     the term shown, the open terms (current + archived in their grace period)
// $courses          their courses: code, name, year, program, lecturers, instructors [{code, name}]
// $reportData       the same courses + WorkReportModel::forLecturer() + months

use app\core\ViewHelpers;

$toEvaluate = count(array_filter($reportData['reports'], fn($r) => $r['status'] === 'submitted'));
?>

<div class="courses-hub-container">
    <?php if (count($terms) > 1): ?>
        <form class="wr-term-pick" method="get" action="/courses">
            <label for="wrTermSelect">Semester</label>
            <select id="wrTermSelect" name="term" class="session-dropdown" onchange="this.form.submit()">
                <?php foreach ($terms as $t): ?>
                    <option value="<?= htmlspecialchars($t['id']) ?>"<?= $term && $t['id'] === $term['id'] ? ' selected' : '' ?>>
                        <?= htmlspecialchars($t['label']) ?><?= $t['status'] === 'archived' ? ' (evaluation until ' . htmlspecialchars((new DateTimeImmutable($t['term_end']))->format('j M')) . ')' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    <?php endif; ?>

    <div class="courses-tabs" id="coursesTabs" role="tablist">
        <button type="button" class="course-tab active" data-tab="courses" role="tab" aria-selected="true" id="tab-courses">
            <i class="fa-solid fa-book"></i> Courses
            <span class="course-tab-badge"><?= count($courses) ?></span>
        </button>
        <button type="button" class="course-tab" data-tab="reports" role="tab" aria-selected="false" id="tab-reports">
            <i class="fa-solid fa-file-lines"></i> Monthly reports
            <?php if ($toEvaluate): ?><span class="course-tab-badge" title="Submitted, not evaluated yet"><?= $toEvaluate ?></span><?php endif; ?>
        </button>
    </div>

    <!-- Courses -->
    <div class="courses-panel active" id="courses-panel-courses" role="tabpanel" aria-labelledby="tab-courses">
        <div class="dir-card">
            <?php if ($term === null): ?>
                <p class="dir-empty">No semester is published.</p>
            <?php elseif (!$courses): ?>
                <p class="dir-empty">You are not a lecturer of any course in <?= htmlspecialchars($term['label']) ?>.</p>
            <?php else: ?>
                <div class="dir-scroll">
                    <table class="dir-table" id="assignedCoursesTable">
                        <thead>
                            <tr>
                                <th style="width: 130px;">Course</th>
                                <th style="min-width: 220px;">Name</th>
                                <th style="width: 90px;">Year</th>
                                <th style="width: 90px;">Program</th>
                                <th style="min-width: 160px;">Lecturers</th>
                                <th style="min-width: 200px;">Instructors</th>
                                <th style="width: 150px; text-align: right;">Reports</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courses as $c):
                                $waiting = count(array_filter($reportData['reports'], fn($r) => $r['course_code'] === $c['code'] && $r['status'] === 'submitted')); ?>
                                <tr class="course-row" data-code="<?= htmlspecialchars($c['code']) ?>">
                                    <td><?= ViewHelpers::codeBadge($c['code'], 'course', $c['name']) ?></td>
                                    <td><strong><?= htmlspecialchars($c['name']) ?></strong></td>
                                    <td><span class="pill pill-year-<?= (int) $c['year'] ?>">Year <?= (int) $c['year'] ?></span></td>
                                    <td><span class="pill pill-muted"><?= htmlspecialchars($c['program']) ?></span></td>
                                    <td>
                                        <div class="tag-row">
                                            <?php foreach ($c['lecturers'] as $code): ?><?= ViewHelpers::codeBadge($code, 'lecturer') ?><?php endforeach; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="tag-row">
                                            <?php foreach ($c['instructors'] as $i): ?><?= ViewHelpers::codeBadge($i['code'], 'staff', $i['name']) ?><?php endforeach; ?>
                                            <?php if (!$c['instructors']): ?><span class="wk-dash">None yet</span><?php endif; ?>
                                        </div>
                                    </td>
                                    <td style="text-align: right;">
                                        <button type="button" class="btn-secondary" data-show-reports="<?= htmlspecialchars($c['code']) ?>">
                                            <?= $waiting ? $waiting . ' to evaluate' : 'Reports' ?>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Monthly reports -->
    <div class="courses-panel" id="courses-panel-reports" role="tabpanel" aria-labelledby="tab-reports" hidden>
        <div class="dir-controls" style="margin-bottom: 12px;">
            <label class="session-filter-label" for="wrMonth">Month</label>
            <select id="wrMonth" class="session-dropdown">
                <option value="">All months</option>
                <?php foreach ($reportData['months'] as $m): ?>
                    <option value="<?= htmlspecialchars($m['value']) ?>"><?= htmlspecialchars($m['label']) ?></option>
                <?php endforeach; ?>
            </select>
            <label class="session-filter-label" for="wrCourse">Course</label>
            <select id="wrCourse" class="session-dropdown">
                <option value="">All courses</option>
                <?php foreach ($courses as $c): ?>
                    <option value="<?= htmlspecialchars($c['code']) ?>"><?= htmlspecialchars($c['code'] . ' — ' . $c['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="seg" id="wrStatus" role="group" aria-label="Status">
                <button type="button" class="seg-btn active" data-status="submitted">To evaluate</button>
                <button type="button" class="seg-btn" data-status="evaluated">Evaluated</button>
                <button type="button" class="seg-btn" data-status="">All</button>
            </div>
        </div>
        <div class="dir-card">
            <div id="wrList" class="wr-list"></div>
        </div>
    </div>
</div>

<script type="application/json" id="wrData"><?= json_encode($reportData, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="/js/instructor/courses.js"></script>
