import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

// Sicherungen: Tabula rasa (Nullpunkte) und nächtliche Sicherung. Ausgeführt wird auf dem Host
// (werkzeuge/sw-tabularasa.sh über systemd sw-tabularasa.path) – hier wird nur beauftragt und angezeigt.

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 4px', fontSize: 15, color: 'var(--gold)' };
const hint = { fontSize: 13, marginBottom: 12, maxWidth: 720 };
const row = { display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'flex-end' };
const chk = { display: 'flex', gap: 6, alignItems: 'flex-start', fontSize: 13, cursor: 'pointer', margin: '6px 0' };
const ZUSTAND = { wartet: ['badge-info', 'wartet'], laeuft: ['badge-warn', 'läuft'], fertig: ['badge-green', 'fertig'], fehler: ['badge-red', 'Fehler'], abgebrochen: ['badge-dim', 'abgebrochen'] };

function zeit(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  if (isNaN(d)) return iso;
  return d.toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}
function Opt({ value, checked, onChange, children }) {
  return (
    <label style={chk}>
      <input type="checkbox" checked={checked} onChange={(e) => onChange(value, e.target.checked)} style={{ marginTop: 3 }} />
      <span>{children}</span>
    </label>
  );
}

// ── laufender Auftrag ─────────────────────────────────────────────────────────
function Live({ a, befehle, plan }) {
  const [log, setLog] = useState(false);
  const p = a.phase;
  const pct = p ? Math.max(3, Math.round(((p[0] - 1) / p[1]) * 100 + 50 / p[1])) : null;
  return (
    <div style={{ ...box, borderColor: 'var(--warn)' }}>
      <h3 style={h3}>{befehle[a.befehl] || a.befehl}{a.name && ` „${a.name}“`} – {a.zustand === 'wartet' ? 'wartet auf den Server' : 'läuft'}</h3>
      <div className="td-muted" style={hint}>
        {a.zustand === 'wartet'
          ? 'Dauert das länger als eine Minute, läuft sw-tabularasa.path auf dem Server nicht.'
          : `Seit ${zeit(a.begonnen)}, von ${a.nutzer || '?'}. Beim Zurücksetzen und bei Stunde null ist die Verwaltung zwischendurch kurz weg – die Seite holt sich den Stand danach wieder.`}
      </div>
      {p && (
        <>
          <div style={{ background: 'var(--surface2)', borderRadius: 4, height: 12, overflow: 'hidden', maxWidth: 640, margin: '4px 0 6px' }}>
            <div style={{ background: 'var(--gold)', height: '100%', width: `${pct}%`, transition: 'width .5s' }} />
          </div>
          <div style={{ fontSize: 13, marginBottom: 6 }}><strong>Phase {p[0]} von {p[1]}</strong>{plan[a.befehl]?.[p[0] - 1] && ` – ${plan[a.befehl][p[0] - 1]}`}</div>
        </>
      )}
      {a.detail && <div className="td-muted mono" style={{ fontSize: 12, marginBottom: 6 }}>{a.detail}</div>}
      {a.schritte?.length > 0 && (
        <div style={{ fontSize: 12, lineHeight: 1.6 }}>
          {a.schritte.slice(-8).map((s, i) => <div key={i}><span className="td-muted">{s.zeit}</span> {s.text}</div>)}
        </div>
      )}
      <button className="btn btn-ghost btn-xs" style={{ marginTop: 8 }} onClick={() => setLog(!log)}>{log ? 'Log ausblenden' : 'Log anzeigen'}</button>
      {log && <pre className="mono" style={{ fontSize: 11, maxHeight: 280, overflow: 'auto', whiteSpace: 'pre-wrap', marginTop: 8 }}>{a.log || '(noch leer)'}</pre>}
    </div>
  );
}

