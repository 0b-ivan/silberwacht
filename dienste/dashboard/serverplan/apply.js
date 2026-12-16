// Silberwacht-Anpassungen an Kitzunu/Dashboard (läuft im Docker-Build, bricht ab, wenn sich die Stellen ändern):
//   - Seite "Neustart-Plan" (routes/serverplan.js): Nachtneustart, Wartung, feste Zeitpläne – ausgeführt auf dem Host
//     von werkzeuge/sw-nachtneustart.sh
//   - Seite "Sicherungen" (routes/sicherungen.js): Tabula rasa und nächtliche Sicherung – ausgeführt auf dem Host von
//     werkzeuge/sw-tabularasa.sh (Auftragsordner wie bei der Website)
//   - Seite "Nachtspuk" (routes/spuk.js): AzerothGhost-Testsuite jede Nacht als Weltereignis – ausgeführt auf dem Host
//     von e2e/tools/spuk-nacht.sh (Auswahl, Start, Ergebnisse über Tabellen sw_spuk_*)
//   - Seite "Erweiterungswechsel" (routes/erweiterung.js): Fahrplan Classic → TBC → WotLK, Plan/Termin/Ankündigungen/
//     Invasion/Sonderausgabe/Sicherung/Umstellung – Oberfläche für dienste/cms/features/erweiterung.php (REST mit Schlüssel)
//   - Seite "Weltereignisse" (routes/ereignisse.js): game_event mit Zustand und Termin, Start/Stopp, Ahn'Qiraj,
//     Sonnenwind, Geißel-Invasion und Arena-Saison – Befehle per SOAP an den Worldserver
//   - hinter Caddy: trust proxy (echte Client-IP für Login-Sperre, Audit-Log, Sitzungen)
//   - CPU-/Speicher-Alerts erst nach 5 Minuten am Stück und höchstens einmal pro Stunde (statt bei jedem Messwert)
//   - Welt offline: sauberes Herunterfahren/Neustart (acore_auth.uptime.ShutdownType) ist kein „Absturz“
//   - Seite "Website-Wartung" (routes/wartung.js) – Wartungsmodus für Besucher, CMS anhalten/starten
//     über den Auftragsläufer (werkzeuge/sw-tabularasa.sh → werkzeuge/sw-wartung.sh)
//   - Menü auf Deutsch und neu gegliedert (Betrieb, Sicherungen & Daten, Welt & Fahrplan, Kommunikation, Bots & Tests, …):
//     eigene Seite "Website-Wartung", "Feste Zeitpläne" als Reiter im Neustart-Plan (/scheduled ohne Menüeintrag)
//   - Seite "Client-Berichte" (routes/clientberichte.js, SW-216): Logs/Abstürze/Systeme der Spiel-Clients aus WordPress
//   - Docker-Betrieb: Texte auf "Servers", kein "Restart Frontend", Tickets nur noch auf der Website (/tickets/)
//   - Einstellungen ohne Abschnitt "Environment (.env)" (SW-218): die Werte setzt compose.yaml; Upstream las nur eine
//     .env im Container (leer → Windows-Platzhalter) und schrieb sie sofort in process.env (ALLOWED_IPS sperrte aus)
const fs = require('fs');
const path = require('path');
const root = process.argv[2];

function patch(file, edits) {
  const p = path.join(root, file);
  let s = fs.readFileSync(p, 'utf8');
  for (const [anchor, insert, where] of edits) {
    if (anchor instanceof RegExp) {
      if (!anchor.test(s)) throw new Error(`${file}: Stelle nicht gefunden: ${anchor}`);
      s = s.replace(anchor, insert);
      continue;
    }
    if (!s.includes(anchor)) throw new Error(`${file}: Stelle nicht gefunden: ${anchor}`);
    s = s.replace(anchor, where === 'before' ? insert + anchor : where === 'replace' ? insert : anchor + insert);
  }
  fs.writeFileSync(p, s);
}

// ---------------------------------------------------------------- Backend
// SW-218: .env-Editor im Docker-Betrieb sperren – Werte kommen aus compose.yaml, ein Eintrag bei ALLOWED_IPS oder
// FRONTEND_URL hätte sofort gegolten und die Verwaltung hinter Caddy ausgesperrt
patch('backend/server.js', [
  ["app.use('/api/env-settings',   authenticateToken, envSettingsRoutes);",
    "app.use('/api/env-settings',   authenticateToken, (req, res) => res.status(403).json({ error: 'Im Docker-Betrieb kommen diese Einstellungen aus compose.yaml.' }));", 'replace'],
]);
patch('frontend/src/components/SettingsPage.jsx', [
  ["Promise.all([api.getSettings(), api.getEnvSettings()])\n      .then(([s, e]) => { setValues(s); setEnvValues(e); setLoading(false); })",
    "api.getSettings()\n      .then((s) => { setValues(s); setLoading(false); })", 'replace'],
  [/<button\n\s*className="btn btn-secondary btn-sm"\n\s*onClick=\{handleEnvSave\}[\s\S]*?<\/button>\n\s*/, ''],
  [/\n      <div className="settings-section-title" style=\{\{ marginTop: 24, marginBottom: 12 \}\}>\n        Environment \(\.env\)[\s\S]*?\n      \}\)\}\n(?=    <\/div>\n  \);\n\}\s*$)/, '\n'],
]);

