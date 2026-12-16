// Seite „Login-Nachricht“ (SW-807, früher wp-admin → Website-Pflege → Login-Nachricht).
// Text für das Fenster „Aktuelles“ auf dem Login-Bildschirm und die Charakterauswahl. Daten über /api/wpseite/login-nachricht
// → WordPress sw/v1/vw/login-nachricht (dienste/cms/features/werkstatt.php).
import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 12px', fontSize: 15, color: 'var(--gold)' };

export default function LoginNachrichtPage() {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [titel, setTitel] = useState('');
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);

  const uebernehmen = (j) => { setD(j); setTitel(j.titel || ''); setText(j.text || ''); };
  const laden = useCallback(() => {
    setFehler('');
    api.wpSeite('login-nachricht').then(uebernehmen).catch((e) => setFehler(e.message));
  }, []);
  useEffect(() => { laden(); }, [laden]);

  const speichern = async () => {
    setBusy(true);
    try {
      const j = await api.wpSeite('login-nachricht', 'speichern', 'POST', { titel, text });
      uebernehmen(j);
      toast(j.text_meldung || 'Gespeichert');
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };

  if (fehler) return <div className="page"><div className="alert alert-error">{fehler}</div></div>;
  if (!d) return <div className="page"><p className="loading-text">Lädt …</p></div>;
  const geaendert = titel !== (d.titel || '') || text !== (d.text || '');
  const z = d.rueckblick;

  return (
    <div className="page">
      <div className="page-header">
        <h1 className="page-title">Login-Nachricht</h1>
        <p className="page-sub">
          Das Fenster „Aktuelles“ auf dem Login-Bildschirm und das Nachrichtenfenster bei der Charakterauswahl zeigen drei Teile: zuerst diese Nachricht,
          dann den Tagesrückblick aus der jüngsten Zeitungsausgabe (Azeroth-Build montags bis samstags, Azeroth-Kurier sonntags), zuletzt die neuesten
          Einträge der Werkstatt. Bleibt der Text leer, entfällt der erste Teil. Nur Text – keine Links oder Formatierung; Leerzeile = neuer Absatz.
          Das Fenster ist klein: kurz halten.
        </p>
      </div>

      <div style={box}>
        <h3 style={h3}>Nachricht</h3>
        <div className="form-group">
          <label>Überschrift</label>
          <input type="text" value={titel} maxLength={120} placeholder="Vom Gildenrat" onChange={(e) => setTitel(e.target.value)} />
        </div>
        <div className="form-group">
          <label>Nachricht</label>
          <textarea rows={7} value={text} maxLength={3000} placeholder="Am Samstag ab 20 Uhr: gemeinsamer Zug nach Düsterbruch …" onChange={(e) => setText(e.target.value)} />
        </div>
        <div style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
          <button className="btn btn-primary" disabled={busy || !geaendert} onClick={speichern}>{busy ? 'Speichert …' : 'Speichern'}</button>
          {geaendert && <button className="btn btn-ghost" disabled={busy} onClick={() => { setTitel(d.titel || ''); setText(d.text || ''); }}>Zurücksetzen</button>}
          <span className="td-muted" style={{ fontSize: 12 }}>Login-Bildschirm: beim nächsten Start des Clients. Charakterauswahl: innerhalb von 5 Minuten.</span>
        </div>
      </div>

      <div style={box}>
        <h3 style={h3}>Tagesrückblick</h3>
        <p style={{ margin: 0 }}>
          {z
            ? <>Aktuell aus der Ausgabe vom {z.datum}: <strong>{z.titel}</strong>{z.kurzmeldungen ? ` – ${z.kurzmeldungen} Kurzmeldungen.` : '.'}</>
            : `Noch keine Ausgabe der letzten ${d.rueckblick_tage} Tage – der Teil entfällt, bis der Azeroth-Kurier erscheint.`}
        </p>
        <p className="td-muted" style={{ margin: '10px 0 0', fontSize: 13 }}>
          Vorschau dessen, was der Client lädt:{' '}
          <a href={d.vorschau.login} target="_blank" rel="noreferrer">/serveralert</a> (Login) ·{' '}
          <a href={d.vorschau.charwahl} target="_blank" rel="noreferrer">/charnews</a> (Charakterauswahl)
        </p>
      </div>
    </div>
  );
}
