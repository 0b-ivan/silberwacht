// Seite „Echtheitswächter“ (SW-648, Epic SW-647): woran echte Spieler die Bots erkennen würden – Kennzahlen je Beta/Rest,
// Menschen als Vergleich. Backend routes/echtheitswaechter.js, Wächter werkzeuge/echtheitswaechter.py (nächtlich 01:41),
// Beschreibung docs/echtheitswaechter.md. Aufbau wie WirtschaftswaechterPage.jsx.
import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

const zeit = (ts) => (ts ? new Date(ts * 1000).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '–');
const STATUS = {
  alarm: { text: 'Verräter', badge: 'badge-red', rang: 0 },
  warn: { text: 'auffällig', badge: 'badge-warn', rang: 1 },
  ok: { text: 'menschlich', badge: 'badge-green', rang: 2 },
  zuwenig: { text: 'zu wenig Daten', badge: 'badge-dim', rang: 3 },
};
const MODUS = {
  aus: 'Der Wächter läuft nicht.',
  messen: 'Er misst jede Nacht und zeigt die Verräter, ändert aber nichts.',
  stellen: 'Ab Stufe N1: er verstellt Stellschrauben, zuerst nur für den Beta-Anteil. Heute noch ohne Wirkung (wie messen).',
};
// Bereich, Name, Einheit – Reihenfolge der Abschnitte auf der Seite
const KENNZAHLEN = {
  chat_takt: ['Chat', 'Antworttempo', 's/Zeichen'], antwortquote: ['Chat', 'Antwortquote auf Flüstern', '%'],
  mehrfachantwort: ['Chat', 'Mehrere Bots antworten zugleich', '%'], antwortlaenge: ['Chat', 'Antwort ÷ Frage (Länge)', '×'],
  zeichen_median: ['Chat', 'Zeichen je Nachricht', 'Median'], sternchen: ['Chat', 'Rollenspiel-Sternchen *…*', '%'],
  ki_zeichen: ['Chat', 'KI-Satzzeichen (–, „“, ;)', '%'], kleinschrift: ['Chat', 'Beginnt klein', '%'],
  schulsatz: ['Chat', 'Makellose Sätze (statt Tippfehler)', '%'], vierwort: ['Chat', 'Gleiche 4-Wort-Folgen über Konten', '%'],
  rl_frage: ['Chat', 'RL-Fragen im Rollenspiel abgebügelt', '%'], stilbruch: ['Spielerkarte', 'Schreibstil gegen die Karte', '% Bots'],
  wiedererkennung: ['Spielerkarte', 'Kennt Menschen wieder (Notizen)', '%'],
  sitzung_median: ['Sitzungen', 'Sitzungslänge', 'Min.'], gleichtakt: ['Sitzungen', 'Login im Pulk', '%'],
  dauerlaeufer: ['Sitzungen', 'Über 10 Std. am Tag online', '%'], nachtanteil: ['Sitzungen', 'Nachts online (3–6 ÷ 19–22 Uhr)', '×'],
  wochenende: ['Sitzungen', 'Wochenende ÷ Werktag', '×'],
  festhaengen: ['Bewegung', 'Festhängen', 'je 100 Bot-Std.'], schweben: ['Bewegung', 'Schweben/Fallen ab 5 m', 'je 100 Bot-Std.'],
  laufleistung: ['Bewegung', 'Laufleistung gestern', 'km'],
  wille_begruendet: ['Wille', 'Online mit begründeter Absicht', '%'], wille_schritte: ['Wille', 'Wille-Schritte geschafft', '%'],
  fehler: ['Betrieb', 'Fehler im Wächter', ''],
};
const BEREICHE = ['Chat', 'Spielerkarte', 'Sitzungen', 'Bewegung', 'Wille', 'Betrieb'];
const GRUPPEN = ['Beta', 'Rest', 'Alle', 'Menschen'];
const zahl = (w) => Number(w).toLocaleString('de-DE', { maximumFractionDigits: 2 });
const grenze = (k) => (k.unten == null && k.oben == null ? '' : `${k.unten ?? '…'} bis ${k.oben ?? '…'}`);

