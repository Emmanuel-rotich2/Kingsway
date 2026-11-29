<?php
// Parent Portal — standalone login entry. After authentication the parent is
// sent to the multi-page cpanel (parents/dashboard.php). This page only
// authenticates; page-level JS redirects already-signed-in parents to the
// dashboard.
declare(strict_types=1);
$familyStaffMode = $familyStaffMode ?? false;
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
$appBase = $appBaseOverride ?? rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
header('X-Robots-Tag: noindex, nofollow');


// Parent/guardian portal front controller. Sections are reached as
// parent_portal.php?route=<key>; direct *.php access is denied by .htaccess.
$route = trim((string)($_GET['route'] ?? ''));
// Tolerate hand-typed URLs that chain extra params with a '?' instead of a '&'
// (e.g. ?route=fees?child=1). Split the embedded query off the route key, then
// normalize to the canonical ?route=<key>&child=... form so both the facade
// resolver AND the page JS (which reads ?child from location.search) work.
if ($route !== '' && strpos($route, '?') !== false) {
    [$route, $embeddedQuery] = explode('?', $route, 2);
    parse_str($embeddedQuery, $embedded);
    $route = trim($route);
    if ($route !== '' && $route !== 'login' && !empty($embedded)) {
        $rest = $_GET;
        unset($rest['route']);
        $canonical = array_merge($rest, $embedded);
        header('Location: parent_portal.php?route=' . urlencode($route) . '&' . http_build_query($canonical), true, 302);
        exit;
    }
    unset($embedded, $embeddedQuery);
}
if ($route !== '' && $route !== 'login') {
    $facadeRoutes = require __DIR__ . '/public/layout/facade_routes.php';
    $routeTarget  = $facadeRoutes['parents'][$route] ?? null;
    unset($facadeRoutes);
    if ($routeTarget !== null) {
        $appBaseOverride = $appBase;
        require __DIR__ . '/' . $routeTarget;
        exit;
    }
    http_response_code(404);
    exit('Page not found.');
}
unset($route);

require_once __DIR__ . '/public/layout/public_data.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?= csp_bootstrap_script($appBase) ?>
  <?php asset_script($appBase, 'js/core/console_logger.js'); ?>
  <meta charset="UTF-8">
  <meta name="robots" content="noindex, nofollow">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <?php include __DIR__ . '/parents/_theme_bootstrap.php'; ?>
  <title>Parent Sign In — Kingsway Parent Portal</title>
  <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link rel="stylesheet" href="<?= $appBase ?>/css/school-theme.css?v=<?= asset_version('css/school-theme.css') ?>">
  <link rel="stylesheet" href="<?= $appBase ?>/css/app-common.css?v=<?= asset_version('css/app-common.css') ?>">
  <link rel="stylesheet" href="<?= $appBase ?>/css/parent-cpanel.css?v=<?= asset_version('css/parent-cpanel.css') ?>">
  <link rel="stylesheet" href="<?= $appBase ?>/css/theme.css?v=<?= asset_version('css/theme.css') ?>">
  <?php asset_script($appBase, 'js/core/theme_manager.js'); ?>
  <script nonce="<?= csp_nonce() ?>">
    window.APP_BASE = <?= json_encode($appBase) ?>;
    window.KINGSWAY_PUBLIC_PAGE = true;
    window.FAMILY_STAFF_MODE = <?= $familyStaffMode ? 'true' : 'false' ?>;
  </script>
</head>
<body class="pp-auth-page">

