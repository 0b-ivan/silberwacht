// Seite „Schalter & Baumeister“ (SW-594, Epic SW-592): Funktionen aus/beta/an, Bot-Anteil, Verlauf, Baumeister.
// SW-806: „Neuerung“ heißt hier „Funktion“ (User 13.12.: in einem Monat ist es nicht mehr neu).
// Backend routes/schalter.js, Regeln docs/schalter.md. Änderungen wirken spätestens nach einer Minute, ohne Neustart.
// SW-802: Kurztext je Schalter, Klick auf den Namen klappt die genaue Erklärung auf (Texte: serverplan/schalter-texte.js).
// SW-804: Bot-Systeme und Website-Funktionen (früher wp-admin → Schalter) stehen auch hier; gespeichert wird in WordPress
// über routes/schalter.js → /wp-json/sw/v1/schalter (dienste/cms/sw-features.php).
// SW-806: nach Themen geordnet (routes/schalter-themen.js): je Thema Bot-System, Funktionen und Website-Funktionen beisammen;
// Bot-Systeme erklären sich per Klick wie die Funktionen (routes/schalter-systeme.js).
import React, { useState, useEffect, useCallback } from 'react';
import { useNavigate } from 'react-router-dom';
import { api } from '../api.js';
import { toast } from '../toast.js';

const zeit = (ts) => (ts ? new Date(ts * 1000).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '–');
const STUFE = {
  aus: { text: 'aus', badge: 'badge-dim', hilfe: 'Der neue Code läuft gar nicht.' },
  beta: { text: 'beta', badge: 'badge-warn', hilfe: 'Nur Baumeister und der Bot-Anteil bekommen die Funktion.' },
  an: { text: 'an', badge: 'badge-green', hilfe: 'Alle bekommen die Funktion.' },
  vorschau: { text: 'vorschau', badge: 'badge-warn', hilfe: 'Nur Admins sehen sie.' },
};

// SW-802: aufgeklappte Erklärung – was der Schalter macht, was bei aus/beta/an passiert, betroffene Teile, Tickets, Quelle
function Erklaerung({ i, stufen, jetzt, ticket, datei, technik }) {
  if (!i) {
    return (
      <div className="sw-info">
        <p style={{ margin: 0 }}>
          <span className="badge badge-warn">offen</span> Hierzu ist noch keine Erklärung hinterlegt. Sie gehört nach
          {' '}<span className="mono">dienste/dashboard/serverplan/{datei}</span>{ticket ? <> (Ticket {ticket})</> : null}.
        </p>
      </div>
    );
  }
  const tickets = [...new Set([...(i.tickets || []), ...(ticket ? [ticket] : [])])];
  return (
    <div className="sw-info">
      {i.was ? <p className="sw-info-was">{i.was}</p> : null}
      <div className="sw-info-stufen">
        {stufen.map((st) => (
          <div key={st} className={`sw-info-stufe${jetzt === st ? ' sw-info-jetzt' : ''}`}>
            <div className="sw-info-kopf">
              <span className={`badge ${STUFE[st].badge}`}>{st}</span>
              {jetzt === st ? <span className="sw-info-marke">jetzt</span> : null}
            </div>
            <div>{i[st]}</div>
          </div>
        ))}
      </div>
      {i.hinweis ? <p className="sw-info-hinweis">{i.hinweis}</p> : null}
      <div className="sw-info-fuss">
        <span><b>Betrifft:</b> {(i.teile || []).map((x) => <span key={x} className="badge badge-dim" style={{ marginRight: 4 }}>{x}</span>)}</span>
        {tickets.length ? (
          <span><b>Tickets:</b> {tickets.map((k, n) => (
            <React.Fragment key={k}>{n ? ', ' : ''}<a href={`${window.location.origin}/aufgaben/#${k}`} target="_blank" rel="noreferrer">{k}</a></React.Fragment>
          ))}</span>
        ) : null}
        {i.quelle ? <span><b>Quelle:</b> <span className="mono">{i.quelle}</span></span> : null}
      </div>
      {technik ? (
        <details className="sw-technik">
          <summary>Technik: was der Code über sich sagt</summary>
          <pre>{technik}</pre>
        </details>
      ) : null}
    </div>
  );
}

