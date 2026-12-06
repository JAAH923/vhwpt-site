<?php
// Bruce's sign-in for admin.vhwpt.com (see admin-lib.php for how the cookie and lockout work).
// Caddy (deploy/lightsail/sites/vhwpt.caddy) sends three things here:
//   /login   GET shows the sign-in page; POST checks the username and password.
//   /logout  signs out and goes back to /login.
//   ?check=1 Caddy's forward_auth, before every /admin page and the CSV: 200 when signed in, otherwise
//            a redirect to /login (or 401 for the CSV), which Caddy hands straight to the browser.
declare(strict_types=1);
require __DIR__ . '/admin-lib.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

// --- Caddy's check before an admin page ---
if (isset($_SERVER['HTTP_X_FORWARDED_METHOD'])) {
  $user = admin_user();
  if ($user !== null) {
    header('X-Admin-User: ' . $user);
    http_response_code(200);
    exit;
  }
  $orig = (string) ($_SERVER['HTTP_X_FORWARDED_URI'] ?? '/admin/');
  if (str_ends_with((string) parse_url($orig, PHP_URL_PATH), '.csv')) {
    http_response_code(401);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Please sign in at https://admin.vhwpt.com/login first.\n";
    exit;
  }
  header('Location: /login?next=' . rawurlencode(admin_safe_next($orig)), true, 302);
  exit;
}

// --- Sign out ---
if ($path === '/logout') {
  admin_sign_out();
  header('Location: /login?out=1', true, 302);
  exit;
}

if ($path !== '/login') {
  http_response_code(404);
  exit;
}

// --- Sign in ---
$next = admin_safe_next((string) ($_REQUEST['next'] ?? '/admin/'));
$error = '';
$status = 200;
$username = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
  if ($origin !== '' && $origin !== 'https://' . ($_SERVER['HTTP_HOST'] ?? '')) {
    http_response_code(403);
    exit;
  }
  $username = strtolower(trim((string) ($_POST['username'] ?? '')));
  $password = (string) ($_POST['password'] ?? '');
  $ip = admin_client_ip();
  try {
    $db = admin_logins_db();
    $wait = admin_wait_seconds($db, $ip);
    if ($wait > 0) {
      $status = 429;
      header('Retry-After: ' . $wait);
      $error = 'Too many wrong tries. Please wait ' . max(1, (int) ceil($wait / 60)) . ' minutes, then try again.';
    } else {
      $users = admin_users();
      // Check against a dummy hash for an unknown name, so a wrong name takes as long as a wrong password.
      $hash = $users[$username] ?? '$2y$14$0000000000000000000000.0000000000000000000000000000000';
      if ($password !== '' && isset($users[$username]) && password_verify($password, $hash)) {
        $db->prepare('DELETE FROM fails WHERE ip = ?')->execute([$ip]);
        admin_sign_in($username);
        error_log('vhwpt admin: signed in ' . $username . ' from ' . $ip);
        header('Location: ' . $next, true, 303);
        exit;
      }
      if (!isset($users[$username])) password_verify($password, $hash);
      $db->prepare('INSERT INTO fails (ip, ts) VALUES (?, ?)')->execute([$ip, time()]);
      $wait = admin_wait_seconds($db, $ip);
      $status = $wait > 0 ? 429 : 401;
      $error = $wait > 0
        ? 'That username or password is not right, and that was too many tries. Please wait 15 minutes, then try again.'
        : 'That username or password is not right. Please try again.';
    }
  } catch (Throwable $e) {
    error_log('vhwpt admin sign-in: ' . $e->getMessage());
    $status = 500;
    $error = 'Signing in is not working right now. Please call or text Justin.';
  }
} elseif (admin_user() !== null) {
  header('Location: ' . $next, true, 302);
  exit;
}

