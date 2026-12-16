/* Funktion „suche“: Suchfeld in der Kopfzeile mit Sofort-Vorschlägen. SW_NS = { rest, min, page, nonce }
 * Tastatur: / oder Strg/⌘+K springt ins Feld, ↑ ↓ wählt, Enter öffnet (ohne Auswahl: alle Treffer auf /suche/), Esc schließt. */
(function () {
  'use strict';
  var C = window.SW_NS || {};
  var root = document.querySelector('[data-sw-ns]');
  if (!root || !window.fetch) return;
  var form = root.querySelector('form');
  var input = root.querySelector('input[name="q"]');
  var pop = root.querySelector('.sw-ns-pop');
  var toggle = root.querySelector('[data-sw-ns-toggle]');
  var MIN = C.min || 3, timer = 0, ctrl = null, active = -1, cache = {}, seq = 0;
  var LUPE = '<svg class="sw-ns-ico-s" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5" fill="none" stroke="currentColor" stroke-width="2"/><path d="M15.5 15.5 21 21" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>';

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }
  function valid(q) { return q.length >= MIN || /^#?\d+$/.test(q); }
  function opts() { return Array.prototype.slice.call(pop.querySelectorAll('.sw-ns-opt')); }
  function setActive(i) {
    var o = opts();
    if (!o.length) { active = -1; return; }
    if (i < 0) i = o.length - 1;
    if (i >= o.length) i = 0;
    o.forEach(function (el, k) { el.setAttribute('aria-selected', k === i ? 'true' : 'false'); });
    active = i;
    input.setAttribute('aria-activedescendant', o[i].id);
    if (o[i].scrollIntoView) o[i].scrollIntoView({ block: 'nearest' });
  }
  function show(html) {
    pop.innerHTML = html;
    opts().forEach(function (el, k) { el.id = 'sw-ns-o' + k; el.setAttribute('aria-selected', 'false'); });
    active = -1;
    input.removeAttribute('aria-activedescendant');
    pop.hidden = false;
    input.setAttribute('aria-expanded', 'true');
    root.classList.add('is-active');
  }
  function close() {
    pop.hidden = true;
    input.setAttribute('aria-expanded', 'false');
    input.removeAttribute('aria-activedescendant');
    root.classList.remove('is-active');
    active = -1;
  }
  function openPanel(on) {
    root.classList.toggle('is-open', on);
    if (toggle) toggle.setAttribute('aria-expanded', on ? 'true' : 'false');
    if (on) { input.focus(); } else { close(); }
  }

  // Zuletzt gesucht (nur in diesem Browser)
  function recent() {
    try { var r = JSON.parse(localStorage.getItem('sw-ns-recent') || '[]'); return Array.isArray(r) ? r.slice(0, 5) : []; } catch (e) { return []; }
  }
  function remember(q) {
    q = (q || '').trim();
    if (!valid(q)) return;
    try {
      var r = recent().filter(function (x) { return String(x).toLowerCase() !== q.toLowerCase(); });
      r.unshift(q);
      localStorage.setItem('sw-ns-recent', JSON.stringify(r.slice(0, 5)));
    } catch (e) {}
  }
  function idle() {
    var h = '', r = recent();
    if (r.length) {
      h += '<div class="sw-ns-g" role="group" aria-label="Zuletzt gesucht"><div class="sw-ns-gt">Zuletzt gesucht</div>';
      r.forEach(function (q) {
        h += '<a class="sw-ns-opt sw-ns-recent" role="option" href="' + esc(C.page + '?q=' + encodeURIComponent(q)) + '">' + LUPE
          + '<span class="sw-ns-tx"><span class="sw-ns-t">' + esc(q) + '</span></span></a>';
      });
      h += '</div>';
    } else {
      h += '<p class="sw-ns-hint">Charaktere, Gilden, Gegenstände, Gegner, Quests, Gebiete, Börse, Zeitung, Chronik und Wissensdatenbank.</p>';
    }
    h += '<a class="sw-ns-opt sw-ns-all" role="option" href="' + esc(C.page) + '"><span>Erweiterte Suche mit Filtern</span><span aria-hidden="true">→</span></a>';
    show(h);
  }
  function run(q) {
    if (cache[q]) { show(cache[q]); return; }
    if (ctrl && ctrl.abort) ctrl.abort();
    ctrl = window.AbortController ? new AbortController() : null;
    var my = ++seq;
    root.classList.add('is-busy');
    fetch(C.rest + (C.rest.indexOf('?') === -1 ? '?' : '&') + 'modus=schnell&q=' + encodeURIComponent(q), {
      credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined, headers: C.nonce ? { 'X-WP-Nonce': C.nonce } : {}
    }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    }).then(function (j) {
      cache[q] = j.html || '';
      if (my === seq && input.value.trim() === q && document.activeElement === input) show(cache[q]);
    }).catch(function (e) {
      if (e && e.name === 'AbortError') return;
      if (my === seq) show('<p class="sw-ns-hint">Die Suche ist gerade nicht erreichbar.</p><a class="sw-ns-opt sw-ns-all" role="option" href="'
        + esc(C.page + '?q=' + encodeURIComponent(q)) + '"><span>Auf der Suchseite versuchen</span><span aria-hidden="true">→</span></a>');
    }).then(function () { if (my === seq) root.classList.remove('is-busy'); });
  }
  function update() {
    var q = input.value.trim();
    clearTimeout(timer);
    if (!q) { if (ctrl && ctrl.abort) ctrl.abort(); idle(); return; }
    if (!valid(q)) {
      show('<p class="sw-ns-hint">Mindestens ' + MIN + ' Zeichen …</p><a class="sw-ns-opt sw-ns-all" role="option" href="' + esc(C.page)
        + '"><span>Erweiterte Suche mit Filtern</span><span aria-hidden="true">→</span></a>');
      return;
    }
    timer = setTimeout(function () { run(q); }, cache[q] ? 0 : 220);
  }

  input.addEventListener('input', update);
  input.addEventListener('focus', update);
  input.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      if (pop.hidden) update();
      e.preventDefault();
      setActive(active + (e.key === 'ArrowDown' ? 1 : -1));
    } else if (e.key === 'Enter') {
      var o = opts();
      if (active >= 0 && o[active]) {
        e.preventDefault();
        remember(input.value);
        window.location.href = o[active].href;
      }
    } else if (e.key === 'Escape') {
      if (!pop.hidden) { close(); } else if (root.classList.contains('is-open')) { openPanel(false); if (toggle) toggle.focus(); } else { input.blur(); }
    }
  });
  form.addEventListener('submit', function (e) {
    var q = input.value.trim();
    if (!valid(q)) { e.preventDefault(); input.focus(); return; }
    remember(q);
  });
  pop.addEventListener('mousedown', function (e) { e.preventDefault(); }); // Fokus im Feld lassen
  pop.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a') : null;
    if (a && !a.classList.contains('sw-ns-recent')) remember(input.value);
  });
  document.addEventListener('click', function (e) {
    if (e.target === root) { openPanel(false); return; } // Klick auf den abgedunkelten Hintergrund (mobil)
    if (!root.contains(e.target)) { close(); if (root.classList.contains('is-open')) openPanel(false); }
  });
  input.addEventListener('blur', function () { setTimeout(function () { if (document.activeElement !== input) close(); }, 150); });
  if (toggle) toggle.addEventListener('click', function () { openPanel(!root.classList.contains('is-open')); });

  document.addEventListener('keydown', function (e) {
    var t = e.target, tag = t && t.tagName ? t.tagName.toLowerCase() : '';
    var typing = tag === 'input' || tag === 'textarea' || tag === 'select' || (t && t.isContentEditable);
    var k = (e.key === 'k' || e.key === 'K') && (e.ctrlKey || e.metaKey);
    if ((e.key === '/' && !typing && !e.ctrlKey && !e.metaKey && !e.altKey) || k) {
      e.preventDefault();
      if (getComputedStyle(form).display === 'none') openPanel(true);
      input.focus();
      input.select();
    }
  });
})();