patch('backend/server.js', [
  ["const scheduledTasksRoutes   = require('./routes/scheduledTasks');",
    "\nconst serverplanRoutes       = require('./routes/serverplan');\nconst sicherungenRoutes      = require('./routes/sicherungen');\nconst spukRoutes             = require('./routes/spuk');\nconst ereignisseRoutes       = require('./routes/ereignisse');\nconst erweiterungRoutes      = require('./routes/erweiterung');\nconst wartungRoutes          = require('./routes/wartung');\nconst botwirtschaftRoutes    = require('./routes/botwirtschaft');\nconst clientberichteRoutes   = require('./routes/clientberichte');\nconst schalterRoutes         = require('./routes/schalter');"],
  ["app.use('/api/scheduled-tasks', authenticateToken, scheduledTasksRoutes);",
    "\napp.use('/api/serverplan',      authenticateToken, serverplanRoutes);\napp.use('/api/sicherungen',     authenticateToken, sicherungenRoutes);\napp.use('/api/spuk',            authenticateToken, spukRoutes);\napp.use('/api/ereignisse',      authenticateToken, ereignisseRoutes);\napp.use('/api/erweiterung',     authenticateToken, erweiterungRoutes);\napp.use('/api/wartung',         authenticateToken, wartungRoutes);\napp.use('/api/botwirtschaft',   authenticateToken, botwirtschaftRoutes);\napp.use('/api/clientberichte',  authenticateToken, clientberichteRoutes);\napp.use('/api/schalter',        authenticateToken, schalterRoutes);"],
  // Caddy (und davor der Hetzner-Caddy) setzen X-Forwarded-For; private Adressen sind unsere Proxys
  ["app.use(cors({ origin: dynamicOrigin }));", "app.set('trust proxy', 'loopback, uniquelocal');\n", 'before'],
  // Absturz oder sauberes Ende? Der worldserver trägt beim Herunterfahren ShutdownType ein (1 aus, 2 Neustart, 3 Fehler)
  ["// ── Discord alerts ────────────────────────────────────────────────────────────", `// ── Silberwacht: geplantes Ende erkennen, Alerts entprellen ─────────────────────
async function swGeplant(server) {
  if (server === 'authserver') return null;
  await new Promise((r) => setTimeout(r, 15000));   // ShutdownType steht erst kurz nach dem Schließen des Ports
  try {
    const { dashPool } = require('./db');
    const [[u]] = await dashPool.query(\`SELECT ShutdownType AS t FROM \\\`\${process.env.AUTH_DB || 'acore_auth'}\\\`.uptime ORDER BY starttime DESC LIMIT 1\`);
    const t = u ? Number(u.t) : 0;
    if (t === 1) return { typ: t, titel: 'heruntergefahren', text: 'Sauber heruntergefahren (geplant, Wartung oder Neustart-Plan).' };
    if (t === 2) return { typ: t, titel: 'wird neu gestartet', text: 'Sauberer Neustart (geplant oder Neustart-Plan).' };
  } catch { /* unbekannt → wie Absturz behandeln */ }
  return null;
}
const swBreach = {};
function swDauer(key, breached) {   // true nur nach 5 min am Stück über der Grenze, dann höchstens 1× pro Stunde
  const now = Date.now();
  const st = swBreach[key] || (swBreach[key] = { since: null, last: 0 });
  if (!breached) { st.since = null; return false; }
  if (st.since === null) st.since = now;
  if (now - st.since < 5 * 60000 || now - st.last < 60 * 60000) return false;
  st.last = now;
  return true;
}

`, 'before'],
  [`      discord.sendServerCrash(server).catch(() => {});
      alertLogger.log('server_crash', 'critical', \`\${label} went offline\`, \`\${label} stopped or crashed unexpectedly.\`, { server });`,
  `      swGeplant(server).then((g) => {
        if (g) {
          alertLogger.log('server_stop', 'info', \`\${label} \${g.titel}\`, g.text, { server, shutdownType: g.typ });
        } else {
          discord.sendServerCrash(server).catch(() => {});
          alertLogger.log('server_crash', 'critical', \`\${label} went offline\`, \`\${label} stopped or crashed unexpectedly.\`, { server });
        }
      });`, 'replace'],
  ['if (t.cpu && cpu >= t.cpu) {', 'if (t.cpu && swDauer(\'cpu\', cpu >= t.cpu)) {', 'replace'],
  ['if (t.memory && memory >= t.memory) {', 'if (t.memory && swDauer(\'memory\', memory >= t.memory)) {', 'replace'],
  ["`CPU usage reached ${cpu}% (threshold: ${t.cpu}%).`", "`CPU usage at ${cpu}%, above ${t.cpu}% for 5+ minutes.`", 'replace'],
  ["`Memory usage reached ${memory}% (threshold: ${t.memory}%).`", "`Memory usage at ${memory}%, above ${t.memory}% for 5+ minutes.`", 'replace'],
]);

