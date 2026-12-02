// scheduler.js — the duty tabs of the Workload page (/workload/distribution:
// Duties, Who's free).
//
// The Duties tab is two parts:
//   - "Waiting for approval": the lecturers' pending requests, each with a
//     "Can we fill it?" preview, Approve and Reject (hidden when none wait);
//   - the board: UPCOMING duties only (today onward), one week at a time
//     with a week picker. A duty whose day has passed is no longer shown:
//     it is in History. Duties can be added by hand (+ Add duty) and
//     cancelled; a cancelled duty leaves the board and shows as "cancelled"
//     in History.
// Anything that takes someone off, cancels, rejects or changes many duties
// at once asks "Are you sure?" first (ttConfirm(), or a confirm drawer when
// it needs more input: Cancel asks "this week or the remaining weeks",
// Reject asks for the reason).
//
// Renders from the #schedData payload that WorkloadController::distribution()
// emits. Since 2026-11-29 the allocation rules run ONLY on the server
// (app/services/DutyAllocator.php): the page draws what the server worked out
// (DutyBoardState: `state` = each duty's problems and usable covers, each
// request's "Can we fill it?"), the "Add staff" list comes from
// GET /workload/duties/{id}/candidates, and every change is saved by the
// server (coordinator\DutyBoardController / DutyDecisionsController), whose
// answer carries the fresh `state`. Which tab is showing is decided by
// workload_hub.js, which announces it with `hub:tab`.
//
// ─────────────────────────────────────────────────────────────────────────────
// THE ALLOCATOR
//
// DutyAllocator::evaluate() on the server (app/services/DutyAllocator.php) is a faithful
// port of assignLowestWorkloadForWeek() in CurrentViews/script.js, the Apps
// Script the department runs today. Same rules, same order:
//
//   1. derive the weekday from the duty's date; weekends are not schedulable
//   2. keep only staff free in EVERY requested slot (the Mon–Fri sheets)
//   3. drop anyone whose approved leave covers that date  (getLeaveMap)
//   4. drop anyone inactive or temporarily paused         (NameLists cols G/H)
//   5. drop anyone already booked on that date at an overlapping slot
//      (this is checkDuplicateAssignments(), applied BEFORE the fact rather
//       than as an alert afterwards — the one place this improves on the sheet)
//   6. sort by fewest duties so far, then fewest course hours as a tiebreak
//   7. take the first `headcount`
//
// On top of the sheet: when someone already on a duty goes on leave, the cover
// they named on their leave application (instructor/leave.php) is swapped in,
// provided the cover passes the same checks.
//
// WHERE THE RULES RUN: only on the server. Every board action (Fill,
// Auto-allocate week, Use cover, Replace, add / remove by hand) is a fetch()
// to coordinator/DutyBoardController, which applies the rules in PHP
// (app/services/DutyAllocator.php) and saves the result. The page changes
// only after the server says yes, from the duties and the `state` it sends
// back (applyServer()). The board's warnings, the "Add staff" reasons and the
// Requests tab's "Can we fill it?" verdict are the server's answers, drawn
// as they come (dutyState(), showSwap(); checkRequest() in duty_requests.js).
//
// Duties dated before today are not on the board (the server refuses to
// change them too). The server tells the people affected by every saved
// change (WorkloadNotifier). No mail is sent from the invite preview — the
// modal says so out loud.
// ─────────────────────────────────────────────────────────────────────────────
(function () {
    const dataEl = document.getElementById('schedData');
    const page = document.getElementById('schedPage');
    if (!dataEl || !page) return;

    const DATA = JSON.parse(dataEl.textContent);
    const SLOTS = DATA.slots;
    const SLOT_HOURS = DATA.slotHours;
    const WEEKDAYS = DATA.weekdays;                 // {mon:'Monday', …}
    const DAY_KEYS = Object.keys(WEEKDAYS);

    const staffByCode = {};
    DATA.staff.forEach(s => { staffByCode[s.code] = s; });

    // Working state. duties are replaced as you approve and allocate.
    // `via` records how each person got onto a duty ({ how, note }), and
    // `removed` everyone taken off one — the History tab reads both.
    // The server sends each person's real `via`; 'auto' is only a fallback.
    let duties = DATA.duties.map(freshDuty);
    const removed = [];                             // { duty, code, note }
    // What the server worked out from the rules (DutyBoardState): replaced
    // by the `state` of every answer, so it always matches the board.
    let STATE = DATA.state;
    // The feature files loaded after this one (duty_requests.js,
    // whos_free.js, session_requests.js) hook in here: render() calls
    // hooks.requests and (on the Who's free tab) hooks.availability; Escape
    // tries hooks.escape first; Fill on an extra session calls hooks.fill
    // (session_requests.js: a suggestion to confirm, Phase C2).
    const hooks = { requests: [], availability: [], escape: [], fill: [] };
    let view = 'duties';
    let weekIndex = 0;                              // which of DATA.weeks the board shows

    /** A copy of a server duty that the page can change safely. */
    function freshDuty(d) {
        return Object.assign({}, d, {
            assigned: [...d.assigned],
            via: Object.assign(
                Object.fromEntries(d.assigned.map(c => [c, { how: 'auto', note: '' }])),
                d.via || {}
            ),
        });
    }

    /** Duties dated before today are history: not on the board any more. */
    function isPast(d) {
        return d.date < DATA.today;
    }

    /** The week the board shows: {from, to, number, label}. */
    function shownWeek() {
        return DATA.weeks[weekIndex] || DATA.week;
    }

    // ------------------------------------------------------------ server calls
    /**
     * Sends JSON and resolves with the server's answer, or rejects with its
     * message. The same helper as workload_matrix.js.
     */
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

    // Actions still waiting for an answer. A second click on the same thing
    // is ignored until the first is answered: a double click sends one request.
    const pending = new Set();

    /**
     * Runs one board action: send it, and on success put the server's duties
     * into the page and redraw. `then` gets the server's answer and the
     * results in the { duty, result } form showAllocationResult() takes.
     * On a refusal nothing on the page changes; the message is shown.
     */
    function act(key, method, url, body, then) {
        if (pending.has(key)) return;
        pending.add(key);
        sendJson(method, url, body)
            .then(data => {
                const results = applyServer(data);
                render();
                if (then) then(data, results);
            })
            .catch(err => ttToast.error(err.message))
            .finally(() => pending.delete(key));
    }

    /**
     * Merges a server answer into the page: its fresh duties replace ours,
     * its removals are kept for History. Returns its results for the modal.
     */
    function applyServer(data) {
        if (data.state) STATE = data.state;
        else if ('state' in data) ttToast.warning('Saved. Reload the page to see the latest warnings.');   // null: the server could not work it out
        (data.duties || []).forEach(nd => {
            const i = duties.findIndex(d => d.id === nd.id);
            if (i >= 0) duties[i] = freshDuty(nd); else duties.push(freshDuty(nd));
        });
        // Cancelled duties are gone from the database: drop them here too,
        // and keep what they were (data.snapshots) so History can show them.
        const gone = {};
        (data.snapshots || []).forEach(d => { gone[d.id] = freshDuty(d); });
        (data.removed || []).forEach(r => {
            const duty = duties.find(d => d.id === r.duty_id) || gone[r.duty_id];
            if (duty) removed.push({ duty, code: r.code, note: r.note, how: r.how || 'removed' });
        });
        if (data.cancelled) {
            duties = duties.filter(d => !data.cancelled.includes(d.id));
            // A cancelled extra session no longer makes its requester busy (Who's free).
            DATA.extraSessions = (DATA.extraSessions || []).filter(x => !data.cancelled.includes(x.duty_id));
        }
        return (data.results || [])
            .map(r => ({ duty: duties.find(d => d.id === r.duty_id), result: r }))
            .filter(x => x.duty);
    }

    const dutyUrl = (id, rest) => '/workload/duties/' + encodeURIComponent(id) + (rest || '');

    const el = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, m => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]
    ));

    // ------------------------------------------------------------ date helpers
    /** 'mon'…'fri' for an ISO date, or null for a weekend. */
    function weekdayKey(iso) {
        const d = new Date(iso + 'T00:00:00');
        const k = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'][d.getDay()];
        return DAY_KEYS.includes(k) ? k : null;
    }

    function prettyDate(iso) {
        // Not toLocaleDateString('en-GB'): that now gives "Sept", not "Sep".
        const d = new Date(iso + 'T00:00:00');
        return d.getDate() + ' ' + ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][d.getMonth()];
    }

    function dayName(iso) {
        const k = weekdayKey(iso);
        return k ? WEEKDAYS[k] : '—';
    }

    /** Local date → ISO, from local parts (see isoForDay() in whos_free.js for why not toISOString). */
    function toIso(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' +
            String(d.getDate()).padStart(2, '0');
    }

    function addWeeks(iso, n) {
        const d = new Date(iso + 'T00:00:00');
        d.setDate(d.getDate() + 7 * n);
        return toIso(d);
    }


    /** '8-9' → '8:00 AM'. Used for the human time range on each card. */
    function slotLabel(slot) {
        const h = SLOT_HOURS[slot];
        if (h == null) return slot;
        const ampm = h >= 12 ? 'PM' : 'AM';
        const hr = h % 12 === 0 ? 12 : h % 12;
        return hr + ':00 ' + ampm;
    }

    function slotRange(slots) {
        if (!slots.length) return '—';
        const hours = slots.map(s => SLOT_HOURS[s]).sort((a, b) => a - b);
        const endH = hours[hours.length - 1] + 1;
        const endAmPm = endH >= 12 ? 'PM' : 'AM';
        const endHr = endH % 12 === 0 ? 12 : endH % 12;
        return slotLabel(slots.slice().sort((a, b) => SLOT_HOURS[a] - SLOT_HOURS[b])[0]) +
            ' – ' + endHr + ':00 ' + endAmPm;
    }

    /** Is this person's approved leave covering that date? (getLeaveMap) */
    function onLeave(code, iso) {
        return DATA.leave.some(l => l.code === code && iso >= l.from && iso <= l.to);
    }

    function leaveReason(code, iso) {
        const l = DATA.leave.find(x => x.code === code && iso >= x.from && iso <= x.to);
        return l ? l.reason + ' leave' : '';
    }

    /**
     * What changed on the duty board since this page loaded, as History
     * records: the people taken off a duty and the duties cancelled. They
     * show in History at once (the rule since Phase 5), filed under this
     * week, the week they happened. Everything older comes from the log
     * (AllocationLogModel::history()), where who was on a duty appears once
     * its day has passed. Sent with every render.
     */
    function historyRows() {
        return removed.map(r => ({
            kind: 'duty',
            date: r.duty.date,
            week: DATA.week.from,
            happened: DATA.today,
            course: r.duty.course,
            course_name: r.duty.course_name || '',
            lecturer: r.duty.requester,
            lecturer_name: r.duty.requester_name || r.duty.requester,
            title: r.duty.duty,
            slots: r.duty.slots,
            staff: r.code,
            how: r.how || 'removed',
            note: r.note,
        }));
    }

    // ----------------------------------------------------------- the allocator
    // ------------------------------------------------------------- derivations
    /**
     * `clashes` are the rostered people who can't actually do it; `covers`
     * maps each of them to a usable leave cover, where there is one.
     */
    function dutyState(d) {
        const problems = STATE.problems[d.id] || {};
        const clashes = Object.keys(problems);
        if (clashes.length) {
            return { key: 'clash', clashes, problems, covers: STATE.covers[d.id] || {} };
        }
        if (d.assigned.length >= d.headcount) return { key: 'filled', clashes: [], problems: {}, covers: {} };
        return { key: 'short', clashes: [], problems: {}, covers: {} };
    }

    // --------------------------------------------------------------- rendering
    /** The board's heading and week picker: "Week 14 · 23 Nov – 27 Nov 2026". */
    function renderHeader() {
        const w = shownWeek();
        el('weekHeading').textContent = weekIndex === 0 ? 'Duties this week' : 'Upcoming duties';
        // "Week 10 · 6 Jul – 10 Jul 2026", or a break / exam week by its name.
        el('weekLabel').textContent = (w.number ? 'Week ' + w.number + ' · ' : w.period ? w.period + ' · ' : '') + w.label;
        el('weekPrev').disabled = weekIndex === 0;
        el('weekNext').disabled = weekIndex >= DATA.weeks.length - 1;
    }

    /**
     * The board: the shown week's duties from today on, one table row each,
     * in date and time order. Earlier days are not shown (they are in
     * History); other weeks are a click on the week picker away. An approved
     * extra session's weeks are duties too (Phase C2), so they are here.
     */
    function renderWeek() {
        const w = shownWeek();
        const rows = duties
            .filter(d => !isPast(d) && d.date >= w.from && d.date <= w.to)
            .sort((a, b) => a.date.localeCompare(b.date) || (SLOT_HOURS[a.slots[0]] || 0) - (SLOT_HOURS[b.slots[0]] || 0));

        el('dutyGrid').innerHTML = rows.map(dutyRow).join('');
        el('dutyEmpty').hidden = rows.length > 0;
    }

    /**
     * One duty. The count shows only people who can actually do it, so a
     * roster with someone on leave reads 2/3, not 3/3. Each problem gets
     * exactly one fix: their leave cover if that cover is free, otherwise
     * Replace (drop them and let the allocator pick).
     */
    function dutyRow(d) {
        const st = dutyState(d);
        const ok = d.assigned.length - st.clashes.length;
        const count = ok + '/' + d.headcount;

        const chips = d.assigned.map(code => {
            const why = st.problems[code];
            const s = staffByCode[code];
            const named = d.via[code] && d.via[code].how === 'requested' ? ' (named by ' + d.requester + ')' : '';
            // Plain chip; the problem is spelled out on its own line below.
            return codeBadge(code, 'staff', { title: (s ? s.name : code) + named + (why ? ' — ' + why : '') });
        }).join('');
        // An extra session (approved schedule request) counts teaching weeks.
        const extra = !!d.session_request;
        // One group of a split class: "G2/3 · 30 students", so the groups'
        // rows (same title, different rooms) can be told apart.
        const group = d.group ? 'G' + d.group.no + '/' + d.group.of + (d.group.size ? ' · ' + d.group.size + ' students' : '') : '';
        const where = [d.room, group, d.weeks > 1 ? (extra ? 'week ' : 'date ') + d.week_no + ' of ' + d.weeks : ''].filter(Boolean).join(' · ');

        // The board shows no past duties; this stays as a safety net.
        const past = isPast(d);

        const issues = st.clashes.map(code => {
            const cover = st.covers[code];
            const fix = past ? ''
                : cover
                    ? `<button type="button" class="btn-secondary-sm" data-cover="${esc(d.id)}|${esc(code)}">Use ${esc(cover)}</button>`
                    : `<button type="button" class="btn-secondary-sm" data-replace="${esc(d.id)}|${esc(code)}">Replace</button>`;
            return `
                <div class="duty-cell-issue">
                    <span>${esc(code)}: ${esc(st.problems[code])}${cover && !past ? ' — cover ' + esc(cover) : ''}</span>
                    ${fix}
                </div>`;
        }).join('');

        const status = st.key === 'clash'
            ? `<span class="pill pill-danger" title="Someone on this duty cannot do it">${count}</span>`
            : ok < d.headcount
                ? `<span class="pill pill-warn" title="Needs more staff">${count}</span>`
                : `<span class="pill pill-active">${count}</span>`;

        return `
            <tr data-duty="${esc(d.id)}">
                <td style="white-space:nowrap;">
                    <strong>${esc(dayName(d.date))}</strong>
                    <div class="duty-cell-sub">${esc(prettyDate(d.date))}</div>
                </td>
                <td style="white-space:nowrap;">${esc(slotRange(d.slots))}</td>
                <td>${codeBadge(d.course, 'course', { title: d.course_name })}</td>
                <td>
                    <strong>${esc(d.duty)}</strong>
                    ${extra ? '<span class="sched-req-cat" title="An approved schedule request: the requester teaches it">Extra session</span>' : ''}
                    ${d.course_name ? `<div class="duty-cell-sub">${esc(d.course_name)}</div>` : ''}
                    ${where ? `<div class="duty-cell-sub">${esc(where)}</div>` : ''}
                </td>
                <td>${codeBadge(d.requester, 'lecturer', { title: d.requester_name || d.requester })}</td>
                <td>
                    <div class="wm-instructors-list">
                        ${chips || `<span class="wm-none">${extra && !d.headcount ? 'Taught by ' + esc(d.requester) : 'Nobody yet'}</span>`}
                        ${past ? '' : `<button type="button" class="wm-add-chip" data-swap="${esc(d.id)}" title="Add or remove staff by hand" aria-label="Add or remove staff"><i class="fa-solid fa-plus"></i></button>`}
                    </div>
                    ${issues}
                </td>
                <td>${status}</td>
                <td style="text-align:right;white-space:nowrap;">
                    ${!past && ok < d.headcount && !st.clashes.length
                        ? `<button type="button" class="btn-secondary-sm" data-fill="${esc(d.id)}">Fill</button>`
                        : ''}
                    <button type="button" class="btn-secondary-sm" data-invite="${esc(d.id)}" title="Preview the invite"
                            ${d.assigned.length ? '' : 'disabled'}>Invite</button>
                    ${past ? '' : `<button type="button" class="btn-ghost sched-cancel-btn" data-cancel="${esc(d.id)}" title="Cancel this duty" aria-label="Cancel this duty"><i class="fa-solid fa-ban"></i></button>`}
                </td>
            </tr>`;
    }

    function render() {
        document.dispatchEvent(new CustomEvent('sched:changed', { detail: { rows: historyRows() } }));
        renderHeader();
        // The tab's count is always kept current, whichever tab is open.
        hooks.requests.forEach(f => f());              // duty_requests.js
        if (view === 'duties') renderWeek();
        else hooks.availability.forEach(f => f());     // whos_free.js
    }

    // ------------------------------------------------------------------ modals
    function openModal(id) { el(id).hidden = false; }
    function closeModal(id) { el(id).hidden = true; }

    function showAllocationResult(title, results) {
        el('allocModalTitle').textContent = title;

        el('allocModalBody').innerHTML = results.map(({ duty, result }) => {
            const need = duty.headcount;
            const got = duty.assigned.length;
            const shortfall = Math.max(0, need - got);

            // Group the rejections so the explanation is readable rather than a
            // list of 18 names.
            const byReason = {};
            (result.rejected || []).forEach(r => {
                (byReason[r.why] = byReason[r.why] || []).push(r.code);
            });

            // Staff the lecturer named, and any of them who can't actually do it.
            const named = duty.assigned.filter(c => duty.via[c] && duty.via[c].how === 'requested');
            const problems = STATE.problems[duty.id] || {};
            const namedIssues = named.filter(c => problems[c]).map(c => c + ': ' + problems[c]);

            return `
                <div class="alloc-result ${shortfall ? 'is-short' : 'is-ok'}">
                    <div class="alloc-result-head">
                        ${codeBadge(duty.course, 'course', { title: duty.course_name })}
                        <strong>${esc(duty.duty)}</strong>
                        <span class="alloc-result-when">${esc(dayName(duty.date))} ${esc(prettyDate(duty.date))} ${esc(slotRange(duty.slots))}${duty.weeks > 1 ? ' · week ' + duty.week_no + ' of ' + duty.weeks : ''}</span>
                    </div>
                    ${result.fatal
                        ? `<p class="alloc-fatal"><i class="fa-solid fa-circle-exclamation"></i> ${esc(result.fatal)}</p>`
                        : `
                        ${named.length ? `
                            <p class="alloc-line">
                                Named by ${esc(duty.requester)}: <strong>${esc(named.join(', '))}</strong>
                                ${namedIssues.length ? `<span class="alloc-short">${esc(namedIssues.join(' · '))}</span>` : ''}
                            </p>` : ''}
                        <p class="alloc-line">
                            ${result.picked.length
                                ? `Picked <strong>${esc(result.picked.join(', '))}</strong> — the least-loaded staff free for every slot.`
                                : shortfall ? 'Nobody could be added.' : 'No open places left to fill.'}
                            ${shortfall ? `<span class="alloc-short">Still ${shortfall} short of ${need}.</span>` : ''}
                        </p>
                        ${Object.keys(byReason).length ? `
                            <details class="alloc-why">
                                <summary>Why the others were ruled out</summary>
                                <ul>
                                    ${Object.entries(byReason).map(([why, codes]) =>
                                        `<li><span class="alloc-why-reason">${esc(why)}</span> ${esc(codes.join(', '))}</li>`
                                    ).join('')}
                                </ul>
                            </details>` : ''}`}
                </div>`;
        }).join('');

        openModal('allocModal');
    }

    let swapLoading = false;

    function showSwap(dutyId) {
        const duty = duties.find(d => d.id === dutyId);
        if (!duty) return;
        // The list and its order come from the server (DutyBoardState::
        // candidates()): every reason the allocator would skip each person,
        // free people first, then the fewest duties that week.
        swapLoading = true;   // Add / Remove wait until the list is fresh
        sendJson('GET', dutyUrl(dutyId, '/candidates'))
            .then(data => renderSwap(duty, dutyId, data.candidates))
            .catch(err => ttToast.error(err.message))
            .finally(() => { swapLoading = false; });
    }

    function renderSwap(duty, dutyId, rows) {
        el('swapModalTitle').textContent = 'Add staff to ' + duty.course;

        el('swapModalBody').innerHTML = `
            <p class="swap-intro">Anyone can be added, but the reasons the allocator skipped them are spelled out —
               overriding is your call, not a hidden one.</p>
            ${rows.map(r => `
                <div class="swap-row ${r.already ? 'is-assigned' : ''} ${r.reasons.length ? 'is-warned' : ''}">
                    ${codeBadge(r.code, 'staff')}
                    <div class="swap-id">
                        <span class="swap-name">${esc(r.name)}</span>
                        <span class="swap-meta">${r.duties} dut${r.duties === 1 ? 'y' : 'ies'} that week
                            ${r.reasons.length ? '· <b>' + esc(r.reasons.join(' · ')) + '</b>' : '· free'}</span>
                    </div>
                    ${r.already
                        ? `<button type="button" class="btn-ghost" data-swap-remove="${esc(dutyId)}|${esc(r.code)}">Remove</button>`
                        : `<button type="button" class="btn-secondary-sm" data-swap-add="${esc(dutyId)}|${esc(r.code)}">Add</button>`}
                </div>`).join('')}`;

        openModal('swapModal');
    }

    function showInvite(dutyId) {
        const duty = duties.find(d => d.id === dutyId);
        if (!duty) return;

        el('inviteModalBody').innerHTML = `
            <div class="invite-meta">
                <div><span class="invite-label">To</span><span>${esc(duty.requester_name || duty.requester)} and ${duty.assigned.length} assigned staff</span></div>
                <div><span class="invite-label">Subject</span><span>[Duty] ${esc(duty.course)} — ${esc(dayName(duty.date))} ${esc(prettyDate(duty.date))}</span></div>
            </div>
            <div class="invite-preview">
                <p>Dear <strong>${esc(duty.requester_name || duty.requester)}</strong>,</p>
                <p>Please find below the supportive members assigned to your session:</p>
                <table class="invite-table">
                    <thead><tr><th>Code</th><th>Name</th><th>Email</th></tr></thead>
                    <tbody>
                        ${duty.assigned.map(code => {
                            const s = staffByCode[code] || { name: code };
                            return `<tr>
                                <td>${esc(code)}</td>
                                <td>${esc(s.name)}</td>
                                <td>${esc(code.toLowerCase())}@ucsc.cmb.ac.lk</td>
                            </tr>`;
                        }).join('')}
                    </tbody>
                </table>
                <p class="invite-detail"><strong>Course:</strong> ${esc(duty.course)} — ${esc(duty.course_name || '')}</p>
                <p class="invite-detail"><strong>Date:</strong> ${esc(dayName(duty.date))}, ${esc(prettyDate(duty.date))}</p>
                <p class="invite-detail"><strong>Time:</strong> ${esc(slotRange(duty.slots))}</p>
                ${duty.room ? `<p class="invite-detail"><strong>Venue:</strong> ${esc(duty.room)}</p>` : ''}
                <p class="invite-sign">Kindly meet the lecturer in advance to clarify your duties.</p>
            </div>`;

        openModal('inviteModal');
    }

    // ------------------------------------------------------- "are you sure?"
    /**
     * Asks first, then runs `then` only on "yes". ttConfirm() is the app's
     * one confirm dialog (js/confirm.js); danger paints the button red.
     */
    function confirmThen(title, message, confirmText, danger, then) {
        ttConfirm(message, { title: title, confirmText: confirmText, danger: danger })
            .then(ok => { if (ok) then(); });
    }

    /** "Data Structures Lab Test · CS2201 · Tue 1 Dec, 10:00 AM – 12:00 PM" */
    function dutyLine(d) {
        return d.duty + ' · ' + d.course + ' · ' + dayName(d.date).slice(0, 3) + ' ' + prettyDate(d.date) + ', ' + slotRange(d.slots);
    }

    // ---------------------------------------------------------- cancel duty
    // The duty the Cancel drawer is open for.
    let cancelling = null;

    /**
     * The confirm step for cancelling: what the duty is, who will be told,
     * and, for a weekly duty, "only this week" or "this and the remaining
     * weeks".
     */
    function openCancel(id) {
        const d = duties.find(x => x.id === id);
        if (!d) return;
        cancelling = d;
        const later = d.series ? duties.filter(x => x.series === d.series && x.date >= d.date) : [d];
        const told = d.assigned.length
            ? 'On it now, and told it is cancelled: <strong>' + esc(d.assigned.join(', ')) + '</strong>.'
            : 'Nobody is on it yet.';

        el('cancelDutyBody').innerHTML = `
            <p class="sched-cancel-line"><strong>${esc(dutyLine(d))}</strong></p>
            <p class="sched-cancel-note">${told} ${esc(d.requester)} (who asked for it) is told too.</p>
            ${later.length > 1 ? `
                <div class="sched-cancel-scope" role="radiogroup" aria-label="Which weeks">
                    <label><input type="radio" name="cancelScope" value="one" checked> Only this week (${esc(prettyDate(d.date))})</label>
                    <label><input type="radio" name="cancelScope" value="series"> This and the remaining ${later.length - 1} ${d.session_request ? 'session' : 'week'}${later.length === 2 ? '' : 's'} (until ${esc(prettyDate(later[later.length - 1].date))})</label>
                </div>` : ''}
            ${d.session_request ? '<p class="sched-cancel-note">An extra session: once no session of it is left, the request is closed.</p>' : ''}`;
        openModal('cancelDutyModal');
    }

    function sendCancel() {
        if (!cancelling) return;
        const d = cancelling;
        const picked = el('cancelDutyBody').querySelector('input[name="cancelScope"]:checked');
        const scope = picked ? picked.value : 'one';
        act('cancel|' + d.id, 'POST', dutyUrl(d.id, '/cancel'), { scope: scope }, data => {
            closeModal('cancelDutyModal');
            cancelling = null;
            const n = (data.cancelled || []).length;
            ttToast.success((n > 1 ? n + ' duties cancelled.' : 'Duty cancelled.')
                + (data.closed ? ' No session of the request is left, so it is closed.' : ''));
        });
    }

    // ------------------------------------------------------------- add duty
    /** The first weekday on or after `iso`. */
    function firstWeekday(iso) {
        let day = iso;
        while (!weekdayKey(day)) {
            const d = new Date(day + 'T00:00:00');
            d.setDate(d.getDate() + 1);
            day = toIso(d);
        }
        return day;
    }

    /** Fills the Add duty form's lists (once) and its defaults (every time). */
    function openAddDuty() {
        if (!el('addDutyCourse').options || !el('addDutyCourse').options.length) {
            el('addDutyCourse').innerHTML = DATA.courses.map(c =>
                `<option value="${esc(c.code)}">${esc(c.code + ' — ' + c.name)}</option>`).join('');
            // Start: every slot's hour (8 … 11, 1 … 4 PM); never 12.
            el('addDutyStart').innerHTML = SLOTS.map(slot =>
                `<option value="${SLOT_HOURS[slot]}">${esc(slotLabel(slot))}</option>`).join('');
            el('addDutyLength').innerHTML = [1, 2, 3, 4].map(n =>
                `<option value="${n}">${n} hour${n === 1 ? '' : 's'}</option>`).join('');
            el('addDutyRoom').innerHTML = '<option value="">No room</option>' + DATA.rooms.map(r =>
                `<option value="${esc(r.code)}">${esc(r.code + ' (' + r.capacity + ' seats)')}</option>`).join('');
        }
        el('addDutyName').value = '';
        el('addDutyDate').min = DATA.today;
        el('addDutyDate').max = DATA.termEnd || '';   // the term's last working day; the server checks holidays and breaks
        el('addDutyDate').value = firstWeekday(DATA.today > shownWeek().from ? DATA.today : shownWeek().from);
        el('addDutyError').hidden = true;
        renderAddDutyFor();
        openModal('addDutyModal');
    }

    /** "For PRM — Prof. R. Munasinghe": the lecturer the duty is listed under. */
    function renderAddDutyFor() {
        const c = DATA.courses.find(x => x.code === el('addDutyCourse').value);
        el('addDutyFor').textContent = !c ? ''
            : c.lecturer ? 'Listed under the lecturer in charge: ' + c.lecturer + ' — ' + c.lecturer_name
            : 'This course has no lecturer in charge, so it is listed under you.';
    }

    function sendAddDuty() {
        const body = {
            course_code:    el('addDutyCourse').value,
            title:          el('addDutyName').value.trim(),
            date:           el('addDutyDate').value,
            start_hour:     Number(el('addDutyStart').value),
            duration_hours: Number(el('addDutyLength').value),
            headcount:      Number(el('addDutyHeadcount').value),
            room_code:      el('addDutyRoom').value,
        };
        el('addDutyError').hidden = true;
        if (pending.has('add')) return;
        pending.add('add');
        el('addDutySave').disabled = true;
        sendJson('POST', '/workload/duties', body)
            .then(data => {
                applyServer(data);
                // Show the week the new duty is in.
                const i = DATA.weeks.findIndex(w => body.date >= w.from && body.date <= w.to);
                if (i >= 0) weekIndex = i;
                render();
                closeModal('addDutyModal');
                ttToast.success('Duty added. Fill it, or add people with +.');
            })
            .catch(err => {
                el('addDutyError').textContent = err.message;
                el('addDutyError').hidden = false;
            })
            .finally(() => { pending.delete('add'); el('addDutySave').disabled = false; });
    }

    // ----------------------------------------------------------------- wiring
    // workload_hub.js owns the tab bar and the panel visibility; this only
    // tracks which of its panels to render.
    document.addEventListener('hub:tab', e => {
        const map = { duties: 'duties', free: 'availability' };
        if (!map[e.detail.tab]) return;
        view = map[e.detail.tab];
        render();
    });

    el('autoAllocateBtn').addEventListener('click', () => {
        // The server does the whole shown week in one go, today and later
        // only: first anyone on leave hands over to the cover they named (if
        // that cover passes the same checks), then every short duty is
        // filled, one after another, so each pick counts towards the next.
        const w = shownWeek();
        confirmThen('Auto-allocate ' + w.label + '?',
            'Leave covers are swapped in first, then every short duty from today on is filled with the least-loaded free staff. Everyone added or swapped out is told.',
            'Auto-allocate', false, () => allocateWeek(w));
    });

    function allocateWeek(w) {
        act('allocate-week', 'POST', '/workload/duties/allocate-week', { week: w.from }, (data, results) => {
            const swaps = data.swaps || [];
            const filled = results.filter(x => x.result.picked.length);
            // Extra sessions are never filled here: the Coordinator confirms who takes them.
            const left = data.sessions
                ? `<p class="alloc-line"><i class="fa-solid fa-chalkboard-user"></i> ${esc(data.sessions)} extra session${data.sessions === 1 ? ' still needs' : 's still need'} staff: use Fill on ${data.sessions === 1 ? 'it' : 'each'} to confirm who takes it.</p>`
                : '';
            if (!filled.length && !swaps.length) {
                showAllocationResult('Nothing to allocate', results);
                if (!results.length) {
                    el('allocModalBody').innerHTML = left || '<p class="dir-empty">Every duty from today on is already fully staffed.</p>';
                } else if (left) {
                    el('allocModalBody').insertAdjacentHTML('afterbegin', left);
                }
                return;
            }

            const parts = [];
            if (results.length) parts.push('allocated ' + results.length + ' dut' + (results.length === 1 ? 'y' : 'ies'));
            if (swaps.length) parts.push(swaps.length + ' cover' + (swaps.length === 1 ? '' : 's') + ' swapped in');
            const title = parts.join(', ');
            showAllocationResult(title.charAt(0).toUpperCase() + title.slice(1), results);

            if (left) el('allocModalBody').insertAdjacentHTML('afterbegin', left);
            if (swaps.length) {
                el('allocModalBody').insertAdjacentHTML('afterbegin', `
                    <div class="alloc-result is-ok">
                        <p class="alloc-line">
                            <i class="fa-solid fa-user-shield"></i>
                            Leave covers swapped in: <strong>${esc(swaps.join(', '))}</strong>
                        </p>
                    </div>`);
            }
        });
    }

    el('weekPrev').addEventListener('click', () => { if (weekIndex > 0) { weekIndex--; render(); } });
    el('weekNext').addEventListener('click', () => { if (weekIndex < DATA.weeks.length - 1) { weekIndex++; render(); } });
    el('addDutyBtn').addEventListener('click', openAddDuty);

    el('dutyGrid').addEventListener('click', e => {
        const fill = e.target.closest('[data-fill]');
        if (fill) {
            const id = fill.dataset.fill;
            const fd = duties.find(x => x.id === id);
            if (fd && fd.session_request && hooks.fill.length) { hooks.fill[0](id); return; }
            act('fill|' + id, 'POST', dutyUrl(id, '/fill'), null, (data, results) => {
                const d = duties.find(x => x.id === id);
                showAllocationResult('Filled ' + (d ? d.course : ''), results);
            });
            return;
        }
        const cover = e.target.closest('[data-cover]');
        if (cover) {
            const [id, code] = cover.dataset.cover.split('|');
            const d = duties.find(x => x.id === id);
            const who = d ? (STATE.covers[d.id] || {})[code] || null : null;
            confirmThen('Swap ' + code + ' for ' + (who || 'their cover') + '?',
                code + ' is taken off ' + (d ? d.course : 'this duty') + ' and ' + (who || 'the cover') + ' goes on. Both are told.',
                'Swap', false,
                () => act('cover|' + id, 'POST', dutyUrl(id, '/cover'), { staff_code: code }));
            return;
        }
        // No usable cover: the server drops them and picks a replacement,
        // explaining the choice like any other fill.
        const replace = e.target.closest('[data-replace]');
        if (replace) {
            const [id, code] = replace.dataset.replace.split('|');
            const d = duties.find(x => x.id === id);
            confirmThen('Replace ' + code + '?',
                code + ' is taken off ' + (d ? d.course : 'this duty') + ' and the allocator picks someone else. Both are told.',
                'Replace', true,
                () => act('replace|' + id, 'POST', dutyUrl(id, '/replace'), { staff_code: code }, (data, results) => {
                    const dd = duties.find(x => x.id === id);
                    showAllocationResult('Replaced ' + code + ' on ' + (dd ? dd.course : ''), results);
                }));
            return;
        }
        const cancel = e.target.closest('[data-cancel]');
        if (cancel) { openCancel(cancel.dataset.cancel); return; }
        const swap = e.target.closest('[data-swap]');
        if (swap) { showSwap(swap.dataset.swap); return; }
        const invite = e.target.closest('[data-invite]');
        if (invite) showInvite(invite.dataset.invite);
    });

    el('swapModalBody').addEventListener('click', e => {
        if (swapLoading) return;
        const add = e.target.closest('[data-swap-add]');
        if (add) {
            const [id, code] = add.dataset.swapAdd.split('|');
            act('staff|' + id, 'POST', dutyUrl(id, '/staff'), { staff_code: code }, data => {
                showSwap(id);
                // Added anyway (the Coordinator's call), but say what's wrong.
                (data.warnings || []).forEach(w => ttToast.warning(w));
            });
            return;
        }
        const rm = e.target.closest('[data-swap-remove]');
        if (rm) {
            const [id, code] = rm.dataset.swapRemove.split('|');
            const d = duties.find(x => x.id === id);
            confirmThen('Remove ' + code + '?',
                'Take ' + code + ' off ' + (d ? dutyLine(d) : 'this duty') + '? They are told.',
                'Remove', true,
                () => act('staff|' + id, 'DELETE', dutyUrl(id, '/staff/' + encodeURIComponent(code)), null, () => showSwap(id)));
        }
    });

    // Cancel drawer.
    el('cancelDutyConfirm').addEventListener('click', sendCancel);

    // Add duty drawer.
    el('addDutyCourse').addEventListener('change', renderAddDutyFor);
    el('addDutyForm').addEventListener('submit', e => { e.preventDefault(); sendAddDuty(); });

    [['allocModal', 'allocModalClose', 'allocModalDismiss'],
     ['swapModal', 'swapModalClose', 'swapModalDismiss'],
     ['inviteModal', 'inviteModalClose', 'inviteModalDismiss'],
     ['addDutyModal', 'addDutyClose', 'addDutyCancel'],
     ['cancelDutyModal', 'cancelDutyClose', 'cancelDutyKeep'],
     ['rejectModal', 'rejectClose', 'rejectKeep']].forEach(([modal, close, dismiss]) => {
        el(close).addEventListener('click', () => closeModal(modal));
        el(dismiss).addEventListener('click', () => closeModal(modal));
        el(modal).addEventListener('click', e => { if (e.target === el(modal)) closeModal(modal); });
    });

    document.addEventListener('keydown', e => {
        if (e.key !== 'Escape') return;
        if (hooks.escape.some(f => f())) return;   // Who's free's staff picker first (whos_free.js)
        ['allocModal', 'swapModal', 'inviteModal', 'addDutyModal', 'cancelDutyModal', 'rejectModal']
            .forEach(m => { if (!el(m).hidden) closeModal(m); });
    });

    // What the feature files share (window.DutyScheduler): the payload, the
    // helpers, the server calls and the hooks above. STATE and duties are
    // REPLACED by applyServer(), so they are shared as functions that return
    // the current ones (state(), duties()); setState() replaces STATE.
    // Split 2026-11-29.
    window.DutyScheduler = {
        DATA,
        DAY_KEYS,
        SLOTS,
        WEEKDAYS,
        act,
        applyServer,
        closeModal,
        confirmThen,
        dayName,
        el,
        esc,
        leaveReason,
        onLeave,
        openModal,
        page,
        pending,
        prettyDate,
        render,
        sendJson,
        showAllocationResult,
        staffByCode,
        state: () => STATE,
        setState: next => { STATE = next; },
        duties: () => duties,
        hooks,
    };

    render();
})();
