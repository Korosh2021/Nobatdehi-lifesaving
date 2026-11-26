<?php
declare(strict_types=1);
require __DIR__ . '/../lib.php';
if (!is_file(CONFIG_FILE)) fail('برنامه نصب نشده است.', 503);
app_config();
security_headers();

$me = current_user();
if (!$me) fail('نیاز به ورود دارید.', 401);
$_SESSION['seen'] = time();

$a = $_GET['a'] ?? '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && !csrf_ok($_SERVER['HTTP_X_CSRF'] ?? null)) fail('نشست منقضی شده است. صفحه را دوباره باز کنید.', 419);

function need(string $p): void
{
    if (!can($p)) fail('اجازهٔ انجام این کار را ندارید.', 403);
}

function booking_rows(): array
{
    return db()->query('SELECT id, d, t, first, last, nid, phone, code, status, note, source, created_at FROM bookings ORDER BY d, t')->fetchAll();
}

function csv_cell(string $v): string
{
    if ($v !== '' && strpos('=+-@', $v[0]) !== false) $v = "'" . $v;
    return '"' . str_replace('"', '""', $v) . '"';
}

function clean_phone(string $s): string
{
    return preg_replace('/\D/', '', digits_en($s));
}

function user_public(array $u): array
{
    return [
        'id' => (int) $u['id'], 'username' => $u['username'], 'name' => $u['name'], 'role' => $u['role'],
        'perms' => user_perms($u), 'active' => (int) $u['active'], 'last_login' => (int) $u['last_login'], 'created_at' => (int) $u['created_at'],
    ];
}

function active_admin_count(int $exceptId = 0): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM users WHERE role = "admin" AND active = 1 AND id != ?');
    $st->execute([$exceptId]);
    return (int) $st->fetchColumn();
}

function user_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
}

/** Validates the shared fields of a user form; returns [name, role, perms]. */
function user_fields(array $in): array
{
    $name = trim((string) ($in['name'] ?? ''));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 60) fail('نام و نام خانوادگی کاربر را وارد کنید (۲ تا ۶۰ نویسه).');
    $role = ($in['role'] ?? '') === 'admin' ? 'admin' : 'staff';
    $perms = array_values(array_intersect(array_keys(perm_defs()), array_map('strval', (array) ($in['perms'] ?? []))));
    return [$name, $role, $perms];
}