// ── Nächtliche Sicherung ──────────────────────────────────────────────────────
function Nacht({ nacht, reload }) {
  const [f, setF] = useState({ zeit: nacht.sicherung_zeit, behalten: nacht.sicherung_behalten });
  const [busy, setBusy] = useState(false);
  useEffect(() => { setF({ zeit: nacht.sicherung_zeit, behalten: nacht.sicherung_behalten }); }, [nacht.sicherung_zeit, nacht.sicherung_behalten]);
  const an = nacht.sicherung_an !== '0';
  const geaendert = f.zeit !== nacht.sicherung_zeit || String(f.behalten) !== nacht.sicherung_behalten;
  const send = async (data, msg) => {
    setBusy(true);
    try { await api.updateSicherungNacht(data); toast(msg); await reload(); } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  return (
    <div style={box}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' }}>
        <div>
          <h3 style={h3}>Nächtliche Sicherung</h3>
          <div className="td-muted" style={hint}>
            Jede Nacht ein Nullpunkt <span className="mono">nacht-JJJJMMTT</span> im laufenden Betrieb (keine Unterbrechung):
            alle Datenbanken, WordPress-Dateien, Begleiter-Schlüssel und Karten. Ältere Nachtsicherungen werden gelöscht,
            von Hand angelegte Nullpunkte nie. Zurückspielen wie jeden Nullpunkt unten.
          </div>
        </div>
        <label style={{ display: 'flex', alignItems: 'center', gap: 8, cursor: 'pointer', fontWeight: 600 }}>
          <input type="checkbox" checked={an} disabled={busy}
            onChange={() => send({ an: !an }, an ? 'Nächtliche Sicherung ausgeschaltet' : 'Nächtliche Sicherung eingeschaltet')} />
          <span className={`badge ${an ? 'badge-green' : 'badge-dim'}`}>{an ? 'Aktiv' : 'Aus'}</span>
        </label>
      </div>
      <div style={{ ...row, opacity: an ? 1 : 0.6 }}>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Uhrzeit</label>
          <input type="time" style={{ colorScheme: 'dark' }} value={f.zeit} onChange={(e) => setF({ ...f, zeit: e.target.value })} />
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Aufheben (Nächte)</label>
          <input type="number" min="1" max="60" style={{ width: 90 }} value={f.behalten} onChange={(e) => setF({ ...f, behalten: e.target.value })} />
        </div>
        <button className="btn btn-primary btn-sm" disabled={!geaendert || busy} onClick={() => send(f, 'Gespeichert')}>Speichern</button>
        <span className="td-muted" style={{ fontSize: 13 }}>Zuletzt: {nacht.sicherung_letzte || 'noch nie'}</span>
      </div>
    </div>
  );
}

// ── Werkzustand (SW-507): Freischalten (1 Std.) → Passwort + Realm-Name → 10 Min. Bedenkzeit mit Abbruch ─────
function Werkzustand({ wz, np, aktiv, gesperrt, reload }) {
  const leer = { admin: '', wpAdmin: 'admin', phase: '1_19', nullpunkteLoeschen: false, nurPool: false, passwort: '', bestaetigung: '' };
  const [f, setF] = useState(leer);
  const [busy, setBusy] = useState(false);
  const [jetzt, setJetzt] = useState(Math.floor(Date.now() / 1000));
  useEffect(() => { const t = setInterval(() => setJetzt(Math.floor(Date.now() / 1000)), 1000); return () => clearInterval(t); }, []);
  useEffect(() => { if (!f.admin && wz.gm.length) setF((x) => ({ ...x, admin: wz.gm.includes('ADM') ? 'ADM' : wz.gm[0] })); }, [wz.gm.join(',')]);
  const rest = Math.max(0, wz.freiBis - jetzt);
  const frei = rest > 0;
  const laeuft = aktiv?.befehl === 'werkzustand';
  const run = async (fn, msg) => {
    setBusy(true);
    try { await fn(); if (msg) toast(msg); await reload(); return true; } catch (e) { toast(e.message, 'error'); await reload(); return false; } finally { setBusy(false); }
  };
  const set = (k) => (e) => setF({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value });
  const alte = np.filter((r) => !r.name.startsWith('vor-werkzustand-'));
  const rot = { ...box, borderColor: 'var(--red, #e05c5c)', borderWidth: 2 };

  if (laeuft) {
    return (
      <div style={rot}>
        <h3 style={h3}>Werkzustand läuft</h3>
        <div style={hint}>
          In den ersten {wz.bedenkzeitMin} Minuten (Bedenkzeit) lässt er sich noch abbrechen, dann passiert nichts. Danach ist Abbrechen
          wirkungslos – zurück geht es dann nur über den Nullpunkt <span className="mono">vor-werkzustand-…</span>.
        </div>
        <button className="btn btn-danger btn-sm" disabled={busy}
          onClick={() => run(() => api.werkzustandAbbrechen(), 'Abbruch angefordert – der Server reagiert binnen 5 Sekunden')}>
          Werkzustand abbrechen
        </button>
      </div>
    );
  }
  return (
    <div style={rot}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' }}>
        <div>
          <h3 style={h3}>Werkzustand – Server auf Tag 1</h3>
          <div className="td-muted" style={hint}>
            Setzt Spiel und Website auf den Auslieferungszustand: alle Konten außer einem Admin (ohne Charaktere), Spieler hinter den Bots,
            Ehrenhalle, Arbeitsbrett, Meldungen, Kosten, Beiträge und Weltlog sind danach weg. Vorher wird <span className="mono">vor-werkzustand-…</span> gesichert
            und das Arbeitsbrett als Datei abgelegt.
          </div>
        </div>
        <span className={`badge ${frei ? 'badge-warn' : 'badge-dim'}`} style={{ alignSelf: 'flex-start' }}>
          {frei ? `freigeschaltet · noch ${Math.floor(rest / 60)}:${String(rest % 60).padStart(2, '0')}` : 'gesperrt'}
        </span>
      </div>
      {!wz.moeglich && <div className="alert alert-error">JWT_SECRET der Verwaltung fehlt oder ist zu schwach – ohne ihn kann der Auftrag nicht signiert werden.</div>}
      {!frei ? (
        <>
          <div className="td-muted" style={hint}>
            Sicherheitsstufen: 1. freischalten (gilt eine Stunde, einmal auslösbar) · 2. eigenes Spielkonto-Passwort und Realm-Namen eingeben ·
            3. {wz.bedenkzeitMin} Minuten Bedenkzeit mit Ansage im Spiel, in denen jeder GM abbrechen kann.
          </div>
          <button className="btn btn-danger btn-sm" disabled={busy || gesperrt || !wz.moeglich}
            onClick={() => run(() => api.werkzustandFreischalten(true), 'Werkzustand für eine Stunde freigeschaltet')}>
            Freischalten (1 Stunde)
          </button>
        </>
      ) : (
        <>
          <div style={row}>
            <div className="form-group" style={{ margin: 0 }}><label>Spielkonto, das als Admin bleibt</label>
              <select value={f.admin} onChange={set('admin')}>{wz.gm.map((g) => <option key={g} value={g}>{g}</option>)}</select>
            </div>
            <div className="form-group" style={{ margin: 0 }}><label>Website-Admin, der bleibt</label>
              <input type="text" value={f.wpAdmin} onChange={set('wpAdmin')} style={{ width: 140 }} />
            </div>
            <div className="form-group" style={{ margin: 0 }}><label>Startphase</label>
              <input type="text" value={f.phase} onChange={set('phase')} style={{ width: 80 }} />
            </div>
          </div>
          <label style={chk}><input type="checkbox" checked={f.nullpunkteLoeschen} onChange={set('nullpunkteLoeschen')} style={{ marginTop: 3 }} />
            <span>Ältere Nullpunkte löschen ({alte.length} Stück) – es bleibt nur <span className="mono">vor-werkzustand-…</span> als Rückweg</span></label>
          <label style={chk}><input type="checkbox" checked={f.nurPool} onChange={set('nurPool')} style={{ marginTop: 3 }} />
            <span>Ohne OpenRouter – nur Karten aus dem Kartenpool</span></label>
          <div style={row}>
            <div className="form-group" style={{ margin: 0 }}><label>Passwort deines Spielkontos</label>
              <input type="password" autoComplete="current-password" value={f.passwort} onChange={set('passwort')} />
            </div>
            <div className="form-group" style={{ margin: 0 }}><label>Zur Bestätigung den Realm-Namen <span className="mono">{wz.realm}</span> eintippen</label>
              <input type="text" autoComplete="off" value={f.bestaetigung} onChange={set('bestaetigung')} />
            </div>
          </div>
          <div style={{ display: 'flex', gap: 8, marginTop: 12 }}>
            <button className="btn btn-danger btn-sm"
              disabled={busy || gesperrt || !f.admin || !f.passwort || f.bestaetigung.trim().toLowerCase() !== wz.realm.toLowerCase()}
              onClick={async () => { if (await run(() => api.werkzustandStarten(f), `Werkzustand beauftragt – ${wz.bedenkzeitMin} Minuten Bedenkzeit laufen`)) setF(leer); else setF((x) => ({ ...x, passwort: '' })); }}>
              Werkzustand auslösen ({wz.bedenkzeitMin} Min. Bedenkzeit)
            </button>
            <button className="btn btn-secondary btn-sm" disabled={busy}
              onClick={() => run(() => api.werkzustandFreischalten(false), 'Werkzustand wieder gesperrt')}>Sperren</button>
          </div>
        </>
      )}
    </div>
  );
}

// ── Seite ─────────────────────────────────────────────────────────────────────
export default function SicherungenPage() {
  const [d, setD] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [sichern, setSichern] = useState({ name: '', opt: [] });
  const [zurueck, setZurueck] = useState({ name: '', best: '', opt: ['ohne-welt'] });
  const [sn, setSn] = useState({ name: 'stunde-null', best: '', opt: [] });
  const [loeschen, setLoeschen] = useState(null);
  const [loeschBest, setLoeschBest] = useState('');

  const load = useCallback(async () => {
    try { setD(await api.getSicherungen()); setError(''); }
    catch (e) { setError(`Verwaltung nicht erreichbar (${e.message}) – läuft gerade ein Zurücksetzen? Die Seite versucht es weiter.`); }
  }, []);
  useEffect(() => {
    load();
    const t = setInterval(load, d?.aktiv ? 5000 : 30000);
    return () => clearInterval(t);
  }, [load, !!d?.aktiv]);

  const auftrag = async (body, msg) => {
    setBusy(true);
    try { await api.createSicherungAuftrag(body); toast(msg); await load(); return true; }
    catch (e) { toast(e.message, 'error'); return false; } finally { setBusy(false); }
  };
  const toggle = (setter) => (v, on) => setter((s) => ({ ...s, opt: on ? [...s.opt, v] : s.opt.filter((x) => x !== v) }));

  if (!d) return <div className="page"><h2 className="page-title">Sicherungen</h2>{error ? <div className="alert alert-error">{error}</div> : <div className="loading-text">Lade…</div>}</div>;

  const gesperrt = busy || !!d.aktiv || !d.bereit;
  const rows = d.liste.rows;

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Sicherungen</h2>
          <p className="page-sub">Nullpunkte (Tabula rasa) und nächtliche Sicherung · frei auf dem Server: {d.liste.kopf.frei || '?'}</p>
        </div>
        <div style={{ display: 'flex', gap: 8 }}>
          <button className="btn btn-secondary" disabled={gesperrt} onClick={() => auftrag({ befehl: 'liste' }, 'Liste wird aktualisiert')}>Liste aktualisieren</button>
          <button className="btn btn-secondary" onClick={load}>Neu laden</button>
        </div>
      </div>

      {error && <div className="alert alert-error">{error}</div>}
      {!d.bereit && <div className="alert alert-error">Der Auftragsordner ist im Container nicht eingehängt oder nicht beschreibbar (compose.yaml, Dienst dashboard).</div>}
      {d.aktiv && <Live a={d.aktiv} befehle={d.befehle} plan={d.plan} />}

      <Nacht nacht={d.nacht} reload={load} />

      <div style={box}>
        <h3 style={h3}>Nullpunkte</h3>
        <div className="td-muted" style={hint}>Stand der Liste: {zeit(d.liste.kopf.stand)}</div>
        {rows.length === 0 ? <div className="td-muted" style={{ fontSize: 13 }}>Noch keine Nullpunkte.</div> : (
          <div className="table-wrap">
            <table className="data-table">
              <thead><tr><th>Name</th><th>Erstellt</th><th>Größe</th><th>Konten</th><th>Charaktere</th><th>Git</th><th></th></tr></thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.name}>
                    <td className="td-name">{r.name}{r.laufend === '1' && <div className="td-muted" style={{ fontSize: 11 }}>im Betrieb gesichert</div>}</td>
                    <td className="td-muted">{zeit(r.erstellt)}</td>
                    <td className="td-muted">{r.groesse}</td>
                    <td className="td-muted">{r.accounts}</td>
                    <td className="td-muted">{r.chars}</td>
                    <td className="td-muted mono" style={{ fontSize: 11 }}>{r.git}</td>
                    <td>
                      <div style={{ display: 'flex', gap: 4 }}>
                        <button className="btn btn-ghost btn-xs" disabled={gesperrt} onClick={() => setZurueck((z) => ({ ...z, name: r.name }))}>Zurücksetzen…</button>
                        <button className="btn btn-danger btn-xs" disabled={gesperrt} onClick={() => { setLoeschen(r.name); setLoeschBest(''); }}>Löschen</button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(320px, 1fr))', gap: 16 }}>
        <div style={box}>
          <h3 style={h3}>Nullpunkt sichern</h3>
          <div className="td-muted" style={hint}>Hält Welt, Website und Verwaltung kurz an, sichert alles und startet wieder – ein paar Minuten Pause.</div>
          <div className="form-group"><label>Name</label>
            <input type="text" value={sichern.name} placeholder="z. B. vor-update" pattern="[A-Za-z0-9._-]{1,64}" onChange={(e) => setSichern({ ...sichern, name: e.target.value })} />
          </div>
          <Opt value="laufend" checked={sichern.opt.includes('laufend')} onChange={toggle(setSichern)}>
            Im Betrieb sichern (nichts anhalten; Bots schreiben währenddessen weiter – gut für Proben, nicht für den echten Nullpunkt)
          </Opt>
          <button className="btn btn-primary btn-sm" disabled={gesperrt || !sichern.name}
            onClick={async () => { if (await auftrag({ befehl: 'sichern', name: sichern.name, optionen: sichern.opt }, 'Sicherung beauftragt')) setSichern({ name: '', opt: [] }); }}>
            Sichern
          </button>
        </div>

        <div style={{ ...box, borderColor: 'rgba(224,92,92,0.35)' }}>
          <h3 style={h3}>Zurücksetzen</h3>
          <div className="td-muted" style={hint}>Spielt einen Nullpunkt zurück. <strong>Alles, was seitdem im Spiel und auf der Website passiert ist, ist weg.</strong></div>
          <div className="form-group"><label>Nullpunkt</label>
            <select value={zurueck.name} onChange={(e) => setZurueck({ ...zurueck, name: e.target.value })}>
              <option value="">– wählen –</option>
              {rows.map((r) => <option key={r.name} value={r.name}>{r.name} ({zeit(r.erstellt)})</option>)}
            </select>
          </div>
          <Opt value="ohne-welt" checked={zurueck.opt.includes('ohne-welt')} onChange={toggle(setZurueck)}>Weltdatenbank nicht neu einspielen (Stammdaten – spart Minuten)</Opt>
          <Opt value="ohne-volumes" checked={zurueck.opt.includes('ohne-volumes')} onChange={toggle(setZurueck)}>Nur Datenbanken (WordPress-Dateien, Begleiter-Schlüssel und Karten behalten)</Opt>
          <div className="form-group"><label>Zur Bestätigung <span className="mono">Nullpunkt</span> eintippen</label>
            <input type="text" autoComplete="off" value={zurueck.best} onChange={(e) => setZurueck({ ...zurueck, best: e.target.value })} />
          </div>
          <button className="btn btn-danger btn-sm" disabled={gesperrt || !zurueck.name || zurueck.best.toLowerCase() !== 'nullpunkt'}
            onClick={async () => { if (await auftrag({ befehl: 'zurueck', name: zurueck.name, optionen: zurueck.opt, bestaetigung: zurueck.best }, 'Zurücksetzen beauftragt')) setZurueck({ name: '', best: '', opt: ['ohne-welt'] }); }}>
            Zurücksetzen
          </button>
        </div>

        <div style={{ ...box, borderColor: 'rgba(224,92,92,0.35)' }}>
          <h3 style={h3}>Stunde null</h3>
          <div className="td-muted" style={hint}>
            Macht aus dem laufenden Server einen frisch aufgesetzten (Konten außer den Team-Konten weg, Bots neu erschaffen) und friert
            das Ergebnis als Nullpunkt ein. Vorher wird automatisch „vor-stunde-null“ gesichert. Dauert lange.
          </div>
          <div className="form-group"><label>Name des neuen Nullpunkts</label>
            <input type="text" value={sn.name} pattern="[A-Za-z0-9._-]{1,64}" onChange={(e) => setSn({ ...sn, name: e.target.value })} />
          </div>
          <Opt value="chars-behalten" checked={sn.opt.includes('chars-behalten')} onChange={toggle(setSn)}>Charaktere der behaltenen Konten behalten</Opt>
          <Opt value="logs-behalten" checked={sn.opt.includes('logs-behalten')} onChange={toggle(setSn)}>Logs behalten</Opt>
          <Opt value="spieler-zuruecksetzen" checked={sn.opt.includes('spieler-zuruecksetzen')} onChange={toggle(setSn)}>
            Spieler zurücksetzen (die Spieler hinter den Bots beginnen neu; ohne Haken bleiben sie und erinnern sich an die alte Welt)
          </Opt>
          <Opt value="ehrenhalle-zuruecksetzen" checked={sn.opt.includes('ehrenhalle-zuruecksetzen')} onChange={toggle(setSn)}>
            Ehrenhalle zurücksetzen (ohne Haken bleiben Tafeln, Büsten und Standbilder über die Stunde null hinweg)
          </Opt>
          <div className="form-group"><label>Zur Bestätigung <span className="mono">Nullpunkt</span> eintippen</label>
            <input type="text" autoComplete="off" value={sn.best} onChange={(e) => setSn({ ...sn, best: e.target.value })} />
          </div>
          <button className="btn btn-danger btn-sm" disabled={gesperrt || !sn.name || sn.best.toLowerCase() !== 'nullpunkt'}
            onClick={async () => { if (await auftrag({ befehl: 'stunde-null', name: sn.name, optionen: sn.opt, bestaetigung: sn.best }, 'Stunde null beauftragt')) setSn({ name: 'stunde-null', best: '', opt: [] }); }}>
            Stunde null starten
          </button>
        </div>

        <div style={box}>
          <h3 style={h3}>Begleiter-Karten nachholen</h3>
          <div className="td-muted" style={hint}>Schreibt Karten für Bots ohne Karte und räumt verwaiste Karten weg. Die Welt läuft weiter.</div>
          <button className="btn btn-secondary btn-sm" disabled={gesperrt} onClick={() => auftrag({ befehl: 'karten' }, 'Karten beauftragt')}>Karten nachholen</button>
        </div>
      </div>

      {d.werkzustand && <Werkzustand wz={d.werkzustand} np={rows} aktiv={d.aktiv} gesperrt={busy || !d.bereit || (!!d.aktiv && d.aktiv.befehl !== 'werkzustand')} reload={load} />}

      <div style={box}>
        <h3 style={h3}>Letzte Aufträge</h3>
        <div className="td-muted" style={hint}>Aus Verwaltung, Website (Tabula rasa) und nächtlicher Sicherung.</div>
        {d.auftraege.length === 0 ? <div className="td-muted" style={{ fontSize: 13 }}>Keine.</div> : (
          <div className="table-wrap">
            <table className="data-table">
              <thead><tr><th>Auftrag</th><th>Name</th><th>Von</th><th>Begonnen</th><th>Beendet</th><th>Status</th></tr></thead>
              <tbody>
                {d.auftraege.map((a) => (
                  <tr key={a.id}>
                    <td className="td-name">{d.befehle[a.befehl] || a.befehl || '—'}</td>
                    <td>{a.name || '—'}</td>
                    <td className="td-muted">{a.nutzer || '—'}</td>
                    <td className="td-muted">{zeit(a.begonnen)}</td>
                    <td className="td-muted">{zeit(a.beendet)}</td>
                    <td><span className={`badge ${(ZUSTAND[a.zustand] || ['badge-dim'])[0]}`}>{(ZUSTAND[a.zustand] || [, a.zustand || '?'])[1]}</span></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {loeschen && (
        <div className="modal-overlay" onClick={() => setLoeschen(null)}>
          <div className="modal" onClick={(e) => e.stopPropagation()}>
            <h3>Nullpunkt „{loeschen}“ endgültig löschen?</h3>
            <div className="form-group"><label>Zur Bestätigung den Namen eintippen</label>
              <input type="text" autoComplete="off" value={loeschBest} onChange={(e) => setLoeschBest(e.target.value)} autoFocus />
            </div>
            <div className="modal-actions">
              <button className="btn btn-secondary" onClick={() => setLoeschen(null)}>Abbrechen</button>
              <button className="btn btn-danger" disabled={loeschBest !== loeschen}
                onClick={async () => { const n = loeschen; setLoeschen(null); await auftrag({ befehl: 'loeschen', name: n, bestaetigung: loeschBest }, `„${n}“ wird gelöscht`); }}>
                Löschen
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
