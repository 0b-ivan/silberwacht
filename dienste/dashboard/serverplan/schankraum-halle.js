// SW-810: Seite „Schankraum-Halle“ – Kanäle, Kategorien, Rollen, Rechte und Bannliste der Haupthalle zentral in der
// Verwaltung (im Chat öffnen die Einstellungen der Halle diese Seite, Web-Patch 0034). Die Verwaltung spricht als
// Systemnutzer „Silberwacht“ (Besitzer der Halle) direkt mit der Chat-API im Docker-Netz; angemeldet wird über die
// Tor-Route (SW_SCHANKRAUM_TOR, Backend-Patch 0001) wie werkzeuge/schankraum_grundgeruest.py.
// Die Rollen Verwaltung/Spielleitung/Allianz/Horde und die Gildenrollen/-kanäle verwaltet der Dienst schankraum-abgleich:
// sie lassen sich hier nicht umbenennen oder löschen. „Vorlage anwenden“ setzt Halle, Rollen und Kanäle der Vorlage zurück.
const express = require('express');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');

const router = express.Router();
const API = process.env.SW_SCHANKRAUM_API || 'http://schankraum-api:14702';
// Geheimnis/ID aus der Umgebung, sonst bei Bedarf aus daten/schankraum (unter /schankraum eingebunden): init und Abgleich schreiben die Dateien
// erst nach dem Start des Dashboards, ein Neuanlegen des Containers soll dafür nicht nötig sein.
function envLesen(name) {
  if (process.env[name]) return process.env[name];
  for (const f of ['geheim-tor.env', 'schankraum.env']) {
    try {
      for (const z of require('fs').readFileSync('/schankraum/' + f, 'utf8').split('\n')) {
        const m = z.match(/^([A-Z0-9_]+)=(.*)$/);
        if (m && m[1] === name) return m[2].trim().replace(/^["']|["']$/g, '');
      }
    } catch { /* Datei fehlt noch */ }
  }
  return '';
}
const FEST = ['Verwaltung', 'Spielleitung', 'Allianz', 'Horde'];
const ID = /^[0-9A-HJKMNP-TV-Z]{26}$/;

// Rechte der Halle (crates/core/permissions/src/models/channel.rs), Reihenfolge = Anzeige
const RECHTE = [
  ['ViewChannel', 20, 'Kanal sehen', 'kanal'], ['ReadMessageHistory', 21, 'Verlauf lesen', 'kanal'],
  ['SendMessage', 22, 'Schreiben', 'kanal'], ['SendEmbeds', 26, 'Vorschauen senden', 'kanal'],
  ['UploadFiles', 27, 'Dateien hochladen', 'kanal'], ['React', 29, 'Reagieren', 'kanal'],
  ['MentionEveryone', 37, '@alle erwähnen', 'kanal'], ['MentionRoles', 38, 'Rollen erwähnen', 'kanal'],
  ['UseExternalEmojis', 41, 'Fremde Emojis', 'kanal'], ['Masquerade', 28, 'Maskieren (Brücke)', 'kanal'],
  ['BypassSlowmode', 39, 'Langsamen Modus umgehen', 'kanal'], ['ManageMessages', 23, 'Nachrichten verwalten', 'kanal'],
  ['ManageWebhooks', 24, 'Webhooks verwalten', 'kanal'], ['InviteOthers', 25, 'Einladen', 'kanal'],
  ['Connect', 30, 'Sprache: beitreten', 'kanal'], ['Speak', 31, 'Sprache: sprechen', 'kanal'],
  ['Video', 32, 'Sprache: Video', 'kanal'], ['Listen', 36, 'Sprache: zuhören', 'kanal'],
  ['MuteMembers', 33, 'Sprache: stummschalten', 'kanal'], ['DeafenMembers', 34, 'Sprache: taubstellen', 'kanal'],
  ['MoveMembers', 35, 'Sprache: verschieben', 'kanal'],
  ['ManageChannel', 0, 'Kanäle verwalten', 'halle'], ['ManageServer', 1, 'Halle verwalten', 'halle'],
  ['ManagePermissions', 2, 'Rechte verwalten', 'halle'], ['ManageRole', 3, 'Rollen verwalten', 'halle'],
  ['ManageCustomisation', 4, 'Emojis verwalten', 'halle'], ['KickMembers', 6, 'Hinauswerfen', 'halle'],
  ['BanMembers', 7, 'Bannen', 'halle'], ['TimeoutMembers', 8, 'Auszeit geben', 'halle'],
  ['AssignRoles', 9, 'Rollen vergeben', 'halle'], ['ChangeNickname', 10, 'Eigenen Spitznamen ändern', 'halle'],
  ['ManageNicknames', 11, 'Spitznamen verwalten', 'halle'], ['ChangeAvatar', 12, 'Eigenes Hallenbild', 'halle'],
  ['RemoveAvatars', 13, 'Hallenbilder entfernen', 'halle'], ['ViewAuditLogs', 40, 'Protokoll sehen', 'halle'],
].map(([name, bit, text, art]) => ({ name, wert: 2 ** bit, text, art }));

let sitzung = '';
async function anmelden() {
  if (envLesen('SW_SCHANKRAUM_TOR').length < 16) throw Object.assign(new Error('SW_SCHANKRAUM_TOR fehlt in der Verwaltung (compose.schankraum.yaml)'), { status: 503 });
  const r = await fetch(`${API}/auth/session/silberwacht`, {
    method: 'POST', headers: { 'X-Sw-Schluessel': envLesen('SW_SCHANKRAUM_TOR'), 'X-Sw-Nutzer': '0', 'X-Sw-Name': 'Silberwacht' },
    signal: AbortSignal.timeout(15000),
  });
  const j = await r.json().catch(() => ({}));
  if (j.result !== 'Success') throw Object.assign(new Error(`Systemnutzer nicht angemeldet (${r.status})`), { status: 502 });
  sitzung = j.token;
}

/** Anfrage an die Chat-API als Systemnutzer (Sitzung wird gemerkt, bei 401 einmal neu) */
async function chat(methode, pfad, daten, nochmal = false, versuch = 0) {
  if (!sitzung) await anmelden();
  const r = await fetch(API + pfad, {
    method: methode, headers: { 'x-session-token': sitzung, ...(daten !== undefined ? { 'Content-Type': 'application/json' } : {}) },
    body: daten !== undefined ? JSON.stringify(daten) : undefined, signal: AbortSignal.timeout(20000),
  });
  if (r.status === 401 && !nochmal) { sitzung = ''; return chat(methode, pfad, daten, true, versuch); }
  // Ratenbegrenzung der Chat-API: warten wie angegeben, höchstens 5 Mal
  if (r.status === 429 && versuch < 5) {
    const j = await r.json().catch(() => ({}));
    await new Promise((ok) => setTimeout(ok, Math.min(10000, (j.retry_after || 1000) + 200)));
    return chat(methode, pfad, daten, nochmal, versuch + 1);
  }
  if (r.status === 204) return null;
  const text = await r.text();
  let j = null;
  try { j = text ? JSON.parse(text) : null; } catch { /* kein JSON */ }
  if (!r.ok) {
    const grund = j?.type ? `${j.type}${j.permission ? ` (${j.permission})` : ''}${j.error ? `: ${j.error}` : ''}` : text.slice(0, 200);
    throw Object.assign(new Error(`Chat-API ${r.status}: ${grund}`), { status: r.status === 404 ? 404 : 400 });
  }
  return j;
}

const halle = () => {
  const HALLE = envLesen('SW_SCHANKRAUM_HAUPTHALLE');
  if (!ID.test(HALLE)) throw Object.assign(new Error('Keine Haupthalle (data/schankraum.env fehlt – Vorlage anwenden, dann Verwaltung neu erzeugen)'), { status: 503 });
  return HALLE;
};
const pruefId = (id) => { if (!ID.test(String(id || ''))) throw Object.assign(new Error('Ungültige ID'), { status: 400 }); return id; };
const bits = (x) => { const n = Number(x); if (!Number.isSafeInteger(n) || n < 0) throw Object.assign(new Error('Ungültige Rechte'), { status: 400 }); return n; };
const ueberschreibung = (b) => ({ allow: bits(b?.allow ?? 0), deny: bits(b?.deny ?? 0) });
const gildenRolle = (name) => /^Gilde\b/i.test(name || '');

// Ausführen mit Fehlerweitergabe und Eintrag ins Verwaltungsprotokoll
const tun = (aktion, fn) => async (req, res) => {
  try {
    const out = await fn(req);
    if (aktion) audit(req, `schankraum.halle.${aktion}`, typeof out?.protokoll === 'string' ? out.protokoll : '');
    res.json({ ok: true, ...(out?.daten ? { daten: out.daten } : {}) });
  } catch (e) { res.status(e.status || 500).json({ error: e.message }); }
};

// GET /api/schankraum-halle – Halle mit Kanälen, Rollen, Bannliste und Rechteliste
router.get('/', requireGMLevel(3), async (req, res) => {
  try {
    const id = halle();
    const s = await chat('GET', `/servers/${id}?include_channels=true`);
    const server = s.server || s;
    const bann = await chat('GET', `/servers/${id}/bans`).catch(() => ({ users: [], bans: [] }));
    const nutzer = Object.fromEntries((bann.users || []).map((u) => [u._id || u.id, u]));
    // SW-825: Chat-Bots des Systemkontos (Cain, Hüter, Brücke …) – im Chat-Client gibt es „Meine Bots“ nicht mehr
    const bots = await chat('GET', '/bots/@me').catch(() => ({ bots: [], users: [] }));
    const botNutzer = Object.fromEntries((bots.users || []).map((u) => [u._id || u.id, u]));
    res.json({
      halle: {
        id: server._id, name: server.name, beschreibung: server.description || '', standard: server.default_permissions,
        kategorien: server.categories || [], rollen: Object.entries(server.roles || {}).map(([rid, r]) => ({
          id: rid, name: r.name, farbe: r.colour || '', hervorheben: !!r.hoist, rang: r.rank ?? 0,
          rechte: { allow: r.permissions?.a ?? 0, deny: r.permissions?.d ?? 0 },
          fest: FEST.includes(r.name), gilde: gildenRolle(r.name),
        })).sort((a, b) => a.rang - b.rang),
      },
      kanaele: (s.channels || []).filter((c) => c.channel_type === 'TextChannel' || c.channel_type === 'VoiceChannel' || c.voice)
        .map((c) => ({
          id: c._id, name: c.name, beschreibung: c.description || '', art: c.voice || c.channel_type === 'VoiceChannel' ? 'Voice' : 'Text',
          langsam: c.slowmode || 0, erwachsen: !!c.nsfw, standard: c.default_permissions ? { allow: c.default_permissions.a, deny: c.default_permissions.d } : null,
          rollen: Object.fromEntries(Object.entries(c.role_permissions || {}).map(([rid, o]) => [rid, { allow: o.a, deny: o.d }])),
        })),
      bann: (bann.bans || []).map((b) => {
        const uid = b._id?.user || b.id?.user;
        const u = nutzer[uid] || {};
        return { nutzer: uid, name: u.username ? `${u.username}#${u.discriminator}` : uid, grund: b.reason || '' };
      }),
      bots: (bots.bots || []).map((b) => {
        const u = botNutzer[b._id] || {};
        return { id: b._id, name: u.display_name || u.username || b._id, kennung: u.username ? `${u.username}#${u.discriminator}` : '',
          oeffentlich: !!b.public, online: !!u.online };
      }).sort((a, b) => a.name.localeCompare(b.name, 'de')),
      rechte: RECHTE,
    });
  } catch (e) { res.status(e.status || 502).json({ error: e.message }); }
});

// ---- Kanäle
// POST /kanal { name, art: Text|Voice, beschreibung, kategorie }
router.post('/kanal', requireGMLevel(3), tun('kanal.neu', async (req) => {
  const id = halle();
  const name = String(req.body?.name || '').trim().slice(0, 32);
  if (!name) throw Object.assign(new Error('Name fehlt'), { status: 400 });
  const art = req.body?.art === 'Voice' ? 'Voice' : 'Text';
  const k = await chat('POST', `/servers/${id}/channels`, { type: art, name, description: String(req.body?.beschreibung || '').slice(0, 1024) || undefined });
  const kat = String(req.body?.kategorie || '');
  if (kat) {
    const s = await chat('GET', `/servers/${id}`);
    const kategorien = (s.categories || []).map((c) => ({ ...c, channels: c.id === kat ? [...c.channels, k._id] : c.channels }));
    await chat('PATCH', `/servers/${id}`, { categories: kategorien });
  }
  return { protokoll: `${name} (${art})`, daten: { id: k._id } };
}));

// PATCH /kanal/:id { name?, beschreibung?, langsam?, erwachsen? }
router.patch('/kanal/:id', requireGMLevel(3), tun('kanal.aendern', async (req) => {
  const b = req.body || {};
  const d = { remove: [] };
  if (b.name !== undefined) { d.name = String(b.name).trim().slice(0, 32); if (!d.name) throw Object.assign(new Error('Name fehlt'), { status: 400 }); }
  if (b.beschreibung !== undefined) { const t = String(b.beschreibung).slice(0, 1024); if (t) d.description = t; else d.remove.push('Description'); }
  if (b.langsam !== undefined) d.slowmode = Math.max(0, Math.min(21600, Number(b.langsam) || 0));
  if (b.erwachsen !== undefined) d.nsfw = !!b.erwachsen;
  if (!d.remove.length) delete d.remove;
  await chat('PATCH', `/channels/${pruefId(req.params.id)}`, d);
  return { protokoll: `${req.params.id} ${Object.keys(d).join(',')}` };
}));

// DELETE /kanal/:id
router.delete('/kanal/:id', requireGMLevel(3), tun('kanal.loeschen', async (req) => {
  const kid = pruefId(req.params.id);
  await chat('DELETE', `/channels/${kid}`);
  // die Chat-API lässt die ID in der Kategorie stehen
  const s = await chat('GET', `/servers/${halle()}`);
  if ((s.categories || []).some((c) => c.channels.includes(kid))) {
    await chat('PATCH', `/servers/${halle()}`, { categories: s.categories.map((c) => ({ ...c, channels: c.channels.filter((x) => x !== kid) })) });
  }
  return { protokoll: kid };
}));

// PUT /kanal/:id/rechte/:rolle { allow, deny } – rolle = Rollen-ID oder „alle“
router.put('/kanal/:id/rechte/:rolle', requireGMLevel(3), tun('kanal.rechte', async (req) => {
  const k = pruefId(req.params.id);
  const o = ueberschreibung(req.body);
  if (req.params.rolle === 'alle') await chat('PUT', `/channels/${k}/permissions/default`, { permissions: o });
  else await chat('PUT', `/channels/${k}/permissions/${pruefId(req.params.rolle)}`, { permissions: o });
  return { protokoll: `${k} ${req.params.rolle} +${o.allow} −${o.deny}` };
}));

// PUT /kategorien { kategorien: [{ id, title, channels: [] }] } – Reihenfolge, Zuordnung, neue/umbenannte Kategorien
router.put('/kategorien', requireGMLevel(3), tun('kategorien', async (req) => {
  const liste = Array.isArray(req.body?.kategorien) ? req.body.kategorien : null;
  if (!liste) throw Object.assign(new Error('Kategorien fehlen'), { status: 400 });
  const kategorien = liste.map((c) => ({
    id: String(c.id || '').slice(0, 32) || Math.random().toString(36).slice(2, 10).toUpperCase(),
    title: String(c.title || '').trim().slice(0, 32) || 'Ohne Namen',
    channels: (c.channels || []).filter((x) => ID.test(x)),
  }));
  await chat('PATCH', `/servers/${halle()}`, { categories: kategorien });
  return { protokoll: kategorien.map((c) => `${c.title}(${c.channels.length})`).join(', ') };
}));

// ---- Rollen
router.post('/rolle', requireGMLevel(3), tun('rolle.neu', async (req) => {
  const name = String(req.body?.name || '').trim().slice(0, 32);
  if (!name) throw Object.assign(new Error('Name fehlt'), { status: 400 });
  if (FEST.includes(name) || gildenRolle(name)) throw Object.assign(new Error(`„${name}“ vergibt der Abgleich selbst`), { status: 400 });
  const r = await chat('POST', `/servers/${halle()}/roles`, { name });
  return { protokoll: name, daten: { id: r.id } };
}));

async function rolle(rid) {
  const s = await chat('GET', `/servers/${halle()}`);
  const r = (s.roles || {})[pruefId(rid)];
  if (!r) throw Object.assign(new Error('Rolle nicht gefunden'), { status: 404 });
  return r;
}

// PATCH /rolle/:id { name?, farbe?, hervorheben? }
router.patch('/rolle/:id', requireGMLevel(3), tun('rolle.aendern', async (req) => {
  const r = await rolle(req.params.id);
  const b = req.body || {};
  const d = { remove: [] };
  if (b.name !== undefined && b.name !== r.name) {
    if (FEST.includes(r.name) || gildenRolle(r.name)) throw Object.assign(new Error(`„${r.name}“ verwaltet der Abgleich – Name bleibt`), { status: 400 });
    d.name = String(b.name).trim().slice(0, 32);
    if (!d.name) throw Object.assign(new Error('Name fehlt'), { status: 400 });
  }
  if (b.farbe !== undefined) { const f = String(b.farbe).trim(); if (f) d.colour = f.slice(0, 128); else d.remove.push('Colour'); }
  if (b.hervorheben !== undefined) d.hoist = !!b.hervorheben;
  if (!d.remove.length) delete d.remove;
  await chat('PATCH', `/servers/${halle()}/roles/${req.params.id}`, d);
  return { protokoll: `${r.name} ${Object.keys(d).join(',')}` };
}));

router.delete('/rolle/:id', requireGMLevel(3), tun('rolle.loeschen', async (req) => {
  const r = await rolle(req.params.id);
  if (FEST.includes(r.name) || gildenRolle(r.name)) throw Object.assign(new Error(`„${r.name}“ verwaltet der Abgleich – nicht löschbar`), { status: 400 });
  await chat('DELETE', `/servers/${halle()}/roles/${req.params.id}`);
  return { protokoll: r.name };
}));

// PUT /rolle/:id/rechte { allow, deny } – Rechte der Rolle in der ganzen Halle
router.put('/rolle/:id/rechte', requireGMLevel(3), tun('rolle.rechte', async (req) => {
  const o = ueberschreibung(req.body);
  await chat('PUT', `/servers/${halle()}/permissions/${pruefId(req.params.id)}`, { permissions: o });
  return { protokoll: `${req.params.id} +${o.allow} −${o.deny}` };
}));

// PUT /standardrechte { rechte } – was jedes Mitglied ohne Rolle in der Halle darf
router.put('/standardrechte', requireGMLevel(3), tun('standardrechte', async (req) => {
  const n = bits(req.body?.rechte);
  await chat('PUT', `/servers/${halle()}/permissions/default`, { permissions: n });
  return { protokoll: String(n) };
}));

// PUT /rollen/rang { ids: [] } – Reihenfolge (oben = höchster Rang)
router.put('/rollen/rang', requireGMLevel(3), tun('rollen.rang', async (req) => {
  const ids = (req.body?.ids || []).filter((x) => ID.test(x));
  await chat('PATCH', `/servers/${halle()}/roles/ranks`, { ranks: ids });
  return { protokoll: ids.join(',') };
}));

// ---- Bannliste
router.delete('/bann/:nutzer', requireGMLevel(3), tun('bann.aufheben', async (req) => {
  await chat('DELETE', `/servers/${halle()}/bans/${pruefId(req.params.nutzer)}`);
  return { protokoll: req.params.nutzer };
}));

module.exports = router;
