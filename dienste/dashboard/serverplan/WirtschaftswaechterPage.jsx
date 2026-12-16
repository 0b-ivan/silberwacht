// Seite „Wirtschaftswächter“ (SW-645): Kennzahlen der Börse mit Leitplanken, Stellschrauben, Eingriffe, Belagerungen.
// Backend routes/wirtschaftswaechter.js, Wächter werkzeuge/wirtschaftswaechter.py (alle 15 Min.), Beschreibung docs/wirtschaftswaechter.md.
import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

const zeit = (ts) => (ts ? new Date(ts * 1000).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '–');
const STATUS = {
  alarm: { text: 'Alarm', badge: 'badge-red' },
  warn: { text: 'Achtung', badge: 'badge-warn' },
  ok: { text: 'ok', badge: 'badge-green' },
  zuwenig: { text: 'zu wenig Daten', badge: 'badge-dim' },
};
const MODUS = {
  aus: 'Der Wächter läuft nicht.',
  messen: 'Er misst und schlägt Eingriffe vor, ändert aber nichts.',
  heilen: 'Er misst und verstellt die Stellschrauben selbst – in festen Grenzen, höchstens alle 6 Std. je Schraube, Rückbau nach 24 Std. in der Norm.',
};
const NAMEN = {
  preisindex: 'Preisindex 24 Std. gegen Vorwoche (%)', bodenanteil: 'Rohstoff-Umsatz am Preisboden (%)', blasen: 'Blasen (Waren)',
  ladenhueter: 'Ladenhüter (% der Waren)', goldmenge: 'Gold der Bots', goldmenge_tag: 'Goldmenge gegen gestern (%)',
  pleite: 'Pleite (% der Bots)', woelfe_gold: 'Gold bei den Wölfen (%)', horten: 'Spekulation: Positionen je Ware',
  handwerkerlager: 'Handwerker: Positionen je Ware', rendite: 'Rendite 3 Tage (%)', ereignis_schwach: 'Belagerungen zu schwach',
  ereignis_stark: 'Belagerungen überzogen', lebenszeichen: 'Abschlüsse letzte Stunde', fehler: 'Fehler im Wächter',
};
const grenze = (k) => (k.unten == null && k.oben == null ? '' : `${k.unten ?? '…'} bis ${k.oben ?? '…'}`);
const zahl = (w) => Number(w).toLocaleString('de-DE', { maximumFractionDigits: 1 });

function Verlauf({ punkte }) {
  // kleine Linie je Gruppe, 7 Tage, Nulllinie = Vorwochenpreis
  const gruppen = ['Gesamt', 'Rohstoffe', 'Kriegsgüter'];
  const farben = { Gesamt: '#c9a227', Rohstoffe: '#5b9bd5', Kriegsgüter: '#d0605e' };
  if (!punkte.length) return <p className="td-muted">Noch kein Verlauf.</p>;
  const t0 = Math.min(...punkte.map((p) => p.zeit)), t1 = Math.max(...punkte.map((p) => p.zeit));
  const W = 640, H = 150, lim = Math.max(40, ...punkte.map((p) => Math.abs(p.wert)));
  const x = (t) => (t1 > t0 ? ((t - t0) / (t1 - t0)) * (W - 20) + 10 : W / 2);
  const y = (v) => H / 2 - (v / lim) * (H / 2 - 10);
  return (
    <div>
      <svg width={W} height={H} style={{ background: 'rgba(255,255,255,0.03)', borderRadius: 6 }}>
        <line x1={0} x2={W} y1={y(0)} y2={y(0)} stroke="#666" strokeDasharray="4 4" />
        {[-20, 30].map((g) => <line key={g} x1={0} x2={W} y1={y(g)} y2={y(g)} stroke="#a33" strokeOpacity={0.4} />)}
        {gruppen.map((g) => {
          const ps = punkte.filter((p) => p.gruppe === g);
          return ps.length > 1 ? <polyline key={g} fill="none" stroke={farben[g]} strokeWidth={2}
            points={ps.map((p) => `${x(p.zeit)},${y(Number(p.wert))}`).join(' ')} /> : null;
        })}
      </svg>
      <div style={{ fontSize: 12 }} className="td-muted">
        {gruppen.map((g) => <span key={g} style={{ marginRight: 14 }}><span style={{ color: farben[g] }}>■</span> {g}</span>)}
        gestrichelt = Preis der Vorwoche, rot = Leitplanken −20 % / +30 %
      </div>
    </div>
  );
}

