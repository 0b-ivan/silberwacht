import React, { useEffect, useState, useCallback } from 'react';
import { api } from '../api.js';

// SW-810: Schankraum-Halle zentral verwalten – Kanäle und Kategorien, Rollen und Rechte, Bannliste. Im Chat öffnen die
// Einstellungen der Halle diese Seite (#kanal=<ID> springt zum Kanal).
const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 16, marginBottom: 16 };
const titel = { margin: '0 0 10px', fontSize: 15, color: 'var(--gold)' };
const klein = { fontSize: 12 };
const LANGSAM = [[0, 'aus'], [5, '5 s'], [10, '10 s'], [30, '30 s'], [60, '1 min'], [300, '5 min'], [900, '15 min'], [3600, '1 Std.']];
const hat = (x, w) => Math.floor(x / w) % 2 === 1;        // Bits über 2^31 – keine Bit-Operatoren
const mit = (x, w, an) => (hat(x, w) === an ? x : an ? x + w : x - w);

function Reiter({ wert, setWert, liste }) {
  return (
    <div style={{ display: 'flex', gap: 6, marginBottom: 16, flexWrap: 'wrap' }}>
      {liste.map(([k, t]) => (
        <button key={k} className={`btn ${wert === k ? 'btn-primary' : 'btn-secondary'}`} onClick={() => setWert(k)}>{t}</button>
      ))}
    </div>
  );
}

// Dreistufig je Recht: erben → erlauben → verbieten
function Zelle({ o, w, setze }) {
  const s = hat(o.allow, w) ? 'an' : hat(o.deny, w) ? 'aus' : 'erbt';
  const weiter = { erbt: 'an', an: 'aus', aus: 'erbt' }[s];
  const farbe = { an: 'var(--green, #27ae60)', aus: 'var(--red, #c0392b)', erbt: 'var(--text-muted)' }[s];
  return (
    <button className="btn btn-ghost btn-xs" style={{ minWidth: 34, color: farbe }} title={`${s} – klicken: ${weiter}`}
      onClick={() => setze({ allow: mit(o.allow, w, weiter === 'an'), deny: mit(o.deny, w, weiter === 'aus') })}>
      {{ an: '✓', aus: '✕', erbt: '·' }[s]}
    </button>
  );
}

