<?php
declare(strict_types=1);
/* Account Settings — no per-page sidebar */
$parentPageTitle  = 'Account Settings';
$parentActive     = 'account';
$parentPageScript = 'parents/account';
require __DIR__ . '/_head.php';
?>
<div class="container pp-container">
  <div class="row g-4">
    <div class="col-lg-7">
      <div class="pp-card mb-4">
        <div class="pp-card-header"><h1><i class="bi bi-person-circle me-2 text-success"></i>Signed in as</h1></div>
        <div class="pp-card-body">
          <dl class="row mb-0" id="ppAccountDetails">
            <dt class="col-sm-4">Name</dt><dd class="col-sm-8" id="ppAccName">—</dd>
            <dt class="col-sm-4">Email</dt><dd class="col-sm-8" id="ppAccEmail">—</dd>
            <dt class="col-sm-4">Phone</dt><dd class="col-sm-8" id="ppAccPhone">—</dd>
          </dl>
        </div>
      </div>

      <div class="pp-card mb-4">
        <div class="pp-card-header"><h2 class="h5 mb-0"><i class="bi bi-house-heart me-2 text-success"></i><span id="ppHhName">Your family</span></h2></div>
        <div class="pp-card-body">
          <p class="text-muted small mb-2">Everyone listed here signs in to this family account and sees all the children.</p>
          <h3 class="h6 mt-3">Parents and guardians</h3>
          <ul class="list-group mb-3" id="ppHhParents"><li class="list-group-item text-muted">Loading…</li></ul>
          <h3 class="h6">Children</h3>
          <ul class="list-group" id="ppHhLearners"><li class="list-group-item text-muted">Loading…</li></ul>
          <div class="alert alert-light border mt-3 mb-0 small">
            <i class="bi bi-shield-lock me-1 text-success"></i>
            Someone missing, or a child who should not be here? Tell the school office; for safeguarding, family details are changed by the school.
          </div>
        </div>
      </div>
    </div>

    <div class="col-lg-5">
      <div class="pp-card mb-4">
        <div class="pp-card-header"><h2 class="h5 mb-0"><i class="bi bi-telephone me-2 text-success"></i>Change a phone number</h2></div>
        <div class="pp-card-body">
          <p class="text-muted small">The phone number is how your family signs in. The school checks every change before it takes effect; you will get an SMS when it is decided.</p>
          <form id="ppPhoneForm" novalidate>
            <div class="mb-3">
              <label class="form-label" for="ppPhoneParent">Whose number?</label>
              <select class="form-select" id="ppPhoneParent" required></select>
            </div>
            <div class="mb-3">
              <label class="form-label" for="ppPhoneNew">New phone number</label>
              <input class="form-control" id="ppPhoneNew" type="tel" inputmode="tel" autocomplete="tel" placeholder="07XX XXX XXX" required>
            </div>
            <div class="mb-3">
              <label class="form-label" for="ppPhoneReason">Reason <span class="text-muted">(optional)</span></label>
              <input class="form-control" id="ppPhoneReason" type="text" maxlength="300" placeholder="e.g. lost my old line">
            </div>
            <div class="alert d-none" id="ppPhoneMsg" role="status"></div>
            <button class="btn btn-success rounded-pill" type="submit" id="ppPhoneSubmit"><i class="bi bi-send me-1"></i>Send to the school</button>
          </form>
          <h3 class="h6 mt-4">Your requests</h3>
          <ul class="list-group" id="ppPhoneRequests"><li class="list-group-item text-muted">None yet.</li></ul>
        </div>
      </div>

      <div class="pp-card">
        <div class="pp-card-header"><h2 class="h5 mb-0"><i class="bi bi-shield-check me-2 text-success"></i>Security</h2></div>
        <div class="pp-card-body">
          <p class="text-muted small">This portal uses a time-limited family session. Sign out on shared devices.</p>
          <button class="btn btn-outline-danger rounded-pill" type="button" id="btnLogoutInline"><i class="bi bi-box-arrow-right me-1"></i>Sign out securely</button>
        </div>
      </div>
    </div>
  </div>
</div>
<?php require __DIR__ . '/_foot.php'; ?>
