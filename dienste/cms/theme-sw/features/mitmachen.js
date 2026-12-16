/* Silberwacht – Mitmachen: Fest-Aktionen (Glücksrad, Adventskalender, Eiersuche, Süßes oder Saures, Festtags-Gruß) */
(function () {
	'use strict';
	var C = window.SW_FA || {};
	if (!C.rest) return;

	function post(body) {
		return fetch(C.rest, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': C.nonce },
			body: JSON.stringify(body)
		}).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (j) {
				if (!j || typeof j !== 'object') j = {};
				if (!j.text) j.text = j.message || 'Das hat leider nicht geklappt. Lade die Seite neu und versuch es noch einmal.';
				return j;
			});
		}).catch(function () { return { ok: false, text: 'Keine Verbindung zur Website.' }; });
	}
	function say(box, text, good) {
		var m = box && box.querySelector('.sw-fa-msg');
		if (m) { m.textContent = text; m.classList.toggle('is-good', !!good); }
	}
	function toast(text, good) {
		var t = document.createElement('div');
		t.className = 'sw-fa-toast' + (good ? ' is-good' : '');
		t.setAttribute('role', 'status');
		t.textContent = text;
		document.body.appendChild(t);
		setTimeout(function () { t.classList.add('is-gone'); }, 4500);
		setTimeout(function () { t.remove(); }, 5200);
	}

	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-fa]');
		if (!btn || btn.disabled) return;
		var box = btn.closest('.sw-fa');
		var kind = btn.getAttribute('data-fa');
		var fest = box ? box.getAttribute('data-fest') : '';
		btn.disabled = true;

		if (kind === 'rad') {
			var spin = box.querySelector('.sw-fa-spin');
			say(box, 'Das Rad dreht sich …');
			post({ aktion: 'rad', fest: fest }).then(function (j) {
				if (typeof j.feld !== 'number') { say(box, j.text); btn.disabled = !!j.done ? true : false; return; }
				var jitter = Math.round((Math.random() - 0.5) * 36);
				var cur = +spin.getAttribute('data-deg') || 0;
				var deg = cur - (cur % 360) + 360 * 6 + (360 - (j.feld * 60 + 30)) + jitter;
				spin.setAttribute('data-deg', deg);
				spin.style.transition = 'transform 4.2s cubic-bezier(.15,.7,.12,1)';
				spin.style.transform = 'rotate(' + deg + 'deg)';
				setTimeout(function () {
					say(box, j.text, j.wert > 0);
					btn.textContent = j.probe ? 'Nochmal (Probe)' : 'Morgen wieder';
					btn.disabled = !j.probe;
				}, 4400);
			});
			return;
		}
		if (kind === 'advent') {
			post({ aktion: 'advent', fest: fest, tag: +btn.getAttribute('data-tag') }).then(function (j) {
				say(box, j.text, j.ok);
				if (j.ok) {
					btn.classList.remove('is-today'); btn.classList.add('is-open');
					var em = btn.querySelector('em'); if (em) em.textContent = '+' + j.wert;
					if (j.probe) btn.disabled = false;
				} else { btn.disabled = !!j.done; }
			});
			return;
		}
		if (kind === 'ei') {
			btn.classList.add('is-found');
			post({ aktion: 'ei', fest: fest || btn.getAttribute('data-fest'), ei: +btn.getAttribute('data-ei') }).then(function (j) {
				toast(j.text, j.ok);
				setTimeout(function () { btn.remove(); }, 600);
			});
			return;
		}
		if (kind === 'sos' || kind === 'gruss') {
			say(box, kind === 'sos' ? 'Du klopfst … die Tür knarrt …' : '…');
			post({ aktion: kind, fest: fest }).then(function (j) {
				setTimeout(function () {
					say(box, j.text, j.ok && j.art !== 'saures');
					if (j.art === 'saures') document.body.classList.add('sw-fa-saures');
					btn.disabled = !j.probe;
				}, kind === 'sos' ? 900 : 0);
			});
		}
	});

	// Eier: an ihre (je Tag zufällige) Stelle der Seite setzen
	function placeEggs() {
		var h = Math.max(document.documentElement.scrollHeight, window.innerHeight);
		document.querySelectorAll('.sw-fa-ei').forEach(function (e) {
			var x = +e.getAttribute('data-x') || 50, y = +e.getAttribute('data-y') || 50;
			e.style.left = 'calc(' + x + '% - 14px)';
			e.style.top = Math.round(Math.min(h - 60, Math.max(80, h * y / 100))) + 'px';
			e.setAttribute('data-fa', 'ei');
			e.classList.add('is-placed');
		});
	}
	if (document.readyState === 'complete') placeEggs(); else window.addEventListener('load', placeEggs);
})();
