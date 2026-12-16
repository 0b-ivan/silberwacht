-- Verriegelte Häuser während der Stadtbelagerung (SW 17.11.2026)
-- Sobald Späher ein Heer melden (Vorwarnung von mod-city-siege), schließen die Bewohner nach und nach ihre Häuser ab;
-- spätestens wenn die Alarmglocken läuten (5 min vor Beginn) ist jedes unbeteiligte Gebäude zu. Vor jeden Eingang kommt
-- eine geschlossene Tür im Stil der Stadt (Vorlagen 9520xxx, sql/world/2026-11-17-belagerung-tueren.sql), und wer
-- trotzdem drinnen ist oder hineingelangt, wird freundlich vor die Tür gesetzt. Offen bleiben die Gebäude am Weg des
-- Belagerungsheers bis zum Stadtanführer (Thronsaal), Durchgänge und offene Hallen.
-- Gebäude und Eingänge: extensions/Belagerung_Gebaeude.ext (tools/siege_doors/gebaeude.py aus vmaps + Navmesh).
-- Phase: extensions/SW_Belagerung.ext. Nach dem Ende der Belagerung verschwinden die Türen wieder.

local G = BELAGERUNG_GEBAEUDE
if not G or not SW_Belagerung then
    print("[Belagerung] Türen: Gebäudedaten oder SW_Belagerung fehlen – Skript inaktiv")
    return
end

local ZELLE = G.zelle or 0.5
local DAUER = (tonumber(GetConfigValue("CitySiege.EventDuration")) or 30) * 60
local LAGER = SW_BELAGERUNG_LAGER_SEK or 300

local KARTE = { sturmwind = 0, eisenschmiede = 0, unterstadt = 0, darnassus = 1, orgrimmar = 1, donnerfels = 1 }
local ZONE = { sturmwind = 1519, eisenschmiede = 1537, darnassus = 1657, orgrimmar = 1637, unterstadt = 1497, donnerfels = 1638 }
-- Türmodell je Stadt: Vorlage = basis + Größenstufe (Größe = Stufe/20, 4..24); breite = Modellbreite bei Größe 1,
-- mitte = Mitte der Tür auf der Breitenachse (Modellkoordinaten), achse = Breitenachse des Modells
local MODELL = {
    sturmwind     = { basis = 9520100, breite = 4.42, mitte = 2.10, achse = "y" },   -- Sturmwind-Holztür (Angel am Rand)
    eisenschmiede = { basis = 9520200, breite = 6.94, mitte = 0.00, achse = "x" },   -- Zwergen-Fallgitter
    darnassus     = { basis = 9520300, breite = 9.46, mitte = 0.36, achse = "y" },   -- Nachtelfen-Messingtor
    orgrimmar     = { basis = 9520400, breite = 7.28, mitte = -0.11, achse = "y" },  -- Orgrimmar-Tor
    donnerfels    = { basis = 9520400, breite = 7.28, mitte = -0.11, achse = "y" },
    unterstadt    = { basis = 9520500, breite = 7.00, mitte = -0.01, achse = "y" },  -- schmiedeeiserne Tür
}

local RAUS = {
    "Die Tür ist verriegelt. Drinnen ruft jemand: \"Wir machen nicht auf, bis die Belagerung vorbei ist!\"",
    "Verriegelt. Durch die Ritzen hört Ihr gedämpfte Stimmen – hier kommt niemand mehr hinein.",
    "Die Bewohner haben sich verbarrikadiert. Ihr steht wieder auf der Straße.",
}
local HINAUS = "Die Bewohner schieben Euch zur Tür hinaus und verriegeln sie hinter Euch: \"Kommt wieder, wenn die Belagerung vorbei ist!\""

