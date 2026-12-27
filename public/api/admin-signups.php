<?php
// admin.vhwpt.com/admin/signups: Bruce's list of event, class and free-guide sign-ups, behind the admin sign-in.
//
// Caddy serves this only under /admin/ on admin.vhwpt.com (deploy/lightsail/sites/vhwpt.caddy), after
// its sign-in check (admin-auth.php). This file checks the sign-in cookie again itself, and anything
// else, including a direct request for /api/admin-signups.php, gets a 404, so the list can never show
// without signing in.
//
// Reads private/vhwpt-signups.sqlite (written by event.php). Read only: nothing here changes a row.
// /admin/signups shows a table; /admin/signups.csv downloads the same rows. Filters: ?event=,
// ?form=, and ?tests=1 to include test rows. /admin/signups?view=summary answers with JSON for the
// admin home page (src/pages/admin/index.astro): counts by source and the latest sign-ups, no tests.
declare(strict_types=1);
require __DIR__ . '/admin-lib.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

$uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (!str_starts_with($uri, '/admin/')) {
  http_response_code(404);
  exit;
}
if (admin_user() === null) {
  if (str_ends_with($uri, '.csv')) { http_response_code(401); exit; }
  header('Location: /login?next=' . rawurlencode(admin_safe_next((string) ($_SERVER['REQUEST_URI'] ?? ''))), true, 302);
  exit;
}

$file = admin_private_dir() . '/vhwpt-signups.sqlite';

$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$FORMS = ['people' => 'Clients', 'pros' => 'Partners', 'class' => 'Classes'];
// Free guides post as form "people" with their own event tag (event.php GUIDES). They get a plain name
// here and always show in the filter, even before the first real sign-up, so Bruce can find them.
$GUIDES = ['sciatica-guide' => 'Free guide: Ease Your Sciatica'];
$PATTERNS = ['A' => 'A · The Sitter', 'B' => 'B · The Stander', 'C' => 'C · The Pull', 'skip' => 'Skipped the check'];
// Plain names for the event tags. A tag with no name here shows as it was saved.
$EVENTS = ['meadows' => 'The Meadows table', 'meadows-2026-12-17' => 'The Meadows, Dec 17 class'];
$evName = fn($e) => $GUIDES[$e] ?? $EVENTS[$e] ?? $e;

/** The four lists on the home page, each with its count, this week's count and its link. */
function signup_sources(array $n): array {
  $out = [];
  foreach (['guide' => ['Free guide', 'event=sciatica-guide'], 'people' => ['Clients', 'form=people'],
            'pros' => ['Partners', 'form=pros'], 'class' => ['Classes', 'form=class']] as $k => [$label, $q]) {
    $out[] = ['label' => $label, 'n' => $n[$k][0] ?? 0, 'week' => $n[$k][1] ?? 0, 'href' => '/admin/signups?' . $q];
  }
  return $out;
}

/** What the admin home page shows. Test rows are left out. */
function signup_summary(PDO $db, bool $hasDetails, array $guides, callable $evName): array {
  $since = time() - 7 * 86400;
  $n = [];
  $total = $week = 0;
  $recent = [];
  $sql = 'SELECT created_at, form, event, name, organization, phone, email, ' . ($hasDetails ? 'details' : 'NULL details')
       . ' FROM signups WHERE test = 0 ORDER BY id DESC';
  foreach ($db->query($sql, PDO::FETCH_ASSOC) as $r) {
    $guide = isset($guides[$r['event'] ?? '']);
    $k = $guide ? 'guide' : (string) $r['form'];
    $new = (int) strtotime((string) $r['created_at']) >= $since ? 1 : 0;
    $n[$k] = [($n[$k][0] ?? 0) + 1, ($n[$k][1] ?? 0) + $new];
    $total++;
    $week += $new;
    if (count($recent) < 6) {
      $d = json_decode((string) ($r['details'] ?? ''), true) ?: [];
      $kind = ['people' => 'Client', 'pros' => 'Partner', 'class' => 'Class'][$r['form']] ?? 'Sign-up';
      $event = (string) ($r['event'] ?? '');
      $recent[] = [
        'at' => (string) $r['created_at'],
        'name' => (string) $r['name'],
        'source' => $guide || ($r['form'] === 'class' && $event !== '') ? $evName($event) : $kind . ($event !== '' ? ', ' . $evName($event) : ''),
        'note' => $r['form'] === 'class' && !empty($d['screening']) ? 'wants a free screening' : (string) ($r['organization'] ?? ''),
        'phone' => (string) ($r['phone'] ?? ''),
        'email' => (string) ($r['email'] ?? ''),
      ];
    }
  }
  return ['user' => ucfirst((string) admin_user()), 'total' => $total, 'week' => $week, 'sources' => signup_sources($n), 'recent' => $recent];
}

