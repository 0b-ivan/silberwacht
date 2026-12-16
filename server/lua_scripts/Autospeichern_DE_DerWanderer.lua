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
print(">>>Skript: Lade Automatisches speichern...")
local SCRIPT_ENABLED = true  -- Set this to false to disable the script
local eventStarted = true

local function saveAllPlayers(eventId, delay, repeats)
    if SCRIPT_ENABLED then
        print("Meldung: Speichere alle Onlinecharaktere")
        local players = GetPlayersInWorld()
        for i, player in ipairs(players) do
          if not (SW_IsBot and SW_IsBot(player)) then -- Bots speichert mod-playerbots selbst
            print("Speichere Charakter: " .. player:GetName())
            player:SaveToDB()
          end
        end
        print("Alle aktiven Spieler wurden gespeichert")
    end
end

local function onPlayerLogin(event, player)
    if SW_IsBot and SW_IsBot(player) then return end
    if SCRIPT_ENABLED then
        print("Charakter " .. player:GetName() .. " hat sich eingeloggt.")
        if not eventStarted then
            print("Speichern vorhin nicht möglich, es wird jetzt gespeichert")
            CreateLuaEvent(saveAllPlayers, 90000, 0) -- 60000 milliseconds = 1 minute, 0 means repeat infinitely
            eventStarted = true
            print("Alle Spieler werden jetzt gespeichert")
        else
            print("Es wurde gespeichert.")
        end
    end
end

if SCRIPT_ENABLED then
    RegisterPlayerEvent(3, onPlayerLogin) -- 3 is PLAYER_EVENT_ON_LOGIN
end
