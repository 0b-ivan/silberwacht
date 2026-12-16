import React, { useState, useEffect, useRef, useCallback, useMemo, memo, createContext, useContext } from 'react';
import { useNavigate } from 'react-router-dom';
import { api } from '../api.js';
import { useAuth } from '../App.jsx';
import { useSocket, useServerStatus } from '../context/ServerContext.jsx';
import { useLocalStorage } from '../hooks/useLocalStorage.js';

// Konsole (SW-300): Lesemodus für das Weltlog. Gleiche Datenwege wie Upstream (getServerLogs, Socket „console-line“,
// sendCommand). Der docker-agent setzt vor jede mitgelesene Zeile „\u0001<ms>\u0001“ (das Weltlog selbst hat keine Zeit).
// Jede Zeile wird eingeordnet (Quelle), englische Meldungen werden deutsch gesetzt, Geld in g/s/k, Routen als Kette,
// Gegenstände mit deutschem Namen und Link in die Wissens-DB (/api/konsole/namen). Botnamen anklicken = nur diesen Bot.
const Q = {
  fehler: ['Fehler', '#f85149', '❗'], warnung: ['Warnung', '#d29922', '⚠'], reise: ['Reise', '#58a6ff', '🧭'],
  bahn: ['Bahn', '#79c0ff', '🚇'], handel: ['Handel', '#d4a72c', '💰'], spieler: ['Spieler', '#3fb950', '👤'],
  ki: ['KI', '#bc8cff', '💬'], ereignis: ['Ereignis', '#ff7b72', '✦'], kampf: ['Schlachtfeld & Arena', '#ffa657', '⚔'],
  bestand: ['Bot-Bestand', '#7ee2b8', '🤖'], status: ['Bot-Zustand', '#8b949e', '📊'], befehl: ['Befehl', '#e3b341', '⌨'],
  lebensglut: ['Lebensglut', '#f0883e', '🔥'], datenbank: ['Datenbank', '#a371f7', '🗄'], skripte: ['Skripte', '#56d4bc', '📜'],
  lagebild: ['Lagebild', '#c8ced6', '◆'], server: ['Server', '#6e7681', '⚙'],
};
// SW-433: Gruppen, Farben, Zeichen und Bereiche kommen aus server/konfig/weltlog/bereiche.json (/api/konsole/bereiche) –
// dieselbe Tabelle, nach der die Welt-Konsole im Terminal zeichnet. Die Werte oben gelten, bis die Tabelle geladen ist.
let BEREICHE = {};          // „[SW Bereich]“ → Gruppe
let ROUTINE_TAB = [];       // Routine-Muster der Tabelle mit „verwaltung“: true (zusätzlich zu ROUTINE)
const DIENST_GRUPPEN = new Set();   // SW-562: Gruppen mit „dienst“: true – nur in der Ansicht „Dienste“
let BEKANNT = [];           // SW-562: bekannte Startmeldungen (bekannt.json) – im Startblock nur gezählt
let GEBIETE = {};           // Gebietsname (deutsch) → [Nr., Karte, x, y] – Links auf Wissens-DB/Atlas und Weltkarte
let GEBIET_RE = null;
// SW-458: Die übrigen Routine-Muster bündelt nur die Terminal-Konsole zu Sammelzeilen. Hier würden sie Reisepläne,
// Flüge und Käufe spurlos ausblenden (Reise/Handel fast leer) – deshalb nur die ausdrücklich markierten.
let tabelle = null;
function tabelleLaden() {
  if (!tabelle) {
    tabelle = api.konsoleBereiche().then((j) => {
      for (const [id, g] of Object.entries(j.gruppen || {})) {
        if (id === 'fehler' || id === 'warnung') { if (Q[id]) Q[id] = [Q[id][0], g.farbe || Q[id][1], Q[id][2]]; continue; }
        Q[id] = [g.name || Q[id]?.[0] || id, g.farbe || Q[id]?.[1] || '#6e7681', g.zeichen || Q[id]?.[2] || '·'];
        if (g.dienst) DIENST_GRUPPEN.add(id);
      }
      if (Q.server) { const sv = Q.server; delete Q.server; Q.server = sv; }   // Server bleibt letzter Filterknopf
      BEREICHE = j.bereiche || {};
      GEBIETE = j.gebiete || {};
      const namen = Object.keys(GEBIETE).sort((a, b) => b.length - a.length).map((n) => n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
      GEBIET_RE = namen.length ? new RegExp(`(?<![\\p{L}'])(?:${namen.join('|')})(?![\\p{L}'])`, 'gu') : null;
      BEKANNT = (j.bekannt || []).map((b) => { try { return new RegExp(b.muster); } catch { return null; } }).filter(Boolean);
      ROUTINE_TAB = (j.routine || []).filter((r) => r.verwaltung).map((r) => { try { return new RegExp(r.muster); } catch { return null; } }).filter(Boolean);
    }).catch(() => {});
  }
  return tabelle;
}
const WDH_QUELLEN = new Set(['fehler', 'warnung', 'server']);   // diese Meldungen falten, wenn sie sich wiederholen
const WDH_MS = 15 * 60 * 1000;
const SAMMEL_MS = 5 * 60 * 1000;   // SW-614: Schwerkraft-Sammelzeile deckt höchstens 5 min ab
const PRAEFIX = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} (TRACE|DEBUG|INFO|WARN|ERROR|FATAL) \[([^\]]+)\] /;
const ERKENNEN = [
  ['befehl', (z) => /^\[Dashboard\]|^\[docker-agent\]|^> (?!Config:)/.test(z)],
  ['fehler', (z) => /\b(ERROR|FATAL|Assert|Crash|Segmentation)\b|failed|konnte nicht|Fail to/i.test(z) && !/^\[(?:SW|SW) (Schiff|Bahn|Navi)\]/.test(z)],
  ['warnung', (z) => /\bWARN(ING)?\b|^\[!\]|\bWarnung\b|Missing property|can never be reached/i.test(z) && !/^\[(?:SW|SW) (Schiff|Bahn|Navi)\]/.test(z)],
  ['reise', (z) => /^\[(?:SW|SW) (Schiff|Navi)\]/.test(z)],
  ['bahn', (z) => /^\[(?:SW|SW) Bahn\]/.test(z)],
  ['handel', (z) => /^\[BotAuction\]|^(?:SW |\[SW )(Essen|Vorrat|Tasche|Kontor|Kredit|Handel)|Fernhandel|Karawane/.test(z)],
  ['bestand', (z) => /Ruhestand|Zensus|Feierabend|RNDBOT|Bot-Konten|Neulings-Bedarf/.test(z)],
  ['spieler', (z) => /playerAnnounce|hat die Welt (betreten|verlassen)|logged in|logged out/.test(z)],
  ['ki', (z) => /^\[PBC\]|OllamaChat|\[Director\]|\[Spieler\]/.test(z)],
  ['ereignis', (z) => /^\[SW Lagebild\]|^\[(?:SW|SW) (Ereignisse|Kapitel|Zeitalter|Legion|Belagerung|Erweiterungssperre)\]|CitySiege|Belagerung|Tagesablauf/i.test(z)],
  ['kampf', (z) => /queued |^BG:|^ARENA:|Battleground|leaves (BG|Arena)|Received BG status|Force join|joined (Arena|BG)|Invited to BG|Checking BG|^Team #\d+|(Leader|Member) of </.test(z)],
  ['status', (z) => /^Bots? (status|role|rpg status|total quests|engine|level|class|race)/i.test(z)],
];
const ROUTINE = /ist am Ziel$|ist gelandet|^\S+ wartet in |geht an Bord|ist an Bord|legt an und steigt aus|ist angekommen|plant neu \(nach einem Sprung|steigt (ein|aus)|geht hinaus|schaut sich am Bahnsteig um|besucht den Bahnhof|wartet auf die |Spiel vorbei – |prüft die Schlachtfeld-Einladung|ist eingeladen, aber noch nicht/;
const ZEPPELINE = /^(Thundercaller|Iron Eagle|Purple Princess|Cloudkisser|Mighty Wind|Zephyr|The Zephyr)/;
const BG = { WSG: 'Kriegshymnenschlucht', AB: 'Arathibecken', AV: 'Alteractal', EY: 'Auge des Sturms', SA: 'Strand der Uralten', IC: 'Insel der Eroberung' };
const bgName = (s) => s.trim().replace(/^BG /, '').replace(/^Arena - /, 'Arena ')
  .replace(/^(\d)v\d Rated Arena$/, (m, n) => `gewertete Arena ${n} gegen ${n}`)
  .replace(/^(\d)v\d( Skirmish)?( Arena)?$/, (m, n) => `Arena ${n} gegen ${n}`)
  .replace(/^Arena (\d)v\d$/, (m, n) => `Arena ${n} gegen ${n}`)
  .replace(/^(WSG|AB|AV|EY|SA|IC)\b/, (m) => BG[m]);

const geld = (k) => {
  const n = Number(k); const g = Math.floor(n / 10000); const s = Math.floor((n % 10000) / 100); const c = n % 100;
  return [g && `${g} g`, s && `${s} s`, c && `${c} k`].filter(Boolean).join(' ') || '0 k';
};

// Englische Meldungen des Kerns/der Module → deutsch. [Muster, (Treffer) => Text]; der Botname steht dann vorn.
const DEUTSCH = [
  [/^Can't log-in all the requested bots\. Try increasing RandomBotAccountCount in your conf file\.$/,
    () => 'Bot-Login: nicht alle gewünschten Bots können einloggen – Neulingsvorrat, pausierende Spieler und Hüter-Tagespläne halten Charaktere zurück (Playerbots rät: RandomBotAccountCount erhöhen)'],
  [/^(\S+): Leader of <(.+)>$/, (m) => `${m[1]} führt das Arenateam „${m[2]}“`],
  [/^(\S+): Member of <(.+)>$/, (m) => `${m[1]} gehört zum Arenateam „${m[2]}“`],
  [/^(\S+): Received BG status WAIT_QUEUE \(wait time: \d+\) for (.+)$/, (m) => `${m[1]} wartet auf die ${bgName(m[2])}`],
  [/^(\S+): Received BG status IN_PROGRESS for (.+)$/, (m) => `${m[1]} kämpft: ${bgName(m[2])}`],
  [/^(\S+): Received BG status TIME_TO_AUTOREMOVE for (.+)$/, (m) => `${m[1]}: Spiel vorbei – ${bgName(m[2])} wird geräumt`],
  [/^(\S+): Received BG status WAIT_JOIN for (.+)$/, (m) => `${m[1]} darf die ${bgName(m[2])} betreten`],
  [/^(\S+): Force join (.+)$/, (m) => `${m[1]} wird in die ${bgName(m[2])} geholt`],
  [/^(\S+) joined (.+?)\s*$/, (m) => `${m[1]} betritt die ${bgName(m[2])}`],
  [/^(\S+): Invited to BG but not in BG$/, (m) => `${m[1]} ist eingeladen, aber noch nicht im Schlachtfeld`],
  [/^(\S+): Checking BG invite status$/, (m) => `${m[1]} prüft die Schlachtfeld-Einladung`],
  [/^(\S+): Received BG status (\w+) for (.+)$/, (m) => `${m[1]} – ${bgName(m[3])}: ${m[2]}`],
  [/^(\S+) queued (.+?)\s*$/, (m) => `${m[1]} meldet sich an: ${bgName(m[2])}`],
  [/^(\S+) leaves Arena\s*$/, (m) => `${m[1]} verlässt die Arena`],
  [/^(\S+) leaves BG\s*$/, (m) => `${m[1]} verlässt das Schlachtfeld`],
  [/^Team #\d+ <(.+)> Group is ready for match$/, (m) => `Arenateam „${m[1]}“ ist bereit für ein Spiel`],
  [/^Team #\d+ <(.+)> has not (.+)$/, (m) => `Arenateam „${m[1]}“: has not ${m[2]}`],
  [/^BG:(\w+) (\d+)-(\d+): Player \((\d+):(\d+)\) Bot \((\d+):(\d+)\) Total \(A:(\d+) H:(\d+)\), Instances (\d+), Active Queue: (\d+)/,
    (m) => `Warteschlange ${BG[m[1]] || m[1]} (${m[2]}–${m[3]}): Allianz ${m[8]}, Horde ${m[9]} – davon Spieler ${m[4]}/${m[5]}, Bots ${m[6]}/${m[7]} · ${m[10]} Spiel${m[10] === '1' ? ' läuft' : 'e laufen'}`],
  [/^ARENA:(\d)v\d (\d+)-(\d+): Player \(Skirmish:(\d+), Rated:(\d+)\) Bots \(Skirmish:(\d+), Rated:(\d+)\) Total \(Skirmish:(\d+) Rated:(\d+)\), Instances \(Skirmish:(\d+) Rated:(\d+)\)/,
    (m) => `Warteschlange Arena ${m[1]} gegen ${m[1]} (${m[2]}–${m[3]}): Übung ${m[8]}, gewertet ${m[9]} – davon Bots ${m[6]}/${m[7]} · Spiele: Übung ${m[10]}, gewertet ${m[11]}`],
  [/^(\S+) haengt: Karte (\d+) Zone (\d+) .*?(\d+) yd, bester (\d+) yd, (.*)$/,
    (m) => ({ text: `${m[1]} hängt fest – noch ${m[4]} m bis zum Wegpunkt, am nächsten war ${m[5]} m (Karte ${m[2]}, Zone ${m[3]})`, mehr: m[6] })],
  [/^Update time diff: (\d+)ms with (\d+) players? online/, (m) => `Takt ${m[1]} ms · ${m[2]} Spieler online`],
  [/^> Config: Missing property (\S+)/, (m) => `Einstellung fehlt: ${m[1]} – es gilt die Vorgabe`],
  [/^Level (\d+) specified for dungeon (\d+) in table `(\w+)` can never be reached!/, (m) => `Dungeon ${m[2]}: Stufe ${m[1]} in ${m[3]} ist nie erreichbar`],
  [/^No races are available for (.+)$/, (m) => `Keine Völker verfügbar für ${m[1]}`],
  [/^Fail to create character for (.+)$/, (m) => `Charakter konnte nicht angelegt werden: ${m[1]}`],
  [/^Memories: (\d+) new from other writers \((\w+)\) loaded\.?$/, (m) => `Erinnerungen: ${m[1]} neue von anderen Schreibern geladen (${{ diary: 'Tagebuch', chat: 'Chat', chronicle: 'Chronik' }[m[2]] || m[2]})`],
];
// „|- Mean: 17ms“ usw. aus dem Takt-Block kurz fassen
const TAKT = [[/^Mean: (\d+)ms/, 'Ø $1'], [/^Median: (\d+)ms/, 'Median $1'], [/^Percentiles \(95, 99, max\): (\d+)ms, (\d+)ms, (\d+)ms/, 'p95 $1 · p99 $2 · max $3 ms']];

// SW-614: Schwerkraft-Meldungen (playerbots 0122ff.) lesbar machen. Roh: „Schwerkraft: [Bürger ]Name hing 2.1 m über dem
// Boden → fällt – Flags 0x0, Lauf 19/19, Kampf ja, Ziel keins, Karte 1 (x y z) – [vor 37.9 s Rückwärts 3 Pkt, 5 m, z a→b] …“
// → kurzer Satz, Kampf/Kontinent als Zusatz; Ort, letzte Bewegungen und Technik unter „mehr“.
const SK = /^(?:SW )?Schwerkraft: (Bürger )?(.+?) (?:hing ([\d.]+) m über dem Boden → fällt|hängt nach dem Sturz noch ([\d.]+) m hoch → abgesetzt|steckte ([\d.]+) m im Gelände → nach oben|([\d.]+) m über gemessenem Boden, unten kein Netz \(nur Hinweis\)) – (.*)$/;
const SK_SPUR = /^Flags (0x[0-9A-Fa-f]+), Lauf (\d+)\/(\d+), Kampf (ja|nein), Ziel (.+?), Karte (\d+) \(([-\d.]+) ([-\d.]+) ([-\d.]+)\) – (.*)$/;
const SK_SCHRITT = /\[vor ([\d.]+) s (.+?) (\d+) Pkt, (\d+) m, z ([-\d.]+)→([-\d.]+)\]/g;
const SK_ART = { Punkt: 'Wegpunkt', 'Punkt kurz': 'kurzer Schritt', 'Punkt ausgenommen': 'Wegpunkt (ohne Prüfung)', 'Rückwärts': 'rückwärts', Halt: 'Halt' };
const KARTEN = { 0: 'Östliche Königreiche', 1: 'Kalimdor', 530: 'Scherbenwelt', 571: 'Nordend', 609: 'Acherus' };
const komma = (s) => String(s).replace('.', ',');
function schwerkraft(text) {
  const m = text.match(SK);
  if (!m) return null;
  const buerger = !!m[1]; const name = m[2];
  const [h, art] = m[3] ? [m[3], 'faellt'] : m[4] ? [m[4], 'sturz'] : m[5] ? [m[5], 'gelaende'] : [m[6], 'hinweis'];
  const wer = `${buerger ? 'Bürger ' : ''}${name}`;
  const satz = {
    faellt: `${wer} hing ${komma(h)} m in der Luft → fällt zu Boden`,
    sturz: `${wer} hing nach dem Sturz noch ${komma(h)} m hoch → abgesetzt`,
    gelaende: `${wer} steckte ${komma(h)} m im Boden → nach oben geholt`,
    hinweis: `${wer} steht ${komma(h)} m über dem Boden, darunter kein Wegenetz (nur Hinweis)`,
  }[art];
  const zusatz = []; const mehr = [];
  const s = m[7].match(SK_SPUR);
  let kampf = false; let karte = null;
  if (s) {
    kampf = s[4] === 'ja' || s[5] !== 'keins';
    karte = KARTEN[s[6]] || `Karte ${s[6]}`;
    if (s[5] !== 'keins') zusatz.push(`im Kampf mit ${s[5]}`); else if (s[4] === 'ja') zusatz.push('im Kampf');
    zusatz.push(karte);
    mehr.push(`Ort: ${karte} · ${komma(s[7])} / ${komma(s[8])} / Höhe ${komma(s[9])}`);
    const schritte = [...s[10].matchAll(SK_SCHRITT)].map((b) => `vor ${Math.round(Number(b[1]))} s ${SK_ART[b[2]] || b[2]}, ${b[3]} Punkte, ${b[4]} m, Höhe ${komma(b[5])} → ${komma(b[6])}`);
    mehr.push(schritte.length ? `Letzte Bewegungen: ${schritte.join(' · ')}` : 'Keine Bewegung gemerkt');
    mehr.push(`Technik: Bewegungs-Flags ${s[1]}, Bewegungsart ${s[2]}/${s[3]}`);
  } else mehr.push(m[7]);
  return { text: satz, zusatz, mehr: mehr.join('\n'), bot: buerger ? null : name, schwer: { name: wer, hoehe: Number(h), art, kampf, karte } };
}

function einordnen(roh, zeit) {
  // SW-433: Zeilen tragen vorn „Zeit Stufe [Bereich] “ – Stufe entscheidet Fehler/Warnung, Bereich bleibt als Hinweis
  const roh2 = roh.replace(/\x1b\[[0-9;]*m/g, '').replace(/\s+$/, '');
  const pm = roh2.match(PRAEFIX);
  const z = pm ? roh2.slice(pm[0].length) : roh2;
  const logStufe = pm ? pm[1] : null; const bereich = pm ? pm[2] : null;
  let quelle = 'server';
  const unterwegs = /^\[(?:SW|SW) (Schiff|Bahn|Navi)\]/.test(z);
  if (!unterwegs && (logStufe === 'ERROR' || logStufe === 'FATAL')) quelle = 'fehler';
  else if (!unterwegs && logStufe === 'WARN') quelle = 'warnung';
  else for (const [q, f] of ERKENNEN) if (f(z)) { quelle = q; break; }
  const sw = z.match(/^\[SW ([^\]]+)\]\s*/);
  if (quelle === 'server' && sw && Q[BEREICHE[sw[1]]]) quelle = BEREICHE[sw[1]];
  if (sw && DIENST_GRUPPEN.has(BEREICHE[sw[1]]) && quelle !== 'fehler' && quelle !== 'warnung') quelle = BEREICHE[sw[1]];   // SW-562
  let stufe = null;
  let text = z.replace(/^\[(?:SW|SW) (Schiff|Bahn|Navi)\]\s*/, '').replace(/^\[BotAuction\]\s*/, '').replace(/^(?:SW (?:Essen|Vorrat|Tasche|Kontor|Kredit|Handel):|\[SW (?:Essen|Vorrat|Tasche|Kontor|Kredit|Handel)\])\s*/, '')
    .replace(/^\[Eluna playerAnnounce\]:\s*/, '').replace(/^\[PBC\]\s*/, '')
    .replace(/^\[(?:SW|SW) (Ereignisse|Kapitel|Zeitalter|Legion|Belagerung|Erweiterungssperre)\]\s*/, '')
    .replace(/^\[SW ([^\]]+)\]\s*/, (m, b) => (BEREICHE[b] === 'geruecht' ? '' : BEREICHE[b] ? `${b}: ` : m))
    .replace(/^Bot (?=[A-ZÄÖÜ][a-zäöüß']{2,14} )/, '')
    .replace(/^Bot GUID Full: \S+ Type: Player Low: \d+ (?:([AH]):(\d+) )?<([^>]+)>(?: \((\d+) ([AH])\) ?)?/, (m, f, l, n, l2, f2) => {
      const ff = f || f2; if (ff) stufe = `${l || l2}, ${ff === 'A' ? 'Allianz' : 'Horde'}`; return n; });
  let mehr = null;
  for (const [re, f] of DEUTSCH) {
    const m = text.match(re);
    if (m) { const r = f(m); if (typeof r === 'string') text = r; else { text = r.text; mehr = r.mehr; } break; }
  }
  if (stufe) text = text.replace(/^([^\s:]+)/, `$1 (${stufe})`);
  text = text.replace(/\b(\d+)c\b/g, (m, n) => geld(n)).replace(/ – Reise am Ziel$/, ' ist am Ziel');
  const sk = schwerkraft(text);   // SW-614
  if (sk) return { quelle, bereich, text: sk.text, orig: z, bot: sk.bot, mehr: sk.mehr, zusatz: sk.zusatz, schwer: sk.schwer, zeit, routine: true };
  const bot = (text.match(/^<?([A-ZÄÖÜ][a-zäöüß]{2,14})>?(?= |\(|$)/) || text.match(/Charakter ([A-ZÄÖÜ][a-zäöüß]{2,14})/) || text.match(/<([A-ZÄÖÜ][a-zäöüß]{2,14})>/) || [])[1] || null;   // WoW-Namen ohne Apostroph („Can't“ ist kein Bot)
  return { quelle, bereich, text, orig: z, bot, mehr, zeit, takt: /^Takt \d+ ms/.test(text), stat: /^Random Bots Stats: \d+ online/.test(text) ? {} : undefined, routine: ROUTINE.test(text) || ROUTINE_TAB.some((r) => r.test(z.replace(/^\[SW [^\]]+\]\s*/, ''))) };
}

const Namen = createContext(new Map());

// Route „[laufen·4] → Flug A–B → Thundercaller X–Y → Ziel·3“ als Kette; der laufende Schritt steht in [ ]
function Route({ teile }) {
  return (
    <span style={{ display: 'inline-flex', flexWrap: 'wrap', gap: 4, alignItems: 'center' }}>
      {teile.map((t, i) => {
        const jetzt = /^\[.*\]$/.test(t); const s = t.replace(/^\[|\]$/g, '');
        let sym = '⛵', name = s;
        if (/^laufen·/.test(s)) { sym = '🚶'; name = `${s.replace('laufen·', '')} Abschnitte`; }
        else if (/^Ziel/.test(s)) { sym = '🏁'; name = 'Ziel'; }
        else if (/^Flug /.test(s)) { sym = '🦅'; name = s.replace(/^Flug /, '').replace(/, [^,–]+–/, ' → ').replace(/, [^,]+$/, ''); }
        else if (/^Portal /.test(s)) { sym = '🌀'; name = s.replace(/^Portal /, ''); }
        else if (/^Tiefenbahn/.test(s)) { sym = '🚇'; name = s.replace(/^Tiefenbahn ?/, '') || 'Tiefenbahn'; }
        else if (/Aufzug|Gondel/.test(s)) { sym = '🛗'; }
        else if (ZEPPELINE.test(s)) { sym = '🎈'; }
        return (
          <React.Fragment key={i}>
            {i > 0 && <span style={{ color: 'var(--text-dim)', opacity: 0.6 }}>›</span>}
            <span title={s} style={{ padding: '0 6px', borderRadius: 10, whiteSpace: 'nowrap', fontSize: '0.92em',
              background: jetzt ? 'rgba(88,166,255,.18)' : 'rgba(255,255,255,.04)', border: `1px solid ${jetzt ? '#58a6ff' : 'var(--border)'}` }}>
              {sym} {name}
            </span>
          </React.Fragment>
        );
      })}
    </span>
  );
}

// Name (Spieler oder Bot): Klick öffnet ein kleines Menü – Charakter-Infos (Verwaltung › Charaktere) oder nur diesen Bot zeigen
function Name({ n, folgen }) {
  const [auf, setAuf] = useState(false);
  const [sucht, setSucht] = useState(false);
  const navigate = useNavigate();
  const ref = useRef(null);
  useEffect(() => {
    if (!auf) return undefined;
    const zu = (e) => { if (ref.current && !ref.current.contains(e.target)) setAuf(false); };
    document.addEventListener('mousedown', zu);
    return () => document.removeEventListener('mousedown', zu);
  }, [auf]);
  const infos = async () => {
    setSucht(true);
    try {
      const r = await api.searchCharacters(n);
      const t = (Array.isArray(r) ? r : r?.characters || []).find((c) => String(c.name).toLowerCase() === n.toLowerCase());
      if (t) navigate(`/characters?guid=${t.guid}`); else alert(`${n} nicht gefunden.`);
    } catch (e) { alert(e.message); } finally { setSucht(false); setAuf(false); }
  };
  const punkt = { all: 'unset', display: 'block', padding: '5px 12px', cursor: 'pointer', whiteSpace: 'nowrap', fontSize: 13 };
  return (
    <span ref={ref} style={{ position: 'relative' }}>
      <button type="button" onClick={() => setAuf(!auf)} title={`${n}: Charakter-Infos oder nur diesen Bot zeigen`}
        style={{ all: 'unset', cursor: 'pointer', fontWeight: 600, color: '#9ecbff', borderBottom: '1px dotted #9ecbff' }}>{n}</button>
      {auf && (
        <span style={{ position: 'absolute', left: 0, top: '1.5em', zIndex: 20, background: 'var(--surface)', border: '1px solid var(--border)',
          borderRadius: 6, boxShadow: '0 6px 18px rgba(0,0,0,.4)', padding: '4px 0', fontFamily: 'var(--font-sans, system-ui, sans-serif)' }}>
          <button type="button" style={punkt} onClick={infos} disabled={sucht}>👤 {sucht ? 'suche …' : 'Charakter-Infos öffnen'}</button>
          <a style={punkt} href={`/charakter/${encodeURIComponent(n)}/`} target="_blank" rel="noreferrer" onClick={() => setAuf(false)}>🌐 Charakterseite (Website)</a>
          <button type="button" style={punkt} onClick={() => { folgen(n); setAuf(false); }}>🔎 Nur {n} im Log zeigen</button>
        </span>
      )}
    </span>
  );
}

// Gegenstand: deutscher Name, Link auf /wissen/?item=<id>, wenn es die Seite gibt
function Ware({ en }) {
  const t = useContext(Namen).get(en);
  if (!t) return <>{en}</>;
  const stil = { color: '#e6c07b', textDecoration: 'none', borderBottom: '1px dotted rgba(230,192,123,.6)' };
  return t.seite
    ? <WareLink id={t.id} name={t.de} />
    : <span title={en} style={{ color: '#e6c07b' }}>{t.de}</span>;
}

// Gebiet (deutscher Name) → Wissens-DB/Atlas (?gebiet=) und, wenn auf einem Kontinent, Weltkarte (/karte/?ort=map,x,y,Name)
const KARTE_MAPS = [0, 1, 530, 571];
function GebietLink({ name }) {
  const g = GEBIETE[name];
  if (!g) return name;
  const stil = { color: '#79c0ff', textDecoration: 'none', borderBottom: '1px dotted rgba(121,192,255,.6)' };
  const atlas = g.length > 1;
  return (
    <span style={{ whiteSpace: 'nowrap' }}>
      <a href={atlas ? `/wissen/?gebiet=${g[0]}` : `/wissen/?s=${encodeURIComponent(name)}`} target="_blank" rel="noreferrer"
        title={atlas ? `${name} – Gebiet und Atlas in der Wissens-DB` : `${name} – in der Wissens-DB suchen`} style={stil}>{name}</a>
      {atlas && KARTE_MAPS.includes(g[1]) && (
        <a href={`/karte/?ort=${encodeURIComponent(`${g[1]},${g[2]},${g[3]},${name}`)}`} target="_blank" rel="noreferrer" title={`${name} auf der Weltkarte zeigen`}
          style={{ marginLeft: 3, fontSize: '0.85em', textDecoration: 'none' }}>🗺</a>
      )}
    </span>
  );
}

function WareLink({ id, name }) {
  const stil = { color: '#e6c07b', textDecoration: 'none', borderBottom: '1px dotted rgba(230,192,123,.6)' };
  return (
    <span style={{ whiteSpace: 'nowrap' }}>
      <a href={`/wissen/?item=${id}`} target="_blank" rel="noreferrer" title={`${name} – in der Wissens-DB öffnen`} style={stil}>{name}</a>
      <a href={`/boerse/ware/${id}/`} target="_blank" rel="noreferrer" title={`${name} – Kurs und Angebote an der Börse`}
        style={{ marginLeft: 4, fontSize: '0.8em', color: '#d4a72c', textDecoration: 'none', border: '1px solid rgba(212,167,44,.5)', borderRadius: 3, padding: '0 3px' }}>Börse</a>
    </span>
  );
}

// Text in Stücke: Ware („10x Name für“), leise Klammern, Geld; Suche markieren
// („10x Name für“, „kauft 18× Name für“, „kauft/bietet/verkauft Name für“, „stellt 5x Name her“)
const WARE = /(?:(\d+)[x×] |(?<=(?:kauft|bietet|verkauft) ))([A-Z][A-Za-z' :,-]*?[a-z])(?= (?:\(\d+ Plätze\) )?(?:für|her)\b)/;
// SW-560: Ware mit Nummer aus der Welt („[[i769:Eberfleischbrocken]]“) → Link in Wissens-DB + Börse
const STUECK = new RegExp(`\\[\\[i(\\d+):([^\\]]+)\\]\\]|${WARE.source}|\\(Stufe \\d+[^)]*\\)|\\(\\d+(, (Allianz|Horde))?\\)|\\b\\d+ g( \\d+ s)?( \\d+ k)?\\b|\\b\\d+ s( \\d+ k)?\\b|\\b\\d+ k\\b|\\[(?<mdn>[^\\]]+)\\]\\(https?:\\/\\/[^)\\s]*?\\/wissen\\/\\?item=(?<mdi>\\d+)\\)`, 'g');
function Text({ text, bot, such, folgen, lang, zusatz, mehr, gebiete }) {
  const [auf, setAuf] = useState(false);
  let t = lang && !auf ? text.slice(0, 180).replace(/\s\S*$/, '') + ' …' : text;
  const vor = bot && t.startsWith(bot) ? bot : null;
  if (vor) t = t.slice(vor.length);
  let mark = (s, k) => {
    if (!such) return <React.Fragment key={k}>{s}</React.Fragment>;
    const i = s.toLowerCase().indexOf(such);
    return i < 0 ? <React.Fragment key={k}>{s}</React.Fragment>
      : <React.Fragment key={k}>{s.slice(0, i)}<mark style={{ background: 'rgba(212,167,44,.35)', color: 'inherit', borderRadius: 2 }}>{s.slice(i, i + such.length)}</mark>{s.slice(i + such.length)}</React.Fragment>;
  };
  const schlicht = mark;
  if (gebiete && GEBIET_RE) {
    mark = (s, k) => {   // Gebietsnamen verlinken, Rest wie gehabt
      const out = []; let l = 0; let g;
      const rg = new RegExp(GEBIET_RE.source, 'gu');
      while ((g = rg.exec(s))) {
        if (g.index > l) out.push(schlicht(s.slice(l, g.index), `${k}s${l}`));
        out.push(<GebietLink key={`${k}g${g.index}`} name={g[0]} />);
        l = g.index + g[0].length;
      }
      if (l < s.length) out.push(schlicht(s.slice(l), `${k}e`));
      return <React.Fragment key={k}>{out}</React.Fragment>;
    };
  }
  if (bot && !vor) {   // Name mitten im Satz („Allianz Charakter X hat die Welt betreten“) – erstes Vorkommen anklickbar
    const davor = mark; let erledigt = false;
    mark = (s, k) => {
      const i = erledigt ? -1 : s.search(new RegExp(`(?<![\\p{L}])${bot}(?![\\p{L}])`, 'u'));
      if (i < 0) return davor(s, k);
      erledigt = true;
      return <React.Fragment key={k}>{davor(s.slice(0, i), `${k}v`)}<Name n={bot} folgen={folgen} />{davor(s.slice(i + bot.length), `${k}n`)}</React.Fragment>;
    };
  }
  const teile = []; let letzte = 0; let m;
  const re = new RegExp(STUECK.source, 'g');
  while ((m = re.exec(t))) {
    if (m.index > letzte) teile.push(mark(t.slice(letzte, m.index), `t${m.index}`));
    if (m[1] && m[2] !== undefined && m[0].startsWith('[[')) teile.push(<WareLink key={m.index} id={m[1]} name={m[2]} />);
    else if (m.groups?.mdi) teile.push(<WareLink key={m.index} id={m.groups.mdi} name={m.groups.mdn} />);   // „[Name](…/wissen/?item=n)“ aus der Börse
    else if (m[4]) teile.push(<React.Fragment key={m.index}>{m[3] ? `${m[3]}× ` : ''}<Ware en={m[4]} /></React.Fragment>);
    else if (m[0].startsWith('(')) teile.push(<span key={m.index} style={{ color: 'var(--text-dim)' }}>{m[0]}</span>);
    else teile.push(<span key={m.index} style={{ color: '#d4a72c', whiteSpace: 'nowrap' }}>{m[0]}</span>);
    letzte = m.index + m[0].length;
  }
  if (letzte < t.length) teile.push(mark(t.slice(letzte), 'ende'));
  return (
    <span>
      {vor && <Name n={vor} folgen={folgen} />}
      {teile}
      {zusatz && zusatz.length > 0 && <span style={{ color: 'var(--text-dim)' }}> · {zusatz.join(' · ')}</span>}
      {mehr && auf && <div style={{ color: 'var(--text-dim)', fontSize: '0.9em', whiteSpace: 'pre-line' }}>{mehr}</div>}
      {(lang || mehr) && <button type="button" className="btn btn-ghost btn-xs" style={{ marginLeft: 6, padding: '0 6px' }} onClick={() => setAuf(!auf)}>{auf ? 'weniger' : 'mehr'}</button>}
    </span>
  );
}

// SW-560: Gerüchte nach Art markieren (Gefahr, Markt, Gesuch); Fraktionssprung/Umschlagplatz hervorheben
const GERUECHT_ART = [
  [/Begleitung|schließt sich|getrennte Wege/, 'Gesuch', '#3fb950'],
  [/ (?:teuer|billig) \(/, 'Markt', '#d4a72c'],
  [/gefährlich|es ruhig|war selbst in /, 'Gefahr', '#ff6b6b'],
];
function GeruechtArt({ t }) {
  const a = GERUECHT_ART.find(([re]) => re.test(t));
  if (!a) return null;
  const [, name, farbe] = a;
  return <span style={{ display: 'inline-block', minWidth: 52, textAlign: 'center', padding: '0 6px', marginRight: 8, borderRadius: 4,
    border: `1px solid ${farbe}`, background: `${farbe}22`, color: farbe, fontSize: '0.82em', lineHeight: '1.5' }}>{name}</span>;
}

// Ruhestand-Zensus („Zensus Allianz 1891 Bots, Höchststufen-Bereich 1754/756 Soll (Toleranz 1 Pkt.), 0 in den Ruhestand,
// 0 zurück; 1–5: 23/567 (+544) | 6–10: … ; Neulings-Bedarf 544“) als Volk + Stufenbänder mit Ist/Soll-Balken
const ZENSUS = /^(?:Ruhestand: )?Zensus (Allianz|Horde) (\d+) Bots, Höchststufen-Bereich \d+\/\d+ Soll \(Toleranz ([^)]+)\), (\d+) in den Ruhestand, (\d+) zurück; (.+?); Neulings-Bedarf (\d+)$/;
function Zensus({ m }) {
  const [, volk, zahl, toleranz, ruhe, zurueck, baender, bedarf] = m;
  const farbe = volk === 'Allianz' ? '#58a6ff' : '#ff6b6b';
  const dim = { color: 'var(--text-dim)' };
  const liste = baender.split(' | ').map((b) => b.match(/^(.+?): (\d+)\/(\d+)(?: \(([+-]\d+)\))?$/)).filter(Boolean);
  return (
    <span style={{ display: 'inline-flex', flexWrap: 'wrap', gap: '4px 12px', alignItems: 'center' }}>
      <span style={{ padding: '0 6px', borderRadius: 4, border: `1px solid ${farbe}`, background: `${farbe}22`, color: farbe, fontSize: '0.82em' }}>Zensus {volk}</span>
      <span><b>{Number(zahl).toLocaleString('de-DE')}</b> <span style={dim}>Bots</span></span>
      {liste.map(([, stufe, ist, soll, plus]) => {
        const v = Math.min(Number(ist) / Math.max(1, Number(soll)), 2);
        const ok = v >= 0.9 && v <= 1.1;
        const f = ok ? '#3fb950' : v < 1 ? '#d4a72c' : '#bc8cff';
        return (
          <span key={stufe} title={`Stufe ${stufe}: ${ist} von ${soll} Soll${plus ? ` – es fehlen ${plus.replace('+', '')}` : ''}`}
            style={{ display: 'inline-flex', alignItems: 'center', gap: 5, whiteSpace: 'nowrap' }}>
            <span style={dim}>Stufe {stufe}</span>
            <span style={{ position: 'relative', width: 60, height: 7, borderRadius: 3, background: 'rgba(110,118,129,.25)', overflow: 'hidden' }}>
              <span style={{ position: 'absolute', left: 0, top: 0, bottom: 0, width: `${Math.min(v, 1) * 100}%`, background: f }} />
              {v > 1 && <span style={{ position: 'absolute', right: 0, top: 0, bottom: 0, width: 2, background: '#fff8' }} />}
            </span>
            <span style={{ color: f }}>{Number(ist).toLocaleString('de-DE')}</span><span style={dim}>/ {Number(soll).toLocaleString('de-DE')}</span>
          </span>
        );
      })}
      <span style={dim}>
        {Number(bedarf) > 0 ? <>Neulinge fehlen <b style={{ color: '#d4a72c' }}>{bedarf}</b></> : 'keine Neulinge nötig'}
        {' · '}{ruhe} in den Ruhestand · {zurueck} zurück · Toleranz {toleranz}
      </span>
    </span>
  );
}

// Bot-Statistik von mod-playerbots (alle paar Minuten): Kopf mit Status + Rollen, aufklappbar Stufen, Völker, Klassen, RPG, Quests
const STAT_DE = { Active: 'aktiv', Moving: 'unterwegs', 'In flight': 'im Flug', 'On mount': 'beritten', 'In combat': 'im Kampf', 'In BG': 'im Schlachtfeld',
  'In Rest': 'rasten', Dead: 'tot', tank: 'Tank', heal: 'Heiler', dps: 'Schaden', Human: 'Mensch', Orc: 'Orc', Dwarf: 'Zwerg', 'Night Elf': 'Nachtelf',
  Undead: 'Untoter', Tauren: 'Taure', Gnome: 'Gnom', Troll: 'Troll', 'Blood Elf': 'Blutelf', Draenei: 'Draenei', warrior: 'Krieger', paladin: 'Paladin',
  hunter: 'Jäger', rogue: 'Schurke', priest: 'Priester', shaman: 'Schamane', mage: 'Magier', warlock: 'Hexenmeister', druid: 'Druide', 'death knight': 'Todesritter',
  Idle: 'untätig', Rest: 'Rast', GoGrind: 'jagt', GoCamp: 'zum Lager', MoveRandom: 'streift', MoveNpc: 'zum NPC', DoQuest: 'Quest', TravelFlight: 'Flug',
  OutdoorPvP: 'Welt-PvP', DoGather: 'sammelt', Accepted: 'angenommen', Completed: 'erledigt', Rewarded: 'belohnt', Dropped: 'fallen gelassen', Abandoned: 'abgebrochen',
  'Non-combat': 'außer Kampf', Combat: 'Kampf' };
const STAT_TITEL = { level: 'Stufen', race: 'Völker', class: 'Klassen', role: 'Rollen', status: 'Status', 'rpg status': 'Beschäftigung', 'total quests': 'Quests', engine: 'KI-Zustand' };
const statPaare = (zeilen) => (zeilen || []).flatMap((z) => {
  const avg = z.match(/^(.+?): (\d+), avg lvl: ([\d.]+)$/);
  if (avg) return [[STAT_DE[avg[1]] || avg[1], `${avg[2]} · Ø ${avg[3].replace('.', ',')}`]];
  const lv = z.match(/^(\d+)\.\.(\d+): (\d+) alliance, (\d+) horde$/);
  if (lv) return [[`${lv[1]}–${lv[2]}`, `${lv[3]} A · ${lv[4]} H`]];
  return z.split(', ').map((p) => p.match(/^(.+?): (.+)$/)).filter(Boolean).map(([, k, v]) => [STAT_DE[k] || k, v]);
});
function BotStatistik({ z }) {
  const [auf, setAuf] = useState(false);
  const st = z.stat || {};
  const zahl = (z.text.match(/(\d+) online/) || [])[1];
  const dim = { color: 'var(--text-dim)' };
  const kurz = [...statPaare(st.status), ...statPaare(st.role)];
  const teile = Object.keys(STAT_TITEL).filter((k) => st[k] && st[k].length);
  return (
    <span>
      <span style={{ padding: '0 6px', marginRight: 8, borderRadius: 4, border: '1px solid #7ee2b8', background: '#7ee2b822', color: '#7ee2b8', fontSize: '0.82em' }}>Bot-Statistik</span>
      <b>{zahl}</b> <span style={dim}>online</span>
      {kurz.length > 0 && <span style={dim}> · {kurz.map(([k, v]) => `${v} ${k}`).join(' · ')}</span>}
      {teile.length > 0 && <button type="button" className="btn btn-ghost btn-xs" style={{ marginLeft: 6, padding: '0 6px' }} onClick={() => setAuf(!auf)}>{auf ? 'weniger' : 'mehr'}</button>}
      {auf && (
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(210px, 1fr))', gap: '6px 18px', margin: '6px 0 2px', fontSize: '0.92em' }}>
          {teile.map((k) => (
            <div key={k}>
              <div style={{ color: '#7ee2b8', fontWeight: 600 }}>{STAT_TITEL[k]}</div>
              {statPaare(st[k]).map(([a, b], i) => (
                <div key={`${a}${i}`} style={{ display: 'flex', justifyContent: 'space-between', gap: 8 }}><span style={dim}>{a}</span><span>{b}</span></div>
              ))}
            </div>
          ))}
        </div>
      )}
    </span>
  );
}

// SW-614: Schwerkraft-Sammelzeile – ein Fall wie eine normale Zeile, mehrere als Kopf mit Namen und aufklappbarer Liste
function SchwerkraftSammel({ z, such, folgen }) {
  const [auf, setAuf] = useState(false);
  const ev = z.ereignisse;
  const kennung = <span style={{ color: 'var(--text-dim)' }}>Schwerkraft · </span>;
  if (ev.length === 1) {
    const e = ev[0];
    return <span>{kennung}<Text text={e.text} bot={e.bot} such={such} folgen={folgen} mehr={e.mehr} zusatz={e.zusatz} /></span>;
  }
  const namen = [...new Map(ev.map((e) => [e.name, e])).values()];
  const max = Math.max(...ev.map((e) => e.hoehe));
  const kampf = ev.filter((e) => e.kampf).length;
  const karten = [...new Set(ev.map((e) => e.karte).filter(Boolean))];
  const arten = { faellt: 'aus der Luft geholt', sturz: 'nach dem Sturz abgesetzt', gelaende: 'aus dem Boden geholt', hinweis: 'Hinweise' };
  const jeArt = Object.entries(ev.reduce((c, e) => ({ ...c, [e.art]: (c[e.art] || 0) + 1 }), {}))
    .map(([a, n]) => `${n}× ${arten[a] || a}`).join(', ');
  const zusatz = [`seit ${uhr(z.seit)}`, `bis ${komma(max.toFixed(1))} m`];
  if (kampf) zusatz.push(`${kampf} im Kampf`);
  if (karten.length) zusatz.push(karten.join(', '));
  const zeigen = namen.slice(0, 10);
  return (
    <span>
      <span style={{ fontWeight: 600 }}>Schwerkraft: {jeArt}</span>
      <span style={{ color: 'var(--text-dim)' }}> · {zusatz.join(' · ')}</span>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '2px 8px', alignItems: 'center' }}>
        {zeigen.map((e) => (e.bot
          ? <span key={e.name}><Name n={e.bot} folgen={folgen} /> <span style={{ color: 'var(--text-dim)' }}>{komma(e.hoehe.toFixed(1))} m</span></span>
          : <span key={e.name} style={{ color: 'var(--text-dim)' }}>{e.name} {komma(e.hoehe.toFixed(1))} m</span>))}
        {namen.length > zeigen.length && <span style={{ color: 'var(--text-dim)' }}>+{namen.length - zeigen.length} weitere</span>}
        <button type="button" className="btn btn-ghost btn-xs" style={{ padding: '0 6px' }} onClick={() => setAuf(!auf)}>
          {auf ? 'zuklappen' : `alle ${ev.length} Fälle`}
        </button>
      </div>
      {auf && (
        <div style={{ maxHeight: 360, overflow: 'auto', marginTop: 4, padding: '2px 8px', borderLeft: '1px solid var(--border)', fontSize: '0.92em' }}>
          {ev.slice().reverse().map((e, i) => (
            <div key={i}><span style={{ color: 'var(--text-dim)', marginRight: 8 }}>{uhr(e.zeit)}</span>
              <Text text={e.text} bot={e.bot} such={such} folgen={folgen} mehr={e.mehr} zusatz={e.zusatz} /></div>
          ))}
        </div>
      )}
    </span>
  );
}

function Inhalt({ z, such, folgen }) {
  const t = z.text;
  if (z.sammel === 'schwer') return <SchwerkraftSammel z={z} such={such} folgen={folgen} />;
  if (z.stat) return <BotStatistik z={z} />;
  const zm = t.match(ZENSUS);
  if (zm) return <Zensus m={zm} />;
  if (z.quelle === 'geruecht') {
    const sprung = t.match(/ – (über die Fraktionsgrenze|Umschlagplatz)$/);
    return (
      <span>
        <GeruechtArt t={t} />
        <Text text={sprung ? t.slice(0, sprung.index) : t} bot={z.bot} such={such} folgen={folgen} gebiete />
        {sprung && <span style={{ color: '#bc8cff', marginLeft: 6 }}>⇄ {sprung[1]}</span>}
      </span>
    );
  }
  // Reise mit Route: „Ougik (Stufe 17, Teleport) reist von A nach B (1657): r1 → r2 …“ / „X fliegt: r1 → …“ / „X plant neu (…): …“
  const m = z.quelle === 'reise' && t.match(/^(\S+) (?:\(Stufe (\d+), ([^)]+)\) )?(reist von .+? nach .+?|fliegt|plant neu \([^)]*\))(?: \(\d+\))?: (.+)$/);
  if (m && (m[5].includes('→') || /^\[?Ziel/.test(m[5]))) {
    const was = m[4].startsWith('reist') ? m[4].replace('reist von ', '').replace(' nach ', ' → ') : m[4];
    return (
      <span style={{ display: 'inline-flex', flexWrap: 'wrap', gap: 6, alignItems: 'center' }}>
        <Name n={m[1]} folgen={folgen} />{m[2] && <span style={{ color: 'var(--text-dim)' }}>({m[2]})</span>}
        <span style={{ color: 'var(--text-dim)' }}>{was}{m[3] ? ` · ${m[3]}` : ''}</span>
        <Route teile={m[5].split(' → ')} />
      </span>
    );
  }
  return <Text text={t} bot={z.bot} such={such} folgen={folgen} lang={z.quelle === 'handel' && t.length > 200} zusatz={z.zusatz} mehr={z.mehr} />;
}

// SW-562: Weltstart verdichten. Vom „AzerothCore rev. …“ bis „ready…“ (und 90 s Nachlauf der Module) wird alles
// in einen aufklappbaren Block gefaltet – wie die Welt-Konsole im Terminal. Warnungen und Fehler bleiben eigene Zeilen.
const START_ZEILE = /^AzerothCore rev\. .*\(worldserver-daemon\)\s*$/;
const BEREIT_ZEILE = /\(worldserver-daemon\) ready\.\.\.\s*$/;
const LEER_ZEILE = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} [A-Z]+ \[[^\]]+\]\s*$/;
const BANNER_ZEILE = /^[\s█╔╗╚╝║╟╢═─╠╣╦╩╬┌┐└┘│-]+$|^\s*[║╔╚╟╠]|^<Ctrl-C> to stop/;
// … und das Herunterfahren (erste Abschlussmeldung bis zum nächsten Start): Hunderte „hat die Welt verlassen“, DB-Pools
const STOPP_ZEILE = /^\[City Siege\] Module shutdown complete|^\[Ollama Chat\] Dispatcher stopped|^Logging out all bots\.\.\.|^Halting process/;
const NACHLAUF_MS = 90000;
const NACHLAUF_GRUPPEN = new Set(['server', 'ki', 'skripte', 'datenbank', 'bestand', 'ereignis', 'kampf']);
const NACHLAUF_TEXT = /^(?:Aufzüge|Netz|Straßen): |Bot-Zahl\]|Nachricht des Tages|Tagesablauf: Ziel/;   // Startmeldungen anderer Gruppen

// SW-614: in der aufgeklappten Liste Läufe gleichartiger Meldungen (nur Zahlen verschieden, ab 5 Stück) zu einer Zeile falten –
// „Quest 14151 has `RequiredSkillPoints` = 450 …“ ×160, „Skill condition specifies invalid skill value“ ×74. Alle Zeilen im Tooltip.
const VERDICHTEN_AB = 5;
function verdichten(liste) {
  const out = []; let i = 0;
  while (i < liste.length) {
    const art = liste[i].replace(/\d+/g, '#');
    let j = i + 1;
    while (j < liste.length && liste[j].replace(/\d+/g, '#') === art) j++;
    if (j - i >= VERDICHTEN_AB) out.push([liste[i], j - i, liste.slice(i, Math.min(j, i + 400))]);
    else for (let k = i; k < j; k++) out.push([liste[k], 1, null]);
    i = j;
  }
  return out;
}

function Startblock({ z, such }) {
  const [auf, setAuf] = useState(false);
  const stopp = z.art === 'stopp';
  const dauer = z.dauer ? ` nach ${z.dauer}` : '';
  const sek = z.letzte && z.zeit ? Math.round((z.letzte - z.zeit) / 1000) : null;
  const kopf = stopp ? (z.offen ? 'Herunterfahren läuft …' : `Heruntergefahren${sek !== null ? ` in ${sek} s` : ''}`)
    : z.bereit ? `Weltstart: bereit${dauer}` : 'Weltstart läuft …';
  const zusatz = [`${z.zeilen.length.toLocaleString('de-DE')} Meldungen`];
  if (z.abgemeldet) zusatz.push(`${z.abgemeldet.toLocaleString('de-DE')} Charaktere abgemeldet`);
  const warn = z.probleme.filter((p) => p.quelle === 'warnung').reduce((s, p) => s + p.n, 0);
  const fehl = z.probleme.filter((p) => p.quelle === 'fehler').reduce((s, p) => s + p.n, 0);
  if (fehl) zusatz.push(`${fehl} Fehler`);
  if (warn) zusatz.push(`${warn} Warnung${warn === 1 ? '' : 'en'}`);
  if (z.bekannt) zusatz.push(`${z.bekannt.toLocaleString('de-DE')} bekannte Hinweise`);
  if (!stopp && z.offen && z.bereit) zusatz.push('Module laden nach');
  const liste = such ? z.zeilen.filter((t) => t.toLowerCase().includes(such)) : z.zeilen;
  return (
    <span>
      <span style={{ color: stopp ? '#8b949e' : z.bereit ? '#3fb950' : 'var(--gold, #d4a72c)', fontWeight: 600 }}>{stopp ? '⏻ ' : ''}{kopf}</span>
      <span style={{ color: fehl ? '#f85149' : warn ? '#d29922' : 'var(--text-dim)' }}> · {zusatz.join(' · ')}</span>
      <button type="button" className="btn btn-ghost btn-xs" style={{ marginLeft: 8, padding: '0 6px' }} onClick={() => setAuf(!auf)}>
        {auf ? 'zuklappen' : 'Meldungen zeigen'}
      </button>
      {z.probleme.length > 0 && (
        <div style={{ marginTop: 2 }}>
          {z.probleme.map((p) => (
            <div key={p.schluessel} style={{ color: p.quelle === 'fehler' ? '#f85149' : '#d29922' }}>
              {p.quelle === 'fehler' ? '✗' : '!'} {p.text}{p.n > 1 && <span style={{ color: 'var(--text-dim)' }}> ({p.n}×)</span>}
            </div>
          ))}
        </div>
      )}
      {auf && (
        <div style={{ maxHeight: 360, overflow: 'auto', marginTop: 4, padding: '4px 8px', borderLeft: '1px solid var(--border)',
          fontFamily: 'var(--font-mono, ui-monospace, monospace)', fontSize: '0.85em', color: 'var(--text-dim)', whiteSpace: 'pre-wrap' }}>
          {verdichten(liste).map(([t, n, alle], i) => (
            <div key={i} title={n > 1 ? alle.join('\n') : undefined}>{t}{n > 1 && <span style={{ color: '#d4a72c' }}> … und {(n - 1).toLocaleString('de-DE')} weitere dieser Art</span>}</div>
          ))}
        </div>
      )}
    </span>
  );
}

const uhr = (ms) => new Date(ms).toLocaleTimeString('de-DE');
const tag = (ms) => new Date(ms).toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

const Zeile = memo(function Zeile({ z, such, folgen }) {
  const q = Q[z.quelle];
  return (
    <div style={{ display: 'flex', gap: 10, padding: '3px 8px 3px 6px', borderLeft: `3px solid ${q[1]}`, alignItems: 'baseline',
      background: z.quelle === 'fehler' ? 'rgba(248,81,73,.08)' : z.quelle === 'warnung' ? 'rgba(210,153,34,.07)' : 'transparent' }}>
      <span style={{ flex: 'none', width: 64, fontFamily: 'var(--font-mono, ui-monospace, monospace)', fontSize: '0.85em', color: 'var(--text-dim)' }}
        title={z.zeit ? `${tag(z.zeit)}, ${uhr(z.zeit)}` : 'Uhrzeit unbekannt – stand schon vor dem Start der Verwaltung im Log'}>
        {z.zeit ? uhr(z.zeit) : '–'}
      </span>
      <span style={{ flex: 'none', width: 20, textAlign: 'center' }} title={q[0]}>{q[2]}</span>
      <span style={{ minWidth: 0, flex: 1, overflowWrap: 'anywhere' }}>{z.start ? <Startblock z={z} such={such} /> : <Inhalt z={z} such={such} folgen={folgen} />}
        {z.wdh > 1 && (
          <span title={`Dieselbe Meldung ${z.wdh}-mal${z.seit ? ` seit ${uhr(z.seit)}` : ''} – nur die letzte wird gezeigt`}
            style={{ marginLeft: 8, padding: '0 6px', borderRadius: 10, fontSize: '0.8em', whiteSpace: 'nowrap', background: 'rgba(110,118,129,.2)', color: 'var(--text-dim)' }}>
            {z.wdh}×{z.seit ? ` seit ${uhr(z.seit)}` : ''}
          </span>
        )}
      </span>
    </div>
  );
});

function Trenner({ children }) {
  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '10px 12px 4px', color: 'var(--gold, #d4a72c)', fontSize: '0.85em', fontWeight: 600 }}>
      <span style={{ flex: 'none' }}>{children}</span><span style={{ flex: 1, height: 1, background: 'var(--border)' }} />
    </div>
  );
}

