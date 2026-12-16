import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';
import ServersPage from './ServersPage.jsx';   // SW-291: Server-Steuerung als Reiter „Server“

// Neustart-Plan: Nachtneustart (nur wenn kein Spieler online), geplante Wartung, feste Zeitpläne.
// SW-291: Reiter „Server“ = Server-Steuerung (Status, Start, Nachricht des Tages). „Feste Zeitpläne“ ist ausgeblendet: sie
// starteten ohne Rücksicht auf Spieler neu und sicherten nur 3 Datenbanken – das machen Nachtneustart und Nachtsicherung.
// Ausgeführt wird auf dem Host (werkzeuge/sw-nachtneustart.sh, jede Minute) – hier wird nur geplant und geschaltet.

const AKTION = { restart: 'Neustart', shutdown: 'Herunterfahren', start: 'Welt starten' };
const STATUS = {
  geplant:     ['badge-info', 'geplant'],
  laeuft:      ['badge-warn', 'läuft'],
  erledigt:    ['badge-green', 'erledigt'],
  abgebrochen: ['badge-dim', 'abgebrochen'],
  fehler:      ['badge-red', 'Fehler'],
};

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 4px', fontSize: 15, color: 'var(--gold)' };
const row = { display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'flex-end' };

function dauer(s) {
  if (s == null) return '—';
  const d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600), m = Math.floor((s % 3600) / 60);
  return d ? `${d} T ${h} h` : h ? `${h} h ${m} min` : `${m} min`;
}
function datum(iso) { // 'YYYY-MM-DD' → 'Fr 14.11.'
  if (!iso) return '—';
  const [y, mo, d] = iso.split('-').map(Number);
  const wt = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][new Date(y, mo - 1, d).getDay()];
  return `${wt} ${String(d).padStart(2, '0')}.${String(mo).padStart(2, '0')}.`;
}
function zeit(s) { // 'YYYY-MM-DD HH:MM' → '14.11. 03:00'
  if (!s) return '—';
  const [d, t] = s.split(' ');
  const [, mo, dd] = d.split('-');
  return `${dd}.${mo}. ${t.slice(0, 5)}`;
}
function Stat({ label, value, sub }) {
  return (
    <div style={{ ...box, marginBottom: 0, padding: '12px 16px', minWidth: 150, flex: '1 1 150px' }}>
      <div className="td-muted" style={{ fontSize: 11, textTransform: 'uppercase', letterSpacing: '0.06em' }}>{label}</div>
      <div style={{ fontSize: 22, fontWeight: 700 }}>{value}</div>
      {sub && <div className="td-muted" style={{ fontSize: 12 }}>{sub}</div>}
    </div>
  );
}

