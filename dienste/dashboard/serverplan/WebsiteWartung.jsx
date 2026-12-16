// Website-Wartung: eigene Seite (WebsiteWartungPage) – Backend: routes/wartung.js → Auftrag → werkzeuge/sw-wartung.sh
import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

const DAUER = [15, 30, 60, 120, 240];
const uhr = (s) => new Date(s * 1000).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });

export default function WebsiteWartungSection() {
  const [d, setD] = useState(null);
  const [min, setMin] = useState(30);
  const [grund, setGrund] = useState('');
  const [frage, setFrage] = useState(null);   // Rückfrage vor CMS anhalten
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    try { setD(await api.getWartung()); } catch (e) { setD({ fehler: e.message }); }
  }, []);
  useEffect(() => { load(); }, [load]);
  // solange ein Auftrag wartet oder läuft, alle 3 s nachsehen, sonst alle 20 s
  useEffect(() => {
    const t = setInterval(load, d?.aktiv ? 3000 : 20000);
    return () => clearInterval(t);
  }, [load, d?.aktiv]);

  const los = async (aktion, msg, extra = {}) => {
    setBusy(true);
    try { await api.wartungAktion({ aktion, ...extra }); toast(msg); await load(); }
    catch (e) { toast(e.message, 'error'); }
    finally { setBusy(false); setFrage(null); }
  };

  if (!d) return <div className="tools-section"><h3 className="tools-section-title">Website-Wartung</h3><p className="td-muted">Lädt …</p></div>;
  if (d.fehler) return <div className="tools-section"><h3 className="tools-section-title">Website-Wartung</h3><p className="td-muted">{d.fehler}</p></div>;

  const an = !!d.modus;
  const gesperrt = busy || !!d.aktiv || !d.bereit;
  const letzter = d.auftraege?.[0];

  return (
    <div className="tools-section">
      <h3 className="tools-section-title">Website-Wartung</h3>
      <p className="tools-section-sub">
        Im Wartungsmodus sehen Besucher und normale Spieler die Wartungsseite mit Grund und voraussichtlicher Rückkehr.
        Website-Admins und GMs kommen weiter auf die Website (vorher dort anmelden), Anmeldung und diese Verwaltung bleiben
        immer erreichbar. Wird das CMS angehalten, sehen alle die Wartungsseite – die Verwaltung bleibt dann über ihren
        eigenen Login offen.
      </p>

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', marginBottom: 14 }}>
        <span className={`badge ${an ? 'badge-warn' : 'badge-success'}`}>
          {an ? `Wartungsmodus an${d.modus.bis ? ` bis ${uhr(d.modus.bis)} Uhr` : ''}` : 'Website offen'}
        </span>
        <span className={`badge ${d.cms_laeuft ? 'badge-success' : 'badge-danger'}`}>{d.cms_laeuft ? 'CMS läuft' : 'CMS angehalten'}</span>
        {d.stand?.grund && <span className="td-muted" style={{ fontSize: 13 }}>Grund: {d.stand.grund}</span>}
        {!d.bereit && <span className="badge badge-danger">Auftragsordner nicht beschreibbar</span>}
      </div>

      {!an ? (
        <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'flex-end', marginBottom: 14 }}>
          <div className="form-group" style={{ margin: 0 }}>
            <label className="form-label">Dauer</label>
            <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
              {DAUER.map((m) => (
                <button key={m} className={`btn btn-sm ${min === m ? 'btn-warning' : 'btn-secondary'}`} onClick={() => setMin(m)}>
                  {m < 60 ? `${m} min` : `${m / 60} Std.`}
                </button>
              ))}
              <input type="number" min="1" max="1440" value={min} style={{ width: 80 }}
                onChange={(e) => setMin(Math.max(1, Math.min(1440, parseInt(e.target.value, 10) || 1)))} />
            </div>
          </div>
          <div className="form-group" style={{ margin: 0, flex: '1 1 320px' }}>
            <label className="form-label">Grund für Besucher (ein Satz, nichts Technisches)</label>
            <input type="text" maxLength={200} value={grund} placeholder="z. B. Neue Funktionen für die Börse werden eingespielt"
              onChange={(e) => setGrund(e.target.value)} style={{ width: '100%' }} />
          </div>
          <button className="btn btn-warning" disabled={gesperrt}
            onClick={() => los('an', 'Wartungsmodus wird eingeschaltet', { minuten: min, grund })}>Wartungsmodus an</button>
        </div>
      ) : (
        <div style={{ marginBottom: 14 }}>
          <button className="btn btn-success" disabled={gesperrt}
            onClick={() => los('aus', 'Wartungsmodus wird ausgeschaltet')}>Wartungsmodus aus</button>
          <span className="td-muted" style={{ marginLeft: 10, fontSize: 13 }}>Startet ein angehaltenes CMS automatisch wieder.</span>
        </div>
      )}

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        {d.cms_laeuft ? (
          <>
            <button className="btn btn-secondary" disabled={gesperrt} onClick={() => los('cms-neustart', 'CMS wird neu gestartet')}>CMS neu starten</button>
            <button className="btn btn-danger" disabled={gesperrt} onClick={() => setFrage('stopp')}>CMS anhalten …</button>
          </>
        ) : (
          <button className="btn btn-primary" disabled={gesperrt} onClick={() => los('cms-start', 'CMS wird gestartet')}>CMS starten</button>
        )}
        <button className="btn btn-ghost" onClick={load}>Neu laden</button>
      </div>

      {frage === 'stopp' && (
        <div style={{ marginTop: 12, padding: 12, border: '1px solid var(--red, #e5484d)', borderRadius: 8 }}>
          <p style={{ margin: '0 0 8px' }}>
            WordPress ganz anhalten? Alle – auch Admins – sehen dann nur noch die Wartungsseite, Anmeldungen, Shop, Kurier und
            Registrierung stehen still. Diese Verwaltung bleibt erreichbar (eigener Login), von hier aus geht es wieder an.
          </p>
          <button className="btn btn-danger btn-sm" disabled={gesperrt} onClick={() => los('cms-stopp', 'CMS wird angehalten')}>Ja, CMS anhalten</button>
          <button className="btn btn-ghost btn-sm" style={{ marginLeft: 8 }} onClick={() => setFrage(null)}>Abbrechen</button>
        </div>
      )}

      {letzter && (
        <p className="td-muted" style={{ fontSize: 12, marginTop: 12, marginBottom: 0 }}>
          Letzter Auftrag: {letzter.titel} – {{ wartet: 'wartet auf den Auftragsläufer …', laeuft: 'läuft …', fertig: 'erledigt', fehler: 'FEHLER' }[letzter.zustand] || letzter.zustand}
          {letzter.nutzer && ` (${letzter.nutzer})`}
          {letzter.log && <pre style={{ whiteSpace: 'pre-wrap', fontSize: 11, marginTop: 6 }}>{letzter.log}</pre>}
        </p>
      )}
    </div>
  );
}

// Eigene Seite „Website-Wartung“ (Gruppe Betrieb); bis 21.11.2026 ein Abschnitt der Server-Steuerung
export function WebsiteWartungPage() {
  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Website-Wartung</h2>
          <p className="page-sub">Wartungsmodus für Besucher, CMS anhalten und starten</p>
        </div>
      </div>
      <WebsiteWartungSection />
    </div>
  );
}
