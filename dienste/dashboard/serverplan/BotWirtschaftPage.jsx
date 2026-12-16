// Seite "Bot-Wirtschaft": Anzahl der Bots (Patch 0092, SW-203), Essen, Kredit und Gasthaus (Patch 0038), Lebensglut (0100).
// Backend routes/botwirtschaft.js.
// Änderungen wirken spätestens nach einer Minute, ohne Neustart.
import React, { useState, useEffect, useCallback } from 'react';
import { useNavigate } from 'react-router-dom';
import { api } from '../api.js';
import { toast } from '../toast.js';

const zahl = (n) => (n === null || n === undefined ? '–' : Number(n).toLocaleString('de-DE'));
const gold = (k) => (Number(k || 0) / 10000).toLocaleString('de-DE', { maximumFractionDigits: 1 });
const ARTEN = {
  kauf_essen: 'Essen gekauft', kauf_trinken: 'Trinken gekauft', zimmer: 'Zimmer bezahlt', gasthaus: 'Feierabend im Gasthaus',
  kredit: 'Kredite vergeben', tilgung: 'Kredite getilgt', pleite: 'Pleite', notration_essen: 'Notration Essen',
  notration_trinken: 'Notration Trinken', rast_ohne_essen: 'Rast ohne Essen', rast_ohne_trinken: 'Rast ohne Trinken', almosen: 'Almosen',
};

