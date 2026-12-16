// Seite „Discord“ (SW-807, früher wp-admin → Website-Pflege → Discord): Meldungen in einen Discord-Kanal per Webhook.
// Daten über /api/wpseite/discord → WordPress sw/v1/vw/discord (dienste/cms/features/discord.php).
// Die Webhook-Adresse ist ein Geheimnis: WordPress liefert nur „gesetzt“ + die letzten 4 Zeichen; überschrieben wird sie nur,
// wenn hier ein neuer Wert eingegeben wird (oder ausdrücklich „Adresse entfernen“ gewählt ist).
import React, { useState, useEffect, useCallback } from 'react';
import { useNavigate } from 'react-router-dom';
import { api } from '../api.js';
import { toast } from '../toast.js';

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 12px', fontSize: 15, color: 'var(--gold)' };

// grobe Vorschau eines Embeds im Discord-Look
function Vorschau({ label, e }) {
  const ent = (t) => String(t || '').replace(/\*\*(.+?)\*\*|\[(.+?)\]\(.+?\)/g, '$1$2');
  return (
    <div style={{ flex: '1 1 320px', maxWidth: 460 }}>
      <p style={{ margin: '0 0 6px' }}><strong>{label}</strong></p>
      <div style={{ background: '#2b2d31', color: '#dbdee1', borderLeft: `4px solid #${Number(e.color || 0).toString(16).padStart(6, '0')}`, borderRadius: 4, padding: '.7rem .9rem', font: '14px/1.4 sans-serif' }}>
        {e.author?.name && <div style={{ fontSize: 12, fontWeight: 600, marginBottom: '.3rem' }}>{e.author.name}</div>}
        <div style={{ fontWeight: 600, color: '#00a8fc', marginBottom: '.3rem' }}>{e.title || ''}</div>
        {e.description && <div style={{ whiteSpace: 'pre-line' }}>{ent(e.description)}</div>}
        {Array.isArray(e.fields) && e.fields.length > 0 && (
          <div style={{ display: 'flex', flexWrap: 'wrap', gap: '.3rem 1.2rem', marginTop: '.5rem' }}>
            {e.fields.map((f, i) => <div key={i}><div style={{ fontSize: 12, fontWeight: 600 }}>{f.name}</div><div>{f.value}</div></div>)}
          </div>
        )}
        {e.image?.url && <img src={e.image.url} alt="" style={{ maxWidth: '100%', borderRadius: 4, marginTop: '.5rem' }} />}
        <div style={{ fontSize: 11, opacity: 0.7, marginTop: '.5rem' }}>{e.footer?.text || ''}</div>
      </div>
    </div>
  );
}

