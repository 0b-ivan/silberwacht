--
-- Silberwacht: Fehler melden / Idee einreichen aus dem Spiel (Knöpfe im Hilfe-Fenster, Addon Wissensdatenbank/Melden.lua).
-- Anders als GM-Tickets ohne 500-Zeichen-Grenze und mit Art und Bereich. Die Website übernimmt jede Meldung als Aufgabe ins
-- Arbeitsbrett (/aufgaben/, docker/cms/features/aufgaben.php), samt Lage beim Melden (SW_LageJson aus TicketMeta.lua).
--
-- Protokoll (Addon-Nachrichten mit Präfix „SWM“, der Client flüstert sich selbst):
--   Client → Server  „N <nr> <art> <bereich> <teile>“   Beginn; art fehler|idee|frage, bereich Schlüssel oder „-“
--                    „K <nr> <i> <stück>“               Teil i von teile; zusammen: Titel „~t“ Text, mit ~n = Zeilenumbruch, ~~ = ~
--                    „S <nr> <zeit>“                     (vor „N“, SW-54) Screenshot gemacht, zeit = time() des Clients
--   Server → Client  „OK <nr> <meldung>“  |  „F <nr> <grund>“
-- Screenshot (SW-54): Das Addon kann keine Dateien hochladen. Der Beschleuniger im Client (client/accel/accel.c) fragt bei
-- jedem neuen Screenshot die Website (clientberichte.php, Art „meldeschuss“), ob er zu einer Meldung gehört (Konto + Spalte
-- schuss ≈ Dateizeit), und lädt nur dann hoch. Die Website hängt das Bild an die Aufgabe im Arbeitsbrett.
-- Ablage: acore_characters.sw_meldung (aufgabe = Nummer im Arbeitsbrett, sobald die Website sie übernommen hat).
--
local PREFIX = "SWM"
local TABLE = "sw_meldung"
local MAX_TITEL = 160
local MAX_TEXT = 4000
local MAX_TEILE = 60
local PRO_TAG = 15          -- je Konto
local ABSTAND = 20          -- Sekunden zwischen zwei Meldungen
local ARTEN = { fehler = true, idee = true, frage = true }
local BEREICHE = { bots = true, welt = true, quests = true, gegenstaende = true, klassen = true, wirtschaft = true, zeitalter = true,
    client = true, radio = true, website = true, server = true, sonstiges = true }

