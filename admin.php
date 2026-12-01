<?php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_name('lv_admin');
session_start();

try {
    $cfg = lv_config();
} catch (Throwable $e) {
    $fatal = $e->getMessage();
}
$adminPass = (string) ($cfg['admin_password'] ?? '');
if (!isset($fatal) && ($adminPass === '' || $adminPass === 'CHANGE_ME' || strlen($adminPass) < 8)) {
    $fatal = "Set an 'admin_password' of at least 8 characters in config.php to use this page.";
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];
$loginError = '';

if (!isset($fatal) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'login') {
        $_SESSION['fails'] = (int) ($_SESSION['fails'] ?? 0);
        if ($_SESSION['fails'] >= 5 && time() - (int) ($_SESSION['last_fail'] ?? 0) < 300) {
            $loginError = 'Too many attempts. Try again in a few minutes.';
        } elseif (hash_equals($adminPass, (string) ($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['authed'] = true;
            $_SESSION['fails'] = 0;
            header('Location: admin.php', true, 303);
            exit;
        } else {
            $_SESSION['fails']++;
            $_SESSION['last_fail'] = time();
            sleep(1);
            $loginError = 'That password is not right.';
        }
    } elseif (!empty($_SESSION['authed']) && hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        if ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            header('Location: admin.php', true, 303);
            exit;
        }
        if ($action === 'status' && isset(LV_STATUS[$_POST['status'] ?? ''])) {
            $stmt = lv_db()->prepare('UPDATE bookings SET status = ? WHERE id = ?');
            $stmt->execute([$_POST['status'], (int) ($_POST['id'] ?? 0)]);
            $back = $_POST['back'] ?? 'admin.php';
            header('Location: ' . (str_starts_with($back, 'admin.php') ? $back : 'admin.php'), true, 303);
            exit;
        }
    }
}

$authed = !isset($fatal) && !empty($_SESSION['authed']);

if ($authed) {
    try {
        lv_db();
    } catch (Throwable $e) {
        error_log('[livitup admin] ' . $e->getMessage());
        $dbError = $e->getMessage();
        $dbHint = lv_db_hint($e);
    }
}

if ($authed && !isset($dbError)) {
    $db = lv_db();
    $q = trim((string) ($_GET['q'] ?? ''));
    $status = $_GET['status'] ?? '';
    $where = [];
    $args = [];
    if ($q !== '') {
        $where[] = '(name LIKE ? OR email LIKE ? OR phone LIKE ? OR path_interest LIKE ? OR medical_notes LIKE ? OR comments LIKE ?)';
        array_push($args, ...array_fill(0, 6, '%' . $q . '%'));
    }
    if (isset(LV_STATUS[$status])) {
        $where[] = 'status = ?';
        $args[] = $status;
    }
    $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    if (($_GET['export'] ?? '') === 'csv') {
        $stmt = $db->prepare("SELECT id, created_at, status, name, phone, email, address, path_interest, mode_pref, structure_pref, age_group, time_pref, medical_flags, medical_notes, comments, source FROM bookings$sqlWhere ORDER BY created_at DESC");
        $stmt->execute($args);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="livitup-bookings-' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['ID', 'Submitted', 'Status', 'Name', 'Phone', 'Email', 'Address', 'Path', 'Mode', 'Format', 'Age group', 'Time', 'Health flags', 'Health notes', 'Comments', 'Source'], ',', '"', '');
        while ($row = $stmt->fetch()) {
            // Prefix values a spreadsheet would treat as formulas.
            $row = array_map(static fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) && !preg_match('/^\+[\d ]+$/', $v) ? "'" . $v : $v, $row);
            fputcsv($out, $row, ',', '"', '');
        }
        exit;
    }

    $stats = $db->query("SELECT COUNT(*) total, SUM(status='new') fresh, SUM(created_at > NOW() - INTERVAL 7 DAY) week, SUM(medical_flags NOT LIKE 'None%') flagged FROM bookings")->fetch();

    $perPage = 25;
    $page = max(1, (int) ($_GET['p'] ?? 1));
    $countStmt = $db->prepare("SELECT COUNT(*) FROM bookings$sqlWhere");
    $countStmt->execute($args);
    $matching = (int) $countStmt->fetchColumn();
    $pages = max(1, (int) ceil($matching / $perPage));
    $page = min($page, $pages);
    $stmt = $db->prepare("SELECT * FROM bookings$sqlWhere ORDER BY created_at DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
    $stmt->execute($args);
    $rows = $stmt->fetchAll();
}