export default function WirtschaftswaechterPage() {
  const [d, setD] = useState(null);
  const [busy, setBusy] = useState(false);
  const load = useCallback(async () => {
    try { setD(await api.getWirtschaftswaechter()); } catch (e) { setD({ fehler: e.message }); }
  }, []);
  useEffect(() => { load(); const t = setInterval(load, 60000); return () => clearInterval(t); }, [load]);

  const modus = async (m) => {
    if (m === d.modus) return;
    if (m === 'heilen' && !window.confirm('Wächter auf „heilen“ stellen?\n\nEr verstellt dann selbst Börsen-Stellschrauben (in festen Grenzen). Spieler merken das an den Preisen.')) return;
    setBusy(true);
    try { await api.setWirtschaftswaechter({ modus: m }); toast(`Modus „${m}“ – gilt ab dem nächsten Lauf`); await load(); }
    catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };

  if (!d) return <div className="page"><p className="loading-text">Lädt …</p></div>;
  if (d.fehler) return <div className="page"><div className="alert alert-error">{d.fehler}</div></div>;
  const alt = d.letzterLauf && Date.now() / 1000 - d.letzterLauf > 45 * 60;

  return (
    <div className="page">
      <div className="page-header">
        <h1 className="page-title">Wirtschaftswächter</h1>
        <p className="page-sub">
          Misst die Börse alle 15 Minuten gegen Leitplanken und hält sie über Stellschrauben im Lot. Schalter fasst er nicht an,
          von Hand gesetzte Werte auch nicht. Letzter Lauf: <b>{zeit(d.letzterLauf)}</b>
          {alt ? <span className="badge badge-red" style={{ marginLeft: 6 }}>überfällig</span> : null}
        </p>
      </div>

      {!d.eingerichtet && <div className="alert alert-warn" style={{ marginBottom: 16 }}>Der Wächter ist noch nicht gelaufen (Tabellen fehlen).</div>}

      <div style={{ marginBottom: 20 }}>
        <b>Modus:</b>{' '}
        {['aus', 'messen', 'heilen'].map((m) => (
          <button key={m} className={`btn btn-xs ${d.modus === m ? 'btn-primary' : 'btn-ghost'}`} disabled={busy}
            title={MODUS[m]} onClick={() => modus(m)} style={{ marginRight: 4 }}>{m}</button>
        ))}
        <span className="td-muted" style={{ marginLeft: 8, fontSize: 13 }}>{MODUS[d.modus]}</span>
      </div>

      <h3 style={{ margin: '0 0 8px' }}>Kennzahlen</h3>
      {d.kennzahlen.length ? (
        <table className="data-table">
          <thead><tr><th>Lage</th><th>Kennzahl</th><th>Gruppe</th><th style={{ textAlign: 'right' }}>Wert</th><th>Leitplanke</th><th>Dazu</th></tr></thead>
          <tbody>
            {d.kennzahlen.map((k, i) => (
              <tr key={i}>
                <td><span className={`badge ${STATUS[k.status]?.badge || ''}`}>{STATUS[k.status]?.text || k.status}</span></td>
                <td>{NAMEN[k.name] || k.name}</td>
                <td>{k.gruppe}</td>
                <td className="mono" style={{ textAlign: 'right' }}>{zahl(k.wert)}</td>
                <td className="td-muted mono">{grenze(k)}</td>
                <td className="td-muted" style={{ fontSize: 12, maxWidth: 520 }}>{k.info}</td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : <p className="td-muted">Noch keine Messung.</p>}

      <h3 style={{ margin: '26px 0 8px' }}>Preisindex, 7 Tage</h3>
      <Verlauf punkte={d.verlauf || []} />

      <h3 style={{ margin: '26px 0 8px' }}>Stellschrauben</h3>
      <table className="data-table">
        <thead><tr><th>Stellschraube</th><th>Wofür</th><th style={{ textAlign: 'right' }}>Jetzt</th><th>Grundwert</th><th>Grenzen</th><th>Gesetzt von</th></tr></thead>
        <tbody>
          {d.schrauben.map((s) => (
            <tr key={s.k}>
              <td>{s.name}<div className="td-muted mono" style={{ fontSize: 11 }}>{s.k}</div></td>
              <td className="td-muted">{s.wofuer}</td>
              <td className="mono" style={{ textAlign: 'right', fontWeight: s.wert !== s.std ? 700 : 400 }}>{s.wert}</td>
              <td className="mono">{s.std}</td>
              <td className="mono td-muted">{s.min}–{s.max}</td>
              <td className="td-muted" style={{ fontSize: 12 }}>
                {s.von ? <>{s.von} · {zeit(s.geaendert)}</> : 'Config'}
                {s.fremd ? <div><span className="badge badge-dim">von Hand – Wächter lässt sie in Ruhe</span></div> : null}
              </td>
            </tr>
          ))}
        </tbody>
      </table>

      <h3 style={{ margin: '26px 0 8px' }}>Belagerungen</h3>
      {d.belagerungen?.length ? (
        <table className="data-table">
          <thead><tr><th>Lage</th><th style={{ textAlign: 'right' }}>Kriegsgüter</th><th>Dazu</th></tr></thead>
          <tbody>
            {d.belagerungen.map((k, i) => (
              <tr key={i}>
                <td><span className={`badge ${STATUS[k.status]?.badge || ''}`}>{STATUS[k.status]?.text || k.status}</span></td>
                <td className="mono" style={{ textAlign: 'right' }}>{Number(k.wert) > 0 ? '+' : ''}{zahl(k.wert)} %</td>
                <td className="td-muted" style={{ fontSize: 12 }}>{k.info}</td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : <p className="td-muted">Keine Belagerung in den letzten 3 Tagen.</p>}

      <h3 style={{ margin: '26px 0 8px' }}>Eingriffe</h3>
      {d.eingriffe.length ? (
        <table className="data-table">
          <thead><tr><th>Zeit</th><th>Stellschraube</th><th>Wechsel</th><th>Art</th><th>Grund</th></tr></thead>
          <tbody>
            {d.eingriffe.map((g, i) => (
              <tr key={i} style={{ opacity: g.modus === 'messen' ? 0.6 : 1 }}>
                <td>{zeit(g.zeit)}</td>
                <td className="mono">{g.schluessel}</td>
                <td className="mono">{g.alt} → {g.neu}</td>
                <td>{g.modus === 'messen' ? <span className="badge badge-dim">Vorschlag</span>
                  : <span className={`badge ${g.art === 'rueckbau' ? 'badge-green' : 'badge-warn'}`}>{g.art === 'rueckbau' ? 'Rückbau' : 'Eingriff'}</span>}</td>
                <td className="td-muted" style={{ fontSize: 12 }}>{g.grund}</td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : <p className="td-muted">Noch keine Eingriffe.</p>}
    </div>
  );
}
