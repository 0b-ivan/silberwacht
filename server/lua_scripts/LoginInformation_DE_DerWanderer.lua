-- Created for WowEmulation.com by Deluxt
-- This script will send a message to the player when they login with information about their account and character.
--[[     GERMAN REPACK LEGENDEN
 /      \    /      \   |       \              
|  ▓▓▓▓▓▓\  |  ▓▓▓▓▓▓\  | ▓▓▓▓▓▓▓  ______      
 \▓▓__| ▓▓   \▓▓__| ▓▓  | ▓▓____  |      \     
  |     ▓▓    |     ▓▓  | ▓▓    \  \▓▓▓▓▓▓\    
 __\▓▓▓▓▓\   __\▓▓▓▓▓\   \▓▓▓▓▓▓▓\/      ▓▓   
|  \__| ▓▓__|  \__| ▓▓__|  \__| ▓▓  ▓▓▓▓▓▓▓    
 \▓▓    ▓▓  \\▓▓    ▓▓  \\▓▓    ▓▓\▓▓    ▓▓ 
  \▓▓▓▓▓▓ \▓▓ \▓▓▓▓▓▓ \▓▓ \▓▓▓▓▓▓  \▓▓▓▓▓▓▓ 
╔══════════════════════════════════════════╗
║   German Translation by Der_Wanderer     ║
╠══════════════════════════════════════════╣
║- <Der Wanderer>                          ║
║- https://github.com/German0Mike          ║
║- Status: 100 %                           ║
║- Discord: https://discord.gg/zmYUKrA33U  ║
║- Easy to Modify /Leicht zu bearbeiten    ║
║- Immer auf den neusten Stand             ║                                          
║               ᶘ ᵒᴥᵒᶅ       2024          ║          
╚══════════════════════════════════════════╝
--]]
print(">>>Skript: Lade Startinformationen...")

-- If you want a custom message just set this to true and change the customMessage variable.
local useCustomMessage = true
local customMessage = "Herzlich willkommen"

local function GetAccountInfo(player)
    local accountId = player:GetAccountId()
    local latency = player:GetLatency()
    return "|cff60a9e4Account-ID: |cffffffff"..accountId.." |cff60a9e4Latenz: |cffffffff"..latency.."MS"
end

local function GetRace(player)
    local races = {
        [1] = "Mensch",
        [2] = "Ork",
        [3] = "Zwerg",
        [4] = "Nachtelf",
        [5] = "Untod",
        [6] = "Tauren",
        [7] = "Gnom",
        [8] = "Troll",
        [10] = "Blutelf",
        [11] = "Draenei"
    }

    return races[player:GetRace()]
end

local function GetClass(player)
    local classes = {
        [1] = "Krieger",
        [2] = "Paladin",
        [3] = "Jäger",
        [4] = "Schurke",
        [5] = "Priester",
        [6] = "Todesritter",
        [7] = "Schamane",
        [8] = "Magier",
        [9] = "Hexenmeister",
        [11] = "Druide"
    }

    return classes[player:GetClass()]
end

local function GetCharacterInfo(player)
    local name = player:GetName()
    local guid = player:GetGUIDLow()
    local level = player:GetLevel()
    local race = GetRace(player)
    local class = GetClass(player)
    return "|cff60a9e4Charakter: |cffffffff"..name.." |cff60a9e4Guid: |cffffffff"..guid.." |cff60a9e4Stufe: |cffffffff"..level.." |cff60a9e4Rasse: |cffffffff"..race.." |cff60a9e4Klasse: |cffffffff"..class
end

local function GetOtherInfo(player)
    local coinage = player:GetCoinage()
    local copper = coinage % 100
    local silver = math.floor(coinage / 100) % 100
    local gold = math.floor(coinage / 10000)
    local mail = player:GetMailCount()
    return "|cff60a9e4Vermögen: |cffffffff"..gold.."g "..silver.."s "..copper.."c |cff60a9e4Postfach: |cffffffff"..mail
end

-- SW 2026-11-21: Login-Chat aufgeräumt – statt sechs Zeilen (Trennstriche, Account-ID, Latenz, GUID, Stufe, Rasse, Klasse)
-- nur noch eine persönliche Zeile mit Vermögen und Post. Server und Kapitel stehen in der Nachricht des Tages (SW_Kapitel.lua).
-- SW SW-453/454 (5.12.): Der ganze Login-Chat entsteht hier, in fester Reihenfolge und ohne Technik:
--   Willkommen in Azeroth, Ivan!                          (nur neue Charaktere; Geld/Briefe seit 6.12. weg)
--   Cains Archiv: …                                       (SW_CainLogin aus SW_CainBrief.lua, höchstens einmal am Tag)
--   1177 Abenteurer unterwegs · Begleiter: Yolata (19), Vanora (19)
-- „Gerade unterwegs: X Spieler und Y Bots“ (Benachrichtigung_DE_DerWanderer.lua) und die Begleiter-Liste von Playerbots
-- (Patch 0016) fallen dafür weg. Die Liste aller Charaktere gibt es weiter mit #who im Chat.
SW_LoginInfoAktiv = true   -- SW_CainBrief.lua grüßt dann nicht selbst, sondern über diese Zeilen

local BLAU, WEISS, ENDE = "|cff60a9e4", "|cffffffff", "|r"

local function unterwegs()
    local n = 0
    for _, v in pairs(GetPlayersInWorld(2) or {}) do
        if not (SW_IsGeist and SW_IsGeist(v)) then n = n + 1 end
    end
    return n
end

-- Begleiter (Bot-Buddy, Patch 0016) aus acore_playerbots – die Welt verbindet sich dort mit demselben Benutzer
local function begleiter(player)
    local q = CharDBQuery("SELECT c.name, c.level FROM acore_playerbots.playerbots_buddy b JOIN characters c ON c.guid = b.bot "
        .. "WHERE b.owner = " .. player:GetGUIDLow() .. " ORDER BY b.bound_at")
    local out = {}
    if q then repeat out[#out + 1] = q:GetString(0) .. " (" .. q:GetUInt32(1) .. ")" until not q:NextRow() end
    return out
end

local function OnLogin(event, player)
    if SW_IsBot and SW_IsBot(player) then return end
    if SW_IsGeist and SW_IsGeist(player) then return end
    -- User 6.12.: eigenes Geld (und Post – zeigt das Briefsymbol an der Minikarte) interessiert beim Einloggen nicht;
    -- nur Relevantes oder gar nichts. Begrüßt wird nur noch ein ganz neuer Charakter.
    if (player:GetTotalPlayedTime() or 0) < 60 then
        player:SendBroadcastMessage(BLAU .. "Willkommen in Azeroth, " .. WEISS .. player:GetName() .. BLAU .. "!" .. ENDE)
    end

    local cain = SW_CainLogin and SW_CainLogin(player)
    if cain then player:SendBroadcastMessage(cain) end

    local zeile = BLAU .. unterwegs() .. " Abenteurer unterwegs" .. ENDE
    local b = begleiter(player)
    if #b > 0 then zeile = zeile .. " " .. BLAU .. "· Begleiter:" .. ENDE .. " " .. table.concat(b, ", ") end
    player:SendBroadcastMessage(zeile)
end

RegisterPlayerEvent(3, OnLogin)