// ── Nachtneustart ─────────────────────────────────────────────────────────────
function Nachtneustart({ data, reload }) {
  const s = data.settings;
  const [f, setF] = useState(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    setF({ von: s.nacht_von, bis: s.nacht_bis, max_bots: s.nacht_max_bots, countdown: s.nacht_countdown, min_laufzeit: s.nacht_min_laufzeit });
  }, [s.nacht_von, s.nacht_bis, s.nacht_max_bots, s.nacht_countdown, s.nacht_min_laufzeit]);
  if (!f) return null;

  const an = s.nacht_an !== '0';
  const ausgesetzt = s.nacht_aussetzen && s.nacht_aussetzen === data.nacht;
  const geaendert = f.von !== s.nacht_von || f.bis !== s.nacht_bis || String(f.max_bots) !== s.nacht_max_bots
    || String(f.countdown) !== s.nacht_countdown || String(f.min_laufzeit) !== s.nacht_min_laufzeit;

  const send = async (fn, msg) => {
    setBusy(true);
    try { await fn(); toast(msg); await reload(); } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };

  return (
    <div style={box}>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: 12, flexWrap: 'wrap' }}>
        <div>
          <h3 style={h3}>Nachtneustart</h3>
          <div className="td-muted" style={{ fontSize: 13, maxWidth: 640 }}>
            Startet die Welt einmal pro Nacht im Zeitfenster neu, sobald <strong>kein Spieler</strong> online ist und
            höchstens {s.nacht_max_bots} Bots in der Welt sind (in der letzten halben Stunde reicht „kein Spieler“).
            Ist die ganze Nacht jemand online, fällt der Neustart aus.
          </div>
        </div>
        <label style={{ display: 'flex', alignItems: 'center', gap: 8, cursor: 'pointer', fontWeight: 600 }}>
          <input type="checkbox" checked={an} disabled={busy}
            onChange={() => send(() => api.updateServerplanNacht({ an: !an }), an ? 'Nachtneustart ausgeschaltet' : 'Nachtneustart eingeschaltet')} />
          <span className={`badge ${an ? 'badge-green' : 'badge-dim'}`}>{an ? 'Aktiv' : 'Aus'}</span>
        </label>
      </div>

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', margin: '12px 0', fontSize: 13 }}>
        <span>Nächste Nacht: <strong>{datum(data.nacht)}</strong> · {s.nacht_von}–{s.nacht_bis}</span>
        {ausgesetzt && <span className="badge badge-warn">ausgesetzt</span>}
        <span className="td-muted">· zuletzt neu gestartet: {s.nacht_letzte ? datum(s.nacht_letzte) : 'noch nie'}</span>
        {an && (
          <button className="btn btn-ghost btn-xs" disabled={busy}
            onClick={() => send(() => api.serverplanAussetzen(!ausgesetzt), ausgesetzt ? 'Nacht wieder freigegeben' : 'Nächste Nacht wird ausgesetzt')}>
            {ausgesetzt ? 'Aussetzen aufheben' : 'Nächste Nacht aussetzen'}
          </button>
        )}
      </div>

      <div style={{ ...row, opacity: an ? 1 : 0.6 }}>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Beginn</label>
          <input type="time" style={{ colorScheme: 'dark' }} value={f.von} onChange={(e) => setF({ ...f, von: e.target.value })} />
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Ende</label>
          <input type="time" style={{ colorScheme: 'dark' }} value={f.bis} onChange={(e) => setF({ ...f, bis: e.target.value })} />
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Max. Bots</label>
          <input type="number" min="0" style={{ width: 90 }} value={f.max_bots} onChange={(e) => setF({ ...f, max_bots: e.target.value })} />
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Countdown (s)</label>
          <input type="number" min="10" max="3600" style={{ width: 90 }} value={f.countdown} onChange={(e) => setF({ ...f, countdown: e.target.value })} />
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Mindestlaufzeit (h)</label>
          <input type="number" min="0" max="168" style={{ width: 90 }} value={f.min_laufzeit} onChange={(e) => setF({ ...f, min_laufzeit: e.target.value })} />
        </div>
        <button className="btn btn-primary btn-sm" disabled={!geaendert || busy}
          onClick={() => send(() => api.updateServerplanNacht(f), 'Einstellungen gespeichert')}>
          Speichern
        </button>
      </div>
    </div>
  );
}

