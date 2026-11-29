/**
 * Bursar (Accountant) dashboard — one call to /api/finance/bursar-dashboard
 * for the chosen year and term. Changing either reloads at once.
 */
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const esc = (v) => { const d = document.createElement('div'); d.textContent = String(v ?? ''); return d.innerHTML; };
  const ksh = (n) => `Ksh ${Number(n || 0).toLocaleString('en-KE', { maximumFractionDigits: 0 })}`;
  const num = (n) => Number(n || 0).toLocaleString('en-KE', { maximumFractionDigits: 0 });
  const pct = (part, whole) => (whole > 0 ? `${Math.round((part * 100) / whole)}%` : '0%');
  const day = (d) => { const x = new Date(String(d).replace(' ', 'T')); return isNaN(x) ? esc(d) : x.toLocaleDateString('en-KE', { day: 'numeric', month: 'short', year: 'numeric' }); };
  const unwrap = (r) => { let v = r; for (let i = 0; i < 3 && v && typeof v === 'object' && !Array.isArray(v) && 'data' in v; i += 1) v = v.data; return v || {}; };
  const AGE_COLOURS = ['#33b99a', '#0d8a8a', '#3a8ee6', '#0f2d52'];
  const METHOD_COLOURS = ['#33b99a', '#0d8a8a', '#3a8ee6', '#1f6fd1', '#0f2d52'];

  const Dash = {
    data: null, charts: {}, base: window.APP_BASE || '',

    async init() {
      const root = $('accountantDashboard');
      if (!root || root.dataset.ready) return;
      root.dataset.ready = '1';
      if (window.AuthContext?.ready) await window.AuthContext.ready();
      $('bdYear').addEventListener('change', () => this.load({ academic_year_id: $('bdYear').value }));
      $('bdTerm').addEventListener('change', () => this.load({ academic_year_id: $('bdYear').value, term_id: $('bdTerm').value }));
      $('bdCsv').addEventListener('click', () => this.csv());
      $('bdPrint').addEventListener('click', () => window.print());
      this.load({});
    },

    async load(params) {
      Object.keys(params).forEach((k) => { if (!params[k]) delete params[k]; });
      $('bdError').hidden = true;
      try {
        this.data = unwrap(await window.API.apiCall('/finance/bursar-dashboard', 'GET', null, params, { checkPermission: false }));
        this.render();
      } catch (e) {
        $('bdError').hidden = false;
        $('bdError').textContent = e.message || 'The dashboard could not be loaded.';
      }
    },

    render() {
      const d = this.data;
      $('bdYear').innerHTML = (d.years || []).map((y) => `<option value="${y.id}" ${d.year && y.id === d.year.id ? 'selected' : ''}>Academic year ${esc(y.code)}</option>`).join('');
      $('bdTerm').innerHTML = (d.terms || []).map((t) => `<option value="${t.id}" ${d.term && t.id === d.term.id ? 'selected' : ''}>${esc(t.name)}</option>`).join('') || '<option value="">No terms</option>';
      $('bdTermLabel').textContent = d.term ? `for ${d.term.name}` : '';
      const k = d.kpis || {};
      $('bdBilled').textContent = ksh(k.billed);
      $('bdAllocated').textContent = ksh(k.allocated);
      $('bdCash').textContent = ksh(k.cash_received);
      $('bdOutstanding').textContent = ksh(k.outstanding);
      $('bdCredit').textContent = ksh(k.credit);
      $('bdMpesa').textContent = `${num(k.mpesa_exceptions)} (${ksh(k.mpesa_exceptions_amount)})`;
      this.renderAttention();
      this.renderDaily();
      this.renderDonut('age', (d.ageing || []).map((a, i) => ({ label: a.label, value: a.amount, colour: AGE_COLOURS[i], extra: `${a.learners} learners` })));
      this.renderDonut('method', (d.methods || []).map((m, i) => ({ label: m.method, value: m.amount, colour: METHOD_COLOURS[i], extra: `${m.count} receipts` })));
      this.renderClasses();
      this.renderExceptions();
      this.renderOverdue();
    },

    renderAttention() {
      const a = this.data.attention || {};
      const items = [];
      const ex = a.mpesa_exceptions || {};
      if (ex.count) items.push({ icon: 'bi-phone', title: `${num(ex.count)} M-Pesa exception${ex.count === 1 ? '' : 's'}`, text: `${ksh(ex.amount)} not linked to a learner. Triage before allocating.`, route: 'unmatched_payments' });
      if (a.overdue_learners) items.push({ icon: 'bi-people', title: `${num(a.overdue_learners)} learners`, text: 'with overdue fees this term', route: 'students_with_balance' });
      if (a.allocated_above_cash > 0) items.push({ icon: 'bi-exclamation-triangle-fill', title: 'Allocation and cash received differ', text: `${ksh(a.allocated_above_cash)} paid to this term's fees has no cash receipt in the term (paid earlier or carried forward). Confirm before reporting.`, route: 'manage_payments' });
      const lead = items.length
        ? `<div><i class="bi bi-exclamation-circle-fill bd-ic" aria-hidden="true"></i></div><div><b>Needs attention</b><small>${items.length === 1 ? 'One item needs' : `${items.length} items need`} your action</small></div>`
        : '<div><i class="bi bi-check-circle-fill bd-ic" aria-hidden="true"></i></div><div><b>Nothing needs attention</b><small>Payments are matched and nothing is overdue.</small></div>';
      $('bdAttention').innerHTML = `<div class="${items.length ? '' : 'bd-ok'}">${lead}</div>` + items.map((i) =>
        `<a class="bd-attn-item" href="${esc(this.base)}/home.php?route=${i.route}"><i class="bi ${i.icon} bd-ic" aria-hidden="true"></i><div><b>${esc(i.title)}</b><small>${esc(i.text)}</small></div><i class="bi bi-chevron-right" aria-hidden="true"></i></a>`).join('');
      $('bdAttention').style.gridTemplateColumns = `repeat(${Math.min(4, items.length + 1)}, minmax(0, 1fr))`;
    },

    chart(id, config) {
      if (this.charts[id]) this.charts[id].destroy();
      if (typeof window.Chart !== 'function') return;
      this.charts[id] = new window.Chart($(id), config);
    },

    renderDaily() {
      const daily = this.data.daily || {};
      const days = daily.days || [];
      const total = days.reduce((s, x) => s + Number(x.amount || 0), 0);
      const target = daily.target_per_day;
      $('bdDailyEmpty').hidden = total > 0;
      $('bdTargetNote').textContent = target
        ? `Target ${ksh(target)} a day: what must come in each day to clear the outstanding balance by closing day (${this.data.term?.days_left} days left).`
        : 'The term has closed, so there is no daily target.';
      const datasets = [{ type: 'bar', label: 'Daily collections', data: days.map((x) => x.amount), backgroundColor: '#33b99a', borderRadius: 2, maxBarThickness: 14 }];
      if (target) datasets.push({ type: 'line', label: `Target (${ksh(target)}/day)`, data: days.map(() => target), borderColor: '#3a8ee6', borderDash: [6, 4], borderWidth: 1.5, pointRadius: 0 });
      this.chart('bdDailyChart', {
        data: { labels: days.map((x) => new Date(`${x.date}T00:00:00`).toLocaleDateString('en-KE', { day: 'numeric', month: 'short' })), datasets },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'top', align: 'end', labels: { boxWidth: 10, usePointStyle: true } },
          tooltip: { callbacks: { label: (c) => `${c.dataset.label}: ${ksh(c.raw)}` } } },
          scales: { y: { beginAtZero: true, ticks: { callback: (v) => (v >= 1000 ? `${v / 1000}K` : v) }, grid: { color: '#eef2f6' } }, x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 10 } } } },
      });
    },

    renderDonut(key, rows) {
      const total = rows.reduce((s, r) => s + Number(r.value || 0), 0);
      $(key === 'age' ? 'bdAgeEmpty' : 'bdMethodEmpty').hidden = total > 0;
      $(key === 'age' ? 'bdAgeLegend' : 'bdMethodLegend').innerHTML = rows.map((r) =>
        `<li title="${esc(r.extra)}"><span class="dot" style="background:${r.colour}"></span><span>${esc(r.label)}</span><span class="num">${ksh(r.value)}</span><span class="pct">(${pct(r.value, total)})</span></li>`).join('');
      this.chart(key === 'age' ? 'bdAgeChart' : 'bdMethodChart', {
        type: 'doughnut',
        data: { labels: rows.map((r) => r.label), datasets: [{ data: total > 0 ? rows.map((r) => r.value) : [1], backgroundColor: total > 0 ? rows.map((r) => r.colour) : ['#eef3f8'], borderWidth: 0 }] },
        options: { responsive: true, maintainAspectRatio: false, cutout: '68%', plugins: { legend: { display: false }, tooltip: { enabled: total > 0, callbacks: { label: (c) => `${c.label}: ${ksh(c.raw)}` } } } },
      });
    },

    renderClasses() {
      const rows = this.data.by_class || [];
      const tb = rows.reduce((s, r) => s + Number(r.billed || 0), 0);
      const tc = rows.reduce((s, r) => s + Number(r.collected || 0), 0);
      $('bdClassBody').innerHTML = rows.length ? rows.map((r) => `<tr><td>${esc(r.class)}</td><td class="text-end num">${ksh(r.collected)}</td><td class="text-end num">${ksh(r.billed)}</td><td class="text-end num">${r.rate === null ? '–' : `${Math.round(r.rate)}%`}</td></tr>`).join('')
        : '<tr><td colspan="4" class="text-center text-muted py-3">No fees billed for this term yet.</td></tr>';
      $('bdClassFoot').innerHTML = rows.length ? `<tr><td>Total</td><td class="text-end num">${ksh(tc)}</td><td class="text-end num">${ksh(tb)}</td><td class="text-end num">${pct(tc, tb)}</td></tr>` : '';
    },

    renderExceptions() {
      const rows = this.data.mpesa_exceptions || [];
      const label = { unmatched: 'Unlinked', conflict: 'Conflict', needs_review: 'Needs review', duplicate: 'Duplicate' };
      $('bdExBody').innerHTML = rows.length ? rows.map((r, i) => `<tr><td>${i + 1}</td><td>${esc(r.code || '–')}</td><td class="text-end num">${num(r.amount)}</td><td>${r.age_days} day${r.age_days === 1 ? '' : 's'}</td><td>${day(r.date)}</td>
          <td><span class="bd-status">${esc(label[r.status] || r.status)}</span></td>
          <td><a class="btn btn-sm bd-btn-teal py-0" href="${esc(this.base)}/home.php?route=unmatched_payments">Triage</a></td></tr>`).join('')
        : '<tr><td colspan="7" class="text-center text-muted py-3">No M-Pesa exceptions. Every payment is linked.</td></tr>';
    },

    renderOverdue() {
      const rows = this.data.overdue || [];
      $('bdOverdueBody').innerHTML = rows.length ? rows.map((r) => `<tr><td>${esc(r.name || 'Learner')}<div class="small text-muted">${esc(r.admission_no || '')}</div></td><td>${esc(r.class || '')}</td><td class="text-end num">${num(r.balance)}</td><td class="text-end num">${r.days_overdue}</td></tr>`).join('')
        : '<tr><td colspan="4" class="text-center text-muted py-3">No learner is overdue this term.</td></tr>';
    },

    async csv() {
      const d = this.data || {};
      const k = d.kpis || {};
      const cell = (v) => { const s = String(v ?? ''); return /[",\r\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };
      const lines = [['Bursar report', d.term?.name || ''], [], ['Billed', k.billed], ['Allocated', k.allocated], ['Cash received', k.cash_received], ['Outstanding', k.outstanding], ['Credit balance', k.credit], ['Unreconciled M-Pesa', k.mpesa_exceptions, k.mpesa_exceptions_amount], [],
        ['Class', 'Collected', 'Billed', 'Rate %'], ...(d.by_class || []).map((r) => [r.class, r.collected, r.billed, r.rate ?? '']), [],
        ['Age', 'Amount', 'Learners'], ...(d.ageing || []).map((a) => [a.label, a.amount, a.learners]), [],
        ['Payment method', 'Amount', 'Receipts'], ...(d.methods || []).map((m) => [m.method, m.amount, m.count]), [],
        ['Date', 'Collected'], ...((d.daily || {}).days || []).map((x) => [x.date, x.amount])];
      try { await window.KingswayFileLifecycle.exportText('﻿' + lines.map((r) => r.map(cell).join(',')).join('\r\n'), 'bursar_report.csv', 'text/csv;charset=utf-8'); }
      catch (e) { (window.showNotification || window.alert)(e.message || 'Export failed', 'danger'); }
    },
  };

  window.SchoolAccountantDashboardController = Dash;
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => Dash.init());
  else Dash.init();
})();
