// duty_request_panel.js — the "Assign Staff" panel on the staff timetable:
// ask the Workload Coordinator for support staff for one timetable session.
// (Part 1. The panel's markup is views/components/staff_assign_panel.php; the
// timetable page, js/instructor/timetable.js, opens it with
// DutyRequestPanel.open({courseCode, dayOfWeek, startHour}) when a session is
// clicked in assign mode.)
//
//   GET    /workload/requests/session?course=&day=&start=   what to show
//   POST   /workload/requests                               send a request
//   DELETE /workload/requests/{id}                          withdraw one
// (instructor\DutyRequestsController). The server checks everything: a
// course's lecturers send in their own name, its instructors on behalf of
// the lecturer in charge, and anyone else is refused (its message is shown).
//
// The panel shows: who the request is in the name of, "your requests for this
// course" (status; who was allocated or why it was rejected; Withdraw while
// pending, after an "Are you sure?"), and the form: what for (category), title,
// the session's dates to tick, people needed, people to ask for by name (with
// "free"/"busy" at this time every week), a note.
(function () {
    const panel = document.getElementById('staffAssignPanel');
    if (!panel || !document.getElementById('dreqDates')) return;

    const el = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, m => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]
    ));
    const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    // '2026-11-30' -> 'Mon 30 Nov' (built from the parts: no time-zone shift)
    const pretty = iso => { const [y, m, d] = iso.split('-').map(Number); const dt = new Date(y, m - 1, d);
        return DAYS[dt.getDay()] + ' ' + d + ' ' + MONTHS[m - 1]; };
    const hour = h => (h % 12 === 0 ? 12 : h % 12) + ':00 ' + (h >= 12 ? 'PM' : 'AM');
    const STATUS = { pending: 'Waiting', approved: 'Approved', rejected: 'Rejected', cancelled: 'Withdrawn' };
    const DAY_NAMES = { mon: 'Monday', tue: 'Tuesday', wed: 'Wednesday', thu: 'Thursday', fri: 'Friday' };

    let current = null;   // the session asked about: {courseCode, dayOfWeek, startHour}
    let data = null;      // the server's answer for it
    let sending = false;

    /** Sends JSON; resolves with the answer, or rejects with the server's message. */
    function send(method, url, body) {
        return fetch(url, {
            method: method,
            headers: { 'Content-Type': 'application/json' },
            body: body ? JSON.stringify(body) : undefined,
        })
            .then(res => res.json().catch(() => ({})).then(d => ({ ok: res.ok, data: d })))
            .then(r => {
                if (!r.ok || !r.data.success) throw new Error(r.data.message || 'Something went wrong. Please try again.');
                return r.data;
            });
    }

    /** Opens the panel for one session and loads what to show. */
    function open(session) {
        current = session;
        el('staffPanelSessionLabel').textContent = session.courseCode + ' — loading…';
        el('dreqMine').innerHTML = '';
        el('dreqError').hidden = true;
        panel.classList.add('open');
        load();
    }

    function load() {
        const q = 'course=' + encodeURIComponent(current.courseCode) + '&day=' + encodeURIComponent(current.dayOfWeek) +
            '&start=' + encodeURIComponent(current.startHour);
        return send('GET', '/workload/requests/session?' + q)
            .then(d => { data = d; render(); })
            .catch(err => {
                data = null;
                el('staffPanelSessionLabel').textContent = current.courseCode;
                el('dreqMine').innerHTML = '';
                el('dreqError').textContent = err.message;
                el('dreqError').hidden = false;
                el('dreqSend').disabled = true;
            });
    }

    function render() {
        const s = data.session;
        el('staffPanelSessionLabel').textContent = s.course + ' ' + s.course_name + ' · ' +
            DAY_NAMES[s.day] + 's ' + hour(s.start_hour) + ' – ' + hour(s.start_hour + s.duration_hours) +
            (s.room ? ' · ' + s.room : '');

        el('dreqOnBehalf').hidden = !data.on_behalf;
        el('dreqOnBehalf').textContent = data.on_behalf
            ? 'You are an instructor of ' + s.course + ', so this is sent on behalf of the lecturer in charge, ' +
              data.lecturer.code + ' — ' + data.lecturer.name + '. They are told too.'
            : '';

        // Your requests for this course, newest first.
        el('dreqMine').innerHTML = data.mine.length ? '<p class="dreq-section">Your requests for ' + esc(s.course) + '</p>' +
            data.mine.map(r => `
                <div class="dreq-req">
                    <div class="dreq-req-head">
                        <strong>${esc(r.duty)}</strong>
                        <span class="dreq-status dreq-status-${esc(r.status)}">${esc(STATUS[r.status] || r.status)}</span>
                    </div>
                    <div class="dreq-req-sub">${esc((data.categories[r.category] || '') + ' · ' + r.dates.map(pretty).join(', ') + ' · ' + r.headcount + ' people')}</div>
                    ${r.status === 'approved' && r.allocated.length ? `<div class="dreq-req-sub">Allocated: ${esc(r.allocated.join(', '))}</div>` : ''}
                    ${r.status === 'rejected' && r.decision_note ? `<div class="dreq-req-sub">Why: ${esc(r.decision_note)}</div>` : ''}
                    ${r.sent_by !== r.requester ? `<div class="dreq-req-sub">Sent by ${esc(r.sent_by)} for ${esc(r.requester)}</div>` : ''}
                    ${r.status === 'pending' ? `<button type="button" class="dreq-cancel" data-withdraw="${esc(r.id)}">Withdraw</button>` : ''}
                </div>`).join('') : '';

        // The form, with the session's defaults.
        el('dreqCategory').innerHTML = Object.keys(data.categories).map(k =>
            `<option value="${esc(k)}"${k === data.category ? ' selected' : ''}>${esc(data.categories[k])}</option>`).join('');
        el('dreqName').value = data.title;
        el('dreqDates').innerHTML = data.dates.length
            ? data.dates.map((d, i) => `<label class="dreq-date"><input type="checkbox" value="${esc(d)}"${i === 0 ? ' checked' : ''}> ${esc(pretty(d))}</label>`).join('')
            : '<span class="dreq-hint">This session has no more dates this semester.</span>';
        el('dreqHeadcount').value = 2;
        el('dreqStaffSearch').value = '';
        el('staffAssignDescription').value = '';
        renderStaff();
        el('dreqError').hidden = true;
        el('dreqSend').disabled = data.dates.length === 0;
    }

    /** The people to ask for by name, filtered by the search box; ticks are kept. */
    function renderStaff() {
        const ticked = new Set([...el('staffListContainer').querySelectorAll('input:checked')].map(cb => cb.value));
        const q = el('dreqStaffSearch').value.trim().toLowerCase();
        el('staffListContainer').innerHTML = data.staff
            .filter(p => ticked.has(p.code) || !q || (p.code + ' ' + p.name).toLowerCase().includes(q))
            .map(p => `
                <label class="staff-item">
                    <input type="checkbox" value="${esc(p.code)}"${ticked.has(p.code) ? ' checked' : ''}>
                    <span class="staff-name"><strong>${esc(p.code)}</strong> ${esc(p.name)}</span>
                    ${p.free ? '<span class="staff-free">free</span>' : '<span class="staff-busy">busy</span>'}
                </label>`).join('') || '<p class="dreq-hint" style="padding: 8px 12px;">Nobody matches.</p>';
    }

    // Send: everything goes to the server, which checks it and answers.
    el('staffAssignForm').addEventListener('submit', e => {
        e.preventDefault();
        if (!data || sending) return;
        const body = {
            course_code: data.session.course,
            day_of_week: data.session.day,
            start_hour:  data.session.start_hour,
            category:    el('dreqCategory').value,
            title:       el('dreqName').value.trim(),
            dates:       [...el('dreqDates').querySelectorAll('input:checked')].map(cb => cb.value),
            headcount:   Number(el('dreqHeadcount').value),
            staff:       [...el('staffListContainer').querySelectorAll('input:checked')].map(cb => cb.value),
            note:        el('staffAssignDescription').value.trim(),
        };
        sending = true;
        el('dreqSend').disabled = true;
        el('dreqError').hidden = true;
        send('POST', '/workload/requests', body)
            .then(() => {
                ttToast.success('Request sent to the Workload Coordinator.');
                return load();          // it now shows under "Your requests"
            })
            .catch(err => {
                el('dreqError').textContent = err.message;
                el('dreqError').hidden = false;
            })
            .finally(() => { sending = false; if (data) el('dreqSend').disabled = data.dates.length === 0; });
    });

    // Withdraw a pending request, after "Are you sure?".
    el('dreqMine').addEventListener('click', e => {
        const btn = e.target.closest('[data-withdraw]');
        if (!btn) return;
        ttConfirm('The Workload Coordinator will no longer see it.', { title: 'Withdraw this request?', confirmText: 'Withdraw', danger: true })
            .then(ok => {
                if (!ok) return;
                send('DELETE', '/workload/requests/' + encodeURIComponent(btn.dataset.withdraw))
                    .then(() => { ttToast.success('Request withdrawn.'); return load(); })
                    .catch(err => ttToast.error(err.message));
            });
    });

    el('dreqStaffSearch').addEventListener('input', renderStaff);

    window.DutyRequestPanel = { open: open };
})();
