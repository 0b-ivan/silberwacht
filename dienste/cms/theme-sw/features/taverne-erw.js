/* Silberwacht – Taverne (SW-128): @-Erwähnen, #-Verlinken, Datum und „Antworten“ – wie in Confluence.
 * Im Textfeld stehen lesbare Marken (@Name, @[Name mit Leerzeichen], [[Titel]], [[d:2026-12-03]]); die Ziele der [[Titel]]
 * landen als JSON im versteckten Feld „refs“ der Werkzeugleiste. Der Server macht daraus Links (features/taverne-erwaehnung.php). */
(function () {
    'use strict';
    var C = window.swTavErw;
    if (!C) return;

    var pop = document.createElement('div');
    pop.className = 'sw-tav-pop';
    pop.hidden = true;
    document.body.appendChild(pop);
    pop.addEventListener('mousedown', function (e) { if (e.target.tagName !== 'INPUT') e.preventDefault(); });   // Textfeld behält den Fokus

    var st = null;      // {ta, art: leute|dinge|datum, start, q, b, liste, sel, tool}
    var timer = 0, seq = 0;

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function bar(ta) { return document.querySelector('.sw-tav-tools[data-fuer="' + ta.id + '"]'); }
    function refsInput(ta) { var b = bar(ta); return b && b.querySelector('input[name="refs"]'); }
    function refsGet(ta) { var i = refsInput(ta); try { return i && i.value ? JSON.parse(i.value) : {}; } catch (e) { return {}; } }
    function refsSet(ta, o) { var i = refsInput(ta); if (i) i.value = JSON.stringify(o); }
    function thema(ta) { var b = bar(ta); return (b && +b.dataset.thema) || +C.thema || 0; }
    function felder() { return document.querySelectorAll('.sw-tav-tools[data-fuer]'); }

    // ------------------------------------------------------------ Cursor-Position (Spiegel-Div)
    var PROPS = ['boxSizing', 'width', 'height', 'overflowX', 'overflowY', 'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth',
        'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'fontStyle', 'fontVariant', 'fontWeight', 'fontStretch', 'fontSize', 'lineHeight',
        'fontFamily', 'textAlign', 'textTransform', 'textIndent', 'letterSpacing', 'wordSpacing', 'tabSize'];
    function caret(ta, pos) {
        var d = document.createElement('div'), cs = getComputedStyle(ta);
        PROPS.forEach(function (p) { d.style[p] = cs[p]; });
        d.style.position = 'absolute'; d.style.visibility = 'hidden'; d.style.whiteSpace = 'pre-wrap'; d.style.wordWrap = 'break-word';
        d.style.top = '0'; d.style.left = '-9999px';
        d.textContent = ta.value.slice(0, pos);
        var s = document.createElement('span');
        s.textContent = ta.value.slice(pos) || '.';
        d.appendChild(s);
        document.body.appendChild(d);
        var r = { top: s.offsetTop + parseInt(cs.borderTopWidth, 10), left: s.offsetLeft + parseInt(cs.borderLeftWidth, 10), h: parseInt(cs.lineHeight, 10) || 22 };
        document.body.removeChild(d);
        return r;
    }
    function platzieren() {
        if (!st) return;
        var ta = st.ta, r = ta.getBoundingClientRect(), c = caret(ta, st.start);
        var vw = document.documentElement.clientWidth, w = Math.min(380, vw - 16);
        var top = r.top + window.scrollY + c.top - ta.scrollTop + c.h + 4;
        top = Math.min(top, r.bottom + window.scrollY + 4);   // nie unter dem Feld hängen
        var left = r.left + window.scrollX + Math.min(c.left, r.width - 40);
        left = Math.max(window.scrollX + 8, Math.min(left, window.scrollX + vw - w - 8));
        pop.style.width = w + 'px';
        pop.style.top = top + 'px';
        pop.style.left = left + 'px';
    }

    // ------------------------------------------------------------ Öffnen, Laden, Zeichnen
    function oeffnen(ta, art, start, q, opt) {
        opt = opt || {};
        var neu = !st || st.ta !== ta || st.art !== art || st.start !== start;
        if (neu) st = { ta: ta, art: art, start: start, q: null, b: opt.b || '', liste: [], sel: 0, tool: !!opt.tool };
        else if (opt.b != null) st.b = opt.b;
        pop.hidden = false;
        platzieren();
        if (art === 'datum') { zeichneDatum(); return; }
        if (!neu && st.q === q && !opt.b) return;
        st.q = q;
        clearTimeout(timer);
        if (neu) zeichne(true);
        timer = setTimeout(laden, neu ? 0 : 160);
    }
    function schliessen() { st = null; pop.hidden = true; pop.innerHTML = ''; clearTimeout(timer); }

    function laden() {
        if (!st) return;
        var mein = ++seq, s = st;
        var url = C.rest + '?art=' + s.art + '&q=' + encodeURIComponent(s.q || '') + '&b=' + encodeURIComponent(s.b) + '&thema=' + thema(s.ta);
        fetch(url, { headers: { 'Accept': 'application/json', 'X-WP-Nonce': C.nonce }, credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
            .then(function (d) {
                if (mein !== seq || st !== s) return;
                s.liste = d.liste || [];
                s.sel = 0;
                // „#“ mitten im Satz ohne Treffer und mit Leerzeichen: kein Verlinken gemeint
                if (!s.liste.length && s.art === 'dinge' && !s.tool && /\s\S*\s|\s$/.test(s.q || '') && !s.b) { schliessen(); return; }
                zeichne(false);
            }).catch(function () { if (st === s) { s.liste = []; zeichne(false, 'Gerade nicht erreichbar.'); } });
    }

    function reiter() {
        if (st.art !== 'dinge') return '';
        var h = '<div class="sw-tav-pop-tabs" role="tablist"><button type="button" role="tab" data-b=""' + (st.b === '' ? ' aria-selected="true"' : '') + '>Alle</button>';
        (C.reiter || []).forEach(function (r) {
            h += '<button type="button" role="tab" data-b="' + esc(r.k) + '"' + (st.b === r.k ? ' aria-selected="true"' : '') + '><span aria-hidden="true">' + esc(r.i) + '</span> ' + esc(r.n) + '</button>';
        });
        return h + '</div>';
    }

    function symbol(x) {
        if (st.art === 'leute') {
            var ini = esc((x.t || '?').charAt(0).toUpperCase());
            return '<span class="sw-tav-pop-av is-' + esc(x.k) + '"' + (x.c ? ' style="background:' + esc(x.c) + '"' : '') + '>' + ini + '</span>';
        }
        if (x.i && x.i.charAt(0) === '<') return '<span class="sw-tav-pop-ico">' + x.i + '</span>';   // Symbolbild vom Server (sw_su_icon)
        return '<span class="sw-tav-pop-ico is-emo" aria-hidden="true">' + esc(x.i || '🔗') + '</span>';
    }

    function zeichne(laedt, fehler) {
        if (!st) return;
        var kopf = st.art === 'leute' ? 'Person erwähnen' : 'Verlinken';
        var h = '<div class="sw-tav-pop-kopf">' + kopf + (st.q ? ' · „' + esc(st.q) + '“' : '') + '<span>↑↓ wählen · Enter einfügen · Esc</span></div>' + reiter();
        if (st.liste.length) {
            h += '<ul role="listbox">';
            st.liste.forEach(function (x, i) {
                h += '<li role="option" data-i="' + i + '"' + (i === st.sel ? ' class="is-sel" aria-selected="true"' : '') + '>' + symbol(x)
                    + '<span class="sw-tav-pop-txt"><span class="sw-tav-pop-t"' + (x.c && st.art !== 'leute' ? ' style="color:' + esc(x.c) + '"' : '') + '>' + esc(x.t) + '</span>'
                    + (x.k === 'bot' ? ' <span class="sw-tav-badge">Bot</span>' : '') + (x.s ? '<small>' + esc(x.s) + '</small>' : '') + '</span></li>';
            });
            h += '</ul>';
        } else {
            var leer = fehler || (laedt ? 'Suche …' : st.art === 'leute' ? 'Niemand mit diesem Namen am Stammtisch.'
                : (st.q || '').length < 3 && st.b !== 'termin' ? 'Tippe mindestens 3 Buchstaben – oder wähl einen Termin.' : 'Nichts gefunden.');
            h += '<p class="sw-tav-pop-leer">' + esc(leer) + '</p>';
        }
        pop.innerHTML = h;
        var sel = pop.querySelector('li.is-sel');
        if (sel && sel.scrollIntoView) sel.scrollIntoView({ block: 'nearest' });
    }

    function ymd(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
    function zeichneDatum() {
        var heute = new Date(), morgen = new Date(), sa = new Date();
        morgen.setDate(heute.getDate() + 1);
        sa.setDate(heute.getDate() + ((6 - heute.getDay() + 7) % 7 || 7));
        pop.innerHTML = '<div class="sw-tav-pop-kopf">Datum einfügen<span>Esc schließt</span></div>'
            + '<div class="sw-tav-pop-datum"><input type="date" value="' + ymd(heute) + '" aria-label="Datum">'
            + '<button type="button" data-d="' + ymd(heute) + '">Heute</button><button type="button" data-d="' + ymd(morgen) + '">Morgen</button>'
            + '<button type="button" data-d="' + ymd(sa) + '">Samstag</button><button type="button" class="is-ok" data-ok>Einfügen</button></div>';
    }

    // ------------------------------------------------------------ Einfügen
    function einsetzen(ta, start, text) {
        var ende = ta.selectionStart;
        if (ende < start) ende = start;
        var vor = ta.value.slice(0, start), nach = ta.value.slice(ende);
        if (nach && !/^\s/.test(nach)) text += ' ';
        else if (!nach) text += ' ';
        ta.value = vor + text + nach;
        var p = (vor + text).length + (nach && /^\s/.test(nach) ? 1 : 0);
        ta.focus();
        ta.setSelectionRange(p, p);
    }
    function waehlen(i) {
        if (!st) return;
        var x = st.liste[i];
        if (!x) return;
        var ta = st.ta, start = st.start;
        if (st.art === 'leute') {
            einsetzen(ta, start, x.ins);
        } else {
            var r = refsGet(ta);
            r[x.ins] = { k: x.k, u: x.url, c: x.c || '' };
            refsSet(ta, r);
            einsetzen(ta, start, '[[' + x.ins + ']]');
        }
        schliessen();
    }
    function datumEinsetzen(d) {
        if (!st || !/^\d{4}-\d{2}-\d{2}$/.test(d)) return;
        var ta = st.ta, start = st.start;
        schliessen();
        einsetzen(ta, start, '[[d:' + d + ']]');
    }

    pop.addEventListener('click', function (e) {
        if (!st) return;
        var t = e.target.closest('[data-b]');
        if (t) {
            var b = t.dataset.b;
            if (b === 'datum') { st.art = 'datum'; zeichneDatum(); return; }
            st.b = b; st.liste = []; zeichne(true); laden();
            return;
        }
        var d = e.target.closest('[data-d]');
        if (d) { datumEinsetzen(d.dataset.d); return; }
        if (e.target.closest('[data-ok]')) { datumEinsetzen((pop.querySelector('input[type="date"]') || {}).value || ''); return; }
        var li = e.target.closest('li[data-i]');
        if (li) waehlen(+li.dataset.i);
    });
    pop.addEventListener('keydown', function (e) {
        if (e.target.matches('input[type="date"]')) {
            if (e.key === 'Enter') { e.preventDefault(); datumEinsetzen(e.target.value); }
            if (e.key === 'Escape') { var ta = st && st.ta; schliessen(); if (ta) ta.focus(); }
        }
    });

    // ------------------------------------------------------------ Erkennen im Textfeld
    function pruefen(ta) {
        var pos = ta.selectionStart;
        if (pos !== ta.selectionEnd) return;
        var txt = ta.value.slice(0, pos);
        var m = txt.match(/(^|[\s(„"'])@(\[[^\]\n]{0,24}|[^\s@\[\]()"„“,.!?;:]{0,24})$/);
        if (m) { oeffnen(ta, 'leute', pos - m[2].length - 1, m[2].replace(/^\[/, '')); return; }
        var d = txt.match(/(^|[\s(„"'])#([^\n#\[\]]{0,40})$/);
        if (d) { oeffnen(ta, 'dinge', pos - d[2].length - 1, d[2]); return; }
        if (st && st.ta === ta && st.art !== 'datum') schliessen();
    }

    function binden(ta) {
        if (ta.dataset.swErw) return;
        ta.dataset.swErw = '1';
        ta.addEventListener('input', function () { pruefen(ta); });
        ta.addEventListener('click', function () { if (st && st.ta === ta) pruefen(ta); });
        ta.addEventListener('blur', function () { setTimeout(function () { if (st && st.ta === ta && !pop.contains(document.activeElement)) schliessen(); }, 150); });
        ta.addEventListener('keydown', function (e) {
            if (!st || st.ta !== ta || pop.hidden) return;
            if (st.art === 'datum') { if (e.key === 'Escape') { e.preventDefault(); schliessen(); } return; }
            var n = st.liste.length;
            if (e.key === 'ArrowDown' && n) { e.preventDefault(); st.sel = (st.sel + 1) % n; zeichne(false); }
            else if (e.key === 'ArrowUp' && n) { e.preventDefault(); st.sel = (st.sel - 1 + n) % n; zeichne(false); }
            else if ((e.key === 'Enter' || e.key === 'Tab') && n) { e.preventDefault(); waehlen(st.sel); }
            else if (e.key === 'Escape') { e.preventDefault(); schliessen(); }
        });
    }
    Array.prototype.forEach.call(felder(), function (b) { var ta = document.getElementById(b.dataset.fuer); if (ta) binden(ta); });
    window.addEventListener('resize', platzieren);
    document.addEventListener('scroll', function () { if (st) platzieren(); }, { passive: true });
    document.addEventListener('mousedown', function (e) { if (st && !pop.contains(e.target) && e.target !== st.ta && !e.target.closest('.sw-tav-tools')) schliessen(); });

    // ------------------------------------------------------------ Werkzeugleiste
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.sw-tav-tools [data-tool]');
        if (!btn) return;
        e.preventDefault();
        var ta = document.getElementById(btn.closest('.sw-tav-tools').dataset.fuer);
        if (!ta) return;
        var tool = btn.dataset.tool;
        ta.focus();
        var pos = ta.selectionStart, vor = ta.value.slice(0, pos);
        var luecke = vor && !/\s$/.test(vor) ? ' ' : '';
        if (tool === 'datum') {
            if (luecke) { ta.setRangeText(luecke, pos, ta.selectionEnd, 'end'); pos += 1; }
            st = null;
            oeffnen(ta, 'datum', pos, '', { tool: true });
            var inp = pop.querySelector('input[type="date"]');
            if (inp) inp.focus();
            return;
        }
        var zeichen = tool === 'leute' ? '@' : '#';
        ta.setRangeText(luecke + zeichen, pos, ta.selectionEnd, 'end');
        var start = pos + luecke.length;
        st = null;
        oeffnen(ta, tool === 'leute' ? 'leute' : 'dinge', start, '', { tool: true, b: tool === 'termin' ? 'termin' : '' });
    });

    // ------------------------------------------------------------ Antworten (kurze Zeile + @Autor)
    function zitatForm(form) { return form && form.querySelector('.sw-tav-zitatform'); }
    document.addEventListener('click', function (e) {
        var a = e.target.closest('.sw-tav-antw');
        var zit = e.target.closest('.sw-tav-zit');
        var weg = e.target.closest('.sw-tav-zitweg');
        var form = document.getElementById('antworten');
        var zf = zitatForm(form);
        if (zit && zf) {   // Zitieren (taverne.js setzt Zitat) – hier nur die Art
            zf.querySelector('input[name="kurz"]').value = '';
            var za = zf.querySelector('.sw-tav-zitart'); if (za) za.textContent = 'Zitat von';
            return;
        }
        if (weg && zf) { zf.querySelector('input[name="kurz"]').value = ''; return; }
        if (!a || !form) return;
        e.preventDefault();
        var ta = form.querySelector('textarea');
        if (zf && +a.dataset.id) {
            zf.hidden = false;
            zf.querySelector('b').textContent = a.dataset.autor;
            zf.querySelector('input[name="zitat"]').value = a.dataset.id;
            zf.querySelector('input[name="kurz"]').value = '1';
            var art = zf.querySelector('.sw-tav-zitart'); if (art) art.textContent = 'Antwort an';
        } else if (zf) {
            zf.hidden = true;
            zf.querySelector('input[name="zitat"]').value = '';
            zf.querySelector('input[name="kurz"]').value = '';
        }
        if (ta) {
            var marke = a.dataset.marke || ('@' + a.dataset.autor);
            if (ta.value.indexOf(marke) === -1) ta.value = marke + ' ' + ta.value.replace(/^\s+/, '');
            form.scrollIntoView({ behavior: 'smooth', block: 'center' });
            ta.focus({ preventScroll: true });
            ta.setSelectionRange(ta.value.length, ta.value.length);
        }
    });
})();
