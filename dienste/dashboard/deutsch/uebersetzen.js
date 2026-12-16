// Silberwacht: übernommene Kitzunu/Dashboard-Seiten auf Deutsch (SW-215). Läuft im Docker-Build nach serverplan/apply.js.
// Ersetzt per Wörterbuch (de.json) nur sichtbare Texte, nie Code:
//   - JSX-Text zwischen Tags:            >Cancel<                → >Abbrechen<
//   - Attribute:                         placeholder="Search…"   (placeholder, title, aria-label, label, alt)
//   - Objekt-Beschriftungen:             label: 'Name'           (label, title, placeholder, header, desc, description, hint, text, tooltip, confirmText, emptyText)
//   - Meldungen:                         toast.success('Saved')  (toast*, confirm, alert, setError, setMsg, setMessage)
//   - Bedingungen:                       {busy ? 'Saving…' : 'Save changes'} – nur Texte mit Leerzeichen, „…“ oder Satzzeichen
//                                        am Ende (einzelne Wörter wie 'Online' können Codewerte sein und bleiben)
// Nur exakte Treffer (ohne Rand-Leerzeichen) werden ersetzt; was fehlt, bleibt Englisch. Silberwacht-Seiten sind schon deutsch.
// Aufruf: node uebersetzen.js <frontend/src> [--pruefen]   (--pruefen: nichts schreiben, nur zählen)
const fs = require('fs');
const path = require('path');
const root = process.argv[2];
const nurPruefen = process.argv.includes('--pruefen');
const de = JSON.parse(fs.readFileSync(path.join(__dirname, 'de.json'), 'utf8'));

const JSX = />([^<>{}]*[A-Za-z][^<>{}]*)</g;
const ATTR = /\b(placeholder|title|aria-label|label|alt)="([^"]*)"/g;
const OBJ = /\b(label|title|placeholder|header|desc|description|hint|text|tooltip|confirmText|emptyText)(\s*:\s*)(['"])((?:(?!\3)[^\\\n]|\\.)*)\3/g;
const TERN = /([?:]\s*)(['"`])((?:(?!\2)[^\\\n$])*)\2/g;
const satzartig = (t) => /\s|…|[.!?:]$/.test(t.trim());
const CALL = /\b(toast(?:\.\w+)?|confirm|alert|setError|setMsg|setMessage)(\(\s*)(['"])((?:(?!\3)[^\\\n]|\\.)*)\3/g;

const benutzt = new Set();
let gesamt = 0;
const tausche = (t) => {
  const kern = t.trim();
  if (!kern || !Object.prototype.hasOwnProperty.call(de, kern)) return null;
  benutzt.add(kern); gesamt++;
  return t.replace(kern, () => de[kern]);
};
const quote = (s, q) => s.replace(/\\/g, '\\\\').replace(new RegExp(q, 'g'), '\\' + q);

function datei(p) {
  let s = fs.readFileSync(p, 'utf8');
  const vorher = s;
  s = s.replace(JSX, (m, t) => { const n = tausche(t); return n === null ? m : '>' + n + '<'; });
  s = s.replace(ATTR, (m, a, v) => { const n = tausche(v); return n === null ? m : `${a}="${n.replace(/"/g, '&quot;')}"`; });
  s = s.replace(OBJ, (m, k, sep, q, v) => { const n = tausche(v); return n === null ? m : k + sep + q + quote(n, q) + q; });
  s = s.replace(TERN, (m, sep, q, v) => { if (!satzartig(v)) return m; const n = tausche(v); return n === null ? m : sep + q + quote(n, q) + q; });
  s = s.replace(CALL, (m, f, sep, q, v) => { const n = tausche(v); return n === null ? m : f + sep + q + quote(n, q) + q; });
  if (s !== vorher && !nurPruefen) fs.writeFileSync(p, s);
}
(function lauf(d) {
  for (const e of fs.readdirSync(d, { withFileTypes: true })) {
    const p = path.join(d, e.name);
    if (e.isDirectory()) lauf(p);
    else if (/\.(jsx|js)$/.test(e.name)) datei(p);
  }
})(root);
const ungenutzt = Object.keys(de).filter((k) => !benutzt.has(k));
console.log(`[deutsch] ${gesamt} Stellen übersetzt, ${benutzt.size} von ${Object.keys(de).length} Wörterbucheinträgen benutzt`);
if (ungenutzt.length) console.log(`[deutsch] ungenutzt (Upstream geändert?): ${ungenutzt.slice(0, 20).join(' | ')}${ungenutzt.length > 20 ? ' …' : ''}`);
// Vorsicht statt Abbruch: ein geänderter Upstream lässt Texte englisch, bricht aber den Bau nicht
if (benutzt.size < Object.keys(de).length * 0.5) { console.error('[deutsch] weniger als die Hälfte gefunden – Upstream stark geändert?'); process.exit(1); }
