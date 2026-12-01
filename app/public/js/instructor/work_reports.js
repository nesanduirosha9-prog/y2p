// work_reports.js — My Workload's Monthly reports tab (Phase 9).
//
// One card per course per month (WorkReportModel::forInstructor(), newest
// month first, read from #wrData). In the current term the instructor lists
// the month's work, one line per item, and saves a draft or submits it to the
// course's lecturer. A submitted report can still be edited until it is
// evaluated; then it is read only. The instructor sees only the status,
// never the lecturer's ticks or comment.
//
// Writes: PUT /reports (draft), POST /reports/submit (WorkReportsController).
// Each answer carries the saved report, which replaces the card.
(function () {
    const dataEl = document.getElementById('wrData');
    const list = document.getElementById('wrList');
    if (!dataEl || !list) return;

    const DATA = JSON.parse(dataEl.textContent);
    const STATUS = { none: 'Not started', draft: 'Draft', submitted: 'Submitted', evaluated: 'Evaluated' };
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, m => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]
    ));
    const keyOf = r => r.course + '|' + r.month;
    const badge = (code, kind, title) => window.codeBadge ? codeBadge(code, kind, { title }) : esc(code);

    function send(url, method, body) {
        return fetch(url, {
            method,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body),
        })
            .then(res => res.json().catch(() => ({ success: false, message: 'Unexpected response from the server.' })))
            .catch(() => ({ success: false, message: 'Network error. Please try again.' }));
    }

    const canEditReport = r => DATA.canEdit && r.status !== 'evaluated';

    /** One item line: an input when editable, else text. */
    function itemRow(text, editable) {
        return editable
            ? `<li class="wr-item"><input type="text" class="wr-item-input" maxlength="${DATA.maxLength}" value="${esc(text)}" placeholder="What did you do? e.g. Ran the Week 6 lab">
                   <button type="button" class="wr-item-x" data-wr-remove title="Remove this line" aria-label="Remove this line">&times;</button></li>`
            : `<li class="wr-item">${esc(text)}</li>`;
    }

    function card(r) {
        const editable = canEditReport(r);
        const items = r.items.length || !editable ? r.items : [''];
        const body = items.length
            ? `<ol class="wr-items">${items.map(t => itemRow(t, editable)).join('')}</ol>`
            : '<p class="wr-empty">Nothing written.</p>';
        const actions = editable ? `
            <div class="wr-actions">
                <button type="button" class="btn-secondary wr-add" data-wr-add><i class="fa-solid fa-plus"></i> Add a line</button>
                <span class="wr-msg" role="status"></span>
                <button type="button" class="btn-secondary" data-wr-save>Save draft</button>
                <button type="button" class="btn-primary" data-wr-submit>${r.status === 'submitted' ? 'Submit again' : 'Submit'}</button>
            </div>` : '';
        const note = r.status === 'evaluated' ? '<p class="wr-note">Evaluated by the course\'s lecturer.</p>'
            : r.status === 'submitted' ? '<p class="wr-note">Sent to the course\'s lecturer. You can still change it until it is evaluated.</p>'
            : '';
        return `
            <article class="wr-card" data-wr-key="${esc(keyOf(r))}">
                <header class="wr-card-head">
                    <div class="lec-identity">
                        ${badge(r.course, 'course', r.course_name)}
                        <span class="lec-name">${esc(r.course_name)}</span>
                    </div>
                    ${r.lecturer ? `<span class="wr-lecturer">Lecturer ${badge(r.lecturer, 'lecturer', r.lecturer_name)}</span>` : ''}
                    <span class="wr-status wr-status-${esc(r.status)}">${esc(STATUS[r.status] || r.status)}</span>
                </header>
                ${body}${note}${actions}
            </article>`;
    }

    function render() {
        if (!DATA.reports.length) {
            list.innerHTML = '<p class="dir-empty">No reports: you are not an instructor on any course this semester.</p>';
            return;
        }
        const months = [];
        const byMonth = {};
        DATA.reports.forEach(r => {
            if (!byMonth[r.month]) { byMonth[r.month] = []; months.push(r.month); }
            byMonth[r.month].push(r);
        });
        list.innerHTML = months.map((m, i) => {
            const rs = byMonth[m];
            const done = rs.filter(r => r.status === 'submitted' || r.status === 'evaluated').length;
            return `
                <details class="wr-month"${i === 0 ? ' open' : ''}>
                    <summary><strong>${esc(rs[0].month_label)}</strong>
                        <span class="wr-month-count">${done} of ${rs.length} submitted</span></summary>
                    ${rs.map(card).join('')}
                </details>`;
        }).join('');
    }

    /** The card's lines, as typed (empty ones are dropped by the server). */
    function itemsOf(cardEl) {
        return Array.from(cardEl.querySelectorAll('.wr-item-input')).map(i => i.value);
    }

    async function save(cardEl, submit) {
        const r = DATA.reports.find(x => keyOf(x) === cardEl.dataset.wrKey);
        const msg = cardEl.querySelector('.wr-msg');
        if (submit && !(await ttConfirm(`Submit your ${r.month_label} report for ${r.course} to its lecturer?`,
            { title: 'Submit report', confirmText: 'Submit' }))) return;
        cardEl.querySelectorAll('button').forEach(b => { b.disabled = true; });
        msg.textContent = 'Saving…';
        const res = await send(submit ? '/reports/submit' : '/reports', submit ? 'POST' : 'PUT',
            { course: r.course, month: r.month, items: itemsOf(cardEl) });
        if (!res.success) {
            cardEl.querySelectorAll('button').forEach(b => { b.disabled = false; });
            msg.textContent = res.message || 'Could not save.';
            msg.classList.add('is-error');
            return;
        }
        Object.assign(r, res.report);
        cardEl.outerHTML = card(r);
        if (window.ttToast) ttToast(submit ? 'Report submitted.' : 'Draft saved.');
    }

    list.addEventListener('click', e => {
        const cardEl = e.target.closest('.wr-card');
        if (!cardEl) return;
        if (e.target.closest('[data-wr-add]')) {
            const ol = cardEl.querySelector('.wr-items');
            if (ol.children.length >= DATA.maxItems) return;
            ol.insertAdjacentHTML('beforeend', itemRow('', true));
            ol.lastElementChild.querySelector('input').focus();
        } else if (e.target.closest('[data-wr-remove]')) {
            const ol = cardEl.querySelector('.wr-items');
            e.target.closest('.wr-item').remove();
            if (!ol.children.length) ol.insertAdjacentHTML('beforeend', itemRow('', true));
        } else if (e.target.closest('[data-wr-save]')) {
            save(cardEl, false);
        } else if (e.target.closest('[data-wr-submit]')) {
            save(cardEl, true);
        }
    });
    // Enter in a line adds the next one.
    list.addEventListener('keydown', e => {
        if (e.key === 'Enter' && e.target.classList.contains('wr-item-input')) {
            e.preventDefault();
            e.target.closest('.wr-card').querySelector('[data-wr-add]').click();
        }
    });

    render();
})();
