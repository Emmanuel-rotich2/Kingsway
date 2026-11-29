<?php
/**
 * Bursar (Accountant) dashboard — fees, collections and outstanding balances
 * for one term. Data: GET /api/finance/bursar-dashboard (FinanceDashboardService::bursar).
 * Year and term changes reload at once.
 */
$base = htmlspecialchars($appBase, ENT_QUOTES, 'UTF-8');
?>
<style>
  #accountantDashboard { --bd-navy: #0f2d52; --bd-teal: #0d8a8a; --bd-blue: #1f6fd1; --bd-sky: #3a8ee6; --bd-mint: #33b99a; --bd-red: #e0474c;
    --bd-line: #e6ebf1; --bd-muted: #6b7686; --bd-ink: #13233a; color: var(--bd-ink); }
  #accountantDashboard .bd-head h1 { font-size: 1.6rem; font-weight: 700; color: var(--bd-navy); margin: 0; }
  #accountantDashboard .bd-head p { color: var(--bd-muted); margin: .15rem 0 0; }
  #accountantDashboard .bd-select { min-width: 11rem; }
  #accountantDashboard .bd-btn-teal { background: var(--bd-teal); border-color: var(--bd-teal); color: #fff; }
  #accountantDashboard .bd-btn-teal:hover { background: #0a7272; color: #fff; }
  #accountantDashboard .bd-attn { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .6rem; }
  #accountantDashboard .bd-attn > * { background: #fdeeee; border-radius: .5rem; padding: .8rem .9rem; display: flex; gap: .75rem; align-items: center;
    color: var(--bd-ink); text-decoration: none; min-height: 4.4rem; border: 0; text-align: start; }
  #accountantDashboard a.bd-attn-item:hover { background: #fbe1e1; }
  #accountantDashboard .bd-attn i.bd-ic { font-size: 1.35rem; color: var(--bd-red); width: 2.4rem; height: 2.4rem; border-radius: 50%; background: #fff;
    display: inline-flex; align-items: center; justify-content: center; flex: none; }
  #accountantDashboard .bd-attn b { display: block; font-size: .88rem; }
  #accountantDashboard .bd-attn small { color: #5b4950; line-height: 1.25; display: block; }
  #accountantDashboard .bd-attn .bi-chevron-right { margin-inline-start: auto; color: var(--bd-muted); }
  #accountantDashboard .bd-attn .bd-ok { background: #e8f6ef; }
  #accountantDashboard .bd-attn .bd-ok i.bd-ic { color: #178a50; }
  #accountantDashboard .bd-kpis { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: .6rem; }
  #accountantDashboard .bd-kpi { border-radius: .55rem; color: #fff; padding: 1rem; display: flex; gap: .8rem; align-items: center; min-height: 5.2rem; }
  #accountantDashboard .bd-kpi i { font-size: 1.4rem; width: 2.6rem; height: 2.6rem; border-radius: 50%; background: rgb(255 255 255 / .16);
    display: inline-flex; align-items: center; justify-content: center; flex: none; }
  #accountantDashboard .bd-kpi small { display: block; opacity: .9; font-size: .82rem; }
  #accountantDashboard .bd-kpi strong { display: block; font-size: 1.22rem; font-variant-numeric: tabular-nums; white-space: nowrap; }
  #accountantDashboard .k-navy { background: var(--bd-navy); } #accountantDashboard .k-teal { background: var(--bd-teal); }
  #accountantDashboard .k-blue { background: var(--bd-blue); } #accountantDashboard .k-sky { background: var(--bd-sky); }
  #accountantDashboard .k-mint { background: var(--bd-mint); } #accountantDashboard .k-red { background: var(--bd-red); }
  #accountantDashboard .bd-panel { background: #fff; border: 1px solid var(--bd-line); border-radius: .55rem; padding: 1rem 1.1rem; height: 100%; }
  #accountantDashboard .bd-panel h2 { font-size: 1rem; font-weight: 600; margin: 0 0 .75rem; display: flex; align-items: center; gap: .5rem; }
  #accountantDashboard .bd-panel h2 i { color: var(--bd-navy); }
  #accountantDashboard .bd-panel h2 .bd-preview { font-weight: 400; color: var(--bd-muted); }
  #accountantDashboard .bd-panel h2 a { margin-inline-start: auto; font-size: .85rem; font-weight: 500; color: var(--bd-teal); text-decoration: none; }
  #accountantDashboard .bd-chart { position: relative; height: 230px; }
  #accountantDashboard .bd-donut-row { display: grid; grid-template-columns: 210px 1fr; gap: 1rem; align-items: center; }
  #accountantDashboard .bd-donut { position: relative; height: 190px; }
  #accountantDashboard .bd-legend { list-style: none; margin: 0; padding: 0; font-size: .86rem; }
  #accountantDashboard .bd-legend li { display: grid; grid-template-columns: .7rem 1fr auto auto; gap: .55rem; align-items: center; padding: .28rem 0; }
  #accountantDashboard .bd-legend .dot { width: .6rem; height: .6rem; border-radius: 50%; }
  #accountantDashboard .bd-legend .num { font-variant-numeric: tabular-nums; text-align: end; }
  #accountantDashboard .bd-legend .pct { color: var(--bd-muted); min-width: 3.4rem; text-align: end; }
  #accountantDashboard .bd-empty { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center;
    color: var(--bd-muted); font-size: .82rem; pointer-events: none; }
  #accountantDashboard .bd-empty i { font-size: 1.6rem; color: var(--bd-navy); width: 3.6rem; height: 3.6rem; border-radius: 50%; background: #eef3f8;
    display: inline-flex; align-items: center; justify-content: center; margin-bottom: .4rem; }
  #accountantDashboard .bd-empty b { color: var(--bd-ink); font-size: .88rem; }
  #accountantDashboard table.bd-table { font-size: .86rem; margin: 0; }
  #accountantDashboard table.bd-table th { font-weight: 500; color: var(--bd-muted); border-bottom-width: 1px; }
  #accountantDashboard table.bd-table td, #accountantDashboard table.bd-table th { padding: .32rem .5rem; }
  #accountantDashboard table.bd-table tfoot td { font-weight: 700; background: #f3f6fa; }
  #accountantDashboard .num { font-variant-numeric: tabular-nums; }
  #accountantDashboard .bd-status { background: #fde3e4; color: #b42d33; border-radius: .3rem; padding: .1rem .45rem; font-size: .76rem; }
  @media (max-width: 1399px) { #accountantDashboard .bd-kpis { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
  @media (max-width: 991px) { #accountantDashboard .bd-attn { grid-template-columns: repeat(2, minmax(0, 1fr)); } #accountantDashboard .bd-donut-row { grid-template-columns: 1fr; } }
  @media (max-width: 575px) { #accountantDashboard .bd-kpis, #accountantDashboard .bd-attn { grid-template-columns: 1fr; } }
  @media print {
    #accountantDashboard .bd-actions, #accountantDashboard .bd-select-wrap { display: none !important; }
    #accountantDashboard .bd-kpi { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    @page { size: A4 landscape; }
  }
</style>

<div class="container-fluid py-4" id="accountantDashboard">
  <div class="bd-head d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
    <div>
      <h1>Bursar Dashboard</h1>
      <p>Overview of fees, collections and outstanding balances <span id="bdTermLabel"></span></p>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
      <div class="bd-select-wrap d-flex gap-2">
        <label class="visually-hidden" for="bdYear">Academic year</label>
        <select class="form-select form-select-sm bd-select" id="bdYear"></select>
        <label class="visually-hidden" for="bdTerm">Term</label>
        <select class="form-select form-select-sm bd-select" id="bdTerm"></select>
      </div>
      <div class="bd-actions d-flex flex-wrap gap-2">
        <a class="btn btn-sm bd-btn-teal" href="<?= $base ?>/home.php?route=manage_payments"><i class="bi bi-receipt me-1" aria-hidden="true"></i>Record payment</a>
        <a class="btn btn-sm btn-outline-secondary" href="<?= $base ?>/home.php?route=student_fees"><i class="bi bi-envelope me-1" aria-hidden="true"></i>Send statement</a>
        <div class="dropdown">
          <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-download me-1" aria-hidden="true"></i>Export report</button>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><button class="dropdown-item" type="button" id="bdCsv">Download CSV</button></li>
            <li><button class="dropdown-item" type="button" id="bdPrint">Print or save as PDF</button></li>
          </ul>
        </div>
      </div>
    </div>
  </div>

  <div class="alert alert-danger" id="bdError" role="alert" hidden></div>

  <section class="bd-attn mb-3" id="bdAttention" aria-label="Needs attention"></section>

  <section class="bd-kpis mb-3" aria-label="Term totals">
    <div class="bd-kpi k-navy"><i class="bi bi-stack" aria-hidden="true"></i><div><small>Billed</small><strong id="bdBilled">–</strong></div></div>
    <div class="bd-kpi k-teal"><i class="bi bi-file-earmark-text" aria-hidden="true"></i><div><small>Allocated</small><strong id="bdAllocated">–</strong></div></div>
    <div class="bd-kpi k-blue"><i class="bi bi-bank" aria-hidden="true"></i><div><small>Cash received</small><strong id="bdCash">–</strong></div></div>
    <div class="bd-kpi k-sky"><i class="bi bi-clock-history" aria-hidden="true"></i><div><small>Outstanding</small><strong id="bdOutstanding">–</strong></div></div>
    <div class="bd-kpi k-mint"><i class="bi bi-wallet2" aria-hidden="true"></i><div><small>Credit balance</small><strong id="bdCredit">–</strong></div></div>
    <div class="bd-kpi k-red"><i class="bi bi-phone" aria-hidden="true"></i><div><small>Unreconciled M-Pesa</small><strong id="bdMpesa">–</strong></div></div>
  </section>

  <div class="row g-3 mb-3">
    <div class="col-xl-6"><section class="bd-panel">
      <h2><i class="bi bi-graph-up" aria-hidden="true"></i>Daily collections vs run-rate target</h2>
      <div class="bd-chart"><canvas id="bdDailyChart" aria-label="Daily fee collections" role="img"></canvas>
        <div class="bd-empty" id="bdDailyEmpty" hidden><i class="bi bi-bar-chart" aria-hidden="true"></i><b>No confirmed payments in this period.</b>Collections appear once payments are confirmed.</div></div>
      <p class="small text-muted mb-0 mt-2" id="bdTargetNote"></p>
    </section></div>
    <div class="col-xl-6"><section class="bd-panel">
      <h2><i class="bi bi-people" aria-hidden="true"></i>Receivables ageing</h2>
      <div class="bd-donut-row">
        <div class="bd-donut"><canvas id="bdAgeChart" aria-label="Outstanding fees by age" role="img"></canvas>
          <div class="bd-empty" id="bdAgeEmpty" hidden><i class="bi bi-bar-chart-line" aria-hidden="true"></i><b>No receivables to show</b>Balances appear once fees are billed and owed.</div></div>
        <ul class="bd-legend" id="bdAgeLegend"></ul>
      </div>
    </section></div>
  </div>

  <div class="row g-3 mb-3">
    <div class="col-xl-6"><section class="bd-panel">
      <h2><i class="bi bi-receipt-cutoff" aria-hidden="true"></i>Receipts by payment method</h2>
      <div class="bd-donut-row">
        <div class="bd-donut"><canvas id="bdMethodChart" aria-label="Fee receipts by payment method" role="img"></canvas>
          <div class="bd-empty" id="bdMethodEmpty" hidden><i class="bi bi-credit-card" aria-hidden="true"></i><b>No receipts yet</b>The breakdown appears once payments are received.</div></div>
        <ul class="bd-legend" id="bdMethodLegend"></ul>
      </div>
    </section></div>
    <div class="col-xl-6"><section class="bd-panel">
      <h2><i class="bi bi-people-fill" aria-hidden="true"></i>Collection rate by class</h2>
      <div class="table-responsive"><table class="table bd-table"><thead><tr><th scope="col">Class</th><th scope="col" class="text-end">Collected</th><th scope="col" class="text-end">Billed</th><th scope="col" class="text-end">Rate</th></tr></thead>
        <tbody id="bdClassBody"></tbody><tfoot id="bdClassFoot"></tfoot></table></div>
    </section></div>
  </div>

  <div class="row g-3">
    <div class="col-xl-6"><section class="bd-panel">
      <h2><i class="bi bi-phone" aria-hidden="true"></i>M-Pesa exceptions <span class="bd-preview">(preview)</span><a href="<?= $base ?>/home.php?route=unmatched_payments">View all <i class="bi bi-arrow-right" aria-hidden="true"></i></a></h2>
      <div class="table-responsive"><table class="table bd-table align-middle"><thead><tr><th scope="col">#</th><th scope="col">Transaction</th><th scope="col" class="text-end">Amount (Ksh)</th><th scope="col">Age</th><th scope="col">Date</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Action</span></th></tr></thead>
        <tbody id="bdExBody"></tbody></table></div>
    </section></div>
    <div class="col-xl-6"><section class="bd-panel">
      <h2><i class="bi bi-people" aria-hidden="true"></i>Top overdue learners <span class="bd-preview">(preview)</span><a href="<?= $base ?>/home.php?route=students_with_balance">View all <i class="bi bi-arrow-right" aria-hidden="true"></i></a></h2>
      <div class="table-responsive"><table class="table bd-table"><thead><tr><th scope="col">Learner</th><th scope="col">Class</th><th scope="col" class="text-end">Balance (Ksh)</th><th scope="col" class="text-end">Days overdue</th></tr></thead>
        <tbody id="bdOverdueBody"></tbody></table></div>
    </section></div>
  </div>
</div>
<?php asset_script($appBase, 'js/dashboards/school_accountant_dashboard.js'); ?>
