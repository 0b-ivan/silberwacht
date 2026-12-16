-- Stadtbürger (SW, 14.11.2026)
-- NPC-Bürger im Spieler-Look in den Klassik-Hauptstädten: Tagesroutine (laufen, umsehen, herstellen,
-- handeln, sitzen), ansprechbar per Gossip (KI-Plausch, Waren, Portal), lokale Sprüche (/sagen).
-- Stammdaten + Laufpunkte: extensions/Stadtbuerger_Daten.ext (erzeugt von tools/citizens/make_citizens.py).
-- Spawns und Tagesablauf (game_event 240–244): sql/world/2026-11-14-stadtbuerger.sql.

-- SW 17.11.: Zeit für die KI-Texte folgt der Höchststufe (60 Classic, 70 TBC, darüber WotLK)
local SW_SB_STUFE = tonumber(GetConfigValue("MaxPlayerLevel")) or 60
SW_SB_AERA = (SW_SB_STUFE <= 60 and "Classic-Zeit") or (SW_SB_STUFE <= 70 and "Zeit von The Burning Crusade") or "Zeit von Wrath of the Lich King"

local D = STADTBUERGER_DATEN
if not D then
    print("[Stadtbürger] Daten fehlen (extensions/Stadtbuerger_Daten.ext) – Skript inaktiv")
    return
end

local CFG = {
    tickMin = 20000, tickMax = 55000,   -- ms zwischen zwei Tätigkeiten
    nahPunkt = 45,                      -- Laufziele bevorzugt in diesem Umkreis (m)
    heimRadius = 40,                    -- und nicht weiter als das vom eigenen Platz (Spawn)
    kiWarteMs = 6000,                   -- so lange auf die KI warten, dann fester Spruch
    sagenRadius = 25,                   -- lokale Sprüche nur mit echtem Spieler in der Nähe
    sagenChance = 12,                   -- % je Tätigkeit, wenn ein Spieler nah ist
    kiAmbientSek = 60,                  -- höchstens 1 KI-Spruch pro Stadt in dieser Zeit
    kiGossipSek = 8,                    -- höchstens 1 KI-Gossip-Antwort pro Stadt in dieser Zeit
    kiCacheSek = 900,                   -- Gossip-Antwort je Bürger so lange wiederverwenden
    kiMaxOffen = 2,                     -- gleichzeitige KI-Anfragen
    portalKosten = 5000,                -- Kupfer (50 Silber)
}

local STADT = {
    sturmwind     = { n = "Sturmwind",     map = 0, x = -8833.38, y = 628.62,  z = 94.00,   o = 1.06, team = "A" },
    eisenschmiede = { n = "Eisenschmiede", map = 0, x = -4918.88, y = -940.41, z = 501.56,  o = 5.42, team = "A" },
    darnassus     = { n = "Darnassus",     map = 1, x = 9949.56,  y = 2284.21, z = 1341.40, o = 1.60, team = "A" },
    orgrimmar     = { n = "Orgrimmar",     map = 1, x = 1629.36,  y = -4373.39, z = 31.26,  o = 3.55, team = "H" },
    unterstadt    = { n = "Unterstadt",    map = 0, x = 1584.07,  y = 241.99,  z = -52.15,  o = 0.05, team = "H" },
    donnerfels    = { n = "Donnerfels",    map = 1, x = -1277.37, y = 124.80,  z = 131.29,  o = 5.22, team = "H" },
}
local STADT_REIHE = { "sturmwind", "eisenschmiede", "darnassus", "orgrimmar", "unterstadt", "donnerfels" }

local RASSE = { [1] = "Mensch", [2] = "Orc", [3] = "Zwerg", [4] = "Nachtelf", [5] = "Untoter", [6] = "Tauren", [7] = "Gnom", [8] = "Troll" }
local ROLLE = {
    buerger = "Bürger", schmied = "Schmied", haendler = "Händler", alchemist = "Alchemist", verzauberer = "Verzauberer",
    koch = "Koch", taschen = "Taschenmacher", angler = "Angler", magier = "Portalmagier",
}
local HAT_WAREN = { schmied = true, haendler = true, alchemist = true, verzauberer = true, koch = true, taschen = true, angler = true }

-- Tätigkeiten: Gewichte nach Tageszeit, Handwerker arbeiten mehr
local function gewichte(rolle, h)
    local nacht = (h >= 23 or h < 6)
    local w = { laufen = 35, umsehen = 20, herstellen = 10, handeln = 15, sitzen = 8, reden = 12 }
    if rolle ~= "buerger" then w.herstellen = 30; w.laufen = 15; w.handeln = 25 end
    if nacht then w.sitzen = 35; w.laufen = 15; w.handeln = 5 end
    if h >= 18 and h < 23 then w.reden = 22 end
    return w
end

local HERSTELLEN = {
    schmied = { 173, 233 }, haendler = { 69 }, alchemist = { 69, 133 }, verzauberer = { 69, 68 },
    koch = { 69, 418 }, taschen = { 69, 68 }, angler = { 379, 69 }, magier = { 69 }, buerger = { 69, 68, 173 },
}

local SPRUECHE = {
    buerger = { "Hat jemand den Greifenmeister gesehen? Ich such den schon ewig.", "Die Preise im Auktionshaus sind wieder unverschämt.",
                "Heute Abend gibt's angeblich Freibier im Gasthaus.", "Mein Vetter ist zur Grenze aufgebrochen. Hoffentlich kommt er heil zurück.",
                "Diese Abenteurer rennen einen ständig über den Haufen!", "Habt Ihr gehört? In den Tiefen soll wieder etwas umgehen." },
    schmied = { "Noch zwei Barren, dann ist die Klinge fertig.", "Wer hat schon wieder meinen Hammer verlegt?", "Gute Arbeit braucht ihre Zeit." },
    haendler = { "Frische Ware, gerade eingetroffen!", "Zwirn, Fackeln, Proviant – alles da!", "Für Stammkunden mach ich einen Sonderpreis." },
    alchemist = { "Nur noch ein Tropfen … nein, zwei.", "Wer braucht Heiltränke? Die Saison der Drachen beginnt!", "Riecht seltsam, wirkt aber." },
    verzauberer = { "Die Essenzen schimmern heute besonders schön.", "Arkanstaub, frisch gemahlen!", "Nicht anfassen, das glüht noch." },
    koch = { "Eintopf! Heißer Eintopf!", "Wer hat Hunger? Frisches Brot!", "Das Geheimnis ist eine Prise Zimt." },
    taschen = { "Stabile Nähte, garantiert reißfest.", "Eine gute Tasche ist das halbe Abenteuer." },
    angler = { "Gestern hab ich einen so großen gefangen!", "Köder, frische Köder!" },
    magier = { "Portale in alle Hauptstädte, schnell und sicher!", "Bitte nicht zu nah ans Portal treten." },
}

