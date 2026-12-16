-- Wissensdatenbank (Server-Teil)
-- Das Client-Addon "Wissensdatenbank" flüstert sich selbst eine Addon-Nachricht
-- ("WDB", "GET <nr>"); wir antworten mit dem Inhalt von Artikel.lua, aufgeteilt in
-- Stücke, weil der Client Addon-Nachrichten nur bis ~255 Bytes sicher verarbeitet.
--
-- Antwortformat je Nachricht: "<nr> <stück> <anzahl> <daten>"
-- Zusammengesetzt: Datensätze getrennt durch "^", Felder durch "~"
--   M~motd   H~hinweis   K~name~unter1~unter2...
--   A~id~kat~unter~oft~neu~titel~stichworte~text
-- Escapes: "\\" -> "\\\\", Zeilenumbruch -> "\\n", "~" -> "\\t", "^" -> "\\c", "|" -> "\\p"
--
-- „Oft gefragt“ und „Kürzlich aktualisiert“ entstehen automatisch: Die Website (docker/cms/features/wissen.php)
-- rechnet sie aus Aufrufen, Suchen und Textänderungen aus und legt sie in acore_characters.sw_wdb_stand ab
-- (Spalten oft, neu, wert). Hier werden sie nur gelesen; „Oft gefragt“ kommt nach Wert sortiert zuerst. Fehlt die
-- Tabelle, gelten wie früher die Felder oft/neu aus Artikel.lua.
-- Zählen (ab Addon 1.3): "V <id>" = Artikel geöffnet, "S <id> <suchtext>" = Suche im Hilfe-Fenster (id = bester
-- Treffer oder 0). Je Charakter zählt ein Artikel einmal am Tag; GMs zählen nicht. Ablage sw_wdb_nutzung / sw_wdb_suche.

local PREFIX = "WDB";
local CHAT_MSG_WHISPER = 7;
local STUECK_BYTES = 200;
local GM_ZAEHLT_NICHT = 1;     -- ab diesem GM-Rang wird nichts gezählt
local SUCHEN_PRO_STUNDE = 40;  -- je Charakter

local quelle = debug.getinfo(1, "S").source;
local verzeichnis = quelle:match("^@(.*[/\\])") or "lua_scripts/Wissensdatenbank/";
local DATEI = verzeichnis .. "Artikel.lua";   -- Fassung aus dem Git
local EIGENE_DATEI = "/sw/wdb-artikel/Artikel.lua";   -- eigene Fassung (daten/wissen-artikel, von der Website bearbeitet): geht vor, wenn vorhanden

local function Escape(text)
    text = tostring(text or "");
    return (text:gsub("[\\\n~^|]", {
        ["\\"] = "\\\\", ["\n"] = "\\n", ["~"] = "\\t", ["^"] = "\\c", ["|"] = "\\p",
    }));
end

local function Datensatz(...)
    local felder = {};
    for i = 1, select("#", ...) do
        felder[i] = Escape((select(i, ...)));
    end
    return table.concat(felder, "~");
end

