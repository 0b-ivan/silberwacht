/*
 * German Unity Core – Weltkarte (Playermap 2.0)
 * Kacheln aus den Minimaps des Clients (werkzeuge/livemap_tiles.py), Live-Positionen aus der Tabelle sw_livemap
 * (lua_scripts/Livemap.lua), Belagerungen aus mod-sw-livemap, Nemesis aus mod-nemesis-system.
 * Eingebettet auf der Website (/karte/, kleine Karte per [sw_karte_mini]) und im Admin-Dashboard (Live Map).
 *
 * URL-Parameter:  data=<JSON-Adresse; Profile unter <data>/char/<guid>>  tiles=<Kachel-Basis>
 *                 auth=dashboard (Token aus dem Dashboard-Login)  nonce=<WP-REST-Nonce>  interval=<ms>
 *                 name=<Charakter, dem gefolgt wird; auf der Website als /karte/?charakter=<Name>>  embed=1 (kleine Karte)  map=<Kontinent>  open=<Adresse der großen Karte>
 */
(function () {
  'use strict';

  var P = new URLSearchParams(location.search);
  var CFG = {
    data: (P.get('data') || '/wp-json/sw/v1/livemap').replace(/\/$/, ''),
    tiles: (P.get('tiles') || '/kacheln').replace(/\/$/, ''),
    auth: P.get('auth') || '',
    nonce: P.get('nonce') || '',
    interval: Math.max(1000, parseInt(P.get('interval') || '2000', 10)),
    // SW-688: pos = Live-Positionen (jede Sekunde vom Weltserver über Redis), voll = Schnellweg für den vollen Stand (Gäste)
    pos: P.get('pos') || '',
    voll: P.get('voll') || '',
    name: (P.get('name') || '').trim(),
    embed: P.get('embed') === '1',
    map: !P.has('map') ? null : /^welt$/i.test(P.get('map')) ? -1 : Number(P.get('map')),
    open: P.get('open') || '/karte/',
    stadt: P.has('stadt') ? Number(P.get('stadt')) : null, // Link aus dem Belagerungsalarm der Website
    ort: (P.get('ort') || '').trim(), // „map,x,y,Beschriftung“ – z. B. Kopfgeldbrett: zeigt den Ort mit Markierung
    // Gebietskarte (Knopf „Gebietskarte“): ab Zoom 4 die gemalte Karte der Zone in der Bildmitte.
    // ?gebietskarte=1 startet eingeschaltet, ?gebietskarte=<Zoom> (2–8) setzt zusätzlich die Schwelle,
    // ?gebietskarte=0 startet ausgeschaltet. Sonst gilt der zuletzt gewählte Zustand. Bilder: werkzeuge/livemap_zonemaps.py
    gebietskarte: P.has('gebietskarte') ? Number(P.get('gebietskarte')) > 0 : null,
    gebietskarteZoom: Number(P.get('gebietskarte')) >= 2 ? Number(P.get('gebietskarte')) : 4,
  };
  var TRAIL_POINTS = 90; // 3 Minuten bei 2 s

  var CLASS = {
    1: ['Krieger', '#C79C6E'], 2: ['Paladin', '#F58CBA'], 3: ['Jäger', '#ABD473'], 4: ['Schurke', '#FFF569'],
    5: ['Priester', '#FFFFFF'], 6: ['Todesritter', '#C41F3B'], 7: ['Schamane', '#0070DE'], 8: ['Magier', '#69CCF0'],
    9: ['Hexenmeister', '#9482C9'], 11: ['Druide', '#FF7D0A'],
  };
  var RACE = {
    1: 'Mensch', 2: 'Orc', 3: 'Zwerg', 4: 'Nachtelf', 5: 'Untoter', 6: 'Tauren', 7: 'Gnom', 8: 'Troll',
    10: 'Blutelf', 11: 'Draenei',
  };
  var ALLIANCE = { 1: 1, 3: 1, 4: 1, 7: 1, 11: 1 };
  var QUALITY = ['#9d9d9d', '#ffffff', '#1eff00', '#0070dd', '#a335ee', '#ff8000', '#e6cc80', '#e6cc80'];

  // Hauptstädte: id wie in mod-city-siege (CityId), Mittelpunkt aus dessen Stadtdaten, Zone aus AreaTable
  var CITIES = [
    { id: 0, name: 'Sturmwind', map: 0, x: -8913.2, y: 554.6, zone: 1519, a: 1 },
    { id: 1, name: 'Eisenschmiede', map: 0, x: -4981.3, y: -881.5, zone: 1537, a: 1 },
    { id: 2, name: 'Darnassus', map: 1, x: 9947.5, y: 2482.7, zone: 1657, a: 1 },
    { id: 3, name: 'Die Exodar', map: 530, x: -3864.9, y: -11643.7, zone: 3557, a: 1 },
    { id: 4, name: 'Orgrimmar', map: 1, x: 1633.8, y: -4439.4, zone: 1637, a: 0 },
    { id: 5, name: 'Unterstadt', map: 0, x: 1633.8, y: 240.2, zone: 1497, a: 0 },
    { id: 6, name: 'Donnerfels', map: 1, x: -1043.1, y: 285.8, zone: 1638, a: 0 },
    { id: 7, name: 'Silbermond', map: 530, x: 9338.7, y: -7277.3, zone: 3487, a: 0 },
  ];

  var meta = null, map = null, tileLayer = null;
  var current = null;           // aktive Kartennummer (Kontinent) oder WORLD
  var EPOCHE = 2;                 // Epoche der Welt (aus /livemap/epoche), 2 = alles
  var WORLD = -1, world = null;
  var GMI = -2;                   // GM-Insel: eigener Reiter, nur für GMs und Admins (REST: gm = true) // Weltansicht: alle Kontinente auf einer Karte (world.json aus werkzeuge/livemap_world.py)
  var markers = {};             // guid → { m: L.Marker, d: Daten, from, to, key }
  var groupLayer = null, zoneLayer = null, cityLayer = null, heatLayer = null, trailLayer = null, nemesisLayer = null, lagerLayer = null;
  var instLayer = null, EINGANG = {};   // SW-198: Instanz-Abzeichen, Kartennummer → Eingang (eingaenge.json)
  var lastData = { players: [], hidden: 0, now: 0, events: [], nemeses: [], routes: [] };
  var trails = {};              // guid → [[x, y], …] seit Öffnen der Seite
  var view = 'list', lastView = 'list';
  var feedSeen = 0, feedUnread = 0, feedTypes = null, pingLayer = null;
  var topData = null, topCat = 'level', topLoaded = 0;
  var highlightGuild = null, openItems = {};
  var following = null, profileGuid = null, profileData = null;
  var animStart = 0, animFrame = 0, firstData = true;
  var el = function (id) { return document.getElementById(id); };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function fmt(n) { return Number(n || 0).toLocaleString('de-DE'); }
  function duration(sec) {
    var d = Math.floor(sec / 86400), h = Math.floor(sec % 86400 / 3600), m = Math.floor(sec % 3600 / 60);
    return d ? d + ' T ' + h + ' Std' : h ? h + ' Std ' + m + ' min' : m + ' min';
  }
  function classColor(c) { return (CLASS[c] || ['', '#999'])[1]; }
  // Laufstrecke (SW-30): Meter → „1.234 km“ / „840 m“; Schritte à 0,75 m
  function km(m) {
    m = Number(m || 0);
    if (m < 1000) return fmt(Math.round(m)) + ' m';
    var k = m / 1000;
    return k.toLocaleString('de-DE', { maximumFractionDigits: k < 100 ? 1 : 0 }) + ' km';
  }
  function schritte(m) {
    var s = Number(m || 0) / 0.75;
    return s >= 1e6 ? (s / 1e6).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' Mio.' : fmt(Math.round(s));
  }
  // grobe Vergleiche für „Unterwegs heute“ (Luftlinie Sturmwind → Orgrimmar über die Kontinente ≈ 7,5 km im Spiel)
  function vergleichStrecke(m) {
    var n = m / 7500;
    return n >= 2 ? 'reicht ' + fmt(Math.floor(n)) + '× von Sturmwind nach Orgrimmar' : 'fast einmal von Sturmwind nach Orgrimmar';
  }
  function areaName(id) { return meta.areas[String(id)] || ''; }

  // Spielkoordinaten → Pixel auf dem höchsten Zoom (eine ADT = 256 px). m = Kartennummer des Punkts; in der
  // Weltansicht bestimmt sie, wo der Kontinent liegt, in der Kontinentansicht spielt sie keine Rolle.
  function toLatLng(x, y, m) {
    var col = 32 - y / meta.adt, row = 32 - x / meta.adt;
    if (current === WORLD) {
      var w = worldPos(m, x, y);
      if (w) { col = w[0]; row = w[1]; }
    } else if (world && world.kontinente) {
      var tr = worldTransform(m, x, y);   // Quel'Thalas/Azurmythos an ihren Platz auf dem Kontinent
      if (tr[0] === current) { col = 32 - tr[2] / meta.adt; row = 32 - tr[1] / meta.adt; }
    }
    return map.unproject([col * meta.tileSize, row * meta.tileSize], meta.maxZoom);
  }

  // Welt-ADT [Spalte, Zeile] eines Punkts, oder null, wenn die Karte nicht in der Weltansicht liegt.
  // Quel'Thalas und die Azurmythosinseln liegen auf Karte 530 und werden wie im Client (WorldMapTransforms.dbc)
  // an die Östlichen Königreiche bzw. Kalimdor verschoben.
  function worldPos(m, x, y) {
    if (!world) return null;
    var tr = worldTransform(m, x, y);
    var p = world.place[String(tr[0])];
    if (!p) return null;
    return [(32 - tr[2] / meta.adt) * p[2] + p[0], (32 - tr[1] / meta.adt) * p[2] + p[1]];
  }

  // SW-197: Karte 609 (Scharlachrote Enklave, Todesritter-Startgebiet) ist eine Kopie der Östlichen Pestländer mit denselben
  // Weltkoordinaten wie Karte 0 – Spieler dort erscheinen an ihrer Stelle in den Östlichen Königreichen.
  var ENKLAVE = 609;

  // SW 0074 Tiefenbahn (SW-100): Karte 369 liegt in keiner Kartenansicht – Bots und Züge erscheinen auf der geraden
  // Linie zwischen den Eingängen in Eisenschmiede und Sturmwind (wie Playerbots 0074 BahnAufKarte)
  var BAHN = { ein: [-4840.3, -1330.5], aus: [-8346.5, 514.0], t0: 10.3, t1: 2490.9, farbe: '#a9b6c4' };
  // Piktogramm Bahnhof: Schild mit der Stirnseite eines Tiefenbahn-Wagens über zwei Schienen
  function bahnhofSymbol(w) {
    return '<svg viewBox="0 0 24 24" width="' + w + '" height="' + w + '" aria-hidden="true">' +
      '<rect x="1.2" y="1.2" width="21.6" height="21.6" rx="5" fill="#1c2128" stroke="#c9a24a" stroke-width="1.6"/>' +
      '<rect x="6" y="4.6" width="12" height="11.6" rx="2.6" fill="#8796a6" stroke="#0f1318" stroke-width="1"/>' +
      '<rect x="7.6" y="6.4" width="8.8" height="4.2" rx=".9" fill="#f4d68c"/>' +
      '<circle cx="8.9" cy="13.4" r="1.1" fill="#f4d68c"/><circle cx="15.1" cy="13.4" r="1.1" fill="#f4d68c"/>' +
      '<path d="M8.4 16.2 6.6 18.6M15.6 16.2l1.8 2.4" stroke="#0f1318" stroke-width="1.2"/>' +
      '<path d="M4.6 19.4h14.8" stroke="#a9b6c4" stroke-width="1.4"/></svg>';
  }
  function bahnAufKarte(y) {
    var t = Math.max(0, Math.min(1, (y - BAHN.t0) / (BAHN.t1 - BAHN.t0)));
    return [BAHN.ein[0] + t * (BAHN.aus[0] - BAHN.ein[0]), BAHN.ein[1] + t * (BAHN.aus[1] - BAHN.ein[1])];
  }

  function worldTransform(m, x, y) {
    if (m === 369) { var b = bahnAufKarte(y); return [0, b[0], b[1]]; }
    if (m === ENKLAVE) return [0, x, y];   // SW-197: Scharlachrote Enklave nutzt die Weltkoordinaten von Karte 0
    var ts = (world && world.transforms) || [];
    for (var i = 0; i < ts.length; i++) {
      var t = ts[i];
      if (t.map === m && x >= t.box[0] && x <= t.box[2] && y >= t.box[1] && y <= t.box[3]) return [t.to, x + t.off[0], y + t.off[1]];
    }
    return [m, x, y];
  }

  // Liegt Karte m in der aktuellen Ansicht?
  function onView(m, x, y) {
    if (m === 369 || m === ENKLAVE) m = 0;   // Tiefenbahn, Todesritter-Startgebiet
    return current === WORLD ? !!(world && world.place[String(m)]) : viewMap(m, x, y) === current;
  }
  // Kontinent, auf dem ein Punkt in der Kontinentansicht liegt: Quel'Thalas (Karte 530) bei den Östlichen Königreichen,
  // die Azurmythosinseln bei Kalimdor – wie im Client und in der Weltansicht (world.transforms)
  function viewMap(m, x, y) {
    if (x !== undefined && gmInsel(m, x, y)) return GMI;
    return x === undefined || !world || !(world.kontinente) ? m : worldTransform(m, x, y)[0];
  }
  function gmInsel(m, x, y) { return m === 1 && x > 15000 && y > 15000; }

  // Kontinent, auf dem ein Punkt in der Weltansicht liegt (Quel'Thalas zählt zu den Östlichen Königreichen)
  function worldRegion(m, x, y) {
    return world && world.place[String(m === 369 || m === ENKLAVE ? 0 : m)] ? worldTransform(m, x, y)[0] : null;
  }

  // Passt ein Kartenwechsel (letzter Punkt → neuer Punkt) zu einem Übergang eines Schiffs/Zeppelins oder dem Dunklen Portal?
  function matchRoute(last, d) {
    var rs = (world && world.routes) || [];
    var near = function (p, m, x, y, r) { return p[0] === m && Math.abs(p[1] - x) <= r && Math.abs(p[2] - y) <= r; };
    for (var i = 0; i < rs.length; i++) {
      var rt = rs[i];
      if (near(rt.from, last[2], last[0], last[1], rt.r) && near(rt.to, d.map, d.x, d.y, rt.r)) return rt;
    }
    return null;
  }

  function regionName(r) {
    if (r === 530) return 'Scherbenwelt';
    var c = continent(r);
    return c ? c.name : (meta.maps[String(r)] || 'Karte ' + r);
  }

  // ---------------------------------------------------------------- Gebietskarte (Knopf in der Kontinentleiste)
  // Seit 17.11.: alle Gebiete im Blick, jedes mit weicher Maske nach seinem echten Umriss (werkzeuge/livemap_zonemasks.py,
  // zonemasken.json). Gebiete halb durchsichtig über dem Gelände, Städte deckend als Grundriss darüber.
  // Gebiete ohne Maske wie früher: nur die kleinste Zone in der Bildmitte, fast deckend.
  var zoneMaps = null, zoneMasks = {}, zoneMapLayers = {}, zoneMapOn = false, zoneMapBtn = null;
  var ZONE_OPACITY = 0.51, CITY_OPACITY = 1, PLAIN_OPACITY = 0.92;

  function initZoneMaps() {
    if (CFG.embed) return;
    zoneMapOn = CFG.gebietskarte;
    if (zoneMapOn === null) {
      try { zoneMapOn = localStorage.getItem('sw-livemap-gebietskarte') === '1'; } catch (e) { zoneMapOn = false; }
    }
    map.createPane('zonemap').style.zIndex = 250; // über den Minimap-Kacheln (200), unter Spuren und Markern
    map.createPane('stadtmap').style.zIndex = 251; // Stadtpläne über den Gebietskarten
    Promise.all([
      fetch(CFG.tiles + '/zonemaps.json', { cache: 'no-cache' }).then(function (r) { return r.json(); }),
      fetch(CFG.tiles + '/zonemasken.json', { cache: 'no-cache' })
        .then(function (r) { return r.ok ? r.json() : {}; }).catch(function () { return {}; })
    ]).then(function (res) {
      var list = res[0];
      if (!list.length) return;
      zoneMaps = list;
      zoneMasks = res[1] || {};
      zoneMapBtn = document.createElement('button');
      zoneMapBtn.type = 'button';
      zoneMapBtn.className = 'lm-zonemap-btn';
      zoneMapBtn.textContent = 'Gebietskarte';
      zoneMapBtn.title = 'Gemalte Gebietskarte ab Zoomstufe ' + CFG.gebietskarteZoom + ' ein-/ausblenden';
      zoneMapBtn.addEventListener('click', function () { setZoneMap(!zoneMapOn); });
      el('continents').appendChild(zoneMapBtn);
      setZoneMap(zoneMapOn, true);
    }).catch(function () { /* keine Gebietskarten erzeugt */ });
    map.on('zoomend moveend', updateZoneMap);
  }

  function setZoneMap(on, initial) {
    zoneMapOn = !!on;
    if (zoneMapBtn) zoneMapBtn.setAttribute('aria-pressed', String(zoneMapOn));
    if (!initial) {
      try { localStorage.setItem('sw-livemap-gebietskarte', zoneMapOn ? '1' : '0'); } catch (e) { /* egal */ }
      // Beim Einschalten weit draußen: gleich auf die Zonenstufe heranzoomen, damit man etwas sieht
      if (zoneMapOn && map.getZoom() < CFG.gebietskarteZoom) { map.setZoom(CFG.gebietskarteZoom); return; }
    }
    updateZoneMap();
  }

  function updateZoneMap() {
    if (!zoneMaps) return;
    var want = {};
    if (zoneMapOn && map.getZoom() >= CFG.gebietskarteZoom) {
      // Über die Kartenfläche geprüft, damit es auch in der Weltansicht (mehrere Kontinente) passt.
      var view = map.getBounds().pad(0.15), center = map.getCenter(), best = Infinity, plain = null;
      zoneMaps.forEach(function (z) {
        if (!onView(z.map, z.x, z.y)) return;
        var zb = zoneBounds(z);
        if (zoneMasks[z.area]) { if (zb.intersects(view)) want[z.area] = z; return; }
        var b = z.bounds, size = (b[0] - b[1]) * (b[2] - b[3]); // left, right (y), top, bottom (x)
        if (zb.contains(center) && size < best) { best = size; plain = z; }
      });
      if (plain) want[plain.area] = plain;
    }
    Object.keys(zoneMapLayers).forEach(function (a) {
      if (!want[a]) { map.removeLayer(zoneMapLayers[a]); delete zoneMapLayers[a]; }
    });
    Object.keys(want).forEach(function (a) {
      if (!zoneMapLayers[a]) zoneMapLayers[a] = zoneMapOverlay(want[a]).addTo(map);
      else if (!zoneMapLayers[a].hd && zoneMapHd(want[a])) { zoneMapLayers[a].hd = true; zoneMapLayers[a].setUrl(CFG.tiles + '/' + want[a].hd); }
    });
  }

  // HD-Fassung (2004 × 1336, werkzeuge/atlas_hd.py, Eintrag „hd“ in zonemaps.json) erst, wenn das Gebiet auf dem
  // Bildschirm breiter erscheint als die normale Fassung (1002 px) – einmal geladen, bleibt sie.
  function zoneMapHd(z) {
    if (!z.hd) return false;
    var zb = zoneBounds(z), a = map.latLngToLayerPoint(zb.getSouthWest()), b = map.latLngToLayerPoint(zb.getNorthEast());
    return Math.abs(b.x - a.x) * (window.devicePixelRatio || 1) > 1100;
  }

  function clearZoneMaps() {
    Object.keys(zoneMapLayers).forEach(function (a) { map.removeLayer(zoneMapLayers[a]); });
    zoneMapLayers = {};
  }

  function zoneMapOverlay(z) {
    var m = zoneMasks[z.area], city = !!(m && m.stadt), hd = zoneMapHd(z);
    var layer = L.imageOverlay(CFG.tiles + '/' + (hd ? z.hd : z.file), zoneBounds(z), {
      pane: city ? 'stadtmap' : 'zonemap', interactive: false, className: 'lm-zonemap',
      opacity: m ? (city ? CITY_OPACITY : ZONE_OPACITY) : PLAIN_OPACITY
    });
    layer.hd = hd;
    if (m) layer.on('add', function () {
      var st = layer.getElement().style, url = 'url("' + CFG.tiles + '/' + m.file + '")';
      st.webkitMaskImage = url; st.maskImage = url;
      st.webkitMaskSize = '100% 100%'; st.maskSize = '100% 100%';
      st.webkitMaskRepeat = 'no-repeat'; st.maskRepeat = 'no-repeat';
    });
    return layer;
  }

  function zoneBounds(z) {
    var b = z.bounds;
    return L.latLngBounds(toLatLng(b[2], b[0], z.map), toLatLng(b[3], b[1], z.map));
  }

  function continent(mapId) {
    for (var i = 0; i < meta.continents.length; i++) if (meta.continents[i].map === mapId) return meta.continents[i];
    return null;
  }

  function headers() {
    var h = { Accept: 'application/json' };
    if (CFG.auth === 'dashboard') {
      try {
        var t = JSON.parse(localStorage.getItem('ac_auth') || '{}').token;
        if (t) h.Authorization = 'Bearer ' + t;
      } catch (e) { /* kein Login */ }
    }
    if (CFG.nonce) h['X-WP-Nonce'] = CFG.nonce;
    return h;
  }

  function getJson(url) {
    return fetch(url, { headers: headers(), credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
      if (r.status === 401 || r.status === 403) throw new Error('Keine Berechtigung.');
      if (r.status === 404) throw new Error('Nicht gefunden.');
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    });
  }

  // ---------------------------------------------------------------- Sanfter Mausrad-Zoom (Desktop)
  // Leaflets eigener Mausrad-Zoom startet je Radschritt eine CSS-Übergangsanimation und verwirft weitere Schritte, solange
  // sie läuft. Die vielen SVG-Ebenen (Trampelpfade, Routen, Seewege) und die Figuren, die animate() jedes Bild auf die alte
  // Zoomstufe zurücksetzt, zogen dabei sichtbar nach (Meldung des Users 28.11.: „auf dem Handy kein Problem, am Desktop
  // ziehen Straßen und Routen nach“). Wie beim Zwei-Finger-Zoom auf dem Handy setzt dieser Zoom die Ansicht jetzt Bild für
  // Bild direkt (map._move mit pinch) – Kacheln, Linien und Figuren bewegen sich gemeinsam. Trackpad-Pinch (Strg+Rad in
  // Chrome/Firefox, gesture* in Safari) zoomt feiner als das Mausrad.
  var SanfterZoom = L.Handler.extend({
    addHooks: function () {
      var c = this._map.getContainer();
      L.DomEvent.on(c, 'wheel', this._rad, this);
      if (window.GestureEvent) L.DomEvent.on(c, 'gesturestart gesturechange gestureend', this._geste, this);
    },
    removeHooks: function () {
      var c = this._map.getContainer();
      L.DomEvent.off(c, 'wheel', this._rad, this);
      L.DomEvent.off(c, 'gesturestart gesturechange gestureend', this._geste, this);
      this._ende();
    },
    _anker: function (e) {
      var m = this._map;
      this._punkt = m.mouseEventToContainerPoint(e);
      this._ankerLL = m.containerPointToLatLng(this._punkt);
    },
    _rad: function (e) {
      L.DomEvent.stop(e);
      var m = this._map;
      if (m._animatingZoom) return;   // Doppelklick/Knopf-Zoom läuft noch (CSS-Übergang)
      if (e.ctrlKey && this._gesteAn) return;   // Safari-Pinch kommt schon über gesturechange
      var px = e.deltaY * (e.deltaMode === 1 ? 33 : e.deltaMode === 2 ? 600 : 1);
      var dz = -px / (e.ctrlKey ? 60 : 220);   // Mausrad: eine Raste (~100 px) ≈ eine halbe Stufe (Wunsch des Users 28.11.: war zu schnell); Strg+Rad = Trackpad-Pinch
      dz = Math.max(-0.5, Math.min(0.5, dz));
      this._ziel(dz, e);
    },
    _geste: function (e) {   // Safari: Pinch kommt als GestureEvent mit e.scale
      L.DomEvent.preventDefault(e);
      if (e.type === 'gestureend') { this._gesteAn = false; return; }
      if (e.type === 'gesturestart') { this._gesteAn = true; this._gesteStart = this._lauf ? this._roh : this._map.getZoom(); return; }
      if (this._map._animatingZoom) return;
      this._ziel(this._gesteStart + Math.log(e.scale) / Math.LN2 - (this._lauf ? this._roh : this._map.getZoom()), e);
    },
    _ziel: function (dz, e) {
      var m = this._map;
      if (!this._lauf) {
        // Laufende Pan-Animation (z. B. Rückfedern an den Kartenrand) anhalten, ohne dass ihr moveend gleich die nächste
        // startet – die liefe sonst in den Zoom hinein und setzte die SVG-Ebenen mittendrin zurück (Linien kurz versetzt)
        var eb = m._enforcingBounds;
        m._enforcingBounds = true;
        m._stop();
        m._enforcingBounds = eb;
        this._roh = m.getZoom();
        this._jetzt = m.getZoom();
        this._lauf = true;
        m._moveStart(true, false);
      }
      // Anker nur neu, wenn sich die Maus bewegt hat – sonst wandert der Punkt unter dem Zeiger durch Rundung
      var p = m.mouseEventToContainerPoint(e);
      if (!this._punkt || p.distanceTo(this._punkt) > 2) this._anker(e);
      this._roh = Math.max(m.getMinZoom(), Math.min(m.getMaxZoom(), this._roh + dz));
      var snap = m.options.zoomSnap || 0;
      this._soll = snap ? Math.round(this._roh / snap) * snap : this._roh;
      this._soll = Math.max(m.getMinZoom(), Math.min(m.getMaxZoom(), this._soll));
      this._zuletzt = performance.now();
      if (!this._bild) this._bild = L.Util.requestAnimFrame(this._schritt, this);
    },
    _schritt: function () {
      this._bild = 0;
      var m = this._map;
      if (!this._lauf) return;
      var diff = this._soll - this._jetzt;
      this._jetzt = Math.abs(diff) < 0.002 ? this._soll : this._jetzt + diff * 0.28;
      var halb = m.getSize().divideBy(2);
      var mitte = m.unproject(m.project(this._ankerLL, this._jetzt).subtract(this._punkt.subtract(halb)), this._jetzt);
      // Kartenrand gleich hier einhalten (wie Leaflets setView), sonst federt die Karte nach jedem Zoom animiert zurück
      if (m.options.maxBounds) mitte = m._limitCenter(mitte, this._jetzt, m.options.maxBounds);
      m._move(mitte, this._jetzt, { pinch: true });
      // Ende erst kurz nach dem letzten Radschritt: Trackpads liefern Pausen, zoomend/moveend (Pfade, Gebietskarte) nur einmal
      if (this._jetzt === this._soll && performance.now() - this._zuletzt > 160) { this._ende(); return; }
      this._bild = L.Util.requestAnimFrame(this._schritt, this);
    },
    _ende: function () {
      if (this._bild) { L.Util.cancelAnimFrame(this._bild); this._bild = 0; }
      if (!this._lauf) return;
      this._lauf = false;
      this._punkt = null;
      this._map._moveEnd(true);   // zoomend + moveend: Kacheln laden, SVG neu zeichnen, Pfade, Gebietskarte
    },
  });

  // ---------------------------------------------------------------- Karte
  var kleinsterZoom = function () {};
  var einpassen = function () {};
  // SW-330: Werkzeugrand unter den Zoomknöpfen – „Ansicht einpassen“ und „Ebenen & Zeichenerklärung“ (Klappfenster #lm-ebenen)
  function werkzeugrand() {
    var Rand = L.Control.extend({
      options: { position: 'topleft' },
      onAdd: function () {
        var box = L.DomUtil.create('div', 'lm-werkzeug');
        box.innerHTML =
          '<button type="button" class="lm-wz-einpassen" title="Ganze Karte zeigen" aria-label="Ganze Karte zeigen">' +
          '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>' +
          '<button type="button" class="lm-wz-ebenen" title="Ebenen und Zeichenerklärung" aria-label="Ebenen und Zeichenerklärung" aria-expanded="false" aria-controls="lm-ebenen">' +
          '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M12 3 2.5 8 12 13l9.5-5L12 3Z" fill="currentColor" fill-opacity=".25" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>' +
          '<path d="m3.5 12.2 8.5 4.5 8.5-4.5M3.5 16.4l8.5 4.5 8.5-4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button>';
        L.DomEvent.disableClickPropagation(box);
        box.querySelector('.lm-wz-einpassen').addEventListener('click', function () { einpassen(); });
        box.querySelector('.lm-wz-ebenen').addEventListener('click', function () { ebenenFenster(); });
        return box;
      },
    });
    new Rand().addTo(map);
    var fenster = el('lm-ebenen');
    L.DomEvent.disableClickPropagation(fenster);
    L.DomEvent.disableScrollPropagation(fenster);
    el('lm-ebenen-zu').addEventListener('click', function () { ebenenFenster(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !fenster.hidden) ebenenFenster(false); });
    map.on('click dragstart', function () { if (!fenster.hidden && window.innerWidth <= 700) ebenenFenster(false); });
  }
  function ebenenFenster(auf) {
    var fenster = el('lm-ebenen'), knopf = document.querySelector('.lm-wz-ebenen');
    if (auf === undefined) auf = fenster.hidden;
    fenster.hidden = !auf;
    if (knopf) { knopf.setAttribute('aria-expanded', String(auf)); knopf.classList.toggle('an', auf); }
    el('app').classList.toggle('ebenen-auf', auf);
  }
  function initMap() {
    map = L.map('map', {
      crs: L.CRS.Simple, minZoom: 0, maxZoom: meta.maxZoom + 2, zoomSnap: 0.05,   // 0: ganze Welt passt auch aufs Handy; SW-330: 0,05 statt 0,25, damit Einpassen den Platz wirklich füllt
      attributionControl: false, worldCopyJump: false,
      scrollWheelZoom: false, doubleClickZoom: !CFG.embed, zoomControl: !CFG.embed,
    });
    if (!CFG.embed) { map.addHandler('sanfterZoom', SanfterZoom); map.sanfterZoom.enable(); }
    if (!CFG.embed) werkzeugrand();
    // Ziehen beendet einen laufenden Rad-Zoom sauber (sonst kämpfen beide um die Mitte)
    map.on('dragstart', function () { if (map.sanfterZoom) map.sanfterZoom._ende(); });
    map.on('dragstart', function () { setFollow(null); });
    map.on('resize', function () { kleinsterZoom(); });
    window.swKarte = map;   // zum Prüfen im Browser
    seeLayer = L.layerGroup().addTo(map);     // unter allem anderen: Seewege, dann Bot-Routen
    // Bots (Canvas, s. botStil): über Linien und Schiffen wie zuvor die HTML-Punkte, unter Spielern/Städten (600);
    // Mausereignisse gehen durch die Fläche hindurch, Klick und Zeiger über botBei()
    var botPane = map.createPane('lm-bots');
    botPane.style.zIndex = 590; botPane.style.pointerEvents = 'none';
    botRenderer = L.canvas({ pane: 'lm-bots', padding: 0.3 });
    if (!CFG.embed) {
      map.on('click', function (ev) {
        var e = botBei(ev.containerPoint);
        if (e) e.m.openPopup();
      });
      var zeigerBild = 0, zeigerPt = null;
      map.on('mousemove', function (ev) {
        zeigerPt = ev.containerPoint;
        if (zeigerBild) return;
        zeigerBild = requestAnimationFrame(function () {
          zeigerBild = 0;
          map.getContainer().classList.toggle('lm-ueber-bot', !!(zeigerPt && botBei(zeigerPt)));
        });
      });
    }
    // Schiffe/Zeppeline/Karawanen über allen Linien und Wegen (Trampelpfade 384/385, Routen/Seewege 400), unter den Bots (590),
    // damit Passagiere an Bord sichtbar bleiben (Wunsch des Users 30.11.: Luftschiffe lagen hinter Linien und Pfaden)
    map.createPane('lm-transporte').style.zIndex = 450;
    transportLayer = L.layerGroup().addTo(map);
    map.createPane('lm-kw-route').style.zIndex = 386;   // Handelsrouten unter Linien und Figuren
    kwRouteLayer = L.layerGroup().addTo(map);
    karawanenLayer = L.layerGroup().addTo(map);   // Karawanen der Fernhändler (SW-38)
    map.createPane('lm-pfade-rand').style.zIndex = 384;   // Trampelpfade (SW-29): Ränder unter den Füllungen; Deckkraft je Ebene
    map.createPane('lm-pfade').style.zIndex = 385;        // (livemap.css), damit überlappende Stücke keine dunklen Flecken geben
    pfadRenderer = L.svg({ padding: 0.5, pane: 'lm-pfade' });
    pfadRandRenderer = L.svg({ padding: 0.5, pane: 'lm-pfade-rand' });
    pfadLayer = L.layerGroup().addTo(map);
    map.on('moveend', drawPfade);
    routeLayer = L.layerGroup().addTo(map);
    trailLayer = L.layerGroup().addTo(map);
    groupLayer = L.layerGroup().addTo(map);
    nemesisLayer = L.layerGroup().addTo(map);
    lagerLayer = L.layerGroup().addTo(map);
    brandLayer = L.layerGroup().addTo(map);   // SW-612
    map.on('moveend', drawBrand);
    pingLayer = L.layerGroup().addTo(map);
    cityLayer = L.layerGroup().addTo(map);
    instLayer = L.layerGroup().addTo(map);
    heatLayer = L.heatLayer([], {
      radius: 22, blur: 26, maxZoom: 4, minOpacity: 0.25,
      gradient: { 0.2: '#2a5f8f', 0.45: '#e2b04a', 0.75: '#e67e22', 1: '#c0392b' },
    });
    zoneLayer = L.layerGroup().addTo(map);
    worldLayer = L.layerGroup().addTo(map);
    journeyLayer = L.layerGroup().addTo(map);
    map.on('zoomend', updateZoneVisibility);
    initZoneMaps();
    legende();

    var nav = el('continents');
    if (world) {
      var wb = document.createElement('button');
      wb.type = 'button';
      wb.dataset.map = WORLD;
      wb.title = 'Alle Kontinente auf einer Karte – mit Reisen zwischen den Kontinenten';
      wb.innerHTML = 'Welt<span class="n"></span>';
      wb.addEventListener('click', function () { showContinent(WORLD); });
      nav.appendChild(wb);
    }
    meta.continents.forEach(function (c) {
      var b = document.createElement('button');
      b.type = 'button';
      b.dataset.map = c.map;
      var kurz = { 0: 'Königreiche', 1: 'Kalimdor', 530: 'Scherbenwelt', 571: 'Nordend' }[c.map] || c.name;   // Handy: Kurzname
      b.innerHTML = '<span class="lang">' + esc(c.name) + '</span><span class="kurz">' + esc(kurz) + '</span><span class="n"></span>';
      b.addEventListener('click', function () { showContinent(c.map); });
      nav.appendChild(b);
    });
    var gb = document.createElement('button');
    gb.type = 'button';
    gb.dataset.map = GMI;
    gb.id = 'lm-gm-reiter';
    gb.hidden = true;
    gb.title = 'Nur für GMs und Admins sichtbar';
    gb.innerHTML = '<span class="lang">GM-Insel</span><span class="kurz">GM</span><span class="n"></span>';
    gb.addEventListener('click', function () { showContinent(GMI); });
    nav.appendChild(gb);
  }

  function showContinent(mapId, keepView) {
    var isWorld = mapId === WORLD && !!world;
    var c = isWorld ? { dir: world.dir, range: [0, 0, world.cols - 1, world.rows - 1] }
      : mapId === GMI ? { dir: 'Kalimdor', range: [0, 0, 2, 2] } : continent(mapId);   // GM-Insel: alte Kalimdor-Kacheln oben links
    if (!c) return;
    if (current !== mapId) {
      // Andere Projektion: Gebietskarte und laufende Reisen gehören zur alten Ansicht
      clearZoneMaps();
      endJourneys();
    }
    current = mapId;
    // Laufende Flug-/Zoom-Animation beenden und die Kachelebene behalten (nur die Quelle wechseln): Wurde die Ebene
    // mitten in einer Animation entfernt und neu angelegt (z. B. Link mit ?stadt= und dann Kontinentwechsel), blieb sie
    // auf ihrer Zoomstufe hängen – beim Hineinzoomen sah man dann nur noch Punkte auf dunklem Grund.
    map.stop();
    // Kontinentansicht: neu gemalte Kacheln des Zeitalters (werkzeuge/livemap_world.py --kontinent), sonst die alten Minimap-Kacheln
    var kd = !isWorld && world && world.kontinente && world.kontinente[String(mapId)];
    var dir = kd ? kd.dir : c.dir, ver = isWorld ? world.version : kd ? kd.version : '';
    var url = CFG.tiles + '/' + dir + '/{z}/{x}/{y}.webp' + (ver ? '?v=' + encodeURIComponent(ver) : '');
    if (!tileLayer) {
      tileLayer = L.tileLayer(url, {
        tileSize: meta.tileSize, minZoom: 0, maxNativeZoom: meta.maxZoom, maxZoom: meta.maxZoom + 2,
        noWrap: true, keepBuffer: 4,
      }).addTo(map);
      // Kachel lädt nicht: einmal mit frischer Adresse nachholen. Ein Browser, der eine Fehlerantwort zwischengespeichert
      // hat (bis 29.11. gab Caddy auch Fehlern 7 Tage Cache), zeigte sonst eine ganze Zoomstufe schwarz. Der Zusatz wechselt
      // stündlich, damit die nachgeholte Kachel selbst wieder im Cache landet.
      tileLayer.on('tileerror', function (e) {
        var t = e.tile;
        if (!t || t.lmNochmal) return;
        t.lmNochmal = true;
        setTimeout(function () {
          if (t.src) t.src = t.src + (t.src.indexOf('?') < 0 ? '?' : '&') + 'neu=' + Math.floor(Date.now() / 3600000);
        }, 300);
      });
      // Sicherheitsnetz: passt die Kachelstufe nach einem Zoom nicht zur Karte, Ebene neu aufbauen
      map.on('zoomend', function () {
        var want = Math.min(Math.round(map.getZoom()), meta.maxZoom);
        if (tileLayer._tileZoom !== undefined && tileLayer._tileZoom !== want) tileLayer.redraw();
      });
    } else if (tileLayer._url !== url) {
      tileLayer.setUrl(url);
    }
    var r = kd ? kd.range : c.range; // [minCol, minRow, maxCol, maxRow] in ADTs
    var s = meta.tileSize;
    var b = L.latLngBounds(map.unproject([r[0] * s, r[1] * s], meta.maxZoom),
                           map.unproject([(r[2] + 1) * s, (r[3] + 1) * s], meta.maxZoom));
    // offene Seitenleiste nicht über die Karte legen (Seitenleiste 300 px + Rahmen)
    var pn = el('panel'), handy = window.innerWidth <= 700;
    var rechts = pn && !CFG.embed && !pn.classList.contains('closed') && !handy ? 336 : 16;
    // Handy: oben die Reiterzeile, unten die Leiste „Liste & Filter“ freihalten; Desktop (Rebrush): oben die Kontinent-Reiter, unten die Legende
    var rand = handy && !CFG.embed ? { paddingTopLeft: [8, 58], paddingBottomRight: [8, 156] }   // SW-330: unten Platz für die Werkzeugknöpfe (rechts unten) – die Welt ist hier breitenbegrenzt, rückt also nur nach oben
      : CFG.embed ? { paddingTopLeft: [12, 12], paddingBottomRight: [0, 0] } : { paddingTopLeft: [64, 66], paddingBottomRight: [rechts, 16] };   // SW-330: Legende unten weg, links Werkzeugrand, oben Leiste
    // Rebrush 1.12.2026: nicht weiter herauszoomen als bis zur eingepassten Ansicht (vorher bis Stufe 0 – die Welt als Briefmarke).
    // Bewegungsgrenze nach Osten um die Seitenleiste erweitert: ist der Bildschirm breiter als die Grenze, zentriert Leaflet sonst
    // stur auf die ganze Breite und die Karte rückt unter die Seitenleiste statt in die Mitte des freien Bereichs.
    kleinsterZoom = function () {
      var tl = L.point(rand.paddingTopLeft || [0, 0]), br = L.point(rand.paddingBottomRight || [0, 0]);
      // SW-744: getBoundsZoom klemmt auf die aktuelle Mindeststufe – nach der kleinen GM-Insel (Stufe 5,65) blieb „Welt“ sonst
      // auf 5,4 hängen (Ansicht im Mahlstrom, Bots außerhalb). Erst freigeben, dann rechnen.
      map.setMinZoom(0);
      var zf = map.getBoundsZoom(b, false, tl.add(br));
      map.setMinZoom(Math.max(0, zf - 0.25));
      var mb = b.pad(isWorld ? 0.4 : 0.25), z = Math.max(0, zf - 0.25), k = Math.pow(2, z);
      map.setMaxBounds(L.latLngBounds(L.latLng(mb.getSouth() - br.y / k, mb.getWest() - tl.x / k),
                                      L.latLng(mb.getNorth() + tl.y / k, mb.getEast() + br.x / k)));
    };
    kleinsterZoom();
    einpassen = function () { kleinsterZoom(); map.fitBounds(b, rand); };
    if (!keepView) {
      // SW-744: Läuft noch eine Zoom-Animation (schneller Reiterwechsel, z. B. GM-Insel → Welt), verwirft Leaflet ein neues
      // fitBounds stillschweigend – die Karte blieb auf der alten Stufe stehen. Dann nach dem Ende der Animation einpassen.
      if (map._animatingZoom) {
        var passe = einpassen;
        map.once('zoomend', function () { if (current === mapId) passe(); });
      } else map.fitBounds(b, rand);
    }
    el('app').classList.toggle('world', isWorld);
    document.querySelectorAll('#continents button[data-map]').forEach(function (btn) {
      btn.setAttribute('aria-pressed', String(Number(btn.dataset.map) === mapId));
    });
    el('map').style.background = !world || !world.labels ? '' : mapId === 530 ? '#0e081a' : zeit().meer;   // auch in der Kontinentansicht (Scherbenwelt: Nether)
    drawWorld();
    drawSeewege();
    drawZones();
    updateZoneMap();
    render(true);
    if (!CFG.embed) { try { localStorage.setItem('sw-livemap-map', String(mapId)); } catch (e) { /* egal */ } }
  }

  // ---------------------------------------------------------------- Weltansicht: Beschriftung, Mahlstrom, Reisen
  var worldLayer = null, journeyLayer = null;
  var JOURNEY_MS = 5000, MAX_JOURNEYS = 60;
  var journeys = {};       // guid → laufende Reise {a, c, b (Bézier in Pixeln), start, line}
  var travelLog = [];      // letzte Wechsel zwischen Kontinenten, neueste zuerst
  var pendingTravel = {};  // guid → in diesem Takt den Kontinent gewechselt
  var journeyFrame = 0;

  function worldLL(col, row) { return map.unproject([col * meta.tileSize, row * meta.tileSize], meta.maxZoom); }

  function worldLabel(col, row, html, cls) {
    return L.marker(worldLL(col, row), {
      interactive: false, keyboard: false,
      icon: L.divIcon({ className: '', html: '<span class="lm-world-label ' + (cls || '') + '">' + html + '</span>', iconSize: [0, 0] }),
    }).addTo(worldLayer);
  }

  function reducedMotion() {
    return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

  // Mahlstrom (seit 2026-11-20): klein und ruhig. Die Wasserarme werden EINMAL auf ein Canvas gemalt (mit leichtem
  // Zittern und Weichzeichnung) und als Bild nur gedreht – kein SVG-Filter je Bild, sonst ruckelt das Zoomen.
  // Glutkern und Rauchfahne stehen still; während des Zoomens hält die Drehung an (CSS), bei „weniger Bewegung“ ganz.
  var maelBild = null;
  function maelstromBild() {
    if (maelBild) return maelBild;
    var n = 360, c = document.createElement('canvas'); c.width = c.height = n;
    var g = c.getContext('2d'), m = n / 2, seed = 7;
    function rnd() { seed = (seed * 16807) % 2147483647; return seed / 2147483647; }
    g.translate(m, m);
    var see = g.createRadialGradient(0, 0, 0, 0, 0, m);
    see.addColorStop(0, 'rgba(6,32,42,.75)'); see.addColorStop(.55, 'rgba(14,66,80,.4)'); see.addColorStop(1, 'rgba(14,66,80,0)');
    g.fillStyle = see; g.beginPath(); g.arc(0, 0, m, 0, 7); g.fill();
    g.lineCap = 'round'; g.lineJoin = 'round';
    [[5.5, 'rgba(214,238,232,.5)', 0], [2.6, 'rgba(150,205,210,.32)', .25]].forEach(function (st) {
      g.filter = 'blur(1.1px)'; g.lineWidth = st[0]; g.strokeStyle = st[1];
      for (var a = 0; a < 4; a++) {
        g.beginPath();
        for (var i = 0; i <= 90; i++) {
          var t = i / 90, ang = a * Math.PI / 2 + st[2] + t * 2.6 * Math.PI, r = (5 + Math.pow(t, 1.25) * 88) / 100 * m;
          var z = (rnd() - .5) * 4 * t;   // Gischt: leichtes Zittern nach außen hin
          var x = Math.cos(ang) * (r + z), y = Math.sin(ang) * (r + z);
          if (i) g.lineTo(x, y); else g.moveTo(x, y);
        }
        g.stroke();
      }
    });
    return (maelBild = c.toDataURL('image/png'));
  }
  // Mahlstrom als HTML statt SVG: Drehung und Glut liefen als CSS-Animation IN einem SVG – das malt Chrome jedes Bild neu
  // (Messung 28.11. im echten Chrome: Weltansicht 101 → 116 fps, p95 17 → 10 ms ohne die Animation). Als eigene
  // HTML-Ebenen mit transform/opacity übernimmt das die GPU ohne Neuzeichnen. Nur die ruhende Rauchfahne bleibt SVG.
  function maelstromEl() {
    var box = document.createElement('div');
    box.innerHTML =
      '<svg class="lm-ms-rauch" viewBox="-100 -100 200 200"><defs><linearGradient id="lm-ms-rauch" x1="0" y1="0" x2="1" y2="0">' +
      '<stop offset="0" stop-color="#ff7a32" stop-opacity=".4"/><stop offset="1" stop-color="#b8462a" stop-opacity="0"/></linearGradient></defs>' +
      '<path d="M0 0 L58 -100" stroke="url(#lm-ms-rauch)" stroke-width="14" stroke-linecap="round" opacity=".7"/></svg>' +
      '<img class="lm-ms-dreh" alt="" draggable="false" src="' + maelstromBild() + '">' +
      '<div class="lm-ms-glut"></div>';
    return box;
  }

  // Riss im Nether vom Dunklen Portal (Verwüstete Lande) zur Höllenfeuerhalbinsel – nur ab TBC.
  // Drei glatte Bahnen übereinander (weicher Schein, Strang, heller Kern) – bewusst ohne Zacken; Farben und Stärken stehen hier im Code,
  // damit eine alte livemap.css im Browser-Cache nichts in Leaflet-Blau verwandelt. Nah dran bleibt nur ein dünner
  // Faden (rissStil), außer gerade reist jemand durch das Portal (Portalreise).
  var riss = null;
  function rissPunkte(a, b, amp, seed) {
    var mx = (a[0] + b[0]) / 2, my = (a[1] + b[1]) / 2, dist = Math.hypot(b[0] - a[0], b[1] - a[1]);
    var c = [mx, my - dist * 0.14], out = [], n = 90;
    var nx = -(b[1] - a[1]) / dist, ny = (b[0] - a[0]) / dist;   // senkrecht zur Strecke
    function rnd() { seed = (seed * 16807) % 2147483647; return seed / 2147483647; }
    for (var i = 0; i <= n; i++) {
      var t = i / n, u = 1 - t, ende = Math.min(1, Math.min(t, 1 - t) * 8);   // an den Portalen ruhig
      var x = u * u * a[0] + 2 * u * t * c[0] + t * t * b[0], y = u * u * a[1] + 2 * u * t * c[1] + t * t * b[1];
      var z = (rnd() - .5) * amp * ende;
      out.push([x + nx * z, y + ny * z]);
    }
    return out;
  }
  function drawRift() {
    riss = null;
    var p = (world.routes || []).filter(function (r) { return r.kind === 'portal' && r.from[0] === 0; })[0];
    if (!p) return;
    var a = worldPos(p.from[0], p.from[1], p.from[2]), b = worldPos(p.to[0], p.to[1], p.to[2]);
    if (!a || !b) return;
    var ll = function (pts) { return pts.map(function (q) { return worldLL(q[0], q[1]); }); };
    riss = {
      a: a, b: b, mitte: rissPunkte(a, b, 0, 1),
      schein: L.polyline(ll(rissPunkte(a, b, 0, 3)), { color: '#5ac83c', weight: 18, opacity: .16, interactive: false, className: 'lm-riss-schein' }).addTo(worldLayer),
      strang: L.polyline(ll(rissPunkte(a, b, 0, 5)), { color: '#8cf05a', weight: 5, opacity: .5, interactive: false, className: 'lm-riss-strang' }).addTo(worldLayer),
      kern: L.polyline(ll(rissPunkte(a, b, 0, 9)), { color: '#eaffd8', weight: 2, opacity: .9, className: 'lm-riss-kern' })
        .bindTooltip('Das Dunkle Portal – der Riss in die Scherbenwelt', { sticky: true }).addTo(worldLayer),
      glut: [a, b].map(function (q) {
        return L.marker(worldLL(q[0], q[1]), { interactive: false, keyboard: false,
          icon: L.divIcon({ className: '', html: '<span class="lm-portal-glut"></span>', iconSize: [0, 0] }) }).addTo(worldLayer);
      }),
      aktiv: 0,
    };
    rissStil();
  }
  // Weltansicht: volle Energie; Detailzoom (ab 4): nur ein dünner Faden; während einer Portalreise: hell und breit
  function rissStil() {
    if (!riss) return;
    var nah = map.getZoom() >= 4, an = riss.aktiv > 0;
    riss.schein.setStyle({ opacity: an ? .35 : nah ? 0 : .16, weight: an ? 24 : 18 });
    riss.strang.setStyle({ opacity: an ? .85 : nah ? 0 : .5, weight: an ? 7 : 5 });
    riss.kern.setStyle({ opacity: an ? 1 : nah ? .85 : .9, weight: an ? 3 : nah ? 1.6 : 2, color: nah && !an ? '#c8ff9a' : '#eaffd8' });   // nah: nie ganz weg
  }

  var ZEIT = {
    classic: { raster: '#d6be82', rahmen: '#c9a24e', linie: '#e3b856', meer: '#132a3a' },
    tbc: { raster: '#a0e678', rahmen: '#7fc04a', linie: '#9be25a', meer: '#182030' },
    wotlk: { raster: '#bee1ff', rahmen: '#b8cfe4', linie: '#cfe9ff', meer: '#0d1b2d' },
  };
  // Vorschau eines anderen Zeitalters (nur Optik): ?za=tbc|wotlk, von der Website aus ?sw_za weitergereicht
  var ZA_VORSCHAU = (function () { var z = new URLSearchParams(location.search).get('za'); return ['classic', 'tbc', 'wotlk'].indexOf(z) >= 0 ? z : ''; })();
  function zeitalterSlug() { return ZA_VORSCHAU || (world && world.zeitalter) || 'classic'; }
  function zeit() { return ZEIT[zeitalterSlug()] || ZEIT.classic; }

  // Planquadrate A–K / 1–8 zum Verabreden („wir treffen uns in F4“) und ein Rahmen in der Farbe des Zeitalters
  function drawGrid() {
    var x0 = 2, y0 = 2, x1 = world.cols - 2, y1 = world.rows - 2, nx = 11, ny = 8, i;
    var cw = (x1 - x0) / nx, ch = (y1 - y0) / ny;
    for (i = 0; i <= nx; i++) L.polyline([worldLL(x0 + i * cw, y0), worldLL(x0 + i * cw, y1)], { className: 'lm-raster', color: zeit().raster, opacity: .25, weight: 1, interactive: false }).addTo(worldLayer);
    for (i = 0; i <= ny; i++) L.polyline([worldLL(x0, y0 + i * ch), worldLL(x1, y0 + i * ch)], { className: 'lm-raster', color: zeit().raster, opacity: .25, weight: 1, interactive: false }).addTo(worldLayer);
    for (i = 0; i < nx; i++) {
      worldLabel(x0 + (i + .5) * cw, y0 - .9, 'ABCDEFGHIJK'.charAt(i), 'raster');
      worldLabel(x0 + (i + .5) * cw, y1 + .9, 'ABCDEFGHIJK'.charAt(i), 'raster');
    }
    for (i = 0; i < ny; i++) {
      worldLabel(x0 - .9, y0 + (i + .5) * ch, String(i + 1), 'raster');
      worldLabel(x1 + .9, y0 + (i + .5) * ch, String(i + 1), 'raster');
    }
    L.rectangle(L.latLngBounds(worldLL(.6, .6), worldLL(world.cols - .6, world.rows - .6)),
      { className: 'lm-rahmen', color: zeit().rahmen, opacity: .85, weight: 6, fill: false, interactive: false }).addTo(worldLayer);
    L.rectangle(L.latLngBounds(worldLL(1.05, 1.05), worldLL(world.cols - 1.05, world.rows - 1.05)),
      { className: 'lm-rahmen-innen', color: zeit().linie, opacity: .45, weight: 1, fill: false, interactive: false }).addTo(worldLayer);
  }

  function drawWorld() {
    worldLayer.clearLayers();
    el('app').classList.remove('zeit-classic', 'zeit-tbc', 'zeit-wotlk');
    if (current !== WORLD) return;
    el('app').classList.add('zeit-' + zeitalterSlug());
    el('map').style.background = world.labels ? zeit().meer : '';
    if (world.labels) drawGrid();
    if (world.labels && world.zeitalter !== 'classic') drawRift();
    if (P.get('portaltest') && !window.__portalProbe) window.__portalProbe = setInterval(portalProbe, 9000);
    var ms = world.maelstrom; // [Spalte, Zeile, Radius]
    if (ms) {
      var mr = ms[2] * (world.labels ? 0.6 : 1);   // neue Karte: kleinerer Mahlstrom, zieht nicht alle Blicke auf sich
      // L.svgOverlay nimmt jedes Element und setzt nur Lage und Größe – hier ein div (s. maelstromEl)
      L.svgOverlay(maelstromEl(), L.latLngBounds(worldLL(ms[0] - mr, ms[1] - mr), worldLL(ms[0] + mr, ms[1] + mr)),
        { interactive: false, className: 'lm-maelstrom' }).addTo(worldLayer);
      worldLabel(ms[0], ms[1] + mr * 0.78, 'Der Mahlstrom', 'small');
    }
    if (world.labels) {   // freie Plätze aus werkzeuge/livemap_world.py (überdecken kein Land)
      world.labels.forEach(function (l) {
        var html = l.text.split('|').map(esc).join('<br>');
        if (l.map === 530) html += '<small>im Wirbelnden Nether · durch das Dunkle Portal</small>';
        worldLabel(l.col, l.row, html, 'kontinent' + (l.map === 530 ? ' nether' : ''));   // über der Nether-Wolke
      });
      return;
    }
    (world.regions || []).forEach(function (r) {
      var b = r.box, cx = (b[0] + b[2]) / 2; // [x0, y0, x1, y1] in Welt-ADT
      if (r.scale !== 1) {
        L.rectangle(L.latLngBounds(worldLL(b[0] - 0.7, b[1] - 0.7), worldLL(b[2] + 0.7, b[3] + 0.7)),
          { className: 'lm-inset', interactive: false, weight: 1, fill: false }).addTo(worldLayer);
        worldLabel(cx, b[1] - 1.9, esc(regionName(r.map)) + '<small>durch das Dunkle Portal · halber Maßstab</small>', 'inset');
      } else if (r.map === 571) {
        worldLabel(cx, b[1] - 1, esc(regionName(r.map))); // Nordend: Name über dem Kontinent
      } else {
        worldLabel(cx, b[3] + 1.3, esc(regionName(r.map))); // sonst darunter, damit Städte im Norden frei bleiben
      }
    });
  }

  function bezier(a, c, b, t) {
    var u = 1 - t;
    return L.point(u * u * a.x + 2 * u * t * c.x + t * t * b.x, u * u * a.y + 2 * u * t * c.y + t * t * b.y);
  }

  // Bogen übers Meer vom letzten Punkt auf dem alten zum ersten auf dem neuen Kontinent
  // Reise durch das Dunkle Portal: Funke fliegt den Riss entlang, der Riss leuchtet auf, beide Portale blitzen
  var PORTAL_MS = 4200;
  function startPortalJourney(d, from, key) {
    var z = meta.maxZoom, pf = map.project(from, z);
    var ea = map.project(worldLL(riss.a[0], riss.a[1]), z), eb = map.project(worldLL(riss.b[0], riss.b[1]), z);
    var weg = riss.mitte.map(function (q) { return map.project(worldLL(q[0], q[1]), z); });
    if (pf.distanceTo(eb) < pf.distanceTo(ea)) weg = weg.slice().reverse();   // von der Scherbenwelt zurück
    var funke = L.marker(map.unproject(weg[0], z), { interactive: false, keyboard: false,
      icon: L.divIcon({ className: '', html: '<span class="lm-portal-funke" style="--k:' + classColor(d['class']) + '"></span>', iconSize: [0, 0] }) }).addTo(journeyLayer);
    riss.aktiv++; rissStil(); portalBlitz(0);
    journeys[key || d.guid] = { portal: true, weg: weg, start: performance.now(), funke: funke, ms: PORTAL_MS };
    if (!journeyFrame) journeyFrame = requestAnimationFrame(stepJourneys);
  }
  // ?portaltest=1: alle 9 s ein Probefunke durch den Riss (Vorschau der Portal-Animation ohne echten Reisenden)
  function portalProbe() {
    if (!riss || current !== WORLD || journeys['probe']) return;
    startPortalJourney({ 'class': 9, guid: 'probe' }, worldLL(riss.a[0], riss.a[1]), 'probe');
  }
  function portalBlitz(i) {
    if (!riss) return;
    riss.glut.forEach(function (m, k) {
      var e = m.getElement && m.getElement(), s = e && e.querySelector('.lm-portal-glut');
      if (!s || (i !== null && i !== k)) return;
      s.classList.remove('blitz'); void s.offsetWidth; s.classList.add('blitz');
    });
  }
  function wegPunkt(weg, s) {
    var f = s * (weg.length - 1), i = Math.min(weg.length - 2, Math.floor(f)), t = f - i;
    return L.point(weg[i].x + (weg[i + 1].x - weg[i].x) * t, weg[i].y + (weg[i + 1].y - weg[i].y) * t);
  }

  function startJourney(d, from, to, via) {
    if (Object.keys(journeys).length >= MAX_JOURNEYS) return;
    if (via && via.kind === 'portal' && riss) { startPortalJourney(d, from); return; }
    if (via && via.see) {   // Überfahrt: den echten Kurs entlang (Weltansicht; in der Kontinentansicht nur, wenn beide Enden zu sehen sind)
      if (startSeeJourney(d, from, to, via.see) || current !== WORLD) return;
    }
    var z = meta.maxZoom, a = map.project(from, z), b = map.project(to, z);
    var dx = b.x - a.x, dy = b.y - a.y;
    if (Math.sqrt(dx * dx + dy * dy) < meta.tileSize) return;
    var mx = (a.x + b.x) / 2, my = (a.y + b.y) / 2, k = 0.22;
    var c = L.point(mx + dy * k, my - dx * k);
    if (c.y > my) c = L.point(mx - dy * k, my + dx * k); // immer nach oben gewölbt
    var pts = [];
    for (var i = 0; i <= 48; i++) pts.push(map.unproject(bezier(a, c, b, i / 48), z));
    var line = L.polyline(pts, {
      color: classColor(d['class']), weight: d.bot ? 1.5 : 2.5, opacity: d.bot ? 0.6 : 0.95, dashArray: '6 7',
      interactive: false, className: 'lm-journey',
    }).addTo(journeyLayer);
    journeys[d.guid] = { a: a, b: b, c: c, start: performance.now(), line: line };
    if (!journeyFrame) journeyFrame = requestAnimationFrame(stepJourneys);
  }

  function stepJourneys(now) {
    journeyFrame = 0;
    if (zoomLaeuft()) { journeyFrame = requestAnimationFrame(stepJourneys); return; }   // s. animate()
    Object.keys(journeys).forEach(function (g) {
      var j = journeys[g], e = markers[g];
      if (!e && !j.portal) { finishJourney(g); return; }
      var t = Math.min(1, (now - j.start) / (j.ms || JOURNEY_MS));
      var s = t < 0.5 ? 2 * t * t : 1 - Math.pow(-2 * t + 2, 2) / 2; // sanft ablegen und anlegen
      var ll = map.unproject(j.lens ? pfadPunkt(j.weg, j.lens, s) : j.portal ? wegPunkt(j.weg, s) : bezier(j.a, j.c, j.b, s), meta.maxZoom);
      if (e) e.m.setLatLng(ll);
      if (j.funke) j.funke.setLatLng(ll);
      if (t >= 1) finishJourney(g);
    });
    if (Object.keys(journeys).length) journeyFrame = requestAnimationFrame(stepJourneys);
  }

  function finishJourney(g) {
    var j = journeys[g];
    if (!j) return;
    delete journeys[g];
    var e = markers[g];
    if (e) { e.from = e.to; e.m.setLatLng(e.to); symbolSetzen(e, e.d); e.key = ''; }
    if (j.portal) {   // angekommen: Ziel-Portal blitzt, Riss beruhigt sich wieder
      journeyLayer.removeLayer(j.funke);
      portalBlitz(null);
      if (riss) setTimeout(function () { riss.aktiv = Math.max(0, riss.aktiv - 1); rissStil(); }, 1500);
      return;
    }
    var line = j.line, le = line.getElement && line.getElement();
    if (le) le.classList.add('lm-journey-done'); // verblasst per CSS
    setTimeout(function () { journeyLayer.removeLayer(line); }, 20000);
  }

  function endJourneys() {
    Object.keys(journeys).forEach(function (g) { delete journeys[g]; });
    if (riss) { riss.aktiv = 0; }
    if (journeyLayer) journeyLayer.clearLayers();
  }

  // ---------------------------------------------------------------- Seewege (seit 2026-11-25, SW-11)
  // Echter Kurs aller Schiffe, Zeppeline und Schildkröten aus dem Fahrplan der Transporter (seewege.json aus
  // werkzeuge/livemap_seewege.py: TaxiPathNode-Pfad des MotionTransport, Spline wie im Spiel). Linien zwischen den
  // Kontinenten wechseln mitten auf dem Meer die Karte; die Weltansicht schließt die Lücke mit einem Bogen, der die
  // Fahrtrichtung beider Enden fortsetzt – so wie die Karte im Ladebildschirm. Nordend-Linien erst ab WotLK (l.ab).
  var seewege = null, seeLayer = null, routeLayer = null, popupGuid = null, transportLayer = null, karawanenLayer = null, kwRouteLayer = null;
  var SEE_FARBE = { schiff: '#6fc6e6', zeppelin: '#f2a446', schildkroete: '#8fd47e' };
  var SEE_ART = { schiff: 'Schiff', zeppelin: 'Zeppelin', schildkroete: 'Schildkröte' };
  var PORTAL_FARBE = '#c58cff';

  function einheit(p) { var n = Math.sqrt(p.x * p.x + p.y * p.y) || 1; return L.point(p.x / n, p.y / n); }

  // Bogen von a1 (Ende des einen Stücks, Richtung a0→a1) nach b0 (Anfang des nächsten, Richtung b0→b1), in Pixeln
  function luecke(a0, a1, b0, b1) {
    var len = a1.distanceTo(b0), out = [];
    if (len < 1) return out;
    var ta = einheit(a1.subtract(a0)), tb = einheit(b1.subtract(b0)), k = len * 0.5;
    for (var i = 1; i < 24; i++) {
      var t = i / 24, t2 = t * t, t3 = t2 * t;
      var h00 = 2 * t3 - 3 * t2 + 1, h10 = t3 - 2 * t2 + t, h01 = -2 * t3 + 3 * t2, h11 = t3 - t2;
      out.push(L.point(h00 * a1.x + h10 * ta.x * k + h01 * b0.x + h11 * tb.x * k,
                       h00 * a1.y + h10 * ta.y * k + h01 * b0.y + h11 * tb.y * k));
    }
    return out;
  }

  function px(m, x, y) { return onView(m, x, y) ? map.project(toLatLng(x, y, m), meta.maxZoom) : null; }

  // Lücke einer Überfahrt (Kartenwechsel auf See) in Pixeln: in der Weltansicht der vorberechnete Weg übers Wasser
  // (seewege.json luecken[zeitalter], Welt-ADT), sonst ein Bogen, der die Fahrtrichtung beider Enden fortsetzt
  function seeLuecke(schluessel, a0, a1, b0, b1) {
    var lz = current === WORLD && world && seewege && seewege.luecken && seewege.luecken[world.zeitalter || 'classic'];
    var w = lz && lz[schluessel];
    if (w) return w.slice(1, -1).map(function (q) { return map.project(worldLL(q[0], q[1]), meta.maxZoom); });
    return luecke(a0, a1, b0, b1);
  }

  // Eine Fahrt (Stücke je Karte) als Linienzüge in Pixeln der aktuellen Ansicht; Kartenwechsel → Stück übers Meer
  function seeLaeufe(l, wi) {
    var weg = l.wege[wi], laeufe = [], lauf = null, vor = null;
    weg.forEach(function (st, k) {
      var p = st.punkte.map(function (q) { return px(st.map, q[0], q[1]); });
      if (lauf && vor && vor[vor.length - 1] && p[0]) {
        var a1 = vor[vor.length - 1], a0 = vor[vor.length - 2] || a1;
        seeLuecke(l.entry + '/' + wi + '/' + (k - 1), a0, a1, p[0], p[1] || p[0]).forEach(function (q) { lauf.push(q); });
      } else lauf = null;
      p.forEach(function (q) {
        if (!q) { lauf = null; return; }
        if (!lauf) { lauf = []; laeufe.push(lauf); }
        lauf.push(q);
      });
      vor = p;
    });
    return laeufe.filter(function (l) { return l.length > 1; });
  }

  // Schweife einer Fahrt in der Kontinentansicht: am Ende eines Stücks, nach dem die Fahrt auf eine andere Karte
  // wechselt (ausfahrend, mit Ziel), und am Anfang eines Stücks, das von dort kommt (einlaufend). Der Schweif setzt
  // die Fahrtrichtung fort und blendet aus.
  function seeSchweife(l, wi) {
    if (current === WORLD) return [];
    var weg = l.wege[wi], aus = [], ziel = l.kai[wi === 0 ? 1 : 0].name;
    var LEN = 0.8 * meta.tileSize, SCHRITTE = 8;
    var da = function (st, i) { var q = st.punkte[i < 0 ? st.punkte.length + i : i]; return { m: st.map, x: q[0], y: q[1] }; };
    var sicht = function (st) { var q = st.punkte[0]; return onView(st.map, q[0], q[1]); };
    function schweif(p1, p0) {   // p1 Endpunkt, p0 der Punkt davor (Pixel)
      // geradeaus: Ein Bogen zur Weltrichtung des Ziels liefe oft über Land (Kalimdor liegt in der Weltansicht
      // westlich, die Bravado fährt aber erst nach Südwesten hinaus)
      var r = einheit(p1.subtract(p0)), pts = [p1];
      for (var i = 1; i <= SCHRITTE; i++) pts.push(p1.add(r.multiplyBy(LEN * i / SCHRITTE)));
      return pts;
    }
    for (var k = 0; k < weg.length; k++) {
      var st = weg[k];
      if (!sicht(st) || st.punkte.length < 2) continue;
      var nach = weg[k + 1], vor = weg[k - 1];
      if (nach && !sicht(nach)) {
        var e1 = da(st, -1), e0 = da(st, -2);
        var a1 = px(e1.m, e1.x, e1.y), a0 = px(e0.m, e0.x, e0.y);
        if (a1 && a0) aus.push({ pts: schweif(a1, a0), ziel: ziel });
      }
      if (vor && !sicht(vor)) {
        var s0 = da(st, 0), s1 = da(st, 1);
        var b0 = px(s0.m, s0.x, s0.y), b1 = px(s1.m, s1.x, s1.y);
        if (b0 && b1) aus.push({ pts: schweif(b0, b1), ziel: null });
      }
    }
    return aus;
  }

  function seeAktiv(l) { return l.ab <= EPOCHE; }
  function seeName(l) { return SEE_ART[l.art] + ' „' + l.name + '“'; }

  // Wunsch des Users (25.11.): Seewege erscheinen, solange sie benutzt werden (jemand ist an Bord, eine Bot-Route
  // plant die Überfahrt, gerade ein Kartenwechsel auf See) und blenden danach langsam aus. „Alle Seewege“ zeigt alle.
  var SEE_TEMPO = 16;           // m/s; Reittier am Boden ≤ 14, Schiffe und Zeppeline fahren ~30
  var seeArtAn = {};             // per Klick auf die Legende dauerhaft gezeigte Arten
  var SEE_NACHLAUF = 45000;   // so lange nach der letzten Benutzung noch sichtbar (ms), danach Ausblenden per CSS
  var seeTeile = {}, seeGenutzt = {};

  function seeAnwenden() {
    var alle = !!(el('f-seewege') && el('f-seewege').checked), jetzt = Date.now(), art = {};
    if (seewege) seewege.linien.forEach(function (l) { art[l.entry] = l.art; });
    art.bahn = 'bahn';
    Object.keys(seeTeile).forEach(function (e) {
      var an = alle || seeArtAn[art[e]] || jetzt - (seeGenutzt[e] || 0) < SEE_NACHLAUF;
      seeTeile[e].forEach(function (ly) {
        var n = ly.getElement && ly.getElement();
        if (n) n.classList.toggle('an', an);
      });
    });
  }

  // Welche Linien sind gerade in Benutzung? Nur wer wirklich mitfährt: ein Charakter, der fern der Kaie auf dem Kurs
  // liegt und sich seit der letzten Position mit Transportertempo daran entlang bewegt hat (Bots laufen auch unter
  // dem Zeppelinkurs durch Durotar oder Tirisfal, darum reicht die Nähe allein nicht). Dazu erkannte Kartenwechsel
  // auf See. Geplante Überfahrten in Bot-Routen zählen nicht, die zeigt die rote Route.
  var seeVorPos = {};
  function seeAmKurs(l, m, x, y) {
    if (l.kai.some(function (k) { return k.map === m && Math.hypot(k.s[0] - x, k.s[1] - y) < 150; })) return false;
    for (var wi = 0; wi < l.wege.length; wi++) {
      for (var k = 0; k < l.wege[wi].length; k++) {
        var st = l.wege[wi][k];
        if (st.map === m && naechster(st.punkte, x, y).d < 40) return true;
      }
    }
    return false;
  }
  function seeNutzung() {
    if (!seewege) return;
    var jetzt = Date.now(), neu = {};
    Object.keys(pendingTravel).forEach(function (g) { var v = pendingTravel[g]; if (v && v.see) seeGenutzt[v.see.linie.entry] = jetzt; });
    // SW-20: der Server meldet, wer an Bord ist – das ist die sichere Quelle, die Schätzung unten bleibt als Rückfall
    (lastData.transporte || []).forEach(function (t) {
      if (t.an_bord > 0) seeGenutzt[t.map === 369 ? 'bahn' : t.entry] = jetzt;   // SW 0074: Tiefenbahn als eine Linie
    });
    lastData.players.forEach(function (d) {
      var vor = seeVorPos[d.guid];
      if (vor && vor.map === d.map && vor.x === d.x && vor.y === d.y) { neu[d.guid] = vor; return; }   // noch keine neue Position
      neu[d.guid] = { map: d.map, x: d.x, y: d.y, t: jetzt };
      if (!vor || vor.map !== d.map) return;
      var weg = Math.hypot(d.x - vor.x, d.y - vor.y), dt = (jetzt - vor.t) / 1000;
      if (dt <= 0 || dt > 20 || weg > 600 || weg / dt < SEE_TEMPO) return;
      seewege.linien.forEach(function (l) {
        if (!seeAktiv(l) || seeGenutzt[l.entry] === jetzt) return;
        if (seeAmKurs(l, d.map, d.x, d.y) && seeAmKurs(l, vor.map, vor.x, vor.y)) seeGenutzt[l.entry] = jetzt;
      });
    });
    seeVorPos = neu;
    seeAnwenden();
  }

  function drawSeewege() {
    if (!seeLayer) return;
    seeLayer.clearLayers();
    seeTeile = {};
    if (!seewege) return;
    var z = meta.maxZoom, ia = !CFG.embed;
    seewege.linien.forEach(function (l) {
      if (!seeAktiv(l)) return;
      var teile = seeTeile[l.entry] = [], tc = ' lm-seeweg-teil';
      var farbe = SEE_FARBE[l.art] || '#ccc', tip = seeName(l) + '<br>' + esc(l.kai[0].name) + ' ↔ ' + esc(l.kai[1].name);
      l.wege.forEach(function (weg, wi) {
        seeLaeufe(l, wi).forEach(function (lauf) {
          var lls = lauf.map(function (q) { return map.unproject(q, z); });
          teile.push(L.polyline(lls, { color: '#04121a', weight: 4, opacity: 0.35, interactive: false, lineJoin: 'round',
            className: tc }).addTo(seeLayer));
          var pl = L.polyline(lls, {
            color: farbe, weight: 2, opacity: 0.8, lineJoin: 'round', interactive: ia,
            dashArray: l.art === 'zeppelin' ? '7 5' : null, className: 'lm-seeweg lm-see-' + l.art + tc,
          }).addTo(seeLayer);
          teile.push(pl);
          if (ia) pl.bindTooltip(tip, { sticky: true, className: 'lm-see-tip' });
        });
        // Kontinentansicht: Wo die Fahrt die Karte wechselt, läuft die Linie in Richtung Ziel aus, statt abzubrechen
        seeSchweife(l, wi).forEach(function (sw) {
          var lls = sw.pts.map(function (q) { return map.unproject(q, z); }), n = lls.length, stufen = 4;
          for (var i = 0; i < stufen; i++) {
            var a = Math.floor(i * (n - 1) / stufen), b = Math.floor((i + 1) * (n - 1) / stufen);
            teile.push(L.polyline(lls.slice(a, b + 1), {
              color: farbe, weight: 2, opacity: 0.75 * (1 - i / stufen), lineCap: 'butt', interactive: false,
              dashArray: l.art === 'zeppelin' ? '7 5' : '4 4', className: tc,
            }).addTo(seeLayer));
          }
          if (sw.ziel) teile.push(L.marker(lls[n - 1], {
            interactive: false, keyboard: false,
            icon: L.divIcon({ className: 'lm-see-ziel' + tc, html: '<span style="color:' + farbe + '">→ ' + esc(sw.ziel) + '</span>',
              iconSize: null }),
          }).addTo(seeLayer));
        });
      });
      l.kai.forEach(function (k, s) {
        if (!onView(k.map, k.s[0], k.s[1])) return;
        var cm = L.circleMarker(toLatLng(k.s[0], k.s[1], k.map), {
          radius: 3.5, color: farbe, weight: 2, fillColor: '#0b1d26', fillOpacity: 1, interactive: ia, className: 'lm-kai' + tc,
        }).addTo(seeLayer);
        teile.push(cm);
        if (ia) cm.bindTooltip(esc(k.name) + ': ' + seeName(l) + ' nach ' + esc(l.kai[1 - s].name), { className: 'lm-see-tip' });
      });
    });
    (seewege.portale || []).forEach(function (po) {
      if (!onView(po.map, po.a[0], po.a[1]) || !onView(po.map, po.b[0], po.b[1])) return;
      var a = toLatLng(po.a[0], po.a[1], po.map), b = toLatLng(po.b[0], po.b[1], po.map);
      L.polyline([a, b], { color: PORTAL_FARBE, weight: 1.5, opacity: 0.7, dashArray: '2 6', interactive: false }).addTo(seeLayer);
      [a, b].forEach(function (ll) {
        var cm = L.circleMarker(ll, { radius: 4.5, color: PORTAL_FARBE, weight: 2, fillColor: '#2a1640', fillOpacity: 1,
          interactive: ia, className: 'lm-mondportal' }).addTo(seeLayer);
        if (ia) cm.bindTooltip(esc(po.name) + ': ' + esc(po.text), { className: 'lm-see-tip' });
      });
    });
    // SW 0074: Tiefenbahn Eisenschmiede – Sturmwind (unterirdisch, fein gepunktet)
    if (onView(0, BAHN.ein[0], BAHN.ein[1])) {
      var ba = toLatLng(BAHN.ein[0], BAHN.ein[1], 0), bb = toLatLng(BAHN.aus[0], BAHN.aus[1], 0);
      // wie die Seewege: nur sichtbar, solange jemand mitfährt (Klick auf die Legende oder „Alle Seewege“ zeigt sie immer)
      seeTeile.bahn = [L.polyline([ba, bb], { color: BAHN.farbe, weight: 2, opacity: 0.8, dashArray: '1 5', lineCap: 'round',
        interactive: false, className: 'lm-bahn lm-seeweg-teil' }).addTo(seeLayer)];
      [[ba, 'Eisenschmiede', 'Sturmwind'], [bb, 'Sturmwind', 'Eisenschmiede']].forEach(function (s) {
        var cm = L.marker(s[0], { pane: 'lm-transporte', keyboard: false, interactive: ia, zIndexOffset: -100,
          icon: L.divIcon({ className: 'lm-bahnhof', iconSize: [26, 26], iconAnchor: [13, 13], html: bahnhofSymbol(26) }) }).addTo(seeLayer);
        if (ia) cm.bindTooltip('Tiefenbahn ' + s[1] + ': unter der Erde nach ' + s[2] + ' (Allianz)', { className: 'lm-see-tip' });
      });
    }
    seeAnwenden();
    drawTransporte(true);
    drawKarawanen();
  }

  // Legende unten an der Karte (Wunsch des Users, 25.11.): Seewege, Mondportal, Reiseroute und Ziel
  // ---------------------------------------------------------------- Schiffe, Zeppeline, Schildkröten in Echtzeit (SW-20)
  // mod-sw-livemap meldet alle 2 s jeden Transporter; das Symbol gleitet per CSS zur neuen Stelle (nur ohne Zoom-
  // Animation) und schaut in Fahrtrichtung. Die Richtung kommt aus der Bewegung, die Orientierung des Modells passt
  // nicht bei allen Transportern zur Fahrtrichtung.
  var transporte = {};
  var TR_SEGEL = { allianz: '#3d6fb8', horde: '#a3221a', beide: '#c9a24a' };
  function trSymbol(art, fraktion) {
    // Rebrush 1.12.2026: Schiff und Zeppelin als gemalte Symbole aus dem Kartenpaket des Users (bilder/karte/<zeitalter>/, per CSS je Zeitalter)
    if (art === 'schiff' || art === 'zeppelin') return '<i class="lm-tr-png lm-tr-png-' + art + '"></i>';
    var wimpel = TR_SEGEL[fraktion] || TR_SEGEL.beide;
    if (art === 'bahn') {
      // Tiefenbahn wie im Spiel: genieteter Gnomenstahl mit Messingband, offene Fensterbögen, Zahnrad auf dem Dach,
      // runder Frontscheinwerfer; Triebwagen vorn (rechts), ein Wagen angekuppelt. Zeigt nach rechts = Fahrtrichtung.
      return '<svg viewBox="0 0 46 18" width="46" height="18" aria-hidden="true">' +
        '<path d="M0 16.6h46" stroke="#7d8790" stroke-width="1"/>' +
        // angekuppelter Wagen
        '<rect x="1" y="4.2" width="15.4" height="9.6" rx="2.2" fill="#56626e" stroke="#151a1f" stroke-width="1"/>' +
        '<path d="M1.6 7h14.2" stroke="#c9a24a" stroke-width="1.1"/>' +
        '<path d="M3.4 8.3h3.2v3.4H3.4zM8.4 8.3h3.2v3.4H8.4z" fill="#f2c76b" opacity=".9"/>' +
        '<path d="M16.4 10h3" stroke="#151a1f" stroke-width="1.4"/>' +
        // Triebwagen
        '<path d="M19.2 13.8V5.6c0-1.4 1-2.4 2.4-2.4h15.6c3.6 0 6.6 2.6 7.6 6.2l.8 2.8c.3 1-.4 1.6-1.3 1.6z" fill="#64717e" stroke="#151a1f" stroke-width="1"/>' +
        '<path d="M19.8 7h21.6" stroke="#c9a24a" stroke-width="1.2"/>' +
        '<path d="M21.6 8.2h3.4v3.6h-3.4zM26.8 8.2h3.4v3.6h-3.4zM32 8.2h3.4v3.6H32z" fill="#f2c76b" opacity=".9"/>' +
        '<path d="M37.4 8.4h2.2l1.4 3.4h-3.6z" fill="#9fd0e6" stroke="#151a1f" stroke-width=".6"/>' +
        '<g fill="#d9b56a"><circle cx="21" cy="4.6" r=".45"/><circle cx="25" cy="4.6" r=".45"/><circle cx="29" cy="4.6" r=".45"/><circle cx="33" cy="4.6" r=".45"/></g>' +
        // Zahnrad auf dem Dach
        '<circle cx="28" cy="2.4" r="1.9" fill="#c9a24a" stroke="#151a1f" stroke-width=".7" stroke-dasharray="1 .7"/><circle cx="28" cy="2.4" r=".6" fill="#151a1f"/>' +
        // Scheinwerfer
        '<circle cx="43.4" cy="10.6" r="1.6" fill="#ffe7a0" stroke="#151a1f" stroke-width=".6"/>' +
        '<circle cx="43.4" cy="10.6" r="2.5" fill="#ffe7a0" opacity=".3"/>' +
        // Räder
        '<g fill="#2a3037" stroke="#151a1f" stroke-width=".6"><circle cx="4.6" cy="14.6" r="1.7"/><circle cx="12.6" cy="14.6" r="1.7"/>' +
        '<circle cx="23.4" cy="14.6" r="1.7"/><circle cx="38.2" cy="14.6" r="1.7"/></g>' +
        '<g fill="#c9a24a"><circle cx="4.6" cy="14.6" r=".5"/><circle cx="12.6" cy="14.6" r=".5"/><circle cx="23.4" cy="14.6" r=".5"/><circle cx="38.2" cy="14.6" r=".5"/></g></svg>';
    }
    if (art === 'zeppelin') {
      // Goblin-Zeppelin: geflickter Ballon mit Rippen, Leitwerk, Gondel mit Propeller
      return '<svg viewBox="0 0 34 22" width="34" height="22" aria-hidden="true">' +
        '<path d="M5 9c0-4 6-7 13-7s12 3 12 7-5 7-12 7S5 13 5 9z" fill="#8a6234" stroke="#2a1a0c" stroke-width="1.2"/>' +
        '<path d="M9 4.5c2 3 2 6 0 9M15 2.6c1.6 4 1.6 8.8 0 12.8M21 2.6c1.6 4 1.6 8.8 0 12.8M26 4.3c1.4 3.2 1.4 6.2 0 9.4" fill="none" stroke="#5b3d1c" stroke-width=".9"/>' +
        '<path d="M8 5.5c3-2 8-3 12-2.6" fill="none" stroke="#d9b27a" stroke-width="1" opacity=".7"/>' +
        '<path d="M4.8 9 1 5.2v7.6z" fill="' + wimpel + '" stroke="#2a1a0c" stroke-width="1"/>' +
        '<path d="M12 15.6 13 18h9l1-2.4" fill="none" stroke="#2a1a0c" stroke-width="1"/>' +
        '<rect x="12.5" y="17.6" width="10" height="3.2" rx="1" fill="#4a3018" stroke="#2a1a0c" stroke-width="1"/>' +
        '<path d="M23 19.2h2.4M25.6 17.4v3.6" stroke="#c9a24a" stroke-width="1.2"/></svg>';
    }
    if (art === 'schildkroete') {
      // Riesenschildkröte der Tuskarr mit Hütte auf dem Panzer
      return '<svg viewBox="0 0 34 22" width="34" height="22" aria-hidden="true">' +
        '<path d="M5 16c0-6 5-10 12-10s12 4 12 10z" fill="#4f7d3a" stroke="#1d2e14" stroke-width="1.2"/>' +
        '<path d="M10 16l2-5h10l2 5M17 6v10" fill="none" stroke="#2d4a20" stroke-width="1"/>' +
        '<path d="M28.5 13.5c2.5-.6 4.5.6 4.5 2.4s-2 2.1-4 1.6" fill="#7aa35a" stroke="#1d2e14" stroke-width="1.1"/>' +
        '<circle cx="31" cy="14.9" r=".7" fill="#1d2e14"/>' +
        '<path d="M8 16v3.4M13 16v3.4M21 16v3.4M26 16v3.4" stroke="#5c8a44" stroke-width="2.2" stroke-linecap="round"/>' +
        '<path d="M13 7.5V3.6h7v3.9" fill="#8a6234" stroke="#2a1a0c" stroke-width="1"/><path d="M12 4l4.5-3 4.5 3z" fill="#b5462f" stroke="#2a1a0c" stroke-width=".9"/></svg>';
    }
    // Segelschiff: Holzrumpf mit Goldkante, zwei Masten mit Rahsegeln, Streifen und Wimpel in Fraktionsfarbe
    return '<svg viewBox="0 0 34 24" width="36" height="25" aria-hidden="true">' +
      '<path d="M1.5 15h31l-4.5 6.5H6.5z" fill="#5a3a1e" stroke="#21140a" stroke-width="1.2"/>' +
      '<path d="M3 16.7h28" stroke="#c9a24a" stroke-width="1"/>' +
      '<path d="M12 15V1.8M23 15V3.6M28 15l5-4.4" stroke="#21140a" stroke-width="1.3"/>' +
      '<path d="M6.6 3.6Q12 2.6 17.4 3.6L16.6 13Q12 14.2 7.4 13z" fill="#f1e4c3" stroke="#6b5a3a" stroke-width=".9"/>' +
      '<path d="M18.6 5.4Q23 4.6 27.4 5.4L26.8 13Q23 14 19.2 13z" fill="#f1e4c3" stroke="#6b5a3a" stroke-width=".9"/>' +
      '<path d="M7 8.2Q12 7.3 17 8.2M19 9Q23 8.3 27.1 9" fill="none" stroke="' + wimpel + '" stroke-width="2"/>' +
      '<path d="M12 1.8l5 1.2-5 1.2zM23 3.6l4 1-4 1z" fill="' + wimpel + '"/></svg>';
  }
  function trLinie(entry) {
    if (!seewege) return null;
    for (var i = 0; i < seewege.linien.length; i++) if (seewege.linien[i].entry === entry) return seewege.linien[i];
    return null;
  }
  // ---------------------------------------------------------------- Karawanen der Fernhändler (SW-38)
  // Der Server meldet alle 4 s jede Karawane (Händler, Ziel, Zustand, Söldner, Fracht); der Planwagen in Fraktionsfarbe
  // steht über dem Händler, schaut in Zugrichtung und leuchtet, solange in der Stadt Söldner geworben werden.
  var karawanen = {};
  // Einzelner Händler mit Geleit: Lasttier (Kodo der Horde, Packpferd der Allianz) mit Packen in Fraktionsfarbe;
  // Karawane (mehrere Händler): zwei Planwagen hintereinander. Dazu ein Schild mit der Zahl der Söldner.
  function kwSymbol(horde, zug) {
    var farbe = horde ? '#a3221a' : '#3d6fb8';
    var wagen = function (dx) {
      return '<path d="M' + (6 + dx) + ' 13V7c0-3.3 4-5.5 9-5.5s9 2.2 9 5.5v6z" fill="' + farbe + '" stroke="#21140a" stroke-width="1.2"/>' +
        '<path d="M' + (10 + dx) + ' 3.2v9.8M' + (15 + dx) + ' 1.6v11.4M' + (20 + dx) + ' 3.2v9.8" stroke="#21140a" stroke-width=".8" opacity=".55"/>' +
        '<rect x="' + (4 + dx) + '" y="12.5" width="22" height="3.6" rx="1" fill="#6b4422" stroke="#21140a" stroke-width="1.1"/>' +
        '<circle cx="' + (9 + dx) + '" cy="18" r="3" fill="#3a2614" stroke="#21140a" stroke-width="1.1"/>' +
        '<circle cx="' + (21 + dx) + '" cy="18" r="3" fill="#3a2614" stroke="#21140a" stroke-width="1.1"/>';
    };
    if (zug) {
      return '<svg viewBox="0 0 58 22" width="50" height="19" aria-hidden="true">' + wagen(0) +
        '<path d="M26 14.3h6" stroke="#21140a" stroke-width="1.4"/>' + wagen(28) + '<path d="M54 14.3h4" stroke="#21140a" stroke-width="1.4"/></svg>';
    }
    // Lasttier mit Packen: Rumpf, Kopf, vier Beine, Packen links und rechts
    var tier = horde ? '#8a6a4a' : '#7a5230';
    return '<svg viewBox="0 0 32 22" width="28" height="19" aria-hidden="true">' +
      '<path d="M5 9c0-2.5 3-4 9-4h8c2 0 3.5 1 4.5 2.6L30 6l1 2.5-3 2.3c-.6 1.8-2 3.2-4.5 3.2H9c-2.5 0-4-1.8-4-5z" fill="' + tier + '" stroke="#21140a" stroke-width="1.1"/>' +
      '<path d="M8 14v6M12 14v6M20 14v6M24 14v6" stroke="#21140a" stroke-width="2" stroke-linecap="round"/>' +
      (horde ? '<path d="M27.5 5.6 26 2.5M29.5 6.2l.6-3.4" stroke="#e8dcc0" stroke-width="1.1"/>' : '') +
      '<rect x="9" y="2.2" width="5.5" height="7" rx="1.2" fill="' + farbe + '" stroke="#21140a" stroke-width="1"/>' +
      '<rect x="15.5" y="2.2" width="5.5" height="7" rx="1.2" fill="' + farbe + '" stroke="#21140a" stroke-width="1"/>' +
      '<path d="M8.5 5.6h13" stroke="#c9a24a" stroke-width="1"/></svg>';
  }
  function kwSchild(n) {
    return n > 0 ? '<span class="lm-kw-schild" title="Söldner">' + n + '</span>' : '';
  }
  // Handelsrouten der aktiven Karawanen: Restweg des Händlers (Navi), Farbe je Ziel, Schiffsstrecken gestrichelt
  var KW_ROUTE = { 'Beutebucht': '#e2b13c', 'Gadgetzan': '#e0782e', 'Ewige Warte': '#5fb4e0' };
  function drawKwRouten() {
    if (!kwRouteLayer) return;
    kwRouteLayer.clearLayers();
    if (el('f-karawanen') && !el('f-karawanen').checked) return;
    var routen = {};
    (lastData.routes || []).forEach(function (r) { routen[r.guid] = r; });
    (lastData.karawanen || []).forEach(function (k) {
      var r = routen[k.guid];
      if (!r || !r.punkte || r.punkte.length < 2) return;
      var farbe = KW_ROUTE[k.ziel] || '#e2b13c', stueck = [], art = null;
      var zeichne = function () {
        if (stueck.length < 2) return;
        L.polyline(stueck, { pane: 'lm-kw-route', color: farbe, weight: 3.5, opacity: 0.85, dashArray: art === 's' ? '8 6' : null,
          interactive: false }).addTo(kwRouteLayer);
      };
      r.punkte.forEach(function (q) {
        var sichtbar = onView(q[0], q[1], q[2]), a = q[3] === 's' ? 's' : 'g';
        if (!sichtbar || a !== art) { zeichne(); stueck = stueck.length && sichtbar ? [stueck[stueck.length - 1]] : []; art = a; }
        if (sichtbar) stueck.push(toLatLng(q[1], q[2], q[0]));
      });
      zeichne();
    });
  }
  function drawKarawanen() {
    if (!karawanenLayer) return;
    drawKwRouten();
    var an = !el('f-karawanen') || el('f-karawanen').checked, gesehen = {};
    (an ? lastData.karawanen || [] : []).forEach(function (k) {
      if (!onView(k.map, k.x, k.y)) return;
      gesehen[k.guid] = true;
      var s = (k.soeldner || []).map(function (m) { return esc(m.name) + (m.gefallen ? ' \u2020' : ''); });
      var lebend = (k.soeldner || []).filter(function (m) { return !m.gefallen; }).length;
      var zug = (k.haendler || 1) > 1;
      var tip = '<b>' + (zug ? 'Karawane von ' + esc(k.name) + ' (' + k.haendler + ' Händler)' : 'Händler ' + esc(k.name) + ' mit Geleit') + '</b><br>' +
        esc(k.zustand) + (k.zustand === 'Rückreise' ? ' von ' : ' – Ziel ') + esc(k.ziel) +
        '<br>Söldner (' + lebend + '): ' + (s.length ? s.join(', ') : 'keine') +
        (k.mitreisende && k.mitreisende.length ? '<br>Mitreisende Händler: ' + k.mitreisende.map(esc).join(', ') : '') +
        '<br>Ware: ' + (k.wert ? '≈ ' + k.wert + ' Gold' : 'kaum') + ' · ' + k.fracht + (k.fracht === 1 ? ' Sorte' : ' Sorten');
      var html = '<div class="lm-kw-bild">' + kwSymbol(k.horde, zug) + '</div>' + kwSchild(lebend);
      var e = karawanen[k.guid], ll = toLatLng(k.x, k.y, k.map);
      var groesse = zug ? [50, 19] : [28, 19];
      if (!e || e.html !== html) {
        if (e) karawanenLayer.removeLayer(e.m);
        var m = L.marker(e ? e.m.getLatLng() : ll, { pane: 'lm-transporte', keyboard: false, interactive: !CFG.embed,
          icon: L.divIcon({ className: 'lm-karawane' + (zug ? ' lm-kw-zug' : ''), iconSize: groesse, iconAnchor: [groesse[0] / 2, 26], html: html }) })
          .addTo(karawanenLayer);
        if (!CFG.embed) m.bindTooltip(tip, { className: 'lm-see-tip', direction: 'top', offset: [0, -22] });
        e = karawanen[k.guid] = { m: m, k: e ? e.k : k, links: e ? e.links : false, html: html };
      }
      {
        var dx = k.x - e.k.x, dy = k.y - e.k.y;
        if (k.map === e.k.map && Math.hypot(dx, dy) > 2) e.links = dy > 0;   // Bildschirm: rechts = Osten = −y
        e.m.setLatLng(ll);
        e.k = k;
        if (e.m.getTooltip()) e.m.setTooltipContent(tip);
      }
      var el2 = e.m.getElement();
      if (el2) {
        el2.classList.toggle('lm-tr-links', e.links);
        el2.classList.toggle('lm-kw-wirbt', k.zustand === 'wirbt Söldner');
      }
    });
    Object.keys(karawanen).forEach(function (g) {
      if (!gesehen[g]) { karawanenLayer.removeLayer(karawanen[g].m); delete karawanen[g]; }
    });
    if (!kwFrame && Object.keys(karawanen).length) kwFrame = requestAnimationFrame(kwSchritt);
  }
  // Der Wagen hängt in jedem Bild am gleitenden Punkt des Händlers (der Server meldet nur alle 4 s)
  var kwFrame = 0;
  function kwSchritt() {
    kwFrame = 0;
    var g = Object.keys(karawanen);
    if (!zoomLaeuft()) g.forEach(function (k) {   // s. animate()
      var mk = markers[k], km = karawanen[k].m;
      // nur schreiben, wenn der Händler sich bewegt hat – vorher jedes Bild für jede Karawane, auch im Stand
      if (mk && mk.m && map.hasLayer(mk.m) && km.getLatLng() !== mk.m.getLatLng()) km.setLatLng(mk.m.getLatLng());
    });
    if (g.length) kwFrame = requestAnimationFrame(kwSchritt);
  }
  // Ziel einer Fahrt: die Richtung (wege[wi]), deren Kurs dem Transporter am nächsten liegt; im Hafen der nächste Kai
  function trLage(l, t) {
    var best = { d: Infinity, wi: -1 };
    l.wege.forEach(function (weg, wi) {
      weg.forEach(function (st) { if (st.map === t.map) { var n = naechster(st.punkte, t.x, t.y); if (n.d < best.d) best = { d: n.d, wi: wi }; } });
    });
    var kai = null, kd = Infinity;
    l.kai.forEach(function (k) { if (k.map === t.map) { var d = Math.hypot(k.s[0] - t.x, k.s[1] - t.y); if (d < kd) { kd = d; kai = k; } } });
    if (!t.faehrt && kai && kd < 120) return 'liegt in ' + esc(kai.name);
    if (best.wi < 0) return '';
    return esc(l.kai[best.wi].name) + ' → ' + esc(l.kai[best.wi === 0 ? 1 : 0].name);
  }
  // Lage eines Transporters auf dem gezeichneten Kurs: Stück (Spielkoordinaten), Längen und Bogenlänge s. So sitzt das
  // Symbol genau auf der Linie, und zwischen zwei Meldungen gleitet es den Kurs entlang statt quer durch die Kurve.
  function trKurs(l, t) {
    var best = null;
    l.wege.forEach(function (weg) {
      weg.forEach(function (st) {
        if (st.map !== t.map || st.punkte.length < 2) return;
        var n = naechster(st.punkte, t.x, t.y);
        if (n.d < 80 && (!best || n.d < best.d)) best = { st: st, i: n.i, d: n.d };
      });
    });
    if (!best) return null;
    var pts = best.st.punkte;
    if (!best.st.lens) {
      var lens = [0];
      for (var k = 1; k < pts.length; k++) lens.push(lens[k - 1] + Math.hypot(pts[k][0] - pts[k - 1][0], pts[k][1] - pts[k - 1][1]));
      best.st.lens = lens;
    }
    var a = pts[best.i], b = pts[best.i + 1], dx = b[0] - a[0], dy = b[1] - a[1], l2 = dx * dx + dy * dy;
    var f = l2 ? Math.max(0, Math.min(1, ((t.x - a[0]) * dx + (t.y - a[1]) * dy) / l2)) : 0;
    return { st: best.st, s: best.st.lens[best.i] + f * Math.sqrt(l2) };
  }
  function trKursPunkt(st, s) {
    var pts = st.punkte, lens = st.lens, i = 1;
    while (i < lens.length - 1 && lens[i] < s) i++;
    var seg = lens[i] - lens[i - 1], f = seg ? Math.max(0, Math.min(1, (s - lens[i - 1]) / seg)) : 0;
    return [pts[i - 1][0] + (pts[i][0] - pts[i - 1][0]) * f, pts[i - 1][1] + (pts[i][1] - pts[i - 1][1]) * f];
  }
  var TR_ANKER = { schiff: [18, 18], zeppelin: [18, 11], schildkroete: [18, 17] };
  var trPassagiere = {};   // Spieler-GUID → {tr, ox, oy}: Punkte der Reisenden fahren mit dem Symbol mit
  var trVorPos = {};
  function drawTransporte(sprung) {
    if (!transportLayer) return;
    var an = !el('f-transporte') || el('f-transporte').checked, gesehen = {};
    trPassagiere = {};
    (an ? lastData.transporte || [] : []).forEach(function (t) {
      if (t.map === 369) { bahnZug(t, gesehen, sprung); return; }   // SW 0074 Tiefenbahn
      var l = trLinie(t.entry);
      if (!l || !seeAktiv(l) || !onView(t.map, t.x, t.y)) return;
      gesehen[t.guid] = true;
      var e = transporte[t.guid], kurs = trKurs(l, t);
      var tip = '<b>' + seeName(l) + '</b><br>' + trLage(l, t) +
        (t.an_bord ? '<br>an Bord: ' + t.an_bord + (t.an_bord === 1 ? ' Reisender' : ' Reisende') : '');
      var ziel = kurs ? trKursPunkt(kurs.st, kurs.s) : [t.x, t.y];
      if (!e) {
        var m = L.marker(toLatLng(ziel[0], ziel[1], t.map), { pane: 'lm-transporte', keyboard: false, interactive: !CFG.embed,
          icon: L.divIcon({ className: 'lm-transport lm-tr-' + l.art, iconSize: [36, 25], iconAnchor: TR_ANKER[l.art] || [18, 17],
            html: '<div class="lm-tr-bild">' + trSymbol(l.art, l.fraktion) + '</div>' }) }).addTo(transportLayer);
        if (!CFG.embed) m.bindTooltip(tip, { className: 'lm-see-tip', direction: 'top', offset: [0, -14] });
        e = transporte[t.guid] = { m: m, t: t, links: false, map: t.map, von: ziel, nach: ziel, kurs: kurs, sVon: kurs && kurs.s, cur: ziel };
      } else {
        var dy = t.y - e.t.y, dx = t.x - e.t.x;
        if (t.map === e.t.map && Math.hypot(dx, dy) > 3) e.links = dy > 0;   // Bildschirm: rechts = Osten = −y
        var weit = sprung || t.map !== e.map || Math.hypot(dx, dy) > 400;    // Kartenwechsel auf See: springen
        e.von = weit ? ziel : e.cur;
        // auf demselben Kursstück vorwärts: den Kurs entlang gleiten; sonst gerade
        e.sVon = !weit && kurs && e.kurs && e.kurs.st === kurs.st && kurs.s >= e.kurs.s - 1 ? (e.sCur !== undefined ? e.sCur : e.kurs.s) : null;
        e.nach = ziel;
        e.kurs = kurs;
        e.map = t.map;
        e.t = t;
        if (weit) { e.cur = ziel; e.sCur = kurs ? kurs.s : undefined; e.m.setLatLng(toLatLng(ziel[0], ziel[1], t.map)); }
        if (e.m.getTooltip()) e.m.setTooltipContent(tip);
      }
      var el2 = e.m.getElement();
      if (el2) {
        el2.classList.toggle('lm-tr-links', e.links);
        el2.classList.toggle('lm-tr-halt', !t.faehrt);
        el2.classList.toggle('lm-tr-voll', t.an_bord > 0);
      }
      // Reisende: Charaktere nah am fahrenden Transporter, die selbst weiterkommen (nicht am Kai stehen)
      if (t.faehrt) lastData.players.forEach(function (d) {
        if (d.map !== t.map) return;
        var v = trVorPos[d.guid], ox = d.x - t.x, oy = d.y - t.y;
        if (Math.hypot(ox, oy) > 90 || !v || v.map !== d.map || Math.hypot(d.x - v.x, d.y - v.y) < 15) return;
        var n = Math.hypot(ox, oy), k = n > 8 ? 8 / n : 1;   // Lage an Deck, gedeckelt: die Meldungen sind nicht gleichzeitig
        trPassagiere[d.guid] = { tr: t.guid, ox: ox * k, oy: oy * k };
      });
    });
    Object.keys(transporte).forEach(function (g) {
      if (!gesehen[g]) { transportLayer.removeLayer(transporte[g].m); delete transporte[g]; }
    });
    if (sprung) return;   // Ansichtswechsel: dieselben Daten, die Vorposition bleibt
    trVorPos = {};
    lastData.players.forEach(function (d) { trVorPos[d.guid] = { map: d.map, x: d.x, y: d.y }; });
  }
  // SW 0074: Zug der Tiefenbahn (Mittelwagen) auf der Linie Eisenschmiede – Sturmwind; gleitet wie die Schiffe
  // Fahrplan der beiden Züge (Mittelwagen, TransportAnimation.dbc, ms im Umlauf von 143,3 s): [bis, Halt-/Zielbahnhof, fährt]
  var BAHN_PLAN = {
    176081: { gleis: 1, abschnitte: [[58633, 'Sturmwind', true], [71667, 'Sturmwind', false], [130300, 'Eisenschmiede', true], [143333, 'Eisenschmiede', false]] },
    176082: { gleis: 2, abschnitte: [[433, 'Sturmwind', false], [59067, 'Eisenschmiede', true], [71167, 'Eisenschmiede', false], [129800, 'Sturmwind', true], [143333, 'Sturmwind', false]] },
  };
  // Lage im Fahrplan: {faehrt, ort (Ziel bzw. Halt), rest (s bis Ankunft bzw. Abfahrt), weiter (nächstes Ziel)}
  function bahnLage(t) {
    var pl = BAHN_PLAN[t.entry], per = t.periode || 143333, f = (t.fortschritt || 0) % per;
    if (!pl) return null;
    var a = pl.abschnitte;
    for (var i = 0; i < a.length; i++) if (f < a[i][0]) {
      var n = a[(i + 1) % a.length];
      if (!a[i][2] && n && !n[2]) n = a[(i + 2) % a.length];
      return { gleis: pl.gleis, faehrt: a[i][2], ort: a[i][1], rest: Math.max(0, Math.round((a[i][0] - f) / 1000)), weiter: n[1] };
    }
    return null;
  }
  // Wer ist an Bord bzw. wartet am Mittelbahnsteig (Karte 369)?
  function bahnLeute(t) {
    var an = [], warten = { Eisenschmiede: [], Sturmwind: [] };
    lastData.players.forEach(function (d) {
      if (d.map !== 369) return;
      // längs: drei Wagen (±35 yd), in Fahrt dazu bis ~2 s Meldeversatz (~42 yd/s); quer: nur das eigene Gleis
      if (Math.abs(d.x - t.x) <= 6 && Math.abs(d.y - t.y) <= (t.faehrt ? 120 : 35)) an.push(d);
      else if (d.x > -40 && d.x < -1) (d.y < 200 ? warten.Eisenschmiede : d.y > 2300 ? warten.Sturmwind : []).push(d);
    });
    return { an: an, warten: warten };
  }
  function bahnNamen(l) {
    var n = l.slice(0, 8).map(function (d) { return esc(d.name) + (d.level ? ' <small>(' + d.level + ')</small>' : ''); }).join(', ');
    return l.length > 8 ? n + ' und ' + (l.length - 8) + ' weitere' : n;
  }
  function bahnTip(t) {
    var lg = bahnLage(t), leute = bahnLeute(t), h = '<b>Tiefenbahn</b>' + (lg ? ' · Gleis ' + lg.gleis : '');
    if (lg && lg.faehrt) h += '<br>unterwegs nach <b>' + lg.ort + '</b> · Ankunft in ~' + lg.rest + ' s';
    else if (lg) h += '<br>hält in <b>' + lg.ort + '</b> · fährt in ~' + lg.rest + ' s nach ' + lg.weiter;
    else h += '<br>' + (t.faehrt ? 'unterwegs' : 'hält');
    h += '<br>' + (leute.an.length ? 'an Bord (' + leute.an.length + '): ' + bahnNamen(leute.an) : (t.an_bord ? 'an Bord: ' + t.an_bord : 'keine Fahrgäste'));
    var bhf = lg ? lg.ort : null;   // nächster Bahnhof: Ziel der Fahrt bzw. der, an dem er hält
    if (bhf && leute.warten[bhf].length) h += '<br>am Bahnsteig ' + bhf + ' (' + leute.warten[bhf].length + '): ' + bahnNamen(leute.warten[bhf]);
    return h + '<br><small>58 s Fahrt · Halt ~13 s · unter Dun Morogh und dem Meer hindurch</small>';
  }
  // sichtbar, solange jemand mitfährt – in irgendeinem der drei Wagen (der Server zählt nur den Mittelwagen)
  function bahnSichtbar(t) {
    if (t.an_bord > 0 || bahnLeute(t).an.length) {
      seeGenutzt.bahn = Date.now();   // die Linie bleibt dann wie ein benutzter Seeweg eingeblendet
      return true;
    }
    return !!seeArtAn.bahn || !!(el('f-seewege') && el('f-seewege').checked);
  }

  function bahnZug(t, gesehen, sprung) {
    if (!onView(369, t.x, t.y) || !bahnSichtbar(t)) return;   // leere Züge nur auf Wunsch (Legende, „Alle Seewege“)
    gesehen[t.guid] = true;
    var e = transporte[t.guid], ziel = [t.x, t.y], mitte = (BAHN.t0 + BAHN.t1) / 2, lage = bahnLage(t);
    var tip = bahnTip(t);
    if (!e) {
      var m = L.marker(toLatLng(t.x, t.y, 369), { pane: 'lm-transporte', keyboard: false, interactive: !CFG.embed,
        icon: L.divIcon({ className: 'lm-transport lm-tr-bahn', iconSize: [46, 18], iconAnchor: [23, 9],
          html: '<div class="lm-tr-bild">' + trSymbol('bahn') + '</div>' }) }).addTo(transportLayer);
      if (!CFG.embed) m.bindTooltip(tip, { className: 'lm-see-tip', direction: 'top', offset: [0, -10] });
      // Richtung bis zur ersten Bewegung: am Bahnhof Eisenschmiede geht es nach Sturmwind und umgekehrt
      e = transporte[t.guid] = { m: m, t: t, links: t.y < mitte, map: 369, von: ziel, nach: ziel, kurs: null, sVon: null, cur: ziel };
    } else {
      if (Math.abs(t.y - e.t.y) > 3) e.links = t.y > e.t.y;   // nach Sturmwind = Südwesten = links
      e.von = sprung ? ziel : e.cur;
      e.nach = ziel;
      e.kurs = null;
      e.sVon = null;
      e.map = 369;
      e.t = t;
      if (sprung) { e.cur = ziel; e.m.setLatLng(toLatLng(t.x, t.y, 369)); }
      if (e.m.getTooltip()) e.m.setTooltipContent(tip);
    }
    if (lage) e.links = (lage.faehrt ? lage.ort : lage.weiter) === 'Sturmwind';
    var el2 = e.m.getElement();
    if (el2) {
      el2.classList.toggle('lm-tr-halt', !t.faehrt);
      el2.classList.toggle('lm-tr-voll', t.an_bord > 0);
      // in Fahrtrichtung entlang des Gleises drehen (e.links = nach Sturmwind), Dach bleibt oben
      var bild = el2.querySelector('.lm-tr-bild');
      if (bild) {
        var pi = map.project(toLatLng(BAHN.ein[0], BAHN.ein[1], 0), meta.maxZoom),
          ps = map.project(toLatLng(BAHN.aus[0], BAHN.aus[1], 0), meta.maxZoom);
        var dx = e.links ? ps.x - pi.x : pi.x - ps.x, dy = e.links ? ps.y - pi.y : pi.y - ps.y;
        var w = Math.atan2(dy, dx) * 180 / Math.PI;
        bild.style.transform = 'rotate(' + w.toFixed(1) + 'deg)' + (Math.abs(w) > 90 ? ' scaleY(-1)' : '');
      }
    }
    // Fahrgäste kleben am Zug (wie bei den Schiffen): Zug und Bot kommen in getrennten Meldungen, bei ~42 yd/s lag der
    // Punkt sonst bis zu einer Wagenlänge × 4 daneben. Mitfahrer = auf Karte 369 im Gleisbereich dieses Zugs (±6 yd quer,
    // ±35 yd längs: drei Wagen) – wer am Bahnsteig steht, bleibt, wo er ist.
    if (t.faehrt) bahnLeute(t).an.forEach(function (d) {
      trPassagiere[d.guid] = { tr: t.guid, ox: 0, oy: Math.max(-20, Math.min(20, d.y - t.y)) };   // höchstens eine Wagenlänge
    });
  }
  // ein Schritt im Takt der Spielerpunkte (animate): t von 0 bis 1 über ein Abfrageintervall
  function trSchritt(t) {
    Object.keys(transporte).forEach(function (g) {
      var e = transporte[g], p;
      if (e.sVon !== null && e.sVon !== undefined && e.kurs) {
        var sc = e.sVon + (e.kurs.s - e.sVon) * t;
        p = trKursPunkt(e.kurs.st, sc);
        e.sCur = sc;
      } else {
        p = [e.von[0] + (e.nach[0] - e.von[0]) * t, e.von[1] + (e.nach[1] - e.von[1]) * t];
        e.sCur = e.kurs ? e.kurs.s : undefined;
      }
      e.cur = p;
      e.m.setLatLng(toLatLng(p[0], p[1], e.map));
    });
    Object.keys(trPassagiere).forEach(function (g) {
      var a = trPassagiere[g], e = transporte[a.tr], mk = markers[g];
      if (!e || !mk || journeys[g]) return;
      mk.m.setLatLng(toLatLng(e.cur[0] + a.ox, e.cur[1] + a.oy, e.map));
    });
  }

  function legende() {
    if (CFG.embed || el('lm-legende')) return;
    var strich = function (farbe, dash, w) {
      return '<svg width="26" height="8" aria-hidden="true"><line x1="1" y1="4" x2="25" y2="4" stroke="' + farbe + '" stroke-width="' + (w || 2.5) +
        '"' + (dash ? ' stroke-dasharray="' + dash + '"' : '') + '/></svg>';
    };
    var punkt = '<svg width="12" height="12" aria-hidden="true"><circle cx="6" cy="6" r="4" fill="#2a1640" stroke="' + PORTAL_FARBE + '" stroke-width="2"/></svg>';
    var teile = [
      [strich(SEE_FARBE.schiff), 'Schiff', 'schiff', 'Schiffswege'],
      [strich(SEE_FARBE.zeppelin, '6 4'), 'Zeppelin', 'zeppelin', 'Zeppelinwege'],
    ];
    if (EPOCHE >= 2) teile.push([strich(SEE_FARBE.schildkroete), 'Schildkröte', 'schildkroete', 'Schildkrötenwege']);
    var pfadStrich = '<svg width="26" height="8" aria-hidden="true"><line x1="2" y1="4" x2="24" y2="4" stroke="#3b2914" stroke-width="6" stroke-linecap="round"/>' +
      '<line x1="2" y1="4" x2="24" y2="4" stroke="#ecd9a6" stroke-width="3.5" stroke-linecap="round"/></svg>';
    var pflasterStrich = '<svg width="26" height="10" aria-hidden="true"><line x1="3" y1="5" x2="23" y2="5" stroke="#2a2219" stroke-width="9" stroke-linecap="round"/>' +
      '<line x1="3" y1="5" x2="23" y2="5" class="lm-pflaster" stroke="#ad9f84" stroke-width="6.5" stroke-linecap="round"/></svg>';
    pflasterMuster();
    teile.push(['<span class="lm-leg-kw">' + kwSymbol(true, false).replace('width="28" height="19"', 'width="22" height="15"') + '</span>', 'Händler mit Geleit'],
      ['<span class="lm-leg-kw">' + kwSymbol(true, true).replace('width="50" height="19"', 'width="36" height="14"') + '</span>', 'Karawane'],
      ['<span class="lm-leg-kwr" title="Gold: Beutebucht · Orange: Gadgetzan · Hellblau: Ewige Warte">' + strich('#e2b13c', null, 3.5) + '</span>', 'Handelsroute'],
      [punkt, 'Mondportal'], ['<span class="lm-leg-bahn">' + bahnhofSymbol(15) + strich(BAHN.farbe, '1 4', 2.5) + '</span>', 'Tiefenbahn', 'bahn', 'Tiefenbahnzüge'], [pfadStrich, 'Trampelpfade'], [pflasterStrich, 'Gepflasterte Straße'], [strich(NAVI_ROT, '6 4', 2), 'Route des gewählten Bots'],
      ['<span class="lm-leg-ziel">⚑</span>', 'Ziel'],
      ['<span class="lm-lager lm-lager-leg">' + lagerSymbol(16) + '</span>', 'Landstreicher-Lager']);   // SW-400: nur sichtbar, wenn der Server Lager liefert (angemeldet)
    var box = document.createElement('div');
    box.id = 'lm-legende';
    box.innerHTML = teile.map(function (t) {
      if (!t[2]) return '<span class="lm-leg"' + (t[1] === 'Trampelpfade' ? ' title="Von Bots und Spielern ausgetretene Wege: je öfter gelaufen, desto deutlicher – Spur, Pfad, Weg"' :
        t[1] === 'Gepflasterte Straße' ? ' title="Sehr oft gelaufene Wege werden mit der Zeit gepflastert"' :
        t[1] === 'Landstreicher-Lager' ? ' id="lm-leg-lager" hidden title="Lagerfeuer, an denen Landstreicher sitzen, schlafen oder zu denen sie gerade ziehen, und Schlafplätze unter freiem Himmel (graue Glut) – die Zahl nennt, wie viele; blass: nur jemand unterwegs dorthin"' : '') +
        '>' + t[0] + esc(t[1]) + (t[1] === 'Landstreicher-Lager' && !CFG.embed ?   // SW-406: weiter zur Lebensglut-Seite
          ' <a class="lm-leg-mehr" href="/lebensglut/#orte" target="_top">mehr</a>' : '') + '</span>';
      return '<button type="button" class="lm-leg lm-leg-art" data-art="' + t[2] + '" aria-pressed="false" title="Alle ' + t[3] +
        ' einblenden">' + t[0] + esc(t[1]) + '</button>';
    }).join('') + '<span class="lm-leg-hinweis">Wege erscheinen, solange jemand mitfährt · Klick zeigt alle</span>';
    (el('lm-ebenen') || el('map')).appendChild(box);   // SW-330: im Klappfenster „Auf der Karte“
    L.DomEvent.disableClickPropagation(box);
    box.querySelectorAll('.lm-leg-art').forEach(function (b) {
      b.addEventListener('click', function () {
        var a = b.getAttribute('data-art'), an = seeArtAn[a] = !seeArtAn[a];
        b.classList.toggle('an', an);
        b.setAttribute('aria-pressed', an ? 'true' : 'false');
        b.title = (an ? 'Nur benutzte ' : 'Alle ') + ({ schiff: 'Schiffswege', zeppelin: 'Zeppelinwege', schildkroete: 'Schildkrötenwege', bahn: 'Tiefenbahnzüge' })[a] +
          (an ? ' zeigen' : ' einblenden');
        seeAnwenden();
        if (a === 'bahn') drawTransporte(true);
      });
    });
  }

  // Abstand eines Punkts zu einem Linienzug (Spielkoordinaten): {i: Abschnitt i → i+1, d: Abstand}
  function naechster(pts, x, y) {
    var best = { i: 0, d: Infinity };
    for (var i = 0; i + 1 < pts.length; i++) {
      var ax = pts[i][0], ay = pts[i][1], dx = pts[i + 1][0] - ax, dy = pts[i + 1][1] - ay;
      var l2 = dx * dx + dy * dy, t = l2 ? Math.max(0, Math.min(1, ((x - ax) * dx + (y - ay) * dy) / l2)) : 0;
      var d = Math.hypot(ax + t * dx - x, ay + t * dy - y);
      if (d < best.d) best = { i: i, d: d };
    }
    return best;
  }

  // Kartenwechsel last → d mitten auf einer Überfahrt? (letzter Punkt nahe dem Ende des einen, neuer nahe dem Anfang des
  // nächsten Stücks derselben Fahrt) → {linie, w, k, ia, ib}
  function matchSeeweg(last, d) {
    if (!seewege) return null;
    var best = null;
    seewege.linien.forEach(function (l) {
      if (!seeAktiv(l)) return;
      l.wege.forEach(function (weg, w) {
        for (var k = 0; k + 1 < weg.length; k++) {
          var A = weg[k], B = weg[k + 1];
          if (A.map !== last[2] || B.map !== d.map) continue;
          var na = naechster(A.punkte, last[0], last[1]), nb = naechster(B.punkte, d.x, d.y);
          if (na.d > 400 || nb.d > 400) continue;
          if (!best || na.d + nb.d < best.score) best = { linie: l, w: w, k: k, ia: na.i + 1, ib: nb.i, score: na.d + nb.d };
        }
      });
    });
    return best;
  }

  // Pixelweg einer erkannten Überfahrt: Rest des alten Stücks, Bogen übers Meer, Anfang des neuen Stücks
  function seePfad(see, from, to) {
    var weg = see.linie.wege[see.w], A = weg[see.k], B = weg[see.k + 1], z = meta.maxZoom;
    var a = [map.project(from, z)], b = [];
    for (var i = see.ia; i < A.punkte.length; i++) a.push(px(A.map, A.punkte[i][0], A.punkte[i][1]));
    for (var j = 0; j <= see.ib; j++) b.push(px(B.map, B.punkte[j][0], B.punkte[j][1]));
    b.push(map.project(to, z));
    if (a.concat(b).some(function (q) { return !q; })) return null;
    var a1 = a[a.length - 1], a0 = a.length > 1 ? a[a.length - 2] : px(A.map, A.punkte[A.punkte.length - 2][0], A.punkte[A.punkte.length - 2][1]) || a1;
    var b1 = b.length > 1 ? b[1] : px(B.map, B.punkte[1][0], B.punkte[1][1]) || b[0];
    return a.concat(seeLuecke(see.linie.entry + '/' + see.w + '/' + see.k, a0, a1, b[0], b1), b);
  }

  // Welche Überfahrt springt von Punkt a ([karte, x, y]) nach b? → Schlüssel der Lücke „entry/fahrt/stück“
  function seeSchluessel(a, b) {
    if (!seewege) return null;
    var best = null, bd = 800;
    seewege.linien.forEach(function (l) {
      l.wege.forEach(function (weg, wi) {
        for (var k = 0; k + 1 < weg.length; k++) {
          var A = weg[k], B = weg[k + 1];
          if (A.map !== a[0] || B.map !== b[0]) continue;
          var e = A.punkte[A.punkte.length - 1], f = B.punkte[0];
          var d = Math.hypot(e[0] - a[1], e[1] - a[2]) + Math.hypot(f[0] - b[1], f[1] - b[2]);
          if (d < bd) { bd = d; best = l.entry + '/' + wi + '/' + k; }
        }
      });
    });
    return best;
  }

  function laengen(pts) {
    var lens = [0];
    for (var i = 1; i < pts.length; i++) lens.push(lens[i - 1] + pts[i - 1].distanceTo(pts[i]));
    return lens;
  }
  function pfadPunkt(pts, lens, s) {
    var d = s * lens[lens.length - 1], i = 1;
    while (i < lens.length - 1 && lens[i] < d) i++;
    var seg = lens[i] - lens[i - 1], t = seg ? (d - lens[i - 1]) / seg : 0;
    return L.point(pts[i - 1].x + (pts[i].x - pts[i - 1].x) * t, pts[i - 1].y + (pts[i].y - pts[i - 1].y) * t);
  }

  // Reisender gleitet den echten Kurs entlang (statt des früheren Bogens durch die Luft)
  function startSeeJourney(d, from, to, see) {
    var pts = seePfad(see, from, to);
    if (!pts || pts.length < 2) return false;
    var z = meta.maxZoom;
    var line = L.polyline(pts.map(function (q) { return map.unproject(q, z); }), {
      color: classColor(d['class']), weight: d.bot ? 2 : 3, opacity: 0.95, dashArray: '6 7', interactive: false, className: 'lm-journey',
    }).addTo(journeyLayer);
    journeys[d.guid] = { weg: pts, lens: laengen(pts), start: performance.now(), line: line, ms: JOURNEY_MS };
    if (!journeyFrame) journeyFrame = requestAnimationFrame(stepJourneys);
    return true;
  }

  // ---------------------------------------------------------------- Trampelpfade (SW-29, mod-sw-livemap)
  // REST livemap/pfade: linien = [[Stufe 1–4 (Spur, Pfad, Weg, Straße), Durchgänge je Woche, [x, y, x, y, …]], …].
  // lod k = ganze Karte (ab Pfad) auf jeder Zoomstufe; ab Zoom PFAD_ZONE kommen aus Kacheln à 2048 yd (lod z) nur die
  // Spuren dazu. Beide im selben 16-yd-Raster, und Leaflet vereinfacht nicht nach (smoothFactor 0) – so bleiben die Linien
  // beim Zoomen ruhig. Server und Seite halten die Daten 15 min. Linien werden mit Chaikin geglättet; erst alle Ränder,
  // dann die Füllungen, damit Kreuzungen sauber aussehen.
  var PFAD_ZONE = 4.5, PFAD_KACHEL = 2048, PFAD_ALT = 15 * 60000;
  var pfadCache = {}, pfadLayer = null, pfadRenderer = null, pfadRandRenderer = null, pfadTimer = null, pfadStand = 0;

  function pfadHole(url) {
    var c = pfadCache[url];
    if (c && Date.now() - c.t < PFAD_ALT) return c.p;
    var e = pfadCache[url] = { t: Date.now() };
    e.p = getJson(url).catch(function () { e.t = Date.now() - PFAD_ALT + 60000; return { linien: [] }; });   // Fehler: in 1 min erneut
    return e.p;
  }

  function pfadGlatt(f) {
    var p = [];
    for (var i = 0; i + 1 < f.length; i += 2) p.push([f[i], f[i + 1]]);
    for (var r = 0; r < 2 && p.length > 2; r++) {   // zwei Durchgänge: weich genug, Punktmenge ×4 statt ×8
      var q = [p[0]];
      for (var j = 0; j + 1 < p.length; j++) {
        var a = p[j], b = p[j + 1];
        q.push([a[0] * 0.75 + b[0] * 0.25, a[1] * 0.75 + b[1] * 0.25], [a[0] * 0.25 + b[0] * 0.75, a[1] * 0.25 + b[1] * 0.75]);
      }
      q.push(p[p.length - 1]);
      p = q;
    }
    return p;
  }

  function drawPfade() {
    if (!pfadLayer) return;
    clearTimeout(pfadTimer);
    pfadTimer = setTimeout(drawPfadeJetzt, 250);   // während einer Trackpad-Bewegung nicht jeden Schritt neu
  }

  function drawPfadeJetzt() {
    var stand = ++pfadStand;
    var an = !CFG.embed && el('f-pfade') && el('f-pfade').checked && current !== null && current !== GMI;
    if (!an) { pfadLayer.clearLayers(); pfadGeo.gezeichnet = null; return; }
    var z = map.getZoom(), auftr = [], minStufe = 1;
    var ganz = function (m) { return CFG.data + '/pfade?map=' + m + '&lod=k'; };
    if (current === WORLD) {
      minStufe = 3;   // Wege und Straßen – nur Straßen zerfielen in lose Stücke
      [0, 1, 530, 571].forEach(function (m) { if (world && world.place[String(m)]) auftr.push([m, ganz(m)]); });
    } else if (z < PFAD_ZONE) {
      minStufe = z < 2.6 ? 3 : 2;
      auftr.push([current, ganz(current)]);
    } else {
      minStufe = 2;
      auftr.push([current, ganz(current)]);
      var b = map.getBounds(), a = map.project(b.getNorthWest(), meta.maxZoom), e = map.project(b.getSouthEast(), meta.maxZoom);
      var xs = [(32 - a.y / meta.tileSize) * meta.adt, (32 - e.y / meta.tileSize) * meta.adt];
      var ys = [(32 - a.x / meta.tileSize) * meta.adt, (32 - e.x / meta.tileSize) * meta.adt];
      var x0 = Math.floor(Math.min(xs[0], xs[1]) / PFAD_KACHEL), x1 = Math.floor(Math.max(xs[0], xs[1]) / PFAD_KACHEL);
      var y0 = Math.floor(Math.min(ys[0], ys[1]) / PFAD_KACHEL), y1 = Math.floor(Math.max(ys[0], ys[1]) / PFAD_KACHEL);
      if ((x1 - x0 + 1) * (y1 - y0 + 1) <= 48) for (var tx = x0; tx <= x1; tx++) for (var ty = y0; ty <= y1; ty++)
        auftr.push([current, CFG.data + '/pfade?map=' + current + '&lod=z&tx=' + tx + '&ty=' + ty, true]);   // nur Spuren
    }
    Promise.all(auftr.map(function (t) { return pfadHole(t[1]).then(function (j) { return [t[0], j, t[2]]; }); })).then(function (res) {
      if (stand !== pfadStand) return;   // inzwischen weitergezoomt
      // Geometrie (Glätten, Verjüngen, Umrechnen) nur neu, wenn sich Daten oder Auswahl ändern – beim Zoomen werden nur die
      // Breiten neu zugeordnet. Vorher rechnete jeder Zoomschritt alles neu, die Karte ruckelte (Messung 25.11.).
      var sig = minStufe + '|' + res.map(function (r) { return r[0] + ':' + (r[1].t || 0) + ':' + (r[2] ? 'z' : 'k') + ':' + (r[1].linien || []).length; }).join(',') +
        '|' + auftr.map(function (t) { return t[1]; }).join(',');
      if (pfadGeo.sig !== sig) pfadGeo = { sig: sig, ketten: pfadGeometrie(res, minStufe), gezeichnet: null };
      var zf = Math.max(0.45, Math.min(1.2, Math.pow(2, (z - 5) * 0.3)));   // je Zoomstufe nur wenig breiter, weit draußen schmaler
      var ydProPx = meta.adt / meta.tileSize * Math.pow(2, meta.maxZoom - z);
      var merk = zf.toFixed(3) + '|' + Math.round(ydProPx * 100);
      if (pfadGeo.gezeichnet === merk) return;   // nur verschoben: nichts neu zeichnen
      pfadGeo.gezeichnet = merk;
      pfadZeichnen(pfadGeo.ketten, zf, ydProPx);
    });
  }

  // Breite (ohne Zoomfaktor) nach Durchgängen je Woche, stufenlos; Rand und Farbe aus dem Anteil 0 … 1
  // SW-390 (Wunsch des Users 04.12.): Spur, Pfad und Weg bleiben schmal und sandig. Erst sehr oft gelaufene Wege (Stufe 4,
  // Schwelle in der Option sw_pfad_stufen) werden mit der Zeit zu gepflasterten Straßen – breiter, Kopfsteinmuster, Bordstein.
  function pfadAnteil(w) { return Math.min(1, Math.max(0, Math.log(Math.max(3, w) / 3) / Math.log(1000 / 3))); }
  function pfadBreite(w, pf) {
    if (pf) return 4.6 + 2.4 * Math.min(1, Math.max(0, Math.log(Math.max(1, w) / 1000) / Math.log(8)));
    return 1 + 2.4 * Math.pow(pfadAnteil(w), 1.2);
  }
  function pfadT(b1) { return Math.max(0, Math.min(1, Math.pow(Math.max(0, (b1 - 1) / 2.4), 1 / 1.2))); }

  // SW-427: Wege je Biom (sw-pfad-netz.php gibt jeder Linie das Biom aus werkzeuge/livemap_biome.py mit, Nummern gleich halten).
  // erde = Erdweg schmal → breit, rand = dunkler Saum, pf = Pflaster der Straßen (Fugen, Steine, Bordstein), bohle = Bohlenweg
  var WEG_BIOM = {
    0: { erde: ['#c4a772', '#e2cd9a'], rand: '#3b2914', pf: ['#6e604c', '#bcae93', '#a8997e', '#c3b69c', '#2a2219'] },
    1: { erde: ['#93703f', '#b99460'], rand: '#3a2a14', pf: ['#6e604c', '#bcae93', '#a8997e', '#c3b69c', '#2a2219'] },   // Gras/Wald
    2: { erde: ['#a8693a', '#cc9058'], rand: '#4a2812', pf: ['#6b4630', '#bd8e66', '#a5764f', '#cba078', '#3a2216'] },   // Steppe
    3: { erde: ['#d6bc84', '#efdcaa'], rand: '#7a5a2a', pf: ['#9a7f50', '#e3cf9d', '#d2ba85', '#ead9ad', '#5a4222'] },   // Wüste
    4: { erde: ['#c2ccd4', '#eef3f7'], rand: '#4a5866', pf: ['#5d6670', '#aab3bb', '#9aa3ab', '#c8d0d6', '#2c333a'] },   // Schnee
    5: { erde: ['#5e4a2c', '#7c6239'], rand: '#241a0c', pf: ['#2e2214', '#8a6a42', '#76582f', '#9c7c50', '#1e160c'], bohle: true },   // Sumpf
    6: { erde: ['#4b3d38', '#6c5852'], rand: '#4a160a', pf: ['#1f1816', '#4e4440', '#3e3532', '#5b504a', '#120c0a'] },   // Asche
    7: { erde: ['#7f7378', '#a0939a'], rand: '#2a2228', pf: ['#3e3840', '#7f7882', '#6e6872', '#8e8792', '#1c181e'] },   // Fäule
    8: { erde: ['#6e5232', '#8e6e46'], rand: '#2a1c0c', pf: ['#3c4228', '#7f8a5a', '#6e7a4c', '#939d6b', '#1e2212'] },   // Dschungel
    9: { erde: ['#9d968a', '#beb7a9'], rand: '#3a3630', pf: ['#4e4a44', '#a6a096', '#958f85', '#bab4aa', '#24221e'] },   // Fels
    10: { erde: ['#d8ccb0', '#f0e7d2'], rand: '#5a4a2a', pf: ['#8a7a5a', '#eee6d2', '#ddd2b6', '#f6f0e0', '#4a3a1a'] },  // Elfen/Draenei
  };
  function wegBiom(b) { return WEG_BIOM[b] || WEG_BIOM[0]; }
  function mischFarbe(a, e, t) {
    var h = function (c, i) { return parseInt(c.substr(1 + 2 * i, 2), 16); };
    return 'rgb(' + [0, 1, 2].map(function (i) { return Math.round(h(a, i) + (h(e, i) - h(a, i)) * t); }).join(',') + ')';
  }

  // Muster als Strichfüllung: Kopfsteinpflaster bzw. Bohlen je Biom (lm-pfl-<b>), Erdweg mit Körnung (lm-erde-<b>).
  // lm-pflaster-muster bleibt für die Legende. Einmal je Seite.
  function pflasterMuster() {
    if (document.getElementById('lm-pflaster-muster')) return;
    var rect = function (x, y, w, h, c, rx) { return '<rect x="' + x + '" y="' + y + '" width="' + w + '" height="' + h + '"' + (rx ? ' rx="' + rx + '"' : '') + ' fill="' + c + '"/>'; };
    // Kopfstein: neun unregelmäßige kleine Steine je 10 px, Fugen nur wenig dunkler als die Steine (sonst wirkt die Straße
    // wie eine Kette aus Kästchen – Rückmeldung des Users 05.12.)
    var stein = function (id, f) {
      var fuge = mischFarbe(f[0], f[2], 0.45);
      return '<pattern id="' + id + '" patternUnits="userSpaceOnUse" width="10" height="10">' + rect(0, 0, 10, 10, fuge) +
        [[0.4, 0.4, 3.2, 2.6, 1], [4, 0.3, 2.8, 2.9, 2], [7.2, 0.6, 2.6, 2.4, 3], [0.6, 3.5, 2.5, 2.9, 3], [3.5, 3.7, 3.3, 2.6, 1],
          [7.3, 3.4, 2.5, 3, 2], [0.3, 6.9, 3.4, 2.7, 2], [4.2, 6.8, 2.6, 2.9, 3], [7.3, 6.9, 2.5, 2.7, 1]].map(function (r) {
          return rect(r[0], r[1], r[2], r[3], f[r[4]], 1.1);
        }).join('') + '</pattern>';
    };
    var bohle = function (id, f) {   // Bretter mit Fugen, versetzt
      return '<pattern id="' + id + '" patternUnits="userSpaceOnUse" width="12" height="9">' + rect(0, 0, 12, 9, f[0]) +
        rect(0, 0.4, 7.4, 2.4, f[1]) + rect(8, 0.4, 4, 2.4, f[2]) + rect(0, 3.4, 3.4, 2.4, f[3]) + rect(4, 3.4, 8, 2.4, f[1]) +
        rect(0, 6.4, 9.4, 2.2, f[2]) + rect(10, 6.4, 2, 2.2, f[3]) + '</pattern>';
    };
    var erde = function (id, e) {   // Grundfarbe mit dunkleren und helleren Körnern
      var d = mischFarbe(e[0], '#000000', 0.18), h = mischFarbe(e[1], '#ffffff', 0.15), m = mischFarbe(e[0], e[1], 0.55);
      return '<pattern id="' + id + '" patternUnits="userSpaceOnUse" width="7" height="7">' + rect(0, 0, 7, 7, m) +
        rect(1, 1, 1, 1, d) + rect(4.5, 2.5, 1.2, 1, d) + rect(2, 5, 1, 1.2, d) + rect(5.5, 5.5, 1, 1, h) + rect(3, 0.5, 1, 1, h) +
        rect(0.2, 3.5, 1, 1, h) + '</pattern>';
    };
    var defs = [stein('lm-pflaster-muster', WEG_BIOM[0].pf)];
    Object.keys(WEG_BIOM).forEach(function (b) {
      var w = WEG_BIOM[b];
      defs.push((w.bohle ? bohle : stein)('lm-pfl-' + b, w.pf), erde('lm-erde-' + b, w.erde));
    });
    var d = document.createElement('div');
    d.style.cssText = 'position:absolute;width:0;height:0;overflow:hidden';
    d.innerHTML = '<svg width="0" height="0" aria-hidden="true"><defs>' + defs.join('') + '</defs></svg>';
    document.body.appendChild(d);
  }
  var pfadGeo = { sig: null, ketten: [], gezeichnet: null };

  // Linien vorbereiten: geglättet, an Kreuzungen auf die Breite der Anschlüsse verjüngt, Sackgassen spitz; Breiten ohne Zoom
  function pfadGeometrie(res, minStufe) {
    var liste = [];
    res.forEach(function (r) {
      (r[1].linien || []).forEach(function (l) { if (r[2] ? l[0] === 1 : l[0] >= minStufe) liste.push({ m: r[0], l: l }); });
    });
    var enden = {};
    var key = function (m, x, y) { return m + ':' + x + ',' + y; };
    liste.forEach(function (x) {
      var f = x.l[2], n = f.length;
      if (x.l[0] < 2) return;
      x.pf = x.l[0] >= 4;
      x.b = pfadBreite(x.l[1], x.pf);
      x.ka = key(x.m, f[0], f[1]);
      x.ke = key(x.m, f[n - 2], f[n - 1]);
      (enden[x.ka] = enden[x.ka] || []).push(x);
      (enden[x.ke] = enden[x.ke] || []).push(x);
    });
    function ziel(x, k) {
      var best = 0, n = 0;
      (enden[k] || []).forEach(function (y) { if (y !== x) { n++; best = Math.max(best, y.b); } });
      return n ? Math.min(x.b, best) : Math.max(1, x.b * 0.35);
    }
    function stueck(p, cum, d0, d1) {
      var out = [];
      for (var i = 0; i < p.length; i++) {
        if (cum[i] < d0) continue;
        if (!out.length && i > 0) { var f0 = (d0 - cum[i - 1]) / ((cum[i] - cum[i - 1]) || 1); out.push([p[i - 1][0] + (p[i][0] - p[i - 1][0]) * f0, p[i - 1][1] + (p[i][1] - p[i - 1][1]) * f0]); }
        if (cum[i] > d1) { var f1 = (d1 - cum[i - 1]) / ((cum[i] - cum[i - 1]) || 1); out.push([p[i - 1][0] + (p[i][0] - p[i - 1][0]) * f1, p[i - 1][1] + (p[i][1] - p[i - 1][1]) * f1]); return out; }
        out.push(p[i]);
      }
      return out;
    }
    var glatt = function (u) { return u * u * (3 - 2 * u); }, K = 5;
    return liste.map(function (x) {
      var pts = pfadGlatt(x.l[2]);
      var ll = function (q) { return q.map(function (r) { return toLatLng(r[0], r[1], x.m); }); };
      if (x.l[0] < 2) return { spur: true, teile: [[ll(pts), 1]] };
      var bio = x.l[3] || 0;
      var cum = [0];
      for (var i = 1; i < pts.length; i++) cum.push(cum[i - 1] + Math.hypot(pts[i][0] - pts[i - 1][0], pts[i][1] - pts[i - 1][1]));
      var len = cum[cum.length - 1], b = x.b, za = ziel(x, x.ka), ze = ziel(x, x.ke);
      var la = za < b - 0.5 ? Math.min(len * 0.45, 150) : 0, le = ze < b - 0.5 ? Math.min(len * 0.45, 150) : 0;
      var teile = [];
      for (var k = 0; k < K && la; k++) teile.push([stueck(pts, cum, la * k / K, la * (k + 1) / K), za + (b - za) * glatt((k + 0.5) / K)]);
      teile.push([stueck(pts, cum, la, len - le), b]);
      for (k = 0; k < K && le; k++) teile.push([stueck(pts, cum, len - le + le * k / K, len - le + le * (k + 1) / K), b + (ze - b) * glatt((k + 0.5) / K)]);
      var lose = ((enden[x.ka] || []).length <= 1 ? 1 : 0) + ((enden[x.ke] || []).length <= 1 ? 1 : 0);
      return { spur: false, pf: x.pf, bio: bio, len: len, lose: lose, teile: teile.filter(function (t) { return t[0].length > 1; }).map(function (t) { return [ll(t[0]), t[1]]; }) };
    });
  }

  // Zeichnen gebündelt: alle Stücke gleicher Breite (0,25 px) und gleichen Bioms in EIN SVG-Element – vorher ~5000 Elemente,
  // jede Zoombewegung zäh. Schlüssel „Biom|Breite“.
  function pfadZeichnen(ketten, zf, ydProPx) {
    pfadLayer.clearLayers();
    var randB = {}, fuellB = {}, pflB = {}, bordB = {}, spuren = [];
    var stufeB = function (w) { return Math.max(0.25, Math.round(w * 4) / 4).toFixed(2); };
    var rein = function (o, k, t) { (o[k] = o[k] || []).push(t); };
    ketten.forEach(function (k) {
      if (k.spur) { spuren.push(k.teile[0][0]); return; }
      if (k.lose && k.len / ydProPx < (k.lose === 2 ? 30 : 14)) return;   // herausgezoomt nur Krümel
      var b = k.bio || 0;
      k.teile.forEach(function (t) {
        var fb = stufeB(t[1] * zf);
        if (k.pf) {   // gepflasterte Straße: Muster + dunkler Bordstein
          rein(pflB, b + '|' + fb, t[0]);
          rein(bordB, b + '|' + stufeB(t[1] * zf + 1.8 * zf + 0.6), t[0]);
          return;
        }
        rein(fuellB, b + '|' + fb, t[0]);
        var tt = pfadT(t[1]);
        if (tt >= 0.45) rein(randB, b + '|' + stufeB(t[1] * zf + (0.6 + 1.2 * tt) * zf), t[0]);
      });
    });
    var o = { interactive: false, lineCap: 'round', lineJoin: 'round', smoothFactor: 0 };
    var teil = function (k) { var i = k.indexOf('|'); return [Number(k.slice(0, i)), Number(k.slice(i + 1))]; };
    var nachBreite = function (a, b) { return teil(a)[1] - teil(b)[1]; };
    var farbe = function (bio, fb) {   // schmal dunkler Erdton, ab 2,5 px Körnung des Bioms
      if (fb >= 2.5) return 'url(#lm-erde-' + (WEG_BIOM[bio] ? bio : 0) + ')';
      var e = wegBiom(bio).erde;
      return mischFarbe(e[0], e[1], pfadT(fb / zf));
    };
    pflasterMuster();
    Object.keys(randB).forEach(function (k) {
      var t = teil(k);
      L.polyline(randB[k], L.extend({ renderer: pfadRandRenderer, color: wegBiom(t[0]).rand, weight: t[1] }, o)).addTo(pfadLayer);
    });
    if (spuren.length) L.polyline(spuren, L.extend({ renderer: pfadRenderer, color: '#d6c7a2', weight: 1.1, opacity: 0.4, dashArray: '1.5 4' }, o)).addTo(pfadLayer);
    Object.keys(fuellB).sort(nachBreite).forEach(function (k) {
      var t = teil(k);
      L.polyline(fuellB[k], L.extend({ renderer: pfadRenderer, color: farbe(t[0], t[1]), weight: t[1] }, o)).addTo(pfadLayer);
    });
    Object.keys(bordB).forEach(function (k) {
      var t = teil(k);
      L.polyline(bordB[k], L.extend({ renderer: pfadRandRenderer, color: mischFarbe(wegBiom(t[0]).pf[4], wegBiom(t[0]).erde[0], 0.3), opacity: 0.9, weight: t[1] }, o)).addTo(pfadLayer);
    });
    Object.keys(pflB).sort(nachBreite).forEach(function (k) {
      var t = teil(k);
      L.polyline(pflB[k], L.extend({ renderer: pfadRenderer, color: 'url(#lm-pfl-' + (WEG_BIOM[t[0]] ? t[0] : 0) + ')', weight: t[1] }, o)).addTo(pfadLayer);
    });
  }

  // ---------------------------------------------------------------- Reiserouten der Bots (Playerbots 0058 Navi)
  // REST routes: je reisendem Bot die Punkte ab seiner Position, art g = zu Fuß, f = Flug (TaxiPathNode),
  // s = Schiff/Zeppelin (Kurs des Transporters), p = Portal-Ziel. Alle Routen dünn, die des angeklickten, gefolgten
  // oder im Profil gezeigten Bots kräftig mit Ziel-Fahne.
  // Wunsch des Users (25.11.): Reiserouten dünn gestrichelt und dunkelrot wie ein Reiseplan – für alle Abschnittsarten gleich
  var NAVI_ROT = '#8e1010', NAVI_HOF = '#f4e7c8';
  var NAVI_TEXT = { g: 'zu Fuß', f: 'Flug', s: 'Schiff/Zeppelin', p: 'Portal', b: 'Tiefenbahn' };

  function naviRoute(guid) {
    var rs = lastData.routes || [];
    for (var i = 0; i < rs.length; i++) if (rs[i].guid === guid) return rs[i];
    return null;
  }
  function naviHervor(g) { return g === following || g === profileGuid || g === popupGuid; }

  // Route ab der aktuellen Position: Die Zeile ist bis zu 20 s alt – den schon gegangenen Teil abschneiden
  function naviPunkte(r, d) {
    var p = r.punkte, best = null;
    for (var i = 0; i + 1 < Math.min(p.length, 60); i++) {
      if (p[i][0] !== d.map || p[i + 1][0] !== d.map) continue;
      var n = naechster([[p[i][1], p[i][2]], [p[i + 1][1], p[i + 1][2]]], d.x, d.y);
      if (n.d < 250 && (!best || n.d < best.d)) best = { i: i, d: n.d };
    }
    var rest = best ? p.slice(best.i + 1) : p.slice(1);
    return [[d.map, d.x, d.y, rest.length ? rest[0][3] : 'g']].concat(rest);
  }

  // Linie einer Überfahrt am ersten Kurspunkt (= Halt des Transporters am Kai, Playerbots 0058 schreibt ihn mit)
  function seeLinieAm(m, x, y) {
    var best = null, bd = 120;
    (seewege ? seewege.linien : []).forEach(function (l) {
      l.kai.forEach(function (k) {
        var d = k.map === m ? Math.hypot(k.s[0] - x, k.s[1] - y) : Infinity;
        if (d < bd) { bd = d; best = l; }
      });
    });
    return best;
  }

  function naviZusammenfassung(r) {
    var folge = [], vor = null;
    r.punkte.forEach(function (q, i) {
      if (!i) return;
      var t = NAVI_TEXT[q[3]];
      if (q[3] === 's' && vor !== 's') {   // neue Überfahrt: Name der Linie
        var l = seeLinieAm(q[0], q[1], q[2]);
        if (l) t = seeName(l);
      }
      if (q[3] !== 's' || vor !== 's') { if (folge[folge.length - 1] !== t || q[3] === 's') folge.push(t); }
      vor = q[3];
    });
    return folge;
  }

  function zeichneRoute(r, d, hell) {
    var pts = naviPunkte(r, d), stuecke = [], cur = null;
    for (var i = 1; i < pts.length; i++) {
      var a = pts[i - 1], b = pts[i], art = b[3];
      var pa = px(a[0], a[1], a[2]), pb = px(b[0], b[1], b[2]);
      if (!pa || !pb) { cur = null; continue; }
      if (art === 'p') { stuecke.push({ art: 'p', px: [pa, pb] }); cur = null; continue; }
      var zwischen = [];
      if (a[0] !== b[0]) {   // Kartenwechsel: nur auf See (Überfahrt) mit Bogen verbinden, sonst Linie unterbrechen
        if (art !== 's') { cur = null; continue; }
        var c0 = i > 1 ? px(pts[i - 2][0], pts[i - 2][1], pts[i - 2][2]) : null;
        var c1 = i + 1 < pts.length ? px(pts[i + 1][0], pts[i + 1][1], pts[i + 1][2]) : null;
        var sk = seeSchluessel(a, b);
        zwischen = seeLuecke(sk || '', c0 || pa, pa, pb, c1 || pb);
      }
      if (!cur || cur.art !== art) { cur = { art: art, px: [pa] }; stuecke.push(cur); }
      zwischen.forEach(function (q) { cur.px.push(q); });
      cur.px.push(pb);
    }
    var z = meta.maxZoom, farbeG = NAVI_ROT;
    // Dünn gestrichelt (Wunsch des Users: Punkte waren zu fett); die hervorgehobene Route etwas kräftiger mit hellem Hof
    stuecke.forEach(function (st) {
      var lls = st.px.map(function (q) { return map.unproject(q, z); });
      var opt = { lineCap: 'butt', lineJoin: 'round', interactive: false };
      if (hell) L.polyline(lls, L.extend({ color: NAVI_HOF, weight: 5, opacity: 0.7, dashArray: '9 6' }, opt)).addTo(routeLayer);
      L.polyline(lls, L.extend({
        color: NAVI_ROT, weight: hell ? 2.8 : 1.8, opacity: hell ? 1 : 0.75, dashArray: hell ? '9 6' : '6 5',
        className: 'lm-navi lm-navi-' + st.art + (hell ? ' lm-navi-hell' : ''),
      }, opt)).addTo(routeLayer);
    });
    if (!hell) return;
    var ziel = pts[pts.length - 1];
    if (!onView(ziel[0], ziel[1], ziel[2])) return;
    L.marker(toLatLng(ziel[1], ziel[2], ziel[0]), {
      keyboard: false, zIndexOffset: 2000,
      icon: L.divIcon({ className: '', html: '<span class="lm-navi-ziel" style="--k:' + farbeG + '">⚑</span>', iconSize: [0, 0] }),
    }).bindTooltip('Ziel von ' + esc(d.name) + '<br>' + naviZusammenfassung(r).map(esc).join(' → '), { direction: 'top', offset: [0, -14] })
      .addTo(routeLayer);
  }

  function drawNavi() {
    if (!routeLayer) return;
    routeLayer.clearLayers();
    if (CFG.embed) return;
    var alle = false, hell = [];   // SW-29: Reiserouten nur noch für den gewählten Bot – die Karte zeigt stattdessen Trampelpfade
    (lastData.routes || []).forEach(function (r) {
      var e = markers[r.guid];
      if (!e) return;   // Bot gerade nicht sichtbar (Filter, andere Ansicht)
      if (naviHervor(r.guid)) hell.push([r, e.d]);
      else if (alle) zeichneRoute(r, e.d, false);
    });
    hell.forEach(function (x) { zeichneRoute(x[0], x[1], true); });   // obenauf
  }

  function renderTravel() {
    if (CFG.embed) return;
    var box = el('lm-travel');
    if (!box) {
      box = document.createElement('div');
      box.id = 'lm-travel';
      el('map').appendChild(box);
      L.DomEvent.disableClickPropagation(box);
      L.DomEvent.disableScrollPropagation(box);
      box.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-travel]');
        if (b) { setFollow(b.dataset.travel); openProfile(b.dataset.travel); }
      });
    }
    var shown = current === WORLD ? travelLog.filter(function (t) { return t.bot ? el('f-bots').checked : el('f-players').checked; }) : [];
    box.hidden = !shown.length;
    if (!shown.length) return;
    var on = Object.keys(journeys).length;
    box.innerHTML = '<div class="h">Reisen zwischen Kontinenten' + (on ? ' · ' + on + ' unterwegs' : '') + '</div>' +
      shown.slice(0, 6).map(function (t) {
        return '<button type="button" data-travel="' + t.guid + '"><span class="swatch" style="background:' + classColor(t.cls) + '"></span>' +
          '<b>' + esc(t.name) + '</b><span class="rt">' + esc(regionName(t.from)) + ' → ' + esc(regionName(t.to)) +
          (t.via ? ' · ' + esc(t.via) : '') + '</span><span class="tm">' + ago(t.ts) + '</span></button>';
      }).join('');
  }

  function drawZones() {
    zoneLayer.clearLayers();
    if (CFG.embed) return;
    var cityZones = {};
    if (el('f-cities').checked) CITIES.forEach(function (c) { cityZones[c.zone] = true; });
    meta.zones.forEach(function (z) {
      if (!onView(z.map, z.x, z.y) || cityZones[z.area]) return; // Hauptstädte haben eigene Marker
      L.marker(toLatLng(z.x, z.y, z.map), {
        interactive: false, keyboard: false,
        icon: L.divIcon({ className: '', html: '<span class="lm-zone">' + esc(z.name) + '</span>', iconSize: [0, 0] }),
      }).addTo(zoneLayer);
    });
    updateZoneVisibility();
  }

  function updateZoneVisibility() {
    var z = map.getZoom();
    var on = el('f-zones').checked && z >= 3 && z <= meta.maxZoom - 1;
    el('app').classList.toggle('zones-off', !on);
    el('app').classList.toggle('world-labels-off', z > 4);
    rissStil();   // nah dran nur ein dünner Faden
    // Kontinentnamen wachsen mit der Karte (1 ADT = 4·2^z px), damit sie nichts überdecken – die Plätze rechnet werkzeuge/livemap_world.py
    el('app').style.setProperty('--welt-schrift', Math.max(9, Math.min(44, 0.95 * 4 * Math.pow(2, z))).toFixed(1) + 'px');
    el('app').classList.toggle('nem-far', z < 4); // weit draußen: Nemesis nur als kleine rote Punkte
    el('app').classList.toggle('stadt-klein', z < 1.5);   // sehr weit draußen (Handy): Städte nur als Zahl
  }

  // ---------------------------------------------------------------- Charaktere
  function visible(d) {
    if (d.bot && !el('f-bots').checked) return false;
    if (!d.bot && !el('f-players').checked) return false;
    return onView(d.map, d.x, d.y);
  }

  // ---------------------------------------------------------------- Bots auf Canvas (Messung 29./30.11. im echten Chrome)
  // Jeder Bot war ein eigenes HTML-Element (L.divIcon) mit eigener GPU-Ebene – bei ~1000 Bots auf Live der größte
  // Kostenpunkt der Karte (ohne Figuren durchgehend 120 fps, mit ~1600 Figuren beim Ziehen/Zoomen ~100 fps und Ruckler).
  // Bots sind jetzt Kreise auf EINER Zeichenfläche; Spieler, Geister, Städte usw. bleiben HTML.
  // Die Fläche lässt Mausereignisse durch (pointer-events: none), damit Schiffe, Seewege und deren Tooltips darunter
  // klickbar bleiben – Klick und Zeiger für Bots löst botBei() selbst über die Bildschirmposition.
  var botRenderer = null;
  function istBotPunkt(d) { return d.bot && !d.geist; }
  function botStil(d) {
    var dim = !!highlightGuild && d.guild !== highlightGuild, hl = !!highlightGuild && d.guild === highlightGuild;
    var reise = !!journeys[d.guid];
    return {
      renderer: botRenderer, interactive: false,
      radius: reise ? 6 : 3.5,
      fillColor: classColor(d['class']), fillOpacity: dim ? 0.12 : d.dead ? 0.35 : reise ? 1 : 0.85,
      color: d.combat ? '#c0392b' : hl ? '#e2b04a' : reise ? '#ffffff' : '#000000',
      opacity: dim ? 0.12 : d.combat ? 0.75 : hl || reise ? 0.95 : d.dead ? 0.35 : 0.7,
      weight: d.combat ? 3 : hl ? 2.5 : reise ? 2 : 1,
    };
  }
  // Symbol nach Zustand: HTML-Figur bekommt ein neues Icon, Bot-Kreis einen neuen Stil
  function symbolSetzen(e, d) {
    if (e.m.setIcon) e.m.setIcon(iconFor(d)); else e.m.setStyle(botStil(d));
  }
  // Bot unter einem Bildschirmpunkt (Containerkoordinaten), der nächste innerhalb seines Radius + 4 px
  function botBei(pt) {
    var best = null, bd = Infinity;
    Object.keys(markers).forEach(function (g) {
      var e = markers[g];
      if (e.m.setIcon || !map.hasLayer(e.m)) return;
      var p = map.latLngToContainerPoint(e.m.getLatLng()), dx = p.x - pt.x, dy = p.y - pt.y, d2 = dx * dx + dy * dy;
      var r = e.m.getRadius() + 4;
      if (d2 <= r * r && d2 < bd) { bd = d2; best = e; }
    });
    return best;
  }
  // Läuft gerade ein Zoom (Mausrad, Pinch, Doppelklick/Knopf)? Dann keine Positionen setzen: Kreise auf der Zeichenfläche
  // würden mit der neuen Stufe gerechnet, die Fläche steht aber noch auf der alten (Bots säßen kurz daneben), und
  // HTML-Figuren rissen die CSS-Zoomanimation zurück.
  function zoomLaeuft() {
    return !!(map._animatingZoom || (map.sanfterZoom && map.sanfterZoom._lauf) || (map.touchZoom && map.touchZoom._zooming));
  }

  function iconFor(d) {
    var cls = 'lm ' + (d.geist ? 'lm-ghost' : d.bot ? 'lm-bot' : 'lm-player') + (d.dead ? ' lm-dead' : '') + (d.combat ? ' lm-combat' : '') + (journeys[d.guid] ? ' lm-travel' : '') +
      (highlightGuild && d.guild === highlightGuild ? ' lm-hl' : '');
    var size = d.bot ? 8 : 14;
    var html = (d.geist ? '<div class="lm-dot"></div>' : '<div class="lm-dot" style="background:' + classColor(d['class']) + '"></div>') +
      (d.bot || CFG.embed ? '' : '<span class="lm-label">' + esc(d.name) + '</span>');
    return L.divIcon({ className: cls, html: html, iconSize: [size, size], iconAnchor: [size / 2, size / 2] });
  }

  function naviPopup(d) {
    var r = d.bot && naviRoute(d.guid);
    if (!r) return '';
    return '<br><span class="lm-navi-info">Unterwegs nach ' + esc(regionName(viewMap(r.ziel[0], r.ziel[1], r.ziel[2]))) +
      ' · Abschnitt ' + Math.min(r.abschnitt + 1, r.abschnitte) + ' von ' + r.abschnitte + '<br>' +
      naviZusammenfassung(r).map(esc).join(' → ') + '</span>';
  }

  // ---------------------------------------------------------------- Bot-Fenster: Gedanke, Vorhaben, Erlebtes, Bekannte (Wunsch des Users 30.11.)
  // REST livemap/bot/<guid>: Fakten sofort, ?gedanke=1 danach den KI-Gedanken (Server hält ihn 10 min je Bot, Tageslimit)
  var botInfo = {};        // guid → { …Antwort, zeit, laedt, gedankeLaedt }
  var popupVoll = {};      // guid → true: beim Folgen das volle Fenster statt nur des Namens
  function popupKurz(d) { return following === d.guid && !popupVoll[d.guid]; }
  function popupAuffrischen(g) {
    var e = g && markers[g];
    if (!e || !e.m.isPopupOpen()) return;
    e.m.setPopupContent(popupHtml(e.d));
    if (istBotPunkt(e.d) && !popupKurz(e.d)) botInfoLaden(g);   // z. B. nach „Nicht mehr folgen“: Infos nachladen
  }
  function botInfoLaden(g) {
    var alt = botInfo[g];
    if (alt && (alt.laedt || Date.now() - alt.zeit < 60000)) return;
    botInfo[g] = L.extend({}, alt || {}, { laedt: true, zeit: Date.now() });
    getJson(CFG.data + '/bot/' + g).then(function (j) {
      botInfo[g] = L.extend(j, { zeit: Date.now(), gedanke: alt && alt.gedanke, gedankeLaedt: true,
        // SW-408: vorige Glut und zuletzt gezeigte Breite – Richtung aus dem Vergleich, Balken gleitet vom alten Wert
        glutVor: alt && alt.glut ? alt.glut.wert : alt && alt.glutVor, glutGezeigt: alt && alt.glutGezeigt });
      popupAuffrischen(g);
      return getJson(CFG.data + '/bot/' + g + '?gedanke=1').then(function (k) {
        botInfo[g].gedanke = k.gedanke || botInfo[g].gedanke || null;
        botInfo[g].gedankeLaedt = false;
        popupAuffrischen(g);
      });
    }).catch(function () {
      botInfo[g] = L.extend(botInfo[g] || {}, { laedt: false, gedankeLaedt: false, zeit: Date.now() });
      popupAuffrischen(g);
    });
  }
  // SW-408 Lebensglut: Balken 0–100 in Glutfarbe, Pfeil und bewegte Füllung zeigen, ob sie steigt oder abbrennt.
  // Richtung vom Server (Mahlzeit/Schlaf in den letzten 15 min), beim Nachladen aus dem Vergleich mit dem vorigen Wert.
  // Seitenleiste (Profil): Glut über livemap/bot nachladen – ohne ?gedanke=1, also ohne KI-Aufruf; eigener Zustand je Bot
  var profilGlut = {};     // guid → { glut, glutVor, glutGezeigt, glutAnim, zeit, laedt }
  function profilGlutHtml(g) {
    var b = profilGlut[g] || (profilGlut[g] = {});
    if (!b.laedt && (!b.zeit || Date.now() - b.zeit > 60000)) {
      b.laedt = true;
      getJson(CFG.data + '/bot/' + g).then(function (j) {
        b.glutVor = b.glut ? b.glut.wert : b.glutVor;
        b.glut = j.glut || null;
      }).catch(function () {}).then(function () {
        b.laedt = false;
        b.zeit = Date.now();
        if (profileGuid === g && b.glut) renderProfile();
      });
    }
    return b.glut ? '<div class="pf-sec">Lebensglut</div><div class="pf-glut">' + glutHtml(b) + '</div>' : '';
  }
  // SW-417: eigener (echter) Charakter – die Glut kommt mit livemap/char, nur an den Spieler selbst ausgeliefert
  function eigeneGlutHtml(p) {
    var b = profilGlut[p.guid] || (profilGlut[p.guid] = {});
    if (!b.glut || b.glut.wert !== p.glut.wert) b.glutVor = b.glut ? b.glut.wert : b.glutVor;
    b.glut = p.glut;
    return '<div class="pf-sec">Deine Lebensglut <span class="pf-privat">nur für dich sichtbar</span></div><div class="pf-glut">' + glutHtml(b) + '</div>';
  }
  function glutHtml(b) {
    var g = b.glut, w = Math.max(0, Math.min(100, g.wert | 0)), t = g.trend, grund = g.grund;
    if (b.glutVor != null && Math.abs(w - b.glutVor) >= 1 && (w > b.glutVor ? 1 : -1) !== t) {
      t = w > b.glutVor ? 1 : -1;
      grund = t > 0 ? 'facht wieder an' : 'brennt langsam ab';
    }
    // Das Fenster wird bei jeder Positionsabfrage neu gezeichnet: Gleiten und Flackern laufen über negative Verzögerung
    // weiter statt neu anzufangen
    var jetzt = Date.now();
    if (b.glutGezeigt !== w || !b.glutAnim) {
      b.glutAnim = { von: b.glutGezeigt != null ? b.glutGezeigt : 0, t0: jetzt };
      b.glutGezeigt = w;
    }
    var dauer = t > 0 ? 2.4 : 4;
    var stil = '--von:' + b.glutAnim.von + '%;--bis:' + w + '%;--gleit:' + (-(jetzt - b.glutAnim.t0) / 1000).toFixed(2) + 's;' +
      '--phase:' + (-((jetzt / 1000) % dauer)).toFixed(2) + 's;--dauer:' + dauer + 's';
    var stufe = w < 20 ? 'kalt' : w < 50 ? 'matt' : w < 80 ? 'warm' : 'hell';
    var lage = g.lage_name ? ' · <span style="color:' + esc(g.lage_farbe || 'inherit') + '">' + esc(g.lage_name) + '</span>' : '';
    var titel = 'Lebensglut ' + w + ' von 100 – ' + grund;
    return '<div class="lm-bi-glut"><span class="lm-bi-k">Glut</span>' +
      '<span class="lm-glut lm-glut-' + (t > 0 ? 'auf' : 'ab') + ' lm-glut-' + stufe + '" role="meter" aria-valuemin="0" aria-valuemax="100"' +
      ' aria-valuenow="' + w + '" aria-label="' + esc(titel) + '" title="' + esc(titel) + '">' +
      '<span class="lm-glut-fill" style="' + stil + '"></span></span>' +
      '<b class="lm-glut-zahl">' + w + '</b><span class="lm-glut-pfeil" aria-hidden="true">' + (t > 0 ? '▲' : '▼') + '</span></div>' +
      '<div class="lm-glut-text">' + esc(grund) + (g.seit ? ' <span class="lm-bi-zeit">' + ago(g.seit) + '</span>' : '') + lage +
      (g.bonus ? ' · <span class="lm-glut-bonus' + (w >= 75 ? ' an' : '') + '">' + esc(g.bonus) + '</span>' : '') + '</div>';
  }
  function botInfoHtml(d) {
    var b = botInfo[d.guid];
    if (!b || (b.laedt && !b.name)) return '<div class="lm-bi lm-bi-laedt">Lade, was ' + esc(d.name) + ' gerade umtreibt …</div>';
    var h = b.glut ? glutHtml(b) : '';
    if (b.gedanke) h += '<div class="lm-bi-gedanke">„' + esc(b.gedanke.text) + '“</div>';
    else if (b.gedankeLaedt) h += '<div class="lm-bi-gedanke lm-bi-laedt">denkt nach …</div>';
    // Reiseziel zeigt schon naviPopup ausführlicher; sonst das Vorhaben aus der Schnittstelle
    if (b.vorhaben && !naviRoute(d.guid)) h += '<div><span class="lm-bi-k">Vorhaben</span>' + esc(b.vorhaben) + '</div>';
    // SW-474 Seelenfaden: Stimmung, Absicht des Willens mit Grund, Ziele (features/seelenfaden.php)
    var s = b.seele || {};
    if (s.gemuet) h += '<div class="lm-bi-gemuet"><span class="lm-bi-k">Stimmung</span><span class="lm-sf-punkt lm-sf-st' + ((s.gemuet.stufe | 0) + 2) +
      '" aria-hidden="true"></span>' + esc(s.gemuet.text) + (s.gemuet.anlass ? '<span class="lm-sf-anlass">eben: ' + esc(s.gemuet.anlass) +
      ' <span class="lm-bi-zeit">' + ago(s.gemuet.anlass_ts) + '</span></span>' : '') + '</div>';
    if (s.heute) h += '<div class="lm-bi-heute"><span class="lm-bi-k">Heute</span>' + esc(s.heute.satz.charAt(0).toUpperCase() + s.heute.satz.slice(1)) +
      (s.heute.dauer === 'kurz' ? ' <span class="lm-sf-warum">kurze Runde</span>' : s.heute.dauer === 'lang' ? ' <span class="lm-sf-warum">langer Tag</span>' : '') + '</div>';
    if (s.absicht) h += '<div class="lm-bi-absicht"><span class="lm-bi-k">Gerade</span><b>' + esc(s.absicht.tat) + '</b>' +
      (s.absicht.warum ? '<span class="lm-sf-warum">' + esc(s.absicht.warum) + '</span>' : '') + '</div>';
    (s.ziele || []).forEach(function (z) {
      var pz = Math.max(0, Math.min(100, z.prozent | 0)), erreicht = z.stand === 'erreicht';
      h += '<div class="lm-bi-ziel"><span class="lm-bi-k">' + (erreicht ? 'Erreicht' : z.ebene === 'leben' ? 'Lebensziel' : 'Woche') + '</span>' + esc(z.name) +
        (erreicht ? ' <span class="lm-bi-zeit">' + ago(z.ende) + '</span>' :
          '<span class="lm-sf-balken" title="' + pz + ' %"><i style="width:' + pz + '%"></i></span>') + '</div>';
    });
    // Erlebnisse aus dem Seelenfaden (nach Wichtigkeit) gehen den Feed-Einträgen vor
    var erlebt = s.erlebt && s.erlebt.length ? s.erlebt : b.erlebt;
    if (erlebt && erlebt.length) h += '<div><span class="lm-bi-k">Zuletzt</span>' + erlebt.map(function (e) {
      return esc(e.text) + ' <span class="lm-bi-zeit">' + ago(e.ts) + '</span>';
    }).join('<br>') + '</div>';
    // Meinung über Bekannte: der Grund aus den Bot-Bindungen sichtbar statt nur im Tooltip
    if (b.bekannte && b.bekannte.length) h += '<div class="lm-bi-kennt"><span class="lm-bi-k">Kennt</span>' + b.bekannte.map(function (x) {
      return '<span class="lm-sf-bek"><b>' + esc(x.name) + '</b>' + (x.rivale ? ' <i>(Rivale)</i>' : '') +
        (x.grund ? '<span class="lm-sf-meinung">' + esc(x.grund) + '</span>' : '') + '</span>';
    }).join('') + '</div>';
    if (s.wesen) h += '<div class="lm-bi-wesen">Von Natur aus ' + esc(s.wesen.zuege.length ? s.wesen.zuege.join(', ') : 'ausgeglichen') +
      ' · am wichtigsten: ' + esc(s.wesen.wert) + '</div>';
    if (b.wesen) h += '<div class="lm-bi-wesen">' + esc(b.wesen) + '</div>';
    return h ? '<div class="lm-bi">' + h + '</div>' : '';
  }

  function popupHtml(d) {
    // Beim Folgen nur der Name, damit die Karte frei bleibt (Wunsch des Users 30.11.); ▸ klappt das volle Fenster auf
    if (popupKurz(d)) {
      return '<div class="lm-pop-kurz"><b>' + esc(d.name) + '</b>' +
        '<button type="button" data-pop-mehr="' + d.guid + '" title="Mehr anzeigen">▸</button>' +
        '<button type="button" data-follow="' + d.guid + '" title="Nicht mehr folgen">✕</button></div>';
    }
    var c = CLASS[d['class']] || ['?', '#999'];
    var area = areaName(d.area) || areaName(d.zone);
    var zone = areaName(d.zone);
    if (d.geist) { // Nachtspuk: ruhelose Geister von Karazhan – keine Werte, nur die Erscheinung
      return '<b>' + esc(d.name) + '</b><span class="tag">Geist</span><br><i>Eine ruhelose Seele aus den Krypten von Karazhan.</i>' +
        '<br>' + esc(areaName(d.area) || areaName(d.zone) || '');
    }
    return '<b>' + esc(d.name) + '</b>' + (d.bot ? '<span class="tag">Bot</span>' : '<span class="tag">Spieler</span>') +
      '<br>Stufe ' + d.level + ' ' + esc(RACE[d.race] || '') + ' <span style="color:' + c[1] + '">' + esc(c[0]) + '</span>' +
      (d.guild ? '<br>&lt;' + esc(d.guild) + '&gt;' : '') +
      '<br>' + esc(area) + (zone && zone !== area ? ', ' + esc(zone) : '') +
      '<br>' + (d.dead ? 'Tot' : 'Leben ' + d.hp + ' %') + (d.combat ? ' · im Kampf' : '') +
      (ALLIANCE[d.race] ? ' · Allianz' : ' · Horde') +
      naviPopup(d) +
      (istBotPunkt(d) ? botInfoHtml(d) : '') +
      '<br><button type="button" data-profile="' + d.guid + '">Profil</button> ' +
      (d.bot && srKann('fluestern') ? '<button type="button" data-sw-fl="' + d.guid + '" data-name="' + esc(d.name) + '" title="Im Schankraum-Fenster anflüstern – als dein Hauptcharakter">Flüstern</button> ' : '') +
      (following === d.guid
        ? '<button type="button" data-follow="' + d.guid + '">Nicht mehr folgen</button> <button type="button" data-pop-mehr="' + d.guid + '" title="Nur den Namen zeigen">▾ kleiner</button>'
        : '<button type="button" data-follow="' + d.guid + '">Folgen</button>');
  }

  function punktKey(d) {
    return [d.bot, d['class'], d.dead, d.combat, d.name, highlightGuild === d.guild, !!journeys[d.guid], !!highlightGuild].join('|');
  }

  function render(jump) {
    var seen = {};
    // Tab war im Hintergrund: nicht von alten Orten her nachziehen (laufen die Live-Stände schon wieder, hat posAnwenden das erledigt)
    if (springRender) { springRender = false; if (!posLive()) jump = true; }
    lastData.players.forEach(function (d) {
      seen[d.guid] = true;
      var e = markers[d.guid];
      if (!visible(d)) {
        if (e) { map.removeLayer(e.m); delete markers[d.guid]; }
        return;
      }
      var target = toLatLng(d.x, d.y, d.map);
      if (!e) {
        var m = (istBotPunkt(d) ? L.circleMarker(target, botStil(d))
          : L.marker(target, { icon: iconFor(d), keyboard: false, zIndexOffset: d.bot ? 0 : 1000, interactive: !CFG.embed }))
          .bindPopup(function () { return popupHtml(markers[d.guid] ? markers[d.guid].d : d); }, { autoPan: false });
        m.on('popupopen', function () {
          popupGuid = d.guid; drawNavi();
          if (istBotPunkt(d) && !popupKurz(d)) botInfoLaden(d.guid);
        });
        m.on('popupclose', function () { if (popupGuid === d.guid) { popupGuid = null; drawNavi(); } });
        m.addTo(map);
        markers[d.guid] = { m: m, d: d, from: target, to: target, key: '' };
        e = markers[d.guid];
      } else {
        var pt = pendingTravel[d.guid];
        // SW-688: läuft der Punkt auf seiner Live-Spur, führt die weiter; der volle Stand ändert dann nur Name, Symbol usw.
        if (jump || e.sprung || pt || !posLive()) e.spur = null;
        if (jump) e.m.setLatLng(target);
        e.from = jump ? target : e.m.getLatLng();
        e.to = target;
        e.d = d;
        e.sprung = false;
        if (pt && !jump && (current === WORLD || pt.see)) startJourney(d, e.from, target, pt);
      }
      // !!highlightGuild: Bot-Kreise dunkeln sich selbst ab (HTML-Figuren über .hl-on im CSS)
      var key = punktKey(d);
      if (key !== e.key) { symbolSetzen(e, d); e.key = key; }
      if (e.m.isPopupOpen()) e.m.setPopupContent(popupHtml(d));
    });
    Object.keys(markers).forEach(function (g) {
      if (!seen[g]) { map.removeLayer(markers[g].m); delete markers[g]; }
    });
    pendingTravel = {};
    drawGroups();
    drawTrails();
    drawNavi();
    drawTransporte(false);
    drawKarawanen();
    drawCities();
    drawInstanzen();
    drawNemeses();
    drawLager();
    updateHeat();
    animStart = performance.now();
    if (!animFrame) animFrame = requestAnimationFrame(animate);
    if (following && markers[following]) map.panTo(markers[following].to, { animate: true, duration: CFG.interval / 1000 });
  }

  // Punkte gleiten in einem Takt zur neuen Position. Die Dauer folgt dem gemessenen Abstand zwischen zwei Datenständen,
  // damit die Bewegung bis zum nächsten Stand durchläuft und nicht vorher stehen bleibt.
  var animDauer = CFG.interval, letzteAnkunft = 0;
  // SW-688: Live-Punkte spielen ihre Spur mit festem Abstand hinter dem Server ab (Zeitpunkt rT): zwischen zwei Ständen
  // gleichmäßig, egal ob ein Abruf früher oder später ankommt. Ohne neuen Stand bleibt der Punkt am letzten Ort stehen.
  var SPUR_PUFFER = 300;
  function spurPunkt(spur, rT) {
    while (spur.length > 2 && spur[1].t <= rT) spur.shift();
    var a = spur[0], b = spur[1];
    if (!b || rT >= b.t) return (b || a).ll;
    if (rT <= a.t || a.ll.equals(b.ll)) return a.ll;
    var f = (rT - a.t) / (b.t - a.t);
    return L.latLng(a.ll.lat + (b.ll.lat - a.ll.lat) * f, a.ll.lng + (b.ll.lng - a.ll.lng) * f);
  }
  function animate(now) {
    var t = Math.min(1, (now - animStart) / animDauer);
    var live = posLive(), rT = live ? Date.now() - posVersatz - posTakt - SPUR_PUFFER : 0;
    // Während Leaflets CSS-Zoomanimation (Doppelklick, +/−) keine Positionen setzen: setLatLng rechnet mit der alten
    // Zoomstufe und reißt die Figuren mitten im Übergang zurück. Danach geht es mit dem passenden t weiter.
    if (zoomLaeuft()) { animFrame = requestAnimationFrame(animate); return; }
    // Figuren außerhalb des Sichtfelds springen gleich ans Ziel statt jedes Bild ein Stück (spart ~Hunderte DOM-Schreibvorgänge je Bild)
    var sicht = map._loaded ? map.getBounds().pad(0.15) : null;
    Object.keys(markers).forEach(function (g) {
      var e = markers[g];
      if (journeys[g] || trPassagiere[g]) return; // Reisende fährt stepJourneys bzw. trSchritt
      if (live && e.spur) {
        var ll = sicht && !sicht.contains(e.m.getLatLng()) && !sicht.contains(e.spur[e.spur.length - 1].ll)
          ? e.spur[e.spur.length - 1].ll : spurPunkt(e.spur, rT);
        if (e.m.getLatLng() !== ll) e.m.setLatLng(ll);
        return;
      }
      if (e.from.equals(e.to)) return;
      if (sicht && !sicht.contains(e.from) && !sicht.contains(e.to)) { if (e.m.getLatLng() !== e.to) e.m.setLatLng(e.to); return; }
      e.m.setLatLng(L.latLng(e.from.lat + (e.to.lat - e.from.lat) * t, e.from.lng + (e.to.lng - e.from.lng) * t));
    });
    trSchritt(t);
    animFrame = t < 1 || live ? requestAnimationFrame(animate) : 0;
  }

  // Linien zum Gruppenanführer, nur für Gruppen mit echten Spielern
  function drawGroups() {
    groupLayer.clearLayers();
    if (!el('f-groups').checked) return;
    var byGuid = {}, withPlayer = {};
    lastData.players.forEach(function (d) {
      byGuid[d.guid] = d;
      if (d.leader && !d.bot) withPlayer[d.leader] = true;
    });
    lastData.players.forEach(function (d) {
      var l = byGuid[d.leader];
      if (!d.leader || d.leader === d.guid || !l || !withPlayer[d.leader]) return;
      if (!onView(d.map, d.x, d.y) || !onView(l.map, l.x, l.y)) return;
      L.polyline([toLatLng(d.x, d.y, d.map), toLatLng(l.x, l.y, l.map)], {
        color: '#e2b04a', weight: 1.5, opacity: 0.6, dashArray: '4 4', interactive: false,
      }).addTo(groupLayer);
    });
  }

  // ---------------------------------------------------------------- Spuren
  function recordTrails() {
    var alive = {};
    lastData.players.forEach(function (d) {
      alive[d.guid] = true;
      var t = trails[d.guid] || (trails[d.guid] = []);
      var last = t[t.length - 1];
      if (last) {
        // Reise zwischen zwei Kontinenten der Weltansicht: nur echte Wege (Schiff, Zeppelin, Dunkles Portal).
        // Teleports (Ruhestein, Magierportale, Bot-Teleports) beginnen und enden nicht an deren Übergangspunkten.
        // Seit SW-11 zuerst die Seewege: Kartenwechsel mitten auf einer Überfahrt → Reise entlang des echten Kurses.
        var r0 = worldRegion(last[2], last[0], last[1]), r1 = worldRegion(d.map, d.x, d.y);
        var see = last[2] !== d.map ? matchSeeweg(last, d) : null;
        var via = see ? { see: see, name: SEE_ART[see.linie.art] + ' ' + see.linie.name }
          : r0 !== null && r1 !== null && r0 !== r1 ? matchRoute(last, d) : null;
        if (via) pendingTravel[d.guid] = via;
        if (via && r0 !== null && r1 !== null && r0 !== r1) {
          travelLog.unshift({ guid: d.guid, name: d.name, cls: d['class'], bot: d.bot, from: r0, to: r1, via: via.name, ts: Date.now() / 1000 });
          if (travelLog.length > 30) travelLog.length = 30;
        }
      }
      if (last && last[2] !== d.map) t.length = 0; // Kartenwechsel: neue Spur
      if (!last || last[2] !== d.map || Math.abs(last[0] - d.x) + Math.abs(last[1] - d.y) > 1) t.push([d.x, d.y, d.map]);
      if (t.length > TRAIL_POINTS) t.splice(0, t.length - TRAIL_POINTS);
    });
    Object.keys(trails).forEach(function (g) { if (!alive[g]) delete trails[g]; });
  }

  // Spuren für echte Spieler (Filter) sowie den gefolgten und den im Profil gezeigten Charakter
  function drawTrails() {
    trailLayer.clearLayers();
    var show = {};
    if (el('f-trails').checked) lastData.players.forEach(function (d) { if (!d.bot) show[d.guid] = d; });
    lastData.players.forEach(function (d) { if (d.guid === following || d.guid === profileGuid) show[d.guid] = d; });
    Object.keys(show).forEach(function (g) {
      var d = show[g], t = trails[g];
      if (!t || t.length < 2 || !onView(d.map, d.x, d.y)) return;
      L.polyline(t.map(function (p) { return toLatLng(p[0], p[1], p[2]); }), {
        color: classColor(d['class']), weight: 2.5, opacity: 0.75, interactive: false, lineJoin: 'round',
      }).addTo(trailLayer);
    });
  }

  // ---------------------------------------------------------------- Städte, Belagerungen, Nemesis, Dichte
  function cityById(id) {
    for (var i = 0; i < CITIES.length; i++) if (CITIES[i].id === id) return CITIES[i];
    return null;
  }

  function sieges() {
    return (lastData.events || []).filter(function (e) { return e.type === 'siege'; });
  }

  // Wer gerade in welcher Hauptstadt ist (Stadtleben der Bots); zählt, was der Betrachter sehen darf
  function cityCounts() {
    var cnt = {};
    CITIES.forEach(function (c) { cnt[c.id] = 0; });
    lastData.players.forEach(function (d) {
      CITIES.forEach(function (c) { if (d.zone === c.zone) cnt[c.id]++; });
    });
    return cnt;
  }

  // Stadt-Marken bleiben stehen und werden nur angepasst: neu anlegen schloss alle 2 s ein offenes Infofenster
  var stadtMarken = {};
  function drawCities() {
    var an = el('f-cities').checked, cnt = an ? cityCounts() : {}, da = {};
    if (an) CITIES.forEach(function (c) {
      if (!onView(c.map, c.x, c.y)) return;
      var sg = sieges().filter(function (e) { return e.city === c.id; })[0];
      if (CFG.embed && !sg) return;
      var ll = toLatLng(c.x, c.y, c.map), sm = stadtMarken[c.id];
      da[c.id] = true;
      if (!sm) sm = stadtMarken[c.id] = {};
      if (sg && !sm.alarm) sm.alarm = L.circleMarker(ll, { radius: 46, className: 'lm-alarm-zone', interactive: false }).addTo(cityLayer);
      if (!sg && sm.alarm) { cityLayer.removeLayer(sm.alarm); sm.alarm = null; }
      var html = '<div class="lm-city' + (sg ? ' lm-siege' : '') + (c.a ? ' lm-alliance' : ' lm-horde') + '">' +
        '<span class="lm-city-name">' + esc(c.name) + '</span><span class="lm-city-n">' + cnt[c.id] + '</span>' +
        (sg ? '<span class="lm-city-siege">⚔ ' + (sg.cinematic ? 'Belagerung beginnt' :
          'Belagerung' + (sg.remaining ? ' · noch ' + Math.ceil(sg.remaining / 60) + ' min' : '')) + '</span>' : '') +
        '</div>';
      if (!sm.m) {
        sm.html = html;
        sm.m = L.marker(ll, { keyboard: false, zIndexOffset: 2000, interactive: !CFG.embed,
          icon: L.divIcon({ className: 'lm-city-icon', html: html, iconSize: [0, 0] }) })
          .bindPopup(function () { return cityPopup(c); }, { autoPan: false }).addTo(cityLayer);
      }
      if (sm.html !== html) { sm.html = html; sm.m.setIcon(L.divIcon({ className: 'lm-city-icon', html: html, iconSize: [0, 0] })); }
      if (sm.m.isPopupOpen()) sm.m.setPopupContent(cityPopup(c));
    });
    Object.keys(stadtMarken).forEach(function (k) {
      if (da[k]) return;
      var sm = stadtMarken[k];
      if (sm.m) cityLayer.removeLayer(sm.m);
      if (sm.alarm) cityLayer.removeLayer(sm.alarm);
      delete stadtMarken[k];
    });
  }

  // ---------------------------------------------------------------- Instanzen, Schlachtfelder, Arenen (SW-198)
  // Wer in einer Instanz ist, steht auf keiner Kartenansicht. Am Eingang in der Welt zeigt ein Portal-Abzeichen, wie viele
  // drin sind (nur wenn jemand drin ist); ein Klick nennt sie. Eingänge: eingaenge.json aus werkzeuge/livemap_eingaenge.py.
  var INST_ART = {
    dungeon: { name: 'Dungeon', farbe: '#9b6bd6' }, raid: { name: 'Schlachtzug', farbe: '#e67e22' },
    schlachtfeld: { name: 'Schlachtfeld', farbe: '#d9534f' }, arena: { name: 'Arena', farbe: '#e2b04a' },
  };
  var INST_UNGEFAEHR = { 566: 'Area 52', 607: 'Küste der Drachenöde', 628: 'Küste der Eiskrone' };   // ohne Portal in der Welt
  function instanzBelegung() {
    var b = {};
    lastData.players.forEach(function (d) {
      if (d.geist || !EINGANG[d.map]) return;
      (b[d.map] = b[d.map] || []).push(d);
    });
    return b;
  }
  function portalSymbol(farbe) {
    return '<svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true">' +
      '<ellipse cx="8" cy="8" rx="5.2" ry="6.6" fill="none" stroke="' + farbe + '" stroke-width="2"/>' +
      '<ellipse cx="8" cy="8" rx="2.4" ry="3.6" fill="' + farbe + '" opacity=".55"/></svg>';
  }
  // Abzeichen bleiben stehen und werden nur angepasst (die Daten kommen alle 2 s – neu anlegen schlösse offene Popups)
  var instMarker = {};
  function drawInstanzen() {
    if (!instLayer) return;
    var an = !CFG.embed && el('f-instanzen') && el('f-instanzen').checked;
    var bel = an ? instanzBelegung() : {}, da = {};
    Object.keys(bel).forEach(function (id) {
      var e = EINGANG[id], drin = bel[id];
      if (!onView(e.map, e.x, e.y)) return;
      da[id] = true;
      var art = INST_ART[e.art] || INST_ART.dungeon;
      var spieler = drin.filter(function (d) { return !d.bot; }).length;
      var html = '<div class="lm-inst lm-inst-' + e.art + (spieler ? ' lm-inst-spieler' : '') + '" title="' + esc(e.name) + '">' +
        portalSymbol(art.farbe) + '<span class="lm-inst-n">' + drin.length + '</span></div>';
      var ll = toLatLng(e.x, e.y, e.map), m = instMarker[id];
      if (!m) {
        m = instMarker[id] = L.marker(ll, {
          keyboard: false, zIndexOffset: 1500,
          icon: L.divIcon({ className: 'lm-inst-icon', html: html, iconSize: [0, 0] }),
        }).bindPopup(function () { return instanzPopup(Number(id)); }, { autoPan: false, maxWidth: 440 }).addTo(instLayer);
        m.html = html;
        return;
      }
      if (!m.getLatLng().equals(ll)) m.setLatLng(ll);
      if (m.html !== html) {
        m.html = html;
        m.setIcon(L.divIcon({ className: 'lm-inst-icon', html: html, iconSize: [0, 0] }));
        if (m.isPopupOpen()) m.setPopupContent(instanzPopup(Number(id)));
      }
    });
    Object.keys(instMarker).forEach(function (id) {
      if (!da[id]) { instLayer.removeLayer(instMarker[id]); delete instMarker[id]; }
    });
  }
  function instanzPopup(id) {
    var e = EINGANG[id], drin = (instanzBelegung()[id] || []).slice();
    var art = INST_ART[e.art] || INST_ART.dungeon;
    drin.sort(function (a, b) { return (a.bot - b.bot) || (b.level - a.level) || a.name.localeCompare(b.name); });
    var html = '<b>' + esc(e.name) + '</b><span class="tag">' + art.name + '</span>';
    if (INST_UNGEFAEHR[id]) html += '<br><span class="lm-inst-hinweis">Ohne Portal in der Welt – angezeigt bei ' + INST_UNGEFAEHR[id] + '</span>';
    var a = drin.filter(function (d) { return ALLIANCE[d.race]; }).length;
    html += '<br>' + drin.length + (drin.length === 1 ? ' Charakter' : ' Charaktere') + ' drinnen' +
      (e.art === 'schlachtfeld' || e.art === 'arena' ? ' · <span style="color:#6fa8ff">' + a + ' Allianz</span> · <span style="color:#ff7a6a">' + (drin.length - a) + ' Horde</span>' : '');
    var felder = (e.art === 'schlachtfeld' || e.art === 'arena') ? (lastData.bg || []).filter(function (f) { return f.m === Number(id); }) : [];
    if (felder.length) {   // SW-694: Status, Zeit, Spielstand und Werte je Figur aus der Welt (jede Sekunde)
      var nachGuid = {};
      drin.forEach(function (d) { nachGuid[d.guid] = d; });
      felder.forEach(function (f, i) { html += feldHtml(f, nachGuid, felder.length > 1 ? i + 1 : 0, e.art === 'arena'); });
      return html;
    }
    html += '<br><span style="font-size:12px">' + drin.slice(0, 25).map(function (d) {
      return '<span style="color:' + classColor(d['class']) + '">' + esc(d.name) + '</span>' +
        '<span class="lm-inst-stufe"> ' + d.level + (d.bot ? '' : ' · Spieler') + '</span>';
    }).join(', ') + (drin.length > 25 ? ' …' : '') + '</span>';
    return html;
  }
  // SW-694: ein laufendes Schlachtfeld bzw. eine Arena – {m, i, ar, s, ab, l, r, e, pa, ph, px, w, sp: [[guid, team, kb, tode, hk, schaden, heilung]]}
  function dauerText(ms) {
    var s = Math.max(0, Math.round(ms / 1000));
    return s < 60 ? s + ' s' : s < 600 ? Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2) + ' min' : Math.round(s / 60) + ' min';
  }
  function feldHtml(f, nachGuid, runde, arena) {
    var h = '<div class="lm-bg">' + (runde ? '<div class="lm-bg-runde">' + (arena ? 'Kampf ' : 'Runde ') + runde + '</div>' : '');
    var stand = f.s === 2 ? 'Vorbereitung · Start in ' + dauerText(f.ab)
      : f.s === 3 ? 'Läuft seit ' + dauerText(f.l) + (f.r >= 0 ? ' · noch ' + dauerText(f.r) : '')
      : f.s === 4 ? (f.w === 'A' ? '<span class="lm-bg-a">Die Allianz hat gewonnen</span>' : f.w === 'H' ? '<span class="lm-bg-h">Die Horde hat gewonnen</span>'
        : 'Unentschieden') + ' · schließt in ' + dauerText(f.e) : 'Wartet auf Spieler';
    h += '<div class="lm-bg-status">' + stand + '</div>';
    var seiten = [[], []], kb = [0, 0], leben = [0, 0];
    (f.sp || []).forEach(function (w) {
      var d = nachGuid[w[0]];
      if (!d) return;
      seiten[w[1]].push({ d: d, kb: w[2], tode: w[3], hk: w[4] });
      kb[w[1]] += w[2];
      if (!d.dead) leben[w[1]]++;
    });
    if (f.px > 0 && f.pa >= 0) {
      var was = f.px === 3 ? 'Flaggen' : f.m === 529 ? 'Ressourcen' : 'Punkte';
      h += '<div class="lm-bg-stand"><span class="lm-bg-a">' + f.pa + '</span> : <span class="lm-bg-h">' + f.ph + '</span>' +
        '<small> ' + was + ' von ' + f.px + '</small></div>';
    } else if (arena && f.s === 3) {
      h += '<div class="lm-bg-stand"><span class="lm-bg-a">' + leben[0] + '</span> : <span class="lm-bg-h">' + leben[1] + '</span><small> stehen noch</small></div>';
    }
    h += '<div class="lm-bg-seiten">';
    [0, 1].forEach(function (t) {
      var l = seiten[t].sort(function (a, b) { return (b.kb - a.kb) || (a.tode - b.tode) || (b.d.level - a.d.level); });
      h += '<div><div class="lm-bg-kopf ' + (t ? 'lm-bg-h' : 'lm-bg-a') + '">' + (t ? 'Horde' : 'Allianz') + ' · ' + l.length +
        '<small> · ' + kb[t] + ' Todesstöße</small></div>' +
        l.slice(0, 15).map(function (x) {
          return '<div class="lm-bg-zeile' + (x.d.dead ? ' lm-bg-tot' : '') + '"><span style="color:' + classColor(x.d['class']) + '">' + esc(x.d.name) +
            '</span> <span class="lm-inst-stufe">' + x.d.level + (x.d.bot ? '' : ' · Spieler') + '</span><span class="lm-bg-wert" title="Todesstöße / Tode">' +
            x.kb + ' / ' + x.tode + '</span></div>';
        }).join('') + (l.length > 15 ? '<div class="lm-inst-stufe">… und ' + (l.length - 15) + ' weitere</div>' : '') + '</div>';
    });
    return h + '</div><div class="lm-bg-fuss">Todesstöße / Tode je Figur</div></div>';
  }

  // Liste „In Instanzen“: Klick führt zum Eingang und öffnet dessen Übersicht
  function zeigeEingang(d) {
    var e = EINGANG[d.map];
    if (!e || !instLayer) return false;
    if (!onView(e.map, e.x, e.y) && continent(viewMap(e.map, e.x, e.y))) showContinent(viewMap(e.map, e.x, e.y), true);
    if (el('f-instanzen') && !el('f-instanzen').checked) { el('f-instanzen').checked = true; }
    drawInstanzen();
    map.setView(toLatLng(e.x, e.y, e.map), Math.max(map.getZoom(), meta.maxZoom - 2));
    if (instMarker[d.map]) instMarker[d.map].openPopup();
    return true;
  }

  // SW-758/759: Schankraum-Fenster der Website (Elternseite, gleiche Herkunft) – Flüstern an Bots, Gebietschat
  function sr() {
    try { var s = window.parent !== window && window.parent.SwSchankraum; return s && s.kann ? s : null; } catch (e) { return null; }
  }
  function srKann(was) { var s = sr(); return !!(s && s.kann()[was]); }

  function cityPopup(c) {
    var sg = sieges().filter(function (e) { return e.city === c.id; })[0];
    var here = lastData.players.filter(function (d) { return d.zone === c.zone; });
    var html = '<b>' + esc(c.name) + '</b><span class="tag">' + (c.a ? 'Allianz' : 'Horde') + '</span>';
    if (sg) {
      html += '<br><span style="color:#ff8a7a">⚔ ' + (sg.cinematic ? 'Die Belagerung beginnt.' : 'Wird belagert') +
        (sg.remaining ? ', noch ' + Math.ceil(sg.remaining / 60) + ' min' : '') + '</span>' +
        '<br>Angreifer: ' + sg.attackers + (sg.attackerBots ? ' + ' + sg.attackerBots + ' Bots' : '') +
        ' · Verteidiger: ' + sg.defenders + (sg.defenderBots ? ' + ' + sg.defenderBots + ' Bots' : '');
    }
    html += '<br>' + here.length + ' Charaktere in der Stadt';
    if (srKann('gebiet')) html += '<br><button type="button" data-sw-gebiet="' + c.zone + '" data-name="' + esc(c.name) + '" title="Allgemein – ' + esc(c.name) + ' im Schankraum-Fenster lesen und schreiben">Stadtchat</button>';
    if (here.length) {
      html += '<br><span style="font-size:12px">' + here.slice(0, 12).map(function (d) {
        return '<span style="color:' + classColor(d['class']) + '">' + esc(d.name) + '</span>';
      }).join(', ') + (here.length > 12 ? ' …' : '') + '</span>';
    }
    return html;
  }

  // Ort aus ?ort=map,x,y,Beschriftung anfliegen und markieren (z. B. letzter bekannter Ort eines Erzfeinds)
  function flyToOrt(spec) {
    var p = spec.split(',');
    var mapId = Number(p[0]), x = Number(p[1]), y = Number(p[2]);
    var label = p.slice(3).join(',').slice(0, 60);
    if (!isFinite(mapId) || !isFinite(x) || !isFinite(y) || !continent(mapId)) return;
    setFollow(null);
    var ziel = viewMap(mapId, x, y);   // Azurmythos/Quel'Thalas (Karte 530) liegen auf Kalimdor bzw. den Königreichen
    if (!onView(mapId, x, y) && (ziel === GMI || continent(ziel))) showContinent(ziel, true);
    var ll = toLatLng(x, y, mapId);
    L.marker(ll, { keyboard: false, interactive: false, zIndexOffset: 3000,
      icon: L.divIcon({ className: '', html: '<div class="lm-ort"><span class="lm-ort-ring"></span>' + (label ? '<b>' + esc(label) + '</b>' : '') + '</div>',
        iconSize: [0, 0] }) }).addTo(map);
    map.setView(ll, meta.maxZoom - 1);
  }

  function flyToCity(id) {
    var c = cityById(id);
    if (!c || !continent(c.map)) return;
    setFollow(null);
    if (!onView(c.map, c.x, c.y)) showContinent(viewMap(c.map, c.x, c.y), true);
    map.setView(toLatLng(c.x, c.y, c.map), meta.maxZoom - 1);
  }

  // Nemesis-Marken bleiben stehen und werden nur verschoben: neu anlegen (clearLayers) schloss alle 2 s ein offenes Infofenster
  var nemMarken = {};
  function nemPopup(n) {
    var ago = n.seen ? Math.max(0, Math.round((Date.now() / 1000 - n.seen) / 60)) : null;
    return '<b>' + esc(n.name) + '</b><span class="tag">Nemesis · Rang ' + n.rank + '</span>' +
      (n.affixes.length ? '<br>' + esc(n.affixes.join(', ')) : '') +
      '<br>' + esc(areaName(n.zone)) +
      (n.target ? '<br>Jagt: <b style="font-size:13px">' + esc(n.target) + '</b>' : '') +
      (ago !== null ? '<br><span style="font-size:12px">zuletzt gesehen vor ' + (ago < 60 ? ago + ' min' : Math.round(ago / 60) + ' Std') + '</span>' : '');
  }
  function drawNemeses() {
    var an = !CFG.embed && el('f-nemesis').checked, da = {};
    if (an) (lastData.nemeses || []).forEach(function (n) {
      if (!onView(n.map, n.x, n.y)) return;
      var k = (n.guid || n.id || n.name) + '|' + n.map, m = nemMarken[k], ll = toLatLng(n.x, n.y, n.map);
      da[k] = true;
      if (m) {
        m.nem = n;
        if (!m.getLatLng().equals(ll)) m.setLatLng(ll);
        if (m.isPopupOpen()) m.setPopupContent(nemPopup(n));
        return;
      }
      m = nemMarken[k] = L.marker(ll, {
        keyboard: false, zIndexOffset: 1500,
        icon: L.divIcon({ className: '', html: '<div class="lm-nemesis" title="Nemesis">☠</div>', iconSize: [22, 22], iconAnchor: [11, 11] }),
      });
      m.nem = n;
      m.bindPopup(function () { return nemPopup(m.nem); }, { autoPan: false }).addTo(nemesisLayer);
    });
    Object.keys(nemMarken).forEach(function (k) {
      if (!da[k]) { nemesisLayer.removeLayer(nemMarken[k]); delete nemMarken[k]; }
    });
  }

  // SW-400 Lebensglut: Lagerfeuer-Piktogramm (gekreuzte Scheite, Flamme)
  function lagerSymbol(px) {
    return '<svg viewBox="0 0 24 24" width="' + px + '" height="' + px + '" aria-hidden="true"><g stroke="#1d0f06" stroke-width="1"><rect x="2.5" y="17.2" width="19" height="3.8" rx="1.9" fill="#8a5a2b" transform="rotate(-16 12 19.1)"/><rect x="2.5" y="17.2" width="19" height="3.8" rx="1.9" fill="#a06a35" transform="rotate(16 12 19.1)"/></g><path d="M12 1.5C14.2 5.6 18.2 7.8 17.4 12.8 17 16.4 14.6 18.3 12 18.3S7 16.4 6.6 12.9C6.2 9.9 8.6 8.7 9.3 5.8 10.6 7.6 10.9 8.8 11.6 9.8 12.4 7 11.4 4.4 12 1.5Z" fill="#e8590c" stroke="#3b1d0a" stroke-width=".9" stroke-linejoin="round"/><path d="M12 8.6C13.7 10.8 15.2 12.4 14.8 14.8 14.5 16.5 13.3 17.3 12 17.3S9.6 16.4 9.3 14.9C9 13.4 10.2 12.5 10.8 11.3 11.3 12.3 11.7 12.6 12 12.9 12.4 11.6 12.3 10.2 12 8.6Z" fill="#fbbf24"/><ellipse cx="12" cy="15.4" rx="1.4" ry="1.7" fill="#fff3c4"/></svg>';
  }

  // ---------------------------------------------------------------- Navi-Brennpunkte (SW-612, nur GMs)
  // REST livemap/navi-brand: kanten = [[x1, y1, x2, y2, Durchgänge, Hänger, Zeit/Schätzung], …] aus dem Navi-Gedächtnis
  // (SW-611). Rot = Bots bleiben dort hängen (je höher die Quote, desto breiter), orange = sie brauchen viel länger als
  // geschätzt. Zeigt, wo das Wegenetz Lücken hat. Alle Karten holen (Quel'Thalas/Azurmythos liegen auf 530), 5 min merken.
  var brandLayer = null, brandGm = false, brandCache = {}, brandStand = 0, brandSig = '';
  function brandHole(m) {
    var c = brandCache[m];
    if (c && Date.now() - c.t < 5 * 60 * 1000) return c.p;
    var p = getJson(CFG.data + '/navi-brand?map=' + m).catch(function () { return { kanten: [], t: 0 }; });
    brandCache[m] = { t: Date.now(), p: p };
    return p;
  }
  function drawBrand() {
    if (!brandLayer) return;
    var stand = ++brandStand;
    var an = !CFG.embed && brandGm && el('f-brand') && el('f-brand').checked && current !== null && current !== GMI;
    if (!an) { brandLayer.clearLayers(); brandSig = ''; return; }
    Promise.all([0, 1, 530, 571].map(function (m) { return brandHole(m).then(function (j) { return [m, j]; }); })).then(function (res) {
      if (stand !== brandStand) return;
      var sig = current + '|' + res.map(function (r) { return r[1].t || 0; }).join(',');
      if (sig === brandSig) return;   // nur verschoben
      brandSig = sig;
      brandLayer.clearLayers();
      res.forEach(function (r) {
        var m = r[0];
        (r[1].kanten || []).forEach(function (k) {
          if (!onView(m, k[0], k[1])) return;
          var quote = k[4] > 0 ? Math.min(1, k[5] / k[4]) : 0, haengt = k[5] >= 1;
          L.polyline([toLatLng(k[0], k[1], m), toLatLng(k[2], k[3], m)], {
            color: haengt ? '#d1121b' : '#e8890c', weight: haengt ? 3 + 5 * quote : 3, opacity: 0.85, lineCap: 'round',
          }).bindTooltip('<b>Navi-Brennpunkt</b><br>' + k[4].toFixed(1) + ' Durchgänge, ' + k[5].toFixed(1) + ' Hänger (' +
            Math.round(quote * 100) + ' %)' + (k[6] ? '<br>Reisezeit ×' + k[6].toFixed(1) + ' der Schätzung' : '') +
            '<br><small>Karte ' + m + ': ' + k[0] + ', ' + k[1] + ' → ' + k[2] + ', ' + k[3] + '</small>', { sticky: true })
            .addTo(brandLayer);
        });
      });
    });
  }

  // SW-400 Lebensglut: Lagerfeuer der Landstreicher (der Server liefert sie nur Angemeldeten)
  // Lager-Marken bleiben stehen (wie Nemesis): neu anlegen schloss alle 2 s ein offenes Infofenster
  var lagerMarken = {};
  function lagerPopup(l) {
    var teile = [];
    if (l.sitzt) teile.push(l.sitzt + ' am Feuer');
    if (l.schlaeft) teile.push(l.schlaeft + ' schlafen hier');
    if (l.unterwegs) teile.push(l.unterwegs + ' unterwegs hierher');
    var hier = (l.sitzt || 0) + (l.schlaeft || 0);
    return '<b>' + (l.feuer === false ? 'Schlafplatz unter freiem Himmel' : 'Landstreicher-Lager') + '</b><span class="tag">' + l.n + ' Landstreicher</span>' +
      '<br>' + esc(areaName(l.zone)) + (teile.length ? '<br>' + esc(teile.join(' · ')) : '') +
      (l.namen.length ? '<br>Hier: ' + l.namen.map(esc).join(', ') + (hier > l.namen.length ? ' …' : '') : '') +
      (l.zu && l.zu.length ? '<br>Auf dem Weg: ' + l.zu.map(esc).join(', ') + ((l.unterwegs || 0) > l.zu.length ? ' …' : '') : '') +
      '<br><a href="/lebensglut/" target="_top" style="font-size:12px">Lebensglut – wie es den Bewohnern geht</a>';
  }
  function drawLager() {
    if (!lagerLayer) return;
    var lbl = el('f-lager-l');
    if (lbl) lbl.hidden = CFG.embed || !lastData.lager;
    if (el('lm-leg-lager')) el('lm-leg-lager').hidden = CFG.embed || !lastData.lager;
    var an = !CFG.embed && lastData.lager && el('f-lager') && el('f-lager').checked, da = {};
    if (an) lastData.lager.forEach(function (l) {
      if (!onView(l.map, l.x, l.y)) return;
      var k = l.map + '|' + Math.round(l.x) + '|' + Math.round(l.y), m = lagerMarken[k];
      // SW-563: auch Schlafende und wer hinzieht; ein Lager, zu dem nur jemand unterwegs ist, steht blasser da
      var html = '<div class="lm-lager' + ((l.sitzt || 0) + (l.schlaeft || 0) ? '' : ' lm-lager-leer') + (l.feuer === false ? ' lm-lager-frei' : '') + '" title="' + (l.feuer === false ? 'Schlafplatz unter freiem Himmel' : 'Landstreicher-Lager') + '">' + lagerSymbol(24) + (l.n > 1 ? '<b>' + l.n + '</b>' : '') + '</div>';
      da[k] = true;
      if (!m) {
        m = lagerMarken[k] = L.marker(toLatLng(l.x, l.y, l.map), { keyboard: false, zIndexOffset: 1400,
          icon: L.divIcon({ className: '', html: html, iconSize: [24, 24], iconAnchor: [12, 18] }) });
        m.html = html;
        m.bindPopup(function () { return lagerPopup(m.lager); }, { autoPan: false }).addTo(lagerLayer);
      }
      m.lager = l;
      if (m.html !== html) { m.html = html; m.setIcon(L.divIcon({ className: '', html: html, iconSize: [24, 24], iconAnchor: [12, 18] })); }
      if (m.isPopupOpen()) m.setPopupContent(lagerPopup(l));
    });
    Object.keys(lagerMarken).forEach(function (k) {
      if (!da[k]) { lagerLayer.removeLayer(lagerMarken[k]); delete lagerMarken[k]; }
    });
  }

  function updateHeat() {
    if (!heatLayer) return;
    var on = el('f-heat').checked;
    if (on && !map.hasLayer(heatLayer)) heatLayer.addTo(map);
    if (!on && map.hasLayer(heatLayer)) map.removeLayer(heatLayer);
    if (!on) return;
    heatLayer.setLatLngs(lastData.players.filter(function (d) { return onView(d.map, d.x, d.y); })
      .map(function (d) { return toLatLng(d.x, d.y, d.map); }));
  }

  // ---------------------------------------------------------------- Seitenleiste: Liste
  function setFollow(guid) {
    var vorher = following;
    following = guid ? Number(guid) : null;
    if (following) popupVoll[following] = false;   // beim Folgen erst einmal nur der Name
    if (vorher && vorher !== following) popupAuffrischen(vorher);
    popupAuffrischen(following);
    var d = following && lastData.players.find(function (p) { return p.guid === following; });
    if (d && !continent(viewMap(d.map, d.x, d.y)) && d.map !== 369 && d.map !== ENKLAVE && zeigeEingang(d)) {
      /* SW-198: in einer Instanz – Eingang gezeigt */
    } else if (d) {
      if (!onView(d.map, d.x, d.y) && continent(viewMap(d.map, d.x, d.y))) showContinent(viewMap(d.map, d.x, d.y), true);
      map.setView(toLatLng(d.x, d.y, d.map), Math.max(map.getZoom(), meta.maxZoom - 1));
      if (markers[d.guid]) markers[d.guid].m.openPopup();
    }
    drawTrails();
    drawNavi();
    renderList();
  }

  function renderSummary() {
    var players = lastData.players;
    var counts = {};
    players.forEach(function (d) { var k = viewMap(d.map, d.x, d.y); counts[k] = (counts[k] || 0) + 1; });
    var inWorld = world ? players.filter(function (d) { return world.place[String(d.map === ENKLAVE ? 0 : d.map)]; }).length : 0;
    document.querySelectorAll('#continents button[data-map]').forEach(function (b) {
      b.querySelector('.n').textContent = Number(b.dataset.map) === WORLD ? inWorld : counts[b.dataset.map] || 0;
    });
    var real = players.filter(function (d) { return !d.bot && !d.geist; }).length;
    var geister = players.filter(function (d) { return d.geist; }).length;
    // „0 Spieler“ schreckt ab (nachts fast immer so): echte Spieler nur nennen, wenn welche da sind
    var sum = (real ? '<strong>' + real + '</strong> Spieler · ' : '') + '<strong>' + (players.length - real - geister) + '</strong> Bots online' +
      (geister ? ' · <strong>' + geister + '</strong> ' + (geister === 1 ? 'Geist' : 'Geister') + ' spuken' : '');
    if (lastData.hidden) {
      sum += '<span class="hint">' + lastData.hidden + ' Spieler online – ihre Positionen siehst du nach dem Anmelden.</span>';
    }
    sieges().forEach(function (e) {
      var c = cityById(e.city);
      sum += '<button type="button" class="siege-banner" data-city="' + e.city + '">⚔ ' +
        esc(c ? c.name : e.name) + (e.cinematic ? ': Belagerung beginnt' : ': wird belagert') +
        (e.remaining ? ' · noch ' + Math.ceil(e.remaining / 60) + ' min' : '') + '</button>';
    });
    el('summary').innerHTML = sum;
    renderAlarm();
  }

  function renderAlarm() {
    var box = el('lm-alarm');
    if (!box) {
      box = document.createElement('div');
      box.id = 'lm-alarm';
      el('map').appendChild(box);
      L.DomEvent.disableClickPropagation(box);
      box.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-city]');
        if (b && !CFG.embed) flyToCity(Number(b.dataset.city));
        else if (b) window.open(CFG.open + '?stadt=' + b.dataset.city, '_top');
      });
    }
    box.innerHTML = sieges().map(function (e) {
      var c = cityById(e.city);
      return '<button type="button" data-city="' + e.city + '"><b>Alarm</b> ' + esc(c ? c.name : e.name) +
        (e.cinematic ? ': Feinde rücken an!' : ' wird belagert') +
        (e.remaining ? ' · noch ' + Math.ceil(e.remaining / 60) + ' min' : '') + '</button>';
    }).join('');
    box.hidden = !box.innerHTML;
  }

  function renderList() {
    renderSummary();
    var q = el('search').value.trim().toLowerCase();
    var players = lastData.players;
    var real = players.filter(function (d) { return !d.bot && !d.geist; });
    var match = function (d) { return !q || d.name.toLowerCase().indexOf(q) !== -1; };
    var item = function (d) {
      var where = continent(d.map) ? areaName(d.zone) : (meta.maps[String(d.map)] || 'Karte ' + d.map);
      return '<button type="button" data-guid="' + d.guid + '"' + (following === d.guid ? ' class="following"' : '') + '>' +
        '<span class="swatch" style="background:' + classColor(d['class']) + '"></span><span class="name">' + esc(d.name) + '</span>' +
        '<span class="meta">' + d.level + ' · ' + esc(where) + '</span></button>';
    };
    var html = '';
    var shownReal = real.filter(match);
    if (real.length || lastData.hidden) {
      html += '<h3>Spieler</h3>' + (shownReal.length ? shownReal.map(item).join('') : '<div class="empty">Keine Treffer</div>');
    }
    var geister = players.filter(function (d) { return d.geist && match(d); });
    if (geister.length) { // Nachtspuk: ruhelose Geister – ohne Stufe und Klasse
      html += '<h3>Geister</h3>' + geister.map(function (d) {
        return '<button type="button" data-guid="' + d.guid + '"' + (following === d.guid ? ' class="following"' : '') + '>' +
          '<span class="swatch lm-ghost-swatch"></span><span class="name"><i>' + esc(d.name) + '</i></span>' +
          '<span class="meta">spukt · ' + esc(areaName(d.zone) || '') + '</span></button>';
      }).join('');
    }
    if (!q && el('f-cities').checked) {
      var cnt = cityCounts();
      html += '<h3>Hauptstädte</h3>' + CITIES.slice().sort(function (a, b) { return cnt[b.id] - cnt[a.id]; }).map(function (c) {
        var sg = sieges().some(function (e) { return e.city === c.id; });
        return '<button type="button" data-city="' + c.id + '"><span class="swatch" style="background:' +
          (c.a ? '#3b7dd8' : '#c0392b') + '"></span><span class="name">' + esc(c.name) + (sg ? ' ⚔' : '') +
          '</span><span class="meta">' + cnt[c.id] + ' anwesend</span></button>';
      }).join('');
    }
    var nem = lastData.nemeses || [];
    if (!q && nem.length && el('f-nemesis').checked) {
      html += '<h3>Nemesis</h3>' + nem.map(function (n) {
        return '<button type="button" data-nemesis="' + n.id + '"><span class="swatch" style="background:#c0392b"></span>' +
          '<span class="name">' + esc(n.name) + '</span><span class="meta">Rang ' + n.rank + ' · ' + esc(areaName(n.zone)) + '</span></button>';
      }).join('');
    }
    var inst = players.filter(function (d) { return !d.geist && !continent(d.map) && match(d); });
    if (inst.length) {
      html += '<h3>In Instanzen &amp; Schlachtfeldern</h3>' + inst.slice(0, 60).map(item).join('');
    }
    if (q) {
      var botHits = players.filter(function (d) { return d.bot && continent(d.map) && match(d); });
      html += '<h3>Bots</h3>' + (botHits.length ? botHits.slice(0, 60).map(item).join('') : '<div class="empty">Keine Treffer</div>');
    }
    // nur schreiben, wenn sich etwas geändert hat: sonst alle 2 s Hunderte Knoten neu (Layout + Stil der ganzen Leiste)
    if (html !== listHtml) { listHtml = html; el('list').innerHTML = html; }
  }
  var listHtml = null;

  // ---------------------------------------------------------------- Seitenleiste: Statistik
  function bars(rows, max) {
    return rows.map(function (r) {
      return '<div class="st-row"><span>' + esc(r[0]) + '</span><span class="bar"><i style="width:' +
        (max ? Math.round(r[1] / max * 100) : 0) + '%;background:' + (r[2] || 'var(--gold)') + '"></i></span><span class="n">' + r[1] + '</span></div>';
    }).join('');
  }

  function renderStats() {
    if (el('view-stats').hidden) return;
    var ps = lastData.players;
    if (!ps.length) { el('view-stats').innerHTML = '<p class="pf-muted">Noch keine Live-Daten.</p>'; return; }
    var ally = 0, combat = 0, dead = 0, lvl = 0, cls = {}, buckets = {}, zones = {};
    ps.forEach(function (d) {
      if (ALLIANCE[d.race]) ally++;
      if (d.combat) combat++;
      if (d.dead) dead++;
      lvl += d.level;
      cls[d['class']] = (cls[d['class']] || 0) + 1;
      var b = d.level >= 80 ? 80 : Math.floor(d.level / 10) * 10;
      buckets[b] = (buckets[b] || 0) + 1;
      if (continent(d.map)) zones[d.zone] = (zones[d.zone] || 0) + 1;
    });
    var horde = ps.length - ally;
    var sv = lastData.server;
    var html = sv ? '<p class="pf-muted" style="margin:0">' + esc(sv.realm) + ' · läuft seit ' +
      duration(Math.max(0, Math.round(Date.now() / 1000 - sv.started))) + ' · Rekord ' + fmt(sv.maxPlayers) + ' gleichzeitig</p>' : '';
    var uw = topData && topData.unterwegs;
    if (uw && uw.fuss >= 1) {
      html += '<div class="st-h">Unterwegs heute</div><div class="st-kpis">' +
        '<div class="st-kpi"><b>' + fmt(Math.round(uw.fuss / 1000)) + '</b><span>km zu Fuß</span></div>' +
        '<div class="st-kpi"><b>' + schritte(uw.fuss) + '</b><span>Schritte</span></div>' +
        '<div class="st-kpi"><b>' + fmt(Math.round(uw.reiten / 1000)) + '</b><span>km geritten</span></div></div>' +
        '<p class="pf-muted" style="margin:6px 0">' + (topData.scope === 'bots' ? 'Alle Bots' : 'Alle') + ' zusammen seit Mitternacht' +
        (uw.fuss > 8000 ? ' – ' + vergleichStrecke(uw.fuss) : '') + '.</p>';
      if (uw.top && uw.top.length) html += '<div class="st-h">Fleißigste Läufer heute</div>' + uw.top.map(function (t) {
        return '<button type="button" class="st-zone" data-profile="' + t.guid + '"><span style="color:' + classColor(t['class']) + '">' + esc(t.name) + '</span>' +
          '<span class="n" style="white-space:nowrap">' + km(t.fuss) + '</span></button>';
      }).join('');
    }
    html += '<div class="st-kpis">' +
      '<div class="st-kpi"><b>' + Math.round(lvl / ps.length) + '</b><span>Ø Stufe</span></div>' +
      '<div class="st-kpi"><b>' + combat + '</b><span>im Kampf</span></div>' +
      '<div class="st-kpi"><b>' + dead + '</b><span>tot</span></div></div>';
    html += '<div class="st-h">Fraktionen</div><div class="st-faction">' +
      '<div style="flex:' + Math.max(ally, 0.001) + ';background:#2b5aa8">Allianz ' + ally + '</div>' +
      '<div style="flex:' + Math.max(horde, 0.001) + ';background:#9b2a20">Horde ' + horde + '</div></div>';
    var cr = Object.keys(cls).map(function (k) { return [(CLASS[k] || ['?'])[0], cls[k], classColor(Number(k))]; })
      .sort(function (a, b) { return b[1] - a[1]; });
    html += '<div class="st-h">Klassen</div>' + bars(cr, cr.length ? cr[0][1] : 0);
    var br = Object.keys(buckets).map(Number).sort(function (a, b) { return a - b; }).map(function (b) {
      return [b === 80 ? '80' : (b || 1) + '–' + (b + 9), buckets[b]];
    });
    html += '<div class="st-h">Stufen</div>' + bars(br, Math.max.apply(null, br.map(function (r) { return r[1]; })));
    var zr = Object.keys(zones).map(function (z) { return [Number(z), zones[z]]; })
      .sort(function (a, b) { return b[1] - a[1]; }).slice(0, 10);
    html += '<div class="st-h">Beliebteste Zonen</div>' + zr.map(function (z) {
      return '<button type="button" class="st-zone" data-zone="' + z[0] + '"><span>' + esc(areaName(z[0]) || 'Zone ' + z[0]) +
        '</span><span class="n">' + z[1] + '</span></button>';
    }).join('');
    if (lastData.hidden) html += '<p class="pf-muted">Ohne ' + lastData.hidden + ' Spieler, die du erst nach dem Anmelden siehst.</p>';
    el('view-stats').innerHTML = html;
  }

  function flyToZone(zoneId) {
    var z = meta.zones.filter(function (x) { return x.area === zoneId; })[0];
    if (!z || !continent(z.map)) return;
    setFollow(null);
    if (!onView(z.map, z.x, z.y)) showContinent(viewMap(z.map, z.x, z.y), true);
    var b = z.bounds; // left, right, top, bottom (Spielkoordinaten)
    map.fitBounds(L.latLngBounds(toLatLng(b[2], b[0], z.map), toLatLng(b[3], b[1], z.map)));
  }

  // ---------------------------------------------------------------- Seitenleiste: Profil
  var VIEWS = ['list', 'feed', 'top', 'guilds', 'stats'];
  function showView(name) {
    VIEWS.concat('profile').forEach(function (v) { el('view-' + v).hidden = v !== name; });
    el('tabs').hidden = name === 'profile';
    VIEWS.forEach(function (v) { el('tab-' + v).setAttribute('aria-selected', String(name === v)); });
    if (name !== 'profile') lastView = name;
    view = name;
    if (name === 'stats') { renderStats(); loadTop(); }
    if (name === 'feed') { feedUnread = 0; renderFeed(); }
    if (name === 'top' || name === 'guilds') loadTop();
  }

  function openProfile(guid) {
    // Nachtspuk-Geister: keine Werte, Quests, Ausrüstung oder Konten – nur die Erscheinung
    var geist = lastData && (lastData.players || []).filter(function (d) { return d.guid === Number(guid) && d.geist; })[0];
    if (geist) {
      closeModel();
      profileGuid = Number(guid);
      profileData = null;
      el('panel').classList.remove('closed');
      showView('profile');
      renderProfile();
      drawTrails();
      return;
    }
    if (Number(guid) !== profileGuid) { closeModel(); el('view-profile').innerHTML = ''; }
    profileGuid = Number(guid);
    profileData = null;
    el('panel').classList.remove('closed');
    showView('profile');
    el('view-profile').scrollTop = 0;
    renderProfile();
    drawTrails();
    getJson(CFG.data + '/char/' + profileGuid).then(function (p) {
      if (Number(p.guid) !== profileGuid) return;
      profileData = p;
      renderProfile();
    }).catch(function (e) {
      el('view-profile').innerHTML = '<button type="button" class="pf-back">← Zurück</button>' +
        '<p class="pf-muted">Profil nicht verfügbar: ' + esc(e.message) + '</p>';
    });
  }

  function closeProfile() {
    closeModel();
    profileGuid = null;
    profileData = null;
    showView(lastView);
    drawTrails();
  }

  function renderProfile() {
    if (profileGuid === null) return;
    var live = lastData.players.find(function (d) { return d.guid === profileGuid; });
    if (live && live.geist) { // Nachtspuk-Geist: nur die Erscheinung, keine Werte/Quests/Ausrüstung/Konten
      setProfileHtml('<button type="button" class="pf-back">← Zurück</button><div class="pf-head">' +
        '<h2 style="color:#d6ecff;font-style:italic">' + esc(live.name) + '</h2><p>Ein ruheloser Geist</p></div>' +
        '<p>Eine verlorene Seele aus den Krypten von Karazhan. Sie streift für eine Nacht durch Azeroth und verblasst im Morgengrauen.</p>' +
        '<p class="pf-muted">Gesichtet: ' + esc(areaName(live.area) || areaName(live.zone) || 'unbekannt') + '</p>');
      return;
    }
    var p = profileData;
    var src = p || live;
    if (!src) { setProfileHtml('<button type="button" class="pf-back">← Zurück</button><p class="pf-muted">Lade …</p>'); return; }
    var c = CLASS[src['class']] || ['?', '#999'];
    var html = '<button type="button" class="pf-back">← Zurück</button><div class="pf-head">' +
      '<h2 style="color:' + c[1] + '">' + esc(src.name) + '</h2>' +
      '<p>Stufe ' + src.level + ' ' + esc(RACE[src.race] || '') + ' ' + esc(c[0]) + ' · ' + (ALLIANCE[src.race] ? 'Allianz' : 'Horde') +
      ' · ' + (src.bot ? 'Bot' : 'Spieler') + '</p>';
    var guild = p && p.guild ? p.guild.name + (p.guild.rank ? ' (' + p.guild.rank + ')' : '') : (live && live.guild);
    if (guild) html += '<p>&lt;' + esc(guild) + '&gt;</p>';
    if (live) {
      var where = continent(live.map) ? (areaName(live.area) || areaName(live.zone)) + (live.area && areaName(live.zone) && live.area !== live.zone ? ', ' + areaName(live.zone) : '')
        : (meta.maps[String(live.map)] || 'Karte ' + live.map);
      html += '<p>' + esc(where) + ' · ' + (live.dead ? 'tot' : 'Leben ' + live.hp + ' %') + (live.combat ? ' · im Kampf' : '') + '</p>';
    } else if (p) {
      html += '<p class="pf-muted">' + (p.online ? 'online' : 'offline') + (p.zone ? ' · ' + esc(areaName(p.zone)) : '') + '</p>';
    }
    html += '</div><div class="pf-actions">' +
      (live ? '<button type="button" data-follow="' + src.guid + '">' + (following === src.guid ? 'Folge ich' : 'Folgen') + '</button>' : '') +
      (p && p.model ? '<button type="button" data-model3d>' + (modelGuid === src.guid ? '3D schließen' : '3D-Ansicht') + '</button>' : '') +
      (CFG.auth === 'dashboard' ? '' : '<button type="button" data-copylink="' + esc(src.name) + '">Link kopieren</button>' +
        '<a class="pf-link" href="' + esc(charPage(src.name)) + '" target="_top">Ganze Seite mit Talenten →</a>') + '</div>' + MODEL_MARK;
    if (!p) { setProfileHtml(html + '<p class="pf-muted">Lade Profil …</p>'); return; }

    html += '<div class="pf-grid">' +
      '<div><b>' + duration(p.playtime) + '</b>Spielzeit</div>' +
      (p.strecke ? '<div><b>' + km(p.strecke.fuss) + '</b>gelaufen' + (p.strecke.heute >= 1 ? ' (heute ' + km(p.strecke.heute) + ')' : '') + '</div>' : '') +
      '<div><b>' + (p.avgIlvl || '–') + '</b>Ø Gegenstandsstufe</div>' +
      '<div><b>' + fmt(p.questsDone) + '</b>Quests erledigt (' + fmt(p.questsActive) + ' offen)</div>' +
      '<div><b>' + fmt(p.achievements) + '</b>Erfolge</div>' +
      '<div><b>' + fmt(p.kills) + '</b>Ehrenhafte Siege</div>' +
      '<div><b>' + fmt(p.honor) + '</b>Ehre</div>';
    if (p.admin) {
      var g = Math.floor(p.admin.money / 10000), s = Math.floor(p.admin.money % 10000 / 100), k = p.admin.money % 100;
      html += '<div><b>' + fmt(g) + ' g ' + s + ' s ' + k + ' k</b>Gold</div><div><b>' + esc(p.admin.account) + '</b>Account</div>';
    }
    html += '</div>';
    if (src.bot) html += profilGlutHtml(src.guid);   // SW-408
    else if (p.glut) html += eigeneGlutHtml(p);       // SW-417
    if (p.personality && p.personality.text) {
      html += '<div class="pf-sec">Persönlichkeit</div><p class="pf-quote">' + esc(p.personality.text) + '</p>';
    }
    if (p.nemeses && p.nemeses.length) {
      html += '<div class="pf-sec">Gejagt von</div>' + p.nemeses.map(function (n) {
        return '<p class="pf-muted" style="color:#ffb4a8">☠ ' + esc(n.name) + ' (Rang ' + n.rank + ')' + (n.zone ? ', ' + esc(areaName(n.zone)) : '') + '</p>';
      }).join('');
    }
    if (p.professions && p.professions.length) {
      html += '<div class="pf-sec">Berufe</div>' + bars(p.professions.map(function (x) { return [x.name, x.value]; }), 450);
    }
    if (p.equipment && p.equipment.length) {
      html += '<div class="pf-sec">Ausrüstung <span style="text-transform:none;letter-spacing:0;opacity:.7">· antippen für Werte</span></div><ul class="pf-eq">' +
        p.equipment.map(function (it, i) {
          var open = openItems[p.guid + ':' + i];
          return '<li data-item="' + i + '"' + (open ? ' class="open"' : '') + '><span class="slot">' + esc(it.slot) +
            '</span><span style="color:' + (QUALITY[it.quality] || '#fff') + '">' + esc(it.name) + '</span><span class="il">' + it.ilvl +
            '</span>' + (open ? itemTip(it) : '') + '</li>';
        }).join('') + '</ul>';
    }
    if (p.chronicle) {
      html += '<div class="pf-sec">Tagebuch</div><div class="pf-chron"><h4>' + esc(p.chronicle.title) + '</h4><p>' +
        esc(p.chronicle.text) + '</p><small>Kapitel ' + p.chronicle.chapter + ' von ' + p.chronicle.total + ' · ' +
        esc(String(p.chronicle.date).slice(0, 10)) + '</small></div>';
    }
    setProfileHtml(html);
  }

  // Das Profil wird bei jedem Takt neu gezeichnet; Lese-Position (Tagebuch!) dabei behalten
  // Kopf und Rest des Profils werden je Takt neu gezeichnet; dazwischen bleibt die 3D-Ansicht stehen
  var MODEL_MARK = '<!--3d-->';
  function setProfileHtml(html) {
    var v = el('view-profile');
    if (!el('pf-top')) v.innerHTML = '<div id="pf-top"></div><div id="pf-model" hidden></div><div id="pf-body"></div>';
    var i = html.indexOf(MODEL_MARK);
    var top = i < 0 ? html : html.slice(0, i), body = i < 0 ? '' : html.slice(i + MODEL_MARK.length);
    var sc = v.scrollTop;
    if (el('pf-top').innerHTML !== top) el('pf-top').innerHTML = top;
    if (el('pf-body').innerHTML !== body) el('pf-body').innerHTML = body;
    v.scrollTop = sc;
  }

  function charPage(name) {
    return CFG.open.replace(/\/karte\/?$/, '') + '/charakter/' + encodeURIComponent(name) + '/';
  }

  // ---------------------------------------------------------------- 3D-Ansicht (ZAM-Modellbetrachter, lokal unter /zam3d/)
  // Betrachter + Wrath-Modelle liegen auf dem Server (werkzeuge/zam_lokal.py); Darstellungen aus appearance-wrath.json (sw_p_model_data)
  var ZAM = '/zam3d/wrath/', VIEWER = '/zam3d/viewer/viewer.min.js', modelGuid = null, modelLoad = null;
  function loadScript(src) {
    return new Promise(function (res, rej) {
      var sc = document.createElement('script');
      sc.src = src; sc.onload = function () { res(); };
      sc.onerror = function () { rej(new Error(src + ' nicht ladbar')); };
      document.head.appendChild(sc);
    });
  }
  function loadViewer() {
    if (modelLoad) return modelLoad;
    window.WH = window.WH || {};
    window.WH.debug = window.WH.debug || function () {};
    window.WH.defaultAnimation = window.WH.defaultAnimation || 'Stand';
    window.WH.WebP = window.WH.WebP || { getImageExtension: function () { return '.webp'; } };
    modelLoad = (window.jQuery ? Promise.resolve() : loadScript('vendor/jquery/jquery.min.js'))
      .then(function () { window.$ = window.jQuery; return window.swCustomizationOptions ? null : loadScript('charmodel-options.js'); })
      .then(function () { return window.ZamModelViewer ? null : loadScript(VIEWER); })
      .catch(function (e) { modelLoad = null; throw e; });
    return modelLoad;
  }

  function toggleModel() {
    var box = el('pf-model');
    if (!box || !profileData || !profileData.model) return;
    if (modelGuid === profileData.guid) { closeModel(); renderProfile(); return; }
    var g = profileData.guid;
    modelGuid = g;
    var m = profileData.model;
    box.hidden = false;
    box.className = 'pf-model';
    box.innerHTML = '<p class="pf-muted">Lade 3D-Modell …</p>';
    renderProfile();
    var chr = (m.race - 1) * 2 + m.gender + 1;
    loadViewer().then(function () {
      return fetch(ZAM + 'meta/charactercustomization/' + chr + '.json').then(function (r) {
        if (!r.ok) throw new Error('Anpassungsdaten fehlen (HTTP ' + r.status + ')');
        return r.json();
      });
    }).then(function (cust) {
      if (modelGuid !== g) return; // inzwischen anderes Profil oder geschlossen
      box.innerHTML = '';
      new window.ZamModelViewer({
        type: 2, contentPath: ZAM, container: window.jQuery(box), aspect: box.clientWidth / box.clientHeight, hd: true,
        items: m.items, models: { id: chr, type: 16 },
        charCustomization: { options: window.swCustomizationOptions(cust.data || cust, m), sheathMain: -1, sheathOff: -1 },
      });
    }).catch(function (e) {
      box.innerHTML = '<p class="pf-muted">3D-Ansicht nicht verfügbar: ' + esc(e.message) + '</p>';
    });
  }

  function closeModel() {
    modelGuid = null;
    var box = el('pf-model');
    if (box) { box.innerHTML = ''; box.hidden = true; }
  }

  function copyLink(name) {
    var url = location.origin + CFG.open.replace(/^https?:\/\/[^/]+/, '') + '?charakter=' + encodeURIComponent(name);
    var done = function () {
      var b = document.querySelector('[data-copylink]');
      if (b) { b.textContent = 'Kopiert'; setTimeout(function () { b.textContent = 'Link kopieren'; }, 2000); }
    };
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(url).then(done); return; }
    var a = document.createElement('textarea');
    a.value = url; document.body.appendChild(a); a.select(); document.execCommand('copy'); a.remove(); done();
  }

  // ---------------------------------------------------------------- Gegenstands-Tooltip
  var STAT = {
    0: 'Mana', 1: 'Gesundheit', 3: 'Beweglichkeit', 4: 'Stärke', 5: 'Intelligenz', 6: 'Willenskraft', 7: 'Ausdauer',
    12: 'Verteidigungswertung', 13: 'Ausweichwertung', 14: 'Parierwertung', 15: 'Blockwertung', 16: 'Nahkampftrefferwertung',
    17: 'Distanztrefferwertung', 18: 'Zaubertrefferwertung', 19: 'kritische Nahkampftrefferwertung',
    20: 'kritische Distanztrefferwertung', 21: 'kritische Zaubertrefferwertung', 28: 'Nahkampftempowertung',
    29: 'Distanztempowertung', 30: 'Zaubertempowertung', 31: 'Trefferwertung', 32: 'kritische Trefferwertung',
    35: 'Abhärtungswertung', 36: 'Tempowertung', 37: 'Waffenkundewertung', 38: 'Angriffskraft', 39: 'Distanzangriffskraft',
    43: 'Mana alle 5 Sek.', 44: 'Rüstungsdurchschlagwertung', 45: 'Zaubermacht', 46: 'Gesundheit alle 5 Sek.',
    47: 'Zauberdurchschlagskraft', 48: 'Blockwert',
  };
  var INV = {
    1: 'Kopf', 2: 'Hals', 3: 'Schulter', 4: 'Hemd', 5: 'Brust', 6: 'Taille', 7: 'Beine', 8: 'Füße', 9: 'Handgelenke',
    10: 'Hände', 11: 'Finger', 12: 'Schmuck', 13: 'Einhändig', 14: 'Schildhand', 15: 'Distanz', 16: 'Rücken', 17: 'Zweihändig',
    19: 'Wappenrock', 20: 'Brust', 21: 'Waffenhand', 22: 'Schildhand', 23: 'In der Schildhand geführt', 25: 'Wurfwaffe',
    26: 'Distanz', 28: 'Relikt',
  };
  var ARMOR = { 1: 'Stoff', 2: 'Leder', 3: 'Schwere Rüstung', 4: 'Platte', 6: 'Schild', 7: 'Buchband', 8: 'Götze', 9: 'Totem', 10: 'Siegel' };
  var WEAPON = {
    0: 'Axt', 1: 'Axt', 2: 'Bogen', 3: 'Schusswaffe', 4: 'Streitkolben', 5: 'Streitkolben', 6: 'Stangenwaffe', 7: 'Schwert',
    8: 'Schwert', 10: 'Stab', 13: 'Faustwaffe', 14: 'Verschiedenes', 15: 'Dolch', 16: 'Wurfwaffe', 17: 'Speer', 18: 'Armbrust',
    19: 'Zauberstab', 20: 'Angelrute',
  };
  var BOND = { 1: 'Wird beim Aufheben gebunden', 2: 'Wird beim Anlegen gebunden', 3: 'Wird bei Benutzung gebunden', 4: 'Questgegenstand' };

  function itemTip(it) {
    var t = it.t;
    if (!t) return '';
    var type = t.cls === 2 ? (WEAPON[t.sub] || '') : t.cls === 4 ? (ARMOR[t.sub] || '') : '';
    var h = '<div class="it-tip"><div class="n" style="color:' + (QUALITY[it.quality] || '#fff') + '">' + esc(it.name) + '</div>';
    if (BOND[t.bond]) h += '<div>' + BOND[t.bond] + '</div>';
    if (INV[t.inv] || type) h += '<div class="row"><span>' + esc(INV[t.inv] || '') + '</span><span>' + esc(type) + '</span></div>';
    if (t.dmg && t.dmg[1] > 0) {
      var sp = t.delay / 1000;
      h += '<div class="row"><span>' + Math.round(t.dmg[0]) + ' – ' + Math.round(t.dmg[1]) + ' Schaden</span><span>Tempo ' +
        sp.toFixed(2).replace('.', ',') + '</span></div><div>(' + ((t.dmg[0] + t.dmg[1]) / 2 / (sp || 1)).toFixed(1).replace('.', ',') +
        ' Schaden pro Sekunde)</div>';
    }
    if (t.armor) h += '<div>' + fmt(t.armor) + ' Rüstung</div>';
    (t.stats || []).forEach(function (st) {
      var name = STAT[st[0]] || 'Wert ' + st[0];
      h += st[0] >= 3 && st[0] <= 7
        ? '<div>' + (st[1] > 0 ? '+' : '') + st[1] + ' ' + esc(name) + '</div>'
        : '<div class="g">Anlegen: Erhöht ' + esc(name) + ' um ' + st[1] + '.</div>';
    });
    if (t.req > 1) h += '<div>Benötigt Stufe ' + t.req + '</div>';
    h += '<div class="y">Gegenstandsstufe ' + it.ilvl + '</div>';
    // Seite in der Wissensdatenbank (it.wdb nur, wenn es sie gibt); die Karte läuft im iframe → im ganzen Fenster öffnen
    if (it.wdb) h += '<div style="margin-top:4px"><a href="' + esc(it.wdb) + '" target="_top" style="color:#ffd100">📖 In der Wissensdatenbank →</a></div>';
    return h + '</div>';
  }

  // ---------------------------------------------------------------- Live-Ereignisse
  var FEED = {
    level: ['▲', '#e2b04a', function (f) { return '<b>' + esc(f.name) + '</b> hat Stufe ' + f.value + ' erreicht'; }],
    rare: ['★', '#ff8000', function (f) { return '<b>' + esc(f.name) + '</b> hat <b>' + esc(f.target) + '</b> erlegt (selten)'; }],
    boss: ['♛', '#a335ee', function (f) { return '<b>' + esc(f.name) + '</b> hat <b>' + esc(f.target) + '</b> besiegt'; }],
    elite: ['◆', '#0070dd', function (f) { return '<b>' + esc(f.name) + '</b> hat <b>' + esc(f.target) + '</b> (Elite) erlegt'; }],
    pvp: ['⚔', '#c0392b', function (f) { return '<b>' + esc(f.name) + '</b> hat <b>' + esc(f.target) + '</b> im Kampf besiegt'; }],
    duel: ['⚐', '#cdbfa4', function (f) { return '<b>' + esc(f.name) + '</b> gewinnt ein Duell gegen <b>' + esc(f.target) + '</b>'; }],
    death: ['✝', '#9d9d9d', function (f) { return '<b>' + esc(f.name) + '</b> wurde von <b>' + esc(f.target || 'einer Kreatur') + '</b> getötet'; }],
    achievement: ['🏆', '#e2b04a', function (f) { return '<b>' + esc(f.name) + '</b> erringt »' + esc(f.target) + '«'; }],
    quest: ['!', '#ffd100', function (f) { return '<b>' + esc(f.name) + '</b> schließt »' + esc(f.target) + '« ab'; }],
    login: ['→', '#4caf50', function (f) { return '<b>' + esc(f.name) + '</b> betritt die Welt'; }],
    logout: ['←', '#9d9d9d', function (f) { return '<b>' + esc(f.name) + '</b> verlässt die Welt'; }],
  };
  var FEED_GROUPS = [['Stufen', ['level']], ['Kämpfe', ['rare', 'boss', 'elite', 'pvp', 'duel', 'death']],
    ['Erfolge & Quests', ['achievement', 'quest']], ['An-/Abmelden', ['login', 'logout']]];

  function ago(ts) {
    var s = Math.max(0, Math.round(Date.now() / 1000 - ts));
    return s < 60 ? 'gerade eben' : s < 3600 ? 'vor ' + Math.floor(s / 60) + ' min' : 'vor ' + Math.floor(s / 3600) + ' Std';
  }

  function feedVisible(f) {
    return FEED[f.type] && (!feedTypes || feedTypes[f.type] !== false);
  }

  function handleFeed(feed) {
    lastData.feed = feed || [];
    var fresh = lastData.feed.filter(function (f) { return f.id > feedSeen; });
    if (feedSeen && fresh.length) {
      fresh.forEach(function (f) { if (feedVisible(f)) ping(f); });
      if (view !== 'feed') feedUnread += fresh.filter(feedVisible).length;
    }
    lastData.feed.forEach(function (f) { feedSeen = Math.max(feedSeen, f.id); });
    var b = el('feed-badge');
    b.hidden = !feedUnread;
    b.textContent = feedUnread > 99 ? '99+' : String(feedUnread);
    if (view === 'feed' && fresh.length) renderFeed(fresh);
  }

  // Kurzes Aufleuchten an der Stelle des Ereignisses
  function ping(f) {
    if (CFG.embed || !onView(f.map, f.x, f.y) || !pingLayer) return;
    var def = FEED[f.type];
    var m = L.marker(toLatLng(f.x, f.y, f.map), {
      interactive: false, keyboard: false, zIndexOffset: 3000,
      icon: L.divIcon({ className: '', iconSize: [0, 0],
        html: '<div class="lm-ping" style="--ping:' + def[1] + '"><span>' + def[0] + ' ' + esc(f.name) + '</span></div>' }),
    }).addTo(pingLayer);
    setTimeout(function () { pingLayer.removeLayer(m); }, 6000);
  }

  function renderFeed(fresh) {
    if (view !== 'feed') return;
    var isNew = {};
    (fresh || []).forEach(function (f) { isNew[f.id] = true; });
    if (!feedTypes) { feedTypes = {}; Object.keys(FEED).forEach(function (k) { feedTypes[k] = true; }); }
    var h = '<div class="fd-filter">' + FEED_GROUPS.map(function (g) {
      var on = g[1].some(function (k) { return feedTypes[k]; });
      return '<label><input type="checkbox" data-feedgroup="' + g[1].join(',') + '"' + (on ? ' checked' : '') + '> ' + g[0] + '</label>';
    }).join('') + '</div>';
    var items = lastData.feed.filter(feedVisible);
    h += items.length ? items.map(function (f) {
      var def = FEED[f.type];
      var where = continent(f.map) ? areaName(f.zone) : (meta.maps[String(f.map)] || '');
      return '<button type="button" class="fd' + (isNew[f.id] ? ' new' : '') + '" data-feed="' + f.id + '">' +
        '<span class="ic" style="color:' + def[1] + '">' + def[0] + '</span><span class="tx">' + def[2](f) + '</span>' +
        '<span class="tm">' + ago(f.ts) + (where ? ' · ' + esc(where) : '') + '</span></button>';
    }).join('') : '<p class="pf-muted">Noch keine Ereignisse. Sie erscheinen hier, sobald in der Welt etwas passiert – Stufenaufstiege, seltene Gegner, Bosse, Erfolge …</p>';
    var v = el('view-feed'), top = v.scrollTop;
    v.innerHTML = h;
    v.scrollTop = top;
  }

  function focusFeed(id) {
    var f = lastData.feed.filter(function (x) { return String(x.id) === String(id); })[0];
    if (!f) return;
    if (continent(f.map)) {
      setFollow(null);
      if (!onView(f.map, f.x, f.y)) showContinent(viewMap(f.map, f.x, f.y), true);
      map.setView(toLatLng(f.x, f.y, f.map), meta.maxZoom - 1);
      ping(f);
    }
    var live = lastData.players.some(function (d) { return d.guid === f.guid; });
    if (live || f.bot || lastData.hidden === 0) openProfile(f.guid);
  }

  // ---------------------------------------------------------------- Bestenliste und Gilden
  var TOP = [['level', 'Stufe'], ['playtime', 'Spielzeit'], ['achievements', 'Erfolge'], ['quests', 'Quests'],
    ['money', 'Reichtum'], ['kills', 'PvP-Siege'], ['walked', 'Gelaufen']];

  function loadTop(force) {
    if (!force && topData && Date.now() - topLoaded < 60000) { renderTop(); renderGuilds(); return; }
    getJson(CFG.data + '/top').then(function (j) {
      topData = j; topLoaded = Date.now();
      renderTop(); renderGuilds(); renderStats();
    }).catch(function (e) {
      el('view-top').innerHTML = el('view-guilds').innerHTML = '<p class="pf-muted">Nicht verfügbar: ' + esc(e.message) + '</p>';
    });
  }

  function topValue(cat, v) {
    if (cat === 'playtime') return duration(v);
    if (cat === 'money') return fmt(Math.floor(v / 10000)) + ' g';
    if (cat === 'level') return 'Stufe ' + v;
    if (cat === 'walked') return km(v);
    return fmt(v);
  }

  function renderTop() {
    if (view !== 'top') return;
    if (!topData) { el('view-top').innerHTML = '<p class="pf-muted">Lade …</p>'; return; }
    var h = '<div class="tp-cats">' + TOP.map(function (c) {
      return '<button type="button" data-topcat="' + c[0] + '" aria-pressed="' + (topCat === c[0]) + '">' + c[1] + '</button>';
    }).join('') + '</div>';
    var list = topData.lists[topCat] || [];
    h += list.map(function (r, i) {
      var c = CLASS[r['class']] || ['?', '#999'];
      return '<button type="button" class="tp-row" data-profile="' + r.guid + '"><span class="rk">' + (i + 1) + '.</span>' +
        '<span><span style="color:' + c[1] + ';font-weight:600">' + esc(r.name) + '</span>' + (r.bot ? '' : ' <span class="tag">Spieler</span>') +
        '<span class="sub">Stufe ' + r.level + ' ' + esc(RACE[r.race] || '') + ' ' + esc(c[0]) + '</span></span>' +
        '<span class="v">' + topValue(topCat, r.value) + '</span></button>';
    }).join('');
    if (topData.scope === 'bots') h += '<p class="pf-muted">Nur Bots – echte Spieler erscheinen nach dem Anmelden.</p>';
    if (topData.totals) h += '<p class="pf-muted">' + fmt(topData.totals.characters) + ' Charaktere auf dem Server.</p>';
    el('view-top').innerHTML = h;
  }

  function guildOnline() {
    var on = {};
    lastData.players.forEach(function (d) { if (d.guild) on[d.guild] = (on[d.guild] || 0) + 1; });
    return on;
  }

  function renderGuilds() {
    if (view !== 'guilds') return;
    if (!topData) { el('view-guilds').innerHTML = '<p class="pf-muted">Lade …</p>'; return; }
    var on = guildOnline();
    var h = topData.guilds.map(function (g) {
      var sel = highlightGuild === g.name;
      var h2 = '<button type="button" class="gd-row' + (sel ? ' on' : '') + '" data-guild="' + esc(g.name) + '"><b>&lt;' + esc(g.name) + '&gt;</b>' +
        '<span class="on-n">' + (on[g.name] || 0) + ' online</span><span class="sub">' + g.members + ' Mitglieder · Ø Stufe ' + g.avgLevel +
        (g.leader ? ' · Anführer ' + esc(g.leader) : '') + '</span></button>';
      if (sel) {
        var mem = lastData.players.filter(function (d) { return d.guild === g.name; });
        h2 += mem.map(function (d) {
          return '<button type="button" class="tp-row" data-profile="' + d.guid + '"><span class="rk">•</span><span style="color:' +
            classColor(d['class']) + '">' + esc(d.name) + '</span><span class="v">' + d.level + ' · ' +
            esc(continent(d.map) ? areaName(d.zone) : (meta.maps[String(d.map)] || '')) + '</span></button>';
        }).join('');
      }
      return h2;
    }).join('');
    el('view-guilds').innerHTML = '<p class="pf-muted">Antippen hebt die Mitglieder auf der Karte hervor.</p>' + h;
  }

  function toggleGuild(name) {
    highlightGuild = highlightGuild === name ? null : name;
    el('app').classList.toggle('hl-on', !!highlightGuild);
    render(true);
    renderGuilds();
    if (highlightGuild) {
      var pts = lastData.players.filter(function (d) { return d.guild === highlightGuild && continent(d.map); });
      if (pts.length) {
        var cnt = {};
        pts.forEach(function (d) { cnt[d.map] = (cnt[d.map] || 0) + 1; });
        var best = Number(Object.keys(cnt).sort(function (a, b) { return cnt[b] - cnt[a]; })[0]);
        if (!onView(best)) showContinent(best, true);
        var here = pts.filter(function (d) { return d.map === best; }).map(function (d) { return toLatLng(d.x, d.y, d.map); });
        if (here.length === 1) map.setView(here[0], meta.maxZoom - 2);
        else map.fitBounds(L.latLngBounds(here).pad(0.3));
      }
    }
  }

  // ---------------------------------------------------------------- Status und Daten
  function setStatus() {
    var st = el('status');
    if (!lastData.now) { st.textContent = 'Lade Live-Daten …'; return; }
    var age = Math.max(0, Math.round(Date.now() / 1000 - lastData.now));
    st.classList.toggle('stale', age > 15);
    if (CFG.embed) {
      var n = lastData.players.length + lastData.hidden;
      st.textContent = age > 15 ? 'Keine aktuellen Daten' : 'Live · ' + n + ' Charaktere online';
      return;
    }
    // SW-330: kurz in der Werkzeugleiste (Punkt pulsiert per CSS), Einzelheiten im Titel
    st.textContent = age > 15 ? 'Keine Daten seit ' + age + ' s' : 'Live';
    st.title = age > 15 ? 'Keine aktuellen Daten – läuft der Spielserver?'
      : posLive() ? 'Live-Daten, Positionen jede Sekunde' : 'Live-Daten, aktualisiert alle ' + (CFG.interval / 1000) + ' s';
  }

  // Neuer Datenstand auf die Karte. Mitten im Zoom aufgeschoben bis zoomend: Linien, die während der Geste neu dazukommen,
  // rechnet Leaflet schon mit dem neuen Zoom, ihre SVG-Ebene steht aber noch auf dem alten – sie säßen kurz daneben.
  var kartenStandOffen = false;
  function kartenStand() {
    if (zoomLaeuft()) {
      if (!kartenStandOffen) { kartenStandOffen = true; map.once('zoomend', function () { kartenStandOffen = false; kartenStand(); }); }
      return;
    }
    seeNutzung();
    render(false);
    renderTravel();
    renderAlarm(); // auch in der eingebetteten Mini-Karte
  }

  // Fester Takt: der nächste Abruf startet CFG.interval nach dem Start des letzten, nicht erst nach seinem Ende
  // (sonst kommt die Ladezeit jedes Mal dazu und die Punkte stehen zwischen zwei Takten still).
  function poll() {
    var start = Date.now();
    getJson(CFG.voll || CFG.data)
      .then(function (j) {
        var ankunft = performance.now();
        if (letzteAnkunft && !posLive()) animDauer = Math.max(CFG.interval * 0.95, Math.min(CFG.interval * 2, animDauer * 0.7 + (ankunft - letzteAnkunft) * 0.3));
        letzteAnkunft = ankunft;
        lastData = { players: j.players || [], hidden: j.hidden || 0, now: j.now || 0, events: j.events || [], nemeses: j.nemeses || [],
          routes: j.routes || [], transporte: j.transporte || [], bg: j.bg || [], karawanen: j.karawanen || [], lager: j.lager || null, feed: lastData.feed || [], server: j.server || null };
        if (posLive()) posUebernehmen();   // SW-688: der volle Stand kann bis zu 2 s älter sein als der letzte Live-Stand
        var gr = el('lm-gm-reiter');   // GM-Insel nur für GMs/Admins (der Server liefert die Figuren dort nur ihnen)
        if (gr) gr.hidden = !j.gm;
        if (!!j.gm !== brandGm) { brandGm = !!j.gm; if (el('f-brand-l')) el('f-brand-l').hidden = !brandGm; drawBrand(); }   // SW-612
        if (!j.gm && current === GMI) showContinent(1);
        handleFeed(j.feed);
        recordTrails();
        kartenStand();
        if (!CFG.embed) {
          renderList();
          renderStats();
          renderGuilds();
          if (view === 'feed' && Date.now() % 30000 < CFG.interval) renderFeed(); // Zeitangaben auffrischen
          if (profileGuid !== null) renderProfile();
        }
        setStatus();
        if (firstData && CFG.stadt !== null && !CFG.name && !CFG.ort) flyToCity(CFG.stadt);
        if (firstData && CFG.ort && !CFG.name) flyToOrt(CFG.ort);
        if (firstData && CFG.name) {
          var n = CFG.name.toLowerCase();
          var d = lastData.players.find(function (p) { return p.name.toLowerCase() === n; });
          if (d) { setFollow(d.guid); openProfile(d.guid); }
        }
        firstData = false;
      })
      .catch(function (e) {
        if (CFG.voll) { CFG.voll = ''; return; }   // Schnellweg gestört: ab jetzt wieder direkt über WordPress
        el('status').classList.add('stale');
        el('status').textContent = 'Live-Daten nicht erreichbar: ' + e.message;
      })
      .then(function () { setTimeout(poll, Math.max(250, CFG.interval - (Date.now() - start))); });
  }

  // ---------------------------------------------------------------- SW-688: Live-Positionen jede Sekunde
  // Der Weltserver legt jede Sekunde einen Schnappschuss aller Charaktere und Transporter in Redis ab
  // (mod-sw-livemap, sw_karte_redis.cpp): {t: ms, p: [[guid, map, x, y, zone, area, hp, fl]], tr: [[guid, entry, map, x, y, o,
  // faehrt, an_bord, periode, fortschritt]]}, fl 1 = Kampf, 2 = tot. Die Karte holt ihn im Takt des Servers (gleich nachdem
  // ein neuer fertig sein sollte) und lässt die Punkte über genau den Abstand zweier Stände gleiten – so bewegen sie sich
  // ohne Stillstand, rund eine Sekunde hinter dem Spiel. Namen, Gilden, Reisen usw. bleiben beim vollen Abruf (alle 2 s).
  var posLetzt = null, posVersatz = null, posTakt = 1000, posTimer = 0, posLaeuft = false, springPos = false, springRender = false;
  function posLive() { return !!posLetzt && Date.now() - posLetzt.ankunft < 5000; }

  function posFelder(d, q) {
    d.map = q[1]; d.x = q[2]; d.y = q[3]; d.zone = q[4]; d.area = q[5]; d.hp = q[6];
    d.combat = (q[7] & 1) === 1; d.dead = (q[7] & 2) === 2;
  }

  // Letzten Live-Stand in lastData übernehmen (nur Daten, keine Bewegung) – nach jedem vollen Abruf
  function posUebernehmen() {
    lastData.players.forEach(function (d) { var q = posLetzt.p[d.guid]; if (q) posFelder(d, q); });
    if (posLetzt.tr) lastData.transporte = posLetzt.tr;
    lastData.bg = posLetzt.bg;
    lastData.now = Math.max(lastData.now || 0, Math.floor(posLetzt.t / 1000));
  }

  function posAnwenden(j) {
    var vorher = posLetzt, p = {};
    j.p.forEach(function (q) { p[q[0]] = q; });
    posLetzt = { t: j.t, ankunft: Date.now(), p: p, bg: j.bg || [], tr: j.tr && j.tr.length ? j.tr.map(function (q) {
      return { guid: q[0], entry: q[1], map: q[2], x: q[3], y: q[4], o: q[5], faehrt: q[6] === 1, an_bord: q[7], periode: q[8],
        fortschritt: q[9], upd: Math.floor(j.t / 1000) };
    }) : null };
    // Lange kein Stand (Tab im Hintergrund, Netz weg): an den neuen Ort setzen statt im Zeitraffer nachzuziehen
    var snap = springPos || (vorher && j.t - vorher.t > 3000);
    springPos = false;
    if (vorher && !snap) posTakt = Math.max(500, Math.min(2500, j.t - vorher.t));
    if (!lastData.players.length) return;   // erster voller Abruf steht noch aus
    lastData.players.forEach(function (d) {
      var q = p[d.guid];
      if (!q) return;
      var alteMap = d.map, ax = d.x, ay = d.y;
      posFelder(d, q);
      var e = markers[d.guid];
      if (!e || e.sprung || journeys[d.guid] || trPassagiere[d.guid]) return;
      // Kartenwechsel, Portal, Teleport: zeigt der volle Abruf (Reisebogen, Portalfunke) – bis dahin bleibt der Punkt stehen
      if (q[1] !== alteMap || Math.hypot(q[2] - ax, q[3] - ay) > 250) { e.sprung = true; return; }
      if (!visible(d)) return;
      var ziel = toLatLng(d.x, d.y, d.map);
      if (snap) e.m.setLatLng(ziel);
      if (snap || !e.spur) e.spur = [{ t: j.t - posTakt, ll: e.m.getLatLng() }];
      e.spur.push({ t: j.t, ll: ziel });
      if (e.spur.length > 8) e.spur.shift();
      e.from = e.to = ziel;
      var key = punktKey(d);
      if (key !== e.key) { symbolSetzen(e, d); e.key = key; }
      if (e.m.isPopupOpen()) e.m.setPopupContent(popupHtml(d));
    });
    if (posLetzt.tr) { lastData.transporte = posLetzt.tr; drawTransporte(false); }
    lastData.bg = posLetzt.bg;   // SW-694: offene Schlachtfeld-Fenster zählen jede Sekunde mit
    Object.keys(instMarker).forEach(function (id) {
      var m = instMarker[id];
      if (m.isPopupOpen() && EINGANG[id] && (EINGANG[id].art === 'schlachtfeld' || EINGANG[id].art === 'arena')) m.setPopupContent(instanzPopup(Number(id)));
    });
    lastData.now = Math.max(lastData.now || 0, Math.floor(j.t / 1000));
    animDauer = posTakt;
    animStart = performance.now();
    if (!animFrame) animFrame = requestAnimationFrame(animate);
    var fe = following && markers[following];
    if (fe && !fe.sprung) map.panTo(fe.spur && fe.spur.length > 1 ? fe.spur[fe.spur.length - 2].ll : fe.to, { animate: true, duration: posTakt / 1000 });
  }

  // Im Hintergrund bremst der Browser Zeitgeber und Bilder: dann nicht abrufen, beim Zurückkehren gleich holen und
  // alle Punkte an ihren aktuellen Ort setzen
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) return;
    springPos = springRender = true;
    if (CFG.pos && !posLaeuft) { clearTimeout(posTimer); posPoll(); }
  });

  function posPoll() {
    var warte = 200;   // Stand noch nicht neu: gleich noch einmal
    posLaeuft = true;
    fetch(CFG.pos, { headers: headers(), credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) {
        // Marke abgelaufen (Tab länger als 12 h offen) oder Redis neu: weiter über WordPress
        if (r.status === 403 && CFG.pos.indexOf('sw-takt.php') >= 0) { CFG.pos = CFG.data + '/pos'; warte = 0; return null; }
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then(function (j) {
        if (!j) return;
        if (!j.t || !j.p) { warte = 15000; return; }   // kein Stand: Welt aus oder Schalter aus – der volle Abruf trägt
        var jetzt = Date.now(), v = jetzt - j.t;
        posVersatz = posVersatz === null ? v : Math.min(v, posVersatz + 20);   // Uhrversatz + kürzeste Laufzeit
        if (posLetzt && j.t <= posLetzt.t) return;
        if (zoomLaeuft()) map.once('zoomend', function () { posAnwenden(j); }); else posAnwenden(j);
        warte = j.t + posTakt + posVersatz + 120 - jetzt;   // kurz nachdem der nächste Stand fertig sein sollte
      })
      .catch(function () { warte = 5000; })
      .then(function () {
        posLaeuft = false;
        posTimer = document.hidden ? 0 : setTimeout(posPoll, Math.max(150, Math.min(15000, warte)));
      });
  }

  function bindUi() {
    if (CFG.embed) {
      el('app').classList.add('embed');
      var a = el('embed-open');
      a.href = CFG.open;
      a.hidden = false;
      map.on('click', function () { window.top.location.href = CFG.open; });
      return;
    }
    ['f-players', 'f-bots', 'f-groups', 'f-trails'].forEach(function (id) {
      el(id).addEventListener('change', function () { render(true); renderList(); });
    });
    el('f-zones').addEventListener('change', updateZoneVisibility);
    el('f-cities').addEventListener('change', function () { drawZones(); drawCities(); renderList(); });
    if (el('f-instanzen')) el('f-instanzen').addEventListener('change', drawInstanzen);
    el('f-nemesis').addEventListener('change', function () { drawNemeses(); renderList(); });
    if (el('f-lager')) el('f-lager').addEventListener('change', drawLager);
    if (el('f-brand')) el('f-brand').addEventListener('change', drawBrand);   // SW-612
    el('f-heat').addEventListener('change', updateHeat);
    el('f-seewege').addEventListener('change', function () { seeAnwenden(); drawTransporte(true); });
    el('f-pfade').addEventListener('change', drawPfade);
    if (el('f-transporte')) el('f-transporte').addEventListener('change', function () { drawTransporte(true); });
    if (el('f-karawanen')) el('f-karawanen').addEventListener('change', function () { drawKarawanen(); });
    el('search').addEventListener('input', renderList);
    VIEWS.forEach(function (v) { el('tab-' + v).addEventListener('click', function () { showView(v); }); });
    el('view-feed').addEventListener('change', function (ev) {
      var g = ev.target.dataset.feedgroup;
      if (!g) return;
      g.split(',').forEach(function (k) { feedTypes[k] = ev.target.checked; });
      renderFeed();
    });
    el('list').addEventListener('click', function (ev) {
      var b = ev.target.closest('button[data-guid]');
      if (b) { setFollow(b.dataset.guid); openProfile(b.dataset.guid); }
    });
    document.addEventListener('click', function (ev) {
      var t = ev.target.closest ? ev.target : null;
      if (!t) return;
      var b;
      if ((b = t.closest('[data-city]'))) flyToCity(Number(b.dataset.city));
      else if ((b = t.closest('[data-zone]'))) flyToZone(Number(b.dataset.zone));
      else if ((b = t.closest('[data-profile]'))) { map.closePopup(); openProfile(b.dataset.profile); }
      else if ((b = t.closest('[data-sw-fl]'))) { if (sr()) sr().fluestern({ guid: Number(b.dataset.swFl), name: b.dataset.name, bot: true }); }
      else if ((b = t.closest('[data-sw-gebiet]'))) { if (sr()) sr().gebiet({ zone: Number(b.dataset.swGebiet), name: b.dataset.name }); }
      else if ((b = t.closest('[data-pop-mehr]'))) {
        var pg = Number(b.dataset.popMehr), pe = markers[pg];
        popupVoll[pg] = !popupVoll[pg];
        popupAuffrischen(pg);
        if (pe && popupVoll[pg] && istBotPunkt(pe.d)) botInfoLaden(pg);
      }
      else if ((b = t.closest('[data-follow]'))) { setFollow(Number(b.dataset.follow) === following ? null : b.dataset.follow); renderProfile(); }
      else if ((b = t.closest('[data-copylink]'))) copyLink(b.dataset.copylink);
      else if (t.closest('[data-model3d]')) toggleModel();
      else if ((b = t.closest('[data-nemesis]'))) {
        var n = (lastData.nemeses || []).filter(function (x) { return String(x.id) === b.dataset.nemesis; })[0];
        if (n && continent(n.map)) {
          setFollow(null);
          if (!onView(n.map, n.x, n.y)) showContinent(viewMap(n.map, n.x, n.y), true);
          map.setView(toLatLng(n.x, n.y, n.map), meta.maxZoom - 1);
        }
      } else if ((b = t.closest('[data-feed]'))) focusFeed(b.dataset.feed);
      else if ((b = t.closest('[data-topcat]'))) { topCat = b.dataset.topcat; renderTop(); }
      else if ((b = t.closest('[data-guild]'))) toggleGuild(b.dataset.guild);
      else if ((b = t.closest('[data-item]')) && profileData) {
        var k = profileData.guid + ':' + b.dataset.item;
        openItems[k] = !openItems[k];
        renderProfile();
      } else if (t.closest('.pf-back')) closeProfile();
    });
    var panel = el('panel'), tog = el('panel-toggle');
    // SW-330: bis 1100 px startet die Karte ohne Seitenleiste (vorher deckte sie am Tablet die halbe Karte zu)
    if (window.innerWidth < 1100) { panel.classList.add('closed'); tog.setAttribute('aria-expanded', 'false'); }
    tog.addEventListener('click', function () {
      var closed = panel.classList.toggle('closed');
      tog.setAttribute('aria-expanded', String(!closed));
      tog.title = closed ? 'Liste, Suche und Statistik öffnen' : 'Seitenleiste einklappen';
    });
    tog.title = panel.classList.contains('closed') ? 'Liste, Suche und Statistik öffnen' : 'Seitenleiste einklappen';
  }

  fetch(CFG.tiles + '/meta.json').then(function (r) { return r.json(); }).then(function (m) {
    meta = m;
    // Epoche der Welt (0 Classic, 1 TBC, 2 WotLK): nur Kontinente und Städte zeigen, die es schon gibt
    return fetch(CFG.data + '/epoche').then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) { return j && typeof j.epoche === 'number' ? j.epoche : 2; }).catch(function () { return 2; });
  }).then(function (ep) {
    EPOCHE = ep;
    var ab = { 530: 1, 571: 2 };
    meta.continents = meta.continents.filter(function (c) { return (ab[c.map] || 0) <= EPOCHE; });
    CITIES = CITIES.filter(function (c) { return (ab[c.map] || 0) <= EPOCHE; });   // Exodar, Silbermond ab TBC
    // Weltansicht ist optional: world-<epoche>.json aus werkzeuge/livemap_world.py --epoche; ohne Datei nur die Kontinente
    var datei = EPOCHE === 0 ? 'world-classic.json' : EPOCHE === 1 ? 'world-tbc.json' : 'world.json';
    return fetch(CFG.tiles + '/' + datei, { cache: 'no-cache' }).then(function (r) { return r.ok ? r.json() : null; }).catch(function () { return null; });
  }).then(function (w) {
    world = w && w.place ? w : null;
    // Seewege (werkzeuge/livemap_seewege.py) liegen bei der App, nicht im Kachelordner
    return fetch('seewege.json?v=20261125', { cache: 'no-cache' }).then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; });
  }).then(function (sw) {
    seewege = sw && sw.linien ? sw : null;
    // SW-198: Eingänge der Instanzen, Schlachtfelder und Arenen (werkzeuge/livemap_eingaenge.py)
    return fetch('eingaenge.json?v=20261129', { cache: 'no-cache' }).then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; }).then(function (ei) {
        ((ei && ei.eingaenge) || []).forEach(function (e) { EINGANG[e.id] = e; });
        return sw;
      });
  }).then(function (sw) {
    initMap();
    bindUi();
    var start = CFG.map;
    if (start === null && !CFG.embed) {
      try {
        var saved = localStorage.getItem('sw-livemap-map');
        start = saved === null ? WORLD : Number(saved); // Erstbesuch: Weltansicht
      } catch (e) { /* egal */ }
    }
    var ok = function (x) { return x === WORLD ? !!world : x !== GMI && !!continent(x); };
    showContinent(ok(start) ? start : meta.continents[0].map);
    setInterval(setStatus, 1000);
    poll();
    if (CFG.pos) posPoll();
  }).catch(function (e) {
    el('status').classList.add('stale');
    el('status').textContent = 'Kartendaten fehlen (' + e.message + '). Kacheln mit werkzeuge/livemap_tiles.py erzeugen.';
  });
})();
