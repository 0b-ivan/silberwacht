// Weltkarte (Playermap 2.0) im Dashboard, Seite "Live Map":
//   GET /api/livemap            Live-Positionen aller Online-Charaktere (Spieler und Bots), Belagerungen, Nemesis
//   GET /api/livemap/char/:guid Profil: Ausrüstung, Berufe, Spielzeit, Persönlichkeit, Chronik + Account und Gold
// Quellen: sw_livemap (lua_scripts/Livemap.lua), sw_livemap_events (mod-sw-livemap), character_nemesis u. a.
const express = require('express');
const { requireGMLevel } = require('../middleware/auth');
const { authPool } = require('../db');

const router = express.Router();

const PROFESSIONS = {
  164: 'Schmiedekunst', 165: 'Lederverarbeitung', 171: 'Alchemie', 182: 'Kräuterkunde', 186: 'Bergbau',
  197: 'Schneiderei', 202: 'Ingenieurskunst', 333: 'Verzauberkunst', 393: 'Kürschnerei',
  755: 'Juwelierskunst', 773: 'Inschriftenkunde', 129: 'Erste Hilfe', 185: 'Kochkunst', 356: 'Angeln',
};
const SLOTS = ['Kopf', 'Hals', 'Schultern', 'Hemd', 'Brust', 'Taille', 'Beine', 'Füße', 'Handgelenke', 'Hände',
  'Finger', 'Finger', 'Schmuck', 'Schmuck', 'Rücken', 'Waffenhand', 'Schildhand', 'Distanz', 'Wappenrock'];
const AFFIXES = [[1, 'Vampirisch'], [2, 'Flink'], [4, 'Koloss'], [8, 'Wild'], [16, 'Zauberschutz'], [32, 'Wütend'], [64, 'Regenerierend'],
  [128, 'Feuerfest'], [256, 'Frostfest'], [512, 'Schattenfest'], [1024, 'Arkanfest'], [2048, 'Naturfest'], [4096, 'Lichtfest'], [8192, 'Dickhäutig']]; // ab 128: gelernte Eigenschaften (Patch 0003)

// Fehlende Tabellen (Modul/Skript nicht geladen) liefern einfach nichts
async function rows(pool, sql, args = []) {
  try {
    const [r] = await pool.query(sql, args);
    return r;
  } catch (err) {
    if (err.code === 'ER_NO_SUCH_TABLE') return [];
    throw err;
  }
}

// mod-ollama-chat speichert Texte doppelt kodiert ("wÃ¼rde")
function fixText(s) {
  if (!s || !/[ÃÂ][\u0080-¿]/.test(s)) return s || '';
  const fixed = Buffer.from(s, 'latin1').toString('utf8');
  return fixed.includes('�') ? s : fixed;
}

async function itemNames(worldPool, entries) {
  if (!entries.length) return {};
  const r = await rows(worldPool,
    `SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.Quality, t.ItemLevel
     FROM item_template t LEFT JOIN item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
     WHERE t.entry IN (?)`, [entries]);
  return Object.fromEntries(r.map((x) => [x.entry, x]));
}

async function creatureNames(worldPool, entries) {
  if (!entries.length) return {};
  const r = await rows(worldPool,
    `SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name
     FROM creature_template t LEFT JOIN creature_template_locale l ON l.entry = t.entry AND l.locale = 'deDE'
     WHERE t.entry IN (?)`, [entries]);
  return Object.fromEntries(r.map((x) => [x.entry, x.name]));
}

// Aussehen und sichtbare Ausrüstung für die 3D-Ansicht (wie sw_p_model_data auf der Website).
// appearance.json (werkzeuge/model_data.py) liegt im Kachelordner, im Container unter /srv/livemap/tiles.
let appearance = null;
function appearanceMap() {
  if (appearance) return appearance;
  try {
    appearance = JSON.parse(require('fs').readFileSync((process.env.SW_LIVEMAP_TILES_DIR || '/srv/livemap/tiles') + '/appearance.json', 'utf8'));
  } catch (e) {
    appearance = {};
  }
  return appearance;
}