try {
    switch ($a) {
        /* ---------- who am I ---------- */
        case 'me': {
            json_out(['user' => user_public($me), 'perms' => $me['perm_list']]);
        }

        /* ---------- dashboard ---------- */
        case 'dash': {
            need('bookings.view');
            $s = get_settings();
            $today = date('Y-m-d');
            $rows = booking_rows();
            $cnt = [];
            $todayN = $todayDone = $upN = $webN = 0;
            foreach ($rows as $r) {
                $cnt[$r['d']] = ($cnt[$r['d']] ?? 0) + 1;
                if ($r['d'] === $today) {
                    $r['status'] === 'done' ? $todayDone++ : $todayN++;
                }
                if ($r['d'] >= $today) $upN++;
                if ($r['source'] === 'web') $webN++;
            }
            $closed = closed_map();
            $days = [];
            foreach (candidate_days($s) as $d) {
                $days[] = ['d' => $d, 'booked' => $cnt[$d] ?? 0, 'cap' => (int) $s['capacity'], 'closed' => isset($closed[$d]), 'reason' => $closed[$d] ?? ''];
            }
            $recent = db()->query('SELECT id, d, t, first, last, code, source, created_at FROM bookings ORDER BY created_at DESC, id DESC LIMIT 8')->fetchAll();
            json_out([
                'today' => $today,
                'cards' => ['today_wait' => $todayN, 'today_done' => $todayDone, 'upcoming' => $upN, 'all' => count($rows), 'web' => $webN],
                'days' => $days, 'recent' => $recent, 'users' => $me['perm_list'] && can('users.manage') ? user_count() : null, 'max_users' => MAX_USERS,
            ]);
        }

        /* ---------- bookings ---------- */
        case 'list': {
            need('bookings.view');
            $rows = booking_rows();
            $today = date('Y-m-d');
            $todayN = $upN = 0;
            foreach ($rows as $r) {
                if ($r['d'] === $today && $r['status'] !== 'done') $todayN++;
                if ($r['d'] >= $today) $upN++;
            }
            json_out(['bookings' => $rows, 'today' => $today, 'stats' => ['today' => $todayN, 'upcoming' => $upN, 'all' => count($rows)], 'days' => candidate_days(get_settings())]);
        }

        case 'status': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('bookings.manage');
            $in = input();
            $id = (int) ($in['id'] ?? 0);
            $status = ($in['status'] ?? '') === 'done' ? 'done' : 'active';
            db()->prepare('UPDATE bookings SET status = ? WHERE id = ?')->execute([$status, $id]);
            audit($status === 'done' ? 'booking.done' : 'booking.undone', 'نوبت #' . $id);
            json_out(['ok' => true]);
        }

        case 'cancel': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('bookings.manage');
            $id = (int) (input()['id'] ?? 0);
            $st = db()->prepare('SELECT d, t, first, last FROM bookings WHERE id = ?');
            $st->execute([$id]);
            if ($b = $st->fetch()) {
                db()->prepare('DELETE FROM bookings WHERE id = ?')->execute([$id]);
                audit('booking.cancel', $b['first'] . ' ' . $b['last'] . ' — ' . $b['d'] . ' شمارهٔ ' . (int) $b['t']);
            }
            json_out(['ok' => true]);
        }

        case 'booking_add': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('bookings.manage');
            $in = input();
            $s = get_settings();
            $d = (string) ($in['d'] ?? '');
            $first = trim((string) ($in['first'] ?? ''));
            $last = trim((string) ($in['last'] ?? ''));
            $nid = clean_phone((string) ($in['nid'] ?? ''));
            $phone = clean_phone((string) ($in['phone'] ?? ''));
            $note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 300);
            if (mb_strlen($first) < 2 || mb_strlen($first) > 40) fail('نام را درست وارد کنید.');
            if (mb_strlen($last) < 2 || mb_strlen($last) > 60) fail('نام خانوادگی را درست وارد کنید.');
            if ($nid !== '' && !valid_nid($nid)) fail('کد ملی معتبر نیست (یا آن را خالی بگذارید).');
            if (!preg_match('/^0\d{10}$/', $phone)) fail('شماره تماس باید ۱۱ رقم و با صفر شروع شود.');
            if (!valid_date($d) || !in_array($d, open_days($s), true)) fail('این روز قابل رزرو نیست.', 409);
            $r = insert_booking($d, $first, $last, $nid, $phone, $note, client_ip(), 'admin');
            if (!$r) fail('ظرفیت این روز پر شده است.', 409);
            audit('booking.add', $first . ' ' . $last . ' — ' . $d . ' شمارهٔ ' . (int) $r['t']);
            json_out(['ok' => true, 'code' => $r['code'], 'n' => (int) $r['t']]);
        }

        case 'booking_edit': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('bookings.manage');
            $in = input();
            $id = (int) ($in['id'] ?? 0);
            $first = trim((string) ($in['first'] ?? ''));
            $last = trim((string) ($in['last'] ?? ''));
            $nid = clean_phone((string) ($in['nid'] ?? ''));
            $phone = clean_phone((string) ($in['phone'] ?? ''));
            $note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 300);
            if (mb_strlen($first) < 2 || mb_strlen($first) > 40) fail('نام را درست وارد کنید.');
            if (mb_strlen($last) < 2 || mb_strlen($last) > 60) fail('نام خانوادگی را درست وارد کنید.');
            if ($nid !== '' && !valid_nid($nid)) fail('کد ملی معتبر نیست.');
            if (!preg_match('/^0\d{10}$/', $phone)) fail('شماره تماس باید ۱۱ رقم و با صفر شروع شود.');
            $st = db()->prepare('UPDATE bookings SET first = ?, last = ?, nid = ?, phone = ?, note = ? WHERE id = ?');
            $st->execute([$first, $last, $nid, $phone, $note, $id]);
            if (!$st->rowCount()) fail('نوبت پیدا نشد.', 404);
            audit('booking.edit', 'نوبت #' . $id . ' — ' . $first . ' ' . $last);
            json_out(['ok' => true]);
        }

        /* ---------- days ---------- */
        case 'day': {
            need('days.manage');
            $s = get_settings();
            $days = candidate_days($s);
            $closed = closed_map();
            $d = (string) ($_GET['d'] ?? '');
            if ($d === '' || !in_array($d, $days, true)) $d = $days[0] ?? '';
            if ($d === '') json_out(['days' => [], 'closed' => $closed, 'd' => '', 'slots' => []]);
            $pdo = db();
            $b = $pdo->prepare('SELECT t, first, last FROM bookings WHERE d = ?');
            $b->execute([$d]);
            $booked = [];
            foreach ($b->fetchAll() as $r) $booked[$r['t']] = $r['first'] . ' ' . $r['last'];
            $k = $pdo->prepare('SELECT t FROM blocks WHERE d = ?');
            $k->execute([$d]);
            $blocked = array_column($k->fetchAll(), 't');
            $slots = [];
            foreach (day_times($s) as $t) {
                $slots[] = ['t' => $t, 'state' => isset($booked[$t]) ? 'booked' : (in_array($t, $blocked, true) ? 'blocked' : 'free'), 'name' => $booked[$t] ?? ''];
            }
            json_out(['days' => $days, 'closed' => $closed, 'd' => $d, 'slots' => $slots]);
        }

        case 'block': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('days.manage');
            $in = input();
            $d = (string) ($in['d'] ?? '');
            $t = (string) ($in['t'] ?? '');
            if (!valid_date($d) || !valid_time($t)) fail('زمان نامعتبر است.');
            if (!empty($in['on'])) {
                $st = db()->prepare('SELECT 1 FROM bookings WHERE d = ? AND t = ?');
                $st->execute([$d, $t]);
                if ($st->fetch()) fail('این شماره رزرو شده است. ابتدا نوبت را لغو کنید.', 409);
                db()->prepare('INSERT OR IGNORE INTO blocks (d, t) VALUES (?, ?)')->execute([$d, $t]);
                audit('slot.block', $d . ' شمارهٔ ' . (int) $t);
            } else {
                db()->prepare('DELETE FROM blocks WHERE d = ? AND t = ?')->execute([$d, $t]);
                audit('slot.unblock', $d . ' شمارهٔ ' . (int) $t);
            }
            json_out(['ok' => true]);
        }

        case 'close_day': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('days.manage');
            $in = input();
            $d = (string) ($in['d'] ?? '');
            if (!valid_date($d)) fail('تاریخ نامعتبر است.');
            if (!empty($in['on'])) {
                $reason = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 100);
                db()->prepare('INSERT INTO closed_dates (d, reason) VALUES (?, ?) ON CONFLICT(d) DO UPDATE SET reason = excluded.reason')->execute([$d, $reason]);
                $st = db()->prepare('SELECT COUNT(*) FROM bookings WHERE d = ?');
                $st->execute([$d]);
                audit('day.close', $d . ($reason !== '' ? ' — ' . $reason : ''));
                json_out(['ok' => true, 'booked' => (int) $st->fetchColumn()]);
            }
            db()->prepare('DELETE FROM closed_dates WHERE d = ?')->execute([$d]);
            audit('day.open', $d);
            json_out(['ok' => true]);
        }

        /* ---------- settings & notice ---------- */
        case 'cfg': {
            if (!$post) {
                if (!can('settings.edit') && !can('announce.edit')) fail('اجازهٔ انجام این کار را ندارید.', 403);
                json_out(['settings' => get_settings()]);
            }
            need('settings.edit');
            $in = input();
            $days = array_values(array_unique(array_filter(array_map('intval', (array) ($in['days'] ?? [])), fn($x) => $x >= 0 && $x <= 6)));
            $phone = trim(digits_en((string) ($in['phone'] ?? '')));
            $site = trim((string) ($in['website'] ?? ''));
            $new = [
                'title' => mb_substr(trim((string) ($in['title'] ?? '')), 0, 50),
                'days' => $days,
                'capacity' => (int) ($in['capacity'] ?? 0),
                'horizon' => (int) ($in['horizon'] ?? 0),
                'phone' => $phone,
                'website' => $site,
            ];
            if ($new['title'] === '') fail('نام مجموعه را وارد کنید.');
            if (!$days) fail('حداقل یک روز کاری انتخاب کنید.');
            if ($new['capacity'] < 1 || $new['capacity'] > 200) fail('ظرفیت هر روز باید بین ۱ تا ۲۰۰ باشد.');
            if ($new['horizon'] < 1 || $new['horizon'] > 90) fail('تعداد روزهای آینده نامعتبر است.');
            if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{5,30}$/', $phone)) fail('شمارهٔ تلفن نامعتبر است.');
            if ($site !== '' && (!preg_match('~^https?://~i', $site) || !filter_var($site, FILTER_VALIDATE_URL) || strlen($site) > 200)) fail('آدرس سایت باید با http:// یا https:// شروع شود.');
            $s = array_merge(get_settings(), $new);
            save_settings($s);
            audit('settings.save', 'تنظیمات سایت ذخیره شد');
            json_out(['ok' => true, 'settings' => $s]);
        }

        case 'notice': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('announce.edit');
            $in = input();
            $text = mb_substr(trim((string) ($in['text'] ?? '')), 0, 400);
            $on = !empty($in['on']) && $text !== '';
            save_settings(array_merge(get_settings(), ['notice' => $text, 'notice_on' => $on]));
            audit('notice.save', $on ? 'اطلاعیه فعال شد' : 'اطلاعیه غیرفعال شد');
            json_out(['ok' => true, 'on' => $on]);
        }

        /* ---------- own account ---------- */
        case 'password': {
            if (!$post) fail('روش نامعتبر.', 405);
            $in = input();
            if (!password_verify((string) ($in['current'] ?? ''), $me['pass_hash'])) fail('رمز فعلی درست نیست.', 403);
            $new = (string) ($in['new'] ?? '');
            if (strlen($new) < 8) fail('رمز جدید باید دست‌کم ۸ نویسه باشد.');
            db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            audit('password.change', 'تغییر رمز خود');
            json_out(['ok' => true]);
        }

        case 'profile': {
            if (!$post) fail('روش نامعتبر.', 405);
            $name = trim((string) (input()['name'] ?? ''));
            if (mb_strlen($name) < 2 || mb_strlen($name) > 60) fail('نام را وارد کنید (۲ تا ۶۰ نویسه).');
            db()->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $me['id']]);
            json_out(['ok' => true]);
        }

        /* ---------- users (admins only) ---------- */
        case 'users': {
            need('users.manage');
            $rows = db()->query('SELECT * FROM users ORDER BY role = "admin" DESC, username')->fetchAll();
            json_out(['users' => array_map('user_public', $rows), 'count' => count($rows), 'max' => MAX_USERS, 'perm_defs' => perm_defs(), 'me' => (int) $me['id']]);
        }

        case 'user_save': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('users.manage');
            $in = input();
            $id = (int) ($in['id'] ?? 0);
            [$name, $role, $perms] = user_fields($in);
            $active = !empty($in['active']) ? 1 : 0;
            $pw = (string) ($in['password'] ?? '');
            $pdo = db();

            if ($id === 0) {
                $username = strtolower(trim((string) ($in['username'] ?? '')));
                if (!valid_username($username)) fail('نام کاربری باید ۳ تا ۳۲ نویسه و فقط شامل حروف انگلیسی، عدد، نقطه یا زیرخط باشد.');
                if (strlen($pw) < 8) fail('رمز باید دست‌کم ۸ نویسه باشد.');
                if (user_count() >= MAX_USERS) fail('به سقف ' . digits_fa((string) MAX_USERS) . ' کاربر رسیده‌اید. ابتدا کاربری را حذف کنید.', 409);
                $st = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
                $st->execute([$username]);
                if ($st->fetch()) fail('این نام کاربری قبلاً ثبت شده است.', 409);
                $pdo->prepare('INSERT INTO users (username, name, pass_hash, role, perms, active, created_at) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$username, $name, password_hash($pw, PASSWORD_DEFAULT), $role, json_encode($perms), $active, time()]);
                audit('user.create', $username . ($role === 'admin' ? ' (مدیر)' : ''));
                json_out(['ok' => true]);
            }

            $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $st->execute([$id]);
            $u = $st->fetch();
            if (!$u) fail('کاربر پیدا نشد.', 404);
            if ($id === (int) $me['id'] && ($role !== $u['role'] || !$active)) fail('نقش یا وضعیت حساب خودتان را نمی‌توانید تغییر دهید.', 409);
            if ($u['role'] === 'admin' && (int) $u['active'] === 1 && ($role !== 'admin' || !$active) && active_admin_count($id) === 0) {
                fail('حداقل یک مدیر فعال باید باقی بماند.', 409);
            }
            if ($pw !== '' && strlen($pw) < 8) fail('رمز جدید باید دست‌کم ۸ نویسه باشد.');
            $pdo->prepare('UPDATE users SET name = ?, role = ?, perms = ?, active = ? WHERE id = ?')->execute([$name, $role, json_encode($perms), $active, $id]);
            if ($pw !== '') {
                $pdo->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
            }
            audit('user.update', $u['username'] . ($pw !== '' ? ' (با تغییر رمز)' : '') . (!$active ? ' (غیرفعال)' : ''));
            json_out(['ok' => true]);
        }

        case 'user_bulk': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('users.manage');
            $in = input();
            [, $role, $perms] = user_fields(['name' => 'xx'] + $in);
            $lines = preg_split('/\R/u', trim((string) ($in['lines'] ?? ''))) ?: [];
            $lines = array_values(array_filter(array_map('trim', $lines), fn($l) => $l !== ''));
            if (!$lines) fail('هیچ سطری وارد نشده است.');
            if (count($lines) > MAX_USERS) fail('در هر بار حداکثر ' . digits_fa((string) MAX_USERS) . ' سطر مجاز است.');
            $pdo = db();
            $room = MAX_USERS - user_count();
            $made = 0;
            $errors = [];
            $pdo->beginTransaction();
            try {
                foreach ($lines as $i => $line) {
                    $n = $i + 1;
                    $p = array_map('trim', preg_split('/[,;\t]+/u', $line));
                    if (count($p) < 3) { $errors[] = "سطر $n: قالب باید «نام کاربری, نام کامل, رمز» باشد."; continue; }
                    $username = strtolower($p[0]);
                    $name = $p[1];
                    $pw = $p[2];
                    if (!valid_username($username)) { $errors[] = "سطر $n: نام کاربری نامعتبر ($p[0])."; continue; }
                    if (mb_strlen($name) < 2 || mb_strlen($name) > 60) { $errors[] = "سطر $n: نام کامل نامعتبر."; continue; }
                    if (strlen($pw) < 8) { $errors[] = "سطر $n: رمز کوتاه‌تر از ۸ نویسه."; continue; }
                    if ($made >= $room) { $errors[] = "سطر $n: ظرفیت " . digits_fa((string) MAX_USERS) . ' کاربر پر شده است.'; continue; }
                    $st = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
                    $st->execute([$username]);
                    if ($st->fetch()) { $errors[] = "سطر $n: نام کاربری «$username» تکراری است."; continue; }
                    $pdo->prepare('INSERT INTO users (username, name, pass_hash, role, perms, active, created_at) VALUES (?,?,?,?,?,1,?)')
                        ->execute([$username, $name, password_hash($pw, PASSWORD_DEFAULT), $role, json_encode($perms), time()]);
                    $made++;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            if ($made) audit('user.bulk', $made . ' کاربر به‌صورت گروهی ساخته شد');
            json_out(['ok' => true, 'created' => $made, 'errors' => $errors]);
        }

        case 'user_delete': {
            if (!$post) fail('روش نامعتبر.', 405);
            need('users.manage');
            $id = (int) (input()['id'] ?? 0);
            if ($id === (int) $me['id']) fail('حساب خودتان را نمی‌توانید حذف کنید.', 409);
            $st = db()->prepare('SELECT * FROM users WHERE id = ?');
            $st->execute([$id]);
            $u = $st->fetch();
            if (!$u) fail('کاربر پیدا نشد.', 404);
            if ($u['role'] === 'admin' && (int) $u['active'] === 1 && active_admin_count($id) === 0) fail('حداقل یک مدیر فعال باید باقی بماند.', 409);
            db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
            audit('user.delete', $u['username']);
            json_out(['ok' => true]);
        }

        /* ---------- activity log ---------- */
        case 'logs': {
            need('logs.view');
            $rows = db()->query('SELECT at, uname, action, detail, ip FROM audit_log ORDER BY id DESC LIMIT 400')->fetchAll();
            json_out(['logs' => $rows]);
        }

        /* ---------- CSV ---------- */
        case 'export': {
            need('bookings.export');
            audit('export.csv', 'دانلود CSV نوبت‌ها');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="bookings-' . date('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            echo "\xEF\xBB\xBF";
            echo implode(',', array_map('csv_cell', ['تاریخ (میلادی)', 'شماره نوبت', 'نام', 'نام خانوادگی', 'کد ملی', 'شماره تماس', 'کد پیگیری', 'وضعیت', 'توضیح', 'منبع'])) . "\r\n";
            foreach (booking_rows() as $r) {
                echo implode(',', [
                    csv_cell($r['d']), csv_cell((string) (int) $r['t']), csv_cell($r['first']), csv_cell($r['last']),
                    ($r['nid'] === '' ? '""' : '"=""' . $r['nid'] . '"""'), '"=""' . $r['phone'] . '"""', csv_cell($r['code']),
                    csv_cell($r['status'] === 'done' ? 'انجام شد' : 'در انتظار'),
                    csv_cell((string) $r['note']), csv_cell($r['source'] === 'admin' ? 'ثبت دستی' : 'آنلاین'),
                ]) . "\r\n";
            }
            exit;
        }

        default:
            fail('درخواست نامعتبر است.', 404);
    }
} catch (Throwable $e) {
    error_log('nobat admin api: ' . $e->getMessage());
    fail('خطای سرور. دوباره تلاش کنید.', 500);
}
