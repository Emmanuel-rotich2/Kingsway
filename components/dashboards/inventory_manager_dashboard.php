<?php
/**
 * Inventory Manager dashboard: school property (furniture, desks, chairs,
 * equipment, stationery) in the general store, requisitions from departments
 * and purchasing. Food is the Food Store Manager's; uniforms and merchandise
 * are the school shop's (outside the school compound).
 */
$rootId = 'inventoryManagerDashboard';
?>

<div class="container-fluid py-3 role-dashboard dashboard-inventory inventory-command" id="<?= $rootId ?>">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h4 class="fw-bold mb-0"><i class="fas fa-chair text-primary me-2"></i>School Property</h4>
            <p class="text-muted small mb-0">Desks, chairs, furniture, equipment and stationery held by the school, and what departments ask for.</p>
        </div>
        <div class="d-flex gap-2 d-print-none">
            <a class="btn btn-sm btn-outline-primary" href="?route=manage_inventory"><i class="fas fa-boxes me-1"></i>Property &amp; items</a>
            <a class="btn btn-sm btn-outline-primary" href="?route=manage_requisitions"><i class="fas fa-clipboard-list me-1"></i>Requisitions</a>
            <a class="btn btn-sm btn-outline-primary" href="?route=purchase_orders"><i class="fas fa-truck me-1"></i>Purchase orders</a>
        </div>
    </div>

    <section class="inventory-kpis mb-3" aria-label="School property key figures">
        <article class="inventory-kpi"><span>Property items</span><strong id="imItems">—</strong><small>Items in the general store</small></article>
        <article class="inventory-kpi inventory-kpi--warning"><span>Low stock</span><strong id="imLow">—</strong><small>At or below the reorder level</small></article>
        <article class="inventory-kpi inventory-kpi--danger"><span>Out of stock</span><strong id="imOut">—</strong><small>None left</small></article>
        <article class="inventory-kpi"><span>Requisitions waiting</span><strong id="imReq">—</strong><small>Pending approval or issue</small></article>
    </section>

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span class="fw-semibold">Reorder: low and out of stock</span>
                    <a class="small" href="?route=low_stock_alerts">All</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 small" id="imLowTable">
                        <thead class="table-light"><tr><th>Item</th><th>Category</th><th class="text-end">In store</th><th class="text-end">Reorder at</th></tr></thead>
                        <tbody><tr><td colspan="4" class="text-center text-muted py-3">Loading…</td></tr></tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span class="fw-semibold">Requisitions to act on</span>
                    <a class="small" href="?route=manage_requisitions">All</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 small" id="imReqTable">
                        <thead class="table-light"><tr><th>Ref</th><th>Requested by</th><th>Date</th><th>Status</th></tr></thead>
                        <tbody><tr><td colspan="4" class="text-center text-muted py-3">Loading…</td></tr></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php asset_script($appBase, 'js/dashboards/inventory_manager_dashboard.js'); ?>
