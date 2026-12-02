// The staff timetable (views/instructor/timetable.php): the person's
// calendar, one week at a time (Phase D), their schedule requests on top, and
// the request panel (views/components/slot_request_panel.php).
//
// The week (StaffWeekModel on the server, GET /timetable/week): their classes
// on teaching days, covers, approved extra sessions, duties, and leave. A day
// that doesn't teach (a break, a holiday, the exams) is greyed with its
// reason. Items that overlap in time sit side by side (lanes), so two classes
// at the same hour are both visible. The mini calendar's 'weekChanged' loads
// another week.
//
// Requests on the grid: a pending one shows on the teaching days of this
// week and later weeks; a rejected one only in the current week; an approved
// one only on its real dates (the week's `extra` items).
//
// Schedule requests:
//   - Click a free cell: the panel opens for a NEW request with that slot.
//     While it is open, more free cells add more slots (× removes one).
//   - Click a request's block: the panel shows THAT request. While it is
//     pending it can be edited (type, slots, weeks, description) or
//     cancelled; once decided it is read only and shows the decision.
// The server checks everything again (TimetableController::scheduleRequest()).
document.addEventListener('DOMContentLoaded', () => {
    const grid = document.getElementById('timetableGrid');
    const svgOverlay = document.getElementById('connectionLines');
    const daysMap = { mon: 2, tue: 3, wed: 4, thu: 5, fri: 6 };   // day -> grid column (Mon = 2)
    const statusColors = { pending: '#f4a261', approved: '#2a9d8f', rejected: '#e63946' };
    const draftColor = '#075985';

    // A session block: while the Assign Staff bar is choosing a session, the
    // click is its own (js/instructor/staff_request.js). Blocks are redrawn
    // per week, so the click is caught on the grid.
    grid.addEventListener('click', e => {
        const block = e.target.closest('.week-item[data-course-code]');
        if (block && window.AssignStaff && window.AssignStaff.isPicking()) {
            window.AssignStaff.pick(block);
        }
    });

    // ---- data from the page -------------------------------------------------
    const readJson = id => {
        const el = document.getElementById(id);
        try { return el ? JSON.parse(el.textContent) : null; } catch (err) { console.error(id, err); return null; }
    };
    const requests = readJson('requestedSlotsData') || [];
    let week = readJson('weekData');            // StaffWeekModel::forStaff(); null: no published term
    const form = readJson('requestFormData');   // null: no published term, no new requests

    // ---- the panel ------------------------------------------------------------
    const panel = document.getElementById('slotRequestPanel');
    const el = {
        title: document.getElementById('reqPanelTitle'),
        badge: document.getElementById('reqStatusBadge'),
        decision: document.getElementById('reqDecision'),
        form: document.getElementById('slotRequestForm'),
        course: document.getElementById('reqCourse'),
        type: document.getElementById('reqType'),
        slots: document.getElementById('reqSlots'),
        slotsHint: document.getElementById('reqSlotsHint'),
        weeks: document.getElementById('reqWeeks'),
        weeksHint: document.getElementById('weeksHint'),
        description: document.getElementById('reqDescription'),
        instructors: document.getElementById('reqInstructors'),
        instructorsGroup: document.getElementById('reqInstructorsGroup'),
        buttons: document.getElementById('reqButtons'),
        submit: document.getElementById('reqSubmitBtn'),
        withdraw: document.getElementById('reqWithdrawBtn'),
    };

    // What the panel is showing: null (closed), or
    //   { request: null | one of `requests`, editable: bool, slots: [{day_of_week, start_hour, duration_hours}] }
    let state = null;

    const option = (value, text) => {
        const o = document.createElement('option');
        o.value = value;
        o.textContent = text;
        return o;
    };
    const hourText = h => `${h}:00`;
    const slotText = s => `${s.day_of_week[0].toUpperCase()}${s.day_of_week.slice(1)} ${hourText(s.start_hour)}`;
    const sameSlot = (a, b) => a.day_of_week === b.day_of_week && a.start_hour === b.start_hour;

    function openPanel(request, firstSlot) {
        const editable = request === null || request.status === 'pending';
        state = {
            request,
            editable,
            slots: request ? request.slots.map(s => ({ ...s })) : [firstSlot],
        };

        el.title.textContent = request ? `${request.course_code} request` : 'Request slots';

        // The course: a new request picks one of theirs; an existing one keeps its own.
        el.course.replaceChildren();
        if (request) {
            el.course.append(option(request.course_code, request.course_code));
        } else {
            form.courses.forEach(c => el.course.append(option(c.code, `${c.code} · ${c.title}`)));
        }
        el.course.disabled = request !== null;

        el.type.replaceChildren();
        Object.entries(form ? form.types : {}).forEach(([value, text]) => el.type.append(option(value, text)));
        if (request && !el.type.querySelector(`option[value="${request.session_type}"]`)) {
            el.type.append(option(request.session_type, request.session_type));   // an old type no longer offered
        }
        el.type.value = request ? request.session_type : 'lecture';

        const left = form ? form.weeksLeft : 0;
        el.weeks.max = Math.max(left, request ? request.weeks : 1);
        el.weeks.value = request ? request.weeks : 1;
        el.weeksHint.textContent = `Up to ${left} (the teaching weeks left this term).`;
        el.description.value = request ? (request.description || '') : '';
        drawInstructors(request ? request.instructors || [] : []);

        // Status and decision (existing requests only). textContent: never HTML.
        el.badge.hidden = request === null;
        el.decision.hidden = true;
        if (request) {
            el.badge.textContent = request.status;
            el.badge.className = `panel-status status-${request.status}`;
            if (request.status !== 'pending') {
                const who = request.decided_by_name ? `${request.decided_by_name} (${request.decided_by})` : 'the Coordinator';
                const when = request.decided_at ? ` on ${request.decided_at.slice(0, 10)}` : '';
                // Approved: where, and from which week (Phase C).
                const where = request.status === 'approved' && request.room_code
                    ? `\nRoom ${request.room_code}, from the week of ${request.starts_on} for ${request.weeks} teaching week${request.weeks === 1 ? '' : 's'}.`
                    : '';
                el.decision.textContent = `${request.status === 'approved' ? 'Approved' : 'Rejected'} by ${who}${when}.`
                    + where
                    + (request.decision_note ? `\nNote: ${request.decision_note}` : '');
                el.decision.hidden = false;
            }
        }

        [el.type, el.weeks, el.description].forEach(f => { f.disabled = !editable; });
        el.buttons.hidden = !editable;
        el.slotsHint.hidden = !editable;
        el.submit.textContent = request ? 'Save changes' : 'Send request';
        el.withdraw.hidden = request === null;

        drawRequests();
        drawSlots();
        panel.classList.add('open');
        panel.setAttribute('aria-hidden', 'false');
    }

    /**
     * The course's instructors as ticks (C2). The list comes with the course
     * (requestFormData); a course with none hides the field.
     */
    function drawInstructors(ticked) {
        const course = form ? form.courses.find(c => c.code === el.course.value) : null;
        const list = course ? course.instructors : ticked.map(code => ({ code, name: code }));
        el.instructors.replaceChildren(...list.map(p => {
            const label = document.createElement('label');
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.value = p.code;
            box.checked = ticked.includes(p.code);
            box.disabled = !(state && state.editable);
            label.append(box, document.createTextNode(` ${p.code} · ${p.name}`));
            return label;
        }));
        el.instructorsGroup.hidden = list.length === 0;
    }

    function closePanel() {
        state = null;
        panel.classList.remove('open');
        panel.setAttribute('aria-hidden', 'true');
        drawRequests();
    }

    // The slot list in the panel and the draft blocks on the grid.
    function drawSlots() {
        el.slots.replaceChildren();
        grid.querySelectorAll('.draft-slot').forEach(d => d.remove());
        if (!state) return;

        state.slots.forEach((s, i) => {
            const li = document.createElement('li');
            const label = document.createElement('span');
            label.textContent = slotText(s);
            const dur = document.createElement('select');
            for (let h = 1; h <= Math.min(3, 17 - s.start_hour); h++) dur.append(option(h, `${h} h`));
            dur.value = s.duration_hours;
            dur.disabled = !state.editable;
            dur.addEventListener('change', () => { s.duration_hours = parseInt(dur.value, 10); drawSlots(); });
            li.append(label, dur);
            if (state.editable) {
                const x = document.createElement('button');
                x.type = 'button';
                x.textContent = '×';
                x.title = 'Remove this slot';
                x.addEventListener('click', () => { state.slots.splice(i, 1); drawSlots(); });
                li.append(x);
            }
            el.slots.append(li);

            // The draft block, where the slot would go.
            const div = document.createElement('div');
            div.className = 'tt-block requested-slot draft-slot';
            div.style.gridColumn = daysMap[s.day_of_week];
            div.style.gridRow = `${s.start_hour - 8 + 2} / span ${s.duration_hours}`;
            div.style.borderColor = draftColor;
            div.style.color = draftColor;
            const p = document.createElement('p');
            p.className = 'tt-block-title';
            p.textContent = state.request ? state.request.course_code : (el.course.value || 'New request');
            div.append(p);
            grid.appendChild(div);
        });
        connect([...grid.querySelectorAll('.draft-slot')], draftColor, '8, 8');
    }

    // ---- the requests on the grid ------------------------------------------
    // ---- the week -------------------------------------------------------------
    const FIRST_HOUR = 8, LAST_HOUR = 19;          // the grid's rows: 8 AM to 7 PM
    const kindText = { duty: 'Duty', extra: 'Extra session', cover: 'Cover' };
    const block = (cls, text) => {
        const p = document.createElement('p');
        p.className = cls;
        p.textContent = text;
        return p;
    };

    /** The requests to show in this week, as items (dated by the week's days). */
    function requestItems() {
        if (!week) return [];
        const thisWeek = week.today >= week.week.from && week.today <= week.week.to;
        const current = week.week.to >= week.today;           // this week or a later one
        const out = [];
        requests.forEach(req => {
            if (state && state.request === req) return;      // the open one shows as draft blocks
            const show = req.status === 'pending' ? current : req.status === 'rejected' ? thisWeek : false;
            if (!show) return;                                // approved: its dated `extra` items
            req.slots.forEach(s => {
                const day = week.days[s.day_of_week];
                if (!day || !day.teaching) return;
                out.push({ kind: 'request', req, day: s.day_of_week, date: day.date,
                           start_hour: s.start_hour, end_hour: s.start_hour + s.duration_hours });
            });
        });
        return out;
    }

    /**
     * Lanes for one day's items: items that overlap (directly or through a
     * chain) form a cluster; each gets the first lane free at its start, and
     * the cluster's lane count divides the column. Sets item.lane / item.lanes.
     */
    function layLanes(items) {
        items.sort((a, b) => a.start_hour - b.start_hour || b.end_hour - a.end_hour);
        let cluster = [], laneEnds = [], clusterEnd = -1;
        const close = () => { cluster.forEach(it => { it.lanes = laneEnds.length; }); cluster = []; laneEnds = []; };
        items.forEach(it => {
            if (it.start_hour >= clusterEnd) close();
            let lane = laneEnds.findIndex(end => end <= it.start_hour);
            if (lane < 0) { lane = laneEnds.length; laneEnds.push(0); }
            laneEnds[lane] = it.end_hour;
            it.lane = lane;
            cluster.push(it);
            clusterEnd = Math.max(clusterEnd, it.end_hour);
        });
        close();
    }

    /** One grid block for an item, placed in its day, hours and lane. */
    function placeBlock(it) {
        const div = document.createElement('div');
        const start = Math.max(it.start_hour, FIRST_HOUR), end = Math.min(it.end_hour, LAST_HOUR);
        div.style.gridColumn = daysMap[it.day];
        div.style.gridRow = `${start - FIRST_HOUR + 2} / span ${Math.max(1, end - start)}`;
        if (it.lanes > 1) {
            div.style.justifySelf = 'start';
            div.style.width = `calc(${100 / it.lanes}% - 2px)`;
            div.style.marginLeft = `${100 * it.lane / it.lanes}%`;
        }
        grid.appendChild(div);
        return div;
    }

    /** Redraws the week: closed days, leave, the items and the requests. */
    function drawWeek() {
        grid.querySelectorAll('.week-item, .tt-day-closed, .requested-slot:not(.draft-slot)').forEach(d => d.remove());
        svgOverlay.replaceChildren();
        if (!week) return;

        // Days: a non-teaching day is greyed with its reason; a leave day too.
        Object.entries(week.days).forEach(([key, day]) => {
            const leave = week.leave[day.date];
            const head = grid.querySelector(`.tt-grid-day-head[data-day-key="${key}"]`);
            if (head) {
                head.classList.toggle('is-closed', !day.teaching);
                head.title = day.why || (leave ? 'On leave' : '');
            }
            if (day.teaching && !leave) return;
            const shade = document.createElement('div');
            shade.className = 'tt-day-closed' + (day.teaching ? ' is-leave' : '');
            shade.style.gridColumn = daysMap[key];
            shade.style.gridRow = `2 / span ${LAST_HOUR - FIRST_HOUR}`;
            const why = day.teaching
                ? `On leave (${leave.reason})` + (leave.time_from ? ` ${leave.time_from}–${leave.time_to}` : '')
                : day.why;
            shade.append(block('tt-day-closed-why', why));
            grid.appendChild(shade);
        });

        // Items + requests, laid out per day.
        const all = week.items.map(it => ({ ...it })).concat(requestItems());
        Object.keys(daysMap).forEach(key => layLanes(all.filter(it => it.day === key)));

        const byRequest = new Map();
        all.forEach(it => {
            const div = placeBlock(it);
            if (it.kind === 'request') {
                const req = it.req, color = statusColors[req.status] || '#9c27b0';
                div.className = `tt-block requested-slot status-${req.status}`;
                div.style.borderColor = color;
                div.style.color = color;
                div.title = `${req.course_code} request (${req.status})`;
                div.append(block('tt-block-title', req.course_code), block('tt-block-description', req.status));
                div.addEventListener('click', () => openPanel(req, null));
                if (!byRequest.has(req)) byRequest.set(req, []);
                byRequest.get(req).push(div);
                return;
            }
            div.className = `tt-block week-item kind-${it.kind}` + (it.kind === 'session' ? ` type-${it.type}` : '')
                + (it.covered_by ? ' is-covered' : '');
            const when = `${it.start_hour}:00–${it.end_hour}:00`;
            // A class shared with a twin course (EN1203 with ENH1303) shows both codes.
            const code = it.with ? `${it.course} / ${it.with}` : it.course;
            div.title = [code, it.title, kindText[it.kind], it.room, when,
                         it.covered_by ? `Covered by ${it.covered_by}` : ''].filter(Boolean).join(' · ');
            div.append(block('tt-block-code', code || kindText[it.kind]));
            div.append(block('tt-block-title', it.title));
            if (it.room) div.append(block('tt-block-room', it.room));
            if (it.covered_by) div.append(block('tt-block-room', `Covered by ${it.covered_by}`));
            if (it.kind === 'session') {
                // For the Assign Staff bar (staff_request.js): which session this is.
                div.dataset.courseCode = it.course;
                div.dataset.dayOfWeek = it.day;
                div.dataset.startHour = it.start_hour;
            }
            if (it.kind === 'extra') {
                const req = requests.find(r => r.request_id === it.request_id);
                if (req) div.addEventListener('click', () => {
                    if (!(window.AssignStaff && window.AssignStaff.isPicking())) openPanel(req, null);
                });
            }
        });
        byRequest.forEach((blocks, req) => connect(blocks, statusColors[req.status] || '#9c27b0', 'none'));
        if (state) connect([...grid.querySelectorAll('.draft-slot')], draftColor, '8, 8');
    }

    // The requests are drawn with the week (lanes need both).
    const drawRequests = drawWeek;

    // Another week picked in the mini calendar: load it. A slower answer for
    // an older pick is dropped.
    let asked = 0;
    const isoLocal = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    document.addEventListener('weekChanged', e => {
        const n = ++asked;
        fetch('/timetable/week?date=' + isoLocal(e.detail.selectedDate), { headers: { Accept: 'application/json' } })
            .then(res => res.json().then(data => ({ ok: res.ok, data })))
            .then(({ ok, data }) => {
                if (n !== asked) return;
                if (!ok || !data.success) throw new Error(data.message || 'Could not load that week.');
                week = data;
                drawWeek();
            })
            .catch(err => { if (n === asked) ttToast.error(err.message); });
    });

    // A line through the centres of one request's blocks (after layout).
    function connect(blocks, color, dash) {
        if (blocks.length < 2) return;
        requestAnimationFrame(() => {
            const d = blocks.map((b, i) =>
                `${i ? 'L' : 'M'} ${b.offsetLeft + b.offsetWidth / 2} ${b.offsetTop + b.offsetHeight / 2}`).join(' ');
            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', d);
            path.setAttribute('stroke', color);
            path.setAttribute('stroke-width', '3');
            path.setAttribute('stroke-dasharray', dash);
            path.setAttribute('fill', 'none');
            path.setAttribute('stroke-linecap', 'round');
            svgOverlay.appendChild(path);
        });
    }

    // ---- free cells ---------------------------------------------------------
    // Panel closed: open a new request with this slot. Panel open and
    // editable: add the slot, or remove it if it is already there.
    grid.querySelectorAll('.tt-cell[data-day-of-week]').forEach(cell => {
        if (!form || form.courses.length === 0) return;   // nothing they could request
        cell.classList.add('tt-cell-requestable');
        cell.title = 'Request this slot';
        cell.addEventListener('click', () => {
            if (window.AssignStaff && window.AssignStaff.isPicking()) return;
            const slot = { day_of_week: cell.dataset.dayOfWeek, start_hour: parseInt(cell.dataset.startHour, 10), duration_hours: 1 };
            if (!state) { openPanel(null, slot); return; }
            if (!state.editable) return;
            const at = state.slots.findIndex(s => sameSlot(s, slot));
            if (at >= 0) state.slots.splice(at, 1);
            else if (state.slots.length < 10) state.slots.push(slot);
            else ttToast.warning('A request can have at most 10 slots.');
            drawSlots();
        });
    });

    // A draft block covers its cell, so clicking it removes the slot.
    grid.addEventListener('click', e => {
        const draft = e.target.closest('.draft-slot');
        if (!draft || !state || !state.editable) return;
        const i = [...grid.querySelectorAll('.draft-slot')].indexOf(draft);
        if (i >= 0) { state.slots.splice(i, 1); drawSlots(); }
    });

    el.course.addEventListener('change', () => { drawSlots(); drawInstructors([]); });   // the draft blocks show the course
    document.getElementById('closePanelBtn').addEventListener('click', closePanel);

    // ---- send ---------------------------------------------------------------
    async function post(url, payload) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(payload),
            });
            const data = await response.json().catch(() => ({}));
            if (response.ok) return true;
            ttToast.error(data.message || 'Could not save. Please try again.');
        } catch (err) {
            console.error(url, err);
            ttToast.error('Could not reach the server. Please try again.');
        }
        return false;
    }

    el.form.addEventListener('submit', async e => {
        e.preventDefault();
        if (!state || !state.editable) return;
        if (state.slots.length === 0) {
            ttToast.warning('Pick at least one slot on the grid.');
            return;
        }
        const payload = {
            session_type: el.type.value,
            for_how_many_weeks: el.weeks.value,
            description: el.description.value,
            slots: state.slots,
            instructors: [...el.instructors.querySelectorAll('input:checked')].map(b => b.value),
        };
        const ok = state.request
            ? await post('/timetable/updateScheduleRequest', { request_id: state.request.request_id, ...payload })
            : await post('/timetable/scheduleRequest', { course_code: el.course.value, ...payload });
        if (ok) window.location.reload();
    });

    el.withdraw.addEventListener('click', async () => {
        if (!state || !state.request) return;
        const sure = await ttConfirm('The Coordinators will no longer see it.', {
            title: 'Cancel this request?',
            confirmText: 'Cancel request',
            cancelText: 'Keep it',
            danger: true,
        });
        if (sure && await post('/timetable/deleteScheduleRequest', { request_id: state.request.request_id })) {
            window.location.reload();
        }
    });

    drawRequests();
});
