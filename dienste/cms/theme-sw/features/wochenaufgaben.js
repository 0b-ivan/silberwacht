/* Silberwacht – Wochenaufgaben: Filter Im Spiel/Website, Belohnung abholen ohne Neuladen (ohne JavaScript schickt der Knopf ein normales Formular) */
(function () {
	'use strict';
	var page = document.querySelector('.sw-wa');
	if (!page) return;

	// Filter: Alle · Im Spiel · Auf der Website (wirkt auf Karten, Ausblick und Rückblick über data-ort)
	var bar = page.querySelector('.sw-wa-filter');
	if (bar) {
		bar.hidden = false;
		bar.addEventListener('click', function (ev) {
			var b = ev.target.closest && ev.target.closest('[data-wa-f]');
			if (!b) return;
			page.setAttribute('data-f', b.getAttribute('data-wa-f'));
			bar.querySelectorAll('[data-wa-f]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
		});
	}

	var root = page.hasAttribute('data-rest') ? page : null;
	if (!root || !window.fetch || !window.FormData) return;
	var rest = root.getAttribute('data-rest');
	var nonce = root.getAttribute('data-nonce') || '';
	var still = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
	var fmt = window.Intl ? new Intl.NumberFormat('de-DE') : null;

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text != null) e.textContent = text;
		return e;
	}

	// Münzen und „+15 Ruhm“ steigen dort auf, wo der Knopf war
	function burst(item, x, y, ruhm) {
		if (still) return;
		var b = el('span', 'sw-wa-burst');
		b.setAttribute('aria-hidden', 'true');
		b.style.left = x + 'px';
		b.style.top = y + 'px';
		b.appendChild(el('b', '', '+' + ruhm + ' Ruhm'));
		for (var i = 0; i < 9; i++) {
			var c = el('i');
			var a = (-160 + i * 17.5 + (Math.random() * 10 - 5)) * Math.PI / 180;
			var r = 34 + Math.random() * 30;
			c.style.setProperty('--dx', Math.round(Math.cos(a) * r) + 'px');
			c.style.setProperty('--dy', Math.round(Math.sin(a) * r) + 'px');
			c.style.animationDelay = Math.round(Math.random() * 120) + 'ms';
			b.appendChild(c);
		}
		item.appendChild(b);
		setTimeout(function () { b.remove(); }, 1800);
	}

	// Guthaben oben rechts („40 Ruhm“) hochzählen
	function bump(j) {
		var a = document.querySelector('.sw-ruhm-chip, .sw-account a[title="Dein Guthaben"]'); // Ruhm-Plakette im Kopf (seit dem Rebrush .sw-ruhm-chip)
		if (!a || typeof j.stand_n !== 'number' || !j.stand) return;
		var to = j.stand_n, from = to - (+j.ruhm || 0), end = j.stand;
		var show = function (n) { a.textContent = fmt ? end.replace(/\d[\d.]*/, fmt.format(n)) : end; };
		a.classList.remove('sw-wa-bump');
		void a.offsetWidth;
		a.classList.add('sw-wa-bump');
		if (still || !fmt || from >= to) { a.textContent = end; return; }
		var t0 = null, dur = 900;
		(function step(t) {
			if (t0 === null) t0 = t;
			var p = Math.min(1, (t - t0) / dur);
			show(Math.round(from + (to - from) * (1 - Math.pow(1 - p, 3))));
			if (p < 1) requestAnimationFrame(step); else a.textContent = end;
		})(performance.now());
	}

	// Leiste „Dein Stand“: Punkt füllen, abgeholt hoch- und wartend runterzählen
	function stand(item, ruhm) {
		var pip = item.id ? root.querySelector('[data-pip="' + item.id + '"]') : null;
		if (pip) { pip.classList.remove('is-done', 'is-open'); pip.classList.add('is-claimed'); }
		if (item.closest('.sw-wa-past')) return;
		var ab = root.querySelector('[data-wa-ab]'), of = root.querySelector('[data-wa-offen]');
		if (ab) {
			var a = (+ab.getAttribute('data-wa-ab') || 0) + (+ruhm || 0);
			ab.setAttribute('data-wa-ab', a);
			ab.textContent = a + ' Ruhm';
		}
		if (of) {
			var o = Math.max(0, (+of.getAttribute('data-wa-offen') || 0) - (+ruhm || 0));
			of.setAttribute('data-wa-offen', o);
			of.textContent = o + ' Ruhm';
			if (!o && of.parentNode) of.parentNode.hidden = true;
		}
	}

	// Hinweis „Aus der letzten Woche wartet noch …“ nachziehen
	function wait(item, ruhm) {
		if (!item.closest('.sw-wa-past')) return;
		var w = root.querySelector('.sw-wa-wait[data-ruhm]');
		if (!w) return;
		var left = (+w.getAttribute('data-ruhm') || 0) - (+ruhm || 0);
		if (left <= 0) { w.remove(); return; }
		w.setAttribute('data-ruhm', left);
		var s = w.querySelector('strong');
		if (s) s.textContent = '+' + left + ' Ruhm';
	}

	function settle(item, form, label, cls) {
		var p = el('p', 'sw-wa-got' + (cls ? ' ' + cls : ''), label);
		form.replaceWith(p);
		item.classList.remove('is-claimable');
		return p;
	}

	root.addEventListener('submit', function (ev) {
		var form = ev.target.closest && ev.target.closest('form.sw-wa-claim');
		if (!form) return;
		ev.preventDefault();
		var btn = form.querySelector('button');
		if (!btn || btn.disabled) return;
		var item = form.closest('[data-wa]') || form.parentNode;
		var msg = item.querySelector('.sw-wa-msg');
		var ir = item.getBoundingClientRect(), br = btn.getBoundingClientRect();
		var x = br.left - ir.left + br.width / 2, y = br.top - ir.top + br.height / 2;
		btn.disabled = true;
		btn.setAttribute('aria-busy', 'true');
		if (msg) { msg.textContent = ''; msg.classList.remove('is-bad'); }

		fetch(rest, { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce }, body: new FormData(form) })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (!j || typeof j !== 'object') throw new Error('leer');
				var rb = form.querySelector('b');
				var own = rb ? +rb.textContent.replace(/\D/g, '') || 0 : 0;
				if (j.ok) {
					settle(item, form, '✔ Abgeholt · +' + (j.ruhm || own) + ' Ruhm');
					item.classList.add('is-claimed');
					if (msg) {
						msg.textContent = j.text || '';
						msg.classList.toggle('is-sr', j.code === 'ok'); // sichtbar steht schon „✔ Abgeholt“
					}
					try {
						if (j.code === 'ok') {
							item.classList.remove('is-fresh');
							void item.offsetWidth;
							item.classList.add('is-fresh');
							burst(item, x, y, j.ruhm || own);
							bump(j);
						}
						wait(item, j.ruhm || own);
						stand(item, j.code === 'ok' ? (j.ruhm || own) : 0);
					} catch (e) { /* nur Schmuck */ }
					return;
				}
				if (j.code === 'verfallen') {
					settle(item, form, 'Verfallen · nicht rechtzeitig abgeholt', 'is-lost');
					try { wait(item, own); } catch (e) { /* nur Schmuck */ }
				} else {
					btn.disabled = false;
					btn.removeAttribute('aria-busy');
				}
				if (msg) {
					msg.textContent = j.text || 'Das hat nicht geklappt. Lad die Seite neu und versuch es noch einmal.';
					msg.classList.add('is-bad');
				}
			})
			.catch(function () { form.submit(); }); // keine Verbindung oder keine JSON-Antwort: normal abschicken
	});
})();
