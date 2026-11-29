<?php
/**
 * Staff Leave — every staff member requests leave and follows their own
 * requests. The Headteacher and the Deputies can file a request on a staff
 * member's behalf, with a recommendation. Only the School Administrator and
 * the Director approve or reject, place a staff member on leave directly, and
 * suspend staff (a suspended staff member cannot use the system on those days).
 * Data: /api/staff/leave-requests, leave-requests-status/{id}, leave-types,
 * suspensions, suspensions-lift/{id}.
 */
?>
<div class="container-fluid py-4" id="staffLeavePage" data-staff-page data-required-permission="staff.leave.request">
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
    <div><h3 class="mb-1"><i class="bi bi-calendar2-x me-2" aria-hidden="true"></i>Staff Leave</h3>
      <p class="text-muted mb-0" id="leaveLede">Request leave and follow your requests.</p></div>
    <div class="d-flex flex-wrap gap-2">
      <button class="btn btn-primary" type="button" id="newLeaveBtn" data-year-write><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Request leave</button>
      <button class="btn btn-outline-danger" type="button" id="newSuspensionBtn" hidden><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>Suspend a staff member</button>
    </div>
  </div>

  <ul class="nav nav-tabs mb-3" role="tablist" id="leaveTabs">
    <li class="nav-item" role="presentation"><button class="nav-link active" type="button" role="tab" aria-selected="true" data-tab="leave">Leave</button></li>
    <li class="nav-item" role="presentation" id="suspTabItem" hidden><button class="nav-link" type="button" role="tab" aria-selected="false" data-tab="susp">Suspensions</button></li>
  </ul>

  <section id="leavePanel">
    <div class="row g-3 mb-3">
      <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body"><small class="text-muted">Waiting for a decision</small><h3 class="mb-0" id="leavePending">0</h3></div></div></div>
      <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body"><small class="text-muted">Approved</small><h3 class="mb-0" id="leaveApproved">0</h3></div></div></div>
      <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body"><small class="text-muted">Rejected</small><h3 class="mb-0" id="leaveRejected">0</h3></div></div></div>
      <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body"><small class="text-muted">Days approved</small><h3 class="mb-0" id="leaveDaysTotal">0</h3></div></div></div>
    </div>
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white"><div class="row g-2 align-items-end">
        <div class="col-md-4"><label class="form-label small" for="leaveSearch">Find</label><input class="form-control" type="search" id="leaveSearch" placeholder="Staff member or leave type"></div>
        <div class="col-md-3"><label class="form-label small" for="leaveStatusFilter">Status</label><select id="leaveStatusFilter" class="form-select"><option value="">All</option><option value="pending">Waiting for a decision</option><option value="approved">Approved</option><option value="rejected">Rejected</option><option value="cancelled">Cancelled</option></select></div>
        <div class="col-md-5 text-md-end"><button id="leaveCsv" class="btn btn-outline-secondary" type="button"><i class="bi bi-download me-1" aria-hidden="true"></i>CSV</button> <button id="leavePrint" class="btn btn-outline-secondary" type="button"><i class="bi bi-printer me-1" aria-hidden="true"></i>Print</button></div>
      </div></div>
      <div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th scope="col">Staff member</th><th scope="col">Leave</th><th scope="col">Dates</th><th scope="col">Days</th><th scope="col">Reason</th><th scope="col">Status</th><th scope="col" class="text-end"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody id="leaveBody"><tr><td colspan="7" class="text-center py-4">Loading…</td></tr></tbody></table></div>
    </div>
  </section>

  <section id="suspPanel" hidden>
    <div class="alert alert-warning small">A suspended staff member cannot sign in or use the system from the first to the last day of the suspension. Lifting it restores access at once.</div>
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0"><thead class="table-light"><tr><th scope="col">Staff member</th><th scope="col">From</th><th scope="col">To</th><th scope="col">Reason</th><th scope="col">Status</th><th scope="col">Decided by</th><th scope="col" class="text-end"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody id="suspBody"></tbody></table></div></div>
  </section>
</div>

