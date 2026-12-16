import React, { useState, useEffect, useCallback, useMemo } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

// Nachtspuk: die AzerothGhost-Testsuite jede Nacht als Weltereignis. Ausgeführt auf dem Host von
// e2e/tools/spuk-nacht.sh (sw-spuk.timer); hier wird geschaltet, ausgewählt, gestartet und ausgewertet.

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 4px', fontSize: 15, color: 'var(--gold)' };
const row = { display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'flex-end' };
const ERW = ['Classic', 'TBC', 'WotLK'];
const PHASE = { lesend: 'ohne Login', spiel: 'als Geist im Spiel', nachher: 'nach dem Lauf' };
const STATUS = {
  laeuft: ['spukt', 'badge-warn'], fertig: ['fertig', 'badge-green'], abgebrochen: ['abgebrochen', 'badge-dim'], fehler: ['Fehler', 'badge-red'],
};
const ERG = { bestanden: ['bestanden', 'badge-green'], fehler: ['Fehler', 'badge-red'], uebersprungen: ['übersprungen', 'badge-dim'] };

function dauer(s) {
  if (s == null) return '—';
  const m = Math.round(s / 60);
  return m >= 60 ? `${Math.floor(m / 60)} h ${m % 60} min` : `${m} min`;
}
function zeit(s) { return s ? `${s.slice(8, 10)}.${s.slice(5, 7)}. ${s.slice(11, 16)}` : '—'; }
const kurz = (n) => n.replace(/^Test/, '').replace(/_/g, ' · ');

// ── Einstellungen und Start ───────────────────────────────────────────────────
function Steuerung({ data, reload, auswahl }) {
  const s = data.settings;
  const [f, setF] = useState(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    setF({ zeit: s.spuk_zeit, minuten: s.spuk_minuten, geister: s.spuk_geister, relogs: s.spuk_relogs, quests: s.spuk_quests });
  }, [s.spuk_zeit, s.spuk_minuten, s.spuk_geister, s.spuk_relogs, s.spuk_quests]);
  if (!f) return null;
  const an = s.spuk_an !== '0';
  const laeuft = data.laeufe.find((l) => l.status === 'laeuft');
  const wartet = !!s.spuk_jetzt && !laeuft;
  const geaendert = f.zeit !== s.spuk_zeit || String(f.minuten) !== s.spuk_minuten
    || String(f.geister) !== s.spuk_geister || String(f.relogs) !== s.spuk_relogs || String(f.quests) !== s.spuk_quests;
  const send = async (fn, msg) => {
    setBusy(true);
    try { await fn(); toast(msg); await reload(); } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const nAn = data.tests.filter((t) => t.an).length;

  return (
    <div style={box}>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: 12, flexWrap: 'wrap' }}>
        <div>
          <h3 style={h3}>Jede Nacht spuken</h3>
          <div className="td-muted" style={{ fontSize: 13, maxWidth: 680 }}>
            Funktions- und Systemtests mit dem Headless-Client AzerothGhost, getarnt als Weltereignis: Geister in den
            Krypten von Karazhan, mit Ansage davor und danach. Startet nur, wenn <strong>kein Spieler</strong> online ist,
            keine Wartung oder Sicherung läuft und der Lauf vor dem Nachtneustart ({s.nacht_von || '02:30'}) fertig ist.
            Keine KI, keine Bots, keine Auktionen. Geister-Konten zählen nie in Statistik, Weltkarte oder Feed und werden danach samt Spuren gelöscht.
          </div>
        </div>
        <label style={{ display: 'flex', alignItems: 'center', gap: 8, cursor: 'pointer', fontWeight: 600 }}>
          <input type="checkbox" checked={an} disabled={busy}
            onChange={() => send(() => api.updateSpukEinstellungen({ an: !an }), an ? 'Nachtspuk ausgeschaltet' : 'Nachtspuk eingeschaltet')} />
          <span className={`badge ${an ? 'badge-green' : 'badge-dim'}`}>{an ? 'Aktiv' : 'Aus'}</span>
        </label>
      </div>

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', margin: '12px 0', fontSize: 13 }}>
        {laeuft ? (
          <>
            <span className="badge badge-warn">spukt seit {zeit(laeuft.beginn)}</span>
            {laeuft.aktuell && <span className="td-muted">· gerade: <span className="mono">{laeuft.aktuell}</span></span>}
            <button className="btn btn-danger btn-xs" disabled={busy}
              onClick={() => send(() => api.spukAbbrechen(), 'Wird abgebrochen, die Geister werden noch aufgeräumt')}>Abbrechen</button>
          </>
        ) : wartet ? (
          <>
            <span className="badge badge-warn">Start angefordert{s.spuk_nur ? ` (${s.spuk_nur.split(',').length} Tests)` : ''}</span>
            <span className="td-muted">· beginnt innerhalb von 5 Minuten, sobald kein Spieler online ist</span>
            <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => send(() => api.spukAbbrechen(), 'Start zurückgenommen')}>Zurücknehmen</button>
          </>
        ) : (
          <>
            <button className="btn btn-primary btn-sm" disabled={busy || nAn === 0}
              onClick={() => send(() => api.spukStart([]), 'Spuk angefordert')}>Jetzt spuken ({nAn} Tests)</button>
            {auswahl.length > 0 && (
              <button className="btn btn-secondary btn-sm" disabled={busy}
                onClick={() => send(() => api.spukStart(auswahl), `Spuk mit ${auswahl.length} markierten Tests angefordert`)}>
                Nur markierte ({auswahl.length})
              </button>
            )}
          </>
        )}
        <span className="td-muted">· Erweiterung auf dem Server: <strong>{ERW[data.laeufe[0]?.erweiterung ?? 0]}</strong></span>
      </div>
      {data.host_alter_s == null || data.host_alter_s > 600 ? (
        <div className="alert alert-error" style={{ fontSize: 13 }}>
          Der Ausführer auf dem Server meldet sich nicht. Auf dem Host: <span className="mono">systemctl status sw-spuk.timer sw-nachtneustart.timer</span>
        </div>
      ) : null}

      <div style={{ ...row, opacity: an ? 1 : 0.6 }}>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Beginn</label>
          <input type="time" style={{ colorScheme: 'dark' }} value={f.zeit} onChange={(e) => setF({ ...f, zeit: e.target.value })} />
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Dauerspuk (min)</label>
          <input type="number" min="0" max="120" style={{ width: 90 }} value={f.minuten} onChange={(e) => setF({ ...f, minuten: e.target.value })} />
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Geister im Dauerspuk</label>
          <input type="number" min="1" max="10" style={{ width: 90 }} value={f.geister} onChange={(e) => setF({ ...f, geister: e.target.value })} />
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Wiederkehr (Anmeldungen)</label>
          <input type="number" min="1" max="20" style={{ width: 90 }} value={f.relogs} onChange={(e) => setF({ ...f, relogs: e.target.value })} />
        </div>
        <div className="form-group" style={{ margin: 0 }}>
          <label>Quests je Nacht</label>
          <input type="number" min="0" max="300" style={{ width: 90 }} value={f.quests} onChange={(e) => setF({ ...f, quests: e.target.value })} />
        </div>
        <button className="btn btn-primary btn-sm" disabled={!geaendert || busy}
          onClick={() => send(() => api.updateSpukEinstellungen(f), 'Einstellungen gespeichert')}>Speichern</button>
      </div>
    </div>
  );
}

