/* Silberwacht – Widget-System: Live-Karte, Mauerwerk-Raster und Anpassen von „Mein Silberwacht“
   (features/_widgets.php, features/dashboard.php) */
(function () {
  'use strict';

  // ------------------------------------------------------------ Live-Karte: Kontinent wechseln
  document.addEventListener('click', function (e) {
    var b = e.target.closest('.sw-wg-tab[data-map]');
    if (!b) return;
    var box = b.closest('.sw-wg-map');
    var f = box && box.querySelector('iframe');
    if (!f) return;
    try {
      var u = new URL(f.src, location.href);
      u.searchParams.set('map', b.getAttribute('data-map'));
      f.src = u.toString();
    } catch (err) { return; }
    box.querySelectorAll('.sw-wg-tab').forEach(function (t) { t.setAttribute('aria-pressed', t === b ? 'true' : 'false'); });
  });

  // ------------------------------------------------------------ Mauerwerk: jedes Widget nur so hoch wie sein Inhalt, Lücken füllt das Raster
  var ROW = 4;
  function gap(grid) { return parseFloat(getComputedStyle(grid).columnGap) || 16; }
  function fit(item) {
    var grid = item.parentElement;
    if (!grid || !grid.classList.contains('is-masonry')) return;
    if (getComputedStyle(grid).display !== 'grid') { item.style.gridRowEnd = ''; return; }
    item.style.gridRowEnd = 'span ' + Math.max(1, Math.ceil((item.getBoundingClientRect().height + gap(grid)) / ROW));
  }
  var ro = 'ResizeObserver' in window ? new ResizeObserver(function (en) { en.forEach(function (x) { fit(x.target); }); }) : null;
  function watch(item) {
    if (ro) ro.observe(item); else fit(item);
    item.querySelectorAll('img').forEach(function (i) { if (!i.complete) i.addEventListener('load', function () { fit(item); }, { once: true }); });
  }
  function fitAll() { document.querySelectorAll('.sw-wg-grid.is-masonry > .sw-wg').forEach(fit); }
  document.querySelectorAll('.sw-wg-grid.is-masonry > .sw-wg').forEach(watch);
  window.addEventListener('resize', fitAll);

  // ------------------------------------------------------------ Mein Silberwacht: Anpassen direkt im Raster
  var root = document.querySelector('.sw-db[data-rest]');
  if (!root) return;
  var grid = root.querySelector('.sw-db-grid');
  var bar = root.querySelector('.sw-db-bar');
  var cat = root.querySelector('.sw-db-cat');
  var toggle = root.querySelector('.sw-db-toggle');
  var status = root.querySelector('.sw-db-status');
  var empty = root.querySelector('.sw-db-empty');
  if (!grid || !bar || !cat || !toggle) return;
  var SML = { 4: 'S', 8: 'M', 12: 'L' };
  var NAME = { 4: 'schmal', 8: 'breit', 12: 'ganze Breite' };
  var editing = false;
  var dirty = false;
  var snapshot = '';

  function say(t) { if (status) status.textContent = t; }
  function items() { return Array.prototype.slice.call(grid.querySelectorAll(':scope > .sw-wg')); }
  function title(w) { return w.getAttribute('data-title') || w.getAttribute('data-wg'); }
  function state() { return items().map(function (w) { return { id: w.getAttribute('data-wg'), s: parseInt(w.getAttribute('data-size'), 10) || 4 }; }); }
  function mk(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function btn(cls, label, text) { var b = mk('button', cls, text); b.type = 'button'; b.setAttribute('aria-label', label); b.title = label; return b; }

  function setSize(w, s) {
    w.setAttribute('data-size', s);
    w.style.setProperty('--span', s);
    w.style.setProperty('--span-t', s >= 8 ? 12 : 6);
    w.classList.toggle('is-wide', s >= 8);
    w.classList.toggle('is-full', s >= 12);
    w.querySelectorAll('.sw-wg-sz').forEach(function (b) { b.setAttribute('aria-pressed', String(parseInt(b.dataset.s, 10) === s)); });
  }

  function tools(w) {
    if (w.querySelector(':scope > .sw-wg-tools')) return;
    var t = mk('div', 'sw-wg-tools');
    var grip = btn('sw-wg-grip', title(w) + ' verschieben (ziehen)', '⠿');
    var up = btn('sw-wg-tb', title(w) + ' nach vorne', '↑');
    var dn = btn('sw-wg-tb', title(w) + ' nach hinten', '↓');
    var sizes = mk('span', 'sw-wg-sizes');
    (w.getAttribute('data-sizes') || '').split(',').map(Number).filter(Boolean).forEach(function (s) {
      var b = btn('sw-wg-sz', 'Breite ' + (NAME[s] || s), SML[s] || s);
      b.dataset.s = s;
      b.setAttribute('aria-pressed', String(parseInt(w.getAttribute('data-size'), 10) === s));
      b.addEventListener('click', function () { setSize(w, s); dirty = true; say(title(w) + ': ' + (NAME[s] || s) + '.'); });
      sizes.appendChild(b);
    });
    var rm = btn('sw-wg-tb sw-wg-rm', title(w) + ' entfernen', '✕');
    up.addEventListener('click', function () { var p = w.previousElementSibling; if (p) { grid.insertBefore(w, p); moved(w, up); } });
    dn.addEventListener('click', function () { var n = w.nextElementSibling; if (n) { grid.insertBefore(n, w); moved(w, dn); } });
    rm.addEventListener('click', function () {
      var next = w.nextElementSibling || w.previousElementSibling;
      if (ro) ro.unobserve(w);
      w.remove();
      dirty = true;
      catalog();
      say(title(w) + ' entfernt.');
      var f = next && next.querySelector('.sw-wg-rm');
      (f || toggle).focus();
    });
    grip.addEventListener('pointerdown', function (e) { drag(e, w); });
    grip.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') { e.preventDefault(); up.click(); grip.focus(); }
      if (e.key === 'ArrowDown' || e.key === 'ArrowRight') { e.preventDefault(); dn.click(); grip.focus(); }
    });
    t.append(grip, mk('span', 'sw-wg-tname', title(w)), sizes, up, dn, rm);
    w.insertBefore(t, w.firstChild);
  }

  function moved(w, focusEl) {
    dirty = true;
    var i = items().indexOf(w);
    say(title(w) + ' ist jetzt an Stelle ' + (i + 1) + ' von ' + items().length + '.');
    w.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    if (focusEl) focusEl.focus();
  }

  // Ziehen mit Pointer-Events (Maus, Stift, Finger) und sichtbarem Platzhalter
  function drag(e, w) {
    if (e.button !== undefined && e.button !== 0) return;
    e.preventDefault();
    var r = w.getBoundingClientRect();
    var ph = mk('div', 'sw-wg sw-wg-ph');
    ph.style.cssText = w.style.cssText;
    ph.style.height = r.height + 'px';
    ph.style.gridRowEnd = w.style.gridRowEnd;
    grid.insertBefore(ph, w);
    var dx = e.clientX - r.left, dy = e.clientY - r.top;
    w.classList.add('is-dragging');
    w.style.width = r.width + 'px';
    w.style.height = r.height + 'px';
    w.style.left = r.left + 'px';
    w.style.top = r.top + 'px';
    var raf = 0, lx = e.clientX, ly = e.clientY;
    function place() {
      raf = 0;
      w.style.left = (lx - dx) + 'px';
      w.style.top = (ly - dy) + 'px';
      var el = document.elementFromPoint(lx, ly);
      var t = el && el.closest('.sw-db-grid > .sw-wg');
      if (!t || t === ph) return;
      var tr = t.getBoundingClientRect();
      var after = (ly - tr.top) / tr.height > 0.5 || ((lx - tr.left) / tr.width > 0.6 && (ly - tr.top) / tr.height > 0.2);
      grid.insertBefore(ph, after ? t.nextSibling : t);
      fit(ph);
    }
    function mv(ev) {
      lx = ev.clientX; ly = ev.clientY;
      if (!raf) raf = requestAnimationFrame(place);
      if (ly < 60) window.scrollBy(0, -12); else if (ly > window.innerHeight - 60) window.scrollBy(0, 12);
    }
    function up() {
      document.removeEventListener('pointermove', mv);
      document.removeEventListener('pointerup', up);
      document.removeEventListener('pointercancel', up);
      if (raf) cancelAnimationFrame(raf);
      grid.insertBefore(w, ph);
      ph.remove();
      w.classList.remove('is-dragging');
      ['width', 'height', 'left', 'top'].forEach(function (k) { w.style[k] = ''; });
      fit(w);
      moved(w, w.querySelector('.sw-wg-grip'));
    }
    document.addEventListener('pointermove', mv);
    document.addEventListener('pointerup', up);
    document.addEventListener('pointercancel', up);
  }

  // Katalog: aktive Widgets ausgegraut
  function catalog() {
    var on = {};
    items().forEach(function (w) { on[w.getAttribute('data-wg')] = true; });
    cat.querySelectorAll('.sw-db-tile').forEach(function (t) {
      var a = !!on[t.dataset.id];
      t.classList.toggle('is-active', a);
      var b = t.querySelector('.sw-db-addbtn');
      b.disabled = a;
      b.textContent = a ? 'Schon dabei' : '+ Hinzufügen';
    });
    if (empty) empty.hidden = items().length > 0;
  }
  cat.addEventListener('click', function (e) {
    var b = e.target.closest('.sw-db-addbtn');
    if (!b || b.disabled) return;
    var t = b.closest('.sw-db-tile');
    b.disabled = true;
    b.textContent = 'Wird geladen …';
    var u = new URL(root.dataset.rest + '/widget', location.href);
    u.searchParams.set('id', t.dataset.id);
    u.searchParams.set('s', t.dataset.size);
    fetch(u.toString(), { credentials: 'same-origin', headers: { 'X-WP-Nonce': root.dataset.nonce } })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.ok) throw new Error(j.message || ('Fehler ' + r.status)); return j; }); })
      .then(function (j) {
        var box = document.createElement('div');
        box.innerHTML = j.html;
        var w = box.firstElementChild;
        grid.appendChild(w);
        tools(w);
        watch(w);
        w.classList.add('is-new');
        dirty = true;
        catalog();
        w.scrollIntoView({ block: 'center', behavior: 'smooth' });
        say(title(w) + ' hinzugefügt – am Ende deiner Seite.');
        var g = w.querySelector('.sw-wg-grip');
        if (g) g.focus({ preventScroll: true });
      })
      .catch(function (err) { say('Hinzufügen fehlgeschlagen: ' + err.message); catalog(); });
  });

  function setEditing(on) {
    editing = on;
    root.classList.toggle('is-editing', on);
    bar.hidden = !on;
    cat.hidden = !on;
    toggle.setAttribute('aria-pressed', String(on));
    toggle.textContent = on ? 'Fertig' : 'Anpassen';
    items().forEach(function (w) {
      if (on) tools(w);
      else { var t = w.querySelector(':scope > .sw-wg-tools'); if (t) t.remove(); w.classList.remove('is-new'); }
    });
    // Inhalte im Bearbeiten-Modus nicht anklickbar (Links, Karten-iframe)
    grid.querySelectorAll('.sw-wg-body a, .sw-wg-more a, .sw-wg-body button, .sw-wg-body iframe').forEach(function (a) {
      if (on) a.setAttribute('tabindex', '-1'); else a.removeAttribute('tabindex');
    });
    if (on) { snapshot = JSON.stringify(state()); dirty = false; catalog(); say(''); }
  }

  function save() {
    var cur = state();
    if (!dirty && JSON.stringify(cur) === snapshot) { setEditing(false); toggle.focus(); return Promise.resolve(); }
    say('Wird gespeichert …');
    return fetch(root.dataset.rest, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': root.dataset.nonce },
      body: JSON.stringify({ widgets: cur })
    }).then(function (r) {
      return r.json().then(function (j) { if (!r.ok || !j.ok) throw new Error(j.message || ('Fehler ' + r.status)); return j; });
    }).then(function () {
      setEditing(false);
      say('');
      toggle.focus();
      flash('Gespeichert.');
    }).catch(function (err) { say('Speichern fehlgeschlagen: ' + err.message); });
  }
  function flash(t) {
    var n = mk('p', 'sw-db-flash', t);
    n.setAttribute('role', 'status');
    root.querySelector('.sw-db-head').appendChild(n);
    setTimeout(function () { n.remove(); }, 2500);
  }

  toggle.addEventListener('click', function () { if (editing) save(); else setEditing(true); });
  bar.querySelector('.sw-db-done').addEventListener('click', save);
  bar.querySelector('.sw-db-reset').addEventListener('click', function () {
    if (!window.confirm('Deine Auswahl verwerfen und die Vorauswahl wiederherstellen?')) return;
    say('Wird zurückgesetzt …');
    fetch(root.dataset.rest, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': root.dataset.nonce },
      body: JSON.stringify({ reset: true })
    }).then(function (r) { if (!r.ok) throw new Error('Fehler ' + r.status); location.reload(); })
      .catch(function (err) { say('Zurücksetzen fehlgeschlagen: ' + err.message); });
  });
  document.addEventListener('keydown', function (e) { if (editing && e.key === 'Escape' && !document.querySelector('.is-dragging')) save(); });
  window.addEventListener('beforeunload', function (e) { if (editing && dirty) { e.preventDefault(); e.returnValue = ''; } });
})();
