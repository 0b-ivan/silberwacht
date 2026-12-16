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
print(">>>Skript: Lade Automatische Wiederbelebung...")
local SPELL_ID = 51916

function OnKilledByCreature(event, killer, killed)
    killed:CastSpell(killed, SPELL_ID, true)
end

RegisterPlayerEvent(8, OnKilledByCreature)
