-- Belagerungsalarm (SW 17.11.2026)
-- Die letzten 5 Minuten vor einer Stadtbelagerung (mod-city-siege, Vorwarnung aus Patch 0007) läuten in der
-- bedrohten Stadt die Alarmglocken, je Stadt eigene Klänge: Sturmwind Kathedralenglocke und Signalhörner,
-- Eisenschmiede Zwergenhörner, Darnassus Mondglocken, Orgrimmar Kriegshörner und Trommeln, Unterstadt die
-- schiefe Glocke von Lordaeron, Donnerfels Stammestrommeln und das Horn von Echeyakee.
-- Zu hören für alle Spieler in der Stadt (2D-Klang, überall gleich laut). Phase aus extensions/SW_Belagerung.ext.
--
-- Ablauf (Sekunden bis Belagerungsbeginn): 300–270 Sturmläuten, danach zu jeder vollen Minute 20 s Läuten,
-- ab 30 s Dauerläuten bis zum Beginn; zum Beginn (Ansprache) ein letzter Hornstoß.
-- Test: .citysiege start Stormwind  (Glocken ab 5 min vor Beginn; CitySiege.Warning.Minutes in der Konfig)

-- Klang-IDs aus SoundEntries.dbc (3.3.5), nur Einmal-Klänge (keine Schleifen, Flag 0x200)
local GLOCKEN = {
    sturmwind     = { glocke = { 6594 },        horn = { 15881, 8456 },  selten = { 15789 },
                      text = "Die Glocken der Kathedrale läuten Sturm über Sturmwind!" },
    eisenschmiede = { glocke = { 7234 },        horn = { 7234, 15881 },  selten = { 6594 },
                      text = "Zwergenhörner dröhnen durch die Hallen von Eisenschmiede!" },
    darnassus     = { glocke = { 6674 },        horn = { 8456 },         selten = { 10843 },
                      text = "Die Mondglocken von Darnassus läuten Alarm!" },
    exodar        = { glocke = { 6674 },        horn = { 8456 },         selten = {},
                      text = "Alarmklänge hallen durch die Exodar!" },
    orgrimmar     = { glocke = { 11773 },       horn = { 15880, 6595 },  selten = { 8457 },
                      text = "Kriegshörner und Trommeln dröhnen durch Orgrimmar!" },
    unterstadt    = { glocke = { 4225 },        horn = { 6595 },         selten = { 4225 },
                      text = "Die schiefe Glocke von Lordaeron schlägt Alarm über Unterstadt!" },
    donnerfels    = { glocke = { 6675 },        horn = { 6423 },         selten = { 11773 },
                      text = "Die Trommeln von Donnerfels rufen die Stämme zusammen!" },
    silbermond    = { glocke = { 6595 },        horn = { 8457 },         selten = {},
                      text = "Alarmglocken läuten in Silbermond!" },
}
-- Zonen der Städte (wer die Glocken hört)
local ZONE = { [1519] = "sturmwind", [1537] = "eisenschmiede", [1657] = "darnassus", [3557] = "exodar",
    [1637] = "orgrimmar", [1497] = "unterstadt", [1638] = "donnerfels", [3487] = "silbermond" }

local LAGER = SW_BELAGERUNG_LAGER_SEK or 300
local STAND = {}   -- Stadt -> { rest = zuletzt bearbeitete Sekunde, beginn = Belagerungsbeginn, angesagt, schluss }

local function zufall(t) return t[math.random(#t)] end

-- Was in dieser Sekunde (Rest bis Beginn) erklingt: "glocke", "horn" oder nil
local function klang(rest)
    if rest > LAGER or rest < 0 then return nil end
    local q = (LAGER - rest) % 60                 -- Sekunde in der laufenden Minute (0 = 5:00, 4:00, …)
    local sturm = rest <= 30 or (LAGER - rest) < 30   -- Anfang und Schluss: Sturmläuten
    if not sturm and q >= 20 then return nil end       -- sonst 20 s Läuten zu jeder vollen Minute
    if q % 10 == 0 then return "horn" end              -- alle 10 s ein Hornstoß, dazwischen jede 2. Sekunde die Glocke
    return (q % 2 == 0) and "glocke" or nil
end

local function spielerInStadt(key)
    local out = {}
    -- SW-444: nur echte Spieler durchgehen statt aller ~1 200 Charaktere (läuft während der Belagerung jede Sekunde)
    for _, p in ipairs(SW_EchteSpieler and SW_EchteSpieler() or GetPlayersInWorld() or {}) do
        if ZONE[p:GetZoneId()] == key and not (SW_IsBot and SW_IsBot(p)) then out[#out + 1] = p end
    end
    return out
end

local function abspielen(key, art, spieler)
    local g = GLOCKEN[key]
    if not g then return end
    local id
    if art == "horn" then
        id = (#g.selten > 0 and math.random(100) <= 15) and zufall(g.selten) or zufall(g.horn)
    else
        id = zufall(g.glocke)
    end
    for _, p in ipairs(spieler) do p:PlayDirectSound(id, p) end
end

local function takt()
    local lage = SW_Belagerung and SW_Belagerung() or {}
    local jetzt = os.time()
    for key, b in pairs(lage) do
        local s = STAND[key]
        if not s or s.beginn ~= b.beginn then
            s = { beginn = b.beginn }
            STAND[key] = s
        end
        if b.rest and b.rest <= LAGER then
            local spieler = spielerInStadt(key)
            if not s.angesagt then
                s.angesagt = true
                local g = GLOCKEN[key]
                for _, p in ipairs(spieler) do
                    p:SendBroadcastMessage("|cffff8000" .. (g and g.text or "Alarmglocken läuten!") .. "|r")
                end
            end
            -- jede seit dem letzten Takt vergangene Sekunde nachholen (Takt läuft nicht exakt sekündlich)
            local von = s.rest and math.min(s.rest - 1, b.rest + 3) or math.min(LAGER, b.rest)
            for r = von, b.rest, -1 do
                local art = klang(r)
                if art and #spieler > 0 then abspielen(key, art, spieler) end
            end
            s.rest = b.rest
        elseif b.phase == "ansprache" and not s.schluss and s.angesagt then
            s.schluss = true                         -- Beginn: ein letzter Hornstoß
            abspielen(key, "horn", spielerInStadt(key))
        end
    end
    for key, s in pairs(STAND) do
        if not lage[key] and jetzt - (s.beginn or 0) > 60 then STAND[key] = nil end
    end
end

CreateLuaEvent(takt, 1000, 0)
print("[Belagerungsalarm] Alarmglocken bereit")
