import React, { useEffect, useState, useCallback } from 'react';
import { api } from '../api.js';

// Welt-Statistik (SW-299): was die Bots in der Welt tun – gezählt aus dem Weltlog, stündlich (routes/weltstatistik.js).
// SW-435: Abschnitt Lebensglut – Glut im Schnitt und „in Not“ je Stunde, Mahlzeiten, Schlaf, Almosen, Pfand, Diebstahl, Festnahmen.
const NAME = {
  schiff: ['Schiffe & Zeppeline', 'Bots an Bord'], bahn: ['Tiefenbahn', 'Bots eingestiegen'], flug: ['Flugmeister', 'Flüge'],
  ziel: ['Reisen am Ziel', 'Navi erfolgreich'], abbruch: ['Reisen abgebrochen', 'Navi gab auf'],
  ohne_fortschritt: ['Neu geplant ohne Fortschritt', 'Navi steckte fest'], essen: ['Einkäufe Essen & Trinken', 'bei Händlern'],
  auktion: ['Auktionshaus-Runden', 'Bots handeln'], schlachtfeld: ['Schlachtfeld-Anmeldungen', 'Warteschlange'],
  lg_glut: ['Glut im Schnitt', '0–100, Bots im Spiel'], lg_not: ['In Not', 'pleite, verschuldet, auf der Straße'],
  lg_mahlzeit: ['Mahlzeiten', 'gegessen und getrunken'], lg_schlaf: ['Schlaf & Nickerchen', 'Gasthaus, Stadt und draußen'],
  lg_almosen: ['Almosen', 'Bettler bekamen etwas'], lg_pfand: ['Pfand beim Goblin', 'Hab und Gut versetzt'],
  lg_diebstahl: ['Diebstähle', 'Taschendiebstahl'], lg_haft: ['Festnahmen', 'Wache oder Kopfgeldjäger'],
  lg_handel: ['Handel unter Bots', 'Handelsfenster und Handelskanal'], lg_gespraech: ['Stadtgespräche', 'Gesprächsfäden in Städten'],
};
const LG_STUNDE = { lg_glut: 'glut', lg_not: 'not' };   // Stundenwerte statt Summen
const eins = (n) => Number(n || 0).toLocaleString('de-DE', { maximumFractionDigits: 1 });
const ZUSTAND = { Active: 'aktiv', Moving: 'unterwegs', 'In flight': 'im Flug', 'On mount': 'beritten', 'In combat': 'im Kampf', 'In BG': 'im Schlachtfeld', 'In Rest': 'in Ruhe', Dead: 'tot' };
const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 16, marginBottom: 16 };
const h3 = { margin: '0 0 10px', fontSize: 15, color: 'var(--gold)' };
const zahl = (n) => Number(n || 0).toLocaleString('de-DE');

function Kachel({ art, s, aktiv, onClick, hinweis }) {
  const h24 = Number(s?.h24 || 0); const vt = Number(s?.vortag || 0);
  const d = !hinweis && vt > 0 ? Math.round(((h24 - vt) / vt) * 100) : null;
  return (
    <button type="button" onClick={onClick} style={{
      ...box, marginBottom: 0, textAlign: 'left', cursor: 'pointer', minWidth: 170, flex: '1 1 170px',
      outline: aktiv ? '2px solid var(--gold)' : 'none', outlineOffset: -2,
    }}>
      <div style={{ fontSize: 12, color: 'var(--text-dim)' }}>{NAME[art][0]}</div>
      <div style={{ fontSize: 26, fontWeight: 700, color: 'var(--text)', lineHeight: 1.2, margin: '4px 0' }}>{zahl(h24)}</div>
      <div style={{ fontSize: 11.5, color: 'var(--text-dim)' }}>
        24 h · {NAME[art][1]}{d !== null && <> · {d >= 0 ? '+' : ''}{d} % zum Vortag</>}{hinweis && <> · {hinweis}</>}
      </div>
    </button>
  );
}

