// Seite „Wissensdatenbank“ (SW-807): Artikel, Reihenfolge, Kategorien, Begrüßung, Nutzung, Tipps und Sicherungen.
// Früher wp-admin → Website-Pflege → Wissensdatenbank. Die Daten liefert WordPress (dienste/cms/features/wissen.php,
// REST sw/v1/vw/wissen/…), die Route wpseite.js reicht durch. Adresse mit Auswahl: /verwaltung/wissen?nr=<n>|neu, ?ansicht=tipps&s=<id>.
import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 12px', fontSize: 15, color: 'var(--gold)' };
const zeit = (t, kurz) => (t ? new Date(Number(t) * 1000).toLocaleString('de-DE', kurz
  ? { day: '2-digit', month: '2-digit', year: 'numeric' }
  : { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '–');
const wp = (pfad, methode, daten, q) => api.wpSeite('wissen', pfad, methode, daten, q);
const ANSICHTEN = [['artikel', 'Artikel'], ['nutzung', 'Nutzung'], ['kategorien', 'Kategorien & Begrüßung'], ['tipps', 'Tipps (Almanach)'], ['sicherungen', 'Sicherungen']];

function Tabelle({ kopf, leer, children }) {
  const zeilen = React.Children.toArray(children);
  return (
    <div className="table-wrap">
      <table className="data-table">
        <thead><tr>{kopf.map((k, i) => <th key={i}>{k}</th>)}</tr></thead>
        <tbody>{zeilen.length ? zeilen : <tr><td colSpan={kopf.length} className="td-muted">{leer}</td></tr>}</tbody>
      </table>
    </div>
  );
}

function Marken({ a }) {
  return (
    <>
      {a.oft && <span className="badge badge-green" style={{ marginRight: 4 }}>Oft gefragt{a.platz ? ` #${a.platz}` : ''}</span>}
      {a.neu && <span className="badge badge-warn" style={{ marginRight: 4 }}>Aktualisiert</span>}
      {a.start && <span className="badge badge-dim">Startauswahl</span>}
    </>
  );
}

// Kleine Vorschau: „# Überschrift“, „- Punkt“, `Befehl`, Leerzeile = Absatz (wie auf der Website, ohne Platzhalter-Auflösung)
function Vorschau({ text }) {
  const teile = (s) => s.split(/(`[^`]+`)/).map((t, i) => (i % 2 ? <code key={i} className="mono" style={{ color: 'var(--gold)' }}>{t.slice(1, -1)}</code> : t));
  const out = [];
  let liste = [];
  const leeren = () => { if (liste.length) { out.push(<ul key={`u${out.length}`} style={{ margin: '4px 0 8px', paddingLeft: 20 }}>{liste}</ul>); liste = []; } };
  (text || '').split('\n').forEach((z, i) => {
    const l = z.trim();
    if (l.startsWith('- ')) { liste.push(<li key={i}>{teile(l.slice(2))}</li>); return; }
    leeren();
    if (l.startsWith('# ')) out.push(<div key={i} style={{ fontWeight: 700, color: 'var(--gold)', margin: '10px 0 4px' }}>{teile(l.slice(2))}</div>);
    else if (l) out.push(<p key={i} style={{ margin: '4px 0' }}>{teile(l)}</p>);
  });
  leeren();
  return <div style={{ fontSize: 13, lineHeight: 1.5 }}>{out}</div>;
}

function Artikel({ onMeldung, anfangNr }) {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [reihe, setReihe] = useState(null);   // Reihenfolge der Artikel-Nummern (lokal, bis gespeichert)
  const [edit, setEdit] = useState(anfangNr ?? null);   // null = Liste, 'neu' oder Nummer
  const [f, setF] = useState(null);
  const [busy, setBusy] = useState(false);

  const laden = useCallback(async () => {
    setFehler('');
    try {
      const r = await wp('artikel', 'GET');
      setD(r);
      setReihe(r.liste.map((a) => a.nr));
    } catch (e) { setFehler(e.message); }
  }, []);
  useEffect(() => { laden(); }, [laden]);

  useEffect(() => {
    if (edit === null || !d) { setF(null); return; }
    if (edit === 'neu') { setF({ titel: '', katunter: `${d.kategorien[0]?.nr || 1}:${d.kategorien[0]?.unter?.length ? 1 : 0}`, oft: false, klein: false, stichworte: '', text: '', jetzt: null }); return; }
    let weg = false;
    setF(null);
    wp('artikel', 'GET', undefined, { nr: String(edit) }).then((r) => {
      if (weg) return;
      const a = r.artikel;
      setF({ titel: a.titel, katunter: `${a.kat}:${a.unter}`, oft: a.oft, klein: false, stichworte: a.stichworte, text: a.text, jetzt: a.jetzt });
    }).catch((e) => { if (!weg) { setFehler(e.message); setEdit(null); } });
    return () => { weg = true; };
  }, [edit, d && d.status.hash]); // eslint-disable-line react-hooks/exhaustive-deps

  if (fehler && !d) return <div style={{ ...box, color: 'var(--red, #e55)' }}>{fehler} <button className="btn btn-ghost btn-sm" onClick={laden}>Erneut versuchen</button></div>;
  if (!d) return <div className="td-muted">Lädt …</div>;
  const st = d.status;
  const gesperrt = st.gesperrt;

  const tun = async (pfad, daten, danach) => {
    setBusy(true);
    try {
      const r = await wp(pfad, 'POST', { ...daten, hash: st.hash });
      toast(r.msg);
      onMeldung?.();
      await laden();
      danach?.(r);
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };

  if (edit !== null) {
    if (!f) return <div className="td-muted">Lädt …</div>;
    const neu = edit === 'neu';
    const opts = [];
    let gefunden = false;
    d.kategorien.forEach((k) => {
      if (!k.unter.length) { const v = `${k.nr}:0`; gefunden = gefunden || v === f.katunter; opts.push(<option key={v} value={v}>{k.name}</option>); return; }
      k.unter.forEach((u, ui) => { const v = `${k.nr}:${ui + 1}`; gefunden = gefunden || v === f.katunter; opts.push(<option key={v} value={v}>{k.name} › {u}</option>); });
    });
    const speichern = () => tun('artikel', { nr: neu ? 'neu' : edit, titel: f.titel, katunter: f.katunter, oft: f.oft, klein: f.klein, stichworte: f.stichworte, text: f.text },
      (r) => { if (neu && r.nr !== null && r.nr !== undefined) setEdit(r.nr); });
    const loeschen = () => {
      if (!window.confirm(`Artikel „${f.titel}“ wirklich löschen? Vorher wird eine Sicherung der Datei angelegt.`)) return;
      tun('artikel/loeschen', { nr: edit }, () => setEdit(null));
    };
    const werkzeug = (art) => {
      const ta = document.getElementById('sw-wdb-text');
      const von = ta ? ta.selectionStart : f.text.length;
      const bis = ta ? ta.selectionEnd : f.text.length;
      let t = f.text;
      if (art === 'cmd') t = `${t.slice(0, von)}\`${t.slice(von, bis) || 'befehl'}\`${t.slice(bis)}`;
      else {
        const start = t.lastIndexOf('\n', von - 1) + 1;
        t = `${t.slice(0, start)}${art === 'h' ? '# ' : '- '}${t.slice(start)}`;
      }
      setF({ ...f, text: t });
    };
    return (
      <div>
        <p><button className="btn btn-ghost btn-sm" onClick={() => setEdit(null)}>← Alle Artikel</button></p>
        <div className="grid-2" style={{ display: 'grid', gridTemplateColumns: 'minmax(0,1fr) minmax(0,1fr)', gap: 16 }}>
          <div style={box}>
            <h3 style={h3}>{neu ? 'Neuer Artikel' : 'Artikel bearbeiten'}</h3>
            <fieldset disabled={gesperrt || busy} style={{ border: 0, padding: 0, margin: 0 }}>
              <div className="form-group"><label>Titel</label>
                <input type="text" maxLength={120} value={f.titel} onChange={(e) => setF({ ...f, titel: e.target.value })} style={{ width: '100%' }} /></div>
              <div className="form-group"><label>Kategorie</label>
                <select value={f.katunter} onChange={(e) => setF({ ...f, katunter: e.target.value })}>
                  {!gefunden && <option value="">– bitte wählen –</option>}{opts}
                </select></div>
              <div className="form-group">
                <label style={{ display: 'block' }}><input type="checkbox" checked={f.oft} onChange={(e) => setF({ ...f, oft: e.target.checked })} /> Startauswahl „Oft gefragt“
                  <span className="td-muted"> – Vorsprung, solange es wenig Nutzung gibt; danach entscheiden Aufrufe und Suchen</span></label>
                {f.jetzt && <div className="td-muted" style={{ fontSize: 12 }}>Gerade: {f.jetzt.oft ? `„Oft gefragt“ (Platz ${f.jetzt.platz})` : 'nicht unter „Oft gefragt“'} · Wert {f.jetzt.wert}{f.jetzt.neu ? ' · „Kürzlich aktualisiert“' : ''}</div>}
                {!neu && <label style={{ display: 'block' }}><input type="checkbox" checked={f.klein} onChange={(e) => setF({ ...f, klein: e.target.checked })} /> Kleine Korrektur – nicht als „Kürzlich aktualisiert“ kennzeichnen</label>}
              </div>
              <div className="form-group"><label>Stichworte <span className="td-muted">zusätzliche Suchbegriffe, durch Leerzeichen getrennt</span></label>
                <input type="text" maxLength={300} value={f.stichworte} onChange={(e) => setF({ ...f, stichworte: e.target.value })} style={{ width: '100%' }} /></div>
              <div className="form-group"><label>Text</label>
                <div style={{ display: 'flex', gap: 6, marginBottom: 6 }}>
                  <button type="button" className="btn btn-ghost btn-xs" onClick={() => werkzeug('h')}># Überschrift</button>
                  <button type="button" className="btn btn-ghost btn-xs" onClick={() => werkzeug('li')}>- Aufzählung</button>
                  <button type="button" className="btn btn-ghost btn-xs" onClick={() => werkzeug('cmd')}>`Befehl`</button>
                </div>
                <textarea id="sw-wdb-text" className="mono" rows={20} value={f.text} onChange={(e) => setF({ ...f, text: e.target.value })} style={{ width: '100%' }} />
                <div className="td-muted" style={{ fontSize: 12, marginTop: 4 }}>
                  Phasenfest schreiben: <span className="mono">{'{stufe}'}</span> Höchststufe, <span className="mono">{'{erweiterung}'}</span> aktuelle Erweiterung,
                  {' '}<span className="mono">{'{erlaubt}'}</span> freigeschaltete, <span className="mono">{'{gesperrt}'}</span> noch gesperrte, <span className="mono">{'{welten}'}</span> bespielbare Kontinente.
                  Eine Zeile mit leerem Platzhalter fällt weg. Nie „Stufe 60“ fest schreiben. Keinen senkrechten Strich „|“ verwenden.
                </div></div>
              <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                <button className="btn btn-primary btn-sm" onClick={speichern}>{neu ? 'Artikel anlegen' : 'Artikel speichern'}</button>
                <button className="btn btn-ghost btn-sm" onClick={() => setEdit(null)}>Abbrechen</button>
                {!neu && <button className="btn btn-danger btn-sm" style={{ marginLeft: 'auto' }} onClick={loeschen}>Artikel löschen</button>}
              </div>
            </fieldset>
          </div>
          <div style={box}>
            <h3 style={h3}>Vorschau {f.jetzt?.url && <a href={f.jetzt.url} target="_blank" rel="noreferrer" style={{ fontSize: 12, marginLeft: 8 }}>auf der Website ansehen</a>}</h3>
            <Vorschau text={f.text} />
          </div>
        </div>
      </div>
    );
  }

  const geaendert = reihe && reihe.some((n, i) => n !== i);
  const schieben = (i, dir) => {
    const j = i + dir;
    if (j < 0 || j >= reihe.length) return;
    const r = [...reihe];
    [r[i], r[j]] = [r[j], r[i]];
    setReihe(r);
  };
  const reiheSpeichern = () => {
    const pos = new Array(reihe.length);
    reihe.forEach((nr, i) => { pos[nr] = i + 1; });
    tun('reihenfolge', { pos });
  };
  const byNr = Object.fromEntries(d.liste.map((a) => [a.nr, a]));
  return (
    <div style={box}>
      <div style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 10 }}>
        <h3 style={{ ...h3, margin: 0 }}>Artikel ({d.liste.length})</h3>
        <button className="btn btn-primary btn-sm" style={{ marginLeft: 'auto' }} disabled={gesperrt} onClick={() => setEdit('neu')}>Neuer Artikel</button>
        <button className="btn btn-primary btn-sm" disabled={busy || gesperrt || !geaendert} onClick={reiheSpeichern}>Reihenfolge speichern</button>
        {geaendert && <button className="btn btn-ghost btn-sm" onClick={() => setReihe(d.liste.map((a) => a.nr))}>Verwerfen</button>}
      </div>
      <p className="td-muted" style={{ fontSize: 12 }}>Die Reihenfolge gilt auch im Spiel; „Oft gefragt“ steht dort immer oben, sortiert nach Nutzung. Mit ▲ ▼ verschieben, dann „Reihenfolge speichern“.
        {geaendert ? ' Reihenfolge geändert – noch nicht gespeichert.' : ''}</p>
      <Tabelle kopf={['Pos.', 'Titel', 'Kategorie', 'Kennzeichen', 'Länge']} leer="Keine Artikel.">
        {reihe.map((nr, i) => {
          const a = byNr[nr];
          return (
            <tr key={nr}>
              <td style={{ whiteSpace: 'nowrap' }}>
                <button className="btn btn-ghost btn-xs" disabled={gesperrt || i === 0} onClick={() => schieben(i, -1)} aria-label="Nach oben">▲</button>
                <button className="btn btn-ghost btn-xs" disabled={gesperrt || i === reihe.length - 1} onClick={() => schieben(i, 1)} aria-label="Nach unten">▼</button> {i + 1}
              </td>
              <td><button className="btn btn-ghost btn-sm" style={{ color: 'var(--gold)', padding: 0 }} onClick={() => setEdit(a.nr)}>{a.titel}</button>
                {' '}<a href={a.url} target="_blank" rel="noreferrer" className="td-muted" style={{ fontSize: 12 }}>ansehen</a></td>
              <td>{a.kat_ok ? [a.kat, a.unter].filter(Boolean).join(' › ') : <span style={{ color: 'var(--red, #e55)' }}>{a.kat ? `${a.kat} › ?` : 'ohne gültige Kategorie'}</span>}</td>
              <td><Marken a={a} /></td>
              <td>{a.laenge.toLocaleString('de-DE')}</td>
            </tr>
          );
        })}
      </Tabelle>
    </div>
  );
}