async function modelData(req, guid, cls) {
  const map = appearanceMap();
  if (!Object.keys(map).length) return null;
  const [c] = await rows(req.charPool, 'SELECT race, gender, skin, face, hairStyle, hairColor, facialStyle FROM characters WHERE guid = ?', [guid]);
  if (!c) return null;
  const eq = await rows(req.charPool,
    `SELECT ci.slot, ii.itemEntry, tm.FakeEntry FROM character_inventory ci JOIN item_instance ii ON ii.guid = ci.item
     LEFT JOIN custom_transmogrification tm ON tm.GUID = ci.item
     WHERE ci.guid = ? AND ci.bag = 0 AND ci.slot IN (0, 2, 3, 4, 5, 6, 7, 8, 9, 14, 15, 16, 17, 18)`, [guid]);
  const entries = [...new Set(eq.flatMap((e) => [e.itemEntry, e.FakeEntry]).filter((x) => x > 1))];
  const inv = entries.length ? Object.fromEntries((await rows(req.worldPool,
    'SELECT entry, InventoryType FROM item_template WHERE entry IN (?)', [entries])).map((t) => [t.entry, t.InventoryType])) : {};
  const items = [];
  for (const e of eq) {
    if (e.slot === 17 && cls !== 3) continue;          // Fernkampfwaffe nur beim Jäger sichtbar
    if (e.FakeEntry === 1) continue;                   // per Transmog ausgeblendet
    const entry = e.FakeEntry > 1 ? e.FakeEntry : e.itemEntry;
    if (entry === 5976) continue;                      // Gildenwappenrock
    if (map[entry] && inv[entry] !== undefined) items.push([inv[entry], map[entry]]);
  }
  return { ...c, items };
}