// Name als Knopf: ▸/▾, „i“, klappt die Erklärung auf
function NameKnopf({ offen, setOffen, children, mono }) {
  return (
    <button type="button" className="sw-name" aria-expanded={offen} onClick={() => setOffen(!offen)}
      title={offen ? 'Erklärung zuklappen' : 'Genau erklären: was es macht und was bei jeder Stufe passiert'}>
      <span className="sw-pfeil" aria-hidden="true">{offen ? '▾' : '▸'}</span>
      <span className={mono ? 'mono' : undefined}>{children}</span>
      <span className="sw-i" aria-hidden="true">i</span>
    </button>
  );
}

function Zeile({ s, onSetzen, busy }) {
  const [offen, setOffen] = useState(false);
  const [anteil, setAnteil] = useState(s.bot_anteil);
  const [ticket, setTicket] = useState(s.ticket);
  const [beschreibung, setBeschreibung] = useState(s.beschreibung);
  useEffect(() => { setAnteil(s.bot_anteil); setTicket(s.ticket); setBeschreibung(s.beschreibung); }, [s]);
  const geaendert = Number(anteil) !== Number(s.bot_anteil) || ticket !== s.ticket || beschreibung !== s.beschreibung;

  const stufe = (neu) => {
    if (neu === s.stufe) return;
    if (neu === 'an' && !window.confirm(`„${s.name}“ für ALLE einschalten?\n\nDas merken alle Spieler. Nach 14 Tagen auf „an“ kommt ein Aufräum-Ticket.`)) return;
    onSetzen({ name: s.name, stufe: neu });
  };

  return (
    <>
    <tr className={offen ? 'sw-zeile-offen' : undefined}>
      <td>
        <NameKnopf offen={offen} setOffen={setOffen} mono>{s.name}</NameKnopf>
        <div className="sw-kurz">{s.info ? s.info.kurz : <><span className="badge badge-warn">offen</span> noch nicht beschrieben</>}</div>
        <input type="text" value={beschreibung} placeholder="Hinweis für Baumeister (sehen sie beim Einloggen)" disabled={busy}
          style={{ width: 340, fontSize: 12, marginTop: 4 }} maxLength={255} onChange={(e) => setBeschreibung(e.target.value)} />
        {s.aufraeumen ? <div><span className="badge badge-warn">seit über 14 Tagen „an“ – aufräumen</span></div> : null}
      </td>
      <td style={{ whiteSpace: 'nowrap' }}>
        {['aus', 'beta', 'an'].map((st) => (
          <button key={st} className={`btn btn-xs ${s.stufe === st ? 'btn-primary' : 'btn-ghost'}`} disabled={busy}
            title={STUFE[st].hilfe} onClick={() => stufe(st)} style={{ marginRight: 4 }}>{STUFE[st].text}</button>
        ))}
      </td>
      <td style={{ whiteSpace: 'nowrap' }}>
        <input type="number" min={0} max={100} value={anteil} disabled={busy} style={{ width: 64 }}
          onChange={(e) => setAnteil(e.target.value)} /> %
      </td>
      <td>
        <input type="text" value={ticket} placeholder="SW-123" disabled={busy} style={{ width: 80 }}
          onChange={(e) => setTicket(e.target.value.toUpperCase())} />
      </td>
      <td className="td-muted" style={{ fontSize: 12, whiteSpace: 'nowrap' }}>
        {zeit(s.geaendert)}<br />{s.von || '–'}
        {s.an_seit ? <><br />an seit {zeit(s.an_seit)}</> : null}
      </td>
      <td>
        <button className="btn btn-primary btn-xs" disabled={busy || !geaendert}
          onClick={() => onSetzen({ name: s.name, bot_anteil: Number(anteil), ticket, beschreibung })}>Speichern</button>
      </td>
    </tr>
    {offen ? <tr className="sw-info-zeile"><td colSpan={6}><Erklaerung i={s.info} stufen={['aus', 'beta', 'an']} jetzt={s.stufe} ticket={s.ticket} datei="schalter-texte.js" /></td></tr> : null}
    </>
  );
}

