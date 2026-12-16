--[[
SW_Ereignisse_Zeitalter – Weltereignisse erst ab ihrem Zeitalter (20.11.2026)

Im TBC-Vorlauf liefen WotLK-Ereignisse („Dalaran: Minigob“, „AT Event Trigger (Tirion Speech)“) – gefunden beim
Spieltest mit echtem Client. AzerothCore kennt kein Zeitalter je Ereignis; dieses Skript stoppt Ereignisse aus
einem späteren Zeitalter, sobald sie starten, beim Laden und zur Sicherheit alle 5 Minuten.

Zeitalter wie SW_Zeitalter.lua / AHBot.lua: MaxPlayerLevel bis 60 = 0 (Classic), bis 70 = 1 (TBC), sonst 2 (WotLK).
Der Zeitalterwechsel startet den Weltserver neu, danach gilt die neue Grenze von selbst.

Bewusst NICHT in der Liste:
  - Arenasaisons (Silberwacht hat gewertete Arena schon in Classic),
  - Fortschritts-/Weltzustandsereignisse (Sonnenbrunnen 101–115, Sonnenbrunnenplateau 116–119, AQ-Kriegsanstrengung,
    Geißeleinfall): Sie zu stoppen würde ihren Stand verlieren; ihre Gebiete sind vor dem Zeitalter ohnehin unerreichbar.
Neu laden ohne Neustart: „reload ale“.
]]

local AB = {
  -- TBC (ab Zeitalter 1)
  [3] = 1, [77] = 1,                    -- Dunkelmond-Jahrmarkt in den Wäldern von Terokkar (+ Aufbau)
  [21] = 1,                             -- Ruf zu den Waffen: Auge des Sturms
  [24] = 1, [70] = 1, [91] = 1,         -- Braufest (+ Aufbau Eisenschmiede/Orgrimmar), seit 2.2
  [34] = 1, [35] = 1, [36] = 1, [37] = 1, [38] = 1, [39] = 1,
  [40] = 1, [41] = 1, [42] = 1, [43] = 1, [44] = 1, [45] = 1,   -- Bier des Monats (Braufest-Club)
  [32] = 1, [47] = 1, [81] = 1, [82] = 1, -- BlizzCon 2007 / L70ETC-Konzerte
  [46] = 1,                             -- Spirit of Competition (2.4.3)
  -- WotLK (ab Zeitalter 2)
  [26] = 2,                             -- Pilgerfreuden
  [33] = 2,                             -- Dalaran: Minigob
  [48] = 2, [49] = 2,                   -- Tausendwintersee
  [50] = 2,                             -- Piratentag
  [51] = 2,                             -- Tag der Toten
  [53] = 2, [54] = 2,                   -- Ruf zu den Waffen: Strand der Uralten / Insel der Eroberung
  [61] = 2,                             -- Zalazanes Fall
  [63] = 2, [64] = 2,                   -- Angelwettbewerb der Kalu'ak
  [65] = 2, [66] = 2,                   -- Venturebucht
  [67] = 2, [68] = 2, [69] = 2,         -- Argentumturnier (Auslöser)
  [92] = 2,                             -- What the Cold Wind Brings...
  [98] = 2,                             -- Angriff der Gargoyles am Stahltor (Grizzlyhügel)
}

local function zeitalter()
  local m = tonumber(GetConfigValue("MaxPlayerLevel")) or 80
  if m <= 60 then return 0 elseif m <= 70 then return 1 end
  return 2
end
local ZEIT = zeitalter()

local function gesperrt(id) return AB[id] ~= nil and ZEIT < AB[id] end

local function stoppen(id, grund)
  if IsGameEventActive(id) then
    StopGameEvent(id, true)
    print(string.format("[SW Ereignisse] %d gestoppt (%s, ab Zeitalter %d, jetzt %d)", id, grund, AB[id], ZEIT))
  end
end

local function durchsehen(grund)
  for id in pairs(AB) do
    if gesperrt(id) then stoppen(id, grund) end
  end
end

RegisterServerEvent(34, function(_, id)   -- GAME_EVENT_START
  if gesperrt(id) then
    -- nicht mitten im Start des Ereignisses stoppen, sondern gleich danach
    CreateLuaEvent(function() stoppen(id, "gestartet") end, 1000, 1)
  end
end)

CreateLuaEvent(function() durchsehen("Kontrolle") end, 5 * 60 * 1000, 0)
durchsehen("geladen")

local n = 0
for id in pairs(AB) do if gesperrt(id) then n = n + 1 end end
print("[SW Ereignisse] geladen – Zeitalter " .. ZEIT .. ", " .. n .. " Ereignisse gesperrt")