// IP-Sperre wie vor "trust proxy": entscheidet nach der Verbindungsadresse (Caddy, privat). req.ip ist jetzt die echte
// Client-IP (für Audit-Log und Login-Sperre) – damit würde die Sperre jeden Zugriff von außen ablehnen.
patch('backend/middleware/ipAllowlist.js', [
  ["const ip = req.ip || req.socket?.remoteAddress || '';", "const ip = req.socket?.remoteAddress || req.ip || '';", 'replace'],
]);

// ---------------------------------------------------------------- Frontend
patch('frontend/src/components/Layout.jsx', [
  ["import ScheduledTasksPage from './ScheduledTasksPage.jsx';",
    "\nimport ServerPlanPage from './ServerPlanPage.jsx';\nimport SicherungenPage from './SicherungenPage.jsx';\nimport SpukPage from './SpukPage.jsx';\nimport EreignissePage from './EreignissePage.jsx';\nimport ErweiterungPage from './ErweiterungPage.jsx';\nimport BotWirtschaftPage from './BotWirtschaftPage.jsx';\nimport ClientberichtePage from './ClientberichtePage.jsx';\nimport SchalterPage from './SchalterPage.jsx';\nimport { WebsiteWartungPage } from './WebsiteWartung.jsx';"],
  ["        {page === 'scheduled'     && <ScheduledTasksPage />}",
    "\n        {page === 'serverplan'    && <ServerPlanPage />}\n        {page === 'sicherungen'   && <SicherungenPage />}\n        {page === 'spuk'          && <SpukPage />}\n        {page === 'ereignisse'    && <EreignissePage />}\n        {page === 'erweiterung'   && <ErweiterungPage />}\n        {page === 'botwirtschaft' && <BotWirtschaftPage />}\n        {page === 'clientberichte' && <ClientberichtePage />}\n        {page === 'schalter'      && <SchalterPage />}\n        {page === 'website-wartung' && <WebsiteWartungPage />}"],
]);
patch('frontend/src/api.js', [
  ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),", [
    "  getServerplan:            ()      => request('GET',    '/api/serverplan'),",
    "  updateServerplanNacht:    (data)  => request('PUT',    '/api/serverplan/nacht', data),",
    "  serverplanAussetzen:      (an)    => request('POST',   '/api/serverplan/aussetzen', { an }),",
    "  createServerplanAuftrag:  (data)  => request('POST',   '/api/serverplan/auftrag', data),",
    "  cancelServerplanAuftrag:  (id)    => request('DELETE', `/api/serverplan/auftrag/${id}`),",
    "  getSicherungen:           ()      => request('GET',    '/api/sicherungen'),",
    "  createSicherungAuftrag:   (data)  => request('POST',   '/api/sicherungen/auftrag', data),",
    "  updateSicherungNacht:     (data)  => request('PUT',    '/api/sicherungen/nacht', data),",
    "  werkzustandFreischalten:  (an)    => request('POST',   '/api/sicherungen/werkzustand/freischalten', { an }),",
    "  werkzustandStarten:       (data)  => request('POST',   '/api/sicherungen/werkzustand', data),",
    "  werkzustandAbbrechen:     ()      => request('POST',   '/api/sicherungen/werkzustand/abbrechen', {}),",
    "  getSpuk:                  ()      => request('GET',    '/api/spuk'),",
    "  getSpukLauf:              (id)    => request('GET',    `/api/spuk/lauf/${id}`),",
    "  updateSpukEinstellungen:  (data)  => request('PUT',    '/api/spuk/einstellungen', data),",
    "  updateSpukTests:          (namen, an) => request('PUT', '/api/spuk/tests', { namen, an }),",
    "  spukStart:                (nur)   => request('POST',   '/api/spuk/start', { nur }),",
    "  spukAbbrechen:            ()      => request('POST',   '/api/spuk/abbrechen', {}),",
    "  getSpukQuests:            (p)     => request('GET',    `/api/spuk/quests?${new URLSearchParams(p)}`),",
    "  getSpukUebersicht:        ()      => request('GET',    '/api/spuk/uebersicht'),",
    "  setSpukFundstelle:        (schluessel, stufe) => request('PUT', '/api/spuk/fundstelle', { schluessel, stufe }),",
    "  getEreignisse:            ()      => request('GET',    '/api/ereignisse'),",
    "  getEreignis:              (id)    => request('GET',    `/api/ereignisse/${id}`),",
    "  ereignisAktion:           (aktion, wert) => request('POST', '/api/ereignisse/aktion', { aktion, wert }),",
    "  getErweiterung:           ()      => request('GET',    '/api/erweiterung'),",
    "  erweiterungAktion:        (data)  => request('POST',   '/api/erweiterung/aktion', data),",
    "  getWartung:               ()      => request('GET',    '/api/wartung'),",
    "  wartungAktion:            (data)  => request('POST',   '/api/wartung/aktion', data),",
    "  getBotWirtschaft:         ()      => request('GET',    '/api/botwirtschaft'),",
    "  setBotWirtschaft:         (data)  => request('PUT',    '/api/botwirtschaft', data),",
    "  getSchalter:              ()      => request('GET',    '/api/schalter'),",
    "  setSchalter:              (data)  => request('PUT',    '/api/schalter', data),",
    "  setBaumeister:            (data)  => request('POST',   '/api/schalter/baumeister', data),",
    "  getWebsiteSchalter:       ()      => request('GET',    '/api/schalter/website'),",
    "  setWebsiteSchalter:       (data)  => request('POST',   '/api/schalter/website', data),",
    "  getClientberichte:        (tage)  => request('GET',    `/api/clientberichte?tage=${tage || 30}`),",
    "  getClientbericht:         (id)    => request('GET',    `/api/clientberichte/bericht/${id}`),",
    "  clientberichtKi:          (data)  => request('POST',   '/api/clientberichte/ki', data),",
    "  clientberichtGruppe:      (data)  => request('POST',   '/api/clientberichte/gruppe', data),",
    "  clientberichtOrt:         (data)  => request('POST',   '/api/clientberichte/ort', data),",
    "  clientberichtTicket:      (s)     => request('POST',   '/api/clientberichte/ticket', { schluessel: s }),",
    "  clientberichtAuto:        (an)    => request('POST',   '/api/clientberichte/auto', { an }),",
    "  clientberichtServer:      (konto, zeit) => request('GET', `/api/clientberichte/server?${new URLSearchParams({ konto, zeit })}`),",
    ''].join('\n'), 'before'],
]);
patch('frontend/src/components/ServersPage.jsx', [
  ['        Servers are started as child processes of this dashboard. Configure paths in <code>.env</code>.',
    '        Auth- und Worldserver laufen als Docker-Container. „Neu starten“ fährt die Welt sauber herunter, Docker startet sie sofort wieder.\n'
    + '        Wirklich anhalten, Wartung zu einem Zeitpunkt und den Nachtneustart gibt es unter <strong>Neustart-Plan</strong>,\n'
    + '        den Wartungsmodus der Website unter <strong>Website-Wartung</strong>.', 'replace'],
  [/(<button className="btn btn-danger" onClick=\{\(\) => onStop\(name\)\} disabled=\{busy\}>\s*)Stop Server/, '$1Neu starten'],
  [/<label className="autorestart-toggle">[\s\S]*?<span>Auto-restart on crash<\/span>\s*<\/label>/,
    '<div className="td-muted" style={{ fontSize: 12 }}>Nach Absturz: startet immer neu (Docker)</div>'],
]);
patch('frontend/src/components/DashboardManagePage.jsx', [
  [/\n\s*<ManageCard\s+title="Restart Frontend"[\s\S]*?\n      \/>\n/, '\n'],
]);

