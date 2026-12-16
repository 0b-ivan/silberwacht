-- Almanach (Server-Teil der Wissensdatenbank): Quests, Gegenstände, Gegner/NPCs, Gebiete und Instanzen
-- Seiten: acore_world.sw_wdb_seite (q, i) und acore_world.sw_wdb_web (n, g, m),
--         beide erzeugt von tools/wdb_seiten.py aus der Welt-Datenbank (dieselben Seiten wie /wissen/ auf der Website).
-- Tipps:  acore_characters.sw_wdb_tipp – KI-Tipps (tools/wdb_ki_tipps.py) und Tipps von Spielern
--         (sofort sichtbar; löschen können der Autor und GMs, im CMS unter Wissensdatenbank → Tipps).
--
-- Protokoll (Addon-Nachrichten mit Präfix "WDBQ", der Client flüstert sich selbst):
--   Client → Server:  "Q <nr> <questId>"   "I <nr> <itemId>"   "N <nr> <npcEntry>"   "G <nr> <areaId>"   "M <nr> <mapId>"
--                     "S <nr> [@typen ]<suchtext>"      (typen = Auswahl aus q i n g m, z. B. "@gm Unterstadt")
--                     "T <nr> <q|i> <id> <teil> <anzahl> <text>"   (Tipp, in Teilen)
--                     "X <nr> <tippId>"                          (Tipp löschen)
--   Server → Client:  "<nr> <stück> <anzahl> <daten>", Daten wie in Wissensdatenbank.lua:
--                     Datensätze getrennt durch "^", Felder durch "~"
--     S~typ~id~titel~text~stand~icon         Seite
--     P~id~quelle~autor~zeit~text~löschbar   Tipp (quelle: ki|spieler; nur Quests und Gegenstände)
--     V~n|g|m~Markentext~id                  Verweis: {n:Name} → Gegner-Seite, Gebietsname im Text → Gebiet/Instanz
--     C~"x / y"~area~x~y                     Koordinate im Text → Punkt auf der Weltkarte (Prozent der Zonenkarte)
--     E~area~art~x~y~beschriftung~npc        Kartenpunkt (Atlas: Fundorte, Questgeber, Eingänge, Händler …)
--     X~url                                  Warcraft-Wiki-Link (Gebiete und Instanzen)
--     R~typ~id~stufe~qualität~titel~icon     Suchtreffer
--     N~text                                 Hinweis (Fehler, "gespeichert" …)
-- Neu laden: Worldserver-Neustart (ALE hat kein Reload).

local PREFIX = "WDBQ";
local CHAT_MSG_WHISPER = 7;
local STUECK_BYTES = 200;
local TIPP_MIN, TIPP_MAX = 10, 300;      -- Zeichen
local TIPPS_PRO_TAG = 5;                 -- pro Charakter
local CACHE_SEK = 600;
local ANFRAGEN_PRO_10S = 15;
local GM_RANG = 2;                       -- ab diesem GM-Rang dürfen alle Tipps gelöscht werden
local SUCH_MAX = 100;                    -- Suchtreffer pro Anfrage
local PUNKTE_MAX, PUNKTE_PRO_EBENE = 160, 50;  -- Kartenpunkte pro Seite (Atlas)
local TABELLE = { q = "sw_wdb_seite", i = "sw_wdb_seite", n = "sw_wdb_web", g = "sw_wdb_web", m = "sw_wdb_web" };
local ART_NAME = { q = "Zu dieser Quest", i = "Zu diesem Gegenstand", n = "Zu diesem Gegner", g = "Zu diesem Gebiet",
    m = "Zu dieser Instanz" };

