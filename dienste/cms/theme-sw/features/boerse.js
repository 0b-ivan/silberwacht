/* Silberwacht – Börse: Werte-Tooltip wie im Spiel und Fadenkreuz im Kurs-Chart der Warenseite. */
(function () {
  'use strict';
  var T = window.SwItemTip;
  document.querySelectorAll('[data-gz-tip]').forEach(function (el) {
    try { if (T) el.innerHTML = T.tip(JSON.parse(el.dataset.gzTip)); } catch (e) { /* Rückfall: Text bleibt stehen */ }
  });

  function money(c) {
    c = Math.round(c);
    var g = Math.floor(c / 10000), s = Math.floor(c % 10000 / 100), k = c % 100;
    return (g ? '<span class="coin g">' + g.toLocaleString('de-DE') + '</span> ' : '') + (g || s ? '<span class="coin s">' + s + '</span> ' : '') +
      '<span class="coin k">' + k + '</span>';
  }
  var fmt = new Intl.DateTimeFormat('de-DE', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Berlin' });

  document.querySelectorAll('[data-gz-chart]').forEach(function (box) {
    var g;
    try { g = JSON.parse(box.dataset.gzChart); } catch (e) { return; }
    var svg = box.querySelector('svg');
    if (!svg || !g.pts || !g.pts.length) return;
    var NS = 'http://www.w3.org/2000/svg';
    var line = document.createElementNS(NS, 'line');
    line.setAttribute('class', 'gz-cross');
    line.setAttribute('y1', g.T);
    line.setAttribute('y2', g.H - g.B);
    line.style.display = 'none';
    svg.appendChild(line);
    var dot = document.createElementNS(NS, 'circle');
    dot.setAttribute('r', 4);
    dot.setAttribute('fill', '#E2B04A');
    dot.style.display = 'none';
    svg.appendChild(dot);
    var tip = document.createElement('div');
    tip.className = 'gz-hover';
    tip.hidden = true;
    box.appendChild(tip);
    var xOf = function (ts) { return g.L + (g.W - g.L - g.R) * (ts - g.from) / Math.max(1, g.to - g.from); };
    var yOf = function (v) { return g.T + (g.H - g.T - g.B) * (1 - (v - g.lo) / Math.max(1e-9, g.hi - g.lo)); };

    function show(ev) {
      var r = svg.getBoundingClientRect();
      var sx = (ev.clientX - r.left) * g.W / r.width;
      var ts = g.from + (sx - g.L) / (g.W - g.L - g.R) * (g.to - g.from);
      var best = g.pts[0];
      g.pts.forEach(function (p) { if (Math.abs(p[0] - ts) < Math.abs(best[0] - ts)) best = p; });
      var x = xOf(best[0]), y = yOf(best[1]);
      line.setAttribute('x1', x); line.setAttribute('x2', x); line.style.display = '';
      dot.setAttribute('cx', x); dot.setAttribute('cy', y); dot.style.display = '';
      tip.innerHTML = fmt.format(new Date((best[0] - 1800) * 1000)) + ' Uhr<br><b>' + money(best[1]) + '</b> Mittel<br>ab ' + money(best[2]) +
        '<br>' + best[3].toLocaleString('de-DE') + ' Angebote';
      tip.hidden = false;
      var bx = box.getBoundingClientRect();
      var px = r.left - bx.left + x * r.width / g.W, py = r.top - bx.top + y * r.height / g.H;
      var left = px + 12;
      if (left + tip.offsetWidth > bx.width - 4) left = px - tip.offsetWidth - 12;
      tip.style.left = Math.max(4, left) + 'px';
      tip.style.top = Math.max(4, py - tip.offsetHeight / 2) + 'px';
    }
    function hide() { line.style.display = 'none'; dot.style.display = 'none'; tip.hidden = true; }
    svg.addEventListener('pointermove', show);
    svg.addEventListener('pointerdown', show);
    svg.addEventListener('pointerleave', hide);
  });
})();
