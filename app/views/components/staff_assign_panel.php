<!-- views/components/staff_assign_panel.php
     The "Assign Staff" panel on the staff timetable: ask the Workload
     Coordinator for support staff for one timetable session (a duty request).
     Opened by clicking a session in assign mode (js/instructor/timetable.js);
     filled, sent and listed by js/duty_request_panel.js (Part 1), which talks
     to GET/POST/DELETE /workload/requests…. A course's lecturers send in their
     own name; its instructors send on behalf of the lecturer in charge. -->
<style>
    #staffAssignPanel {
        position: fixed;
        top: 0;
        right: -420px;
        width: 380px;
        height: 100vh;
        background: #fff;
        box-shadow: -4px 0 15px rgba(0,0,0,0.2);
        z-index: 9999;
        transition: right 0.3s ease;
        display: flex;
        flex-direction: column;
        padding: 20px;
        box-sizing: border-box;
        min-height: 0;
    }
    #staffAssignPanel.open {
        right: 0;
    }
    #staffAssignPanel .panel-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 20px;
        border-bottom: 1px solid #ddd;
        padding-bottom: 10px;
        flex-shrink: 0;
    }
    #staffAssignPanel .panel-close {
        cursor: pointer;
        font-size: 1.5rem;
        background: none;
        border: none;
        color: #333;
    }
    #staffAssignPanel .panel-subtitle {
        font-size: 0.85rem;
        color: #777;
        margin: -12px 0 12px;
        flex-shrink: 0;
    }
    /* Everything below the header scrolls as one */
    #staffAssignPanel .dreq-body {
        flex: 1;
        min-height: 0;
        overflow-y: auto;
        padding-right: 4px;
    }
    #staffAssignPanel .dreq-note {
        font-size: 0.8rem;
        color: #0369a1;
        background: #f0f9ff;
        border: 1px solid #bae6fd;
        border-radius: 6px;
        padding: 8px 10px;
        margin: 0 0 12px;
    }
    #staffAssignPanel .dreq-section {
        font-size: 0.72rem;
        font-weight: 700;
        letter-spacing: 0.5px;
        text-transform: uppercase;
        color: #64748b;
        margin: 4px 0 8px;
    }
    /* Your requests for this course */
    #staffAssignPanel .dreq-mine { margin-bottom: 16px; }
    #staffAssignPanel .dreq-req {
        border: 1px solid #eef1f6;
        border-radius: 8px;
        padding: 8px 10px;
        margin-bottom: 8px;
        font-size: 0.82rem;
        color: #334155;
    }
    #staffAssignPanel .dreq-req-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
    #staffAssignPanel .dreq-req-sub { color: #64748b; font-size: 0.76rem; margin-top: 3px; }
    #staffAssignPanel .dreq-status {
        padding: 2px 8px;
        border-radius: 10px;
        font-size: 0.72rem;
        font-weight: 700;
        white-space: nowrap;
    }
    #staffAssignPanel .dreq-status-pending   { background: #fef3c7; color: #92400e; }
    #staffAssignPanel .dreq-status-approved  { background: #d0fae5; color: #036b4f; }
    #staffAssignPanel .dreq-status-rejected  { background: #fee2e2; color: #b91c1c; }
    #staffAssignPanel .dreq-status-cancelled { background: #f1f5f9; color: #64748b; }
    #staffAssignPanel .dreq-cancel {
        background: none;
        border: none;
        color: #b91c1c;
        font-size: 0.76rem;
        cursor: pointer;
        padding: 0;
        margin-top: 4px;
    }
    /* The form */
    #staffAssignPanel .form-group {
        margin-bottom: 14px;
        display: flex;
        flex-direction: column;
    }
    #staffAssignPanel .form-group label {
        font-weight: bold;
        margin-bottom: 5px;
        font-size: 0.85rem;
    }
    #staffAssignPanel .form-group input[type="text"],
    #staffAssignPanel .form-group input[type="number"],
    #staffAssignPanel .form-group select,
    #staffAssignPanel .form-group textarea {
        padding: 8px;
        border: 1px solid #ccc;
        border-radius: 4px;
        font-size: 0.9rem;
        font-family: inherit;
    }
    #staffAssignPanel .form-group textarea { resize: vertical; }
    #staffAssignPanel .dreq-hint { font-size: 0.75rem; color: #94a3b8; margin-top: 4px; }
    #staffAssignPanel .dreq-dates { display: flex; flex-wrap: wrap; gap: 6px; }
    #staffAssignPanel .dreq-date {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        border: 1px solid #e2e8f0;
        border-radius: 6px;
        padding: 4px 8px;
        font-size: 0.8rem;
        cursor: pointer;
        font-weight: normal !important;
        margin: 0 !important;
    }
    #staffAssignPanel .staff-list {
        max-height: 220px;
        overflow-y: auto;
        border: 1px solid #eee;
        border-radius: 6px;
    }
    #staffAssignPanel .staff-item {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 8px 12px;
        border-bottom: 1px solid #f0f0f0;
        cursor: pointer;
        font-weight: normal !important;
        margin: 0 !important;
    }
    #staffAssignPanel .staff-item:last-child { border-bottom: none; }
    #staffAssignPanel .staff-item:hover { background: #f9f9f9; }
    #staffAssignPanel .staff-item input[type="checkbox"] {
        width: 16px;
        height: 16px;
        accent-color: #2a9d8f;
        cursor: pointer;
    }
    #staffAssignPanel .staff-name { font-size: 0.85rem; color: #333; flex: 1; }
    #staffAssignPanel .staff-free { font-size: 0.72rem; font-weight: 700; color: #047857; }
    #staffAssignPanel .staff-busy { font-size: 0.72rem; font-weight: 700; color: #b45309; }
    #staffAssignPanel .dreq-error {
        margin: 0 0 12px;
        padding: 8px 10px;
        border-radius: 6px;
        background: #fef2f2;
        border: 1px solid #fecaca;
        color: #b91c1c;
        font-size: 0.82rem;
    }
    #staffAssignPanel .dreq-error[hidden],
    #staffAssignPanel .dreq-note[hidden] { display: none; }
    #staffAssignPanel .btn-assign {
        width: 100%;
        background: #2a9d8f;
        color: white;
        padding: 10px;
        border: none;
        border-radius: 4px;
        font-size: 1rem;
        cursor: pointer;
    }
    #staffAssignPanel .btn-assign:hover { background: #21867a; }
    #staffAssignPanel .btn-assign:disabled { background: #94a3b8; cursor: default; }
    @media (max-width: 768px) {
        #staffAssignPanel { width: 100%; right: -100%; }
    }
