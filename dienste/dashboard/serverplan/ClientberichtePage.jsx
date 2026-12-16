// Seite "Client-Berichte" (SW-216): Logs, Abstürze und Systemangaben, die die Spiel-Clients bei jedem Start schicken
// (Beschleuniger dinput8.dll). Daten aus WordPress (dienste/cms/features/clientberichte.php) über routes/clientberichte.js.
// Stil wie die übrigen Silberwacht-Seiten (Kästen wie SpukPage, Tabellen data-table, Kennzahlen stat-card).
import React, { useState, useEffect, useCallback } from 'react';
import { api, BASE_URL } from '../api.js';
import { toast } from '../toast.js';
import { istMinidump, leseMinidump, minidumpText, texteGruppiert } from './minidump.js';

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 12px', fontSize: 15, color: 'var(--gold)' };
const link = { color: 'var(--gold)', cursor: 'pointer', background: 'none', border: 0, padding: 0, font: 'inherit', textAlign: 'left' };
const kurz = { display: 'block', maxWidth: 560, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' };

const datum = (t, mitJahr) => (t ? new Date(Number(t) * 1000).toLocaleString('de-DE', {
  day: '2-digit', month: '2-digit', ...(mitJahr ? { year: 'numeric' } : {}), hour: '2-digit', minute: '2-digit',
}) : '–');
const bytes = (b) => {
  const n = Number(b || 0);
  if (n >= 1048576) return `${(n / 1048576).toLocaleString('de-DE', { maximumFractionDigits: 1 })} MB`;
  if (n >= 1024) return `${Math.round(n / 1024).toLocaleString('de-DE')} KB`;
  return `${n} B`;
};
const system = (b) => `${b.os || ''} ${b.os_version || ''}`.replace(/\s*\(Darwin [^)]*\)/, '').trim();

function token() {
  try { return JSON.parse(localStorage.getItem('ac_auth') || '{}').token || null; } catch { return null; }
}
async function holeDatei(id, laden) {
  const res = await fetch(`${BASE_URL}/api/clientberichte/datei/${id}${laden ? '?laden=1' : ''}`, {
    headers: token() ? { Authorization: `Bearer ${token()}` } : {},
  });
  if (!res.ok) {
    if (res.status === 401) window.dispatchEvent(new Event('auth-expired'));
    const err = await res.json().catch(() => ({ error: res.statusText }));
    throw new Error(err.error || res.statusText);
  }
  return res;
}

const Art = ({ art }) => (art === 'absturz'
  ? <span className="badge badge-red">Absturz</span>
  : <span className="badge badge-dim">Sitzung</span>);

function Tabelle({ kopf, leer, children }) {
  const zeilen = React.Children.toArray(children);
  return (
    <div className="table-wrap">
      <table className="data-table">
        <thead><tr>{kopf.map((k, i) => <th key={i}>{k}</th>)}</tr></thead>
        <tbody>
          {zeilen.length ? zeilen : <tr><td colSpan={kopf.length} className="td-muted">{leer}</td></tr>}
        </tbody>
      </table>
    </div>
  );
}

