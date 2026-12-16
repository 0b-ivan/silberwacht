// Admin-Dashboard unter /verwaltung/: auf der Website (hinter dem WordPress-Login, dienste/cms/sw-apps.php) und im
// Heimnetz auf :8091/verwaltung/. API und Socket.IO über denselben Origin unter /verwaltung (Caddy leitet weiter).
// Aufruf: node subpath.js <Dashboard-Quellverzeichnis>
const fs = require('fs');
const path = require('path');
const dir = process.argv[2] || '.';
const BASE = '/verwaltung';

function patch(file, pairs) {
  const p = path.join(dir, file);
  let s = fs.readFileSync(p, 'utf8');
  for (const [from, to] of pairs) {
    if (!s.includes(from)) throw new Error(`${file}: "${from}" nicht gefunden`);
    s = s.split(from).join(to);
  }
  fs.writeFileSync(p, s);
}

const origin = '(typeof window !== "undefined" ? window.location.origin : "http://localhost:3001")';
patch('frontend/vite.config.js', [['plugins: [react()],', `base: '${BASE}/',\n  plugins: [react()],`]]);
patch('frontend/src/api.js', [['`${DEFAULT_PROTOCOL}//${DEFAULT_HOST}:3001`', `${origin} + "${BASE}"`]]);
patch('frontend/src/socket.js', [
  ['`${DEFAULT_PROTOCOL}//${DEFAULT_HOST}:3001`', origin],
  ['io(BASE_URL, { auth: { token } })', `io(BASE_URL, { path: "${BASE}/socket.io", auth: { token } })`],
]);
patch('frontend/src/main.jsx', [['<BrowserRouter>', `<BrowserRouter basename="${BASE}">`]]);
patch('frontend/src/components/Layout.jsx', [['src="../../img/icon.png"', `src="${BASE}/img/icon.png"`]]);
patch('frontend/src/components/Login.jsx', [['src="../../img/icon.png"', `src="${BASE}/img/icon.png"`]]);
patch('frontend/src/components/HomePage.jsx', [["'/img/icon.png'", `'${BASE}/img/icon.png'`]]);
console.log(`[dashboard] Unterpfad ${BASE}/ eingebaut`);
