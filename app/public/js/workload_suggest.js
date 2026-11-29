// workload_suggest.js: "Suggest allocation": the plan the server works out
// (GET /workload/allocations/suggestion), and Apply / Apply all.
// Split out of workload_matrix.js on 2026-11-29, unchanged; it uses that
// file's rows, helpers and writes through window.WorkloadMatrix (so it loads
// after it), and hooks into its render() and Escape key.
(function () {
    const WM = window.WorkloadMatrix;
    if (!WM) return;   // not the Workload page
    const { assign, courses, el, esc, hrs, move, sendJson, staffByCode, toast, typeLabel } = WM;

    // ------------------------------------------------------ suggest allocation
    // The plan is the server's (GET /workload/allocations/suggestion:
    // AllocationSuggester::plan(), the same two passes this file ran until
    // 2026-11-29: fill the gaps round by round with the lightest person who
    // may join, then at most 6 moves from a heavy person to the lightest one
    // who stays out of the heavy band and ends below the giver).
    //
    // Nothing here saves anything: each suggestion's Apply calls assign() or
    // move(), and the server re-checks it.
    let plan = { steps: [], unfilled: [], untyped: [] };

    /**
     * Fetches the server's plan, then draws it into the drawer, with one
     * Apply per step. Resolves true once it is drawn, false if the server
     * could not be asked (the message is shown, and the old plan is not
     * shown again as if it were current).
     */
    function renderSuggestions() {
        return sendJson('GET', '/workload/allocations/suggestion')
            .then(res => { plan = res; drawSuggestions(); return true; })
            .catch(err => { toast(err.message, 'warning'); return false; });
    }

    function drawSuggestions() {
        // Only steps for courses on this page (the plan is made from the
        // database; a course added since the page loaded needs a reload).
        const byId = id => courses.find(c => c._id === id);
        plan.steps = plan.steps.filter(st => byId(st.course));
        plan.unfilled = plan.unfilled.filter(u => byId(u.course));
        plan.untyped = plan.untyped.filter(id => byId(id));
        const row = (st, i) => {
            const c = byId(st.course);
            const who = st.kind === 'fill'
                ? `<i class="fa-solid fa-plus"></i> ${codeBadge(st.to, 'staff', { title: (staffByCode[st.to] || {}).name })}`
                : `${codeBadge(st.from, 'staff', { title: (staffByCode[st.from] || {}).name })}
                   <i class="fa-solid fa-arrow-right"></i>
                   ${codeBadge(st.to, 'staff', { title: (staffByCode[st.to] || {}).name })}`;
            return `
                <div class="wm-balance-row">
                    <div class="wm-balance-course">
                        ${codeBadge(c.code, 'course', { title: c.name })}
                        <span class="wm-balance-type">${esc(typeLabel(c.type))} · ${hrs(c.hours)}</span>
                    </div>
                    <div class="wm-balance-move">${who}</div>
                    <button type="button" class="btn-secondary-sm" data-apply-step="${i}">Apply</button>
                </div>`;
        };

        const fills = plan.steps.map((st, i) => [st, i]).filter(([st]) => st.kind === 'fill');
        const moves = plan.steps.map((st, i) => [st, i]).filter(([st]) => st.kind === 'move');
        const notes = plan.unfilled.map(u => {
            const c = byId(u.course);
            return `<p class="wm-balance-note">${esc(c.code)} still needs ${esc(u.missing)} more: everyone left is already on it, paused, inactive, or would be overloaded.</p>`;
        }).join('') + (plan.untyped.length
            ? `<p class="wm-balance-note">Set a type first: ${plan.untyped.map(id => esc(byId(id).code)).join(', ')}. Without one, their hours are not known, so nobody is suggested.</p>`
            : '');

        el('wmBalanceBody').innerHTML = (plan.steps.length || notes) ? `
            <p class="wm-balance-intro">Nothing is saved until you press Apply. Each one is checked again by the server.</p>
            ${fills.length || notes ? `<p class="wm-balance-section">Fill gaps · ${fills.length}</p>` : ''}
            ${fills.map(([st, i]) => row(st, i)).join('')}
            ${notes}
            ${moves.length ? `<p class="wm-balance-section">Even out · ${moves.length}</p>` : ''}
            ${moves.map(([st, i]) => row(st, i)).join('')}
        ` : '<p class="dir-empty">Every course has its target and the load is even — nothing to suggest.</p>';

        el('wmBalanceApplyAll').hidden = plan.steps.length === 0;
        el('wmBalanceApplyAll').disabled = false;
    }

    /** Applies one suggestion through the normal mutations. Resolves true if saved. */
    function applyStep(st) {
        return st.kind === 'fill' ? assign(st.course, st.to) : move(st.course, st.from, st.to);
    }

    const balanceBtn = el('wmBalanceBtn');
    if (balanceBtn) {
        balanceBtn.addEventListener('click', () => { renderSuggestions().then(ok => { if (ok) el('wmBalanceModal').hidden = false; }); });
        el('wmBalanceClose').addEventListener('click', () => { el('wmBalanceModal').hidden = true; });
        el('wmBalanceDismiss').addEventListener('click', () => { el('wmBalanceModal').hidden = true; });
        el('wmBalanceModal').addEventListener('click', e => {
            if (e.target === el('wmBalanceModal')) el('wmBalanceModal').hidden = true;
        });

        // One suggestion's Apply: the button says "Applied" only once saved.
        el('wmBalanceBody').addEventListener('click', e => {
            const btn = e.target.closest('[data-apply-step]');
            if (!btn) return;
            const st = plan.steps[Number(btn.dataset.applyStep)];
            if (!st || st.done) return;
            btn.disabled = true;
            applyStep(st).then(saved => {
                if (saved) { st.done = true; btn.outerHTML = '<span class="pill pill-active">Applied</span>'; }
                else btn.disabled = false;
            });
        });

        // Apply all: one step after another (each waits for the server), and
        // stop at the first refusal so nothing is applied on a stale plan.
        // Then work the suggestions out again from what was really saved.
        el('wmBalanceApplyAll').addEventListener('click', () => {
            const todo = plan.steps.filter(st => !st.done);
            const moves = todo.filter(st => st.kind === 'move').length;
            ttConfirm('Apply all ' + todo.length + ' suggestions' + (moves ? ', including ' + moves + ' move' + (moves === 1 ? '' : 's') + ' that take someone off a course' : '') +
                    '? Everyone affected is told.',
                { title: 'Apply all suggestions?', confirmText: 'Apply all' })
                .then(ok => { if (ok) applyAll(todo); });
        });

        function applyAll(todo) {
            const btn = el('wmBalanceApplyAll');
            btn.disabled = true;
            let applied = 0;
            todo.reduce(
                (chain, st) => chain.then(ok => ok ? applyStep(st).then(saved => { if (saved) applied++; return saved; }) : false),
                Promise.resolve(true)
            ).then(allSaved => {
                toast(allSaved ? 'Applied all ' + applied + ' suggestions.' : 'Applied ' + applied + ' of ' + todo.length + '; stopped at the first refusal.', allSaved ? 'success' : 'warning');
                // If the fresh plan cannot be fetched, keep the button usable.
                renderSuggestions().then(ok => { if (!ok) btn.disabled = false; });
            });
        }
    }

    WM.hooks.escape.push(() => {
        if (balanceBtn && !el('wmBalanceModal').hidden) { el('wmBalanceModal').hidden = true; return true; }
        return false;
    });
})();
