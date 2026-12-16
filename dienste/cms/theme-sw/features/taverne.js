/* Silberwacht – Taverne (SW-72): neue Antworten ohne Neuladen, „X schreibt …“, Prost, Zitieren ohne Neuladen */
(function () {
    'use strict';
    var root = document.querySelector('.sw-tav[data-thema]');

    // ------------------------------------------------------------ Prost (überall, wo Knöpfe sind)
    document.addEventListener('click', function (e) {
        var b = e.target.closest('.sw-tav-prost[data-id]');
        if (!b || b.disabled) return;
        var rest = (root && root.dataset.rest) || '', nonce = root ? root.dataset.nonce : '';
        if (!rest || !nonce) return;
        b.disabled = true;
        fetch(rest + 'prost', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
            body: JSON.stringify({ typ: b.dataset.typ, id: +b.dataset.id })
        }).then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); }).then(function (d) {
            b.setAttribute('aria-pressed', d.an ? 'true' : 'false');
            var n = b.querySelector('b');
            if (n) n.textContent = d.n ? d.n : '';
        }).catch(function () { }).then(function () { b.disabled = false; });
    });

    if (!root) return;
    var thema = root.dataset.thema, rest = root.dataset.rest, nonce = root.dataset.nonce;
    var list = root.querySelector('.sw-tav-replies');
    var head = root.querySelector('.sw-tav-sub');
    var schreibt = root.querySelector('.sw-tav-schreibt');
    var form = root.querySelector('#antworten');

    // ------------------------------------------------------------ Zitieren ohne Neuladen
    var zf = form && form.querySelector('.sw-tav-zitatform');
    root.addEventListener('click', function (e) {
        var a = e.target.closest('.sw-tav-zit');
        if (a && zf) {
            e.preventDefault();
            zf.hidden = false;
            zf.querySelector('b').textContent = a.dataset.autor;
            zf.querySelector('input').value = a.dataset.id;
            var ta = form.querySelector('textarea');
            form.scrollIntoView({ behavior: 'smooth', block: 'center' });
            if (ta) ta.focus({ preventScroll: true });
            return;
        }
        if (e.target.closest('.sw-tav-zitweg') && zf) {
            zf.hidden = true;
            zf.querySelector('input').value = '';
        }
    });

    // ------------------------------------------------------------ Nachladen
    if (!list || !rest) return;
    function letzteId() {
        var ids = Array.prototype.map.call(list.querySelectorAll('li[data-id]'), function (li) { return +li.dataset.id; });
        return ids.length ? Math.max.apply(null, ids) : 0;
    }
    var fails = 0;
    function tick() {
        if (document.hidden) { setTimeout(tick, 20000); return; }
        var h = { 'Accept': 'application/json' };
        if (nonce) h['X-WP-Nonce'] = nonce;
        fetch(rest + thema + '?nach=' + letzteId(), { headers: h, credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
            if (!r.ok) throw new Error(r.status);
            return r.json();
        }).then(function (d) {
            fails = 0;
            (d.neu || []).forEach(function (x) {
                if (list.querySelector('li[data-id="' + x.id + '"]')) return;
                var t = document.createElement('template');
                t.innerHTML = x.html.trim();
                var li = t.content.firstElementChild;
                li.classList.add('is-neu');
                list.appendChild(li);
            });
            if ((d.neu || []).length) {
                var leer = root.querySelector('.sw-tav-leer');
                if (leer) leer.remove();
            }
            if (head && typeof d.n === 'number') head.textContent = d.n === 1 ? '1 Antwort' : d.n + ' Antworten';
            if (schreibt) {
                schreibt.hidden = !d.schreibt;
                var s = schreibt.querySelector('span:last-child');
                if (s) s.textContent = d.schreibt || '';
            }
        }).catch(function () { fails++; }).then(function () {
            setTimeout(tick, fails > 3 ? 120000 : 20000);
        });
    }
    setTimeout(tick, 20000);
})();
