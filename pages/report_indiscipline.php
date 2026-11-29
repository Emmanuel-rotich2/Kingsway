<?php
/**
 * Report Indiscipline — any staff member reports a case about a learner or a
 * staff member. It goes to the Deputy Head (Discipline); the reporter gets a
 * case number and follows the status here. Data: /api/conduct/*.
 */
?>
<div class="container-fluid py-4" id="conductPage">
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
    <div>
      <h3 class="mb-1"><i class="bi bi-flag me-2" aria-hidden="true"></i>Report Indiscipline</h3>
      <p class="text-muted mb-0">Report a learner's or a staff member's conduct. The Deputy Head (Discipline) handles it; you can follow the status below.</p>
    </div>
    <a class="btn btn-outline-secondary" id="cdManageLink" href="home.php?route=discipline_cases" hidden>Open the discipline cases</a>
  </div>

  <div class="row g-4">
    <div class="col-xl-5">
      <form class="card border-0 shadow-sm" id="cdForm" novalidate>
        <div class="card-body">
          <fieldset class="mb-3"><legend class="form-label fw-semibold">Who is it about?</legend>
            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="cdAbout" id="cdAboutLearner" value="learner" checked><label class="form-check-label" for="cdAboutLearner">A learner</label></div>
            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="cdAbout" id="cdAboutStaff" value="staff"><label class="form-check-label" for="cdAboutStaff">A staff member</label></div>
          </fieldset>

          <div id="cdLearnerBlock">
            <div class="mb-3"><label class="form-label" for="cdLearnerSearch">Learner</label>
              <input class="form-control" type="search" id="cdLearnerSearch" autocomplete="off" placeholder="Type a name or admission number" aria-describedby="cdLearnerChosen">
              <input type="hidden" id="cdLearnerId"><div class="list-group mt-1" id="cdLearnerResults"></div><div class="form-text" id="cdLearnerChosen"></div></div>
            <div class="mb-3"><label class="form-label" for="cdType">What did the learner do?</label><select class="form-select" id="cdType"></select></div>
          </div>
          <div id="cdStaffBlock" hidden>
            <div class="mb-3"><label class="form-label" for="cdStaff">Staff member</label><select class="form-select" id="cdStaff"></select></div>
            <div class="mb-3"><label class="form-label" for="cdCategory">What happened?</label><select class="form-select" id="cdCategory"></select></div>
          </div>

          <div class="row g-2">
            <div class="col-sm-6"><label class="form-label" for="cdDate">Date</label><input class="form-control" type="date" id="cdDate" required></div>
            <div class="col-sm-6"><label class="form-label" for="cdSeverity">How serious</label><select class="form-select" id="cdSeverity"></select></div>
          </div>
          <div class="mt-3" id="cdLocationWrap"><label class="form-label" for="cdLocation">Where (optional)</label><input class="form-control" id="cdLocation" maxlength="150"></div>
          <div class="mt-3"><label class="form-label" for="cdDesc">What happened</label><textarea class="form-control" id="cdDesc" rows="4" required placeholder="Describe what you saw or were told, who was there and when"></textarea></div>
          <div class="mt-3"><label class="form-label" for="cdAction">What you already did (optional)</label><input class="form-control" id="cdAction" placeholder="For example: separated the learners, informed the class teacher"></div>
        </div>
        <div class="card-footer bg-white d-flex justify-content-end"><button class="btn btn-danger" type="submit" id="cdSubmit">Send to the Deputy Head (Discipline)</button></div>
      </form>
      <div class="alert alert-success mt-3" id="cdDone" role="status" hidden></div>
    </div>

    <div class="col-xl-7">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
          <h2 class="h6 mb-0">Cases I reported</h2>
          <div class="d-flex gap-2"><button class="btn btn-sm btn-outline-secondary" type="button" id="cdCsv"><i class="bi bi-download me-1" aria-hidden="true"></i>CSV</button><button class="btn btn-sm btn-outline-secondary" type="button" id="cdPrint"><i class="bi bi-printer me-1" aria-hidden="true"></i>Print</button></div>
        </div>
        <div class="table-responsive"><table class="table align-middle mb-0"><thead class="table-light"><tr><th scope="col">Case</th><th scope="col">About</th><th scope="col">What</th><th scope="col">Date</th><th scope="col">Status</th></tr></thead>
          <tbody id="cdBody"><tr><td colspan="5" class="text-center text-muted py-4">Loading…</td></tr></tbody></table></div>
      </div>
    </div>
  </div>
</div>
<?php asset_script($appBase, 'js/pages/report_indiscipline.js'); ?>
