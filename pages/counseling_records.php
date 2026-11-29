<?php
/**
 * Counseling Records Page
 * 
 * Purpose: Manage student counseling records
 * Features:
 * - Counseling session logging
 * - Student tracking
 * - Confidential records management
 */
?>

<link rel="stylesheet" href="<?= htmlspecialchars($appBase, ENT_QUOTES, 'UTF-8') ?>/css/pages/chaplaincy.css?v=<?= asset_version('css/pages/chaplaincy.css') ?>">
<div class="kw-care">
    <!-- Page Header -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h4 class="care-title mb-1"><i class="bi bi-heart me-2"></i>Counseling Records</h4>
                    <p class="text-muted mb-0">Confidential student counseling and support records</p><p class="care-seal" role="note"><i class="bi bi-lock" aria-hidden="true"></i>Confidential pastoral record. Share only with staff who need it to help the learner.</p>
                </div>
                <button class="btn btn-primary" type="button" id="newSessionBtn">
                    <i class="bi bi-plus-lg me-1"></i> New Session
                </button>
            </div>
        </div>
    </div>

    <div class="alert alert-info">
        <i class="bi bi-lock me-2"></i>
        <strong>Confidential:</strong> All records on this page are strictly confidential and access is restricted.
    </div>

    <!-- Stats -->
    <div class="row mb-4">
        <div class="col-md-3">
            <div class="card">
                <div class="card-body text-center">
                    <h3 id="totalSessions">--</h3>
                    <p class="text-muted mb-0">Total Sessions</p>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body text-center">
                    <h3 id="activeStudents">--</h3>
                    <p class="text-muted mb-0">Active Counselees</p>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body text-center">
                    <h3 id="scheduledSessions">--</h3>
                    <p class="text-muted mb-0">Scheduled This Week</p>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body text-center">
                    <h3 id="referrals">--</h3>
                    <p class="text-muted mb-0">External Referrals</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Sessions Table -->
    <div class="card">
        <div class="card-header">
            <div class="row g-2">
                <div class="col-md-4">
                    <input type="text" class="form-control" id="searchStudent" placeholder="Search by counselee name...">
                </div>
                <div class="col-md-3">
                    <select class="form-select" id="filterType">
                        <option value="">All Types</option>
                        <option value="academic">Academic</option>
                        <option value="behavioral">Behavioral</option>
                        <option value="personal">Personal</option>
                        <option value="career">Career Guidance</option>
                        <option value="crisis">Crisis Intervention</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <input type="date" class="form-control" id="filterDate">
                </div>
            </div>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover" id="sessionsTable">
                    <thead>
                        <tr>
                            <th scope="col">Date</th>
                            <th scope="col">Counselee</th>
                            <th scope="col">Class</th>
                            <th scope="col">Type</th>
                            <th scope="col">Counselor</th>
                            <th scope="col">Status</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php asset_script($appBase, 'js/pages/counseling_records.js'); ?>

<!-- Record a counselling session (the button above opened a modal that was missing). -->
<div class="modal fade" id="newSessionModal" tabindex="-1" aria-labelledby="newSessionTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg"><form class="modal-content" id="newSessionForm" novalidate>
    <div class="modal-header"><h2 class="modal-title h5" id="newSessionTitle">Record a counselling session</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <div class="row g-2">
        <div class="col-md-4"><label class="form-label small" for="nsWho">Counselling</label>
          <select class="form-select" id="nsWho"><option value="student">A learner</option><option value="staff">A staff member</option></select></div>
        <div class="col-md-8"><label class="form-label small" for="nsPerson">Name or admission number</label>
          <input class="form-control" id="nsPerson" list="nsPeople" autocomplete="off" required placeholder="Start typing to find them"><datalist id="nsPeople"></datalist></div>
        <div class="col-md-6"><label class="form-label small" for="nsDate">When</label><input class="form-control" type="datetime-local" id="nsDate" required></div>
        <div class="col-md-6"><label class="form-label small" for="nsType">Kind of session</label>
          <select class="form-select" id="nsType"><option value="individual">One to one</option><option value="group">Group</option><option value="family">With family</option><option value="crisis">Crisis support</option><option value="follow_up">Follow-up</option></select></div>
        <div class="col-12"><label class="form-label small" for="nsSummary">What was discussed</label><textarea class="form-control" id="nsSummary" rows="3" required maxlength="5000"></textarea></div>
        <div class="col-12"><label class="form-label small" for="nsPlan">Agreed next steps</label><textarea class="form-control" id="nsPlan" rows="2" maxlength="3000"></textarea></div>
        <div class="col-md-6"><label class="form-label small" for="nsFollow">Follow up on</label><input class="form-control" type="date" id="nsFollow"></div>
        <div class="col-12"><label class="form-label small" for="nsPrivate">Private notes (counsellor only)</label><textarea class="form-control" id="nsPrivate" rows="2" maxlength="5000"></textarea></div>
      </div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save session</button></div>
  </form></div>
</div>
<?php asset_script($appBase, 'js/components/care_ui.js'); ?>
