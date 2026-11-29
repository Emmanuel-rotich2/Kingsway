/**
 * All Parents Controller
 * Page: all_parents.php
 * List, search, and manage all parent/guardian records
 */
const AllParentsController = {
  state: {
    parents: [],
    allParents: [],
    classes: [],
    pagination: { page: 1, perPage: 25, total: 0 },
  },

  async init() {
    await window.AuthContext?.ready();
    if (!window.AuthContext?.isAuthenticated()) {
      window.location.href = (window.APP_BASE || "") + "/index.php";
      return;
    }
    this.bindEvents();
    await this.loadData();
  },

  bindEvents() {
    const search = document.getElementById("searchParent");
    if (search) search.addEventListener("input", () => this.applyFilters());

    const filterClass = document.getElementById("filterByClass");
    if (filterClass)
      filterClass.addEventListener("change", () => this.applyFilters());

    const filterFee = document.getElementById("filterByFeeStatus");
    if (filterFee)
      filterFee.addEventListener("change", () => this.applyFilters());

    const exportBtn = document.getElementById("exportParents");
    if (exportBtn) exportBtn.addEventListener("click", () => this.exportCSV());
    const printBtn = document.getElementById("printParents");
    if (printBtn) printBtn.addEventListener("click", () => {
      if (window.AuthContext?.canPrint && !window.AuthContext.canPrint("students")) {
        this.showNotification("You do not have permission to print parent data.", "error");
        return;
      }
      window.print();
    });

    const addBtn = document.getElementById("addParent");
    if (addBtn)
      addBtn.addEventListener("click", () => this.showAddParentModal());
  },

  async loadData() {
    try {
      this.showTableLoading();

      const [parentsResponse, classesResponse] = await Promise.all([
        window.API.students.getParentsList({ limit: 1000, offset: 0 }),
        window.API.academic.listClasses(),
      ]);

      // apiCall() normally unwraps the outer response envelope. Normalize
      // both the unwrapped and legacy nested shapes, and never call forEach
      // on an error object.
      const parentPayload = parentsResponse?.data && !Array.isArray(parentsResponse.data)
        ? parentsResponse.data
        : parentsResponse;
      const parentRows = Array.isArray(parentPayload)
        ? parentPayload
        : (parentPayload?.data || parentPayload?.parents || []);
      const parentData = parentRows.map((p) => ({
        ...p,
        name: p.name || p.full_name || `${p.first_name || ""} ${p.last_name || ""}`.trim(),
        phone: p.phone || p.phone_1 || "",
        email: p.email || "",
        children: Array.isArray(p.children) ? p.children : [],
        // The list endpoint returns children_count (number of linked
        // learners), not a children array — the column showed "--" for every
        // parent without it.
        children_count: Number(p.children_count || (Array.isArray(p.children) ? p.children.length : 0)),
        class_ids: Array.isArray(p.class_ids) ? p.class_ids : [],
        // A null balance means the fee projection is unavailable, not that
        // the parent owes nothing. Keep that state distinct from "clear" so
        // the fee-status filter never hides actually-owing parents.
        fee_status:
          p.fee_status ||
          (p.total_fee_balance === null || p.total_fee_balance === undefined
            ? "unknown"
            : Number(p.total_fee_balance) > 0
              ? "owing"
              : "clear"),
      }));

      this.state.allParents = parentData;
      this.state.parents = [...parentData];

      const classPayload = classesResponse?.data && !Array.isArray(classesResponse.data)
        ? classesResponse.data
        : classesResponse;
      const classRows = Array.isArray(classPayload)
        ? classPayload
        : (classPayload?.classes || classPayload?.data || []);
      if (classRows.length) {
        this.state.classes = classRows;
        this.populateClassFilter();
      }

      this.updateStats();
      this.renderTable();
    } catch (error) {
      console.error("Error loading parents:", error);
      this.showNotification("Error loading parent data", "error");
    }
  },

  updateStats() {
    const parents = this.state.allParents;
    const el = (id, val) => {
      const e = document.getElementById(id);
      if (e) e.textContent = val;
    };
    el("totalParents", parents.length);
    // The card is labelled "With Active Students" — it must count parents who
    // actually have linked learners, not parents with contact details.
    el("activeParents", parents.filter((p) => Number(p.children_count || 0) > 0).length);
    el("owingParents", parents.filter((p) => p.fee_status === "owing").length);
  },

  applyFilters() {
    const search = document
      .getElementById("searchParent")
      ?.value?.toLowerCase();
    const classId = document.getElementById("filterByClass")?.value;
    const feeStatus = document.getElementById("filterByFeeStatus")?.value;

    let filtered = [...this.state.allParents];
    if (search)
      filtered = filtered.filter(
        (p) =>
          (p.name || "").toLowerCase().includes(search) ||
          (p.phone || "").includes(search) ||
          (p.email || "").toLowerCase().includes(search),
      );
    if (classId)
      filtered = filtered.filter(
        (p) =>
          p.class_ids?.includes(parseInt(classId)) ||
          p.children?.some((c) => c.class_name == classId),
      );
    if (feeStatus)
      filtered = filtered.filter((p) => p.fee_status === feeStatus);

    this.state.parents = filtered;
    this.renderTable();
  },

  renderTable() {
    const tbody = document.querySelector("#parentsTable tbody");
    if (!tbody) return;

    if (this.state.parents.length === 0) {
      tbody.innerHTML =
        '<tr><td colspan="7" class="text-center text-muted py-4">No parents found</td></tr>';
      return;
    }

    tbody.innerHTML = this.state.parents
      .map((p, i) => {
        const childrenList = (p.children || [])
          .map((c) => `${this.esc(c.name)} (${this.esc(c.class_name)})`)
          .join(", ");
        // Show the number of linked learners; the names list when the
        // endpoint supplies one.
        const childrenCell = childrenList
          || (Number(p.children_count || 0) > 0
            ? `<span class="badge bg-secondary">${p.children_count} child${p.children_count > 1 ? "ren" : ""}</span>`
            : "--");
        return `
            <tr>
                <td>${i + 1}</td>
                <td><strong>${this.esc(p.name || "(no name)")}</strong></td>
                <td>${this.esc(this.localPhone(p.phone) || "--")}</td>
                <td>${this.esc(p.email || "--")}</td>
                <td><small>${childrenCell}</small></td>
                <td>${this.feeBadge(p)}</td>
                <td class="d-print-none">
                    <div class="btn-group btn-group-sm">
                        <button class="btn btn-outline-primary" data-kw-onclick="AllParentsController.viewParent(${i})" title="View"><i class="fas fa-eye"></i></button>
                        <button class="btn btn-outline-info" data-kw-onclick="AllParentsController.contactParent(${i})" title="Contact"><i class="fas fa-envelope"></i></button>
                    </div>
                </td>
            </tr>`;
      })
      .join("");
  },

  async viewParent(index) {
    const p = this.state.parents[index];
    if (!p) return;
    this.showModal(
      `Parent: ${p.name || "(no name)"}`,
      '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Loading the family and fee details…</div>',
    );
    let d;
    try {
      const res = await window.API.students.getParentDetail(p.id);
      d = res?.parent ? res : res?.data || res;
      if (!d?.parent) throw new Error("No details returned");
    } catch (error) {
      console.error("Error loading parent detail:", error);
      document.querySelector("#dynamicModal .modal-body").innerHTML =
        '<div class="alert alert-danger mb-0">The parent details could not be loaded. Try again.</div>';
      return;
    }
    this.state.detail = d;
    document.querySelector("#dynamicModal .modal-body").innerHTML = this.renderParentDetail(d, p);
    document.getElementById("pdExportFees")?.addEventListener("click", () => this.exportFeeBreakdown());
    document.getElementById("pdPrint")?.addEventListener("click", () => this.printParentDetail());
  },

  money(v) {
    const n = Number(v || 0);
    return (n < 0 ? "-" : "") + Math.abs(n).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
  },

  statusLabel(s) {
    return {
      credit: ["Credit", "bg-info text-dark", "paid more than was due"],
      no_due: ["No due", "bg-light text-muted border", "nothing was billed"],
      paid: ["Paid", "bg-success", "balance is 0"],
      partial: ["Partial", "bg-warning text-dark", "something was paid, a balance remains"],
      pending: ["Pending", "bg-danger", "nothing paid yet"],
    }[s] || [s || "--", "bg-secondary", ""];
  },

  renderParentDetail(d, listRow) {
    const parent = d.parent || {};
    const hh = d.household;
    const fees = d.fees || {};
    const learners = d.learners || [];
    const byId = Object.fromEntries(learners.map((l) => [l.student_id, l]));
    const phones = [this.localPhone(parent.phone), ...(parent.other_phones || []).map((x) => this.localPhone(x))]
      .filter((x, i, a) => x && a.indexOf(x) === i);

    // 1. Parent
    const parentHtml = `
      <div class="row g-2 small">
        <div class="col-md-4"><strong>Name:</strong> ${this.esc(parent.full_name || "--")}</div>
        <div class="col-md-4"><strong>Phone(s):</strong> ${this.esc(phones.join(", ") || "--")}</div>
        <div class="col-md-4"><strong>Email:</strong> ${this.esc(parent.email || "--")}</div>
        <div class="col-md-4"><strong>ID number:</strong> ${this.esc(parent.national_id_no || "--")}</div>
        <div class="col-md-4"><strong>Occupation:</strong> ${this.esc(parent.occupation || "--")}</div>
        <div class="col-md-4"><strong>Address:</strong> ${this.esc(parent.address || "--")}</div>
      </div>`;

    // 2. Family (household)
    let familyHtml = '<div class="alert alert-warning small mb-0">This parent is not in a family (household) yet. Arrange it in Family Groups.</div>';
    if (hh) {
      const portal = !hh.portal_enabled
        ? '<span class="badge bg-secondary">Portal off</span>'
        : hh.has_account
          ? '<span class="badge bg-success">Portal on</span>'
          : '<span class="badge bg-success">Portal on</span> <span class="text-muted">(no password yet)</span>';
      familyHtml = `
        <div class="mb-2"><span class="fs-6 fw-bold">${this.esc(hh.name)}</span>
          <span class="text-muted small ms-2">family name (unique; quote it for a new admission)</span>
          <span class="ms-2">${portal}</span>${hh.managed ? ' <span class="badge bg-light text-dark border">arranged by the school</span>' : ""}</div>
        <div class="row g-3 small">
          <div class="col-md-6">
            <div class="fw-semibold mb-1">Parents in the family (${(hh.parents || []).length})</div>
            <ul class="mb-0">${(hh.parents || []).map((x) => `<li>${this.esc(x.name || "(no name)")} — ${this.esc((x.phones || []).map((ph) => this.localPhone(ph)).join(", ") || "no phone")}${x.parent_id === Number(parent.id) ? ' <span class="badge bg-primary">this parent</span>' : ""}${x.account_holder ? ' <span class="badge bg-light text-dark border">portal account</span>' : ""}</li>`).join("") || '<li class="text-muted">none</li>'}</ul>
          </div>
          <div class="col-md-6">
            <div class="fw-semibold mb-1">Children in the family (${(hh.learners || []).length})</div>
            <ul class="mb-0">${(hh.learners || []).map((x) => `<li>${this.esc(x.name)} <span class="text-muted">${this.esc(x.admission_no)}${byId[x.student_id]?.class_name ? " · " + this.esc(byId[x.student_id].class_name) : ""}</span></li>`).join("") || '<li class="text-muted">none</li>'}</ul>
          </div>
        </div>
        <div class="text-muted small mt-2">Every parent of the family sees, can pay for, and is an emergency contact of every child of the family.</div>`;
    }

    // 3. How this parent is linked to each child
    const linkRows = learners.map((l) => `
        <tr>
          <td>${this.esc(l.admission_no)}</td><td>${this.esc(l.name)}</td><td>${this.esc(l.class_name || "--")}</td>
          <td>${this.esc(l.student_type || "--")}</td>
          <td>${l.linked ? (l.primary_contact ? '<span class="badge bg-primary">Primary contact</span>' : '<span class="badge bg-light text-dark border">Family member</span>') : '<span class="badge bg-warning text-dark">Not linked</span>'}${l.emergency_contact ? ' <span class="badge bg-light text-dark border">Emergency</span>' : ""}</td>
        </tr>`).join("");
    const childrenHtml = learners.length
      ? `<div class="table-responsive"><table class="table table-sm table-bordered small mb-0"><thead class="table-light"><tr><th>Adm no</th><th>Child</th><th>Class</th><th>Type</th><th>This parent is</th></tr></thead><tbody>${linkRows}</tbody></table></div>`
      : '<div class="text-muted small">No children linked.</div>';

    // 4. Fee breakdown: exactly the rows the list total is summed from
    let feesHtml;
    if (!fees.available) {
      feesHtml = '<div class="alert alert-secondary small mb-0">Fee balances are being updated; open this again in a minute.</div>';
    } else if (!(fees.rows || []).length) {
      feesHtml = '<div class="text-muted small">No fee records for the linked children.</div>';
    } else {
      const sub = Object.fromEntries((fees.by_learner || []).map((x) => [x.student_id, x]));
      const groups = {};
      (fees.rows || []).forEach((r) => (groups[r.student_id] ||= []).push(r));
      const body = Object.keys(groups).map((sid) => {
        const l = byId[sid] || { name: "Learner " + sid, admission_no: "" };
        const rows = groups[sid].map((r) => {
          const [label, cls, why] = this.statusLabel(r.payment_status);
          return `<tr>
              <td class="ps-3">${this.esc(r.academic_year)}</td><td>${this.esc(r.term)}</td>
              <td class="text-end">${this.money(r.amount_due)}</td><td class="text-end">${this.money(r.amount_waived)}</td>
              <td class="text-end">${this.money(r.amount_paid)}</td><td class="text-end">${this.money(r.amount_credited)}</td>
              <td class="text-end">${this.money(r.amount_overpaid)}</td>
              <td class="text-end fw-semibold">${this.money(r.balance)}</td>
              <td><span class="badge ${cls}" title="${this.esc(why)}">${label}</span>${r.balance > 0 && r.days_overdue > 0 ? ` <span class="text-danger">${r.days_overdue} days overdue</span>` : ""}</td>
            </tr>`;
        }).join("");
        const t = sub[sid] || {};
        return `<tr class="table-secondary"><td colspan="9" class="fw-semibold">${this.esc(l.name)} <span class="text-muted">${this.esc(l.admission_no)}${l.class_name ? " · " + this.esc(l.class_name) : ""}</span></td></tr>
          ${rows}
          <tr class="fw-semibold"><td colspan="2" class="ps-3">Subtotal ${this.esc(l.name)}</td>
            <td class="text-end">${this.money(t.amount_due)}</td><td class="text-end">${this.money(t.amount_waived)}</td>
            <td class="text-end">${this.money(t.amount_paid)}</td><td class="text-end">${this.money(t.amount_credited)}</td>
            <td class="text-end">${this.money(t.amount_overpaid)}</td>
            <td class="text-end">${this.money(t.balance)}</td><td></td></tr>`;
      }).join("");
      const tot = (fees.by_learner || []).reduce((a, x) => {
        ["amount_due", "amount_waived", "amount_paid", "amount_credited", "amount_overpaid", "balance"].forEach((k) => (a[k] = (a[k] || 0) + Number(x[k] || 0)));
        return a;
      }, {});
      const statusText = fees.status === "owing"
        ? `<span class="badge bg-danger">Owes KES ${this.money(fees.total)}</span> because the total balance is above 0.`
        : fees.status === "credit"
          ? `<span class="badge bg-success">Cleared</span> — the family has a credit of KES ${this.money(-fees.total)} (paid more than was due).`
          : '<span class="badge bg-success">Cleared</span> — the total balance is 0.';
      const listTotal = listRow && listRow.total_fee_balance !== null && listRow.total_fee_balance !== undefined ? Number(listRow.total_fee_balance) : null;
      const check = listTotal === null ? "" : Math.abs(listTotal - Number(fees.total)) < 0.01
        ? `<div class="text-success small mt-1"><i class="fas fa-check me-1"></i>Matches the KES ${this.money(listTotal)} shown in the list.</div>`
        : `<div class="text-warning small mt-1">The list showed KES ${this.money(listTotal)} when it was loaded; it has changed since (payments or bills recorded). Reload the list.</div>`;
      feesHtml = `
        <div class="alert alert-light border small mb-2">
          <strong>How the fee status is worked out.</strong> For every term of every child:
          <code>Balance = Amount due − Relief − Paid − Credited − Overpaid</code>.
          <em>Amount due</em> is the term's school fees plus any extra charges (transport, uniform, trips …);
          <em>Relief</em> is scholarships, sponsorships and waivers granted;
          <em>Paid</em> is payments allocated to that term (up to what was due); <em>Credited</em> is credit moved in (earlier overpayments, transfers);
          <em>Overpaid</em> is what was paid beyond what was due — it is kept as credit, so the balance goes below 0.
          A term is <em>Paid</em> at 0, <em>Partial</em> when something was paid, <em>Pending</em> when nothing was, <em>Credit</em> below 0.
          The fee status in the list is the <strong>sum of all these balances</strong>, for every child of the family.
        </div>
        <div class="table-responsive"><table class="table table-sm table-bordered small mb-1" id="pdFeeTable">
          <thead class="table-light"><tr><th>Year</th><th>Term</th><th class="text-end">Amount due</th><th class="text-end">− Relief</th><th class="text-end">− Paid</th><th class="text-end">− Credited</th><th class="text-end">− Overpaid</th><th class="text-end">= Balance</th><th>Term status</th></tr></thead>
          <tbody>${body}</tbody>
          <tfoot><tr class="table-dark"><td colspan="2">Family total</td>
            <td class="text-end">${this.money(tot.amount_due)}</td><td class="text-end">${this.money(tot.amount_waived)}</td>
            <td class="text-end">${this.money(tot.amount_paid)}</td><td class="text-end">${this.money(tot.amount_credited)}</td>
            <td class="text-end">${this.money(tot.amount_overpaid)}</td>
            <td class="text-end">${this.money(fees.total)}</td><td></td></tr></tfoot>
        </table></div>
        <div class="small"><strong>Fee status:</strong> ${statusText}</div>${check}`;
    }

    return `
      <div class="d-flex justify-content-end gap-2 mb-2 d-print-none">
        <button class="btn btn-sm btn-outline-secondary" id="pdExportFees"><i class="fas fa-file-csv me-1"></i>Export fee breakdown</button>
        <button class="btn btn-sm btn-outline-secondary" id="pdPrint"><i class="fas fa-print me-1"></i>Print</button>
      </div>
      <div id="parentDetailPrint">
        <h6 class="text-uppercase text-muted small fw-bold">Parent</h6>${parentHtml}
        <hr><h6 class="text-uppercase text-muted small fw-bold">Family (household)</h6>${familyHtml}
        <hr><h6 class="text-uppercase text-muted small fw-bold">Children</h6>${childrenHtml}
        <hr><h6 class="text-uppercase text-muted small fw-bold">Fee breakdown</h6>${feesHtml}
      </div>`;
  },

  exportFeeBreakdown() {
    const d = this.state.detail;
    if (!d?.fees?.rows?.length) {
      this.showNotification("No fee rows to export", "warning");
      return;
    }
    if (window.AuthContext?.canExport && !window.AuthContext.canExport("students")) {
      this.showNotification("You do not have permission to export parent data.", "error");
      return;
    }
    const byId = Object.fromEntries((d.learners || []).map((l) => [l.student_id, l]));
    const headers = ["Family", "Parent", "Adm no", "Child", "Year", "Term", "Amount due", "Relief", "Paid", "Credited", "Overpaid", "Balance", "Term status", "Days overdue"];
    const rows = d.fees.rows.map((r) => [
      d.household?.name || "", d.parent.full_name || "", byId[r.student_id]?.admission_no || "", byId[r.student_id]?.name || "",
      r.academic_year, r.term, r.amount_due, r.amount_waived, r.amount_paid, r.amount_credited, r.amount_overpaid, r.balance, this.statusLabel(r.payment_status)[0], r.days_overdue,
    ]);
    rows.push(["", "", "", "Family total", "", "", "", "", "", "", "", d.fees.total, d.fees.status === "owing" ? "Owes" : "Cleared", ""]);
    const csv = [headers, ...rows].map((r) => r.map((c) => `"${String(c ?? "").replace(/"/g, '""')}"`).join(",")).join("\n");
    const safe = String(d.household?.name || d.parent.full_name || "parent").replace(/[^A-Za-z0-9]+/g, "_");
    KingswayFileLifecycle.exportText(csv, `fee_breakdown_${safe}.csv`, "text/csv");
  },

  printParentDetail() {
    if (window.AuthContext?.canPrint && !window.AuthContext.canPrint("students")) {
      this.showNotification("You do not have permission to print parent data.", "error");
      return;
    }
    document.body.classList.add("kw-print-parent-detail");
    const done = () => {
      document.body.classList.remove("kw-print-parent-detail");
      window.removeEventListener("afterprint", done);
    };
    window.addEventListener("afterprint", done);
    window.print();
  },

  contactParent(index) {
    const p = this.state.parents[index];
    if (!p) return;
    this.showModal(
      "Contact Parent",
      `
            <form id="contactParentForm">
                <p><strong>To:</strong> ${this.esc(p.name)} (${this.esc(p.phone || p.email || "No contact")})</p>
                <div class="mb-3">
                    <label class="form-label">Method</label>
                    <select class="form-select" id="contactMethod">
                        ${p.phone ? '<option value="sms">SMS</option>' : ""}
                        ${p.email ? '<option value="email">Email</option>' : ""}
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Message</label>
                    <textarea class="form-control" id="contactMessage" rows="4" placeholder="Type your message..."></textarea>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane me-1"></i>Send</button>
            </form>`,
      () => {
        document
          .getElementById("contactParentForm")
          ?.addEventListener("submit", (e) => {
            e.preventDefault();
            this.showNotification("Message sent successfully", "success");
            bootstrap.Modal.getInstance(
              document.getElementById("dynamicModal"),
            )?.hide();
          });
      },
    );
  },

  showAddParentModal() {
    this.showModal(
      "Add Parent/Guardian",
      `
            <form id="addParentForm">
                <div class="row">
                    <div class="col-md-6 mb-3"><label class="form-label">Full Name</label><input type="text" class="form-control" id="parentName" required></div>
                    <div class="col-md-6 mb-3"><label class="form-label">Phone</label><input type="tel" class="form-control" id="parentPhone"></div>
                    <div class="col-md-6 mb-3"><label class="form-label">Email</label><input type="email" class="form-control" id="parentEmail"></div>
                    <div class="col-md-6 mb-3"><label class="form-label">ID Number</label><input type="text" class="form-control" id="parentIdNo"></div>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i>Save Parent</button>
            </form>`,
      () => {
        document
          .getElementById("addParentForm")
          ?.addEventListener("submit", (e) => {
            e.preventDefault();
            this.showNotification("Parent added successfully", "success");
            bootstrap.Modal.getInstance(
              document.getElementById("dynamicModal"),
            )?.hide();
          });
      },
    );
  },

  populateClassFilter() {
    const select = document.getElementById("filterByClass");
    if (!select) return;
    select.innerHTML =
      '<option value="">All Classes</option>' +
      this.state.classes
        .map(
          (c) =>
            `<option value="${c.id}">${this.esc(c.name || c.class_name)}</option>`,
        )
        .join("");
  },

  /** 2547XXXXXXXX -> 07XXXXXXXX, as staff and parents write numbers. */
  localPhone(phone) {
    const d = String(phone || "").replace(/\D/g, "");
    return d.startsWith("254") && d.length === 12 ? "0" + d.slice(3) : String(phone || "");
  },

  feeBadge(p) {
    if (p.fee_status === "owing") {
      const bal = Number(p.total_fee_balance || 0);
      return `<span class="badge bg-danger">Owes KES ${bal.toLocaleString(undefined, { maximumFractionDigits: 0 })}</span>`;
    }
    if (p.fee_status === "clear") {
      return Number(p.children_count || 0) > 0
        ? '<span class="badge bg-success">Cleared</span>'
        : '<span class="badge bg-light text-muted border">No learner</span>';
    }
    return '<span class="badge bg-secondary">Unavailable</span>';
  },

  exportCSV() {
    if (this.state.parents.length === 0) {
      this.showNotification("No data to export", "warning");
      return;
    }
    if (window.AuthContext?.canExport && !window.AuthContext.canExport("students")) {
      this.showNotification("You do not have permission to export parent data.", "error");
      return;
    }
    const headers = ["#", "Name", "Phone", "Email", "Children", "Fee status", "Fee balance (KES)"];
    const rows = this.state.parents.map((p, i) => [
      i + 1,
      p.name,
      this.localPhone(p.phone),
      p.email || "",
      (p.children || []).length ? (p.children || []).map((c) => c.name).join("; ") : Number(p.children_count || 0),
      { owing: "Has balance", clear: "Cleared", unknown: "Unavailable" }[p.fee_status] || "",
      p.total_fee_balance ?? "",
    ]);
    const csv = [headers, ...rows]
      .map((r) => r.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(","))
      .join("\n");
    KingswayFileLifecycle.exportText(csv, "all_parents.csv", "text/csv");
  },

  showTableLoading() {
    const tbody = document.querySelector("#parentsTable tbody");
    if (tbody)
      tbody.innerHTML =
        '<tr><td colspan="7" class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Loading parents...</td></tr>';
  },

  esc(str) {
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
  showModal(title, bodyHtml, onShow) {
    let modal = document.getElementById("dynamicModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "dynamicModal";
      modal.className = "modal fade";
      modal.tabIndex = -1;
      modal.innerHTML = `<div class="modal-dialog modal-dialog-scrollable modal-xl"><div class="modal-content"><div class="modal-header"><h5 class="modal-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"></div></div></div>`;
      document.body.appendChild(modal);
    }
    modal.querySelector(".modal-title").textContent = title;
    modal.querySelector(".modal-body").innerHTML = bodyHtml;
    bootstrap.Modal.getOrCreateInstance(modal).show();
    if (onShow) setTimeout(onShow, 300);
  },
};

document.addEventListener("DOMContentLoaded", () =>
  AllParentsController.init(),
);

window.AllParentsController = AllParentsController;
