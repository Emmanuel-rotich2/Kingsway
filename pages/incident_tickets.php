<?php
/**
 * Incidents & Tickets — one workspace for every staff member.
 *
 * Everyone opens tickets and follows the ones they raised. A ticket is routed
 * by what it is about: emergencies to the School Administrator and the
 * Director, money matters to the Accountant, learning to the Headteacher and
 * the Deputy Head (Academic), a class matter to the class teacher, welfare to
 * the Deputy Head (Discipline) and the Chaplain, system problems to the
 * System Administrator. Whoever handles a ticket answers, assigns it to a
 * person or a department, and resolves it with the solution.
 * Data: /api/tickets/* (TicketsController). The server decides who sees what.
 */
?>
<style>
  #ticketsPage { --tk-line: var(--kw-theme-border, #e4e8ed); }
  #ticketsPage .tk-toolbar { gap: .5rem; }
  #ticketsPage .tk-views .btn { white-space: nowrap; }
  #ticketsPage .tk-stats { display: flex; flex-wrap: wrap; border: 1px solid var(--tk-line); border-radius: .5rem; background: var(--kw-theme-surface, #fff); }
  #ticketsPage .tk-stat { flex: 1 1 8rem; padding: .6rem 1rem; border-inline-end: 1px solid var(--tk-line); }
  #ticketsPage .tk-stat:last-child { border-inline-end: 0; }
  #ticketsPage .tk-stat b { display: block; font-size: 1.35rem; line-height: 1.2; font-variant-numeric: tabular-nums; }
  #ticketsPage .tk-stat small { color: var(--kw-theme-muted, #697386); }
  #ticketsPage .tk-list { max-height: 70vh; overflow-y: auto; }
  #ticketsPage .tk-item { display: block; width: 100%; text-align: start; border: 0; border-bottom: 1px solid var(--tk-line); border-inline-start: 4px solid transparent; background: none; padding: .7rem .9rem; }
  #ticketsPage .tk-item:hover, #ticketsPage .tk-item:focus-visible { background: var(--kw-theme-bg, #f4f6f8); }
  #ticketsPage .tk-item[aria-current="true"] { background: var(--kw-theme-info-soft, #e6f6fa); }
  #ticketsPage .tk-item.p-emergency { border-inline-start-color: var(--kw-theme-bad, #b53747); }
  #ticketsPage .tk-item.p-urgent { border-inline-start-color: #d9480f; }
  #ticketsPage .tk-item.p-high { border-inline-start-color: var(--kw-theme-warn, #a86f16); }
  #ticketsPage .tk-no { font-variant-numeric: tabular-nums; color: var(--kw-theme-muted, #697386); font-size: .8rem; }
  #ticketsPage .tk-title { font-weight: 600; color: var(--kw-theme-text, #172033); }
  #ticketsPage .tk-timeline { list-style: none; padding: 0; margin: 0; }
  #ticketsPage .tk-timeline li { position: relative; padding: 0 0 1rem 1.25rem; border-inline-start: 2px solid var(--tk-line); margin-inline-start: .35rem; }
  #ticketsPage .tk-timeline li::before { content: ""; position: absolute; inset-inline-start: -.42rem; top: .2rem; width: .7rem; height: .7rem; border-radius: 50%; background: var(--kw-theme-border-strong, #cbd5e1); }
  #ticketsPage .tk-timeline li.ev-reply::before { background: var(--kw-theme-link, #0f6b3d); }
  #ticketsPage .tk-timeline li.ev-note::before { background: var(--kw-theme-warn, #a86f16); }
  #ticketsPage .tk-timeline li.ev-resolved::before { background: var(--kw-theme-good, #178a50); }
  #ticketsPage .tk-timeline li.ev-escalated::before { background: var(--kw-theme-bad, #b53747); }
  #ticketsPage .tk-note { background: var(--kw-theme-warn-soft, #fff5df); border-radius: .4rem; padding: .5rem .7rem; }
  #ticketsPage .tk-body { white-space: pre-wrap; }
  #ticketsPage dl.tk-facts { display: grid; grid-template-columns: max-content 1fr; gap: .25rem 1rem; margin: 0; }
  #ticketsPage dl.tk-facts dt { font-weight: 500; color: var(--kw-theme-muted, #697386); }
  #ticketsPage dl.tk-facts dd { margin: 0; }
  #ticketModal .tk-number { font-size: 1.8rem; font-weight: 700; letter-spacing: .02em; font-variant-numeric: tabular-nums; }
  @media print {
    #ticketsPage .tk-toolbar, #ticketsPage #tkDetail, #ticketsPage .tk-stats { display: none !important; }
    #ticketsPage .tk-print { display: table !important; }
    #ticketsPage .tk-list-wrap { display: none !important; }
  }
</style>

