// workload_hours.js: the Course hours tab: its table and filters, and (Coordinator) the
// hours editor and "Copy settings from last time".
// Split out of workload_matrix.js on 2026-11-29, unchanged; it uses that
// file's rows, helpers and writes through window.WorkloadMatrix (so it loads
// after it), and hooks into its render() and Escape key.
(function () {
    const WM = window.WorkloadMatrix;
    if (!WM) return;   // not the Workload page
    const { DATA, F, applyMatrix, canEdit, courses, el, esc, hrs, lecturerBadges, pending, render, replaceRow, sendJson, toast, typeLabel, visibleCourses } = WM;

    // The Course hours tab's own filters.
    const hoursState = { search: '', year: 'all', program: 'all', type: 'all' };
    /**
     * The Course hours tab, the "Course Workload" sheet: the figures each
     * course's hours come from. Its own table, filters and count line.
     */
    function renderHoursTab() {
        const list = visibleCourses(hoursState);
        el('wmHoursThead').innerHTML = `
            <tr>
                <th class="wm-h-course">Course</th>
                <th class="wm-h-lect">Lecturer in-charge</th>
                <th class="wm-h-type">Type <span class="wm-th-sub">each instructor</span></th>
                <th class="wm-num" title="Lecture hours a week, and in the semester (${F.weeks} weeks)">Lecture <span class="wm-th-sub">h/wk · h/sem</span></th>
                <th class="wm-num" title="Coursework hours a week (labs, practicals, tutorials), and in the semester">Coursework <span class="wm-th-sub">h/wk · h/sem</span></th>
                <th class="wm-num" title="Assignment marking hours in the semester: 2 per 30 students">Marking <span class="wm-th-sub">students · h/sem</span></th>
                <th class="wm-h-tal" title="The TAL/TI lecturer: lecture + 2 h preparation, times their share">TAL/TI <span class="wm-th-sub">share · h/sem</span></th>
            </tr>`;

        // A figure pair: the main number on top, the semester total under it.
        // Muted when it is the timetable's default; a dash when it is nothing.
        const pair = (top, unit, bottom, isDefault) => {
            if (!Number(top) && !Number(bottom)) return '<td class="wm-num"><span class="wm-zero">—</span></td>';
            return `<td class="wm-num${isDefault ? ' wm-default' : ''}"${isDefault ? ' title="From the timetable"' : ''}>` +
                `<span class="wm-fig"><b>${esc(top)}</b><small>${unit}</small></span>` +
                `<span class="wm-fig-sub">${esc(bottom)} h/sem</span></td>`;
        };

        // The pencil sits next to the course code, in the first column, which
        // stays in view while the table scrolls sideways.
        el('wmHoursTbody').innerHTML = list.map(c => `
            <tr class="wm-data-row" data-course="${esc(c._id)}">
                <td>
                    <span class="wm-course-edit">
                        ${codeBadge(c.code, 'course', { title: c.name })}
                        ${canEdit ? `<button type="button" class="wm-edit-btn" data-hours="${esc(c._id)}" title="Edit ${esc(c.code)}'s hours" aria-label="Edit ${esc(c.code)}'s hours"><i class="fa-solid fa-pen"></i></button>` : ''}
                    </span>
                    <span class="wm-h-name">${esc(c.name)}</span>
                </td>
                <td>${lecturerBadges(c)}</td>
                <td>
                    ${c.type
                        ? `<span class="wm-duty-type">${esc(typeLabel(c.type))}</span><span class="wm-hours-note">${hrs(c.hours)} each</span>`
                        : `<span class="wm-duty-type is-unset" title="No type: nobody can be allocated, and it adds no instructor hours">${esc(typeLabel(c.type))}</span>`}
                </td>
                ${pair(c.lecture_hours, 'h/wk', c.lecture_sem, c.lecture_hours_is_default)}
                ${pair(c.coursework_hours, 'h/wk', c.coursework_sem, c.coursework_hours_is_default)}
                ${c.students === null
                    ? '<td class="wm-num"><span class="wm-zero" title="Students not entered">—</span></td>'
                    : `<td class="wm-num"><span class="wm-fig"><b>${esc(c.students)}</b><small>students</small></span><span class="wm-fig-sub">${esc(c.marking_sem)} h/sem</span></td>`}
                <td>${c.tal
                    ? `<span class="wm-tal">${codeBadge(c.tal, 'staff', { title: c.tal_name })}<span class="wm-tal-share">× ${esc(c.tal_share)}</span></span><span class="wm-fig-sub">${hrs(c.tal_hours)}</span>`
                    : '<span class="wm-zero">—</span>'}</td>
            </tr>`).join('');

        el('wmHoursEmpty').hidden = list.length > 0;
        // "Copy all from last time" (Coordinator, current term): only when
        // some course ran before with something set (copy_from, Phase 8).
        if (el('wmCopyAll')) el('wmCopyAll').hidden = !courses.some(c => c.copy_from);
        const filtered = hoursState.search || hoursState.year !== 'all' || hoursState.program !== 'all' || hoursState.type !== 'all';
        el('wmHoursClear').hidden = !filtered;
        el('wmHoursCount').textContent = filtered
            ? `Showing ${list.length} of ${courses.length} courses`
            : `${courses.length} courses`;
    }

    /**
     * Saves the Course hours editor: all five figures at once (`body` is
     * exactly what PUT /workload/courses/{code}/hours takes; null = default).
     * Rejects with the server's message, which the editor shows.
     */
    function saveHours(courseId, body) {
        const c = courses.find(x => x._id === courseId);
        if (!c) return Promise.reject(new Error('That course is no longer on the page.'));
        const key = courseId + '|hours';
        if (pending.has(key)) return Promise.reject(new Error('Still saving…'));
        pending.add(key);

        return sendJson('PUT', '/workload/courses/' + encodeURIComponent(c.code) + '/hours', body)
            .then(res => {
                replaceRow(c, res.course);
                applyMatrix(res.matrix);
                render();
                toast(c.code + '’s hours saved');
            })
            .finally(() => pending.delete(key));
    }

    /**
     * "Copy settings from last time" for one course (Phase 8): after "Are
     * you sure?", POST /workload/courses/{code}/copy-settings. The server
     * answers with the row as it is now, the term it copied from, and any
     * notes (a TAL who could not be copied). Nobody is allocated.
     */
    function copyOne(courseId) {
        const c = courses.find(x => x._id === courseId);
        if (!c || !c.copy_from) return Promise.resolve(false);
        const key = courseId + '|copy';
        if (pending.has(key)) return Promise.resolve(false);
        return ttConfirm(c.code + '’s type, target, weekly hours, students and TAL will be replaced by what was set in ' +
                         c.copy_from + '. Nobody is allocated or removed.',
                         { title: 'Copy ' + c.code + ' from ' + c.copy_from + '?', confirmText: 'Copy' })
            .then(ok => {
                if (!ok) return false;
                pending.add(key);
                return sendJson('POST', '/workload/courses/' + encodeURIComponent(c.code) + '/copy-settings')
                    .then(res => {
                        replaceRow(c, res.course);
                        applyMatrix(res.matrix);
                        render();
                        toast(c.code + ': settings copied from ' + res.from);
                        res.notes.forEach(n => toast(n, 'warning'));
                        return true;
                    })
                    .catch(err => { toast(err.message, 'warning'); return false; })
                    .finally(() => pending.delete(key));
            });
    }

    /** The same for every course of the term, in one go (POST /workload/courses/copy-settings). */
    function copyAll() {
        const key = 'all|copy';
        if (pending.has(key)) return Promise.resolve(false);
        const n = courses.filter(c => c.copy_from).length;
        return ttConfirm('The settings of ' + n + ' course' + (n === 1 ? '' : 's') + ' will be replaced by what was set the last time each one ran ' +
                         '(type, target, weekly hours, students and TAL). Nobody is allocated or removed.',
                         { title: 'Copy all from last time?', confirmText: 'Copy all' })
            .then(ok => {
                if (!ok) return false;
                pending.add(key);
                return sendJson('POST', '/workload/courses/copy-settings')
                    .then(res => {
                        res.courses.forEach(fresh => {
                            const c = courses.find(x => x.code === fresh.code);
                            if (c) replaceRow(c, fresh);
                        });
                        applyMatrix(res.matrix);
                        render();
                        const copied = Object.keys(res.copied).length;
                        toast('Settings copied for ' + copied + ' course' + (copied === 1 ? '' : 's') + '.');
                        res.notes.forEach(n => toast(n, 'warning'));
                        return true;
                    })
                    .catch(err => { toast(err.message, 'warning'); return false; })
                    .finally(() => pending.delete(key));
            });
    }

    // --------------------------------------------------- course hours editor
    // The "Course Workload" figures for one course, in a side drawer
    // (Coordinator only; the markup is only on the page when canEdit). An
    // EMPTY box means "use the default": the timetable's hours, or students
    // not entered. The preview under the form repeats the server's formulas
    // with DATA.formula's numbers, so the result shows while typing; Save
    // sends the five values and the row is redrawn from the server's answer.
    let hoursCourse = null;

    /**
     * The semester figures for row `r`. The SAME formulas as
     * WorkloadRules::hoursFor() / talHours() / markingHours(), used
     * only for this preview: the saved numbers always come from the server.
     */
    function previewFigures(r) {
        const round1 = n => Math.round(n * 10) / 10;
        const marking = Math.round((r.students || 0) / F.studentsPerBatch * F.hoursPerBatch);
        const each = {
            practicals:         F.weeks * r.coursework_hours,
            tutorials:          F.weeks * r.coursework_hours * F.tutorialFactor,
            assignment_marking: marking,
            coord_lecture:      F.weeks * r.lecture_hours,
            coord_projects:     F.weeks * r.lecture_hours,
        }[r.type];
        return {
            lecture_sem:    round1(F.weeks * r.lecture_hours),
            coursework_sem: round1(F.weeks * r.coursework_hours),
            marking_sem:    marking,
            hours:          each === undefined ? 0 : round1(each),
            tal_hours:      r.tal && r.tal_share ? round1(F.weeks * r.lecture_hours * F.lectureFactor * r.tal_share) : 0,
        };
    }

    /** A box's value: null when it is empty, else the number in it (NaN if it is not one). */
    function boxValue(id) {
        const v = el(id).value.trim();
        return v === '' ? null : Number(v);
    }

    function openHours(courseId) {
        const c = courses.find(x => x._id === courseId);
        if (!c) return;
        hoursCourse = c;
        el('wmHoursSub').textContent = c.code + ' — ' + c.name + ' · ' + typeLabel(c.type);

        // A box shows the saved value, or stays empty when the default applies.
        el('wmHoursLecture').value = c.lecture_hours_is_default ? '' : c.lecture_hours;
        el('wmHoursCoursework').value = c.coursework_hours_is_default ? '' : c.coursework_hours;
        el('wmHoursStudents').value = c.students === null ? '' : c.students;
        el('wmHoursLecture').placeholder = String(c.timetable_lecture_hours);
        el('wmHoursCoursework').placeholder = String(c.timetable_coursework_hours);
        el('wmHoursLectureHint').textContent = 'Leave empty to use the timetable: ' + hrs(c.timetable_lecture_hours) + ' a week.';
        el('wmHoursCourseworkHint').textContent = 'Labs, practicals and tutorials. Leave empty to use the timetable: ' +
            hrs(c.timetable_coursework_hours) + ' a week.';

        // TAL: "None", then every active junior. The current TAL stays listed
        // even if they are no longer active, so the form shows what is saved.
        const people = DATA.staff.filter(s => s.active || s.code === c.tal);
        el('wmHoursTal').innerHTML = '<option value="">None</option>' + people.map(s =>
            `<option value="${esc(s.code)}"${s.code === c.tal ? ' selected' : ''}>${esc(s.code + ' — ' + s.name)}${s.paused ? ' (paused)' : ''}</option>`).join('');
        el('wmHoursShare').value = c.tal_share === null ? '' : c.tal_share;

        // "Copy from <last time>" at the top, when this course has it (Phase 8).
        el('wmHoursCopyRow').hidden = !c.copy_from;
        el('wmHoursCopyFrom').textContent = c.copy_from || '';

        el('wmHoursError').hidden = true;
        renderHoursPreview();
        el('wmHoursModal').hidden = false;
        el('wmHoursLecture').focus();
    }

    function closeHours() {
        el('wmHoursModal').hidden = true;
        hoursCourse = null;
    }

    /** Redraws the preview from what is in the boxes right now. */
    function renderHoursPreview() {
        const c = hoursCourse;
        if (!c) return;
        const tal = el('wmHoursTal').value;
        el('wmHoursShareRow').hidden = tal === '';

        const lecture = boxValue('wmHoursLecture');
        const coursework = boxValue('wmHoursCoursework');
        const r = {
            type: c.type,
            lecture_hours: lecture === null ? c.timetable_lecture_hours : lecture,
            coursework_hours: coursework === null ? c.timetable_coursework_hours : coursework,
            students: boxValue('wmHoursStudents'),
            tal: tal,
            tal_share: tal === '' ? null : boxValue('wmHoursShare'),
        };
        const numbers = [r.lecture_hours, r.coursework_hours, r.students, r.tal_share];
        if (numbers.some(n => n !== null && !Number.isFinite(n))) {
            el('wmHoursPreview').innerHTML = '<p class="wm-hours-hint">Fix the numbers above to see the result.</p>';
            return;
        }

        const f = previewFigures(r);
        el('wmHoursPreview').innerHTML = `
            <p class="wm-hours-preview-title">This semester (${esc(F.weeks)} weeks)</p>
            <dl>
                <dt>Lecture hours</dt><dd>${hrs(f.lecture_sem)}</dd>
                <dt>Coursework hours</dt><dd>${hrs(f.coursework_sem)}</dd>
                <dt>Marking hours</dt><dd>${hrs(f.marking_sem)}</dd>
                <dt>Each instructor (${esc(typeLabel(c.type))})</dt><dd>${c.type ? hrs(f.hours) : '—'}</dd>
                ${tal ? `<dt>${esc(tal)} as TAL/TI</dt><dd>${hrs(f.tal_hours)}</dd>` : ''}
            </dl>`;
    }

    // Course hours tab: its filters, and the pencil that opens the editor.
    el('wmHoursTbody').addEventListener('click', e => {
        const edit = e.target.closest('[data-hours]');
        if (edit) openHours(edit.dataset.hours);
    });
    el('wmHoursSearch').addEventListener('input', e => { hoursState.search = e.target.value; renderHoursTab(); });
    el('wmHoursYear').addEventListener('change', e => { hoursState.year = e.target.value; renderHoursTab(); });
    el('wmHoursProgram').addEventListener('change', e => { hoursState.program = e.target.value; renderHoursTab(); });
    el('wmHoursType').addEventListener('change', e => { hoursState.type = e.target.value; renderHoursTab(); });
    el('wmHoursClear').addEventListener('click', () => {
        Object.assign(hoursState, { search: '', year: 'all', program: 'all', type: 'all' });
        el('wmHoursSearch').value = '';
        el('wmHoursYear').value = 'all';
        el('wmHoursProgram').value = 'all';
        el('wmHoursType').value = 'all';
        renderHoursTab();
    });

    // Course hours editor (on the page only for the Coordinator).
    const hoursModal = el('wmHoursModal');
    if (hoursModal) {
        el('wmHoursForm').addEventListener('input', renderHoursPreview);
        el('wmHoursClose').addEventListener('click', closeHours);
        el('wmHoursCancel').addEventListener('click', closeHours);
        hoursModal.addEventListener('click', e => { if (e.target === hoursModal) closeHours(); });

        // Copy from last time: close the editor (the copy replaces what it
        // shows), then ask and copy. The table redraws from the server's row.
        el('wmHoursCopy').addEventListener('click', () => {
            const id = hoursCourse && hoursCourse._id;
            closeHours();
            if (id) copyOne(id);
        });
        el('wmCopyAll').addEventListener('click', () => copyAll());

        // Save (or Enter in a box): send all five values. An empty box is
        // sent as null (the default). The server checks every value; its
        // message is shown in the form and nothing changes on the page.
        el('wmHoursForm').addEventListener('submit', e => {
            e.preventDefault();
            if (!hoursCourse) return;
            const tal = el('wmHoursTal').value;
            const body = {
                lecture_hours:    boxValue('wmHoursLecture'),
                coursework_hours: boxValue('wmHoursCoursework'),
                students:         boxValue('wmHoursStudents'),
                tal_code:         tal === '' ? null : tal,
                tal_share:        tal === '' ? null : boxValue('wmHoursShare'),
            };
            // NaN would turn into null in JSON (silently "use the default"),
            // so a box that is not a number stops here.
            if (Object.values(body).some(v => typeof v === 'number' && !Number.isFinite(v))) {
                el('wmHoursError').textContent = 'Enter numbers only, or leave a box empty for the default.';
                el('wmHoursError').hidden = false;
                return;
            }
            el('wmHoursSave').disabled = true;
            el('wmHoursError').hidden = true;
            saveHours(hoursCourse._id, body)
                .then(closeHours)
                .catch(err => {
                    el('wmHoursError').textContent = err.message;
                    el('wmHoursError').hidden = false;
                })
                .finally(() => { el('wmHoursSave').disabled = false; });
        });
    }

    // Redrawn with everything else, and first drawn now.
    WM.hooks.render.push(renderHoursTab);
    WM.hooks.escape.push(() => {
        if (hoursModal && !hoursModal.hidden) { closeHours(); return true; }
        return false;
    });
    renderHoursTab();
})();
