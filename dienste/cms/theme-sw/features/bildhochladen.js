/* Bilder einsenden (features/bildhochladen.php): Hochlade-Feld in der Galerie und unter Artikeln der Wissensdatenbank,
   Bilder nacheinander an sw/v1/bildarchiv/hochladen; „Bild löschen“ in der Großansicht der Galerie. */
(function () {
  'use strict';
  const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };

  document.querySelectorAll('.ba-hoch').forEach(feld => {
    const rest = feld.dataset.rest, nonce = feld.dataset.nonce, kontext = feld.dataset.kontext || '';
    const liste = feld.querySelector('.ba-hoch-liste'), input = feld.querySelector('input[type=file]');
    const schlange = [];
    let laeuft = false;

    function aufnehmen(dateien) {
      [...dateien].forEach(d => {
        const li = el('li', 'ba-hoch-eintrag is-warte');
        const bild = el('img'); bild.alt = ''; bild.src = URL.createObjectURL(d);
        const text = el('div', 'ba-hoch-info');
        text.append(el('b', null, d.name), el('span', 'ba-hoch-status', 'Wartet …'));
        li.append(bild, text);
        liste.prepend(li);
        schlange.push([d, li]);
      });
      weiter();
    }

    // Link: der Server lädt das Bild selbst (auch Seiten wie ArtStation – dann deren Vorschaubild)
    function linkAufnehmen(url) {
      url = (url || '').trim();
      if (!/^https?:\/\/\S+$/i.test(url)) return false;
      const li = el('li', 'ba-hoch-eintrag is-warte');
      const bild = el('img'); bild.alt = ''; bild.referrerPolicy = 'no-referrer'; bild.src = url;
      bild.addEventListener('error', () => bild.classList.add('is-leer'), { once: true });
      const text = el('div', 'ba-hoch-info');
      let name = url; try { const u = new URL(url); name = u.hostname + decodeURIComponent(u.pathname).slice(-60); } catch (e) {}
      text.append(el('b', null, name), el('span', 'ba-hoch-status', 'Wartet …'));
      li.append(bild, text);
      liste.prepend(li);
      schlange.push([{ url }, li]);
      weiter();
      return true;
    }

    // Datei vor dem Senden lesen: iCloud-Platzhalter oder verschobene Dateien kann der Browser nicht öffnen; Format an den ersten Bytes erkennen
    async function pruefeDatei(d) {
      let b;
      try { b = new Uint8Array(await d.slice(0, 16).arrayBuffer()); }
      catch (e) {
        console.warn('[Bildarchiv] Datei nicht lesbar:', d.name, e && e.name, e && e.message);
        return 'Die Datei ließ sich nicht lesen. Liegt sie nur in der iCloud oder wurde sie verschoben? Speichere sie auf dem Rechner und wähle sie neu.';
      }
      const txt = String.fromCharCode(...b.slice(4, 12));
      if (/^ftyp(heic|heix|hevc|mif1|msf1|avif)/.test(txt)) return 'Das ist ein HEIC- bzw. AVIF-Foto (z. B. vom iPhone), auch wenn die Endung anders lautet. Bitte als JPG oder PNG exportieren und neu hochladen.';
      const jpg = b[0] === 0xFF && b[1] === 0xD8, png = b[0] === 0x89 && b[1] === 0x50 && b[2] === 0x4E && b[3] === 0x47;
      const webp = String.fromCharCode(...b.slice(0, 4)) === 'RIFF' && String.fromCharCode(...b.slice(8, 12)) === 'WEBP';
      if (!jpg && !png && !webp) return 'Das ist kein Bild im Format JPG, PNG oder WebP (die Dateiendung täuscht).';
      if (d.size > 15 * 1048576) return 'Die Datei ist größer als 15 MB.';
      return '';
    }

    async function weiter() {
      if (laeuft || !schlange.length) return;
      laeuft = true;
      const [d, li] = schlange.shift();
      const problem = d.url ? '' : await pruefeDatei(d);
      if (problem) { fertig(li, { ok: false, grund: problem }); laeuft = false; weiter(); return; }
      li.className = 'ba-hoch-eintrag is-laeuft';
      li.querySelector('.ba-hoch-status').textContent = d.url ? 'Wird geladen, erkannt und geprüft …' : 'Wird erkannt und geprüft …';
      const fd = new FormData(); if (d.url) fd.append('url', d.url); else fd.append('bild', d); if (kontext) fd.append('kontext', kontext);
      let r;
      try {
        const a = await fetch(rest + 'hochladen', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } });
        const t = await a.text();
        try { r = JSON.parse(t); } catch (e) { r = null; }
        if (!r || typeof r !== 'object') r = { ok: false, grund: 'Fehler auf dem Server (' + a.status + '). Bitte später noch einmal versuchen.' };
        else if (!('ok' in r)) r = { ok: false, grund: r.message || 'Fehler ' + a.status };
      } catch (e) {
        console.warn('[Bildarchiv] Hochladen fehlgeschlagen:', d.name, e && e.name, e && e.message);
        r = { ok: false, grund: 'Keine Verbindung zum Server. Bitte noch einmal versuchen.' };
      }
      fertig(li, r);
      laeuft = false;
      weiter();
    }

    function fertig(li, r) {
      const status = li.querySelector('.ba-hoch-status');
      status.textContent = '';
      const zu = el('button', 'ba-hoch-zu', '×'); zu.type = 'button'; zu.setAttribute('aria-label', 'Meldung schließen');
      zu.addEventListener('click', () => li.remove());
      li.append(zu);
      if (!r.ok) {
        li.className = 'ba-hoch-eintrag is-nein';
        status.append(el('strong', null, 'Verworfen: '), document.createTextNode(r.grund || 'Das Bild passt nicht.'));
        if (r.url) { const a = el('a', null, ' Zum Bild →'); a.href = r.url; status.append(a); }
        else if (r.galerie && feld.dataset.galerie) { const a = el('a', null, ' Zur Galerie →'); a.href = feld.dataset.galerie; status.append(a); }
        return;
      }
      li.className = 'ba-hoch-eintrag is-ok';
      li.querySelector('b').textContent = r.titel;
      status.append(el('strong', null, 'Aufgenommen. '), document.createTextNode(r.zeigt || ''));
      if (r.ruhm > 0) status.append(' ', el('span', 'ba-hoch-ruhm', '+' + r.ruhm + ' Ruhm'));
      const tags = el('span', 'ba-hoch-tags');
      (r.tags || []).forEach(([art, wert]) => { const c = el('span', 'ba-chip'); c.append(el('b', null, art + ':'), document.createTextNode(wert)); tags.append(c); });
      const a = el('a', null, 'Im Bildarchiv ansehen →'); a.href = r.url;
      li.querySelector('.ba-hoch-info').append(tags, a);
      // Unter einem Artikel: Vorschaubild gleich in die Leiste
      const reihe = feld.closest('.sw-ba-leiste')?.querySelector('.ba-leiste-reihe');
      if (reihe && r.k) {
        const v = el('a'); v.href = r.url; v.title = r.titel;
        const i = el('img'); i.src = r.k; i.alt = r.titel; i.width = r.kw; i.height = r.kh;
        v.append(i); reihe.prepend(v); reihe.hidden = false;
      }
    }

    input.addEventListener('change', () => { aufnehmen(input.files); input.value = ''; });
    ['dragenter', 'dragover'].forEach(t => feld.addEventListener(t, e => { e.preventDefault(); feld.classList.add('is-ziehen'); }));
    ['dragleave', 'drop'].forEach(t => feld.addEventListener(t, e => { e.preventDefault(); if (t === 'drop' || !feld.contains(e.relatedTarget)) feld.classList.remove('is-ziehen'); }));
    feld.addEventListener('drop', e => {
      if (e.dataTransfer?.files?.length) { aufnehmen(e.dataTransfer.files); return; }
      const link = (e.dataTransfer?.getData('text/uri-list') || e.dataTransfer?.getData('text/plain') || '').split(/\r?\n/).find(z => /^https?:/i.test(z));
      if (link) linkAufnehmen(link);   // Bild aus einem anderen Browserfenster hineingezogen
    });
    // Link-Feld: „Laden“ oder Enter; eingefügte Bilder (Strg/Cmd+V) werden direkt hochgeladen
    const form = feld.querySelector('.ba-hoch-link'), linkInput = form && form.querySelector('input');
    if (form) {
      form.addEventListener('submit', e => {
        e.preventDefault();
        if (linkAufnehmen(linkInput.value)) linkInput.value = '';
        else { linkInput.setCustomValidity('Bitte eine Adresse mit https:// einfügen.'); linkInput.reportValidity(); }
      });
      linkInput.addEventListener('input', () => linkInput.setCustomValidity(''));
    }
    feld.addEventListener('paste', e => {
      const dateien = [...(e.clipboardData?.files || [])].filter(f => f.type.startsWith('image/'));
      if (dateien.length) { e.preventDefault(); aufnehmen(dateien); }
    });

    // Löschen in der Großansicht der Galerie
    const dlg = document.querySelector('.sw-ba-galerie .ba-dialog');
    const darf = feld.dataset.loeschen || '';
    if (!dlg || !darf || kontext) return;
    const eigene = darf === 'alle' ? null : new Set(darf.split(',').filter(Boolean));
    const knopf = el('button', 'ba-chip ba-loeschen', 'Bild löschen'); knopf.type = 'button'; knopf.hidden = true;
    const meldung = el('p', 'ba-loeschen-meldung');
    // unter die Angaben, nicht ans Ende: dort stand er unter den verwandten Bildern und wurde an der Kante abgeschnitten (SW-761)
    const ort = dlg.querySelector('.ba-angaben');
    if (ort) ort.after(knopf, meldung); else dlg.querySelector('figcaption').append(knopf, meldung);
    const aktuell = () => new URLSearchParams(location.search).get('bild') || '';
    let sicher = false;
    const pruefen = () => {
      sicher = false; knopf.textContent = 'Bild löschen'; meldung.textContent = '';
      // Server löscht nur Konzeptkunst und Eingesandtes (sw_bh_rest_loeschen), Mitspieler nur ihre eigenen Bilder
      const loeschbar = /^(Konzeptkunst|Eingesandt)/.test(dlg.querySelector('.ba-wer')?.textContent || '');
      knopf.hidden = !loeschbar || (eigene ? !eigene.has(aktuell()) : false);
    };
    new MutationObserver(pruefen).observe(dlg.querySelector('h3'), { childList: true, characterData: true, subtree: true });
    pruefen();   // bei ?bild= ist die Großansicht schon gefüllt, bevor der Beobachter läuft
    knopf.addEventListener('click', async () => {
      if (!sicher) { sicher = true; knopf.textContent = 'Wirklich endgültig löschen?'; return; }
      knopf.disabled = true;
      try {
        const a = await fetch(rest + 'loeschen', { method: 'POST', credentials: 'same-origin',
          headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ id: parseInt(aktuell(), 10) }) });
        const r = await a.json();
        if (r.ok) { const q = new URLSearchParams(location.search); q.delete('bild'); location.search = q.toString(); return; }
        meldung.textContent = r.message || 'Löschen ging nicht.';
      } catch (e) { meldung.textContent = 'Keine Verbindung zum Server.'; }
      knopf.disabled = false; sicher = false; knopf.textContent = 'Bild löschen';
    });
  });
})();
