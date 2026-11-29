const AlumniController = {
    state: {
        allAlumni: [],
        alumni: [],
        graduationYears: [],
        classes: [],
    },

    async init() {
        await window.AuthContext?.ready?.();
        if (!window.AuthContext?.isAuthenticated()) return;
        // RBAC (the server checks the same): only the School Administrator
        // (alumni_deactivate) deactivates or reactivates alumni records.
        this.canDeactivate = Boolean(window.AuthContext?.canAct?.('alumni_deactivate'));
        this.bindEvents();
        await this.loadData();
    },

    async loadData() {
        try {
            this.showTableLoading();
            const result = await window.API.apiCall('/students/alumni-get', 'GET');
            const alumni = result?.data ?? result ?? [];

            this.state.allAlumni = Array.isArray(alumni) ? alumni : [];
            this.state.alumni = [...this.state.allAlumni];
            this.deriveFilters();
            this.updateStats();
            this.renderTable();
        } catch (error) {
            console.error('Error loading alumni:', error);
            this.showNotification('Error loading alumni data', 'error');
        }
    },

    deriveFilters() {
        const years = new Set();
        const classes = new Set();
        this.state.allAlumni.forEach(a => {
            if (a.graduating_class_of) years.add(Number(a.graduating_class_of));
            if (a.class_name) classes.add(a.class_name);
        });
        this.state.graduationYears = [...years].sort((a, b) => b - a);
        this.state.classes = [...classes].sort();

        const yearSel = document.getElementById('filterYear');
        if (yearSel) {
            yearSel.innerHTML = '<option value="">All Graduating Classes</option>' +
                this.state.graduationYears.map(y => `<option value="${y}">Class of ${y}</option>`).join('');
        }

        const classSel = document.getElementById('filterClass');
        if (classSel) {
            classSel.innerHTML = '<option value="">All Classes</option>' +
                this.state.classes.map(c => `<option value="${c}">${this.esc(c)}</option>`).join('');
        }
    },

    bindEvents() {
        const search = document.getElementById('searchAlumni');
        if (search) search.addEventListener('input', () => this.applyFilters());

        const year = document.getElementById('filterYear');
        if (year) year.addEventListener('change', () => this.applyFilters());

        const cls = document.getElementById('filterClass');
        if (cls) cls.addEventListener('change', () => this.applyFilters());

        const active = document.getElementById('filterActive');
        if (active) active.addEventListener('change', () => this.applyFilters());

        const exportBtn = document.getElementById('exportAlumni');
        if (exportBtn) exportBtn.addEventListener('click', () => this.exportCSV());
    },

    applyFilters() {
        const search = document.getElementById('searchAlumni')?.value?.toLowerCase() || '';
        const year = document.getElementById('filterYear')?.value || '';
        const cls = document.getElementById('filterClass')?.value || '';
        const active = document.getElementById('filterActive')?.value || '';

        let filtered = [...this.state.allAlumni];

        if (search) {
            filtered = filtered.filter(a =>
                (a.first_name || '').toLowerCase().includes(search) ||
                (a.middle_name || '').toLowerCase().includes(search) ||
                (a.last_name || '').toLowerCase().includes(search) ||
                `${a.first_name || ''} ${a.last_name || ''}`.toLowerCase().includes(search) ||
                (a.admission_no || '').toLowerCase().includes(search)
            );
        }
        if (year) filtered = filtered.filter(a => String(a.graduating_class_of) === year);
        if (cls) filtered = filtered.filter(a => a.class_name === cls);
        if (active !== '') filtered = filtered.filter(a => String(a.is_active_alumni ?? 1) === active);

        this.state.alumni = filtered;
        this.renderTable();
    },

    updateStats() {
        const all = this.state.allAlumni;
        // The most recent graduating class (e.g. "Class of 2026"), not the
        // calendar year: Grade 9 graduates in the outgoing academic year.
        const latestClass = Math.max(0, ...all.map(a => Number(a.graduating_class_of) || 0));
        const el = (id, val) => {
            const e = document.getElementById(id);
            if (e) e.textContent = val;
        };
        el('totalAlumni', all.length);
        el('recentAlumni', latestClass ? all.filter(a => Number(a.graduating_class_of) === latestClass).length : 0);
        el('activeAlumni', all.filter(a => (a.contact_email || a.contact_phone) && (a.is_active_alumni ?? 1) == 1).length);
    },

    /** "Class of 2026 (2026/2027)": the graduating class is named by the
     *  academic year the learners completed their final class in. */
    classOf(a) {
        if (!a || !a.graduating_class_of) return a?.graduation_year || '--';
        return `Class of ${a.graduating_class_of}` + (a.graduation_year ? ` (${a.graduation_year})` : '');
    },

    renderTable() {
        const tbody = document.querySelector('#alumniTable tbody');
        if (!tbody) return;

        if (this.state.alumni.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">No alumni found</td></tr>';
            return;
        }

        tbody.innerHTML = this.state.alumni.map((a, i) => {
            const name = `${a.first_name || ''} ${a.middle_name || ''} ${a.last_name || ''}`.trim();
            const contact = [a.contact_email, a.contact_phone].filter(Boolean).join(', ') || '--';
            const active = (a.is_active_alumni ?? 1) == 1;
            return `
                <tr>
                    <td>${i + 1}</td>
                    <td>${this.esc(a.admission_no || '--')}</td>
                    <td><strong>${this.esc(name)}</strong></td>
                    <td>${this.esc(this.classOf(a))}</td>
                    <td>${this.esc(a.class_name || '--')}</td>
                    <td>${this.esc(a.stream_name || '--')}</td>
                    <td><small>${this.esc(contact)}</small></td>
                    <td>${active ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>'}</td>
                    <td>
                        <div class="btn-group btn-group-sm">
                            <button class="btn btn-outline-primary" data-kw-onclick="AlumniController.viewAlumni(${i})" title="View"><i class="fas fa-eye"></i></button>
                            <button class="btn btn-outline-info" data-kw-onclick="AlumniController.editAlumni(${i})" title="Edit" data-year-write><i class="fas fa-edit"></i></button>
                            ${this.canDeactivate ? (active
                                ? `<button class="btn btn-outline-warning" data-kw-onclick="AlumniController.deactivateAlumni(${i})" title="Deactivate"><i class="fas fa-user-slash"></i></button>`
                                : `<button class="btn btn-outline-success" data-kw-onclick="AlumniController.reactivateAlumni(${i})" title="Reactivate"><i class="fas fa-user-check"></i></button>`) : ''}
                        </div>
                    </td>
                </tr>`;
        }).join('');
    },

    async viewAlumni(index) {
        const a = this.state.alumni[index];
        if (!a) return;
        this.showModal('Alumni Record', '<div class="text-center text-muted py-5"><div class="spinner-border spinner-border-sm me-2"></div>Loading the full record…</div>');
        let rec;
        try {
            const res = await window.API.apiCall(`/students/alumni-profile/${a.student_id || a.id}`, 'GET');
            rec = res?.data ?? res;
            if (!rec?.learner) throw new Error(res?.message || 'not found');
        } catch (err) {
            this.setModalBody(`<div class="alert alert-danger mb-0">The alumni record could not be loaded. ${this.esc(err?.message || '')}</div>`);
            return;
        }
        this.setModalBody(this.renderRecord(rec, a), true);
    },

    renderRecord(rec, row) {
        const e = (v) => this.esc(v ?? '');
        const dash = (v) => (v === null || v === undefined || String(v).trim() === '') ? '<span class="text-muted">—</span>' : this.esc(v);
        const date = (v) => v ? this.esc(String(v).slice(0, 10)) : '<span class="text-muted">—</span>';
        const money = (v) => 'KES ' + Number(v || 0).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const field = (label, value) => `<div class="col-sm-6 col-lg-4 mb-2"><div class="small text-muted">${label}</div><div class="fw-semibold">${value}</div></div>`;
        const section = (icon, title, body) => `<div class="border rounded-3 p-3 mb-3"><h6 class="fw-bold mb-3"><i class="${icon} me-2 text-primary"></i>${title}</h6>${body}</div>`;
        const table = (heads, rows, empty) => rows.length
            ? `<div class="table-responsive"><table class="table table-sm table-bordered align-middle mb-0"><thead class="table-light"><tr>${heads.map(h => `<th>${h}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody></table></div>`
            : `<div class="text-muted small">${empty}</div>`;

        const L = rec.learner || {};
        const G = rec.graduation || row || {};
        const P = rec.alumni || {};
        const active = Number(P.is_active ?? 1) === 1;
        let age = '';
        if (L.dob) {
            const d = new Date(L.dob), n = new Date();
            age = n.getFullYear() - d.getFullYear() - ((n.getMonth() < d.getMonth() || (n.getMonth() === d.getMonth() && n.getDate() < d.getDate())) ? 1 : 0);
        }
        const initials = `${(L.first_name || '?')[0]}${(L.last_name || '')[0] || ''}`.toUpperCase();
        const photo = L.photo_url
            ? `<img src="${e(L.photo_url)}" alt="" class="rounded-circle border" style="width:84px;height:84px;object-fit:cover;">`
            : `<div class="rounded-circle bg-primary-subtle text-primary d-flex align-items-center justify-content-center fw-bold fs-3" style="width:84px;height:84px;">${e(initials)}</div>`;

        const header = `
            <div class="d-flex align-items-center gap-3 mb-3 flex-wrap">
                ${photo}
                <div class="flex-grow-1">
                    <h5 class="fw-bold mb-1">${e(L.full_name)}</h5>
                    <div class="small text-muted">Adm No <strong>${e(L.admission_no || '—')}</strong> · ${e(this.classOf(G))}</div>
                    <div class="mt-1">
                        ${active ? '<span class="badge bg-success">Active alumnus</span>' : '<span class="badge bg-secondary">Inactive</span>'}
                        ${L.student_type ? `<span class="badge bg-info-subtle text-info-emphasis border ms-1">${e(L.student_type)}</span>` : ''}
                        ${rec.family ? `<span class="badge bg-light text-dark border ms-1"><i class="fas fa-home me-1"></i>${e(rec.family)}</span>` : ''}
                    </div>
                </div>
                <button type="button" class="btn btn-sm btn-outline-secondary d-print-none" data-kw-onclick="AlumniController.printRecord()"><i class="fas fa-print me-1"></i>Print</button>
            </div>`;

        const learner = section('fas fa-id-card', 'Learner', `<div class="row">
            ${field('Full name', dash(L.full_name))}
            ${field('Admission number', dash(L.admission_no))}
            ${field('Assessment number (KNEC)', dash(L.assessment_number))}
            ${field('NEMIS / UPI', dash(L.nemis_number))}
            ${field('Gender', dash(L.gender))}
            ${field('Date of birth', L.dob ? `${date(L.dob)}${age !== '' ? ` <span class="text-muted fw-normal">(${age} yrs)</span>` : ''}` : dash(null))}
            ${field('Learner type', dash(L.student_type))}
            ${field('Blood group', dash(L.blood_group))}
            ${field('Admitted on', date(L.admission_date))}
            ${field('Joined through', dash(L.entry_source))}
            ${field('Record status', dash(L.status))}
        </div>`);

        const graduation = section('fas fa-graduation-cap', 'Graduation', `<div class="row">
            ${field('Graduating class', dash(this.classOf(G)))}
            ${field('Final class', dash(G.class_name))}
            ${field('Stream', dash(G.stream_name))}
            ${field('Graduated on', date(G.executed_at || G.decided_at))}
            ${field('Final grade', P.final_grade ? dash(P.final_grade) : dash(row?.final_grade))}
            ${field('Notes', dash(G.reason))}
        </div>`);

        const history = section('fas fa-school', 'School history', table(
            ['Academic year', 'Class', 'Stream', 'Status', 'Enrolled on'],
            (rec.enrolments || []).map(r => `<tr><td>${e(r.year_code)}</td><td>${e(r.class_name || '—')}</td><td>${e(r.stream_name || '—')}</td><td>${e(r.enrollment_status || '—')}</td><td>${r.enrolled_on ? e(String(r.enrolled_on).slice(0, 10)) : '—'}</td></tr>`),
            'No enrolment history recorded.'));

        const family = section('fas fa-users', 'Family & guardians', `
            <div class="small mb-2">Household: <strong>${rec.family ? e(rec.family) : '<span class="text-muted">not in a household</span>'}</strong></div>
            ${table(['Name', 'Relationship', 'Phone', 'Email', 'Contact'],
                (rec.parents || []).map(p => `<tr><td>${e(p.name)}</td><td>${e(p.relationship || '—')}</td><td>${p.phone ? `<a href="tel:${e(p.phone)}">${e(p.phone)}</a>` : '—'}</td><td>${p.email ? `<a href="mailto:${e(p.email)}">${e(p.email)}</a>` : '—'}</td><td>${Number(p.is_primary_contact) ? '<span class="badge bg-primary">Primary</span> ' : ''}${Number(p.is_emergency_contact) ? '<span class="badge bg-warning text-dark">Emergency</span>' : ''}</td></tr>`),
                'No parents or guardians linked.')}`);

        let fees = '';
        if (rec.fees && rec.can?.fees) {
            const t = Number(rec.fees.total || 0);
            const rows = (rec.fees.by_year || []).map(r => `<tr><td>${e(r.academic_year)}</td><td class="text-end">${money(r.due)}</td><td class="text-end">${money(r.relief)}</td><td class="text-end">${money(r.paid)}</td><td class="text-end">${money(r.credited)}</td><td class="text-end fw-semibold ${Number(r.balance) > 0 ? 'text-danger' : 'text-success'}">${money(r.balance)}</td></tr>`);
            fees = section('fas fa-coins', 'Fees', rec.fees.available
                ? `<div class="mb-2">${t > 0 ? `<span class="badge bg-danger">Owes ${money(t)}</span>` : t < 0 ? `<span class="badge bg-info">Overpaid ${money(-t)}</span>` : '<span class="badge bg-success">Fully cleared</span>'}</div>
                   ${table(['Year', 'Billed', 'Relief', 'Paid', 'Credited', 'Balance'], rows, 'No fee records.')}
                   <div class="small text-muted mt-1">Balance = billed − relief − paid − credited, per year.</div>`
                : '<div class="text-muted small">Fee balances are being refreshed; try again shortly.</div>');
        }

        const national = section('fas fa-award', 'National assessments (KNEC)', table(
            ['Assessment', 'Year', 'Learning area', 'Score', '%', 'Grade', 'Points'],
            (rec.national_results || []).map(r => `<tr><td>${e(r.exam_type)}</td><td>${e(r.exam_year)}</td><td>${e(r.learning_area || '—')}</td><td>${r.score !== null ? `${e(r.score)}${r.max_score ? ' / ' + e(r.max_score) : ''}` : '—'}</td><td>${r.percentage !== null ? e(r.percentage) : '—'}</td><td>${e(r.cbc_grade || '—')}</td><td>${e(r.points ?? '—')}</td></tr>`),
            'No national assessment results recorded.'));

        const discipline = (rec.discipline && rec.can?.discipline)
            ? section('fas fa-gavel', 'Conduct', `<div class="row">
                ${field('Discipline cases while at school', e(rec.discipline.cases))}
                ${field('Still open', rec.discipline.open ? `<span class="text-danger">${e(rec.discipline.open)}</span>` : '0')}
                ${field('Conduct grade', dash(P.conduct_grade))}
              </div>`)
            : '';

        const alumni = section('fas fa-address-book', 'Alumni details', `<div class="row">
            ${field('Email', P.contact_email ? `<a href="mailto:${e(P.contact_email)}">${e(P.contact_email)}</a>` : dash(null))}
            ${field('Phone', P.contact_phone ? `<a href="tel:${e(P.contact_phone)}">${e(P.contact_phone)}</a>` : dash(null))}
            ${field('Next school', dash(P.next_school))}
            ${field('Career interest', dash(P.career_interest))}
            ${field('Last contacted', date(P.last_contact_date))}
            ${field('Status', active ? 'Active' : `Inactive since ${date(P.deactivated_at)}${P.deactivation_reason ? ` — ${e(P.deactivation_reason)}` : ''}`)}
            <div class="col-12 mb-2"><div class="small text-muted">Awards / achievements</div><div>${dash(P.awards)}</div></div>
            <div class="col-12"><div class="small text-muted">Notes</div><div style="white-space:pre-line">${dash(P.notes)}</div></div>
        </div>`);

        return `<div id="alumniRecord">${header}${learner}${graduation}${history}${family}${fees}${national}${discipline}${alumni}</div>`;
    },

    setModalBody(html, wide = false) {
        const modal = document.getElementById('dynamicModal');
        if (!modal) return;
        modal.querySelector('.modal-body').innerHTML = html;
        modal.querySelector('.modal-dialog')?.classList.toggle('modal-xl', wide);
    },

    printRecord() {
        if (window.AuthContext?.canPrint && !window.AuthContext.canPrint('students')) {
            this.showNotification('You do not have permission to print learner records.', 'error');
            return;
        }
        const node = document.getElementById('alumniRecord');
        if (!node) return;
        const w = window.open('', '_blank');
        if (!w) return;
        const css = [...document.querySelectorAll('link[rel="stylesheet"]')].map(l => `<link rel="stylesheet" href="${l.href}">`).join('');
        w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>Alumni record</title>${css}<style>@page{size:A4;margin:12mm}body{padding:12px}.d-print-none{display:none!important}</style></head><body>${node.outerHTML}</body></html>`);
        w.document.close();
        w.addEventListener('load', () => { w.focus(); w.print(); });
    },

    editAlumni(index) {
        const a = this.state.alumni[index];
        if (!a) return;
        const name = `${a.first_name || ''} ${a.middle_name || ''} ${a.last_name || ''}`.trim();
        this.showModal('Edit Alumni', `
            <form id="editAlumniForm">
                <p><strong>${this.esc(name)}</strong> (${this.esc(a.admission_no || '')})</p>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Contact Email</label>
                        <input type="email" class="form-control" name="contact_email" value="${this.esc(a.contact_email || '')}">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Contact Phone</label>
                        <input type="tel" class="form-control" name="contact_phone" value="${this.esc(a.contact_phone || '')}">
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Next School</label>
                        <input type="text" class="form-control" name="next_school" value="${this.esc(a.next_school || '')}">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Career Interest</label>
                        <input type="text" class="form-control" name="career_interest" value="${this.esc(a.career_interest || '')}">
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Conduct Grade</label>
                        <select class="form-select" name="conduct_grade">
                            <option value="">-- Select --</option>
                            ${['Excellent', 'Very Good', 'Good', 'Fair', 'Poor'].map(g =>
                                `<option value="${g}" ${a.conduct_grade === g ? 'selected' : ''}>${g}</option>`
                            ).join('')}
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Last Contact Date</label>
                        <input type="date" class="form-control" name="last_contact_date" value="${a.last_contact_date || ''}">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Awards / Achievements</label>
                    <textarea class="form-control" name="awards" rows="2">${this.esc(a.awards || '')}</textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label">Notes</label>
                    <textarea class="form-control" name="alumni_notes" rows="2">${this.esc(a.alumni_notes || '')}</textarea>
                </div>
                <button type="submit" class="btn btn-primary" data-year-write><i class="fas fa-save me-1"></i>Save Changes</button>
            </form>`,
            () => {
                document.getElementById('editAlumniForm')?.addEventListener('submit', async (e) => {
                    e.preventDefault();
                    const form = e.target;
                    const data = { student_id: a.student_id || a.id };
                    new FormData(form).forEach((val, key) => { data[key] = val; });
                    try {
                        await window.API.apiCall('/students/alumni-update', 'POST', data);
                        this.showNotification('Alumni updated successfully', 'success');
                        bootstrap.Modal.getInstance(document.getElementById('dynamicModal'))?.hide();
                        await this.loadData();
                    } catch (err) {
                        this.showNotification('Error updating alumni', 'error');
                    }
                });
            },
        );
    },

    async deactivateAlumni(index) {
        if (!this.canDeactivate) { this.showNotification('Only the School Administrator can deactivate alumni records.', 'warning'); return; }
        const a = this.state.alumni[index];
        if (!a) return;
        const name = `${a.first_name || ''} ${a.middle_name || ''} ${a.last_name || ''}`.trim();
        if (!(await window.confirmAction('Deactivate alumni record', `Deactivate the alumni record for ${name}? It stays on file and can be reactivated.`, { confirmText: 'Deactivate', danger: true }))) return;
        await this.setActive(a, false);
    },

    async reactivateAlumni(index) {
        if (!this.canDeactivate) { this.showNotification('Only the School Administrator can reactivate alumni records.', 'warning'); return; }
        const a = this.state.alumni[index];
        if (!a) return;
        await this.setActive(a, true);
    },

    async setActive(a, active) {
        try {
            const res = await window.API.apiCall('/students/alumni-delete', 'POST', { student_id: a.student_id || a.id, active });
            if (res?.success === false) throw new Error(res.message);
            this.showNotification(active ? 'Alumni record reactivated' : 'Alumni record deactivated', 'success');
            await this.loadData();
        } catch (err) {
            this.showNotification(err?.message || 'The alumni record could not be changed', 'error');
        }
    },

    exportCSV() {
        if (this.state.alumni.length === 0) {
            this.showNotification('No data to export', 'warning');
            return;
        }
        const headers = ['#', 'Admission No', 'First Name', 'Middle Name', 'Last Name',
            'Graduation Year', 'Class', 'Stream', 'Contact Email', 'Contact Phone',
            'Next School', 'Career Interest', 'Final Grade', 'Final Average', 'Awards', 'Status'];
        const rows = this.state.alumni.map((a, i) => [
            i + 1, a.admission_no || '', a.first_name || '', a.middle_name || '', a.last_name || '',
            this.classOf(a), a.class_name || '', a.stream_name || '',
            a.contact_email || '', a.contact_phone || '',
            a.next_school || '', a.career_interest || '',
            a.final_grade || '', a.final_average || '', a.awards || '',
            (a.is_active_alumni ?? 1) == 1 ? 'Active' : 'Inactive',
        ]);
        const csv = [headers, ...rows]
            .map(r => r.map(c => `"${String(c).replace(/"/g, '""')}"`).join(','))
            .join('\n');
        if (window.KingswayFileLifecycle?.exportText) {
            window.KingswayFileLifecycle.exportText(csv, 'alumni_export.csv', 'text/csv');
        } else {
            const blob = new Blob([csv], { type: 'text/csv' });
            const url = URL.createObjectURL(blob);
            const aEl = document.createElement('a');
            aEl.href = url;
            aEl.download = 'alumni_export.csv';
            aEl.click();
            URL.revokeObjectURL(url);
        }
    },

    showTableLoading() {
        const tbody = document.querySelector('#alumniTable tbody');
        if (tbody) tbody.innerHTML = '<tr><td colspan="9" class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Loading alumni...</td></tr>';
    },

    esc(str) {
        if (!str && str !== 0) return '';
        const d = document.createElement('div');
        d.textContent = str;
        return d.innerHTML;
    },

    showNotification(msg, type = 'info') {
        const alert = document.createElement('div');
        alert.className = `alert alert-${type === 'error' ? 'danger' : type} alert-dismissible fade show position-fixed top-0 end-0 m-3`;
        alert.style.zIndex = '9999';
        alert.innerHTML = `${msg}<button type="button" class="btn-close" data-bs-dismiss="alert"></button>`;
        document.body.appendChild(alert);
        setTimeout(() => alert.remove(), 4000);
    },

    showModal(title, bodyHtml, onShow) {
        let modal = document.getElementById('dynamicModal');
        if (!modal) {
            modal = document.createElement('div');
            modal.id = 'dynamicModal';
            modal.className = 'modal fade';
            modal.tabIndex = -1;
            modal.innerHTML = '<div class="modal-dialog modal-dialog-scrollable modal-lg"><div class="modal-content"><div class="modal-header"><h5 class="modal-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"></div></div></div>';
            document.body.appendChild(modal);
        }
        modal.querySelector('.modal-title').textContent = title;
        modal.querySelector('.modal-body').innerHTML = bodyHtml;
        bootstrap.Modal.getOrCreateInstance(modal).show();
        if (onShow) setTimeout(onShow, 300);
    },
};

document.addEventListener('DOMContentLoaded', () => AlumniController.init());

window.AlumniController = AlumniController;
