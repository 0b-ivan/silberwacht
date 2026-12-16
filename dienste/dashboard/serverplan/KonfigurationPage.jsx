import React, { useEffect, useMemo, useState, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

// Verwaltung › Konfiguration › Wirksame Werte (SW-296): alle Dateien, mit denen die Welt läuft, je Schlüssel der Wert,
// der gilt, und woher er kommt. Die Quelle bleibt das Git-Repo – ändern geht über „Vorschlagen“ (Ticket im Eingang).
const QUELLE = {
  override: ['Override', 'badge-warn', 'aus overrides/pb – gewinnt beim Start'],
  startskript: ['Startskript', 'badge-info', 'beim Start von sw gesetzt (Phase, KI, Sprache …) – weicht von server/konfig ab'],
  repo: ['Repo', 'badge-dim', 'wie in server/konfig'],
  modul: ['Modul', 'badge-neutral', 'nur in der Welt: Vorgabe des Moduls, nicht im Repo'],
};
function useSchmal(grenze = 760) {
  const [schmal, setSchmal] = useState(() => typeof window !== 'undefined' && window.innerWidth < grenze);
  useEffect(() => {
    const f = () => setSchmal(window.innerWidth < grenze);
    window.addEventListener('resize', f);
    return () => window.removeEventListener('resize', f);
  }, [grenze]);
  return schmal;
}
const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 16, marginBottom: 16 };

