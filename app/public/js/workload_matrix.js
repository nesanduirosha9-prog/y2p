// workload_matrix.js — the Workload Matrix screen (/workload/distribution).
//
// Renders everything from the #wmData payload that
// WorkloadController::distribution() emits. No markup in here depends on the
// fixture being fake: when the models land, the same JSON arrives from the
// database and this file does not change.
//
// What it does beyond the spreadsheet it replaces:
//   - two readings of one dataset: by course (the sheet's shape) and by staff
//     (who is doing what), which the sheet cannot show at all;
//   - a staff-load drawer that recomputes the moment you assign or unassign,
//     so the consequence of an allocation is visible while you make it;
//   - assignment from a list sorted lightest-load-first, so the fair choice is
//     the default choice rather than something you work out by eye;
//   - "needs attention" derived from the data (under-staffed, overloaded,
//     inactive staff still allocated) instead of hand-coloured red cells.
//
// Saving: every change goes through assign() / unassign() / move(), which
// send it to coordinator/AllocationsController with fetch() and change the
// page's copy of the data only AFTER the server says yes. The browser still
// checks blockReason() first, for instant feedback, but the server re-checks
// everything and its answer (and its message, on a refusal) is what counts.
// One row per course: the rows come from the officer's timetable (see
// CourseWorkloadModel::courses()), so a row's id is simply its course code.
//
// "Suggest allocation" (suggestPlan()) first proposes people for every course
// below its target, then moves that even out the load. It is advice worked out
// here in the browser; each Apply is a normal assign/move, re-checked by the
// server.
(function () {
    const root = document.getElementById('wmPage');
    const dataEl = document.getElementById('wmData');
    if (!root || !dataEl) return;

    const DATA = JSON.parse(dataEl.textContent);
    const canEdit = DATA.canEdit === true;

    // Course rows are mutated in place by assign/unassign/move/setTarget. _id
    // is the course code, the same value the endpoints take.
    const courses = DATA.courses.map(c => Object.assign({ _id: c.code }, c));
    const staffByCode = {};
    DATA.staff.forEach(s => { staffByCode[s.code] = s; });

    const SESSION_TYPES = DATA.sessionTypes;
    const DEFAULT_TARGET = DATA.defaultTarget;

    // Load thresholds, in weekly hours. Derived from the median so the bands
    // stay meaningful whatever the department's size.
    const BAND = { light: 0.6, heavy: 1.25, overload: 1.5 };

    const BAND_LABEL = { over: 'Overloaded', heavy: 'Heavy', ok: 'Balanced', under: 'Under-used' };

    const state = { view: 'course', search: '', year: 'all', program: 'all', sessionType: 'all', staff: null };

    // ---------------------------------------------------------------- helpers
    const el = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, m => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]
    ));
    const typeLabel = k => SESSION_TYPES[k] || k;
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

    /** Recompute every staff member's load from the current allocations. */
    function computeLoad() {
        const load = {};
        DATA.staff.forEach(s => {
            load[s.code] = { code: s.code, name: s.name, active: s.active, paused: s.paused, courses: 0, hours: 0 };
        });
        courses.forEach(c => {
            c.instructors.forEach(code => {
                if (load[code]) {
                    load[code].courses++;
                    load[code].hours += Number(c.hours) || 0;
                }
            });
        });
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

    /** Median weekly hours across active staff — the reference the bands are cut from. */
    function medianLoad(load) {
        return median(Object.values(load).filter(l => l.active).map(l => l.hours));
    }

    /**
     * Why this person may not take this course, or '' if they may. The one
     * rule behind both the drawer's disabled buttons and assign()'s guard, so
     * the two cannot disagree. A timetable-clash check belongs here too once
     * sessions are modelled. Advisory only — the server must re-check.
     */
    function blockReason(l, c, med) {
        if (c.has_sessions === false) return 'Course has no timetable sessions';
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
        if (c.has_sessions === false) {
            out.push('No timetable sessions this semester');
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
    function visibleCourses() {
        const q = state.search.trim().toLowerCase();
        return courses.filter(c => {
            if (state.year !== 'all' && String(c.year) !== state.year) return false;
            if (state.program !== 'all' && c.program !== state.program) return false;
            if (state.sessionType !== 'all' && c.session_type !== state.sessionType) return false;
            if (state.staff && !c.instructors.includes(state.staff)) return false;
            if (q) {
                const hay = (c.code + ' ' + c.name + ' ' + c.lecturer + ' ' + c.lecturer_name + ' ' +
                    c.program + ' ' + typeLabel(c.session_type) + ' ' + c.instructors.join(' ')).toLowerCase();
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
                    <span class="wm-cand-meta">${l.courses} course${l.courses === 1 ? '' : 's'} · ${l.hours}h/week${opts.reason ? ' · <b>' + esc(opts.reason) + '</b>' : ''}</span>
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

        el('wmLoadSub').textContent = all.length + ' staff · median ' + med.toFixed(1) + 'h/week';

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

    function renderCourseView(list, load, med) {
        el('wmThead').innerHTML = `
            <tr>
                <th style="width:120px;">Course</th>
                <th style="min-width:190px;">Title</th>
                <th style="width:120px;">Scope</th>
                <th style="width:150px;">Lecturer in-charge</th>
                <th style="width:150px;">Session type</th>
                <th style="min-width:300px;">Assigned staff</th>
                <th style="width:120px;text-align:right;">Status</th>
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
                    title: (s ? s.name : code) + (l ? ' — ' + l.hours + 'h/week' : '') + (note ? ' · ' + note : '') + (why ? ' · ' + why : ''),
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
                    <td>${codeBadge(c.lecturer, 'lecturer', { title: c.lecturer_name })}</td>
                    <td>
                        <span class="wm-duty-type">${esc(typeLabel(c.session_type))}</span>
                        <span class="wm-hours-note">${esc(c.hours)}h/wk</span>
                    </td>
                    <td>
                        <div class="wm-instructors-list">
                            ${chips || '<span class="wm-none">None assigned</span>'}
                            ${canEdit ? `<button type="button" class="wm-add-chip" data-add="${esc(c._id)}" title="Assign staff to ${esc(c.code)}"><i class="fa-solid fa-plus"></i></button>` : ''}
                        </div>
                    </td>
                    <td style="text-align:right;">
                        ${issues.length
                            ? `<span class="pill pill-danger" title="${esc(issues.join(' · '))}">${short ? esc(c.instructors.length + '/' + c.target) : 'Check'}</span>`
                            : `<span class="pill pill-active">${esc(c.instructors.length + '/' + c.target)}</span>`}
                    </td>
                </tr>`;
        }).join('');
    }

    function renderStaffView(list, load, med) {
        // Invert the visible courses into one row per staff member. This is the
        // reading the spreadsheet cannot produce — it only has the course axis.
        const byStaff = {};
        Object.values(load).forEach(l => { byStaff[l.code] = { load: l, rows: [] }; });
        list.forEach(c => {
            c.instructors.forEach(code => {
                if (byStaff[code]) byStaff[code].rows.push(c);
            });
        });

        const q = state.search.trim().toLowerCase();
        const rows = Object.values(byStaff)
            .filter(x => x.rows.length > 0 || (!q && state.staff === null))
            .filter(x => !state.staff || x.load.code === state.staff)
            .sort((a, b) => b.load.hours - a.load.hours);

        el('wmThead').innerHTML = `
            <tr>
                <th style="width:190px;">Staff member</th>
                <th style="width:120px;">Load</th>
                <th style="width:110px;">Status</th>
                <th style="min-width:380px;">Allocated to</th>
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

            return `
                <tr class="wm-data-row">
                    <td>
                        <div class="wm-staff-identity">
                            ${codeBadge(l.code, 'staff')}
                            <span class="wm-staff-name">${esc(l.name)}</span>
                        </div>
                    </td>
                    <td>
                        <div class="wm-staff-load band-${band}">
                            <strong>${l.hours}h</strong>
                            <span>${l.courses} course${l.courses === 1 ? '' : 's'}</span>
                        </div>
                    </td>
                    <td>${status}</td>
                    <td>
                        <div class="wm-instructors-list">
                            ${x.rows.map(c => codeBadge(c.code, 'course', {
                                title: c.name + ' — ' + typeLabel(c.session_type) + ', ' + c.hours + 'h/week',
                                inner: canEdit ? `<button type="button" class="wm-chip-x" data-remove="${esc(c._id)}|${esc(l.code)}" title="Remove from ${esc(c.code)}" aria-label="Remove from ${esc(c.code)}">&times;</button>` : '',
                            })).join('') || '<span class="wm-none">No allocations</span>'}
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

        let count;
        if (state.view === 'staff') {
            count = renderStaffView(list, load, med);
        } else {
            renderCourseView(list, load, med);
            count = list.length;
        }

        el('wmEmpty').hidden = count > 0;
        const filtered = state.search || state.year !== 'all' || state.program !== 'all' ||
            state.sessionType !== 'all' || state.staff;
        el('wmClearFilters').hidden = !filtered;
        el('wmResultCount').textContent = filtered
            ? `Showing ${count} of ${courses.length} allocations`
            : `${courses.length} allocations`;

        if (state.staff) {
            el('wmResultCount').textContent += ' · filtered to ' + state.staff;
        }
    }

    // ------------------------------------------------------------- mutations
    // Everything that changes an allocation goes through these three, so there
    // is exactly one place for the request and its failure handling. Each one:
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

    /** Tells the History tab (js/workload_history.js) about a course change. */
    function announce(c, code, how) {
        document.dispatchEvent(new CustomEvent('wm:changed', { detail: {
            kind: 'course',
            date: DATA.today,
            week: DATA.today,
            staff: code,
            course: c.code,
            course_name: c.name,
            lecturer: c.lecturer,
            lecturer_name: c.lecturer_name,
            title: typeLabel(c.session_type),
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

        el('wmDrawerSub').textContent = typeLabel(c.session_type) + ' · ' +
            c.instructors.length + ' of ' + c.target + ' assigned · ' + c.hours + 'h per person';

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
    //     (blockReason(), the rule the server enforces too). Rounds stop when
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
    let plan = { steps: [], unfilled: [] };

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
                .filter(c => c.has_sessions && missing(c) > 0)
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
            .filter(c => c.has_sessions && missing(c) > 0)
            .map(c => ({ course: c._id, missing: missing(c) }));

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
                const theirs = courses.filter(c => c.has_sessions && c.instructors.includes(from.code) && onCourse[c._id].has(from.code));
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

        return { steps, unfilled };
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
                        <span class="wm-balance-type">${esc(typeLabel(c.session_type))} · ${esc(c.hours)}h</span>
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
        }).join('');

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
    el('wmSessionType').addEventListener('change', e => { state.sessionType = e.target.value; render(); });

    el('wmClearFilters').addEventListener('click', () => {
        Object.assign(state, { search: '', year: 'all', program: 'all', sessionType: 'all', staff: null });
        el('wmSearch').value = '';
        el('wmYear').value = 'all';
        el('wmProgram').value = 'all';
        el('wmSessionType').value = 'all';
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
            unassign(courseId, code);
            return;
        }
        const add = e.target.closest('[data-add]');
        if (add) openDrawer(add.dataset.add);
    });

    el('wmDrawerBody').addEventListener('click', e => {
        // assign/unassign now wait for the server, so redraw the drawer only
        // once they have finished; redrawing straight away would show the old
        // state. renderDrawer() itself does nothing if the drawer was closed.
        const addBtn = e.target.closest('[data-drawer-add]');
        if (addBtn && drawerCourse) { assign(drawerCourse._id, addBtn.dataset.drawerAdd).then(renderDrawer); return; }
        const rmBtn = e.target.closest('[data-drawer-remove]');
        if (rmBtn && drawerCourse) { unassign(drawerCourse._id, rmBtn.dataset.drawerRemove).then(renderDrawer); }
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
            const btn = el('wmBalanceApplyAll');
            btn.disabled = true;
            const todo = plan.steps.filter(st => !st.done);
            let applied = 0;
            todo.reduce(
                (chain, st) => chain.then(ok => ok ? applyStep(st).then(saved => { if (saved) applied++; return saved; }) : false),
                Promise.resolve(true)
            ).then(allSaved => {
                toast(allSaved ? 'Applied all ' + applied + ' suggestions.' : 'Applied ' + applied + ' of ' + todo.length + '; stopped at the first refusal.', allSaved ? 'success' : 'warning');
                renderSuggestions();
            });
        });
    }

    document.addEventListener('keydown', e => {
        if (e.key !== 'Escape') return;
        if (openDrawerId !== null) closeDrawers();
        else if (balanceBtn && !el('wmBalanceModal').hidden) el('wmBalanceModal').hidden = true;
    });

    render();
})();
