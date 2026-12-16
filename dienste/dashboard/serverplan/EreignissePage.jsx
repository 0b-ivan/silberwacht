import React, { useState, useEffect, useCallback, useMemo } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

// Weltereignisse: alle Einträge aus game_event mit Zustand und Termin, Start/Stopp von Hand,
// Fortschritts-Ereignisse (Ahn'Qiraj, Sonnenwind, Geißel-Invasion) und Arena-Saison. Befehle gehen per SOAP an die Welt.

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 4px', fontSize: 15, color: 'var(--gold)' };
const hint = { fontSize: 13, marginBottom: 12, maxWidth: 760 };
const ART = {
  feiertag: ['Feiertag', 'badge-info', 'Läuft jedes Jahr zu seinem Termin von selbst.'],
  kalender: ['Kalender', 'badge-info', 'Läuft regelmäßig von selbst (Tageszeit, Woche, Monat).'],
  hand: ['Von Hand', 'badge-warn', 'Startet nie von selbst – nur hier oder mit .event start.'],
  fortschritt: ['Fortschritt', 'badge-dim', 'Steuert der Server selbst (Weltzustand, Quests, Abgaben). Von Hand schalten bringt den Ablauf durcheinander.'],
  arena: ['Arena', 'badge-dim', 'Arena-Saisons: es läuft immer genau eine, umstellen unten bei „Arena-Saison“.'],
  abgelaufen: ['Abgelaufen', 'badge-dim', 'Einmaliges Ereignis, dessen Zeitraum vorbei ist. Startet nicht mehr von selbst – „Starten“ lässt es noch einmal für seine Dauer laufen (längstens bis zum nächsten Neustart der Welt).'],
};
const FILTER = [['alle', 'Alle'], ['aktiv', 'Aktiv'], ['hand', 'Von Hand'], ['feiertag', 'Feiertage'], ['kalender', 'Kalender'], ['fortschritt', 'Fortschritt'], ['arena', 'Arena'], ['abgelaufen', 'Abgelaufen']];

function zeit(ms) {
  if (!ms) return '—';
  return new Date(ms).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}
function dauer(min) {
  if (!min) return '—';
  if (min < 120) return `${min} min`;
  if (min < 2880) return `${Math.round(min / 60)} Std`;
  return `${Math.round(min / 1440)} Tage`;
}

// ── Detailansicht (Klick auf eine Zeile) ─────────────────────────────────────
const QUALI = ['poor', 'common', 'uncommon', 'rare', 'epic', 'legendary', 'artifact', 'heirloom'];
// unsichtbare Skript-Helfer: deutscher Name ist oft irreführend („Flame Bunny“ heißt deutsch „Der kopflose Reiter“)
const HELFER = /\[DN[DT]\]|\bbunny\b|trigger|controller|\binvisible\b/i;
const abschnitt = { margin: '18px 0 6px', fontSize: 13, fontWeight: 600, color: 'var(--gold)', textTransform: 'uppercase', letterSpacing: 0.5 };
const kachel = { flex: '1 1 84px', background: 'var(--surface2)', borderRadius: 'var(--radius)', padding: '8px 12px' };

function Liste({ titel, anzahl, gesamt, offen, children }) {
  return (
    <details open={offen} style={{ marginTop: 10 }}>
      <summary style={{ cursor: 'pointer', fontWeight: 600 }}>
        {titel} <span className="td-muted" style={{ fontWeight: 400 }}>({gesamt != null ? `${gesamt} im Spiel` : anzahl})</span>
      </summary>
      <div className="table-wrap" style={{ marginTop: 6 }}>{children}</div>
    </details>
  );
}
function SpawnTabelle({ rows, stufe }) {
  return (
    <table className="data-table">
      <thead><tr><th>Name</th>{stufe && <th>Stufe</th>}<th>Karte</th><th style={{ textAlign: 'right' }}>Anzahl</th></tr></thead>
      <tbody>
        {rows.map((x) => {
          const helfer = HELFER.test(x.original);
          return (
            <tr key={`${x.entry}-${x.map}`} style={helfer ? { opacity: 0.6 } : undefined}>
              <td>
                {x.name}
                {helfer && <span className="badge badge-dim" style={{ marginLeft: 6 }} title="Unsichtbarer Hilfs-NPC, steuert Skripte oder Effekte">Hilfs-NPC</span>}
                {x.name !== x.original && <div className="td-muted" style={{ fontSize: 11 }}>{x.original}</div>}
              </td>
              {stufe && <td className="td-muted">{x.minlevel === x.maxlevel ? x.minlevel : `${x.minlevel}–${x.maxlevel}`}</td>}
              <td className="td-muted">{x.karte}</td>
              <td className="mono" style={{ textAlign: 'right' }}>{x.anzahl}</td>
            </tr>
          );
        })}
      </tbody>
    </table>
  );
}

const datum = (ms) => (ms ? new Date(ms).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '—');
const zahl1 = (x) => (x == null ? '—' : x.toLocaleString('de-DE', { maximumFractionDigits: 1 }));
const lang = (min) => (min == null ? '—' : min < 1 ? '< 1 min' : dauer(min));

