/**
 * Bank Accounts Controller
 * Handles bank account management: add, edit, reconcile
 * Integrates with /api/finance/bank-accounts endpoints
 *
 * @package App\JS\Pages
 */

(function () {
    "use strict";

    const BankAccountsController = {
        // State
        data: [],
        filtered: [],
        currentPage: 1,
        perPage: 15,
        statementAccountId: null,
        statement: null,

        /**
         * Initialize controller
         */
        init: async function () {
            if (window.AuthContext?.ready) await window.AuthContext.ready();
            try {
                await this.loadData();
            } catch (error) {
                console.error("Error initializing BankAccountsController:", error);
                this.showNotification("Failed to load bank accounts", "error");
            }
        },

        /**
         * Load data from API
         */
        loadData: async function () {
            try {
                var response = await API.callAPI("/accounts/bank-accounts", "GET");
                // The bank-account endpoint returns { bank_accounts: [...] }.
                // Keep collection routes and other financial-account kinds off this page.
                this.data = Array.isArray(response)
                    ? response
                    : (Array.isArray(response?.bank_accounts) ? response.bank_accounts : []);
                if (!Array.isArray(this.data)) this.data = [];
            } catch (error) {
                console.error("Error loading bank accounts:", error);
                this.data = [];
            }

            this.filtered = [...this.data];
            this.renderStats();
            this.renderMismatchBanner();
            this.renderTable();
            this.populateBankFilter();
        },

        renderMismatchBanner: function () {
            var banner = document.getElementById("baMismatchBanner");
            if (!banner) return;
            var mismatches = this.data.filter(function (acc) { return !!acc.balance_mismatch; });
            if (!mismatches.length) {
                banner.classList.add("d-none");
                banner.textContent = "";
                return;
            }
            var self = this;
            banner.classList.remove("d-none");
            banner.innerHTML = "<strong>Live KCB balance does not match the books.</strong> " +
                mismatches.map(function (acc) {
                    return self.escapeHtml(acc.account_name || "Account") +
                        " differs by KES " + self.formatCurrency(Math.abs(acc.balance_difference || 0));
                }).join("; ") +
                ". Record the withdrawal, charge, or unrecorded credit that explains the difference.";
        },

        /**
         * Render KPI stats
         */
        renderStats: function () {
            var total = this.data.length;
            var combinedBalance = this.data.reduce(function (sum, acc) {
                return acc.balance_source === "kcb_live" ? sum + (parseFloat(acc.balance) || 0) : sum;
            }, 0);
            var activeCount = this.data.filter(function (acc) {
                return (acc.status || "").toLowerCase() === "active";
            }).length;

            var lastReconciled = null;
            this.data.forEach(function (acc) {
                if (acc.last_reconciled || acc.last_reconciled_date) {
                    var d = new Date(acc.last_reconciled || acc.last_reconciled_date);
                    if (!lastReconciled || d > lastReconciled) {
                        lastReconciled = d;
                    }
                }
            });

            var el;
            el = document.getElementById("kpiTotalAccounts");
            if (el) el.textContent = total;

            el = document.getElementById("kpiCombinedBalance");
            if (el) {
                var liveCount = this.data.filter(function (acc) { return acc.balance_source === "kcb_live"; }).length;
                el.textContent = liveCount ? "KES " + this.formatCurrency(combinedBalance) : "Unavailable";
            }

            el = document.getElementById("kpiActiveAccounts");
            if (el) el.textContent = activeCount;

            el = document.getElementById("kpiLastReconciled");
            if (el) el.textContent = lastReconciled ? this.formatDate(lastReconciled) : "N/A";
        },

        /**
         * Render data table
         */
        renderTable: function () {
            var tbody = document.getElementById("bankAccountsTableBody");
            if (!tbody) return;

            if (this.filtered.length === 0) {
                tbody.innerHTML = '<tr><td colspan="11" class="text-center py-4">' +
                    '<i class="fas fa-university fa-3x text-muted mb-3 d-block"></i>' +
                    '<p class="text-muted mb-0">No bank accounts found</p></td></tr>';
                this.updateTableInfo(0);
                this.renderPagination();
                return;
            }

            var start = (this.currentPage - 1) * this.perPage;
            var end = start + this.perPage;
            var pageItems = this.filtered.slice(start, end);
            var self = this;
            var html = "";

            pageItems.forEach(function (acc, index) {
                var statusBadge = self.getStatusBadge(acc.status);

                html += '<tr>' +
                    '<td>' + (start + index + 1) + '</td>' +
                    '<td><strong>' + self.escapeHtml(acc.bank_name || "-") + '</strong></td>' +
                    '<td>' + self.escapeHtml(acc.account_name || "-") + '</td>' +
                    '<td><code>' + self.escapeHtml(acc.account_number || "-") + '</code></td>' +
                    '<td class="text-end fw-bold">' + self.formatBalance(acc) + '</td>' +
                    '<td class="text-end">' + self.formatCurrency(acc.expected_balance) + '</td>' +
                    '<td class="text-end">' + self.formatDifference(acc) + '</td>' +
                    '<td class="text-center">' + statusBadge + '</td>' +
                    '<td>' + self.escapeHtml(self.formatBalanceChecked(acc)) + '</td>' +
                    '<td class="text-center text-nowrap">' +
                    '<button class="btn btn-sm btn-outline-primary me-1" data-kw-onclick="BankAccountsController.viewAccount(' + acc.id + ')" title="Open account statement"><i class="fas fa-eye me-1"></i>Statement</button>' +
                    '<button class="btn btn-sm btn-outline-dark" data-kw-onclick="BankAccountsController.openMovementModal(' + acc.id + ')" title="Record withdrawal, charge, or unrecorded credit">Record</button>' +
                    '</td>' +
                    '</tr>';
            });

            tbody.innerHTML = html;
            this.updateTableInfo(this.filtered.length);
            this.renderPagination();
        },

        /**
         * Filter data based on current filter values
         */
        filterData: function () {
            var search = (document.getElementById("baSearch")?.value || "").toLowerCase();
            var bankFilter = document.getElementById("baBankFilter")?.value || "";
            var statusFilter = document.getElementById("baStatusFilter")?.value || "";

            this.filtered = this.data.filter(function (acc) {
                if (bankFilter && (acc.bank_name || "") !== bankFilter) return false;
                if (statusFilter && (acc.status || "").toLowerCase() !== statusFilter.toLowerCase()) return false;

                if (search) {
                    var hay = ((acc.bank_name || "") + " " + (acc.account_name || "") + " " +
                        (acc.account_number || "")).toLowerCase();
                    if (hay.indexOf(search) === -1) return false;
                }
                return true;
            });

            this.currentPage = 1;
            this.renderTable();
        },

        /**
         * Clear all filters
         */
        clearFilters: function () {
            var ids = ["baSearch", "baBankFilter", "baStatusFilter"];
            ids.forEach(function (id) {
                var el = document.getElementById(id);
                if (el) el.value = "";
            });
            this.filtered = [...this.data];
            this.currentPage = 1;
            this.renderTable();
        },

        /**
         * Populate bank filter dropdown
         */
        populateBankFilter: function () {
            var bankFilter = document.getElementById("baBankFilter");
            if (!bankFilter) return;

            var banks = [];
            var seen = {};
            this.data.forEach(function (acc) {
                var name = acc.bank_name || "";
                if (name && !seen[name]) {
                    seen[name] = true;
                    banks.push(name);
                }
            });
            banks.sort();

            var current = bankFilter.value;
            bankFilter.innerHTML = '<option value="">All Banks</option>';
            banks.forEach(function (b) {
                bankFilter.innerHTML += '<option value="' + b + '">' + b + '</option>';
            });
            bankFilter.value = current || "";
        },

        /**
         * View account details
         */
        viewAccount: async function (id) {
            this.statementAccountId = id;
            var fromEl = document.getElementById("baStatementFrom");
            var toEl = document.getElementById("baStatementTo");
            if (fromEl && !fromEl.value) fromEl.value = this.monthStart();
            if (toEl && !toEl.value) toEl.value = this.today();
            await this.reloadStatement();
            document.getElementById("baStatementCard")?.scrollIntoView({ behavior: "smooth", block: "start" });
        },

        reloadStatement: async function () {
            if (!this.statementAccountId) return;
            var card = document.getElementById("baStatementCard");
            var body = document.getElementById("baStatementBody");
            if (card) card.classList.remove("d-none");
            if (body) body.innerHTML = '<tr><td colspan="6" class="text-center py-4"><div class="spinner-border spinner-border-sm me-2"></div>Loading statement...</td></tr>';
            try {
                var response = await API.accounts.getBankAccountStatement(this.statementAccountId, {
                    from: document.getElementById("baStatementFrom")?.value || this.monthStart(),
                    to: document.getElementById("baStatementTo")?.value || this.today()
                });
                this.statement = response || null;
                this.renderStatement();
                this.loadSignoffs();
            } catch (error) {
                this.statement = null;
                if (body) body.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-danger">' + this.escapeHtml(error.message || "Unable to load statement") + '</td></tr>';
            }
        },

        renderStatement: function () {
            var statement = this.statement || {};
            var account = statement.account || {};
            var live = statement.live_balance || {};
            var title = document.getElementById("baStatementTitle");
            var meta = document.getElementById("baStatementMeta");
            var summary = document.getElementById("baStatementSummary");
            var body = document.getElementById("baStatementBody");
            if (title) title.textContent = (account.account_name || "Account") + " statement";
            if (meta) {
                meta.textContent = (account.bank_name || "") + " · " + (account.account_number || "") +
                    " · " + ((statement.period && statement.period.from) || "") + " to " + ((statement.period && statement.period.to) || "");
            }
            if (summary) {
                var liveText = live.balance_source === "kcb_live"
                    ? "KES " + this.formatCurrency(live.available_balance)
                    : (live.balance_message || "Live KCB balance unavailable");
                var expectedText = "KES " + this.formatCurrency(statement.expected_balance || live.expected_balance);
                var differenceText = live.balance_source === "kcb_live"
                    ? "KES " + this.formatCurrency(live.balance_difference)
                    : "Live comparison unavailable";
                summary.innerHTML =
                    this.summaryTile("Live KCB balance", liveText) +
                    this.summaryTile("Expected book balance", expectedText) +
                    this.summaryTile("Difference", differenceText) +
                    this.summaryTile("Opening book balance", "KES " + this.formatCurrency(statement.opening_balance)) +
                    this.summaryTile("Credits", "KES " + this.formatCurrency(statement.credits)) +
                    this.summaryTile("Debits", "KES " + this.formatCurrency(statement.debits)) +
                    this.summaryTile("Closing book balance", "KES " + this.formatCurrency(statement.closing_balance));
            }
            this.renderKcbStatement();
            if (!body) return;
            var lines = Array.isArray(statement.lines) ? statement.lines : [];
            if (!lines.length) {
                body.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted">No recorded movements in this period.</td></tr>';
                return;
            }
            var self = this;
            body.innerHTML = lines.map(function (line) {
                var credit = line.direction === "credit" ? self.formatCurrency(line.amount) : "";
                var debit = line.direction === "debit" ? self.formatCurrency(line.amount) : "";
                return "<tr>" +
                    "<td>" + self.escapeHtml(self.formatDate(line.occurred_at)) + "</td>" +
                    "<td><code>" + self.escapeHtml(line.reference || "-") + "</code></td>" +
                    "<td>" + self.escapeHtml(line.description || "") + "</td>" +
                    "<td class=\"text-end\">" + credit + "</td>" +
                    "<td class=\"text-end\">" + debit + "</td>" +
                    "<td class=\"text-end\">" + self.formatCurrency(line.running_balance) + "</td>" +
                    "</tr>";
            }).join("");
        },

        renderKcbStatement: function () {
            var kcb = (this.statement && this.statement.kcb_statement) || {};
            var body = document.getElementById("baKcbStatementBody");
            var meta = document.getElementById("baKcbStatementMeta");
            var lines = Array.isArray(kcb.lines) ? kcb.lines : [];
            if (meta) {
                meta.textContent = kcb.source === "kcb_live"
                    ? "Credits KES " + this.formatCurrency(kcb.credits) + " · Debits KES " + this.formatCurrency(kcb.debits) +
                      " · " + (kcb.not_in_school_records || 0) + " not in school records"
                    : (kcb.message || "KCB statement unavailable.");
            }
            if (!body) return;
            if (kcb.source !== "kcb_live") {
                body.innerHTML = '<tr><td colspan="7" class="text-center py-3 text-muted">' + this.escapeHtml(kcb.message || "KCB statement unavailable.") + '</td></tr>';
                return;
            }
            if (!lines.length) {
                body.innerHTML = '<tr><td colspan="7" class="text-center py-3 text-muted">KCB shows no movements in this period.</td></tr>';
                return;
            }
            var self = this;
            var recordedLabels = { payment: "Receipted", payout: "Payout", bank_movement: "Bank movement", unmatched_queue: "Awaiting allocation" };
            body.innerHTML = lines.map(function (line, index) {
                var action = line.direction === "credit"
                    ? '<button class="btn btn-sm btn-outline-dark py-0" data-kw-onclick="BankAccountsController.holdKcbCredit(' + index + ')">Send to unmatched payments</button>'
                    : '<button class="btn btn-sm btn-outline-dark py-0" data-kw-onclick="BankAccountsController.recordFromKcb(' + index + ')">Record</button>';
                var recorded = line.in_school_records
                    ? '<span class="badge bg-success-subtle text-success">' + self.escapeHtml(recordedLabels[line.recorded_as] || "Recorded") + '</span>'
                    : '<span class="badge bg-warning-subtle text-warning-emphasis me-2">Not recorded</span>' + action;
                return "<tr>" +
                    "<td>" + self.escapeHtml(self.formatDate(line.date)) + "</td>" +
                    "<td><code>" + self.escapeHtml(line.reference || "-") + "</code></td>" +
                    "<td>" + self.escapeHtml(line.narration || "") + "</td>" +
                    "<td class=\"text-end\">" + (line.direction === "credit" ? self.formatCurrency(line.amount) : "") + "</td>" +
                    "<td class=\"text-end\">" + (line.direction === "debit" ? self.formatCurrency(line.amount) : "") + "</td>" +
                    "<td class=\"text-end\">" + (line.balance === null || line.balance === undefined ? "" : self.formatCurrency(line.balance)) + "</td>" +
                    "<td>" + recorded + "</td>" +
                    "</tr>";
            }).join("");
        },

        exportKcbStatementCSV: function () {
            if (!this.canExportBank()) {
                this.showNotification("You do not have permission to export.", "error");
                return;
            }
            var kcb = (this.statement && this.statement.kcb_statement) || {};
            var lines = Array.isArray(kcb.lines) ? kcb.lines : [];
            var headers = ["Date", "Bank reference", "Narration", "Credit", "Debit", "Bank balance", "School records"];
            var rows = lines.map(function (line) {
                return [
                    line.date || "",
                    (line.reference || "").replace(/,/g, " "),
                    (line.narration || "").replace(/,/g, " "),
                    line.direction === "credit" ? line.amount : "",
                    line.direction === "debit" ? line.amount : "",
                    line.balance === null || line.balance === undefined ? "" : line.balance,
                    line.in_school_records ? "Recorded" : "Not recorded"
                ];
            });
            var csv = [headers.join(",")].concat(rows.map(function (r) { return r.join(","); })).join("\n");
            KingswayFileLifecycle.exportText(csv, "kcb_bank_statement_" + new Date().toISOString().split("T")[0] + ".csv", "text/csv");
            this.showNotification("Export completed", "success");
        },

        queryTransaction: async function () {
            var input = document.getElementById("baTxnQueryRef");
            var out = document.getElementById("baTxnQueryResult");
            var reference = (input?.value || "").trim();
            if (!this.statementAccountId || !out) return;
            if (!reference) {
                out.innerHTML = '<div class="alert alert-warning py-2 mb-0">Enter the bank reference to check.</div>';
                return;
            }
            out.innerHTML = '<div class="text-muted small"><span class="spinner-border spinner-border-sm me-2"></span>Checking with KCB...</div>';
            try {
                var r = await API.accounts.queryBankTransaction(this.statementAccountId, reference) || {};
                if (!r.found) {
                    out.innerHTML = '<div class="alert alert-secondary py-2 mb-0">KCB did not find ' + this.escapeHtml(reference) + '. ' + this.escapeHtml(r.message || "") + '</div>';
                    return;
                }
                var where = r.touches_this_account
                    ? (r.direction === "credit" ? "Credited to this account." : "Debited from this account.")
                    : "It did not move money on this account.";
                var books = r.in_school_records ? "It is in the school records." : "It is not in the school records yet.";
                out.innerHTML = '<div class="alert ' + (r.touches_this_account && !r.in_school_records ? "alert-warning" : "alert-success") + ' py-2 mb-0">' +
                    '<strong>' + this.escapeHtml(r.reference) + '</strong> · ' + this.escapeHtml(r.currency || "KES") + ' ' + this.formatCurrency(r.amount) +
                    (r.transaction_date ? ' · ' + this.escapeHtml(this.formatDate(r.transaction_date)) : '') +
                    (r.narration ? ' · ' + this.escapeHtml(r.narration) : '') +
                    '<br>' + where + ' ' + books + '</div>';
            } catch (error) {
                out.innerHTML = '<div class="alert alert-danger py-2 mb-0">' + this.escapeHtml(error.message || "KCB transaction query failed") + '</div>';
            }
        },

        /**
         * Export data as CSV
         */
        canExportBank: function () {
            if (!window.AuthContext?.canExport) return true;
            return window.AuthContext.canExport("finance") || window.AuthContext.canExport("finance_bank");
        },

        canPrintBank: function () {
            if (!window.AuthContext?.canPrint) return true;
            return window.AuthContext.canPrint("finance") || window.AuthContext.canPrint("finance_bank");
        },

        exportCSV: function () {
            if (!this.canExportBank()) {
                this.showNotification("You do not have permission to export.", "error");
                return;
            }
            var headers = ["#", "Bank Name", "Account Name", "Account Number", "Live Balance (KES)", "Expected Book (KES)", "Difference (KES)", "Status", "Balance checked"];
            var self = this;
            var rows = this.filtered.map(function (acc, i) {
                return [
                    i + 1,
                    (acc.bank_name || "").replace(/,/g, " "),
                    (acc.account_name || "").replace(/,/g, " "),
                    acc.account_number || "",
                    acc.balance_source === "kcb_live" ? (acc.balance || 0) : "",
                    acc.expected_balance || 0,
                    acc.balance_source === "kcb_live" ? (acc.balance_difference || 0) : "",
                    acc.status || "",
                    self.formatBalanceChecked(acc).replace(/,/g, " ")
                ];
            });

            var csv = [headers.join(",")].concat(rows.map(function (r) { return r.join(","); })).join("\n");
            KingswayFileLifecycle.exportText(csv, "bank_accounts_" + new Date().toISOString().split("T")[0] + ".csv", "text/csv");
            this.showNotification("Export completed", "success");
        },

        exportStatementCSV: function () {
            if (!this.canExportBank()) {
                this.showNotification("You do not have permission to export.", "error");
                return;
            }
            var lines = Array.isArray(this.statement?.lines) ? this.statement.lines : [];
            var headers = ["Date", "Reference", "Description", "Credit", "Debit", "Running balance"];
            var self = this;
            var rows = lines.map(function (line) {
                return [
                    self.formatDate(line.occurred_at),
                    (line.reference || "").replace(/,/g, " "),
                    (line.description || "").replace(/,/g, " "),
                    line.direction === "credit" ? line.amount : "",
                    line.direction === "debit" ? line.amount : "",
                    line.running_balance
                ];
            });
            var csv = [headers.join(",")].concat(rows.map(function (r) { return r.join(","); })).join("\n");
            KingswayFileLifecycle.exportText(csv, "bank_account_statement_" + new Date().toISOString().split("T")[0] + ".csv", "text/csv");
            this.showNotification("Export completed", "success");
        },

        printPage: function () {
            if (!this.canPrintBank()) {
                this.showNotification("You do not have permission to print.", "error");
                return;
            }
            window.print();
        },

        // ====================================================================
        // Pagination
        // ====================================================================

        renderPagination: function () {
            var pagination = document.getElementById("baPagination");
            if (!pagination) return;

            var totalPages = Math.max(1, Math.ceil(this.filtered.length / this.perPage));
            if (totalPages <= 1) {
                pagination.innerHTML = "";
                return;
            }

            var html = "";
            html += '<li class="page-item ' + (this.currentPage === 1 ? "disabled" : "") + '">' +
                '<a class="page-link" href="#" data-kw-onclick="BankAccountsController.goToPage(' + (this.currentPage - 1) + '); return false;">&laquo;</a></li>';

            for (var i = 1; i <= totalPages; i++) {
                if (i === 1 || i === totalPages || (i >= this.currentPage - 2 && i <= this.currentPage + 2)) {
                    html += '<li class="page-item ' + (i === this.currentPage ? "active" : "") + '">' +
                        '<a class="page-link" href="#" data-kw-onclick="BankAccountsController.goToPage(' + i + '); return false;">' + i + '</a></li>';
                } else if (i === this.currentPage - 3 || i === this.currentPage + 3) {
                    html += '<li class="page-item disabled"><a class="page-link">...</a></li>';
                }
            }

            html += '<li class="page-item ' + (this.currentPage === totalPages ? "disabled" : "") + '">' +
                '<a class="page-link" href="#" data-kw-onclick="BankAccountsController.goToPage(' + (this.currentPage + 1) + '); return false;">&raquo;</a></li>';

            pagination.innerHTML = html;
        },

        goToPage: function (page) {
            var totalPages = Math.max(1, Math.ceil(this.filtered.length / this.perPage));
            if (page >= 1 && page <= totalPages) {
                this.currentPage = page;
                this.renderTable();
            }
        },

        updateTableInfo: function (total) {
            var el = document.getElementById("baTableInfo");
            if (!el) return;
            if (total === 0) {
                el.textContent = "Showing 0 records";
            } else {
                var start = (this.currentPage - 1) * this.perPage + 1;
                var end = Math.min(this.currentPage * this.perPage, total);
                el.textContent = "Showing " + start + " to " + end + " of " + total + " records";
            }
        },

        // ====================================================================
        // Utilities
        // ====================================================================

        getStatusBadge: function (status) {
            var s = (status || "Active").toLowerCase();
            var map = {
                active: '<span class="badge bg-success">Active</span>',
                pending_verification: '<span class="badge bg-warning text-dark">Pending verification</span>',
                suspended: '<span class="badge bg-warning text-dark">Suspended</span>',
                closed: '<span class="badge bg-danger">Closed</span>'
            };
            return map[s] || '<span class="badge bg-secondary">' + (status || "Unknown") + '</span>';
        },

        formatCurrency: function (amount) {
            return parseFloat(amount || 0).toLocaleString("en-KE", {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });
        },

        formatBalance: function (acc) {
            if (acc.balance_source === "kcb_live") {
                return "KES " + this.formatCurrency(acc.balance);
            }
            if (acc.balance_source === "not_kcb") {
                return "Not a KCB account";
            }
            return "Unavailable";
        },

        formatDifference: function (acc) {
            if (acc.balance_source !== "kcb_live") return "—";
            var text = this.formatCurrency(acc.balance_difference);
            return acc.balance_mismatch ? '<span class="text-danger fw-bold">' + text + "</span>" : text;
        },

        openMovementModal: function (accountId) {
            var select = document.getElementById("baMovementAccount");
            if (select) {
                select.innerHTML = this.data.map(function (acc) {
                    return '<option value="' + acc.id + '">' +
                        String(acc.account_name || "Account").replace(/</g, "") +
                        " · " + String(acc.account_number || "") +
                        "</option>";
                }).join("");
                if (accountId) select.value = String(accountId);
                else if (this.statementAccountId) select.value = String(this.statementAccountId);
            }
            var dateEl = document.getElementById("baMovementDate");
            if (dateEl && !dateEl.value) dateEl.value = this.today();
            this.syncMovementFields();
            bootstrap.Modal.getOrCreateInstance(document.getElementById("baMovementModal")).show();
        },

        holdKcbCredit: async function (index) {
            var lines = (this.statement && this.statement.kcb_statement && this.statement.kcb_statement.lines) || [];
            var line = lines[index];
            if (!line || !this.statementAccountId) return;
            try {
                await API.accounts.holdKcbStatementCredit(this.statementAccountId, line.reference, String(line.date || "").slice(0, 10));
                this.showNotification("Sent to unmatched payments. Assign it to the learner there.", "success");
                await this.reloadStatement();
            } catch (error) {
                this.showNotification(error.message || "Could not send the credit to unmatched payments", "error");
            }
        },

        loadSignoffs: async function () {
            var body = document.getElementById("baSignoffBody");
            var monthEl = document.getElementById("baSignoffMonth");
            if (monthEl && !monthEl.value) {
                var d = new Date();
                d.setDate(1);
                d.setMonth(d.getMonth() - 1);
                monthEl.value = d.toISOString().slice(0, 7);
            }
            if (!body || !this.statementAccountId) return;
            try {
                var response = await API.accounts.getBankReconciliations(this.statementAccountId) || {};
                this.signoffs = Array.isArray(response.signoffs) ? response.signoffs : [];
            } catch (error) {
                this.signoffs = [];
                body.innerHTML = '<tr><td colspan="7" class="text-center py-3 text-danger">' + this.escapeHtml(error.message || "Unable to load sign-offs") + '</td></tr>';
                return;
            }
            if (!this.signoffs.length) {
                body.innerHTML = '<tr><td colspan="7" class="text-center py-3 text-muted">No months signed off yet.</td></tr>';
                return;
            }
            var self = this;
            body.innerHTML = this.signoffs.map(function (s) {
                return "<tr>" +
                    "<td>" + self.escapeHtml(s.period_month) + "</td>" +
                    "<td class=\"text-end\">" + self.formatCurrency(s.bank_closing_balance) + "</td>" +
                    "<td class=\"text-end\">" + self.formatCurrency(s.book_closing_balance) + "</td>" +
                    "<td>" + (s.bank_balance_source === "kcb_statement" ? "KCB statement" : "Entered") + "</td>" +
                    "<td class=\"text-end\">" + self.escapeHtml(String(s.statement_lines || 0)) + "</td>" +
                    "<td>" + self.escapeHtml(s.notes || "") + "</td>" +
                    "<td>" + self.escapeHtml(self.formatDate(s.signed_at)) + "</td>" +
                    "</tr>";
            }).join("");
        },

        signOffMonth: async function () {
            var out = document.getElementById("baSignoffResult");
            if (!this.statementAccountId || !out) return;
            var payload = {
                month: document.getElementById("baSignoffMonth")?.value || "",
                notes: document.getElementById("baSignoffNotes")?.value || ""
            };
            var bank = document.getElementById("baSignoffBank")?.value;
            if (bank !== undefined && bank !== "") payload.bank_closing_balance = bank;
            try {
                await API.accounts.signOffBankReconciliation(this.statementAccountId, payload);
                out.innerHTML = '<div class="alert alert-success py-2 mb-0">' + this.escapeHtml(payload.month) + ' signed off.</div>';
                await this.loadSignoffs();
            } catch (error) {
                out.innerHTML = '<div class="alert alert-warning py-2 mb-0">' + this.escapeHtml(error.message || "Could not sign off") + '</div>';
            }
        },

        exportSignoffsCSV: function () {
            if (!this.canExportBank()) {
                this.showNotification("You do not have permission to export.", "error");
                return;
            }
            var headers = ["Month", "Bank closing", "Book closing", "Bank balance from", "Statement lines", "Notes", "Signed off"];
            var rows = (this.signoffs || []).map(function (s) {
                return [
                    s.period_month,
                    s.bank_closing_balance,
                    s.book_closing_balance,
                    s.bank_balance_source === "kcb_statement" ? "KCB statement" : "Entered",
                    s.statement_lines || 0,
                    (s.notes || "").replace(/,/g, " "),
                    s.signed_at || ""
                ];
            });
            var csv = [headers.join(",")].concat(rows.map(function (r) { return r.join(","); })).join("\n");
            KingswayFileLifecycle.exportText(csv, "bank_reconciliation_signoffs_" + new Date().toISOString().split("T")[0] + ".csv", "text/csv");
            this.showNotification("Export completed", "success");
        },

        recordFromKcb: function (index) {
            var lines = (this.statement && this.statement.kcb_statement && this.statement.kcb_statement.lines) || [];
            var line = lines[index];
            if (!line || line.direction !== "debit") return;
            var type = /charge|fee|excise|commission|ledger/i.test(line.narration || "") ? "charge" : "withdrawal";
            this.openMovementModal(this.statementAccountId);
            var set = function (id, value) { var el = document.getElementById(id); if (el) el.value = value; };
            set("baMovementType", type);
            set("baMovementAmount", line.amount);
            set("baMovementDate", String(line.date || "").slice(0, 10) || this.today());
            set("baMovementReference", line.reference || "");
            set("baMovementNarration", line.narration || "");
            this.syncMovementFields();
        },

        syncMovementFields: function () {
            var type = document.getElementById("baMovementType")?.value || "withdrawal";
            var wrap = document.getElementById("baMovementChannelWrap");
            if (wrap) wrap.classList.toggle("d-none", type !== "withdrawal");
        },

        saveMovement: async function () {
            var accountId = document.getElementById("baMovementAccount")?.value;
            var type = document.getElementById("baMovementType")?.value || "withdrawal";
            var payload = {
                movement_type: type,
                channel: document.getElementById("baMovementChannel")?.value || "other",
                amount: document.getElementById("baMovementAmount")?.value,
                transaction_date: document.getElementById("baMovementDate")?.value,
                reference: document.getElementById("baMovementReference")?.value,
                narration: document.getElementById("baMovementNarration")?.value
            };
            if (!accountId) {
                this.showNotification("Select a bank account", "error");
                return;
            }
            try {
                if (type === "withdrawal") {
                    await API.accounts.recordBankAccountWithdrawal(accountId, payload);
                } else {
                    await API.accounts.recordBankAccountMovement(accountId, payload);
                }
                bootstrap.Modal.getInstance(document.getElementById("baMovementModal"))?.hide();
                document.getElementById("baMovementForm")?.reset();
                this.showNotification("Bank movement recorded", "success");
                await this.loadData();
                if (this.statementAccountId) await this.reloadStatement();
            } catch (error) {
                this.showNotification(error.message || "Unable to record bank movement", "error");
            }
        },

        formatBalanceChecked: function (acc) {
            if (acc.balance_source === "kcb_live" && acc.balance_inquired_at) {
                return this.formatDate(acc.balance_inquired_at);
            }
            return acc.balance_message || "Not checked";
        },

        summaryTile: function (label, value) {
            return '<div class="col-md"><div class="border rounded p-3 h-100"><div class="small text-muted">' +
                this.escapeHtml(label) + '</div><div class="fw-bold">' + this.escapeHtml(value) + "</div></div></div>";
        },

        monthStart: function () {
            var d = new Date();
            return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-01";
        },

        today: function () {
            return new Date().toISOString().split("T")[0];
        },

        formatDate: function (value) {
            if (!value) return "-";
            var d = new Date(value);
            if (isNaN(d.getTime())) return value;
            return d.toLocaleDateString("en-KE", { year: "numeric", month: "short", day: "numeric" });
        },

        escapeHtml: function (str) {
            if (!str && str !== 0) return "";
            return String(str)
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#39;");
        },

        showNotification: async function (message, type) {
            if (typeof showNotification === "function") {
                showNotification(message, type || "info");
            } else {
                await window.infoDialog('Notice', message);
            }
        },

        getHeaders: function () {
            var headers = { "Content-Type": "application/json" };
            if (typeof AuthContext !== "undefined") {
                var token = AuthContext.getToken ? AuthContext.getToken() : null;
                if (token) headers["Authorization"] = "Bearer " + token;
            }
            return headers;
        }
    };

    window.BankAccountsController = BankAccountsController;

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => BankAccountsController.init().catch(() => {}));
    } else {
        BankAccountsController.init().catch(() => {});
    }
})();
