// Seite „Client-Download“ (SW-807, früher wp-admin → Einstellungen → Client-Download).
// Die Links zu den Client-Dateien (Gameyfin) je Plattform und ein Hinweis; die Website-Seite /client/ zeigt sie angemeldeten Spielern.
// Daten über /api/wpseite/client-download → WordPress sw/v1/vw/client-download (dienste/cms/sw-download.php).
import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 12px', fontSize: 15, color: 'var(--gold)' };

export default function ClientDownloadPage() {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [urls, setUrls] = useState({});
  const [hinweis, setHinweis] = useState('');
  const [busy, setBusy] = useState(false);

  const uebernehmen = (j) => {
    setD(j);
    setUrls(Object.fromEntries(j.ziele.map((z) => [z.key, z.url])));
    setHinweis(j.hinweis || '');
  };
  const laden = useCallback(() => {
    setFehler('');
    api.wpSeite('client-download').then(uebernehmen).catch((e) => setFehler(e.message));
  }, []);
  useEffect(() => { laden(); }, [laden]);

  const speichern = async () => {
    setBusy(true);
    try {
      const j = await api.wpSeite('client-download', 'speichern', 'POST', { urls, hinweis });
      uebernehmen(j);
      toast(j.text_meldung || 'Gespeichert');
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };

  if (fehler) return <div className="page"><div className="alert alert-error">{fehler}</div></div>;
  if (!d) return <div className="page"><p className="loading-text">Lädt …</p></div>;
  const geaendert = hinweis !== (d.hinweis || '') || d.ziele.some((z) => (urls[z.key] || '') !== z.url);

  return (
    <div className="page">
      <div className="page-header">
        <h1 className="page-title">Client-Download</h1>
        <p className="page-sub">
          Links zu den Client-Dateien (z. B. Gameyfin). Leer = „Bald verfügbar“. Die Seite liegt unter{' '}
          <a href={d.seite} target="_blank" rel="noreferrer">/client/</a> und zeigt die Buttons nur angemeldeten Spielern.
        </p>
      </div>

      <div style={box}>
        <h3 style={h3}>Download-Adressen</h3>
        {d.ziele.map((z) => (
          <div className="form-group" key={z.key}>
            <label>{z.label}-URL</label>
            <input type="url" value={urls[z.key] || ''} placeholder="https://gameyfin.example/download/…" autoComplete="off"
              onChange={(e) => setUrls({ ...urls, [z.key]: e.target.value })} />
          </div>
        ))}
        <div className="form-group">
          <label>Hinweis (optional)</label>
          <input type="text" value={hinweis} maxLength={200} placeholder="z. B. Version & Größe" onChange={(e) => setHinweis(e.target.value)} />
        </div>
        <div style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
          <button className="btn btn-primary" disabled={busy || !geaendert} onClick={speichern}>{busy ? 'Speichert …' : 'Speichern'}</button>
          {geaendert && <button className="btn btn-ghost" disabled={busy} onClick={() => uebernehmen(d)}>Zurücksetzen</button>}
        </div>
      </div>
    </div>
  );
}