function KanalRechte({ k, rollen, rechte, tun }) {
  const kanalRechte = rechte.filter((r) => r.art === 'kanal' && (k.art === 'Voice' || !r.text.startsWith('Sprache')));
  const zeilen = [{ id: 'alle', name: 'Alle (ohne Rolle)' }, ...rollen];
  return (
    <div style={{ overflowX: 'auto', marginTop: 10 }}>
      <p className="td-muted" style={{ ...klein, margin: '0 0 6px' }}>
        Je Kanal: ✓ erlaubt, ✕ verboten, · wie in der Halle (Reiter „Rollen & Rechte“). Klick schaltet weiter.
      </p>
      <table className="table" style={{ fontSize: 12 }}>
        <thead><tr><th>Rolle</th>{kanalRechte.map((r) => <th key={r.name} style={{ writingMode: 'vertical-rl', fontWeight: 400 }}>{r.text}</th>)}</tr></thead>
        <tbody>
          {zeilen.map((z) => {
            const o = z.id === 'alle' ? (k.standard || { allow: 0, deny: 0 }) : (k.rollen[z.id] || { allow: 0, deny: 0 });
            return (
              <tr key={z.id}>
                <td style={{ whiteSpace: 'nowrap', color: z.farbe || undefined }}>{z.name}</td>
                {kanalRechte.map((r) => (
                  <td key={r.name}><Zelle o={o} w={r.wert} setze={(neu) => tun(() => api.schankraumHalleKanalRechte(k.id, z.id, neu), `Rechte „${k.name}“ / ${z.name} gespeichert`)} /></td>
                ))}
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

function Kanal({ k, kategorien, katId, rollen, rechte, tun, offen, setOffen, schieben }) {
  const [e, setE] = useState({ name: k.name, beschreibung: k.beschreibung, langsam: k.langsam, erwachsen: k.erwachsen });
  useEffect(() => setE({ name: k.name, beschreibung: k.beschreibung, langsam: k.langsam, erwachsen: k.erwachsen }), [k]);
  const geaendert = e.name !== k.name || e.beschreibung !== k.beschreibung || Number(e.langsam) !== k.langsam || e.erwachsen !== k.erwachsen;
  return (
    <div id={`kanal-${k.id}`} style={{ borderTop: '1px solid var(--border)', padding: '8px 0' }}>
      <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
        <button className="btn btn-ghost btn-xs" onClick={() => schieben(-1)} title="nach oben">▲</button>
        <button className="btn btn-ghost btn-xs" onClick={() => schieben(1)} title="nach unten">▼</button>
        <span style={{ width: 18 }}>{k.art === 'Voice' ? '🔊' : '#'}</span>
        <b style={{ minWidth: 140 }}>{k.name}</b>
        <span className="td-muted" style={{ ...klein, flex: 1 }}>{k.beschreibung}</span>
        <button className="btn btn-secondary btn-xs" onClick={() => setOffen(offen ? '' : k.id)}>{offen ? 'Schließen' : 'Bearbeiten'}</button>
      </div>
      {offen && (
        <div style={{ padding: '10px 0 0 60px' }}>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
            <input className="input" value={e.name} maxLength={32} onChange={(x) => setE({ ...e, name: x.target.value })} style={{ width: 180 }} />
            <input className="input" value={e.beschreibung} maxLength={1024} placeholder="Beschreibung" onChange={(x) => setE({ ...e, beschreibung: x.target.value })} style={{ flex: 1, minWidth: 220 }} />
            <label style={klein}>Langsamer Modus{' '}
              <select className="input" value={e.langsam} onChange={(x) => setE({ ...e, langsam: Number(x.target.value) })}>
                {LANGSAM.map(([w, t]) => <option key={w} value={w}>{t}</option>)}
              </select>
            </label>
            <label style={klein}><input type="checkbox" checked={e.erwachsen} onChange={(x) => setE({ ...e, erwachsen: x.target.checked })} /> ab 18</label>
            <button className="btn btn-primary btn-sm" disabled={!geaendert}
              onClick={() => tun(() => api.schankraumHalleKanal(k.id, e), `„${e.name}“ gespeichert`)}>Speichern</button>
          </div>
          <div style={{ display: 'flex', gap: 8, marginTop: 8, alignItems: 'center', flexWrap: 'wrap' }}>
            <label style={klein}>Kategorie{' '}
              <select className="input" value={katId} onChange={(x) => schieben(0, x.target.value)}>
                <option value="">(ohne)</option>
                {kategorien.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
              </select>
            </label>
            <span style={{ flex: 1 }} />
            <button className="btn btn-danger btn-sm" onClick={() => {
              if (window.confirm(`Kanal „${k.name}“ mit allen Nachrichten löschen? Das lässt sich nicht rückgängig machen.`)) {
                tun(() => api.schankraumHalleKanalLoeschen(k.id), `„${k.name}“ gelöscht`);
              }
            }}>Kanal löschen</button>
          </div>
          <KanalRechte k={k} rollen={rollen} rechte={rechte} tun={tun} />
        </div>
      )}
    </div>
  );
}

function Kanaele({ d, tun, offen, setOffen }) {
  const kats = d.halle.kategorien;
  const zugeordnet = new Set(kats.flatMap((c) => c.channels));
  const ohne = d.kanaele.filter((k) => !zugeordnet.has(k.id)).map((k) => k.id);
  const nachId = Object.fromEntries(d.kanaele.map((k) => [k.id, k]));
  const [neu, setNeu] = useState({ name: '', art: 'Text', kategorie: kats[0]?.id || '' });
  const [neuKat, setNeuKat] = useState('');

  const speichern = (liste, text) => tun(() => api.schankraumHalleKategorien({ kategorien: liste }), text);
  // Kanal in seiner Kategorie verschieben (richtung ±1) oder in eine andere Kategorie (ziel)
  const schieben = (kid, richtung, ziel) => {
    const liste = kats.map((c) => ({ ...c, channels: [...c.channels] }));
    const von = liste.find((c) => c.channels.includes(kid));
    if (ziel !== undefined) {
      if (von) von.channels = von.channels.filter((x) => x !== kid);
      const nach = liste.find((c) => c.id === ziel);
      if (nach) nach.channels.push(kid);
      return speichern(liste, 'Kanal verschoben');
    }
    if (!von) return;
    const i = von.channels.indexOf(kid);
    const j = i + richtung;
    if (j < 0 || j >= von.channels.length) return;
    [von.channels[i], von.channels[j]] = [von.channels[j], von.channels[i]];
    return speichern(liste, 'Reihenfolge gespeichert');
  };
  const katSchieben = (i, r) => {
    const liste = kats.map((c) => ({ ...c }));
    const j = i + r;
    if (j < 0 || j >= liste.length) return;
    [liste[i], liste[j]] = [liste[j], liste[i]];
    speichern(liste, 'Reihenfolge der Kategorien gespeichert');
  };

  const gruppe = (kat, ids, i) => (
    <div key={kat?.id || 'ohne'} style={box}>
      <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
        {kat && <><button className="btn btn-ghost btn-xs" onClick={() => katSchieben(i, -1)}>▲</button>
          <button className="btn btn-ghost btn-xs" onClick={() => katSchieben(i, 1)}>▼</button></>}
        <h3 style={{ ...titel, margin: 0, flex: 1 }}>{kat ? kat.title : 'Ohne Kategorie'}</h3>
        {kat && <button className="btn btn-ghost btn-xs" onClick={() => {
          const t = window.prompt('Neuer Name der Kategorie', kat.title);
          if (t && t.trim()) speichern(kats.map((c) => (c.id === kat.id ? { ...c, title: t.trim() } : c)), 'Kategorie umbenannt');
        }}>Umbenennen</button>}
        {kat && ids.length === 0 && <button className="btn btn-ghost btn-xs" onClick={() => speichern(kats.filter((c) => c.id !== kat.id), 'Kategorie gelöscht')}>Löschen</button>}
      </div>
      {ids.length === 0 && <div className="td-muted" style={klein}>Keine Kanäle.</div>}
      {ids.map((kid) => nachId[kid] && (
        <Kanal key={kid} k={nachId[kid]} kategorien={kats} katId={kat?.id || ''} rollen={d.halle.rollen} rechte={d.rechte} tun={tun}
          offen={offen === kid} setOffen={setOffen} schieben={(r, ziel) => schieben(kid, r, ziel)} />
      ))}
    </div>
  );

  return (
    <>
      <div style={box}>
        <h3 style={titel}>Neuer Kanal</h3>
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
          <input className="input" placeholder="Name" maxLength={32} value={neu.name} onChange={(x) => setNeu({ ...neu, name: x.target.value })} />
          <select className="input" value={neu.art} onChange={(x) => setNeu({ ...neu, art: x.target.value })}>
            <option value="Text">Text</option><option value="Voice">Sprache</option>
          </select>
          <select className="input" value={neu.kategorie} onChange={(x) => setNeu({ ...neu, kategorie: x.target.value })}>
            <option value="">(ohne Kategorie)</option>
            {kats.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
          </select>
          <button className="btn btn-primary btn-sm" disabled={!neu.name.trim()}
            onClick={() => tun(() => api.schankraumHalleKanalNeu(neu), `Kanal „${neu.name}“ angelegt`).then(() => setNeu({ ...neu, name: '' }))}>Anlegen</button>
          <span style={{ width: 24 }} />
          <input className="input" placeholder="Neue Kategorie" maxLength={32} value={neuKat} onChange={(x) => setNeuKat(x.target.value)} />
          <button className="btn btn-secondary btn-sm" disabled={!neuKat.trim()}
            onClick={() => speichern([...kats, { id: '', title: neuKat.trim(), channels: [] }], `Kategorie „${neuKat}“ angelegt`).then(() => setNeuKat(''))}>Anlegen</button>
        </div>
      </div>
      {kats.map((c, i) => gruppe(c, c.channels, i))}
      {ohne.length > 0 && gruppe(null, ohne, -1)}
    </>
  );
}

function Rollen({ d, tun }) {
  const [neu, setNeu] = useState('');
  const [offen, setOffen] = useState('');
  const rollen = d.halle.rollen;
  const gruppen = [['halle', 'Halle'], ['kanal', 'Kanäle (Vorgabe für alle Kanäle)']];
  const rang = (i, r) => {
    const ids = rollen.map((x) => x.id);
    const j = i + r;
    if (j < 0 || j >= ids.length) return;
    [ids[i], ids[j]] = [ids[j], ids[i]];
    tun(() => api.schankraumHalleRang({ ids }), 'Reihenfolge der Rollen gespeichert');
  };
  const rechteListe = (wert, setze) => gruppen.map(([art, t]) => (
    <div key={art} style={{ marginTop: 8 }}>
      <div className="td-muted" style={klein}>{t}</div>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '4px 14px' }}>
        {d.rechte.filter((r) => r.art === art).map((r) => (
          <label key={r.name} style={{ ...klein, display: 'flex', gap: 4, alignItems: 'center', minWidth: 190 }}>
            <input type="checkbox" checked={hat(wert, r.wert)} onChange={(x) => setze(mit(wert, r.wert, x.target.checked))} /> {r.text}
          </label>
        ))}
      </div>
    </div>
  ));
  return (
    <>
      <div style={box}>
        <h3 style={titel}>Alle Mitglieder (ohne Rolle)</h3>
        <p className="td-muted" style={{ ...klein, marginTop: 0 }}>Was jedes Mitglied der Halle darf. Rollen geben zusätzliche Rechte, Kanäle können sie einschränken.</p>
        {rechteListe(d.halle.standard, (n) => tun(() => api.schankraumHalleStandard({ rechte: n }), 'Rechte für alle gespeichert'))}
      </div>
      <div style={box}>
        <h3 style={titel}>Rollen</h3>
        <p className="td-muted" style={{ ...klein, marginTop: 0 }}>
          Oben steht der höchste Rang. Verwaltung, Spielleitung, Allianz, Horde und die Gildenrollen vergibt der Abgleich
          selbst – ihre Namen bleiben, Farbe und Rechte lassen sich ändern.
        </p>
        <div style={{ display: 'flex', gap: 8, marginBottom: 10 }}>
          <input className="input" placeholder="Neue Rolle" maxLength={32} value={neu} onChange={(x) => setNeu(x.target.value)} />
          <button className="btn btn-primary btn-sm" disabled={!neu.trim()} onClick={() => tun(() => api.schankraumHalleRolleNeu({ name: neu }), `Rolle „${neu}“ angelegt`).then(() => setNeu(''))}>Anlegen</button>
        </div>
        {rollen.map((r, i) => (
          <div key={r.id} style={{ borderTop: '1px solid var(--border)', padding: '8px 0' }}>
            <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
              <button className="btn btn-ghost btn-xs" onClick={() => rang(i, -1)}>▲</button>
              <button className="btn btn-ghost btn-xs" onClick={() => rang(i, 1)}>▼</button>
              <span style={{ width: 14, height: 14, borderRadius: 7, background: r.farbe || 'var(--text-muted)', display: 'inline-block' }} />
              <b style={{ flex: 1, color: r.farbe || undefined }}>{r.name}</b>
              {(r.fest || r.gilde) && <span className="td-muted" style={klein}>vom Abgleich</span>}
              <button className="btn btn-secondary btn-xs" onClick={() => setOffen(offen === r.id ? '' : r.id)}>{offen === r.id ? 'Schließen' : 'Bearbeiten'}</button>
            </div>
            {offen === r.id && <RolleBearbeiten r={r} tun={tun} rechteListe={rechteListe} />}
          </div>
        ))}
      </div>
    </>
  );
}

function RolleBearbeiten({ r, tun, rechteListe }) {
  const [e, setE] = useState({ name: r.name, farbe: r.farbe, hervorheben: r.hervorheben });
  const geaendert = e.name !== r.name || e.farbe !== r.farbe || e.hervorheben !== r.hervorheben;
  return (
    <div style={{ padding: '10px 0 0 60px' }}>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
        <input className="input" value={e.name} maxLength={32} disabled={r.fest || r.gilde} onChange={(x) => setE({ ...e, name: x.target.value })} />
        <input type="color" value={/^#[0-9a-f]{6}$/i.test(e.farbe) ? e.farbe : '#c8a24a'} onChange={(x) => setE({ ...e, farbe: x.target.value })} />
        <input className="input" style={{ width: 110 }} placeholder="Farbe" value={e.farbe} onChange={(x) => setE({ ...e, farbe: x.target.value })} />
        <label style={klein}><input type="checkbox" checked={e.hervorheben} onChange={(x) => setE({ ...e, hervorheben: x.target.checked })} /> in der Mitgliederliste getrennt zeigen</label>
        <button className="btn btn-primary btn-sm" disabled={!geaendert} onClick={() => tun(() => api.schankraumHalleRolle(r.id, e), `Rolle „${e.name}“ gespeichert`)}>Speichern</button>
        <span style={{ flex: 1 }} />
        {!r.fest && !r.gilde && <button className="btn btn-danger btn-sm" onClick={() => {
          if (window.confirm(`Rolle „${r.name}“ löschen?`)) tun(() => api.schankraumHalleRolleLoeschen(r.id), `Rolle „${r.name}“ gelöscht`);
        }}>Löschen</button>}
      </div>
      {rechteListe(r.rechte.allow, (n) => tun(() => api.schankraumHalleRolleRechte(r.id, { allow: n, deny: r.rechte.deny }), `Rechte „${r.name}“ gespeichert`))}
    </div>
  );
}

function Gebannt({ d, tun }) {
  return (
    <div style={box}>
      <h3 style={titel}>Gebannte Nutzer ({d.bann.length})</h3>
      <p className="td-muted" style={{ ...klein, marginTop: 0 }}>
        Bann im Chat (Kontextmenü eines Mitglieds). Gesperrte Website-Konten meldet der Abgleich ohnehin ab – das hier hebt nur den Chat-Bann auf.
      </p>
      {d.bann.length === 0 ? <div className="td-muted">Niemand gebannt.</div> : (
        <table className="table">
          <thead><tr><th>Nutzer</th><th>Grund</th><th /></tr></thead>
          <tbody>
            {d.bann.map((b) => (
              <tr key={b.nutzer}>
                <td>{b.name}</td><td>{b.grund || '–'}</td>
                <td><button className="btn btn-ghost btn-xs" onClick={() => {
                  if (window.confirm(`Bann von ${b.name} aufheben?`)) tun(() => api.schankraumHalleBannAufheben(b.nutzer), `Bann von ${b.name} aufgehoben`);
                }}>Aufheben</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  );
}

function Bots({ d }) {
  const bots = d.bots || [];
  return (
    <div style={box}>
      <h3 style={titel}>Chat-Bots ({bots.length})</h3>
      <p className="td-muted" style={{ ...klein, marginTop: 0 }}>
        Bot-Konten des Systemnutzers „Silberwacht“: Deckard Cain, Hüter, Brücke. Angelegt werden sie von den jeweiligen Diensten
        (Cain, Hüter-KI, Brücke) – im Chat selbst gibt es „Meine Bots“ nicht mehr (SW-825).
      </p>
      {bots.length === 0 ? <div className="td-muted">Keine Bots.</div> : (
        <table className="table">
          <thead><tr><th>Name</th><th>Kennung</th><th>ID</th><th>Status</th></tr></thead>
          <tbody>
            {bots.map((b) => (
              <tr key={b.id}>
                <td>{b.name}</td><td>{b.kennung || '–'}</td><td className="td-muted" style={klein}>{b.id}</td>
                <td>{b.online ? 'online' : 'aus'}{b.oeffentlich ? ' · öffentlich' : ''}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  );
}

export default function SchankraumHallePage() {
  const ziel = (window.location.hash.match(/kanal=([0-9A-Z]{26})/) || [])[1] || '';
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [meldung, setMeldung] = useState('');
  const [reiter, setReiter] = useState('kanaele');
  const [offen, setOffen] = useState(ziel);

  const load = useCallback(() => api.getSchankraumHalle().then((x) => { setD(x); setFehler(''); }).catch((e) => setFehler(e.message)), []);
  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    if (d && ziel) setTimeout(() => document.getElementById(`kanal-${ziel}`)?.scrollIntoView({ block: 'center' }), 50);
  }, [d, ziel]);
  const tun = (fn, text) => fn()
    .then(() => { setMeldung(text); setFehler(''); return load(); })
    .catch((e) => { setFehler(e.message); setMeldung(''); });

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Schankraum-Halle</h2>
          <p className="page-sub">Kanäle, Rollen, Rechte und Bannliste des Chats. Im Chat selbst gibt es diese Einstellungen nicht mehr.</p>
        </div>
        <div style={{ display: 'flex', gap: 8 }}>
          <button className="btn btn-secondary" onClick={load}>Aktualisieren</button>
          <a className="btn btn-primary" href={`${window.location.origin}/schankraum/`} target="_blank" rel="noreferrer">Schankraum öffnen ↗</a>
        </div>
      </div>
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {meldung && <div className="alert alert-success">{meldung}</div>}
      {!d ? (!fehler && <div className="loading-text">Lade…</div>) : (
        <>
          <div className="td-muted" style={{ ...klein, marginBottom: 10 }}>
            Halle „{d.halle.name}“ · {d.kanaele.length} Kanäle · {d.halle.rollen.length} Rollen. Achtung: „Vorlage anwenden“ (Seite
            Schankraum) setzt Kanäle, Rollen und Rechte der Vorlage wieder auf deren Stand.
          </div>
          <Reiter wert={reiter} setWert={setReiter} liste={[['kanaele', 'Kanäle'], ['rollen', 'Rollen & Rechte'], ['bann', `Gebannte (${d.bann.length})`], ['bots', `Bots (${(d.bots || []).length})`]]} />
          {reiter === 'kanaele' && <Kanaele d={d} tun={tun} offen={offen} setOffen={setOffen} />}
          {reiter === 'rollen' && <Rollen d={d} tun={tun} />}
          {reiter === 'bann' && <Gebannt d={d} tun={tun} />}
          {reiter === 'bots' && <Bots d={d} />}
        </>
      )}
    </div>
  );
}
