/* "Услуги и екип" editor. Edits one JSON object; the server cleans it on save (PFB_Config::sanitize). */
(function () {
  var C = JSON.parse(JSON.stringify(window.PFB_TEAM || { services: [], staff: [], off: [] }));
  if (!C.extra) C.extra = [];
  var box = document.getElementById('pfb-team'), form = document.getElementById('pfb-team-form');
  if (!box) return;
  var DAYS = [['1', 'Пн'], ['2', 'Вт'], ['3', 'Ср'], ['4', 'Чт'], ['5', 'Пт'], ['6', 'Сб'], ['0', 'Нд']];
  var CLINIC = { '0': '10:00-19:00', '1': '08:00-20:00', '2': '08:00-20:00', '3': '08:00-20:00', '4': '08:00-20:00', '5': '08:00-20:00', '6': '09:00-19:00' };
  var dirty = false;

  function esc(v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function uid(p) { return p + Date.now().toString(36) + Math.random().toString(36).slice(2, 5); }
  function cats() { var o = {}; C.services.forEach(function (s) { if (s.c) o[s.c] = 1; }); return Object.keys(o); }
  function initials(n) { return n.split(/\s+/).map(function (w) { return w[0] || ''; }).join('').slice(0, 2); }
  function svcName(id) { var s = C.services.find(function (x) { return x.id === id; }); return s ? s.n : id; }

  function services() {
    return '<h2>Услуги</h2><p class="description">Цената тук е основната. Колега с друга цена я има в своята карта по-долу. Неактивна услуга не се показва на сайта.</p>' +
      '<datalist id="pfb-cats">' + cats().map(function (c) { return '<option value="' + esc(c) + '">'; }).join('') + '</datalist>' +
      '<table class="widefat pfb-svc"><thead><tr><th>Категория</th><th>Услуга</th><th>Мин.</th><th>Цена €</th><th>Активна</th><th></th></tr></thead><tbody>' +
      C.services.map(function (s, i) {
        return '<tr data-i="' + i + '"><td><input list="pfb-cats" data-f="c" value="' + esc(s.c) + '"></td>' +
          '<td><input class="wide" data-f="n" value="' + esc(s.n) + '"></td>' +
          '<td><input type="number" min="10" max="480" step="5" data-f="m" value="' + esc(s.m) + '"></td>' +
          '<td><input type="text" inputmode="decimal" data-f="p" value="' + esc(s.p) + '"></td>' +
          '<td><input type="checkbox" data-f="on"' + (s.on ? ' checked' : '') + '></td>' +
          '<td class="act"><button type="button" class="button-link" data-svc-up="' + i + '" aria-label="Нагоре">↑</button> <button type="button" class="button-link" data-svc-down="' + i + '" aria-label="Надолу">↓</button> <button type="button" class="button-link delete" data-svc-del="' + i + '">Изтрий</button></td></tr>';
      }).join('') + '</tbody></table><p><button type="button" class="button" data-add-svc>+ Добави услуга</button></p>';
  }

  function person(p, i) {
    var photo = p.img ? '<img src="' + esc(p.img) + '" alt="">' : '<span class="ini">' + esc(initials(p.n)) + '</span>';
    return '<div class="pfb-card' + (p.on ? '' : ' off') + '" data-p="' + i + '">' +
      '<div class="head"><div class="ph">' + photo + '<button type="button" class="button-link" data-photo="' + i + '">Снимка</button></div>' +
      '<div class="who"><label>Име<input class="wide" data-pf="n" value="' + esc(p.n) + '"></label><label>Кратко описание<input class="wide" data-pf="r" value="' + esc(p.r) + '"></label>' +
      '<label>ID на Google календара<input class="wide code" data-pf="cal" value="' + esc(p.cal) + '" placeholder="напр. име@gmail.com"></label></div>' +
      '<div class="flags"><label class="chk"><input type="checkbox" data-pf="on"' + (p.on ? ' checked' : '') + '> Записва се онлайн</label>' +
      '<label>Часове през<select data-pf="step">' + [15, 30, 60].map(function (v) { return '<option value="' + v + '"' + (+p.step === v ? ' selected' : '') + '>' + v + ' мин.</option>'; }).join('') + '</select></label>' +
      '<span class="act"><button type="button" class="button-link" data-p-up="' + i + '">↑</button> <button type="button" class="button-link" data-p-down="' + i + '">↓</button> <button type="button" class="button-link delete" data-p-del="' + i + '">Премахни</button></span></div></div>' +
      '<div class="cols"><div><h4>Работно време за онлайн записване</h4><p class="description">Напр. <code>08:00-20:00</code> или с почивка <code>08:00-13:00, 14:00-20:00</code>. Празно = не работи този ден.</p><table class="hours">' +
      DAYS.map(function (d) { return '<tr><th>' + d[1] + '</th><td><input data-h="' + d[0] + '" value="' + esc(p.hours[d[0]] || '') + '" placeholder="почивен ден"></td></tr>'; }).join('') +
      '</table><p><button type="button" class="button-link" data-h-clinic="' + i + '">Попълни работното време на центъра</button></p></div>' +
      '<div><h4>Услуги</h4><p class="description">Отметнете какво прави. „Цена“ попълнете само ако е различна от основната.</p><table class="does">' +
      C.services.map(function (s) {
        var has = Object.prototype.hasOwnProperty.call(p.s, s.id), own = has && p.s[s.id] != null ? p.s[s.id] : '';
        return '<tr' + (s.on ? '' : ' class="muted"') + '><td><label class="chk"><input type="checkbox" data-does="' + esc(s.id) + '"' + (has ? ' checked' : '') + '> ' + esc(s.n) + '</label></td>' +
          '<td><input type="text" inputmode="decimal" data-own="' + esc(s.id) + '" value="' + esc(own) + '" placeholder="' + esc(s.p) + '"' + (has ? '' : ' disabled') + ' aria-label="Цена при ' + esc(p.n) + '"> €</td></tr>';
      }).join('') + '</table></div></div></div>';
  }

  function off() {
    var opts = function (v) { return '<option value="all"' + (v === 'all' ? ' selected' : '') + '>Целият център</option>' + C.staff.map(function (p) { return '<option value="' + esc(p.id) + '"' + (v === p.id ? ' selected' : '') + '>' + esc(p.n) + '</option>'; }).join(''); };
    return '<h2 id="pfb-days">Почивни дни и отпуски</h2><p class="description">В тези дни не се предлагат часове. Отпуска може да се отбележи и както досега, със събитие в Google календара. Бележката е само за вас, докато не сложите отметка „На сайта“: тогава клиентите виждат известие с нея.</p>' +
      '<table class="widefat pfb-off"><thead><tr><th>От</th><th>До</th><th>За кого</th><th>Бележка</th><th>На сайта</th><th></th></tr></thead><tbody>' +
      (C.off.length ? C.off.map(function (o, i) {
        return '<tr data-o="' + i + '"><td><input type="date" data-of="from" value="' + esc(o.from) + '"></td><td><input type="date" data-of="to" value="' + esc(o.to) + '"></td>' +
          '<td><select data-of="who">' + opts(o.who) + '</select></td><td><input class="wide" data-of="note" value="' + esc(o.note) + '" placeholder="напр. Коледа"></td>' +
          '<td><label><input type="checkbox" data-of="live"' + (o.live ? ' checked' : '') + '> показвай</label></td>' +
          '<td><button type="button" class="button-link delete" data-o-del="' + i + '">Изтрий</button></td></tr>';
      }).join('') : '<tr><td colspan="6">Няма въведени почивни дни.</td></tr>') +
      '</tbody></table><p><button type="button" class="button" data-add-off>+ Добави почивни дни</button></p>';
  }

  function extra() {
    var opts = function (v) { return C.staff.map(function (p) { return '<option value="' + esc(p.id) + '"' + (v === p.id ? ' selected' : '') + '>' + esc(p.n) + '</option>'; }).join(''); };
    return '<h2>Допълнителни работни дни</h2><p class="description">Колега работи в ден, който по график е почивен (например освободен кабинет). В този ден се предлагат часове само в часовете, написани тук, дори ако денят е почивен или в отпуска. Става и за различни часове в обикновен работен ден. Хората от списъка за изчакване получават известие сами. С отметка „На сайта“ денят се отбелязва във формата заедно с бележката.</p>' +
      '<table class="widefat pfb-off"><thead><tr><th>Дата</th><th>Колега</th><th>Часове</th><th>Бележка</th><th>На сайта</th><th></th></tr></thead><tbody>' +
      (C.extra.length ? C.extra.map(function (x, i) {
        return '<tr data-x="' + i + '"><td><input type="date" data-xf="date" value="' + esc(x.date) + '"></td><td><select data-xf="who">' + opts(x.who) + '</select></td>' +
          '<td><input data-xf="hours" value="' + esc(x.hours) + '" placeholder="напр. 10:00-14:00" size="18"></td><td><input class="wide" data-xf="note" value="' + esc(x.note) + '" placeholder="напр. освободен кабинет"></td>' +
          '<td><label><input type="checkbox" data-xf="live"' + (x.live ? ' checked' : '') + '> показвай</label></td>' +
          '<td><button type="button" class="button-link delete" data-x-del="' + i + '">Изтрий</button></td></tr>';
      }).join('') : '<tr><td colspan="6">Няма допълнителни работни дни.</td></tr>') +
      '</tbody></table><p><button type="button" class="button" data-add-x>+ Добави работен ден</button></p>';
  }

  function render() {
    // "Почивни и работни дни" shows only these two tables; the rest of the settings are saved unchanged.
    if (window.PFB_JUMP) { box.innerHTML = off() + extra(); return; }
    box.innerHTML = services() + '<h2>Екип</h2><p class="description">Само колегите с отметка „Записва се онлайн“ и с въведен календар се показват на сайта. Календарът трябва да е споделен с адреса от „Настройки“.</p>' +
      C.staff.map(person).join('') + '<p><button type="button" class="button" data-add-p>+ Добави колега</button></p>' + off() + extra();
  }

  function move(arr, i, d) { var j = i + d; if (j < 0 || j >= arr.length) return; var t = arr[i]; arr[i] = arr[j]; arr[j] = t; }

  box.addEventListener('input', function (e) {
    var t = e.target, tr, card; dirty = true;
    if ((tr = t.closest('tr[data-i]')) && t.dataset.f) { var s = C.services[+tr.dataset.i]; s[t.dataset.f] = t.type === 'checkbox' ? t.checked : t.value; return; }
    if ((tr = t.closest('tr[data-o]')) && t.dataset.of) { C.off[+tr.dataset.o][t.dataset.of] = t.type === 'checkbox' ? t.checked : t.value; return; }
    if ((tr = t.closest('tr[data-x]')) && t.dataset.xf) { C.extra[+tr.dataset.x][t.dataset.xf] = t.type === 'checkbox' ? t.checked : t.value; return; }
    if (!(card = t.closest('[data-p]'))) return;
    var p = C.staff[+card.dataset.p];
    if (t.dataset.pf) { p[t.dataset.pf] = t.type === 'checkbox' ? t.checked : t.dataset.pf === 'step' ? +t.value : t.value; if (t.dataset.pf === 'on') card.classList.toggle('off', !t.checked); }
    else if (t.dataset.h) p.hours[t.dataset.h] = t.value;
    else if (t.dataset.does) { var own = card.querySelector('[data-own="' + t.dataset.does + '"]'); if (t.checked) { p.s[t.dataset.does] = own.value === '' ? null : own.value; own.disabled = false; } else { delete p.s[t.dataset.does]; own.disabled = true; } }
    else if (t.dataset.own) { if (Object.prototype.hasOwnProperty.call(p.s, t.dataset.own)) p.s[t.dataset.own] = t.value === '' ? null : t.value; }
  });
  // Names, categories and base prices appear in other places on the page: redraw once the field is left.
  box.addEventListener('change', function (e) { if (e.target.matches('[data-f="c"],[data-f="n"],[data-f="p"],[data-f="on"],[data-pf="n"]')) render(); });

  box.addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return; var d = b.dataset; dirty = true;
    if ('addSvc' in d) C.services.push({ id: uid('s'), c: (C.services[C.services.length - 1] || {}).c || '', n: 'Нова услуга', m: 60, p: 40, on: true });
    else if (d.svcUp) move(C.services, +d.svcUp, -1);
    else if (d.svcDown) move(C.services, +d.svcDown, 1);
    else if (d.svcDel) { var s = C.services[+d.svcDel]; if (!confirm('Да изтрия ли „' + s.n + '“? Ако искате само да я скриете, махнете отметката „Активна“.')) return; C.services.splice(+d.svcDel, 1); C.staff.forEach(function (p) { delete p.s[s.id]; }); }
    else if ('addP' in d) C.staff.push({ id: uid('p'), n: 'Нов колега', r: '', on: false, cal: '', img: '', step: 30, hours: JSON.parse(JSON.stringify(CLINIC)), s: {} });
    else if (d.pUp) move(C.staff, +d.pUp, -1);
    else if (d.pDown) move(C.staff, +d.pDown, 1);
    else if (d.pDel) { var p = C.staff[+d.pDel]; if (!confirm('Да премахна ли ' + p.n + '? Ако е временно, по-добре махнете отметката „Записва се онлайн“.')) return; C.staff.splice(+d.pDel, 1); C.off = C.off.filter(function (o) { return o.who !== p.id; }); C.extra = C.extra.filter(function (x) { return x.who !== p.id; }); }
    else if (d.hClinic) C.staff[+d.hClinic].hours = JSON.parse(JSON.stringify(CLINIC));
    else if ('addOff' in d) { var t = new Date(); t.setDate(t.getDate() + 1); var y = t.getFullYear() + '-' + String(t.getMonth() + 1).padStart(2, '0') + '-' + String(t.getDate()).padStart(2, '0'); C.off.push({ from: y, to: y, who: 'all', note: '' }); }
    else if (d.oDel) C.off.splice(+d.oDel, 1);
    else if ('addX' in d) { var t2 = new Date(); t2.setDate(t2.getDate() + 1); var y2 = t2.getFullYear() + '-' + String(t2.getMonth() + 1).padStart(2, '0') + '-' + String(t2.getDate()).padStart(2, '0'); C.extra.push({ date: y2, who: (C.staff.filter(function (p) { return p.on; })[0] || C.staff[0] || {}).id || '', hours: '', note: '' }); }
    else if (d.xDel) C.extra.splice(+d.xDel, 1);
    else if (d.photo) { pick(+d.photo); return; }
    else return;
    render();
  });

  function pick(i) {
    if (!window.wp || !wp.media) { var u = prompt('Адрес на снимката (https://…)', C.staff[i].img || ''); if (u !== null) { C.staff[i].img = u.trim(); render(); } return; }
    var f = wp.media({ title: 'Снимка на ' + C.staff[i].n, button: { text: 'Избери' }, library: { type: 'image' }, multiple: false });
    f.on('select', function () { var a = f.state().get('selection').first().toJSON(); C.staff[i].img = (a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url); dirty = true; render(); });
    f.open();
  }

  // Hours like "10:00-14:00", "10-14" or "10 до 14" (the server reads the same forms).
  var HOURS = /(\d{1,2})(?:[:.](\d{2}))?\s*(?:ч\.?)?\s*(?:[-–—]|до)\s*(\d{1,2})(?:[:.](\d{2}))?/;
  form.addEventListener('submit', function (e) {
    // Never drop a half-filled row in silence: say which field is missing.
    var bad = null;
    [].forEach.call(box.querySelectorAll('.pfb-bad'), function (x) { x.classList.remove('pfb-bad'); });
    C.extra.forEach(function (x, i) {
      if (bad) return;
      var row = box.querySelector('tr[data-x="' + i + '"]'), f = !x.date ? 'date' : !x.who ? 'who' : !HOURS.test(x.hours || '') ? 'hours' : '';
      if (f) bad = { el: row.querySelector('[data-xf="' + f + '"]'), msg: f === 'hours' ? 'Напишете часовете за допълнителния работен ден, напр. 10:00-14:00.' : 'Изберете дата и колега за допълнителния работен ден.' };
    });
    if (bad) { e.preventDefault(); bad.el.classList.add('pfb-bad'); bad.el.focus(); alert(bad.msg); return; }
    dirty = false; document.getElementById('pfb-config').value = JSON.stringify(C);
  });
  window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
  render();
  // Opened from "Почивни и работни дни": go straight to that part of the page.
})();
