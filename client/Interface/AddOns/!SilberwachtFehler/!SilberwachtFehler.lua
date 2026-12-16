-- Silberwacht – Fehlerprotokoll (Client-Berichte, 30.11.2026)
--
-- Sammelt Lua-Fehler (vollständige Meldung und Aufrufstapel) und blockierte Aktionen (ADDON_ACTION_BLOCKED/FORBIDDEN,
-- MACRO_ACTION_BLOCKED) in SilberwachtFehlerDB. WoW schreibt die Datei beim Ausloggen und bei /reload nach
-- WTF\Account\<Konto>\SavedVariables\!SilberwachtFehler.lua; der Beschleuniger (dinput8.dll) schickt sie beim nächsten
-- Spielstart mit den übrigen Logs an den Server. Gleiche Fehler werden gezählt statt wiederholt.
-- Der Name beginnt mit „!“, damit WoW dieses Addon vor allen anderen lädt – so landen auch Ladefehler anderer Addons hier.
-- Blizzards Fehleranzeige bleibt unverändert (der bisherige Fehlerhandler wird weiter aufgerufen).

local MAX_EINTRAEGE = 400          -- verschiedene Fehler; darüber fallen die am längsten nicht gesehenen weg
local AUFBEWAHREN = 14 * 86400     -- Sekunden: ältere Einträge fallen beim Laden weg

SilberwachtFehlerDB = SilberwachtFehlerDB or {}

local function db()
	local d = SilberwachtFehlerDB
	d.fehler = d.fehler or {}
	return d
end

local function aufraeumen()
	local d, jetzt, n = db(), time(), 0
	for k, e in pairs(d.fehler) do
		if type(e) ~= "table" or (e.zuletzt_t or 0) < jetzt - AUFBEWAHREN then d.fehler[k] = nil else n = n + 1 end
	end
	while n > MAX_EINTRAEGE do
		local alt, altT
		for k, e in pairs(d.fehler) do if not altT or e.zuletzt_t < altT then alt, altT = k, e.zuletzt_t end end
		d.fehler[alt] = nil
		n = n - 1
	end
end

local eigen = false   -- Fehler im Protokoll selbst nicht wieder protokollieren
local function merken(art, meldung, stapel)
	if eigen then return end
	eigen = true
	local ok = pcall(function()
		local d = db()
		meldung = tostring(meldung or "?")
		local key = art .. ":" .. meldung
		local e = d.fehler[key]
		local jetzt = time()
		if e then
			e.anzahl = (e.anzahl or 1) + 1
			e.zuletzt, e.zuletzt_t = date("%Y-%m-%d %H:%M:%S"), jetzt
		else
			local _, _, _, toc = GetBuildInfo()
			d.fehler[key] = {
				art = art, meldung = meldung, stapel = stapel or "",
				anzahl = 1, zuerst = date("%Y-%m-%d %H:%M:%S"), zuletzt = date("%Y-%m-%d %H:%M:%S"), zuletzt_t = jetzt,
				charakter = UnitName and UnitName("player") or "", realm = GetRealmName and GetRealmName() or "",
				zone = GetRealZoneText and GetRealZoneText() or "", ui = toc,
			}
			aufraeumen()
		end
	end)
	eigen = false
	return ok
end

-- Lua-Fehler: eigenen Handler vor den bisherigen setzen
local bisher = geterrorhandler()
seterrorhandler(function(msg, ...)
	merken("lua", msg, debugstack(2, 40, 20))
	if bisher then return bisher(msg, ...) end
end)

local f = CreateFrame("Frame")
f:RegisterEvent("ADDON_LOADED")
f:RegisterEvent("ADDON_ACTION_BLOCKED")
f:RegisterEvent("ADDON_ACTION_FORBIDDEN")
f:RegisterEvent("MACRO_ACTION_BLOCKED")
f:SetScript("OnEvent", function(self, event, a1, a2)
	if event == "ADDON_LOADED" then
		if a1 == "!SilberwachtFehler" then
			local d = db()
			d.sitzungen = (d.sitzungen or 0) + 1
			d.letzte_sitzung = date("%Y-%m-%d %H:%M:%S")
			aufraeumen()
		end
		return
	end
	-- blockierte/verbotene Aktion: a1 = Addon, a2 = Funktion
	merken(event == "MACRO_ACTION_BLOCKED" and "makro" or "blockiert", tostring(a1) .. " → " .. tostring(a2) .. " (" .. event .. ")", debugstack(2, 20, 10))
end)

SLASH_SILBERWACHTFEHLER1 = "/fehler"
SlashCmdList["SILBERWACHTFEHLER"] = function(msg)
	local d, n, summe = db(), 0, 0
	for _, e in pairs(d.fehler) do n = n + 1; summe = summe + (e.anzahl or 1) end
	if strtrim(msg or "") == "test" then
		merken("test", "Testeintrag von /fehler test " .. date("%H:%M:%S"), debugstack(1, 5, 0))
		DEFAULT_CHAT_FRAME:AddMessage("|cff9fd0ffSilberwacht:|r Testeintrag gespeichert – nach /reload geht er beim nächsten Start mit.")
		return
	end
	DEFAULT_CHAT_FRAME:AddMessage(format("|cff9fd0ffSilberwacht-Fehlerprotokoll:|r %d verschiedene Fehler (%d insgesamt). Sie gehen beim nächsten Spielstart an die Spielleitung. /fehler test legt einen Testeintrag an.", n, summe))
end
