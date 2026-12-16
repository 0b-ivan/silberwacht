--[[ Die Waage der Chronik (Arbeitsbrett SW-304)

Deckard Cain (Kreatur 9520001, Sturmwind und Orgrimmar) lässt die Helden über den nächsten Kapitelwechsel entscheiden.
  - Wer einen Charakter auf Höchststufe hat und den Endgegner des Kapitels besiegt hat (Erfolg aus sw_chronik_kapitel),
    bekommt einmal je Konto und Kapitel einen Brief mit dem Siegel (Allianz 952001 → Quest 95201, Horde 952004 → 95206) – sobald die
    Waage für das Kapitel offen ist (acore_characters.sw_chronik_waage: an = 1, ab erreicht, nicht geschlossen).
  - 95202/95203 Zeugnis: Gespräch mit dem Zeugen des Kapitels (Allianz/Horde) schließt die Quest ab.
  - 95204 „Das Tor aufstoßen“ / 95205 „Die Gegenwart bewahren“ (schließen sich aus): je Konto und Kapitel eine Stimme.
    Vorrücken schließt die Waage (wodurch = spieler) – die Website (erweiterung.php) plant dann den Wechsel. Verweilen
    hält sie offen; der nächste Held darf wieder entscheiden.
  - Bonus +10 % Erfahrung und Ruf für alle Charaktere des Kontos: Verweilen 7 Tage sofort, Vorrücken 3 Tage im neuen Kapitel.
Daten: sql/world/2026-12-02-chronik.sql, sql/characters/2026-12-02-chronik.sql; Texte je Kapitel setzt sw phase_sql.
]]

local CAIN = 9520001
local Q_BRIEF, Q_ZEUGE_A, Q_ZEUGE_H, Q_VOR, Q_BLEIB = 95201, 95202, 95203, 95204, 95205
local Q_BRIEF_H = 95206                        -- Brief der Horde (SW-540); 95201 ist seitdem der Brief der Allianz
local ITEM_BRIEF = { [0] = 952001, [1] = 952004 }   -- je Fraktion: der Brief nennt nur die eigene Hauptstadt (SW-540)
local ORT = { [0] = "in der Königlichen Bibliothek von Sturmwind", [1] = "in der Feste Grommash in Orgrimmar" }
local AURA_EP = 46668                         -- +10 % Erfahrung (unbegrenzt; das Skript nimmt sie nach Ablauf weg)
local AURA_RUF = { [0] = 39911, [1] = 39913 } -- +10 % Ruf (Allianz / Horde)
local GOLD, ENDE = "|cffd4a72c", "|r"

local function zahl(v) return tonumber(v) or 0 end
local function sql(s) return (tostring(s):gsub("\\", "\\\\"):gsub("'", "''")) end
local function echt(p) return p and not (SW_IsBot and SW_IsBot(p)) end

