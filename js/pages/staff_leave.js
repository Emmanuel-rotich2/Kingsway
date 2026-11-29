/**
 * Staff leave: request and follow leave; Headteacher/Deputies file on behalf;
 * the School Administrator and Director decide, place on leave and suspend.
 * The server decides who may do what (the `can` flags it returns).
 */
const StaffLeaveController = {
  requests: [], types: [], staff: [], suspensions: [], can: { decide: false, on_behalf: false, suspend: false },

  async init() {
    if (window.AuthContext?.ready) await window.AuthContext.ready();
    this.bind();
    await this.loadRequests();
    await Promise.all([this.loadTypes(), this.can.on_behalf || this.can.decide ? this.loadStaff() : Promise.resolve()]);
    if (this.can.suspend) this.loadSuspensions();
  },

  $(id) { return document.getElementById(id); },
  modal(id) { return bootstrap.Modal.getOrCreateInstance(this.$(id)); },

  bind() {
    this.$('newLeaveBtn').addEventListener('click', () => this.openRequest());
    this.$('leaveReqForm').addEventListener('submit', (e) => { e.preventDefault(); this.submit(); });
    this.$('leaveDecForm').addEventListener('submit', (e) => { e.preventDefault(); this.saveDecision(); });
    this.$('leaveStatusFilter').addEventListener('change', () => this.render());
    this.$('leaveSearch').addEventListener('input', () => this.render());
    this.$('leaveStaffId').addEventListener('change', () => this.toggleOnBehalf());
    this.$('leaveBody').addEventListener('click', (e) => { const b = e.target.closest('[data-decide]'); if (b) this.openDecision(Number(b.dataset.decide)); });
    this.$('leaveCsv').addEventListener('click', () => this.exportCsv());
    this.$('leavePrint').addEventListener('click', () => window.print());
    this.$('newSuspensionBtn').addEventListener('click', () => this.openSuspension());
    this.$('suspForm').addEventListener('submit', (e) => { e.preventDefault(); this.suspend(); });
    this.$('suspBody').addEventListener('click', (e) => { const b = e.target.closest('[data-lift]'); if (b) this.lift(Number(b.dataset.lift)); });
    this.$('leaveTabs').addEventListener('click', (e) => {
      const t = e.target.closest('[data-tab]'); if (!t) return;
      this.$('leaveTabs').querySelectorAll('[data-tab]').forEach((x) => { const on = x === t; x.classList.toggle('active', on); x.setAttribute('aria-selected', String(on)); });
      this.$('leavePanel').hidden = t.dataset.tab !== 'leave';
      this.$('suspPanel').hidden = t.dataset.tab !== 'susp';
    });
  },

  async loadTypes() {
    try {
      const r = await API.staff.getLeaveTypes();
      this.types = Array.isArray(r) ? r : (r?.data || []);
      this.$('leaveTypeId').innerHTML = '<option value="">Choose</option>' + this.types.map((t) => `<option value="${t.id}">${this.esc(t.name)}${t.days_allowed ? ` (${t.days_allowed} days a year)` : ''}</option>`).join('');
    } catch (e) { this.notify(e.message, 'error'); }
  },

  async loadStaff() {
    try {
      const r = await API.staff.list({ limit: 500 });
      this.staff = Array.isArray(r) ? r : (r?.staff || r?.data?.staff || r?.items || r?.data || []);
      const opts = this.staff.map((s) => `<option value="${s.id}">${this.esc(`${s.first_name || ''} ${s.last_name || ''}`.trim())}${s.staff_no ? ` (${this.esc(s.staff_no)})` : ''}</option>`).join('');
      this.$('leaveStaffId').innerHTML = '<option value="">Myself</option>' + opts;
      this.$('leaveReliefId').innerHTML = '<option value="">Nobody named</option>' + opts;
      this.$('suspStaff').innerHTML = '<option value="">Choose</option>' + opts;
    } catch (e) { this.notify(e.message, 'error'); }
  },

  async loadRequests() {
    const body = this.$('leaveBody');
    try {
      const r = await API.staff.getLeaveRequests();
      const d = r?.data ?? r ?? {};
      this.requests = Array.isArray(d.leave_records) ? d.leave_records : (Array.isArray(d) ? d : []);
      this.can = d.can || this.can;
      this.$('leaveLede').textContent = this.can.decide
        ? 'Every leave request in the school. You approve or reject them, place staff on leave and manage suspensions.'
        : this.can.on_behalf ? 'Your leave, and requests you file on behalf of staff. The School Administrator or the Director decides.'
          : 'Request leave and follow your requests. The School Administrator or the Director decides.';
      this.$('leaveStaffWrap').hidden = !(this.can.on_behalf || this.can.decide);
      this.$('leavePlaceWrap').hidden = !this.can.decide;
      this.$('newSuspensionBtn').hidden = !this.can.suspend;
      this.$('suspTabItem').hidden = !this.can.suspend;
      this.render();
    } catch (e) {
      body.innerHTML = `<tr><td colspan="7" class="text-danger text-center py-4">${this.esc(e.message)}</td></tr>`;
    }
  },

  label(s) { return { pending: 'Waiting for a decision', approved: 'Approved', rejected: 'Rejected', cancelled: 'Cancelled' }[s] || s; },
  tone(s) { return { pending: 'warning text-dark', approved: 'success', rejected: 'danger', cancelled: 'secondary' }[s] || 'secondary'; },
  day(d) { if (!d) return ''; const x = new Date(String(d).slice(0, 10) + 'T00:00:00'); return isNaN(x) ? this.esc(d) : x.toLocaleDateString('en-KE', { day: 'numeric', month: 'short', year: 'numeric' }); },

  filtered() {
    const q = this.$('leaveSearch').value.toLowerCase();
    const st = this.$('leaveStatusFilter').value;
    return this.requests.filter((x) => (!st || x.status === st) && (!q || `${x.staff_name || ''} ${x.leave_type_name || x.leave_type || ''}`.toLowerCase().includes(q)));
  },

  render() {
    const rows = this.filtered();
    this.$('leavePending').textContent = this.requests.filter((x) => x.status === 'pending').length;
    this.$('leaveApproved').textContent = this.requests.filter((x) => x.status === 'approved').length;
    this.$('leaveRejected').textContent = this.requests.filter((x) => x.status === 'rejected').length;
    this.$('leaveDaysTotal').textContent = this.requests.filter((x) => x.status === 'approved').reduce((n, x) => n + Number(x.days_requested || 0), 0);
    this.$('leaveBody').innerHTML = rows.length ? rows.map((x) => {
      const filed = Number(x.placed_by_management) ? `<div class="small text-muted">Placed on leave by ${this.esc(x.requested_by_name || 'management')}</div>`
        : Number(x.on_behalf) ? `<div class="small text-muted">Filed by ${this.esc(x.requested_by_name || 'a colleague')}${x.recommendation ? `: ${this.esc(x.recommendation)}` : ''}</div>` : '';
      const decided = x.status !== 'pending' && x.approved_by_name ? `<div class="small text-muted">${x.status === 'approved' ? 'Approved' : 'Decided'} by ${this.esc(x.approved_by_name)}</div>` : '';
      return `<tr>
        <td><strong>${this.esc(x.staff_name || '')}</strong><div class="small text-muted">${this.esc(x.staff_no || '')}</div>${filed}</td>
        <td>${this.esc(x.leave_type_name || x.leave_type || '')}</td>
        <td class="text-nowrap">${this.day(x.start_date)} to ${this.day(x.end_date)}</td>
        <td>${this.esc(x.days_requested)}</td>
        <td>${this.esc(x.reason || '')}${x.rejection_reason ? `<div class="small text-danger">${this.esc(x.rejection_reason)}</div>` : ''}</td>
        <td><span class="badge bg-${this.tone(x.status)}">${this.esc(this.label(x.status))}</span>${decided}</td>
        <td class="text-end">${this.can.decide && x.status === 'pending' ? `<button class="btn btn-sm btn-primary" type="button" data-decide="${Number(x.id)}">Decide</button>` : ''}</td></tr>`;
    }).join('') : '<tr><td colspan="7" class="text-center text-muted py-4">No leave requests.</td></tr>';
  },

  openRequest() {
    this.$('leaveReqForm').reset();
    this.toggleOnBehalf();
    this.modal('leaveRequestModal').show();
  },

  toggleOnBehalf() {
    const other = Boolean(this.$('leaveStaffId').value);
    this.$('leaveRecWrap').hidden = !other || this.can.decide;
    this.$('leaveReqTitle').textContent = other ? 'Leave for a staff member' : 'Request leave';
  },

  async submit() {
    const start = this.$('leaveStart').value;
    const end = this.$('leaveEnd').value;
    const typeId = this.$('leaveTypeId').value;
    const reason = this.$('leaveReason').value.trim();
    if (!start || !end || !typeId || !reason) return this.notify('Fill in the kind of leave, the dates and the reason.', 'error');
    if (end < start) return this.notify('The last day cannot be before the first day.', 'error');
    const type = this.types.find((t) => Number(t.id) === Number(typeId));
    const payload = {
      staff_id: this.$('leaveStaffId').value || undefined,
      leave_type: type?.code || typeId, leave_type_id: Number(typeId),
      start_date: start, end_date: end, reason,
      recommendation: this.$('leaveRecommendation').value.trim() || null,
      relief_staff_id: this.$('leaveReliefId').value || null,
      place_directly: this.can.decide && this.$('leavePlace').checked ? 1 : 0,
    };
    try {
      await API.staff.createLeaveRequest(payload);
      this.modal('leaveRequestModal').hide();
      this.notify(payload.place_directly ? 'Staff member placed on leave.' : (payload.staff_id ? 'Request filed. The School Administrator or the Director will decide.' : 'Request sent. You will see the decision here.'), 'success');
      await this.loadRequests();
    } catch (e) { this.notify(e.message, 'error'); }
  },

  openDecision(id) {
    const x = this.requests.find((r) => Number(r.id) === id);
    this.$('decisionLeaveId').value = id;
    this.$('decisionWhat').textContent = x ? `${x.staff_name}: ${x.leave_type_name || x.leave_type}, ${this.day(x.start_date)} to ${this.day(x.end_date)} (${x.days_requested} days)${x.recommendation ? `. Recommendation: ${x.recommendation}` : ''}` : '';
    this.$('decApprove').checked = true;
    this.$('leaveDecisionReason').value = '';
    this.modal('leaveDecisionModal').show();
  },

  async saveDecision() {
    const id = Number(this.$('decisionLeaveId').value);
    const status = document.querySelector('input[name="leaveDecision"]:checked')?.value || 'approved';
    const reason = this.$('leaveDecisionReason').value.trim();
    if (status === 'rejected' && !reason) return this.notify('Say why the leave is rejected.', 'error');
    try {
      await API.staff.updateLeaveRequestStatus(id, { status, rejection_reason: reason, reason });
      this.modal('leaveDecisionModal').hide();
      this.notify(status === 'approved' ? 'Leave approved.' : 'Leave rejected.', 'success');
      await this.loadRequests();
    } catch (e) { this.notify(e.message, 'error'); }
  },

  async loadSuspensions() {
    try {
      const r = await window.API.apiCall('/staff/suspensions', 'GET', null, {}, { checkPermission: false });
      this.suspensions = (r?.data ?? r ?? {}).suspensions || [];
      this.$('suspBody').innerHTML = this.suspensions.length ? this.suspensions.map((s) => `<tr>
          <td><strong>${this.esc(s.staff_name)}</strong><div class="small text-muted">${this.esc(s.staff_no || '')}</div></td>
          <td>${this.day(s.start_date)}</td><td>${this.day(s.end_date)}</td><td>${this.esc(s.reason)}</td>
          <td>${s.status === 'lifted' ? '<span class="badge bg-secondary">Lifted</span>' : (s.in_effect ? '<span class="badge bg-danger">In effect</span>' : '<span class="badge bg-warning text-dark">Scheduled or ended</span>')}</td>
          <td class="small">${this.esc(s.imposed_by_name)}${s.lifted_by_name ? `<div>Lifted by ${this.esc(s.lifted_by_name)}</div>` : ''}</td>
          <td class="text-end">${s.status === 'active' ? `<button class="btn btn-sm btn-outline-secondary" type="button" data-lift="${Number(s.id)}">Lift</button>` : ''}</td></tr>`).join('')
        : '<tr><td colspan="7" class="text-center text-muted py-4">No suspensions.</td></tr>';
    } catch (e) { this.$('suspBody').innerHTML = `<tr><td colspan="7" class="text-danger text-center py-4">${this.esc(e.message)}</td></tr>`; }
  },

  openSuspension() { this.$('suspForm').reset(); this.modal('suspensionModal').show(); },

  async suspend() {
    const body = { staff_id: this.$('suspStaff').value, start_date: this.$('suspFrom').value, end_date: this.$('suspTo').value, reason: this.$('suspReason').value.trim() };
    if (!body.staff_id || !body.start_date || !body.end_date || !body.reason) return this.notify('Choose the staff member, the dates and the reason.', 'error');
    try {
      await window.API.apiCall('/staff/suspensions', 'POST', body, {}, { checkPermission: false });
      this.modal('suspensionModal').hide();
      this.notify('Staff member suspended.', 'success');
      this.loadSuspensions();
    } catch (e) { this.notify(e.message, 'error'); }
  },

  async lift(id) {
    const ok = window.confirmAction ? await window.confirmAction('Lift suspension', 'Lift this suspension now? The staff member can sign in again at once.', { confirmText: 'Lift' }) : true;
    if (!ok) return;
    try { await window.API.apiCall(`/staff/suspensions-lift/${id}`, 'POST', {}, {}, { checkPermission: false }); this.notify('Suspension lifted.', 'success'); this.loadSuspensions(); }
    catch (e) { this.notify(e.message, 'error'); }
  },

  async exportCsv() {
    const cell = (v) => { const t = String(v ?? ''); return /[",\r\n]/.test(t) ? `"${t.replace(/"/g, '""')}"` : t; };
    const rows = [['Staff member', 'Staff no.', 'Leave', 'First day', 'Last day', 'Days', 'Reason', 'Status', 'Filed by', 'Decided by'],
      ...this.filtered().map((x) => [x.staff_name, x.staff_no, x.leave_type_name || x.leave_type, x.start_date, x.end_date, x.days_requested, x.reason, this.label(x.status), x.requested_by_name || '', x.approved_by_name || ''])];
    try { await window.KingswayFileLifecycle.exportText('﻿' + rows.map((r) => r.map(cell).join(',')).join('\r\n'), 'staff_leave.csv', 'text/csv;charset=utf-8'); }
    catch (e) { this.notify(e.message || 'Export failed', 'error'); }
  },

  notify(m, t = 'info') { window.showNotification ? window.showNotification(m, t === 'error' ? 'danger' : t) : window.API?.showNotification?.(m, t); },
  esc(v) { const d = document.createElement('div'); d.textContent = String(v ?? ''); return d.innerHTML; }
};

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => StaffLeaveController.init().catch(() => {}));
else StaffLeaveController.init().catch(() => {});

window.StaffLeaveController = StaffLeaveController;
