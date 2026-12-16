-- Fragt Cain (Epic SW-599, Brücke SW-602): Fragen aus dem Addon-Fenster „Fragt Cain“ an die Website, Antworten zurück ins Spiel.
--
-- Warum nicht direkt per HttpRequest? ALE hat dafür EINEN Arbeitsthread mit 5 s Lesezeit (mod-ale HttpManager.cpp), Cain braucht
-- 3–14 s. Darum wie bei den Meldungen über eine Tabelle:
--   1. Die Frage landet in acore_characters.sw_cain_frage (Zustand „neu“).
--   2. Ein kurzer Anstoß an die Website (POST /wp-json/sw-cain/v1/anstoss, antwortet sofort) – die Website arbeitet die Frage danach
--      ab (docker/cms/features/fragt_cain.php, sw_cain_arbeite); kommt der Anstoß nicht an, holt ein WP-Cron-Lauf sie nach.
--   3. Die Website schreibt das fertige Paket (Spalte paket) und setzt „fertig“.
--   4. Ein Takt (1 s, nur solange etwas offen ist) holt fertige Pakete ab, schickt sie in Teilen ans Addon und setzt „geliefert“.
-- Schalter SW-592: „fragt-cain“ (aus/beta/an). Bei „aus“ – oder ohne Schalter-Kern (SwSchalterGilt fehlt) – tut das Skript nichts.
--
-- Protokoll (Addon-Nachrichten mit Präfix „SWFC“, der Client flüstert sich selbst):
--   Client → Server  „H <nr>“                       Hallo: ist Cain für mich da?
--                    „N <nr> <h|g> <teile>“         neue Frage, h = Hinweis, g = genauer; danach die Teile:
--                    „K <nr> <i> <stück>“           Teil i (Text roh, UTF-8, je höchstens 200 Byte)
--                    „B <frage> <1|-1>“             Daumen hoch/runter zur Antwort mit dieser Nummer
--   Server → Client  „H <nr> an|aus <ki_rest>“      Antwort auf Hallo (ki_rest = KI-Antworten heute noch frei)
--                    „W <nr> <frage>“               Frage angenommen, Cain blättert …
--                    „F <nr> <grund>“               abgelehnt (Abstand, offen, zu lang) – Grund in Cains Stimme
--                    „A <frage> <i> <n> <stück>“    Antwortpaket in Teilen; zusammengesetzt Sätze getrennt durch „^“, Felder durch „~“
--                                                   (Maskierung \\ \n \t=~ \c=^ \p=| wie in QuestHilfe.lua):
--                                                   T~text   B~verweis~titel~art   D~abschnitt~zeile   M~genauer_moeglich~fand_nichts~weg
--                    „X <frage>“                    Cain antwortet nicht (Frist überschritten)
-- Neu laden: Weltneustart oder „.reload ale“.

local PREFIX = "SWFC"
local SCHALTER = "fragt-cain"
local TABELLE = "sw_cain_frage"
local ANSTOSS = "http://web/wp-json/sw-cain/v1/anstoss"
local MAX_ZEICHEN = 300        -- je Frage
local MAX_TEILE = 8
local ABSTAND = 10             -- Sekunden zwischen zwei Fragen je Charakter
local KI_PRO_TAG = 30          -- KI-Antworten je Konto und Tag (feste Antworten und Zwischenspeicher zählen nicht)
local FRIST = 75               -- Sekunden, dann gibt das Spiel auf (die Website hat selbst 40 s)
local STUECK = 200             -- Byte je Antwort-Teil
local CHAT_WHISPER = 7

if not SwSchalterGilt then
    print("[Fragt Cain] Schalter-Kern fehlt (SwSchalterGilt, SW-592) – Skript inaktiv")
    return
end

local offen = {}      -- [frageId] = { guid, nr, seit }
local eingang = {}    -- [guid] = { nr, modus, teile, stuecke = {}, n }
local zuletzt = {}    -- [guid] = os.time() der letzten Frage
local tabelleDa = false
local taktAn = false

local function q(s)
    return "'" .. tostring(s or ""):gsub("\\", "\\\\"):gsub("'", "''") .. "'"
end

local function senden(p, text)
    p:SendAddonMessage(PREFIX, text, CHAT_WHISPER, p)
end

local function gilt(p)
    return SwSchalterGilt(SCHALTER, p)
end