// ---------------------------------------------------------------- Nachtspuk-Geister nicht mitzählen
// Testkonten des Nachtspuks heißen SPUK + 10 Hex (e2e/internal/gu/spuk.go): weder in "online", noch in der Analytics-Kurve
const OHNE_SPUK = "SELECT COUNT(*) AS count FROM characters WHERE online = 1 AND account NOT IN (SELECT id FROM ${process.env.AUTH_DB || 'acore_auth'}.account WHERE username REGEXP '^SPUK[0-9A-F]{10}$' OR username LIKE 'RNDBOT%')";   // SW-291: auch keine Bots
const ZAEHLER = /'SELECT COUNT\(\*\) AS count FROM characters WHERE online = 1'/g;
for (const f of ['backend/server.js', 'backend/routes/overview.js', 'backend/routes/players.js']) {
  patch(f, [[ZAEHLER, () => '`' + OHNE_SPUK + '`']]);   // Funktion: $' im Muster nicht als Ersatzmuster lesen
}

// SW-645: Seite „Wirtschaftswächter“ einhängen – vor der Menüprüfung unten (Dateien und Route am Ende)
patch('frontend/src/components/Layout.jsx', [
  ["import ScheduledTasksPage from './ScheduledTasksPage.jsx';", "\nimport WirtschaftswaechterPage from './WirtschaftswaechterPage.jsx';"],
  ["        {page === 'scheduled'     && <ScheduledTasksPage />}",
    "\n        {page === 'wirtschaftswaechter' && <WirtschaftswaechterPage />}"],
]);
// SW-717: Seite „Schankraum“ einhängen (Dateien und Route am Ende)
patch('frontend/src/components/Layout.jsx', [
  ["import ScheduledTasksPage from './ScheduledTasksPage.jsx';", "\nimport SchankraumPage from './SchankraumPage.jsx';"],
  ["        {page === 'scheduled'     && <ScheduledTasksPage />}",
    "\n        {page === 'schankraum'    && <SchankraumPage />}"],
]);
// SW-810: Seite „Schankraum-Halle“ einhängen (Dateien und Route am Ende)
patch('frontend/src/components/Layout.jsx', [
  ["import ScheduledTasksPage from './ScheduledTasksPage.jsx';", "\nimport SchankraumHallePage from './SchankraumHallePage.jsx';"],
  ["        {page === 'scheduled'     && <ScheduledTasksPage />}",
    "\n        {page === 'schankraum-halle' && <SchankraumHallePage />}"],
]);
// SW-648: Seite „Echtheitswächter“ einhängen (Dateien und Route am Ende)
patch('frontend/src/components/Layout.jsx', [
  ["import ScheduledTasksPage from './ScheduledTasksPage.jsx';", "\nimport EchtheitswaechterPage from './EchtheitswaechterPage.jsx';"],
  ["        {page === 'scheduled'     && <ScheduledTasksPage />}",
    "\n        {page === 'echtheitswaechter' && <EchtheitswaechterPage />}"],
]);

