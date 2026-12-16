/* Leiste „Bilder aus dem Archiv“ auf den Seiten der Wissensdatenbank (features/bildarchiv.php, sw_ba_leiste_html):
   Klick auf ein Bild öffnet es groß auf derselben Seite. ‹ › bzw. Pfeiltasten oder Wischen blättern durch alle Bilder
   der Leiste (Daten in <script class="ba-leiste-daten">), Schließen (×, Esc, Klick daneben) lässt einen auf der Seite.
   Ohne Skript oder mit Strg/⌘-Klick führen die Links wie bisher ins Bildarchiv. */
(function () {
  'use strict';
  document.querySelectorAll('.sw-ba-leiste').forEach(leiste => {
    const quelle = leiste.querySelector('script.ba-leiste-daten');
    if (!quelle || typeof HTMLDialogElement !== 'function') return;
    let B;
    try { B = JSON.parse(quelle.textContent); } catch (e) { return; }
    if (!Array.isArray(B) || !B.length) return;

    // Dialog in der Leiste, damit er deren Farben (--ba-gold …) erbt; Aufbau wie die Großansicht im Archiv
    const dlg = document.createElement('dialog');
    dlg.className = 'ba-dialog ba-dialog-leiste';
    dlg.setAttribute('aria-label', 'Bild');
    dlg.innerHTML = '<button type="button" class="ba-zu" aria-label="Schließen">×</button>'
      + '<button type="button" class="ba-nav ba-vor" aria-label="Vorheriges Bild">‹</button>'
      + '<button type="button" class="ba-nav ba-nach" aria-label="Nächstes Bild">›</button>'
      + '<figure><div class="ba-gross"><img alt=""></div><figcaption><h3></h3><p class="ba-wer"></p><p class="ba-zeigt"></p>'
      + '<div class="ba-tags"></div><div class="ba-wdb"></div>'
      + '<p class="ba-stelle" aria-live="polite"></p><p class="ba-archiv"><a>Im Bildarchiv ansehen →</a></p></figcaption></figure>';
    leiste.append(dlg);
    const $ = s => dlg.querySelector(s);
    const img = $('.ba-gross img');
    let pos = -1;

    function zeigen(i) {
      const b = B[i];
      if (!b) return;
      pos = i;
      img.src = b.g;
      img.alt = b.t;
      $('h3').textContent = b.t;
      $('.ba-wer').textContent = b.w || '';
      $('.ba-wer').hidden = !b.w;
      $('.ba-zeigt').textContent = b.z || '';
      const tags = $('.ba-tags'); tags.textContent = '';
      (b.s || []).forEach(([art, wert, url]) => {
        const c = document.createElement('a'); c.className = 'ba-chip'; c.href = url; c.title = 'Alle Bilder mit „' + wert + '“ im Bildarchiv';
        const k = document.createElement('b'); k.textContent = art + ':'; c.append(k, document.createTextNode(wert)); tags.append(c);
      });
      const wdb = $('.ba-wdb'); wdb.textContent = '';
      const hier = location.pathname + location.search;
      const ziele = (b.l || []).filter(([, url]) => url && !url.endsWith(hier));   // die Seite, auf der man steht, nicht noch einmal
      if (ziele.length) {
        const p = document.createElement('p'); p.textContent = 'In der Wissensdatenbank'; wdb.append(p);
        ziele.forEach(([name, url]) => { const a = document.createElement('a'); a.href = url; a.textContent = name + ' →'; wdb.append(a); });
      }
      $('.ba-stelle').textContent = B.length > 1 ? 'Bild ' + (i + 1) + ' von ' + B.length : '';
      $('.ba-archiv a').href = b.a;
      $('.ba-vor').hidden = i <= 0;
      $('.ba-nach').hidden = i >= B.length - 1;
      [i - 1, i + 1].forEach(j => { if (B[j]) { const v = new Image(); v.src = B[j].g; } });   // Nachbarn vorladen
      if (!dlg.open) dlg.showModal();
    }

    leiste.querySelectorAll('.ba-leiste-reihe a[data-ba-i]').forEach(a => {
      a.addEventListener('click', e => {
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;   // neuer Tab → Archiv
        e.preventDefault();
        zeigen(parseInt(a.dataset.baI, 10) || 0);
      });
    });
    $('.ba-zu').addEventListener('click', () => dlg.close());
    $('.ba-vor').addEventListener('click', () => zeigen(pos - 1));
    $('.ba-nach').addEventListener('click', () => zeigen(pos + 1));
    dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); });
    dlg.addEventListener('keydown', e => {
      if (e.key === 'ArrowLeft' && pos > 0) { e.preventDefault(); zeigen(pos - 1); }
      if (e.key === 'ArrowRight' && pos < B.length - 1) { e.preventDefault(); zeigen(pos + 1); }
    });
    let startX = null;
    dlg.addEventListener('touchstart', e => { startX = e.touches.length === 1 ? e.touches[0].clientX : null; }, { passive: true });
    dlg.addEventListener('touchend', e => {
      if (startX === null) return;
      const dx = e.changedTouches[0].clientX - startX;
      startX = null;
      if (Math.abs(dx) < 50) return;
      if (dx < 0 && pos < B.length - 1) zeigen(pos + 1);
      if (dx > 0 && pos > 0) zeigen(pos - 1);
    }, { passive: true });
  });
})();
