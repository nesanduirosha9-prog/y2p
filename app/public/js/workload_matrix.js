// workload_matrix.js — the Workload → Courses tab (/workload/distribution).
//
// Renders everything from the #wmData payload that
// WorkloadController::distribution() emits (CourseWorkloadModel's rows).
//
// It follows the department's workload spreadsheet, one view per sheet,
// on two tabs of the Workload page:
//   Allocations tab
//     By course     the "Workload" sheet: each course's type (P/T/AM) and who
//                   instructs it, with the hours each of them gets
//     By staff      the "Workload Allocation" sheet: per person, hours and
//                   count per type, total hours and total tasks
//   Course hours tab (set up once a semester, so its own, last, tab)
//                   the "Course Workload" sheet: lecture and coursework hours
//                   a week, students, the TAL/TI lecturer, the semester figures
// Each tab has its own search and filters (state / hoursState).
// Hours are per person for the whole SEMESTER. The server works them out
// (CourseWorkloadModel::hoursFor() / talHours()) and sends them in each row
// (c.hours, c.tal_hours); this file only adds them up. The one exception is
// the Course hours editor's live preview (previewFigures()), which repeats
// the formulas so the Coordinator sees the result while typing; what is saved
// always comes back from the server.
//
// What it does beyond the spreadsheet:
//   - a staff-load drawer that recomputes the moment you assign or unassign,
//     so the consequence of an allocation is visible while you make it;
//   - assignment from a list sorted lightest-load-first, so the fair choice is
//     the default choice rather than something you work out by eye;
//   - "needs attention" derived from the data (under-staffed, no type,
//     inactive staff still allocated) instead of hand-coloured red cells.
//
// Saving: every change goes through assign() / unassign() / move() /
// setTarget() / setType() / saveHours(), which send it to
// coordinator/AllocationsController with fetch() and change the page's copy
// of the data only AFTER the server says yes. The browser still checks
// blockReason() first, for instant feedback, but the server re-checks
// everything and its answer (and its message, on a refusal) is what counts.
// Taking someone off a course, Apply all, and changing the type of a course
// people are on ask "Are you sure?" first (ttConfirm(), js/confirm.js).
// The server tells the people affected once a change is saved.
// One row per course of the semester, so a row's id is simply its course code.
//
// "Suggest allocation" (suggestPlan()) first proposes people for every course
// below its target, then moves that even out the load. It is advice worked out
// here in the browser; each Apply is a normal assign/move, re-checked by the
// server. Courses with no type are left out: their hours are not known yet.
(function () {
    const root = document.getElementById('wmPage');
    const dataEl = document.getElementById('wmData');
    if (!root || !dataEl) return;

    const DATA = JSON.parse(dataEl.textContent);
    const canEdit = DATA.canEdit === true;

    // Course rows are changed in place by the mutations below. _id is the
    // course code, the same value the endpoints take.
    const courses = DATA.courses.map(c => Object.assign({ _id: c.code }, c));
    const staffByCode = {};
    DATA.staff.forEach(s => { staffByCode[s.code] = s; });

    const TYPES = DATA.supportTypes;          // 'practicals' => 'Practicals', … (the P/T/AM list)
    const LOAD_COLUMNS = DATA.loadColumns;    // 'lectures' => 'Lectures', 'practicals' => …
    const NOT_SET = DATA.notSet;              // "Not set"
    const F = DATA.formula;                   // the numbers in the hour formulas (preview only)
    const DEFAULT_TARGET = DATA.defaultTarget;

    // Load thresholds, in semester hours. Derived from the median so the bands
    // stay meaningful whatever the department's size.
    const BAND = { light: 0.6, heavy: 1.25, overload: 1.5 };

    const BAND_LABEL = { over: 'Overloaded', heavy: 'Heavy', ok: 'Balanced', under: 'Under-used' };

    const state = { view: 'course', search: '', year: 'all', program: 'all', type: 'all', staff: null };
    // The Course hours tab's own filters.
    const hoursState = { search: '', year: 'all', program: 'all', type: 'all' };

    // ---------------------------------------------------------------- helpers
    const el = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, m => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]
    ));
    const typeLabel = k => (k ? TYPES[k] || k : NOT_SET);
    // 52.5 -> "52.5h", 45 -> "45h": one decimal at most, like the server.
    const hrs = n => (Math.round((Number(n) || 0) * 10) / 10) + 'h';
    const yearLabel = y => ({ 1: '1st', 2: '2nd', 3: '3rd', 4: '4th' }[y] || y) + ' year';

    // fetch() wrapper, copied from js/lecture_halls.js. Always JSON:
    // Request::getBody() only parses PUT/DELETE bodies when they are JSON.
    // Resolves to the server's reply; rejects with the server's own message on
    // any failure. If the reply is not JSON at all (a PHP error page), the
    // .catch() turns it into {} so the generic message is shown instead.
    function sendJson(method, url, body) {
        return fetch(url, {
            method: method,
            headers: { 'Content-Type': 'application/json' },
            body: body ? JSON.stringify(body) : undefined,
        })
            .then(res => res.json().catch(() => ({})).then(data => ({ ok: res.ok, data: data })))
            .then(result => {
                if (!result.ok || !result.data.success) {
                    throw new Error(result.data.message || 'Something went wrong. Please try again.');
                }
                return result.data;
            });
    }

    // Requests still waiting for an answer, as "COURSE|code". A second click on
    // the same thing is ignored until the first one is answered, so a double
    // click sends one request, not two.
    const pending = new Set();

    /**
     * Every staff member's load from the current allocations: the "Workload
     * Allocation" sheet's rows. The same sums as CourseWorkloadModel::
     * staffLoad(), over the hours the server put in each row:
     *   courses  total tasks (courses they instruct + courses they lecture as TAL)
     *   hours    total semester hours
     *   by_type  {lectures: {hours, count}, practicals: {…}, …, not_set: {…}}
     */
    function computeLoad() {
        const load = {};
        DATA.staff.forEach(s => {
            const byType = {};
            Object.keys(LOAD_COLUMNS).concat('not_set').forEach(k => { byType[k] = { hours: 0, count: 0 }; });
            load[s.code] = { code: s.code, name: s.name, active: s.active, paused: s.paused, courses: 0, hours: 0, by_type: byType };
        });

        // One task for `code`, worth `hours`, under `column`.
        const add = (code, column, hours) => {
            const l = load[code];
            if (!l) return;                     // not on the roster (e.g. a senior)
            l.courses++;
            l.hours += hours;
            l.by_type[column].count++;
            l.by_type[column].hours += hours;
        };
        courses.forEach(c => {
            c.instructors.forEach(code => add(code, c.type || 'not_set', Number(c.hours) || 0));
            if (c.tal) add(c.tal, 'lectures', Number(c.tal_hours) || 0);
        });

        // Adding decimals can leave 52.00000001; round once, like the server.
        Object.values(load).forEach(l => { l.hours = Math.round(l.hours * 10) / 10; });
        return load;
    }

    function median(nums) {
        if (!nums.length) return 0;
        const s = [...nums].sort((a, b) => a - b);
        const m = Math.floor(s.length / 2);
        return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2;
    }

    /** Which band a person's hours fall into, relative to the department median. */
    function bandFor(hours, med) {
        if (med === 0) return 'ok';
        if (hours >= med * BAND.overload) return 'over';
        if (hours >= med * BAND.heavy) return 'heavy';
        if (hours <= med * BAND.light) return 'under';
        return 'ok';
    }

    /** Median semester hours across active staff — the reference the bands are cut from. */
    function medianLoad(load) {
        return median(Object.values(load).filter(l => l.active).map(l => l.hours));
    }

    /**
     * Why this person may not take this course, or '' if they may. The one
     * rule behind both the drawer's disabled buttons and assign()'s guard, so
     * the two cannot disagree. The same order as CourseWorkloadModel::
     * blockReason(). Advisory only — the server re-checks.
     */
    function blockReason(l, c, med) {
        if (!c.type) return 'Choose the course’s type first';
        if (!l.active) return 'Inactive';
        if (l.paused) return 'Temporarily paused';
        if (med && l.hours + (Number(c.hours) || 0) >= med * BAND.overload) return 'Would be overloaded';
        return '';
    }

    /** Problems with one course row, as human sentences. */
    function issuesFor(c) {
        const out = [];
        if (c.instructors.length < c.target) {
            out.push('Needs ' + (c.target - c.instructors.length) + ' more (' + c.instructors.length + ' of ' + c.target + ')');
        }
        if (!c.type) {
            out.push('Type not set');
        } else if (c.type === 'assignment_marking' && c.students === null) {
            out.push('Number of students not entered');
        }
        c.instructors.forEach(code => {
            const s = staffByCode[code];
            if (!s) { out.push(code + ' is not on the roster'); return; }
            if (!s.active) out.push(s.name + ' is inactive');
            else if (s.paused) out.push(s.name + ' is temporarily paused');
        });
        const seen = new Set();
        c.instructors.forEach(code => {
            if (seen.has(code)) out.push(code + ' is listed twice');
            seen.add(code);
        });
        return out;
    }

    // ------------------------------------------------------------- filtering
    /** The courses that pass filter set `f` (state, or hoursState for the Course hours tab). */
    function visibleCourses(f = state) {
        const q = f.search.trim().toLowerCase();
        return courses.filter(c => {
            if (f.year !== 'all' && String(c.year) !== f.year) return false;
            if (f.program !== 'all' && c.program !== f.program) return false;
            if (f.type === 'none' && c.type) return false;
            if (f.type !== 'all' && f.type !== 'none' && c.type !== f.type) return false;
            if (f.staff && !c.instructors.includes(f.staff)) return false;
            if (q) {
                const hay = (c.code + ' ' + c.name + ' ' + c.lecturers.join(' ') + ' ' + c.lecturer_name + ' ' +
                    c.program + ' ' + typeLabel(c.type) + ' ' + c.instructors.join(' ') + ' ' + c.tal).toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });
    }

    // ------------------------------------------------------------- rendering
    /**
     * One staff member as a drawer row — shared by the assign drawer and the
     * load drawer. `opts.tag` is 'button' when the whole row is the action.
     */
    function staffRow(l, med, opts) {
        const band = bandFor(l.hours, med);
        const tag = opts.tag || 'div';
        const type = tag === 'button' ? ' type="button"' : '';
        return `
            <${tag}${type} class="wm-cand ${opts.classes || ''}" ${opts.attrs || ''}>
                ${codeBadge(l.code, 'staff')}
                <span class="wm-cand-id">
                    <span class="wm-cand-name">${esc(l.name)}</span>
                    <span class="wm-cand-meta">${l.courses} task${l.courses === 1 ? '' : 's'} · ${hrs(l.hours)}/sem${opts.reason ? ' · <b>' + esc(opts.reason) + '</b>' : ''}</span>
                </span>
                <span class="wm-cand-band band-${band}" title="${esc(BAND_LABEL[band])}"></span>
                ${opts.action || ''}
            </${tag}>`;
    }

    /** The toolbar trigger: "Staff load", or the member the table is filtered to. */
    function renderStaffFilter() {
        const s = state.staff ? staffByCode[state.staff] : null;
        el('wmStaffBtnLabel').innerHTML = state.staff
            ? codeBadge(state.staff, 'staff') + (s ? ' ' + esc(s.name) : '')
            : 'Staff load';
        el('wmStaffBtn').classList.toggle('is-filtered', !!state.staff);
        el('wmStaffClear').hidden = !state.staff;
    }

    let loadBand = 'all';

    function renderLoadDrawer() {
        const load = computeLoad();
        const med = medianLoad(load);
        const q = el('wmLoadSearch').value.trim().toLowerCase();
        const all = Object.values(load);

        el('wmLoadSub').textContent = all.length + ' staff · median ' + hrs(med) + ' a semester';

        const rows = all
            .filter(l => loadBand === 'all' || bandFor(l.hours, med) === loadBand)
            .filter(l => !q || (l.code + ' ' + l.name).toLowerCase().includes(q))
            .sort((a, b) => b.hours - a.hours || a.code.localeCompare(b.code));

        el('wmLoadBody').innerHTML = rows.map(l => {
            const selected = state.staff === l.code;
            return staffRow(l, med, {
                tag: 'button',
                classes: 'wm-cand-pick' + (selected ? ' is-selected' : '') + (!l.active ? ' is-blocked' : ''),
                attrs: `data-pick-staff="${esc(l.code)}" aria-pressed="${selected}"`,
                reason: !l.active ? 'Inactive' : l.paused ? 'Paused' : '',
                action: selected ? '<i class="fa-solid fa-check wm-cand-tick"></i>' : '',
            });
        }).join('') || '<p class="dir-empty">No staff match.</p>';
    }

    /** A number cell: muted, with a tooltip, when the value is the timetable's default. */
    function numCell(value, isDefault, unit) {
        const text = value === null || value === undefined ? '—' : esc(value) + (unit || '');
        return isDefault
            ? `<td class="wm-num wm-default" title="From the timetable">${text}</td>`
            : `<td class="wm-num">${text}</td>`;
    }

    /** All of a course's lecturers in charge, as badges ("HND/NNE" in the sheet). */
    function lecturerBadges(c) {
        if (!c.lecturers.length) return '<span class="wm-none">—</span>';
        return c.lecturers.map(code => codeBadge(code, 'lecturer', { title: code === c.lecturer ? c.lecturer_name : code })).join(' ');
    }

    /**
     * The Type cell. The Coordinator gets a dropdown that saves on change;
     * its first option is "use the timetable" (sends null). The In-Charge
     * gets the label.
     */
    function typeCell(c) {
        if (!canEdit) {
            return `<span class="wm-duty-type">${esc(typeLabel(c.type))}</span>` +
                (c.type_is_default ? '<span class="wm-hours-note">from timetable</span>' : '');
        }
        const first = c.type_is_default
            ? `${typeLabel(c.type)} (timetable)`
            : 'Use timetable';
        const options = Object.keys(TYPES).map(k =>
            `<option value="${esc(k)}"${!c.type_is_default && c.type === k ? ' selected' : ''}>${esc(TYPES[k])}</option>`).join('');
        return `
            <select class="wm-type-select${c.type ? '' : ' is-unset'}" data-type-course="${esc(c._id)}" aria-label="Type of ${esc(c.code)}">
                <option value=""${c.type_is_default ? ' selected' : ''}>${esc(first)}</option>
                ${options}
            </select>`;
    }

    /** View 1, the "Workload" sheet: type and instructors per course. */
    function renderCourseView(list, load, med) {
        el('wmThead').innerHTML = `
            <tr>
                <th style="width:120px;">Course</th>
                <th style="min-width:190px;">Title</th>
                <th style="width:110px;">Scope</th>
                <th style="width:130px;">Lecturer in-charge</th>
                <th style="width:220px;">Type</th>
                <th style="min-width:280px;">Assigned staff</th>
                <th style="width:100px;" class="wm-num">Hours each</th>
                <th style="width:100px;text-align:right;">Status</th>
            </tr>`;

        el('wmTbody').innerHTML = list.map(c => {
            const issues = issuesFor(c);
            const short = c.instructors.length < c.target;
            const chips = c.instructors.map(code => {
                const s = staffByCode[code];
                const l = load[code];
                const note = c.notes && c.notes[code] ? c.notes[code] : '';
                // One colour for every staff code. Notes and problems live in
                // the tooltip, and a problem also turns the row's status to
                // "Check" (issuesFor), so the chip itself stays plain.
                const why = !s ? 'not on the roster' : !s.active ? 'inactive' : s.paused ? 'temporarily paused' : '';
                return codeBadge(code, 'staff', {
                    title: (s ? s.name : code) + (l ? ' — ' + hrs(l.hours) + ' this semester' : '') + (note ? ' · ' + note : '') + (why ? ' · ' + why : ''),
                    inner: (canEdit ? `<button type="button" class="wm-chip-x" data-remove="${esc(c._id)}|${esc(code)}" title="Remove ${esc(code)}" aria-label="Remove ${esc(code)}">&times;</button>` : ''),
                });
            }).join('');

            return `
                <tr class="wm-data-row ${issues.length ? 'has-issue' : ''}" data-course="${esc(c._id)}">
                    <td>${codeBadge(c.code, 'course', { title: c.name })}</td>
                    <td><strong class="wm-course-title">${esc(c.name)}</strong></td>
                    <td>
                        <div class="wm-scope-badge">
                            <span class="wm-prog-pill wm-prog-${esc(String(c.program).toLowerCase())}">${esc(c.program)}</span>
                            <span class="wm-year-pill">${esc(yearLabel(c.year))}</span>
                        </div>
                    </td>
                    <td>${lecturerBadges(c)}</td>
                    <td>${typeCell(c)}</td>
                    <td>
                        <div class="wm-instructors-list">
                            ${chips || '<span class="wm-none">None assigned</span>'}
                            ${canEdit ? `<button type="button" class="wm-add-chip" data-add="${esc(c._id)}" title="Assign staff to ${esc(c.code)}"><i class="fa-solid fa-plus"></i></button>` : ''}
                        </div>
                    </td>
                    <td class="wm-num">${c.type ? `<strong>${hrs(c.hours)}</strong>` : '<span class="wm-none">—</span>'}</td>
                    <td style="text-align:right;">
                        ${issues.length
                            ? `<span class="pill pill-danger" title="${esc(issues.join(' · '))}">${short ? esc(c.instructors.length + '/' + c.target) : 'Check'}</span>`
                            : `<span class="pill pill-active">${esc(c.instructors.length + '/' + c.target)}</span>`}
                    </td>
                </tr>`;
        }).join('');
    }

    /**
     * The Course hours tab, the "Course Workload" sheet: the figures each
     * course's hours come from. Its own table, filters and count line.
     */
    function renderHoursTab() {
        const list = visibleCourses(hoursState);
        el('wmHoursThead').innerHTML = `
            <tr>
                <th style="width:120px;">Course</th>
                <th style="width:130px;">Lecturer in-charge</th>
                <th style="width:150px;">Type</th>
                <th class="wm-num" title="Lecture hours a week">Lecture h/wk</th>
                <th class="wm-num" title="Lecture hours in the semester (15 weeks)">Lecture h/sem</th>
                <th class="wm-num" title="Coursework hours a week (labs, practicals, tutorials)">Coursework h/wk</th>
                <th class="wm-num" title="Coursework hours in the semester (15 weeks)">Coursework h/sem</th>
                <th class="wm-num">Students</th>
                <th class="wm-num" title="Assignment marking hours in the semester: 2 per 30 students">Marking h/sem</th>
                <th style="width:120px;">TAL/TI (share)</th>
                <th class="wm-num" title="The TAL/TI lecturer's semester hours: lecture + 2 h preparation, times their share">TAL h/sem</th>
            </tr>`;

        // The pencil sits next to the course code, in the first column, which
        // stays in view while this wide table scrolls sideways.
        el('wmHoursTbody').innerHTML = list.map(c => `
            <tr class="wm-data-row" data-course="${esc(c._id)}">
                <td>
                    <span class="wm-course-edit">
                        ${codeBadge(c.code, 'course', { title: c.name })}
                        ${canEdit ? `<button type="button" class="wm-edit-btn" data-hours="${esc(c._id)}" title="Edit ${esc(c.code)}'s hours" aria-label="Edit ${esc(c.code)}'s hours"><i class="fa-solid fa-pen"></i></button>` : ''}
                    </span>
                </td>
                <td>${lecturerBadges(c)}</td>
                <td>
                    <span class="wm-duty-type">${esc(typeLabel(c.type))}</span>
                    ${c.type ? `<span class="wm-hours-note">${hrs(c.hours)} each</span>` : ''}
                </td>
                ${numCell(c.lecture_hours, c.lecture_hours_is_default)}
                <td class="wm-num">${esc(c.lecture_sem)}</td>
                ${numCell(c.coursework_hours, c.coursework_hours_is_default)}
                <td class="wm-num">${esc(c.coursework_sem)}</td>
                ${c.students === null
                    ? '<td class="wm-num wm-default" title="Not entered">—</td>'
                    : `<td class="wm-num">${esc(c.students)}</td>`}
                <td class="wm-num">${esc(c.marking_sem)}</td>
                <td>${c.tal
                    ? codeBadge(c.tal, 'staff', { title: c.tal_name }) + ` <span class="wm-hours-note">${esc(c.tal_share)}</span>`
                    : '<span class="wm-none">—</span>'}</td>
                <td class="wm-num">${c.tal ? hrs(c.tal_hours) : '<span class="wm-none">—</span>'}</td>
            </tr>`).join('');

        el('wmHoursEmpty').hidden = list.length > 0;
        // "Copy all from last time" (Coordinator, current term): only when
        // some course ran before with something set (copy_from, Phase 8).
        if (el('wmCopyAll')) el('wmCopyAll').hidden = !courses.some(c => c.copy_from);
        const filtered = hoursState.search || hoursState.year !== 'all' || hoursState.program !== 'all' || hoursState.type !== 'all';
        el('wmHoursClear').hidden = !filtered;
        el('wmHoursCount').textContent = filtered
            ? `Showing ${list.length} of ${courses.length} courses`
            : `${courses.length} courses`;
    }

    /** View 3, the "Workload Allocation" sheet: one row per person. */
    function renderStaffView(list, load, med) {
        // Invert the visible courses into one row per staff member: the
        // courses they instruct, plus the ones they lecture as TAL.
        const byStaff = {};
        Object.values(load).forEach(l => { byStaff[l.code] = { load: l, rows: [], tal: [] }; });
        list.forEach(c => {
            c.instructors.forEach(code => {
                if (byStaff[code]) byStaff[code].rows.push(c);
            });
            if (c.tal && byStaff[c.tal]) byStaff[c.tal].tal.push(c);
        });

        const q = state.search.trim().toLowerCase();
        const rows = Object.values(byStaff)
            .filter(x => x.rows.length + x.tal.length > 0 || (!q && state.staff === null))
            .filter(x => !state.staff || x.load.code === state.staff)
            .sort((a, b) => b.load.hours - a.load.hours || a.load.code.localeCompare(b.load.code));

        const columns = Object.keys(LOAD_COLUMNS);
        el('wmThead').innerHTML = `
            <tr>
                <th style="width:190px;">Staff member</th>
                ${columns.map(k => `<th class="wm-num" title="Hours a semester (number of courses)">${esc(LOAD_COLUMNS[k])}</th>`).join('')}
                <th class="wm-num">Total</th>
                <th class="wm-num">Tasks</th>
                <th style="width:110px;">Status</th>
                <th style="min-width:260px;">Allocated to</th>
            </tr>`;

        el('wmTbody').innerHTML = rows.map(x => {
            const l = x.load;
            const band = bandFor(l.hours, med);
            const status = !l.active ? '<span class="pill pill-danger">Inactive</span>'
                : l.paused ? '<span class="pill pill-warn">Paused</span>'
                : band === 'over' ? '<span class="pill pill-danger">Overloaded</span>'
                : band === 'heavy' ? '<span class="pill pill-warn">Heavy</span>'
                : band === 'under' ? '<span class="pill pill-muted">Under-used</span>'
                : '<span class="pill pill-active">Balanced</span>';

            // "90 (3)" per column, or a dash when they have none of that type.
            const cells = columns.map(k => {
                const t = l.by_type[k];
                return t.count
                    ? `<td class="wm-num">${esc(Math.round(t.hours * 10) / 10)} <span class="wm-count">(${t.count})</span></td>`
                    : '<td class="wm-num"><span class="wm-none">—</span></td>';
            }).join('');
            const notSet = l.by_type.not_set.count;

            const chips = x.rows.map(c => codeBadge(c.code, 'course', {
                title: c.name + ' — ' + typeLabel(c.type) + ', ' + hrs(c.hours),
                inner: canEdit ? `<button type="button" class="wm-chip-x" data-remove="${esc(c._id)}|${esc(l.code)}" title="Remove from ${esc(c.code)}" aria-label="Remove from ${esc(c.code)}">&times;</button>` : '',
            })).concat(x.tal.map(c => codeBadge(c.code, 'course', {
                title: c.name + ' — TAL/TI lecturer, ' + hrs(c.tal_hours) + ' (change it under Course hours)',
            }))).join('');

            return `
                <tr class="wm-data-row">
                    <td>
                        <div class="wm-staff-identity">
                            ${codeBadge(l.code, 'staff')}
                            <span class="wm-staff-name">${esc(l.name)}</span>
                        </div>
                    </td>
                    ${cells}
                    <td class="wm-num"><strong class="wm-staff-load band-${band}">${hrs(l.hours)}</strong></td>
                    <td class="wm-num"${notSet ? ` title="${notSet} on a course with no type yet"` : ''}>${l.courses}</td>
                    <td>${status}</td>
                    <td>
                        <div class="wm-instructors-list">
                            ${chips || '<span class="wm-none">No allocations</span>'}
                        </div>
                    </td>
                </tr>`;
        }).join('');

        return rows.length;
    }

    function render() {
        const load = computeLoad();
        const med = medianLoad(load);
        const list = visibleCourses();

        renderStaffFilter();
        if (openDrawerId === 'wmLoadDrawer') renderLoadDrawer();

        let count, total, noun;
        if (state.view === 'staff') {
            count = renderStaffView(list, load, med);
            total = Object.keys(load).length;
            noun = 'staff';
        } else {
            renderCourseView(list, load, med);
            count = list.length;
            total = courses.length;
            noun = 'courses';
        }

        el('wmEmpty').hidden = count > 0;
        const filtered = state.search || state.year !== 'all' || state.program !== 'all' ||
            state.type !== 'all' || state.staff;
        el('wmClearFilters').hidden = !filtered;
        el('wmResultCount').textContent = filtered
            ? `Showing ${count} of ${total} ${noun}`
            : `${total} ${noun}`;

        if (state.staff) {
            el('wmResultCount').textContent += ' · filtered to ' + state.staff;
        }

        // The Course hours tab shows the same rows, so it is redrawn too.
        renderHoursTab();
    }

    // ------------------------------------------------------------- mutations
    // Everything that changes the matrix goes through these functions, so
    // there is exactly one place for each request and its failure handling.
    // Each one:
    //   1. checks in the browser first (instant feedback, no request wasted),
    //   2. sends the change and waits,
    //   3. only on success changes `courses`, tells History, redraws, toasts;
    //      on a refusal shows the server's message and changes nothing.
    // Each returns a Promise, so a caller that must redraw afterwards (the
    // assign drawer) can wait with .then().
    function assign(courseId, code) {
        const c = courses.find(x => x._id === courseId);
        if (!c || c.instructors.includes(code)) return Promise.resolve(false);
        const load = computeLoad();
        if (!load[code]) return Promise.resolve(false);
        const why = blockReason(load[code], c, medianLoad(load));
        if (why) {
            toast(code + ' can’t be assigned to ' + c.code + ': ' + why.toLowerCase(), 'warning');
            return Promise.resolve(false);
        }
        const key = courseId + '|' + code;
        if (pending.has(key)) return Promise.resolve(false);
        pending.add(key);

        return sendJson('POST', '/workload/allocations', { course_code: c.code, staff_code: code })
            .then(() => {
                c.instructors.push(code);
                announce(c, code, 'added');
                render();
                toast(code + ' assigned to ' + c.code);
                return true;
            })
            .catch(err => { toast(err.message, 'warning'); return false; })
            .finally(() => pending.delete(key));
    }

    function unassign(courseId, code) {
        const c = courses.find(x => x._id === courseId);
        if (!c || !c.instructors.includes(code)) return Promise.resolve();
        const key = courseId + '|' + code;
        if (pending.has(key)) return Promise.resolve();
        pending.add(key);

        const url = '/workload/allocations/' + encodeURIComponent(c.code) + '/' + encodeURIComponent(code);
        return sendJson('DELETE', url)
            .then(() => {
                c.instructors = c.instructors.filter(x => x !== code);
                announce(c, code, 'removed');
                render();
                toast(code + ' removed from ' + c.code);
            })
            .catch(err => toast(err.message, 'warning'))
            .finally(() => pending.delete(key));
    }

    /**
     * An "Even out" suggestion's Apply: `from` hands their place on this course to
     * `to`. One request, so the server does both halves in one transaction
     * and the row is never left half-moved. Resolves true if it was saved.
     */
    function move(courseId, from, to) {
        const c = courses.find(x => x._id === courseId);
        if (!c || !c.instructors.includes(from) || c.instructors.includes(to)) return Promise.resolve(false);
        const key = courseId + '|' + from + '>' + to;
        if (pending.has(key)) return Promise.resolve(false);
        pending.add(key);

        return sendJson('POST', '/workload/allocations/move', { course_code: c.code, from: from, to: to })
            .then(() => {
                c.instructors = c.instructors.filter(x => x !== from).concat(to);
                announce(c, from, 'removed');
                announce(c, to, 'added');
                render();
                toast(from + ' → ' + to + ' on ' + c.code);
                return true;
            })
            .catch(err => { toast(err.message, 'warning'); return false; })
            .finally(() => pending.delete(key));
    }

    /**
     * Changes how many instructors a course needs. `target` is a number, or
     * null to go back to the default. The row only changes once the server
     * has saved it (and the server's answer says what the target is now).
     */
    function setTarget(courseId, target) {
        const c = courses.find(x => x._id === courseId);
        if (!c) return Promise.resolve(false);
        const key = courseId + '|target';
        if (pending.has(key)) return Promise.resolve(false);
        pending.add(key);

        return sendJson('PUT', '/workload/courses/' + encodeURIComponent(c.code) + '/target', { target: target })
            .then(res => {
                c.target = res.target;
                c.target_is_default = res.target_is_default;
                render();
                toast(c.code + ' now needs ' + c.target + (c.target_is_default ? ' (the default)' : ''));
                return true;
            })
            .catch(err => { toast(err.message, 'warning'); return false; })
            .finally(() => pending.delete(key));
    }

    /**
     * Copies the server's fresh row over ours. setType() and saveHours()
     * answer with the whole row, hours already worked out, so the page never
     * has to repeat the formulas to show the new numbers. _id is kept.
     */
    function replaceRow(c, fresh) {
        Object.assign(c, fresh);
    }

    /**
     * Changes a course's type (the P/T/AM dropdown). `type` is one of the
     * TYPES keys, or null to go back to what the timetable gives. On a
     * refusal the table is redrawn, which puts the dropdown back.
     */
    function setType(courseId, type) {
        const c = courses.find(x => x._id === courseId);
        if (!c) return Promise.resolve(false);
        const key = courseId + '|type';
        if (pending.has(key)) return Promise.resolve(false);
        pending.add(key);

        return sendJson('PUT', '/workload/courses/' + encodeURIComponent(c.code) + '/type', { type: type })
            .then(res => {
                replaceRow(c, res.course);
                render();
                toast(c.code + ' is now ' + typeLabel(c.type) + (c.type_is_default ? ' (from the timetable)' : ''));
                return true;
            })
            .catch(err => { toast(err.message, 'warning'); render(); return false; })
            .finally(() => pending.delete(key));
    }

    /**
     * Saves the Course hours editor: all five figures at once (`body` is
     * exactly what PUT /workload/courses/{code}/hours takes; null = default).
     * Rejects with the server's message, which the editor shows.
     */
    function saveHours(courseId, body) {
        const c = courses.find(x => x._id === courseId);
        if (!c) return Promise.reject(new Error('That course is no longer on the page.'));
        const key = courseId + '|hours';
        if (pending.has(key)) return Promise.reject(new Error('Still saving…'));
        pending.add(key);

        return sendJson('PUT', '/workload/courses/' + encodeURIComponent(c.code) + '/hours', body)
            .then(res => {
                replaceRow(c, res.course);
                render();
                toast(c.code + '’s hours saved');
            })
            .finally(() => pending.delete(key));
    }

    /**
     * "Copy settings from last time" for one course (Phase 8): after "Are
     * you sure?", POST /workload/courses/{code}/copy-settings. The server
     * answers with the row as it is now, the term it copied from, and any
     * notes (a TAL who could not be copied). Nobody is allocated.
     */
    function copyOne(courseId) {
        const c = courses.find(x => x._id === courseId);
        if (!c || !c.copy_from) return Promise.resolve(false);
        const key = courseId + '|copy';
        if (pending.has(key)) return Promise.resolve(false);
        return ttConfirm(c.code + '’s type, target, weekly hours, students and TAL will be replaced by what was set in ' +
                         c.copy_from + '. Nobody is allocated or removed.',
                         { title: 'Copy ' + c.code + ' from ' + c.copy_from + '?', confirmText: 'Copy' })
            .then(ok => {
                if (!ok) return false;
                pending.add(key);
                return sendJson('POST', '/workload/courses/' + encodeURIComponent(c.code) + '/copy-settings')
                    .then(res => {
                        replaceRow(c, res.course);
                        render();
                        toast(c.code + ': settings copied from ' + res.from);
                        res.notes.forEach(n => toast(n, 'warning'));
                        return true;
                    })
                    .catch(err => { toast(err.message, 'warning'); return false; })
                    .finally(() => pending.delete(key));
            });
    }

    /** The same for every course of the term, in one go (POST /workload/courses/copy-settings). */
    function copyAll() {
        const key = 'all|copy';
        if (pending.has(key)) return Promise.resolve(false);
        const n = courses.filter(c => c.copy_from).length;
        return ttConfirm('The settings of ' + n + ' course' + (n === 1 ? '' : 's') + ' will be replaced by what was set the last time each one ran ' +
                         '(type, target, weekly hours, students and TAL). Nobody is allocated or removed.',
                         { title: 'Copy all from last time?', confirmText: 'Copy all' })
            .then(ok => {
                if (!ok) return false;
                pending.add(key);
                return sendJson('POST', '/workload/courses/copy-settings')
                    .then(res => {
                        res.courses.forEach(fresh => {
                            const c = courses.find(x => x.code === fresh.code);
                            if (c) replaceRow(c, fresh);
                        });
                        render();
                        const copied = Object.keys(res.copied).length;
                        toast('Settings copied for ' + copied + ' course' + (copied === 1 ? '' : 's') + '.');
                        res.notes.forEach(n => toast(n, 'warning'));
                        return true;
                    })
                    .catch(err => { toast(err.message, 'warning'); return false; })
                    .finally(() => pending.delete(key));
            });
    }

    /**
     * "Are you sure?" before taking someone off a course: runs unassign()
     * only on yes. Resolves when done either way, so the drawer can redraw.
     */
    function confirmUnassign(courseId, code) {
        const c = courses.find(x => x._id === courseId);
        if (!c) return Promise.resolve();
        const s = staffByCode[code];
        return ttConfirm('Take ' + (s ? s.name + ' (' + code + ')' : code) + ' off ' + c.code + ' ' + c.name + '? They are told.',
            { title: 'Remove ' + code + '?', confirmText: 'Remove', danger: true })
            .then(ok => (ok ? unassign(courseId, code) : undefined));
    }

    /** Tells the History tab (js/workload_history.js) about a course change. */
    function announce(c, code, how) {
        document.dispatchEvent(new CustomEvent('wm:changed', { detail: {
            kind: 'course',
            date: DATA.today,
            week: DATA.week,
            happened: DATA.today,
            staff: code,
            course: c.code,
            course_name: c.name,
            lecturer: c.lecturer,
            lecturer_name: c.lecturer_name,
            title: typeLabel(c.type),
            slots: [],
            how,
            note: 'this session',
        } }));
    }

    function toast(msg, type) {
        ttToast(msg, { type: type });
    }

    // --------------------------------------------------------------- drawers
    // Two drawers (assign, load) share one backdrop and one open/close path.
    // Opening pushes a history entry so a phone's back gesture closes the
    // drawer instead of leaving the page; on phones the drawer is full-width
    // and covers the backdrop, so without this the only way out is the ×.
    let drawerCourse = null;
    let openDrawerId = null;

    function showDrawer(id) {
        const wasOpen = openDrawerId !== null;
        ['wmDrawer', 'wmLoadDrawer'].forEach(d => { el(d).hidden = d !== id; });
        el('wmDrawerBackdrop').hidden = false;
        openDrawerId = id;
        if (!wasOpen) history.pushState({ wmDrawer: true }, '');
    }

    /** fromPop: the back gesture already removed our history entry. */
    function closeDrawers(fromPop) {
        if (openDrawerId === null) return;
        openDrawerId = null;
        drawerCourse = null;
        el('wmDrawer').hidden = true;
        el('wmLoadDrawer').hidden = true;
        el('wmDrawerBackdrop').hidden = true;
        if (fromPop !== true && history.state && history.state.wmDrawer) history.back();
    }

    function openDrawer(courseId) {
        const c = courses.find(x => x._id === courseId);
        if (!c) return;
        drawerCourse = c;
        el('wmDrawerTitle').textContent = c.code + ' — ' + c.name;
        el('wmDrawerSearch').value = '';
        renderTarget();
        renderDrawer();
        showDrawer('wmDrawer');
        el('wmDrawerSearch').focus();
    }

    function openLoadDrawer() {
        el('wmLoadSearch').value = '';
        renderLoadDrawer();
        showDrawer('wmLoadDrawer');
        el('wmLoadSearch').focus();
    }

    function renderDrawer() {
        if (!drawerCourse) return;
        const c = drawerCourse;
        const load = computeLoad();
        const med = medianLoad(load);
        const q = el('wmDrawerSearch').value.trim().toLowerCase();

        el('wmDrawerSub').textContent = typeLabel(c.type) + ' · ' +
            c.instructors.length + ' of ' + c.target + ' assigned · ' + (c.type ? hrs(c.hours) + ' per person' : 'choose a type first');

        // Lightest first — the fair pick is the top of the list, which is the
        // same rule the Duty Scheduler's allocator uses.
        const candidates = Object.values(load)
            .filter(l => !q || (l.code + ' ' + l.name).toLowerCase().includes(q))
            .sort((a, b) => a.hours - b.hours || a.code.localeCompare(b.code));

        el('wmDrawerBody').innerHTML = candidates.map(l => {
            const already = c.instructors.includes(l.code);
            // Someone already on the course can always be removed, even if
            // they would now be blocked from joining it.
            const reason = already ? '' : blockReason(l, c, med);
            return staffRow(l, med, {
                classes: (already ? 'is-assigned' : '') + (reason ? ' is-blocked' : ''),
                reason: reason,
                action: already
                    ? `<button type="button" class="wm-cand-btn is-remove" data-drawer-remove="${esc(l.code)}">Remove</button>`
                    : `<button type="button" class="wm-cand-btn" data-drawer-add="${esc(l.code)}" ${reason ? 'disabled title="' + esc(reason) + '"' : ''}>Assign</button>`,
            });
        }).join('') || '<p class="dir-empty">No staff match that search.</p>';
    }

    /**
     * The target editor at the top of the assign drawer (Coordinator only).
     * Drawn when the drawer opens and after a save, not on every search
     * keystroke, so a number being typed is not wiped.
     */
    function renderTarget() {
        const box = el('wmDrawerTarget');
        if (!canEdit || !drawerCourse) { box.hidden = true; return; }
        const c = drawerCourse;
        box.hidden = false;
        box.innerHTML = `
            <label for="wmTargetInput">Target</label>
            <input type="number" id="wmTargetInput" min="1" max="20" step="1" value="${esc(c.target)}">
            <button type="button" class="wm-cand-btn" data-target-save>Save</button>
            ${c.target_is_default
                ? `<span class="wm-target-default">the default (${esc(DEFAULT_TARGET)})</span>`
                : `<button type="button" class="wm-cand-btn is-remove" data-target-reset>Reset to default (${esc(DEFAULT_TARGET)})</button>`}`;
    }

    // ------------------------------------------------------ suggest allocation
    // Two passes over a COPY of the current load (the "projected" load), so
    // every suggestion already counts the ones before it:
    //
    //  1. Fill gaps. Round by round, every course below its target gets one
    //     more person, the course missing the most going first. The person is
    //     the one with the lowest projected hours who may join: active, not
    //     paused, not already on it, and not overloaded once they take it
    //     (blockReason(), the rule the server enforces too). Only courses
    //     with a type take part: without one, their hours are unknown, so
    //     they are listed as "set a type first" instead. Rounds stop when
    //     every course is full or nobody can be added any more; a course still
    //     short is reported with the reason.
    //  2. Even out. Then, while someone is heavy or overloaded, one of their
    //     courses is handed to the lightest person who may take it (same
    //     blockReason() check) and who stays out of the heavy band afterwards,
    //     but only if that narrows the gap: the taker must end up below where
    //     the giver was. Each such move makes the loads strictly more even, so
    //     the loop always ends; it stops at 6 moves anyway. Bands and loads
    //     are recomputed after every move, so nobody is suggested again once
    //     they are no longer the lightest.
    //     (The taker does NOT have to be "under-used": once the gaps are
    //     filled the median rises and often nobody is, while someone can still
    //     be carrying far more than everyone else.)
    //
    // Nothing here saves anything: each suggestion's Apply calls assign() or
    // move(), and the server re-checks it.
    let plan = { steps: [], unfilled: [], untyped: [] };

    function suggestPlan() {
        const proj = {};                       // code -> projected load entry
        Object.values(computeLoad()).forEach(l => { proj[l.code] = Object.assign({}, l); });
        const onCourse = {};                   // course id -> Set of codes, projected
        courses.forEach(c => { onCourse[c._id] = new Set(c.instructors); });

        const steps = [];
        const missing = c => c.target - onCourse[c._id].size;

        // 1. Fill gaps, one place per course per round.
        let addedThisRound = true;
        while (addedThisRound) {
            addedThisRound = false;
            const short = courses
                .filter(c => c.type && missing(c) > 0)
                .sort((a, b) => missing(b) - missing(a) || a.code.localeCompare(b.code));
            short.forEach(c => {
                const med = medianLoad(proj);
                const pick = Object.values(proj)
                    .filter(l => !onCourse[c._id].has(l.code) && blockReason(l, c, med) === '')
                    .sort((a, b) => a.hours - b.hours || a.code.localeCompare(b.code))[0];
                if (!pick) return;
                steps.push({ kind: 'fill', course: c._id, to: pick.code });
                onCourse[c._id].add(pick.code);
                pick.hours += c.hours;
                pick.courses++;
                addedThisRound = true;
            });
        }
        const unfilled = courses
            .filter(c => c.type && missing(c) > 0)
            .map(c => ({ course: c._id, missing: missing(c) }));
        const untyped = courses
            .filter(c => !c.type && missing(c) > 0)
            .map(c => c._id);

        // 2. Even out.
        for (let moves = 0; moves < 6; moves++) {
            const med = medianLoad(proj);
            const usable = Object.values(proj).filter(l => l.active && !l.paused);
            const heavy = usable
                .filter(l => ['over', 'heavy'].includes(bandFor(l.hours, med)))
                .sort((a, b) => b.hours - a.hours || a.code.localeCompare(b.code));
            let found = null;
            for (const from of heavy) {
                // Only a course they are really on today (not one a fill just
                // suggested), so the move can be applied as it stands.
                const theirs = courses.filter(c => c.type && c.instructors.includes(from.code) && onCourse[c._id].has(from.code));
                for (const c of theirs) {
                    const to = usable
                        .filter(l => !onCourse[c._id].has(l.code) && blockReason(l, c, med) === '' &&
                            !['over', 'heavy'].includes(bandFor(l.hours + c.hours, med)) &&
                            l.hours + c.hours < from.hours)
                        .sort((a, b) => a.hours - b.hours || a.code.localeCompare(b.code))[0];
                    if (to) { found = { c, from, to }; break; }
                }
                if (found) break;
            }
            if (!found) break;
            steps.push({ kind: 'move', course: found.c._id, from: found.from.code, to: found.to.code });
            onCourse[found.c._id].delete(found.from.code);
            onCourse[found.c._id].add(found.to.code);
            found.from.hours -= found.c.hours;
            found.to.hours += found.c.hours;
        }

        return { steps, unfilled, untyped };
    }

    /** Draws the suggestions into the drawer, with one Apply per step. */
    function renderSuggestions() {
        plan = suggestPlan();
        const byId = id => courses.find(c => c._id === id);
        const row = (st, i) => {
            const c = byId(st.course);
            const who = st.kind === 'fill'
                ? `<i class="fa-solid fa-plus"></i> ${codeBadge(st.to, 'staff', { title: (staffByCode[st.to] || {}).name })}`
                : `${codeBadge(st.from, 'staff', { title: (staffByCode[st.from] || {}).name })}
                   <i class="fa-solid fa-arrow-right"></i>
                   ${codeBadge(st.to, 'staff', { title: (staffByCode[st.to] || {}).name })}`;
            return `
                <div class="wm-balance-row">
                    <div class="wm-balance-course">
                        ${codeBadge(c.code, 'course', { title: c.name })}
                        <span class="wm-balance-type">${esc(typeLabel(c.type))} · ${hrs(c.hours)}</span>
                    </div>
                    <div class="wm-balance-move">${who}</div>
                    <button type="button" class="btn-secondary-sm" data-apply-step="${i}">Apply</button>
                </div>`;
        };

        const fills = plan.steps.map((st, i) => [st, i]).filter(([st]) => st.kind === 'fill');
        const moves = plan.steps.map((st, i) => [st, i]).filter(([st]) => st.kind === 'move');
        const notes = plan.unfilled.map(u => {
            const c = byId(u.course);
            return `<p class="wm-balance-note">${esc(c.code)} still needs ${esc(u.missing)} more: everyone left is already on it, paused, inactive, or would be overloaded.</p>`;
        }).join('') + (plan.untyped.length
            ? `<p class="wm-balance-note">Set a type first: ${plan.untyped.map(id => esc(byId(id).code)).join(', ')}. Without one, their hours are not known, so nobody is suggested.</p>`
            : '');

        el('wmBalanceBody').innerHTML = (plan.steps.length || notes) ? `
            <p class="wm-balance-intro">Nothing is saved until you press Apply. Each one is checked again by the server.</p>
            ${fills.length || notes ? `<p class="wm-balance-section">Fill gaps · ${fills.length}</p>` : ''}
            ${fills.map(([st, i]) => row(st, i)).join('')}
            ${notes}
            ${moves.length ? `<p class="wm-balance-section">Even out · ${moves.length}</p>` : ''}
            ${moves.map(([st, i]) => row(st, i)).join('')}
        ` : '<p class="dir-empty">Every course has its target and the load is even — nothing to suggest.</p>';

        el('wmBalanceApplyAll').hidden = plan.steps.length === 0;
        el('wmBalanceApplyAll').disabled = false;
    }

    /** Applies one suggestion through the normal mutations. Resolves true if saved. */
    function applyStep(st) {
        return st.kind === 'fill' ? assign(st.course, st.to) : move(st.course, st.from, st.to);
    }

    // --------------------------------------------------- course hours editor
    // The "Course Workload" figures for one course, in a side drawer
    // (Coordinator only; the markup is only on the page when canEdit). An
    // EMPTY box means "use the default": the timetable's hours, or students
    // not entered. The preview under the form repeats the server's formulas
    // with DATA.formula's numbers, so the result shows while typing; Save
    // sends the five values and the row is redrawn from the server's answer.
    let hoursCourse = null;

    /**
     * The semester figures for row `r`. The SAME formulas as
     * CourseWorkloadModel::hoursFor() / talHours() / markingHours(), used
     * only for this preview: the saved numbers always come from the server.
     */
    function previewFigures(r) {
        const round1 = n => Math.round(n * 10) / 10;
        const marking = Math.round((r.students || 0) / F.studentsPerBatch * F.hoursPerBatch);
        const each = {
            practicals:         F.weeks * r.coursework_hours,
            tutorials:          F.weeks * r.coursework_hours * F.tutorialFactor,
            assignment_marking: marking,
            coord_lecture:      F.weeks * r.lecture_hours,
            coord_projects:     F.weeks * r.lecture_hours,
        }[r.type];
        return {
            lecture_sem:    round1(F.weeks * r.lecture_hours),
            coursework_sem: round1(F.weeks * r.coursework_hours),
            marking_sem:    marking,
            hours:          each === undefined ? 0 : round1(each),
            tal_hours:      r.tal && r.tal_share ? round1(F.weeks * r.lecture_hours * F.lectureFactor * r.tal_share) : 0,
        };
    }

    /** A box's value: null when it is empty, else the number in it (NaN if it is not one). */
    function boxValue(id) {
        const v = el(id).value.trim();
        return v === '' ? null : Number(v);
    }

    function openHours(courseId) {
        const c = courses.find(x => x._id === courseId);
        if (!c) return;
        hoursCourse = c;
        el('wmHoursSub').textContent = c.code + ' — ' + c.name + ' · ' + typeLabel(c.type);

        // A box shows the saved value, or stays empty when the default applies.
        el('wmHoursLecture').value = c.lecture_hours_is_default ? '' : c.lecture_hours;
        el('wmHoursCoursework').value = c.coursework_hours_is_default ? '' : c.coursework_hours;
        el('wmHoursStudents').value = c.students === null ? '' : c.students;
        el('wmHoursLecture').placeholder = String(c.timetable_lecture_hours);
        el('wmHoursCoursework').placeholder = String(c.timetable_coursework_hours);
        el('wmHoursLectureHint').textContent = 'Leave empty to use the timetable: ' + hrs(c.timetable_lecture_hours) + ' a week.';
        el('wmHoursCourseworkHint').textContent = 'Labs, practicals and tutorials. Leave empty to use the timetable: ' +
            hrs(c.timetable_coursework_hours) + ' a week.';

        // TAL: "None", then every active junior. The current TAL stays listed
        // even if they are no longer active, so the form shows what is saved.
        const people = DATA.staff.filter(s => s.active || s.code === c.tal);
        el('wmHoursTal').innerHTML = '<option value="">None</option>' + people.map(s =>
            `<option value="${esc(s.code)}"${s.code === c.tal ? ' selected' : ''}>${esc(s.code + ' — ' + s.name)}${s.paused ? ' (paused)' : ''}</option>`).join('');
        el('wmHoursShare').value = c.tal_share === null ? '' : c.tal_share;

        // "Copy from <last time>" at the top, when this course has it (Phase 8).
        el('wmHoursCopyRow').hidden = !c.copy_from;
        el('wmHoursCopyFrom').textContent = c.copy_from || '';

        el('wmHoursError').hidden = true;
        renderHoursPreview();
        el('wmHoursModal').hidden = false;
        el('wmHoursLecture').focus();
    }

    function closeHours() {
        el('wmHoursModal').hidden = true;
        hoursCourse = null;
    }

    /** Redraws the preview from what is in the boxes right now. */
    function renderHoursPreview() {
        const c = hoursCourse;
        if (!c) return;
        const tal = el('wmHoursTal').value;
        el('wmHoursShareRow').hidden = tal === '';

        const lecture = boxValue('wmHoursLecture');
        const coursework = boxValue('wmHoursCoursework');
        const r = {
            type: c.type,
            lecture_hours: lecture === null ? c.timetable_lecture_hours : lecture,
            coursework_hours: coursework === null ? c.timetable_coursework_hours : coursework,
            students: boxValue('wmHoursStudents'),
            tal: tal,
            tal_share: tal === '' ? null : boxValue('wmHoursShare'),
        };
        const numbers = [r.lecture_hours, r.coursework_hours, r.students, r.tal_share];
        if (numbers.some(n => n !== null && !Number.isFinite(n))) {
            el('wmHoursPreview').innerHTML = '<p class="wm-hours-hint">Fix the numbers above to see the result.</p>';
            return;
        }

        const f = previewFigures(r);
        el('wmHoursPreview').innerHTML = `
            <p class="wm-hours-preview-title">This semester (${esc(F.weeks)} weeks)</p>
            <dl>
                <dt>Lecture hours</dt><dd>${hrs(f.lecture_sem)}</dd>
                <dt>Coursework hours</dt><dd>${hrs(f.coursework_sem)}</dd>
                <dt>Marking hours</dt><dd>${hrs(f.marking_sem)}</dd>
                <dt>Each instructor (${esc(typeLabel(c.type))})</dt><dd>${c.type ? hrs(f.hours) : '—'}</dd>
                ${tal ? `<dt>${esc(tal)} as TAL/TI</dt><dd>${hrs(f.tal_hours)}</dd>` : ''}
            </dl>`;
    }

    // ----------------------------------------------------------------- wiring
    el('wmViewSeg').addEventListener('click', e => {
        const btn = e.target.closest('[data-view]');
        if (!btn) return;
        state.view = btn.dataset.view;
        el('wmViewSeg').querySelectorAll('.seg-btn').forEach(b => b.classList.toggle('active', b === btn));
        render();
    });

    el('wmSearch').addEventListener('input', e => { state.search = e.target.value; render(); });
    el('wmYear').addEventListener('change', e => { state.year = e.target.value; render(); });
    el('wmProgram').addEventListener('change', e => { state.program = e.target.value; render(); });
    el('wmType').addEventListener('change', e => { state.type = e.target.value; render(); });

    el('wmClearFilters').addEventListener('click', () => {
        Object.assign(state, { search: '', year: 'all', program: 'all', type: 'all', staff: null });
        el('wmSearch').value = '';
        el('wmYear').value = 'all';
        el('wmProgram').value = 'all';
        el('wmType').value = 'all';
        render();
    });

    // Staff load drawer
    el('wmStaffBtn').addEventListener('click', openLoadDrawer);
    el('wmStaffClear').addEventListener('click', () => { state.staff = null; render(); });
    el('wmLoadSearch').addEventListener('input', renderLoadDrawer);
    el('wmLoadBand').addEventListener('click', e => {
        const btn = e.target.closest('[data-band]');
        if (!btn) return;
        loadBand = btn.dataset.band;
        el('wmLoadBand').querySelectorAll('.wm-band-btn').forEach(b => b.classList.toggle('is-active', b === btn));
        renderLoadDrawer();
    });
    el('wmLoadBody').addEventListener('click', e => {
        const row = e.target.closest('[data-pick-staff]');
        if (!row) return;
        // Picking the current member again clears the filter.
        state.staff = state.staff === row.dataset.pickStaff ? null : row.dataset.pickStaff;
        closeDrawers();
        render();
    });

    el('wmTbody').addEventListener('click', e => {
        const rm = e.target.closest('[data-remove]');
        if (rm) {
            const [courseId, code] = rm.dataset.remove.split('|');
            confirmUnassign(courseId, code);
            return;
        }
        const add = e.target.closest('[data-add]');
        if (add) openDrawer(add.dataset.add);
    });

    // Course hours tab: its filters, and the pencil that opens the editor.
    el('wmHoursTbody').addEventListener('click', e => {
        const edit = e.target.closest('[data-hours]');
        if (edit) openHours(edit.dataset.hours);
    });
    el('wmHoursSearch').addEventListener('input', e => { hoursState.search = e.target.value; renderHoursTab(); });
    el('wmHoursYear').addEventListener('change', e => { hoursState.year = e.target.value; renderHoursTab(); });
    el('wmHoursProgram').addEventListener('change', e => { hoursState.program = e.target.value; renderHoursTab(); });
    el('wmHoursType').addEventListener('change', e => { hoursState.type = e.target.value; renderHoursTab(); });
    el('wmHoursClear').addEventListener('click', () => {
        Object.assign(hoursState, { search: '', year: 'all', program: 'all', type: 'all' });
        el('wmHoursSearch').value = '';
        el('wmHoursYear').value = 'all';
        el('wmHoursProgram').value = 'all';
        el('wmHoursType').value = 'all';
        renderHoursTab();
    });

    // The Type dropdown in the By course view saves as soon as it changes.
    // Its first option ("… (timetable)" / "Use timetable") has the value "",
    // which means null: back to what the timetable gives.
    // Changing the type of a course people are already on changes their
    // hours, so that asks first; "no" redraws, which puts the dropdown back.
    el('wmTbody').addEventListener('change', e => {
        const sel = e.target.closest('[data-type-course]');
        if (!sel) return;
        const courseId = sel.dataset.typeCourse;
        const type = sel.value === '' ? null : sel.value;
        const c = courses.find(x => x._id === courseId);
        if (!c || !c.instructors.length) { setType(courseId, type); return; }
        const n = c.instructors.length;
        ttConfirm('The ' + n + ' ' + (n === 1 ? 'person' : 'people') + ' on ' + c.code + ' (' + c.instructors.join(', ') +
                ') will have their hours worked out for the new type.',
            { title: 'Change ' + c.code + "'s type?", confirmText: 'Change type' })
            .then(ok => { if (ok) setType(courseId, type); else render(); });
    });

    el('wmDrawerBody').addEventListener('click', e => {
        // assign/unassign now wait for the server, so redraw the drawer only
        // once they have finished; redrawing straight away would show the old
        // state. renderDrawer() itself does nothing if the drawer was closed.
        const addBtn = e.target.closest('[data-drawer-add]');
        if (addBtn && drawerCourse) { assign(drawerCourse._id, addBtn.dataset.drawerAdd).then(renderDrawer); return; }
        const rmBtn = e.target.closest('[data-drawer-remove]');
        if (rmBtn && drawerCourse) { confirmUnassign(drawerCourse._id, rmBtn.dataset.drawerRemove).then(renderDrawer); }
    });

    el('wmDrawerSearch').addEventListener('input', renderDrawer);
    // Wrapped, not passed directly: the click event would arrive as `fromPop`.
    root.querySelectorAll('[data-drawer-close]').forEach(b => b.addEventListener('click', () => closeDrawers()));
    el('wmDrawerBackdrop').addEventListener('click', () => closeDrawers());
    window.addEventListener('popstate', () => closeDrawers(true));

    // Target editor in the assign drawer: Save, Enter, or Reset to default.
    function saveTarget() {
        const n = Number(el('wmTargetInput').value);
        if (!Number.isInteger(n) || n < 1 || n > 20) {
            toast('Target must be a whole number from 1 to 20.', 'warning');
            return;
        }
        setTarget(drawerCourse._id, n).then(() => { renderTarget(); renderDrawer(); });
    }
    el('wmDrawerTarget').addEventListener('click', e => {
        if (!drawerCourse) return;
        if (e.target.closest('[data-target-save]')) { saveTarget(); return; }
        if (e.target.closest('[data-target-reset]')) {
            setTarget(drawerCourse._id, null).then(() => { renderTarget(); renderDrawer(); });
        }
    });
    el('wmDrawerTarget').addEventListener('keydown', e => {
        if (e.key === 'Enter' && e.target.id === 'wmTargetInput' && drawerCourse) { e.preventDefault(); saveTarget(); }
    });

    const balanceBtn = el('wmBalanceBtn');
    if (balanceBtn) {
        balanceBtn.addEventListener('click', () => { renderSuggestions(); el('wmBalanceModal').hidden = false; });
        el('wmBalanceClose').addEventListener('click', () => { el('wmBalanceModal').hidden = true; });
        el('wmBalanceDismiss').addEventListener('click', () => { el('wmBalanceModal').hidden = true; });
        el('wmBalanceModal').addEventListener('click', e => {
            if (e.target === el('wmBalanceModal')) el('wmBalanceModal').hidden = true;
        });

        // One suggestion's Apply: the button says "Applied" only once saved.
        el('wmBalanceBody').addEventListener('click', e => {
            const btn = e.target.closest('[data-apply-step]');
            if (!btn) return;
            const st = plan.steps[Number(btn.dataset.applyStep)];
            if (!st || st.done) return;
            btn.disabled = true;
            applyStep(st).then(saved => {
                if (saved) { st.done = true; btn.outerHTML = '<span class="pill pill-active">Applied</span>'; }
                else btn.disabled = false;
            });
        });

        // Apply all: one step after another (each waits for the server), and
        // stop at the first refusal so nothing is applied on a stale plan.
        // Then work the suggestions out again from what was really saved.
        el('wmBalanceApplyAll').addEventListener('click', () => {
            const todo = plan.steps.filter(st => !st.done);
            const moves = todo.filter(st => st.kind === 'move').length;
            ttConfirm('Apply all ' + todo.length + ' suggestions' + (moves ? ', including ' + moves + ' move' + (moves === 1 ? '' : 's') + ' that take someone off a course' : '') +
                    '? Everyone affected is told.',
                { title: 'Apply all suggestions?', confirmText: 'Apply all' })
                .then(ok => { if (ok) applyAll(todo); });
        });

        function applyAll(todo) {
            const btn = el('wmBalanceApplyAll');
            btn.disabled = true;
            let applied = 0;
            todo.reduce(
                (chain, st) => chain.then(ok => ok ? applyStep(st).then(saved => { if (saved) applied++; return saved; }) : false),
                Promise.resolve(true)
            ).then(allSaved => {
                toast(allSaved ? 'Applied all ' + applied + ' suggestions.' : 'Applied ' + applied + ' of ' + todo.length + '; stopped at the first refusal.', allSaved ? 'success' : 'warning');
                renderSuggestions();
            });
        }
    }

    // Course hours editor (on the page only for the Coordinator).
    const hoursModal = el('wmHoursModal');
    if (hoursModal) {
        el('wmHoursForm').addEventListener('input', renderHoursPreview);
        el('wmHoursClose').addEventListener('click', closeHours);
        el('wmHoursCancel').addEventListener('click', closeHours);
        hoursModal.addEventListener('click', e => { if (e.target === hoursModal) closeHours(); });

        // Copy from last time: close the editor (the copy replaces what it
        // shows), then ask and copy. The table redraws from the server's row.
        el('wmHoursCopy').addEventListener('click', () => {
            const id = hoursCourse && hoursCourse._id;
            closeHours();
            if (id) copyOne(id);
        });
        el('wmCopyAll').addEventListener('click', () => copyAll());

        // Save (or Enter in a box): send all five values. An empty box is
        // sent as null (the default). The server checks every value; its
        // message is shown in the form and nothing changes on the page.
        el('wmHoursForm').addEventListener('submit', e => {
            e.preventDefault();
            if (!hoursCourse) return;
            const tal = el('wmHoursTal').value;
            const body = {
                lecture_hours:    boxValue('wmHoursLecture'),
                coursework_hours: boxValue('wmHoursCoursework'),
                students:         boxValue('wmHoursStudents'),
                tal_code:         tal === '' ? null : tal,
                tal_share:        tal === '' ? null : boxValue('wmHoursShare'),
            };
            // NaN would turn into null in JSON (silently "use the default"),
            // so a box that is not a number stops here.
            if (Object.values(body).some(v => typeof v === 'number' && !Number.isFinite(v))) {
                el('wmHoursError').textContent = 'Enter numbers only, or leave a box empty for the default.';
                el('wmHoursError').hidden = false;
                return;
            }
            el('wmHoursSave').disabled = true;
            el('wmHoursError').hidden = true;
            saveHours(hoursCourse._id, body)
                .then(closeHours)
                .catch(err => {
                    el('wmHoursError').textContent = err.message;
                    el('wmHoursError').hidden = false;
                })
                .finally(() => { el('wmHoursSave').disabled = false; });
        });
    }

    document.addEventListener('keydown', e => {
        if (e.key !== 'Escape') return;
        if (openDrawerId !== null) closeDrawers();
        else if (hoursModal && !hoursModal.hidden) closeHours();
        else if (balanceBtn && !el('wmBalanceModal').hidden) el('wmBalanceModal').hidden = true;
    });

    render();
})();
