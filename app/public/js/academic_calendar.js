// academic_calendar.js — the Academic Calendar page (views/calendar.php,
// coordinator/CalendarController). Phase 9, step 1b.
//
// The page edits a copy of the semester's weeks and holidays; nothing is
// saved until Review (POST /calendar/{term}/preview: what the change does)
// and Apply (PUT /calendar/{term} with the preview's token). The server
// checks everything again; the rules that decide what a date means live only
// in PHP (AcademicCalendar). The only figure worked out here is the teaching
// week numbers of the rows being edited (counting the Teaching rows).
//
// A week row is { kind, name, locked }: its dates come from its place, the
// start Monday + 7 days per row. A locked row (a week that has passed, in the
// current semester) can't change, and nothing can be inserted before it.
(function () {
    const dataEl = document.getElementById('calData');
    if (!dataEl) return;
    let DATA = JSON.parse(dataEl.textContent);

    const el = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    // Dates in UTC, so no timezone can move a Monday.
    const parse = iso => { const [y, m, d] = iso.split('-').map(Number); return new Date(Date.UTC(y, m - 1, d)); };
    const iso = dt => dt.toISOString().slice(0, 10);
    const addDays = (s, n) => { const d = parse(s); d.setUTCDate(d.getUTCDate() + n); return iso(d); };
    const short = s => { const d = parse(s); return d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()]; };
    const long = s => { const d = parse(s); return DAYS[d.getUTCDay()] + ' ' + d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()] + ' ' + d.getUTCFullYear(); };

    let start, weeks, holidays, original;

    /** The edited copy, from the server's payload. */
    function load(data) {
        DATA = data;
        start = data.term.start_date;
        weeks = data.weeks.map(w => ({ kind: w.kind, name: w.kind === 'teaching' ? '' : (w.name || ''), locked: w.locked }));
        holidays = data.holidays.map(h => ({ date: h.date, name: h.name, locked: h.locked }));
        original = snapshot();
    }

    /** What would be sent: also how "unsaved changes" is told. */
    function body() {
        return {
            start_date: start,
            weeks: weeks.map(w => ({ kind: w.kind, name: w.kind === 'teaching' ? '' : w.name.trim() })),
            holidays: holidays.map(h => ({ date: h.date, name: h.name.trim() })),
        };
    }
    const snapshot = () => JSON.stringify(body());

    // ---- drawing ------------------------------------------------------------

    function render() {
        const editable = DATA.editable;
        const lastLocked = weeks.reduce((n, w, i) => (w.locked ? i : n), -1);
        let number = 0;

        el('calWeeks').innerHTML = weeks.map((w, i) => {
            const monday = addDays(start, i * 7);
            const friday = addDays(monday, 4);
            const sunday = addDays(monday, 6);
            const n = w.kind === 'teaching' ? ++number : null;
            const hol = holidays.filter(h => h.date >= monday && h.date <= sunday);
            const off = !editable || w.locked;
            const kinds = Object.entries(DATA.kinds).map(([k, label]) =>
                `<option value="${k}"${k === w.kind ? ' selected' : ''}>${esc(label)}</option>`).join('');
            return `<tr class="cal-week is-${w.kind}${w.locked ? ' is-locked' : ''}" data-i="${i}">
                <td>
                    <span class="cal-dates">${esc(short(monday) + ' – ' + short(friday))}</span>
                    ${hol.map(h => `<span class="cal-hol-chip" title="${esc(h.name)}"><i class="fa-solid fa-star"></i> ${esc(short(h.date))}</span>`).join('')}
                    ${w.locked ? '<span class="cal-lock" title="This week has passed: it can\'t change"><i class="fa-solid fa-lock"></i></span>' : ''}
                </td>
                <td><select class="wm-select cal-kind" data-i="${i}" ${off ? 'disabled' : ''} aria-label="What the week of ${esc(short(monday))} is">${kinds}</select></td>
                <td>${w.kind === 'teaching' ? '<span class="cal-muted">—</span>'
                    : `<input type="text" class="wm-select cal-name" data-i="${i}" maxlength="80" value="${esc(w.name)}" placeholder="${esc(DATA.kinds[w.kind])}" ${off ? 'disabled' : ''} aria-label="Name of the week of ${esc(short(monday))}">`}</td>
                <td class="num">${n === null ? '' : `<strong>Week ${n}</strong>`}</td>
                <td class="num cal-row-actions">${off ? '' : `
                    ${i > lastLocked ? `<button type="button" class="icon-btn" data-insert="${i}" title="Insert a week before this one (a closure: the later weeks move one week on)"><i class="fa-solid fa-arrow-turn-down fa-rotate-180"></i></button>` : ''}
                    <button type="button" class="icon-btn" data-remove="${i}" title="Remove this week (the later weeks move back)"><i class="fa-solid fa-trash-can"></i></button>`}</td>
            </tr>`;
        }).join('');

        el('calHolidays').innerHTML = holidays.length ? holidays.map((h, i) => `<tr>
                <td>${esc(long(h.date))}${h.locked ? ' <span class="cal-lock" title="Passed: it can\'t change"><i class="fa-solid fa-lock"></i></span>' : ''}</td>
                <td>${esc(h.name)}</td>
                <td class="num">${!editable || h.locked ? '' : `<button type="button" class="icon-btn" data-unholiday="${i}" title="Remove this holiday"><i class="fa-solid fa-trash-can"></i></button>`}</td>
            </tr>`).join('')
            : '<tr><td colspan="3" class="dir-empty">No holidays in this semester.</td></tr>';

        // The saved figures (the server's); edits show theirs in Review.
        const t = DATA.term;
        const last = DATA.lastChange;
        el('calSummary').innerHTML = `
            <div class="cal-stat"><span>Teaching weeks</span><strong>${t.weeks}</strong></div>
            <div class="cal-stat"><span>Teaching ends</span><strong>${esc(long(t.end))}</strong></div>
            <div class="cal-stat"><span>Semester ends</span><strong>${esc(long(t.term_end))}</strong><small>after the exams and project evaluation</small></div>
            <p class="cal-last">${last ? 'Last changed by ' + esc(last.name) + ' on ' + esc(long(last.at.slice(0, 10))) : 'As on the printed Academic Calendar'}</p>`;

        el('calStartWrap').hidden = !DATA.canMoveStart;
        el('calStart').value = start;
        el('calAddWeek').hidden = !editable;
        el('calAddHoliday').hidden = !editable;
        el('calActions').hidden = !editable;
        const dirty = snapshot() !== original;
        el('calDirty').hidden = !dirty;
        el('calUndo').disabled = !dirty;
        el('calReview').disabled = !dirty;
    }

    // ---- editing --------------------------------------------------------------

    el('calWeeks').addEventListener('change', e => {
        const i = Number(e.target.dataset.i);
        if (e.target.classList.contains('cal-kind')) {
            weeks[i].kind = e.target.value;
            if (weeks[i].kind === 'teaching') weeks[i].name = '';
            render();
        }
    });
    el('calWeeks').addEventListener('input', e => {
        if (e.target.classList.contains('cal-name')) {
            weeks[Number(e.target.dataset.i)].name = e.target.value;
            const dirty = snapshot() !== original;
            el('calDirty').hidden = !dirty; el('calUndo').disabled = !dirty; el('calReview').disabled = !dirty;
        }
    });
    el('calWeeks').addEventListener('click', e => {
        const ins = e.target.closest('[data-insert]');
        const rem = e.target.closest('[data-remove]');
        if (ins) {
            weeks.splice(Number(ins.dataset.insert), 0, { kind: 'break', name: 'Closure', locked: false });
        } else if (rem) {
            if (weeks.length === 1) return;
            weeks.splice(Number(rem.dataset.remove), 1);
        } else {
            return;
        }
        // A holiday that no longer falls inside the weeks goes with them.
        const lastSunday = addDays(start, weeks.length * 7 - 1);
        holidays = holidays.filter(h => h.locked || h.date <= lastSunday);
        render();
    });
    el('calAddWeek').addEventListener('click', () => {
        if (weeks.length >= DATA.maxWeeks) { ttToast.warning('A semester can have at most ' + DATA.maxWeeks + ' weeks.'); return; }
        weeks.push({ kind: 'break', name: '', locked: false });
        render();
    });
    el('calStart').addEventListener('change', e => {
        const v = e.target.value;
        if (!v || parse(v).getUTCDay() !== 1) { ttToast.warning('The semester must start on a Monday.'); e.target.value = start; return; }
        const shift = Math.round((parse(v) - parse(start)) / 86400000);
        start = v;
        holidays = holidays.map(h => ({ ...h, date: addDays(h.date, shift) }));   // the holidays move with the weeks
        render();
    });

    el('calHolidayAdd').addEventListener('click', () => {
        const date = el('calHolidayDate').value;
        const name = el('calHolidayName').value.trim();
        const err = el('calHolidayError');
        const lastSunday = addDays(start, weeks.length * 7 - 1);
        const why = !date ? 'Pick a date.'
            : [0, 6].includes(parse(date).getUTCDay()) ? long(date) + ' is a weekend: only a weekday can be a holiday.'
            : date < start || date > lastSunday ? long(date) + " is outside the semester's weeks."
            : DATA.term.status === 'published' && date < DATA.today ? long(date) + ' has passed.'
            : holidays.some(h => h.date === date) ? long(date) + ' is already a holiday.'
            : !name ? 'Give the holiday a name.' : '';
        err.textContent = why;
        err.hidden = !why;
        if (why) return;
        holidays.push({ date, name, locked: false });
        holidays.sort((a, b) => a.date.localeCompare(b.date));
        el('calHolidayDate').value = '';
        el('calHolidayName').value = '';
        render();
    });
    el('calHolidays').addEventListener('click', e => {
        const b = e.target.closest('[data-unholiday]');
        if (!b) return;
        holidays.splice(Number(b.dataset.unholiday), 1);
        render();
    });
    el('calUndo').addEventListener('click', () => { load(DATA); render(); });

    // ---- review and apply ----------------------------------------------------------

    function send(url, method, payload) {
        return fetch(url, {
            method,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(payload),
        })
            .then(res => res.json().catch(() => ({ success: false, message: 'Unexpected response from the server.' })))
            .catch(() => ({ success: false, message: 'Network error. Please try again.' }));
    }

    let token = null;
    const url = () => '/calendar/' + encodeURIComponent(DATA.term.id);

    function list(title, rows, line) {
        if (!rows.length) return '';
        return `<h4 class="cal-prev-head">${esc(title)} <span class="cal-count">${rows.length}</span></h4>
            <ul class="cal-prev-list">${rows.map(r => `<li>${line(r)}</li>`).join('')}</ul>`;
    }

    function showPreview(p) {
        const changed = (a, b) => a === b ? esc(long(b)) : `<s>${esc(long(a))}</s> → <strong>${esc(long(b))}</strong>`;
        const booked = p.duties.length + p.requests.length + p.leave.length;
        el('calPreview').innerHTML = `
            <div class="cal-prev-figures">
                <p><span>Teaching weeks</span> ${p.old_weeks === p.teaching_weeks ? p.teaching_weeks : `<s>${p.old_weeks}</s> → <strong>${p.teaching_weeks}</strong>`}</p>
                <p><span>Teaching ends</span> ${changed(p.old_teaching_end, p.teaching_end)}</p>
                <p><span>Semester ends</span> ${changed(p.old_term_end, p.term_end)}</p>
            </div>
            ${p.hours_note ? `<p class="cal-prev-warn"><i class="fa-solid fa-triangle-exclamation"></i> ${esc(p.hours_note)}</p>` : ''}
            ${booked ? `<p class="cal-prev-warn"><i class="fa-solid fa-triangle-exclamation"></i> Applying this cancels what is booked on days that are no longer working days, and tells everyone affected:</p>`
                : '<p class="cal-prev-ok"><i class="fa-solid fa-circle-check"></i> Nothing already booked is affected.</p>'}
            ${list('Duties cancelled', p.duties, d => `<strong>${esc(d.title)}</strong> (${esc(d.course)}) · ${esc(long(d.date))}${d.people.length ? ' · ' + esc(d.people.join(', ')) : ''}<small>${esc(d.why)}</small>`)}
            ${list('Duty request dates removed', p.requests, r => `<strong>${esc(r.title)}</strong> · ${esc(long(r.date))}${r.all ? ' · <em>the request is cancelled (no date left)</em>' : ''}<small>${esc(r.why)}</small>`)}
            ${list('Leave days removed', p.leave, l => `<strong>${esc(l.requester_name)}</strong> · ${esc(long(l.date))} · cover ${esc(l.cover)}<small>${esc(l.why)}</small>`)}
            <p class="cal-prev-note">Everyone in academic staff is told that the calendar changed.</p>`;
        token = p.token;
        el('calDrawer').hidden = false;
    }

    el('calReview').addEventListener('click', () => {
        el('calReview').disabled = true;
        send(url() + '/preview', 'POST', body()).then(data => {
            el('calReview').disabled = false;
            if (!data.success) { ttToast.error(data.message || 'Could not check the change.'); return; }
            showPreview(data.preview);
        });
    });

    el('calApply').addEventListener('click', () => {
        el('calApply').disabled = true;
        send(url(), 'PUT', { ...body(), token }).then(data => {
            el('calApply').disabled = false;
            if (!data.success) { ttToast.error(data.message || 'Could not save the calendar.'); return; }
            el('calDrawer').hidden = true;
            load(data.calendar);
            render();
            const a = data.applied;
            const n = a.duties.length + a.requests.length + a.leave.length;
            ttToast('Calendar saved' + (n ? ': ' + n + ' booking' + (n === 1 ? '' : 's') + ' cancelled, and the people told.' : '.'));
        });
    });

    el('calDrawer').addEventListener('click', e => {
        if (e.target === el('calDrawer') || e.target.closest('[data-close]')) el('calDrawer').hidden = true;
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') el('calDrawer').hidden = true; });

    load(DATA);
    render();
})();