<div class="pp-login-card">
  <div class="card border-0 rounded-4 shadow-lg">
    <div class="card-body p-0">
      <div class="kw-auth-header">
        <img src="<?= $appBase ?>/uploads/school_assets/official_school_logo.png" alt="Kingsway Logo" class="kw-auth-logo mb-2" data-kw-onerror="this.onerror=null;this.src='<?= $appBase ?>/images/official_school_logo.png';">
        <div class="h5 mb-0"><a class="kw-auth-name" href="<?= htmlspecialchars($appBase) ?>/index.php">KINGSWAY PREPARATORY SCHOOL</a></div>
        <div class="kw-auth-motto">"In God We Soar"</div>
        <div class="text-white-50 small mt-2">Parent Portal</div>
      </div>
      <div class="p-4 p-md-5">

        <div class="text-center mb-4"><span class="badge rounded-pill text-bg-success"><i class="bi bi-shield-lock me-1"></i>Password + verification code</span></div>

        <!-- Email Login Form -->
        <div id="tab-email">
          <div class="mb-3">
            <label class="form-label fw-semibold">Phone, email, or username</label>
            <input type="text" id="loginEmail" class="form-control" placeholder="Phone, email, or username" autocomplete="username" autocapitalize="none" data-phone-canonical>
          </div>
          <div class="mb-3">
            <label class="form-label fw-semibold">Password</label>
            <div class="input-group">
              <input type="password" id="loginPassword" class="form-control" placeholder="••••••••" autocomplete="current-password">
              <button class="btn btn-outline-secondary" type="button" id="togglePwd" aria-label="Show password"><i class="bi bi-eye"></i></button>
            </div>
          </div>
          <div class="d-flex justify-content-between flex-wrap gap-2 mb-3">
            <button type="button" class="btn btn-link btn-sm p-0" id="btnPortalSetup">First time here or forgot your password?</button>
            <a class="small" href="<?= htmlspecialchars($appBase) ?>/forgot_password.php">Reset by email</a>
          </div>
          <div id="loginError" class="alert alert-danger d-none"></div>
          <button class="btn btn-primary w-100 py-2 fw-semibold" type="button" id="btnEmailLogin">
            <span class="spinner-border spinner-border-sm me-2 d-none" id="loginSpinner"></span>
            Sign In
          </button>
        </div>

        <!-- First time / forgot password: set the family password with an SMS code -->
        <div id="tab-setup" style="display:none">
          <h2 class="h6 fw-semibold">Set your family's password</h2>
          <p class="text-muted small">Enter a phone number the school has for you or your partner. We send a code to that phone; then choose the password your family will use to sign in.</p>
          <div id="setup-step-1">
            <div class="mb-3">
              <label class="form-label fw-semibold" for="setupPhone">Phone number</label>
              <input type="tel" id="setupPhone" class="form-control" inputmode="tel" autocomplete="tel" placeholder="07XX XXX XXX">
            </div>
            <div id="setupRequestMsg" class="alert d-none" role="status"></div>
            <button class="btn btn-primary w-100 py-2 fw-semibold" type="button" id="btnSetupSend">Send code by SMS</button>
          </div>
          <div id="setup-step-2" style="display:none">
            <div class="mb-3">
              <label class="form-label fw-semibold" for="setupCode">Code from the SMS</label>
              <input type="text" id="setupCode" class="form-control text-center fw-bold fs-4" maxlength="6" inputmode="numeric" autocomplete="one-time-code" placeholder="------">
            </div>
            <div class="mb-3">
              <label class="form-label fw-semibold" for="setupPassword">New password</label>
              <input type="password" id="setupPassword" class="form-control" autocomplete="new-password" minlength="8" placeholder="At least 8 characters">
            </div>
            <div class="mb-3">
              <label class="form-label fw-semibold" for="setupPassword2">Type it again</label>
              <input type="password" id="setupPassword2" class="form-control" autocomplete="new-password" minlength="8">
            </div>
            <div id="setupCompleteMsg" class="alert d-none" role="status"></div>
            <button class="btn btn-success w-100 py-2 fw-semibold" type="button" id="btnSetupSave">Save password</button>
          </div>
          <button class="btn btn-link w-100 mt-2 text-muted" type="button" id="btnSetupBack">Back to sign in</button>
        </div>

        <!-- Verification code form -->
        <div id="tab-otp" style="display:none">
          <div id="otp-step-1" style="display:none">
            <div class="mb-3">
              <label class="form-label fw-semibold">Email or phone number</label>
              <input type="text" id="otpEmail" class="form-control" autocomplete="username" placeholder="Your registered contact">
            </div>
            <div id="otpRequestError" class="alert alert-danger d-none"></div>
            <button class="btn btn-primary w-100 py-2 fw-semibold" type="button" id="btnRequestOtp">Send OTP</button>
          </div>
          <div id="otp-step-2" style="display:none">
            <p id="otpInstruction" class="text-muted small">Enter the 6-digit verification code sent to your registered contact.</p>
            <div class="mb-3">
              <label class="form-label fw-semibold">OTP Code</label>
              <input type="text" id="otpCode" class="form-control text-center fw-bold fs-4" maxlength="6" placeholder="------" inputmode="numeric">
            </div>
            <div id="otpVerifyError" class="alert alert-danger d-none"></div>
            <button class="btn btn-success w-100 py-2 fw-semibold" type="button" id="btnVerifyOtp">Verify &amp; Sign In</button>
            <button class="btn btn-link w-100 mt-2 text-muted" type="button" id="btnResendOtp">Restart secure sign-in</button>
          </div>
        </div>

        <div class="text-center mt-4 pt-3 border-top">
          <small class="text-muted">Having trouble? Contact the school office.</small><br>
          <small class="text-muted">
            <i class="bi bi-telephone me-1"></i>+254 720 113 030 &nbsp;·&nbsp;
            <i class="bi bi-envelope me-1"></i>info@kingswaypreparatoryschool.sc.ke
          </small>
          <div class="mt-3">
            <span class="text-muted">Staff? </span><a class="fw-semibold" href="<?= htmlspecialchars($appBase) ?>/login"><i class="bi bi-box-arrow-in-right me-1"></i>Sign in to the school workspace</a>
          </div>
          <div class="small mt-2 text-muted">
            Parent Portal maintained by
            <a href="https://www.angisoft.co.ke" target="_blank" rel="noopener">AngiSoft Technologies</a>
          </div>
        </div>
      </div><!-- /p-4 p-md-5 -->
    </div>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/js/bootstrap.bundle.min.js"></script>
<?php asset_script($appBase, 'js/api.js'); ?>
<?php asset_script($appBase, 'js/core/frontend_logger.js'); ?>
<?php asset_script($appBase, 'js/core/parent_common.js'); ?>
<?php asset_script($appBase, 'js/pages/parents/login.js'); ?>
<script nonce="<?= csp_nonce() ?>">window.AppLogger?.init?.();</script>
</body>
</html>
