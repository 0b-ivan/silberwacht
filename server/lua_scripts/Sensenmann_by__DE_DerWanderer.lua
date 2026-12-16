-- Created for WowEmulation.com by Deluxt
-- German Translation by Der_Wanderer (https://github.com/German0Mike)
--
-- Der Sensenmann meldet, wenn jemand stirbt.
-- Umbau SW (2026-11-08): eigener Channel + Schalter (Baustein extensions/SW_Ansage.ext).
--
--   Mitlesen:   /join Sensenmann       Abschalten für sich:  /leave Sensenmann
--   .sensenmann                        zeigt den Stand (alle Spieler)
--   .sensenmann channel|welt|aus       Modus umschalten (GM ab Rang 2 / Konsole)
--   .sensenmann bots an|aus            Tode von Bots mitmelden oder nicht
--
-- Stand in acore_characters.sw_sensenmann, z. B. per SQL:
--   REPLACE INTO sw_sensenmann (k, v) VALUES ('modus', 'aus');
-- (Umgebungstode – Ertrinken, Sturz, Lava – meldet dieser ALE-Stand nicht: Event 40 ist unbelegt.)

print(">>>Skript: Lade Sensenmann...")

local PREFIX = "|cffff0000[Der Sensenmann] "

local ansage = SW_Ansage.Neu{
    titel    = "Der Sensenmann",
    channel  = "Sensenmann",
    befehl   = "sensenmann",
    tabelle  = "sw_sensenmann",
    schalter = { bots = { standard = "an", werte = { "an", "aus" }, text = "Bot-Tode" } },
}

local function Melden(dead, text)
    ansage.Melden(dead, text, PREFIX .. "|cffffffff" .. dead:GetName() .. " |cff60a9e4" .. text)
end

local function OnDeathByPlayer(event, killer, killed)
    if killer:GetGUIDLow() == killed:GetGUIDLow() then return end
    Melden(killed, "wurde von " .. killer:GetName() .. " besiegt und hat das Zeitliche gesegnet...")
end

local function OnDeathByCreature(event, killer, killed)
    Melden(killed, "war nicht stark genug und hat das Zeitliche gesegnet...")
end

RegisterPlayerEvent(6, OnDeathByPlayer)
RegisterPlayerEvent(8, OnDeathByCreature)