CharDBExecute([[CREATE TABLE IF NOT EXISTS sw_wdb_tipp (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  typ CHAR(1) NOT NULL,
  ziel INT UNSIGNED NOT NULL,
  quelle ENUM('ki','spieler') NOT NULL,
  guid INT UNSIGNED NOT NULL DEFAULT 0,
  name VARCHAR(24) NOT NULL DEFAULT '',
  text TEXT NOT NULL,
  status TINYINT NOT NULL DEFAULT 1,
  ts INT UNSIGNED NOT NULL,
  modell VARCHAR(80) NULL,
  kosten DECIMAL(10,6) NULL,
  geaendert_von VARCHAR(60) NULL,
  KEY ziel (typ, ziel, status),
  KEY guid (guid, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci]]);

-- ---------------------------------------------------------------- Hilfen
local function Escape(text)
    text = tostring(text or "");
    return (text:gsub("[\\\n~^|]", {
        ["\\"] = "\\\\", ["\n"] = "\\n", ["~"] = "\\t", ["^"] = "\\c", ["|"] = "\\p",
    }));
end

local function Satz(...)
    local felder = {};
    for i = 1, select("#", ...) do
        felder[i] = Escape((select(i, ...)));
    end
    return table.concat(felder, "~");
end

local function Sql(s)
    return "'" .. tostring(s or ""):gsub("\\", "\\\\"):gsub("'", "''") .. "'";
end

local function Zeichen(s)
    return select(2, s:gsub("[^\128-\191]", ""));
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

-- Antwort an einen Spieler; er wird über den Namen gesucht, weil zwischen Anfrage und
-- Datenbank-Antwort Zeit vergeht (er kann inzwischen ausgeloggt sein).
local function Senden(name, nr, saetze)
    local p = GetPlayerByName(name);
    if not p then return; end
    local stuecke = Stuecke(table.concat(saetze, "^"));
    for i, stueck in ipairs(stuecke) do
        p:SendAddonMessage(PREFIX, nr .. " " .. i .. " " .. #stuecke .. " " .. stueck, CHAT_MSG_WHISPER, p);
    end
end

local function Hinweis(name, nr, text)
    Senden(name, nr, { Satz("N", text) });
end

local function Zeilen(ergebnis, fn)
    if not ergebnis then return; end
    repeat fn(ergebnis); until not ergebnis:NextRow();
end

-- ---------------------------------------------------------------- Drosselung
local zaehler = {};
local function Erlaubt(name, nr)
    local jetzt = os.time();
    local z = zaehler[name];
    if not z or jetzt - z.start >= 10 then
        z = { start = jetzt, n = 0 };
        zaehler[name] = z;
    end
    z.n = z.n + 1;
    if z.n > ANFRAGEN_PRO_10S * 3 then
        return false; -- wer weiter hämmert, bekommt gar keine Antwort mehr
    elseif z.n > ANFRAGEN_PRO_10S then
        Hinweis(name, nr, "Zu viele Anfragen – bitte ein paar Sekunden warten.");
        return false;
    end
    return true;
end

-- ---------------------------------------------------------------- JSON (Spalte `links`)
-- Kleiner Leser nur für die von tools/wdb_seiten.py geschriebenen Daten (Objekte, Listen, Texte, Zahlen).
local JsonWert;
local function JsonLeer(s, i) return s:find("[^ \t\r\n]", i) or #s + 1; end
local function Utf8(c)
    if c < 0x80 then return string.char(c); end
    if c < 0x800 then return string.char(0xC0 + math.floor(c / 64), 0x80 + c % 64); end
    return string.char(0xE0 + math.floor(c / 4096), 0x80 + math.floor(c / 64) % 64, 0x80 + c % 64);
end
local JSON_ESC = { b = "\b", f = "\f", n = "\n", r = "\r", t = "\t" };
local function JsonText(s, i)
    local teile, pos = {}, i + 1;
    while true do
        local a, b = s:find('[\\"]', pos);
        if not a then error("Text ohne Ende"); end
        table.insert(teile, s:sub(pos, a - 1));
        if s:sub(a, a) == '"' then return table.concat(teile), a + 1; end
        local z = s:sub(a + 1, a + 1);
        if z == "u" then
            table.insert(teile, Utf8(tonumber(s:sub(a + 2, a + 5), 16) or 63));
            pos = a + 6;
        else
            table.insert(teile, JSON_ESC[z] or z);
            pos = a + 2;
        end
    end
end
JsonWert = function(s, i)
    i = JsonLeer(s, i);
    local z = s:sub(i, i);
    if z == "{" then
        local obj = {};
        i = JsonLeer(s, i + 1);
        if s:sub(i, i) == "}" then return obj, i + 1; end
        while true do
            local k; k, i = JsonText(s, JsonLeer(s, i));
            i = JsonLeer(s, i) + 1; -- ":"
            obj[k], i = JsonWert(s, i);
            i = JsonLeer(s, i);
            local t = s:sub(i, i);
            i = i + 1;
            if t == "}" then return obj, i; end
        end
    elseif z == "[" then
        local liste = {};
        i = JsonLeer(s, i + 1);
        if s:sub(i, i) == "]" then return liste, i + 1; end
        while true do
            liste[#liste + 1], i = JsonWert(s, i);
            i = JsonLeer(s, i);
            local t = s:sub(i, i);
            i = i + 1;
            if t == "]" then return liste, i; end
        end
    elseif z == '"' then
        return JsonText(s, i);
    elseif s:sub(i, i + 3) == "true" then return true, i + 4;
    elseif s:sub(i, i + 4) == "false" then return false, i + 5;
    elseif s:sub(i, i + 3) == "null" then return nil, i + 4;
    end
    local zahl = s:match("^-?[%d%.eE+-]+", i);
    if not zahl then error("unbekanntes Zeichen bei " .. i); end
    return tonumber(zahl), i + #zahl;
end
local function Json(text)
    if not text or text == "" then return {}; end
    local ok, wert = pcall(JsonWert, text, 1);
    return (ok and type(wert) == "table") and wert or {};
end

local function Zahl(x)
    return string.format("%.1f", tonumber(x) or 0):gsub("%.0$", "");
end

-- Spalte `links` → Datensätze V/C/E/X (Verweise, Koordinaten, Kartenpunkte, Wiki)
local EBENE_RANG = { start = 1, ende = 2, ziel = 3, questgeber = 4, eingang = 5, selten = 6, flug = 7, gastwirt = 8,
    reparatur = 9, bank = 10, auktion = 11, stall = 12, lehrer = 13, haendler = 14, drop = 15, objekt = 16, spawn = 17,
    kraeuter = 18, erz = 19 };
local function Verweise(linksText)
    local l, saetze = Json(linksText), {};
    if type(l.n) == "table" then
        for name, id in pairs(l.n) do
            if tonumber(id) then table.insert(saetze, Satz("V", "n", name, math.floor(tonumber(id)))); end
        end
    end
    local gebietId = {};
    if type(l.g) == "table" then
        for name, ziel in pairs(l.g) do
            local t, id = tostring(ziel):match("^([gm]):(%d+)$");
            if t then
                table.insert(saetze, Satz("V", t, name, id));
                if t == "g" then gebietId[name] = tonumber(id); end
            end
        end
    end
    if type(l.karten) == "table" then
        for _, k in ipairs(l.karten) do
            if type(k) == "table" and k.name and tonumber(k.g) then gebietId[k.name] = gebietId[k.name] or tonumber(k.g); end
        end
    end
    if type(l.c) == "table" then
        for text, c in pairs(l.c) do
            local area = type(c) == "table" and gebietId[c[4] or ""];
            local x, y = tostring(text):match("^([%d,]+) / ([%d,]+)$");
            if area and x then
                table.insert(saetze, Satz("C", text, area, (x:gsub(",", ".")), (y:gsub(",", "."))));
            end
        end
    end
    -- Kartenpunkte: wichtige Ebenen zuerst, nah beieinander liegende Punkte derselben Ebene zusammenfassen
    local ebenen = {};
    if type(l.karten) == "table" then
        for _, k in ipairs(l.karten) do
            if type(k) == "table" and tonumber(k.g) and type(k.ebenen) == "table" then
                for _, e in ipairs(k.ebenen) do
                    if type(e) == "table" and type(e.punkte) == "table" then
                        table.insert(ebenen, { area = tonumber(k.g), art = tostring(e.art or ""), punkte = e.punkte });
                    end
                end
            end
        end
    end
    table.sort(ebenen, function(a, b)
        local ra, rb = EBENE_RANG[a.art] or 50, EBENE_RANG[b.art] or 50;
        if ra ~= rb then return ra < rb; end
        return #a.punkte < #b.punkte;
    end);
    local gesamt = 0;
    for _, e in ipairs(ebenen) do
        local hier = {};
        for _, p in ipairs(e.punkte) do
            if gesamt >= PUNKTE_MAX or #hier >= PUNKTE_PRO_EBENE then break; end
            local x, y = tonumber(p[1]), tonumber(p[2]);
            if x and y then
                local nah = false;
                for _, q in ipairs(hier) do
                    if math.abs(q[1] - x) < 0.8 and math.abs(q[2] - y) < 0.8 and q[3] == p[3] then nah = true; break; end
                end
                if not nah then
                    table.insert(hier, { x, y, p[3] });
                    gesamt = gesamt + 1;
                    table.insert(saetze, Satz("E", e.area, e.art, Zahl(x), Zahl(y), p[3] or "", math.floor(tonumber(p[4]) or 0)));
                end
            end
        end
    end
    if type(l.wiki) == "string" and l.wiki:match("^https://warcraft%.wiki%.gg/") then
        table.insert(saetze, Satz("X", l.wiki));
    end
    return saetze;
end

-- ---------------------------------------------------------------- Seiten
local cache, cacheGroesse = {}, 0;

local function MitTipps(name, nr, istGM, guid, seite)
    if seite.typ ~= "q" and seite.typ ~= "i" then
        local saetze = { seite.satz };
        for _, v in ipairs(seite.verweise) do table.insert(saetze, v); end
        Senden(name, nr, saetze);
        return;
    end
    CharDBQueryAsync("SELECT id, quelle, name, ts, text, guid FROM sw_wdb_tipp WHERE typ = " .. Sql(seite.typ)
        .. " AND ziel = " .. seite.id .. " AND status = 1 ORDER BY quelle = 'ki' DESC, ts LIMIT 30",
        function(ergebnis)
            local saetze = { seite.satz };
            Zeilen(ergebnis, function(r)
                local loeschbar = (istGM or r:GetUInt32(5) == guid) and r:GetString(1) == "spieler";
                table.insert(saetze, Satz("P", r:GetUInt32(0), r:GetString(1), r:GetString(2), r:GetUInt32(3),
                    r:GetString(4), loeschbar and 1 or 0));
            end);
            for _, v in ipairs(seite.verweise) do table.insert(saetze, v); end
            Senden(name, nr, saetze);
        end);
end

local function Seite(p, nr, typ, id)
    local name, istGM, guid = p:GetName(), p:GetGMRank() >= GM_RANG, p:GetGUIDLow();
    local key = typ .. id;
    local c = cache[key];
    if c and os.time() - c.zeit < CACHE_SEK then
        MitTipps(name, nr, istGM, guid, c);
        return;
    end
    WorldDBQueryAsync("SELECT titel, text, stand, icon, links FROM " .. TABELLE[typ] .. " WHERE typ = " .. Sql(typ)
        .. " AND id = " .. id,
        function(ergebnis)
            if not ergebnis then
                Hinweis(name, nr, ART_NAME[typ] .. " gibt es noch keine Seite. (Wurde tools/wdb_seiten.py schon ausgeführt?)");
                return;
            end
            local s = { typ = typ, id = id, titel = ergebnis:GetString(0), zeit = os.time() };
            s.satz = Satz("S", typ, id, s.titel, ergebnis:GetString(1), ergebnis:GetUInt32(2), ergebnis:GetString(3));
            local ok, v = pcall(Verweise, ergebnis:GetString(4));
            s.verweise = ok and v or {};
            if not ok then print("[QuestHilfe] Verweise " .. typ .. id .. ": " .. tostring(v)); end
            if cacheGroesse > 3000 then cache, cacheGroesse = {}, 0; end
            if not cache[key] then cacheGroesse = cacheGroesse + 1; end
            cache[key] = s;
            MitTipps(name, nr, istGM, guid, s);
        end);
end

local function Suche(p, nr, text)
    local name = p:GetName();
    text = (text or ""):gsub("^%s+", ""):gsub("%s+$", "");
    local typen = "qinmg";
    local auswahl, rest = text:match("^@([qinmg]+)%s+(.*)$");
    if auswahl then typen, text = auswahl, rest; end
    local id = tonumber(text:match("^#?(%d+)$") or "");
    local bedingung, muster;
    if id then
        bedingung = "id = " .. id;
    elseif Zeichen(text) < 3 then
        Hinweis(name, nr, "Bitte mindestens 3 Zeichen eingeben.");
        return;
    else
        muster = text:gsub("[\\%%_]", "\\%0");
        bedingung = "titel LIKE " .. Sql("%" .. muster .. "%");
    end
    local function Teil(tabelle, erlaubt)
        local liste = {};
        for t in erlaubt:gmatch(".") do
            if typen:find(t, 1, true) then table.insert(liste, Sql(t)); end
        end
        if #liste == 0 then return nil; end
        return "SELECT typ, id, stufe, qual, titel, icon FROM " .. tabelle .. " WHERE typ IN (" .. table.concat(liste, ",")
            .. ") AND " .. bedingung;
    end
    local teile = {};
    table.insert(teile, Teil("sw_wdb_seite", "qi"));
    table.insert(teile, Teil("sw_wdb_web", "ngm"));
    if #teile == 0 then return; end
    local ordnung = id and "FIELD(typ, 'g', 'm', 'q', 'n', 'i')"
        or ("titel = " .. Sql(text) .. " DESC, titel LIKE " .. Sql(muster .. "%") .. " DESC, FIELD(typ, 'g', 'm', 'q', 'n', 'i'), CHAR_LENGTH(titel), titel");
    WorldDBQueryAsync("SELECT * FROM (" .. table.concat(teile, " UNION ALL ") .. ") t ORDER BY " .. ordnung
        .. " LIMIT " .. SUCH_MAX,
        function(ergebnis)
            local saetze = {};
            Zeilen(ergebnis, function(r)
                table.insert(saetze, Satz("R", r:GetString(0), r:GetUInt32(1), r:GetInt32(2), r:GetUInt32(3),
                    r:GetString(4), r:GetString(5)));
            end);
            if #saetze == 0 then
                table.insert(saetze, Satz("N", "Nichts im Almanach gefunden."));
            end
            Senden(name, nr, saetze);
        end);
end

-- ---------------------------------------------------------------- Tipps
local teile = {}; -- [name] = { nr, typ, id, anzahl, stuecke }

local function TippSpeichern(p, nr, typ, id, text)
    local name, guid = p:GetName(), p:GetGUIDLow();
    text = text:gsub("[%c|]", " "):gsub("%s+", " "):gsub("^ ", ""):gsub(" $", "");
    local n = Zeichen(text);
    if n < TIPP_MIN then
        Hinweis(name, nr, "Der Tipp ist zu kurz (mindestens " .. TIPP_MIN .. " Zeichen).");
        return;
    elseif n > TIPP_MAX then
        Hinweis(name, nr, "Der Tipp ist zu lang (höchstens " .. TIPP_MAX .. " Zeichen).");
        return;
    end
    local seit = os.time() - 86400;
    CharDBQueryAsync("SELECT COUNT(*) FROM sw_wdb_tipp WHERE guid = " .. guid .. " AND quelle = 'spieler' AND ts > " .. seit,
        function(ergebnis)
            if ergebnis and ergebnis:GetUInt32(0) >= TIPPS_PRO_TAG then
                Hinweis(name, nr, "Du hast heute schon " .. TIPPS_PRO_TAG .. " Tipps geschrieben – morgen wieder!");
                return;
            end
            WorldDBQueryAsync("SELECT 1 FROM sw_wdb_seite WHERE typ = " .. Sql(typ) .. " AND id = " .. id, function(da)
                if not da then
                    Hinweis(name, nr, "Diese Seite gibt es nicht.");
                    return;
                end
                CharDBQueryAsync("INSERT INTO sw_wdb_tipp (typ, ziel, quelle, guid, name, text, status, ts) VALUES ("
                    .. Sql(typ) .. ", " .. id .. ", 'spieler', " .. guid .. ", " .. Sql(name) .. ", " .. Sql(text)
                    .. ", 1, " .. os.time() .. ")", function()
                        Hinweis(name, nr, "Danke! Dein Tipp ist jetzt für alle sichtbar.");
                    end);
            end);
        end);
end

local function TippTeil(p, nr, typ, id, teil, anzahl, text)
    local name = p:GetName();
    if anzahl < 1 or anzahl > 8 or teil < 1 or teil > anzahl then return; end
    local t = teile[name];
    if teil == 1 or not t or t.nr ~= nr then
        t = { nr = nr, typ = typ, id = id, anzahl = anzahl, stuecke = {} };
        teile[name] = t;
    end
    t.stuecke[teil] = text;
    for i = 1, t.anzahl do
        if not t.stuecke[i] then return; end
    end
    teile[name] = nil;
    TippSpeichern(p, nr, t.typ, t.id, table.concat(t.stuecke, "", 1, t.anzahl));
end

local function TippLoeschen(p, nr, tippId)
    local name, guid = p:GetName(), p:GetGUIDLow();
    local istGM = p:GetGMRank() >= GM_RANG;
    local wer = istGM and "" or (" AND guid = " .. guid .. " AND quelle = 'spieler'");
    CharDBQueryAsync("SELECT typ, ziel FROM sw_wdb_tipp WHERE id = " .. tippId .. " AND status = 1" .. wer, function(e)
        if not e then
            Hinweis(name, nr, "Diesen Tipp kannst du nicht löschen.");
            return;
        end
        CharDBQueryAsync("UPDATE sw_wdb_tipp SET status = 2, geaendert_von = " .. Sql("Spiel: " .. name)
            .. " WHERE id = " .. tippId, function()
                Hinweis(name, nr, "Tipp gelöscht.");
            end);
    end);
end

-- ---------------------------------------------------------------- Eingang
local function OnAddonMessage(event, sender, typ, prefix, nachricht)
    if prefix ~= PREFIX then return; end
    if not sender or not nachricht then return false; end

    local ok, fehler = pcall(function()
        local befehl, nr, rest = nachricht:match("^(%a) (%d+) ?(.*)$");
        if not befehl then return; end
        -- Teile eines Tipps zählen als eine Anfrage
        local folgeTeil = befehl == "T" and not rest:match("^[qi] %d+ 1 ");
        if not folgeTeil and not Erlaubt(sender:GetName(), nr) then return; end
        local seitenTyp = ({ Q = "q", I = "i", N = "n", G = "g", M = "m" })[befehl];
        if seitenTyp then
            local id = tonumber(rest:match("^(%d+)$") or "");
            if id then Seite(sender, nr, seitenTyp, id); end
        elseif befehl == "S" then
            Suche(sender, nr, rest);
        elseif befehl == "T" then
            local t, id, teil, anzahl, text = rest:match("^([qi]) (%d+) (%d+) (%d+) (.*)$");
            if t then TippTeil(sender, nr, t, tonumber(id), tonumber(teil), tonumber(anzahl), text); end
        elseif befehl == "X" then
            local id = tonumber(rest:match("^(%d+)$") or "");
            if id then TippLoeschen(sender, nr, id); end
        end
    end);
    if not ok then print("[QuestHilfe] Fehler: " .. tostring(fehler)); end
    return false; -- nicht als normales Flüstern zustellen
end

RegisterServerEvent(30, OnAddonMessage); -- ADDON_EVENT_ON_MESSAGE
