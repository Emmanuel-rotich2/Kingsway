/**
 * Inventory Manager dashboard (school property). Reads the general store only
 * (the inventory API defaults to it: furniture, equipment, stationery) and the
 * requisitions waiting for the inventory office. Loads on open and refreshes
 * when inventory changes; no load buttons.
 */
(function () {
  const root = document.getElementById("inventoryManagerDashboard");
  if (!root) return;

  const esc = (v) => String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const num = (v) => Number(v || 0).toLocaleString("en-KE");
  const set = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  const unwrap = (r) => (r && r.data && !Array.isArray(r.data) ? r.data : r) || {};
  const total = (r) => Number(unwrap(r)?.pagination?.total ?? (unwrap(r)?.items || []).length ?? 0);

  async function load() {
    const inv = window.API?.inventory;
    if (!inv) return;
    const [all, low, out, pending, approved] = await Promise.all([
      inv.listItems({ store: "general", limit: 1 }).catch(() => null),
      inv.listItems({ store: "general", low_stock: 1, limit: 10, sort: "quantity_on_hand", order: "ASC" }).catch(() => null),
      inv.listItems({ store: "general", out_of_stock: 1, limit: 1 }).catch(() => null),
      inv.listRequisitions({ status: "pending", limit: 10 }).catch(() => null),
      inv.listRequisitions({ status: "approved", limit: 10 }).catch(() => null),
    ]);
    set("imItems", all ? num(total(all)) : "—");
    set("imLow", low ? num(total(low)) : "—");
    set("imOut", out ? num(total(out)) : "—");
    set("imReq", pending || approved ? num(total(pending) + total(approved)) : "—");

    const lowBody = document.querySelector("#imLowTable tbody");
    const lowItems = unwrap(low)?.items || [];
    lowBody.innerHTML = lowItems.length
      ? lowItems.map((i) => `<tr><td>${esc(i.item_name)}</td><td>${esc(i.category_name || "")}</td>
          <td class="text-end ${Number(i.quantity_on_hand) <= 0 ? "text-danger fw-semibold" : ""}">${num(i.quantity_on_hand)}</td>
          <td class="text-end">${num(i.reorder_level)}</td></tr>`).join("")
      : '<tr><td colspan="4" class="text-center text-muted py-3">Nothing to reorder.</td></tr>';

    const reqBody = document.querySelector("#imReqTable tbody");
    const reqs = [...(unwrap(pending)?.items || []), ...(unwrap(approved)?.items || [])].slice(0, 10);
    reqBody.innerHTML = reqs.length
      ? reqs.map((r) => `<tr><td>${esc(r.requisition_number || "#" + r.id)}</td><td>${esc(r.requested_by_name || "")}</td>
          <td>${esc(r.requisition_date || "")}</td>
          <td><span class="badge ${r.status === "pending" ? "bg-warning text-dark" : "bg-info text-dark"}">${r.status === "pending" ? "Waiting approval" : "Approved — to issue"}</span></td></tr>`).join("")
      : '<tr><td colspan="4" class="text-center text-muted py-3">No requisitions waiting.</td></tr>';
  }

  const start = async () => {
    if (window.AuthContext?.ready) await window.AuthContext.ready();
    await load();
    window.APIRealtime?.register?.("inventory_manager_dashboard", { refresh: load }, ["inventory"]);
  };
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
})();
