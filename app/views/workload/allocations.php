<?php
// workload/allocations.php: the Allocations tab: By course / By staff, the assign and load drawers, Suggest allocation.
// Part of workload_distribution.php (split out on 2026-11-29, unchanged);
// it uses that view's variables ($canEdit, $panel(), $schedulerData, ...).
// (PHP's `use` lines are per file, so this one imports what it needs itself.)
use app\models\WorkloadRules;
?>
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
                            <?php foreach (WorkloadRules::SUPPORT_TYPES as $key => $label): ?>
                                <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                            <option value="none"><?= htmlspecialchars(WorkloadRules::NOT_SET) ?></option>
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