</style>

<div id="staffAssignPanel" role="dialog" aria-labelledby="staffPanelTitle">
    <div class="panel-header">
        <h3 style="margin: 0;" id="staffPanelTitle">Request staff</h3>
        <button type="button" class="panel-close" id="closeStaffPanelBtn" aria-label="Close">&times;</button>
    </div>
    <p class="panel-subtitle" id="staffPanelSessionLabel">Session</p>

    <div class="dreq-body">
        <!-- "Sent in the name of DLO (lecturer in charge)" when an instructor sends it -->
        <p class="dreq-note" id="dreqOnBehalf" hidden></p>

        <!-- This course's requests you sent, or that are in your name -->
        <div class="dreq-mine" id="dreqMine"></div>

        <form id="staffAssignForm" novalidate>
            <p class="dreq-section">New request</p>
            <div class="form-group">
                <label for="dreqCategory">What for</label>
                <select id="dreqCategory"></select>
            </div>
            <div class="form-group">
                <label for="dreqName">Title</label>
                <input type="text" id="dreqName" maxlength="150">
            </div>
            <div class="form-group">
                <label>Dates</label>
                <div class="dreq-dates" id="dreqDates"></div>
                <p class="dreq-hint">The dates this session runs on, from today to the end of the semester.</p>
            </div>
            <div class="form-group">
                <label for="dreqHeadcount">People needed (each date)</label>
                <input type="number" id="dreqHeadcount" min="1" max="20" step="1" value="2">
            </div>
            <div class="form-group">
                <label for="dreqStaffSearch">Ask for someone by name <span style="font-weight: normal;">(optional)</span></label>
                <input type="text" id="dreqStaffSearch" placeholder="Search name or code…" autocomplete="off">
                <div class="staff-list" id="staffListContainer" style="margin-top: 6px;"></div>
                <p class="dreq-hint">"Free" means free at this time every week; the Coordinator checks each date.</p>
            </div>
            <div class="form-group">
                <label for="staffAssignDescription">Note for the Coordinator</label>
                <textarea id="staffAssignDescription" name="staffAssignDescription" rows="3" maxlength="255" placeholder="e.g. Two groups in parallel"></textarea>
            </div>
            <p class="dreq-error" id="dreqError" role="alert" hidden></p>
            <button type="submit" class="btn-assign" id="dreqSend">Send request</button>
        </form>
    </div>
</div>
