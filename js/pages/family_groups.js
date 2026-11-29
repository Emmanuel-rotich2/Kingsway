/**
 * Family Groups — households.
 *
 * A household is one family: its parents sign in to the parent portal as one
 * account (any of their phones + the household password + a code to the phone
 * typed) and every parent sees every child. The School Administrator arranges
 * households here; what is arranged here always wins over the automatic
 * shared-phone grouping. Phone number changes asked for in the portal are
 * approved or declined on the second tab.
 *
 * All HTTP goes through API.callAPI (js/api.js). Filters load on change.
 */
const FamilyGroupsController = {
  state: { households: [], current: null, newParents: new Map(), newLearners: new Map() },

  async init() {
    await window.AuthContext?.ready();
    if (!window.AuthContext?.isAuthenticated()) {
      window.location.href = (window.APP_BASE || "") + "/index.php";
      return;
    }
    this.$ = (id) => document.getElementById(id);
    this.modal = new bootstrap.Modal(this.$("hhModal"));
    this.newModal = new bootstrap.Modal(this.$("hhNewModal"));
    this.bind();
    await Promise.all([this.loadHouseholds(), this.loadRequests()]);
  },

  bind() {
    const reload = this.debounce(() => this.loadHouseholds(), 300);
    this.$("hhSearch").addEventListener("input", reload);
    this.$("hhShape").addEventListener("change", () => this.loadHouseholds());
    this.$("hhPortal").addEventListener("change", () => this.loadHouseholds());
    this.$("reqStatus").addEventListener("change", () => this.loadRequests());
    this.$("hhExportBtn").addEventListener("click", () => this.exportCsv());
    this.$("hhPrintBtn").addEventListener("click", () => this.print());
    this.$("hhNewBtn").addEventListener("click", () => this.openNew());
    this.$("hhNewForm").addEventListener("submit", (e) => this.createHousehold(e));

    this.$("hhBody").addEventListener("click", (e) => {
      const b = e.target.closest("[data-manage]");
      if (b) this.openHousehold(Number(b.dataset.manage));
    });
    this.$("reqBody").addEventListener("click", (e) => {
      const a = e.target.closest("[data-approve]");
      const r = e.target.closest("[data-reject]");
      const h = e.target.closest("[data-open-household]");
      if (a) this.decide(Number(a.dataset.approve), true);
      if (r) this.decide(Number(r.dataset.reject), false);
      if (h) this.openHousehold(Number(h.dataset.openHousehold));
    });
    this.$("hhModalBody").addEventListener("click", (e) => this.onModalClick(e));
    this.$("hhModalBody").addEventListener("submit", (e) => this.onModalSubmit(e));
    this.$("hhModalBody").addEventListener("input", this.debounce((e) => this.onModalSearch(e), 300));

    this.bindPicker("hhNewParentSearch", "hhNewParentResults", "parent", (item) => {
      this.state.newParents.set(item.parent_id, item);
      this.renderNewChips();
    });
    this.bindPicker("hhNewLearnerSearch", "hhNewLearnerResults", "learner", (item) => {
      this.state.newLearners.set(item.student_id, item);
      this.renderNewChips();
    });
    ["hhNewParents", "hhNewLearners"].forEach((id) =>
      this.$(id).addEventListener("click", (e) => {
        const x = e.target.closest("[data-unpick]");
        if (!x) return;
        const [kind, val] = x.dataset.unpick.split(":");
        (kind === "p" ? this.state.newParents : this.state.newLearners).delete(Number(val));
        this.renderNewChips();
      })
    );
  },

  // ------------------------------------------------------------ helpers
  async api(endpoint, method = "GET", data = null) {
    const r = await API.callAPI(endpoint, method, data);
    return r && r.success !== undefined && r.data !== undefined ? r.data : r;
  },
  esc(v) {
    return String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" })[c]);
  },
  local(p) {
    const d = String(p || "").replace(/\D/g, "");
    return d.startsWith("254") ? "0" + d.slice(3) : d;
  },
  debounce(fn, ms) {
    let t;
    return (...a) => { clearTimeout(t); t = setTimeout(() => fn.apply(this, a), ms); };
  },
  notify(msg, type = "success") {
    if (typeof showNotification === "function") showNotification(msg, type);
    else window.API?.showNotification?.(msg, type);
  },
  showError(id, msg) {
    const el = this.$(id);
    if (!el) return;
    el.textContent = msg || "";
    el.classList.toggle("d-none", !msg);
  },

  // ------------------------------------------------------------ list
  async loadHouseholds() {
    const q = new URLSearchParams({
      search: this.$("hhSearch").value.trim(),
      shape: this.$("hhShape").value,
      portal: this.$("hhPortal").value,
    });
    try {
      this.showError("hhError", "");
      const d = await this.api(`/households/list?${q}`);
      this.state.households = d.households || [];
      Object.entries(d.stats || {}).forEach(([k, v]) => {
        const el = document.querySelector(`#hhStats [data-stat="${k}"]`);
        if (el) el.textContent = Number(v).toLocaleString();
      });
      this.renderHouseholds();
    } catch (e) {
      this.showError("hhError", e.message || "Households could not be loaded.");
    }
  },

  renderHouseholds() {
    const rows = this.state.households;
    this.$("hhCount").textContent = `${rows.length} household${rows.length === 1 ? "" : "s"} shown`;
    if (!rows.length) {
      this.$("hhBody").innerHTML = '<tr><td colspan="5" class="text-muted">No household matches.</td></tr>';
      return;
    }
    this.$("hhBody").innerHTML = rows.map((h) => `
      <tr>
        <td><span class="fw-semibold">${this.esc(h.name)}</span>
          ${h.pending_requests ? `<span class="badge text-bg-warning ms-1">${h.pending_requests} phone request</span>` : ""}
          ${h.managed ? '<br><small class="text-muted">arranged by the school</small>' : ""}</td>
        <td>${h.parents.map((p) => `<div>${this.esc(p.name || "Parent")}${p.account_holder ? ' <span class="badge text-bg-light border">account</span>' : ""}
          <small class="text-muted">${this.esc(p.phones.map((x) => this.local(x)).join(", ") || "no phone")}</small></div>`).join("")}</td>
        <td>${h.learners.length ? h.learners.map((l) => `<div>${this.esc(l.name)} <small class="text-muted">${this.esc(l.admission_no)}</small></div>`).join("") : '<span class="text-muted">none</span>'}</td>
        <td>${!h.portal_enabled ? '<span class="badge text-bg-secondary">Off</span>' : h.has_account ? '<span class="badge text-bg-success">On</span>' : '<span class="badge text-bg-success">On</span> <span class="small text-muted d-block">no password yet</span>'}</td>
        <td class="d-print-none"><button type="button" class="btn btn-sm btn-outline-success" data-manage="${h.id}"><i class="bi bi-gear me-1"></i>Manage</button></td>
      </tr>`).join("");
  },

  exportCsv() {
    if (window.AuthContext?.canExport && !window.AuthContext.canExport("students")) {
      return this.notify("You do not have permission to export family data.", "error");
    }
    const cell = (v) => `"${String(v ?? "").replace(/"/g, '""')}"`;
    const lines = [["Household", "Parents", "Phones", "Children", "Admission numbers", "Portal"].map(cell).join(",")];
    this.state.households.forEach((h) => {
      lines.push([
        h.name,
        h.parents.map((p) => p.name).join("; "),
        h.parents.map((p) => p.phones.map((x) => this.local(x)).join(" / ")).join("; "),
        h.learners.map((l) => l.name).join("; "),
        h.learners.map((l) => l.admission_no).join("; "),
        !h.portal_enabled ? "Off" : h.has_account ? "On" : "On (no password yet)",
      ].map(cell).join(","));
    });
    window.KingswayFileLifecycle.exportText(lines.join("\n"), "family_households.csv", "text/csv;charset=utf-8;");
  },

  print() {
    if (window.AuthContext?.canPrint && !window.AuthContext.canPrint("students")) {
      return this.notify("You do not have permission to print family data.", "error");
    }
    window.print();
  },

  // ------------------------------------------------------------ manage
  async openHousehold(id) {
    this.showError("hhModalError", "");
    this.$("hhModalBody").innerHTML = '<p class="text-muted">Loading…</p>';
    this.modal.show();
    try {
      this.state.current = await this.api(`/households/${id}/detail`);
      this.renderHousehold();
    } catch (e) {
      this.showError("hhModalError", e.message || "The household could not be loaded.");
    }
  },

  renderHousehold() {
    const h = this.state.current;
    this.$("hhModalTitle").textContent = h.name;
    const parents = h.parents.map((p) => `
      <li class="list-group-item d-flex justify-content-between align-items-start gap-2">
        <div><span class="fw-semibold">${this.esc(p.name || "Parent")}</span>
          ${p.account_holder ? '<span class="badge text-bg-light border ms-1">holds the account</span>' : ""}
          <br><small class="text-muted">${this.esc(p.phones.map((x) => this.local(x)).join(", ") || "no phone")}${p.email ? " · " + this.esc(p.email) : ""}</small></div>
        ${h.parents.length > 1 ? `<button type="button" class="btn btn-sm btn-outline-danger" data-remove-parent="${p.parent_id}" title="Gives this parent a household of their own; they stop seeing these children">Take out</button>` : ""}
      </li>`).join("");
    const learners = h.learners.map((l) => `
      <li class="list-group-item d-flex justify-content-between align-items-center">
        <span>${this.esc(l.name)} <small class="text-muted">${this.esc(l.admission_no)}</small></span>
        <button type="button" class="btn btn-sm btn-outline-danger" data-remove-learner="${l.student_id}" title="Every parent of this household stops seeing this learner">Remove</button>
      </li>`).join("") || '<li class="list-group-item text-muted">No learner yet.</li>';
    const holderOptions = h.parents.map((p) => `<option value="${p.parent_id}" ${p.account_holder ? "selected" : ""}>${this.esc(p.name || "Parent")}</option>`).join("");
    const signIns = (h.sign_ins || []).map((s) => `<tr>
        <td>${this.esc(String(s.signed_in_at || "").slice(0, 16))}</td>
        <td>${s.parent_name ? this.esc(s.parent_name) : '<span class="text-muted">did not choose</span>'}</td>
        <td>${this.esc(s.signed_in_with || "username")}</td>
        <td>${this.esc(s.how)}</td>
        <td><small class="text-muted">${this.esc(s.ip_address || "")}</small></td></tr>`).join("")
      || '<tr><td colspan="5" class="text-muted">No sign-in yet.</td></tr>';
    const reqs = (h.requests || []).map((r) => `<li class="list-group-item small">${this.esc(String(r.created_at || "").slice(0, 16))} · ${this.esc(r.parent_name)}: ${this.esc(this.local(r.current_phone) || "none")} → ${this.esc(this.local(r.requested_phone))} · <strong>${this.esc(r.status)}</strong>${r.decision_note ? " · " + this.esc(r.decision_note) : ""}</li>`).join("")
      || '<li class="list-group-item small text-muted">None.</li>';

    this.$("hhModalBody").innerHTML = `
      <form class="row g-2 align-items-end mb-4" data-form="rename">
        <div class="col-md-8"><label class="form-label" for="hhRename">Household name</label>
          <input class="form-control" id="hhRename" value="${this.esc(h.name)}" maxlength="120" required></div>
        <div class="col-md-4"><button class="btn btn-outline-success w-100" type="submit">Rename</button></div>
      </form>
      <div class="row g-4">
        <div class="col-lg-6">
          <h3 class="h6">Parents (${h.parents.length})</h3>
          <ul class="list-group mb-2">${parents}</ul>
          <label class="form-label small mt-2" for="hhAddParentQ">Add a parent</label>
          <input class="form-control form-control-sm" id="hhAddParentQ" data-search="parent" type="search" placeholder="Name or phone">
          <div class="list-group mt-1" id="hhAddParentResults"></div>
          <p class="small text-muted mt-1">A parent who is the only parent of their household brings its children; otherwise they come alone and stop seeing their old household's children.</p>
        </div>
        <div class="col-lg-6">
          <h3 class="h6">Children (${h.learners.length})</h3>
          <ul class="list-group mb-2">${learners}</ul>
          <label class="form-label small mt-2" for="hhAddLearnerQ">Add a learner</label>
          <input class="form-control form-control-sm" id="hhAddLearnerQ" data-search="learner" type="search" placeholder="Name or admission number">
          <div class="list-group mt-1" id="hhAddLearnerResults"></div>
          <p class="small text-muted mt-1">A learner can be in two households (e.g. separated parents).</p>
        </div>
      </div>
      <hr>
      <div class="row g-4">
        <div class="col-lg-6">
          <h3 class="h6">Parent portal</h3>
          <form data-form="portal" class="row g-2">
            <div class="col-12"><div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" id="hhPortalOn" ${h.portal_enabled ? "checked" : ""}>
              <label class="form-check-label" for="hhPortalOn">Portal access on</label></div></div>
            <div class="col-md-6"><label class="form-label small" for="hhHolder">Account held by</label>
              <select class="form-select form-select-sm" id="hhHolder">${holderOptions}</select></div>
            <div class="col-md-6"><label class="form-label small" for="hhPassword">${h.account_username ? "New password (optional)" : "Temporary password"}</label>
              <input class="form-control form-control-sm" id="hhPassword" type="password" autocomplete="new-password" minlength="8" placeholder="at least 8 characters"></div>
            <div class="col-12"><small class="text-muted">Any parent's phone signs in with this one password; a code is sent to the phone typed. When several parents share that phone they are asked “Who is signing in?”. A temporary password must be changed at first sign-in.${h.account_username ? " Account: " + this.esc(h.account_username) : ""}</small></div>
            <div class="col-12"><button class="btn btn-sm btn-success" type="submit">Save portal settings</button></div>
          </form>
        </div>
        <div class="col-lg-6">
          <h3 class="h6">Merge another household into this one</h3>
          <input class="form-control form-control-sm" id="hhMergeQ" data-search="household" type="search" placeholder="Household, parent or learner name">
          <div class="list-group mt-1" id="hhMergeResults"></div>
          <p class="small text-muted mt-1">Its parents and children join this household and it is removed.</p>
        </div>
      </div>
      <hr>
      <h3 class="h6">Recent portal sign-ins</h3>
      <div class="table-responsive"><table class="table table-sm"><caption class="visually-hidden">Recent sign-ins</caption>
        <thead><tr><th scope="col">When</th><th scope="col">Who</th><th scope="col">Signed in with</th><th scope="col">How we know</th><th scope="col">From</th></tr></thead>
        <tbody>${signIns}</tbody></table></div>
      <h3 class="h6">Phone number requests</h3>
      <ul class="list-group">${reqs}</ul>`;
  },

  async act(endpoint, body, okMsg) {
    this.showError("hhModalError", "");
    try {
      this.state.current = await this.api(endpoint, "POST", body);
      this.renderHousehold();
      this.notify(okMsg);
      this.loadHouseholds();
      this.loadRequests();
    } catch (e) {
      this.showError("hhModalError", e.message || "That could not be done.");
    }
  },

  async onModalClick(e) {
    const h = this.state.current;
    if (!h) return;
    const rp = e.target.closest("[data-remove-parent]");
    const rl = e.target.closest("[data-remove-learner]");
    const add = e.target.closest("[data-pick]");
    if (rp) {
      const p = h.parents.find((x) => x.parent_id === Number(rp.dataset.removeParent));
      if (!(await window.confirmAction("Take out parent", `${p?.name || "This parent"} gets a household of their own and stops seeing ${h.learners.map((l) => l.name).join(", ") || "these children"}. Continue?`))) return;
      return this.act(`/households/${h.id}/remove-parent`, { parent_id: Number(rp.dataset.removeParent) }, "Parent taken out of the household");
    }
    if (rl) {
      const l = h.learners.find((x) => x.student_id === Number(rl.dataset.removeLearner));
      if (!(await window.confirmAction("Remove learner", `Every parent of ${h.name} stops seeing ${l?.name || "this learner"}. Continue?`))) return;
      return this.act(`/households/${h.id}/remove-learner`, { student_id: Number(rl.dataset.removeLearner) }, "Learner removed from the household");
    }
    if (add) {
      const [kind, id] = add.dataset.pick.split(":");
      if (kind === "parent") return this.act(`/households/${h.id}/add-parent`, { parent_id: Number(id) }, "Parent added");
      if (kind === "learner") return this.act(`/households/${h.id}/add-learner`, { student_id: Number(id) }, "Learner added");
      if (kind === "household") {
        if (!(await window.confirmAction("Merge households", `Merge "${add.dataset.label}" into ${h.name}? Its parents and children join this household.`))) return;
        return this.act(`/households/${h.id}/merge`, { source_id: Number(id) }, "Households merged");
      }
    }
  },

  onModalSubmit(e) {
    e.preventDefault();
    const h = this.state.current;
    const form = e.target.closest("[data-form]");
    if (!h || !form) return;
    if (form.dataset.form === "rename") {
      return this.act(`/households/${h.id}/rename`, { name: this.$("hhRename").value.trim() }, "Renamed");
    }
    if (form.dataset.form === "portal") {
      return this.act(`/households/${h.id}/portal`, {
        enabled: this.$("hhPortalOn").checked,
        holder_parent_id: Number(this.$("hhHolder").value || 0),
        password: this.$("hhPassword").value,
      }, this.$("hhPortalOn").checked ? "Portal access on" : "Portal access off");
    }
  },

  async onModalSearch(e) {
    const input = e.target.closest("[data-search]");
    if (!input) return;
    const kind = input.dataset.search;
    const q = input.value.trim();
    const box = { parent: "hhAddParentResults", learner: "hhAddLearnerResults", household: "hhMergeResults" }[kind];
    const out = this.$(box);
    if (q.length < 2) { out.innerHTML = ""; return; }
    const h = this.state.current;
    try {
      if (kind === "household") {
        const d = await this.api(`/households/list?${new URLSearchParams({ search: q })}`);
        out.innerHTML = (d.households || []).filter((x) => x.id !== h.id).slice(0, 8).map((x) =>
          `<button type="button" class="list-group-item list-group-item-action small" data-pick="household:${x.id}" data-label="${this.esc(x.name)}">
            <strong>${this.esc(x.name)}</strong> · ${this.esc(x.parents.map((p) => p.name).join(", "))} · ${this.esc(x.learners.map((l) => l.name).join(", ") || "no learner")}</button>`).join("")
          || '<div class="list-group-item small text-muted">No match.</div>';
        return;
      }
      const items = await this.api(`/households/search?${new URLSearchParams({ kind, q })}`);
      out.innerHTML = (items || []).map((x) => kind === "parent"
        ? (x.household_id === h.id ? "" : `<button type="button" class="list-group-item list-group-item-action small" data-pick="parent:${x.parent_id}">
            <strong>${this.esc(x.name)}</strong> · ${this.esc(x.phones.map((p) => this.local(p)).join(", ") || "no phone")} · now in ${this.esc(x.household_name || "no household")}</button>`)
        : (h.learners.some((l) => l.student_id === x.student_id) ? "" : `<button type="button" class="list-group-item list-group-item-action small" data-pick="learner:${x.student_id}">
            <strong>${this.esc(x.name)}</strong> ${this.esc(x.admission_no)} · ${this.esc(Object.values(x.households || {}).join(", ") || "no household")}</button>`)
      ).join("") || '<div class="list-group-item small text-muted">No match.</div>';
    } catch (err) {
      out.innerHTML = `<div class="list-group-item small text-danger">${this.esc(err.message || "Search failed")}</div>`;
    }
  },

  // ------------------------------------------------------------ new household
  openNew() {
    this.state.newParents.clear();
    this.state.newLearners.clear();
    this.$("hhNewForm").reset();
    this.$("hhNewParentResults").innerHTML = "";
    this.$("hhNewLearnerResults").innerHTML = "";
    this.renderNewChips();
    this.showError("hhNewError", "");
    this.newModal.show();
  },

  bindPicker(inputId, resultsId, kind, onPick) {
    const input = this.$(inputId);
    const out = this.$(resultsId);
    let items = [];
    input.addEventListener("input", this.debounce(async () => {
      const q = input.value.trim();
      if (q.length < 2) { out.innerHTML = ""; return; }
      try {
        items = (await this.api(`/households/search?${new URLSearchParams({ kind, q })}`)) || [];
        out.innerHTML = items.map((x, i) => `<button type="button" class="list-group-item list-group-item-action small" data-i="${i}">
          <strong>${this.esc(x.name)}</strong> ${kind === "parent"
            ? `· ${this.esc(x.phones.map((p) => this.local(p)).join(", ") || "no phone")} · now in ${this.esc(x.household_name || "no household")}`
            : `${this.esc(x.admission_no)} · ${this.esc(Object.values(x.households || {}).join(", ") || "no household")}`}</button>`).join("")
          || '<div class="list-group-item small text-muted">No match.</div>';
      } catch (e) {
        out.innerHTML = `<div class="list-group-item small text-danger">${this.esc(e.message || "Search failed")}</div>`;
      }
    }, 300));
    out.addEventListener("click", (e) => {
      const b = e.target.closest("[data-i]");
      if (!b) return;
      onPick(items[Number(b.dataset.i)]);
      out.innerHTML = "";
      input.value = "";
    });
  },

  renderNewChips() {
    const chip = (label, key) => `<span class="badge text-bg-light border me-1 mb-1">${this.esc(label)}
      <button type="button" class="btn btn-sm p-0 ms-1" data-unpick="${key}" aria-label="Remove ${this.esc(label)}"><i class="bi bi-x"></i></button></span>`;
    this.$("hhNewParents").innerHTML = [...this.state.newParents.values()].map((p) => chip(p.name, `p:${p.parent_id}`)).join("");
    this.$("hhNewLearners").innerHTML = [...this.state.newLearners.values()].map((l) => chip(`${l.name} ${l.admission_no}`, `l:${l.student_id}`)).join("");
  },

  async createHousehold(e) {
    e.preventDefault();
    this.showError("hhNewError", "");
    try {
      const h = await this.api("/households/create", "POST", {
        name: this.$("hhNewName").value.trim(),
        parent_ids: [...this.state.newParents.keys()],
        student_ids: [...this.state.newLearners.keys()],
      });
      this.newModal.hide();
      this.notify("Household created");
      await this.loadHouseholds();
      this.openHousehold(h.id);
    } catch (err) {
      this.showError("hhNewError", err.message || "The household could not be created.");
    }
  },

  // ------------------------------------------------------------ requests
  async loadRequests() {
    const status = this.$("reqStatus").value;
    try {
      const rows = (await this.api(`/households/phone-requests?${new URLSearchParams({ status })}`)) || [];
      if (status === "pending") {
        const badge = this.$("hhReqBadge");
        badge.textContent = rows.length;
        badge.classList.toggle("d-none", rows.length === 0);
      }
      const label = { pending: "Waiting", approved: "Approved", rejected: "Not approved", cancelled: "Withdrawn" };
      this.$("reqBody").innerHTML = rows.map((r) => `<tr>
        <td>${this.esc(String(r.created_at || "").slice(0, 16))}</td>
        <td><button type="button" class="btn btn-link btn-sm p-0" data-open-household="${r.household_id}">${this.esc(r.household_name)}</button></td>
        <td>${this.esc(r.parent_name)}</td>
        <td>${this.esc(this.local(r.current_phone) || "none")}</td>
        <td class="fw-semibold">${this.esc(this.local(r.requested_phone))}</td>
        <td>${this.esc(r.reason || "")}</td>
        <td>${this.esc(label[r.status] || r.status)}${r.decision_note ? `<br><small class="text-muted">${this.esc(r.decision_note)}</small>` : ""}</td>
        <td>${r.status === "pending"
          ? `<button type="button" class="btn btn-sm btn-success me-1" data-approve="${r.id}">Approve</button><button type="button" class="btn btn-sm btn-outline-danger" data-reject="${r.id}">Decline</button>`
          : `<small class="text-muted">${this.esc(String(r.decided_at || "").slice(0, 16))}</small>`}</td>
      </tr>`).join("") || '<tr><td colspan="8" class="text-muted">No request.</td></tr>';
    } catch (e) {
      this.$("reqBody").innerHTML = `<tr><td colspan="8" class="text-danger">${this.esc(e.message || "Requests could not be loaded.")}</td></tr>`;
    }
  },

  async decide(id, approve) {
    let note = "";
    if (!approve) {
      note = (await window.promptAction("Decline phone change", "Reason sent to the family by SMS")) ?? "";
      if (!String(note).trim()) return;
    } else if (!(await window.confirmAction("Approve phone change", "The parent will sign in with the new number from now on. Approve?"))) {
      return;
    }
    try {
      await this.api(`/households/${id}/${approve ? "approve" : "reject"}-phone-change`, "POST", { note });
      this.notify(approve ? "Phone number updated" : "Request declined");
      await Promise.all([this.loadRequests(), this.loadHouseholds()]);
    } catch (e) {
      this.notify(e.message || "That could not be done.", "error");
    }
  },
};

document.addEventListener("DOMContentLoaded", () => FamilyGroupsController.init());
window.FamilyGroupsController = FamilyGroupsController;