// SW-807: Seiten aus wp-admin (Server und Spiel). Daten und Aktionen bleiben in WordPress (REST sw/v1/vw/<seite>/…),
// die Route wpseite.js reicht sie mit dem Website-Schlüssel weiter; im Frontend api.wpSeite(seite, pfad, methode, daten).
const WP_SEITEN = [
  ['wissen', 'WissenPage'], ['login-nachricht', 'LoginNachrichtPage'], ['gildenverwaltung', 'GildenverwaltungPage'],
  ['ruhm-statistik', 'RuhmStatistikPage'], ['discord', 'DiscordPage'], ['eingangstor', 'EingangstorPage'],
  ['client-download', 'ClientDownloadPage'],
];
fs.copyFileSync(path.join(__dirname, 'wpseite.js'), path.join(root, 'backend/routes/wpseite.js'));
for (const [, datei] of WP_SEITEN) fs.copyFileSync(path.join(__dirname, `${datei}.jsx`), path.join(root, `frontend/src/components/${datei}.jsx`));
patch('backend/server.js', [
  ["app.use('/api/scheduled-tasks', authenticateToken, scheduledTasksRoutes);",
    "\napp.use('/api/wpseite',         authenticateToken, require('./routes/wpseite'));"],
]);
patch('frontend/src/api.js', [
  ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
    "  wpSeite:                  (seite, pfad = '', methode = 'GET', daten, q) => request(methode, `/api/wpseite/${seite}${pfad ? `/${pfad}` : ''}${q ? `?${new URLSearchParams(q)}` : ''}`, methode === 'GET' ? undefined : (daten || {})),\n", 'before'],
]);
patch('frontend/src/components/Layout.jsx', [
  ["import ScheduledTasksPage from './ScheduledTasksPage.jsx';",
    WP_SEITEN.map(([, d]) => `\nimport ${d} from './${d}.jsx';`).join('')],
  ["        {page === 'scheduled'     && <ScheduledTasksPage />}",
    WP_SEITEN.map(([id, d]) => `\n        {page === '${id}' && <${d} />}`).join('')],
]);

// ---------------------------------------------------------------- Menü (Gruppen und Reihenfolge, auf Deutsch)
// Ersetzt NAV_GROUPS von Upstream als Ganzes (Seiteninhalte übersetzt danach deutsch/uebersetzen.js, SW-215). Seiten-IDs = Routen: nie umbenennen.
// 'versteckt': kein Menüeintrag, die Adresse funktioniert weiter. AUSGEBLENDET: gar nicht erreichbar (→ Übersicht).
const NAV = [
  ['Betrieb', [
    ['home', 'Übersicht', 1], ['serverplan', 'Neustart-Plan & Server', 3],
    ['servers', 'Server-Steuerung', 3, 'versteckt'],   // SW-291: Reiter „Server“ im Neustart-Plan
    ['website-wartung', 'Website-Wartung', 3], ['console', 'Konsole', 1], ['config', 'Konfiguration', 3],
  ]],
  ['Sicherungen & Daten', [
    ['sicherungen', 'Sicherungen', 3], ['dbquery', 'DB-Abfrage (nur lesen)', 3],
  ]],
  ['Welt & Fahrplan', [
    ['erweiterung', 'Erweiterungswechsel', 3], ['ereignisse', 'Weltereignisse', 3], ['livemap', 'Weltkarte', 1],
    ['weltstatistik', 'Welt-Statistik', 1],
  ]],
  ['Kommunikation', [
    ['announce', 'Ankündigung & Rundrufe', 2], ['autobroadcast', 'Rundrufe', 2, 'versteckt'], ['mail', 'Post senden', 2],
    ['login-nachricht', 'Login-Nachricht', 3], ['discord', 'Discord-Meldungen', 3], ['wissen', 'Wissensdatenbank', 3],
  ]],
  ['Bots & Tests', [
    ['botwirtschaft', 'Bot-Wirtschaft', 3], ['wirtschaftswaechter', 'Wirtschaftswächter', 3], ['echtheitswaechter', 'Echtheitswächter', 3], ['schalter', 'Schalter & Baumeister', 3], ['spuk', 'Nachtspuk', 3],
  ]],
  ['Spiel', [
    ['auction-house', 'Auktionshaus', 1], ['arena', 'Arena', 1], ['bans', 'Moderation', 2], ['mutes', 'Stummschaltungen', 2, 'versteckt'],
  ]],
  ['Spieler', [
    ['players', 'Spieler online', 1], ['characters', 'Charaktere', 1], ['guilds', 'Gilden', 1], ['accounts', 'Konten', 2],
    ['battleground', 'Schlachtfelder', 1], ['schankraum', 'Schankraum', 3], ['schankraum-halle', 'Schankraum-Halle', 3], ['gildenverwaltung', 'Gilden verwalten', 3],
  ]],
  ['Zugang & Website', [   // SW-807: früher wp-admin → Website-Pflege
    ['eingangstor', 'Eingangstor', 3], ['client-download', 'Client-Download', 3], ['ruhm-statistik', 'Ruhm & Shop', 3],
  ]],
  ['Meldungen', [
    ['ticketboard', 'Ticketboard', 1], ['clientberichte', 'Client-Berichte', 3], ['bugreports', 'Meldungen aus dem Spiel', 1],
    ['lagreports', 'Lag-Meldungen', 1, 'versteckt'], ['spamreports', 'Spam-Meldungen', 1, 'versteckt'],
  ]],
  ['Dashboard', [
    ['alerts', 'Zustand & Warnungen', 1], ['healthcheck', 'Systemzustand', 3, 'versteckt'],
    ['audit-log', 'Protokoll & Sitzungen', 3], ['sessions', 'Sitzungen', 3, 'versteckt'],
    ['analytics', 'Statistik', 1], ['settings', 'Einstellungen', 3],
  ]],
];
// Tickets bearbeitet die Spielleitung auf der Website (/tickets/, auch GMs ohne Website-Admin).
// SW-291 ausgeblendet: feste Zeitpläne und DB-Backups (doppelt zu Nachtneustart/Nachtsicherung, Wiederherstellen in die
// laufende Live-DB), Mailserver (englische Vorlagen), Chat-Kanäle (leer), Kalender (in Weltereignisse), Massenaktionen,
// Namensfilter, Charakter-Transfer (reißt Bots aus ihren Konten), Änderungen (Upstream-Changelog), Verwaltung neu starten
const AUSGEBLENDET = ['tickets', 'scheduled', 'backups', 'mailserver', 'channels', 'calendar', 'batch', 'namefilters',
  'char-transfer', 'changelog', 'dashboard-manage'];
