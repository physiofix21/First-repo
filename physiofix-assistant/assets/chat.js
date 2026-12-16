/* PhysioFix асистент – floating chat with buttons; free text goes to AI only if it is on.
   Lives in a shadow root so the theme cannot change it. */
(function () {
	'use strict';
	if (!window.PFA || document.getElementById('pfa-host')) { return; }
	var C = window.PFA;
	var KEY = 'pfa_chat_v2';

	var css = ':host{all:initial;--ink:#1c2a20;--mute:#5d6b61;--line:#dfe6df;--green:#16351F;--green2:#2f5d3c;--soft:#e8f1ea;--or:#EB6F04;font:15px/1.45 Roboto,system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--ink)}' +
		'*{box-sizing:border-box}' +
		'.btn{position:fixed;right:18px;bottom:18px;z-index:2147483000;display:flex;align-items:center;gap:8px;border:0;border-radius:999px;background:var(--green);color:#fff;padding:12px 18px;font:600 15px/1 inherit;font-family:inherit;cursor:pointer;box-shadow:0 6px 20px rgba(0,0,0,.2)}' +
		'.btn svg{width:20px;height:20px}' +
		'.box{position:fixed;right:18px;bottom:78px;z-index:2147483000;width:min(380px,calc(100vw - 24px));height:min(580px,calc(100vh - 110px));background:#fff;border:1px solid var(--line);border-radius:18px;box-shadow:0 12px 40px rgba(0,0,0,.22);display:none;flex-direction:column;overflow:hidden}' +
		'.box.open{display:flex}' +
		'.top{background:var(--green);color:#fff;padding:12px 14px;display:flex;justify-content:space-between;align-items:center}' +
		'.top b{font-size:15px}.top small{display:block;opacity:.8;font-size:12px}' +
		'.x{background:none;border:0;color:#fff;font-size:22px;cursor:pointer;line-height:1}' +
		'.log{flex:1;overflow-y:auto;padding:12px;background:#f4f6f2}' +
		'.m{max-width:88%;padding:9px 12px;border-radius:14px;margin:0 0 8px;white-space:pre-wrap;word-wrap:break-word}' +
		'.a{background:#fff;border:1px solid var(--line);border-bottom-left-radius:4px}' +
		'.u{background:var(--soft);margin-left:auto;border-bottom-right-radius:4px}' +
		'.m a{color:var(--green2);font-weight:700}' +
		'.dots{color:var(--mute);font-style:italic}' +
		'.quick{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}' +
		'.quick button{border:1px solid var(--line);background:#fff;border-radius:999px;padding:7px 11px;font:13.5px/1.2 inherit;font-family:inherit;cursor:pointer;color:var(--ink)}' +
		'.quick button.main{background:var(--or);border-color:var(--or);color:#fff;font-weight:700}' +
		'.quick button:hover{border-color:var(--green2)}' +
		'.cb{background:#fff;border:1px solid var(--line);border-radius:14px;padding:10px 12px;margin:0 0 10px;display:grid;gap:7px}' +
		'.cb input,.cb select{width:100%;border:1px solid var(--line);border-radius:9px;padding:8px 9px;font:14px/1.3 inherit;font-family:inherit;background:#fff;color:var(--ink)}' +
		'.cb small{color:var(--mute);font-size:11.5px}' +
		'.cb button{border:0;border-radius:10px;background:var(--or);color:#fff;font-weight:700;padding:9px;cursor:pointer;font-family:inherit}' +
		'.hp{position:absolute;left:-9999px}' +
		'form.ask{display:flex;gap:6px;padding:10px;border-top:1px solid var(--line)}' +
		'form.ask textarea{flex:1;resize:none;border:1px solid var(--line);border-radius:12px;padding:9px 10px;font:15px/1.35 inherit;font-family:inherit;height:42px}' +
		'form.ask button{border:0;border-radius:12px;background:var(--or);color:#fff;font-weight:700;padding:0 14px;cursor:pointer}' +
		'form.ask button:disabled{opacity:.5}' +
		'.note{font-size:11.5px;color:var(--mute);padding:0 12px 10px}.note a{color:var(--mute)}';

	var host = document.createElement('div');
	host.id = 'pfa-host';
	document.body.appendChild(host);
	var root = host.attachShadow({ mode: 'open' });
	root.innerHTML = '<style>' + css + '</style>' +
		'<button class="btn" type="button" aria-expanded="false"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/></svg>Въпрос?</button>' +
		'<div class="box" role="dialog" aria-label="Асистент на PhysioFix">' +
		'<div class="top"><div><b>Асистент на PhysioFix</b><small>Отговаря веднага, и вечер</small></div><button class="x" type="button" aria-label="Затвори">×</button></div>' +
		'<div class="log" aria-live="polite"></div>' +
		(C.ai ? '<form class="ask"><textarea maxlength="800" placeholder="Или напишете въпрос…" aria-label="Въпрос"></textarea><button type="submit">Изпрати</button></form>' : '') +
		'<div class="note"></div></div>';

	var $ = function (s) { return root.querySelector(s); };
	var btn = $('.btn'), box = $('.box'), log = $('.log'), form = $('form.ask'), ta = $('form.ask textarea'), send = $('form.ask button');

	var note = $('.note');
	note.textContent = C.note + ' ';
	if (C.privacy) {
		var pa = document.createElement('a');
		pa.href = C.privacy; pa.target = '_blank'; pa.rel = 'noopener'; pa.textContent = 'Поверителност';
		note.appendChild(pa);
	}

	function track(ev, extra) {
		if (window.dataLayer) { var o = { event: ev }; for (var k in extra || {}) { o[k] = extra[k]; } window.dataLayer.push(o); }
	}

	/* Text only: http(s) links and phone numbers become clickable, nothing else is HTML. */
	function render(el, text) {
		var re = /(https?:\/\/[^\s<>"')]+)|((?:\+359|0)[\s-]?8\d{2}[\s-]?\d{3}[\s-]?\d{3})/g, last = 0, m;
		while ((m = re.exec(text))) {
			el.appendChild(document.createTextNode(text.slice(last, m.index)));
			var a = document.createElement('a');
			if (m[1]) {
				var url = m[1].replace(/[.,;:!?]+$/, '');
				re.lastIndex = m.index + url.length;
				a.href = url; a.target = '_blank'; a.rel = 'noopener'; a.textContent = url.indexOf(C.booking) === 0 ? 'Запишете час онлайн' : url;
			} else {
				a.href = 'tel:' + m[2].replace(/[\s-]/g, ''); a.textContent = m[2];
			}
			el.appendChild(a);
			last = re.lastIndex;
		}
		el.appendChild(document.createTextNode(text.slice(last)));
	}

	function bubble(role, text) {
		var d = document.createElement('div');
		d.className = 'm ' + (role === 'user' ? 'u' : 'a');
		render(d, text);
		log.appendChild(d);
		log.scrollTop = log.scrollHeight;
		return d;
	}

	/* What is shown (all of it) and what AI gets (only free-text questions and their answers). */
	var shown = [], ai = [];
	try { var saved = JSON.parse(sessionStorage.getItem(KEY) || '{}'); shown = saved.shown || []; ai = saved.ai || []; } catch (e) { shown = []; ai = []; }
	function save() { try { sessionStorage.setItem(KEY, JSON.stringify({ shown: shown.slice(-30), ai: ai.slice(-12) })); } catch (e) {} }
	function say(role, text) { shown.push({ role: role, text: text }); save(); return bubble(role, text); }

	function buttons(list) {
		var old = root.querySelectorAll('.quick');
		for (var i = 0; i < old.length; i++) { old[i].remove(); }
		var q = document.createElement('div');
		q.className = 'quick';
		list.forEach(function (b) {
			var x = document.createElement('button');
			x.type = 'button'; x.textContent = b.label;
			if (b.main) { x.className = 'main'; }
			x.onclick = b.go;
			q.appendChild(x);
		});
		log.appendChild(q);
		log.scrollTop = log.scrollHeight;
	}

	var back = { label: '← Меню', go: function () { menu(); } };

	function answer(label, text, after) {
		say('user', label);
		say('assistant', text);
		track('pfa_button', { pfa_topic: label });
		buttons(after || [book(true), back]);
	}

	function book(main) {
		return {
			label: 'Запиши час онлайн', main: !!main, go: function () {
				track('pfa_book');
				window.location.href = C.booking + (C.booking.indexOf('?') < 0 ? '?' : '&') + 'utm_source=chat';
			}
		};
	}

	function prices() {
		if (!C.prices.length) {
			answer('Цени', 'Цените ще ви каже рецепцията на ' + C.phone + '.');
			return;
		}
		if (C.prices.length === 1) { answer('Цени', C.prices[0].text); return; }
		say('user', 'Цени');
		say('assistant', 'За коя група услуги?');
		buttons(C.prices.map(function (p) {
			return { label: p.label, go: function () { answer(p.label, p.text, [book(true), { label: 'Други цени', go: prices }, back]); } };
		}).concat([back]));
	}

	function callback() {
		say('user', 'Обадете ми се');
		say('assistant', 'Оставете име и телефон и рецепцията ще ви се обади в работно време.');
		var old = root.querySelectorAll('.quick');
		for (var i = 0; i < old.length; i++) { old[i].remove(); }
		var f = document.createElement('form');
		f.className = 'cb';
		var opts = '<option value="">Услуга (по желание)</option>' + C.services.map(function (s) { var o = document.createElement('option'); o.textContent = s; return o.outerHTML; }).join('');
		f.innerHTML = '<input name="name" required maxlength="80" placeholder="Име" autocomplete="name">' +
			'<input name="phone" required maxlength="30" placeholder="Телефон" inputmode="tel" autocomplete="tel">' +
			'<select name="service">' + opts + '</select>' +
			'<input name="when" maxlength="120" placeholder="Удобно време (по желание)">' +
			'<input name="website" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true">' +
			'<small>Не пишете здравна информация. Данните отиват само до рецепцията, за да ви се обадим.</small>' +
			'<button type="submit">Изпрати</button>';
		f.addEventListener('submit', function (e) {
			e.preventDefault();
			var b = f.querySelector('button'); b.disabled = true;
			var data = {};
			['name', 'phone', 'service', 'when', 'website'].forEach(function (k) { data[k] = f.elements[k].value; });
			fetch(C.cb, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) })
				.then(function (r) { return r.json(); })
				.then(function (j) {
					if (j && j.ok) {
						f.remove();
						say('assistant', j.text);
						track('pfa_lead');
						buttons([back]);
					} else {
						b.disabled = false;
						bubble('assistant', (j && j.text) || 'Проверете името и телефона.');
					}
				})
				.catch(function () { b.disabled = false; bubble('assistant', 'Няма връзка. Обадете се на ' + C.phone + '.'); });
		});
		log.appendChild(f);
		f.elements.name.focus();
		log.scrollTop = log.scrollHeight;
	}

	function menu() {
		var list = [book(true), { label: 'Цени', go: prices }];
		C.faq.forEach(function (f) { list.push({ label: f.label, go: function () { answer(f.label, f.text); } }); });
		list.push({ label: 'Обадете ми се', go: callback });
		buttons(list);
	}

	bubble('assistant', C.hello);
	shown.forEach(function (m) { bubble(m.role, m.text); });
	menu();

	var busy = false;
	function ask(text) {
		text = (text || '').trim();
		if (!text || busy) { return; }
		busy = true; send.disabled = true;
		ai.push({ role: 'user', text: text });
		say('user', text);
		var wait = bubble('assistant', 'Пиша…');
		wait.classList.add('dots');
		fetch(C.api, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ messages: ai.slice(-12) })
		}).then(function (r) { return r.json(); }).then(function (j) {
			var t = (j && j.text) || 'Нещо се обърка. Опитайте отново.';
			wait.remove();
			say('assistant', t);
			ai.push({ role: 'assistant', text: t });
			save();
			track(j && j.lead ? 'pfa_lead' : 'pfa_message');
			menu();
		}).catch(function () {
			wait.remove();
			bubble('assistant', 'Няма връзка. Опитайте отново след малко.');
			ai.pop(); shown.pop(); save();
		}).then(function () { busy = false; send.disabled = false; });
	}

	if (form) {
		form.addEventListener('submit', function (e) { e.preventDefault(); var t = ta.value; ta.value = ''; ask(t); });
		ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit')); } });
	}
	function toggle(open) {
		box.classList.toggle('open', open);
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
		if (open) { log.scrollTop = log.scrollHeight; track('pfa_open'); }
	}
	btn.addEventListener('click', function () { toggle(!box.classList.contains('open')); });
	$('.x').addEventListener('click', function () { toggle(false); });
})();
