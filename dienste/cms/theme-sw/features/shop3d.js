/*
 * Shop: Kleidung und Wappenröcke in 3D an einer Spielfigur (ZAM-Modellbetrachter, Modelle lokal unter /zam3d/,
 * werkzeuge/zam_lokal.py + zam_lokal_mehr.py).
 * Kasten: <div class="sw-wear3d" data-sw-wear="<InventoryType>,<ItemDisplayInfo heute>"> mit Volk/Geschlecht-Auswahl.
 * Lädt erst nach Antippen; Aussehen-Zuordnung aus /karte-app/charmodel-options.js (wie die Charakterseiten).
 */
(function () {
  'use strict';
  var ZAM = '/zam3d/wrath/';
  var VIEWER = '/zam3d/viewer/viewer.min.js';
  var boxes = document.querySelectorAll('[data-sw-wear]');
  if (!boxes.length) return;
  function script(src) {
    return new Promise(function (res, rej) { var s = document.createElement('script'); s.src = src; s.onload = res; s.onerror = rej; document.head.appendChild(s); });
  }
  var ready = null;
  function load() {
    if (ready) return ready;
    if (!window.$ && window.jQuery) window.$ = window.jQuery;
    window.WH = window.WH || {};
    window.WH.debug = window.WH.debug || function () {};
    window.WH.defaultAnimation = window.WH.defaultAnimation || 'Stand';
    window.WH.WebP = window.WH.WebP || { getImageExtension: function () { return '.webp'; } };
    ready = Promise.all([
      window.ZamModelViewer ? null : script(VIEWER),
      window.swCustomizationOptions ? null : script('/karte-app/charmodel-options.js'),
    ]);
    return ready;
  }
  boxes.forEach(function (box) {
    var it = box.getAttribute('data-sw-wear').split(',').map(Number);
    var stage = box.querySelector('.sw-wear3d-stage');
    var hint = box.querySelector('.npc3d-hint');
    var sel = box.querySelector('select');
    function show() {
      var v = (sel ? sel.value : '1,0').split(',').map(Number), race = v[0], gender = v[1];
      var chr = (race - 1) * 2 + gender + 1;
      if (hint) hint.textContent = 'Lade 3D …';
      box.classList.add('is-loading');
      load().then(function () { return fetch(ZAM + 'meta/charactercustomization/' + chr + '.json').then(function (r) { return r.json(); }); })
        .then(function (c) {
          stage.innerHTML = '';
          new window.ZamModelViewer({
            type: 2, contentPath: ZAM, container: window.jQuery(stage), aspect: stage.clientWidth / stage.clientHeight, hd: true,
            items: [[it[0], it[1]]],
            charCustomization: { options: window.swCustomizationOptions(c.data || c, { race: race, gender: gender, skin: 1, face: 1, hairStyle: 2, hairColor: 2, facialStyle: 0 }), sheathMain: -1, sheathOff: -1 },
            models: { id: chr, type: 16 },
          });
          box.classList.remove('is-loading'); box.classList.add('is-3d');
          if (hint) hint.textContent = 'Zum Drehen ziehen';
        }).catch(function () { box.classList.remove('is-loading'); if (hint) hint.textContent = '3D nicht verfügbar'; });
    }
    box.querySelector('.sw-wear3d-go').addEventListener('click', show);
    if (sel) sel.addEventListener('change', function () { if (box.classList.contains('is-3d')) show(); });
  });
})();
