// Kurzstatus für die Fußzeile der Seitenleiste (SW-291/SW-293): Zeitalter, Kapitel mit Titel und Höchststufe, echte
// Spieler und Bots online. Für jede GM-Stufe lesbar, 60 s gemerkt.
// Quellen: Soll = phase.json/kapitel.json (abgeleitet von SW_PHASE in .env, geschrieben von sw-erweiterung.sh &
// Co.); Ist = die laufende Welt selbst (SOAP „.kapitel“: Titel und Höchststufe, mit denen sie gestartet ist).
// Weichen beide ab, steht abweichung=true – die Fußzeile wird rot (läuft die Welt noch mit dem alten Kapitel?).
const express = require('express');
const fs = require('fs');
const http = require('http');
const { charPool } = require('../db');

const router = express.Router();
// Echte Spieler (SW-305): kein Zufallsbot, kein Auktionshaus-Bot (AHBOT/Patchova), kein Nachtspuk-Geist, kein Prüfkonto –
// dieselbe Regel wie sw_echt_sql() in dienste/cms/features/_widgets.php (und ECHT_SQL in kurzstatus.js/sw291.js).
const ECHT_SQL = "UPPER(a.username) NOT LIKE 'RNDBOT%' AND UPPER(a.username) <> 'AHBOT' AND UPPER(a.username) NOT LIKE 'SPUK%' AND UPPER(a.username) NOT LIKE 'SWPRUEF%'";
let merk = { t: 0, d: null };

function json(p) {
  try { return JSON.parse(fs.readFileSync(p, 'utf8')); } catch { return null; }
}
function stufe(ph) {   // wie ps_cap in sw: 60_x/70_x/80_x → 60/70/80, sonst die zweite Zahl
  const t = String(ph || '').split('_');
  if (['60', '70', '80'].includes(t[0])) return Number(t[0]);
  return Number(t[1]) || null;
}
const vermittler = require('./soap-vermittler');
function soap(cmd) {
  if (vermittler.aktiv()) return vermittler.befehl(cmd, 8000);
  const e = process.env;
  const body = `<?xml version="1.0" encoding="utf-8"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns1="urn:AC"><SOAP-ENV:Body><ns1:executeCommand><command>${cmd}</command></ns1:executeCommand></SOAP-ENV:Body></SOAP-ENV:Envelope>`;
  return new Promise((resolve, reject) => {
    const req = http.request({
      host: e.SOAP_HOST || 'world', port: Number(e.SOAP_PORT || 7878), method: 'POST', path: '/',
      auth: `${e.SOAP_USER}:${e.SOAP_PASS}`, timeout: 8000,
      headers: { 'Content-Type': 'text/xml; charset=utf-8', 'Content-Length': Buffer.byteLength(body) },
    }, (res) => {
      let d = '';
      res.setEncoding('utf8');
      res.on('data', (c) => (d += c));
      res.on('end', () => {
        const m = d.match(/<result>([\s\S]*?)<\/result>/);
        if (res.statusCode === 200 && m) return resolve(m[1].replace(/&#xD;/g, '').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>'));
        reject(new Error(`SOAP ${res.statusCode}`));
      });
    });
    req.on('timeout', () => req.destroy(new Error('Zeitüberschreitung')));
    req.on('error', reject);
    req.end(body);
  });
}

router.get('/', async (req, res) => {
  if (merk.d && Date.now() - merk.t < 60000) return res.json(merk.d);
  const phase = (json('/srv/einstellungen/phase.json') || {}).phase || null;
  const kapitel = (json('/srv/wartung/kapitel.json') || {}).kapitel || [];
  const kap = kapitel.find((k) => k.phase === phase) || {};
  const cap = stufe(phase);
  const d = { phase, titel: kap.titel || null, stufe: cap,
    zeitalter: cap == null ? null : cap <= 60 ? 'Classic' : cap <= 70 ? 'TBC' : 'WotLK',
    spieler: null, bots: null, welt: null, abweichung: false };
  // Ist: was die laufende Welt sagt
  try {
    const t = (await soap('kapitel')).replace(/\|c[0-9a-fA-F]{8}|\|r/g, '');
    const titelZeile = t.split('\n')[1] || '';
    const welt = { titel: (titelZeile.split(' – ')[0] || '').trim() || null, stufe: Number((t.match(/Höchststufe (\d+)/) || [])[1]) || null };
    welt.phase = (kapitel.find((k) => k.titel === welt.titel) || {}).phase || null;
    d.welt = welt;
    d.abweichung = Boolean((welt.stufe && cap && welt.stufe !== cap) || (welt.titel && d.titel && welt.titel !== d.titel));
  } catch { d.welt = { offline: true }; }
  try {
    const auth = process.env.AUTH_DB || 'acore_auth';
    const [[z]] = await charPool.query(
      `SELECT SUM(a.username LIKE 'RNDBOT%') AS bots,
              SUM(${ECHT_SQL}) AS spieler
         FROM characters c JOIN ${auth}.account a ON a.id = c.account WHERE c.online = 1`);
    d.bots = Number(z.bots) || 0;
    d.spieler = Number(z.spieler) || 0;
  } catch { /* ohne Zahlen */ }
  merk = { t: Date.now(), d };
  res.json(d);
});

module.exports = router;
