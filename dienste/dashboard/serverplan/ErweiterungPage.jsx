import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

// Erweiterungswechsel: Fahrplan aller Kapitel ab dem aktuellen (SW-301), gruppiert nach Zeitalter.
// Ausgeführt wird in WordPress (dienste/cms/features/erweiterung.php) und auf dem Host (werkzeuge/sw-erweiterung.sh) –
// hier wird geplant, angestoßen und angezeigt. Reihenfolge eines Plans: Sicherung vor allen Ereignissen → Ankündigung,
// Invasion der Legion, Ansagen, Kurier-Sonderausgabe → Vorab-Prüfung → Umstellung (mit zweiter Sicherung) → danach.

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 4px', fontSize: 15, color: 'var(--gold)' };
const hint = { fontSize: 13, marginBottom: 12, maxWidth: 760 };
const row = { display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'flex-end' };
const chk = { display: 'flex', gap: 6, alignItems: 'flex-start', fontSize: 13, cursor: 'pointer', margin: '6px 0' };
const num = { width: 80 };
// Farbe je Zeitalter (Fahrplan): Classic Gold, TBC Teufelsgrün, WotLK Eisblau – am Wechsel ein Verlauf von einer zur nächsten
const ZEIT = { Classic: '#d4a72c', 'The Burning Crusade': '#3fb950', 'Wrath of the Lich King': '#79c0ff' };
const farbe = (erw) => ZEIT[erw] || '#8b949e';
const rgba = (hex, a) => { const n = parseInt(hex.slice(1), 16); return `rgba(${n >> 16},${(n >> 8) & 255},${n & 255},${a})`; };
// Füllstand (SW-302): kleiner Balken, grün ab 100 %
function Balken({ wert, hoehe = 6, breite = '100%' }) {
  const w = Math.max(0, Math.min(100, Number(wert) || 0));
  return (
    <div style={{ width: breite, height: hoehe, background: 'rgba(255,255,255,.08)', borderRadius: hoehe, overflow: 'hidden' }}>
      <div style={{ width: `${w}%`, height: '100%', borderRadius: hoehe, transition: 'width .4s',
        background: w >= 100 ? 'var(--green, #3fb950)' : w >= 66 ? 'var(--gold)' : '#8b949e' }} />
    </div>
  );
}
const datumKurz = (t) => new Date(t * 1000).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric', year: 'numeric' });
const STATUS = {
  geplant: ['badge-info', 'geplant'], umstellung: ['badge-warn', 'Umstellung läuft'], fertig: ['badge-green', 'abgeschlossen'],
  fehler: ['badge-red', 'Fehler'], abgesagt: ['badge-dim', 'abgesagt'], zurueck: ['badge-dim', 'zurückgesprungen'],
};

function Check({ checked, onChange, children }) {
  return (
    <label style={chk}>
      <input type="checkbox" checked={!!checked} onChange={(e) => onChange(e.target.checked)} style={{ marginTop: 3 }} />
      <span>{children}</span>
    </label>
  );
}
function Feld({ label, children }) {
  return <div className="form-group" style={{ margin: 0 }}><label>{label}</label>{children}</div>;
}

// ── laufender Auftrag auf dem Host ────────────────────────────────────────────
function Live({ a }) {
  const [log, setLog] = useState(false);
  const p = a.phase;
  const pct = p ? Math.max(3, Math.round(((p[0] - 1) / p[1]) * 100 + 50 / p[1])) : null;
  return (
    <div style={{ ...box, borderColor: 'var(--warn)' }}>
      <h3 style={h3}>{a.label}{a.name && ` „${a.name}“`} – {a.zustand === 'wartet' ? 'wartet auf den Server' : 'läuft'}</h3>
      <div className="td-muted" style={hint}>
        Während der Sicherung und beim Wechsel ist die Verwaltung zwischendurch kurz weg – die Seite holt sich den Stand danach wieder.
      </div>
      {p && (
        <>
          <div style={{ background: 'var(--surface2)', borderRadius: 4, height: 12, overflow: 'hidden', maxWidth: 640, margin: '4px 0 6px' }}>
            <div style={{ background: 'var(--gold)', height: '100%', width: `${pct}%`, transition: 'width .5s' }} />
          </div>
          <div style={{ fontSize: 13, marginBottom: 6 }}><strong>Phase {p[0]} von {p[1]}</strong>{a.plan?.[p[0] - 1] && ` – ${a.plan[p[0] - 1]}`}</div>
        </>
      )}
      {a.detail && <div className="td-muted mono" style={{ fontSize: 12, marginBottom: 6 }}>{a.detail}</div>}
      {a.schritte?.length > 0 && (
        <div style={{ fontSize: 12, lineHeight: 1.6 }}>
          {a.schritte.map((s, i) => <div key={i}><span className="td-muted">{s.zeit}</span> {s.text}</div>)}
        </div>
      )}
      <button className="btn btn-ghost btn-xs" style={{ marginTop: 8 }} onClick={() => setLog(!log)}>{log ? 'Log ausblenden' : 'Log anzeigen'}</button>
      {log && <pre className="mono" style={{ fontSize: 11, maxHeight: 280, overflow: 'auto', whiteSpace: 'pre-wrap', marginTop: 8 }}>{a.log || '(noch leer)'}</pre>}
    </div>
  );
}

// ── aktueller Plan ────────────────────────────────────────────────────────────
function Plan({ p, aktion, busy }) {
  const [best, setBest] = useState('');
  const [zeigeLog, setZeigeLog] = useState(false);
  const [st, stText] = STATUS[p.status] || ['badge-dim', p.status];
  const l = p.legion || {};
  return (
    <div style={box}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap', alignItems: 'baseline' }}>
        <h3 style={h3}>Plan: {p.titel}</h3>
        <span className={`badge ${st}`}>{stText}</span>
      </div>
      <table className="data-table" style={{ maxWidth: 900, margin: '8px 0 12px' }}>
        <tbody>
          <tr><td className="td-muted" style={{ width: 200 }}>Ziel</td><td><span className="mono">{p.ziel}</span> – {p.erw}, Höchststufe {p.stufe}</td></tr>
          <tr><td className="td-muted">Termin</td><td>{p.termin_text}{p.spanne && <span className="td-muted"> ({p.spanne})</span>}</td></tr>
          <tr><td className="td-muted">Sicherung vorab</td><td style={p.sicherung_fehler && !p.sicherung_erledigt ? { color: 'var(--red)' } : {}}>{p.sicherung_text}</td></tr>
          <tr><td className="td-muted">Umstellung</td><td>Countdown {p.countdown} min · Vorhut {p.vorhut} Bots · {p.konten} neue Bot-Konten · vorher noch einmal kalt gesichert</td></tr>
          {p.invasion && <tr><td className="td-muted">Invasion bisher</td><td>{l.wellen || 0} Einfälle · {l.daemonen || 0} Dämonen erschlagen · {l.gefallen || 0} Verteidiger gefallen{l.letzter_ort ? ` · zuletzt ${l.letzter_ort}` : ''}</td></tr>}
        </tbody>
      </table>

      <div style={{ fontSize: 13, fontWeight: 600, margin: '4px 0' }}>Ablauf</div>
      <table className="data-table" style={{ maxWidth: 900 }}>
        <tbody>
          {p.schritte.map((s) => (
            <tr key={s.k}>
              <td style={{ width: 24 }}>{s.erledigt ? '✓' : s.faellig ? '⏳' : '·'}</td>
              <td>{s.label}</td>
              <td className="td-muted" style={{ whiteSpace: 'nowrap' }}>{s.erledigt ? `erledigt ${s.erledigt_text}` : s.wann_text}</td>
            </tr>
          ))}
        </tbody>
      </table>

      {p.status === 'geplant' && (
        <div style={{ ...row, marginTop: 14 }}>
          {p.sicherung_fehler && !p.sicherung_erledigt && <button className="btn btn-primary btn-sm" disabled={busy} onClick={() => aktion({ aktion: 'sicherung_neu' }, 'Sicherung wird erneut gestartet')}>Sicherung erneut</button>}
          <button className="btn btn-ghost btn-sm" disabled={busy} onClick={() => aktion({ aktion: 'pruefen' }, 'Prüfung beauftragt')}>Jetzt prüfen</button>
          <button className="btn btn-ghost btn-sm" disabled={busy} onClick={() => aktion({ aktion: 'sonder' }, 'Sonderausgabe wird als Entwurf geschrieben (≤ 5 min)')}>Sonderausgabe als Entwurf</button>
          <button className="btn btn-danger btn-sm" disabled={busy} onClick={() => window.confirm('Wechsel absagen?') && aktion({ aktion: 'absagen' }, 'Abgesagt')}>Absagen</button>
        </div>
      )}
      {p.status === 'geplant' && (
        <div style={{ ...box, borderColor: 'var(--red)', marginTop: 14, marginBottom: 0 }}>
          <h3 style={{ ...h3, color: 'var(--red)' }}>Sofort umstellen</h3>
          <div className="td-muted" style={hint}>Statt zum Termin: Countdown {p.countdown} min, kalte Sicherung, Wechsel. Nur über die Sicherung rückgängig zu machen.</div>
          <div style={row}>
            <Feld label={`Zum Bestätigen „${p.ziel}“ eintippen`}><input value={best} onChange={(e) => setBest(e.target.value)} style={{ width: 140 }} /></Feld>
            <button className="btn btn-danger btn-sm" disabled={busy || best !== p.ziel} onClick={() => aktion({ aktion: 'jetzt', bestaetigung: best }, 'Umstellung angestoßen')}>Jetzt umstellen</button>
          </div>
        </div>
      )}

      <div style={{ marginTop: 12 }}>
        <button className="btn btn-ghost btn-xs" onClick={() => setZeigeLog(!zeigeLog)}>{zeigeLog ? 'Protokoll ausblenden' : `Protokoll (${p.log.length})`}</button>
        {zeigeLog && (
          <div style={{ fontSize: 12, lineHeight: 1.6, marginTop: 6 }}>
            {p.log.map((x, i) => <div key={i}><span className="td-muted">{x.zeit}</span> {x.text}</div>)}
          </div>
        )}
      </div>
      {p.pruef_log && <><div style={{ fontSize: 13, fontWeight: 600, margin: '12px 0 4px' }}>Letzte Prüfung</div><pre className="mono" style={{ fontSize: 11, maxHeight: 240, overflow: 'auto', whiteSpace: 'pre-wrap' }}>{p.pruef_log}</pre></>}
      {p.umstellung_log && ['umstellung', 'fertig', 'fehler'].includes(p.status) && <><div style={{ fontSize: 13, fontWeight: 600, margin: '12px 0 4px' }}>Log der Umstellung</div><pre className="mono" style={{ fontSize: 11, maxHeight: 320, overflow: 'auto', whiteSpace: 'pre-wrap' }}>{p.umstellung_log}</pre></>}
    </div>
  );
}

