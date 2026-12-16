--[[
SW_Legion – Invasion der Brennenden Legion vor einem Erweiterungswechsel (Weltereignis, 17.11.2026)

Die Website plant das Ereignis (wp-admin → Neue Funktionen → Erweiterungswechsel) und schreibt das Zeitfenster in
acore_characters.sw_legion (eine Zeile, id = 1): start, ende, finale (Unix-Zeit), stufe (aktuelle Höchststufe), aktiv.
Dieses Skript liest die Zeile jede Minute und führt das Ereignis selbst aus – ohne Neustart, nur Lua:

  * Einfälle: alle 25–45 Minuten (zum Ende hin dichter, zuletzt alle ~12 min) fällt ein Trupp Dämonen an einem Ort
    ein – am häufigsten am Dunklen Portal, sonst an Orten der Stufe 50–60 (Nethergarde, Steinard, Morgans Wacht,
    Flammenkamm, Teufelswald, Ewige Warte, Burg Cenarius, Kapelle des Hoffnungsvollen Lichts, Gadgetzan).
    Ein Trupp: 1 Schreckenslord, 1–2 Eliten, 6–10 Dämonen. Nach 25 Minuten ziehen sich Überlebende zurück.
    Die Dämonen marschieren auf den Ort zu und greifen Spieler, Bots und Wachen an (Händler lassen sie in Ruhe);
    zu jedem Einfall eilen 6–10 Bots passender Stufe als Verteidiger herbei (zuerst vom selben Kontinent).
  * Finale (Zeitpunkt finale, meist 1 Stunde vor dem Wechsel): Großangriff am Dunklen Portal; bis zu 40 Bots der
    Höchststufe (nicht in Gruppe mit echten Spielern) eilen zur Verteidigung ans Portal – sie sind die Vorhut, die beim
    Wechsel als Erste hindurchgeht (docker/sw-erweiterung.sh, Phase 6).
  * Zählen: Abschüsse je Charakter und Tag in sw_legion_kill (die Website gibt echten Spielern daraus Ruhm),
    Gesamtstand in sw_legion_stand (Wellen, Dämonen, Gefallene, letzter Ort – für Kurier und Website).
Nur vorhandene Classic-Dämonen (Fraktion 90, feindlich zu allen). Wachen und Bots kämpfen von selbst.
Abschalten: Zeile aktiv = 0 (macht die Website beim Absagen) – laufende Trupps verschwinden beim nächsten Takt.
]]

local TAG = "[SW Legion]"
local FUEHRER = 8716                      -- Schreckenslord (Elite)
local ELITEN = { 8717, 12396 }            -- Eliteteufelswache, Kommandant der Verdammniswache
local DAEMONEN = { 6011, 6010, 8616, 9708, 6011, 8616 }   -- Teufelswache, Teufelshund, Höllenbestiendiener, Brennender Wichtel
local ALLE = { [FUEHRER] = true, [8717] = true, [12396] = true, [6011] = true, [6010] = true, [8616] = true, [9708] = true }
local LEBENSDAUER = 25 * 60 * 1000

-- Orte: Name (deutsch, für Ansagen), Karte, x, y, Gewicht; z kommt aus der Karte (GetHeight), Abstand vom Ortskern 35–60 m
local ORTE = {
  { "am Dunklen Portal",                        0, -11840.1, -3196.6, 6, portal = true },
  { "vor der Burg Nethergarde",                 0, -10999.8, -3380.1, 2 },
  { "bei Steinard",                             0, -10446.9, -3261.9, 2 },
  { "bei Morgans Wacht",                        0,  -8372.8, -2754.5, 1 },
  { "am Flammenkamm",                           0,  -7501.5, -2183.1, 1 },
  { "an der Kapelle des Hoffnungsvollen Lichts", 0,  2279.6, -5310.0, 1 },
  { "am Smaragdgrünen Refugium im Teufelswald",  1,  3986.7, -1293.6, 1 },
  { "vor der Ewigen Warte in Winterquell",       1,  6725.7, -4619.4, 1 },
  { "vor der Burg Cenarius in Silithus",         1, -6818.1,   733.8, 1 },
  { "vor den Toren von Gadgetzan",               1, -7177.1, -3785.3, 1 },
}
local PORTAL = ORTE[1]

