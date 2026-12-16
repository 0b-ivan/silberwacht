<?php
/**
 * Bilder-Galerie im Schankraum-Chatfenster (SW-764, Entscheidung 12.12.: Chatfenster zuerst, „Chat + Archiv“).
 *
 * Ein Knopf neben „+“ öffnet über dem Chat ein Feld mit drei Reitern:
 * - Im Chat: alle Bilder, die im aktiven Raum bzw. im Flüstern gepostet wurden (wie „Medien“ bei Messengern),
 *   geladen mit der Sitzung des Fensters – man sieht also nur, was man ohnehin lesen darf.
 * - Bildarchiv: Suche im Bildarchiv (REST sw/v1/schankraum-archiv, Daten aus sw_ba_g_daten()) und posten.
 * - Hochladen: Datei wählen, hineinziehen oder einfügen.
 * Posten lädt das Bild neu über autumn hoch (Anhänge sind in Stoat nur einmal verwendbar) und schickt es mit dem Text
 * aus dem Eingabefeld; Archivbilder bekommen ihren Titel als Link ins Archiv.
 * Spricht nur über window.swSrf (schankraum-fenster.php) mit dem Fenster. Der volle Client folgt als Web-Patch.
 */

const SW_SRG_JE_SEITE = 40;

add_action('rest_api_init', function () {
    // öffentlich wie die Seite /bildarchiv/ selbst
    register_rest_route('sw/v1', '/schankraum-archiv', ['methods' => 'GET', 'permission_callback' => '__return_true',
        'callback' => function (WP_REST_Request $r) {
            if (!function_exists('sw_ba_g_daten')) return new WP_REST_Response(['n' => 0, 'bilder' => []]);
            $q = mb_strtolower(trim((string) $r->get_param('q')));
            $von = max(0, (int) $r->get_param('von'));
            $woerter = array_filter(preg_split('/\s+/u', $q) ?: [], 'strlen');
            $treffer = [];
            foreach (sw_ba_g_daten()['bilder'] ?? [] as $b) {
                if (($b['q'] ?? '') === 'leer') continue;   // Platzhalter postet niemand
                if ($woerter) {
                    $heu = mb_strtolower($b['t'] . ' ' . ($b['z'] ?? '') . ' ' . implode(' ', $b['s'] ?? []) . ' ' . ($b['u'] ?? ''));
                    foreach ($woerter as $w) if (!str_contains($heu, $w)) continue 2;
                }
                $treffer[] = $b;
            }
            if (!$woerter) usort($treffer, fn($a, $b) => ($b['x'] ?? 0) <=> ($a['x'] ?? 0));   // ohne Suche: Neueste zuerst
            $aus = [];
            foreach (array_slice($treffer, $von, SW_SRG_JE_SEITE) as $b) {
                // relativ: WordPress kennt nur seine eigene Adresse, aufgerufen wird auch über andere (Staging im LAN)
                $aus[] = ['id' => $b['id'], 't' => $b['t'], 'k' => wp_make_link_relative($b['k']), 'g' => wp_make_link_relative($b['g']), 'w' => (int) ($b['gw'] ?? 0), 'h' => (int) ($b['gh'] ?? 0),
                    'u' => (string) ($b['u'] ?? '')];
            }
            $antwort = new WP_REST_Response(['n' => count($treffer), 'bilder' => $aus]);
            $antwort->header('Cache-Control', 'public, max-age=300');
            return $antwort;
        }]);
});

