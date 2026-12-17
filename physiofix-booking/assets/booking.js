/* PhysioFix online booking. Renders into a shadow root so the theme cannot change its look. */
(function () {
  var C = window.PFB, host = document.getElementById('pfb-root');
  if (!C || !host) return;

  var root = host.attachShadow({ mode: 'open' });
  host.style.outline = 'none'; // some themes outline the focused element, and the form counts as one
  /* Hidden until the styles arrive, so the bare markup (icons, text) never flashes on a slow load.
     booking.css sets :host back to visible itself; the timer is a fallback if it never loads. */
  root.innerHTML = '<style id="pfb-hide">:host{visibility:hidden}</style><link rel="stylesheet" href="' + C.css + '"><div class="wrap"><section class="panel" id="main" aria-live="polite"></section><aside class="panel sum" id="sum"></aside></div><div class="mbar" id="mbar"></div>';
  var $ = function (id) { return root.getElementById(id); };
  setTimeout(function () { var h = $('pfb-hide'); if (h) h.remove(); }, 4000);

  var ALL = [];
  C.services.forEach(function (g) { g.items.forEach(function (x) { x.c = g.c; ALL.push(x); }); });
  var DN = ['Нд', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб'];
  var MF = ['януари', 'февруари', 'март', 'април', 'май', 'юни', 'юли', 'август', 'септември', 'октомври', 'ноември', 'декември'];
  var DF = ['неделя', 'понеделник', 'вторник', 'сряда', 'четвъртък', 'петък', 'събота'];
  var MN = ['яну', 'фев', 'мар', 'апр', 'май', 'юни', 'юли', 'авг', 'сеп', 'окт', 'ное', 'дек'];
  var tel = 'tel:+359' + C.phone.replace(/\D/g, '').slice(1);
  var S = { move: '', pop: null, browse: 0, wait: false, waitDone: false, wUntil: '', wParts: [], step: 1, svc: null, staff: null, date: null, time: null, name: '', phone: '', email: '', note: '', area: '', pkg: false, agree: false, news: false, done: null, data: null, loading: false, error: '', busy: false, errors: {} };

  function api(path, q) { var u = C.api + path; return q ? u + (u.indexOf('?') > -1 ? '&' : '?') + q : u; }
  function esc(v) { return String(v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function svc() { return ALL.find(function (x) { return x.id === S.svc; }); }
  /* people who do the service; with a pain area chosen, only those who work with it (none ticked = everything) */
  function staffFor(id) {
    var s = ALL.find(function (x) { return x.id === id; }), a = s && s.zq ? S.area : '';
    return C.staff.filter(function (p) { return Object.prototype.hasOwnProperty.call(p.s, id) && (!a || !p.z || !p.z.length || p.z.indexOf(a) > -1); });
  }
  function asksArea() { var s = svc(); return !!(s && s.zq && C.areas && C.areas.length); }
  function person(id) { return id === 'any' ? { id: 'any', n: 'Всеки свободен' } : C.staff.find(function (p) { return p.id === id; }); }
  /* price of a service at a person: their own if set, else the service's */
  /* for "anyone free", the person who gets the time (the server says who) */
  function pickAt(key, t) { var p = S.data && S.data.pick && S.data.pick[key]; return p && p[t] || null; }
  function who() { return S.staff === 'any' && S.time ? pickAt(S.date, S.time) || 'any' : S.staff; }
  function priceAt(s, p) { return p && p.s[s.id] != null ? +p.s[s.id] : +s.p; }
  function range(s) { var v = staffFor(s.id).map(function (p) { return priceAt(s, p); }); return [Math.min.apply(null, v), Math.max.apply(null, v)]; }
  function eur(n) { return String(n).replace('.', ',') + ' €'; }
  function priceLabel(st) {
    var s = svc(); if (!s) return '—';
    if (S.pkg) return 'по пакет';
    if (!st || st === 'any') { var r = range(s); return r[0] === r[1] ? eur(r[0]) : String(r[0]).replace('.', ',') + '–' + eur(r[1]); }
    return eur(priceAt(s, person(st)));
  }
  var SNAME = ['', 'Услуга', 'Специалист', 'Час', 'Данни'];
  /* The four steps, by name: the ones already done take the visitor back there. */
  function bars(n) {
    var h = '';
    for (var i = 1; i <= 4; i++) {
      h += i < n ? '<button type="button" class="on" data-goto="' + i + '" aria-label="Обратно към стъпка ' + i + ': ' + SNAME[i] + '"><i></i><small>' + SNAME[i] + '</small></button>'
        : '<span class="' + (i === n ? 'on cur' : '') + '"' + (i === n ? ' aria-current="step"' : '') + '><i></i><small>' + SNAME[i] + '</small></span>';
    }
    return '<div class="steps">' + h + '</div>';
  }

  /* dates come from the server as Y-m-d in the clinic's time zone; do date maths in UTC so the visitor's zone never shifts a day */
  function dateAt(i) { var p = S.data.today.split('-'); return new Date(Date.UTC(+p[0], p[1] - 1, +p[2] + i)); }
  function ymd(d) { return d.toISOString().slice(0, 10); }
  function dlabel(key) { var p = key.split('-'), d = new Date(Date.UTC(+p[0], p[1] - 1, +p[2])); return DN[d.getUTCDay()] + ', ' + d.getUTCDate() + ' ' + MN[d.getUTCMonth()]; }
  function rel(key) { return key === S.data.today ? 'Днес' : key === ymd(dateAt(1)) ? 'Утре' : dlabel(key); }

  /* ---- days off and extra working days (from the clinic's tables) ---- */
  function notes() { return (S.data && S.data.notes) || C.notes || { off: [], extra: [] }; }
  function today() {
    if (S.data) return S.data.today;
    try { return new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Sofia' }).format(new Date()); } catch (e) { return new Date().toISOString().slice(0, 10); }
  }
  function plus(key, n) { var p = key.split('-'); return ymd(new Date(Date.UTC(+p[0], p[1] - 1, +p[2] + n))); }
  function dparts(key) { var p = key.split('-'), d = new Date(Date.UTC(+p[0], p[1] - 1, +p[2])); return { d: d.getUTCDate(), m: d.getUTCMonth(), w: d.getUTCDay() }; }
  function dfull(key) { var a = dparts(key); return a.d + ' ' + MF[a.m]; }
  function span(from, to) {
    var a = dparts(from), b = dparts(to);
    if (from === to) return dfull(from);
    return a.m === b.m ? a.d + '–' + b.d + ' ' + MF[a.m] : dfull(from) + ' – ' + dfull(to);
  }
  /* the strip on top: the whole clinic closed today or within two weeks */
  var ICAL = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3" fill="none" stroke="currentColor" stroke-width="2"/><path d="M3 10h18M8 3v4M16 3v4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';
  function closed() {
    var t = today(), soon = plus(t, 14);
    return notes().off.filter(function (o) { return o.who === 'all' && o.to >= t && o.from <= soon; }).map(function (o) {
      // Some colleagues still work on those days (extra working days): say so instead of "closed".
      return { o: o, now: o.from <= t, duty: notes().extra.some(function (x) { return x.date >= o.from && x.date <= o.to && x.date >= t; }) };
    });
  }
  /* Step 1: all the clinic's days off in the next two weeks, in one box. */
  function strip() {
    var t = today(), all = closed();
    if (!all.length) return '';
    return '<div class="notice">' + ICAL + '<span>' + all.map(function (x) {
      var o = x.o, when = x.now ? (o.to === t ? 'Днес' : 'До ' + dfull(o.to) + ' включително') : span(o.from, o.to);
      if (x.duty) return '<b>' + esc(when) + '</b> – ' + (o.note ? esc(o.note.replace(/[.!]+$/, '')) : 'почивни дни') + '. Работят само някои специалисти.';
      return (x.now ? (o.to === t ? '<b>Днес</b> центърът не работи' : 'Центърът не работи <b>до ' + esc(dfull(o.to)) + '</b> включително') : '<b>' + esc(span(o.from, o.to)) + '</b> центърът не работи') +
        (o.note ? ' (' + esc(o.note) + ')' : '') + '.';
    }).join('<br>') + '</span></div>';
  }
  /* Step 3: the same in one quiet line (the closed days are greyed out below anyway). */
  function stripMini() {
    var t = today(), all = closed();
    if (!all.length) return '';
    return '<p class="mini">' + ICAL + '<span>Почивни дни: ' + all.map(function (x) {
      var o = x.o, a = dparts(o.from), b = dparts(o.to);
      var when = x.now ? (o.to === t ? 'днес' : 'до ' + b.d + ' ' + MN[b.m]) : o.from === o.to ? a.d + ' ' + MN[a.m] : a.m === b.m ? a.d + '–' + b.d + ' ' + MN[a.m] : a.d + ' ' + MN[a.m] + ' – ' + b.d + ' ' + MN[b.m];
      return esc(when) + (x.duty ? ' (работят някои специалисти)' : '');
    }).join('; ') + '.</span></p>';
  }
  /* a line on a specialist's card: on leave now or soon, or an extra working day ahead */
  function cardNote(id) {
    var t = today(), soon = plus(t, 14), last = plus(t, C.days - 1);
    var lv = notes().off.filter(function (o) { return o.who === id && o.to >= t && o.from <= soon; })[0];
    if (lv) return '<i class="lv">' + (lv.from <= t ? 'В отпуска до ' + esc(dfull(lv.to)) + ' включително' : 'В отпуска ' + esc(span(lv.from, lv.to))) + '</i>';
    var x = extraOf(id).filter(function (k) { return k <= last; })[0];
    return x ? '<i class="xd">★ Приема и в ' + DF[dparts(x).w] + ', ' + esc(dfull(x)) + '</i>' : '';
  }
  function extraOf(id) { return notes().extra.filter(function (x) { return x.who === id && x.date >= today(); }).map(function (x) { return x.date; }).sort(); }
  /* extra-day entries on a day for the chosen person, or for anyone who does the service */
  function extraOn(st, key) {
    var ids = st === 'any' ? staffFor(S.svc).map(function (p) { return p.id; }) : [st];
    return notes().extra.filter(function (x) { return x.date === key && ids.indexOf(x.who) > -1 && times(x.who, key).length; });
  }

  /* free times for a person, or for anyone who does the service */
  function times(st, key) {
    var d = S.data.staff, ids = st === 'any' ? staffFor(S.svc).map(function (p) { return p.id; }) : [st], set = {};
    ids.forEach(function (id) { ((d[id] || {})[key] || []).forEach(function (t) { set[t] = 1; }); });
    return Object.keys(set).sort();
  }
  function firstDay(st) { for (var i = 0; i < C.days; i++) { var k = ymd(dateAt(i)); if (times(st, k).length) return k; } return null; }

  /* Free times of all services, fetched once while the visitor looks at the categories (one request). */
  var PRE = null;
  function prefetch() {
    if (PRE) return;
    PRE = { at: Date.now(), j: null };
    PRE.p = fetch(api('availability', 'service=all'), { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) { PRE.j = j && j.s ? j : null; }, function () { PRE.j = null; });
  }
  function fromPre(id) {
    var j = PRE && PRE.j, g = j && j.s[id] ? j.g[j.s[id]] : null;
    return g ? { staff: g.staff, pick: g.pick, work: g.work, today: j.today, notes: j.notes } : null;
  }

  function load(fresh) {
    var want = S.svc, area = asksArea() && S.area;
    var pre = !fresh && !area && PRE && Date.now() - PRE.at < 45000;
    if (pre && fromPre(want)) { got(fromPre(want)); return; }
    S.loading = true; S.error = ''; S.data = null; render();
    var get = function () {
      return fetch(api('availability', 'service=' + encodeURIComponent(want) + (area ? '&area=' + encodeURIComponent(S.area) : '')), { credentials: 'same-origin' })
        .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || 'Грешка'); return j; }); });
    };
    (pre ? PRE.p.then(function () { return fromPre(want) || get(); }) : get())
      .then(function (j) { if (S.svc === want) got(j); })
      .catch(function (e) { if (S.svc !== want) return; S.loading = false; S.error = e.message || 'В момента не можем да покажем свободните часове.'; render(); });
  }
  function got(j) {
        S.error = '';
        S.data = j; S.loading = false;
        if (S.step === 3 && S.time && (!S.date || times(S.staff, S.date).indexOf(S.time) < 0)) { S.time = null; S.errors = { time: 'Този час вече е зает. Изберете друг, моля.' }; }
        if (S.step === 3 && (!S.date || !times(S.staff, S.date).length)) S.date = firstDay(S.staff);
        render();
  }

  /* Step 1. Categories first, as big cards; a card opens its list of services. Descriptions by category name. */
  var CAT_INFO = [
    [/рехаб/i, 'При болка, след травми и операции', '<path d="M12 4a2 2 0 1 0 0 .01M8 21l2-7-3-2 2-4 4 1 3 3M14 14l2 7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>'],
    [/масаж/i, 'Лечебни, спортни и релаксиращи', '<path d="M5 15c3-1 5-1 7 0s4 1 7 0M5 19c3-1 5-1 7 0s4 1 7 0M12 4c2 2 2 5 0 7-2-2-2-5 0-7z" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>'],
    [/апарат|естет/i, 'Пресотерапия, шокуейв, остеоестетика', '<path d="M13 3l-7 10h6l-1 8 7-10h-6z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>']
  ];
  function catInfo(g) {
    var own = (C.cats || []).filter(function (x) { return x.c === g.c; })[0];
    if (own) return [null, own.d, own.svg];
    for (var i = 0; i < CAT_INFO.length; i++) if (CAT_INFO[i][0].test(g.c)) return CAT_INFO[i]; return [null, '', '<circle cx="12" cy="12" r="8" fill="none" stroke="currentColor" stroke-width="2"/>']; }
  function cats() { return C.services.filter(function (g) { return g.items.length; }); }
  function catOf(id) { var c = cats().filter(function (g) { return g.items.some(function (x) { return x.id === id; }); })[0]; return c ? c.c : null; }
  function svcList(items) {
    return items.map(function (x) {
      var r = range(x);
      return '<button class="svc" data-svc="' + esc(x.id) + '" aria-pressed="' + (S.svc === x.id) + '"><span class="n">' + esc(x.n) + '</span><span class="p">' + (r[0] !== r[1] ? 'от ' : '') + eur(r[0]) + '</span><span class="d">' + (x.d ? esc(x.d) + ' · ' : '') + x.m + ' мин.</span></button>';
    }).join('');
  }
  function fromPrice(g) { return Math.min.apply(null, g.items.map(function (x) { return range(x)[0]; })); }
  function v1() {
    var gs = cats(), head = '<div class="view">' + bars(1) + strip() + '<h2>Каква услуга искате да запазите?</h2>';
    var foot = '<div class="note">Домашните посещения се записват само по телефон: <a class="nowrap" href="' + tel + '">' + esc(C.phone) + '</a></div></div>';
    if (S.cat === undefined) S.cat = (S.svc && catOf(S.svc)) || null;
    if (gs.length > 1 && !S.cat) {
      return head + '<p class="sub">Изберете вид процедура.</p>' + gs.map(function (g) {
        var ci = catInfo(g);
        return '<button class="catcard" data-cat="' + esc(g.c) + '"><span class="ci"><svg viewBox="0 0 24 24" aria-hidden="true">' + ci[2] + '</svg></span><span class="ct"><b>' + esc(g.c) + '</b><span>' + esc(ci[1]) + '</span><em>' + g.items.length + (g.items.length === 1 ? ' услуга' : ' услуги') + ' · от ' + eur(fromPrice(g)) + '</em></span><span class="ca" aria-hidden="true">›</span></button>';
      }).join('') + foot;
    }
    var cur = gs.filter(function (g) { return g.c === S.cat; })[0] || gs[0];
    if (!cur) return head + foot;
    return '<div class="view">' + (gs.length > 1 ? '<button class="back" data-cats><b>← Назад</b><span>Всички процедури</span></button>' : '') + bars(1) + strip() + '<h2>' + esc(gs.length > 1 ? cur.c : 'Каква услуга искате да запазите?') + '</h2><p class="sub">Изберете услуга. Цената е за едно посещение.</p>' + svcList(cur.items) + foot;
  }

  function avatar(p) {
    if (p.id === 'any') return '<span class="av any"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>';
    if (p.img) return '<img src="' + esc(p.img) + '" alt="" loading="lazy">';
    return '<span class="av">' + esc(p.n.split(' ').map(function (w) { return w[0]; }).join('')) + '</span>';
  }
  /* "Where does it hurt?" above the specialists: picking one leaves only those who work with it */
  function zones() {
    if (!asksArea()) return '';
    return '<div class="zones"><b id="zn-l">Къде е болката?</b><div class="areas" role="group" aria-labelledby="zn-l">' +
      C.areas.map(function (a) { return '<button type="button" class="area" data-zone="' + esc(a) + '" aria-pressed="' + (S.area === a) + '">' + esc(a) + '</button>'; }).join('') +
      '<button type="button" class="area other" data-zone="" aria-pressed="' + (!S.area) + '">Друго / не знам</button></div></div>';
  }
  function v2() {
    var list = staffFor(S.svc);
    if (list.length > 1) list = [{ id: 'any', n: 'Всеки свободен', r: 'Най-ранният свободен час при който и да е специалист' }].concat(list);
    var head = '<div class="view"><button class="back" data-back><b>← Назад</b><span>' + esc(svc().n) + '</span></button>' + bars(2) + '<h2>При кого?</h2>' + zones() +
      '<p class="sub">' + (asksArea() && S.area ? 'Показваме специалистите, които работят с болки в зона „' + esc(S.area.toLowerCase()) + '“.' : 'Показваме само специалистите, които правят тази услуга.') + '</p>';
    if (!list.length) return head + '<div class="wl-box"><span>За тази зона ни се обадете, за да ви насочим към подходящ специалист.</span><a class="cal" href="' + tel + '">' + esc(C.phone) + '</a></div></div>';
    if (S.error) return head + '<div class="alert">' + esc(S.error) + ' <a href="' + tel + '">' + esc(C.phone) + '</a></div><button class="go" data-retry>Опитай пак</button></div>';
    if (!S.data) return head + '<div class="load"><i></i><i></i><i></i></div></div>';
    // The one with the soonest free time first; "anyone free" stays on top, nobody-free goes last.
    var soon = function (p) { if (p.id === 'any') return ''; var k = firstDay(p.id); return k ? k + ' ' + times(p.id, k)[0] : '~'; };
    list = list.map(function (p, i) { return { p: p, k: soon(p), i: i }; })
      .sort(function (a, b) { return a.k < b.k ? -1 : a.k > b.k ? 1 : a.i - b.i; })
      .map(function (x) { return x.p; });
    return head + shorterBox() + list.map(function (p) {
      var k = firstDay(p.id);
      return '<button class="who' + (k ? '' : ' full') + '" ' + (k ? 'data-staff' : 'data-staff-wait') + '="' + esc(p.id) + '" aria-pressed="' + (S.staff === p.id) + '">' + avatar(p) +
        '<span class="wi"><b>' + esc(p.n) + '</b><span>' + esc(p.r) + '</span>' + (p.id === 'any' ? '' : cardNote(p.id)) +
        (k ? '<em>Първи свободен: ' + esc(rel(k) + ', ' + times(p.id, k)[0]) + '</em>' : '<em class="none">Няма свободни часове скоро. Уведомете ме, ако се освободи →</em>') +
        '</span><span class="p">' + priceLabel(p.id) + '</span></button>';
    }).join('') + '</div>';
  }

  // Does the person (or anyone, for "any") work that day at all? Without the data (old cache) assume yes.
  function works(st, k) {
    var w = S.data && S.data.work; if (!w) return true;
    if (st !== 'any') return (w[st] || []).indexOf(k) > -1;
    for (var id in w) if (w[id].indexOf(k) > -1) return true;
    return false;
  }

  /*
   * A long massage with no time soon: offer the 30-minute partial massage of the same category when it
   * is free on an earlier day (with the chosen specialist, or anyone). Uses the data already loaded.
   */
  function shorter() {
    var s = svc(), j = PRE && PRE.j;
    if (!s || !S.data || !j || Date.now() - PRE.at > 300000 || !/масаж/i.test(s.c) || /частичен|антицелулит/i.test(s.n)) return null;
    var alt = ALL.filter(function (x) { return x.c === s.c && x.id !== s.id && /частичен/i.test(x.n) && +x.m < +s.m; })[0];
    var a = alt && fromPre(alt.id);
    if (!a) return null;
    var st = S.staff && S.staff !== 'any' ? S.staff : 'any';
    var ids = st === 'any' ? staffFor(alt.id).map(function (p) { return p.id; }) : [st];
    if (st !== 'any' && !a.staff[st]) return null;
    var mine = firstDay(st);
    for (var i = 0; i < C.days; i++) {
      var k = ymd(dateAt(i)), set = {};
      if (mine && k >= mine) return null;
      ids.forEach(function (id) { ((a.staff[id] || {})[k] || []).forEach(function (t) { set[t] = 1; }); });
      var ts = Object.keys(set).sort();
      if (ts.length) return { svc: alt, day: k, time: ts[0], data: a, staff: st };
    }
    return null;
  }
  function shorterBox(slim) {
    var o = shorter();
    if (!o) return '';
    if (slim) return '<button class="altline" data-alt="' + esc(o.svc.id) + '" data-alt-day="' + o.day + '" data-alt-time="' + o.time + '"><b>По-скоро?</b> ' + esc(o.svc.n.split(' (')[0]) + ', ' + o.svc.m + ' мин. – ' + esc(rel(o.day).toLowerCase()) + ' в ' + o.time + ' <span aria-hidden="true">→</span></button>';
    var who = o.staff === 'any' ? (o.data.pick[o.day] || {})[o.time] : o.staff, r = range(o.svc);
    return '<div class="wl-box sug"><span><b>Искате по-скоро?</b> ' + esc(rel(o.day)) + ' в ' + o.time + (who ? ' при ' + esc(person(who).n) : '') +
      ' има свободен час за <b>' + esc(o.svc.n.toLowerCase()) + '</b> – ' + o.svc.m + ' мин., ' + (r[0] === r[1] ? '' : 'от ') + eur(r[0]) + '.</span>' +
      '<button class="cal" data-alt="' + esc(o.svc.id) + '" data-alt-day="' + o.day + '" data-alt-time="' + o.time + '">Запишете ' + esc(o.svc.n.split(' ')[0].toLowerCase()) + ' масаж</button></div>';
  }

  function v3() {
    if (!S.data) return '<div class="view">' + bars(3) + '<h2>Кога ви е удобно?</h2>' + (S.error ? '<div class="alert">' + esc(S.error) + ' <a href="' + tel + '">' + esc(C.phone) + '</a></div><button class="go" data-retry>Опитай пак</button>' : '<div class="load"><i></i><i></i><i></i></div>') + '</div>';
    var days = [], i, sl = S.date ? times(S.staff, S.date) : [];
    for (i = 0; i < C.days; i++) days.push(ymd(dateAt(i)));
    var any = S.staff === 'any', k1 = any ? firstDay('any') : null, t1 = k1 ? times('any', k1)[0] : null, p1 = t1 ? pickAt(k1, t1) : null;
    var whom = any ? 'при всеки специалист' : 'при ' + esc(person(S.staff).n), kf = firstDay(S.staff), far = kf && days.indexOf(kf) >= 3;
    // Offer the waiting list up front when the first free time is days away, or the visitor keeps looking.
    var offer = !sl.length ? '' : far ? 'Първият свободен час ' + whom + ' е ' + esc(dlabel(kf)) + '. Искате ли по-ранен, ако се освободи?'
      : S.browse >= 6 ? 'Не намирате удобен час? Можем да ви пишем, ако се освободи.' : '';
    var sub = any ? (p1 ? 'Първият свободен час е ' + esc(rel(k1).toLowerCase()) + ', ' + t1 + ' при ' + esc(person(p1).n) + '.' : 'Свободните часове при всички специалисти.') : 'Свободните часове при ' + esc(person(S.staff).n) + '.';
    return '<div class="view"><button class="back" data-back><b>← Назад</b><span>' + esc(person(S.staff).n) + '</span></button>' + bars(3) +
      '<h2>Кога ви е удобно?</h2><p class="sub">' + sub + '</p>' + stripMini() + moving() + shorterBox(true) +
      (S.errors.time ? '<div class="alert">' + esc(S.errors.time) + '</div>' : '') +
      (offer ? '<div class="wl-box"><span>' + offer + '</span><button class="cal" data-wait>Уведомете ме</button></div>' : '') +
      '<div class="days" role="group" aria-label="Ден">' + days.map(function (k, i) {
        var d = dateAt(i), n = times(S.staff, k).length;
        if (!n && !works(S.staff, k)) return '<button class="day none" disabled aria-label="' + dlabel(k) + ', почивен ден">' +
          '<small>' + (i === 0 ? 'Днес' : i === 1 ? 'Утре' : DN[d.getUTCDay()]) + '</small><strong>' + d.getUTCDate() + '</strong><small>' + MN[d.getUTCMonth()] + '</small></button>';
        var x = n && extraOn(S.staff, k).length;
        return '<button class="day' + (n ? '' : ' none') + (x ? ' xday' : '') + '" ' + (n ? 'data-day' : 'data-noday') + '="' + k + '" aria-pressed="' + (S.date === k) + '"' + (n ? '' : ' aria-disabled="true" aria-label="' + dlabel(k) + ', няма свободни часове"') + '><small>' + (i === 0 ? 'Днес' : i === 1 ? 'Утре' : DN[d.getUTCDay()]) + '</small><strong>' + d.getUTCDate() + '</strong><small>' + MN[d.getUTCMonth()] + '</small></button>';
      }).join('') + '</div>' + xnote() +
      '<div class="times">' + sl.map(function (t) { return '<button class="t" data-time="' + t + '" aria-pressed="' + (S.time === t) + '">' + t + '</button>'; }).join('') + '</div>' +
      (any && S.time && who() !== 'any' ? '<div class="picked">' + avatar(person(who())) + '<span class="pt">' + dlabel(S.date) + ', ' + S.time + ' е при<br><b>' + esc(person(who()).n) + '</b></span><span class="p">' + priceLabel(who()) + '</span></div>' : '') +
      (sl.length ? '' : '<div class="wl-box"><span>' + (S.date ? 'Няма свободни часове ' + whom + ' на ' + esc(dlabel(S.date)) + '.' : 'Няма свободни часове.') + ' Искате ли да ви пишем, ако се освободи час?</span><button class="cal" data-wait data-until="' + esc(S.date || '') + '">Уведомете ме, ако се освободи</button></div>') +
      (offer || !sl.length ? '' : '<button class="wl" data-wait>Няма удобен час? <u>Уведомете ме, ако се освободи</u></button>') +
      (S.pop ? '<div class="pop-bg" data-pop-close></div><div class="pop" role="dialog" aria-modal="true" aria-labelledby="pop-t"><button class="pop-x" data-pop-close aria-label="Затвори">×</button>' +
        '<b id="pop-t">Няма свободни часове</b><p>' + esc(dlabel(S.pop)) + ' ' + whom + ' е изцяло зает. Искате ли да ви пишем, ако се освободи час?</p>' +
        '<button class="go" data-wait data-until="' + S.pop + '">Уведомете ме, ако се освободи</button><button class="back pop-no" data-pop-close>Не, ще избера друг ден</button></div>' : '') + '</div>';
  }

  /* under the days: why the chosen day is open although it normally is not */
  function xnote() {
    var xs = S.date ? extraOn(S.staff, S.date) : [];
    if (!xs.length) return '';
    var a = dparts(S.date), day = DF[a.w].charAt(0).toUpperCase() + DF[a.w].slice(1) + ', ' + dfull(S.date);
    var names = xs.map(function (x) { return person(x.who).n; }).filter(function (n, i, all) { return all.indexOf(n) === i; });
    var note = xs.map(function (x) { return x.note; }).filter(Boolean)[0];
    return '<div class="xnote">★ <b>' + esc(day) + '</b> – ' + esc(names.join(' и ')) + (names.length > 1 ? ' приемат' : ' приема') + ' по изключение' + (note ? ' (' + esc(note) + ')' : '') + '.</div>';
  }

  /* Waiting list: we email them (and the reception) when a time that suits them opens. */
  function vWait() {
    var who = S.staff === 'any' ? 'при всеки специалист' : 'при ' + esc(person(S.staff).n), opts = '', i, k;
    if (S.waitDone) {
      return '<div class="view ok"><h2>Записахме ви</h2><p>Ако се освободи час за ' + esc(svc().n) + ' ' + who + ', ' + (S.email ? 'ще ви изпратим имейл с линк, за да го запазите.' : 'ще ви пишем във Viber или ще ви се обадим.') + ' Часът е за първия, който го запише.</p>' +
        '<button class="back" data-wback>← Обратно към свободните часове</button></div>';
    }
    if (!S.wUntil) S.wUntil = ymd(dateAt(Math.min(7, C.days - 1)));
    for (i = 0; i < C.days; i++) { k = ymd(dateAt(i)); opts += '<option value="' + k + '"' + (k === S.wUntil ? ' selected' : '') + '>' + dlabel(k) + '</option>'; }
    var part = function (id, lab) { return '<label class="chk"><input type="checkbox" data-part="' + id + '"' + (S.wParts.indexOf(id) > -1 ? ' checked' : '') + '> ' + lab + '</label>'; };
    return '<div class="view"><button class="back" data-wback>← Свободните часове</button>' +
      '<h2>Списък за изчакване</h2><p class="sub">' + esc(svc().n) + ' ' + who + '. Ако се освободи подходящ час, ще ви пишем веднага.</p><form id="fw" novalidate>' +
      '<label for="wu">Търся час до</label><select id="wu">' + opts + '</select><div class="err">' + esc(S.errors.until || '') + '</div>' +
      '<label>Удобно ми е <span class="opt">(без отметка = по всяко време)</span></label>' + part('am', 'Сутрин, до 12:00') + part('pm', 'Следобед, 12:00–16:00') + part('eve', 'Вечер, след 16:00') +
      field('nm', 'name', 'Име и фамилия', 'text', 'autocomplete="name"') +
      field('ph', 'phone', 'Телефон', 'tel', 'autocomplete="tel" inputmode="tel" placeholder="08XX XXX XXX или +код на страната"') +
      field('em', 'email', 'Имейл <span class="opt">(за да получите известие веднага)</span>', 'email', 'autocomplete="email"') +
      '<div class="hp" aria-hidden="true"><label for="ws">Уебсайт</label><input type="text" id="ws" tabindex="-1" autocomplete="off"></div>' +
      '<label class="chk"><input type="checkbox" id="ag"' + (S.agree ? ' checked' : '') + '> <span>Съгласен съм с <a href="' + esc(C.privacy) + '" target="_blank" rel="noopener">политиката за поверителност</a></span></label><div class="err">' + esc(S.errors.agree || '') + '</div>' +
      (S.error ? '<div class="alert">' + esc(S.error) + ' <a href="' + tel + '">' + esc(C.phone) + '</a></div>' : '') +
      '<button class="go" type="submit"' + (S.busy ? ' disabled' : '') + '>' + (S.busy ? 'Записваме…' : 'Уведомете ме') + '</button></form></div>';
  }

  function waitSubmit() {
    if (S.busy) return;
    var e = {}, ph = S.phone.replace(/[\s\-()\/]/g, '');
    if (S.name.trim().length < 3) e.name = 'Напишете име и фамилия.';
    if (!/^(\+359|00359|0)8[789]\d{7}$/.test(ph) && !/^(\+|00)(?!359)[1-9]\d{6,14}$/.test(ph)) e.phone = 'Проверете телефона, напр. 0884 025 333 или +44 7700 900123.';
    if (S.email && !/^\S+@\S+\.\S+$/.test(S.email)) e.email = 'Проверете имейла или го оставете празен.';
    if (!S.agree) e.agree = 'Нужно е съгласие.';
    S.errors = e; S.error = '';
    if (Object.keys(e).length) { render(); return; }
    S.busy = true; render();
    fetch(api('wait'), {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ service: S.svc, staff: S.staff, until: S.wUntil, parts: S.wParts, name: S.name, phone: S.phone, email: S.email, agree: S.agree, website: ($('ws') || {}).value || '' })
    }).then(function (r) { return r.json().then(function (j) { return j; }); })
      .then(function (j) { S.busy = false; if (j.ok) { S.waitDone = true; push({ event: 'pfb_waitlist', pfb_service: svc().n, pfb_staff: S.staff === 'any' ? 'any' : person(S.staff).n }); } else if (j.errors) { S.errors = j.errors; } else { S.error = j.error || 'Не успяхме да ви запишем.'; } render(); top(); })
      .catch(function () { S.busy = false; S.error = 'Няма връзка. Опитайте пак.'; render(); });
  }

  function field(id, key, lab, type, extra) {
    return '<label for="' + id + '">' + lab + '</label><input type="' + type + '" id="' + id + '" value="' + esc(S[key]) + '" ' + extra + '><div class="err">' + esc(S.errors[key] || '') + '</div>';
  }
  function v4() {
    return '<div class="view"><button class="back" data-back><b>← Назад</b><span>' + dlabel(S.date) + ', ' + S.time + (who() && who() !== 'any' ? ' · ' + esc(person(who()).n) : '') + '</span></button>' + bars(4) +
      '<h2>Как да се свържем с вас?</h2><p class="sub">Без регистрация и без пароли.</p>' + moving() + '<form id="f" novalidate>' +
      field('nm', 'name', 'Име и фамилия', 'text', 'autocomplete="name"') +
      field('ph', 'phone', 'Телефон', 'tel', 'autocomplete="tel" inputmode="tel" placeholder="08XX XXX XXX или +код на страната"') +
      field('em', 'email', 'Имейл <span class="opt">(по желание, за потвърждение)</span>', 'email', 'autocomplete="email"') +
      (svc() && svc().q ? '<label for="nt">Какво ви притеснява? <span class="opt">(по желание)</span></label><textarea id="nt" rows="3" maxlength="500" placeholder="напр. болка в кръста от 2 седмици, след операция на коляно…">' + esc(S.note) + '</textarea><div class="hint">Вижда го само специалистът, за да се подготви за часа.</div>' : '') +
      '<div class="hp" aria-hidden="true"><label for="ws">Уебсайт</label><input type="text" id="ws" tabindex="-1" autocomplete="off"></div>' +
      '<label class="chk"><input type="checkbox" id="pk"' + (S.pkg ? ' checked' : '') + '> Ползвам пакет или ваучер</label>' +
      '<label class="chk"><input type="checkbox" id="ag"' + (S.agree ? ' checked' : '') + '> <span>Съгласен съм с <a href="' + esc(C.privacy) + '" target="_blank" rel="noopener">политиката за поверителност</a> и условията за отмяна (до предходния ден)</span></label><div class="err">' + esc(S.errors.agree || '') + '</div>' +
      '<label class="chk"><input type="checkbox" id="nw"' + (S.news ? ' checked' : '') + '> <span>Искам да получавам по имейл новини, промоции и ваучери от PhysioFix <span class="hint">(до 1–2 писма на месец, отписване с едно натискане)</span></span></label><div class="err">' + esc(S.errors.news || '') + '</div>' +
      (S.error ? '<div class="alert">' + esc(S.error) + ' <a href="' + tel + '">' + esc(C.phone) + '</a></div>' : '') +
      '</form></div>';
  }

  function moving() { return S.move ? '<div class="wl-box"><span>Премествате часа си. Старият ще се отмени, когато запазите новия.</span></div>' : ''; }

  function vDone() {
    var r = S.done;
    return '<div class="view ok"><svg viewBox="0 0 84 84" aria-hidden="true"><circle cx="42" cy="42" r="40" fill="#16351F"/><circle cx="42" cy="42" r="30" fill="#2f5d3c"/><path d="M28 43l10 10 19-21" fill="none" stroke="#FF8901" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"/></svg>' +
      '<h2>Часът е запазен</h2><div class="card"><b>' + esc(r.service) + '</b><br>' + esc(r.date) + ', ' + esc(r.time) + ' · ' + r.min + ' мин.<br>' + esc(r.staff) + ' · ул. „Севастопол“ 19, Пловдив</div>' +
      (r.moved ? '<p><b>Старият ви час (' + esc(r.moved) + ') е отменен.</b></p>' : '') +
      '<p>' + (r.mailed ? 'Изпратихме ви имейл с потвърждение. ' : '') + (r.mailed && C.remind ? 'В деня преди часа ще ви изпратим напомняне по имейл и ще ви пишем във Viber.' : 'В деня преди часа ще ви пишем във Viber, а ако нямате Viber, ще ви се обадим.') + '</p>' +
      (r.gcal ? '<div class="addcal"><span>Добавете часа в календара си</span><a class="cal" href="' + esc(r.gcal) + '" target="_blank" rel="noopener">Google Календар</a><a class="cal" href="' + esc(r.ics) + '">iPhone / Outlook</a></div>' : '') +
      (r.wt ? '<div class="earlier" id="earl"><span>Искате ли по-ранен час, ако се освободи?</span><button class="cal" data-earlier>Да, пишете ми</button></div>' : '') +
      '<p>Промяна или отмяна до предходния ден: ' + (r.manage ? '<a href="' + esc(r.manage) + '">онлайн</a> или на ' : '') + '<a class="nowrap" href="' + tel + '">' + esc(C.phone) + '</a></p>' + (C.doneOnly ? (C.book ? '<a class="back" href="' + esc(C.book) + '">Запази още един час</a>' : '') : '<button class="back" data-reset>Запази още един час</button>') + '</div>';
  }

  function canNext() { return S.step === 1 ? !!S.svc : S.step === 2 ? !!S.staff && !!S.data : S.step === 3 ? !!S.time : !S.busy; }
  function btn() { return S.done ? '' : '<button class="go" data-next' + (canNext() ? '' : ' disabled') + '>' + (S.step === 4 ? (S.busy ? 'Записваме…' : 'Запази часа') : 'Напред') + '</button>'; }
  function sumHTML() {
    var s = svc();
    return '<h3>Вашият час</h3><dl><dt>Услуга</dt><dd>' + (s ? esc(s.n) : '—') + '</dd><dt>Специалист</dt><dd>' + (S.staff ? esc(person(who()).n) : '—') + '</dd>' +
      '<dt>Ден</dt><dd>' + (S.date && S.step > 2 ? dlabel(S.date) : '—') + '</dd><dt>Час</dt><dd>' + (S.time || '—') + '</dd></dl>' +
      '<div class="tot"><span>' + (s ? s.m + ' мин.' : 'Цена') + '</span><span>' + priceLabel(who()) + '</span></div>' + btn() +
      '<p class="small">Плащане в кабинета. PhysioFix не работи с НЗОК.</p>';
  }

  function render() {
    $('main').innerHTML = S.done ? vDone() : S.wait ? vWait() : [v1, v2, v3, v4][S.step - 1]();
    stepEvent();
    $('sum').innerHTML = sumHTML();
    var s = svc();
    // Hidden while nothing is chosen in step 1: services are picked by tapping, "Напред" would do nothing.
    $('mbar').style.display = S.done || S.wait || (S.step === 1 && !S.svc) ? 'none' : '';
    $('mbar').innerHTML = S.done ? '' : '<div class="i">' + (s ? '<b>' + esc(s.n) + '</b>' + (who() && who() !== 'any' ? esc(person(who()).n) + ' · ' : '') + (S.time ? dlabel(S.date) + ', ' + S.time + ' · ' : '') + priceLabel(who()) : 'Изберете услуга') + '</div>' + btn();
    var fw = $('fw');
    if (fw) {
      [['nm', 'name'], ['ph', 'phone'], ['em', 'email']].forEach(function (x) { $(x[0]).addEventListener('input', function (e) { S[x[1]] = e.target.value; }); });
      $('ag').addEventListener('change', function (e) { S.agree = e.target.checked; });
      $('wu').addEventListener('change', function (e) { S.wUntil = e.target.value; });
      [].forEach.call(fw.querySelectorAll('[data-part]'), function (c) { c.addEventListener('change', function () { var p = c.dataset.part; S.wParts = S.wParts.filter(function (x) { return x !== p; }); if (c.checked) S.wParts.push(p); }); });
      fw.addEventListener('submit', function (e) { e.preventDefault(); waitSubmit(); });
    }
    var f = $('f');
    if (f) {
      [['nm', 'name'], ['ph', 'phone'], ['em', 'email']].forEach(function (x) { $(x[0]).addEventListener('input', function (e) { S[x[1]] = e.target.value; }); });
      if ($('nt')) $('nt').addEventListener('input', function (e) { S.note = e.target.value; });
      $('pk').addEventListener('change', function (e) { S.pkg = e.target.checked; $('sum').innerHTML = sumHTML(); });
      $('ag').addEventListener('change', function (e) { S.agree = e.target.checked; });
      $('nw').addEventListener('change', function (e) { S.news = e.target.checked; });
      f.addEventListener('submit', function (e) { e.preventDefault(); submit(); });
    }
    if (typeof place === 'function') place();
    var sel = root.querySelector('.day[aria-pressed=true]');
    if (sel) sel.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  }

  function top() { var y = host.getBoundingClientRect().top + window.pageYOffset - 90; if (window.pageYOffset > y) window.scrollTo({ top: y, behavior: 'smooth' }); }
  /*
   * The phone's back button (or the browser's) goes to the previous step instead of leaving the page:
   * each step forward adds a history entry; going back by the form's own buttons uses them up.
   */
  var HIST = [], HIST0 = 1;
  function go(n) {
    if (n > S.step && !S.done) mark(n);
    S.step = n; S.errors = n === 3 ? S.errors : {}; render(); top();
  }
  function mark(n) {
    if (!window.history || !history.pushState) return;
    try { history.pushState({ pfb: n }, ''); HIST.push(n); } catch (err) { /* ignore */ }
  }
  /* Back to step n (1.5 = the services of the open category); "bare" = step 1 with no category open. */
  function goBack(n, bare) {
    var k = HIST.filter(function (x) { return x > (bare ? n : n + 0.5); }).length;
    if (k) { history.go(-k); return; }
    S.wait = false;
    if (bare) { S.cat = null; render(); top(); } else go(n);
  }
  window.addEventListener('popstate', function (e) {
    var st = e.state && e.state.pfb;
    HIST = HIST.filter(function (x) { return st && x <= st; });
    if (S.done) { reset(); return; }
    S.pop = null; S.wait = false; S.error = ''; S.errors = {};
    S.step = Math.max(1, Math.min(st ? Math.floor(st) : HIST0, S.step));
    if (S.step === 1 && st !== 1.5 && HIST0 === 1) S.cat = null;
    render(); top();
  });

  /* Tag Manager: "pfb_step" once per step per visit (where people stop), "pfb_waitlist" for the waiting list. */
  var STEPS = ['', 'usluga', 'specialist', 'chas', 'danni'], seenStep = {};
  function push(o) { window.dataLayer = window.dataLayer || []; window.dataLayer.push(o); }
  function stepEvent() {
    if (S.done || S.wait || seenStep[S.step]) return;
    seenStep[S.step] = 1;
    push({ event: 'pfb_step', pfb_step: S.step, pfb_step_name: STEPS[S.step], pfb_service: S.svc ? svc().n : '', pfb_staff: S.staff && S.staff !== 'any' ? person(S.staff).n : (S.staff ? 'any' : '') });
  }

  /* One event for Tag Manager per booking: event "pfb_booking" with service, specialist and price. */
  function track(r) {
    window.dataLayer = window.dataLayer || [];
    // A moved time is not a new client: it must not count as a conversion.
    if (r.moved) { window.dataLayer.push({ event: 'pfb_move', pfb_service: r.service, pfb_staff: r.staff }); return; }
    window.dataLayer.push({ event: 'pfb_booking', pfb_service: r.service, pfb_staff: r.staff, value: r.value, currency: 'EUR' });
  }

  function submit() {
    if (S.busy) return;
    var e = {}, ph = S.phone.replace(/[\s\-()\/]/g, '');
    if (S.name.trim().length < 3) e.name = 'Напишете име и фамилия.';
    if (!/^(\+359|00359|0)8[789]\d{7}$/.test(ph) && !/^(\+|00)(?!359)[1-9]\d{6,14}$/.test(ph)) e.phone = 'Проверете телефона, напр. 0884 025 333 или +44 7700 900123.';
    if (S.email && !/^\S+@\S+\.\S+$/.test(S.email)) e.email = 'Проверете имейла или го оставете празен.';
    if (!S.agree) e.agree = 'Нужно е съгласие, за да запазим часа.';
    if (S.news && !S.email.trim()) e.news = 'Попълнете имейл, за да получавате новините.';
    S.errors = e; S.error = '';
    if (Object.keys(e).length) { render(); return; }
    S.busy = true; render();
    fetch(api('book'), {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ service: S.svc, staff: who(), date: S.date, time: S.time, name: S.name, phone: S.phone, email: S.email, note: svc() && svc().q ? S.note : '', areas: asksArea() && S.area ? [S.area] : [], pkg: S.pkg, agree: S.agree, news: S.news, move: S.move, website: ($('ws') || {}).value || '' })
    }).then(function (r) { return r.json().then(function (j) { return { st: r.status, j: j }; }); })
      .then(function (x) {
        S.busy = false;
        if (x.j.ok) {
          x.j.mailed = !!S.email; if (S.move) { S.move = ''; try { history.replaceState(null, '', location.pathname + location.search); } catch (err) { /* ignore */ } }
          if (C.thanks && !x.j.moved) {
            // Separate "thank you" page: its address is what Analytics, Meta and Google Ads count.
            try { sessionStorage.setItem('pfb_done', JSON.stringify(x.j)); location.href = C.thanks; return; } catch (err) { /* private mode: show it here */ }
          }
          S.done = x.j; track(x.j); render(); top(); return;
        }
        if (x.j.errors && x.j.errors.time) { S.errors = { time: x.j.errors.time }; S.time = null; S.step = 3; PRE = null; load(true); top(); return; }
        if (x.j.errors) { S.errors = x.j.errors; render(); return; }
        S.error = x.j.error || 'Часът не можа да се запише.'; render();
      })
      .catch(function () { S.busy = false; S.error = 'Няма връзка. Проверете интернета и опитайте пак, или се обадете на'; render(); });
  }

  function earlier(b) {
    b.disabled = true;
    fetch(api('wait-booked'), { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ wt: S.done.wt }) })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        $('earl').innerHTML = j.ok ? '<span>Готово. ' + (S.done.mailed ? 'Ще ви изпратим имейл' : 'Ще ви пишем') + ', ако се освободи по-ранен час.</span>' : '<span>' + esc(j.error || 'Не успяхме.') + '</span>';
        S.done.wt = '';
        if (C.doneOnly) { try { sessionStorage.setItem('pfb_done', JSON.stringify(S.done)); } catch (err) { /* ignore */ } }
      })
      .catch(function () { b.disabled = false; });
  }

  /* Link from a waiting-list email: #pfb=service.staff.Y-m-d.HHMM opens the form on that time. */
  function fromLink() {
    var mv = /#pfbmove=([A-Za-z0-9]+)\.([\w-]+)\.([\w-]+)/.exec(location.hash);
    if (mv && ALL.some(function (x) { return x.id === mv[2]; })) {
      S.move = mv[1]; S.svc = mv[2];
      if (staffFor(S.svc).some(function (p) { return p.id === mv[3]; })) { S.staff = mv[3]; S.step = 3; } else S.step = 2;
      load();
      setTimeout(function () { host.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 300);
      return true;
    }
    // Link from the email after a rehabilitation visit: #pfbnext=service.staff opens the free times of the same specialist.
    var nx = /#pfbnext=([\w-]+)\.([\w-]+)/.exec(location.hash);
    if (nx && ALL.some(function (x) { return x.id === nx[1]; })) {
      S.svc = nx[1];
      if (staffFor(S.svc).some(function (p) { return p.id === nx[2]; })) { S.staff = nx[2]; S.step = 3; } else S.step = 2;
      load();
      setTimeout(function () { host.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 300);
      return true;
    }
    var m = /#pfb=([\w-]+)\.([\w-]+)\.(\d{4}-\d{2}-\d{2})\.(\d{2})(\d{2})/.exec(location.hash);
    if (!m || !ALL.some(function (x) { return x.id === m[1]; })) return false;
    S.svc = m[1];
    if (m[2] !== 'any' && !staffFor(S.svc).some(function (p) { return p.id === m[2]; })) return false;
    S.staff = m[2]; S.date = m[3]; S.time = m[4] + ':' + m[5]; S.step = 3;
    load();
    setTimeout(function () { host.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 300);
    return true;
  }

  root.addEventListener('keydown', function (e) { if (e.key === 'Escape' && S.pop) { S.pop = null; render(); } });

  root.addEventListener('click', function (e) {
    var b = e.target.closest('button,[data-pop-close]'); if (!b || b.disabled) return;
    var d = b.dataset;
    if ('zone' in d) {
      S.area = S.area === d.zone ? '' : d.zone;
      if (S.staff && S.staff !== 'any' && !staffFor(S.svc).some(function (p) { return p.id === S.staff; })) S.staff = null;
      push({ event: 'pfb_area', pfb_area: S.area || 'друго' });
      load(); return;
    }
    if (d.cat) { if (!S.cat) mark(1.5); S.cat = d.cat; render(); top(); }
    else if ('cats' in d) { goBack(1, true); }
    else if (d.svc) { if (S.svc !== d.svc) { S.svc = d.svc; S.staff = null; S.time = null; S.date = null; load(); } go(2); }
    else if (d.alt) {
      var o = shorter();
      if (!o || o.svc.id !== d.alt) { render(); return; }
      push({ event: 'pfb_shorter', pfb_from: S.svc, pfb_to: o.svc.id });
      S.svc = o.svc.id; S.staff = o.staff; S.date = o.day; S.time = o.time; S.data = o.data; S.errors = {}; S.browse = 0; go(3);
    }
    else if (d.staff) { if (S.staff !== d.staff) { S.time = null; S.browse = 0; } S.staff = d.staff; if (!S.date || !times(S.staff, S.date).length) S.date = firstDay(S.staff); S.errors = {}; go(3); }
    else if (d.noday) { S.pop = d.noday; S.browse++; render(); var pb = root.querySelector('.pop .go'); if (pb) pb.focus(); }
    else if ('popClose' in d) { S.pop = null; render(); }
    else if (d.day) { S.date = d.day; S.time = null; S.errors = {}; S.browse++; render(); }
    else if (d.time) { S.time = d.time; S.errors = {}; S.browse++; if (window.innerWidth <= 820 && S.staff !== 'any') go(4); else { render(); var pk = root.querySelector('.picked'); if (pk && pk.scrollIntoView) pk.scrollIntoView({ behavior: 'smooth', block: 'center' }); } }
    else if ('retry' in d) { load(true); }
    else if ('wait' in d) { S.pop = null; if (d.until) S.wUntil = d.until; S.wait = true; S.waitDone = false; S.errors = {}; S.error = ''; render(); top(); }
    else if (d.staffWait) { S.staff = d.staffWait; S.time = null; S.date = null; S.step = 3; S.wait = true; S.waitDone = false; S.errors = {}; S.error = ''; render(); top(); }
    else if ('wback' in d) { S.wait = false; S.errors = {}; S.error = ''; render(); top(); }
    else if ('earlier' in d) { earlier(b); }
    else if ('back' in d) { S.error = ''; goBack(S.step - 1); }
    else if (d.goto) { S.error = ''; goBack(+d.goto); }
    else if ('reset' in d) { reset(); }
    else if ('next' in d) { if (S.step < 4) go(S.step + 1); else submit(); }
  });

  function reset() { PRE = null; prefetch(); HIST = []; S.cat = null; S.step = 1; S.svc = S.staff = S.date = S.time = S.done = null; S.pkg = false; S.note = ''; S.area = ''; S.data = null; render(); top(); }

  if (C.doneOnly) {
    var saved = null;
    try { saved = JSON.parse(sessionStorage.getItem('pfb_done') || 'null'); } catch (err) { saved = null; }
    root.innerHTML = '<style id="pfb-hide">:host{visibility:hidden}</style><link rel="stylesheet" href="' + C.css + '"><div class="wrap one"><section class="panel" id="main"></section></div>';
    if (saved) {
      S.done = saved; $('main').innerHTML = vDone();
      if (!saved.tracked) { track(saved); saved.tracked = true; try { sessionStorage.setItem('pfb_done', JSON.stringify(saved)); } catch (err) { /* ignore */ } }
    } else {
      $('main').innerHTML = '<div class="view ok"><h2>Благодарим ви!</h2><p>Ако сте записали час, ще ви пишем във Viber в деня преди него.</p>' + (C.book ? '<a class="back" href="' + esc(C.book) + '">Запази час</a>' : '') + '</div>';
    }
  } else if (!fromLink()) { render(); prefetch(); }
  HIST0 = S.step || 1;

  /* Themes often pin their own bar to the bottom of the phone screen (menu, cart, "back to top").
     Sit our bar just above any full-width one, and hide small floating buttons that would cover ours. */
  var pinned = [];
  function scan() {
    pinned = [].filter.call(document.body.querySelectorAll('*'), function (e) {
      if (e === host || host.contains(e) || e.contains(host)) return false;
      var p = getComputedStyle(e).position;
      return p === 'fixed' || p === 'sticky';
    });
    place();
  }
  function place() {
    var bar = $('mbar'), vh = window.innerHeight, vw = window.innerWidth, lift = 0;
    if (!bar || !pinned) return;
    if (getComputedStyle(bar).display === 'none') {
      // No bar: give back the theme's floating buttons we moved out of its way, and the space under the form.
      pinned.forEach(function (e) { if (e.hasAttribute('data-pfb-hid')) { e.removeAttribute('data-pfb-hid'); e.style.visibility = ''; } });
      root.querySelector('.wrap').style.paddingBottom = '';
      return;
    }
    pinned.forEach(function (e) {
      if (e.style.visibility === 'hidden' && e.hasAttribute('data-pfb-hid')) return;
      var r = e.getBoundingClientRect();
      if (r.height && r.width >= vw * 0.6 && r.bottom >= vh - 2 && r.top > vh / 2 && getComputedStyle(e).visibility !== 'hidden') lift = Math.max(lift, vh - r.top);
    });
    bar.style.bottom = lift + 'px';
    root.querySelector('.wrap').style.paddingBottom = (90 + lift) + 'px';
    var b = bar.getBoundingClientRect();
    pinned.forEach(function (e) {
      var r = e.getBoundingClientRect(), small = r.width < vw * 0.6;
      if (!small) return;
      var hit = r.width && r.bottom > b.top && r.top < b.bottom && r.right > b.left && r.left < b.right;
      if (hit && !e.hasAttribute('data-pfb-hid')) { e.setAttribute('data-pfb-hid', ''); e.style.visibility = 'hidden'; }
    });
  }
  window.addEventListener('load', scan);
  window.addEventListener('resize', place);
  window.addEventListener('scroll', place, { passive: true });
  setTimeout(scan, 1500);
  scan();
})();
