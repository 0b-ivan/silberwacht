/*
 * Website-Seiten aus den Spieldaten (mu-plugin sw-portal.php): Auktionshaus-Suche und Gegenstands-Tooltips
 * auf Charakterseiten. Konfiguration kommt per wp_localize_script als SW_PORTAL.
 */
(function () {
  'use strict';
  var T = window.SwItemTip;
  var C = window.SW_PORTAL || {};
  if (!T) return;
  var esc = T.esc;

  // ---------------------------------------------------------------- Tooltips auf Charakterseiten (Klick klappt auf)
  document.querySelectorAll('[data-sw-items]').forEach(function (ul) {
    var items = [];
    try { items = JSON.parse(ul.getAttribute('data-sw-items')); } catch (e) { return; }
    ul.addEventListener('click', function (ev) {
      var li = ev.target.closest('[data-sw-item]');
      if (!li) return;
      var open = li.querySelector('.it-tip');
      if (open) { open.remove(); li.classList.remove('open'); return; }
      li.insertAdjacentHTML('beforeend', T.tip(items[Number(li.dataset.swItem)] || {}));
      li.classList.add('open');
    });
  });

  // ---------------------------------------------------------------- Talente: zwischen beiden Spezialisierungen wechseln
  document.querySelectorAll('.sw-spec-tabs').forEach(function (tabs) {
    tabs.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-sw-spec]');
      if (!b) return;
      tabs.querySelectorAll('[data-sw-spec]').forEach(function (x) { x.setAttribute('aria-selected', String(x === b)); });
      document.querySelectorAll('[data-sw-spec-panel]').forEach(function (p) { p.hidden = p.dataset.swSpecPanel !== b.dataset.swSpec; });
    });
  });

  // ---------------------------------------------------------------- 3D-Modell (ZAM-Modellbetrachter von Wowhead)
  // Erst nach Klick (oder gespeicherter Zustimmung). Betrachter und Wrath-Modelle liegen lokal auf dem Server
  // (werkzeuge/zam_lokal.py → daten/zam-lokal, Caddy /zam3d/) – keine Anfrage an fremde Seiten.
  var ZAM = '/zam3d/wrath/';
  var VIEWER = '/zam3d/viewer/viewer.min.js';
  var viewerLoading = null;
  function loadViewer() {
    if (window.ZamModelViewer) return Promise.resolve();
    if (viewerLoading) return viewerLoading;
    if (!window.$ && window.jQuery) window.$ = window.jQuery; // der Betrachter erwartet jQuery als $
    window.WH = window.WH || {};
    window.WH.debug = window.WH.debug || function () {};
    window.WH.defaultAnimation = window.WH.defaultAnimation || 'Stand';
    window.WH.WebP = window.WH.WebP || { getImageExtension: function () { return '.webp'; } };
    viewerLoading = new Promise(function (res, rej) {
      var sc = document.createElement('script');
      sc.src = VIEWER;
      sc.onload = function () { res(); };
      sc.onerror = function () { viewerLoading = null; rej(new Error('Modellbetrachter nicht erreichbar')); };
      document.head.appendChild(sc);
    });
    return viewerLoading;
  }

  // Ladeanzeige bleibt, bis keine Modelldatei mehr nachkommt (der Betrachter meldet „fertig“ nicht selbst)
  function warteAufModell(box, fertig) {
    var zuletzt = Date.now(), start = Date.now(), gesehen = 0, po = null;
    try {
      po = new PerformanceObserver(function (l) {
        l.getEntries().forEach(function (e) { if (e.name.indexOf('/zam3d/') !== -1) { zuletzt = Date.now(); gesehen++; } });
      });
      po.observe({ type: 'resource', buffered: false });
    } catch (e) { /* alte Browser: nur Zeitgrenze */ }
    var t = setInterval(function () {
      var still = Date.now() - zuletzt;
      if ((gesehen > 3 && still > 700) || Date.now() - start > 25000) {
        clearInterval(t); if (po) po.disconnect(); fertig();
      }
    }, 200);
  }

  function showModel(sec) {
    var m = JSON.parse(sec.getAttribute('data-sw-model'));
    var box = sec.querySelector('.sw-model-box');
    box.innerHTML = '';
    var lade = document.createElement('div');
    lade.className = 'sw-model-lade';
    lade.innerHTML = '<span class="sw-model-rad" aria-hidden="true"></span><span>Lade 3D-Modell …</span>';
    lade.setAttribute('role', 'status');
    var chrModel = (m.race - 1) * 2 + m.gender + 1; // ZAM: 1 = Mensch männlich, 2 = Mensch weiblich, …
    box.appendChild(lade);
    loadViewer().then(function () {
      return fetch(ZAM + 'meta/charactercustomization/' + chrModel + '.json').then(function (r) {
        if (!r.ok) throw new Error('Anpassungsdaten fehlen (HTTP ' + r.status + ')');
        return r.json();
      });
    }).then(function (cust) {
      box.classList.add('loaded');
      var ziel = document.createElement('div');
      ziel.className = 'sw-model-buehne';
      box.insertBefore(ziel, lade);
      new window.ZamModelViewer({
        type: 2, contentPath: ZAM, container: window.jQuery(ziel), aspect: box.clientWidth / box.clientHeight, hd: true,
        items: m.items,
        charCustomization: { options: window.swCustomizationOptions(cust.data || cust, m), sheathMain: -1, sheathOff: -1 },
        models: { id: chrModel, type: 16 },
      });
      warteAufModell(box, function () { lade.classList.add('weg'); setTimeout(function () { lade.remove(); }, 400); });
    }).catch(function (e) {
      box.innerHTML = '<p class="sw-notice">3D-Ansicht nicht verfügbar: ' + esc(e.message) + '</p>';
    });
  }

  document.querySelectorAll('[data-sw-model]').forEach(function (sec) {
    var auto = false;
    try { auto = localStorage.getItem('sw-3d') === '1'; } catch (e) { /* egal */ }
    if (auto) { showModel(sec); return; }
    sec.addEventListener('click', function (ev) {
      if (!ev.target.closest('[data-sw-model-load]')) return;
      var rem = sec.querySelector('[data-sw-model-remember]');
      if (rem && rem.checked) { try { localStorage.setItem('sw-3d', '1'); } catch (e) { /* egal */ } }
      showModel(sec);
    });
  });

  // ---------------------------------------------------------------- Auktionshaus
  var form = document.querySelector('[data-sw-ah]');
  var out = document.querySelector('[data-sw-ah-result]');
  if (!form || !out || !C.ah) return;
  var HOUSE = { 2: 'Allianz', 6: 'Horde', 7: 'Neutral' };
  var page = 1, last = [];

  function money(c) {
    var g = Math.floor(c / 10000), s = Math.floor(c % 10000 / 100), k = c % 100;
    return (g ? '<span class="coin g">' + T.num(g) + '</span> ' : '') + (g || s ? '<span class="coin s">' + s + '</span> ' : '') +
      '<span class="coin k">' + k + '</span>';
  }
  function left(sec) {
    if (sec <= 0) return 'abgelaufen';
    var h = Math.floor(sec / 3600), m = Math.floor(sec % 3600 / 60);
    return h >= 24 ? Math.floor(h / 24) + ' T ' + (h % 24) + ' Std' : h ? h + ' Std ' + m + ' min' : m + ' min';
  }

  function load() {
    var p = new URLSearchParams(new FormData(form));
    p.set('seite', page);
    out.setAttribute('aria-busy', 'true');
    fetch(C.ah + (C.ah.indexOf('?') === -1 ? '?' : '&') + p.toString(), {
      credentials: 'same-origin', headers: C.nonce ? { 'X-WP-Nonce': C.nonce } : {},
    }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    }).then(render).catch(function (e) {
      out.innerHTML = '<p class="sw-notice">Das Auktionshaus ist gerade nicht erreichbar (' + esc(e.message) + ').</p>';
    }).then(function () { out.removeAttribute('aria-busy'); });
  }

  function render(j) {
    last = j.items || [];
    if (!last.length) { out.innerHTML = '<p class="sw-muted">Keine Auktionen gefunden.</p>'; return; }
    var ware = form.elements.ware && form.elements.ware.value;
    var h = (ware && C.boerse ? '<p><a href="' + esc(C.boerse + ware + '/') + '">← Kurs und Preisverlauf von ' + esc(last[0].name) +
      ' an der Börse</a></p>' : '') +
      '<p class="sw-muted">' + T.num(j.total) + ' Auktionen · Seite ' + j.page + ' von ' + j.pages + ' · Gegenstand antippen zeigt die Werte</p>' +
      '<div class="sw-table-wrap"><table class="sw-table sw-ah"><thead><tr><th>Gegenstand</th><th>Stufe</th><th>Restzeit</th>' +
      '<th>Gebot</th><th>Sofortkauf</th><th title="Was der Händler für die Ware zahlt">Händler</th><th>Haus</th></tr></thead><tbody>';
    last.forEach(function (a, i) {
      h += '<tr data-ah="' + i + '"><td><span class="ah-name" style="color:' + (T.QUALITY[a.quality] || '#fff') + '">' + esc(a.name) +
        '</span>' + (a.count > 1 ? ' <span class="sw-muted">×' + a.count + '</span>' : '') + '</td><td>' + (a.req || '–') + '</td><td>' +
        left(a.left) + '</td><td>' + money(a.bid) + '</td><td>' + (a.buyout ? money(a.buyout) +
        (a.count > 1 ? '<br><span class="sw-muted">' + money(Math.round(a.buyout / a.count)) + ' / Stück</span>' : '') : '–') +
        '</td><td class="ah-sell">' + (a.sell ? money(a.sell * a.count) + (a.count > 1 ? '<br><span class="sw-muted">' + money(a.sell) +
        ' / Stück</span>' : '') : '<span class="sw-muted">–</span>') + '</td><td>' + (HOUSE[a.house] || '') + '</td></tr>';
    });
    h += '</tbody></table></div><nav class="sw-pager">' +
      (j.page > 1 ? '<button type="button" data-ah-page="' + (j.page - 1) + '">← Zurück</button>' : '') +
      (j.page < j.pages ? '<button type="button" data-ah-page="' + (j.page + 1) + '">Weiter →</button>' : '') + '</nav>';
    out.innerHTML = h;
  }

  form.addEventListener('submit', function (ev) { ev.preventDefault(); page = 1; load(); });
  form.addEventListener('change', function (ev) { if (ev.target.tagName === 'SELECT') { page = 1; load(); } });
  out.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-ah-page]');
    if (b) { page = Number(b.dataset.ahPage); load(); out.scrollIntoView({ behavior: 'smooth', block: 'start' }); return; }
    var tr = ev.target.closest('tr[data-ah]');
    if (!tr) return;
    var next = tr.nextElementSibling;
    if (next && next.classList.contains('ah-tip')) { next.remove(); return; }
    var a = last[Number(tr.dataset.ah)];
    tr.insertAdjacentHTML('afterend', '<tr class="ah-tip"><td colspan="7">' + T.tip(a) +
      // Link zur Wissensdatenbank steht im Tooltip (a.wdb, nur wenn es die Seite gibt)
      (C.boerse ? '<p><a href="' + esc(C.boerse + a.entry + '/') + '">Kurs und Preisverlauf an der Börse →</a></p>' : '') +
      // Gildenmodus (features/gildenverwaltung.php → gildenverwaltung-ah.js): „Für die Gilde kaufen lassen“
      (window.SwGildeAh ? window.SwGildeAh.tipExtra(a) : '') + '</td></tr>');
  });
  // Wer den Suchtext ändert, sucht wieder frei (statt nur nach der Ware von der Börse)
  if (form.elements.q && form.elements.ware) {
    form.elements.q.addEventListener('input', function () { form.elements.ware.value = ''; });
  }
  // Vorbelegung aus dem Link (z. B. Anzeigen im Azeroth-Kurier: /auktionshaus/?q=Sonnengras)
  (function () {
    var u = new URLSearchParams(location.search);
    ["ware", "q", "haus", "kategorie", "qualitaet", "min", "max", "sort"].forEach(function (k) {
      var el = form.elements[k];
      if (el && u.has(k)) el.value = u.get(k);
    });
  })();
  load();
})();