$selfUrl = 'admin.php?' . http_build_query(array_filter(['q' => $q ?? '', 'status' => $status ?? '', 'p' => ($page ?? 1) > 1 ? $page : null]));
$qs = static fn(array $over) => 'admin.php?' . http_build_query(array_filter(array_merge(['q' => $GLOBALS['q'] ?? '', 'status' => $GLOBALS['status'] ?? ''], $over), static fn($v) => $v !== '' && $v !== null));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Bookings — livitup.fit</title>
<style>
:root{--bg:#ece6d9;--surface:#f6f2e8;--text:#1d2118;--muted:#5b5f4e;--accent:#c9842f;--moss:#44573c;--deep:#1b2338;--line:rgba(29,33,24,.14);--err:#a8392f;--flag:#f3e1c2}
@media (prefers-color-scheme:dark){:root{--bg:#15140f;--surface:#1d1b15;--text:#ece7da;--muted:#a39d89;--accent:#e0a04d;--moss:#7fa072;--deep:#0c1020;--line:rgba(236,231,218,.14);--err:#e8806f;--flag:#3a2f1c}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
a{color:inherit}
header{background:var(--deep);color:#eef0f6;padding:16px 24px;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap}
header h1{margin:0;font:500 1.25rem Georgia,serif}
header form{margin:0}
main{max-width:1200px;margin:0 auto;padding:28px 24px 64px}
.btn{font:inherit;font-size:.85rem;border:1px solid var(--line);background:var(--surface);color:var(--text);padding:8px 14px;border-radius:6px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px}
.btn.primary{background:var(--accent);border-color:var(--accent);color:#1b1710}
header .btn{background:transparent;color:#eef0f6;border-color:rgba(255,255,255,.25)}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:24px}
.stat{background:var(--surface);border:1px solid var(--line);border-radius:8px;padding:16px 18px}
.stat b{display:block;font:500 1.8rem Georgia,serif;font-variant-numeric:tabular-nums}
.stat span{color:var(--muted);font-size:.8rem;text-transform:uppercase;letter-spacing:.06em}
.tools{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px;align-items:center}
.tools input,.tools select{font:inherit;padding:8px 12px;border:1px solid var(--line);border-radius:6px;background:var(--surface);color:var(--text)}
.tools input{flex:1;min-width:200px}
.list{display:flex;flex-direction:column;gap:10px}
details{background:var(--surface);border:1px solid var(--line);border-radius:8px}
details[open]{box-shadow:0 8px 24px -16px rgba(0,0,0,.4)}
summary{list-style:none;cursor:pointer;padding:14px 18px;display:grid;grid-template-columns:110px minmax(0,1.2fr) minmax(0,1fr) minmax(0,1.4fr) 96px;gap:14px;align-items:center}
summary .pill{justify-self:end}
summary::-webkit-details-marker{display:none}
.when{color:var(--muted);font-size:.8rem;font-variant-numeric:tabular-nums}
.who b{display:block}
.who span,.contact span{color:var(--muted);font-size:.82rem;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.chips{display:flex;gap:6px;flex-wrap:wrap}
.chip{font-size:.72rem;padding:3px 8px;border-radius:999px;border:1px solid var(--line);white-space:nowrap}
.chip.flag{background:var(--flag);border-color:transparent}
.pill{font-size:.72rem;padding:4px 10px;border-radius:999px;font-weight:600;text-transform:uppercase;letter-spacing:.05em}
.pill.new{background:var(--accent);color:#1b1710}.pill.contacted{background:var(--moss);color:#fff}.pill.enrolled{background:var(--deep);color:#fff}.pill.archived{background:var(--line);color:var(--muted)}
.body{padding:4px 18px 18px;display:grid;grid-template-columns:1fr 1fr;gap:18px 32px;border-top:1px solid var(--line);padding-top:16px;margin:0 18px}
.body dl{margin:0;display:grid;grid-template-columns:130px 1fr;gap:6px 12px;font-size:.88rem}
.body dt{color:var(--muted)}
.body dd{margin:0;white-space:pre-wrap;word-break:break-word}
.acts{grid-column:1/-1;display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.acts form{display:inline}
.empty{text-align:center;color:var(--muted);padding:48px 0}
.pager{display:flex;gap:8px;justify-content:center;margin-top:20px}
.login{max-width:380px;margin:12vh auto;background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:32px}
.login h1{font:500 1.5rem Georgia,serif;margin:0 0 6px}
.login p{color:var(--muted);margin:0 0 20px}
.login input{width:100%;font:inherit;padding:11px 12px;border:1px solid var(--line);border-radius:6px;background:var(--bg);color:var(--text);margin-bottom:12px}
.login .btn{width:100%;justify-content:center;padding:11px}
.error{color:var(--err);font-size:.88rem;margin:0 0 12px}
.setup{max-width:560px;margin-top:6vh}
.setup .fix{color:var(--text);background:var(--flag);border-radius:8px;padding:14px 16px;line-height:1.55}
.setup details{border:0;background:none;margin-top:8px}
.setup summary{display:block;padding:0;color:var(--muted);font-size:.85rem}
.setup code{display:block;margin-top:8px;font-size:.8rem;white-space:pre-wrap;word-break:break-word;color:var(--muted)}
:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
@media (max-width:860px){.stats{grid-template-columns:repeat(2,1fr)}summary{grid-template-columns:1fr auto}summary .contact,summary .chips{display:none}.body{grid-template-columns:1fr}.body dl{grid-template-columns:110px 1fr}}
</style>
</head>
<body>
<?php if (isset($fatal)): ?>
  <div class="login"><h1>Setup needed</h1><p class="error"><?= lv_h($fatal) ?></p></div>
<?php elseif (!$authed): ?>
  <form class="login" method="post" action="admin.php">
    <h1>livitup.fit bookings</h1>
    <p>Enter the admin password to see submissions.</p>
    <?php if ($loginError): ?><p class="error"><?= lv_h($loginError) ?></p><?php endif; ?>
    <input type="hidden" name="action" value="login">
    <input type="password" name="password" placeholder="Admin password" autocomplete="current-password" autofocus required>
    <button class="btn primary" type="submit">Sign in</button>
  </form>
<?php elseif (isset($dbError)): ?>
  <header>
    <h1>livitup.fit · Bookings</h1>
    <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="logout"><button class="btn" type="submit">Sign out</button></form>
  </header>
  <main>
    <div class="login setup">
      <h1>The database isn't connecting yet</h1>
      <p>Bookings can't be saved until this is fixed. Here's what to change:</p>
      <p class="fix"><?= lv_h($dbHint) ?></p>
      <p>After updating config.php or cPanel, reload this page.</p>
      <details><summary>Technical detail</summary><code><?= lv_h($dbError) ?></code></details>
    </div>
  </main>
<?php else: ?>
  <header>
    <h1>livitup.fit · Bookings</h1>
    <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="logout"><button class="btn" type="submit">Sign out</button></form>
  </header>
  <main>
    <div class="stats">
      <div class="stat"><b><?= (int) $stats['total'] ?></b><span>Total bookings</span></div>
      <div class="stat"><b><?= (int) $stats['fresh'] ?></b><span>Not yet contacted</span></div>
      <div class="stat"><b><?= (int) $stats['week'] ?></b><span>Last 7 days</span></div>
      <div class="stat"><b><?= (int) $stats['flagged'] ?></b><span>With health flags</span></div>
    </div>

    <form class="tools" method="get" action="admin.php">
      <input type="search" name="q" value="<?= lv_h($q) ?>" placeholder="Search name, phone, email, notes…">
      <select name="status" onchange="this.form.submit()">
        <option value="">All statuses</option>
        <?php foreach (LV_STATUS as $k => $label): ?><option value="<?= $k ?>"<?= $status === $k ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
      </select>
      <button class="btn" type="submit">Search</button>
      <a class="btn primary" href="<?= lv_h($qs(['export' => 'csv'])) ?>">Export CSV</a>
    </form>

    <div class="list">
      <?php if (!$rows): ?>
        <p class="empty"><?= $q !== '' || $status !== '' ? 'No bookings match that search.' : 'No bookings yet. They will appear here as soon as someone submits the form.' ?></p>
      <?php endif; ?>
      <?php foreach ($rows as $r):
          $flagged = !str_starts_with((string) $r['medical_flags'], 'None');
          $waDigits = preg_replace('/\D/', '', (string) $r['phone']);
          $first = explode(' ', (string) $r['name'])[0];
          $waText = rawurlencode("Hi $first, this is livitup.fit — thank you for booking an assessment with us!");
      ?>
        <details>
          <summary>
            <span class="when"><?= lv_h(date('d M Y', strtotime($r['created_at']))) ?><br><?= lv_h(date('g:i a', strtotime($r['created_at']))) ?></span>
            <span class="who"><b><?= lv_h($r['name']) ?></b><span><?= lv_h($r['path_interest']) ?></span></span>
            <span class="contact"><span><?= lv_h($r['phone']) ?></span><span><?= lv_h($r['email']) ?></span></span>
            <span class="chips">
              <?php foreach (array_filter([$r['mode_pref'], $r['structure_pref'], $r['age_group']]) as $c): ?><span class="chip"><?= lv_h($c) ?></span><?php endforeach; ?>
              <?php if ($flagged): ?><span class="chip flag">Health flags</span><?php endif; ?>
            </span>
            <span class="pill <?= lv_h($r['status']) ?>"><?= lv_h(LV_STATUS[$r['status']] ?? $r['status']) ?></span>
          </summary>
          <div class="body">
            <dl>
              <dt>Phone</dt><dd><a href="tel:<?= lv_h($waDigits) ?>"><?= lv_h($r['phone']) ?></a></dd>
              <dt>Email</dt><dd><a href="mailto:<?= lv_h($r['email']) ?>"><?= lv_h($r['email']) ?></a></dd>
              <dt>Address</dt><dd><?= lv_h($r['address'] ?: '—') ?></dd>
              <dt>Path</dt><dd><?= lv_h($r['path_interest']) ?></dd>
              <dt>Mode</dt><dd><?= lv_h($r['mode_pref'] ?: '—') ?></dd>
              <dt>Format</dt><dd><?= lv_h($r['structure_pref'] ?: '—') ?></dd>
              <dt>Practising</dt><dd><?= lv_h($r['age_group'] ?: '—') ?></dd>
              <dt>Best time</dt><dd><?= lv_h($r['time_pref'] ?: '—') ?></dd>
            </dl>
            <dl>
              <dt>Health flags</dt><dd><?= lv_h(str_replace('; ', "\n", (string) $r['medical_flags'])) ?></dd>
              <dt>Health notes</dt><dd><?= lv_h($r['medical_notes'] ?: '—') ?></dd>
              <dt>Comments</dt><dd><?= lv_h($r['comments'] ?: '—') ?></dd>
              <dt>Came from</dt><dd><?= lv_h($r['source'] ?: 'Booking form') ?></dd>
            </dl>
            <div class="acts">
              <a class="btn primary" href="https://wa.me/<?= lv_h($waDigits) ?>?text=<?= $waText ?>" target="_blank" rel="noopener">WhatsApp <?= lv_h($first) ?></a>
              <?php foreach (LV_STATUS as $k => $label): if ($k === $r['status']) continue; ?>
                <form method="post">
                  <input type="hidden" name="csrf" value="<?= $csrf ?>">
                  <input type="hidden" name="action" value="status">
                  <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                  <input type="hidden" name="status" value="<?= $k ?>">
                  <input type="hidden" name="back" value="<?= lv_h($selfUrl) ?>">
                  <button class="btn" type="submit">Mark <?= strtolower($label) ?></button>
                </form>
              <?php endforeach; ?>
            </div>
          </div>
        </details>
      <?php endforeach; ?>
    </div>

    <?php if ($pages > 1): ?>
      <nav class="pager">
        <?php if ($page > 1): ?><a class="btn" href="<?= lv_h($qs(['p' => $page - 1])) ?>">Newer</a><?php endif; ?>
        <span class="btn" aria-current="page">Page <?= $page ?> of <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="btn" href="<?= lv_h($qs(['p' => $page + 1])) ?>">Older</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  </main>
<?php endif; ?>
</body>
</html>
