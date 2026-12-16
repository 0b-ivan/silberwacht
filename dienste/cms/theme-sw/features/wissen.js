/* Funktion „wissen“: Suche ohne Neuladen und Kopier-Knöpfe auf /wissen/; im wp-admin Formathilfe, Vorschau und Reihenfolge.
 * fold(), words(), format() und find() sind Gegenstücke zu sw_wdb_fold/_words/_format/_find in features/wissen.php. */
(function () {
  'use strict';
  var d = document;

  function fold(s) {
    return String(s || '').toLowerCase().replace(/ß/g, 'ss').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').trim();
  }
  function words(q, folded) {
    var seen = {}, out = [];
    (folded ? fold(q) : String(q || '').toLowerCase()).split(/[\s,;:!?"„“()\/]+/).forEach(function (w) {
      if (w && !seen[w] && out.length < 8) { seen[w] = 1; out.push(w); }
    });
    return out;
  }
  function esc(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  }
  function inline(s) { return esc(s).replace(/`([^`]+)`/g, '<code class="sw-wdb-cmd">$1</code>'); }
  function format(text) {
    var h = '', list = false, para = false;
    String(text || '').replace(/\r\n?/g, '\n').split('\n').forEach(function (line) {
      line = line.trim();
      if (!line || line.slice(0, 2) === '# ') {
        if (para) h += '</p>';
        if (list) h += '</ul>';
        para = list = false;
        if (line) h += '<h3>' + inline(line.slice(2)) + '</h3>';
        return;
      }
      if (line.slice(0, 2) === '- ') {
        if (para) h += '</p>';
        para = false;
        if (!list) h += '<ul>';
        list = true;
        h += '<li>' + inline(line.slice(2)) + '</li>';
        return;
      }
      if (list) h += '</ul>';
      list = false;
      h += (para ? '<br>' : '<p>') + inline(line);
      para = true;
    });
    if (para) h += '</p>';
    if (list) h += '</ul>';
    return h;
  }
  /* Wie das Client-Addon (Formatieren in Wissensdatenbank.lua): Zeilen bleiben Zeilen, Gold-Überschriften, • für Aufzählungen. */
  function formatGame(text) {
    return String(text || '').replace(/\r\n?/g, '\n').trim().split('\n').map(function (line) {
      line = line.replace(/^\s+/, '');
      var h;
      if (line.slice(0, 2) === '# ') h = '<span class="wdb-gold">' + esc(line.slice(2)) + '</span>';
      else if (line.slice(0, 2) === '- ') h = '   • ' + esc(line.slice(2));
      else h = esc(line);
      return h.replace(/`([^`]+)`/g, '<span class="wdb-blue">$1</span>');
    }).join('\n');
  }

  // ---------------------------------------------------------------- Kopier-Knöpfe
  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
    return new Promise(function (ok, fail) {
      var t = d.createElement('textarea');
      t.value = text;
      t.setAttribute('readonly', '');
      t.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
      d.body.appendChild(t);
      t.select();
      var done = false;
      try { done = d.execCommand('copy'); } catch (e) { /* nichts */ }
      d.body.removeChild(t);
      if (done) ok(); else fail();
    });
  }
  var ICON = '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><rect x="5" y="5" width="9" height="9" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/>'
    + '<path d="M11 5V3.5A1.5 1.5 0 0 0 9.5 2h-6A1.5 1.5 0 0 0 2 3.5v6A1.5 1.5 0 0 0 3.5 11H5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
  function addCopy(root) {
    Array.prototype.forEach.call(root.querySelectorAll('code.sw-wdb-cmd'), function (code) {
      var next = code.nextElementSibling;
      if (next && next.classList.contains('sw-wdb-copy')) return;
      var b = d.createElement('button');
      b.type = 'button';
      b.className = 'sw-wdb-copy';
      b.title = 'Kopieren';
      b.setAttribute('aria-label', '„' + code.textContent + '“ kopieren');
      b.innerHTML = ICON;
      b.addEventListener('click', function () {
        var reset = function () { b.classList.remove('is-ok'); b.removeAttribute('data-tip'); };
        copyText(code.textContent).then(function () {
          b.classList.add('is-ok');
          b.setAttribute('data-tip', 'Kopiert');
          setTimeout(reset, 1600);
        }, function () {
          var r = d.createRange();
          r.selectNodeContents(code);
          var sel = window.getSelection();
          sel.removeAllRanges();
          sel.addRange(r);
          b.setAttribute('data-tip', 'Markiert – Strg+C');
          setTimeout(reset, 2200);
        });
      });
      code.insertAdjacentElement('afterend', b);
    });
  }
  Array.prototype.forEach.call(d.querySelectorAll('.sw-wdb .sw-wdb-body'), addCopy);

  // ---------------------------------------------------------------- Nutzung zählen („Oft gefragt“ entsteht daraus)
  // Ohne Cookie: je Browser-Sitzung zählt ein Artikel einmal (sessionStorage), Suchen erst nach einer Tipp-Pause.
  var wrap = d.querySelector('.sw-wdb[data-wdb-zaehlen]');
  var melden = function (feld, wert) {
    if (!wrap) return;
    var fd = new FormData();
    fd.append(feld, wert);
    if (wrap.getAttribute('data-wdb-n')) fd.append('_wpnonce', wrap.getAttribute('data-wdb-n'));
    var url = wrap.getAttribute('data-wdb-zaehlen');
    try {
      if (navigator.sendBeacon && navigator.sendBeacon(url, fd)) return;
      fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true }).catch(function () {});
    } catch (e) { /* Zählen ist nicht wichtig genug für Fehler */ }
  };
  var schonGesehen = function (schluessel) {
    try {
      var l = JSON.parse(sessionStorage.getItem('swWdbGesehen') || '[]');
      if (l.indexOf(schluessel) !== -1) return true;
      l.push(schluessel);
      sessionStorage.setItem('swWdbGesehen', JSON.stringify(l.slice(-200)));
    } catch (e) { /* privater Modus: dann eben einmal je Seitenaufruf */ }
    return false;
  };
  var art = d.querySelector('.sw-wdb-art[data-wdb-slug]');
  if (art && !schonGesehen('a:' + art.getAttribute('data-wdb-slug'))) melden('a', art.getAttribute('data-wdb-slug'));

  // ---------------------------------------------------------------- Suche ohne Neuladen
  var idxEl = d.getElementById('sw-wdb-index');
  var form = d.querySelector('[data-wdb-search]');
  var out = d.querySelector('[data-wdb-results]');
  var browse = d.querySelector('[data-wdb-browse]');
  if (idxEl && form && out && browse) {
    var I = {};
    try { I = JSON.parse(idxEl.textContent); } catch (e) { I = {}; }
    var MIN = I.min || 2;
    var arts = (I.a || []).map(function (a, i) {
      return { nr: i, slug: a[0], t: a[1], p: a[2], oft: !!a[3], neu: !!a[4], x: a[6], ft: fold(a[1]), fw: fold(a[5]), fx: fold(a[6]) };
    });
    var input = form.querySelector('input[name="s"]');
    var count = function (hay, w) { var n = 0, p = hay.indexOf(w); while (p !== -1) { n++; p = hay.indexOf(w, p + w.length); } return n; };
    var cut = function (s, n) {
      if (s.length <= n) return s;
      var c = s.slice(0, n - 1), sp = c.lastIndexOf(' ');
      if (sp > n * 0.6) c = c.slice(0, sp);
      return c.replace(/[ ,;:\-–]+$/, '') + ' …';
    };
    var snippet = function (x, raw) {
      var lx = x.toLowerCase(), pos = -1;
      raw.forEach(function (w) { var p = lx.indexOf(w); if (p !== -1 && (pos === -1 || p < pos)) pos = p; });
      if (pos === -1 || pos < 50) return cut(x, 150);
      var start = pos - 40, sp = x.indexOf(' ', start);
      if (sp !== -1 && sp < pos) start = sp + 1;
      return '… ' + cut(x.slice(start), 150);
    };
    var mark = function (html, raw) {
      var ws = raw.filter(function (w) { return w.length >= MIN; }).sort(function (a, b) { return b.length - a.length; });
      if (!ws.length) return html;
      var re = new RegExp('(' + ws.map(function (w) { return esc(w).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }).join('|') + ')', 'gi');
      return html.replace(re, '<mark>$1</mark>');
    };
    var find = function (q) {
      var ws = words(q, true), hits = [];
      if (!ws.length) return hits;
      arts.forEach(function (a) {
        var score = 0;
        for (var i = 0; i < ws.length; i++) {
          var w = ws[i], s = 0, p = a.ft.indexOf(w), c;
          if (p !== -1) s += (p === 0 || a.ft.charAt(p - 1) === ' ') ? 12 : 8;
          if (a.fw.indexOf(w) !== -1) s += 5;
          c = count(a.fx, w);
          if (c) s += 1 + Math.min(c, 3);
          if (!s) return;
          score += s;
        }
        if (a.oft) score++;
        hits.push({ a: a, s: score });
      });
      hits.sort(function (x, y) { return y.s - x.s || x.a.nr - y.a.nr; });
      return hits;
    };
    var icon = function (src, cls, alt) {
      return '<img class="' + cls + '" src="' + esc(src) + '" alt="' + esc(alt || '') + '" width="36" height="36" decoding="async">';
    };
    var none = function (q) {
      return '<p class="sw-wdb-none">Nichts gefunden zu „' + esc(q) + '“. Versuch es mit einem anderen Wort – oder frag im Spiel über „Einen GM sprechen“ nach.</p>';
    };
    var render = function (q) {
      var hits = find(q), raw = words(q, false);
      if (!hits.length) return I.db && q.length >= 3 ? '' : none(q);
      var h = '<p class="sw-wdb-count">' + hits.length + ' Artikel zu „' + esc(q) + '“</p><ol class="sw-wdb-hits">';
      hits.forEach(function (hit) {
        var a = hit.a;
        h += '<li><a href="' + esc(I.base + '?artikel=' + encodeURIComponent(a.slug)) + '"><span class="sw-wdb-hit-t">'
          + (a.oft ? icon(I.ico.oft, 'sw-wdb-ico-xs sw-wdb-flame', 'Oft gefragt') : '') + mark(esc(a.t), raw) + '</span>'
          + (a.neu ? '<span class="sw-wdb-badge is-neu" title="Kürzlich aktualisiert">' + icon(I.ico.neu, 'sw-wdb-ico-xs', '') + 'Aktualisiert</span>' : '')
          + '<span class="sw-wdb-hit-p">' + esc(a.p) + '</span><span class="sw-wdb-hit-s">' + mark(esc(snippet(a.x, raw)), raw) + '</span></a></li>';
      });
      return h + '</ol>';
    };
    var setUrl = function (q) {
      try {
        var u = new URL(location.href);
        if (q) u.searchParams.set('s', q); else u.searchParams.delete('s');
        history.replaceState(null, '', u.toString());
      } catch (e) { /* alte Browser: Adresse bleibt */ }
    };
    // Quests und Gegenstände kommen vom Server (sw/v1/wissen/suche), die Artikel stehen sofort da
    var dbReq = 0;
    var loadDb = function (q, hadArticles) {
      var my = ++dbReq;
      if (!I.db || q.length < 3) return;
      var box = d.createElement('div');
      box.className = 'sw-wdb-dbbox';
      box.innerHTML = '<p class="sw-wdb-count sw-wdb-count-db">Suche in Quests und Gegenständen …</p>';
      out.appendChild(box);
      var fail = function () {
        if (my !== dbReq) return;
        if (box.parentNode) box.parentNode.removeChild(box);
        if (!hadArticles) out.innerHTML = none(q);
      };
      fetch(I.db + (I.db.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(q), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) {
          if (my !== dbReq) return;
          if (j && j.html) box.innerHTML = j.html; else fail();
        }, fail);
    };
    var last = null, timer = 0, zaehlTimer = 0, offen = '';
    var sucheMelden = function () {
      clearTimeout(zaehlTimer);
      var q = offen;
      offen = '';
      if (q.length >= 3 && !schonGesehen('s:' + fold(q))) melden('q', q);
    };
    var run = function () {
      var q = input.value.replace(/\s+/g, ' ').trim().slice(0, 60);
      if (q === last) return;
      last = q;
      if (q.length < MIN) {
        dbReq++;
        offen = '';
        clearTimeout(zaehlTimer);
        out.hidden = true;
        out.innerHTML = '';
        browse.hidden = false;
        setUrl('');
        return;
      }
      out.innerHTML = render(q);
      loadDb(q, find(q).length > 0);
      offen = q;   // erst zählen, wenn eine Weile nicht weitergetippt wird (oder ein Treffer angeklickt wird)
      clearTimeout(zaehlTimer);
      zaehlTimer = setTimeout(sucheMelden, 1500);
      out.hidden = false;
      browse.hidden = true;
      setUrl(q);
    };
    input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 120); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && input.value) { input.value = ''; clearTimeout(timer); run(); }
    });
    form.addEventListener('submit', function (e) { e.preventDefault(); clearTimeout(timer); last = null; run(); sucheMelden(); });
    window.addEventListener('pagehide', function () { if (offen) sucheMelden(); });
    Array.prototype.forEach.call(d.querySelectorAll('[data-wdb-tipp]'), function (a) {
      a.addEventListener('click', function (e) { e.preventDefault(); input.value = a.textContent; clearTimeout(timer); run(); input.focus(); });
    });
    if (input.value.trim()) run();
  }

  // ---------------------------------------------------------------- wp-admin: Text, Formathilfe, Vorschau
  var ta = d.querySelector('[data-wdb-text]');
  var pv = d.querySelector('[data-wdb-preview]');
  if (ta && pv) {
    var mode = 'web', dirty = false;
    var update = function () {
      pv.classList.toggle('is-spiel', mode === 'spiel');
      pv.innerHTML = mode === 'web' ? format(ta.value) : formatGame(ta.value);
      if (mode === 'web') addCopy(pv);
    };
    ta.addEventListener('input', function () { dirty = true; update(); });
    Array.prototype.forEach.call(d.querySelectorAll('[data-wdb-mode]'), function (b) {
      b.addEventListener('click', function () {
        mode = b.getAttribute('data-wdb-mode');
        Array.prototype.forEach.call(d.querySelectorAll('[data-wdb-mode]'), function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        update();
      });
    });
    Array.prototype.forEach.call(d.querySelectorAll('[data-wdb-tool]'), function (b) {
      b.addEventListener('click', function () {
        var kind = b.getAttribute('data-wdb-tool'), v = ta.value, s = ta.selectionStart, e = ta.selectionEnd;
        if (kind === 'cmd') {
          var sel = v.slice(s, e) || 'Befehl';
          ta.setRangeText('`' + sel + '`', s, e, 'end');
          if (s === e) ta.setSelectionRange(s + 1, s + 1 + sel.length);
        } else {
          var prefix = kind === 'h' ? '# ' : '- ';
          var ls = v.lastIndexOf('\n', s - 1) + 1, le = v.indexOf('\n', e > s && v.charAt(e - 1) === '\n' ? e - 1 : e);
          if (le === -1) le = v.length;
          var block = v.slice(ls, le).split('\n').map(function (l) {
            return l.indexOf(prefix) === 0 ? l.slice(2) : prefix + l.replace(/^(# |- )/, '');
          }).join('\n');
          ta.setRangeText(block, ls, le, 'select');
        }
        ta.focus();
        dirty = true;
        update();
      });
    });
    var f = ta.form;
    if (f) {
      f.addEventListener('input', function () { dirty = true; });
      f.addEventListener('submit', function () { dirty = false; });
    }
    window.addEventListener('beforeunload', function (e) {
      if (dirty) { e.preventDefault(); e.returnValue = ''; }
    });
  }

  // ---------------------------------------------------------------- wp-admin: Reihenfolge
  var tbl = d.querySelector('[data-wdb-order]');
  if (tbl && tbl.tBodies[0]) {
    var body = tbl.tBodies[0], flag = d.querySelector('[data-wdb-dirty]'), changed = false;
    var renumber = function () {
      Array.prototype.forEach.call(body.rows, function (r, i) { r.querySelector('input[type=number]').value = i + 1; });
      if (flag) flag.hidden = false;
      changed = true;
    };
    body.addEventListener('click', function (e) {
      var b = e.target.closest('[data-wdb-up],[data-wdb-down]');
      if (!b) return;
      var row = b.closest('tr');
      if (b.hasAttribute('data-wdb-up') && row.previousElementSibling) body.insertBefore(row, row.previousElementSibling);
      else if (b.hasAttribute('data-wdb-down') && row.nextElementSibling) body.insertBefore(row.nextElementSibling, row);
      else return;
      row.classList.add('is-moved');
      renumber();
      b.focus();
    });
    body.addEventListener('change', function () { if (flag) flag.hidden = false; changed = true; });
    var of = tbl.closest('form');
    if (of) of.addEventListener('submit', function () { changed = false; });
    window.addEventListener('beforeunload', function (e) {
      if (changed) { e.preventDefault(); e.returnValue = ''; }
    });
  }

  // ---------------------------------------------------------------- wp-admin: Symbol-Vorschau der Kategorien
  Array.prototype.forEach.call(d.querySelectorAll('[data-wdb-sym]'), function (inp) {
    var img = inp.parentNode.querySelector('img');
    if (!img) return;
    inp.addEventListener('input', function () {
      var v = inp.value.trim().toLowerCase() || inp.placeholder;
      if (/^[a-z0-9_]{2,80}$/.test(v)) img.src = img.getAttribute('data-base') + v + '.jpg';
    });
  });

  // Gebietsauswahl im Atlas: Wechsel springt sofort zum Gebiet
  d.querySelectorAll('[data-wdb-gebietswahl]').forEach(function (sel) {
    sel.addEventListener('change', function () { if (sel.form) sel.form.submit(); });
  });

  // Karten (Gegner-, Quest-, Gegenstands-, Gebietsseiten): Reiter je Gebiet, Ebenen ein-/ausblenden
  d.querySelectorAll('[data-wdb-atlas]').forEach(function (box) {
    box.addEventListener('click', function (ev) {
      var b = ev.target.closest('[role="tab"][data-zone]');
      if (!b) return;
      box.querySelectorAll('[role="tab"]').forEach(function (t) { t.setAttribute('aria-selected', t === b ? 'true' : 'false'); });
      box.querySelectorAll('.sw-wdb-atlas-zone-karte').forEach(function (z) { z.hidden = z.getAttribute('data-zone') !== b.getAttribute('data-zone'); });
    });
    box.addEventListener('change', function (ev) {
      var c = ev.target.closest('input[data-ebene]');
      if (!c) return;
      box.querySelectorAll('.sw-wdb-pin[data-ebene="' + c.getAttribute('data-ebene') + '"]').forEach(function (p) { p.hidden = !c.checked; });
    });
  });

  // ---------------------------------------------------------------- Karten zoomen und verschieben
  // Jede .sw-wdb-atlas-karte bekommt eine Bühne (Bild + Punkte), die per transform skaliert/verschoben wird.
  // Mausrad zoomt, sobald die Karte aktiv ist (Klick hinein, Vollbild) oder mit Strg/⌘ bzw. Trackpad-Pinch;
  // Ziehen verschiebt, Doppelklick zoomt hinein (Umschalt: hinaus), zwei Finger zoomen auf dem Handy.
  // Punkte behalten ihre Größe. Hat das Bild data-hd, wird ab 160 % die hochauflösende Fassung nachgeladen.
  var ZMAX = 8, ZSTEP = 1.6;
  var ICO = {
    plus: '<path d="M12 5v14M5 12h14"/>',
    minus: '<path d="M5 12h14"/>',
    reset: '<path d="M4 12a8 8 0 1 0 2.4-5.7"/><path d="M4 4v4.5h4.5"/>',
    voll: '<path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/>',
    klein: '<path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/>'
  };
  function svg(n) {
    return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICO[n] + '</svg>';
  }
  function fsEl() { return d.fullscreenElement || d.webkitFullscreenElement || null; }

  function zoomKarte(box) {
    if (box.querySelector('.sw-wdb-zoom-buehne')) return;
    var img = box.querySelector('img');
    if (!img) return;
    img.draggable = false;
    img.loading = 'eager';
    var stage = d.createElement('div');
    stage.className = 'sw-wdb-zoom-buehne';
    while (box.firstChild) stage.appendChild(box.firstChild);
    box.appendChild(stage);
    box.classList.add('is-zoombar');
    box.tabIndex = 0;
    box.setAttribute('role', 'group');
    box.setAttribute('aria-label', (img.alt || 'Karte') + ' – zoomen mit Plus/Minus, verschieben mit den Pfeiltasten');

    var ui = d.createElement('div');
    ui.className = 'sw-wdb-zoom-ui';
    ui.innerHTML = '<button type="button" data-z="plus" title="Hineinzoomen (+)">' + svg('plus') + '</button>'
      + '<button type="button" data-z="minus" title="Herauszoomen (−)">' + svg('minus') + '</button>'
      + '<button type="button" data-z="reset" title="Ganze Karte (0)">' + svg('reset') + '</button>'
      + '<button type="button" data-z="voll" title="Vollbild (F)">' + svg('voll') + '</button>';
    box.appendChild(ui);
    var stufe = d.createElement('span');
    stufe.className = 'sw-wdb-zoom-stufe';
    stufe.setAttribute('aria-live', 'polite');
    box.appendChild(stufe);
    var tipp = d.createElement('p');
    tipp.className = 'sw-wdb-zoom-tipp';
    tipp.textContent = 'Zum Zoomen in die Karte klicken – oder Strg/⌘ + Mausrad';
    box.appendChild(tipp);

    var s = 1, X = 0, Y = 0, bw = 0, bh = 0, W = 0, H = 0, hdGeladen = false, tippT = 0, stufeT = 0, rafId = 0;

    function messen() {
      var r = box.getBoundingClientRect();
      if (!r.width) return false;
      var ar = (img.naturalWidth && img.naturalHeight) ? img.naturalWidth / img.naturalHeight : 1002 / 668;
      if (r.width === bw && r.height === bh && W) return true;
      var fx = bw ? (X - (bw - W * s) / 2) / (W * s || 1) : 0, fy = bh ? (Y - (bh - H * s) / 2) / (H * s || 1) : 0;
      bw = r.width; bh = r.height;
      W = bw; H = W / ar;
      if (H > bh) { H = bh; W = H * ar; }
      stage.style.width = W + 'px';
      stage.style.height = H + 'px';
      X = (bw - W * s) / 2 + fx * W * s;
      Y = (bh - H * s) / 2 + fy * H * s;
      return true;
    }
    function begrenzen() {
      var sw = W * s, sh = H * s;
      X = sw <= bw ? (bw - sw) / 2 : Math.min(0, Math.max(bw - sw, X));
      Y = sh <= bh ? (bh - sh) / 2 : Math.min(0, Math.max(bh - sh, Y));
    }
    function zeichnen() {
      rafId = 0;
      begrenzen();
      stage.style.transform = 'translate(' + X + 'px,' + Y + 'px) scale(' + s + ')';
      stage.style.setProperty('--zs', String(Math.pow(s, -0.8)));
      box.classList.toggle('is-gezoomt', s > 1.001);
      ui.querySelector('[data-z="minus"]').disabled = s <= 1.001;
      ui.querySelector('[data-z="reset"]').disabled = s <= 1.001;
      ui.querySelector('[data-z="plus"]').disabled = s >= ZMAX - 0.001;
      var hd = img.getAttribute('data-hd');
      if (hd && !hdGeladen && s > 1.6) {
        hdGeladen = true;
        var pre = new Image();
        pre.onload = function () { img.src = hd; img.removeAttribute('srcset'); };
        pre.src = hd;
      }
    }
    function planen() { if (!rafId) rafId = requestAnimationFrame(zeichnen); }
    function zoomAuf(ns, cx, cy) {
      if (!messen()) return;
      ns = Math.min(ZMAX, Math.max(1, ns));
      if (cx == null) { cx = bw / 2; cy = bh / 2; }
      X = cx - (cx - X) * ns / s;
      Y = cy - (cy - Y) * ns / s;
      s = ns;
      planen();
      clearTimeout(stufeT);
      stufe.textContent = Math.round(s * 100) + ' %';
      stufe.classList.add('is-an');
      stufeT = setTimeout(function () { stufe.classList.remove('is-an'); }, 900);
    }
    function lokal(ev) {
      var r = box.getBoundingClientRect();
      return [ev.clientX - r.left, ev.clientY - r.top];
    }
    function aktiv(an) {
      box.classList.toggle('is-aktiv', an);
      if (an) { tipp.classList.remove('is-an'); }
    }

    // Mausrad / Trackpad
    box.addEventListener('wheel', function (ev) {
      var frei = box.classList.contains('is-aktiv') || istVoll() || ev.ctrlKey || ev.metaKey;
      if (!frei) {
        clearTimeout(tippT);
        tipp.classList.add('is-an');
        tippT = setTimeout(function () { tipp.classList.remove('is-an'); }, 1400);
        return;
      }
      ev.preventDefault();
      var dy = ev.deltaMode === 1 ? ev.deltaY * 16 : ev.deltaMode === 2 ? ev.deltaY * 400 : ev.deltaY;
      var p = lokal(ev);
      zoomAuf(s * Math.exp(-dy * (ev.ctrlKey ? 0.01 : 0.0022)), p[0], p[1]);
    }, { passive: false });

    // Ziehen und Zwei-Finger-Zoom
    var zeiger = {}, ziehen = null, gezogen = false;
    function zeigerListe() { return Object.keys(zeiger).map(function (k) { return zeiger[k]; }); }
    box.addEventListener('pointerdown', function (ev) {
      if (ev.target.closest('.sw-wdb-zoom-ui') || (ev.pointerType === 'mouse' && ev.button !== 0)) return;
      aktiv(true);
      if (!messen()) return;
      zeiger[ev.pointerId] = { x: ev.clientX, y: ev.clientY };
      gezogen = false;
      var z = zeigerListe();
      if (z.length === 1) ziehen = { x: ev.clientX, y: ev.clientY, X: X, Y: Y, id: ev.pointerId };
      else if (z.length === 2) {
        ziehen = null;
        var a = z[0], b = z[1], r = box.getBoundingClientRect();
        box._pinch = { dist: Math.hypot(a.x - b.x, a.y - b.y) || 1, s: s, cx: (a.x + b.x) / 2 - r.left, cy: (a.y + b.y) / 2 - r.top, X: X, Y: Y };
      }
    });
    box.addEventListener('pointermove', function (ev) {
      if (!zeiger[ev.pointerId]) return;
      zeiger[ev.pointerId] = { x: ev.clientX, y: ev.clientY };
      var z = zeigerListe();
      if (z.length >= 2 && box._pinch) {
        var a = z[0], b = z[1], r = box.getBoundingClientRect(), p = box._pinch;
        var ns = Math.min(ZMAX, Math.max(1, p.s * Math.hypot(a.x - b.x, a.y - b.y) / p.dist));
        var cx = (a.x + b.x) / 2 - r.left, cy = (a.y + b.y) / 2 - r.top;
        X = cx - (p.cx - p.X) * ns / p.s;
        Y = cy - (p.cy - p.Y) * ns / p.s;
        s = ns;
        gezogen = true;
        stage.classList.add('is-bewegt');
        planen();
        return;
      }
      if (!ziehen || ziehen.id !== ev.pointerId) return;
      var dx = ev.clientX - ziehen.x, dy = ev.clientY - ziehen.y;
      if (!gezogen && Math.abs(dx) + Math.abs(dy) < 5) return;
      if (!gezogen) {
        gezogen = true;
        try { box.setPointerCapture(ev.pointerId); } catch (e) { /* egal */ }
        box.classList.add('is-ziehen');
        stage.classList.add('is-bewegt');
      }
      X = ziehen.X + dx;
      Y = ziehen.Y + dy;
      planen();
    });
    function loslassen(ev) {
      if (!zeiger[ev.pointerId]) return;
      delete zeiger[ev.pointerId];
      var z = zeigerListe();
      box._pinch = null;
      if (z.length === 1) {
        var k = Object.keys(zeiger)[0];
        ziehen = { x: z[0].x, y: z[0].y, X: X, Y: Y, id: +k };
      } else if (!z.length) {
        ziehen = null;
        box.classList.remove('is-ziehen');
        stage.classList.remove('is-bewegt');
      }
    }
    box.addEventListener('pointerup', loslassen);
    box.addEventListener('pointercancel', loslassen);
    // Nach dem Ziehen keinen Punkt-Link auslösen
    box.addEventListener('click', function (ev) {
      if (gezogen) { ev.preventDefault(); ev.stopPropagation(); gezogen = false; }
    }, true);
    box.addEventListener('dblclick', function (ev) {
      if (ev.target.closest('.sw-wdb-zoom-ui, a')) return;
      ev.preventDefault();
      var p = lokal(ev);
      zoomAuf(ev.shiftKey ? s / 2 : s * 2, p[0], p[1]);
    });
    // Knöpfe
    ui.addEventListener('click', function (ev) {
      var b = ev.target.closest('button[data-z]');
      if (!b) return;
      var z = b.getAttribute('data-z');
      aktiv(true);
      if (z === 'plus') zoomAuf(s * ZSTEP);
      else if (z === 'minus') zoomAuf(s / ZSTEP);
      else if (z === 'reset') zoomAuf(1);
      else if (z === 'voll') vollbild();
    });
    // Echtes Vollbild; geht das nicht (iPhone, verweigert), füllt die Karte das Browserfenster
    function istVoll() { return fsEl() === box || box.classList.contains('is-fenster'); }
    function fenster(an) {
      box.classList.toggle('is-fenster', an);
      d.documentElement.classList.toggle('sw-wdb-zoom-fenster', an);
      fsWechsel();
    }
    function vollbild() {
      if (fsEl() === box) { (d.exitFullscreen || d.webkitExitFullscreen).call(d); return; }
      if (box.classList.contains('is-fenster')) { fenster(false); return; }
      var req = box.requestFullscreen || box.webkitRequestFullscreen, p = null;
      try { p = req ? req.call(box) : null; } catch (e) { req = null; }
      if (p && p.catch) p.catch(function () { fenster(true); });
      else if (!req) fenster(true);
    }
    function fsWechsel() {
      var an = istVoll(), b = ui.querySelector('[data-z="voll"]');
      box.classList.toggle('is-vollbild', an);
      if (b) { b.innerHTML = svg(an ? 'klein' : 'voll'); b.title = an ? 'Vollbild verlassen (F)' : 'Vollbild (F)'; }
      requestAnimationFrame(function () { messen(); planen(); });
    }
    d.addEventListener('fullscreenchange', fsWechsel);
    d.addEventListener('webkitfullscreenchange', fsWechsel);
    // Tastatur, wenn die Karte den Fokus hat
    box.addEventListener('keydown', function (ev) {
      if (ev.target !== box && !ev.target.closest('.sw-wdb-zoom-ui')) return;
      var k = ev.key, step = 60;
      if (k === '+' || k === '=') zoomAuf(s * ZSTEP);
      else if (k === '-' || k === '_') zoomAuf(s / ZSTEP);
      else if (k === '0') zoomAuf(1);
      else if (k === 'f' || k === 'F') vollbild();
      else if (k === 'ArrowLeft' && s > 1) { X += step; planen(); }
      else if (k === 'ArrowRight' && s > 1) { X -= step; planen(); }
      else if (k === 'ArrowUp' && s > 1) { Y += step; planen(); }
      else if (k === 'ArrowDown' && s > 1) { Y -= step; planen(); }
      else if (k === 'Escape' && istVoll()) vollbild();
      else if (k === 'Escape' && fsEl() !== box) { aktiv(false); return; }
      else return;
      ev.preventDefault();
    });
    // Klick außerhalb: Mausrad scrollt wieder die Seite
    d.addEventListener('pointerdown', function (ev) { if (!box.contains(ev.target)) aktiv(false); });
    // Größe: beim Laden, bei Fensteränderung und wenn ein Reiter die Karte sichtbar macht
    if (window.ResizeObserver) new ResizeObserver(function () { if (messen()) planen(); }).observe(box);
    else window.addEventListener('resize', function () { if (messen()) planen(); });
    img.addEventListener('load', function () { if (!hdGeladen) { bw = 0; if (messen()) planen(); } });
    if (messen()) zeichnen();
  }
  d.querySelectorAll('.sw-wdb-atlas-karte').forEach(zoomKarte);
})();

/* Lange Nachschlage-Listen auf Almanach-Seiten (Quests, Bosse, Händler, Beute, Fundorte …): erst 5 Einträge, „Weitere anzeigen“
   blendet je 10 nach, bei sehr langen Listen zusätzlich „Alle“. Lesetext bleibt offen (Taktik, Ziele, Überblick …), Questreihen erst ab 15. */
(function () {
  'use strict';
  const ZEIGEN = 5, SCHRITT = 10, AB = 10;   // ab 10 Einträgen, damit mindestens 5 eingeklappt werden
  const LESEN = /Taktik|Ziele|Überblick|Hintergrund|Ablauf|Tipps|Belohnung|So geht/i;
  document.querySelectorAll('.sw-wdb-hilfe .sw-wdb-body ul').forEach(ul => {
    const li = [...ul.children].filter(e => e.tagName === 'LI');
    if (ul.closest('nav, .sw-ba-leiste, .ba-dialog, .sw-ba-galerie')) return;
    let v = ul.previousElementSibling;   // nächste Überschrift davor (bei Quests steht der Questtext zwischen „Ziele“ und der Liste)
    while (v && !/^H[2-4]$/.test(v.tagName)) v = v.previousElementSibling;
    const h = v ? v.textContent : '';
    if (LESEN.test(h)) return;
    const reihe = /Quests der Reihe/i.test(h);
    if (li.length < (reihe ? 15 : AB)) return;
    const start = reihe ? 10 : ZEIGEN;
    let offen = start;
    const leiste = document.createElement('p');
    leiste.className = 'sw-wdb-mehr-leiste';
    const knopf = document.createElement('button');
    knopf.type = 'button'; knopf.className = 'sw-wdb-mehr';
    const alle = document.createElement('button');
    alle.type = 'button'; alle.className = 'sw-wdb-mehr is-alle';
    leiste.append(knopf, alle);
    const zeichnen = () => {
      li.forEach((e, i) => { e.hidden = i >= offen; });
      const rest = li.length - offen;
      knopf.textContent = rest > 0 ? (rest > SCHRITT ? 'Weitere ' + SCHRITT + ' anzeigen (noch ' + rest + ')' : 'Die letzten ' + rest + ' anzeigen') : 'Weniger anzeigen';
      knopf.setAttribute('aria-expanded', rest > 0 ? 'false' : 'true');
      alle.textContent = 'Alle ' + li.length;
      alle.hidden = rest <= SCHRITT;
    };
    knopf.addEventListener('click', () => {
      if (offen >= li.length) { offen = start; zeichnen(); ul.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); return; }
      offen = Math.min(li.length, offen + SCHRITT);
      zeichnen();
    });
    alle.addEventListener('click', () => { offen = li.length; zeichnen(); });
    ul.after(leiste);
    zeichnen();
  });
})();
