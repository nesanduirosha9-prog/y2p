// academic_calendar.js — the Academic Calendar page (views/calendar.php,
// coordinator/CalendarController). Phase 9, step 1b.
//
// The page edits a copy of the semester's weeks and holidays; nothing is
// saved until Review (POST /calendar/{term}/preview: what the change does)
// and Apply (PUT /calendar/{term} with the preview's token). The server
// checks everything again; the rules that decide what a date means live only
// in PHP (AcademicCalendar). The only figures worked out here are for the
// rows being edited: the teaching week numbers (counting the Teaching rows)
// and how the rows group into periods.
//
// A week row is { kind, name, locked }: its dates come from its place, the
// start Monday + 7 days per row. A locked row (a week that has started, in the
// current semester) can't change, and nothing can be inserted before it.
//
// Drawn, top to bottom:
//   the strip    one block per week, coloured by kind; click to jump to it
//   the periods  runs of equal weeks, like the printed calendar ("Teaching ·
//                Weeks 1–7"), each folding open to its weeks; a period that
//                has fully passed starts folded
//   holidays     each with the week it falls in
//   the save bar only while something is unsaved
(function () {
    const dataEl = document.getElementById('calData');
    if (!dataEl) return;
    let DATA = JSON.parse(dataEl.textContent);

    const el = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const STRIP_LABEL = { break: 'B', study_leave: 'SL', exams: 'E', evaluation: 'PE' };   // the strip's short marks
    // Dates in UTC, so no timezone can move a Monday.
    const parse = iso => { const [y, m, d] = iso.split('-').map(Number); return new Date(Date.UTC(y, m - 1, d)); };
    const iso = dt => dt.toISOString().slice(0, 10);
    const addDays = (s, n) => { const d = parse(s); d.setUTCDate(d.getUTCDate() + n); return iso(d); };
    const short = s => { const d = parse(s); return d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()]; };
    const dayShort = s => { const d = parse(s); return DAYS[d.getUTCDay()] + ' ' + short(s); };
    const long = s => { const d = parse(s); return DAYS[d.getUTCDay()] + ' ' + d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()] + ' ' + d.getUTCFullYear(); };
    const plural = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');

    let start, weeks, holidays, original;
    let open = new Set();          // the Mondays of the periods shown open
    let showAll = false;

    /** The edited copy, from the server's payload. */
    function load(data) {
        DATA = data;
        start = data.term.start_date;
        weeks = data.weeks.map(w => ({ kind: w.kind, name: w.kind === 'teaching' ? '' : (w.name || ''), locked: w.locked }));
        holidays = data.holidays.map(h => ({ date: h.date, name: h.name, locked: h.locked }));
        original = snapshot();
        // Open: every period with a week still to come; folded: the passed ones.
        open = new Set(runsOf().filter(r => !r.locked).map(r => r.from));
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

    /** Each row with its dates and teaching number. */
    function rows() {
        let n = 0;
        return weeks.map((w, i) => {
            const from = addDays(start, i * 7);
            return { ...w, i, from, fri: addDays(from, 4), to: addDays(from, 6), number: w.kind === 'teaching' ? ++n : null,
                     today: DATA.today >= from && DATA.today <= addDays(from, 6) };
        });
    }

    /** Runs of equal weeks (kind + name): the printed calendar's periods. */
    function runsOf() {
        const out = [];
        rows().forEach(r => {
            const last = out[out.length - 1];
            if (last && last.kind === r.kind && last.name === r.name) {
                last.weeks.push(r);
            } else {
                out.push({ kind: r.kind, name: r.name, from: r.from, weeks: [r] });
            }
        });
        out.forEach(run => {
            run.locked = run.weeks.every(w => w.locked);
            run.today = run.weeks.some(w => w.today);
        });
        return out;
    }

    function runTitle(run) {
        if (run.kind === 'teaching') {
            const a = run.weeks[0].number, b = run.weeks[run.weeks.length - 1].number;
            return a === b ? 'Teaching · Week ' + a : 'Teaching · Weeks ' + a + '–' + b;
        }
        return run.name || DATA.kinds[run.kind];
    }

    const kindLabel = k => DATA.kinds[k];
    const holidaysIn = (from, to) => holidays.filter(h => h.date >= from && h.date <= to);

    // ---- drawing ------------------------------------------------------------

    function render() {
        const editable = DATA.editable;
        const all = rows();
        const runs = runsOf();
        const lastLocked = weeks.reduce((n, w, i) => (w.locked ? i : n), -1);
        const t = DATA.term;

        // -- the summary: the semester's facts in one line
        const statusPill = { published: ['Current', 'pill-active'], archived: ['Archived', 'pill-muted'], draft: ['Draft', 'pill-muted'], pending_approval: ['Waiting for approval', 'pill-warn'] }[t.status] || [t.status, 'pill-muted'];
        el('calTitle').innerHTML = `${esc(t.label)} <span class="pill ${statusPill[1]}">${esc(statusPill[0])}</span>`;
        const nowRow = all.find(r => r.today);
        const now = nowRow
            ? (nowRow.number ? `Week <b>${nowRow.number}</b> of ${t.weeks}` : `This week: <b>${esc(nowRow.name || kindLabel(nowRow.kind))}</b>`)
            : (DATA.today < start ? `Starts <b>${esc(long(start))}</b>` : 'Over');
        const last = DATA.lastChange;
        el('calFacts').innerHTML = [
            now,
            `<b>${t.weeks}</b> teaching weeks`,
            `teaching ends <b>${esc(dayShort(t.end))}</b>`,
            `semester ends <b>${esc(dayShort(t.term_end))}</b> <span class="cal-quiet">(after exams and evaluation)</span>`,
            last ? `<span class="cal-quiet" title="${esc(last.name)}">last changed by ${esc(last.by)}, ${esc(short(last.at.slice(0, 10)))}</span>`
                 : '<span class="cal-quiet">as printed</span>',
        ].map(x => `<span>${x}</span>`).join('');

        // The strip, and a month label over the first week of each month.
        el('calStrip').innerHTML = all.map(r => {
            const hol = holidaysIn(r.from, r.to);
            const what = r.number ? 'Week ' + r.number : (r.name || kindLabel(r.kind));
            return `<button type="button" class="cal-cell is-${r.kind}${r.today ? ' is-today' : ''}${r.locked ? ' is-past' : ''}" data-jump="${r.i}"
                        title="${esc(short(r.from) + ' – ' + short(r.fri) + ': ' + what + (hol.length ? ' · ' + hol.map(h => h.name).join(', ') : ''))}">
                        ${r.number || STRIP_LABEL[r.kind] || ''}${hol.length ? '<i class="cal-cell-dot"></i>' : ''}
                    </button>`;
        }).join('');
        let month = '';
        el('calMonths').innerHTML = all.map(r => {
            const m = MONTHS[parse(r.from).getUTCMonth()];
            const label = m !== month ? m : '';
            month = m;
            return `<span>${label}</span>`;
        }).join('');
        el('calLegend').innerHTML = Object.keys(DATA.kinds).map(k =>
            `<span class="cal-key is-${k}"><i></i>${esc(kindLabel(k))}${STRIP_LABEL[k] ? ` <small>${STRIP_LABEL[k]}</small>` : ''}</span>`).join('')
            + '<span class="cal-key is-holiday"><i></i>Holiday</span><span class="cal-key is-today"><i></i>This week</span>';

        // -- the periods: a group row each, then its weeks when open
        el('calWeeks').innerHTML = runs.map(run => {
            const isOpen = showAll || open.has(run.from);
            const first = run.weeks[0], lastW = run.weeks[run.weeks.length - 1];
            const hol = holidaysIn(first.from, lastW.to);
            const meta = [
                run.today ? '<span class="pill pill-active cal-pill">This week</span>' : '',
                hol.length ? `<span class="cal-meta">${plural(hol.length, 'holiday')}</span>` : '',
                `<span class="cal-meta">${plural(run.weeks.length, 'week')}</span>`,
                run.locked ? '<span class="cal-meta"><i class="fa-solid fa-lock"></i> Passed</span>' : '',
            ].join('');
            return `<tr class="cal-group is-${run.kind}${isOpen ? ' is-open' : ''}${run.locked ? ' is-past' : ''}">
                <td colspan="5">
                    <button type="button" class="cal-group-btn" data-toggle="${esc(run.from)}" aria-expanded="${isOpen}">
                        <i class="fa-solid fa-chevron-right cal-chev"></i>
                        <span class="cal-dot"></span>
                        <span class="cal-group-title" data-title-for="${esc(run.from)}">${esc(runTitle(run))}</span>
                        <span class="cal-group-dates">${esc(short(first.from) + ' – ' + short(lastW.fri))}</span>
                        <span class="cal-group-meta">${meta}</span>
                    </button>
                </td>
            </tr>${isOpen ? nameBar(run, editable) + run.weeks.map(r => weekRow(r, editable, lastLocked)).join('') : ''}`;
        }).join('');

        // -- holidays, each with the week it falls in
        el('calHolidayCount').textContent = holidays.length || '';
        el('calHolidayCount').hidden = !holidays.length;
        el('calHolidays').innerHTML = holidays.length ? holidays.map((h, i) => {
            const r = all.find(x => h.date >= x.from && h.date <= x.to);
            const where = r ? (r.number ? 'Week ' + r.number : (r.name || kindLabel(r.kind))) : 'outside the weeks';
            return `<tr class="wm-data-row${h.locked ? ' is-past' : ''}">
                <td class="cal-col-dates"><strong>${esc(dayShort(h.date))}</strong> <span class="cal-quiet">${parse(h.date).getUTCFullYear()}</span></td>
                <td>${esc(h.name)}</td>
                <td class="cal-quiet">${r ? `<span class="cal-dot is-${r.kind}"></span> ` : ''}${esc(where)}</td>
                <td class="cal-col-actions">${!editable || h.locked
                    ? (h.locked ? '<span class="cal-lock" title="Passed: it can\'t change"><i class="fa-solid fa-lock"></i></span>' : '')
                    : `<button type="button" class="icon-btn" data-unholiday="${i}" title="Remove this holiday" aria-label="Remove ${esc(h.name)}"><i class="fa-solid fa-xmark"></i></button>`}</td>
            </tr>`;
        }).join('') : '<tr><td colspan="4" class="dir-empty">No holidays in this semester.</td></tr>';

        el('calStartWrap').hidden = !DATA.canMoveStart;
        el('calStart').value = start;
        el('calExpandAll').textContent = showAll ? 'Fold passed weeks' : 'Show all weeks';
        el('calWeeksFoot').hidden = !editable;
        el('calAddHoliday').hidden = !editable;
        markDirty();
    }

    function weekRow(r, editable, lastLocked) {
        const off = !editable || r.locked;
        const hol = holidaysIn(r.from, r.to);
        const kinds = Object.entries(DATA.kinds).map(([k, label]) =>
            `<option value="${k}"${k === r.kind ? ' selected' : ''}>${esc(label)}</option>`).join('');
        return `<tr class="wm-data-row cal-week is-${r.kind}${r.locked ? ' is-locked' : ''}${r.today ? ' is-today' : ''}" id="calWeek${r.i}">
            <td class="cal-col-week">${r.number ? `<b>${r.number}</b>` : '<span class="cal-quiet">—</span>'}</td>
            <td class="cal-col-dates">${esc(short(r.from) + ' – ' + short(r.fri))}${r.today ? ' <span class="pill pill-active cal-pill">This week</span>' : ''}</td>
            <td class="cal-col-kind">
                <select class="wm-select cal-kind" data-i="${r.i}" ${off ? 'disabled' : ''} aria-label="What the week of ${esc(short(r.from))} is">${kinds}</select>
            </td>
            <td class="cal-week-hol">${hol.map(h => `<span title="${esc(h.name)}"><b>${esc(dayShort(h.date))}</b> ${esc(h.name)}</span>`).join('')}</td>
            <td class="cal-col-actions"><div class="cal-actions">${r.locked ? '<span class="cal-lock" title="This week has started: it can\'t change"><i class="fa-solid fa-lock"></i></span>' : off ? '' : `
                ${r.i > lastLocked ? `<button type="button" class="icon-btn" data-insert="${r.i}" title="Insert a week before this one (a closure: the later weeks move one week on)" aria-label="Insert a week before ${esc(short(r.from))}"><i class="fa-regular fa-calendar-plus"></i></button>` : ''}
                <button type="button" class="icon-btn" data-remove="${r.i}" title="Remove this week (the later weeks move back)" aria-label="Remove the week of ${esc(short(r.from))}"><i class="fa-regular fa-trash-can"></i></button>`}</div></td>
        </tr>`;
    }

    /**
     * A named period (anything but teaching): its name, once, at the top of
     * its weeks. It names every week of the period (the printed calendar's
     * row text, e.g. "Christmas & New Year Vacation").
     */
    function nameBar(run, editable) {
        if (run.kind === 'teaching') return '';
        const off = !editable || run.locked;
        const idx = run.weeks.map(w => w.i).join(',');
        return `<tr class="cal-namebar">
            <td colspan="5">
                <label for="calName${run.weeks[0].i}">Name on the calendar</label>
                <input type="text" id="calName${run.weeks[0].i}" class="wm-select cal-name" data-weeks="${idx}" data-run="${esc(run.from)}" maxlength="80"
                       value="${esc(run.name)}" placeholder="${esc(kindLabel(run.kind))}" ${off ? 'disabled' : ''}>
            </td>
        </tr>`;
    }

    /** The save bar: shown only while the copy differs from what was loaded. */
    function markDirty() {
        const now = JSON.parse(snapshot()), was = JSON.parse(original);
        const changedWeeks = Math.max(now.weeks.length, was.weeks.length) === 0 ? 0
            : Array.from({ length: Math.max(now.weeks.length, was.weeks.length) }, (_, i) =>
                JSON.stringify(now.weeks[i]) !== JSON.stringify(was.weeks[i])).filter(Boolean).length;
        const hNow = new Set(now.holidays.map(h => h.date + h.name)), hWas = new Set(was.holidays.map(h => h.date + h.name));
        const changedHol = [...hNow].filter(x => !hWas.has(x)).length + [...hWas].filter(x => !hNow.has(x)).length;
        const dirty = changedWeeks + changedHol > 0 || now.start_date !== was.start_date;
        el('calSavebar').hidden = !DATA.editable || !dirty;
        const parts = [];
        if (now.start_date !== was.start_date) parts.push('a new start');
        // An inserted or removed week moves every later one: say that, not "N weeks changed".
        const grown = now.weeks.length - was.weeks.length;
        if (grown) parts.push((grown > 0 ? '+' : '−') + plural(Math.abs(grown), 'week') + ' (' + now.weeks.length + ' instead of ' + was.weeks.length + ')');
        else if (changedWeeks) parts.push(plural(changedWeeks, 'week') + ' changed');
        if (changedHol) parts.push(plural(changedHol, 'holiday change'));
        el('calDirtyText').textContent = 'Unsaved: ' + (parts.join(', ') || 'changes');
    }

    // ---- editing --------------------------------------------------------------

    el('calWeeks').addEventListener('change', e => {
        if (!e.target.classList.contains('cal-kind')) return;
        const i = Number(e.target.dataset.i);
        weeks[i].kind = e.target.value;
        weeks[i].name = '';                       // a new kind: its own (unnamed) period until named
        keepOpen(i);
        render();
    });
    el('calWeeks').addEventListener('input', e => {
        if (!e.target.classList.contains('cal-name')) return;
        e.target.dataset.weeks.split(',').forEach(i => { weeks[Number(i)].name = e.target.value; });
        // The period's title follows while typing; no redraw, so the field keeps its focus.
        const title = el('calWeeks').querySelector(`[data-title-for="${e.target.dataset.run}"]`);
        if (title) title.textContent = e.target.value.trim() || DATA.kinds[weeks[Number(e.target.dataset.weeks.split(',')[0])].kind];
        markDirty();
    });
    el('calWeeks').addEventListener('focusout', e => {
        // A renamed week may join or leave a period: regroup once typing is done.
        // (Not when focus moves to a button in the list: its click redraws, and
        // redrawing first would swallow that click.)
        if (!e.target.classList.contains('cal-name')) return;
        if (e.relatedTarget && e.relatedTarget.closest && e.relatedTarget.closest('#calWeeks button')) return;
        keepOpen(Number(e.target.dataset.weeks.split(',')[0]));
        render();
    });
    el('calWeeks').addEventListener('click', e => {
        const tog = e.target.closest('[data-toggle]');
        const ins = e.target.closest('[data-insert]');
        const rem = e.target.closest('[data-remove]');
        if (tog) {
            const key = tog.dataset.toggle;
            open.has(key) ? open.delete(key) : open.add(key);
            showAll = false;
            render();
            return;
        }
        if (ins) {
            const i = Number(ins.dataset.insert);
            weeks.splice(i, 0, { kind: 'break', name: 'Closure', locked: false });
            keepOpen(i);
        } else if (rem) {
            if (weeks.length === 1) return;
            const i = Number(rem.dataset.remove);
            weeks.splice(i, 1);
            keepOpen(Math.min(i, weeks.length - 1));
        } else {
            return;
        }
        // A holiday that no longer falls inside the weeks goes with them.
        const lastSunday = addDays(start, weeks.length * 7 - 1);
        holidays = holidays.filter(h => h.locked || h.date <= lastSunday);
        render();
    });
    /** After an edit, the period holding week $i stays open (its key may have changed). */
    function keepOpen(i) {
        const run = runsOf().find(r => r.weeks.some(w => w.i === i));
        if (run) open.add(run.from);
    }

    // ---- tabs: Weeks | Holidays (the Workload page's tab bar) ------------------
    function showTab(name) {
        document.querySelectorAll('[data-cal-tab]').forEach(b => {
            const on = b.dataset.calTab === name;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on);
        });
        el('calPanelWeeks').hidden = name !== 'weeks';
        el('calPanelHolidays').hidden = name !== 'holidays';
    }
    el('calTabs').addEventListener('click', e => {
        const b = e.target.closest('[data-cal-tab]');
        if (b) showTab(b.dataset.calTab);
    });

    el('calStrip').addEventListener('click', e => {
        const b = e.target.closest('[data-jump]');
        if (!b) return;
        showTab('weeks');
        const i = Number(b.dataset.jump);
        keepOpen(i);
        render();
        const row = el('calWeek' + i);
        if (row) {
            row.scrollIntoView({ behavior: 'smooth', block: 'center' });
            row.classList.add('is-flash');
            setTimeout(() => row.classList.remove('is-flash'), 1400);
        }
    });
    el('calExpandAll').addEventListener('click', () => { showAll = !showAll; render(); });

    el('calAddWeek').addEventListener('click', () => {
        if (weeks.length >= DATA.maxWeeks) { ttToast.warning('A semester can have at most ' + DATA.maxWeeks + ' weeks.'); return; }
        weeks.push({ kind: 'break', name: '', locked: false });
        keepOpen(weeks.length - 1);
        render();
    });
    el('calStart').addEventListener('change', e => {
        const v = e.target.value;
        if (!v || parse(v).getUTCDay() !== 1) { ttToast.warning('The semester must start on a Monday.'); e.target.value = start; return; }
        const shift = Math.round((parse(v) - parse(start)) / 86400000);
        start = v;
        holidays = holidays.map(h => ({ ...h, date: addDays(h.date, shift) }));   // the holidays move with the weeks
        open = new Set([...open].map(k => addDays(k, shift)));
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

    function list(icon, title, rows, line) {
        if (!rows.length) return '';
        return `<div class="cal-prev-block">
            <h4 class="cal-prev-head"><i class="fa-solid ${icon}"></i> ${esc(title)} <span class="cal-count">${rows.length}</span></h4>
            <ul class="cal-prev-list">${rows.map(r => `<li>${line(r)}</li>`).join('')}</ul></div>`;
    }

    function showPreview(p) {
        const fig = (label, a, b, fmt) => `<div class="cal-prev-fig${a !== b ? ' is-changed' : ''}"><span>${label}</span>
            <strong>${a === b ? esc(fmt(b)) : `<s>${esc(fmt(a))}</s> <i class="fa-solid fa-arrow-right"></i> ${esc(fmt(b))}`}</strong></div>`;
        const booked = p.duties.length + p.requests.length + p.leave.length;
        el('calPreview').innerHTML = `
            <div class="cal-prev-figures">
                ${fig('Teaching weeks', p.old_weeks, p.teaching_weeks, String)}
                ${fig('Teaching ends', p.old_teaching_end, p.teaching_end, dayShort)}
                ${fig('Semester ends', p.old_term_end, p.term_end, dayShort)}
            </div>
            ${p.hours_note ? `<p class="cal-prev-note is-warn"><i class="fa-solid fa-scale-unbalanced"></i> ${esc(p.hours_note)}</p>` : ''}
            ${booked ? `<p class="cal-prev-note is-warn"><i class="fa-solid fa-triangle-exclamation"></i> Applying this cancels ${plural(booked, 'booking')} on days that are no longer working days, and tells everyone affected.</p>`
                : '<p class="cal-prev-note is-ok"><i class="fa-solid fa-circle-check"></i> Nothing already booked is affected.</p>'}
            ${list('fa-user-clock', 'Duties cancelled', p.duties, d => `<strong>${esc(d.title)}</strong> <span>${esc(d.course)} · ${esc(long(d.date))}${d.people.length ? ' · ' + esc(d.people.join(', ')) : ''}</span><small>${esc(d.why)}</small>`)}
            ${list('fa-inbox', 'Duty request dates removed', p.requests, r => `<strong>${esc(r.title)}</strong> <span>${esc(long(r.date))}${r.all ? ' · <em>the request is cancelled (no date left)</em>' : ''}</span><small>${esc(r.why)}</small>`)}
            ${list('fa-calendar-minus', 'Leave days removed', p.leave, l => `<strong>${esc(l.requester_name)}</strong> <span>${esc(long(l.date))} · cover ${esc(l.cover)}</span><small>${esc(l.why)}</small>`)}
            <p class="cal-prev-note"><i class="fa-regular fa-bell"></i> All academic staff are told that the calendar changed.</p>`;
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
            ttToast('Calendar saved' + (n ? ': ' + plural(n, 'booking') + ' cancelled, and the people told.' : '.'));
        });
    });

    el('calDrawer').addEventListener('click', e => {
        if (e.target === el('calDrawer') || e.target.closest('[data-close]')) el('calDrawer').hidden = true;
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') el('calDrawer').hidden = true; });

    load(DATA);
    render();
})();
