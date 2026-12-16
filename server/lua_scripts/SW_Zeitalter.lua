--[[
SW_Zeitalter – dem Client das aktuelle Zeitalter melden (19.11.2026)

Das Silberwacht-Addon (ab Stand 9) richtet die Weltkarte danach aus:
  ZEIT 0  Classic  – nur Kalimdor und Östliche Königreiche, Azeroth-Übersicht ohne Nordend, kein Kosmos-Blick
  ZEIT 1  TBC      – dazu die Scherbenwelt, Azeroth-Übersicht weiter ohne Nordend
  ZEIT 2  WotLK    – alles wie bei Blizzard
Maßgeblich ist MaxPlayerLevel (wie AHBot.lua und SW_Erweiterungssperre.lua): bis 60 = 0, bis 70 = 1, sonst 2.
Nicht die Erweiterungsstufe des Kontos – Admin-Konten haben dort immer 2.

Gesendet wird die Addon-Nachricht „SWN“ „ZEIT <0|1|2>“ an jeden echten Spieler (keine Bots, keine Geister):
beim Einloggen (sofort und nach 5 s, falls die Oberfläche noch lädt) und beim Laden des Skripts (reload ale).
Der Wechsel des Zeitalters startet den Weltserver ohnehin neu – danach kommt die Nachricht beim Einloggen.
]]

local PREFIX = "SWN"
local CHAT_MSG_WHISPER = 7

local function zeitalter()
  local m = tonumber(GetConfigValue("MaxPlayerLevel")) or 80
  if m <= 60 then return 0 elseif m <= 70 then return 1 end
  return 2
end
local ZEIT = zeitalter()
local TEXT = "ZEIT " .. ZEIT

local function echt(p)
  if not p then return false end
  if SW_IsBot and SW_IsBot(p) then return false end
  if SW_IsGeist and SW_IsGeist(p) then return false end
  return true
end

local function senden(p)
  if echt(p) then p:SendAddonMessage(PREFIX, TEXT, CHAT_MSG_WHISPER, p) end
end

RegisterPlayerEvent(3, function(_, p)   -- PLAYER_EVENT_ON_LOGIN
  if not echt(p) then return end
  senden(p)
  -- zweite Meldung, falls die erste während des Ladebildschirms verloren ging
  p:RegisterEvent(function(_, _, _, pl) senden(pl) end, 5000, 1)
end)

-- reload ale: alle, die schon im Spiel sind
local n = 0
for _, p in ipairs(GetPlayersInWorld(2) or {}) do
  if echt(p) then senden(p); n = n + 1 end
end

print("[SW Zeitalter] geladen – MaxPlayerLevel " .. tostring(GetConfigValue("MaxPlayerLevel")) .. " -> " .. TEXT .. " (" .. n .. " Spieler benachrichtigt)")
