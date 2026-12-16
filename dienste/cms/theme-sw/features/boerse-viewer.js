/*
 * Silberwacht – Börse: große Diagramm-Ansicht (wie auf der Serverstatus-Seite, ähnlich CloudWatch).
 * Klick auf ein Diagramm (.gz-bo-open mit data-bo-art/-id/-metric) öffnet die Ansicht: Kennzahl wählen, Zeitraum 6 Std … 60 Tage,
 * Bereich mit der Maus aufziehen = hineinzoomen, Doppelklick / „Zurück“ = herauszoomen, ◀ ▶ = verschieben, Tooltip beim Überfahren,
 * Markierungen (Marktreform, Server-Neustarts, Belagerungen als Band, Marktmeldungen, Kapitel-/Akt-/Zeitalterwechsel) und Reihen über die Legende ein-/ausblenden.
 * Daten: REST sw/v1/boerse/reihe (Kennzahlen und Reihen kommen mit der Antwort). Ohne Abhängigkeiten, SVG.
 */
(function () {
  'use strict';
  var CFG = window.SW_BO_VIEW || {};
  var API = CFG.api;
  if (!API || !document.querySelector('.gz-bo-open')) return;
  var TZ = 'Europe/Berlin';
  var NS = 'http://www.w3.org/2000/svg';
  var H = 3600, D = 86400, MINW = 3 * H;
  var RANGES = [['6 Std', 6 * H], ['12 Std', 12 * H], ['1 Tag', D], ['3 Tage', 3 * D], ['1 Woche', 7 * D], ['30 Tage', 30 * D], ['60 Tage', 60 * D]];

  var st = { art: '', id: '', metric: '', von: 0, bis: 0, live: true, stack: [], data: null, hidden: {}, req: 0 };

  // Markierungen je Art (über die Legende ein-/ausblendbar, gemerkt im Browser)
  var MK = {
    reform: { icon: '★', color: '#E2B04A', label: 'Marktreform' },
    neustart: { icon: '⟳', color: '#9c8f78', label: 'Server-Neustart' },
    belagerung: { icon: '⚔', color: '#e0645a', label: 'Belagerung' },
    meldung: { icon: '◆', color: '#69CCF0', label: 'Marktmeldung' },
    kapitel: { icon: '❖', color: '#f5d37a', label: 'Kapitel / Akt / Zeitalter' },
    neubeginn: { icon: '✷', color: '#e0645a', label: 'Big Bang (Neubeginn)' }
  };
  var mkHidden = {};
  try { mkHidden = JSON.parse(localStorage.getItem('gbo-mk-hidden') || '{}') || {}; } catch (e) { mkHidden = {}; }
  function mkArt(mk) { return MK[mk.art] ? mk.art : (mk.grau ? 'neustart' : 'reform'); }
  function mkShown(mk) { return !mkHidden[mkArt(mk)]; }
  function mkToggle(a) {
    mkHidden[a] = !mkHidden[a];
    try { localStorage.setItem('gbo-mk-hidden', JSON.stringify(mkHidden)); } catch (e) { /* privat */ }
  }
  function esc(t) { return String(t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  // ------------------------------------------------------------------ Hilfen
  function el(tag, attrs, parent, svg) {
    var e = svg ? document.createElementNS(NS, tag) : document.createElement(tag);
    if (attrs) for (var k in attrs) {
      if (attrs[k] == null) continue;
      if (k === 'text') e.textContent = attrs[k];
      else if (k === 'cls') e.setAttribute('class', attrs[k]);
      else e.setAttribute(k, attrs[k]);
    }
    if (parent) parent.appendChild(e);
    return e;
  }
  function s(tag, attrs, parent) { return el(tag, attrs, parent, true); }
  var fmtCache = {};
  function fmt(t, opts) {
    var key = JSON.stringify(opts);
    if (!fmtCache[key]) fmtCache[key] = new Intl.DateTimeFormat('de-DE', Object.assign({ timeZone: TZ }, opts));
    return fmtCache[key].format(new Date(t * 1000));
  }
  function num(v, d) { return v == null ? '–' : Number(v).toLocaleString('de-DE', { maximumFractionDigits: d == null ? 0 : d }); }
  function now() { return Math.floor(Date.now() / 1000); }
  function tzOff(t) {
    var p = new Intl.DateTimeFormat('en-US', { timeZone: TZ, hour12: false, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' })
      .formatToParts(new Date(t * 1000)).reduce(function (a, x) { a[x.type] = x.value; return a; }, {});
    return Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour % 24, +p.minute, +p.second) / 1000 - t;
  }
  // Gold in Kupfer: ausführlich (Tooltip) und kurz (Achse)
  function geld(c) {
    if (c == null) return '–';
    var neg = c < 0; c = Math.round(Math.abs(c));
    var g = Math.floor(c / 10000), si = Math.floor(c % 10000 / 100), k = c % 100, out = [];
    if (g) out.push(num(g) + ' g');
    if (g || si) out.push(si + ' s');
    if (!g) out.push(k + ' k');
    return (neg ? '−' : '') + out.join(' ');
  }
  function geldKurz(c) {
    var a = Math.abs(c), neg = c < 0 ? '−' : '';
    if (a >= 10000) return neg + num(a / 10000, a >= 1000000 ? 0 : 1) + ' g';
    if (a >= 100) return neg + num(a / 100, 0) + ' s';
    return neg + num(a, 0) + ' Kupfer';
  }
  function wert(m, v, kurz) {
    if (v == null) return '–';
    if (m.einheit === 'geld') return kurz ? geldKurz(v) : geld(v);
    if (m.einheit === 'index') return num(v, 1);
    return num(v, v < 10 && v % 1 ? 1 : 0);
  }

  // ------------------------------------------------------------------ Stil
  var css = '.gz-bo-open{cursor:zoom-in;position:relative;transition:border-color .15s}.gz-bo-open:hover,.gz-bo-open:focus-visible{border-color:var(--wp--preset--color--accent-1);outline:none}'
    + '.gz-bo-open::after{content:"⤢ Vergrößern";position:absolute;top:.45rem;right:.6rem;font:500 .7rem/1.4 var(--wp--preset--font-family--fira-sans,inherit);letter-spacing:.05em;'
    + 'text-transform:uppercase;color:var(--wp--preset--color--accent-1);background:var(--wp--preset--color--accent-5,#1d1915);padding:.1rem .35rem;border-radius:4px;opacity:0;transition:opacity .15s;pointer-events:none}'
    + '.gz-bo-open:hover::after,.gz-bo-open:focus-visible::after{opacity:1}.gz-mini-cell.gz-bo-open::after{content:"⤢";font-size:.8rem;top:1.1rem;right:.2rem;padding:0 .25rem}'
    + '.gbo-ov{position:fixed;inset:0;z-index:100000;background:rgba(8,6,4,.78);display:flex;align-items:center;justify-content:center;padding:16px}'
    + '.gbo-box{background:var(--wp--preset--color--base,#14110E);border:1px solid var(--wp--preset--color--accent-6,#3a3128);border-radius:10px;width:min(1180px,100%);max-height:100%;overflow:auto;padding:18px 20px 14px;box-shadow:0 20px 60px rgba(0,0,0,.6);color:var(--wp--preset--color--contrast,#f3ead8)}'
    + '.gbo-head{display:flex;align-items:baseline;gap:.8rem;flex-wrap:wrap}.gbo-head h2{margin:0;font-size:1.5rem}.gbo-head .gbo-sub{color:var(--wp--preset--color--accent-4);font-size:.9rem}'
    + '.gbo-x{margin-left:auto;background:none;border:0;color:inherit;font-size:1.7rem;line-height:1;cursor:pointer;padding:0 .2rem}'
    + '.gbo-row{display:flex;flex-wrap:wrap;gap:.35rem;align-items:center;margin:.7rem 0 0}'
    + '.gbo-b{font:inherit;font-size:.85rem;padding:.25rem .7rem;border-radius:999px;border:1px solid var(--wp--preset--color--accent-6,#3a3128);background:var(--wp--preset--color--accent-5,#1d1915);color:inherit;cursor:pointer}'
    + '.gbo-b:hover{border-color:var(--wp--preset--color--accent-1)}.gbo-b[aria-pressed=true]{background:var(--wp--preset--color--accent-1,#E2B04A);color:#14110E;border-color:var(--wp--preset--color--accent-1,#E2B04A)}'
    + '.gbo-b:disabled{opacity:.4;cursor:default}.gbo-sep{width:1px;height:1.3rem;background:var(--wp--preset--color--accent-6);margin:0 .3rem}'
    + '.gbo-span{font-size:.85rem;color:var(--wp--preset--color--accent-4);margin-left:auto}'
    + '.gbo-chart{position:relative;margin-top:.8rem;user-select:none;-webkit-user-select:none}.gbo-chart svg{display:block;width:100%;height:auto;touch-action:none;cursor:crosshair}'
    + '.gbo-chart text{font-size:12px;fill:var(--wp--preset--color--accent-4,#b7a98f);font-family:inherit}.gbo-grid{stroke:var(--wp--preset--color--accent-6,#3a3128);stroke-width:1}'
    + '.gbo-tip{position:absolute;pointer-events:none;background:rgba(20,17,14,.95);border:1px solid var(--wp--preset--color--accent-6);border-radius:6px;padding:.4rem .6rem;font-size:.82rem;line-height:1.45;white-space:nowrap;display:none;z-index:2}'
    + '.gbo-tip b{font-weight:600}.gbo-tip i{display:inline-block;width:.7em;height:.7em;border-radius:2px;margin-right:.35em;vertical-align:-.05em}'
    + '.gbo-leg{display:flex;flex-wrap:wrap;gap:.3rem .9rem;font-size:.85rem;margin:.5rem 0 0}.gbo-leg button{font:inherit;background:none;border:0;color:inherit;cursor:pointer;padding:0;display:inline-flex;align-items:center;gap:.35rem}'
    + '.gbo-leg button[aria-pressed=false]{opacity:.4;text-decoration:line-through}.gbo-leg i{width:1em;height:.25em;border-radius:2px;display:inline-block}'
    + '.gbo-hint{font-size:.8rem;color:var(--wp--preset--color--accent-4);margin:.4rem 0 0}.gbo-stats{display:flex;flex-wrap:wrap;gap:.4rem 1.4rem;font-size:.88rem;margin:.6rem 0 0}.gbo-stats b{font-weight:600}'
    + '.gbo-load{position:absolute;top:8px;right:12px;font-size:.8rem;color:var(--wp--preset--color--accent-4)}'
    + '@media (max-width:600px){.gbo-ov{padding:0}.gbo-box{border-radius:0;height:100%;padding:14px 12px}.gbo-span{margin-left:0;width:100%}}';
  el('style', { text: css }, document.head);

  // ------------------------------------------------------------------ Gerüst
  var ov, titleEl, subEl, metricRow, rangeBtns = [], backBtn, prevBtn, nextBtn, liveBtn, spanEl, chartEl, svg, tip, legEl, statsEl, loadEl, lastFocus;

  function build() {
    ov = el('div', { cls: 'gbo-ov', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Diagramm vergrößert' });
    var box = el('div', { cls: 'gbo-box' }, ov);
    var head = el('div', { cls: 'gbo-head' }, box);
    titleEl = el('h2', {}, head);
    subEl = el('span', { cls: 'gbo-sub' }, head);
    el('button', { cls: 'gbo-x', 'aria-label': 'Schließen', title: 'Schließen (Esc)', text: '×' }, head).addEventListener('click', close);
    metricRow = el('div', { cls: 'gbo-row', role: 'group', 'aria-label': 'Kennzahl' }, box);
    var r = el('div', { cls: 'gbo-row', role: 'group', 'aria-label': 'Zeitraum' }, box);
    RANGES.forEach(function (rg) {
      var b = el('button', { cls: 'gbo-b', type: 'button', text: rg[0] }, r);
      b._sec = rg[1];
      b.addEventListener('click', function () { st.stack = []; setRange(now() - rg[1], now(), true); });
      rangeBtns.push(b);
    });
    el('span', { cls: 'gbo-sep' }, r);
    prevBtn = el('button', { cls: 'gbo-b', type: 'button', text: '◀', title: 'Früher', 'aria-label': 'Früher' }, r);
    nextBtn = el('button', { cls: 'gbo-b', type: 'button', text: '▶', title: 'Später', 'aria-label': 'Später' }, r);
    liveBtn = el('button', { cls: 'gbo-b', type: 'button', text: 'Jetzt', title: 'Bis jetzt anzeigen' }, r);
    backBtn = el('button', { cls: 'gbo-b', type: 'button', text: '↶ Zurück', title: 'Letzten Zoom zurücknehmen' }, r);
    var allBtn = el('button', { cls: 'gbo-b', type: 'button', text: 'Alles', title: 'Gesamten Verlauf zeigen' }, r);
    spanEl = el('span', { cls: 'gbo-span' }, r);
    prevBtn.addEventListener('click', function () { shift(-0.5); });
    nextBtn.addEventListener('click', function () { shift(0.5); });
    liveBtn.addEventListener('click', function () { var w = st.bis - st.von; setRange(now() - w, now(), true); });
    backBtn.addEventListener('click', zoomOut);
    allBtn.addEventListener('click', function () { st.stack.push([st.von, st.bis, st.live]); setRange(minT(), now(), true); });
    chartEl = el('div', { cls: 'gbo-chart' }, box);
    svg = s('svg', { role: 'img' }, chartEl);
    tip = el('div', { cls: 'gbo-tip' }, chartEl);
    loadEl = el('div', { cls: 'gbo-load' }, chartEl);
    legEl = el('div', { cls: 'gbo-leg' }, box);
    statsEl = el('div', { cls: 'gbo-stats' }, box);
    el('p', { cls: 'gbo-hint', text: 'Bereich mit der Maus aufziehen zum Hineinzoomen · Doppelklick zum Herauszoomen · Pfeiltasten ← → verschieben · Legende: Reihen ein-/ausblenden · Esc schließt.' }, box);
    ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
    document.addEventListener('keydown', function (e) {
      if (!ov.isConnected) return;
      if (e.key === 'Escape') close();
      else if (e.key === 'ArrowLeft' && !/INPUT|TEXTAREA|SELECT/.test(e.target.tagName)) shift(-0.25);
      else if (e.key === 'ArrowRight' && !/INPUT|TEXTAREA|SELECT/.test(e.target.tagName)) shift(0.25);
    });
    initPointer();
    window.addEventListener('resize', function () { if (ov.isConnected) draw(); });
  }

  function open(art, id, metric) {
    if (!ov) build();
    lastFocus = document.activeElement;
    st.art = art; st.id = id; st.metric = metric || ''; st.hidden = {}; st.stack = []; st.data = null;
    metricRow.textContent = '';
    titleEl.textContent = 'lädt …'; subEl.textContent = '';
    document.body.appendChild(ov);
    document.documentElement.style.overflow = 'hidden';
    setRange(now() - 7 * D, now(), true);
    ov.querySelector('.gbo-x').focus();
  }
  function close() {
    if (!ov || !ov.isConnected) return;
    ov.remove();
    document.documentElement.style.overflow = '';
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }

  // ------------------------------------------------------------------ Zeitraum
  function minT() { return st.data ? st.data.min : 0; }
  function setRange(von, bis, live, push) {
    var n = now(), w = Math.max(MINW, bis - von);
    if (bis > n) { bis = n; von = bis - w; }
    if (push) st.stack.push([st.von, st.bis, st.live]);
    st.von = Math.round(von); st.bis = Math.round(bis);
    st.live = !!live || n - st.bis < 600;
    load();
  }
  function shift(frac) {
    var w = st.bis - st.von, d = Math.round(w * frac);
    if (frac > 0 && st.bis + d > now()) d = now() - st.bis;
    if (frac < 0 && st.von + d < minT() - H) d = minT() - H - st.von;
    if (!d) return;
    setRange(st.von + d, st.bis + d, false);
  }
  function zoomOut() {
    if (st.stack.length) { var p = st.stack.pop(); setRange(p[0], p[1], p[2]); return; }
    var w = st.bis - st.von, c = st.von + w / 2;
    setRange(c - w, c + w, false);
  }

  function load() {
    var id = ++st.req;
    loadEl.textContent = 'lädt …';
    if (st.data) drawControls();
    var url = API + (API.indexOf('?') < 0 ? '?' : '&') + 'art=' + encodeURIComponent(st.art) + '&id=' + encodeURIComponent(st.id) + '&von=' + st.von + '&bis=' + st.bis;
    fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (id !== st.req) return;
      st.data = d;
      st.von = d.von; st.bis = d.bis;
      if (!d.metriken || !d.metriken[st.metric]) st.metric = (d.reihenfolge || [])[0] || '';
      buildMetricButtons();
      loadEl.textContent = '';
      render();
    }).catch(function () { if (id === st.req) loadEl.textContent = 'Laden fehlgeschlagen'; });
  }
  function buildMetricButtons() {
    if (metricRow.childNodes.length || !st.data) return;
    (st.data.reihenfolge || []).forEach(function (k) {
      var b = el('button', { cls: 'gbo-b', type: 'button', 'data-m': k, text: st.data.metriken[k].titel }, metricRow);
      b.addEventListener('click', function () { st.metric = k; st.hidden = {}; render(); });
    });
    if ((st.data.reihenfolge || []).length < 2) metricRow.style.display = 'none'; else metricRow.style.display = '';
  }

  // ------------------------------------------------------------------ Zeichnen
  var G = { W: 1000, H: 380, L: 64, R: 14, T: 14, B: 30 };
  var scale = null;
  function render() { drawControls(); draw(); }
  function M() { return st.data.metriken[st.metric]; }

  function drawControls() {
    if (!st.data || !st.data.metriken) return;
    var m = M();
    titleEl.textContent = st.data.titel + ' · ' + m.titel;
    subEl.textContent = m.hint || '';
    metricRow.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-m') === st.metric ? 'true' : 'false'); });
    var w = st.bis - st.von;
    rangeBtns.forEach(function (b) { b.setAttribute('aria-pressed', st.live && Math.abs(b._sec - w) < 120 ? 'true' : 'false'); });
    backBtn.disabled = !st.stack.length;
    nextBtn.disabled = now() - st.bis < 600;
    liveBtn.disabled = st.live;
    prevBtn.disabled = st.von <= minT();
    var same = fmt(st.von, { day: 'numeric', month: 'numeric' }) === fmt(st.bis, { day: 'numeric', month: 'numeric' });
    spanEl.textContent = fmt(st.von, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) + ' – '
      + (same ? fmt(st.bis, { hour: '2-digit', minute: '2-digit' }) : fmt(st.bis, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }))
      + ' · Auflösung ' + (st.data.schritt < D ? st.data.schritt / H + ' Std' : '1 Tag');
  }

  function niceStep(range, target) {
    var raw = range / target, p = Math.pow(10, Math.floor(Math.log10(raw))), f = raw / p;
    return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * p;
  }
  function isHidden(sr) { return st.hidden[sr.i] === true || (sr.hidden && st.hidden[sr.i] !== false); }
  function seriesOf(m) {
    var pts = st.data.punkte || [];
    return m.serien.map(function (sr) { return { sr: sr, pts: pts.map(function (p) { return [p[0], p[sr.i] == null ? null : +p[sr.i]]; }) }; });
  }

  function draw() {
    if (!st.data || !st.data.metriken) return;
    var m = M();
    var cw = chartEl.clientWidth || 900;
    G.W = Math.max(320, cw);
    G.H = Math.round(Math.max(240, Math.min(420, G.W * 0.4)));
    svg.setAttribute('viewBox', '0 0 ' + G.W + ' ' + G.H);
    svg.setAttribute('aria-label', st.data.titel + ', ' + m.titel + ', ' + spanEl.textContent);
    while (svg.firstChild) svg.removeChild(svg.firstChild);

    var ser = seriesOf(m), lo = Infinity, hi = -Infinity;
    ser.forEach(function (x) { if (isHidden(x.sr)) return; x.pts.forEach(function (p) { if (p[1] != null) { lo = Math.min(lo, p[1]); hi = Math.max(hi, p[1]); } }); });
    if (!isFinite(lo)) { lo = 0; hi = 1; }
    // Mindestspanne ±4 % um den Wert (außer bei Zählwerten mit Nulllinie)
    var minSpan = Math.max(Math.abs(hi), Math.abs(lo)) * 0.08;
    if (!(m.nullbasis || m.einheit === 'zahl') && hi - lo < minSpan) { var mid = (hi + lo) / 2; lo = mid - minSpan / 2; hi = mid + minSpan / 2; }
    if (m.nullbasis || m.einheit === 'zahl') lo = Math.min(0, lo);
    if (hi - lo < 1e-9) { var pad0 = Math.max(Math.abs(hi) * 0.05, 1); lo -= pad0; hi += pad0; }
    var ystep = niceStep(hi - lo, 5);
    if (m.einheit !== 'index' && ystep < 1) ystep = 1;
    var ymin = Math.floor(lo / ystep) * ystep, ymax = Math.ceil(hi / ystep) * ystep;
    if (ymax === hi) ymax += ystep;
    if (ymin === lo && !(m.nullbasis || m.einheit === 'zahl') && lo !== 0) ymin -= ystep;
    // linker Rand nach der längsten Achsenbeschriftung
    var lbls = [];
    for (var v0 = ymin; v0 <= ymax + 1e-9; v0 += ystep) lbls.push(wert(m, v0, true));
    // doppelte Kurzbeschriftungen (z. B. dreimal „10 s“) → ausführlich
    if (m.einheit === 'geld' && lbls.filter(function (x, k) { return lbls.indexOf(x) !== k; }).length) {
      lbls = []; for (var v1 = ymin; v1 <= ymax + 1e-9; v1 += ystep) lbls.push(geld(v1));
    }
    G.L = Math.max(52, Math.max.apply(null, lbls.map(function (l) { return l.length; })) * 7.4 + 14);
    var x0 = G.L, x1 = G.W - G.R, y0 = G.T, y1 = G.H - G.B;
    var X = function (t) { return x0 + (x1 - x0) * (t - st.von) / Math.max(1, st.bis - st.von); };
    var Y = function (v) { return y1 - (y1 - y0) * (v - ymin) / Math.max(1e-9, ymax - ymin); };
    scale = { X: X, Y: Y, x0: x0, x1: x1, y0: y0, y1: y1, T: function (px) { return st.von + (px - x0) / (x1 - x0) * (st.bis - st.von); } };

    var li = 0;
    for (var v = ymin; v <= ymax + 1e-9; v += ystep, li++) {
      var yy = Y(v);
      s('line', { cls: 'gbo-grid', x1: x0, x2: x1, y1: yy, y2: yy }, svg);
      s('text', { x: x0 - 8, y: yy + 4, 'text-anchor': 'end', text: lbls[li] }, svg);
    }
    if (m.einheit === 'index' && ymin < 100 && ymax > 100) s('line', { x1: x0, x2: x1, y1: Y(100), y2: Y(100), stroke: 'currentColor', 'stroke-dasharray': '4 4', opacity: .5 }, svg);
    // x-Achse: runde Ortszeiten
    var span = st.bis - st.von;
    var steps = [H, 2 * H, 3 * H, 6 * H, 12 * H, D, 2 * D, 7 * D, 14 * D];
    var xs = steps[steps.length - 1];
    for (var i = 0; i < steps.length; i++) if (span / steps[i] <= Math.max(4, Math.floor((x1 - x0) / 95))) { xs = steps[i]; break; }
    var off = tzOff(st.von);
    for (var t = Math.ceil((st.von + off) / xs) * xs - off; t <= st.bis; t += xs) {
      var tt = t + off - tzOff(t);
      var xx = X(tt);
      if (xx < x0 - 1 || xx > x1 + 1) continue;
      s('line', { cls: 'gbo-grid', x1: xx, x2: xx, y1: y1, y2: y1 + 5 }, svg);
      var midnight = fmt(tt, { hour: '2-digit', minute: '2-digit' }) === '00:00';
      var lbl = xs >= D || (midnight && span > 12 * H) ? fmt(tt, { weekday: 'short', day: 'numeric', month: 'numeric' }) : fmt(tt, { hour: '2-digit', minute: '2-digit' });
      s('text', { x: xx, y: G.H - 9, 'text-anchor': 'middle', text: lbl, 'font-weight': midnight && xs < D ? '600' : '400' }, svg);
    }
    // Marker
    (st.data.marker || []).forEach(function (mk) {
      if (!mkShown(mk)) return;
      var k = MK[mkArt(mk)], c = k.color;
      // Zeitraum (Belagerung): schmales Band von Beginn bis Ende
      if (mk.bis && mk.bis > mk.t) {
        var bx0 = Math.max(x0, X(mk.t)), bx1 = Math.min(x1, X(mk.bis));
        if (bx1 >= x0 && bx0 <= x1) s('rect', { x: bx0, y: y0, width: Math.max(2, bx1 - bx0), height: y1 - y0, fill: c, opacity: .12 }, svg);
      }
      var xx = X(mk.t);
      if (xx < x0 || xx > x1) return;
      s('line', { x1: xx, x2: xx, y1: y0, y2: y1, stroke: c, 'stroke-dasharray': '2 3', 'stroke-width': 1 }, svg);
      s('text', { x: xx + 3, y: y0 + 11, text: k.icon, fill: c }, svg);
    });
    // Reihen
    var gap = st.data.schritt * 2.5;
    function segs(pts) {
      var out = [], cur = [], prev = null;
      pts.forEach(function (p) {
        if (p[1] == null || (prev != null && p[0] - prev > gap)) { if (cur.length) out.push(cur); cur = []; }
        if (p[1] != null) cur.push([X(p[0]), Y(Math.max(ymin, Math.min(p[1], ymax)))]);
        prev = p[0];
      });
      if (cur.length) out.push(cur);
      return out;
    }
    var clip = s('clipPath', { id: 'gbo-clip' }, s('defs', {}, svg));
    s('rect', { x: x0, y: y0 - 2, width: x1 - x0, height: y1 - y0 + 4 }, clip);
    var g = s('g', { 'clip-path': 'url(#gbo-clip)' }, svg);
    ser.forEach(function (x) {
      var sr = x.sr;
      if (isHidden(sr)) return;
      segs(x.pts).forEach(function (sg) {
        var d = 'M' + sg.map(function (q) { return q[0].toFixed(1) + ',' + q[1].toFixed(1); }).join('L');
        var base = Y(Math.max(ymin, 0));
        if (sr.area && sg.length > 1) s('path', { d: d + 'L' + sg[sg.length - 1][0].toFixed(1) + ',' + base + 'L' + sg[0][0].toFixed(1) + ',' + base + 'Z', fill: sr.color, opacity: .13 }, g);
        if (sg.length === 1) s('circle', { cx: sg[0][0], cy: sg[0][1], r: 3, fill: sr.color }, g);
        else s('path', { d: d, fill: 'none', stroke: sr.color, 'stroke-width': 2, 'stroke-dasharray': sr.dash ? '6 4' : null, 'stroke-linejoin': 'round' }, g);
      });
    });
    if (!(st.data.punkte || []).length) s('text', { x: (x0 + x1) / 2, y: (y0 + y1) / 2, 'text-anchor': 'middle', text: 'Für diesen Zeitraum gibt es keine Messwerte.' }, svg);
    st.cross = s('line', { x1: 0, x2: 0, y1: y0, y2: y1, stroke: '#f3ead8', opacity: .35, 'stroke-width': 1, visibility: 'hidden' }, svg);
    st.dots = s('g', {}, svg);
    st.sel = s('rect', { x: 0, y: y0, width: 0, height: y1 - y0, fill: '#E2B04A', opacity: .15, visibility: 'hidden' }, svg);
    drawLegend(ser);
    drawStats(ser, m);
  }

  function drawLegend(ser) {
    legEl.textContent = '';
    ser.forEach(function (x) {
      var b = el('button', { type: 'button', 'aria-pressed': isHidden(x.sr) ? 'false' : 'true', title: 'Ein-/ausblenden' }, legEl);
      el('i', { style: 'background:' + x.sr.color }, b);
      b.appendChild(document.createTextNode(x.sr.label));
      b.addEventListener('click', function () { st.hidden[x.sr.i] = !isHidden(x.sr); draw(); });
    });
    // Markierungen: je Art ein Knopf zum Ein-/Ausblenden (wie die Reihen)
    var cnt = {};
    (st.data.marker || []).forEach(function (q) { var a = mkArt(q); cnt[a] = (cnt[a] || 0) + 1; });
    Object.keys(MK).forEach(function (a) {
      if (!cnt[a]) return;
      var b = el('button', { type: 'button', cls: 'gbo-mk', 'aria-pressed': mkHidden[a] ? 'false' : 'true', title: 'Markierungen ein-/ausblenden',
        style: 'color:' + MK[a].color }, legEl);
      b.appendChild(document.createTextNode(MK[a].icon + ' ' + MK[a].label + (cnt[a] > 1 ? ' (' + cnt[a] + ')' : '')));
      b.addEventListener('click', function () { mkToggle(a); draw(); });
    });
  }

  function drawStats(ser, m) {
    statsEl.textContent = '';
    ser.forEach(function (x) {
      if (isHidden(x.sr)) return;
      var vals = x.pts.map(function (p) { return p[1]; }).filter(function (v) { return v != null; });
      if (!vals.length) return;
      var mn = Math.min.apply(null, vals), mx = Math.max.apply(null, vals), avg = vals.reduce(function (a, b) { return a + b; }, 0) / vals.length;
      var first = vals[0], last = vals[vals.length - 1];
      var e = el('span', {}, statsEl);
      el('b', { text: x.sr.label + ': ', style: 'color:' + x.sr.color }, e);
      var chg = first ? (last / first - 1) * 100 : null;
      e.appendChild(document.createTextNode('Ø ' + wert(m, avg) + ' · min ' + wert(m, mn) + ' · max ' + wert(m, mx)
        + (chg != null && isFinite(chg) ? ' · im Zeitraum ' + (chg > 0 ? '+' : '') + num(chg, 1) + ' %' : '')));
    });
  }

  // ------------------------------------------------------------------ Maus / Touch
  function svgX(e) { var r = svg.getBoundingClientRect(); return (e.clientX - r.left) * (G.W / r.width); }
  function nearest(t) {
    var pts = st.data ? st.data.punkte : [], best = null, bd = Infinity;
    for (var i = 0; i < pts.length; i++) { var d = Math.abs(pts[i][0] - t); if (d < bd) { bd = d; best = pts[i]; } }
    return bd <= st.data.schritt * 1.5 ? best : null;
  }
  // Fadenkreuz und Auswahl rasten auf volle Minuten ein; Werte dazwischen wie die gezeichnete Linie (linear zwischen den Messpunkten)
  function snapMin(t) { return Math.round(t / 60) * 60; }
  function valueAt(t, i) {
    var pts = st.data.punkte, gap = st.data.schritt * 2.5, a = null, b = null;
    for (var k = 0; k < pts.length; k++) {
      if (pts[k][i] == null) continue;
      if (pts[k][0] <= t) a = pts[k]; else { b = pts[k]; break; }
    }
    if (a && b && b[0] - a[0] <= gap) return +a[i] + (+b[i] - +a[i]) * (t - a[0]) / (b[0] - a[0]);
    var c = a && (!b || t - a[0] <= b[0] - t) ? a : b;
    return c && Math.abs(c[0] - t) <= st.data.schritt * 0.75 ? +c[i] : null;
  }
  function hover(e) {
    if (!scale || !st.data) return;
    var px = svgX(e);
    if (px < scale.x0 || px > scale.x1) { hideTip(); return; }
    var t = snapMin(scale.T(px));
    if (!nearest(t)) { hideTip(); return; }
    var xx = scale.X(t), m = M(), tol = Math.max(60, scale.T(px + 6) - scale.T(px));
    st.cross.setAttribute('x1', xx); st.cross.setAttribute('x2', xx); st.cross.setAttribute('visibility', 'visible');
    while (st.dots.firstChild) st.dots.removeChild(st.dots.firstChild);
    var sch = st.data.schritt;
    var html = '<b>' + fmt(t, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) + '</b>';
    m.serien.forEach(function (sr) {
      if (isHidden(sr)) return;
      var v = valueAt(t, sr.i);
      if (v != null) s('circle', { cx: xx, cy: scale.Y(v), r: 3.5, fill: sr.color, stroke: '#14110E', 'stroke-width': 1.5 }, st.dots);
      html += '<br><i style="background:' + sr.color + '"></i>' + sr.label + ': <b>' + wert(m, v) + '</b>';
    });
    (st.data.marker || []).forEach(function (mk) {
      if (!mkShown(mk)) return;
      var hit = mk.bis && mk.bis > mk.t ? (t >= mk.t - tol && t <= mk.bis + tol) : Math.abs(mk.t - t) <= tol;
      if (hit) html += '<br><span style="color:' + MK[mkArt(mk)].color + '">' + MK[mkArt(mk)].icon + '</span> ' + esc(mk.text);
    });
    tip.innerHTML = html;
    tip.style.display = 'block';
    var r = svg.getBoundingClientRect(), cx = xx * r.width / G.W, tw = tip.offsetWidth;
    tip.style.left = Math.max(0, Math.min(r.width - tw, cx + (cx > r.width / 2 ? -tw - 14 : 14))) + 'px';
    tip.style.top = '10px';
  }
  function hideTip() {
    tip.style.display = 'none';
    if (st.cross) st.cross.setAttribute('visibility', 'hidden');
    if (st.dots) while (st.dots.firstChild) st.dots.removeChild(st.dots.firstChild);
  }
  function initPointer() {
    var down = null;
    svg.addEventListener('pointerdown', function (e) {
      if (!scale || e.button > 0) return;
      var px = svgX(e);
      if (px < scale.x0 || px > scale.x1) return;
      down = { x: scale.X(snapMin(scale.T(px))), id: e.pointerId };
      svg.setPointerCapture(e.pointerId);
      hover(e);
    });
    svg.addEventListener('pointermove', function (e) {
      if (down && down.id === e.pointerId) {
        var px = Math.max(scale.x0, Math.min(scale.x1, svgX(e)));
        px = scale.X(snapMin(scale.T(px)));
        st.sel.setAttribute('x', Math.min(down.x, px));
        st.sel.setAttribute('width', Math.abs(px - down.x));
        st.sel.setAttribute('visibility', 'visible');
      }
      hover(e);
    });
    svg.addEventListener('pointerleave', function () { if (!down) hideTip(); });
    function up(e) {
      if (!down || down.id !== e.pointerId) return;
      var px = Math.max(scale.x0, Math.min(scale.x1, svgX(e)));
      var a = snapMin(scale.T(Math.min(down.x, px))), b = snapMin(scale.T(Math.max(down.x, px)));
      down = null;
      st.sel.setAttribute('visibility', 'hidden');
      if (Math.abs(scale.X(b) - scale.X(a)) > 8) {
        if (b - a < MINW) { var c = (a + b) / 2; a = c - MINW / 2; b = c + MINW / 2; }
        setRange(a, b, false, true);
      }
    }
    svg.addEventListener('pointerup', up);
    svg.addEventListener('pointercancel', function () { down = null; st.sel.setAttribute('visibility', 'hidden'); });
    svg.addEventListener('dblclick', function (e) { e.preventDefault(); zoomOut(); });
  }

  // ------------------------------------------------------------------ Einstieg: Diagramme auf der Seite
  document.querySelectorAll('.gz-bo-open').forEach(function (b) {
    function go(e) {
      if (e.target.closest('a, label, input, details, summary, .gz-help')) return;
      open(b.getAttribute('data-bo-art'), b.getAttribute('data-bo-id') || '', b.getAttribute('data-bo-metric') || '');
    }
    b.addEventListener('click', go);
    b.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(e); } });
  });
})();
