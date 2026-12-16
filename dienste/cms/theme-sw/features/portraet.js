/*
 * Porträt des Bots des Tages aus dem 3D-Modellbetrachter (features/portraet.php).
 *
 * Gibt es heute noch kein Bild, bietet die Startseite (und /steckbriefe/) einem geeigneten Besucher einen Auftrag an:
 * Der Browser holt sich per REST einen einmaligen Auftrag (Aussehen + Ausrüstung aus der Spiel-DB), zeichnet den Bot
 * unsichtbar mit dem ZAM-Betrachter (lokal unter /zam3d/, keine fremden Server), schneidet ein Brustbild mit
 * durchsichtigem Hintergrund aus und schickt es zurück. Den Gemälde-Filter legt der Server darüber (PHP/GD).
 * Nur ein Besucher gleichzeitig, nur Rechner mit Maus und breitem Fenster (kein Handy, kein Datensparmodus).
 * Fehlschläge sind still – dann versucht es der nächste Besucher.
 *
 * window.SwPortraet.render(modell) → Promise<dataURL> (zum Testen, z. B. per CDP).
 */
(function () {
  'use strict';
  var C = window.SW_PORTRAET || null;
  var GROESSE = 800; // Kantenlänge des hochgeladenen Brustbilds

  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
  function loadScript(u) {
    return new Promise(function (res, rej) {
      var s = document.createElement('script');
      s.src = u; s.async = true;
      s.onload = function () { res(); };
      s.onerror = function () { rej(new Error('Skript fehlt: ' + u)); };
      document.head.appendChild(s);
    });
  }
  function cfg(k, d) { return (C && C[k]) || d; }

  function webglOk() {
    try {
      var c = document.createElement('canvas');
      return !!(c.getContext('webgl2') || c.getContext('webgl'));
    } catch (e) { return false; }
  }

  function geeignet() {
    if (C && C.immer) return webglOk();
    var con = navigator.connection || {};
    if (con.saveData) return false;
    if (/(^|-)2g$/.test(con.effectiveType || '')) return false;
    if (!window.matchMedia || !window.matchMedia('(pointer: fine)').matches) return false;
    if (window.innerWidth < 900) return false;
    return webglOk();
  }

  function ladeBetrachter() {
    var p = Promise.resolve();
    if (!window.jQuery) p = p.then(function () { return loadScript(cfg('jquery', '/wp-includes/js/jquery/jquery.min.js')); });
    return p.then(function () {
      if (!window.$) window.$ = window.jQuery; // der Betrachter erwartet jQuery als $
      window.WH = window.WH || {};
      window.WH.debug = window.WH.debug || function () {};
      window.WH.defaultAnimation = window.WH.defaultAnimation || 'Stand';
      window.WH.WebP = window.WH.WebP || { getImageExtension: function () { return '.webp'; } };
      return window.swCustomizationOptions ? null : loadScript(cfg('optionen', '/karte-app/charmodel-options.js'));
    }).then(function () {
      return window.ZamModelViewer ? null : loadScript(cfg('viewer', '/zam3d/viewer/viewer.min.js'));
    });
  }

  // Bild des Renderers mit Alphakanal (Option transparent) – der Betrachter macht dafür selbst ein Bildschirmfoto
  function foto(r) {
    return new Promise(function (res, rej) {
      var t = setTimeout(function () { rej(new Error('Kein Bild vom Betrachter')); }, 8000);
      r.screenshotCallback = function () { clearTimeout(t); res(r.screenshotDataURL); };
      r.makeDataURL = ['image/png'];
    });
  }
  function bild(url) {
    return new Promise(function (res, rej) {
      var i = new Image();
      i.onload = function () { res(i); };
      i.onerror = function () { rej(new Error('Bild nicht lesbar')); };
      i.src = url;
    });
  }
  function pixel(img, w, h) {
    var c = document.createElement('canvas');
    c.width = w || img.width; c.height = h || img.height;
    var g = c.getContext('2d', { willReadFrequently: true });
    g.drawImage(img, 0, 0, c.width, c.height);
    return { c: c, d: g.getImageData(0, 0, c.width, c.height).data };
  }
  // Lage der Figur: oberste/unterste Zeile mit Figur (einzelne Funken, Partikel oder Kanten zählen nicht), Deckung,
  // waagerechte Mitte des Kopfes
  function masse(p) {
    var w = p.c.width, h = p.c.height, d = p.d, cnt = new Array(h), voll = 0, x, y;
    for (y = 0; y < h; y++) {
      var c = 0;
      for (x = 0; x < w; x++) if (d[(y * w + x) * 4 + 3] > 128) c++;
      cnt[y] = c; voll += c;
    }
    var min = Math.max(3, Math.round(w * 0.004)), dicht = function (y) {
      for (var k = 0; k <= 12; k += 4) if (y + k >= h || cnt[y + k] < min) return false;
      return true;
    }, dichtUnten = function (y) {
      for (var k = 0; k <= 12; k += 4) if (y - k < 0 || cnt[y - k] < min) return false;
      return true;
    };
    var y0 = -1, y1 = -1;
    for (y = 0; y < h && y0 < 0; y++) if (dicht(y)) y0 = y;
    for (y = h - 1; y >= 0 && y1 < 0; y--) if (dichtUnten(y)) y1 = y;
    if (y0 < 0 || y1 <= y0) return { y0: -1, y1: -1, fh: 0, voll: voll, cx: w / 2 };
    var fh = y1 - y0, sx = 0, n = 0;
    for (y = y0; y <= y0 + Math.round(fh * 0.11); y++) for (x = 0; x < w; x++) if (d[(y * w + x) * 4 + 3] > 128) { sx += x; n++; }
    return { y0: y0, y1: y1, fh: fh, voll: voll, cx: n ? sx / n : w / 2 };
  }
  function aehnlich(a, b) {
    return a && b && Math.abs(a.fh - b.fh) <= Math.max(4, a.fh * 0.02) && Math.abs(a.voll - b.voll) <= a.voll * 0.04;
  }

  // Brustbild: Kopf oben, waagerecht auf den Kopf zentriert, Ausschnitt ≈ 64 % der Figurenhöhe
  function brustbild(p, m) {
    var w = p.c.width, h = p.c.height;
    if (m.y0 < 0 || m.fh < h * 0.3) throw new Error('Keine Figur im Bild');
    var s = Math.round(m.fh * 0.64), top = m.y0 - Math.round(s * 0.08), left = Math.round(m.cx - s / 2);
    var out = document.createElement('canvas');
    out.width = out.height = GROESSE;
    var g = out.getContext('2d');
    g.imageSmoothingEnabled = true; g.imageSmoothingQuality = 'high';
    // Quellrechteck darf über den Rand ragen (wird dort durchsichtig) – darum stückweise begrenzen
    var qx = Math.max(0, left), qy = Math.max(0, top), qx2 = Math.min(w, left + s), qy2 = Math.min(h, top + s), f = GROESSE / s;
    g.drawImage(p.c, qx, qy, qx2 - qx, qy2 - qy, (qx - left) * f, (qy - top) * f, (qx2 - qx) * f, (qy2 - qy) * f);
    return out.toDataURL('image/png');
  }

  function render(m) {
    var chr = (m.race - 1) * 2 + m.gender + 1; // ZAM: 1 = Mensch männlich, 2 = Mensch weiblich, …
    var zam = cfg('zam', '/zam3d/wrath/');
    var dpr = window.devicePixelRatio || 1;
    // Die Bühne muss im Bild liegen und gezeichnet werden: außerhalb des Fensters oder mit opacity 0 überspringt Chrome
    // das Zusammensetzen, und die Figur zerfällt (Knochen/Skinning falsch). Darum hinter der Seite (z-index −1) mit 1 % Deckkraft.
    var huelle = document.createElement('div');
    huelle.setAttribute('aria-hidden', 'true');
    huelle.style.cssText = 'position:fixed;left:0;top:0;width:' + Math.round(1050 / dpr) + 'px;height:' + Math.round(1400 / dpr)
      + 'px;opacity:0.01;z-index:-1;pointer-events:none;overflow:hidden';
    var box = document.createElement('div');
    box.style.cssText = 'position:absolute;inset:0';
    huelle.appendChild(box);
    var zuletzt = Date.now(), gesehen = 0, po = null;
    try {
      po = new PerformanceObserver(function (l) {
        l.getEntries().forEach(function (e) { if (e.name.indexOf('/zam3d/') !== -1) { zuletzt = Date.now(); gesehen++; } });
      });
      po.observe({ type: 'resource', buffered: false });
    } catch (e) { po = null; }
    return ladeBetrachter().then(function () {
      return fetch(zam + 'meta/charactercustomization/' + chr + '.json').then(function (r) {
        if (!r.ok) throw new Error('Anpassungsdaten fehlen (HTTP ' + r.status + ')');
        return r.json();
      });
    }).then(function (cust) {
      document.body.appendChild(huelle);
      var v = new window.ZamModelViewer({
        type: 2, contentPath: zam, container: window.jQuery(box), aspect: 0.75, hd: true, transparent: true,
        items: m.items || [],
        charCustomization: { options: window.swCustomizationOptions(cust.data || cust, m), sheathMain: -1, sheathOff: -1 },
        models: { id: chr, type: 16 },
      });
      var r = v.renderer, start = Date.now();
      return (async function () {
        // warten, bis keine Modelldatei mehr nachkommt (der Betrachter meldet „fertig“ nicht selbst)
        while (Date.now() - start < 40000 && !(gesehen > 3 && Date.now() - zuletzt > 1500)) await sleep(250);
        if (gesehen <= 3 && po) throw new Error('Modell lädt nicht');
        r.azimuth = 1.5 * Math.PI + 0.42; // Dreiviertelansicht
        r.zenith = Math.PI / 2 - 0.05;
        await sleep(1000);
        // fertig, wenn die Figur groß genug im Bild steht und sich zweimal hintereinander kaum ändert
        // (Texturen/Modelle werden teils noch nach dem letzten Download aufbereitet; „Stand“ atmet leicht)
        var vorher = null, p = null, mm = null, ruhig = 0;
        while (Date.now() - start < 60000) {
          p = pixel(await bild(await foto(r)));
          mm = masse(p);
          if (window.SwPortraetDebug) console.log('[portraet]', Date.now() - start, JSON.stringify(mm), gesehen);
          if (mm.fh >= p.c.height * 0.4 && aehnlich(mm, vorher)) { if (++ruhig >= 2) break; } else ruhig = 0;
          vorher = mm;
          await sleep(1000);
        }
        if (window.SwPortraetDebug && p) window.SwPortraet.roh = p.c.toDataURL('image/png'); // zum Nachsehen
        return brustbild(p, mm);
      })();
    }).finally(function () {
      if (po) po.disconnect();
      if (huelle.parentNode) huelle.parentNode.removeChild(huelle);
    });
  }

  window.SwPortraet = { render: render };
  if (!C || !C.rest) return;

  function post(pfad, daten) {
    return fetch(C.rest + pfad, {
      method: 'POST', credentials: 'omit', cache: 'no-store',
      headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(daten || {}),
    });
  }

  function los() {
    if (!geeignet()) return;
    post('portraet/auftrag', { bot: C.bot || 0 }).then(function (r) {   // bot: Steckbrief dieser Seite (Bot des Tages hat Vorrang)
      return r.status === 200 ? r.json() : null;
    }).then(function (a) {
      if (!a || !a.auftrag || !a.modell) return null;
      return render(a.modell).then(function (url) {
        return post('portraet', { auftrag: a.auftrag, bild: url });
      }).then(function (r) {
        // die Seite bleibt, wie sie ist (nicht unter dem Besucher umbauen) – das Bild zeigt der nächste Seitenaufruf
        if (!r.ok) console.warn('[portraet] Hochladen abgelehnt (HTTP ' + r.status + ')');
      });
    }).catch(function (e) { console.warn('[portraet]', e && e.message ? e.message : e); });
  }

  function spaeter() {
    if (document.visibilityState !== 'visible') {
      document.addEventListener('visibilitychange', function f() {
        if (document.visibilityState === 'visible') { document.removeEventListener('visibilitychange', f); spaeter(); }
      });
      return;
    }
    setTimeout(los, cfg('verzoegerung', 2500));
  }
  if (document.readyState === 'complete') spaeter();
  else window.addEventListener('load', spaeter);
})();