$ev = (string) ($_GET['event'] ?? '');
$fm = (string) ($_GET['form'] ?? '');
$rows = [];
$events = [];
$error = '';
if (!is_file($file) || !extension_loaded('pdo_sqlite')) {
  $error = 'No sign-ups yet.';
} else {
  try {
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    $cols = array_column($db->query('PRAGMA table_info(signups)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $has = fn($c) => in_array($c, $cols, true);
    $events = $db->query("SELECT event, COUNT(*) n FROM signups WHERE test = 0 AND event IS NOT NULL GROUP BY event ORDER BY MAX(id) DESC")->fetchAll(PDO::FETCH_ASSOC);
    foreach (array_keys($GUIDES) as $g) {
      if (!in_array($g, array_column($events, 'event'), true)) $events[] = ['event' => $g, 'n' => 0];
    }
    if (($_GET['view'] ?? '') === 'summary') {
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode(signup_summary($db, $has('details'), $GUIDES, $evName), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
      exit;
    }
    $where = [];
    $args = [];
    if (($_GET['tests'] ?? '') !== '1') $where[] = 'test = 0';
    if ($ev !== '') { $where[] = 'event = ?'; $args[] = $ev; }
    if (isset($FORMS[$fm])) { $where[] = 'form = ?'; $args[] = $fm; }
    if ($fm === 'people' && $ev === '') { // guide requests post as "people" but have their own list
      $where[] = '(event IS NULL OR event NOT IN (' . implode(',', array_fill(0, count($GUIDES), '?')) . '))';
      array_push($args, ...array_keys($GUIDES));
    }
    $sql = 'SELECT id, created_at, form, event, test, name, organization, role, topics, phone, email, '
         . ($has('address') ? 'address, details, ' : 'NULL address, NULL details, ')
         . ($has('news_optin') ? 'news_optin, ' : 'NULL news_optin, ')
         . 'emailed, ' . ($has('resend_contact_id') ? 'resend_contact_id, resend_error' : 'NULL resend_contact_id, NULL resend_error')
         . ' FROM signups' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 2000';
    $st = $db->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
  } catch (Throwable $e) {
    error_log('vhwpt admin signups: ' . $e->getMessage());
    $error = 'The sign-ups could not be read. Justin can check /var/log/php8.3-fpm.log.';
  }
}

// The home page must never get this page's HTML when it asked for the summary.
if (($_GET['view'] ?? '') === 'summary') {
  header('Content-Type: application/json; charset=utf-8');
  if (is_file($file)) { http_response_code(500); echo '{}'; exit; }
  echo json_encode(['user' => ucfirst((string) admin_user()), 'total' => 0, 'week' => 0, 'sources' => signup_sources([]), 'recent' => []]);
  exit;
}

// One flat record per row, shared by the table and the CSV.
$tz = new DateTimeZone('America/New_York');
$flat = [];
foreach ($rows as $r) {
  $d = json_decode((string) ($r['details'] ?? ''), true) ?: [];
  $topics = json_decode((string) ($r['topics'] ?? ''), true) ?: [];
  try { $when = (new DateTime((string) $r['created_at']))->setTimezone($tz)->format('M j, Y g:i A'); }
  catch (Throwable $e) { $when = (string) $r['created_at']; }
  $flat[] = [
    'When'           => $when,
    'Event'          => $evName((string) ($r['event'] ?? '')),
    'Form'           => isset($GUIDES[$r['event'] ?? '']) ? 'Free guide' : ($FORMS[$r['form']] ?? (string) $r['form']),
    'Name'           => (string) $r['name'],
    'Phone'          => (string) ($r['phone'] ?? ''),
    'Email'          => (string) ($r['email'] ?? ''),
    'Address / Unit' => (string) ($r['address'] ?? ''),
    'Coming'         => $r['form'] === 'class' ? (!empty($d['attending']) ? 'Yes' : 'No') : '',
    'Free screening' => $r['form'] === 'class' ? (!empty($d['screening']) ? 'YES, call' : 'No') : '',
    'Interested in'  => implode(', ', array_map('strval', (array) $topics)),
    'Facility / role'=> trim(($r['organization'] ?? '') . (($r['organization'] ?? '') && ($r['role'] ?? '') ? ', ' : '') . ($r['role'] ?? '')),
    'Pattern'        => isset($d['pattern']) ? ($PATTERNS[$d['pattern']] ?? (string) $d['pattern']) : '',
    'Mailing list'   => $r['news_optin'] === null ? '' : ($r['news_optin'] ? 'Yes' : 'No'),
    'Signed release' => !empty($d['signature']) ? $d['signature'] . ' (' . ($d['signed_on'] ?? '') . ')' : '',
    'Emailed to Bruce' => $r['emailed'] ? 'Yes' : 'No',
    'In Resend'      => $r['resend_contact_id'] ? 'Yes' : ($r['resend_error'] ? 'Error' : ''),
    'Test'           => $r['test'] ? 'Test' : '',
  ];
}

if (str_ends_with($uri, '.csv')) {
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="vhwpt-signups' . ($ev !== '' ? '-' . preg_replace('/[^a-z0-9-]/', '', $ev) : '') . '-' . date('Y-m-d') . '.csv"');
  $out = fopen('php://output', 'w');
  fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the accents
  fputcsv($out, $flat ? array_keys($flat[0]) : ['No sign-ups']);
  foreach ($flat as $f) fputcsv($out, array_map(fn($v) => preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $f));
  exit;
}

header('Content-Type: text/html; charset=utf-8');
$qs = $_GET;
$csvHref = '/admin/signups.csv' . ($qs ? '?' . http_build_query($qs) : '');
$screenings = count(array_filter($flat, fn($f) => $f['Free screening'] === 'YES, call'));
$coming = count(array_filter($flat, fn($f) => $f['Coming'] === 'Yes'));
$showForms = $fm === 'class' || in_array('Yes', array_column($flat, 'Coming'), true) || $screenings > 0;

// The page is titled after the list it shows, and the same menu as the home page marks it.
$title = $ev !== '' ? $evName($ev) : ($FORMS[$fm] ?? 'All sign-ups');
$navId = $ev === 'sciatica-guide' ? 'guide' : ($ev === '' ? ($fm !== '' && isset($FORMS[$fm]) ? $fm : 'all') : '');
// Built from src/components/AdminNav.astro. Without it the page still has a way back.
$nav = (string) @file_get_contents(dirname(__DIR__) . '/admin/nav/index.html');
if ($nav === '') $nav = '<aside class="side"><a class="side-brand" href="/admin/">Admin home</a></aside>';
if ($navId !== '') $nav = str_replace('data-nav="' . $navId . '"', 'data-nav="' . $navId . '" aria-current="page"', $nav);
$cssV = substr((string) @md5_file(dirname(__DIR__) . '/assets/admin/admin.css'), 0, 8);
$summary = count($flat) . (count($flat) === 1 ? ' sign-up' : ' sign-ups');
if ($showForms) $summary .= '. ' . $coming . ' coming to the class, ' . $screenings . ' want a free screening';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $h($title) ?> | Admin | Valencia Health &amp; Wellness</title>
<link rel="icon" type="image/png" href="/assets/brand/valencia-health-wellness-icon.png">
<link rel="stylesheet" href="/assets/fonts/fonts.css">
<link rel="stylesheet" href="/assets/admin/admin.css?v=<?= $h($cssV) ?>">
</head>
<body class="admin">
<?= $nav ?>
<main class="main wide">
  <header class="head">
    <div>
      <h1><?= $h($title) ?></h1>
      <p class="sub"><?= $h($summary) ?>.</p>
    </div>
    <a class="btn btn-primary" href="<?= $h($csvHref) ?>">Download for Excel</a>
  </header>
  <form class="filters" method="get" action="/admin/signups">
    <select name="event" onchange="this.form.submit()" aria-label="Event or guide">
      <option value="">All events and guides</option>
      <?php foreach ($events as $e): ?>
        <option value="<?= $h($e['event']) ?>" <?= $ev === $e['event'] ? 'selected' : '' ?>><?= $h($evName($e['event'])) ?> (<?= (int) $e['n'] ?>)</option>
      <?php endforeach; ?>
    </select>
    <select name="form" onchange="this.form.submit()" aria-label="Kind of sign-up">
      <option value="">Every kind</option>
      <?php foreach ($FORMS as $k => $v): ?>
        <option value="<?= $h($k) ?>" <?= $fm === $k ? 'selected' : '' ?>><?= $h($v) ?></option>
      <?php endforeach; ?>
    </select>
    <label><input type="checkbox" name="tests" value="1" <?= ($_GET['tests'] ?? '') === '1' ? 'checked' : '' ?> onchange="this.form.submit()"> Show tests</label>
  </form>
  <div class="tablewrap">
  <?php if ($error !== '' || !$flat): ?>
    <p class="note"><?= $h($error !== '' ? $error : 'Nobody on this list yet.') ?></p>
  <?php else: ?>
    <table>
      <thead><tr><?php foreach (array_keys($flat[0]) as $k): ?><th><?= $h($k) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($flat as $f): ?>
        <tr>
          <?php foreach ($f as $k => $v): ?>
            <td class="<?= in_array($k, ['Interested in', 'Address / Unit'], true) ? 'wrap' : '' ?><?= $v === 'YES, call' ? ' yes' : '' ?>"><?php
              if ($k === 'Phone' && $v !== '') echo '<a href="tel:' . $h(preg_replace('/[^\d+]/', '', $v)) . '">' . $h($v) . '</a>';
              elseif ($k === 'Email' && $v !== '') echo '<a href="mailto:' . $h($v) . '">' . $h($v) . '</a>';
              else echo $h($v);
            ?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  </div>
</main>
</body>
</html>
