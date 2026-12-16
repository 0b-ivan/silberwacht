/*
 * Gegenstands-Tooltip wie im Spiel (deutsch) aus Rohwerten von item_template.
 * Eingabe: { name, quality, ilvl, t: { inv, cls, sub, armor, dmg:[min,max], delay, req, bond, stats:[[typ, wert], …] } }
 * Genutzt von den Website-Seiten (portal.js); die Weltkarte (livemap.js) hat dieselbe Logik eingebaut.
 */
(function () {
  'use strict';
  var QUALITY = ['#9d9d9d', '#ffffff', '#1eff00', '#0070dd', '#a335ee', '#ff8000', '#e6cc80', '#e6cc80'];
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
    18: 'Tasche', 19: 'Wappenrock', 20: 'Brust', 21: 'Waffenhand', 22: 'Schildhand', 23: 'In der Schildhand geführt',
    25: 'Wurfwaffe', 26: 'Distanz', 28: 'Relikt',
  };
  var ARMOR = { 1: 'Stoff', 2: 'Leder', 3: 'Schwere Rüstung', 4: 'Platte', 6: 'Schild', 7: 'Buchband', 8: 'Götze', 9: 'Totem', 10: 'Siegel' };
  var WEAPON = {
    0: 'Axt', 1: 'Axt', 2: 'Bogen', 3: 'Schusswaffe', 4: 'Streitkolben', 5: 'Streitkolben', 6: 'Stangenwaffe', 7: 'Schwert',
    8: 'Schwert', 10: 'Stab', 13: 'Faustwaffe', 14: 'Verschiedenes', 15: 'Dolch', 16: 'Wurfwaffe', 17: 'Speer', 18: 'Armbrust',
    19: 'Zauberstab', 20: 'Angelrute',
  };
  var BOND = { 1: 'Wird beim Aufheben gebunden', 2: 'Wird beim Anlegen gebunden', 3: 'Wird bei Benutzung gebunden', 4: 'Questgegenstand' };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function num(n) { return Number(n || 0).toLocaleString('de-DE'); }

  function tip(it) {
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
    if (t.armor) h += '<div>' + num(t.armor) + ' Rüstung</div>';
    (t.stats || []).forEach(function (st) {
      var name = STAT[st[0]] || 'Wert ' + st[0];
      h += st[0] >= 3 && st[0] <= 7
        ? '<div>' + (st[1] > 0 ? '+' : '') + st[1] + ' ' + esc(name) + '</div>'
        : '<div class="g">Anlegen: Erhöht ' + esc(name) + ' um ' + st[1] + '.</div>';
    });
    if (t.req > 1) h += '<div>Benötigt Stufe ' + t.req + '</div>';
    h += '<div class="y">Gegenstandsstufe ' + it.ilvl + '</div>';
    // wie im Spiel beim Händler: was er für ein Stück zahlt (it.sell = Händler-Verkaufspreis in Kupfer)
    if (it.sell > 0) h += '<div class="it-sell">Verkaufspreis: ' + money(it.sell) + '</div>';
    else if (it.sell === 0) h += '<div class="it-sell">Kein Verkaufspreis</div>';
    // Seite in der Wissensdatenbank (it.wdb = URL, nur wenn es die Seite gibt – sw_wdb_item_urls in features/wissen.php)
    if (it.wdb) h += '<div class="it-wdb" style="margin-top:.35rem"><a href="' + esc(it.wdb) + '" style="color:#ffd100">📖 In der Wissensdatenbank →</a></div>';
    return h + '</div>';
  }

  function money(c) {
    var g = Math.floor(c / 10000), s = Math.floor(c % 10000 / 100), k = c % 100;
    return (g ? '<span class="coin g">' + num(g) + '</span> ' : '') + (g || s ? '<span class="coin s">' + s + '</span> ' : '') +
      '<span class="coin k">' + k + '</span>';
  }

  window.SwItemTip = { tip: tip, esc: esc, num: num, money: money, QUALITY: QUALITY };
})();