export default function DiscordPage() {
  const navigate = useNavigate();
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [url, setUrl] = useState('');           // nur ein NEUER Wert; leer = Adresse bleibt
  const [entfernen, setEntfernen] = useState(false);
  const [typen, setTypen] = useState([]);
  const [busy, setBusy] = useState(false);

  const uebernehmen = (j) => {
    setD(j); setUrl(''); setEntfernen(false);
    setTypen(j.typen.filter((t) => t.an).map((t) => t.key));
  };
  const laden = useCallback(() => {
    setFehler('');
    api.wpSeite('discord').then(uebernehmen).catch((e) => setFehler(e.message));
  }, []);
  useEffect(() => { laden(); }, [laden]);

  const speichern = async () => {
    setBusy(true);
    try {
      const j = await api.wpSeite('discord', 'speichern', 'POST', { url: entfernen ? '' : url.trim(), url_loeschen: entfernen, typen });
      uebernehmen(j);
      toast(j.text_meldung || 'Gespeichert');
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const test = async () => {
    setBusy(true);
    try {
      const j = await api.wpSeite('discord', 'test', 'POST', {});
      setD(j);
      toast(j.text_meldung || 'Testmeldung gesendet');
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const schalte = (k) => setTypen((t) => (t.includes(k) ? t.filter((x) => x !== k) : [...t, k]));

  if (fehler) return <div className="page"><div className="alert alert-error">{fehler}</div></div>;
  if (!d) return <div className="page"><p className="loading-text">Lädt …</p></div>;
  const alteTypen = d.typen.filter((t) => t.an).map((t) => t.key);
  const geaendert = url.trim() !== '' || entfernen || typen.length !== alteTypen.length || typen.some((k) => !alteTypen.includes(k));

  return (
    <div className="page">
      <div className="page-header">
        <h1 className="page-title">Discord-Meldungen</h1>
        <p className="page-sub">
          Silberwacht meldet ausgewählte Ereignisse automatisch in einen Discord-Kanal. Im Kanal: <em>Kanal bearbeiten → Integrationen → Webhooks →
          Neuer Webhook → Webhook-URL kopieren</em>.
        </p>
      </div>

      {d.schalter !== 'an' && (
        <div className="alert" style={{ marginBottom: 16 }}>
          Der Schalter steht auf <strong>{d.schalter}</strong>: Automatische Meldungen gehen erst raus, wenn du ihn unter{' '}
          <a href="schalter" onClick={(e) => { e.preventDefault(); navigate('/schalter'); }}>Schalter &amp; Baumeister</a> auf <strong>an</strong> stellst. Der Testknopf geht immer.
        </div>
      )}

      <div style={box}>
        <h3 style={h3}>Webhook-Adresse</h3>
        <p style={{ margin: '0 0 10px' }}>
          {d.url_gesetzt
            ? <><span className={`badge ${d.url_gueltig ? 'badge-green' : 'badge-warn'}`}>gesetzt</span> endet auf <span className="mono">…{d.url_ende}</span>{d.url_gueltig ? '' : ' (keine gültige Discord-Adresse)'}</>
            : <><span className="badge badge-dim">nicht gesetzt</span> Es wird nichts gesendet.</>}
        </p>
        <div className="form-group">
          <label>{d.url_gesetzt ? 'Neue Adresse (leer lassen = unverändert)' : 'Adresse'}</label>
          <input type="password" value={url} disabled={entfernen} autoComplete="off" placeholder="https://discord.com/api/webhooks/…"
            onChange={(e) => setUrl(e.target.value)} />
          <span className="td-muted" style={{ fontSize: 12 }}>Die Adresse ist geheim – wer sie kennt, kann in den Kanal schreiben. Sie wird hier nie angezeigt.</span>
        </div>
        {d.url_gesetzt && (
          <label className="td-muted" style={{ fontSize: 13, display: 'flex', gap: 6, alignItems: 'center', cursor: 'pointer', marginBottom: 6 }}>
            <input type="checkbox" checked={entfernen} onChange={(e) => setEntfernen(e.target.checked)} /> Adresse entfernen (danach wird nichts mehr gesendet)
          </label>
        )}
      </div>

      <div style={box}>
        <h3 style={h3}>Melden</h3>
        {d.typen.map((t) => (
          <label key={t.key} style={{ display: 'flex', gap: 8, alignItems: 'center', margin: '4px 0', cursor: 'pointer' }}>
            <input type="checkbox" checked={typen.includes(t.key)} onChange={() => schalte(t.key)} /> {t.label}
          </label>
        ))}
        <p className="td-muted" style={{ margin: '10px 0 0', fontSize: 13 }}>Echte Spieler erscheinen nie mit Namen – nur Bots.</p>
      </div>

      <div style={{ display: 'flex', gap: 10, alignItems: 'center', marginBottom: 16, flexWrap: 'wrap' }}>
        <button className="btn btn-primary" disabled={busy || !geaendert} onClick={speichern}>{busy ? 'Arbeitet …' : 'Speichern'}</button>
        <button className="btn btn-ghost" disabled={busy || !d.url_gueltig || geaendert} onClick={test}
          title={geaendert ? 'Erst speichern' : 'Schickt eine echte Nachricht in den Discord-Kanal'}>Testmeldung senden</button>
      </div>

      <div style={box}>
        <h3 style={h3}>Verlauf</h3>
        {d.verlauf.length
          ? <ul style={{ margin: 0, paddingLeft: 18 }}>{d.verlauf.map((l, i) => <li key={i}>{l}</li>)}</ul>
          : <p className="td-muted" style={{ margin: 0 }}>Noch nichts gesendet.</p>}
      </div>

      <div style={box}>
        <h3 style={h3}>So sehen die Meldungen aus</h3>
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '1rem' }}>
          {d.proben.map((p) => <Vorschau key={p.label} label={p.label} e={p.embed} />)}
        </div>
      </div>
    </div>
  );
}
