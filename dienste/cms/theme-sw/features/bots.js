/* Silberwacht – Die Bots: Belauscht (Auto-Aktualisierung) und Beziehungsnetz (eigenes Kräfte-Layout, SVG) */
(function () {
    'use strict';

    // ------------------------------------------------------------ Belauscht
    function relTime(ts, now) {
        var d = Math.max(0, Math.round(now - ts));
        if (d < 60) return 'gerade eben';
        if (d < 3600) return 'vor ' + Math.round(d / 60) + ' min';
        if (d < 86400) return 'vor ' + Math.round(d / 3600) + ' Std';
        return null;
    }
    function updateTimes(root) {
        var now = Date.now() / 1000;
        root.querySelectorAll('time[data-ts]').forEach(function (t) {
            if (!t.dataset.abs) t.dataset.abs = t.textContent;
            var r = relTime(+t.dataset.ts, now);
            t.textContent = r || t.dataset.abs;
            t.title = t.dataset.abs;
        });
    }
    function initBelauscht(root) {
        var list = root.querySelector('.sw-bel-list');
        var live = root.querySelector('.sw-bel-live');
        var url = root.dataset.rest, nonce = root.dataset.nonce, every = +root.dataset.interval || 20000;
        if (!url) return;
        if (!list) {
            list = document.createElement('ol');
            list.className = 'sw-bel-list';
            root.appendChild(list);
        }
        updateTimes(root);
        var fails = 0, timer = null;
        function tick() {
            if (document.hidden) { timer = setTimeout(tick, every); return; }
            var h = { 'Accept': 'application/json' };
            if (nonce) h['X-WP-Nonce'] = nonce;
            fetch(url, { headers: h, credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
                if (!r.ok) throw new Error(r.status);
                return r.json();
            }).then(function (j) {
                fails = 0;
                if (live) live.classList.remove('is-off');
                var have = {};
                list.querySelectorAll('[data-id]').forEach(function (li) { have[li.dataset.id] = li; });
                var items = (j && j.items) || [];
                var tpl = document.createElement('template');
                // neue Zeilen oben einfügen (älteste zuerst, damit die Reihenfolge stimmt)
                for (var i = items.length - 1; i >= 0; i--) {
                    if (have[items[i].id]) continue;
                    tpl.innerHTML = items[i].html;
                    var li = tpl.content.firstElementChild;
                    if (!li) continue;
                    li.classList.add('is-new');
                    list.insertBefore(li, list.firstChild);
                }
                var all = list.querySelectorAll('[data-id]');
                for (var k = 40; k < all.length; k++) all[k].remove();
                var empty = root.querySelector('.sw-notice, .sw-leer');   // SW-725
                if (empty && items.length) empty.remove();
                updateTimes(root);
            }).catch(function () {
                fails++;
                if (live) live.classList.add('is-off');
            }).finally(function () {
                timer = setTimeout(tick, fails > 3 ? every * 3 : every);
            });
        }
        timer = setTimeout(tick, every);
    }

    // ------------------------------------------------------------ Beziehungsnetz (Seite /beziehungen/ und Steckbrief)
    // Zoomen (Strg/⌘ + Mausrad, Trackpad-Geste, zwei Finger, Knöpfe), Ansicht verschieben (Hintergrund ziehen),
    // Punkte verschieben (Punkt ziehen). Im Steckbrief öffnet Tippen den Steckbrief, auf /beziehungen/ wählt das erste
    // Tippen den Bot aus (Infokasten, Nachbarn hervorgehoben), das zweite öffnet den Steckbrief.
    // Gestaltung nach den üblichen Regeln für Netzgraphen (SW-7): Teilnetze getrennt anordnen und nebeneinander packen,
    // kleine Punkte (Fläche ~ Zahl der Verbindungen), Namen nur, wo Platz ist (der Rest beim Zeigen und beim Zoomen),
    // dünne Linien, die beim Zoomen dünn bleiben, Arten einzeln ein- und ausblendbar, Einzelheiten erst auf Wunsch.
    var SVGNS = 'http://www.w3.org/2000/svg';
    var COL = { freund: '#6fbf5a', rivale: '#d0483b', bekannt: '#a89878', gilde: 'rgba(226,176,74,.55)' };
    var SPRING = { freund: 1, bekannt: 0.7, rivale: 0.3, gilde: 0.45 };   // Rivalen ziehen kaum: sie verbinden Gruppen, statt sie zu verkleben
    var KIND_PL = { freund: 'Freunde', bekannt: 'Flüchtig bekannt', rivale: 'Rivalen', gilde: 'Gilde' };

    function el(name, attrs, parent) {
        var e = document.createElementNS(SVGNS, name);
        for (var k in attrs) e.setAttribute(k, attrs[k]);
        if (parent) parent.appendChild(e);
        return e;
    }

    // Fruchterman-Reingold mit Schwerkraft auf einer Teilmenge (Indizes), deterministischer Start auf einem Kreis
    function forces(nodes, ids, E, fixedMid) {
        var n = ids.length, i, j, it;
        ids.forEach(function (id, k) {
            var nd = nodes[id], a = (k / Math.max(1, n)) * Math.PI * 2 + 0.3, r = nd.kind === 'guild' ? 0.2 : 0.42;
            nd.x = nd.fixed ? 0.5 : 0.5 + Math.cos(a) * r;
            nd.y = nd.fixed ? 0.5 : 0.5 + Math.sin(a) * r;
        });
        if (n < 2) return;
        var k = Math.sqrt(1 / n) * 0.8, t = 0.1, iters = n > 40 ? 500 : 380, grav = fixedMid ? 25 : 9;
        var dx = new Float64Array(nodes.length), dy = new Float64Array(nodes.length);
        for (it = 0; it < iters; it++) {
            for (i = 0; i < n; i++) { dx[ids[i]] = 0; dy[ids[i]] = 0; }
            for (i = 0; i < n; i++) {
                var A = nodes[ids[i]];
                for (j = i + 1; j < n; j++) {
                    var B = nodes[ids[j]];
                    var vx = A.x - B.x, vy = A.y - B.y, d = Math.sqrt(vx * vx + vy * vy) + 1e-6;
                    var f = (k * k) / d;
                    vx /= d; vy /= d;
                    dx[ids[i]] += vx * f; dy[ids[i]] += vy * f;
                    dx[ids[j]] -= vx * f; dy[ids[j]] -= vy * f;
                }
            }
            E.forEach(function (e) {
                var a = nodes[e[0]], b = nodes[e[1]];
                var vx = a.x - b.x, vy = a.y - b.y, d = Math.sqrt(vx * vx + vy * vy) + 1e-6;
                var f = (d * d) / k * e[2];
                vx /= d; vy /= d;
                dx[e[0]] -= vx * f; dy[e[0]] -= vy * f;
                dx[e[1]] += vx * f; dy[e[1]] += vy * f;
            });
            for (i = 0; i < n; i++) {
                var N = nodes[ids[i]], q = ids[i];
                if (N.fixed) continue;
                dx[q] += (0.5 - N.x) * grav * k;
                dy[q] += (0.5 - N.y) * grav * k;
                var len = Math.sqrt(dx[q] * dx[q] + dy[q] * dy[q]) + 1e-9, step = Math.min(len, t);
                N.x += dx[q] / len * step;
                N.y += dy[q] / len * step;
            }
            t = Math.max(0.002, t * 0.985);
        }
        // Überlappung auflösen: Mindestabstand zwischen allen Punkten
        var dmin = k * 0.6;
        for (it = 0; it < 40; it++) {
            for (i = 0; i < n; i++) for (j = i + 1; j < n; j++) {
                var P = nodes[ids[i]], Q = nodes[ids[j]];
                var ux = P.x - Q.x, uy = P.y - Q.y, dd = Math.sqrt(ux * ux + uy * uy) + 1e-9;
                if (dd >= dmin) continue;
                var push = (dmin - dd) / 2;
                ux /= dd; uy /= dd;
                if (!P.fixed) { P.x += ux * push; P.y += uy * push; }
                if (!Q.fixed) { Q.x -= ux * push; Q.y -= uy * push; }
            }
        }
    }

    // Anordnung: jedes Teilnetz (Zusammenhangskomponente) für sich, dann zeilenweise nebeneinander gepackt (Seitenverhältnis aspect)
    function layout(nodes, edges, aspect) {
        var idx = {}, n = nodes.length;
        if (!n) return;   // alle Arten ausgeblendet: nichts anzuordnen (sonst comps[0] undefiniert, SW-783)
        nodes.forEach(function (nd, k) { idx[nd.id] = k; });
        var E = edges.map(function (e) { return [idx[e.s], idx[e.t], SPRING[e.kind] || 0.6]; })
            .filter(function (e) { return e[0] !== undefined && e[1] !== undefined; });
        var fixed = nodes.some(function (nd) { return nd.fixed; });
        if (fixed) {   // Steckbrief: ein Netz um die Mitte
            forces(nodes, nodes.map(function (x, k) { return k; }), E, true);
            var minX = Infinity, maxX = -Infinity, minY = Infinity, maxY = -Infinity;
            nodes.forEach(function (nd) { minX = Math.min(minX, nd.x); maxX = Math.max(maxX, nd.x); minY = Math.min(minY, nd.y); maxY = Math.max(maxY, nd.y); });
            var rx = Math.max(0.5 - minX, maxX - 0.5, 1e-6), ry = Math.max(0.5 - minY, maxY - 0.5, 1e-6);
            nodes.forEach(function (nd) { nd.nx = (nd.x - 0.5 + rx) / (2 * rx); nd.ny = (nd.y - 0.5 + ry) / (2 * ry); });
            return;
        }
        // Komponenten (Union-Find)
        var par = nodes.map(function (x, k) { return k; });
        function find(a) { while (par[a] !== a) { par[a] = par[par[a]]; a = par[a]; } return a; }
        E.forEach(function (e) { par[find(e[0])] = find(e[1]); });
        var comp = {};
        for (var i = 0; i < n; i++) (comp[find(i)] = comp[find(i)] || []).push(i);
        var comps = Object.keys(comp).map(function (r) {
            var ids = comp[r], inC = {};
            ids.forEach(function (q) { inC[q] = 1; });
            forces(nodes, ids, E.filter(function (e) { return inC[e[0]]; }), false);
            var x0 = Infinity, x1 = -Infinity, y0 = Infinity, y1 = -Infinity;
            ids.forEach(function (q) { x0 = Math.min(x0, nodes[q].x); x1 = Math.max(x1, nodes[q].x); y0 = Math.min(y0, nodes[q].y); y1 = Math.max(y1, nodes[q].y); });
            var bw = Math.max(x1 - x0, 1e-3), bh = Math.max(y1 - y0, 1e-3);
            var ar = Math.max(0.4, Math.min(2.5, bw / bh)), s = Math.sqrt(ids.length) * (ids.length <= 3 ? 0.55 : 1);   // Paare nicht auseinanderziehen
            var w = ids.length > 1 ? s * Math.sqrt(ar) : 0, h = ids.length > 1 ? s / Math.sqrt(ar) : 0;
            ids.forEach(function (q) { nodes[q].cx = (nodes[q].x - x0) / bw * w; nodes[q].cy = (nodes[q].y - y0) / bh * h; });
            return { ids: ids, w: w, h: h };
        });
        comps.sort(function (a, b) { return b.ids.length - a.ids.length || b.w - a.w; });
        // Zeilen füllen: Zielbreite aus Gesamtfläche und Seitenverhältnis
        var gap = 1.1, area = 0;
        comps.forEach(function (c) { area += (c.w + gap) * (c.h + gap); });
        var rowMax = Math.max(comps[0].w, Math.sqrt(area * aspect) * 1.05);
        var rows = [], row = null;
        comps.forEach(function (c) {
            if (!row || row.w + c.w > rowMax) { row = { items: [], w: 0, h: 0 }; rows.push(row); }
            row.items.push(c); c.x = row.w; row.w += c.w + gap; row.h = Math.max(row.h, c.h);
        });
        var y = 0, W = 0;
        rows.forEach(function (r) { r.w -= gap; W = Math.max(W, r.w); });
        rows.forEach(function (r) {
            var off = (W - r.w) / 2;
            r.items.forEach(function (c) {
                var oy = y + (r.h - c.h) / 2;
                c.ids.forEach(function (q) { nodes[q].x = nodes[q].cx + c.x + off; nodes[q].y = nodes[q].cy + oy; });
            });
            y += r.h + gap;
        });
        var H = Math.max(y - gap, 1e-3);
        W = Math.max(W, 1e-3);
        // Seitenverhältnis erhalten: kürzere Achse mittig einpassen
        var sx = 1, sy = 1;
        if (W / H > aspect) sy = (H * aspect) / W; else sx = (W / aspect) / H;
        nodes.forEach(function (nd) {
            nd.nx = 0.5 + (nd.x / W - 0.5) * sx;
            nd.ny = 0.5 + (nd.y / H - 0.5) * sy;
        });
    }

    // Sichtbarer Ausschnitt nach Filter: Kanten der eingeschalteten Arten, Punkte mit mindestens einer davon
    function visible(data, hide) {
        var edges = data.edges.filter(function (e) { return !hide[e.kind]; });
        var has = {};
        edges.forEach(function (e) { has[e.s] = 1; has[e.t] = 1; });
        var nodes = data.nodes.filter(function (nd) { return has[nd.id] || nd.center || nd.me; });
        var ok = {};
        nodes.forEach(function (nd) { ok[nd.id] = 1; });
        return { nodes: nodes, edges: edges.filter(function (e) { return ok[e.s] && ok[e.t]; }) };
    }

    function drawNet(wrap, data) {
        var ego = data.mode === 'ego';
        var W = Math.max(300, Math.round(wrap.clientWidth || 800));
        var small = W < 560;
        var H = ego ? Math.round(Math.min(520, Math.max(320, W * (small ? 0.95 : 0.6))))
            : small ? Math.round(W * 1.15) : Math.round(Math.min(820, Math.max(460, W * 0.6)));
        var pad = small ? 30 : 48;
        var hide = wrap._hide || {};
        var vis = ego ? { nodes: data.nodes, edges: data.edges } : visible(data, hide);
        // Anordnung je Filter und Seitenverhältnis merken (Fenstergröße ändern ordnet nicht jedes Mal neu)
        var key = Object.keys(hide).filter(function (k) { return hide[k]; }).sort().join(',') + '|' + (small ? 's' : 'w');
        wrap._lay = wrap._lay || {};
        if (!wrap._lay[key]) {
            layout(vis.nodes, vis.edges, (W - 2 * pad) / Math.max(1, H - 1.6 * pad));
            var L = {};
            vis.nodes.forEach(function (nd) { L[nd.id] = [nd.nx, nd.ny]; });
            wrap._lay[key] = L;
        }
        var lay = wrap._lay[key];
        var old = wrap.querySelector('svg');
        if (old) old.remove();
        var nBots = vis.nodes.filter(function (x) { return x.kind === 'bot'; }).length;
        var svg = el('svg', { 'class': 'sw-bz-svg', viewBox: '0 0 ' + W + ' ' + H, role: 'group',
            'aria-label': (ego ? 'Beziehungen: ' : 'Beziehungsnetz: ') + nBots + ' Bots. Die Liste darunter enthält dieselben Angaben.' });
        wrap.insertBefore(svg, wrap.firstChild);
        var sum = !ego && document.querySelector('.sw-bz-sum b');
        if (sum) sum.textContent = nBots.toLocaleString('de-DE');
        var vp = el('g', { 'class': 'sw-bz-vp' }, svg);
        var pos = {}, info = {};
        vis.nodes.forEach(function (nd) {
            var l = lay[nd.id] || [0.5, 0.5];
            pos[nd.id] = [pad + l[0] * (W - 2 * pad), pad * 0.6 + l[1] * (H - 1.6 * pad)];
            info[nd.id] = nd;
        });
        var gE = el('g', { 'class': 'sw-bz-edges' }, vp), gN = el('g', {}, vp);
        var nbr = {}, linesOf = {}, relsOf = {};
        vis.nodes.forEach(function (nd) { nbr[nd.id] = {}; nbr[nd.id][nd.id] = 1; linesOf[nd.id] = []; relsOf[nd.id] = []; });
        var lines = [];
        var EW = { freund: ego ? 3 : 2.2, bekannt: ego ? 2.4 : 1.4, rivale: ego ? 2.4 : 1.5, gilde: 1.1 };
        vis.edges.forEach(function (e) {
            if (!pos[e.s] || !pos[e.t]) return;
            nbr[e.s][e.t] = 1; nbr[e.t][e.s] = 1;
            relsOf[e.s].push([e.t, e.kind]); relsOf[e.t].push([e.s, e.kind]);
            var a = pos[e.s], b = pos[e.t];
            var ln = el('line', { x1: a[0].toFixed(1), y1: a[1].toFixed(1), x2: b[0].toFixed(1), y2: b[1].toFixed(1), 'class': 'is-' + e.kind,
                stroke: COL[e.kind] || COL.bekannt, 'stroke-width': EW[e.kind] || 1.4, 'stroke-linecap': 'round', 'vector-effect': 'non-scaling-stroke' }, gE);
            if (e.kind === 'gilde') ln.setAttribute('stroke-dasharray', '2 4');
            else if (e.kind === 'rivale') ln.setAttribute('stroke-dasharray', '6 4');   // nicht nur über die Farbe unterscheidbar
            if (e.title) el('title', {}, ln).textContent = e.title;
            ln._s = e.s; ln._t = e.t;
            lines.push(ln);
            linesOf[e.s].push([ln, 1]); linesOf[e.t].push([ln, 2]);
        });
        var nodesEl = [], byId = {};
        vis.nodes.forEach(function (nd) {
            var p = pos[nd.id];
            var a = el('a', { href: nd.url, 'aria-label': nd.label, 'class': 'sw-bz-node' + (nd.center ? ' is-center' : '') + (nd.me ? ' is-me' : '') + (nd.kind === 'guild' ? ' is-guild' : '') }, gN);
            a.setAttributeNS('http://www.w3.org/1999/xlink', 'xlink:href', nd.url);
            var g = el('g', { transform: 'translate(' + p[0].toFixed(1) + ' ' + p[1].toFixed(1) + ')' }, a);
            el('title', {}, a).textContent = nd.label;
            var r, deg = relsOf[nd.id].filter(function (x) { return x[1] !== 'gilde'; }).length;
            if (nd.kind === 'guild') {
                r = small ? 5.5 : 6.5;
                el('rect', { x: -r, y: -r, width: 2 * r, height: 2 * r, rx: 1.5, fill: '#E2B04A', stroke: '#14110E', 'stroke-width': 1.5, transform: 'rotate(45)' }, g);
            } else {
                // Fläche wächst mit der Zahl der Verbindungen (Radius ~ Wurzel), aber klein bleiben
                r = nd.center ? (small ? 11 : 14) : ego ? (small ? 6 : 7) + Math.min(5, nd.deg || 0)
                    : Math.min(small ? 8 : 9.5, (small ? 3 : 3.5) + 1.5 * Math.sqrt(deg));
                if (nd.center || nd.me) el('circle', { r: r + 4, fill: 'none', stroke: nd.me ? '#7fd0ff' : '#E2B04A', 'stroke-width': nd.me ? 2 : 2, 'class': 'sw-bz-ring' }, g);
                el('circle', { r: r, fill: nd.color || '#ccc', stroke: '#14110E', 'stroke-width': 1.5 }, g);
            }
            var fs = nd.center ? (small ? 13 : 15) : (small ? 10.5 : 12);
            var tx = el('text', { x: 0, y: (r + fs).toFixed(1), 'text-anchor': 'middle', 'font-size': fs, 'font-weight': nd.center ? 700 : 400,
                fill: nd.me ? '#9fdcff' : (nd.kind === 'guild' || nd.center ? '#E2B04A' : '#F1E6CF'), stroke: '#1C1813', 'stroke-width': 3, 'paint-order': 'stroke',
                'font-style': nd.kind === 'guild' ? 'italic' : 'normal' }, g);
            tx.textContent = nd.kind === 'guild' ? '<' + nd.name + '>' : nd.name;
            a._id = nd.id; a._g = g; a._t = tx; a._r = r; a._fs = fs;
            a._prio = (nd.center || nd.me ? 1000 : 0) + (nd.kind === 'guild' ? 50 : 0) + deg * 10 + (nd.name ? -nd.name.length * 0.01 : 0);
            nodesEl.push(a); byId[nd.id] = a;
            function hi(on) {
                if (wrap._sel && !on) return paintSel();
                nodesEl.forEach(function (o) { o.classList.toggle('sw-bz-dim', on && !nbr[nd.id][o._id]); o.classList.toggle('is-nb', on && !!nbr[nd.id][o._id]); });
                lines.forEach(function (l) { l.classList.toggle('sw-bz-dim', on && l._s !== nd.id && l._t !== nd.id); });
            }
            a.addEventListener('mouseenter', function () { hi(true); });
            a.addEventListener('mouseleave', function () { hi(false); });
            a.addEventListener('focus', function () { hi(true); });
            a.addEventListener('blur', function () { hi(false); });
        });

        // ---------------- Namen ohne Überlappung (gierig nach Wichtigkeit, in Bildschirmgröße; beim Zoomen neu)
        var view = { k: 1, x: 0, y: 0 };
        function placeLabels() {
            var k = view.k, boxes = [];
            // Punkte selbst sind Hindernisse
            nodesEl.forEach(function (o) { var p = pos[o._id], rr = o._r * k; boxes.push([p[0] * k - rr, p[1] * k - rr, p[0] * k + rr, p[1] * k + rr]); });
            var order = nodesEl.slice().sort(function (x, y) { return y._prio - x._prio; });
            order.forEach(function (o) {
                var p = pos[o._id], fs = o._fs, w = (o._t.textContent.length * fs * 0.56) + 4, h = fs + 2, rr = o._r * k;
                var cx = p[0] * k, cy = p[1] * k;
                // unten, oben, rechts, links
                var cand = [[cx - w / 2, cy + rr + 1, 'middle', 0, (o._r + fs / k)], [cx - w / 2, cy - rr - h - 1, 'middle', 0, -(o._r + 4 / k)],
                    [cx + rr + 3, cy - h / 2, 'start', o._r + 3 / k, fs * 0.35 / k], [cx - rr - 3 - w, cy - h / 2, 'end', -(o._r + 3 / k), fs * 0.35 / k]];
                var hit = function (b) {
                    for (var i = 0; i < boxes.length; i++) {
                        var q = boxes[i];
                        if (b[0] < q[2] && b[2] > q[0] && b[1] < q[3] && b[3] > q[1]) {
                            // eigener Punkt zählt nicht
                            if (Math.abs((q[0] + q[2]) / 2 - cx) < 0.01 && Math.abs((q[1] + q[3]) / 2 - cy) < 0.01) continue;
                            return true;
                        }
                    }
                    return false;
                };
                var placed = null;
                for (var c = 0; c < cand.length; c++) {
                    var b = [cand[c][0], cand[c][1], cand[c][0] + w, cand[c][1] + h];
                    if (!hit(b)) { placed = cand[c]; boxes.push(b); break; }
                }
                var always = info[o._id].center || info[o._id].me || ego;
                if (!placed && always) placed = cand[0];
                var t = o._t;
                t.setAttribute('font-size', (fs / k).toFixed(2));
                t.setAttribute('stroke-width', (3 / k).toFixed(2));
                var use = placed || cand[0];
                t.setAttribute('text-anchor', use[2]);
                t.setAttribute('x', use[3].toFixed(2));
                t.setAttribute('y', use[4].toFixed(2));
                t.classList.toggle('sw-bz-opt', !placed);
            });
        }

        // ---------------- Auswahl (nur /beziehungen/): Infokasten statt sofort wegzuspringen
        var panel = wrap.querySelector('.sw-bz-info');
        function paintSel() {
            var id = wrap._sel;
            nodesEl.forEach(function (o) { o.classList.toggle('sw-bz-dim', !!id && !nbr[id][o._id]); o.classList.toggle('is-nb', !!id && !!nbr[id][o._id]); o.classList.toggle('is-sel', o._id === id); });
            lines.forEach(function (l) { l.classList.toggle('sw-bz-dim', !!id && l._s !== id && l._t !== id); });
        }
        function select(id) {
            if (id && !byId[id]) id = null;
            wrap._sel = id;
            paintSel();
            if (!panel || ego) return;
            if (!id) { panel.hidden = true; return; }
            var nd = info[id], groups = {};
            relsOf[id].forEach(function (x) { (groups[x[1]] = groups[x[1]] || []).push(x[0]); });
            var h = '<button type="button" class="sw-bz-info-x" aria-label="Schließen">×</button><p class="sw-bz-info-name"><a href="' + esc(nd.url) + '">'
                + esc(nd.kind === 'guild' ? '<' + nd.name + '>' : nd.name) + '</a></p><p class="sw-bz-info-sub">' + esc(nd.label) + '</p>';
            ['freund', 'bekannt', 'rivale', 'gilde'].forEach(function (k) {
                if (!groups[k]) return;
                var names = groups[k].map(function (o) { return info[o]; }).sort(function (x, y) { return x.name.localeCompare(y.name, 'de'); });
                h += '<p class="sw-bz-info-rel is-' + k + '"><span>' + (nd.kind === 'guild' && k === 'gilde' ? 'Mitglieder' : KIND_PL[k]) + ':</span> '
                    + names.map(function (o) { return '<button type="button" data-id="' + esc(o.id) + '">' + esc(o.kind === 'guild' ? '<' + o.name + '>' : o.name) + '</button>'; }).join(', ') + '</p>';
            });
            h += '<p class="sw-bz-info-go"><a href="' + esc(nd.url) + '">' + (nd.kind === 'guild' ? 'Zur Gilde' : nd.me ? 'Zu deinem Charakter' : 'Steckbrief öffnen') + ' →</a></p>';
            panel.innerHTML = h;
            panel.hidden = false;
        }
        if (panel && !panel._wired) {
            panel._wired = true;
            panel.addEventListener('click', function (e) {
                var b = e.target.closest('button');
                if (!b) return;
                if (b.classList.contains('sw-bz-info-x')) wrap._selectFn(null);
                else if (b.dataset.id) wrap._selectFn(b.dataset.id);
            });
        }
        wrap._selectFn = function (id) { select(id); };

        // ---------------- Zoomen, Verschieben, Punkte ziehen
        var lt = null;
        function apply() {
            vp.setAttribute('transform', 'translate(' + view.x.toFixed(1) + ' ' + view.y.toFixed(1) + ') scale(' + view.k.toFixed(4) + ')');
            clearTimeout(lt);
            lt = setTimeout(placeLabels, 90);
        }
        function svgPt(cx, cy) { // Bildschirm → SVG-Koordinaten (viewBox)
            var m = svg.getScreenCTM();
            if (!m) return [cx, cy];
            var pt = svg.createSVGPoint(); pt.x = cx; pt.y = cy;
            pt = pt.matrixTransform(m.inverse());
            return [pt.x, pt.y];
        }
        function zoomAt(f, sx, sy) {
            var k = Math.max(0.6, Math.min(6, view.k * f));
            f = k / view.k;
            view.x = sx - (sx - view.x) * f; view.y = sy - (sy - view.y) * f; view.k = k;
            apply();
        }
        function moveNode(id, x, y) {
            pos[id] = [x, y];
            byId[id]._g.setAttribute('transform', 'translate(' + x.toFixed(1) + ' ' + y.toFixed(1) + ')');
            linesOf[id].forEach(function (L) {
                L[0].setAttribute(L[1] === 1 ? 'x1' : 'x2', x.toFixed(1));
                L[0].setAttribute(L[1] === 1 ? 'y1' : 'y2', y.toFixed(1));
            });
        }
        var ptrs = {}, drag = null, pinch = null, moved = false;
        svg.addEventListener('pointerdown', function (e) {
            if (e.button !== undefined && e.button > 0) return;
            ptrs[e.pointerId] = svgPt(e.clientX, e.clientY);
            var ids = Object.keys(ptrs);
            if (ids.length === 2) { // zwei Finger: zoomen
                var p1 = ptrs[ids[0]], p2 = ptrs[ids[1]];
                pinch = { d: Math.hypot(p1[0] - p2[0], p1[1] - p2[1]) || 1 };
                drag = null;
                return;
            }
            var a = e.target.closest && e.target.closest('.sw-bz-node');
            var s = ptrs[e.pointerId];
            moved = false;
            drag = a ? { node: a._id, start: s, orig: pos[a._id].slice(), pid: e.pointerId } : { pan: true, start: s, orig: [view.x, view.y], pid: e.pointerId };
        });
        svg.addEventListener('pointermove', function (e) {
            if (!ptrs[e.pointerId]) return;
            var p = svgPt(e.clientX, e.clientY);
            ptrs[e.pointerId] = p;
            var ids = Object.keys(ptrs);
            if (pinch && ids.length >= 2) {
                var p1 = ptrs[ids[0]], p2 = ptrs[ids[1]];
                var d = Math.hypot(p1[0] - p2[0], p1[1] - p2[1]) || 1;
                zoomAt(d / pinch.d, (p1[0] + p2[0]) / 2, (p1[1] + p2[1]) / 2);
                pinch.d = d; moved = true;
                return;
            }
            if (!drag) return;
            var dx = p[0] - drag.start[0], dy = p[1] - drag.start[1];
            if (!moved && Math.hypot(dx, dy) < 4) return;
            if (!moved) { try { svg.setPointerCapture(drag.pid); } catch (x) { /* egal */ } } // erst beim Ziehen, sonst landet der Klick nicht am Link
            moved = true;
            svg.classList.add('is-dragging');
            if (drag.pan) { view.x = drag.orig[0] + dx; view.y = drag.orig[1] + dy; apply(); }
            else moveNode(drag.node, drag.orig[0] + dx / view.k, drag.orig[1] + dy / view.k);
        });
        function up(e) {
            delete ptrs[e.pointerId];
            if (Object.keys(ptrs).length < 2) pinch = null;
            if (!Object.keys(ptrs).length) {
                if (drag && drag.node && moved) placeLabels();
                drag = null; svg.classList.remove('is-dragging');
            }
        }
        svg.addEventListener('pointerup', up);
        svg.addEventListener('pointercancel', up);
        svg.addEventListener('click', function (e) {
            // Nach dem Ziehen keinen Steckbrief öffnen
            if (moved) { e.preventDefault(); e.stopPropagation(); moved = false; return; }
            if (ego || !panel) return;
            var a = e.target.closest && e.target.closest('.sw-bz-node');
            if (!a) { select(null); return; }
            // erstes Tippen wählt aus, zweites (oder Strg/⌘-Klick) öffnet
            if (wrap._sel !== a._id && !(e.ctrlKey || e.metaKey || e.shiftKey)) { e.preventDefault(); select(a._id); }
        }, true);
        svg.addEventListener('keydown', function (e) { if (e.key === 'Escape' && wrap._sel) select(null); });
        // Mausrad: nur mit Strg/⌘ (Trackpad-Geste setzt das von selbst), sonst scrollt die Seite normal weiter
        var hint = wrap.querySelector('.sw-bz-zoomhint'), ht = null;
        svg.addEventListener('wheel', function (e) {
            if (!(e.ctrlKey || e.metaKey)) {
                if (hint) { hint.classList.add('is-on'); clearTimeout(ht); ht = setTimeout(function () { hint.classList.remove('is-on'); }, 1400); }
                return;
            }
            e.preventDefault();
            var p = svgPt(e.clientX, e.clientY);
            zoomAt(Math.exp(-e.deltaY * 0.0022), p[0], p[1]);
        }, { passive: false });
        // Knöpfe
        var ctr = wrap.querySelector('.sw-bz-ctrl');
        if (!ctr) {
            ctr = document.createElement('div');
            ctr.className = 'sw-bz-ctrl';
            ctr.innerHTML = '<button type="button" data-z="in" aria-label="Hineinzoomen">+</button>'
                + '<button type="button" data-z="out" aria-label="Herauszoomen">−</button>'
                + '<button type="button" data-z="reset" aria-label="Ansicht und Punkte zurücksetzen" title="Zurücksetzen">⟲</button>';
            wrap.appendChild(ctr);
        }
        ctr.onclick = function (e) {
            var b = e.target.closest('button');
            if (!b) return;
            if (b.dataset.z === 'in') zoomAt(1.35, W / 2, H / 2);
            else if (b.dataset.z === 'out') zoomAt(1 / 1.35, W / 2, H / 2);
            else { wrap._sel = null; drawNet(wrap, data); }
        };
        view.k = 1; view.x = 0; view.y = 0;
        vp.setAttribute('transform', 'translate(0 0) scale(1)');
        placeLabels();
        if (wrap._sel && byId[wrap._sel]) select(wrap._sel); else select(null);
        // Von außen (Gesamtübersicht): einen Punkt auswählen und heranholen
        wrap._focus = function (id) {
            if (!byId[id] && !ego && data.nodes.some(function (x) { return x.id === id; })) {   // ausgeblendet: alles wieder einschalten
                wrap._hide = {};
                document.querySelectorAll('.sw-bz-chips button[data-k]').forEach(function (b) { b.setAttribute('aria-pressed', 'true'); });
                drawNet(wrap, data);
                return wrap._focus(id);
            }
            if (!byId[id]) return false;
            select(id);
            view.k = 2;
            view.x = W / 2 - pos[id][0] * view.k;
            view.y = H / 2 - pos[id][1] * view.k;
            apply();
            return true;
        };
    }

    // ---------------- Gesamtübersicht aller Charaktere (Beziehungsseite)
    // Zeile: [guid, name, bot, stufe, volk, klasse, gilde, online, gebiet, logout, bekannte]
    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    }
    function initRoster(root) {
        var src = document.getElementById(root.dataset.src);
        if (!src) return;
        var d;
        try { d = JSON.parse(src.textContent); } catch (e) { return; }
        if (!d || !d.rows) return;
        var net = {}, ally = {};
        (d.net || []).forEach(function (g) { net[g] = 1; });
        (d.ally || []).forEach(function (r) { ally[r] = 1; });
        var f = root.querySelector('.sw-bz-filter');
        var tbody = root.querySelector('tbody'), cnt = root.querySelector('.sw-bz-count'), more = root.querySelector('.sw-bz-more');
        var PAGE = 50, shown = PAGE, list = [], sort = { k: 'status', dir: 1 };
        var now = Date.now() / 1000;
        var clsName = function (r) { return (d.cls[r[5]] || [''])[0]; };
        var raceName = function (r) { return d.race[r[4]] || ''; };
        var coll = window.Intl && Intl.Collator ? new Intl.Collator('de', { sensitivity: 'base' }) : null;
        function sc(a, b) { return coll ? coll.compare(a, b) : (a < b ? -1 : a > b ? 1 : 0); }
        var KEY = {
            name: function (a, b) { return sc(a[1], b[1]); },
            art: function (a, b) { return b[2] - a[2]; },
            level: function (a, b) { return b[3] - a[3]; },
            race: function (a, b) { return sc(raceName(a), raceName(b)); },
            'class': function (a, b) { return sc(clsName(a), clsName(b)); },
            guild: function (a, b) { return (!a[6]) - (!b[6]) || sc(a[6], b[6]); },
            status: function (a, b) { return b[7] - a[7] || b[9] - a[9]; },
            rels: function (a, b) { return b[10] - a[10]; }
        };
        function url(r) {
            return r[2] && d.sb ? d.sb + '?bot=' + encodeURIComponent(r[1]) : d.ch + encodeURIComponent(r[1]) + '/';
        }
        function status(r) {
            if (r[7]) return '<span class="sw-online">● ' + esc(r[8] || 'online') + '</span>';
            if (!r[9]) return '<span class="sw-muted">–</span>';
            var days = Math.floor((now - r[9]) / 86400);
            var t = days < 1 ? 'heute' : days < 2 ? 'gestern' : days < 30 ? 'vor ' + days + ' Tagen'
                : new Date(r[9] * 1000).toLocaleDateString('de-DE', { day: 'numeric', month: 'short', year: 'numeric' });
            return '<span class="sw-muted">' + t + '</span>';
        }
        function row(r) {
            var c = d.cls[r[5]] || ['', '#ccc'];
            return '<tr><td><a href="' + esc(url(r)) + '" style="color:' + esc(c[1]) + '">' + esc(r[1]) + '</a>'
                + (net[r[0]] ? ' <button type="button" class="sw-bz-show" data-g="' + r[0] + '" title="Im Netz zeigen" aria-label="' + esc(r[1]) + ' im Netz zeigen">◎</button>' : '')
                + '</td>' + (d.players ? '<td class="is-opt">' + (r[2] ? 'Bot' : '<strong>Spieler</strong>') + '</td>' : '')
                + '<td>' + r[3] + '</td><td class="is-opt">' + esc(raceName(r)) + '</td><td>' + esc(c[0]) + '</td>'
                + '<td class="is-opt">' + (r[6] ? '<a href="' + esc(d.gi + encodeURIComponent(r[6]) + '/') + '">&lt;' + esc(r[6]) + '&gt;</a>' : '') + '</td>'
                + '<td>' + status(r) + '</td><td class="is-opt">' + (r[10] > 0 ? r[10] : '') + '</td></tr>';
        }
        function render() {
            tbody.innerHTML = list.slice(0, shown).map(row).join('') || '<tr><td colspan="8" class="sw-muted">Niemand passt zu deiner Suche.</td></tr>';
            var rest = list.length - shown;
            more.hidden = rest <= 0;
            if (rest > 0) more.textContent = 'Weitere ' + Math.min(PAGE, rest) + ' zeigen (noch ' + rest + ')';
            cnt.textContent = list.length === d.rows.length ? list.length + ' Charaktere' : list.length + ' von ' + d.rows.length + ' Charakteren';
            root.querySelectorAll('th[data-k]').forEach(function (th) {
                th.setAttribute('aria-sort', th.dataset.k === sort.k ? (sort.dir > 0 ? 'ascending' : 'descending') : 'none');
            });
        }
        function apply() {
            var q = (f.q.value || '').trim().toLowerCase();
            var art = f.art ? f.art.value : '', fr = f.fraktion.value, kl = +f.klasse.value, on = f.online.checked, nz = f.netz.checked;
            list = d.rows.filter(function (r) {
                if (q && r[1].toLowerCase().indexOf(q) < 0 && r[6].toLowerCase().indexOf(q) < 0) return false;
                if (art !== '' && String(r[2]) !== art) return false;
                if (fr && (fr === 'a') !== !!ally[r[4]]) return false;
                if (kl && r[5] !== kl) return false;
                if (on && !r[7]) return false;
                if (nz && !net[r[0]]) return false;
                return true;
            });
            var k = KEY[sort.k];
            list.sort(function (a, b) { return sort.dir * k(a, b) || KEY.level(a, b) || KEY.name(a, b); });
            shown = PAGE;
            render();
        }
        var qt = null;
        f.addEventListener('input', function (e) {
            clearTimeout(qt);
            qt = setTimeout(apply, e.target.name === 'q' ? 150 : 0);
        });
        f.addEventListener('change', apply);
        root.querySelector('thead').addEventListener('click', function (e) {
            var th = e.target.closest('th[data-k]');
            if (!th) return;
            sort = { k: th.dataset.k, dir: sort.k === th.dataset.k ? -sort.dir : 1 };
            apply();
        });
        more.addEventListener('click', function () { shown += PAGE; render(); });
        tbody.addEventListener('click', function (e) {
            var b = e.target.closest('.sw-bz-show');
            if (!b) return;
            var wrap = document.querySelector('.sw-bz-wrap[data-src="sw-bz-data"]');
            if (!wrap || !wrap._focus || !wrap._focus('b' + b.dataset.g)) return;
            wrap.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' });
        });
        apply();
    }

    function initNet(wrap) {
        var src = document.getElementById(wrap.dataset.src || 'sw-bz-data');
        if (!src) return;
        var data;
        try { data = JSON.parse(src.textContent); } catch (e) { return; }
        if (!data || !data.nodes || !data.nodes.length) return;
        if (!wrap.querySelector('.sw-bz-zoomhint')) {
            var h = document.createElement('p');
            h.className = 'sw-bz-zoomhint';
            h.textContent = 'Zum Zoomen Strg (Mac: ⌘) gedrückt halten und scrollen – oder die Knöpfe nutzen.';
            wrap.appendChild(h);
        }
        if (data.mode !== 'ego') {
            wrap._hide = {};
            var chips = document.querySelector('.sw-bz-chips[data-for="' + (wrap.dataset.src || 'sw-bz-data') + '"]');
            if (chips) {
                chips.querySelectorAll('button[data-k]').forEach(function (b) { if (b.getAttribute('aria-pressed') === 'false') wrap._hide[b.dataset.k] = true; });
                chips.addEventListener('click', function (e) {
                    var b = e.target.closest('button[data-k]');
                    if (!b) return;
                    var on = b.getAttribute('aria-pressed') !== 'true';
                    b.setAttribute('aria-pressed', on ? 'true' : 'false');
                    wrap._hide[b.dataset.k] = !on;
                    drawNet(wrap, data);
                });
            }
            if (!wrap.querySelector('.sw-bz-info')) {
                var inf = document.createElement('div');
                inf.className = 'sw-bz-info';
                inf.hidden = true;
                inf.setAttribute('aria-live', 'polite');
                wrap.appendChild(inf);
            }
        }
        drawNet(wrap, data);
        var lastW = wrap.clientWidth, rt = null;
        window.addEventListener('resize', function () {
            clearTimeout(rt);
            rt = setTimeout(function () {
                if (Math.abs(wrap.clientWidth - lastW) < 40) return;
                lastW = wrap.clientWidth;
                drawNet(wrap, data);
            }, 200);
        });
    }

    function boot() {
        document.querySelectorAll('.sw-bel[data-rest]').forEach(initBelauscht);
        document.querySelectorAll('.sw-bz-wrap').forEach(initNet);
        document.querySelectorAll('.sw-bz-all[data-src]').forEach(initRoster);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