// Statistik aus dem Protokoll (sw_ereignis_lauf): Läufe, Dauer, wer online war, Saison-Quests
function Statistik({ s, saisonQuests }) {
  if (!s) return <div className="td-muted" style={{ fontSize: 13 }}>Protokoll nicht verfügbar.</div>;
  const j = s.jahr;
  if (!s.laeufe.length) {
    return (
      <div className="td-muted" style={{ fontSize: 13 }}>
        {s.protokoll_seit ? `Seit ${datum(s.protokoll_seit)} (Beginn des Protokolls) nicht gelaufen.` : 'Noch keine Daten – das Protokoll zählt ab jetzt jede Minute mit.'}
      </div>
    );
  }
  const vergleich = (wert, normal) => {
    if (wert == null || !normal) return null;
    const p = Math.round(((wert - normal) / normal) * 100);
    return <span style={{ color: p > 5 ? 'var(--green)' : p < -5 ? 'var(--red)' : 'var(--text-dim)', fontSize: 12 }}>{p > 0 ? '+' : ''}{p} % ggü. sonst</span>;
  };
  const kacheln = [
    ['Läufe', j.laeufe, j.von_hand ? `${j.von_hand} davon von Hand` : null],
    ['Gesamtdauer', lang(j.minuten), j.laeufe > 1 ? `Ø ${lang(Math.round(j.minuten / j.laeufe))}` : null],
    ['Ø Spieler online', zahl1(j.spieler_schnitt), vergleich(j.spieler_schnitt, s.normal.spieler)],
    ['Ø Bots online', zahl1(j.bots_schnitt), vergleich(j.bots_schnitt, s.normal.bots)],
  ];
  if (saisonQuests) kacheln.push(['mit Saison-Quests', `${j.quest_spieler ?? 0} / ${j.quest_bots ?? 0}`, 'Spieler / Bots (Höchststand)']);
  return (
    <>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        {kacheln.map(([l, w, u]) => (
          <div key={l} style={kachel}>
            <div style={{ fontSize: 18, fontWeight: 600 }}>{w}</div>
            <div className="td-muted" style={{ fontSize: 12 }}>{l}</div>
            {u && <div className="td-muted" style={{ fontSize: 12 }}>{u}</div>}
          </div>
        ))}
      </div>
      <div className="td-muted" style={{ fontSize: 12, margin: '6px 0 0' }}>
        Letzte 365 Tage, Protokoll seit {datum(s.protokoll_seit)}. „Sonst“ = Durchschnitt aller Minuten
        {s.normal.spieler != null && ` (${zahl1(s.normal.spieler)} Spieler, ${zahl1(s.normal.bots)} Bots)`}.
      </div>
      <Liste titel="Letzte Läufe" anzahl={s.laeufe.length} offen={s.laeufe.length <= 8}>
        <table className="data-table" style={{ fontSize: 13 }}>
          <thead><tr><th>Beginn</th><th>Dauer</th><th>Spieler Ø / max</th><th>Bots Ø</th>{saisonQuests && <th>Quests</th>}<th></th></tr></thead>
          <tbody>
            {s.laeufe.map((l) => (
              <tr key={l.beginn}>
                <td style={{ whiteSpace: 'nowrap' }} title={l.beginn_genau ? undefined : 'Lief schon, als das Protokoll zu zählen anfing – echter Beginn früher'}>
                  {!l.beginn_genau && <span className="td-muted">vor </span>}{zeit(l.beginn)}
                </td>
                <td style={{ whiteSpace: 'nowrap' }}>{l.ende ? lang(l.minuten) : <span className="badge badge-green">läuft</span>}</td>
                <td>{zahl1(l.spieler_schnitt)} / {l.spieler_max}</td>
                <td>{zahl1(l.bots_schnitt)}</td>
                {saisonQuests && <td>{l.quest_spieler} / {l.quest_bots}</td>}
                <td className="td-muted" style={{ fontSize: 12 }}>
                  {l.von && <span>von {l.von}</span>}
                  {l.ende_grund === 'welt_aus' && <span title="Welt wurde heruntergefahren oder ist abgestürzt"> · Welt aus</span>}
                  {l.ende_grund === 'unbekannt' && <span title="Dashboard war zwischendurch aus – Ende liegt irgendwo danach"> · Ende ungenau</span>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </Liste>
    </>
  );
}

function EreignisDetail({ id, onClose, onOpen, aktion, busy, weltFehler }) {
  const [d, setD] = useState(null);
  const [err, setErr] = useState(null);
  const laden = useCallback(async () => {
    try { setD(await api.getEreignis(id)); setErr(null); } catch (e) { setErr(e.message); }
  }, [id]);
  useEffect(() => { setD(null); laden(); }, [laden]);
  useEffect(() => {
    const esc = (e) => { if (e.key === 'Escape') onClose(); };
    window.addEventListener('keydown', esc);
    return () => window.removeEventListener('keydown', esc);
  }, [onClose]);

  const schalten = async (was) => { await aktion(was, id, `„${d.name}“ ${was === 'start' ? 'jetzt starten' : 'beenden'}?${d.art === 'fortschritt' ? '\n\nAchtung: wird vom Server gesteuert.' : ''}${was === 'start' && d.erw ? `\n\nInhalt aus ${d.erw} – bei Stufe 60 nicht erreichbar.` : ''}`); laden(); };

  let inhalt;
  if (err) inhalt = <div className="alert alert-error">{err}</div>;
  else if (!d) inhalt = <div className="loading-text">Lade Ereignis {id} …</div>;
  else {
    const neu = d.kreaturen.filter((x) => !x.weg); const neuObj = d.objekte.filter((x) => !x.weg);
    const weg = d.kreaturen.filter((x) => x.weg); const wegObj = d.objekte.filter((x) => x.weg);
    const r = d.roh;
    const haendler = d.haendler.reduce((m, x) => { (m[x.haendler] ||= []).push(x); return m; }, {});
    // alle Spawns in Scherbenwelt (530) / Nordend (571): auf einem Stufe-60-Server praktisch unsichtbar
    const karten = new Set([...neu, ...neuObj].map((x) => x.map));
    const fern = !d.erw && karten.size > 0 && [...karten].every((m) => m === 530 || m === 571)
      ? [...karten].map((m) => (m === 530 ? 'der Scherbenwelt' : 'Nordend')).join(' und ') : null;
    const nichts = !d.zahl.kreaturen && !d.zahl.objekte && !d.zahl.kreaturen_weg && !d.zahl.objekte_weg && !d.quests.length
      && !d.haendler.length && !d.flags.length && !d.schlachtfelder.length && !d.pools.length && !d.arena.length;
    inhalt = (
      <div style={{ width: '100%', alignSelf: 'stretch' }}>
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center' }}>
          <span className={`badge ${ART[d.art][1]}`}>{ART[d.art][0]}</span>
          {d.erw && <span className="badge badge-dim">{d.erw}</span>}
          {d.aktiv != null && <span className={`badge ${d.aktiv ? 'badge-green' : 'badge-dim'}`}>{d.aktiv ? 'Aktiv' : 'Aus'}</span>}
          <span className="td-muted" style={{ fontSize: 13 }}>{ART[d.art][2]}{d.erw && ` Inhalt aus ${d.erw} – bei Stufe 60 nicht erreichbar.`}</span>
        </div>
        {d.beschreibung && <p style={{ marginTop: 12, marginBottom: 0, maxWidth: 760, lineHeight: 1.5 }}>{d.beschreibung}</p>}
        {fern && (
          <div className="alert alert-info" style={{ marginTop: 12 }}>
            Alles, was dieses Ereignis erscheinen lässt, liegt in {fern} – auf einem Server mit Stufe 60 kommt dort niemand hin.
          </div>
        )}
        {d.art === 'abgelaufen' && d.aktiv && (
          <div className="alert alert-warning" style={{ marginTop: 12 }}>
            Läuft, obwohl sein Zeitraum vorbei ist – jemand hat es von Hand gestartet. Es endet nach seiner Dauer von selbst, vorher mit „Beenden“ oder beim nächsten Neustart der Welt.
          </div>
        )}

        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 14 }}>
          {[['Kreaturen', d.zahl.kreaturen], ['Objekte', d.zahl.objekte], ['verschwinden', d.zahl.kreaturen_weg + d.zahl.objekte_weg],
            ['Quests', d.quests.length], ['Händlerware', d.haendler.length]].map(([l, n]) => (
            <div key={l} style={kachel}><div style={{ fontSize: 20, fontWeight: 600, color: n ? 'var(--text)' : 'var(--text-dim)' }}>{n}</div><div className="td-muted" style={{ fontSize: 12 }}>{l}</div></div>
          ))}
        </div>

        <div style={abschnitt}>Termine</div>
        <div style={{ fontSize: 13 }}>
          {d.aktiv && d.wechsel_text && <div>Läuft bis {d.wechsel_text.split(' ')[0].split('-').reverse().join('.')} {d.wechsel_text.split(' ')[1]}</div>}
          {d.termine.length > 0 && (
            <ul style={{ margin: '4px 0', paddingLeft: 18 }}>
              {d.termine.map((t, i) => (
                <li key={i}>{t.beginn_text ? `${t.beginn_text} – ${t.ende_text}` : `${zeit(t.beginn)} – ${zeit(t.ende)}`}</li>
              ))}
            </ul>
          )}
          {r.holiday > 0 && d.termine.length === 1 && <div className="td-muted">Feiertag – das Datum rechnet der Server jedes Jahr neu aus.</div>}
          {!d.termine.length && (d.art === 'abgelaufen'
            ? <div className="td-muted">Einmalig {zeit(r.start_ms)} – {zeit(r.end_ms)}, kommt nicht wieder.</div>
            : <div className="td-muted">Kein fester Termin.</div>)}
          {r.takt_min > 0 && r.start_ms < r.end_ms && r.holiday === 0 && d.art !== 'abgelaufen' && (
            <div className="td-muted">Alle {dauer(r.takt_min)}, jeweils {dauer(r.dauer_min)}.</div>
          )}
        </div>

        {nichts && (
          <div className="td-muted" style={{ marginTop: 14, fontSize: 13 }}>
            Ändert selbst nichts an der Welt (keine Spawns, Quests oder Händlerware). Solche Einträge sind Auslöser für Skripte,
            Zeitgeber für andere Ereignisse oder Überbleibsel.
          </div>
        )}

        {(neu.length > 0 || neuObj.length > 0) && <div style={abschnitt}>Was erscheint</div>}
        {neu.length > 0 && <Liste titel="Kreaturen" anzahl={neu.length} gesamt={d.zahl.kreaturen} offen={neu.length <= 12}><SpawnTabelle rows={neu} stufe /></Liste>}
        {neuObj.length > 0 && <Liste titel="Objekte" anzahl={neuObj.length} gesamt={d.zahl.objekte} offen={neuObj.length <= 8}><SpawnTabelle rows={neuObj} /></Liste>}

        {(weg.length > 0 || wegObj.length > 0) && <div style={abschnitt}>Was verschwindet, solange es läuft</div>}
        {weg.length > 0 && <Liste titel="Kreaturen" anzahl={weg.length} gesamt={d.zahl.kreaturen_weg} offen={weg.length <= 12}><SpawnTabelle rows={weg} stufe /></Liste>}
        {wegObj.length > 0 && <Liste titel="Objekte" anzahl={wegObj.length} gesamt={d.zahl.objekte_weg} offen={wegObj.length <= 8}><SpawnTabelle rows={wegObj} /></Liste>}

        {d.quests.length > 0 && (
          <>
            <div style={abschnitt}>Quests</div>
            <Liste titel="Nur während des Ereignisses" anzahl={d.quests.length} offen={d.quests.length <= 12}>
              <table className="data-table">
                <thead><tr><th>Quest</th><th>Stufe</th><th>Geber</th></tr></thead>
                <tbody>
                  {d.quests.map((x) => (
                    <tr key={x.quest}>
                      <td>{x.name}{x.saisonal && <span className="badge badge-dim" style={{ marginLeft: 6 }} title="Saisonal: Fortschritt wird nach dem Ereignis zurückgesetzt, nächstes Jahr wieder machbar">saisonal</span>}
                        {x.name !== x.original && <div className="td-muted" style={{ fontSize: 11 }}>{x.original}</div>}</td>
                      <td className="td-muted">{x.stufe > 0 ? x.stufe : 'mitwachsend'}{x.ab > 1 ? ` (ab ${x.ab})` : ''}</td>
                      <td className="td-muted">{x.geber || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </Liste>
          </>
        )}

        {d.haendler.length > 0 && (
          <>
            <div style={abschnitt}>Zusätzliche Händlerware</div>
            {Object.entries(haendler).map(([h, items]) => (
              <Liste key={h} titel={h} anzahl={items.length} offen={items.length <= 10}>
                <table className="data-table">
                  <tbody>
                    {items.map((x) => (
                      <tr key={x.item}>
                        <td className={`quality-${QUALI[x.qualitaet] || 'common'}`}>{x.name}</td>
                        <td className="td-muted">{x.maxcount > 0 ? `begrenzt: ${x.maxcount}` : ''}{x.sonderpreis > 0 ? ' · Sonderwährung' : ''}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </Liste>
            ))}
          </>
        )}

        {(d.flags.length > 0 || d.schlachtfelder.length > 0 || d.pools.length > 0 || d.arena.length > 0 || d.vorher.length > 0 || d.nachher.length > 0 || d.bedingungen.length > 0) && (
          <div style={abschnitt}>Weitere Wirkungen</div>
        )}
        <div style={{ fontSize: 13, display: 'grid', gap: 4 }}>
          {d.schlachtfelder.length > 0 && <div>Bonus-Ehre/-Ruf im Schlachtfeld: <strong>{d.schlachtfelder.join(', ')}</strong></div>}
          {d.arena.length > 0 && <div>Schaltet Arena-Saison <strong>{d.arena.join(', ')}</strong> (Belohnungen und Händler).</div>}
          {d.flags.map((x, i) => <div key={i}>{x.name} ({x.karte}) bekommt: {x.funktionen.join(', ') || 'andere Funktionen'}</div>)}
          {d.pools.map((x) => <div key={x.pool}>Spawn-Gruppe {x.pool}{x.description ? `: ${x.description}` : ''}{x.max_limit ? ` (höchstens ${x.max_limit} gleichzeitig)` : ''}</div>)}
          {d.vorher.length > 0 && <div>Setzt voraus: {d.vorher.map((x) => <button key={x.id} className="btn btn-ghost btn-xs" style={{ marginLeft: 4 }} onClick={() => onOpen(x.id)}>{x.id} – {x.description}</button>)}</div>}
          {d.nachher.length > 0 && <div>Ist Voraussetzung für: {d.nachher.map((x) => <button key={x.id} className="btn btn-ghost btn-xs" style={{ marginLeft: 4 }} onClick={() => onOpen(x.id)}>{x.id} – {x.description}</button>)}</div>}
          {d.bedingungen.map((x) => <div key={x.nr}>Bedingung {x.nr}: {x.description || '—'} (Ziel {x.ziel})</div>)}
        </div>

        <div style={abschnitt}>Statistik</div>
        <Statistik s={d.statistik} saisonQuests={d.quests.some((x) => x.saisonal)} />

        <div style={abschnitt}>Im Dashboard geschaltet</div>
        {d.verlauf.length
          ? (
            <table className="data-table" style={{ fontSize: 13 }}>
              <tbody>
                {d.verlauf.map((x, i) => (
                  <tr key={i}>
                    <td className="td-muted" style={{ whiteSpace: 'nowrap' }}>{zeit(new Date(x.wann).getTime())}</td>
                    <td>{x.aktion === 'ereignis.start' ? 'gestartet' : 'beendet'}{!x.ok && ' (fehlgeschlagen)'}</td>
                    <td className="td-muted">{x.wer}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )
          : <div className="td-muted" style={{ fontSize: 13 }}>Noch nie von Hand geschaltet.</div>}

        <details style={{ marginTop: 16 }}>
          <summary className="td-muted" style={{ cursor: 'pointer', fontSize: 13 }}>Technik: Datenbank-Werte und Server-Antwort</summary>
          <pre className="mono" style={{ fontSize: 12, whiteSpace: 'pre-wrap', marginTop: 8 }}>
            {`game_event ${d.id}: start ${zeit(r.start_ms)}, end ${zeit(r.end_ms)}, occurence ${r.takt_min} min, length ${r.dauer_min} min, holiday ${r.holiday}, world_event ${r.world_event}, announce ${r.announce}\n\n`}
            {(d.info_text || d.fehler || '—').replace(/&#xD;/g, '')}
          </pre>
        </details>
      </div>
    );
  }

  return (
    <div className="modal-overlay" onClick={onClose}>
      <div className="modal modal-wide modal-structured" style={{ width: 860 }} onClick={(e) => e.stopPropagation()}>
        <div className="modal-header">
          <div className="modal-title">
            <span className="mono td-muted" style={{ marginRight: 8 }}>{id}</span>{d ? d.name : 'Ereignis'}
            {d && d.name !== d.original && <div className="td-muted" style={{ fontSize: 12, fontWeight: 400 }}>{d.original}</div>}
          </div>
          <button className="modal-close" onClick={onClose} title="Schließen (Esc)">✕</button>
        </div>
        <div className="modal-body">{inhalt}</div>
        <div className="modal-footer">
          {d && !weltFehler && d.aktiv != null && (d.aktiv
            ? <button className="btn btn-secondary" disabled={busy} onClick={() => schalten('stopp')}>Beenden</button>
            : <button className="btn btn-secondary" disabled={busy} onClick={() => schalten('start')}>Starten</button>)}
          <button className="btn btn-primary" onClick={onClose}>Schließen</button>
        </div>
      </div>
    </div>
  );
}

// ── Krieg um Ahn'Qiraj ───────────────────────────────────────────────────────
function Ahnqiraj({ w }) {
  const seite = (name, liste) => {
    const voll = liste.filter((x) => x.stand >= x.ziel).length;
    return (
      <div style={{ flex: '1 1 320px', minWidth: 0 }}>
        <div style={{ fontWeight: 600, marginBottom: 6 }}>{name}: {voll} von {liste.length} Waren voll</div>
        {liste.map((x) => {
          const pct = x.ziel ? Math.min(100, Math.round((x.stand / x.ziel) * 100)) : 0;
          return (
            <div key={x.ware} style={{ display: 'flex', alignItems: 'center', gap: 8, fontSize: 12, margin: '3px 0' }}>
              <span style={{ width: 150, flexShrink: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }} title={x.ware}>{x.de || x.ware}</span>
              <div style={{ flex: 1, background: 'var(--surface2)', borderRadius: 3, height: 8, overflow: 'hidden' }}>
                <div style={{ width: `${pct}%`, height: '100%', background: pct >= 100 ? 'var(--green, #4ade80)' : 'var(--gold)' }} />
              </div>
              <span className="mono td-muted" style={{ width: 84, textAlign: 'right' }}
                title={x.noetig != null ? `${x.abgaben} von ${x.noetig} Abgaben (je Abgabe ${Math.round(x.ziel / x.noetig)} Waren)` : undefined}>{x.stand}/{x.ziel}</span>
            </div>
          );
        })}
      </div>
    );
  };
  // offene Abgaben je Seite und erwartete Tage beim eingestellten Bot-Takt (ohne Spieler)
  const offen = (liste) => liste.reduce((a, x) => a + (x.noetig != null ? Math.max(0, x.noetig - x.abgaben) : 0), 0);
  const b = w.bots;
  const tage = (liste) => (b && b.an && b.per_day ? offen(liste) / b.per_day : null);
  const tageText = (t) => (t == null ? '—' : t < 1 ? 'unter einem Tag' : `etwa ${Math.round(t)} Tag${Math.round(t) === 1 ? '' : 'e'}`);
  return (
    <div style={box}>
      <h3 style={h3}>Krieg um Ahn'Qiraj</h3>
      <div className="td-muted" style={hint}>
        Spieler und Bots geben bei den Sammlern in Eisenschmiede und Orgrimmar Waren ab – je Abgabe 20 Stück (Leder 10), das Ziel
        entspricht 50 Abgaben je Ware. Sind alle Waren beider Fraktionen voll, folgt die Questreihe zum Skarabäusgong; wer ihn schlägt,
        öffnet die Tore von Ahn'Qiraj. Der Stand wird beim Start der Welt geladen – zurücksetzen geht nur bei ausgeschalteter Welt.
      </div>
      {b && (
        <div style={{ fontSize: 13, marginBottom: 12, maxWidth: 760 }}>
          <b>Bot-Abgaben {b.an ? 'an' : 'aus'}</b>
          {b.an && <> – im Mittel {b.per_day} je Fraktion und Tag (Takt {b.interval} min, volle Rate ab {b.full_rate_bots} passenden
            Bots online, danach {b.cooldown_h} h Pause je Bot; Ware nach Fehlbestand, Bots in der Hauptstadt bevorzugt).</>}
          <div className="td-muted" style={{ marginTop: 4 }}>
            Bisher Allianz {b.total_alliance ?? 0} (24 h: {b.last24h_alliance ?? 0}), Horde {b.total_horde ?? 0} (24 h: {b.last24h_horde ?? 0}).
            {b.an && <> Noch offen: Allianz {offen(w.allianz)} Abgaben ({tageText(tage(w.allianz))}),
              Horde {offen(w.horde)} Abgaben ({tageText(tage(w.horde))}) – ohne Spieler, nur mit Bots.</>}
          </div>
          {b.letzte && b.letzte.length > 0 && (
            <div className="td-muted" style={{ marginTop: 6, fontSize: 12 }}>
              Zuletzt: {b.letzte.map((r, i) => (
                <span key={i}>{i > 0 && ' · '}{zeit(r.ts)} {r.name} ({r.seite === 'allianz' ? 'A' : 'H'}, Stufe {r.stufe}{r.stadt ? ', in der Stadt' : ''}): {r.titel}</span>
              ))}
            </div>
          )}
        </div>
      )}
      {w.allianz.length || w.horde.length
        ? <div style={{ display: 'flex', gap: 24, flexWrap: 'wrap' }}>{seite('Allianz', w.allianz)}{seite('Horde', w.horde)}</div>
        : <div className="td-muted">Kein Stand – ist mod-war-effort aktiv?</div>}
    </div>
  );
}

// ── Sonnenwind / Geißel ──────────────────────────────────────────────────────
function Textstand({ titel, text, children, erklaerung }) {
  return (
    <div style={{ ...box, flex: '1 1 380px', minWidth: 0 }}>
      <h3 style={h3}>{titel}</h3>
      <div className="td-muted" style={hint}>{erklaerung}</div>
      <pre className="mono" style={{ fontSize: 12, whiteSpace: 'pre-wrap', margin: '0 0 10px', maxHeight: 260, overflow: 'auto' }}>{(text || '').trim() || '—'}</pre>
      {children}
    </div>
  );
}

export default function EreignissePage() {
  const [d, setD] = useState(null);
  const [err, setErr] = useState(null);
  const [filter, setFilter] = useState('alle');
  const [suche, setSuche] = useState('');
  const [busy, setBusy] = useState(false);
  const [saison, setSaison] = useState('');
  const [phase, setPhase] = useState('0');
  const [tor, setTor] = useState('0');
  const [detail, setDetail] = useState(null);
  const schliessen = useCallback(() => setDetail(null), []);

  const load = useCallback(async () => {
    try { const r = await api.getEreignisse(); setD(r); setErr(null); } catch (e) { setErr(e.message); }
  }, []);
  useEffect(() => { load(); const t = setInterval(load, 60000); return () => clearInterval(t); }, [load]);

  const aktion = async (aktion, wert, frage) => {
    if (frage && !window.confirm(frage)) return;
    setBusy(true);
    try { const r = await api.ereignisAktion(aktion, wert); toast(r.antwort || 'Erledigt'); await load(); } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };

  const liste = useMemo(() => {
    if (!d) return [];
    const q = suche.trim().toLowerCase();
    return d.ereignisse.filter((e) =>
      (filter === 'alle' || (filter === 'aktiv' ? e.aktiv : e.art === filter))
      && (!q || e.name.toLowerCase().includes(q) || e.original.toLowerCase().includes(q) || String(e.id) === q));
  }, [d, filter, suche]);

  if (err && !d) return <div className="page"><div className="alert alert-error">{err}</div></div>;
  if (!d) return <div className="page"><div className="loading-text">Lade Weltereignisse …</div></div>;
  const zaehl = (k) => (k === 'alle' ? d.ereignisse.length : k === 'aktiv' ? d.ereignisse.filter((e) => e.aktiv).length : d.ereignisse.filter((e) => e.art === k).length);
  // abgelaufene Einzel-Ereignisse, die jemand von Hand gestartet hat: enden nicht von selbst
  const haengen = d.ereignisse.filter((e) => e.art === 'abgelaufen' && e.aktiv);

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h1 className="page-title">Weltereignisse</h1>
          <div className="page-sub">Feiertage, Kalender, Fortschritts-Ereignisse und Arena-Saison – Start und Stopp wirken sofort im Spiel.</div>
        </div>
        <button className="btn btn-secondary" onClick={load} disabled={busy}>Aktualisieren</button>
      </div>
      {d.fehler && <div className="alert alert-error" style={{ marginBottom: 16 }}>Welt nicht erreichbar: {d.fehler} – Zustand „aktiv“ unbekannt, Schalten geht erst wieder, wenn die Welt läuft.</div>}
      {haengen.length > 0 && (
        <div className="alert alert-warning" style={{ marginBottom: 16 }}>
          {haengen.length === 1 ? 'Ein abgelaufenes Ereignis läuft' : `${haengen.length} abgelaufene Ereignisse laufen`} noch, weil {haengen.length === 1 ? 'es' : 'sie'} von Hand gestartet wurde{haengen.length === 1 ? '' : 'n'} – {haengen.length === 1 ? 'es endet' : 'sie enden'} nicht von selbst:{' '}
          {haengen.map((e, i) => <React.Fragment key={e.id}>{i > 0 && ', '}<a href="#" style={{ color: 'inherit', fontWeight: 600, textDecoration: 'underline' }} onClick={(ev) => { ev.preventDefault(); setDetail(e.id); }}>{e.name}</a></React.Fragment>)}
        </div>
      )}
      {detail != null && <EreignisDetail id={detail} onClose={schliessen} onOpen={setDetail} aktion={aktion} busy={busy} weltFehler={d.fehler} />}

      {d.fortschritt && <Ahnqiraj w={d.fortschritt.wareffort} />}

      {d.fortschritt && (
        <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap' }}>
          <Textstand titel="Sonnenwind-Rückeroberung (Quel'Danas, TBC)" text={d.fortschritt.sunsreach}
            erklaerung="Tagesquests auf der Insel Quel'Danas bauen in vier Phasen Portal, Schmiede, Alchemielabor, Monument und Hafen auf. Braucht Stufe 70 – auf einem Classic-Server mit Stufe 60 kommt niemand hin.">
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
              <select value={phase} onChange={(e) => setPhase(e.target.value)} disabled={busy}>
                <option value="0">Phase 1: Aufmarschgebiet</option><option value="1">Phase 2: Sanktum</option>
                <option value="2">Phase 3: Waffenkammer</option><option value="3">Phase 4: Hafen</option>
              </select>
              <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => aktion('sunsreach_phase', Number(phase), 'Phase der Sonnenwind-Rückeroberung umstellen?')}>Phase setzen</button>
              <select value={tor} onChange={(e) => setTor(e.target.value)} disabled={busy}>
                <option value="0">Sonnenbrunnen: alle Tore zu</option><option value="1">Tor 1 offen</option>
                <option value="2">Tor 1–2 offen</option><option value="3">alle Tore offen</option>
              </select>
              <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => aktion('sunsreach_tor', Number(tor), 'Tore des Sonnenbrunnenplateaus umstellen?')}>Tore setzen</button>
            </div>
          </Textstand>
          <Textstand titel="Geißel-Invasion" text={d.fortschritt.geissel}
            erklaerung="Nekropolen schweben über mehreren Gebieten, Geißel-Diener greifen an; Spieler sammeln Zeichen der Geißel. Läuft nur, wenn man sie von Hand startet (Ereignis 17 in der Liste unten). Gegner bis Stufe 60 – stört Neulinge.">
            <div style={{ display: 'flex', gap: 8 }}>
              <button className="btn btn-ghost btn-xs" disabled={busy || !d.ereignisse.find((e) => e.id === 17)} onClick={() => aktion('start', 17, 'Geißel-Invasion jetzt starten? Nekropolen erscheinen über mehreren Gebieten.')}>Starten</button>
              <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => aktion('stopp', 17, 'Geißel-Invasion beenden?')}>Beenden</button>
            </div>
          </Textstand>
        </div>
      )}

      <div style={box}>
        <h3 style={h3}>Arena-Saison</h3>
        <div className="td-muted" style={hint}>
          Es läuft immer genau eine Saison. Die Saison bestimmt die Belohnungen (Gladiator-Ausrüstung, Titel) und die Händler.
          Umstellen startet die neue Saison sofort; Arena-Teams und Wertungen bleiben.
        </div>
        <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
          <span>Aktuell: <strong>{d.arena ? `Saison ${d.arena.saison}` : 'unbekannt'}</strong>{d.arena && Number(d.arena.zustand) !== 1 && ' (nicht laufend)'}</span>
          <select value={saison} onChange={(e) => setSaison(e.target.value)} disabled={busy}>
            <option value="">Saison wählen …</option>
            {[1, 2, 3, 4, 5, 6, 7, 8].map((n) => <option key={n} value={n}>Saison {n}</option>)}
          </select>
          <button className="btn btn-primary btn-sm" disabled={busy || !saison} onClick={() => aktion('arena', Number(saison), `Arena-Saison ${saison} starten?`)}>Saison starten</button>
        </div>
      </div>

      <div style={box}>
        <h3 style={h3}>Alle Ereignisse</h3>
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', margin: '6px 0 12px', alignItems: 'center' }}>
          {FILTER.map(([k, l]) => (
            <button key={k} className={`btn btn-xs ${filter === k ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setFilter(k)}>{l} ({zaehl(k)})</button>
          ))}
          <input type="search" placeholder="Suchen …" value={suche} onChange={(e) => setSuche(e.target.value)} style={{ marginLeft: 'auto', maxWidth: 220 }} />
        </div>
        {filter !== 'alle' && filter !== 'aktiv' && <div className="td-muted" style={hint}>{ART[filter][2]}</div>}
        {d.protokoll && (
          <div className="td-muted" style={{ ...hint, fontSize: 12 }}>
            „Gelaufen“ kommt aus dem Protokoll, das jede Minute mitschreibt, was läuft
            {d.protokoll.seit ? ` (seit ${datum(d.protokoll.seit)}, ${d.protokoll.laeufe} Läufe)` : ' (noch leer)'}.
            Zeile anklicken für Einzelheiten und Statistik.
          </div>
        )}
        <div className="table-wrap">
          <table className="data-table">
            <thead><tr><th>Nr.</th><th>Ereignis</th><th>Art</th><th>Zustand</th><th>Termin</th><th>Dauer</th><th title="Laut Protokoll in den letzten 365 Tagen">Gelaufen</th><th></th></tr></thead>
            <tbody>
              {liste.map((e) => (
                <tr key={e.id} onClick={() => setDetail(e.id)} style={{ cursor: 'pointer' }} title="Details anzeigen">
                  <td className="mono td-muted">{e.id}</td>
                  <td>
                    <div className="td-name">{e.name}</div>
                    {e.name !== e.original && <div className="td-muted" style={{ fontSize: 11 }}>{e.original}</div>}
                  </td>
                  <td>
                    <span className={`badge ${ART[e.art][1]}`} title={ART[e.art][2]}>{ART[e.art][0]}</span>
                    {e.erw && <span className="badge badge-dim" style={{ marginLeft: 4 }} title="Inhalt einer späteren Erweiterung, bei Stufe 60 nicht erreichbar">{e.erw}</span>}
                  </td>
                  <td>
                    {d.fehler ? <span className="td-muted">?</span> : <span className={`badge ${e.aktiv ? 'badge-green' : 'badge-dim'}`}>{e.aktiv ? 'Aktiv' : 'Aus'}</span>}
                    {e.art === 'abgelaufen' && e.aktiv && <span className="badge badge-warn" style={{ marginLeft: 4 }} title="Zeitraum vorbei, von Hand gestartet – endet nicht von selbst">hängt</span>}
                  </td>
                  <td style={{ fontSize: 12 }}>
                    {(e.bis || e.bis_text) && <div>läuft bis {e.bis_text || zeit(e.bis)}</div>}
                    {(e.naechster || e.naechster_text) && <div className="td-muted">nächster Beginn {e.naechster_text || zeit(e.naechster)}</div>}
                    {!e.bis && !e.naechster && !e.bis_text && !e.naechster_text && <span className="td-muted">—</span>}
                  </td>
                  <td className="td-muted" style={{ fontSize: 12 }}>{e.art === 'hand' || e.art === 'abgelaufen' || e.art === 'fortschritt' ? '—' : (e.laenge_text || dauer(e.dauer_min))}</td>
                  <td className="td-muted" style={{ fontSize: 12, whiteSpace: 'nowrap' }} title={e.stat ? `zuletzt ab ${zeit(e.stat.letzter)}` : undefined}>
                    {e.stat ? <>{e.stat.laeufe}× · {lang(e.stat.minuten)}</> : '—'}
                  </td>
                  <td style={{ whiteSpace: 'nowrap' }} onClick={(ev) => ev.stopPropagation()}>
                    {!d.fehler && (e.aktiv
                      ? <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => aktion('stopp', e.id, `„${e.name}“ beenden?${e.art === 'fortschritt' ? '\n\nAchtung: wird vom Server gesteuert.' : ''}`)}>Beenden</button>
                      : <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => aktion('start', e.id, `„${e.name}“ jetzt starten?${e.art === 'fortschritt' ? '\n\nAchtung: wird vom Server gesteuert.' : ''}${e.erw ? `\n\nInhalt aus ${e.erw} – bei Stufe 60 nicht erreichbar.` : ''}`)}>Starten</button>)}
                  </td>
                </tr>
              ))}
              {!liste.length && <tr><td colSpan={8} className="td-muted">Keine Ereignisse für diesen Filter.</td></tr>}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
