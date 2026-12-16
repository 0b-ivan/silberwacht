import React, { useMemo, useState } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

// Konfiguration (SW-292): Änderungswunsch als Ticket im Eingang des Ticketboards. Die Verwaltung ist der Bedienweg,
// das Git-Repo (server/konfig, overrides/pb) bleibt die Quelle – umgesetzt wird per Commit, Staging zuerst.
export default function VorschlagKonfig({ datei, inhalt, overrides }) {
  const [offen, setOffen] = useState(false);
  const [f, setF] = useState({ schluessel: '', neu: '', grund: '' });
  const [busy, setBusy] = useState(false);
  const werte = useMemo(() => {
    const w = {};
    for (const m of String(inhalt || '').matchAll(/^\s*([A-Za-z0-9_.]+)\s*=\s*(.*?)\s*$/gm)) w[m[1]] = m[2];
    return w;
  }, [inhalt]);
  const alt = werte[f.schluessel];
  const ov = (overrides || {})[f.schluessel];
  const senden = async () => {
    setBusy(true);
    try {
      const r = await api.konfigVorschlag({ datei, schluessel: f.schluessel, alt, override: ov, neu: f.neu, grund: f.grund });
      toast(`Vorschlag als Ticket ${r.nr || ''} im Eingang`);
      setF({ schluessel: '', neu: '', grund: '' }); setOffen(false);
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  if (!datei) return null;
  return (
    <div style={{ marginTop: 8 }}>
      {!offen ? (
        <button className="btn btn-secondary btn-sm" onClick={() => setOffen(true)}>Änderung vorschlagen …</button>
      ) : (
        <div style={{ display: 'grid', gap: 8, maxWidth: 640 }}>
          <div className="form-group" style={{ margin: 0 }}>
            <label>Schlüssel in {datei}.conf</label>
            <input list="vk-schluessel" value={f.schluessel} onChange={(e) => setF({ ...f, schluessel: e.target.value.trim() })} placeholder="z. B. Rate.XP.Kill" />
            <datalist id="vk-schluessel">{Object.keys(werte).slice(0, 3000).map((k) => <option key={k} value={k} />)}</datalist>
          </div>
          {f.schluessel && (
            <div className="td-muted mono" style={{ fontSize: 12 }}>
              jetzt in der Datei: {alt ?? '– (nicht vorhanden)'}{ov !== undefined && <> · gilt beim Start (overrides/pb): <strong>{ov}</strong></>}
            </div>
          )}
          <div className="form-group" style={{ margin: 0 }}>
            <label>Gewünschter Wert</label>
            <input value={f.neu} onChange={(e) => setF({ ...f, neu: e.target.value })} />
          </div>
          <div className="form-group" style={{ margin: 0 }}>
            <label>Begründung</label>
            <textarea rows={3} value={f.grund} onChange={(e) => setF({ ...f, grund: e.target.value })} />
          </div>
          <div style={{ display: 'flex', gap: 8 }}>
            <button className="btn btn-primary btn-sm" disabled={busy || !f.schluessel} onClick={senden}>Als Ticket vorschlagen</button>
            <button className="btn btn-ghost btn-sm" onClick={() => setOffen(false)}>Abbrechen</button>
          </div>
        </div>
      )}
    </div>
  );
}
