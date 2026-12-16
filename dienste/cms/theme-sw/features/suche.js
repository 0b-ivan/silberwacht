/* Funktion „suche“: Seite /suche/ – Live-Suche mit Filtern, Reitern und Blättern ohne Neuladen. SW_SU = { rest, min, nonce }
 * Ohne Skript funktioniert alles per GET-Formular und normalen Links. */
(function () {
  'use strict';
  var C = window.SW_SU || {};
  var form = document.querySelector('[data-sw-su]');
  var out = document.querySelector('[data-sw-su-result]');
  if (!form || !out || !C.rest || !window.fetch || !window.URLSearchParams) return;
  var input = form.querySelector('input[name="q"]');
  var seite = form.querySelector('input[name="seite"]');
  var badge = form.querySelector('[data-su-nactive]');
  var MIN = C.min || 3, timer = 0, ctrl = null, seq = 0, last = null;

  function params() {
    var p = new URLSearchParams();
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!el.name || el.disabled) return;
      if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) return;
      var v = (el.value || '').trim();
      if (v === '' || (el.name === 'seite' && v === '1') || (el.name === 'sort' && v === 'relevanz') || ((el.name === 'klasse' || el.name === 'zeit') && v === '0')) return;
      p.append(el.name, v);
    });
    return p;
  }
  function apply(p) {
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!el.name) return;
      if (el.type === 'checkbox' || el.type === 'radio') { el.checked = p.getAll(el.name).indexOf(el.value) !== -1; return; }
      if (el.type === 'submit' || el.type === 'button') return;
      var v = p.get(el.name);
      if (el.tagName === 'SELECT') {
        el.value = v === null ? el.options[0].value : v;
        if (el.selectedIndex < 0) el.selectedIndex = 0;
        return;
      }
      el.value = v === null ? (el.name === 'seite' ? '1' : '') : v;
    });
  }
  function countActive(p) {
    var n = 0;
    ['lv_von', 'klasse', 'fraktion', 'zeit', 'text', 'ah', 'sort'].forEach(function (k) { if (p.get(k)) n++; });
    if (p.get('lv_bis') && !p.get('lv_von')) n++;
    if (p.getAll('b[]').length) n++;
    if (p.getAll('qual[]').length) n++;
    if (badge) badge.textContent = n ? n + ' aktiv' : '';
  }
  function setUrl(p, push) {
    var s = p.toString();
    var url = location.pathname + (s ? '?' + s : '');
    try { history[push ? 'pushState' : 'replaceState'](null, '', url); } catch (e) {}
  }
  function run(push) {
    var p = params();
    var key = p.toString();
    countActive(p);
    if (key === last) return;
    last = key;
    var q = (p.get('q') || '');
    if (q.length < MIN && !/^#?\d+$/.test(q)) {
      if (ctrl && ctrl.abort) ctrl.abort();
      out.innerHTML = q.length ? '<p class="sw-muted">Bitte mindestens ' + MIN + ' Zeichen eingeben.</p>' : '';
      setUrl(p, false);
      return;
    }
    if (ctrl && ctrl.abort) ctrl.abort();
    ctrl = window.AbortController ? new AbortController() : null;
    var my = ++seq;
    out.setAttribute('aria-busy', 'true');
    fetch(C.rest + (C.rest.indexOf('?') === -1 ? '?' : '&') + key, {
      credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined, headers: C.nonce ? { 'X-WP-Nonce': C.nonce } : {}
    }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    }).then(function (j) {
      if (my !== seq) return;
      out.innerHTML = j.html || '';
      setUrl(p, push);
    }).catch(function (e) {
      if (e && e.name === 'AbortError') return;
      last = null;
      out.innerHTML = '<p class="sw-notice">Die Suche ist gerade nicht erreichbar.</p>';
    }).then(function () { if (my === seq) out.removeAttribute('aria-busy'); });
  }
  function resetPage() { if (seite) seite.value = '1'; }

  input.addEventListener('input', function () {
    resetPage();
    clearTimeout(timer);
    timer = setTimeout(function () { run(false); }, 350);
  });
  form.addEventListener('change', function (e) {
    if (e.target === input) return;
    resetPage();
    clearTimeout(timer);
    timer = setTimeout(function () { run(false); }, 120);
  });
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    clearTimeout(timer);
    last = null;
    run(true);
  });
  function follow(href, scroll) {
    var u;
    try { u = new URL(href, location.href); } catch (e) { return false; }
    apply(u.searchParams);
    clearTimeout(timer);
    run(true);
    if (scroll) form.scrollIntoView({ block: 'start', behavior: 'smooth' });
    return true;
  }
  out.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a[data-su-link]') : null;
    if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button) return;
    if (follow(a.href, !!a.closest('.sw-su-pager'))) e.preventDefault();
  });
  var reset = form.querySelector('[data-su-reset]');
  if (reset) reset.addEventListener('click', function (e) {
    e.preventDefault();
    var p = new URLSearchParams();
    if (input.value.trim()) p.set('q', input.value.trim());
    apply(p);
    run(true);
  });
  window.addEventListener('popstate', function () {
    apply(new URLSearchParams(location.search));
    last = null;
    run(false);
  });
  last = params().toString(); // Erstausgabe kommt vom Server
  countActive(params());
})();