// ── Plan anlegen / ändern ─────────────────────────────────────────────────────
// SW-302: Das Formular folgt der Art des Ziels (kapitel / zeitalter / portal, von der Website): was dort nichts bewirkt, ist
// ausgeblendet; beim Wechsel des Ziels werden die Empfehlungen der Website vorbelegt (✓ empfohlen).
const ART = { kapitel: ['Neues Kapitel', 'badge-info'], zeitalter: ['Neues Zeitalter', 'badge-warn'], portal: ['Dunkles Portal', 'badge-red'] };
const WOCHENTAGE = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
function Empf({ an }) {
  return an ? <span className="badge badge-green" style={{ fontSize: 9.5, marginLeft: 6, verticalAlign: 'middle' }}>empfohlen</span> : null;
}
function Abschnitt({ titel, children, hinweis }) {
  return (
    <div style={{ borderTop: '1px solid var(--border)', paddingTop: 10, marginTop: 14 }}>
      <div style={{ fontSize: 13, fontWeight: 600, marginBottom: 2 }}>{titel}</div>
      {children}
      {hinweis && <div className="td-muted" style={{ ...hint, marginTop: 4, marginBottom: 0 }}>{hinweis}</div>}
    </div>
  );
}
// Weltereignisse zum Termin: [{id, name, vor_h, dauer_h}] – vor_h negativ = nach dem Termin
function Ereignisse({ liste, setListe }) {
  const [alle, setAlle] = useState(null);
  const [neu, setNeu] = useState('');
  useEffect(() => { api.getEreignisse().then((r) => setAlle(r.ereignisse || [])).catch(() => setAlle([])); }, []);
  const aendern = (i, k, v) => setListe(liste.map((e, j) => (j === i ? { ...e, [k]: v } : e)));
  return (
    <div>
      {liste.length === 0 && <div className="td-muted" style={{ fontSize: 13 }}>Keine Weltereignisse geplant.</div>}
      {liste.map((e, i) => (
        <div key={i} style={{ ...row, marginBottom: 6 }}>
          <div style={{ minWidth: 220, maxWidth: 360, fontSize: 13, paddingBottom: 6 }}><strong>{e.name}</strong> <span className="td-muted">#{e.id}</span>
            {e.grund && <div className="td-muted" style={{ fontSize: 11.5 }}>{e.grund}</div>}</div>
          <Feld label="Start (Std. vor dem Termin, − = danach)"><input type="number" step="0.5" style={num} value={e.vor_h} onChange={(x) => aendern(i, 'vor_h', x.target.value)} /></Feld>
          <Feld label="Dauer (Std., 0 = bleibt an)"><input type="number" step="0.5" min="0" style={num} value={e.dauer_h} onChange={(x) => aendern(i, 'dauer_h', x.target.value)} /></Feld>
          <button type="button" className="btn btn-ghost btn-xs" style={{ marginBottom: 6 }} onClick={() => setListe(liste.filter((_, j) => j !== i))}>entfernen</button>
        </div>
      ))}
      <div style={{ ...row, marginTop: 4 }}>
        <select value={neu} onChange={(e) => setNeu(e.target.value)} style={{ minWidth: 280 }}>
          <option value="">{alle === null ? 'Lade Ereignisse …' : 'Weltereignis hinzufügen …'}</option>
          {(alle || []).filter((e) => !liste.some((x) => x.id === e.id)).map((e) => <option key={e.id} value={e.id}>{e.name} (#{e.id})</option>)}
        </select>
        <button type="button" className="btn btn-ghost btn-sm" disabled={!neu} onClick={() => {
          const e = (alle || []).find((x) => String(x.id) === neu);
          if (e) setListe([...liste, { id: e.id, name: e.name, vor_h: 0, dauer_h: 3 }]);
          setNeu('');
        }}>Hinzufügen</button>
      </div>
    </div>
  );
}
function Planen({ d, aktion, busy }) {
  const p = d.plan && d.plan.status === 'geplant' ? d.plan : null;
  const termin = p ? new Date(p.termin * 1000) : null;
  const zweistellig = (n) => String(n).padStart(2, '0');
  const lokal = (dt) => dt ? [`${dt.getFullYear()}-${zweistellig(dt.getMonth() + 1)}-${zweistellig(dt.getDate())}`, `${zweistellig(dt.getHours())}:${zweistellig(dt.getMinutes())}`] : null;
  const startZiel = p?.ziel || (d.ziele[0] || {}).phase || '';   // vorbelegt: das nächste Kapitel
  const zielInfo = (z) => d.ziele.find((x) => x.phase === z) || {};
  const empf = (z) => zielInfo(z).empfehlung || {};
  const start = () => ({
    ...empf(startZiel),
    ...(p ? Object.fromEntries(['news', 'client', 'ansagen', 'post', 'post_tage', 'bots', 'build', 'build_tage', 'invasion', 'invasion_tage', 'finale_min',
      'sonder', 'sonder_tage', 'sonder_entwurf', 'countdown', 'vorhut', 'konten', 'sicherung_countdown', 'ereignisse', 'auto_danach'].filter((k) => p[k] !== undefined).map((k) => [k, p[k]])) : {}),
    ziel: startZiel,
    datum: lokal(termin)?.[0] || d.vorschlag.datum, zeit: lokal(termin)?.[1] || d.vorschlag.zeit,
    sicherung_wann: 'sofort', sicherung_datum: d.vorschlag.heute, sicherung_uhr: d.vorschlag.in2h,
    auto_danach: p ? !!p.auto_danach : !!d.auto?.an,
  });
  const [f, setF] = useState(start);
  const kasten = React.useRef(null);
  useEffect(() => { setF(start()); }, [p?.ziel, p?.termin]);   // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {   // „Diesen Wechsel planen …“ im Fahrplan
    const h = (e) => { const z = e.detail; setF((s) => ({ ...s, ...empf(z), ziel: z })); kasten.current?.scrollIntoView({ behavior: 'smooth', block: 'start' }); };
    window.addEventListener('sw-erw-ziel', h);
    return () => window.removeEventListener('sw-erw-ziel', h);
  });
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  const ev = (k) => (e) => set(k)(e.target.value);
  const stunde = Number((f.zeit || '0').split(':')[0]);
  const zi = zielInfo(f.ziel); const e = empf(f.ziel); const art = zi.art || 'kapitel';
  return (
    <div style={box} ref={kasten}>
      <h3 style={h3}>{p ? 'Plan ändern / verschieben' : 'Wechsel planen'}</h3>
      <div className="td-muted" style={hint}>
        Nach dem Speichern läuft alles von selbst. Zuerst kommt die kalte Sicherung – vorher wird nichts angekündigt.
        Das Formular zeigt nur, was zum gewählten Ziel passt; „empfohlen“ ist beim Wechsel des Ziels vorbelegt.
      </div>
      <div style={row}>
        <Feld label="Ziel">
          <select value={f.ziel} onChange={(x) => { const z = x.target.value; setF((s) => ({ ...s, ...empf(z), ziel: z })); }}>
            {d.ziele.map((z) => <option key={z.phase} value={z.phase}>{z.phase} – {z.titel} (Stufe {z.stufe})</option>)}
          </select>
        </Feld>
        <Feld label="Termin"><input type="date" style={{ colorScheme: 'dark' }} value={f.datum} onChange={ev('datum')} /></Feld>
        <Feld label="Uhrzeit"><input type="time" style={{ colorScheme: 'dark' }} value={f.zeit} onChange={ev('zeit')} /></Feld>
        <span className={`badge ${ART[art][1]}`} style={{ marginBottom: 8 }}>{ART[art][0]}{zi.erw ? ` · ${zi.erw}` : ''}</span>
      </div>
      {zi.neu?.length > 0 && <div className="td-muted" style={{ ...hint, marginTop: 8 }}>Wird freigeschaltet: {zi.neu.join(' · ')}</div>}
      {stunde >= 3 && stunde < 6 && <div className="alert alert-error" style={{ marginTop: 10, maxWidth: 760 }}>Zwischen 3 und 6 Uhr laufen Nachtneustart und Nachtsicherung – lieber eine andere Uhrzeit.</div>}

      <Abschnitt titel="Sicherung vor allen Ereignissen" hinweis="Server ~5 Minuten angehalten. Spätestens eine Stunde vor dem ersten Ereignis.">
        <div style={row}>
          <label style={chk}><input type="radio" checked={f.sicherung_wann === 'sofort'} onChange={() => set('sicherung_wann')('sofort')} /> sofort nach dem Speichern</label>
          <label style={chk}><input type="radio" checked={f.sicherung_wann === 'spaeter'} onChange={() => set('sicherung_wann')('spaeter')} /> zu einem Zeitpunkt:</label>
          <input type="date" style={{ colorScheme: 'dark' }} value={f.sicherung_datum} onChange={ev('sicherung_datum')} disabled={f.sicherung_wann !== 'spaeter'} />
          <input type="time" style={{ colorScheme: 'dark' }} value={f.sicherung_uhr} onChange={ev('sicherung_uhr')} disabled={f.sicherung_wann !== 'spaeter'} />
          <Feld label="Ansage vorher (min)"><input type="number" min="1" max="30" style={num} value={f.sicherung_countdown} onChange={ev('sicherung_countdown')} /></Feld>
        </div>
      </Abschnitt>

      <Abschnitt titel="Ankündigen">
        <Check checked={f.news} onChange={set('news')}>Neuigkeit auf der Website (und Discord, wenn eingeschaltet)<Empf an={e.news} /></Check>
        <Check checked={f.client} onChange={set('client')}>Breaking News im Client, Login-Bildschirm, Charakterauswahl, Ticker und Kalender zählen herunter<Empf an={e.client} /></Check>
        <Check checked={f.ansagen} onChange={set('ansagen')}>Ansagen im Spiel 7 Tage, 3 Tage, 1 Tag, 6 Stunden und 1 Stunde vorher<Empf an={e.ansagen} /></Check>
        <div style={row}>
          <Check checked={f.post} onChange={set('post')}>Brief im Spiel an alle echten Spieler (bester Charakter je Konto, 60 Tage aktiv)<Empf an={e.post} /></Check>
          <Feld label="Tage vorher (18 Uhr)"><input type="number" min="1" max="7" style={num} value={f.post_tage} onChange={ev('post_tage')} disabled={!f.post} /></Feld>
        </div>
        <Check checked={f.bots} onChange={set('bots')}>Bots erfahren davon: Taverne-Thema jeden Tag, Eintrag im Bot-Wissen (sie wissen es im Chat)<Empf an={e.bots} /></Check>
      </Abschnitt>

      <Abschnitt titel="Zeitungen" hinweis="Am Morgen nach dem Wechsel erscheint außerdem ein Kurier über die ersten Stunden der neuen Zeit.">
        <div style={row}>
          <Check checked={f.sonder} onChange={set('sonder')}>Azeroth-Kurier: Sonderausgabe<Empf an={e.sonder} /></Check>
          <Feld label="Tage vorher (morgens)"><input type="number" min="1" max="10" style={num} value={f.sonder_tage} onChange={ev('sonder_tage')} disabled={!f.sonder} /></Feld>
          <Check checked={f.sonder_entwurf} onChange={set('sonder_entwurf')}>nur als Entwurf</Check>
        </div>
        <div style={row}>
          <Check checked={f.build} onChange={set('build')}>Azeroth-Build: der Wechsel als Aufmacher der Tagesausgabe<Empf an={e.build} /></Check>
          <Feld label="Tage vorher"><input type="number" min="1" max="6" style={num} value={f.build_tage} onChange={ev('build_tage')} disabled={!f.build} /></Feld>
        </div>
      </Abschnitt>

      <Abschnitt titel={<>Weltereignisse<Empf an={(e.ereignisse || []).length > 0} /></>} hinweis="Startet und beendet Ereignisse per Befehl zum Termin. Empfohlen: Feuerwerk in den Hauptstädten eine halbe Stunde nach dem Wechsel, dazu was zum Kapitel passt (z. B. Geißel-Invasion vor Naxxramas, Krieg um Ahn'Qiraj vor den Ruinen).">
        <Ereignisse liste={f.ereignisse || []} setListe={set('ereignisse')} />
      </Abschnitt>

      {art === 'portal' && /^61_/.test(f.ziel) && (
        <Abschnitt titel="Invasion der Brennenden Legion" hinweis="Ruhm für echte Spieler: 2 je Dämon, 20 je Schreckenslord, höchstens 60 am Tag.">
          <div style={row}>
            <Check checked={f.invasion} onChange={set('invasion')}>Dämonen-Einfälle am Portal und an den Grenzen der alten Welt<Empf an={e.invasion} /></Check>
            <Feld label="Tage vorher"><input type="number" min="1" max="14" style={num} value={f.invasion_tage} onChange={ev('invasion_tage')} disabled={!f.invasion} /></Feld>
            <Feld label="Finale am Portal (min vorher)"><input type="number" min="15" max="240" style={num} value={f.finale_min} onChange={ev('finale_min')} disabled={!f.invasion} /></Feld>
          </div>
        </Abschnitt>
      )}

      <Abschnitt titel="Umstellung" hinweis={art === 'kapitel' ? 'Ein neues Kapitel: Höchststufe und Inhalte werden freigeschaltet, der Client bleibt, wie er ist.'
        : `${art === 'portal' ? 'Vorhut: Bots der bisherigen Höchststufe stehen nach dem Start auf der Höllenfeuerhalbinsel. Neue Konten (je ~10 Charaktere) bringen Draenei und Blutelfen.' : 'Vorhut: Bots der bisherigen Höchststufe stehen nach dem Start an den Häfen nach Nordend.'} Jeder Spieler muss den Client einmal neu starten.`}>
        <div style={row}>
          <Feld label="Countdown (min)"><input type="number" min="1" max="60" style={num} value={f.countdown} onChange={ev('countdown')} /></Feld>
          {art !== 'kapitel' && <Feld label="Vorhut (Bots)"><input type="number" min="0" max="300" style={num} value={f.vorhut} onChange={ev('vorhut')} /></Feld>}
          {art === 'portal' && <Feld label="Neue Bot-Konten"><input type="number" min="0" max="100" style={num} value={f.konten} onChange={ev('konten')} /></Feld>}
        </div>
      </Abschnitt>

      <Abschnitt titel="Danach">
        <Check checked={f.auto_danach} onChange={set('auto_danach')}>Autotrigger im neuen Kapitel einschalten – plant den nächsten Wechsel selbst, sobald die Anzeichen erfüllt sind</Check>
      </Abschnitt>

      <button className="btn btn-primary btn-sm" style={{ marginTop: 12 }} disabled={busy || !d.bereit}
        onClick={() => aktion({ aktion: 'planen', ...f }, p ? 'Plan aktualisiert' : 'Plan gespeichert – die Sicherung startet mit dem nächsten Takt (≤ 5 min)')}>
        {p ? 'Plan aktualisieren' : 'Plan speichern'}
      </button>
      {!d.bereit && <div className="alert alert-error" style={{ marginTop: 10 }}>Der Auftragsordner fehlt – ohne Auftragsläufer kann nichts gesichert oder umgestellt werden.</div>}
    </div>
  );
}

// ── Autotrigger (SW-303) ──────────────────────────────────────────────────────
function Autotrigger({ d, aktion, busy }) {
  const a = d.auto || {};
  const naechstes = d.ziele[0];
  const vorgabe = () => ({
    an: !!a.an, mindestens: a.mindestens ?? 3, tage: a.tage ?? 14, spieler: a.spieler ?? 75, bots: a.bots ?? 40,
    vorlauf: a.vorlauf ?? 7, wochentag: a.wochentag ?? 6, uhrzeit: a.uhrzeit || '20:00', weiter: !!a.weiter,
    ingame: !!a.ingame, ingame_tage: a.ingame_tage ?? 14,
    optionen: { ...(naechstes?.empfehlung || {}), ...(a.optionen || {}) },
  });
  const [f, setF] = useState(vorgabe);
  useEffect(() => { setF(vorgabe()); }, [JSON.stringify(a)]);   // eslint-disable-line react-hooks/exhaustive-deps
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  const ev = (k) => (e) => set(k)(e.target.value);
  const opt = (k) => (v) => setF((s) => ({ ...s, optionen: { ...s.optionen, [k]: v } }));
  if (!naechstes) return null;
  const ausgeloest = a.an && a.ausgeloest > 0 && a.phase === d.aktuell.phase;
  return (
    <div style={{ ...box, borderColor: a.an ? 'var(--gold)' : 'var(--border)' }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap', alignItems: 'baseline' }}>
        <h3 style={h3}>Autotrigger für {d.aktuell.phase} → {naechstes.phase}</h3>
        <span className={`badge ${a.an ? (ausgeloest ? 'badge-info' : 'badge-green') : 'badge-dim'}`}>
          {a.an ? (ausgeloest ? `ausgelöst ${new Date(a.ausgeloest * 1000).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' })}` : 'an – wartet auf die Anzeichen') : 'aus'}
        </span>
      </div>
      <div className="td-muted" style={hint}>
        Ist der Autotrigger an, prüft die Website alle 5 Minuten die Anzeichen oben. Sind genug erfüllt, plant sie den Wechsel zum nächsten Kapitel
        selbst – mit Sicherung, Ankündigungen, Zeitungen und Ereignissen wie unten gewählt – und legt ein Ticket auf das Arbeitsbrett. Der Plan lässt sich danach
        wie jeder andere verschieben oder absagen.
      </div>
      <Check checked={f.an} onChange={set('an')}><strong>Autotrigger einschalten</strong></Check>
      <div style={row}>
        <Feld label="Auslösen ab"><select value={f.mindestens} onChange={ev('mindestens')}>{[1, 2, 3].map((n) => <option key={n} value={n}>{n} von 3 Anzeichen</option>)}</select></Feld>
        <Feld label="Tage im Kapitel"><input type="number" min="1" max="120" style={num} value={f.tage} onChange={ev('tage')} /></Feld>
        <Feld label="Spieler auf Höchststufe (%)"><input type="number" min="0" max="100" style={num} value={f.spieler} onChange={ev('spieler')} /></Feld>
        <Feld label="Bots auf Höchststufe (%)"><input type="number" min="0" max="100" style={num} value={f.bots} onChange={ev('bots')} /></Feld>
      </div>
      <div style={{ ...row, marginTop: 10 }}>
        <Feld label="Vorlauf (Tage)"><input type="number" min="1" max="21" style={num} value={f.vorlauf} onChange={ev('vorlauf')} /></Feld>
        <Feld label="Termin am"><select value={f.wochentag} onChange={ev('wochentag')}>{WOCHENTAGE.map((w, i) => <option key={i} value={i}>{w}</option>)}</select></Feld>
        <Feld label="um"><input type="time" style={{ colorScheme: 'dark' }} value={f.uhrzeit} onChange={ev('uhrzeit')} /></Feld>
      </div>
      <div style={{ fontSize: 13, fontWeight: 600, margin: '12px 0 2px' }}>Mit allem, was dazugehört</div>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(260px, 1fr))', gap: '0 16px' }}>
        {[['news', 'Neuigkeit auf der Website'], ['client', 'Breaking News im Client, Login, Ticker'], ['ansagen', 'Ansagen im Spiel'], ['post', 'Brief an echte Spieler'],
          ['bots', 'Bots erfahren davon'], ['sonder', 'Kurier-Sonderausgabe'], ['build', 'Azeroth-Build-Aufmacher']].map(([k, n]) => (
          <Check key={k} checked={f.optionen[k]} onChange={opt(k)}>{n}<Empf an={naechstes.empfehlung?.[k]} /></Check>
        ))}
      </div>
      <div className="td-muted" style={{ fontSize: 12 }}>Weltereignisse passend zum jeweiligen Kapitel (für {naechstes.phase}: {(naechstes.empfehlung?.ereignisse || []).map((x) => x.name).join(', ') || 'keine'}) · Invasion, Vorhut und Bot-Konten folgen der Art des Ziels.</div>
      <Check checked={f.weiter} onChange={set('weiter')}>Nach dem Wechsel im neuen Kapitel automatisch wieder einschalten</Check>
      <div style={{ borderTop: '1px solid var(--border)', marginTop: 12, paddingTop: 10 }}>
        <div style={{ fontSize: 13, fontWeight: 600, marginBottom: 2 }}>Die Waage der Chronik – Entscheidung im Spiel</div>
        <div className="td-muted" style={hint}>
          Deckard Cain (Sturmwind, Orgrimmar) schreibt jedem Konto, das einen Charakter auf Höchststufe hat und den Endgegner des Kapitels besiegt hat,
          einen Brief. Wer „Das Tor aufstoßen“ wählt, löst den Wechsel aus (Termin-Regel und Optionen wie oben). „Die Gegenwart bewahren“ hält die Waage
          offen für den nächsten Helden. Jedes Konto entscheidet einmal je Kapitel. Bots stimmen mit – nur notiert.
        </div>
        <div style={row}>
          <Check checked={f.ingame} onChange={set('ingame')}><strong>Waage der Chronik öffnen</strong></Check>
          <Feld label="frühestens nach (Tagen im Kapitel)"><input type="number" min="0" max="120" style={num} value={f.ingame_tage} onChange={ev('ingame_tage')} /></Feld>
        </div>
      </div>
      <div style={{ ...row, marginTop: 8 }}>
        <button className="btn btn-primary btn-sm" disabled={busy} onClick={() => aktion({ aktion: 'auto', ...f }, 'Autotrigger gespeichert')}>Autotrigger speichern</button>
        {ausgeloest && <button className="btn btn-ghost btn-sm" disabled={busy} onClick={() => aktion({ aktion: 'auto', ...f, neu_scharf: true }, 'Autotrigger wieder scharf')}>Wieder scharf schalten</button>}
      </div>
    </div>
  );
}

// ── Phase aufgeklappt: worum es geht, wie sie konfiguriert ist, bei der laufenden Phase was gerade los ist ──────
const KLASSE = { 1: 'Krieger', 2: 'Paladin', 3: 'Jäger', 4: 'Schurke', 5: 'Priester', 6: 'Todesritter', 7: 'Schamane', 8: 'Magier', 9: 'Hexenmeister', 11: 'Druide' };
const VOLK = { 1: 'Mensch', 2: 'Orc', 3: 'Zwerg', 4: 'Nachtelf', 5: 'Untoter', 6: 'Taure', 7: 'Gnom', 8: 'Troll', 10: 'Blutelf', 11: 'Draenei' };
const ART_TEXT = { kapitel: 'Neues Kapitel im selben Zeitalter – Client bleibt, wie er ist', zeitalter: 'Neues Zeitalter – jeder muss den Client einmal neu starten', portal: 'Das Dunkle Portal öffnet sich – neues Zeitalter, neue Völker, Invasion der Legion möglich' };
const sub = { fontSize: 12.5, fontWeight: 700, color: 'var(--text)', margin: '14px 0 6px', textTransform: 'uppercase', letterSpacing: '.05em' };
const vorZeit = (t) => { const s = Date.now() / 1000 - t; return s < 3600 ? 'gerade eben' : s < 86400 ? `vor ${Math.round(s / 3600)} Std.` : `vor ${Math.round(s / 86400)} Tagen`; };

function Konfig({ z, laufend, jetzt }) {
  const [gilt, setGilt] = useState(null);
  const [nurAenderung, setNurAenderung] = useState(false);
  useEffect(() => {
    if (!laufend) return;
    const dateien = [...new Set(z.konfig.map((k) => k[3]).filter(Boolean))];
    Promise.all(dateien.map((n) => api.getKonfigurationDatei(n).then((r) => [n, r]).catch(() => [n, null]))).then((l) => {
      const m = {};
      for (const [n, r] of l) for (const x of (r?.zeilen || [])) m[`${n}|${x.schluessel}`] = x.gilt;
      setGilt(m);
    });
  }, [laufend, z.phase]);   // eslint-disable-line react-hooks/exhaustive-deps
  // Vergleich mit der laufenden Phase (gleiche Einstellung = gleicher Name; Fortschritts-Modul: Schlüssel je Phase verschieden)
  const vorher = !laufend && jetzt ? Object.fromEntries(jetzt.konfig.map((k) => [k[1], k[2]])) : null;
  const zeilen = z.konfig.filter((k) => !nurAenderung || !vorher || vorher[k[1]] !== k[2]);
  const anzahl = vorher ? z.konfig.filter((k) => vorher[k[1]] !== k[2]).length : 0;
  const spalten = laufend ? 4 : vorher ? 4 : 3;
  let bereich = null;
  return (
    <>
      {vorher && (
        <div style={{ display: 'flex', gap: 10, alignItems: 'center', marginBottom: 6, fontSize: 12.5 }}>
          <span><strong>{anzahl}</strong> Einstellungen ändern sich gegenüber jetzt ({jetzt.phase}).</span>
          <button type="button" className={`btn btn-xs ${nurAenderung ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setNurAenderung(!nurAenderung)}>
            {nurAenderung ? 'Alle zeigen' : 'Nur Änderungen'}
          </button>
        </div>
      )}
      <table className="data-table" style={{ fontSize: 12.5 }}>
        <thead><tr><th>Einstellung</th>
          {vorher && <th>Jetzt ({jetzt.phase})</th>}
          <th>{laufend ? 'Soll' : vorher ? `Mit ${z.phase}` : 'Wert'}</th>
          {laufend && <th>Gilt in der Welt</th>}<th>Schlüssel</th></tr></thead>
        <tbody>
          {zeilen.map(([b, name, wert, datei, schl], i) => {
            const g = laufend && gilt && datei && schl ? gilt[`${datei}|${schl}`] : undefined;
            const soll = String(wert).split(' ')[0];
            const ab = g !== undefined && g !== null && schl && !/Bracket_/.test(schl) && String(g) !== soll;
            const neu = vorher && vorher[name] !== wert;
            const kopf = b !== bereich; bereich = b;
            return (
              <React.Fragment key={i}>
                {kopf && <tr><td colSpan={spalten} style={{ color: 'var(--gold)', fontWeight: 600, paddingTop: 8 }}>{b}</td></tr>}
                <tr style={neu ? { background: 'rgba(212,167,44,.10)', boxShadow: 'inset 3px 0 0 var(--gold)' } : {}}>
                  <td>{name}</td>
                  {vorher && <td className={neu ? 'td-muted' : ''} style={neu ? { textDecoration: 'line-through', textDecorationColor: 'rgba(255,255,255,.3)' } : {}}>{vorher[name] ?? '–'}</td>}
                  <td><strong style={neu ? { color: 'var(--gold)' } : {}}>{neu ? '→ ' : ''}{wert}</strong>{vorher && !neu && <span className="td-muted"> (bleibt)</span>}</td>
                  {laufend && <td style={ab ? { color: 'var(--red)' } : {}}>{!schl ? <span className="td-muted">in der Datenbank</span> : gilt === null ? '…' : g === undefined || g === null ? <span className="td-muted">nicht gesetzt (Vorgabe)</span> : <>{String(g)}{ab ? ' ⚠ weicht ab' : /Bracket_/.test(schl) ? '' : ' ✓'}</>}</td>}
                  <td className="mono td-muted" style={{ fontSize: 11 }}>{schl ? `${datei}.conf · ${schl}` : '–'}</td>
                </tr>
              </React.Fragment>
            );
          })}
        </tbody>
      </table>
    </>
  );
}

function Jetzt({ d }) {
  const j = d.jetzt || {};
  const [ev, setEv] = useState(null);
  const [st, setSt] = useState(null);
  useEffect(() => {
    api.getEreignisse().then((r) => setEv((r.ereignisse || []).filter((e) => e.aktiv))).catch(() => setEv([]));
    api.getWeltStatistik().then(setSt).catch(() => setSt(null));
  }, []);
  const cap = d.aktuell.stufe;
  const bots = j.bots || [];
  const maxN = Math.max(1, ...bots.map((b) => Number(b.n)));
  const summe = (a) => Number(st?.summen?.find((s) => s.art === a)?.h24 || 0).toLocaleString('de-DE');
  return (
    <>
      <div style={sub}>Was gerade los ist</div>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(150px, 1fr))', gap: 10 }}>
        {[['Echte Spieler (60 Tage)', (j.spieler || []).length], ['Bots', bots.reduce((a, b) => a + Number(b.n), 0).toLocaleString('de-DE')],
          ['Bots online', bots.reduce((a, b) => a + Number(b.online || 0), 0).toLocaleString('de-DE')], ['Reisen am Ziel (24 h)', summe('ziel')],
          ['Flüge (24 h)', summe('flug')], ['Schlachtfeld-Anmeldungen (24 h)', summe('schlachtfeld')]].map(([n, w]) => (
          <div key={n} style={{ border: '1px solid var(--border)', borderRadius: 8, padding: '8px 10px' }}>
            <div className="td-muted" style={{ fontSize: 11.5 }}>{n}</div><div style={{ fontSize: 18, fontWeight: 700 }}>{w}</div>
          </div>
        ))}
      </div>

      <div style={sub}>Echte Spieler</div>
      {(j.spieler || []).length === 0 ? <div className="td-muted">Keine in den letzten 60 Tagen.</div> : (
        <table className="data-table" style={{ fontSize: 12.5 }}>
          <thead><tr><th>Charakter</th><th>Stufe</th><th>Klasse · Volk</th><th>Gebiet</th><th>Zuletzt</th></tr></thead>
          <tbody>{j.spieler.map((s) => (
            <tr key={s.name}>
              <td><strong>{s.name}</strong>{Number(s.chars) > 1 && <span className="td-muted"> (+{s.chars - 1})</span>}</td>
              <td style={Number(s.stufe) > cap ? { color: 'var(--red)', fontWeight: 700 } : Number(s.stufe) === cap ? { color: 'var(--green, #3fb950)', fontWeight: 700 } : {}}>{s.stufe}{Number(s.stufe) > cap ? ' ⚠ über der Höchststufe' : Number(s.stufe) === cap ? ' ✓ Höchststufe' : ''}</td>
              <td>{KLASSE[s.klasse] || s.klasse} · {VOLK[s.volk] || s.volk}</td><td>{s.gebiet || s.zone}</td>
              <td>{Number(s.online) ? <span className="badge badge-green">online</span> : vorZeit(Number(s.zuletzt))}</td>
            </tr>
          ))}</tbody>
        </table>
      )}

      <div style={sub}>Bots je Stufe</div>
      <div style={{ display: 'flex', alignItems: 'flex-end', gap: 3, height: 110, borderBottom: '1px solid var(--border)' }}>
        {bots.map((b) => (
          <div key={b.stufe} title={`Stufe ${b.stufe}: ${b.n} Bots, ${b.online || 0} online`} style={{ flex: 1, display: 'flex', flexDirection: 'column', justifyContent: 'flex-end', height: '100%' }}>
            <div style={{ height: `${(Number(b.n) / maxN) * 100}%`, minHeight: 2, background: Number(b.stufe) >= cap ? 'var(--green, #3fb950)' : 'var(--gold)', borderRadius: '3px 3px 0 0', opacity: 0.85 }} />
          </div>
        ))}
      </div>
      <div style={{ display: 'flex', gap: 3, fontSize: 10, color: 'var(--text-dim)' }}>{bots.map((b) => <div key={b.stufe} style={{ flex: 1, textAlign: 'center' }}>{b.stufe}</div>)}</div>

      <div style={sub}>Weltereignisse gerade</div>
      {ev === null ? <div className="td-muted">Lade …</div> : ev.length === 0 ? <div className="td-muted">Keine aktiven Ereignisse.</div>
        : <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>{ev.map((e) => <span key={e.id} className="badge badge-info" title={e.bis_text || ''}>{e.name}{e.bis_text ? ` · bis ${e.bis_text}` : ''}</span>)}</div>}

      <div style={sub}>Dungeons und Schlachtzüge</div>
      <div style={{ fontSize: 13 }}>{j.sperren || 0} Instanzen sind noch gesperrt (alle späteren Kapitel).</div>
      {(j.sperren_hand || []).length > 0 && (
        <div className="alert alert-info" style={{ marginTop: 6, maxWidth: 820 }}>
          Von Hand gesperrt – werden beim Weltstart in der genannten Phase automatisch aufgehoben (Startskript, phase_sql):
          <ul style={{ margin: '4px 0 0 18px' }}>{j.sperren_hand.map((x) => <li key={x.karte}>Karte {x.karte}: {x.grund}</li>)}</ul>
        </div>
      )}

      <WaageJetzt d={d} />

      <div style={sub}>Automatik</div>
      <div style={{ fontSize: 13 }}>
        Autotrigger: <strong>{d.auto?.an ? (d.auto.ausgeloest ? 'ausgelöst' : 'an') : 'aus'}</strong>
        {d.plan && ['geplant', 'umstellung'].includes(d.plan.status) && <> · Geplant: <strong>{d.plan.ziel}</strong> am {d.plan.termin_text}</>}
        {d.reife && <> · Anzeichen für den nächsten Wechsel: {d.reife.bereit} von {d.reife.indikatoren.length}</>}
      </div>
    </>
  );
}

// ── Die Waage der Chronik (SW-304) ────────────────────────────────────────────
const WODURCH = { spieler: 'durch einen Spieler', autotrigger: 'durch den Autotrigger', hand: 'von Hand' };
const zeitDE = (t) => (t ? new Date(t * 1000).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' }) : '–');
function Stimmbalken({ vor, bleib }) {
  const n = Number(vor) + Number(bleib);
  if (!n) return <span className="td-muted">–</span>;
  const pv = Math.round((100 * vor) / n);
  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 8, minWidth: 180 }}>
      <div style={{ flex: 1, display: 'flex', height: 8, borderRadius: 4, overflow: 'hidden', background: 'rgba(255,255,255,.08)' }}>
        <div style={{ width: `${pv}%`, background: 'var(--gold)' }} /><div style={{ width: `${100 - pv}%`, background: '#58a6ff' }} />
      </div>
      <span style={{ fontSize: 11.5, whiteSpace: 'nowrap' }}>{vor} vor · {bleib} bleib</span>
    </div>
  );
}
function waageStatus(w) {
  if (!w) return 'noch nicht angelegt (kommt mit dem nächsten Weltstart)';
  if (Number(w.geschlossen)) return `geschlossen ${WODURCH[w.wodurch] || w.wodurch}${w.held ? ` – ${w.held} hat das Tor aufgestoßen` : ''} (${zeitDE(Number(w.geschlossen))})`;
  if (!Number(w.an)) return 'aus (Schalter im Autotrigger-Kasten)';
  if (Date.now() / 1000 < Number(w.ab)) return `öffnet am ${zeitDE(Number(w.ab))}`;
  return 'offen – Deckard Cain nimmt Entscheidungen an';
}
function WaageJetzt({ d }) {
  const w = (d.chronik?.waagen || []).find((x) => x.phase === d.aktuell.phase);
  const st = (d.chronik?.stimmen || []).filter((x) => x.phase === d.aktuell.phase);
  return (
    <>
      <div style={sub}>Die Waage der Chronik</div>
      <div style={{ fontSize: 13, marginBottom: 6 }}>Status: <strong>{waageStatus(w)}</strong>{w ? <> · Briefe verschickt: {w.briefe}</> : null}</div>
      {w && (
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(260px, 1fr))', gap: 10, maxWidth: 820 }}>
          <div><div className="td-muted" style={{ fontSize: 11.5, marginBottom: 3 }}>Spieler</div><Stimmbalken vor={w.vor} bleib={w.bleib} /></div>
          <div><div className="td-muted" style={{ fontSize: 11.5, marginBottom: 3 }}>Bots (nur notiert)</div><Stimmbalken vor={w.bot_vor} bleib={w.bot_bleib} /></div>
        </div>
      )}
      {st.length > 0 && (
        <table className="data-table" style={{ fontSize: 12.5, marginTop: 8, maxWidth: 820 }}>
          <thead><tr><th>Wann</th><th>Charakter</th><th>Stufe</th><th>Wahl</th></tr></thead>
          <tbody>{st.map((x, i) => (
            <tr key={i}><td>{zeitDE(Number(x.zeit))}</td><td><strong>{x.charakter}</strong></td><td>{x.stufe}</td>
              <td>{x.wahl === 'vor' ? <span style={{ color: 'var(--gold)' }}>Das Tor aufgestoßen</span> : <span style={{ color: '#58a6ff' }}>Die Gegenwart bewahrt</span>}</td></tr>
          ))}</tbody>
        </table>
      )}
    </>
  );
}
function ChronikStatistik({ d }) {
  const w = d.chronik?.waagen || [];
  if (!w.length) return null;
  return (
    <div style={box}>
      <h3 style={h3}>Die Waage der Chronik – Entscheidungen je Kapitel</h3>
      <div className="td-muted" style={hint}>Jedes Kapitel hat eine Waage bei Deckard Cain. Spielerstimmen entscheiden (das erste „Vorrücken“ schließt sie), die Bots stimmen nur zum Vergleich ab.</div>
      <div className="table-wrap">
        <table className="data-table" style={{ fontSize: 12.5 }}>
          <thead><tr><th>Kapitel</th><th>Status</th><th>Spieler</th><th>Bots</th><th style={{ textAlign: 'right' }}>Briefe</th></tr></thead>
          <tbody>{w.map((x) => (
            <tr key={x.phase}>
              <td className="mono">{x.phase} → {x.ziel}</td>
              <td style={{ maxWidth: 360 }}>{waageStatus(x)}</td>
              <td><Stimmbalken vor={x.vor} bleib={x.bleib} /></td>
              <td><Stimmbalken vor={x.bot_vor} bleib={x.bot_bleib} /></td>
              <td style={{ textAlign: 'right' }}>{x.briefe}</td>
            </tr>
          ))}</tbody>
        </table>
      </div>
    </div>
  );
}

function PhaseDetail({ z, d, farbeZ }) {
  const laufend = !!z.jetzt;
  return (
    <div style={{ padding: '6px 4px 14px 12px', borderLeft: `2px solid ${farbeZ}` }}>
      {z.akt && <div style={{ fontSize: 12, color: farbeZ, fontWeight: 600, letterSpacing: '.03em' }}>{z.akt}</div>}
      <div style={sub}>Worum es geht</div>
      {z.satz && <p style={{ margin: '0 0 6px', fontSize: 13.5 }}><strong>{z.satz}</strong></p>}
      {z.lore && <p style={{ margin: '0 0 6px', fontSize: 13, maxWidth: 900, lineHeight: 1.55 }}>{z.lore}</p>}
      {!z.satz && !z.lore && <p style={{ margin: 0, fontSize: 13 }}>{z.was}</p>}
      {z.neu?.length > 0 && (
        <>
          <div style={sub}>Wird freigeschaltet</div>
          <ul style={{ margin: '0 0 0 18px', fontSize: 13, lineHeight: 1.6 }}>{z.neu.map((x) => <li key={x}>{x}</li>)}</ul>
        </>
      )}
      {!laufend && z.art && <div style={{ fontSize: 13, marginTop: 10 }}><span className={`badge ${ART[z.art][1]}`}>{ART[z.art][0]}</span> {ART_TEXT[z.art]}</div>}
      {laufend && <Jetzt d={d} />}
      <div style={sub}>Wie die Phase konfiguriert ist</div>
      <div className="td-muted" style={{ fontSize: 12, marginBottom: 6 }}>
        Setzt das Startskript bei jedem Weltstart aus der Phase (sw: setup_progression_conf, setup_phase_extras, phase_sql).{laufend ? ' Daneben der Wert, der in der Welt gerade gilt (Spiegel vom letzten Weltstart).' : ' Links der Wert von jetzt, rechts der mit diesem Kapitel – Änderungen sind hervorgehoben.'}
      </div>
      <Konfig z={z} laufend={laufend} jetzt={d.fahrplan.find((x) => x.jetzt)} />
      {!laufend && d.ziele.some((x) => x.phase === z.phase) && (
        <button className="btn btn-primary btn-sm" style={{ marginTop: 10 }} onClick={() => window.dispatchEvent(new CustomEvent('sw-erw-ziel', { detail: z.phase }))}>Diesen Wechsel planen …</button>
      )}
    </div>
  );
}

// ── Rücksprung ────────────────────────────────────────────────────────────────
function Ruecksprung({ d, aktion, busy }) {
  const [name, setName] = useState(d.sicherungen[0]?.name || '');
  const [best, setBest] = useState('');
  if (!d.sicherungen.length) return null;
  return (
    <div style={{ ...box, borderColor: 'var(--red)' }}>
      <h3 style={{ ...h3, color: 'var(--red)' }}>Rücksprung</h3>
      <div className="td-muted" style={hint}>
        Spielt eine Sicherung wieder ein – <strong>alles danach geht verloren</strong> (Spielstände, Website, Zeitungen, Ruhm).
        <span className="mono"> vor-ereignisse-…</span> = Stand vor Ankündigung und Invasion, <span className="mono">vor-&lt;phase&gt;-…</span> = direkt vor dem Wechsel.
      </div>
      <div style={row}>
        <Feld label="Sicherung">
          <select value={name} onChange={(e) => setName(e.target.value)}>
            {d.sicherungen.map((s) => <option key={s.name} value={s.name}>{s.name} ({s.groesse})</option>)}
          </select>
        </Feld>
        <Feld label="Zum Bestätigen „Rücksprung“ eintippen"><input value={best} onChange={(e) => setBest(e.target.value)} style={{ width: 140 }} /></Feld>
        <button className="btn btn-danger btn-sm" disabled={busy || best.toLowerCase() !== 'rücksprung' || !name || !!d.aktiv}
          onClick={() => aktion({ aktion: 'zurueck', name, bestaetigung: best }, 'Rücksprung läuft – die Verwaltung ist einige Minuten weg')}>Zurückspringen</button>
      </div>
    </div>
  );
}

// ── Seite ─────────────────────────────────────────────────────────────────────
export default function ErweiterungPage() {
  const [d, setD] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [offen, setOffen] = useState({});

  const load = useCallback(async () => {
    try { setD(await api.getErweiterung()); setError(''); }
    catch (e) { setError(`Nicht erreichbar (${e.message}) – läuft gerade eine Sicherung oder der Wechsel? Die Seite versucht es weiter.`); }
  }, []);
  useEffect(() => {
    load();
    const t = setInterval(load, d?.aktiv ? 5000 : 30000);
    return () => clearInterval(t);
  }, [load, !!d?.aktiv]);   // eslint-disable-line react-hooks/exhaustive-deps

  const aktion = async (body, msg) => {
    setBusy(true);
    try { const r = await api.erweiterungAktion(body); toast(r.text || msg); if (r.zustand) setD(r.zustand); else await load(); }
    catch (e) { toast(e.message, 'error'); }
    finally { setBusy(false); }
  };

  if (!d) return <div className="page"><h2 className="page-title">Erweiterungswechsel</h2>{error ? <div className="alert alert-error">{error}</div> : <div className="loading-text">Lade…</div>}</div>;

  const plan = d.plan;
  const reife = d.reife;
  const istOffen = (z) => (offen[z.phase] !== undefined ? offen[z.phase] : !!z.jetzt);   // laufende Phase anfangs offen
  const aktivErw = d.aktiv && String(d.aktiv.befehl || '').startsWith('erweiterung');
  return (
    <div className="page">
      <h2 className="page-title">Erweiterungswechsel</h2>
      {error && <div className="alert alert-error">{error}</div>}
      <div className="td-muted" style={hint}>
        Jetzt: <strong>{d.aktuell.erw}</strong>, Phase <span className="mono">{d.aktuell.phase}</span>, Höchststufe <strong>{d.aktuell.stufe}</strong>.
        Ausgeführt wird von der Website und vom Auftragsläufer auf dem Server; diese Seite plant und zeigt an.
      </div>

      {aktivErw && <Live a={d.aktiv} />}
      {d.aktiv && !aktivErw && <div className="alert alert-info" style={{ marginBottom: 16 }}>Auf dem Server läuft gerade „{d.aktiv.label}“ – Aufträge warten, bis er fertig ist.</div>}

      {reife && d.ziele[0] && (
        <div style={{ ...box, borderColor: reife.bereit >= 2 ? 'var(--green, #3fb950)' : 'var(--border)' }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap', alignItems: 'baseline' }}>
            <h3 style={h3}>Bereit für {d.ziele[0].phase} – {d.ziele[0].titel.replace(/^Neues Kapitel: /, '')}?</h3>
            <div style={{ display: 'flex', gap: 8, alignItems: 'center', flex: '1 1 200px', maxWidth: 320 }} title="Mittel der drei Anzeichen, jedes bis zu seiner Grenze">
              <Balken wert={reife.fuellstand} hoehe={10} /><strong style={{ fontSize: 13, whiteSpace: 'nowrap' }}>{reife.fuellstand} %</strong>
            </div>
            <span className={`badge ${reife.bereit >= 3 ? 'badge-green' : reife.bereit === 2 ? 'badge-info' : 'badge-dim'}`}>
              {reife.bereit >= 3 ? 'Wechsel empfohlen' : reife.bereit === 2 ? 'bald so weit' : 'noch nicht'} · {reife.bereit} von {reife.indikatoren.length} Anzeichen
            </span>
          </div>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(240px, 1fr))', gap: 12, marginTop: 10 }}>
            {reife.indikatoren.map((x) => (
              <div key={x.k} style={{ border: `1px solid ${x.ok ? 'rgba(63,185,80,.5)' : 'var(--border)'}`, borderRadius: 8, padding: '10px 12px' }}>
                <div style={{ fontSize: 12, color: 'var(--text-dim)' }}>{x.ok ? '✓' : '○'} {x.name}</div>
                <div style={{ fontSize: 18, fontWeight: 700, margin: '2px 0' }}>{x.wert}</div>
                {x.soll > 0 && <div style={{ display: 'flex', gap: 8, alignItems: 'center', margin: '4px 0 6px' }}>
                  <Balken wert={(100 * x.ist) / x.soll} /><span className="td-muted" style={{ fontSize: 11, whiteSpace: 'nowrap' }}>{x.ist} / {x.soll} {x.einheit}</span></div>}
                <div className="td-muted" style={{ fontSize: 11.5 }}>{x.text}</div>
              </div>
            ))}
          </div>
        </div>
      )}

      <div style={box}>
        <h3 style={h3}>Fahrplan</h3>
        <table className="data-table">
          <thead><tr><th>Phase</th><th>Was kommt</th><th>Stufe</th><th /></tr></thead>
          <tbody>
            {d.fahrplan.map((z, i) => {
              const vor = d.fahrplan[i - 1]; const nach = d.fahrplan[i + 1];
              const c = farbe(z.erw);
              const wechselDavor = vor && vor.erw !== z.erw;
              // die zwei Kapitel vor einem Zeitalterwechsel blenden schon in die Farbe des nächsten über
              const naechste = d.fahrplan.slice(i + 1, i + 3).find((x) => x.erw !== z.erw);
              const bg = naechste
                ? `linear-gradient(90deg, ${rgba(c, z.jetzt ? 0.16 : 0.08)} 0%, ${rgba(farbe(naechste.erw), nach && nach.erw !== z.erw ? 0.14 : 0.06)} 100%)`
                : `linear-gradient(90deg, ${rgba(c, z.jetzt ? 0.16 : 0.08)} 0%, transparent 70%)`;
              return (
                <React.Fragment key={z.phase}>
                  {wechselDavor && (
                    <tr><td colSpan={4} style={{ padding: '10px 0 4px', border: 0 }}>
                      <div style={{ height: 6, borderRadius: 3, background: `linear-gradient(90deg, ${farbe(vor.erw)}, ${c})` }} />
                      <div style={{ fontSize: 11.5, marginTop: 4, color: 'var(--text-dim)', letterSpacing: '.03em' }}>
                        ZEITALTERWECHSEL · <span style={{ color: farbe(vor.erw) }}>{vor.erw}</span> → <span style={{ color: c }}>{z.erw}</span>
                      </div>
                    </td></tr>
                  )}
                  {(i === 0 || wechselDavor) && (
                    <tr><td colSpan={4} style={{ paddingTop: 12, color: c, fontWeight: 700, letterSpacing: '.04em', borderBottom: `1px solid ${rgba(c, 0.4)}` }}>{z.erw}</td></tr>
                  )}
                  <tr style={{ background: bg, boxShadow: `inset 4px 0 0 ${c}`, cursor: 'pointer' }} onClick={() => setOffen((o) => ({ ...o, [z.phase]: !istOffen(z) }))}
                    title="Anklicken für mehr: worum es geht, was freigeschaltet wird, wie die Phase konfiguriert ist">
                    <td style={{ whiteSpace: 'nowrap', paddingLeft: 16 }}><span style={{ display: 'inline-block', width: 14, color: c }}>{istOffen(z) ? '▾' : '▸'}</span><span className="mono" style={{ color: c }}>{z.phase}</span><br /><strong style={{ marginLeft: 14 }}>{z.titel}</strong>
                      {z.zeitalterwechsel && <div><span className="badge badge-warn" style={{ fontSize: 10, marginTop: 4 }}>Zeitalterwechsel</span></div>}
                    </td>
                    <td style={{ fontSize: 13 }}>{z.was}</td>
                    <td>{z.stufe}</td>
                    <td style={{ whiteSpace: 'nowrap' }}>
                      {z.jetzt ? (
                        <div style={{ textAlign: 'right' }}>
                          <span className="badge badge-green">● jetzt</span>
                          {reife?.seit && <div className="td-muted" style={{ fontSize: 11.5, marginTop: 4 }} title={reife.seit.geschaetzt ? 'geschätzt: erster Kapitel-Hinweis an ein Konto' : 'von der Verwaltung beim Wechsel gemerkt'}>
                            seit {reife.seit.geschaetzt ? 'spätestens ' : ''}{datumKurz(reife.seit.t)}<br />({reife.tage} Tage)</div>}
                        </div>
                      ) : plan && plan.ziel === z.phase && ['geplant', 'umstellung'].includes(plan.status) ? <span className="badge badge-info">geplant: {plan.termin_text}</span>
                        : reife && d.ziele[0]?.phase === z.phase ? (
                          <div style={{ width: 130, marginLeft: 'auto' }} title={`Bereit für den Wechsel: ${reife.bereit} von ${reife.indikatoren.length} Anzeichen erfüllt`}>
                            <div className="td-muted" style={{ fontSize: 11, marginBottom: 3, textAlign: 'right' }}>bereit {reife.fuellstand} % · {reife.bereit}/{reife.indikatoren.length}</div>
                            <Balken wert={reife.fuellstand} />
                          </div>
                        ) : ''}
                    </td>
                  </tr>
                  {istOffen(z) && <tr style={{ background: rgba(c, 0.04) }}><td colSpan={4} style={{ cursor: 'default' }}><PhaseDetail z={z} d={d} farbeZ={c} /></td></tr>}
                </React.Fragment>
              );
            })}
          </tbody>
        </table>
        <div className="td-muted" style={{ fontSize: 12, marginTop: 8 }}>
          Alle Kapitel ab dem aktuellen. Titel und Inhalt aus Kapitel.lua, bei Zeitalterwechseln die Texte der Ankündigung. Todesritter und Nordend ab Stufe 71.
        </div>
      </div>

      <Autotrigger d={d} aktion={aktion} busy={busy} />
      <ChronikStatistik d={d} />
      {plan && <Plan p={plan} aktion={aktion} busy={busy} />}
      {(!plan || plan.status !== 'umstellung') && <Planen d={d} aktion={aktion} busy={busy} />}
      <Ruecksprung d={d} aktion={aktion} busy={busy} />

      <div style={box}>
        <h3 style={h3}>Was der Wechsel von selbst erledigt</h3>
        <ul style={{ fontSize: 13, lineHeight: 1.7, margin: '6px 0 0 18px' }}>
          <li>Höchststufe, Erweiterung, Bot-Höchststufe und Bot-Karten (Scherbenwelt, Nordend) aus der Phase.</li>
          <li>Stufenverteilung der Bots, Arena- und Schlachtfeld-Stufen, Turnier, Exodar und Silbermond fürs Stadtleben, Stadtbelagerung, Chat-Themen, Todesritter ab Stufe 71, Wachsoldaten.</li>
          <li>Alle Konten auf die neue Erweiterung, neue Bot-Konten für Draenei und Blutelfen, Vorhut durchs Portal.</li>
          <li>Client: Intro und Login-Bildschirm der neuen Zeit, Scherbenwelt-Daten werden beim ersten Besuch geladen.</li>
          <li>Website und Wissensdatenbank: Texte mit Platzhaltern folgen der neuen Höchststufe.</li>
        </ul>
        <h3 style={{ ...h3, marginTop: 14 }}>Bleibt von Hand</h3>
        <ul style={{ fontSize: 13, lineHeight: 1.7, margin: '6px 0 0 18px' }}>
          <li>Weltserver-Image neu bauen (Turnier-Hilfe und Direktor-Text ohne „Stufe 60/Classic“).</li>
          <li>Stadtbürger und Wachdienst für Shattrath, Exodar und Silbermond (Orte einmessen).</li>
          <li>Begleiter-Karten für die neuen Bots (Sicherungen → „Begleiter-Karten nachholen“).</li>
          <li>Auge des Sturms für Bots prüfen.</li>
        </ul>
      </div>
    </div>
  );
}