function Nutzung({ onOeffnen }) {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [busy, setBusy] = useState(false);
  const laden = useCallback(async () => {
    try { setD(await wp('nutzung', 'GET')); setFehler(''); } catch (e) { setFehler(e.message); }
  }, []);
  useEffect(() => { laden(); }, [laden]);
  if (fehler) return <div style={{ ...box, color: 'var(--red, #e55)' }}>{fehler}</div>;
  if (!d) return <div className="td-muted">Lädt …</div>;
  const n = d.nutzung;
  if (!n.verfuegbar) {
    return <div style={box}>Noch keine Nutzungsdaten: Die Tabellen <span className="mono">sw_wdb_stand</span>, <span className="mono">sw_wdb_nutzung</span> und <span className="mono">sw_wdb_suche</span> in acore_characters
      legt der Spielserver an (Skript lua_scripts/Wissensdatenbank/Wissensdatenbank.lua, aktiv nach <span className="mono">reload ale</span> oder Neustart). Bis dahin gelten „Oft gefragt“ und „Kürzlich aktualisiert“ aus Artikel.lua.</div>;
  }
  const neuRechnen = async () => {
    setBusy(true);
    try { const r = await wp('nutzung/neu', 'POST', {}); toast(r.msg); await laden(); } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  return (
    <>
      <div style={box}>
        <p className="td-muted" style={{ marginTop: 0, fontSize: 13 }}>„Oft gefragt“ = die {n.oft_n} Artikel mit dem höchsten Wert. Wert = Aufrufe + ½ × Suchen, bei denen der Artikel der beste Treffer war
          (Website und Spiel; je Tag mit Halbwertszeit {n.halb} Tage) + {n.start_wert} für die Startauswahl. „Kürzlich aktualisiert“ = Text in den letzten {n.neu_tage} Tagen geändert. Admins, GMs und Bots zählen nicht.
          Zuletzt berechnet: {zeit(n.berechnet)}</p>
        <button className="btn btn-ghost btn-sm" disabled={busy} onClick={neuRechnen}>Jetzt neu berechnen</button>
      </div>
      <div style={box}>
        <h3 style={h3}>Artikel</h3>
        <Tabelle kopf={['Titel', 'Wert', 'Website (30 T.)', 'Spiel (30 T.)', 'Suchtreffer', 'Kennzeichen', 'Text geändert']} leer="Keine Artikel.">
          {n.artikel.map((a) => (
            <tr key={a.nr}>
              <td><button className="btn btn-ghost btn-sm" style={{ color: 'var(--gold)', padding: 0 }} onClick={() => onOeffnen(a.nr)}>{a.titel}</button></td>
              <td>{a.wert.toLocaleString('de-DE')}</td><td>{a.web}</td><td>{a.spiel}</td><td>{a.suchtreffer}</td>
              <td><Marken a={a} /></td>
              <td>{a.geaendert ? zeit(a.geaendert, true) : <span className="td-muted">länger her</span>}</td>
            </tr>
          ))}
        </Tabelle>
      </div>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(320px,1fr))', gap: 16 }}>
        <div style={box}>
          <h3 style={h3}>Häufigste Suchen (30 Tage)</h3>
          <Tabelle kopf={['Suchbegriff', 'Anzahl', 'Artikel gefunden']} leer="Noch keine Suchen gezählt.">
            {n.suchen.map((x) => <tr key={x.begriff}><td>{x.begriff}</td><td>{x.n}</td><td>{x.treffer}</td></tr>)}
          </Tabelle>
        </div>
        <div style={box}>
          <h3 style={h3}>Gesucht, aber kein Artikel (30 Tage)</h3>
          <p className="td-muted" style={{ fontSize: 12 }}>Ideen für neue Artikel oder zusätzliche Stichworte. (Quests und Gegenstände aus dem Almanach zählen hier nicht als Treffer.)</p>
          <Tabelle kopf={['Suchbegriff', 'Anzahl']} leer="Keine.">
            {n.ohne_treffer.map((x) => <tr key={x.begriff}><td>{x.begriff}</td><td>{x.n}</td></tr>)}
          </Tabelle>
        </div>
      </div>
    </>
  );
}

