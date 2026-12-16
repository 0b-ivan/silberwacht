--[[
SW Erweiterungssperre (14.11.2026)

Sorgt dafür, dass Waren aus noch nicht freigeschalteten Erweiterungen nicht über Bots ins
Auktionshaus kommen. Die Phase richtet sich – wie beim AH-Bot (AHBot.lua) – nach MaxPlayerLevel:
  bis 60  -> nur Classic erlaubt (gesperrt: alles ab Eintrag 24284 und die Liste AHBot/ItemsVanilla.lua)
  bis 70  -> Classic + TBC erlaubt (gesperrt: ab 39657 und AHBot/ItemsTBC.lua)
  darüber -> nichts gesperrt, das Skript tut nichts.

Gesperrt werden nur Waren, die man überhaupt versteigern kann (nicht seelengebunden, keine Questgegenstände).
Ausgenommen ist, was in der aktuellen Welt ohnehin zu bekommen ist:
  - Beute von Gegnern bis MaxPlayerLevel, die in den freigeschalteten Welten stehen
    (Classic: Östliche Königreiche + Kalimdor; TBC: zusätzlich Scherbenwelt),
    z. B. Bärenflanke oder Knusprige Spinnenbeine, die in 3.3.5 von Classic-Tieren fallen,
  - einfache Startausrüstung (Waffe/Rüstung, Gegenstandsstufe <= 5, Qualität grau/weiß).

Alle 10 Minuten (erstmals 1 Minute nach dem Laden), nur für Bot-Charaktere
(Konten RNDBOT* und AHBOT; echte Spieler werden nie angefasst):
  1. Auktionen mit gesperrten Waren laufen aus (time = 1, dann "reload auctions"), Gebote gehen
     per Post an den Bietenden zurück. Die Ware geht per Post an den Bot zurück.
  2. Gesperrte Waren in Taschen und Bank werden gelöscht (nie angelegte Ausrüstung, nie Taschen
     selbst). Online: über den Spieler im Speicher, offline: per SQL. Ausgenommen sind Verbrauchsgüter,
     Reagenzien und Munition: die verkaufen die Bots nie (playerbots-Patch 0008), und Playerbots füllt
     sie beim Ausrüsten ohnehin wieder auf.
  3. Gesperrte Waren in der Post von Offline-Bots werden gelöscht.

Die gesperrten Einträge stehen in acore_characters.sw_erweiterung_gesperrt (wird bei jedem Laden neu gefüllt).
Neu laden ohne Neustart: SOAP/Konsole "reload ale".
]]

if GetStateMapId and GetStateMapId() ~= -1 then return end

local TABLE        = "sw_erweiterung_gesperrt"
local AUTH_DB      = "acore_auth"
local INTERVAL_MS  = 10 * 60 * 1000
local FIRST_MS     = 60 * 1000
local TAG          = "[SW Erweiterungssperre]"

local maxLevel = tonumber(GetConfigValue("MaxPlayerLevel")) or 60
local phase = (maxLevel <= 60 and 1) or (maxLevel <= 70 and 2) or 3

if phase >= 3 then
    print(TAG .. " MaxPlayerLevel " .. maxLevel .. " -> keine Sperre (WotLK frei).")
    return
end

local PHASES = {
    [1] = { list = require("ItemsVanilla"), maxEntry = 24284, maps = "0,1",     name = "Classic" },
    [2] = { list = require("ItemsTBC"),     maxEntry = 39657, maps = "0,1,530", name = "Classic + TBC" },
}
local P = PHASES[phase]

-- Bot-Charaktere (Zufalls-Bots und AH-Bot); echte Spieler nie.
local BOT_ACCOUNTS = "(SELECT id FROM " .. AUTH_DB .. ".account WHERE username LIKE 'RNDBOT%' OR username = 'AHBOT')"

local ready = false

local function inList(t)
    return table.concat(t, ",")
end

-- Welche Einträge gesperrt sind, rechnet die Welt-DB aus.
local BLOCKED_QUERY = string.format([[
    SELECT t.entry, t.class FROM item_template t
    WHERE (t.entry >= %d OR t.entry IN (%s))
      AND t.bonding IN (0, 2, 3) AND t.class <> 12
      AND NOT (t.class IN (2, 4) AND t.ItemLevel <= 5 AND t.Quality <= 1)
      AND t.entry NOT IN (
          SELECT l.Item FROM creature_loot_template l
          JOIN creature_template ct ON ct.lootid = l.Entry
          WHERE l.Reference = 0 AND ct.maxlevel <= %d
            AND EXISTS (SELECT 1 FROM creature c WHERE c.id = ct.entry AND c.map IN (%s)))
]], P.maxEntry, inList(P.list), maxLevel, P.maps)

