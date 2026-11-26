<?php
declare(strict_types=1);

define('APP_ROOT', __DIR__);
/** config lives inside data/ so it survives redeploys when data/ is on a persistent disk */
define('CONFIG_FILE', APP_ROOT . '/data/config.php');
/** maximum number of panel users (including admins) */
const MAX_USERS = 100;
const DEFAULT_PHONE = '051-38430853';
const DEFAULT_WEBSITE = 'https://www.lifesaving-khr.com/';

/** Redirect to the installer when the app has not been set up yet. */
function require_installed(string $setupUrl): void
{
    if (!is_file(CONFIG_FILE)) {
        header('Location: ' . $setupUrl);
        exit;
    }
}

function app_config(): array
{
    static $c = null;
    if ($c === null) {
        $c = require CONFIG_FILE;
        date_default_timezone_set($c['timezone'] ?? 'Asia/Tehran');
    }
    return $c;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = app_config();
        $pdo = new PDO('sqlite:' . $c['db']);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        migrate($pdo);
    }
    return $pdo;
}

function table_has_column(PDO $pdo, string $table, string $col): bool
{
    foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll() as $r) {
        if ($r['name'] === $col) {
            return true;
        }
    }
    return false;
}

function migrate(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS bookings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        d TEXT NOT NULL, t TEXT NOT NULL,
        first TEXT NOT NULL, last TEXT NOT NULL, nid TEXT NOT NULL, phone TEXT NOT NULL,
        code TEXT NOT NULL UNIQUE,
        status TEXT NOT NULL DEFAULT "active",
        ip TEXT NOT NULL DEFAULT "",
        created_at INTEGER NOT NULL,
        UNIQUE (d, t)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS blocks (d TEXT NOT NULL, t TEXT NOT NULL, UNIQUE (d, t))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS closed_dates (d TEXT PRIMARY KEY, reason TEXT NOT NULL DEFAULT "")');
    $pdo->exec('CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL UNIQUE,
        name TEXT NOT NULL DEFAULT "",
        pass_hash TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT "staff",
        perms TEXT NOT NULL DEFAULT "[]",
        active INTEGER NOT NULL DEFAULT 1,
        created_at INTEGER NOT NULL,
        last_login INTEGER NOT NULL DEFAULT 0,
        last_ip TEXT NOT NULL DEFAULT ""
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS audit_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        at INTEGER NOT NULL, uid INTEGER NOT NULL DEFAULT 0, uname TEXT NOT NULL DEFAULT "",
        action TEXT NOT NULL, detail TEXT NOT NULL DEFAULT "", ip TEXT NOT NULL DEFAULT ""
    )');

    // upgrades of older databases
    if (!table_has_column($pdo, 'bookings', 'note')) {
        $pdo->exec('ALTER TABLE bookings ADD COLUMN note TEXT NOT NULL DEFAULT ""');
    }
    if (!table_has_column($pdo, 'bookings', 'source')) {
        $pdo->exec('ALTER TABLE bookings ADD COLUMN source TEXT NOT NULL DEFAULT "web"');
    }
    if (!table_has_column($pdo, 'login_attempts', 'u')) {
        $pdo->exec('ALTER TABLE login_attempts ADD COLUMN u TEXT NOT NULL DEFAULT ""');
    }

    // the old single-password version: turn its password into the "admin" user
    $n = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($n === 0) {
        $c = app_config();
        if (!empty($c['admin_hash'])) {
            $pdo->prepare('INSERT INTO users (username, name, pass_hash, role, perms, created_at) VALUES ("admin", "مدیر سایت", ?, "admin", "[]", ?)')
                ->execute([$c['admin_hash'], time()]);
        }
    }
}

/* ---------- settings ---------- */

function default_settings(): array
{
    return [
        'title' => 'نوبت‌یار', 'days' => [6, 1, 3], 'capacity' => 10, 'horizon' => 14,
        'phone' => DEFAULT_PHONE, 'website' => DEFAULT_WEBSITE,
        'notice' => '', 'notice_on' => false,
    ];
}

function get_settings(): array
{
    $row = db()->query('SELECT v FROM settings WHERE k = "config"')->fetch();
    $saved = $row ? json_decode($row['v'], true) : [];
    $saved = is_array($saved) ? $saved : [];
    if ($row && !isset($saved['capacity'])) {
        // one-time upgrade from the hourly version: Sat/Mon/Wed, N bookings per day
        $saved['days'] = [6, 1, 3];
        $saved['capacity'] = 10;
        unset($saved['start'], $saved['end'], $saved['duration']);
        save_settings(array_merge(default_settings(), $saved));
    }
    return array_merge(default_settings(), $saved);
}