local function tabelle()
    if tabelleDa then return end
    -- SW-752: synchron (CharDBQuery statt CharDBExecute) – die Abfragen gleich danach (kiHeute u. a.) laufen synchron; war die
    -- Tabelle noch nicht angelegt, brach die Welt mit Fehler 1146 ab. Angelegt wird sie inzwischen auch per sql/characters.
    CharDBQuery([[CREATE TABLE IF NOT EXISTS ]] .. TABELLE .. [[ (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  konto INT UNSIGNED NOT NULL,
  guid INT UNSIGNED NOT NULL,
  name VARCHAR(24) NOT NULL,
  fraktion TINYINT UNSIGNED NOT NULL,
  stufe TINYINT UNSIGNED NOT NULL,
  zone INT UNSIGNED NOT NULL DEFAULT 0,
  frage VARCHAR(1200) NOT NULL,
  genauer TINYINT NOT NULL DEFAULT 0,
  ohne_ki TINYINT NOT NULL DEFAULT 0,
  zustand ENUM('neu','arbeit','fertig','geliefert','fehler') NOT NULL DEFAULT 'neu',
  arbeiter CHAR(16) NOT NULL DEFAULT '',
  versuche TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ts INT UNSIGNED NOT NULL,
  ts_antwort INT UNSIGNED NOT NULL DEFAULT 0,
  phase VARCHAR(16) NOT NULL DEFAULT '',
  schluessel CHAR(40) NOT NULL DEFAULT '',
  weg VARCHAR(24) NOT NULL DEFAULT '',
  antwort MEDIUMTEXT NULL,
  paket MEDIUMTEXT NULL,
  kosten DECIMAL(10,6) NOT NULL DEFAULT 0,
  ms INT UNSIGNED NOT NULL DEFAULT 0,
  bewertung TINYINT NOT NULL DEFAULT 0,
  KEY zustand (zustand, ts),
  KEY konto (konto, ts),
  KEY schluessel (schluessel, zustand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci]])
    tabelleDa = true
end

-- Text säubern: keine Steuerzeichen, keine WoW-Escapes, höchstens n Zeichen (UTF-8)
local function sauber(s, n)
    s = tostring(s or ""):gsub("|", "/"):gsub("[%z\1-\31]", " "):gsub("%s+", " "):gsub("^%s+", ""):gsub("%s+$", "")
    local zeichen, ende = 0, #s
    for i = 1, #s do
        local b = s:byte(i)
        if b < 0x80 or b >= 0xC0 then
            zeichen = zeichen + 1
            if zeichen > n then ende = i - 1; break end
        end
    end
    return s:sub(1, ende)
end

-- Nicht mitten in einem UTF-8-Zeichen trennen.
local function stuecke(text)
    local aus, i = {}, 1
    while i <= #text do
        local e = math.min(i + STUECK - 1, #text)
        while e < #text and e > i do
            local b = text:byte(e + 1)
            if b < 0x80 or b >= 0xC0 then break end
            e = e - 1
        end
        aus[#aus + 1] = text:sub(i, e)
        i = e + 1
    end
    return aus
end

local function kiHeute(konto)
    local seit = os.time() - 86400
    local r = CharDBQuery("SELECT COUNT(*) FROM " .. TABELLE .. " WHERE konto = " .. konto .. " AND ts >= " .. seit .. " AND weg = 'werkzeuge'")
    return r and r:GetUInt32(0) or 0
end

local function anstossen()
    HttpRequest("POST", ANSTOSS, "{}", "application/json", {}, function(status)
        if status ~= 202 and status ~= 200 then print("[Fragt Cain] Anstoß an die Website ohne Erfolg (HTTP " .. tostring(status) .. ") – WP-Cron holt nach") end
    end)
end

local takt

local function liefern(frageId, guid, paket)
    local o = offen[frageId]
    offen[frageId] = nil
    local p = GetPlayerByGUID(guid)
    if not p or not o then return end
    local teile = stuecke(paket or "")
    for i, s in ipairs(teile) do
        senden(p, "A " .. frageId .. " " .. i .. " " .. #teile .. " " .. s)
    end
end

takt = function(eventId)
    local ids, jetzt = {}, os.time()
    for id, o in pairs(offen) do
        if jetzt - o.seit > FRIST then
            offen[id] = nil
            local p = GetPlayerByGUID(o.guid)
            if p then senden(p, "X " .. id) end
        else
            ids[#ids + 1] = id
        end
    end
    if #ids == 0 then
        RemoveEventById(eventId)
        taktAn = false
        return
    end
    CharDBQueryAsync("SELECT id, guid, paket FROM " .. TABELLE .. " WHERE id IN (" .. table.concat(ids, ",") .. ") AND zustand IN ('fertig','fehler')",
        function(r)
            if not r then return end
            local fertig = {}
            repeat
                local id = r:GetUInt32(0)
                fertig[#fertig + 1] = id
                liefern(id, r:GetUInt32(1), r:GetString(2))
            until not r:NextRow()
            CharDBExecute("UPDATE " .. TABELLE .. " SET zustand = 'geliefert' WHERE id IN (" .. table.concat(fertig, ",") .. ")")
        end)
end

local function taktStarten()
    if taktAn then return end
    taktAn = true
    CreateLuaEvent(takt, 1000, 0)
end

local function frageSpeichern(p, m)
    local guid, konto, jetzt = p:GetGUIDLow(), p:GetAccountId(), os.time()
    local text = sauber(table.concat(m.stuecke), MAX_ZEICHEN)
    if text == "" then return nil, "Ihr habt mir noch keine Frage gestellt, mein Freund." end
    if zuletzt[guid] and jetzt - zuletzt[guid] < ABSTAND then return nil, "Gemach, gemach – ich bin noch über meinen Büchern." end
    for _, o in pairs(offen) do
        if o.guid == guid then return nil, "Eine Frage nach der anderen, mein Freund – ich suche noch die Antwort auf Eure letzte." end
    end
    tabelle()
    local ohneKi = kiHeute(konto) >= KI_PRO_TAG and 1 or 0
    -- genau 16 Zeichen: die Spalte arbeiter ist CHAR(16) (im strikten SQL-Modus scheitert sonst das ganze INSERT, 08.12.)
    local marke = string.format("%08x%08x", guid, math.random(0, 2147483647))
    CharDBQuery("INSERT INTO " .. TABELLE .. " (konto, guid, name, fraktion, stufe, zone, frage, genauer, ohne_ki, ts, arbeiter) VALUES ("
        .. konto .. "," .. guid .. "," .. q(p:GetName()) .. "," .. (p:GetTeam() + 1) .. "," .. p:GetLevel() .. "," .. p:GetZoneId() .. ","
        .. q(text) .. "," .. (m.modus == "g" and 1 or 0) .. "," .. ohneKi .. "," .. jetzt .. "," .. q(marke) .. ")")
    local r = CharDBQuery("SELECT id FROM " .. TABELLE .. " WHERE arbeiter = " .. q(marke) .. " AND guid = " .. guid)
    if not r then return nil, "Verzeiht, meine Feder versagt mir den Dienst. Fragt mich gleich noch einmal." end
    local id = r:GetUInt32(0)
    CharDBQuery("UPDATE " .. TABELLE .. " SET arbeiter = '' WHERE id = " .. id)   -- sofort (nicht asynchron): die Website setzt hier gleich ihre Arbeitsmarke
    zuletzt[guid] = jetzt
    offen[id] = { guid = guid, nr = m.nr, seit = jetzt }
    anstossen()
    taktStarten()
    return id
end

local function OnAddonMessage(event, sender, typ, prefix, nachricht)
    if prefix ~= PREFIX then return end
    if not sender or not nachricht then return false end
    local ok, fehler = pcall(function()
        local guid = sender:GetGUIDLow()
        local hnr = nachricht:match("^H (%d+)$")
        if hnr then
            if gilt(sender) then
                tabelle()
                senden(sender, "H " .. hnr .. " an " .. math.max(0, KI_PRO_TAG - kiHeute(sender:GetAccountId())))
            else
                senden(sender, "H " .. hnr .. " aus 0")
            end
            return
        end
        if not gilt(sender) then return end
        local nr, modus, teile = nachricht:match("^N (%d+) ([hg]) (%d+)$")
        if nr then
            teile = tonumber(teile)
            if teile < 1 or teile > MAX_TEILE then
                senden(sender, "F " .. nr .. " So viele Worte! Fasst Eure Frage ein wenig kürzer, mein Freund.")
                return
            end
            eingang[guid] = { nr = nr, modus = modus, teile = teile, stuecke = {}, n = 0 }
            return
        end
        local knr, i, stueck = nachricht:match("^K (%d+) (%d+) (.*)$")
        if knr then
            local m = eingang[guid]
            i = tonumber(i)
            if not m or m.nr ~= knr or i < 1 or i > m.teile or m.stuecke[i] then return end
            m.stuecke[i] = stueck
            m.n = m.n + 1
            if m.n < m.teile then return end
            eingang[guid] = nil
            local id, grund = frageSpeichern(sender, m)
            senden(sender, id and ("W " .. m.nr .. " " .. id) or ("F " .. m.nr .. " " .. grund))
            return
        end
        local bid, wert = nachricht:match("^B (%d+) (%-?1)$")
        if bid then
            CharDBExecute("UPDATE " .. TABELLE .. " SET bewertung = " .. tonumber(wert) .. " WHERE id = " .. tonumber(bid)
                .. " AND konto = " .. sender:GetAccountId())
        end
    end)
    if not ok then print("[Fragt Cain] Fehler: " .. tostring(fehler)) end
    return false -- nicht als normales Flüstern zustellen
end

RegisterServerEvent(30, OnAddonMessage) -- ADDON_EVENT_ON_MESSAGE
RegisterPlayerEvent(4, function(_, p)   -- PLAYER_EVENT_ON_LOGOUT
    local guid = p:GetGUIDLow()
    eingang[guid] = nil
    for id, o in pairs(offen) do
        if o.guid == guid then offen[id] = nil end
    end
end)
print("[Fragt Cain] Brücke geladen (Schalter " .. SCHALTER .. ": " .. SwSchalterStufe(SCHALTER) .. ")")