add_action('wp_footer', function () {
    if (!function_exists('sw_srf_an') || !sw_srf_an()) return;
    ?>
<style>
.sw-srf-galknopf svg { width: 17px; height: 17px; vertical-align: -3px; }
.sw-srf-galknopf.ist-an { color: rgb(var(--sw-srf-a)) !important; }
.sw-srg { position: absolute; inset: 0; z-index: 3; display: flex; flex-direction: column; background: #0e0c0a;
  border-top: 1px solid rgba(var(--sw-srf-a), .25); }
.sw-srg[hidden] { display: none !important; }
.sw-srg-kopf { display: flex; align-items: stretch; gap: 2px; padding: 0 6px; border-bottom: 1px solid rgba(var(--sw-srf-a), .18); }
.sw-srg-kopf button { flex: none; padding: 8px 11px 6px; border: 0; border-bottom: 2px solid transparent; background: none; color: #b8aa92; }
.sw-srg-kopf button:hover { color: #efe2ca; }
.sw-srg-kopf button[aria-selected="true"] { color: #f6ead3; font-weight: 700; border-bottom-color: rgb(var(--sw-srf-a)); }
.sw-srg-kopf .sw-srg-zu { margin-left: auto; padding: 4px 10px; font-size: 18px; }
.sw-srg-ziel { padding: 5px 12px 0; font-size: 12px; color: #9c8f78; }
.sw-srg-ziel b { color: #e8d9c0; font-weight: 600; }
.sw-srg-suche { margin: 6px 10px 0; }
.sw-srg-suche input { width: 100%; box-sizing: border-box; height: 30px; padding: 0 10px; border: 1px solid rgba(var(--sw-srf-a), .3); border-radius: 3px;
  background: rgba(0, 0, 0, .35); color: #f1e3cf; font: inherit; font-size: 13px; }
.sw-srg-suche input:focus { outline: none; border-color: rgba(var(--sw-srf-a), .75); }
.sw-srg-feld { flex: 1; min-height: 0; overflow-y: auto; padding: 8px 10px; scrollbar-width: thin; scrollbar-color: rgba(var(--sw-srf-a), .4) transparent; }
.sw-srg-raster { display: grid; grid-template-columns: repeat(auto-fill, minmax(86px, 1fr)); gap: 6px; }
.sw-srg-raster button { position: relative; aspect-ratio: 1; padding: 0; overflow: hidden; border: 1px solid rgba(var(--sw-srf-a), .22); border-radius: 3px;
  background: rgba(0, 0, 0, .4); }
.sw-srg-raster button:hover, .sw-srg-raster button:focus-visible { border-color: rgba(var(--sw-srf-a), .85); outline: none; }
.sw-srg-raster img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .2s; }
.sw-srg-raster button:hover img { transform: scale(1.05); }
.sw-srg-leer { margin: 18px 6px; text-align: center; font-size: 13px; color: #9c8f78; }
.sw-srg-mehr { display: block; margin: 8px auto 2px; padding: 4px 14px; border: 1px solid rgba(var(--sw-srf-a), .4); border-radius: 3px; background: none;
  color: #e8d9c0; font-size: 12px; }
.sw-srg-mehr:hover { border-color: rgba(var(--sw-srf-a), .85); }
.sw-srg-ablage { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; min-height: 100%; box-sizing: border-box;
  padding: 14px; border: 1px dashed rgba(var(--sw-srf-a), .4); border-radius: 4px; text-align: center; font-size: 13px; color: #b8aa92; }
.sw-srg-ablage.ist-ziehen { border-color: rgb(var(--sw-srf-a)); background: rgba(var(--sw-srf-a), .08); }
.sw-srg-knopf { padding: 6px 16px; border: 1px solid rgba(var(--sw-srf-a), .8); border-radius: 3px; color: #1b130a !important; font-weight: 700;
  background: linear-gradient(#f1c768, #c8902f); }
.sw-srg-knopf:hover { filter: brightness(1.08); }
.sw-srg-knopf:disabled { opacity: .55; cursor: wait; }
.sw-srg-leise { padding: 6px 12px; border: 1px solid rgba(var(--sw-srf-a), .35); border-radius: 3px; background: none; color: #e8d9c0; }
.sw-srg-blick { display: flex; flex-direction: column; gap: 8px; height: 100%; }
.sw-srg-blick figure { flex: 1; min-height: 0; margin: 0; display: flex; align-items: center; justify-content: center; background: rgba(0, 0, 0, .35); border-radius: 3px; }
.sw-srg-blick img { max-width: 100%; max-height: 100%; object-fit: contain; }
.sw-srg-blick p { margin: 0; font-size: 12px; color: #b8aa92; }
.sw-srg-blick p b { color: #f1e3cf; }
.sw-srg-tat { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.sw-srg-tat a { margin-left: auto; font-size: 12px; color: #c9b38a; }
.sw-srg-fehler { color: #e88b74 !important; }
</style>
<script>
(function () {
  'use strict';
  var W = document.getElementById('sw-srf'); if (!W) return;
  // v = Stand dieser Datei: nach einer Änderung keine alte, 5 min zwischengespeicherte Antwort
  var ARCHIV = '/wp-json/sw/v1/schankraum-archiv?v=<?php echo (int) filemtime(__FILE__); ?>', AUT = '/schankraum/autumn/';
  function start() {
    var S = window.swSrf, box = W.querySelector('.sw-srf-box'), plus = W.querySelector('.sw-srf-datei'); if (!S || !box || !plus || W.querySelector('.sw-srf-galknopf')) return;
    var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); };
    var knopf = document.createElement('button');
    knopf.type = 'button'; knopf.className = 'sw-srf-galknopf'; knopf.title = 'Bilder: aus dem Chat, dem Bildarchiv oder neu hochladen';
    knopf.setAttribute('aria-label', 'Bilder-Galerie öffnen'); knopf.setAttribute('aria-expanded', 'false');
    knopf.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/>'
      + '<circle cx="9" cy="10" r="2"/><path d="m4 18 5-5 4 4 3-3 4 4"/></svg>';
    plus.after(knopf);

    var P = document.createElement('div');
    P.className = 'sw-srg'; P.hidden = true; P.setAttribute('role', 'dialog'); P.setAttribute('aria-label', 'Bilder');
    P.innerHTML = '<div class="sw-srg-kopf" role="tablist">'
      + '<button type="button" role="tab" data-t="chat">Im Chat</button><button type="button" role="tab" data-t="archiv">Bildarchiv</button>'
      + '<button type="button" role="tab" data-t="neu">Hochladen</button><button type="button" class="sw-srg-zu" title="Schließen (Esc)" aria-label="Schließen">×</button></div>'
      + '<div class="sw-srg-ziel"></div><div class="sw-srg-suche" hidden><input type="search" placeholder="Bildarchiv durchsuchen: Thrall, Karazhan, Skizze …" aria-label="Bildarchiv durchsuchen"></div>'
      + '<div class="sw-srg-feld"></div><input type="file" accept="image/*" hidden>';
    box.appendChild(P);
    var feld = P.querySelector('.sw-srg-feld'), zielEl = P.querySelector('.sw-srg-ziel'), suche = P.querySelector('.sw-srg-suche'),
      sucheFeld = suche.querySelector('input'), datei = P.querySelector('input[type=file]');
    var reiter = 'chat', chat = { kanal: '', bilder: [], vor: '', ende: false, laedt: false }, archiv = { q: '', bilder: [], n: 0, laedt: false }, uhr = 0;

    function zeigeZiel() { var n = S.zielName(); zielEl.innerHTML = n ? 'Posten in: <b>' + esc(n) + '</b>' : ''; }
    function auf() { P.hidden = false; knopf.classList.add('ist-an'); knopf.setAttribute('aria-expanded', 'true'); zeigeZiel(); wechsel(reiter, true); }
    function zu() { P.hidden = true; knopf.classList.remove('ist-an'); knopf.setAttribute('aria-expanded', 'false'); }
    knopf.addEventListener('click', function () { P.hidden ? auf() : zu(); });
    P.querySelector('.sw-srg-zu').addEventListener('click', zu);
    W.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !P.hidden) { e.stopPropagation(); zu(); } }, true);
    P.querySelector('.sw-srg-kopf').addEventListener('click', function (e) { var b = e.target.closest('[data-t]'); if (b) wechsel(b.getAttribute('data-t')); });
    // anderer Reiter im Chatfenster → andere Bilder
    W.querySelector('.sw-srf-reiter').addEventListener('click', function () { setTimeout(function () { if (!P.hidden) { zeigeZiel(); if (reiter === 'chat') wechsel('chat', true); } }, 50); });

    function wechsel(t, neu) {
      reiter = t;
      P.querySelectorAll('[data-t]').forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-t') === t ? 'true' : 'false'); });
      suche.hidden = t !== 'archiv';
      if (t === 'chat') chatZeigen(neu); else if (t === 'archiv') archivZeigen(); else neuZeigen();
    }

    // ------------------------------------------------ Im Chat
    function ulidZeit(id) {   // die ersten 10 Zeichen einer ULID sind die Zeit in ms (Crockford-Base32)
      var A = '0123456789ABCDEFGHJKMNPQRSTVWXYZ', t = 0; for (var i = 0; i < 10; i++) t = t * 32 + A.indexOf(String(id).charAt(i)); return t;
    }
    function chatZeigen(neu) {
      var k = S.ansehen();
      if (!k) { feld.innerHTML = '<p class="sw-srg-leer">Hier gibt es keine Chat-Bilder: Gebietschat und Bots laufen im Spiel, und im Flüstern fehlt noch ein Gegenüber.</p>'; return; }
      if (neu || chat.kanal !== k) chat = { kanal: k, bilder: [], vor: '', ende: false, laedt: false };
      if (!chat.bilder.length && !chat.ende) { feld.innerHTML = '<p class="sw-srg-leer">Lade Bilder …</p>'; chatLaden(); } else chatRaster();
    }
    function chatLaden(seiten) {
      if (chat.laedt || chat.ende) return; chat.laedt = true; seiten = seiten || 0;
      var k = chat.kanal, vorher = chat.bilder.length;
      S.api('GET', '/channels/' + k + '/messages?limit=100&sort=Latest' + (chat.vor ? '&before=' + chat.vor : '')).then(function (d) {
        if (k !== chat.kanal) return;
        var liste = Array.isArray(d) ? d : ((d && d.messages) || []);
        liste.forEach(function (m) {
          (m.attachments || []).forEach(function (a) {
            if (a.metadata && a.metadata.type === 'Image') chat.bilder.push({ a: a, m: m._id, t: m.content || '' });
          });
        });
        if (liste.length < 100) chat.ende = true; else chat.vor = liste[liste.length - 1]._id;
        chat.laedt = false;
        // bis zu fünf Seiten am Stück, bis ein Raster voll ist
        if (!chat.ende && chat.bilder.length - vorher < 24 && seiten < 4) return chatLaden(seiten + 1);
        if (reiter === 'chat') chatRaster();
      }).catch(function () { chat.laedt = false; if (reiter === 'chat') feld.innerHTML = '<p class="sw-srg-leer sw-srg-fehler">Die Bilder ließen sich nicht laden.</p>'; });
    }
    function autumn(a, original) {
      var u = AUT + encodeURIComponent(a.tag || 'attachments') + '/' + encodeURIComponent(a._id);
      return original ? u + '/' + encodeURIComponent(a.filename || 'bild') : u;
    }
    function chatRaster() {
      if (!chat.bilder.length) { feld.innerHTML = '<p class="sw-srg-leer">In diesem Gespräch wurde noch kein Bild gepostet.</p>'; return; }
      feld.innerHTML = '<div class="sw-srg-raster">' + chat.bilder.map(function (b, i) {
        return '<button type="button" data-i="' + i + '" title="' + esc(b.a.filename || 'Bild') + '"><img src="' + esc(autumn(b.a)) + '" alt="' + esc(b.a.filename || 'Bild') + '" loading="lazy"></button>';
      }).join('') + '</div>' + (chat.ende ? '' : '<button type="button" class="sw-srg-mehr">Ältere Bilder laden</button>');
    }

    // ------------------------------------------------ Bildarchiv
    function archivZeigen() {
      if (!archiv.bilder.length && !archiv.laedt) { feld.innerHTML = '<p class="sw-srg-leer">Lade das Bildarchiv …</p>'; archivLaden(); } else archivRaster();
      setTimeout(function () { sucheFeld.focus(); }, 30);
    }
    function archivLaden(dazu) {
      archiv.laedt = true; var q = archiv.q;
      fetch(ARCHIV + '&q=' + encodeURIComponent(q) + '&von=' + (dazu ? archiv.bilder.length : 0), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); }).then(function (d) {
          if (q !== archiv.q) return; archiv.laedt = false;
          archiv.n = d.n || 0; archiv.bilder = (dazu ? archiv.bilder : []).concat(d.bilder || []);
          if (reiter === 'archiv') archivRaster();
        }).catch(function () { archiv.laedt = false; if (reiter === 'archiv') feld.innerHTML = '<p class="sw-srg-leer sw-srg-fehler">Das Bildarchiv antwortet gerade nicht.</p>'; });
    }
    function archivRaster() {
      if (!archiv.bilder.length) { feld.innerHTML = '<p class="sw-srg-leer">' + (archiv.q ? 'Nichts gefunden zu „' + esc(archiv.q) + '“.' : 'Das Bildarchiv ist leer.') + '</p>'; return; }
      feld.innerHTML = '<div class="sw-srg-raster">' + archiv.bilder.map(function (b, i) {
        return '<button type="button" data-a="' + i + '" title="' + esc(b.t) + '"><img src="' + esc(b.k) + '" alt="' + esc(b.t) + '" loading="lazy"></button>';
      }).join('') + '</div>' + (archiv.bilder.length < archiv.n ? '<button type="button" class="sw-srg-mehr">Mehr laden (noch ' + (archiv.n - archiv.bilder.length) + ')</button>' : '');
    }
    sucheFeld.addEventListener('input', function () {
      clearTimeout(uhr); uhr = setTimeout(function () { archiv.q = sucheFeld.value.trim(); archiv.bilder = []; archivLaden(); }, 250);
    });
    sucheFeld.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });

    // ------------------------------------------------ Hochladen
    var neuDatei = null;
    function neuZeigen() {
      if (neuDatei) return blick({ src: URL.createObjectURL(neuDatei), titel: neuDatei.name, datei: neuDatei, zurueck: function () { neuDatei = null; neuZeigen(); } });
      feld.innerHTML = '<div class="sw-srg-ablage"><span>Bild hierher ziehen oder mit Strg/⌘+V einfügen</span>'
        + '<button type="button" class="sw-srg-knopf" data-w="waehlen">Datei wählen</button><span>JPG, PNG, WebP oder GIF bis 20 MB</span></div>';
    }
    function nimm(f) {
      if (!f || !/^image\//.test(f.type)) return S.hinweis('Das ist kein Bild.', true);
      if (f.size > 20 * 1024 * 1024) return S.hinweis('Das Bild ist größer als 20 MB.', true);
      neuDatei = f; wechsel('neu');
    }
    datei.addEventListener('change', function () { var f = datei.files && datei.files[0]; datei.value = ''; nimm(f); });
    P.addEventListener('dragover', function (e) { if (reiter !== 'neu') return; e.preventDefault(); var z = P.querySelector('.sw-srg-ablage'); if (z) z.classList.add('ist-ziehen'); });
    P.addEventListener('dragleave', function () { var z = P.querySelector('.sw-srg-ablage'); if (z) z.classList.remove('ist-ziehen'); });
    P.addEventListener('drop', function (e) { if (reiter !== 'neu') return; e.preventDefault(); nimm(e.dataTransfer.files && e.dataTransfer.files[0]); });
    document.addEventListener('paste', function (e) {
      if (P.hidden) return;
      var f = [].slice.call((e.clipboardData && e.clipboardData.files) || []).filter(function (x) { return /^image\//.test(x.type); })[0];
      if (f) { e.preventDefault(); nimm(f); }
    });

    // ------------------------------------------------ Großansicht und Posten
    function blick(o) {
      feld.innerHTML = '<div class="sw-srg-blick"><figure><img src="' + esc(o.src) + '" alt="' + esc(o.titel) + '"></figure>'
        + (o.zeile ? '<p>' + o.zeile + '</p>' : '')
        + '<div class="sw-srg-tat"><button type="button" class="sw-srg-knopf" data-w="posten">Hier posten</button>'
        + '<button type="button" class="sw-srg-leise" data-w="zurueck">Zurück</button>'
        + (o.link ? '<a href="' + esc(o.link) + '" target="_blank" rel="noopener">' + esc(o.linkText || 'Groß öffnen') + ' ↗</a>' : '') + '</div></div>';
      feld.querySelector('[data-w="zurueck"]').onclick = o.zurueck;
      feld.querySelector('[data-w="posten"]').onclick = function () { posten(this, o); };
    }
    function posten(btn, o) {
      btn.disabled = true; btn.textContent = 'Wird gepostet …';
      var fehler = function (e) { btn.disabled = false; btn.textContent = 'Hier posten'; S.hinweis(e && e.message && !/^(GET|POST) /.test(e.message) ? e.message : 'Das Bild ging nicht durch. Versuch es gleich noch einmal.', true); zu(); };
      S.ziel().then(function (kanal) {
        var holen = o.datei ? Promise.resolve(o.datei) : fetch(o.quelle, { credentials: 'same-origin' }).then(function (r) {
          if (!r.ok) throw new Error('Das Bild ließ sich nicht laden.');
          return r.blob().then(function (b) { return new File([b], o.name || 'bild.' + ((b.type.split('/')[1] || 'jpg').replace('jpeg', 'jpg')), { type: b.type }); });
        });
        return holen.then(function (f) {
          var fd = new FormData(); fd.append('file', f);
          return S.api('POST', AUT + 'attachments', fd);
        }).then(function (d) {
          var t = S.text();
          return S.senden(kanal, [t, o.text || ''].filter(Boolean).join('\n'), d.id);
        });
      }).then(function () { neuDatei = null; chat.kanal = ''; zu(); }, fehler);
    }
    feld.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      if (b.classList.contains('sw-srg-mehr')) { b.disabled = true; return reiter === 'chat' ? chatLaden() : archivLaden(true); }
      if (b.getAttribute('data-w') === 'waehlen') return datei.click();
      if (b.hasAttribute('data-i')) {
        var c = chat.bilder[+b.getAttribute('data-i')], wann = new Date(ulidZeit(c.m));
        return blick({ src: autumn(c.a), quelle: autumn(c.a, true), name: c.a.filename, titel: c.a.filename || 'Bild', link: autumn(c.a, true),
          zeile: '<b>' + esc(c.a.filename || 'Bild') + '</b> · gepostet am ' + wann.toLocaleDateString('de-DE') + ', ' + wann.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }),
          zurueck: function () { chatRaster(); } });
      }
      if (b.hasAttribute('data-a')) {
        var a = archiv.bilder[+b.getAttribute('data-a')], seite = location.origin + '/bildarchiv/?bild=' + a.id;
        return blick({ src: a.g, quelle: a.g, name: 'bildarchiv-' + a.id + '.' + (a.g.split('.').pop() || 'jpg').split('?')[0], titel: a.t, link: seite, linkText: 'Im Bildarchiv',
          text: '[' + a.t.replace(/[\[\]]/g, '').slice(0, 78) + '](' + seite + ')',
          zeile: '<b>' + esc(a.t) + '</b>' + (a.u ? ' · ' + esc(a.u) : '') + (a.w ? ' · ' + a.w + ' × ' + a.h : ''), zurueck: function () { archivRaster(); } });
      }
    });
  }
  if (window.swSrf) start(); else W.addEventListener('sw-srf-bereit', start, { once: true });
})();
</script>
    <?php
}, 60);   // nach dem Chatfenster (schankraum-fenster.php, Priorität 55)