http_response_code($status);
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'unsafe-inline'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$out = isset($_GET['out']) && $error === '';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Sign in | Valencia Health &amp; Wellness Admin</title>
<link rel="icon" type="image/png" href="/assets/brand/valencia-health-wellness-icon.png">
<link rel="apple-touch-icon" href="/assets/brand/valencia-health-wellness-icon.png">
<link rel="stylesheet" href="/assets/fonts/fonts.css">
<style>
  :root { --ink:#18181b; --grey:#52525b; --hair:#d4d4d8; --whisper:#f4f4f5; --crimson:#c41230; --crimson-dark:#a30f28; }
  * { box-sizing: border-box; }
  html, body { margin: 0; background: var(--whisper); color: var(--ink); }
  body { font: 19px/1.5 "Inter", -apple-system, BlinkMacSystemFont, Helvetica, Arial, sans-serif; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px 16px; }
  .card { width: 100%; max-width: 440px; background: #fff; border-radius: 20px; padding: 36px 28px 32px; box-shadow: 0 1px 2px rgba(24,24,27,.06), 0 12px 32px rgba(24,24,27,.08); }
  .logo { display: block; width: 120px; height: 120px; margin: 0 auto 16px; }
  h1 { font-size: 28px; line-height: 1.2; margin: 0 0 6px; text-align: center; }
  .sub { margin: 0 0 24px; text-align: center; color: var(--grey); font-size: 17px; }
  label { display: block; font-weight: 700; margin: 18px 0 8px; }
  .field { position: relative; }
  input[type=text], input[type=password] { width: 100%; font: inherit; font-size: 20px; padding: 14px 16px; border: 2px solid var(--hair); border-radius: 12px; background: #fff; color: var(--ink); }
  input:focus { outline: none; border-color: var(--ink); }
  .pw input { padding-right: 96px; }
  .show { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); font: inherit; font-size: 16px; font-weight: 700; background: none; border: 0; color: var(--crimson); padding: 10px 12px; cursor: pointer; border-radius: 8px; }
  .show:focus-visible { outline: 2px solid var(--ink); }
  button[type=submit] { display: block; width: 100%; margin-top: 28px; font: inherit; font-size: 21px; font-weight: 700; color: #fff; background: var(--crimson); border: 0; border-radius: 999px; padding: 16px 20px; cursor: pointer; }
  button[type=submit]:hover, button[type=submit]:active { background: var(--crimson-dark); }
  .msg { border-radius: 12px; padding: 14px 16px; margin: 0 0 8px; font-size: 18px; }
  .err { background: #fdecef; color: #7f0d1f; border: 2px solid var(--crimson); }
  .ok { background: var(--whisper); color: var(--ink); }
  .help { margin: 24px 0 0; text-align: center; color: var(--grey); font-size: 16px; }
</style>
</head>
<body>
<main class="card">
  <img class="logo" src="/assets/brand/valencia-health-wellness-logo-header.png" alt="Valencia Health &amp; Wellness" width="120" height="120">
  <h1>Valencia Health &amp; Wellness Admin</h1>
  <p class="sub">Sign in to see your sign-ups.</p>
  <?php if ($error !== ''): ?>
    <p class="msg err" role="alert"><?= $h($error) ?></p>
  <?php elseif ($out): ?>
    <p class="msg ok" role="status">You are signed out.</p>
  <?php endif; ?>
  <form method="post" action="/login">
    <input type="hidden" name="next" value="<?= $h($next) ?>">
    <label for="username">Username</label>
    <input type="text" id="username" name="username" value="<?= $h($username) ?>" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required <?= $username === '' ? 'autofocus' : '' ?>>
    <label for="password">Password</label>
    <div class="field pw">
      <input type="password" id="password" name="password" autocomplete="current-password" required <?= $username !== '' ? 'autofocus' : '' ?>>
      <button type="button" class="show" id="show" aria-controls="password" aria-pressed="false">Show</button>
    </div>
    <button type="submit">Sign in</button>
  </form>
  <p class="help">Forgot your password? Call or text Justin.</p>
</main>
<script>
  (function () {
    var b = document.getElementById('show'), p = document.getElementById('password');
    b.addEventListener('click', function () {
      var hidden = p.type === 'password';
      p.type = hidden ? 'text' : 'password';
      b.textContent = hidden ? 'Hide' : 'Show';
      b.setAttribute('aria-pressed', hidden ? 'true' : 'false');
      p.focus();
    });
  })();
</script>
</body>
</html>
