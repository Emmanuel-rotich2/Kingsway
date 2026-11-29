/**
 * Activities & Participants (Talent Development).
 * Activities grouped by category, filtered by extra-/core-curricular,
 * category, status and search (loads on open and on every filter change: no
 * load buttons). Choosing an activity shows its details and participants, with
 * register (learner search), withdraw, CSV export and print.
 */
const activityParticipantsController = {
  state: { activities: [], categories: [], participants: [], selected: null, curricular: "" },

  API: (method, endpoint, data, params, opts) => window.callAPI(endpoint, method, data, params, opts),

  notify(msg, type = "success") {
    if (window.showNotification) { showNotification(msg, type); return; }
    alert(msg);
  },

  esc(s) { return String(s == null ? "" : s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c])); },

  list(r, key) {
    if (Array.isArray(r)) return r;
    const d = r?.data ?? r;
    if (Array.isArray(d)) return d;
    return d?.[key] || d?.data || [];
  },

  statusBadge(s) {
    return { ongoing: "bg-success", planned: "bg-info text-dark", completed: "bg-secondary", cancelled: "bg-light text-muted border",
      active: "bg-success", pending: "bg-warning text-dark", withdrawn: "bg-secondary" }[s] || "bg-secondary";
  },

  categoryOf(a) {
    return this.state.categories.find((c) => Number(c.id) === Number(a.category_id)) || { name: a.category_name || "Uncategorised", curricular: "extra" };
  },

  async loadReferences() {
    const res = await this.API("GET", "/activities/categories/list", null, {}).catch(() => []);
    this.state.categories = this.list(res, "categories");
    const sel = document.getElementById("apCategory");
    const cats = this.state.categories.filter((c) => c.status !== "inactive" && Number(c.is_active ?? 1) === 1);
    sel.innerHTML = '<option value="">All categories</option>' + cats
      .sort((a, b) => (a.curricular || "").localeCompare(b.curricular || "") || a.name.localeCompare(b.name))
      .map((c) => `<option value="${this.esc(c.id)}">${this.esc(c.name)}${c.curricular === "core" ? " (core)" : ""}</option>`).join("");
  },

  async loadActivities() {
    const box = document.getElementById("apActivities");
    const params = { limit: 500 };
    const cat = document.getElementById("apCategory").value;
    const status = document.getElementById("apActivityStatus").value;
    const search = document.getElementById("apSearch").value.trim();
    if (cat) params.category_id = cat;
    if (status) params.status = status;
    if (search) params.search = search;
    try {
      const res = await this.API("GET", "/activities", null, params);
      let acts = this.list(res, "activities");
      if (this.state.curricular) acts = acts.filter((a) => (this.categoryOf(a).curricular || "extra") === this.state.curricular);
      this.state.activities = acts;
      this.renderActivities();
      const still = this.state.selected && acts.find((a) => Number(a.id) === Number(this.state.selected.id));
      if (still) await this.select(still.id, false);
    } catch (e) {
      box.innerHTML = `<div class="text-danger small p-3">${this.esc(e.message || "Activities could not be loaded")}</div>`;
    }
  },

  renderActivities() {
    const box = document.getElementById("apActivities");
    const acts = this.state.activities;
    document.getElementById("apActivityCount").textContent = acts.length;
    if (!acts.length) {
      box.innerHTML = '<div class="text-muted small p-3 text-center">No activities match. <a href="?route=create_activity">Create one</a>.</div>';
      return;
    }
    const groups = {};
    acts.forEach((a) => { const c = this.categoryOf(a); (groups[c.name] ||= { cat: c, items: [] }).items.push(a); });
    box.innerHTML = Object.keys(groups).sort().map((name) => {
      const g = groups[name];
      return `<div class="list-group-item bg-light small fw-semibold py-1">${this.esc(name)}
          <span class="badge ${g.cat.curricular === "core" ? "bg-primary" : "bg-secondary"} ms-1">${g.cat.curricular === "core" ? "Core-curricular" : "Extra-curricular"}</span></div>` +
        g.items.map((a) => {
          const active = Number(a.active_participants || 0);
          const cap = Number(a.max_participants || 0);
          const isSel = this.state.selected && Number(this.state.selected.id) === Number(a.id);
          return `<button type="button" class="list-group-item list-group-item-action ${isSel ? "active" : ""}" data-kw-onclick="activityParticipantsController.select(${Number(a.id)})">
              <div class="d-flex justify-content-between align-items-center">
                <span class="fw-semibold">${this.esc(a.title)}</span>
                <span class="badge ${this.statusBadge(a.status)}">${this.esc(a.status || "")}</span>
              </div>
              <div class="small ${isSel ? "" : "text-muted"}">${active} participant${active === 1 ? "" : "s"}${cap ? ` of ${cap}` : ""}${a.start_date ? " · " + this.esc(a.start_date) : ""}${a.end_date ? " – " + this.esc(a.end_date) : ""}</div>
            </button>`;
        }).join("");
    }).join("");
  },

  async select(id, rerender = true) {
    const a = this.state.activities.find((x) => Number(x.id) === Number(id));
    if (!a) return;
    this.state.selected = a;
    if (rerender) this.renderActivities();
    const detail = document.getElementById("apDetail");
    detail.innerHTML = '<div class="text-center text-muted small py-4"><div class="spinner-border spinner-border-sm me-2"></div>Loading participants…</div>';
    try {
      const res = await this.API("GET", "/activities/participants/list", null, { activity_id: id, limit: 500 }, { silent: true });
      this.state.participants = this.list(res, "participants");
    } catch (e) {
      this.state.participants = [];
    }
    this.renderDetail();
  },

  renderDetail() {
    const a = this.state.selected;
    const c = this.categoryOf(a);
    const parts = this.state.participants;
    const active = parts.filter((p) => p.status === "active").length;
    const rows = parts.map((p) => `<tr>
        <td>${this.esc(p.admission_no || "—")}</td>
        <td class="fw-semibold">${this.esc(`${p.first_name || ""} ${p.last_name || ""}`.trim() || "—")}</td>
        <td>${this.esc(p.class_name || "—")}</td>
        <td>${this.esc(p.role || "Member")}</td>
        <td>${this.esc((p.joined_at || "").slice(0, 10))}</td>
        <td><span class="badge ${this.statusBadge(p.status)}">${this.esc(p.status || "")}</span></td>
        <td class="text-end d-print-none">${p.status === "active" ? `<button class="btn btn-sm btn-outline-secondary" data-year-write data-kw-onclick="activityParticipantsController.withdraw(${Number(p.id)})">Withdraw</button>` : ""}</td>
      </tr>`).join("");
    document.getElementById("apDetail").innerHTML = `
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
        <div>
          <h5 class="fw-bold mb-1">${this.esc(a.title)}</h5>
          <div class="small text-muted">${this.esc(c.name)} · <span class="badge ${c.curricular === "core" ? "bg-primary" : "bg-secondary"}">${c.curricular === "core" ? "Core-curricular" : "Extra-curricular"}</span>
            · <span class="badge ${this.statusBadge(a.status)}">${this.esc(a.status || "")}</span>
            ${a.start_date ? " · " + this.esc(a.start_date) : ""}${a.end_date ? " – " + this.esc(a.end_date) : ""}</div>
          ${a.description ? `<p class="small mb-0 mt-1">${this.esc(a.description)}</p>` : ""}
        </div>
        <div class="d-flex gap-2 d-print-none">
          <button class="btn btn-sm btn-outline-secondary" data-kw-onclick="activityParticipantsController.exportCsv()"><i class="bi bi-filetype-csv me-1"></i>CSV</button>
          <button class="btn btn-sm btn-outline-secondary" data-kw-onclick="activityParticipantsController.print()"><i class="bi bi-printer me-1"></i>Print</button>
        </div>
      </div>
      <div class="small mb-3"><strong>${active}</strong> taking part${a.max_participants ? ` of ${Number(a.max_participants)} places` : ""} · ${parts.length - active} withdrawn / other</div>

      <form class="row g-2 align-items-end mb-3 d-print-none" id="apRegisterForm" autocomplete="off">
        <div class="col-md-6 position-relative">
          <label class="form-label small mb-1">Add a learner</label>
          <input type="search" class="form-control form-control-sm" id="apStudentSearch" placeholder="Name or admission number">
          <div class="list-group position-absolute w-100 shadow-sm" id="apStudentResults" style="z-index: 20;"></div>
          <input type="hidden" id="apStudentId">
        </div>
        <div class="col-md-3">
          <label class="form-label small mb-1">Role</label>
          <input type="text" class="form-control form-control-sm" id="apRole" placeholder="Member, Captain…">
        </div>
        <div class="col-md-3"><button class="btn btn-sm btn-success w-100" type="submit" id="apRegisterBtn" data-year-write><i class="bi bi-person-plus me-1"></i>Register</button></div>
      </form>

      <div class="table-responsive" id="apPrintArea">
        <table class="table table-sm table-hover align-middle small mb-0">
          <thead class="table-light"><tr><th>Adm no</th><th>Learner</th><th>Class</th><th>Role</th><th>Joined</th><th>Status</th><th class="d-print-none"></th></tr></thead>
          <tbody>${rows || '<tr><td colspan="7" class="text-center text-muted py-3">No participants yet.</td></tr>'}</tbody>
        </table>
      </div>`;
    this.bindRegister();
  },

  bindRegister() {
    const input = document.getElementById("apStudentSearch");
    const results = document.getElementById("apStudentResults");
    let timer = null;
    input?.addEventListener("input", () => {
      document.getElementById("apStudentId").value = "";
      clearTimeout(timer);
      const q = input.value.trim();
      if (q.length < 2) { results.innerHTML = ""; return; }
      timer = setTimeout(async () => {
        const res = await window.API.students.getAll({ search: q, limit: 15 }).catch(() => ({ data: [] }));
        const list = res?.data || [];
        results.innerHTML = list.length
          ? list.map((s) => {
              const id = s.id ?? s.student_id;
              const name = s.student_name || s.full_name || `${s.first_name || ""} ${s.last_name || ""}`.trim();
              return `<button type="button" class="list-group-item list-group-item-action small py-1" data-id="${this.esc(id)}" data-name="${this.esc(name)}">${this.esc(name)} <span class="text-muted">${this.esc(s.admission_no || "")}${s.class_name ? " · " + this.esc(s.class_name) : ""}</span></button>`;
            }).join("")
          : '<div class="list-group-item small text-muted py-1">No learner found</div>';
      }, 250);
    });
    results?.addEventListener("click", (e) => {
      const b = e.target.closest("button[data-id]");
      if (!b) return;
      document.getElementById("apStudentId").value = b.dataset.id;
      input.value = b.dataset.name;
      results.innerHTML = "";
    });
    document.getElementById("apRegisterForm")?.addEventListener("submit", (e) => this.register(e));
  },

  async register(event) {
    event.preventDefault();
    const studentId = parseInt(document.getElementById("apStudentId").value, 10) || 0;
    if (!studentId) { this.notify("Search for the learner and choose them from the list.", "danger"); return; }
    const btn = document.getElementById("apRegisterBtn");
    btn.disabled = true;
    try {
      const r = await this.API("POST", "/activities/participants/register", {
        activity_id: Number(this.state.selected.id),
        student_id: studentId,
        role: document.getElementById("apRole").value.trim() || undefined,
      });
      this.notify(r?.message || "Learner registered.", "success");
      await this.loadActivities();
      await this.select(this.state.selected.id);
    } catch (e) {
      this.notify(e.message || "The learner could not be registered.", "danger");
    } finally {
      btn.disabled = false;
    }
  },

  async withdraw(id) {
    if (!(await window.confirmAction("Withdraw learner", "Withdraw this learner from the activity?", { confirmText: "Withdraw", danger: true }))) return;
    try {
      const r = await this.API("POST", `/activities/participants/withdraw/${id}`, { reason: "Withdrawn by the talent development office" });
      this.notify(r?.message || "Learner withdrawn.", "success");
      await this.loadActivities();
      await this.select(this.state.selected.id);
    } catch (e) {
      this.notify(e.message || "The learner could not be withdrawn.", "danger");
    }
  },

  exportCsv() {
    if (window.AuthContext?.canExport && !window.AuthContext.canExport("activities")) { this.notify("You do not have permission to export.", "danger"); return; }
    const a = this.state.selected;
    const c = this.categoryOf(a);
    const head = ["Activity", "Category", "Type", "Adm no", "Learner", "Class", "Role", "Joined", "Status"];
    const rows = this.state.participants.map((p) => [a.title, c.name, c.curricular === "core" ? "Core-curricular" : "Extra-curricular",
      p.admission_no || "", `${p.first_name || ""} ${p.last_name || ""}`.trim(), p.class_name || "", p.role || "Member", (p.joined_at || "").slice(0, 10), p.status || ""]);
    const csv = [head, ...rows].map((r) => r.map((v) => `"${String(v ?? "").replace(/"/g, '""')}"`).join(",")).join("\n");
    KingswayFileLifecycle.exportText(csv, `participants_${String(a.title).replace(/[^A-Za-z0-9]+/g, "_")}.csv`, "text/csv");
  },

  print() {
    if (window.AuthContext?.canPrint && !window.AuthContext.canPrint("activities")) { this.notify("You do not have permission to print.", "danger"); return; }
    window.print();
  },

  setupEventListeners() {
    document.querySelectorAll("#apCurricular [data-curricular]").forEach((b) => b.addEventListener("click", () => {
      document.querySelectorAll("#apCurricular [data-curricular]").forEach((x) => x.classList.toggle("active", x === b));
      this.state.curricular = b.dataset.curricular;
      this.loadActivities();
    }));
    document.getElementById("apCategory")?.addEventListener("change", () => this.loadActivities());
    document.getElementById("apActivityStatus")?.addEventListener("change", () => this.loadActivities());
    let t = null;
    document.getElementById("apSearch")?.addEventListener("input", () => { clearTimeout(t); t = setTimeout(() => this.loadActivities(), 300); });
  },

  async init() {
    if (window.AuthContext?.ready) await window.AuthContext.ready();
    this.setupEventListeners();
    await this.loadReferences();
    await this.loadActivities();
    window.APIRealtime?.register?.("activity_participants", { refresh: () => this.loadActivities() }, ["activities", "students"]);
  },
};

window.activityParticipantsController = activityParticipantsController;

if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", () => activityParticipantsController.init().catch(() => {}));
} else {
  activityParticipantsController.init().catch(() => {});
}