function Zeile({ z, datei, schmal }) {
  const [auf, setAuf] = useState(false);
  const [neu, setNeu] = useState('');
  const [grund, setGrund] = useState('');
  const [busy, setBusy] = useState(false);
  const q = QUELLE[z.quelle];
  const senden = async () => {
    setBusy(true);
    try {
      const r = await api.konfigVorschlag({ datei: z.datei || datei, schluessel: z.schluessel, alt: z.repo, override: z.override, neu, grund });
      toast(`Vorschlag als Ticket ${r.nr || ''} im Eingang`);
      setAuf(false); setNeu(''); setGrund('');
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const formular = auf && (
    <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end', marginTop: 8 }}>
      <div className="form-group" style={{ margin: 0, minWidth: 200, flex: 1 }}><label>Gewünschter Wert</label><input value={neu} onChange={(e) => setNeu(e.target.value)} /></div>
      <div className="form-group" style={{ margin: 0, flex: 2, minWidth: 220 }}><label>Begründung</label><input value={grund} onChange={(e) => setGrund(e.target.value)} /></div>
      <button className="btn btn-primary btn-sm" disabled={busy} onClick={senden}>Als Ticket vorschlagen</button>
    </div>
  );
  if (schmal) {   // Handy: eine Karte je Schlüssel statt Spalten
    return (
      <tr><td colSpan={5} style={{ padding: '10px 8px' }}>
        {z.datei && <div className="td-muted mono" style={{ fontSize: 11 }}>{z.datei}</div>}
        <div style={{ display: 'flex', justifyContent: 'space-between', gap: 8, alignItems: 'flex-start' }}>
          <span className="mono" style={{ fontSize: 12.5, fontWeight: 600, overflowWrap: 'anywhere' }}>{z.schluessel}</span>
          <span className={`badge ${q[1]}`} style={{ fontSize: 10, flex: 'none' }}>{q[0]}</span>
        </div>
        <div className="mono" style={{ fontSize: 12.5, marginTop: 3, overflowWrap: 'anywhere' }}>= <strong>{z.gilt ?? '–'}</strong></div>
        {z.quelle !== 'repo' && z.repo != null && z.repo !== z.gilt && <div className="td-muted mono" style={{ fontSize: 11, overflowWrap: 'anywhere' }}>Repo: {z.repo === '' ? '(leer)' : z.repo}</div>}
        {z.beschreibung && <div className="td-muted" style={{ fontSize: 11.5, marginTop: 3 }}>{z.beschreibung.slice(0, 220)}{z.beschreibung.length > 220 ? ' …' : ''}</div>}
        <button className="btn btn-ghost btn-xs" style={{ marginTop: 6 }} onClick={() => setAuf(!auf)}>Vorschlagen</button>
        {formular}
      </td></tr>
    );
  }
  return (
    <>
      <tr>
        {z.datei && <td className="td-muted mono" style={{ fontSize: 11, whiteSpace: 'nowrap' }}>{z.datei}</td>}
        <td className="mono" style={{ fontSize: 12, wordBreak: 'break-all' }}>
          {z.schluessel}
          {z.beschreibung && <div className="td-muted" style={{ fontFamily: 'inherit', fontSize: 11.5, marginTop: 2, wordBreak: 'normal' }}>{z.beschreibung.slice(0, 220)}{z.beschreibung.length > 220 ? ' …' : ''}</div>}
        </td>
        <td className="mono" style={{ fontSize: 12, wordBreak: 'break-all' }}><strong>{z.gilt ?? '–'}</strong>
          {z.quelle !== 'repo' && z.repo != null && z.repo !== z.gilt && <div className="td-muted" style={{ fontSize: 11 }}>Repo: {z.repo === '' ? '(leer)' : z.repo}</div>}
        </td>
        <td style={{ whiteSpace: 'nowrap' }}><span className={`badge ${q[1]}`} title={q[2]}>{q[0]}</span></td>
        <td style={{ whiteSpace: 'nowrap' }}><button className="btn btn-ghost btn-xs" onClick={() => setAuf(!auf)}>Vorschlagen</button></td>
      </tr>
      {auf && <tr><td colSpan={z.datei ? 5 : 4}>{formular}</td></tr>}
    </>
  );
}

export default function KonfigurationPage() {
  const [liste, setListe] = useState(null);
  const [datei, setDatei] = useState('worldserver');
  const [d, setD] = useState(null);
  const [filter, setFilter] = useState('abweichend');
  const [such, setSuch] = useState('');
  const [treffer, setTreffer] = useState(null);
  const schmal = useSchmal();
  useEffect(() => { api.getKonfiguration().then(setListe).catch((e) => toast(e.message, 'error')); }, []);
  useEffect(() => { setD(null); api.getKonfigurationDatei(datei).then(setD).catch((e) => toast(e.message, 'error')); }, [datei]);
  const suchen = useCallback(async () => {
    if (such.trim().length < 3) { setTreffer(null); return; }
    try { setTreffer((await api.sucheKonfiguration(such.trim())).treffer); } catch (e) { toast(e.message, 'error'); }
  }, [such]);
  const zeilen = useMemo(() => {
    if (!d) return [];
    return d.zeilen.filter((z) => filter === 'alle' || (filter === 'abweichend' ? z.quelle !== 'repo' : z.quelle === filter));
  }, [d, filter]);
  const zahl = (f) => (d ? d.zeilen.filter((z) => (f === 'alle' ? true : f === 'abweichend' ? z.quelle !== 'repo' : z.quelle === f)).length : 0);
  const stand = liste && liste.stand ? new Date(liste.stand * 1000).toLocaleString('de-DE') : null;

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Konfiguration – wirksame Werte</h2>
          <p className="page-sub">
            Was die laufende Welt benutzt{stand ? ` (Stand Weltstart ${stand})` : ''} und woher jeder Wert kommt. Quelle bleibt das Git-Repo:
            ändern per „Vorschlagen“ → Ticket → Commit (Staging zuerst). Passwörter und Schlüssel sind ausgeblendet.
          </p>
        </div>
      </div>
      {liste && !liste.laufzeit_da && (
        <div className="alert alert-warn">Noch kein Spiegel der Laufzeit-Konfiguration – er entsteht beim nächsten Start der Welt. Bis dahin nur Repo und Overrides.</div>
      )}

      <div style={box}>
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
          <input placeholder="In allen Dateien suchen (Schlüssel oder Beschreibung, ab 3 Zeichen) …" value={such}
            onChange={(e) => setSuch(e.target.value)} onKeyDown={(e) => e.key === 'Enter' && suchen()} style={{ flex: 1, minWidth: 260 }} />
          <button className="btn btn-secondary btn-sm" onClick={suchen}>Suchen</button>
          {treffer && <button className="btn btn-ghost btn-sm" onClick={() => { setTreffer(null); setSuch(''); }}>Suche schließen</button>}
        </div>
        {treffer && (
          <div className="table-wrap" style={{ marginTop: 10 }}>
            {treffer.length === 0 ? <div className="td-muted" style={{ fontSize: 13 }}>Keine Treffer.</div> : (
              <table className="data-table">{!schmal && <thead><tr><th>Datei</th><th>Schlüssel</th><th>Gilt</th><th>Quelle</th><th /></tr></thead>}
                <tbody>{treffer.map((z) => <Zeile key={z.datei + z.schluessel} z={z} schmal={schmal} />)}</tbody></table>
            )}
          </div>
        )}
      </div>

      {!treffer && (
        <div style={box}>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', marginBottom: 10 }}>
            <select value={datei} onChange={(e) => setDatei(e.target.value)} style={{ minWidth: 260 }}>
              {(liste ? liste.dateien : [{ name: datei }]).map((f) => (
                <option key={f.name} value={f.name}>
                  {f.name}.conf{f.laufzeit === false ? ' (nur im Repo)' : f.repo === false ? ' (nur in der Welt)' : ''}{f.override ? ' · Override' : ''}
                </option>
              ))}
            </select>
            {[['abweichend', 'Überschrieben/abweichend'], ['override', 'Override'], ['startskript', 'Startskript'], ['modul', 'Nur Modul'], ['alle', 'Alle']].map(([f, n]) => (
              <button key={f} className={`btn btn-xs ${filter === f ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setFilter(f)}>{n} ({zahl(f)})</button>
            ))}
          </div>
          {!d ? <div className="loading-text">Lade…</div> : zeilen.length === 0 ? (
            <div className="td-muted" style={{ fontSize: 13 }}>Keine Werte in dieser Auswahl{filter === 'abweichend' ? ' – alles wie im Repo.' : '.'}</div>
          ) : (
            <div className="table-wrap">
              <table className="data-table">
                {!schmal && <thead><tr><th>Schlüssel</th><th>Gilt</th><th>Quelle</th><th /></tr></thead>}
                <tbody>{zeilen.slice(0, 500).map((z) => <Zeile key={z.schluessel} z={z} datei={datei} schmal={schmal} />)}</tbody>
              </table>
              {zeilen.length > 500 && <div className="td-muted" style={{ fontSize: 12, marginTop: 6 }}>{zeilen.length - 500} weitere – Suche oder Filter benutzen.</div>}
            </div>
          )}
        </div>
      )}
    </div>
  );
}
