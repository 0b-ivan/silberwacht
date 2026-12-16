--[[
SW_Kapitel – das aktuelle Kapitel der Geschichte im Spiel (21.11.2026)

Quelle: lua_scripts/Wissensdatenbank/Kapitel.lua (dieselbe Datei liest die Website für Band und Ankündigungen).
Das aktuelle Kapitel ist die letzte freigeschaltete Phase des Fortschritts-Systems (ProgressionSystem.Bracket_<phase> = 1,
gesetzt vom Startskript sw aus SW_PHASE) – ein Kapitelwechsel startet den Weltserver ohnehin neu.

  Nachricht des Tages   beim Start auf „Willkommen auf Silberwacht“ + Kapitel gesetzt (deDE und enUS, .server set motd)
  Kapitel-Zeile         bei jedem Login eine Zeile mit dem Kapitel (der Client zeigt die Nachricht des Tages nicht an)
  Neues Kapitel         beim ersten Login je Konto nach einem Wechsel: kurzer Block im Chat (einmal; neue Charaktere: Addon)
                        gemerkt in acore_characters.sw_kapitel_gesehen (konto, phase)
  .kapitel              Geschichte, Akt und was freigeschaltet wurde – jederzeit
  .kapitel alle         alle Kapitel des Zeitalters, das aktuelle markiert
]]

local GOLD, BLAU, GRAU = "|cffe2b04a", "|cff7fc4ff", "|cffa89c84"
local ENDE = "|r"
local ZEILE = 230          -- Bytes je Chatzeile (Client schneidet bei ~255 ab)
local TABELLE = "sw_kapitel_gesehen"

local quelle = debug.getinfo(1, "S").source
local verzeichnis = quelle:match("^@(.*[/\\])") or "lua_scripts/"
local DATEI = verzeichnis .. "Wissensdatenbank/Kapitel.lua"

-- ------------------------------------------------------------------ Daten
local DATEN = { akte = {}, kapitel = {} }
do
  local chunk, fehler = loadfile(DATEI)
  if chunk then
    local ok, err = pcall(chunk)
    if ok and type(SW_KAPITEL_DATEN) == "table" then DATEN = SW_KAPITEL_DATEN
    else print("[SW Kapitel] Kapitel.lua fehlerhaft: " .. tostring(err)) end
  else
    print("[SW Kapitel] Kapitel.lua nicht lesbar: " .. tostring(fehler))
  end
end

local ROEM = { "I", "II", "III", "IV", "V", "VI", "VII", "VIII", "IX", "X" }
local function aktText(k)
  local a = k and tonumber(k.akt)
  if not a then return nil end
  local akt = DATEN.akte[a]
  local kurz = (akt and akt.label) or ("Akt " .. (ROEM[a] or tostring(a)))   -- Akt 0 = „Prolog“
  return kurz .. ((akt and akt.name) and (" – " .. akt.name) or "")
end

-- Aktuelles Kapitel: letzte Phase aus der Liste, die im Fortschritts-System freigeschaltet ist
local AKTUELL, AKTUELL_NR = nil, nil
for i, k in ipairs(DATEN.kapitel or {}) do
  local v = GetConfigValue("ProgressionSystem.Bracket_" .. tostring(k.phase))
  if tonumber(v) == 1 then AKTUELL, AKTUELL_NR = k, i end
end

local function zeitalter(phase)
  local c = tonumber(tostring(phase):match("^(%d+)")) or 60
  local zweite = tonumber(tostring(phase):match("^%d+_(%d+)$"))
  if c ~= 60 and c ~= 70 and c ~= 80 and zweite then c = zweite end
  if c <= 60 then return "Classic" elseif c <= 70 then return "The Burning Crusade" end
  return "Wrath of the Lich King"
end

-- ------------------------------------------------------------------ Ausgabe
local function echt(p)
  if not p then return false end
  if SW_IsBot and SW_IsBot(p) then return false end
  if SW_IsGeist and SW_IsGeist(p) then return false end
  return true
end

