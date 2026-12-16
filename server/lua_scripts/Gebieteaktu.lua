local MapNames = {
    [0] = "Östliche Königreiche",
    [1] = "Kalimdor",
    [30] = "Alterac-Tal",
    [33] = "Schattenfang",
    [34] = "Burg Sturmwind",
    [36] = "Todesminen",
    [43] = "Höhlen des Wehklagens",
    [44] = "Kloster des Scharlachroten Kreuzzuges",
    [47] = "Klingenhügel",
    [48] = "Schwarzfathom-Tiefen",
    [70] = "Uldaman",
    [90] = "Gnomeregan",
    [129] = "Kral der Klingenhauer",
    [169] = "Smaragdgrüne Traumwelt",
    [189] = "Scharlachrote Hallen",
    [209] = "Zul'Farrak",
    [229] = "Schwarzfelsspitze",
    [230] = "Schwarzfelstiefen",
    [249] = "Onyxias Hort",
    [269] = "Der Dunkle Pfad",
    [289] = "Scholomance",
    [309] = "Zul'Gurub",
    [329] = "Stratholme",
    [349] = "Maraudon",
    [369] = "Tausend Nadeln",
    [389] = "Ragefireabgrund",
    [409] = "Geschmolzener Kern",
    [429] = "Düsterbruch",
    [469] = "Pechschwingenhort",
    [489] = "Kriegshymnenschlucht",
    [509] = "Ruinen von Ahn'Qiraj",
    [529] = "Arathibecken",
    [530] = "Scherbenwelt",
    [531] = "Tempel von Ahn'Qiraj",
    [532] = "Karazhan",
    [533] = "Naxxramas",
    [534] = "Der Hyjal",
    [540] = "Höllenfeuerzitadelle: Zerschmetterte Hallen",
    [542] = "Höllenfeuerzitadelle: Blutkessel",
    [543] = "Höllenfeuerzitadelle: Bollwerk",
    [544] = "Magtheridons Kammer",
    [548] = "Schlangenschrein",
    [550] = "Der Tempelsturm",
    [552] = "Arkatraz",
    [553] = "Botanika",
    [554] = "Mechanar",
    [555] = "Schattenlabyrinth",
    [556] = "Sethekkhallen",
    [557] = "Managruft",
    [558] = "Terrasse der Auchenai",
    [559] = "Nethersturm: Arena",
    [560] = "Die Flucht aus Durnholde",
    [564] = "Schwarzfels",
    [565] = "Gruuls Unterschlupf",
    [568] = "Zul'Aman",
    [571] = "Nordend",
    [573] = "Prüfung des Kreuzfahrers",
    [574] = "Feste Utgarde",
    [575] = "Utgardepinnacle",
    [576] = "Der Nexus",
    [578] = "Okulus",
    [580] = "Sonnenbrunnenplateau",
    [595] = "Der Culling von Stratholme",
    [598] = "Sonnenfels",
    [599] = "Hallen der Blitze",
    [600] = "Drak'Tharon",
    [601] = "Azjol-Nerub",
    [602] = "Hallen der Reflexion",
    [603] = "Eiskronenzitadelle",
    [604] = "Gundrak",
    [608] = "Violette Festung",
    [619] = "Ahn'kahet",
    [624] = "Kammer der Aspekte",
    [628] = "Insel der Eroberung",
    [631] = "Eiskronenzitadelle (10)",
    [632] = "Die Schmiede der Seelen",
    [649] = "Prüfung des Champions",
    [650] = "Prüfung des Kreuzfahrers (10)",
    [658] = "Grube von Saron",
    [668] = "Hallen der Reflexion",
    [724] = "Rubinrote Heiligung",
    -- Füge weitere Maps hinzu, falls nötig
}

-- SW 2026-11-08: schaltbar wie der Sensenmann (Baustein extensions/SW_Ansage.ext).
--   Mitlesen:   /join Gebiete            Abschalten für sich:  /leave Gebiete
--   .gebiete                             zeigt den Stand (alle Spieler)
--   .gebiete channel|welt|aus            Modus umschalten (GM ab Rang 2 / Konsole)
--   .gebiete bots an|aus                 Gebietswechsel von Bots mitmelden (Standard: aus)
-- Stand in acore_characters.sw_gebiete. Gebietsnamen (deutsch, alle 2307) aus
-- extensions/SW_Gebietsnamen.ext, erzeugt aus i18n/deDE/wow_area_ids_deDE.json.
-- Behoben: Fraktion stand an falscher Stelle ("betritt Allianz"), Zone wurde als Karten-ID nachgeschlagen.

local ansage = SW_Ansage.Neu{
    titel    = "Gebietswechsel",
    channel  = "Gebiete",
    befehl   = "gebiete",
    tabelle  = "sw_gebiete",
    schalter = { bots = { standard = "aus", werte = { "an", "aus" }, text = "Bot-Gebietswechsel" } },
}

local Klassen = {
    [1] = "Krieger", [2] = "Paladin", [3] = "Jäger", [4] = "Schurke", [5] = "Priester",
    [6] = "Todesritter", [7] = "Schamane", [8] = "Magier", [9] = "Hexenmeister", [11] = "Druide",
}

local ZONE_KONTINENT = {
    [3430] = "Östliche Königreiche", [3433] = "Östliche Königreiche", [3487] = "Östliche Königreiche", [4080] = "Östliche Königreiche",
    [3524] = "Kalimdor", [3525] = "Kalimdor", [3557] = "Kalimdor", [3455] = "Kalimdor",  -- 3455 Das Nordmeer
}

local letzteZone = {}   -- [guidLow] = zoneId, damit Login/Teleport im selben Gebiet nicht erneut meldet

local function OnPlayerUpdateZone(event, player, newZone, newArea)
    local low = player:GetGUIDLow()
    if letzteZone[low] == newZone then return end
    letzteZone[low] = newZone
    if not ansage.Aktiv(player) then return end

    local gebiet = SW_GEBIETSNAMEN and SW_GEBIETSNAMEN[newZone]
    if not gebiet then return end
    -- SW 2026-11-20: Blutelfen-/Draenei-Startgebiete liegen auf Karte 530, gehören aber nicht zur Scherbenwelt
    local karte = ZONE_KONTINENT[newZone] or MapNames[player:GetMapId()]
    local ort, ortFarbig = gebiet, "|cffffcc00" .. gebiet .. "|r"
    if karte and karte ~= gebiet then
        ort = gebiet .. " (" .. karte .. ")"
        ortFarbig = ortFarbig .. " (|cffffcc00" .. karte .. "|r)"
    end

    local klasse = Klassen[player:GetClass()] or "Unbekannt"
    local fraktion = player:GetTeam() == 0 and "Allianz" or "Horde"
    local fraktionFarbe = player:GetTeam() == 0 and "|cff00aaff" or "|cffff0000"

    ansage.Melden(player,
        "(Stufe " .. player:GetLevel() .. " " .. klasse .. ", " .. fraktion .. ") betritt " .. ort .. ".",
        "|cff00ff00" .. player:GetName() .. "|r (|cffffff00Stufe " .. player:GetLevel() .. "|r, |cff00ccff" ..
            klasse .. "|r, " .. fraktionFarbe .. fraktion .. "|r) betritt " .. ortFarbig .. ".")
end

local function OnLogout(event, player)
    letzteZone[player:GetGUIDLow()] = nil
end

RegisterPlayerEvent(27, OnPlayerUpdateZone) -- 27 = PLAYER_EVENT_ON_UPDATE_ZONE (event, player, newZone, newArea)
RegisterPlayerEvent(4, OnLogout)
