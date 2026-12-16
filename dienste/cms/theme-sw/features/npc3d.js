/*
 * 3D-Modelle von Kreaturen (ZAM-Modellbetrachter von Wowhead). Betrachter und Modelle liegen lokal auf dem Server
 * (werkzeuge/zam_lokal.py + zam_lokal_mehr.py → daten/zam-lokal, Caddy /zam3d/) – keine Anfrage an fremde Seiten.
 * Kasten: <div class="npc3d" data-npc3d="<CreatureDisplayID>" data-npc3d-mode="auto|tap"><img …><span class="npc3d-hint">…</span></div>
 *   auto: lädt, sobald der Kasten ins Bild kommt (Gedenkstätte, Platz 1)
 *   tap:  lädt erst nach Antippen (Steckbriefe auf dem Kopfgeldbrett)
 * Bis das Modell gezeichnet ist – und bei Fehlern oder ohne WebGL – bleibt das Vorschaubild stehen.
 */
(function () {
  'use strict';
  var ZAM = '/zam3d/wrath/';
  var VIEWER = '/zam3d/viewer/viewer.min.js';
  var boxes = document.querySelectorAll('[data-npc3d]');
  if (!boxes.length) return;

  var gl = null;
  function webgl() {
    if (gl !== null) return gl;
    try {
      var c = document.createElement('canvas');
      gl = !!(window.WebGLRenderingContext && (c.getContext('webgl') || c.getContext('experimental-webgl')));
    } catch (e) { gl = false; }
    return gl;
  }

  var loading = null;
  function loadViewer() {
    if (window.ZamModelViewer) return Promise.resolve();
    if (loading) return loading;
    if (!window.$ && window.jQuery) window.$ = window.jQuery; // der Betrachter erwartet jQuery als $
    window.WH = window.WH || {};
    window.WH.debug = window.WH.debug || function () {};
    window.WH.defaultAnimation = window.WH.defaultAnimation || 'Stand';
    window.WH.WebP = window.WH.WebP || { getImageExtension: function () { return '.webp'; } };
    loading = new Promise(function (res, rej) {
      var sc = document.createElement('script');
      sc.src = VIEWER;
      sc.onload = function () { res(); };
      sc.onerror = function () { loading = null; rej(new Error('Modellbetrachter nicht erreichbar')); };
      document.head.appendChild(sc);
    });
    return loading;
  }

  function show(box) {
    if (box.classList.contains('is-loading') || box.classList.contains('is-3d')) return;
    var id = Number(box.getAttribute('data-npc3d'));
    var hint = box.querySelector('.npc3d-hint');
    if (!id || !webgl() || !window.jQuery) { if (hint) hint.textContent = '3D hier nicht möglich'; return; }
    box.classList.add('is-loading');
    if (hint) hint.textContent = 'Lade 3D …';
    loadViewer().then(function () {
      var stage = document.createElement('div');
      stage.className = 'npc3d-stage';
      box.appendChild(stage);
      new window.ZamModelViewer({
        type: 2, contentPath: ZAM, container: window.jQuery(stage), aspect: stage.clientWidth / stage.clientHeight, hd: true,
        models: { type: 8, id: id },
      });
      var tries = 0;
      (function wait() {
        if (stage.querySelector('canvas')) {
          box.classList.remove('is-loading');
          box.classList.add('is-3d');
          box.removeAttribute('tabindex');
          box.removeAttribute('role');
          if (hint) hint.textContent = 'Zum Drehen ziehen';
          return;
        }
        if (++tries < 60) setTimeout(wait, 250);
        else { box.classList.remove('is-loading'); if (hint) hint.textContent = '3D nicht verfügbar'; }
      })();
    }).catch(function () {
      box.classList.remove('is-loading');
      if (hint) hint.textContent = '3D nicht verfügbar';
    });
  }

  var auto = [];
  boxes.forEach(function (box) {
    if (box.getAttribute('data-npc3d-mode') === 'tap') {
      box.addEventListener('click', function () { show(box); });
      box.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); show(box); }
      });
    } else {
      auto.push(box);
    }
  });
  if (!auto.length) return;
  if (!('IntersectionObserver' in window)) { auto.forEach(show); return; }
  var io = new IntersectionObserver(function (es) {
    es.forEach(function (e) {
      if (!e.isIntersecting) return;
      io.unobserve(e.target);
      show(e.target);
    });
  }, { rootMargin: '200px' });
  auto.forEach(function (b) { io.observe(b); });
})();
