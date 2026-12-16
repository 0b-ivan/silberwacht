/* Bildarchiv (/bildarchiv/): Herkunft, Filter, Suche, Raster und Großansicht. Daten aus <script id="sw-ba-daten"> (features/bildarchiv.php).
   Adresse merkt sich den Zustand: ?tag=art:wert (mehrfach mit Komma), ?q=Suche, ?bild=<id> öffnet ein Bild.
   Großansicht (SW-761): Angaben (Herkunft, aufgenommen, von wem, Größe, Verwendung), „Sieht ähnlich aus“ über den Bild-Fingerabdruck
   (dHash, b.h) und „Verwandte Bilder“ über gemeinsame Schlagworte und unsichtbare Bezüge (gleiche Geschichte, Bot, Kreatur: b.r). */
(function () {
  'use strict';
  const wurzel = document.querySelector('.sw-ba-galerie');
  const quelle = document.getElementById('sw-ba-daten');
  if (!wurzel || !quelle) return;
  let D;
  try { D = JSON.parse(quelle.textContent); } catch (e) { return; }
  const bilder = D.bilder || [], arten = D.arten || {}, motivName = D.motiv || {}, von = D.von || {};
  const SEITE = 60;
  const $ = (s, el) => (el || wurzel).querySelector(s);
  const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };
  const falte = s => s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ß/g, 'ss');
  const art = t => t.slice(0, t.indexOf(':'));
  const wert = t => { const a = art(t), w = t.slice(a.length + 1); return a === 'motiv' ? (motivName[w] || w.charAt(0).toUpperCase() + w.slice(1)) : w; };
  const herkunftVon = b => (b.s.find(t => art(t) === 'herkunft') || '').slice(9);
  const zahl = n => n.toLocaleString('de-DE');
  bilder.forEach(b => { b._f = falte(b.t + ' ' + b.s.map(wert).join(' ') + ' ' + (b.u || '')); });

  const p = new URLSearchParams(location.search);
  let aktiv = (p.get('tag') || '').split(',').filter(t => t.includes(':'));
  let suche = p.get('q') || '';
  let gezeigt = SEITE, treffer = [];

  const zaehler = {};
  bilder.forEach(b => b.s.forEach(t => { (zaehler[art(t)] = zaehler[art(t)] || {})[t] = (zaehler[art(t)][t] || 0) + 1; }));

  // Herkunft als Pillen mit Anzahl (wie die Filter der Wochenaufgaben); „Alle“ hebt nur diesen Filter auf
  const herkunftLeiste = $('.ba-herkunft');
  const herkunftKnoepfe = [];
  const pille = (name, n, tag) => {
    const k = el('button', 'sw-chip ba-pille'); k.type = 'button'; k.dataset.tag = tag;
    k.append(el('span', null, name), el('span', 'ba-pille-n', zahl(n)));
    k.addEventListener('click', () => { aktiv = aktiv.filter(t => art(t) !== 'herkunft'); if (tag) aktiv.push(tag); neu(); });
    herkunftKnoepfe.push(k); herkunftLeiste.append(k);
  };
  pille('Alle', bilder.length, '');
  const REIHE = ['Konzeptkunst', 'Zeitungsstich', 'Eingesandt', 'Platzhalterbild'];   // Platzhalter zuletzt, Unbekanntes dahinter
  const rang = t => { const r = REIHE.indexOf(wert(t)); return r < 0 ? REIHE.length : r; };
  Object.entries(zaehler.herkunft || {}).sort((x, y) => rang(x[0]) - rang(y[0])).forEach(([t, n]) => pille(wert(t), n, t));

  // Auswahllisten je Schlagwort-Art (mit Anzahl): vier Hauptfilter in einer Zeile, der Rest hinter „Mehr Filter“
  const HAUPT = ['erweiterung', 'bildart', 'motiv', 'ort'];
  const filter = $('.ba-filter');
  const haupt = el('div', 'ba-haupt'), mehr = el('div', 'ba-mehrfilter');
  const knopf = el('button', 'ba-mehrknopf', 'Mehr Filter'); knopf.type = 'button'; knopf.setAttribute('aria-expanded', 'false');
  mehr.hidden = true; mehr.id = 'ba-mehrfilter'; knopf.setAttribute('aria-controls', mehr.id);
  knopf.addEventListener('click', () => { mehr.hidden = !mehr.hidden; knopf.setAttribute('aria-expanded', String(!mehr.hidden)); });
  Object.keys(arten).forEach(a => {
    const werte = zaehler[a];
    if (a === 'herkunft' || !werte || Object.keys(werte).length < 2) return;
    const sel = el('select'); sel.dataset.art = a; sel.setAttribute('aria-label', arten[a]);
    sel.append(new Option(arten[a], ''));
    Object.keys(werte).sort((x, y) => wert(x).localeCompare(wert(y), 'de')).forEach(t => sel.append(new Option(wert(t) + ' (' + werte[t] + ')', t)));
    sel.addEventListener('change', () => { aktiv = aktiv.filter(t => art(t) !== a); if (sel.value) aktiv.push(sel.value); neu(); });
    (HAUPT.includes(a) ? haupt : mehr).append(sel);
  });
  if (mehr.children.length) haupt.append(knopf);
  filter.append(haupt, mehr);
  const eingabe = $('.ba-suche input');
  eingabe.value = suche;
  let warte;
  eingabe.addEventListener('input', () => { clearTimeout(warte); warte = setTimeout(() => { suche = eingabe.value.trim(); neu(); }, 180); });

  function merken(bild) {
    const q = new URLSearchParams();
    if (aktiv.length) q.set('tag', aktiv.join(','));
    if (suche) q.set('q', suche);
    if (bild) q.set('bild', bild);
    const s = q.toString();
    history.replaceState(null, '', location.pathname + (s ? '?' + s : ''));
  }

  function neu() { gezeigt = SEITE; zeichnen(); merken(); }

  function kachel(b, beiKlick) {
    const k = el('button', 'ba-kachel'); k.type = 'button';
    const rahmen = el('span', 'ba-bild');
    const img = el('img'); img.src = b.k; img.alt = ''; img.loading = 'lazy'; img.decoding = 'async'; img.width = b.kw; img.height = b.kh;
    rahmen.append(img);
    const unter = el('span', 'ba-unter');
    unter.append(el('em', null, herkunftVon(b) || 'Bild'), el('b', null, b.t));
    k.append(rahmen, unter);
    k.setAttribute('aria-label', b.t);
    k.addEventListener('click', beiKlick);
    return k;
  }

  function zeichnen() {
    const worte = falte(suche).split(/\s+/).filter(Boolean);
    treffer = bilder.filter(b => aktiv.every(t => b.s.includes(t)) && worte.every(w => b._f.includes(w)));
    const her = aktiv.find(t => art(t) === 'herkunft') || '';
    herkunftKnoepfe.forEach(k => k.setAttribute('aria-pressed', String(k.dataset.tag === her)));
    filter.querySelectorAll('select').forEach(s => { const t = aktiv.find(x => art(x) === s.dataset.art); s.value = t && [...s.options].some(o => o.value === t) ? t : ''; });
    const imMehr = [...mehr.querySelectorAll('select')].filter(s => s.value).length;
    knopf.textContent = 'Mehr Filter' + (imMehr ? ' (' + imMehr + ')' : '');
    filter.querySelectorAll('select').forEach(s => s.classList.toggle('is-an', !!s.value));
    const chips = $('.ba-aktiv'); chips.textContent = '';
    aktiv.filter(t => art(t) !== 'herkunft').forEach(t => {
      const c = el('button', 'ba-chip'); c.type = 'button';
      c.append(el('b', null, (arten[art(t)] || art(t)) + ':'), document.createTextNode(wert(t) + ' ×'));
      c.addEventListener('click', () => { aktiv = aktiv.filter(x => x !== t); neu(); });
      chips.append(c);
    });
    if (aktiv.length > 1 || (aktiv.length && suche)) {
      const c = el('button', 'ba-chip is-leer', 'Alle Filter löschen'); c.type = 'button';
      c.addEventListener('click', () => { aktiv = []; suche = ''; eingabe.value = ''; neu(); });
      chips.append(c);
    }
    $('.ba-zahl').textContent = treffer.length === bilder.length ? zahl(bilder.length) + ' Bilder'
      : treffer.length ? zahl(treffer.length) + ' von ' + zahl(bilder.length) + ' Bildern' : 'Keine Bilder zu diesen Filtern.';
    const raster = $('.ba-raster'); raster.textContent = '';
    treffer.slice(0, gezeigt).forEach((b, i) => { const k = kachel(b, () => oeffnen(i)); k.setAttribute('role', 'listitem'); raster.append(k); });
    const mehrBilder = $('.ba-mehr'), rest = treffer.length - gezeigt;
    mehrBilder.hidden = rest <= 0;
    mehrBilder.parentElement.hidden = rest <= 0;
    mehrBilder.textContent = 'Mehr Bilder (noch ' + zahl(Math.max(rest, 0)) + ')';
  }
  $('.ba-mehr').addEventListener('click', () => { gezeigt += SEITE; zeichnen(); });

  // ---------------------------------------------------------------- Ähnlich und verwandt
  const bits = h => (h && h.length === 16) ? [parseInt(h.slice(0, 8), 16) >>> 0, parseInt(h.slice(8), 16) >>> 0] : null;
  const pc = n => { n = n - ((n >>> 1) & 0x55555555); n = (n & 0x33333333) + ((n >>> 2) & 0x33333333); return (((n + (n >>> 4)) & 0x0F0F0F0F) * 0x01010101) >>> 24; };
  bilder.forEach(b => { b._h = bits(b.h); });
  const ABSTAND = 10;   // von 64 Bits: bis 10 Varianten desselben Bildes, ab 12 nur ähnlicher Aufbau (zwei Skizzen auf Weiß); zufällige Paare um 32
  function aehnlich(b) {
    if (!b._h) return [];
    return bilder.filter(x => x !== b && x._h)
      .map(x => [x, pc(b._h[0] ^ x._h[0]) + pc(b._h[1] ^ x._h[1])])
      .filter(([, d]) => d <= ABSTAND).sort((x, y) => x[1] - y[1]).slice(0, 6).map(([x]) => x);
  }
  const GEWICHT = { figur: 5, gegenstand: 4, ort: 4, stadt: 4, kuenstler: 3, wesen: 3, volk: 3, typ: 2, familie: 2, motiv: 2, klasse: 2, erweiterung: 1, fraktion: .5, bildart: .5 };
  function verwandt(b, ohne) {
    const meine = new Set(b.s), bezug = new Set(b.r || []);
    return bilder.filter(x => x !== b && !ohne.has(x)).map(x => {
      let p = 0;
      x.s.forEach(t => { if (meine.has(t)) p += GEWICHT[art(t)] || 0; });
      (x.r || []).forEach(t => { if (bezug.has(t)) p += 6; });
      return [x, p];
    }).filter(([, p]) => p >= 5).sort((x, y) => y[1] - x[1] || y[0].id - x[0].id).slice(0, 8).map(([x]) => x);
  }

  // ---------------------------------------------------------------- Großansicht
  const dlg = $('.ba-dialog');
  const BLATT = { vorrat: 'Bildvorrat des Azeroth-Kuriers', build: 'Azeroth-Build', sonntag: 'Sonntagsausgabe des Kuriers', kurier: 'Azeroth-Kurier' };
  const datum = s => new Date(s * 1000).toLocaleDateString('de-DE', { day: 'numeric', month: 'long', year: 'numeric' });
  let pos = -1;

  function angaben(b) {
    const zeilen = [];
    const her = herkunftVon(b);
    if (her) zeilen.push(['Herkunft', her + (BLATT[b.q] ? ' – ' + BLATT[b.q] : '')]);
    if (b.u) zeilen.push([b.q === 'kunst' ? 'Künstler' : 'Urheber', b.u]);
    if (b.a) zeilen.push(['Erschienen in', b.a]);
    if (b.x) zeilen.push([b.q === 'upload' ? 'Eingesandt am' : 'Aufgenommen am', datum(b.x)]);
    if (b.q === 'upload') zeilen.push(['Eingesandt von', von[b.id] === 'dir' ? 'dir' : (von[b.id] || 'einem Mitspieler')]);
    else if (BLATT[b.q]) zeilen.push(['Gestochen für', 'die Redaktion']);
    if (b.gw && b.gh) zeilen.push(['Größe', zahl(b.gw) + ' × ' + zahl(b.gh) + ' Bildpunkte']);
    if (b.n) zeilen.push(['In der Zeitung', b.n === 1 ? 'einmal verwendet' : zahl(b.n) + '-mal verwendet']);
    if (b.e) zeilen.push(['Verschlagwortet', 'von der Bilderkennung am ' + datum(b.e)]);
    else if (b.q === 'upload') zeilen.push(['Verschlagwortet', 'von der Bilderkennung']);
    const dl = $('.ba-angaben', dlg); dl.textContent = '';
    zeilen.forEach(([k, v]) => dl.append(el('dt', null, k), el('dd', null, v)));
  }

  function bezuege(b) {
    const box = $('.ba-bezug', dlg); box.textContent = '';
    const gleich = aehnlich(b);
    const verw = verwandt(b, new Set(gleich));
    [['Sieht ähnlich aus', gleich], ['Verwandte Bilder', verw]].forEach(([titel, liste]) => {
      if (!liste.length) return;
      const teil = el('section', 'ba-bezug-teil');
      teil.append(el('h4', null, titel));
      const reihe = el('div', 'ba-bezug-reihe');
      liste.forEach(x => {
        const k = el('button', 'ba-mini'); k.type = 'button'; k.title = x.t; k.setAttribute('aria-label', x.t);
        const img = el('img'); img.src = x.k; img.alt = ''; img.loading = 'lazy'; img.decoding = 'async';
        k.append(img);
        k.addEventListener('click', () => oeffnenId(x.id));
        reihe.append(k);
      });
      teil.append(reihe); box.append(teil);
    });
  }

  function oeffnen(i) {
    pos = i;
    const b = treffer[i]; if (!b) return;
    const img = $('.ba-gross img', dlg); img.src = b.g; img.alt = b.t;
    $('.ba-gross', dlg).href = b.g;
    $('h3', dlg).textContent = b.t;
    $('.ba-wer', dlg).textContent = [herkunftVon(b), b.u].filter(Boolean).join(' · ');
    $('.ba-zeigt', dlg).textContent = b.z || '';
    const tags = $('.ba-tags', dlg); tags.textContent = '';
    b.s.filter(t => art(t) !== 'herkunft').forEach(t => {
      const c = el('button', 'ba-chip'); c.type = 'button'; c.title = 'Alle Bilder mit „' + wert(t) + '“';
      c.append(el('b', null, (arten[art(t)] || art(t)) + ':'), document.createTextNode(wert(t)));
      c.addEventListener('click', () => { dlg.close(); aktiv = [t]; suche = ''; eingabe.value = ''; neu(); wurzel.scrollIntoView({ behavior: 'smooth' }); });
      tags.append(c);
    });
    angaben(b);
    const links = $('.ba-wdb', dlg); links.textContent = '';
    const ziele = (b.l || []).filter(z => z[1]);
    if (ziele.length) {
      links.append(el('h4', null, 'In der Wissensdatenbank'));
      ziele.forEach(([name, url]) => { const a = el('a', null, name + ' →'); a.href = url; links.append(a); });
    }
    bezuege(b);
    $('.ba-vor', dlg).hidden = i <= 0;
    $('.ba-nach', dlg).hidden = i >= treffer.length - 1;
    if (!dlg.open) dlg.showModal();
    const text = $('figcaption', dlg); if (text) text.scrollTop = 0;
    dlg.scrollTop = 0;
    merken(b.id);
    wurzel.dispatchEvent(new CustomEvent('ba-bild', { detail: { id: b.id } }));
  }

  // Bild über seine ID öffnen (ähnlich/verwandt, ?bild=): liegt es außerhalb der Filter, werden sie aufgehoben
  function oeffnenId(id) {
    let i = treffer.findIndex(b => b.id === id);
    if (i < 0) { aktiv = []; suche = ''; eingabe.value = ''; zeichnen(); merken(); i = treffer.findIndex(b => b.id === id); }
    if (i < 0) return;
    if (i >= gezeigt) { gezeigt = Math.ceil((i + 1) / SEITE) * SEITE; zeichnen(); }
    oeffnen(i);
  }

  $('.ba-zu', dlg).addEventListener('click', () => dlg.close());
  $('.ba-vor', dlg).addEventListener('click', () => oeffnen(pos - 1));
  $('.ba-nach', dlg).addEventListener('click', () => oeffnen(pos + 1));
  dlg.addEventListener('close', () => merken());
  dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); });
  dlg.addEventListener('keydown', e => {
    if (e.key === 'ArrowLeft' && pos > 0) oeffnen(pos - 1);
    if (e.key === 'ArrowRight' && pos < treffer.length - 1) oeffnen(pos + 1);
  });

  zeichnen();
  const start = parseInt(p.get('bild') || '', 10);
  if (start) oeffnenId(start);
})();
