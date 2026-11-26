<?php
declare(strict_types=1);
require __DIR__ . '/../lib.php';
require_installed('../setup.php');
$cfg = app_config();
security_headers();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$error = '';
$action = $_POST['do'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'logout') {
    if (csrf_ok($_POST['csrf'] ?? null)) {
        $_SESSION = [];
        session_destroy();
    }
    header('Location: ./');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'login') {
    admin_session();
    $username = strtolower(trim((string) ($_POST['username'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    if (login_blocked($username)) {
        $error = 'تعداد تلاش‌های ناموفق زیاد بود. ۱۵ دقیقه بعد دوباره امتحان کنید.';
    } else {
        $st = db()->prepare('SELECT * FROM users WHERE username = ?');
        $st->execute([$username]);
        $u = $st->fetch();
        // always run one hash check so timing does not reveal whether the username exists
        $hash = $u['pass_hash'] ?? '$2y$10$5pOksIA2yCks7.6kOtFpK.XSwmwZPRwQOsyoVD6DdIuDSH03BqGRW';
        $okPass = password_verify($password, $hash);
        if ($u && $okPass && (int) $u['active'] === 1) {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $u['id'];
            $_SESSION['seen'] = time();
            db()->prepare('UPDATE users SET last_login = ?, last_ip = ? WHERE id = ?')->execute([time(), client_ip(), $u['id']]);
            audit('login', 'ورود به پنل', $u);
            header('Location: ./');
            exit;
        }
        login_failed($username);
        usleep(400000);
        $error = $u && $okPass ? 'این حساب غیرفعال شده است. با مدیر سایت تماس بگیرید.' : 'نام کاربری یا رمز درست نیست.';
    }
}

$me = current_user();
$s = get_settings();
$title = $s['title'];
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>پنل مدیریت | <?= h($title) ?></title>
<link rel="stylesheet" href="../assets/style.css">
</head>
<?php if (!$me): ?>
<body class="narrow">
<main class="wrap">
  <header class="top"><div class="brand"><b><?= h($title) ?></b><small>ورود به پنل مدیریت</small></div></header>
  <form method="post" class="card form-stack" autocomplete="off">
    <input type="hidden" name="do" value="login">
    <?php if ($error): ?><p class="err" role="alert"><?= h($error) ?></p><?php endif; ?>
    <div class="field"><label for="username">نام کاربری</label><input id="username" name="username" dir="ltr" required autofocus autocomplete="username" autocapitalize="none" spellcheck="false" value="<?= h((string) ($_POST['username'] ?? '')) ?>"></div>
    <div class="field"><label for="password">رمز عبور</label><input id="password" name="password" type="password" required autocomplete="current-password"></div>
    <button class="btn primary" type="submit">ورود</button>
  </form>
  <p class="hint" style="margin-top:12px"><a href="../">بازگشت به صفحهٔ رزرو</a></p>
  <?= contact_footer($s) ?>
</main>
</body>
<?php else: ?>
<body>
<div class="wrap" id="app" data-csrf="<?= h(csrf_token()) ?>" data-perms="<?= h(json_encode($me['perm_list'])) ?>" data-name="<?= h($me['name']) ?>" data-user="<?= h($me['username']) ?>" data-role="<?= h($me['role']) ?>">
  <header class="top noprint">
    <div class="brand"><b><?= h($title) ?></b><small>پنل مدیریت · <?= h($me['name']) ?> <span dir="ltr">(<?= h($me['username']) ?>)</span></small></div>
    <nav class="tabs" role="tablist" aria-label="بخش‌ها" id="tabs">
      <form method="post" class="logout"><input type="hidden" name="do" value="logout"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><button type="submit">خروج</button></form>
    </nav>
  </header>

  <!-- داشبورد -->
  <section id="vDash" class="admin" hidden>
    <div id="d_cards" class="stats"></div>
    <div class="grid2">
      <div class="card"><h2>ظرفیت روزهای پیش رو</h2><div id="d_days" class="bars"></div></div>
      <div class="card"><h2>آخرین نوبت‌های ثبت‌شده</h2><div id="d_recent"></div></div>
    </div>
  </section>

  <!-- نوبت‌ها -->
  <section id="vBookings" class="admin" hidden>
    <div>
      <div class="bar noprint">
        <select id="a_scope" aria-label="بازه نمایش"><option value="upcoming">از امروز به بعد</option><option value="today">فقط امروز</option><option value="all">همه</option></select>
        <select id="a_status" aria-label="وضعیت"><option value="">همهٔ وضعیت‌ها</option><option value="active">در انتظار</option><option value="done">انجام شد</option></select>
        <input id="a_q" class="grow" type="search" placeholder="جستجو با نام، کد ملی، تلفن، کد پیگیری یا توضیح">
        <button id="a_add" class="btn primary" type="button" hidden>+ ثبت نوبت دستی</button>
        <button id="a_print" class="btn" type="button">چاپ فهرست</button>
        <a id="a_csv" class="btn" href="api.php?a=export" hidden>دانلود CSV</a>
      </div>

      <form id="bkForm" class="card form-stack noprint" novalidate autocomplete="off" hidden>
        <h2 id="bk_title">ثبت نوبت دستی</h2>
        <div class="fields">
          <div class="field"><label for="bk_first">نام</label><input id="bk_first" maxlength="40"></div>
          <div class="field"><label for="bk_last">نام خانوادگی</label><input id="bk_last" maxlength="60"></div>
          <div class="field"><label for="bk_nid">کد ملی (اختیاری)</label><input id="bk_nid" class="num" inputmode="numeric" maxlength="10"></div>
          <div class="field"><label for="bk_phone">شماره تماس</label><input id="bk_phone" class="num" inputmode="tel" maxlength="11"></div>
          <div class="field" id="bk_dayf"><label for="bk_day">روز مراجعه</label><select id="bk_day"></select></div>
          <div class="field"><label for="bk_note">توضیح (اختیاری)</label><input id="bk_note" maxlength="300"></div>
        </div>
        <p class="err" id="bk_err"></p>
        <div class="row"><button class="btn primary" type="submit">ذخیره</button><button class="btn" type="button" id="bk_cancel">انصراف</button></div>
      </form>

      <p id="a_sum" class="hint" style="margin-block:8px"></p>
      <div class="tblwrap"><table id="bkTable"><thead><tr><th>روز</th><th>شماره نوبت</th><th>نام و نام خانوادگی</th><th>کد ملی</th><th>شماره تماس</th><th>کد پیگیری</th><th>وضعیت</th><th>توضیح</th><th class="noprint">عملیات</th></tr></thead><tbody id="a_rows"></tbody></table></div>
    </div>
  </section>

  <!-- روزها -->
  <section id="vDays" class="admin" hidden>
    <div class="card">
      <h2 style="margin-bottom:6px">مدیریت روزها</h2>
      <p class="hint">یک روز را انتخاب کنید. می‌توانید کل روز را ببندید (مثلاً تعطیلی) یا شماره‌های مشخصی را مسدود کنید.</p>
      <div class="bar"><select id="dy_sel" aria-label="روز"></select><span id="dy_state"></span></div>
      <div id="dy_closeBox" class="row" style="margin-bottom:12px"></div>
      <div id="dy_slots" class="chips"></div>
      <p class="hint" style="margin-top:10px">روی شمارهٔ آزاد بزنید تا مسدود شود؛ دوباره بزنید تا آزاد شود. شماره‌های رزروشده را از بخش «نوبت‌ها» لغو کنید.</p>
    </div>
  </section>

  <!-- تنظیمات -->
  <section id="vCfg" class="admin" hidden>
    <form id="cfgForm" class="card" novalidate hidden>
      <h2 style="margin-bottom:12px">تنظیمات سایت</h2>
      <div class="fields">
        <div class="field" style="grid-column:1/-1"><label for="c_title">نام مجموعه</label><input id="c_title" maxlength="50"></div>
        <div class="field"><label for="c_phone">تلفن هیات</label><input id="c_phone" dir="ltr" maxlength="30" placeholder="051-38430853"></div>
        <div class="field"><label for="c_site">آدرس سایت</label><input id="c_site" dir="ltr" maxlength="200" placeholder="https://www.lifesaving-khr.com/"></div>
        <div class="field" style="grid-column:1/-1"><label>روزهای کاری</label><div class="days7" id="c_days"></div></div>
        <div class="field"><label for="c_cap">ظرفیت هر روز (تعداد نوبت)</label><select id="c_cap"></select></div>
        <div class="field"><label for="c_hor">نوبت‌دهی تا چند روز آینده</label><select id="c_hor"></select></div>
      </div>
      <p class="err" id="c_err" style="margin-top:8px"></p>
      <button class="btn primary" type="submit" style="margin-top:6px">ذخیره تنظیمات</button>
    </form>

    <form id="ntForm" class="card form-stack" novalidate hidden>
      <h2>اطلاعیهٔ صفحهٔ اصلی</h2>
      <p class="hint">این متن بالای صفحهٔ رزرو به همهٔ مراجعه‌کنندگان نمایش داده می‌شود (مثلاً تعطیلی یا تغییر ساعت).</p>
      <div class="field"><textarea id="n_text" rows="3" maxlength="400" placeholder="متن اطلاعیه"></textarea></div>
      <label class="chk"><input type="checkbox" id="n_on"> نمایش اطلاعیه در سایت</label>
      <p class="err" id="n_err"></p>
      <div><button class="btn primary" type="submit">ذخیرهٔ اطلاعیه</button></div>
    </form>
  </section>

  <!-- کاربران -->
  <section id="vUsers" class="admin" hidden>
    <div class="bar"><b id="u_count"></b><span class="grow"></span>
      <button id="u_new" class="btn primary" type="button">+ کاربر جدید</button>
      <button id="u_bulkBtn" class="btn" type="button">افزودن گروهی</button></div>

    <form id="uForm" class="card form-stack" novalidate autocomplete="off" hidden>
      <h2 id="u_title">کاربر جدید</h2>
      <div class="fields">
        <div class="field"><label for="u_username">نام کاربری (انگلیسی)</label><input id="u_username" dir="ltr" maxlength="32" autocapitalize="none" spellcheck="false"></div>
        <div class="field"><label for="u_name">نام و نام خانوادگی</label><input id="u_name" maxlength="60"></div>
        <div class="field"><label for="u_pass" id="u_passL">رمز (حداقل ۸ نویسه)</label><input id="u_pass" type="text" dir="ltr" autocomplete="new-password" spellcheck="false"></div>
        <div class="field"><label for="u_role">نقش</label><select id="u_role"><option value="staff">کاربر عادی (با دسترسی‌های انتخابی)</option><option value="admin">مدیر (دسترسی کامل + مدیریت کاربران)</option></select></div>
      </div>
      <div id="u_permsBox" class="field"><label>دسترسی‌ها</label>
        <div class="row presets"><button type="button" class="btn sm" data-preset="viewer">فقط مشاهده</button><button type="button" class="btn sm" data-preset="operator">اپراتور</button><button type="button" class="btn sm" data-preset="all">همه</button><button type="button" class="btn sm" data-preset="none">هیچ</button></div>
        <div id="u_perms" class="permgrid"></div></div>
      <label class="chk"><input type="checkbox" id="u_active" checked> حساب فعال باشد</label>
      <p class="err" id="u_err"></p>
      <div class="row"><button class="btn primary" type="submit">ذخیره</button><button class="btn" type="button" id="u_cancel">انصراف</button></div>
    </form>

    <form id="ubForm" class="card form-stack" novalidate hidden>
      <h2>افزودن گروهی کاربران</h2>
      <p class="hint">هر خط یک کاربر: <b dir="ltr">username, نام کامل, رمز</b> — مثال: <span dir="ltr">ali.rezaei, علی رضایی, Pass1234x</span>. نقش و دسترسی‌ها همان است که پایین انتخاب می‌کنید.</p>
      <div class="field"><textarea id="ub_lines" rows="7" dir="ltr" spellcheck="false" placeholder="user1, نام کاربر ۱, رمز۱۲۳۴۵۶۷۸"></textarea></div>
      <div class="row presets"><span class="hint">دسترسی کاربران این گروه:</span><button type="button" class="btn sm" data-bpreset="viewer">فقط مشاهده</button><button type="button" class="btn sm" data-bpreset="operator">اپراتور</button></div>
      <div id="ub_perms" class="permgrid"></div>
      <p class="err" id="ub_err"></p>
      <div id="ub_res"></div>
      <div class="row"><button class="btn primary" type="submit">ساخت کاربران</button><button class="btn" type="button" id="ub_cancel">بستن</button></div>
    </form>

    <div class="tblwrap"><table><thead><tr><th>نام کاربری</th><th>نام</th><th>نقش</th><th>دسترسی‌ها</th><th>آخرین ورود</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody id="u_rows"></tbody></table></div>
  </section>

  <!-- گزارش فعالیت -->
  <section id="vLogs" class="admin" hidden>
    <div class="bar"><input id="l_q" class="grow" type="search" placeholder="جستجو در گزارش (نام کاربری، عملیات، توضیح)"></div>
    <div class="tblwrap"><table><thead><tr><th>زمان</th><th>کاربر</th><th>عملیات</th><th>توضیح</th><th>IP</th></tr></thead><tbody id="l_rows"></tbody></table></div>
  </section>

  <!-- حساب من -->
  <section id="vMe" class="admin" hidden>
    <form id="prForm" class="card form-stack" novalidate>
      <h2>مشخصات من</h2>
      <div class="fields">
        <div class="field"><label>نام کاربری</label><input value="<?= h($me['username']) ?>" dir="ltr" disabled></div>
        <div class="field"><label for="pr_name">نام و نام خانوادگی</label><input id="pr_name" maxlength="60" value="<?= h($me['name']) ?>"></div>
      </div>
      <p class="err" id="pr_err"></p>
      <div><button class="btn primary" type="submit">ذخیره</button></div>
    </form>
    <form id="pwForm" class="card form-stack" novalidate autocomplete="off">
      <h2>تغییر رمز</h2>
      <div class="fields">
        <div class="field"><label for="p_cur">رمز فعلی</label><input id="p_cur" type="password" autocomplete="current-password"></div>
        <div class="field"><label for="p_new">رمز جدید (حداقل ۸ نویسه)</label><input id="p_new" type="password" autocomplete="new-password"></div>
      </div>
      <p class="err" id="p_err"></p>
      <div><button class="btn primary" type="submit">تغییر رمز</button></div>
    </form>
  </section>

  <?= contact_footer($s) ?>
</div>
<div id="toast" class="toast" role="status" aria-live="polite" hidden></div>
<script src="../assets/common.js"></script>
<script src="admin.js"></script>
</body>
<?php endif; ?>
</html>
