// Befehl an die Welt über den REST-Vermittler (Dienst soap-api). Der Schlüssel SW_SOAP_API_KEY kommt aus /geheim/env.
// Gibt die Ausgabe als Text zurück, wirft bei Fehlern. Ohne Schlüssel: aktiv() ist false, der Aufrufer nimmt den alten Weg.
const http = require('http');

const aktiv = () => !!process.env.SW_SOAP_API_KEY;

function befehl(cmd, timeoutMs = 15000) {
  const e = process.env;
  const url = new URL((e.SW_SOAP_API_URL || 'http://soap-api:8080').replace(/\/$/, '') + '/befehl');
  const body = JSON.stringify({ befehl: cmd });
  return new Promise((resolve, reject) => {
    const req = http.request({
      host: url.hostname, port: url.port || 80, path: url.pathname, method: 'POST', timeout: timeoutMs,
      headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(body), Authorization: `Bearer ${e.SW_SOAP_API_KEY}` },
    }, (res) => {
      let d = '';
      res.setEncoding('utf8');
      res.on('data', (c) => (d += c));
      res.on('end', () => {
        let j = null;
        try { j = JSON.parse(d); } catch { /* unlesbar */ }
        if (j && j.ok) return resolve(String(j.ausgabe || ''));
        reject(new Error((j && j.fehler) || `Vermittler HTTP ${res.statusCode}`));
      });
    });
    req.on('timeout', () => req.destroy(new Error('Welt antwortet nicht (Zeitüberschreitung)')));
    req.on('error', (err) => reject(new Error(err.code === 'ECONNREFUSED' ? 'Vermittler ist nicht erreichbar' : err.message)));
    req.end(body);
  });
}

module.exports = { aktiv, befehl };