// Glut und „in Not“: Wert der letzten vollen Stunde, Vergleich mit derselben Stunde gestern (in Punkten)
function StundenKachel({ art, stunden, aktiv, onClick }) {
  const f = LG_STUNDE[art];
  const zeilen = stunden.filter((r) => r[f] != null);
  const letzte = zeilen[zeilen.length - 1];
  if (!letzte) return null;
  const t = new Date(`${letzte.stunde.replace(' ', 'T')}:00`); t.setHours(t.getHours() - 24);
  const zwei = (n) => String(n).padStart(2, '0');
  const k = `${t.getFullYear()}-${zwei(t.getMonth() + 1)}-${zwei(t.getDate())} ${zwei(t.getHours())}:00`;
  const gestern = zeilen.find((r) => r.stunde === k);
  const d = gestern ? letzte[f] - gestern[f] : null;
  const einheit = art === 'lg_not' ? ' %' : '';
  return (
    <button type="button" onClick={onClick} style={{
      ...box, marginBottom: 0, textAlign: 'left', cursor: 'pointer', minWidth: 170, flex: '1 1 170px',
      outline: aktiv ? '2px solid var(--gold)' : 'none', outlineOffset: -2,
    }}>
      <div style={{ fontSize: 12, color: 'var(--text-dim)' }}>{NAME[art][0]}</div>
      <div style={{ fontSize: 26, fontWeight: 700, color: 'var(--text)', lineHeight: 1.2, margin: '4px 0' }}>{eins(letzte[f])}{einheit}</div>
      <div style={{ fontSize: 11.5, color: 'var(--text-dim)' }}>
        {letzte.stunde.slice(11)} Uhr · {NAME[art][1]}{d !== null && <> · {d >= 0 ? '+' : '−'}{eins(Math.abs(d))}{art === 'lg_not' ? ' Punkte' : ''} zum Vortag</>}
      </div>
    </button>
  );
}

function Stunden({ reihe, art, stunden }) {
  const [hover, setHover] = useState(null);
  // feste 48 Stundenplätze (leere Stunden = 0), damit der Verlauf von rechts hereinwächst
  const f = LG_STUNDE[art];
  const werte = f
    ? Object.fromEntries((stunden || []).filter((r) => r[f] != null).map((r) => [r.stunde, r[f]]))
    : Object.fromEntries(reihe.filter((r) => r.art === art).map((r) => [r.stunde, r.anzahl]));
  const fmt = f ? (n) => eins(n) + (art === 'lg_not' ? ' %' : '') : zahl;
  const jetzt = new Date(); jetzt.setMinutes(0, 0, 0);
  const zwei = (n) => String(n).padStart(2, '0');
  const punkte = Array.from({ length: 48 }, (_, i) => {
    const t = new Date(jetzt.getTime() - (47 - i) * 3600000);
    const k = `${t.getFullYear()}-${zwei(t.getMonth() + 1)}-${zwei(t.getDate())} ${zwei(t.getHours())}:00`;
    return { stunde: k, anzahl: werte[k] || 0 };
  });
  if (!Object.keys(werte).length) return <div className="td-muted" style={{ fontSize: 13 }}>Noch keine Stunden gezählt – der Sammler läuft seit dem Neubau der Verwaltung.</div>;
  const max = art === 'lg_glut' ? 100 : Math.max(1, ...punkte.map((p) => Number(p.anzahl)));
  return (
    <div style={{ position: 'relative' }}>
      <div style={{ display: 'flex', alignItems: 'flex-end', gap: 2, height: 160, borderBottom: '1px solid var(--border)' }}>
        {punkte.map((p, i) => (
          <div key={p.stunde} onMouseEnter={() => setHover(i)} onMouseLeave={() => setHover(null)}
            style={{ flex: 1, height: '100%', display: 'flex', alignItems: 'flex-end', cursor: 'default' }}>
            <div style={{ width: '100%', height: `${(p.anzahl / max) * 100}%`, minHeight: p.anzahl ? 2 : 0,
              background: 'var(--gold)', opacity: hover === i ? 1 : 0.75, borderRadius: '4px 4px 0 0' }} />
          </div>
        ))}
      </div>
      <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 11, color: 'var(--text-dim)', marginTop: 4 }}>
        <span>{punkte[0].stunde.slice(8, 10)}.{punkte[0].stunde.slice(5, 7)}. {punkte[0].stunde.slice(11)}</span>
        <span>{art === 'lg_glut' ? 'Glut 0–100, Schnitt je Stunde' : f ? `höchstens ${fmt(max)}` : `höchstens ${zahl(max)} je Stunde`}</span>
        <span>{punkte[punkte.length - 1].stunde.slice(11)}</span>
      </div>
      {hover !== null && (
        <div style={{ position: 'absolute', top: -4, left: `${(hover / punkte.length) * 100}%`, transform: 'translateX(-50%)',
          background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 6, padding: '4px 8px', fontSize: 12, pointerEvents: 'none', whiteSpace: 'nowrap' }}>
          {punkte[hover].stunde.slice(8, 10)}.{punkte[hover].stunde.slice(5, 7)}. {punkte[hover].stunde.slice(11)} – <strong>{fmt(punkte[hover].anzahl)}</strong>
        </div>
      )}
    </div>
  );
}