local plan = nil            -- { start, ende, finale, stufe }
local trupps = {}           -- [n] = { ort, guids = {lowguid = guid}, ende, fuehrer = lowguid }
local unsere = {}           -- lowguid → trupp-Index (nur unsere Dämonen zählen)
local naechster = 0
local finaleErledigt = false
local kills = {}            -- [guid] = { n, fuehrer, bot }
local stand = { wellen = 0, daemonen = 0, gefallen = 0 }
local tabellenDa = false

CharDBExecute([[CREATE TABLE IF NOT EXISTS sw_legion (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY, ziel VARCHAR(16) NOT NULL DEFAULT '', start INT UNSIGNED NOT NULL DEFAULT 0,
  ende INT UNSIGNED NOT NULL DEFAULT 0, finale INT UNSIGNED NOT NULL DEFAULT 0, stufe TINYINT UNSIGNED NOT NULL DEFAULT 60,
  aktiv TINYINT UNSIGNED NOT NULL DEFAULT 0, geaendert INT UNSIGNED NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])
CharDBExecute([[CREATE TABLE IF NOT EXISTS sw_legion_kill (
  guid INT UNSIGNED NOT NULL, tag DATE NOT NULL, kills INT UNSIGNED NOT NULL DEFAULT 0, fuehrer INT UNSIGNED NOT NULL DEFAULT 0,
  bot TINYINT UNSIGNED NOT NULL DEFAULT 1, PRIMARY KEY (guid, tag), KEY tag (tag)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])
CharDBExecute([[CREATE TABLE IF NOT EXISTS sw_legion_stand (
  k VARCHAR(32) NOT NULL PRIMARY KEY, v VARCHAR(190) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])

local function Sql(s) return "'" .. tostring(s or ""):gsub("\\", "\\\\"):gsub("'", "''") .. "'" end

local function standSchreiben(k, v)
  CharDBExecute("INSERT INTO sw_legion_stand (k, v) VALUES (" .. Sql(k) .. ", " .. Sql(v) .. ") ON DUPLICATE KEY UPDATE v = VALUES(v)")
end

local function ansage(text)
  SendWorldMessage("|cffff3030[Brennende Legion]|r " .. text)
end

local function zufall(t) return t[math.random(#t)] end

local function waehleOrt()
  local summe = 0
  for _, o in ipairs(ORTE) do summe = summe + o[5] end
  local r = math.random() * summe
  for _, o in ipairs(ORTE) do r = r - o[5]; if r <= 0 then return o end end
  return PORTAL
end

local function spawn(entry, ort, mx, my, stufe, map)
  local a = math.random() * 6.283
  local d = 2 + math.random() * 10
  local x, y = mx + math.cos(a) * d, my + math.sin(a) * d
  local z = map:GetHeight(x, y)
  if not z then return nil end
  local c = PerformIngameSpawn(1, entry, ort[2], 0, x, y, z + 0.5, a + 3.14, false, 0)
  if not c then return nil end
  if stufe and c.SetLevel then pcall(function() c:SetLevel(stufe) end) end
  pcall(function() c:SetRespawnDelay(0) end)
  return c
end

-- Darf dieser Bot gerufen werden? Nicht im Kampf, nicht in Dungeon/Schlachtfeld, nicht in einer Gruppe mit einem echten Spieler
local function rufbar(p, minStufe)
  if not (SW_IsBot and SW_IsBot(p)) or p:GetLevel() < minStufe or p:IsInCombat() or not p:IsAlive() then return false end
  local m = p:GetMap()
  if m:IsDungeon() or m:IsBattleground() then return false end
  local g = p:GetGroup()
  if g then
    for _, x in ipairs(g:GetMembers() or {}) do if not SW_IsBot(x) then return false end end
  end
  return true
end

-- bis zu 40 Bots der Höchststufe ans Portal (Finale): Verteidigung und Vorhut
local function vorhutSammeln()
  local cap = (plan and plan.stufe) or 60
  local n = 0
  for _, p in ipairs(GetPlayersInWorld(2) or {}) do
    if n >= 40 then break end
    if rufbar(p, cap - 2) then
      local a = math.random() * 6.283
      p:Teleport(0, PORTAL[3] + 30 + math.cos(a) * 12, PORTAL[4] + math.sin(a) * 12, -24.0, 3.3)
      n = n + 1
    end
  end
  if n > 0 then ansage(n .. " Helden eilen zum Dunklen Portal, um es gegen die Legion zu halten.") end
  print(TAG .. " Vorhut am Portal: " .. n .. " Bots")
end

-- Bei jedem Einfall: 6–10 Bots (Stufe ab Höchststufe − 8) eilen zum Ort – zuerst vom selben Kontinent, sonst von überall.
-- Sie landen zwischen Ortskern und Dämonen und kämpfen von selbst (wie am Portal).
local function verteidigerRufen(ort, mx, my)
  local cap = (plan and plan.stufe) or 60
  local map = GetMapById(ort[2])
  if not map then return 0 end
  local soll = math.random(6, 10)
  local nah, fern = {}, {}
  for _, p in ipairs(GetPlayersInWorld(2) or {}) do
    if rufbar(p, cap - 8) then
      if p:GetMapId() == ort[2] then nah[#nah + 1] = p else fern[#fern + 1] = p end
    end
  end
  local n = 0
  for _, liste in ipairs({ nah, fern }) do
    while n < soll and #liste > 0 do
      local p = table.remove(liste, math.random(#liste))
      -- auf halbem Weg zwischen Ortskern und Sammelpunkt der Dämonen, etwas gestreut
      local a = math.random() * 6.283
      local x = (ort[3] + mx) / 2 + math.cos(a) * 6
      local y = (ort[4] + my) / 2 + math.sin(a) * 6
      local z = map:GetHeight(x, y)
      if z then
        p:Teleport(ort[2], x, y, z + 0.5, (math.atan2 or math.atan)(my - y, mx - x))
        n = n + 1
      end
    end
  end
  if n > 0 then ansage(n .. " Helden eilen " .. ort[1] .. " zu Hilfe!") end
  print(TAG .. " Verteidiger " .. ort[1] .. ": " .. n .. " Bots")
  return n
end

-- Die Dämonen stehen nicht herum: alle 4 s greift jeder freie Dämon den nächsten feindlichen Spieler/Bot an, sonst eine
-- Wache oder einen Kämpfer in der Nähe; findet er niemanden, marschiert er auf den Ortskern zu. Händler und andere
-- Zivilisten lassen sie in Ruhe (sonst stünde der Ort 25 Minuten ohne Händler da).
local function ziel(c)
  local best, bd = nil, 1e9
  for _, p in ipairs(c:GetPlayersInRange(40, 1, 1) or {}) do
    local d = c:GetDistance(p)
    if d < bd then best, bd = p, d end
  end
  if best then return best end
  for _, k in ipairs(c:GetCreaturesInRange(30, 0, 1, 1) or {}) do
    if not unsere[k:GetGUIDLow()] then
      local wache = k.IsGuard and k:IsGuard()
      local zivil = k.IsCivilian and k:IsCivilian()
      if (wache or (not zivil and k:GetLevel() >= 40 and not k:IsInCombat())) then
        local d = c:GetDistance(k)
        if wache then d = d - 15 end   -- Wachen zuerst
        if d < bd then best, bd = k, d end
      end
    end
  end
  return best
end

local function angriffTakt(idx, ort)
  return function(eventId)
    local t = trupps[idx]
    if not t or not next(t.guids) then RemoveEventById(eventId); return end
    local map = GetMapById(ort[2])
    if not map then return end
    t.schritt = (t.schritt or 0) + 1
    for _, guid in pairs(t.guids) do
      local c = map:GetWorldObject(guid)
      if c and c:IsAlive() and not c:IsInCombat() then
        local opfer = ziel(c)
        if opfer then
          c:AttackStart(opfer)
        else
          -- Marsch: in Etappen auf den Ortskern zu (Heimat mitnehmen, damit sie nach einem Kampf nicht umkehren)
          local a = math.random() * 6.283
          local d = math.max(4, 40 - t.schritt * 8)
          local x, y = ort[3] + math.cos(a) * d, ort[4] + math.sin(a) * d
          local z = map:GetHeight(x, y)
          if z then
            pcall(function() c:SetHomePosition(x, y, z, c:GetO()) end)
            c:SetWalk(false)
            c:MoveTo(1, x, y, z, true)
          end
        end
      end
    end
  end
end

local function truppBeschwoeren(ort, gross)
  local map = GetMapById(ort[2])
  if not map then return false end
  local cap = (plan and plan.stufe) or 60
  -- Sammelpunkt 35–60 m vom Ortskern (am Portal direkt auf dem Platz davor)
  local a = math.random() * 6.283
  local d = ort.portal and (5 + math.random() * 15) or (35 + math.random() * 25)
  local mx, my = ort[3] + math.cos(a) * d, ort[4] + math.sin(a) * d
  local t = { ort = ort[1], guids = {}, ende = os.time() + LEBENSDAUER / 1000, fuehrer = 0 }
  table.insert(trupps, t)
  local idx = #trupps
  local function merke(c)
    if not c then return end
    local low = c:GetGUIDLow()
    t.guids[low] = c:GetGUID()
    unsere[low] = idx
    c:DespawnOrUnsummon(LEBENSDAUER)
  end
  local f = spawn(FUEHRER, ort, mx, my, cap + 2, map)
  if f then t.fuehrer = f:GetGUIDLow(); merke(f) end
  for _ = 1, (gross and 3 or math.random(1, 2)) do merke(spawn(zufall(ELITEN), ort, mx, my, cap + 1, map)) end
  for _ = 1, (gross and math.random(14, 18) or math.random(6, 10)) do merke(spawn(zufall(DAEMONEN), ort, mx, my, cap - math.random(0, 2), map)) end
  local n = 0
  for _ in pairs(t.guids) do n = n + 1 end
  if n == 0 then return false end
  stand.wellen = stand.wellen + 1
  standSchreiben("wellen", stand.wellen)
  standSchreiben("letzter_ort", ort[1])
  standSchreiben("letzte_zeit", os.time())
  if gross then
    ansage("Die Legion stürmt mit aller Macht " .. ort[1] .. "! Verteidiger Azeroths, zum Portal!")
  else
    ansage("Dämonen fallen " .. ort[1] .. " ein! (" .. n .. " Angreifer, angeführt von einem Schreckenslord)")
  end
  print(TAG .. " Einfall " .. ort[1] .. ": " .. n .. " Dämonen")
  -- angreifen statt herumstehen; beim kleinen Einfall eilen Bots zu Hilfe (das Finale holt seine Vorhut selbst)
  CreateLuaEvent(angriffTakt(idx, ort), 4000, math.floor(LEBENSDAUER / 4000))
  if not gross then verteidigerRufen(ort, mx, my) end
  return true
end

local function aufraeumen(alle)
  local jetzt = os.time()
  for i, t in pairs(trupps) do
    if alle or jetzt >= t.ende then
      for low, guid in pairs(t.guids) do
        unsere[low] = nil
        if alle then
          local m = GetMapById(0) -- Map egal: GetCreature braucht die richtige Karte, darum über den Ort suchen
          for _, o in ipairs(ORTE) do
            if o[1] == t.ort then m = GetMapById(o[2]); break end
          end
          local c = m and m:GetWorldObject(guid)
          if c then c:DespawnOrUnsummon(0) end
        end
      end
      trupps[i] = nil
    end
  end
end

local function killsSchreiben()
  local any = false
  for guid, k in pairs(kills) do
    any = true
    CharDBExecute(string.format("INSERT INTO sw_legion_kill (guid, tag, kills, fuehrer, bot) VALUES (%d, CURDATE(), %d, %d, %d) "
      .. "ON DUPLICATE KEY UPDATE kills = kills + VALUES(kills), fuehrer = fuehrer + VALUES(fuehrer)", guid, k.n, k.fuehrer, k.bot and 1 or 0))
  end
  kills = {}
  if any then
    standSchreiben("daemonen", stand.daemonen)
    standSchreiben("gefallen", stand.gefallen)
  end
end

local function OnDaemonTot(event, creature, killer)
  local low = creature:GetGUIDLow()
  local idx = unsere[low]
  if not idx then return end
  unsere[low] = nil
  stand.daemonen = stand.daemonen + 1
  local t = trupps[idx]
  if t then t.guids[low] = nil end
  local p = killer
  if p and not p:IsPlayer() and p.GetOwner then p = p:GetOwner() end
  if p and p:IsPlayer() then
    local g = p:GetGUIDLow()
    local k = kills[g] or { n = 0, fuehrer = 0, bot = SW_IsBot and SW_IsBot(p) or false }
    k.n = k.n + 1
    if t and t.fuehrer == low then
      k.fuehrer = k.fuehrer + 1
      ansage("Der Schreckenslord " .. t.ort .. " ist gefallen – erschlagen von " .. p:GetName() .. "!")
    end
    kills[g] = k
  end
end

local function OnOpferTot(event, creature, victim)
  if not unsere[creature:GetGUIDLow()] then return end
  if victim and victim:IsPlayer() then stand.gefallen = stand.gefallen + 1 end
end

for entry in pairs(ALLE) do
  RegisterCreatureEvent(entry, 4, OnDaemonTot)    -- CREATURE_EVENT_ON_DIED
  RegisterCreatureEvent(entry, 3, OnOpferTot)     -- CREATURE_EVENT_ON_TARGET_DIED
end

local function planLesen()
  if not tabellenDa then
    local q = CharDBQuery("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('sw_legion','sw_legion_kill','sw_legion_stand')")
    if not q or q:GetUInt32(0) < 3 then return end
    tabellenDa = true
    local s = CharDBQuery("SELECT k, v FROM sw_legion_stand WHERE k IN ('wellen','daemonen','gefallen')")
    if s then repeat stand[s:GetString(0)] = tonumber(s:GetString(1)) or 0 until not s:NextRow() end
  end
  local q = CharDBQuery("SELECT start, ende, finale, stufe, aktiv FROM sw_legion WHERE id = 1")
  if q and q:GetUInt32(4) == 1 then
    plan = { start = q:GetUInt32(0), ende = q:GetUInt32(1), finale = q:GetUInt32(2), stufe = q:GetUInt32(3) }
  else
    plan = nil
  end
end

local function Takt()
  local ok, err = pcall(function()
    planLesen()
    killsSchreiben()
    local jetzt = os.time()
    if not plan or jetzt < plan.start or jetzt >= plan.ende then
      if next(trupps) then aufraeumen(true) end
      return
    end
    aufraeumen(false)
    if plan.finale > 0 and jetzt >= plan.finale and not finaleErledigt then
      finaleErledigt = true
      vorhutSammeln()
      truppBeschwoeren(PORTAL, true)
      naechster = jetzt + 10 * 60
      return
    end
    if jetzt >= naechster then
      if naechster == 0 then
        naechster = jetzt + math.random(2, 6) * 60   -- erster Einfall kurz nach Beginn (oder nach reload ale)
        return
      end
      truppBeschwoeren(waehleOrt(), false)
      local rest = (plan.ende - jetzt) / math.max(1, plan.ende - plan.start)    -- 1 → 0
      local minuten = math.floor(12 + (math.random(25, 45) - 12) * rest)
      naechster = jetzt + minuten * 60
    end
  end)
  if not ok then print(TAG .. " Fehler: " .. tostring(err)) end
end

CreateLuaEvent(Takt, 60000, 0)
print(TAG .. " geladen – wartet auf den Plan der Website (acore_characters.sw_legion)")
