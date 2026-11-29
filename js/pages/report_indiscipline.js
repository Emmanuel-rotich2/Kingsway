/**
 * Report Indiscipline — /api/conduct/*. Any staff member reports a learner's
 * or a staff member's conduct; the Deputy Head (Discipline) handles it.
 */
(function () {
  'use strict';
  const call = (p, m = 'GET', b = null, q = {}) => window.API.apiCall(p, m, b, q, { checkPermission: false });
  const unwrap = (r) => (r && r.data !== undefined && (r.status || r.success !== undefined) ? r.data : r) || {};
  const esc = (v) => { const d = document.createElement('div'); d.textContent = String(v ?? ''); return d.innerHTML; };
  const notify = (m, t = 'info') => (window.showNotification ? window.showNotification(m, t === 'error' ? 'danger' : t) : window.API?.showNotification?.(m, t));
  const $ = (id) => document.getElementById(id);

  const Page = {
    reports: [], timer: null,
    async init() {
      if (!$('conductPage') || $('conductPage').dataset.ready) return;
      $('conductPage').dataset.ready = '1';
      if (window.AuthContext?.ready) await window.AuthContext.ready();
      $('cdDate').value = new Date().toISOString().slice(0, 10);
      $('cdDate').max = $('cdDate').value;
      this.bind();
      try {
        const m = unwrap(await call('/conduct/meta'));
        const opts = (o) => Object.entries(o || {}).map(([k, v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join('');
        $('cdType').innerHTML = '<option value="">Choose</option>' + opts(m.learner_types);
        $('cdCategory').innerHTML = '<option value="">Choose</option>' + opts(m.staff_categories);
        $('cdSeverity').innerHTML = opts(m.severities);
        $('cdSeverity').value = 'medium';
        $('cdStaff').innerHTML = '<option value="">Choose</option>' + (m.staff || []).map((s) => `<option value="${s.id}">${esc(s.label)}</option>`).join('');
        $('cdManageLink').hidden = !m.can?.read_all;
      } catch (e) { notify(e.message, 'error'); }
      this.load();
    },
    about() { return document.querySelector('input[name="cdAbout"]:checked')?.value || 'learner'; },
    bind() {
      document.querySelectorAll('input[name="cdAbout"]').forEach((r) => r.addEventListener('change', () => {
        const learner = this.about() === 'learner';
        $('cdLearnerBlock').hidden = !learner; $('cdStaffBlock').hidden = learner; $('cdLocationWrap').hidden = !learner;
      }));
      $('cdLearnerSearch').addEventListener('input', () => this.search());
      $('cdLearnerResults').addEventListener('click', (e) => {
        const b = e.target.closest('[data-learner]'); if (!b) return;
        $('cdLearnerId').value = b.dataset.learner; $('cdLearnerChosen').textContent = `Chosen: ${b.textContent}`; $('cdLearnerResults').innerHTML = '';
      });
      $('cdForm').addEventListener('submit', (e) => { e.preventDefault(); this.submit(); });
      $('cdCsv').addEventListener('click', () => this.csv());
      $('cdPrint').addEventListener('click', () => window.print());
    },
    search() {
      clearTimeout(this.timer);
      const q = $('cdLearnerSearch').value.trim();
      $('cdLearnerId').value = ''; $('cdLearnerChosen').textContent = '';
      if (q.length < 2) { $('cdLearnerResults').innerHTML = ''; return; }
      this.timer = setTimeout(async () => {
        try {
          const rows = unwrap(await call('/conduct/learners', 'GET', null, { q })).learners || [];
          $('cdLearnerResults').innerHTML = rows.length ? rows.map((r) => `<button type="button" class="list-group-item list-group-item-action py-1 small" data-learner="${r.id}">${esc(r.label)}</button>`).join('') : '<div class="small text-muted">No learner matches.</div>';
        } catch (e) { $('cdLearnerResults').innerHTML = `<div class="small text-danger">${esc(e.message)}</div>`; }
      }, 250);
    },
    async submit() {
      const about = this.about();
      const body = { about, incident_date: $('cdDate').value, severity: $('cdSeverity').value, description: $('cdDesc').value.trim(), action_taken: $('cdAction').value.trim() || null };
      if (about === 'learner') {
        Object.assign(body, { student_id: $('cdLearnerId').value, type: $('cdType').value, location: $('cdLocation').value.trim() || null });
        if (!body.student_id) return notify('Choose the learner.', 'error');
        if (!body.type) return notify('Choose what the learner did.', 'error');
      } else {
        Object.assign(body, { staff_id: $('cdStaff').value, category: $('cdCategory').value });
        if (!body.staff_id) return notify('Choose the staff member.', 'error');
        if (!body.category) return notify('Choose what happened.', 'error');
      }
      if (body.description.length < 10) return notify('Describe what happened (at least a sentence).', 'error');
      $('cdSubmit').disabled = true;
      try {
        const d = unwrap(await call('/conduct/report', 'POST', body));
        $('cdDone').hidden = false;
        $('cdDone').innerHTML = `Case <strong>${esc(d.case_no)}</strong> about ${esc(d.subject)} has gone to the Deputy Head (Discipline). Quote this number if you follow it up.`;
        $('cdForm').reset(); $('cdLearnerId').value = ''; $('cdLearnerChosen').textContent = '';
        $('cdDate').value = new Date().toISOString().slice(0, 10); $('cdSeverity').value = 'medium';
        $('cdLearnerBlock').hidden = false; $('cdStaffBlock').hidden = true; $('cdLocationWrap').hidden = false;
        this.load();
      } catch (e) { notify(e.message, 'error'); } finally { $('cdSubmit').disabled = false; }
    },
    async load() {
      try {
        this.reports = unwrap(await call('/conduct/my-reports')).reports || [];
        $('cdBody').innerHTML = this.reports.length ? this.reports.map((r) => `<tr>
            <td class="text-nowrap">${esc(r.case_no)}</td><td>${esc(r.subject)}<div class="small text-muted">${r.about === 'staff' ? 'Staff member' : 'Learner'}</div></td>
            <td>${esc(r.what)}</td><td class="text-nowrap">${esc(r.incident_date)}</td>
            <td><span class="badge bg-${r.closed ? 'success' : 'warning text-dark'}">${esc(r.status)}</span></td></tr>`).join('')
          : '<tr><td colspan="5" class="text-center text-muted py-4">You have not reported any case.</td></tr>';
      } catch (e) { $('cdBody').innerHTML = `<tr><td colspan="5" class="text-danger text-center py-4">${esc(e.message)}</td></tr>`; }
    },
    async csv() {
      const cell = (v) => { const s = String(v ?? ''); return /[",\r\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };
      const csv = [['Case', 'About', 'Kind', 'What', 'Date', 'Status'], ...this.reports.map((r) => [r.case_no, r.subject, r.about, r.what, r.incident_date, r.status])].map((r) => r.map(cell).join(',')).join('\r\n');
      try { await window.KingswayFileLifecycle.exportText('﻿' + csv, 'my_discipline_reports.csv', 'text/csv;charset=utf-8'); } catch (e) { notify(e.message || 'Export failed', 'error'); }
    },
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => Page.init()); else Page.init();
})();
