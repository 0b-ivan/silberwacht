// mod-pbc-Weboberfläche auch unter /begleiter/ der Website (hinter dem WordPress-Login, docker/cms/sw-apps.php).
// Ein Build für beide Wege: gebaut mit "vite build --base=./", API/WebSocket/Bilder über window.SW_PBC_BASE
// ("" auf :8501 im Heimnetz, "/begleiter" auf der Website). Ohne Token geht es unter /begleiter/ zur
// Website-Anmeldung (/begleiter-login/) statt zur Einmalpasswort-Eingabe.
// Aufruf: node apply.js <frontend-Verzeichnis>
const fs = require('fs');
const path = require('path');
const dir = process.argv[2] || '.';

function patch(file, pairs) {
  const p = path.join(dir, file);
  let s = fs.readFileSync(p, 'utf8');
  for (const [from, to, min = 1] of pairs) {
    const n = s.split(from).length - 1;
    if (n < min) throw new Error(`${file}: "${from}" ${n}× gefunden, erwartet ≥ ${min}`);
    s = s.split(from).join(to);
  }
  fs.writeFileSync(p, s);
}

patch('src/api.js', [
  ['fetch(`/api', 'fetch(`${window.SW_PBC_BASE}/api', 10],
  ["fetch('/api", "fetch(window.SW_PBC_BASE + '/api", 3],
]);
if (/fetch\([`']\/api/.test(fs.readFileSync(path.join(dir, 'src/api.js'), 'utf8'))) throw new Error('api.js: /api ohne Präfix übrig');
patch('src/use-websocket.js', [['${window.location.host}/ws', '${window.location.host}${window.SW_PBC_BASE}/ws']]);
patch('src/player-view.jsx', [['`/images/', '`${window.SW_PBC_BASE}/images/']]);
patch('src/app.jsx', [['setView(VIEW.OTP);', '(window.swNoToken && window.swNoToken()) || setView(VIEW.OTP);', 4]]);
patch('index.html', [['</head>', `    <script>
      window.SW_PBC_BASE = location.pathname.indexOf('/begleiter/') === 0 ? '/begleiter' : '';
      // Ohne gültigen Token: einmal zur Website-Anmeldung, die einen Token ausstellt (höchstens alle 30 s, sonst Einmalpasswort)
      window.swNoToken = function () {
        if (!window.SW_PBC_BASE) return false;
        try {
          var last = +(sessionStorage.getItem('sw_pbc_login') || 0);
          if (Date.now() - last < 30000) return false;
          sessionStorage.setItem('sw_pbc_login', String(Date.now()));
        } catch (e) {}
        location.replace('/begleiter-login/');
        return true;
      };
    </script>
  </head>`]]);
console.log('[pbc-web] Unterpfad /begleiter/ eingebaut');