function Feld({ f, onSetzen, busy }) {
  const aktiv = f.wert !== null ? f.wert : f.datei;
  const [v, setV] = useState(aktiv);
  useEffect(() => setV(aktiv), [aktiv]);
  const geaendert = String(v) !== String(aktiv);
  return (
    <tr>
      <td>
        <div style={{ fontWeight: 600 }}>{f.name}</div>
        {f.hilfe && <div className="td-muted" style={{ fontSize: 12, maxWidth: 460 }}>{f.hilfe}</div>}
        <div className="td-muted mono" style={{ fontSize: 11 }}>{f.k}</div>
      </td>
      <td style={{ whiteSpace: 'nowrap' }}>
        {f.art === 'bool' ? (
          <label style={{ display: 'inline-flex', gap: 6, alignItems: 'center' }}>
            <input type="checkbox" checked={String(aktiv) === '1'} disabled={busy}
              onChange={(e) => onSetzen(f.k, e.target.checked ? '1' : '0')} />
            {String(aktiv) === '1' ? 'an' : 'aus'}
          </label>
        ) : (
          <span style={{ display: 'inline-flex', gap: 6 }}>
            <input type="number" min={f.min} max={f.max} value={v} disabled={busy} style={{ width: 90 }}
              onChange={(e) => setV(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter' && geaendert) onSetzen(f.k, v); }} />
            <button className="btn btn-primary btn-xs" disabled={busy || !geaendert} onClick={() => onSetzen(f.k, v)}>Speichern</button>
          </span>
        )}
      </td>
      <td className="td-muted" style={{ fontSize: 12 }}>
        Datei: <span className="mono">{f.datei === '' ? '–' : f.datei}</span>
        {f.wert !== null && (
          <>
            <br /><span className="badge badge-info">hier eingestellt{f.von ? ` von ${f.von}` : ''}</span>{' '}
            <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => onSetzen(f.k, null)}>Zurücksetzen</button>
          </>
        )}
      </td>
    </tr>
  );
}

export default function BotWirtschaftPage() {
  const navigate = useNavigate();
  const [d, setD] = useState(null);
  const [busy, setBusy] = useState(false);
  const load = useCallback(async () => {
    try { setD(await api.getBotWirtschaft()); } catch (e) { setD({ fehler: e.message }); }
  }, []);
  useEffect(() => { load(); const t = setInterval(load, 60000); return () => clearInterval(t); }, [load]);

  const setzen = async (schluessel, wert) => {
    setBusy(true);
    try {
      await api.setBotWirtschaft({ schluessel, wert });
      toast(wert === null ? 'Zurück auf den Wert aus der Datei – wirkt in spätestens einer Minute' : 'Gespeichert – wirkt in spätestens einer Minute');
      await load();
    } catch (e) { toast(e.message, 'error'); }
    finally { setBusy(false); }
  };

  if (!d) return <div className="page"><p className="loading-text">Lädt …</p></div>;
  if (d.fehler) return <div className="page"><div className="alert alert-error">{d.fehler}</div></div>;

  const gruppen = [...new Set(d.felder.map((f) => f.gruppe))];
  const tage = [...new Set((d.tage || []).map((t) => t.tag))];
  const wert = (tag, art) => (d.tage || []).find((t) => t.tag === tag && t.art === art);
  const ausgaben = (tag) => ['kauf_essen', 'kauf_trinken', 'zimmer'].reduce((s, a) => s + Number(wert(tag, a)?.kupfer || 0), 0);

  return (
    <div className="page">
      <div className="page-header">
        <h1 className="page-title">Bot-Wirtschaft</h1>
        <p className="page-sub">
          Anzahl der Bots, Essen, Kredite, Gasthaus und Lebensglut. Was hier eingestellt ist, geht der Konfigurationsdatei vor und wirkt
          spätestens nach einer Minute – ohne Neustart. „Zurücksetzen“ nimmt wieder den Wert aus der Datei.
          {' '}Ganze Systeme (Lebensglut, Seelenfaden, Hüter) schaltet man auf <a href="schalter" style={{ color: 'var(--gold, #d4a72c)' }} onClick={(e) => { e.preventDefault(); navigate('/schalter'); }}>Schalter &amp; Baumeister</a> an und aus.
        </p>
      </div>

      {gruppen.map((g) => (
        <div key={g} style={{ marginBottom: 22 }}>
          <h3 style={{ margin: '0 0 8px' }}>{g}</h3>
          {g === 'Anzahl der Bots' && d.bots && (
            <p className="td-muted" style={{ fontSize: 13, margin: '0 0 8px' }}>
              Jetzt online: <b>{zahl(d.bots.online)}</b> · Ziel des Servers: <b>{zahl(d.bots.ziel)}</b>
              {' '}· Bot-Charaktere: <b>{zahl(d.bots.charaktere)}</b>
              {d.bots.charaktere !== null && Number(d.bots.charaktere) < Number(d.felder.find((f) => f.k === 'Bots.Max')?.wert ?? d.felder.find((f) => f.k === 'Bots.Max')?.datei ?? 0) && (
                <span className="badge badge-warn" style={{ marginLeft: 6 }}>
                  mehr als Bot-Charaktere – der Rest kommt erst nach einem Neustart (neue Konten)
                </span>
              )}
            </p>
          )}
          <table className="data-table">
            <tbody>{d.felder.filter((f) => f.gruppe === g).map((f) => <Feld key={f.k} f={f} onSetzen={setzen} busy={busy} />)}</tbody>
          </table>
        </div>
      ))}

      <h3 style={{ margin: '8px 0' }}>Wie es gerade läuft</h3>
      <p className="td-muted" style={{ fontSize: 13 }}>
        Bot-Gold insgesamt: <b>{gold(d.gold?.kupfer)} g</b>
        {d.kredit && <> · offene Kredite: <b>{d.kredit.schuldner}</b> Bots mit <b>{gold(d.kredit.schuld)} g</b> Schuld</>}
      </p>
      {tage.length ? (
        <table className="data-table">
          <thead><tr><th>Tag</th>{Object.keys(ARTEN).map((a) => <th key={a}>{ARTEN[a]}</th>)}<th>Ausgaben gesamt</th></tr></thead>
          <tbody>
            {tage.map((t) => (
              <tr key={t}>
                <td className="mono">{t}</td>
                {Object.keys(ARTEN).map((a) => {
                  const r = wert(t, a);
                  return <td key={a}>{r ? <>{Number(r.anzahl).toLocaleString('de-DE')}{Number(r.kupfer) ? <span className="td-muted"> · {gold(r.kupfer)} g</span> : null}</> : '–'}</td>;
                })}
                <td><b>{gold(ausgaben(t))} g</b></td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : <p className="td-muted">Noch keine Zahlen (Essen für Bots ist aus oder lief heute noch nicht).</p>}
    </div>
  );
}
