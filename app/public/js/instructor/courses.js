// courses.js — My Courses for lecturers (instructor/my_courses.php, Phase 9).
//
// Two tabs. Courses is server-rendered. Monthly reports is drawn here from
// #wrData (WorkReportModel::forLecturer(): the submitted and evaluated
// reports of the lecturer's courses). A submitted report shows its items with
// a checkbox each and one comment box; "Save evaluation" sends
// POST /reports/{id}/evaluate (WorkReportsController) once, then the card
// turns read only with the ticks and the comment. Nothing is kept in the
// browser: every figure comes from the server.
(function () {
    const dataEl = document.getElementById('wrData');
    const list = document.getElementById('wrList');
    if (!dataEl || !list) return;

    const DATA = JSON.parse(dataEl.textContent);
    const filters = { month: '', course: '', status: 'submitted' };
    const el = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, m => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]
    ));
    const badge = (code, kind, title) => window.codeBadge ? codeBadge(code, kind, { title }) : esc(code);
    const shortDate = iso => iso ? new Date(iso.replace(' ', 'T')).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : '';

    // ---------------------------------------------------------------- tabs
    const tabs = el('coursesTabs');
    function showTab(name) {
        tabs.querySelectorAll('.course-tab').forEach(t => {
            const on = t.dataset.tab === name;
            t.classList.toggle('active', on);
            t.setAttribute('aria-selected', on);
        });
        document.querySelectorAll('.courses-panel').forEach(p => {
            const on = p.id === 'courses-panel-' + name;
            p.hidden = !on;
            p.classList.toggle('active', on);
        });
    }
    tabs.addEventListener('click', e => {
        const b = e.target.closest('[data-tab]');
        if (b) showTab(b.dataset.tab);
    });
    // A course's Reports button: that course's reports, every status.
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-show-reports]');
        if (!b) return;
        filters.course = b.dataset.showReports;
        el('wrCourse').value = filters.course;
        setStatus('');
        showTab('reports');
    });

    // ------------------------------------------------------------- filters
    el('wrMonth').addEventListener('change', e => { filters.month = e.target.value; render(); });
    el('wrCourse').addEventListener('change', e => { filters.course = e.target.value; render(); });
    function setStatus(s) {
        filters.status = s;
        el('wrStatus').querySelectorAll('.seg-btn').forEach(b => b.classList.toggle('active', b.dataset.status === s));
        render();
    }
    el('wrStatus').addEventListener('click', e => {
        const b = e.target.closest('[data-status]');
        if (b) setStatus(b.dataset.status);
    });

    // ------------------------------------------------------------ rendering
    function card(r) {
        const open = r.status === 'submitted';
        const items = r.items.map(i => open
            ? `<li class="wr-item"><label class="wr-check"><input type="checkbox" value="${i.position}" checked> <span>${esc(i.description)}</span></label></li>`
            : `<li class="wr-item ${i.acknowledged ? 'is-acknowledged' : 'is-not-acknowledged'}"
                   title="${i.acknowledged ? 'Acknowledged' : 'Not acknowledged'}">
                   <i class="fa-solid ${i.acknowledged ? 'fa-check' : 'fa-xmark'}"></i> ${esc(i.description)}</li>`
        ).join('');
        const tail = open ? `
            <textarea class="wr-comment" maxlength="${DATA.maxComment}" placeholder="One comment for ${esc(r.staff_name)} (optional)"></textarea>
            <div class="wr-actions">
                <span class="wr-msg" role="status">Untick what you don't acknowledge. An evaluation can't be changed afterwards.</span>
                <button type="button" class="btn-primary" data-evaluate>Save evaluation</button>
            </div>` : `
            ${r.comment ? `<p class="wr-comment-read">${esc(r.comment)}</p>` : ''}
            <p class="wr-note">${r.acknowledged} of ${r.items.length} acknowledged · evaluated by ${esc(r.evaluated_by || '—')} on ${esc(shortDate(r.evaluated_at))}</p>`;
        return `
            <article class="wr-card" data-id="${esc(r.id)}">
                <header class="wr-card-head">
                    <div class="lec-identity">
                        ${badge(r.staff_code, 'staff', r.staff_name)}
                        <span class="lec-name">${esc(r.staff_name)}</span>
                    </div>
                    <span class="wr-lecturer">${badge(r.course_code, 'course', r.course_name)} · ${esc(r.month_label)}</span>
                    <span class="wr-note">submitted ${esc(shortDate(r.submitted_at))}</span>
                    <span class="wr-status wr-status-${esc(r.status)}">${r.status === 'submitted' ? 'To evaluate' : 'Evaluated'}</span>
                </header>
                <ol class="wr-items">${items}</ol>
                ${tail}
            </article>`;
    }

    function render() {
        const rows = DATA.reports.filter(r =>
            (!filters.month || r.month === filters.month) &&
            (!filters.course || r.course_code === filters.course) &&
            (!filters.status || r.status === filters.status));
        list.innerHTML = rows.map(card).join('') || `<p class="dir-empty">${
            filters.status === 'submitted' ? 'Nothing to evaluate here.' : 'No reports match.'}</p>`;
    }

    // ------------------------------------------------------------ evaluate
    list.addEventListener('click', async e => {
        const btn = e.target.closest('[data-evaluate]');
        if (!btn) return;
        const cardEl = btn.closest('.wr-card');
        const r = DATA.reports.find(x => x.id === cardEl.dataset.id);
        const ticks = Array.from(cardEl.querySelectorAll('.wr-check input:checked')).map(i => Number(i.value));
        if (!(await ttConfirm(`Save your evaluation of ${r.staff_name}'s ${r.month_label} report for ${r.course_code}? ` +
            `${ticks.length} of ${r.items.length} items acknowledged.`, { title: 'Save evaluation', confirmText: 'Save' }))) return;

        const msg = cardEl.querySelector('.wr-msg');
        btn.disabled = true;
        msg.textContent = 'Saving…';
        msg.classList.remove('is-error');
        const res = await fetch('/reports/' + encodeURIComponent(r.id) + '/evaluate', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ acknowledged: ticks, comment: cardEl.querySelector('.wr-comment').value }),
        }).then(x => x.json()).catch(() => ({ success: false, message: 'Network error. Please try again.' }));
        if (!res.success) {
            btn.disabled = false;
            msg.textContent = res.message || 'Could not save.';
            msg.classList.add('is-error');
            return;
        }
        Object.assign(r, res.report);
        cardEl.outerHTML = card(r);
        if (window.ttToast) ttToast('Evaluation saved. ' + r.staff_name + ' has been told.');
    });

    render();
})();
