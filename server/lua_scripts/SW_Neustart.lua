--[[
SW_Neustart – Client-Neustart beim Erweiterungswechsel ankündigen (18.11.2026)

docker/sw-erweiterung.sh ruft im Countdown (Phase 2) per SOAP:
    .neustart <sekunden> <zielphase>     z. B. „.neustart 120 61_64“
    .neustart aus                        (abgesagt / Wechsel fehlgeschlagen)
Dieses Skript schickt dann alle 15 Sekunden – und sofort beim Einloggen – jedem echten Spieler die Addon-Nachricht
„SWN“ „NEUSTART <restsekunden> <zielphase>“. Das Silberwacht-Addon (Stand 8) zeigt daraus ein Fenster mit Restzeit.
Den eigentlichen Neustart macht der Client selbst: der Beschleuniger (dinput8.dll) merkt das neue Zeitalter an
updates/phase.txt, schließt den Client sauber, und der Launcher startet ihn neu.
Bots bekommen nichts. Nur Konsole/SOAP oder GM ab Rang 3.
]]

local PREFIX = "SWN"
local CHAT_MSG_WHISPER = 7
local TAKT = 15000

local stand = nil   -- { bis = Unix-Zeit, ziel = "61_64" }

local function echt(p)
  if not p then return false end
  if SW_IsBot and SW_IsBot(p) then return false end
  if SW_IsGeist and SW_IsGeist(p) then return false end
  return true
end

local function nachricht()
  if not stand then return "AUS" end
  return "NEUSTART " .. math.max(0, stand.bis - os.time()) .. " " .. stand.ziel
end

local function senden(p, text)
  if echt(p) then p:SendAddonMessage(PREFIX, text or nachricht(), CHAT_MSG_WHISPER, p) end
end

local function anAlle(text)
  local n = 0
  for _, p in ipairs(GetPlayersInWorld(2) or {}) do
    if echt(p) then senden(p, text); n = n + 1 end
  end
  return n
end

local function Takt()
  if not stand then return end
  -- zwei Minuten nach dem angekündigten Zeitpunkt ist der Server ohnehin weg (oder der Wechsel lief nicht) – aufhören
  if os.time() > stand.bis + 120 then stand = nil; return end
  anAlle()
end
CreateLuaEvent(Takt, TAKT, 0)

-- wer sich während des Countdowns einloggt, sieht das Fenster sofort
RegisterPlayerEvent(3, function(_, p)   -- PLAYER_EVENT_ON_LOGIN
  if stand then senden(p) end
end)

RegisterPlayerEvent(42, function(_, player, command, handler)   -- PLAYER_EVENT_ON_COMMAND (player = nil von Konsole/SOAP)
  local args = {}
  for w in (command or ""):gmatch("%S+") do args[#args + 1] = w end
  if (args[1] or ""):lower() ~= "neustart" then return end
  local function antwort(t)
    if handler then handler:SendSysMessage(t) elseif player then player:SendBroadcastMessage(t) else print(t) end
  end
  if player and player:GetGMRank() < 3 then antwort("Nur für GMs ab Rang 3."); return false end
  local a2 = (args[2] or ""):lower()
  if a2 == "aus" then
    stand = nil
    antwort("[SW Neustart] abgesagt – " .. anAlle("AUS") .. " Spieler benachrichtigt")
  elseif tonumber(a2) and args[3] and args[3]:match("^%d+[_%d]*$") then
    stand = { bis = os.time() + tonumber(a2), ziel = args[3] }
    antwort("[SW Neustart] in " .. a2 .. " s nach " .. args[3] .. " – " .. anAlle() .. " Spieler benachrichtigt")
  else
    antwort("Benutzung: .neustart <sekunden> <zielphase>  |  .neustart aus")
  end
  return false
end)

print("[SW Neustart] geladen – Befehl .neustart <sekunden> <zielphase> | .neustart aus")