function Zelle({ k }) {
  if (!k) return <td className="td-muted">–</td>;
  const s = STATUS[k.status] || {};
  return (
    <td title={k.info} style={{ whiteSpace: 'nowrap' }}>
      <span className={`badge ${s.badge || ''}`} style={{ marginRight: 6 }}>{s.text || k.status}</span>
      <span className="mono">{zahl(k.wert)}</span>
      <span className="td-muted" style={{ fontSize: 11 }}> n={k.n}</span>
    </td>
  );
}

function Linie({ punkte }) {
  // Verlauf der letzten Läufe (Beta gold, Rest blau)
  if (punkte.length < 2) return null;
  const W = 120, H = 26;
  const ws = punkte.map((p) => Number(p.wert)); const lo = Math.min(...ws), hi = Math.max(...ws);
  const t0 = punkte[0].zeit, t1 = punkte[punkte.length - 1].zeit;
  const x = (t) => (t1 > t0 ? ((t - t0) / (t1 - t0)) * (W - 4) + 2 : W / 2);
  const y = (v) => (hi > lo ? H - 3 - ((v - lo) / (hi - lo)) * (H - 6) : H / 2);
  const farbe = { Beta: '#c9a227', Rest: '#5b9bd5', Alle: '#9a9a9a' };
  return (
    <svg width={W} height={H}>
      {['Beta', 'Rest', 'Alle'].map((g) => {
        const ps = punkte.filter((p) => p.gruppe === g);
        return ps.length > 1 ? <polyline key={g} fill="none" stroke={farbe[g]} strokeWidth={1.5}
          points={ps.map((p) => `${x(p.zeit)},${y(Number(p.wert))}`).join(' ')} /> : null;
      })}
    </svg>
  );
}