<div class="container-fluid py-4" id="ticketsPage">
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
    <div>
      <h3 class="mb-1"><i class="bi bi-ticket-detailed me-2" aria-hidden="true"></i>Incidents &amp; Tickets</h3>
      <p class="text-muted mb-0" id="tkLede">Report an incident or a problem and follow it until it is solved.</p>
    </div>
    <button class="btn btn-danger" type="button" id="tkNew"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Open a ticket</button>
  </div>

  <div id="tkEmergency" class="alert alert-danger d-flex align-items-center gap-2" role="alert" hidden></div>

  <div class="tk-stats mb-3" id="tkStats" aria-live="polite">
    <div class="tk-stat"><b id="tkStatActive">0</b><small>Open</small></div>
    <div class="tk-stat"><b id="tkStatEmergency">0</b><small>Emergencies open</small></div>
    <div class="tk-stat"><b id="tkStatOverdue">0</b><small>Past response time</small></div>
    <div class="tk-stat" id="tkStatUnassignedWrap" hidden><b id="tkStatUnassigned">0</b><small>Not yet assigned</small></div>
    <div class="tk-stat"><b id="tkStatResolved">0</b><small>Resolved</small></div>
  </div>

  <div class="d-flex flex-wrap align-items-end tk-toolbar mb-3">
    <div class="btn-group tk-views" role="group" aria-label="Which tickets" id="tkViews"></div>
    <div><label class="form-label small mb-1" for="tkStatus">Status</label>
      <select class="form-select form-select-sm" id="tkStatus"><option value="active">Open</option><option value="">All</option></select></div>
    <div><label class="form-label small mb-1" for="tkPriority">Priority</label>
      <select class="form-select form-select-sm" id="tkPriority"><option value="">Any</option></select></div>
    <div id="tkQueueWrap" hidden><label class="form-label small mb-1" for="tkQueue">Goes to</label>
      <select class="form-select form-select-sm" id="tkQueue"><option value="">Anyone</option></select></div>
    <div class="flex-grow-1" style="min-width:12rem"><label class="form-label small mb-1" for="tkSearch">Find</label>
      <input class="form-control form-control-sm" type="search" id="tkSearch" placeholder="Ticket number or words"></div>
    <div class="ms-auto d-flex gap-2">
      <button class="btn btn-sm btn-outline-secondary" type="button" id="tkCsv"><i class="bi bi-download me-1" aria-hidden="true"></i>CSV</button>
      <button class="btn btn-sm btn-outline-secondary" type="button" id="tkPrint"><i class="bi bi-printer me-1" aria-hidden="true"></i>Print</button>
    </div>
  </div>

  <div class="row g-3">
    <div class="col-lg-5 tk-list-wrap">
      <div class="card border-0 shadow-sm"><div class="tk-list" id="tkList" role="list"><p class="text-muted p-3 mb-0">Loading…</p></div></div>
    </div>
    <div class="col-lg-7">
      <section class="card border-0 shadow-sm" id="tkDetail" aria-live="polite">
        <div class="card-body text-muted">Choose a ticket to see its history and act on it.</div>
      </section>
    </div>
  </div>

  <table class="table table-sm tk-print d-none mt-3"><thead><tr><th scope="col">Ticket</th><th scope="col">Title</th><th scope="col">About</th><th scope="col">Priority</th><th scope="col">Status</th><th scope="col">Goes to</th><th scope="col">Assigned</th><th scope="col">Opened</th></tr></thead><tbody id="tkPrintBody"></tbody></table>
</div>

<div class="modal fade" id="ticketModal" tabindex="-1" aria-labelledby="tkModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable"><form class="modal-content" id="tkForm" novalidate>
    <div class="modal-header"><h2 class="modal-title h5" id="tkModalTitle">Open a ticket</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body" id="tkFormBody">
      <div class="alert alert-danger small" id="tkEmergencyHint" hidden>For an emergency happening now, also raise the alarm and phone the school office. This ticket alerts the School Administrator and the Director at once.</div>
      <div class="mb-3"><label class="form-label" for="tkCategory">What is it about?</label>
        <select class="form-select" id="tkCategory" required><option value="">Choose</option></select>
        <div class="form-text" id="tkGoesTo"></div></div>
      <div class="mb-3"><label class="form-label" for="tkTitle">Short title</label><input class="form-control" id="tkTitle" maxlength="180" required placeholder="For example: Water leaking in Grade 5 classroom"></div>
      <div class="mb-3"><label class="form-label" for="tkDesc">What happened?</label><textarea class="form-control" id="tkDesc" rows="4" required></textarea></div>
      <div class="mb-3" id="tkLearnerWrap" hidden>
        <label class="form-label" for="tkLearnerSearch">Learner <span id="tkLearnerReq" class="text-danger" hidden>(required)</span></label>
        <input class="form-control" id="tkLearnerSearch" type="search" autocomplete="off" placeholder="Type a name or admission number" aria-describedby="tkLearnerChosen">
        <input type="hidden" id="tkLearnerId">
        <div class="list-group mt-1" id="tkLearnerResults"></div>
        <div class="form-text" id="tkLearnerChosen"></div>
      </div>
      <div class="row g-2">
        <div class="col-md-6"><label class="form-label" for="tkLocation">Where (optional)</label><input class="form-control" id="tkLocation" maxlength="180"></div>
        <div class="col-md-6"><label class="form-label" for="tkWhen">When it happened (optional)</label><input class="form-control" id="tkWhen" type="datetime-local"></div>
      </div>
      <div class="mt-3" id="tkPriorityWrap"><label class="form-label" for="tkNewPriority">How urgent</label>
        <select class="form-select" id="tkNewPriority"><option value="">Usual for this kind of ticket</option><option value="urgent">Urgent</option><option value="high">High</option><option value="normal">Normal</option><option value="low">Low</option></select></div>
    </div>
    <div class="modal-body text-center py-5" id="tkDone" hidden>
      <i class="bi bi-check-circle text-success fs-1" aria-hidden="true"></i>
      <p class="mb-1 mt-2">Your ticket number is</p>
      <p class="tk-number mb-2" id="tkDoneNo"></p>
      <p class="text-muted mb-0" id="tkDoneTo"></p>
    </div>
    <div class="modal-footer" id="tkFormFoot"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger" id="tkSubmit">Open ticket</button></div>
    <div class="modal-footer" id="tkDoneFoot" hidden><button type="button" class="btn btn-primary" id="tkDoneView">See the ticket</button></div>
  </form></div>
</div>
<?php asset_script($appBase, 'js/pages/incident_tickets.js'); ?>
