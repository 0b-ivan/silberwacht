--
-- Silberwacht Szenen-Editor, Stufen E0 (SW-516) + E1a (SW-523), Epic SW-515 – Client-Seite. Server: lua_scripts/SW_Editor.lua.
-- /editor (oder /szene) schaltet den Editor-Modus um: normale Oberfläche aus, Editor-Oberfläche an, die Spielfigur
-- wird zur unsichtbaren Drohne (fliegt, unverwundbar, wird nicht beachtet). Objekte aus dem Katalog setzen,
-- verschieben (relativ zur Blickrichtung), drehen, skalieren, löschen.
-- Bewegen wie in einem Editor: W/S bildschirm-hoch/-runter, A/D seitlich, Q/E Ansicht drehen, Leertaste hoch, X runter.
-- Setzen (Wunsch des Users 6.12.): Objekt im Katalog anklicken – es hängt als Vorschau unter der Drohne und fährt mit.
-- Mit unserer DLL (SW_MausBoden, SW-526) folgt die Vorschau dem Mauszeiger: Linksklick setzt ab, Rechtsklick nimmt sie weg.
-- Ohne DLL hängt sie unter der Drohne (F setzt ab) oder wird per Zielkreis gesetzt (G).
-- R / Umschalt+R oder Strg+Mausrad drehen, Umschalt+Mausrad Größe, Esc nimmt die Vorschau weg.
-- Esc der Reihe nach: Vorschau weg, Auswahl aufheben, Editor beenden.
-- E1a: Szenen (speichern sich selbst, Versionen), Rückgängig/Wiederholen, Duplizieren, Zahlenfelder, Raster, Zufall.
-- Tastenkürzel im Editor: Entf löschen, Strg+Z rückgängig, Strg+Y wiederholen, Strg+D duplizieren.
--
local PREFIX = "SWE"
local E = { an = false, teile = {}, auswahl = nil, katalog = {}, katWahl = nil, katSeite = 0, schritt = 1, winkel = 15,
            tempo = 3, szenen = {}, versionen = {}, rasterM = 0, rasterGrad = 0 }
SWEditorDB = SWEditorDB or {}

-- Katalog (E1b SW-524): Kategorien vom Server (KAT, nach Modellpfad), dazu Favoriten und „zuletzt benutzt“ (SavedVariables)
local KATEGORIEN = { { "fav", "Favoriten" }, { "zuletzt", "Zuletzt" }, { "Lager", "Lager" }, { "Feuer", "Feuer/Licht" },
                     { "Natur", "Natur" }, { "Gebaeude", "Gebäude" }, { "Deko", "Deko" }, { "Effekte", "Effekte" },
                     { "Einheiten", "Einheiten" } }
-- Einheiten (Darsteller, E2 SW-518) führt der Client mit negativer Nummer: -entry = creature_template.entry
-- Haltungen (Emote-Zustand) und Fraktionen für Darsteller
local HALTUNGEN = { { 0, "keine" }, { 173, "Arbeiten" }, { 233, "Bergbau" }, { 234, "Holz hacken" }, { 69, "Hantieren" },
                    { 68, "Knien" }, { 418, "Kochen" }, { 379, "Angeln" }, { 333, "Wache (Waffe bereit)" }, { 10, "Tanzen" },
                    { 12, "Schlafen" }, { 65, "Tot" }, { 64, "Betäubt" } }
local FRAKTIONEN = { [0] = "Kulisse (friedlich)", "wie Vorlage", "Horde", "Allianz", "feindlich" }
local STERN = "|TInterface\\TargetingFrame\\UI-RaidTargetingIcon_1:12|t "
E.modelle = {}
local function db()
    SWEditorDB = SWEditorDB or {}
    SWEditorDB.fav = SWEditorDB.fav or {}
    SWEditorDB.zuletzt = SWEditorDB.zuletzt or {}
    return SWEditorDB
end
local function istFav(entry)
    for _, k in ipairs(db().fav) do if k[1] == entry then return true end end
end

local function senden(text)
    SendAddonMessage(PREFIX, text, "WHISPER", UnitName("player"))
end

local function meldung(text, rot)
    if E.status then
        E.status:SetText(text or "")
        if rot then E.status:SetTextColor(1, 0.3, 0.3) else E.status:SetTextColor(1, 0.82, 0) end
    end
end

-- ------------------------------------------------------------------ Bausteine
local BACKDROP = { bgFile = "Interface\\Tooltips\\UI-Tooltip-Background", edgeFile = "Interface\\Tooltips\\UI-Tooltip-Border",
                   tile = true, tileSize = 16, edgeSize = 14, insets = { left = 3, right = 3, top = 3, bottom = 3 } }

local function tafel(parent, titel)
    local f = CreateFrame("Frame", nil, parent)
    f:SetBackdrop(BACKDROP)
    f:SetBackdropColor(0.05, 0.05, 0.08, 0.88)
    f:SetBackdropBorderColor(0.55, 0.5, 0.35, 1)
    f:EnableMouse(true)
    if titel then
        local t = f:CreateFontString(nil, "OVERLAY", "GameFontNormal")
        t:SetPoint("TOPLEFT", 10, -8)
        t:SetText(titel)
        f.titel = t
    end
    return f
end

-- Zielkreis-Knopf: wirft Zauber 30012 „Bewegen“ (Bodenziel, Kreis folgt der Maus). Zauber darf ein Addon nur über einen
-- geschützten Knopf auslösen (Mausklick oder Taste); vorher (PreClick) erfährt der Server, was am Zielpunkt geschehen soll.
local ZIELZAUBER = 30012
local function zielKnopf(parent, text, breite, name, vorher)
    local b = CreateFrame("Button", name, parent, "SecureActionButtonTemplate,UIPanelButtonTemplate")
    b:SetWidth(breite or 80)
    b:SetHeight(22)
    b:SetText(text)
    b:SetAttribute("type", "spell")
    b:SetAttribute("spell", (GetSpellInfo(ZIELZAUBER)))
    b:SetScript("PreClick", function()
        local nachricht = vorher()
        SendAddonMessage("SWE", nachricht or "ZIEL -", "WHISPER", UnitName("player"))
        E.zielAktiv = nachricht ~= nil
    end)
    return b
end

local function knopf(parent, text, breite, wenn, name)
    local b = CreateFrame("Button", name, parent, "UIPanelButtonTemplate")
    b:SetWidth(breite or 80)
    b:SetHeight(22)
    b:SetText(text)
    b:SetScript("OnClick", wenn)
    return b
end

local function schrift(parent, vorlage)
    local s = parent:CreateFontString(nil, "OVERLAY", vorlage or "GameFontHighlightSmall")
    s:SetJustifyH("LEFT")
    return s
end

-- Listenzeile: anklickbar, hebt sich hervor
local function zeile(parent, breite)
    local b = CreateFrame("Button", nil, parent)
    b:SetWidth(breite)
    b:SetHeight(16)
    b:SetHighlightTexture("Interface\\QuestFrame\\UI-QuestTitleHighlight", "ADD")
    local mark = b:CreateTexture(nil, "BACKGROUND")
    mark:SetAllPoints()
    mark:SetTexture(0.9, 0.75, 0.2, 0.25)
    mark:Hide()
    b.mark = mark
    local s = schrift(b)
    s:SetPoint("LEFT", 4, 0)
    s:SetPoint("RIGHT", -4, 0)
    b.text = s
    return b
end

-- ------------------------------------------------------------------ Oberfläche
local root, katZeilen, szeneZeilen, prop, fenster
local flaecheZeigen, geistMelden -- vorwärts (Abschnitt Ablauf)

