// js/instructor/staff_request.js — the Assign Staff bar on the staff timetable.
//
//   👤 → [ What do you want? ▾ ]  → click a session → ⚙ settings popup → OK
//      → the result is drawn on the grid → ‹ › other options → ✓ send
//
// Two kinds of request (instructor\DutyRequestsController):
//   Staff for a session    the clicked session; Groups = 1 keeps the class in
//                          its own room, Groups ≥ 2 splits it into rooms
//   Extra session + staff  at least 2 groups at a free time this week
// Every request is for ONE week: the week picked in the mini calendar
// (its 'weekChanged' event), this week by default.
//
//   GET  /workload/requests/plan?…   defaults, the week, placements, free staff
//   POST /workload/requests           {…, groups: […]}: one request per group
//
// The server decides everything (services\GroupPlacer); this file only shows
// its answer, keeps the lecturer's staff swaps, and sends the chosen option.
// timetable.js hands session clicks here while isPicking() is true.
(function () {
    const grid = document.getElementById('timetableGrid');
    const fab = document.getElementById('staffFab');
    const bar = document.getElementById('assignBar');
    const lines = document.getElementById('assignLines');
    const scrim = document.getElementById('srScrim');
    if (!grid || !fab || !bar || !scrim) return;

    const el = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri'];
    const DAY_NAME = { mon: 'Mon', tue: 'Tue', wed: 'Wed', thu: 'Thu', fri: 'Fri' };
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const hr = h => (h % 12 === 0 ? 12 : h % 12) + (h >= 12 ? ' PM' : ' AM');
    const span = (s, l) => `${hr(s)}–${hr(s + l)}`;
    const prettyDate = iso => { const [, m, d] = iso.split('-').map(Number); return `${d} ${MONTHS[m - 1]}`; };
    const isoLocal = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const toast = (msg, type) => (window.ttToast ? (type === 'error' ? window.ttToast.error(msg) : window.ttToast(msg)) : alert(msg));
    const MODE_LABEL = { session: 'Staff for a session', extra: 'Extra session + staff' };
    const ROOMS_HELP = { labs: 'Only labs are searched.', halls: 'Only lecture halls are searched.', both: 'Lecture halls are tried first, then labs.' };

    // ------------------------------------------------------------------ state
    const st = {
        open: false,
        mode: '',          // '' | 'session' | 'extra'
        block: null,       // the clicked session's element
        sess: null,        // {course, day, start, title}
        weekDate: null,    // a date in the week picked in the mini calendar; null = the app's today (Clock, DEMO_TODAY)
        settings: null,    // what the popup sends to /plan (null = the defaults)
        plan: null,        // the last /plan answer
        idx: 0,            // which option is shown
        picks: {},         // option index -> [[codes] per group]; 'single' -> [codes]
        ready: false,      // OK pressed: something is drawn and can be sent
        tab: 0,
        busy: false,
        studentsSet: false, // the sender typed the class size (needed when the course has no student count)
    };

    document.addEventListener('weekChanged', e => {
        st.weekDate = isoLocal(e.detail.selectedDate);
        if (st.sess && st.ready) {
            st.ready = false;
            load().then(() => { st.ready = !!usable(); draw(); });
        }
    });

    // ------------------------------------------------------------------ bar
    fab.addEventListener('click', () => { st.open = true; drawBar(); const s = el('srModeSel'); if (s) s.focus(); });

    function drawBar() {
        fab.hidden = st.open;
        bar.hidden = !st.open;
        grid.classList.toggle('sr-picking', st.open && !!st.mode && !st.sess);
        if (!st.open) { bar.innerHTML = ''; return; }
        const p = st.plan;
        const n = st.ready && p && p.options ? p.options.length : 0;
        const chip = st.sess
            ? `<span class="sr-chip"><b>${esc(st.sess.course)}</b>${esc(DAY_NAME[st.sess.day])}${p && p.week ? ' ' + esc(prettyDate(dateOf(st.sess.day))) : ''}</span>`
            : st.mode ? '<span class="sr-hint">Click a session on the timetable…</span>' : '';
        const pager = n > 1
            ? `<span class="sr-pager"><button type="button" class="sr-icon-btn sm" id="srPrev" aria-label="Previous option" ${st.idx === 0 ? 'disabled' : ''}><i class="fa-solid fa-chevron-left"></i></button>${st.idx + 1} of ${n}<button type="button" class="sr-icon-btn sm" id="srNext" aria-label="Next option" ${st.idx >= n - 1 ? 'disabled' : ''}><i class="fa-solid fa-chevron-right"></i></button></span>`
            : '';
        bar.innerHTML = `
            <select id="srModeSel" aria-label="What do you want to do?">
                <option value="" ${!st.mode ? 'selected' : ''} disabled>What do you want?</option>
                <option value="session" ${st.mode === 'session' ? 'selected' : ''}>${MODE_LABEL.session}</option>
                <option value="extra" ${st.mode === 'extra' ? 'selected' : ''}>${MODE_LABEL.extra}</option>
            </select>
            ${chip}${pager}
            ${st.sess ? `<span class="sr-sep"></span>
                <button type="button" class="sr-icon-btn" id="srGear" title="Settings" aria-label="Settings"><i class="fa-solid fa-gear"></i></button>
                <button type="button" class="sr-icon-btn go" id="srSend" title="Send request" aria-label="Send request" ${st.ready && !st.busy ? '' : 'disabled'}><i class="fa-solid fa-check"></i></button>` : ''}
            <button type="button" class="sr-icon-btn" id="srCloseBar" title="Cancel" aria-label="Cancel"><i class="fa-solid fa-xmark"></i></button>`;
        el('srModeSel').onchange = e => { clearSession(); st.mode = e.target.value; drawBar(); };
        el('srCloseBar').onclick = reset;
        if (el('srGear')) el('srGear').onclick = openModal;
        if (el('srSend')) el('srSend').onclick = send;
        if (el('srPrev')) el('srPrev').onclick = () => { st.idx--; draw(); };
        if (el('srNext')) el('srNext').onclick = () => { st.idx++; draw(); };
    }

    function clearSession() {
        if (st.block) st.block.classList.remove('sr-selected');
        Object.assign(st, { block: null, sess: null, settings: null, plan: null, idx: 0, picks: {}, ready: false, tab: 0, studentsSet: false });
        clearDrawing();
    }
    function reset() { clearSession(); st.open = false; st.mode = ''; closeModal(); drawBar(); }

    // timetable.js hands session clicks here while choosing.
    window.AssignStaff = {
        isPicking: () => st.open && !!st.mode && scrim.hidden,   // choosing a session (popup closed)
        pick(block) {
            clearSession();
            st.block = block;
            block.classList.add('sr-selected');
            st.sess = {
                course: block.dataset.courseCode, day: block.dataset.dayOfWeek, start: +block.dataset.startHour,
                title: (block.querySelector('.tt-block-title') || {}).textContent || '',
            };
            drawBar();
            load().then(ok => { if (ok) openModal(); });
        },
    };

    // ------------------------------------------------------------------ server
    function query() {
        const q = new URLSearchParams({ course: st.sess.course, day: st.sess.day, start: st.sess.start, mode: st.mode });
        if (st.weekDate) q.set('date', st.weekDate);
        const s = st.settings;
        if (s) {
            q.set('category', s.category); q.set('rooms', s.rooms); q.set('pstart', s.start); q.set('len', s.len);
            q.set('students', s.students); q.set('auto', s.auto ? '1' : '0'); q.set('seat', s.seat);
            q.set('per', s.per); q.set('staff_n', s.staff_n);
            if (!s.auto) q.set('groups', s.groups);
        }
        return q;
    }
    let seq = 0;
    async function load() {
        const mine = ++seq;
        el('srLoading').hidden = false;
        try {
            const res = await fetch('/workload/requests/plan?' + query(), { headers: { Accept: 'application/json' } });
            const data = await res.json().catch(() => ({ success: false, message: 'The server sent an unexpected answer.' }));
            if (mine !== seq) return false;                     // a newer request is on its way
            if (!data.success) { toast(data.message || 'Could not load the plan.', 'error'); if (!st.plan) reset(); return false; }
            st.plan = data;
            st.settings = Object.assign({}, data.settings);
            st.idx = 0; st.picks = {}; st.tab = 0;
            return true;
        } catch (e) {
            toast('Could not reach the server.', 'error');
            return false;
        } finally {
            if (mine === seq) el('srLoading').hidden = true;
        }
    }
    const isSingle = () => st.plan && st.plan.single && st.settings.groups === 1 && st.mode === 'session';
    const usable = () => isSingle() ? !st.plan.single.why : (st.plan && st.plan.options.length > 0);
    const dateOf = day => ((st.plan.week || []).find(w => w.day === day) || {}).date || '';
    // The course has no student count (G6): the form would say 1 student,
    // so OK waits until the sender types the class size.
    const needStudents = () => st.plan && st.plan.students_known === false && !st.studentsSet;

    // Staff lists the lecturer may edit: per option, per group (or the single list).
    function picksFor(i) {
        if (isSingle()) {
            if (!st.picks.single) st.picks.single = st.plan.single.free.slice(0, st.settings.staff_n);
            return [st.picks.single];
        }
        if (!st.picks[i]) st.picks[i] = st.plan.options[i].slots.flatMap(sl => sl.groups.map(g => g.staff.slice()));
        return st.picks[i];
    }
    // [{slot, group, list}] for option i, in group order
    function groupsOf(i) {
        const lists = picksFor(i);
        if (isSingle()) return [{ slot: { ...st.plan.single, free: st.plan.single.free }, group: { no: 1, room: st.plan.single.room }, list: lists[0] }];
        let k = 0;
        return st.plan.options[i].slots.flatMap(sl => sl.groups.map(g => ({ slot: sl, group: g, list: lists[k++] })));
    }

    // ------------------------------------------------------------------ popup
    function openModal() {
        if (!st.plan) return;
        const p = st.plan, s = st.settings, ses = p.session;
        el('srMode').textContent = MODE_LABEL[st.mode];
        el('srTitle').textContent = `${ses.course} ${ses.course_name}`;
        el('srSub').textContent = `${DAY_NAME[ses.day]} ${prettyDate(dateOf(ses.day))} · ${span(ses.start_hour, ses.duration_hours)} · ${ses.room || 'no room'} · ${s.students} students`;
        el('srBehalf').hidden = !p.on_behalf;
        el('srBehalf').textContent = p.on_behalf ? `Sent in the name of ${p.lecturer.name} (${p.lecturer.code}), the lecturer in charge. They will be told.` : '';
        el('srCat').innerHTML = Object.entries(p.categories).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('');
        el('srRooms').innerHTML = Object.entries(p.rooms_options).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('');
        el('srStart').innerHTML = [8, 9, 10, 11, 13, 14, 15, 16].map(h => `<option value="${h}">${hr(h)}</option>`).join('');
        el('srTitleIn').value = st.title || p.defaults.title;
        el('srNote').value = st.note || '';
        fillForm();
        scrim.hidden = false;
        setTimeout(() => el('srCat').focus(), 40);
    }
    function closeModal() { scrim.hidden = true; el('srResults').hidden = true; el('srSearch').value = ''; }

    function fillForm() {
        const s = st.settings, p = st.plan;
        el('srCat').value = s.category; el('srRooms').value = s.rooms;
        el('srStart').value = s.start; el('srLen').value = s.len; el('srStudents').value = s.students;
        el('srManual').checked = !s.auto; el('srAuto').checked = s.auto;
        el('srGroups').value = p.groups; el('srGroups').disabled = s.auto; el('srGroups').min = st.mode === 'extra' ? 2 : 1;
        el('srSeat').querySelectorAll('button').forEach(b => { b.disabled = !s.auto; b.classList.toggle('on', +b.dataset.seat === +s.seat); });
        const single = isSingle();
        el('srStaffLbl').textContent = single ? 'Staff' : 'Staff per group';
        el('srStaffN').value = single ? s.staff_n : s.per;
        el('srRoomsHelp').textContent = ROOMS_HELP[s.rooms] + (s.rooms === p.default_rooms[s.category] ? ` (default for ${s.category})` : ` · changed from the ${s.category} default`);
        el('srGroupHelp').textContent = st.mode === 'extra'
            ? 'At least 2 groups. Type a number, or let the system find the smallest number that fits the free rooms.'
            : 'Keep 1 to use the session’s own room. Raise it to split the class across rooms.';
        // the period
        const ses = p.session;
        let ph = `Session runs ${span(ses.start_hour, ses.duration_hours)}.`;
        // Opened on next week because this week's day has passed (G7).
        if (p.moved_from) ph = `${DAY_NAME[ses.day]} ${prettyDate(p.moved_from)} has passed, so this is next week (${prettyDate(dateOf(ses.day))}). Pick another week in the calendar to change it. ` + ph;
        if (needStudents()) ph += ' The course has no student count yet: type how many students in Students.';
        if (single && p.single && !p.single.why) {
            const w = p.single;
            if (w.start_hour + w.duration_hours > ses.start_hour + ses.duration_hours || w.start_hour < ses.start_hour) {
                ph += ` Staff needed ${span(w.start_hour, w.duration_hours)}${w.room !== ses.room ? ', in ' + w.room + ' (' + ses.room + ' is taken for the extra time)' : ''}.`;
            } else if (w.duration_hours < ses.duration_hours) ph += ' Staff for part of the session only.';
        }
        el('srPeriodHelp').textContent = ph;
        drawSummary();
        drawStaff();
    }

    function drawSummary() {
        const p = st.plan, s = st.settings, out = [];
        let ok = true;
        if (needStudents()) {
            out.push('<div class="sr-pill bad sr-msg" role="alert">Type how many students first: this course has no student count, so the groups, rooms and the Coordinator would see 1.</div>');
            ok = false;
        }
        if (isSingle()) {
            if (p.single.why) { out.push(`<div class="sr-pill bad sr-msg" role="alert">${esc(p.single.why)}</div>`); ok = false; }
            else out.push(`<span class="sr-pill info">1 group · ${esc(p.single.room)} · ${s.staff_n} staff</span>`);
        } else if (p.options.length) {
            const o = p.options[0], k = o.slots.length;
            out.push(`<span class="sr-pill info">${p.groups} groups of ${p.size} · ${p.groups * s.per} staff</span>`);
            out.push(`<span class="sr-pill ${k === 1 ? 'ok' : 'warn'}">${k === 1 ? 'One time slot' : k + ' time slots'}</span>`);
            if (p.options.length > 1) out.push(`<span class="sr-pill info">${p.options.length} options</span>`);
            if (s.category === 'assessment' && k > 1) out.push('<span class="sr-pill bad" title="Groups at different times could pass the questions on">Assessment split over time slots</span>');
        } else {
            out.push(`<div class="sr-pill bad sr-msg" role="alert">${esc(p.why || 'Nothing fits this week.')}</div>`);
            ok = false;
        }
        el('srSummary').innerHTML = out.join('');
        el('srOk').disabled = !ok;
        el('srOk').textContent = isSingle() ? 'OK' : 'OK · show on timetable';
    }

    function drawStaff() {
        const single = isSingle(), p = st.plan;
        const rows = usable() ? groupsOf(single ? 0 : st.idx) : [];
        if (st.tab >= rows.length) st.tab = 0;
        el('srPlace').hidden = single || !rows.length;
        el('srTabs').innerHTML = single ? '' : rows.map((r, i) =>
            `<button type="button" class="sr-tab ${i === st.tab ? 'on' : ''}" role="tab" aria-selected="${i === st.tab}" data-i="${i}">G${r.group.no}</button>`).join('');
        el('srTabs').querySelectorAll('.sr-tab').forEach(b => b.onclick = () => { st.tab = +b.dataset.i; drawStaff(); });
        const cur = rows[st.tab];
        if (!single && cur) {
            const tier = ['This session', 'The course’s own session', 'Free time'][cur.slot.tier];
            el('srTabInfo').innerHTML = `<span><b>${DAY_NAME[cur.slot.day]} ${esc(prettyDate(cur.slot.date))}</b> ${span(cur.slot.start_hour, cur.slot.duration_hours)}</span>
                <span>Room <b>${esc(cur.group.room)}</b></span><span>Seats <b>${cur.group.size}/${cur.group.seats}</b></span><span>${tier}</span>`;
        }
        el('srListLbl').textContent = cur ? `${single ? '' : 'G' + cur.group.no + ' '}Staff (${cur.list.length})` : 'Staff';
        el('srStaff').innerHTML = cur && cur.list.length ? cur.list.map((c, i) => {
            const who = p.staff[c] || { name: c, duties: 0, course: false };
            return `<div class="sr-srow" data-c="${esc(c)}"><span class="n">${i + 1}</span>
                <span class="who">${esc(who.name)}${who.course ? '<span class="sr-badge">Course</span>' : ''}</span>
                <span class="meta">${who.duties} ${who.duties === 1 ? 'duty' : 'duties'} this week</span>
                <button type="button" class="sr-icon-btn sm" data-rm="${i}" aria-label="Remove ${esc(who.name)}"><i class="fa-solid fa-xmark"></i></button></div>`;
        }).join('') : `<div class="sr-empty">${usable() ? 'Nobody selected. Search below to add someone.' : 'Fix the settings above to see who is free.'}</div>`;
        el('srStaff').querySelectorAll('[data-rm]').forEach(b => b.onclick = () => { cur.list.splice(+b.dataset.rm, 1); drawStaff(); });
        el('srSearch').disabled = !cur;
    }

    // Search: staff free at that time, not already used at the same time.
    function searchPool() {
        const single = isSingle(), rows = groupsOf(single ? 0 : st.idx), cur = rows[st.tab];
        if (!cur) return { cur: null, list: [] };
        const same = rows.filter(r => r.slot.date === cur.slot.date && r.slot.start_hour === cur.slot.start_hour).flatMap(r => r.list);
        const q = el('srSearch').value.trim().toLowerCase();
        const list = (cur.slot.free || []).filter(c => !same.includes(c)
            && (!q || c.toLowerCase().includes(q) || ((st.plan.staff[c] || {}).name || '').toLowerCase().includes(q)));
        return { cur, list };
    }
    function drawResults() {
        const { cur, list } = searchPool(), r = el('srResults');
        if (!cur) { r.hidden = true; return; }
        const target = isSingle() ? st.settings.staff_n : st.settings.per;
        const full = cur.list.length >= target;
        r.innerHTML = list.length ? list.map(c => {
            const who = st.plan.staff[c] || { name: c, duties: 0 };
            return `<button type="button" data-c="${esc(c)}"><span>${esc(who.name)}</span><span class="meta">${who.duties} ${who.duties === 1 ? 'duty' : 'duties'} · ${full ? 'replaces #' + cur.list.length : 'adds'}</span></button>`;
        }).join('') : '<div class="sr-empty">No other free staff at this time.</div>';
        r.hidden = false;
        r.querySelectorAll('button').forEach(b => b.onmousedown = e => {
            e.preventDefault();
            if (full) cur.list[cur.list.length - 1] = b.dataset.c; else cur.list.push(b.dataset.c);
            el('srSearch').value = ''; r.hidden = true;
            drawStaff();
            const row = el('srStaff').querySelector(`[data-c="${b.dataset.c}"]`);
            if (row) row.classList.add('flash');
        });
    }
    el('srSearch').addEventListener('focus', drawResults);
    el('srSearch').addEventListener('input', drawResults);
    el('srSearch').addEventListener('blur', () => setTimeout(() => { el('srResults').hidden = true; }, 120));

    // Any setting that changes where groups can go asks the server again.
    let timer = null;
    function changed(patch) {
        Object.assign(st.settings, patch);
        clearTimeout(timer);
        timer = setTimeout(async () => { if (await load()) fillForm(); }, 220);
    }
    el('srCat').addEventListener('change', () => {
        const c = el('srCat').value;
        el('srTitleIn').value = `${st.plan.categories[c]} — ${st.plan.session.course_name}`;
        changed({ category: c, rooms: st.plan.default_rooms[c] });       // Rooms back to the category's default
    });
    el('srRooms').addEventListener('change', () => changed({ rooms: el('srRooms').value }));
    el('srStart').addEventListener('change', () => changed({ start: +el('srStart').value }));
    el('srLen').addEventListener('change', () => changed({ len: +el('srLen').value }));
    el('srStudents').addEventListener('change', () => { st.studentsSet = true; changed({ students: Math.max(1, +el('srStudents').value || 1) }); });
    el('srManual').addEventListener('change', () => changed({ auto: false, seat: 1, groups: +el('srGroups').value || 1 }));
    el('srAuto').addEventListener('change', () => changed({ auto: true }));
    el('srGroups').addEventListener('change', () => changed({ groups: Math.max(+el('srGroups').min, Math.min(10, +el('srGroups').value || 1)) }));
    el('srSeat').addEventListener('click', e => { const b = e.target.closest('button'); if (b && !b.disabled) changed({ seat: +b.dataset.seat }); });
    el('srStaffN').addEventListener('change', () => {
        const n = Math.max(1, Math.min(20, +el('srStaffN').value || 1));
        if (isSingle()) {
            // Groups = 1: grow or shrink the list from the ranking, no new plan needed
            st.settings.staff_n = n;
            const list = picksFor(0)[0];
            while (list.length > n) list.pop();
            for (const c of st.plan.single.free) { if (list.length >= n) break; if (!list.includes(c)) list.push(c); }
            drawSummary(); drawStaff();
        } else changed({ per: n });
    });

    el('srOk').onclick = () => {
        st.title = el('srTitleIn').value.trim();
        st.note = el('srNote').value.trim();
        st.ready = usable();
        closeModal();
        draw();
    };
    el('srCancel').onclick = closeModal;
    el('srClose').onclick = closeModal;
    scrim.addEventListener('click', e => { if (e.target === scrim) closeModal(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !scrim.hidden) closeModal(); });

    // ------------------------------------------------------------------ grid
    function clearDrawing() {
        grid.querySelectorAll('.sr-suggest, .sr-tail').forEach(n => n.remove());
        if (lines) lines.innerHTML = '';
    }
    const cell = (day, start, len) => `grid-column:${DAYS.indexOf(day) + 2};grid-row:${start - 8 + 2} / span ${len}`;

    function draw() {
        clearDrawing();
        drawBar();
        if (!st.ready || !st.plan) return;
        const p = st.plan, ses = p.session;
        if (isSingle()) {
            // the session itself is outlined (sr-selected); extra hours get a dashed tail
            const w = p.single, sEnd = ses.start_hour + ses.duration_hours, wEnd = w.start_hour + w.duration_hours;
            if (wEnd > sEnd) addTail(ses.day, sEnd, wEnd - sEnd, `+${wEnd - sEnd}h · ${w.room}`, false);
            if (w.start_hour < ses.start_hour) addTail(ses.day, w.start_hour, ses.start_hour - w.start_hour, `+${ses.start_hour - w.start_hour}h before`, true);
            return;
        }
        const o = p.options[st.idx], lists = picksFor(st.idx);
        let k = 0;
        const boxes = o.slots.map(sl => {
            const groups = sl.groups.map(g => ({ ...g, staff: lists[k++] }));
            const over = !!grid.querySelector(`.tt-block[data-course-code][data-day-of-week="${sl.day}"][data-start-hour="${sl.start_hour}"]`);
            const d = document.createElement('div');
            d.className = 'sr-suggest' + (over ? ' over' : '');
            d.style.cssText = cell(sl.day, sl.start_hour, sl.duration_hours);
            const rooms = groups.map(g => g.room);
            const roomTxt = rooms[0] + (rooms.length > 1 ? ' +' + (rooms.length - 1) : '');
            d.innerHTML = `<span class="sr-count">×${groups.length}${over ? ' · ' + esc(roomTxt) : ''}</span><p class="sr-code">${esc(ses.course)}</p><p class="sr-room">${esc(roomTxt)}</p>`;
            d.title = `${DAY_NAME[sl.day]} ${prettyDate(sl.date)} · ${span(sl.start_hour, sl.duration_hours)}\n` +
                groups.map(g => `G${g.no} · ${g.room} · ${g.size}/${g.seats} · ${g.staff.map(c => (p.staff[c] || { name: c }).name).join(', ')}`).join('\n');
            grid.appendChild(d);
            return d;
        });
        requestAnimationFrame(() => {
            if (!lines || boxes.length < 2) return;
            const pts = boxes.map(b => [b.offsetLeft + b.offsetWidth / 2, b.offsetTop + b.offsetHeight / 2]);
            lines.innerHTML = pts.slice(1).map((pt, i) =>
                `<line x1="${pts[i][0]}" y1="${pts[i][1]}" x2="${pt[0]}" y2="${pt[1]}" stroke="#0f766e" stroke-width="2" stroke-dasharray="6 5" fill="none"/>`).join('');
        });
    }
    function addTail(day, start, len, text, before) {
        const t = document.createElement('div');
        t.className = 'sr-tail' + (before ? ' before' : '');
        t.style.cssText = cell(day, start, len);
        t.textContent = text;
        grid.appendChild(t);
    }
    window.addEventListener('resize', () => { if (st.ready) draw(); });

    // ------------------------------------------------------------------ send
    async function send() {
        if (!st.ready || st.busy) return;
        const p = st.plan, s = st.settings;
        let groups;
        if (isSingle()) {
            const w = p.single;
            groups = [{ day: w.day, start_hour: w.start_hour, duration_hours: w.duration_hours, room: w.room,
                        size: s.students, headcount: s.staff_n, staff: picksFor(0)[0] }];
        } else {
            groups = groupsOf(st.idx).map(r => ({ day: r.slot.day, start_hour: r.slot.start_hour, duration_hours: r.slot.duration_hours,
                room: r.group.room, size: r.group.size, headcount: s.per, staff: r.list }));
        }
        const body = {
            course_code: st.sess.course, day_of_week: st.sess.day, start_hour: st.sess.start, date: dateOf(st.sess.day),
            kind: st.mode, category: s.category, title: st.title || p.defaults.title, note: st.note || '', groups,
            seating: s.auto && +s.seat === 0.5 ? 'half' : 'full',   // the seats the groups were placed with (067)
        };
        st.busy = true; drawBar();
        try {
            const res = await fetch('/workload/requests', {
                method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body),
            });
            const data = await res.json().catch(() => ({ success: false, message: 'The server sent an unexpected answer.' }));
            if (!data.success) { toast(data.message || 'Could not send the request.', 'error'); return; }
            const n = groups.length, staff = groups.reduce((t, g) => t + g.headcount, 0);
            toast(n > 1 ? `Sent to the Coordinator: ${n} groups, ${staff} staff.` : `Sent to the Coordinator: ${staff} staff for ${st.sess.course}.`);
            reset();
        } catch (e) {
            toast('Could not reach the server. Nothing was sent.', 'error');
        } finally {
            st.busy = false;
            drawBar();
        }
    }
})();