// SW-804: Bot-Systeme der Website – ganze Systeme samt Seiten (Website) und Schaltern im Spiel (sw_bot_einstellung).
// SW-806: nur die Systeme eines Themas (keys); gespeichert wird immer der Stand aller Systeme.
function SystemZeile({ s, info, busy, umschalten }) {
  const [offen, setOffen] = useState(false);
  return (
    <>
      <tr className={offen ? 'sw-zeile-offen' : undefined}>
        <td>
          <NameKnopf offen={offen} setOffen={setOffen}>{s.titel}</NameKnopf>
          <div className="sw-kurz">{s.text}</div>
        </td>
        <td style={{ whiteSpace: 'nowrap', width: 1 }}>
          {[[false, 'aus'], [true, 'an']].map(([v, l]) => (
            <button key={l} className={`btn btn-xs ${s.an === v ? 'btn-primary' : 'btn-ghost'}`} disabled={busy}
              aria-pressed={s.an === v} onClick={() => { if (s.an !== v) umschalten(s); }} style={{ marginRight: 4 }}>{l}</button>
          ))}
        </td>
        <td className="td-muted" style={{ fontSize: 12 }}>
          {s.funktionen.length ? <div>Funktionen: <span className="mono">{s.funktionen.join(', ')}</span></div> : null}
          {s.seiten.length ? <div>Seiten: <span className="mono">{s.seiten.map((x) => `/${x}/`).join(', ')}</span></div> : null}
          <div>Im Spiel: <span className="mono">{s.welt.join(', ')}</span></div>
        </td>
      </tr>
      {offen ? <tr className="sw-info-zeile"><td colSpan={3}><Erklaerung i={info} stufen={['aus', 'an']} jetzt={s.an ? 'an' : 'aus'} datei="schalter-systeme.js" /></td></tr> : null}
    </>
  );
}

function BotSysteme({ w, keys, infos, busy, onSetzen }) {
  const liste = w.systeme.filter((x) => keys.includes(x.key));
  if (!liste.length) return null;
  const umschalten = (sys) => {
    const an = Object.fromEntries(w.systeme.map((x) => [x.key, x.key === sys.key ? !x.an : x.an]));
    if (sys.an && !window.confirm(`„${sys.titel}“ ausschalten?\n\nDie Website blendet Funktionen und Seiten aus, im Spiel stoppt es binnen einer Minute.`)) return;
    onSetzen({ art: 'systeme', an }, sys.an ? `${sys.titel} aus` : `${sys.titel} an`);
  };
  return (
    <div className="sw-scroll"><table className="data-table sw-tabelle">
      <thead><tr><th>Bot-System <span className="sw-art">aus/an – Website und Welt, Klick auf den Namen erklärt</span></th><th>Stand</th><th>Was „aus“ abschaltet</th></tr></thead>
      <tbody>
        {liste.map((s) => <SystemZeile key={s.key} s={s} info={(infos || {})[s.key]} busy={busy} umschalten={umschalten} />)}
      </tbody>
    </table></div>
  );
}

const WSTUFE = {
  aus: { hilfe: 'Nicht geladen, ihre Seiten sind Entwürfe.' },
  vorschau: { hilfe: 'Nur Admins sehen sie (und wer den Vorschau-Link hat).' },
  an: { hilfe: 'Alle sehen sie.' },
};

