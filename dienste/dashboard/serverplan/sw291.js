// SW-291 (02.12.2026): Verwaltung aufgeräumt nach der Durchsicht aller Menüpunkte – Wunsch User „setze alles um“.
// Wird von apply.js am Ende aufgerufen (gleiche patch()-Funktion: bricht den Bau ab, wenn sich Upstream-Stellen ändern).
//   1. Sicherheit: DB-Abfrage nur lesend, Konfiguration nur lesend (mit Overrides), DB-Backups/Massenaktionen/
//      Charakter-Transfer im Backend gesperrt
//   2. Fehler: Bots zählen nicht als Spieler, Schlachtfelder (Stufenbereich, deutsche Namen), Sitzungszeit (UTC),
//      Auth-Neustart-Knopf ohne Wirkung, „.exe“, Farbcodes in der Nachricht des Tages, Gegenstandsnamen deutsch,
//      Login prüft Kontosperren (account_banned) und antwortet deutsch
//   3. Aufräumen: Seiten mit Reitern zusammengelegt (Reiterseite), Discord-Abschnitt und Schnellvorlagen
// Echte Spieler (SW-305): kein Zufallsbot, kein Auktionshaus-Bot (AHBOT/Patchova), kein Nachtspuk-Geist, kein Prüfkonto –
// dieselbe Regel wie sw_echt_sql() in dienste/cms/features/_widgets.php (und ECHT_SQL in kurzstatus.js/sw291.js).
const ECHT_SQL = "UPPER(a.username) NOT LIKE 'RNDBOT%' AND UPPER(a.username) <> 'AHBOT' AND UPPER(a.username) NOT LIKE 'SPUK%' AND UPPER(a.username) NOT LIKE 'SWPRUEF%'";

