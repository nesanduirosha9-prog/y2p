// whos_free.js: the Who's free tab: every junior's free slots for one weekday (from
// the timetable rule, leave and duties), or one person's whole week.
// Split out of scheduler.js on 2026-11-29, unchanged; it uses that file's
// payload, helpers and server calls through window.DutyScheduler (so it
// loads after it), and hooks into its render() and Escape key.
(function () {
    const DS = window.DutyScheduler;
    if (!DS) return;   // not the Coordinator's Duties tab
    const { DATA, DAY_KEYS, SLOTS, WEEKDAYS, el, esc, leaveReason, onLeave, prettyDate, staffByCode } = DS;

    let availDay = 'mon';
    let availStaff = null;                          // Who's free: one person's week, or everyone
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
        // A day that doesn't teach (the academic calendar, from the server):
        // a holiday or a break is closed for everyone; on a study leave, exam
        // or evaluation day nobody is in a session, so the timetable blocks no slot.
        const cal = (DATA.calendarDays || {})[iso];
        const closed = cal && !cal.working;
        const free = cal ? (closed ? [] : SLOTS) : (DATA.availability[s.code] || {})[dayKey] || [];
        const leave = onLeave(s.code, iso);
        const blocked = closed || !s.active || s.paused || leave;
        const reason = closed ? cal.why : !s.active ? 'Inactive' : s.paused ? 'Paused' : leave ? leaveReason(s.code, iso) : '';

        // Sessions they cover that day for a colleague on leave (Phase 9):
        // busy then, as in their own sessions.
        const covers = (DATA.covers || []).filter(c => c.to === s.code && c.date === iso);
        // Their approved extra sessions that day (schedule requests, Phase C).
        const extras = (DATA.extraSessions || []).filter(x => x.code === s.code && x.date === iso);

        let count = 0;
        const cells = SLOTS.map(slot => {
            const booked = DS.duties().some(d => d.date === iso && d.assigned.includes(s.code) && d.slots.includes(slot));
            const hour = DATA.slotHours[slot];
            const cover = covers.find(c => hour >= c.start_hour && hour < c.end_hour);
            const extra = extras.find(x => hour >= x.start_hour && hour < x.end_hour);
            const isFree = !blocked && !booked && !cover && !extra && free.includes(slot);
            if (isFree) count++;
            const cls = booked ? 'is-booked' : isFree ? 'is-free' : 'is-busy';
            const t = booked ? 'On duty' : isFree ? 'Free'
                : (blocked ? reason : cover ? `Covering ${cover.from}'s session` : extra ? `Extra ${extra.course} ${extra.type}` : '') || 'Unavailable';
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

    DS.hooks.availability.push(renderAvailability);
    DS.hooks.escape.push(() => {
        if (!el('availStaffPop').hidden) { toggleStaffPop(false); el('availStaffBtn').focus(); return true; }
        return false;
    });
})();
