/*
 * Silberwacht – Wachkommando auf /stadtwache/ (features/wachdienst.php). Baut den Kasten [data-sw-wache]:
 * Kommandant und Stadt wählen, Stadtkarte mit festen Posten, eigene Soldaten (live aus dem Spiel), Aufstellung ändern,
 * Rufe beantworten, Wachbericht. Abfragen, Benachrichtigungen und „Zur Stelle!“ kommen aus app.js (window.swWache).
 */
(function () {
  'use strict';
  var G = window.swWache;
  var box = document.querySelector('[data-sw-wache]');
  if (!box || !G) return;
  var esc = G.esc, W = G.W || {};
  var msg = box.querySelector('[data-msg]'), btns = box.querySelector('[data-btns]'), lage = box.querySelector('[data-lage]');
  var nur = box.querySelector('[data-nur]'), wachen = box.querySelector('[data-wachen]');
  var ZUSTAND = { bereit: 'in der Kaserne', marsch: 'marschiert', posten: 'auf Posten', kampf: 'im Kampf', gefallen: 'gefallen', abzug: 'zieht ab', abgezogen: 'abgezogen',
    lager: 'im Heerlager', befohlen: 'bricht auf', angriff: 'stürmt' };
  var wahl = { kommandant: 0, stadt: -1, rolle: '', ziel: -1 }, markiert = -1, liveTimer = null, busy = false, bereitTimer = null;
  var titel = box.querySelector('[data-titel]');

  function stand() { return G.stand() || {}; }
  function setMsg(t) { msg.textContent = t; }

  // ---------------------------------------------------------------- Karte
  function karte(stadt, d, soldaten, nurAnsicht) {
    var posten = stadt.posten || {}, zaehl = {};
    (soldaten || []).forEach(function (s) { if (s.zustand !== 'gefallen') zaehl[s.post] = (zaehl[s.post] || 0) + 1; });
    var h = '<div class="sw-wkarte" data-karte><img src="' + esc(stadt.karte) + '" alt="Stadtkarte von ' + esc(stadt.name) + '" loading="lazy" width="1002" height="668">';
    Object.keys(posten).forEach(function (nr) {
      var p = posten[nr];
      if (p.art === 'kaserne' || p.art === 'lager') {
        h += '<span class="sw-wk-kaserne' + (p.art === 'lager' ? ' is-lager' : '') + '" style="left:' + p.px + '%;top:' + p.py + '%" title="' + esc(p.name) + '" aria-label="' + esc(p.name) + '">' +
          (p.art === 'lager' ? '⚔' : '⚑') + '</span>';
        return;
      }
      var n = zaehl[nr] || 0;
      if (nurAnsicht) {
        h += '<span class="sw-wk-post is-ansicht" style="left:' + p.px + '%;top:' + p.py + '%" title="' + esc(p.name) + '"><span>' + nr + '</span></span>';
        return;
      }
      h += '<button type="button" class="sw-wk-post' + (n ? ' is-besetzt' : '') + (markiert >= 0 ? ' is-ziel' : '') + '" data-post="' + nr + '" style="left:' + p.px + '%;top:' + p.py + '%" title="' +
        esc(p.name) + (n ? ' – ' + n + (n === 1 ? ' Soldat' : ' Soldaten') : '') + '"><span>' + nr + '</span>' + (n ? '<b>' + n + '</b>' : '') + '</button>';
    });
    (soldaten || []).forEach(function (s) {
      if (s.px == null) return;
      h += '<span class="sw-wk-mann is-' + s.zustand + (s.slot === markiert ? ' is-markiert' : '') + '" style="left:' + s.px + '%;top:' + s.py + '%" title="' +
        esc(s.name + ' – ' + (ZUSTAND[s.zustand] || s.zustand)) + '"></span>';
    });
    return h + '</div>';
  }
  function postenListe(stadt) {
    var posten = stadt.posten || {};
    return '<ol class="sw-wk-legende">' + Object.keys(posten).filter(function (nr) { return posten[nr].art === 'posten'; }).map(function (nr) {
      return '<li value="' + nr + '">' + esc(posten[nr].name) + '</li>';
    }).join('') + '</ol>';
  }

  // ---------------------------------------------------------------- Zeichnen
  function render() {
    var st = stand();
    lage.innerHTML = '';
    btns.innerHTML = '';
    nur.hidden = true;
    if (wachen && st.wachen != null) {
      var n = st.wachen | 0;
      wachen.textContent = n ? (n === 1 ? 'Gerade führt 1 Kommandant eine Wache.' : 'Gerade führen ' + n + ' Kommandanten eine Wache.') : 'Gerade hat niemand Wache.';
    }
    box.classList.toggle('is-on', !!st.on);
    var heer = st.on ? st.dienst && st.dienst.rolle === 'heer' : wahl.rolle === 'heer';
    box.classList.toggle('is-heer', !!heer);
    if (titel) titel.textContent = heer ? 'Heerlager des Kriegsherrn' : 'Wachkommando der Stadtwache';
    // Fraktion des Charakters zeigen wir nur als Info – sie bindet nicht
    if (!W.rest) {
      setMsg('Übernimm 12 Stunden ein Kommando, das im Spiel wirklich handelt: Als Wachhabender verteidigst du mit deinen Soldaten die Städte, als Kriegsherr stürmst du mit den Belagerern. Bei Belagerung und Appell rufen wir dich – meldest du dich innerhalb von 15 Minuten, verdienst du Ruhm. Dafür brauchst du dein Silberwacht-Konto.');
      btns.innerHTML = '<a class="wp-element-button" href="' + esc(W.login || '/wp-login.php') + '">Anmelden und Kommando übernehmen</a>';
      renderNur();
      return;
    }
    if (!G.canNotify) {
      setMsg('Dein Browser erlaubt hier keine Benachrichtigungen – ohne sie kann dich die Wache nicht rufen. Sie funktionieren nur über eine sichere Verbindung (https).');
      return;
    }
    if (Notification.permission === 'denied') {
      setMsg('Du hast Benachrichtigungen für Silberwacht blockiert. Erlaube sie in den Website-Einstellungen deines Browsers und lade die Seite neu – dann kannst du ein Kommando übernehmen.');
      return;
    }
    if (st.on && st.dienst && st.dienst.rolle === 'heer') renderHeer(st);
    else if (st.on) renderDienst(st); else renderAuswahl(st);
    G.tick();
  }

  // Namensgeber im Dienst wechseln (eigene Charaktere)
  function namenswahl(d) {
    var c = d.chars || [];
    if (c.length < 2) return '';
    return '<label class="sw-wk-namenswahl">Deine Truppe kämpft im Namen von <select data-feld="kname">' + c.map(function (x) {
      return '<option value="' + x.guid + '"' + (x.guid === d.kommandant_guid ? ' selected' : '') + '>' + esc(x.name) + ' (Stufe ' + x.level + ')</option>';
    }).join('') + '</select></label>';
  }

  function nachricht() {
    if (!G.nachricht) return '';
    return '<p class="sw-wache-ok' + (G.nachrichtFehler ? ' is-fehler' : '') + '">' + esc(G.nachricht) + '</p>';
  }

  function letzter(st) {
    var l = st.letzter;
    if (!l) return '';
    var t = 'Dein letzter Dienst' + (l.kommandant ? ' als Kommandant ' + l.kommandant : '') + (l.stadt ? ' in ' + l.stadt : '') + ': ' +
      G.uhr(l.start, true) + ' bis ' + G.uhr(l.abbruch || l.ende, true) + ' · ' + l.verdient + ' Ruhm · ' +
      (l.abbruch ? 'vorzeitig beendet, kein Sold' : l.sold ? 'Sold erhalten' : l.verpasst ? (l.verpasst === 1 ? '1 Ruf' : l.verpasst + ' Rufe') + ' verpasst, kein Sold' : 'abgerechnet') +
      (l.beute_kills ? ' · ' + l.beute_kills + ' Belagerer erschlagen' : '') + '.';
    if (l.gefallene && l.gefallene.length) t += ' Gefallen: ' + l.gefallene.join(', ') + ' – Rekruten sind nachgerückt.';
    return '<p class="sw-wache-letzter">' + esc(t) + '</p>';
  }

  function renderAuswahl(st) {
    var a = st.auswahl || {}, chars = a.chars || [], staedte = st.staedte || {};
    setMsg('Übernimm 12 Stunden ein Kommando, das im Spiel wirklich handelt: Als Wachhabender verteidigst du mit deinen Soldaten die Städte, als Kriegsherr stürmst du mit den Belagerern. Bei Belagerung und Appell rufen wir dich – meldest du dich innerhalb von 15 Minuten, verdienst du Ruhm.');

    renderNur();
    if (!Object.keys(staedte).length) {
      lage.innerHTML = nachricht() + '<p class="sw-muted">Die Kasernen melden sich gerade nicht – der Spielserver ist vermutlich nicht erreichbar.</p>' + letzter(st);
      return;
    }
    if (!chars.length) {
      lage.innerHTML = nachricht() + '<p class="sw-muted">Zum Kommandanten taugt nur einer deiner Charaktere – leg im Spiel einen an, dann kannst du hier Wache übernehmen.</p>' + letzter(st);
      return;
    }
    if (!chars.some(function (c) { return c.guid === wahl.kommandant; })) {
      var z = a.zuletzt || {};
      wahl.kommandant = chars.some(function (c) { return c.guid === z.kommandant; }) ? z.kommandant : chars[0].guid;
    }
    var k = chars.filter(function (c) { return c.guid === wahl.kommandant; })[0];
    if (!wahl.rolle) wahl.rolle = (a.zuletzt || {}).rolle === 'heer' ? 'heer' : 'wache';
    var rollen = '<div class="sw-wk-rollen" role="radiogroup" aria-label="Rolle">' +
      '<button type="button" role="radio" aria-checked="' + (wahl.rolle === 'wache') + '" data-rolle="wache"><strong>🛡 Wachhabender</strong>' +
      '<span>Verteidige die Städte: Deine Soldaten beziehen Posten auf dem Weg der Belagerer und eilen bei Alarm in die belagerte Stadt.</span></button>' +
      '<button type="button" role="radio" aria-checked="' + (wahl.rolle === 'heer') + '" data-rolle="heer"><strong>⚔ Kriegsherr</strong>' +
      '<span>Schließ dich den Belagerern an: Schick deine Krieger einzeln oder in Wellen in den Sturm auf die belagerte Stadt.</span></button></div>';
    if (wahl.rolle === 'heer') {
      var w0 = st.werte || {};
      var kh = (a.kader || {}).heer || [];
      var alle = Object.keys(staedte).map(function (id) { return staedte[id].name; });
      lage.innerHTML = nachricht() + rollen + '<div class="sw-wk-form"><label>Kriegsherr<select data-feld="kommandant">' + chars.map(function (c) {
          return '<option value="' + c.guid + '"' + (c.guid === wahl.kommandant ? ' selected' : '') + '>' + esc(c.name) + ' (Stufe ' + c.level + ', ' + (c.fraktion === 'A' ? 'Allianz' : 'Horde') + ')</option>';
        }).join('') + '</select></label></div>' +
        '<p class="sw-wk-trupp-vorschau"><strong>Dein Heer (' + (a.kontingent | 0) + ' Krieger):</strong> ' + esc(kh.join(', ')) + '.</p>' +
        '<ul class="sw-wk-regeln"><li>Ziel ist jede Stadt, die gerade belagert wird (' + esc(alle.join(', ')) + ') – egal welcher Fraktion, aber nur während der Kampfphase.</li>' +
        '<li>Deine Krieger (Stufe 58) kämpfen in den Farben des Belagerungsheers, sammeln sich bei ihm und stürmen über seinen Weg zum Stadtherrn. Die Soldaten der Wachhabenden stehen auf Stufe 60.</li>' +
        '<li>Laufen zwei Belagerungen gleichzeitig, wählst du das Ziel – du kannst dein Heer auch aufteilen.</li>' +
        '<li>Nach jedem Befehl brauchen deine Hauptleute ' + (w0.heer_takt || 15) + ' Sekunden je losgeschicktem Krieger, bis der nächste Befehl geht.</li>' +
        '<li>Vor einer Stadt stehen höchstens ' + (w0.heer_max || 30) + ' Krieger aller Kriegsherren zugleich. Gefallene fehlen bis Dienstende, Überlebende kehren nach der Schlacht ins Heerlager zurück.</li></ul>' + letzter(st);
      btns.innerHTML = '<button type="button" class="wp-element-button" data-do="antreten">Heer aufstellen (12 Stunden)</button>';
      return;
    }
    var eigene = Object.keys(staedte); // keine Fraktionsbindung: jede der acht Belagerungsstädte
    if (eigene.indexOf(String(wahl.stadt)) < 0) {
      var zs = (a.zuletzt || {}).stadt;
      wahl.stadt = eigene.indexOf(String(zs)) >= 0 ? zs : Number(eigene[0]);
    }
    var stark = st.staerke || {};
    var h = nachricht() + rollen + '<div class="sw-wk-form">' +
      '<label>Wachhabender<select data-feld="kommandant">' + chars.map(function (c) {
        return '<option value="' + c.guid + '"' + (c.guid === wahl.kommandant ? ' selected' : '') + '>' + esc(c.name) + ' (Stufe ' + c.level + ', ' + (c.fraktion === 'A' ? 'Allianz' : 'Horde') + ')</option>';
      }).join('') + '</select></label>' +
      '<label>Stadt<select data-feld="stadt">' + eigene.map(function (id) {
        var n = stark[id] | 0;
        return '<option value="' + id + '"' + (Number(id) === wahl.stadt ? ' selected' : '') + '>' + esc(staedte[id].name) + (n ? ' – ' + n + ' Soldaten im Dienst' : '') + '</option>';
      }).join('') + '</select></label></div>';
    var kader = (a.kader || {}).wache || [];
    h += '<p class="sw-wk-trupp-vorschau"><strong>Dein Trupp (' + (a.kontingent | 0) + ' Soldaten):</strong> ' + esc(kader.join(', ')) +
      '. <span class="sw-muted">Sie tragen die Farben der Stadt, in der sie stehen. Bei jeder Belagerung – egal welcher Stadt – rufen wir dich; mit „Zur Stelle!“ verlegst du die Truppe dorthin. ' +
      'Je zwei ehrenhaft beendete Dienste bekommst du einen Soldaten mehr (bis 10). Wer Belagerer erschlägt, steigt im Rang.</span></p>';
    var stadt = staedte[wahl.stadt];
    if (stadt) h += '<div class="sw-wk-wrap">' + karte(stadt, null, null) + postenListe(stadt) + '</div>' +
      '<p class="sw-muted sw-wk-hinweis">⚑ Kaserne – hier rücken deine Soldaten aus. Die Posten liegen am Weg, den Belagerer zum Stadtherrn nehmen.</p>';
    h += letzter(st);
    lage.innerHTML = h;
    btns.innerHTML = '<button type="button" class="wp-element-button" data-do="antreten">Kommando übernehmen (12 Stunden)</button>';
  }

  function renderDienst(st) {
    var d = st.dienst || {}, w = st.werte || {}, stadt = (st.staedte || {})[d.stadt] || null, soldaten = d.soldaten || [];
    setMsg('Wachhabender ' + d.kommandant + ' · Wache in ' + d.stadtname + ' bis ' + G.uhr(d.ende, true) + ' – noch ' + G.dauer(d.ende - G.nowS()) +
      '. Lass einen Tab mit Silberwacht offen, damit dich der Ruf erreicht.');
    btns.innerHTML = '<button type="button" class="wp-element-button is-on" data-do="abtreten">Dienst vorzeitig beenden</button>';
    var h = '';
    (st.offen || []).forEach(function (o) {
      var text = o.art === 'appell' ? 'Appell der Stadtwache!' : 'Alarm: ' + o.name + ' wird belagert!';
      var plus = o.art === 'appell' ? w.appell : w.alarm;
      h += '<div class="sw-wache-offen"><span><strong>' + esc(text) + '</strong> ' + (o.verlegen ? 'Melde dich, dann marschiert deine Truppe dorthin' : o.art === 'alarm' ? 'Deine Truppe steht schon dort – melde dich' : 'Melde dich') +
        ' – noch <span data-frist="' + o.bis + '">' + G.mmss(o.bis - G.nowS()) + '</span> (+' + plus + ' Ruhm)</span>' +
        '<button type="button" class="wp-element-button" data-do="melden"' + (o.art === 'alarm' ? ' data-stadt="' + o.stadt + '"' : '') + '>' +
        (o.verlegen ? 'Zur Stelle – nach ' + esc(o.name) : 'Zur Stelle!') + '</button></div>';
    });
    h += nachricht() + namenswahl(d);
    if (stadt) {
      var markiertName = markiert >= 0 ? (soldaten.filter(function (s) { return s.slot === markiert; })[0] || {}).name : '';
      h += '<p class="sw-wk-hinweis">' + (markiertName ? 'Klicke auf der Karte den Posten an, den <strong>' + esc(markiertName) + '</strong> beziehen soll.'
        : 'Wähle unten einen Soldaten und dann auf der Karte seinen Posten – oder stell ihn direkt in der Liste um.') + '</p>';
      h += '<div class="sw-wk-wrap">' + karte(stadt, d, soldaten) + postenListe(stadt) + '</div>';
    }
    var posten = stadt ? stadt.posten : {};
    h += '<table class="sw-wk-trupp"><thead><tr><th>Soldat</th><th>Lage</th><th>Posten</th><th title="Gegner erschlagen">⚔</th></tr></thead><tbody>' +
      soldaten.map(function (s) {
        var tot = s.zustand === 'gefallen';
        return '<tr class="' + (s.slot === markiert ? 'is-markiert ' : '') + (tot ? 'is-tot' : '') + '" data-slot="' + s.slot + '">' +
          '<td><button type="button" class="sw-wk-name" data-waehle="' + s.slot + '"' + (tot ? ' disabled' : '') + '>' + esc(s.name) + '</button></td>' +
          '<td><span class="sw-wk-z is-' + s.zustand + '">' + esc(ZUSTAND[s.zustand] || s.zustand) + '</span></td>' +
          '<td>' + (tot ? esc(posten[s.post] ? posten[s.post].name : '') : '<select data-slot-post="' + s.slot + '" aria-label="Posten für ' + esc(s.name) + '">' +
            Object.keys(posten).filter(function (nr) { return posten[nr].art === 'posten'; }).map(function (nr) {
              return '<option value="' + nr + '"' + (Number(nr) === s.post ? ' selected' : '') + '>' + nr + ' · ' + esc(posten[nr].name) + '</option>';
            }).join('') + '</select>') + '</td>' +
          '<td>' + (s.kills | 0) + (s.kills_bel ? ' <small title="davon Belagerer">(' + s.kills_bel + ')</small>' : '') + '</td></tr>';
      }).join('') + '</tbody></table>';
    var z = '<li>Appelle: <strong>' + d.appelle_ok + ' von ' + d.appelle + '</strong> beantwortet' +
      (d.appelle_verpasst ? ' · <span class="sw-wache-miss">' + d.appelle_verpasst + ' verpasst</span>' : '') +
      (d.appelle_ok + d.appelle_verpasst < d.appelle ? ' – der nächste kommt unangekündigt' : '') + '</li>';
    (d.alarme || []).forEach(function (a) {
      z += '<li>Alarm in <strong>' + esc(a.name) + '</strong>: ' + (a.ok ? 'gemeldet' + (a.einsatz ? ', selbst mitgekämpft' : '') : a.verpasst ? '<span class="sw-wache-miss">verpasst</span>' : 'offen') + '</li>';
    });
    if (!(d.alarme || []).length) z += '<li>Noch keine Belagerung in deinem Dienst.</li>';
    z += '<li>Beute: <strong>' + (d.beute_kills | 0) + '</strong> Belagerer erschlagen (+' + (d.beute | 0) + ' Ruhm bei Dienstende)</li>';
    z += '<li>Bisher verdient: <strong>' + (d.verdient | 0) + ' Ruhm</strong>' +
      (d.appelle_verpasst || (d.alarme || []).some(function (a) { return a.verpasst; }) ? ' – kein Sold mehr, ein Ruf wurde verpasst' : ' – dazu ' + w.sold + ' Sold, wenn alles klappt') + '</li>';
    h += '<ul class="sw-wache-stand">' + z + '</ul>';
    if ((d.bericht || []).length) {
      h += '<details class="sw-wk-bericht" open><summary>Wachbericht</summary><ul>' + d.bericht.map(function (b) {
        return '<li class="is-' + esc(b.art) + '"><time>' + esc(G.uhr(b.ts).replace(' Uhr', '')) + '</time> ' + esc(b.text) + '</li>';
      }).join('') + '</ul></details>';
    }
    h += letzter(st);
    lage.innerHTML = h;
  }

  function renderHeer(st) {
    var d = st.dienst || {}, w = st.werte || {}, ziele = d.ziele || [], soldaten = d.soldaten || [];
    setMsg('Kriegsherr ' + d.kommandant + ' · Heerlager bis ' + G.uhr(d.ende, true) + ' – noch ' + G.dauer(d.ende - G.nowS()) +
      '. Lass einen Tab mit Silberwacht offen, damit dich der Ruf zur Schlacht erreicht.');
    btns.innerHTML = '<button type="button" class="wp-element-button is-on" data-do="abtreten">Heer vorzeitig auflösen</button>';
    var h = '';
    (st.offen || []).forEach(function (o) {
      var text = o.art === 'appell' ? 'Appell im Heerlager!' : 'Sturm auf ' + o.name + '!';
      h += '<div class="sw-wache-offen"><span><strong>' + esc(text) + '</strong> Melde dich – noch <span data-frist="' + o.bis + '">' + G.mmss(o.bis - G.nowS()) +
        '</span> (+' + (o.art === 'appell' ? w.appell : w.alarm) + ' Ruhm)</span><button type="button" class="wp-element-button" data-do="melden">Zur Stelle!</button></div>';
    });
    h += nachricht() + namenswahl(d);
    var bereit = soldaten.filter(function (s) { return s.zustand === 'lager'; });
    if (!ziele.length) {
      h += '<p class="sw-wk-hinweis">Gerade wird keine gegnerische Stadt belagert. Sobald der Sturm beginnt, rufen wir dich – dann kannst du deine Krieger losschicken.</p>';
    } else {
      if (!ziele.some(function (z) { return z.stadt === wahl.ziel; })) wahl.ziel = ziele[0].stadt;
      var ziel = ziele.filter(function (z) { return z.stadt === wahl.ziel; })[0];
      var wartet = (d.bereit_ab | 0) - G.nowS();
      h += '<div class="sw-wk-ziel">' + (ziele.length > 1 ? '<label>Ziel <select data-feld="ziel">' + ziele.map(function (z) {
        return '<option value="' + z.stadt + '"' + (z.stadt === wahl.ziel ? ' selected' : '') + '>' + esc(z.name) + '</option>';
      }).join('') + '</select></label> ' : '') +
        '<strong>Sturm auf ' + esc(ziel.name) + '</strong> · ' + ziel.angreifer + ' Angreifer gegen ' + ziel.verteidiger + ' Verteidiger · noch ' + G.mmss(ziel.remaining) + '</div>';
      var opts = '';
      for (var i = bereit.length; i >= 2; i--) opts += '<option value="' + i + '">' + i + ' Krieger</option>';
      h += '<div class="sw-wk-befehl">' + (wartet > 0
        ? '<span class="sw-muted">Deine Hauptleute ordnen die Reihen – nächster Befehl in <span data-frist="' + d.bereit_ab + '">' + G.mmss(wartet) + '</span>.</span>'
        : bereit.length ? (bereit.length >= 2 ? '<label>Welle <select data-welle>' + opts + '</select></label> <button type="button" class="wp-element-button" data-do="welle">Welle losschicken</button> ' : '') +
          '<span class="sw-muted">oder einzeln aus der Liste.</span>'
        : '<span class="sw-muted">Kein Krieger mehr im Heerlager – alle stürmen oder sind gefallen.</span>') + '</div>';
      var stadt = (st.staedte || {})[wahl.ziel];
      if (stadt) h += '<div class="sw-wk-wrap">' + karte(stadt, d, soldaten.filter(function (s) { return s.stadt === wahl.ziel; }), true) + '</div>' +
        '<p class="sw-muted sw-wk-hinweis">⚔ Sammelplatz der Belagerer – von hier stürmen deine Krieger über die nummerierten Wegpunkte bis zur Thronwache.</p>';
      bereitTimer && clearTimeout(bereitTimer);
      if (wartet > 0) bereitTimer = setTimeout(render, wartet * 1000 + 300);
    }
    var kannSenden = ziele.length && (d.bereit_ab | 0) <= G.nowS();
    h += '<table class="sw-wk-trupp"><thead><tr><th>Krieger</th><th>Lage</th><th></th><th title="Gegner erschlagen">⚔</th></tr></thead><tbody>' +
      soldaten.map(function (s) {
        var tot = s.zustand === 'gefallen';
        return '<tr class="' + (tot ? 'is-tot' : '') + '"><td><span class="sw-wk-name' + (tot ? '' : ' is-heer') + '">' + esc(s.name) + '</span></td>' +
          '<td><span class="sw-wk-z is-' + s.zustand + '">' + esc(ZUSTAND[s.zustand] || s.zustand) + '</span></td>' +
          '<td>' + (s.zustand === 'lager' && kannSenden ? '<button type="button" class="sw-wk-einzeln" data-do="einzeln" data-slot="' + s.slot + '">Einzeln losschicken</button>' : '') + '</td>' +
          '<td>' + (s.kills | 0) + '</td></tr>';
      }).join('') + '</tbody></table>';
    var z = '<li>Appelle: <strong>' + d.appelle_ok + ' von ' + d.appelle + '</strong> beantwortet' +
      (d.appelle_verpasst ? ' · <span class="sw-wache-miss">' + d.appelle_verpasst + ' verpasst</span>' : '') + '</li>';
    (d.alarme || []).forEach(function (a) {
      z += '<li>Sturm auf <strong>' + esc(a.name) + '</strong>: ' + (a.ok ? 'gemeldet' + (a.einsatz ? ', selbst mitgekämpft' : '') : a.verpasst ? '<span class="sw-wache-miss">verpasst</span>' : 'offen') + '</li>';
    });
    z += '<li>Beute: <strong>' + (d.beute_kills | 0) + '</strong> Verteidiger erschlagen (+' + (d.beute | 0) + ' Ruhm bei Dienstende)</li>';
    z += '<li>Bisher verdient: <strong>' + (d.verdient | 0) + ' Ruhm</strong>' +
      (d.appelle_verpasst || (d.alarme || []).some(function (a) { return a.verpasst; }) ? ' – kein Sold mehr, ein Ruf wurde verpasst' : ' – dazu ' + w.sold + ' Sold, wenn alles klappt') + '</li>';
    h += '<ul class="sw-wache-stand">' + z + '</ul>';
    if ((d.bericht || []).length) {
      h += '<details class="sw-wk-bericht" open><summary>Kriegsbericht</summary><ul>' + d.bericht.map(function (b) {
        return '<li class="is-' + esc(b.art) + '"><time>' + esc(G.uhr(b.ts).replace(' Uhr', '')) + '</time> ' + esc(b.text) + '</li>';
      }).join('') + '</ul></details>';
    }
    h += letzter(st);
    lage.innerHTML = h;
  }

  // Einfacher Belagerungsalarm ohne Dienst bleibt als kleiner Schalter
  function renderNur() {
    if (!G.canNotify || Notification.permission === 'denied' || stand().on) return;
    nur.hidden = false;
    nur.textContent = G.plain.enabled() ? 'Einfachen Belagerungsalarm ausschalten' : 'Nur Belagerungsalarm, ohne Dienst';
  }

  // ---------------------------------------------------------------- Befehle
  function fehler(e) {
    G.nachricht = e && e.fehler && e.fehler !== 'login' ? e.fehler : e && e.fehler === 'login' ? 'Du bist nicht mehr angemeldet – lade die Seite neu.' : 'Das hat nicht geklappt. Lade die Seite neu und versuch es noch einmal.';
    G.nachrichtFehler = true;
    if (e && typeof e.on !== 'undefined') G.apply(e); else render();
  }
  function befehl(path, data, ok) {
    if (busy) return Promise.resolve();
    busy = true;
    return G.api(path, 'POST', data).then(function (j) {
      busy = false;
      G.nachrichtFehler = !!j.fehler;
      G.nachricht = j.fehler || (ok ? ok(j) : '');
      G.apply(j);
    }).catch(function (e) { busy = false; fehler(e); });
  }

  box.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t.matches('[data-feld]')) {
      if (t.matches('[data-welle]')) return;
      if (t.getAttribute('data-feld') === 'kname') {
        return befehl('kommandant', { kommandant: Number(t.value) }, function (j) { return 'Deine Truppe kämpft jetzt im Namen von ' + j.dienst.kommandant + '.'; });
      }
      wahl[t.getAttribute('data-feld')] = Number(t.value);
      if (t.getAttribute('data-feld') === 'kommandant') wahl.stadt = -1;
      G.nachricht = '';
      render();
    } else if (t.matches('[data-slot-post]')) {
      var slot = Number(t.getAttribute('data-slot-post')), post = Number(t.value);
      befehl('aufstellen', { slot: slot, post: post }, function () { return ''; });
    }
  });

  box.addEventListener('click', function (ev) {
    var b = ev.target.closest('button');
    if (!b || b.disabled) return;
    if (b.hasAttribute('data-nur')) {
      if (G.plain.enabled()) { G.plain.stop(); return render(); }
      return G.ask().then(function (ok) { if (ok) G.plain.an(); render(); });
    }
    if (b.hasAttribute('data-rolle')) {
      wahl.rolle = b.getAttribute('data-rolle');
      G.nachricht = '';
      return render();
    }
    if (b.getAttribute('data-do') === 'einzeln' || b.getAttribute('data-do') === 'welle') {
      var st = stand(), sold = ((st.dienst || {}).soldaten || []).filter(function (x) { return x.zustand === 'lager'; });
      var n = 1, slots;
      if (b.getAttribute('data-do') === 'welle') {
        var sel = box.querySelector('[data-welle]');
        n = sel ? Number(sel.value) : sold.length;
        slots = sold.slice(0, n).map(function (x) { return x.slot; });
      } else slots = [Number(b.getAttribute('data-slot'))];
      b.disabled = true;
      return befehl('senden', { stadt: wahl.ziel, slots: slots }, function (j) {
        var g = j.gesendet | 0;
        return g === 1 ? 'Ein Krieger stürmt los!' : g + ' Krieger stürmen als Welle los!';
      });
    }
    if (b.hasAttribute('data-waehle')) {
      var s = Number(b.getAttribute('data-waehle'));
      markiert = markiert === s ? -1 : s;
      return render();
    }
    if (b.hasAttribute('data-post')) {
      if (markiert < 0 || !stand().on) return;
      var slot = markiert;
      markiert = -1;
      var p = Number(b.getAttribute('data-post'));
      return befehl('aufstellen', { slot: slot, post: p }, function (j) {
        var st = (j.staedte || {})[j.dienst && j.dienst.stadt];
        return 'Befehl erteilt: auf zum Posten ' + (st && st.posten[p] ? st.posten[p].name : p) + '.';
      });
    }
    var what = b.getAttribute('data-do');
    if (what === 'melden') { b.disabled = true; return G.melden(b.hasAttribute('data-stadt') ? Number(b.getAttribute('data-stadt')) : -1).catch(fehler); }
    if (what === 'abtreten') {
      var istHeer = (stand().dienst || {}).rolle === 'heer';
      if (!window.confirm(istHeer ? 'Heer wirklich vorzeitig auflösen? Krieger im Sturm ziehen sich zurück. Bisher verdienter Ruhm bleibt dir, aber den Sold gibt es dann nicht.'
        : 'Dienst wirklich vorzeitig beenden? Deine Soldaten kehren in die Kaserne zurück. Bisher verdienter Ruhm bleibt dir, aber den Sold gibt es dann nicht.')) return;
      return befehl('abtreten', null, function () { return istHeer ? 'Das Heer ist aufgelöst.' : 'Wachablösung – deine Soldaten kehren in die Kaserne zurück.'; });
    }
    if (what === 'antreten') {
      b.disabled = true;
      return G.ask().then(function (ok) {
        if (!ok) { b.disabled = false; return render(); }
        return befehl('antreten', { kommandant: wahl.kommandant, stadt: wahl.stadt, rolle: wahl.rolle }, function (j) {
          var heer = j.dienst && j.dienst.rolle === 'heer';
          if (j.dienst) G.notify(heer ? 'Heer aufgestellt' : 'Kommando übernommen', 'Bis ' + G.uhr(j.dienst.ende, true) + (heer ? ' rufen wir dich, sobald eine gegnerische Stadt belagert wird.' : ' ruft dich die Stadtwache.') +
            ' So sieht ein Ruf aus – tippen heißt „Zur Stelle!“.', 'sw-wache-test', location.pathname);
          return heer ? 'Dein Heer lagert und wartet auf die nächste Belagerung.' : 'Deine Soldaten rücken aus der Kaserne aus. Verfolge ihren Marsch auf der Karte.';
        });
      });
    }
  });

  // Live: solange der Dienst läuft und die Seite sichtbar ist, alle 10 s Truppe und Bericht holen
  function live() {
    if (liveTimer) { clearInterval(liveTimer); liveTimer = null; }
    if (!stand().on || !W.rest) return;
    liveTimer = setInterval(function () {
      if (document.hidden || busy) return;
      G.api('dienst?voll=1', 'GET').then(G.apply).catch(function () {});
    }, 10000);
  }
  // Nicht neu zeichnen, während eine Auswahlliste offen ist – sonst klappt sie dem Spieler unter dem Finger zu
  var spaeter = false;
  function inAuswahl() { var a = document.activeElement; return a && a.tagName === 'SELECT' && box.contains(a); }
  box.addEventListener('focusout', function () { setTimeout(function () { if (spaeter && !inAuswahl()) { spaeter = false; render(); } }, 0); });
  document.addEventListener('sw-wache', function () {
    if (inAuswahl()) spaeter = true; else render();
    live();
  });
  render();
  live();
})();