local function fillTable(entries, done)
    local i = 1
    local function nextBatch()
        if i > #entries then return done() end
        local batch = {}
        for j = i, math.min(i + 1999, #entries) do batch[#batch + 1] = "(" .. entries[j][1] .. "," .. entries[j][2] .. ")" end
        i = i + 2000
        CharDBQueryAsync("INSERT IGNORE INTO " .. TABLE .. " (entry, class) VALUES " .. table.concat(batch, ","), function() nextBatch() end)
    end
    nextBatch()
end

local function sweepAuctions()
    CharDBQueryAsync([[
        SELECT a.id, a.buyguid, a.lastbid FROM auctionhouse a
        JOIN item_instance ii ON ii.guid = a.itemguid
        JOIN ]] .. TABLE .. [[ g ON g.entry = ii.itemEntry
        JOIN characters c ON c.guid = a.itemowner
        WHERE a.time > 1 AND c.account IN ]] .. BOT_ACCOUNTS, function(res)
        if not res then return end
        local ids, refunds = {}, {}
        repeat
            local id, buyer, bid = res:GetUInt32(0), res:GetUInt32(1), res:GetUInt32(2)
            ids[#ids + 1] = id
            if buyer ~= 0 and bid > 0 then refunds[#refunds + 1] = { buyer, bid } end
        until not res:NextRow()
        CharDBQueryAsync("UPDATE auctionhouse SET buyguid = 0, lastbid = 0, time = 1 WHERE id IN (" .. inList(ids) .. ")", function()
            RunCommand("reload auctions")
            for _, r in ipairs(refunds) do
                SendMail("Gebot erstattet", "Das Auktionshaus hat ein Angebot zurückgezogen. Anbei erhaltet Ihr Euer Gebot zurück.", r[1], 0, 41, 0, r[2])
            end
            print(string.format("%s %d Bot-Auktion(en) mit gesperrten Waren beendet, %d Gebot(e) erstattet.", TAG, #ids, #refunds))
        end)
    end)
end

local function sweepBags()
    -- Nicht: angelegte Ausrüstung (0-18), Taschenplätze (19-22), Bankfach-Taschenplätze (67-73).
    CharDBQueryAsync([[
        SELECT ci.guid, ii.guid, c.online FROM character_inventory ci
        JOIN item_instance ii ON ii.guid = ci.item
        JOIN ]] .. TABLE .. [[ g ON g.entry = ii.itemEntry
        JOIN characters c ON c.guid = ci.guid
        WHERE NOT (ci.bag = 0 AND (ci.slot < 23 OR ci.slot BETWEEN 67 AND 73))
          AND g.class NOT IN (0, 5, 6)
          AND c.account IN ]] .. BOT_ACCOUNTS, function(res)
        if not res then return end
        local online, offline = 0, {}
        repeat
            local owner, itemGuid, isOnline = res:GetUInt32(0), res:GetUInt32(1), res:GetUInt32(2)
            local player = GetPlayerByGUID(GetPlayerGUID(owner))
            if player then
                local item = player:GetItemByGUID(GetItemGUID(itemGuid))
                if item and item:GetEntry() ~= 0 and not item:IsEquipped() and not item:IsBag() then
                    player:RemoveItem(item, item:GetCount())
                    online = online + 1
                end
            elseif isOnline == 0 then
                offline[#offline + 1] = itemGuid
            end
        until not res:NextRow()
        if #offline > 0 then
            -- online = 0 noch einmal beim Löschen prüfen: der Bot könnte sich inzwischen angemeldet haben.
            CharDBExecute([[
                DELETE ci, ii FROM character_inventory ci
                JOIN item_instance ii ON ii.guid = ci.item
                JOIN characters c ON c.guid = ci.guid AND c.online = 0
                WHERE ii.guid IN (]] .. inList(offline) .. ")")
        end
        if online + #offline > 0 then
            print(string.format("%s %d gesperrte Ware(n) aus Bot-Taschen entfernt (%d online, %d offline).", TAG, online + #offline, online, #offline))
        end
    end)
end

local function sweepMail()
    CharDBExecute([[
        DELETE mi, ii FROM mail_items mi
        JOIN item_instance ii ON ii.guid = mi.item_guid
        JOIN ]] .. TABLE .. [[ g ON g.entry = ii.itemEntry
        JOIN characters c ON c.guid = mi.receiver AND c.online = 0
        WHERE g.class NOT IN (0, 5, 6) AND c.account IN ]] .. BOT_ACCOUNTS)
end

local function sweep()
    if not ready then return end
    sweepAuctions()
    sweepBags()
    sweepMail()
end

CharDBQueryAsync("CREATE TABLE IF NOT EXISTS " .. TABLE .. " (entry INT UNSIGNED NOT NULL PRIMARY KEY, class TINYINT UNSIGNED NOT NULL DEFAULT 0) ENGINE=InnoDB", function()
    CharDBQueryAsync("DELETE FROM " .. TABLE, function()
        WorldDBQueryAsync(BLOCKED_QUERY, function(res)
            local entries = {}
            if res then
                repeat entries[#entries + 1] = { res:GetUInt32(0), res:GetUInt32(1) } until not res:NextRow()
            end
            fillTable(entries, function()
                ready = true
                print(string.format("%s MaxPlayerLevel %d -> nur %s; %d Einträge gesperrt.", TAG, maxLevel, P.name, #entries))
            end)
        end)
    end)
end)

CreateLuaEvent(function() sweep() end, FIRST_MS, 1)
CreateLuaEvent(function() sweep() end, INTERVAL_MS, 0)
