// My Workload (instructor/workload.php): tab switching, the My Assigned Courses
// filters, and the History filters (evaluation history: still a fixture,
// Part 4 owns it).
document.addEventListener('DOMContentLoaded', () => {
    // Helper: Escaping HTML
    function esc(s) {
        if (s == null) return '';
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    // 1. Tab Switching
    const tabs = document.getElementById('wkTabs');
    const panels = {
        overview: document.getElementById('wk-panel-overview'),
        assigned: document.getElementById('wk-panel-assigned'),
        history: document.getElementById('wk-panel-history'),
    };

    function showTab(name) {
        if (!panels[name]) return;
        tabs?.querySelectorAll('.wk-tab').forEach(t => t.classList.toggle('active', t.dataset.tab === name));
        Object.entries(panels).forEach(([key, panel]) => {
            if (panel) panel.hidden = key !== name;
        });
    }

    tabs?.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-tab]');
        if (btn) showTab(btn.dataset.tab);
    });

    // Check hash on load (e.g. #assigned)
    if (window.location.hash) showTab(window.location.hash.replace('#', ''));

    // 2. My Assigned Courses filters: search, program, year, type
    const assignedCoursesTbody = document.getElementById('assignedCoursesTbody');
    const courseSearch = document.getElementById('wkCourseSearch');
    const programFilter = document.getElementById('wkProgramFilter');
    const yearFilter = document.getElementById('wkYearFilter');
    const typeFilter = document.getElementById('wkSessionTypeFilter');
    const coursesEmptyMsg = document.getElementById('wkCoursesEmptyMsg');

    let currentProgram = '';
    let currentYear = '';
    let currentType = '';

    function applyAssignedCoursesFilters() {
        if (!assignedCoursesTbody) return;
        const query = courseSearch ? courseSearch.value.trim().toLowerCase() : '';
        const rows = assignedCoursesTbody.querySelectorAll('tr.assigned-course-row');
        let visibleCount = 0;

        rows.forEach(function (row) {
            const show = (!query || (row.dataset.search || '').includes(query))
                && (!currentProgram || row.dataset.program === currentProgram)
                && (!currentYear || row.dataset.year === currentYear)
                && (!currentType || row.dataset.sessions === currentType);   // data-sessions = the type label
            row.style.display = show ? '' : 'none';
            if (show) visibleCount++;
        });

        if (coursesEmptyMsg && rows.length) coursesEmptyMsg.style.display = (visibleCount === 0) ? 'block' : 'none';
    }

    courseSearch?.addEventListener('input', applyAssignedCoursesFilters);

    function setupAssignedSegment(groupEl, callback) {
        if (!groupEl) return;
        groupEl.addEventListener('click', function (e) {
            const btn = e.target.closest('.seg-btn');
            if (!btn) return;
            groupEl.querySelectorAll('.seg-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            callback(btn.dataset.value || '');
            applyAssignedCoursesFilters();
        });
    }

    setupAssignedSegment(programFilter, val => { currentProgram = val; });
    setupAssignedSegment(yearFilter, val => { currentYear = val; });

    typeFilter?.addEventListener('change', function () {
        currentType = typeFilter.value.trim();
        applyAssignedCoursesFilters();
    });

    // 3. Filter Controls for History Tab
    const historySearch = document.getElementById('wkHistorySearch');
    const historyTimeFilter = document.getElementById('wkHistoryTimeFilter');
    const historyCourseFilter = document.getElementById('wkHistoryCourseFilter');
    const historyPeriodNav = document.getElementById('wkHistoryPeriodNav');
    const historyPrevBtn = document.getElementById('wkHistoryPrevBtn');
    const historyNextBtn = document.getElementById('wkHistoryNextBtn');
    const historyPeriodLabel = document.getElementById('wkHistoryPeriodLabel');
    const historyTbody = document.getElementById('wkHistoryTbody');
    const historyEmptyMsg = document.getElementById('wkHistoryEmptyMsg');
    const historyCountDisplay = document.getElementById('wkHistoryCountDisplay');

    const WEEKS = [
        { label: '16 – 20 Feb 2026 (Week 1)', value: 'Week 1' },
        { label: '23 – 27 Feb 2026 (Week 2)', value: 'Week 2' },
        { label: '2 – 6 Mar 2026 (Week 3)', value: 'Week 3' },
        { label: '9 – 13 Mar 2026 (Week 4)', value: 'Week 4' },
        { label: '16 – 20 Mar 2026 (Week 5)', value: 'Week 5' },
        { label: '23 – 27 Mar 2026 (Week 6)', value: 'Week 6' },
        { label: '30 Mar – 3 Apr 2026 (Week 7)', value: 'Week 7' },
    ];
    let currentWeekIndex = 4; // Week 5 is default

    const MONTHS = [
        { label: 'January 2026', value: 'January' },
        { label: 'February 2026', value: 'February' },
        { label: 'March 2026', value: 'March' },
        { label: 'April 2026', value: 'April' },
        { label: 'May 2026', value: 'May' },
    ];
    let currentMonthIndex = 2; // March 2026 is default

    const SEMESTERS = [
        { label: 'Semester 1 - 2025', value: 'Semester 1 - 2025' },
        { label: 'Semester 2 - 2025', value: 'Semester 2 - 2025' },
        { label: 'Semester 1 - 2026', value: 'Semester 1 - 2026' },
        { label: 'Semester 2 - 2026', value: 'Semester 2 - 2026' },
    ];
    let currentSemIndex = 2; // Semester 1 - 2026 is default

    const YEARS = [
        { label: '2024', value: '2024' },
        { label: '2025', value: '2025' },
        { label: '2026', value: '2026' },
        { label: '2027', value: '2027' },
    ];
    let currentYearIndex = 2; // 2026 is default

    let currentHistoryTime = '';

    function updatePeriodNav() {
        if (!historyPeriodNav || !historyPeriodLabel || !historyPrevBtn || !historyNextBtn) return;
        if (currentHistoryTime === 'week') {
            historyPeriodNav.style.display = 'inline-flex';
            historyPeriodLabel.textContent = WEEKS[currentWeekIndex].label;
            historyPrevBtn.disabled = (currentWeekIndex === 0);
            historyNextBtn.disabled = (currentWeekIndex === WEEKS.length - 1);
        } else if (currentHistoryTime === 'month') {
            historyPeriodNav.style.display = 'inline-flex';
            historyPeriodLabel.textContent = MONTHS[currentMonthIndex].label;
            historyPrevBtn.disabled = (currentMonthIndex === 0);
            historyNextBtn.disabled = (currentMonthIndex === MONTHS.length - 1);
        } else if (currentHistoryTime === 'sem') {
            historyPeriodNav.style.display = 'inline-flex';
            historyPeriodLabel.textContent = SEMESTERS[currentSemIndex].label;
            historyPrevBtn.disabled = (currentSemIndex === 0);
            historyNextBtn.disabled = (currentSemIndex === SEMESTERS.length - 1);
        } else if (currentHistoryTime === 'year') {
            historyPeriodNav.style.display = 'inline-flex';
            historyPeriodLabel.textContent = YEARS[currentYearIndex].label;
            historyPrevBtn.disabled = (currentYearIndex === 0);
            historyNextBtn.disabled = (currentYearIndex === YEARS.length - 1);
        } else {
            historyPeriodNav.style.display = 'none';
        }
    }

    historyPrevBtn?.addEventListener('click', () => {
        if (currentHistoryTime === 'week' && currentWeekIndex > 0) {
            currentWeekIndex--;
            updatePeriodNav();
            applyInstructorHistoryFilters();
        } else if (currentHistoryTime === 'month' && currentMonthIndex > 0) {
            currentMonthIndex--;
            updatePeriodNav();
            applyInstructorHistoryFilters();
        } else if (currentHistoryTime === 'sem' && currentSemIndex > 0) {
            currentSemIndex--;
            updatePeriodNav();
            applyInstructorHistoryFilters();
        } else if (currentHistoryTime === 'year' && currentYearIndex > 0) {
            currentYearIndex--;
            updatePeriodNav();
            applyInstructorHistoryFilters();
        }
    });

    historyNextBtn?.addEventListener('click', () => {
        if (currentHistoryTime === 'week' && currentWeekIndex < WEEKS.length - 1) {
            currentWeekIndex++;
            updatePeriodNav();
            applyInstructorHistoryFilters();
        } else if (currentHistoryTime === 'month' && currentMonthIndex < MONTHS.length - 1) {
            currentMonthIndex++;
            updatePeriodNav();
            applyInstructorHistoryFilters();
        } else if (currentHistoryTime === 'sem' && currentSemIndex < SEMESTERS.length - 1) {
            currentSemIndex++;
            updatePeriodNav();
            applyInstructorHistoryFilters();
        } else if (currentHistoryTime === 'year' && currentYearIndex < YEARS.length - 1) {
            currentYearIndex++;
            updatePeriodNav();
            applyInstructorHistoryFilters();
        }
    });

    function applyInstructorHistoryFilters() {
        if (!historyTbody) return;
        const query = historySearch ? historySearch.value.trim().toLowerCase() : '';
        const courseVal = historyCourseFilter ? historyCourseFilter.value.trim() : '';
        const rows = historyTbody.querySelectorAll('tr.wk-history-row');
        let visibleCount = 0;

        rows.forEach(function (row) {
            const searchKey = (row.dataset.search || '').toLowerCase();
            const rowCourse = row.dataset.course || '';
            const isOther = (row.dataset.isOther === '1');
            const rowWeek = row.dataset.week || '';
            const rowMonth = row.dataset.month || '';
            const rowSem = row.dataset.sem || '';
            const rowYear = row.dataset.year || '';

            const matchQuery = !query || searchKey.includes(query);

            let matchCourse = true;
            if (courseVal === 'other') {
                matchCourse = isOther;
            } else if (courseVal) {
                matchCourse = (rowCourse === courseVal);
            }

            let matchTime = true;
            if (currentHistoryTime === 'week') {
                const targetWeek = WEEKS[currentWeekIndex].value;
                matchTime = rowWeek.toLowerCase().includes(targetWeek.toLowerCase());
            } else if (currentHistoryTime === 'month') {
                const targetMonth = MONTHS[currentMonthIndex].value;
                matchTime = rowMonth.toLowerCase().includes(targetMonth.toLowerCase());
            } else if (currentHistoryTime === 'sem') {
                const targetSem = SEMESTERS[currentSemIndex].value;
                matchTime = rowSem.toLowerCase().includes(targetSem.toLowerCase());
            } else if (currentHistoryTime === 'year') {
                const targetYear = YEARS[currentYearIndex].value;
                matchTime = rowYear.includes(targetYear);
            }

            const show = matchQuery && matchCourse && matchTime;
            row.style.display = show ? '' : 'none';
            if (show) visibleCount++;
        });

        if (historyEmptyMsg) historyEmptyMsg.style.display = (visibleCount === 0) ? 'block' : 'none';
        if (historyCountDisplay) {
            historyCountDisplay.textContent = `${visibleCount} evaluation record${visibleCount === 1 ? '' : 's'}`;
        }
    }

    if (historySearch) historySearch.addEventListener('input', applyInstructorHistoryFilters);
    if (historyCourseFilter) historyCourseFilter.addEventListener('change', applyInstructorHistoryFilters);

    if (historyTimeFilter) {
        historyTimeFilter.addEventListener('click', function (e) {
            const btn = e.target.closest('.seg-btn');
            if (!btn) return;
            historyTimeFilter.querySelectorAll('.seg-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            currentHistoryTime = btn.dataset.value || '';
            updatePeriodNav();
            applyInstructorHistoryFilters();
        });
    }

});