// ── Wartung ───────────────────────────────────────────────────────────────────
function Wartung({ data, reload }) {
  const [aktion, setAktion] = useState('restart');
  const [sofort, setSofort] = useState(false);
  const [wann, setWann] = useState('');
  const [countdown, setCountdown] = useState(300);
  const [grund, setGrund] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirm, setConfirm] = useState(null);

  const offen = data.auftraege.filter((a) => a.status === 'geplant' || a.status === 'laeuft');
  const valid = sofort || !!wann;

  const planen = async () => {
    setConfirm(null);
    setBusy(true);
    try {
      await api.createServerplanAuftrag({ aktion, zeit: sofort ? 'jetzt' : wann, countdown, grund });
      toast(`${AKTION[aktion]} ${sofort ? `in ${countdown} s` : 'geplant'}`);
      setGrund(''); setWann(''); setSofort(false);
      await reload();
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const welteStarten = async () => {
    setBusy(true);
    try { await api.createServerplanAuftrag({ aktion: 'start', zeit: 'jetzt' }); toast('Welt wird gestartet (bis zu 1 Minute)'); await reload(); }
    catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const abbrechen = async (a) => {
    try { await api.cancelServerplanAuftrag(a.id); toast('Auftrag abgebrochen'); await reload(); }
    catch (e) { toast(e.message, 'error'); }
  };

  return (
    <div style={box}>
      <h3 style={h3}>Wartung planen</h3>
      <div className="td-muted" style={{ fontSize: 13, marginBottom: 12, maxWidth: 680 }}>
        Einmaliger Neustart oder Herunterfahren zu einem festen Zeitpunkt – mit Countdown und Ansage im Spiel, egal wer online ist.
        <strong> Herunterfahren</strong> lässt die Welt aus, bis sie hier mit „Welt starten“ wieder hochgefahren wird.
      </div>

      <div style={row}>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Aktion</label>
          <div className="ban-type-tabs">
            {['restart', 'shutdown'].map((a) => (
              <button key={a} type="button" className={`ban-type-tab ${aktion === a ? 'active' : ''}`} onClick={() => setAktion(a)}>
                {AKTION[a]}
              </button>
            ))}
          </div>
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Zeitpunkt</label>
          <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
            <input type="datetime-local" style={{ colorScheme: 'dark' }} value={wann} disabled={sofort} onChange={(e) => setWann(e.target.value)} />
            <label style={{ display: 'flex', gap: 4, alignItems: 'center', cursor: 'pointer', fontSize: 13 }}>
              <input type="checkbox" checked={sofort} onChange={(e) => setSofort(e.target.checked)} /> sofort
            </label>
          </div>
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Countdown</label>
          <div style={{ display: 'flex', gap: 4 }}>
            {[[60, '1 min'], [300, '5 min'], [900, '15 min'], [1800, '30 min']].map(([v, l]) => (
              <button key={v} type="button" className={`btn btn-xs ${countdown === v ? 'btn-primary' : 'btn-secondary'}`} onClick={() => setCountdown(v)}>{l}</button>
            ))}
          </div>
        </div>
        <div className="form-group" style={{ margin: 0, flex: '1 1 200px' }}>
          <label>Grund (optional)</label>
          <input type="text" maxLength={200} value={grund} placeholder="z. B. Update einspielen" onChange={(e) => setGrund(e.target.value)} />
        </div>
        <button className={`btn btn-sm ${aktion === 'shutdown' ? 'btn-danger' : 'btn-warning'}`} disabled={!valid || busy}
          onClick={() => setConfirm(true)}>
          {sofort ? `${AKTION[aktion]} starten` : 'Planen'}
        </button>
        <button className="btn btn-success btn-sm" disabled={busy} onClick={welteStarten}
          title="Startet den world-Container, falls er heruntergefahren ist">
          Welt starten
        </button>
      </div>

      {data.auftraege.length > 0 && (
        <div className="table-wrap" style={{ marginTop: 16 }}>
          <table className="data-table">
            <thead>
              <tr><th>Aktion</th><th>Zeitpunkt</th><th>Countdown</th><th>Grund</th><th>Von</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
              {data.auftraege.map((a) => (
                <tr key={a.id} style={{ opacity: offen.includes(a) ? 1 : 0.6 }}>
                  <td className="td-name">{AKTION[a.aktion]}</td>
                  <td>{zeit(a.zeit)}</td>
                  <td className="td-muted">{a.aktion === 'start' ? '—' : `${Math.round(a.countdown / 60) || '<1'} min`}</td>
                  <td className="td-muted">{a.grund || '—'}</td>
                  <td className="td-muted">{a.erstellt_von || '—'}</td>
                  <td>
                    <span className={`badge ${STATUS[a.status][0]}`}>{STATUS[a.status][1]}</span>
                    {a.meldung && <div className="td-muted" style={{ fontSize: 11, marginTop: 2 }}>{a.meldung}</div>}
                  </td>
                  <td>{a.status === 'geplant' && <button className="btn btn-ghost btn-xs" onClick={() => abbrechen(a)}>Abbrechen</button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {confirm && (
        <div className="modal-overlay" onClick={() => setConfirm(null)}>
          <div className="modal" onClick={(e) => e.stopPropagation()}>
            <h3>{AKTION[aktion]} {sofort ? 'jetzt starten' : 'planen'}?</h3>
            <p>
              {sofort ? `In ${countdown / 60} min` : `Am ${wann.replace('T', ' um ')}`} wird die Welt
              {aktion === 'restart' ? ' neu gestartet' : ' heruntergefahren und bleibt aus'}.
              Online sind gerade {data.live.spieler ?? '?'} Spieler.
            </p>
            <div className="modal-actions">
              <button className="btn btn-secondary" onClick={() => setConfirm(null)}>Abbrechen</button>
              <button className={`btn ${aktion === 'shutdown' ? 'btn-danger' : 'btn-warning'}`} onClick={planen}>Ja, {AKTION[aktion].toLowerCase()}</button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

// ── Seite ─────────────────────────────────────────────────────────────────────
export default function ServerPlanPage() {
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [reiter, setReiter] = useState(() => (new URLSearchParams(window.location.search).get('reiter') === 'server' ? 'server' : 'plan'));

  const load = useCallback(async () => {
    try { setData(await api.getServerplan()); setError(''); }
    catch (e) { setError(e.message); }
  }, []);
  useEffect(() => {
    load();
    const t = setInterval(load, 30000);
    return () => clearInterval(t);
  }, [load]);

  const hostAlt = data && (data.host.alter_s == null || data.host.alter_s > 180);

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Neustart-Plan</h2>
          <p className="page-sub">Nachtneustart, geplante Wartung und Server-Steuerung an einer Stelle</p>
        </div>
        {reiter === 'plan' && <button className="btn btn-secondary" onClick={load}>Aktualisieren</button>}
      </div>

      <div className="tab-row" style={{ marginBottom: 16 }}>
        <button className={`tab-btn ${reiter === 'plan' ? 'active' : ''}`} onClick={() => setReiter('plan')}>Plan</button>
        <button className={`tab-btn ${reiter === 'server' ? 'active' : ''}`} onClick={() => setReiter('server')}>Server</button>
      </div>

      {reiter === 'server' && <ServersPage />}

      {reiter === 'plan' && error && <div className="alert alert-error">{error}</div>}
      {reiter !== 'plan' ? null : !data ? <div className="loading-text">Lade…</div> : (
        <>
          {hostAlt && (
            <div className="alert alert-error">
              Der Ausführer auf dem Server meldet sich nicht{data.host.zeit ? ` (zuletzt ${zeit(data.host.zeit)})` : ''}.
              Ohne ihn passiert nichts von dem, was hier geplant ist. Auf dem Host: <span className="mono">systemctl status sw-nachtneustart.timer</span>
            </div>
          )}

          <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', marginBottom: 16 }}>
            <Stat label="Spieler online" value={data.live.spieler ?? '—'} />
            <Stat label="Bots online" value={data.live.bots ?? '—'} />
            <Stat label="Welt läuft seit" value={dauer(data.live.laufzeit_s)} />
            <Stat label="Serverzeit" value={data.jetzt.slice(11, 16)} sub={datum(data.jetzt.slice(0, 10))} />
          </div>

          <Nachtneustart data={data} reload={load} />
          <Wartung data={data} reload={load} />

          <div style={box}>
            <h3 style={h3}>Protokoll</h3>
            {data.log.length === 0 ? <div className="td-muted" style={{ fontSize: 13 }}>Noch keine Einträge.</div> : (
              <div className="mono" style={{ fontSize: 12, maxHeight: 260, overflowY: 'auto', whiteSpace: 'pre-wrap', lineHeight: 1.6 }}>
                {data.log.map((l, i) => <div key={i}><span className="td-muted">{zeit(l.zeit)}</span>  {l.text}</div>)}
              </div>
            )}
          </div>
        </>
      )}
    </div>
  );
}
