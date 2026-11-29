/**
 * js/pages/parents/login.js — standalone parent sign-in entry.
 *
 * Handles phone/email/username + password and contact-prioritized OTP. A successful sign in
 * stores the pp_token (via ParentCommon) and forwards to the multi-page
 * cpanel at parents/dashboard.php.
 */
(function () {
  'use strict';

  var P = window.ParentCommon;
  var state = { otpSessionId: null, otpMethod: null };
  var _submitting = false;
  var _redirecting = false;

  function setView(id, visible) {
    var el = document.getElementById(id);
    if (el) el.style.display = visible ? 'block' : 'none';
  }
  function setTab(which) {
    document.querySelectorAll('#loginTabs .nav-link').forEach(function (b) {
      b.classList.toggle('active', b.dataset.tab === which);
    });
    setView('tab-email', which === 'email');
    setView('tab-otp', which === 'otp');
  }
  function showErr(el, msg) {
    if (!el) return;
    el.textContent = msg;
    el.classList.remove('d-none');
  }
  function val(id) {
    return (document.getElementById(id) || {}).value || '';
  }

  function togglePwd() {
    var pwd = document.getElementById('loginPassword');
    var icon = document.querySelector('#togglePwd i');
    if (!pwd || !icon) return;
    if (pwd.type === 'password') {
      pwd.type = 'text';
      icon.className = 'bi bi-eye-slash';
    } else {
      pwd.type = 'password';
      icon.className = 'bi bi-eye';
    }
  }

  function goToDashboard() {
    if (window.FAMILY_STAFF_MODE) {
      window.location.replace((window.APP_BASE || '') + '/parent_portal.php?route=my-family');
      return;
    }
    var next = new URLSearchParams(window.location.search).get('next');
    var target = (window.APP_BASE || '') + '/parent_portal.php?route=dashboard';
    if (next) {
      var m = String(next).match(/parent_portal\.php\?route=([\w-]+)/) ||
              String(next).match(/parents\/([\w-]+)\.php/);
      if (m && m[1] && m[1] !== 'login') {
        target = (window.APP_BASE || '') + '/parent_portal.php?route=' + m[1];
      }
    }
    window.location.replace(target);
  }

  function alreadyAuthed() {
    var token = P.getToken();
    var expires = sessionStorage.getItem('pp_expires');
    return Boolean(token && expires && new Date(expires) > new Date());
  }

  function submitEmailLogin() {
    var email = val('loginEmail');
    var password = val('loginPassword');
    // If the identifier is a phone number, send it in the canonical
    // 2547XXXXXXXX format used everywhere in the system.
    var canonicalPhone = P.normalizePhone(email);
    if (canonicalPhone) email = canonicalPhone;
    var errEl = document.getElementById('loginError');
    var spinner = document.getElementById('loginSpinner');
    errEl.classList.add('d-none');
    if (!email || !password) {
      showErr(errEl, 'Phone, email, or username and password are required');
      return;
    }
    var btn = document.getElementById('btnEmailLogin');
    spinner.classList.remove('d-none');
    btn.disabled = true;
    P.apiFetch('/login', 'POST', { identifier: email, username: email, email: email, password: password })
      .then(function (resp) {
        var d = resp.data !== undefined ? resp.data : resp;
        if (d.portal_mismatch === 'staff') {
          _redirecting = true;
          showErr(errEl, d.message || 'This account uses the school staff workspace, not the Parent Portal.');
          var staffBtn = document.getElementById('btnEmailLogin');
          if (staffBtn) staffBtn.disabled = true;
          setTimeout(function () {
            window.location.replace(d.staff_login_url || (window.APP_BASE || '') + '/login');
          }, 1800);
          return;
        }
        if (d.requires_otp) {
          state.otpSessionId = d.otp_session_id;
          state.otpMethod = d.otp_method || 'email';
          var instruction = document.getElementById('otpInstruction');
          if (instruction) instruction.textContent = state.otpMethod === 'sms'
            ? 'Enter the 6-digit code sent to your phone ' + (d.masked_destination || '') + '.'
            : 'Enter the 6-digit code sent to your email ' + (d.masked_destination || '') + '.';
          var otpEmail = document.getElementById('otpEmail');
          if (otpEmail) otpEmail.value = email;
          setView('tab-email', false);
          setView('tab-otp', true);
          setView('otp-step-1', false);
          setView('otp-step-2', true);
          return;
        }
        P.setToken(d.token, d.expires_at);
        if (d.parent) P.storeGuardian(d.parent);
        goToDashboard();
      })
      .catch(function (err) {
        if (!_redirecting) showErr(errEl, err.message || 'Login failed');
      })
      .finally(function () {
        if (!_redirecting) {
          spinner.classList.add('d-none');
          btn.disabled = false;
        }
      });
  }

  function requestOTP() {
    var email = val('otpEmail');
    var errEl = document.getElementById('otpRequestError');
    errEl.classList.add('d-none');
    if (!email) {
      showErr(errEl, 'Email address required');
      return;
    }
    var btn = document.getElementById('btnRequestOtp');
    btn.disabled = true;
    P.apiFetch('/login-otp-request', 'POST', { email: email })
      .then(function (resp) {
        var d = resp.data !== undefined ? resp.data : resp;
        if (!d.otp_session_id) throw new Error('If the account exists, check its email for a verification code.');
        state.otpSessionId = d.otp_session_id;
        setView('otp-step-1', false);
        setView('otp-step-2', true);
      })
      .catch(function (err) {
        showErr(errEl, err.message || 'Failed to send OTP');
      })
      .finally(function () {
        btn.disabled = false;
      });
  }

  function verifyOTP() {
    var code = val('otpCode');
    var errEl = document.getElementById('otpVerifyError');
    errEl.classList.add('d-none');
    if (!code || !state.otpSessionId) {
      showErr(errEl, 'Enter the OTP code');
      return;
    }
    if (_submitting) return;
    _submitting = true;
    var btn = document.getElementById('btnVerifyOtp');
    btn.disabled = true;
    P.apiFetch('/login-otp-verify', 'POST', {
      otp_session_id: state.otpSessionId,
      otp_code: code,
    })
      .then(function (resp) {
        var d = resp.data !== undefined ? resp.data : resp;
        P.setToken(d.token, d.expires_at);
        if (d.csrf_token) {
          window.AuthContext && window.AuthContext.setCsrfToken
            ? window.AuthContext.setCsrfToken(d.csrf_token)
            : sessionStorage.setItem('pp_csrf', d.csrf_token);
        }
        if (d.parent) P.storeGuardian(d.parent);
        goToDashboard();
      })
      .catch(function (err) {
        showErr(errEl, err.message || 'Invalid OTP');
      })
      .finally(function () {
        _submitting = false;
        btn.disabled = false;
      });
  }

  function resetOtp() {
    state.otpSessionId = null;
    state.otpMethod = null;
    setView('tab-otp', false);
    setView('tab-email', true);
    var pwd = document.getElementById('loginPassword');
    if (pwd) pwd.value = '';
    (document.getElementById('loginEmail') || {}).focus && document.getElementById('loginEmail').focus();
  }

  /* ── First time here / forgot password: SMS code, then the family password ── */
  /** Kenyan mobile in canonical form: 2547XXXXXXXX or 2541XXXXXXXX (Airtel 01...). */
  function kenyanPhone(value) {
    var d = String(value || '').replace(/\D+/g, '');
    if (d.length === 10 && d.charAt(0) === '0') d = '254' + d.substr(1);
    else if (d.length === 9 && (d.charAt(0) === '7' || d.charAt(0) === '1')) d = '254' + d;
    return /^254[17]\d{8}$/.test(d) ? d : '';
  }

  function setupMsg(id, text, kind) {
    var el = document.getElementById(id);
    if (!el) return;
    el.className = 'alert alert-' + kind;
    el.textContent = text;
  }

  function showSetup(on) {
    setView('tab-email', !on);
    setView('tab-setup', on);
    if (on) {
      setView('setup-step-1', true);
      setView('setup-step-2', false);
      var typed = val('loginEmail');
      if (typed && kenyanPhone(typed)) document.getElementById('setupPhone').value = typed;
    }
  }

  function sendSetupCode() {
    var phone = kenyanPhone(val('setupPhone'));
    if (!phone) {
      setupMsg('setupRequestMsg', 'Enter a Kenyan mobile number, e.g. 0712 345 678.', 'warning');
      return;
    }
    var btn = document.getElementById('btnSetupSend');
    btn.disabled = true;
    P.apiFetch('/portal-setup-request', 'POST', { phone: phone })
      .then(function (resp) {
        setupMsg('setupRequestMsg', (resp && resp.message) || 'If this number is on record for a family, a code has been sent to it by SMS.', 'info');
        setView('setup-step-2', true);
        document.getElementById('setupCode').focus();
      })
      .catch(function (err) {
        setupMsg('setupRequestMsg', (err && err.message) || 'The code could not be sent just now.', 'danger');
      })
      .finally(function () { btn.disabled = false; });
  }

  function saveSetupPassword() {
    var phone = kenyanPhone(val('setupPhone'));
    var code = val('setupCode');
    var pwd = document.getElementById('setupPassword').value;
    var pwd2 = document.getElementById('setupPassword2').value;
    if (!/^\d{6}$/.test(code)) { setupMsg('setupCompleteMsg', 'Enter the 6-digit code from the SMS.', 'warning'); return; }
    if (pwd.length < 8) { setupMsg('setupCompleteMsg', 'Choose a password of at least 8 characters.', 'warning'); return; }
    if (pwd !== pwd2) { setupMsg('setupCompleteMsg', 'The two passwords are not the same.', 'warning'); return; }
    var btn = document.getElementById('btnSetupSave');
    btn.disabled = true;
    P.apiFetch('/portal-setup-complete', 'POST', { phone: phone, code: code, password: pwd })
      .then(function () {
        showSetup(false);
        document.getElementById('loginEmail').value = phone;
        document.getElementById('loginPassword').value = '';
        var errEl = document.getElementById('loginError');
        errEl.className = 'alert alert-success';
        errEl.textContent = 'Your password is set. Sign in with your phone number and the new password.';
        document.getElementById('loginPassword').focus();
      })
      .catch(function (err) {
        setupMsg('setupCompleteMsg', (err && err.message) || 'The password could not be set.', 'danger');
      })
      .finally(function () { btn.disabled = false; });
  }

  function init() {
    if (window.FAMILY_STAFF_MODE && window.AuthContext && typeof window.AuthContext.ready === 'function') {
      window.AuthContext.ready().then(function () {
        if (window.AuthContext.isAuthenticated && window.AuthContext.isAuthenticated()) {
          goToDashboard();
        }
      });
      return;
    }
    if (alreadyAuthed()) {
      goToDashboard();
      return;
    }
    P.clearAuth();

    var toggleBtn = document.getElementById('togglePwd');
    if (toggleBtn) toggleBtn.addEventListener('click', togglePwd);
    var emailBtn = document.getElementById('btnEmailLogin');
    if (emailBtn) emailBtn.addEventListener('click', submitEmailLogin);
    var pwdInput = document.getElementById('loginPassword');
    if (pwdInput) pwdInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') submitEmailLogin(); });
    var otpReqBtn = document.getElementById('btnRequestOtp');
    if (otpReqBtn) otpReqBtn.addEventListener('click', requestOTP);
    var otpCodeInput = document.getElementById('otpCode');
    if (otpCodeInput) {
      otpCodeInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') verifyOTP(); });
      otpCodeInput.addEventListener('input', function () {
        var v = (otpCodeInput.value || '').trim();
        if (state.otpSessionId && /^\d{6}$/.test(v)) verifyOTP();
      });
    }
    var verifyBtn = document.getElementById('btnVerifyOtp');
    if (verifyBtn) verifyBtn.addEventListener('click', verifyOTP);
    var resendBtn = document.getElementById('btnResendOtp');
    if (resendBtn) resendBtn.addEventListener('click', resetOtp);
    var setupBtn = document.getElementById('btnPortalSetup');
    if (setupBtn) setupBtn.addEventListener('click', function () { showSetup(true); });
    var setupBack = document.getElementById('btnSetupBack');
    if (setupBack) setupBack.addEventListener('click', function () { showSetup(false); });
    var setupSend = document.getElementById('btnSetupSend');
    if (setupSend) setupSend.addEventListener('click', sendSetupCode);
    var setupSave = document.getElementById('btnSetupSave');
    if (setupSave) setupSave.addEventListener('click', saveSetupPassword);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
