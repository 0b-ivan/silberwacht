/* Lore-Kodex (/kodex/): Sprungmarken öffnen den Eintrag samt Gruppe, Suche filtert die entdeckten Einträge. */
(function () {
  'use strict';
  var root = document.querySelector('.sw-kodex');
  if (!root) return;

  function openTo(el) {
    for (var p = el; p && p !== root; p = p.parentElement) {
      if (p.tagName === 'DETAILS') p.open = true;
    }
  }
  function jump() {
    var id = decodeURIComponent(location.hash.slice(1));
    if (!/^e\d+$/.test(id)) return;
    var el = document.getElementById(id);
    if (!el) return;
    openTo(el);
    el.scrollIntoView({ block: 'start', behavior: 'smooth' });
    el.classList.add('is-target');
    setTimeout(function () { el.classList.remove('is-target'); }, 1600);
  }
  window.addEventListener('hashchange', jump);
  if (location.hash) jump();

  var input = root.querySelector('.kx-search');
  var info = root.querySelector('.kx-search-info');
  if (!input) return;
  var entries = Array.prototype.slice.call(root.querySelectorAll('details.kx-entry'));
  var groups = Array.prototype.slice.call(root.querySelectorAll('details.kx-group'));
  var hideable = Array.prototype.slice.call(root.querySelectorAll('.kx-locked, .kx-entry.is-locked, #kx-neueste'));
  var texts = entries.map(function (e) { return e.textContent.toLowerCase(); });
  var timer = null;

  function apply() {
    var q = input.value.trim().toLowerCase();
    root.classList.toggle('is-searching', q !== '');
    var hits = 0;
    entries.forEach(function (e, i) {
      var hit = q === '' || texts[i].indexOf(q) !== -1;
      e.hidden = !hit;
      if (hit) hits++;
    });
    // Wenige Treffer gleich aufgeklappt zeigen
    if (q !== '') entries.forEach(function (e) { e.open = !e.hidden && hits <= 5; });
    groups.forEach(function (g) {
      var any = g.querySelector('details.kx-entry:not([hidden])');
      g.hidden = q !== '' && !any;
      if (q !== '') g.open = !!any;
    });
    hideable.forEach(function (x) { x.hidden = q !== ''; });
    root.querySelectorAll('.kx-section').forEach(function (s) {
      s.hidden = q !== '' && !s.querySelector('details.kx-entry:not([hidden])');
    });
    info.textContent = q === '' ? '' : (hits === 1 ? '1 Eintrag gefunden' : hits + ' Einträge gefunden');
  }
  input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(apply, 120); });
})();
