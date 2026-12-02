<!-- views/components/staff_request_popup.php
     The Assign Staff bar's settings popup (centred modal) on the staff
     timetable. Filled and driven by js/instructor/staff_request.js, which asks
     GET /workload/requests/plan for the defaults and the group placements
     (instructor\DutyRequestsController::plan(), services\GroupPlacer) and
     sends POST /workload/requests with `groups`. Styles:
     css/instructor/staff_request.css. -->
<div class="sr-scrim" id="srScrim" hidden>
    <div class="sr-modal" role="dialog" aria-modal="true" aria-labelledby="srTitle">
        <div class="sr-head">
            <div class="sr-head-text">
                <div class="sr-mode" id="srMode"></div>
                <h2 id="srTitle"></h2>
                <div class="sr-sub" id="srSub"></div>
                <div class="sr-behalf" id="srBehalf" hidden></div>
            </div>
            <button type="button" class="sr-icon-btn" id="srClose" aria-label="Close settings"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <div class="sr-body">
            <div class="sr-row">
                <div class="sr-field"><label for="srCat">Category</label><select id="srCat"></select></div>
                <div class="sr-field"><label for="srRooms">Rooms</label><select id="srRooms"></select></div>
            </div>
            <div class="sr-help" id="srRoomsHelp"></div>
            <div class="sr-field"><label for="srTitleIn">Title</label><input type="text" id="srTitleIn" maxlength="150"></div>

            <div class="sr-row sr-row-3">
                <div class="sr-field"><label for="srStart">Start</label><select id="srStart"></select></div>
                <div class="sr-field"><label for="srLen">Length</label>
                    <select id="srLen"><option value="1">1 hour</option><option value="2">2 hours</option><option value="3">3 hours</option><option value="4">4 hours</option></select></div>
                <div class="sr-field"><label for="srStudents">Students</label><input type="number" id="srStudents" min="1" max="2000"></div>
            </div>
            <div class="sr-help" id="srPeriodHelp"></div>

            <div class="sr-groups">
                <span class="sr-label">Groups</span>
                <label class="sr-opt"><input type="radio" name="srGmode" id="srManual" value="manual"> Number of groups
                    <input type="number" id="srGroups" min="1" max="10" aria-label="Number of groups"></label>
                <label class="sr-opt"><input type="radio" name="srGmode" id="srAuto" value="auto"> Auto from seats
                    <span class="sr-seg" id="srSeat"><button type="button" data-seat="1">Full seats</button><button type="button" data-seat="0.5">Half seats</button></span></label>
                <div class="sr-help" id="srGroupHelp"></div>
            </div>

            <div class="sr-row">
                <div class="sr-field"><label for="srStaffN" id="srStaffLbl">Staff</label><input type="number" id="srStaffN" min="1" max="20"></div>
            </div>
            <div class="sr-summary" id="srSummary" aria-live="polite"></div>

            <div class="sr-place" id="srPlace" hidden>
                <div class="sr-tabs" id="srTabs" role="tablist"></div>
                <div class="sr-tabinfo" id="srTabInfo"></div>
            </div>

            <div class="sr-staff-box">
                <div class="sr-staff-head">
                    <span class="sr-label" id="srListLbl">Staff</span>
                    <span class="sr-help">Ranked: not yet picked, course instructors, then fewest duties</span>
                </div>
                <div class="sr-staff" id="srStaff"></div>
                <div class="sr-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="srSearch" placeholder="Search free staff to swap in" autocomplete="off" aria-label="Search free staff">
                    <div class="sr-results" id="srResults" hidden></div>
                </div>
            </div>

            <div class="sr-field"><label for="srNote">Note</label><textarea id="srNote" maxlength="255" placeholder="Anything the Coordinator should know"></textarea></div>
        </div>

        <div class="sr-foot">
            <span class="sr-loading" id="srLoading" hidden><i class="fa-solid fa-spinner fa-spin"></i> Checking rooms and staff…</span>
            <button type="button" class="sr-btn" id="srCancel">Cancel</button>
            <button type="button" class="sr-btn sr-btn-primary" id="srOk">OK</button>
        </div>
    </div>
</div>
