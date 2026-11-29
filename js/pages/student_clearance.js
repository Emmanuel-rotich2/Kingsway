/**
 * Student clearance page.
 *
 * Lists the learners who left in the selected year (shared year filter,
 * default current) with their outcome, final fee position and the five
 * clearance checks. Opening a learner starts the clearance (finance is set
 * from the fee account) and records each department's decision. Once every
 * mandatory check is cleared the exit document is issued as a PDF: the school
 * leaving certificate (graduates, withdrawals) or the transfer letter
 * (transfers, with the receiving school); a transfer is then completed with
 * the NEMIS release date.
 */
var StudentClearanceController = {
  state: { yearId: null, data: null, current: null, request: 0 },

  api(path, method = 'GET', data = null, params = null) { return window.callAPI(path, method, data, params); },
  unwrap(r) { return r?.data?.data ?? r?.data ?? r; },
  esc(v) { return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]); },
  el(id) { return document.getElementById(id); },
  money(v) { return `KES ${Math.abs(Number(v || 0)).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`; },
  stateLabel: { not_started: 'Not started', in_progress: 'In progress', blocked: 'Blocked', cleared: 'Cleared' },
  statusLabel: { not_started: 'Not signed', pending: 'Not signed', cleared: 'Cleared', blocked: 'Blocked', not_required: 'Not required' },
  stageLabel: { 1: 'Departments', 2: 'Deputy Headteacher', 3: 'Headteacher', 4: 'Final approval (School Administrator)' },

  async init() {
    if (window.AuthContext?.ready) await window.AuthContext.ready();
    ['clrOutcome', 'clrState'].forEach((id) => this.el(id)?.addEventListener('change', () => this.load()));
    let t = null;
    this.el('clrSearch')?.addEventListener('input', () => { clearTimeout(t); t = setTimeout(() => this.load(), 300); });
    this.el('clrExportBtn')?.addEventListener('click', () => this.exportCSV());
    this.el('clrPrintBtn')?.addEventListener('click', () => this.printList());
    this.el('clrCertificateBtn')?.addEventListener('click', () => this.openDocument());
    this.el('clrFormPrintBtn')?.addEventListener('click', () => this.printForm());
    this.el('clrDocForm')?.addEventListener('submit', (e) => { e.preventDefault(); this.issueDocument(); });
    this.el('clrTransferBtn')?.addEventListener('click', () => this.completeTransfer());
    this.el('clrTable')?.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-clr-open]');
      if (btn) this.open(Number(btn.dataset.clrOpen));
    });
    this.el('clrModalBody')?.addEventListener('change', (e) => {
      const sel = e.target.closest('[data-clr-outcome]');
      if (!sel) return;
      const id = sel.dataset.clrOutcome;
      const needsCost = ['lost', 'damaged'].includes(sel.value);
      this.el(`clrItemCost_${id}`)?.classList.toggle('d-none', !needsCost);
      if (!needsCost) this.saveItem(Number(id));
    });
    this.el('clrModalBody')?.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-clr-decide]');
      if (btn) return this.decide(btn.dataset.clrType, btn.dataset.clrDecide);
      const save = e.target.closest('[data-clr-item-save]');
      if (save) return this.saveItem(Number(save.dataset.clrItemSave));
      const addItem = e.target.closest('[data-clr-item-add]');
      if (addItem) return this.addItem(addItem.dataset.clrItemAdd);
      const res = e.target.closest('[data-clr-charge-resolve]');
      if (res) return this.resolveCharge(Number(res.dataset.clrChargeId), res.dataset.clrChargeResolve);
      const book = e.target.closest('[data-clr-lib-book]');
      if (book) return this.chargeLibrary({ library_issue_id: Number(book.dataset.clrLibBook) }, `clrLibCost_${book.dataset.clrLibBook}`, `clrLibKind_${book.dataset.clrLibBook}`);
      const fine = e.target.closest('[data-clr-lib-fine]');
      if (fine) return this.chargeLibrary({ library_fine_id: Number(fine.dataset.clrLibFine) });
    });
    const yearSelect = this.el('clrYear');
    const mounted = window.AcademicYearFilter && yearSelect
      ? await window.AcademicYearFilter.mount(yearSelect, { onChange: (yearId) => { this.state.yearId = yearId; this.load(); } })
      : null;
    if (!mounted) await this.load();
    window.APIRealtime?.register?.('student_clearance', { refresh: () => this.load() }, ['students', 'finance']);
  },

  params() {
    const p = {};
    if (this.state.yearId) p.academic_year_id = this.state.yearId;
    const outcome = this.el('clrOutcome')?.value; if (outcome) p.outcome = outcome;
    const st = this.el('clrState')?.value; if (st) p.state = st;
    const q = this.el('clrSearch')?.value?.trim(); if (q) p.search = q;
    return p;
  },

  async load() {
    const req = ++this.state.request;
    const body = this.el('clrTable')?.querySelector('tbody');
    try {
      const r = await this.api('/api/students/clearance-leavers', 'GET', null, this.params());
      if (req !== this.state.request) return;
      if (r?.success === false) throw new Error(r.message);
      this.state.data = this.unwrap(r) || {};
      this.render();
    } catch (e) {
      if (body) body.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4">${this.esc(e?.message || 'Clearance could not be loaded.')}</td></tr>`;
    }
  },

  render() {
    const d = this.state.data || {};
    const s = d.summary || {};
    const y = d.year || {};
    this.el('clrPeriod').textContent = y.code ? `Learners who left in ${y.code}. Settle each check before issuing the leaving certificate.` : '';
    const fig = (label, value, cls = '') => `<div class="col-6 col-md"><div class="card"><div class="card-body text-center"><h6>${label}</h6><h3 class="mb-0 ${cls}">${value}</h3></div></div></div>`;
    this.el('clrSummary').innerHTML = [
      fig('Leavers', Number(s.leavers || 0)),
      fig('Not started', Number(s.not_started || 0)),
      fig('In progress', Number(s.in_progress || 0)),
      fig('Blocked', Number(s.blocked || 0), Number(s.blocked) ? 'text-danger' : ''),
      fig('Cleared', Number(s.cleared || 0)),
      ...(d.can_see_fees ? [
        fig('Still owed', this.money(s.owing), Number(s.owing) ? 'text-danger' : ''),
        fig('Overpaid, to refund', this.money(s.overpaid)),
      ] : []),
    ].join('');
    document.querySelectorAll('[data-clr-fees]').forEach((n) => n.classList.toggle('d-none', !d.can_see_fees));
    const mine = (d.my_lines || []).map((t) => d.checks?.[t]?.label).filter(Boolean);
    if (y.code) this.el('clrPeriod').textContent = `Learners leaving in ${y.code}. ${mine.length ? `You sign: ${mine.join(', ')}.` : 'You can view the clearance; signing is for each responsible officer.'}`;
    const body = this.el('clrTable').querySelector('tbody');
    const list = d.learners || [];
    body.innerHTML = list.length ? list.map((l) => {
      const dots = l.checks.filter((c) => c.required).map((c) => `<span class="clr-dot ${c.status === 'not_started' ? '' : c.status}" title="${this.esc(c.label)}: ${this.esc(this.statusLabel[c.status] || c.status)}"></span>`).join('');
      const signed = l.checks.filter((c) => c.required && c.status === 'cleared').length;
      const total = l.checks.filter((c) => c.required).length;
      const waitingOnMe = l.checks.some((c) => c.can_sign && c.required && c.status !== 'cleared' && !c.waiting_for && ((d.my_lines || []).length < 9 || c.type === 'final'));
      const tone = l.state === 'cleared' ? 'bg-success' : l.state === 'blocked' ? 'bg-danger' : l.state === 'in_progress' ? 'bg-warning' : 'bg-secondary';
      return `<tr>
        <td><strong>${this.esc(l.name)}</strong><div class="small text-muted">${this.esc(l.admission_no)}</div></td>
        <td>${this.esc(l.outcome)}</td>
        <td>${this.esc(l.class)}</td>
        <td class="text-end ${l.balance > 0 ? 'clr-owed' : (l.balance < 0 ? 'clr-credit' : '')} ${d.can_see_fees ? '' : 'd-none'}">${this.esc(l.balance_label || '')}</td>
        <td>${dots} <small class="text-muted">${signed}/${total}</small>${waitingOnMe ? ' <span class="badge bg-warning text-dark">Your signature</span>' : ''}</td>
        <td><span class="badge ${tone}">${this.esc(this.stateLabel[l.state] || l.state)}</span></td>
        <td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary" data-clr-open="${l.student_id}">${l.state === 'not_started' ? 'Open form' : 'Open'}</button></td>
      </tr>`;
    }).join('') : `<tr><td colspan="7" class="text-center text-muted py-4">No learner left in ${this.esc(y.code || 'this year')} with these filters.</td></tr>`;
  },

  async open(studentId) {
    const l = (this.state.data?.learners || []).find((x) => x.student_id === studentId);
    if (!l) return;
    try {
      const r = await this.api('/api/students/clearance-start', 'POST', { student_id: studentId, academic_year_id: this.state.data.year.id });
      if (r?.success === false) throw new Error(r.message);
      this.state.current = this.unwrap(r);
    } catch (e) {
      window.showNotification?.(e?.message || 'The clearance could not be opened.', 'error');
      return;
    }
    const nemis = this.el('clrNemisDate');
    if (nemis) nemis.value = '';
    this.renderModal();
    bootstrap.Modal.getOrCreateInstance(this.el('clrModal')).show();
    this.load();
  },

  renderModal() {
    const l = this.state.current;
    if (!l) return;
    this.el('clrModalTitle').textContent = `Clearance form: ${l.name}`;
    this.el('clrModalMeta').textContent = [l.admission_no, l.outcome, l.class, l.is_boarder ? 'Boarder' : 'Day scholar', l.balance_label].filter(Boolean).join(' · ');
    const stages = {};
    l.checks.forEach((c) => { (stages[c.stage] = stages[c.stage] || []).push(c); });
    const badge = (c) => {
      const cls = { cleared: 'bg-success', blocked: 'bg-danger', not_required: 'bg-light text-muted border' }[c.status] || 'bg-secondary';
      return `<span class="badge ${cls}">${this.esc(this.statusLabel[c.status] || c.status)}</span>`;
    };
    this.el('clrModalBody').innerHTML = Object.keys(stages).sort().map((stage) => `
      <div class="small text-uppercase fw-semibold text-muted mt-3 mb-1">${Number(stage)}. ${this.esc(this.stageLabel[stage] || '')}</div>
      ${stages[stage].map((c) => {
        const signature = c.status === 'cleared' || c.status === 'blocked'
          ? `${c.status === 'cleared' ? 'Signed' : 'Blocked'} by <strong>${this.esc(c.signed_by || 'unknown')}</strong>${c.signed_as ? ` (${this.esc(c.signed_as)})` : ''}${c.checked_at ? `, ${this.esc(this.date(c.checked_at))}` : ''}`
          : c.status === 'not_required' ? 'Not required for a day scholar'
          : c.waiting_for ? `Signs after ${this.esc(c.waiting_for)}` : `Awaiting the ${this.esc(c.signatory)}`;
        const actions = c.can_sign && c.status !== 'not_required' ? `
          <div class="d-flex gap-1" data-year-write>
            <button type="button" class="btn btn-sm ${c.status === 'cleared' ? 'btn-success' : 'btn-outline-success'}" data-clr-decide="cleared" data-clr-type="${c.type}" ${this.signBlocker(c) ? `disabled title="${this.esc(this.signBlocker(c))}"` : ''}>${c.status === 'cleared' ? 'Signed' : 'Sign off'}</button>
            <button type="button" class="btn btn-sm ${c.status === 'blocked' ? 'btn-danger' : 'btn-outline-danger'}" data-clr-decide="blocked" data-clr-type="${c.type}">Block</button>
          </div>` : '';
        return `
        <div class="clr-check" data-check="${c.type}">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div><strong>${this.esc(c.label)}</strong> ${badge(c)} <span class="small text-muted">· ${this.esc(c.signatory)}</span>
              <div class="small text-muted">${signature}</div>
              ${c.note ? `<div class="small">${this.esc(c.note)}</div>` : ''}</div>
            ${actions}
          </div>
          ${this.autoHtml(c)}
          ${this.checklistHtml(l, c)}
          ${this.chargesHtml(l, c)}
          ${c.type === 'library' ? this.libraryHtml(l, c) : ''}
          ${c.can_sign && c.status !== 'not_required' ? `<input type="text" class="form-control form-control-sm mt-2" id="clrNote_${c.type}" placeholder="${c.type === 'finance' ? 'How was the account settled? (paid, refunded, transferred, written off)' : 'Note (required when blocking)'}" value="">` : ''}
        </div>`;
      }).join('')}`).join('');
    const label = l.document_label || 'School leaving certificate';
    const doc = l.document;
    const btn = this.el('clrCertificateBtn');
    btn.classList.toggle('d-none', !l.can_issue);
    btn.disabled = !l.certificate_ready;
    btn.title = l.certificate_ready ? '' : 'Every line of the clearance form must be signed, ending with the final approval.';
    btn.innerHTML = `<i class="bi bi-${l.document_type === 'transfer_letter' ? 'envelope-paper' : 'award'} me-1"></i>${doc ? 'Reprint' : 'Issue'} ${this.esc(label.toLowerCase())}`;
    this.el('clrDocStatus').innerHTML = doc
      ? `<strong>${this.esc(label)}</strong> <span class="badge bg-success">Issued</span>
         <div class="small text-muted">Serial ${this.esc(doc.serial_no)}, issued ${this.esc(this.date(doc.issued_at))}, printed ${Number(doc.print_count || 0)} time${Number(doc.print_count) === 1 ? '' : 's'}.</div>`
      : `<strong>${this.esc(label)}</strong> <span class="badge bg-secondary">Not issued</span>
         <div class="small text-muted">${l.certificate_ready ? (l.can_issue ? 'The clearance is fully signed and approved. Issue it below.' : 'Fully cleared; the School Administrator prints it.') : 'Printed by the School Administrator once every line is signed and the final approval is given.'}</div>`;
    const transfer = this.el('clrTransfer');
    const transferring = l.outcome_key === 'transferring';
    const transferred = l.outcome_key === 'transferred';
    transfer.classList.toggle('d-none', !(transferring || transferred));
    this.el('clrTransferForm').classList.toggle('d-none', !transferring);
    this.el('clrTransferDone').classList.toggle('d-none', !transferred);
    if (transferred) {
      this.el('clrTransferDone').innerHTML = `<strong>Transfer completed</strong><div class="small text-muted">${l.nemis_released_at ? `Released on NEMIS on ${this.esc(this.date(l.nemis_released_at))}.` : 'No NEMIS release date was recorded.'}</div>`;
    } else if (transferring) {
      const done = this.el('clrTransferBtn');
      if (done) {
        done.disabled = !l.can_complete_transfer;
        done.title = l.can_complete_transfer ? '' : 'Clear every mandatory check and issue the transfer letter first.';
      }
      const nemis = this.el('clrNemisDate');
      if (nemis && !nemis.value) nemis.value = new Date().toISOString().slice(0, 10);
    }
    window.YearMode?.refresh?.(this.el('clrModal'));
  },

  /** Why a line cannot be signed yet ('' when it can). */
  signBlocker(c) {
    if (c.waiting_for) return `Signs after ${c.waiting_for}`;
    if (c.checklist_open > 0) return `${c.checklist_open} item(s) still to check`;
    if (c.type !== 'finance' && (c.auto || []).some((a) => !a.ok)) return 'A system check is not settled';
    return '';
  },
  /** What the system checks from its own records. */
  autoHtml(c) {
    if (!(c.auto || []).length) return '';
    return `<ul class="list-unstyled small mt-2 mb-0">${c.auto.map((a) => `
      <li><i class="bi ${a.ok ? 'bi-check-circle-fill text-success' : 'bi-exclamation-circle-fill text-danger'} me-1"></i>${this.esc(a.label)} <span class="text-muted">· ${this.esc(a.detail)}</span> <span class="badge bg-light text-muted border">system check</span></li>`).join('')}</ul>`;
  },
  /** The department's checklist, item by item. */
  checklistHtml(l, c) {
    const items = c.checklist || [];
    if (!items.length && !c.can_charge) return '';
    const options = {
      returns: [['returned', 'Returned'], ['not_issued', 'Never issued'], ['lost', 'Lost (charge)'], ['damaged', 'Damaged (charge)']],
      receives: [['given', 'Handed over / done'], ['none_due', 'Nothing due']],
    };
    const tone = { returned: 'text-success', given: 'text-success', not_issued: 'text-muted', none_due: 'text-muted', lost: 'text-danger', damaged: 'text-danger', pending: 'text-warning' };
    const rows = items.map((e) => {
      const control = c.can_sign && l.document == null
        ? `<div class="d-flex gap-1 flex-wrap">
             <select class="form-select form-select-sm" style="width:auto" data-clr-outcome="${e.id}">
               <option value="pending" ${e.outcome === 'pending' ? 'selected' : ''}>Not checked</option>
               ${options[e.direction].map(([v, t]) => `<option value="${v}" ${e.outcome === v ? 'selected' : ''}>${t}</option>`).join('')}
             </select>
             <span id="clrItemCost_${e.id}" class="d-flex gap-1 ${['lost', 'damaged'].includes(e.outcome) ? '' : 'd-none'}">
               <input type="number" min="1" step="0.01" class="form-control form-control-sm" style="width:110px" id="clrItemCostVal_${e.id}" placeholder="Cost KES" value="${e.cost ?? ''}">
               <button type="button" class="btn btn-sm btn-warning" data-clr-item-save="${e.id}">Charge</button>
             </span>
           </div>`
        : `<span class="${tone[e.outcome] || ''}">${this.esc(e.outcome_label)}${e.cost ? ` · ${this.money(e.cost)}` : ''}</span>`;
      return `<tr>
        <td>${this.esc(e.label)}<div class="small text-muted">${e.direction === 'returns' ? 'Learner returns to the school' : 'School gives to the learner'}</div></td>
        <td>${control}</td>
        <td class="small text-muted">${e.checked_by_name ? `${this.esc(e.checked_by_name)}<br>${this.esc(this.date(e.checked_at))}` : ''}</td>
      </tr>`;
    }).join('');
    const add = c.can_charge && l.document == null ? `
      <div class="d-flex gap-1 mt-1 flex-wrap">
        <input type="text" class="form-control form-control-sm" style="max-width:320px" id="clrNewItem_${c.type}" placeholder="Add an item to check for this learner">
        <select class="form-select form-select-sm" style="width:auto" id="clrNewDir_${c.type}"><option value="returns">Learner returns it</option><option value="receives">School gives it</option></select>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-clr-item-add="${c.type}">Add</button>
      </div>` : '';
    return `<div class="table-responsive mt-2"><table class="table table-sm align-middle mb-1">
        <thead class="table-light"><tr><th>Checklist</th><th style="min-width:200px">Checked</th><th>By</th></tr></thead>
        <tbody>${rows || '<tr><td colspan="3" class="text-muted small">No items on this checklist.</td></tr>'}</tbody></table></div>${add}`;
  },
  saveItem(entryId) {
    const outcome = document.querySelector(`[data-clr-outcome="${entryId}"]`)?.value || 'pending';
    const payload = { entry_id: entryId, outcome };
    if (['lost', 'damaged'].includes(outcome)) {
      const cost = Number(this.el(`clrItemCostVal_${entryId}`)?.value || 0);
      if (!(cost > 0)) return window.showNotification?.('Enter the replacement or repair cost in KES; it is charged to the fee account.', 'warning');
      payload.cost = cost;
    }
    return this.chargeCall('/api/students/clearance-checklist', payload, ['lost', 'damaged'].includes(outcome) ? 'Checked and charged to the fee account' : 'Checked');
  },
  addItem(type) {
    const label = this.el(`clrNewItem_${type}`)?.value?.trim();
    if (!label) return window.showNotification?.('Name the item to check.', 'warning');
    return this.chargeCall('/api/students/clearance-checklist-item', { type, label, direction: this.el(`clrNewDir_${type}`)?.value || 'returns' }, 'Item added to the checklist');
  },
  /** Charges a department recorded on its line, and the form to record one. */
  chargesHtml(l, c) {
    const list = c.charges || [];
    const tone = { charged: 'bg-warning text-dark', waived: 'bg-info text-dark', cancelled: 'bg-light text-muted border' };
    const rows = list.map((x) => `
      <tr class="${x.status === 'cancelled' ? 'text-muted' : ''}">
        <td>${this.esc(x.item)}${x.description ? `<div class="small text-muted">${this.esc(x.description)}</div>` : ''}</td>
        <td>${this.esc(x.kind_label)}</td>
        <td class="text-end">${this.money(x.amount)}</td>
        <td><span class="badge ${tone[x.status] || 'bg-secondary'}">${x.status === 'charged' ? 'On fee account' : x.status === 'waived' ? 'Written off' : 'Cancelled'}</span>${x.resolution_note ? `<div class="small text-muted">${this.esc(x.resolution_note)}</div>` : ''}</td>
        <td class="text-end text-nowrap">
          ${x.status === 'charged' && c.can_charge && x.source_type !== 'checklist' ? `<button type="button" class="btn btn-sm btn-link p-0 me-2" data-clr-charge-resolve="cancel" data-clr-charge-id="${x.id}">Cancel</button>` : ''}
          ${x.status === 'charged' && l.can_waive_charges ? `<button type="button" class="btn btn-sm btn-link p-0 text-danger" data-clr-charge-resolve="waive" data-clr-charge-id="${x.id}">Write off</button>` : ''}
        </td>
      </tr>`).join('');
    const table = list.length ? `
      <div class="table-responsive mt-2"><table class="table table-sm align-middle mb-1">
        <thead class="table-light"><tr><th>Item</th><th>What happened</th><th class="text-end">Cost</th><th>Status</th><th></th></tr></thead>
        <tbody>${rows}</tbody></table></div>
      ${c.charged_total > 0 ? `<div class="small text-muted">KES ${Number(c.charged_total).toLocaleString(undefined, { minimumFractionDigits: 2 })} billed to the fee account; Finance clears once it is paid or written off.</div>` : ''}` : '';
    const form = '';
    return table + form;
  },
  /** What the library's records still hold against the learner. */
  libraryHtml(l, c) {
    const lib = l.library || { books: [], fines: [] };
    if (!lib.books.length && !lib.fines.length) return '<div class="small text-success mt-1"><i class="bi bi-check-circle me-1"></i>Library records: no books out, no unpaid fines.</div>';
    const books = lib.books.map((b) => `
      <li class="d-flex flex-wrap align-items-center gap-2 mb-1">
        <span><i class="bi bi-book me-1"></i>${this.esc(b.title)} <span class="text-muted">(issued ${this.esc(this.date(b.issued_date))}${b.due_date ? `, due ${this.esc(this.date(b.due_date))}` : ''})</span></span>
        ${b.charge ? '<span class="badge bg-warning text-dark">Charged</span>'
          : c.can_charge ? `<select class="form-select form-select-sm" style="width:auto" id="clrLibKind_${b.issue_id}"><option value="lost">Lost</option><option value="damaged">Damaged</option></select>
             <input type="number" min="1" step="0.01" class="form-control form-control-sm" style="width:120px" id="clrLibCost_${b.issue_id}" placeholder="Cost KES">
             <button type="button" class="btn btn-sm btn-outline-warning" data-clr-lib-book="${b.issue_id}">Charge</button>` : '<span class="badge bg-danger">Not returned</span>'}
      </li>`).join('');
    const fines = lib.fines.map((f) => `
      <li class="d-flex flex-wrap align-items-center gap-2 mb-1">
        <span><i class="bi bi-cash me-1"></i>Unpaid fine ${this.money(f.amount)} <span class="text-muted">(${f.days_overdue} days overdue)</span></span>
        ${f.charge ? '<span class="badge bg-warning text-dark">On fee account</span>'
          : c.can_charge ? `<button type="button" class="btn btn-sm btn-outline-warning" data-clr-lib-fine="${f.fine_id}">Move to fee account</button>` : '<span class="badge bg-danger">Unpaid</span>'}
      </li>`).join('');
    return `<div class="mt-2 small"><div class="fw-semibold ${lib.unsettled ? 'text-danger' : ''}">Library records${lib.unsettled ? `: ${lib.unsettled} to settle before clearing` : ''}</div><ul class="list-unstyled mb-0 mt-1">${books}${fines}</ul>
      ${lib.unsettled ? '<div class="text-muted">A returned book or paid fine drops off this list on its own (record it in the Library).</div>' : ''}</div>`;
  },
  async chargeCall(path, payload, done) {
    const l = this.state.current;
    try {
      const r = await this.api(path, 'POST', { student_id: l.student_id, academic_year_id: this.state.data.year.id, ...payload });
      if (r?.success === false) throw new Error(r.message);
      this.state.current = this.unwrap(r);
      this.renderModal();
      window.showNotification?.(done, 'success');
      this.load();
    } catch (e) {
      window.showNotification?.(e?.message || 'The charge could not be saved.', 'error');
    }
  },
  chargeLibrary(payload, costId = null, kindId = null) {
    if (costId) {
      const amount = Number(this.el(costId)?.value || 0);
      if (!(amount > 0)) return window.showNotification?.('Enter the replacement cost of the book in KES.', 'warning');
      payload.amount = amount;
      payload.kind = this.el(kindId)?.value || 'lost';
    }
    return this.chargeCall('/api/students/clearance-charge', { type: 'library', ...payload }, 'Charged to the fee account');
  },
  async resolveCharge(chargeId, action) {
    let note = null;
    if (action === 'waive') {
      note = window.prompt('Reason for writing this charge off:');
      if (note === null) return;
      if (!note.trim()) return window.showNotification?.('Give the reason for writing it off.', 'warning');
    } else if (!(await window.confirmAction('Cancel charge', 'Cancel this charge (recorded by mistake)? It comes off the fee account.', { confirmText: 'Cancel charge', danger: true }))) {
      return;
    }
    return this.chargeCall('/api/students/clearance-charge-resolve', { charge_id: chargeId, action, note }, action === 'waive' ? 'Charge written off' : 'Charge cancelled');
  },
  /** The signed clearance form, for the file. */
  printForm() {
    const l = this.state.current;
    if (!l) return;
    if (window.AuthContext?.canPrint && !window.AuthContext.canPrint('students')) return window.showNotification?.('You do not have permission to print.', 'error');
    const rows = l.checks.map((c) => `<tr>
        <td>${this.esc(c.label)}<div class="sub">${this.esc(c.signatory)}</div>${(c.auto || []).map((a) => `<div class="sub">${a.ok ? '✓' : '✗'} ${this.esc(a.label)}</div>`).join('')}${(c.checklist || []).map((e) => `<div class="sub">${e.outcome === 'pending' ? '☐' : '☑'} ${this.esc(e.label)}: ${this.esc(e.outcome_label)}${e.cost ? ` (${this.money(e.cost)})` : ''}</div>`).join('')}</td>
        <td>${this.esc(this.statusLabel[c.status] || c.status)}</td>
        <td>${c.status === 'cleared' || c.status === 'blocked' ? `${this.esc(c.signed_by || '')}${c.signed_as ? `<div class="sub">${this.esc(c.signed_as)}</div>` : ''}` : ''}</td>
        <td>${c.checked_at ? this.esc(this.date(c.checked_at)) : ''}</td>
        <td>${this.esc(c.note || '')}${(c.charges || []).filter((x) => x.status !== 'cancelled').map((x) => `<div class="sub">Charged: ${this.esc(x.item)}, ${this.money(x.amount)} (${x.status === 'waived' ? 'written off' : 'on fee account'})</div>`).join('')}</td></tr>`).join('');
    const w = window.open('', '_blank');
    if (!w) return;
    w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>Clearance form ${this.esc(l.admission_no)}</title>
      <style>@page{size:A4;margin:14mm}body{font-family:Arial,sans-serif;font-size:12px;color:#111}h2{margin:0 0 4px}table{width:100%;border-collapse:collapse;margin-top:12px}th,td{border:1px solid #444;padding:6px;vertical-align:top;text-align:left}th{background:#eee}.sub{color:#555;font-size:10px}.meta{margin:2px 0}</style></head><body>
      <h2>Learner Clearance Form</h2>
      <div class="meta"><strong>${this.esc(l.name)}</strong> · Adm No ${this.esc(l.admission_no)} · ${this.esc(l.class)}</div>
      <div class="meta">${this.esc(l.outcome)} · ${l.is_boarder ? 'Boarder' : 'Day scholar'} · Academic year ${this.esc(this.state.data?.year?.code || '')}</div>
      <table><thead><tr><th>Department / office</th><th>Status</th><th>Signed by</th><th>Date</th><th>Notes</th></tr></thead><tbody>${rows}</tbody></table>
      <p style="margin-top:14px">${l.certificate_ready ? 'This learner is fully cleared and approved for the ' + this.esc((l.document_label || '').toLowerCase()) + '.' : 'This clearance is not complete.'}</p>
      <p class="sub">Printed ${this.esc(new Date().toLocaleString('en-KE'))}</p></body></html>`);
    w.document.close();
    w.addEventListener('load', () => { w.focus(); w.print(); });
  },
  date(v) {
    if (!v) return '';
    const t = new Date(String(v).replace(' ', 'T'));
    return Number.isNaN(t.getTime()) ? String(v) : t.toLocaleDateString('en-KE', { day: 'numeric', month: 'long', year: 'numeric' });
  },

  async decide(type, status) {
    const l = this.state.current;
    if (!l) return;
    const line = l.checks.find((c) => c.type === type);
    if (!line?.can_sign) return window.showNotification?.(`Only the ${line?.signatory || 'responsible officer'} signs this line.`, 'warning');
    const note = this.el(`clrNote_${type}`)?.value?.trim() || null;
    try {
      const r = await this.api('/api/students/clearance-decide', 'POST', { student_id: l.student_id, academic_year_id: this.state.data.year.id, type, status, note });
      if (r?.success === false) throw new Error(r.message);
      this.state.current = this.unwrap(r);
      this.renderModal();
      this.load();
    } catch (e) {
      window.showNotification?.(e?.message || 'The decision could not be saved.', 'error');
    }
  },

  /** Opens the issue form with what the document will print and the stored report. */
  async openDocument() {
    const l = this.state.current;
    if (!l || !l.certificate_ready || !l.can_issue) return;
    if (window.AuthContext?.canPrint && !window.AuthContext.canPrint('students')) return window.showNotification?.('You do not have permission to print.', 'error');
    let ctx;
    try {
      const r = await this.api('/api/students/clearance-document', 'GET', null, { student_id: l.student_id, academic_year_id: this.state.data.year.id });
      if (r?.success === false) throw new Error(r.message);
      ctx = this.unwrap(r) || {};
    } catch (e) {
      window.showNotification?.(e?.message || 'The document could not be loaded.', 'error');
      return;
    }
    const f = ctx.facts || {};
    const def = ctx.defaults || {};
    const transfer = l.document_type === 'transfer_letter';
    this.el('clrDocTitle').textContent = l.document_label || 'School leaving certificate';
    this.el('clrDocMeta').textContent = ctx.document?.serial_no ? `Reprint of ${ctx.document.serial_no}` : 'A serial number is assigned when it is issued.';
    const fact = (k, v, warn = false) => `<div class="col-6 col-md-4 clr-fact"><dl class="mb-0"><dt>${k}</dt><dd class="${warn ? 'text-danger' : ''}">${this.esc(v || 'Not recorded')}</dd></dl></div>`;
    this.el('clrDocFacts').innerHTML = [
      fact('Learner', f.full_name), fact('Admission no.', f.admission_no), fact('UPI (NEMIS) no.', f.upi, !f.upi),
      fact('Assessment no.', f.assessment_number), fact('Date of birth', this.date(f.dob), !f.dob),
      fact('Admitted', [this.date(f.admission_date) || f.admission_year, f.admission_class].filter(Boolean).join(', ')),
      fact('Leaving grade', [f.leaving_class, f.leaving_stream].filter(Boolean).join(' ')), fact('Academic year', f.academic_year),
    ].join('');
    this.el('clrDocDestination').classList.toggle('d-none', !transfer);
    const dest = ctx.learner?.destination || l.destination || {};
    const set = (id, v) => { const x = this.el(id); if (x) x.value = v ?? ''; };
    set('clrDestSchool', dest.school); set('clrDestCode', dest.school_code); set('clrDestCounty', dest.county);
    set('clrDestSubCounty', dest.sub_county); set('clrDestReason', dest.reason);
    set('clrDocLeaving', String(def.leaving_date || '').slice(0, 10));
    set('clrDocAcademic', def.academic_report); set('clrDocConduct', def.conduct); set('clrDocCo', def.co_curricular);
    this.el('clrDocSubmit').innerHTML = `<i class="bi bi-file-earmark-pdf me-1"></i>${ctx.document ? 'Reprint' : 'Issue'} and open PDF`;
    bootstrap.Modal.getOrCreateInstance(this.el('clrDocModal')).show();
  },

  async issueDocument() {
    const l = this.state.current;
    if (!l) return;
    const v = (id) => this.el(id)?.value?.trim() || '';
    const transfer = l.document_type === 'transfer_letter';
    const missing = [];
    if (transfer && !v('clrDestSchool')) missing.push('the receiving school');
    if (!v('clrDocAcademic')) missing.push('the academic ability report');
    if (!v('clrDocConduct')) missing.push('the conduct report');
    if (missing.length) return window.showNotification?.(`Fill in ${missing.join(', ')}.`, 'warning');
    const payload = {
      student_id: l.student_id,
      academic_year_id: this.state.data.year.id,
      leaving_date: v('clrDocLeaving') || null,
      academic_report: v('clrDocAcademic'),
      conduct: v('clrDocConduct'),
      co_curricular: v('clrDocCo') || null,
    };
    if (transfer) Object.assign(payload, {
      destination_school: v('clrDestSchool'), destination_school_code: v('clrDestCode') || null,
      destination_county: v('clrDestCounty') || null, destination_sub_county: v('clrDestSubCounty') || null,
      reason: v('clrDestReason') || null,
    });
    const submit = this.el('clrDocSubmit');
    submit.disabled = true;
    try {
      const r = await this.api('/api/students/clearance-document-issue', 'POST', payload);
      if (r?.success === false) throw new Error(r.message);
      const out = this.unwrap(r) || {};
      bootstrap.Modal.getOrCreateInstance(this.el('clrDocModal')).hide();
      window.showNotification?.(`${l.document_label} ${out.serial_no || ''} issued.`, 'success');
      const url = out.url || out.download_url;
      if (url) window.PrintManager?.openDocument ? window.PrintManager.openDocument(url, { title: l.document_label }) : window.open(url, '_blank', 'noopener');
      await this.refreshCurrent();
    } catch (e) {
      window.showNotification?.(e?.message || 'The document could not be issued.', 'error');
    } finally {
      submit.disabled = false;
    }
  },

  async completeTransfer() {
    const l = this.state.current;
    if (!l || !l.can_complete_transfer) return;
    const released = this.el('clrNemisDate')?.value || null;
    const ok = await window.confirmAction('Complete transfer', `Complete the transfer of ${l.name}? The learner's enrolment and status become transferred.`, { confirmText: 'Complete transfer' });
    if (!ok) return;
    try {
      const r = await this.api('/api/students/clearance-transfer-complete', 'POST', { student_id: l.student_id, academic_year_id: this.state.data.year.id, nemis_released_at: released });
      if (r?.success === false) throw new Error(r.message);
      this.state.current = this.unwrap(r);
      this.renderModal();
      window.showNotification?.('Transfer completed.', 'success');
      this.load();
    } catch (e) {
      window.showNotification?.(e?.message || 'The transfer could not be completed.', 'error');
    }
  },

  /** Re-reads the open learner (document serial, transfer state) and the list. */
  async refreshCurrent() {
    const l = this.state.current;
    if (!l) return;
    try {
      const r = await this.api('/api/students/clearance-start', 'POST', { student_id: l.student_id, academic_year_id: this.state.data.year.id });
      if (r?.success !== false) { this.state.current = this.unwrap(r); this.renderModal(); }
    } catch (e) { /* the list reload below still shows the change */ }
    this.load();
  },

  exportCSV() {
    if (window.AuthContext?.canExport && !window.AuthContext.canExport('students')) return window.showNotification?.('You do not have permission to export.', 'error');
    const q = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`;
    const d = this.state.data || {};
    const checks = Object.values(d.checks || {}).map((c) => c.label);
    const lines = [['Learner', 'Admission no', 'Left as', 'Class', ...(d.can_see_fees ? ['Fee account'] : []), ...checks, 'Clearance'].map(q).join(',')];
    (d.learners || []).forEach((l) => lines.push([l.name, l.admission_no, l.outcome, l.class, ...(d.can_see_fees ? [l.balance_label] : []), ...l.checks.map((c) => this.statusLabel[c.status] || c.status), this.stateLabel[l.state]].map(q).join(',')));
    window.KingswayFileLifecycle?.exportText?.('﻿' + lines.join('\r\n'), `student-clearance_${(d.year?.code || '').replace(/[^0-9]+/g, '-')}.csv`, 'text/csv;charset=utf-8');
  },

  printList() {
    if (window.AuthContext?.canPrint && !window.AuthContext.canPrint('students')) return window.showNotification?.('You do not have permission to print.', 'error');
    window.print();
  },
};

window.StudentClearanceController = StudentClearanceController;
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => StudentClearanceController.init());
else StudentClearanceController.init();
