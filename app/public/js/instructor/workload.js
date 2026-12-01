// My Workload (instructor/workload.php): tab switching and the My Assigned
// Courses filters. The Monthly reports tab is js/instructor/work_reports.js.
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
        reports: document.getElementById('wk-panel-reports'),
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

    // 3. The Monthly reports tab is js/instructor/work_reports.js.
});
