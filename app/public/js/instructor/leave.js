// Instructor Leave JS: the Upcoming leave / History tabs (each with type and
// date-range filters) and the Request / Edit Leave panel (multi-date
// calendar picker + partial-day toggle + a cover person per date), rendered
// from the `leaveData` payload that LeaveController::index() embeds.
//
// Leave is approved on paper outside the system, so saving only records it —
// there is no status. It stays in Upcoming until its last day has passed,
// then moves to History. It can be cancelled before its first day, and
// changed until its last: the days that have started stay as they were.
//
// Phase 9 step 2 (the server checks all of it again):
//   - the calendar offers only working days of the semester (payload
//     `calendar`: a weekend, a holiday or a break is greyed, the reason on hover);
//   - the hours are 8:00-17:00, and today only times still ahead (`now`);
//   - each day's cover list comes from GET /leave/cover-options: what you
//     would miss that day, and who is free to cover it (the others greyed,
//     with the reason).
//
// Saves go to the server (LeaveController): POST /leave creates, PUT
// /leave/{id} edits, DELETE /leave/{id} cancels. Each success answers with
// the saved record, which replaces the local copy. Table cells come from
// js/leave_cells.js, shared with the Coordinator's Leave Requests page.
document.addEventListener('DOMContentLoaded', () => {
    const dataEl = document.getElementById('leaveData');
    if (!dataEl || !window.leaveCells) return;

    const cells = window.leaveCells;
    const payload = JSON.parse(dataEl.textContent);
    const TODAY = payload.today;
    let leaves = payload.records || [];

    // Who may cover: same rank, active, never the member themselves. Covers
    // share the member's rank, so they share its badge style too.
    const COVERS = payload.covers || [];
    const COVER_BADGE = payload.rank === 'senior' ? 'code-badge--lecturer' : 'code-badge--staff';
    const NOW = payload.now || '00:00';
    const CAL = payload.calendar;                    // null: no semester is published
    const CLOSED = (CAL && CAL.closed) || {};
    /** Why a day can't be picked, or '' when it can (the server checks again). */
    function closedWhy(dateStr, dateObj) {
        if (dateStr < TODAY) return 'This day has passed.';
        if (dateObj.getDay() === 0 || dateObj.getDay() === 6) return 'A weekend.';
        if (!CAL) return 'No semester is published.';
        if (dateStr === TODAY && NOW >= '16:30') return 'The working day is nearly over.';
        if (dateStr === TODAY && lockedHours !== undefined && editingId && lockedDates.length
            && ((lockedHours && lockedHours.from) || payload.dayStart) <= NOW) {
            return "Today's hours of this leave have already started.";
        }
        if (dateStr < CAL.first || dateStr > CAL.last) return 'Outside ' + CAL.label + '.';
        return CLOSED[dateStr] || '';
    }
    /** A leave's days that have started (an edit keeps them as they were), as on the server. */
    function startedDays(rec) {
        const started = (rec.time_from || payload.dayStart) <= NOW;
        return rec.days.map(d => d.date).filter(d => d < TODAY || (d === TODAY && started));
    }

    function isUpcoming(l) { return l.end_date >= TODAY; }

    function fmtTime(t) {
        if (!t) return '';
        const [h, m] = t.split(':').map(Number);
        const suffix = h >= 12 ? 'PM' : 'AM';
        const hour12 = h % 12 || 12;
        return `${hour12}:${String(m).padStart(2, '0')} ${suffix}`;
    }

    /** Escapes for HTML text AND quoted attributes (title="…", data-…="…"): & < > " '. */
    function esc(str) {
        return String(str ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function toast(message, isError) {
        isError ? ttToast.error(message) : ttToast(message);
    }

    /** fetch() + JSON, resolving to { success, message, ... } even on a network or parse failure. */
    function send(url, method, body) {
        return fetch(url, {
            method,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: body === undefined ? undefined : JSON.stringify(body),
        })
            .then(res => res.json().catch(() => ({ success: false, message: 'Unexpected response from the server.' })))
            .catch(() => ({ success: false, message: 'Network error. Please try again.' }));
    }

    /** Each leave day with its cover on one line: "Mon 26 Oct  MNA". */
    function dayCovers(l) {
        if (!l.days.length) return '<span class="leave-none">None</span>';
        const DAY = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const label = iso => { const d = new Date(iso + 'T00:00:00'); return `${DAY[d.getDay()]} ${d.getDate()} ${MON[d.getMonth()]}`; };
        return `<ul class="lv-days">${l.days.map(d => `
            <li class="${d.date === TODAY ? 'is-today' : d.date < TODAY ? 'is-past' : ''}">
                <span class="lv-day">${esc(label(d.date))}</span>
                ${cells.badge(d.cover_code, l.requester_rank, d.cover_name)}
                <span class="lv-cover-name">${esc(d.cover_name)}</span>
            </li>`).join('')}</ul>`;
    }

    function cellsOf(l) {
        return `<td class="lv-col-dates">${cells.dates(l, TODAY)}</td>
                <td>${cells.type(l)}</td>
                <td>${cells.hours(l)}</td>
                <td>${dayCovers(l)}</td>
                <td class="lv-reason">${cells.reason(l)}</td>`;
    }

    // ---- One page: Upcoming on top, History under it (one shared filter) ----
    const page = document.getElementById('lvPage');
    const BLANK = { type: 'all', from: '', to: '' };
    let filter = { ...BLANK };
    const SECTIONS = {
        upcoming: {
            pick: l => isUpcoming(l),
            order: (a, b) => a.start_date.localeCompare(b.start_date),
            empty: 'No upcoming leave. Use Request leave to record some.',
            columns: 6,
            hint: 'Cancel up to the day before it starts; change it until its last day.',
        },
        history: {
            pick: l => !isUpcoming(l),
            order: (a, b) => b.start_date.localeCompare(a.start_date),
            empty: 'No past leave yet.',
            columns: 6,
            hint: 'Leave whose last day has passed.',
        },
    };

    function matches(l, f) {
        if (f.type !== 'all' && l.leave_type !== f.type) return false;
        // Overlap with the picked range, not containment.
        if (f.from && l.end_date < f.from) return false;
        if (f.to && l.start_date > f.to) return false;
        return true;
    }

    function rowOf(key, l) {
        const now = l.start_date <= TODAY && l.end_date >= TODAY;
        if (key === 'history') return `<tr class="wm-data-row">${cellsOf(l)}<td class="lv-col-actions"></td></tr>`;   // same columns as Upcoming, so they line up
        // Same rules as the server: edit while a day is still ahead, cancel before the first day.
        const editable = startedDays(l).length < l.days.length;
        const actions = (editable ? `<button type="button" class="btn-secondary-sm" data-edit-id="${esc(l.id)}">Edit</button>` : '')
            + (l.start_date > TODAY ? `<button type="button" class="btn-ghost lv-cancel" data-cancel-id="${esc(l.id)}">Cancel</button>` : '');
        return `<tr class="wm-data-row${now ? ' is-now' : ''}">${cellsOf(l)}<td class="lv-col-actions"><div class="lv-actions">${actions}</div></td></tr>`;
    }

    function renderSection(key) {
        const sec = SECTIONS[key];
        const all = leaves.filter(sec.pick).sort(sec.order);
        const list = all.filter(l => matches(l, filter));
        const filtered = Object.keys(BLANK).some(k => filter[k] !== BLANK[k]);

        page.querySelector(`[data-rows="${key}"]`).innerHTML = list.length
            ? list.map(l => rowOf(key, l)).join('')
            : `<tr><td colspan="${sec.columns}" class="dir-empty">${esc(filtered && all.length ? 'No leave matches these filters.' : sec.empty)}</td></tr>`;
        page.querySelector(`[data-summary="${key}"]`).textContent = filtered ? `Showing ${list.length} of ${all.length}` : sec.hint;
        page.querySelector(`[data-count="${key}"]`).textContent = all.length;
    }

    function renderAll() {
        Object.keys(SECTIONS).forEach(renderSection);
        page.querySelector('[data-filters] [data-clear]').hidden = !Object.keys(BLANK).some(k => filter[k] !== BLANK[k]);
    }

    const filterBar = page.querySelector('[data-filters]');
    filterBar.addEventListener('input', e => {
        const name = e.target.dataset.filter;
        if (!name) return;
        filter[name] = e.target.value;
        renderAll();
    });
    filterBar.querySelector('[data-clear]').addEventListener('click', () => {
        filter = { ...BLANK };
        filterBar.querySelectorAll('[data-filter]').forEach(input => { input.value = BLANK[input.dataset.filter]; });
        renderAll();
    });

    // Old links with ?tab=history land on History.
    if (page.dataset.open === 'history') {
        requestAnimationFrame(() => document.getElementById('lvHistory').scrollIntoView({ block: 'start' }));
    }

    page.querySelector('[data-rows="upcoming"]').addEventListener('click', async (e) => {
        const editBtn = e.target.closest('[data-edit-id]');
        if (editBtn) {
            const rec = leaves.find(l => l.id === editBtn.dataset.editId);
            if (rec) openPanel(rec);
            return;
        }

        const btn = e.target.closest('[data-cancel-id]');
        if (!btn) return;
        const id = btn.dataset.cancelId;
        const ok = await ttConfirm('It will be removed, and your cover staff will be told they are no longer needed.', {
            title: 'Cancel this leave?',
            confirmText: 'Cancel leave',
            cancelText: 'Keep it',
            danger: true,
        });
        if (!ok) return;

        btn.disabled = true;
        send('/leave/' + encodeURIComponent(id), 'DELETE').then(data => {
            if (!data.success) {
                btn.disabled = false;
                toast(data.message || 'Could not cancel the leave.', true);
                return;
            }
            leaves = leaves.filter(l => l.id !== id);
            renderAll();
            toast('Leave cancelled.');
        });
    });

    // ---- Request Leave panel (docked, not a modal — see lvRequestPanel) ----
    const panel = document.getElementById('lvRequestPanel');
    const openBtn = document.getElementById('requestLeaveBtn');
    const closeBtn = document.getElementById('closeLeaveModal');
    const cancelBtn = document.getElementById('cancelLeaveModal');
    if (!panel || !openBtn) { renderAll(); return; }

    // The server's today (app\core\Clock), not the browser's: a demo or test
    // date must open on its own month.
    let viewDate = new Date(TODAY + 'T00:00:00');
    let selectedDates = [];
    let isPartialDay = false;
    let perDayCover = {}; // { 'YYYY-MM-DD': { code: 'MKO', name: 'Mr. Kojo Amoah' } }
    let editingId = null; // id of the leave being edited, null for a new one
    let lockedDates = []; // an edited leave's days that have started: kept as they were
    let coverInfo = {};   // date => { covering: [...], options: [{code, name, available, why}] } (the server's)
    let coverSeq = 0;     // only the latest cover-options answer is used
    let lockedHours = null; // an edited leave that has started: { from, to } (null = full day) — they can't change

    function fmt(date) {
        const y = date.getFullYear();
        const m = String(date.getMonth() + 1).padStart(2, '0');
        const d = String(date.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
    }

    function formatDayLabel(dateStr) {
        const [y, m, d] = dateStr.split('-').map(Number);
        const dateObj = new Date(y, m - 1, d);
        const days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return `${days[dateObj.getDay()]} ${d} ${months[m - 1]}`;   // e.g. Mon 7 Dec
    }

    function renderCalendar() {
        const label = document.getElementById('lvCalendarLabel');
        const grid = document.getElementById('lvCalendarGrid');
        const monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        label.textContent = `${monthNames[viewDate.getMonth()]} ${viewDate.getFullYear()}`;

        const firstOfMonth = new Date(viewDate.getFullYear(), viewDate.getMonth(), 1);
        const daysInMonth = new Date(viewDate.getFullYear(), viewDate.getMonth() + 1, 0).getDate();
        const leadingBlanks = (firstOfMonth.getDay() + 6) % 7; // Monday-first grid

        let html = '';
        for (let i = 0; i < leadingBlanks; i++) html += '<button type="button" class="lv-day lv-day-empty" disabled></button>';
        for (let d = 1; d <= daysInMonth; d++) {
            const dateObj = new Date(viewDate.getFullYear(), viewDate.getMonth(), d);
            const dateStr = fmt(dateObj);
            const classes = ['lv-day'];
            if (selectedDates.includes(dateStr)) classes.push('lv-day-selected');
            if (dateStr === TODAY) classes.push('lv-day-today');
            // Only working days of the semester can be picked (the server refuses the rest too).
            const locked = lockedDates.includes(dateStr);
            const why = locked ? 'Already started: it stays as it was.' : closedWhy(dateStr, dateObj);
            if (dateStr < TODAY) classes.push('lv-day-past');
            else if (dateObj.getDay() === 0 || dateObj.getDay() === 6) classes.push('lv-day-weekend');
            else if (why) classes.push(CLOSED[dateStr] ? 'lv-day-closed' : 'lv-day-past');
            if (locked) classes.push('lv-day-locked');
            html += `<button type="button" class="${classes.join(' ')}" data-date="${dateStr}"${why ? ` disabled title="${esc(why)}"` : ''}>${d}</button>`;
        }
        grid.innerHTML = html;

        grid.querySelectorAll('.lv-day:not([disabled])').forEach(btn => {
            btn.addEventListener('click', () => {
                const dateStr = btn.dataset.date;
                const idx = selectedDates.indexOf(dateStr);
                if (idx > -1) selectedDates.splice(idx, 1); else selectedDates.push(dateStr);
                // Today, once the working day has started: only hours still ahead.
                if (idx === -1 && dateStr === TODAY && NOW >= payload.dayStart && !isPartialDay && !lockedDates.length) {
                    setPartial(true);
                    ttToast.info('Today has started, so only hours still ahead can be taken.');
                }
                renderCalendar();
                renderSelectedChips();
                renderPerDayCoverCards();
                refreshTimes();
                loadCoverOptions();
                validateForm();
            });
        });
    }

    function renderSelectedChips() {
        const host = document.getElementById('lvSelectedDates');
        const badge = document.getElementById('lvDateCountBadge');
        selectedDates.sort();

        if (badge) {
            if (selectedDates.length > 0) {
                badge.textContent = `${selectedDates.length} ${selectedDates.length === 1 ? 'Day' : 'Days'}`;
                badge.style.display = 'inline-flex';
            } else {
                badge.style.display = 'none';
            }
        }

        host.innerHTML = selectedDates.map(d => lockedDates.includes(d)
            ? `<span class="lv-date-chip is-locked" title="Already started: it stays as it was"><span><i class="fa-solid fa-lock"></i> ${esc(formatDayLabel(d))}</span></span>`
            : `<span class="lv-date-chip"><span>${esc(formatDayLabel(d))}</span> <button type="button" data-date="${d}" title="Remove ${esc(formatDayLabel(d))}" aria-label="Remove ${esc(formatDayLabel(d))}"><i class="fa-solid fa-xmark"></i></button></span>`
        ).join('');
        host.querySelectorAll('button').forEach(btn => {
            btn.addEventListener('click', () => {
                const idx = selectedDates.indexOf(btn.dataset.date);
                if (idx > -1) selectedDates.splice(idx, 1);
                renderCalendar();
                renderSelectedChips();
                renderPerDayCoverCards();
                refreshTimes();
                loadCoverOptions();
                validateForm();
            });
        });
    }

    function renderPerDayCoverCards() {
        const container = document.getElementById('lvPerDayCoverContainer');
        const applyAllBtn = document.getElementById('lvApplyAllBtn');
        if (!container) return;

        // Purge unselected dates from perDayCover dictionary
        Object.keys(perDayCover).forEach(d => {
            if (!selectedDates.includes(d)) delete perDayCover[d];
        });

        if (selectedDates.length === 0) {
            container.innerHTML = `
                <div class="lv-no-dates-cover-hint" id="lvNoDatesCoverHint">
                    Select dates from the calendar above to assign cover staff.
                </div>
            `;
            if (applyAllBtn) applyAllBtn.style.display = 'none';
            return;
        }

        selectedDates.sort();

        const hasAnyAssignment = selectedDates.some(d => !!perDayCover[d]);
        if (applyAllBtn) {
            applyAllBtn.style.display = (selectedDates.length > 1 && hasAnyAssignment) ? 'inline-flex' : 'none';
        }

        let html = '<div class="lv-per-day-list">';
        selectedDates.forEach(d => {
            const assigned = perDayCover[d];
            const hasAssigned = !!assigned;
            const info = coverInfo[d];
            // What you would miss that day (the server's answer), above its cover list.
            const missLine = lockedDates.includes(d) ? ''
                : !info ? '<p class="lv-miss is-loading"><i class="fa-solid fa-spinner fa-spin"></i> Checking what you would miss, and who is free…</p>'
                : info.unchecked ? '<p class="lv-miss is-warn"><i class="fa-solid fa-triangle-exclamation"></i> Could not check who is free; the cover is checked when you save.</p>'
                : info.covering.length
                    ? `<p class="lv-miss"><i class="fa-solid fa-person-chalkboard"></i> You would miss: ${info.covering.map(c => `<strong>${esc(c.what)}</strong> ${esc(c.hours)}`).join(', ')}</p>`
                    : '<p class="lv-miss is-none"><i class="fa-regular fa-circle-check"></i> Nothing of yours to cover in these hours; a cover is still named.</p>';

            if (lockedDates.includes(d)) {
                html += `
                <div class="lv-per-day-card is-locked" data-date="${esc(d)}">
                    <div class="lv-per-day-card-header">
                        <span class="lv-card-date-badge"><i class="fa-solid fa-lock"></i> ${esc(formatDayLabel(d))}</span>
                        <span class="lv-card-note">Started: stays as it was</span>
                    </div>
                    <div class="lv-locked-cover"><span class="code-badge ${COVER_BADGE}">${esc(assigned ? assigned.code : '')}</span> ${esc(assigned ? assigned.name : '')}</div>
                </div>`;
                return;
            }

            let triggerHtml = '';
            if (hasAssigned) {
                triggerHtml = `
                    <span class="lv-combobox-selected-text">
                        <span class="code-badge ${COVER_BADGE}" style="margin-right: 6px;">${esc(assigned.code)}</span>
                        <strong>${esc(assigned.name)}</strong>
                    </span>
                    <button type="button" class="lv-combobox-clear-btn" data-clear-date="${esc(d)}" title="Clear assignment"><i class="fa-solid fa-xmark"></i></button>
                `;
            } else {
                triggerHtml = `
                    <span class="lv-combobox-selected-text">
                        <span class="lv-combobox-placeholder">Select cover staff…</span>
                    </span>
                    <i class="fa-solid fa-chevron-down lv-combobox-chevron"></i>
                `;
            }

            // The server's list (free first, the others greyed with the reason),
            // or every colleague while it loads.
            const options = info ? info.options : COVERS.map(c => ({ ...c, available: true, why: null }));
            const itemsHtml = options.map(inst => {
                const isSel = hasAssigned && assigned.code === inst.code;
                if (!inst.available) {
                    return `
                    <div class="lv-combobox-item is-unavailable" aria-disabled="true" data-search="${esc(inst.code + ' ' + inst.name)}" title="${esc(inst.why)}">
                        <span class="code-badge ${COVER_BADGE}">${esc(inst.code)}</span>
                        <span class="lv-combobox-name">${esc(inst.name)}<small>${esc(inst.why)}</small></span>
                    </div>`;
                }
                return `
                    <div class="lv-combobox-item ${isSel ? 'selected' : ''}" data-date="${esc(d)}" data-code="${esc(inst.code)}" data-name="${esc(inst.name)}" data-search="${esc(inst.code + ' ' + inst.name)}">
                        <span class="code-badge ${COVER_BADGE}">${esc(inst.code)}</span>
                        <span class="lv-combobox-name">${esc(inst.name)}</span>
                        ${isSel ? '<i class="fa-solid fa-check" style="color: #2563eb; font-size: 11px;"></i>' : ''}
                    </div>
                `;
            }).join('');
            const freeCount = info ? info.options.filter(o => o.available).length : null;

            html += `
                <div class="lv-per-day-card" data-date="${esc(d)}">
                    <div class="lv-per-day-card-header">
                        <span class="lv-card-date-badge"><i class="fa-regular fa-calendar"></i> ${esc(formatDayLabel(d))}</span>
                        ${hasAssigned ? '<span style="font-size: 11px; color: #10b981; font-weight: 700;"><i class="fa-solid fa-circle-check"></i> Assigned</span>' : '<span style="font-size: 11px; color: #ef4444; font-weight: 700;"><i class="fa-solid fa-circle-exclamation"></i> Required</span>'}
                    </div>
                    ${missLine}
                    ${freeCount === 0 ? '<p class="lv-miss is-warn"><i class="fa-solid fa-triangle-exclamation"></i> Nobody is free to cover this day: choose other hours or another day.</p>' : ''}
                    <div class="lv-combobox" data-date="${esc(d)}">
                        <div class="lv-combobox-trigger" tabindex="0">
                            ${triggerHtml}
                        </div>
                        <div class="lv-combobox-dropdown" hidden>
                            <div class="lv-combobox-search-wrap">
                                <i class="fa-solid fa-magnifying-glass"></i>
                                <input type="text" class="lv-combobox-search-input" placeholder="Search by name or code…" autocomplete="off">
                            </div>
                            <div class="lv-combobox-menu">
                                ${itemsHtml}
                            </div>
                        </div>
                    </div>
                </div>
            `;
        });
        html += '</div>';

        container.innerHTML = html;
        validateForm();
    }

    // Combobox Event Delegation on Container
    const coverContainer = document.getElementById('lvPerDayCoverContainer');
    coverContainer?.addEventListener('click', (e) => {
        // Clear assignment
        const clearBtn = e.target.closest('.lv-combobox-clear-btn');
        if (clearBtn) {
            e.stopPropagation();
            const dateToClear = clearBtn.dataset.clearDate;
            if (dateToClear) {
                delete perDayCover[dateToClear];
                renderPerDayCoverCards();
                validateForm();
            }
            return;
        }

        // Click on trigger
        const trigger = e.target.closest('.lv-combobox-trigger');
        if (trigger) {
            const combobox = trigger.closest('.lv-combobox');
            const dropdown = combobox?.querySelector('.lv-combobox-dropdown');
            const wasOpen = combobox.classList.contains('open');

            // Close all open comboboxes
            document.querySelectorAll('.lv-combobox.open').forEach(cb => {
                cb.classList.remove('open');
                const dd = cb.querySelector('.lv-combobox-dropdown');
                if (dd) dd.hidden = true;
            });

            if (!wasOpen && dropdown) {
                combobox.classList.add('open');
                dropdown.hidden = false;
                const searchInput = dropdown.querySelector('.lv-combobox-search-input');
                if (searchInput) {
                    searchInput.value = '';
                    // Reset item visibility
                    dropdown.querySelectorAll('.lv-combobox-item').forEach(it => { it.style.display = ''; });
                    setTimeout(() => searchInput.focus(), 50);
                }
            }
            return;
        }

        // Click on item in dropdown (a greyed, unavailable one does nothing)
        const item = e.target.closest('.lv-combobox-item:not(.is-unavailable)');
        if (e.target.closest('.lv-combobox-item.is-unavailable')) return;
        if (item) {
            const d = item.dataset.date;
            const code = item.dataset.code;
            const name = item.dataset.name;

            if (code && name) {
                perDayCover[d] = { code, name };
            } else {
                delete perDayCover[d];
            }

            renderPerDayCoverCards();
            return;
        }
    });

    // Combobox Search Filtering
    coverContainer?.addEventListener('input', (e) => {
        const searchInput = e.target.closest('.lv-combobox-search-input');
        if (!searchInput) return;

        const q = searchInput.value.trim().toLowerCase();
        const menu = searchInput.closest('.lv-combobox-dropdown')?.querySelector('.lv-combobox-menu');
        if (!menu) return;

        let visibleCount = 0;
        menu.querySelectorAll('.lv-combobox-item:not(.lv-item-clear)').forEach(it => {
            const match = !q || (it.dataset.search || '').toLowerCase().includes(q);
            it.style.display = match ? '' : 'none';
            if (match) visibleCount++;
        });

        let emptyMsg = menu.querySelector('.lv-combobox-empty');
        if (visibleCount === 0 && q) {
            if (!emptyMsg) {
                emptyMsg = document.createElement('div');
                emptyMsg.className = 'lv-combobox-empty';
                emptyMsg.textContent = 'No matching staff found.';
                menu.appendChild(emptyMsg);
            }
            emptyMsg.style.display = 'block';
        } else if (emptyMsg) {
            emptyMsg.style.display = 'none';
        }
    });

    // Close open dropdowns when clicking outside
    document.addEventListener('click', (e) => {
        if (!e.target.closest('.lv-combobox')) {
            document.querySelectorAll('.lv-combobox.open').forEach(cb => {
                cb.classList.remove('open');
                const dd = cb.querySelector('.lv-combobox-dropdown');
                if (dd) dd.hidden = true;
            });
        }
    });

    // Apply first selected instructor to all dates
    const applyAllBtn = document.getElementById('lvApplyAllBtn');
    applyAllBtn?.addEventListener('click', () => {
        const firstAssignedDate = selectedDates.find(d => !!perDayCover[d]);
        if (!firstAssignedDate) return;
        const firstCover = perDayCover[firstAssignedDate];

        const skipped = [];
        selectedDates.forEach(d => {
            if (lockedDates.includes(d)) return;
            const o = coverInfo[d] && coverInfo[d].options.find(x => x.code === firstCover.code);
            if (o && !o.available) { skipped.push(formatDayLabel(d)); return; }
            perDayCover[d] = { ...firstCover };
        });

        renderPerDayCoverCards();
        skipped.length
            ? ttToast.warning(`${firstCover.name} is not free on ${skipped.join(', ')}: choose someone else for ${skipped.length === 1 ? 'that day' : 'those days'}.`)
            : ttToast(`Applied ${firstCover.name} as cover for all selected days.`);
    });

    document.getElementById('lvPrevMonth').addEventListener('click', () => {
        viewDate = new Date(viewDate.getFullYear(), viewDate.getMonth() - 1, 1);
        renderCalendar();
    });
    document.getElementById('lvNextMonth').addEventListener('click', () => {
        viewDate = new Date(viewDate.getFullYear(), viewDate.getMonth() + 1, 1);
        renderCalendar();
    });
    function updateTimePreview() {
        const from = document.getElementById('lvTimeFrom')?.value;
        const to = document.getElementById('lvTimeTo')?.value;
        const previewEl = document.getElementById('lvTimePreviewText');
        if (!previewEl) return;
        if (from && to) {
            const [fh, fm] = from.split(':').map(Number);
            const [th, tm] = to.split(':').map(Number);
            const diffMins = (th * 60 + tm) - (fh * 60 + fm);
            const hrs = (diffMins / 60).toFixed(diffMins % 60 === 0 ? 0 : 1);
            const hrsLabel = diffMins > 0 ? ` (${hrs} hr${hrs !== '1' ? 's' : ''})` : '';
            previewEl.innerHTML = `<i class="fa-regular fa-clock"></i> ${fmtTime(from)} &ndash; ${fmtTime(to)}${hrsLabel}`;
        }
    }
    /**
     * The hour pickers: 8:00-17:00 in half hours (the teaching day). With
     * today among the dates, a start that has already passed is not offered.
     */
    const HALF_HOURS = [];
    for (let m = 8 * 60; m <= 17 * 60; m += 30) HALF_HOURS.push(String(Math.floor(m / 60)).padStart(2, '0') + ':' + (m % 60 ? '30' : '00'));
    function refreshTimes() {
        const from = document.getElementById('lvTimeFrom'), to = document.getElementById('lvTimeTo');
        if (!from || !to) return;
        if (lockedDates.length) {
            // A leave that has started keeps its hours exactly (even off the half-hour
            // grid, or already past today): one option each, the stored values.
            const f = (lockedHours && lockedHours.from) || '08:00', t = (lockedHours && lockedHours.to) || '17:00';
            from.innerHTML = `<option value="${esc(f)}">${esc(fmtTime(f))}</option>`;
            to.innerHTML = `<option value="${esc(t)}">${esc(fmtTime(t))}</option>`;
            updateTimePreview();
            return;
        }
        const wasFrom = from.value, wasTo = to.value;
        const today = selectedDates.includes(TODAY);
        from.innerHTML = HALF_HOURS.slice(0, -1).map(t =>
            `<option value="${t}"${today && t <= NOW ? ' disabled' : ''}>${fmtTime(t)}</option>`).join('');
        to.innerHTML = HALF_HOURS.slice(1).map(t => `<option value="${t}">${fmtTime(t)}</option>`).join('');
        const firstFree = [...from.options].find(o => !o.disabled);
        from.value = [...from.options].some(o => o.value === wasFrom && !o.disabled) ? wasFrom : (firstFree ? firstFree.value : '');
        to.value = wasTo > from.value ? wasTo : HALF_HOURS[Math.min(HALF_HOURS.indexOf(from.value) + 8, HALF_HOURS.length - 1)];
        // An end before the start is not offered.
        [...to.options].forEach(o => { o.disabled = o.value <= from.value; });
        updateTimePreview();
    }
    function timesChanged() { refreshTimes(); loadCoverOptions(); }
    document.getElementById('lvTimeFrom')?.addEventListener('change', timesChanged);
    document.getElementById('lvTimeTo')?.addEventListener('change', timesChanged);

    /**
     * Ask the server, for the picked days and hours: what would be missed,
     * and who is free to cover (GET /leave/cover-options). A cover who is no
     * longer free is taken off, and the person is told.
     */
    function loadCoverOptions() {
        const dates = selectedDates.filter(d => !lockedDates.includes(d)).sort();
        const seq = ++coverSeq;
        if (!dates.length) { coverInfo = {}; renderPerDayCoverCards(); return; }
        dates.forEach(d => { delete coverInfo[d]; });
        renderPerDayCoverCards();
        const q = new URLSearchParams({ dates: dates.join(',') });
        if (isPartialDay) { q.set('from', document.getElementById('lvTimeFrom').value); q.set('to', document.getElementById('lvTimeTo').value); }
        if (editingId) q.set('leave', editingId);
        fetch('/leave/cover-options?' + q, { headers: { 'Accept': 'application/json' } })
            .then(r => r.json()).catch(() => ({ success: false }))
            .then(data => {
                if (seq !== coverSeq) return;               // a newer question was asked
                if (!data.success || !Array.isArray(data.days) || !data.days.length) {
                    // Not checked (no semester, or the request failed): everyone is offered,
                    // and the server checks the cover when the leave is saved.
                    dates.forEach(d => { coverInfo[d] = { unchecked: true, covering: [], options: COVERS.map(c => ({ ...c, available: true, why: null })) }; });
                    renderPerDayCoverCards();
                    if (!data.success) toast(data.message || 'Could not check who is free.', true);
                    return;
                }
                const dropped = [];
                data.days.forEach(day => {
                    coverInfo[day.date] = day;
                    const pick = perDayCover[day.date];
                    const o = pick && day.options.find(x => x.code === pick.code);
                    if (o && !o.available) { dropped.push(`${pick.name} (${day.label}: ${o.why})`); delete perDayCover[day.date]; }
                });
                renderPerDayCoverCards();
                validateForm();
                if (dropped.length) ttToast.warning('No longer free, so taken off: ' + dropped.join('; ') + '.');
            });
    }

    // Leave Duration Segment (Full Day vs Time Range)
    const durationSeg = document.getElementById('lvDurationSeg');
    function setPartial(partial) {
        isPartialDay = partial;
        durationSeg?.querySelectorAll('.lv-seg-btn, .seg-btn').forEach(b =>
            b.classList.toggle('active', b.dataset.duration === (partial ? 'partial' : 'full')));
        const timeRow = document.getElementById('lvTimeInputsRow');
        if (timeRow) timeRow.hidden = !isPartialDay;
        if (isPartialDay) refreshTimes();
    }
    durationSeg?.addEventListener('click', (e) => {
        const btn = e.target.closest('.lv-seg-btn, .seg-btn');
        if (!btn || btn.disabled) return;
        if (btn.dataset.duration === 'full' && selectedDates.includes(TODAY) && NOW >= payload.dayStart) {
            ttToast.warning('Today has started: a full day can only be taken from tomorrow. Remove today, or keep Specific Time.');
            return;
        }
        setPartial(btn.dataset.duration === 'partial');
        loadCoverOptions();
    });

    function validateForm() {
        const type = document.getElementById('lvType')?.value;
        const hasDates = selectedDates.length > 0;
        const allCovered = hasDates && selectedDates.every(d => !!perDayCover[d]);
        const ok = !!(type && hasDates && allCovered);
        const submitBtn = document.getElementById('submitLeaveRequest');
        if (submitBtn) submitBtn.disabled = !ok;
    }
    document.getElementById('lvType')?.addEventListener('input', validateForm);
    document.getElementById('lvReason')?.addEventListener('input', validateForm);

    // The panel floats over the page (.floating-panel in components.css),
    // pinned top/right/bottom — it sizes itself, nothing to measure here.
    // With a record: edit mode, prefilled from that leave.
    function openPanel(rec) {
        editingId = rec && rec.id ? rec.id : null;
        selectedDates = rec && rec.id ? rec.days.map(d => d.date) : [];
        lockedDates = rec && rec.id ? startedDays(rec) : [];
        lockedHours = lockedDates.length ? (rec.time_from ? { from: rec.time_from, to: rec.time_to } : null) : undefined;
        coverInfo = {};
        isPartialDay = !!(rec && rec.id && rec.time_from);
        perDayCover = {};
        if (rec && rec.id) {
            rec.days.forEach(d => { perDayCover[d.date] = { code: d.cover_code, name: d.cover_name }; });
        }
        document.getElementById('lvType').value = editingId ? rec.leave_type : '';
        document.getElementById('lvReason').value = editingId ? (rec.reason || '') : '';
        refreshTimes();
        document.getElementById('lvTimeFrom').value = isPartialDay ? rec.time_from : '08:00';
        document.getElementById('lvTimeTo').value = isPartialDay ? rec.time_to : '12:00';
        refreshTimes();
        // A leave that has started keeps its hours (the server refuses a change).
        const hoursLocked = lockedDates.length > 0;
        document.getElementById('lvTimeFrom').disabled = hoursLocked;
        document.getElementById('lvTimeTo').disabled = hoursLocked;
        durationSeg?.querySelectorAll('.lv-seg-btn, .seg-btn').forEach(b => { b.disabled = hoursLocked; });

        document.getElementById('lvPanelTitle').textContent = editingId ? 'Edit Leave' : 'Request Leave';
        document.getElementById('lvPanelSub').textContent = !editingId
            ? 'Select working days and a cover for each day'
            : lockedDates.length ? 'The days that have started stay as they were' : 'Change your leave';
        document.getElementById('lvSubmitLabel').textContent = editingId ? 'Save Changes' : 'Submit';

        if (durationSeg) {
            durationSeg.querySelectorAll('.lv-seg-btn, .seg-btn').forEach(b => {
                b.classList.toggle('active', b.dataset.duration === (isPartialDay ? 'partial' : 'full'));
            });
        }
        const timeRow = document.getElementById('lvTimeInputsRow');
        if (timeRow) timeRow.hidden = !isPartialDay;

        // Open the calendar on the request's first month when editing.
        viewDate = new Date((editingId ? rec.start_date : TODAY) + 'T00:00:00');
        renderCalendar();
        renderSelectedChips();
        renderPerDayCoverCards();
        updateTimePreview();
        loadCoverOptions();
        validateForm();
        panel.hidden = false;
        document.body.classList.add('lv-panel-open');
    }
    function closePanel() {
        panel.hidden = true;
        document.body.classList.remove('lv-panel-open');
    }

    const backBtn = document.getElementById('lvBackBtn');

    openBtn.addEventListener('click', () => openPanel(null));
    closeBtn.addEventListener('click', closePanel);
    cancelBtn.addEventListener('click', closePanel);
    backBtn?.addEventListener('click', closePanel);

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && panel && !panel.hidden) {
            closePanel();
        }
    });
    // The panel floats over the page (.floating-panel): a click on its
    // backdrop (body::after) targets <body> itself.
    document.body.addEventListener('click', (e) => {
        if (e.target === document.body && panel && !panel.hidden) closePanel();
    });

    const submitBtn = document.getElementById('submitLeaveRequest');
    submitBtn?.addEventListener('click', () => {
        const type = document.getElementById('lvType')?.value;
        const reason = document.getElementById('lvReason')?.value.trim();
        const hasDates = selectedDates.length > 0;
        const allCovered = hasDates && selectedDates.every(d => !!perDayCover[d]);

        if (!type || !hasDates) {
            toast('Please select a leave type and dates.', true);
            return;
        }
        if (!allCovered) {
            toast('Please assign a cover person for each selected date.', true);
            return;
        }

        const timeFrom = isPartialDay ? document.getElementById('lvTimeFrom').value : null;
        const timeTo = isPartialDay ? document.getElementById('lvTimeTo').value : null;
        if (isPartialDay && !(timeFrom && timeTo && timeFrom < timeTo)) {
            toast('The end time must be after the start time.', true);
            return;
        }

        const body = {
            leave_type: type,
            reason: reason || null,
            time_from: timeFrom,
            time_to: timeTo,
            days: [...selectedDates].sort().map(d => ({ date: d, cover_code: perDayCover[d].code })),
        };
        const wasEditing = editingId;

        submitBtn.disabled = true;
        send(wasEditing ? '/leave/' + encodeURIComponent(wasEditing) : '/leave', wasEditing ? 'PUT' : 'POST', body)
            .then(data => {
                if (!data.success) {
                    validateForm();
                    toast(data.message || 'Could not save the leave request.', true);
                    return;
                }
                leaves = wasEditing
                    ? leaves.map(l => l.id === wasEditing ? data.record : l)
                    : [data.record, ...leaves];
                closePanel();
                renderAll();
                toast(wasEditing ? 'Leave updated.' : 'Leave recorded.');
            });
    });

    renderAll();
});
