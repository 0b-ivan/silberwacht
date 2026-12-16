import React, { useEffect, useState, useCallback } from 'react';
import { api } from '../api.js';

// SW-717: Seite „Schankraum“ – Zustand des Chats, Einstellungen und Aufträge an den Dienst schankraum-abgleich.
const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 16, marginBottom: 16 };
const titel = { margin: '0 0 10px', fontSize: 15, color: 'var(--gold)' };
const zeit = (s) => (s ? new Date(s).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' }) : '–');
const AUFTRAG = { abgleich: 'Abgleich', vorlage: 'Vorlage anwenden', abmelden: 'Abmelden' };

// SW-710: Warnungen der Verwaltung in den Kanal „Spielleitung“ (Einstellungen liegen in der Website)
function Meldungen() {
  const [m, setM] = useState(null);
  const [fehler, setFehler] = useState('');
  const laden = useCallback(() => api.getSchankraumMeldungen().then((x) => { setM(x); setFehler(''); }).catch((e) => setFehler(e.message)), []);
  useEffect(() => { laden(); }, [laden]);
  const setzen = (data) => api.setSchankraumMeldungen(data).then(laden).catch((e) => setFehler(e.message));
  return (
    <div style={box}>
      <h3 style={titel}>Warnungen an die Spielleitung</h3>
      <p className="td-muted" style={{ fontSize: 13, marginTop: 0 }}>
        Warnungen der Verwaltung erscheinen zusätzlich im Schankraum-Kanal „Spielleitung“ (nur für die Spielleitung sichtbar).
        Ein geplanter Neustart wird zu einer Meldung zusammengefasst; bleibt der Server länger als 10 Minuten aus, kommt eine eigene.
      </p>
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {m && (
        <>
          <div style={{ display: 'flex', gap: 12, alignItems: 'center', marginBottom: 10 }}>
            <b style={{ color: m.an ? 'var(--green, #27ae60)' : 'var(--text-muted)' }}>{m.an ? 'An' : 'Aus'}</b>
            {m.an && !m.wirksam && <span className="td-muted">(wirkt nicht: Website-Schalter „schankraum“ ist aus)</span>}
            <button className={`btn ${m.an ? 'btn-secondary' : 'btn-primary'}`}
              onClick={() => { if (window.confirm(m.an ? 'Warnungen im Schankraum ausschalten?' : 'Warnungen im Schankraum einschalten?')) setzen({ an: !m.an }); }}>
              {m.an ? 'Ausschalten' : 'Einschalten'}
            </button>
            {m.warte > 0 && <span className="td-muted">{m.warte} warten auf Versand</span>}
          </div>
          <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap', marginBottom: 10 }}>
            {Object.entries(m.namen).map(([k, name]) => (
              <label key={k} style={{ display: 'flex', gap: 6, alignItems: 'center', fontSize: 13 }}>
                <input type="checkbox" checked={!!m.arten[k]} onChange={(e) => setzen({ arten: { [k]: e.target.checked } })} /> {name}
              </label>
            ))}
          </div>
          {m.log.length > 0 && (
            <details>
              <summary className="td-muted" style={{ fontSize: 13, cursor: 'pointer' }}>Letzte Meldungen ({m.log.length})</summary>
              <div style={{ fontSize: 12, fontFamily: 'monospace', marginTop: 6 }}>{m.log.map((l, i) => <div key={i}>{l}</div>)}</div>
            </details>
          )}
        </>
      )}
    </div>
  );
}

function Zahl({ name, wert }) {
  return (
    <div style={{ ...box, marginBottom: 0, minWidth: 130, flex: '1 1 130px' }}>
      <div className="td-muted" style={{ fontSize: 12 }}>{name}</div>
      <div style={{ fontSize: 24, color: 'var(--gold)' }}>{wert}</div>
    </div>
  );
}

export default function SchankraumPage() {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [meldung, setMeldung] = useState('');
  const [ein, setEin] = useState({ gilde_sprache_ab: 5, takt_min: 10 });
  const [nutzer, setNutzer] = useState('');

  const load = useCallback(() => api.getSchankraum()
    .then((x) => { setD(x); setEin(x.einstellungen); setFehler(''); })
    .catch((e) => setFehler(e.message)), []);
  useEffect(() => { load(); const t = setInterval(load, 15000); return () => clearInterval(t); }, [load]);

  const auftrag = (art, extra = {}) => api.schankraumAuftrag({ art, ...extra })
    .then(() => { setMeldung(`${AUFTRAG[art]}: an den Dienst gegeben – Ergebnis erscheint gleich unten.`); setTimeout(load, 8000); })
    .catch((e) => setFehler(e.message));
  const speichern = () => api.setSchankraumEinstellungen({ gilde_sprache_ab: Number(ein.gilde_sprache_ab), takt_min: Number(ein.takt_min) })
    .then(() => { setMeldung('Einstellungen gespeichert – gelten ab dem nächsten Abgleich.'); load(); })
    .catch((e) => setFehler(e.message));

  const z = d?.zustand;
  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Schankraum</h2>
          <p className="page-sub">Chat unter /schankraum/ – Haupthalle, Gilden und Sperren gleicht der Dienst „schankraum-abgleich“ ab.</p>
        </div>
        <div style={{ display: 'flex', gap: 8 }}>
          <button className="btn btn-secondary" onClick={load}>Aktualisieren</button>
          <a className="btn btn-primary" href={`${window.location.origin}/schankraum/`} target="_blank" rel="noreferrer">Schankraum öffnen ↗</a>
        </div>
      </div>
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {meldung && <div className="alert alert-success">{meldung}</div>}
      {!d ? (!fehler && <div className="loading-text">Lade…</div>) : !z ? (
        <div className="alert alert-error">Noch kein Zustand – läuft der Dienst schankraum-abgleich?</div>
      ) : (
        <>
          {z.fehler && <div className="alert alert-error">Letzter Lauf ({zeit(z.fehler_zeit)}): {z.fehler}</div>}
          <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', marginBottom: 16 }}>
            <Zahl name="Mitglieder" wert={z.mitglieder ?? '–'} />
            <Zahl name="Online" wert={z.online ?? '–'} />
            <Zahl name="Gilden mit Kanal" wert={(z.gilden || []).length} />
            <Zahl name="Gesperrte Spieler" wert={z.gesperrt ?? '–'} />
            <Zahl name="Kanäle / Rollen" wert={`${z.halle?.kanaele ?? '–'} / ${z.halle?.rollen ?? '–'}`} />
          </div>
          <div className="td-muted" style={{ marginBottom: 16, fontSize: 13 }}>
            Letzter Abgleich {zeit(z.zeit)} · Halle „{z.halle?.name}“ ({z.halle?.id})
            {z.letzter_auftrag && <> · letzter Auftrag: {AUFTRAG[z.letzter_auftrag.art] || z.letzter_auftrag.art} von {z.letzter_auftrag.von} – {z.letzter_auftrag.ergebnis}</>}
            {d.auftrag_offen && <> · <b>ein Auftrag wartet</b></>}
          </div>

          <div style={box}>
            <h3 style={titel}>Abgleich</h3>
            <p className="td-muted" style={{ fontSize: 13, marginTop: 0 }}>
              Der Abgleich legt Rollen und Kanäle für Gilden mit echten Spielern an und meldet gesperrte Spieler ab. Er läuft
              von selbst alle {d.einstellungen.takt_min} Minuten. „Vorlage anwenden“ setzt außerdem Halle, Rollen, Kanäle und
              Rechte nach schankraum/grundgeruest.json zurück (löscht nichts).
            </p>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <button className="btn btn-primary" disabled={d.auftrag_offen} onClick={() => auftrag('abgleich')}>Jetzt abgleichen</button>
              <button className="btn btn-secondary" disabled={d.auftrag_offen} onClick={() => auftrag('vorlage')}>Vorlage anwenden</button>
            </div>
          </div>

          <div style={box}>
            <h3 style={titel}>Einstellungen</h3>
            <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap', alignItems: 'flex-end' }}>
              <label className="form-group" style={{ margin: 0 }}>
                <span className="form-label">Gilden-Sprachkanal ab … echten Mitgliedern</span>
                <input className="form-input" type="number" min="1" max="100" style={{ width: 120 }}
                  value={ein.gilde_sprache_ab} onChange={(e) => setEin({ ...ein, gilde_sprache_ab: e.target.value })} />
              </label>
              <label className="form-group" style={{ margin: 0 }}>
                <span className="form-label">Abgleich alle … Minuten</span>
                <input className="form-input" type="number" min="1" max="1440" style={{ width: 120 }}
                  value={ein.takt_min} onChange={(e) => setEin({ ...ein, takt_min: e.target.value })} />
              </label>
              <button className="btn btn-primary" onClick={speichern}>Speichern</button>
            </div>
          </div>

          <Meldungen />

          <div style={box}>
            <h3 style={titel}>Spieler abmelden</h3>
            <p className="td-muted" style={{ fontSize: 13, marginTop: 0 }}>
              Beendet alle Sitzungen im Schankraum (Website-IDs, mehrere mit Komma). Wieder hinein kommt nur, wer auf der Website
              angemeldet und nicht gesperrt ist – Gesperrte meldet der Abgleich ohnehin ab.
            </p>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <input className="form-input" placeholder="z. B. 15, 16" style={{ width: 200 }} value={nutzer}
                onChange={(e) => setNutzer(e.target.value)} />
              <button className="btn btn-danger" disabled={d.auftrag_offen || !nutzer.trim()}
                onClick={() => { if (window.confirm(`Sitzungen von ${nutzer} beenden?`)) auftrag('abmelden', { nutzer }); }}>Abmelden</button>
            </div>
          </div>

          <div style={box}>
            <h3 style={titel}>Gilden ({(z.gilden || []).length})</h3>
            {!(z.gilden || []).length ? <p className="td-muted" style={{ margin: 0 }}>Keine Gilde mit echten Spielern.</p> : (
              <table className="data-table" style={{ fontSize: 13 }}>
                <thead><tr><th>Gilde</th><th>Echte Mitglieder</th><th>Kanäle</th></tr></thead>
                <tbody>{z.gilden.map((g) => (
                  <tr key={g.name}><td>{g.name}</td><td>{g.echte}</td><td>{g.sprache ? 'Text + Sprache' : 'Text'}</td></tr>
                ))}</tbody>
              </table>
            )}
          </div>

          <div style={box}>
            <h3 style={titel}>Vorlage der Haupthalle</h3>
            <table className="data-table" style={{ fontSize: 13 }}>
              <tbody>{d.vorlage.map((k) => (
                <tr key={k.titel}>
                  <td style={{ whiteSpace: 'nowrap' }}><b>{k.titel}</b>{k.nur.length ? <div className="td-muted">nur {k.nur.join(', ')}</div> : null}</td>
                  <td>{k.kanaele.join(' · ')}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        </>
      )}
    </div>
  );
}
