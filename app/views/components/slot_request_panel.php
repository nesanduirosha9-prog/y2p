<!-- views/components/slot_request_panel.php
     The schedule request panel on the staff timetable, for a new request and
     for an existing one (js/instructor/timetable.js fills it). While it is
     open and editable, clicking free cells on the grid adds slots. -->
<style>
    #slotRequestPanel {
        position: fixed;
        top: 0;
        right: -400px; /* Hidden by default */
        width: 350px;
        height: 100vh;
        overflow-y: auto;
        background: #fff;
        box-shadow: -4px 0 15px rgba(0,0,0,0.2);
        z-index: 9999; /* Stay on top of everything */
        transition: right 0.3s ease;
        display: flex;
        flex-direction: column;
        padding: 20px;
        box-sizing: border-box;
    }
    #slotRequestPanel.open {
        right: 0;
    }
    #slotRequestPanel .panel-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 16px;
        border-bottom: 1px solid #ddd;
        padding-bottom: 10px;
    }
    #slotRequestPanel .panel-close {
        cursor: pointer;
        font-size: 1.5rem;
        background: none;
        border: none;
        color: #333;
    }
    #slotRequestPanel .form-group {
        margin-bottom: 15px;
        display: flex;
        flex-direction: column;
    }
    #slotRequestPanel .form-group label {
        font-weight: bold;
        margin-bottom: 5px;
    }
    #slotRequestPanel .form-group input,
    #slotRequestPanel .form-group select,
    #slotRequestPanel .form-group textarea {
        padding: 8px;
        border: 1px solid #ccc;
        border-radius: 4px;
        font-size: 1rem;
    }
    #slotRequestPanel .req-instructors label {
        display: flex;
        align-items: center;
        gap: 6px;
        font-weight: normal;
        margin: 2px 0;
    }
    #slotRequestPanel .form-hint {
        color: #666;
        margin-top: 4px;
    }
    #slotRequestPanel .panel-status {
        display: inline-block;
        padding: 3px 10px;
        border-radius: 12px;
        font-size: 0.75rem;
        font-weight: bold;
        text-transform: uppercase;
        margin-bottom: 10px;
        color: #fff;
        width: fit-content;
    }
    #slotRequestPanel .panel-status.status-pending  { background: #f4a261; }
    #slotRequestPanel .panel-status.status-approved { background: #2a9d8f; }
    #slotRequestPanel .panel-status.status-rejected { background: #e63946; }
    #slotRequestPanel .panel-decision {
        background: #f3f4f6;
        border-radius: 6px;
        padding: 8px 10px;
        margin-bottom: 15px;
        font-size: 0.9rem;
        white-space: pre-line;
    }

    /* The slots this request asks for: "Mon 10:00 [2 h] ×" */
    #reqSlots {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 6px;
    }
    #reqSlots li {
        display: flex;
        align-items: center;
        gap: 8px;
        background: #f3f4f6;
        border-radius: 6px;
        padding: 4px 8px;
    }
    #reqSlots li span { flex: 1; }
    #reqSlots li select { padding: 2px 4px; font-size: 0.9rem; }
    #reqSlots li button {
        background: none;
        border: none;
        font-size: 1.1rem;
        cursor: pointer;
        color: #6b7280;
    }

    #slotRequestPanel .btn-row {
        display: flex;
        gap: 10px;
        margin-top: 10px;
    }
    #slotRequestPanel .btn-submit,
    #slotRequestPanel .btn-cancel {
        flex: 1;
        padding: 10px 18px;
        border: none;
        border-radius: 6px;
        font-size: 0.95rem;
        font-weight: 600;
        cursor: pointer;
        color: #fff;
    }
    #slotRequestPanel .btn-submit { background: #1f2937; }
    #slotRequestPanel .btn-submit:hover { background: #111827; }
    #slotRequestPanel .btn-cancel { background: #dc2626; }
    #slotRequestPanel .btn-cancel:hover { background: #b91c1c; }

    @media (max-width: 768px) {
        #slotRequestPanel {
            width: 300px;
        }
    }
</style>

<div id="slotRequestPanel" aria-hidden="true">
    <div class="panel-header">
        <h3 style="margin: 0;" id="reqPanelTitle">Request slots</h3>
        <button type="button" class="panel-close" id="closePanelBtn" aria-label="Close">&times;</button>
    </div>

    <span id="reqStatusBadge" class="panel-status" hidden></span>
    <div id="reqDecision" class="panel-decision" hidden></div>

    <form id="slotRequestForm">
        <div class="form-group">
            <label for="reqCourse">Course</label>
            <select id="reqCourse" required></select>
        </div>
        <div class="form-group">
            <label for="reqType">Type</label>
            <select id="reqType" required></select>
        </div>
        <div class="form-group">
            <label>Slots</label>
            <ul id="reqSlots"></ul>
            <small class="form-hint" id="reqSlotsHint">Click free cells on the grid to add slots.</small>
        </div>
        <div class="form-group">
            <label for="reqWeeks">Number of weeks</label>
            <input type="number" id="reqWeeks" min="1" required>
            <small class="form-hint" id="weeksHint"></small>
        </div>
        <div class="form-group" id="reqInstructorsGroup">
            <label>Instructors (optional)</label>
            <div id="reqInstructors" class="req-instructors"></div>
            <small class="form-hint">The course's instructors this term. Ticked ones are put on every week of it once it is approved.</small>
        </div>
        <div class="form-group">
            <label for="reqDescription">Description</label>
            <textarea id="reqDescription" rows="4" maxlength="1000" placeholder="What the extra slots are for (optional)"></textarea>
        </div>
        <div class="btn-row" id="reqButtons">
            <button type="submit" class="btn-submit" id="reqSubmitBtn">Send request</button>
            <button type="button" class="btn-cancel" id="reqWithdrawBtn" hidden>Cancel request</button>
        </div>
    </form>
</div>
