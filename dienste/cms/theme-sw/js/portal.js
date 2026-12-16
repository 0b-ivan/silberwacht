/* Portal-Anmeldung im Startbild (SW-271, functions.php sw_portal_formular).
   Klick auf Anmelden/Registrieren: Kopf, Ticker und Text weichen, das Startbild füllt den Bildschirm, das ganze Tor bleibt sichtbar,
   das Formular steht auf dem Boden der Öffnung. Abgeschickt werden die normalen WordPress-Formulare im Hintergrund (redirect: manual –
   eine Weiterleitung heißt Erfolg, sonst steht der Fehler in #login_error). Danach erwacht das Portal und kehrt auf die Lage des Dashboards zurück; auf der neuen Seite blendet nur die Oberfläche über das Portal ein. */
(function () {
  'use strict';
  var pf = document.getElementById('sw-tp');
  var hero = pf && pf.closest('.sw-hero');
  if (!hero) return;
  var body = document.body, root = document.documentElement;
  var tor = hero.querySelector('.sw-tor');
  var ruhig = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var opener = null, offen = false;

  function tab(art) {
    ['anmelden', 'registrieren'].forEach(function (a) {
      var t = pf.querySelector('[data-sw-tp-tab="' + a + '"]'), f = document.getElementById('sw-tp-' + a);
      t.setAttribute('aria-selected', a === art ? 'true' : 'false');
      t.tabIndex = a === art ? 0 : -1;
      f.hidden = a !== art;
    });
    if (offen) formLage();
  }
  // Das Tor so verschieben und vergrößern, dass seine Öffnung (Bildmitte, 56 % Höhe) mittig im Bildschirm steht
  // Lage des Tors rein aus der Bildschirmgröße (wie im CSS: Desktop volle Breite, oben bündig, mind. so hoch wie der Bildschirm;
  // Handy 170 % ab −59.5 %), nicht gemessen – das Startbild ist in dem Moment noch in Bewegung. Öffnung: Bildmitte, 56 % Höhe.
  function oeffnung() {
    var H = innerHeight, handy = matchMedia('(max-width: 600px)').matches;
    var th = handy ? 1.7 * H : Math.max(H, 0.5625 * innerWidth);
    // boden: wo die Säulen der Öffnung auf dem Boden aufsetzen, je Torbild (die Mockup-Werte 85,5/90,5 % ließen auf unseren Bildern
    // eine Lücke unter dem Stein, 2.12.2026): TBC 93 %, WotLK 92,5 %, Classic 91,5 %
    var cl = body.classList, f = cl.contains('sw-era-tbc') ? 0.93 : cl.contains('sw-era-wotlk') ? 0.925 : 0.915;
    return { H: H, th: th, oy: (handy ? -0.595 * H : 0) + 0.56 * th, boden: (handy ? -0.595 * H : 0) + f * th };
  }
  // Der Anmeldestein füllt die Toröffnung wie im Mockup: 30 % der Torbreite (Tor = 16:9, Höhe th), vom Sturz bis zur Schwelle;
  // nie über den Bildschirmrand hinaus. Handy: Breite aus dem CSS.
  function formLage() {
    var o = oeffnung();
    if (innerWidth > 760) pf.style.setProperty('--tp-w', Math.round(Math.max(300, Math.min(0.30 * o.th * 16 / 9, innerWidth - 16))) + 'px');
    else pf.style.removeProperty('--tp-w');
    // TBC: Der Sturz sitzt höher als in den anderen Torbildern – der Stein reicht vom Boden bis unter den Sturz (26,5 % der Torhöhe),
    // Inhalt bleibt mittig (CSS), sonst klafft über dem Stein eine Lücke (Rückmeldung 2.12.2026)
    var sturz = body.classList.contains('sw-era-tbc') && innerWidth > 760 ? 0.265 : 0;
    pf.style.minHeight = sturz ? Math.round(o.boden - sturz * o.th) + 'px' : '';
    // SW-286: Handy quer (375 px hoch) – passt der Stein trotz dichterem Satz (CSS) nicht ganz ins Bild, wird er als Ganzes kleiner,
    // statt unten mit dem Knopf „Anmelden“ abgeschnitten zu werden
    // SW-285: Handy hochkant füllt der Stein randlos den Bildschirm (CSS) – dann ohne die 8 px Abstand zum Rand
    var rand = matchMedia('(max-width: 600px) and (orientation: portrait)').matches ? 0 : 8;
    var s = Math.min(1, (o.H - 2 * rand) / (pf.offsetHeight || 1));
    if (s < 1) pf.style.setProperty('--tp-s', s.toFixed(3)); else pf.style.removeProperty('--tp-s');
    // SW-312: Tablets – die langen Banner neben dem Stein ragten links/rechts aus dem Bild (768: 83 px, 1024: 112 px) und unten
    // über den Rand. Ihr Überstand wächst mit der Steinbreite: Stein so schmal, dass beide Banner ins Bild passen, und so hoch
    // gesetzt, dass ihr unteres Ende im Bild bleibt.
    var unter = 0, b = innerWidth > 760 && pf.querySelector('.sw-tp-banner.is-horde');
    if (b && b.offsetWidth) {
      var pr = pf.getBoundingClientRect(), br = b.getBoundingClientRect(), k = pr.width / pf.offsetWidth || 1;
      var tw = pf.offsetWidth, quer = (pr.left - br.left) / k / tw;
      var maxW = Math.floor((innerWidth - 16) / (1 + 2 * quer));
      if (tw > maxW + 1 && maxW >= 300) {
        pf.style.setProperty('--tp-w', maxW + 'px');
        pr = pf.getBoundingClientRect(); br = b.getBoundingClientRect(); k = pr.width / pf.offsetWidth || 1;
      }
      unter = Math.max(0, (br.bottom - pr.bottom) / k) * s;
    }
    var h = pf.offsetHeight * s / 2;
    hero.style.setProperty('--sw-tp-oy', Math.round(Math.max(Math.min(o.boden - h, o.H - h - rand - unter), h + rand)) + 'px');
  }
  // Lange Banner vor dem Tor (Asset-Paket „banner-animation“ des Users): Stange fest, der Stoff schwingt im Wind – je Bildzeile
  // seitlich versetzt, unten stärker als oben. Läuft nur, solange das Portal offen und die Seite sichtbar ist.
  var fahnen = null, fahnenRaf = 0;
  function fahnenBauen() {
    if (fahnen || innerWidth <= 760) return;
    var cl = body.classList, z = cl.contains('sw-era-tbc') ? 'tbc' : cl.contains('sw-era-wotlk') ? 'wotlk' : 'classic';
    var fest = { classic: 136, tbc: 154, wotlk: 177 }[z], weite = { classic: 10, tbc: 10, wotlk: 6 }[z]; // Werte aus banner-config.json (Paket v2)
    var basis = '/wp-content/themes/sw/assets/portal/lang/' + z + '/';
    fahnen = [].map.call(pf.querySelectorAll('.sw-tp-banner'), function (el, i) {
      var seite = el.classList.contains('is-horde') ? 'horde' : 'allianz', f = { el: el, img: new Image(), cv: document.createElement('canvas'), phase: i * 1.7 };
      el.style.setProperty('--pole', 'url("' + basis + seite + '-pole.webp")');
      f.img.onload = function () {
        var w = f.img.width, h = f.img.height, pad = Math.ceil(weite * 1.5 + 2);
        f.w = w; f.h = h; f.pad = pad; f.cv.width = w + 2 * pad; f.cv.height = h;
        f.cv.style.left = (-100 * pad / w) + '%'; f.cv.style.width = (100 * (w + 2 * pad) / w) + '%';
        f.cv.style.transformOrigin = '50% ' + (100 * fest / h) + '%';
        f.ctx = f.cv.getContext('2d'); malen(f, 0); el.appendChild(f.cv); el.classList.add('is-lang');
      };
      f.img.src = basis + seite + '-cloth.webp';
      return f;
    });
    function malen(f, t) {
      var c = f.ctx, w = f.w, h = f.h, pad = f.pad;
      c.clearRect(0, 0, f.cv.width, h);
      c.drawImage(f.img, 0, 0, w, fest, pad, 0, w, fest);
      for (var y = fest; y < h; y += 2) {
        var g = (y - fest) / (h - fest), s = g * g * (3 - 2 * g);
        var dx = ruhig ? 0 : weite * s * (0.76 * Math.sin(t * 1.9 + f.phase - g * 5) + 0.24 * Math.sin(t * 3.1 + f.phase - g * 9));
        c.drawImage(f.img, 0, y, w, 2, pad + dx, y, w, 2);
      }
    }
    fahnen.malen = malen;
  }
  function fahnenLos() {
    fahnenBauen();
    if (!fahnen || ruhig || fahnenRaf) return;
    (function schritt(ms) {
      if (!offen && !body.classList.contains('sw-portal-erwacht')) { fahnenRaf = 0; return; }
      if (!document.hidden) fahnen.forEach(function (f) { if (f.ctx) fahnen.malen(f, ms / 1000); });
      fahnenRaf = requestAnimationFrame(schritt);
    })(performance.now());
  }
  function auf(art, von) {
    if (offen) { tab(art); return; }
    offen = true; opener = von || null;
    window.scrollTo(0, 0);
    var top = hero.getBoundingClientRect().top;
    root.style.setProperty('--sw-tp-start', Math.round(top) + 'px');
    body.classList.add('sw-portal-auf');
    fahnenLos();
    tab(art);
    pf.hidden = false;
    formLage();
    setTimeout(formLage, 700); // nachmessen, wenn Rahmen und Schrift stehen
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { if (offen) formLage(); });
    requestAnimationFrame(function () {
      body.classList.add('sw-portal-fahrt');
      setTimeout(function () {
        var f = pf.querySelector('.sw-tp-form:not([hidden]) input:not([type=hidden])');
        if (f) f.focus({ preventScroll: true });
      }, ruhig ? 0 : 450);
    });
  }
  function zu() {
    if (!offen || body.classList.contains('sw-portal-erwacht')) return;
    offen = false;
    body.classList.remove('sw-portal-fahrt');
    setTimeout(function () {
      body.classList.remove('sw-portal-auf');
      pf.hidden = true;
      if (opener) opener.focus({ preventScroll: true });
    }, ruhig ? 0 : 450);
  }
  function fehler(form, text) {
    var p = form.querySelector('.sw-tp-fehler');
    p.textContent = text; p.hidden = !text;
  }
  function erwachen() {
    var ziel = pf.querySelector('input[name=redirect_to]').value || '/';
    try { sessionStorage.setItem('sw-portal-eintritt', '1'); } catch (x) {}
    body.classList.add('sw-portal-erwacht');
    if (ruhig) { setTimeout(function () { window.location.assign(ziel); }, 400); return; }
    // Zurück auf die Lage, die das Dashboard hat (gleiches Tor, gleiche Stelle), Kopf und Ticker kommen wieder –
    // dann Seitenwechsel; dort blendet nur die Dashboard-Oberfläche über das Portal ein (functions.php, sw-eintritt).
    setTimeout(function () { body.classList.remove('sw-portal-fahrt'); body.classList.add('sw-portal-zurueck'); }, 2000);
    setTimeout(function () { window.location.assign(ziel); }, 2750);
  }

  // Ziel nach dem Anmelden aus einem Link oder der Adresse (?redirect_to=…, functions.php sw_portal_url) – nur eigene Seiten
  function zielAus(such) {
    var r = new URLSearchParams(such).get('redirect_to');
    if (!r) return;
    try { var u = new URL(r, location.origin); if (u.origin !== location.origin) return; r = u.href; } catch (x) { return; }
    [].forEach.call(pf.querySelectorAll('input[name=redirect_to]'), function (i) { i.value = r; });
  }
  function artAus(href) { return /[?&](action=register|portal=registrieren)\b/.test(href) ? 'registrieren' : 'anmelden'; }

  document.addEventListener('click', function (e) {
    var a = e.target.closest('a[data-sw-portal], a[href*="wp-login.php"], a[href*="portal=anmelden"], a[href*="portal=registrieren"]');
    if (a && !a.closest('.sw-tp')) {
      var href = a.getAttribute('href') || '';
      if (a.dataset.swPortal || !/action=(lostpassword|logout|rp|resetpass)/.test(href)) {
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.button === 1) return;
        e.preventDefault();
        zielAus(href.split('?')[1] || '');
        auf(a.dataset.swPortal || artAus(href), a);
        return;
      }
    }
    var t = e.target.closest('[data-sw-tp-tab]');
    if (t) { tab(t.dataset.swTpTab); return; }
    if (e.target.closest('[data-sw-tp-zu]')) zu();
  });
  pf.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { zu(); return; }
    if (e.key === 'Tab') { // Fokus im Dialog halten
      var el = [].filter.call(pf.querySelectorAll('button, input:not([type=hidden]), a[href]'), function (x) { return !x.closest('[hidden]'); });
      var i = el.indexOf(document.activeElement);
      if (e.shiftKey && i <= 0) { e.preventDefault(); el[el.length - 1].focus(); }
      else if (!e.shiftKey && i === el.length - 1) { e.preventDefault(); el[0].focus(); }
    }
    if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && e.target.matches('[data-sw-tp-tab]')) {
      var n = e.target.dataset.swTpTab === 'anmelden' ? 'registrieren' : 'anmelden';
      tab(n); pf.querySelector('[data-sw-tp-tab="' + n + '"]').focus();
    }
  });
  addEventListener('resize', function () { if (offen) formLage(); });
  // Kurze Beschriftungen: der Hinweis in Klammern („höchstens 16 Zeichen, gilt auch im Spiel“) wandert als Platzhalter ins Feld
  [].forEach.call(pf.querySelectorAll('label[for]'), function (l) {
    var m = l.textContent.match(/^\s*(.+?)\s*\((.+)\)\s*$/), inp = document.getElementById(l.htmlFor);
    if (!m || !inp) return;
    l.textContent = m[1]; inp.placeholder = m[2].charAt(0).toUpperCase() + m[2].slice(1);
  });
  // Auge an jedem Passwortfeld (auch an den Feldern aus register_form): Passwort zeigen/verbergen
  [].forEach.call(pf.querySelectorAll('input[type=password]'), function (inp) {
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'sw-tp-auge'; b.setAttribute('aria-label', 'Passwort zeigen'); b.setAttribute('aria-pressed', 'false');
    b.addEventListener('click', function () {
      var zeigen = inp.type === 'password';
      inp.type = zeigen ? 'text' : 'password';
      b.setAttribute('aria-pressed', zeigen ? 'true' : 'false');
      b.setAttribute('aria-label', zeigen ? 'Passwort verbergen' : 'Passwort zeigen');
    });
    inp.parentNode.classList.add('sw-tp-mit-auge');
    inp.insertAdjacentElement('afterend', b);
  });

  [].forEach.call(pf.querySelectorAll('.sw-tp-form'), function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var leer = [].find.call(form.querySelectorAll('input[required]'), function (x) { return !x.value.trim(); });
      if (leer) { fehler(form, 'Bitte fülle alle Felder aus.'); leer.focus(); return; }
      var knopf = form.querySelector('.sw-tp-los'), text = knopf.textContent;
      knopf.disabled = true; knopf.textContent = 'Einen Moment …'; fehler(form, '');
      fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', redirect: 'manual' })
        .then(function (r) {
          if (r.type === 'opaqueredirect' || (r.status >= 300 && r.status < 400)) { erwachen(); return; }
          return r.text().then(function (html) {
            var d = new DOMParser().parseFromString(html, 'text/html'), m = d.getElementById('login_error');
            var t = m ? m.textContent.replace(/^\s*Fehler:\s*/i, '').replace(/\s+/g, ' ').trim() : '';
            fehler(form, t || 'Das hat nicht geklappt. Prüfe deine Angaben und versuche es noch einmal.');
            knopf.disabled = false; knopf.textContent = text;
          });
        })
        .catch(function () {
          fehler(form, 'Keine Verbindung zum Server. Versuche es gleich noch einmal.');
          knopf.disabled = false; knopf.textContent = text;
        });
    });
  });

  // Von einer Unterseite gekommen (/?portal=anmelden|registrieren&redirect_to=…): Portal gleich öffnen, Adresse aufräumen,
  // damit Neuladen oder Zurück nicht erneut öffnet
  var q = new URLSearchParams(location.search);
  if (/^(anmelden|registrieren)$/.test(q.get('portal') || '')) {
    zielAus(location.search);
    var art = artAus(location.search);
    ['portal', 'redirect_to', 'action', 'werber', 'reauth'].forEach(function (k) { q.delete(k); });
    try { history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q : '') + location.hash); } catch (x) {}
    requestAnimationFrame(function () { auf(art, null); });
  }
})();