local function zufall(t) return t[math.random(#t)] end

-- Kreatur-Objekte sind nach dem Ereignis ungültig (auch die Map). Für spätere Rückrufe (KI-Antwort)
-- nur GUID + Karte merken und neu nachschlagen (Fehler 16.11.: "GetWorldObject on bad self").
local function merken(c) return { g = c:GetGUID(), m = c:GetMapId(), i = c:GetInstanceId() } end
local function finden(r)
    local m = r and GetMapById(r.m, r.i)
    return m and m:GetWorldObject(r.g) or nil
end
local function istHaendler(c) return (c:GetNPCFlags() % 256) >= 128 end

-- KI-Anbindung (gleicher Anbieter wie mod-ollama-chat) ---------------------------------------------------
local KI = { url = nil, model = nil, key = nil, header = nil, offen = 0, letzte = {}, cache = {} }
do
    local pfade = { "configs/modules/mod_ollama_chat.conf", "/sw/server/configs/modules/mod_ollama_chat.conf" }
    for _, p in ipairs(pfade) do
        local f = io.open(p, "r")
        if f then
            for zeile in f:lines() do
                local k, v = zeile:match("^%s*OllamaChat%.([%w]+)%s*=%s*(.-)%s*$")
                if k and v then
                    v = v:gsub('^"(.*)"$', "%1")
                    if k == "Url" then KI.url = v elseif k == "Model" then KI.model = v
                    elseif k == "ApiKey" then KI.key = v elseif k == "ApiKeyHeader" then KI.header = v end
                end
            end
            f:close()
            break
        end
    end
    if not (KI.url and KI.model) then print("[Stadtbürger] keine KI-Konfiguration gefunden – nur feste Sprüche") end
end

local function jsonStr(s)
    s = tostring(s):gsub('[%c"\\]', function(c)
        if c == '"' then return '\\"' elseif c == "\\" then return "\\\\" elseif c == "\n" then return "\\n" end
        return string.format("\\u%04x", c:byte())
    end)
    return '"' .. s .. '"'
end

local function utf8char(cp)
    if cp < 0x80 then return string.char(cp)
    elseif cp < 0x800 then return string.char(0xC0 + math.floor(cp / 0x40), 0x80 + cp % 0x40)
    else return string.char(0xE0 + math.floor(cp / 0x1000), 0x80 + math.floor(cp / 0x40) % 0x40, 0x80 + cp % 0x40) end
end

-- erstes "content" nach "message" aus der Chat-Completions-Antwort lesen
local function inhaltAus(body, maxLen)
    local p = body:find('"message"%s*:') or 1
    local s = body:find('"content"%s*:%s*"', p)
    if not s then return nil end
    s = body:find('"', body:find(':', s) + 1) + 1
    local out, i = {}, s
    while i <= #body do
        local ch = body:sub(i, i)
        if ch == '"' then break
        elseif ch == "\\" then
            local n = body:sub(i + 1, i + 1)
            if n == "n" then out[#out + 1] = " " elseif n == "t" then out[#out + 1] = " "
            elseif n == "u" then out[#out + 1] = utf8char(tonumber(body:sub(i + 2, i + 5), 16) or 32); i = i + 4
            else out[#out + 1] = n end
            i = i + 2
        else out[#out + 1] = ch; i = i + 1 end
    end
    local t = table.concat(out):gsub("[\"*_#`]", ""):gsub("%s+", " "):gsub("^%s+", ""):gsub("%s+$", "")
    if #t < 3 then return nil end
    maxLen = maxLen or 230
    if #t > maxLen then t = t:sub(1, maxLen):gsub("[^%s]*$", "") .. "…" end
    return t
end

local function kiFrage(stadt, art, abstand, system, frage, fertig, maxLen)
    if not (KI.url and KI.model) or KI.offen >= CFG.kiMaxOffen then return false end
    local schluessel = stadt .. art
    local jetzt = os.time()
    if KI.letzte[schluessel] and jetzt - KI.letzte[schluessel] < abstand then return false end
    KI.letzte[schluessel] = jetzt
    KI.offen = KI.offen + 1
    local body = '{"model":' .. jsonStr(KI.model) .. ',"max_tokens":400,"temperature":0.9,"reasoning":{"enabled":false},'
        .. '"messages":[{"role":"system","content":' .. jsonStr(system) .. '},{"role":"user","content":' .. jsonStr(frage) .. '}]}'
    local kopf = {}
    if KI.key and KI.key ~= "" then
        if KI.header and KI.header ~= "" then kopf[KI.header] = KI.key else kopf["Authorization"] = "Bearer " .. KI.key end
    end
    HttpRequest("POST", KI.url, body, "application/json", kopf, function(status, antwort)
        KI.offen = math.max(0, KI.offen - 1)
        local t = (status == 200 and antwort) and inhaltAus(antwort, maxLen) or nil
        fertig(t)
    end)
    return true
end

local function rollenText(d)
    return string.format("Du bist %s, %s %s, %s in %s in World of Warcraft (" .. SW_SB_AERA .. "). ", d.n,
        d.s == 1 and "eine" or "ein", RASSE[d.ra] or "Bewohner", ROLLE[d.r] or "Bürger", STADT[d.c].n)
        .. "Sprich Deutsch, in der Rolle, locker und lebendig, höchstens 25 Wörter, keine Anführungszeichen, keine Emojis, kein Markdown. "
        .. "Erfinde keine Spielmechanik und nenne keine echten Spielernamen außer dem Gesprächspartner."
end

local function tageszeit()
    local h = tonumber(os.date("%H"))
    if h < 6 then return "tiefe Nacht" elseif h < 11 then return "Morgen" elseif h < 14 then return "Mittag"
    elseif h < 18 then return "Nachmittag" elseif h < 23 then return "Abend" end
    return "späte Nacht"
end

-- Routine -----------------------------------------------------------------------------------------------
local function spielerNah(c, r)
    -- Bots zählen nicht (SW_IsBot aus extensions/SW_BotFilter.ext)
    for _, p in ipairs(c:GetPlayersInRange(r) or {}) do
        if not (SW_IsBot and SW_IsBot(p)) then return p end
    end
    return nil
end

local function laufziel(d, c)
    local pts = D.punkte[d.c]
    if not pts or #pts == 0 then return nil end
    local x, y, z = c:GetX(), c:GetY(), c:GetZ()
    local hx, hy, hz = c:GetHomePosition()
    hx, hy, hz = hx or x, hy or y, hz or z
    local nah = {}
    local r2, h2 = CFG.nahPunkt * CFG.nahPunkt, CFG.heimRadius * CFG.heimRadius
    for i = 1, #pts do
        local p = pts[i]
        local dx, dy = p[1] - x, p[2] - y
        local dd = dx * dx + dy * dy
        local ex, ey = p[1] - hx, p[2] - hy
        if dd > 16 and dd < r2 and math.abs(p[3] - z) < 8 and ex * ex + ey * ey < h2 and math.abs(p[3] - hz) < 10 then
            nah[#nah + 1] = p
        end
    end
    -- nichts in der Nähe: zurück zum eigenen Platz statt quer durch die Stadt
    if #nah == 0 then return { hx, hy, hz } end
    return nah[math.random(#nah)]
end

local function sagen(c, d, tat)
    if math.random(100) > CFG.sagenChance then return end
    local p = spielerNah(c, CFG.sagenRadius)
    if not p then return end
    local ref = merken(c)
    local frage = string.format("Es ist %s. Du bist gerade %s. Sag beiläufig einen Satz, den man in %s auf der Straße hört.",
        tageszeit(), tat, STADT[d.c].n)
    local gestartet = kiFrage(d.c, "sagen", CFG.kiAmbientSek, rollenText(d), frage, function(t)
        local cc = finden(ref)
        if cc then cc:SendUnitSay(t or zufall(SPRUECHE[d.r] or SPRUECHE.buerger), 0) end
    end)
    if not gestartet then c:SendUnitSay(zufall(SPRUECHE[d.r] or SPRUECHE.buerger), 0) end
end

-- Belagerung (mod-city-siege, SW 15.11., Phasen 17.11.) ---------------------------------------------------
-- Während einer Belagerung fliehen Bürger, Handwerker rüsten die Verteidiger aus, Wachen rufen zu den Waffen,
-- und "Was gibt's Neues?" dreht sich um die Belagerung. Texte je Phase (SW_Belagerung aus extensions/SW_Belagerung.ext):
-- anmarsch (Späher melden das Heer), lager (Heer vor der Stadt, Glocken läuten), ansprache (Heer an den Toren), kampf.
local BELAGERT = {}   -- Stadtschlüssel -> { phase = ..., feind = "Horde"/"Allianz" }
local WACHE = { sturmwind = 68, eisenschmiede = 5595, darnassus = 4262, orgrimmar = 3296, unterstadt = 5624, donnerfels = 3084 }

local function belagerungLesen()
    BELAGERT = SW_Belagerung and SW_Belagerung() or {}
end

local BELAGERUNG = {
    anmarsch = { "Habt Ihr gehört? Späher haben ein Heer der {FEIND} gesichtet!", "Sie marschieren auf {STADT} zu... wie lange noch?",
        "Ich bring meine Sachen in Sicherheit, solange es noch geht.", "Mein Vetter sagt, die {FEIND} hat Belagerungsgerät dabei!",
        "Holt die Kinder rein, bevor es losgeht!", "Ob die Wachen die Tore halten werden?", "Die Händler packen schon ein... kein gutes Zeichen.",
        "Vielleicht sollte ich die Stadt verlassen, solange noch Zeit ist.", "Ein ganzes Heer? Hierher? Heute?" },
    lager = { "Hört Ihr die Glocken? Sie sind da!", "Vor den Toren brennen ihre Lagerfeuer... so viele!", "Schnell, schließt die Läden, sie kommen!",
        "Die Glocken läuten... das ist kein Fest.", "Bringt die Kinder ins Haus!", "Ich hab Angst. Ehrlich.", "Möge uns jemand beistehen...",
        "Banner der {FEIND}, so weit das Auge reicht!", "Verriegelt die Türen! Alle!" },
    ansprache = { "Sie stehen an den Toren! Gleich greifen sie an!", "Hört Ihr das? Ihr Anführer brüllt vor den Mauern!",
        "Jetzt ist es zu spät zum Fliehen...", "Versteckt euch, gleich geht es los!", "Mögen die Verteidiger standhalten...",
        "Bei allen Göttern, das ganze Heer steht vor {STADT}!", "Ich wage nicht hinzusehen..." },
    kampf = { "Sie sind in der Stadt! Lauft!", "Hilfe! Die {FEIND} ist durchgebrochen!", "Versteckt euch, schnell!",
        "Mein Haus! Sie zünden alles an!", "Wo bleiben die Wachen?!", "Bei allen Göttern, das hört nicht auf!",
        "Ich hab gesehen, wie sie zum Thronsaal marschieren!", "Haltet durch, Verteidiger! {STADT} zählt auf euch!",
        "Rennt nicht da lang, da wird gekämpft!", "Das ist das Ende... nein, nein, die Abenteurer halten sie auf!" },
}
-- Handwerker: vor dem Angriff rüsten sie die Verteidiger aus / packen ein, im Kampf versorgen sie die Verwundeten
local HANDWERK_VORHER = {
    schmied = { "Bringt mir eure Klingen, ich schärfe sie, bevor die {FEIND} hier ist!", "Die Esse glüht für die Verteidiger!",
        "Schilde, Pfeilspitzen – nehmt, was ihr braucht!", "Wer {STADT} verteidigt, bekommt seine Rüstung umsonst geflickt!" },
    alchemist = { "Heiltränke! Deckt euch ein, bevor sie kommen!", "Für die Verteidiger braue ich, so schnell ich kann!" },
    haendler = { "Ich mach den Laden dicht, bis das vorbei ist!", "Letzte Verbände, dann schließe ich!", "Alles rein, schnell, und dann Tür zu!" },
    koch = { "Proviant für die Verteidiger, nehmt mit!", "Brot für die Wachen, kostenlos!" },
    magier = { "Wer die Stadt verlassen will: jetzt oder nie!", "Die Portale bleiben offen, solange es geht!" },
}
local HANDWERK_KAMPF = {
    schmied = { "Schwerter! Wer verteidigt {STADT}, bekommt eins umsonst repariert!", "Bringt mir eure Rüstungen, ich flicke, was ich kann!",
        "Die Esse glüht für die Verteidiger!", "Klingen, Schilde, Pfeilspitzen – nehmt, was ihr braucht!" },
    alchemist = { "Heiltränke für die Verteidiger! Schnell!", "Hier, trinkt das, und dann zurück an die Mauer!",
        "Meine Vorräte gehen aus... die Kämpfe hören nicht auf!", "Wer verwundet ist, kommt zu mir!" },
    haendler = { "Verbände! Ich hab noch Verbände!", "Wer jetzt noch feilscht, hat den Verstand verloren!", "Haltet sie von meinem Laden fern!" },
    koch = { "Suppe für die Verteidiger! Wer kämpft, muss essen!", "Brot für die Wachen, kostenlos!" },
    magier = { "Keine Portale mehr, bis die Belagerung vorbei ist... nur zur Not!", "Ich spüre Magie der {FEIND} in der Luft!" },
}
local WACHE_RUFE = {
    anmarsch = { "Späher melden ein Heer der {FEIND}! Verteidiger, auf die Posten!", "Bürger, bringt euch in Sicherheit, solange noch Zeit ist!",
        "Händler, schließt eure Läden!", "Wer nicht kämpfen kann, verlässt {STADT}!", "Schafft die Vorräte von der Straße!" },
    lager = { "Hört ihr die Glocken? Das Heer der {FEIND} lagert vor {STADT}!", "Bürger, in die Häuser! Das ist ein Befehl!",
        "Alle Mann auf die Mauern!", "Schließt die Tore!", "Es bleibt nicht mehr viel Zeit!" },
    ansprache = { "Zu den Waffen! Verteidigt {STADT}!", "Sie stehen an den Toren! Haltet euch bereit!", "Bogenschützen, spannt die Bögen!",
        "Keiner weicht! Schützt den Thronsaal!", "Für {STADT}! Lasst sie nur kommen!" },
    kampf = { "Haltet die Linie! Für {STADT}!", "Die {FEIND} kommt durch das Tor! Alle Mann hierher!", "Keiner weicht! Schützt den Thronsaal!",
        "Bogenschützen, Feuer frei!", "Bürger, runter von der Straße!" },
}
-- Lage für die KI, je Phase
local LAGE = {
    anmarsch = "Späher haben gemeldet, dass ein Heer der %s auf %s zumarschiert; in wenigen Minuten beginnt die Belagerung. Noch ist es ruhig, aber alle sind nervös, Händler schließen ihre Läden",
    lager = "Das Heer der %s hat sein Lager vor %s aufgeschlagen, die Alarmglocken läuten, gleich beginnt die Belagerung",
    ansprache = "Das Heer der %s steht an den Toren von %s, sein Anführer brüllt seine Ansprache, gleich beginnt der Sturm",
}
local FLIEHEN = { buerger = true, koch = true, angler = true, taschen = true }

local function fuellen(t, d, b)
    return (t:gsub("{FEIND}", b.feind):gsub("{STADT}", STADT[d.c].n))
end

local function lage(d, b)
    local f = LAGE[b.phase]
    if not f then return string.format("%s wird von der %s belagert, in den Straßen wird gekämpft", STADT[d.c].n, b.feind) end
    return string.format(f, b.feind, STADT[d.c].n)
end

local function belagerungSagen(c, d, b)
    if not spielerNah(c, 40) then return end
    local kampf = b.phase == "kampf"
    local liste = BELAGERUNG[b.phase] or BELAGERUNG.kampf
    local handwerk = (kampf and HANDWERK_KAMPF or HANDWERK_VORHER)[d.r]
    if handwerk and math.random(100) <= 60 then liste = handwerk end
    local text = fuellen(zufall(liste), d, b)
    -- ab und zu frei formuliert (gleiche KI-Drossel wie die Alltagssprüche)
    if math.random(100) <= 25 then
        local ref = merken(c)
        local frage = lage(d, b) .. ". Du bist mitten in der Stadt. Sag einen kurzen, aufgeregten Satz dazu, wie man ihn auf der Straße hört."
        if kiFrage(d.c, "sagen", CFG.kiAmbientSek, rollenText(d), frage, function(t)
            local cc = finden(ref)
            if cc then cc:SendUnitSay(t or text, 0) end
        end) then return end
    end
    if (kampf and math.random(100) <= 30) or (b.phase == "lager" and math.random(100) <= 10) then c:SendUnitYell(text, 0) else c:SendUnitSay(text, 0) end
end

local function wacheRuft(c, d, b)
    if math.random(100) > 30 or not WACHE[d.c] then return end
    local wachen = c:GetCreaturesInRange(45, WACHE[d.c]) or {}
    if #wachen == 0 then return end
    local w = wachen[math.random(#wachen)]
    if w and w:IsAlive() then w:SendUnitYell(fuellen(zufall(WACHE_RUFE[b.phase] or WACHE_RUFE.kampf), d, b), 0) end
end

local function belagerungTick(c, d, b)
    c:EmoteState(0)
    c:SetStandState(0)
    if b.phase == "kampf" and FLIEHEN[d.r] then
        local p = laufziel(d, c)
        if p then c:SetWalk(false); c:MoveTo(1, p[1], p[2], p[3], true) end
        c:PerformEmote(zufall({ 18, 20, 5 }))   -- weinen, flehen, Ausruf
    elseif b.phase == "kampf" then
        c:MoveStop()
        if HERSTELLEN[d.r] and math.random(2) == 1 then c:EmoteState(zufall(HERSTELLEN[d.r])) else c:PerformEmote(zufall({ 5, 15, 22 })) end
    elseif b.phase == "anmarsch" then
        -- noch Zeit: eilig nach Hause bzw. Ware einpacken
        if FLIEHEN[d.r] and math.random(3) == 1 then
            local hx, hy, hz = c:GetHomePosition()
            if hx then c:SetWalk(false); c:MoveTo(1, hx, hy, hz, true) end
        else
            c:MoveStop()
            if HERSTELLEN[d.r] and d.r ~= "buerger" and math.random(2) == 1 then c:EmoteState(zufall(HERSTELLEN[d.r])) end
        end
        c:PerformEmote(zufall({ 6, 1, 274, 25 }))  -- fragen, reden, nein, zeigen
    else
        -- lager / ansprache: stehen bleiben, horchen, zittern
        c:MoveStop()
        c:SetFacing(math.random() * 6.283)
        c:PerformEmote(zufall(b.phase == "lager" and { 6, 20, 1, 274 } or { 20, 18, 274 }))
    end
    belagerungSagen(c, d, b)
    wacheRuft(c, d, b)
end

-- Tagesablauf (SW 16.11.) -----------------------------------------------------------------------------
-- Jeder Bürger hat einen Tagesplan nach Uhrzeit, Rolle und Typ: Handwerker arbeiten an ihrer Werkstatt
-- (Schmiede, Küche, Schneiderei …), Angler am Ufer, Bürger gehen auf den Markt, zur Bank, mittags und abends
-- ins Gasthaus, treffen sich am Brunnen, bummeln (oft zu zweit) und kommen ins Gespräch. Orte: D.orte
-- (erzeugt aus Händlern, Wirten, Essen/Ambossen, Stühlen, Wasser in Gelände und Gebäuden, belebten Plätzen).
local Z = {}          -- Zustand je Bürger (GUIDLow)
local BELEGT = {}     -- Platz -> { g = GUIDLow, bis = Zeit }
local TYPEN = { "fruehaufsteher", "marktgaenger", "nachtschwaermer", "handwerker", "angler", "familie", "plauderer" }
local HOBBY_ORT = { "schmiede", "schneiderei", "kueche", "alchemie", "verzauberung" }
local ARBEIT_ORT = { schmied = "schmiede", haendler = "markt", alchemist = "alchemie", verzauberer = "verzauberung",
    koch = "kueche", taschen = "schneiderei", angler = "wasser", magier = "bank" }
local ORT_EMOTE = { schmiede = { 173, 233 }, schneiderei = { 69 }, kueche = { 69 }, alchemie = { 69 }, verzauberung = { 69 }, markt = { 69 } }
local ANGELRUTE = 6256
local DAUER = { zuhause = { 300, 900 }, markt = { 240, 600 }, bank = { 90, 240 }, gasthaus = { 400, 1200 }, brunnen = { 240, 600 },
    bummeln = { 900, 900 }, plaudern = { 90, 240 }, arbeit = { 600, 1500 }, angeln = { 600, 1500 } }
local TAETIG = { zuhause = "zu Hause", markt = "auf dem Markt", bank = "bei der Bank", gasthaus = "im Gasthaus", brunnen = "am Brunnen",
    bummeln = "auf einem Spaziergang", plaudern = "im Gespräch", arbeit = "bei der Arbeit", angeln = "beim Angeln",
    gespraech = "im Gespräch mit einem Nachbarn", begleiten = "auf einem Spaziergang mit einem Bekannten" }
local GESPRAECH_EMOTES = { 1, 1, 1, 396, 6, 11, 273, 274, 5, 25 }
local DIALOGE = {
    { "Habt Ihr schon gehört? Leinenstoff wird schon wieder teurer.", "Das sagt Ihr jede Woche.", "Und jede Woche stimmt es!" },
    { "Schönes Wetter heute, findet Ihr nicht?", "Solange es nicht regnet, will ich nicht klagen." },
    { "Wart Ihr schon auf dem Markt?", "Ja, aber der Händler wollte mir nichts nachlassen.", "Typisch. Die werden immer gieriger." },
    { "Mein Nachbar hat sich ein Reittier gekauft.", "Und? Kann er schon reiten?", "Er sitzt verkehrt herum drauf." },
    { "Wo wart Ihr gestern Abend?", "Im Gasthaus. Fragt besser nicht." },
    { "Die Wachen sind heute nervös.", "Seit überall diese Abenteurer herumrennen, sind sie das immer." },
    { "Ich suche schon den ganzen Tag meinen Hund.", "Den mit dem einen Ohr? Der war vorhin am Brunnen." },
    { "Wie geht's der Familie?", "Gut, gut. Der Kleine will jetzt Abenteurer werden.", "Oje. Viel Glück." },
    { "Wart Ihr mal im Auktionshaus?", "Bloß nicht, da kostet ja schon das Hinschauen.", "Ha! Da habt Ihr recht." },
    { "Habt Ihr Hunger? Ich lade Euch auf einen Eintopf ein.", "Gern, aber nicht da, wo es letztes Mal so gerochen hat." },
    { "Ich hab gehört, im Gasthaus spielt heute ein Barde.", "Hoffentlich nicht wieder der mit der verstimmten Laute." },
    { "Mein Rücken bringt mich noch um.", "Ihr solltet weniger schleppen und mehr sitzen.", "Sagt das meinem Meister." },
}

local function typVon(e) return TYPEN[(e * 7) % #TYPEN + 1] end
local function hobbyVon(e)
    local t = typVon(e)
    if t == "handwerker" then return HOBBY_ORT[(e * 3) % #HOBBY_ORT + 1] end
    if t == "angler" then return "wasser" end
end

local function planGewichte(e, d, h)
    local w
    if d.r == "magier" then
        w = { arbeit = 10, gasthaus = (h >= 12 and h < 14) and 2 or 0 }
    elseif d.r ~= "buerger" then
        if h >= 6 and h < 8 then w = { arbeit = 5, gasthaus = 2, markt = 1 }
        elseif h >= 8 and h < 12 then w = { arbeit = 10, markt = 1, plaudern = 1 }
        elseif h >= 12 and h < 14 then w = { gasthaus = 4, arbeit = 4, plaudern = 1 }
        elseif h >= 14 and h < 18 then w = { arbeit = 10, plaudern = 1 }
        elseif h >= 18 and h < 22 then w = { arbeit = 3, gasthaus = 4, plaudern = 2, brunnen = 1 }
        else w = { arbeit = 3, gasthaus = 2 } end
    else
        if h >= 6 and h < 8 then w = { zuhause = 5, bummeln = 2, markt = 1, brunnen = 1 }
        elseif h >= 8 and h < 12 then w = { markt = 5, bank = 2, bummeln = 3, plaudern = 2, brunnen = 2, hobby = 3 }
        elseif h >= 12 and h < 14 then w = { gasthaus = 5, brunnen = 2, plaudern = 2, bummeln = 1 }
        elseif h >= 14 and h < 18 then w = { markt = 3, bummeln = 3, plaudern = 3, brunnen = 2, bank = 1, hobby = 4 }
        elseif h >= 18 and h < 22 then w = { gasthaus = 5, plaudern = 3, brunnen = 3, bummeln = 3 }
        else w = { gasthaus = 3, zuhause = 5, bummeln = 1 } end
        local t = typVon(e)
        local nacht, morgen, abend = (h >= 22 or h < 6), (h >= 6 and h < 12), (h >= 18 and h < 22)
        if t == "marktgaenger" then w.markt = (w.markt or 0) * 2 + 1; w.bank = (w.bank or 0) * 1.5 end
        if t == "nachtschwaermer" then
            if nacht or abend then w.gasthaus = (w.gasthaus or 0) * 2 + 2; w.zuhause = (w.zuhause or 0) * 0.4
            elseif morgen then w.zuhause = (w.zuhause or 0) * 2 + 2 end
        end
        if t == "fruehaufsteher" then
            if morgen then w.markt = (w.markt or 0) * 2 + 1 elseif nacht then w.zuhause = (w.zuhause or 0) * 2 + 1; w.gasthaus = 0 end
        end
        if t == "plauderer" then w.plaudern = (w.plaudern or 0) * 2 + 1; w.brunnen = (w.brunnen or 0) * 2 end
        if t == "familie" then w.bummeln = (w.bummeln or 0) * 1.5 + 1; w.zuhause = (w.zuhause or 0) * 1.5 end
        if w.hobby then
            local ort = hobbyVon(e)
            if ort == "wasser" then w.angeln = w.hobby * 1.5 elseif ort then w.arbeit = w.hobby * 1.5 end
            w.hobby = nil
        end
    end
    return w
end

local function wahl(w)
    local summe = 0
    for _, v in pairs(w) do summe = summe + v end
    if summe <= 0 then return "zuhause" end
    local r = math.random() * summe
    for k, v in pairs(w) do
        r = r - v
        if v > 0 and r <= 0 then return k end
    end
    return next(w)
end

local function zustand(c)
    local g = c:GetGUIDLow()
    local z = Z[g]
    if not z then z = {}; Z[g] = z end
    return z
end

local function frei(p, g)
    local b = BELEGT[p]
    return not b or b.g == g or b.bis < os.time()
end

-- Punkt eines Ortes wählen: aus 10 zufälligen freien den nächsten (bzw. bei fern: einen 15..fern m entfernten)
local function ortPunkt(c, d, ort, fern)
    local O = D.orte and D.orte[d.c]
    if not O then return nil end
    local liste = O[ort]
    if not liste or #liste == 0 then liste = O.platz end
    if not liste or #liste == 0 then return nil end
    local g, x, y = c:GetGUIDLow(), c:GetX(), c:GetY()
    local best, bd
    for _ = 1, 10 do
        local p = liste[math.random(#liste)]
        if frei(p, g) then
            local dd = (p[1] - x) * (p[1] - x) + (p[2] - y) * (p[2] - y)
            local wert = dd
            if fern then wert = (dd < 225 or dd > fern * fern) and dd + 1e7 or math.random() end
            if not bd or wert < bd then best, bd = p, wert end
        end
    end
    return best
end

local function heim(c)
    local x, y, z, o = c:GetHomePosition()
    return { x or c:GetX(), y or c:GetY(), z or c:GetZ(), o or -1 }
end

local function gehen(c, z, p)
    z.ziel, z.versuche, z.angekommen = p, 0, false
    z.lx, z.ly = c:GetX(), c:GetY()
    if z.sitzt then c:SetStandState(0); z.sitzt = false end
    c:EmoteState(0)
    c:SetWalk(true)
    c:MoveTo(1, p[1], p[2], p[3], true)
end

-- true, solange der Bürger noch unterwegs ist; schickt Steckengebliebene neu los
local function unterwegs(c, z)
    local p = z.ziel
    if not p or z.angekommen then return false end
    local x, y = c:GetX(), c:GetY()
    local dx, dy = p[1] - x, p[2] - y
    if dx * dx + dy * dy < 6.25 then
        z.angekommen = true
        if p[4] and p[4] >= 0 then c:SetFacing(p[4]) end
        return false
    end
    local mx, my = x - (z.lx or x), y - (z.ly or y)
    z.lx, z.ly = x, y
    if mx * mx + my * my < 0.25 and dx * dx + dy * dy < 25 then   -- steht 2,5–5 m davor und kommt nicht näher
        z.angekommen = true
        if p[4] and p[4] >= 0 then c:SetFacing(p[4]) end
        return false
    end
    if mx * mx + my * my < 0.25 then
        z.versuche = (z.versuche or 0) + 1
        if z.versuche > 3 then z.angekommen = true; z.bis = 0; return false end   -- unerreichbar: neu planen
        c:SetWalk(true)
        c:MoveTo(1, p[1], p[2], p[3], true)
    end
    return true
end

local function aufraeumen(c, d, z)
    if z.rute then
        local w = d.w or { 0, 0, 0 }
        c:SetEquipmentSlots(w[1], w[2], w[3])
        z.rute = false
    end
    c:EmoteState(0)
    if z.sitzt then c:SetStandState(0); z.sitzt = false end
    if z.ziel and BELEGT[z.ziel] and BELEGT[z.ziel].g == c:GetGUIDLow() then BELEGT[z.ziel] = nil end
    z.emote, z.sitz, z.ziel, z.partner, z.fuehrer, z.begleiter, z.dialog = nil, nil, nil, nil, nil, nil, nil
    z.angekommen = true
end

-- Partner in der Nähe finden: Bürger derselben Stadt, der gerade nichts Festes vorhat
local FREI_FUER = { zuhause = true, markt = true, bank = true, gasthaus = true, brunnen = true, plaudern = true }
local function partnerSuchen(c, d, r)
    local eigen = c:GetGUIDLow()
    for _, o in ipairs(c:GetCreaturesInRange(r) or {}) do
        local od = D.npc[o:GetEntry()]
        if od and od.c == d.c and o:GetGUIDLow() ~= eigen and o:IsAlive() and not o:IsInCombat() then
            local oz = Z[o:GetGUIDLow()]
            local art = oz and oz.art
            if not oz or not art or (FREI_FUER[art] and oz.angekommen ~= false)
                or (art == "arbeit" and od.r ~= "magier" and math.random(4) == 1) then
                return o, od
            end
        end
    end
end

local function gespraechStarten(a, b, dauer)
    local da, db = D.npc[a:GetEntry()], D.npc[b:GetEntry()]
    local za, zb = zustand(a), zustand(b)
    if zb.art and zb.art ~= "begleiten" then aufraeumen(b, db, zb) end
    if zb.art == "begleiten" then b:MoveClear(); b:MoveStop(); zb.fuehrer = nil end
    local bis = os.time() + dauer
    za.art, zb.art = "gespraech", "gespraech"
    za.partner, zb.partner = b:GetGUID(), a:GetGUID()
    za.bis, zb.bis = bis, bis
    za.fuehrt, zb.fuehrt = true, false
    za.dialog, zb.dialog = nil, nil
    zb.ziel, zb.angekommen = nil, true
    b:MoveStop()
    b:SetFacingToObject(a)
    local ang = math.atan2(a:GetY() - b:GetY(), a:GetX() - b:GetX())
    gehen(a, za, { b:GetX() + 2.3 * math.cos(ang), b:GetY() + 2.3 * math.sin(ang), b:GetZ(), -1 })
end

local function gespraechSuchen(c, d, z)
    local o = partnerSuchen(c, d, 20)
    if not o then return false end
    gespraechStarten(c, o, math.random(90, 240))
    return true
end

-- Zwiegespräch hörbar machen (nur mit echtem Spieler in der Nähe): KI-Dialog oder fester Dialog
local function zwiegespraech(a, b, da, db)
    local ra, rb = merken(a), merken(b)
    local function abspielen(zeilen)
        for i, t in ipairs(zeilen) do
            local wer = (i % 2 == 1) and ra or rb
            CreateLuaEvent(function()
                local cc = finden(wer)
                if cc and cc:IsAlive() then cc:SendUnitSay(t, 0); cc:PerformEmote(1) end
            end, 300 + (i - 1) * 4500, 1)
        end
    end
    local ort = TAETIG[zustand(a).ortArt or "brunnen"] or "auf der Straße"
    local system = "Du schreibst kurze Alltagsgespräche zwischen Stadtbewohnern in World of Warcraft (" .. SW_SB_AERA .. "). "
        .. "Deutsch, locker, in der Rolle, keine Emojis, kein Markdown, keine echten Spielernamen, erfinde keine Spielmechanik."
    local frage = string.format("%s (%s %s) und %s (%s %s) treffen sich %s in %s. Es ist %s. Schreibe 2 bis 4 kurze, "
        .. "abwechselnde Sätze, zuerst spricht %s. Trenne die Sätze nur mit dem Zeichen | und schreibe keine Namen davor.",
        da.n, RASSE[da.ra] or "", ROLLE[da.r] or "Bürger", db.n, RASSE[db.ra] or "", ROLLE[db.r] or "Bürger",
        ort, STADT[da.c].n, tageszeit(), da.n)
    local ok = kiFrage(da.c, "dialog", 90, system, frage, function(t)
        local zeilen = {}
        if t then
            for roh in t:gmatch("[^|]+") do
                local teil = roh:gsub("^%s*[^%s:]+:%s*", ""):gsub("^%s+", ""):gsub("%s+$", "")
                if #teil > 2 and #zeilen < 4 then zeilen[#zeilen + 1] = teil end
            end
        end
        if #zeilen < 2 then zeilen = zufall(DIALOGE) end
        abspielen(zeilen)
    end, 500)
    if not ok then abspielen(zufall(DIALOGE)) end
end

local function gespraechTick(c, d, z)
    local m = c:GetMap()
    local p = z.partner and m and m:GetWorldObject(z.partner)
    local pz = p and Z[p:GetGUIDLow()]
    if not p or not p:IsAlive() or not pz or pz.art ~= "gespraech" or os.time() >= (z.bis or 0) then
        z.bis = 0
        return false
    end
    if unterwegs(c, z) then return true end
    if c:GetDistance(p) > 4.5 or pz.angekommen == false then
        if not z.fuehrt and pz.angekommen == false then c:SetFacingToObject(p); return true end   -- wartet auf den anderen
        z.bis, pz.bis = 0, 0                                -- nicht zusammengekommen: kein Gespräch ins Leere
        return false
    end
    c:SetFacingToObject(p)
    if math.random(100) <= 55 then c:PerformEmote(zufall(GESPRAECH_EMOTES)) end
    if z.fuehrt and not z.dialog and pz.angekommen ~= false and math.random(100) <= 50 and spielerNah(c, 25) then
        z.dialog = true
        zwiegespraech(c, p, d, D.npc[p:GetEntry()])
    end
    return true
end

local function begleitTick(c, d, z)
    local m = c:GetMap()
    local f = z.fuehrer and m and m:GetWorldObject(z.fuehrer)
    local fz = f and Z[f:GetGUIDLow()]
    if not f or not f:IsAlive() or not fz or fz.art ~= "bummeln" or os.time() >= (z.bis or 0) then
        c:MoveClear()
        c:MoveStop()
        z.bis = 0
        return false
    end
    if c:GetDistance(f) < 4 and math.random(100) <= 15 then c:PerformEmote(zufall({ 1, 11, 273 })) end
    return true
end

local function begleiterSuchen(c, d, z)
    local o = partnerSuchen(c, d, 15)
    if not o then return end
    local oz = zustand(o)
    aufraeumen(o, D.npc[o:GetEntry()], oz)
    oz.art, oz.fuehrer, oz.bis = "begleiten", c:GetGUID(), z.bis
    o:SetWalk(true)
    o:MoveFollow(c, 2.2, math.pi / 2)
    z.begleiter = o:GetGUID()
end

local function beginne(c, d, z, art)
    local e = c:GetEntry()
    aufraeumen(c, d, z)
    z.art, z.ortArt = art, art
    local du = DAUER[art] or { 240, 600 }
    z.bis = os.time() + math.random(du[1], du[2])
    local O = D.orte and D.orte[d.c] or {}
    local p
    if art == "arbeit" then
        if d.r == "buerger" then
            p = ortPunkt(c, d, hobbyVon(e) or "markt")
        else                                              -- fester Arbeitsplatz an Werkstatt/Stand/Ufer
            local liste = O[ARBEIT_ORT[d.r] or ""]
            p = (liste and #liste > 0) and liste[(e * 13) % #liste + 1] or heim(c)
        end
    elseif art == "angeln" then
        p = ortPunkt(c, d, "wasser")
    elseif art == "zuhause" then
        if d.r == "buerger" and O.stuhl and #O.stuhl > 0 then p = O.stuhl[e % #O.stuhl + 1]; z.sitz = p else p = heim(c) end
    elseif art == "gasthaus" then
        if O.gaststuhl and #O.gaststuhl > 0 and math.random(100) <= 70 then
            local s = O.gaststuhl[math.random(#O.gaststuhl)]
            if frei(s, c:GetGUIDLow()) then p = s; z.sitz = s end
        end
        p = p or ortPunkt(c, d, "gasthaus")
    elseif art == "bummeln" then
        z.route = math.random(2, 4)
        p = ortPunkt(c, d, "platz", 90)
        local h = tonumber(os.date("%H"))
        local chance = (typVon(e) == "familie" and 70) or ((h >= 18 and h < 22) and 50) or 30
        if math.random(100) <= chance then begleiterSuchen(c, d, z) end
    elseif art == "plaudern" then
        if gespraechSuchen(c, d, z) then return end
        z.art, z.ortArt = "brunnen", "brunnen"           -- niemand da: zum Treffpunkt
        p = ortPunkt(c, d, "brunnen")
    else
        p = ortPunkt(c, d, art)
    end
    if p then
        BELEGT[p] = { g = c:GetGUIDLow(), bis = z.bis }
        gehen(c, z, p)
    end
end

local function bummelnTick(c, d, z)
    if unterwegs(c, z) then
        if z.begleiter and math.random(100) <= 20 then
            local m = c:GetMap()
            local b = m and m:GetWorldObject(z.begleiter)
            if b and c:GetDistance(b) < 4 then c:PerformEmote(1) end
        end
        return
    end
    z.route = (z.route or 1) - 1
    if z.route > 0 then
        local p = ortPunkt(c, d, "platz", 90)
        if p then gehen(c, z, p); return end
    end
    local m = c:GetMap()
    local b = z.begleiter and m and m:GetWorldObject(z.begleiter)
    local bz = b and Z[b:GetGUIDLow()]
    if b and bz and bz.art == "begleiten" then
        gespraechStarten(c, b, math.random(60, 150))     -- am Ziel noch ein Schwätzchen
        return
    end
    z.bis = 0
end

local function angelnStart(c, z)
    c:SetEquipmentSlots(ANGELRUTE, 0, 0)
    z.rute = true
    c:EmoteState(379)
end

local function amOrt(c, d, z)
    local art = z.art
    if z.sitz and not z.sitzt then
        c:SetFacing(z.sitz[4])
        c:SetStandState(z.sitz[5] and (4 + z.sitz[5]) or 1)
        z.sitzt = true
    end
    if art == "arbeit" or art == "angeln" then
        if not z.emote then
            local ort = (art == "angeln") and "wasser" or (d.r == "buerger" and hobbyVon(c:GetEntry())) or ARBEIT_ORT[d.r]
            if ort == "wasser" then angelnStart(c, z)
            elseif ort == "schmiede" and not (z.ziel and z.ziel[5] == 1) then c:EmoteState(69)   -- kein Amboss da: nicht in die Luft hämmern
            else c:EmoteState(zufall(ORT_EMOTE[ort] or HERSTELLEN[d.r] or { 69 })) end
            z.emote = true
        end
        if HAT_WAREN[d.r] and math.random(100) <= 8 and spielerNah(c, 6) then c:PerformEmote(zufall({ 1, 273, 25 })) end
    elseif art == "markt" then
        if math.random(100) <= 30 then
            local p = ortPunkt(c, d, "markt", 35)
            if p then gehen(c, z, p); return end
        end
        if math.random(100) <= 25 then c:PerformEmote(zufall({ 25, 273 })) end   -- zeigt auf Ware, nickt dem Händler zu
    elseif art == "bank" then
    elseif art == "gasthaus" then
        if not z.sitzt then c:SetStandState(1); z.sitzt = true end
        if math.random(100) <= 25 then c:PerformEmote(7) end                    -- essen/trinken
        if math.random(100) <= 10 then gespraechSuchen(c, d, z) end
    elseif art == "brunnen" then
        if math.random(100) <= 40 and gespraechSuchen(c, d, z) then return end
        if math.random(100) <= 20 then c:SetFacing(math.random() * 6.283) end   -- schaut sich um, wartet auf Bekannte
    elseif art == "zuhause" then
        if math.random(100) <= 15 then c:SetFacing(math.random() * 6.283) end
    end
end

local function tick(_, _, _, c)
    if not c or not c:IsAlive() or c:IsInCombat() then return end
    local d = D.npc[c:GetEntry()]
    if not d then return end
    local z = zustand(c)
    z.t = os.time()
    local b = BELAGERT[d.c]
    if b then
        if z.art then
            if z.art == "begleiten" then c:MoveClear() end
            aufraeumen(c, d, z); z.art = nil; z.bis = 0
        end
        z.belagerung = (z.belagerung or 0) + 1
        if z.belagerung % 2 == 0 then belagerungTick(c, d, b) end
        return
    end
    if z.pause and os.time() < z.pause then return end      -- Spieler spricht gerade mit ihm
    if z.art == "gespraech" then if gespraechTick(c, d, z) then return end
    elseif z.art == "begleiten" then if begleitTick(c, d, z) then return end end
    if not z.art or os.time() >= (z.bis or 0) then
        beginne(c, d, z, wahl(planGewichte(c:GetEntry(), d, tonumber(os.date("%H")))))
        return
    end
    if z.art == "bummeln" then bummelnTick(c, d, z); return end
    if unterwegs(c, z) then return end
    amOrt(c, d, z)
    if math.random(100) <= 20 then sagen(c, d, TAETIG[z.art] or "unterwegs") end
end

local function takten(c)
    c:RemoveEvents()                                   -- nie doppelt takten
    c:SetReactState(0)
    c:SetWalk(true)
    c:RegisterEvent(tick, { 5000, 9000 }, 0)
end

local function anmelden(c)
    Z[c:GetGUIDLow()] = nil
    takten(c)
end

local function beimSpawn(_, c) anmelden(c) end

-- Nach "reload ale" haben schon stehende Bürger keinen Takt mehr (kein Spawn-Ereignis) und stünden still.
-- Kreatur-GUIDs vergibt der Core beim Laden neu, darum über einen Spieler/Bot je Stadt suchen.
-- Läuft beim Laden und danach alle 2 min als Sicherheitsnetz (nur Bürger ohne frischen Takt).
local STADT_ZONE = { [1519] = "sturmwind", [1537] = "eisenschmiede", [1657] = "darnassus", [1637] = "orgrimmar",
    [1497] = "unterstadt", [1638] = "donnerfels" }
-- SW 19.11.: Der Core aktualisiert Kreaturen (und damit ihre Lua-Timer) nur in Zellen nahe einem Spieler/Bot
-- (Map::UpdateNonPlayerObjects / Creature::IsUpdateNeeded). Ohne Spieler in Sichtweite ruht der Takt also nur:
-- nicht neu anmelden. Bekannter Zustand (Z) bleibt beim Erneuern des Takts erhalten; zurückgesetzt wird nur,
-- wenn nichts bekannt ist (nach "reload ale" oder neue Kreatur).
local TAKT_SPIELER_RADIUS = 90       -- < Visibility.Distance.Continents (100): Zelle ist dann sicher aktiv
local ruhendZuletzt = 0
local function vorhandeneAnmelden()
    local gesehen, neu, erneuert, ruhend = {}, 0, 0, 0
    local jetzt = os.time()
    for _, p in ipairs(GetPlayersInWorld() or {}) do
        local key = STADT_ZONE[p:GetZoneId()]
        if key and not gesehen[key] then
            gesehen[key] = true
            for _, c in ipairs(p:GetCreaturesInRange(800) or {}) do
                local d = D.npc[c:GetEntry()]
                local z = Z[c:GetGUIDLow()]
                if d and c:IsAlive() then
                    if not z then                                     -- unbekannt: Grundzustand + Takt
                        local w = d.w or { 0, 0, 0 }
                        c:SetEquipmentSlots(w[1], w[2], w[3])
                        c:EmoteState(0)
                        c:SetStandState(0)
                        anmelden(c)
                        Z[c:GetGUIDLow()] = { t = jetzt }
                        neu = neu + 1
                    elseif not (z.t and jetzt - z.t < 60) then
                        if c:GetNearestPlayer(TAKT_SPIELER_RADIUS) then -- Zelle aktiv, trotzdem kein Takt
                            takten(c)
                            z.t = jetzt
                            erneuert = erneuert + 1
                        else
                            ruhend = ruhend + 1                       -- inaktive Zelle: Takt ruht nur
                        end
                    end
                end
            end
        end
    end
    ruhendZuletzt = ruhend
    if neu + erneuert > 0 then
        print(string.format("[Stadtbürger] %d Bürger ohne Takt angemeldet (%d neu, %d Takt erneuert; %d ruhen ohne Spieler)",
            neu + erneuert, neu, erneuert, ruhend))
    end
end

-- Gossip ------------------------------------------------------------------------------------------------
local function hallo(_, player, c)
    local d = D.npc[c:GetEntry()]
    if not d then return false end
    local z = zustand(c)
    z.pause = os.time() + 25
    c:MoveStop()
    c:SetFacingToObject(player)
    player:GossipClearMenu()
    player:GossipMenuAddItem(0, "Was gibt's Neues?", 0, 1)
    if HAT_WAREN[d.r] then player:GossipMenuAddItem(1, "Zeig mir deine Waren.", 0, 2)
    elseif istHaendler(c) then player:GossipMenuAddItem(1, "Lass uns handeln.", 0, 2) end
    if d.r == "magier" then
        for i, key in ipairs(STADT_REIHE) do
            local s = STADT[key]
            if key ~= d.c and s.team == STADT[d.c].team then
                player:GossipMenuAddItem(2, "Portal nach " .. s.n, 0, 100 + i, false,
                    "Ein Portal nach " .. s.n .. " öffnen lassen?", CFG.portalKosten)
            end
        end
    end
    player:GossipSendMenu(D.texte[d.r] or D.texte.buerger, c)
    return true
end

local function auswahl(_, player, c, _, intid)
    local d = D.npc[c:GetEntry()]
    player:GossipComplete()
    if not d then return end
    if intid == 1 then
        c:MoveStop()
        c:SetFacingToObject(player)
        c:PerformEmote(zufall({ 1, 6, 273 }))   -- sprechen, fragen, nicken: sofort sichtbar, dass sie zuhört
        local e = c:GetEntry()
        local ref = merken(c)
        local pname = player:GetName()
        local b = BELAGERT[d.c]
        local ersatz, frage, cachen
        if b then
            ersatz = fuellen(zufall(BELAGERUNG[b.phase] or BELAGERUNG.kampf), d, b)
            frage = string.format("%s fragt dich: Was gibt's Neues? Die Lage: %s. Antworte direkt und aufgeregt.", pname, lage(d, b))
        else
            local cache = KI.cache[e]
            if cache and os.time() - cache.t < CFG.kiCacheSek then
                c:SendUnitSay(cache.text, 0)
                return
            end
            ersatz = zufall(SPRUECHE[d.r] or SPRUECHE.buerger)
            frage = string.format("Es ist %s, du bist gerade %s. %s (Stufe %d, %s %s) spricht dich an und fragt: Was gibt's Neues? Antworte direkt.",
                tageszeit(), TAETIG[zustand(c).art or ""] or "unterwegs in der Stadt", pname, player:GetLevel(),
                player:GetRaceAsString(3), player:GetClassAsString(3))
            cachen = true
        end
        -- genau eine Antwort: KI, oder nach kiWarteMs der feste Spruch
        local erledigt = false
        local function antworten(t)
            if erledigt then return end
            erledigt = true
            local cc = finden(ref)
            if not cc then return end
            if cachen and t then KI.cache[e] = { t = os.time(), text = t } end   -- nur echte KI-Antworten merken
            t = t or ersatz
            cc:SendUnitSay(t, 0)
        end
        if kiFrage(d.c, "gossip", CFG.kiGossipSek, rollenText(d), frage, antworten) then
            c:RegisterEvent(function() antworten(nil) end, CFG.kiWarteMs, 1)
        else
            antworten(nil)
        end
    elseif intid == 2 and (HAT_WAREN[d.r] or istHaendler(c)) then
        player:SendListInventory(c)
    elseif intid > 100 and d.r == "magier" then
        local key = STADT_REIHE[intid - 100]
        local s = key and STADT[key]
        if not s or s.team ~= STADT[d.c].team then return end
        if player:GetCoinage() < CFG.portalKosten then
            c:SendUnitSay("Ohne Münzen kein Portal, " .. player:GetName() .. ".", 0)
            return
        end
        player:ModifyMoney(-CFG.portalKosten)
        c:SetFacingToObject(player)
        c:PerformEmote(51)
        c:SendUnitSay("Haltet Euch fest – nach " .. s.n .. "!", 0)
        player:RegisterEvent(function(_, _, _, pl) pl:Teleport(s.map, s.x, s.y, s.z, s.o) end, 1800, 1)
    end
end

-- Vorlagen lädt der Worldserver nur beim Start; fehlen sie (SQL noch nicht eingespielt), nicht abbrechen.
local n, fehlt = 0, 0
for e = D.erster, D.letzter do
    if D.npc[e] then
        local ok = pcall(RegisterCreatureEvent, e, 5, beimSpawn)
        if ok then
            RegisterCreatureGossipEvent(e, 1, hallo)
            RegisterCreatureGossipEvent(e, 2, auswahl)
            n = n + 1
        else
            fehlt = fehlt + 1
        end
    end
end
belagerungLesen()
CreateLuaEvent(belagerungLesen, 5000, 0)

-- Kurzer Lagebericht im Serverlog: wie viele Bürger was gerade tun (zur Kontrolle des Tagesablaufs)
local function lagebericht()
    local n, unterw = {}, 0
    for _, z in pairs(Z) do
        if z.art then n[z.art] = (n[z.art] or 0) + 1 end
        if z.angekommen == false then unterw = unterw + 1 end
    end
    local t = {}
    for k, v in pairs(n) do t[#t + 1] = k .. "=" .. v end
    table.sort(t)
    print("[Stadtbürger] Tagesablauf: " .. table.concat(t, " ") .. " | unterwegs=" .. unterw .. " ruhend=" .. ruhendZuletzt)
end
CreateLuaEvent(vorhandeneAnmelden, 3000, 1)
CreateLuaEvent(vorhandeneAnmelden, 120000, 0)
CreateLuaEvent(lagebericht, 90000, 1)
CreateLuaEvent(lagebericht, 600000, 0)

if fehlt > 0 then print(string.format("[Stadtbürger] %d Vorlagen noch nicht geladen – erst nach Worldserver-Neustart aktiv", fehlt)) end
print(string.format("[Stadtbürger] %d Bürger geladen, KI %s", n, (KI.url and KI.model) and "an" or "aus"))
