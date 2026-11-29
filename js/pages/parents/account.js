/**
 * js/pages/parents/account.js — Account settings: who is signed in, the
 * family (parents + children), and phone number change requests.
 */
(function () {
  'use strict';
  var P = window.ParentCommon;

  var STATUS = {
    pending: ['Waiting for the school', 'text-bg-warning'],
    approved: ['Approved', 'text-bg-success'],
    rejected: ['Not approved', 'text-bg-danger'],
    cancelled: ['Withdrawn', 'text-bg-secondary'],
  };

  function local(phone) {
    var d = String(phone || '').replace(/\D/g, '');
    return d.indexOf('254') === 0 ? '0' + d.slice(3) : d;
  }

  function data(resp) {
    return resp && resp.data !== undefined ? resp.data : resp;
  }

  async function loadHousehold() {
    var parentsEl = document.getElementById('ppHhParents');
    var learnersEl = document.getElementById('ppHhLearners');
    try {
      var d = data(await P.apiFetch('/household', 'GET')) || {};
      var h = d.household;
      if (!h) {
        parentsEl.innerHTML = '<li class="list-group-item text-muted">Your family details are not set up yet. Contact the school office.</li>';
        learnersEl.innerHTML = '';
        document.getElementById('ppPhoneForm').classList.add('d-none');
        return;
      }
      document.getElementById('ppHhName').textContent = h.name;
      parentsEl.innerHTML = (h.parents || []).map(function (p) {
        return '<li class="list-group-item"><span class="fw-semibold">' + P.esc(p.name || 'Parent') + '</span>' +
          (p.phones && p.phones.length ? '<br><small class="text-muted">' + P.esc(p.phones.join(', ')) + '</small>' : '') + '</li>';
      }).join('') || '<li class="list-group-item text-muted">None</li>';
      learnersEl.innerHTML = (h.learners || []).map(function (l) {
        return '<li class="list-group-item">' + P.esc(l.name) + ' <small class="text-muted">' + P.esc(l.admission_no) + '</small></li>';
      }).join('') || '<li class="list-group-item text-muted">No children linked yet.</li>';

      var sel = document.getElementById('ppPhoneParent');
      sel.innerHTML = (h.parents || []).map(function (p) {
        return '<option value="' + Number(p.parent_id) + '">' + P.esc(p.name || 'Parent') + '</option>';
      }).join('');
      renderRequests(d.requests || []);
    } catch (e) {
      parentsEl.innerHTML = '<li class="list-group-item text-danger">Your family details could not be loaded.</li>';
    }
  }

  function renderRequests(rows) {
    var el = document.getElementById('ppPhoneRequests');
    if (!rows.length) {
      el.innerHTML = '<li class="list-group-item text-muted">None yet.</li>';
      return;
    }
    el.innerHTML = rows.map(function (r) {
      var st = STATUS[r.status] || [r.status, 'text-bg-light'];
      return '<li class="list-group-item">' +
        '<div class="d-flex justify-content-between align-items-start gap-2">' +
        '<div><span class="fw-semibold">' + P.esc(r.parent_name || '') + '</span>: ' + P.esc(local(r.requested_phone)) +
        '<br><small class="text-muted">Asked ' + P.esc(String(r.created_at || '').slice(0, 16)) + '</small>' +
        (r.decision_note ? '<br><small>' + P.esc(r.decision_note) + '</small>' : '') + '</div>' +
        '<span class="badge ' + st[1] + '">' + P.esc(st[0]) + '</span></div>' +
        (r.status === 'pending'
          ? '<button type="button" class="btn btn-sm btn-link px-0" data-cancel="' + Number(r.id) + '">Withdraw</button>'
          : '') +
        '</li>';
    }).join('');
    el.querySelectorAll('[data-cancel]').forEach(function (b) {
      b.addEventListener('click', async function () {
        b.disabled = true;
        try {
          await P.apiFetch('/' + Number(b.getAttribute('data-cancel')) + '/cancel-phone-change', 'POST', {});
          await loadHousehold();
        } catch (e) {
          b.disabled = false;
          message((e && e.message) || 'The request could not be withdrawn.', 'danger');
        }
      });
    });
  }

  function message(text, kind) {
    var m = document.getElementById('ppPhoneMsg');
    m.className = 'alert alert-' + kind;
    m.textContent = text;
  }

  async function submit(ev) {
    ev.preventDefault();
    var btn = document.getElementById('ppPhoneSubmit');
    var phone = document.getElementById('ppPhoneNew').value.trim();
    if (!/^(\+?254|0)?[17]\d{8}$/.test(phone.replace(/[\s-]/g, ''))) {
      message('Enter a Kenyan mobile number, e.g. 0712 345 678.', 'warning');
      return;
    }
    btn.disabled = true;
    try {
      await P.apiFetch('/phone-change-request', 'POST', {
        parent_id: Number(document.getElementById('ppPhoneParent').value),
        phone: phone,
        reason: document.getElementById('ppPhoneReason').value.trim(),
      });
      document.getElementById('ppPhoneNew').value = '';
      document.getElementById('ppPhoneReason').value = '';
      message('Sent. The school will check it and you will get an SMS when it is decided.', 'success');
      await loadHousehold();
    } catch (e) {
      message((e && e.message) || 'The request could not be sent.', 'danger');
    } finally {
      btn.disabled = false;
    }
  }

  async function init() {
    if (!(await P.ensureAuth())) return;
    try {
      var d = await P.loadDashboard();
      var parent = d.parent || {};
      var name = [parent.first_name, parent.last_name].filter(Boolean).join(' ').trim();
      document.getElementById('ppAccName').textContent = name || '—';
      document.getElementById('ppAccEmail').textContent = parent.email || 'Not provided';
      document.getElementById('ppAccPhone').textContent = local(parent.phone_1 || parent.phone) || 'Not provided';
    } catch (e) {
      document.getElementById('ppAccName').textContent = '—';
    }
    document.getElementById('ppPhoneForm').addEventListener('submit', submit);
    var logoutBtn = document.getElementById('btnLogoutInline');
    if (logoutBtn) logoutBtn.addEventListener('click', function () { P.logout(); });
    await loadHousehold();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
