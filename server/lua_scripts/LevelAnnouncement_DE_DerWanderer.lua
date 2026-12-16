--[[     GERMAN UNITY CORE
╔══════════════════════════════════════════╗
║   German Translation by Der_Wanderer     ║
╠══════════════════════════════════════════╣
║- <Der Wanderer>                          ║
║- https://github.com/German0Mike          ║
║- Discord: https://discord.gg/nWBy35Crac  ║
╚══════════════════════════════════════════╝
-- Created for WowEmulation.com by Deluxt
--]]
-- Glückwünsche zum Stufenaufstieg.
-- Umbau SW (2026-11-08): eigener Channel + Schalter (Baustein extensions/SW_Ansage.ext).
--
--   Mitlesen:   /join Stufenaufstieg   Abschalten für sich:  /leave Stufenaufstieg
--   .stufenaufstieg                    zeigt den Stand (alle Spieler), Kurzform .glueckwunsch
--   .stufenaufstieg channel|welt|aus   Modus umschalten (GM ab Rang 2 / Konsole)
--   .stufenaufstieg bots an|aus        Aufstiege von Bots mitmelden oder nicht
--   .stufenaufstieg nurmax an|aus      nur das Erreichen der Höchststufe melden
--
-- Stand in acore_characters.sw_stufenaufstieg, z. B. per SQL:
--   REPLACE INTO sw_stufenaufstieg (k, v) VALUES ('modus', 'aus');

print(">>>Skript: Lade Stufenbenachrichtigung...")

local ansage = SW_Ansage.Neu{
    titel    = "Stufenaufstieg",
    channel  = "Stufenaufstieg",
    befehl   = "stufenaufstieg",
    aliase   = { "glueckwunsch" },
    tabelle  = "sw_stufenaufstieg",
    schalter = {
        bots   = { standard = "an",  werte = { "an", "aus" }, text = "Bot-Aufstiege" },
        nurmax = { standard = "aus", werte = { "an", "aus" }, text = "Nur Höchststufe" },
    },
}

local function MaxLevel()
    return tonumber(GetConfigValue("MaxPlayerLevel")) or 80
end

local function OnLevelUp(event, player, oldLevel)
    local level = player:GetLevel()
    if level <= oldLevel then return end            -- Stufe gesenkt (GM-Befehl)
    local max = MaxLevel()
    if ansage.settings.nurmax == "an" and level < max then return end

    local name = player:GetName()
    if level >= max then
        ansage.Melden(player,
            "hat die Höchststufe " .. level .. " erreicht – herzlichen Glückwunsch!",
            "|cffffffff" .. name .. "|cff60a9e4 hat soeben die Höchststufe erreicht! Neue Stufe: |cffffffff" .. level .. "|cff60a9e4!")
    else
        ansage.Melden(player,
            "hat Stufe " .. level .. " erreicht – herzlichen Glückwunsch!",
            "|cff60a9e4Wir beglückwünschen |cffffffff" .. name .. "|cff60a9e4 für die neue Stufe |cffffffff" .. level .. "|cff60a9e4!")
    end
end

RegisterPlayerEvent(13, OnLevelUp)
