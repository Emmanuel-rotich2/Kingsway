/**
 * Counseling Records Controller
 * Page: counseling_records.php
 * Manages counseling sessions, records, scheduling
 */
const CounselingRecordsController = {
  state: {
    sessions: [],
    allSessions: [],
    summary: {},
  },

  async init() {
    await window.AuthContext?.ready();
    if (!window.AuthContext?.isAuthenticated()) {
      window.location.href = (window.APP_BASE || "") + "/index.php";
      return;
    }
    this.bindEvents();
    this.bindNewSession();
    await this.loadData();
  },

  esc(v) { return String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c])); },

  /** The "New Session" form: pick a learner or staff member, record the session. */
  bindNewSession() {
    const btn = document.getElementById("newSessionBtn");
    const form = document.getElementById("newSessionForm");
    if (!btn || !form) return;
    const people = { student: [], staff: [] };
    const fill = () => {
      const who = document.getElementById("nsWho").value;
      document.getElementById("nsPeople").innerHTML = people[who].map((p) => `<option value="${this.esc(p.label)}"></option>`).join("");
      document.getElementById("nsPerson").value = "";
    };
    btn.addEventListener("click", async () => {
      if (!people.student.length && !people.staff.length) {
        try {
          const res = await window.API.apiCall("/students/counseling-meta", "GET", null, {}, { checkPermission: false });
          const meta = res?.data ?? res ?? {};
          people.student = (meta.students || []).map((s) => ({ id: s.id, label: `${s.full_name} (${s.admission_no || "no admission no."})` }));
          people.staff = (meta.staff || []).map((s) => ({ id: s.id, label: s.full_name }));
        } catch (e) { window.showNotification?.(e.message || "Could not load learners and staff.", "danger"); return; }
      }
      form.reset();
      const now = new Date(Date.now() - new Date().getTimezoneOffset() * 60000);
      document.getElementById("nsDate").value = now.toISOString().slice(0, 16);
      fill();
      bootstrap.Modal.getOrCreateInstance(document.getElementById("newSessionModal")).show();
    });
    document.getElementById("nsWho").addEventListener("change", fill);
    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      const who = document.getElementById("nsWho").value;
      const match = people[who].find((p) => p.label === document.getElementById("nsPerson").value.trim());
      if (!match) { window.showNotification?.("Choose the person from the list.", "warning"); document.getElementById("nsPerson").focus(); return; }
      const summary = document.getElementById("nsSummary").value.trim();
      if (!summary) { window.showNotification?.("Write what was discussed.", "warning"); document.getElementById("nsSummary").focus(); return; }
      const body = {
        counselee_type: who, [who === "staff" ? "staff_id" : "student_id"]: match.id,
        session_date: document.getElementById("nsDate").value.replace("T", " ") + ":00",
        session_type: document.getElementById("nsType").value, summary,
        action_plan: document.getElementById("nsPlan").value.trim() || null,
        follow_up_date: document.getElementById("nsFollow").value || null,
        confidential_notes: document.getElementById("nsPrivate").value.trim() || null,
      };
      try {
        await window.API.apiCall("/counseling/session", "POST", body, {}, { checkPermission: false });
        bootstrap.Modal.getInstance(document.getElementById("newSessionModal"))?.hide();
        window.showNotification?.("Session recorded.", "success");
        await this.loadData();
      } catch (err) { window.showNotification?.(err.message || "The session could not be saved.", "danger"); }
    });
  },

  bindEvents() {
    const search = document.getElementById("searchStudent");
    const typeFilter = document.getElementById("filterType");
    const dateFilter = document.getElementById("filterDate");

    if (search) search.addEventListener("input", () => this.applyFilters());
    if (typeFilter)
      typeFilter.addEventListener("change", () => this.applyFilters());
    if (dateFilter)
      dateFilter.addEventListener("change", () => this.applyFilters());
  },

  async loadData() {
    try {
      this.showTableLoading();
      const [sessionsRes, summaryRes] = await Promise.all([
        window.API.counseling.list(),
        window.API.counseling.getSummary(),
      ]);

      this.state.allSessions = sessionsRes || [];
      this.state.sessions = [...this.state.allSessions];
      this.state.summary = summaryRes || {};

      this.updateStats();
      this.renderTable();
    } catch (error) {
      console.error("Error loading counseling records:", error);
      this.showNotification("Failed to load data", "error");
    }
  },

  updateStats() {
    const summary = this.state.summary;
    const sessions = this.state.allSessions;

    this.setText("#totalSessions", summary.total_sessions || sessions.length);
    this.setText(
      "#activeStudents",
      summary.active_students ||
        new Set(
          sessions.map((s) =>
            s.counselee_type === "staff" ? s.staff_id : s.student_id,
          ),
        ).size,
    );
    this.setText("#scheduledSessions", summary.scheduled || 0);
    this.setText("#referrals", summary.referrals || 0);
  },

  applyFilters() {
    const search = document
      .getElementById("searchStudent")
      ?.value?.toLowerCase();
    const type = document.getElementById("filterType")?.value;
    const date = document.getElementById("filterDate")?.value;

    let filtered = [...this.state.allSessions];
    if (search)
      filtered = filtered.filter((s) =>
        (
          s.counselee_name ||
          s.student_name ||
          s.staff_name ||
          s.name ||
          ""
        )
          .toLowerCase()
          .includes(search),
      );
    if (type)
      filtered = filtered.filter(
        (s) =>
          s.case_type === type ||
          s.session_type === type ||
          s.type === type,
      );
    if (date)
      filtered = filtered.filter(
        (s) => s.date === date || s.session_date === date,
      );

    this.state.sessions = filtered;
    this.renderTable();
  },

  renderTable() {
    const tbody = document.querySelector("#sessionsTable tbody");
    if (!tbody) return;

    if (this.state.sessions.length === 0) {
      tbody.innerHTML =
        '<tr><td colspan="7" class="text-center text-muted py-4">No counseling records found</td></tr>';
      return;
    }

    tbody.innerHTML = this.state.sessions
      .map((session) => {
        const typeColors = {
          academic: "primary",
          behavioral: "warning",
          personal: "info",
          family: "secondary",
          career: "success",
          disciplinary: "danger",
          crisis: "danger",
          referral: "danger",
          follow_up: "secondary",
          other: "secondary",
        };
        const type =
          session.case_type || session.session_type || session.type || "general";
        const statusColors = {
          open: "primary",
          in_progress: "info",
          resolved: "success",
          closed: "secondary",
          cancelled: "danger",
          completed: "success",
          scheduled: "primary",
          ongoing: "info",
        };
        const status = session.status || session.case_status || "open";
        const isStaff = session.counselee_type === "staff";
        const counseleeName =
          session.counselee_name ||
          session.student_name ||
          session.staff_name ||
          "";

        return `
            <tr>
                <td>${session.date || session.session_date || "--"}</td>
                <td>${isStaff ? '<span class="badge bg-secondary me-1">Staff</span>' : ""}<strong>${this.escapeHtml(counseleeName)}</strong></td>
                <td>${this.escapeHtml(session.class_name || (isStaff ? "Staff" : ""))}</td>
                <td><span class="badge bg-${typeColors[type] || "secondary"}">${type.replace("_", " ")}</span></td>
                <td>${this.escapeHtml(session.counselor || session.counselor_name || "--")}</td>
                <td><span class="badge bg-${statusColors[status] || "secondary"}">${status.replace("_", " ")}</span></td>
                <td>
                    <div class="btn-group btn-group-sm">
                        <button class="btn btn-outline-primary" data-kw-onclick="CounselingRecordsController.viewSession(${session.id})" title="View"><i class="fas fa-eye"></i></button>
                        <button class="btn btn-outline-warning" data-kw-onclick="CounselingRecordsController.editSession(${session.id})" title="Edit" data-year-write><i class="fas fa-edit"></i></button>
                    </div>
                </td>
            </tr>`;
      })
      .join("");
  },

  async viewSession(id) {
    try {
      const s = await window.API.counseling.get(id);
      if (s) {
        this.showModal(
          "Counseling Session",
          `
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Counselee:</strong> ${this.escapeHtml(s.counselee_name || s.student_name || s.staff_name || "")}</p>
                            <p><strong>Date:</strong> ${s.date || s.session_date || "--"}</p>
                            <p><strong>Type:</strong> ${this.escapeHtml(s.case_type || s.type || s.session_type || "")}</p>
                        </div>
                        <div class="col-md-6">
                            <p><strong>Counselor:</strong> ${this.escapeHtml(s.counselor || s.counselor_name || "")}</p>
                            <p><strong>Status:</strong> <span class="badge bg-info">${s.status || s.case_status || ""}</span></p>
                            <p><strong>Case Code:</strong> ${this.escapeHtml(s.case_code || "--")}</p>
                        </div>
                    </div>
                    <hr>
                    <p><strong>Notes:</strong></p>
                    <p>${this.escapeHtml(s.notes || s.summary || s.session_notes || "No notes recorded")}</p>
                    ${s.action_plan ? `<p><strong>Action Plan:</strong> ${this.escapeHtml(s.action_plan)}</p>` : ""}
                    ${s.follow_up_date ? `<p><strong>Follow-up Date:</strong> ${s.follow_up_date}</p>` : ""}`,
        );
      }
    } catch (error) {
      console.error("Error viewing session:", error);
    }
  },

  async editSession(id) {
    // Navigate to counseling page with edit mode
    window.location.href = (window.APP_BASE || "") + `/home.php?route=student_counseling&session_id=${id}&edit=1`;
  },

  showTableLoading() {
    const tbody = document.querySelector("#sessionsTable tbody");
    if (tbody)
      tbody.innerHTML =
        '<tr><td colspan="7" class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Loading...</td></tr>';
  },

  // Utility
  setText(sel, val) {
    const el = document.querySelector(sel);
    if (el) el.textContent = val;
  },
  escapeHtml(str) {
    if (!str) return "";
    const d = document.createElement("div");
    d.textContent = str;
    return d.innerHTML;
  },
  showNotification(msg, type = "info") {
    const alert = document.createElement("div");
    alert.className = `alert alert-${type === "error" ? "danger" : type} alert-dismissible fade show position-fixed top-0 end-0 m-3`;
    alert.style.zIndex = "9999";
    alert.innerHTML = `${msg}<button type="button" class="btn-close" data-bs-dismiss="alert"></button>`;
    document.body.appendChild(alert);
    setTimeout(() => alert.remove(), 4000);
  },
  showModal(title, bodyHtml) {
    let modal = document.getElementById("dynamicModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "dynamicModal";
      modal.className = "modal fade";
      modal.innerHTML = `<div class="modal-dialog modal-dialog-scrollable modal-lg"><div class="modal-content"><div class="modal-header"><h5 class="modal-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"></div></div></div>`;
      document.body.appendChild(modal);
    }
    modal.querySelector(".modal-title").textContent = title;
    modal.querySelector(".modal-body").innerHTML = bodyHtml;
    bootstrap.Modal.getOrCreateInstance(modal).show();
  },
};

if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => CounselingRecordsController.init());
else CounselingRecordsController.init();

window.CounselingRecordsController = CounselingRecordsController;