-- Text in Chatzeilen an Satzgrenzen (sonst Wortgrenzen) zerlegen
local function zeilen(text, max)
  local out, cur = {}, ""
  text = tostring(text or ""):gsub("%s+", " "):gsub("^ ", ""):gsub(" $", "")
  for wort in text:gmatch("%S+") do
    if #cur > 0 and #cur + 1 + #wort > max then out[#out + 1] = cur; cur = wort
    else cur = (#cur > 0) and (cur .. " " .. wort) or wort end
    if cur:match("[%.!?]$") and #cur > max * 0.6 then out[#out + 1] = cur; cur = "" end
  end
  if #cur > 0 then out[#out + 1] = cur end
  return out
end

-- Ausgabe an einen Spieler (Login) oder an den, der .kapitel eingibt (ChatHandler, auch Konsole)
local function anSpieler(p) return function(t) p:SendBroadcastMessage(t) end end
local function anHandler(h, p)
  if h then return function(t) h:SendSysMessage(t) end end
  return anSpieler(p)
end

local function erzaehlen(sagen, k, kurz)
  local akt = aktText(k)
  sagen(GOLD .. "[Kapitel der Geschichte]" .. ENDE .. (akt and (" " .. akt) or "") .. " · " .. zeitalter(k.phase))
  sagen(GOLD .. k.titel .. ENDE .. " – " .. tostring(k.satz or ""))
  if not kurz and k.lore and k.lore ~= "" then
    for _, z in ipairs(zeilen(k.lore, ZEILE)) do sagen(GRAU .. z .. ENDE) end
  end
  if k.neu and #k.neu > 0 then
    sagen(GOLD .. "Freigeschaltet:" .. ENDE)
    for _, n in ipairs(k.neu) do sagen("  • " .. n) end
  end
end

-- ------------------------------------------------------------------ Nachricht des Tages
local function motdSetzen()
  if not AKTUELL then return end
  local akt = aktText(AKTUELL)
  local text = "Willkommen auf Silberwacht – Kapitel der Geschichte: " .. AKTUELL.titel .. (akt and (" (" .. akt .. ")") or "")
    .. ". Mehr mit .kapitel"
  RunCommand("server set motd deDE " .. text)
  RunCommand("server set motd enUS " .. text)
  print("[SW Kapitel] Nachricht des Tages: " .. text)
end
CreateLuaEvent(motdSetzen, 8000, 1)

-- ------------------------------------------------------------------ Neues Kapitel beim ersten Login
CharDBExecute("CREATE TABLE IF NOT EXISTS " .. TABELLE .. [[ (
  konto INT UNSIGNED NOT NULL,
  phase VARCHAR(16) NOT NULL,
  zeit INT UNSIGNED NOT NULL,
  PRIMARY KEY (konto, phase)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='SW_Kapitel.lua: Hinweis „Neues Kapitel“ je Konto einmal']])

local function hinweis(_, _, _, p)
  if not p or not AKTUELL then return end
  local sagen = anSpieler(p)
  sagen(GOLD .. "Ein neues Kapitel hat begonnen!" .. ENDE)
  erzaehlen(sagen, AKTUELL, true)
  sagen("Die ganze Geschichte: " .. BLAU .. ".kapitel" .. ENDE)
end

-- Kurze Kapitel-Zeile bei jedem Login (die Nachricht des Tages zeigt der Silberwacht-Client nicht zuverlässig an)
local function zeile(_, _, _, p)
  if not p or not AKTUELL then return end
  local akt = aktText(AKTUELL)
  p:SendBroadcastMessage(GOLD .. "Kapitel der Geschichte:" .. ENDE .. " " .. AKTUELL.titel .. (akt and (GRAU .. " (" .. akt .. ")" .. ENDE) or "")
    .. " · mehr mit " .. BLAU .. ".kapitel" .. ENDE)
end

local gesehen = {}   -- [konto] = true: Hinweis „Neues Kapitel“ in dieser Laufzeit schon geprüft (spart Abfragen)

RegisterPlayerEvent(3, function(_, p)   -- PLAYER_EVENT_ON_LOGIN
  if not AKTUELL or not echt(p) then return end
  local konto = p:GetAccountId()
  -- Neuer Charakter (erster Login, Intro läuft): das Silberwacht-Addon zeigt das Kapitel im Intro und danach im Chat
  local erster = (p:GetTotalPlayedTime() or 0) < 10
  local neu = false
  if not gesehen[konto] then
    gesehen[konto] = true
    if not CharDBQuery("SELECT 1 FROM " .. TABELLE .. " WHERE konto = " .. konto .. " AND phase = '" .. AKTUELL.phase .. "'") then
      CharDBExecute("INSERT IGNORE INTO " .. TABELLE .. " (konto, phase, zeit) VALUES (" .. konto .. ", '" .. AKTUELL.phase .. "', " .. os.time() .. ")")
      neu = true
    end
  end
  -- nach den übrigen Login-Zeilen: neu = ausführlicher Hinweis (einmal je Konto und Kapitel), sonst eine Zeile
  if erster then return end
  if neu then p:RegisterEvent(hinweis, 4000, 1) else p:RegisterEvent(zeile, 1500, 1) end
end)

-- ------------------------------------------------------------------ Kapitel im Volks-Intro
-- Erster Login eines neuen Charakters: die Kamerafahrt läuft, das Silberwacht-Addon (Stand 14) blendet das Kapitel ein.
-- Zwei Addon-Nachrichten „SWN“ (je ≤ 255 Byte, ~ als Trenner – | ist im Client ein Steuerzeichen), mehrmals gesendet,
-- weil das Addon erst kurz nach dem Betreten der Welt geladen ist.
local function nummerImAkt(k)
  local n = 0
  for _, x in ipairs(DATEN.kapitel) do
    if x.akt == k.akt and zeitalter(x.phase) == zeitalter(k.phase) then
      n = n + 1
      if x == k then return n end
    end
  end
  return nil
end

local function introSenden(_, _, _, p)
  if not p or not AKTUELL then return end
  local function rein(t) return (tostring(t or ""):gsub("[|~\n]", " ")) end
  local akt = aktText(AKTUELL) or zeitalter(AKTUELL.phase)
  local nr = (AKTUELL.akt ~= nil) and nummerImAkt(AKTUELL) or nil
  -- Bildnamen wie tools/kapitel_bilder/liste.lua: akt_<zeitalter>_<akt> bzw. zeit_<zeitalter>, kap_<phase>
  local za = ({ ["Classic"] = 0, ["The Burning Crusade"] = 1, ["Wrath of the Lich King"] = 2 })[zeitalter(AKTUELL.phase)] or 0
  local bild = (AKTUELL.akt ~= nil) and ("akt_" .. za .. "_" .. AKTUELL.akt) or ("zeit_" .. za)
  p:SendAddonMessage("SWN", "KAPITEL1 " .. rein(akt) .. "~" .. tostring(nr or "") .. "~" .. rein(AKTUELL.titel)
    .. "~" .. AKTUELL.phase .. "~" .. bild, 7, p)
  p:SendAddonMessage("SWN", "KAPITEL2 " .. rein(AKTUELL.satz):sub(1, 230), 7, p)
end

RegisterPlayerEvent(30, function(_, p)   -- PLAYER_EVENT_ON_FIRST_LOGIN
  if not AKTUELL or not echt(p) then return end
  for _, ms in ipairs({ 1500, 5000, 12000 }) do p:RegisterEvent(introSenden, ms, 1) end
end)

-- ------------------------------------------------------------------ .kapitel
RegisterPlayerEvent(42, function(_, player, command, handler)   -- PLAYER_EVENT_ON_COMMAND
  local args = {}
  for w in tostring(command):lower():gmatch("%S+") do args[#args + 1] = w end
  if args[1] ~= "kapitel" then return end
  if not handler and not player then
    print(AKTUELL and ("[SW Kapitel] " .. AKTUELL.phase .. " " .. AKTUELL.titel) or "[SW Kapitel] kein Kapitel")
    return false
  end
  local sagen = anHandler(handler, player)
  if not AKTUELL then
    sagen("Gerade läuft kein Kapitel der Geschichte.")
    return false
  end
  if args[2] == "alle" or args[2] == "liste" then
    local za = zeitalter(AKTUELL.phase)
    sagen(GOLD .. "[Kapitel der Geschichte] " .. za .. ENDE)
    local letzterAkt
    for i, k in ipairs(DATEN.kapitel) do
      if zeitalter(k.phase) == za then
        local akt = aktText(k)
        if akt and akt ~= letzterAkt then sagen(GOLD .. akt .. ENDE); letzterAkt = akt end
        -- nur Zeichen, die die Spielschrift kennt (✓ ► ○ erscheinen als Kästchen)
        if i < AKTUELL_NR then sagen(GRAU .. "  · " .. k.titel .. ENDE)   -- kein „abgeschlossen“: las sich wie „Instanz zu“
        elseif i == AKTUELL_NR then sagen(GOLD .. "  » " .. k.titel .. ENDE .. " (jetzt)")
        else sagen("|cff6e6658  · " .. k.titel .. " (kommt noch)" .. ENDE) end
      end
    end
    return false
  end
  erzaehlen(sagen, AKTUELL, false)
  local nxt
  for j = (AKTUELL_NR or 0) + 1, #DATEN.kapitel do
    if DATEN.kapitel[j].titel ~= AKTUELL.titel then nxt = DATEN.kapitel[j]; break end
  end
  if nxt then sagen(GRAU .. "Als Nächstes: " .. nxt.titel .. " · Übersicht: .kapitel alle" .. ENDE) end
  return false
end)

print("[SW Kapitel] geladen – " .. (AKTUELL and (AKTUELL.phase .. " „" .. AKTUELL.titel .. "“") or "kein Kapitel freigeschaltet"))