router.get('/', requireGMLevel(1), async (req, res) => {
  try {
    const live = await rows(req.charPool,
      `SELECT guid, name, is_bot, map, zone, area, x, y, level, class, race, gender, hp, combat, dead, leader, guild, upd
       FROM sw_livemap WHERE upd >= UNIX_TIMESTAMP() - 15`);
    let now = 0;
    const players = live.map((r) => {
      now = Math.max(now, r.upd);
      return {
        guid: r.guid, name: r.name, bot: r.is_bot === 1, geist: r.is_bot === 2, map: r.map, zone: r.zone, area: r.area,
        x: r.x, y: r.y, level: r.level, class: r.class, race: r.race, gender: r.gender,
        hp: r.hp, combat: !!r.combat, dead: !!r.dead, leader: r.leader, guild: r.guild,
      };
    });
    const events = (await rows(req.charPool,
      `SELECT type, city, name, active, cinematic, remaining, attackers, defenders, attacker_bots, defender_bots
       FROM sw_livemap_events WHERE upd >= UNIX_TIMESTAMP() - 15`)).map((e) => ({
      type: e.type, city: e.city, name: e.name, active: !!e.active, cinematic: !!e.cinematic, remaining: e.remaining,
      attackers: e.attackers, defenders: e.defenders, attackerBots: e.attacker_bots, defenderBots: e.defender_bots,
    }));
    const nem = await rows(req.charPool,
      `SELECT n.guid, n.creature_entry, n.map_id, n.zone_id, n.pos_x, n.pos_y, n.rank, n.affix_mask, n.last_seen_at, c.name AS target
       FROM character_nemesis n LEFT JOIN characters c ON c.guid = n.nemesis_target_guid`);
    const cn = await creatureNames(req.worldPool, [...new Set(nem.map((n) => n.creature_entry))]);
    const nemeses = nem.map((n) => ({
      id: n.guid, name: cn[n.creature_entry] || `Kreatur ${n.creature_entry}`, map: n.map_id, zone: n.zone_id,
      x: n.pos_x, y: n.pos_y, rank: n.rank, affixes: AFFIXES.filter(([b]) => n.affix_mask & b).map(([, a]) => a),
      seen: n.last_seen_at, target: n.target || '',
    }));
    const feedRows = await rows(req.charPool,
      `SELECT id, ts, type, guid, name, is_bot, class, level, map, zone, x, y, target_entry, target_guid, target_name, target_bot, value
       FROM sw_livemap_feed WHERE ts >= UNIX_TIMESTAMP() - 86400 ORDER BY id DESC LIMIT 60`);
    const crEntries = [...new Set(feedRows.filter((f) => ['rare', 'boss', 'elite', 'death'].includes(f.type)).map((f) => f.target_entry))];
    const qEntries = [...new Set(feedRows.filter((f) => f.type === 'quest').map((f) => f.target_entry))];
    const crNames = await creatureNames(req.worldPool, crEntries);
    const qNames = qEntries.length ? Object.fromEntries((await rows(req.worldPool,
      `SELECT q.ID, COALESCE(NULLIF(l.Title, ''), q.LogTitle) AS t FROM quest_template q
       LEFT JOIN quest_template_locale l ON l.ID = q.ID AND l.locale = 'deDE' WHERE q.ID IN (?)`, [qEntries])).map((q) => [q.ID, q.t])) : {};
    const feed = feedRows.map((f) => ({
      id: f.id, ts: f.ts, type: f.type, guid: f.guid, name: f.name, bot: !!f.is_bot, class: f.class, level: f.level,
      map: f.map, zone: f.zone, x: f.x, y: f.y,
      target: f.target_name || (f.type === 'quest' ? qNames[f.target_entry] : crNames[f.target_entry]) || '',
      targetGuid: f.target_guid, value: f.value,
    }));
    const [up] = await rows(authPool,
      `SELECT u.starttime, u.maxplayers, r.name FROM uptime u LEFT JOIN realmlist r ON r.id = u.realmid
       WHERE u.realmid = 1 ORDER BY u.starttime DESC LIMIT 1`);
    const server = up ? { realm: up.name || '', started: up.starttime, maxPlayers: up.maxplayers } : null;
    res.set('Cache-Control', 'no-store').json({ now, players, hidden: 0, events, nemeses, feed, server, scope: 'all' });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// Bestenlisten und Gilden (alle Charaktere; Bots am Accountnamen RNDBOT*)
let topCache = { t: 0, data: null };
router.get('/top', requireGMLevel(1), async (req, res) => {
  try {
    if (topCache.data && Date.now() - topCache.t < 60000) return res.json(topCache.data);
    const accs = Object.fromEntries((await rows(authPool, 'SELECT id, username FROM account')).map((a) => [a.id, a.username]));
    const base = (v, join = '') => `SELECT c.guid, c.name, c.level, c.class, c.race, c.account, ${v} AS v FROM characters c ${join}
      WHERE c.deleteInfos_Account IS NULL AND c.account NOT IN (SELECT id FROM \`${process.env.AUTH_DB || 'acore_auth'}\`.account WHERE username REGEXP '^SPUK[0-9A-F]{10}$')
      ORDER BY v DESC, c.level DESC LIMIT 10`;
    const defs = {
      level: base('c.level * 1000000 + LEAST(c.xp, 999999)'),
      playtime: base('c.totaltime'),
      achievements: base('COALESCE(ach.n, 0)', 'LEFT JOIN (SELECT guid, COUNT(*) AS n FROM character_achievement GROUP BY guid) ach ON ach.guid = c.guid'),
      kills: base('c.totalKills'),
      money: base('c.money'),
      quests: base('COALESCE(q.n, 0)', 'LEFT JOIN (SELECT guid, COUNT(*) AS n FROM character_queststatus_rewarded GROUP BY guid) q ON q.guid = c.guid'),
    };
    const lists = {};
    for (const [k, sql] of Object.entries(defs)) {
      lists[k] = (await rows(req.charPool, sql)).map((r) => ({
        guid: r.guid, name: r.name, level: r.level, class: r.class, race: r.race,
        bot: /^RNDBOT/i.test(accs[r.account] || ''), value: k === 'level' ? r.level : Number(r.v),
      }));
    }
    const guilds = (await rows(req.charPool,
      `SELECT g.guildid, g.name, COUNT(m.guid) AS members, AVG(c.level) AS avg_level, l.name AS leader
       FROM guild g JOIN guild_member m ON m.guildid = g.guildid JOIN characters c ON c.guid = m.guid
       LEFT JOIN characters l ON l.guid = g.leaderguid GROUP BY g.guildid, g.name, l.name ORDER BY members DESC LIMIT 30`))
      .map((g) => ({ id: g.guildid, name: g.name, members: g.members, leader: g.leader || '', avgLevel: Math.round(g.avg_level) }));
    const chars = await rows(req.charPool, 'SELECT account FROM characters WHERE deleteInfos_Account IS NULL');
    const geister = (c) => /^SPUK[0-9A-F]{10}$/i.test(accs[c.account] || '');   // Nachtspuk-Testkonten
    chars.splice(0, chars.length, ...chars.filter((c) => !geister(c)));
    const totals = { characters: chars.length, bots: chars.filter((c) => /^RNDBOT/i.test(accs[c.account] || '')).length };
    topCache = { t: Date.now(), data: { scope: 'all', lists, guilds, totals } };
    res.json(topCache.data);
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

router.get('/char/:guid', requireGMLevel(1), async (req, res) => {
  const guid = parseInt(req.params.guid, 10);
  if (!guid) return res.status(400).json({ error: 'Ungültige GUID' });
  try {
    const [c] = await rows(req.charPool,
      `SELECT guid, account, name, race, class, gender, level, online, totaltime, totalKills, totalHonorPoints, zone, map,
              logout_time, money FROM characters WHERE guid = ?`, [guid]);
    if (!c) return res.status(404).json({ error: 'Unbekannter Charakter' });
    const [acc] = await rows(authPool, 'SELECT username FROM account WHERE id = ?', [c.account]);
    const account = acc ? acc.username : '';
    const [g] = await rows(req.charPool,
      `SELECT g.name, r.rname FROM guild_member m JOIN guild g ON g.guildid = m.guildid
       LEFT JOIN guild_rank r ON r.guildid = m.guildid AND r.rid = m.\`rank\` WHERE m.guid = ?`, [guid]);
    const [ach] = await rows(req.charPool, 'SELECT COUNT(*) AS n FROM character_achievement WHERE guid = ?', [guid]);
    const [qd] = await rows(req.charPool, 'SELECT COUNT(*) AS n FROM character_queststatus_rewarded WHERE guid = ?', [guid]);
    const [qa] = await rows(req.charPool, 'SELECT COUNT(*) AS n FROM character_queststatus WHERE guid = ?', [guid]);
    const prof = await rows(req.charPool,
      'SELECT skill, value, max FROM character_skills WHERE guid = ? AND skill IN (?) ORDER BY value DESC',
      [guid, Object.keys(PROFESSIONS).map(Number)]);
    const eq = await rows(req.charPool,
      `SELECT ci.slot, ii.itemEntry FROM character_inventory ci JOIN item_instance ii ON ii.guid = ci.item
       WHERE ci.guid = ? AND ci.bag = 0 AND ci.slot < 19 ORDER BY ci.slot`, [guid]);
    const names = await itemNames(req.worldPool, [...new Set(eq.map((e) => e.itemEntry))]);
    const raw = eq.length ? Object.fromEntries((await rows(req.worldPool,
      `SELECT entry, InventoryType, class, subclass, armor, dmg_min1, dmg_max1, delay, RequiredLevel, bonding,
              stat_type1, stat_value1, stat_type2, stat_value2, stat_type3, stat_value3, stat_type4, stat_value4, stat_type5, stat_value5,
              stat_type6, stat_value6, stat_type7, stat_value7, stat_type8, stat_value8, stat_type9, stat_value9, stat_type10, stat_value10
       FROM item_template WHERE entry IN (?)`, [[...new Set(eq.map((e) => e.itemEntry))]])).map((t) => {
      const stats = [];
      for (let i = 1; i <= 10; i++) if (t['stat_value' + i]) stats.push([t['stat_type' + i], t['stat_value' + i]]);
      return [t.entry, { inv: t.InventoryType, cls: t.class, sub: t.subclass, armor: t.armor, dmg: [t.dmg_min1, t.dmg_max1],
        delay: t.delay, req: t.RequiredLevel, bond: t.bonding, stats }];
    })) : {};
    let sum = 0;
    let cnt = 0;
    const equipment = eq.map((e) => {
      const t = names[e.itemEntry] || {};
      if (e.slot !== 3 && e.slot !== 18) { sum += t.ItemLevel || 0; cnt++; }
      return { slot: SLOTS[e.slot] || '', entry: e.itemEntry, name: t.name || `#${e.itemEntry}`, quality: t.Quality || 0,
        ilvl: t.ItemLevel || 0, t: raw[e.itemEntry] || null };
    });
    const [p] = await rows(req.charPool,
      `SELECT p.personality, t.prompt FROM mod_ollama_chat_personality p
       LEFT JOIN mod_ollama_chat_personality_templates t ON t.\`key\` = p.personality WHERE p.guid = ?`, [guid]);
    const [ch] = await rows(req.charPool,
      `SELECT chapter, title, chapter_text, created_at, (SELECT COUNT(*) FROM mod_pbc_chronicle WHERE bot_guid = ?) AS total
       FROM mod_pbc_chronicle WHERE bot_guid = ? ORDER BY chapter DESC LIMIT 1`, [guid, guid]);
    const nem = await rows(req.charPool, 'SELECT creature_entry, `rank`, zone_id FROM character_nemesis WHERE nemesis_target_guid = ?', [guid]);
    const cn = await creatureNames(req.worldPool, [...new Set(nem.map((n) => n.creature_entry))]);
    const text = ch ? String(ch.chapter_text) : '';
    res.set('Cache-Control', 'no-store').json({
      guid: c.guid, name: c.name, bot: /^RNDBOT/i.test(account), race: c.race, class: c.class, gender: c.gender,
      level: c.level, online: !!c.online, playtime: c.totaltime, kills: c.totalKills, honor: c.totalHonorPoints,
      zone: c.zone, map: c.map, lastLogout: c.logout_time,
      guild: g ? { name: g.name, rank: g.rname || '' } : null,
      achievements: ach ? ach.n : 0, questsDone: qd ? qd.n : 0, questsActive: qa ? qa.n : 0,
      professions: prof.map((r) => ({ name: PROFESSIONS[r.skill], value: r.value, max: r.max })),
      equipment, avgIlvl: cnt ? Math.round(sum / cnt) : 0,
      personality: p ? { key: p.personality, text: fixText(p.prompt) } : null,
      chronicle: ch ? {
        chapter: ch.chapter, title: ch.title, text: text.length > 1400 ? text.slice(0, 1400) + ' …' : text,
        date: ch.created_at, total: ch.total,
      } : null,
      nemeses: nem.map((n) => ({ name: cn[n.creature_entry] || '', rank: n.rank, zone: n.zone_id })),
      admin: { account, money: c.money },
      model: await modelData(req, guid, c.class),
    });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

module.exports = router;
