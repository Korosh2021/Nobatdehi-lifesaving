(function () {
  var $ = C.$, h = C.h, toFa = C.toFa, toEn = C.toEn;
  var app = $('#app');
  var csrf = app.dataset.csrf;
  var PERMS = JSON.parse(app.dataset.perms || '[]');
  var WD = [[6, 'شنبه'], [0, 'یکشنبه'], [1, 'دوشنبه'], [2, 'سه‌شنبه'], [3, 'چهارشنبه'], [4, 'پنجشنبه'], [5, 'جمعه']];
  var PRESETS = {
    viewer: ['bookings.view'],
    operator: ['bookings.view', 'bookings.manage', 'bookings.export', 'days.manage'],
    all: ['bookings.view', 'bookings.manage', 'bookings.export', 'days.manage', 'settings.edit', 'announce.edit', 'logs.view'],
    none: []
  };
  var ACTIONS = {
    login: 'ورود', 'booking.add': 'ثبت دستی نوبت', 'booking.edit': 'ویرایش نوبت', 'booking.cancel': 'لغو نوبت', 'booking.done': 'انجام شد', 'booking.undone': 'بازگردانی وضعیت',
    'slot.block': 'مسدود کردن شماره', 'slot.unblock': 'آزاد کردن شماره', 'day.close': 'بستن روز', 'day.open': 'بازکردن روز',
    'settings.save': 'تغییر تنظیمات', 'notice.save': 'ویرایش اطلاعیه', 'password.change': 'تغییر رمز', 'user.create': 'ساخت کاربر', 'user.update': 'ویرایش کاربر',
    'user.bulk': 'ساخت گروهی کاربران', 'user.delete': 'حذف کاربر', 'export.csv': 'دانلود CSV'
  };
  function can(p) { return PERMS.indexOf(p) > -1; }

  var TABS = [
    { id: 'dash', label: 'داشبورد', show: can('bookings.view') },
    { id: 'bookings', label: 'نوبت‌ها', show: can('bookings.view') },
    { id: 'days', label: 'روزها', show: can('days.manage') },
    { id: 'cfg', label: 'تنظیمات', show: can('settings.edit') || can('announce.edit') },
    { id: 'users', label: 'کاربران', show: can('users.manage') },
    { id: 'logs', label: 'گزارش فعالیت', show: can('logs.view') },
    { id: 'me', label: 'حساب من', show: true }
  ].filter(function (t) { return t.show; });
  var loaded = {};

  function get(a, extra) { return C.api('api.php?a=' + a + (extra || '')); }
  function post(a, body) { return C.api('api.php?a=' + a, body, csrf); }
  function onErr(e) {
    if (e.status === 401 || e.status === 419) { C.toast('نشست شما تمام شده است. دوباره وارد شوید.'); setTimeout(function () { location.reload(); }, 1500); return; }
    C.toast(e.message || 'انجام نشد.');
  }
  function dayLabel(d) { return C.wk.format(C.fromKey(d)) + ' ' + C.short.format(C.fromKey(d)); }
  function when(ts) {
    if (!ts) return '—';
    var d = new Date(ts * 1000);
    return C.short.format(d) + ' ' + toFa(C.pad(d.getHours()) + ':' + C.pad(d.getMinutes()));
  }
  function empty(cols, msg) { return h('tr', null, h('td', { colspan: String(cols), style: 'text-align:center;color:var(--muted);padding:22px' }, msg)); }

  /* ================= tabs ================= */
  function showTab(id) {
    TABS.forEach(function (t) {
      $('#v' + t.id.charAt(0).toUpperCase() + t.id.slice(1)).hidden = t.id !== id;
      $('#tab_' + t.id).setAttribute('aria-selected', String(t.id === id));
    });
    try { sessionStorage.setItem('adminTab', id); } catch (e) { /* ignore */ }
    ({ dash: loadDash, bookings: loadBookings, days: function () { return loadDay(daySel); }, cfg: loadCfg, users: loadUsers, logs: loadLogs, me: function () {} })[id]();
  }
  var nav = $('#tabs');
  TABS.forEach(function (t) {
    nav.insertBefore(h('button', { id: 'tab_' + t.id, role: 'tab', 'aria-selected': 'false', type: 'button', onclick: function () { showTab(t.id); } }, t.label), nav.querySelector('.logout'));
  });

  /* ================= dashboard ================= */
  function stat(label, val, cls) {
    return h('div', { class: 'stat ' + (cls || '') }, h('b', null, toFa(val)), h('span', null, label));
  }
  function loadDash() {
    return get('dash').then(function (j) {
      var c = j.cards, box = $('#d_cards'); box.replaceChildren();
      box.append(stat('نوبت امروز در انتظار', c.today_wait, 'hot'), stat('انجام‌شدهٔ امروز', c.today_done, 'ok'), stat('نوبت از امروز به بعد', c.upcoming), stat('کل نوبت‌ها', c.all), stat('ثبت آنلاین', c.web));
      if (j.users != null) box.append(stat('کاربران پنل (از ' + toFa(j.max_users) + ')', j.users));
      var bars = $('#d_days'); bars.replaceChildren();
      if (!j.days.length) bars.append(h('p', { class: 'hint' }, 'روز کاری‌ای تعریف نشده است.'));
      j.days.forEach(function (x) {
        var pct = Math.min(100, Math.round(x.booked * 100 / Math.max(1, x.cap)));
        bars.append(h('div', { class: 'brow' },
          h('span', { class: 'bl' }, dayLabel(x.d)),
          h('span', { class: 'bt' }, h('i', { class: pct >= 100 ? 'full' : '', style: 'width:' + (x.closed ? 0 : pct) + '%' })),
          h('span', { class: 'bn' }, x.closed ? 'بسته' + (x.reason ? ' · ' + x.reason : '') : toFa(x.booked) + ' از ' + toFa(x.cap))));
      });
      var rc = $('#d_recent'); rc.replaceChildren();
      if (!j.recent.length) rc.append(h('p', { class: 'hint' }, 'هنوز نوبتی ثبت نشده است.'));
      j.recent.forEach(function (r) {
        rc.append(h('div', { class: 'rrow' }, h('b', null, r.first + ' ' + r.last),
          h('span', { class: 'hint' }, dayLabel(r.d) + ' · شمارهٔ ' + toFa(parseInt(r.t, 10)) + (r.source === 'admin' ? ' · ثبت دستی' : ''))));
      });
    }).catch(onErr);
  }

  /* ================= bookings ================= */
  var bookings = [], today = '', stats = null, scope = 'upcoming', statusF = '', q = '', cDays = [], editing = 0;

  function loadBookings() {
    return get('list').then(function (j) { bookings = j.bookings; today = j.today; stats = j.stats; cDays = j.days; renderBookings(); }).catch(onErr);
  }
  function renderBookings() {
    var qq = toEn(q).trim().toLowerCase();
    var rows = bookings.filter(function (b) {
      if (scope === 'upcoming' && b.d < today) return false;
      if (scope === 'today' && b.d !== today) return false;
      if (statusF && b.status !== statusF) return false;
      if (!qq) return true;
      return (b.first + ' ' + b.last + ' ' + b.nid + ' ' + b.phone + ' ' + b.code + ' ' + b.note).toLowerCase().indexOf(qq) > -1;
    });
    if (stats) $('#a_sum').textContent = toFa(stats.today) + ' نوبت امروز در انتظار · ' + toFa(stats.upcoming) + ' نوبت از امروز به بعد · ' + toFa(stats.all) + ' نوبت در کل · ' + toFa(rows.length) + ' ردیف نمایش داده می‌شود';
    var tb = $('#a_rows'); tb.replaceChildren();
    var manage = can('bookings.manage');
    if (!rows.length) { tb.append(empty(9, bookings.length ? 'نتیجه‌ای پیدا نشد.' : 'هنوز نوبتی ثبت نشده است.')); return; }
    rows.forEach(function (b) {
      var done = b.status === 'done';
      tb.append(h('tr', null,
        h('td', null, dayLabel(b.d)),
        h('td', null, toFa(String(parseInt(b.t, 10)))),
        h('td', null, b.first + ' ' + b.last, b.source === 'admin' ? h('span', { class: 'chip', style: 'margin-inline-start:6px' }, 'دستی') : null),
        h('td', { class: 'num' }, b.nid ? toFa(b.nid) : '—'),
        h('td', { class: 'num' }, toFa(b.phone)),
        h('td', { class: 'num' }, toFa(b.code)),
        h('td', null, h('span', { class: 'chip ' + (done ? 'ok' : 'info') }, done ? 'انجام شد' : 'در انتظار')),
        h('td', { style: 'white-space:normal;min-width:120px' }, b.note || ''),
        h('td', { class: 'acts noprint' }, manage ? [
          h('button', { class: 'btn sm', type: 'button', onclick: function () { post('status', { id: b.id, status: done ? 'active' : 'done' }).then(loadBookings).catch(onErr); } }, done ? 'بازگردانی' : 'انجام شد'),
          h('button', { class: 'btn sm', type: 'button', onclick: function () { openBk(b); } }, 'ویرایش'),
          C.confirmBtn('لغو', function () { return post('cancel', { id: b.id }).then(function () { C.toast('نوبت لغو شد.'); return loadBookings(); }); })
        ] : null)));
    });
  }
  function openBk(b) {
    editing = b ? b.id : 0;
    $('#bk_title').textContent = b ? 'ویرایش نوبت' : 'ثبت نوبت دستی';
    $('#bk_dayf').hidden = !!b;
    ['first', 'last', 'nid', 'phone', 'note'].forEach(function (k) { $('#bk_' + k).value = b ? (k === 'nid' || k === 'phone' ? toFa(b[k]) : b[k]) : ''; });
    $('#bk_err').textContent = '';
    var sel = $('#bk_day'); sel.replaceChildren();
    cDays.forEach(function (d) { sel.append(h('option', { value: d }, dayLabel(d))); });
    $('#bkForm').hidden = false; $('#bk_first').focus();
  }
  $('#a_add').hidden = !can('bookings.manage');
  $('#a_csv').hidden = !can('bookings.export');
  $('#a_add').addEventListener('click', function () { openBk(null); });
  $('#bk_cancel').addEventListener('click', function () { $('#bkForm').hidden = true; });
  ['bk_nid', 'bk_phone'].forEach(function (id) { $('#' + id).addEventListener('input', function () { this.value = toFa(toEn(this.value).replace(/\D/g, '')); }); });
  $('#bkForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var body = { first: $('#bk_first').value, last: $('#bk_last').value, nid: toEn($('#bk_nid').value), phone: toEn($('#bk_phone').value), note: $('#bk_note').value };
    $('#bk_err').textContent = '';
    var p;
    if (editing) { body.id = editing; p = post('booking_edit', body); } else { body.d = $('#bk_day').value; p = post('booking_add', body); }
    p.then(function (j) {
      $('#bkForm').hidden = true;
      C.toast(editing ? 'نوبت ویرایش شد.' : 'نوبت ثبت شد. شمارهٔ ' + toFa(j.n) + ' · کد پیگیری ' + toFa(j.code));
      return loadBookings();
    }).catch(function (err) { $('#bk_err').textContent = err.message; });
  });
  $('#a_scope').addEventListener('change', function () { scope = this.value; renderBookings(); });
  $('#a_status').addEventListener('change', function () { statusF = this.value; renderBookings(); });
  $('#a_q').addEventListener('input', function () { q = this.value; renderBookings(); });
  $('#a_print').addEventListener('click', function () { window.print(); });

  /* ================= days ================= */
  var daySel = '', dayData = null;
  function loadDay(d) {
    return get('day', d ? '&d=' + encodeURIComponent(d) : '').then(function (j) {
      dayData = j; daySel = j.d;
      var sel = $('#dy_sel'); sel.replaceChildren();
      j.days.forEach(function (x) { sel.append(h('option', { value: x, selected: x === j.d }, dayLabel(x) + (j.closed[x] !== undefined ? ' (بسته)' : ''))); });
      renderDay();
    }).catch(onErr);
  }
  function renderDay() {
    var j = dayData, box = $('#dy_slots'), cb = $('#dy_closeBox'), st = $('#dy_state');
    box.replaceChildren(); cb.replaceChildren(); st.textContent = '';
    if (!j.d) { box.append(h('div', { class: 'empty' }, 'روز کاری‌ای تعریف نشده است.')); return; }
    var closed = j.closed[j.d] !== undefined;
    st.append(h('span', { class: 'chip ' + (closed ? 'bad' : 'ok') }, closed ? 'این روز بسته است' + (j.closed[j.d] ? ' — ' + j.closed[j.d] : '') : 'روز باز است'));
    if (closed) {
      cb.append(h('button', { class: 'btn', type: 'button', onclick: function () { post('close_day', { d: j.d, on: false }).then(function () { C.toast('روز باز شد.'); return loadDay(j.d); }).catch(onErr); } }, 'بازکردن این روز'));
    } else {
      var reason = h('input', { id: 'dy_reason', placeholder: 'دلیل بستن (اختیاری، مثلاً تعطیلی رسمی)', maxlength: '100', class: 'grow' });
      cb.append(reason, h('button', { class: 'btn danger', type: 'button', onclick: function () {
        post('close_day', { d: j.d, on: true, reason: reason.value }).then(function (r) {
          C.toast(r.booked ? 'روز بسته شد. توجه: ' + toFa(r.booked) + ' نوبت از قبل ثبت شده است.' : 'روز بسته شد.'); return loadDay(j.d);
        }).catch(onErr);
      } }, 'بستن کل روز'));
    }
    j.slots.forEach(function (s) {
      var n = toFa(parseInt(s.t, 10));
      var el = h('button', { type: 'button', class: 'slotc ' + s.state, disabled: s.state === 'booked' },
        h('b', null, n), h('small', null, s.state === 'booked' ? s.name : (s.state === 'blocked' ? 'مسدود' : 'آزاد')));
      if (s.state !== 'booked') el.addEventListener('click', function () {
        post('block', { d: j.d, t: s.t, on: s.state === 'free' }).then(function () { return loadDay(j.d); }).catch(onErr);
      });
      box.append(el);
    });
  }
  $('#dy_sel').addEventListener('change', function () { loadDay(this.value); });

  /* ================= settings ================= */
  function loadCfg() {
    return get('cfg').then(function (j) {
      var s = j.settings;
      $('#cfgForm').hidden = !can('settings.edit');
      $('#ntForm').hidden = !can('announce.edit');
      $('#c_title').value = s.title; $('#c_phone').value = s.phone || ''; $('#c_site').value = s.website || '';
      $('#c_cap').value = String(s.capacity); $('#c_hor').value = String(s.horizon);
      WD.forEach(function (w) { $('#c_d' + w[0]).checked = s.days.map(Number).indexOf(w[0]) > -1; });
      $('#n_text').value = s.notice || ''; $('#n_on').checked = !!s.notice_on;
    }).catch(onErr);
  }
  [1, 2, 3, 5, 8, 10, 15, 20, 25, 30, 40, 50, 75, 100, 150, 200].forEach(function (n) { $('#c_cap').append(h('option', { value: n }, toFa(n) + ' نوبت')); });
  [7, 14, 21, 30, 60, 90].forEach(function (n) { $('#c_hor').append(h('option', { value: n }, toFa(n) + ' روز')); });
  WD.forEach(function (w) { $('#c_days').append(h('label', null, h('input', { type: 'checkbox', id: 'c_d' + w[0] }), w[1])); });
  $('#cfgForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var days = WD.map(function (w) { return w[0]; }).filter(function (d) { return $('#c_d' + d).checked; });
    $('#c_err').textContent = '';
    post('cfg', { title: $('#c_title').value, days: days, capacity: +$('#c_cap').value, horizon: +$('#c_hor').value, phone: toEn($('#c_phone').value), website: $('#c_site').value })
      .then(function () { C.toast('تنظیمات ذخیره شد.'); }).catch(function (err) { $('#c_err').textContent = err.message; });
  });
  $('#ntForm').addEventListener('submit', function (e) {
    e.preventDefault(); $('#n_err').textContent = '';
    post('notice', { text: $('#n_text').value, on: $('#n_on').checked })
      .then(function (r) { $('#n_on').checked = r.on; C.toast(r.on ? 'اطلاعیه در سایت نمایش داده می‌شود.' : 'اطلاعیه غیرفعال است.'); })
      .catch(function (err) { $('#n_err').textContent = err.message; });
  });

  /* ================= users ================= */
  var usersData = null, permDefs = {}, editUser = 0;
  function permBoxes(box, prefix) {
    box.replaceChildren();
    Object.keys(permDefs).forEach(function (k) {
      box.append(h('label', { class: 'chk' }, h('input', { type: 'checkbox', 'data-perm': k, id: prefix + k }), permDefs[k]));
    });
  }
  function setPerms(box, list) { Array.prototype.forEach.call(box.querySelectorAll('input'), function (i) { i.checked = list.indexOf(i.dataset.perm) > -1; }); }
  function getPerms(box) { return Array.prototype.filter.call(box.querySelectorAll('input'), function (i) { return i.checked; }).map(function (i) { return i.dataset.perm; }); }

  function loadUsers() {
    return get('users').then(function (j) {
      usersData = j; permDefs = j.perm_defs;
      if (!$('#u_perms').children.length) { permBoxes($('#u_perms'), 'up_'); permBoxes($('#ub_perms'), 'ubp_'); setPerms($('#ub_perms'), PRESETS.operator); }
      $('#u_count').textContent = toFa(j.count) + ' کاربر از حداکثر ' + toFa(j.max);
      $('#u_new').disabled = $('#u_bulkBtn').disabled = j.count >= j.max;
      var tb = $('#u_rows'); tb.replaceChildren();
      j.users.forEach(function (u) {
        var self = u.id === j.me;
        var perms = u.role === 'admin' ? 'دسترسی کامل' : (u.perms.length ? u.perms.map(function (p) { return permDefs[p]; }).join('، ') : 'بدون دسترسی');
        tb.append(h('tr', null,
          h('td', { class: 'num' }, u.username), h('td', null, u.name),
          h('td', null, h('span', { class: 'chip ' + (u.role === 'admin' ? 'info' : '') }, u.role === 'admin' ? 'مدیر' : 'کاربر')),
          h('td', { style: 'white-space:normal;min-width:220px;font-size:12.5px' }, perms),
          h('td', null, when(u.last_login)),
          h('td', null, h('span', { class: 'chip ' + (u.active ? 'ok' : 'bad') }, u.active ? 'فعال' : 'غیرفعال')),
          h('td', { class: 'acts' },
            h('button', { class: 'btn sm', type: 'button', onclick: function () { openUser(u); } }, 'ویرایش / دسترسی'),
            self ? null : C.confirmBtn('حذف', function () { return post('user_delete', { id: u.id }).then(function () { C.toast('کاربر حذف شد.'); return loadUsers(); }); }))));
      });
    }).catch(onErr);
  }
  function openUser(u) {
    editUser = u ? u.id : 0;
    $('#ubForm').hidden = true;
    $('#u_title').textContent = u ? 'ویرایش کاربر «' + u.username + '»' : 'کاربر جدید';
    $('#u_username').value = u ? u.username : ''; $('#u_username').disabled = !!u;
    $('#u_name').value = u ? u.name : ''; $('#u_pass').value = '';
    $('#u_passL').textContent = u ? 'رمز جدید (اگر نمی‌خواهید تغییر کند خالی بگذارید)' : 'رمز (حداقل ۸ نویسه)';
    $('#u_role').value = u ? u.role : 'staff';
    $('#u_active').checked = u ? !!u.active : true;
    var self = u && u.id === usersData.me;
    $('#u_role').disabled = $('#u_active').disabled = !!self;
    setPerms($('#u_perms'), u ? u.perms : PRESETS.operator);
    togglePerms();
    $('#u_err').textContent = ''; $('#uForm').hidden = false; (u ? $('#u_name') : $('#u_username')).focus();
  }
  function togglePerms() { $('#u_permsBox').hidden = $('#u_role').value === 'admin'; }
  $('#u_role').addEventListener('change', togglePerms);
  $('#u_new').addEventListener('click', function () { openUser(null); });
  $('#u_cancel').addEventListener('click', function () { $('#uForm').hidden = true; });
  Array.prototype.forEach.call(document.querySelectorAll('[data-preset]'), function (b) { b.addEventListener('click', function () { setPerms($('#u_perms'), PRESETS[b.dataset.preset]); }); });
  Array.prototype.forEach.call(document.querySelectorAll('[data-bpreset]'), function (b) { b.addEventListener('click', function () { setPerms($('#ub_perms'), PRESETS[b.dataset.bpreset]); }); });
  $('#uForm').addEventListener('submit', function (e) {
    e.preventDefault(); $('#u_err').textContent = '';
    post('user_save', { id: editUser, username: $('#u_username').value, name: $('#u_name').value, password: $('#u_pass').value, role: $('#u_role').value, perms: getPerms($('#u_perms')), active: $('#u_active').checked })
      .then(function () { $('#uForm').hidden = true; C.toast('ذخیره شد.'); return loadUsers(); })
      .catch(function (err) { $('#u_err').textContent = err.message; });
  });
  $('#u_bulkBtn').addEventListener('click', function () { $('#uForm').hidden = true; $('#ub_res').replaceChildren(); $('#ubForm').hidden = false; $('#ub_lines').focus(); });
  $('#ub_cancel').addEventListener('click', function () { $('#ubForm').hidden = true; });
  $('#ubForm').addEventListener('submit', function (e) {
    e.preventDefault(); $('#ub_err').textContent = '';
    post('user_bulk', { lines: $('#ub_lines').value, role: 'staff', perms: getPerms($('#ub_perms')) }).then(function (r) {
      var res = $('#ub_res'); res.replaceChildren();
      res.append(h('p', { class: r.created ? 'ok-t' : 'err' }, toFa(r.created) + ' کاربر ساخته شد.'));
      if (r.errors.length) res.append(h('ul', { class: 'err' }, r.errors.map(function (x) { return h('li', null, x); })));
      if (r.created && !r.errors.length) $('#ub_lines').value = '';
      return loadUsers();
    }).catch(function (err) { $('#ub_err').textContent = err.message; });
  });

  /* ================= logs ================= */
  var logs = [];
  function loadLogs() {
    return get('logs').then(function (j) { logs = j.logs; renderLogs(); }).catch(onErr);
  }
  function renderLogs() {
    var qq = $('#l_q').value.trim().toLowerCase(), tb = $('#l_rows'); tb.replaceChildren();
    var rows = logs.filter(function (l) { return !qq || (l.uname + ' ' + (ACTIONS[l.action] || l.action) + ' ' + l.detail).toLowerCase().indexOf(qq) > -1; });
    if (!rows.length) { tb.append(empty(5, 'موردی یافت نشد.')); return; }
    rows.forEach(function (l) {
      tb.append(h('tr', null, h('td', null, when(l.at)), h('td', { class: 'num' }, l.uname || '—'), h('td', null, ACTIONS[l.action] || l.action),
        h('td', { style: 'white-space:normal' }, l.detail), h('td', { class: 'num' }, l.ip)));
    });
  }
  $('#l_q').addEventListener('input', renderLogs);

  /* ================= my account ================= */
  $('#prForm').addEventListener('submit', function (e) {
    e.preventDefault(); $('#pr_err').textContent = '';
    post('profile', { name: $('#pr_name').value }).then(function () { C.toast('ذخیره شد.'); }).catch(function (err) { $('#pr_err').textContent = err.message; });
  });
  $('#pwForm').addEventListener('submit', function (e) {
    e.preventDefault(); $('#p_err').textContent = '';
    post('password', { current: $('#p_cur').value, new: $('#p_new').value })
      .then(function () { $('#p_cur').value = ''; $('#p_new').value = ''; C.toast('رمز تغییر کرد.'); })
      .catch(function (err) { $('#p_err').textContent = err.message; });
  });

  /* start */
  var start = TABS[0].id;
  try { var saved = sessionStorage.getItem('adminTab'); if (saved && TABS.some(function (t) { return t.id === saved; })) start = saved; } catch (e) { /* ignore */ }
  showTab(start);
})();