-- Zeilenindex: Stadt -> Rasterzeile -> { {gebäude, x von, x bis, z min, z max}, ... }
local ZEILEN = {}
for key, liste in pairs(G) do
    if type(liste) == "table" then
        local z = {}
        for bi, geb in ipairs(liste) do
            for iy, laeufe in pairs(geb.r) do
                local zeile = z[iy]
                if not zeile then zeile = {}; z[iy] = zeile end
                for _, l in ipairs(laeufe) do zeile[#zeile + 1] = { bi, l[1], l[2], l[3], l[4] } end
            end
        end
        ZEILEN[key] = z
    end
end

local ZU = {}   -- Stadt -> { beginn, zeit[bi] = Schließzeit, zu[bi] = true, tueren[bi] = { {guid, x, y, z, o, entry} } }

local function zufall(t) return t[math.random(#t)] end

local function drinnen(key, zustand, x, y, z)
    local zeile = ZEILEN[key] and ZEILEN[key][math.floor(y / ZELLE)]
    if not zeile then return nil end
    local ix = math.floor(x / ZELLE)
    for _, e in ipairs(zeile) do
        if zustand.zu[e[1]] and ix >= e[2] and ix <= e[3] and z >= e[4] and z <= e[5] then return e[1] end
    end
    return nil
end

-- Türen für einen Eingang (breite Eingänge: mehrere Flügel nebeneinander)
local function tuerPlan(key, t)
    local m = MODELL[key]
    local x, y, z, phi, w = t[1], t[2], t[3], t[4], t[5]
    local ax, ay = -math.sin(phi), math.cos(phi)            -- Achse quer zum Eingang
    local maxW = m.breite * 1.2
    local n = math.max(1, math.ceil((w + 0.3) / maxW))
    local teil = w / n
    local stufe = math.max(4, math.min(24, math.floor((teil + 0.3) / m.breite * 20 + 0.999)))
    local s = stufe / 20
    local o = (m.achse == "y") and phi or (phi + math.pi / 2)
    if o < 0 then o = o + 2 * math.pi end
    local plan = {}
    for i = 1, n do
        local off = (i - 0.5) * teil - w / 2 - m.mitte * s   -- Mitte des Flügels minus Modell-Mitte
        plan[#plan + 1] = { m.basis + stufe, x + ax * off, y + ay * off, z - 0.15, o }
    end
    return plan
end

-- Beschwörer: irgendeine Kreatur auf der Stadtkarte (Türen sind dann nicht an einen Spieler gebunden und
-- verschwinden nach ihrer Lebenszeit von selbst)
local function beschwoerer(key)
    for _, p in ipairs(GetPlayersInWorld() or {}) do
        if p:GetMapId() == KARTE[key] and p:GetZoneId() == ZONE[key] then
            for _, c in ipairs(p:GetCreaturesInRange(200) or {}) do
                if c:IsAlive() and c:IsInWorld() then return c end
            end
        end
    end
    return nil
end

-- Türen leben kurz (LEBEN s) und werden in Spielernähe laufend erneuert: Türen in gerade nicht geladenen Teilen der
-- Karte lassen sich nicht zuverlässig wiederfinden (Test 17.11.: 13 von 59 blieben nach dem Ende stehen). So
-- verschwinden nach dem Ende alle Türen spätestens nach LEBEN Sekunden von selbst, auch nach einem Skript-Neuladen.
local LEBEN, ERNEUERN, NAH = 75, 60, 250

local function setzen(key, zustand, bi)
    local liste = {}
    for _, t in ipairs(G[key][bi].t) do
        for _, p in ipairs(tuerPlan(key, t)) do liste[#liste + 1] = { plan = p, bis = 0 } end
    end
    zustand.tueren[bi] = liste
end

local function erneuern(key, zustand)
    local pos = {}
    for _, p in ipairs(GetPlayersInWorld() or {}) do
        if p:GetMapId() == KARTE[key] and p:GetZoneId() == ZONE[key] then pos[#pos + 1] = { p:GetX(), p:GetY() } end
    end
    if #pos == 0 then return end
    local jetzt = os.time()
    local quelle
    for _, liste in pairs(zustand.tueren) do
        for _, e in ipairs(liste) do
            if jetzt >= e.bis - (LEBEN - ERNEUERN) then
                local p = e.plan
                local nah = false
                for _, q in ipairs(pos) do
                    if math.abs(q[1] - p[2]) < NAH and math.abs(q[2] - p[3]) < NAH then nah = true; break end
                end
                if nah then
                    quelle = quelle or beschwoerer(key)
                    if not quelle then return end
                    local go = quelle:SummonGameObject(p[1], p[2], p[3], p[4], p[5], LEBEN)
                    if go then
                        pcall(function() go:SetGoState(1) end)          -- geschlossen
                        e.guid, e.bis = go:GetGUID(), jetzt + LEBEN
                    end
                end
            end
        end
    end
end

local function oeffnen(key, zustand)
    local map = GetMapById(KARTE[key], 0)
    local n, rest = 0, 0
    for _, liste in pairs(zustand.tueren) do
        for _, e in ipairs(liste) do
            local go = e.guid and map and map:GetWorldObject(e.guid)
            if go then go:RemoveFromWorld(false); n = n + 1 elseif e.bis > os.time() then rest = rest + 1 end
        end
    end
    print(string.format("[Belagerung] %s: Türen wieder offen (%d entfernt, %d verfallen von selbst)", key, n, rest))
end

local function rauswerfen(key, zustand, p, bi, gerade)
    local geb = G[key][bi]
    local best, bd
    for _, t in ipairs(geb.t) do
        local d = (t[1] - p:GetX()) ^ 2 + (t[2] - p:GetY()) ^ 2
        if not bd or d < bd then best, bd = t, d end
    end
    if not best then return end
    local nx, ny = math.cos(best[4]), math.sin(best[4])
    p:NearTeleport(best[1] + nx * 3.0, best[2] + ny * 3.0, best[3] + 0.6, best[4])
    p:SendBroadcastMessage("|cffffcc00" .. (gerade and HINAUS or zufall(RAUS)) .. "|r")
end

local function takt()
    local lage = SW_Belagerung()
    local jetzt = os.time()
    for key in pairs(MODELL) do
        local b = lage[key]
        local zustand = ZU[key]
        if b and G[key] then
            if not zustand or zustand.start ~= b.beginn then
                if zustand then oeffnen(key, zustand) end
                -- Schließzeiten: verteilt bis zum Glockenläuten, bei Belagerung ohne Vorwarnung binnen 20 s
                local bis = (b.rest and b.rest > LAGER + 20) and (b.beginn - LAGER) or (jetzt + 20)
                zustand = { start = b.beginn, ende = (b.rest and (b.beginn + DAUER)) or b.ende, zeit = {}, zu = {}, tueren = {}, geprueft = jetzt }
                for bi in ipairs(G[key]) do zustand.zeit[bi] = jetzt + math.random(5, math.max(6, bis - jetzt)) end
                ZU[key] = zustand
                print(string.format("[Belagerung] %s: %d Gebäude werden verriegelt (bis %s)", key, #G[key], os.date("%H:%M:%S", bis)))
            end
            -- fällige Gebäude schließen
            local neu = false
            for bi, t in pairs(zustand.zeit) do
                if not zustand.zu[bi] and jetzt >= t then
                    zustand.zu[bi] = true
                    zustand.frisch = zustand.frisch or {}
                    zustand.frisch[bi] = jetzt
                    setzen(key, zustand, bi)
                    neu = true
                end
            end
            if not zustand.gemeldet then
                local n, t = 0, 0
                for _ in pairs(zustand.zu) do n = n + 1 end
                if n == #G[key] then
                    for _, l in pairs(zustand.tueren) do t = t + #l end
                    zustand.gemeldet = true
                    print(string.format("[Belagerung] %s: alle %d Gebäude verriegelt, %d Türen", key, n, t))
                end
            end
            -- Spieler (keine Bots, kein GM-Modus) aus verriegelten Häusern hinaus
            -- SW-444: nur echte Spieler statt aller ~1 200 Charaktere (jede Sekunde während der Belagerung)
            for _, p in ipairs(SW_EchteSpieler and SW_EchteSpieler() or GetPlayersInWorld() or {}) do
                if p:GetZoneId() == ZONE[key] and p:IsAlive() and not p:IsGM() and not (SW_IsBot and SW_IsBot(p)) then
                    local bi = drinnen(key, zustand, p:GetX(), p:GetY(), p:GetZ())
                    if bi then rauswerfen(key, zustand, p, bi, zustand.frisch and zustand.frisch[bi] and jetzt - zustand.frisch[bi] < 10) end
                end
            end
            if neu or jetzt - zustand.geprueft >= 5 then
                zustand.geprueft = jetzt
                erneuern(key, zustand)
            end
        elseif zustand then
            oeffnen(key, zustand)
            ZU[key] = nil
        end
    end
end

CreateLuaEvent(takt, 1000, 0)

-- GM-Hilfe: .tueren  -> Stand je Stadt
RegisterPlayerEvent(42, function(_, player, cmd)
    if cmd ~= "tueren" or player:GetGMRank() < 2 then return end
    for key, liste in pairs(G) do
        if type(liste) == "table" then
            local z = ZU[key]
            local n, t = 0, 0
            if z then
                for _ in pairs(z.zu) do n = n + 1 end
                for _, l in pairs(z.tueren) do t = t + #l end
            end
            player:SendBroadcastMessage(string.format("%s: %d Gebäude, %s", key, #liste, z and (n .. " zu, " .. t .. " Türen") or "offen"))
        end
    end
    return false
end)

local n = 0
for _, liste in pairs(G) do if type(liste) == "table" then n = n + #liste end end
print(string.format("[Belagerung] Türen: %d Gebäude in %d Städten bereit", n, (function() local c = 0; for k, v in pairs(G) do if type(v) == "table" then c = c + 1 end end; return c end)()))
