<?php
/**
 * Bank Accounts Management Page
 *
 * Features:
 * - 4 KPI stat cards (Total Accounts, Combined Balance, Active Accounts, Last Reconciled)
 * - Filters: search, bank and status
 * - Read-only data table of normalized school bank accounts
 * - Icon: fa-university
 */
?>


<div>
    <!-- Page Header -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="mb-1"><i class="bi bi-bank me-2 text-dark"></i>School Bank Accounts</h2>
            <p class="text-muted mb-0">View live KCB balances, expected book balances, and statements for each school bank account</p>
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-outline-secondary" data-kw-onclick="BankAccountsController.exportCSV()">
                <i class="bi bi-download me-1"></i> Export CSV
            </button>
            <button class="btn btn-outline-secondary" data-kw-onclick="BankAccountsController.printPage()">
                <i class="bi bi-printer me-1"></i> Print / PDF
            </button>
            <button class="btn btn-dark" data-kw-onclick="BankAccountsController.openMovementModal()">
                <i class="bi bi-cash-stack me-1"></i> Record bank movement
            </button>
        </div>
    </div>

    <div class="alert alert-warning d-none" id="baMismatchBanner" role="alert"></div>

    <!-- KPI Cards -->
    <div class="row g-3 mb-4">
        <div class="col-xl-3 col-md-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center">
                        <div class="rounded-circle bg-dark bg-opacity-10 p-3 me-3">
                            <i class="bi bi-bank fa-lg text-dark"></i>
                        </div>
                        <div>
                            <h6 class="text-muted mb-1">Total Accounts</h6>
                            <h3 class="mb-0" id="kpiTotalAccounts">0</h3>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center">
                        <div class="rounded-circle bg-success bg-opacity-10 p-3 me-3">
                            <i class="bi bi-coin fa-lg text-success"></i>
                        </div>
                        <div>
                            <h6 class="text-muted mb-1">Live KCB Balance</h6>
                            <h3 class="mb-0" id="kpiCombinedBalance">KES 0</h3>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center">
                        <div class="rounded-circle bg-primary bg-opacity-10 p-3 me-3">
                            <i class="bi bi-check-lg-double fa-lg text-primary"></i>
                        </div>
                        <div>
                            <h6 class="text-muted mb-1">Active Accounts</h6>
                            <h3 class="mb-0" id="kpiActiveAccounts">0</h3>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center">
                        <div class="rounded-circle bg-warning bg-opacity-10 p-3 me-3">
                            <i class="bi bi-calendar-alt fa-lg text-warning"></i>
                        </div>
                        <div>
                            <h6 class="text-muted mb-1">Last Reconciled</h6>
                            <h4 class="mb-0" id="kpiLastReconciled">N/A</h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filters Row -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label small text-muted">Search</label>
                    <input type="text" class="form-control" id="baSearch" placeholder="Search bank, account name, number..." data-kw-oninput="BankAccountsController.filterData()">
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted">Bank</label>
                    <select class="form-select" id="baBankFilter" data-kw-onchange="BankAccountsController.filterData()">
                        <option value="">All Banks</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted">Status</label>
                    <select class="form-select" id="baStatusFilter" data-kw-onchange="BankAccountsController.filterData()">
                        <option value="">All Statuses</option>
                        <option value="Active">Active</option>
                        <option value="Pending_verification">Pending verification</option>
                        <option value="Suspended">Suspended</option>
                        <option value="Closed">Closed</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button class="btn btn-outline-secondary w-100" data-kw-onclick="BankAccountsController.clearFilters()">
                        <i class="bi bi-x-lg me-1"></i> Clear
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Data Table -->
    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="bankAccountsTable">
                    <thead class="table-light">
                        <tr>
                            <th width="50">#</th>
                            <th scope="col">Bank Name</th>
                            <th scope="col">Account Name</th>
                            <th scope="col">Account Number</th>
                            <th class="text-end">Live balance (KES)</th>
                            <th class="text-end">Expected book (KES)</th>
                            <th class="text-end">Difference (KES)</th>
                            <th class="text-center">Status</th>
                            <th scope="col">Balance checked</th>
                            <th class="text-center" width="220">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="bankAccountsTableBody">
                        <tr>
                            <td colspan="11" class="text-center py-4">
                                <div class="spinner-border text-dark spinner-border-sm me-2" role="status"></div>
                                Loading bank accounts...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer bg-white d-flex justify-content-between align-items-center">
            <span class="text-muted small" id="baTableInfo">Showing 0 records</span>
            <nav>
                <ul class="pagination pagination-sm mb-0" id="baPagination"></ul>
            </nav>
        </div>
    </div>

    <div class="card border-0 shadow-sm mt-4 d-none" id="baStatementCard">
        <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h5 class="mb-1" id="baStatementTitle">Account statement</h5>
                <p class="small text-muted mb-0" id="baStatementMeta"></p>
            </div>
            <div class="d-flex gap-2">
                <button class="btn btn-outline-secondary btn-sm" data-kw-onclick="BankAccountsController.exportStatementCSV()">
                    <i class="bi bi-download me-1"></i> Statement CSV
                </button>
                <button class="btn btn-outline-secondary btn-sm" data-kw-onclick="BankAccountsController.printPage()">
                    <i class="bi bi-printer me-1"></i> Print / PDF
                </button>
            </div>
        </div>
        <div class="card-body">
            <div class="row g-3 align-items-end mb-3">
                <div class="col-md-3">
                    <label class="form-label small text-muted" for="baStatementFrom">From</label>
                    <input type="date" class="form-control" id="baStatementFrom" data-kw-onchange="BankAccountsController.reloadStatement()">
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-muted" for="baStatementTo">To</label>
                    <input type="date" class="form-control" id="baStatementTo" data-kw-onchange="BankAccountsController.reloadStatement()">
                </div>
            </div>
            <div class="row g-3 mb-3" id="baStatementSummary"></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="bankAccountStatementTable">
                    <caption class="visually-hidden">Bank account statement</caption>
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            <th>Reference</th>
                            <th>Description</th>
                            <th class="text-end">Credit</th>
                            <th class="text-end">Debit</th>
                            <th class="text-end">Running balance</th>
                        </tr>
                    </thead>
                    <tbody id="baStatementBody">
                        <tr><td colspan="6" class="text-center py-4 text-muted">Select an account to open its statement.</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mt-4 mb-2">
                <div>
                    <h6 class="mb-1">KCB bank statement</h6>
                    <p class="small text-muted mb-0" id="baKcbStatementMeta">Movements KCB holds for this account in the same period.</p>
                </div>
                <button class="btn btn-outline-secondary btn-sm" data-kw-onclick="BankAccountsController.exportKcbStatementCSV()">
                    <i class="bi bi-download me-1"></i> KCB statement CSV
                </button>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0" id="bankAccountKcbStatementTable">
                    <caption class="visually-hidden">KCB bank statement</caption>
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            <th>Bank reference</th>
                            <th>Narration</th>
                            <th class="text-end">Credit</th>
                            <th class="text-end">Debit</th>
                            <th class="text-end">Bank balance</th>
                            <th>School records</th>
                        </tr>
                    </thead>
                    <tbody id="baKcbStatementBody">
                        <tr><td colspan="7" class="text-center py-3 text-muted">Open a KCB account statement to load it.</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="row g-2 align-items-end mt-4">
                <div class="col-md-5">
                    <label class="form-label small text-muted" for="baTxnQueryRef">Check a bank reference with KCB</label>
                    <input type="text" class="form-control" id="baTxnQueryRef" maxlength="40" placeholder="Example: FT26359ABC12">
                </div>
                <div class="col-md-2">
                    <button type="button" class="btn btn-outline-dark w-100" data-kw-onclick="BankAccountsController.queryTransaction()">Check with KCB</button>
                </div>
                <div class="col-12" id="baTxnQueryResult"></div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mt-4 mb-2">
                <div>
                    <h6 class="mb-1">Monthly reconciliation</h6>
                    <p class="small text-muted mb-0">A finished month signs off only when the bank closing balance equals the books and every KCB statement line is recorded.</p>
                </div>
                <button class="btn btn-outline-secondary btn-sm" data-kw-onclick="BankAccountsController.exportSignoffsCSV()">
                    <i class="bi bi-download me-1"></i> Sign-offs CSV
                </button>
            </div>
            <div class="row g-2 align-items-end mb-2" id="baSignoffForm">
                <div class="col-md-2">
                    <label class="form-label small text-muted" for="baSignoffMonth">Month</label>
                    <input type="month" class="form-control" id="baSignoffMonth">
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-muted" for="baSignoffBank">Bank closing balance (only if KCB is unavailable)</label>
                    <input type="number" step="0.01" class="form-control" id="baSignoffBank">
                </div>
                <div class="col-md-4">
                    <label class="form-label small text-muted" for="baSignoffNotes">Notes</label>
                    <input type="text" class="form-control" id="baSignoffNotes" maxlength="500" placeholder="Example: checked against the KCB statement of 30 Nov">
                </div>
                <div class="col-md-3">
                    <button type="button" class="btn btn-dark w-100" data-kw-onclick="BankAccountsController.signOffMonth()">Sign off month</button>
                </div>
                <div class="col-12" id="baSignoffResult"></div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" id="bankAccountSignoffTable">
                    <caption class="visually-hidden">Monthly reconciliation sign-offs</caption>
                    <thead class="table-light">
                        <tr>
                            <th>Month</th>
                            <th class="text-end">Bank closing</th>
                            <th class="text-end">Book closing</th>
                            <th>Bank balance from</th>
                            <th class="text-end">Statement lines</th>
                            <th>Notes</th>
                            <th>Signed off</th>
                        </tr>
                    </thead>
                    <tbody id="baSignoffBody">
                        <tr><td colspan="7" class="text-center py-3 text-muted">No months signed off yet.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="baMovementModal" tabindex="-1" aria-labelledby="baMovementModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="baMovementModalLabel">Record bank movement</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted">Record a withdrawal, bank charge, or unrecorded credit that KCB will not send as an instant payment notification.</p>
                <form id="baMovementForm">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label" for="baMovementAccount">Account</label>
                            <select class="form-select" id="baMovementAccount" required></select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="baMovementType">Movement</label>
                            <select class="form-select" id="baMovementType" data-kw-onchange="BankAccountsController.syncMovementFields()">
                                <option value="withdrawal">Withdrawal</option>
                                <option value="charge">Bank charge</option>
                                <option value="unrecorded_credit">Unrecorded credit</option>
                            </select>
                        </div>
                        <div class="col-md-6" id="baMovementChannelWrap">
                            <label class="form-label" for="baMovementChannel">Where it happened</label>
                            <select class="form-select" id="baMovementChannel">
                                <option value="">Select channel</option>
                                <option value="atm">ATM</option>
                                <option value="branch">Bank branch</option>
                                <option value="agent">Agent</option>
                                <option value="internet_banking">Internet banking</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="baMovementAmount">Amount (KES)</label>
                            <input type="number" class="form-control" id="baMovementAmount" min="0.01" step="0.01" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="baMovementDate">Date</label>
                            <input type="date" class="form-control" id="baMovementDate" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="baMovementReference">Bank reference</label>
                            <input type="text" class="form-control" id="baMovementReference" maxlength="100" placeholder="Optional bank or slip reference">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="baMovementNarration">Where the difference is</label>
                            <textarea class="form-control" id="baMovementNarration" rows="3" maxlength="255" required placeholder="Example: ATM cash withdrawn for petty cash"></textarea>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-dark" data-kw-onclick="BankAccountsController.saveMovement()">Save movement</button>
            </div>
        </div>
    </div>
</div>

<style>
@media print {
    .btn, .pagination, #baSearch, #baBankFilter, #baStatusFilter, #baMovementModal, #baTxnQueryRef, label[for="baTxnQueryRef"], #baSignoffForm { display: none !important; }
    #baStatementCard { display: block !important; }
}
</style>

<?php asset_script($appBase, 'js/pages/bank_accounts.js'); ?>