-- Platzhalter in Texten: {stufe} {erweiterung} {erlaubt} {gesperrt} {welten} – folgen MaxPlayerLevel (60 → Classic,
-- 70 → TBC, sonst WotLK), gleiche Regeln wie sw_wg_platzhalter() in docker/cms/features/_widgets.php.
-- Eine Zeile, deren Platzhalter leer bleibt (z. B. {gesperrt}, wenn alles frei ist), fällt weg. Neu gelesen bei reload ale.
local function Und(l, von, bis)
    local t = {};
    for i = von, bis do table.insert(t, l[i]); end
    if #t <= 1 then return t[1] or ""; end
    return table.concat(t, ", ", 1, #t - 1) .. " und " .. t[#t];
end
local STAND = (function()
    local max = tonumber(GetConfigValue("MaxPlayerLevel")) or 60;
    local n = (max <= 60 and 1) or (max <= 70 and 2) or 3;
    local alle = { "Classic", "The Burning Crusade", "Wrath of the Lich King" };
    local welten = { "Östliche Königreiche", "Kalimdor", "Scherbenwelt", "Nordend" };
    return { stufe = tostring(max), erweiterung = alle[n], erlaubt = Und(alle, 1, n),
        gesperrt = Und(alle, n + 1, 3), welten = Und(welten, 1, n + 1) };
end)();

-- Bot-Systeme (SW-2, wie sw_system_an() der Website): {lebensglut} {seelenfaden} {belagerung} {hueter} verschwinden
-- selbst; ist das System aus, fällt die Zeile weg, und Artikel mit system = "…" werden nicht gesendet.
-- Stand aus sw_bot_einstellung (dort schreiben Einrichtungsassistent und Verwaltung), fehlende Zeile = an.
local SYSTEM_SCHLUESSEL = { lebensglut = "Lebensglut.Enable", seelenfaden = "Seelenfaden.Enable",
    belagerung = "Fernhandel.Enable", hueter = "Seelenfaden.Hueter.Enable" };
local SYSTEME = { lebensglut = true, seelenfaden = true, belagerung = true, hueter = true };
local function SystemeAbfragen()
    CharDBQueryAsync("SELECT schluessel, wert FROM sw_bot_einstellung WHERE schluessel IN ('Lebensglut.Enable',"
        .. " 'Seelenfaden.Enable', 'Fernhandel.Enable', 'Seelenfaden.Hueter.Enable')", function(q)
        local neu = { lebensglut = true, seelenfaden = true, belagerung = true, hueter = true };
        if q then
            repeat
                local k, w = q:GetString(0), q:GetString(1);
                for sys, schl in pairs(SYSTEM_SCHLUESSEL) do
                    if schl == k then neu[sys] = (tonumber(w) or 1) ~= 0; end
                end
            until not q:NextRow();
        end
        if not neu.seelenfaden then neu.hueter = false; end
        SYSTEME = neu;
    end);
end
-- Erst fragen, wenn die Tabelle da ist (eine Abfrage auf eine fehlende Tabelle bricht den Worldserver ab).
local function SystemeLaden()
    CharDBQueryAsync("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
        .. " AND table_name = 'sw_bot_einstellung'", function(q)
        if q and q:GetUInt32(0) == 1 then SystemeAbfragen(); end
    end);
end
CreateLuaEvent(SystemeLaden, 5000, 1);
CreateLuaEvent(SystemeLaden, 60000, 0);

local function SystemAn(sys)
    if sys == nil or sys == "" then return true; end
    return SYSTEME[sys] ~= false;
end

local function Platzhalter(text)
    text = tostring(text or "");
    if not text:find("{", 1, true) then return text; end
    local zeilen = {};
    for z in (text .. "\n"):gmatch("(.-)\n") do
        local leer = false;
        z = z:gsub("{(%a+)}", function(k)
            if SYSTEME[k] ~= nil then
                if not SYSTEME[k] then leer = true; end
                return "";
            end
            local v = STAND[k];
            if v == nil then return nil; end
            if v == "" then leer = true; end
            return v;
        end);
        if not leer then table.insert(zeilen, z); end
    end
    return table.concat(zeilen, "\n");
end

local function Sql(s)
    return "'" .. tostring(s or ""):gsub("\\", "\\\\"):gsub("'", "''") .. "'";
end

-- Bei jeder Anfrage frisch laden, damit Änderungen ohne Neustart gelten.
-- Bei einem Fehler in der Datei bleibt der zuletzt gültige Stand aktiv.
local function Laden()
    local quelle_datei = DATEI;
    local f = io.open(EIGENE_DATEI, "r");
    if f then f:close(); quelle_datei = EIGENE_DATEI; end
    local chunk, fehler = loadfile(quelle_datei);
    if chunk then
        local ok, laufFehler = pcall(chunk);
        if not ok then fehler = laufFehler; end
    end
    if fehler then
        print("[Wissensdatenbank] Fehler in " .. quelle_datei .. ": " .. tostring(fehler));
    end
    return WDB_DATA or { kategorien = {}, artikel = {} };
end

-- ---------------------------------------------------------------- Tabellen
-- Anlegen ist asynchron; abgefragt wird erst, wenn information_schema alle drei zeigt
-- (eine Abfrage auf eine fehlende Tabelle bricht den ganzen Worldserver ab).
local tabellenDa = false;

CharDBExecute([[CREATE TABLE IF NOT EXISTS sw_wdb_stand (
    titel VARCHAR(200) NOT NULL PRIMARY KEY,
    hash CHAR(32) NOT NULL DEFAULT '',
    geaendert INT UNSIGNED NOT NULL DEFAULT 0,
    oft TINYINT UNSIGNED NOT NULL DEFAULT 0,
    neu TINYINT UNSIGNED NOT NULL DEFAULT 0,
    wert FLOAT NOT NULL DEFAULT 0,
    berechnet INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin]]);
CharDBExecute([[CREATE TABLE IF NOT EXISTS sw_wdb_nutzung (
    titel VARCHAR(200) NOT NULL,
    quelle CHAR(1) NOT NULL,
    art CHAR(1) NOT NULL,
    tag DATE NOT NULL,
    anzahl INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (titel, quelle, art, tag),
    KEY tag (tag)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin]]);
CharDBExecute([[CREATE TABLE IF NOT EXISTS sw_wdb_suche (
    begriff VARCHAR(60) NOT NULL,
    quelle CHAR(1) NOT NULL,
    tag DATE NOT NULL,
    anzahl INT UNSIGNED NOT NULL DEFAULT 0,
    treffer SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (begriff, quelle, tag),
    KEY tag (tag)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin]]);

local function TabellenPruefen()
    if tabellenDa then return; end
    CharDBQueryAsync("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
        .. " AND table_name IN ('sw_wdb_stand', 'sw_wdb_nutzung', 'sw_wdb_suche')", function(q)
        if q and q:GetUInt32(0) == 3 then tabellenDa = true; end
    end);
end
CreateLuaEvent(TabellenPruefen, 3000, 1);
CreateLuaEvent(TabellenPruefen, 60000, 0);   -- falls die Datenbank beim Start noch nicht so weit war

-- ---------------------------------------------------------------- Senden
-- stand = { [titel] = { oft, neu, wert } } aus sw_wdb_stand oder nil (dann gelten die Felder aus der Datei)
local function Serialisieren(daten, stand)
    local saetze = {};
    if daten.motd then table.insert(saetze, Datensatz("M", Platzhalter(daten.motd))); end
    if daten.hinweis then table.insert(saetze, Datensatz("H", Platzhalter(daten.hinweis))); end
    for _, k in ipairs(daten.kategorien or {}) do
        table.insert(saetze, Datensatz("K", k.name, table.unpack(k.unter or {})));
    end
    -- Das Addon stellt „Oft gefragt“ vor alle anderen und behält sonst die Reihenfolge der Nachricht bei;
    -- darum kommen die oft gefragten Artikel hier nach Wert sortiert zuerst. Die id bleibt die Position in der Datei.
    local liste = {};
    for i, a in ipairs(daten.artikel or {}) do
      if SystemAn(a.system) then
        local s = stand and stand[a.titel];
        local oft, neu, wert;
        if s then
            oft, neu, wert = s.oft, s.neu, s.wert;
        elseif stand then
            oft, neu, wert = a.oft and true or false, true, 0;   -- noch nicht berechnet = neuer Artikel
        else
            oft, neu, wert = a.oft and true or false, a.neu and true or false, 0;
        end
        table.insert(liste, { i = i, a = a, oft = oft, neu = neu, wert = wert });
      end
    end
    table.sort(liste, function(x, y)
        if x.oft ~= y.oft then return x.oft; end
        if x.oft and x.wert ~= y.wert then return x.wert > y.wert; end
        return x.i < y.i;
    end);
    for _, e in ipairs(liste) do
        local a = e.a;
        table.insert(saetze, Datensatz("A", a.id or e.i, a.kat or 0, a.unter or 0,
            e.oft and 1 or 0, e.neu and 1 or 0, a.titel, a.stichworte, Platzhalter(a.text)));
    end
    return table.concat(saetze, "^");
end

-- Nicht mitten in einem UTF-8-Zeichen trennen.
local function Stuecke(text)
    local liste, pos = {}, 1;
    while pos <= #text do
        local ende = math.min(pos + STUECK_BYTES - 1, #text);
        while ende < #text and ende > pos do
            local b = text:byte(ende + 1);
            if b < 0x80 or b >= 0xC0 then break; end
            ende = ende - 1;
        end
        table.insert(liste, text:sub(pos, ende));
        pos = ende + 1;
    end
    if #liste == 0 then liste[1] = ""; end
    return liste;
end

local function Senden(spieler, nr, daten, stand)
    local stuecke = Stuecke(Serialisieren(daten, stand));
    for i, stueck in ipairs(stuecke) do
        spieler:SendAddonMessage(PREFIX, nr .. " " .. i .. " " .. #stuecke .. " " .. stueck,
            CHAT_MSG_WHISPER, spieler);
    end
end

local function Anfrage(sender, nr)
    local daten = Laden();
    if not tabellenDa then
        Senden(sender, nr, daten, nil);
        return;
    end
    local name = sender:GetName();
    CharDBQueryAsync("SELECT titel, oft, neu, wert FROM sw_wdb_stand", function(q)
        local spieler = GetPlayerByName(name);
        if not spieler then return; end
        local stand = nil;
        if q then
            stand = {};
            repeat
                stand[q:GetString(0)] = { oft = q:GetUInt32(1) == 1, neu = q:GetUInt32(2) == 1, wert = q:GetFloat(3) };
            until not q:NextRow();
        end
        Senden(spieler, nr, daten, stand);   -- leere Tabelle (noch nie berechnet) = Felder aus der Datei
    end);
end

-- ---------------------------------------------------------------- Zählen
local gesehen = {};   -- [name] = { tag = "JJJJ-MM-TT", artikel = { [titel] = true }, suchen = n, stunde = h }

local function Zaehlbuch(sender)
    if sender:GetGMRank() >= GM_ZAEHLT_NICHT then return nil; end
    local name, tag, stunde = sender:GetName(), os.date("%Y-%m-%d"), math.floor(os.time() / 3600);
    local z = gesehen[name];
    if not z or z.tag ~= tag then
        z = { tag = tag, artikel = {}, suchen = 0, stunde = stunde };
        gesehen[name] = z;
    end
    if z.stunde ~= stunde then z.stunde, z.suchen = stunde, 0; end
    return z;
end

local function TitelZu(id)
    if not id or id <= 0 then return nil; end
    for i, a in ipairs(Laden().artikel or {}) do
        if (a.id or i) == id then return a.titel; end
    end
    return nil;
end

local function Zaehlen(titel, art)
    CharDBExecute("INSERT INTO sw_wdb_nutzung (titel, quelle, art, tag, anzahl) VALUES (" .. Sql(titel)
        .. ", 's', '" .. art .. "', CURDATE(), 1) ON DUPLICATE KEY UPDATE anzahl = anzahl + 1");
end

-- Wie sw_wdb_fold auf der Website: klein, Umlaute ohne Punkte, Leerraum zusammen
local function Falten(s)
    s = tostring(s or ""):lower();
    s = s:gsub("Ä", "a"):gsub("Ö", "o"):gsub("Ü", "u"):gsub("ä", "a"):gsub("ö", "o"):gsub("ü", "u"):gsub("ß", "ss");
    s = s:gsub("[%c|]", " "):gsub("%s+", " "):gsub("^ ", ""):gsub(" $", "");
    return s;
end

local function Aufruf(sender, id)
    local z = Zaehlbuch(sender);
    local titel = z and TitelZu(id);
    if not titel or z.artikel[titel] then return; end
    z.artikel[titel] = true;
    Zaehlen(titel, "a");
end

local function Suche(sender, id, text)
    local z = Zaehlbuch(sender);
    if not z or z.suchen >= SUCHEN_PRO_STUNDE then return; end
    local begriff = Falten(text);
    if #begriff < 2 then return; end
    if #begriff > 60 then
        local ende = 60;   -- nicht mitten in einem UTF-8-Zeichen abschneiden
        while ende > 1 do
            local b = begriff:byte(ende + 1);
            if b < 0x80 or b >= 0xC0 then break; end
            ende = ende - 1;
        end
        begriff = begriff:sub(1, ende);
    end
    z.suchen = z.suchen + 1;
    local titel = TitelZu(id);
    CharDBExecute("INSERT INTO sw_wdb_suche (begriff, quelle, tag, anzahl, treffer) VALUES (" .. Sql(begriff)
        .. ", 's', CURDATE(), 1, " .. (titel and 1 or 0) .. ") ON DUPLICATE KEY UPDATE anzahl = anzahl + 1, treffer = VALUES(treffer)");
    if titel then Zaehlen(titel, "t"); end
end

-- ---------------------------------------------------------------- Eingang
local function OnAddonMessage(event, sender, typ, prefix, nachricht)
    if prefix ~= PREFIX then return; end
    if not sender or not nachricht then return false; end
    local ok, fehler = pcall(function()
        local nr = nachricht:match("^GET (%d+)$");
        if nr then
            Anfrage(sender, nr);
            return;
        end
        if not tabellenDa then return; end
        local id = nachricht:match("^V (%d+)$");
        if id then
            Aufruf(sender, tonumber(id));
            return;
        end
        local sid, text = nachricht:match("^S (%d+) (.+)$");
        if sid then Suche(sender, tonumber(sid), text); end
    end);
    if not ok then print("[Wissensdatenbank] Fehler: " .. tostring(fehler)); end
    return false; -- nicht als normales Flüstern zustellen
end

RegisterServerEvent(30, OnAddonMessage); -- ADDON_EVENT_ON_MESSAGE
