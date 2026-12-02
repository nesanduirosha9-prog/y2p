// The staff timetable (views/instructor/timetable.php): the person's own
// sessions, their schedule requests on top, and the request panel
// (views/components/slot_request_panel.php).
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
    // click is its own (js/instructor/staff_request.js). Otherwise nothing.
    document.querySelectorAll('.tt-block').forEach(block => {
        block.addEventListener('click', function () {
            if (window.AssignStaff && window.AssignStaff.isPicking()) {
                window.AssignStaff.pick(this);
            }
        });
    });

    // ---- data from the page -------------------------------------------------
    const readJson = id => {
        const el = document.getElementById(id);
        try { return el ? JSON.parse(el.textContent) : null; } catch (err) { console.error(id, err); return null; }
    };
    const requests = readJson('requestedSlotsData') || [];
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

        // Status and decision (existing requests only). textContent: never HTML.
        el.badge.hidden = request === null;
        el.decision.hidden = true;
        if (request) {
            el.badge.textContent = request.status;
            el.badge.className = `panel-status status-${request.status}`;
            if (request.status !== 'pending') {
                const who = request.decided_by_name ? `${request.decided_by_name} (${request.decided_by})` : 'the Coordinator';
                const when = request.decided_at ? ` on ${request.decided_at.slice(0, 10)}` : '';
                el.decision.textContent = `${request.status === 'approved' ? 'Approved' : 'Rejected'} by ${who}${when}.`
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
    function drawRequests() {
        grid.querySelectorAll('.requested-slot:not(.draft-slot)').forEach(d => d.remove());
        svgOverlay.replaceChildren();

        requests.forEach(req => {
            // The request open in the panel shows as draft blocks instead.
            if (state && state.request === req) return;
            const color = statusColors[req.status] || '#9c27b0';
            const blocks = req.slots.map(s => {
                const div = document.createElement('div');
                div.className = `tt-block requested-slot status-${req.status}`;
                div.style.gridColumn = daysMap[s.day_of_week];
                div.style.gridRow = `${s.start_hour - 8 + 2} / span ${s.duration_hours}`;
                div.style.borderColor = color;
                div.style.color = color;
                div.title = `${req.course_code} request (${req.status})`;
                const code = document.createElement('p');
                code.className = 'tt-block-title';
                code.textContent = req.course_code;
                const desc = document.createElement('p');
                desc.className = 'tt-block-description';
                desc.textContent = req.status;
                div.append(code, desc);
                div.addEventListener('click', () => openPanel(req, null));
                grid.appendChild(div);
                return div;
            });
            connect(blocks, color, 'none');
        });
        if (state) connect([...grid.querySelectorAll('.draft-slot')], draftColor, '8, 8');
    }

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

    el.course.addEventListener('change', drawSlots);   // the draft blocks show the course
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