const navJs = 'const NAV_GROUPS = [\n' + NAV.map(([g, items]) => `  {\n    group: ${JSON.stringify(g)},\n    items: [\n`
  + items.map(([id, label, lvl, v]) => `      { id: ${JSON.stringify(id)}, label: ${JSON.stringify(label)}, minLevel: ${lvl}${v ? ', hidden: true' : ''} },\n`).join('')
  + '    ],\n  },\n').join('') + '];\n';
patch('frontend/src/components/Layout.jsx', [
  [/const NAV_GROUPS = \[[\s\S]*?\n\];\n/, () => navJs],
  // neue Gruppennamen: gespeicherte Reihenfolge der alten Gruppen nicht übernehmen
  ["const NAV_GROUP_ORDER_KEY = 'ac-nav-group-order';", "const NAV_GROUP_ORDER_KEY = 'ac-nav-group-order-v2';", 'replace'],
  ["items.filter((item) => auth.gmlevel >= item.minLevel && item.label", "items.filter((item) => !item.hidden && auth.gmlevel >= item.minLevel && item.label", 'replace'],
  ["const visible = items.filter((item) => auth.gmlevel >= item.minLevel);", "const visible = items.filter((item) => !item.hidden && auth.gmlevel >= item.minLevel);", 'replace'],
  ["className=\"btn btn-ghost btn-sm\">Logout</button>", "className=\"btn btn-ghost btn-sm\">Abmelden</button>", 'replace'],
]);
require('./sw291.js')(root, patch, fs, path);   // SW-291–294: Sicherheit, Fehler, Aufräumen, Ticketboard
{ // jede Seite, die Layout.jsx zeigt, muss im Menü stehen (sonst leitet ihre Route auf die Übersicht um) – und umgekehrt
  const s = fs.readFileSync(path.join(root, 'frontend/src/components/Layout.jsx'), 'utf8');
  const gezeigt = new Set([...s.matchAll(/\{page === '([a-z-]+)'\s*&&/g)].map((m) => m[1]));
  const imMenue = new Set(NAV.flatMap(([, items]) => items.map(([id]) => id)));
  const fehlt = [...gezeigt].filter((id) => !imMenue.has(id) && !AUSGEBLENDET.includes(id));
  const ohneSeite = [...imMenue].filter((id) => !gezeigt.has(id));
  if (fehlt.length || ohneSeite.length) {
    throw new Error(`Layout.jsx: Menü passt nicht zu den Seiten – fehlt im Menü: ${fehlt.join(', ') || '–'}, ohne Seite: ${ohneSeite.join(', ') || '–'}`);
  }
}

for (const [src, dst] of [
  ['serverplan.js', 'backend/routes/serverplan.js'],
  ['sicherungen.js', 'backend/routes/sicherungen.js'],
  ['ServerPlanPage.jsx', 'frontend/src/components/ServerPlanPage.jsx'],
  ['SicherungenPage.jsx', 'frontend/src/components/SicherungenPage.jsx'],
  ['spuk.js', 'backend/routes/spuk.js'],
  ['SpukPage.jsx', 'frontend/src/components/SpukPage.jsx'],
  ['soap-vermittler.js', 'backend/routes/soap-vermittler.js'],
  ['ereignisse.js', 'backend/routes/ereignisse.js'],
  ['ereignis-texte.js', 'backend/routes/ereignis-texte.js'],
  ['ereignislauf.js', 'backend/ereignislauf.js'],
  ['EreignissePage.jsx', 'frontend/src/components/EreignissePage.jsx'],
  ['erweiterung.js', 'backend/routes/erweiterung.js'],
  ['ErweiterungPage.jsx', 'frontend/src/components/ErweiterungPage.jsx'],
  ['wartung.js', 'backend/routes/wartung.js'],
  ['WebsiteWartung.jsx', 'frontend/src/components/WebsiteWartung.jsx'],
  ['botwirtschaft.js', 'backend/routes/botwirtschaft.js'],
  ['BotWirtschaftPage.jsx', 'frontend/src/components/BotWirtschaftPage.jsx'],
  ['clientberichte.js', 'backend/routes/clientberichte.js'],
  ['ClientberichtePage.jsx', 'frontend/src/components/ClientberichtePage.jsx'],
  ['schalter.js', 'backend/routes/schalter.js'],
  ['schalter-texte.js', 'backend/routes/schalter-texte.js'],
  ['schalter-themen.js', 'backend/routes/schalter-themen.js'],
  ['schalter-systeme.js', 'backend/routes/schalter-systeme.js'],
  ['SchalterPage.jsx', 'frontend/src/components/SchalterPage.jsx'],
  ['minidump.js', 'frontend/src/components/minidump.js'],
]) fs.copyFileSync(path.join(__dirname, src), path.join(root, dst));

// SW-562: Konsole › Dienste – „dienste“ (OpenTelemetry-Sammler, docker-agent.js) als gültige Log-Quelle für Socket und /logs
patch('backend/worldservers.js', [
  ["return [...getIds(), 'authserver'];", "return [...getIds(), 'authserver', 'dienste'];", 'replace'],
]);
// SW-636: Charakterseite – Reiter „Kopf“ (Absicht, Gemüt, Ziele, Lebensglut, Zeitleiste mit Weltlog), nur lesend
fs.copyFileSync(path.join(__dirname, 'kopf.js'), path.join(root, 'backend/routes/kopf.js'));
fs.copyFileSync(path.join(__dirname, 'KopfTab.jsx'), path.join(root, 'frontend/src/components/KopfTab.jsx'));
patch('backend/server.js', [
  ["app.use('/api/scheduled-tasks', authenticateToken, scheduledTasksRoutes);",
    "\napp.use('/api/kopf',            authenticateToken, require('./routes/kopf'));"],
]);
patch('frontend/src/api.js', [
  ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
    "  getKopf:                  (guid, tief) => request('GET', `/api/kopf/${guid}${tief ? '?tief=1' : ''}`),\n", 'before'],
]);
patch('frontend/src/components/CharacterPage.jsx', [
  ["import RealmSelector from './RealmSelector.jsx';", "\nimport KopfTab from './KopfTab.jsx';"],
  ["const TABS = ['Overview', 'Stats',", "const TABS = ['Overview', 'Kopf', 'Stats',", 'replace'],
  ["              {activeTab === 'Overview'   && <OverviewTab   char={selected} />}",
    "\n              {activeTab === 'Kopf'       && <KopfTab       guid={selected.guid} />}"],
]);
// SW-645: Seite „Wirtschaftswächter“ (Bots & Tests) – Kennzahlen, Stellschrauben und Eingriffe von werkzeuge/wirtschaftswaechter.py
fs.copyFileSync(path.join(__dirname, 'wirtschaftswaechter.js'), path.join(root, 'backend/routes/wirtschaftswaechter.js'));
fs.copyFileSync(path.join(__dirname, 'WirtschaftswaechterPage.jsx'), path.join(root, 'frontend/src/components/WirtschaftswaechterPage.jsx'));
patch('backend/server.js', [
  ["app.use('/api/scheduled-tasks', authenticateToken, scheduledTasksRoutes);",
    "\napp.use('/api/wirtschaftswaechter', authenticateToken, require('./routes/wirtschaftswaechter'));"],
]);
patch('frontend/src/api.js', [
  ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
    "  getWirtschaftswaechter:   ()      => request('GET',    '/api/wirtschaftswaechter'),\n" +
    "  setWirtschaftswaechter:   (data)  => request('PUT',    '/api/wirtschaftswaechter', data),\n", 'before'],
]);
// SW-648: Seite „Echtheitswächter“ (Bots & Tests) – Verräter-Kennzahlen von werkzeuge/echtheitswaechter.py
fs.copyFileSync(path.join(__dirname, 'echtheitswaechter.js'), path.join(root, 'backend/routes/echtheitswaechter.js'));
fs.copyFileSync(path.join(__dirname, 'EchtheitswaechterPage.jsx'), path.join(root, 'frontend/src/components/EchtheitswaechterPage.jsx'));
patch('backend/server.js', [
  ["app.use('/api/scheduled-tasks', authenticateToken, scheduledTasksRoutes);",
    "\napp.use('/api/echtheitswaechter', authenticateToken, require('./routes/echtheitswaechter'));"],
]);
patch('frontend/src/api.js', [
  ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
    "  getEchtheitswaechter:     ()      => request('GET',    '/api/echtheitswaechter'),\n" +
    "  setEchtheitswaechter:     (data)  => request('PUT',    '/api/echtheitswaechter', data),\n", 'before'],
]);
// SW-717: Seite „Schankraum“ (Spieler) – Zustand, Einstellungen und Aufträge des Dienstes schankraum-abgleich
fs.copyFileSync(path.join(__dirname, 'schankraum.js'), path.join(root, 'backend/routes/schankraum.js'));
fs.copyFileSync(path.join(__dirname, 'SchankraumPage.jsx'), path.join(root, 'frontend/src/components/SchankraumPage.jsx'));
patch('backend/server.js', [
  ["app.use('/api/scheduled-tasks', authenticateToken, scheduledTasksRoutes);",
    "\napp.use('/api/schankraum',      authenticateToken, require('./routes/schankraum'));"],
]);
patch('frontend/src/api.js', [
  ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
    "  getSchankraum:            ()      => request('GET',    '/api/schankraum'),\n" +
    "  setSchankraumEinstellungen: (data) => request('PUT',  '/api/schankraum/einstellungen', data),\n" +
    "  schankraumAuftrag:        (data)  => request('POST',   '/api/schankraum/auftrag', data),\n", 'before'],
]);