// SW-806: Erklärung einer Website-Funktion aus ihren Angaben (Seite, Bot-System, Zusatzeinstellungen) und dem Dateikopf
function funktionInfo(x, systeme) {
  const seite = x.seite ? `Die Seite ${x.seite}` : 'Ihre Teile';
  const sys = x.system ? (systeme || []).find((s) => s.key === x.system) : null;
  return {
    was: '',   // steht schon als Kurztext in der Zeile
    aus: `Die Datei wird nicht geladen. ${x.seite ? `Die Seite ${x.seite} wird ein Entwurf (Gäste bekommen 404) und verschwindet aus Menü und /entdecken/.` : 'Was sie auf anderen Seiten zeigt, fehlt dort.'}`,
    vorschau: `Geladen, aber nur für Admins und wer den Vorschau-Link hat. ${seite} ${x.seite ? 'ist' : 'sind'} für Gäste und Spieler unsichtbar${x.seite ? ' (404)' : ''}.`,
    an: `${seite} ${x.seite ? 'ist' : 'sind'} für alle sichtbar${x.seite ? ' und steht auf /entdecken/' : ''}.${x.wartet ? ` Noch nicht öffentlich: ${x.wartet}.` : ''}`,
    teile: ['Website'],
    quelle: `dienste/cms/features/${x.slug}.php`,
    hinweis: sys ? `Gehört zum Bot-System „${sys.titel}“: Ist das aus, bleibt die Funktion weg, egal was hier steht.` : '',
  };
}

// SW-804: eine Website-Funktion aus/vorschau/an; SW-806: Klick auf den Namen erklärt
function FunktionZeile({ x, systeme, busy, onSetzen }) {
  const [offen, setOffen] = useState(false);
  return (
    <>
    <tr className={offen ? 'sw-zeile-offen' : undefined}>
      <td>
        <NameKnopf offen={offen} setOffen={setOffen}>{x.titel}</NameKnopf>{x.gebaut ? null : <em className="td-muted"> (noch nicht gebaut)</em>}
        {x.seite ? <> <a className="sw-link mono" style={{ fontSize: 12 }} href={x.seite} target="_blank" rel="noreferrer">{x.seite}</a></> : null}
        <div className="sw-kurz">{x.text}</div>
        {x.system_aus ? <div><span className="badge badge-dim">Bot-System „{x.system_aus}“ ist aus – Funktion bleibt weg</span></div> : null}
        {x.wartet ? <div className="sw-wartet">Noch nicht öffentlich: {x.wartet}</div> : null}
        {x.extras.map((e) => (
          <label key={e.name} className="sw-extra">
            <input type="checkbox" checked={e.an} disabled={busy}
              onChange={(ev) => onSetzen({ art: 'extra', name: e.name, an: ev.target.checked }, `${e.titel}: ${ev.target.checked ? 'an' : 'aus'}`)} />
            {' '}{e.titel}<div className="td-muted" style={{ fontSize: 12 }}>{e.hilfe}</div>
          </label>
        ))}
      </td>
      <td style={{ whiteSpace: 'nowrap', width: 1 }}>
        {['aus', 'vorschau', 'an'].map((st) => (
          <button key={st} className={`btn btn-xs ${x.stand === st ? 'btn-primary' : 'btn-ghost'}`} disabled={busy}
            aria-pressed={x.stand === st} title={WSTUFE[st].hilfe} style={{ marginRight: 4 }}
            onClick={() => { if (x.stand !== st) onSetzen({ art: 'funktion', slug: x.slug, stand: st }, `${x.titel}: ${st}`); }}>{st}</button>
        ))}
      </td>
    </tr>
    {offen ? <tr className="sw-info-zeile"><td colSpan={2}><Erklaerung i={funktionInfo(x, systeme)} stufen={['aus', 'vorschau', 'an']} jetzt={x.stand} technik={x.kopf} /></td></tr> : null}
    </>
  );
}

function FunktionTabelle({ liste, systeme, busy, onSetzen, kopf }) {
  if (!liste.length) return null;
  return (
    <div className="sw-scroll"><table className="data-table sw-tabelle">
      {kopf ? <thead><tr><th>{kopf}</th><th>Stand</th></tr></thead> : null}
      <tbody>{liste.map((x) => <FunktionZeile key={x.slug} x={x} systeme={systeme} busy={busy} onSetzen={onSetzen} />)}</tbody>
    </table></div>
  );
}

