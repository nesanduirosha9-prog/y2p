// academic_year_new.js — "New academic year" on the Academic Calendar page
// (views/calendar.php, coordinator/CalendarController, models/AcademicYearImport).
//
// A drawer with two steps:
//   1. the form   the year; Copy last year (which year, from which Monday)
//                 or Paste the issued calendar (its rows as text)
//   2. the review POST /calendar/new-year/preview: each semester's weeks as a
//                 strip and as periods, its figures, whether it is new or
//                 replaces a draft, and the notes (what was skipped, what is
//                 not copied). Save as drafts sends the same body with the
//                 preview's token (POST /calendar/new-year), then opens the
//                 first saved semester.
// Everything is read and checked on the server; this script only sends the
// form and draws the answer.
(function () {
    const dataEl = document.getElementById('nyData');
    if (!dataEl) return;
    const D = JSON.parse(dataEl.textContent);

    const el = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const ICONS = { teaching: 'fa-chalkboard-user', break: 'fa-mug-hot', study_leave: 'fa-book-open', exams: 'fa-pen-to-square', evaluation: 'fa-clipboard-check' };
    const KINDS = { teaching: 'Teaching', break: 'Break', study_leave: 'Study leave', exams: 'Exams', evaluation: 'Project evaluation' };
    const parse = iso => { const [y, m, d] = iso.split('-').map(Number); return new Date(Date.UTC(y, m - 1, d)); };
    const short = s => { const d = parse(s); return d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()]; };
    const long = s => { const d = parse(s); return DAYS[d.getUTCDay()] + ' ' + d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()] + ' ' + d.getUTCFullYear(); };
    const plural = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');
    const prevYear = y => { const f = parseInt(y, 10) - 1; return f + '/' + String((f + 1) % 100).padStart(2, '0'); };

    let mode = 'copy';
    let plan = null;           // the last preview (step 2), null on the form

    // ---- the form -----------------------------------------------------------------

    el('nyYear').value = D.year || '';
    el('nySource').innerHTML = (D.years || []).map(y => `<option value="${esc(y)}"${y === D.source ? ' selected' : ''}>${esc(y)}</option>`).join('');
    el('nyStart').value = D.start || '';
    if (!(D.years || []).length) setMode('paste');      // nothing to copy yet

    function setMode(m) {
        mode = m;
        document.querySelectorAll('.ny-mode').forEach(b => b.setAttribute('aria-selected', String(b.dataset.mode === m)));
        el('nyCopy').hidden = m !== 'copy';
        el('nyPaste').hidden = m !== 'paste';
        showForm();
    }

    function body() {
        const b = { year: el('nyYear').value.trim(), mode };
        if (mode === 'copy') { b.source = el('nySource').value; b.start = el('nyStart').value; }
        else b.text = el('nyText').value;
        return b;
    }

    function error(msg) {
        el('nyError').textContent = msg || '';
        el('nyError').hidden = !msg;
    }

    /** Back to step 1: the review is dropped (any change needs a new preview). */
    function showForm() {
        plan = null;
        el('nyForm').hidden = false;
        el('nyResult').hidden = true;
        el('nyPreview').hidden = false;
        el('nySave').hidden = true;
        el('nyBack').textContent = 'Cancel';
        el('nyBack').toggleAttribute('data-close', true);
    }

    document.querySelectorAll('.ny-mode').forEach(b => b.addEventListener('click', () => setMode(b.dataset.mode)));
    // A new year picks the year before it to copy, and its start again comes from that year.
    el('nyYear').addEventListener('change', () => {
        const p = prevYear(el('nyYear').value.trim());
        if ([...el('nySource').options].some(o => o.value === p) && p !== el('nySource').value) {
            el('nySource').value = p;
            el('nyStart').value = '';
        }
    });
    el('nySource').addEventListener('change', () => { el('nyStart').value = ''; });

    // ---- the review ---------------------------------------------------------------

    function send(url, payload) {
        return fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(payload),
        })
            .then(res => res.json().catch(() => ({ success: false, message: 'Unexpected response from the server.' })))
            .catch(() => ({ success: false, message: 'Network error. Please try again.' }));
    }

    function periodTitle(p, weeks) {
        if (p.kind !== 'teaching') return p.name || KINDS[p.kind];
        const nums = weeks.filter(w => w.from >= p.from && w.to <= p.to && w.number).map(w => w.number);
        return nums.length > 1 ? `Teaching · Weeks ${nums[0]}–${nums[nums.length - 1]}` : `Teaching · Week ${nums[0]}`;
    }

    function semesterCard(s) {
        const fig = (label, value) => `<div class="cal-prev-fig"><span>${label}</span><strong>${esc(value)}</strong></div>`;
        const friday = to => { const d = parse(to); d.setUTCDate(d.getUTCDate() - 2); return d.toISOString().slice(0, 10); };
        return `<section class="ny-sem">
            <header class="ny-sem-head">
                <h4>${esc(s.label)}</h4>
                <span class="cal-status is-draft">${s.action === 'replace' ? 'Replaces the draft' : 'New draft'}</span>
            </header>
            <div class="ny-strip" aria-hidden="true">${s.weeks.map(w =>
                `<span class="cal-cell is-${w.kind}" title="${esc(short(w.from) + ': ' + (w.number ? 'Week ' + w.number : (w.name || KINDS[w.kind])))}">${w.number ? w.number : `<i class="fa-solid ${ICONS[w.kind]}"></i>`}</span>`).join('')}</div>
            <div class="cal-prev-figures ny-figures">
                ${fig('Starts', long(s.start))}
                ${fig('Teaching weeks', String(s.teaching_weeks))}
                ${fig('Teaching ends', long(s.teaching_end))}
                ${fig('Semester ends', long(s.term_end))}
            </div>
            <ul class="ny-periods">${s.periods.map(p => `<li class="is-${p.kind}">
                <span class="cal-run-icon"><i class="fa-solid ${ICONS[p.kind]}"></i></span>
                <strong>${esc(periodTitle(p, s.weeks))}</strong>
                <span class="ny-dates">${esc(short(p.from) + ' – ' + short(friday(p.to)))}</span>
                <span class="cal-tag">${plural(p.weeks, 'week')}</span></li>`).join('')}</ul>
            <p class="ny-hols"><i class="fa-solid fa-star"></i> ${s.holidays.length
                ? `${plural(s.holidays.length, 'holiday')}: ${s.holidays.map(h => esc(h.name) + ' <small>(' + esc(short(h.date)) + ')</small>').join(', ')}`
                : 'No holidays yet: add them on the semester\'s page.'}</p>
        </section>`;
    }

    function showPlan(p) {
        plan = p;
        const replacing = p.semesters.filter(s => s.action === 'replace').length;
        el('nyResult').innerHTML = `
            <p class="cal-prev-note is-ok"><i class="fa-solid fa-circle-check"></i>
                ${esc(p.year)}: ${p.semesters.map(s => 'Semester ' + s.semester).join(' and ')}, ${p.mode === 'copy' ? 'copied from ' + esc(p.source) : 'from the pasted calendar'}.
                Nothing is saved until you save it.</p>
            ${replacing ? `<p class="cal-prev-note is-warn"><i class="fa-solid fa-triangle-exclamation"></i> ${replacing === 1 ? 'A draft of this year already exists: its weeks and holidays are replaced.' : 'Drafts of this year already exist: their weeks and holidays are replaced.'}</p>` : ''}
            ${p.semesters.map(semesterCard).join('')}
            ${p.notes.length ? `<div class="cal-prev-block"><h4 class="cal-prev-head"><i class="fa-solid fa-circle-info"></i> Good to know</h4>
                <ul class="cal-prev-list">${p.notes.map(n => `<li>${esc(n)}</li>`).join('')}</ul></div>` : ''}`;
        el('nyForm').hidden = true;
        el('nyResult').hidden = false;
        el('nyPreview').hidden = true;
        el('nySave').hidden = false;
        el('nySave').textContent = p.semesters.length > 1 ? 'Save both as drafts' : 'Save as a draft';
        el('nyBack').textContent = 'Back';
        el('nyBack').toggleAttribute('data-close', false);
        el('nyResult').scrollTop = 0;
    }

    el('nyPreview').addEventListener('click', () => {
        error('');
        el('nyPreview').disabled = true;
        send('/calendar/new-year/preview', body()).then(data => {
            el('nyPreview').disabled = false;
            if (!data.success) { error(data.message || 'Could not read that.'); return; }
            showPlan(data.plan);
        });
    });

    el('nySave').addEventListener('click', () => {
        if (!plan) return;
        el('nySave').disabled = true;
        send('/calendar/new-year', { ...body(), token: plan.token }).then(data => {
            el('nySave').disabled = false;
            if (!data.success) {
                showForm();
                error(data.message || 'Could not save the new year.');
                return;
            }
            const first = data.plan.semesters[0];
            ttToast(data.plan.year + ' saved: ' + data.plan.semesters.map(s => 'Semester ' + s.semester).join(' and ') + (data.plan.semesters.length > 1 ? ' are drafts.' : ' is a draft.'));
            setTimeout(() => { window.location.href = '/calendar?term=' + encodeURIComponent(first.id); }, 700);
        });
    });

    el('nyBack').addEventListener('click', e => {
        if (plan) { e.stopPropagation(); showForm(); }
    });

    // ---- open and close -------------------------------------------------------------

    el('nyOpen').addEventListener('click', () => { error(''); showForm(); el('nyDrawer').hidden = false; el('nyYear').focus(); });
    el('nyDrawer').addEventListener('click', e => {
        if (e.target === el('nyDrawer') || e.target.closest('[data-close]')) el('nyDrawer').hidden = true;
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') el('nyDrawer').hidden = true; });
})();
