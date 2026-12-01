// evaluations.js — the Monthly Reports page (/evaluations, Phase 9) for the
// Coordinator and the In-Charge. Read only.
//
// Draws from #evData (EvaluationsController: WorkReportModel::forReview()):
// every report of the term, drafts included, and a 'none' row for each
// course instructor who hasn't started that month's report. Filters: month
// (the newest by default), status, search. The counts follow the filters
// except the status one, so they always add up. A row opens to show the
// items with the lecturer's ticks and comment. CSV: GET /reports/export.
(function () {
    const dataEl = document.getElementById('evData');
    if (!dataEl) return;
    const DATA = JSON.parse(dataEl.textContent);

    const STATUS = { none: 'Not started', draft: 'Draft', submitted: 'Submitted', evaluated: 'Evaluated' };
    const el = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, m => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]
    ));
    const badge = (code, kind, title) => window.codeBadge ? codeBadge(code, kind, { title }) : esc(code);
    const state = { month: el('evMonth').value, status: '', q: '' };
    const open = new Set();          // rows opened (course|staff|month)
    const keyOf = r => r.course_code + '|' + r.staff_code + '|' + r.month;

    function inScope(r) {            // every filter but the status one
        if (state.month && r.month !== state.month) return false;
        if (!state.q) return true;
        return [r.course_code, r.course_name, r.staff_code, r.staff_name, r.comment, r.evaluated_by]
            .concat(r.items.map(i => i.description)).join(' ').toLowerCase().includes(state.q);
    }

    function detail(r) {
        if (!r.items.length) return '<p class="wr-empty">Nothing written yet.</p>';
        const items = r.items.map(i => {
            const cls = i.acknowledged === true ? 'is-acknowledged' : i.acknowledged === false ? 'is-not-acknowledged' : '';
            const icon = i.acknowledged === true ? '<i class="fa-solid fa-check"></i> ' : i.acknowledged === false ? '<i class="fa-solid fa-xmark"></i> ' : '';
            return `<li class="wr-item ${cls}">${icon}${esc(i.description)}</li>`;
        }).join('');
        return `<ol class="wr-items">${items}</ol>` + (r.comment ? `<p class="wr-comment-read">${esc(r.comment)}</p>` : '');
    }

    function render() {
        const scoped = DATA.reports.filter(inScope);
        const counts = { none: 0, draft: 0, submitted: 0, evaluated: 0 };
        scoped.forEach(r => { counts[r.status]++; });
        el('evCounts').innerHTML = `<div class="wr-count"><strong>${scoped.length}</strong>Expected</div>` +
            Object.keys(counts).map(k => `<div class="wr-count"><strong>${counts[k]}</strong>${STATUS[k]}</div>`).join('');

        const rows = scoped.filter(r => !state.status || r.status === state.status);
        el('evBody').innerHTML = rows.map(r => {
            const k = keyOf(r);
            const main = `
                <tr class="wr-row" data-key="${esc(k)}" aria-expanded="${open.has(k)}">
                    <td>${esc(r.month_label)}</td>
                    <td><div class="lec-identity">${badge(r.course_code, 'course', r.course_name)}<span class="lec-name">${esc(r.course_name)}</span></div></td>
                    <td><div class="lec-identity">${badge(r.staff_code, 'staff', r.staff_name)}<span class="lec-name">${esc(r.staff_name)}</span></div></td>
                    <td><span class="wr-status wr-status-${esc(r.status)}">${STATUS[r.status]}</span></td>
                    <td class="num">${r.items.length || '—'}</td>
                    <td class="num">${r.status === 'evaluated' ? r.acknowledged + ' of ' + r.items.length : '—'}</td>
                    <td>${r.evaluated_by ? badge(r.evaluated_by, 'lecturer', r.evaluated_by_name) : '—'}</td>
                </tr>`;
            return main + (open.has(k) ? `<tr class="wr-detail"><td colspan="7">${detail(r)}</td></tr>` : '');
        }).join('');
        el('evEmpty').hidden = rows.length > 0;

        const q = new URLSearchParams();
        if (DATA.termId) q.set('term', DATA.termId);
        if (state.month) q.set('month', state.month);
        el('evCsv').href = '/reports/export?' + q;
    }

    el('evMonth').addEventListener('change', e => { state.month = e.target.value; render(); });
    el('evSearch').addEventListener('input', e => { state.q = e.target.value.trim().toLowerCase(); render(); });
    el('evStatus').addEventListener('click', e => {
        const b = e.target.closest('[data-status]');
        if (!b) return;
        state.status = b.dataset.status;
        el('evStatus').querySelectorAll('.seg-btn').forEach(x => x.classList.toggle('active', x === b));
        render();
    });
    el('evBody').addEventListener('click', e => {
        const tr = e.target.closest('.wr-row');
        if (!tr) return;
        const k = tr.dataset.key;
        open.has(k) ? open.delete(k) : open.add(k);
        render();
    });

    render();
})();
