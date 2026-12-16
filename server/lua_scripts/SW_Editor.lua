--
-- Silberwacht: Szenen-Editor im Spiel – Server-Seite. Stufen E0, E1 (SW-523–528), E2 (SW-518), Epic SW-515.
-- Bedienung, Aufbau und Stand: docs/szenen-editor.md
-- Gegenstück: Addon SW_Editor (client/Interface/AddOns/SW_Editor). Nur für GMs (Rang >= 2), gedacht für Staging.
--
-- Editor-Modus = „Drohne“: ohne GM-Modus (nur die eigene Phase), unsichtbar, nicht angreifbar,
-- Fliegen, Modell unsichtbar (11686), Tempo wählbar. Beim Beenden kommt alles wie vorher zurück.
--
-- Szenen (E1a): Eine Szene ist eine Liste von Teilen (Objekt, Lage, Drehung, Größe) in acore_world:
--   sw_szene (Name, Karte, Phase, aktiv), sw_szene_teil, sw_szene_version (Schnappschüsse), sw_szene_weg.
-- Jede Änderung wird sofort gespeichert. Steht eine Szene in der Welt (aktiv oder im Editor geöffnet), ist jedes Teil ein
-- echtes Spawn in acore_world.gameobject (Spalte spawn) – so übersteht es Gitter-Entladen, Weltneustart und
-- „reload ale“. Die Größe kennt die gameobject-Tabelle nicht: sie wird bei jedem Hinzufügen zur Welt
-- (GAMEOBJECT_EVENT_ON_ADD) neu gesetzt. Spawns, die beim Entfernen nicht geladen waren, stehen in sw_szene_weg und
-- werden beim nächsten Laden aus der Welt genommen.
--
-- Protokoll (Addon-Nachrichten, Präfix „SWE“, der Client flüstert sich selbst; Felder durch Leerzeichen getrennt):
--   Client → Server
--     AN | AUS | TEMPO <1-10> | SUCH <text>
--     SZLISTE | SZNEU <name> | SZAUF <id> | SZNAME <id> <name> | SZAKTIV <id> 0|1 | SZWEG <id>
--     SZVERS <id> | SZVLISTE <id> | SZVHOL <id> <version>
--     SETZ <entry> unter|vor | ZIEL SETZ <entry> | ZIEL HIN <nr> | ZIEL -   (Zielkreis, Zauber 30012)
--     SCHIEB <nr> <vor> <seite> | DREH <nr> <grad> | GROSS <nr> <faktor> | WERTE <nr> <x> <y> <grad> <größe>
--     DOPPEL <nr> | HOL <nr> | HIN <nr> | WEG <nr> | LEER | LISTE | RUECK | VOR
--     RASTER <meter> <grad> | ZUFALL <drehen 0|1> <größe 0|1>
--     KAM <x> <y> <z>   (Blickpunkt der freien Kamera – Drohne zieht nach)
--     GEIST <entry> | GEIST T <nr> | GDREH <grad> | GGROSS <faktor> | GSETZ | GAUS   (Vorschau-Objekt unter der Drohne)
--     ZIEL GEIST  (Vorschau per Zielkreis an der Mausposition absetzen)
--     GORI <grad> | GSKAL <größe>   (absolute Drehung/Größe der Vorschau)
--     GPOS <x> <y> <z> | GPOS -   (Vorschau an den Bodenpunkt unter dem Mauszeiger, aus der DLL: SW_MausBoden)
--     KAT <kategorie> <ab> | KMOD <entry> | KREA <text>   (Katalog, Vorschau-Maße, Einheiten-Suche; Einheiten = negative Nummer)
--     MW <nr,nr,…> | MW+ <nr,…> dann MSCHIEB <vor> <seite> | MDREH <grad> | MGROSS <f> | MHOL | MDOPPEL | MWEG | MEBENE <n>
--     EAKT <n> | EAUS <n> 0|1 | EFEST <n> 0|1   (Ebenen 1–5: aktuelle, ausblenden, sperren)
--     DWERTE <nr> <anzeige> <w1> <w2> <w3> <haltung> <fraktion> | DWEG <nr> <weg> | PROBE <nr>   (Darsteller)
--     PNEU [art] | PPUNKT <weg> <x> <y> <z> | PZURUECK <weg> | PLOESCH <weg> | PART <weg> <art> <schleife>   (Wege)
--     WAISEN <weite> [entry]   (verwaiste Objekte in der Nähe entfernen)
--     (vor/seite beziehen sich auf die Blickrichtung der Drohne, seite positiv = rechts)
--   Server → Client
--     AN | AUS | F <grund> | M <meldung> | K <entry> <name> | KE <anzahl>
--     SZ <id> <aktiv> <phase> <name> | SZ -  (geöffnete Szene) | SL <id> <aktiv> <map> <teile> <name> | SLE
--     VL <version> <zeit> <teile> | VLE | T <nr> <entry> <x> <y> <z> <grad> <größe> <name> | X <nr> | LE
--     U <rück> <vor> (Anzahl Schritte Rückgängig/Wiederholen) | R <entry> <grundradius> (für den Hilfsring)
--     GP <x> <y> <z> <grad> (wo die Vorschau wirklich steht – nach Raster und Stapeln)
--     G <entry> <nr|0> <grad> <größe> <ok 0|1> <name|grund> | G -   (Vorschau-Objekt)
--     Seit E1c/E2: T <nr> <entry> <x> <y> <z> <grad> <größe> <ebene> <art> <name> | TD <nr> <anzeige> <w1> <w2> <w3> <haltung>
--     <fraktion> <weg> | KE <n> <gesamt> <ab> | KM <entry> <hüllradius> <mittelhöhe> <pfad|-|KREATUR|FIGUR> | EB <aus> <fest> <akt>
--     GW <nr,…> (Kopie ausgewählt) | PL | PF <weg> <art> <schleife> <name> | PP <weg> <x> <y> <z> | PLE | PW <weg>
--
local PREFIX = "SWE"
local RANG = 2
local UNSICHTBAR = 11686          -- Modell „Invisible Stalker“
local MOVE_RUN, MOVE_FLIGHT = 1, 6
local UNIT_FIELD_FLAGS = 0x3B     -- 3.3.5a: OBJECT_END (6) + 0x35
local DROHNE_FLAGS = 0x2 + 0x100 + 0x200 -- NON_ATTACKABLE, IMMUNE_TO_PC, IMMUNE_TO_NPC
local ZIELZAUBER = 30012          -- „Bewegen“ (Schach in Karazhan): Bodenziel, Reichweite überall, kostenlos, nur Dummy
local MAX_UNDO = 100

local function bit_and(a, b) -- Lua 5.2+/LuaJIT-unabhängig
    local r, w = 0, 1
    while a > 0 and b > 0 do
        if a % 2 == 1 and b % 2 == 1 then r = r + w end
        a, b, w = math.floor(a / 2), math.floor(b / 2), w * 2
    end
    return r
end

local function sql(s) return (tostring(s):gsub("\\", "\\\\"):gsub("'", "\\'")) end