// SW-804/806: übrige Website-Funktionen (ohne Thema) nach Gruppen, mit Suche
function WebsiteFunktionen({ w, ausser, busy, onSetzen }) {
  const [filter, setFilter] = useState('');
  const f = filter.trim().toLowerCase();
  return (
    <>
      <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap', margin: '0 0 10px' }}>
        <input type="search" value={filter} placeholder="Funktion suchen …" aria-label="Website-Funktion suchen" style={{ width: 220 }}
          onChange={(e) => setFilter(e.target.value)} />
        <span className="td-muted" style={{ fontSize: 13 }}>
          Übersicht aller sichtbaren Funktionen: <a className="sw-link" href={w.entdecken} target="_blank" rel="noreferrer">/entdecken/</a>
          {' · '}Vorschau ohne Anmeldung (z. B. am Handy): <a className="sw-link" href={w.vorschau} target="_blank" rel="noreferrer">Vorschau-Link</a> (nicht weitergeben)
        </span>
      </div>
      {w.gruppen.map((g) => {
        const liste = g.funktionen.filter((x) => !ausser.has(x.slug) && (!f || `${x.titel} ${x.slug} ${x.text}`.toLowerCase().includes(f)));
        if (!liste.length) return null;
        return (
          <React.Fragment key={g.key}>
            <h4 className="sw-gruppe">{g.name} <span className="td-muted">({liste.length})</span></h4>
            <FunktionTabelle liste={liste} systeme={w.systeme} busy={busy} onSetzen={onSetzen} />
          </React.Fragment>
        );
      })}
    </>
  );
}

// SW-806: Funktionen (aus/beta/an) eines Themas
function FunktionenTabelle({ liste, onSetzen, busy }) {
  if (!liste.length) return null;
  return (
    <div className="sw-scroll"><table className="data-table sw-tabelle">
      <thead><tr><th>Funktion <span className="sw-art">aus/beta/an – Klick auf den Namen erklärt</span></th><th>Stufe</th><th>Bots bei beta</th><th>Ticket</th><th>Geändert</th><th /></tr></thead>
      <tbody>{liste.map((s) => <Zeile key={s.name} s={s} onSetzen={onSetzen} busy={busy} />)}</tbody>
    </table></div>
  );
}

