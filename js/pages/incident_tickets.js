/**
 * Incidents & Tickets — shared by the staff workspace (home.php?route=
 * incident_tickets) and the parent portal (parent_portal.php?route=tickets,
 * root carries data-mode="parent"). Every rule is enforced by /api/tickets;
 * the `can` flags it returns only decide which controls are shown.
 */
(function () {
  'use strict';

  const call = (path, method = 'GET', body = null, params = {}) => {
    const fn = (window.API && window.API.apiCall) || window.apiCall;
    return fn(path, method, body, params, { checkPermission: false, noRedirect: true });
  };
  const unwrap = (r) => (r && r.data !== undefined && (r.status || r.success !== undefined) ? r.data : r) || {};
  const esc = (v) => { const d = document.createElement('div'); d.textContent = String(v ?? ''); return d.innerHTML; };
  const when = (v) => {
    if (!v) return '';
    const d = new Date(String(v).replace(' ', 'T'));
    return isNaN(d) ? esc(v) : d.toLocaleString('en-KE', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  };
  const notify = (m, t = 'info') => {
    if (window.showNotification) window.showNotification(m, t === 'error' ? 'danger' : t);
    else if (window.API?.showNotification) window.API.showNotification(m, t);
    else window.alert(m);
  };
  const PRIORITY_TONE = { emergency: 'danger', urgent: 'danger', high: 'warning text-dark', normal: 'secondary', low: 'light text-dark border' };
  const STATUS_TONE = { open: 'primary', assigned: 'info text-dark', in_progress: 'info text-dark', waiting_on_reporter: 'warning text-dark', resolved: 'success', closed: 'secondary', cancelled: 'light text-dark border' };

  const Desk = {
    root: null, parent: false, meta: null, view: 'mine', tickets: [], current: null, searchTimer: null,

    async init() {
      this.root = document.getElementById('ticketsPage');
      if (!this.root || this.root.dataset.ready) return;
      this.root.dataset.ready = '1';
      this.parent = this.root.dataset.mode === 'parent';
      if (!this.parent && window.AuthContext?.ready) await window.AuthContext.ready();
      this.bind();
      try {
        this.meta = unwrap(await call('/tickets/meta'));
      } catch (e) {
        this.$('tkList').innerHTML = `<p class="text-danger p-3 mb-0">${esc(e.message || 'Tickets could not be loaded.')}</p>`;
        return;
      }
      this.setupFilters();
      const wanted = Number(new URLSearchParams(location.search).get('ticket')) || 0;
      await this.load();
      if (wanted) this.open(wanted);
    },

    $(id) { return document.getElementById(id); },
    can(k) { return Boolean(this.meta?.can?.[k]); },

    bind() {
      this.$('tkNew').addEventListener('click', () => this.openCreate());
      this.$('tkForm').addEventListener('submit', (e) => { e.preventDefault(); this.create(); });
      this.$('tkCategory').addEventListener('change', () => this.onCategory());
      this.$('tkLearnerSearch').addEventListener('input', () => this.searchLearners());
      this.$('tkLearnerResults').addEventListener('click', (e) => {
        const b = e.target.closest('[data-learner]'); if (!b) return;
        this.$('tkLearnerId').value = b.dataset.learner;
        this.$('tkLearnerChosen').textContent = `Chosen: ${b.textContent}`;
        this.$('tkLearnerResults').innerHTML = '';
      });
      this.$('tkDoneView').addEventListener('click', () => {
        bootstrap.Modal.getOrCreateInstance(this.$('ticketModal')).hide();
        if (this.lastCreated) this.open(this.lastCreated);
      });
      ['tkStatus', 'tkPriority', 'tkQueue'].forEach((id) => this.$(id).addEventListener('change', () => this.load()));
      this.$('tkSearch').addEventListener('input', () => { clearTimeout(this.searchTimer); this.searchTimer = setTimeout(() => this.load(), 300); });
      this.$('tkList').addEventListener('click', (e) => {
        if (e.target.closest('[data-new-ticket]')) return this.openCreate();
        const b = e.target.closest('[data-ticket]'); if (b) this.open(Number(b.dataset.ticket));
      });
      this.$('tkViews').addEventListener('click', (e) => { const b = e.target.closest('[data-view]'); if (b) { this.view = b.dataset.view; this.renderViews(); this.load(); } });
      this.$('tkEmergency').addEventListener('click', (e) => { const b = e.target.closest('[data-ticket]'); if (b) this.open(Number(b.dataset.ticket)); });
      this.$('tkDetail').addEventListener('click', (e) => this.onDetailClick(e));
      this.$('tkDetail').addEventListener('submit', (e) => this.onDetailSubmit(e));
      this.$('tkCsv').addEventListener('click', () => this.exportCsv());
      this.$('tkPrint').addEventListener('click', () => { this.fillPrint(); window.print(); });
    },

    setupFilters() {
      const handler = this.can('handle');
      this.view = handler ? (this.can('see_all_school') || this.can('see_all_system') ? 'all' : 'queue') : 'mine';
      this.renderViews();
      this.$('tkPriority').innerHTML = '<option value="">Any</option>' + Object.entries(this.meta.priorities || {}).map(([k, v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join('');
      if (handler) {
        this.$('tkQueueWrap').hidden = false;
        this.$('tkQueue').innerHTML = '<option value="">Anyone</option>' + Object.entries(this.meta.queues || {}).map(([k, v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join('');
        this.$('tkStatUnassignedWrap').hidden = false;
      }
      this.$('tkLede').textContent = this.parent
        ? 'Tell the school about a problem: fees, your child\'s class, learning, transport, meals or the portal. You get a ticket number and can follow the reply here.'
        : this.can('see_all_school') ? 'Every school ticket. Assign each one to a person or a department, answer it and resolve it with the solution.'
          : this.can('see_all_system') ? 'System tickets: bugs, failures and access problems reported by staff and parents.'
            : handler ? 'Tickets that come to you, and the ones you raised.' : 'Report an incident or a problem and follow it until it is solved.';
      // Categories grouped for the create form.
      const groups = {};
      (this.meta.categories || []).forEach((c) => { (groups[c.group] = groups[c.group] || []).push(c); });
      this.$('tkCategory').innerHTML = '<option value="">Choose</option>' + Object.entries(groups).map(([g, list]) =>
        `<optgroup label="${esc(g)}">${list.map((c) => `<option value="${esc(c.code)}">${esc(c.label)}</option>`).join('')}</optgroup>`).join('');
      if (this.parent) this.$('tkPriorityWrap').hidden = true;
    },

    renderViews() {
      const views = [['mine', 'Raised by me']];
      if (this.can('handle')) {
        views.push(['assigned', 'Assigned to me'], ['queue', 'Coming to me']);
        views.push(['all', this.can('see_all_school') || this.can('see_all_system') ? 'All tickets' : 'Everything I can see']);
      }
      this.$('tkViews').innerHTML = views.length > 1 ? views.map(([k, l]) =>
        `<button type="button" class="btn btn-sm ${this.view === k ? 'btn-primary' : 'btn-outline-primary'}" data-view="${k}" aria-pressed="${this.view === k}">${esc(l)}</button>`).join('') : '';
    },

    async load() {
      const params = { view: this.view, status: this.$('tkStatus').value, priority: this.$('tkPriority').value, queue: this.$('tkQueue').value, q: this.$('tkSearch').value.trim() };
      Object.keys(params).forEach((k) => { if (!params[k]) delete params[k]; });
      try {
        const d = unwrap(await call('/tickets/list', 'GET', null, params));
        this.tickets = d.tickets || [];
        this.renderSummary(d.summary || {});
        this.renderList();
      } catch (e) {
        this.$('tkList').innerHTML = `<p class="text-danger p-3 mb-0">${esc(e.message || 'Tickets could not be loaded.')}</p>`;
      }
    },

    renderSummary(s) {
      this.$('tkStatActive').textContent = s.active || 0;
      this.$('tkStatEmergency').textContent = s.emergency || 0;
      this.$('tkStatOverdue').textContent = s.overdue || 0;
      this.$('tkStatUnassigned').textContent = s.unassigned || 0;
      this.$('tkStatResolved').textContent = s.resolved || 0;
      const em = this.tickets.filter((t) => t.priority === 'emergency' && ['open', 'assigned', 'in_progress', 'waiting_on_reporter'].includes(t.status));
      const box = this.$('tkEmergency');
      box.hidden = !em.length || this.parent;
      box.innerHTML = em.length ? `<i class="bi bi-exclamation-octagon-fill fs-5" aria-hidden="true"></i><div><strong>${em.length === 1 ? 'An emergency is open' : `${em.length} emergencies are open`}.</strong> ${em.slice(0, 3).map((t) => `<button type="button" class="btn btn-link btn-sm p-0 align-baseline text-danger fw-semibold" data-ticket="${t.id}">${esc(t.ticket_no)} ${esc(t.title)}</button>`).join(', ')}</div>` : '';
    },

    renderList() {
      const list = this.$('tkList');
      if (!this.tickets.length) {
        list.innerHTML = `<div class="p-4 text-center text-muted"><p class="mb-2">No tickets here.</p><button class="btn btn-sm btn-outline-danger" type="button" data-new-ticket>Open a ticket</button></div>`;
        return;
      }
      list.innerHTML = this.tickets.map((t) => `
        <button type="button" role="listitem" class="tk-item p-${esc(t.priority)}" data-ticket="${t.id}" aria-current="${this.current?.id === t.id}">
          <div class="d-flex justify-content-between gap-2"><span class="tk-no">${esc(t.ticket_no)}</span>
            <span><span class="badge bg-${PRIORITY_TONE[t.priority] || 'secondary'}">${esc(t.priority_label)}</span> <span class="badge bg-${STATUS_TONE[t.status] || 'secondary'}">${esc(this.statusLabel(t))}</span></span></div>
          <div class="tk-title text-truncate">${esc(t.title)}</div>
          <div class="small text-muted text-truncate">${esc(t.category_label)}${t.learner_name ? ` · ${esc(t.learner_name)}` : ''}${!t.is_mine && t.reporter_name ? ` · from ${esc(t.reporter_name)}` : ''}</div>
          <div class="small ${t.overdue ? 'text-danger fw-semibold' : 'text-muted'}">${t.overdue ? 'Past response time' : `Opened ${when(t.created_at)}`}${t.assigned_user_name || t.assigned_department_name ? ` · ${esc(t.assigned_user_name || t.assigned_department_name)}` : ''}</div>
        </button>`).join('');
    },

    statusLabel(t) {
      if (t.status === 'waiting_on_reporter' && !t.is_mine) return 'Waiting for the reporter';
      return t.status_label;
    },

    async open(id) {
      const panel = this.$('tkDetail');
      panel.innerHTML = '<div class="card-body text-muted">Loading…</div>';
      try {
        this.current = unwrap(await call(`/tickets/ticket/${id}`));
        this.renderDetail();
        this.renderList();
        if (window.matchMedia('(max-width: 991px)').matches) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
      } catch (e) {
        panel.innerHTML = `<div class="card-body text-danger">${esc(e.message || 'The ticket could not be opened.')}</div>`;
      }
    },

    renderDetail() {
      const t = this.current; const c = t.can || {};
      const facts = [
        ['About', t.category_label],
        ['Goes to', t.queue === 'class' && t.class_teacher_name ? `Class teacher (${t.class_teacher_name})` : t.queue_label],
        t.learner_name ? ['Learner', `${t.learner_name}${t.learner_class ? `, ${t.learner_class}` : ''}`] : null,
        t.location ? ['Where', t.location] : null,
        t.occurred_at ? ['When it happened', when(t.occurred_at)] : null,
        ['Opened by', `${t.is_mine ? 'You' : t.reporter_name}${t.reporter_type === 'parent' ? ' (parent)' : ''}, ${when(t.created_at)}`],
        ['Assigned to', [t.assigned_user_name, t.assigned_department_name].filter(Boolean).join(' / ') || 'Not yet assigned'],
        c.handle && t.due_at && ['open', 'assigned', 'in_progress'].includes(t.status) ? ['Respond by', `${when(t.due_at)}${t.overdue ? ' (late)' : ''}`] : null,
      ].filter(Boolean);
      const events = (t.events || []).map((e) => this.eventHtml(e)).join('');
      const people = (this.meta.assignees || []).map((p) => `<option value="${p.id}" ${p.id === t.assigned_user_id ? 'selected' : ''}>${esc(p.label)}</option>`).join('');
      const depts = (this.meta.departments || []).map((d) => `<option value="${d.id}" ${d.id === t.assigned_department_id ? 'selected' : ''}>${esc(d.name)}</option>`).join('');
      this.$('tkDetail').innerHTML = `
        <div class="card-body">
          <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
            <div><span class="tk-no">${esc(t.ticket_no)}</span><h2 class="h5 mb-0">${esc(t.title)}</h2></div>
            <div><span class="badge bg-${PRIORITY_TONE[t.priority] || 'secondary'}">${esc(t.priority_label)}</span> <span class="badge bg-${STATUS_TONE[t.status] || 'secondary'}">${esc(this.statusLabel(t))}</span>${t.escalation_level ? ' <span class="badge bg-danger">Escalated</span>' : ''}</div>
          </div>
          <p class="tk-body mb-3">${esc(t.description)}</p>
          <dl class="tk-facts small mb-3">${facts.map(([k, v]) => `<dt>${esc(k)}</dt><dd>${esc(v)}</dd>`).join('')}</dl>
          ${t.resolution && ['resolved', 'closed'].includes(t.status) ? `<div class="alert alert-success small"><strong>Solution${t.resolved_by_name ? ` from ${esc(t.resolved_by_name)}` : ''}:</strong><div class="tk-body">${esc(t.resolution)}</div></div>` : ''}
          ${t.status === 'waiting_on_reporter' && t.is_mine ? '<div class="alert alert-warning small mb-3">The school needs your reply before it can continue. Answer below.</div>' : ''}
          <div class="d-flex flex-wrap gap-2 mb-3">
            ${c.reopen ? '<button class="btn btn-sm btn-outline-danger" type="button" data-act="reopen">Not solved: reopen</button>' : ''}
            ${c.close ? `<button class="btn btn-sm btn-success" type="button" data-act="close">${t.is_mine ? 'Yes, it is solved' : 'Close ticket'}</button>` : ''}
            ${c.cancel ? '<button class="btn btn-sm btn-outline-secondary" type="button" data-act="cancel">Withdraw ticket</button>' : ''}
            ${c.status && t.status !== 'in_progress' ? '<button class="btn btn-sm btn-outline-primary" type="button" data-act="progress">Mark as being worked on</button>' : ''}
          </div>

          ${c.assign ? `
          <details class="mb-3" ${t.status === 'open' ? 'open' : ''}><summary class="fw-semibold">Assign</summary>
            <form class="row g-2 mt-1" data-form="assign">
              <div class="col-md-6"><label class="form-label small" for="tkAssignUser">To a person</label><select class="form-select form-select-sm" id="tkAssignUser"><option value="">Nobody in particular</option>${people}</select></div>
              <div class="col-md-6"><label class="form-label small" for="tkAssignDept">And/or a department</label><select class="form-select form-select-sm" id="tkAssignDept"><option value="">No department</option>${depts}</select></div>
              <div class="col-12"><label class="form-label small" for="tkAssignNote">Instruction (the reporter sees this)</label><input class="form-control form-control-sm" id="tkAssignNote" placeholder="For example: please check the kitchen store and report back"></div>
              <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Assign</button></div>
            </form></details>` : ''}

          ${c.resolve ? `
          <details class="mb-3"><summary class="fw-semibold">Resolve with the solution</summary>
            <form class="mt-1" data-form="resolve">
              <label class="form-label small" for="tkResolution">What was done (the reporter sees this)</label>
              <textarea class="form-control form-control-sm mb-2" id="tkResolution" rows="3" required></textarea>
              <button class="btn btn-sm btn-success" type="submit">Mark resolved</button>
            </form></details>` : ''}

          <h3 class="h6 mt-4">History</h3>
          <ol class="tk-timeline mb-3">${events}</ol>

          ${c.reply ? `
          <form data-form="reply">
            <label class="form-label fw-semibold" for="tkReply">${t.is_mine ? 'Add information or reply' : 'Reply'}</label>
            <textarea class="form-control mb-2" id="tkReply" rows="3" required></textarea>
            <div class="d-flex flex-wrap align-items-center gap-3">
              <button class="btn btn-primary btn-sm" type="submit">Send</button>
              ${c.note ? '<div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="tkInternal"><label class="form-check-label small" for="tkInternal">Internal note (only the people handling the ticket see it)</label></div>' : ''}
              ${c.status && !t.is_mine ? '<div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="tkAsk"><label class="form-check-label small" for="tkAsk">This asks the reporter for information</label></div>' : ''}
            </div>
          </form>` : ''}
        </div>`;
    },

    eventHtml(e) {
      const who = e.is_me ? 'You' : e.actor_name;
      const text = {
        created: 'opened the ticket', reply: 'replied', note: 'added an internal note',
        assigned: `assigned it to ${e.meta?.label || 'someone'}`, status: this.statusText(e.to_status),
        resolved: 'resolved it', reopened: 'reopened it', closed: 'closed it', cancelled: 'withdrew it', escalated: 'escalated it',
      }[e.event_type] || e.event_type;
      const body = e.body ? `<div class="${e.visibility === 'internal' ? 'tk-note' : ''} tk-body mt-1">${esc(e.body)}</div>` : '';
      return `<li class="ev-${esc(e.event_type)}"><div class="small"><strong>${esc(who)}</strong> ${esc(text)} <span class="text-muted">${when(e.created_at)}</span>${e.visibility === 'internal' ? ' <span class="badge bg-warning text-dark">Internal</span>' : ''}</div>${body}</li>`;
    },

    statusText(s) {
      return { in_progress: 'started working on it', waiting_on_reporter: 'asked the reporter for information', assigned: 'assigned it', open: 'reopened it' }[s] || 'changed the status';
    },

    async onDetailClick(e) {
      const b = e.target.closest('[data-act]'); if (!b || !this.current) return;
      const id = this.current.id; const act = b.dataset.act;
      try {
        if (act === 'progress') await call(`/tickets/${id}/status`, 'POST', { status: 'in_progress' });
        if (act === 'close') await call(`/tickets/${id}/close`, 'POST', {});
        if (act === 'reopen' || act === 'cancel') {
          const reason = window.prompt(act === 'reopen' ? 'What is still not solved?' : 'Why are you withdrawing this ticket? (optional)');
          if (reason === null) return;
          if (act === 'reopen' && !reason.trim()) return notify('Say what is still not solved.', 'error');
          await call(`/tickets/${id}/${act}`, 'POST', { reason });
        }
        notify({ progress: 'Marked as being worked on.', close: 'Ticket closed.', reopen: 'Ticket reopened.', cancel: 'Ticket withdrawn.' }[act], 'success');
        await this.refresh();
      } catch (err) { notify(err.message, 'error'); }
    },

    async onDetailSubmit(e) {
      const f = e.target.closest('[data-form]'); if (!f || !this.current) return;
      e.preventDefault();
      const id = this.current.id;
      try {
        if (f.dataset.form === 'reply') {
          const body = this.$('tkReply').value.trim();
          if (!body) return notify('Write your reply.', 'error');
          const internal = this.$('tkInternal')?.checked;
          if (this.$('tkAsk')?.checked && !internal) await call(`/tickets/${id}/status`, 'POST', { status: 'waiting_on_reporter', note: body });
          else await call(`/tickets/${id}/reply`, 'POST', { body, internal: internal ? 1 : 0 });
          notify(internal ? 'Note added.' : 'Reply sent.', 'success');
        }
        if (f.dataset.form === 'assign') {
          const user = this.$('tkAssignUser').value; const dept = this.$('tkAssignDept').value;
          if (!user && !dept) return notify('Choose a person or a department.', 'error');
          await call(`/tickets/${id}/assign`, 'POST', { user_id: user || null, department_id: dept || null, note: this.$('tkAssignNote').value.trim() });
          notify('Ticket assigned. They have been notified.', 'success');
        }
        if (f.dataset.form === 'resolve') {
          const resolution = this.$('tkResolution').value.trim();
          if (resolution.length < 5) return notify('Write the solution or what was done.', 'error');
          await call(`/tickets/${id}/resolve`, 'POST', { resolution });
          notify('Ticket resolved. The reporter has been told.', 'success');
        }
        await this.refresh();
      } catch (err) { notify(err.message, 'error'); }
    },

    async refresh() {
      const id = this.current?.id;
      await this.load();
      if (id) await this.open(id);
    },

    // ── Create ──
    openCreate() {
      this.$('tkForm').reset();
      this.$('tkLearnerId').value = '';
      this.$('tkLearnerChosen').textContent = '';
      this.$('tkLearnerResults').innerHTML = '';
      ['tkFormBody', 'tkFormFoot'].forEach((id) => { this.$(id).hidden = false; });
      ['tkDone', 'tkDoneFoot'].forEach((id) => { this.$(id).hidden = true; });
      this.onCategory();
      bootstrap.Modal.getOrCreateInstance(this.$('ticketModal')).show();
    },

    category() { return (this.meta?.categories || []).find((c) => c.code === this.$('tkCategory').value) || null; },

    onCategory() {
      const c = this.category();
      this.$('tkGoesTo').textContent = c ? `This goes to ${c.goes_to}.` : '';
      this.$('tkEmergencyHint').hidden = !(c && c.priority === 'emergency');
      const learner = c ? c.learner : 'none';
      this.$('tkLearnerWrap').hidden = learner === 'none';
      this.$('tkLearnerReq').hidden = learner !== 'required';
      if (!this.parent) this.$('tkPriorityWrap').hidden = Boolean(c && c.priority === 'emergency');
      if (this.parent && learner !== 'none') this.showChildren();
    },

    showChildren() {
      const kids = this.meta.learners || [];
      this.$('tkLearnerSearch').hidden = true;
      this.$('tkLearnerResults').innerHTML = kids.length
        ? kids.map((k) => `<button type="button" class="list-group-item list-group-item-action ${String(k.id) === this.$('tkLearnerId').value ? 'active' : ''}" data-learner="${k.id}">${esc(k.label)}</button>`).join('')
        : '<div class="small text-muted">No children are linked to your account.</div>';
      if (kids.length === 1 && !this.$('tkLearnerId').value) {
        this.$('tkLearnerId').value = kids[0].id;
        this.$('tkLearnerChosen').textContent = `Chosen: ${kids[0].label}`;
      }
    },

    searchLearners() {
      clearTimeout(this.learnerTimer);
      const q = this.$('tkLearnerSearch').value.trim();
      this.$('tkLearnerId').value = '';
      this.$('tkLearnerChosen').textContent = '';
      if (q.length < 2) { this.$('tkLearnerResults').innerHTML = ''; return; }
      this.learnerTimer = setTimeout(async () => {
        try {
          const d = unwrap(await call('/tickets/learners', 'GET', null, { q }));
          const rows = d.learners || [];
          this.$('tkLearnerResults').innerHTML = rows.length
            ? rows.map((r) => `<button type="button" class="list-group-item list-group-item-action py-1 small" data-learner="${r.id}">${esc(r.label)}</button>`).join('')
            : '<div class="small text-muted">No learner matches.</div>';
        } catch (e) { this.$('tkLearnerResults').innerHTML = `<div class="small text-danger">${esc(e.message)}</div>`; }
      }, 250);
    },

    async create() {
      const c = this.category();
      if (!c) return notify('Choose what the ticket is about.', 'error');
      const body = {
        category: c.code, title: this.$('tkTitle').value.trim(), description: this.$('tkDesc').value.trim(),
        location: this.$('tkLocation').value.trim() || null, occurred_at: this.$('tkWhen').value || null,
        student_id: this.$('tkLearnerId').value || null, priority: this.parent ? null : (this.$('tkNewPriority').value || null),
      };
      if (!body.title) return notify('Give the ticket a short title.', 'error');
      if (body.description.length < 5) return notify('Describe what happened.', 'error');
      if (c.learner === 'required' && !body.student_id) return notify('Choose the learner this is about.', 'error');
      const btn = this.$('tkSubmit'); btn.disabled = true;
      try {
        const d = unwrap(await call('/tickets/create', 'POST', body));
        this.lastCreated = d.id;
        this.$('tkDoneNo').textContent = d.ticket_no;
        this.$('tkDoneTo').textContent = `It has gone to ${d.goes_to}. You will be notified when someone replies. Quote this number if you call the school.`;
        ['tkFormBody', 'tkFormFoot'].forEach((id) => { this.$(id).hidden = true; });
        ['tkDone', 'tkDoneFoot'].forEach((id) => { this.$(id).hidden = false; });
        this.view = 'mine'; this.renderViews();
        await this.load();
      } catch (e) { notify(e.message, 'error'); } finally { btn.disabled = false; }
    },

    // ── Export ──
    rows() {
      return this.tickets.map((t) => [t.ticket_no, t.title, t.category_label, t.learner_name, t.priority_label, t.status_label, t.queue_label, [t.assigned_user_name, t.assigned_department_name].filter(Boolean).join(' / '), t.reporter_name, t.created_at, t.resolved_at || '']);
    },
    async exportCsv() {
      const cell = (v) => { const s = String(v ?? ''); return /[",\r\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };
      const csv = [['Ticket', 'Title', 'About', 'Learner', 'Priority', 'Status', 'Goes to', 'Assigned to', 'Opened by', 'Opened', 'Resolved'], ...this.rows()].map((r) => r.map(cell).join(',')).join('\r\n');
      try {
        if (window.KingswayFileLifecycle?.exportText) await window.KingswayFileLifecycle.exportText('﻿' + csv, 'tickets.csv', 'text/csv;charset=utf-8');
        else { const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv' })); a.download = 'tickets.csv'; a.click(); URL.revokeObjectURL(a.href); }
      } catch (e) { notify(e.message || 'Export failed', 'error'); }
    },
    fillPrint() {
      this.$('tkPrintBody').innerHTML = this.tickets.map((t) => `<tr><td>${esc(t.ticket_no)}</td><td>${esc(t.title)}</td><td>${esc(t.category_label)}</td><td>${esc(t.priority_label)}</td><td>${esc(t.status_label)}</td><td>${esc(t.queue_label)}</td><td>${esc([t.assigned_user_name, t.assigned_department_name].filter(Boolean).join(' / '))}</td><td>${when(t.created_at)}</td></tr>`).join('');
    },
  };

  window.IncidentTicketDesk = Desk;
  // The parent portal starts the desk itself once the parent's sign-in is checked.
  const auto = () => { const r = document.getElementById('ticketsPage'); if (r && r.dataset.mode !== 'parent') Desk.init(); };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', auto);
  else auto();
})();
