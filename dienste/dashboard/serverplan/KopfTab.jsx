// SW-636 „Blick in den Kopf“: Reiter auf der Charakterseite. Oben „Jetzt“ (Absicht, Stimmung, Ziele, Glut, Termine),
// darunter die Zeitleiste aus Erlebnissen, Lebensglut, KI-Chat, Erinnerungen, Tagebuch, Plan und Weltlog. Nur lesend.
import React, { useState, useEffect, useCallback, useRef } from 'react';
import { api } from '../api.js';

const QUELLEN = {
  log:         { name: 'Weltlog',     farbe: 'var(--text-dim)' },
  erlebnis:    { name: 'Erlebnis',    farbe: 'var(--gold)' },
  glut:        { name: 'Lebensglut',  farbe: 'var(--warn)' },
  chat:        { name: 'KI-Chat',     farbe: 'var(--blue)' },
  erinnerung:  { name: 'Erinnerung',  farbe: '#b48ee0' },
  gedaechtnis: { name: 'Gedächtnis',  farbe: '#b48ee0' },
  tagebuch:    { name: 'Tagebuch',    farbe: '#8ec7a8' },
  plan:        { name: 'Tagesplan',   farbe: 'var(--green)' },
  termin:      { name: 'Termin',      farbe: 'var(--green)' },
};

function zeit(t, jetzt) {
  if (!t) return '—';
  const d = new Date(t * 1000);
  const heute = new Date(jetzt * 1000).toDateString() === d.toDateString();
  const uhr = d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  return heute ? uhr : `${d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' })} ${uhr}`;
}
function vor(t, jetzt) {
  if (!t) return '';
  const s = Math.max(0, jetzt - t);
  if (s < 90) return `vor ${s} s`;
  if (s < 5400) return `vor ${Math.round(s / 60)} min`;
  if (s < 172800) return `vor ${Math.round(s / 3600)} h`;
  return `vor ${Math.round(s / 86400)} Tagen`;
}
const LAGEN = ['wohlhabend', 'Auskommen', 'knapp', 'pleite', 'verschuldet', 'Landstreicher', 'Gesindel'];
const SUCHT = ['', 'gefährdet', 'Trinker', 'Penner', 'verschollen', 'im Entzug'];
const WERTE = ['Ehre', 'Freiheit', 'Gilde und Gemeinschaft', 'Wissen', 'Reichtum', 'Glaube'];
const gold = (k) => (k == null ? '—' : `${(k / 10000).toFixed(k >= 100000 ? 0 : 2).replace('.', ',')} g`);
const zahl = (v, n = 1) => (v == null ? '—' : Number(v).toFixed(n).replace('.', ','));

function Balken({ wert, min = -10, max = 10 }) {
  const v = Math.max(min, Math.min(max, Number(wert) || 0));
  const null_ = ((0 - min) / (max - min)) * 100;
  const pos = ((v - min) / (max - min)) * 100;
  const links = Math.min(null_, pos); const breite = Math.abs(pos - null_);
  return (
    <span style={{ position: 'relative', display: 'inline-block', width: 90, height: 6, background: 'var(--border)', borderRadius: 3, verticalAlign: 'middle', marginRight: 8 }}>
      <span style={{ position: 'absolute', left: `${links}%`, width: `${breite}%`, top: 0, bottom: 0, borderRadius: 3, background: v >= 0 ? 'var(--green)' : 'var(--red)' }} />
    </span>
  );
}

function Karte({ titel, children, breit }) {
  return (
    <div className="char-stat" style={{ gridColumn: breit ? '1 / -1' : undefined, display: 'block' }}>
      <span className="char-stat-label" style={{ display: 'block', marginBottom: 6 }}>{titel}</span>
      <div style={{ fontSize: 13, lineHeight: 1.55 }}>{children}</div>
    </div>
  );
}
const Leer = ({ children }) => <span className="td-muted">{children}</span>;

