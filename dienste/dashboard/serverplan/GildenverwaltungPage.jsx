// Seite "Gilden" (SW-807, früher wp-admin → Website-Pflege → Gilden): alle Gilden des Realms mit Mitgliedern, Rängen,
// Gildenlager, Schatzmeister und Aufträgen. Daten und Befehle über WordPress (dienste/cms/features/gildenverwaltung.php,
// REST sw/v1/vw/gildenverwaltung/…, durchgereicht von routes/wpseite.js). Geändert wird nie direkt in der Datenbank:
// jeder Befehl geht an den Spielserver (Tabelle sw_gilde_befehl), der ihn im Spiel ausführt. Hier handelt die Spielleitung.
// Adresse der Detailansicht: /verwaltung/gildenverwaltung?gilde=<id>&tab=<reiter>
import React, { useState, useEffect, useCallback, useRef } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

const SEITE = 'gildenverwaltung';
const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 12px', fontSize: 15, color: 'var(--gold)' };
const zeile = { display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' };
const klein = { fontSize: 12, color: 'var(--text-muted, #8a8a8a)' };
const link = { color: 'var(--gold)', cursor: 'pointer', background: 'none', border: 0, padding: 0, font: 'inherit', textAlign: 'left' };

const REITER = [
  ['uebersicht', 'Übersicht'], ['mitglieder', 'Mitglieder'], ['raenge', 'Ränge & Rechte'],
  ['lager', 'Gildenlager'], ['schatzmeister', 'Schatzmeister'], ['verlauf', 'Verlauf'],
];
const KLASSE = {
  1: ['Krieger', '#c79c6e'], 2: ['Paladin', '#f58cba'], 3: ['Jäger', '#abd473'], 4: ['Schurke', '#fff569'], 5: ['Priester', '#ffffff'],
  6: ['Todesritter', '#c41f3b'], 7: ['Schamane', '#0070de'], 8: ['Magier', '#69ccf0'], 9: ['Hexenmeister', '#9482c9'], 11: ['Druide', '#ff7d0a'],
};
const QUALITAET = ['#9d9d9d', '#ffffff', '#1eff00', '#0070dd', '#a335ee', '#ff8000', '#e6cc80', '#e6cc80'];

const datum = (t, mitJahr) => (t ? new Date(Number(t) * 1000).toLocaleString('de-DE', {
  day: '2-digit', month: '2-digit', ...(mitJahr ? { year: 'numeric' } : {}), hour: '2-digit', minute: '2-digit',
}) : '–');
const tag = (t) => (t ? new Date(Number(t) * 1000).toLocaleDateString('de-DE') : '–');
const geld = (k) => {
  const n = Number(k || 0);
  const neg = n < 0;
  const a = Math.abs(n);
  const g = Math.floor(a / 10000); const s = Math.floor((a % 10000) / 100); const c = a % 100;
  return `${neg ? '−' : ''}${g ? `${g.toLocaleString('de-DE')} g ` : ''}${g || s ? `${s} s ` : ''}${c} k`;
};
const Name = ({ klasse, name }) => <span style={{ color: (KLASSE[klasse] || [])[1] || 'inherit', fontWeight: 600 }}>{name || '–'}</span>;

function Wappen({ w, g = 26 }) {
  const bg = ['#ffff00', '#ffb300', '#ff6200', '#ff2500', '#ff0000', '#ff0062', '#ff00b3', '#f700ff', '#b300ff', '#6a00ff', '#0000ff', '#006aff', '#00b3ff', '#00ffff', '#00ffb3', '#00ff6a', '#00ff00'];
  const c17 = ['#ffbd00', '#ff7f00', '#ff3d00', '#ff0000', '#ff0062', '#d900ff', '#7f00ff', '#003dff', '#007fff', '#00d9ff', '#00ff7f', '#00ff00', '#7fff00', '#ffffff', '#7f7f7f', '#000000', '#4d2600'];
  const tip = `Wappen: Symbol ${w.symbol}, Rand ${w.rand}, Hintergrund ${w.hintergrund}`;
  return (
    <svg width={g} height={Math.round(g * 1.15)} viewBox="0 0 40 46" role="img" aria-label={tip}>
      <title>{tip}</title>
      <path d="M3 3h34v20c0 11-8 18-17 21C11 41 3 34 3 23z" fill={bg[w.hintergrund % bg.length] || '#555'} stroke={c17[w.randfarbe] || '#999'} strokeWidth="3" />
      <text x="20" y="27" textAnchor="middle" fontSize="13" fontWeight="700" fill={c17[w.farbe] || '#fff'} stroke="#000" strokeWidth=".6">{w.symbol}</text>
    </svg>
  );
}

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

// ------------------------------------------------------------------ Reiter
function Uebersicht({ g, rechte, senden, busy }) {
  const [motd, setMotd] = useState(g.motd);
  const [info, setInfo] = useState(g.info);
  const [wp, setWp] = useState({ st: g.wappen.symbol, cl: g.wappen.farbe, br: g.wappen.rand, bc: g.wappen.randfarbe, bg: g.wappen.hintergrund });
  const [neuerName, setNeuerName] = useState('');
  const [gold, setGold] = useState('');
  const [bestaetigung, setBestaetigung] = useState('');
  useEffect(() => { setMotd(g.motd); setInfo(g.info); }, [g.motd, g.info]);
  const zahl = (k, label, max) => (
    <label style={{ ...zeile, gap: 4 }}>{label}
      <input type="number" min="0" max={max} style={{ width: 70 }} value={wp[k]} onChange={(e) => setWp({ ...wp, [k]: e.target.value })} />
    </label>
  );
  return (
    <>
      <div style={box}>
        <h3 style={h3}>Nachricht des Tages</h3>
        <div style={zeile}>
          <input type="text" maxLength={127} style={{ flex: 1, minWidth: 260 }} value={motd} onChange={(e) => setMotd(e.target.value)} />
          <button className="btn btn-primary btn-sm" disabled={busy} onClick={() => senden({ art: 'motd', text: motd }, 'Nachricht des Tages gesetzt')}>Speichern</button>
        </div>
        <h3 style={{ ...h3, marginTop: 18 }}>Gildeninformation</h3>
        <textarea rows={5} maxLength={500} style={{ width: '100%' }} value={info} onChange={(e) => setInfo(e.target.value)} />
        <div style={{ marginTop: 8 }}>
          <button className="btn btn-primary btn-sm" disabled={busy} onClick={() => senden({ art: 'info', text: info }, 'Gildeninformation gesetzt')}>Speichern</button>
        </div>
      </div>
      <div style={box}>
        <h3 style={h3}>Wappen</h3>
        <p style={klein}>Symbol 0–193 (dazu die eigenen Wappen 1, 48, 98, 109 der Handelsgilden), Farben 0–16, Rand 0–5, Hintergrund 0–50. Die Spielleitung zahlt nichts.</p>
        <div style={zeile}>
          <Wappen w={g.wappen} g={44} />
          {zahl('st', 'Symbol', 255)}{zahl('cl', 'Farbe', 16)}{zahl('br', 'Rand', 7)}{zahl('bc', 'Randfarbe', 16)}{zahl('bg', 'Hintergrund', 50)}
          <button className="btn btn-primary btn-sm" disabled={busy} onClick={() => senden({ art: 'wappen', ...wp }, 'Wappen gesetzt')}>Wappen speichern</button>
        </div>
      </div>
      <div style={box}>
        <h3 style={h3}>Spielleitung</h3>
        <div style={{ ...zeile, marginBottom: 12 }}>
          <input type="text" maxLength={24} placeholder="Neuer Name" value={neuerName} onChange={(e) => setNeuerName(e.target.value)} />
          <button className="btn btn-ghost btn-sm" disabled={busy || !neuerName.trim()}
            onClick={() => window.confirm(`Gilde „${g.name}“ in „${neuerName.trim()}“ umbenennen?`) && senden({ art: 'umbenennen', text: neuerName.trim() }, 'Gilde umbenannt', () => setNeuerName(''))}>Umbenennen</button>
        </div>
        <div style={{ ...zeile, marginBottom: 12 }}>
          <input type="text" style={{ width: 120 }} placeholder="± Gold" value={gold} onChange={(e) => setGold(e.target.value)} />
          <button className="btn btn-ghost btn-sm" disabled={busy || !gold.trim()}
            onClick={() => window.confirm(`Gold der Gildenbank wirklich um ${gold.trim()} g ändern? (jetzt ${geld(g.gold)})`) && senden({ art: 'gold', gold }, 'Gildenbank geändert', () => setGold(''))}>Gildenbank ändern</button>
        </div>
        {!g.handelsgilde ? (
          <div style={zeile}>
            <input type="text" style={{ width: 240 }} placeholder="Gildenname zur Bestätigung" value={bestaetigung} onChange={(e) => setBestaetigung(e.target.value)} />
            <button className="btn btn-ghost btn-sm" style={{ color: 'var(--red, #e5534b)' }} disabled={busy || bestaetigung !== g.name}
              onClick={() => window.confirm(`Die Gilde „${g.name}“ wird aufgelöst, das Gildenlager geht verloren. Wirklich?`) && senden({ art: 'aufloesen', text: bestaetigung }, 'Gilde wird aufgelöst')}>Gilde auflösen</button>
          </div>
        ) : <p style={klein}>Handelsgilden der Wölfe lassen sich nicht auflösen.</p>}
      </div>
      <div style={box}>
        <h3 style={h3}>Rechte der Spielleitung</h3>
        <p style={klein}>Die Spielleitung darf alles: {rechte.map((r) => r.name).join(', ')}.</p>
      </div>
    </>
  );
}

function MitgliedZeile({ m, g, senden, busy }) {
  const [notiz, setNotiz] = useState(m.notiz);
  const [offnotiz, setOffnotiz] = useState(m.offiziersnotiz);
  useEffect(() => { setNotiz(m.notiz); setOffnotiz(m.offiziersnotiz); }, [m.notiz, m.offiziersnotiz]);
  const meister = m.guid === g.meisterGuid;
  const istSchatz = g.schatzmeister && g.schatzmeister.guid === m.guid;
  const rangName = (id) => (g.raenge.find((r) => r.id === id) || {}).name || id;
  return (
    <tr>
      <td>
        <Name klasse={m.klasse} name={m.name} />{' '}
        <span className={`badge ${m.bot ? 'badge-dim' : 'badge-green'}`}>{m.bot ? 'Bot' : 'Spieler'}</span>
        {meister && <> <span className="badge badge-warn">Meister</span></>}
        {istSchatz && <> <span className="badge badge-warn">Schatzmeister</span></>}
      </td>
      <td>{m.stufe}</td>
      <td>
        {meister ? rangName(m.rang) : (
          <select disabled={busy} value={m.rang} onChange={(e) => senden({ art: 'rang', ziel: m.guid, wert: Number(e.target.value) }, `${m.name}: Rang geändert`)}>
            {g.raenge.filter((r) => r.id !== 0).map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
          </select>
        )}
      </td>
      <td>
        <input type="text" maxLength={31} style={{ width: 130 }} value={notiz} onChange={(e) => setNotiz(e.target.value)} />{' '}
        <button className="btn btn-ghost btn-xs" disabled={busy || notiz === m.notiz} onClick={() => senden({ art: 'notiz', ziel: m.guid, wert: 0, text: notiz }, 'Notiz gespeichert')}>✓</button>
      </td>
      <td>
        <input type="text" maxLength={31} style={{ width: 130 }} value={offnotiz} onChange={(e) => setOffnotiz(e.target.value)} />{' '}
        <button className="btn btn-ghost btn-xs" disabled={busy || offnotiz === m.offiziersnotiz} onClick={() => senden({ art: 'notiz', ziel: m.guid, wert: 1, text: offnotiz }, 'Offiziersnotiz gespeichert')}>✓</button>
      </td>
      <td>{m.online ? <><span className="badge badge-green">online</span> {m.gebiet}</> : <span style={klein}>{m.abgemeldet ? datum(m.abgemeldet) : '–'}</span>}</td>
      <td style={{ whiteSpace: 'nowrap' }}>
        {!meister && (
          <button className="btn btn-ghost btn-xs" disabled={busy}
            onClick={() => window.confirm(`${m.name} wirklich aus der Gilde entfernen?`) && senden({ art: 'entfernen', ziel: m.guid }, `${m.name} entfernt`)}>Entfernen</button>
        )}
        {!istSchatz && (
          <button className="btn btn-ghost btn-xs" disabled={busy}
            onClick={() => window.confirm(`${m.name} zum Schatzmeister ernennen? ${m.bot ? 'Er geht dann selbst zum Auktionator und Händler.' : 'Er sieht die Aufträge der Gilde und erledigt sie selbst.'}`)
              && senden({ art: 'schatzmeister', ziel: m.guid, lagerrecht: m.bot ? 0 : 1 }, `${m.name} ist Schatzmeister`)}>Zum Schatzmeister</button>
        )}
        {!meister && (
          <button className="btn btn-ghost btn-xs" disabled={busy}
            onClick={() => window.confirm(`Das Amt des Gildenmeisters an ${m.name} übergeben?${m.bot ? ' Achtung: das ist ein Bot.' : ''}`)
              && senden({ art: 'anfuehrer', ziel: m.guid }, `${m.name} ist Gildenmeister`)}>Meister übergeben</button>
        )}
      </td>
    </tr>
  );
}

function Mitglieder({ g, senden, busy }) {
  const [name, setName] = useState('');
  return (
    <>
      <div style={box}>
        <h3 style={h3}>Einladen</h3>
        <p style={klein}>Bots (Random-Bots ohne Gilde) und eigene Charaktere nimmt der Server direkt auf. Echte Spieler lädt man im Spiel ein (/ginvite Name) – sie sollen selbst zustimmen.</p>
        <form style={zeile} onSubmit={(e) => { e.preventDefault(); if (name.trim()) senden({ art: 'einladen', text: name.trim() }, 'Einladung abgeschickt', () => setName('')); }}>
          <input type="text" placeholder="Charaktername" value={name} onChange={(e) => setName(e.target.value)} />
          <button className="btn btn-primary btn-sm" disabled={busy || !name.trim()}>Einladen</button>
        </form>
      </div>
      <div style={box}>
        <h3 style={h3}>Mitglieder ({g.mitglieder.length})</h3>
        <Tabelle kopf={['Name', 'Stufe', 'Rang', 'Notiz', 'Offiziersnotiz', 'Status', '']} leer="Keine Mitglieder.">
          {g.mitglieder.map((m) => <MitgliedZeile key={m.guid} m={m} g={g} senden={senden} busy={busy} />)}
        </Tabelle>
      </div>
    </>
  );
}

function RangBox({ r, g, rechte, senden, busy }) {
  const [name, setName] = useState(r.name);
  const [bits, setBits] = useState(r.rechte);
  const [gold, setGold] = useState(r.unbegrenzt ? '' : String(r.goldTag / 10000).replace('.', ','));
  const [unbegrenzt, setUnbegrenzt] = useState(r.unbegrenzt);
  useEffect(() => { setName(r.name); setBits(r.rechte); setGold(r.unbegrenzt ? '' : String(r.goldTag / 10000).replace('.', ',')); setUnbegrenzt(r.unbegrenzt); }, [r]);
  const umschalten = (bit) => setBits(bits ^ bit);
  return (
    <div style={box}>
      <h3 style={h3}>{r.name} <span style={klein}>(Rang {r.id + 1})</span></h3>
      <div style={{ ...zeile, marginBottom: 10 }}>
        <input type="text" maxLength={15} value={name} onChange={(e) => setName(e.target.value)} />
        <button className="btn btn-ghost btn-sm" disabled={busy || !name.trim() || name === r.name} onClick={() => senden({ art: 'rangname', wert: r.id, text: name.trim() }, 'Rang umbenannt')}>Umbenennen</button>
      </div>
      {r.id === 0 ? <p style={klein}>Der Gildenmeister hat immer alle Rechte.</p> : (
        <>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(260px, 1fr))', gap: 4 }}>
            {rechte.map((x) => (
              <label key={x.bit} style={{ ...zeile, gap: 6 }}>
                <input type="checkbox" checked={(bits & x.bit) === x.bit} onChange={() => umschalten(x.bit)} /> {x.name}
              </label>
            ))}
          </div>
          <div style={{ ...zeile, marginTop: 10 }}>
            <label style={{ ...zeile, gap: 4 }}>Gold je Tag <input type="text" style={{ width: 80 }} disabled={unbegrenzt} value={gold} onChange={(e) => setGold(e.target.value)} /> g</label>
            <label style={{ ...zeile, gap: 4 }}><input type="checkbox" checked={unbegrenzt} onChange={(e) => setUnbegrenzt(e.target.checked)} /> unbegrenzt</label>
            <button className="btn btn-primary btn-sm" disabled={busy}
              onClick={() => senden({ art: 'rangrechte', wert: r.id, recht: rechte.filter((x) => (bits & x.bit) === x.bit).map((x) => x.bit), gold_tag: gold || '0', gold_unbegrenzt: unbegrenzt ? 1 : 0 }, `${r.name}: Rechte gespeichert`)}>Rechte speichern</button>
          </div>
          {r.faecher.map((f) => <FachRecht key={f.fach} r={r} f={f} g={g} senden={senden} busy={busy} />)}
        </>
      )}
    </div>
  );
}

function FachRecht({ r, f, g, senden, busy }) {
  const [recht, setRecht] = useState(f.recht);
  const [slots, setSlots] = useState(f.entnahmen);
  useEffect(() => { setRecht(f.recht); setSlots(f.entnahmen); }, [f]);
  const fach = g.faecher.find((x) => x.id === f.fach);
  const kasten = (bit, label) => (
    <label style={{ ...zeile, gap: 4 }}><input type="checkbox" checked={(recht & bit) === bit} onChange={() => setRecht(recht ^ bit)} /> {label}</label>
  );
  return (
    <div style={{ ...zeile, marginTop: 8 }}>
      <b style={{ minWidth: 110 }}>{fach ? fach.name : `Fach ${f.fach + 1}`}:</b>
      {kasten(1, 'ansehen')}{kasten(2, 'einlagern')}{kasten(4, 'Text')}
      <label style={{ ...zeile, gap: 4 }}>Entnahmen/Tag <input type="number" min="0" max="1000" style={{ width: 70 }} value={slots} onChange={(e) => setSlots(e.target.value)} /></label>
      <button className="btn btn-ghost btn-xs" disabled={busy}
        onClick={() => senden({ art: 'rangtab', wert: r.id, fach: f.fach, tabrecht: [1, 2, 4].filter((b) => (recht & b) === b), slots: Number(slots) || 0 }, 'Fachrechte gespeichert')}>Speichern</button>
    </div>
  );
}

function Raenge({ g, rechte, senden, busy }) {
  const [neu, setNeu] = useState('');
  return (
    <>
      <p style={klein}>Der Gildenmeister hat immer alle Rechte. Änderungen gelten sofort im Spiel.</p>
      {g.raenge.map((r) => <RangBox key={r.id} r={r} g={g} rechte={rechte} senden={senden} busy={busy} />)}
      <div style={box}>
        <div style={zeile}>
          {g.raenge.length < 10 && (
            <>
              <input type="text" maxLength={15} placeholder="Name des neuen Rangs" value={neu} onChange={(e) => setNeu(e.target.value)} />
              <button className="btn btn-primary btn-sm" disabled={busy || !neu.trim()} onClick={() => senden({ art: 'rang_neu', text: neu.trim() }, 'Rang angelegt', () => setNeu(''))}>Rang anlegen</button>
            </>
          )}
          {g.raenge.length > 5 && (
            <button className="btn btn-ghost btn-sm" disabled={busy}
              onClick={() => window.confirm('Den untersten Rang entfernen? Niemand darf ihn noch tragen.') && senden({ art: 'rang_weg' }, 'Rang entfernt')}>Untersten Rang entfernen</button>
          )}
        </div>
      </div>
    </>
  );
}

function FachKopf({ f, senden, busy }) {
  const [name, setName] = useState(f.name);
  useEffect(() => setName(f.name), [f.name]);
  return (
    <div style={{ ...zeile, marginBottom: 8 }}>
      <input type="text" maxLength={15} value={name} onChange={(e) => setName(e.target.value)} />
      <button className="btn btn-ghost btn-xs" disabled={busy || !name.trim() || name === f.name}
        onClick={() => senden({ art: 'fach_info', wert: f.id, text: name.trim(), icon: f.icon }, 'Lagerfach umbenannt')}>Umbenennen</button>
    </div>
  );
}

function Lager({ g, kosten, senden, busy }) {
  return (
    <>
      <p>Gildenbank: <b>{geld(g.gold)}</b></p>
      {!g.faecher.length && <p style={klein}>Die Gilde hat noch kein Lagerfach.</p>}
      {g.faecher.map((f) => (
        <div key={f.id} style={box}>
          <h3 style={h3}>{f.name}</h3>
          <FachKopf f={f} senden={senden} busy={busy} />
          {f.waren.length ? (
            <ul style={{ margin: 0, paddingLeft: 18, columns: '2 260px' }}>
              {f.waren.map((w) => (
                <li key={`${w.platz}-${w.entry}`}>
                  <span style={{ color: QUALITAET[w.qualitaet] || 'inherit' }}>{w.name}</span>{w.anzahl > 1 ? ` ×${w.anzahl}` : ''}
                </li>
              ))}
            </ul>
          ) : <p style={{ ...klein, margin: 0 }}>leer</p>}
        </div>
      ))}
      {g.faecher.length < 6 && (
        <button className="btn btn-primary btn-sm" disabled={busy} onClick={() => senden({ art: 'fach_neu' }, 'Lagerfach angelegt')}>
          Lagerfach {g.faecher.length + 1} anlegen (kostenlos für die Spielleitung, im Spiel {kosten[g.faecher.length]} g)
        </button>
      )}
    </>
  );
}

function Schatzmeister({ g, senden, auftrag, busy }) {
  const t = g.schatzmeister;
  const [ziel, setZiel] = useState('');
  const [lagerrecht, setLagerrecht] = useState(true);
  const [betraege, setBetraege] = useState({});
  const bots = g.mitglieder.filter((m) => m.bot);
  const spieler = g.mitglieder.filter((m) => !m.bot);
  const gewaehlt = g.mitglieder.find((m) => String(m.guid) === String(ziel));
  return (
    <>
      <p style={klein}>
        Den Schatzmeister ernennt der Gildenmeister bzw. die Spielleitung. Ein Bot geht für jeden Auftrag selbst zum Auktionator oder Händler und legt Erlöse und Ware
        ins Gildenlager. Ein Spieler sieht die Aufträge und erledigt sie selbst.
      </p>
      <div style={box}>
        {t ? (
          <>
            <h3 style={h3}><Name klasse={t.klasse} name={t.name} /> <span className={`badge ${t.bot ? 'badge-dim' : 'badge-green'}`}>{t.bot ? 'Bot – geht selbst' : 'Spieler – erledigt selbst'}</span></h3>
            <p>{t.online ? <>online, {t.gebiet}</> : 'gerade nicht im Spiel'} · Heimatstadt {t.heimat} · Schatzmeister seit {tag(t.seit)}</p>
            <button className="btn btn-ghost btn-sm" disabled={busy}
              onClick={() => window.confirm('Dem Schatzmeister das Amt entziehen? Offene Aufträge warten dann.') && senden({ art: 'schatzmeister', ziel: 0 }, 'Amt entzogen')}>Amt entziehen</button>
          </>
        ) : (
          <>
            <h3 style={h3}>Noch kein Schatzmeister</h3>
            <div style={zeile}>
              <select value={ziel} onChange={(e) => setZiel(e.target.value)}>
                <option value="">– Mitglied wählen –</option>
                {bots.length > 0 && <optgroup label="Bots (gehen selbst)">{bots.map((m) => <option key={m.guid} value={m.guid}>{m.name} (Stufe {m.stufe})</option>)}</optgroup>}
                {spieler.length > 0 && <optgroup label="Spieler (erledigen selbst)">{spieler.map((m) => <option key={m.guid} value={m.guid}>{m.name} (Stufe {m.stufe})</option>)}</optgroup>}
              </select>
              {g.faecher.length > 0 && gewaehlt && !gewaehlt.bot && (
                <label style={{ ...zeile, gap: 4 }}><input type="checkbox" checked={lagerrecht} onChange={(e) => setLagerrecht(e.target.checked)} /> seinem Rang Entnahmerecht für alle Lagerfächer geben</label>
              )}
              <button className="btn btn-primary btn-sm" disabled={busy || !ziel}
                onClick={() => senden({ art: 'schatzmeister', ziel: Number(ziel), lagerrecht: lagerrecht ? 1 : 0 }, 'Schatzmeister ernannt')}>Zum Schatzmeister ernennen</button>
            </div>
            {!bots.length && <p style={klein}>Ein Bot als Schatzmeister? Lade unter „Mitglieder“ einen Bot ein.</p>}
          </>
        )}
      </div>
      <div style={box}>
        <h3 style={h3}>Aufträge</h3>
        <Tabelle kopf={['Auftrag', 'Ware', 'Stand', 'Erlös / Kosten', 'von', '']} leer="Noch keine Aufträge.">
          {g.auftraege.map((o) => (
            <tr key={o.id}>
              <td>{o.artText}<br /><span style={klein}>{datum(o.zeit)}</span></td>
              <td>
                <span style={{ color: QUALITAET[o.quality] || 'inherit' }}>{o.name}</span> ×{o.menge}
                {o.hoechst && o.art === 'kauf_auftrag' ? <><br /><span style={klein}>höchstens {geld(o.hoechst)} je Stück</span></> : null}
              </td>
              <td>
                <b>{o.statusText}</b><br />
                {o.art === 'verkauf_ah'
                  ? `${o.done} eingestellt${o.verkauft ? `, ${o.verkauft} Auktionen verkauft` : ''}${o.imAH ? `, ${o.imAH} laufen` : ''}`
                  : `${o.done} / ${o.menge}`}
                {o.meldung ? <><br /><span style={klein}>{o.meldung}</span></> : null}
              </td>
              <td>{o.erloes ? `+${geld(o.erloes)}` : ''}{o.kosten ? ` −${geld(o.kosten)}` : ''}</td>
              <td>{o.von}</td>
              <td style={{ whiteSpace: 'nowrap' }}>
                {o.erledigt && (
                  <>
                    <input type="text" size={6} style={{ width: 80 }} placeholder={['verkauf_ah', 'verkauf_h'].includes(o.art) ? 'Erlös g' : 'Kosten g'}
                      value={betraege[o.id] || ''} onChange={(e) => setBetraege({ ...betraege, [o.id]: e.target.value })} />{' '}
                    <button className="btn btn-primary btn-xs" disabled={busy} onClick={() => auftrag('erledigt', { id: o.id, betrag: betraege[o.id] || '' }, 'Auftrag als erledigt gemeldet')}>Erledigt</button>{' '}
                  </>
                )}
                {o.storno && <button className="btn btn-ghost btn-xs" disabled={busy} onClick={() => auftrag('storno', { id: o.id }, 'Auftrag zurückgezogen')}>Zurückziehen</button>}
              </td>
            </tr>
          ))}
        </Tabelle>
      </div>
    </>
  );
}

function Verlauf({ g }) {
  return (
    <>
      <div style={box}>
        <h3 style={h3}>Befehle über die Verwaltung und Website</h3>
        <Tabelle kopf={['Wann', 'Wer', 'Befehl', 'Ergebnis']} leer="Noch nichts.">
          {g.befehle.map((b, i) => (
            <tr key={i}>
              <td>{datum(b.zeit)}</td><td>{b.wer}</td><td>{b.art}</td>
              <td>{b.status === 'neu' ? <em>wartet auf den Spielserver …</em> : <>{b.status === 'fehler' ? '✗ ' : '✓ '}{b.ergebnis}</>}</td>
            </tr>
          ))}
        </Tabelle>
      </div>
      <div style={box}>
        <h3 style={h3}>Gildenbank-Protokoll</h3>
        <Tabelle kopf={['Wann', 'Wer', 'Was']} leer="Noch keine Einträge.">
          {g.protokoll.map((e, i) => (
            <tr key={i}><td>{datum(e.zeit)}</td><td>{e.wer}</td><td>{e.was} {e.geld != null ? geld(e.geld) : e.ware}</td></tr>
          ))}
        </Tabelle>
      </div>
    </>
  );
}

// ------------------------------------------------------------------ Seite
function Detail({ id, reiter, setReiter, zurueck }) {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [busy, setBusy] = useState(false);
  const [stand, setStand] = useState(null);   // Befehl, auf dessen Ausführung im Spiel gewartet wird
  const laden = useCallback(async () => {
    try { setD(await api.wpSeite(SEITE, 'gilde', 'GET', undefined, { gilde: id })); setFehler(''); } catch (e) { setFehler(e.message); }
  }, [id]);
  useEffect(() => { laden(); }, [laden]);

  // Ausführung im Spiel abwarten (der Worldserver liest die Befehle alle paar Sekunden)
  const standRef = useRef(null);
  standRef.current = stand;
  useEffect(() => {
    if (!stand || stand.status !== 'neu') return undefined;
    let n = 0;
    const t = setInterval(async () => {
      n += 1;
      try {
        const j = await api.wpSeite(SEITE, 'befehl-stand', 'GET', undefined, { id: standRef.current.id });
        if (j.status !== 'neu') { setStand({ ...standRef.current, status: j.status, ergebnis: j.ergebnis }); toast(j.ergebnis || 'Im Spiel übernommen', j.status === 'fehler' ? 'error' : undefined); laden(); }
      } catch { /* weiter versuchen */ }
      if (n >= 15) { clearInterval(t); setStand({ ...standRef.current, status: 'unbekannt' }); }
    }, 2000);
    return () => clearInterval(t);
  }, [stand, laden]);

  const senden = async (daten, meldung, nachher) => {
    setBusy(true);
    try {
      const j = await api.wpSeite(SEITE, 'befehl', 'POST', { gilde: id, ...daten });
      toast(`${meldung} – wird im Spiel übernommen …`);
      setStand({ id: j.befehl, status: 'neu', ergebnis: '' });
      if (nachher) nachher();
      await laden();
    } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const auftrag = async (weg, daten, meldung) => {
    setBusy(true);
    try { const j = await api.wpSeite(SEITE, weg, 'POST', { gilde: id, ...daten }); toast(j.text || meldung); await laden(); } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };

  if (fehler && !d) return <div className="page"><button className="btn btn-secondary" onClick={zurueck}>← Alle Gilden</button><div className="alert alert-error" style={{ marginTop: 12 }}>{fehler}</div></div>;
  if (!d) return <div className="page"><p className="loading-text">Lädt …</p></div>;
  const g = d.gilde;
  return (
    <div className="page">
      <div className="page-header">
        <div style={zeile}>
          <Wappen w={g.wappen} g={44} />
          <div>
            <h2 className="page-title">&lt;{g.name}&gt; {g.handelsgilde && <span className="badge badge-dim">Handelsgilde der Wölfe</span>}</h2>
            <p className="page-sub">
              {g.mitglieder.length} Mitglieder · Gildenmeister <Name klasse={g.meisterKlasse} name={g.meister} /> · Gildenbank {geld(g.gold)} · {g.faecher.length} Lagerfächer
              {g.schatzmeister ? <> · Schatzmeister <Name klasse={g.schatzmeister.klasse} name={g.schatzmeister.name} /></> : null}
            </p>
          </div>
        </div>
        <div style={zeile}>
          <button className="btn btn-secondary" onClick={laden}>Aktualisieren</button>
          <button className="btn btn-secondary" onClick={zurueck}>← Alle Gilden</button>
        </div>
      </div>
      {!d.bereit && <div className="alert alert-warn">Ändern geht erst nach dem nächsten Neustart des Spielservers (Patch 0020). Ansehen geht schon.</div>}
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {stand && stand.status === 'neu' && <div className="alert alert-info">Wird im Spiel übernommen …</div>}
      {stand && stand.status === 'unbekannt' && <div className="alert alert-warn">Der Spielserver hat den Befehl noch nicht gemeldet – siehe Reiter „Verlauf“.</div>}
      <div style={{ ...zeile, marginBottom: 16 }}>
        {REITER.map(([k, t]) => <button key={k} className={`btn btn-sm ${reiter === k ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setReiter(k)}>{t}</button>)}
      </div>
      {reiter === 'mitglieder' ? <Mitglieder g={g} senden={senden} busy={busy} />
        : reiter === 'raenge' ? <Raenge g={g} rechte={d.rechte} senden={senden} busy={busy} />
          : reiter === 'lager' ? <Lager g={g} kosten={d.fachKosten} senden={senden} busy={busy} />
            : reiter === 'schatzmeister' ? <Schatzmeister g={g} senden={senden} auftrag={auftrag} busy={busy} />
              : reiter === 'verlauf' ? <Verlauf g={g} />
                : <Uebersicht g={g} rechte={d.rechte} senden={senden} busy={busy} />}
    </div>
  );
}

function Liste({ oeffnen }) {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const laden = useCallback(async () => {
    try { setD(await api.wpSeite(SEITE)); setFehler(''); } catch (e) { setFehler(e.message); }
  }, []);
  useEffect(() => { laden(); }, [laden]);
  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Gilden</h2>
          <p className="page-sub">Alle Gilden des Realms. Änderungen laufen als Befehl über den Spielserver – nie direkt in die Datenbank.</p>
        </div>
        <button className="btn btn-secondary" onClick={laden}>Aktualisieren</button>
      </div>
      {fehler && <div className="alert alert-error">{fehler}</div>}
      {!d && !fehler && <p className="loading-text">Lädt …</p>}
      {d && !d.bereit && <div className="alert alert-warn">Ändern geht erst nach dem nächsten Neustart des Spielservers (Patch 0020). Ansehen geht schon.</div>}
      {d && (
        <div style={box}>
          <Tabelle kopf={['', 'Gilde', 'Mitglieder', 'Spieler', 'Gildenmeister', 'Gildenbank', 'Lager', 'Schatzmeister']} leer="Keine Gilden.">
            {d.gilden.map((x) => (
              <tr key={x.id}>
                <td><Wappen w={x.wappen} g={26} /></td>
                <td>
                  <button style={link} onClick={() => oeffnen(x.id)}><b>&lt;{x.name}&gt;</b></button>
                  {x.handelsgilde && <> <span className="badge badge-dim">Handelsgilde</span></>}
                  <br /><span style={klein}>seit {tag(x.erstellt)}</span>
                </td>
                <td>{x.mitglieder}</td><td>{x.spieler || '–'}</td>
                <td>{x.meister ? <Name klasse={x.meisterKlasse} name={x.meister} /> : '–'}</td>
                <td>{geld(x.gold)}</td>
                <td>{x.faecher} Fächer · {x.stapel} Stapel</td>
                <td>{x.schatzmeister || '–'}{x.offeneAuftraege ? <> <span className="badge badge-warn">{x.offeneAuftraege} offen</span></> : null}</td>
              </tr>
            ))}
          </Tabelle>
        </div>
      )}
    </div>
  );
}

export default function GildenverwaltungPage() {
  const lesen = () => {
    const q = new URLSearchParams(window.location.search);
    const tab = q.get('tab');
    return { id: Number(q.get('gilde')) || 0, reiter: REITER.some(([k]) => k === tab) ? tab : 'uebersicht' };
  };
  const [ort, setOrt] = useState(lesen);
  const gehe = (id, reiter) => {
    const q = new URLSearchParams();
    if (id) { q.set('gilde', id); if (reiter && reiter !== 'uebersicht') q.set('tab', reiter); }
    window.history.replaceState(null, '', `${window.location.pathname}${q.toString() ? `?${q}` : ''}`);
    setOrt({ id, reiter: reiter || 'uebersicht' });
  };
  useEffect(() => {
    const pop = () => setOrt(lesen());
    window.addEventListener('popstate', pop);
    return () => window.removeEventListener('popstate', pop);
  }, []);
  return ort.id
    ? <Detail key={ort.id} id={ort.id} reiter={ort.reiter} setReiter={(r) => gehe(ort.id, r)} zurueck={() => gehe(0)} />
    : <Liste oeffnen={(id) => gehe(id, 'uebersicht')} />;
}
