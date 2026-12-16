/* Silberwacht – Zeitung zum Hören (features/vorlesen.php). Web Speech API, Absatz für Absatz. */
(function () {
  'use strict';
  var bar = document.querySelector('[data-sw-vl]');
  if (!bar || !('speechSynthesis' in window) || typeof window.SpeechSynthesisUtterance !== 'function') return;
  var synth = window.speechSynthesis;
  var btn = bar.querySelector('[data-act="play"]');
  var lbl = bar.querySelector('.sw-vl-lbl');
  var ico = btn.querySelector('[aria-hidden]');
  var stopBtn = bar.querySelector('[data-act="stop"]');
  var rateSel = bar.querySelector('[data-act="rate"]');
  var status = bar.querySelector('.sw-vl-status');
  var reduced = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var root = bar.parentNode.querySelector('.sw-z') || bar.parentNode;
  var MAX = 210;

  try { var r0 = localStorage.getItem('sw-vl-rate'); if (r0) rateSel.value = r0; } catch (e) {}

  // ---------------------------------------------------------------- Text sammeln
  function clean(s) { return String(s || '').replace(/\s+/g, ' ').replace(/[→←↑↓]/g, '').trim(); }
  function split(text) {
    if (text.length <= MAX) return [text];
    var sents = text.match(/[^.!?…]+(?:[.!?…]+["“”»«')]*|$)\s*/g) || [text], out = [], cur = '';
    sents.forEach(function (s) {
      s = s.trim();
      if (!s) return;
      while (s.length > MAX + 60) { // überlange Sätze an Kommas teilen
        var cut = s.lastIndexOf(',', MAX);
        if (cut < 40) cut = s.lastIndexOf(' ', MAX);
        if (cut < 40) cut = MAX;
        if (cur) { out.push(cur); cur = ''; }
        out.push(s.slice(0, cut + 1).trim());
        s = s.slice(cut + 1).trim();
      }
      if (cur && (cur + ' ' + s).length > MAX) { out.push(cur); cur = s; } else cur = cur ? cur + ' ' + s : s;
    });
    if (cur) out.push(cur);
    return out;
  }
  function collect() {
    var parts = [];
    var meta = root.querySelector('.sw-z-meta');
    if (meta) {
      var m = Array.prototype.map.call(meta.children, function (x) { return clean(x.textContent); })
        .filter(function (t) { return t && !/^Preis/i.test(t); });
      var title = root.querySelector('.sw-z-title');
      parts.push({ el: meta.parentNode, text: clean(title ? title.textContent : 'Azeroth-Kurier') + '. ' + m.join(', ') + '.' });
    }
    var nodes = root.querySelectorAll('h1, h2, h3, h4, p, li, blockquote');
    Array.prototype.forEach.call(nodes, function (el) {
      if (el.closest('figure, figcaption, .sw-z-meta, .sw-vl, script, style, [aria-hidden="true"]')) return;
      if (el.classList.contains('sw-z-title')) return;
      if (el.tagName === 'P' && el.closest('li')) return;
      var t = clean(el.textContent);
      if (!t || /lesen\s*$/i.test(t) && el.querySelector('a') && t.length < 40) return; // „Ganzes Kapitel lesen →“
      if (/^h\d$/i.test(el.tagName) && !/[.!?:…]$/.test(t)) t += '.';
      split(t).forEach(function (c) { parts.push({ el: el, text: c }); });
    });
    return parts;
  }

  // ---------------------------------------------------------------- Stimme
  var voice = null;
  function pickVoice() {
    var vs = synth.getVoices() || [], best = null, bestScore = -1;
    vs.forEach(function (v) {
      var l = (v.lang || '').toLowerCase().replace('_', '-');
      if (l.indexOf('de') !== 0) return;
      var s = (l === 'de-de' ? 3 : 2) + (v.localService ? 1 : 0) + (/Anna|Petra|Markus|Helena|Katja|Conrad|Amala|Yannick|Google|Natural/i.test(v.name) ? 1 : 0);
      if (s > bestScore) { best = v; bestScore = s; }
    });
    voice = best;
    return vs.length;
  }

  // ---------------------------------------------------------------- Abspielen
  var parts = null, idx = 0, state = 'idle', token = 0, nowEl = null;
  function mark(el) {
    if (nowEl === el) return;
    if (nowEl) nowEl.classList.remove('sw-vl-now');
    nowEl = el;
    if (!el) return;
    el.classList.add('sw-vl-now');
    var r = el.getBoundingClientRect();
    if (r.top < 0 || r.bottom > window.innerHeight) el.scrollIntoView({ block: 'center', behavior: reduced ? 'auto' : 'smooth' });
  }
  function ui() {
    var playing = state === 'playing';
    ico.textContent = playing ? '⏸' : '▶';
    lbl.textContent = playing ? 'Pause' : (state === 'paused' ? 'Weiter' : 'Vorlesen');
    btn.setAttribute('aria-pressed', playing ? 'true' : 'false');
    stopBtn.disabled = state === 'idle';
    status.textContent = state === 'idle' ? '' : (idx + 1) + ' / ' + parts.length;
  }
  function speakFrom(i) {
    var my = ++token;
    if (i >= parts.length) { finish(); return; }
    idx = i;
    var p = parts[i];
    var u = new SpeechSynthesisUtterance(p.text);
    u.lang = voice ? voice.lang : 'de-DE';
    if (voice) u.voice = voice;
    u.rate = parseFloat(rateSel.value) || 1;
    u.onend = function () { if (my === token && state === 'playing') speakFrom(i + 1); };
    u.onerror = function (e) {
      if (my !== token || state !== 'playing') return;
      if (e && (e.error === 'interrupted' || e.error === 'canceled')) return;
      speakFrom(i + 1);
    };
    mark(p.el);
    ui();
    synth.speak(u);
  }
  function play() {
    if (!parts) parts = collect();
    if (!parts.length) return;
    state = 'playing';
    synth.cancel();
    var start = idx;
    setTimeout(function () { if (state === 'playing') speakFrom(start); }, 60); // Chrome verschluckt speak() direkt nach cancel()
    ui();
  }
  function pause() { // als „abbrechen und Stelle merken“ – pause()/resume() sind in Chrome/Android unzuverlässig
    state = 'paused';
    token++;
    synth.cancel();
    ui();
  }
  function finish() {
    state = 'idle';
    token++;
    idx = 0;
    synth.cancel();
    mark(null);
    ui();
  }

  btn.addEventListener('click', function () { if (state === 'playing') pause(); else play(); });
  stopBtn.addEventListener('click', finish);
  rateSel.addEventListener('change', function () {
    try { localStorage.setItem('sw-vl-rate', rateSel.value); } catch (e) {}
    if (state === 'playing') play(); // aktuellen Abschnitt im neuen Tempo neu beginnen
  });
  window.addEventListener('pagehide', function () { token++; synth.cancel(); });

  // Knopf erst zeigen, wenn der Browser Stimmen hat (Chrome lädt sie verzögert)
  function show() { bar.hidden = false; }
  if (pickVoice() > 0) show();
  else {
    var shown = false;
    var onv = function () { if (!shown && pickVoice() > 0) { shown = true; show(); } };
    if (synth.addEventListener) synth.addEventListener('voiceschanged', onv); else synth.onvoiceschanged = onv;
    setTimeout(onv, 600);
    setTimeout(onv, 2500);
  }
  if (synth.addEventListener) synth.addEventListener('voiceschanged', pickVoice);
})();
