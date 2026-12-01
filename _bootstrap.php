<?php
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

const LV_PATHS = [
    'ashtanga'  => 'Breath & Movement (Ashtanga Yoga)',
    'nutrition' => 'Fuel & Vitality (Nutrition)',
    'synergy'   => 'The Complete Synergy (Yoga & Nutrition)',
    'talk'      => "Let's talk — my goals are a bit different",
];

const LV_MEDICAL = [
    'injuries' => 'Current injuries (back, knees, neck or shoulders)',
    'cardio'   => 'High blood pressure / heart condition / epilepsy / vertigo',
    'joints'   => 'Arthritis / osteoporosis / carpal tunnel syndrome',
    'surgery'  => 'Major surgery in the last 12 months',
    'none'     => 'None of these',
];

const LV_MODE = ['online' => 'Online', 'studio' => 'In-studio (Mahim)', 'either' => 'Either works'];
const LV_STRUCTURE = ['group' => 'Group batch', 'personal' => 'Personal training', 'unsure' => 'Not sure yet'];
const LV_AGE = ['adult' => 'Adult', 'senior' => 'Senior citizen', 'child' => 'Child'];
const LV_TIME = ['early' => 'Early morning', 'morning' => 'Morning', 'evening' => 'Evening', 'flexible' => 'Flexible'];
const LV_STATUS = ['new' => 'New', 'contacted' => 'Contacted', 'enrolled' => 'Enrolled', 'archived' => 'Archived'];

function lv_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $path = __DIR__ . '/config.php';
    if (!is_file($path)) {
        throw new RuntimeException('config.php is missing next to submit.php');
    }
    $cfg = require $path;
    foreach (['db_name', 'db_user', 'db_pass'] as $key) {
        if (lv_is_placeholder($cfg[$key] ?? '')) {
            throw new RuntimeException("config.php still has a placeholder for '$key'. Open config.php in cPanel File Manager and replace it with the real value from cPanel → MySQL Databases.");
        }
    }
    return $cfg;
}

function lv_is_placeholder(mixed $value): bool
{
    $v = trim((string) $value);
    return $v === '' || preg_match('/^(CHANGE_ME|PASTE_|CHOOSE_)/', $v) === 1;
}

function lv_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $c = lv_config();
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $c['db_host'] ?? 'localhost',
        (int) ($c['db_port'] ?? 3306),
        $c['db_name']
    );
    $pdo = new PDO($dsn, $c['db_user'], $c['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    lv_ensure_schema($pdo);
    return $pdo;
}

// Creates the table on first run, and adds any column missing from an
// older version of the table (e.g. one created from the original SQL snippet).
function lv_ensure_schema(PDO $pdo): void
{
    $columns = [
        'created_at'     => "DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP",
        'status'         => "VARCHAR(20) NOT NULL DEFAULT 'new'",
        'name'           => "VARCHAR(150) NOT NULL",
        'phone'          => "VARCHAR(30) NOT NULL",
        'email'          => "VARCHAR(150) NOT NULL",
        'address'        => "TEXT NULL",
        'path_interest'  => "VARCHAR(500) NOT NULL",
        'mode_pref'      => "VARCHAR(40) NULL",
        'structure_pref' => "VARCHAR(40) NULL",
        'age_group'      => "VARCHAR(40) NULL",
        'time_pref'      => "VARCHAR(40) NULL",
        'medical_flags'  => "VARCHAR(500) NOT NULL",
        'medical_notes'  => "TEXT NULL",
        'comments'       => "TEXT NULL",
        'consent'        => "TINYINT(1) NOT NULL DEFAULT 0",
        'source'         => "VARCHAR(60) NULL",
        'ip_hash'        => "CHAR(64) NULL",
        'user_agent'     => "VARCHAR(255) NULL",
    ];

    $defs = ["id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY"];
    foreach ($columns as $name => $type) {
        $defs[] = "`$name` $type";
    }
    $defs[] = "KEY idx_created (created_at)";
    $defs[] = "KEY idx_status (status)";
    $pdo->exec('CREATE TABLE IF NOT EXISTS bookings (' . implode(', ', $defs) . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    $existing = array_column($pdo->query('SHOW COLUMNS FROM bookings')->fetchAll(), 'Null', 'Field');
    foreach ($columns as $name => $type) {
        if (!isset($existing[$name])) {
            $pdo->exec("ALTER TABLE bookings ADD COLUMN `$name` $type");
        }
    }
    // The original snippet made medical_notes NOT NULL; it is optional when "None of these" is picked.
    if (($existing['medical_notes'] ?? 'YES') === 'NO') {
        $pdo->exec('ALTER TABLE bookings MODIFY medical_notes TEXT NULL');
    }
}

// Turns a database error into a plain-English fix for the admin page.
function lv_db_hint(Throwable $e): string
{
    $m = $e->getMessage();
    $code = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
    if ($code === 1045 || str_contains($m, '1045')) {
        return "The database username or password in config.php doesn't match. Use the full username as cPanel shows it (with the account prefix, e.g. abc123_app). If the password has a quote ' or a backslash \\ in it, set a new password in cPanel → MySQL Databases without those characters, and paste it again.";
    }
    if ($code === 1049 || str_contains($m, '1049')) {
        return "config.php names a database that doesn't exist. Use the full database name exactly as cPanel → MySQL Databases lists it, including the account prefix (e.g. abc123_bookings).";
    }
    if ($code === 1044 || $code === 1142 || str_contains($m, '1044') || str_contains($m, '1142')) {
        return "This database user isn't allowed into the database named in config.php. Check two things: (1) 'db_name' must be the full name exactly as cPanel → MySQL Databases lists it, including the account prefix (e.g. abc123_bookings, not just bookings). (2) In cPanel → MySQL Databases → 'Add User To Database', pick this user and this database, and tick ALL PRIVILEGES.";
    }
    if ($code === 2002 || str_contains($m, '2002') || str_contains($m, 'getaddrinfo')) {
        return "PHP can't reach the database server. Set 'db_host' to 'localhost' in config.php.";
    }
    if ($e instanceof RuntimeException) {
        return $m;
    }
    return 'Send this error message to your developer.';
}

function lv_client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function lv_ip_hash(): string
{
    return hash_hmac('sha256', lv_client_ip(), (string) lv_config()['db_pass']);
}

function lv_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