function Verteilung({ titel, zeilen, leer }) {
  const sum = zeilen.reduce((a, z) => a + Number(z.n), 0) || 1;
  return (
    <div style={{ ...box, marginBottom: 0, padding: 14 }}>
      <div className="td-muted" style={{ fontSize: 11, fontWeight: 700, textTransform: 'uppercase', letterSpacing: 0.5, marginBottom: 10 }}>{titel}</div>
      {zeilen.length === 0 && <div className="td-muted" style={{ fontSize: 13 }}>noch nichts</div>}
      {zeilen.map((z, i) => {
        const p = Math.round((Number(z.n) * 100) / sum);
        const w = z.w && z.w !== '0' ? z.w : (leer || 'unbekannt');
        return (
          <div key={i} style={{ marginBottom: 8, fontSize: 13 }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', gap: 8 }}>
              <span title={w} style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{w}</span>
              <span className="td-muted" style={{ whiteSpace: 'nowrap' }}>{z.n} · {p} %</span>
            </div>
            <div style={{ height: 4, background: 'var(--surface2)', borderRadius: 2, marginTop: 4 }}>
              <div style={{ height: 4, width: `${p}%`, background: 'var(--gold)', borderRadius: 2 }} />
            </div>
          </div>
        );
      })}
    </div>
  );
}

// ---------------------------------------------------------------- Datei-Betrachter (Fenster über der Seite)
// Text (log/txt/conf/wtf/lua …): Zeilennummern, Suche, Umbruch. JSON: formatiert. Binär (.dmp …): enthaltene Texte
// (ASCII und UTF-16, z. B. Modulnamen im Minidump) oder Hex-Ansicht.
const MAX_ZEILEN = 20000;
function istBinaer(u8) {
  const n = Math.min(u8.length, 8192);
  for (let i = 0; i < n; i++) if (u8[i] === 0) return true;
  return false;
}
function hexAus(u8, max = 65536) {
  const z = [];
  for (let o = 0; o < Math.min(u8.length, max); o += 16) {
    const r = u8.subarray(o, o + 16);
    const hex = Array.from(r, (b) => b.toString(16).padStart(2, '0')).join(' ').padEnd(47, ' ');
    const asc = Array.from(r, (b) => (b >= 32 && b < 127 ? String.fromCharCode(b) : '·')).join('');
    z.push(`${o.toString(16).padStart(8, '0')}  ${hex}  ${asc}`);
  }
  if (u8.length > max) z.push(`… nur die ersten ${max / 1024} KB von ${bytes(u8.length)}`);
  return z.join('\n');
}

function Betrachter({ dateien, index, setIndex, lade }) {
  const d = dateien[index];
  const [inhalt, setInhalt] = useState(null);     // { binaer, text, texte, hex }
  const [fehler, setFehler] = useState('');
  const [modus, setModus] = useState('text');
  const [suche, setSuche] = useState('');
  const [nurTreffer, setNurTreffer] = useState(false);
  const [umbruch, setUmbruch] = useState(true);
  useEffect(() => {
    let aus = false;
    setInhalt(null); setFehler('');
    holeDatei(d.id, true).then((r) => r.arrayBuffer()).then((buf) => {
      if (aus) return;
      const u8 = new Uint8Array(buf);
      if (istBinaer(u8)) {
        let analyse = '';
        if (istMinidump(u8)) { try { analyse = minidumpText(leseMinidump(u8)); } catch (e) { analyse = `Minidump nicht lesbar: ${e.message}`; } }
        setInhalt({ binaer: true, analyse, texte: texteGruppiert(u8), hex: hexAus(u8) });
        setModus(analyse ? 'analyse' : 'texte');
      } else {
        let text = new TextDecoder('utf-8').decode(u8);
        if ((text.match(/�/g) || []).length > 20) text = new TextDecoder('windows-1252').decode(u8);
        if (/\.json$/i.test(d.name)) { try { text = JSON.stringify(JSON.parse(text), null, 2); } catch { /* so lassen */ } }
        setInhalt({ binaer: false, text });
        setModus('text');
      }
    }).catch((e) => !aus && setFehler(e.message));
    return () => { aus = true; };
  }, [d.id, d.name]);
  useEffect(() => {
    const taste = (e) => {
      if (e.key === 'Escape') setIndex(null);
      if (e.target.tagName === 'INPUT') return;
      if (e.key === 'ArrowRight' && index < dateien.length - 1) setIndex(index + 1);
      if (e.key === 'ArrowLeft' && index > 0) setIndex(index - 1);
    };
    window.addEventListener('keydown', taste);
    return () => window.removeEventListener('keydown', taste);
  }, [index, dateien.length, setIndex]);

  const roh = !inhalt ? '' : modus === 'hex' ? inhalt.hex : modus === 'texte' ? inhalt.texte : modus === 'analyse' ? inhalt.analyse : inhalt.text;
  const alle = roh.split('\n');
  const q = suche.trim().toLowerCase();
  let zeilen = alle.map((t, i) => [i + 1, t]);
  const treffer = q ? zeilen.filter(([, t]) => t.toLowerCase().includes(q)).length : 0;
  if (q && nurTreffer) zeilen = zeilen.filter(([, t]) => t.toLowerCase().includes(q));
  const gekuerzt = zeilen.length > MAX_ZEILEN;
  if (gekuerzt) zeilen = zeilen.slice(0, MAX_ZEILEN);
  const markiere = (t) => {
    if (!q) return t;
    const teile = []; let i = 0; const low = t.toLowerCase();
    for (let j = low.indexOf(q); j >= 0; j = low.indexOf(q, i)) {
      teile.push(t.slice(i, j), <mark key={j} style={{ background: 'var(--gold)', color: '#000', borderRadius: 2 }}>{t.slice(j, j + q.length)}</mark>);
      i = j + q.length;
    }
    teile.push(t.slice(i));
    return teile;
  };
  const kopieren = () => navigator.clipboard?.writeText(roh).then(() => toast('In die Zwischenablage kopiert'), () => toast('Kopieren nicht möglich', 'error'));
  const knopf = (an) => `btn btn-xs ${an ? 'btn-primary' : 'btn-ghost'}`;

  return (
    <div onClick={() => setIndex(null)} style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.65)', zIndex: 1000, display: 'flex', alignItems: 'center', justifyContent: 'center', padding: 16 }}>
      <div onClick={(e) => e.stopPropagation()} style={{ width: 'min(1400px, 96vw)', height: '92vh', background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', display: 'flex', flexDirection: 'column', overflow: 'hidden' }}>
        <div style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '12px 16px', borderBottom: '1px solid var(--border)', flexWrap: 'wrap' }}>
          <button className="btn btn-ghost btn-xs" disabled={index === 0} onClick={() => setIndex(index - 1)} title="vorige Datei (←)">‹</button>
          <button className="btn btn-ghost btn-xs" disabled={index === dateien.length - 1} onClick={() => setIndex(index + 1)} title="nächste Datei (→)">›</button>
          <div style={{ minWidth: 0, flex: '1 1 260px' }}>
            <div className="mono" style={{ color: 'var(--gold)', fontWeight: 600, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{d.name}</div>
            <div className="td-muted" style={{ fontSize: 11 }}>
              {bytes(d.gesamt)} · {inhalt ? (inhalt.binaer ? 'Binärdatei' : `${alle.length.toLocaleString('de-DE')} Zeilen`) : '…'} · Datei {index + 1} von {dateien.length}
            </div>
          </div>
          {inhalt?.binaer && (
            <span style={{ display: 'flex', gap: 4 }}>
              {inhalt.analyse && <button className={knopf(modus === 'analyse')} onClick={() => setModus('analyse')}>Analyse</button>}
              <button className={knopf(modus === 'texte')} onClick={() => setModus('texte')}>Enthaltene Texte</button>
              <button className={knopf(modus === 'hex')} onClick={() => setModus('hex')}>Hex</button>
            </span>
          )}
          <input type="text" placeholder="Suchen …" value={suche} onChange={(e) => setSuche(e.target.value)} style={{ width: 200 }} />
          {q && <span className="td-muted" style={{ fontSize: 12, whiteSpace: 'nowrap' }}>{treffer} Zeilen</span>}
          <label className="td-muted" style={{ fontSize: 12, display: 'flex', gap: 4, alignItems: 'center', cursor: 'pointer', whiteSpace: 'nowrap' }}>
            <input type="checkbox" checked={nurTreffer} onChange={(e) => setNurTreffer(e.target.checked)} /> nur Treffer
          </label>
          <label className="td-muted" style={{ fontSize: 12, display: 'flex', gap: 4, alignItems: 'center', cursor: 'pointer', whiteSpace: 'nowrap' }}>
            <input type="checkbox" checked={umbruch} onChange={(e) => setUmbruch(e.target.checked)} /> Umbruch
          </label>
          <button className="btn btn-ghost btn-xs" onClick={kopieren} disabled={!inhalt}>Kopieren</button>
          <button className="btn btn-ghost btn-xs" onClick={() => lade(d)}>Herunterladen</button>
          <button className="btn btn-ghost btn-sm" onClick={() => setIndex(null)} title="Schließen (Esc)">✕</button>
        </div>
        <div style={{ flex: 1, overflow: 'auto', background: 'var(--bg)' }}>
          {fehler && <div className="alert alert-error" style={{ margin: 16 }}>{fehler}</div>}
          {!inhalt && !fehler && <div className="loading-text" style={{ padding: 16 }}>Lade …</div>}
          {inhalt && roh === '' && <div className="td-muted" style={{ padding: 16 }}>Die Datei ist leer.</div>}
          {inhalt && roh !== '' && (
            <table className="mono" style={{ borderCollapse: 'collapse', fontSize: 12, lineHeight: 1.55, width: '100%' }}>
              <tbody>
                {zeilen.map(([n, t]) => (
                  <tr key={n}>
                    <td style={{ color: 'var(--text-dim)', opacity: 0.6, textAlign: 'right', padding: '0 12px', userSelect: 'none', verticalAlign: 'top', borderRight: '1px solid var(--border)', width: 1, whiteSpace: 'nowrap' }}>{n}</td>
                    <td style={{ padding: '0 12px', whiteSpace: umbruch ? 'pre-wrap' : 'pre', wordBreak: umbruch ? 'break-all' : 'normal', color: /error|fatal|exception|fehler|failed|AUSNAHME/i.test(t) ? 'var(--red)' : /^(──|MÖGLICHE|MODULE|Ort:|Zugriff:)/.test(t) ? 'var(--gold)' : 'var(--text)' }}>{markiere(t)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
          {gekuerzt && <div className="td-muted" style={{ padding: 12, fontSize: 12 }}>Nur die ersten {MAX_ZEILEN.toLocaleString('de-DE')} Zeilen – Suche nutzen oder herunterladen.</div>}
        </div>
      </div>
    </div>
  );
}

// Antworttext der KI: **fett**, `code`, Überschriften (**…** allein oder #), Listen
function KiText({ text }) {
  const inline = (t, k) => t.split(/(\*\*[^*]+\*\*|`[^`]+`)/g).map((x, i) => (
    x.startsWith('**') ? <b key={`${k}-${i}`} style={{ color: 'var(--text)' }}>{x.slice(2, -2)}</b>
      : x.startsWith('`') ? <code key={`${k}-${i}`}>{x.slice(1, -1)}</code> : x));
  return (
    <div style={{ fontSize: 13, lineHeight: 1.6 }}>
      {text.split('\n').map((z, i) => {
        const t = z.trim();
        if (!t) return <div key={i} style={{ height: 6 }} />;
        const ueber = t.match(/^#{1,4}\s+(.*)$/) || t.match(/^\*\*([^*]+)\*\*:?$/);
        if (ueber) return <div key={i} style={{ color: 'var(--gold)', fontWeight: 700, margin: '10px 0 2px' }}>{ueber[1]}</div>;
        const li = z.match(/^(\s*)([*-]|\d+\.)\s+(.*)$/);
        if (li) return (
          <div key={i} style={{ display: 'flex', gap: 6, paddingLeft: 4 + Math.min(li[1].length, 8) * 6 }}>
            <span className="td-muted" style={{ minWidth: 14 }}>{/\d/.test(li[2]) ? li[2] : '•'}</span><span>{inline(li[3], i)}</span>
          </div>
        );
        return <div key={i}>{inline(t, i)}</div>;
      })}
    </div>
  );
}

function KiFragen({ b }) {
  const [verlauf, setVerlauf] = useState(b.ki || []);   // [{ rolle: 'ich'|'ki', text, info }] – gespeichert am Bericht
  const [frage, setFrage] = useState('');
  const [busy, setBusy] = useState(false);
  const [sek, setSek] = useState(0);
  const [analyse, setAnalyse] = useState(null);
  useEffect(() => {
    if (!busy) return undefined;
    setSek(0);
    const t = setInterval(() => setSek((x) => x + 1), 1000);
    return () => clearInterval(t);
  }, [busy]);
  // Minidump-Auswertung des neuesten Dumps einmal im Browser erstellen und mitschicken
  const holeAnalyse = async () => {
    if (analyse !== null) return analyse;
    const dmp = (b.dateien_liste || []).filter((d) => /\.dmp$/i.test(d.name) && Number(d.fertig)).sort((x, y) => Number(y.zeit) - Number(x.zeit))[0];
    let t = '';
    if (dmp) {
      try {
        const u8 = new Uint8Array(await (await holeDatei(dmp.id, true)).arrayBuffer());
        if (istMinidump(u8)) t = `Datei ${dmp.name}\n` + minidumpText(leseMinidump(u8));
      } catch { /* ohne Dump weiter */ }
    }
    setAnalyse(t);
    return t;
  };
  const frag = async (text, neu = false) => {
    if (busy) return;
    setBusy(true);
    const vorher = neu ? [] : verlauf;
    setVerlauf(text ? [...vorher, { rolle: 'ich', text }] : vorher);
    setFrage('');
    try {
      const a = await holeAnalyse();
      const j = await api.clientberichtKi({ bericht: b.id, analyse: a, frage: text || '', neu: neu ? 1 : 0 });
      setVerlauf(j.verlauf || []);
    } catch (e) {
      toast(e.message, 'error');
      setVerlauf(vorher);
    }
    setBusy(false);
  };
  const denkt = `KI denkt nach … ${sek} s${sek > 20 ? ' (dauert meist 30–90 s)' : ''}`;
  return (
    <div style={box}>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', gap: 12, flexWrap: 'wrap' }}>
        <h3 style={h3}>KI fragen</h3>
        {verlauf.length > 0 && <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => frag('', true)}>Neu analysieren</button>}
      </div>
      {verlauf.length === 0 && (
        <div style={{ display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
          <button className="btn btn-primary btn-sm" disabled={busy} onClick={() => frag('')}>{busy ? denkt : 'Fehler von der KI erklären lassen'}</button>
          <span className="td-muted" style={{ fontSize: 12 }}>Geschickt werden Error.txt, Log-Auszüge, Systemangaben, die Auswertung des Minidumps und eure Notizen. Die Antwort wird am Bericht gespeichert.</span>
        </div>
      )}
      {verlauf.map((v, i) => (
        <div key={i} style={{
          margin: '10px 0', padding: '10px 14px', borderRadius: 'var(--radius)', border: '1px solid var(--border)',
          background: v.rolle === 'ki' ? 'var(--bg)' : 'var(--surface2)', marginLeft: v.rolle === 'ich' ? '20%' : 0,
        }}>
          {v.rolle === 'ki' ? <KiText text={v.text} /> : <div style={{ fontSize: 13 }}>{v.text}{v.von ? <span className="td-muted"> – {v.von}</span> : null}</div>}
          {(v.info || v.zeit) && <div className="td-muted" style={{ fontSize: 11, marginTop: 8 }}>{[v.zeit ? datum(v.zeit, true) : '', v.info].filter(Boolean).join(' · ')}</div>}
        </div>
      ))}
      {busy && verlauf.length > 0 && <div className="loading-text">{denkt}</div>}
      {verlauf.length > 0 && (
        <div style={{ display: 'flex', gap: 8, marginTop: 8 }}>
          <input type="text" value={frage} disabled={busy} placeholder="Nachfragen, z. B. „Liegt es am Renderer?“"
            onChange={(e) => setFrage(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter' && frage.trim()) frag(frage.trim()); }} style={{ flex: 1 }} />
          <button className="btn btn-primary btn-sm" disabled={busy || !frage.trim()} onClick={() => frag(frage.trim())}>Fragen</button>
        </div>
      )}
    </div>
  );
}

// ---------------------------------------------------------------- Absturzgruppen: Status, Notiz, Ort, Ticket (SW-219)
const STATUS = { neu: ['neu', 'badge-warn'], untersuchung: ['wird untersucht', 'badge-info'], behoben: ['behoben', 'badge-green'], ignoriert: ['ignoriert', 'badge-dim'] };
const KAT_FARBE = { 'Streaming/Daten': 'badge-info', Speicherzugriff: 'badge-red', 'Absturz im Code': 'badge-red', 'Renderer/Grafik': 'badge-warn', 'Speicher voll': 'badge-warn' };

function GruppeBearbeiten({ g, neuLaden }) {
  const [f, setF] = useState({ status: g.status, notiz: g.notiz, behoben_version: g.behoben_version, ort_notiz: g.ort_notiz });
  const [busy, setBusy] = useState(false);
  useEffect(() => setF({ status: g.status, notiz: g.notiz, behoben_version: g.behoben_version, ort_notiz: g.ort_notiz }), [g]);
  const speichern = async () => {
    setBusy(true);
    try {
      await api.clientberichtGruppe({ schluessel: g.schluessel, status: f.status, notiz: f.notiz, behoben_version: f.behoben_version });
      if (g.ort && f.ort_notiz !== g.ort_notiz) await api.clientberichtOrt({ ort: g.ort, notiz: f.ort_notiz });
      toast('Gespeichert');
      neuLaden();
    } catch (e) { toast(e.message, 'error'); }
    setBusy(false);
  };
  const ticket = async () => {
    setBusy(true);
    try {
      const j = await api.clientberichtTicket(g.schluessel);
      toast(j.neu ? `Ticket ${j.nr} angelegt` : `Ticket ${j.nr} gibt es schon`);
      neuLaden();
    } catch (e) { toast(e.message, 'error'); }
    setBusy(false);
  };
  const geaendert = f.status !== g.status || f.notiz !== g.notiz || f.behoben_version !== g.behoben_version || f.ort_notiz !== g.ort_notiz;
  return (
    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(260px, 1fr))', gap: 12, padding: '4px 0' }}>
      <div className="form-group" style={{ margin: 0 }}>
        <label>Status</label>
        <select value={f.status} onChange={(e) => setF({ ...f, status: e.target.value })}>
          {Object.entries(STATUS).map(([k, [t]]) => <option key={k} value={k}>{t}</option>)}
        </select>
        {f.status === 'behoben' && (
          <input type="text" style={{ marginTop: 6 }} placeholder="behoben in Version (z. B. Beschleuniger 2026-12-02)" value={f.behoben_version}
            onChange={(e) => setF({ ...f, behoben_version: e.target.value })} />
        )}
      </div>
      <div className="form-group" style={{ margin: 0 }}>
        <label>Notiz zur Gruppe</label>
        <textarea rows={3} value={f.notiz} onChange={(e) => setF({ ...f, notiz: e.target.value })} placeholder="Was wissen wir? Geht an die KI mit." />
      </div>
      {g.ort && (
        <div className="form-group" style={{ margin: 0 }}>
          <label>Wissen zum Absturzort {g.ort}</label>
          <textarea rows={3} value={f.ort_notiz} onChange={(e) => setF({ ...f, ort_notiz: e.target.value })} placeholder="Gilt für jeden Absturz an dieser Adresse." />
        </div>
      )}
      <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end', flexWrap: 'wrap' }}>
        <button className="btn btn-primary btn-sm" disabled={busy || !geaendert} onClick={speichern}>Speichern</button>
        {g.ticket
          ? <span className="badge badge-info">Ticket {g.ticket}</span>
          : <button className="btn btn-secondary btn-sm" disabled={busy} onClick={ticket}>Ticket anlegen</button>}
      </div>
    </div>
  );
}

function Gruppen({ liste, oeffne, neuLaden, kompakt }) {
  const [auf, setAuf] = useState(null);
  return (
    <Tabelle kopf={kompakt ? ['Ursache', 'Art', 'Anzahl', 'Zuletzt'] : ['Ursache', 'Art', 'Status', 'Anzahl', 'Clients', 'Zuletzt', '']} leer="Keine Abstürze in diesem Zeitraum.">
      {liste.flatMap((g) => {
        const zeile = (
          <tr key={g.schluessel} style={{ opacity: g.status === 'ignoriert' ? 0.55 : 1 }}>
            <td>
              <button style={{ ...link, ...kurz }} title={g.signaturen.join('\n')} onClick={() => oeffne(g.beispiel)}>{g.titel}</button>
              {(g.notiz || g.ort_notiz) && !kompakt && <div className="td-muted" style={{ ...kurz, fontSize: 12 }} title={g.notiz || g.ort_notiz}>{g.notiz || g.ort_notiz}</div>}
            </td>
            <td><span className={`badge ${KAT_FARBE[g.kategorie] || 'badge-dim'}`}>{g.kategorie}</span></td>
            {!kompakt && (
              <td style={{ whiteSpace: 'nowrap' }}>
                {g.wieder ? <span className="badge badge-red" title={`als behoben markiert${g.behoben_version ? ` (${g.behoben_version})` : ''}, danach erneut aufgetreten`}>wieder aufgetreten!</span>
                  : <span className={`badge ${STATUS[g.status]?.[1] || 'badge-dim'}`}>{STATUS[g.status]?.[0] || g.status}</span>}
                {g.ticket && <span className="td-muted" style={{ fontSize: 11, marginLeft: 6 }}>{g.ticket}</span>}
              </td>
            )}
            <td>{g.n}</td>
            {!kompakt && <td>{g.clients}</td>}
            <td className="td-muted" style={{ whiteSpace: 'nowrap' }}>{datum(g.zuletzt)}</td>
            {!kompakt && <td style={{ textAlign: 'right' }}><button className="btn btn-ghost btn-xs" onClick={() => setAuf(auf === g.schluessel ? null : g.schluessel)}>{auf === g.schluessel ? 'Schließen' : 'Bearbeiten'}</button></td>}
          </tr>
        );
        return auf === g.schluessel && !kompakt
          ? [zeile, <tr key={g.schluessel + '-e'}><td colSpan={7} style={{ background: 'var(--surface2)' }}><GruppeBearbeiten g={g} neuLaden={neuLaden} /></td></tr>]
          : [zeile];
      })}
    </Tabelle>
  );
}

// Server-Seite zum Absturz: welcher Charakter, wo, welche Kreaturen in der Nähe (SW-219 Punkt 8)
function ServerSeite({ konto, zeit }) {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  useEffect(() => {
    if (!konto || !zeit) return;
    api.clientberichtServer(konto, zeit).then(setD).catch((e) => setFehler(e.message));
  }, [konto, zeit]);
  if (!konto || !zeit) return null;
  const o = d?.ort;
  const ART = { login: 'angemeldet', logout: 'abgemeldet', kill: 'besiegt', defeat: 'gestorben', pvp: 'PvP-Sieg', levelup: 'Stufe erreicht', quest: 'Quest', zone: 'Gebietswechsel' };
  return (
    <div style={box}>
      <h3 style={h3}>Im Spiel zum Absturzzeitpunkt ({datum(zeit, true)})</h3>
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {!d && !fehler && <div className="loading-text">Lade …</div>}
      {d && !d.konto && <div className="td-muted">Kein Spielkonto „{konto}“ gefunden.</div>}
      {d?.konto && !o && (
        <div className="td-muted" style={{ fontSize: 13 }}>
          Keine Spur im Spiel um den Absturz: Entweder stürzte das Spiel vor dem Betreten der Welt ab (Ladebildschirm, Charakterauswahl),
          oder der Absturz ist älter als der Verlauf der Live-Karte (etwa 24 Stunden).
        </div>
      )}
      {o && (
        <>
          <div style={{ fontSize: 14 }}>
            <b style={{ color: 'var(--gold)' }}>{o.name}</b> · Stufe {o.stufe} · <b>{o.gebiet}</b> ({o.karte}) · Position {o.x}, {o.y}
          </div>
          <div className="td-muted" style={{ fontSize: 12, marginBottom: 8 }}>
            Quelle: {o.quelle}, {datum(o.zeit, true)} – {Math.abs(Math.round((o.zeit - zeit) / 60)) < 1 ? 'Sekunden' : `${Math.abs(Math.round((o.zeit - zeit) / 60))} min`} {o.zeit <= zeit ? 'vor' : 'nach'} dem Absturz.
          </div>
          {o.naehe?.length > 0 && (
            <>
              <div className="td-muted" style={{ fontSize: 11, textTransform: 'uppercase', letterSpacing: 0.5, margin: '6px 0' }}>Kreaturen in der Nähe (bis 150 m)</div>
              <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, marginBottom: 10 }}>
                {o.naehe.map((m) => <span key={m.entry} className="badge badge-dim" title={`Eintrag ${m.entry}, ${m.n}× gespawnt`}>{m.name} · {m.dist} m</span>)}
              </div>
            </>
          )}
        </>
      )}
      {d?.ereignisse?.length > 0 && (
        <>
          <div className="td-muted" style={{ fontSize: 11, textTransform: 'uppercase', letterSpacing: 0.5, margin: '6px 0' }}>Letzte Ereignisse davor</div>
          <Tabelle kopf={['Zeit', 'Charakter', 'Ereignis', 'Ort']} leer="">
            {d.ereignisse.map((x, i) => (
              <tr key={i}>
                <td style={{ whiteSpace: 'nowrap' }}>{datum(x.zeit, true)}</td>
                <td>{x.name} ({x.stufe})</td>
                <td>{ART[x.art] || x.art}{x.ziel ? `: ${x.ziel}` : ''}</td>
                <td className="td-muted">{x.gebiet}</td>
              </tr>
            ))}
          </Tabelle>
        </>
      )}
    </div>
  );
}

function Bericht({ id, zurueck }) {
  const [b, setB] = useState(null);
  const [fehler, setFehler] = useState('');
  const [offen, setOffen] = useState(null);   // Index der Datei im Betrachter
  const laden = useCallback(() => {
    api.getClientbericht(id).then((j) => setB(j.bericht)).catch((e) => setFehler(e.message));
  }, [id]);
  useEffect(() => { laden(); }, [laden]);
  const lade = async (d) => {
    try {
      const blob = await (await holeDatei(d.id, true)).blob();
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = d.name.split('/').pop();
      a.click();
      setTimeout(() => URL.revokeObjectURL(a.href), 10000);
    } catch (e) { toast(e.message, 'error'); }
  };
  const kopf = (
    <div className="page-header">
      <div>
        <h2 className="page-title">{b ? `${b.art === 'absturz' ? 'Absturz' : 'Sitzung'} · ${datum(b.erstellt, true)}` : 'Client-Bericht'}</h2>
        <p className="page-sub">{b ? `${b.konto || 'ohne Konto'} · ${system(b) || 'System unbekannt'}` : ''}</p>
      </div>
      <button className="btn btn-secondary" onClick={zurueck}>← Übersicht</button>
    </div>
  );
  if (fehler) return <>{kopf}<div className="alert alert-error">{fehler}</div></>;
  if (!b) return <>{kopf}<div className="loading-text">Lade …</div></>;
  const abst = (b.dateien_liste || []).filter((d) => d.signatur);
  const angaben = [
    ['Client', <span className="mono">{b.client}</span>], ['Konto', b.konto || '–'], ['System', system(b) || '–'],
    ['Wine', b.wine || '–'], ['Prozessor', b.cpu ? `${b.cpu}${b.kerne ? ` (${b.kerne} Kerne)` : ''}` : '–'],
    ['Arbeitsspeicher', b.ram_mb ? `${Math.round(b.ram_mb / 1024)} GB` : '–'], ['Grafik', b.gpu || '–'],
    ['Bildschirm', b.aufloesung || '–'], ['Renderer', b.renderer || '–'], ['Client-Version', b.client_version || '–'],
  ];
  return (
    <>
      {kopf}
      {(b.signatur || b.fehler) && (
        <div style={box}>
          <h3 style={h3}>{b.signatur || 'Fehler'}</h3>
          {b.fehler && <pre className="mono" style={{ whiteSpace: 'pre-wrap', maxHeight: 260, overflow: 'auto', fontSize: 12, color: 'var(--text-dim)', margin: 0 }}>{b.fehler}</pre>}
        </div>
      )}
      {(b.gruppen || []).length > 0 && (
        <div style={box}>
          <h3 style={h3}>Absturzgruppen dieses Berichts</h3>
          <Gruppen liste={b.gruppen} oeffne={() => {}} neuLaden={laden} />
        </div>
      )}
      <KiFragen key={b.id} b={b} />
      <ServerSeite konto={b.konto} zeit={abst.length ? Math.max(...abst.map((d) => Number(d.zeit))) : 0} />
      <div style={box}>
        <h3 style={h3}>Rechner</h3>
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(240px, 1fr))', gap: '8px 24px', fontSize: 13 }}>
          {angaben.map(([k, v]) => (
            <div key={k}><div className="td-muted" style={{ fontSize: 11, textTransform: 'uppercase', letterSpacing: 0.5 }}>{k}</div><div>{v}</div></div>
          ))}
        </div>
      </div>
      {abst.length > 0 && (
        <div style={box}>
          <h3 style={h3}>Abstürze in diesem Bericht ({abst.length})</h3>
          <Tabelle kopf={['Zeit', 'Absturz', 'Datei']} leer="">
            {abst.map((d) => (
              <tr key={d.id}>
                <td style={{ whiteSpace: 'nowrap' }}>{datum(d.zeit, true)}</td>
                <td><span style={kurz} title={d.signatur}>{d.signatur}</span></td>
                <td><button style={link} className="mono" onClick={() => setOffen(b.dateien_liste.indexOf(d))}>{d.name.split('/').pop()}</button></td>
              </tr>
            ))}
          </Tabelle>
        </div>
      )}
      <div style={box}>
        <h3 style={h3}>Dateien ({(b.dateien_liste || []).length})</h3>
        <Tabelle kopf={['Datei', 'Größe', 'Stand', '']} leer="Keine Dateien.">
          {(b.dateien_liste || []).map((d, i) => (
            <tr key={d.id}>
              <td><button style={link} className="mono" onClick={() => setOffen(i)}>{d.name}</button></td>
              <td style={{ whiteSpace: 'nowrap' }}>{bytes(d.gesamt)}</td>
              <td>{Number(d.fertig) ? <span className="badge badge-green">vollständig</span> : <span className="badge badge-warn">unvollständig ({bytes(d.da)})</span>}</td>
              <td style={{ textAlign: 'right', whiteSpace: 'nowrap' }}>
                <button className="btn btn-secondary btn-xs" onClick={() => setOffen(i)}>Ansehen</button>{' '}
                <button className="btn btn-ghost btn-xs" onClick={() => lade(d)}>Herunterladen</button>
              </td>
            </tr>
          ))}
        </Tabelle>
      </div>
      {offen !== null && <Betrachter dateien={b.dateien_liste} index={offen} setIndex={setOffen} lade={lade} />}
    </>
  );
}

const quote = (abst, ber) => (Number(ber) ? `${(Number(abst) / Number(ber)).toLocaleString('de-DE', { maximumFractionDigits: 2 })}` : '–');
const proz = (a, b) => (Number(b) ? `${Math.round((Number(a || 0) * 100) / Number(b))} %` : '–');

// Balken je Tag: Spielstarts (grau) und Abstürze (rot), fehlende Tage mit 0
function Verlauf({ verlauf, tage }) {
  const map = Object.fromEntries((verlauf || []).map((v) => [v.tag, v]));
  const liste = [];
  const heute = new Date();
  for (let i = Math.min(tage, 90) - 1; i >= 0; i--) {
    const d = new Date(heute.getFullYear(), heute.getMonth(), heute.getDate() - i);
    const k = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    liste.push({ k, d, ...(map[k] || { berichte: 0, abstuerze: 0, clients: 0 }) });
  }
  const max = Math.max(1, ...liste.map((t) => Math.max(t.berichte, t.abstuerze)));
  const W = 100 / liste.length;
  return (
    <div>
      <div style={{ display: 'flex', alignItems: 'flex-end', gap: 2, height: 140, borderBottom: '1px solid var(--border)' }}>
        {liste.map((t) => (
          <div key={t.k} title={`${t.d.toLocaleDateString('de-DE')}: ${t.berichte} Spielstarts, ${t.abstuerze} Abstürze, ${t.clients} Clients`}
            style={{ flex: `0 0 calc(${W}% - 2px)`, display: 'flex', alignItems: 'flex-end', gap: 1, height: '100%' }}>
            <div style={{ flex: 1, height: `${(t.berichte / max) * 100}%`, background: 'var(--text-dim)', opacity: 0.55, borderRadius: '2px 2px 0 0' }} />
            <div style={{ flex: 1, height: `${(t.abstuerze / max) * 100}%`, background: 'var(--red)', borderRadius: '2px 2px 0 0' }} />
          </div>
        ))}
      </div>
      <div className="td-muted" style={{ display: 'flex', justifyContent: 'space-between', fontSize: 11, marginTop: 4 }}>
        <span>{liste[0].d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' })}</span>
        <span>
          <span style={{ display: 'inline-block', width: 8, height: 8, background: 'var(--text-dim)', opacity: 0.55, marginRight: 4 }} />Spielstarts
          <span style={{ display: 'inline-block', width: 8, height: 8, background: 'var(--red)', margin: '0 4px 0 12px' }} />Abstürze
        </span>
        <span>heute</span>
      </div>
    </div>
  );
}

function Quoten({ titel, zeilen }) {
  const leer = titel.startsWith('Renderer') ? 'Windows/kein Launcher' : titel === 'Konto' ? 'ohne Konto' : 'unbekannt';
  return (
    <div style={{ ...box, marginBottom: 0, padding: 14 }}>
      <div className="td-muted" style={{ fontSize: 11, fontWeight: 700, textTransform: 'uppercase', letterSpacing: 0.5, marginBottom: 8 }}>{titel}</div>
      <Tabelle kopf={['Wert', 'Clients', 'Starts', 'Abstürze', 'je Start', 'Starts mit Absturz']} leer="noch nichts">
        {zeilen.map((z, i) => (
          <tr key={i}>
            <td><span style={{ ...kurz, maxWidth: 260 }} title={z.w}>{z.w && z.w !== '0' ? z.w : <span className="td-muted">{leer}</span>}</span></td>
            <td>{z.clients}</td><td>{z.berichte}</td>
            <td>{Number(z.abstuerze) ? <span style={{ color: 'var(--red)', fontWeight: 600 }}>{z.abstuerze}</span> : 0}</td>
            <td>{quote(z.abstuerze, z.berichte)}</td>
            <td>{proz(z.berichte_mit, z.berichte)}</td>
          </tr>
        ))}
      </Tabelle>
    </div>
  );
}

const REITER = [['ueberblick', 'Überblick'], ['abstuerze', 'Abstürze'], ['berichte', 'Berichte'], ['systeme', 'Systeme']];

export default function ClientberichtePage() {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [tage, setTage] = useState(30);
  const [reiter, setReiter] = useState('ueberblick');
  const [nurAbst, setNurAbst] = useState(false);
  const [bericht, setBericht] = useState(null);
  const load = useCallback(async () => {
    try { setD(await api.getClientberichte(tage)); setFehler(''); } catch (e) { setFehler(e.message); }
  }, [tage]);
  useEffect(() => { load(); }, [load]);

  if (bericht) return <div className="page"><Bericht id={bericht} zurueck={() => setBericht(null)} /></div>;
  const z = d?.zahlen || {};
  const starts = d ? d.berichte.filter((b) => Number(b.erstellt) >= Date.now() / 1000 - tage * 86400).length : 0;
  const mitAbst = d ? d.berichte.filter((b) => b.art === 'absturz' && Number(b.erstellt) >= Date.now() / 1000 - tage * 86400).length : 0;
  const abstGruppen = d ? (d.gruppen || []) : [];
  const abstZahl = abstGruppen.reduce((a, g) => a + Number(g.n), 0);
  const offenZahl = abstGruppen.filter((g) => g.status === 'neu' || g.wieder).length;
  const autoSetzen = async (an) => { try { await api.clientberichtAuto(an); load(); } catch (e) { toast(e.message, 'error'); } };
  const berichte = d ? d.berichte.filter((b) => !nurAbst || b.art === 'absturz') : [];
  const reiterStil = (an) => ({
    background: 'none', border: 0, borderBottom: `2px solid ${an ? 'var(--gold)' : 'transparent'}`, color: an ? 'var(--gold)' : 'var(--text-dim)',
    padding: '8px 14px', cursor: 'pointer', fontWeight: 600, fontSize: 13,
  });
  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Client-Berichte</h2>
          <p className="page-sub">Logs, Abstürze und Systemangaben, die die Spiel-Clients bei jedem Start schicken</p>
        </div>
        <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
          <select value={tage} onChange={(e) => setTage(Number(e.target.value))}>
            {[1, 7, 30, 90, 365].map((t) => <option key={t} value={t}>{t === 1 ? 'letzter Tag' : `letzte ${t} Tage`}</option>)}
          </select>
          <button className="btn btn-secondary" onClick={load}>Aktualisieren</button>
        </div>
      </div>
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {!d && !fehler && <div className="loading-text">Lade …</div>}
      {d && (
        <>
          <div style={{ display: 'flex', gap: 4, borderBottom: '1px solid var(--border)', marginBottom: 16 }}>
            {REITER.map(([k, t]) => (
              <button key={k} style={reiterStil(reiter === k)} onClick={() => setReiter(k)}>
                {t}{k === 'abstuerze' && offenZahl ? <span className="badge badge-red" style={{ marginLeft: 6 }} title="neue oder wieder aufgetretene Absturzarten">{offenZahl}</span> : null}
              </button>
            ))}
          </div>

          {reiter === 'ueberblick' && (
            <>
              <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(150px, 1fr))', gap: 16, marginBottom: 16 }}>
                {[
                  ['Aktive Clients', z.clients], ['Spielstarts', z.berichte], ['Abstürze', abstZahl], ['Absturzarten', abstGruppen.length],
                  ['Starts mit Absturz', proz(mitAbst, starts)], ['Abstürze je Client', quote(abstZahl, z.clients)], ['Ablage gesamt', bytes(z.bytes)],
                ].map(([t, v]) => (
                  <div key={t} className="stat-card"><div className="stat-value">{v}</div><div className="stat-label">{t}</div></div>
                ))}
              </div>
              <div style={box}>
                <h3 style={h3}>Verlauf je Tag</h3>
                <Verlauf verlauf={d.verlauf} tage={tage} />
              </div>
              <div style={box}>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline' }}>
                  <h3 style={h3}>Häufigste Absturzarten</h3>
                  {abstGruppen.length > 5 && <button style={link} onClick={() => setReiter('abstuerze')}>alle {abstGruppen.length} →</button>}
                </div>
                <Gruppen liste={abstGruppen.slice(0, 5)} oeffne={setBericht} neuLaden={load} kompakt />
              </div>
            </>
          )}

          {reiter === 'abstuerze' && (
            <>
              <div style={box}>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', gap: 12, flexWrap: 'wrap' }}>
                  <h3 style={h3}>Absturzarten (gruppiert nach Ursache)</h3>
                  <label className="td-muted" style={{ fontSize: 12, display: 'flex', gap: 6, alignItems: 'center', cursor: 'pointer' }}
                    title="Taucht eine neue Absturzart auf, analysiert die KI den Bericht nach 5 Minuten und legt ein Ticket im Eingang des Arbeitsbretts an.">
                    <input type="checkbox" checked={!!d.auto_ki} onChange={(e) => autoSetzen(e.target.checked)} /> neue Absturzarten automatisch analysieren + Ticket
                  </label>
                </div>
                <p className="td-muted" style={{ fontSize: 12, margin: '-4px 0 12px' }}>
                  Gleiche Ursache = eine Zeile, auch wenn die Datei im Fehlertext wechselt. Jeder Absturz zählt einmal, auch wenn der Client die Datei mehrfach schickt.
                </p>
                <Gruppen liste={abstGruppen} oeffne={setBericht} neuLaden={load} />
              </div>
              <div style={box}>
                <h3 style={h3}>Abstürze je Client-Version</h3>
                <Tabelle kopf={['Version', 'zuerst gesehen', 'zuletzt', 'Clients', 'Starts', 'Abstürze', 'je Start']} leer="noch nichts">
                  {(d.versionen || []).map((v) => {
                    const q = Number(v.starts) ? Number(v.abstuerze) / Number(v.starts) : 0;
                    return (
                      <tr key={v.v}>
                        <td>{v.v}</td>
                        <td className="td-muted" style={{ whiteSpace: 'nowrap' }}>{datum(v.erst)}</td>
                        <td className="td-muted" style={{ whiteSpace: 'nowrap' }}>{datum(v.zuletzt)}</td>
                        <td>{v.clients}</td><td>{v.starts}</td>
                        <td>{Number(v.abstuerze) ? <span style={{ color: 'var(--red)', fontWeight: 600 }}>{v.abstuerze}</span> : 0}</td>
                        <td style={{ minWidth: 140 }}>
                          <span style={{ display: 'inline-block', width: 60, height: 6, background: 'var(--surface2)', borderRadius: 3, marginRight: 6, verticalAlign: 'middle' }}>
                            <span style={{ display: 'block', height: 6, width: `${Math.min(100, q * 100)}%`, background: q > 0.3 ? 'var(--red)' : 'var(--gold)', borderRadius: 3 }} />
                          </span>
                          {quote(v.abstuerze, v.starts)}
                        </td>
                      </tr>
                    );
                  })}
                </Tabelle>
                <p className="td-muted" style={{ fontSize: 12, marginTop: 8 }}>Neueste Version oben – steigt „je Start“ nach einem Update, hat das Update etwas verschlechtert.</p>
              </div>
              <div style={box}>
                <h3 style={h3}>Absturzquote nach Merkmal</h3>
                <p className="td-muted" style={{ fontSize: 12, margin: '-6px 0 12px' }}>
                  Starts = gesendete Berichte (einer je Spielstart). „je Start“ = Abstürze geteilt durch Starts – hoch heißt: dort lohnt sich die Suche.
                </p>
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(520px, 1fr))', gap: 12 }}>
                  {(d.quote || []).map(([titel, zeilen]) => <Quoten key={titel} titel={titel} zeilen={zeilen} />)}
                </div>
              </div>
            </>
          )}

          {reiter === 'berichte' && (
            <div style={box}>
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline' }}>
                <h3 style={h3}>Berichte ({berichte.length})</h3>
                <label className="td-muted" style={{ fontSize: 13, display: 'flex', gap: 6, alignItems: 'center', cursor: 'pointer' }}>
                  <input type="checkbox" checked={nurAbst} onChange={(e) => setNurAbst(e.target.checked)} /> nur Abstürze
                </label>
              </div>
              <Tabelle kopf={['Zeit', 'Art', 'Absturz', 'Konto', 'System', 'Dateien', 'Größe']} leer="Keine Berichte.">
                {berichte.map((b) => (
                  <tr key={b.id} onClick={() => setBericht(b.id)} style={{ cursor: 'pointer' }}>
                    <td style={{ whiteSpace: 'nowrap', color: 'var(--gold)' }}>{datum(b.erstellt)}</td>
                    <td><Art art={b.art} /></td>
                    <td><span style={{ ...kurz, maxWidth: 420 }} title={b.signatur}>{b.signatur || <span className="td-muted">–</span>}</span></td>
                    <td>{b.konto || <span className="mono td-muted">{String(b.client).slice(0, 8)}</span>}</td>
                    <td className="td-muted" style={{ whiteSpace: 'nowrap' }}>{system(b)}</td>
                    <td>{b.dateien}</td>
                    <td style={{ whiteSpace: 'nowrap' }}>{bytes(b.bytes)}</td>
                  </tr>
                ))}
              </Tabelle>
              <p className="td-muted" style={{ fontSize: 12, marginTop: 8 }}>Die neuesten 100 Berichte, unabhängig vom Zeitraum.</p>
            </div>
          )}

          {reiter === 'systeme' && (
            <div style={box}>
              <h3 style={h3}>Systeme der Clients im Zeitraum</h3>
              <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(280px, 1fr))', gap: 12 }}>
                {d.systeme.map(([titel, zeilen]) => (
                  <Verteilung key={titel} titel={titel} zeilen={zeilen} leer={titel.startsWith('Renderer') ? 'Windows/kein Launcher' : undefined} />
                ))}
              </div>
            </div>
          )}
        </>
      )}
    </div>
  );
}
