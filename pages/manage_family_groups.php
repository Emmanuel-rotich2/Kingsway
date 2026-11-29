<?php
/**
 * Family Groups — households.
 * A household is one family: its parents sign in to the parent portal as one
 * account and every parent sees every child of the household. The School
 * Administrator arranges households here and decides phone number changes.
 * Embedded in app_layout.php.
 */

$appBase = app_base_path();
?>

<div class="container-fluid py-4" id="familyGroupsPage">

    <div class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-success text-white">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h1 class="h4 mb-0"><i class="bi bi-house-heart me-2"></i>Family Groups</h1>
                    <small>One family, one portal account: every parent of a household sees all its children.</small>
                </div>
                <div class="btn-group">
                    <button type="button" class="btn btn-light btn-sm" id="hhNewBtn"><i class="bi bi-plus-circle me-1"></i>New household</button>
                    <button type="button" class="btn btn-outline-light btn-sm" id="hhExportBtn"><i class="bi bi-filetype-csv me-1"></i>CSV</button>
                    <button type="button" class="btn btn-outline-light btn-sm" id="hhPrintBtn"><i class="bi bi-printer me-1"></i>Print</button>
                </div>
            </div>
        </div>

        <div class="card-body">
            <ul class="nav nav-tabs mb-3" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="tabHouseholds" data-bs-toggle="tab" data-bs-target="#paneHouseholds" type="button" role="tab" aria-controls="paneHouseholds" aria-selected="true">Households</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="tabRequests" data-bs-toggle="tab" data-bs-target="#paneRequests" type="button" role="tab" aria-controls="paneRequests" aria-selected="false">
                        Phone number requests <span class="badge text-bg-warning ms-1 d-none" id="hhReqBadge">0</span>
                    </button>
                </li>
            </ul>

            <div class="tab-content">
                <!-- Households -->
                <div class="tab-pane fade show active" id="paneHouseholds" role="tabpanel" aria-labelledby="tabHouseholds">
                    <div class="row g-3 mb-3">
                        <div class="col-lg-5">
                            <label class="form-label fw-semibold" for="hhSearch">Search</label>
                            <input type="search" class="form-control" id="hhSearch" placeholder="Family, parent, phone, learner or admission number">
                        </div>
                        <div class="col-lg-3 col-md-6">
                            <label class="form-label fw-semibold" for="hhShape">Show</label>
                            <select class="form-select" id="hhShape">
                                <option value="">All households</option>
                                <option value="shared">With two or more parents</option>
                                <option value="no_learner">With no learner</option>
                                <option value="requests">With a phone request waiting</option>
                            </select>
                        </div>
                        <div class="col-lg-2 col-md-6">
                            <label class="form-label fw-semibold" for="hhPortal">Portal</label>
                            <select class="form-select" id="hhPortal">
                                <option value="">Any</option>
                                <option value="on">Portal on</option>
                                <option value="off">Portal off</option>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3 mb-3" id="hhStats">
                        <div class="col-6 col-xl-2"><div class="card border-0 bg-light h-100"><div class="card-body py-2"><small class="text-muted">Households</small><div class="h4 mb-0" data-stat="households">0</div></div></div></div>
                        <div class="col-6 col-xl-2"><div class="card border-0 bg-light h-100"><div class="card-body py-2"><small class="text-muted">Two or more parents</small><div class="h4 mb-0" data-stat="shared">0</div></div></div></div>
                        <div class="col-6 col-xl-2"><div class="card border-0 bg-light h-100"><div class="card-body py-2"><small class="text-muted">Portal on</small><div class="h4 mb-0" data-stat="portal_on">0</div></div></div></div>
                        <div class="col-6 col-xl-2"><div class="card border-0 bg-light h-100"><div class="card-body py-2"><small class="text-muted">No learner</small><div class="h4 mb-0" data-stat="no_learner">0</div></div></div></div>
                        <div class="col-6 col-xl-2"><div class="card border-0 bg-light h-100"><div class="card-body py-2"><small class="text-muted">Learners with no household</small><div class="h4 mb-0" data-stat="learners_without_household">0</div></div></div></div>
                        <div class="col-6 col-xl-2"><div class="card border-0 bg-light h-100"><div class="card-body py-2"><small class="text-muted">Phone requests waiting</small><div class="h4 mb-0" data-stat="pending_requests">0</div></div></div></div>
                    </div>

                    <div class="alert alert-danger d-none" id="hhError" role="alert"></div>
                    <div class="table-responsive print-area" id="hhPrintArea">
                        <table class="table table-hover align-middle" id="hhTable">
                            <caption class="visually-hidden">Households</caption>
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">Household</th>
                                    <th scope="col">Parents and phones</th>
                                    <th scope="col">Children</th>
                                    <th scope="col">Portal</th>
                                    <th scope="col" class="d-print-none">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="hhBody"><tr><td colspan="5" class="text-muted">Loading…</td></tr></tbody>
                        </table>
                    </div>
                    <small class="text-muted" id="hhCount"></small>
                </div>

                <!-- Phone number requests -->
                <div class="tab-pane fade" id="paneRequests" role="tabpanel" aria-labelledby="tabRequests">
                    <div class="row g-3 mb-3">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold" for="reqStatus">Status</label>
                            <select class="form-select" id="reqStatus">
                                <option value="pending">Waiting</option>
                                <option value="approved">Approved</option>
                                <option value="rejected">Not approved</option>
                                <option value="all">All</option>
                            </select>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table align-middle" id="reqTable">
                            <caption class="visually-hidden">Phone number change requests</caption>
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">Asked</th>
                                    <th scope="col">Household</th>
                                    <th scope="col">Parent</th>
                                    <th scope="col">Current number</th>
                                    <th scope="col">New number</th>
                                    <th scope="col">Reason</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Decision</th>
                                </tr>
                            </thead>
                            <tbody id="reqBody"><tr><td colspan="8" class="text-muted">Loading…</td></tr></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Manage household -->
