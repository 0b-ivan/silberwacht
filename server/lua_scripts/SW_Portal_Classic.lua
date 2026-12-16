--[[
SW_Portal_Classic – das erloschene Dunkle Portal (20.11.2026)

Im Classic-Zeitalter sperrt der Server den Teleport in die Scherbenwelt über die Erweiterungsstufe des Kontos. Der
Client zeigte dazu nur seinen technischen Satz „Um dieses Gebiet betreten zu können, muss die Erweiterung ‚The Burning
Crusade‘ installiert sein.“ Dieses Skript fängt den Auslöser 4354 („Dark Portal To Outland“) im Classic-Zeitalter ab,
zeigt stattdessen eine Meldung aus der Spielwelt und lässt den Teleport-Versuch ganz weg.

Zeitalter wie SW_Zeitalter.lua: MaxPlayerLevel bis 60 = Classic. Ab TBC tut das Skript nichts.
GMs im GM-Modus (.gm an) gehen wie bisher durch (der Server entscheidet dann über ihre Kontostufe).
Das Portal selbst ist im Classic-Client dunkel: tools/portal_ruhend (Data/patch-p.mpq).
Neu laden ohne Neustart: „reload ale“.
]]

local TRIGGER_PORTAL = 4354
local TRIGGER_EVENT_ON_TRIGGER = 24
local SPERRE_MS = 6000   -- im Bogen feuert der Auslöser bei jedem Hineintreten: Meldung höchstens alle 6 s

local MELDUNG = "Das Dunkle Portal ist erloschen. Kein Weg führt hinüber nach Draenor – noch nicht."
local CHAT = "|cff9a7bd1Kalter Stein, wo einst das Tor brannte: Das Dunkle Portal ist erloschen. " ..
             "Die Wachen von Nethergarde schwören, dass sie in manchen Nächten ein fernes Grollen hören.|r"

local function zeitalter()
  local m = tonumber(GetConfigValue("MaxPlayerLevel")) or 80
  if m <= 60 then return 0 elseif m <= 70 then return 1 end
  return 2
end
if zeitalter() ~= 0 then
  print("[SW Portal] Zeitalter nicht Classic – Portal offen, Skript ruht")
  return
end

local zuletzt = {}   -- [guidLow] = Zeit der letzten Meldung

RegisterServerEvent(TRIGGER_EVENT_ON_TRIGGER, function(_, player, triggerId)
  if triggerId ~= TRIGGER_PORTAL or not player then return false end
  if player:IsGM() then return false end
  local low, jetzt = player:GetGUIDLow(), GetGameTime() * 1000
  if not zuletzt[low] or jetzt - zuletzt[low] >= SPERRE_MS then
    zuletzt[low] = jetzt
    player:SendAreaTriggerMessage(MELDUNG)
    player:SendBroadcastMessage(CHAT)
  end
  return true   -- kein Teleport-Versuch, also auch kein Client-Satz „muss die Erweiterung … installiert sein“
end)

print("[SW Portal] Classic: Auslöser " .. TRIGGER_PORTAL .. " zeigt das erloschene Portal")