export default function WeltStatistikPage() {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [art, setArt] = useState('flug');
  const load = useCallback(() => api.getWeltStatistik().then((x) => { setD(x); setFehler(''); }).catch((e) => setFehler(e.message)), []);
  useEffect(() => { load(); const t = setInterval(load, 60000); return () => clearInterval(t); }, [load]);
  const summe = (a) => (d ? d.summen.find((s) => s.art === a) : null);
  const ziel = Number(summe('ziel')?.h24 || 0); const ab = Number(summe('abbruch')?.h24 || 0);
  const quote = ziel + ab > 0 ? (100 * ab) / (ziel + ab) : null;
  const lg = d && d.lebensglut;
  // Mahlzeiten, Schlaf, Handel und Stadtgespräch zählt die Verwaltung selbst mit – in den ersten 24 h sagen, seit wann
  const lgNeu = (a) => {
    const t = lg && lg.seit && lg.seit[a];
    return t && Date.now() - t < 86400000
      ? `gezählt seit ${new Date(t).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })} Uhr` : null;
  };
  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Welt-Statistik</h2>
          <p className="page-sub">Was die Bots in der Welt tun – stündlich aus dem Weltlog gezählt{d && d.seit ? `, seit ${d.seit.slice(8, 10)}.${d.seit.slice(5, 7)}. ${d.seit.slice(11)}` : ''}. Kachel anklicken für den Stundenverlauf.</p>
        </div>
        <button className="btn btn-secondary" onClick={load}>Aktualisieren</button>
      </div>
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {!d ? (!fehler && <div className="loading-text">Lade…</div>) : (
        <>
          {d.zustand && (
            <div style={box}>
              <h3 style={h3}>Bots gerade</h3>
              <div style={{ display: 'flex', gap: 18, flexWrap: 'wrap', fontSize: 13 }}>
                {Object.entries(ZUSTAND).filter(([k]) => d.zustand[k] != null).map(([k, n]) => (
                  <div key={k}><div style={{ fontSize: 22, fontWeight: 700 }}>{zahl(d.zustand[k])}</div><div className="td-muted">{n}</div></div>
                ))}
              </div>
            </div>
          )}
          <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', marginBottom: 16 }}>
            {d.arten.map((a) => <Kachel key={a} art={a} s={summe(a)} aktiv={a === art} onClick={() => setArt(a)} />)}
            {quote !== null && (
              <div style={{ ...box, marginBottom: 0, minWidth: 170, flex: '1 1 170px' }}>
                <div style={{ fontSize: 12, color: 'var(--text-dim)' }}>Navi-Abbruchquote</div>
                <div style={{ fontSize: 26, fontWeight: 700, lineHeight: 1.2, margin: '4px 0' }}>{quote.toLocaleString('de-DE', { maximumFractionDigits: 1 })} %</div>
                <div style={{ fontSize: 11.5, color: 'var(--text-dim)' }}>24 h · abgebrochen von allen Reisen</div>
              </div>
            )}
          </div>
          {lg && (
            <div style={box}>
              <h3 style={h3}>Lebensglut</h3>
              <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap' }}>
                {lg.arten.map((a) => (LG_STUNDE[a]
                  ? <StundenKachel key={a} art={a} stunden={lg.stunden} aktiv={a === art} onClick={() => setArt(a)} />
                  : <Kachel key={a} art={a} s={summe(a)} aktiv={a === art} onClick={() => setArt(a)}
                      hinweis={lgNeu(a)} />))}
              </div>
            </div>
          )}
          <div style={box}>
            <h3 style={h3}>{NAME[art][0]} – je Stunde, 48 h</h3>
            <Stunden key={art} reihe={d.reihe} art={art} stunden={lg ? lg.stunden : []} />
          </div>
          <div style={box}>
            <h3 style={h3}>Bots mit Hängern (heute und gestern)</h3>
            {d.bots.length === 0 ? <div className="td-muted" style={{ fontSize: 13 }}>Keine.</div> : (
              <div className="table-wrap">
                <table className="data-table">
                  <thead><tr><th>Bot</th><th style={{ textAlign: 'right' }}>ohne Fortschritt neu geplant</th><th style={{ textAlign: 'right' }}>Reise abgebrochen</th></tr></thead>
                  <tbody>{d.bots.map((b) => (
                    <tr key={b.bot}><td>{b.bot}</td><td style={{ textAlign: 'right' }}>{zahl(b.ohne_fortschritt)}</td><td style={{ textAlign: 'right' }}>{zahl(b.abbruch)}</td></tr>
                  ))}</tbody>
                </table>
              </div>
            )}
          </div>
        </>
      )}
    </div>
  );
}