// ── Testauswahl ───────────────────────────────────────────────────────────────
function Katalog({ data, reload, auswahl, setAuswahl }) {
  const [busy, setBusy] = useState(false);
  const verlauf = useMemo(() => {
    const v = {};
    for (const r of data.verlauf) (v[r.name] = v[r.name] || []).push(r.ergebnis);
    return v;
  }, [data.verlauf]);
  const gruppen = useMemo(() => {
    const g = [];
    for (const t of data.tests) {
      let e = g.find((x) => x.name === t.gruppe);
      if (!e) g.push(e = { name: t.gruppe, tests: [] });
      e.tests.push(t);
    }
    return g;
  }, [data.tests]);
  const schalten = async (namen, an) => {
    setBusy(true);
    try { await api.updateSpukTests(namen, an); await reload(); } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const markiert = (n) => auswahl.includes(n);
  const markieren = (n) => setAuswahl(markiert(n) ? auswahl.filter((x) => x !== n) : [...auswahl, n]);

  return (
    <div style={box}>
      <h3 style={h3}>Tests</h3>
      <div className="td-muted" style={{ fontSize: 13, marginBottom: 10 }}>
        Haken = läuft jede Nacht mit. Über das Kästchen links lassen sich einzelne Tests für einen Lauf „Nur markierte“ wählen.
        Die Punkte zeigen die letzten Läufe (grün bestanden, rot Fehler, grau übersprungen).
        Tests für Outland und Nordend schalten sich von selbst zu, sobald die Erweiterung freigeschaltet ist.
      </div>
      {gruppen.map((g) => {
        const alle = g.tests.every((t) => t.an);
        return (
          <div key={g.name} style={{ marginBottom: 14 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginBottom: 4 }}>
              <strong style={{ fontSize: 13 }}>{g.name}</strong>
              <span className="td-muted" style={{ fontSize: 12 }}>{g.tests.filter((t) => t.an).length}/{g.tests.length} · {PHASE[g.tests[0].phase]}</span>
              <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => schalten(g.tests.map((t) => t.name), !alle)}>
                {alle ? 'alle aus' : 'alle an'}
              </button>
            </div>
            <div style={{ overflowX: 'auto' }}><table className="data-table" style={{ fontSize: 12 }}>
              <tbody>
                {g.tests.map((t) => (
                  <tr key={t.name} style={{ opacity: t.an ? 1 : 0.55 }}>
                    <td style={{ width: 24 }}><input type="checkbox" title="für „Nur markierte“" checked={markiert(t.name)} onChange={() => markieren(t.name)} /></td>
                    <td style={{ width: 70 }}>
                      <label style={{ display: 'flex', gap: 6, alignItems: 'center', cursor: 'pointer' }}>
                        <input type="checkbox" checked={!!t.an} disabled={busy} onChange={() => schalten([t.name], !t.an)} />
                        <span>nachts</span>
                      </label>
                    </td>
                    <td className="mono" style={{ whiteSpace: 'nowrap' }}>{kurz(t.name)}</td>
                    <td className="td-muted">{t.beschreibung}{t.erweiterung > 0 && <span className="badge badge-info" style={{ marginLeft: 6 }}>ab {ERW[t.erweiterung]}</span>}</td>
                    <td style={{ whiteSpace: 'nowrap', width: 120 }}>
                      {(verlauf[t.name] || []).slice(-14).map((e, i) => (
                        <span key={i} title={ERG[e][0]} style={{
                          display: 'inline-block', width: 7, height: 7, borderRadius: 4, marginRight: 2,
                          background: e === 'bestanden' ? 'var(--green, #3fb950)' : e === 'fehler' ? 'var(--red, #f85149)' : 'var(--border)',
                        }} />
                      ))}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table></div>
          </div>
        );
      })}
    </div>
  );
}

// ── Übersicht: Fundstellen neu / offen / verschwunden (SW-274) ───────────────
// Jeder Fund hat einen festen Schlüssel (e2e/tools/spuk_funde.py). Warnungen und rote Tests werden nach 2 Läufen in Folge
// zu Tickets im Eingang (Epic „Nachtspuk-Funde“), Hinweise bleiben hier. Die Einstufung lässt sich je Fundstelle ändern.
const STUFE = {
  fehler: ['Fehler', 'badge-red'], warnung: ['Warnung', 'badge-warn'], hinweis: ['Hinweis', 'badge-dim'], ignoriert: ['ignoriert', 'badge-neutral'],
};

function Kurve({ kurve }) {
  kurve = kurve.filter((k) => k.bestanden + k.fehler > 0);
  if (!kurve.length) return null;
  const max = Math.max(1, ...kurve.map((k) => k.bestanden + k.fehler));
  return (
    <div style={{ display: 'flex', alignItems: 'flex-end', gap: 3, height: 34 }} title="Läufe: grün bestanden, rot Fehler">
      {kurve.map((k) => (
        <div key={k.id} title={`#${k.id} · ${k.tag}: ${k.bestanden} bestanden, ${k.fehler} Fehler, ${k.funde} Funde`}
          style={{ width: 8, display: 'flex', flexDirection: 'column-reverse', height: '100%' }}>
          <div style={{ height: `${(k.bestanden / max) * 100}%`, background: 'var(--green, #3fb950)', opacity: 0.7 }} />
          <div style={{ height: `${(k.fehler / max) * 100}%`, minHeight: k.fehler ? 3 : 0, background: 'var(--red, #f85149)' }} />
        </div>
      ))}
    </div>
  );
}

function Spur({ verlauf }) {
  // je Lauf, in dem der Test lief: Punkt (aufgetreten) oder leer (nicht aufgetreten); Zahl im Titel
  return (
    <span style={{ whiteSpace: 'nowrap' }}>
      {verlauf.map(([lauf, z], i) => (
        <span key={i} title={`#${lauf}: ${z === -1 ? 'nicht aufgetreten' : z == null ? 'aufgetreten' : z}`} style={{
          display: 'inline-block', width: 6, height: 6, borderRadius: 3, marginRight: 2,
          background: z === -1 ? 'transparent' : 'var(--gold)', border: '1px solid var(--border)',
        }} />
      ))}
    </span>
  );
}

// Handy: Karten statt Tabelle (SW-274, Rückmeldung 02.12.: Tabelle lief seitlich aus dem Bild)
function useSchmal(grenze = 760) {
  const [schmal, setSchmal] = useState(() => typeof window !== 'undefined' && window.innerWidth < grenze);
  useEffect(() => {
    const f = () => setSchmal(window.innerWidth < grenze);
    window.addEventListener('resize', f);
    return () => window.removeEventListener('resize', f);
  }, [grenze]);
  return schmal;
}

function Einstufung({ s, reload }) {
  const [busy, setBusy] = useState(false);
  const stufe = async (v) => {
    setBusy(true);
    try { await api.setSpukFundstelle(s.schluessel, v); toast('Einstufung gespeichert'); await reload(); }
    catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  return (
    <select value={s.schwere_hand} disabled={busy} onClick={(e) => e.stopPropagation()} onChange={(e) => stufe(e.target.value)}
      style={{ maxWidth: '100%' }}>
      <option value="">Einstufung: Vorgabe ({STUFE[s.schwere][0]})</option>
      <option value="fehler">Fehler</option>
      <option value="warnung">Warnung</option>
      <option value="hinweis">Hinweis</option>
      <option value="ignoriert">ignorieren</option>
    </select>
  );
}

function Aenderung({ s }) {
  const zahlen = s.verlauf.map((v) => v[1]).filter((z) => z != null && z >= 0);
  const vorher = zahlen.length > 1 ? zahlen[zahlen.length - 2] : null;
  if (s.zahl == null) return null;
  return (
    <span style={{ whiteSpace: 'nowrap' }}>
      <strong>{s.zahl}</strong>
      {vorher != null && vorher !== s.zahl && (
        <span className="td-muted" style={{ fontSize: 11 }}> ({s.zahl > vorher ? '+' : ''}{s.zahl - vorher})</span>
      )}
    </span>
  );
}

function StelleKarte({ s, letzter, reload, offen, setOffen }) {
  const auf = offen === s.schluessel;
  return (
    <div style={{ borderTop: '1px solid var(--border)', padding: '10px 0' }}>
      <div style={{ display: 'flex', gap: 8, alignItems: 'flex-start', cursor: 'pointer' }} onClick={() => setOffen(auf ? null : s.schluessel)}>
        <span className="td-muted" style={{ width: 12, flex: 'none', paddingTop: 1 }}>{auf ? '▾' : '▸'}</span>
        <div style={{ flex: 1, minWidth: 0 }}>
          <div style={{ fontSize: 14, fontWeight: 600, lineHeight: 1.3, overflowWrap: 'anywhere' }}>
            {s.titel}
            {s.erst_lauf === letzter && <span className="badge badge-red" style={{ marginLeft: 6, fontSize: 10 }}>neu</span>}
          </div>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', marginTop: 5, fontSize: 12 }}>
            <span className={`badge ${STUFE[s.stufe][1]}`} style={{ fontSize: 10 }}>{STUFE[s.stufe][0]}</span>
            <Aenderung s={s} />
            <span className="td-muted">{s.fehlt_seit > 0 ? `seit ${s.fehlt_seit} Läufen weg` : `${s.serie}× in Folge`}</span>
            {s.aufgabe && <span className="badge badge-info" style={{ fontSize: 10 }}>{s.aufgabe}</span>}
          </div>
          <div style={{ marginTop: 5 }}><Spur verlauf={s.verlauf} /></div>
        </div>
      </div>
      {auf && (
        <div style={{ margin: '8px 0 0 20px', fontSize: 12 }}>
          <div className="mono" style={{ overflowWrap: 'anywhere' }}>{s.test}</div>
          <div className="td-muted" style={{ overflowWrap: 'anywhere', margin: '2px 0 8px' }}>
            {s.art}{s.wo ? ` · ${s.wo}` : ''} · zuerst #{s.erst_lauf}, zuletzt #{s.letzt_lauf}, {s.laeufe} Läufe
          </div>
          <Einstufung s={s} reload={reload} />
          <pre className="mono" style={{ fontSize: 11, maxHeight: 220, overflow: 'auto', whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', margin: '8px 0 0' }}>{s.text}</pre>
        </div>
      )}
    </div>
  );
}

function Stelle({ s, letzter, reload, offen, setOffen }) {
  const auf = offen === s.schluessel;
  return (
    <>
      <tr style={{ cursor: 'pointer' }} onClick={() => setOffen(auf ? null : s.schluessel)}>
        <td style={{ whiteSpace: 'nowrap' }}><span className={`badge ${STUFE[s.stufe][1]}`}>{STUFE[s.stufe][0]}</span></td>
        <td>{auf ? '▾ ' : '▸ '}{s.titel}{s.erst_lauf === letzter && <span className="badge badge-red" style={{ marginLeft: 6 }}>neu</span>}</td>
        <td><Aenderung s={s} /></td>
        <td><Spur verlauf={s.verlauf} /></td>
        <td className="td-muted" style={{ whiteSpace: 'nowrap' }}>
          {s.fehlt_seit > 0 ? `seit ${s.fehlt_seit} Läufen weg` : `${s.serie}× in Folge`}
        </td>
        <td style={{ whiteSpace: 'nowrap' }}>{s.aufgabe ? <span className="badge badge-info">{s.aufgabe}</span> : ''}</td>
      </tr>
      {auf && (
        <tr><td colSpan={6}>
          <div style={{ fontSize: 12, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', marginBottom: 6 }}>
            <span className="mono">{s.test}</span>
            <span className="td-muted">· {s.art}{s.wo ? ` · ${s.wo}` : ''} · zuerst #{s.erst_lauf}, zuletzt #{s.letzt_lauf}, {s.laeufe} Läufe</span>
            <span style={{ marginLeft: 'auto' }}><Einstufung s={s} reload={reload} /></span>
          </div>
          <pre className="mono" style={{ fontSize: 11, maxHeight: 260, overflow: 'auto', whiteSpace: 'pre-wrap', margin: 0 }}>{s.text}</pre>
        </td></tr>
      )}
    </>
  );
}

function Uebersicht({ tickets, setTickets }) {
  const [d, setD] = useState(null);
  const [offen, setOffen] = useState(null);
  const [mehr, setMehr] = useState({ hinweis: false, weg: false });
  const schmal = useSchmal();
  const load = useCallback(() => api.getSpukUebersicht().then(setD).catch((e) => toast(e.message, 'error')), []);
  useEffect(() => { load(); }, [load]);
  if (!d) return <div style={box}><div className="loading-text">Lade Übersicht…</div></div>;
  const l = d.letzter;
  const letzter = l ? l.id : 0;
  const aktiv = d.stellen.filter((s) => s.fehlt_seit === 0 && s.stufe !== 'ignoriert');
  const neu = aktiv.filter((s) => s.erst_lauf === letzter);
  const offenWichtig = aktiv.filter((s) => s.erst_lauf !== letzter && (s.stufe === 'fehler' || s.stufe === 'warnung'));
  const offenHinweis = aktiv.filter((s) => s.erst_lauf !== letzter && s.stufe === 'hinweis');
  const weg = d.stellen.filter((s) => s.fehlt_seit > 0 && s.stufe !== 'ignoriert' && (s.stufe !== 'hinweis' || s.aufgabe));
  const ignoriert = d.stellen.filter((s) => s.stufe === 'ignoriert' && s.fehlt_seit === 0);
  const mitTicket = aktiv.filter((s) => s.aufgabe).length;
  const tabelle = (liste) => (schmal ? (
    <div style={{ marginBottom: 6, borderBottom: '1px solid var(--border)' }}>
      {liste.map((s) => <StelleKarte key={s.schluessel} s={s} letzter={letzter} reload={load} offen={offen} setOffen={setOffen} />)}
    </div>
  ) : (
    <table className="data-table" style={{ fontSize: 12, marginBottom: 6 }}>
      <thead><tr><th style={{ width: 80 }}>Stufe</th><th>Was</th><th>Zahl</th><th>Verlauf</th><th>Stand</th><th>Ticket</th></tr></thead>
      <tbody>{liste.map((s) => <Stelle key={s.schluessel} s={s} letzter={letzter} reload={load} offen={offen} setOffen={setOffen} />)}</tbody>
    </table>
  ));
  const kopf = (titel, n, zusatz) => (
    <div style={{ display: 'flex', gap: 8, alignItems: 'center', margin: '12px 0 4px' }}>
      <strong style={{ fontSize: 13 }}>{titel}</strong><span className="badge badge-neutral">{n}</span>
      {zusatz}
    </div>
  );
  const zahl = (n, text, klasse) => (
    <span className={`badge ${klasse}`} style={schmal ? { fontSize: 11, padding: '3px 8px' } : undefined}>{n} {text}</span>
  );
  return (
    <div style={schmal ? { ...box, padding: 14 } : box}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 16, flexWrap: 'wrap', alignItems: 'flex-start' }}>
        <div style={{ flex: '1 1 320px', minWidth: 0 }}>
          <h3 style={h3}>Übersicht</h3>
          {l ? (
            <>
              <div style={{ fontSize: schmal ? 13 : 14, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                <span>Lauf #{l.id} · {zeit(l.beginn)}</span>
                {zahl(`${l.bestanden}/${l.bestanden + l.fehler}`, 'bestanden', l.fehler ? 'badge-red' : 'badge-green')}
              </div>
              <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center', marginTop: 6 }}>
                {zahl(neu.length, 'neu', neu.length ? 'badge-red' : 'badge-neutral')}
                {zahl(offenWichtig.length, `offen · ${mitTicket} mit Ticket`, 'badge-warn')}
                {zahl(weg.length, 'verschwunden', 'badge-dim')}
              </div>
            </>
          ) : <div className="td-muted" style={{ fontSize: 13 }}>Noch kein Lauf.</div>}
          {schmal ? (
            <details style={{ marginTop: 6, fontSize: 12 }} className="td-muted">
              <summary style={{ cursor: 'pointer' }}>Wie funktioniert das?</summary>
              Gleiche Funde werden über die Nächte zusammengefasst. Warnungen und rote Tests kommen nach 2 Läufen in Folge als Ticket in den
              Eingang{d.epic ? <> (Epic <strong>{d.epic}</strong>)</> : null}; der Nachtspuk kommentiert dort, wenn sich die Zahl deutlich ändert
              oder der Fund 3 Läufe lang weg ist. Erledigt setzt ein Mensch.
            </details>
          ) : (
            <div className="td-muted" style={{ fontSize: 12, marginTop: 6, maxWidth: 720 }}>
              Gleiche Funde werden über die Nächte zusammengefasst. Warnungen und rote Tests kommen nach 2 Läufen in Folge als Ticket in den
              Eingang{d.epic ? <> (Epic <strong>{d.epic}</strong>)</> : null}; der Nachtspuk kommentiert dort, wenn sich die Zahl deutlich ändert
              oder der Fund 3 Läufe lang weg ist. Erledigt setzt ein Mensch.
            </div>
          )}
        </div>
        <div style={{ display: 'flex', flexDirection: schmal ? 'row' : 'column', alignItems: schmal ? 'center' : 'flex-end', gap: 10,
          width: schmal ? '100%' : undefined, justifyContent: 'space-between' }}>
          <Kurve kurve={schmal ? d.kurve.slice(-14) : d.kurve} />
          <label style={{ display: 'flex', gap: 6, alignItems: 'center', fontSize: 12, cursor: 'pointer', whiteSpace: 'nowrap' }}>
            <input type="checkbox" checked={tickets} onChange={() => setTickets(!tickets)} /> Tickets anlegen
          </label>
        </div>
      </div>

      {neu.length > 0 && <>{kopf('Neu im letzten Lauf', neu.length)}{tabelle(neu)}</>}
      {kopf('Offen', offenWichtig.length)}
      {offenWichtig.length ? tabelle(offenWichtig) : <div className="td-muted" style={{ fontSize: 12 }}>Keine offenen Warnungen oder Fehler.</div>}
      {kopf('Hinweise', offenHinweis.length, (
        <button className="btn btn-ghost btn-xs" onClick={() => setMehr({ ...mehr, hinweis: !mehr.hinweis })}>{mehr.hinweis ? 'einklappen' : 'zeigen'}</button>
      ))}
      {mehr.hinweis && tabelle(offenHinweis)}
      {kopf('Verschwunden', weg.length, (
        <button className="btn btn-ghost btn-xs" onClick={() => setMehr({ ...mehr, weg: !mehr.weg })}>{mehr.weg ? 'einklappen' : 'zeigen'}</button>
      ))}
      {mehr.weg && tabelle(weg)}
      {ignoriert.length > 0 && (
        <div className="td-muted" style={{ fontSize: 12, marginTop: 6 }}>
          Ignoriert: {ignoriert.map((s) => s.titel).join(' · ')}
        </div>
      )}
    </div>
  );
}

// ── Quests ────────────────────────────────────────────────────────────────────
const ART = {
  'kein-abnehmer': 'Niemand nimmt sie ab', 'ziel-fehlt': 'Ziel gibt es nicht', 'gegenstand-fehlt': 'Gegenstand gibt es nicht',
  'kette-kaputt': 'Questkette kaputt', zeichensalat: 'Kaputte Umlaute', 'geber-ohne-spawn': 'Geber nicht in der Welt',
  'abnehmer-ohne-spawn': 'Abnehmer nicht in der Welt', 'ziel-ohne-spawn': 'Ziel nicht in der Welt', 'nicht-uebersetzt': 'Nicht übersetzt',
  'kein-geber': 'Kein Questgeber', 'gegenstand-unerreichbar': 'Gegenstand nicht erhältlich',
  'bots-abgabe-klemmt': 'Bots können nicht abgeben', 'bots-scheitern': 'Bots scheitern', 'bots-haengen': 'Bots schließen nie ab',
};
const SCHWERE = { fehler: 'badge-red', warnung: 'badge-warn', hinweis: 'badge-dim' };
const SCHRITT = {
  'geber-finden': 'Geber nicht gefunden', 'geber-bietet-an': 'Geber bietet nicht an', annehmen: 'Annehmen klappt nicht',
  erfuellen: 'Erfüllen klappt nicht', 'abnehmer-finden': 'Abnehmer nicht gefunden', abgeben: 'Abgabe klappt nicht',
};

function Quests() {
  const [d, setD] = useState(null);
  const [art, setArt] = useState('');
  const [q, setQ] = useState('');
  const [suche, setSuche] = useState('');
  const [seite, setSeite] = useState(0);
  const [tab, setTab] = useState('befunde');
  useEffect(() => {
    api.getSpukQuests({ art, q: suche, seite }).then(setD).catch((e) => toast(e.message, 'error'));
  }, [art, suche, seite]);
  if (!d) return <div style={box}><div className="loading-text">Lade Quests…</div></div>;
  const wh = 'https://www.wowhead.com/classic/de/quest=';
  const pr = d.probe || {};
  return (
    <div style={box}>
      <h3 style={h3}>Quests</h3>
      <div className="td-muted" style={{ fontSize: 13, marginBottom: 10 }}>
        Stufe 1 prüft jede Nacht alle spielbaren Quests in den Daten, Stufe 2 schaut, woran die Bots scheitern, Stufe 3 lässt
        Geister reihum eine Stichprobe annehmen und abgeben. „Fehler“ sind sicher kaputt, „Warnung“ wahrscheinlich, „Hinweis“
        nur verdächtig (oft per Skript gelöst). Rot wird ein Lauf nur bei <strong>neuen</strong> Fehlern.
      </div>
      <div style={{ display: 'flex', gap: 6, marginBottom: 10 }}>
        <button className={`btn btn-xs ${tab === 'befunde' ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setTab('befunde')}>Befunde ({d.arten.reduce((a, x) => a + x.n, 0)})</button>
        <button className={`btn btn-xs ${tab === 'probe' ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setTab('probe')}>
          Probe ({pr.geprueft || 0} geprüft · {pr.ok || 0} ok · {pr.fehler || 0} Fehler)
        </button>
      </div>

      {tab === 'befunde' ? (
        <>
          <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', marginBottom: 10 }}>
            <button className={`btn btn-xs ${art === '' ? 'btn-primary' : 'btn-ghost'}`} onClick={() => { setArt(''); setSeite(0); }}>alle</button>
            {d.arten.map((a) => (
              <button key={a.art} className={`btn btn-xs ${art === a.art ? 'btn-primary' : 'btn-ghost'}`} onClick={() => { setArt(a.art); setSeite(0); }}>
                <span className={`badge ${SCHWERE[a.schwere]}`} style={{ marginRight: 4 }}>{a.n}</span>{ART[a.art] || a.art}
                {a.neu > 0 && <span className="badge badge-red" style={{ marginLeft: 4 }}>+{a.neu} neu</span>}
              </button>
            ))}
          </div>
          <form style={{ display: 'flex', gap: 6, marginBottom: 8 }} onSubmit={(e) => { e.preventDefault(); setSuche(q); setSeite(0); }}>
            <input placeholder="Quest-ID oder Titel" value={q} onChange={(e) => setQ(e.target.value)} style={{ width: 240 }} />
            <button className="btn btn-secondary btn-xs" type="submit">Suchen</button>
            <span className="td-muted" style={{ fontSize: 12, alignSelf: 'center' }}>{d.gesamt} Treffer</span>
          </form>
          <div style={{ overflowX: 'auto' }}><table className="data-table" style={{ fontSize: 12 }}>
            <thead><tr><th>Quest</th><th>Titel</th><th>Befund</th><th>Detail</th><th>seit</th></tr></thead>
            <tbody>
              {d.befunde.map((b) => (
                <tr key={`${b.quest}/${b.art}`}>
                  <td className="mono"><a href={wh + b.quest} target="_blank" rel="noreferrer" style={{ color: 'var(--gold)' }}>{b.quest}</a></td>
                  <td>{b.titel}</td>
                  <td><span className={`badge ${SCHWERE[b.schwere]}`}>{ART[b.art] || b.art}</span></td>
                  <td className="td-muted">{b.detail}</td>
                  <td className="td-muted" style={{ whiteSpace: 'nowrap' }}>{b.zuerst}</td>
                </tr>
              ))}
            </tbody>
          </table></div>
          {d.gesamt > 100 && (
            <div style={{ display: 'flex', gap: 6, marginTop: 8, alignItems: 'center', fontSize: 12 }}>
              <button className="btn btn-ghost btn-xs" disabled={seite === 0} onClick={() => setSeite(seite - 1)}>‹ zurück</button>
              <span>Seite {seite + 1} von {Math.ceil(d.gesamt / 100)}</span>
              <button className="btn btn-ghost btn-xs" disabled={(seite + 1) * 100 >= d.gesamt} onClick={() => setSeite(seite + 1)}>weiter ›</button>
            </div>
          )}
        </>
      ) : (
        <div style={{ overflowX: 'auto' }}><table className="data-table" style={{ fontSize: 12 }}>
          <thead><tr><th>Quest</th><th>Titel</th><th>Ergebnis</th><th>Woran</th><th>Seite</th><th>geprüft</th><th>ok bisher</th></tr></thead>
          <tbody>
            {d.letzte.map((p) => (
              <tr key={p.quest}>
                <td className="mono"><a href={wh + p.quest} target="_blank" rel="noreferrer" style={{ color: 'var(--gold)' }}>{p.quest}</a></td>
                <td>{p.titel}</td>
                <td><span className={`badge ${p.ergebnis === 'ok' ? 'badge-green' : 'badge-red'}`}>{p.ergebnis === 'ok' ? 'ok' : 'Fehler'}</span></td>
                <td className="td-muted">{p.schritt ? `${SCHRITT[p.schritt] || p.schritt}: ${p.detail}` : ''}</td>
                <td>{p.geist}</td>
                <td style={{ whiteSpace: 'nowrap' }}>{zeit(p.zuletzt)}</td>
                <td>{p.ok_bisher}/{p.anzahl}</td>
              </tr>
            ))}
          </tbody>
        </table></div>
      )}
    </div>
  );
}

// ── Läufe ─────────────────────────────────────────────────────────────────────
function Lauf({ id, onClose }) {
  const [d, setD] = useState(null);
  const [offen, setOffen] = useState(null);
  const [filter, setFilter] = useState('alle');
  useEffect(() => {
    let t;
    const load = () => api.getSpukLauf(id).then((x) => { setD(x); if (x.lauf.status === 'laeuft') t = setTimeout(load, 10000); })
      .catch((e) => toast(e.message, 'error'));
    load();
    return () => clearTimeout(t);
  }, [id]);
  if (!d) return <div style={box}><div className="loading-text">Lade Lauf…</div></div>;
  const l = d.lauf;
  const erg = d.ergebnisse.filter((e) => filter === 'alle' || e.ergebnis === filter);
  return (
    <div style={box}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' }}>
        <div>
          <h3 style={h3}>Lauf #{l.id} · {zeit(l.beginn)}</h3>
          <div style={{ fontSize: 13, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
            <span className={`badge ${STATUS[l.status][1]}`}>{STATUS[l.status][0]}</span>
            <span>{l.bestanden} bestanden · {l.fehler} Fehler · {l.uebersprungen} übersprungen · {l.funde} Funde · {dauer(l.dauer_s)}</span>
            <span className="td-muted">· {ERW[l.erweiterung]} · ausgelöst: {l.ausloeser || '—'}</span>
          </div>
          {l.ansage && <div className="td-muted" style={{ fontSize: 12, marginTop: 4, fontStyle: 'italic' }}>„{l.ansage}“</div>}
        </div>
        <button className="btn btn-ghost btn-sm" onClick={onClose}>Schließen</button>
      </div>

      <div style={{ display: 'flex', gap: 6, margin: '12px 0 6px' }}>
        {['alle', 'fehler', 'uebersprungen', 'bestanden'].map((f) => (
          <button key={f} className={`btn btn-xs ${filter === f ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setFilter(f)}>
            {f === 'alle' ? `alle (${d.ergebnisse.length})` : `${ERG[f][0]} (${d.ergebnisse.filter((e) => e.ergebnis === f).length})`}
          </button>
        ))}
      </div>
      <div style={{ overflowX: 'auto' }}><table className="data-table" style={{ fontSize: 12 }}>
        <thead><tr><th>Test</th><th>Gruppe</th><th>Ergebnis</th><th style={{ textAlign: 'right' }}>Dauer</th></tr></thead>
        <tbody>
          {erg.map((e) => (
            <React.Fragment key={e.name}>
              <tr style={{ cursor: e.ausgabe ? 'pointer' : 'default' }} onClick={() => e.ausgabe && setOffen(offen === e.name ? null : e.name)}>
                <td className="mono">{e.ausgabe ? (offen === e.name ? '▾ ' : '▸ ') : ''}{kurz(e.name)}</td>
                <td className="td-muted">{e.gruppe || e.suite}</td>
                <td><span className={`badge ${ERG[e.ergebnis][1]}`}>{ERG[e.ergebnis][0]}</span></td>
                <td style={{ textAlign: 'right' }}>{e.dauer_s < 60 ? `${Math.round(e.dauer_s)} s` : `${Math.round(e.dauer_s / 60)} min`}</td>
              </tr>
              {offen === e.name && (
                <tr><td colSpan={4}>
                  <pre className="mono" style={{ fontSize: 11, maxHeight: 320, overflow: 'auto', whiteSpace: 'pre-wrap', margin: 0 }}>{e.ausgabe}</pre>
                </td></tr>
              )}
            </React.Fragment>
          ))}
        </tbody>
      </table></div>

      {d.funde.length > 0 && (
        <>
          <h3 style={{ ...h3, marginTop: 16 }}>Funde ({d.funde.length})</h3>
          <div className="td-muted" style={{ fontSize: 12, marginBottom: 6 }}>Auffälligkeiten, die den Test nicht scheitern lassen: langsam, englische Texte, Log-Fehler, Sicherheit … Zusammengefasst über alle Nächte in der Übersicht.</div>
          <div style={{ overflowX: 'auto' }}><table className="data-table" style={{ fontSize: 12 }}>
            <thead><tr><th>Stufe</th><th>Test</th><th>Wo</th><th>Was</th><th>Ticket</th></tr></thead>
            <tbody>
              {d.funde.map((f, i) => (
                <tr key={i}>
                  <td style={{ whiteSpace: 'nowrap' }}>
                    {f.schwere ? <span className={`badge ${STUFE[f.schwere][1]}`}>{STUFE[f.schwere][0]}</span> : <span className="badge badge-neutral">{f.art}</span>}
                    {f.erst_lauf === l.id && <span className="badge badge-red" style={{ marginLeft: 4 }}>neu</span>}
                  </td>
                  <td className="mono">{kurz(f.test)}</td><td>{f.wo}</td><td>{f.text}</td>
                  <td>{f.aufgabe ? <span className="badge badge-info">{f.aufgabe}</span> : ''}</td>
                </tr>
              ))}
            </tbody>
          </table></div>
        </>
      )}
      {l.ordner && <div className="td-muted mono" style={{ fontSize: 11, marginTop: 10 }}>Mitschnitte auf dem Server: {l.ordner}</div>}
    </div>
  );
}

function Laeufe({ data, onOpen }) {
  return (
    <div style={box}>
      <h3 style={h3}>Läufe</h3>
      {data.laeufe.length === 0 ? <div className="td-muted" style={{ fontSize: 13 }}>Noch kein Spuk.</div> : (
        <div style={{ overflowX: 'auto' }}><table className="data-table" style={{ fontSize: 12 }}>
          <thead><tr><th>#</th><th>Beginn</th><th>Status</th><th>Ergebnis</th><th>Funde</th><th>Dauer</th><th>Ausgelöst</th></tr></thead>
          <tbody>
            {data.laeufe.map((l) => (
              <tr key={l.id} style={{ cursor: 'pointer' }} onClick={() => onOpen(l.id)}>
                <td>{l.id}</td>
                <td>{zeit(l.beginn)}</td>
                <td><span className={`badge ${STATUS[l.status][1]}`}>{STATUS[l.status][0]}</span></td>
                <td>
                  <span style={{ color: 'var(--green, #3fb950)' }}>{l.bestanden}</span>
                  {' / '}<span style={{ color: l.fehler ? 'var(--red, #f85149)' : undefined }}>{l.fehler}</span>
                  {l.uebersprungen ? <span className="td-muted"> / {l.uebersprungen}</span> : null}
                </td>
                <td>{l.funde}</td>
                <td>{dauer(l.dauer_s)}</td>
                <td className="td-muted">{l.ausloeser}</td>
              </tr>
            ))}
          </tbody>
        </table></div>
      )}
    </div>
  );
}

export default function SpukPage() {
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [lauf, setLauf] = useState(null);
  const [auswahl, setAuswahl] = useState([]);
  const load = useCallback(async () => {
    try { setData(await api.getSpuk()); setError(''); } catch (e) { setError(e.message); }
  }, []);
  useEffect(() => {
    load();
    const t = setInterval(load, 15000);
    return () => clearInterval(t);
  }, [load]);

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Nachtspuk</h2>
          <p className="page-sub">Nächtliche Funktions- und Systemtests als Weltereignis: starten, auswählen, auswerten</p>
        </div>
        <button className="btn btn-secondary" onClick={load}>Aktualisieren</button>
      </div>
      {error && <div className="alert alert-error">{error}</div>}
      {!data ? <div className="loading-text">Lade…</div> : (
        <>
          <Steuerung data={data} reload={load} auswahl={auswahl} />
          <Uebersicht key={data.laeufe[0]?.id} tickets={data.settings.spuk_tickets !== '0'} setTickets={async (an) => {
            try { await api.updateSpukEinstellungen({ tickets: an }); toast(an ? 'Tickets werden angelegt' : 'Keine Tickets mehr'); await load(); }
            catch (e) { toast(e.message, 'error'); }
          }} />
          {lauf && <Lauf id={lauf} onClose={() => setLauf(null)} />}
          <Laeufe data={data} onOpen={setLauf} />
          <Quests />
          <Katalog data={data} reload={load} auswahl={auswahl} setAuswahl={setAuswahl} />
        </>
      )}
    </div>
  );
}
