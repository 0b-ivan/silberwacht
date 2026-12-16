/* Silberwacht – Arbeitsbrett der Spielleitung (features/aufgaben.php).
 * Kanban Eingang → Geplant → In Arbeit → Test Staging → Live → Erledigt; Karten ziehen ändert Status und Reihenfolge.
 * Detailfenster: Felder, Anhänge (auswählen, hineinziehen oder einfügen mit ⌘V/Strg+V), Kommentare, Spiel-Kontext, Aufteilen.
 * Hierarchie: Epic → Aufgabe → Unteraufgabe (Feld eltern) – Eltern-Verweis auf der Karte, Kinderliste und Fortschritt im Fenster.
 * SW-248: Karten stehen je Spalte in Gruppen ihres Epics (Farbe je Epic, zuklappbar), Unteraufgaben eingerückt unter ihrer Aufgabe;
 * die Epics selbst stehen als Leiste über dem Brett (Klick filtert). SW-245: Erledigtes nur 7 Tage auf dem Brett, danach im Archiv.
 * SW-646: Aufgaben aus Spiel-Tickets zeigen den Kasten „Spiel-Ticket“ (früher eigene Seite /tickets/) – REST sw-tk/v1 aus tickets.php. */
(function () {
	'use strict';
	var root = document.querySelector('.sw-ag[data-rest]');
	if (!root || !window.fetch) return;
	var REST = root.getAttribute('data-rest');
	var NONCE = root.getAttribute('data-nonce') || '';
	var TK = root.getAttribute('data-tk') || '';   // REST sw-tk/v1, nur wenn der Besucher Spiel-Tickets bearbeiten darf
	var TK_STAND = { neu: 'Neu', arbeit: 'In Bearbeitung', beantwortet: 'Beantwortet', erledigt: 'Erledigt' };
	var TK_AKTION = { zuweisen: 'hat übernommen für', freigeben: 'hat freigegeben von', notiz: 'Notiz', entwurf: 'Antwort-Entwurf gespeichert', senden: 'hat geantwortet',
		dringend: 'als dringend markiert', schliessen: 'hat ohne Antwort geschlossen', oeffnen: 'hat wieder geöffnet', loeschen: 'hat gelöscht', gelesen: 'hat gelesen' };
	var COLS = [
		{ key: 'eingang', leer: 'Nichts im Eingang.', tipp: 'Neu aus dem Spiel und von der Website' },
		{ key: 'geplant', leer: 'Nichts geplant.', tipp: 'Entschieden: wird gemacht' },
		{ key: 'arbeit', leer: 'Gerade arbeitet niemand an etwas.', tipp: 'Wird gebaut' },
		{ key: 'test', leer: 'Nichts wartet auf einen Test.', tipp: 'Auf Staging, bitte prüfen' },
		{ key: 'live', leer: 'Nichts frisch live.', tipp: 'Live, wartet auf Bestätigung' },
		{ key: 'erledigt', leer: 'In den letzten 7 Tagen nichts erledigt.', tipp: 'Fertig oder verworfen – älter: Archiv' }
	];
	var FELD = { titel: 'Titel', text: 'Beschreibung', art: 'Art', bereich: 'Bereich', prio: 'Priorität', status: 'Status', zustaendig: 'Zuständig',
		commits: 'Commits', schalter: 'Schalter', datei: 'Anhang', datei_weg: 'Anhang gelöscht', aufteilen: 'Aufgeteilt', eltern: 'Eltern', kind: 'Kind' };
	var EBENE = { epic: 'Epic', aufgabe: 'Aufgabe', unteraufgabe: 'Unteraufgabe' };
	var QUELLE = { spiel: 'Spiel-Ticket', website: 'Website', werkzeug: 'Werkzeug' };

	var state = { aufgaben: [], status: {}, arten: {}, bereiche: {}, prios: {}, leute: [], ich: '', admin: false, jetzt: 0, geladen: 0,
		art: 'alle', bereich: '', wer: '', epic: 0, suche: '', offen: null, busy: false, dirty: false, drag: null,
		gruppen: merk('gruppen', '1') === '1', zu: zuLesen('zu'), auf: zuLesen('auf'), voll: {} };
	var board, dlg, toastBox, titleBase = document.title;

	// ------------------------------------------------------------ Helfer
	/** Ansicht merken (nur Bequemlichkeit je Browser, darf fehlen). */
	function merk(k, v, setzen) {
		try {
			if (setzen) localStorage.setItem('sw-ag-' + k, v);
			else { var x = localStorage.getItem('sw-ag-' + k); return x == null ? v : x; }
		} catch (e) { /* privat/gesperrt: Vorgabe */ }
		return v;
	}
	function zuLesen(k) { var z = {}; merk(k, '').split(',').forEach(function (x) { if (x) z[x] = 1; }); return z; }
	/** Zeile zugeklappt? Selbst gewählt gilt (im Browser gemerkt). Sonst: „Ohne Epic“ und Zeilen mit Karten im Eingang, in Arbeit
	 *  oder im Test sind offen, alle übrigen (nur Geplant/Live) und zurückgestellte Epics (Prio niedrig) zu. */
	function istZu(e) {
		if (state.zu[e]) return true;
		if (state.auf[e]) return false;
		if (!e || state.epic === e || state.statusF) return false;
		var ep = byId(e);
		if (ep && ep.art === 'epic' && ep.prio === 1) return true;
		return !state.aufgaben.some(function (a) { return a.art !== 'epic' && gruppeVon(a) === e && (a.status === 'eingang' || a.status === 'arbeit' || a.status === 'test') && visible(a); });
	}
	var ERLEDIGT_MAX = 10;
	var ZELLE_MAX = 2;       // Zeilen je Epic: Karten je Zelle, bevor „+ n weitere“ kommt   // Spalte Erledigt: nur die neuesten, der Rest steht im Archiv
	/** Epic, zu dem eine Karte gehört (sie selbst, ihr Eltern-Epic oder das Epic ihrer Aufgabe), sonst 0. */
	function epicVon(a) {
		if (a.art === 'epic') return a.id;
		if (a.eltern && a.eltern_art === 'epic') return a.eltern;
		return a.eltern_eltern || 0;
	}
	/** Gruppe auf dem Brett: das Epic, sonst die Aufgabe, zu der eine Unteraufgabe gehört (bzw. die Aufgabe mit Unteraufgaben selbst), sonst 0. */
	function gruppeVon(a) {
		var e = epicVon(a);
		if (e) return e;
		if (a.ebene === 'unteraufgabe' && a.eltern) return a.eltern;
		return a.kinder ? a.id : 0;
	}
	/** Feste Farbe je Epic (goldener Schnitt über den Farbkreis). */
	function epicFarbe(id) { return 'hsl(' + Math.round((id * 137.508) % 360) + ' 62% 60%)'; }
	function el(tag, attrs, kids) {
		var e = document.createElement(tag);
		if (attrs) for (var k in attrs) {
			if (attrs[k] == null || attrs[k] === false) continue;
			if (k === 'class') e.className = attrs[k];
			else if (k === 'text') e.textContent = attrs[k];
			else if (k === 'value') e.value = attrs[k];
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
	function tkApi(path, body) {
		var o = { credentials: 'same-origin', headers: { 'X-WP-Nonce': NONCE } };
		if (body) { o.method = 'POST'; o.headers['Content-Type'] = 'application/json'; o.body = JSON.stringify(body); }
		return fetch(TK + path, o).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (j) {
				if (!r.ok) throw new Error(j && j.message ? j.message : 'Fehler ' + r.status);
				return j;
			});
		});
	}
	function fileUrl(d) { return d.url + (d.url.indexOf('?') < 0 ? '?' : '&') + '_wpnonce=' + encodeURIComponent(NONCE); }
	function now() { return state.jetzt + Math.round((Date.now() - state.geladen) / 1000); }
	function ago(t) {
		var s = Math.max(0, now() - t);
		if (s < 60) return 'gerade eben';
		if (s < 3600) return 'vor ' + Math.floor(s / 60) + ' Min.';
		if (s < 86400) return 'vor ' + Math.floor(s / 3600) + ' Std.';
		var d = Math.floor(s / 86400);
		return d === 1 ? 'gestern' : 'vor ' + d + ' Tagen';
	}
	function datum(t) { return new Date(t * 1000).toLocaleString('de-DE', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }); }
	function groesse(b) { return b < 1024 ? b + ' B' : b < 1048576 ? Math.round(b / 1024) + ' KB' : (b / 1048576).toFixed(1).replace('.', ',') + ' MB'; }
	function toast(msg, bad) {
		if (!msg) return;
		var t = el('div', { class: 'sw-ag-toast' + (bad ? ' is-bad' : ''), role: bad ? 'alert' : 'status', text: msg });
		toastBox.appendChild(t);
		setTimeout(function () { t.classList.add('is-out'); }, bad ? 7000 : 3500);
		setTimeout(function () { t.remove(); }, bad ? 7600 : 4100);
	}
	function byId(id) { for (var i = 0; i < state.aufgaben.length; i++) if (state.aufgaben[i].id === id) return state.aufgaben[i]; return null; }
	function colOf(a) { return a.status === 'verworfen' ? 'erledigt' : a.status; }
	function put(a) {
		if (!a) return;
		var keep = {};
		for (var k in a) if (!/_liste$|^verlauf$|^kontext$|^chat$|^verwandt$|^pfad$/.test(k)) keep[k] = a[k];
		var i = state.aufgaben.findIndex(function (x) { return x.id === a.id; });
		if (i >= 0) state.aufgaben[i] = keep; else state.aufgaben.push(keep);
	}
	function options(sel, map, value, empty) {
		sel.textContent = '';
		if (empty != null) sel.appendChild(el('option', { value: '', text: empty }));
		Object.keys(map).forEach(function (k) { sel.appendChild(el('option', { value: k, text: map[k] })); });
		sel.value = value == null ? '' : String(value);
		return sel;
	}
	function leuteSelect(value) {
		var sel = el('select', { 'aria-label': 'Zuständig' });
		sel.appendChild(el('option', { value: '', text: 'niemand' }));
		var list = state.leute.slice();
		if (value && list.indexOf(value) < 0) list.push(value);
		list.forEach(function (n) { sel.appendChild(el('option', { value: n, text: n === state.ich ? n + ' (ich)' : n })); });
		sel.value = value || '';
		return sel;
	}
	function kurz(t, n) { t = t || ''; return t.length > n ? t.slice(0, n - 1).replace(/\s+\S*$/, '') + ' …' : t; }
	/** Fortschrittsbalken „x von y erledigt/live“ (f aus dem Server: fertig, live, erledigt, gesamt). */
	function prog(f, klein) {
		if (!f || !f.gesamt) return null;
		var pct = Math.round(100 * f.fertig / f.gesamt);
		return el('div', { class: 'ag-prog' + (klein ? ' is-small' : '') + (f.fertig >= f.gesamt ? ' is-full' : ''),
			title: f.erledigt + ' erledigt, ' + f.live + ' live' + (f.verworfen ? ', ' + f.verworfen + ' verworfen (zählt nicht)' : '') + ' von ' + f.gesamt },
			[el('span', { class: 'ag-prog-bar' }, [el('i', { style: 'width:' + pct + '%' })]), el('small', { text: f.fertig + ' von ' + f.gesamt + (klein ? '' : ' erledigt/live') })]);
	}
	/** Auswahl Eltern-Ticket: Epics und Aufgaben (keine Unteraufgaben, nicht sich selbst oder eigene Kinder). */
	function elternSelect(a, value) {
		var sel = el('select', { 'aria-label': 'Eltern-Ticket' });
		sel.appendChild(el('option', { value: '', text: '– keins (oberste Ebene) –' }));
		var id = a ? a.id : 0;
		var istEpic = a && a.art === 'epic';
		var hatKinder = a && a.kinder > 0;
		var cand = state.aufgaben.filter(function (x) {
			if (x.id === id || x.eltern === id && id) return false;
			if (x.id === value) return true;
			if (x.ebene === 'unteraufgabe' || x.status === 'erledigt' || x.status === 'verworfen') return false;
			return x.art === 'epic' || !hatKinder;
		}).sort(function (x, y) { return x.id - y.id; });
		if (value && !cand.some(function (x) { return x.id === value; })) cand.push({ id: value, nr: 'SW-' + value, titel: a && a.eltern_titel || '', art: a && a.eltern_art || '' });
		[['epic', 'Epics'], ['', 'Aufgaben (Kind wird Unteraufgabe)']].forEach(function (g) {
			var list = cand.filter(function (x) { return g[0] ? x.art === 'epic' : x.art !== 'epic'; });
			if (!list.length) return;
			var og = el('optgroup', { label: g[1] });
			list.forEach(function (x) { og.appendChild(el('option', { value: String(x.id), text: x.nr + ' · ' + kurz(x.titel, 60) })); });
			sel.appendChild(og);
		});
		sel.value = value ? String(value) : '';
		if (istEpic && !value) { sel.disabled = true; sel.title = 'Ein Epic steht ganz oben.'; }
		return sel;
	}
	/** Kleiner Verweis auf ein anderes Ticket, öffnet es (fragt bei ungespeicherten Änderungen). */
	function jump(id, text, cls) {
		return el('button', { type: 'button', class: cls || 'ag-link', text: text, onclick: function (e) {
			e.stopPropagation();
			if (!state.dirty || confirm('Ungespeicherte Änderungen verwerfen?')) open(id);
		} });
	}

	// ------------------------------------------------------------ Symbole (Linien, 24er Raster, currentColor)
	var ICON = {
		eingang: 'M3 13h5l2 3h4l2-3h5M5 5h14l2 8v6H3v-6z',
		geplant: 'M4 6h16v14H4zM4 10h16M8 3v5M16 3v5M8 14h2M12 14h2M16 14h0',
		arbeit: 'M14 4l6 6-3 3-6-6zM11 7L3 15v3h3l8-8',
		test: 'M9 3h6M10 3v6l-5 9a2 2 0 0 0 2 3h10a2 2 0 0 0 2-3l-5-9V3M7 15h10',
		live: 'M12 12h0M8.5 8.5a5 5 0 0 0 0 7M15.5 8.5a5 5 0 0 1 0 7M5.6 5.6a9 9 0 0 0 0 12.8M18.4 5.6a9 9 0 0 1 0 12.8',
		erledigt: 'M5 12l5 5L20 7',
		stapel: 'M12 3l9 5-9 5-9-5zM3 13l9 5 9-5M3 17l9 5 9-5',
		wuerfel: 'M12 2l9 5v10l-9 5-9-5V7zM3 7l9 5 9-5M12 12v10',
		pause: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM10 8v8M14 8v8',
		suche: 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM20 20l-4-4',
		filter: 'M4 5h16l-6 8v6l-4-2v-4z',
		liste: 'M8 6h12M8 12h12M8 18h12M4 6h0M4 12h0M4 18h0',
		zeilen: 'M4 5h16v6H4zM4 13h16v6H4z',
		archiv: 'M3 5h18v4H3zM5 9v10h14V9M10 13h4',
		neu: 'M4 12a8 8 0 0 1 14-5l2 2M20 4v5h-5M20 12a8 8 0 0 1-14 5l-2-2M4 20v-5h5',
		spiel: 'M6 9h12a3 3 0 0 1 3 3v2a3 3 0 0 1-5 2l-1-1H9l-1 1a3 3 0 0 1-5-2v-2a3 3 0 0 1 3-3zM8 11v3M6.5 12.5h3M15 12h0M17 13.5h0',
		lupe: 'M10 4a6 6 0 1 0 0 12 6 6 0 0 0 0-12zM19 19l-4.5-4.5',
		hoch: 'M12 20V5M6 11l6-6 6 6',
		kommentar: 'M4 5h16v11H9l-5 4z',
		haken: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM8 12l3 3 5-6',
		pfeil: 'M7 17L17 7M9 7h8v8',
		mehr: 'M5 12h0M12 12h0M19 12h0',
		kinn: 'M6 9l6 6 6-6',
		fehler: 'M9 7a3 3 0 0 1 6 0M8 9h8v6a4 4 0 0 1-8 0zM4 13h4M16 13h4M5 8l3 2M19 8l-3 2M5 19l3-2M19 19l-3-2M12 11v8',
		idee: 'M9 18h6M10 21h4M12 3a6 6 0 0 0-4 10.5c.7.7 1 1.5 1 2.5h6c0-1 .3-1.8 1-2.5A6 6 0 0 0 12 3z',
		aufgabe: 'M4 4h16v16H4zM8 12l3 3 5-6',
		frage: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.7M12 17h0',
		raster: 'M4 4h4v4H4zM10 4h4v4h-4zM16 4h4v4h-4zM4 10h4v4H4zM10 10h4v4h-4zM16 10h4v4h-4zM4 16h4v4H4zM10 16h4v4h-4zM16 16h4v4h-4z',
		brett: 'M9 4h6v3H9zM6 5H5v16h14V5h-1M8 11h8M8 15h8M8 19h5'
	};
	function ico(name, cls) {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('aria-hidden', 'true');
		svg.setAttribute('class', 'ag-i' + (cls ? ' ' + cls : ''));
		var pa = document.createElementNS(ns, 'path');
		pa.setAttribute('d', ICON[name] || '');
		svg.appendChild(pa);
		return svg;
	}

	// ------------------------------------------------------------ Laden
	function load(quiet) {
		return api('brett').then(function (j) {
			state.aufgaben = j.aufgaben || [];
			state.gesamt = j.gesamt || {};
			state.status = j.status || {};
			state.arten = j.arten || {};
			state.bereiche = j.bereiche || {};
			state.prios = j.prios || {};
			state.leute = j.leute || [];
			state.ich = j.ich || '';
			state.admin = !!j.admin;
			state.jetzt = j.jetzt || Math.round(Date.now() / 1000);
			state.geladen = Date.now();
			fillBereichFilter();
			render();
		}).catch(function (e) { if (!quiet) toast(e.message, true); });
	}

	// ------------------------------------------------------------ Ändern
	function save(id, fields, quiet) {
		if (state.busy) return Promise.resolve(null);
		state.busy = true;
		root.classList.add('is-busy');
		return api('aufgabe/' + id, fields).then(function (j) {
			put(j.aufgabe);
			if (!quiet) toast(j.meldung);
			render();
			return j;
		}).catch(function (e) { toast(e.message, true); load(true); return null; })
		.finally(function () { state.busy = false; root.classList.remove('is-busy'); });
	}

	/** Karte auf eine Spalte (und vor eine Karte) gezogen: neuen Status und Platz berechnen. */
	function drop(a, col, beforeId) {
		if (!a) return;
		var list = state.aufgaben.filter(function (x) { return colOf(x) === col && x.id !== a.id && visible(x); }).sort(order(col));
		var pos;
		if (beforeId && beforeId !== a.id) {
			var i = list.findIndex(function (x) { return x.id === beforeId; });
			var next = list[i];
			var prev = list[i - 1];
			pos = next ? (prev ? (prev.pos + next.pos) / 2 : next.pos - 1024) : null;
		}
		if (pos == null) pos = list.length ? Math.max.apply(null, list.map(function (x) { return x.pos; })) + 1024 : 1024;
		var status = col === 'erledigt' && a.status === 'verworfen' ? 'verworfen' : col;
		if (status === a.status && pos === a.pos) return;
		var fields = { pos: pos };
		if (status !== a.status) fields.status = status;
		a.pos = pos;
		a.status = status;
		render();
		save(a.id, fields, !fields.status).then(function (j) { if (j && fields.status) toast(a.nr + ' → ' + state.status[status]); });
	}

	// ------------------------------------------------------------ Brett
	function visible(a) {
		if (state.statusF && colOf(a) !== state.statusF) return false;
		if (state.art !== 'alle' && a.art !== state.art) return false;
		if (state.bereich && a.bereich !== state.bereich) return false;
		if (state.wer === 'ich' && a.zustaendig !== state.ich) return false;
		if (state.wer === 'claude' && a.zustaendig !== 'Claude') return false;
		if (state.wer === 'niemand' && a.zustaendig) return false;
		if (state.epic && a.id !== state.epic && a.eltern !== state.epic && a.eltern_eltern !== state.epic) return false;
		if (state.suche) {
			var q = state.suche.toLowerCase();
			var hay = (a.nr + ' ' + a.titel + ' ' + a.text + ' ' + a.spieler + ' ' + a.zustaendig + ' ' + a.commits + ' ' + (a.ticket ? '#' + a.ticket : '') + (a.meldung ? ' M-' + a.meldung : '') + (a.eltern ? ' ' + a.eltern_nr + ' ' + a.eltern_titel : '') + (a.schalter ? ' ' + a.schalter : '')).toLowerCase();
			if (hay.indexOf(q) < 0) return false;
		}
		return true;
	}
	function order(col) {
		return function (a, b) {
			if (col === 'erledigt') return (b.erledigt || b.geaendert) - (a.erledigt || a.geaendert);
			return a.pos - b.pos || a.id - b.id;
		};
	}

	// SW-596: Schalter der Neuerung mit Stufe (aus/beta/an) aus der Welt; „neu“ = die Welt hat ihn noch nicht abgefragt
	var STUFE = { aus: 'aus', beta: 'beta', an: 'an', neu: 'noch nicht im Spiel' };
	function schalterBadge(a, kurz) {
		if (!a.schalter) return null;
		var st = a.schalter_stufe || 'neu';
		return el('span', { class: 'ag-b ag-schalter is-' + st, title: 'Schalter „' + a.schalter + '“: ' + (STUFE[st] || st) + ' (Verwaltung › Schalter & Baumeister)',
			text: kurz ? '⏻ ' + (STUFE[st] || st) : '⏻ ' + a.schalter + ' · ' + (STUFE[st] || st) });
	}

	function badges(a, kompakt) {
		if (kompakt) {
			var k = [];
			if (a.prio >= 3) k.push(el('span', { class: 'ag-b is-prio' + a.prio, text: state.prios[a.prio] }));
			if (a.pruefen) k.push(el('span', { class: 'ag-b is-pruefen', title: 'Nachprüfung offen – keine Automatik', text: '🔍' }));
			if (a.tk_stand === 'neu' || a.tk_stand === 'arbeit') k.push(el('span', { class: 'ag-b is-tk', title: 'Spiel-Ticket #' + a.ticket + ' wartet auf Antwort', text: '✉' }));
			if (a.schalter) k.push(schalterBadge(a, true));
			if (a.status === 'verworfen') k.push(el('span', { class: 'ag-b is-weg', text: 'Verworfen' }));
			return k;
		}
		var b = [el('span', { class: 'ag-art is-' + a.art, text: state.arten[a.art] || a.art })];
		if (a.ebene === 'unteraufgabe') b.push(el('span', { class: 'ag-b is-sub', title: 'Unteraufgabe von ' + a.eltern_nr, text: '↳ Unteraufgabe' }));
		if (a.prio >= 3) b.push(el('span', { class: 'ag-b is-prio' + a.prio, text: state.prios[a.prio] }));
		if (a.prio === 1) b.push(el('span', { class: 'ag-b is-low', text: state.prios[1] }));
		if (a.status === 'verworfen') b.push(el('span', { class: 'ag-b is-weg', text: 'Verworfen' }));
		if (a.pruefen) b.push(el('span', { class: 'ag-b is-pruefen', title: 'Bleibt auf Live, bis jemand nachgeprüft hat (keine Automatik)', text: '🔍 Nachprüfung offen' }));
		if (a.schalter) b.push(schalterBadge(a, false));
		if (a.tk_stand === 'neu' || a.tk_stand === 'arbeit') b.push(el('span', { class: 'ag-b is-tk', title: 'Spiel-Ticket #' + a.ticket + ' ist im Spiel noch offen', text: '✉ Antwort offen' }));
		else if (a.tk_stand === 'beantwortet') b.push(el('span', { class: 'ag-b', title: 'Spiel-Ticket #' + a.ticket + ': Antwort verschickt, der Spieler hat sie noch nicht gelesen', text: '✉ beantwortet' }));
		if (a.bereich) b.push(el('span', { class: 'ag-b', text: state.bereiche[a.bereich] || a.bereich }));
		return b;
	}

	/** Kompakte Karte nach Mockup: oben Nummer und Zeichen (Spiel, Kommentare, Unteraufgaben, Nachprüfung, Priorität), Titel in
	 *  zwei Zeilen, unten rechts das Kürzel als Kreis. Typfarbe als linker Balken, die Art zusätzlich als Text für Screenreader. */
	function kleineKarte(a, col, opt) {
		var z = [];
		if (a.quelle === 'spiel') z.push(el('span', { class: 'ag-k-z', title: 'Spielmeldung' + (a.spieler ? ' von ' + a.spieler : '') }, [ico('spiel')]));
		if (a.pruefen) z.push(el('span', { class: 'ag-k-z', title: 'Nachprüfung offen' }, [ico('lupe')]));
		if (a.schalter) z.push(el('span', { class: 'ag-k-z ag-schalter is-' + (a.schalter_stufe || 'neu'), title: 'Schalter „' + a.schalter + '“: ' + (STUFE[a.schalter_stufe] || a.schalter_stufe || 'neu'), text: '⏻' }));
		if (a.prio >= 3) z.push(el('span', { class: 'ag-k-z is-hoch', title: 'Priorität ' + state.prios[a.prio] }, [ico('hoch')]));
		if (a.kommentare) z.push(el('span', { class: 'ag-k-z', title: a.kommentare + ' Kommentare' }, [ico('kommentar'), String(a.kommentare)]));
		if (a.fortschritt && a.fortschritt.gesamt) z.push(el('span', { class: 'ag-k-z', title: 'Unteraufgaben erledigt/live' }, [ico('aufgabe'), a.fortschritt.fertig + '/' + a.fortschritt.gesamt]));
		var wer = a.zustaendig || '';
		var art = state.arten[a.art] || a.art;
		var c = el('article', {
			class: 'ag-card ag-k is-' + a.art + (opt.sub ? ' is-sub' : '') + (a.status === 'verworfen' ? ' is-weg' : ''), draggable: 'true',
			tabindex: '0', role: 'button', 'aria-label': art + ' ' + a.nr + ': ' + a.titel + ' öffnen', 'data-id': a.id,
			title: a.titel + '\n' + art + (a.bereich ? ' · ' + (state.bereiche[a.bereich] || a.bereich) : '') + (wer ? ' · ' + wer : '') + ' · geändert ' + ago(a.geaendert),
			onclick: function () { open(a.id); },
			onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(a.id); } },
			ondragstart: function (e) { state.drag = a.id; e.dataTransfer.setData('text/plain', String(a.id)); e.dataTransfer.effectAllowed = 'move'; c.classList.add('is-drag'); board.classList.add('is-dragging'); },
			ondragend: function () { state.drag = null; c.classList.remove('is-drag'); board.classList.remove('is-dragging'); }
		}, [
			el('div', { class: 'ag-k-kopf' }, [el('span', { class: 'ag-k-nr', text: a.nr }), el('span', { class: 'ag-sr', text: art }), el('span', { class: 'ag-k-zeichen' }, z)]),
			el('div', { class: 'ag-k-unten' }, [
				el('div', { class: 'ag-k-titel', text: a.titel }),
				wer ? el('span', { class: 'ag-k-wer' + (wer === 'Claude' ? ' is-claude' : ''), title: 'Zuständig: ' + wer, text: wer.replace(/[^A-Za-zÄÖÜäöü]/g, '').slice(0, 2).toUpperCase() }) : null
			]),
			opt.status ? el('div', { class: 'ag-k-status', text: state.status[a.status] || a.status }) : null
		]);
		return c;
	}

	function card(a, col, opt) {
		opt = opt || {};
		if (opt.kompakt) return kleineKarte(a, col, opt);
		var meta = [];
		if (a.kommentare) meta.push(el('span', { title: a.kommentare + ' Kommentare', text: '💬 ' + a.kommentare }));
		if (a.dateien) meta.push(el('span', { title: a.dateien + ' Anhänge', text: (a.bilder ? '🖼 ' : '📎 ') + a.dateien }));
		if (a.commits) meta.push(el('span', { class: 'ag-commit', title: a.commits, text: '⎇ ' + a.commits.split(' ')[0].slice(0, 8) }));
		if (a.art !== 'epic' && a.fortschritt && a.fortschritt.gesamt) meta.push(el('span', { title: a.fortschritt.fertig + ' von ' + a.fortschritt.gesamt + ' Unteraufgaben erledigt/live', text: '☑ ' + a.fortschritt.fertig + '/' + a.fortschritt.gesamt }));
		// In der Epic-Gruppe steht das Epic schon im Kopf, eingerückte Unteraufgaben stehen unter ihrer Aufgabe
		var parent = a.eltern && !(opt.gruppe && a.eltern === opt.gruppe) && !opt.sub ? jump(a.eltern, '', 'ag-parent') : null;
		if (parent) {
			parent.title = (EBENE[a.eltern_art === 'epic' ? 'epic' : 'aufgabe']) + ' ' + a.eltern_nr + ' öffnen';
			parent.appendChild(el('span', { class: 'ag-parent-nr' + (a.eltern_art === 'epic' ? ' is-epic' : ''), text: (a.eltern_art === 'epic' ? '◆ ' : '↑ ') + a.eltern_nr }));
			parent.appendChild(document.createTextNode(' ' + (a.eltern_titel || '')));
			parent.setAttribute('draggable', 'false');
		}
		var c = el('article', {
			class: 'ag-card is-' + a.art + (a.prio >= 4 ? ' is-hot' : '') + (a.zustaendig && a.zustaendig === state.ich ? ' is-mine' : '') + (opt.sub ? ' is-sub' : ''), draggable: 'true',
			tabindex: '0', role: 'button', 'aria-label': a.nr + ' ' + a.titel + ' öffnen', 'data-id': a.id,
			onclick: function () { open(a.id); },
			onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(a.id); } },
			ondragstart: function (e) { state.drag = a.id; e.dataTransfer.setData('text/plain', String(a.id)); e.dataTransfer.effectAllowed = 'move'; c.classList.add('is-drag'); board.classList.add('is-dragging'); },
			ondragend: function () { state.drag = null; c.classList.remove('is-drag'); board.classList.remove('is-dragging'); board.querySelectorAll('.is-before').forEach(function (x) { x.classList.remove('is-before'); }); },
			ondragover: function () { if (state.drag && state.drag !== a.id && col !== 'erledigt') { board.querySelectorAll('.is-before').forEach(function (x) { if (x !== c) x.classList.remove('is-before'); }); c.classList.add('is-before'); } },
			ondragleave: function (e) { if (!c.contains(e.relatedTarget)) c.classList.remove('is-before'); }
		}, [
			el('header', null, [el('span', { class: 'ag-nr', text: a.nr }), el('time', { class: 'ag-age', title: datum(a.erstellt), text: ago(a.erstellt) })]),
			parent,
			el('p', { class: 'ag-badges' }, badges(a)),
			el('h3', { class: 'ag-titel', text: a.titel }),
			a.art === 'epic' ? (prog(a.fortschritt) || el('p', { class: 'ag-prog-leer', text: 'Noch keine Aufgaben im Epic' })) : null,
			el('footer', null, [
				a.quelle === 'spiel' ? el('span', { class: 'ag-src', title: a.meldung ? 'Meldung M-' + a.meldung : 'Spiel-Ticket #' + a.ticket, text: '🎮 ' + (a.spieler || 'Spiel') }) : el('span', { class: 'ag-src', text: a.von }),
				meta.length ? el('span', { class: 'ag-meta' }, meta) : null,
				a.zustaendig ? el('span', { class: 'ag-wer' + (a.zustaendig === 'Claude' ? ' is-claude' : ''), text: a.zustaendig }) : null
			])
		]);
		return c;
	}

	/** Unteraufgaben direkt unter ihre Aufgabe, wenn beide in der Liste stehen: [{a, sub}]. */
	function verschachteln(list) {
		var da = {}, kinder = {}, out = [];
		list.forEach(function (a) { da[a.id] = 1; });
		list.forEach(function (a) { if (a.ebene === 'unteraufgabe' && da[a.eltern]) (kinder[a.eltern] = kinder[a.eltern] || []).push(a); });
		list.forEach(function (a) {
			if (a.ebene === 'unteraufgabe' && da[a.eltern]) return;
			out.push({ a: a, sub: false });
			(kinder[a.id] || []).forEach(function (k) { out.push({ a: k, sub: true }); });
		});
		return out;
	}
	function render() {
		var n = 0;
		state.aufgaben.forEach(function (a) { if (a.status === 'eingang') n++; });
		document.title = (n ? '(' + n + ') ' : '') + titleBase;
		board.textContent = '';
		// Nichts auf dem Brett (und geladen): Leiste und Spaltenkopf weg, nur „+ Neue Aufgabe“ mittig (Klasse steuert aufgaben.css)
		if (board.parentNode) board.parentNode.classList.toggle('ag-ganz-leer', !!state.geladen && !state.aufgaben.length);
		if (board.classList.contains('is-ganz-leer') !== (!!state.geladen && !state.aufgaben.length)) board.classList.toggle('is-ganz-leer');
		if (state.geladen && !state.aufgaben.length) { board.classList.remove('is-bahnen', 'is-mobil'); board.appendChild(startLeer()); stempel(); return; }
		var bahnen = state.gruppen && state.art !== 'epic';
		board.classList.toggle('is-bahnen', bahnen);
		aktiveFilter();
		var mobil = window.matchMedia && window.matchMedia('(max-width: 700px)').matches;
		board.classList.toggle('is-mobil', mobil);
		if (mobil) { board.classList.remove('is-bahnen'); renderMobil(); stempel(); return; }
		if (bahnen) { renderBahnen(); stempel(); return; }
		COLS.forEach(function (col) {
			var list = state.aufgaben.filter(function (a) { return colOf(a) === col.key && visible(a); }).sort(order(col.key));
			var mehr = 0;
			if (col.key === 'erledigt' && list.length > ERLEDIGT_MAX && !state.suche) { mehr = list.length - ERLEDIGT_MAX; list = list.slice(0, ERLEDIGT_MAX); }
			var inhalt = !list.length ? [el('p', { class: 'ag-empty', text: col.leer })]
				: list.map(function (a) { return card(a, col.key); });
			var sec = el('section', {
				class: 'ag-col is-' + col.key, 'aria-label': state.status[col.key] || col.key,
				ondragover: function (e) { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; sec.classList.add('is-over'); },
				ondragleave: function (e) { if (!sec.contains(e.relatedTarget)) sec.classList.remove('is-over'); },
				ondrop: function (e) {
					e.preventDefault();
					sec.classList.remove('is-over');
					var target = e.target.closest ? e.target.closest('.ag-card') : null;
					drop(byId(+e.dataTransfer.getData('text/plain')), col.key, target ? +target.getAttribute('data-id') : 0);
				}
			}, [
				el('h2', null, [state.status[col.key] || col.key, el('span', { class: 'ag-n', text: String(list.length + mehr) })]),
				el('p', { class: 'ag-tipp', text: col.tipp }),
				el('div', { class: 'ag-list' }, inhalt),
				mehr ? el('button', { type: 'button', class: 'ag-btn is-ghost ag-mehr', text: '🗄 ' + mehr + ' weitere im Archiv', onclick: function () { archiv(); } }) : null
			]);
			board.appendChild(sec);
		});
		stempel();
	}
	/** Gesamtstand im Kopf: Mittel aus dem Median der Epic-Fortschritte (offene Epics) und dem Anteil fertiger Tickets
	 *  (live oder erledigt, ohne verworfene, inklusive Archiv). */
	function gesamtstand() {
		var box = document.querySelector('.ag-gesamt');
		if (!box) return;
		var ep = state.aufgaben.filter(function (x) { return x.art === 'epic' && x.status !== 'verworfen' && x.status !== 'erledigt' && x.fortschritt && x.fortschritt.gesamt; })
			.map(function (x) { return x.fortschritt.fertig / x.fortschritt.gesamt; }).sort(function (a, b) { return a - b; });
		var med = ep.length ? (ep.length % 2 ? ep[(ep.length - 1) / 2] : (ep[ep.length / 2 - 1] + ep[ep.length / 2]) / 2) : null;
		var z = state.gesamt || {}, alle = 0;
		Object.keys(z).forEach(function (k) { if (k !== 'verworfen') alle += z[k]; });
		var tick = alle ? ((z.live || 0) + (z.erledigt || 0)) / alle : null;
		var teile = [med, tick].filter(function (x) { return x != null; });
		if (!teile.length) { box.hidden = true; return; }
		var wert = Math.round(100 * teile.reduce(function (a, b) { return a + b; }, 0) / teile.length);
		box.hidden = false;
		box.textContent = '';
		box.appendChild(el('div', { class: 'ag-gesamt-zeile' }, [el('span', { class: 'ag-gesamt-name', text: 'Gesamtstand' }), el('b', { text: wert + ' %' }), el('span', { class: 'ag-gesamt-text', text: 'abgearbeitet' })]));
		box.appendChild(el('span', { class: 'ag-gesamt-balken', role: 'progressbar', 'aria-valuenow': String(wert), 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-label': 'Gesamtstand' }, [el('i', { style: 'width:' + wert + '%' })]));
		box.appendChild(el('div', { class: 'ag-gesamt-teile' }, [
			med != null ? el('span', { title: 'Median über ' + ep.length + ' offene Epics' }, ['Epics (Median) ', el('b', { text: Math.round(100 * med) + ' %' })]) : null,
			tick != null ? el('span', { title: ((z.live || 0) + (z.erledigt || 0)) + ' von ' + alle + ' Tickets live oder erledigt (inkl. Archiv, ohne verworfene)' }, ['Tickets ', el('b', { text: Math.round(100 * tick) + ' %' }), ' · ' + ((z.live || 0) + (z.erledigt || 0)) + '/' + alle]) : null
		]));
	}
	function stempel() {
		gesamtstand();
		var stamp = root.querySelector('.ag-stamp');
		if (stamp) { stamp.textContent = 'Stand ' + new Date(state.geladen).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }); if (stamp.parentNode) stamp.parentNode.title = 'Neu laden · ' + stamp.textContent; }
	}
	/** Zeile „Aktive Filter“ mit entfernbaren Chips. */
	function aktiveFilter() {
		if (!filterZeile) return;
		var f = [];
		if (state.statusF) f.push(['Status: ' + (state.status[state.statusF] || state.statusF), function () { state.statusF = ''; }]);
		if (state.epic) { var ep = byId(state.epic); f.push(['Epic: ' + (ep ? ep.nr + ' ' + kurz(ep.titel, 24) : 'SW-' + state.epic), function () { state.epic = 0; if (epicSel) epicSel.value = ''; }]); }
		if (state.bereich) f.push(['Bereich: ' + (state.bereiche[state.bereich] || state.bereich), function () { state.bereich = ''; if (bereichSel) bereichSel.value = ''; }]);
		if (state.wer) f.push(['Zuständig: ' + ({ ich: 'Ich', claude: 'Claude', niemand: 'niemand' }[state.wer] || state.wer), function () { state.wer = ''; if (werSel) werSel.value = ''; }]);
		filterZeile.textContent = '';
		filterZeile.hidden = !f.length;
		if (!f.length) return;
		filterZeile.appendChild(el('span', { class: 'ag-fz-label', text: 'Aktive Filter:' }));
		f.forEach(function (x) { filterZeile.appendChild(el('button', { type: 'button', class: 'ag-fz-chip', title: 'Filter entfernen', onclick: function () { x[1](); render(); } }, [x[0], el('span', { class: 'ag-fz-x', text: '×' })])); });
		filterZeile.appendChild(el('button', { type: 'button', class: 'ag-fz-alle', text: 'Alle Filter zurücksetzen', onclick: function () {
			state.epic = 0; state.bereich = ''; state.wer = ''; state.statusF = '';
			[epicSel, bereichSel, werSel].forEach(function (s) { if (s) s.value = ''; });
			render();
		} }));
	}

	/** Zelle einer Bahn: Ziel zum Hineinziehen (Status = Spalte). */
	function zelle(colKey, kids) {
		var z = el('div', {
			class: 'ag-zelle is-' + colKey,
			ondragover: function (e) { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; z.classList.add('is-over'); },
			ondragleave: function (e) { if (!z.contains(e.relatedTarget)) z.classList.remove('is-over'); },
			ondrop: function (e) {
				e.preventDefault();
				z.classList.remove('is-over');
				var target = e.target.closest ? e.target.closest('.ag-card') : null;
				drop(byId(+e.dataTransfer.getData('text/plain')), colKey, target ? +target.getAttribute('data-id') : 0);
			}
		}, kids);
		return z;
	}

	/** Gar nichts auf dem Brett: eigene Startansicht statt Leiste und Spalten – Bild, Satz und der Knopf darunter. */
	function startLeer() {
		// derselbe Kasten wie sw_leer() auf den anderen Seiten (Klassen und Stil aus leer.css), darunter mittig der Knopf
		var src = (document.querySelector('script[src*="/features/aufgaben.js"]') || {}).src || '';
		src = src ? src.replace(/aufgaben\.js.*$/, 'bilder/ticketboard-leer.webp') : '';
		return el('div', { class: 'ag-start' }, [
			el('figure', { class: 'sw-leer sw-leer--bild' }, [
				src ? el('img', { class: 'sw-leer-img', src: src, alt: '', width: '1280', height: '720' }) : null,
				el('figcaption', null, [el('strong', { class: 'sw-leer-titel', text: 'Die Werkbank ist aufgeräumt.' }),
					el('span', { class: 'sw-leer-text', text: 'Noch keine Aufgaben – Fehler, Ideen und Vorhaben landen hier. Deine wäre die erste.' })])
			]),
			el('button', { type: 'button', class: 'ag-btn is-main ag-neu', onclick: function () { neu(); } }, ['+ Neue Aufgabe'])
		]);
	}

	/** Leerer Zustand mit Goblin-Bild (Bilder: theme-sw/features/bilder/ticketboard-*.webp, KI-Bilder SW-266). */
	function leerBild(text, motiv) {
		var src = (document.querySelector('script[src*="/features/aufgaben.js"]') || {}).src || '';
		src = src ? src.replace(/aufgaben\.js.*$/, 'bilder/ticketboard-' + (motiv || 'leer') + '.webp') : '';
		return el('div', { class: 'ag-leer' }, [src ? el('img', { src: src, alt: '', loading: 'lazy' }) : null, el('p', { text: text })]);
	}
	function umschalten(e) {
		if (istZu(e)) { delete state.zu[e]; state.auf[e] = 1; } else { delete state.auf[e]; state.zu[e] = 1; }
		merk('zu', Object.keys(state.zu).join(','), true);
		merk('auf', Object.keys(state.auf).join(','), true);
		render();
	}

	/** Zeilen je Epic (Konzept 01.12., Seite 05 „Verbindliches Board-Raster“): Statusköpfe einmal oben; je Epic (bzw. Aufgabe mit
	 *  Unteraufgaben) eine Kopfleiste und darunter die Zellen im selben Raster – aufgeklappt Karten, zugeklappt die Zahl je Spalte
	 *  („–“ bei null). Erledigt ist eine schmale Zählerspalte (öffnet das gefilterte Archiv). Reihenfolge: Ohne Epic, dann Zeilen
	 *  mit Eingang/Arbeit/Test, dann die übrigen, zurückgestellte zuletzt. Ganz erledigte Zeilen entfallen. */
	function bahnenDaten() {
		var alle = state.aufgaben.filter(function (a) { return a.art !== 'epic' && visible(a); });
		var g = {}, reihe = [];
		alle.forEach(function (a) { var e = gruppeVon(a); if (!g[e]) { g[e] = []; reihe.push(e); } g[e].push(a); });
		reihe = reihe.filter(function (e) { return g[e].some(function (a) { return colOf(a) !== 'erledigt'; }); });
		function rang(e) {
			if (!e) return 0;
			var ep = byId(e);
			if (ep && ep.prio === 1) return 3;
			return istZu(e) ? 2 : 1;
		}
		reihe.sort(function (x, y) { return rang(x) - rang(y) || x - y; });
		return { alle: alle, g: g, reihe: reihe };
	}
	function zeilenKopf(e, zu, d) {
		var ep = e ? byId(e) : null;
		var karten = d && d.g[e] || [];
		var erl = karten.filter(function (a) { return colOf(a) === 'erledigt'; }).length;
		var offen = karten.length - erl;
		var f = ep && ep.fortschritt;
		var fertig = f ? f.fertig : karten.filter(function (a) { return a.status === 'live' || colOf(a) === 'erledigt'; }).length;
		var gesamt = f ? f.gesamt : karten.length;
		var proz = gesamt ? Math.round(100 * fertig / gesamt) : 0;
		var zurueck = ep && ep.prio === 1;
		return el('div', { class: 'ag-b-kopfleiste' }, [
			el('button', { type: 'button', class: 'ag-b-name', 'aria-expanded': zu ? 'false' : 'true', title: zu ? 'Aufklappen' : 'Zuklappen', onclick: function () { umschalten(e); } }, [
				el('span', { class: 'ag-b-pfeil', 'aria-hidden': 'true' }, [ico('kinn')]),
				e ? el('span', { class: 'ag-b-punkt', 'aria-hidden': 'true' }) : el('span', { class: 'ag-b-symbol', 'aria-hidden': 'true' }, [ico('stapel')]),
				e ? el('span', { class: 'ag-b-nr', text: 'SW-' + e }) : null,
				el('span', { class: 'ag-b-text', text: e ? (ep ? '– ' + ep.titel : '') : 'Ohne Epic' }),
				!e ? el('span', { class: 'ag-b-zusatz', text: 'Einzelne Aufgaben (z. B. Fehlermeldungen)' }) : zurueck ? el('span', { class: 'ag-b-zusatz', text: '· zurückgestellt' }) : null
			]),
			el('span', { class: 'ag-b-stand' }, e ? [offen + ' offen · ' + fertig + ' / ' + gesamt + ' fertig',
				el('span', { class: 'ag-b-balken', 'aria-hidden': 'true' }, [el('i', { style: 'width:' + proz + '%' })]), el('span', { class: 'ag-b-proz', text: proz + ' %' })] : [offen + ' offen']),
			ep ? el('button', { type: 'button', class: 'ag-b-oeffnen', onclick: function () { open(ep.id); } }, [ep.art === 'epic' ? 'Epic öffnen' : 'Öffnen', ico('pfeil')]) : el('span', { class: 'ag-b-oeffnen is-leer' })
		]);
	}
	function erledigtKasten(e, n) {
		return n ? el('button', { type: 'button', class: 'ag-b-erl', title: n + ' erledigt – im Archiv ansehen', onclick: function () { archiv({ q: '', art: '', bereich: '', seite: 1, epic: e }); } }, [ico('erledigt'), String(n)])
			: el('span', { class: 'ag-b-erl is-null', title: 'Nichts erledigt' }, [ico('erledigt'), '0']);
	}
	function renderBahnen() {
		var d = bahnenDaten();
		var sf = state.statusF; state.statusF = '';
		var zahlen = {};
		state.aufgaben.forEach(function (a) { if (a.art !== 'epic' && visible(a)) zahlen[colOf(a)] = (zahlen[colOf(a)] || 0) + 1; });
		state.statusF = sf;
		board.appendChild(el('div', { class: 'ag-b-raster ag-b-kopf' }, COLS.map(function (col) {
			var an = state.statusF === col.key;
			var name = state.status[col.key] || col.key;
			return el('button', { type: 'button', class: 'ag-b-spalte is-' + col.key + (an ? ' is-an' : '') + (state.statusF && !an ? ' is-aus' : ''), 'aria-pressed': an ? 'true' : 'false',
				title: col.key === 'erledigt' ? 'Archiv öffnen' : an ? 'Filter aufheben' : 'Nur „' + name + '“ zeigen – ' + col.tipp,
				onclick: function () { if (col.key === 'erledigt') return archiv(); state.statusF = an ? '' : col.key; render(); } },
				[ico(col.key), el('span', { class: 'ag-b-sname', text: name }), col.key === 'erledigt' ? null : el('span', { class: 'ag-n', text: String(zahlen[col.key] || 0) })]);
		})));
		if (!d.reihe.length) board.appendChild(leerBild('Keine offenen Karten für diese Auswahl.'));
		d.reihe.forEach(function (e) {
			var zu = istZu(e);
			var karten = d.g[e];
			var erl = karten.filter(function (a) { return colOf(a) === 'erledigt'; }).length;
			var bahn = el('section', { class: 'ag-bahn' + (zu ? ' is-zu' : ''), style: e ? '--ep:' + epicFarbe(e) : null, 'aria-label': e ? 'SW-' + e : 'Ohne Epic' });
			bahn.appendChild(el('div', { class: 'ag-b-raster ag-b-kopfreihe' }, [zeilenKopf(e, zu, d), el('div', { class: 'ag-b-erlzelle' }, zu ? [erledigtKasten(e, erl)] : [])]));
			if (!zu) {
				bahn.appendChild(el('div', { class: 'ag-b-raster ag-b-zellen' }, COLS.map(function (col) {
					if (col.key === 'erledigt') return zelle(col.key, [erledigtKasten(e, erl)]);
					var v = verschachteln(karten.filter(function (a) { return colOf(a) === col.key; }).sort(order(col.key)));
					var schluessel = e + ':' + col.key, max = state.voll[schluessel] || state.suche || state.statusF ? v.length : ZELLE_MAX;
					var kids = v.slice(0, max).map(function (x) { return card(x.a, col.key, { gruppe: e, sub: x.sub, kompakt: true }); });
					if (v.length > max) kids.push(el('button', { type: 'button', class: 'ag-z-mehr', onclick: function () { state.voll[schluessel] = 1; render(); } }, ['+ ' + (v.length - max) + ' weitere']));
					return zelle(col.key, kids);
				})));
			}
			board.appendChild(bahn);
		});
	}

	/** Mobil (Konzept, Seite 07): Liste je Epic mit Statusfilter Aktiv (Eingang, In Arbeit, Test) · Geplant · Live – kein seitliches
	 *  Scrollen; der Status steht auf der Karte, ändern im Detaildialog. */
	var MOBIL_FILTER = { aktiv: ['eingang', 'arbeit', 'test'], geplant: ['geplant'], live: ['live'] };
	function renderMobil() {
		var d = bahnenDaten();
		var f = state.mobil || 'aktiv';
		board.appendChild(el('div', { class: 'ag-m-filter', role: 'group', 'aria-label': 'Status' }, [['aktiv', 'Aktiv'], ['geplant', 'Geplant'], ['live', 'Live']].map(function (x) {
			var n = d.alle.filter(function (a) { return MOBIL_FILTER[x[0]].indexOf(a.status) >= 0; }).length;
			return el('button', { type: 'button', 'aria-pressed': f === x[0] ? 'true' : 'false', onclick: function () { state.mobil = x[0]; render(); } }, [x[1] + ' ', el('b', { text: String(n) })]);
		})));
		var leer = true;
		d.reihe.forEach(function (e) {
			var list = d.g[e].filter(function (a) { return MOBIL_FILTER[f].indexOf(a.status) >= 0; }).sort(function (x, y) { return COLS.findIndex(function (c) { return c.key === x.status; }) - COLS.findIndex(function (c) { return c.key === y.status; }) || x.pos - y.pos; });
			if (!list.length) return;
			leer = false;
			var zu = !!state.zu[e] && !state.auf[e];
			var bahn = el('section', { class: 'ag-bahn ag-m-bahn' + (zu ? ' is-zu' : ''), style: e ? '--ep:' + epicFarbe(e) : null }, [zeilenKopf(e, zu, d)]);
			if (!zu) bahn.appendChild(el('div', { class: 'ag-m-liste' }, verschachteln(list).map(function (x) { return card(x.a, x.a.status, { gruppe: e, sub: x.sub, kompakt: true, status: true }); })));
			board.appendChild(bahn);
		});
		if (leer) board.appendChild(leerBild('Nichts in dieser Auswahl.'));
	}

	var bereichSel, epicSel, werSel, filterZeile;
	function fillBereichFilter() {
		if (bereichSel && !bereichSel.matches(':focus')) options(bereichSel, state.bereiche, state.bereich, 'Alle Bereiche');
		if (epicSel && !epicSel.matches(':focus')) {
			var map = {};
			state.aufgaben.filter(function (x) { return x.art === 'epic'; }).sort(function (x, y) { return x.id - y.id; })
				.forEach(function (x) { map[x.id] = x.nr + ' · ' + kurz(x.titel, 40); });
			if (state.epic && !map[state.epic]) state.epic = 0;
			options(epicSel, map, state.epic || '', 'Alle Epics');
			epicSel.hidden = !Object.keys(map).length;
		}
	}

	function toolbar() {
		var arten = [['alle', 'Alle'], ['fehler', 'Fehler'], ['idee', 'Ideen'], ['aufgabe', 'Aufgaben'], ['frage', 'Fragen']];
		var chips = el('div', { class: 'ag-chips', role: 'group', 'aria-label': 'Art' }, arten.map(function (f) {
			return el('button', { type: 'button', class: 'ag-chip is-' + f[0], 'aria-pressed': f[0] === state.art ? 'true' : 'false', onclick: function (e) {
				state.art = f[0];
				chips.querySelectorAll('.ag-chip').forEach(function (b) { b.setAttribute('aria-pressed', b === e.currentTarget ? 'true' : 'false'); });
				render();
			} }, [f[0] === 'alle' ? null : ico(f[0]), f[1]]);
		}));
		var search = el('input', { type: 'search', placeholder: 'Suchen: Titel, Nummer (z. B. SW-218) …', 'aria-label': 'Aufgaben durchsuchen',
			oninput: function () { state.suche = search.value.trim(); render(); } });
		bereichSel = el('select', { 'aria-label': 'Bereich', onchange: function () { state.bereich = bereichSel.value; render(); } });
		epicSel = el('select', { 'aria-label': 'Epic', onchange: function () { state.epic = +epicSel.value || 0; render(); } });
		werSel = options(el('select', { 'aria-label': 'Zuständig', onchange: function () { state.wer = werSel.value; render(); } }),
			{ ich: 'Meine', claude: 'Claude', niemand: 'Ohne Zuständigen' }, '', 'Alle Zuständigen');
		var panel = el('div', { class: 'ag-filter-panel', hidden: true }, [
			el('label', null, ['Epic', epicSel]), el('label', null, ['Bereich', bereichSel]), el('label', null, ['Zuständig', werSel]),
			el('label', { class: 'ag-check' }, [el('input', { type: 'checkbox', checked: state.art === 'epic' ? true : null, onchange: function (ev) {
				state.art = ev.target.checked ? 'epic' : 'alle';
				chips.querySelectorAll('.ag-chip').forEach(function (b) { b.setAttribute('aria-pressed', b.classList.contains('is-' + state.art) ? 'true' : 'false'); });
				render();
			} }), ' Nur Epics zeigen'])
		]);
		var filterKnopf = el('button', { type: 'button', class: 'ag-tb', 'aria-expanded': 'false', onclick: function (ev) {
			ev.stopPropagation();
			panel.hidden = !panel.hidden;
			filterKnopf.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
		} }, [ico('filter'), 'Filter', el('span', { class: 'ag-tb-pfeil', text: '⌄' })]);
		document.addEventListener('click', function (ev) { if (!panel.hidden && !panel.contains(ev.target) && ev.target !== filterKnopf) { panel.hidden = true; filterKnopf.setAttribute('aria-expanded', 'false'); } });
		function ansicht(an) {
			state.gruppen = an;
			merk('gruppen', an ? '1' : '0', true);
			umsch.querySelectorAll('button').forEach(function (b, i) { b.setAttribute('aria-pressed', (i === 0) === an ? 'true' : 'false'); });
			render();
		}
		var umsch = el('div', { class: 'ag-umsch', role: 'group', 'aria-label': 'Ansicht' }, [
			el('button', { type: 'button', title: 'Eine Zeile je Epic', 'aria-pressed': state.gruppen ? 'true' : 'false', onclick: function () { ansicht(true); } }, ['Zeilen je Epic']),
			el('button', { type: 'button', title: 'Klassische Spalten', 'aria-pressed': state.gruppen ? 'false' : 'true', onclick: function () { ansicht(false); } }, [ico('raster'), 'Spalten'])
		]);
		filterZeile = el('div', { class: 'ag-filterzeile', hidden: true });
		return el('div', { class: 'ag-kopfbereich' }, [
			el('div', { class: 'ag-bar' }, [
				el('button', { type: 'button', class: 'ag-btn is-main ag-neu', onclick: function () { neu(); } }, ['+ Neue Aufgabe']),
				el('label', { class: 'ag-such' }, [ico('suche'), search]),
				chips,
				el('div', { class: 'ag-bar-rechts' }, [
					el('div', { class: 'ag-filter-wrap' }, [filterKnopf, panel]),
					umsch,
					el('button', { type: 'button', class: 'ag-tb', title: 'Erledigtes und Verworfenes', onclick: function () { archiv(); } }, [ico('archiv'), 'Archiv']),
					el('button', { type: 'button', class: 'ag-tb', title: 'Neu laden', onclick: function () { load(); } }, [ico('neu'), el('span', { class: 'ag-stamp', 'aria-live': 'polite' })])
				])
			]),
			filterZeile
		]);
	}

	// ------------------------------------------------------------ Fenster
	function field(label, kids, cls) { return el('div', { class: 'ag-f ' + (cls || '') }, [label ? el('h3', { text: label }) : null].concat(kids)); }
	function grow(ta) { ta.style.height = 'auto'; ta.style.height = Math.min(window.innerHeight * 0.6, ta.scrollHeight + 4) + 'px'; }

	function show() { if (!dlg.open) dlg.showModal(); }

	function neu(vorgabe) {
		vorgabe = vorgabe || {};
		state.offen = null;
		state.dirty = false;
		dlg.textContent = '';
		var titel = el('input', { type: 'text', class: 'ag-in-titel', maxlength: '160', placeholder: 'Kurz und klar: Was ist los / was soll passieren?', required: true });
		var text = el('textarea', { rows: '8', placeholder: 'Beschreibung: Was passiert, wo, wie oft, was wäre richtig? Screenshots kannst du danach anhängen.' });
		var art = options(el('select'), state.arten, vorgabe.art || 'fehler');
		var bereich = options(el('select'), state.bereiche, vorgabe.bereich || '', '– Bereich –');
		var prio = options(el('select'), state.prios, 2);
		var status = options(el('select'), state.status, vorgabe.status || 'eingang');
		var wer = leuteSelect(vorgabe.zustaendig || '');
		var eltern = elternSelect(null, vorgabe.eltern || 0);
		art.addEventListener('change', function () { eltern.disabled = art.value === 'epic'; if (eltern.disabled) eltern.value = ''; });
		[titel, text].forEach(function (x) { x.addEventListener('input', function () { state.dirty = true; }); });
		text.addEventListener('input', function () { grow(text); });
		function create() {
			if (!titel.value.trim()) { titel.focus(); return toast('Der Titel fehlt.', true); }
			api('aufgabe', { titel: titel.value, text: text.value, art: art.value, bereich: bereich.value, prio: +prio.value, status: status.value, zustaendig: wer.value, eltern: eltern.value })
				.then(function (j) { put(j.aufgabe); render(); toast(j.meldung); state.dirty = false; detail(j.aufgabe); state.offen = j.aufgabe.id; })
				.catch(function (e) { toast(e.message, true); });
		}
		dlg.appendChild(el('form', { class: 'ag-d', onsubmit: function (e) { e.preventDefault(); create(); } }, [
			el('header', { class: 'ag-d-head' }, [el('div', null, [el('p', { class: 'ag-d-kicker', text: 'Neue Aufgabe' }), titel]),
				el('button', { type: 'button', class: 'ag-x', 'aria-label': 'Schließen', text: '×', onclick: close })]),
			el('div', { class: 'ag-d-body' }, [
				el('div', { class: 'ag-d-main' }, [field('Beschreibung', [text])]),
				el('aside', { class: 'ag-d-side' }, [field('Art', [art]), field('Eltern-Ticket', [eltern]), field('Bereich', [bereich]), field('Priorität', [prio]), field('Status', [status]), field('Zuständig', [wer]),
					el('div', { class: 'ag-row' }, [el('button', { type: 'submit', class: 'ag-btn is-main', text: 'Anlegen' })])])
			])
		]));
		show();
		setTimeout(function () { titel.focus(); }, 30);
	}

	function open(id) {
		state.offen = id;
		state.dirty = false;
		dlg.textContent = '';
		dlg.appendChild(el('p', { class: 'ag-d-load', text: 'SW-' + id + ' wird geladen …' }));
		show();
		return api('aufgabe/' + id).then(function (a) {
			put(a);
			render();
			if (state.offen === id) detail(a);
		}).catch(function (e) { dlg.close(); toast(e.message, true); });
	}

	function detail(a) {
		dlg.textContent = '';
		state.dirty = false;

		var titel = el('input', { type: 'text', class: 'ag-in-titel', maxlength: '160', value: a.titel, 'aria-label': 'Titel' });
		var text = el('textarea', { rows: '6', class: 'ag-text', placeholder: 'Noch keine Beschreibung.', 'aria-label': 'Beschreibung' });
		text.value = a.text;
		var commits = el('input', { type: 'text', value: a.commits, placeholder: 'z. B. 3fe98f4 a7ff41c', 'aria-label': 'Commits' });
		var saveBtn = el('button', { type: 'button', class: 'ag-btn is-main', text: 'Änderungen speichern', disabled: true, onclick: saveText });
		function dirty() { state.dirty = true; saveBtn.disabled = false; }
		[titel, text, commits].forEach(function (x) { x.addEventListener('input', dirty); });
		text.addEventListener('input', function () { grow(text); });
		[titel, text, commits].forEach(function (x) { x.addEventListener('keydown', function (e) { if ((e.metaKey || e.ctrlKey) && e.key === 's') { e.preventDefault(); saveText(); } }); });
		function saveText() {
			if (!titel.value.trim()) { titel.focus(); return toast('Der Titel fehlt.', true); }
			save(a.id, { titel: titel.value, text: text.value, commits: commits.value }).then(function (j) { if (j && j.ok) { state.dirty = false; detail(j.aufgabe); } });
		}

		// Seitenleiste: Auswahlfelder speichern sofort
		function quick(name, sel, conv) {
			var alt = sel.value;
			sel.addEventListener('change', function () {
				var f = {};
				f[name] = conv ? conv(sel.value) : sel.value;
				var keep = { titel: titel.value, text: text.value, commits: commits.value, d: state.dirty };
				save(a.id, f).then(function (j) {
					if (!j || !j.ok) { sel.value = alt; return; }
					detail(j.aufgabe);
					if (keep.d) { // ungespeicherte Texte nicht verlieren
						var d = dlg.querySelector('.ag-in-titel'); if (d) d.value = keep.titel;
						var t = dlg.querySelector('.ag-text'); if (t) { t.value = keep.text; grow(t); }
						var c = dlg.querySelector('.ag-commits input'); if (c) c.value = keep.commits;
						state.dirty = true;
						var b = dlg.querySelector('.ag-save'); if (b) b.disabled = false;
					}
				});
			});
			return sel;
		}
		saveBtn.classList.add('ag-save');
		var status = quick('status', options(el('select', { 'aria-label': 'Status' }), state.status, a.status));
		var art = quick('art', options(el('select', { 'aria-label': 'Art' }), state.arten, a.art));
		var bereich = quick('bereich', options(el('select', { 'aria-label': 'Bereich' }), state.bereiche, a.bereich, '– kein Bereich –'));
		var prio = quick('prio', options(el('select', { 'aria-label': 'Priorität' }), state.prios, a.prio), Number);
		var wer = quick('zustaendig', leuteSelect(a.zustaendig));
		var eltern = quick('eltern', elternSelect(a, a.eltern), function (v) { return v ? +v : 0; });
		var schalter = el('input', { type: 'text', value: a.schalter || '', maxlength: '64', placeholder: 'z. B. verbindlichkeiten', 'aria-label': 'Schalter',
			onchange: function () {
				var v = schalter.value.trim().toLowerCase();
				save(a.id, { schalter: v }).then(function (j) { if (j && j.ok) detail(j.aufgabe); else schalter.value = a.schalter || ''; });
			} });
		var pruefen = el('input', { type: 'checkbox', checked: a.pruefen ? true : null, onchange: function () {
			save(a.id, { pruefen: pruefen.checked ? 1 : 0 }).then(function (j) { if (j && j.ok) detail(j.aufgabe); else pruefen.checked = !pruefen.checked; });
		} });

		// Kinder: Aufgaben im Epic bzw. Unteraufgaben einer Aufgabe (eine Unteraufgabe hat keine)
		var kids = null;
		if (a.ebene !== 'unteraufgabe') {
			var wort = a.art === 'epic' ? 'Aufgaben im Epic' : 'Unteraufgaben';
			var kl = a.kinder_liste || [];
			var neuTitel = el('input', { type: 'text', maxlength: '160', placeholder: a.art === 'epic' ? 'Neue Aufgabe in diesem Epic …' : 'Neue Unteraufgabe …', 'aria-label': 'Titel der neuen ' + (a.art === 'epic' ? 'Aufgabe' : 'Unteraufgabe') });
			var anh = el('input', { type: 'text', class: 'ag-in-nr', maxlength: '12', placeholder: 'SW-…', 'aria-label': 'Bestehendes Ticket anhängen' });
			var kindNeu = function () {
				if (!neuTitel.value.trim()) return neuTitel.focus();
				api('aufgabe/' + a.id + '/aufteilen', { kinder: true, teile: [{ titel: neuTitel.value }] }).then(function (j) {
					(j.aufgaben || []).forEach(put); render(); toast(j.meldung); open(a.id);
				}).catch(function (e) { toast(e.message, true); });
			};
			var kindDazu = function () {
				var m = /^\s*(?:SW-?)?(\d+)\s*$/i.exec(anh.value);
				if (!m) return toast('Nummer wie SW-12 angeben.', true);
				api('aufgabe/' + m[1], { eltern: a.id }).then(function (j) { put(j.aufgabe); render(); toast('SW-' + m[1] + ' hängt jetzt unter ' + a.nr + '.'); open(a.id); })
					.catch(function (e) { toast(e.message, true); });
			};
			neuTitel.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); kindNeu(); } });
			anh.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); kindDazu(); } });
			kids = field(wort + (kl.length ? ' (' + kl.length + ')' : ''), [
				prog(a.fortschritt),
				kl.length ? el('ul', { class: 'ag-kids' }, kl.map(function (k) {
					return el('li', { class: 'is-' + k.status }, [
						jump(k.id, k.nr),
						el('span', { class: 'ag-kid-titel', text: k.titel }),
						k.kinder ? el('small', { class: 'ag-kid-sub', title: 'Unteraufgaben erledigt/live', text: '☑ ' + (k.fortschritt ? k.fortschritt.fertig + '/' + k.fortschritt.gesamt : k.kinder) }) : null,
						k.zustaendig ? el('small', { class: 'ag-kid-wer', text: k.zustaendig }) : null,
						el('span', { class: 'ag-pill is-' + k.status, text: state.status[k.status] || k.status })
					]);
				})) : el('p', { class: 'ag-hint', text: a.art === 'epic' ? 'Noch keine Aufgaben in diesem Epic.' : 'Keine Unteraufgaben.' }),
				el('div', { class: 'ag-row ag-kid-neu' }, [neuTitel, el('button', { type: 'button', class: 'ag-btn', text: '＋ Anlegen', onclick: kindNeu }),
					anh, el('button', { type: 'button', class: 'ag-btn is-ghost', text: 'Anhängen', title: 'Bestehendes Ticket unter ' + a.nr + ' hängen', onclick: kindDazu })])
			], 'ag-kinder');
		}

		// Anhänge
		var files = el('div', { class: 'ag-files' });
		(a.dateien_liste || []).forEach(function (d) {
			var del = el('button', { type: 'button', class: 'ag-file-x', title: 'Anhang löschen', 'aria-label': d.name + ' löschen', text: '×', onclick: function (e) {
				e.preventDefault(); e.stopPropagation();
				if (!confirm('Anhang „' + d.name + '“ löschen?')) return;
				api('datei/' + d.id + '/loeschen', {}).then(function (j) { toast(j.meldung); put(j.aufgabe); render(); detail(j.aufgabe); }).catch(function (er) { toast(er.message, true); });
			} });
			files.appendChild(d.bild
				? el('a', { class: 'ag-file is-img', href: fileUrl(d), target: '_blank', rel: 'noopener', title: d.name + ' · ' + groesse(d.bytes) + ' · ' + d.wer + ', ' + datum(d.zeit) },
					[el('img', { src: fileUrl(d), alt: d.name, loading: 'lazy' }), el('span', { text: d.name }), del])
				: el('a', { class: 'ag-file', href: fileUrl(d), target: '_blank', rel: 'noopener', title: d.wer + ', ' + datum(d.zeit) },
					[el('strong', { text: '📄 ' + d.name }), el('small', { text: groesse(d.bytes) }), del]));
		});
		var picker = el('input', { type: 'file', multiple: true, hidden: true, accept: 'image/*,.txt,.log,.lua,.md,.csv,.json,.pdf,.zip,.mp4,.webm', onchange: function () { upload(a.id, picker.files); } });
		var zone = el('div', { class: 'ag-drop', tabindex: '0', role: 'button', onclick: function () { picker.click(); },
			onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); picker.click(); } },
			ondragover: function (e) { if (e.dataTransfer.types.indexOf('Files') >= 0) { e.preventDefault(); zone.classList.add('is-over'); } },
			ondragleave: function () { zone.classList.remove('is-over'); },
			ondrop: function (e) { e.preventDefault(); zone.classList.remove('is-over'); upload(a.id, e.dataTransfer.files); }
		}, ['Screenshot oder Log hierher ziehen, ', el('kbd', { text: navigator.platform.indexOf('Mac') >= 0 ? '⌘V' : 'Strg+V' }), ' zum Einfügen – oder klicken. Bis 25 MB.', picker]);

		// Kommentare
		var comments = el('ol', { class: 'ag-comments' }, (a.kommentare_liste || []).map(function (k) {
			return el('li', { class: k.wer === 'Claude' ? 'is-claude' : '' }, [el('p', { class: 'ag-c-head' }, [el('strong', { text: k.wer }), ' · ', el('time', { title: datum(k.zeit), text: ago(k.zeit) })]),
				el('div', { class: 'ag-c-text', text: k.text })]);
		}));
		var ctext = el('textarea', { rows: '3', placeholder: 'Kommentar … (⌘/Strg+Enter sendet)', 'aria-label': 'Kommentar' });
		function comment() {
			if (!ctext.value.trim()) return ctext.focus();
			api('aufgabe/' + a.id + '/kommentar', { text: ctext.value }).then(function (j) { put(j.aufgabe); render(); var keep = state.dirty; detail(j.aufgabe); state.dirty = keep; })
				.catch(function (e) { toast(e.message, true); });
		}
		ctext.addEventListener('keydown', function (e) { if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') { e.preventDefault(); comment(); } });

		// Spiel-Kontext
		var ctx = null;
		if ((a.kontext && a.kontext.length) || a.chat) {
			var dl = el('dl', { class: 'ag-meta-dl' });
			(a.kontext || []).forEach(function (r) { dl.appendChild(el('dt', { text: r[0] })); dl.appendChild(el('dd', { text: r[1] })); });
			ctx = field('Lage beim Melden im Spiel', [dl,
				a.ort && a.ort.link ? el('p', null, [el('a', { href: a.ort.link, target: '_blank', text: 'Ort auf der Karte' })]) : null,
				a.chat ? el('details', { class: 'ag-chat' }, [el('summary', { text: 'Chatverlauf aus dem Client (' + a.chat.split('\n').length + ' Zeilen)' }), el('pre', { text: a.chat })]) : null]);
		}

		// Herkunft, Verwandtes, Verlauf
		var src = [a.meldung ? 'Meldung im Spiel' : (QUELLE[a.quelle] || a.quelle)];
		if (a.meldung) src.push(' M-' + a.meldung + (a.spieler ? ' von ' + a.spieler : ''));
		else if (a.quelle === 'spiel' && a.ticket) src.push(' #' + a.ticket + (a.spieler ? ' von ' + a.spieler : ''));
		var herkunft = [el('p', null, src)];
		herkunft.push(el('p', { text: 'Angelegt ' + datum(a.erstellt) + (a.von && a.von !== 'Spiel' ? ' von ' + a.von : '') + (a.kapitel ? ' · Kapitel ' + a.kapitel : '') }));
		var verw = a.verwandt && a.verwandt.length ? field('Gehört zusammen', [el('ul', { class: 'ag-rel' }, a.verwandt.map(function (v) {
			return el('li', null, [el('button', { type: 'button', class: 'ag-link', text: v.nr, onclick: function () { if (!state.dirty || confirm('Ungespeicherte Änderungen verwerfen?')) open(v.id); } }),
				' ' + v.titel + ' ', el('span', { class: 'ag-pill is-' + v.status, text: state.status[v.status] || v.status })]);
		}))]) : null;
		var log = el('ol', { class: 'ag-log' }, (a.verlauf || []).map(function (v) {
			var t = v.art === 'anlage' ? 'angelegt' + (v.text ? ' (' + v.text + ')' : '') : (FELD[v.feld] || v.feld) + (v.text ? ': ' + v.text : ' geändert');
			return el('li', null, [el('time', { text: datum(v.zeit) }), ' ' + v.wer + ' – ' + t]);
		}));

		var head = el('header', { class: 'ag-d-head' }, [
			el('div', null, [
				(a.pfad && a.pfad.length) ? el('p', { class: 'ag-crumb' }, a.pfad.reduce(function (out, p) {
					out.push(el('span', { class: 'ag-crumb-art' + (p.art === 'epic' ? ' is-epic' : ''), text: p.art === 'epic' ? '◆ Epic' : 'Aufgabe' }), jump(p.id, p.nr), ' ' + kurz(p.titel, 50) + ' ', el('span', { class: 'ag-crumb-sep', text: '›' }), ' ');
					return out;
				}, [])) : null,
				el('p', { class: 'ag-d-kicker' }, [el('strong', { text: a.nr }), ' · ', el('span', { class: 'ag-art is-' + a.art, text: state.arten[a.art] || a.art }), a.ebene === 'unteraufgabe' ? el('span', { class: 'ag-b is-sub', text: '↳ Unteraufgabe' }) : null, ' · ', el('span', { class: 'ag-pill is-' + a.status, text: state.status[a.status] }), ' · zuletzt geändert ' + ago(a.geaendert)]),
				titel
			]),
			el('button', { type: 'button', class: 'ag-x', 'aria-label': 'Schließen', text: '×', onclick: close })
		]);

		dlg.appendChild(el('div', { class: 'ag-d' }, [
			head,
			el('div', { class: 'ag-d-body' }, [
				el('div', { class: 'ag-d-main' }, [
					field('Beschreibung', [text, el('div', { class: 'ag-row' }, [saveBtn,
						el('button', { type: 'button', class: 'ag-btn is-ghost', text: 'Aufteilen …', title: 'Mehrere Punkte in einer Meldung? Jeder wird eine eigene Aufgabe – oder eine Unteraufgabe.', onclick: function () {
							if (state.dirty && !confirm('Ungespeicherte Änderungen verwerfen?')) return;
							aufteilen(a);
						} })])]),
					a.ticket && TK ? spielTicket(a.ticket, a.erstellt) : null,
					kids,
					field('Anhänge' + (a.dateien_liste && a.dateien_liste.length ? ' (' + a.dateien_liste.length + ')' : ''), [files, zone]),
					field('Kommentare' + (a.kommentare_liste && a.kommentare_liste.length ? ' (' + a.kommentare_liste.length + ')' : ''),
						[comments, ctext, el('div', { class: 'ag-row' }, [el('button', { type: 'button', class: 'ag-btn', text: 'Kommentieren', onclick: comment })])]),
					ctx
				]),
				el('aside', { class: 'ag-d-side' }, [
					field('Status', [status, el('label', { class: 'ag-check', title: 'Live-Karten gehen sonst nach 7 Tagen ohne Rückmeldung von selbst auf Erledigt' }, [pruefen, ' Nachprüfung offen'])]),
					field('Art', [art]), field('Eltern-Ticket', [eltern]), field('Bereich', [bereich]), field('Priorität', [prio]), field('Zuständig', [wer]),
					field('Commits', [commits], 'ag-commits'),
					field('Schalter', [schalter, a.schalter ? schalterBadge(a, true) : el('small', { class: 'ag-hint', text: 'Neuerung hinter einem Schalter? Name eintragen (docs/schalter.md).' })]),
					field('Herkunft', herkunft),
					verw,
					field('Verlauf', [log])
				])
			])
		]));
		setTimeout(function () { grow(text); }, 0);
	}

	/** Kasten „Spiel-Ticket“ (SW-646): Stand im Spiel, Antwort an den Spieler, Zuständig, Notiz, Schließen/Öffnen, Bot-Meldung.
	 *  Lädt sich selbst nach und ersetzt nach jeder Aktion nur sich selbst – ungespeicherte Änderungen an der Aufgabe bleiben. */
	function spielTicket(id, erstellt) {
		var box = el('div', { class: 'ag-f ag-tk' }, [el('h3', { text: 'Spiel-Ticket #' + id }), el('p', { class: 'ag-hint', text: 'Wird geladen …' })]);
		var aufgabe = state.offen;
		function laden() {
			return tkApi('ticket/' + id).then(function (t) {
				if (state.offen !== aufgabe) return;
				// Der Core vergibt Nummern gelöschter Tickets neu – anderes Ticket, wenn die Erstellzeit nicht passt
				if (erstellt && t.erstellt !== erstellt) throw new Error('Das Ticket wurde im Spiel gelöscht; die Nummer #' + id + ' gehört inzwischen einem anderen Ticket.');
				zeichnen(t);
			}).catch(function (e) { box.replaceChildren(el('h3', { text: 'Spiel-Ticket #' + id }), el('p', { class: 'ag-hint', text: e.message })); });
		}
		function act(aktion, extra) {
			if (state.busy) return Promise.resolve(null);
			state.busy = true;
			root.classList.add('is-busy');
			var body = { id: id, aktion: aktion };
			Object.keys(extra || {}).forEach(function (k) { body[k] = extra[k]; });
			return tkApi('aktion', body).then(function (j) {
				if (j.meldung) toast(j.meldung, !j.ok);
				if (j.ok) {
					var a = byId(aufgabe);
					if (a && j.ticket) { a.tk_stand = j.ticket.status; render(); }
					if (aktion === 'loeschen') box.replaceChildren(el('h3', { text: 'Spiel-Ticket #' + id }), el('p', { class: 'ag-hint', text: 'Im Spiel gelöscht.' }));
					else laden();
				}
				return j;
			}).catch(function (e) { toast(e.message, true); return null; })
			.finally(function () { state.busy = false; root.classList.remove('is-busy'); });
		}
		function zeichnen(t) {
			var closed = t.status === 'erledigt', answered = t.status === 'beantwortet', s = t.spieler;
			var kids = [el('h3', null, ['Spiel-Ticket #' + t.id + ' ', el('span', { class: 'ag-tk-stand is-' + t.status, text: TK_STAND[t.status] || t.status }),
				t.dringend ? el('span', { class: 'ag-b is-prio4', text: 'Dringend' }) : null])];
			kids.push(el('p', { class: 'ag-tk-wer' }, [el('strong', { style: 'color:' + s.farbe, text: s.name }), ' · ', s.online ? 'online' + (s.gebiet ? ' in ' + s.gebiet : '') : 'offline',
				' · Stufe ' + (s.level || '?') + ' ' + [s.rasse, s.klasse].filter(Boolean).join(' '), ' · Konto ', el('code', { text: s.konto || '–' }),
				s.link ? ' · ' : null, s.link ? el('a', { href: s.link, target: '_blank', text: 'Charakterseite' }) : null]));
			if (t.mehr_hilfe) kids.push(el('p', { class: 'ag-tk-warn', text: 'Der Spieler hat „Ich brauche weitere Hilfe“ angekreuzt.' }));
			if (t.text) kids.push(el('details', { class: 'ag-tk-anliegen' }, [el('summary', { text: 'Text im Spiel (aktuell)' }), el('blockquote', { text: t.text })]));

			// Bot-Meldung: Täter und gebündelte Vorfälle
			if (t.bot && t.meldungen && t.meldungen.length) {
				var tt = t.bot.taeter;
				kids.push(el('div', { class: 'ag-tk-bot' }, [
					el('p', null, ['Bot-Meldung ' + t.bot.art + ' gegen ', el('strong', { style: 'color:' + tt.farbe, text: tt.name }), ' · Stufe ' + (tt.stufe || '?') + ' · Konto ',
						el('code', { text: tt.konto || '–' }), ' · ' + (tt.online ? 'online' : 'offline'), tt.link ? ' · ' : null, tt.link ? el('a', { href: tt.link, target: '_blank', text: 'Charakterseite' }) : null]),
					el('p', { class: 'ag-hint', text: 'Gemeldet von ' + s.name + ' (Bot). Eine Antwort ginge an den Bot – den Täter erreichst du im Spiel per Flüstern oder Brief.' }),
					el('ol', { class: 'ag-tk-inc' }, t.meldungen.map(function (m) {
						return el('li', null, [el('p', null, [el('time', { text: datum(m.zeit) }), ' · ' + m.quelle + (m.art !== t.bot.art ? ' · ' + m.art : '')]),
							el('blockquote', { text: m.text }),
							m.ki ? el('p', { class: 'ag-hint', text: 'KI: Schwere ' + m.ki.schwere + ' von 3' + (m.ki.kategorie ? ' · ' + m.ki.kategorie : '') + (m.ki.grund ? ' – ' + m.ki.grund : '') }) : null,
							m.kontext ? el('details', null, [el('summary', { text: m.art === 'Griefing' ? 'Getötete Bots' : 'Letzte Nachrichten des Täters' }), el('pre', { text: m.kontext })]) : null]);
					}))]));
			}

			// Antwort an den Spieler
			if (!t.bot) {
				var ans = el('textarea', { rows: '5', maxlength: '3900', disabled: closed ? true : null, 'aria-label': 'Antwort an ' + s.name,
					placeholder: 'Hallo ' + s.name + ', …\n\nDie Antwort erscheint im Spiel im Fenster „GM-Antwort“.' });
				ans.value = t.antwort;
				var cnt = el('small', { class: 'ag-hint' });
				var count = function () { cnt.textContent = ans.value.length + ' / 3900'; };
				ans.addEventListener('input', count);
				count();
				kids.push(el('h4', { text: 'Antwort an ' + s.name }), ans,
					closed ? null : el('p', { class: 'ag-hint', text: answered ? 'Schon verschickt. Änderungen sieht der Spieler, wenn er das Ticket-Fenster öffnet oder sich neu einloggt.'
						: s.online ? s.name + ' ist online und sieht die Antwort sofort.' : s.name + ' ist offline und bekommt die Antwort beim nächsten Einloggen.' }),
					closed ? null : el('div', { class: 'ag-row' }, [
						answered ? null : el('button', { type: 'button', class: 'ag-btn is-main', text: 'Antwort senden', onclick: function () {
							if (!ans.value.trim()) { ans.focus(); return toast('Schreib erst eine Antwort.', true); }
							act('senden', { text: ans.value });
						} }),
						el('button', { type: 'button', class: 'ag-btn is-ghost', text: answered ? 'Änderung speichern' : 'Entwurf speichern', onclick: function () { act('entwurf', { text: ans.value }); } }),
						cnt]));
			}

			// Zuständig (GM-Charakter im Spiel) und interne Notiz
			if (!closed && !answered) {
				var sel = el('select', { 'aria-label': 'Zuständiger GM-Charakter' });
				sel.appendChild(el('option', { value: '0', text: '– GM-Charakter wählen –' }));
				(t.gms || []).forEach(function (g) { sel.appendChild(el('option', { value: String(g.guid), text: g.name + ' (' + g.konto + ')' + (g.online ? ' · online' : '') })); });
				sel.value = String(t.zustaendig ? t.zustaendig.guid : (t.ich || 0));
				kids.push(el('h4', { text: 'Im Spiel zuständig' }), el('div', { class: 'ag-row' }, [sel,
					el('button', { type: 'button', class: 'ag-btn', text: t.zustaendig ? 'Neu zuweisen' : 'Übernehmen', onclick: function () {
						if (!+sel.value) return toast('Erst einen GM-Charakter wählen.', true);
						act('zuweisen', { an: +sel.value });
					} }),
					t.zustaendig ? el('button', { type: 'button', class: 'ag-btn is-ghost', text: 'Freigeben', onclick: function () { act('freigeben'); } }) : null]));
			} else kids.push(el('p', { class: 'ag-hint', text: 'Zuständig im Spiel: ' + (t.zustaendig ? t.zustaendig.name : 'niemand') }));
			var note = el('input', { type: 'text', maxlength: '500', value: t.notiz, disabled: closed ? true : null, placeholder: 'Notiz im Spiel – nur GMs sehen sie (.ticket viewid)', 'aria-label': 'Notiz im Spiel' });
			kids.push(el('h4', { text: 'Notiz im Spiel' }), el('div', { class: 'ag-row' }, [note,
				closed ? null : el('button', { type: 'button', class: 'ag-btn is-ghost', text: 'Speichern', onclick: function () { act('notiz', { text: note.value }); } })]));

			// Weitere Aktionen
			var more = [];
			if (!closed && !answered && !t.dringend) more.push(el('button', { type: 'button', class: 'ag-btn is-ghost', text: 'Als dringend markieren', onclick: function () {
				if (confirm('Ticket #' + t.id + ' als dringend markieren? Das lässt sich im Spiel nicht zurücknehmen.')) act('dringend');
			} }));
			if (!closed && !answered) more.push(el('button', { type: 'button', class: 'ag-btn is-ghost', text: 'Im Spiel ohne Antwort schließen', onclick: function () {
				if (confirm('Ticket #' + t.id + ' im Spiel ohne Antwort schließen?')) act('schliessen');
			} }));
			if (closed) more.push(el('button', { type: 'button', class: 'ag-btn', text: 'Im Spiel wieder öffnen', onclick: function () {
				if (confirm('Ticket #' + t.id + ' im Spiel wieder öffnen?')) act('oeffnen');
			} }));
			if (closed && t.admin) more.push(el('button', { type: 'button', class: 'ag-btn is-ghost', text: 'Im Spiel löschen', onclick: function () {
				if (confirm('Ticket #' + t.id + ' im Spiel endgültig löschen? Die Aufgabe hier bleibt.')) act('loeschen');
			} }));
			if (more.length) kids.push(el('div', { class: 'ag-row' }, more));

			// Verlauf der Ticket-Aktionen (Website) und andere Tickets des Spielers
			var log = (t.verlauf || []).map(function (v) {
				var txt = TK_AKTION[v.aktion] || v.aktion;
				if (v.aktion === 'zuweisen' || v.aktion === 'freigeben') txt += ' ' + (v.text || '–');
				else if (v.aktion === 'notiz') txt += ': „' + v.text + '“';
				return el('li', null, [el('time', { text: datum(v.zeit) }), ' ' + v.wer + ' ' + txt]);
			});
			if (closed && t.grund) log.push(el('li', null, [el('time', { text: datum(t.geaendert) }), ' ' + t.grund]));
			if (log.length) kids.push(el('details', null, [el('summary', { text: 'Verlauf im Spiel (' + log.length + ')' }), el('ol', { class: 'ag-log' }, log)]));
			if (t.andere && t.andere.length) kids.push(el('details', null, [el('summary', { text: t.andere.length + ' weitere Tickets von ' + s.name }),
				el('ul', null, t.andere.map(function (o) { return el('li', { text: '#' + o.id + ' · ' + (TK_STAND[o.status] || o.status) + ' · ' + datum(o.erstellt) + ' – ' + o.text }); }))]));
			box.replaceChildren.apply(box, kids);
		}
		laden();
		return box;
	}

	function upload(id, list) {
		if (!list || !list.length) return;
		var fd = new FormData();
		for (var i = 0; i < list.length; i++) fd.append('datei[]', list[i], list[i].name || 'bild.png');
		toast(list.length === 1 ? 'Lade hoch …' : list.length + ' Dateien werden hochgeladen …');
		return api('aufgabe/' + id + '/datei', null, fd).then(function (j) {
			toast(j.meldung, !j.ok);
			if (j.aufgabe) { put(j.aufgabe); render(); if (state.offen === id) { var keep = state.dirty; detail(j.aufgabe); state.dirty = keep; } }
		}).catch(function (e) { toast(e.message, true); });
	}

	// Einfügen aus der Zwischenablage (Screenshot) ins offene Fenster
	document.addEventListener('paste', function (e) {
		if (!dlg || !dlg.open || !state.offen || !e.clipboardData) return;
		var out = [];
		Array.prototype.forEach.call(e.clipboardData.items || [], function (it) {
			if (it.kind === 'file') { var f = it.getAsFile(); if (f) out.push(f); }
		});
		if (!out.length) return;
		e.preventDefault();
		var stamp = new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-');
		upload(state.offen, out.map(function (f, i) {
			return f.name && f.name !== 'image.png' ? f : new File([f], 'screenshot-' + stamp + (i ? '-' + i : '') + '.' + ((f.type.split('/')[1] || 'png').replace('jpeg', 'jpg')), { type: f.type });
		}));
	});

	/** Eine Meldung mit mehreren Punkten in mehrere Aufgaben aufteilen (Absätze als Vorschlag). */
	function aufteilen(a) {
		dlg.textContent = '';
		var paras = (a.text || '').split(/\n\s*\n/).map(function (s) { return s.trim(); }).filter(Boolean);
		if (paras.length < 2) paras = a.art === 'epic' ? [''] : [a.text || '', ''];
		var list = el('ol', { class: 'ag-parts' });
		var kannKinder = a.ebene !== 'unteraufgabe';
		var alsKinder = el('input', { type: 'checkbox', checked: a.art === 'epic' ? true : null, disabled: !kannKinder || a.art === 'epic' ? true : null });
		var hint = el('p', { class: 'ag-hint' });
		var hintText = function () {
			hint.textContent = alsKinder.checked
				? a.nr + ' bleibt, wie es ist. Jeder Teil wird ' + (a.art === 'epic' ? 'eine Aufgabe in diesem Epic' : 'eine Unteraufgabe von ' + a.nr) + ' – mit derselben Herkunft (Spiel-Ticket, Lage, Chat).'
				: 'Jeder Teil wird eine eigene Aufgabe. Teil 1 bleibt ' + a.nr + ', die übrigen bekommen neue Nummern – mit derselben Herkunft (Spiel-Ticket, Lage, Chat). Anhänge und Kommentare bleiben bei ' + a.nr + '.';
		};
		alsKinder.addEventListener('change', hintText);
		hintText();
		function firstLine(s) { var l = (s.split('\n')[0] || '').replace(/\s+/g, ' ').trim(); return l.length > 90 ? l.slice(0, 87).replace(/\s+\S*$/, '') + ' …' : l.replace(/[ .:;,]+$/, ''); }
		function part(t, i) {
			var ti = el('input', { type: 'text', maxlength: '160', value: i === 0 && paras.length < 2 ? a.titel : firstLine(t), placeholder: 'Titel', 'aria-label': 'Titel' });
			var tx = el('textarea', { rows: '3', 'aria-label': 'Beschreibung' });
			tx.value = t;
			var arten = {};
			Object.keys(state.arten).forEach(function (k) { if (k !== 'epic') arten[k] = state.arten[k]; });
			var ar = options(el('select', { 'aria-label': 'Art' }), arten, a.art === 'epic' ? 'aufgabe' : a.art);
			var be = options(el('select', { 'aria-label': 'Bereich' }), state.bereiche, a.bereich, '– Bereich –');
			var li = el('li', { class: 'ag-part' }, [
				el('div', { class: 'ag-row' }, [ti, ar, be, el('button', { type: 'button', class: 'ag-btn is-ghost', title: 'Teil entfernen', text: '×', onclick: function () { li.remove(); } })]),
				tx
			]);
			li._get = function () { return { titel: ti.value, text: tx.value, art: ar.value, bereich: be.value, prio: a.prio }; };
			setTimeout(function () { grow(tx); }, 0);
			return li;
		}
		paras.forEach(function (p, i) { list.appendChild(part(p, i)); });
		dlg.appendChild(el('div', { class: 'ag-d' }, [
			el('header', { class: 'ag-d-head' }, [
				el('div', null, [el('p', { class: 'ag-d-kicker', text: a.nr + ' aufteilen' }), el('h2', { text: a.titel })]),
				el('button', { type: 'button', class: 'ag-x', 'aria-label': 'Schließen', text: '×', onclick: function () { open(a.id); } })
			]),
			el('div', { class: 'ag-d-split' }, [
				kannKinder ? el('label', { class: 'ag-check' }, [alsKinder, ' Als ' + (a.art === 'epic' ? 'Aufgaben in diesem Epic' : 'Unteraufgaben') + ' anlegen (' + a.nr + ' bleibt unverändert)']) : null,
				hint,
				list,
				el('div', { class: 'ag-row' }, [
					el('button', { type: 'button', class: 'ag-btn is-ghost', text: '＋ Teil', onclick: function () { list.appendChild(part('', list.children.length)); } }),
					el('button', { type: 'button', class: 'ag-btn is-main', text: 'Aufteilen', onclick: function () {
						var teile = Array.prototype.map.call(list.children, function (li) { return li._get(); }).filter(function (t) { return t.titel.trim(); });
						if (teile.length < (alsKinder.checked ? 1 : 2)) return toast(alsKinder.checked ? 'Es braucht mindestens einen Teil mit Titel.' : 'Es braucht mindestens zwei Teile mit Titel.', true);
						api('aufgabe/' + a.id + '/aufteilen', { teile: teile, kinder: alsKinder.checked }).then(function (j) {
							(j.aufgaben || []).forEach(put);
							render();
							toast(j.meldung);
							open(a.id);
						}).catch(function (e) { toast(e.message, true); });
					} }),
					el('button', { type: 'button', class: 'ag-btn is-ghost', text: 'Abbrechen', onclick: function () { open(a.id); } })
				])
			])
		]));
	}

	// ------------------------------------------------------------ Archiv (SW-245)
	function archiv(f) {
		f = f || { q: '', art: '', bereich: '', seite: 1, epic: 0 };
		state.offen = null;
		state.dirty = false;
		dlg.textContent = '';
		var such = el('input', { type: 'search', class: 'ag-search', value: f.q || '', placeholder: 'Suche nach Nummer, Titel oder Epic …', 'aria-label': 'Archiv durchsuchen' });
		var art = options(el('select', { 'aria-label': 'Art' }), state.arten, f.art, 'Alle Arten');
		var ber = options(el('select', { 'aria-label': 'Bereich' }), state.bereiche, f.bereich, 'Alle Bereiche');
		var epics = {};
		state.aufgaben.filter(function (x) { return x.art === 'epic' || x.kinder; }).sort(function (x, y) { return x.id - y.id; }).forEach(function (x) { epics[x.id] = x.nr + ' ' + kurz(x.titel, 34); });
		if (f.epic && !epics[f.epic]) epics[f.epic] = 'SW-' + f.epic;
		var ep = options(el('select', { 'aria-label': 'Epic' }), epics, f.epic || '', 'Alle Epics');
		var anzahl = el('span', { class: 'ag-arch-zahl' });
		var koerper = el('tbody');
		var fuss = el('div', { class: 'ag-arch-fuss' });
		var t;
		function neu(seite) { f = { q: such.value.trim(), art: art.value, bereich: ber.value, epic: +ep.value || 0, seite: seite || 1 }; laden(); }
		such.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { neu(1); }, 300); });
		[art, ber, ep].forEach(function (x) { x.addEventListener('change', function () { neu(1); }); });
		function laden() {
			var qs = 'archiv?seite=' + f.seite + (f.q ? '&q=' + encodeURIComponent(f.q) : '') + (f.art ? '&art=' + f.art : '') + (f.bereich ? '&bereich=' + f.bereich : '') + (f.epic ? '&epic=' + f.epic : '');
			api(qs).then(function (j) {
				koerper.textContent = '';
				fuss.textContent = '';
				anzahl.textContent = j.gesamt + (j.gesamt === 1 ? ' Ticket' : ' Tickets');
				if (!j.aufgaben.length) { koerper.appendChild(el('tr', null, [el('td', { colspan: '5' }, [leerBild('Nichts gefunden.', 'archiv')])])); return; }
				j.aufgaben.forEach(function (a) {
					var zeile = el('tr', { class: a.status === 'verworfen' ? 'is-weg' : '', tabindex: '0', onclick: function () { open(a.id); },
						onkeydown: function (e) { if (e.key === 'Enter') open(a.id); } }, [
						el('td', { class: 'ag-arch-nr', text: a.nr }),
						el('td', { class: 'ag-arch-art is-' + a.art, text: state.arten[a.art] || a.art }),
						el('td', { class: 'ag-arch-titel', text: a.titel, title: a.titel }),
						el('td', { class: 'ag-arch-epic', text: a.eltern ? a.eltern_nr : '–', title: a.eltern ? a.eltern_titel : '' }),
						el('td', { class: 'ag-arch-datum', text: (a.status === 'verworfen' ? 'verworfen · ' : '') + datum(a.erledigt || a.geaendert) })
					]);
					koerper.appendChild(zeile);
				});
				fuss.appendChild(el('span', { text: 'Seite ' + j.seite + ' / ' + j.seiten }));
				fuss.appendChild(el('span', { class: 'ag-arch-blaettern' }, [
					j.seite > 1 ? el('button', { type: 'button', class: 'ag-tb', text: '‹ Neuere', onclick: function () { neu(j.seite - 1); } }) : null,
					j.seite < j.seiten ? el('button', { type: 'button', class: 'ag-tb', text: 'Ältere ›', onclick: function () { neu(j.seite + 1); } }) : null
				]));
			}).catch(function (e) { koerper.textContent = ''; koerper.appendChild(el('tr', null, [el('td', { colspan: '5', class: 'sw-notice', text: e.message })])); });
		}
		dlg.appendChild(el('div', { class: 'ag-d ag-arch' }, [
			el('header', { class: 'ag-arch-kopf' }, [el('h2', { text: 'Archiv' }), anzahl, el('button', { type: 'button', class: 'ag-x', 'aria-label': 'Schließen', text: '×', onclick: close })]),
			such,
			el('div', { class: 'ag-arch-filter' }, [art, ber, ep]),
			el('div', { class: 'ag-arch-tabelle' }, [el('table', null, [
				el('thead', null, [el('tr', null, ['Nummer', 'Art', 'Titel', 'Epic', 'Datum'].map(function (h) { return el('th', { scope: 'col', text: h }); }))]),
				koerper
			])]),
			fuss
		]));
		show();
		laden();
		setTimeout(function () { such.focus(); }, 30);
	}

	function close(force) {
		if (force !== true && state.dirty && !confirm('Ungespeicherte Änderungen verwerfen?')) return;
		state.offen = null;
		state.dirty = false;
		dlg.close();
	}

	// ------------------------------------------------------------ Start
	root.textContent = '';
	// Seitenkopf wie im Mockup: Untertitel unter der Seitenüberschrift (WordPress-Titel), Abstände regelt aufgaben.css
	// Seitenkopf mit Kopfbild je Zeitalter (SW-266) – im Board selbst, damit er so breit ist wie die Spalten, egal in welchem
	// Theme-Block der WordPress-Titel steht; der Titel wandert hinein, sein alter Block wird ausgeblendet, wenn er leer bleibt.
	var h1 = document.querySelector('h1.wp-block-post-title');
	var BILD = (document.querySelector('script[src*="/features/aufgaben.js"]') || {}).src || '';
	BILD = BILD ? BILD.replace(/aufgaben\.js.*$/, 'bilder/') : '';
	var era = /\bsw-era-(tbc|wotlk)\b/.exec(document.body.className);
	var kopf = el('header', { class: 'ag-seitenkopf', style: BILD ? '--ag-kopfbild:url("' + BILD + 'ticketboard-kopf-' + (era ? era[1] : 'classic') + '.webp")' : null });
	if (h1) {
		var alt = h1.parentNode;
		kopf.appendChild(h1);
		// leer gewordene Theme-Blöcke über dem Board ausblenden (sonst bleibt ihr Innenabstand als Leerraum)
		while (alt && alt.tagName !== 'MAIN' && !alt.contains(root) && ![].some.call(alt.children, function (k) { return k.offsetParent !== null || k.tagName === 'SCRIPT'; })) {
			alt.style.display = 'none';
			alt = alt.parentNode;
		}
	} else kopf.appendChild(el('h1', { class: 'wp-block-post-title', text: 'Ticketboard' }));
	kopf.appendChild(el('p', { class: 'ag-seiten-unter', text: 'Fehler, Ideen und Vorhaben der Silberwacht – vom Eingang bis live' }));
	kopf.appendChild(el('div', { class: 'ag-gesamt', hidden: true }));
	root.appendChild(kopf);
	root.appendChild(toolbar());
	board = el('div', { class: 'ag-board' });
	root.appendChild(board);
	dlg = el('dialog', { class: 'sw-ag-dlg', 'aria-label': 'Aufgabe' });
	dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
	dlg.addEventListener('mousedown', function (e) { if (e.target === dlg) close(); });
	document.body.appendChild(dlg);
	toastBox = el('div', { class: 'sw-ag-toasts', 'aria-live': 'polite' });
	document.body.appendChild(toastBox);
	window.addEventListener('beforeunload', function (e) { if (state.dirty) { e.preventDefault(); e.returnValue = ''; } });
	// Direkt verlinkbar: /aufgaben/#SW-12
	load().then(function () {
		var m = /^#SW-(\d+)$/i.exec(location.hash);
		if (m) open(+m[1]);
	});
	setInterval(function () {
		if (document.hidden || state.busy || state.drag) return;
		load(true);
	}, 30000);
	document.addEventListener('visibilitychange', function () { if (!document.hidden) load(true); });
	if (window.matchMedia) { var mq = window.matchMedia('(max-width: 700px)'); (mq.addEventListener ? mq.addEventListener('change', render) : mq.addListener(render)); }
})();