local function auswahlZeigen()
    local t = E.auswahl and E.teile[E.auswahl]
    if not t then
        prop.name:SetText("|cff888888Nichts ausgewählt|r")
        prop.lage:SetText("Ein Teil in der Szenenliste anklicken\noder ein neues setzen.")
    elseif E.gruppe and #E.gruppe() > 1 then
        local g = E.gruppe()
        local cx, cy = 0, 0
        for _, id in ipairs(g) do cx, cy = cx + E.teile[id].x, cy + E.teile[id].y end
        prop.name:SetText(string.format("%d Teile ausgewählt", #g))
        prop.lage:SetText(string.format("Mitte x %.1f   y %.1f\nKnöpfe wirken auf alle, Drehen um die Mitte.\nZahlenfelder: nur #%d", cx / #g, cy / #g, E.auswahl))
    else
        prop.name:SetText(string.format("#%d  %s", E.auswahl, t.name))
        prop.lage:SetText(string.format("%s %d · Ebene %d%s\nx %.1f   y %.1f   z %.1f\nDrehung %d°   Größe %.2f",
            t.art == 1 and "Einheit" or "Objekt", t.entry, t.ebene or 1,
            E.ebeneFest(t.ebene) and " (gesperrt)" or "", t.x, t.y, t.z, t.grad, t.scale))
    end
    if E.darstellerZeigen then E.darstellerZeigen() end
    if prop.felder then
        local werte = t and { string.format("%.2f", t.x), string.format("%.2f", t.y), tostring(t.grad), string.format("%.2f", t.scale) } or { "", "", "", "" }
        for i, f in ipairs(prop.felder) do
            if not f:HasFocus() then f:SetText(werte[i]) end
        end
    end
end

-- Ebenen (E1c, SW-525): 1–5 je Szene, ausblenden/sperren; E.ebAus/E.ebFest Bitmasken vom Server
local EBENEN = 5
E.ebAus, E.ebFest, E.ebAkt = E.ebAus or 0, E.ebFest or 0, E.ebAkt or 1
local function ebeneBit(maske, e) return math.floor((maske or 0) / 2 ^ ((e or 1) - 1)) % 2 == 1 end
function E.ebeneAus(e) return ebeneBit(E.ebAus, e) end
function E.ebeneFest(e) return ebeneBit(E.ebFest, e) end
local ebenenKnoepfe = {}

local function szeneZeigen()
    local ids = {}
    for id in pairs(E.teile) do ids[#ids + 1] = id end
    table.sort(ids, function(a, b) return a > b end) -- neueste oben
    local mehr = E.mehr or {}
    for i, z in ipairs(szeneZeilen) do
        local id = ids[i]
        if id then
            z.id = id
            local t = E.teile[id]
            local eb = t.ebene or 1
            local farbe = E.ebeneAus(eb) and "|cff777777" or (E.ebeneFest(eb) and "|cffff9070" or "")
            if farbe == "" and t.art == 1 then farbe = "|cff88ccff" end -- Darsteller
            z.text:SetText(string.format("%s#%d  %s|r  |cff9999bb%d|r", farbe, id, t.name, eb))
            if id == E.auswahl or mehr[id] then z.mark:Show() else z.mark:Hide() end
            z.mark:SetAlpha(id == E.auswahl and 1 or 0.6)
            z:Show()
        else
            z:Hide()
        end
    end
    local n = 0
    for id in pairs(mehr) do if E.teile[id] and id ~= E.auswahl then n = n + 1 end end
    root.szene.titel:SetText(n > 0 and string.format("Teile (%d) · %d ausgewählt", #ids, n + 1) or string.format("Teile (%d)", #ids))
    for e, b in ipairs(ebenenKnoepfe) do
        local text = tostring(e)
        if E.ebeneFest(e) then text = text .. "|cffff5050!|r" end
        b:SetText(E.ebeneAus(e) and ("|cff666666" .. text .. "|r") or text)
        if e == E.ebAkt then b:LockHighlight() else b:UnlockHighlight() end
    end
    if E.karteZeichnen then E.karteZeichnen() end
    auswahlZeigen()
end

local function katalogZeigen()
    local liste = E.katalog
    local proSeite = #katZeilen
    local gesamt = math.max(#liste, E.katGesamt or 0)
    local maxSeite = math.max(0, math.ceil(gesamt / proSeite) - 1)
    if E.katSeite > maxSeite then E.katSeite = maxSeite end
    -- Kategorie seitenweise vom Server nachladen
    if (E.katSeite + 1) * proSeite > #liste and gesamt > #liste and E.katArt and not E.katLaedt then
        E.katLaedt = true
        senden("KAT " .. E.katArt .. " " .. #liste)
    end
    for i, z in ipairs(katZeilen) do
        local k = liste[E.katSeite * proSeite + i]
        if k then
            z.entry, z.name = k[1], k[2]
            z.text:SetText((istFav(k[1]) and STERN or "") .. k[2] .. "  |cff888888" .. k[1] .. "|r")
            if k[1] == E.katWahl then z.mark:Show() else z.mark:Hide() end
            z:Show()
        else
            z:Hide()
        end
    end
    local name = ""
    for _, k in ipairs(KATEGORIEN) do
        if root.kat.reiter[k[1]] then
            if k[1] == E.katQuelle then root.kat.reiter[k[1]]:LockHighlight(); name = k[2] else root.kat.reiter[k[1]]:UnlockHighlight() end
        end
    end
    if E.katQuelle == "suche" then name = "Suche" end
    if E.katQuelle == "Einheiten" and gesamt == 0 then name = "Einheiten – Suchwort oben eingeben" end
    if gesamt == 0 then
        root.kat.seite:SetText(name .. (E.katLaedt and " – lädt …" or E.katQuelle == "fav" and " – Rechtsklick auf eine Zeile merkt sie"
            or " – leer"))
    else
        root.kat.seite:SetText(string.format("%s  %d / %d  (%d)%s", name, E.katSeite + 1, maxSeite + 1, gesamt,
            E.katLaedt and " …" or ""))
    end
end

-- Kategorie zeigen: fav/zuletzt aus den gespeicherten Listen, sonst vom Server
function E.kategorie(art)
    E.katQuelle, E.katSeite, E.katLaedt = art, 0, false
    if art == "fav" or art == "zuletzt" then
        E.katArt, E.katGesamt = nil, nil
        E.katalog = {}
        for _, k in ipairs(db()[art]) do E.katalog[#E.katalog + 1] = { k[1], k[2] } end
    elseif art == "Einheiten" then -- über 20 000 Vorlagen: nur per Suche (Suchfeld oben)
        E.katArt, E.katGesamt = nil, nil
        E.katalog = E.einheiten or {}
        if #E.katalog == 0 then meldung("Einheiten: Suchwort oben eingeben, z. B. Wache, Bauer, Ork, Grunzer.") end
    else
        E.katArt, E.katGesamt, E.katalog = art, nil, {}
        E.katLaedt = true
        E.suchErgebnis = {}
        senden("KAT " .. art .. " 0")
    end
    if root then katalogZeigen() end
end

function E.favUmschalten(entry, name)
    local f = db().fav
    for i, k in ipairs(f) do
        if k[1] == entry then
            table.remove(f, i)
            if E.katQuelle == "fav" then E.kategorie("fav") else katalogZeigen() end
            return meldung(name .. " aus den Favoriten genommen.")
        end
    end
    table.insert(f, { entry, name })
    katalogZeigen()
    meldung(name .. " gemerkt (Favoriten).")
end

local function zuletztMerken(entry, name)
    if not (entry and name) then return end
    local z = db().zuletzt
    for i = #z, 1, -1 do if z[i][1] == entry then table.remove(z, i) end end
    table.insert(z, 1, { entry, name })
    while #z > 40 do table.remove(z) end
end

-- 3D-Vorschau (Modellpfad per KMOD vom Server). Das Model-Fenster des Spiels verwirft Modelle, die es versteckt bekommt, und
-- übernimmt Lage/Drehung erst nach dem Laden – darum setzt OnUpdate das Modell, sobald das Fenster sichtbar ist, und zieht
-- die Lage noch ein paar Bilder lang nach. Zeigt das überfahrene Objekt, sonst das gewählte; Mausrad zoomt, Ziehen dreht.
local vorschau, vorschauMerken
local function vorschauSetzen()
    if vorschau then vorschau.gesetzt = nil end
end
local function vorschauAuf(entry, name)
    local v = vorschau
    if not v then return end
    if not entry then return v:Hide() end
    if v.entry ~= entry then v.gesetzt = nil end
    v.entry = entry
    v.name:SetText(name or "")
    if E.modelle[entry] == nil and not v.gefragt[entry] then
        v.gefragt[entry] = true
        senden("KMOD " .. entry)
    end
    v:Show()
end
function E.vorschauZeigen(zeile)
    if zeile.entry then vorschauAuf(zeile.entry, zeile.name) end
end
function E.vorschauWeg()
    vorschauAuf(E.katWahl, E.katWahlName)
end
local GROSS_MODELL = 6 -- Hüllradius in Metern, ab dem die 3D-Vorschau nur einen Hinweis zeigt
local function vorschauTakt(v, el)
    local pfad = E.modelle[v.entry]
    if pfad == nil then
        v.hinweis:SetText("lädt …"); v.modell:Hide(); v.tipp:Hide(); return
    elseif pfad == "-" then
        v.hinweis:SetText("Kein 3D-Bild\n(Gebäudemodell)"); v.modell:Hide(); v.tipp:Hide(); return
    elseif pfad == "FIGUR" then -- Figuren mit Ausrüstung zeigt das Vorschaufenster nur weiß (3.3.5, 6.12. geprüft)
        v.hinweis:SetText("Figur mit Ausrüstung\n\nAnklicken – sie steht dann\nfertig angezogen an der Maus."); v.modell:Hide(); v.tipp:Hide(); return
    elseif E.masse and E.masse[v.entry] and E.masse[v.entry][1] >= GROSS_MODELL then
        -- Das Vorschaufenster kann sehr große Modelle nicht verlässlich einpassen (6.12. ausgemessen): lieber ein Hinweis
        v.hinweis:SetText("Großes Modell\n\nAnklicken – die Vorschau\nhängt dann in voller Größe\nan der Maus."); v.modell:Hide(); v.tipp:Hide(); return
    end
    v.hinweis:SetText("")
    v.modell:Show(); v.tipp:Show()
    if pfad == "KREATUR" then pfad = "KREATUR" .. v.entry end -- je Einheit neu setzen
    if v.gesetzt ~= pfad then
        v.modell:ClearModel()
        if pfad:find("^KREATUR") then v.modell:SetCreature(-v.entry) else v.modell:SetModel(pfad) end
        local gemerkt = db().vorschau and db().vorschau[v.entry]
        v.gesetzt, v.nach = pfad, 10
        v.zoom, v.hoch = gemerkt and gemerkt[1] or 0, gemerkt and gemerkt[2] or 0
    end
    if v.zieht then
        local x, y = GetCursorPosition()
        if IsShiftKeyDown() then -- Umschalt+Ziehen: Modell hoch/runter (in Fensterhöhen), wird je Modell gemerkt
            v.hoch = math.max(-2, math.min(2, v.hoch + (y - v.ziehtY) / (v:GetHeight() * v:GetEffectiveScale())))
            v.nach = 2
            vorschauMerken(v)
        else
            v.drehung = (v.drehung + (x - v.zieht) * 0.012) % (2 * math.pi)
        end
        v.zieht, v.ziehtY = x, y
    else
        v.drehung = (v.drehung + el * 0.6) % (2 * math.pi)
    end
    if v.nach > 0 then
        v.nach = v.nach - 1
        -- PlayerModel-Kamera, 6.12. über die Agentenbrücke ausgemessen (Fenster 204×202, Kiste/Schädel/Zelt):
        -- Bei Lage 0 zielt sie auf die Mitte des Modells; je d Meter Abstand (x = −d) sind 1,81 + 0,35·d Meter Höhe im Bild.
        -- Kleine Modelle sinken mit dem Abstand (0,318 m je m), große (Radius ≥ 9 m) nicht; dazwischen überblendet.
        -- Ab ~40 m schneidet das Fenster ab, darum höchstens 36 m – sehr große Modelle füllen das Bild dann mehr.
        -- Die Maße stimmen nicht bei jedem Modell: dann einmal mit Mausrad und Umschalt+Ziehen zurechtrücken – das merkt
        -- sich die Vorschau je Objekt (SWEditorDB.vorschau).
        local m = E.masse and E.masse[v.entry] or { 1, 0.5 }
        local R = m[1]
        local weg = math.max(-3, math.min(36, ((2.5 + v.zoom) * R - 1.81) / 0.35))
        local sicht = 1.81 + 0.35 * weg
        local klein = math.max(0, math.min(1, (9 - R) / 7.9))
        v.modell:SetPosition(-weg, 0, 0.09 + weg * (-0.318 * klein + 0.06 * (1 - klein)) + v.hoch * sicht)
        v.modell:SetLight(1, 0, 0, -0.707, -0.707, 0.7, 1, 1, 1, 0.8, 1, 1, 1)
    end
    v.modell:SetFacing(v.drehung)
end
vorschauMerken = function(v)
    local d = db()
    d.vorschau = d.vorschau or {}
    if math.abs(v.zoom) < 0.01 and math.abs(v.hoch) < 0.01 then d.vorschau[v.entry] = nil
    else d.vorschau[v.entry] = { v.zoom, v.hoch } end
end
local function vorschauZoom(d)
    if not (vorschau and vorschau.entry) then return end
    vorschau.zoom = math.max(-2, math.min(12, (vorschau.zoom or 0) - d * 0.3))
    vorschau.nach = 2
    vorschauMerken(vorschau)
end

-- Mehrfachauswahl (E1c, SW-525): E.auswahl ist das Hauptteil, E.mehr die übrigen (Strg-/Umschalt-Klick)
E.mehr = E.mehr or {}
local function gruppe()
    local g = {}
    if E.auswahl and E.teile[E.auswahl] then g[1] = E.auswahl end
    for id in pairs(E.mehr) do
        if E.teile[id] and id ~= E.auswahl then g[#g + 1] = id else E.mehr[id] = nil end
    end
    return g
end
E.gruppe = gruppe
local function gruppeSenden(g) -- in Stücken, damit keine Nachricht zu lang wird
    local stueck, erst = {}, true
    for i, id in ipairs(g) do
        stueck[#stueck + 1] = id
        if #stueck == 40 or i == #g then
            senden((erst and "MW " or "MW+ ") .. table.concat(stueck, ","))
            stueck, erst = {}, false
        end
    end
end
-- befehl für ein Teil (%d = Nummer); gruppenBefehl für mehrere (nil = wirkt nur auf das Hauptteil)
local function mitAuswahl(befehl, gruppenBefehl)
    local g = gruppe()
    if #g == 0 then return meldung("Erst ein Teil auswählen.", true) end
    if #g > 1 and gruppenBefehl then
        gruppeSenden(g)
        return senden(gruppenBefehl)
    end
    senden(befehl:format(g[1]))
end

-- Klick auf ein Teil (Liste oder Welt): Strg = dazu/ab, Umschalt = Bereich in der Liste, sonst nur dieses
local function szeneOrdnung()
    local ids = {}
    for id in pairs(E.teile) do ids[#ids + 1] = id end
    table.sort(ids, function(a, b) return a > b end) -- neueste oben
    return ids
end
function E.teilKlick(id)
    if IsControlKeyDown() then
        if id == E.auswahl then -- Hauptteil ab: ein anderes rückt nach
            E.auswahl = next(E.mehr)
            if E.auswahl then E.mehr[E.auswahl] = nil end
        elseif E.mehr[id] then
            E.mehr[id] = nil
        elseif E.auswahl then
            E.mehr[id] = true
        else
            E.auswahl = id
        end
    elseif IsShiftKeyDown() and E.auswahl and E.auswahl ~= id then
        local ids, a, b = szeneOrdnung()
        for i, x in ipairs(ids) do
            if x == E.auswahl then a = i end
            if x == id then b = i end
        end
        if a and b then
            for i = math.min(a, b), math.max(a, b) do
                if ids[i] ~= E.auswahl then E.mehr[ids[i]] = true end
            end
        end
    else
        E.auswahl, E.mehr = id, {}
    end
    szeneZeigen()
end
function E.auswahlLeeren()
    E.auswahl, E.mehr = nil, {}
    szeneZeigen()
end

local function oberflaecheBauen()
    root = CreateFrame("Frame", "SWEditorRoot", nil)
    root:SetAllPoints(WorldFrame)
    root:SetFrameStrata("HIGH")
    root:Hide()

    -- Fadenkreuz: die Drohne (unsichtbare Figur) steht in der Bildmitte
    local kreuz = root:CreateTexture(nil, "OVERLAY")
    kreuz:SetTexture("Interface\\Minimap\\Ping\\ping4")
    kreuz:SetBlendMode("ADD")
    kreuz:SetWidth(28)
    kreuz:SetHeight(28)
    kreuz:SetPoint("CENTER", 0, 0)

    -- Klickfläche über der Welt (braucht SW_MausBoden aus unserer DLL). Ablauf wie im Strategie-Editor (SW-527):
    --   Vorschau folgt der Maus → Klick fixiert die Stelle, die Maus dreht das Objekt → Klick setzt ab.
    --   Größe jederzeit mit +/− (auch Ziffernblock, Umschalt+Mausrad); ein gelber Hilfsring zeigt Lage, Richtung, Grad und Größe.
    --   Ohne Vorschau: Klick auf ein gesetztes Teil greift es (verschieben → drehen → fest). Rechtsklick = Schritt zurück.
    --   Mausrad-Klick + Ziehen: Ansicht drehen/kippen. Die Fläche liegt unter allen Tafeln.
    local flaeche = CreateFrame("Frame", "SWEditorFlaeche", root)
    flaeche:SetAllPoints(root)
    flaeche:SetFrameLevel(root:GetFrameLevel())
    flaeche:EnableMouse(true)
    flaeche:Hide()
    flaeche:SetScript("OnMouseDown", function(_, taste) E.mausRunter(taste) end)
    flaeche:SetScript("OnMouseUp", function(_, taste) E.mausHoch(taste) end)
    flaeche:SetScript("OnUpdate", function(_, el) E.mausTakt(el); E.ringTakt() end)
    flaeche:SetScript("OnHide", function() E.ansichtStop() end)
    root.flaeche = flaeche

    -- Werkzeugleiste
    local leiste = tafel(root)
    leiste:SetPoint("TOPLEFT", 0, 0)
    leiste:SetPoint("TOPRIGHT", 0, 0)
    leiste:SetHeight(38)
    local titel = leiste:CreateFontString(nil, "OVERLAY", "GameFontNormalLarge")
    titel:SetPoint("LEFT", 12, 0)
    titel:SetText("Szenen-Editor")
    local tl = schrift(leiste, "GameFontHighlight")
    tl:SetPoint("LEFT", titel, "RIGHT", 30, 0)
    tl:SetText("Tempo")
    local tMinus = knopf(leiste, "-", 24, function() E.tempo = math.max(1, E.tempo - 1); senden("TEMPO " .. E.tempo); root.tempo:SetText(E.tempo) end)
    tMinus:SetPoint("LEFT", tl, "RIGHT", 6, 0)
    root.tempo = schrift(leiste, "GameFontHighlight")
    root.tempo:SetPoint("LEFT", tMinus, "RIGHT", 6, 0)
    root.tempo:SetText(E.tempo)
    local tPlus = knopf(leiste, "+", 24, function() E.tempo = math.min(10, E.tempo + 1); senden("TEMPO " .. E.tempo); root.tempo:SetText(E.tempo) end)
    tPlus:SetPoint("LEFT", root.tempo, "RIGHT", 6, 0)
    local sicht = knopf(leiste, "Draufsicht", 90, function() E.draufsicht() end)
    sicht:SetPoint("LEFT", tPlus, "RIGHT", 24, 0)
    root.kamKnopf = knopf(leiste, "Kamera: frei", 110, function() E.kameraUmschalten() end)
    root.kamKnopf:SetPoint("LEFT", sicht, "RIGHT", 6, 0)
    root.karteKnopf = knopf(leiste, "Karte", 64, function() E.uebersichtUmschalten() end)
    root.karteKnopf:SetPoint("LEFT", root.kamKnopf, "RIGHT", 6, 0)
    local beenden = knopf(leiste, "Editor beenden", 120, function() E.ausschalten() end)
    beenden:SetPoint("RIGHT", -10, 0)
    local leer = knopf(leiste, "Alles weg", 90, function() senden("LEER") end)
    leer:SetPoint("RIGHT", beenden, "LEFT", -10, 0)
    root.vor = knopf(leiste, "Wiederholen", 100, function() senden("VOR") end, "SWEditorKnopfVor")
    root.vor:SetPoint("RIGHT", leer, "LEFT", -10, 0)
    root.rueck = knopf(leiste, "Rückgängig", 100, function() senden("RUECK") end, "SWEditorKnopfRueck")
    root.rueck:SetPoint("RIGHT", root.vor, "LEFT", -4, 0)
    root.szKnopf = knopf(leiste, "Szene: –", 190, function() E.fensterUmschalten() end)
    root.szKnopf:SetPoint("RIGHT", root.rueck, "LEFT", -10, 0)
    -- Statuszeile unter der Leiste über dem Spielbild (in der Leiste war kein Platz mehr, E1c)
    E.status = schrift(leiste, "GameFontNormal")
    E.status:SetPoint("TOP", leiste, "BOTTOM", 0, -10)
    E.status:SetWidth(560)
    E.status:SetJustifyH("CENTER")
    E.status:SetShadowOffset(1, -1)

    -- Katalog (links)
    local kat = tafel(root, "Katalog")
    root.kat = kat
    kat:SetPoint("TOPLEFT", leiste, "BOTTOMLEFT", 0, -4)
    kat:SetPoint("BOTTOMLEFT", 0, 150)
    kat:SetWidth(270)
    local such = CreateFrame("EditBox", "SWEditorSuche", kat, "InputBoxTemplate")
    such:SetWidth(160)
    such:SetHeight(20)
    such:SetPoint("TOPLEFT", 16, -30)
    such:SetAutoFocus(false)
    such:SetScript("OnEnterPressed", function(self) self:ClearFocus(); E.suchen(self:GetText()) end)
    such:SetScript("OnEscapePressed", function(self) self:ClearFocus() end)
    local sk = knopf(kat, "Suchen", 70, function() such:ClearFocus(); E.suchen(such:GetText()) end)
    sk:SetPoint("LEFT", such, "RIGHT", 8, 0)
    kat.reiter = {}
    for i, k in ipairs(KATEGORIEN) do
        local b = knopf(kat, k[2], 61, function() E.kategorie(k[1]) end)
        b:SetHeight(20)
        if b.SetNormalFontObject then
            b:SetNormalFontObject(GameFontNormalSmall); b:SetHighlightFontObject(GameFontHighlightSmall)
        end
        b:SetPoint("TOPLEFT", 9 + ((i - 1) % 4) * 62, -54 - math.floor((i - 1) / 4) * 21)
        kat.reiter[k[1]] = b
    end
    kat.seite = schrift(kat)
    kat.seite:SetPoint("TOPLEFT", 14, -125)
    kat.seite:SetPoint("RIGHT", -62, 0)
    local zur = knopf(kat, "<", 24, function() E.katSeite = math.max(0, E.katSeite - 1); katalogZeigen() end)
    zur:SetPoint("TOPRIGHT", -34, -119)
    local vor = knopf(kat, ">", 24, function() E.katSeite = E.katSeite + 1; katalogZeigen() end)
    vor:SetPoint("TOPRIGHT", -8, -119)
    katZeilen = {}
    for i = 1, 19 do
        local z = zeile(kat, 250)
        z:SetPoint("TOPLEFT", 10, -145 - (i - 1) * 17)
        z:RegisterForClicks("LeftButtonUp", "RightButtonUp")
        z:SetScript("OnClick", function(self, taste)
            if not self.entry then return end
            if taste == "RightButton" then return E.favUmschalten(self.entry, self.name) end
            E.katWahl, E.katWahlName = self.entry, self.name
            katalogZeigen()
            E.geistNeu()
        end)
        z:SetScript("OnEnter", function(self) E.vorschauZeigen(self) end)
        z:SetScript("OnLeave", function() E.vorschauWeg() end)
        z:EnableMouseWheel(true)
        z:SetScript("OnMouseWheel", function(_, d) vorschauZoom(d) end)
        katZeilen[i] = z
    end

    -- 3D-Vorschau rechts neben dem Katalog
    vorschau = tafel(root)
    vorschau:SetWidth(220)
    vorschau:SetHeight(250)
    vorschau:SetPoint("TOPLEFT", kat, "TOPRIGHT", 4, -100)
    vorschau:SetFrameStrata("DIALOG")
    vorschau:Hide()
    vorschau.gefragt, vorschau.drehung, vorschau.nach, vorschau.zoom, vorschau.hoch = {}, 0, 0, 0, 0
    E.vorschau = vorschau
    vorschau:EnableMouseWheel(true)
    vorschau:SetScript("OnMouseWheel", function(_, d) vorschauZoom(d) end)
    vorschau:SetScript("OnMouseDown", function(self) self.zieht, self.ziehtY = GetCursorPosition() end)
    vorschau:SetScript("OnMouseUp", function(self) self.zieht = nil end)
    vorschau:SetScript("OnShow", function(self) self.gesetzt = nil end)
    vorschau.modell = CreateFrame("PlayerModel", nil, vorschau) -- einfache „Model“-Fenster schauen ohne Modellkamera von oben
    vorschau.modell:SetPoint("TOPLEFT", 8, -8)
    vorschau.modell:SetPoint("BOTTOMRIGHT", -8, 40)
    vorschau.name = schrift(vorschau, "GameFontNormal")
    vorschau.name:SetPoint("BOTTOMLEFT", 10, 22)
    vorschau.name:SetPoint("RIGHT", -10, 0)
    local tipp = schrift(vorschau)
    vorschau.tipp = tipp
    tipp:SetPoint("BOTTOMLEFT", 10, 8)
    tipp:SetText("|cff888888Rad: Zoom · Ziehen: drehen · mit Umschalt: Höhe|r")
    vorschau.hinweis = schrift(vorschau, "GameFontNormal")
    vorschau.hinweis:SetPoint("CENTER", vorschau.modell, "CENTER")
    vorschau.hinweis:SetJustifyH("CENTER")
    vorschau:SetScript("OnUpdate", vorschauTakt)
    local maus = zielKnopf(kat, "Mit der Maus setzen (G)", 170, "SWEditorKnopfMaus", function()
        if not E.geist then
            meldung("Erst ein Objekt im Katalog anklicken, dann G und auf den Boden klicken.", true)
            return nil
        end
        if E.geist.nr == 0 then E.wartetAufNeues = true end
        meldung("Auf den Boden klicken, wo es stehen soll (Rechtsklick/Esc bricht ab).")
        return "ZIEL GEIST"
    end)
    maus:SetPoint("BOTTOM", 0, 58)
    root.maus = maus
    local setzen = knopf(kat, "Absetzen (F)", 170, function() E.absetzen() end, "SWEditorKnopfAbsetzen")
    setzen:SetPoint("BOTTOM", 0, 34)
    local weg = knopf(kat, "Vorschau weg (Esc)", 170, function() E.geistWeg() end)
    weg:SetPoint("BOTTOM", 0, 10)

    -- Eigenschaften (rechts)
    prop = tafel(root, "Eigenschaften")
    root.prop = prop
    prop:SetPoint("TOPRIGHT", leiste, "BOTTOMRIGHT", 0, -4)
    prop:SetPoint("BOTTOMRIGHT", 0, 150)
    prop:SetWidth(270)
    prop.name = schrift(prop, "GameFontHighlight")
    prop.name:SetPoint("TOPLEFT", 12, -30)
    prop.name:SetPoint("RIGHT", -12, 0)
    prop.lage = schrift(prop)
    prop.lage:SetPoint("TOPLEFT", prop.name, "BOTTOMLEFT", 0, -6)

    local sl = schrift(prop)
    sl:SetPoint("TOPLEFT", 12, -110)
    sl:SetText("Schritt")
    local schritte, winkel = {}, {}
    for i, m in ipairs({ 0.25, 1, 5 }) do
        local b = knopf(prop, m .. " m", 56, function()
            E.schritt = m
            for _, x in ipairs(schritte) do x:UnlockHighlight() end
            schritte[i]:LockHighlight()
        end)
        b:SetPoint("TOPLEFT", 60 + (i - 1) * 60, -106)
        schritte[i] = b
    end
    schritte[2]:LockHighlight()
    local wl = schrift(prop)
    wl:SetPoint("TOPLEFT", 12, -136)
    wl:SetText("Winkel")
    for i, w in ipairs({ 5, 15, 45 }) do
        local b = knopf(prop, w .. "°", 56, function()
            E.winkel = w
            for _, x in ipairs(winkel) do x:UnlockHighlight() end
            winkel[i]:LockHighlight()
        end)
        b:SetPoint("TOPLEFT", 60 + (i - 1) * 60, -132)
        winkel[i] = b
    end
    winkel[2]:LockHighlight()

    local function schieb(v, s)
        return function()
            local a, b = v * E.schritt, s * E.schritt
            mitAuswahl("SCHIEB %d " .. a .. " " .. b, "MSCHIEB " .. a .. " " .. b)
        end
    end
    local hinweis = schrift(prop)
    hinweis:SetPoint("TOPLEFT", 12, -164)
    hinweis:SetText("|cff888888Teile stehen immer auf dem Boden. Verschieben\nin Blickrichtung der Drohne.|r")
    local raster = {
        { "Vor", 0, 1, schieb(1, 0) }, { "Zurück", 1, 1, schieb(-1, 0) },
        { "Links", 0, 2, schieb(0, -1) }, { "Rechts", 1, 2, schieb(0, 1) },
        { "Drehen links", 0, 3, function() mitAuswahl("DREH %d " .. E.winkel, "MDREH " .. E.winkel) end },
        { "Drehen rechts", 1, 3, function() mitAuswahl("DREH %d " .. -E.winkel, "MDREH " .. -E.winkel) end },
        { "Größer", 0, 4, function() mitAuswahl("GROSS %d 1.1", "MGROSS 1.1") end },
        { "Kleiner", 1, 4, function() mitAuswahl("GROSS %d 0.909", "MGROSS 0.909") end },
        { "Zu mir holen", 0, 5, function() mitAuswahl("HOL %d", "MHOL") end },
        { "Hinfliegen", 1, 5, function() mitAuswahl("HIN %d") end },
        { "Löschen", 1, 6, function() mitAuswahl("WEG %d", "MWEG") end, "SWEditorKnopfWeg" },
        { "Duplizieren", 0, 7, function() mitAuswahl("DOPPEL %d", "MDOPPEL") end, "SWEditorKnopfDoppel" },
    }
    local versetzen = knopf(prop, "Versetzen", 118, function()
        if not E.auswahl then return meldung("Erst ein Teil auswählen.", true) end
        senden("GEIST T " .. E.auswahl)
    end)
    versetzen:SetPoint("TOPLEFT", 12, -172 - 6 * 26)
    for _, r in ipairs(raster) do
        local b = knopf(prop, r[1], 118, r[4], r[5])
        b:SetPoint("TOPLEFT", 12 + r[2] * 124, -172 - r[3] * 26)
    end

    -- Zahlenfelder: X, Y, Drehung, Größe (die Höhe folgt dem Boden). Enter oder „Übernehmen“.
    local function werteSenden()
        if not E.auswahl then return meldung("Erst ein Teil auswählen.", true) end
        local w = {}
        for i, f in ipairs(prop.felder) do
            f:ClearFocus()
            w[i] = tonumber((f:GetText():gsub(",", ".")))
            if not w[i] then return meldung("Bitte nur Zahlen eintragen.", true) end
        end
        senden(string.format("WERTE %d %.3f %.3f %d %.3f", E.auswahl, w[1], w[2], math.floor(w[3] + 0.5), w[4]))
    end
    prop.felder = {}
    for i, n in ipairs({ "X", "Y", "Drehung", "Größe" }) do
        local spalte, reihe = (i - 1) % 2, math.floor((i - 1) / 2)
        local l = schrift(prop)
        l:SetPoint("TOPLEFT", 12 + spalte * 124, -394 - reihe * 26)
        l:SetText(n)
        local f = CreateFrame("EditBox", nil, prop, "InputBoxTemplate")
        f:SetWidth(spalte == 0 and 70 or 56)
        f:SetHeight(20)
        f:SetPoint("TOPLEFT", 12 + spalte * 124 + (i >= 3 and 52 or 18), -390 - reihe * 26)
        f:SetAutoFocus(false)
        f:SetScript("OnEnterPressed", werteSenden)
        f:SetScript("OnEscapePressed", function(self) self:ClearFocus(); auswahlZeigen() end)
        prop.felder[i] = f
    end
    local ueber = knopf(prop, "Übernehmen", 118, werteSenden)
    ueber:SetPoint("TOPLEFT", 136, -172 - 7 * 26)

    -- Raster und Zufall
    local function rasterSenden() senden(string.format("RASTER %s %d", E.rasterM, E.rasterGrad)) end
    local function zufallSenden() senden(string.format("ZUFALL %d %d", E.zdreh and 1 or 0, E.zgross and 1 or 0)) end
    E.rasterSenden, E.zufallSenden = rasterSenden, zufallSenden
    local RM, RG = { 0, 0.5, 1, 2, 5 }, { 0, 15, 45, 90 }
    local rm = knopf(prop, "Raster: aus", 118)
    rm:SetPoint("TOPLEFT", 12, -454)
    rm:SetScript("OnClick", function(self)
        local i = 1
        for k, v in ipairs(RM) do if v == E.rasterM then i = k end end
        E.rasterM = RM[i % #RM + 1]
        self:SetText(E.rasterM == 0 and "Raster: aus" or ("Raster: " .. E.rasterM .. " m"))
        rasterSenden()
    end)
    local rg = knopf(prop, "Winkelraster: aus", 118)
    rg:SetPoint("TOPLEFT", 136, -454)
    rg:SetScript("OnClick", function(self)
        local i = 1
        for k, v in ipairs(RG) do if v == E.rasterGrad then i = k end end
        E.rasterGrad = RG[i % #RG + 1]
        self:SetText(E.rasterGrad == 0 and "Winkelraster: aus" or ("Winkelraster: " .. E.rasterGrad .. "°"))
        rasterSenden()
    end)
    local function haken(text, x, wenn)
        local c = CreateFrame("CheckButton", nil, prop, "UICheckButtonTemplate")
        c:SetWidth(22)
        c:SetHeight(22)
        c:SetPoint("TOPLEFT", x, -480)
        local l = schrift(prop)
        l:SetPoint("LEFT", c, "RIGHT", 2, 0)
        l:SetText(text)
        c:SetScript("OnClick", function(self) wenn(self:GetChecked() and true or false) end)
        return c
    end
    haken("Zufällig drehen", 10, function(an) E.zdreh = an; zufallSenden() end)
    haken("Zufällige Größe", 134, function(an) E.zgross = an; zufallSenden() end)

    -- Szene (unten links) und Zeitleiste (unten rechts)
    local szene = tafel(root, "Szene")
    root.szene = szene
    szene:SetPoint("BOTTOMLEFT", 0, 0)
    szene:SetHeight(146)
    szene:SetWidth(420)
    szeneZeilen = {}
    for i = 1, 14 do
        local z = zeile(szene, 195)
        z:SetPoint("TOPLEFT", 10 + math.floor((i - 1) / 7) * 202, -28 - ((i - 1) % 7) * 16)
        z:SetScript("OnClick", function(self) E.teilKlick(self.id) end)
        szeneZeilen[i] = z
    end
    -- Ebenenleiste rechts oben im Teile-Fenster
    local ebTitel = schrift(szene)
    ebTitel:SetPoint("TOPRIGHT", -10 - EBENEN * 30, -9)
    ebTitel:SetText("|cff888888Ebene|r")
    for e = 1, EBENEN do
        local b = knopf(szene, tostring(e), 28, function(self, taste)
            if taste == "RightButton" then
                senden("EAUS " .. e .. " " .. (E.ebeneAus(e) and 0 or 1))
            elseif IsControlKeyDown() then
                senden("EFEST " .. e .. " " .. (E.ebeneFest(e) and 0 or 1))
            elseif IsShiftKeyDown() then
                local g = gruppe()
                if #g > 0 then gruppeSenden(g); senden("MEBENE " .. e) end
            else
                senden("EAKT " .. e)
            end
        end)
        b:RegisterForClicks("LeftButtonUp", "RightButtonUp")
        b:SetHeight(18)
        b:SetPoint("TOPRIGHT", -8 - (EBENEN - e) * 30, -5)
        b:SetScript("OnEnter", function(self)
            GameTooltip:SetOwner(self, "ANCHOR_TOP")
            GameTooltip:AddLine("Ebene " .. e .. (E.ebeneAus(e) and " – ausgeblendet" or "") .. (E.ebeneFest(e) and " – gesperrt" or ""))
            GameTooltip:AddLine("Klick: neue Teile kommen auf diese Ebene", 1, 1, 1)
            GameTooltip:AddLine("Umschalt-Klick: Auswahl auf diese Ebene", 1, 1, 1)
            GameTooltip:AddLine("Rechtsklick: ein-/ausblenden", 1, 1, 1)
            GameTooltip:AddLine("Strg-Klick: sperren/entsperren", 1, 1, 1)
            GameTooltip:Show()
        end)
        b:SetScript("OnLeave", function() GameTooltip:Hide() end)
        ebenenKnoepfe[e] = b
    end

    local zeit = tafel(root, "Wege")
    root.zeit = zeit
    zeit:SetPoint("BOTTOMLEFT", szene, "BOTTOMRIGHT", 4, 0)
    zeit:SetPoint("BOTTOMRIGHT", 0, 0)
    zeit:SetHeight(146)
    -- Wege (E2, SW-518): Leiste oben, Liste darunter; das Drehbuch (E3) kommt später dazu
    local wk = {}
    wk.neu = knopf(zeit, "Neuer Weg", 90, function() senden("PNEU " .. (E.pfadArtNeu or 0)) end)
    wk.neu:SetPoint("TOPLEFT", 60, -5)
    wk.art = knopf(zeit, "Gehen", 80, function()
        local pf = E.pfade[E.pfadWahl or -1]
        if not pf then E.pfadArtNeu = ((E.pfadArtNeu or 0) + 1) % 3; return E.wegeZeigen() end
        senden(string.format("PART %d %d %d", pf.id, (pf.art + 1) % 3, pf.schleife and 1 or 0))
    end)
    wk.art:SetPoint("LEFT", wk.neu, "RIGHT", 4, 0)
    wk.schleife = knopf(zeit, "Schleife", 80, function()
        local pf = E.pfade[E.pfadWahl or -1]
        if pf then senden(string.format("PART %d %d %d", pf.id, pf.art, pf.schleife and 0 or 1)) end
    end)
    wk.schleife:SetPoint("LEFT", wk.art, "RIGHT", 4, 0)
    wk.abstecken = knopf(zeit, "Punkte setzen", 110, function()
        if E.pfadModus then return E.pfadFertig() end
        if not E.pfadWahl then return meldung("Erst einen Weg wählen oder neu anlegen.", true) end
        E.pfadModus = E.pfadWahl
        E.wegeZeigen()
    end)
    wk.abstecken:SetPoint("LEFT", wk.schleife, "RIGHT", 4, 0)
    wk.zurueck = knopf(zeit, "Letzten Punkt weg", 130, function() if E.pfadWahl then senden("PZURUECK " .. E.pfadWahl) end end)
    wk.zurueck:SetPoint("LEFT", wk.abstecken, "RIGHT", 4, 0)
    wk.loesch = knopf(zeit, "Weg löschen", 100, function() if E.pfadWahl then senden("PLOESCH " .. E.pfadWahl) end end)
    wk.loesch:SetPoint("LEFT", wk.zurueck, "RIGHT", 4, 0)
    wk.liste = {}
    for i = 1, 8 do
        local b = knopf(zeit, "", 84, function(self) E.pfadWahl = self.id; E.wegeZeigen() end)
        b:SetHeight(18)
        b:SetPoint("TOPLEFT", 10 + (i - 1) * 88, -32)
        wk.liste[i] = b
    end
    wk.tipp = schrift(zeit)
    wk.tipp:SetPoint("TOPLEFT", 12, -56)
    root.wege = wk
    local hilfe = schrift(zeit)
    hilfe:SetPoint("BOTTOMLEFT", 12, 12)
    hilfe:SetText("Kamera: W/A/S/D schieben · Q/E drehen · Leertaste/X hoch/runter · Umschalt schneller · rechte Maus halten = umsehen + fliegen\n"
        .. "Mausrad-Klick + Ziehen kreisen (mit Umschalt verschieben) · Rad zoomt zum Mauszeiger · F holt die Auswahl ins Bild\n"
        .. "Maus: Klick fixiert → Maus dreht → Klick setzt · gedrückt hoch/runter = Größe · Teil anklicken = greifen · Rechtsklick zurück · Mausrad-Klick Ansicht\n"
        .. "Entf löschen · Strg+Z/Y · Strg+D duplizieren · Strg-Klick: mehrere wählen · Umschalt-Klick: Bereich")

    -- unsichtbare Knöpfe für Tastenkürzel (SetOverrideBindingClick braucht benannte Knöpfe)
    local function taste(name, wenn)
        local b = CreateFrame("Button", name, root)
        b:SetWidth(1)
        b:SetHeight(1)
        b:SetPoint("TOPLEFT")
        b:SetScript("OnClick", wenn)
    end
    taste("SWEditorTasteDrehL", function() E.drehen(E.winkel) end)
    taste("SWEditorTasteDrehR", function() E.drehen(-E.winkel) end)
    taste("SWEditorTasteGroesser", function() E.groesse(1.1) end)
    taste("SWEditorTasteKleiner", function() E.groesse(1 / 1.1) end)
    taste("SWEditorTasteFokus", function() E.fokus() end)

    E.fensterBauen()
    E.kategorie(#db().zuletzt > 0 and "zuletzt" or "Lager")
    if db().uebersicht then E.uebersichtUmschalten() end
    szeneZeigen()
end

-- ------------------------------------------------------------------ Szenen-Fenster
local function fensterZeigen()
    if not fenster then return end
    for i, z in ipairs(fenster.zeilen) do
        local s = E.szenen[i]
        if s then
            z.id = s.id
            z.text:SetText(string.format("%s%s  |cff888888%d Teile%s|r", s.aktiv and "|cff40ff40●|r " or "|cff666666○|r ", s.name, s.teile,
                s.id == E.szene and " · offen" or ""))
            if s.id == E.fWahl then z.mark:Show() else z.mark:Hide() end
            z:Show()
        else
            z:Hide()
        end
    end
    for i, z in ipairs(fenster.vzeilen) do
        local v = E.versionen[i]
        if v then
            z.version = v.version
            z.text:SetText(string.format("Version %d  |cff888888%s · %d Teile|r", v.version, date("%d.%m. %H:%M", v.zeit), v.teile))
            if v.version == E.vWahl then z.mark:Show() else z.mark:Hide() end
            z:Show()
        else
            z:Hide()
        end
    end
    local s
    for _, x in ipairs(E.szenen) do if x.id == E.fWahl then s = x end end
    fenster.aktiv:SetText(s and (s.aktiv and "Aktiv: an" or "Aktiv: aus") or "Aktiv: –")
end

function E.fensterBauen()
    fenster = tafel(root, "Szenen")
    fenster:SetWidth(640)
    fenster:SetHeight(400)
    fenster:SetPoint("CENTER", 0, 40)
    fenster:SetFrameStrata("DIALOG")
    fenster:Hide()
    local zu = knopf(fenster, "Schließen", 90, function() fenster:Hide() end)
    zu:SetPoint("TOPRIGHT", -10, -8)
    local hl = schrift(fenster)
    hl:SetPoint("TOPLEFT", 12, -32)
    hl:SetText("|cff888888● aktiv = steht dauerhaft in der Welt · ○ nur im Editor sichtbar|r")
    fenster.zeilen = {}
    for i = 1, 16 do
        local z = zeile(fenster, 330)
        z:SetPoint("TOPLEFT", 10, -50 - (i - 1) * 17)
        z:SetScript("OnClick", function(self)
            E.fWahl = self.id
            E.vWahl = nil
            E.versionen = {}
            senden("SZVLISTE " .. self.id)
            fensterZeigen()
        end)
        z:SetScript("OnDoubleClick", function(self) senden("SZAUF " .. self.id); fenster:Hide() end)
        fenster.zeilen[i] = z
    end
    local vt = schrift(fenster, "GameFontNormal")
    vt:SetPoint("TOPLEFT", 360, -50)
    vt:SetText("Versionen")
    fenster.vzeilen = {}
    for i = 1, 12 do
        local z = zeile(fenster, 260)
        z:SetPoint("TOPLEFT", 360, -70 - (i - 1) * 17)
        z:SetScript("OnClick", function(self) E.vWahl = self.version; fensterZeigen() end)
        fenster.vzeilen[i] = z
    end
    local function mitSzene(f)
        return function()
            if not E.fWahl then return meldung("Erst eine Szene in der Liste anklicken.", true) end
            f(E.fWahl)
        end
    end
    local name = CreateFrame("EditBox", nil, fenster, "InputBoxTemplate")
    name:SetWidth(200)
    name:SetHeight(20)
    name:SetPoint("BOTTOMLEFT", 18, 44)
    name:SetAutoFocus(false)
    name:SetScript("OnEscapePressed", function(self) self:ClearFocus() end)
    name:SetScript("OnEnterPressed", function(self) self:ClearFocus() end)
    fenster.name = name
    local nl = schrift(fenster)
    nl:SetPoint("BOTTOMLEFT", name, "TOPLEFT", -4, 2)
    nl:SetText("Name")
    local neu = knopf(fenster, "Neu", 70, function()
        senden("SZNEU " .. name:GetText())
        name:SetText("")
        fenster:Hide()
    end)
    neu:SetPoint("LEFT", name, "RIGHT", 8, 0)
    local um = knopf(fenster, "Umbenennen", 100, mitSzene(function(id)
        if name:GetText():gsub("%s", "") == "" then return meldung("Neuen Namen ins Feld schreiben.", true) end
        senden("SZNAME " .. id .. " " .. name:GetText())
        name:SetText("")
    end))
    um:SetPoint("LEFT", neu, "RIGHT", 6, 0)
    local auf = knopf(fenster, "Öffnen", 90, mitSzene(function(id) senden("SZAUF " .. id); fenster:Hide() end))
    auf:SetPoint("BOTTOMLEFT", 12, 12)
    fenster.aktiv = knopf(fenster, "Aktiv: –", 100, mitSzene(function(id)
        for _, s in ipairs(E.szenen) do if s.id == id then senden("SZAKTIV " .. id .. " " .. (s.aktiv and 0 or 1)) end end
    end))
    fenster.aktiv:SetPoint("LEFT", auf, "RIGHT", 6, 0)
    local weg = knopf(fenster, "Löschen", 90, mitSzene(function(id)
        if E.loeschFrage ~= id then
            E.loeschFrage = id
            return meldung("Zum Löschen nochmal „Löschen“ klicken (der letzte Stand bleibt als Version).", true)
        end
        E.loeschFrage = nil
        senden("SZWEG " .. id)
    end))
    weg:SetPoint("LEFT", fenster.aktiv, "RIGHT", 6, 0)
    local vs = knopf(fenster, "Version sichern", 120, mitSzene(function(id) senden("SZVERS " .. id); senden("SZVLISTE " .. id) end))
    vs:SetPoint("BOTTOMLEFT", 360, 12)
    local vh = knopf(fenster, "Wiederherstellen", 130, mitSzene(function(id)
        if not E.vWahl then return meldung("Erst eine Version anklicken.", true) end
        senden("SZVHOL " .. id .. " " .. E.vWahl)
        senden("SZVLISTE " .. id)
    end))
    vh:SetPoint("LEFT", vs, "RIGHT", 6, 0)
end

function E.fensterUmschalten()
    if not fenster then return end
    if fenster:IsShown() then
        fenster:Hide()
    else
        E.fWahl = E.fWahl or E.szene
        fenster:Show()
        senden("SZLISTE")
        if E.fWahl then senden("SZVLISTE " .. E.fWahl) end
        fensterZeigen()
    end
end

-- ------------------------------------------------------------------ Ablauf
function E.suchen(text)
    text = (text or ""):gsub("^%s+", ""):gsub("%s+$", "")
    if #text < 2 and not tonumber(text) then
        meldung("Mindestens zwei Buchstaben oder eine Nummer.", true)
        return
    end
    E.suchErgebnis = {}
    if E.katQuelle == "Einheiten" then -- im Reiter Einheiten sucht das Feld Darsteller
        E.katArt, E.katGesamt, E.katLaedt, E.sucheEinheiten = nil, nil, false, true
        meldung("Suche Einheiten „" .. text .. "“ …")
        return senden("KREA " .. text)
    end
    E.katQuelle, E.katArt, E.katGesamt, E.katLaedt = "suche", nil, nil, false
    meldung("Suche „" .. text .. "“ …")
    senden("SUCH " .. text)
end

-- Vorschau-Objekt („Geist“): der Server hält es am Boden unter der Drohne
function E.geistNeu()
    if not E.katWahl then return meldung("Erst ein Objekt im Katalog anklicken.", true) end
    E.mausLetzt = nil
    zuletztMerken(E.katWahl, E.katWahlName)
    senden("GEIST " .. E.katWahl)
end

function E.geistWeg()
    if E.geist then senden("GAUS") end
    E.geist = nil
    E.phase = nil
end

-- ------------------------------------------------------------------ Maus in der Welt (DLL SW_MausBoden, SW-526/527)
local MAUS_FLAGS = 0x111      -- Gelände, Gebäude, feste Kulisse – keine Spielobjekte (sonst trifft der Strahl die Vorschau)
local TREFF_FLAGS = 0x100111  -- mit Spielobjekten: zum Greifen gesetzter Teile
local TAKT = 0.06

local function mausPixel()
    local cx, cy = GetCursorPosition()
    return cx, cy, WorldFrame:GetEffectiveScale()
end

local function mausWelt(flags)
    if not SW_MausBoden then return end
    local cx, cy, es = mausPixel()
    local l, b = (WorldFrame:GetLeft() or 0) * es, (WorldFrame:GetBottom() or 0) * es
    local w, h = WorldFrame:GetWidth() * es, WorldFrame:GetHeight() * es
    if w <= 0 or h <= 0 then return end
    local nx, ny = 2 * (cx - l) / w - 1, 2 * (cy - b) / h - 1
    if SWEditorDB.kippen then ny = -ny end
    return SW_MausBoden(nx, ny, flags or MAUS_FLAGS)
end

-- Phase „folgen“: Bodenpunkt an den Server, sobald er sich um mehr als 25 cm ändert
function E.mausNachfuehren(sofort)
    if not (E.geist and root and root.flaeche) or E.phase ~= "folgen" then return end
    if GetMouseFocus() ~= root.flaeche then return end
    local x, y, z = mausWelt()
    if not x then return end
    local m = E.mausLetzt
    if not sofort and m and math.abs(m[1] - x) < 0.25 and math.abs(m[2] - y) < 0.25 and math.abs(m[3] - z) < 0.5 then return end
    if m and m[1] == x and m[2] == y and m[3] == z then return end
    E.mausLetzt = { x, y, z }
    senden(string.format("GPOS %.2f %.2f %.2f", x, y, z))
end

flaecheZeigen = function()
    if not (root and root.flaeche) then return end
    if E.an and SW_MausBoden then root.flaeche:Show() else root.flaeche:Hide() end
end

-- gesetztes Teil unter dem Mauszeiger (nächstes zum Treffpunkt, Umkreis nach Größe)
local function teilUnterMaus()
    local x, y = mausWelt(TREFF_FLAGS)
    if not x then return end
    local best, bestD
    for id, t in pairs(E.teile) do
        local d = math.sqrt((t.x - x) ^ 2 + (t.y - y) ^ 2)
        if E.ebeneAus(t.ebene) or E.ebeneFest(t.ebene) then d = math.huge end -- ausgeblendet/gesperrt: nicht greifen
        if d <= 1.5 + 2.5 * (t.scale or 1) and (not bestD or d < bestD) then best, bestD = id, d end
    end
    return best
end

local function phaseMelden()
    local g = E.geist
    if not g then return end
    if E.phase == "drehen" or E.phase == "drehenKlick" then
        meldung(string.format("%s fixiert – Maus bewegen zum Drehen (%d°), +/− Größe %.2f, Klick setzt ab, Rechtsklick zurück",
            g.text, g.grad, g.scale))
    end
end
E.phaseMelden = phaseMelden

function E.mausRunter(taste)
    local cx, cy = mausPixel()
    if E.kam.an and taste == "RightButton" then return E.kamRechtsRunter() end
    if E.kam.an and taste == "MiddleButton" then return E.kamMitteRunter() end
    if taste == "MiddleButton" then
        E.ansicht = { x = cx, y = cy }
    elseif taste == "LeftButton" and E.geist then
        if E.phase == "folgen" then
            E.mausNachfuehren(true)
            E.phase = "drueck"
        elseif E.phase == "drehen" then
            E.phase = "drehenKlick"
        end
    end
end

function E.mausHoch(taste)
    if E.kam.an and taste == "MiddleButton" then return E.kamMitteHoch() end
    if E.kam.an and taste == "RightButton" and not E.kamRechtsHoch() then return end -- war Umsehen, kein Klick
    if taste == "MiddleButton" then
        E.ansichtStop()
    elseif taste == "LeftButton" and E.pfadModus and not E.geist then -- Weg abstecken: Punkt auf den Boden
        local x, y, z = mausWelt(MAUS_FLAGS)
        if not x then return meldung("Kein Boden unter dem Mauszeiger.", true) end
        senden(string.format("PPUNKT %d %.2f %.2f %.2f", E.pfadModus, x, y, z))
    elseif taste == "LeftButton" then
        if not E.geist then
            local id = teilUnterMaus()
            if id and (IsControlKeyDown() or IsShiftKeyDown()) then -- zur Gruppe dazu/ab, nicht greifen
                E.teilKlick(id)
            elseif id then -- greifen: hängt wieder an der Maus
                E.auswahl, E.mehr = id, {}
                szeneZeigen()
                E.mausLetzt = nil
                E.phase = nil
                senden("GEIST T " .. id)
            elseif E.auswahl and not IsControlKeyDown() then
                E.auswahlLeeren()
            end
        elseif E.phase == "drueck" then -- Klick ohne Ziehen: Stelle fixiert, jetzt drehen
            E.phase = "drehen"
            E.fix = E.mausLetzt
            E.oriLetzt = nil
            phaseMelden()
        elseif E.phase == "drehenKlick" then
            E.phase = "folgen"
            E.mausLetzt = nil
            E.absetzen()
        end
    elseif taste == "RightButton" then
        if E.pfadModus then
            E.pfadFertig()
        elseif E.geist and (E.phase == "drehen" or E.phase == "drehenKlick") then
            E.phase = "folgen"
            E.mausLetzt = nil
            geistMelden()
        elseif E.geist then
            E.geistWeg()
            meldung("Vorschau weg.")
        elseif E.auswahl then
            E.auswahlLeeren()
        end
    end
end

-- Ansicht mit Mausrad-Klick drehen/kippen (bis zur freien Kamera SW-528 über MoveView*)
local ansichtLauf = {}
function E.ansichtStop()
    E.ansicht = nil
    if ansichtLauf.h then MoveViewLeftStop(); MoveViewRightStop() end
    if ansichtLauf.v then MoveViewUpStop(); MoveViewDownStop() end
    ansichtLauf.h, ansichtLauf.v = nil, nil
end

local function ansichtTakt(el)
    local a = E.ansicht
    local cx, cy, es = mausPixel()
    local dx, dy = (cx - a.x) / es, (cy - a.y) / es
    a.x, a.y = cx, cy
    MoveViewLeftStop(); MoveViewRightStop(); MoveViewUpStop(); MoveViewDownStop()
    ansichtLauf.h, ansichtLauf.v = nil, nil
    if math.abs(dx) > 0.5 then
        local tempo = math.min(8, math.abs(dx) / el * 0.0035)
        if dx > 0 then MoveViewLeftStart(tempo) else MoveViewRightStart(tempo) end
        ansichtLauf.h = true
    end
    if math.abs(dy) > 0.5 then
        local tempo = math.min(8, math.abs(dy) / el * 0.0045)
        if dy < 0 then MoveViewUpStart(tempo) else MoveViewDownStart(tempo) end
        ansichtLauf.v = true
    end
end

local takt = 0
function E.mausTakt(el)
    takt = takt + el
    if takt < TAKT then return end
    el, takt = takt, 0
    if E.ansicht then ansichtTakt(el) end
    if not E.geist then return end
    if E.phase == "folgen" then
        E.mausNachfuehren()
    elseif (E.phase == "drehen" or E.phase == "drehenKlick") and E.fix then
        local x, y = mausWelt()
        if not x then return end
        local dx, dy = x - E.fix[1], y - E.fix[2]
        if dx * dx + dy * dy < 0.09 then return end
        local grad = math.floor(math.deg(math.atan2(dy, dx)) + 0.5) % 360
        if not E.oriLetzt or math.abs(grad - E.oriLetzt) >= 2 then
            E.oriLetzt = grad
            senden("GORI " .. grad)
        end
    end
end

function E.absetzen()
    if not E.geist then return meldung("Erst ein Objekt im Katalog anklicken – es erscheint unter dir.", true) end
    if E.geist.nr == 0 then E.wartetAufNeues = true end
    senden("GSETZ")
end

-- R/Mausrad: dreht die Vorschau, ohne Vorschau das ausgewählte Teil
function E.drehen(grad)
    if E.geist then senden("GDREH " .. grad) elseif E.auswahl then mitAuswahl("DREH %d " .. grad, "MDREH " .. grad) end
end

function E.groesse(f)
    f = string.format("%.4f", f)
    if E.geist then senden("GGROSS " .. f) elseif E.auswahl then mitAuswahl("GROSS %d " .. f, "MGROSS " .. f) end
end

geistMelden = function()
    local g = E.geist
    if not g then return end
    if g.ok then
        meldung(string.format(SW_MausBoden and "%s: %s · %d° · Größe %.2f – Klick fixiert (dann drehen), +/− Größe, Rechtsklick/Esc weg"
            or "%s: %s · %d° · Größe %.2f – F unter mir, G mit der Maus, R drehen, Esc weg",
            g.nr > 0 and ("Versetzen #" .. g.nr) or "Vorschau", g.text, g.grad, g.scale))
    else
        meldung("Hier nicht: " .. g.text, true)
    end
end

-- ------------------------------------------------------------------ Hilfsring (6.12.)
-- Gelber Ring um die Vorschau (sonst um das ausgewählte Teil): Größe nach Objekt × Skalierung, Pfeil zeigt die Blickrichtung,
-- am Rand Grad und Größe. Braucht SW_WeltZuBild (DLL); ohne sie bleibt er aus.
E.radien = E.radien or {}
local RING_N, PFEIL_N = 72, 14
local ring
local function ringBauen()
    ring = CreateFrame("Frame", "SWEditorRing", root)
    ring:SetAllPoints(root)
    ring:SetFrameStrata("BACKGROUND") -- unter allen Tafeln und der Vorschau
    ring:EnableMouse(false)
    ring.punkte = {}
    for i = 1, RING_N + 3 * PFEIL_N do
        local t = ring:CreateTexture(nil, "OVERLAY")
        t:SetTexture("Interface\\Buttons\\WHITE8X8")
        t:SetVertexColor(1, 0.85, 0.1, 0.95)
        t:SetSize(i <= RING_N and 4 or 5, i <= RING_N and 4 or 5)
        t:Hide()
        ring.punkte[i] = t
    end
    local function schrift()
        local f = ring:CreateFontString(nil, "OVERLAY", "GameFontNormal")
        f:SetTextColor(1, 0.85, 0.1)
        f:SetShadowOffset(1, -1)
        f:Hide()
        return f
    end
    ring.grad, ring.groesse = schrift(), schrift()
end

-- Ziel des Rings: x, y, z, Grad, Größe, Grundradius
local function ringZiel()
    local g = E.geist
    if g then
        if not g.ok then return end
        local p = g.pos
        if E.phase == "folgen" or E.phase == "drueck" or not p then p = p or E.mausLetzt end
        if not p then
            local t = g.nr > 0 and E.teile[g.nr]
            if t then p = { t.x, t.y, t.z } end
        end
        if not p then return end
        local grad = g.grad
        if (E.phase == "drehen" or E.phase == "drehenKlick") and E.oriLetzt then grad = E.oriLetzt end
        return p[1], p[2], p[3], grad, g.scale, g.entry < 0 and 0.7 or E.radien[g.entry] or 1
    end
    local t = E.auswahl and E.teile[E.auswahl]
    if t then return t.x, t.y, t.z, t.grad, t.scale or 1, t.art == 1 and 0.7 or E.radien[t.entry] or 1 end
end

local function ringZeichnen()
    local x, y, z, grad, scale, r0 = ringZiel()
    local pt = ring.punkte
    local function alleWeg()
        for i = 1, #pt do pt[i]:Hide() end
        ring.grad:Hide(); ring.groesse:Hide()
    end
    if not x or not SW_WeltZuBild then return alleWeg() end
    local es = WorldFrame:GetEffectiveScale()
    local l, b = (WorldFrame:GetLeft() or 0) * es, (WorldFrame:GetBottom() or 0) * es
    local w, h = WorldFrame:GetWidth() * es, WorldFrame:GetHeight() * es
    local rs = ring:GetEffectiveScale()
    local rl, rb = (ring:GetLeft() or 0), (ring:GetBottom() or 0)
    local kipp = SWEditorDB and SWEditorDB.kippen
    local function bild(wx, wy, wz)
        local nx, ny = SW_WeltZuBild(wx, wy, wz)
        if not nx or nx < -1.3 or nx > 1.3 or ny < -1.3 or ny > 1.3 then return end
        if kipp then ny = -ny end
        return (l + (nx + 1) / 2 * w) / rs - rl, (b + (ny + 1) / 2 * h) / rs - rb
    end
    local function setze(i, wx, wy, wz)
        local sx, sy = bild(wx, wy, wz)
        if sx then
            pt[i]:ClearAllPoints()
            pt[i]:SetPoint("CENTER", ring, "BOTTOMLEFT", sx, sy)
            pt[i]:Show()
        else
            pt[i]:Hide()
        end
        return sx, sy
    end
    local R = math.max(0.6, r0 * scale) * 1.1
    local zz = z + 0.08
    for i = 1, RING_N do
        local a = (i - 1) / RING_N * 2 * math.pi
        setze(i, x + R * math.cos(a), y + R * math.sin(a), zz)
    end
    -- Pfeil: Schaft von der Mitte über den Ring hinaus, Spitze mit zwei Flügeln
    local o = math.rad(grad or 0)
    local fx, fy = math.cos(o), math.sin(o)
    local spitze = R * 1.3
    for k = 1, PFEIL_N do
        local d = spitze * (k / PFEIL_N)
        setze(RING_N + k, x + fx * d, y + fy * d, zz)
    end
    local fl = math.min(R * 0.35, 1.5)
    for s = 1, 2 do
        local wa = o + math.pi + (s == 1 and 0.5 or -0.5)
        for k = 1, PFEIL_N do
            local d = fl * (k / PFEIL_N)
            setze(RING_N + s * PFEIL_N + k, x + fx * spitze + math.cos(wa) * d, y + fy * spitze + math.sin(wa) * d, zz)
        end
    end
    local gx, gy = bild(x + fx * (spitze + 0.25 + R * 0.12), y + fy * (spitze + 0.25 + R * 0.12), zz)
    if gx then
        ring.grad:ClearAllPoints(); ring.grad:SetPoint("CENTER", ring, "BOTTOMLEFT", gx, gy + 12)
        ring.grad:SetText(string.format("%d°", math.floor((grad or 0) + 0.5) % 360)); ring.grad:Show()
    else ring.grad:Hide() end
    local kx, ky = bild(x - fx * R * 1.25, y - fy * R * 1.25, zz)
    if kx then
        ring.groesse:ClearAllPoints(); ring.groesse:SetPoint("CENTER", ring, "BOTTOMLEFT", kx, ky + 12)
        ring.groesse:SetText(string.format("×%.2f", scale or 1)); ring.groesse:Show()
    else ring.groesse:Hide() end
end

function E.ringTakt()
    if not root then return end
    if not ring then ringBauen() end
    if not (E.an and SW_WeltZuBild) then
        for i = 1, #ring.punkte do ring.punkte[i]:Hide() end
        ring.grad:Hide(); ring.groesse:Hide()
        return
    end
    ringZeichnen()
    E.wegeZeichnen()
end

function E.einschalten()
    if InCombatLockdown() then
        print("|cffff6060Szenen-Editor: nicht im Kampf.|r")
        return
    end
    if not root then oberflaecheBauen() end
    senden("AN")
end

function E.ausschalten()
    senden("AUS")
end

-- ------------------------------------------------------------------ Freie Kamera (SW-528, DLL SW_FreiKamera)
-- Steuerung nach gängigen Editoren (Unity, Unreal, Unigine, Cinema 4D – recherchiert 6.12.):
--   ohne Maustaste: W/A/S/D schieben über den Boden in Bildschirmrichtung, Q/E drehen um den Bodenpunkt in der Bildmitte
--                   (beim Drücken einmal bestimmt), Leertaste/X heben/senken, Umschalt = schneller
--   rechte Maustaste halten: umsehen, W/A/S/D fliegen in Blickrichtung, Q/E runter/hoch, Rad = Fluggeschwindigkeit
--                   (kurzer Rechtsklick ohne Bewegung = Schritt zurück beim Setzen)
--   Mausrad-Klick + Ziehen: um den Punkt unter dem Mauszeiger kreisen (beim Zugreifen festgelegt), mit Umschalt: verschieben
--   Mausrad: zum Punkt unter dem Mauszeiger heran/weg (nie hindurch)          F: ausgewähltes Teil ins Bild holen
-- Keine Kollision (Noclip). Der gemessene Abstand zur Bildmitte bestimmt nur das Tempo, nie die Lage.
local K = { an = false, tasten = {}, abstand = 40, flugTempo = 1 }
E.kam = K
local kamFrame = CreateFrame("Frame")
kamFrame:Hide()
local BODEN = 0x110 -- Gelände + Gebäude, ohne Bäume und Kleinkram: für Drehpunkte

local function kamVorne()
    local cn = math.cos(K.nick)
    return cn * math.cos(K.gier), cn * math.sin(K.gier), math.sin(K.nick)
end

local function blickpunkt(flags)
    if not SW_MausBoden then return end
    return SW_MausBoden(0, 0, flags or BODEN)
end

local function kamTempo()
    return math.max(6, (K.abstand or 40) * 0.8) * (0.4 + E.tempo * 0.2) * (IsShiftKeyDown() and 3 or 1)
end

-- Kamera starr um Punkt P drehen: Gier um die Senkrechte, Nick um die waagrechte Seitenachse – P bleibt an seiner Bildstelle
local function umPunkt(P, dg, dn)
    local vx, vy, vz = K.x - P[1], K.y - P[2], K.z - P[3]
    if dg ~= 0 then
        local c, s = math.cos(dg), math.sin(dg)
        vx, vy = vx * c - vy * s, vx * s + vy * c
        K.gier = K.gier + dg
    end
    if dn ~= 0 then
        local ziel = math.max(-1.5, math.min(0.6, K.nick + dn))
        dn = ziel - K.nick
        if dn ~= 0 then
            local ax, ay = math.sin(K.gier), -math.cos(K.gier) -- Achse „rechts“
            local c, s = math.cos(dn), math.sin(dn)
            local kx, ky, kz = ay * vz, -ax * vz, ax * vy - ay * vx -- Achse × v
            local d = ax * vx + ay * vy
            vx, vy, vz = vx * c + kx * s + ax * d * (1 - c), vy * c + ky * s + ay * d * (1 - c), vz * c + kz * s
            K.nick = ziel
        end
    end
    K.x, K.y, K.z = P[1] + vx, P[2] + vy, P[3] + vz
end

function E.taste(name, zustand)
    K.tasten[name] = (zustand == "down") or nil
    if not K.tasten.drehL and not K.tasten.drehR then K.qePunkt = nil end
end

function E.zoom(r)
    if not K.an then return end
    if K.rechts then -- beim Fliegen: Fluggeschwindigkeit
        K.flugTempo = math.max(0.2, math.min(8, K.flugTempo * (r > 0 and 1.25 or 0.8)))
        meldung(string.format("Fluggeschwindigkeit ×%.1f", K.flugTempo))
        return
    end
    local x, y, z = mausWelt(0x100111)
    if x then
        local dx, dy, dz = x - K.x, y - K.y, z - K.z
        local d = math.sqrt(dx * dx + dy * dy + dz * dz)
        if d < 0.01 then return end
        local schritt = d * (IsShiftKeyDown() and 0.35 or 0.18)
        if r > 0 then schritt = math.min(schritt, d - 2) end -- nie hindurch
        if schritt <= 0 then return end
        K.x, K.y, K.z = K.x + dx / d * schritt * r, K.y + dy / d * schritt * r, K.z + dz / d * schritt * r
    else
        local vx, vy, vz = kamVorne()
        local schritt = math.max(2, (K.abstand or 40) * 0.18) * r
        K.x, K.y, K.z = K.x + vx * schritt, K.y + vy * schritt, K.z + vz * schritt
    end
end

-- rechte Maustaste: umsehen/fliegen; kurzer Klick ohne Bewegung bleibt ein Rechtsklick
function E.kamRechtsRunter()
    local cx, cy = mausPixel()
    K.rechts = { t = GetTime(), weg = 0, x = cx, y = cy }
    K.rechts.fang = SW_MausFang and not SWEditorDB.keinFang and SW_MausFang(1)
end

function E.kamRechtsHoch()
    local r = K.rechts
    K.rechts = nil
    if SW_MausFang then SW_MausFang(0) end
    return r and r.weg < 6 and (GetTime() - r.t) < 0.4
end

function E.kamMitteRunter()
    local P = { mausWelt(BODEN) }
    if not P[1] then P = { blickpunkt() } end
    if not P[1] then
        local vx, vy, vz = kamVorne()
        P = { K.x + vx * 40, K.y + vy * 40, K.z + vz * 40 }
    end
    local cx, cy = mausPixel()
    K.mitte = { P = P, x = cx, y = cy, schieben = IsShiftKeyDown(),
                d = math.sqrt((P[1] - K.x) ^ 2 + (P[2] - K.y) ^ 2 + (P[3] - K.z) ^ 2) }
end

function E.kamMitteHoch() K.mitte = nil end

function E.fokus()
    if not K.an then return E.absetzen() end
    local t = E.auswahl and E.teile[E.auswahl]
    if not t then return meldung("Erst ein Teil auswählen (in der Liste oder anklicken), dann F.", true) end
    if K.nick > -0.3 then K.nick = -0.7 end
    local vx, vy, vz = kamVorne()
    local d = math.max(12, 10 * (t.scale or 1))
    K.x, K.y, K.z = t.x - vx * d, t.y - vy * d, t.z + 1 - vz * d
end

-- ------------------------------------------------------------------ Wege (E2, SW-518)
E.pfade = E.pfade or {}
local PFAD_ART = { [0] = "Gehen", "Rennen", "Fliegen" }
function E.pfadFertig()
    E.pfadModus = nil
    meldung("Weg fertig abgesteckt.")
    E.wegeZeigen()
end
function E.wegeZeigen()
    local wk = root and root.wege
    if not wk then return end
    local ids = {}
    for id in pairs(E.pfade) do ids[#ids + 1] = id end
    table.sort(ids)
    if E.pfadWahl and not E.pfade[E.pfadWahl] then E.pfadWahl = nil end
    for i, b in ipairs(wk.liste) do
        local id = ids[i]
        if id then
            local pf = E.pfade[id]
            b.id = id
            b:SetText(string.format("%s (%d)", pf.name, #pf.punkte))
            if id == E.pfadWahl then b:LockHighlight() else b:UnlockHighlight() end
            b:Show()
        else
            b:Hide()
        end
    end
    local pf = E.pfade[E.pfadWahl or -1]
    wk.art:SetText(PFAD_ART[pf and pf.art or E.pfadArtNeu or 0])
    wk.schleife:SetText(pf and (pf.schleife and "Schleife" or "Einmal") or "–")
    wk.abstecken:SetText(E.pfadModus and "Fertig" or "Punkte setzen")
    if E.pfadModus then
        wk.tipp:SetText("|cffffd100Linksklick auf den Boden setzt den nächsten Punkt · Rechtsklick oder „Fertig“ beendet.|r")
    elseif #ids == 0 then
        wk.tipp:SetText("|cff888888„Neuer Weg“, dann Punkte mit der Maus setzen. Einem Darsteller gibst du den Weg im Darsteller-Fenster.|r")
    else
        wk.tipp:SetText("|cff888888Weg anklicken zum Bearbeiten. Schleife = Darsteller läuft ständig; Einmal = nur bei „Probe“ (später: Drehbuch).|r")
    end
    if E.darstellerZeigen then E.darstellerZeigen() end
    if E.karteZeichnen then E.karteZeichnen() end
end

-- Wege in der Welt: Punkte als Quadrate, dazwischen kleine Punkte alle 1,5 m (über SW_WeltZuBild wie der Hilfsring)
local wegBild
local function wegBildPunkt(i)
    local t = wegBild.p[i]
    if not t then
        t = wegBild:CreateTexture(nil, "OVERLAY")
        t:SetTexture("Interface\\Buttons\\WHITE8X8")
        wegBild.p[i] = t
    end
    return t
end
function E.wegeZeichnen()
    if not wegBild then
        wegBild = CreateFrame("Frame", nil, root)
        wegBild:SetAllPoints(root)
        wegBild:SetFrameStrata("BACKGROUND")
        wegBild:EnableMouse(false)
        wegBild.p = {}
    end
    local n = 0
    if E.an and SW_WeltZuBild and next(E.pfade) then
        local es = WorldFrame:GetEffectiveScale()
        local l, b = (WorldFrame:GetLeft() or 0) * es, (WorldFrame:GetBottom() or 0) * es
        local w, h = WorldFrame:GetWidth() * es, WorldFrame:GetHeight() * es
        local rs, kipp = wegBild:GetEffectiveScale(), SWEditorDB and SWEditorDB.kippen
        local function setze(wx, wy, wz, groesse, r, g, bl, a)
            if n >= 400 then return end
            local nx, ny = SW_WeltZuBild(wx, wy, wz)
            if not nx or nx < -1.1 or nx > 1.1 or ny < -1.1 or ny > 1.1 then return end
            if kipp then ny = -ny end
            n = n + 1
            local t = wegBildPunkt(n)
            t:SetSize(groesse, groesse)
            t:SetVertexColor(r, g, bl, a)
            t:ClearAllPoints()
            t:SetPoint("CENTER", wegBild, "BOTTOMLEFT", (l + (nx + 1) / 2 * w) / rs, (b + (ny + 1) / 2 * h) / rs)
            t:Show()
        end
        for id, pf in pairs(E.pfade) do
            local wahl = id == E.pfadWahl
            local r, g, bl = 0.3, 0.8, 1
            if not wahl then r, g, bl = 0.5, 0.6, 0.7 end
            local pt = pf.punkte
            for i = 1, #pt do
                setze(pt[i][1], pt[i][2], pt[i][3] + 0.2, wahl and 9 or 6, r, g, bl, 1)
                local j = i < #pt and i + 1 or (pf.schleife and #pt > 2 and 1 or nil)
                if j then
                    local dx, dy, dz = pt[j][1] - pt[i][1], pt[j][2] - pt[i][2], pt[j][3] - pt[i][3]
                    local len = math.sqrt(dx * dx + dy * dy)
                    local k = math.min(60, math.floor(len / 1.5))
                    for s = 1, k - 1 do
                        local f = s / k
                        setze(pt[i][1] + dx * f, pt[i][2] + dy * f, pt[i][3] + dz * f + 0.2, 3, r, g, bl, j == 1 and 0.5 or 0.9)
                    end
                end
            end
        end
    end
    for i = n + 1, #wegBild.p do wegBild.p[i]:Hide() end
end

-- ------------------------------------------------------------------ Übersichtskarte (E1c, SW-525)
-- Draufsicht aller Teile der offenen Szene, Norden oben (WoW: +x Norden, +y Westen). Punktgröße nach Objektradius.
-- Klick wählt (Strg/Umschalt wie in der Liste), Doppelklick holt das Teil ins Bild, Rechtsklick auf freie Stelle schwenkt
-- die freie Kamera dorthin. Das gelbe Dreieck ist die freie Kamera.
local karte
local function karteBauen()
    karte = tafel(root, "Übersicht")
    karte:SetWidth(250)
    karte:SetHeight(274)
    karte:SetPoint("BOTTOMRIGHT", prop, "BOTTOMLEFT", -4, 0)
    karte:SetFrameLevel(prop:GetFrameLevel() + 5)
    local feld = CreateFrame("Button", nil, karte)
    feld:SetPoint("TOPLEFT", 8, -28)
    feld:SetPoint("BOTTOMRIGHT", -8, 24)
    feld:RegisterForClicks("RightButtonUp")
    local grund = feld:CreateTexture(nil, "BACKGROUND")
    grund:SetAllPoints()
    grund:SetTexture(0.12, 0.14, 0.1, 0.9)
    karte.feld = feld
    karte.punkte = {}
    karte.massstab = schrift(karte)
    karte.massstab:SetPoint("BOTTOMLEFT", 10, 8)
    karte.leer = schrift(karte, "GameFontNormal")
    karte.leer:SetPoint("CENTER", feld, "CENTER")
    karte.leer:SetText("|cff888888Keine Teile|r")
    local nord = schrift(karte)
    nord:SetPoint("TOPRIGHT", feld, "TOPRIGHT", -4, -3)
    nord:SetText("|cff888888N ↑|r")
    karte.kam = feld:CreateTexture(nil, "OVERLAY")
    karte.kam:SetTexture("Interface\\Minimap\\MinimapArrow")
    karte.kam:SetWidth(22)
    karte.kam:SetHeight(22)
    feld:SetScript("OnClick", function(self)
        if not (K.an and karte.k) then return meldung("Rechtsklick schwenkt die freie Kamera – erst Kamera: frei.", true) end
        local cx, cy = GetCursorPosition()
        local sc = self:GetEffectiveScale()
        local mx, my = cx / sc - self:GetLeft(), cy / sc - self:GetBottom()
        local x = karte.mx + (my - self:GetHeight() / 2) / karte.k
        local y = karte.my - (mx - self:GetWidth() / 2) / karte.k
        local vx, vy, vz = kamVorne()
        local z = karte.mz or K.z
        K.x, K.y, K.z = x - vx * 14, y - vy * 14, z + 1 - vz * 14
    end)
    karte:SetScript("OnUpdate", function(self, el)
        self.t = (self.t or 0) + el
        if self.t < 0.2 then return end
        self.t = 0
        local k = self.k
        if K.an and k then
            local sx = feld:GetWidth() / 2 - (K.y - self.my) * k
            local sy = feld:GetHeight() / 2 + (K.x - self.mx) * k
            sx = math.max(6, math.min(feld:GetWidth() - 6, sx))
            sy = math.max(6, math.min(feld:GetHeight() - 6, sy))
            self.kam:ClearAllPoints()
            self.kam:SetPoint("CENTER", feld, "BOTTOMLEFT", sx, sy)
            if self.kam.SetRotation then self.kam:SetRotation(K.gier) end -- Pfeil zeigt nach oben = Norden = Gier 0
            self.kam:Show()
        else
            self.kam:Hide()
        end
    end)
    karte:Hide()
end

function E.karteZeichnen()
    if not karte or not karte:IsShown() then return end
    local feld = karte.feld
    local w, h = feld:GetWidth(), feld:GetHeight()
    local minX, maxX, minY, maxY, sz, n = nil, nil, nil, nil, 0, 0
    for _, t in pairs(E.teile) do
        minX, maxX = math.min(minX or t.x, t.x), math.max(maxX or t.x, t.x)
        minY, maxY = math.min(minY or t.y, t.y), math.max(maxY or t.y, t.y)
        sz, n = sz + t.z, n + 1
    end
    for _, pf in pairs(E.pfade or {}) do
        for _, pt in ipairs(pf.punkte) do
            minX, maxX = math.min(minX or pt[1], pt[1]), math.max(maxX or pt[1], pt[1])
            minY, maxY = math.min(minY or pt[2], pt[2]), math.max(maxY or pt[2], pt[2])
            if n == 0 then sz = pt[3] end
        end
    end
    if n == 0 and minX then n = 1 end
    for _, p in ipairs(karte.punkte) do p:Hide() end
    karte.wp = karte.wp or {}
    for _, t in ipairs(karte.wp) do t:Hide() end
    if n == 0 then
        karte.k = nil
        karte.leer:Show()
        karte.massstab:SetText("")
        return
    end
    karte.leer:Hide()
    local spanne = math.max(maxX - minX, maxY - minY, 20) * 1.2
    local k = math.min(w, h) / spanne
    karte.k, karte.mx, karte.my, karte.mz = k, (minX + maxX) / 2, (minY + maxY) / 2, sz / n
    karte.massstab:SetText(string.format("|cff888888Breite %d m · Klick wählt, Doppelklick zeigt|r", math.floor(w / k + 0.5)))
    local mehr, i = E.mehr or {}, 0
    for id, t in pairs(E.teile) do
        i = i + 1
        local p = karte.punkte[i]
        if not p then
            p = CreateFrame("Button", nil, feld)
            p.tex = p:CreateTexture(nil, "ARTWORK")
            p.tex:SetAllPoints()
            p.tex:SetTexture("Interface\\Buttons\\WHITE8X8")
            p:SetScript("OnClick", function(self) E.teilKlick(self.id) end)
            p:SetScript("OnDoubleClick", function(self) E.auswahl, E.mehr = self.id, {}; szeneZeigen(); E.fokus() end)
            p:SetScript("OnEnter", function(self)
                local tt = E.teile[self.id]
                if not tt then return end
                GameTooltip:SetOwner(self, "ANCHOR_TOP")
                GameTooltip:AddLine(string.format("#%d %s", self.id, tt.name))
                GameTooltip:AddLine(string.format("Ebene %d · %d° · Größe %.2f", tt.ebene or 1, tt.grad, tt.scale), 1, 1, 1)
                GameTooltip:Show()
            end)
            p:SetScript("OnLeave", function() GameTooltip:Hide() end)
            karte.punkte[i] = p
        end
        p.id = id
        local r = (t.art == 1 and 0.7 or E.radien[t.entry] or 1) * (t.scale or 1)
        local d = math.max(5, math.min(40, 2 * r * k))
        p:SetWidth(d)
        p:SetHeight(d)
        p:ClearAllPoints()
        p:SetPoint("CENTER", feld, "BOTTOMLEFT", w / 2 - (t.y - karte.my) * k, h / 2 + (t.x - karte.mx) * k)
        local eb = t.ebene or 1
        if id == E.auswahl then p.tex:SetVertexColor(1, 0.85, 0.2, 1)
        elseif mehr[id] then p.tex:SetVertexColor(1, 0.7, 0.1, 0.8)
        elseif E.ebeneAus(eb) then p.tex:SetVertexColor(0.4, 0.4, 0.4, 0.5)
        elseif E.ebeneFest(eb) then p.tex:SetVertexColor(0.9, 0.45, 0.35, 0.8)
        else p.tex:SetVertexColor(0.75, 0.8, 0.9, 0.7) end
        p:SetFrameLevel(feld:GetFrameLevel() + (id == E.auswahl and 3 or mehr[id] and 2 or 1))
        p:Show()
    end
    -- Wege: Punkte und alle ~6 px ein Zwischenpunkt
    local wi = 0
    local function wpunkt(x, y, groesse, wahl)
        wi = wi + 1
        local t = karte.wp[wi]
        if not t then
            t = feld:CreateTexture(nil, "OVERLAY")
            t:SetTexture("Interface\\Buttons\\WHITE8X8")
            karte.wp[wi] = t
        end
        t:SetSize(groesse, groesse)
        if wahl then t:SetVertexColor(0.3, 0.8, 1, 1) else t:SetVertexColor(0.5, 0.6, 0.7, 0.8) end
        t:ClearAllPoints()
        t:SetPoint("CENTER", feld, "BOTTOMLEFT", w / 2 - (y - karte.my) * k, h / 2 + (x - karte.mx) * k)
        t:Show()
    end
    for id, pf in pairs(E.pfade or {}) do
        local pt, wahl = pf.punkte, id == E.pfadWahl
        for i = 1, #pt do
            wpunkt(pt[i][1], pt[i][2], 5, wahl)
            local j = i < #pt and i + 1 or (pf.schleife and #pt > 2 and 1 or nil)
            if j and wi < 600 then
                local dx, dy = pt[j][1] - pt[i][1], pt[j][2] - pt[i][2]
                local schritte = math.min(40, math.floor(math.sqrt(dx * dx + dy * dy) * k / 6))
                for s = 1, schritte - 1 do wpunkt(pt[i][1] + dx * s / schritte, pt[i][2] + dy * s / schritte, 2, wahl) end
            end
        end
    end
end

-- ------------------------------------------------------------------ Darsteller-Fenster (E2, SW-518)
-- erscheint links neben den Eigenschaften, wenn genau ein Darsteller ausgewählt ist
local dfenster
local function darstellerBauen()
    dfenster = tafel(root, "Darsteller")
    dfenster:SetWidth(250)
    dfenster:SetHeight(284)
    dfenster:SetPoint("TOPRIGHT", prop, "TOPLEFT", -4, 0)
    dfenster:SetFrameLevel(prop:GetFrameLevel() + 5)
    dfenster.felder = {}
    for i, n in ipairs({ "Aussehen (Anzeige-ID)", "Waffe rechts", "Waffe links", "Fernkampf" }) do
        local l = schrift(dfenster)
        l:SetPoint("TOPLEFT", 12, -34 - (i - 1) * 24)
        l:SetText(n)
        local e = CreateFrame("EditBox", "SWEditorDarsteller" .. i, dfenster, "InputBoxTemplate")
        e:SetWidth(70)
        e:SetHeight(20)
        e:SetPoint("TOPRIGHT", -14, -30 - (i - 1) * 24)
        e:SetAutoFocus(false)
        e:SetNumeric(true)
        e:SetScript("OnEnterPressed", function(self) self:ClearFocus(); E.darstellerUebernehmen() end)
        e:SetScript("OnEscapePressed", function(self) self:ClearFocus() end)
        dfenster.felder[i] = e
    end
    local function wahl(y, titel, wert)
        local l = schrift(dfenster)
        l:SetPoint("TOPLEFT", 12, y - 4)
        l:SetText(titel)
        local t = schrift(dfenster, "GameFontHighlightSmall")
        t:SetPoint("TOPRIGHT", -40, y - 4)
        t:SetJustifyH("RIGHT")
        local zurueck = knopf(dfenster, "<", 22, function() wert(-1) end)
        zurueck:SetHeight(18)
        zurueck:SetPoint("TOPRIGHT", -150, y)
        local weiter = knopf(dfenster, ">", 22, function() wert(1) end)
        weiter:SetHeight(18)
        weiter:SetPoint("TOPRIGHT", -12, y)
        return t
    end
    dfenster.haltung = wahl(-130, "Haltung", function(d)
        local i = dfenster.hIndex or 1
        dfenster.hIndex = (i - 1 + d) % #HALTUNGEN + 1
        dfenster.haltung:SetText(HALTUNGEN[dfenster.hIndex][2])
        E.darstellerUebernehmen()
    end)
    dfenster.fraktion = wahl(-154, "Fraktion", function(d)
        dfenster.fWert = ((dfenster.fWert or 0) + d) % 5
        dfenster.fraktion:SetText(FRAKTIONEN[dfenster.fWert])
        E.darstellerUebernehmen()
    end)
    dfenster.weg = wahl(-178, "Weg", function(d)
        local ids = { 0 }
        for id in pairs(E.pfade) do ids[#ids + 1] = id end
        table.sort(ids)
        local i = 1
        for k, id in ipairs(ids) do if id == (dfenster.wegWert or 0) then i = k end end
        dfenster.wegWert = ids[(i - 1 + d) % #ids + 1]
        senden(string.format("DWEG %d %d", dfenster.nr, dfenster.wegWert))
    end)
    local probe = knopf(dfenster, "Probe", 70, function() senden("PROBE " .. dfenster.nr) end)
    probe:SetPoint("BOTTOMLEFT", 12, 36)
    local ok = knopf(dfenster, "Übernehmen", 110, function() E.darstellerUebernehmen() end)
    ok:SetPoint("BOTTOMRIGHT", -12, 36)
    local tipp = schrift(dfenster)
    tipp:SetPoint("BOTTOMLEFT", 12, 10)
    tipp:SetPoint("RIGHT", -10, 0)
    tipp:SetText("|cff888888Leer/0 = wie Vorlage. Waffen als Gegenstands-\nnummer, z. B. 1899 (Schwert), 2489 (Zweihänder).|r")
end

function E.darstellerZeigen()
    if not root then return end
    local g = gruppe()
    local t = #g == 1 and E.teile[g[1]]
    if not t or t.art ~= 1 then
        if dfenster then dfenster:Hide() end
        return
    end
    if not dfenster then darstellerBauen() end
    dfenster.nr = g[1]
    local werte = { t.anzeige, t.w1, t.w2, t.w3 }
    for i, e in ipairs(dfenster.felder) do
        if not e:HasFocus() then e:SetText((werte[i] or 0) > 0 and tostring(werte[i]) or "") end
    end
    dfenster.hIndex = 1
    for i, h in ipairs(HALTUNGEN) do if h[1] == (t.haltung or 0) then dfenster.hIndex = i end end
    dfenster.haltung:SetText(HALTUNGEN[dfenster.hIndex][2])
    dfenster.fWert = t.fraktion or 0
    dfenster.fraktion:SetText(FRAKTIONEN[dfenster.fWert])
    dfenster.wegWert = t.weg or 0
    local pf = E.pfade[dfenster.wegWert]
    dfenster.weg:SetText(pf and pf.name or (dfenster.wegWert > 0 and "?" or "keiner"))
    dfenster:Show()
end

function E.darstellerUebernehmen()
    if not dfenster or not dfenster.nr then return end
    local w = {}
    for i, e in ipairs(dfenster.felder) do w[i] = tonumber(e:GetText()) or 0 end
    senden(string.format("DWERTE %d %d %d %d %d %d %d", dfenster.nr, w[1], w[2], w[3], w[4], HALTUNGEN[dfenster.hIndex or 1][1],
        dfenster.fWert or 0))
end

function E.uebersichtUmschalten()
    if not root then return end
    if not karte then karteBauen() end
    if karte:IsShown() then karte:Hide() else karte:Show() end
    db().uebersicht = karte:IsShown()
    if karte:IsShown() then root.karteKnopf:LockHighlight() else root.karteKnopf:UnlockHighlight() end
    E.karteZeichnen()
end

kamFrame:SetScript("OnUpdate", function(self, el)
    if not K.an then return end
    if el > 0.1 then el = 0.1 end
    -- Abstand zur Bildmitte: nur fürs Tempo, und Blickpunkt für die Drohne
    self.t = (self.t or 0) + el
    if self.t >= 0.2 then
        self.t = 0
        local x, y, z = blickpunkt()
        if x then
            local d = math.sqrt((x - K.x) ^ 2 + (y - K.y) ^ 2 + (z - K.z) ^ 2)
            K.abstand = (K.abstand or d) * 0.5 + d * 0.5
            K.blick = { x, y, z }
        end
    end
    -- Maus
    local r = K.rechts
    if r then
        local dx, dy
        if r.fang then
            dx, dy = SW_MausFang(2)
        else
            local cx, cy, es = mausPixel()
            dx, dy = (cx - r.x) / es, -(cy - r.y) / es
            r.x, r.y = cx, cy
        end
        dx, dy = dx or 0, dy or 0
        r.weg = r.weg + math.abs(dx) + math.abs(dy)
        if r.weg >= 6 then
            K.gier = K.gier - dx * 0.004
            K.nick = math.max(-1.5, math.min(1.5, K.nick - dy * 0.004))
        end
    end
    local m = K.mitte
    if m then
        local cx, cy, es = mausPixel()
        local dx, dy = (cx - m.x) / es, (cy - m.y) / es -- WoW: y nach oben
        m.x, m.y = cx, cy
        if m.schieben then -- Welt greifen und ziehen
            local s, sg, cg = math.max(m.d, 5) / 500, math.sin(K.gier), math.cos(K.gier)
            K.x = K.x - (sg * dx + cg * dy) * s
            K.y = K.y - (-cg * dx + sg * dy) * s
        elseif dx ~= 0 or dy ~= 0 then
            umPunkt(m.P, -dx * 0.006, -dy * 0.006)
        end
    end
    -- Tasten
    local t = K.tasten
    local v = kamTempo()
    local vor = (t.vor and 1 or 0) - (t.zurueck and 1 or 0)
    local seit = (t.rechts and 1 or 0) - (t.links and 1 or 0)
    local sg, cg = math.sin(K.gier), math.cos(K.gier)
    if r and r.weg >= 6 then -- fliegen in Blickrichtung (wie Unity/Unreal), Q/E runter/hoch
        v = v * K.flugTempo
        local fx, fy, fz = kamVorne()
        local hoch = (t.drehR and 1 or 0) - (t.drehL and 1 or 0) + (t.hoch and 1 or 0) - (t.runter and 1 or 0)
        K.x = K.x + (fx * vor + sg * seit) * v * el
        K.y = K.y + (fy * vor - cg * seit) * v * el
        K.z = K.z + (fz * vor + hoch) * v * el
    else
        if vor ~= 0 or seit ~= 0 then -- schieben über den Boden in Bildschirmrichtung
            local n = (vor ~= 0 and seit ~= 0) and 0.7071 or 1
            local ddx = (cg * vor + sg * seit) * v * el * n -- rechts = (sin, -cos): y zeigt nach Westen
            local ddy = (sg * vor - cg * seit) * v * el * n
            K.x, K.y = K.x + ddx, K.y + ddy
            if K.qePunkt then K.qePunkt[1], K.qePunkt[2] = K.qePunkt[1] + ddx, K.qePunkt[2] + ddy end
        end
        local hoch = (t.hoch and 1 or 0) - (t.runter and 1 or 0)
        if hoch ~= 0 then K.z = K.z + hoch * v * 0.7 * el end
        local dreh = (t.drehL and 1 or 0) - (t.drehR and 1 or 0)
        if dreh ~= 0 then
            if not K.qePunkt then
                local x, y, z = blickpunkt()
                K.qePunkt = x and { x, y, z } or { K.x, K.y, K.z }
            end
            umPunkt(K.qePunkt, dreh * 1.5 * el, 0)
        end
    end
    SW_FreiKamera(1, K.x, K.y, K.z, K.gier, K.nick)
    -- Drohne nachziehen (Server zeigt Objekte nur im Umkreis der Figur)
    self.s = (self.s or 0) + el
    if self.s >= 1 and K.blick then
        self.s = 0
        local l, b = K.kamLetzt, K.blick
        if not l or (l[1] - b[1]) ^ 2 + (l[2] - b[2]) ^ 2 > 400 then
            K.kamLetzt = { b[1], b[2] }
            senden(string.format("KAM %.1f %.1f %.1f", b[1], b[2], b[3]))
        end
    end
end)

function E.kameraFrei(an)
    if not an then
        K.an = false
        K.tasten, K.rechts, K.mitte, K.qePunkt = {}, nil, nil, nil
        kamFrame:Hide()
        if SW_MausFang then SW_MausFang(0) end
        if SW_FreiKamera then SW_FreiKamera(0) end
        return false
    end
    if not (SW_FreiKamera and SW_Kamera) then return false end
    local x, y, z, dx, dy = SW_Kamera()
    if not x then return false end
    K.gier = math.atan2(dy, dx)
    K.nick = -0.95 -- gut 50° von oben
    K.x, K.y, K.z = x - 12 * math.cos(K.gier), y - 12 * math.sin(K.gier), z + 22
    K.tasten, K.rechts, K.mitte, K.qePunkt, K.kamLetzt, K.blick, K.abstand = {}, nil, nil, nil, nil, nil, 40
    K.an = SW_FreiKamera(1, K.x, K.y, K.z, K.gier, K.nick) and true or false
    if K.an then kamFrame:Show() end
    return K.an
end

-- Strategie-Kamera wie in WC3: weit heraus, steil von oben auf die Drohne. Die Ansicht davor liegt in Ansicht 5
-- (SaveView/SetView) und kommt beim Beenden zurück. Die Drohne in Bodennähe halten: das Fadenkreuz ist der Setzpunkt.
local kameraUhr = CreateFrame("Frame")
kameraUhr:Hide()
kameraUhr:SetScript("OnUpdate", function(self, el)
    self.rest = self.rest - el
    if self.rest <= 0 then
        MoveViewUpStop()
        self:Hide()
    end
end)
function E.draufsicht()
    if K.an then -- freie Kamera: steil über den Bodenpunkt in der Bildmitte
        local x, y, z = blickpunkt()
        if x then umPunkt({ x, y, z }, 0, -1.3 - K.nick) else K.nick = -1.3 end
        return
    end
    SetCVar("cameraDistanceMaxFactor", 2)
    CameraZoomOut(50)
    MoveViewUpStart(1)
    kameraUhr.rest = 2.5
    kameraUhr:Show()
end

local function modusAn()
    E.an = true
    CloseAllWindows()
    UIParent:Hide()
    root:SetScale(UIParent:GetScale())
    root:Show()
    E.kameraVorher = GetCVar("cameraDistanceMaxFactor")
    SaveView(5)
    if SWEditorDB.drohnenKamera or not E.kameraFrei(true) then E.draufsicht() end
    E.bindungen()
    E.rasterSenden()
    E.zufallSenden()
    meldung(K.an and "Freie Kamera: W/A/S/D schieben · rechte Maus halten = umsehen + fliegen · Mausrad-Klick kreisen (Umschalt: schieben) · Rad zoomt · F Auswahl"
        or (SW_FreiKamera and "Editor an – Drohnen-Kamera (oben auf „Kamera: frei“ umschalten)."
            or "Editor an – OHNE freie Kamera: die Silberwacht-DLL ist alt. Spiel ganz beenden und neu starten."), not K.an)
end

-- Tastenkürzel nur im Editor (Override-Bindungen gehören root)
function E.bindungen()
    if InCombatLockdown() then return end
    ClearOverrideBindings(root)
    if K.an then
        -- freie Kamera: die Figur bleibt stehen, die Tasten bewegen nur die Kamera
        for taste, b in pairs({ W = "SWE_VOR", S = "SWE_ZURUECK", A = "SWE_LINKS", D = "SWE_RECHTS", Q = "SWE_DREHL",
                                E = "SWE_DREHR", SPACE = "SWE_HOCH", X = "SWE_RUNTER", UP = "SWE_VOR", DOWN = "SWE_ZURUECK",
                                LEFT = "SWE_LINKS", RIGHT = "SWE_RECHTS", MOUSEWHEELUP = "SWE_REIN", MOUSEWHEELDOWN = "SWE_RAUS" }) do
            SetOverrideBinding(root, true, taste, b)
        end
    else
        -- Drohne: A/D seitlich statt drehen, Q/E drehen – die Kamera bleibt hinter der Drohne, W ist bildschirm-hoch
        SetOverrideBinding(root, true, "A", "STRAFELEFT")
        SetOverrideBinding(root, true, "D", "STRAFERIGHT")
        SetOverrideBinding(root, true, "Q", "TURNLEFT")
        SetOverrideBinding(root, true, "E", "TURNRIGHT")
    end
    SetOverrideBindingClick(root, true, "F", K.an and "SWEditorTasteFokus" or "SWEditorKnopfAbsetzen")
    flaecheZeigen()
    if SW_MausBoden then
        root.maus:Hide() -- Vorschau folgt der Maus, der Zielkreis wird nicht gebraucht
    else
        root.maus:Show()
        SetOverrideBindingClick(root, true, "G", "SWEditorKnopfMaus")
    end
    SetOverrideBindingClick(root, true, "R", "SWEditorTasteDrehL")
    SetOverrideBindingClick(root, true, "SHIFT-R", "SWEditorTasteDrehR")
    SetOverrideBindingClick(root, true, "CTRL-MOUSEWHEELUP", "SWEditorTasteDrehL")
    SetOverrideBindingClick(root, true, "CTRL-MOUSEWHEELDOWN", "SWEditorTasteDrehR")
    SetOverrideBindingClick(root, true, "SHIFT-MOUSEWHEELUP", "SWEditorTasteGroesser")
    SetOverrideBindingClick(root, true, "SHIFT-MOUSEWHEELDOWN", "SWEditorTasteKleiner")
    for _, k in ipairs({ "+", "=", "NUMPADPLUS" }) do SetOverrideBindingClick(root, true, k, "SWEditorTasteGroesser") end
    for _, k in ipairs({ "-", "NUMPADMINUS" }) do SetOverrideBindingClick(root, true, k, "SWEditorTasteKleiner") end
    SetOverrideBindingClick(root, true, "DELETE", "SWEditorKnopfWeg")
    SetOverrideBindingClick(root, true, "CTRL-Z", "SWEditorKnopfRueck")
    SetOverrideBindingClick(root, true, "CTRL-Y", "SWEditorKnopfVor")
    SetOverrideBindingClick(root, true, "CTRL-D", "SWEditorKnopfDoppel")
end

function E.kameraUmschalten()
    if K.an then
        E.kameraFrei(false)
        SWEditorDB.drohnenKamera = true
        E.draufsicht()
    else
        SWEditorDB.drohnenKamera = nil
        if not E.kameraFrei(true) then meldung("Freie Kamera braucht die neue Silberwacht-DLL (Client neu starten).", true) end
    end
    if root.kamKnopf then root.kamKnopf:SetText(K.an and "Kamera: frei" or "Kamera: Drohne") end
    E.bindungen()
end

local function modusAus()
    E.an = false
    E.kameraFrei(false)
    E.geist = nil
    E.phase = nil
    if root and root.flaeche then root.flaeche:Hide() end
    if root then
        if not InCombatLockdown() then ClearOverrideBindings(root) end
        root:Hide()
    end
    UIParent:Show()
    if E.kameraVorher then
        MoveViewUpStop()
        SetCVar("cameraDistanceMaxFactor", E.kameraVorher)
        SetView(5)
        E.kameraVorher = nil
    end
    print("|cffffd200Szenen-Editor beendet.|r")
end

-- Esc: Spielmenü (unsichtbar, da UIParent aus) gleich wieder zu; Auswahl aufheben, ohne Auswahl Editor beenden
-- (ToggleGameMenu blendet bei ausgeblendeter Oberfläche zuerst UIParent wieder ein – das wird hier zurückgenommen)
hooksecurefunc("ToggleGameMenu", function()
    if not E.an then return end
    if GameMenuFrame:IsShown() then HideUIPanel(GameMenuFrame) end
    if E.zielAktiv then -- Esc hat nur den Zielkreis abgebrochen
        E.zielAktiv = false
        E.wartetAufNeues = false
        UIParent:Hide()
    elseif E.geist then
        E.geistWeg()
        meldung("Vorschau weg.")
        UIParent:Hide()
    elseif E.auswahl then
        E.auswahl = nil
        szeneZeigen()
        UIParent:Hide()
    else
        E.ausschalten()
    end
end)

local ev = CreateFrame("Frame"); SWEditorEv = ev
ev:RegisterEvent("CHAT_MSG_ADDON")
ev:RegisterEvent("PLAYER_REGEN_DISABLED")
ev:SetScript("OnEvent", function(_, event, prefix, nachricht)
    if event == "PLAYER_REGEN_DISABLED" then
        if E.an then
            ClearOverrideBindings(root) -- vor der Kampfsperre
            E.ausschalten()
        end
        return
    end
    if prefix ~= PREFIX then return end
    local art, rest = nachricht:match("^(%S+)%s*(.*)$")
    if art == "AN" then
        modusAn()
    elseif art == "AUS" then
        modusAus()
    elseif art == "F" then
        E.zielAktiv = false
        E.wartetAufNeues = false
        if E.an then meldung(rest, true) else print("|cffff6060Szenen-Editor: " .. rest .. "|r") end
    elseif art == "K" then
        local entry, name = rest:match("^(%-?%d+)%s+(.*)$")
        if entry then E.suchErgebnis = E.suchErgebnis or {}; table.insert(E.suchErgebnis, { tonumber(entry), name }) end
    elseif art == "KE" then
        local n, gesamt, ab = rest:match("^(%d+) (%d+) (%d+)$")
        if gesamt then -- Kategorie (Teil ab „ab“)
            local neu = E.suchErgebnis or {}; E.suchErgebnis = {}
            if tonumber(ab) == 0 then E.katalog = neu else for _, k in ipairs(neu) do table.insert(E.katalog, k) end end
            E.katGesamt, E.katLaedt = tonumber(gesamt), false
            if root then katalogZeigen() end
        else
            E.katalog = E.suchErgebnis or {}; E.suchErgebnis = nil
            if E.sucheEinheiten then E.einheiten, E.sucheEinheiten = E.katalog, nil end
            E.katSeite, E.katGesamt = 0, nil
            if root then katalogZeigen() end
            meldung(#E.katalog == 0 and "Nichts gefunden." or (#E.katalog .. " Treffer" .. (#E.katalog >= 40 and " (nur die ersten 40)" or "")))
        end
    elseif art == "KM" then
        local entry, hr, zm, pfad = rest:match("^(%-?%d+) (%S+) (%S+) (.+)$")
        if entry then
            E.modelle[tonumber(entry)] = pfad
            E.masse = E.masse or {}
            E.masse[tonumber(entry)] = { tonumber(hr) or 1, tonumber(zm) or 0 }
            if vorschau and vorschau.entry == tonumber(entry) then vorschauSetzen() end
        end
    elseif art == "LE" then
        E.teile = {}
        if root then szeneZeigen() end
    elseif art == "T" then
        local id, entry, x, y, z, grad, scale, ebene, teilArt, name = rest:match("^(%d+) (%d+) (%S+) (%S+) (%S+) (%d+) (%S+) (%d+) (%d+) (.*)$")
        if id then
            id = tonumber(id)
            E.teile[id] = { entry = tonumber(entry), x = tonumber(x), y = tonumber(y), z = tonumber(z), grad = tonumber(grad),
                            scale = tonumber(scale), ebene = tonumber(ebene), art = tonumber(teilArt), name = name }
            E.zielAktiv = false
            if E.wartetAufNeues then
                E.wartetAufNeues = false
                E.auswahl = id
                meldung("Gesetzt: " .. name)
            end
            if root then szeneZeigen() end
        end
    elseif art == "M" then
        meldung(rest)
    elseif art == "R" then
        local entry, r = rest:match("^(%d+) (%S+)$")
        if entry then E.radien[tonumber(entry)] = tonumber(r) end
    elseif art == "GP" then
        local x, y, z, grad = rest:match("^(%S+) (%S+) (%S+) (%d+)$")
        if x and E.geist then E.geist.pos = { tonumber(x), tonumber(y), tonumber(z) }; E.geist.grad = tonumber(grad) end
    elseif art == "G" then
        if rest == "-" then
            if E.geist then meldung("") end
            E.geist = nil
            E.phase = nil
        else
            local entry, nr, grad, scale, ok, text = rest:match("^(%-?%d+) (%d+) (%d+) (%S+) (%d) ?(.*)$")
            if entry then
                local pos = E.geist and E.geist.entry == tonumber(entry) and E.geist.pos or nil
                E.geist = { entry = tonumber(entry), nr = tonumber(nr), grad = tonumber(grad), scale = tonumber(scale),
                            ok = ok == "1", text = text, pos = pos }
                if not E.phase then E.phase = "folgen" end
                if E.phase == "folgen" or E.phase == "drueck" then geistMelden() else phaseMelden() end
            end
        end
    elseif art == "SZ" then
        if rest == "-" then
            E.szene = nil
            if root then root.szKnopf:SetText("Szene: – (wählen)") end
        else
            local id, aktiv, _, name = rest:match("^(%d+) (%d) (%d+) (.*)$")
            E.szene = tonumber(id)
            if root then root.szKnopf:SetText("Szene: " .. (name or "?") .. (aktiv == "1" and " ●" or "")) end
        end
        E.auswahl, E.mehr = nil, {}
        E.pfade, E.pfadWahl, E.pfadModus = {}, nil, nil
    elseif art == "SL" then
        local id, aktiv, map, n, name = rest:match("^(%d+) (%d) (%d+) (%d+) (.*)$")
        if id then
            E.szenenNeu = E.szenenNeu or {}
            table.insert(E.szenenNeu, { id = tonumber(id), aktiv = aktiv == "1", map = tonumber(map), teile = tonumber(n), name = name })
        end
    elseif art == "SLE" then
        E.szenen = E.szenenNeu or {}
        E.szenenNeu = nil
        fensterZeigen()
    elseif art == "VL" then
        local v, zeit, n = rest:match("^(%d+) (%d+) (%d+)$")
        if v then
            E.versNeu = E.versNeu or {}
            table.insert(E.versNeu, { version = tonumber(v), zeit = tonumber(zeit), teile = tonumber(n) })
        end
    elseif art == "VLE" then
        E.versionen = E.versNeu or {}
        E.versNeu = nil
        fensterZeigen()
    elseif art == "U" then
        local r, v = rest:match("^(%d+) (%d+)$")
        if root and r then
            root.rueck:SetText(r == "0" and "Rückgängig" or ("Rückgängig (" .. r .. ")"))
            root.vor:SetText(v == "0" and "Wiederholen" or ("Wiederholen (" .. v .. ")"))
        end
    elseif art == "TD" then -- Darsteller-Werte (nach T)
        local w = {}
        for x in rest:gmatch("%d+") do w[#w + 1] = tonumber(x) end
        local t = E.teile[w[1] or -1]
        if t then
            t.anzeige, t.w1, t.w2, t.w3, t.haltung, t.fraktion, t.weg = w[2], w[3], w[4], w[5], w[6], w[7], w[8]
            if root and E.darstellerZeigen then E.darstellerZeigen() end
        end
    elseif art == "PL" then
        E.pfadeNeu = {}
    elseif art == "PF" then
        local id, pa, sch, name = rest:match("^(%d+) (%d) (%d) (.*)$")
        if id and E.pfadeNeu then E.pfadeNeu[tonumber(id)] = { id = tonumber(id), art = tonumber(pa), schleife = sch == "1", name = name, punkte = {} } end
    elseif art == "PP" then
        local id, x, y, z = rest:match("^(%d+) (%S+) (%S+) (%S+)$")
        local pf = id and E.pfadeNeu and E.pfadeNeu[tonumber(id)]
        if pf then table.insert(pf.punkte, { tonumber(x), tonumber(y), tonumber(z) }) end
    elseif art == "PLE" then
        E.pfade, E.pfadeNeu = E.pfadeNeu or {}, nil
        if E.pfadModus and not E.pfade[E.pfadModus] then E.pfadModus = nil end
        if root then E.wegeZeigen() end
    elseif art == "PW" then -- neuer Weg: gleich abstecken
        E.pfadWahl, E.pfadModus = tonumber(rest), tonumber(rest)
        if root then E.wegeZeigen() end
    elseif art == "EB" then -- Ebenen: ausgeblendet, gesperrt (Bitmasken), aktuelle Ebene
        local aus, fest, akt = rest:match("^(%d+) (%d+) (%d+)$")
        if aus then
            E.ebAus, E.ebFest, E.ebAkt = tonumber(aus), tonumber(fest), tonumber(akt)
            if root then szeneZeigen() end
        end
    elseif art == "GW" then -- Kopie einer Gruppe: die Kopie ist jetzt ausgewählt
        local erst = true
        E.mehr = {}
        for n in rest:gmatch("%d+") do
            if erst then E.auswahl, erst = tonumber(n), false else E.mehr[tonumber(n)] = true end
        end
        if root then szeneZeigen() end
    elseif art == "X" then
        local id = tonumber(rest)
        E.teile[id or -1] = nil
        if id then E.mehr[id] = nil end
        if E.auswahl == id then
            E.auswahl = next(E.mehr)
            if E.auswahl then E.mehr[E.auswahl] = nil end
        end
        if root then szeneZeigen() end
    end
end)

SLASH_SWEDITOR1 = "/editor"
SLASH_SWEDITOR2 = "/szene"
SlashCmdList["SWEDITOR"] = function()
    if E.an then E.ausschalten() else E.einschalten() end
end

SWEditor = E -- für Tests (/run) und spätere Stufen
