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
    // A grouped request's rows stay together, in group order, where its
    // first row falls (the server sorts by date and hour, which can put
    // another request between two groups at different times).
    let requests = DATA.requests.map(r => Object.assign({}, r));
    const bundle = r => r.group_id || r.id;
    const firstAt = {};
    requests.forEach((r, i) => { if (!(bundle(r) in firstAt)) firstAt[bundle(r)] = i; });
    requests.sort((a, b) => firstAt[bundle(a)] - firstAt[bundle(b)] || (a.group_no || 0) - (b.group_no || 0));
    const selected = new Set();

    // Every row of the request(s) these ids belong to: approving or
    // rejecting one group does the same to all of them.
    const withGroups = ids => {
        const groups = new Set(requests.filter(r => ids.includes(r.id) && r.group_id).map(r => r.group_id));
        return requests.filter(r => ids.includes(r.id) || (r.group_id && groups.has(r.group_id)));
    };

    /**
     * One line about the whole request on a group's rows: how many students
     * and staff in all, at how many times, and the warning the sender saw
     * in the popup when an assessment is split over several times (the
     * groups could pass the questions on).
     */
    const hr = h => (h % 12 === 0 ? 12 : h % 12) + (h >= 12 ? ' PM' : ' AM');
    const span = (s, l) => hr(s) + '–' + hr(s + l);
    const DAY = { mon: 'Mon', tue: 'Tue', wed: 'Wed', thu: 'Thu', fri: 'Fri' };

    /**
     * Where the request came from, as the sender saw it (067): the session
     * they clicked and, for staff for that session itself, what differs from
     * it (a longer period, another room because its own was taken for the
     * extra hours); half seats when the groups were placed with spaced
     * seating. '' for a request sent before 067 or from the older panel.
     */
    function context(r) {
        const out = [];
        const s = r.session;
        if (s) {
            out.push((r.kind === 'extra' ? 'Asked from the ' : 'For the ') + DAY[s.day] + ' ' + hr(s.start_hour) + ' session (' + span(s.start_hour, s.duration_hours) + (s.room ? ', ' + s.room : '') + ')');
            if (r.kind === 'session' && !r.group_id) {
                if (r.start_hour !== s.start_hour || r.duration_hours !== s.duration_hours) out.push('staff needed ' + span(r.start_hour, r.duration_hours));
                if (s.room && r.room && r.room !== s.room) out.push('in ' + r.room + ': ' + s.room + ' was taken for the extra time');
            }
        }
        if (r.seating === 'half') out.push('half seats (spaced)');
        return out.length ? '<p class="page-head-sub" style="margin:2px 0 0;">' + esc(out.join(' · ')) + '</p>' : '';
    }

    function groupSummary(r) {
        const rows = requests.filter(x => x.group_id === r.group_id);
        const students = rows.reduce((t, x) => t + (x.group_size || 0), 0);
        const staff = rows.reduce((t, x) => t + x.headcount, 0);
        const times = new Set(rows.map(x => x.date + ' ' + x.start_hour)).size;
        return `<p class="page-head-sub" style="margin:2px 0 0;">In all: ${students ? students + ' students · ' : ''}${staff} staff · ${times === 1 ? 'one time' : times + ' times'}</p>`
            + (r.category === 'assessment' && times > 1
                ? '<p class="sched-req-issue" title="Groups at different times could pass the questions on">Assessment split over ' + times + ' times</p>' : '');
    }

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
            // A room taken since it was sent (the check Approve runs). For a
            // group, any group's room skips the whole request at Approve.
            const ownRoom = weeks.find(w => w.room);
            const groupRoom = !ownRoom && r.group_id
                ? requests.filter(x => x.group_id === r.group_id && x.id !== r.id).map(x => (checkRequest(x) || []).find(w => w.room)).find(Boolean)
                : null;

            const verdict = gone
                ? '<span class="pill pill-muted" title="Approved, rejected or withdrawn since this page loaded">Already decided: reload</span>'
                : fatal
                ? `<span class="pill pill-danger" title="${esc(fatal.fatal)}">${/weekend/i.test(fatal.fatal) ? 'Weekend' : 'Not a working day'}</span>`
                : ownRoom
                ? `<span class="pill pill-danger" title="${esc(ownRoom.room)}. Approve will skip the whole request.">Room taken</span>`
                : groupRoom
                ? `<span class="pill pill-danger" title="${esc(groupRoom.room)}. Approve will skip the whole request.">Another group's room taken</span>`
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
                        ${r.group_id ? `<p class="sched-req-extra" title="Approving or rejecting one group does the same to all ${r.group_count}">Group ${r.group_no} of ${r.group_count}${r.group_size ? ' · ' + r.group_size + ' students' : ''}</p>${groupSummary(r)}`
                            : r.group_size ? `<p class="page-head-sub" style="margin:2px 0 0;">${r.group_size} students</p>` : ''}${context(r)}${ownRoom && !gone ? `<p class="sched-req-issue">${esc(ownRoom.room)}</p>` : ''}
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
        // Every group of a grouped request: the server approves them all, so
        // the count says so (before: clicking group 1 of 3 said "1 duty").
        const list = withGroups(ids);
        if (!list.length) return;
        const sessions = list.reduce((n, r) => n + Math.max(1, r.weeks || 1), 0);
        const asked = new Set(list.map(bundle)).size;
        const title = asked === 1 ? 'Approve this request?' : 'Approve ' + asked + ' requests?';
        const message = [...new Set(list.map(r => r.duty + ' (' + r.course + ')' + (r.group_id ? ', ' + r.group_count + ' groups' : '')))].join(', ') +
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
