/* PhysioFix асистент – floating chat. Lives in a shadow root so the theme cannot change it. */
(function () {
	'use strict';
	if (!window.PFA || document.getElementById('pfa-host')) { return; }
	var C = window.PFA;
	var KEY = 'pfa_chat_v1';

	var css = ':host{all:initial;--ink:#1c2a20;--mute:#5d6b61;--line:#dfe6df;--green:#16351F;--green2:#2f5d3c;--soft:#e8f1ea;--or:#EB6F04;font:15px/1.45 Roboto,system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--ink)}' +
		'*{box-sizing:border-box}' +
		'.btn{position:fixed;right:18px;bottom:18px;z-index:2147483000;display:flex;align-items:center;gap:8px;border:0;border-radius:999px;background:var(--green);color:#fff;padding:12px 18px;font:600 15px/1 inherit;font-family:inherit;cursor:pointer;box-shadow:0 6px 20px rgba(0,0,0,.2)}' +
		'.btn svg{width:20px;height:20px}' +
		'.box{position:fixed;right:18px;bottom:78px;z-index:2147483000;width:min(380px,calc(100vw - 24px));height:min(560px,calc(100vh - 110px));background:#fff;border:1px solid var(--line);border-radius:18px;box-shadow:0 12px 40px rgba(0,0,0,.22);display:none;flex-direction:column;overflow:hidden}' +
		'.box.open{display:flex}' +
		'.top{background:var(--green);color:#fff;padding:12px 14px;display:flex;justify-content:space-between;align-items:center}' +
		'.top b{font-size:15px}.top small{display:block;opacity:.8;font-size:12px}' +
		'.x{background:none;border:0;color:#fff;font-size:22px;cursor:pointer;line-height:1}' +
		'.log{flex:1;overflow-y:auto;padding:12px;background:#f4f6f2}' +
		'.m{max-width:85%;padding:9px 12px;border-radius:14px;margin:0 0 8px;white-space:pre-wrap;word-wrap:break-word}' +
		'.a{background:#fff;border:1px solid var(--line);border-bottom-left-radius:4px}' +
		'.u{background:var(--soft);margin-left:auto;border-bottom-right-radius:4px}' +
		'.m a{color:var(--green2);font-weight:700}' +
		'.dots{color:var(--mute);font-style:italic}' +
		'.quick{display:flex;flex-wrap:wrap;gap:6px;padding:0 12px 8px;background:#f4f6f2}' +
		'.quick button{border:1px solid var(--line);background:#fff;border-radius:999px;padding:6px 10px;font:13px/1.2 inherit;font-family:inherit;cursor:pointer;color:var(--ink)}' +
		'form{display:flex;gap:6px;padding:10px;border-top:1px solid var(--line)}' +
		'textarea{flex:1;resize:none;border:1px solid var(--line);border-radius:12px;padding:9px 10px;font:15px/1.35 inherit;font-family:inherit;height:42px;max-height:96px}' +
		'form button{border:0;border-radius:12px;background:var(--or);color:#fff;font-weight:700;padding:0 14px;cursor:pointer}' +
		'form button:disabled{opacity:.5}' +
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
		'<div class="quick"></div>' +
		'<form><textarea maxlength="800" placeholder="Напишете въпрос…" aria-label="Въпрос"></textarea><button type="submit">Изпрати</button></form>' +
		'<div class="note"></div></div>';

	var $ = function (s) { return root.querySelector(s); };
	var btn = $('.btn'), box = $('.box'), log = $('.log'), form = $('form'), ta = $('textarea'), send = $('form button'), quick = $('.quick');

	var note = $('.note');
	note.textContent = C.note + ' ';
	if (C.privacy) {
		var pa = document.createElement('a');
		pa.href = C.privacy; pa.target = '_blank'; pa.rel = 'noopener'; pa.textContent = 'Поверителност';
		note.appendChild(pa);
	}

	var msgs = [];
	try { msgs = JSON.parse(sessionStorage.getItem(KEY) || '[]') || []; } catch (e) { msgs = []; }

	/* Text only: links to http(s) addresses and phone numbers are made clickable, nothing else is HTML. */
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

	function add(role, text) {
		var d = document.createElement('div');
		d.className = 'm ' + (role === 'user' ? 'u' : 'a');
		render(d, text);
		log.appendChild(d);
		log.scrollTop = log.scrollHeight;
		return d;
	}

	function save() { try { sessionStorage.setItem(KEY, JSON.stringify(msgs.slice(-12))); } catch (e) {} }

	function showQuick() {
		quick.innerHTML = '';
		if (msgs.length) { return; }
		['Колко струва рехабилитация?', 'Идвате ли по домовете?', 'Как да запиша час?'].forEach(function (q) {
			var b = document.createElement('button');
			b.type = 'button'; b.textContent = q;
			b.onclick = function () { ask(q); };
			quick.appendChild(b);
		});
	}

	add('assistant', C.hello);
	msgs.forEach(function (m) { add(m.role, m.text); });
	showQuick();

	var busy = false;
	function ask(text) {
		text = (text || '').trim();
		if (!text || busy) { return; }
		busy = true; send.disabled = true;
		msgs.push({ role: 'user', text: text });
		add('user', text);
		showQuick();
		save();
		var wait = add('assistant', 'Пиша…');
		wait.classList.add('dots');
		fetch(C.api, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ messages: msgs.slice(-12) })
		}).then(function (r) { return r.json(); }).then(function (j) {
			var t = (j && j.text) || 'Нещо се обърка. Опитайте отново.';
			wait.remove();
			add('assistant', t);
			msgs.push({ role: 'assistant', text: t });
			save();
			if (window.dataLayer) { window.dataLayer.push({ event: j && j.lead ? 'pfa_lead' : 'pfa_message' }); }
		}).catch(function () {
			wait.remove();
			add('assistant', 'Няма връзка. Опитайте отново след малко.');
			msgs.pop();
			save();
		}).then(function () { busy = false; send.disabled = false; ta.focus(); });
	}

	form.addEventListener('submit', function (e) { e.preventDefault(); var t = ta.value; ta.value = ''; ask(t); });
	ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit')); } });
	function toggle(open) {
		box.classList.toggle('open', open);
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
		if (open) { ta.focus(); if (window.dataLayer) { window.dataLayer.push({ event: 'pfa_open' }); } }
	}
	btn.addEventListener('click', function () { toggle(!box.classList.contains('open')); });
	$('.x').addEventListener('click', function () { toggle(false); });
})();