-- ---------------------------------------------------------------- Daten
local CAP = zahl(GetConfigValue("MaxPlayerLevel"))
local KAPITEL = {}            -- phase → {ziel, erfolge = {…}, siege = {…}, a_zeuge, h_zeuge, a_text, h_text, brief, ziel_titel}
local ZEUGEN = {}             -- Kreatur → true
local SIEGE = {}              -- Endgegner (Kreatur) ohne verlässlichen Erfolg → true (SW-577)
local GESIEGT = {}            -- "guid:kreatur" → true, seit dem Start festgehalten (die Datenbank schreibt verzögert)
do
  local q = WorldDBQuery("SELECT phase, ziel, ziel_titel, erfolge, erfolge_text, brief, a_zeuge, a_zeuge_text, h_zeuge, h_zeuge_text FROM sw_chronik_kapitel")
  if q then
    repeat
      local k = { ziel = q:GetString(1), ziel_titel = q:GetString(2), erfolge = {}, siege = {}, erfolge_text = q:GetString(4), brief = q:GetString(5),
        a_zeuge = q:GetUInt32(6), a_text = q:GetString(7), h_zeuge = q:GetUInt32(8), h_text = q:GetString(9) }
      -- erfolge: Erfolgs-IDs, dazu „k<Kreatur>“ = Sieg über diese Kreatur, den dieses Skript selbst festhält (SW-577:
      -- Onyxia auf Stufe 60 vergibt keinen ihrer Erfolge zuverlässig)
      for art, e in q:GetString(3):gmatch("(k?)(%d+)") do
        if art == "k" then k.siege[#k.siege + 1] = tonumber(e); SIEGE[tonumber(e)] = true
        else k.erfolge[#k.erfolge + 1] = tonumber(e) end
      end
      KAPITEL[q:GetString(0)] = k
      ZEUGEN[k.a_zeuge] = true; ZEUGEN[k.h_zeuge] = true
    until not q:NextRow()
  end
end

-- Waage des laufenden Kapitels (die Website legt die Zeile an); kurz zwischengespeichert
local waage, waageZeit = nil, 0
local function Waage()
  if os.time() - waageZeit < 60 then return waage end
  waageZeit = os.time()
  waage = nil
  local q = CharDBQuery("SELECT phase, ziel, an, ab, geschlossen FROM sw_chronik_waage ORDER BY geoeffnet DESC LIMIT 1")
  if q then
    waage = { phase = q:GetString(0), ziel = q:GetString(1), an = q:GetUInt32(2) == 1, ab = q:GetUInt32(3), geschlossen = q:GetUInt32(4) }
    -- nur das laufende Kapitel zählt (Fortschritts-System: Abschnitt freigeschaltet)
    if tonumber(GetConfigValue("ProgressionSystem.Bracket_" .. waage.phase)) ~= 1 then waage = nil end
  end
  return waage
end
local function offen(w) return w and w.an and w.geschlossen == 0 and os.time() >= w.ab and KAPITEL[w.phase] ~= nil end

local function gestimmt(konto, phase)
  return CharDBQuery("SELECT wahl FROM sw_chronik_stimme WHERE phase = '" .. sql(phase) .. "' AND konto = " .. konto) ~= nil
end

-- Erfüllt dieser Charakter die Voraussetzungen? (Höchststufe + Endgegner des Kapitels)
local function erfuellt(p, k)
  if p:GetLevel() < CAP then return false end
  if #k.erfolge == 0 and #k.siege == 0 then return true end
  for _, e in ipairs(k.erfolge) do if p:HasAchieved(e) then return true end end
  for _, e in ipairs(k.siege) do if GESIEGT[p:GetGUIDLow() .. ":" .. e] then return true end end
  if #k.siege > 0 and CharDBQuery("SELECT 1 FROM sw_chronik_sieg WHERE guid = " .. p:GetGUIDLow() .. " AND kreatur IN ("
      .. table.concat(k.siege, ",") .. ") LIMIT 1") then return true end
  return false
end

-- ---------------------------------------------------------------- Brief
local function briefPruefen(p)
  if not echt(p) then return end
  local w = Waage()
  if not offen(w) then return end
  local k = KAPITEL[w.phase]
  if not erfuellt(p, k) then return end
  local konto = p:GetAccountId()
  if gestimmt(konto, w.phase) then return end
  if CharDBQuery("SELECT 1 FROM sw_chronik_brief WHERE phase = '" .. sql(w.phase) .. "' AND konto = " .. konto) then return end
  CharDBExecute("INSERT IGNORE INTO sw_chronik_brief (phase, konto, charakter, zeit) VALUES ('" .. sql(w.phase) .. "', " .. konto .. ", '"
    .. sql(p:GetName()) .. "', " .. os.time() .. ")")
  local team = p:GetTeam() == 1 and 1 or 0
  local text = (k.brief or ""):gsub("%%s", p:GetName()):gsub("%%o", ORT[team]):gsub("\\n", "\n")
  if SendCreatureMail then   -- patches/pb/mod-ale/0002: Absender „Deckard Cain“ statt „Unbekannt“ (SW-335)
    SendCreatureMail("Ein versiegelter Brief", text, p:GetGUIDLow(), CAIN, 41, 0, 0, 0, ITEM_BRIEF[team], 1)
  else
    SendMail("Ein versiegelter Brief", text, p:GetGUIDLow(), 0, 41, 0, 0, 0, ITEM_BRIEF[team], 1)
  end
  p:SendBroadcastMessage(GOLD .. "[Die Waage der Chronik]" .. ENDE .. " Deckard Cain hat Euch einen Brief geschrieben – schaut in Euren Briefkasten.")
end

-- ---------------------------------------------------------------- Bonus (+10 % Erfahrung und Ruf)
local function bonusPruefen(p)
  if not echt(p) then return end
  local w = Waage()
  local phase = w and w.phase
  local konto = p:GetAccountId()
  local aktiv = false
  if phase then
    local q = CharDBQuery("SELECT tage, bis FROM sw_chronik_bonus WHERE konto = " .. konto .. " AND phase = '" .. sql(phase) .. "'")
    if q then
      local bis = q:GetUInt32(1)
      if bis == 0 then   -- Vorrücken: der Bonus beginnt mit dem ersten Besuch im neuen Kapitel
        bis = os.time() + q:GetUInt32(0) * 86400
        CharDBExecute("UPDATE sw_chronik_bonus SET bis = " .. bis .. " WHERE konto = " .. konto .. " AND phase = '" .. sql(phase) .. "'")
        p:SendBroadcastMessage(GOLD .. "[Die Waage der Chronik]" .. ENDE .. " Als Wegbereiter lernt Ihr in den nächsten " .. q:GetUInt32(0) .. " Tagen schneller und gewinnt leichter Ansehen.")
      end
      aktiv = os.time() < bis
    end
  end
  local ruf = AURA_RUF[p:GetTeam()]
  if aktiv then
    if not p:HasAura(AURA_EP) then p:AddAura(AURA_EP, p) end
    if ruf and not p:HasAura(ruf) then p:AddAura(ruf, p) end
  elseif p:HasAura(AURA_EP) then   -- abgelaufen (die Auren kommen nur von hier)
    p:RemoveAura(AURA_EP)
    if ruf then p:RemoveAura(ruf) end
  end
end

-- ---------------------------------------------------------------- Ereignisse
RegisterPlayerEvent(3, function(_, p) briefPruefen(p); bonusPruefen(p) end)                     -- PLAYER_EVENT_ON_LOGIN
RegisterPlayerEvent(13, function(_, p) briefPruefen(p) end)                                     -- PLAYER_EVENT_ON_LEVEL_CHANGE
RegisterPlayerEvent(45, function(_, p) briefPruefen(p) end)                                     -- PLAYER_EVENT_ON_ACHIEVEMENT_COMPLETE

-- Sieg über einen Endgegner ohne verlässlichen Erfolg (SW-577): alle Spieler in der Instanz gelten als dabei gewesen.
-- Das Ereignis kommt beim Spieler mit dem Todesstoß an (auch über sein Begleittier); die Karte liefert die übrigen.
RegisterPlayerEvent(7, function(_, killer, killed)                                              -- PLAYER_EVENT_ON_KILL_CREATURE
  local e = killed and killed:GetEntry()
  if not e or not SIEGE[e] then return end
  local m = killer:GetMap()
  for _, p in ipairs((m and m:GetPlayers()) or { killer }) do
    if echt(p) then
      GESIEGT[p:GetGUIDLow() .. ":" .. e] = true
      CharDBExecute("INSERT IGNORE INTO sw_chronik_sieg (guid, kreatur, zeit) VALUES (" .. p:GetGUIDLow() .. ", " .. e .. ", " .. os.time() .. ")")
      briefPruefen(p)   -- wer jetzt alles erfüllt, bekommt sofort den Brief
    end
  end
end)

-- alle 10 Minuten: Briefe (Waage gerade geöffnet) und Bonus (abgelaufen?)
CreateLuaEvent(function()
  for _, p in ipairs(GetPlayersInWorld() or {}) do
    if echt(p) then briefPruefen(p); bonusPruefen(p) end
  end
end, 600000, 0)

-- Annahme: je Konto und Kapitel nur eine Entscheidung, die Waage nur solange sie offen ist
RegisterPlayerEvent(63, function(_, p, quest)                                                  -- PLAYER_EVENT_ON_QUEST_ACCEPT
  local id = quest and quest:GetId()
  if not id or ((id < Q_BRIEF or id > Q_BLEIB) and id ~= Q_BRIEF_H) then return end
  local w = Waage()
  local grund
  if not offen(w) then grund = "Die Waage der Chronik ist für dieses Kapitel geschlossen."
  elseif gestimmt(p:GetAccountId(), w.phase) then grund = "Euer Konto hat in diesem Kapitel schon vor Deckard Cain entschieden."
  elseif (id == Q_VOR or id == Q_BLEIB) and not erfuellt(p, KAPITEL[w.phase]) then grund = "Nur wer das Kapitel bis zum Ende gegangen ist, darf entscheiden." end
  if grund then
    p:RemoveQuest(id)
    p:SendBroadcastMessage(GOLD .. "[Die Waage der Chronik]" .. ENDE .. " " .. grund)
  end
end)

-- Zeugen: Gespräch schließt das Zeugnis ab (nur solange die Quest offen ist; sonst ihr normales Gespräch)
local function zeugeHallo(_, p, c)
  local w = Waage()
  local k = w and KAPITEL[w.phase]
  if not k then return false end
  local q = (p:GetTeam() == 0) and Q_ZEUGE_A or Q_ZEUGE_H
  local zeuge = (p:GetTeam() == 0) and k.a_zeuge or k.h_zeuge
  if c:GetEntry() ~= zeuge or p:GetQuestStatus(q) ~= 3 then return false end   -- 3 = QUEST_STATUS_INCOMPLETE
  p:GossipClearMenu()
  p:GossipMenuAddItem(0, "Deckard Cain schickt mich. Was wartet im nächsten Kapitel?", 0, 1)
  p:GossipSendMenu(95206, c)   -- eigener Text der Zeugen (95200 ist Cains Gruß)
  return true
end
local function zeugeWahl(_, p, c, _, intid)
  if intid ~= 1 then return false end
  local w = Waage()
  local k = w and KAPITEL[w.phase]
  if k then
    local q = (p:GetTeam() == 0) and Q_ZEUGE_A or Q_ZEUGE_H
    c:SendUnitSay((p:GetTeam() == 0) and k.a_text or k.h_text, 0)
    p:AreaExploredOrEventHappens(q)
  end
  p:GossipComplete()
  return true
end
for e in pairs(ZEUGEN) do
  RegisterCreatureGossipEvent(e, 1, zeugeHallo)
  RegisterCreatureGossipEvent(e, 2, zeugeWahl)
end

-- Deckard Cain: Gesprächsmenü mit Themen (Texte npc_text 95200–95205, je Kapitel von sw phase_sql gesetzt), darunter die
-- Quests – solange die Waage offen ist. Beim Ansprechen grüßt er (höchstens alle 2 Minuten je Spieler) und macht eine Geste.
local THEMEN = {
  { "Wer seid Ihr, Deckard Cain?", 95202 },
  { "Erzählt mir von diesem Kapitel.", 95203 },
  { "Was liegt hinter der Waage?", 95204 },
  { "Wie wird über das nächste Kapitel entschieden?", 95205 },
}
local gegruesst = {}
local function cainMenue(p, c)
  p:GossipClearMenu()
  for i, t in ipairs(THEMEN) do p:GossipMenuAddItem(0, t[1], 0, i) end
  local auf = offen(Waage())
  if auf then p:GossipAddQuests(c) end
  p:GossipSendMenu(auf and 95200 or 95201, c)
end
RegisterCreatureGossipEvent(CAIN, 1, function(_, p, c)
  local g = p:GetGUIDLow()
  if os.time() - (gegruesst[g] or 0) > 120 then
    gegruesst[g] = os.time()
    c:SendUnitSay("Bleib eine Weile und hör zu …", 0)
    c:PerformEmote(1)   -- sprechen
  end
  cainMenue(p, c)
  return true
end)
RegisterCreatureGossipEvent(CAIN, 2, function(_, p, c, _, intid)
  local t = THEMEN[intid]
  if not t then cainMenue(p, c); return true end
  p:GossipClearMenu()
  p:GossipMenuAddItem(0, "Ich habe noch eine Frage …", 0, 99)
  p:GossipSendMenu(t[2], c)
  return true
end)

-- Die Entscheidung
RegisterCreatureEvent(CAIN, 34, function(_, p, c, quest)                                        -- CREATURE_EVENT_ON_QUEST_REWARD
  local id = quest and quest:GetId()
  if id ~= Q_VOR and id ~= Q_BLEIB then return end
  local w = Waage()
  if not w then return end
  local konto, name, jetzt = p:GetAccountId(), p:GetName(), os.time()
  local wahl = (id == Q_VOR) and "vor" or "bleib"
  if gestimmt(konto, w.phase) then return end
  CharDBExecute(string.format("INSERT IGNORE INTO sw_chronik_stimme (phase, konto, charakter, guid, wahl, bot, stufe, zeit) VALUES ('%s', %d, '%s', %d, '%s', 0, %d, %d)",
    sql(w.phase), konto, sql(name), p:GetGUIDLow(), wahl, p:GetLevel(), jetzt))
  local k = KAPITEL[w.phase] or {}
  if wahl == "vor" then
    CharDBExecute(string.format("UPDATE sw_chronik_waage SET geschlossen = %d, wodurch = 'spieler', held = '%s', held_konto = %d WHERE phase = '%s' AND geschlossen = 0",
      jetzt, sql(name), konto, sql(w.phase)))
    CharDBExecute(string.format("REPLACE INTO sw_chronik_bonus (konto, phase, art, tage, bis) VALUES (%d, '%s', 'vor', 3, 0)", konto, sql(w.ziel)))
    waageZeit = 0
    SendWorldMessage(GOLD .. "[Die Waage der Chronik]" .. ENDE .. " " .. name .. " hat vor Deckard Cain das Tor aufgestoßen: Das nächste Kapitel – "
      .. (k.ziel_titel or w.ziel) .. " – wird bald beginnen!")
  else
    CharDBExecute(string.format("REPLACE INTO sw_chronik_bonus (konto, phase, art, tage, bis) VALUES (%d, '%s', 'bleib', 7, %d)", konto, sql(w.phase), jetzt + 7 * 86400))
    SendWorldMessage(GOLD .. "[Die Waage der Chronik]" .. ENDE .. " " .. name .. " hat vor Deckard Cain entschieden: Die Welt soll noch verweilen. Die Waage bleibt offen für die nächsten Helden.")
    bonusPruefen(p)
  end
end)

print("[SW Chronik] Waage der Chronik: " .. (function() local n = 0; for _ in pairs(KAPITEL) do n = n + 1 end; return n end)() .. " Kapitel, Höchststufe " .. CAP)