// SW-802: Stile der Erklärung (nur diese Seite)
const CSS = `
.sw-name { display: inline-flex; align-items: center; gap: 6px; background: none; border: 0; padding: 0; cursor: pointer;
  color: inherit; font-weight: 600; font-size: 14px; text-align: left; }
.sw-name:hover .mono, .sw-name:focus-visible .mono { text-decoration: underline; }
.sw-name:focus-visible { outline: 2px solid var(--gold, #d4a72c); outline-offset: 2px; border-radius: 3px; }
.sw-pfeil { width: 10px; opacity: .7; }
.sw-i { display: inline-grid; place-items: center; width: 16px; height: 16px; border-radius: 50%; font: italic 700 11px Georgia, serif;
  border: 1px solid currentColor; opacity: .65; }
.sw-kurz { font-size: 13px; line-height: 1.4; margin: 3px 0 2px 16px; max-width: 520px; opacity: .85; }
.sw-zeile-offen > td { border-bottom: 0 !important; }
.sw-info-zeile > td { padding-top: 0 !important; }
.sw-info { margin: 0 0 6px 16px; padding: 12px 14px; border-left: 3px solid var(--gold, #d4a72c); background: rgba(255,255,255,.03);
  border-radius: 0 6px 6px 0; font-size: 13px; line-height: 1.5; max-width: 1100px; }
.sw-info-was { margin: 0 0 10px; }
.sw-info-stufen { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 8px; margin-bottom: 10px; }
.sw-info-stufe { padding: 8px 10px; border: 1px solid var(--border, rgba(255,255,255,.08)); border-radius: 6px; }
.sw-info-jetzt { border-color: var(--gold, #d4a72c); }
.sw-info-kopf { display: flex; align-items: center; gap: 6px; margin-bottom: 4px; }
.sw-info-marke { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; opacity: .75; }
.sw-info-hinweis { margin: 0 0 10px; opacity: .85; font-style: italic; }
.sw-info a { color: var(--gold, #d4a72c); text-decoration: underline; }
.sw-info-fuss { display: flex; flex-wrap: wrap; gap: 6px 22px; font-size: 12px; opacity: .9; }
.sw-link { color: var(--gold, #d4a72c); text-decoration: underline; }
.sw-sprung { display: flex; flex-wrap: wrap; gap: 6px 16px; margin: 0 0 18px; font-size: 13px; }
.sw-sprung a { color: var(--gold, #d4a72c); }
.sw-abschnitt { margin: 30px 0 6px; scroll-margin-top: 16px; }
.sw-abschnitt-text { font-size: 13px; margin: 0 0 10px; max-width: 900px; }
.sw-gruppe { margin: 14px 0 6px; font-size: 14px; }
.sw-wartet { font-size: 12px; color: #e07a6a; margin-top: 2px; }
.sw-extra { display: block; margin-top: 6px; font-size: 13px; cursor: pointer; }
.sw-tabelle { margin-bottom: 12px; }
.sw-scroll { overflow-x: auto; max-width: 100%; -webkit-overflow-scrolling: touch; }
.sw-scroll > .data-table { min-width: 640px; }
.sw-art { font-weight: 400; text-transform: none; letter-spacing: 0; opacity: .7; margin-left: 6px; }
.sw-thema { margin: 34px 0 0; padding-top: 4px; border-top: 1px solid var(--border, rgba(255,255,255,.08)); scroll-margin-top: 16px; }
.sw-thema-kopf { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 14px; margin: 14px 0 4px; }
.sw-thema-kopf h3 { margin: 0; }
.sw-arten { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 8px; margin: 0 0 18px; font-size: 13px; }
.sw-arten > div { padding: 8px 10px; border: 1px solid var(--border, rgba(255,255,255,.08)); border-radius: 6px; }
.sw-leer { font-size: 13px; margin: 4px 0 8px; }
.sw-technik { margin-top: 10px; font-size: 12px; }
.sw-technik summary { cursor: pointer; opacity: .85; }
.sw-technik pre { white-space: pre-wrap; font-size: 12px; line-height: 1.45; margin: 6px 0 0; padding: 8px 10px; background: rgba(0,0,0,.25); border-radius: 4px; max-height: 320px; overflow: auto; }
`;

