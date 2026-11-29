<?php
/**
 * Activities & Participants (Talent Development).
 * The school's activities by category (sports, games, competitions, clubs,
 * music, drama ...), extra-curricular or core-curricular, and the learners
 * taking part in each: register, withdraw, export and print.
 */
?>

<div class="container-fluid px-4 py-4" id="activityParticipantsPage">

  <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
    <div>
      <h4 class="fw-bold mb-0"><i class="bi bi-trophy text-success me-2"></i>Activities &amp; Participants</h4>
      <p class="text-muted small mb-0 mt-1">Every school activity by category, and the learners taking part in each.</p>
    </div>
    <div class="d-flex gap-2 d-print-none">
      <a class="btn btn-sm btn-outline-success" href="?route=manage_activities"><i class="bi bi-gear me-1"></i>Manage activities</a>
      <a class="btn btn-sm btn-success" href="?route=create_activity" data-year-write><i class="bi bi-plus-lg me-1"></i>New activity</a>
    </div>
  </div>

  <!-- Filters: the list follows them as they change (no load button). -->
  <div class="d-flex flex-wrap gap-2 mb-3 d-print-none">
    <div class="btn-group btn-group-sm" role="group" aria-label="Curricular type" id="apCurricular">
      <button type="button" class="btn btn-outline-secondary active" data-curricular="">All</button>
      <button type="button" class="btn btn-outline-secondary" data-curricular="extra">Extra-curricular</button>
      <button type="button" class="btn btn-outline-secondary" data-curricular="core">Core-curricular</button>
    </div>
    <select class="form-select form-select-sm" id="apCategory" style="max-width: 240px;" aria-label="Category">
      <option value="">All categories</option>
    </select>
    <select class="form-select form-select-sm" id="apActivityStatus" style="max-width: 180px;" aria-label="Activity status">
      <option value="">All statuses</option>
      <option value="planned">Planned</option>
      <option value="ongoing">Ongoing</option>
      <option value="completed">Completed</option>
      <option value="cancelled">Cancelled</option>
    </select>
    <input type="search" class="form-control form-control-sm" id="apSearch" style="max-width: 220px;" placeholder="Search activities" aria-label="Search activities">
  </div>

  <div class="row g-3">
    <!-- Activities, grouped by category -->
    <div class="col-lg-5 d-print-none">
      <div class="bg-white border rounded-3">
        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
          <span class="fw-semibold small">Activities</span>
          <span class="badge bg-light text-dark border" id="apActivityCount">0</span>
        </div>
        <div id="apActivities" class="list-group list-group-flush" style="max-height: 70vh; overflow-y: auto;">
          <div class="text-center text-muted small py-4"><div class="spinner-border spinner-border-sm me-2"></div>Loading activities…</div>
        </div>
      </div>
    </div>

    <!-- Selected activity and its participants -->
    <div class="col-lg-7">
      <div class="bg-white border rounded-3 p-3" id="apDetail">
        <div class="text-muted small py-4 text-center">Choose an activity to see its participants.</div>
      </div>
    </div>
  </div>
</div>

<?php asset_script($appBase, 'js/pages/activity_participants.js'); ?>
