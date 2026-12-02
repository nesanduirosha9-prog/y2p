// session_requests.js: the staff's schedule requests (extra weekly sessions,
// sent from their Timetable tab) waiting in the Duties tab, Phase C.
// Approve opens a drawer: pick the start week, and the server lists the rooms
// of the right kind with their seats, free or why not
// (GET /workload/schedule-requests/{id}/rooms); Approve sends the pick. Reject
// asks for a reason. Every rule is checked again on the server
// (ScheduleRequestModel); this only draws its answers.
// Phase C2: approving also asks how many people each session needs, and
// every week becomes a duty on the board. Fill on one of those duties opens
// the suggestion drawer here (GET /workload/duties/{id}/suggest): the course's
// instructors first, free people only, ticked up to the places open; Confirm
// saves the ticks for this week or every remaining week (…/confirm).
// Uses scheduler.js's helpers through window.DutyScheduler, so it loads after
// it (and after duty_requests.js: the tab badge adds both counts).
(function () {
    const DS = window.DutyScheduler;
    if (!DS) return;   // not the Coordinator's Duties tab
    const { DATA, act, applyServer, closeModal, dayName, el, esc, openModal, pending, prettyDate, render, sendJson } = DS;

    let list = (DATA.sessionRequests || []).map(r => Object.assign({}, r));
    const TYPES = { lecture: 'Lecture', tutorial: 'Tutorial', practical: 'Practical', lab: 'Lab' };
    const weeksText = n => n + ' week' + (n === 1 ? '' : 's');

    function renderList() {
        el('sessionRequestsBody').innerHTML = list.map(r => `
            <tr>
                <td>${codeBadge(r.requester, 'staff', { title: r.requester_name })}</td>
                <td>
                    ${codeBadge(r.course, 'course', { title: r.course_name })}
                    <span class="sched-req-cat">${esc(TYPES[r.session_type] || r.session_type)}</span>
                    <p class="page-head-sub" style="margin:2px 0 0;">${esc(r.course_name)} · Year ${esc(r.year)}</p>
                    ${r.staff.length ? `<p class="page-head-sub" style="margin:2px 0 0;">Instructors named: ${esc(r.staff.map(p => p.code).join(', '))}</p>` : ''}
                    ${r.description ? `<p class="sched-req-note">${esc(r.description)}</p>` : ''}
                </td>
                <td>
                    <div class="duty-item-slots">${r.slots.map(s => `<span class="slot-tag">${esc(s.label)}</span>`).join('')}</div>
                </td>
                <td>${esc(weeksText(r.weeks))}</td>
                <td>${r.students === null ? '<span class="page-head-sub">not entered</span>' : esc(r.students)}</td>
                <td style="text-align:right;white-space:nowrap;">
                    <button type="button" class="btn-secondary-sm" data-sess-approve="${esc(r.id)}">Approve…</button>
                    <button type="button" class="btn-ghost sched-reject-btn" data-sess-reject="${esc(r.id)}">Reject</button>
                </td>
            </tr>`).join('');

        el('sessionRequestsCard').hidden = list.length === 0;
        el('sessionRequestsCount').textContent = list.length;
        // The tab badge: duty requests + session requests.
        const total = (DS.dutyRequestCount ? DS.dutyRequestCount() : 0) + list.length;
        el('requestsTabCount').hidden = total === 0;
        el('requestsTabCount').textContent = total;
    }

    /** Drops a decided request from the list and redraws everything (the badge counts it). */
    function drop(id) {
        list = list.filter(r => r.id !== id);
        render();
    }

    // ------------------------------------------------------------- approve
    let approving = null;    // the request the drawer is open for
    let room = null;         // the room picked

    function openApprove(id) {
        approving = list.find(r => r.id === id) || null;
        if (!approving) return;
        const r = approving;
        el('sessApproveSub').textContent = r.course + ' ' + (TYPES[r.session_type] || r.session_type).toLowerCase()
            + ' · ' + r.slots.map(s => s.label).join(', ') + ' · from ' + r.requester;
        // People needed: a lecture is taught by the requester (0); a
        // practical or tutorial starts at the instructors it named.
        const named = r.staff.length;
        el('sessApproveNeed').min = named;
        el('sessApproveNeed').value = named;
        el('sessApproveNeedRow').hidden = r.session_type === 'lecture' && named === 0;
        el('sessApproveNeedHint').textContent = (named ? 'At least the ' + named + ' named (' + r.staff.map(p => p.code).join(', ') + '), who go on every week. ' : '')
            + "Each week becomes a duty on the board. Fill there suggests the course's instructors first; nobody else is put on until you confirm.";
        el('sessApproveWeek').innerHTML = r.start_weeks.map(w =>
            `<option value="${esc(w.monday)}">Week ${esc(w.number)} · ${esc(prettyDate(w.monday))}${w.runs < r.weeks ? ' (only ' + esc(weeksText(w.runs)) + ' left)' : ''}</option>`
        ).join('');
        openModal('sessApproveModal');
        loadRooms();
    }

    /** Asks the server for the start week picked: its dates and the rooms. */
    function loadRooms() {
        const r = approving;
        room = null;
        el('sessApproveConfirm').disabled = true;
        el('sessApproveRooms').innerHTML = '<p class="page-head-sub">Checking the rooms…</p>';
        el('sessApproveDates').textContent = '—';
        const week = el('sessApproveWeek').value;
        fetch('/workload/schedule-requests/' + encodeURIComponent(r.id) + '/rooms?starts_on=' + encodeURIComponent(week))
            .then(res => res.json().then(data => ({ ok: res.ok, data })))
            .then(({ ok, data }) => {
                if (approving !== r) return;              // closed or another one opened meanwhile
                if (!ok || !data.success) throw new Error(data.message || 'Could not check the rooms.');
                const dates = data.dates || [];
                el('sessApproveDates').textContent = dates.length
                    ? dates.length + ' session' + (dates.length === 1 ? '' : 's') + ': ' + dates.map(prettyDate).join(', ')
                    : 'No session falls on a teaching day from this week.';
                const rooms = data.rooms || [];
                el('sessApproveRooms').innerHTML = rooms.length ? rooms.map(o => `
                    <label class="sess-room${o.free ? '' : ' is-taken'}" title="${esc(o.why || 'Free for every session')}">
                        <input type="radio" name="sessRoom" value="${esc(o.code)}" ${o.free ? '' : 'disabled'}>
                        <strong>${esc(o.code)}</strong>
                        <span>${o.type === 'lab' ? 'Lab' : 'Hall'} · ${esc(o.capacity)} seats</span>
                        ${o.free ? '' : `<small>${esc(o.why)}</small>`}
                    </label>`).join('')
                    : '<p class="page-head-sub">No room of this kind has a seat for every student.</p>';
            })
            .catch(err => {
                el('sessApproveRooms').innerHTML = '';
                ttToast.error(err.message);
            });
    }

    function sendApprove() {
        const r = approving;
        if (!r || !room || pending.has('sessApprove')) return;
        pending.add('sessApprove');
        sendJson('POST', '/workload/schedule-requests/' + encodeURIComponent(r.id) + '/approve',
            { room_code: room, starts_on: el('sessApproveWeek').value, headcount: Number(el('sessApproveNeed').value) || 0 })
            .then(data => {
                closeModal('sessApproveModal');
                approving = null;
                // Its weeks go on the board (duties) and into Who's free at once.
                applyServer(data);
                DATA.extraSessions = (DATA.extraSessions || []).concat(data.extra || []);
                drop(r.id);
                const n = (data.duties || []).length;
                ttToast.success('Approved: ' + r.course + ' in ' + room + ', ' + n + ' session' + (n === 1 ? '' : 's') + ' on the board. ' + r.requester + ' has been told.');
            })
            .catch(err => {
                ttToast.error(err.message);
                if (approving === r) loadRooms();     // a room may have been taken meanwhile: show the rooms again
            })
            .finally(() => pending.delete('sessApprove'));
    }

    // -------------------------------------------------------------- reject
    let rejecting = null;

    function openReject(id) {
        rejecting = list.find(r => r.id === id) || null;
        if (!rejecting) return;
        el('sessRejectSub').textContent = rejecting.course + ' · ' + rejecting.slots.map(s => s.label).join(', ') + ' · from ' + rejecting.requester;
        el('sessRejectNote').value = '';
        openModal('sessRejectModal');
        el('sessRejectNote').focus();
    }

    function sendReject() {
        const r = rejecting;
        const note = el('sessRejectNote').value.trim();
        if (!r || pending.has('sessReject')) return;
        if (note === '') { ttToast.error('Say why, so the requester knows.'); return; }
        pending.add('sessReject');
        sendJson('POST', '/workload/schedule-requests/' + encodeURIComponent(r.id) + '/reject', { note })
            .then(() => {
                closeModal('sessRejectModal');
                rejecting = null;
                drop(r.id);
                ttToast.success('Rejected: ' + r.requester + ' has been told.');
            })
            .catch(err => ttToast.error(err.message))
            .finally(() => pending.delete('sessReject'));
    }

    // ------------------------------------------------- fill an extra session
    let filling = null;      // the duty the drawer is open for

    function openFill(id) {
        const d = DS.duties().find(x => x.id === id);
        if (!d) return;
        filling = d;
        el('sessFillSub').textContent = d.course + ' ' + d.duty.toLowerCase() + ' · ' + dayName(d.date) + ' ' + prettyDate(d.date)
            + (d.room ? ' · ' + d.room : '') + ' · taught by ' + d.requester;
        el('sessFillHint').textContent = 'Checking who is free…';
        el('sessFillPeople').innerHTML = '';
        el('sessFillConfirm').disabled = true;
        openModal('sessFillModal');
        fetch('/workload/duties/' + encodeURIComponent(id) + '/suggest')
            .then(res => res.json().then(data => ({ ok: res.ok, data })))
            .then(({ ok, data }) => {
                if (filling !== d) return;
                if (!ok || !data.success) throw new Error(data.message || 'Could not get a suggestion.');
                drawFill(data);
            })
            .catch(err => { el('sessFillHint').textContent = ''; ttToast.error(err.message); });
    }

    /** The people free this week, best first; the first `need` ticked. */
    function drawFill(data) {
        el('sessFillHint').textContent = data.people.length
            ? data.need + ' place' + (data.need === 1 ? '' : 's') + " open. Only people free for this week's session are listed; the course's instructors come first. Nothing is saved until you confirm."
            : "Nobody is free for this week's session.";
        el('sessFillPeople').dataset.need = data.need;
        el('sessFillPeople').innerHTML = data.people.map(p => `
            <label class="sess-room" title="${esc(p.name)}">
                <input type="checkbox" name="sessFillWho" value="${esc(p.code)}" ${data.picked.includes(p.code) ? 'checked' : ''}>
                <strong>${esc(p.code)}</strong>
                <span>${p.course ? "Course's instructor · " : ''}${esc(p.duties)} dut${p.duties === 1 ? 'y' : 'ies'} that week</span>
                <small${p.weeks_free < data.weeks ? '' : ' class="is-all"'}>Free in ${esc(p.weeks_free)} of ${esc(data.weeks)} remaining week${data.weeks === 1 ? '' : 's'}</small>
            </label>`).join('');
        el('sessFillScope').hidden = data.weeks < 2;
        el('sessFillSeriesLabel').textContent = 'This and the remaining ' + (data.weeks - 1) + ' session' + (data.weeks === 2 ? '' : 's') + ' (anyone not free in a week is skipped there)';
        el('sessFillScope').querySelector('input[value="one"]').checked = true;
        checkFill();
    }

    /** Confirm needs 1 to `need` ticks. */
    function checkFill() {
        const need = Number(el('sessFillPeople').dataset.need) || 0;
        const n = el('sessFillPeople').querySelectorAll('input:checked').length;
        el('sessFillConfirm').disabled = n === 0 || n > need;
        el('sessFillConfirm').textContent = n > need ? 'Only ' + need + ' place' + (need === 1 ? '' : 's') : 'Confirm';
    }

    function sendFill() {
        const d = filling;
        if (!d) return;
        const codes = [...el('sessFillPeople').querySelectorAll('input:checked')].map(b => b.value);
        const picked = el('sessFillScope').querySelector('input:checked');
        const scope = el('sessFillScope').hidden || !picked ? 'one' : picked.value;
        act('confirm|' + d.id, 'POST', '/workload/duties/' + encodeURIComponent(d.id) + '/confirm', { codes, scope }, data => {
            closeModal('sessFillModal');
            filling = null;
            ttToast.success(codes.join(', ') + ' put on ' + (scope === 'series' ? 'the remaining sessions.' : 'this session.'));
            (data.warnings || []).forEach(w => ttToast.warning(w));
        });
    }

    // -------------------------------------------------------------- wiring
    el('sessionRequestsBody').addEventListener('click', e => {
        const ok = e.target.closest('[data-sess-approve]');
        if (ok) { openApprove(ok.dataset.sessApprove); return; }
        const no = e.target.closest('[data-sess-reject]');
        if (no) openReject(no.dataset.sessReject);
    });
    el('sessApproveWeek').addEventListener('change', loadRooms);
    el('sessApproveRooms').addEventListener('change', e => {
        if (e.target.name !== 'sessRoom') return;
        room = e.target.value;
        el('sessApproveConfirm').disabled = false;
    });
    el('sessApproveForm').addEventListener('submit', e => { e.preventDefault(); sendApprove(); });
    el('sessRejectForm').addEventListener('submit', e => { e.preventDefault(); sendReject(); });
    el('sessFillPeople').addEventListener('change', checkFill);
    el('sessFillForm').addEventListener('submit', e => { e.preventDefault(); sendFill(); });
    DS.hooks.fill.push(openFill);

    [['sessApproveModal', 'sessApproveClose', 'sessApproveCancel'],
     ['sessRejectModal', 'sessRejectClose', 'sessRejectKeep'],
     ['sessFillModal', 'sessFillClose', 'sessFillCancel']].forEach(([modal, close, dismiss]) => {
        const shut = () => { closeModal(modal); approving = rejecting = filling = null; };
        el(close).addEventListener('click', shut);
        el(dismiss).addEventListener('click', shut);
        el(modal).addEventListener('click', e => { if (e.target === el(modal)) shut(); });
    });
    // Escape: scheduler.js asks hooks.escape first; close ours if one is open.
    DS.hooks.escape.push(() => {
        const open = ['sessApproveModal', 'sessRejectModal', 'sessFillModal'].find(m => !el(m).hidden);
        if (!open) return false;
        closeModal(open);
        approving = rejecting = filling = null;
        return true;
    });

    // Redrawn with everything else, and first drawn now.
    DS.hooks.requests.push(renderList);
    renderList();
})();
