/*
 * Silberwacht – Serverstatus: große Diagramm-Ansicht (ähnlich CloudWatch).
 * Klick auf ein Diagramm öffnet die Ansicht: Kennzahl wählen, Zeitraum 1 Std … 30 Tage, Bereich mit der Maus aufziehen = hineinzoomen,
 * Doppelklick / „Zurück“ = herauszoomen, ◀ ▶ = verschieben, Tooltip beim Überfahren, Server-Starts als Markierungen.
 * Daten: REST sw/v1/serverstatus/reihe (Auflösung passt sich dem Zeitraum an). Ohne Abhängigkeiten, SVG.
 */
(function () {
  'use strict';
  var wrap = document.querySelector('.gz-wrap[data-ss-api]');
  if (!wrap) return;
  var API = wrap.getAttribute('data-ss-api');
  var TZ = 'Europe/Berlin';
  var NS = 'http://www.w3.org/2000/svg';
  var H = 3600, D = 86400;

  // Punkt-Spalten aus der REST-Antwort: [t, up, bots, spieler, takt_med, takt_p95, takt_max, allianz, horde, auktionen]
  var METRICS = {
    bots: { title: 'Bots online', unit: '', series: [{ i: 2, label: 'Bots', color: '#E2B04A', area: true }], soll: true },
    spieler: { title: 'Spieler online', unit: '', series: [{ i: 3, label: 'Spieler', color: '#69CCF0', area: true }] },
    takt: { title: 'Server-Takt', unit: ' ms', hint: 'weniger ist besser', series: [
      { i: 4, label: 'typisch (Median)', color: '#8BC34A', area: true },
      { i: 5, label: 'langsamste 5 %', color: '#E0A040', dash: true },
      { i: 6, label: 'Spitze', color: '#E0645A', thin: true, hidden: true }] },
    fraktion: { title: 'Allianz & Horde', unit: '', hint: 'online, Bots mitgezählt', series: [
      { i: 7, label: 'Allianz', color: '#4A8FE7' }, { i: 8, label: 'Horde', color: '#D9534F' }] },
    auktionen: { title: 'Aktive Auktionen', unit: '', series: [{ i: 9, label: 'Auktionen', color: '#C9A0DC', area: true }] },
    erreichbar: { title: 'Erreichbarkeit', unit: ' %', series: [{ i: 1, label: 'erreichbar', color: '#4CAF50', area: true, pct: true }], fixedMax: 100 }
  };
  var ORDER = ['bots', 'spieler', 'takt', 'fraktion', 'auktionen', 'erreichbar'];
  var RANGES = [['1 Std', H], ['3 Std', 3 * H], ['12 Std', 12 * H], ['1 Tag', D], ['3 Tage', 3 * D], ['1 Woche', 7 * D], ['30 Tage', 30 * D]];

  var st = { metric: 'bots', von: 0, bis: 0, live: true, stack: [], data: null, hidden: {}, req: 0 };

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
  function dur(sec) {
    var d = Math.floor(sec / D), h = Math.floor(sec % D / H), m = Math.floor(sec % H / 60);
    return d ? d + ' T ' + h + ' Std' : (h ? h + ' Std ' + m + ' min' : m + ' min');
  }
  function now() { return Math.floor(Date.now() / 1000); }
  // Uhrzeit-Offset Berlin (für Achsen-Striche auf runden Ortszeiten)
  function tzOff(t) {
    var p = new Intl.DateTimeFormat('en-US', { timeZone: TZ, hour12: false, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' })
      .formatToParts(new Date(t * 1000)).reduce(function (a, x) { a[x.type] = x.value; return a; }, {});
    var asUtc = Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour % 24, +p.minute, +p.second) / 1000;
    return asUtc - t;
  }

  // ------------------------------------------------------------------ Stil
  var css = '.gz-ss-open{cursor:zoom-in;transition:border-color .15s}.gz-ss-open:hover,.gz-ss-open:focus-visible{border-color:var(--wp--preset--color--accent-1);outline:none}'
    + '.gz-ss-open h3::after{content:"Vergrößern";float:right;font:500 .72rem/1.6 var(--wp--preset--font-family--fira-sans,inherit);letter-spacing:.06em;text-transform:uppercase;color:var(--wp--preset--color--accent-4);opacity:0;transition:opacity .15s}'
    + '.gz-ss-open:hover h3::after,.gz-ss-open:focus-visible h3::after{opacity:1}'
    + '.gss-ov{position:fixed;inset:0;z-index:100000;background:rgba(8,6,4,.78);display:flex;align-items:center;justify-content:center;padding:16px}'
    + '.gss-box{background:var(--wp--preset--color--base,#14110E);border:1px solid var(--wp--preset--color--accent-6,#3a3128);border-radius:10px;width:min(1180px,100%);max-height:100%;overflow:auto;padding:18px 20px 14px;box-shadow:0 20px 60px rgba(0,0,0,.6);color:var(--wp--preset--color--contrast,#f3ead8)}'
    + '.gss-head{display:flex;align-items:baseline;gap:.8rem;flex-wrap:wrap}.gss-head h2{margin:0;font-size:1.5rem}.gss-head .gss-sub{color:var(--wp--preset--color--accent-4);font-size:.9rem}'
    + '.gss-x{margin-left:auto;background:none;border:0;color:inherit;font-size:1.7rem;line-height:1;cursor:pointer;padding:0 .2rem}'
    + '.gss-row{display:flex;flex-wrap:wrap;gap:.35rem;align-items:center;margin:.7rem 0 0}'
    + '.gss-b{font:inherit;font-size:.85rem;padding:.25rem .7rem;border-radius:999px;border:1px solid var(--wp--preset--color--accent-6,#3a3128);background:var(--wp--preset--color--accent-5,#1d1915);color:inherit;cursor:pointer}'
    + '.gss-b:hover{border-color:var(--wp--preset--color--accent-1)}.gss-b[aria-pressed=true]{background:var(--wp--preset--color--accent-1,#E2B04A);color:#14110E;border-color:var(--wp--preset--color--accent-1,#E2B04A)}'
    + '.gss-b:disabled{opacity:.4;cursor:default}.gss-sep{width:1px;height:1.3rem;background:var(--wp--preset--color--accent-6);margin:0 .3rem}'
    + '.gss-span{font-size:.85rem;color:var(--wp--preset--color--accent-4);margin-left:auto}'
    + '.gss-chart{position:relative;margin-top:.8rem;user-select:none;-webkit-user-select:none}.gss-chart svg{display:block;width:100%;height:auto;touch-action:none;cursor:crosshair}'
    + '.gss-chart text{font-size:12px;fill:var(--wp--preset--color--accent-4,#b7a98f);font-family:inherit}.gss-grid{stroke:var(--wp--preset--color--accent-6,#3a3128);stroke-width:1}'
    + '.gss-tip{position:absolute;pointer-events:none;background:rgba(20,17,14,.95);border:1px solid var(--wp--preset--color--accent-6);border-radius:6px;padding:.4rem .6rem;font-size:.82rem;line-height:1.45;white-space:nowrap;display:none;z-index:2}'
    + '.gss-tip b{font-weight:600}.gss-tip i{display:inline-block;width:.7em;height:.7em;border-radius:2px;margin-right:.35em;vertical-align:-.05em}'
    + '.gss-leg{display:flex;flex-wrap:wrap;gap:.3rem .9rem;font-size:.85rem;margin:.5rem 0 0}.gss-leg button{font:inherit;background:none;border:0;color:inherit;cursor:pointer;padding:0;display:inline-flex;align-items:center;gap:.35rem}'
    + '.gss-leg button[aria-pressed=false]{opacity:.4;text-decoration:line-through}.gss-leg i{width:1em;height:.25em;border-radius:2px;display:inline-block}'
    + '.gss-hint{font-size:.8rem;color:var(--wp--preset--color--accent-4);margin:.4rem 0 0}.gss-stats{display:flex;flex-wrap:wrap;gap:.4rem 1.4rem;font-size:.88rem;margin:.6rem 0 0}.gss-stats b{font-weight:600}'
    + '.gss-load{position:absolute;top:8px;right:12px;font-size:.8rem;color:var(--wp--preset--color--accent-4)}'
    + '@media (max-width:600px){.gss-ov{padding:0}.gss-box{border-radius:0;height:100%;padding:14px 12px}.gss-span{margin-left:0;width:100%}}';
  el('style', { text: css }, document.head);

  // ------------------------------------------------------------------ Gerüst
  var ov, box, titleEl, subEl, metricRow, rangeBtns = [], backBtn, prevBtn, nextBtn, liveBtn, spanEl, chartEl, svg, tip, legEl, statsEl, loadEl, lastFocus;

  function build() {
    ov = el('div', { cls: 'gss-ov', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Diagramm vergrößert' });
    box = el('div', { cls: 'gss-box' }, ov);
    var head = el('div', { cls: 'gss-head' }, box);
    titleEl = el('h2', {}, head);
    subEl = el('span', { cls: 'gss-sub' }, head);
    var x = el('button', { cls: 'gss-x', 'aria-label': 'Schließen', title: 'Schließen (Esc)', text: '×' }, head);
    x.addEventListener('click', close);

    metricRow = el('div', { cls: 'gss-row', role: 'group', 'aria-label': 'Kennzahl' }, box);
    ORDER.forEach(function (k) {
      var b = el('button', { cls: 'gss-b', type: 'button', 'data-m': k, text: METRICS[k].title }, metricRow);
      b.addEventListener('click', function () { st.metric = k; st.hidden = {}; render(); });
    });

    var r = el('div', { cls: 'gss-row', role: 'group', 'aria-label': 'Zeitraum' }, box);
    RANGES.forEach(function (rg) {
      var b = el('button', { cls: 'gss-b', type: 'button', text: rg[0] }, r);
      b._sec = rg[1];
      b.addEventListener('click', function () { st.stack = []; setRange(now() - rg[1], now(), true); });
      rangeBtns.push(b);
    });
    el('span', { cls: 'gss-sep' }, r);
    prevBtn = el('button', { cls: 'gss-b', type: 'button', text: '◀', title: 'Früher', 'aria-label': 'Früher' }, r);
    nextBtn = el('button', { cls: 'gss-b', type: 'button', text: '▶', title: 'Später', 'aria-label': 'Später' }, r);
    liveBtn = el('button', { cls: 'gss-b', type: 'button', text: 'Jetzt', title: 'Bis jetzt anzeigen' }, r);
    backBtn = el('button', { cls: 'gss-b', type: 'button', text: '↶ Zurück', title: 'Letzten Zoom zurücknehmen' }, r);
    spanEl = el('span', { cls: 'gss-span' }, r);
    prevBtn.addEventListener('click', function () { shift(-0.5); });
    nextBtn.addEventListener('click', function () { shift(0.5); });
    liveBtn.addEventListener('click', function () { var w = st.bis - st.von; setRange(now() - w, now(), true); });
    backBtn.addEventListener('click', zoomOut);

    chartEl = el('div', { cls: 'gss-chart' }, box);
    svg = s('svg', { role: 'img' }, chartEl);
    tip = el('div', { cls: 'gss-tip' }, chartEl);
    loadEl = el('div', { cls: 'gss-load' }, chartEl);
    legEl = el('div', { cls: 'gss-leg' }, box);
    statsEl = el('div', { cls: 'gss-stats' }, box);
    el('p', { cls: 'gss-hint', text: 'Bereich mit der Maus aufziehen zum Hineinzoomen · Doppelklick zum Herauszoomen · Pfeiltasten ← → verschieben · Esc schließt.' }, box);

    ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
    document.addEventListener('keydown', function (e) {
      if (!ov.isConnected) return;
      if (e.key === 'Escape') close();
      else if (e.key === 'ArrowLeft' && !isField(e)) shift(-0.25);
      else if (e.key === 'ArrowRight' && !isField(e)) shift(0.25);
    });
    initPointer();
    window.addEventListener('resize', function () { if (ov.isConnected) draw(); });
  }
  function isField(e) { return /INPUT|TEXTAREA|SELECT/.test(e.target.tagName); }

  function open(metric, mode) {
    if (!ov) build();
    lastFocus = document.activeElement;
    st.metric = METRICS[metric] ? metric : 'bots';
    st.hidden = {};
    st.stack = [];
    document.body.appendChild(ov);
    document.documentElement.style.overflow = 'hidden';
    var w = typeof mode === 'number' ? mode : mode === 'd7' ? 7 * D : D;
    setRange(now() - w, now(), true);
    ov.querySelector('.gss-x').focus();
  }
  function close() {
    if (!ov || !ov.isConnected) return;
    ov.remove();
    document.documentElement.style.overflow = '';
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }

  // ------------------------------------------------------------------ Zeitraum
  function minT() { return st.data ? st.data.min : +(wrap.getAttribute('data-ss-seit') || 0); }
  function setRange(von, bis, live, push) {
    var n = now(), w = Math.max(600, bis - von);
    if (bis > n) { bis = n; von = bis - w; }
    if (von < minT() && minT()) { von = Math.min(minT(), n - 600); bis = Math.max(bis, von + 600); }
    if (push) st.stack.push([st.von, st.bis, st.live]);
    st.von = Math.round(von); st.bis = Math.round(bis);
    st.live = !!live || n - st.bis < 120;
    load();
  }
  function shift(frac) {
    var w = st.bis - st.von, d = Math.round(w * frac);
    if (frac > 0 && st.bis + d > now()) d = now() - st.bis;
    if (frac < 0 && st.von + d < minT()) d = minT() - st.von;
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
    drawControls();
    var url = API + (API.indexOf('?') < 0 ? '?' : '&') + 'von=' + st.von + '&bis=' + st.bis;
    fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (id !== st.req) return;
      st.data = d;
      st.von = d.von; st.bis = d.bis;
      loadEl.textContent = '';
      render();
    }).catch(function () { if (id === st.req) loadEl.textContent = 'Laden fehlgeschlagen'; });
  }

  // ------------------------------------------------------------------ Zeichnen
  var G = { W: 1000, H: 380, L: 52, R: 14, T: 14, B: 30 };
  var scale = null;

  function render() { drawControls(); draw(); }

  function drawControls() {
    var m = METRICS[st.metric];
    titleEl.textContent = m.title;
    subEl.textContent = m.hint || '';
    metricRow.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-m') === st.metric ? 'true' : 'false'); });
    var w = st.bis - st.von;
    rangeBtns.forEach(function (b) { b.setAttribute('aria-pressed', st.live && Math.abs(b._sec - w) < 90 ? 'true' : 'false'); });
    backBtn.disabled = !st.stack.length;
    nextBtn.disabled = now() - st.bis < 120;
    liveBtn.disabled = st.live;
    prevBtn.disabled = st.von <= minT() + 60;
    var same = fmt(st.von, { day: 'numeric', month: 'numeric' }) === fmt(st.bis, { day: 'numeric', month: 'numeric' });
    spanEl.textContent = fmt(st.von, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) + ' – '
      + (same ? fmt(st.bis, { hour: '2-digit', minute: '2-digit' }) : fmt(st.bis, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }))
      + (st.data ? ' · Auflösung ' + (st.data.schritt < H ? st.data.schritt / 60 + ' min' : st.data.schritt / H + ' Std') : '');
  }

  function niceStep(range, target) {
    var raw = range / target, p = Math.pow(10, Math.floor(Math.log10(raw))), f = raw / p;
    return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * p;
  }

  function seriesOf(m) {
    var pts = st.data ? st.data.punkte : [];
    return m.series.map(function (sr) {
      return { sr: sr, pts: pts.map(function (p) {
        var v = p[sr.i];
        if (sr.i !== 1 && p[1] !== null && p[1] < 0.5 && sr.i !== 4 && sr.i !== 5 && sr.i !== 6) v = null; // offline: keine Zählwerte
        if (sr.pct && v != null) v = v * 100;
        return [p[0], v];
      }) };
    });
  }

  function draw() {
    if (!st.data) return;
    var m = METRICS[st.metric];
    var cw = chartEl.clientWidth || 900;
    G.W = Math.max(320, cw);
    G.H = Math.round(Math.max(240, Math.min(420, G.W * 0.4)));
    G.L = 52;
    svg.setAttribute('viewBox', '0 0 ' + G.W + ' ' + G.H);
    svg.setAttribute('aria-label', m.title + ', ' + spanEl.textContent);
    while (svg.firstChild) svg.removeChild(svg.firstChild);

    var ser = seriesOf(m);
    var soll = m.soll && st.data.soll.length ? st.data.soll : null;
    var max = 0;
    ser.forEach(function (x) { if (isHidden(x.sr)) return; x.pts.forEach(function (p) { if (p[1] != null) max = Math.max(max, p[1]); }); });
    if (soll && !st.hidden.soll) soll.forEach(function (p) { max = Math.max(max, p[1]); });
    var ystep = niceStep(Math.max(m.fixedMax || max, 1), 5);
    if (!m.pct && ystep < 1) ystep = 1;
    var ymax = m.fixedMax || Math.max(ystep, Math.ceil(max * 1.05 / ystep) * ystep);
    var x0 = G.L, x1 = G.W - G.R, y0 = G.T, y1 = G.H - G.B;
    var X = function (t) { return x0 + (x1 - x0) * (t - st.von) / Math.max(1, st.bis - st.von); };
    var Y = function (v) { return y1 - (y1 - y0) * v / ymax; };
    scale = { X: X, Y: Y, x0: x0, x1: x1, y0: y0, y1: y1, T: function (px) { return st.von + (px - x0) / (x1 - x0) * (st.bis - st.von); } };

    // Offline-Bänder (Anteil nicht erreichbar → Deckkraft)
    var half = st.data.schritt / 2;
    st.data.punkte.forEach(function (p) {
      if (p[1] == null || p[1] >= 0.999) return;
      var a = Math.max(x0, X(p[0] - half)), b = Math.min(x1, X(p[0] + half));
      if (b > a) s('rect', { x: a, y: y0, width: Math.max(1.5, b - a), height: y1 - y0, fill: '#e0645a', opacity: (0.08 + 0.3 * (1 - p[1])).toFixed(2) }, svg);
    });

    // Raster + y-Achse
    for (var v = 0; v <= ymax + 1e-9; v += ystep) {
      var yy = Y(v);
      s('line', { cls: 'gss-grid', x1: x0, x2: x1, y1: yy, y2: yy }, svg);
      s('text', { x: x0 - 8, y: yy + 4, 'text-anchor': 'end', text: num(v, v % 1 ? 1 : 0) + (v && m.unit === ' %' ? ' %' : '') }, svg);
    }
    // x-Achse: runde Ortszeiten
    var span = st.bis - st.von;
    var steps = [300, 600, 900, 1800, H, 2 * H, 3 * H, 6 * H, 12 * H, D, 2 * D, 7 * D];
    var xs = steps[steps.length - 1];
    for (var i = 0; i < steps.length; i++) if (span / steps[i] <= Math.max(4, Math.floor((x1 - x0) / 95))) { xs = steps[i]; break; }
    var off = tzOff(st.von);
    var t = Math.ceil((st.von + off) / xs) * xs - off;
    for (; t <= st.bis; t += xs) {
      var o2 = tzOff(t);
      var tt = t + off - o2; // Sommerzeit-Wechsel
      var xx = X(tt);
      if (xx < x0 - 1 || xx > x1 + 1) continue;
      s('line', { cls: 'gss-grid', x1: xx, x2: xx, y1: y1, y2: y1 + 5 }, svg);
      var midnight = fmt(tt, { hour: '2-digit', minute: '2-digit' }) === '00:00';
      var lbl = xs >= D || (midnight && span > 12 * H) ? fmt(tt, { weekday: 'short', day: 'numeric', month: 'numeric' }) : fmt(tt, { hour: '2-digit', minute: '2-digit' });
      s('text', { x: xx, y: G.H - 9, 'text-anchor': 'middle', text: lbl, 'font-weight': midnight && xs < D ? '600' : '400' }, svg);
    }

    // Server-Starts
    (st.data.starts || []).forEach(function (u) {
      var xx = X(u.t);
      if (xx < x0 || xx > x1) return;
      s('line', { x1: xx, x2: xx, y1: y0, y2: y1, stroke: u.fehler ? '#e0645a' : '#9c8f78', 'stroke-dasharray': '2 3', 'stroke-width': 1 }, svg);
      s('text', { x: xx + 3, y: y0 + 11, text: '⟳', fill: u.fehler ? '#e0645a' : '#9c8f78' }, svg);
    });

    // Reihen
    var gap = st.data.schritt * 2.5;
    function path(pts) {
      var d = '', prev = null, open = false, segs = [], cur = [];
      pts.forEach(function (p) {
        if (p[1] == null || (prev != null && p[0] - prev > gap)) { if (cur.length) segs.push(cur); cur = []; }
        if (p[1] != null) cur.push([X(p[0]), Y(Math.min(p[1], ymax))]);
        prev = p[0];
      });
      if (cur.length) segs.push(cur);
      return segs;
    }
    var clip = s('clipPath', { id: 'gss-clip' }, s('defs', {}, svg));
    s('rect', { x: x0, y: y0 - 2, width: x1 - x0, height: y1 - y0 + 4 }, clip);
    var g = s('g', { 'clip-path': 'url(#gss-clip)' }, svg);
    if (soll && !st.hidden.soll) {
      var sd = path(soll).map(function (sg) { return 'M' + sg.map(function (q) { return q[0].toFixed(1) + ',' + q[1].toFixed(1); }).join('L'); }).join('');
      if (sd) s('path', { d: sd, fill: 'none', stroke: '#F4E3B5', 'stroke-width': 1.6, 'stroke-dasharray': '6 5', opacity: .8 }, g);
    }
    ser.forEach(function (x) {
      var sr = x.sr;
      if (isHidden(sr)) return;
      var segs = path(x.pts);
      segs.forEach(function (sg) {
        var d = 'M' + sg.map(function (q) { return q[0].toFixed(1) + ',' + q[1].toFixed(1); }).join('L');
        if (sr.area && sg.length > 1) s('path', { d: d + 'L' + sg[sg.length - 1][0].toFixed(1) + ',' + y1 + 'L' + sg[0][0].toFixed(1) + ',' + y1 + 'Z', fill: sr.color, opacity: .13 }, g);
        if (sg.length === 1) s('circle', { cx: sg[0][0], cy: sg[0][1], r: 3, fill: sr.color }, g);
        else s('path', { d: d, fill: 'none', stroke: sr.color, 'stroke-width': sr.thin ? 1.2 : 2, 'stroke-dasharray': sr.dash ? '6 4' : null, 'stroke-linejoin': 'round' }, g);
      });
    });
    if (!st.data.punkte.length) s('text', { x: (x0 + x1) / 2, y: (y0 + y1) / 2, 'text-anchor': 'middle', text: 'Für diesen Zeitraum gibt es keine Messwerte.' }, svg);

    // Interaktions-Ebene
    st.cross = s('line', { x1: 0, x2: 0, y1: y0, y2: y1, stroke: '#f3ead8', opacity: .35, 'stroke-width': 1, visibility: 'hidden' }, svg);
    st.dots = s('g', {}, svg);
    st.sel = s('rect', { x: 0, y: y0, width: 0, height: y1 - y0, fill: '#E2B04A', opacity: .15, visibility: 'hidden' }, svg);

    drawLegend(ser, soll);
    drawStats(ser);
  }
  function isHidden(sr) { return st.hidden[sr.i] === true || (sr.hidden && st.hidden[sr.i] !== false); }

  function drawLegend(ser, soll) {
    legEl.textContent = '';
    ser.forEach(function (x) {
      var b = el('button', { type: 'button', 'aria-pressed': isHidden(x.sr) ? 'false' : 'true', title: 'Ein-/ausblenden' }, legEl);
      el('i', { style: 'background:' + x.sr.color }, b);
      b.appendChild(document.createTextNode(x.sr.label));
      b.addEventListener('click', function () { st.hidden[x.sr.i] = !isHidden(x.sr); draw(); });
    });
    if (soll) {
      var b = el('button', { type: 'button', 'aria-pressed': st.hidden.soll ? 'false' : 'true' }, legEl);
      el('i', { style: 'background:repeating-linear-gradient(90deg,#F4E3B5 0 4px,transparent 4px 7px)' }, b);
      b.appendChild(document.createTextNode('Soll laut Tagesablauf'));
      b.addEventListener('click', function () { st.hidden.soll = !st.hidden.soll; draw(); });
    }
    var n = (st.data.starts || []).length;
    if (n) {
      var sp = el('span', { style: 'display:inline-flex;align-items:center;gap:.35rem;color:var(--wp--preset--color--accent-4)' }, legEl);
      sp.textContent = '⟳ Server-Start (' + n + ')';
    }
    if (st.data.punkte.some(function (p) { return p[1] != null && p[1] < 0.999; })) {
      var o = el('span', { style: 'display:inline-flex;align-items:center;gap:.35rem;color:var(--wp--preset--color--accent-4)' }, legEl);
      el('i', { style: 'background:#e0645a;opacity:.6' }, o);
      o.appendChild(document.createTextNode('nicht erreichbar'));
    }
  }

  function drawStats(ser) {
    statsEl.textContent = '';
    var m = METRICS[st.metric];
    ser.forEach(function (x) {
      if (isHidden(x.sr)) return;
      var vals = x.pts.map(function (p) { return p[1]; }).filter(function (v) { return v != null; });
      if (!vals.length) return;
      var mn = Math.min.apply(null, vals), mx = Math.max.apply(null, vals), avg = vals.reduce(function (a, b) { return a + b; }, 0) / vals.length;
      var d = m.unit === ' %' || avg < 10 ? 1 : 0;
      var e = el('span', {}, statsEl);
      el('b', { text: x.sr.label + ': ', style: 'color:' + x.sr.color }, e);
      e.appendChild(document.createTextNode('Ø ' + num(avg, d) + m.unit + ' · min ' + num(mn, d) + m.unit + ' · max ' + num(mx, d) + m.unit));
    });
  }

  // ------------------------------------------------------------------ Maus / Touch
  function svgX(e) {
    var r = svg.getBoundingClientRect();
    return (e.clientX - r.left) * (G.W / r.width);
  }
  function nearest(t) {
    var pts = st.data ? st.data.punkte : [], best = null, bd = Infinity;
    for (var i = 0; i < pts.length; i++) { var d = Math.abs(pts[i][0] - t); if (d < bd) { bd = d; best = pts[i]; } }
    return bd <= st.data.schritt * 1.5 ? best : null;
  }
  function hover(e) {
    if (!scale || !st.data) return;
    var px = svgX(e);
    if (px < scale.x0 || px > scale.x1) { hideTip(); return; }
    var p = nearest(scale.T(px));
    if (!p) { hideTip(); return; }
    var xx = scale.X(p[0]);
    st.cross.setAttribute('x1', xx); st.cross.setAttribute('x2', xx); st.cross.setAttribute('visibility', 'visible');
    while (st.dots.firstChild) st.dots.removeChild(st.dots.firstChild);
    var m = METRICS[st.metric];
    var html = '<b>' + fmt(p[0] - st.data.schritt / 2, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
      + (st.data.schritt > 300 ? ' – ' + fmt(p[0] + st.data.schritt / 2, { hour: '2-digit', minute: '2-digit' }) : '') + '</b>';
    seriesOf(m).forEach(function (x) {
      if (isHidden(x.sr)) return;
      var v = x.pts.filter(function (q) { return q[0] === p[0]; })[0];
      v = v ? v[1] : null;
      if (v != null) s('circle', { cx: xx, cy: scale.Y(v), r: 3.5, fill: x.sr.color, stroke: '#14110E', 'stroke-width': 1.5 }, st.dots);
      html += '<br><i style="background:' + x.sr.color + '"></i>' + x.sr.label + ': <b>' + num(v, v != null && v < 10 && v % 1 ? 1 : 0) + (v != null ? m.unit : '') + '</b>';
    });
    if (m.soll && st.data.soll.length && !st.hidden.soll) {
      var sv = null, sd = Infinity;
      st.data.soll.forEach(function (q) { var d = Math.abs(q[0] - p[0]); if (d < sd) { sd = d; sv = q[1]; } });
      if (sv != null && sd < 1800) html += '<br><i style="background:#F4E3B5"></i>Soll: <b>' + num(sv) + '</b>';
    }
    if (p[1] != null && p[1] < 0.999) html += '<br><span style="color:#e0645a">' + (p[1] <= 0.001 ? 'Server nicht erreichbar' : 'zeitweise nicht erreichbar (' + num((1 - p[1]) * 100) + ' %)') + '</span>';
    (st.data.starts || []).forEach(function (u) {
      if (Math.abs(u.t - p[0]) <= st.data.schritt / 2) html += '<br>⟳ Start ' + fmt(u.t, { hour: '2-digit', minute: '2-digit' }) + ' · vorher ' + (u.fehler ? '<span style="color:#e0645a">' + u.ende + '</span>' : u.ende) + (u.ende === 'läuft' ? '' : ', lief ' + dur(u.lief));
    });
    tip.innerHTML = html;
    tip.style.display = 'block';
    var r = svg.getBoundingClientRect(), cx = xx * r.width / G.W;
    var tw = tip.offsetWidth;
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
      down = { x: px, id: e.pointerId };
      svg.setPointerCapture(e.pointerId);
      hover(e);
    });
    svg.addEventListener('pointermove', function (e) {
      if (down && down.id === e.pointerId) {
        var px = Math.max(scale.x0, Math.min(scale.x1, svgX(e)));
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
      var a = scale.T(Math.min(down.x, px)), b = scale.T(Math.max(down.x, px));
      down = null;
      st.sel.setAttribute('visibility', 'hidden');
      if (Math.abs(scale.X(b) - scale.X(a)) > 8 && b - a >= 600) setRange(a, b, false, true);
      else if (b - a < 600 && Math.abs(scale.X(b) - scale.X(a)) > 8) { var c = (a + b) / 2; setRange(c - 300, c + 300, false, true); }
    }
    svg.addEventListener('pointerup', up);
    svg.addEventListener('pointercancel', function () { down = null; st.sel.setAttribute('visibility', 'hidden'); });
    svg.addEventListener('dblclick', function (e) { e.preventDefault(); zoomOut(); });
  }

  // ------------------------------------------------------------------ Große Diagramme auf der Seite (SW-325)
  // Vier Diagramme nebeneinander (Bots, Spieler, Takt, Allianz & Horde) mit Achsen, Tooltip und gemeinsamem Fadenkreuz.
  // Startdaten (24 Std) stehen in #gst-daten, andere Zeiträume kommen aus derselben REST-Route wie die große Ansicht.
  // Takt: Skala nach dem 98-%-Wert, einzelne Spitzen werden oben abgeschnitten und als ▲ markiert (Wert im Tooltip) –
  // vorher drückte eine Spitze von 17 s die ganze Kurve auf die Nulllinie. Spieler: Säulen „höchstens gleichzeitig“, Skala mindestens 0–4.
  var gst = wrap.querySelector('.gst-verlauf');
  if (gst) seite(gst);

  function esc(t) { return String(t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  function seite(root) {
    var P = { data: null, range: D, req: 0, t: null, aktiv: null, charts: [] };
    try { P.data = JSON.parse((document.getElementById('gst-daten') || {}).textContent || 'null'); } catch (e) { P.data = null; }
    var akzent = (getComputedStyle(wrap).getPropertyValue('--sw-accent') || '').trim() || '#E2B04A';
    var DG = {
      bots: { series: [{ i: 2, label: 'Bots online', color: akzent, area: true }], soll: true, min: 10 },
      spieler: { series: [{ i: 10, label: 'Spieler (höchstens gleichzeitig)', color: '#cdd2db', bars: true }], min: 4, ganz: true },
      takt: { unit: ' ms', robust: true, min: 10, spitze: 6, series: [
        { i: 4, label: 'typischer Takt (Median)', color: '#8BC34A', area: true }, { i: 5, label: 'langsamste 5 %', color: '#E0A040', dash: true }] },
      fraktion: { min: 10, stack: true, series: [{ i: 7, label: 'Allianz', color: '#4A8FE7', area: true }, { i: 8, label: 'Horde', color: '#D9534F', area: true }] }
    };
    var spanEl = root.querySelector('.gst-zr-span');

    root.querySelectorAll('.gst-dg').forEach(function (box) {
      var k = box.getAttribute('data-dg');
      if (!DG[k]) return;
      var c = { k: k, cfg: DG[k], box: box, fl: box.querySelector('.gst-dg-flaeche'), zahlen: box.querySelector('.gst-dg-zahlen'), leg: box.querySelector('.gst-dg-leg') };
      c.svg = s('svg', { role: 'img', 'aria-label': box.getAttribute('data-titel') || k }, c.fl);
      c.tip = el('div', { cls: 'gst-tip', hidden: '' }, c.fl);
      var g = box.querySelector('.gst-dg-gross');
      if (g) g.addEventListener('click', function () { open(k, P.range); });
      hoverBind(c);
      P.charts.push(c);
    });
    root.querySelectorAll('.gst-zr button[data-s]').forEach(function (b) {
      b.addEventListener('click', function () {
        root.querySelectorAll('.gst-zr button').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        P.range = +b.getAttribute('data-s');
        laden();
      });
    });
    document.addEventListener('pointerdown', function (e) { if (P.t != null && !e.target.closest('.gst-dg-flaeche')) { P.t = null; zeigen(); } });
    var rt;
    window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(alle, 120); });
    alle();

    function laden() {
      var id = ++P.req, n = now();
      root.classList.add('is-laedt');
      fetch(API + (API.indexOf('?') < 0 ? '?' : '&') + 'von=' + (n - P.range) + '&bis=' + n, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (id !== P.req) return; P.data = d; P.t = null; root.classList.remove('is-laedt'); alle(); })
        .catch(function () { if (id === P.req) { root.classList.remove('is-laedt'); if (spanEl) spanEl.textContent = 'Laden fehlgeschlagen – bitte noch einmal versuchen.'; } });
    }

    function alle() {
      var d = P.data;
      if (spanEl && d) {
        spanEl.textContent = fmt(d.von, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) + ' – '
          + fmt(d.bis, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
          + ' · je Punkt ' + (d.schritt < H ? d.schritt / 60 + ' min' : d.schritt / H + ' Std');
      }
      P.charts.forEach(zeichnen);
    }

    function reihen(c) {
      var pts = P.data ? P.data.punkte || [] : [];
      return c.cfg.series.map(function (sr) {
        return { sr: sr, pts: pts.map(function (p) {
          var v = p[sr.i] === undefined ? null : p[sr.i];
          if (p[1] != null && p[1] < 0.5) v = null; // überwiegend offline: keine Zählwerte
          return [p[0], v];
        }) };
      });
    }

    function zeichnen(c) {
      var svg = c.svg, d = P.data, cfg = c.cfg;
      while (svg.firstChild) svg.removeChild(svg.firstChild);
      var alt = c.fl.querySelector('.gst-dg-leer');
      if (alt) alt.remove();
      c.sc = null;
      if (!d) return;
      var W = Math.max(260, Math.round(c.fl.clientWidth || 600)), Ht = Math.max(180, Math.round(c.fl.clientHeight || 260));
      svg.setAttribute('viewBox', '0 0 ' + W + ' ' + Ht);
      var ser = stapeln(c, reihen(c));
      var soll = cfg.soll && d.soll && d.soll.length ? d.soll : null;
      var vals = [];
      ser.forEach(function (x) { x.pts.forEach(function (p) { if (p[1] != null) vals.push(p[1]); }); });
      var hat = vals.length > 0;
      if (soll) soll.forEach(function (p) { if (p[1] != null) vals.push(p[1]); });
      var top = vals.length ? Math.max.apply(null, vals) : 0;
      if (cfg.robust && vals.length > 20) {
        var so = vals.slice().sort(function (a, b) { return a - b; });
        top = Math.min(top, so[Math.floor((so.length - 1) * 0.98)] * 1.35);
      }
      top = Math.max(top, cfg.min || 1);
      var nT = Ht < 220 ? 4 : 5;
      var ystep = niceStep(top, nT);
      if (ystep < 1) ystep = 1;
      var ymax = Math.ceil(top / ystep) * ystep;
      if (ymax < top * 1.04) ymax += ystep;
      var labels = [];
      for (var v = 0; v <= ymax + 1e-9; v += ystep) labels.push([v, num(v) + (cfg.unit && v ? cfg.unit : '')]);
      var L = 14 + 7 * Math.max.apply(null, labels.map(function (l) { return l[1].length; }));
      var x0 = L, x1 = W - 10, y0 = 16, y1 = Ht - 26;
      var X = function (t) { return x0 + (x1 - x0) * (t - d.von) / Math.max(1, d.bis - d.von); };
      var Y = function (val) { return y1 - (y1 - y0) * Math.min(val, ymax) / ymax; };
      c.sc = { W: W, x0: x0, x1: x1, y0: y0, y1: y1, X: X, Y: Y, ymax: ymax, T: function (px) { return d.von + (px - x0) / (x1 - x0) * (d.bis - d.von); } };

      // Verläufe (Flächen)
      var defs = s('defs', {}, svg);
      ser.forEach(function (x, n) {
        var gr = s('linearGradient', { id: 'gst-g-' + c.k + n, x1: 0, x2: 0, y1: 0, y2: 1 }, defs);
        s('stop', { offset: '0', 'stop-color': x.sr.color, 'stop-opacity': cfg.series.length > 1 ? .22 : .38 }, gr);
        s('stop', { offset: '1', 'stop-color': x.sr.color, 'stop-opacity': .02 }, gr);
      });
      var clip = s('clipPath', { id: 'gst-c-' + c.k }, defs);
      s('rect', { x: x0, y: y0 - 2, width: x1 - x0, height: y1 - y0 + 3 }, clip);

      // nicht erreichbar
      var half = d.schritt / 2;
      (d.punkte || []).forEach(function (p) {
        if (p[1] == null || p[1] >= 0.999) return;
        var a = Math.max(x0, X(p[0] - half)), b = Math.min(x1, X(p[0] + half));
        if (b > a) s('rect', { x: a, y: y0, width: Math.max(1.5, b - a), height: y1 - y0, fill: '#e0645a', opacity: (0.08 + 0.3 * (1 - p[1])).toFixed(2) }, svg);
      });
      // Raster + y-Achse
      labels.forEach(function (l) {
        var yy = Math.round(Y(l[0])) + .5;
        s('line', { x1: x0, x2: x1, y1: yy, y2: yy, stroke: l[0] ? 'rgba(255,255,255,.08)' : 'rgba(255,255,255,.28)', 'stroke-width': 1 }, svg);
        s('text', { x: x0 - 8, y: yy + 4, 'text-anchor': 'end', text: l[1] }, svg);
      });
      // x-Achse: runde Ortszeiten
      var span = d.bis - d.von;
      var steps = [900, 1800, H, 2 * H, 3 * H, 6 * H, 12 * H, D, 2 * D, 3 * D, 7 * D];
      var xs = steps[steps.length - 1], maxT = Math.max(3, Math.floor((W - 70) / 80));
      for (var i = 0; i < steps.length; i++) if (span / steps[i] <= maxT) { xs = steps[i]; break; }
      var off = tzOff(d.von);
      for (var t = Math.ceil((d.von + off) / xs) * xs - off; t <= d.bis; t += xs) {
        var tt = t + off - tzOff(t), xx = X(tt);
        if (xx < x0 + 2 || xx > x1 - 2) continue;
        s('line', { x1: xx, x2: xx, y1: y0, y2: y1, stroke: 'rgba(255,255,255,.04)', 'stroke-width': 1 }, svg);
        s('line', { x1: xx, x2: xx, y1: y1, y2: y1 + 5, stroke: 'rgba(255,255,255,.28)', 'stroke-width': 1 }, svg);
        var mitt = fmt(tt, { hour: '2-digit', minute: '2-digit' }) === '00:00';
        var lbl = xs >= D || (mitt && span > 12 * H) ? fmt(tt, { weekday: 'short', day: 'numeric', month: 'numeric' }) : fmt(tt, { hour: '2-digit', minute: '2-digit' });
        s('text', { x: xx, y: Ht - 7, 'text-anchor': 'middle', text: lbl }, svg);
      }
      // Kapitelwechsel und Server-Starts (bei mehr als 3 Tagen nur die unerwarteten)
      (d.kapitel || []).forEach(function (k) {
        var xx = X(k.t);
        if (xx < x0 || xx > x1) return;
        s('line', { x1: xx, x2: xx, y1: y0, y2: y1, stroke: akzent, 'stroke-dasharray': '4 4', opacity: .75 }, svg);
        s('path', { d: 'M' + xx + ',' + (y0 - 10) + 'l5,5l-5,5l-5,-5z', fill: akzent }, svg);
      });
      (d.starts || []).forEach(function (u) {
        if (!u.fehler && span > 3 * D) return;
        var xx = X(u.t);
        if (xx < x0 || xx > x1) return;
        if (u.fehler) s('line', { x1: xx, x2: xx, y1: y0, y2: y1, stroke: '#e0645a', 'stroke-dasharray': '2 3', opacity: .8 }, svg);
        s('path', { d: 'M' + xx + ',' + (y1 - 8) + 'l4,7h-8z', fill: u.fehler ? '#e0645a' : '#9c8f78' }, svg);
      });

      // Reihen
      var g = s('g', { 'clip-path': 'url(#gst-c-' + c.k + ')' }, svg);
      var gap = d.schritt * 2.5, ueber = [];
      function segs(pts) {
        var out = [], cur = [], prev = null;
        pts.forEach(function (p) {
          if (p[1] == null || (prev != null && p[0] - prev > gap)) { if (cur.length) out.push(cur); cur = []; }
          if (p[1] != null) cur.push([X(p[0]), Y(p[1]), p[1]]);
          prev = p[0];
        });
        if (cur.length) out.push(cur);
        return out;
      }
      function pfad(sg) { return 'M' + sg.map(function (q) { return q[0].toFixed(1) + ',' + q[1].toFixed(1); }).join('L'); }
      if (soll) segs(soll).forEach(function (sg) {
        if (sg.length > 1) s('path', { d: pfad(sg), fill: 'none', stroke: '#F4E3B5', 'stroke-width': 1.5, 'stroke-dasharray': '6 5', opacity: .75 }, g);
      });
      ser.forEach(function (x, n) {
        var sr = x.sr;
        if (sr.bars) {
          var bw = Math.max(1, (x1 - x0) * d.schritt / Math.max(1, span) - (span <= D ? 0.6 : 1));
          x.pts.forEach(function (p) {
            if (p[1] == null || p[1] <= 0) return;
            var xx = X(p[0]), yy = Y(p[1]);
            s('rect', { x: xx - bw / 2, y: yy, width: bw, height: y1 - yy, fill: sr.color, opacity: .85 }, g);
          });
          return;
        }
        segs(x.pts).forEach(function (sg) {
          var unten = null;
          if (x.basis) {   // gestapelt: Fläche bis zur Linie darunter statt bis zur Nulllinie
            var bm = {};
            x.basis.forEach(function (p) { if (p[1] != null) bm[p[0]] = p[1]; });
            unten = sg.map(function (q) { var t0 = c.sc.T(q[0]), best = null, bd = Infinity; for (var k in bm) { var dd = Math.abs(k - t0); if (dd < bd) { bd = dd; best = bm[k]; } } return [q[0], Y(best || 0)]; });
          }
          if (sr.area && sg.length > 1) s('path', { d: pfad(sg) + (unten ? 'L' + unten.slice().reverse().map(function (q) { return q[0].toFixed(1) + ',' + q[1].toFixed(1); }).join('L')
            : 'L' + sg[sg.length - 1][0].toFixed(1) + ',' + y1 + 'L' + sg[0][0].toFixed(1) + ',' + y1) + 'Z', fill: x.basis ? x.sr.color : 'url(#gst-g-' + c.k + n + ')', opacity: x.basis || c.cfg.stack ? .28 : null }, g);
          if (sg.length === 1) s('circle', { cx: sg[0][0], cy: sg[0][1], r: 2.5, fill: sr.color }, g);
          else s('path', { d: pfad(sg), fill: 'none', stroke: sr.color, 'stroke-width': sr.dash ? 1.6 : 2, 'stroke-dasharray': sr.dash ? '6 4' : null, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }, g);
          sg.forEach(function (q) { if (q[2] > ymax) ueber.push([q[0], sr.color]); });
        });
      });
      // abgeschnittene Spitzen
      var lastX = -99;
      ueber.sort(function (a, b) { return a[0] - b[0]; }).forEach(function (u) {
        if (u[0] - lastX < 7) return;
        lastX = u[0];
        s('path', { d: 'M' + u[0] + ',' + (y0 - 1) + 'l4,7h-8z', fill: u[1], stroke: '#000', 'stroke-width': .6 }, svg);
      });
      if (!hat) {
        var leer = el('div', { cls: 'gst-dg-leer', text: 'Für diesen Zeitraum gibt es noch keine Messwerte.' }, c.fl);
        leer.setAttribute('aria-hidden', 'true');
      }
      c.cross = s('line', { x1: 0, x2: 0, y1: y0, y2: y1, stroke: '#f3ead8', opacity: .45, 'stroke-width': 1, visibility: 'hidden' }, svg);
      c.dots = s('g', {}, svg);
      c.ueber = ueber.length > 0;
      kennzahlen(c, reihen(c));
      legende(c, soll);
    }

    // Allianz & Horde übereinander: zweite Reihe = Summe, die erste bleibt Basis (Tooltip und Kennzahlen nutzen die Rohwerte)
    function stapeln(c, ser) {
      if (!c.cfg.stack || ser.length < 2) return ser;
      var a = ser[0].pts;
      return [ser[0], { sr: ser[1].sr, basis: a, pts: ser[1].pts.map(function (p, i) { return [p[0], p[1] == null || a[i][1] == null ? null : p[1] + a[i][1]]; }) }];
    }
    function stat(pts) {
      var v = pts.map(function (p) { return p[1]; }).filter(function (x) { return x != null; });
      if (!v.length) return null;
      var last = null;
      for (var i = pts.length - 1; i >= 0; i--) if (pts[i][1] != null) { last = pts[i][1]; break; }
      return { n: v.length, avg: v.reduce(function (a, b) { return a + b; }, 0) / v.length, max: Math.max.apply(null, v), min: Math.min.apply(null, v), last: last };
    }
    function kennzahlen(c, ser) {
      var h = '', a = stat(ser[0].pts), u = c.cfg.unit || '';
      if (!a) { c.zahlen.textContent = ''; return; }
      if (c.k === 'bots') h = '<span>zuletzt <b>' + num(a.last) + '</b></span><span>Ø <b>' + num(a.avg) + '</b></span><span>höchstens <b>' + num(a.max) + '</b></span>';
      else if (c.k === 'spieler') {
        var mit = ser[0].pts.filter(function (p) { return p[1] > 0; }).length;
        h = '<span>höchstens <b>' + num(a.max) + '</b> gleichzeitig</span><span>jemand online in <b>' + num(mit * 100 / a.n) + ' %</b> der Zeit</span>';
      } else if (c.k === 'takt') {
        var b = stat(ser[1].pts), sp = stat((P.data.punkte || []).map(function (p) { return [p[0], p[c.cfg.spitze]]; }));
        h = '<span>typisch Ø <b>' + num(a.avg, a.avg < 10 ? 1 : 0) + u + '</b></span>' + (b ? '<span>langsamste 5 % Ø <b>' + num(b.avg) + u + '</b></span>' : '')
          + (sp ? '<span>längster Takt <b>' + num(sp.max) + u + '</b></span>' : '');
      } else if (c.k === 'fraktion') {
        var hd = stat(ser[1].pts);
        var sum = a.avg + (hd ? hd.avg : 0);
        h = '<span style="color:#7fb0f0">Allianz Ø <b>' + num(a.avg) + '</b> (' + num(sum ? a.avg * 100 / sum : 0) + ' %)</span>'
          + (hd ? '<span style="color:#e98a86">Horde Ø <b>' + num(hd.avg) + '</b> (' + num(sum ? hd.avg * 100 / sum : 0) + ' %)</span>' : '');
      }
      c.zahlen.innerHTML = h;
    }
    function legende(c, soll) {
      var h = '';
      c.cfg.series.forEach(function (sr) {
        h += '<span><i style="background:' + (sr.dash ? 'repeating-linear-gradient(90deg,' + sr.color + ' 0 4px,transparent 4px 7px)' : sr.color) + (sr.bars ? ';height:.7rem;width:.5rem' : '') + '"></i>' + esc(sr.label) + '</span>';
      });
      if (soll) h += '<span><i style="background:repeating-linear-gradient(90deg,#F4E3B5 0 4px,transparent 4px 7px)"></i>Soll laut Tagesablauf</span>';
      if (c.ueber) h += '<span>▲ Spitze über dem Bildrand (Wert im Tooltip)</span>';
      var d = P.data;
      if ((d.kapitel || []).length) h += '<span><i style="background:' + akzent + ';width:.5rem;height:.5rem;transform:rotate(45deg)"></i>Kapitelwechsel</span>';
      var st = (d.starts || []).filter(function (u) { return u.fehler || d.bis - d.von <= 3 * D; });
      if (st.length) h += '<span>' + (st.some(function (u) { return !u.fehler; }) ? '<i style="background:#9c8f78;width:.5rem;height:.5rem;clip-path:polygon(50% 0,100% 100%,0 100%)"></i>Server-Start ' : '')
        + (st.some(function (u) { return u.fehler; }) ? '<i style="background:#e0645a;width:.5rem;height:.5rem;clip-path:polygon(50% 0,100% 100%,0 100%)"></i>unerwartet beendet' : '') + '</span>';
      if ((d.punkte || []).some(function (p) { return p[1] != null && p[1] < 0.999; })) h += '<span><i style="background:#e0645a;opacity:.6;height:.7rem"></i>nicht erreichbar</span>';
      c.leg.innerHTML = h;
    }

    // Fadenkreuz über alle vier Diagramme, Tooltip am Diagramm unter dem Zeiger
    function hoverBind(c) {
      function mv(e) {
        if (!c.sc) return;
        var r = c.svg.getBoundingClientRect(), px = (e.clientX - r.left) * (c.sc.W / r.width);
        if (px < c.sc.x0 || px > c.sc.x1) { if (e.pointerType === 'mouse') { P.t = null; zeigen(); } return; }
        P.t = c.sc.T(px); P.aktiv = c; zeigen();
      }
      c.svg.addEventListener('pointermove', mv);
      c.svg.addEventListener('pointerdown', mv);
      c.svg.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') { P.t = null; zeigen(); } });
    }
    function naechster(t) {
      var pts = P.data ? P.data.punkte || [] : [], best = null, bd = Infinity;
      for (var i = 0; i < pts.length; i++) { var dd = Math.abs(pts[i][0] - t); if (dd < bd) { bd = dd; best = pts[i]; } }
      return best && bd <= P.data.schritt * 1.5 ? best : null;
    }
    function zeigen() {
      var p = P.t == null ? null : naechster(P.t), d = P.data;
      P.charts.forEach(function (c) {
        if (!c.sc || !c.cross) return;
        while (c.dots.firstChild) c.dots.removeChild(c.dots.firstChild);
        if (!p) { c.cross.setAttribute('visibility', 'hidden'); c.tip.hidden = true; return; }
        var xx = c.sc.X(p[0]);
        c.cross.setAttribute('x1', xx); c.cross.setAttribute('x2', xx); c.cross.setAttribute('visibility', 'visible');
        var h = '<span class="gst-tip-t">' + fmt(p[0] - d.schritt / 2, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
          + (d.schritt > 300 ? ' – ' + fmt(p[0] + d.schritt / 2, { hour: '2-digit', minute: '2-digit' }) : '') + '</span>';
        var u = c.cfg.unit || '';
        var roh = reihen(c), gest = stapeln(c, roh);
        roh.forEach(function (x, n) {
          var q = x.pts.filter(function (z) { return z[0] === p[0]; })[0], v = q ? q[1] : null;
          var q2 = gest[n].pts.filter(function (z) { return z[0] === p[0]; })[0], v2 = q2 ? q2[1] : null;
          if (v2 != null && !x.sr.bars) s('circle', { cx: xx, cy: c.sc.Y(v2), r: 3.5, fill: x.sr.color, stroke: '#14110E', 'stroke-width': 1.5 }, c.dots);
          h += '<br><i style="background:' + x.sr.color + '"></i>' + esc(x.sr.label) + ': <b>' + num(v, v != null && v < 10 && v % 1 ? 1 : 0) + (v != null ? u : '') + '</b>';
        });
        if (c.cfg.spitze && p[c.cfg.spitze] != null && p[1] >= 0.5) h += '<br>längster Takt: <b>' + num(p[c.cfg.spitze]) + u + '</b>';
        if (c.cfg.soll && d.soll && d.soll.length) {
          var sv = null, sd = Infinity;
          d.soll.forEach(function (q) { var dd = Math.abs(q[0] - p[0]); if (dd < sd) { sd = dd; sv = q[1]; } });
          if (sv != null && sd < Math.max(1800, d.schritt)) h += '<br>Soll: <b>' + num(sv) + '</b>';
        }
        if (p[1] != null && p[1] < 0.999) h += '<br><span class="gst-tip-warn">' + (p[1] <= 0.001 ? 'Server nicht erreichbar' : 'zeitweise nicht erreichbar (' + num((1 - p[1]) * 100) + ' %)') + '</span>';
        var fang = Math.max(d.schritt / 2, (d.bis - d.von) * 0.012);
        (d.starts || []).forEach(function (st) {
          if (Math.abs(st.t - p[0]) <= fang && (st.fehler || d.bis - d.von <= 3 * D)) h += '<br>' + (st.fehler ? '<span class="gst-tip-warn">' : '') + 'Server-Start ' + fmt(st.t, { hour: '2-digit', minute: '2-digit' })
            + ' · vorher ' + esc(st.ende) + (st.ende === 'läuft' ? '' : ', lief ' + dur(st.lief)) + (st.fehler ? '</span>' : '');
        });
        (d.kapitel || []).forEach(function (k) { if (Math.abs(k.t - p[0]) <= fang) h += '<span class="gst-tip-kap">◆ ' + esc(k.text) + '</span>'; });
        if (c !== P.aktiv) { c.tip.hidden = true; return; }
        c.tip.innerHTML = h;
        c.tip.hidden = false;
        var r = c.svg.getBoundingClientRect(), cx = xx * r.width / c.sc.W, tw = c.tip.offsetWidth;
        c.tip.style.left = Math.max(0, Math.min(r.width - tw, cx + (cx > r.width / 2 ? -tw - 14 : 14))) + 'px';
      });
    }
  }

  // ------------------------------------------------------------------ Einstieg: Diagramme auf der Seite
  document.querySelectorAll('.gz-ss-open').forEach(function (b) {
    function go(e) {
      if (e.target.closest('a')) return;
      open(b.getAttribute('data-metric'), b.getAttribute('data-mode'));
    }
    b.addEventListener('click', go);
    b.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(e); } });
  });
})();
