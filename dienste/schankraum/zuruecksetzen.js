// Schankraum leeren (SW-719): Stunde null und Werkzustand – der Chat beginnt mit der Welt neu (Entscheidung SW-698).
// Aufruf: dienste/schankraum/leeren.sh mit
//   docker exec <schankraum-db> mongosh --quiet revolt --eval "const HALLE='<id>', KONTEN=<true|false>; <dieses Skript>"
// Bleiben: Systemnutzer „Silberwacht“, die Haupthalle mit Rollen, festen Kanälen, Symbol und Rechten.
//   Gilden-Rollen und -Kanäle legt der nächste Abgleich neu an.
// Stunde null (KONTEN=false, ADR 0030 / Konzept 10.10): Konten, Profile, Profilbilder, Freunde, Hüter-Konten und
//   Mitgliedschaft in der Haupthalle bleiben.
// Werkzustand (KONTEN=true, Auslieferung an andere): auch alle Konten außer dem Systemnutzer gehen.
// Gehen immer: Nachrichten, Direktnachrichten, Ungelesen-Stände, Einladungen, Uploads (außer Profil-/Hallenbildern
//   bleibender Konten), Protokolle, Meldungen, andere Hallen (Probehallen).
// Ausgabe: je eine Zeile „S3 <pfad>“ für Upload-Objekte, die das Skript danach aus revolt-uploads löscht, zuletzt „FERTIG …“.
/* global db, HALLE, KONTEN, print */
const halle = db.servers.findOne({ _id: HALLE });
if (!halle) throw new Error(`Haupthalle ${HALLE} fehlt`);
const system = halle.owner;
const zahl = {};
const weg = (sammlung, filter) => { zahl[sammlung] = (zahl[sammlung] || 0) + db[sammlung].deleteMany(filter).deletedCount; };

// Gilden: Kategorie „Gilden“ samt Kanälen, Rollen „Gilde …“
const gildenKat = (halle.categories || []).find((k) => k.title === 'Gilden');
const gildenKanaele = gildenKat ? gildenKat.channels : [];
const rollenWeg = Object.entries(halle.roles || {}).filter(([, r]) => r.name.startsWith('Gilde ')).map(([id]) => id);
const kanaeleBleiben = (halle.channels || []).filter((c) => !gildenKanaele.includes(c));
const unset = {};
rollenWeg.forEach((id) => { unset[`roles.${id}`] = ''; });
db.servers.updateOne({ _id: HALLE }, {
  $set: { channels: kanaeleBleiben, categories: (halle.categories || []).filter((k) => k.title !== 'Gilden') },
  ...(rollenWeg.length ? { $unset: unset } : {}),
});
zahl.gilden_rollen = rollenWeg.length;

// Kanäle: nur die festen der Haupthalle bleiben (Gildenkanäle, Direktnachrichten, Gespeichertes, andere Hallen gehen)
weg('channels', { _id: { $nin: kanaeleBleiben } });
weg('servers', { _id: { $ne: HALLE } });
if (KONTEN) weg('server_members', { $or: [{ '_id.user': { $ne: system } }, { '_id.server': { $ne: HALLE } }] });
else {
  weg('server_members', { '_id.server': { $ne: HALLE } });
  if (rollenWeg.length) db.server_members.updateMany({ '_id.server': HALLE }, { $pullAll: { roles: rollenWeg } });
}
weg('server_bans', {});
weg('channel_invites', {});
weg('channel_webhooks', {});
weg('channel_unreads', {});
weg('messages', {});

// Konten und Nutzer außer dem Systemnutzer (nur Werkzustand)
if (KONTEN) {
  weg('users', { _id: { $ne: system } });
  weg('accounts', { _id: { $ne: system } });
  weg('sessions', { user_id: { $ne: system } });
  weg('user_settings', { _id: { $ne: system } });
  weg('mfa_tickets', {});
  weg('bots', {});
}
weg('account_invites', {});

// Protokolle, Meldungen, Zwischenstände
['audit_logs', 'safety_reports', 'safety_snapshots', 'safety_strikes', 'ratelimit_events', 'pubsub', 'discover_requests']
  .forEach((s) => weg(s, {}));

// Uploads: Hallensymbol/-banner und Profilbilder/-hintergründe der bleibenden Konten bleiben
const bleibt = [halle.icon && halle.icon._id, halle.banner && halle.banner._id].filter(Boolean);
db.users.find({}, { avatar: 1, 'profile.background': 1 }).forEach((u) => {
  if (u.avatar) bleibt.push(u.avatar._id);
  if (u.profile && u.profile.background) bleibt.push(u.profile.background._id);
});
// SW-835: Emoji-Bilder (Anhang-ID = Emoji-ID) und Avatare der Hallen-Identitäten bleiben – die Einträge bleiben ja auch,
// die Vorlage legt vorhandene Emojis nicht neu an
db.emojis.find({}, { _id: 1 }).forEach((e) => bleibt.push(e._id));
db.server_members.find({ avatar: { $exists: true } }, { avatar: 1 }).forEach((m) => { if (m.avatar) bleibt.push(m.avatar._id); });
const hashesBleiben = db.attachments.find({ _id: { $in: bleibt } }).toArray().map((a) => a.hash);
weg('attachments', { _id: { $nin: bleibt } });
db.attachment_hashes.find({ _id: { $nin: hashesBleiben } }).forEach((h) => print(`S3 ${h.path}`));
weg('attachment_hashes', { _id: { $nin: hashesBleiben } });

print(`FERTIG ${JSON.stringify(zahl)}`);
