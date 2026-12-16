/* Silberwacht – „Meine Meldungen“ (features/aufgaben.php): eigene Meldungen aus dem Spiel mit Stand, Bilder anhängen, nachtragen.
 * SW-247: Abgeschlossene Meldungen (erledigt / nicht umgesetzt) stehen zugeklappt im Archiv, nur zum Lesen. */
(function () {
	'use strict';
	var root = document.querySelector('.sw-mm[data-rest]');
	if (!root || !window.fetch) return;
	var REST = root.getAttribute('data-rest');
	var NONCE = root.getAttribute('data-nonce') || '';
	var list, toastBox, max = 8, aktiv = null;

	function el(tag, attrs, kids) {
		var e = document.createElement(tag);
		if (attrs) for (var k in attrs) {
			if (attrs[k] == null || attrs[k] === false) continue;
			if (k === 'class') e.className = attrs[k];
			else if (k === 'text') e.textContent = attrs[k];
			else if (k.slice(0, 2) === 'on') e.addEventListener(k.slice(2), attrs[k]);
			else e.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
		}
		(kids || []).forEach(function (c) { if (c != null && c !== false) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
		return e;
	}
	function api(path, body, form) {
		var o = { credentials: 'same-origin', headers: { 'X-WP-Nonce': NONCE } };
		if (form) { o.method = 'POST'; o.body = form; }
		else if (body) { o.method = 'POST'; o.headers['Content-Type'] = 'application/json'; o.body = JSON.stringify(body); }
		return fetch(REST + path, o).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (j) {
				if (!r.ok) throw new Error(j && j.message ? j.message : 'Fehler ' + r.status);
				return j;
			});
		});
	}
	function datum(t) { return new Date(t * 1000).toLocaleString('de-DE', { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }); }
	function bild(d) { return d.url + (d.url.indexOf('?') < 0 ? '?' : '&') + '_wpnonce=' + encodeURIComponent(NONCE); }
	function toast(msg, bad) {
		if (!msg) return;
		var t = el('div', { class: 'sw-mm-toast' + (bad ? ' is-bad' : ''), role: bad ? 'alert' : 'status', text: msg });
		toastBox.appendChild(t);
		setTimeout(function () { t.remove(); }, bad ? 7000 : 4000);
	}

	function hochladen(m, files, karte) {
		var bilder = Array.prototype.filter.call(files || [], function (f) { return /^image\//.test(f.type); });
		if (!bilder.length) return toast('Bitte Bilder (jpg, png, webp) wählen.', true);
		var fd = new FormData();
		var stamp = new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-');
		bilder.forEach(function (f, i) { fd.append('datei[]', f, f.name && f.name !== 'image.png' ? f.name : 'screenshot-' + stamp + (i ? '-' + i : '') + '.png'); });
		karte.classList.add('is-busy');
		api('meine/' + m.id + '/datei', null, fd).then(function (j) {
			toast(j.meldung, !j.ok);
			if (j.eintrag) karte.replaceWith(karteBauen(j.eintrag));
		}).catch(function (e) { toast(e.message, true); karte.classList.remove('is-busy'); });
	}

	function karteBauen(m) {
		var picker = el('input', { type: 'file', accept: 'image/png,image/jpeg,image/webp', multiple: true, hidden: true });
		var karte;
		picker.addEventListener('change', function () { hochladen(m, picker.files, karte); });
		var voll = m.bilder.length >= max;
		if (m.archiv) return archivKarte(m);
		var zone = voll ? el('p', { class: 'sw-mm-hint', text: 'Mehr als ' + max + ' Bilder je Meldung gehen nicht.' }) : el('div', {
			class: 'sw-mm-drop', tabindex: '0', role: 'button',
			onclick: function () { picker.click(); },
			onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); picker.click(); } },
			ondragover: function (e) { e.preventDefault(); zone.classList.add('is-over'); },
			ondragleave: function () { zone.classList.remove('is-over'); },
			ondrop: function (e) { e.preventDefault(); zone.classList.remove('is-over'); hochladen(m, e.dataTransfer.files, karte); }
		}, ['📷 Screenshot hierher ziehen, einfügen oder klicken', picker]);
		var nach = el('textarea', { rows: '2', maxlength: '2000', placeholder: 'Etwas nachtragen … (z. B. wann es wieder passiert ist)' });
		var nachKnopf = el('button', { type: 'button', class: 'sw-mm-btn', text: 'Nachtragen', onclick: function () {
			if (!nach.value.trim()) return nach.focus();
			api('meine/' + m.id + '/nachtrag', { text: nach.value }).then(function (j) {
				toast(j.meldung);
				if (j.eintrag) karte.replaceWith(karteBauen(j.eintrag));
			}).catch(function (e) { toast(e.message, true); });
		} });
		karte = el('article', { class: 'sw-mm-karte is-' + m.status, tabindex: '-1', 'data-nr': m.nr,
			onfocusin: function () { aktiv = { m: m, karte: karte }; }, onmouseenter: function () { aktiv = { m: m, karte: karte }; } }, [
			el('header', null, [
				el('span', { class: 'sw-mm-nr', text: m.nr + (m.aufgabe ? ' · ' + m.aufgabe : '') }),
				el('span', { class: 'sw-mm-pill is-' + m.status, text: m.status_text })
			]),
			el('h2', { text: m.titel }),
			el('p', { class: 'sw-mm-meta', text: m.art + (m.bereich ? ' · ' + m.bereich : '') + ' · ' + m.name + ' · ' + datum(m.zeit) }),
			schritte(m.status),
			m.text ? el('details', { class: 'sw-mm-text' }, [el('summary', { text: 'Deine Beschreibung' }), el('div', { text: m.text })]) : null,
			m.nachtraege.length ? el('ul', { class: 'sw-mm-nach' }, m.nachtraege.map(function (n) { return el('li', null, [el('time', { text: datum(n.zeit) }), ' ' + n.text]); })) : null,
			m.bilder.length ? el('div', { class: 'sw-mm-bilder' }, m.bilder.map(function (d) {
				return el('a', { href: bild(d), target: '_blank', rel: 'noopener', title: d.name }, [el('img', { src: bild(d), alt: d.name, loading: 'lazy' })]);
			})) : null,
			el('details', { class: 'sw-mm-ergaenzen' }, [el('summary', { text: '＋ Ergänzen: Screenshot oder Nachtrag' }), zone, el('div', { class: 'sw-mm-row' }, [nach, nachKnopf])])
		]);
		return karte;
	}

	/** Weg der Meldung: Eingegangen → In Arbeit → Wird getestet → Umgesetzt (Geplant zählt als „In Arbeit“-Vorstufe). */
	var SCHRITTE = [['eingang', 'Eingegangen'], ['arbeit', 'In Arbeit'], ['test', 'Wird getestet'], ['live', 'Umgesetzt']];
	function schritte(status) {
		var stufe = { eingang: 0, geplant: 0.5, arbeit: 1, test: 2, live: 3, erledigt: 3 }[status];
		if (stufe == null) return null;
		return el('ol', { class: 'sw-mm-weg', 'aria-label': 'Stand' }, SCHRITTE.map(function (x, i) {
			return el('li', { class: i < stufe ? 'is-fertig' : i === Math.ceil(stufe) && stufe % 1 === 0 ? 'is-jetzt' : i === Math.ceil(stufe) ? 'is-bald' : '' }, [x[1]]);
		}));
	}

	/** Abgeschlossene Meldung: lesen, keine Bilder oder Nachträge mehr. */
	function archivKarte(m) {
		return el('article', { class: 'sw-mm-karte is-archiv is-' + m.status, 'data-nr': m.nr }, [
			el('header', null, [
				el('span', { class: 'sw-mm-nr', text: m.nr + (m.aufgabe ? ' · ' + m.aufgabe : '') }),
				el('span', { class: 'sw-mm-pill is-' + m.status, text: m.status_text })
			]),
			el('h2', { text: m.titel }),
			el('p', { class: 'sw-mm-meta', text: m.art + (m.bereich ? ' · ' + m.bereich : '') + ' · ' + m.name + ' · gemeldet ' + datum(m.zeit)
				+ (m.abgeschlossen ? ' · abgeschlossen ' + datum(m.abgeschlossen) : '') }),
			m.text ? el('details', { class: 'sw-mm-text' }, [el('summary', { text: 'Deine Beschreibung' }), el('div', { text: m.text })]) : null,
			m.nachtraege.length ? el('ul', { class: 'sw-mm-nach' }, m.nachtraege.map(function (n) { return el('li', null, [el('time', { text: datum(n.zeit) }), ' ' + n.text]); })) : null,
			m.bilder.length ? el('div', { class: 'sw-mm-bilder' }, m.bilder.map(function (d) {
				return el('a', { href: bild(d), target: '_blank', rel: 'noopener', title: d.name }, [el('img', { src: bild(d), alt: d.name, loading: 'lazy' })]);
			})) : null,
			el('p', { class: 'sw-mm-hint', text: 'Abgeschlossen. Passiert es wieder, melde es bitte neu im Spiel.' })
		]);
	}

	function laden() {
		api('meine').then(function (j) {
			max = j.max_bilder || max;
			list.textContent = '';
			if (!j.meldungen.length) {
				list.appendChild(el('p', { class: 'sw-mm-leer', text: 'Du hast noch nichts gemeldet. Im Spiel: Hilfe-Fenster (Fragezeichen) → „Fehler melden“ oder „Idee einreichen“, oder /bug und /idee im Chat.' }));
				return;
			}
			var offen = j.meldungen.filter(function (m) { return !m.archiv; });
			var zu = j.meldungen.filter(function (m) { return m.archiv; });
			if (!offen.length) list.appendChild(el('p', { class: 'sw-mm-leer', text: 'Gerade ist nichts offen – alles, was du gemeldet hast, ist abgeschlossen.' }));
			offen.forEach(function (m) { list.appendChild(karteBauen(m)); });
			if (zu.length) {
				var ziel0 = /^#M-(\d+)$/i.exec(location.hash);
				var auf = !!(ziel0 && zu.some(function (m) { return m.nr === 'M-' + ziel0[1]; }));
				list.appendChild(el('details', { class: 'sw-mm-archiv', open: auf ? true : null }, [
					el('summary', { text: 'Archiv – abgeschlossene Meldungen (' + zu.length + ')' }),
					el('div', { class: 'sw-mm-liste' }, zu.map(archivKarte))
				]));
			}
			var ziel = /^#M-(\d+)$/i.exec(location.hash);
			if (ziel) { var k = list.querySelector('[data-nr="M-' + ziel[1] + '"]'); if (k) k.scrollIntoView({ block: 'center' }); }
		}).catch(function (e) { list.textContent = ''; list.appendChild(el('p', { class: 'sw-notice', text: e.message })); });
	}

	// Einfügen aus der Zwischenablage: geht an die Meldung, über der die Maus zuletzt war (sonst an die neueste)
	document.addEventListener('paste', function (e) {
		if (!e.clipboardData) return;
		var files = [];
		Array.prototype.forEach.call(e.clipboardData.items || [], function (it) { if (it.kind === 'file') { var f = it.getAsFile(); if (f) files.push(f); } });
		if (!files.length) return;
		var ziel = aktiv || (function () { var k = list.querySelector('.sw-mm-karte:not(.is-archiv)'); return k ? { karte: k, m: null } : null; })();
		if (!ziel || !ziel.m) return toast('Fahr erst mit der Maus über die Meldung, zu der das Bild gehört.', true);
		e.preventDefault();
		hochladen(ziel.m, files, ziel.karte);
	});

	// Titel in die Seite holen (bündig mit den Karten, ohne Theme-Abstand); leer gewordene Theme-Blöcke ausblenden
	var h1 = document.querySelector('h1.wp-block-post-title');
	if (h1 && !root.contains(h1)) {
		var alt = h1.parentNode;
		h1.classList.add('sw-mm-titel');
		root.insertBefore(h1, root.firstChild);
		while (alt && alt.tagName !== 'MAIN' && !alt.contains(root) && ![].some.call(alt.children, function (k) { return k.offsetParent !== null; })) { alt.style.display = 'none'; alt = alt.parentNode; }
	}
	root.querySelector('.sw-mm-laden').remove();
	list = el('div', { class: 'sw-mm-liste' });
	root.appendChild(list);
	toastBox = el('div', { class: 'sw-mm-toasts', 'aria-live': 'polite' });
	document.body.appendChild(toastBox);
	laden();
})();
