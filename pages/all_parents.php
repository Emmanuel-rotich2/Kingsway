<?php
/**
 * All Parents/Guardians Page
 * 
 * Purpose: View and manage all parents/guardians
 * Features:
 * - List all parents with their children
 * - Communication history
 * - Fee status overview
 */
?>
<link rel="stylesheet" href="<?= htmlspecialchars($appBase, ENT_QUOTES, 'UTF-8') ?>/css/pages/all-parents.css?v=<?= asset_version('css/pages/all-parents.css') ?>">

<div>
    <!-- Page Header -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h4 class="mb-1"><i class="bi bi-people me-2"></i>Parents & Guardians</h4>
                    <p class="text-muted mb-0">Manage parent/guardian information and communications</p>
                </div>
                <div class="btn-group">
                    <button class="btn btn-primary" type="button" id="addParent">
                        <i class="bi bi-plus-lg me-1"></i> Add Parent
                    </button>
                    <a class="btn btn-outline-primary" href="home.php?route=manage_sms">
                        <i class="bi bi-envelope me-1"></i> Send Message
                    </a>
                </div>
            </div>
        </div>
    </div>

    <!-- Stats -->
    <div class="row mb-4">
        <div class="col-md-4">
            <div class="card bg-primary text-white">
                <div class="card-body text-center">
                    <h2 id="totalParents">--</h2>
                    <p class="mb-0">Total Parents</p>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card bg-success text-white">
                <div class="card-body text-center">
                    <h2 id="activeParents">--</h2>
                    <p class="mb-0">With Active Students</p>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card bg-info text-white">
                <div class="card-body text-center">
                    <h2 id="owingParents">--</h2>
                    <p class="mb-0">With a Fee Balance</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Parents Table -->
    <div class="card">
        <div class="card-header">
            <div class="row g-2">
                <div class="col-md-4">
                    <input type="text" class="form-control" id="searchParent"
                        placeholder="Search parent name or phone...">
                </div>
                <div class="col-md-3">
                    <select class="form-select" id="filterByClass">
                        <option value="">All Classes</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <select class="form-select" id="filterByFeeStatus">
                        <option value="">All Fee Status</option>
                        <option value="clear">Cleared</option>
                        <option value="owing">Has Balance</option>
                        <option value="unknown">Fee Data Unavailable</option>
                    </select>
                </div>
                <div class="col-md-2 d-flex gap-2">
                    <button class="btn btn-outline-secondary w-100" type="button" id="exportParents">
                        <i class="bi bi-download"></i> CSV
                    </button>
                    <button class="btn btn-outline-secondary w-100" type="button" id="printParents">
                        <i class="bi bi-printer"></i> Print
                    </button>
                </div>
            </div>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover" id="parentsTable">
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">Name</th>
                            <th scope="col">Phone</th>
                            <th scope="col">Email</th>
                            <th scope="col">Children</th>
                            <th scope="col">Fee Status</th>
                            <th scope="col" class="d-print-none">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td colspan="7" class="text-center">Loading parents...</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php asset_script($appBase, 'js/pages/all_parents.js'); ?>