local MODULE_NAME = "Eluna playerAnnounce"
local MODULE_VERSION = '1.0.1'
local MODULE_AUTHOR = "Mpromptu Gaming"
--[[     GERMAN UNITY CORE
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
║- Discord: https://discord.gg/nWBy35Crac  ║
║- Easy to Modify /Leicht zu bearbeiten    ║
║- Immer auf den neusten Stand             ║                                          
║               ᶘ ᵒᴥᵒᶅ       2026          ║          
╚══════════════════════════════════════════╝
]] --
print(">>>Skript: Lade Benachrichtigungen...")

local function getTeamColor(player)
    if player:GetTeam() == 0 then
        return ""
    else
        return ""
    end
end

local function getTeamName(player)
    if player:GetTeam() == 0 then
        return "Allianz"
    else
        return "Horde"
    end
end

-- SW 2026-11-08: schaltbar über .anmeldungen channel|welt|aus (extensions/SW_Ansage.ext)
local ansage = SW_Ansage.Anmeldungen()

local function announce(player, action)
    local msg = getTeamName(player).." Charakter "..player:GetName().." hat "..action.."."
    print("["..MODULE_NAME.."]: "..msg)
    ansage.Melden(player, "hat "..action.." ("..getTeamName(player)..").", getTeamColor(player)..msg)
end

-- SW 2026-11-20 (Spieltest TBC): Klassen deutsch (GetClassAsString lieferte „Mage“), und die Startgebiete der
-- Blutelfen/Draenei liegen zwar technisch auf Karte 530, gehören aber zu den Östlichen Königreichen bzw. Kalimdor
-- (vorher: „Aennus [Stufe: 1 Mage - Horde - Scherbenwelt]“ in Immersangwald).
local KLASSEN = {
    [1] = "Krieger", [2] = "Paladin", [3] = "Jäger", [4] = "Schurke", [5] = "Priester",
    [6] = "Todesritter", [7] = "Schamane", [8] = "Magier", [9] = "Hexenmeister", [11] = "Druide",
}
local ZONE_KONTINENT = {
    [3430] = "Östliche Königreiche", [3433] = "Östliche Königreiche", [3487] = "Östliche Königreiche", [4080] = "Östliche Königreiche",
    [3524] = "Kalimdor", [3525] = "Kalimdor", [3557] = "Kalimdor", [3455] = "Kalimdor",  -- 3455 Das Nordmeer
}
local function ortVon(v)
    return ZONE_KONTINENT[v:GetZoneId()] or v:GetMap():GetName()
end

local function listPlayers(player)
    player:SendBroadcastMessage("Ist jetzt online:")
    local allPlayers = GetPlayersInWorld(2)
    for k, v in pairs(allPlayers) do
        player:SendBroadcastMessage(""..
            getTeamColor(v)..
            v:GetName()..
            " [Stufe: "..v:GetLevel()..
            " "..(KLASSEN[v:GetClass()] or v:GetClassAsString()).." - "..
            getTeamName(v).." - "..
            ortVon(v).."]")
    end
end

local function onChatMessage(event, player, msg, _, lang)
    if (msg:find('#who') == 1) then
        listPlayers(player)
        return false
    end
end

-- SW 2026-11-21: Beim Login keine Liste aller Charaktere mehr (mit Bots 50–200 Zeilen, der Rest des Login-Chats ging
-- darin unter) – nur noch eine Zeile mit der Zahl. Die ganze Liste gibt es weiter mit #who im Chat. Bots bekommen nichts.
local function onLogin(event, player)
    announce(player, "die Welt betreten")
    -- SW SW-453 (5.12.): „Gerade unterwegs: X Spieler und Y Bots“ entfällt – die Zahl steht ohne das Wort Bots als
    -- „N Abenteurer unterwegs“ in der Login-Zeile (LoginInformation_DE_DerWanderer.lua).
end

local function onLogout(event, player)
    announce(player, "die Welt verlassen")
end

RegisterPlayerEvent(18, onChatMessage)
RegisterPlayerEvent(3, onLogin)
RegisterPlayerEvent(4, onLogout)
