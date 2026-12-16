// Baut die Seite "Live Map" in Kitzunu/Dashboard ein (läuft im Docker-Build, bricht ab, wenn sich die Stellen ändern).
const fs = require('fs');
const path = require('path');
const root = process.argv[2];

function patch(file, edits) {
  const p = path.join(root, file);
  let s = fs.readFileSync(p, 'utf8');
  for (const [anchor, insert, where] of edits) {
    if (!s.includes(anchor)) throw new Error(`${file}: Stelle nicht gefunden: ${anchor}`);
    s = s.replace(anchor, where === 'before' ? insert + anchor : anchor + insert);
  }
  fs.writeFileSync(p, s);
}

patch('backend/server.js', [
  ["const mutesRoutes            = require('./routes/mutes');", "\nconst livemapRoutes          = require('./routes/livemap');"],
  ["app.use('/api/mutes',            authenticateToken, mutesRoutes);", "\napp.use('/api/livemap',          authenticateToken, livemapRoutes);"],
]);
// Menüeintrag „Weltkarte“ steht in serverplan/apply.js (NAV, Gruppe Welt & Fahrplan)
patch('frontend/src/components/Layout.jsx', [
  ["import MutesPage from './MutesPage.jsx';", "\nimport LivemapPage from './LivemapPage.jsx';"],
  ["        {page === 'mutes'         && <MutesPage />}", "\n        {page === 'livemap'       && <LivemapPage />}"],
]);
fs.copyFileSync(path.join(__dirname, 'livemap.js'), path.join(root, 'backend/routes/livemap.js'));
fs.copyFileSync(path.join(__dirname, 'LivemapPage.jsx'), path.join(root, 'frontend/src/components/LivemapPage.jsx'));
console.log('Live Map eingebaut');
