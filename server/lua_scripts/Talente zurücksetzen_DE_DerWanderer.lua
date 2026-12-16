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
print(">>>Skript: Lade Talenteservice...")
local npcid = 700001


local function LoadDB(player)
    local guid = player:GetGUIDLow()
    local Q = CharDBQuery("SELECT spell FROM character_spell where guid = "..guid)
    if (Q) then
        repeat
            local spell = Q:GetUInt32(0)
            player:RemoveSpell(spell, false, true)
        until not Q:NextRow()
    end
end


--[[ local guid = player:GetGUIDLow()
local Q = CharDBQuery("SELECT spell FROM character_spell WHERE guid =" .. guid)
if (Q) then
    repeat
        local spell = Q:GetUInt32(0)
        player:RemoveSpell(spell, false, true)
    until not Q:NextRow()
end
player:SendBroadcastMessage(
    "|cFFFFFF9F" .. creature:GetName() .. " says: I remove all your spells " .. player:GetName()
) ]]


--[[ local DatabaseCache = {}

local function LoadDatabase()
    local guid = player:GetGUIDLow()
    local Q = CharDBQuery("SELECT guid, spell FROM character_spell where guid = "..guid)
    if (Q) then
        repeat
            DatabaseCache[Q:GetUInt32(0)] = {
                spell = Q:GetUInt32(1)
            }
        until not Q:NextRow()
    end
end
LoadDatabase() ]]

local function OnHelloTestVendor(event, player, creature)
    player:GossipMenuAddItem(0, "Heile mich und setze meine Cooldowns zurück.", 0, 3)
    player:GossipMenuAddItem(3, "Talente zurücksetzen", 0, 4)
    player:GossipMenuAddItem(0, "Doch nichts...", 0, 999)
    player:GossipSendMenu(1, creature)
    return
end

local function OnGossipTestVendor(event, player, creature, sender, intid, code, menu_id)
    if (intid == 1) then
        if (tonumber(code)) then
            player:SetCoinage(math.ceil(tonumber(code) * 10000))
            player:SendBroadcastMessage(
                "|cFFFFFF9F" .. creature:GetName() .. " says: I gave you " .. tonumber(code) .. " gold don't spend it all in one place."
            )
            player:GossipComplete()
        end
    end
    if (intid == 2) then
        if (tonumber(code)) then
            player:AddItem((tonumber(code)))
            player:SendBroadcastMessage(
                "|cFFFFFF9F" .. creature:GetName() .. " says: Added the item " .. GetItemLink(code) .. "."
            )
        end
    end

    if (intid == 3) then
        player:SetHealth(player:GetMaxHealth())
        player:SetPower(player:GetMaxPower(0), 0)
        player:ResetAllCooldowns()
        player:SendBroadcastMessage("|cFFFFFF9F" .. creature:GetName() .. " sagt: Du wurdest geheilt und deine Cooldowns sind wieder einsetzbar!")
    end

    if (intid == 4) then
        player:ResetTalents(true)
        player:SendBroadcastMessage("|cFFFFFF9F" .. creature:GetName() .. " sagt: Dein Talentbaum hab ich zurückgesetzt.")
    end

    if (intid == 5) then
player:SaveToDB()
        LoadDB(player)
        -- local Entry = DatabaseCache[spell]
        -- player:RemoveSpell(Entry, false, true)
        -- player:KickPlayer()
    end

    if (intid == 6) then
        player:AddItem((tonumber(code)))
    end
    if (intid == 999) then
        player:GossipComplete()
    end

    OnHelloTestVendor(event, player, creature)

end


RegisterCreatureGossipEvent(npcid, 1, OnHelloTestVendor)
RegisterCreatureGossipEvent(npcid, 2, OnGossipTestVendor)

-- player:SendBroadcastMessage("|cFFFFFF9F" .. creature:GetName() .. " says: ")

