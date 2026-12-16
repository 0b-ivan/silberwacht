/* Funktion „radio“ – Player für die Seite /radio/. SW_RA = { rest, nonce } */
(function () {
  'use strict';
  var C = window.SW_RA || {};
  var grid = document.querySelector('[data-sw-ra]');
  if (!grid) return;
  var mini = document.querySelector('[data-sw-ra-mini]');
  var cards = Array.prototype.slice.call(grid.querySelectorAll('.sw-ra-card'));
  var audio = new Audio();
  audio.preload = 'none';
  var current = null, triedAlt = false, nowData = {};

  function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } }
  var vol = Number(store('sw-ra-vol'));
  if (!(vol >= 0 && vol <= 100) || store('sw-ra-vol') === null) vol = 70;
  audio.volume = vol / 100;
  var volInput = mini && mini.querySelector('[data-vol]');
  if (volInput) {
    volInput.value = vol;
    volInput.addEventListener('input', function () {
      audio.volume = Number(volInput.value) / 100;
      store('sw-ra-vol', volInput.value);
    });
  }

  function setState(card, text) {
    var el = card.querySelector('[data-state]');
    if (!el) return;
    el.textContent = text || '';
    el.hidden = !text;
  }
  function render() {
    cards.forEach(function (c) {
      var on = c === current && !audio.paused;
      c.classList.toggle('is-playing', on);
      c.classList.toggle('is-current', c === current);
      var b = c.querySelector('.sw-ra-play');
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.querySelector('span').textContent = on ? '⏸' : '▶';
      b.setAttribute('aria-label', c.querySelector('h3').textContent + (on ? ' pausieren' : ' abspielen'));
    });
    if (!mini) return;
    mini.hidden = !current;
    if (!current) return;
    mini.querySelector('[data-mini-name]').textContent = current.querySelector('h3').textContent;
    mini.querySelector('[data-mini-now]').textContent = nowData[current.getAttribute('data-id')] || '';
    var p = mini.querySelector('.sw-ra-mini-play');
    p.querySelector('span').textContent = audio.paused ? '▶' : '⏸';
    p.setAttribute('aria-label', audio.paused ? 'Weiter' : 'Pause');
  }
  function play(card) {
    if (current !== card) {
      if (current) setState(current, '');
      current = card;
      triedAlt = false;
      audio.src = card.getAttribute('data-src');
    }
    setState(card, 'Verbinde …');
    var pr = audio.play();
    if (pr && pr.catch) pr.catch(function () {});
    render();
  }
  function pause() { audio.pause(); render(); }
  function stop() {
    audio.pause();
    audio.removeAttribute('src');
    audio.load();
    if (current) setState(current, '');
    current = null;
    render();
  }

  audio.addEventListener('playing', function () { if (current) setState(current, ''); render(); });
  audio.addEventListener('pause', render);
  audio.addEventListener('waiting', function () { if (current) setState(current, 'Puffert …'); });
  audio.addEventListener('error', function () {
    if (!current) return;
    // https ging nicht → auf einer http-Seite die Adresse aus der Mod versuchen
    var alt = current.getAttribute('data-alt');
    if (!triedAlt && alt && location.protocol === 'http:') {
      triedAlt = true;
      audio.src = alt;
      var pr = audio.play();
      if (pr && pr.catch) pr.catch(function () {});
      return;
    }
    setState(current, 'Der Sender ist gerade nicht erreichbar.');
    audio.pause();
    render();
  });

  cards.forEach(function (c) {
    c.querySelector('.sw-ra-play').addEventListener('click', function () {
      if (current === c && !audio.paused) pause(); else play(c);
    });
  });
  if (mini) {
    mini.querySelector('.sw-ra-mini-play').addEventListener('click', function () {
      if (!current) return;
      if (audio.paused) play(current); else pause();
    });
    mini.querySelector('.sw-ra-mini-stop').addEventListener('click', stop);
  }

  // „Jetzt läuft“ – alle 30 s, nur wenn die Seite sichtbar ist
  function poll() {
    if (document.hidden || !C.rest) return;
    var h = {};
    if (C.nonce) h['X-WP-Nonce'] = C.nonce;
    fetch(C.rest, { headers: h, credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) {
      if (!j || !j.now) return;
      nowData = j.now;
      cards.forEach(function (c) {
        var box = c.querySelector('[data-now]');
        if (!box) return;
        var t = nowData[c.getAttribute('data-id')] || '';
        box.querySelector('[data-now-text]').textContent = t;
        box.hidden = !t;
      });
      render();
    }).catch(function () {});
  }
  poll();
  setInterval(poll, 30000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
})();