<div class="modal fade" id="hhModal" tabindex="-1" aria-labelledby="hhModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-xl">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-success text-white">
                <h2 class="modal-title h5" id="hhModalTitle">Household</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger d-none" id="hhModalError" role="alert"></div>
                <div id="hhModalBody"><p class="text-muted">Loading…</p></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- New household -->
<div class="modal fade" id="hhNewModal" tabindex="-1" aria-labelledby="hhNewTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form class="modal-content border-0 shadow" id="hhNewForm" novalidate>
            <div class="modal-header bg-success text-white">
                <h2 class="modal-title h5" id="hhNewTitle">New household</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="hhNewName">Household name</label>
                    <input class="form-control" id="hhNewName" required maxlength="120" placeholder="e.g. Kirui family">
                </div>
                <div class="mb-2">
                    <label class="form-label" for="hhNewParentSearch">Parents</label>
                    <input class="form-control" id="hhNewParentSearch" type="search" placeholder="Search a parent by name or phone">
                    <div class="list-group mt-1" id="hhNewParentResults"></div>
                    <div class="mt-2" id="hhNewParents"></div>
                </div>
                <div class="mb-2">
                    <label class="form-label" for="hhNewLearnerSearch">Learners <span class="text-muted">(optional)</span></label>
                    <input class="form-control" id="hhNewLearnerSearch" type="search" placeholder="Search a learner by name or admission number">
                    <div class="list-group mt-1" id="hhNewLearnerResults"></div>
                    <div class="mt-2" id="hhNewLearners"></div>
                </div>
                <p class="small text-muted mb-0">A parent who was the only parent of their old household brings its children along. A parent leaving a household that keeps other parents comes alone.</p>
                <div class="alert alert-danger d-none mt-3" id="hhNewError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success">Create household</button>
            </div>
        </form>
    </div>
</div>

<script src="<?php echo $appBase; ?>/js/pages/family_groups.js?v=<?php echo asset_version('js/pages/family_groups.js'); ?>"></script>
