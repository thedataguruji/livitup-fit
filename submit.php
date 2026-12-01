<?php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

header('X-Robots-Tag: noindex');

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

function respond(bool $ok, int $status, array $payload, bool $json): never
{
    http_response_code($status);
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok] + $payload, JSON_UNESCAPED_UNICODE);
        exit;
    }
    $title = $ok ? 'Thank you' : ($status === 422 ? 'A few details need another look' : "Your details didn't reach us");
    $body = $ok
        ? '<p>We have your details. Expect a call or WhatsApp from us within 24 hours to set up your assessment.</p>'
        : '<p>' . lv_h($payload['message'] ?? 'Please go back and check the form.') . '</p>'
          . (!empty($payload['errors']) ? '<ul><li>' . implode('</li><li>', array_map('lv_h', $payload['errors'])) . '</li></ul>' : '')
          . ($status !== 422 ? '<p><a href="https://wa.me/919833182200">Message us on WhatsApp instead</a>, or try again in a minute.</p>' : '');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . $title . ' — livitup.fit</title><style>body{margin:0;font-family:Georgia,serif;background:#1b2338;color:#eef0f6;display:grid;place-items:center;min-height:100vh;padding:24px}'
        . 'main{max-width:520px;background:#f6f2e8;color:#1d2118;border-radius:10px;padding:40px 32px}h1{margin:0 0 12px;font-weight:500}a{color:#a5671f}li{margin:4px 0}</style></head>'
        . '<body><main><h1>' . $title . '</h1>' . $body . '<p><a href="./#book">' . ($ok ? 'Back to livitup.fit' : 'Back to the form') . '</a></p></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ./#book', true, 303);
    exit;
}

// Honeypot: real visitors never see or fill this field.
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    respond(true, 200, ['firstName' => ''], $wantsJson);
}

// Time trap: the page stamps the form when it loads; bots tend to post instantly.
$started = (int) ($_POST['t'] ?? 0);
if ($started > 0 && (time() * 1000 - $started) < 3000) {
    respond(true, 200, ['firstName' => ''], $wantsJson);
}

$str = static fn(string $k, int $max): string => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $max);
$pick = static fn(string $k, array $allowed): ?string => isset($allowed[$_POST[$k] ?? '']) ? $allowed[$_POST[$k]] : null;
$many = static function (string $k, array $allowed): array {
    $raw = $_POST[$k] ?? [];
    $raw = is_array($raw) ? $raw : [$raw];
    return array_values(array_intersect_key($allowed, array_flip(array_map('strval', $raw))));
};

$errors = [];

$name = preg_replace('/\s+/u', ' ', $str('name', 150));
if (mb_strlen($name) < 2) {
    $errors['name'] = 'Please enter your full name.';
}

$phoneRaw = $str('phone', 30);
$digits = preg_replace('/\D/', '', $phoneRaw);
$phone = '';
if (str_starts_with($phoneRaw, '+') && !str_starts_with($digits, '91')) {
    if (strlen($digits) >= 8 && strlen($digits) <= 15) {
        $phone = '+' . $digits;
    }
} else {
    $local = preg_replace('/^(91|0)(?=\d{10}$)/', '', $digits);
    if (preg_match('/^[6-9]\d{9}$/', $local)) {
        $phone = '+91 ' . substr($local, 0, 5) . ' ' . substr($local, 5);
    }
}
if ($phone === '') {
    $errors['phone'] = 'Please enter a valid 10-digit mobile number.';
}

$email = strtolower($str('email', 150));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors['email'] = 'Please enter a valid email address.';
}

$address = $str('address', 1000);

$paths = $many('path', LV_PATHS);
if (!$paths) {
    $errors['path'] = 'Pick at least one path.';
}

$mode = $pick('mode', LV_MODE);
$structure = $pick('structure', LV_STRUCTURE);
$age = $pick('age_group', LV_AGE);
$timePref = $pick('time_pref', LV_TIME);

$medicalKeys = array_intersect(array_map('strval', (array) ($_POST['medical'] ?? [])), array_keys(LV_MEDICAL));
if (in_array('none', $medicalKeys, true) && count($medicalKeys) > 1) {
    $medicalKeys = array_diff($medicalKeys, ['none']);
}
$medical = array_values(array_intersect_key(LV_MEDICAL, array_flip($medicalKeys)));
if (!$medical) {
    $errors['medical'] = 'Tick any that apply, or "None of these".';
}
$onlyNone = array_values($medicalKeys) === ['none'];

$medicalNotes = $str('medical_notes', 2000);
if (!$onlyNone && $medical && mb_strlen($medicalNotes) < 2) {
    $errors['medical_notes'] = 'Tell us a little about the condition(s) you ticked.';
}

$comments = $str('comments', 2000);
$source = preg_replace('/[^a-z0-9:_-]/i', '', $str('source', 60));

if (($_POST['consent'] ?? '') !== '1') {
    $errors['consent'] = 'Please confirm we can store your details to contact you.';
}

if ($errors) {
    respond(false, 422, ['message' => 'A few details need another look.', 'errors' => $errors], $wantsJson);
}

try {
    $db = lv_db();

    $recent = $db->prepare('SELECT COUNT(*) FROM bookings WHERE ip_hash = ? AND created_at > (NOW() - INTERVAL 1 HOUR)');
    $recent->execute([lv_ip_hash()]);
    if ((int) $recent->fetchColumn() >= 5) {
        respond(false, 429, ['message' => "We've already received a few requests from this connection, so we'll be in touch soon."], $wantsJson);
    }

    $stmt = $db->prepare(
        'INSERT INTO bookings (name, phone, email, address, path_interest, mode_pref, structure_pref, age_group, time_pref,
            medical_flags, medical_notes, comments, consent, source, ip_hash, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)'
    );
    $stmt->execute([
        $name, $phone, $email, $address ?: null, implode('; ', $paths), $mode, $structure, $age, $timePref,
        implode('; ', $medical), $medicalNotes ?: null, $comments ?: null, $source ?: null,
        lv_ip_hash(), mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
    ]);
    $id = (int) $db->lastInsertId();
} catch (Throwable $e) {
    error_log('[livitup submit] ' . $e->getMessage());
    respond(false, 500, ['message' => "The problem is on our side — nothing you entered is wrong."], $wantsJson);
}

$notify = trim((string) (lv_config()['notify_email'] ?? ''));
if ($notify !== '' && filter_var($notify, FILTER_VALIDATE_EMAIL)) {
    $lines = [
        "New booking #$id",
        '',
        "Name:      $name",
        "Phone:     $phone",
        "Email:     $email",
        'Path:      ' . implode('; ', $paths),
        'Format:    ' . (implode(' / ', array_filter([$mode, $structure, $age, $timePref])) ?: '—'),
        'Health:    ' . implode('; ', $medical),
        'Notes:     ' . ($medicalNotes ?: '—'),
        'Address:   ' . ($address ?: '—'),
        'Comments:  ' . ($comments ?: '—'),
    ];
    $subject = 'New livitup.fit booking: ' . str_replace(["\r", "\n"], ' ', $name);
    $host = preg_replace('/^www\./', '', $_SERVER['HTTP_HOST'] ?? 'livitup.fit');
    $headers = "From: livitup.fit <no-reply@$host>\r\nReply-To: $email\r\nContent-Type: text/plain; charset=utf-8";
    @mail($notify, $subject, implode("\n", $lines), $headers);
}

respond(true, 200, ['id' => $id, 'firstName' => explode(' ', $name)[0]], $wantsJson);
