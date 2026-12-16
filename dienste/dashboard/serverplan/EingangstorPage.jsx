// Seite "Eingangstor" (SW-807): Losungswörter für das Tor vor der Website, an/aus, Nutzungszahlen.
// Früher wp-admin → Website-Pflege → Eingangstor. Daten aus WordPress (dienste/cms/sw-tor.php), REST sw/v1/vw/eingangstor
// über /api/wpseite/eingangstor. Das Geheimnis für Hetzner wird hier nie angezeigt; die Losungswörter selbst darf die Spielleitung sehen.
import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 12px', fontSize: 15, color: 'var(--gold)' };
const zahl = (n) => Number(n || 0).toLocaleString('de-DE');
const tag = (ts) => (ts ? new Date(ts * 1000).toLocaleDateString('de-DE') : '–');
const tagStr = (s) => (s ? new Date(`${s}T12:00:00`).toLocaleDateString('de-DE') : 'unbegrenzt');
const zeit = (ts) => (ts ? new Date(ts * 1000).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : 'noch nie');
const FARBE = { rot: 'var(--red, #c0392b)', gelb: '#b8860b', gruen: 'var(--green, #3c8a3e)' };
const r = { textAlign: 'right' };

export default function EingangstorPage() {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState({ wort: '', notiz: '', art: 'voll', bis: '' });

  const laden = useCallback(async () => {
    try { setD(await api.wpSeite('eingangstor')); setFehler(''); } catch (e) { setFehler(e.message); }
  }, []);
  useEffect(() => { laden(); }, [laden]);

  const senden = async (pfad, daten, nachher) => {
    setBusy(true);
    try {
      const j = await api.wpSeite('eingangstor', pfad, 'POST', daten);
      setD(j); toast(j.meldung || 'Gespeichert'); if (nachher) nachher();
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };

  const schalten = (an) => {
    if (!an && !window.confirm('Tor ausschalten? Die Website ist dann für alle von außen offen.')) return;
    senden('schalter', { aktiv: an });
  };
  const entfernen = (w) => {
    if (window.confirm(`Losungswort „${w.wort}“ wirklich entfernen?`)) senden('weg', { nr: w.nr });
  };
  const anlegen = (e) => {
    e.preventDefault();
    senden('neu', form, () => setForm({ wort: '', notiz: '', art: 'voll', bis: '' }));
  };

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Eingangstor</h2>
          <p className="page-sub">Losungswörter für das Tor vor der Website</p>
        </div>
        <button className="btn btn-secondary" onClick={laden}>Aktualisieren</button>
      </div>
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {!d && !fehler && <div className="loading-text">Lade …</div>}

      {d && (
        <>
          <div style={box}>
            <p style={{ marginTop: 0 }}>
              Von außen (über die öffentliche Domain) sieht man die Website erst nach Eingabe eines Losungsworts; der Browser bleibt dann ein Jahr freigeschaltet.
              Spiel-Client, Launcher, Streaming und Downloads gehen am Tor vorbei. Im Heimnetz gibt es kein Tor.
              Groß-/Kleinschreibung, Leerzeichen und Satzzeichen spielen beim Eingeben keine Rolle, „ü“ und „ue“ gelten gleich.
            </p>
            <p style={{ color: FARBE[d.status.farbe], fontWeight: 600 }}>{d.status.text}</p>
            <div style={{ display: 'flex', gap: 12, alignItems: 'center' }}>
              <span className={`badge ${d.aktiv ? 'badge-green' : 'badge-warn'}`}>Tor ist {d.aktiv ? 'an' : 'aus'}</span>
              <button className={`btn btn-xs ${d.aktiv ? 'btn-ghost' : 'btn-primary'}`} disabled={busy} onClick={() => schalten(!d.aktiv)}>
                {d.aktiv ? 'Ausschalten' : 'Einschalten'}
              </button>
            </div>
          </div>

          <div style={box}>
            <h3 style={h3}>Losungswörter</h3>
            <div className="table-wrap">
              <table className="data-table">
                <thead><tr>
                  <th>Losungswort</th><th>Zugang</th><th>Für wen / Notiz</th><th>Seit</th><th>Gültig bis</th>
                  <th style={r} title="Browser, die mit diesem Wort eingetreten sind">Eintritte</th><th style={r}>Seitenaufrufe</th>
                  <th style={r} title="Eintritte / Seitenaufrufe der letzten 7 Tage">7 Tage</th><th style={r}>Konten</th><th>Zuletzt benutzt</th><th />
                </tr></thead>
                <tbody>
                  {d.woerter.length ? d.woerter.map((w) => (
                    <tr key={w.nr} style={w.abgelaufen ? { opacity: 0.55 } : undefined}>
                      <td><span className="mono">{w.wort}</span></td>
                      <td>{w.art === 'gast' ? 'Gast – ohne Registrierung' : 'voll'}</td>
                      <td>{w.notiz}</td><td>{tag(w.seit)}</td>
                      <td>{tagStr(w.bis)}{w.abgelaufen ? ' – abgelaufen' : ''}</td>
                      <td style={r}>{zahl(w.eintritte)}</td><td style={r}>{zahl(w.aufrufe)}</td>
                      <td style={r}>{zahl(w.eintritte7)} / {zahl(w.aufrufe7)}</td><td style={r}>{zahl(w.konten)}</td>
                      <td>{zeit(w.zuletzt)}</td>
                      <td style={r}><button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => entfernen(w)}>Entfernen</button></td>
                    </tr>
                  )) : <tr><td colSpan={11} className="td-muted">Noch keins.</td></tr>}
                </tbody>
              </table>
            </div>
            <p className="td-muted" style={{ fontSize: 12, marginBottom: 0 }}>
              Gezählt wird seit dem Einbau der Zählung, nur bei Besuchen von außen durchs Tor. Ein Eintritt ist ein Browser, der das Wort zum ersten Mal mitbringt;
              Konten sind Registrierungen aus so einem Browser. Zahlen entfernter Wörter bleiben gespeichert und erscheinen wieder, wenn man dasselbe Wort neu anlegt.
            </p>
          </div>

          <form style={box} onSubmit={anlegen}>
            <h3 style={h3}>Neues Losungswort</h3>
            <div style={{ display: 'grid', gridTemplateColumns: '180px 1fr', gap: 12, maxWidth: 720, alignItems: 'center' }}>
              <label htmlFor="tor-wort">Losungswort</label>
              <div>
                <input id="tor-wort" type="text" autoComplete="off" required value={form.wort} onChange={(e) => setForm({ ...form, wort: e.target.value })} style={{ width: '100%' }} />
                <div className="td-muted" style={{ fontSize: 12 }}>Mindestens 8 Buchstaben oder Ziffern. Am besten ein Satz ohne Leerzeichen, den man sich merken kann.</div>
              </div>
              <label htmlFor="tor-notiz">Für wen / Notiz</label>
              <input id="tor-notiz" type="text" placeholder="z. B. Gildenfreunde, Familie" value={form.notiz} onChange={(e) => setForm({ ...form, notiz: e.target.value })} />
              <span>Zugang</span>
              <div>
                <label><input type="radio" name="art" checked={form.art === 'voll'} onChange={() => setForm({ ...form, art: 'voll' })} /> Voll – umsehen und Konto anlegen</label><br />
                <label><input type="radio" name="art" checked={form.art === 'gast'} onChange={() => setForm({ ...form, art: 'gast' })} /> Gast – nur umsehen, keine Registrierung</label>
              </div>
              <label htmlFor="tor-bis">Gültig bis</label>
              <div>
                <input id="tor-bis" type="date" min={d.heute} value={form.bis} onChange={(e) => setForm({ ...form, bis: e.target.value })} />
                <div className="td-muted" style={{ fontSize: 12 }}>Leer = unbegrenzt. Nach diesem Tag lässt das Tor das Wort nicht mehr durch.</div>
              </div>
            </div>
            <p style={{ marginBottom: 0 }}><button className="btn btn-primary" type="submit" disabled={busy || !form.wort.trim()}>Losungswort anlegen</button></p>
          </form>
        </>
      )}
    </div>
  );
}
