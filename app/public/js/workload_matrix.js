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
// Each tab has its own search and filters (state here; hoursState in
// workload_hours.js).
// Hours are per person for the whole SEMESTER. The server works them out
// (WorkloadRules::hoursFor() / talHours()) and sends them in each row
// (c.hours, c.tal_hours), and each person's load comes from the server too
// (MSTATE). The one exception is the Course hours editor's live preview
// (previewFigures(), in workload_hours.js), which repeats
// the formulas so the Coordinator sees the result while typing; what is saved
// always comes back from the server.
//
// What it does beyond the spreadsheet:
//   - a staff-load drawer redrawn from the server's answer to every assign,
//     so the consequence of an allocation is visible while you make it;
//   - assignment from a list sorted lightest-load-first, so the fair choice is
//     the default choice rather than something you work out by eye;
//   - "needs attention" derived from the data (under-staffed, no type,
//     inactive staff still allocated) instead of hand-coloured red cells.
//
// Saving: every change goes through assign() / unassign() / move() /
// setTarget() / setType() (and, in workload_hours.js, saveHours() /
// copyOne() / copyAll()), which send it to
// coordinator/AllocationsController with fetch() and change the page's copy
// of the data only AFTER the server says yes, from the matrix the server
// sends back (applyMatrix(): every row, plus `state`). The load rules run
// only on the server (WorkloadRules::matrixState(), since 2026-11-29): each
// person's load and band, the median, and why someone may not join a course
// (blockReason() below just looks the server's reason up, for instant
// feedback); the server checks everything again and its answer (and its
// message, on a refusal) is what counts.
// Taking someone off a course, Apply all, and changing the type of a course
// people are on ask "Are you sure?" first (ttConfirm(), js/confirm.js).
// The server tells the people affected once a change is saved.
// One row per course of the semester, so a row's id is simply its course code.
//
// "Suggest allocation" first proposes people for every course below its
// target, then moves that even out the load. The server works the plan out
// (GET /workload/allocations/suggestion, AllocationSuggester); each Apply is
// a normal assign/move, re-checked by the server. Courses with no type are
// left out: their hours are not known yet.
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

    // What the server worked out from the load rules (WorkloadRules::
    // matrixState()): each person's load and band, the median, and why each
    // person may not join each course. Replaced by every write's answer.
    let MSTATE = DATA.state;

    const BAND_LABEL = { over: 'Overloaded', heavy: 'Heavy', ok: 'Balanced', under: 'Under-used' };

    const state = { view: 'course', search: '', year: 'all', program: 'all', type: 'all', staff: null };
    // The feature files loaded after this one (workload_hours.js,
    // workload_suggest.js) hook in here: render() calls every hooks.render
    // function, and Escape tries every hooks.escape function in turn until
    // one closes something.
    const hooks = { render: [], escape: [] };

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

    /** Everyone's load ({code: row}), as the server worked it out: courses, hours, by_type, band. */
    function loadByCode() {
        const load = {};
        MSTATE.load.forEach(l => { load[l.code] = l; });
        return load;
    }

    /**
     * Why this person may not join this course, or '' if they may: the
     * server's reason (WorkloadRules::blockReason(), in MSTATE.blocks). The
     * one rule behind the drawer's disabled buttons and assign()'s guard.
     */
    function blockReason(l, c) {
        return (MSTATE.blocks[c.code] || {})[l.code] || '';
    }

    /**
     * Takes a write's answer: every row as the server has it now, and the
     * state worked out from them. Rows are updated in place (they keep _id).
     */
    function applyMatrix(m) {
        if (!m) {   // saved, but the server could not send the new numbers
            toast('Saved. Reload the page to see the latest numbers.', 'warning');
            return;
        }
        m.courses.forEach(fresh => {
            const c = courses.find(x => x._id === fresh.code);
            if (c) Object.assign(c, fresh);
        });
        MSTATE = m.state;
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
    function staffRow(l, opts) {
        const band = l.band;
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

    /**
     * The covers in a load (Phase 9, CoverModel on the server): "+6 h covering
     * AMAL · −4 h covered by NML", or '' when there are none. The hours are
     * already in l.hours; this only says where they came from.
     */
    function coverNote(l) {
        return (l.covering || []).map(c => '+' + hrs(c.hours) + ' covering ' + c.code)
            .concat((l.covered_by || []).map(c => '−' + hrs(c.hours) + ' covered by ' + c.code))
            .join(' · ');
    }

    function renderLoadDrawer() {
        const load = loadByCode();
        const med = MSTATE.median;
        const q = el('wmLoadSearch').value.trim().toLowerCase();
        const all = Object.values(load);

        el('wmLoadSub').textContent = all.length + ' staff · median ' + hrs(med) + ' a semester';

        const rows = all
            .filter(l => loadBand === 'all' || l.band === loadBand)
            .filter(l => !q || (l.code + ' ' + l.name).toLowerCase().includes(q))
            .sort((a, b) => b.hours - a.hours || a.code.localeCompare(b.code));

        el('wmLoadBody').innerHTML = rows.map(l => {
            const selected = state.staff === l.code;
            return staffRow(l, {
                tag: 'button',
                classes: 'wm-cand-pick' + (selected ? ' is-selected' : '') + (!l.active ? ' is-blocked' : ''),
                attrs: `data-pick-staff="${esc(l.code)}" aria-pressed="${selected}"`,
                reason: !l.active ? 'Inactive' : l.paused ? 'Paused' : coverNote(l),
                action: selected ? '<i class="fa-solid fa-check wm-cand-tick"></i>' : '',
            });
        }).join('') || '<p class="dir-empty">No staff match.</p>';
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
    function renderCourseView(list, load) {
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

    /** View 3, the "Workload Allocation" sheet: one row per person. */
    function renderStaffView(list, load) {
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

        // The load bar's scale: the heaviest person (or 1.5 × the median, if
        // everyone is light), so bars compare across rows; a tick marks the median.
        const all = Object.values(load);
        const scale = Math.max(1, MSTATE.median * 1.5, ...all.map(l => l.hours));
        const medianAt = Math.min(100, MSTATE.median / scale * 100);
        const BAND = {
            over:   ['pill-danger', 'Overloaded'],
            heavy:  ['pill-warn', 'Heavy'],
            under:  ['pill-muted', 'Under-used'],
            ok:     ['pill-active', 'Balanced'],
        };

        el('wmThead').innerHTML = `
            <tr>
                <th class="wm-st-who">Staff member</th>
                <th class="wm-st-load" title="Course hours this semester, covers included. The tick on the bar is the median (${hrs(MSTATE.median)}).">Load</th>
                <th class="wm-st-mix">By type <span class="wm-th-sub">hours · courses</span></th>
                <th class="wm-st-cover" title="Hours moved by leave covers (Phase 9): + covering a colleague, − covered by one">Covers</th>
                <th class="wm-st-courses">Allocated to</th>
            </tr>`;

        el('wmTbody').innerHTML = rows.map(x => {
            const l = x.load;
            const band = l.band;
            const [pillCls, pillText] = !l.active ? ['pill-danger', 'Inactive']
                : l.paused ? ['pill-warn', 'Paused'] : (BAND[band] || BAND.ok);

            // One tag per type they have hours in, in the sheet's column order.
            const mix = Object.keys(LOAD_COLUMNS).filter(k => l.by_type[k] && l.by_type[k].count).map(k => {
                const t = l.by_type[k];
                return `<span class="wm-mix-tag" title="${esc(LOAD_COLUMNS[k])}: ${esc(hrs(t.hours))} over ${t.count} course${t.count === 1 ? '' : 's'}">` +
                    `${esc(LOAD_COLUMNS[k])} <b>${esc(hrs(t.hours))}</b><span class="wm-mix-n">${t.count}</span></span>`;
            });
            const notSet = l.by_type.not_set ? l.by_type.not_set.count : 0;
            if (notSet) mix.push(`<span class="wm-mix-tag is-warn" title="On ${notSet} course${notSet === 1 ? '' : 's'} with no type yet: those hours can't be counted">${notSet} untyped</span>`);

            // Covers: the net hours each way, the details in the tooltip.
            const plus = (l.covering || []).reduce((a, c) => a + c.hours, 0);
            const minus = (l.covered_by || []).reduce((a, c) => a + c.hours, 0);
            const coverTip = coverNote(l).replace(/ · /g, '\n');
            const covers = plus || minus
                ? `<span class="wm-cover" title="${esc(coverTip)}">` +
                  (plus ? `<span class="wm-cover-tag is-plus">+${esc(hrs(plus))}</span>` : '') +
                  (minus ? `<span class="wm-cover-tag is-minus">−${esc(hrs(minus))}</span>` : '') + '</span>'
                : '<span class="wm-none">—</span>';

            const chips = x.rows.map(c => codeBadge(c.code, 'course', {
                title: c.name + ' — ' + typeLabel(c.type) + ', ' + hrs(c.hours),
                inner: canEdit ? `<button type="button" class="wm-chip-x" data-remove="${esc(c._id)}|${esc(l.code)}" title="Remove from ${esc(c.code)}" aria-label="Remove from ${esc(c.code)}">&times;</button>` : '',
            })).concat(x.tal.map(c => codeBadge(c.code, 'course', {
                title: c.name + ' — TAL/TI lecturer, ' + hrs(c.tal_hours) + ' (change it under Course hours)',
            }))).join('');

            return `
                <tr class="wm-data-row wm-st-row">
                    <td class="wm-st-who">
                        <div class="wm-staff-identity">
                            ${codeBadge(l.code, 'staff')}
                            <span class="wm-staff-name">${esc(l.name)}</span>
                        </div>
                    </td>
                    <td class="wm-st-load">
                        <div class="wm-load-line">
                            <strong class="wm-staff-load band-${band}">${hrs(l.hours)}</strong>
                            <span class="pill ${pillCls} wm-load-pill">${pillText}</span>
                        </div>
                        <div class="wm-load-bar band-${band}" aria-hidden="true">
                            <span class="wm-load-fill" style="width:${Math.min(100, l.hours / scale * 100).toFixed(1)}%"></span>
                            <span class="wm-load-median" style="left:${medianAt.toFixed(1)}%"></span>
                        </div>
                    </td>
                    <td class="wm-st-mix"><div class="wm-mix">${mix.join('') || '<span class="wm-none">No course hours</span>'}</div></td>
                    <td class="wm-st-cover">${covers}</td>
                    <td class="wm-st-courses">
                        <div class="wm-instructors-list">
                            ${chips || '<span class="wm-none">No allocations</span>'}
                        </div>
                        <span class="wm-st-count">${l.courses} task${l.courses === 1 ? '' : 's'}</span>
                    </td>
                </tr>`;
        }).join('');

        return rows.length;
    }

    function render() {
        const load = loadByCode();
        const list = visibleCourses();

        renderStaffFilter();
        if (openDrawerId === 'wmLoadDrawer') renderLoadDrawer();

        let count, total, noun;
        if (state.view === 'staff') {
            count = renderStaffView(list, load);
            total = Object.keys(load).length;
            noun = 'staff';
        } else {
            renderCourseView(list, load);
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
        hooks.render.forEach(f => f());   // the Course hours tab (workload_hours.js)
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
        const load = loadByCode();
        if (!load[code]) return Promise.resolve(false);
        const why = blockReason(load[code], c);
        if (why) {
            toast(code + ' can’t be assigned to ' + c.code + ': ' + why.toLowerCase(), 'warning');
            return Promise.resolve(false);
        }
        const key = courseId + '|' + code;
        if (pending.has(key)) return Promise.resolve(false);
        pending.add(key);

        return sendJson('POST', '/workload/allocations', { course_code: c.code, staff_code: code })
            .then(res => {
                applyMatrix(res.matrix);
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
            .then(res => {
                applyMatrix(res.matrix);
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
            .then(res => {
                applyMatrix(res.matrix);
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
                applyMatrix(res.matrix);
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
                applyMatrix(res.matrix);
                render();
                toast(c.code + ' is now ' + typeLabel(c.type) + (c.type_is_default ? ' (from the timetable)' : ''));
                return true;
            })
            .catch(err => { toast(err.message, 'warning'); render(); return false; })
            .finally(() => pending.delete(key));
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
        const load = loadByCode();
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
            const reason = already ? '' : blockReason(l, c);
            return staffRow(l, {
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

    document.addEventListener('keydown', e => {
        if (e.key !== 'Escape') return;
        if (openDrawerId !== null) closeDrawers();
        else hooks.escape.some(f => f());   // the hours editor (workload_hours.js), then Suggest allocation (workload_suggest.js)
    });

    // What the feature files share (window.WorkloadMatrix): the page's rows,
    // the helpers and the writes, and the hooks above. Split 2026-11-29.
    window.WorkloadMatrix = {
        DATA,
        F,
        applyMatrix,
        assign,
        canEdit,
        courses,
        el,
        esc,
        hrs,
        lecturerBadges,
        move,
        pending,
        render,
        replaceRow,
        sendJson,
        staffByCode,
        toast,
        typeLabel,
        visibleCourses,
        hooks,
    };

    render();
})();