-- ------------------------------------------------------------------ Tabellen
-- Synchron per WorldDBQuery anlegen: WorldDBExecute läuft asynchron, und eine Abfrage auf eine noch fehlende Tabelle
-- (Fehler 1146) lässt den Weltserver hart abbrechen („database structure is not up to date“) – 6.12. passiert.
WorldDBQuery([[CREATE TABLE IF NOT EXISTS sw_szene (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(64) NOT NULL,
  map INT UNSIGNED NOT NULL,
  phase INT UNSIGNED NOT NULL DEFAULT 1,
  aktiv TINYINT UNSIGNED NOT NULL DEFAULT 0,
  geaendert INT UNSIGNED NOT NULL DEFAULT 0,
  von VARCHAR(24) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Szenen-Editor SW-515']])
WorldDBQuery([[CREATE TABLE IF NOT EXISTS sw_szene_teil (
  szene INT UNSIGNED NOT NULL,
  nr INT UNSIGNED NOT NULL,
  entry INT UNSIGNED NOT NULL,
  x FLOAT NOT NULL, y FLOAT NOT NULL, z FLOAT NOT NULL, o FLOAT NOT NULL,
  scale FLOAT NOT NULL DEFAULT 1,
  spawn INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'acore_world.gameobject.guid, 0 = nicht in der Welt',
  PRIMARY KEY (szene, nr),
  KEY spawn (spawn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Szenen-Editor SW-515']])
WorldDBQuery([[CREATE TABLE IF NOT EXISTS sw_szene_version (
  szene INT UNSIGNED NOT NULL,
  version INT UNSIGNED NOT NULL,
  zeit INT UNSIGNED NOT NULL,
  von VARCHAR(24) NOT NULL DEFAULT '',
  teile INT UNSIGNED NOT NULL DEFAULT 0,
  daten MEDIUMTEXT NOT NULL,
  PRIMARY KEY (szene, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Szenen-Editor SW-515']])
WorldDBQuery([[CREATE TABLE IF NOT EXISTS sw_szene_weg (
  spawn INT UNSIGNED NOT NULL PRIMARY KEY,
  entry INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Szenen-Editor: Spawns, die beim nächsten Laden weg sollen']])
-- Ebenen (E1c, SW-525): Teil gehört zu Ebene 1–5; je Szene Bitmasken ausgeblendet/gesperrt (Bit n-1)
local function spalteFehlt(tabelle, spalte)
    return not WorldDBQuery(string.format("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
        .. "AND TABLE_NAME = '%s' AND COLUMN_NAME = '%s'", tabelle, spalte))
end
if spalteFehlt("sw_szene_teil", "ebene") then
    WorldDBQuery("ALTER TABLE sw_szene_teil ADD COLUMN ebene TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER scale")
end
WorldDBQuery([[CREATE TABLE IF NOT EXISTS sw_szene_pfad (
  szene INT UNSIGNED NOT NULL,
  pfad INT UNSIGNED NOT NULL,
  name VARCHAR(32) NOT NULL DEFAULT '',
  art TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 gehen, 1 rennen, 2 fliegen',
  schleife TINYINT UNSIGNED NOT NULL DEFAULT 1,
  punkte TEXT NOT NULL COMMENT 'x y z je Zeile',
  PRIMARY KEY (szene, pfad)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Szenen-Editor: Wege der Darsteller SW-518']])
-- Darsteller (E2, SW-518): art 1 = NPC (entry = creature_template), nicht in der Welt-DB gespeichert, das Modul ruft sie
if spalteFehlt("sw_szene_teil", "art") then
    WorldDBQuery("ALTER TABLE sw_szene_teil ADD COLUMN art TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 Objekt, 1 Darsteller', "
        .. "ADD COLUMN anzeige INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN w1 INT UNSIGNED NOT NULL DEFAULT 0, "
        .. "ADD COLUMN w2 INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN w3 INT UNSIGNED NOT NULL DEFAULT 0, "
        .. "ADD COLUMN haltung INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN fraktion TINYINT UNSIGNED NOT NULL DEFAULT 0, "
        .. "ADD COLUMN weg INT UNSIGNED NOT NULL DEFAULT 0")
end
if spalteFehlt("sw_szene", "ebenen_aus") then
    WorldDBQuery("ALTER TABLE sw_szene ADD COLUMN ebenen_aus INT UNSIGNED NOT NULL DEFAULT 0, "
        .. "ADD COLUMN ebenen_fest INT UNSIGNED NOT NULL DEFAULT 0")
end

-- ------------------------------------------------------------------ Zustand
local zustand = {}     -- [guidLow] = { an, vorher = {...}, tempo, zauber }
local ziel = {}        -- [guidLow] = { art = "SETZ"|"HIN", wert = entry|nr } – wartet auf den Zielkreis
local offen = {}       -- [guidLow] = Szenen-ID im Editor
local geist            -- Vorschau-Objekte, siehe „Geist“ weiter unten
local aktEbene = {}    -- [guidLow] = Ebene für neue Teile
local EBENEN = 5
local function ebeneBit(maske, e) return math.floor((maske or 0) / 2 ^ ((e or 1) - 1)) % 2 == 1 end
local function ebeneAus(sz, e) return ebeneBit(sz.aus, e) end
local function ebeneFest(sz, e) return ebeneBit(sz.fest, e) end
local undo = {}        -- [guidLow] = { rueck = {…}, vor = {…} }  Schritt = { szene, nr, vorher, nachher }
local raster = {}      -- [guidLow] = { m, grad, zdreh, zgross }
local SZ = {}          -- [id] = { id, name, map, phase, aktiv, teile = { [nr] = t }, naechste }
local proSpawn = {}    -- [spawn] = { szene, nr }
local wegSpawn = {}    -- [spawn] = entry
local entryReg = {}    -- [entry] = true  (ON_ADD angemeldet)
local namen = {}       -- [entry] = Name

local function sende(p, text) p:SendAddonMessage(PREFIX, text, 7, p) end

-- Objekt mit Größe erzeugen: Der 3.3.5-Client übernimmt eine Größenänderung bei Spielobjekten erst, wenn er sie neu
-- erzeugt (6.12. im Editor gesehen). Darum erst in einer unbenutzten Phase anlegen, Größe setzen, dann in die echte Phase
-- schalten – der Client bekommt das Objekt gleich mit der richtigen Größe.
local VERSTECKT = 0x40000000
local function spawnMitGroesse(entry, map, inst, x, y, z, o, save, phase, scale)
    if not scale or math.abs(scale - 1) < 0.001 then
        return PerformIngameSpawn(2, entry, map, inst, x, y, z, o, save, 0, phase)
    end
    local go = PerformIngameSpawn(2, entry, map, inst, x, y, z, o, save, 0, VERSTECKT)
    if not go then return nil end
    go:SetScale(scale)
    go:SetPhaseMask(phase, true)
    if save then WorldDBExecute(string.format("UPDATE gameobject SET phaseMask = %d WHERE guid = %d", phase, go:GetSpawnId())) end
    return go
end

-- Grundradius eines Objekts (Meter, ohne Größe) aus GameObjectDisplayInfo.dbc (GeoBox, Felder 12–17) – für den Hilfsring
local radien, displayBox, displayModell
local function f32(b1, b2, b3, b4)
    local vz = b4 >= 128 and -1 or 1
    local ex = (b4 % 128) * 2 + math.floor(b3 / 128)
    local ma = ((b3 % 128) * 256 + b2) * 256 + b1
    if ex == 0 then return vz * ma * 2 ^ -149 end
    if ex == 255 then return 0 end
    return vz * (1 + ma / 2 ^ 23) * 2 ^ (ex - 127)
end
local function radiusVon(entry)
    radien = radien or {}
    if radien[entry] then return radien[entry] end
    if not displayBox then
        displayBox, displayModell = {}, {}
        local f = io.open("/sw/data/dbc/GameObjectDisplayInfo.dbc", "rb")
        local d = f and f:read("*a")
        if f then f:close() end
        if d and d:sub(1, 4) == "WDBC" then
            local function u32(i) local a, b, c, e = d:byte(i, i + 3); return a + b * 256 + c * 65536 + e * 16777216 end
            local n, rs = u32(5), u32(13)
            for i = 0, n - 1 do
                local o = 21 + i * rs
                local w = {}
                for k = 0, 5 do w[k + 1] = f32(d:byte(o + 48 + k * 4, o + 51 + k * 4)) end
                displayBox[u32(o)] = w -- minX, minY, minZ, maxX, maxY, maxZ
                local sb = 21 + n * rs + u32(o + 4) -- Modellpfad im Textblock
                local e = d:find("\0", sb, true)
                if e and e > sb then displayModell[u32(o)] = d:sub(sb, e - 1) end
            end
        end
    end
    local q = WorldDBQuery("SELECT displayId FROM gameobject_template WHERE entry = " .. tonumber(entry))
    local w = q and displayBox[q:GetUInt32(0)] or nil
    local r = w and math.max(math.abs(w[1]), math.abs(w[2]), math.abs(w[4]), math.abs(w[5])) or nil
    radien[entry] = math.max(0.5, math.min(40, r or 2))
    return radien[entry]
end

-- Box eines Anzeigebildes (nach radiusVon geladen) – nil, wenn unbekannt oder leer
local function boxVon(display)
    if not displayBox then radiusVon(0) end
    local w = displayBox and displayBox[display]
    if not w or (w[4] - w[1]) < 0.05 or (w[5] - w[2]) < 0.05 or (w[6] - w[3]) < 0.05 then return nil end
    return w
end

-- Stapeln (6.12.): überlappt das neue Objekt ein kleines Objekt (Kiste, Fass …), steht es auf dessen Oberkante statt darin.
-- Mehrere Lagen: so lange wiederholen, bis nichts mehr darunter steckt. Große Dinge (Gebäude, Grundradius > 8 m) zählen nicht.
local STAPEL_GROSS = 8
local function stapeln(p, gs, x, y, z)
    local q = gs.art ~= 1 and WorldDBQuery("SELECT displayId FROM gameobject_template WHERE entry = " .. tonumber(gs.entry))
    local eigen = q and boxVon(q:GetUInt32(0))
    -- halbe Standfläche des neuen Objekts (kleinere Seite, etwas eingezogen, damit Nebeneinanderstellen geht)
    local halb = eigen and 0.35 * math.min(eigen[4] - eigen[1], eigen[5] - eigen[2]) * gs.scale or 0.3
    local px, py = p:GetLocation()
    local weite = math.min(333, math.sqrt((x - px) ^ 2 + (y - py) ^ 2) + 3 * STAPEL_GROSS)
    local ohne = {}
    if gs.go then ohne[tostring(gs.go)] = true end
    if gs.teilObj then ohne[tostring(gs.teilObj)] = true end -- das Teil, das gerade versetzt wird
    local kandidaten = {}
    for _, go in ipairs(p:GetGameObjectsInRange(weite) or {}) do
        local ox, oy, oz = go:GetLocation()
        if not ohne[tostring(go:GetGUID())] and math.abs(ox - x) < 3 * STAPEL_GROSS and math.abs(oy - y) < 3 * STAPEL_GROSS then
            local ok, d = pcall(go.GetDisplayId, go)
            local b = ok and boxVon(d)
            local s = go:GetScale() or 1
            if b and math.max(math.abs(b[1]), math.abs(b[2]), math.abs(b[4]), math.abs(b[5])) * s <= STAPEL_GROSS then
                -- Mittelpunkt des neuen Objekts im Rahmen des alten (gedreht, ohne Größe)
                local oo = go:GetO()
                local dx, dy = x - ox, y - oy
                local lx = (dx * math.cos(oo) + dy * math.sin(oo)) / s
                local ly = (-dx * math.sin(oo) + dy * math.cos(oo)) / s
                local h = halb / s
                if lx > b[1] - h and lx < b[4] + h and ly > b[2] - h and ly < b[5] + h then
                    kandidaten[#kandidaten + 1] = { unten = oz + b[3] * s, oben = oz + b[6] * s }
                end
            end
        end
    end
    for _ = 1, 8 do
        local hoch = z
        for _, k in ipairs(kandidaten) do
            if k.unten <= z + 0.3 and k.oben > hoch then hoch = k.oben end
        end
        if hoch <= z + 0.01 then break end
        z = hoch
    end
    return z
end

local function goName(entry)
    if namen[entry] ~= nil then return namen[entry] or nil end
    local q = WorldDBQuery("SELECT IFNULL(NULLIF(l.name, ''), t.name) FROM gameobject_template t LEFT JOIN gameobject_template_locale l "
        .. "ON l.entry = t.entry AND l.locale = 'deDE' WHERE t.entry = " .. tonumber(entry))
    namen[entry] = q and q:GetString(0) or false
    return namen[entry] or nil
end

-- ------------------------------------------------------------------ Platzierregeln (Wunsch des Users 6.12.)
-- Teile stehen immer auf dem Boden. bodenPunkt sucht von oben unter (x, y); zRef = Bezugshöhe (Drohne/bisherige Höhe).
local MAX_TIEFE = 120   -- so hoch darf die Drohne über dem Boden schweben
local HANG = 1.2        -- Höhenunterschied je Meter (≈ 50°)
local function bodenPunkt(map, x, y, zRef, phase, radius)
    local h = map:GetHeight(x, y, phase)
    if not h then return nil, "Hier gibt es keinen Boden." end
    if h > zRef + 3 then return nil, "Über dem Platz ist ein Dach oder eine Brücke – lande kurz und setze von unten." end
    if zRef - h > MAX_TIEFE then return nil, "Der Boden ist zu weit unten – flieg tiefer." end
    local r, steil = radius or 2, 0
    for i = 0, 3 do
        local a = i * math.pi / 2
        local hh = map:GetHeight(x + r * math.cos(a), y + r * math.sin(a), phase)
        if hh and math.abs(hh - h) > r * HANG then steil = steil + 1 end
    end
    if steil >= 3 then return nil, "Der Hang ist zu steil." end
    return h
end

-- Bodenpunkt unter der Drohne: steht sie (nicht fliegend), ist ihre Höhe der Boden
local function bodenUnterMir(p, x, y)
    local px, py, pz = p:GetLocation()
    if not p:IsFlying() and x == px and y == py then
        local h, grund = bodenPunkt(p:GetMap(), x, y, pz + 1, p:GetPhaseMask())
        if not h and grund and grund:find("steil") then return nil, grund end
        return pz
    end
    return bodenPunkt(p:GetMap(), x, y, pz + 1, p:GetPhaseMask())
end

-- Zielkreis: der Client liefert die angeklickte Oberfläche (Gelände oder Gebäudeboden) – die Höhe gilt so; geprüft
-- wird nur der Hang (Nachbarpunkte auf derselben Ebene ±6 m; Dächer o. Ä. zählen nicht).
local function zielPunkt(map, x, y, z, phase, radius)
    local r, steil = radius or 2, 0
    for i = 0, 3 do
        local a = i * math.pi / 2
        local hh = map:GetHeight(x + r * math.cos(a), y + r * math.sin(a), phase)
        if hh and math.abs(hh - z) <= 6 and math.abs(hh - z) > r * HANG then steil = steil + 1 end
    end
    if steil >= 3 then return nil, "Der Hang ist zu steil." end
    return z
end

-- Raster: Position auf m Meter, Drehung auf grad einrasten
local function einrasten(g, x, y, o)
    local r = raster[g]
    if r and r.m and r.m > 0 then
        x = math.floor(x / r.m + 0.5) * r.m
        y = math.floor(y / r.m + 0.5) * r.m
    end
    if r and r.grad and r.grad > 0 and o then
        local s = math.rad(r.grad)
        o = (math.floor(o / s + 0.5) * s) % (2 * math.pi)
    end
    return x, y, o
end

-- ------------------------------------------------------------------ Welt: Teile als echte Spawns
local onAdd -- vorwärts

local function anmelden(entry)
    if entryReg[entry] then return end
    entryReg[entry] = true
    RegisterGameObjectEvent(entry, 12, function(...) return onAdd(...) end) -- GAMEOBJECT_EVENT_ON_ADD
end

onAdd = function(_, go)
    local spawn = go:GetSpawnId()
    if not spawn or spawn == 0 then return end
    local w = proSpawn[spawn]
    if w then
        local sz = SZ[w[1]]
        local t = sz and sz.teile[w[2]]
        if t then
            t.obj = go:GetGUID()
            if t.scale ~= 1 then go:SetScale(t.scale) end
        end
    elseif wegSpawn[spawn] then
        -- nicht während des Hinzufügens löschen: kurz danach
        local mapId, inst, guid = go:GetMapId(), go:GetInstanceId(), go:GetGUID()
        CreateLuaEvent(function()
            local map = GetMapById(mapId, inst)
            local o = map and map:GetWorldObject(guid)
            if o then o:RemoveFromWorld(true) end
            wegSpawn[spawn] = nil
            WorldDBExecute("DELETE FROM sw_szene_weg WHERE spawn = " .. spawn)
        end, 200, 1)
    end
end

local function sichtbar(sz)
    if sz.aktiv then return true end
    for _, id in pairs(offen) do if id == sz.id then return true end end
    return false
end

-- geladenes Objekt zum Teil: gemerkte GUID, sonst in der Nähe des Spielers über die Spawn-Nummer
local function goFinden(p, sz, t)
    local map = GetMapById(sz.map, 0)
    if map and t.obj then
        local go = map:GetWorldObject(t.obj)
        if go then return go end
    end
    if p and p:GetMapId() == sz.map then
        for _, go in ipairs(p:GetGameObjectsInRange(400, t.entry) or {}) do
            if go:GetSpawnId() == t.spawn then
                t.obj = go:GetGUID()
                return go
            end
        end
    end
    return nil
end

local function teilSpeichern(sz, t)
    WorldDBExecute(string.format("REPLACE INTO sw_szene_teil (szene, nr, entry, x, y, z, o, scale, spawn, ebene, art, anzeige, w1, w2, w3, "
        .. "haltung, fraktion, weg) VALUES (%d, %d, %d, %.3f, %.3f, %.3f, %.4f, %.3f, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d)",
        sz.id, t.nr, t.entry, t.x, t.y, t.z, t.o, t.scale, t.spawn or 0, t.ebene or 1, t.art or 0, t.anzeige or 0, t.w1 or 0,
        t.w2 or 0, t.w3 or 0, t.haltung or 0, t.fraktion or 0, t.weg or 0))
end

-- ------------------------------------------------------------------ Darsteller (E2, SW-518)
-- NPCs der Szene sind Beschwörungen ohne Zeile in acore_world.creature: das Modul ruft sie, solange die Szene sichtbar ist
-- (aktiv oder im Editor offen) und ein Spieler in der Nähe ist; vor „reload ale“ und beim Schließen gehen sie weg.
-- fraktion: 0 Kulisse (friedlich, unangreifbar, passiv) · 1 wie Vorlage · 2 Horde · 3 Allianz · 4 feindlich
local FRAKTION_ID = { [2] = 85, [3] = 11, [4] = 14 }
local KULISSE_FLAGS = 0x2 + 0x100 + 0x200 -- NON_ATTACKABLE, IMMUNE_TO_PC, IMMUNE_TO_NPC
local kreaNamen = {}
local function kreaName(entry)
    if kreaNamen[entry] ~= nil then return kreaNamen[entry] or nil end
    local q = WorldDBQuery("SELECT IFNULL(NULLIF(l.Name, ''), t.name) FROM creature_template t LEFT JOIN creature_template_locale l "
        .. "ON l.entry = t.entry AND l.locale = 'deDE' WHERE t.entry = " .. tonumber(entry))
    kreaNamen[entry] = q and q:GetString(0) or false
    return kreaNamen[entry] or nil
end
local function teilName(t) return (t.art == 1 and kreaName(t.entry) or goName(t.entry)) or "?" end

local function darstellerAusstatten(c, t)
    if (t.anzeige or 0) > 0 then c:SetDisplayId(t.anzeige) end
    if (t.w1 or 0) + (t.w2 or 0) + (t.w3 or 0) > 0 then c:SetEquipmentSlots(t.w1 or 0, t.w2 or 0, t.w3 or 0) end
    if math.abs((t.scale or 1) - 1) > 0.001 then c:SetScale(c:GetScale() * t.scale) end
    if (t.fraktion or 0) == 0 then
        c:SetFaction(35)
        c:SetReactState(0)
        c:SetFlag(UNIT_FIELD_FLAGS, KULISSE_FLAGS)
    elseif FRAKTION_ID[t.fraktion] then
        c:SetFaction(FRAKTION_ID[t.fraktion])
    end
    c:EmoteState(t.haltung or 0)
end

-- Spieler im Umkreis? Sonst nicht rufen: eine Beschwörung lädt das Gitter, das danach wieder entladen würde
local function spielerNah(map, x, y, weite)
    for _, pl in ipairs(GetPlayersInWorld() or {}) do
        if pl:GetMapId() == map then
            local px, py = pl:GetLocation()
            if (px - x) ^ 2 + (py - y) ^ 2 < (weite or 250) ^ 2 then return true end
        end
    end
    return false
end

local function darstellerDa(sz, t)
    local map = GetMapById(sz.map, 0)
    local c = map and t.obj and map:GetWorldObject(t.obj)
    return c, map
end

local function darstellerRufen(sz, t)
    local c, map = darstellerDa(sz, t)
    if c then return c end
    t.obj = nil
    if not map or not spielerNah(sz.map, t.x, t.y) then return nil end
    c = PerformIngameSpawn(1, t.entry, sz.map, 0, t.x, t.y, t.z, t.o, false, 0, sz.phase)
    if not c then return nil end
    darstellerAusstatten(c, t)
    t.obj = c:GetGUID()
    return c
end

local function darstellerWeg(sz, t)
    local c = darstellerDa(sz, t)
    if c then c:DespawnOrUnsummon(0) end
    t.obj = nil
end

RegisterServerEvent(16, function() -- ON_LUA_STATE_CLOSE: Darsteller gehen mit dem alten Skriptstand
    for _, sz in pairs(SZ) do
        for _, t in pairs(sz.teile) do
            if t.art == 1 and t.obj then pcall(darstellerWeg, sz, t) end
        end
    end
end)

local function ausWelt(p, sz, t)
    if t.art == 1 then return darstellerWeg(sz, t) end
    if not t.spawn or t.spawn == 0 then return end
    local go = goFinden(p, sz, t)
    if go then
        go:RemoveFromWorld(true) -- löscht auch die gameobject-Zeile
    else -- nicht geladen: Zeile weg, und falls die Welt es noch kennt, beim nächsten Laden entfernen
        WorldDBExecute("DELETE FROM gameobject WHERE guid = " .. t.spawn)
        WorldDBExecute(string.format("REPLACE INTO sw_szene_weg (spawn, entry) VALUES (%d, %d)", t.spawn, t.entry))
        wegSpawn[t.spawn] = t.entry
        anmelden(t.entry)
    end
    proSpawn[t.spawn] = nil
    t.spawn, t.obj = 0, nil
end

local function inWelt(sz, t)
    if t.art == 1 then
        if ebeneAus(sz, t.ebene) then return false end
        darstellerRufen(sz, t)
        return false -- nichts zu speichern
    end
    if t.spawn and t.spawn ~= 0 then return true end
    if ebeneAus(sz, t.ebene) then return false end
    if not GetMapById(sz.map, 0) then return false end
    local go = spawnMitGroesse(t.entry, sz.map, 0, t.x, t.y, t.z, t.o, true, sz.phase, t.scale)
    if not go then return false end
    t.spawn, t.obj = go:GetSpawnId(), go:GetGUID()
    proSpawn[t.spawn] = { sz.id, t.nr }
    anmelden(t.entry)
    return true
end

local function szeneInWelt(p, sz, an)
    for _, t in pairs(sz.teile) do
        if an then
            if inWelt(sz, t) then teilSpeichern(sz, t) end
        elseif t.spawn ~= 0 or (t.art == 1 and t.obj) then
            ausWelt(p, sz, t)
            teilSpeichern(sz, t)
        end
    end
end

local function szeneSpeichern(sz, p)
    WorldDBExecute(string.format("UPDATE sw_szene SET name = '%s', phase = %d, aktiv = %d, geaendert = %d, von = '%s', "
        .. "ebenen_aus = %d, ebenen_fest = %d WHERE id = %d",
        sql(sz.name), sz.phase, sz.aktiv and 1 or 0, os.time(), sql(p and p:GetName() or ""), sz.aus or 0, sz.fest or 0, sz.id))
end

-- ------------------------------------------------------------------ Laden
do
    local q = WorldDBQuery("SELECT id, name, map, phase, aktiv, ebenen_aus, ebenen_fest FROM sw_szene")
    if q then
        repeat
            local id = q:GetUInt32(0)
            SZ[id] = { id = id, name = q:GetString(1), map = q:GetUInt32(2), phase = q:GetUInt32(3), aktiv = q:GetUInt32(4) == 1,
                       aus = q:GetUInt32(5), fest = q:GetUInt32(6), teile = {}, naechste = 0 }
        until not q:NextRow()
    end
    q = WorldDBQuery("SELECT szene, nr, entry, x, y, z, o, scale, spawn, ebene, art, anzeige, w1, w2, w3, haltung, fraktion, weg "
        .. "FROM sw_szene_teil")
    if q then
        repeat
            local sz = SZ[q:GetUInt32(0)]
            if sz then
                local t = { nr = q:GetUInt32(1), entry = q:GetUInt32(2), x = q:GetFloat(3), y = q:GetFloat(4), z = q:GetFloat(5),
                            o = q:GetFloat(6), scale = q:GetFloat(7), spawn = q:GetUInt32(8), ebene = q:GetUInt32(9),
                            art = q:GetUInt32(10), anzeige = q:GetUInt32(11), w1 = q:GetUInt32(12), w2 = q:GetUInt32(13),
                            w3 = q:GetUInt32(14), haltung = q:GetUInt32(15), fraktion = q:GetUInt32(16), weg = q:GetUInt32(17) }
                sz.teile[t.nr] = t
                if t.nr > sz.naechste then sz.naechste = t.nr end
                if t.spawn ~= 0 then
                    proSpawn[t.spawn] = { sz.id, t.nr }
                    anmelden(t.entry)
                end
            end
        until not q:NextRow()
    end
    q = WorldDBQuery("SELECT szene, pfad, name, art, schleife, punkte FROM sw_szene_pfad")
    if q then
        repeat
            local sz = SZ[q:GetUInt32(0)]
            if sz then
                local pf = { id = q:GetUInt32(1), name = q:GetString(2), art = q:GetUInt32(3), schleife = q:GetUInt32(4) == 1, punkte = {} }
                for x, y, z in q:GetString(5):gmatch("(%S+) (%S+) (%S+)") do pf.punkte[#pf.punkte + 1] = { tonumber(x), tonumber(y), tonumber(z) } end
                sz.pfade = sz.pfade or {}
                sz.pfade[pf.id] = pf
            end
        until not q:NextRow()
    end
    q = WorldDBQuery("SELECT spawn, entry FROM sw_szene_weg")
    if q then
        repeat
            wegSpawn[q:GetUInt32(0)] = q:GetUInt32(1)
            anmelden(q:GetUInt32(1))
        until not q:NextRow()
    end
    -- Nicht aktive Szenen, die beim letzten Lauf im Editor offen standen, haben noch Spawns: erst beim Öffnen/Schließen
    -- aufgeräumt. Aktive Szenen ohne Spawn (z. B. Karte war nicht geladen) setzt der Takt unten.
end

-- Takt: aktive Szenen, deren Teile noch nicht in der Welt stehen (Karte erst später geladen), nachsetzen
CreateLuaEvent(function()
    for _, sz in pairs(SZ) do
        if sz.aktiv then
            for _, t in pairs(sz.teile) do
                if t.art ~= 1 and (not t.spawn or t.spawn == 0) and inWelt(sz, t) then teilSpeichern(sz, t) end
            end
        end
    end
end, 30000, 0)

-- Darsteller-Takt: fehlende rufen (Spieler kam näher, Gitter neu geladen), tote nach einer Minute neu rufen
CreateLuaEvent(function()
    local jetzt = os.time()
    for _, sz in pairs(SZ) do
        if sichtbar(sz) then
            for _, t in pairs(sz.teile) do
                if t.art == 1 and not ebeneAus(sz, t.ebene) then
                    local c = darstellerDa(sz, t)
                    if c and c:IsDead() then
                        t.tot = t.tot or jetzt
                        if jetzt - t.tot >= 60 then darstellerWeg(sz, t); t.tot = nil end
                    elseif not c then
                        t.tot = nil
                        darstellerRufen(sz, t)
                    end
                end
            end
        end
    end
end, 5000, 0)

-- ------------------------------------------------------------------ Wege (E2, SW-518)
-- Ein Darsteller mit Weg läuft ihn ab (Schleife) oder nur auf „Probe“ einmal und kehrt dann zurück. Ankommen = 1,5 m.
-- Festgefahren (8 s ohne 0,5 m Fortschritt): zum Zielpunkt versetzen – Lehre aus SW-513 (Aufmarsch hing an Kanten).
local lauf = {} -- ["szene:nr"] = { i, c, probe, heim, gesendet, best, seit }
local function laufTakt(sz, t, pf, key)
    local c = darstellerDa(sz, t)
    if not c or c:IsDead() or c:IsInCombat() then return end
    local L = lauf[key]
    local cg = tostring(c:GetGUID())
    if not L or L.c ~= cg then -- neu gerufen: von vorn
        L = { i = 1, c = cg, probe = L and L.probe }
        lauf[key] = L
        c:SetWalk(pf.art == 0)
        if pf.art == 2 then pcall(c.SetCanFly, c, true); pcall(c.SetDisableGravity, c, true) end
    end
    local ziel = L.heim and { t.x, t.y, t.z } or pf.punkte[L.i]
    if not ziel then lauf[key] = nil; return end
    local x, y, z = c:GetLocation()
    local d = math.sqrt((x - ziel[1]) ^ 2 + (y - ziel[2]) ^ 2 + (pf.art == 2 and (z - ziel[3]) ^ 2 or 0))
    local jetzt = os.time()
    if d < 1.5 then
        if L.heim then -- Probe fertig: Blickrichtung und Haltung wie gesetzt
            if pf.schleife then lauf[key] = nil else lauf[key] = { c = cg, fertig = true } end
            c:SetFacing(t.o)
            c:EmoteState(t.haltung or 0)
            return
        end
        L.i = L.i + 1
        if L.i > #pf.punkte then
            if pf.schleife and not L.probe then L.i = 1 else L.heim = true end
        end
        L.gesendet, L.best, L.seit = nil, nil, nil
        return
    end
    if not L.best or d < L.best - 0.5 then L.best, L.seit = d, jetzt end
    if jetzt - L.seit >= 8 then
        c:NearTeleport(ziel[1], ziel[2], ziel[3], c:GetO())
        L.gesendet, L.best, L.seit = nil, nil, nil
        return
    end
    local schritt = L.heim and 0 or L.i
    if L.gesendet == schritt and not c:IsMoving() then L.gesendet = nil end -- Bewegung abgebrochen: neu schicken
    if L.gesendet ~= schritt then
        c:EmoteState(0)
        c:SetHomePosition(ziel[1], ziel[2], ziel[3], c:GetO())
        c:MoveTo(1, ziel[1], ziel[2], ziel[3], pf.art ~= 2)
        L.gesendet = schritt
    end
end

CreateLuaEvent(function()
    for _, sz in pairs(SZ) do
        if sz.pfade and sichtbar(sz) then
            for _, t in pairs(sz.teile) do
                if t.art == 1 and (t.weg or 0) ~= 0 then
                    local pf, key = sz.pfade[t.weg], sz.id .. ":" .. t.nr
                    local L = lauf[key]
                    if pf and #pf.punkte > 0 and (pf.schleife or (L and L.probe)) and not (L and L.fertig) then
                        local ok, err = pcall(laufTakt, sz, t, pf, key)
                        if not ok then print("[Szenen-Editor] Weg: " .. tostring(err)); lauf[key] = nil end
                    end
                end
            end
        end
    end
end, 500, 0)

-- ------------------------------------------------------------------ Nachrichten an den Client
local function teilSenden(p, t)
    if t.art ~= 1 then sende(p, string.format("R %d %.2f", t.entry, radiusVon(t.entry))) end
    sende(p, string.format("T %d %d %.2f %.2f %.2f %d %.2f %d %d %s", t.nr, t.entry, t.x, t.y, t.z,
        math.floor(math.deg(t.o) + 0.5) % 360, t.scale, t.ebene or 1, t.art or 0, teilName(t)))
    if t.art == 1 then
        sende(p, string.format("TD %d %d %d %d %d %d %d %d", t.nr, t.anzeige or 0, t.w1 or 0, t.w2 or 0, t.w3 or 0, t.haltung or 0,
            t.fraktion or 0, t.weg or 0))
    end
end

local function undoSenden(p)
    local u = undo[p:GetGUIDLow()]
    sende(p, string.format("U %d %d", u and #u.rueck or 0, u and #u.vor or 0))
end

-- Wege an den Client: PL (leeren), PF <id> <art> <schleife> <name>, PP <id> <x> <y> <z>, PLE
local function pfadeSenden(p, sz)
    sende(p, "PL")
    local ids = {}
    for id in pairs(sz.pfade or {}) do ids[#ids + 1] = id end
    table.sort(ids)
    for _, id in ipairs(ids) do
        local pf = sz.pfade[id]
        sende(p, string.format("PF %d %d %d %s", id, pf.art, pf.schleife and 1 or 0, pf.name))
        for _, pt in ipairs(pf.punkte) do sende(p, string.format("PP %d %.2f %.2f %.2f", id, pt[1], pt[2], pt[3])) end
    end
    sende(p, "PLE")
end

local function szeneSenden(p)
    local sz = SZ[offen[p:GetGUIDLow()] or -1]
    if not sz then
        sende(p, "SZ -")
        sende(p, "LE")
        undoSenden(p)
        return
    end
    sende(p, string.format("SZ %d %d %d %s", sz.id, sz.aktiv and 1 or 0, sz.phase, sz.name))
    sende(p, string.format("EB %d %d %d", sz.aus or 0, sz.fest or 0, aktEbene[p:GetGUIDLow()] or 1))
    sende(p, "LE")
    local nrn = {}
    for nr in pairs(sz.teile) do nrn[#nrn + 1] = nr end
    table.sort(nrn)
    for _, nr in ipairs(nrn) do teilSenden(p, sz.teile[nr]) end
    pfadeSenden(p, sz)
    undoSenden(p)
end

-- ------------------------------------------------------------------ Änderungen (mit Rückgängig)
local function kopie(t)
    if not t then return nil end
    return { entry = t.entry, x = t.x, y = t.y, z = t.z, o = t.o, scale = t.scale, ebene = t.ebene, art = t.art, anzeige = t.anzeige,
             w1 = t.w1, w2 = t.w2, w3 = t.w3, haltung = t.haltung, fraktion = t.fraktion, weg = t.weg }
end

-- Teil nr auf Zustand neu bringen (nil = entfernen); speichert und stellt in die Welt
local function teilZustand(p, sz, nr, neu)
    local t = sz.teile[nr]
    if t then ausWelt(p, sz, t) end
    if not neu then
        sz.teile[nr] = nil
        WorldDBExecute(string.format("DELETE FROM sw_szene_teil WHERE szene = %d AND nr = %d", sz.id, nr))
        sende(p, "X " .. nr)
        return
    end
    t = kopie(neu)
    t.nr, t.spawn, t.ebene = nr, 0, neu.ebene or 1
    sz.teile[nr] = t
    if nr > sz.naechste then sz.naechste = nr end
    if sichtbar(sz) then inWelt(sz, t) end
    teilSpeichern(sz, t)
    teilSenden(p, t)
end

-- gesperrte Ebene? Dann Meldung und true. Neue Teile bekommen die aktuelle Ebene des Spielers.
local function gesperrt(p, sz, nr, neu)
    local alt = sz.teile[nr]
    if neu and not neu.ebene then neu.ebene = alt and alt.ebene or aktEbene[p:GetGUIDLow()] or 1 end
    local e = (alt and ebeneFest(sz, alt.ebene) and alt.ebene) or (neu and ebeneFest(sz, neu.ebene) and neu.ebene)
    if e then
        sende(p, "F Ebene " .. e .. " ist gesperrt")
        return true
    end
    if neu and ebeneAus(sz, neu.ebene) then -- auf eine ausgeblendete Ebene setzen: Ebene wieder zeigen
        sz.aus = sz.aus - 2 ^ (neu.ebene - 1)
        sende(p, string.format("EB %d %d %d", sz.aus, sz.fest or 0, aktEbene[p:GetGUIDLow()] or 1))
        for _, t in pairs(sz.teile) do if t.ebene == neu.ebene and sichtbar(sz) and inWelt(sz, t) then teilSpeichern(sz, t) end end
    end
    return false
end

local function aendern(p, sz, nr, neu)
    if gesperrt(p, sz, nr, neu) then return end
    local g = p:GetGUIDLow()
    undo[g] = undo[g] or { rueck = {}, vor = {} }
    local u = undo[g]
    table.insert(u.rueck, { szene = sz.id, nr = nr, vorher = kopie(sz.teile[nr]), nachher = kopie(neu) })
    if #u.rueck > MAX_UNDO then table.remove(u.rueck, 1) end
    u.vor = {}
    teilZustand(p, sz, nr, neu)
    szeneSpeichern(sz, p)
    undoSenden(p)
end

-- mehrere Teile auf einmal (Mehrfachauswahl, E1c SW-525): ein Rückgängig-Schritt für alle; neu = nil löscht
local function aendernMehrere(p, sz, aenderungen)
    for _, a in ipairs(aenderungen) do
        if gesperrt(p, sz, a.nr, a.neu) then return end
    end
    local g = p:GetGUIDLow()
    undo[g] = undo[g] or { rueck = {}, vor = {} }
    local u = undo[g]
    local liste = {}
    for _, a in ipairs(aenderungen) do
        liste[#liste + 1] = { nr = a.nr, vorher = kopie(sz.teile[a.nr]), nachher = kopie(a.neu) }
    end
    table.insert(u.rueck, { szene = sz.id, liste = liste })
    if #u.rueck > MAX_UNDO then table.remove(u.rueck, 1) end
    u.vor = {}
    for _, a in ipairs(aenderungen) do teilZustand(p, sz, a.nr, a.neu) end
    szeneSpeichern(sz, p)
    undoSenden(p)
end

-- ------------------------------------------------------------------ Drohne
local function drohneAn(p)
    local g = p:GetGUIDLow()
    if zustand[g] and zustand[g].an then return end
    zustand[g] = { an = true, tempo = (zustand[g] and zustand[g].tempo) or 3,
        vorher = { gm = p:IsGM(), sicht = p:IsGMVisible(), fly = p:CanFly(), flags = p:GetUInt32Value(UNIT_FIELD_FLAGS) } }
    -- Startpunkt merken: beim Beenden kehrt die Figur dorthin zurück (die Drohne zieht der freien Kamera nach, SW-528)
    do
        local x, y, z, o = p:GetLocation()
        zustand[g].start = { map = p:GetMapId(), x = x, y = y, z = z, o = o }
    end
    -- Noch Drohne von vorher (Zustand durch „reload ale“ verloren)? Dann nicht den Drohnenzustand als „vorher“ merken.
    if p:GetDisplayId() == UNSICHTBAR then
        zustand[g].vorher = { gm = false, sicht = true, fly = false, flags = 0 }
        zustand[g].zauber = true
    end
    -- KEIN GM-Modus (Wunsch des Users 6.12.): GMs sehen alle Phasen, der Editor soll nur die eigene Phase zeigen.
    -- Stattdessen für Spieler und Kreaturen unsichtbar (GM-Unsichtbarkeit wirkt auch ohne GM-Modus), nicht angreifbar.
    if p:IsGM() then p:SetGameMaster(false) end
    p:SetGMVisible(false)
    p:SetFlag(UNIT_FIELD_FLAGS, DROHNE_FLAGS)
    p:SetCanFly(true)
    p:SetDisplayId(UNSICHTBAR)
    p:SetSpeed(MOVE_RUN, zustand[g].tempo, true)
    p:SetSpeed(MOVE_FLIGHT, zustand[g].tempo, true)
    if not p:HasSpell(ZIELZAUBER) then
        p:LearnSpell(ZIELZAUBER)
        zustand[g].zauber = true
    end
end

local function drohneAus(p)
    local g = p:GetGUIDLow()
    local z = zustand[g]
    if not z then -- Zustand unbekannt (z. B. nach „reload ale“ mitten im Editor): Drohne trotzdem abbauen
        z = { rueckfall = true, vorher = { gm = false, sicht = true, fly = false, flags = 0 } } -- sicht = true: sichtbar
    elseif not z.an then
        return
    end
    z.an = false
    p:DeMorph()
    if z.zauber or z.rueckfall then p:RemoveSpell(ZIELZAUBER) end
    ziel[g] = nil
    p:SetSpeed(MOVE_RUN, 1, true)
    p:SetSpeed(MOVE_FLIGHT, 1, true)
    p:SetCanFly(z.vorher.fly)
    p:SetGMVisible(z.vorher.sicht)
    local weg = DROHNE_FLAGS - bit_and(z.vorher.flags or 0, DROHNE_FLAGS)
    if weg > 0 then p:RemoveFlag(UNIT_FIELD_FLAGS, weg) end
    if z.vorher.gm then p:SetGameMaster(true) end
    local st = z.start
    if st then
        if p:GetMapId() == st.map then p:NearTeleport(st.x, st.y, st.z, st.o) else p:Teleport(st.map, st.x, st.y, st.z, st.o) end
    end
end

-- Szene im Editor schließen: nicht aktive Szene verschwindet aus der Welt
local function schliessen(p)
    local g = p:GetGUIDLow()
    local sz = SZ[offen[g] or -1]
    offen[g] = nil
    undo[g] = nil
    if sz and not sichtbar(sz) then szeneInWelt(p, sz, false) end
end

-- ------------------------------------------------------------------ Befehle
local befehle = {}

local function offeneSzene(p, anlegen)
    local g = p:GetGUIDLow()
    local sz = SZ[offen[g] or -1]
    if sz or not anlegen then return sz end
    return befehle.SZNEU(p, {}, os.date("Szene %d.%m. %H:%M"))
end

local function teilVon(p, nr)
    local sz = offeneSzene(p)
    local t = sz and sz.teile[tonumber(nr) or -1]
    return sz, t
end

befehle.AN = function(p)
    drohneAn(p)
    sende(p, "AN")
    szeneSenden(p)
end

befehle.AUS = function(p)
    drohneAus(p)
    sende(p, "AUS")
end

-- KAM <x> <y> <z>: freie Kamera (SW-528) schaut auf diesen Bodenpunkt. Der Server zeigt Objekte nur im Umkreis der
-- Figur, darum zieht die unsichtbare Drohne nach, sobald sie mehr als 60 m entfernt ist (knapp über dem Boden, fliegend).
befehle.KAM = function(p, a)
    local z0 = zustand[p:GetGUIDLow()]
    if not z0 or not z0.an then return end
    local x, y, z = tonumber(a[2]), tonumber(a[3]), tonumber(a[4])
    if not (x and y and z) then return end
    local px, py = p:GetLocation()
    if math.sqrt((x - px) ^ 2 + (y - py) ^ 2) < 60 then return end
    p:NearTeleport(x, y, z + 3, p:GetO())
end

befehle.TEMPO = function(p, a)
    local z = zustand[p:GetGUIDLow()]
    local n = math.max(1, math.min(10, tonumber(a[2]) or 3))
    if z then z.tempo = n end
    if z and z.an then
        p:SetSpeed(MOVE_RUN, n, true)
        p:SetSpeed(MOVE_FLIGHT, n, true)
    end
end

-- ------------------------------------------------------------------ Katalog nach Kategorien (E1b SW-524)
-- Eingeteilt nach dem Modellpfad aus GameObjectDisplayInfo; gleiche Modelle nur einmal (das erste, Allgemein-Art bevorzugt).
local KATEGORIEN = {
    { "Effekte", { "spells\\", "\\fx", "effect", "smoke", "beam", "aura", "portal", "_glow", "cloud" } },
    { "Feuer", { "torch", "brazier", "fire", "candle", "lamp", "lantern", "lightpost", "chandelier", "sconce", "flame" } },
    { "Lager", { "crate", "barrel", "box", "sack", "tent", "bedroll", "keg", "chest", "suppl", "cart", "wagon", "hay", "bag",
                 "cask", "basket", "rack", "bucket", "pot", "anvil", "forge", "table", "chair", "bench", "bed", "stool", "shelf" } },
    { "Natur", { "tree", "bush", "shrub", "rock", "boulder", "plant", "flower", "mushroom", "log", "stump", "grass", "fern",
                 "vine", "cactus", "kelp", "coral", "crystal", "bone", "skull", "skeleton", "web", "egg", "nest" } },
    { "Gebaeude", { "building", "house", "wall", "gate", "door", "tower", "bridge", "fence", "pillar", "column", "ruin", "hut",
                    "shack", "stair", "arch", "dock", "platform", "well", "bank", "scaffold", "statue", "monument", "obelisk", "stone" } },
}
local katIndex
local function kategorieVon(pfad)
    local l = pfad:lower()
    for _, k in ipairs(KATEGORIEN) do
        for _, w in ipairs(k[2]) do
            if l:find(w, 1, true) then return k[1] end
        end
    end
    return "Deko"
end
local function katIndexBauen()
    radiusVon(0) -- lädt die DBC
    katIndex = { Deko = {} }
    for _, k in ipairs(KATEGORIEN) do katIndex[k[1]] = {} end
    local q = WorldDBQuery("SELECT t.entry, t.displayId, IFNULL(NULLIF(l.name, ''), t.name) FROM gameobject_template t "
        .. "LEFT JOIN gameobject_template_locale l ON l.entry = t.entry AND l.locale = 'deDE' "
        .. "WHERE t.displayId > 0 AND t.type IN (0, 1, 2, 3, 5, 8) ORDER BY (t.type = 5) DESC, t.entry")
    local gesehen = {}
    if q then
        repeat
            local d = q:GetUInt32(1)
            local pfad = displayModell[d]
            if pfad and not gesehen[d] then
                gesehen[d] = true
                local name = q:GetString(2)
                if name == "" then name = pfad:match("([^\\]+)%.%w+$") or pfad end
                table.insert(katIndex[kategorieVon(pfad)], { q:GetUInt32(0), name })
            end
        until not q:NextRow()
    end
    for _, liste in pairs(katIndex) do table.sort(liste, function(a, b) return a[2] < b[2] end) end
end

-- KAT <kategorie> <ab>: 100 Einträge ab Stelle ab → K … und KE <anzahl> <gesamt> <ab>
befehle.KAT = function(p, a)
    if not katIndex then katIndexBauen() end
    local liste = katIndex[a[2] or ""]
    if not liste then return sende(p, "F Kategorie " .. tostring(a[2]) .. " gibt es nicht") end
    local ab = math.max(0, tonumber(a[3]) or 0)
    local n = 0
    for i = ab + 1, math.min(#liste, ab + 100) do
        sende(p, "K " .. liste[i][1] .. " " .. liste[i][2])
        n = n + 1
    end
    sende(p, string.format("KE %d %d %d", n, #liste, ab))
end

-- Hat die (erste) Anzeige der Einheit eine Zusatzanzeige (CreatureDisplayInfo.dbc Feld 3 ≠ 0)? Humanoide mit Rüstung
local extraAnzeige
local function kreaturMitAusruestung(entry)
    if not extraAnzeige then
        extraAnzeige = {}
        local f = io.open("/sw/data/dbc/CreatureDisplayInfo.dbc", "rb")
        local d = f and f:read("*a")
        if f then f:close() end
        if d and d:sub(1, 4) == "WDBC" then
            local function u32(i) local a, b, c, e = d:byte(i, i + 3); return a + b * 256 + c * 65536 + e * 16777216 end
            local n, rs = u32(5), u32(13)
            for i = 0, n - 1 do
                local o = 21 + i * rs
                if u32(o + 12) ~= 0 then extraAnzeige[u32(o)] = true end
            end
        end
    end
    local q = WorldDBQuery("SELECT CreatureDisplayID FROM creature_template_model WHERE CreatureID = " .. tonumber(entry) .. " ORDER BY Idx LIMIT 1")
    return q and extraAnzeige[q:GetUInt32(0)] or false
end

-- KMOD <entry>: Modellpfad (.m2) und Maße für die 3D-Vorschau → KM <entry> <hüllradius> <mittelhöhe> <pfad|->, R <entry> <radius>
befehle.KMOD = function(p, a)
    local entry = tonumber(a[2])
    if not entry then return end
    if entry < 0 then -- Einheit: Client zeigt per SetCreature; Figuren mit Zusatzanzeige (Ausrüstung) bleiben dort weiß → Hinweis
        return sende(p, string.format("KM %d 1.20 1.00 %s", entry, kreaturMitAusruestung(-entry) and "FIGUR" or "KREATUR"))
    end
    radiusVon(0)
    local q = WorldDBQuery("SELECT displayId FROM gameobject_template WHERE entry = " .. entry)
    local d = q and q:GetUInt32(0)
    local pfad = d and displayModell[d]
    if pfad and pfad:lower():match("%.md[xl]$") then pfad = pfad:gsub("%.%w+$", ".m2") else pfad = nil end
    -- Hüllkugel (halbe Diagonale) und Mittelhöhe der Box, damit die Vorschau das Modell einpassen kann
    local w = d and displayBox[d]
    local hr, zm = 1, 0.5
    if w then
        hr = math.max(0.2, math.sqrt((w[4] - w[1]) ^ 2 + (w[5] - w[2]) ^ 2 + (w[6] - w[3]) ^ 2) / 2)
        zm = (w[3] + w[6]) / 2
    end
    sende(p, string.format("R %d %.2f", entry, radiusVon(entry)))
    sende(p, string.format("KM %d %.2f %.2f %s", entry, hr, zm, pfad or "-"))
end

befehle.SUCH = function(p, a, rest)
    local text = (rest or ""):gsub("[^%wäöüÄÖÜß %-]", ""):sub(1, 40)
    local wo
    if tonumber(text) then
        wo = "t.entry = " .. tonumber(text)
    elseif #text >= 2 then
        wo = "(t.name LIKE '%" .. sql(text) .. "%' OR l.name LIKE '%" .. sql(text) .. "%')"
    else
        return sende(p, "F Suchwort zu kurz")
    end
    -- nur Kulissen-Arten (Tür 0, Knopf 1, Questgeber 2, Truhe 3, Allgemein 5, Lagerfeuer 8); Allgemein zuerst
    local q = WorldDBQuery("SELECT t.entry, IFNULL(NULLIF(l.name, ''), t.name) FROM gameobject_template t LEFT JOIN gameobject_template_locale l "
        .. "ON l.entry = t.entry AND l.locale = 'deDE' WHERE " .. wo .. " AND t.displayId > 0 AND t.type IN (0, 1, 2, 3, 5, 8) "
        .. "ORDER BY (t.type = 5) DESC, t.entry LIMIT 40")
    local n = 0
    if q then
        repeat
            sende(p, "K " .. q:GetUInt32(0) .. " " .. q:GetString(1))
            n = n + 1
        until not q:NextRow()
    end
    sende(p, "KE " .. n)
end

-- KREA <suchwort|nummer>: Einheiten für den Katalog (negativ gemeldet: K -entry name); ohne Auslöser/unsichtbare
befehle.KREA = function(p, a, rest)
    local text = (rest or ""):gsub("[^%wäöüÄÖÜß %-]", ""):sub(1, 40)
    local wo
    if tonumber(text) then
        wo = "t.entry = " .. tonumber(text)
    elseif #text >= 2 then
        wo = "(t.name LIKE '%" .. sql(text) .. "%' OR l.Name LIKE '%" .. sql(text) .. "%')"
    else
        return sende(p, "F Suchwort zu kurz")
    end
    local q = WorldDBQuery("SELECT t.entry, IFNULL(NULLIF(l.Name, ''), t.name) FROM creature_template t LEFT JOIN creature_template_locale l "
        .. "ON l.entry = t.entry AND l.locale = 'deDE' WHERE " .. wo .. " AND (t.flags_extra & 128) = 0 "
        .. "AND EXISTS (SELECT 1 FROM creature_template_model m WHERE m.CreatureID = t.entry) ORDER BY t.entry LIMIT 60")
    local n = 0
    if q then
        repeat
            sende(p, "K -" .. q:GetUInt32(0) .. " " .. q:GetString(1))
            n = n + 1
        until not q:NextRow()
    end
    sende(p, "KE " .. n)
end

-- DWERTE <nr> <anzeige> <w1> <w2> <w3> <haltung> <fraktion>: Darsteller ausstatten (0 = wie Vorlage)
befehle.DWERTE = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t or t.art ~= 1 then return sende(p, "F Kein Darsteller ausgewählt") end
    local neu = kopie(t)
    neu.anzeige, neu.w1, neu.w2, neu.w3 = tonumber(a[3]) or 0, tonumber(a[4]) or 0, tonumber(a[5]) or 0, tonumber(a[6]) or 0
    neu.haltung = tonumber(a[7]) or 0
    neu.fraktion = math.max(0, math.min(4, tonumber(a[8]) or 0))
    aendern(p, sz, t.nr, neu)
end

-- Wege: PNEU [art] · PPUNKT <id> <x> <y> <z> · PZURUECK <id> · PLOESCH <id> · PART <id> <art> <schleife>
--       DWEG <nr> <id|0> (Darsteller-Weg) · PROBE <nr> (einmal ablaufen, dann zurück)
local function pfadSpeichern(sz, pf)
    local z = {}
    for _, pt in ipairs(pf.punkte) do z[#z + 1] = string.format("%.2f %.2f %.2f", pt[1], pt[2], pt[3]) end
    WorldDBExecute(string.format("REPLACE INTO sw_szene_pfad (szene, pfad, name, art, schleife, punkte) VALUES (%d, %d, '%s', %d, %d, '%s')",
        sz.id, pf.id, sql(pf.name), pf.art, pf.schleife and 1 or 0, table.concat(z, "\n")))
end
local function pfadVon(p, id)
    local sz = offeneSzene(p)
    local pf = sz and sz.pfade and sz.pfade[tonumber(id) or -1]
    if sz and not pf then sende(p, "F Weg fehlt") end
    return sz, pf
end
local function wegNeuStarten(sz, id)
    for _, t in pairs(sz.teile) do
        if t.art == 1 and t.weg == id then lauf[sz.id .. ":" .. t.nr] = nil end
    end
end
befehle.PNEU = function(p, a)
    local sz = offeneSzene(p, true)
    sz.pfade = sz.pfade or {}
    local id = 1
    while sz.pfade[id] do id = id + 1 end
    local art = math.max(0, math.min(2, tonumber(a[2]) or 0))
    sz.pfade[id] = { id = id, name = "Weg " .. id, art = art, schleife = true, punkte = {} }
    pfadSpeichern(sz, sz.pfade[id])
    pfadeSenden(p, sz)
    sende(p, "PW " .. id)
end
befehle.PPUNKT = function(p, a)
    local sz, pf = pfadVon(p, a[2])
    if not pf then return end
    local x, y, z = tonumber(a[3]), tonumber(a[4]), tonumber(a[5])
    if not (x and y and z) then return end
    local letzt = pf.punkte[#pf.punkte]
    if letzt and math.sqrt((x - letzt[1]) ^ 2 + (y - letzt[2]) ^ 2) > 150 then return sende(p, "F Mehr als 150 m vom letzten Punkt") end
    local map = GetMapById(sz.map, 0)
    local bz, grund = map and zielPunkt(map, x, y, z, sz.phase, 1)
    if not bz then return sende(p, "F " .. (grund or "Karte nicht geladen")) end
    if pf.art == 2 then bz = bz + 12 end -- Fliegen: 12 m über dem Boden
    pf.punkte[#pf.punkte + 1] = { x, y, bz }
    pfadSpeichern(sz, pf)
    wegNeuStarten(sz, pf.id)
    pfadeSenden(p, sz)
end
befehle.PZURUECK = function(p, a)
    local sz, pf = pfadVon(p, a[2])
    if not pf or #pf.punkte == 0 then return end
    table.remove(pf.punkte)
    pfadSpeichern(sz, pf)
    wegNeuStarten(sz, pf.id)
    pfadeSenden(p, sz)
end
befehle.PLOESCH = function(p, a)
    local sz, pf = pfadVon(p, a[2])
    if not pf then return end
    wegNeuStarten(sz, pf.id)
    sz.pfade[pf.id] = nil
    WorldDBExecute(string.format("DELETE FROM sw_szene_pfad WHERE szene = %d AND pfad = %d", sz.id, pf.id))
    for _, t in pairs(sz.teile) do
        if t.art == 1 and t.weg == pf.id then
            local neu = kopie(t)
            neu.weg = 0
            teilZustand(p, sz, t.nr, neu) -- ohne Rückgängig: der Weg ist weg
        end
    end
    pfadeSenden(p, sz)
    sende(p, "M " .. pf.name .. " gelöscht")
end
befehle.PART = function(p, a)
    local sz, pf = pfadVon(p, a[2])
    if not pf then return end
    pf.art = math.max(0, math.min(2, tonumber(a[3]) or pf.art))
    pf.schleife = a[4] ~= "0"
    pfadSpeichern(sz, pf)
    -- Art gewechselt: Darsteller neu rufen (Fliegen an/aus)
    for _, t in pairs(sz.teile) do
        if t.art == 1 and t.weg == pf.id then
            lauf[sz.id .. ":" .. t.nr] = nil
            darstellerWeg(sz, t)
            darstellerRufen(sz, t)
        end
    end
    pfadeSenden(p, sz)
end
befehle.DWEG = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t or t.art ~= 1 then return sende(p, "F Kein Darsteller ausgewählt") end
    local id = tonumber(a[3]) or 0
    if id ~= 0 and not (sz.pfade and sz.pfade[id]) then return sende(p, "F Weg fehlt") end
    local neu = kopie(t)
    neu.weg = id
    lauf[sz.id .. ":" .. t.nr] = nil
    aendern(p, sz, t.nr, neu)
end
befehle.PROBE = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t or t.art ~= 1 or (t.weg or 0) == 0 then return sende(p, "F Erst dem Darsteller einen Weg geben") end
    local key = sz.id .. ":" .. t.nr
    lauf[key] = { probe = true }
    sende(p, "M Probe: " .. teilName(t) .. " läuft " .. sz.pfade[t.weg].name .. " einmal ab")
end

-- Szenen
befehle.SZLISTE = function(p)
    local ids = {}
    for id in pairs(SZ) do ids[#ids + 1] = id end
    table.sort(ids)
    for _, id in ipairs(ids) do
        local sz, n = SZ[id], 0
        for _ in pairs(sz.teile) do n = n + 1 end
        sende(p, string.format("SL %d %d %d %d %s", id, sz.aktiv and 1 or 0, sz.map, n, sz.name))
    end
    sende(p, "SLE")
end

befehle.SZNEU = function(p, a, rest)
    local name = (rest or ""):gsub("^%s+", ""):gsub("%s+$", ""):sub(1, 60)
    if name == "" then name = os.date("Szene %d.%m. %H:%M") end
    -- Nummer selbst vergeben: WorldDBExecute läuft asynchron, MAX(id) aus der DB kann eigene Einfügungen noch nicht sehen
    local q = WorldDBQuery("SELECT IFNULL(MAX(id), 0) FROM sw_szene")
    local id = q and q:GetUInt32(0) or 0
    for i in pairs(SZ) do if i > id then id = i end end
    id = id + 1
    WorldDBExecute(string.format("INSERT INTO sw_szene (id, name, map, phase, aktiv, geaendert, von) VALUES (%d, '%s', %d, 1, 0, %d, '%s')",
        id, sql(name), p:GetMapId(), os.time(), sql(p:GetName())))
    schliessen(p)
    SZ[id] = { id = id, name = name, map = p:GetMapId(), phase = 1, aktiv = false, teile = {}, naechste = 0 }
    offen[p:GetGUIDLow()] = id
    sende(p, "M Neue Szene „" .. name .. "“")
    szeneSenden(p)
    return SZ[id]
end

befehle.SZAUF = function(p, a)
    local sz = SZ[tonumber(a[2]) or -1]
    if not sz then return sende(p, "F Szene gibt es nicht") end
    if offen[p:GetGUIDLow()] ~= sz.id then schliessen(p) end
    offen[p:GetGUIDLow()] = sz.id
    szeneInWelt(p, sz, true)
    -- hinfliegen, wenn die Szene weit weg oder auf einer anderen Karte liegt
    local _, t = next(sz.teile)
    if t then
        local px, py = p:GetLocation()
        if p:GetMapId() ~= sz.map or math.sqrt((px - t.x) ^ 2 + (py - t.y) ^ 2) > 300 then
            p:Teleport(sz.map, t.x - 15, t.y, t.z + 12, 0)
        end
    end
    sende(p, "M Szene „" .. sz.name .. "“ geöffnet")
    szeneSenden(p)
end

befehle.SZNAME = function(p, a, rest)
    local sz = SZ[tonumber(a[2]) or -1]
    local name = rest and rest:match("^%S+%s+(.+)$")
    if not sz or not name then return sende(p, "F Szene oder Name fehlt") end
    sz.name = name:sub(1, 60)
    szeneSpeichern(sz, p)
    befehle.SZLISTE(p)
    if offen[p:GetGUIDLow()] == sz.id then szeneSenden(p) end
end

befehle.SZAKTIV = function(p, a)
    local sz = SZ[tonumber(a[2]) or -1]
    if not sz then return sende(p, "F Szene gibt es nicht") end
    sz.aktiv = a[3] == "1"
    szeneSpeichern(sz, p)
    szeneInWelt(p, sz, sichtbar(sz))
    sende(p, "M „" .. sz.name .. "“ ist " .. (sz.aktiv and "aktiv – steht dauerhaft in der Welt" or "nicht aktiv – nur im Editor sichtbar"))
    befehle.SZLISTE(p)
    if offen[p:GetGUIDLow()] == sz.id then szeneSenden(p) end
end

local function versionSichern(p, sz, grund)
    local zeilen, n = {}, 0
    for _, t in pairs(sz.teile) do
        zeilen[#zeilen + 1] = string.format("%d %.3f %.3f %.3f %.4f %.3f %d %d %d %d %d %d %d %d %d", t.entry, t.x, t.y, t.z, t.o,
            t.scale, t.ebene or 1, t.art or 0, t.anzeige or 0, t.w1 or 0, t.w2 or 0, t.w3 or 0, t.haltung or 0, t.fraktion or 0, t.weg or 0)
        n = n + 1
    end
    -- Wege (SW-518): PFAD <id> <art> <schleife> <x,y,z;x,y,z;…> <name>
    for id, pf in pairs(sz.pfade or {}) do
        local pts = {}
        for _, pt in ipairs(pf.punkte) do pts[#pts + 1] = string.format("%.2f,%.2f,%.2f", pt[1], pt[2], pt[3]) end
        zeilen[#zeilen + 1] = string.format("PFAD %d %d %d %s %s", id, pf.art, pf.schleife and 1 or 0,
            #pts > 0 and table.concat(pts, ";") or "-", pf.name)
    end
    local q = WorldDBQuery("SELECT IFNULL(MAX(version), 0) FROM sw_szene_version WHERE szene = " .. sz.id)
    sz.version = math.max(sz.version or 0, q and q:GetUInt32(0) or 0) + 1
    WorldDBExecute(string.format("INSERT INTO sw_szene_version (szene, version, zeit, von, teile, daten) VALUES (%d, %d, %d, '%s', %d, '%s')",
        sz.id, sz.version, os.time(), sql((p:GetName() or "") .. (grund and (" – " .. grund) or "")), n, sql(table.concat(zeilen, "\n"))))
    return sz.version, n
end

befehle.SZVERS = function(p, a)
    local sz = SZ[tonumber(a[2]) or -1]
    if not sz then return sende(p, "F Szene gibt es nicht") end
    local v, n = versionSichern(p, sz)
    sende(p, string.format("M Version %d gesichert (%d Teile)", v, n))
end

befehle.SZVLISTE = function(p, a)
    local id = tonumber(a[2]) or -1
    local q = WorldDBQuery("SELECT version, zeit, teile FROM sw_szene_version WHERE szene = " .. id .. " ORDER BY version DESC LIMIT 30")
    if q then
        repeat
            sende(p, string.format("VL %d %d %d", q:GetUInt32(0), q:GetUInt32(1), q:GetUInt32(2)))
        until not q:NextRow()
    end
    sende(p, "VLE")
end

befehle.SZVHOL = function(p, a)
    local sz = SZ[tonumber(a[2]) or -1]
    local v = tonumber(a[3])
    if not sz or not v then return sende(p, "F Szene oder Version fehlt") end
    local q = WorldDBQuery(string.format("SELECT daten FROM sw_szene_version WHERE szene = %d AND version = %d", sz.id, v))
    if not q then return sende(p, "F Version gibt es nicht") end
    versionSichern(p, sz, "vor Wiederherstellen von " .. v)
    for nr in pairs(sz.teile) do teilZustand(p, sz, nr, nil) end
    local nr = 0
    local altePfade = false
    for zeile in (q:GetString(0) .. "\n"):gmatch("([^\n]*)\n") do
        local w = {}
        for x in zeile:gmatch("%S+") do w[#w + 1] = tonumber(x) end
        local pid, part, psch, ppts, pname = zeile:match("^PFAD (%d+) (%d) (%d) (%S+) (.*)$")
        if pid then -- ältere Versionen ohne PFAD-Zeilen lassen die Wege, wie sie sind
            if not altePfade then
                altePfade = true
                for k in pairs(lauf) do if k:find("^" .. sz.id .. ":") then lauf[k] = nil end end
                sz.pfade = {}
                WorldDBExecute("DELETE FROM sw_szene_pfad WHERE szene = " .. sz.id)
            end
            local pf = { id = tonumber(pid), art = tonumber(part), schleife = psch == "1", name = pname, punkte = {} }
            for x, y, z in ppts:gmatch("([^,;]+),([^,;]+),([^,;]+)") do pf.punkte[#pf.punkte + 1] = { tonumber(x), tonumber(y), tonumber(z) } end
            sz.pfade[pf.id] = pf
            pfadSpeichern(sz, pf)
        elseif #w >= 6 then -- entry x y z o scale [ebene art anzeige w1 w2 w3 haltung fraktion weg]
            nr = nr + 1
            teilZustand(p, sz, nr, { entry = w[1], x = w[2], y = w[3], z = w[4], o = w[5], scale = w[6], ebene = w[7] or 1, art = w[8] or 0,
                anzeige = w[9] or 0, w1 = w[10] or 0, w2 = w[11] or 0, w3 = w[12] or 0, haltung = w[13] or 0, fraktion = w[14] or 0,
                weg = w[15] or 0 })
        end
    end
    sz.naechste = nr
    undo[p:GetGUIDLow()] = nil
    szeneSpeichern(sz, p)
    sende(p, string.format("M Version %d wiederhergestellt (%d Teile)", v, nr))
    if offen[p:GetGUIDLow()] == sz.id then szeneSenden(p) end
end

befehle.SZWEG = function(p, a)
    local sz = SZ[tonumber(a[2]) or -1]
    if not sz then return sende(p, "F Szene gibt es nicht") end
    versionSichern(p, sz, "vor Löschen")
    for _, t in pairs(sz.teile) do ausWelt(p, sz, t) end
    WorldDBExecute("DELETE FROM sw_szene_teil WHERE szene = " .. sz.id)
    WorldDBExecute("DELETE FROM sw_szene_pfad WHERE szene = " .. sz.id)
    WorldDBExecute("DELETE FROM sw_szene WHERE id = " .. sz.id)
    for g, id in pairs(offen) do if id == sz.id then offen[g] = nil; undo[g] = nil end end
    SZ[sz.id] = nil
    sende(p, "M Szene „" .. sz.name .. "“ gelöscht (letzter Stand bleibt als Version in sw_szene_version)")
    befehle.SZLISTE(p)
    szeneSenden(p)
end

-- Teile
local function neuesTeil(p, sz, entry, x, y, z, o)
    local g = p:GetGUIDLow()
    local r = raster[g] or {}
    if r.zdreh then o = math.random() * 2 * math.pi end
    x, y, o = einrasten(g, x, y, o)
    local scale = r.zgross and (0.85 + math.random() * 0.3) or 1
    aendern(p, sz, sz.naechste + 1, { entry = entry, x = x, y = y, z = z, o = o, scale = scale })
    return sz.naechste
end

befehle.SETZ = function(p, a)
    local entry = tonumber(a[2])
    if not entry or not goName(entry) then return sende(p, "F Objekt " .. tostring(a[2]) .. " gibt es nicht") end
    local sz = offeneSzene(p, true)
    if p:GetMapId() ~= sz.map then return sende(p, "F Die Szene liegt auf einer anderen Karte") end
    local x, y, _, o = p:GetLocation()
    if a[3] == "vor" then x, y = x + 6 * math.cos(o), y + 6 * math.sin(o) end
    local g = p:GetGUIDLow()
    if raster[g] and raster[g].m and raster[g].m > 0 then x, y = einrasten(g, x, y) end
    local z, grund = bodenUnterMir(p, x, y)
    if not z then return sende(p, "F " .. grund) end
    neuesTeil(p, sz, entry, x, y, z, o)
end

befehle.SCHIEB = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t then return sende(p, "F Teil fehlt") end
    local vor, seite = tonumber(a[3]) or 0, tonumber(a[4]) or 0
    local o = p:GetO()
    local x = t.x + vor * math.cos(o) + seite * math.cos(o - math.pi / 2)
    local y = t.y + vor * math.sin(o) + seite * math.sin(o - math.pi / 2)
    local z, grund = bodenPunkt(p:GetMap(), x, y, t.z + 4, sz.phase, 2 * t.scale)
    if not z then return sende(p, "F " .. grund) end
    local neu = kopie(t)
    neu.x, neu.y, neu.z = x, y, z
    aendern(p, sz, t.nr, neu)
end

befehle.DREH = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t then return sende(p, "F Teil fehlt") end
    local neu = kopie(t)
    neu.o = (t.o + math.rad(tonumber(a[3]) or 0)) % (2 * math.pi)
    aendern(p, sz, t.nr, neu)
end

befehle.GROSS = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t then return sende(p, "F Teil fehlt") end
    local neu = kopie(t)
    neu.scale = math.max(0.25, math.min(5, t.scale * (tonumber(a[3]) or 1)))
    aendern(p, sz, t.nr, neu)
end

befehle.WERTE = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t then return sende(p, "F Teil fehlt") end
    local x, y, grad, s = tonumber(a[3]), tonumber(a[4]), tonumber(a[5]), tonumber(a[6])
    if not (x and y and grad and s) then return sende(p, "F Zahlen unvollständig") end
    local neu = kopie(t)
    if x ~= t.x or y ~= t.y then
        if math.sqrt((x - t.x) ^ 2 + (y - t.y) ^ 2) > 500 then return sende(p, "F Mehr als 500 m auf einmal – lieber per Zielkreis") end
        local map = GetMapById(sz.map, 0)
        local z, grund = map and bodenPunkt(map, x, y, t.z + 4, sz.phase, 2 * t.scale)
        if not z then return sende(p, "F " .. (grund or "Karte nicht geladen")) end
        neu.x, neu.y, neu.z = x, y, z
    end
    neu.o = math.rad(grad % 360)
    neu.scale = math.max(0.25, math.min(5, s))
    aendern(p, sz, t.nr, neu)
end

befehle.DOPPEL = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t then return sende(p, "F Teil fehlt") end
    local o = p:GetO() - math.pi / 2 -- rechts neben das Original
    local d = 3 * t.scale
    local x, y = t.x + d * math.cos(o), t.y + d * math.sin(o)
    local map = GetMapById(sz.map, 0)
    local z, grund = map and bodenPunkt(map, x, y, t.z + 4, sz.phase, 2 * t.scale)
    if not z then return sende(p, "F " .. (grund or "Karte nicht geladen")) end
    aendern(p, sz, sz.naechste + 1, { entry = t.entry, x = x, y = y, z = z, o = t.o, scale = t.scale, ebene = t.ebene })
end

-- ------------------------------------------------------------------ Mehrfachauswahl (E1c, SW-525)
-- Der Client meldet die Gruppe mit „MW 3,5,7“ (lange Listen in Stücken: „MW+ …“), danach wirkt ein M-Befehl auf alle.
local wahl = {} -- [guid] = { nr, … }
local function wahlSetzen(p, text, dazu)
    local g = p:GetGUIDLow()
    local w = dazu and wahl[g] or {}
    for n in tostring(text or ""):gmatch("%d+") do w[#w + 1] = tonumber(n) end
    wahl[g] = w
end
befehle.MW = function(p, a) wahlSetzen(p, a[2], false) end
befehle["MW+"] = function(p, a) wahlSetzen(p, a[2], true) end

local function gruppeVon(p)
    local sz = offeneSzene(p)
    if not sz then return nil end
    local ts, gesehen = {}, {}
    for _, nr in ipairs(wahl[p:GetGUIDLow()] or {}) do
        local t = sz.teile[nr]
        if t and not gesehen[nr] then gesehen[nr] = true; ts[#ts + 1] = t end
    end
    if #ts == 0 then sende(p, "F Keine Teile ausgewählt"); return nil end
    return sz, ts
end

local function gruppenMitte(ts)
    local x, y = 0, 0
    for _, t in ipairs(ts) do x, y = x + t.x, y + t.y end
    return x / #ts, y / #ts
end

-- Jedes Teil nach fn(t) → x, y, o, scale, Höhenfaktor[, Bezugshöhe]. Die Höhe über dem Boden bleibt (gestapelte Kisten
-- bleiben gestapelt, ×Faktor beim Skalieren). Passt ein Teil nicht, ändert sich nichts.
local function gruppeUmsetzen(p, sz, ts, fn, kopien)
    local map = GetMapById(sz.map, 0)
    if not map then return sende(p, "F Karte nicht geladen") end
    local aend, nrn = {}, {}
    for i, t in ipairs(ts) do
        local x, y, o, s, f, zRef = fn(t)
        local alt = map:GetHeight(t.x, t.y, sz.phase)
        local dz = (alt and alt <= t.z + 0.5) and math.max(0, t.z - alt) or 0
        local z, grund = bodenPunkt(map, x, y, zRef or (t.z - dz + 4), sz.phase, 2 * s)
        if not z then return sende(p, string.format("F #%d: %s", t.nr, grund)) end
        local nr = kopien and (sz.naechste + i) or t.nr
        aend[#aend + 1] = { nr = nr, neu = { entry = t.entry, x = x, y = y, z = z + dz * f, o = o, scale = s, ebene = t.ebene } }
        nrn[#nrn + 1] = nr
    end
    aendernMehrere(p, sz, aend)
    if kopien then
        wahl[p:GetGUIDLow()] = nrn
        sende(p, "GW " .. table.concat(nrn, ","))
    end
end

befehle.MSCHIEB = function(p, a)
    local sz, ts = gruppeVon(p)
    if not sz then return end
    local vor, seite = tonumber(a[2]) or 0, tonumber(a[3]) or 0
    local o = p:GetO()
    local dx = vor * math.cos(o) + seite * math.cos(o - math.pi / 2)
    local dy = vor * math.sin(o) + seite * math.sin(o - math.pi / 2)
    gruppeUmsetzen(p, sz, ts, function(t) return t.x + dx, t.y + dy, t.o, t.scale, 1 end)
end

befehle.MDREH = function(p, a) -- um die Mitte der Gruppe
    local sz, ts = gruppeVon(p)
    if not sz then return end
    local w = math.rad(tonumber(a[2]) or 0)
    local cx, cy = gruppenMitte(ts)
    local c, s = math.cos(w), math.sin(w)
    gruppeUmsetzen(p, sz, ts, function(t)
        local dx, dy = t.x - cx, t.y - cy
        return cx + dx * c - dy * s, cy + dx * s + dy * c, (t.o + w) % (2 * math.pi), t.scale, 1
    end)
end

befehle.MGROSS = function(p, a) -- Größe und Abstände zur Mitte
    local sz, ts = gruppeVon(p)
    if not sz then return end
    local f = math.max(0.5, math.min(2, tonumber(a[2]) or 1))
    for _, t in ipairs(ts) do
        if t.scale * f < 0.25 or t.scale * f > 5 then return sende(p, "F #" .. t.nr .. " wäre zu klein oder zu groß (0,25–5)") end
    end
    local cx, cy = gruppenMitte(ts)
    gruppeUmsetzen(p, sz, ts, function(t) return cx + (t.x - cx) * f, cy + (t.y - cy) * f, t.o, t.scale * f, f end)
end

befehle.MHOL = function(p) -- Mitte der Gruppe zur Drohne
    local sz, ts = gruppeVon(p)
    if not sz then return end
    if p:GetMapId() ~= sz.map then return sende(p, "F Die Szene liegt auf einer anderen Karte") end
    local px, py, pz = p:GetLocation()
    local cx, cy = gruppenMitte(ts)
    gruppeUmsetzen(p, sz, ts, function(t) return t.x + px - cx, t.y + py - cy, t.o, t.scale, 1, pz + 4 end)
end

befehle.MDOPPEL = function(p) -- Kopie der Gruppe rechts daneben (Blickrichtung der Drohne), die Kopie wird ausgewählt
    local sz, ts = gruppeVon(p)
    if not sz then return end
    local o = p:GetO() - math.pi / 2
    local ux, uy = math.cos(o), math.sin(o)
    local lo, hi = math.huge, -math.huge
    for _, t in ipairs(ts) do
        local d, r = t.x * ux + t.y * uy, (t.art == 1 and 0.7 or radiusVon(t.entry)) * t.scale
        lo, hi = math.min(lo, d - r), math.max(hi, d + r)
    end
    local w = hi - lo + 1
    gruppeUmsetzen(p, sz, ts, function(t) return t.x + w * ux, t.y + w * uy, t.o, t.scale, 1 end, true)
end

-- Ebenen: MEBENE n (Gruppe/Teil per MW auf Ebene n) · EAKT n (neue Teile) · EAUS n 0|1 (ausblenden) · EFEST n 0|1 (sperren)
local function ebeneNr(x) local e = tonumber(x); return e and e >= 1 and e <= EBENEN and math.floor(e) or nil end
local function ebenenSenden(p, sz)
    sende(p, string.format("EB %d %d %d", sz.aus or 0, sz.fest or 0, aktEbene[p:GetGUIDLow()] or 1))
end
befehle.MEBENE = function(p, a)
    local e = ebeneNr(a[2])
    if not e then return sende(p, "F Ebene 1–" .. EBENEN) end
    local sz, ts = gruppeVon(p)
    if not sz then return end
    local aend = {}
    for _, t in ipairs(ts) do
        local neu = kopie(t)
        neu.ebene = e
        aend[#aend + 1] = { nr = t.nr, neu = neu }
    end
    aendernMehrere(p, sz, aend)
end
befehle.EAKT = function(p, a)
    local e = ebeneNr(a[2])
    if not e then return sende(p, "F Ebene 1–" .. EBENEN) end
    aktEbene[p:GetGUIDLow()] = e
    local sz = offeneSzene(p)
    if sz then ebenenSenden(p, sz) end
end
local function ebeneSchalten(p, a, feld)
    local e = ebeneNr(a[2])
    local sz = offeneSzene(p)
    if not e or not sz then return sende(p, "F Ebene 1–" .. EBENEN .. " in einer offenen Szene") end
    local an = a[3] == "1"
    if ebeneBit(sz[feld], e) ~= an then sz[feld] = (sz[feld] or 0) + (an and 1 or -1) * 2 ^ (e - 1) end
    if feld == "aus" then
        for _, t in pairs(sz.teile) do
            if t.ebene == e then
                if an and (t.spawn ~= 0 or t.obj) then ausWelt(p, sz, t); teilSpeichern(sz, t)
                elseif not an and sichtbar(sz) and inWelt(sz, t) then teilSpeichern(sz, t) end
            end
        end
    end
    szeneSpeichern(sz, p)
    ebenenSenden(p, sz)
end
befehle.EAUS = function(p, a) ebeneSchalten(p, a, "aus") end
befehle.EFEST = function(p, a) ebeneSchalten(p, a, "fest") end

befehle.MWEG = function(p)
    local sz, ts = gruppeVon(p)
    if not sz then return end
    local aend = {}
    for _, t in ipairs(ts) do aend[#aend + 1] = { nr = t.nr } end
    aendernMehrere(p, sz, aend)
    wahl[p:GetGUIDLow()] = {}
end

-- Verwaiste Objekte in der Nähe entfernen: gespeicherter Spawn, dessen gameobject-Zeile fehlt (z. B. Szene gelöscht,
-- während das Objekt nicht gefunden wurde). Normale Welt-Objekte haben ihre Zeile und bleiben.
-- „WAISEN <weite> <entry>“: zusätzlich ungespeicherte Objekte dieses Eintrags (liegengebliebene Vorschau nach „reload ale“)
befehle.WAISEN = function(p, a)
    local weite = math.max(5, math.min(200, tonumber(a[2]) or 60))
    local nurEntry = tonumber(a[3])
    local eigene = {}
    for _, gs in pairs(geist) do if gs.go then eigene[tostring(gs.go)] = true end end
    local weg = {}
    for _, go in ipairs(p:GetGameObjectsInRange(weite) or {}) do
        local spawn = go:GetSpawnId()
        local waise = spawn and spawn > 0 and not proSpawn[spawn] and not WorldDBQuery("SELECT 1 FROM gameobject WHERE guid = " .. spawn)
        local geistRest = nurEntry and go:GetEntry() == nurEntry and (not spawn or spawn == 0) and not eigene[tostring(go:GetGUID())]
        if waise or geistRest then
            weg[#weg + 1] = go:GetEntry() .. "#" .. spawn
            go:RemoveFromWorld(false)
        end
    end
    print("[Szenen-Editor] WAISEN " .. p:GetName() .. ": " .. (#weg > 0 and table.concat(weg, " ") or "keine"))
    sende(p, "M " .. #weg .. " verwaiste Objekte entfernt" .. (#weg > 0 and (" (" .. table.concat(weg, ", ") .. ")") or ""))
end

befehle.HOL = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t then return sende(p, "F Teil fehlt") end
    if p:GetMapId() ~= sz.map then return sende(p, "F Die Szene liegt auf einer anderen Karte") end
    local x, y = p:GetLocation()
    x, y = einrasten(p:GetGUIDLow(), x, y)
    local z, grund = bodenUnterMir(p, x, y)
    if not z then return sende(p, "F " .. grund) end
    local neu = kopie(t)
    neu.x, neu.y, neu.z = x, y, z
    aendern(p, sz, t.nr, neu)
end

befehle.HIN = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t then return sende(p, "F Teil fehlt") end
    if p:GetMapId() ~= sz.map then
        p:Teleport(sz.map, t.x - 8 * math.cos(t.o), t.y - 8 * math.sin(t.o), t.z + 4, t.o)
    else
        p:NearTeleport(t.x - 8 * math.cos(t.o), t.y - 8 * math.sin(t.o), t.z + 4, t.o)
    end
end

befehle.WEG = function(p, a)
    local sz, t = teilVon(p, a[2])
    if not t then return sende(p, "F Teil fehlt") end
    aendern(p, sz, t.nr, nil)
end

befehle.LEER = function(p)
    local sz = offeneSzene(p)
    if not sz then return end
    local v = versionSichern(p, sz, "vor Alles weg")
    for nr, t in pairs(sz.teile) do
        if not ebeneFest(sz, t.ebene) then teilZustand(p, sz, nr, nil) end
    end
    undo[p:GetGUIDLow()] = nil
    szeneSpeichern(sz, p)
    undoSenden(p)
    sende(p, "M Alles weg – der Stand davor liegt als Version " .. v .. " bereit")
end

befehle.LISTE = function(p) szeneSenden(p) end

local function undoSchritt(p, rueck)
    local u = undo[p:GetGUIDLow()]
    local von, nach = u and (rueck and u.rueck or u.vor), u and (rueck and u.vor or u.rueck)
    local s = von and von[#von]
    if not s then return sende(p, rueck and "F Nichts rückgängig zu machen" or "F Nichts zu wiederholen") end
    local sz = SZ[s.szene]
    if not sz or offen[p:GetGUIDLow()] ~= sz.id then return sende(p, "F Schritt gehört zu einer anderen Szene") end
    for _, e in ipairs(s.liste or { s }) do
        local t, ziel = sz.teile[e.nr], rueck and e.vorher or e.nachher
        if (t and ebeneFest(sz, t.ebene)) or (ziel and ebeneFest(sz, ziel.ebene)) then
            return sende(p, "F Der Schritt betrifft eine gesperrte Ebene")
        end
    end
    table.remove(von)
    table.insert(nach, s)
    if s.liste then
        for _, e in ipairs(s.liste) do teilZustand(p, sz, e.nr, rueck and e.vorher or e.nachher) end
    else
        teilZustand(p, sz, s.nr, rueck and s.vorher or s.nachher)
    end
    szeneSpeichern(sz, p)
    undoSenden(p)
end
befehle.RUECK = function(p) undoSchritt(p, true) end
befehle.VOR = function(p) undoSchritt(p, false) end

befehle.RASTER = function(p, a)
    local g = p:GetGUIDLow()
    raster[g] = raster[g] or {}
    raster[g].m = math.max(0, math.min(50, tonumber(a[2]) or 0))
    raster[g].grad = math.max(0, math.min(180, tonumber(a[3]) or 0))
end

befehle.ZUFALL = function(p, a)
    local g = p:GetGUIDLow()
    raster[g] = raster[g] or {}
    raster[g].zdreh = a[2] == "1"
    raster[g].zgross = a[3] == "1"
end

-- Zielkreis (Wunsch des Users 6.12.: mit dem Cursor setzen/versetzen). Der Editor bringt Zauber 30012 für die Dauer
-- des Editor-Modus bei; der Client wirft ihn per Zielkreis (geschützter Knopf, vorher ZIEL …), der Server nimmt den
-- Zielpunkt aus PLAYER_EVENT_ON_SPELL_CAST.
local geistAmZiel -- vorwärts (Abschnitt Vorschau-Objekt)

befehle.ZIEL = function(p, a)
    local art, wert = a[2], tonumber(a[3])
    if art == "GEIST" then
        ziel[p:GetGUIDLow()] = { art = art }
    elseif (art == "SETZ" or art == "HIN") and wert then
        ziel[p:GetGUIDLow()] = { art = art, wert = wert }
    else
        ziel[p:GetGUIDLow()] = nil
    end
end

local function amZiel(p, x, y, z)
    local g = p:GetGUIDLow()
    local w = ziel[g]
    if not w then return sende(p, "F Erst „Setzen“ oder „Versetzen“ wählen, dann auf den Boden klicken.") end
    local map = p:GetMap()
    if w.art == "GEIST" then
        return geistAmZiel(p, x, y, z)
    elseif w.art == "SETZ" then
        if not goName(w.wert) then return sende(p, "F Objekt " .. w.wert .. " gibt es nicht") end
        local sz = offeneSzene(p, true)
        if map:GetMapId() ~= sz.map then return sende(p, "F Die Szene liegt auf einer anderen Karte") end
        x, y = einrasten(g, x, y)
        local bz, grund = zielPunkt(map, x, y, z, sz.phase)
        if not bz then return sende(p, "F " .. grund) end
        neuesTeil(p, sz, w.wert, x, y, bz, p:GetO())
        -- „SETZ“ bleibt stehen: nochmal „Setzen“ klicken setzt das nächste Stück derselben Art
    else
        local sz, t = teilVon(p, w.wert)
        if not t then ziel[g] = nil; return sende(p, "F Teil fehlt") end
        if map:GetMapId() ~= sz.map then return sende(p, "F Teil liegt auf einer anderen Karte") end
        x, y = einrasten(g, x, y)
        local bz, grund = zielPunkt(map, x, y, z, sz.phase, 2 * t.scale)
        if not bz then return sende(p, "F " .. grund) end
        local neu = kopie(t)
        neu.x, neu.y, neu.z = x, y, bz
        aendern(p, sz, t.nr, neu)
        ziel[g] = nil
    end
end

RegisterPlayerEvent(5, function(_, p, spell) -- PLAYER_EVENT_ON_SPELL_CAST
    if spell:GetEntry() ~= ZIELZAUBER then return end
    local z0 = zustand[p:GetGUIDLow()]
    if not z0 or not z0.an then return end
    local x, y, z = spell:GetTargetDest()
    if type(x) ~= "number" or type(z) ~= "number" then return sende(p, "F Kein Zielpunkt erkannt.") end
    local ok, err = pcall(amZiel, p, x, y, z)
    if not ok then
        print("[Szenen-Editor] Fehler am Zielkreis: " .. tostring(err))
        sende(p, "F Serverfehler, siehe Log")
    end
end)

-- ------------------------------------------------------------------ Vorschau-Objekt („Geist“, Wunsch des Users 6.12.)
-- Statt Zielkreis hängt das gewählte Objekt als vorläufiges Objekt (nicht gespeichert) am Boden unter der Drohne und
-- wandert mit. Drehen/Skalieren vor dem Absetzen, F setzt es ab. Objekte lassen sich in 3.3.5 nicht verschieben:
-- bei Bewegung wird der Geist neu gesetzt (erst der neue, dann der alte weg). Der Server kennt die Lage der Drohne aus
-- den Bewegungspaketen (etwa alle 0,5 s während der Fahrt) – im Stand sitzt der Geist genau.
geist = {}             -- (oben deklariert) [guidLow] = { pguid, entry, nr, o, scale, go, map, inst, x, y, z, ok, grund, neu }

-- spaeter = erst kurz nach dem neuen wegnehmen: die beiden überlappen einen Augenblick statt eines Lochs (kein Flackern)
local function geistGoWeg(gs, spaeter)
    if not gs.go then return end
    local mapId, inst, guid = gs.map, gs.inst, gs.go
    gs.go = nil
    local function weg()
        local map = GetMapById(mapId, inst)
        local o = map and map:GetWorldObject(guid)
        if o and o.DespawnOrUnsummon then o:DespawnOrUnsummon(0) elseif o then o:RemoveFromWorld(false) end
    end
    if spaeter then CreateLuaEvent(weg, 120, 1) else weg() end
end

-- „reload ale“ vergisst die Geister; vorher wegräumen, sonst bleiben sie als Objekt in der Welt stehen (6.12.)
RegisterServerEvent(16, function() -- ON_LUA_STATE_CLOSE
    for _, gs in pairs(geist) do geistGoWeg(gs) end
end)

local function geistAus(g, p)
    local gs = geist[g]
    if not gs then return end
    geistGoWeg(gs)
    geist[g] = nil
    if p then sende(p, "G -") end
end

local function geistMelden(p, gs)
    if gs.art ~= 1 then sende(p, string.format("R %d %.2f", gs.entry, radiusVon(gs.entry))) end
    sende(p, string.format("G %d %d %d %.2f %d %s", gs.art == 1 and -gs.entry or gs.entry, gs.nr or 0, math.floor(math.deg(gs.o) + 0.5) % 360,
        gs.scale, gs.ok and 1 or 0, gs.ok and teilName(gs) or (gs.grund or "")))
end

-- Lage bestimmen (Mauspunkt vom Client, sonst unter der Drohne) und den Geist nötigenfalls neu setzen
local MAUS_WEITE = 300
local function geistNachfuehren(p, gs)
    local g = p:GetGUIDLow()
    local x, y, o, z, grund
    if gs.maus then
        x, y, o = einrasten(g, gs.maus.x, gs.maus.y, gs.o)
        local px, py = p:GetLocation()
        if math.sqrt((x - px) ^ 2 + (y - py) ^ 2) > MAUS_WEITE then
            grund = "Zu weit weg – näher heranfliegen."
        else
            z, grund = zielPunkt(p:GetMap(), x, y, gs.maus.z, p:GetPhaseMask(), 2 * gs.scale)
        end
    else
        local px, py = p:GetLocation()
        x, y, o = einrasten(g, px, py, gs.o)
        z, grund = bodenUnterMir(p, x, y)
    end
    if z then z = stapeln(p, gs, x, y, z) end
    local warOk = gs.ok
    gs.ok, gs.grund = z ~= nil, grund
    if not z then
        geistGoWeg(gs)
        if warOk ~= false then geistMelden(p, gs) end
        return
    end
    if gs.go and not gs.neu and gs.map == p:GetMapId() and math.abs(x - gs.x) < 0.3 and math.abs(y - gs.y) < 0.3
       and math.abs(z - gs.z) < 0.3 then
        return
    end
    local alt = { go = gs.go, map = gs.map, inst = gs.inst }
    local go
    if gs.art == 1 then -- Darsteller-Vorschau: friedlich, unangreifbar
        go = PerformIngameSpawn(1, gs.entry, p:GetMapId(), p:GetInstanceId(), x, y, z, o, false, 0, p:GetPhaseMask())
        if go then darstellerAusstatten(go, { fraktion = 0, scale = gs.scale }) end
    else
        go = spawnMitGroesse(gs.entry, p:GetMapId(), p:GetInstanceId(), x, y, z, o, false, p:GetPhaseMask(), gs.scale)
    end
    geistGoWeg(alt, true)
    gs.go = nil
    if go then
        gs.go, gs.map, gs.inst = go:GetGUID(), p:GetMapId(), p:GetInstanceId()
    end
    gs.x, gs.y, gs.z = x, y, z
    if gs.neu or warOk == false then geistMelden(p, gs) end
    sende(p, string.format("GP %.2f %.2f %.2f %d", x, y, z, math.floor(math.deg(o) + 0.5) % 360)) -- für den Hilfsring
    gs.neu = false
end

CreateLuaEvent(function()
    for g, gs in pairs(geist) do
        local p = GetPlayerByGUID(gs.pguid)
        if not p then
            geistAus(g)
        else
            local ok, err = pcall(geistNachfuehren, p, gs)
            if not ok then
                print("[Szenen-Editor] Fehler am Geist: " .. tostring(err))
                geistAus(g, p)
            end
        end
    end
end, 200, 0)

local function zufallFuer(g, gs)
    local r = raster[g] or {}
    if r.zdreh then gs.o = math.random() * 2 * math.pi end
    gs.scale = r.zgross and (0.85 + math.random() * 0.3) or 1
end

-- GEIST <entry> = neues Teil vorbereiten | GEIST T <nr> = vorhandenes Teil versetzen
befehle.GEIST = function(p, a)
    local g = p:GetGUIDLow()
    local z0 = zustand[g]
    if not z0 or not z0.an then return sende(p, "F Erst den Editor einschalten") end
    local alt = geist[g]
    local gs = { pguid = p:GetGUID(), neu = true, o = alt and alt.o or p:GetO(), scale = 1 }
    if a[2] == "T" then
        local sz, t = teilVon(p, a[3])
        if not t then return sende(p, "F Teil fehlt") end
        if p:GetMapId() ~= sz.map then return sende(p, "F Teil liegt auf einer anderen Karte") end
        if ebeneFest(sz, t.ebene) then return sende(p, "F Ebene " .. t.ebene .. " ist gesperrt") end
        gs.entry, gs.nr, gs.o, gs.scale, gs.art = t.entry, t.nr, t.o, t.scale, t.art
        gs.teilObj = t.obj
    else
        local entry = tonumber(a[2])
        if entry and entry < 0 then -- Darsteller (Katalog „Einheiten“ schickt die Nummer negativ)
            entry = -entry
            if not kreaName(entry) then return sende(p, "F Einheit " .. entry .. " gibt es nicht") end
            gs.art = 1
        elseif not entry or not goName(entry) then
            return sende(p, "F Objekt " .. tostring(a[2]) .. " gibt es nicht")
        end
        gs.entry = entry
        zufallFuer(g, gs)
        if gs.art == 1 then gs.scale = 1 end
    end
    if alt then gs.go, gs.map, gs.inst, gs.maus = alt.go, alt.map, alt.inst, alt.maus end -- alter Geist geht beim Neusetzen weg
    geist[g] = gs
    geistNachfuehren(p, gs)
end

-- GPOS <x> <y> <z>: Bodenpunkt unter dem Mauszeiger (DLL SW_MausBoden) – Vorschau sofort dorthin | GPOS - = unter die Drohne
befehle.GPOS = function(p, a)
    local gs = geist[p:GetGUIDLow()]
    if not gs then return end
    local x, y, z = tonumber(a[2]), tonumber(a[3]), tonumber(a[4])
    if x and y and z then gs.maus = { x = x, y = y, z = z } else gs.maus = nil end
    geistNachfuehren(p, gs)
end

befehle.GDREH = function(p, a)
    local gs = geist[p:GetGUIDLow()]
    if not gs then return end
    gs.o = (gs.o + math.rad(tonumber(a[2]) or 0)) % (2 * math.pi)
    gs.neu = true
    geistNachfuehren(p, gs)
end

befehle.GGROSS = function(p, a)
    local gs = geist[p:GetGUIDLow()]
    if not gs then return end
    gs.scale = math.max(0.25, math.min(5, gs.scale * (tonumber(a[2]) or 1)))
    gs.neu = true
    geistNachfuehren(p, gs)
end

-- Vorschau an (x, y, z) absetzen: neues Teil (Vorschau bleibt für das nächste) oder vorhandenes Teil versetzen
local function geistAbsetzen(p, gs, x, y, z)
    local g = p:GetGUIDLow()
    local _, _, o = einrasten(g, x, y, gs.o)
    if gs.nr then
        local sz, t = teilVon(p, gs.nr)
        if not t then geistAus(g, p); return sende(p, "F Teil fehlt") end
        local neu = kopie(t)
        neu.x, neu.y, neu.z, neu.o, neu.scale = x, y, z, o, gs.scale
        aendern(p, sz, t.nr, neu)
        geistAus(g, p) -- Versetzen ist ein einzelner Schritt
    else
        local sz = offeneSzene(p, true)
        if p:GetMapId() ~= sz.map then return sende(p, "F Die Szene liegt auf einer anderen Karte") end
        aendern(p, sz, sz.naechste + 1, { entry = gs.entry, x = x, y = y, z = z, o = o, scale = gs.scale, art = gs.art or 0 })
        -- Geist bleibt: das nächste Stück derselben Art (mit neuem Zufall, falls eingeschaltet)
        local r = raster[g] or {}
        if r.zdreh or r.zgross then
            zufallFuer(g, gs)
            gs.neu = true
            geistNachfuehren(p, gs)
        end
    end
end

-- Absolutwerte beim Setzen in Schritten (SW-527): GORI <grad> (Objekt schaut zum Mauszeiger), GSKAL <größe> (Ziehen)
befehle.GORI = function(p, a)
    local gs = geist[p:GetGUIDLow()]
    local grad = tonumber(a[2])
    if not gs or not grad then return end
    gs.o = math.rad(grad % 360)
    gs.neu = true
    geistNachfuehren(p, gs)
end

befehle.GSKAL = function(p, a)
    local gs = geist[p:GetGUIDLow()]
    local s = tonumber(a[2])
    if not gs or not s then return end
    gs.scale = math.max(0.25, math.min(5, s))
    gs.neu = true
    geistNachfuehren(p, gs)
end

befehle.GSETZ = function(p)
    local gs = geist[p:GetGUIDLow()]
    if not gs then return sende(p, "F Erst ein Objekt im Katalog wählen") end
    geistNachfuehren(p, gs)
    if not gs.ok then return sende(p, "F " .. (gs.grund or "Hier geht es nicht")) end
    geistAbsetzen(p, gs, gs.x, gs.y, gs.z)
end

-- Mit der Maus (Zielkreis, Taste G): Vorschau dort absetzen, wo geklickt wurde
geistAmZiel = function(p, x, y, z)
    local g = p:GetGUIDLow()
    local gs = geist[g]
    if not gs then return sende(p, "F Erst ein Objekt im Katalog wählen, dann G drücken und auf den Boden klicken") end
    x, y = einrasten(g, x, y)
    local bz, grund = zielPunkt(p:GetMap(), x, y, z, p:GetPhaseMask(), 2 * gs.scale)
    if not bz then return sende(p, "F " .. grund) end
    geistAbsetzen(p, gs, x, y, bz)
end

befehle.GAUS = function(p) geistAus(p:GetGUIDLow(), p) end

do -- Editor beenden nimmt auch den Geist weg
    local ausAlt = befehle.AUS
    befehle.AUS = function(p, a)
        geistAus(p:GetGUIDLow(), p)
        return ausAlt(p, a)
    end
end

local function OnAddonMessage(event, sender, typ, prefix, nachricht)
    if prefix ~= PREFIX then return end
    if not sender or not nachricht then return false end
    if sender:GetGMRank() < RANG then
        sende(sender, "F Der Editor ist nur für Spielleiter")
        return false
    end
    local a = {}
    for w in nachricht:gmatch("%S+") do a[#a + 1] = w end
    local f = befehle[a[1] or ""]
    if f then
        local rest = nachricht:match("^%S+%s+(.*)$")
        local ok, err = pcall(f, sender, a, rest)
        if not ok then
            print("[Szenen-Editor] Fehler bei „" .. nachricht .. "“: " .. tostring(err))
            sende(sender, "F Serverfehler, siehe Log")
        end
    end
    return false -- nicht als Flüstern zustellen
end

RegisterServerEvent(30, OnAddonMessage) -- ADDON_EVENT_ON_MESSAGE

-- Abmelden im Editor-Modus: Drohne zurücknehmen, Szene schließen (nicht aktive verschwindet aus der Welt)
RegisterPlayerEvent(4, function(_, p) -- PLAYER_EVENT_ON_LOGOUT
    local g = p:GetGUIDLow()
    geistAus(g)
    if zustand[g] and zustand[g].an then drohneAus(p) end
    zustand[g] = nil
    schliessen(p)
    raster[g] = nil
end)
