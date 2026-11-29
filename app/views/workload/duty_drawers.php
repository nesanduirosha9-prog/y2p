<?php
// workload/duty_drawers.php: the Duties tab's side drawers: why these people, add a duty, cancel a duty, reject a request.
// Part of workload_distribution.php (split out on 2026-11-29, unchanged);
// it uses that view's variables ($canEdit, $panel(), $schedulerData, ...).
?>
        <!-- The three panels below are side drawers (components.css).
             Allocation explanation: why these people, and who was ruled out -->
        <div class="side-drawer-overlay" id="allocModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="allocModalTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="allocModalTitle">Allocation result</h3>
                        <p class="side-drawer-subtitle">Who was picked, and who was ruled out</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="allocModalClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="side-drawer-body" id="allocModalBody"></div>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-cancel" id="allocModalDismiss">Close</button>
                </div>
            </div>
        </div>

        <!-- Manual add/remove picker -->
        <div class="side-drawer-overlay" id="swapModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="swapModalTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="swapModalTitle">Add staff</h3>
                        <p class="side-drawer-subtitle">Free and least-busy staff first</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="swapModalClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="side-drawer-body" id="swapModalBody"></div>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-submit" id="swapModalDismiss">Done</button>
                </div>
            </div>
        </div>

        <!-- Invite preview — the spreadsheet's previewEmail(), shown honestly -->
        <div class="side-drawer-overlay" id="inviteModal" hidden>
            <div class="side-drawer side-drawer--wide" role="dialog" aria-modal="true" aria-labelledby="inviteModalTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="inviteModalTitle">Invite preview</h3>
                        <p class="side-drawer-subtitle">The email and calendar invite the assigned staff will get</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="inviteModalClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="side-drawer-body" id="inviteModalBody"></div>
                <div class="side-drawer-footer sched-invite-foot">
                    <p class="sched-invite-note">
                        <i class="fa-solid fa-circle-info"></i>
                        Preview only — sending mail and creating the calendar event are backend work, not wired up yet.
                    </p>
                    <button type="button" class="btn-drawer-cancel" id="inviteModalDismiss">Close</button>
                </div>
            </div>
        </div>

        <!-- Add a duty by hand (no lecturer request behind it) -->
        <div class="side-drawer-overlay" id="addDutyModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="addDutyTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="addDutyTitle">Add a duty</h3>
                        <p class="side-drawer-subtitle">Saved with nobody on it; then Fill it or add people with +</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="addDutyClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <form class="side-drawer-body" id="addDutyForm" novalidate>
                    <div class="form-row">
                        <label for="addDutyCourse">Course</label>
                        <select id="addDutyCourse" required></select>
                        <p class="wm-hours-hint" id="addDutyFor"></p>
                    </div>
                    <div class="form-row">
                        <label for="addDutyName">Title</label>
                        <input type="text" id="addDutyName" maxlength="150" placeholder="e.g. Lab Test Invigilation" required>
                    </div>
                    <div class="form-row">
                        <label for="addDutyDate">Date</label>
                        <input type="date" id="addDutyDate" required>
                        <p class="wm-hours-hint">A weekday from today on.</p>
                    </div>
                    <div class="sched-form-pair">
                        <div class="form-row">
                            <label for="addDutyStart">Starts</label>
                            <select id="addDutyStart"></select>
                        </div>
                        <div class="form-row">
                            <label for="addDutyLength">Hours</label>
                            <select id="addDutyLength"></select>
                        </div>
                    </div>
                    <p class="wm-hours-hint">Duties run between 8:00 and 17:00, never through the 12–1 lunch break.</p>
                    <div class="sched-form-pair">
                        <div class="form-row">
                            <label for="addDutyHeadcount">People needed</label>
                            <input type="number" id="addDutyHeadcount" min="1" max="20" step="1" value="2">
                        </div>
                        <div class="form-row">
                            <label for="addDutyRoom">Room</label>
                            <select id="addDutyRoom"></select>
                        </div>
                    </div>
                    <p class="wm-hours-error" id="addDutyError" role="alert" hidden></p>
                </form>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-cancel" id="addDutyCancel">Cancel</button>
                    <button type="submit" class="btn-drawer-submit" id="addDutySave" form="addDutyForm">Add duty</button>
                </div>
            </div>
        </div>

        <!-- Cancel an upcoming duty: the confirm step, with "this week / the remaining weeks" -->
        <div class="side-drawer-overlay" id="cancelDutyModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="cancelDutyTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="cancelDutyTitle">Cancel this duty?</h3>
                        <p class="side-drawer-subtitle">It is removed from the board and shows as "cancelled" in History</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="cancelDutyClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="side-drawer-body" id="cancelDutyBody"></div>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-cancel" id="cancelDutyKeep">Keep it</button>
                    <button type="button" class="btn-drawer-submit sched-btn-danger" id="cancelDutyConfirm">Cancel duty</button>
                </div>
            </div>
        </div>

        <!-- Reject a request: the confirm step, with the reason the lecturer is told -->
        <div class="side-drawer-overlay" id="rejectModal" hidden>
            <div class="side-drawer" role="dialog" aria-modal="true" aria-labelledby="rejectTitle">
                <div class="side-drawer-header">
                    <div>
                        <h3 class="side-drawer-title" id="rejectTitle">Reject this request?</h3>
                        <p class="side-drawer-subtitle" id="rejectSub">—</p>
                    </div>
                    <button type="button" class="side-drawer-close" id="rejectClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <form class="side-drawer-body" id="rejectForm" novalidate>
                    <div class="form-row">
                        <label for="rejectNote">Reason (the lecturer is told)</label>
                        <textarea id="rejectNote" rows="3" maxlength="255" placeholder="e.g. No instructors are free that week"></textarea>
                    </div>
                </form>
                <div class="side-drawer-footer">
                    <button type="button" class="btn-drawer-cancel" id="rejectKeep">Keep it</button>
                    <button type="submit" class="btn-drawer-submit sched-btn-danger" id="rejectConfirm" form="rejectForm">Reject request</button>
                </div>
            </div>
        </div>
