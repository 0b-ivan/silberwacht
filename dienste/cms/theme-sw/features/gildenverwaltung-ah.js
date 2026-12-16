/*
 * Auktionshaus der Website – Gildenmodus (features/gildenverwaltung.php, REST sw-gilde/v1).
 * Wer in einer Gilde mit Schatzmeister ist, erteilt hier Aufträge: Ware aus dem Gildenlager „an Händler“ oder
 * „über Auktionator“ verkaufen, ein Angebot für die Gilde kaufen, Kaufaufträge mit Höchstpreis, Händlerware kaufen.
 * Ausgeführt wird im Spiel vom Schatzmeister-Bot (mod-playerbots 0020).
 */
(function () {
  'use strict';
  var C = window.SW_GV_AH;
  var T = window.SwItemTip;
  var form = document.querySelector('[data-sw-ah]');
  if (!C || !C.gilden || !C.gilden.length || !form || !T) return;
  var esc = T.esc;
  var Q = T.QUALITY;
  var url = new URLSearchParams(location.search);
  var cur = C.gilden[0];
  C.gilden.forEach(function (g) { if (String(g.gilde) === url.get('gilde') && (!url.get('char') || String(g.char) === url.get('char'))) cur = g; });
  var HOUSE = { 2: 'Allianz', 6: 'Horde', 7: 'Neutral (Beutebucht)' };

  function money(c) {
    c = Math.max(0, Math.round(c || 0));
    var g = Math.floor(c / 10000), s = Math.floor(c % 10000 / 100), k = c % 100;
    return (g ? '<span class="coin g">' + T.num(g) + '</span> ' : '') + (g || s ? '<span class="coin s">' + s + '</span> ' : '') + '<span class="coin k">' + k + '</span>';
  }
  function moneyFields(name, c) {
    c = Math.max(0, Math.round(c || 0));
    return '<span class="sw-range" data-money="' + name + '"><input type="number" min="0" value="' + Math.floor(c / 10000) + '" aria-label="Gold" style="width:5.5em"> g ' +
      '<input type="number" min="0" max="99" value="' + Math.floor(c % 10000 / 100) + '" aria-label="Silber" style="width:4em"> s ' +
      '<input type="number" min="0" max="99" value="' + (c % 100) + '" aria-label="Kupfer" style="width:4em"> k</span>';
  }
  function readMoney(root, name) {
    var w = root.querySelector('[data-money="' + name + '"]');
    if (!w) return 0;
    var i = w.querySelectorAll('input');
    return (Number(i[0].value) || 0) * 10000 + (Number(i[1].value) || 0) * 100 + (Number(i[2].value) || 0);
  }
  function api(path, opts) {
    opts = opts || {};
    var q = new URLSearchParams(opts.query || {});
    q.set('gilde', cur.gilde);
    q.set('char', cur.char);
    var init = { credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce } };
    if (opts.body) {
      init.method = 'POST';
      init.headers['Content-Type'] = 'application/json';
      var b = Object.assign({ gilde: cur.gilde, char: cur.char }, opts.body);
      init.body = JSON.stringify(b);
    }
    return fetch(C.rest + path + (opts.body ? '' : '?' + q.toString()), init).then(function (r) {
      return r.json().then(function (j) {
        if (!r.ok) throw new Error(j && j.message ? j.message : 'HTTP ' + r.status);
        return j;
      });
    });
  }
  function icon(it) { return it.icon ? '<img src="' + esc(it.icon) + '" alt="" loading="lazy">' : '<span style="width:32px"></span>'; }
  function tabOptions(sel) {
    return cur.faecher.map(function (f) { return '<option value="' + f.id + '"' + (f.id === sel ? ' selected' : '') + '>' + esc(f.name) + '</option>'; }).join('');
  }
  function houseSelect() {
    return '<label>Auktionshaus<select name="haus"><option value="' + cur.haus + '">' + esc(HOUSE[cur.haus] + ' – ' + cur.stadt) +
      '</option><option value="7">' + esc(HOUSE[7]) + '</option></select></label>';
  }
  function marketText(m) {
    if (!m) return 'Gerade kein Angebot im Auktionshaus.';
    return 'Im Auktionshaus: ' + m.n + (m.n === 1 ? ' Angebot' : ' Angebote') + ' ab ' + money(m.min) + ', Mitte ' + money(m.median) + ' je Stück.';
  }

  // ---------------------------------------------------------------- Rahmen
  var box = document.createElement('section');
  box.className = 'gv-ah';
  form.parentNode.insertBefore(box, form);
  var panel, tab = url.get('modus') === 'lager' ? 'lager' : 'angebote';

  function header() {
    var sel = C.gilden.length > 1 ? '<select data-gv-gilde>' + C.gilden.map(function (g, i) {
      return '<option value="' + i + '"' + (g === cur ? ' selected' : '') + '>' + esc(g.name + ' (' + g.charName + ')') + '</option>';
    }).join('') + '</select>' : '<strong>&lt;' + esc(cur.name) + '&gt;</strong>';
    box.innerHTML = '<div class="gv-ah-top"><span>Für die Gilde: ' + sel + '</span><span>Schatzmeister <strong>' + esc(cur.schatzmeister) + '</strong> · ' +
      (cur.selbst ? (cur.ichBins ? 'das bist du – du erledigst die Aufträge selbst' : 'Spieler, erledigt die Aufträge selbst') + (cur.online ? ' · im Spiel' : '')
        : (cur.online ? 'im Spiel' : 'gerade nicht im Spiel – er kommt, sobald es Arbeit gibt')) + ' · Heimat ' + esc(cur.stadt) + '</span><span>Gildenbank ' + money(cur.gold) +
      '</span><a href="' + esc(C.verwaltung + '&char=' + cur.char + '&tab=schatzmeister') + '">Gilde verwalten →</a></div>' +
      '<div class="gv-ah-tabs" role="tablist">' + [['angebote', 'Angebote für die Gilde kaufen'], ['lager', 'Aus dem Gildenlager verkaufen'],
        ['auftrag', 'Kaufauftrag mit Höchstpreis'], ['haendler', 'Beim Händler kaufen'], ['auftraege', 'Aufträge']].map(function (t) {
        return '<button type="button" role="tab" data-gv-tab="' + t[0] + '" aria-selected="' + (t[0] === tab) + '">' + t[1] + '</button>';
      }).join('') + '</div><div class="gv-ah-panel"></div>';
    panel = box.querySelector('.gv-ah-panel');
    show();
  }
  box.addEventListener('change', function (ev) {
    if (ev.target.matches('[data-gv-gilde]')) { cur = C.gilden[Number(ev.target.value)]; header(); }
  });
  box.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-gv-tab]');
    if (b) { tab = b.dataset.gvTab; box.querySelectorAll('[data-gv-tab]').forEach(function (x) { x.setAttribute('aria-selected', String(x === b)); }); show(); }
  });

  function show() {
    if (tab === 'angebote') {
      panel.innerHTML = cur.kaufen ? '<p>Unten im Auktionshaus suchen, Angebot antippen und <em>„Für die Gilde kaufen lassen“</em> wählen. Euer Schatzmeister kauft im Auktionshaus ' +
        esc(HOUSE[cur.haus]) + ' und im neutralen – mit Gold aus der Gildenbank.</p>' : '<p>Dein Rang darf kein Gold aus der Gildenbank nehmen – kaufen lassen kann der Gildenmeister oder ein Rang mit diesem Recht.</p>';
      return;
    }
    if (tab === 'lager') return showBank();
    if (tab === 'auftrag' || tab === 'haendler') return showSearch(tab);
    return showOrders();
  }

  function result(el, ok, text) {
    el.className = 'gv-ah-msg ' + (ok ? 'ok' : 'err');
    el.textContent = text;
  }
  function submitOrder(body, msgEl, after) {
    msgEl.className = 'gv-ah-msg';
    msgEl.textContent = 'Wird übermittelt …';
    api('auftrag', { body: body }).then(function (j) {
      result(msgEl, j.ok, j.text);
      if (j.ok && after) after();
    }).catch(function (e) { result(msgEl, false, e.message); });
  }

  // ---------------------------------------------------------------- Gildenlager verkaufen
  function showBank() {
    if (!cur.verkaufen.length) { panel.innerHTML = '<p>Dein Rang darf aus keinem Lagerfach etwas entnehmen.</p>'; return; }
    panel.innerHTML = '<p class="sw-muted">Lade das Gildenlager …</p>';
    api('lager').then(function (j) {
      var items = j.items.filter(function (it) { return !it.bound; });
      if (!items.length) { panel.innerHTML = '<p>Im Gildenlager liegt nichts, was sich verkaufen lässt.</p>'; return; }
      var pre = Number(url.get('ware')) || 0, preTab = url.get('fach');
      var h = '<p class="sw-muted">Ware antippen, dann „an Händler“ oder „über Auktionator“ wählen.</p><ul class="gv-ah-list">';
      items.forEach(function (it, i) {
        var may = j.tabs.some(function (t) { return t.id === it.fach && t.darf; });
        var tabName = (j.tabs.filter(function (t) { return t.id === it.fach; })[0] || {}).name || '';
        h += '<li data-i="' + i + '" class="' + (may ? '' : 'off') + '">' + icon(it) + '<span><span style="color:' + (Q[it.quality] || '#fff') + '">' + esc(it.name) +
          '</span>' + (it.count > 1 ? ' ×' + it.count : '') + '<small>' + esc(tabName) + (may ? '' : ' – kein Entnahmerecht') + '</small></span></li>';
      });
      panel.innerHTML = h + '</ul><div data-gv-form></div>';
      var list = panel.querySelector('.gv-ah-list');
      list.addEventListener('click', function (ev) {
        var li = ev.target.closest('li[data-i]');
        if (!li || li.classList.contains('off')) return;
        list.querySelectorAll('li').forEach(function (x) { x.classList.toggle('sel', x === li); });
        sellForm(items[Number(li.dataset.i)]);
      });
      if (pre) {
        var idx = items.findIndex(function (it) { return it.entry === pre && (preTab === null || String(it.fach) === preTab); });
        if (idx >= 0) list.querySelector('li[data-i="' + idx + '"]').click();
      }
    }).catch(function (e) { panel.innerHTML = '<p class="sw-notice">Das Gildenlager ist gerade nicht lesbar (' + esc(e.message) + ').</p>'; });
  }

  function sellForm(it) {
    var el = panel.querySelector('[data-gv-form]');
    var m = it.markt;
    var suggest = m ? Math.round(Math.min(m.median, m.min * 0.97)) : Math.round(it.sell * 3);
    suggest = Math.max(suggest, Math.ceil(it.sell * 1.3), 1);
    el.innerHTML = '<form class="gv-ah-form">' +
      '<p><strong style="color:' + (Q[it.quality] || '#fff') + '">' + esc(it.name) + '</strong> – ' + it.count + ' im Fach. ' + marketText(m) +
      (it.sell ? ' Händler zahlen ' + money(it.sell) + ' je Stück.' : ' Händler kaufen diese Ware nicht an.') + '</p>' +
      '<div class="gv-ah-choice"><label><input type="radio" name="art" value="verkauf_ah" checked> über Auktionator</label>' +
      (it.sell ? '<label><input type="radio" name="art" value="verkauf_h"> an Händler</label>' : '') + '</div>' +
      '<label>Menge<input type="number" name="menge" min="1" max="' + it.count + '" value="' + it.count + '"></label>' +
      '<span data-gv-ah-only style="display:contents"><label>Sofortkauf je Stück' + moneyFields('preis', suggest) + '</label>' +
      '<label class="gv-ah-choice"><label><input type="checkbox" name="auto"> Preis bestimmt der Schatzmeister (Marktwert)</label></label>' +
      '<label>Laufzeit<select name="dauer"><option value="12">12 Stunden</option><option value="24" selected>24 Stunden</option><option value="48">48 Stunden</option></select></label>' +
      houseSelect() + '</span>' +
      '<p data-gv-sum class="sw-muted"></p><button type="submit" class="wp-element-button">Auftrag an ' + esc(cur.schatzmeister) + '</button><p class="gv-ah-msg" data-gv-msg></p></form>';
    var f = el.querySelector('form');
    function upd() {
      var art = f.elements.art.value;
      f.querySelector('[data-gv-ah-only]').style.display = art === 'verkauf_ah' ? 'contents' : 'none';
      var n = Math.max(1, Math.min(it.count, Number(f.elements.menge.value) || 1));
      var unit = art === 'verkauf_h' ? it.sell : (f.elements.auto.checked ? 0 : readMoney(f, 'preis'));
      f.querySelector('[data-gv-sum]').innerHTML = art === 'verkauf_h' ? 'Erlös etwa ' + money(unit * n) + ' – sofort in die Gildenbank.'
        : (unit ? 'Sofortkauf zusammen ' + money(unit * n) + ' (abzüglich 5 % Auktionsgebühr). Die Einstellgebühr zahlt die Gildenbank.' : 'Der Schatzmeister setzt den Preis nach dem Markt.') +
        ' Erlöse kommen eine Stunde nach dem Verkauf per Post – der Schatzmeister holt sie ab und zahlt sie ein.';
    }
    f.addEventListener('input', upd);
    f.addEventListener('change', upd);
    upd();
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var art = f.elements.art.value;
      submitOrder({ art: art, entry: it.entry, fach: it.fach, menge: Number(f.elements.menge.value) || 1,
        preis: art === 'verkauf_ah' && !f.elements.auto.checked ? readMoney(f, 'preis') : 0,
        dauer: Number(f.elements.dauer.value), haus: Number(f.elements.haus.value) }, f.querySelector('[data-gv-msg]'));
    });
  }

  // ---------------------------------------------------------------- Kaufauftrag / Händlerware
  function showSearch(mode) {
    if (!cur.kaufen) { panel.innerHTML = '<p>Dein Rang darf kein Gold aus der Gildenbank nehmen.</p>'; return; }
    if (!cur.faecher.length) { panel.innerHTML = '<p>Die Gilde hat noch kein Lagerfach – dorthin legt der Schatzmeister die Ware. Ein Fach kauft der Gildenmeister unter „Gilde verwalten“.</p>'; return; }
    panel.innerHTML = '<form class="gv-ah-form" data-gv-search><label class="wide">Welche Ware?<input type="search" name="q" placeholder="' +
      (mode === 'haendler' ? 'z. B. Pfeile, Gesegnetes Brot, Leichtes Leder' : 'z. B. Runenstoff, Thoriumerz') + '" required></label>' +
      '<button type="submit" class="wp-element-button">Suchen</button></form><div data-gv-hits></div><div data-gv-form></div>';
    var hits = panel.querySelector('[data-gv-hits]');
    panel.querySelector('[data-gv-search]').addEventListener('submit', function (ev) {
      ev.preventDefault();
      hits.innerHTML = '<p class="sw-muted">Suche …</p>';
      api('ware', { query: { q: ev.target.elements.q.value } }).then(function (j) {
        var items = mode === 'haendler' ? j.items.filter(function (it) { return it.haendler; }) : j.items;
        if (!items.length) {
          hits.innerHTML = '<p>' + (mode === 'haendler' ? 'Kein Händler in euren Hauptstädten führt so etwas.' : 'Nichts gefunden.') + '</p>';
          return;
        }
        hits.innerHTML = '<ul class="gv-ah-list">' + items.map(function (it, i) {
          return '<li data-i="' + i + '">' + icon(it) + '<span><span style="color:' + (Q[it.quality] || '#fff') + '">' + esc(it.name) + '</span><small>' +
            (it.haendler ? 'Händler in ' + esc(it.haendler.stadt) + ': ' + money(it.haendler.preis) + (it.haendler.je > 1 ? ' für ' + it.haendler.je : '') : (it.markt ? it.markt.n + ' Angebote ab ' + money(it.markt.min) : 'kein Angebot')) +
            '</small></span></li>';
        }).join('') + '</ul>';
        var list = hits.querySelector('.gv-ah-list');
        list.addEventListener('click', function (e) {
          var li = e.target.closest('li[data-i]');
          if (!li) return;
          list.querySelectorAll('li').forEach(function (x) { x.classList.toggle('sel', x === li); });
          (mode === 'haendler' ? vendorForm : standingForm)(items[Number(li.dataset.i)]);
        });
        if (items.length === 1) list.querySelector('li').click();
      }).catch(function (e) { hits.innerHTML = '<p class="sw-notice">' + esc(e.message) + '</p>'; });
    });
  }

  function standingForm(it) {
    var el = panel.querySelector('[data-gv-form]');
    var m = it.markt;
    el.innerHTML = '<form class="gv-ah-form"><p><strong style="color:' + (Q[it.quality] || '#fff') + '">' + esc(it.name) + '</strong> – ' + marketText(m) +
      (it.haendler ? ' <em>Tipp: Ein Händler in ' + esc(it.haendler.stadt) + ' verkauft sie für ' + money(it.haendler.preis) + '.</em>' : '') + '</p>' +
      '<label>Menge<input type="number" name="menge" min="1" max="5000" value="20"></label>' +
      '<label>Höchstpreis je Stück' + moneyFields('hoechst', m ? m.median : 100) + '</label>' +
      '<label>Gilt<select name="tage"><option value="1">1 Tag</option><option value="3">3 Tage</option><option value="7" selected>7 Tage</option><option value="14">14 Tage</option></select></label>' +
      houseSelect() + '<label>Ins Fach<select name="fach">' + tabOptions(cur.faecher[0].id) + '</select></label>' +
      '<p data-gv-sum class="sw-muted"></p><button type="submit" class="wp-element-button">Kaufauftrag an ' + esc(cur.schatzmeister) + '</button><p class="gv-ah-msg" data-gv-msg></p></form>';
    var f = el.querySelector('form');
    function upd() {
      var n = Number(f.elements.menge.value) || 0, max = readMoney(f, 'hoechst');
      f.querySelector('[data-gv-sum]').innerHTML = 'Höchstens ' + money(n * max) + ' aus der Gildenbank. Der Schatzmeister schaut etwa alle 15 Minuten nach und kauft nur Sofortkauf-Angebote bis zu diesem Stückpreis.' +
        (cur.tageslimit > 0 && cur.tageslimit < 4294967295 ? ' Dein Tageslimit: ' + money(cur.tageslimit) + '.' : '');
    }
    f.addEventListener('input', upd);
    upd();
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      submitOrder({ art: 'kauf_auftrag', entry: it.entry, menge: Number(f.elements.menge.value) || 1, hoechst: readMoney(f, 'hoechst'),
        tage: Number(f.elements.tage.value), haus: Number(f.elements.haus.value), fach: Number(f.elements.fach.value) }, f.querySelector('[data-gv-msg]'));
    });
  }

  function vendorForm(it) {
    var el = panel.querySelector('[data-gv-form]');
    var hd = it.haendler;
    el.innerHTML = '<form class="gv-ah-form"><p><strong style="color:' + (Q[it.quality] || '#fff') + '">' + esc(it.name) + '</strong> – beim Händler in ' + esc(hd.stadt) + ' für ' +
      money(hd.preis) + (hd.je > 1 ? ' je ' + hd.je + ' Stück' : ' je Stück') + '.</p>' +
      '<label>Menge<input type="number" name="menge" min="1" max="5000" value="' + Math.max(hd.je, 20) + '"></label>' +
      '<label>Ins Fach<select name="fach">' + tabOptions(cur.faecher[0].id) + '</select></label>' +
      '<p data-gv-sum class="sw-muted"></p><button type="submit" class="wp-element-button">Einkauf an ' + esc(cur.schatzmeister) + '</button><p class="gv-ah-msg" data-gv-msg></p></form>';
    var f = el.querySelector('form');
    function upd() {
      var n = Number(f.elements.menge.value) || 0;
      f.querySelector('[data-gv-sum]').innerHTML = 'Kostet etwa ' + money(Math.ceil(n / hd.je) * hd.preis) + ' aus der Gildenbank (mit Ruf-Rabatt etwas weniger).';
    }
    f.addEventListener('input', upd);
    upd();
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      submitOrder({ art: 'kauf_h', entry: it.entry, menge: Number(f.elements.menge.value) || 1, fach: Number(f.elements.fach.value) }, f.querySelector('[data-gv-msg]'));
    });
  }

  // ---------------------------------------------------------------- Aufträge
  function showOrders() {
    panel.innerHTML = '<p class="sw-muted">Lade Aufträge …</p>';
    api('auftraege').then(function (j) {
      if (!j.items.length) { panel.innerHTML = '<p>Noch keine Aufträge.</p>'; return; }
      panel.innerHTML = '<div class="sw-table-wrap"><table class="gv-ah-orders"><thead><tr><th>Auftrag</th><th>Ware</th><th>Stand</th><th>Gold</th><th></th></tr></thead><tbody>' +
        j.items.map(function (o) {
          var prog = o.art === 'verkauf_ah' ? o.done + ' eingestellt' + (o.verkauft ? ', ' + o.verkauft + ' verkauft' : '') + (o.imAH ? ', ' + o.imAH + ' im Auktionshaus' : '')
            : o.done + ' von ' + o.menge;
          return '<tr><td>' + esc(o.artText) + '<br><small class="sw-muted">' + esc(o.von) + '</small></td><td><span style="color:' + (Q[o.quality] || '#fff') + '">' + esc(o.name) +
            '</span> ×' + o.menge + (o.art === 'kauf_auftrag' ? '<br><small class="sw-muted">bis ' + money(o.hoechst) + ' je Stück</small>' : '') + '</td><td><strong>' + esc(o.statusText) +
            '</strong><br><small>' + esc(prog) + '</small>' + (o.meldung ? '<br><small class="sw-muted">' + esc(o.meldung) + '</small>' : '') + '</td><td>' +
            (o.erloes ? '+' + money(o.erloes) + '<br>' : '') + (o.kosten ? '−' + money(o.kosten) : '') + '</td><td>' +
            (o.erledigt ? '<button type="button" class="wp-element-button" data-gv-erledigt="' + o.id + '">Erledigt</button> ' : '') +
            (o.storno ? '<button type="button" class="wp-element-button" data-gv-storno="' + o.id + '">Zurückziehen</button>' : '') + '</td></tr>';
        }).join('') + '</tbody></table></div><p class="gv-ah-msg" data-gv-msg></p>';
    }).catch(function (e) { panel.innerHTML = '<p class="sw-notice">' + esc(e.message) + '</p>'; });
  }
  box.addEventListener('click', function (ev) {
    var d = ev.target.closest('[data-gv-erledigt]');
    if (d) {
      var betrag = window.prompt('Auftrag als erledigt melden. Erlös bzw. Kosten in Gold (freiwillig, für den Verlauf):', '');
      if (betrag === null) return;
      api('erledigt', { body: { id: Number(d.dataset.gvErledigt), betrag: betrag } }).then(function (j) {
        var m = panel.querySelector('[data-gv-msg]');
        if (m) result(m, j.ok, j.text);
        if (j.ok) setTimeout(showOrders, 800);
      });
      return;
    }
    var b = ev.target.closest('[data-gv-storno]');
    if (!b || !window.confirm('Auftrag zurückziehen?')) return;
    api('storno', { body: { id: Number(b.dataset.gvStorno) } }).then(function (j) {
      var m = panel.querySelector('[data-gv-msg]');
      if (m) result(m, j.ok, j.text);
      if (j.ok) setTimeout(showOrders, 800);
    });
  });

  // ---------------------------------------------------------------- Angebote im Auktionshaus: für die Gilde kaufen
  window.SwGildeAh = {
    tipExtra: function (a) {
      if (!cur.kaufen || !a.buyout) return '';
      if (a.house !== cur.haus && a.house !== 7) return '<p class="sw-muted">Für &lt;' + esc(cur.name) + '&gt;: Dieses Angebot liegt im Auktionshaus der anderen Fraktion.</p>';
      if (!cur.faecher.length) return '<p class="sw-muted">Für &lt;' + esc(cur.name) + '&gt;: Erst braucht die Gilde ein Lagerfach.</p>';
      return '<div class="gv-ah-buy"><button type="button" class="wp-element-button" data-gv-buy="' + a.id + '">Für &lt;' + esc(cur.name) + '&gt; kaufen lassen (' + money(a.buyout) +
        ')</button> <select data-gv-buy-fach>' + tabOptions(cur.faecher[0].id) + '</select> <span class="gv-ah-msg" data-gv-buy-msg></span></div>';
    },
  };
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-gv-buy]');
    if (!b) return;
    var wrap = b.closest('.gv-ah-buy');
    if (!window.confirm('Den Schatzmeister ' + cur.schatzmeister + ' dieses Angebot für die Gilde kaufen lassen? Das Gold kommt aus der Gildenbank.')) return;
    submitOrder({ art: 'kauf_ah', auktion: Number(b.dataset.gvBuy), fach: Number(wrap.querySelector('[data-gv-buy-fach]').value) }, wrap.querySelector('[data-gv-buy-msg]'),
      function () { b.disabled = true; });
  });

  header();
})();
