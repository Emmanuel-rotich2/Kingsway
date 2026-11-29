/**
 * Chaplain's desk: today's scripture and prayer, the themes, the ministry
 * schedule with a composer, pastoral care figures and active counselling
 * cases. Writes go to /api/ministry/save (the server checks the role).
 */
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const esc = (v) => { const d = document.createElement('div'); d.textContent = String(v ?? ''); return d.innerHTML; };
  const unwrap = (r) => { let v = r; for (let i = 0; i < 3 && v && typeof v === 'object' && !Array.isArray(v) && 'data' in v; i += 1) v = v.data; return v || {}; };
  const call = (p, m = 'GET', b = null, q = {}) => window.API.apiCall(p, m, b, q, { checkPermission: false });
  const notify = (m, t = 'info') => (window.showNotification ? window.showNotification(m, t === 'error' ? 'danger' : t) : window.API?.showNotification?.(m, t));
  const day = (d) => { if (!d) return ''; const x = new Date(`${String(d).slice(0, 10)}T00:00:00`); return isNaN(x) ? esc(d) : x.toLocaleDateString('en-KE', { weekday: 'short', day: 'numeric', month: 'short' }); };
  const KIND = { verse: 'Verse', prayer: 'Prayer', encouragement: 'Encouragement', theme_term: 'Term theme', theme_year: 'Year theme' };
  const STATUS = { draft: ['Draft', 'secondary'], scheduled: ['Scheduled', 'warning text-dark'], shared: ['Shared', 'success'], archived: ['Withdrawn', 'light text-dark border'] };

  const Desk = {
    list: null, today: null,

    async init() {
      const root = $('chaplainDesk');
      if (!root || root.dataset.ready) return;
      root.dataset.ready = '1';
      if (window.AuthContext?.ready) await window.AuthContext.ready();
      const now = new Date();
      const h = now.getHours();
      const name = window.AuthContext?.getUser?.()?.first_name || '';
      $('cdGreeting').textContent = `${h < 12 ? 'Good morning' : h < 17 ? 'Good afternoon' : 'Good evening'}${name ? `, ${name}` : ''}`;
      $('cdDate').textContent = now.toLocaleDateString('en-KE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
      root.addEventListener('click', (e) => this.onClick(e));
      document.querySelectorAll('input[name="cdKind"]').forEach((r) => r.addEventListener('change', () => this.onKind()));
      $('cdComposeModal').addEventListener('click', (e) => { const b = e.target.closest('[data-act]'); if (b) this.save(b.dataset.act); });
      await Promise.all([this.loadMinistry(), this.loadCare()]);
    },

    async loadMinistry() {
      try {
        const [t, l] = await Promise.all([call('/ministry/today'), call('/ministry/messages')]);
        this.today = unwrap(t); this.list = unwrap(l);
        this.renderToday(); this.renderThemes(); this.renderSchedule();
      } catch (e) {
        $('cdVerse').innerHTML = `<p class="cd-empty">${esc(e.message || 'Could not load the ministry messages.')}</p>`;
      }
    },

    renderToday() {
      const v = this.today.verse; const p = this.today.prayer;
      $('cdVerseKicker').textContent = v && !v.is_today ? `Latest verse (${day(v.share_date)})` : 'Verse of the day';
      $('cdVerse').innerHTML = v
        ? `<blockquote>${esc(v.body)}</blockquote><div class="cd-ref">${esc(v.scripture_ref || '')}${v.bible_version ? ` (${esc(v.bible_version)})` : ''}</div>`
        : '<p class="cd-empty mb-3">No verse shared today yet.</p><button class="btn btn-light btn-sm" type="button" data-compose="verse">Share today\'s verse</button>';
      $('cdPrayerKicker').textContent = p && !p.is_today ? `Latest prayer (${day(p.share_date)})` : 'Prayer of the day';
      $('cdPrayer').innerHTML = p
        ? `<p>${esc(p.body)}</p>`
        : '<p class="cd-empty">No prayer shared today yet.</p><div><button class="btn btn-light btn-sm" type="button" data-compose="prayer">Share a prayer</button></div>';
    },

    renderThemes() {
      const block = (t, label, kind) => (t
        ? `<small>${label}</small><h2>${esc(t.title || t.body)}</h2>${t.title ? `<div class="small">${esc(t.body)}</div>` : ''}${t.scripture_ref ? `<div class="small text-success fw-semibold mt-1">${esc(t.scripture_ref)}</div>` : ''}`
        : `<small>${label}</small><h2 class="text-muted">Not set</h2><button class="btn btn-sm btn-outline-success" type="button" data-compose="${kind}">Set the ${label.toLowerCase()}</button>`);
      $('cdThemeYear').innerHTML = block(this.today.theme_year, 'Theme of the year', 'theme_year');
      $('cdThemeTerm').innerHTML = block(this.today.theme_term, 'Theme of the term', 'theme_term');
    },

    renderSchedule() {
      const rows = (this.list.messages || []).slice(0, 12);
      $('cdSchedule').innerHTML = rows.length ? rows.map((m) => {
        const [label, tone] = STATUS[m.status] || [m.status, 'secondary'];
        const when = m.share_date ? day(m.share_date) : esc(m.period_label || '');
        const audience = { everyone: 'Staff and parents', staff: 'Staff', parents: 'Parents' }[m.audience];
        return `<li><div class="cd-day">${when}</div>
          <div class="cd-text"><strong>${esc(KIND[m.kind] || m.kind)}</strong>${m.scripture_ref ? ` · ${esc(m.scripture_ref)}` : ''}${m.title ? ` · ${esc(m.title)}` : ''}<span>${esc(m.body.length > 140 ? `${m.body.slice(0, 140)}…` : m.body)}</span><span>${esc(audience)}${m.status === 'shared' ? `, ${Number(m.recipients || 0)} notified` : ''}</span></div>
          <div class="text-end"><span class="badge bg-${tone}">${label}</span><div class="mt-1 d-flex gap-1 justify-content-end">
            ${m.status !== 'shared' && m.status !== 'archived' ? `<button class="btn btn-sm btn-link p-0" type="button" data-edit="${m.id}">Edit</button> <button class="btn btn-sm btn-link p-0" type="button" data-share="${m.id}">Share now</button>` : ''}
            ${m.status !== 'archived' ? `<button class="btn btn-sm btn-link p-0 text-danger" type="button" data-archive="${m.id}">Withdraw</button>` : ''}</div></div></li>`;
      }).join('') : '<li class="d-block text-muted">Nothing shared or scheduled yet. Start with today\'s verse.</li>';
    },

    async loadCare() {
      const [c, s] = await Promise.allSettled([window.API.counseling.getSummary({}), window.API.chaplaincy.getDashboardSummary()]);
      const care = c.status === 'fulfilled' ? unwrap(c.value) : {};
      const chap = s.status === 'fulfilled' ? unwrap(s.value) : {};
      const cards = care.cards || care;
      const base = window.APP_BASE || '';
      const row = (label, value, route, alert) => `<dt>${route ? `<a href="${esc(base)}/home.php?route=${route}">${esc(label)}</a>` : esc(label)}</dt><dd class="${alert && Number(value) > 0 ? 'cd-alert' : ''}">${Number(value || 0).toLocaleString()}</dd>`;
      $('cdCare').innerHTML = row('Open counselling cases', cards.open_cases ?? care.active, 'counseling_cases')
        + row('Urgent cases', cards.urgent_cases ?? care.urgent_cases, 'counseling_cases', true)
        + row('Follow-ups due', cards.follow_ups_due ?? care.follow_ups_due, 'counseling_records', true)
        + row('Pastoral follow-ups overdue', chap.pastoral_followups_overdue, 'chaplaincy_pastoral', true)
        + row('Open pastoral visits', chap.open_pastoral_visits, 'chaplaincy_pastoral');
      $('cdChapel').innerHTML = row('Sabbath services', chap.sabbath_services_this_week, 'chaplaincy_programs')
        + row('Programme sessions', chap.program_sessions_this_week, 'chaplaincy_programs')
        + row('Active groups', chap.active_groups, 'chaplaincy_department')
        + row('Baptised learners', chap.baptized_learners, null);
      const cases = Array.isArray(care.active_cases) ? care.active_cases.slice(0, 8) : [];
      const tone = { low: 'secondary', medium: 'info', high: 'warning text-dark', urgent: 'danger' };
      $('cdCases').innerHTML = cases.length ? cases.map((r) => `<tr><td>${esc(r.case_code)}</td><td>${esc(r.counselee_name)}</td><td>${esc(r.case_type)}</td><td><span class="badge bg-${tone[r.priority] || 'secondary'}">${esc(r.priority)}</span></td><td>${esc(String(r.status || '').replace(/_/g, ' '))}</td></tr>`).join('')
        : '<tr><td colspan="5" class="text-muted text-center py-3">No active counselling cases.</td></tr>';
    },

    onClick(e) {
      const c = e.target.closest('[data-compose]'); if (c) return this.compose(c.dataset.compose);
      const ed = e.target.closest('[data-edit]'); if (ed) return this.compose(null, (this.list.messages || []).find((m) => String(m.id) === ed.dataset.edit));
      const sh = e.target.closest('[data-share]'); if (sh) return this.act(`/ministry/${sh.dataset.share}/share`, 'Shared. Everyone has been notified.');
      const ar = e.target.closest('[data-archive]'); if (ar) return this.archive(ar.dataset.archive);
    },

    compose(kind, msg = null) {
      $('cdComposeForm').reset();
      $('cdId').value = msg?.id || '';
      const k = msg?.kind || kind || 'verse';
      document.querySelector(`input[name="cdKind"][value="${k}"]`).checked = true;
      const terms = this.list?.terms || []; const years = this.list?.years || [];
      $('cdTermSel').innerHTML = terms.map((t) => `<option value="${t.id}" ${t.id === (msg?.academic_year_term_id ? Number(msg.academic_year_term_id) : this.list.current_term_id) ? 'selected' : ''}>${esc(t.name)}</option>`).join('');
      $('cdYearSel').innerHTML = years.map((y) => `<option value="${y.id}" ${y.id === (msg?.academic_year_id ? Number(msg.academic_year_id) : this.list.current_year_id) ? 'selected' : ''}>${esc(y.name)}</option>`).join('');
      const today = new Date(); const iso = new Date(today.getTime() - today.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
      $('cdShareDate').min = iso;
      $('cdShareDate').value = msg?.share_date || iso;
      if (msg) { $('cdTitle').value = msg.title || ''; $('cdBody').value = msg.body || ''; $('cdRef').value = msg.scripture_ref || ''; $('cdVersion').value = msg.bible_version || ''; $('cdAudience').value = msg.audience; }
      this.onKind();
      bootstrap.Modal.getOrCreateInstance($('cdComposeModal')).show();
    },

    kind() { return document.querySelector('input[name="cdKind"]:checked')?.value || 'verse'; },

    onKind() {
      const k = this.kind();
      const theme = k.startsWith('theme');
      $('cdBodyLabel').textContent = { verse: 'Verse', prayer: 'Prayer', encouragement: 'Message', theme_term: 'What the theme means', theme_year: 'What the theme means' }[k];
      $('cdTitleWrap').hidden = k === 'verse' || k === 'prayer';
      $('cdRefWrap').hidden = k === 'prayer';
      $('cdDateWrap').hidden = theme;
      $('cdTermWrap').hidden = k !== 'theme_term';
      $('cdYearWrap').hidden = k !== 'theme_year';
      $('cdScheduleBtn').hidden = theme;
      $('cdHelp').textContent = theme ? 'The theme shows on the desk and the parent portal for the whole period. Share it to notify everyone.'
        : 'Share now to notify everyone at once, or schedule it: it goes out at 6 in the morning on its day.';
    },

    async save(action) {
      const k = this.kind();
      const body = { id: $('cdId').value || null, kind: k, title: $('cdTitle').value.trim(), body: $('cdBody').value.trim(), scripture_ref: $('cdRef').value.trim(),
        bible_version: $('cdVersion').value.trim(), share_date: $('cdShareDate').value, audience: $('cdAudience').value,
        academic_year_term_id: $('cdTermSel').value, academic_year_id: $('cdYearSel').value, action };
      try {
        const r = unwrap(await call('/ministry/save', 'POST', body));
        bootstrap.Modal.getOrCreateInstance($('cdComposeModal')).hide();
        notify(r.status === 'shared' ? `Shared with ${Number(r.recipients || 0)} people.` : r.status === 'scheduled' ? `Scheduled for ${day(r.share_date)}.` : 'Saved as a draft.', 'success');
        await this.loadMinistry();
      } catch (e) { notify(e.message, 'error'); }
    },

    async act(path, done) {
      try { await call(path, 'POST', {}); notify(done, 'success'); await this.loadMinistry(); } catch (e) { notify(e.message, 'error'); }
    },

    async archive(id) {
      const ok = window.confirmAction ? await window.confirmAction('Withdraw message', 'Withdraw this message? It will no longer show to staff and parents.', { confirmText: 'Withdraw', danger: true }) : true;
      if (ok) this.act(`/ministry/${id}/archive`, 'Withdrawn.');
    },
  };

  window.ChaplainDashboardController = Desk;
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => Desk.init());
  else Desk.init();
})();