function save_settings(array $s): void
{
    $st = db()->prepare('INSERT INTO settings (k, v) VALUES ("config", ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
    $st->execute([json_encode($s, JSON_UNESCAPED_UNICODE)]);
}

/* ---------- time helpers ---------- */

function to_min(string $t): int
{
    [$h, $m] = array_map('intval', explode(':', $t));
    return $h * 60 + $m;
}

function fmt_min(int $m): string
{
    return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
}

function valid_time(string $t): bool
{
    // numbered places "01".."200" are used instead of clock times
    return (bool) preg_match('/^\d{2,3}$/', $t) || (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
}

function valid_date(string $d): bool
{
    $x = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $x && $x->format('Y-m-d') === $d;
}

function day_times(array $s): array
{
    // no clock times: each day has `capacity` numbered places ("01", "02", ...)
    $out = [];
    for ($i = 1; $i <= max(1, (int) $s['capacity']); $i++) {
        $out[] = sprintf('%02d', $i);
    }
    return $out;
}

/** Working days inside the horizon, whether or not they were closed by the admin. */
function candidate_days(array $s): array
{
    $out = [];
    $d = new DateTimeImmutable('today');
    $wd = array_map('intval', $s['days']);
    for ($i = 0; $i < (int) $s['horizon']; $i++) {
        if (in_array((int) $d->format('w'), $wd, true)) {
            $out[] = $d->format('Y-m-d');
        }
        $d = $d->modify('+1 day');
    }
    return $out;
}

/** d => reason for every closed date. */
function closed_map(): array
{
    $m = [];
    foreach (db()->query('SELECT d, reason FROM closed_dates')->fetchAll() as $r) {
        $m[$r['d']] = $r['reason'];
    }
    return $m;
}

/** Dates (Y-m-d) the public can book, honouring working days, closed days and horizon. */
function open_days(array $s): array
{
    $closed = closed_map();
    return array_values(array_filter(candidate_days($s), fn($d) => !isset($closed[$d])));
}

/** Times of one day that are still in the future (all of them for later days). */
function bookable_times(array $s, string $d): array
{
    return day_times($s);
}

/** Set of "Y-m-d|NN" keys that are booked or blocked between two dates. */
function taken_map(string $from, string $to): array
{
    $st = db()->prepare('SELECT d, t FROM bookings WHERE d BETWEEN ? AND ? UNION SELECT d, t FROM blocks WHERE d BETWEEN ? AND ?');
    $st->execute([$from, $to, $from, $to]);
    $m = [];
    foreach ($st->fetchAll() as $r) {
        $m[$r['d'] . '|' . $r['t']] = true;
    }
    return $m;
}

/**
 * Takes the first free numbered place of a day. The UNIQUE (d, t) key guards against races.
 * Returns ['code' => ..., 't' => ...] or null when the day is full.
 */
function insert_booking(string $d, string $first, string $last, string $nid, string $phone, string $note, string $ip, string $source = 'web'): ?array
{
    $s = get_settings();
    $pdo = db();
    $taken = taken_map($d, $d);
    $free = array_values(array_filter(bookable_times($s, $d), fn($x) => !isset($taken[$d . '|' . $x])));
    foreach ($free as $t) {
        for ($try = 0; $try < 5; $try++) {
            $code = (string) random_int(100000, 999999);
            try {
                $pdo->prepare('INSERT INTO bookings (d, t, first, last, nid, phone, code, ip, created_at, note, source) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$d, $t, $first, $last, $nid, $phone, $code, $ip, time(), $note, $source]);
                return ['code' => $code, 't' => $t];
            } catch (PDOException $e) {
                $msg = $e->getMessage();
                if (strpos($msg, 'bookings.d') !== false) {
                    continue 2;
                }
                if (strpos($msg, 'bookings.code') === false) {
                    throw $e;
                }
            }
        }
    }
    return null;
}

/* ---------- validation ---------- */

function digits_en(string $s): string
{
    return strtr($s, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
}

function digits_fa(string $s): string
{
    return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
}

function valid_nid(string $s): bool
{
    if (!preg_match('/^\d{10}$/', $s) || preg_match('/^(\d)\1{9}$/', $s)) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum += (int) $s[$i] * (10 - $i);
    }
    $r = $sum % 11;
    $c = (int) $s[9];
    return $r < 2 ? $c === $r : $c === 11 - $r;
}

function valid_username(string $u): bool
{
    return (bool) preg_match('/^[a-z0-9_.]{3,32}$/', $u);
}

/** "051-38430853" -> "+985138430853" for tel: links */
function tel_href(string $phone): string
{
    $d = preg_replace('/\D/', '', digits_en($phone));
    if ($d === '') {
        return '';
    }
    return 'tel:' . ($d[0] === '0' ? '+98' . substr($d, 1) : $d);
}

/* ---------- HTTP helpers ---------- */

function json_out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $status = 400): void
{
    json_out(['error' => $msg], $status);
}

function input(): array
{
    $raw = file_get_contents('php://input');
    $j = json_decode($raw ?: '', true);
    return is_array($j) ? $j : [];
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
}

/* ---------- permissions ---------- */

/** Permissions an admin can hand out to staff. (Managing users is admin-only.) */
function perm_defs(): array
{
    return [
        'bookings.view' => 'مشاهدهٔ نوبت‌ها و داشبورد',
        'bookings.manage' => 'ثبت دستی، ویرایش، تغییر وضعیت و لغو نوبت',
        'bookings.export' => 'دانلود خروجی CSV',
        'days.manage' => 'مدیریت روزها (بستن روز، مسدود کردن نوبت)',
        'settings.edit' => 'تغییر تنظیمات سایت و اطلاعات تماس',
        'announce.edit' => 'ویرایش اطلاعیهٔ صفحهٔ اصلی',
        'logs.view' => 'مشاهدهٔ گزارش فعالیت‌ها',
    ];
}

function user_perms(array $u): array
{
    if ($u['role'] === 'admin') {
        return array_merge(array_keys(perm_defs()), ['users.manage']);
    }
    $p = json_decode((string) $u['perms'], true);
    return is_array($p) ? array_values(array_intersect(array_keys(perm_defs()), $p)) : [];
}

/* ---------- admin session ---------- */

function admin_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('nobat_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => is_https()]);
    session_start();
}

/** The signed-in, still-active panel user (re-read from the database on every request) or null. */
function current_user(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    admin_session();
    $cache = null;
    if (!empty($_SESSION['uid']) && (time() - (int) ($_SESSION['seen'] ?? 0)) < 8 * 3600) {
        $st = db()->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
        $st->execute([(int) $_SESSION['uid']]);
        $u = $st->fetch();
        if ($u) {
            $u['perm_list'] = user_perms($u);
            $cache = $u;
        }
    }
    return $cache;
}

function admin_logged_in(): bool
{
    return current_user() !== null;
}

function can(string $perm): bool
{
    $u = current_user();
    return $u !== null && in_array($perm, $u['perm_list'], true);
}

function audit(string $action, string $detail = '', ?array $who = null): void
{
    $u = $who ?? current_user();
    try {
        db()->prepare('INSERT INTO audit_log (at, uid, uname, action, detail, ip) VALUES (?,?,?,?,?,?)')
            ->execute([time(), (int) ($u['id'] ?? 0), (string) ($u['username'] ?? ''), $action, mb_substr($detail, 0, 500), client_ip()]);
        db()->prepare('DELETE FROM audit_log WHERE at < ?')->execute([time() - 180 * 86400]);
    } catch (Throwable $e) {
        error_log('audit: ' . $e->getMessage());
    }
}

function csrf_token(): string
{
    admin_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function csrf_ok(?string $t): bool
{
    admin_session();
    return $t !== null && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t);
}

function login_blocked(string $username): bool
{
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND at > ?');
    $st->execute([client_ip(), time() - 900]);
    if ((int) $st->fetchColumn() >= 8) {
        return true;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE u = ? AND at > ?');
    $st->execute([$username, time() - 900]);
    return (int) $st->fetchColumn() >= 12;
}

function login_failed(string $username): void
{
    db()->prepare('INSERT INTO login_attempts (ip, at, u) VALUES (?, ?, ?)')->execute([client_ip(), time(), $username]);
    db()->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 86400]);
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Footer block with the hayat phone number and website, shared by the public page and the panel. */
function contact_footer(array $s): string
{
    $phone = trim((string) $s['phone']);
    $site = trim((string) $s['website']);
    $out = '<footer class="foot">';
    if ($phone !== '') {
        $out .= '<div>تلفن هیات: <a href="' . h(tel_href($phone)) . '" dir="ltr">' . h(digits_fa($phone)) . '</a></div>';
    }
    if ($site !== '') {
        $out .= '<div>آدرس سایت: <a href="' . h($site) . '" target="_blank" rel="noopener" dir="ltr">' . h($site) . '</a></div>';
    }
    return $out . '</footer>';
}
