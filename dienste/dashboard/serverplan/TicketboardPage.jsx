import React, { useEffect, useState, useCallback } from 'react';
import { api } from '../api.js';

// Ticketboard in der Verwaltung (SW-294): Überblick und Sprung auf das Brett der Website (/aufgaben/), das die Quelle bleibt.
const NAME = { eingang: 'Eingang', geplant: 'Geplant', arbeit: 'In Arbeit', test: 'Test Staging', live: 'Live' };
const FARBE = { eingang: 'badge-warn', geplant: 'badge-dim', arbeit: 'badge-info', test: 'badge-neutral', live: 'badge-green' };
const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 16, marginBottom: 16 };

function Liste({ titel, eintraege }) {
  if (!eintraege || !eintraege.length) return null;
  return (
    <div style={box}>
      <h3 style={{ margin: '0 0 8px', fontSize: 15, color: 'var(--gold)' }}>{titel} ({eintraege.length})</h3>
      <div className="table-wrap">
        <table className="data-table" style={{ fontSize: 13 }}>
          <tbody>
            {eintraege.map((a) => (
              <tr key={a.nr}>
                <td className="mono" style={{ whiteSpace: 'nowrap', width: 70 }}>{a.nr}</td>
                <td>{a.titel}</td>
                <td className="td-muted" style={{ whiteSpace: 'nowrap' }}>{a.art} · {a.bereich}{a.zustaendig ? ` · ${a.zustaendig}` : ''}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}

export default function TicketboardPage() {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const load = useCallback(() => api.getTicketboard().then((x) => { setD(x); setFehler(''); }).catch((e) => setFehler(e.message)), []);
  useEffect(() => { load(); }, [load]);
  const brett = `${window.location.origin}/aufgaben/`;
  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Ticketboard</h2>
          <p className="page-sub">Überblick – bearbeitet wird auf dem Brett der Website. Meldungen aus Spiel, Clients und Nachtspuk landen dort im Eingang.</p>
        </div>
        <div style={{ display: 'flex', gap: 8 }}>
          <button className="btn btn-secondary" onClick={load}>Aktualisieren</button>
          <a className="btn btn-primary" href={brett} target="_blank" rel="noreferrer">Ticketboard öffnen ↗</a>
        </div>
      </div>
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {!d ? (!fehler && <div className="loading-text">Lade…</div>) : (
        <>
          <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', marginBottom: 16 }}>
            {Object.entries(d.zahlen).map(([s, n]) => (
              <span key={s} className={`badge ${FARBE[s]}`} style={{ fontSize: 13, padding: '6px 12px' }}>{NAME[s]}: {n}</span>
            ))}
          </div>
          <Liste titel="Eingang" eintraege={d.eingang} />
          <Liste titel="In Arbeit" eintraege={d.arbeit} />
          <Liste titel="Test Staging" eintraege={d.test} />
        </>
      )}
    </div>
  );
}