CharDBExecute([[CREATE TABLE IF NOT EXISTS ]] .. TABLE .. [[ (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  token VARCHAR(48) NOT NULL,
  guid INT UNSIGNED NOT NULL,
  konto INT UNSIGNED NOT NULL,
  name VARCHAR(24) NOT NULL,
  ts INT UNSIGNED NOT NULL,
  art VARCHAR(16) NOT NULL,
  bereich VARCHAR(24) NOT NULL DEFAULT '',
  titel VARCHAR(255) NOT NULL,
  text TEXT NOT NULL,
  meta MEDIUMTEXT NULL,
  map INT NOT NULL DEFAULT 0, x FLOAT NOT NULL DEFAULT 0, y FLOAT NOT NULL DEFAULT 0, z FLOAT NOT NULL DEFAULT 0,
  aufgabe INT UNSIGNED NOT NULL DEFAULT 0,
  schuss INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY token (token),
  KEY konto (konto, ts),
  KEY aufgabe (aufgabe)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])

-- SW-54: Spalte schuss nachrüsten (MySQL 8 kennt kein ADD COLUMN IF NOT EXISTS)
do
    local t = CharDBQuery("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .. TABLE .. "'")
    local c = CharDBQuery("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .. TABLE .. "' AND COLUMN_NAME = 'schuss'")
    if t and t:GetUInt32(0) > 0 and c and c:GetUInt32(0) == 0 then
        CharDBExecute("ALTER TABLE " .. TABLE .. " ADD COLUMN schuss INT UNSIGNED NOT NULL DEFAULT 0 AFTER aufgabe")
    end
end

local offen = {}     -- [guid] = { nr, art, bereich, teile, stuecke, t }
local zuletzt = {}   -- [konto] = os.time() der letzten Meldung
local schuesse = {}  -- [guid] = { nr, zeit } – Screenshot zur nächsten Meldung (SW-54)

local function q(s)
    return "'" .. tostring(s or ""):gsub("\\", "\\\\"):gsub("'", "''") .. "'"
end

-- Text säubern: keine Steuerzeichen außer Zeilenumbruch, keine WoW-Escapes, höchstens n Zeichen (UTF-8)
local function sauber(s, n, mehrzeilig)
    s = tostring(s or ""):gsub("\r", ""):gsub("|", "/"):gsub("[%z\1-\9\11-\31]", "")
    if not mehrzeilig then s = s:gsub("\n", " ") end
    s = s:gsub("[ ]+\n", "\n"):gsub("\n\n\n+", "\n\n"):gsub("^%s+", ""):gsub("%s+$", "")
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

local function antwort(p, text)
    p:SendAddonMessage(PREFIX, text, 7, p)
end

local function speichern(p, m)
    -- Maskierung lesen: ~n Zeilenumbruch, ~~ Tilde, ~t trennt Titel und Text
    local roh = table.concat(m.stuecke)
    local felder, aktuell, i = {}, {}, 1
    while i <= #roh do
        local c = roh:sub(i, i)
        if c == "~" then
            local d = roh:sub(i + 1, i + 1)
            if d == "t" then felder[#felder + 1] = table.concat(aktuell); aktuell = {}
            elseif d == "n" then aktuell[#aktuell + 1] = "\n"
            else aktuell[#aktuell + 1] = d end
            i = i + 2
        else
            aktuell[#aktuell + 1] = c
            i = i + 1
        end
    end
    felder[#felder + 1] = table.concat(aktuell)
    if #felder ~= 2 then return nil, "Die Meldung kam unvollständig an." end
    local titel = sauber(felder[1], MAX_TITEL, false)
    local text = sauber(felder[2], MAX_TEXT, true)
    if titel == "" then return nil, "Der Titel fehlt." end

    local konto = p:GetAccountId()
    local jetzt = os.time()
    if zuletzt[konto] and jetzt - zuletzt[konto] < ABSTAND then return nil, "Bitte einen Moment warten, bevor du die nächste Meldung schickst." end
    local heute = CharDBQuery("SELECT COUNT(*) FROM " .. TABLE .. " WHERE konto = " .. konto .. " AND ts >= " .. (jetzt - 86400))
    if heute and heute:GetUInt32(0) >= PRO_TAG then return nil, "Für heute sind genug Meldungen von deinem Konto da – danke! Morgen geht es wieder." end

    local token = p:GetGUIDLow() .. "-" .. jetzt .. "-" .. m.nr .. "-" .. math.random(100000, 999999)
    local meta = SW_LageJson and SW_LageJson(p) or nil
    local s = schuesse[p:GetGUIDLow()]
    schuesse[p:GetGUIDLow()] = nil
    local schuss = (s and s.nr == m.nr) and s.zeit or 0
    CharDBQuery("INSERT INTO " .. TABLE .. " (token, guid, konto, name, ts, art, bereich, titel, text, meta, map, x, y, z, schuss) VALUES ("
        .. q(token) .. "," .. p:GetGUIDLow() .. "," .. konto .. "," .. q(p:GetName()) .. "," .. jetzt .. "," .. q(m.art) .. ","
        .. q(m.bereich) .. "," .. q(titel) .. "," .. q(text) .. "," .. (meta and q(meta) or "NULL") .. ","
        .. p:GetMapId() .. "," .. string.format("%.2f,%.2f,%.2f", p:GetX(), p:GetY(), p:GetZ()) .. "," .. schuss .. ")")
    local r = CharDBQuery("SELECT id FROM " .. TABLE .. " WHERE token = " .. q(token))
    if not r then return nil, "Die Meldung ließ sich nicht speichern. Bitte später noch einmal versuchen." end
    zuletzt[konto] = jetzt
    return r:GetUInt32(0), nil, schuss > 0
end

local function OnAddonMessage(event, sender, typ, prefix, nachricht)
    if prefix ~= PREFIX then return end
    if not sender or not nachricht then return false end
    local ok, fehler = pcall(function()
        local guid = sender:GetGUIDLow()
        local snr, szeit = nachricht:match("^S (%d+) (%d+)$")
        if snr then
            schuesse[guid] = { nr = snr, zeit = math.min(tonumber(szeit) or 0, 4294967295) }
            return
        end
        local nr, art, bereich, teile = nachricht:match("^N (%d+) (%a+) ([%a%-]+) (%d+)$")
        if nr then
            teile = tonumber(teile)
            if not ARTEN[art] or teile < 1 or teile > MAX_TEILE then
                antwort(sender, "F " .. nr .. " Die Meldung ist zu lang oder ungültig.")
                return
            end
            offen[guid] = { nr = nr, art = art, bereich = BEREICHE[bereich] and bereich or "", teile = teile, stuecke = {}, n = 0, t = os.time() }
            return
        end
        local knr, i, stueck = nachricht:match("^K (%d+) (%d+) (.*)$")
        local m = offen[guid]
        if not knr or not m or m.nr ~= knr then return end
        i = tonumber(i)
        if i < 1 or i > m.teile or m.stuecke[i] then return end
        m.stuecke[i] = stueck
        m.n = m.n + 1
        if m.n < m.teile then return end
        offen[guid] = nil
        local id, grund, mitSchuss = speichern(sender, m)
        if id then
            antwort(sender, "OK " .. m.nr .. " " .. id)
            sender:SendBroadcastMessage("|cff4cff00Danke!|r Deine Meldung M-" .. id .. " ist bei der Spielleitung angekommen. "
                .. (mitSchuss and "Der Screenshot wird gleich automatisch angehängt. " or "") .. "Stand: Website → Meine Meldungen.")
        else
            antwort(sender, "F " .. m.nr .. " " .. grund)
        end
    end)
    if not ok then print("[Meldung] Fehler: " .. tostring(fehler)) end
    return false -- nicht als normales Flüstern zustellen
end

RegisterServerEvent(30, OnAddonMessage) -- ADDON_EVENT_ON_MESSAGE
RegisterPlayerEvent(4, function(_, p) offen[p:GetGUIDLow()] = nil; schuesse[p:GetGUIDLow()] = nil end) -- PLAYER_EVENT_ON_LOGOUT