export default function SchalterPage() {
  const navigate = useNavigate();
  const [d, setD] = useState(null);
  const [busy, setBusy] = useState(false);
  const [neu, setNeu] = useState('');
  const [konto, setKonto] = useState('');
  const [w, setW] = useState(null);   // SW-804: Website-Schalter
  const load = useCallback(async () => {
    try { setD(await api.getSchalter()); } catch (e) { setD({ fehler: e.message }); }
    try { setW(await api.getWebsiteSchalter()); } catch (e) { setW({ fehler: e.message }); }
  }, []);
  useEffect(() => { load(); const t = setInterval(load, 60000); return () => clearInterval(t); }, [load]);

  const tun = async (fn, meldung) => {
    setBusy(true);
    try { await fn(); toast(meldung); await load(); } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const setzen = (daten) => tun(() => api.setSchalter(daten), 'Gespeichert – wirkt in spätestens einer Minute');
  const website = (daten, meldung) => {
    setBusy(true);
    api.setWebsiteSchalter(daten)
      .then((j) => { toast(j.text || meldung, j.warnung ? 'error' : undefined); if (j.zustand) setW(j.zustand); })
      .catch((e) => toast(e.message, 'error'))
      .finally(() => setBusy(false));
  };
  const baumeister = (k, dabei) => tun(() => api.setBaumeister({ konto: k, dabei }), dabei ? 'Baumeister aufgenommen' : 'Baumeister entfernt');

  if (!d) return <div className="page"><p className="loading-text">Lädt …</p></div>;
  if (d.fehler) return <div className="page"><div className="alert alert-error">{d.fehler}</div></div>;

  // SW-806: nach Themen ordnen (routes/schalter-themen.js)
  const themen = d.themen || [];
  const wOk = w && !w.fehler;
  const nachName = Object.fromEntries(d.schalter.map((s) => [s.name, s]));
  const funktionen = wOk ? Object.fromEntries(w.gruppen.flatMap((g) => g.funktionen).map((x) => [x.slug, x])) : {};
  const inThemen = new Set(themen.flatMap((th) => th.schalter));
  const ohneThema = d.schalter.filter((s) => !inThemen.has(s.name));
  const themenFunktionen = new Set(themen.flatMap((th) => th.funktionen));

  return (
    <div className="page">
      <style>{CSS}</style>
      <div className="page-header">
        <h1 className="page-title">Schalter &amp; Baumeister</h1>
        <p className="page-sub">
          Alle Schalter von Welt und Website an einer Stelle, nach Themen geordnet. Ein Klick auf einen Namen erklärt genau,
          was es macht. Neue Schalter legt die Welt selbst an, sobald der Code sie zum ersten Mal abfragt.
        </p>
      </div>

      {d.notbremse && (
        <div className="alert alert-error" style={{ marginBottom: 16 }}>
          Notbremse aktiv (<span className="mono">SwSchalter.Notbremse = 1</span>): Alle Funktionen mit aus/beta/an gelten als „aus“.
        </div>
      )}

      <div className="sw-arten">
        <div><b>Bot-System</b> · aus/an<br /><span className="td-muted">Ein ganzes System in Website und Welt. Im Spiel binnen einer Minute.</span></div>
        <div><b>Funktion</b> · aus → beta → an<br /><span className="td-muted">beta: nur Baumeister und ein fester Anteil der Bots. Wirkt nach höchstens einer Minute, ohne Neustart.</span></div>
        <div><b>Website-Funktion</b> · aus/vorschau/an<br /><span className="td-muted">vorschau: nur Admins sehen sie. Wirkt sofort.</span></div>
      </div>

      <nav className="sw-sprung" aria-label="Themen">
        {ohneThema.length ? <a href="#sw-ohne">Ohne Thema ({ohneThema.length})</a> : null}
        {themen.map((th) => <a key={th.key} href={`#sw-${th.key}`}>{th.titel}</a>)}
        <a href="#sw-funktionen">Weitere Website-Funktionen</a><a href="#sw-baumeister">Baumeister</a><a href="#sw-verlauf">Verlauf</a>
      </nav>

      {w && w.fehler ? <div className="alert alert-error" style={{ marginBottom: 12 }}>{w.fehler}</div> : null}

      {ohneThema.length ? (
        <section id="sw-ohne" className="sw-thema">
          <div className="sw-thema-kopf"><h3>Ohne Thema</h3>
            <span className="td-muted" style={{ fontSize: 13 }}>Neu angelegt oder noch nicht zugeordnet – gehört nach <span className="mono">serverplan/schalter-themen.js</span>.</span></div>
          <FunktionenTabelle liste={ohneThema} onSetzen={setzen} busy={busy} />
        </section>
      ) : null}

      {themen.map((th) => {
        const schalterListe = th.schalter.map((n) => nachName[n]).filter(Boolean);
        const fl = th.funktionen.map((s) => funktionen[s]).filter(Boolean);
        return (
          <section key={th.key} id={`sw-${th.key}`} className="sw-thema">
            <div className="sw-thema-kopf">
              <h3>{th.titel}</h3>
              {th.fein ? (
                <a className="sw-link" style={{ fontSize: 13 }} href={th.fein.seite}
                  onClick={(e) => { e.preventDefault(); navigate(`/${th.fein.seite}`); }}>Feineinstellungen: {th.fein.titel}</a>
              ) : null}
            </div>
            <p className="td-muted sw-abschnitt-text">{th.text}</p>
            {wOk ? <BotSysteme w={w} keys={th.systeme} infos={d.systeme} busy={busy} onSetzen={website} /> : null}
            <FunktionenTabelle liste={schalterListe} onSetzen={setzen} busy={busy} />
            {wOk ? <FunktionTabelle liste={fl} systeme={w.systeme} busy={busy} onSetzen={website} kopf={<>Website-Funktion <span className="sw-art">aus/vorschau/an – Klick auf den Namen erklärt</span></>} /> : null}
          </section>
        );
      })}

      <div style={{ display: 'flex', gap: 6, margin: '18px 0 0', alignItems: 'center', flexWrap: 'wrap' }}>
        <input type="text" value={neu} placeholder="neuer-schalter" aria-label="Name eines neuen Schalters" disabled={busy} style={{ width: 200 }}
          onChange={(e) => setNeu(e.target.value.toLowerCase())} />
        <button className="btn btn-ghost btn-sm" disabled={busy || !/^[a-z0-9-]{1,64}$/.test(neu)}
          onClick={() => { setzen({ name: neu, stufe: 'aus' }); setNeu(''); }}>Schalter anlegen (aus)</button>
        <span className="td-muted" style={{ fontSize: 12 }}>Meist unnötig: die Welt legt neue Schalter selbst an.</span>
      </div>

      <section id="sw-funktionen" className="sw-thema">
        <div className="sw-thema-kopf"><h3>Weitere Website-Funktionen</h3></div>
        <p className="td-muted sw-abschnitt-text">
          Funktionen ohne eigenes Thema: <b>aus</b> (nicht geladen, Seiten sind Entwürfe), <b>vorschau</b> (nur Admins) oder <b>an</b> (alle).
        </p>
        {!w ? <p className="loading-text">Lädt …</p> : wOk ? <WebsiteFunktionen w={w} ausser={themenFunktionen} busy={busy} onSetzen={website} /> : null}
      </section>

      <section id="sw-baumeister" className="sw-thema">
        <div className="sw-thema-kopf"><h3>Baumeister ({d.baumeister.length})</h3></div>
        <p className="td-muted" style={{ fontSize: 13, margin: '0 0 8px' }}>
          Spieler melden sich selbst auf der Website an. Hier nur nachsehen oder von Hand aufnehmen/entfernen.
        </p>
        <div style={{ display: 'flex', gap: 6, marginBottom: 10 }}>
          <input type="text" value={konto} placeholder="Kontoname oder Nummer" aria-label="Konto" disabled={busy} style={{ width: 220 }}
            onChange={(e) => setKonto(e.target.value)} />
          <button className="btn btn-ghost btn-sm" disabled={busy || !konto.trim()} onClick={() => { baumeister(konto, true); setKonto(''); }}>Aufnehmen</button>
        </div>
        {d.baumeister.length ? (
          <div className="sw-scroll"><table className="data-table">
            <thead><tr><th>Konto</th><th>Seit</th><th>Von</th><th /></tr></thead>
            <tbody>
              {d.baumeister.map((b) => (
                <tr key={b.konto}>
                  <td>{b.username || '?'} <span className="td-muted mono">#{b.konto}</span></td>
                  <td>{zeit(b.seit)}</td>
                  <td className="td-muted">{b.von || '–'}</td>
                  <td><button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => baumeister(String(b.konto), false)}>Entfernen</button></td>
                </tr>
              ))}
            </tbody>
          </table></div>
        ) : <p className="td-muted">Noch keine Baumeister.</p>}
      </section>

      <section id="sw-verlauf" className="sw-thema">
        <div className="sw-thema-kopf"><h3>Verlauf</h3></div>
        {d.verlauf.length ? (
          <div className="sw-scroll"><table className="data-table">
            <thead><tr><th>Zeit</th><th>Schalter</th><th>Wechsel</th><th>Von</th></tr></thead>
            <tbody>
              {d.verlauf.map((v, i) => (
                <tr key={i}>
                  <td>{zeit(v.zeit)}</td>
                  <td className="mono">{v.name}</td>
                  <td>{v.alt} → <span className={`badge ${STUFE[v.neu]?.badge || ''}`}>{v.neu}</span></td>
                  <td className="td-muted">{v.von || '–'}</td>
                </tr>
              ))}
            </tbody>
          </table></div>
        ) : <p className="td-muted">Noch nichts umgeschaltet.</p>}
      </section>
    </div>
  );
}
