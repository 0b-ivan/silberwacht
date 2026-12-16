/*
 * Silberwacht – Website als App (Service Worker, Install-Hinweis) und Belagerungs-Benachrichtigungen.
 * SW_APP = { sw, status, karte, stadtwache, icon }  (aus features/app.php)
 * Benachrichtigungen kommen nur, solange ein Tab offen ist (kein Push-Server). Browser erlauben sie nur in einem
 * sicheren Kontext: https oder http://localhost.
 */
(function () {
  'use strict';
  var C = window.SW_APP || {};
  var CITIES = ['Sturmwind', 'Eisenschmiede', 'Darnassus', 'Die Exodar', 'Orgrimmar', 'Unterstadt', 'Donnerfels', 'Silbermond'];
  var K_ON = 'sw-app-alarm', K_SEEN = 'sw-app-alarm-seen', K_HIDE = 'sw-app-install-zu';

  function store(k, v) {
    try {
      if (v === undefined) return localStorage.getItem(k);
      if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v);
    } catch (e) { /* privater Modus o. Ä. */ }
    return null;
  }
  var secure = window.isSecureContext === true;
  var standalone = (window.matchMedia && matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;

  // ---------------------------------------------------------------- Service Worker
  var swReady = null;
  if (secure && 'serviceWorker' in navigator && C.sw) {
    swReady = navigator.serviceWorker.register(C.sw, { scope: '/' }).catch(function () { return null; });
  }

  // ---------------------------------------------------------------- Install-Hinweis
  var deferred = null;
  function hiddenRecently() {
    var t = Number(store(K_HIDE) || 0);
    return t && Date.now() - t < 30 * 864e5;
  }
  function banner(text, withButton) {
    if (standalone || hiddenRecently() || document.querySelector('.sw-app-install')) return;
    // SW-310: auf der Startseite für Gäste steht das Anmeldeportal unten im Bild – dort kein Hinweis, er käme vor „Anmelden“;
    // er erscheint dann auf der nächsten Unterseite
    var b = document.body.classList;
    if (b.contains('home') && !b.contains('logged-in')) return;
    var el = document.createElement('div');
    el.className = 'sw-app-install';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-label', 'Silberwacht als App');
    el.innerHTML = '<img src="' + C.icon + '" alt="" width="40" height="40">' +
      '<div class="sw-app-install-text"><strong>Silberwacht als App</strong><span></span></div>' +
      '<div class="sw-app-install-btns">' + (withButton ? '<button type="button" class="wp-element-button" data-do="install">Installieren</button>' : '') +
      '<button type="button" class="sw-app-later" data-do="later">Später</button></div>';
    el.querySelector('.sw-app-install-text span').textContent = text;
    el.addEventListener('click', function (ev) {
      var b = ev.target.closest('button');
      if (!b) return;
      if (b.getAttribute('data-do') === 'install' && deferred) {
        deferred.prompt();
        deferred.userChoice.then(function () { deferred = null; el.remove(); }).catch(function () { el.remove(); });
      } else {
        store(K_HIDE, String(Date.now()));
        el.remove();
      }
    });
    document.body.appendChild(el);
  }
  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferred = e;
    // nicht sofort beim Laden aufpoppen: erst nach ein paar Sekunden auf der Seite
    setTimeout(function () { if (deferred) banner('Auf den Startbildschirm legen – Karte, Zeitung und Alarm mit einem Tipp.', true); }, 8000);
  });
  window.addEventListener('appinstalled', function () {
    var el = document.querySelector('.sw-app-install');
    if (el) el.remove();
    store(K_HIDE, String(Date.now()));
  });
  // iPhone/iPad (Safari kennt kein beforeinstallprompt): einmaliger Hinweis
  // Android nie als iPad werten (Geräte-Emulation auf dem Mac meldet platform MacIntel + Touch)
  var ios = !/android/i.test(navigator.userAgent) && (/iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1));
  if (ios && !standalone && /safari/i.test(navigator.userAgent) && !/crios|fxios/i.test(navigator.userAgent)) {
    setTimeout(function () { banner('Tippe unten auf „Teilen“ und dann auf „Zum Home-Bildschirm“.', false); }, 2500);
  }

  // ---------------------------------------------------------------- Belagerungs-Benachrichtigung
  var canNotify = secure && 'Notification' in window;
  function enabled() { return canNotify && Notification.permission === 'granted' && store(K_ON) === 'an'; }

  function notify(title, body, tag, url, sticky) {
    var opts = { body: body, tag: tag, icon: C.icon, badge: C.icon, lang: 'de', data: { url: url } };
    if (sticky) { opts.requireInteraction = true; opts.renotify = true; } // Ruf im Wachdienst: bleibt stehen, bis man reagiert
    var fallback = function () {
      try {
        var n = new Notification(title, opts);
        n.onclick = function () { window.focus(); location.href = url; n.close(); };
      } catch (e) { /* z. B. Android ohne Service Worker */ }
    };
    if (!swReady) return fallback();
    swReady.then(function (reg) {
      if (reg && reg.showNotification) return reg.showNotification(title, opts).catch(fallback);
      fallback();
    });
  }

  function seen() {
    try { return JSON.parse(store(K_SEEN) || '{}') || {}; } catch (e) { return {}; }
  }
  function check() {
    if (!enabled() || !C.status || onDuty()) return; // im Wachdienst meldet der Dienst die Belagerungen
    fetch(C.status, { cache: 'no-store', credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      var before = seen(), now = {};
      (j.sieges || []).forEach(function (s) {
        var id = String(s.city);
        now[id] = before[id] || Date.now();
        if (before[id]) return; // schon gemeldet
        var name = CITIES[s.city] || s.name || 'Eine Hauptstadt';
        notify('Belagerung: ' + name + '!',
          name + (s.cinematic ? ': Feinde rücken an – die Belagerung beginnt!' : ' wird angegriffen!') +
          ' ' + (s.attackers | 0) + ' Angreifer gegen ' + (s.defenders | 0) + ' Verteidiger. Tippe für die Karte.',
          'sw-belagerung-' + id, (C.karte || '/') + '?stadt=' + encodeURIComponent(id));
      });
      store(K_SEEN, JSON.stringify(now));
    }).catch(function () {});
  }
  var plainTimer = null;
  function plainStart() {
    if (plainTimer || !enabled()) return;
    setTimeout(check, 4000);
    plainTimer = setInterval(check, 60000);
  }
  plainStart();

  // ---------------------------------------------------------------- Wachdienst (features/wachdienst.php)
  // SW_APP.wache = { rest, nonce, stand } angemeldet · { login } abgemeldet · fehlt, wenn die Funktion aus ist.
  // Hier: Rufe abfragen, Benachrichtigen, „Zur Stelle!“-Leiste auf allen Seiten. Den Kasten auf /stadtwache/ baut wachdienst.js
  // über window.swWache und das Ereignis „sw-wache“ (document).
  var W = C.wache || null;
  var wst = W && W.stand ? W.stand : null;
  var skew = 0, dutyTimer = null, K_WSEEN = 'sw-wache-seen';
  var aufWache = !!document.querySelector('[data-sw-wache]'); // /stadtwache/: immer mit Truppe und Karte abfragen
  function nowS() { return Math.floor((Date.now() + skew) / 1000); }
  function onDuty() { return !!(wst && wst.on); }
  function api(path, method, data) {
    var opts = { method: method, credentials: 'same-origin', cache: 'no-store', headers: { 'X-WP-Nonce': W.nonce } };
    if (data) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(data); }
    return fetch(W.rest + path, opts).then(function (r) {
      var n = r.headers.get('X-WP-Nonce');
      if (n) W.nonce = n; // WordPress schickt einen frischen Schlüssel mit – wichtig, weil der Tab 12 Stunden offen bleibt
      return r.json().then(function (j) { if (!r.ok) throw j; return j; });
    });
  }
  function uhr(ts, mitTag) {
    var d = new Date(ts * 1000), o = { hour: '2-digit', minute: '2-digit' };
    if (mitTag && d.toDateString() !== new Date().toDateString()) o.weekday = 'short';
    return d.toLocaleString('de-DE', o) + ' Uhr';
  }
  function dauer(s) {
    s = Math.max(0, s | 0);
    var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60);
    return h ? h + ' h ' + (m < 10 ? '0' : '') + m + ' min' : m + ' min';
  }
  function mmss(s) {
    s = Math.max(0, s | 0);
    return Math.floor(s / 60) + ':' + (s % 60 < 10 ? '0' : '') + (s % 60);
  }
  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  // Bei Alarmen steht die Stadt im Link: so verlegt der Klick auf genau diese Benachrichtigung die Truppe dorthin
  function meldeUrl(o) { return (C.stadtwache || '/stadtwache/') + '?wache=melden' + (o && o.art === 'alarm' ? '&stadt=' + o.stadt : '') + '#wachdienst'; }
  function rufText(o) {
    return o.art === 'appell' ? 'Appell der Stadtwache' : 'Alarm: ' + (o.name || CITIES[o.stadt] || 'Eine Hauptstadt') + ' wird belagert';
  }

  function wSeen() { try { return JSON.parse(store(K_WSEEN) || '{}') || {}; } catch (e) { return {}; } }
  function apply(j) {
    if (!j || typeof j.on === 'undefined') return;
    wst = j;
    if (j.jetzt) skew = j.jetzt * 1000 - Date.now();
    var seenW = wSeen(), keep = {};
    (j.offen || []).forEach(function (o) {
      keep[o.id] = seenW[o.id] || Date.now();
      if (seenW[o.id] || !canNotify || Notification.permission !== 'granted') return;
      var min = Math.round((o.bis - nowS()) / 60), w = j.werte || {};
      var stadtName = o.name || CITIES[o.stadt];
      notify(o.art === 'appell' ? 'Appell! Bist du auf deinem Posten?' : (o.heer ? 'Sturm auf ' + stadtName + '!' : 'Alarm: ' + stadtName + ' wird belagert!'),
        (o.art === 'appell' ? 'Der Hauptmann ruft die Truppe zusammen. ' :
          o.heer ? 'Die Belagerung beginnt – dein Heer wartet auf deinen Befehl. ' :
          (o.verlegen ? 'Tippst du, marschiert deine Truppe nach ' + stadtName + '. ' : 'Deine Truppe steht schon dort! ')) +
        'Melde dich in den nächsten ' + min + ' Minuten (+' + (o.art === 'appell' ? w.appell : w.alarm) + ' Ruhm) – tippe hier: Zur Stelle!',
        'sw-wache-' + o.id, meldeUrl(o), true);
    });
    store(K_WSEEN, JSON.stringify(keep));
    if (onDuty() && !dutyTimer) dutyTimer = setInterval(dutyTick, 60000);
    if (!onDuty() && dutyTimer) { clearInterval(dutyTimer); dutyTimer = null; }
    renderRuf();
    try { document.dispatchEvent(new CustomEvent('sw-wache', { detail: j })); } catch (e) { /* sehr alte Browser */ }
  }
  function dutyTick() { api('dienst' + (aufWache ? '?voll=1' : ''), 'GET').then(apply).catch(function () {}); }
  var G = window.swWache = {
    W: W, api: api, apply: apply, nowS: nowS, onDuty: onDuty, uhr: uhr, dauer: dauer, mmss: mmss, esc: esc,
    stand: function () { return wst; }, nachricht: '', tick: function () { tickLater(); },
    canNotify: canNotify, notify: notify,
    ask: function () {
      var p = Notification.requestPermission(function () {}); // ältere Safari: Rückruf statt Promise
      return Promise.resolve(p).then(function () { return Notification.permission === 'granted'; });
    },
    plain: { enabled: enabled, start: plainStart, stop: function () { store(K_ON, null); if (plainTimer) { clearInterval(plainTimer); plainTimer = null; } },
      an: function () { store(K_ON, 'an'); store(K_SEEN, null); notify('Belagerungsalarm ist an', 'So sieht es aus, wenn eine Hauptstadt angegriffen wird.', 'sw-belagerung-test', C.stadtwache || '/'); plainStart(); } }
  };
  function melden(ziel) {
    return api('melden', 'POST', ziel != null && ziel >= 0 ? { stadt: ziel } : null).then(function (j) {
      var m = j.was && j.was.length ? 'Zur Stelle! ' + (j.plus ? '+' + j.plus + ' Ruhm.' : 'Gemeldet.') : 'Gerade ruft niemand – aber gut, dass du wach bist.';
      var verlegt = (j.was || []).filter(function (x) { return x.indexOf('Verlegung') === 0; })[0];
      if (verlegt) m += ' ' + verlegt.replace('Verlegung nach', 'Deine Truppe marschiert nach') + '.';
      if ((j.was || []).some(function (x) { return x.indexOf('Alarm') === 0; })) {
        m += ' Komm selbst dazu: im Spiel mitkämpfen bringt +' + (j.werte.einsatz | 0) + ' Ruhm extra.';
      }
      G.nachricht = m;
      apply(j);
      return j;
    });
  }
  G.melden = melden;

  // Ruf-Leiste auf jeder anderen Seite
  var rufEl = null, tickTimer = null;
  function renderRuf() {
    var offen = (wst && wst.offen) || [];
    if (!offen.length || aufWache) {
      if (rufEl) { rufEl.remove(); rufEl = null; }
    } else {
      if (!rufEl) {
        rufEl = document.createElement('div');
        rufEl.className = 'sw-wache-ruf';
        rufEl.setAttribute('role', 'alert');
        rufEl.innerHTML = '<span class="sw-wache-ruf-text"><strong></strong> <span></span></span>' +
          '<button type="button" class="wp-element-button">Zur Stelle!</button>';
        rufEl.querySelector('button').addEventListener('click', function () {
          this.disabled = true;
          melden().catch(function () { location.href = meldeUrl((wst.offen || [])[0]); });
        });
        document.body.appendChild(rufEl);
      }
      rufEl.querySelector('strong').textContent = rufText(offen[0]) + (offen.length > 1 ? ' (+' + (offen.length - 1) + ')' : '') + '!';
    }
    tickLater();
  }
  function tickLater() {
    if (tickTimer) return;
    tickTimer = setInterval(function () {
      var offen = (wst && wst.offen) || [], t = nowS(), gone = false;
      offen = offen.filter(function (o) { if (o.bis > t) return true; gone = true; return false; });
      if (gone) { wst.offen = offen; renderRuf(); try { document.dispatchEvent(new CustomEvent('sw-wache', { detail: wst })); } catch (e) { /* egal */ } }
      if (rufEl && offen[0]) rufEl.querySelector('.sw-wache-ruf-text span').textContent = 'Noch ' + mmss(offen[0].bis - t) + ', um dich zu melden.';
      document.querySelectorAll('[data-frist]').forEach(function (el) { el.textContent = mmss(Number(el.getAttribute('data-frist')) - t); });
      if (!offen.length && !document.querySelector('[data-frist]')) { clearInterval(tickTimer); tickTimer = null; }
    }, 1000);
  }

  if (W && W.rest) {
    if (wst) skew = wst.jetzt * 1000 - Date.now();
    if (/[?&]wache=melden/.test(location.search)) { // Klick auf die Benachrichtigung
      var zm = location.search.match(/[?&]stadt=(\d+)/);
      try { history.replaceState(null, '', location.pathname + location.hash); } catch (e) { /* egal */ }
      G.melden_beim_laden = true;
      melden(zm ? Number(zm[1]) : -1).catch(function () { apply(wst); });
    } else if (wst) {
      apply(wst);
      if (onDuty()) setTimeout(dutyTick, 3000);
    }
  }
})();