module.exports = function sw291(root, patch, fs, path) {
  // ------------------------------------------------------------ 1. Sicherheit
  // DB-Abfrage: nur SELECT/SHOW/DESCRIBE/EXPLAIN/WITH, eine Anweisung, in einer READ-ONLY-Transaktion (der DB-Benutzer
  // dashboard hat ALL PRIVILEGES – die Seite war ein offener Schreibzugang zur Live-Datenbank)
  patch('backend/routes/db.js', [
    ['    const [rows, fields] = await pool.query(query.trim());',
      `    const sql = query.trim().replace(/;\\s*$/, '');
    if (!/^(select|show|describe|desc|explain|with)\\b/i.test(sql) || sql.includes(';') || /\\binto\\s+(outfile|dumpfile)\\b/i.test(sql)) {
      return res.status(403).json({ error: 'Nur lesende Abfragen (SELECT, SHOW, DESCRIBE, EXPLAIN), eine Anweisung. Änderungen an der Live-Datenbank nur über SQL-Dateien mit Freigabe.' });
    }
    const conn = await pool.getConnection();
    let rows, fields;
    try {
      await conn.query('START TRANSACTION READ ONLY');
      [rows, fields] = await conn.query(sql);
    } finally {
      await conn.query('ROLLBACK').catch(() => {});
      conn.release();
    }`, 'replace'],
  ]);
  patch('frontend/src/components/DBQueryPage.jsx', [
    ['            Requires Administrator (GM level ≥ 3). All queries are audit logged.',
      '            Nur lesend: SELECT, SHOW, DESCRIBE, EXPLAIN – jede Abfrage läuft in einer Nur-Lese-Transaktion und wird protokolliert.', 'replace'],
  ]);

  // Konfiguration: nur lesen. Die Dateien sind das Git-Repo (server/konfig); Schreiben hinterließ Änderungen und .bak-Dateien
  // im Live-Repo, und Werte aus overrides/pb gewinnen beim Start – die werden jetzt neben der Datei angezeigt.
  patch('backend/routes/config.js', [
    ["router.put(/^\\/(.+)$/, requireGMLevel(3), async (req, res) => {",
      "router.put(/^\\/(.+)$/, requireGMLevel(3), (req, res, next) => res.status(403).json({ error: 'Die Konfiguration ist das Git-Repo (server/konfig, overrides/pb) – ändern nur per Commit mit Freigabe.' }));\nrouter.put(/^\\/sw291-nie$/, requireGMLevel(3), async (req, res) => {", 'replace'],
    ["    const content = await fs.readFile(filePath, 'utf8');\n    res.json({ name, filePath, content });",
      `    const content = await fs.readFile(filePath, 'utf8');
    // Overrides (overrides/pb/<datei>, eingehängt unter /srv/overrides) gewinnen beim Start – mitliefern
    const overrides = {};
    try {
      const o = await fs.readFile(require('path').join('/srv/overrides', require('path').basename(filePath)), 'utf8');
      for (const m of o.matchAll(/^\\s*([A-Za-z0-9_.]+)\\s*=\\s*(.*?)\\s*$/gm)) overrides[m[1]] = m[2];
    } catch { /* keine Overrides für diese Datei */ }
    res.json({ name, filePath, content, overrides });`, 'replace'],
  ]);
  fs.copyFileSync(path.join(__dirname, 'VorschlagKonfig.jsx'), path.join(root, 'frontend/src/components/VorschlagKonfig.jsx'));
  patch('frontend/src/components/ConfigPage.jsx', [
    [/^(import [^\n]+\n)/, (m) => m + "import VorschlagKonfig from './VorschlagKonfig.jsx';\n"],
    ["  const [saved, setSaved]               = useState('');",
      "  const [saved, setSaved]               = useState('');\n  const [overrides, setOverrides]       = useState({});", 'replace'],
    [".then(({ content: c }) => { setContent(c); setSaved(c); })",
      ".then(({ content: c, overrides: o }) => { setContent(c); setSaved(c); setOverrides(o || {}); })", 'replace'],
    ["            onChange={(e) => setContent(e.target.value)}", "            readOnly\n            onChange={() => {}}", 'replace'],
    // Verwerfen/Speichern-Knöpfe (und Zähler geänderter Zeilen) entfallen – es wird nichts gespeichert
    [/\n\s*<div style=\{\{ display: 'flex', gap: 8, alignItems: 'center' \}\}>\n\s*\{isDirty && \([\s\S]*?\{saving \? 'Saving…' : 'Save…'\}\n\s*<\/button>\n\s*<\/div>/, ''],
    ["      {error && <div className=\"alert alert-error\">{error}</div>}\n\n      {/* File tabs */}",
      `      {error && <div className="alert alert-error">{error}</div>}
      <div className="alert alert-info" style={{ fontSize: 13 }}>
        Nur lesen: Die Dateien sind das Git-Repo (<code>docker/configs</code>). Werte aus <code>overrides/pb</code> gewinnen beim Start
        der Welt. Änderungen nur per Commit mit Freigabe – „Änderung vorschlagen“ legt dafür ein Ticket an.
        <VorschlagKonfig datei={active} inhalt={saved} overrides={overrides} />
        {Object.keys(overrides).length > 0 && (
          <details style={{ marginTop: 6 }}>
            <summary style={{ cursor: 'pointer' }}>{Object.keys(overrides).length} Werte werden durch overrides/pb ersetzt</summary>
            <div className="mono" style={{ fontSize: 12, maxHeight: 220, overflow: 'auto', marginTop: 6 }}>
              {Object.entries(overrides).map(([k, v]) => <div key={k}>{k} = {v}</div>)}
            </div>
          </details>
        )}
      </div>

      {/* File tabs */}`, 'replace'],
  ]);

  // DB-Backups (einzeln), Massenaktionen, Charakter-Transfer, feste Zeitpläne: ausgeblendet – im Backend nur noch lesen
  patch('backend/server.js', [
    [/\napp\.use\('\/api\/backups',\s*authenticateToken,/,
      "\napp.use('/api/backups', authenticateToken, (req, res, next) => (req.method === 'GET' ? next() : res.status(403).json({ error: 'Ausgeblendet (SW-291): Sicherungen über die Seite „Sicherungen“.' })));\napp.use('/api/backups', authenticateToken,"],
    [/\napp\.use\('\/api\/batch',\s*authenticateToken,/,
      "\napp.use('/api/batch', authenticateToken, (req, res, next) => (req.method === 'GET' ? next() : res.status(403).json({ error: 'Ausgeblendet (SW-291)' })));\napp.use('/api/batch', authenticateToken,"],
    [/\napp\.use\('\/api\/character-transfer',\s*authenticateToken,/,
      "\napp.use('/api/character-transfer', authenticateToken, (req, res, next) => (req.method === 'GET' ? next() : res.status(403).json({ error: 'Ausgeblendet (SW-291): würde Bot-Charaktere aus ihren Konten reißen' })));\napp.use('/api/character-transfer', authenticateToken,"],
    [/\napp\.use\('\/api\/scheduled-tasks',\s*authenticateToken,/,
      "\napp.use('/api/scheduled-tasks', authenticateToken, (req, res, next) => (req.method === 'GET' ? next() : res.status(403).json({ error: 'Ausgeblendet (SW-291): Nachtneustart und Nachtsicherung im Neustart-Plan' })));\napp.use('/api/scheduled-tasks', authenticateToken,"],
  ]);

  // ------------------------------------------------------------ 2. Fehler
  // Spieler online: nur Menschen (Bots stehen in Bot-Wirtschaft/Neustart-Plan)
  patch('backend/routes/players.js', [
    ['       WHERE c.online = 1\n       ORDER BY c.name',
      `       WHERE c.online = 1 AND (a.username IS NULL OR (${ECHT_SQL}))\n       ORDER BY c.name`, 'replace'],
  ]);
  // Konten: ohne Suche nur Menschen (430 Konten, fast alle RNDBOT); mit Suche alles (auch „RNDBOT“ suchbar)
  patch('backend/routes/accounts.js', [
    [/WHERE a\.username LIKE \? OR a\.email LIKE \? OR a\.last_ip LIKE \?/g,
      () => "WHERE (a.username LIKE ? OR a.email LIKE ? OR a.last_ip LIKE ?) ${q ? '' : \"AND a.username NOT LIKE 'RNDBOT%'\"}"],
  ]);
  patch('frontend/src/components/AccountsPage.jsx', [
    ["— search by username, email, or IP</p>", "— ohne Suche nur Spieler-Konten; „RNDBOT“ suchen zeigt die Bots</p>", 'replace'],
  ]);
  // Sitzungen: created_at kommt als Ortszeit (CURRENT_TIMESTAMP), last_active als UTC – „vor 1 h“ bei der eigenen Sitzung
  patch('backend/routes/sessions.js', [[/UTC_TIMESTAMP\(\)/g, 'NOW()']]);
  // Login: gebannte Konten (account_banned aktiv) kommen nicht hinein; Meldungen deutsch
  patch('backend/routes/auth.js', [
    [/'Invalid credentials'/g, "'Konto oder Passwort falsch'"],
    ["'Username and password are required'", "'Konto und Passwort angeben'", 'replace'],
    ["    if (account.gmlevel < 1) {",
      `    const [[bann]] = await authPool.query('SELECT COUNT(*) AS n FROM account_banned WHERE id = ? AND active = 1 AND (unbandate = bandate OR unbandate > UNIX_TIMESTAMP())', [account.id]);
    if (bann && bann.n > 0) {
      logAudit(account.username, getIP(req), 'login', 'Account banned', false);
      return res.status(403).json({ error: 'Konto gesperrt' });
    }
    if (account.gmlevel < 1) {`, 'replace'],
  ]);
  // Auktionshaus: Gegenstandsnamen deutsch (item_template_locale deDE)
  patch('backend/routes/auctionhouse.js', [
    ["'SELECT entry, name, Quality FROM item_template WHERE entry IN (?)'",
      "\"SELECT t.entry, COALESCE(l.Name, t.name) AS name, t.Quality FROM item_template t LEFT JOIN item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE' WHERE t.entry IN (?)\"", 'replace'],
  ]);
  // Schlachtfelder: deutsche Namen, „Klasse“ war bracket_id = Stufenbereich (10er-Schritte), Sieger deutsch
  patch('backend/routes/battleground.js', [
    ['function bgTypeName(type) {\n  return dbc.getBattlegroundName(type) || `BG ${type}`;',
      `const BG_DE = { 1: 'Alteractal', 2: 'Kriegshymnenschlucht', 3: 'Arathibecken', 4: 'Arena von Nagrand', 5: 'Arena des Schergrats',
  6: 'Alle Arenen', 7: 'Auge des Sturms', 8: 'Ruinen von Lordaeron', 9: 'Strand der Uralten', 10: 'Arena von Dalaran',
  11: 'Ring der Ehre', 30: 'Insel der Eroberung', 32: 'Zufälliges Schlachtfeld' };
function bgTypeName(type) {
  return BG_DE[type] || dbc.getBattlegroundName(type) || \`Schlachtfeld \${type}\`;`, 'replace'],
  ]);
  patch('frontend/src/components/BattlegroundPage.jsx', [
    ["  if (faction == null) return 'Draw';\n  const f = Number(faction);\n  if (f === 0) return 'Alliance';\n  if (f === 1) return 'Horde';\n  return 'Draw';",
      "  if (faction == null) return 'Unentschieden';\n  const f = Number(faction);\n  if (f === 0) return 'Allianz';\n  if (f === 1) return 'Horde';\n  return 'Unentschieden';", 'replace'],
    ["{match.winner_faction != null && Number(match.winner_faction) <= 1 ? ' Win' : ''}", "{match.winner_faction != null && Number(match.winner_faction) <= 1 ? ' gewinnt' : ''}", 'replace'],
    ['<span className="td-muted">Bracket: <strong>{match.bracket_id}</strong></span>',
      '<span className="td-muted">Stufen: <strong>{stufen(match.bracket_id)}</strong></span>', 'replace'],
    ['<td className="td-muted">{row.bracket_id}</td>', '<td className="td-muted">{stufen(row.bracket_id)}</td>', 'replace'],
    ['                  <th>Bracket</th>', '                  <th>Stufen</th>', 'replace'],
    ['function factionClass(faction) {',
      "// bracket_id = Stufenbereich in 10er-Schritten (1 = 10–19 … 7 = 70–79, 8 = 80)\nfunction stufen(b) {\n  const n = Number(b);\n  return n >= 8 ? '80' : `${n * 10}–${n * 10 + 9}`;\n}\n\nfunction factionClass(faction) {", 'replace'],
  ]);
  // Server-Steuerung (jetzt Reiter im Neustart-Plan): keine .exe, kein Auth-Neustart (der Agent kann es nicht),
  // kein „Schedule Restart“ (Wartung planen im Neustart-Plan), Farbcodes in der Nachricht des Tages ausblenden
  patch('frontend/src/components/ServersPage.jsx', [
    ['<code className="server-card-bin">{name}.exe</code>',
      "<code className=\"server-card-bin\">{name === 'authserver' ? 'Container sw-auth' : 'Container der Welt'}</code>", 'replace'],
    ['        {isRunning ? (\n          <button className="btn btn-danger" onClick={() => onStop(name)} disabled={busy}>',
      "        {name === 'authserver' ? (\n          <span className=\"td-muted\" style={{ fontSize: 12 }}>Neustart nur über den Neustart des ganzen Stacks</span>\n        ) : isRunning ? (\n          <button className=\"btn btn-danger\" onClick={() => onStop(name)} disabled={busy}>", 'replace'],
    [/\n\s*<RestartSection worldservers=\{worldservers\} serverStatus=\{serverStatus\} \/>/, ''],
    ["{original || <em style={{ color: 'var(--text-dim)' }}>No MOTD set</em>}",
      "{original ? original.replace(/\\|c[0-9a-fA-F]{8}|\\|r/g, '') : <em style={{ color: 'var(--text-dim)' }}>No MOTD set</em>}", 'replace'],
  ]);

  // Restliche englische Texte, die das Wörterbuch nicht erreicht (Reiter-Listen, Code-Konstanten, Text vor {…})
  patch('frontend/src/components/BattlegroundPage.jsx', [
    ['Object.keys(bgNameMap).length > 0 ? bgNameMap : FALLBACK_BATTLEGROUNDS', 'FALLBACK_BATTLEGROUNDS', 'replace'],   // DBC-Namen sind englisch
    ["{data.total} match{data.total !== 1 ? 'es' : ''}", '{data.total} Spiele', 'replace'],
    [/(className=\{`ban-tab\$\{activeTab === t \? ' active' : ''\}`\}\n\s*onClick=\{\(\) => setActiveTab\(t\)\}\n\s*>\n\s*)\{t\}/,
      (m, a) => a + "{({ History: 'Verlauf', Deserters: 'Deserteure', Stats: 'Statistik' })[t] || t}"],
  ]);
  patch('frontend/src/constants.js', [
    [/export const FALLBACK_AUCTION_HOUSES = \{[\s\S]*?\n\};/,
      "export const FALLBACK_AUCTION_HOUSES = {\n  1: 'Auktionshaus Sturmwind',\n  2: 'Auktionshaus der Allianz',\n  3: 'Auktionshaus Darnassus',\n  4: 'Auktionshaus Unterstadt',\n  5: 'Auktionshaus Donnerfels',\n  6: 'Auktionshaus der Horde',\n  7: 'Neutrales Auktionshaus (Beutebucht)',\n};"],
  ]);
  patch('frontend/src/components/AuctionHousePage.jsx', [
    ['Object.keys(ahNameMap).length > 0 ? ahNameMap : FALLBACK_AUCTION_HOUSES', 'FALLBACK_AUCTION_HOUSES', 'replace'],
    ["{showStats ? 'Hide Stats' : 'Stats'}", "{showStats ? 'Werte ausblenden' : 'Werte zeigen'}", 'replace'],
    ["Expires{sortIndicator('time')}", "Läuft ab{sortIndicator('time')}", 'replace'],
    ['View and moderate auction house listings ({total.toLocaleString()} total)', 'Angebote der Auktionshäuser ({total.toLocaleString()} insgesamt)', 'replace'],
  ]);
  patch('frontend/src/components/MailPage.jsx', [
    ["const TYPE_LABELS = { text: 'Mail', items: 'Items', money: 'Money' };", "const TYPE_LABELS = { text: 'Brief', items: 'Gegenstände', money: 'Gold' };", 'replace'],
    ['`Send ${TYPE_LABELS[type]}`', '`${TYPE_LABELS[type]} senden`', 'replace'],
    ["'Send a plain mail message — uses the send mail command'", "'Einfacher Brief – Befehl .send mail'", 'replace'],
    ["'Attach up to 12 items by entry ID — uses send items command'", "'Bis zu 12 Gegenstände per Eintrags-ID – Befehl .send items'", 'replace'],
    ["'Send gold, silver, and/or copper — uses send money command'", "'Gold, Silber und Kupfer – Befehl .send money'", 'replace'],
  ]);
  patch('frontend/src/components/BansPage.jsx', [
    ["const TAB_LABELS = { accounts: 'Account', characters: 'Character', ips: 'IP' };", "const TAB_LABELS = { accounts: 'Konto', characters: 'Charakter', ips: 'IP' };", 'replace'],
  ]);
  patch('frontend/src/components/AccountsPage.jsx', [[/: 'Search'\}/, ": 'Suchen'}"]]);
  patch('backend/routes/auth.js', [
    ["'login', 'Account not found', false", "'login', 'Konto unbekannt', false", 'replace'],
    ["'login', 'Wrong password', false", "'login', 'Passwort falsch', false", 'replace'],
    ["'login', 'Insufficient GM level', false", "'login', 'GM-Stufe zu niedrig', false", 'replace'],
  ]);

  // Fußzeile der Seitenleiste: statt „Playerbots ● Auth ●“ Welt/Anmeldung und ein Kurzstatus (Zeitalter, Kapitel, Spieler, Bots)
  fs.copyFileSync(path.join(__dirname, 'kurzstatus.js'), path.join(root, 'backend/routes/kurzstatus.js'));
  fs.copyFileSync(path.join(__dirname, 'Kurzstatus.jsx'), path.join(root, 'frontend/src/components/Kurzstatus.jsx'));
  patch('backend/server.js', [
    ["app.use('/api/players', authenticateToken, playerRoutes);",
      "app.use('/api/players', authenticateToken, playerRoutes);\napp.use('/api/kurzstatus', authenticateToken, require('./routes/kurzstatus'));", 'replace'],
  ]);
  patch('frontend/src/api.js', [
    ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
      "  getKurzstatus:            ()      => request('GET',    '/api/kurzstatus'),\n", 'before'],
  ]);
  patch('frontend/src/components/Layout.jsx', [
    ['<StatusDot key={ws.id} label={ws.name} running={serverStatus[ws.id]?.running} />',
      '<StatusDot key={ws.id} label={worldservers.length > 1 ? ws.name : \'Welt\'} running={serverStatus[ws.id]?.running} />', 'replace'],
    ['<StatusDot label="Auth" running={serverStatus.authserver?.running} />', '<StatusDot label="Anmeldung" running={serverStatus.authserver?.running} />', 'replace'],
    ['          <div className="user-row">', '          <Kurzstatus />\n          <div className="user-row">', 'replace'],
  ]);

  // Ticketboard (SW-292/294): Überblick-Seite und Vorschläge aus der Konfiguration, über REST sw-ag/v1
  fs.copyFileSync(path.join(__dirname, 'ticketboard.js'), path.join(root, 'backend/routes/ticketboard.js'));
  fs.copyFileSync(path.join(__dirname, 'TicketboardPage.jsx'), path.join(root, 'frontend/src/components/TicketboardPage.jsx'));
  patch('backend/server.js', [
    ["app.use('/api/kurzstatus', authenticateToken, require('./routes/kurzstatus'));",
      "app.use('/api/kurzstatus', authenticateToken, require('./routes/kurzstatus'));\napp.use('/api/ticketboard', authenticateToken, require('./routes/ticketboard'));", 'replace'],
  ]);
  patch('frontend/src/api.js', [
    ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
      "  getTicketboard:           ()      => request('GET',    '/api/ticketboard'),\n  konfigVorschlag:          (data)  => request('POST',   '/api/ticketboard/vorschlag', data),\n", 'before'],
  ]);
  patch('frontend/src/components/Layout.jsx', [
    ["        {page === 'clientberichte' && <ClientberichtePage />}",
      "        {page === 'clientberichte' && <ClientberichtePage />}\n        {page === 'ticketboard'   && <TicketboardPage />}", 'replace'],
  ]);

  // Konfiguration › Wirksame Werte (SW-296): alle Dateien der laufenden Welt mit Wert und Quelle (Spiegel aus sw)
  fs.copyFileSync(path.join(__dirname, 'konfiguration.js'), path.join(root, 'backend/routes/konfiguration.js'));
  fs.copyFileSync(path.join(__dirname, 'KonfigurationPage.jsx'), path.join(root, 'frontend/src/components/KonfigurationPage.jsx'));
  patch('backend/server.js', [
    ["app.use('/api/ticketboard', authenticateToken, require('./routes/ticketboard'));",
      "app.use('/api/ticketboard', authenticateToken, require('./routes/ticketboard'));\napp.use('/api/konfiguration', authenticateToken, require('./routes/konfiguration'));", 'replace'],
  ]);
  patch('frontend/src/api.js', [
    ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
      "  getKonfiguration:         ()      => request('GET',    '/api/konfiguration'),\n  getKonfigurationDatei:    (name)  => request('GET',    `/api/konfiguration/datei?name=${encodeURIComponent(name)}`),\n  sucheKonfiguration:       (q)     => request('GET',    `/api/konfiguration/suche?q=${encodeURIComponent(q)}`),\n", 'before'],
  ]);

  // Welt-Statistik (SW-299): Sammler liest das Weltlog mit (startet mit dem Laden der Route), Seite mit Kacheln/Verlauf
  fs.copyFileSync(path.join(__dirname, 'weltstatistik.js'), path.join(root, 'backend/routes/weltstatistik.js'));
  fs.copyFileSync(path.join(__dirname, 'WeltStatistikPage.jsx'), path.join(root, 'frontend/src/components/WeltStatistikPage.jsx'));
  patch('backend/server.js', [
    ["app.use('/api/konfiguration', authenticateToken, require('./routes/konfiguration'));",
      "app.use('/api/konfiguration', authenticateToken, require('./routes/konfiguration'));\napp.use('/api/weltstatistik', authenticateToken, require('./routes/weltstatistik'));", 'replace'],
  ]);
  patch('frontend/src/api.js', [
    ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
      "  getWeltStatistik:         ()      => request('GET',    '/api/weltstatistik'),\n", 'before'],
  ]);
  patch('frontend/src/components/Layout.jsx', [
    ["        {page === 'ticketboard'   && <TicketboardPage />}",
      "        {page === 'ticketboard'   && <TicketboardPage />}\n        {page === 'weltstatistik' && <WeltStatistikPage />}", 'replace'],
  ]);

  // Konsole (SW-300): Silberwacht-Fassung ersetzt die Upstream-Seite (gleiche Datenwege, lesbare Darstellung)
  fs.copyFileSync(path.join(__dirname, 'KonsolePage.jsx'), path.join(root, 'frontend/src/components/ConsolePage.jsx'));
  // … mit deutschen Gegenstandsnamen und Link in die Wissens-DB
  fs.copyFileSync(path.join(__dirname, 'konsole.js'), path.join(root, 'backend/routes/konsole.js'));
  patch('backend/server.js', [
    ["app.use('/api/weltstatistik', authenticateToken, require('./routes/weltstatistik'));",
      "app.use('/api/weltstatistik', authenticateToken, require('./routes/weltstatistik'));\napp.use('/api/konsole', authenticateToken, require('./routes/konsole'));", 'replace'],
  ]);
  patch('frontend/src/api.js', [
    ["  getScheduledTasks:    ()        => request('GET',    '/api/scheduled-tasks'),",
      "  konsoleNamen:             (namen) => request('GET',    `/api/konsole/namen?n=${encodeURIComponent(namen.join('|'))}`),\n  konsoleBereiche:          ()      => request('GET',    '/api/konsole/bereiche'),\n", 'before'],
  ]);

  // ------------------------------------------------------------ 3. Aufräumen
  // Einstellungen: Discord-Abschnitt (kein Webhook gesetzt)
  patch('frontend/src/components/SettingsPage.jsx', [
    [/\n  \{\n    section: 'Discord Alerts',[\s\S]*?\n  \},(?=\n  \{\n    section:|\n\];)/, ''],
  ]);
  // Schnellvorlagen der Ankündigung auf Deutsch
  patch('frontend/src/components/AnnouncePage.jsx', [
    ["const TEMPLATES = [\n  'Server restart in 15 minutes',\n  'Server restart in 5 minutes',\n  'Maintenance starting soon — please log out',\n  'Event starting now — head to Dalaran!',\n];",
      "const TEMPLATES = [\n  'Neustart der Welt in 15 Minuten.',\n  'Neustart der Welt in 5 Minuten – bitte an einem sicheren Ort ausloggen.',\n  'Die Wartung beginnt gleich – bitte ausloggen.',\n  'Ein Ereignis beginnt jetzt!',\n];", 'replace'],
  ]);
  // Zusammengelegte Seiten: eine Seite mit Reitern, die alten Seiten bleiben als Reiter (Adressen versteckt)
  fs.copyFileSync(path.join(__dirname, 'Reiterseite.jsx'), path.join(root, 'frontend/src/components/Reiterseite.jsx'));
  const z = [
    ['announce', '<AnnouncePage />', "[['Ankündigung', <AnnouncePage />], ['Rundrufe', <AutobroadcastPage />]]"],
    ['bans', '<BansPage />', "[['Sperren', <BansPage />], ['Stummschaltungen', <MutesPage />]]"],
    ['bugreports', '<BugReportsPage />', "[['Fehler', <BugReportsPage />], ['Lag', <LagReportsPage />], ['Spam', <SpamReportsPage />]]"],
    ['audit-log', '<AuditLogPage />', "[['Protokoll', <AuditLogPage />], ['Sitzungen', <SessionsPage />]]"],
    ['alerts', '<AlertsPage />', "[['Warnungen', <AlertsPage />], ['Systemzustand', <HealthCheckPage />]]"],
    ['config', '<ConfigPage />', "[['Wirksame Werte', <KonfigurationPage />], ['Dateien im Repo (Rohtext)', <ConfigPage />]]"],
  ];
  const lay = 'frontend/src/components/Layout.jsx';
  let s = fs.readFileSync(path.join(root, lay), 'utf8');
  for (const [id, alt, neu] of z) {
    const re = new RegExp(`(\\{page === '${id}'\\s*&& )${alt.replace(/[/]/g, '\\/')}\\}`);
    if (!re.test(s)) throw new Error(`Layout.jsx: Seite ${id} (${alt}) nicht gefunden`);
    s = s.replace(re, (m, a) => `${a}<Reiterseite reiter={${neu}} />}`);
  }
  s = s.replace(/^(import [^\n]+\n)/, (m) => m + "import Reiterseite from './Reiterseite.jsx';\nimport Kurzstatus from './Kurzstatus.jsx';\nimport TicketboardPage from './TicketboardPage.jsx';\nimport KonfigurationPage from './KonfigurationPage.jsx';\nimport WeltStatistikPage from './WeltStatistikPage.jsx';\n");
  fs.writeFileSync(path.join(root, lay), s);
  console.log('Silberwacht SW-291: Sicherheit, Fehler und Aufräumen eingebaut');
};