<div class="modal fade" id="leaveRequestModal" tabindex="-1" aria-labelledby="leaveReqTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-scrollable"><form class="modal-content" id="leaveReqForm" novalidate>
  <div class="modal-header"><h2 class="modal-title h5" id="leaveReqTitle">Request leave</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <div class="mb-3" id="leaveStaffWrap" hidden><label class="form-label" for="leaveStaffId">Who is this for</label><select id="leaveStaffId" class="form-select"><option value="">Myself</option></select></div>
    <div class="mb-3"><label class="form-label" for="leaveTypeId">Kind of leave</label><select id="leaveTypeId" class="form-select" required><option value="">Choose</option></select></div>
    <div class="row g-2"><div class="col"><label class="form-label" for="leaveStart">First day</label><input id="leaveStart" type="date" class="form-control" required></div><div class="col"><label class="form-label" for="leaveEnd">Last day</label><input id="leaveEnd" type="date" class="form-control" required></div></div>
    <div class="mt-3"><label class="form-label" for="leaveReason">Reason</label><textarea id="leaveReason" class="form-control" rows="3" required></textarea></div>
    <div class="mt-3" id="leaveRecWrap" hidden><label class="form-label" for="leaveRecommendation">Your recommendation</label><textarea id="leaveRecommendation" class="form-control" rows="2" placeholder="For example: recommended, cover arranged with Mr. Kiprono"></textarea></div>
    <div class="mt-3"><label class="form-label" for="leaveReliefId">Who covers the work (optional)</label><select id="leaveReliefId" class="form-select"><option value="">Nobody named</option></select></div>
    <div class="form-check mt-3" id="leavePlaceWrap" hidden><input class="form-check-input" type="checkbox" id="leavePlace"><label class="form-check-label" for="leavePlace">Place on leave now (approved, no request needed)</label></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" data-year-write id="submitLeaveBtn">Send request</button></div>
</form></div></div>

<div class="modal fade" id="leaveDecisionModal" tabindex="-1" aria-labelledby="leaveDecTitle" aria-hidden="true"><div class="modal-dialog"><form class="modal-content" id="leaveDecForm" novalidate>
  <div class="modal-header"><h2 class="modal-title h5" id="leaveDecTitle">Decide on leave</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><input type="hidden" id="decisionLeaveId"><p class="small" id="decisionWhat"></p>
    <fieldset><legend class="form-label">Decision</legend>
      <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="leaveDecision" id="decApprove" value="approved" checked><label class="form-check-label" for="decApprove">Approve</label></div>
      <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="leaveDecision" id="decReject" value="rejected"><label class="form-check-label" for="decReject">Reject</label></div></fieldset>
    <label class="form-label mt-3" for="leaveDecisionReason">Comment (required when rejecting)</label><textarea id="leaveDecisionReason" class="form-control" rows="3"></textarea></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" data-year-write>Save decision</button></div>
</form></div></div>

<div class="modal fade" id="suspensionModal" tabindex="-1" aria-labelledby="suspTitle" aria-hidden="true"><div class="modal-dialog"><form class="modal-content" id="suspForm" novalidate>
  <div class="modal-header"><h2 class="modal-title h5" id="suspTitle">Suspend a staff member</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <div class="mb-3"><label class="form-label" for="suspStaff">Staff member</label><select id="suspStaff" class="form-select" required></select></div>
    <div class="row g-2"><div class="col"><label class="form-label" for="suspFrom">First day</label><input id="suspFrom" type="date" class="form-control" required></div><div class="col"><label class="form-label" for="suspTo">Last day</label><input id="suspTo" type="date" class="form-control" required></div></div>
    <div class="mt-3"><label class="form-label" for="suspReason">Reason</label><textarea id="suspReason" class="form-control" rows="3" required></textarea></div>
    <p class="small text-muted mt-2 mb-0">They will not be able to sign in or use the system from the first to the last day.</p>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger">Suspend</button></div>
</form></div></div>
<?php asset_script($appBase, 'js/pages/staff_access.js'); ?><?php asset_script($appBase, 'js/pages/staff_leave.js'); ?>