function Panel({ titel, serverName, socket, darfBefehle, gross, dienste }) {
  const [zeilen, setZeilen] = useState([]);
  const [laedt, setLaedt] = useState(true);
  const [aus, setAus] = useLocalStorage(`konsole2-aus-${serverName}`, ['status']);
  const [routineAus, setRoutineAus] = useLocalStorage('konsole2-routine', true);
  const [suche, setSuche] = useState('');
  const [bot, setBot] = useState('');
  const [nurProbleme, setNurProbleme] = useState(false);
  const [pause, setPause] = useState(false);
  const [groesse, setGroesse] = useLocalStorage('konsole2-groesse', 14);
  const [befehl, setBefehl] = useState('');
  const [verlauf, setVerlauf] = useState(() => { try { return JSON.parse(sessionStorage.getItem(`cmd-history-${serverName}`)) || []; } catch { return []; } });
  const [vi, setVi] = useState(-1);
  const [sendet, setSendet] = useState(false);
  const [namen, setNamen] = useState(() => new Map());
  const gefragt = useRef(new Set());
  const out = useRef(null); const puffer = useRef([]); const raf = useRef(null); const stand = useRef(null);

  const anhaengen = useCallback((roh, live) => {
    setZeilen((alt) => {
      const neu = alt.slice();
      for (const r of roh) for (const teil0 of String(r).split('\n')) {
        let teil = teil0; let zeit = live ? Date.now() : null;
        const zm = teil.match(/^\u0001(\d+)\u0001/);
        if (zm) { zeit = Number(zm[1]); teil = teil.slice(zm[0].length); }
        if (!teil.trim()) continue;
        const roh2 = teil.replace(/\x1b\[[0-9;]*m/g, '');
        const vorher = neu[neu.length - 1];
        const kern = roh2.replace(PRAEFIX, '');
        // Bot-Statistik („Random Bots Stats: 803 online“, dann „Bots level:“ + eingerückte Zeilen …) in die Kopfzeile falten
        if (vorher && vorher.stat && (/^Bots [a-z ]+:$/.test(kern) || /^\s{2,}\S/.test(kern))) {
          const st = { ...vorher.stat };
          if (/^Bots /.test(kern)) { st._akt = kern.slice(5, -1); st[st._akt] = []; } else if (st._akt) st[st._akt] = [...st[st._akt], kern.trim()];
          neu[neu.length - 1] = { ...vorher, stat: st };
          continue;
        }
        // Welttakt ohne Kopfzeile davor: „Last 500 diffs summary:“ wird selbst zur Kopfzeile, „|- …“ hängt sich an
        const dm = !(vorher && vorher.takt) && kern.match(/^Last (\d+) diffs summary:?\s*$/);
        if (dm) { neu.push({ quelle: 'server', text: `Welttakt der letzten ${dm[1]} Durchläufe (ms)`, takt: true, zeit, n: (vorher ? vorher.n : 0) + 1 }); continue; }
        // Fortsetzungen („Last 500 diffs summary:“, „|- Mean: …“, eingerückte Blöcke) an die Zeile davor hängen
        if (vorher && (/^\s*\|-/.test(kern) || /^\s{2,}\S/.test(kern) || (vorher.takt && /^Last \d+ diffs summary/.test(kern)))) {
          let s = kern.replace(/^\s*\|-\s*/, '').trim().replace(/^(\d+) more accounts needed\.?$/, 'rechnerisch $1 Bot-Konten zu wenig');
          if (vorher.takt) { if (/^Last \d+ diffs/.test(s)) continue; for (const [re, ers] of TAKT) s = s.replace(re, ers); }
          neu[neu.length - 1] = { ...vorher, zusatz: [...(vorher.zusatz || []), s] };
          continue;
        }
        if (LEER_ZEILE.test(roh2)) continue;                     // Trenner des Kerns („… INFO [server.loading] “ ohne Text)
        const z = einordnen(teil, zeit);
        if (!z.text.trim()) continue;
        const nr = (vorher ? vorher.n : 0) + 1;
        let bi = -1;
        for (let i = neu.length - 1; i >= 0 && i >= neu.length - 400; i--) if (neu[i].start) { if (neu[i].offen) bi = i; break; }
        const neuerBlock = START_ZEILE.test(z.text) ? 'start'
          : STOPP_ZEILE.test(z.text) && !(bi >= 0 && (neu[bi].art === 'stopp' || !neu[bi].bereit)) ? 'stopp' : null;
        if (neuerBlock) {                                       // Weltstart/Herunterfahren: offenen Block schließen, neuen öffnen
          if (bi >= 0) neu[bi] = { ...neu[bi], offen: false };
          neu.push({ quelle: 'server', start: true, art: neuerBlock, offen: true, bereit: false, text: neuerBlock === 'stopp' ? 'Herunterfahren' : 'Weltstart',
            zeit, letzte: zeit, zeilen: neuerBlock === 'stopp' ? [z.text] : [], probleme: [], bekannt: 0, abgemeldet: 0, n: nr });
          continue;
        }
        if (bi >= 0) {
          const b = neu[bi];
          const t = zeit || Date.now();
          const nachlaufVorbei = b.art !== 'stopp' && b.bereit && (t - b.bereitZeit > NACHLAUF_MS || (!NACHLAUF_GRUPPEN.has(z.quelle) && !NACHLAUF_TEXT.test(z.text)));
          if (nachlaufVorbei) neu[bi] = { ...b, offen: false };
          else if (BANNER_ZEILE.test(z.text)) continue;
          else {
            const nb = { ...b, zeilen: [...b.zeilen, z.text], letzte: t };
            if (b.art === 'stopp' && /hat die Welt verlassen/.test(z.text)) nb.abgemeldet++;
            if (z.quelle === 'warnung' || z.quelle === 'fehler') {   // im Block sammeln: bekannte nur zählen, gleiche bündeln
              if (BEKANNT.some((re) => re.test(z.orig) || re.test(z.text))) nb.bekannt++;   // Muster sind englisch (Originaltext)
              else {
                const schluessel = `${z.quelle}|${z.text.replace(/\d+/g, '#')}`;
                const i = nb.probleme.findIndex((p) => p.schluessel === schluessel);
                if (i >= 0) nb.probleme = nb.probleme.map((p, k) => (k === i ? { ...p, n: p.n + 1 } : p));
                else if (nb.probleme.length < 60) nb.probleme = [...nb.probleme, { schluessel, quelle: z.quelle, text: z.text, n: 1 }];
              }
              if (nb.quelle !== 'fehler' && nb.probleme.length) nb.quelle = nb.probleme.some((p) => p.quelle === 'fehler') ? 'fehler' : 'warnung';
            }
            if (BEREIT_ZEILE.test(z.text)) { nb.bereit = true; nb.bereitZeit = t; }
            const di = z.text.match(/World Initialized In (.+)$/);
            if (di) nb.dauer = di[1].replace(/ Minutes?/, ' min').replace(/ Seconds?/, ' s');
            neu[bi] = nb;
            continue;
          }
        } else if (BANNER_ZEILE.test(z.text)) continue;
        // SW-614: Schwerkraft-Fälle binnen 5 min zu einer Sammelzeile bündeln; sie wandert mit jedem Fall nach unten
        if (z.schwer) {
          const t = zeit || Date.now();
          const ereignis = { ...z.schwer, zeit: t, text: z.text, bot: z.bot, mehr: z.mehr, zusatz: z.zusatz };
          let si = -1;
          for (let i = neu.length - 1; i >= 0 && i >= neu.length - 400; i--) {
            if (neu[i].sammel === 'schwer') { if (t - neu[i].seit <= SAMMEL_MS) si = i; break; }
          }
          const alt = si >= 0 ? neu[si] : null;
          if (alt) neu.splice(si, 1);
          const ereignisse = [...(alt ? alt.ereignisse : []), ereignis].slice(-300);
          const anzahl = (alt ? alt.anzahl : 0) + 1;
          neu.push({ quelle: z.quelle, routine: true, sammel: 'schwer', ereignisse, anzahl, seit: alt ? alt.seit : t, zeit: t, n: nr,
            bot: anzahl === 1 ? z.bot : null, text: `Schwerkraft: ${[...new Set(ereignisse.map((e) => e.name))].join(', ')}` });
          continue;
        }
        // Wiederholte Fehler/Warnungen/Servermeldungen (gleicher Text binnen 15 min) falten: alte Zeile weg, neue zählt mit
        if (WDH_QUELLEN.has(z.quelle)) {
          const t = zeit || Date.now();
          let wi = -1;
          for (let i = neu.length - 1; i >= 0 && i >= neu.length - 400; i--) {
            const a = neu[i];
            if (a.zeit && t - a.zeit > WDH_MS) break;
            if (!a.start && a.quelle === z.quelle && a.text === z.text) { wi = i; break; }
          }
          if (wi >= 0) {
            const a = neu[wi];
            neu.splice(wi, 1);
            neu.push({ ...z, n: nr, wdh: (a.wdh || 1) + 1, seit: a.seit || a.zeit });
            continue;
          }
        }
        neu.push({ ...z, n: nr });
      }
      return neu.length > 3000 ? neu.slice(-3000) : neu;
    });
  }, []);
  useEffect(() => {
    Promise.race([tabelleLaden(), new Promise((r) => setTimeout(r, 2000))])
      .then(() => api.getServerLogs(serverName)).then((d) => anhaengen(d.logs || [], false)).catch(() => {}).finally(() => setLaedt(false));
  }, [serverName, anhaengen]);
  useEffect(() => {
    if (!socket) return undefined;
    socket.emit('subscribe', serverName);
    const h = ({ server, line }) => {
      if (server !== serverName) return;
      puffer.current.push(line);
      if (!raf.current) raf.current = requestAnimationFrame(() => { raf.current = null; const b = puffer.current; puffer.current = []; anhaengen(b, true); });
    };
    socket.on('console-line', h);
    return () => { socket.off('console-line', h); socket.emit('unsubscribe', serverName); if (raf.current) cancelAnimationFrame(raf.current); };
  }, [socket, serverName, anhaengen]);

  // Gegenstandsnamen nachschlagen (deutsch + Wissens-DB), gebündelt höchstens alle 2 s
  useEffect(() => {
    const t = setTimeout(() => {
      const offen = new Set();
      for (const z of zeilen.slice(-1500)) {
        if (z.quelle !== 'handel') continue;
        for (const m of z.text.matchAll(new RegExp(WARE.source, 'g'))) if (!gefragt.current.has(m[2])) offen.add(m[2]);
      }
      if (!offen.size) return;
      const liste = [...offen].slice(0, 80);
      liste.forEach((n) => gefragt.current.add(n));
      api.konsoleNamen(liste).then((r) => setNamen((alt) => {
        const neu = new Map(alt);
        for (const [en, x] of Object.entries(r.namen || {})) if (x) neu.set(en, x);
        return neu;
      })).catch(() => liste.forEach((n) => gefragt.current.delete(n)));
    }, 2000);
    return () => clearTimeout(t);
  }, [zeilen]);

  const zaehl = useMemo(() => { const c = { routine: 0 }; for (const z of zeilen) { c[z.quelle] = (c[z.quelle] || 0) + 1; if (z.routine) c.routine++; } return c; }, [zeilen]);
  const such = suche.trim().toLowerCase();
  const sichtbar = useMemo(() => zeilen.filter((z) => {
    if (bot) return z.bot === bot || z.text.includes(bot);
    if (nurProbleme) return z.quelle === 'fehler' || z.quelle === 'warnung';
    if (aus.includes(z.quelle)) return false;
    if (routineAus && z.routine) return false;
    if (!such) return true;
    if (z.start) return z.zeilen.some((t) => t.toLowerCase().includes(such));
    if (z.text.toLowerCase().includes(such)) return true;
    for (const [en, x] of namen) if (x.de.toLowerCase().includes(such) && z.text.includes(en)) return true;
    return false;
  }), [zeilen, aus, nurProbleme, such, bot, routineAus, namen]);
  if (!pause) stand.current = null; else if (!stand.current) stand.current = sichtbar;
  const zeige = (pause ? stand.current : sichtbar).slice(-1200);
  useEffect(() => { if (!pause && out.current) out.current.scrollTop = out.current.scrollHeight; }, [zeige, pause]);

  const senden = async (cmd) => {
    const c = (cmd ?? befehl).trim();
    if (!c) return;
    setVerlauf((v) => { const n = [c, ...v.filter((x) => x !== c).slice(0, 49)]; sessionStorage.setItem(`cmd-history-${serverName}`, JSON.stringify(n)); return n; });
    setVi(-1); setBefehl(''); setSendet(true);
    try {   // „> befehl“ und die Antwort schreibt der Agent selbst ins Log
      const r = await api.sendCommand(c, serverName);
      if (!r.success) anhaengen([`[Dashboard] Fehler: ${r.error}`], true);
    } catch (e) { anhaengen([`[Dashboard] Fehler: ${e.message}`], true); } finally { setSendet(false); }
  };
  const taste = (e) => {
    if (e.key === 'ArrowUp') { e.preventDefault(); const n = Math.min(vi + 1, verlauf.length - 1); setVi(n); if (verlauf[n] !== undefined) setBefehl(verlauf[n]); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); const n = vi - 1; if (n < 0) { setVi(-1); setBefehl(''); } else { setVi(n); setBefehl(verlauf[n]); } }
  };
  const umschalten = (id) => setAus(aus.includes(id) ? aus.filter((x) => x !== id) : [...aus, id]);
  const chip = (an, farbe) => ({ fontSize: 12, padding: '2px 9px', borderRadius: 12, cursor: 'pointer', background: an ? 'rgba(255,255,255,.04)' : 'transparent',
    border: `1px solid ${an ? farbe : 'var(--border)'}`, color: an ? 'var(--text)' : 'var(--text-dim)', opacity: an ? 1 : 0.6 });

  // Zeilen mit Trennern: Datum, wenn der Tag wechselt; „ohne Uhrzeit“ für Zeilen von vor dem Start der Verwaltung
  const ausgabe = [];
  let letzterTag = null; let ohne = false;
  for (const z of zeige) {
    if (!z.zeit && !ohne) { ausgabe.push(<Trenner key={`o${z.n}`}>Ältere Zeilen – Uhrzeit unbekannt (standen schon vor dem Start der Verwaltung im Log)</Trenner>); ohne = true; }
    if (z.zeit) {
      const d = new Date(z.zeit).toDateString();
      if (d !== letzterTag) { ausgabe.push(<Trenner key={`d${z.n}`}>{tag(z.zeit)}</Trenner>); letzterTag = d; }
    }
    ausgabe.push(<Zeile key={z.n} z={z} such={such} folgen={setBot} />);
  }

  return (
    <div className="console-panel" style={{ display: 'flex', flexDirection: 'column', minHeight: gross ? 'calc(100vh - 170px)' : 360 }}>
      <div className="console-header" style={{ flexWrap: 'wrap', gap: 8 }}>
        <span className="console-title">{titel}</span>
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center', marginLeft: 'auto' }}>
          <input value={suche} onChange={(e) => setSuche(e.target.value)} placeholder="Suchen …" style={{ width: 170, padding: '3px 8px', fontSize: 12 }} />
          <button className={`btn btn-xs ${routineAus ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setRoutineAus(!routineAus)} title="Gelandet, am Ziel, wartet, an Bord, steigt ein/aus, wartet auf Arena …">
            {routineAus ? `Routine ausgeblendet (${zaehl.routine})` : 'Routine zeigen'}
          </button>
          <button className={`btn btn-xs ${nurProbleme ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setNurProbleme(!nurProbleme)}>
            ❗ Fehler & Warnungen ({(zaehl.fehler || 0) + (zaehl.warnung || 0)})
          </button>
          <button className={`btn btn-xs ${pause ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setPause(!pause)}>{pause ? '▶ Weiter' : '⏸ Anhalten'}</button>
          <button className="btn btn-ghost btn-xs" onClick={() => setGroesse(groesse >= 16 ? 12 : groesse + 1)} title="Schriftgröße">A {groesse}</button>
          <button className="btn btn-ghost btn-xs" onClick={() => setZeilen([])}>Leeren</button>
        </div>
      </div>
      {!nurProbleme && !bot && (
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', padding: '8px 12px', borderBottom: '1px solid var(--border)' }}>
          {Object.entries(Q).filter(([id]) => id !== 'fehler' && id !== 'warnung' && (dienste ? DIENST_GRUPPEN.has(id) || id === 'server' : !DIENST_GRUPPEN.has(id))).map(([id, [n, farbe, sym]]) => (
            <button key={id} type="button" onClick={() => umschalten(id)} style={chip(!aus.includes(id), farbe)}>
              <span style={{ display: 'inline-block', width: 8, height: 8, borderRadius: 4, background: farbe, marginRight: 6, opacity: aus.includes(id) ? 0.3 : 1 }} />
              {sym} {n} <span style={{ color: 'var(--text-dim)' }}>{zaehl[id] || 0}</span>
            </button>
          ))}
        </div>
      )}
      {bot && (
        <div style={{ padding: '8px 12px', borderBottom: '1px solid var(--border)', fontSize: 13, display: 'flex', gap: 8, alignItems: 'center' }}>
          Nur <strong>{bot}</strong> – {sichtbar.length} Zeilen <button className="btn btn-ghost btn-xs" onClick={() => setBot('')}>✕ alle zeigen</button>
        </div>
      )}
      <Namen.Provider value={namen}>
        <div ref={out} className="console-output" style={{ flex: 1, fontSize: groesse, lineHeight: 1.5, fontFamily: 'var(--font-sans, system-ui, sans-serif)', padding: '6px 0' }}>
          {laedt ? <span className="console-loading">Lade Log …</span> : zeige.length === 0
            ? <div style={{ padding: 12, color: 'var(--text-dim)' }}>Keine Zeilen{such ? ` mit „${suche}“` : ''} in dieser Auswahl.</div>
            : ausgabe}
        </div>
      </Namen.Provider>
      {pause && <div style={{ fontSize: 12, padding: '4px 12px', color: 'var(--warn, #d29922)' }}>Angehalten – {sichtbar.length - (stand.current || []).length} neue Zeilen warten.</div>}
      {darfBefehle && (
        <form onSubmit={(e) => { e.preventDefault(); senden(); }} className="console-input-row" style={{ flexWrap: 'wrap' }}>
          <span className="prompt">&gt;</span>
          <input className="console-input" value={befehl} onChange={(e) => setBefehl(e.target.value)} onKeyDown={taste}
            placeholder="GM-Befehl, z. B. .server info (↑↓ Verlauf)" disabled={sendet} autoComplete="off" spellCheck={false} />
          <button type="submit" className="btn btn-primary btn-sm" disabled={sendet}>Senden</button>
          <div style={{ display: 'flex', gap: 6, width: '100%', paddingLeft: 18, marginTop: 4, flexWrap: 'wrap' }}>
            {['.server info', '.kapitel', 'event activelist'].map((c) => (
              <button key={c} type="button" className="btn btn-ghost btn-xs" onClick={() => senden(c)} disabled={sendet}>{c}</button>
            ))}
          </div>
        </form>
      )}
    </div>
  );
}

export default function ConsolePage() {
  const { auth } = useAuth();
  const socket = useSocket();
  const { worldservers } = useServerStatus();
  const welten = worldservers.length ? worldservers : [{ id: 'worldserver', name: 'Welt' }];
  const [mitAuth, setMitAuth] = useLocalStorage('konsole-anmeldeserver', false);
  const [mitDiensten, setMitDiensten] = useLocalStorage('konsole-dienste', false);
  return (
    <div className="page console-page">
      <div className="page-header" style={{ marginBottom: 8 }}>
        <div>
          <h2 className="page-title">Konsole</h2>
          <p className="page-sub">Was in der Welt passiert – lesbar aufbereitet. Namen anklicken für Charakter-Infos oder um nur diesen Bot zu verfolgen; Gegenstände führen in die Wissens-DB. Befehle laufen über SOAP und werden protokolliert.</p>
        </div>
        <div style={{ display: 'flex', gap: 8, flex: 'none' }}>
          <button className={`btn btn-sm ${mitDiensten ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setMitDiensten(!mitDiensten)}
            title="WordPress, Web, KI-Weiche, Weltwächter, Nachtneustart, MySQL … – gesammelt vom OpenTelemetry-Sammler">
            {mitDiensten ? 'Dienste ausblenden' : 'Dienste einblenden'}
          </button>
          <button className={`btn btn-sm ${mitAuth ? 'btn-primary' : 'btn-ghost'}`} onClick={() => setMitAuth(!mitAuth)}>
            {mitAuth ? 'Anmeldeserver ausblenden' : 'Anmeldeserver einblenden'}
          </button>
        </div>
      </div>
      {welten.map((w) => (
        <Panel key={w.id} titel={welten.length > 1 ? w.name : 'Welt'} serverName={w.id} socket={socket} darfBefehle={auth.gmlevel >= 2} gross={!mitAuth && !mitDiensten} />
      ))}
      {mitDiensten && <div style={{ marginTop: 16 }}><Panel titel="Dienste" serverName="dienste" socket={socket} darfBefehle={false} dienste /></div>}
      {mitAuth && <div style={{ marginTop: 16 }}><Panel titel="Anmeldeserver" serverName="authserver" socket={socket} darfBefehle={false} /></div>}
    </div>
  );
}
