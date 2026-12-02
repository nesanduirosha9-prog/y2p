// duty_requests.js: the lecturers' requests waiting for approval, at the top of the Duties tab:
// the list with each one's "Can we fill it?" (the server's check), Approve
// (one or a batch) and Reject (with a reason).
// Split out of scheduler.js on 2026-11-29, unchanged; it uses that file's
// payload, helpers and server calls through window.DutyScheduler (so it
// loads after it), and hooks into its render() and Escape key.
(function () {
    const DS = window.DutyScheduler;
    if (!DS) return;   // not the Coordinator's Duties tab
    const { DATA, applyServer, closeModal, confirmThen, dayName, el, esc, openModal, pending, prettyDate, render, sendJson, showAllocationResult, staffByCode } = DS;

    // The requests still waiting, and the ones ticked for a batch Approve.
    let requests = DATA.requests.map(r => Object.assign({}, r));
    const selected = new Set();

    /**
     * Can this request be staffed, week by week? For every date it runs on:
     * which named staff can't make it (and why), and how many places end up
     * filled once the allocator takes the open ones. Read-only — the same
     * probe the approve step then runs for real.
     */
    function checkRequest(r) {
        return DS.state().checks[r.id] || null;   // null: not pending on the server any more
    }

    function renderRequests() {
        el('requestsBody').innerHTML = requests.map(r => {
            // Show up front whether this request is even fillable, so the
            // Coordinator is not approving something that cannot be staffed.
            const checked = checkRequest(r);
            const gone = checked === null;          // decided elsewhere (another tab, another Coordinator)
            const weeks = checked || [];
            const n = weeks.length;
            const named = r.requested_staff || [];
            const open = Math.max(0, r.headcount - named.length);
            const fatal = weeks.find(w => w.fatal);
            const short = weeks.filter(w => w.filled < r.headcount);

            const verdict = gone
                ? '<span class="pill pill-muted" title="Approved, rejected or withdrawn since this page loaded">Already decided: reload</span>'
                : fatal
                ? `<span class="pill pill-danger" title="${esc(fatal.fatal)}">${/weekend/i.test(fatal.fatal) ? 'Weekend' : 'Not a working day'}</span>`
                : !short.length
                    ? `<span class="pill pill-active">${n > 1 ? 'Fills all ' + n + ' dates' : 'Fills all ' + r.headcount}</span>`
                    : n > 1
                        ? `<span class="pill pill-warn" title="${esc(short.map(w => prettyDate(w.date) + ': ' + w.filled + ' of ' + r.headcount).join(', '))}">${short.length} of ${n} dates short</span>`
                        : `<span class="pill pill-warn" title="Only ${short[0].filled} of ${r.headcount} staff are free">Only ${short[0].filled} of ${r.headcount}</span>`;

            // One line per named person and reason, with the weeks it applies to.
            const byPerson = {};
            weeks.forEach(w => w.problems.forEach(p => {
                (byPerson[p.code + '|' + p.why] = byPerson[p.code + '|' + p.why] || []).push(w.date);
            }));
            const issues = Object.entries(byPerson).map(([key, dates]) => {
                const [code, why] = key.split('|');
                const when = n === 1 ? '' : dates.length === n ? ' (every date)' : ' (' + dates.map(prettyDate).join(', ') + ')';
                return `<p class="sched-req-issue">${esc(code)}: ${esc(why)}${esc(when)}</p>`;
            }).join('');

            // Sent by an instructor on behalf of the lecturer in charge?
            const onBehalf = r.sent_by && r.sent_by !== r.requester;
            const category = (DATA.categories || {})[r.category] || '';
            // The course already has instructors for this session: this asks
            // for MORE people for a duty that already exists.
            const extra = r.on_course > 0 && r.kind !== 'extra';   // an extra session is a new sitting, not an existing duty

            return `
                <tr data-request="${esc(r.id)}">
                    <td><input type="checkbox" class="request-cb" data-id="${esc(r.id)}" ${selected.has(r.id) ? 'checked' : ''}></td>
                    <td>
                        ${codeBadge(r.requester, 'lecturer', { title: r.requester_name })}
                        ${onBehalf ? `<p class="sched-req-sender">sent by ${codeBadge(r.sent_by, 'staff', { title: r.sent_by_name })}</p>` : ''}
                    </td>
                    <td>
                        ${codeBadge(r.course, 'course', { title: r.course_name })}
                        ${category ? `<span class="sched-req-cat">${esc(category)}</span>` : ''}
                        ${r.kind === 'extra' ? '<span class="sched-req-cat" title="An extra sitting this week, outside the timetable">Extra session</span>' : ''}
                        <p class="page-head-sub" style="margin:2px 0 0;">${esc(r.duty)}${r.room ? ` · <span style="white-space:nowrap;">${esc(r.room)}</span>` : ''}</p>
                        ${extra ? `<p class="sched-req-extra" title="The Coordinator has already put ${r.on_course} instructor(s) on ${esc(r.course)}">More people for an existing duty</p>` : ''}
                        ${r.group_id ? `<p class="sched-req-extra" title="Approving or rejecting one group does the same to all ${r.group_count}">Group ${r.group_no} of ${r.group_count}${r.group_size ? ' · ' + r.group_size + ' students' : ''}</p>` : ''}
                        ${r.note ? `<p class="sched-req-note">${esc(r.note)}</p>` : ''}
                    </td>
                    <td>
                        <strong>${esc(dayName(r.date))}${n > 1 ? 's' : ''}</strong>
                        <p class="page-head-sub" style="margin:0;">${weeks.map(w => `<span style="white-space:nowrap;">${esc(prettyDate(w.date))}</span>`).join(', ')}${n > 1 ? ` · <span style="white-space:nowrap;">${n} dates</span>` : ''}</p>
                    </td>
                    <td>
                        <div class="duty-item-slots">
                            ${r.slots.map(s => `<span class="slot-tag">${esc(s)}</span>`).join('')}
                        </div>
                    </td>
                    <td>
                        <div class="sched-req-staff">
                            ${named.map(code => codeBadge(code, 'staff', {
                                title: ((staffByCode[code] || {}).name || code) + ' — named by ' + r.requester,
                            })).join('')}
                            ${open ? `<span class="pill pill-muted" title="Left to the allocator">+${open} open</span>` : ''}
                        </div>
                        <p class="page-head-sub" style="margin:2px 0 0;">${r.headcount} needed</p>
                        ${issues}
                    </td>
                    <td>${verdict}</td>
                    <td style="text-align:right;white-space:nowrap;">
                        <button type="button" class="btn-secondary-sm" data-approve="${esc(r.id)}">Approve</button>
                        <button type="button" class="btn-ghost sched-reject-btn" data-reject="${esc(r.id)}">Reject</button>
                    </td>
                </tr>`;
        }).join('');

        // The card only shows while something is waiting; the tab shows how many.
        el('requestsCard').hidden = requests.length === 0;
        el('requestsCount').textContent = requests.length;
        el('requestsTabCount').hidden = requests.length === 0;
        el('requestsTabCount').textContent = requests.length;

        el('selectedCount').textContent = selected.size;
        el('batchApproveBtn').disabled = selected.size === 0;
        const all = el('selectAllRequests');
        all.checked = requests.length > 0 && selected.size === requests.length;
    }

    // ------------------------------------------------------ approve / reject
    /**
     * Approves the requests with these ids, after a confirm: the server
     * creates their duties (one per week), puts the named staff on, fills the
     * open places, and tells the lecturer and everyone allocated.
     */
    function approve(ids) {
        const list = requests.filter(r => ids.includes(r.id));
        if (!list.length) return;
        const sessions = list.reduce((n, r) => n + Math.max(1, r.weeks || 1), 0);
        const title = list.length === 1 ? 'Approve this request?' : 'Approve ' + list.length + ' requests?';
        const message = list.map(r => r.duty + ' (' + r.course + ')').join(', ') +
            '\n\nThis creates ' + sessions + ' dut' + (sessions === 1 ? 'y' : 'ies') +
            ', puts the named staff on them and allocates the open places. The lecturer and everyone allocated are told.';

        confirmThen(title, message, 'Approve', false, () => {
            if (pending.has('approve')) return;
            pending.add('approve');
            sendJson('POST', '/workload/requests/approve', { ids: list.map(r => r.id) })
                .then(data => {
                    const results = applyServer(data);
                    const done = data.approved || [];
                    requests = requests.filter(r => !done.includes(r.id));
                    done.forEach(id => selected.delete(id));
                    render();
                    const n = done.length;
                    showAllocationResult('Approved ' + n + ' request' + (n === 1 ? '' : 's') +
                        (results.length > n ? ' — ' + results.length + ' duties' : ''), results);
                    (data.skipped || []).forEach(msg => ttToast.warning(msg));
                })
                .catch(err => ttToast.error(err.message))
                .finally(() => pending.delete('approve'));
        });
    }

    // The request the Reject drawer is open for.
    let rejecting = null;

    function openReject(id) {
        rejecting = requests.find(r => r.id === id) || null;
        if (!rejecting) return;
        el('rejectSub').textContent = rejecting.duty + ' · ' + rejecting.course + ' · from ' + rejecting.requester;
        el('rejectNote').value = '';
        openModal('rejectModal');
    }

    function sendReject() {
        if (!rejecting || pending.has('reject')) return;
        const r = rejecting;
        pending.add('reject');
        sendJson('POST', '/workload/requests/' + encodeURIComponent(r.id) + '/reject', { note: el('rejectNote').value.trim() })
            .then(data => {
                if (data.state) DS.setState(data.state);
                // A group is rejected as one: drop every member from the list
                // AND from the selection, or Approve selected would still send
                // the other groups' ids (Phase F).
                const gone = requests.filter(x => x.id === r.id || (r.group_id && x.group_id === r.group_id));
                gone.forEach(x => selected.delete(x.id));
                requests = requests.filter(x => !gone.includes(x));
                closeModal('rejectModal');
                rejecting = null;
                render();
                ttToast.success('Rejected — ' + r.requester + ' has been told.');
            })
            .catch(err => ttToast.error(err.message))
            .finally(() => pending.delete('reject'));
    }

    el('requestsBody').addEventListener('change', e => {
        const cb = e.target.closest('.request-cb');
        if (!cb) return;
        if (cb.checked) selected.add(cb.dataset.id); else selected.delete(cb.dataset.id);
        renderRequests();
    });

    el('selectAllRequests').addEventListener('change', e => {
        selected.clear();
        if (e.target.checked) requests.forEach(r => selected.add(r.id));
        renderRequests();
    });

    el('requestsBody').addEventListener('click', e => {
        const ok = e.target.closest('[data-approve]');
        if (ok) { approve([ok.dataset.approve]); return; }
        const no = e.target.closest('[data-reject]');
        if (no) openReject(no.dataset.reject);
    });

    el('batchApproveBtn').addEventListener('click', () => approve([...selected]));

    // Reject drawer: the red button (or Enter) sends it; Keep it closes.
    el('rejectForm').addEventListener('submit', e => { e.preventDefault(); sendReject(); });

    // session_requests.js adds its own to the tab badge, so it needs this count.
    DS.dutyRequestCount = () => requests.length;

    // Redrawn with everything else (the tab badge counts them), and first drawn now.
    DS.hooks.requests.push(renderRequests);
    renderRequests();
})();