export default function KopfTab({ guid }) {
  const [daten, setDaten] = useState(null);
  const [fehler, setFehler] = useState('');
  const [laden, setLaden] = useState(false);
  const [auto, setAuto] = useState(true);
  const [tief, setTief] = useState(false);
  const [suche, setSuche] = useState('');
  const [aus, setAus] = useState(() => new Set());
  const lauf = useRef(0);

  const holen = useCallback(async () => {
    const nr = ++lauf.current;
    setLaden(true);
    try {
      const d = await api.getKopf(guid, tief);
      if (nr === lauf.current) { setDaten(d); setFehler(''); }
    } catch (e) {
      if (nr === lauf.current) setFehler(e.message);
    } finally {
      if (nr === lauf.current) setLaden(false);
    }
  }, [guid, tief]);

  useEffect(() => { setDaten(null); holen(); }, [holen]);
  useEffect(() => {
    if (!auto) return undefined;
    const h = setInterval(() => { if (!document.hidden) holen(); }, 10000);
    return () => clearInterval(h);
  }, [auto, holen]);

  if (fehler && !daten) return <div className="empty-state">Kopf konnte nicht geladen werden: {fehler}</div>;
  if (!daten) return <div className="empty-state">Lade Gedanken …</div>;

  const { jetzt, absicht: a, gemuet: g, wesen: w, glut, sucht, navi, kredit } = daten;
  const aktiveZiele = daten.ziele.filter((z) => z.stand === 'aktiv');
  const offeneTermine = daten.termine.filter((t) => !['gehalten', 'versetzt', 'abgesagt', 'erledigt', 'gebrochen'].includes(t.zustand));
  const plan = daten.heute.find((h) => h.von <= jetzt && (!h.bis || h.bis >= jetzt)) || daten.heute[0];
  const zaehl = {};
  for (const e of daten.verlauf) zaehl[e.quelle] = (zaehl[e.quelle] || 0) + 1;
  const s = suche.trim().toLowerCase();
  const zeilen = daten.verlauf.filter((e) => !aus.has(e.quelle) && (!s || `${e.text} ${e.art || ''} ${e.partner || ''}`.toLowerCase().includes(s)));
  const umschalten = (q) => setAus((alt) => { const n = new Set(alt); if (n.has(q)) n.delete(q); else n.add(q); return n; });

  return (
    <div className="char-overview">
      {!daten.bot && (
        <div className="td-muted" style={{ marginBottom: 10, fontSize: 12 }}>Kein Zufallsbot – es steht nur da, was es für diesen Charakter gibt.</div>
      )}

      <div className="char-stat-grid">
        <Karte titel="Absicht – was will er gerade?" breit>
          {a ? (
            <>
              <div style={{ fontSize: 15, color: 'var(--text)', fontWeight: 600 }}>{a.text || a.absicht}</div>
              <div className="td-muted">
                {a.absicht}{a.ziel ? ` · Ziel ${a.ziel}` : ''}{a.schritt ? ` · Schritt ${a.schritt}` : ''}{a.punkte != null ? ` · ${zahl(a.punkte)} Punkte` : ''}
                {a.grund ? <> · Grund <code>{a.grund}</code></> : ''}
              </div>
              <div className="td-muted" style={{ fontSize: 12 }}>seit {zeit(a.seit, jetzt)} ({vor(a.seit, jetzt)}), zuletzt bewertet {vor(a.aktualisiert, jetzt)}</div>
            </>
          ) : <Leer>Keine Absicht gespeichert (Seelenfaden-Wille aus oder Bot noch nicht bewertet).</Leer>}
        </Karte>

        <Karte titel="Gemüt">
          {g ? (
            <>
              {[['Laune', g.laune, -10, 10], ['Zuversicht', g.zuversicht, -10, 10], ['Spaß', g.spass, 0, 100], ['Gesellig', g.gesellig, 0, 100]].map(([n, v, mi, ma]) => (
                <div key={n}><Balken wert={v} min={mi} max={ma} />{n} <span className="td-muted">{zahl(v)}</span></div>
              ))}
              {g.anlass && <div className="td-muted" style={{ marginTop: 4 }}>Anlass: {g.anlass} ({vor(g.anlass_ts, jetzt)})</div>}
            </>
          ) : <Leer>—</Leer>}
        </Karte>

        <Karte titel="Wesen">
          {w ? (
            <>
              {[['Mut', w.mut], ['Gesellig', w.gesellig], ['Fleiß', w.fleiss], ['Gier', w.gier], ['Neugier', w.neugier]].map(([n, v]) => (
                <div key={n}><Balken wert={v} min={-3} max={3} />{n} <span className="td-muted">{zahl(v)}</span></div>
              ))}
              <div className="td-muted" style={{ marginTop: 4 }}>{[`am wichtigsten: ${WERTE[w.wert] || 'Ehre'}`, w.herkunft].filter(Boolean).join(' · ')}</div>
            </>
          ) : <Leer>—</Leer>}
        </Karte>

        <Karte titel={`Ziele (${aktiveZiele.length} aktiv)`} breit>
          {daten.ziele.length ? daten.ziele.slice(0, 8).map((z) => (
            <div key={z.id} style={{ opacity: z.stand === 'aktiv' ? 1 : 0.55 }}>
              <span style={{ color: z.stand === 'aktiv' ? 'var(--gold)' : 'var(--text-dim)' }}>{z.ebene}</span>{' '}
              {z.name || z.katalog}{z.param ? ` (${z.param})` : ''}
              {z.zielwert ? <span className="td-muted"> · {z.ist ?? 0}/{z.zielwert}{z.einheit ? ` ${z.einheit}` : ''}</span> : null}
              {z.fortschritt != null ? <span className="td-muted"> · {Math.round(z.fortschritt)} %</span> : null}
              <span className="td-muted"> · {z.stand}{z.grund ? ` – ${z.grund}` : ''}{z.frist ? ` · Frist ${zeit(z.frist, jetzt)}` : ''}</span>
            </div>
          )) : <Leer>Keine Ziele.</Leer>}
        </Karte>

        <Karte titel="Lebensglut">
          {glut ? (
            <>
              <div><Balken wert={glut.glut} min={0} max={100} />Glut {zahl(glut.glut, 0)} · Lage <strong>{LAGEN[glut.lage] ?? glut.lage}</strong></div>
              <div className="td-muted">Gold {gold(glut.gold)}{glut.schuld ? ` · Schuld ${gold(glut.schuld)}` : ''}{glut.tagwerk ? ` · Tagwerk ${glut.tagwerk}` : ''}</div>
              <div className="td-muted">Gegessen {vor(glut.letzte_mahlzeit, jetzt) || '—'} · geschlafen {vor(glut.letzter_schlaf, jetzt) || '—'}{glut.schlaf_ort ? ` (${glut.schlaf_ort})` : ''}</div>
              {glut.pleite_seit ? <div style={{ color: 'var(--red)' }}>pleite seit {vor(glut.pleite_seit, jetzt)}</div> : null}
              {glut.landstreicher_seit ? <div style={{ color: 'var(--red)' }}>Landstreicher seit {vor(glut.landstreicher_seit, jetzt)}</div> : null}
            </>
          ) : <Leer>—</Leer>}
        </Karte>

        <Karte titel="Unterwegs & Sonstiges">
          {navi ? <div>Navi: {navi.grund || 'Route'} · Abschnitt {navi.abschnitt}/{navi.abschnitte} <span className="td-muted">(Karte {navi.ziel_map}, {vor(navi.upd, jetzt)})</span></div> : <div className="td-muted">Keine Navi-Route.</div>}
          {plan ? <div>Tagesplan: {plan.vorhaben}{plan.grund ? <span className="td-muted"> – {plan.grund}</span> : null}</div> : null}
          {sucht && sucht.stufe ? <div style={{ color: 'var(--warn)' }}>Trunksucht: {SUCHT[sucht.stufe] || sucht.stufe} · {sucht.abende} Abende{sucht.trocken_seit ? ` · trocken seit ${vor(sucht.trocken_seit, jetzt)}` : ''}</div> : null}
          {kredit && kredit.schuld > 0 ? <div>Kredit: {gold(kredit.schuld)} offen</div> : null}
          {offeneTermine.map((t) => (
            <div key={t.id}>Termin: {t.art} {t.spieler_name ? `mit ${t.spieler_name}` : ''} {t.ort ? `· ${t.ort}` : ''} <span className="td-muted">· {t.zustand}{t.termin ? ` · ${zeit(t.termin, jetzt)}` : ''}</span></div>
          ))}
          <div className="td-muted" style={{ marginTop: 4 }}>{daten.char.online ? 'online' : 'offline'} · Karte {daten.char.map}, Zone {daten.char.zone}</div>
        </Karte>
      </div>

      <div className="char-section-title" style={{ display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
        <span>Zeitleiste</span>
        <label style={{ fontSize: 12, fontWeight: 400, display: 'inline-flex', gap: 4, alignItems: 'center' }}>
          <input type="checkbox" checked={auto} onChange={(e) => setAuto(e.target.checked)} /> alle 10 s aktualisieren
        </label>
        <label style={{ fontSize: 12, fontWeight: 400, display: 'inline-flex', gap: 4, alignItems: 'center' }} title="Weltlog: 400 statt 60 MB durchsuchen (ältere gedrehte Dateien)">
          <input type="checkbox" checked={tief} onChange={(e) => setTief(e.target.checked)} /> Weltlog tief
        </label>
        <button className="btn btn-secondary btn-sm" onClick={holen} disabled={laden}>{laden ? 'Lädt …' : 'Neu laden'}</button>
        <input className="input" style={{ flex: '1 1 160px', maxWidth: 260, padding: '4px 8px', fontSize: 12 }} placeholder="Zeitleiste durchsuchen …" value={suche} onChange={(e) => setSuche(e.target.value)} />
      </div>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, marginBottom: 8 }}>
        {Object.entries(QUELLEN).filter(([q]) => zaehl[q]).map(([q, { name, farbe }]) => (
          <button key={q} type="button" onClick={() => umschalten(q)} className="btn btn-sm btn-secondary"
            style={{ opacity: aus.has(q) ? 0.4 : 1, borderColor: farbe, color: farbe }}>
            {name} {zaehl[q]}
          </button>
        ))}
        <span className="td-muted" style={{ fontSize: 11, alignSelf: 'center' }}>
          Weltlog: {daten.log.treffer} Zeilen aus {daten.log.dateien} Datei(en), {daten.log.gelesenMb} MB{daten.log.ab ? `, ab ${zeit(daten.log.ab, jetzt)}` : ''}
        </span>
      </div>

      {zeilen.length === 0 ? <div className="empty-state">Nichts in der Zeitleiste.</div> : (
        <div className="table-wrap" style={{ maxHeight: 560, overflowY: 'auto' }}>
          <table className="data-table">
            <colgroup><col style={{ width: 96 }} /><col style={{ width: 110 }} /><col /></colgroup>
            <tbody>
              {zeilen.slice(0, 600).map((e, i) => {
                const q = QUELLEN[e.quelle] || { name: e.quelle, farbe: 'var(--text-dim)' };
                return (
                  <tr key={i}>
                    <td className="td-muted" style={{ fontFamily: 'var(--font-mono)', fontSize: 11, whiteSpace: 'nowrap' }} title={vor(e.t, jetzt)}>{zeit(e.t, jetzt)}</td>
                    <td style={{ fontSize: 11, whiteSpace: 'nowrap' }}>
                      <span style={{ color: q.farbe }}>{q.name}</span>
                      {e.art ? <div className="td-muted">{e.art}</div> : null}
                    </td>
                    <td style={{ fontSize: 12, wordBreak: 'break-word', color: e.stufe === 'ERROR' ? 'var(--red)' : e.stufe === 'WARN' ? 'var(--warn)' : undefined, fontWeight: e.wichtig ? 600 : undefined }}>
                      {e.quelle === 'chat' && e.partner ? <span className="td-muted">{e.art === 'gehört' ? `${e.partner}: ` : `→ ${e.partner}: `}</span> : null}
                      {e.text}
                      {e.quelle === 'glut' && e.partner ? <span className="td-muted"> · {e.partner}</span> : null}
                      {e.kupfer ? <span className="td-muted"> · {gold(e.kupfer)}</span> : null}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
      <div className="td-muted" style={{ fontSize: 11, marginTop: 8 }}>
        Die Aktionswahl mit Begründung (Denk-Protokoll, SW-637) kommt mit dem nächsten Welt-Neubau dazu.
      </div>
    </div>
  );
}
