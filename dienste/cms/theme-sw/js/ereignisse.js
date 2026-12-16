/*
 * Belagerungsalarm (live) und Festtags-Animationen – gehört zum mu-plugin sw-ereignisse.php.
 * SW_EV = { status: REST-URL, karte: /karte/, fest: Theme-Kürzel oder '', pinned: Vorschau nicht überschreiben }
 */
(function () {
  'use strict';
  var C = window.SW_EV || {};
  var CITIES = ['Sturmwind', 'Eisenschmiede', 'Darnassus', 'Die Exodar', 'Orgrimmar', 'Unterstadt', 'Donnerfels', 'Silbermond'];
  var onMap = !!document.querySelector('.sw-karte');
  var reduced = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

  function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function clock(s) {
    s = Math.max(0, s | 0);
    var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
    return (h ? h + ':' + (m < 10 ? '0' : '') : (m < 10 ? '0' : '')) + m + ':' + (x < 10 ? '0' : '') + x;
  }

  // ---------------------------------------------------------------- Alarm
  var bar = document.getElementById('sw-alarm');
  var ALLIANZ = [0, 1, 2, 3];
  function renderAlarm(sieges) {
    if (!bar) return;
    var da = {};
    sieges.forEach(function (s) {
      var name = CITIES[s.city] || s.name;
      // links Allianz (blau), rechts Horde (rot): die Grenze wandert zu der Seite, die gerade unterliegt
      var allianzStadt = s.alliance != null ? s.alliance : ALLIANZ.indexOf(Number(s.city)) >= 0;
      var a = allianzStadt ? s.defenders | 0 : s.attackers | 0, h = allianzStadt ? s.attackers | 0 : s.defenders | 0;
      var anteil = a + h > 0 ? Math.round(a / (a + h) * 1000) / 10 : 50;
      var inner = '<span class="sw-alarm-seite is-a"><span class="w">Allianz </span><b>' + a + '</b></span><span class="sw-alarm-mitte">' +
        '<span class="sw-alarm-tag">Alarm</span> <strong>' + esc(name) + '</strong> ' +
        (s.cinematic ? 'Feinde rücken an – die Belagerung beginnt!' : 'wird gerade belagert!') +
        ' <span class="sw-alarm-meta">' + s.attackers + ' Angreifer gegen ' + s.defenders + ' Verteidiger' +
        (s.remaining > 0 ? ' · noch <span data-remaining="' + s.remaining + '">' + clock(s.remaining) + '</span>' : '') +
        '</span> <span class="sw-alarm-go">Zur Karte →</span></span>' +
        '<span class="sw-alarm-seite is-h"><b>' + h + '</b><span class="w"> Horde</span></span>';
      var el = bar.querySelector('.sw-alarm-item[data-city="' + s.city + '"]');
      if (!el) {
        el = document.createElement('a');
        el.className = 'sw-alarm-item';
        el.setAttribute('data-city', s.city);
        el.href = C.karte + '?stadt=' + s.city;
        bar.appendChild(el);
      }
      el.innerHTML = inner;
      el.style.setProperty('--allianz', anteil + '%');
      da[s.city] = true;
    });
    bar.querySelectorAll('.sw-alarm-item').forEach(function (el) { if (!da[el.getAttribute('data-city')]) el.remove(); });
    bar.hidden = !sieges.length;
  }
  setInterval(function () {
    document.querySelectorAll('[data-remaining]').forEach(function (el) {
      var r = Math.max(0, Number(el.getAttribute('data-remaining')) - 1);
      el.setAttribute('data-remaining', r);
      el.textContent = clock(r);
    });
  }, 1000);
  function poll() {
    if (document.hidden || !C.status) return;
    fetch(C.status, { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (j) {
      renderAlarm(j.sieges || []);
    }).catch(function () {});
  }
  if (!C.pinned) {
    setInterval(poll, 15000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
  }

  // ---------------------------------------------------------------- Festtags-Animation
  // kind: Emoji-Liste oder gezeichnete Form; dir: fall (nach unten), rise (nach oben), drift (quer)
  var FX = {
    winterhauch: [{ draw: 'snow', n: 70, dir: 'fall', size: [1.5, 4], speed: [18, 45], sway: 22 }],
    feuerwerk: [{ draw: 'firework' }],
    schlotternaechte: [{ emoji: ['🦇'], n: 7, dir: 'drift', size: [18, 30], speed: [35, 70], sway: 30 },
                       { emoji: ['🎃', '🕸️'], n: 5, dir: 'fall', size: [16, 24], speed: [12, 22], sway: 18 }],
    totentag: [{ emoji: ['🌼', '🏵️'], n: 16, dir: 'fall', size: [14, 22], speed: [16, 32], sway: 30 }],
    liebe: [{ emoji: ['💖', '💕', '💗', '🌹'], n: 14, dir: 'rise', size: [14, 24], speed: [14, 30], sway: 26 }],
    mondfest: [{ emoji: ['🏮'], n: 9, dir: 'rise', size: [18, 28], speed: [10, 20], sway: 14 },
               { draw: 'spark', n: 25, dir: 'rise', size: [1, 2.5], speed: [10, 25], sway: 10, color: '255,200,90' }],
    nobelgarten: [{ emoji: ['🌸', '🌷', '🥚', '🐰'], n: 15, dir: 'fall', size: [14, 22], speed: [14, 28], sway: 30 }],
    kinderwoche: [{ emoji: ['🎈'], n: 12, dir: 'rise', size: [20, 30], speed: [18, 34], sway: 18 }],
    sonnenwende: [{ draw: 'spark', n: 50, dir: 'rise', size: [1, 3], speed: [20, 55], sway: 16, color: '255,140,40' }],
    piratentag: [{ emoji: ['🪙'], n: 14, dir: 'fall', size: [12, 20], speed: [25, 50], sway: 10 },
                 { emoji: ['🦜'], n: 2, dir: 'drift', size: [22, 28], speed: [40, 60], sway: 20 }],
    braufest: [{ draw: 'bubble', n: 30, dir: 'rise', size: [2, 6], speed: [15, 40], sway: 8 },
               { emoji: ['🍺', '🥨'], n: 5, dir: 'fall', size: [16, 22], speed: [12, 22], sway: 20 }],
    pilgerfreuden: [{ emoji: ['🍂', '🍁', '🌽'], n: 16, dir: 'fall', size: [14, 22], speed: [16, 32], sway: 34 }],
    erntedank: [{ emoji: ['🍂', '🍁', '🌾'], n: 16, dir: 'fall', size: [14, 22], speed: [16, 32], sway: 34 }],
    dunkelmond: [{ draw: 'confetti', n: 45, dir: 'fall', size: [4, 8], speed: [20, 45], sway: 26 }],
  };
  var fxBtn = document.querySelector('.sw-fest-fx');
  var cfg = FX[C.fest];
  if (!cfg || onMap) { if (fxBtn) fxBtn.hidden = !cfg; return; }
  var enabled = !reduced && store('sw-fx') !== 'aus';
  if (fxBtn) {
    fxBtn.setAttribute('aria-pressed', enabled ? 'true' : 'false');
    if (reduced) fxBtn.hidden = true;
  }

  var cv = document.createElement('canvas');
  cv.className = 'sw-fx';
  cv.setAttribute('aria-hidden', 'true');
  document.body.appendChild(cv);
  var ctx = cv.getContext('2d');
  var W = 0, H = 0, dpr = Math.min(2, window.devicePixelRatio || 1), parts = [], sparks = [], nextBurst = 0, running = false, last = 0;
  var small = window.innerWidth < 700;
  var emojiCache = {};
  var CONFETTI = ['#e2b04a', '#b583e8', '#5fc3a8', '#e85d75', '#7fc4e8', '#f2f2f2'];

  function rnd(a, b) { return a + Math.random() * (b - a); }
  function emojiImg(ch, size) {
    var k = ch + '|' + Math.round(size);
    if (emojiCache[k]) return emojiCache[k];
    var c = document.createElement('canvas'), s = Math.ceil(size * 1.4 * dpr);
    c.width = c.height = s;
    var x = c.getContext('2d');
    x.font = (size * dpr) + 'px "Apple Color Emoji","Segoe UI Emoji","Noto Color Emoji",sans-serif';
    x.textAlign = 'center'; x.textBaseline = 'middle';
    x.fillText(ch, s / 2, s / 2);
    return (emojiCache[k] = c);
  }
  function spawn(g, p, initial) {
    p.g = g;
    p.size = rnd(g.size[0], g.size[1]);
    p.v = rnd(g.speed[0], g.speed[1]) * (p.size / g.size[1] * 0.5 + 0.5);
    p.phase = rnd(0, Math.PI * 2);
    p.rot = rnd(0, Math.PI * 2);
    p.vr = rnd(-1.2, 1.2);
    p.ch = g.emoji ? g.emoji[(Math.random() * g.emoji.length) | 0] : null;
    p.col = CONFETTI[(Math.random() * CONFETTI.length) | 0];
    if (g.dir === 'drift') {
      p.x = initial ? rnd(0, W) : -40; p.y = rnd(H * 0.05, H * 0.6);
    } else {
      p.x = rnd(0, W);
      p.y = initial ? rnd(0, H) : (g.dir === 'fall' ? -30 : H + 30);
    }
    p.x0 = p.x;
    return p;
  }
  function resize() {
    // Layout-Viewport statt innerWidth: auf dem Handy kann innerWidth breiter sein und die Seite seitlich verschieben
    var de = document.documentElement;
    W = de.clientWidth || window.innerWidth; H = de.clientHeight || window.innerHeight;
    cv.width = W * dpr; cv.height = H * dpr;
    cv.style.width = '100%'; cv.style.height = '100%';
  }
  function init() {
    resize();
    parts = [];
    cfg.forEach(function (g) {
      if (!g.n) return;
      var n = small ? Math.ceil(g.n / 2) : g.n;
      for (var i = 0; i < n; i++) parts.push(spawn(g, {}, true));
    });
  }
  function burst() {
    var x = rnd(W * 0.15, W * 0.85), y = rnd(H * 0.1, H * 0.45), hue = rnd(0, 360), n = small ? 30 : 55;
    for (var i = 0; i < n; i++) {
      var a = Math.PI * 2 * i / n + rnd(-0.05, 0.05), sp = rnd(60, 180);
      sparks.push({ x: x, y: y, vx: Math.cos(a) * sp, vy: Math.sin(a) * sp, life: rnd(1.1, 1.8), age: 0, hue: hue + rnd(-20, 20) });
    }
  }
  function frame(t) {
    if (!running) return;
    var dt = Math.min(0.05, (t - (last || t)) / 1000);
    last = t;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, W, H);
    for (var i = 0; i < parts.length; i++) {
      var p = parts[i], g = p.g;
      p.phase += dt * 1.3;
      p.rot += p.vr * dt;
      if (g.dir === 'fall') p.y += p.v * dt;
      else if (g.dir === 'rise') p.y -= p.v * dt;
      else { p.x0 += p.v * dt; p.y += Math.sin(p.phase * 2.2) * 0.6; }
      p.x = p.x0 + Math.sin(p.phase) * g.sway;
      if (p.y > H + 40 || p.y < -40 || p.x0 > W + 60) spawn(g, p, false);
      ctx.save();
      ctx.translate(p.x, p.y);
      if (p.ch) {
        var img = emojiImg(p.ch, p.size), s = img.width / dpr;
        ctx.rotate(g.dir === 'drift' ? Math.sin(p.phase * 2) * 0.25 : Math.sin(p.rot) * 0.5);
        ctx.globalAlpha = 0.6;
        ctx.drawImage(img, -s / 2, -s / 2, s, s);
      } else if (g.draw === 'snow') {
        ctx.globalAlpha = 0.55 + p.size / 10;
        ctx.fillStyle = '#fff';
        ctx.beginPath(); ctx.arc(0, 0, p.size, 0, Math.PI * 2); ctx.fill();
      } else if (g.draw === 'spark') {
        var fl = 0.5 + 0.5 * Math.sin(p.phase * 5);
        ctx.globalCompositeOperation = 'lighter';
        ctx.fillStyle = 'rgba(' + g.color + ',' + (0.35 + 0.5 * fl) + ')';
        ctx.shadowColor = 'rgba(' + g.color + ',1)'; ctx.shadowBlur = 8;
        ctx.beginPath(); ctx.arc(0, 0, p.size, 0, Math.PI * 2); ctx.fill();
      } else if (g.draw === 'bubble') {
        ctx.strokeStyle = 'rgba(255,215,140,.55)'; ctx.lineWidth = 1;
        ctx.beginPath(); ctx.arc(0, 0, p.size, 0, Math.PI * 2); ctx.stroke();
      } else if (g.draw === 'confetti') {
        ctx.rotate(p.rot);
        ctx.scale(1, Math.cos(p.phase * 3));
        ctx.globalAlpha = 0.85;
        ctx.fillStyle = p.col;
        ctx.fillRect(-p.size / 2, -p.size / 4, p.size, p.size / 2);
      }
      ctx.restore();
    }
    if (cfg[0].draw === 'firework') {
      if (t > nextBurst) { burst(); nextBurst = t + rnd(700, 1800); }
      ctx.globalCompositeOperation = 'lighter';
      for (var j = sparks.length - 1; j >= 0; j--) {
        var s2 = sparks[j];
        s2.age += dt;
        if (s2.age > s2.life) { sparks.splice(j, 1); continue; }
        s2.vy += 70 * dt; s2.vx *= 0.985; s2.vy *= 0.985;
        s2.x += s2.vx * dt; s2.y += s2.vy * dt;
        ctx.fillStyle = 'hsla(' + s2.hue + ',90%,65%,' + (1 - s2.age / s2.life) + ')';
        ctx.fillRect(s2.x - 1.2, s2.y - 1.2, 2.4, 2.4);
      }
      ctx.globalCompositeOperation = 'source-over';
    }
    requestAnimationFrame(frame);
  }
  function start() {
    if (running || !enabled || document.hidden) return;
    running = true; last = 0; cv.hidden = false;
    requestAnimationFrame(frame);
  }
  function stop() { running = false; }
  init();
  window.addEventListener('resize', function () { small = window.innerWidth < 700; init(); });
  document.addEventListener('visibilitychange', function () { if (document.hidden) stop(); else start(); });
  if (fxBtn) fxBtn.addEventListener('click', function () {
    enabled = !enabled;
    store('sw-fx', enabled ? 'an' : 'aus');
    fxBtn.setAttribute('aria-pressed', enabled ? 'true' : 'false');
    if (enabled) start(); else { stop(); ctx.clearRect(0, 0, W, H); cv.hidden = true; }
  });
  start();
})();