// SW-810: Seite „Schankraum-Halle“ – Kanäle, Rollen, Rechte, Bannliste direkt über die Chat-API (Systemnutzer)
fs.copyFileSync(path.join(__dirname, 'schankraum-halle.js'), path.join(root, 'backend/routes/schankraum-halle.js'));
fs.copyFileSync(path.join(__dirname, 'SchankraumHallePage.jsx'), path.join(root, 'frontend/src/components/SchankraumHallePage.jsx'));
patch('backend/server.js', [
  ["app.use('/api/scheduled-tasks', authenticateToken, scheduledTasksRoutes);",
    "\napp.use('/api/schankraum-halle', authenticateToken, require('./routes/schankraum-halle'));"],
]);
patch('frontend/src/api.js', [
  ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
    "  getSchankraumHalle:       ()      => request('GET',    '/api/schankraum-halle'),\n" +
    "  schankraumHalleKanalNeu:  (data)  => request('POST',   '/api/schankraum-halle/kanal', data),\n" +
    "  schankraumHalleKanal:     (id, data) => request('PATCH', `/api/schankraum-halle/kanal/${id}`, data),\n" +
    "  schankraumHalleKanalLoeschen: (id) => request('DELETE', `/api/schankraum-halle/kanal/${id}`),\n" +
    "  schankraumHalleKanalRechte: (id, rolle, data) => request('PUT', `/api/schankraum-halle/kanal/${id}/rechte/${rolle}`, data),\n" +
    "  schankraumHalleKategorien: (data) => request('PUT',    '/api/schankraum-halle/kategorien', data),\n" +
    "  schankraumHalleRolleNeu:  (data)  => request('POST',   '/api/schankraum-halle/rolle', data),\n" +
    "  schankraumHalleRolle:     (id, data) => request('PATCH', `/api/schankraum-halle/rolle/${id}`, data),\n" +
    "  schankraumHalleRolleLoeschen: (id) => request('DELETE', `/api/schankraum-halle/rolle/${id}`),\n" +
    "  schankraumHalleRolleRechte: (id, data) => request('PUT', `/api/schankraum-halle/rolle/${id}/rechte`, data),\n" +
    "  schankraumHalleStandard:  (data)  => request('PUT',    '/api/schankraum-halle/standardrechte', data),\n" +
    "  schankraumHalleRang:      (data)  => request('PUT',    '/api/schankraum-halle/rollen/rang', data),\n" +
    "  schankraumHalleBannAufheben: (n)  => request('DELETE', `/api/schankraum-halle/bann/${n}`),\n", 'before'],
]);

// SW-710: jede Warnung zusätzlich an die Website (Schankraum-Kanal „Spielleitung“), Häkchen auf der Seite „Schankraum“
fs.copyFileSync(path.join(__dirname, 'schankraum-meldung.js'), path.join(root, 'backend/schankraumMeldung.js'));
patch('backend/alertLogger.js', [
  ["async function log(type, severity, title, description = null, metadata = null) {\n",
    "  require('./schankraumMeldung').melden(type, severity, title, description, metadata);\n"],
]);
patch('frontend/src/api.js', [
  ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
    "  getSchankraumMeldungen:   ()      => request('GET',    '/api/schankraum/meldungen'),\n" +
    "  setSchankraumMeldungen:   (data)  => request('PUT',    '/api/schankraum/meldungen', data),\n", 'before'],
]);

console.log('Silberwacht: Neustart-Plan, Sicherungen und Docker-Anpassungen eingebaut');
