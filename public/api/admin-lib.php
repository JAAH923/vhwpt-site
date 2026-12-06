<?php
// Shared by admin-auth.php (the sign-in page, sign-out and the check Caddy runs before every admin
// page) and admin-signups.php. Never served on its own: Caddy only runs those two files.
//
// How signing in works:
// - The password hash lives on the server in private/vhwpt-admin-users.json ({"bruce": "<bcrypt>"}),
//   never in this repo. It is the same bcrypt hash Caddy's basic_auth used, so Bruce's password did
//   not change. deploy/lightsail/admin-login.sh copies it there.
// - A good sign-in sets one cookie, __Host-vhwpt_admin: who, when it expires (12 hours) and a fresh
//   random id, signed with HMAC-SHA256. The key is private/vhwpt-admin-secret.key, made here on first
//   use. Changing that file signs everyone out.
// - Wrong passwords are counted per visitor address in private/vhwpt-admin-logins.sqlite: 5 within
//   15 minutes and that address waits until the oldest of them is 15 minutes old.
declare(strict_types=1);

const ADMIN_COOKIE = '__Host-vhwpt_admin';
const ADMIN_TTL = 12 * 3600;
const ADMIN_MAX_FAILS = 5;
const ADMIN_FAIL_WINDOW = 15 * 60;
const ADMIN_HOST = 'admin.vhwpt.com';

function admin_private_dir(): string {
  foreach ([2, 3] as $up) {
    $d = dirname(__DIR__, $up) . '/private';
    if (is_dir($d)) return $d;
  }
  return dirname(__DIR__, 2) . '/private';
}

function admin_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function admin_unb64(string $s): string { return (string) base64_decode(strtr($s, '-_', '+/'), true); }

function admin_secret(): string {
  $file = admin_private_dir() . '/vhwpt-admin-secret.key';
  $key = is_file($file) ? trim((string) file_get_contents($file)) : '';
  if (strlen($key) >= 64) return $key;
  $key = bin2hex(random_bytes(32));
  $tmp = $file . '.' . bin2hex(random_bytes(4));
  if (file_put_contents($tmp, $key . "\n") === false || !chmod($tmp, 0600) || !rename($tmp, $file)) {
    @unlink($tmp);
    throw new RuntimeException('could not write the admin key');
  }
  return $key;
}

/** @return array<string,string> username => bcrypt hash */
function admin_users(): array {
  $file = admin_private_dir() . '/vhwpt-admin-users.json';
  if (!is_file($file)) return [];
  $u = json_decode((string) file_get_contents($file), true);
  return is_array($u) ? array_filter($u, 'is_string') : [];
}

function admin_client_ip(): string {
  return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
}

/** The signed-in user, or null. */
function admin_user(): ?string {
  $c = (string) ($_COOKIE[ADMIN_COOKIE] ?? '');
  $parts = explode('.', $c);
  if (count($parts) !== 2) return null;
  try { $key = admin_secret(); } catch (Throwable $e) { return null; }
  if (!hash_equals(admin_b64(hash_hmac('sha256', $parts[0], $key, true)), $parts[1])) return null;
  $p = json_decode(admin_unb64($parts[0]), true);
  if (!is_array($p) || !is_string($p['u'] ?? null) || !is_int($p['exp'] ?? null)) return null;
  if ($p['exp'] < time()) return null;
  if (!isset(admin_users()[$p['u']])) return null; // a removed user is signed out
  return $p['u'];
}

function admin_set_cookie(string $value, int $expires): void {
  setcookie(ADMIN_COOKIE, $value, [
    'expires' => $expires,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
}

function admin_sign_in(string $user): void {
  $exp = time() + ADMIN_TTL;
  // A new random id every time, so a cookie from before this sign-in is never reused.
  $payload = admin_b64(json_encode(['u' => $user, 'iat' => time(), 'exp' => $exp, 'id' => bin2hex(random_bytes(16))]));
  admin_set_cookie($payload . '.' . admin_b64(hash_hmac('sha256', $payload, admin_secret(), true)), $exp);
}

function admin_sign_out(): void {
  admin_set_cookie('', time() - 3600);
}

function admin_logins_db(): PDO {
  $db = new PDO('sqlite:' . admin_private_dir() . '/vhwpt-admin-logins.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $db->exec('PRAGMA busy_timeout = 3000');
  $db->exec('CREATE TABLE IF NOT EXISTS fails (ip TEXT NOT NULL, ts INTEGER NOT NULL)');
  $db->exec('CREATE INDEX IF NOT EXISTS fails_ip ON fails (ip, ts)');
  return $db;
}

/** Seconds this address must wait before trying again; 0 when it may try now. */
function admin_wait_seconds(PDO $db, string $ip): int {
  $since = time() - ADMIN_FAIL_WINDOW;
  $db->prepare('DELETE FROM fails WHERE ts < ?')->execute([$since]);
  $st = $db->prepare('SELECT COUNT(*), MIN(ts) FROM fails WHERE ip = ? AND ts >= ?');
  $st->execute([$ip, $since]);
  [$n, $oldest] = $st->fetch(PDO::FETCH_NUM);
  if ((int) $n < ADMIN_MAX_FAILS) return 0;
  return max(1, (int) $oldest + ADMIN_FAIL_WINDOW - time());
}

/** Where to go after signing in: only a path inside the admin area. */
function admin_safe_next(string $next): string {
  return preg_match('#^/admin(/[A-Za-z0-9/_.\-]*)?(\?[A-Za-z0-9=&_.%\-]*)?$#', $next) ? $next : '/admin/';
}