export default function EchtheitswaechterPage() {
  const [d, setD] = useState(null);
  const [busy, setBusy] = useState(false);
  const [offen, setOffen] = useState(null);
  const load = useCallback(async () => {
    try { setD(await api.getEchtheitswaechter()); } catch (e) { setD({ fehler: e.message }); }
  }, []);
  useEffect(() => { load(); const t = setInterval(load, 5 * 60000); return () => clearInterval(t); }, [load]);

  const modus = async (m) => {
    if (m === d.modus) return;
    setBusy(true);
    try { await api.setEchtheitswaechter({ modus: m }); toast(`Modus „${m}“ – gilt ab dem nächsten Lauf`); await load(); }
    catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };

  if (!d) return <div className="page"><p className="loading-text">Lädt …</p></div>;
  if (d.fehler) return <div className="page"><div className="alert alert-error">{d.fehler}</div></div>;
  const alt = d.letzterLauf && Date.now() / 1000 - d.letzterLauf > 26 * 3600;
  // je Kennzahl eine Zeile, je Gruppe eine Spalte
  const zeilen = {};
  for (const k of d.kennzahlen) (zeilen[k.name] ||= {})[k.gruppe] = k;
  const schlimmste = (z) => Math.min(...Object.values(z).filter((k) => k.gruppe !== 'Menschen').map((k) => STATUS[k.status]?.rang ?? 3));
  const verraeter = d.kennzahlen.filter((k) => k.status === 'alarm' && k.gruppe !== 'Menschen');

  return (
    <div className="page">
      <div className="page-header">
        <h1 className="page-title">Echtheitswächter</h1>
        <p className="page-sub">
          Misst jede Nacht, woran echte Spieler unsere Bots erkennen würden – Chat, Sitzungen, Bewegung, Wille. Beta = der feste
          Bot-Anteil der Schalter (GUID % 100 &lt; 10), Menschen = echte Konten als Vergleich. Letzter Lauf: <b>{zeit(d.letzterLauf)}</b>
          {alt ? <span className="badge badge-red" style={{ marginLeft: 6 }}>überfällig</span> : null}
        </p>
      </div>

      {!d.eingerichtet && <div className="alert alert-warn" style={{ marginBottom: 16 }}>Der Wächter ist noch nicht gelaufen (Tabellen fehlen).</div>}

      <div style={{ marginBottom: 20 }}>
        <b>Modus:</b>{' '}
        {['aus', 'messen', 'stellen'].map((m) => (
          <button key={m} className={`btn btn-xs ${d.modus === m ? 'btn-primary' : 'btn-ghost'}`} disabled={busy || m === 'stellen'}
            title={MODUS[m]} onClick={() => modus(m)} style={{ marginRight: 4 }}>{m}</button>
        ))}
        <span className="td-muted" style={{ marginLeft: 8, fontSize: 13 }}>{MODUS[d.modus]}</span>
      </div>

      {verraeter.length ? (
        <div className="alert alert-warn" style={{ marginBottom: 20 }}>
          <b>{verraeter.length} Verräter:</b>{' '}
          {[...new Set(verraeter.map((k) => KENNZAHLEN[k.name]?.[1] || k.name))].join(' · ')}
        </div>
      ) : null}

      {BEREICHE.map((b) => {
        const namen = Object.keys(zeilen).filter((n) => (KENNZAHLEN[n]?.[0] || 'Betrieb') === b)
          .sort((x, y) => schlimmste(zeilen[x]) - schlimmste(zeilen[y]));
        if (!namen.length) return null;
        return (
          <div key={b} style={{ marginBottom: 22 }}>
            <h3 style={{ margin: '0 0 8px' }}>{b}</h3>
            <table className="data-table">
              <thead><tr><th>Kennzahl</th>{GRUPPEN.map((g) => <th key={g}>{g}</th>)}<th>Leitplanke</th><th>30 Tage</th></tr></thead>
              <tbody>
                {namen.map((n) => {
                  const z = zeilen[n]; const irgend = z.Beta || z.Rest || z.Alle || z.Menschen;
                  return (
                    <React.Fragment key={n}>
                      <tr style={{ cursor: 'pointer' }} onClick={() => setOffen(offen === n ? null : n)}>
                        <td>{KENNZAHLEN[n]?.[1] || n}<div className="td-muted mono" style={{ fontSize: 11 }}>{n} · {KENNZAHLEN[n]?.[2]}</div></td>
                        {GRUPPEN.map((g) => <Zelle key={g} k={z[g]} />)}
                        <td className="td-muted mono">{grenze(irgend)}</td>
                        <td><Linie punkte={(d.verlauf || []).filter((p) => p.name === n)} /></td>
                      </tr>
                      {offen === n ? (
                        <tr><td colSpan={7} className="td-muted" style={{ fontSize: 12 }}>
                          {GRUPPEN.filter((g) => z[g]).map((g) => <div key={g}><b>{g}:</b> {z[g].info}</div>)}
                        </td></tr>
                      ) : null}
                    </React.Fragment>
                  );
                })}
              </tbody>
            </table>
          </div>
        );
      })}

      <h3 style={{ margin: '26px 0 8px' }}>Eingriffe</h3>
      {d.eingriffe.length ? (
        <table className="data-table">
          <thead><tr><th>Zeit</th><th>Stellschraube</th><th>Wechsel</th><th>Gruppe</th><th>Grund</th></tr></thead>
          <tbody>
            {d.eingriffe.map((g, i) => (
              <tr key={i} style={{ opacity: g.modus === 'messen' ? 0.6 : 1 }}>
                <td>{zeit(g.zeit)}</td><td className="mono">{g.schluessel}</td><td className="mono">{g.alt} → {g.neu}</td>
                <td>{g.gruppe}</td><td className="td-muted" style={{ fontSize: 12 }}>{g.grund}</td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : <p className="td-muted">Noch keine Eingriffe – in Stufe N0 misst der Wächter nur.</p>}
    </div>
  );
}
