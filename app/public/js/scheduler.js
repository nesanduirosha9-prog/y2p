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
// emits. The allocation rules also run here in the browser, for the instant
// previews ("Can we fill it?", the swap list); every change is then saved by
// the server (coordinator\DutiesController), which runs the same rules
// again (DutyAllocator) and has the final word. Which tab is
// showing is decided by workload_hub.js, which announces it with `hub:tab`.
//
// ─────────────────────────────────────────────────────────────────────────────
// THE ALLOCATOR
//
// evaluate() below (and DutyAllocator::evaluate() on the server) is a faithful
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
// WHERE THE RULES RUN: the server decides. Every board action (Fill,
// Auto-allocate week, Use cover, Replace, add / remove by hand) is a fetch()
// to coordinator/DutiesController, which applies the same rules in PHP
// (app/services/DutyAllocator.php) and saves the result. The page changes
// only after the server says yes, from the duties it sends back
// (applyServer()). The rules in this file — evaluate(), reasonsAgainst(),
// dutyProblems(), dutyState(), checkRequest() — are PREVIEWS: they draw the
// board's warnings, the picker's reasons and the Requests tab's "Can we fill
// it?" verdict, and agree with the server by design.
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

    const baseLoad = {};
    DATA.load.forEach(l => { baseLoad[l.code] = l; });

    // Working state. duties/requests are mutated as you approve and allocate.
    // `via` records how each person got onto a duty ({ how, note }), and
    // `removed` everyone taken off one — the History tab reads both.
    // The server sends each person's real `via`; 'auto' is only a fallback.
    let duties = DATA.duties.map(freshDuty);
    const removed = [];                             // { duty, code, note }
    let requests = DATA.requests.map(r => Object.assign({}, r));
    let view = 'duties';
    let weekIndex = 0;                              // which of DATA.weeks the board shows
    let availDay = 'mon';
    let availStaff = null;                          // Who's free: one person's week, or everyone
    const selected = new Set();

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
        if (data.cancelled) duties = duties.filter(d => !data.cancelled.includes(d.id));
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

    /** Local date → ISO, from local parts (see isoForDay for why not toISOString). */
    function toIso(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' +
            String(d.getDate()).padStart(2, '0');
    }

    function addWeeks(iso, n) {
        const d = new Date(iso + 'T00:00:00');
        d.setDate(d.getDate() + 7 * n);
        return toIso(d);
    }

    /** Monday of the week `iso` falls in. */
    function weekOf(iso) {
        const d = new Date(iso + 'T00:00:00');
        d.setDate(d.getDate() - (d.getDay() + 6) % 7);
        return toIso(d);
    }


    /** Every date a request runs on: its first date, then weekly for `weeks` weeks. */
    /**
     * Every date a request runs on: the dates its sender ticked (r.dates).
     * (A request without that list falls back to "first date, weekly for
     * `weeks` weeks".)
     */
    function occurrences(r) {
        if (r.dates && r.dates.length) return r.dates.slice();
        return Array.from({ length: Math.max(1, r.weeks || 1) }, (_, k) => addWeeks(r.date, k));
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

    /** Free in every one of these slots on that weekday? */
    function freeForAll(code, dayKey, slots) {
        const row = DATA.availability[code];
        if (!row || !row[dayKey]) return false;
        return slots.every(s => row[dayKey].includes(s));
    }

    /** Already booked on this date at a slot that overlaps? */
    function clashesOn(code, iso, slots, exceptDutyId) {
        return duties.some(d =>
            d.id !== exceptDutyId &&
            d.date === iso &&
            d.assigned.includes(code) &&
            d.slots.some(s => slots.includes(s))
        );
    }

    /**
     * Duty count in the week `iso` falls in — the sort key the spreadsheet
     * uses. Per week, so booking a 4-week request does not make its staff look
     * busier this week than they are.
     */
    function dutyCount(code, iso = DATA.week.from) {
        const wk = weekOf(iso);
        return duties.reduce((n, d) => n + (d.assigned.includes(code) && weekOf(d.date) === wk ? 1 : 0), 0);
    }

    /**
     * Every reason `code` can't take this duty, in the allocator's order. The
     * one rule set behind the allocator, the manual picker and the cover
     * check, so they cannot disagree.
     */
    function reasonsAgainst(code, duty) {
        const s = staffByCode[code];
        const dayKey = weekdayKey(duty.date);
        const out = [];
        if (!s || !s.active) out.push('Inactive');
        else if (s.paused) out.push('Temporarily paused');
        if (onLeave(code, duty.date)) out.push(leaveReason(code, duty.date));
        if (dayKey && !freeForAll(code, dayKey, duty.slots)) out.push('Not free for every slot');
        if (clashesOn(code, duty.date, duty.slots, duty.id)) out.push('Already booked that day');
        return out;
    }

    /** The cover named on this person's leave for that date, or null. */
    function coverFor(code, iso) {
        const l = DATA.leave.find(x => x.code === code && iso >= x.from && iso <= x.to);
        return l && l.cover ? (l.cover[iso] || null) : null;
    }

    /** The cover, but only if they can actually take this duty. */
    function usableCover(code, duty) {
        const cover = coverFor(code, duty.date);
        if (!cover || duty.assigned.includes(cover)) return null;
        return reasonsAgainst(cover, duty).length ? null : cover;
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
    /**
     * Returns { picked, rejected } for one duty without mutating anything.
     * A preview: the server runs the same rules (DutyAllocator::evaluate())
     * when Fill or Auto-allocate is pressed.
     */
    function evaluate(duty) {
        const dayKey = weekdayKey(duty.date);
        const rejected = [];

        if (!dayKey) {
            return { picked: [], rejected: [], fatal: 'That date falls on a weekend — duties are Monday to Friday.' };
        }

        const eligible = [];
        DATA.staff.forEach(s => {
            const code = s.code;
            if (duty.assigned.includes(code)) return;            // already on it

            const why = reasonsAgainst(code, duty);
            if (why.length) { rejected.push({ code, why: why[0] }); return; }

            eligible.push({ code, duties: dutyCount(code, duty.date), hours: (baseLoad[code] || {}).hours || 0 });
        });

        // Fewest duties first; course hours break the tie. This is the fairness
        // rule — the lightest-loaded person is the default pick, not a judgement.
        eligible.sort((a, b) => a.duties - b.duties || a.hours - b.hours || a.code.localeCompare(b.code));

        const need = Math.max(0, duty.headcount - duty.assigned.length);
        return { picked: eligible.slice(0, need).map(e => e.code), rejected, eligible };
    }

    // ------------------------------------------------------------- derivations
    /**
     * Every problem with a duty's current roster, not just double-booking.
     * The spreadsheet only ever checked for duplicates (checkDuplicateAssignments),
     * so somebody rostered onto a slot they are busy in — or a day they are on
     * leave for — sailed through. Anything hand-assigned, or inherited from an
     * older allocation, is re-checked here against the same rules the allocator
     * applies, so the board cannot show a green card over a broken roster.
     */
    function dutyProblems(d) {
        const dayKey = weekdayKey(d.date);
        const out = {};
        d.assigned.forEach(code => {
            const s = staffByCode[code];
            if (clashesOn(code, d.date, d.slots, d.id)) out[code] = 'double-booked';
            else if (onLeave(code, d.date)) out[code] = leaveReason(code, d.date);
            else if (dayKey && !freeForAll(code, dayKey, d.slots)) out[code] = 'not free for every slot';
            else if (s && !s.active) out[code] = 'inactive';
            else if (s && s.paused) out[code] = 'paused';
        });
        return out;
    }

    /**
     * `clashes` are the rostered people who can't actually do it; `covers`
     * maps each of them to a usable leave cover, where there is one.
     */
    function dutyState(d) {
        const problems = dutyProblems(d);
        const clashes = Object.keys(problems);
        if (clashes.length) {
            const covers = {};
            clashes.forEach(code => {
                const cover = usableCover(code, d);
                if (cover) covers[code] = cover;
            });
            return { key: 'clash', clashes, problems, covers };
        }
        if (d.assigned.length >= d.headcount) return { key: 'filled', clashes: [], problems: {}, covers: {} };
        return { key: 'short', clashes: [], problems: {}, covers: {} };
    }

    // --------------------------------------------------------------- rendering
    /** The board's heading and week picker: "Week 14 · 23 Nov – 27 Nov 2026". */
    function renderHeader() {
        const w = shownWeek();
        el('weekHeading').textContent = weekIndex === 0 ? 'Duties this week' : 'Upcoming duties';
        el('weekLabel').textContent = (w.number ? 'Week ' + w.number + ' · ' : '') + w.label;
        el('weekPrev').disabled = weekIndex === 0;
        el('weekNext').disabled = weekIndex >= DATA.weeks.length - 1;
    }

    /**
     * The board: the shown week's duties from today on, one table row each,
     * in date and time order. Earlier days are not shown (they are in
     * History); other weeks are a click on the week picker away.
     */
    function renderWeek() {
        const w = shownWeek();
        const list = duties
            .filter(d => !isPast(d) && d.date >= w.from && d.date <= w.to)
            .sort((a, b) => a.date.localeCompare(b.date) ||
                (SLOT_HOURS[a.slots[0]] || 0) - (SLOT_HOURS[b.slots[0]] || 0));

        el('dutyGrid').innerHTML = list.map(dutyRow).join('');
        el('dutyEmpty').hidden = list.length > 0;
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
        const where = [d.room, d.weeks > 1 ? 'date ' + d.week_no + ' of ' + d.weeks : ''].filter(Boolean).join(' · ');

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
                    ${d.course_name ? `<div class="duty-cell-sub">${esc(d.course_name)}</div>` : ''}
                    ${where ? `<div class="duty-cell-sub">${esc(where)}</div>` : ''}
                </td>
                <td>${codeBadge(d.requester, 'lecturer', { title: d.requester_name || d.requester })}</td>
                <td>
                    <div class="wm-instructors-list">
                        ${chips || '<span class="wm-none">Nobody yet</span>'}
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

    /**
     * Can this request be staffed, week by week? For every date it runs on:
     * which named staff can't make it (and why), and how many places end up
     * filled once the allocator takes the open ones. Read-only — the same
     * probe the approve step then runs for real.
     */
    function checkRequest(r) {
        const named = r.requested_staff || [];
        return occurrences(r).map(date => {
            const probe = { id: '_probe', date, slots: r.slots, headcount: r.headcount, assigned: named.slice() };
            const result = evaluate(probe);
            if (result.fatal) return { date, fatal: result.fatal, filled: 0, problems: [] };
            const problems = named
                .map(code => ({ code, why: reasonsAgainst(code, probe)[0] }))
                .filter(p => p.why);
            return { date, fatal: null, problems, filled: named.length - problems.length + result.picked.length };
        });
    }

    function renderRequests() {
        el('requestsBody').innerHTML = requests.map(r => {
            // Show up front whether this request is even fillable, so the
            // Coordinator is not approving something that cannot be staffed.
            const weeks = checkRequest(r);
            const n = weeks.length;
            const named = r.requested_staff || [];
            const open = Math.max(0, r.headcount - named.length);
            const fatal = weeks.find(w => w.fatal);
            const short = weeks.filter(w => w.filled < r.headcount);

            const verdict = fatal
                ? `<span class="pill pill-danger" title="${esc(fatal.fatal)}">Weekend</span>`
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
            const extra = r.on_course > 0;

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
                        <p class="page-head-sub" style="margin:2px 0 0;">${esc(r.duty)}${r.room ? ` · <span style="white-space:nowrap;">${esc(r.room)}</span>` : ''}</p>
                        ${extra ? `<p class="sched-req-extra" title="The Coordinator has already put ${r.on_course} instructor(s) on ${esc(r.course)}">More people for an existing duty</p>` : ''}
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

    /**
     * ISO date of that weekday in the active week, built from local parts.
     * toISOString() would convert local midnight to UTC, which in Sri Lanka
     * (UTC+5:30) lands on the previous day.
     */
    function isoForDay(dayKey) {
        const d = new Date(DATA.week.from + 'T00:00:00');
        d.setDate(d.getDate() + DAY_KEYS.indexOf(dayKey));
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' +
            String(d.getDate()).padStart(2, '0');
    }

    /**
     * One person × one weekday: the slot cells, how many slots are genuinely
     * free (not on duty, not blocked), and why the whole day is blocked.
     * Leave, inactive and paused beat a free slot.
     */
    function availRow(s, dayKey) {
        const iso = isoForDay(dayKey);
        const free = (DATA.availability[s.code] || {})[dayKey] || [];
        const leave = onLeave(s.code, iso);
        const blocked = !s.active || s.paused || leave;
        const reason = !s.active ? 'Inactive' : s.paused ? 'Paused' : leave ? leaveReason(s.code, iso) : '';

        let count = 0;
        const cells = SLOTS.map(slot => {
            const booked = duties.some(d => d.date === iso && d.assigned.includes(s.code) && d.slots.includes(slot));
            const isFree = !blocked && !booked && free.includes(slot);
            if (isFree) count++;
            const cls = booked ? 'is-booked' : isFree ? 'is-free' : 'is-busy';
            const t = booked ? 'On duty' : isFree ? 'Free' : (reason || 'Unavailable');
            return `<td class="avail-cell ${cls}" title="${esc(slot + ' · ' + t)}"></td>`;
        }).join('');

        return { cells, count, blocked, reason };
    }

    /**
     * Everyone for one weekday, or — with a staff member picked — that
     * person's whole week, one row per day. The day switch only means
     * something in the first mode, so it hides in the second.
     */
    function renderAvailability() {
        const one = availStaff ? staffByCode[availStaff] : null;

        el('availStaffLabel').textContent = one ? one.code + ' · ' + one.name : 'All staff';
        el('availDaySeg').hidden = !!one;
        el('availDaySeg').innerHTML = DAY_KEYS.map(k =>
            `<button type="button" class="seg-btn ${k === availDay ? 'active' : ''}" data-day="${k}">${esc(WEEKDAYS[k].slice(0, 3))}</button>`
        ).join('');

        el('availHead').innerHTML = `
            <tr>
                <th style="width:180px;">${one ? 'Day' : 'Staff'}</th>
                ${SLOTS.map(s => `<th class="avail-slot-head">${esc(s)}</th>`).join('')}
                <th style="width:90px;text-align:right;">Free</th>
            </tr>`;

        const rows = one
            ? DAY_KEYS.map(k => ({
                label: `<strong>${esc(WEEKDAYS[k])}</strong> <span class="wm-sum-courses">${esc(prettyDate(isoForDay(k)))}</span>`,
                r: availRow(one, k),
            }))
            : DATA.staff.map(s => ({
                label: `<div class="lec-identity">${codeBadge(s.code, 'staff')}<span class="lec-name">${esc(s.name)}</span></div>`,
                r: availRow(s, availDay),
            }));

        el('availBody').innerHTML = rows.map(({ label, r }) => `
            <tr class="${r.blocked ? 'avail-blocked' : ''}">
                <td>
                    ${label}
                    ${r.reason ? `<span class="wm-sum-courses">${esc(r.reason)}</span>` : ''}
                </td>
                ${r.cells}
                <td style="text-align:right;"><strong>${r.count}</strong></td>
            </tr>`).join('');
    }

    /** The staff picker's option list, filtered by its search box. */
    function renderStaffOptions() {
        const q = el('availStaffSearch').value.trim().toLowerCase();
        const opts = DATA.staff.filter(s => !q || (s.code + ' ' + s.name).toLowerCase().includes(q));
        el('availStaffList').innerHTML =
            (q ? '' : `<button type="button" class="sched-combo-opt ${availStaff ? '' : 'is-selected'}" data-staff="" role="option">All staff</button>`) +
            opts.map(s => `
                <button type="button" class="sched-combo-opt ${s.code === availStaff ? 'is-selected' : ''}" data-staff="${esc(s.code)}" role="option">
                    ${codeBadge(s.code, 'staff')}<span>${esc(s.name)}</span>
                </button>`).join('') ||
            '<p class="dir-empty">No staff match.</p>';
    }

    function toggleStaffPop(open) {
        el('availStaffPop').hidden = !open;
        el('availStaffBtn').setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            el('availStaffSearch').value = '';
            renderStaffOptions();
            el('availStaffSearch').focus();
        }
    }

    function render() {
        document.dispatchEvent(new CustomEvent('sched:changed', { detail: { rows: historyRows() } }));
        renderHeader();
        // The tab's count is always kept current, whichever tab is open.
        renderRequests();
        if (view === 'duties') renderWeek();
        else renderAvailability();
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
            const problems = dutyProblems(duty);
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

    function showSwap(dutyId) {
        const duty = duties.find(d => d.id === dutyId);
        if (!duty) return;
        el('swapModalTitle').textContent = 'Add staff to ' + duty.course;

        const rows = DATA.staff.map(s => {
            const code = s.code;
            const already = duty.assigned.includes(code);
            const reasons = reasonsAgainst(code, duty);

            return { code, name: s.name, already, reasons, duties: dutyCount(code, duty.date) };
        }).sort((a, b) => a.reasons.length - b.reasons.length || a.duties - b.duties || a.code.localeCompare(b.code));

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
            .then(() => {
                requests = requests.filter(x => x.id !== r.id);
                selected.delete(r.id);
                closeModal('rejectModal');
                rejecting = null;
                render();
                ttToast.success('Rejected — ' + r.requester + ' has been told.');
            })
            .catch(err => ttToast.error(err.message))
            .finally(() => pending.delete('reject'));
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
                    <label><input type="radio" name="cancelScope" value="series"> This and the remaining ${later.length - 1} week${later.length === 2 ? '' : 's'} (until ${esc(prettyDate(later[later.length - 1].date))})</label>
                </div>` : ''}`;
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
            ttToast.success(n > 1 ? n + ' duties cancelled.' : 'Duty cancelled.');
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
            if (!filled.length && !swaps.length) {
                showAllocationResult('Nothing to allocate', results);
                if (!results.length) {
                    el('allocModalBody').innerHTML = '<p class="dir-empty">Every duty from today on is already fully staffed.</p>';
                }
                return;
            }

            const parts = [];
            if (results.length) parts.push('allocated ' + results.length + ' dut' + (results.length === 1 ? 'y' : 'ies'));
            if (swaps.length) parts.push(swaps.length + ' cover' + (swaps.length === 1 ? '' : 's') + ' swapped in');
            const title = parts.join(', ');
            showAllocationResult(title.charAt(0).toUpperCase() + title.slice(1), results);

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
            const who = d ? usableCover(code, d) : null;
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

    // Cancel drawer.
    el('cancelDutyConfirm').addEventListener('click', sendCancel);

    // Add duty drawer.
    el('addDutyCourse').addEventListener('change', renderAddDutyFor);
    el('addDutyForm').addEventListener('submit', e => { e.preventDefault(); sendAddDuty(); });

    el('availDaySeg').addEventListener('click', e => {
        const btn = e.target.closest('[data-day]');
        if (!btn) return;
        availDay = btn.dataset.day;
        renderAvailability();
    });

    // Staff picker: type to narrow, Enter takes the first match, a click
    // anywhere else closes it.
    el('availStaffBtn').addEventListener('click', () => toggleStaffPop(el('availStaffPop').hidden));
    el('availStaffSearch').addEventListener('input', renderStaffOptions);
    el('availStaffSearch').addEventListener('keydown', e => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        const first = el('availStaffList').querySelector('[data-staff]');
        if (first) first.click();
    });
    el('availStaffList').addEventListener('click', e => {
        const opt = e.target.closest('[data-staff]');
        if (!opt) return;
        availStaff = opt.dataset.staff || null;
        toggleStaffPop(false);
        renderAvailability();
    });
    document.addEventListener('click', e => {
        if (!el('availStaffPop').hidden && !e.target.closest('#availStaffCombo')) toggleStaffPop(false);
    });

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
        if (!el('availStaffPop').hidden) { toggleStaffPop(false); el('availStaffBtn').focus(); return; }
        ['allocModal', 'swapModal', 'inviteModal', 'addDutyModal', 'cancelDutyModal', 'rejectModal']
            .forEach(m => { if (!el(m).hidden) closeModal(m); });
    });

    render();
})();