function Kategorien({ onMeldung }) {
  const [d, setD] = useState(null);
  const [zeilen, setZeilen] = useState([]);
  const [motd, setMotd] = useState('');
  const [hinweis, setHinweis] = useState('');
  const [neuZ, setNeuZ] = useState({ pos: 99, name: '', unter: '', symbol: '' });   // leere letzte Zeile = neue Kategorie
  const [fehler, setFehler] = useState('');
  const [busy, setBusy] = useState(false);
  const laden = useCallback(async () => {
    try {
      const r = await wp('kategorien', 'GET');
      setD(r);
      setMotd(r.motd);
      setHinweis(r.hinweis);
      setZeilen(r.kategorien.map((k, i) => ({ alt: k.alt, pos: i + 1, name: k.name, unter: k.unter.join('\n'), symbol: k.symbol, weg: false })));
      setNeuZ({ pos: r.kategorien.length + 1, name: '', unter: '', symbol: '' });
      setFehler('');
    } catch (e) { setFehler(e.message); }
  }, []);
  useEffect(() => { laden(); }, [laden]);
  if (fehler && !d) return <div style={{ ...box, color: 'var(--red, #e55)' }}>{fehler}</div>;
  if (!d) return <div className="td-muted">Lädt …</div>;
  const gesperrt = d.status.gesperrt;
  const tun = async (pfad, daten) => {
    setBusy(true);
    try {
      const r = await wp(pfad, 'POST', { ...daten, hash: d.status.hash });
      toast(r.msg);
      onMeldung?.();
      await laden();
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const alle = [...zeilen, { ...neuZ, alt: null, weg: false, neu: true }];
  const set = (i, k, v) => (i >= zeilen.length ? setNeuZ({ ...neuZ, [k]: v }) : setZeilen(zeilen.map((z, j) => (j === i ? { ...z, [k]: v } : z))));
  return (
    <>
      <div style={box}>
        <h3 style={h3}>Begrüßung</h3>
        <fieldset disabled={gesperrt || busy} style={{ border: 0, padding: 0, margin: 0 }}>
          <div className="form-group"><label>Begrüßung <span className="td-muted">(Nachricht des Tages im Hilfe-Fenster und Begrüßung auf der Website, höchstens 200 Zeichen)</span></label>
            <input type="text" maxLength={200} value={motd} onChange={(e) => setMotd(e.target.value)} style={{ width: '100%' }} /></div>
          <div className="form-group"><label>Hinweis (optional) <span className="td-muted">(z. B. Wartungsankündigung; leer lassen, wenn es nichts gibt)</span></label>
            <input type="text" maxLength={300} value={hinweis} onChange={(e) => setHinweis(e.target.value)} style={{ width: '100%' }} /></div>
          <button className="btn btn-primary btn-sm" onClick={() => tun('begruessung', { motd, hinweis })}>Begrüßung speichern</button>
        </fieldset>
      </div>
      <div style={box}>
        <h3 style={h3}>Kategorien</h3>
        <p className="td-muted" style={{ fontSize: 12 }}>Artikel verweisen auf die Nummer ihrer Kategorie und Unterkategorie. Beim Umsortieren, Umbenennen oder Entfernen werden die Artikel automatisch mit umgehängt.
          Eine Kategorie oder Unterkategorie, die noch Artikel enthält, lässt sich nicht entfernen. Symbol: Name eines WoW-Symbols (wie bei Wowhead), leer = Standard. Die leere letzte Zeile legt eine neue Kategorie an.</p>
        <fieldset disabled={gesperrt || busy} style={{ border: 0, padding: 0, margin: 0 }}>
          <Tabelle kopf={['Pos.', 'Name', 'Unterkategorien (eine pro Zeile)', 'Symbol', 'Artikel', 'Entfernen']} leer="">
            {alle.map((z, i) => {
              const k = z.neu ? null : d.kategorien[z.alt];
              const std = k ? k.standard_symbol : '';
              const sym = z.symbol || std;
              return (
                <tr key={z.neu ? 'neu' : z.alt}>
                  <td><input type="number" min={1} style={{ width: 60 }} value={z.pos}
                    onChange={(e) => set(i, 'pos', e.target.value)} /></td>
                  <td><input type="text" maxLength={60} placeholder={z.neu ? 'Neue Kategorie' : ''} value={z.name} onChange={(e) => set(i, 'name', e.target.value)} /></td>
                  <td><textarea rows={3} value={z.unter} onChange={(e) => set(i, 'unter', e.target.value)} /></td>
                  <td style={{ whiteSpace: 'nowrap' }}>
                    {sym && <img src={`${d.symbol_basis}${sym}.jpg`} alt="" width={28} height={28} style={{ verticalAlign: 'middle', marginRight: 6 }} />}
                    <input type="text" maxLength={80} placeholder={std} value={z.symbol} style={{ width: 160 }}
                      onChange={(e) => set(i, 'symbol', e.target.value)} />
                  </td>
                  <td>{k ? k.artikel : '–'}</td>
                  <td>{k && <label><input type="checkbox" disabled={k.artikel > 0} title={k.artikel ? 'Enthält noch Artikel' : ''} checked={z.weg} onChange={(e) => set(i, 'weg', e.target.checked)} /> entfernen</label>}</td>
                </tr>
              );
            })}
          </Tabelle>
          <div style={{ marginTop: 10 }}>
            <button className="btn btn-primary btn-sm" onClick={() => tun('kategorien', {
              kat: alle.filter((z) => !z.neu || z.name.trim() || z.unter.trim()).map((z) => ({ alt: z.alt === null ? '' : z.alt, pos: z.pos, name: z.name, unter: z.unter, symbol: z.symbol, weg: z.weg })),
            })}>Kategorien speichern</button>
          </div>
        </fieldset>
      </div>
    </>
  );
}

function Tipps({ anfangSuche }) {
  const [filter, setFilter] = useState({ quelle: '', status: '', s: anfangSuche || '', seite: 1 });
  const [eingabe, setEingabe] = useState(anfangSuche || '');
  const [d, setD] = useState(null);
  const [texte, setTexte] = useState({});
  const [fehler, setFehler] = useState('');
  const [busy, setBusy] = useState(false);
  const laden = useCallback(async () => {
    try {
      const q = {};
      Object.entries(filter).forEach(([k, v]) => { if (v !== '' && v !== 1) q[k] = String(v); });
      const r = await wp('tipps', 'GET', undefined, q);
      setD(r.tipps);
      setTexte(Object.fromEntries((r.tipps.tipps || []).map((t) => [t.id, t.text])));
      setFehler('');
    } catch (e) { setFehler(e.message); }
  }, [filter]);
  useEffect(() => { laden(); }, [laden]);
  const tun = async (id, aktion) => {
    setBusy(true);
    try {
      const r = await wp('tipps', 'POST', { aktion, tipp: id, text: texte[id] });
      toast(r.msg);
      await laden();
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  if (fehler) return <div style={{ ...box, color: 'var(--red, #e55)' }}>{fehler}</div>;
  if (!d) return <div className="td-muted">Lädt …</div>;
  if (!d.verfuegbar) return <div style={box}>{d.grund}</div>;
  return (
    <div style={box}>
      <p style={{ marginTop: 0 }}>Tipps unter den Quest- und Item-Seiten im Spiel (Almanach: Questlog → „Almanach“, Alt-Klick auf Gegenstände, <span className="mono">/almanach</span>, <span className="mono">/ih</span>).
        Spieler-Tipps sind sofort sichtbar; hier kannst du sie bearbeiten oder ausblenden – im Spiel gilt das sofort.</p>
      <p><b>{d.spieler.toLocaleString('de-DE')}</b> Spieler-Tipps · <b>{d.ki.toLocaleString('de-DE')}</b> KI-Tipps (bisher {d.kosten.toLocaleString('de-DE')} $) · {d.ausgeblendet.toLocaleString('de-DE')} ausgeblendet.
        {' '}<span className="td-muted">KI-Tipps erzeugt <span className="mono">python3 -I werkzeuge/wdb_ki_tipps.py</span> auf der VM.</span></p>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 12 }}>
        <select value={filter.quelle} onChange={(e) => setFilter({ ...filter, quelle: e.target.value, seite: 1 })}>
          <option value="">Alle Quellen</option><option value="spieler">Spieler</option><option value="ki">KI</option></select>
        <select value={filter.status} onChange={(e) => setFilter({ ...filter, status: e.target.value, seite: 1 })}>
          <option value="">Sichtbar</option><option value="geloescht">Ausgeblendet</option></select>
        <input type="text" placeholder="Text, Spieler, Quest/Item oder ID" value={eingabe} style={{ width: 260 }}
          onChange={(e) => setEingabe(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') setFilter({ ...filter, s: eingabe, seite: 1 }); }} />
        <button className="btn btn-ghost btn-sm" onClick={() => setFilter({ ...filter, s: eingabe, seite: 1 })}>Filtern</button>
      </div>
      <Tabelle kopf={['Seite', 'Von', 'Tipp', '']} leer="Keine Tipps für diese Auswahl.">
        {d.tipps.map((t) => (
          <tr key={t.id}>
            <td><b>{t.titel || `${t.typ === 'q' ? 'Quest' : 'Gegenstand'} ${t.ziel}`}</b><div className="td-muted" style={{ fontSize: 12 }}>{t.typ === 'q' ? 'Quest' : 'Gegenstand'} {t.ziel}</div></td>
            <td>{t.quelle === 'ki' ? <>KI{t.modell && <div className="td-muted" style={{ fontSize: 12 }}>{t.modell}</div>}</> : t.name}
              <div className="td-muted" style={{ fontSize: 12 }}>{zeit(t.ts)}{t.geaendert_von ? ` · geändert: ${t.geaendert_von}` : ''}</div></td>
            <td style={{ minWidth: 320 }}>
              <textarea rows={3} style={{ width: '100%' }} value={texte[t.id] ?? ''} onChange={(e) => setTexte({ ...texte, [t.id]: e.target.value })} />
              <button className="btn btn-ghost btn-xs" disabled={busy || texte[t.id] === t.text} onClick={() => tun(t.id, 'speichern')}>Speichern</button>
            </td>
            <td>{t.status === 1
              ? <button className="btn btn-danger btn-xs" disabled={busy} onClick={() => tun(t.id, 'loeschen')}>Ausblenden</button>
              : <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => tun(t.id, 'zurueck')}>Wieder anzeigen</button>}</td>
          </tr>
        ))}
      </Tabelle>
      {d.seiten > 1 && (
        <p style={{ marginTop: 10 }}>Seite {d.seite} von {d.seiten} ({d.gesamt.toLocaleString('de-DE')} Tipps){' '}
          <button className="btn btn-ghost btn-sm" disabled={d.seite <= 1} onClick={() => setFilter({ ...filter, seite: d.seite - 1 })}>‹ Zurück</button>{' '}
          <button className="btn btn-ghost btn-sm" disabled={d.seite >= d.seiten} onClick={() => setFilter({ ...filter, seite: d.seite + 1 })}>Weiter ›</button></p>
      )}
    </div>
  );
}

function Sicherungen({ onMeldung }) {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [busy, setBusy] = useState(false);
  const laden = useCallback(async () => {
    try { setD(await wp('sicherungen', 'GET')); setFehler(''); } catch (e) { setFehler(e.message); }
  }, []);
  useEffect(() => { laden(); }, [laden]);
  if (fehler) return <div style={{ ...box, color: 'var(--red, #e55)' }}>{fehler}</div>;
  if (!d) return <div className="td-muted">Lädt …</div>;
  const wieder = async (name) => {
    if (!window.confirm('Diesen Stand wiederherstellen? Der aktuelle Stand wird vorher gesichert.')) return;
    setBusy(true);
    try {
      const r = await wp('sicherungen/wiederherstellen', 'POST', { datei: name, hash: d.status.hash });
      toast(r.msg);
      onMeldung?.();
      await laden();
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  return (
    <div style={box}>
      <p style={{ marginTop: 0 }}>Vor jedem Speichern legt der Editor eine Sicherung der bisherigen Datei an; die letzten {d.status.sicherung_n} bleiben.
        Beim Wiederherstellen wird der aktuelle Stand selbst wieder gesichert – du kannst also nichts verlieren.</p>
      <Tabelle kopf={['Sicherung', 'Zeitpunkt', 'Inhalt', '']} leer="Noch keine Sicherungen.">
        {d.sicherungen.map((s) => (
          <tr key={s.name}>
            <td className="mono">{s.name}</td><td>{zeit(s.zeit)}</td><td>{s.info}</td>
            <td>{s.ok && d.status.beschreibbar && <button className="btn btn-ghost btn-sm" disabled={busy} onClick={() => wieder(s.name)}>Wiederherstellen</button>}</td>
          </tr>
        ))}
      </Tabelle>
    </div>
  );
}

export default function WissenPage() {
  const q = new URLSearchParams(window.location.search);
  const startNr = q.get('nr');
  const [ansicht, setAnsicht] = useState(ANSICHTEN.some(([k]) => k === q.get('ansicht')) ? q.get('ansicht') : 'artikel');
  const [oeffneNr, setOeffneNr] = useState(startNr === 'neu' ? 'neu' : (startNr !== null && /^\d+$/.test(startNr) ? Number(startNr) : null));
  const [status, setStatus] = useState(null);
  const [fehler, setFehler] = useState('');
  const [schluessel, setSchluessel] = useState(0);   // erzwingt Neuladen des Kopfes nach Änderungen

  useEffect(() => {
    let weg = false;
    wp('', 'GET').then((r) => { if (!weg) { setStatus(r.status); setFehler(''); } }).catch((e) => { if (!weg) setFehler(e.message); });
    return () => { weg = true; };
  }, [schluessel]);
  const geaendert = () => setSchluessel((n) => n + 1);

  return (
    <div className="page">
      <div className="page-header"><h1>Wissensdatenbank</h1></div>
      {fehler && <div style={{ ...box, color: 'var(--red, #e55)' }}>{fehler}</div>}
      {status && (
        <div style={box}>
          <div><b>Datei:</b> <span className="mono">{status.datei}</span>
            {status.lesbar_ok && <> · geändert {zeit(status.mtime)} · {status.artikel_n} Artikel in {status.kategorien_n} Kategorien</>}</div>
          {status.zuletzt && <div className="td-muted" style={{ fontSize: 12 }}>Zuletzt gespeichert: {zeit(status.zuletzt.t)}{status.zuletzt.wer ? ` von ${status.zuletzt.wer}` : ''} – {status.zuletzt.was}</div>}
          <div className="td-muted" style={{ fontSize: 12, marginTop: 4 }}>Im Spiel gilt jede Änderung sofort: Der Server liest die Datei bei jedem Öffnen des Hilfe-Fensters neu. „Oft gefragt“ und „Kürzlich aktualisiert“ setzt die Website selbst (Reiter „Nutzung“).
            Vor jedem Speichern landet eine Sicherung. Website: <a href={status.website} target="_blank" rel="noreferrer">/{status.website_slug}/</a>{status.website_an ? '' : ' (noch Vorschau)'}</div>
          {!status.beschreibbar && <div style={{ marginTop: 8 }}><span className="badge badge-warn">Nur Lesen</span> Das Verzeichnis der Datei ist für die Website nicht beschreibbar – Speichern ist gesperrt.
            Damit der Editor schreiben kann, muss <span className="mono">lua_scripts/Wissensdatenbank</span> beschreibbar in den Container sw-cms eingebunden sein.</div>}
          {!status.lesbar_ok && <div style={{ marginTop: 8, color: 'var(--red, #e55)' }}><b>Artikel.lua lässt sich nicht lesen:</b> {status.fehler}
            {status.alter_stand ? ' Die Website zeigt den letzten gültigen Stand; im Spiel bleibt ebenfalls der zuletzt gültige Stand aktiv.' : ''} Bearbeiten ist erst wieder möglich, wenn die Datei in Ordnung ist – unter „Sicherungen“ lässt sich ein älterer Stand zurückholen.</div>}
        </div>
      )}
      <div style={{ display: 'flex', gap: 6, marginBottom: 16, flexWrap: 'wrap' }}>
        {ANSICHTEN.map(([k, l]) => (
          <button key={k} className={`btn btn-sm ${ansicht === k ? 'btn-primary' : 'btn-ghost'}`} onClick={() => { setAnsicht(k); if (k !== 'artikel') setOeffneNr(null); }}>{l}</button>
        ))}
      </div>
      {ansicht === 'artikel' && <Artikel key={`a${oeffneNr}`} onMeldung={geaendert} anfangNr={oeffneNr} />}
      {ansicht === 'nutzung' && <Nutzung onOeffnen={(nr) => { setOeffneNr(nr); setAnsicht('artikel'); }} />}
      {ansicht === 'kategorien' && <Kategorien onMeldung={geaendert} />}
      {ansicht === 'tipps' && <Tipps anfangSuche={q.get('s') || ''} />}
      {ansicht === 'sicherungen' && <Sicherungen onMeldung={geaendert} />}
    </div>
  );
}
