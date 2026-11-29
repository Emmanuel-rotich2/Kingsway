<?php
/**
 * Chaplain's desk — the day's scripture first, then the themes, the ministry
 * schedule (verses, prayers, encouragement shared or scheduled) and pastoral
 * care at a glance. Data: /api/ministry/*, /api/counseling/summary,
 * /api/chaplaincy/dashboard-summary.
 */
$base = htmlspecialchars($appBase, ENT_QUOTES, 'UTF-8');
?>
<style>
  #chaplainDesk { --cd-green: #0f3d2e; --cd-green-2: #175a43; --cd-gold: #e8b923; --cd-line: #e3e8ed; --cd-muted: #66727f; --cd-ink: #16212c; color: var(--cd-ink); }
  #chaplainDesk .cd-greeting h1 { font-size: 1.5rem; font-weight: 700; margin: 0; }
  #chaplainDesk .cd-greeting p { color: var(--cd-muted); margin: .1rem 0 0; }
  #chaplainDesk .cd-hero { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr); border-radius: .75rem; overflow: hidden; background: var(--cd-green); color: #fff; }
  #chaplainDesk .cd-verse { padding: 2rem 2.25rem; }
  #chaplainDesk .cd-kicker { font-size: .85rem; color: #cfe3d8; margin-bottom: .75rem; display: flex; gap: .5rem; align-items: center; }
  #chaplainDesk .cd-verse blockquote { font-family: Georgia, "Iowan Old Style", "Palatino Linotype", serif; font-size: clamp(1.25rem, 2.1vw, 1.75rem); line-height: 1.45; margin: 0 0 1rem; max-width: 38ch; }
  #chaplainDesk .cd-ref { color: var(--cd-gold); font-weight: 600; letter-spacing: .01em; }
  #chaplainDesk .cd-prayer { background: var(--cd-green-2); padding: 2rem 1.75rem; display: flex; flex-direction: column; }
  #chaplainDesk .cd-prayer p { font-family: Georgia, "Iowan Old Style", serif; line-height: 1.6; margin: 0 0 1rem; flex: 1; }
  #chaplainDesk .cd-hero .btn-light { color: var(--cd-green); }
  #chaplainDesk .cd-hero .cd-empty { color: #cfe3d8; }
  #chaplainDesk .cd-themes { display: grid; grid-template-columns: 1fr 1fr; border: 1px solid var(--cd-line); border-radius: .75rem; background: #fff; }
  #chaplainDesk .cd-theme { padding: 1rem 1.25rem; }
  #chaplainDesk .cd-theme + .cd-theme { border-inline-start: 1px solid var(--cd-line); }
  #chaplainDesk .cd-theme small { color: var(--cd-muted); }
  #chaplainDesk .cd-theme h2 { font-family: Georgia, "Iowan Old Style", serif; font-size: 1.2rem; margin: .2rem 0 .25rem; }
  #chaplainDesk .cd-panel { background: #fff; border: 1px solid var(--cd-line); border-radius: .75rem; padding: 1.1rem 1.25rem; height: 100%; }
  #chaplainDesk .cd-panel > h2 { font-size: 1rem; font-weight: 600; margin: 0 0 .8rem; display: flex; align-items: center; gap: .5rem; }
  #chaplainDesk .cd-panel > h2 a { margin-inline-start: auto; font-size: .85rem; font-weight: 500; }
  #chaplainDesk .cd-sched li { display: grid; grid-template-columns: 6.5rem 1fr auto; gap: .75rem; padding: .6rem 0; border-bottom: 1px solid var(--cd-line); align-items: start; }
  #chaplainDesk .cd-sched li:last-child { border-bottom: 0; }
  #chaplainDesk .cd-sched .cd-day { font-size: .82rem; color: var(--cd-muted); font-variant-numeric: tabular-nums; }
  #chaplainDesk .cd-sched .cd-text { font-size: .9rem; }
  #chaplainDesk .cd-sched .cd-text span { display: block; color: var(--cd-muted); font-size: .8rem; }
  #chaplainDesk dl.cd-care { display: grid; grid-template-columns: 1fr auto; margin: 0; }
  #chaplainDesk dl.cd-care dt, #chaplainDesk dl.cd-care dd { padding: .5rem 0; border-bottom: 1px solid var(--cd-line); margin: 0; }
  #chaplainDesk dl.cd-care dt { font-weight: 400; }
  #chaplainDesk dl.cd-care dd { text-align: end; font-weight: 700; font-variant-numeric: tabular-nums; }
  #chaplainDesk dl.cd-care .cd-alert { color: #b42d33; }
  #chaplainDesk dl.cd-care dt a { color: inherit; }
  #chaplainDesk .cd-care-head { font-size: .8rem; color: var(--cd-muted); margin: .9rem 0 0; }
  @media (max-width: 991px) { #chaplainDesk .cd-hero, #chaplainDesk .cd-themes { grid-template-columns: 1fr; } #chaplainDesk .cd-theme + .cd-theme { border-inline-start: 0; border-top: 1px solid var(--cd-line); } }
  @media print { #chaplainDesk .btn, #chaplainDesk .cd-actions { display: none !important; } #chaplainDesk .cd-hero { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
</style>

<div class="container-fluid py-4" id="chaplainDesk">
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
    <div class="cd-greeting"><h1 id="cdGreeting">Good day, Chaplain</h1><p id="cdDate"></p></div>
    <div class="cd-actions d-flex gap-2">
      <button class="btn btn-success" type="button" data-compose="verse"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Share something</button>
    </div>
  </div>

  <section class="cd-hero mb-3" aria-label="Today">
    <div class="cd-verse">
      <div class="cd-kicker"><i class="bi bi-book" aria-hidden="true"></i><span id="cdVerseKicker">Verse of the day</span></div>
      <div id="cdVerse"><p class="cd-empty">Loading…</p></div>
    </div>
    <div class="cd-prayer">
      <div class="cd-kicker"><i class="bi bi-heart" aria-hidden="true"></i><span id="cdPrayerKicker">Prayer of the day</span></div>
      <div id="cdPrayer" class="d-flex flex-column flex-grow-1"></div>
    </div>
  </section>

  <section class="cd-themes mb-3" aria-label="Themes">
    <div class="cd-theme" id="cdThemeYear"></div>
    <div class="cd-theme" id="cdThemeTerm"></div>
  </section>

  <div class="row g-3 mb-3">
    <div class="col-xl-8">
      <section class="cd-panel">
        <h2><i class="bi bi-calendar-heart" aria-hidden="true"></i>Ministry schedule<span class="ms-auto d-flex gap-2">
          <button class="btn btn-sm btn-outline-success" type="button" data-compose="verse">Verse</button>
          <button class="btn btn-sm btn-outline-success" type="button" data-compose="prayer">Prayer</button>
          <button class="btn btn-sm btn-outline-success" type="button" data-compose="encouragement">Encouragement</button></span></h2>
        <ul class="list-unstyled cd-sched mb-0" id="cdSchedule"><li>Loading…</li></ul>
      </section>
    </div>
    <div class="col-xl-4">
      <section class="cd-panel">
        <h2><i class="bi bi-people" aria-hidden="true"></i>Pastoral care</h2>
        <dl class="cd-care" id="cdCare"></dl>
        <p class="cd-care-head">This week in chapel</p>
        <dl class="cd-care" id="cdChapel"></dl>
      </section>
    </div>
  </div>

  <section class="cd-panel">
    <h2><i class="bi bi-person-heart" aria-hidden="true"></i>Active counselling cases<a href="<?= $base ?>/home.php?route=counseling_cases">All cases</a></h2>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th scope="col">Case</th><th scope="col">Person</th><th scope="col">Type</th><th scope="col">Priority</th><th scope="col">Status</th></tr></thead>
      <tbody id="cdCases"><tr><td colspan="5" class="text-muted text-center py-3">Loading…</td></tr></tbody></table></div>
  </section>
</div>

<div class="modal fade" id="cdComposeModal" tabindex="-1" aria-labelledby="cdComposeTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg"><form class="modal-content" id="cdComposeForm" novalidate>
    <div class="modal-header"><h2 class="modal-title h5" id="cdComposeTitle">Share something</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <input type="hidden" id="cdId">
      <fieldset class="mb-3"><legend class="form-label">What are you sharing?</legend>
        <div class="btn-group flex-wrap" role="group" id="cdKinds">
          <input type="radio" class="btn-check" name="cdKind" id="cdKindVerse" value="verse"><label class="btn btn-outline-success btn-sm" for="cdKindVerse">Verse of the day</label>
          <input type="radio" class="btn-check" name="cdKind" id="cdKindPrayer" value="prayer"><label class="btn btn-outline-success btn-sm" for="cdKindPrayer">Prayer of the day</label>
          <input type="radio" class="btn-check" name="cdKind" id="cdKindEnc" value="encouragement"><label class="btn btn-outline-success btn-sm" for="cdKindEnc">Encouragement</label>
          <input type="radio" class="btn-check" name="cdKind" id="cdKindTerm" value="theme_term"><label class="btn btn-outline-success btn-sm" for="cdKindTerm">Theme of the term</label>
          <input type="radio" class="btn-check" name="cdKind" id="cdKindYear" value="theme_year"><label class="btn btn-outline-success btn-sm" for="cdKindYear">Theme of the year</label>
        </div></fieldset>
      <div class="mb-3" id="cdTitleWrap"><label class="form-label" for="cdTitle">Title</label><input class="form-control" id="cdTitle" maxlength="180"></div>
      <div class="mb-3"><label class="form-label" for="cdBody" id="cdBodyLabel">Verse</label><textarea class="form-control" id="cdBody" rows="4" required></textarea></div>
      <div class="row g-2 mb-3" id="cdRefWrap">
        <div class="col-md-8"><label class="form-label" for="cdRef">Scripture reference</label><input class="form-control" id="cdRef" placeholder="For example: Philippians 4:13"></div>
        <div class="col-md-4"><label class="form-label" for="cdVersion">Version</label><input class="form-control" id="cdVersion" list="cdVersions" placeholder="KJV"><datalist id="cdVersions"><option value="KJV"><option value="NKJV"><option value="NIV"><option value="ESV"><option value="GNT"></datalist></div>
      </div>
      <div class="row g-2">
        <div class="col-md-6" id="cdDateWrap"><label class="form-label" for="cdShareDate">The day it is for</label><input class="form-control" type="date" id="cdShareDate"></div>
        <div class="col-md-6" id="cdTermWrap" hidden><label class="form-label" for="cdTermSel">Term</label><select class="form-select" id="cdTermSel"></select></div>
        <div class="col-md-6" id="cdYearWrap" hidden><label class="form-label" for="cdYearSel">Year</label><select class="form-select" id="cdYearSel"></select></div>
        <div class="col-md-6"><label class="form-label" for="cdAudience">Share with</label><select class="form-select" id="cdAudience"><option value="everyone">Staff and parents</option><option value="staff">Staff only</option><option value="parents">Parents only</option></select></div>
      </div>
      <p class="small text-muted mt-3 mb-0" id="cdHelp">Share now to notify everyone at once, or schedule it: it goes out at 6 in the morning on its day.</p>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-outline-secondary" data-act="draft">Save draft</button>
      <button type="button" class="btn btn-outline-success" data-act="schedule" id="cdScheduleBtn">Schedule</button>
      <button type="button" class="btn btn-success" data-act="share">Share now</button>
    </div>
  </form></div>
</div>
<?php asset_script($appBase, 'js/dashboards/school_counselor_chaplain_dashboard.js'); ?>
