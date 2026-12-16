-- Silberwacht: eigene Oberflächenteile des Silberwacht-Clients, geladen von FrameXML\MainMenuBar.lua,
-- in der Addon-Liste versteckt und immer eingeschaltet (GlueXML\AddonList.lua).
-- Lose Dateien: kommen über die zentralen Updates und gelten nach /reload (kein Neustart).
SILBERWACHT_UI_VERSION = 21;

-- Schutz gegen Lua-Fehlerkaskaden (15.11.2026, Stand 6).
-- Blizzards Fehleranzeige stolpert in 3.3.5 selbst (UIPanelTemplates.lua: cursorOffset nil) und ruft sich
-- dann bis zum C-Stapelüberlauf rekursiv auf: ~115 Folgefehler je Addon-Fehler, jeder mit
-- LoadAddOn("Blizzard_DebugTools"). Im Streaming-Client kostet das ~100 ms pro Fehler (Ruckler im Kampf).
-- Darum: Fehler, die während der Fehlerbehandlung entstehen, verwerfen, und dieselbe Meldung höchstens
-- einmal pro Sekunde weiterreichen. Die erste Meldung erreicht Blizzards Anzeige wie gewohnt.
do
	local busy, lastMsg, lastAt = false, nil, 0;
	local function SW_InstallErrorGuard()
		local inner = geterrorhandler();
		if ( not inner or inner == SW_ErrorGuard ) then return; end
		SW_ErrorGuard = function(msg, ...)
			if ( busy ) then return; end
			local now = GetTime();
			if ( msg == lastMsg and now - lastAt < 1 ) then return; end
			lastMsg, lastAt = msg, now;
			busy = true;
			pcall(inner, msg, ...);
			busy = false;
		end
		seterrorhandler(SW_ErrorGuard);
	end
	SW_InstallErrorGuard();
	-- falls ein anderes Addon den Handler später ersetzt: einmal nach dem Einloggen nachziehen
	local f = CreateFrame("Frame");
	f:RegisterEvent("PLAYER_ENTERING_WORLD");
	f:SetScript("OnEvent", function(self) self:UnregisterAllEvents(); SW_InstallErrorGuard(); end);
end

-- Streaming-Ladestand im Spielmenü-Tooltip und als Balken am Spielmenü-Knopf.
-- SW_StreamStatus() kommt aus sw-radio.dll, die Werte schreibt der Beschleuniger (dinput8.dll).
-- Ohne die DLLs (voller Client) gibt es die Funktion nicht – dann bleibt alles wie bei Blizzard.
local function SW_Num(v, digits)
	return (gsub(format("%."..(digits or 1).."f", v), "%.", ","));
end
local function SW_Status()
	if ( type(SW_StreamStatus) ~= "function" ) then return nil; end
	local ok, have, total, rate, active, updState, updHave, updTotal, updFiles = pcall(SW_StreamStatus);
	if ( not ok or not have or not total or total <= 0 ) then return nil; end
	return have, total, rate, active, updState, updHave, updTotal, updFiles;
end
function SW_StreamTooltip()
	local have, total, rate, active, updState, updHave, updTotal, updFiles = SW_Status();
	if ( not have ) then return; end
	local gb = 1073741824;
	GameTooltip:AddLine("\n");
	GameTooltip:AddLine(format("Spieldaten: %s von %s GB (%d %%)", SW_Num(have / gb), SW_Num(total / gb), floor(have / total * 100)), 1.0, 1.0, 1.0);
	if ( rate > 0 or active == 1 ) then
		GameTooltip:AddLine(format("Lädt gerade: %s MB/s", SW_Num(rate / 1048576)), 1.0, 1.0, 1.0);
	else
		GameTooltip:AddLine("Lädt gerade: nichts", 1.0, 1.0, 1.0);
	end
	if ( updState == 2 and updTotal > 0 ) then
		GameTooltip:AddLine(format("Update: %s von %s MB (%d %%)", SW_Num(updHave / 1048576, 0), SW_Num(updTotal / 1048576, 0), floor(updHave / updTotal * 100)), 1.0, 1.0, 1.0);
	elseif ( updState == 4 ) then
		GameTooltip:AddLine("Update geladen – /reload übernimmt es", 0.1, 1.0, 0.1);
	elseif ( updState == 3 ) then
		GameTooltip:AddLine("Update geladen – wird beim nächsten Spielstart aktiv", 0.1, 1.0, 0.1);
	elseif ( updState == 1 ) then
		GameTooltip:AddLine("Updates: aktuell", 1.0, 1.0, 1.0);
	else
		GameTooltip:AddLine("Updates: werden gleich geprüft", 1.0, 1.0, 1.0);
	end
	if ( SHOW_NEWBIE_TIPS == "1" ) then
		GameTooltip:AddLine("Spieldaten, die Ihr noch nicht hattet, lädt das Spiel beim ersten Besuch vom Silberwacht-Server und behält sie auf der Festplatte.", NORMAL_FONT_COLOR.r, NORMAL_FONT_COLOR.g, NORMAL_FONT_COLOR.b, 1);
	end
end

-- Balken: nur sichtbar, solange gerade geladen wird (Spieldaten oder ein Update)
local SW_BarDriver = CreateFrame("Frame");
SW_BarDriver.elapsed = 0;
SW_BarDriver:SetScript("OnUpdate", function(self, elapsed)
	self.elapsed = self.elapsed + elapsed;
	if ( self.elapsed < 1 ) then return; end
	self.elapsed = 0;
	if ( not MainMenuMicroButton ) then return; end
	local have, total, rate, active, updState, updHave, updTotal = SW_Status();
	if ( not have ) then
		-- SW_StreamStatus wird erst kurz nach dem Laden der Oberfläche eingehängt: weiter versuchen,
		-- nach 5 Minuten ohne Werte (voller Client ohne Beschleuniger) aufgeben
		self.misses = (self.misses or 0) + 1;
		if ( self.bar ) then self.bar:Hide(); end
		if ( self.misses > 300 ) then self:SetScript("OnUpdate", nil); end
		return;
	end
	self.misses = 0;
	local bar = self.bar;
	if ( not bar ) then
		bar = CreateFrame("StatusBar", "SW_StreamBar", MainMenuMicroButton);
		bar:SetStatusBarTexture("Interface\\TargetingFrame\\UI-StatusBar");
		-- Mikroknöpfe sind 28x58, das Bild sitzt oben (Latenz-Lämpchen bei -34): Balken direkt darunter
		bar:SetPoint("TOPLEFT", MainMenuMicroButton, "TOPLEFT", 5, -54);
		bar:SetPoint("TOPRIGHT", MainMenuMicroButton, "TOPRIGHT", -5, -54);
		bar:SetHeight(3);
		bar:SetMinMaxValues(0, 1);
		bar:SetFrameLevel(MainMenuMicroButton:GetFrameLevel() + 2);
		local bg = bar:CreateTexture(nil, "BACKGROUND");
		bg:SetAllPoints(bar);
		bg:SetTexture(0, 0, 0, 0.7);
		self.bar = bar;
	end
	if ( updState == 2 and updTotal > 0 ) then
		bar:SetStatusBarColor(0.2, 0.6, 1.0);
		bar:SetValue(updHave / updTotal);
		bar:Show();
	elseif ( rate > 0 or active == 1 ) then
		bar:SetStatusBarColor(0.1, 0.9, 0.1);
		bar:SetValue(have / total);
		bar:Show();
	else
		bar:Hide();
	end
end);

-- Updates je nach Art: Addon-Dateien (Status 4) -> Oberfläche automatisch neu laden, sobald es den
-- Spieler nicht stört; DLLs/Archive (Status 3) -> Hinweis, gilt beim nächsten Spielstart.
local SW_Update = CreateFrame("Frame");
SW_Update.elapsed = 0;
local function SW_Msg(text) DEFAULT_CHAT_FRAME:AddMessage("|cff66ccffSilberwacht:|r "..text); end
local function SW_CanReload()
	if ( InCombatLockdown() or UnitAffectingCombat("player") ) then return false; end -- Kampf
	if ( GetCurrentKeyBoardFocus() ) then return false; end                         -- tippt gerade
	if ( UnitCastingInfo("player") or UnitChannelInfo("player") ) then return false; end -- zaubert
	if ( LootFrame and LootFrame:IsShown() ) or ( TradeFrame and TradeFrame:IsShown() ) then return false; end
	if ( MovieFrame and MovieFrame:IsShown() ) or ( CinematicFrame and CinematicFrame:IsShown() ) then return false; end
	return true;
end
StaticPopupDialogs["SILBERWACHT_RELOAD"] = {
	text = "Silberwacht: Ein Oberflächen-Update ist geladen.\nJetzt neu laden, um es zu übernehmen?",
	button1 = "Neu laden",
	button2 = "Später",
	OnAccept = function()
		SilberwachtDB = SilberwachtDB or {};
		SilberwachtDB.reloaded = time();
		ReloadUI();
	end,
	timeout = 0,
	whileDead = 1,
	hideOnEscape = 1,
};
SW_Update:SetScript("OnUpdate", function(self, elapsed)
	self.elapsed = self.elapsed + elapsed;
	if ( self.elapsed < 1 ) then return; end
	self.elapsed = 0;
	local have, total, rate, active, updState = SW_Status();
	if ( not have ) then return; end
	-- erster Blick nach dem Laden ist nur der Ausgangsstand (sonst lädt ein /reload gleich den nächsten aus)
	if ( self.last == nil ) then self.last = updState; return; end
	if ( updState ~= self.last ) then
		if ( updState == 4 ) then
			self.reloadAt = GetTime() + 3;
			SW_Msg("Oberflächen-Update geladen – zum Übernehmen bitte neu laden (/reload).");
		elseif ( updState == 3 ) then
			SW_Msg("Update geladen – wird beim nächsten Spielstart aktiv.");
		end
		self.last = updState;
	end
	if ( self.reloadAt and GetTime() >= self.reloadAt ) then
		-- ReloadUI() ist geschützt: aus einem Zeitgeber aufgerufen blockiert WoW es („Interface-Aktion auf Grund
		-- eines AddOns fehlgeschlagen“). Darum fragen – der Klick auf „Neu laden“ ist eine Spieleraktion.
		if ( SW_CanReload() ) then
			self.reloadAt = nil;
			StaticPopup_Show("SILBERWACHT_RELOAD");
		else
			self.reloadAt = GetTime() + 5; -- später erneut versuchen
		end
	end
end);

-- nach einem automatischen Neuladen kurz bestätigen
local SW_Loaded = CreateFrame("Frame");
SW_Loaded:RegisterEvent("ADDON_LOADED");
SW_Loaded:SetScript("OnEvent", function(self, event, name)
	if ( name ~= "Silberwacht" ) then return; end
	self:UnregisterEvent("ADDON_LOADED");
	if ( SilberwachtDB and SilberwachtDB.reloaded and SilberwachtDB.reloaded > time() - 120 ) then
		SW_Msg(format("Oberfläche aktualisiert (Stand %d).", SILBERWACHT_UI_VERSION));
	end
	if ( SilberwachtDB ) then SilberwachtDB.reloaded = nil; end
end);

-- Vorausladen an Zonengrenzen: Position und Tempo alle 3 s an den Beschleuniger (über sw-radio.dll).
-- 3.3.5 kennt keine Weltkoordinaten in Lua: Kontinentkarte -> Weltkoordinaten über WorldMapArea.dbc.
local SW_CONT = { -- GetCurrentMapContinent() -> Karte, links, rechts, oben, unten
	[1] = { 1, 17066.6, -19733.21, 12799.9, -11733.3 },   -- Kalimdor
	[2] = { 0, 18171.97, -22569.21, 11176.34, -15973.34 }, -- Östliche Königreiche
};
local SW_Hint = CreateFrame("Frame");
SW_Hint.elapsed = 0;
SW_Hint:SetScript("OnUpdate", function(self, elapsed)
	self.elapsed = self.elapsed + elapsed;
	if ( self.elapsed < 3 ) then return; end
	self.elapsed = 0;
	if ( type(SW_StreamHint) ~= "function" ) then return; end
	if ( WorldMapFrame and WorldMapFrame:IsShown() ) then return; end -- Spieler schaut gerade auf die Karte
	-- Im Kampf keine Kartenumschaltung: SetMapToCurrentZone/SetMapZoom aus Addon-Code lösen WORLD_MAP_UPDATE
	-- aus, und Blizzards Zielfenster (WatchFrame_Update) fasst dabei ohne Kampfprüfung seine sicheren
	-- Questgegenstand-Knöpfe an -> „Interface-Aktion auf Grund eines AddOns fehlgeschlagen“.
	if ( InCombatLockdown() or UnitAffectingCombat("player") ) then return; end
	SetMapToCurrentZone();
	local c = GetCurrentMapContinent();
	local e = SW_CONT[c];
	if ( not e ) then return; end
	SetMapZoom(c);
	local px, py = GetPlayerMapPosition("player");
	SetMapToCurrentZone();
	if ( not px or (px == 0 and py == 0) ) then return; end
	local wy = e[2] + px * (e[3] - e[2]);
	local wx = e[4] + py * (e[5] - e[4]);
	local now, vx, vy = GetTime(), 0, 0;
	if ( self.lx and self.lmap == e[1] and now > self.lt ) then
		vx, vy = (wx - self.lx) / (now - self.lt), (wy - self.ly) / (now - self.lt);
		if ( abs(vx) > 100 or abs(vy) > 100 ) then vx, vy = 0, 0; end -- Teleport, kein Laufen
	end
	self.lx, self.ly, self.lt, self.lmap = wx, wy, now, e[1];
	pcall(SW_StreamHint, e[1], wx, wy, vx, vy);
	-- Position je Charakter merken: beim nächsten Login lädt die Charakterauswahl die Umgebung vorab
	if ( type(SW_SavePos) == "function" ) then
		local moved = not self.sx or abs(wx - self.sx) + abs(wy - self.sy) > 60;
		if ( moved or now - (self.st or 0) > 60 ) then
			self.sx, self.sy, self.st = wx, wy, now;
			pcall(SW_SavePos, UnitName("player"), e[1], wx, wy);
		end
	end
end);

-- Neustart beim Erweiterungswechsel (Stand 8, 18.11.2026).
-- Der Server (lua_scripts/SW_Neustart.lua, ausgelöst von docker/sw-erweiterung.sh im Countdown) schickt alle 15 s
-- eine Addon-Nachricht „SWN“: „NEUSTART <sekunden> <phase>“ bzw. „AUS“. Dieses Fenster zeigt die Restzeit. Sobald der
-- Server in der neuen Phase läuft, schließt der Beschleuniger (dinput8.dll) den Client sauber und der Launcher startet
-- ihn neu – mit Intro und Login-Bildschirm der neuen Zeit. „Jetzt beenden“ beendet sofort (ohne Neustart).
do
	local ERA = {
		{ "Ein neues Kapitel beginnt", "Classic" },
		{ "Das Dunkle Portal öffnet sich", "The Burning Crusade" },
		{ "Der Lichkönig erwacht", "Wrath of the Lich King" },
	};
	local function era(ph)
		local a, b = strmatch(ph or "", "^(%d+)_?(%d*)");
		a, b = tonumber(a) or 60, tonumber(b) or 0;
		local cap = (a == 60 or a == 70 or a == 80) and a or (b > 0 and b or a);
		return cap <= 60 and 1 or (cap <= 70 and 2 or 3), cap;
	end

	local f = CreateFrame("Frame", "SilberwachtNeustart", UIParent);
	f:SetWidth(440); f:SetHeight(190);
	f:SetPoint("TOP", 0, -120);
	f:SetFrameStrata("DIALOG");
	f:SetBackdrop({ bgFile = "Interface\\DialogFrame\\UI-DialogBox-Background", edgeFile = "Interface\\DialogFrame\\UI-DialogBox-Border",
		tile = true, tileSize = 32, edgeSize = 32, insets = { left = 11, right = 12, top = 12, bottom = 11 } });
	f:SetMovable(true); f:EnableMouse(true); f:RegisterForDrag("LeftButton");
	f:SetScript("OnDragStart", f.StartMoving); f:SetScript("OnDragStop", f.StopMovingOrSizing);
	f:Hide();
	f.titel = f:CreateFontString(nil, "ARTWORK", "GameFontNormalLarge");
	f.titel:SetPoint("TOP", 0, -22);
	f.zeit = f:CreateFontString(nil, "ARTWORK", "GameFontHighlightLarge");
	f.zeit:SetPoint("TOP", f.titel, "BOTTOM", 0, -8);
	f.text = f:CreateFontString(nil, "ARTWORK", "GameFontHighlight");
	f.text:SetPoint("TOP", f.zeit, "BOTTOM", 0, -10);
	f.text:SetWidth(390); f.text:SetJustifyH("CENTER");

	local jetzt = CreateFrame("Button", nil, f, "UIPanelButtonTemplate");
	jetzt:SetWidth(150); jetzt:SetHeight(24);
	jetzt:SetPoint("BOTTOMRIGHT", f, "BOTTOM", -6, 18);
	jetzt:SetText("Jetzt beenden");
	jetzt:SetScript("OnClick", function() Quit(); end);
	local weg = CreateFrame("Button", nil, f, "UIPanelButtonTemplate");
	weg:SetWidth(150); weg:SetHeight(24);
	weg:SetPoint("BOTTOMLEFT", f, "BOTTOM", 6, 18);
	weg:SetText("Ausblenden");
	weg:SetScript("OnClick", function() f.versteckt = true; f:Hide(); end);

	f.elapsed = 0;
	f:SetScript("OnUpdate", function(self, elapsed)
		self.elapsed = self.elapsed + elapsed;
		if ( self.elapsed < 0.25 ) then return; end
		self.elapsed = 0;
		local rest = math.max(0, floor(self.ende - GetTime()));
		if ( rest > 0 ) then
			self.zeit:SetText(format("Der Server fährt in %d:%02d herunter", floor(rest / 60), rest % 60));
		else
			self.zeit:SetText("Der Server fährt jetzt herunter");
		end
	end);

	local function zeigen(rest, ph)
		local e, cap = era(ph);
		f.ende = GetTime() + rest;
		f.titel:SetText(ERA[e][1]);
		f.text:SetText(format("Silberwacht wechselt nach %s (Höchststufe %d). Danach schließt sich dein Client und startet "
			.. "von selbst neu.", ERA[e][2], cap));
		if ( not f:IsShown() and not f.versteckt ) then
			f:Show();
			PlaySound("RaidWarning");
			SW_Msg(format("%s – in %d:%02d wird der Server heruntergefahren, danach startet dein Client neu.", ERA[e][1], floor(rest / 60), rest % 60));
		end
	end

	local ev = CreateFrame("Frame");
	ev:RegisterEvent("CHAT_MSG_ADDON");
	ev:SetScript("OnEvent", function(self, event, prefix, msg, channel, sender)
		if ( prefix ~= "SWN" ) then return; end
		local cmd, sek, ph = strsplit(" ", msg or "");
		if ( cmd == "NEUSTART" ) then
			zeigen(tonumber(sek) or 0, ph);
		elseif ( cmd == "AUS" ) then
			f.versteckt = nil;
			if ( f:IsShown() ) then f:Hide(); SW_Msg("Der Neustart wurde abgesagt."); end
		end
	end);
end

-- Weltkarte je Zeitalter (Stand 9, 19.11.2026; 20.11.: Auswahl ohne Lücke, Mapster-Instanzgruppen je Zeitalter).
-- Der Server (lua_scripts/SW_Zeitalter.lua) schickt beim Einloggen und nach „reload ale“ die Addon-Nachricht „SWN“
-- „ZEIT <0|1|2>“ (aus MaxPlayerLevel: bis 60 Classic, bis 70 TBC, sonst WotLK). Gemerkt in SilberwachtDB.zeit.
--   Classic: Kontinentauswahl nur Kalimdor und Östliche Königreiche, kein Kosmos-Blick, Azeroth-Übersicht ohne Nordend
--   TBC:     dazu die Scherbenwelt (und der Kosmos-Blick), Azeroth-Übersicht weiter ohne Nordend
--   WotLK oder nie eine Nachricht bekommen: alles wie bei Blizzard.
-- Taint: keine Blizzard-Funktion ersetzt, keine Blizzard-Variablen beschrieben – nur hooksecurefunc/HookScript und
-- Widget-Methoden (Hide, SetHeight, SetTexture). Kartenwechsel (SetMapZoom) nur bei offener Karte und außerhalb des Kampfes.
do
	local KACHEL = "Interface\\AddOns\\Silberwacht\\Karten\\World";   -- eigene Kacheln ohne Nordend (TGA)
	local EIGENE = { 2, 3, 6, 7 };                                    -- die Kacheln, auf denen Nordend lag
	local OUTLAND, NORTHREND = 3, 4;                                  -- Nummern wie GetMapContinents()/SetMapZoom()

	local function zeit()
		return SilberwachtDB and tonumber(SilberwachtDB.zeit);
	end
	-- Kontinent c (1..4) im aktuellen Zeitalter sichtbar?
	local function erlaubt(c)
		local z = zeit();
		if ( not z ) then return true; end
		if ( c == NORTHREND ) then return z >= 2; end
		if ( c == OUTLAND ) then return z >= 1; end
		return true;
	end
	local function aufAzeroth()   -- Azeroth-Übersicht („World“)
		return GetCurrentMapContinent() == WORLDMAP_WORLD_ID and not GetMapInfo();
	end
	-- Mapster-Instanzkarten (Kontinentauswahl „Klassisch Instanzen“ usw.): Gruppe (arg1) -> ab welchem Zeitalter
	local MAPSTER_AB = { ibc = 1, rbc = 1, iwrath = 2, rwrath = 2 };
	local function gruppeErlaubt(g)
		local ab = g and MAPSTER_AB[g];
		return not ab or (zeit() or 2) >= ab;
	end
	-- gerade gewählte Mapster-Gruppe (Mapster zeigt beim Auswählen den Kosmos, bis eine Instanz gewählt ist)
	local function mapsterGruppe()
		local A = LibStub and LibStub("AceAddon-3.0", true);
		local m = A and A:GetAddon("Mapster", true);
		m = m and m:GetModule("InstanceMaps", true);
		return m and m:IsEnabled() and m.mapCont;
	end
	-- zeigt die Karte gerade etwas, das es in diesem Zeitalter nicht gibt?
	local function verboten()
		local c = GetCurrentMapContinent();
		if ( c == WORLDMAP_COSMIC_ID ) then
			-- -1 ist auch in manchen Instanzen die Antwort; Kosmos ist es nur ohne eigenes Kartenbild
			if ( GetMapInfo() ) then return false; end
			local g = mapsterGruppe();
			if ( g ) then return not gruppeErlaubt(g); end
			return (zeit() or 2) < 1;
		end
		return not erlaubt(c);
	end

	-- Deutsche Schrift (Stand 10/11, 20.11.2026): die HD-Kacheln des Clients (patch-deDE-u) tragen bei manchen Karten
	-- englische Schrift („OUTLAND“, „NORTHREND“, Schlachtfeld-Rollen …) – eigene, deutsch beschriftete Kacheln
	-- (tools/weltkarte_zeitalter/beschriften.py). Kartendatei -> geänderte Kacheln (Karten\<Datei><i>.tga).
	-- Alle übrigen Kontinent-, Gebiets- und Instanzkarten des HD-Archivs sind deutsch (Prüfung 20.11.2026).
	local DEUTSCH = {
		Expansion01 = { 2, 3, 6, 7, 9, 10, 11 },
		Northrend = { 1, 2, 3, 5, 6, 7, 8, 9, 10, 11, 12 },
		ArathiBasin = { 1, 2, 11 },
		WarsongGulch = { 2, 3, 10 },
		NetherstormArena = { 2, 3, 6, 7 },
	};

	-- Azeroth-Übersicht: eigene Kacheln einsetzen bzw. Blizzards zurück
	local function kacheln()
		local datei = GetMapInfo();
		local liste = datei and DEUTSCH[datei];
		if ( liste and GetLocale() == "deDE" ) then
			for _, i in ipairs(liste) do
				local t = _G["WorldMapDetailTile"..i];
				if ( t ) then t:SetTexture("Interface\\AddOns\\Silberwacht\\Karten\\"..datei..i); end
			end
			return;
		end
		if ( not aufAzeroth() ) then return; end
		local z = zeit();
		local eigen = z and z < 2;
		for _, i in ipairs(EIGENE) do
			local t = _G["WorldMapDetailTile"..i];
			if ( t ) then t:SetTexture(eigen and (KACHEL..i) or ("Interface\\WorldMap\\World\\World"..i)); end
		end
		if ( z and z < 1 ) then WorldMapZoomOutButton:Disable(); end   -- Classic: kein Rauszoomen in den Kosmos
	end
	hooksecurefunc("WorldMapFrame_Update", kacheln);

	-- Verbotene Karte: einen Frame später auf die Azeroth-Übersicht zurück (nicht mitten in Blizzards Aufruf)
	local zurueck = CreateFrame("Frame");
	zurueck:Hide();
	zurueck:SetScript("OnUpdate", function(self)
		if ( InCombatLockdown() ) then return; end   -- im Kampf warten (WatchFrame-Taint, s. o.)
		self:Hide();
		if ( WorldMapFrame:IsShown() and verboten() ) then
			SetMapZoom(WORLDMAP_WORLD_ID);
		end
	end);
	local function pruefen()
		-- Nur die sichtbare Karte. Andere Addons (auch SW_Hint oben) schalten die Karte unsichtbar kurz um und lesen
		-- Positionen – dort nicht dazwischenfunken.
		if ( WorldMapFrame:IsShown() and verboten() ) then zurueck:Show(); end
	end
	hooksecurefunc("SetMapZoom", pruefen);
	WorldMapFrame:HookScript("OnShow", pruefen);
	local ev = CreateFrame("Frame");
	ev:RegisterEvent("WORLD_MAP_UPDATE");   -- auch Klicks in die Karte (ProcessMapClick), ZoomOut, SetMapToCurrentZone
	ev:SetScript("OnEvent", pruefen);

	-- Kontinentauswahl: verbotene Einträge ausblenden und die übrigen ohne Lücke nachrücken.
	-- Blizzards Einträge 1–4 (Kalimdor, Östliche Königreiche, Scherbenwelt, Nordend) haben kein arg1,
	-- Mapsters Instanzgruppen danach tragen ihre Gruppe in arg1.
	hooksecurefunc("ToggleDropDownMenu", function()
		if ( not zeit() or UIDROPDOWNMENU_OPEN_MENU ~= WorldMapContinentDropDown or not DropDownList1:IsShown() ) then return; end
		local n, k = DropDownList1.numButtons or 0, 0;
		for i = 1, n do
			local b = _G["DropDownList1Button"..i];
			if ( b ) then
				local weg;
				if ( b.arg1 ) then weg = not gruppeErlaubt(b.arg1); else weg = i <= NORTHREND and not erlaubt(i); end
				if ( weg ) then
					b:Hide();
				elseif ( b:IsShown() ) then
					k = k + 1;
					local p, rel, rp, x = b:GetPoint(1);
					if ( k ~= i and p ) then
						b:SetPoint(p, rel, rp, x, -((k - 1) * UIDROPDOWNMENU_BUTTON_HEIGHT) - UIDROPDOWNMENU_BORDER_HEIGHT);
					end
				end
			end
		end
		if ( k < n ) then
			DropDownList1:SetHeight(k * UIDROPDOWNMENU_BUTTON_HEIGHT + UIDROPDOWNMENU_BORDER_HEIGHT * 2);
		end
	end);

	-- Azeroth-Übersicht: Nordend beim Überfahren nicht hervorheben und nicht benennen
	WorldMapButton:HookScript("OnUpdate", function()
		local z = zeit();
		if ( not z or z >= 2 or not aufAzeroth() ) then return; end
		local nord = select(NORTHREND, GetMapContinents());
		if ( nord and WorldMapFrame.areaName == nord ) then
			WorldMapHighlight:Hide();
			if ( not WorldMapFrame.poiHighlight ) then WorldMapFrameAreaLabel:SetText(""); end
		end
	end);

	-- Nachricht vom Server
	local msg = CreateFrame("Frame");
	msg:RegisterEvent("CHAT_MSG_ADDON");
	msg:SetScript("OnEvent", function(self, event, prefix, text)
		if ( prefix ~= "SWN" ) then return; end
		local cmd, wert = strsplit(" ", text or "");
		wert = tonumber(wert);
		if ( cmd ~= "ZEIT" or not wert ) then return; end
		SilberwachtDB = SilberwachtDB or {};
		if ( SilberwachtDB.zeit == wert ) then return; end
		SilberwachtDB.zeit = wert;
		if ( WorldMapFrame:IsShown() ) then
			kacheln();
			if ( not (wert < 1 and aufAzeroth()) and IsZoomOutAvailable() ) then WorldMapZoomOutButton:Enable(); end
			pruefen();
		end
	end);
end

-- Dunkles Portal im Classic-Zeitalter (20.11.2026). Beim Betreten des Portals prüft der Client selbst die Erweiterungsstufe
-- des Kontos und schreibt TRANSFER_ABORT_INSUF_EXPAN_LVL1 („… muss die Erweiterung ‚The Burning Crusade‘ installiert sein“)
-- in den Chat. Der Server (lua_scripts/SW_Portal_Classic.lua) zeigt dort eine Meldung aus der Spielwelt – im Classic-
-- Zeitalter (SilberwachtDB.zeit == 0) wird der technische Satz deshalb ausgeblendet. Ohne Zeitalter-Nachricht bleibt er.
do
	ChatFrame_AddMessageEventFilter("CHAT_MSG_SYSTEM", function(self, event, text)
		if ( text and text == TRANSFER_ABORT_INSUF_EXPAN_LVL1 and SilberwachtDB and tonumber(SilberwachtDB.zeit) == 0 ) then
			return true;
		end
	end);
end

-- WDM: deutsche Texte (Stand 12, 20.11.2026). Das Karten-Addon WDM („WoW Dungeon Maps“, im Streaming-Archiv
-- patch-dede-m.mpq) hat in seiner deutschen Sprachdatei nur 148 von 177 Einträgen; es fehlen u. a. alle Schiffe und
-- Zeppeline („Ship to Auberdine“ am Hafen von Sturmwind). Nach dem Laden von WDM: Sprachtabelle ergänzen und die schon
-- beim Laden eingelesenen Namen der Kartenpunkte beim Abruf (DungeonData:GetListAtlasPOI) eindeutschen.
-- Nur WDM-eigene Tabellen und Methoden, nichts Geschütztes.
do
	local WDM_DE = {   -- erzeugt mit tools/wdm/wdm_deutsch.py
		["debugmode_text"] = "Fehlersuche",
		["show_minimap_text"] = "Weltkarten-Symbol (wie vor Dragonflight)",
		["show_minimap_warn_text"] = "|c00FD1A36Ausschalten, wenn du Addons nutzt, die die Oberfläche verändern|r (Oberfläche neu laden nötig – /reload)",
		["atlas_tracking_title_text"] = "Anzeigen:",
		["show_instance_text"] = "Dungeoneingänge",
		["show_taxinode_alliance_text"] = "Flugpunkte der Allianz",
		["show_taxinode_horde_text"] = "Flugpunkte der Horde",
		["show_taxinode_continent_alliance_text"] = "Schiffe der Allianz",
		["show_taxinode_continent_horde_text"] = "Zeppeline der Horde",
		["show_zonelevel_text"] = "Gebietsstufen",
		["taxinode_acherus"] = "Acherus: Die Schwarze Festung",
		["taxinode_aeriepeak"] = "Nistgipfel, Hinterland",
		["taxinode_agmarshammer"] = "Agmars Hammer, Drachenöde",
		["taxinode_allerianstronghold"] = "Allerias Feste, Wälder von Terokkar",
		["taxinode_altarofshatar"] = "Altar der Sha'tar, Schattenmondtal",
		["taxinode_amberledge"] = "Bernsteinflöz, Boreanische Tundra",
		["taxinode_amberpinelodge"] = "Ammertannhütte, Grizzlyhügel",
		["taxinode_apothecarycamp"] = "Apothekerlager, Heulender Fjord",
		["taxinode_area52"] = "Area 52, Nethersturm",
		["taxinode_argenttournamentgrounds"] = "Argentumturnierplatz, Eiskrone",
		["taxinode_astranaar"] = "Astranaar, Eschental",
		["taxinode_auberdine"] = "Auberdine, Dunkelküste",
		["taxinode_bloodwatch"] = "Blutwacht, Blutmythosinsel",
		["taxinode_bloodvenompost"] = "Blutgiftposten, Teufelswald",
		["taxinode_bootybay"] = "Beutebucht, Schlingendorntal",
		["taxinode_borgorokoutpost"] = "Bor'goroks Außenposten, Boreanische Tundra",
		["taxinode_bouldercragsrefuge"] = "Bergfels' Zuflucht, Sturmgipfel",
		["taxinode_brackenwallvillage"] = "Brackenwall, Düstermarschen",
		["taxinode_campmojache"] = "Camp Mojache, Feralas",
		["taxinode_camponeqwah"] = "Camp Oneqwah, Grizzlyhügel",
		["taxinode_camptaurajo"] = "Camp Taurajo, Brachland",
		["taxinode_camptunkalo"] = "Camp Tunka'lo, Die Sturmgipfel",
		["taxinode_campwinterhoof"] = "Lager der Winterhufe, Heulender Fjord",
		["taxinode_cenarionhold"] = "Burg Cenarius, Silithus",
		["taxinode_chillwindcamp"] = "Zugwindlager, Westliche Pestländer",
		["taxinode_conquesthold"] = "Burg Siegeswall, Grizzlyhügel",
		["taxinode_cosmowrench"] = "Kosmozang, Nethersturm",
		["taxinode_crossroads"] = "Das Wegekreuz, Brachland",
		["taxinode_crusaderspinnacle"] = "Kreuzfahrerturm, Eiskrone",
		["taxinode_dalaran"] = "Krasus' Landeplatz, Dalaran",
		["taxinode_darkshire"] = "Dunkelhain, Dämmerwald",
		["taxinode_deathsrise"] = "Todesanhöhe, Eiskrone",
		["taxinode_dunnifflelem"] = "Dun Niffelem, Die Sturmgipfel",
		["taxinode_ebonwatch"] = "Schwarze Wacht, Zul'Drak",
		["taxinode_emeraldsanctuary"] = "Smaragdrefugium, Teufelswald",
		["taxinode_evergrove"] = "Der ewige Hain, Schergrat",
		["taxinode_everlook"] = "Ewige Warte, Winterquell",
		["taxinode_falconwatch"] = "Falkenwacht, Höllenfeuerhalbinsel",
		["taxinode_feathermoon"] = "Mondfederfeste, Feralas",
		["taxinode_fizzcrankairstrip"] = "Landebahn Kurbelzisch, Boreanische Tundra",
		["taxinode_flamecrest"] = "Flammenkamm, Brennende Steppe",
		["taxinode_fordragonhold"] = "Feste Fordragon, Drachenöde",
		["taxinode_forestsong"] = "Waldeslied, Eschental",
		["taxinode_fortwildervar"] = "Fort Wildervar, Heulender Fjord",
		["taxinode_freewindpost"] = "Freiwindposten, Tausend Nadeln",
		["taxinode_frosthold"] = "Eisfestung, Die Sturmgipfel",
		["taxinode_gadgetzan"] = "Gadgetzan, Tanaris",
		["taxinode_garadar"] = "Garadar, Nagrand",
		["taxinode_gromarshcrash-site"] = "Absturzstelle Grom'ash, Die Sturmgipfel",
		["taxinode_gromgol"] = "Grom'gol, Schlingendorntal",
		["taxinode_gundrak"] = "Gundrak, Zul'Drak",
		["taxinode_hammerfall"] = "Hammerfall, Arathi",
		["taxinode_darkportala"] = "Höllenfeuerhalbinsel, das Dunkle Portal, Allianz",
		["taxinode_darkportalh"] = "Höllenfeuerhalbinsel, das Dunkle Portal, Horde",
		["taxinode_honorhold"] = "Ehrenfeste, Höllenfeuerhalbinsel",
		["taxinode_ironforge"] = "Eisenschmiede, Dun Morogh",
		["taxinode_k3"] = "K3, Die Sturmgipfel",
		["taxinode_kamagua"] = "Kamagua, Heulender Fjord",
		["taxinode_kargath"] = "Kargath, Ödland",
		["taxinode_korkoronvanguard"] = "Vorposten der Kor'kron, Drachenöde",
		["taxinode_lakeshire"] = "Seenhain, Rotkammgebirge",
		["taxinode_lightsbreach"] = "Lichtbresche, Zul'Drak",
		["taxinode_lightshopechapel"] = "Kapelle des hoffnungsvollen Lichts, Östliche Pestländer",
		["taxinode_marshalsrefuge"] = "Marschalls Zuflucht, Krater von Un'Goro",
		["taxinode_menethilharbor"] = "Hafen von Menethil, Sumpfland",
		["taxinode_moaki"] = "Moa'ki, Drachenöde",
		["taxinode_moknathalvillage"] = "Dorf der Mok'Nathal, Schergrat",
		["taxinode_moonglade"] = "Mondlichtung",
		["taxinode_morgansvigil"] = "Morgans Wacht, Brennende Steppe",
		["taxinode_mudsprocket"] = "Morastwinkel, Düstermarschen",
		["taxinode_nesingwarybasecamp"] = "Nesingwarys Basislager, Sholazarbecken",
		["taxinode_nethergardekeep"] = "Burg Nethergarde, Verwüstete Lande",
		["taxinode_newagamand"] = "Neu-Agamand, Heulender Fjord",
		["taxinode_nijelspoint"] = "Die Nijelspitze, Desolace",
		["taxinode_oreborharborage"] = "Oreborzuflucht, Zangarmarschen",
		["taxinode_orgrimmar"] = "Orgrimmar, Durotar",
		["taxinode_ratchet"] = "Ratschet, Brachland",
		["taxinode_rebelcamp"] = "Rebellenlager, Schlingendorntal",
		["taxinode_refugepointe"] = "Die Zuflucht, Arathi",
		["taxinode_revantuskvillage"] = "Dorf der Bruchhauer, Hinterland",
		["taxinode_riversheart"] = "Flussnabel, Sholazarbecken",
		["taxinode_ruttheranvillage"] = "Rut'theran, Teldrassil",
		["taxinode_sanctumofthestars"] = "Sanktum der Sterne, Schattenmondtal",
		["taxinode_sentinelhill"] = "Späherkuppe, Westfall",
		["taxinode_shadowmoonvillage"] = "Schattenmond, Schattenmondtal",
		["taxinode_shadowpreyvillage"] = "Schattenflucht, Desolace",
		["taxinode_shatterpoint"] = "Trümmerposten, Höllenfeuerhalbinsel",
		["taxinode_shatteredsunstagingarea"] = "Sammelpunkt der Zerschmetterten Sonne",
		["taxinode_shattrath"] = "Shattrath, Wälder von Terokkar",
		["taxinode_silvermooncity"] = "Silbermond",
		["taxinode_southshore"] = "Süderstade, Hügelland",
		["taxinode_spinebreakerridge"] = "Rückenbrechergrat, Höllenfeuerhalbinsel",
		["taxinode_splintertreepost"] = "Splitterholzposten, Eschental",
		["taxinode_starsrest"] = "Sternenruh, Drachenöde",
		["taxinode_stonard"] = "Steinard, Sümpfe des Elends",
		["taxinode_stonebreakerhold"] = "Steinbrecherfeste, Wälder von Terokkar",
		["taxinode_stonetalonpeak"] = "Steinkrallengipfel, Steinkrallengebirge",
		["taxinode_stormwind"] = "Sturmwind, Elwynn",
		["taxinode_sunrockretreat"] = "Sonnenfels, Steinkrallengebirge",
		["taxinode_sunreaverscommand"] = "Sonnenhäschers Schar, Kristallsangwald",
		["taxinode_swampratpost"] = "Sumpfrattenposten, Zangarmarschen",
		["taxinode_sylvanaar"] = "Sylvanaar, Schergrat",
		["taxinode_talonbranchglade"] = "Nachtlaublichtung, Teufelswald",
		["taxinode_talrendispoint"] = "Talrendisspitze, Azshara",
		["taxinode_tarrenmill"] = "Tarrens Mühle, Hügelland",
		["taxinode_taunkalevillage"] = "Taunka'le, Boreanische Tundra",
		["taxinode_telaar"] = "Telaar, Nagrand",
		["taxinode_telredor"] = "Telredor, Zangarmarschen",
		["taxinode_templeoftelhamat"] = "Tempel von Telhamat, Höllenfeuerhalbinsel",
		["taxinode_thalanaar"] = "Thalanaar, Feralas",
		["taxinode_theargentstand"] = "Argentumwache, Zul'Drak",
		["taxinode_theargentvanguard"] = "Die Argentumvorhut, Eiskrone",
		["taxinode_thebulwark"] = "Das Bollwerk, Tirisfal",
		["taxinode_theexodar"] = "Die Exodar",
		["taxinode_thesepulcher"] = "Das Grabmal, Silberwald",
		["taxinode_theshadowvault"] = "Das Schattengewölbe, Eiskrone",
		["taxinode_thestormspire"] = "Die Sturmsäule, Nethersturm",
		["taxinode_thelsamar"] = "Thelsamar, Loch Modan",
		["taxinode_theramore"] = "Theramore, Düstermarschen",
		["taxinode_thondorilriver"] = "Thondroril, Westliche Pestländer",
		["taxinode_thoriumpoint"] = "Thoriumspitze, Sengende Schlucht",
		["taxinode_thrallmar"] = "Thrallmar, Höllenfeuerhalbinsel",
		["taxinode_thunderbluff"] = "Donnerfels, Mulgore",
		["taxinode_thunderlordstronghold"] = "Donnerfeste, Schergrat",
		["taxinode_toshleysstation"] = "Toshleys Station, Schergrat",
		["taxinode_tranquillien"] = "Tristessa, Geisterlande",
		["taxinode_transitusshield"] = "Transitusschild, Kaltarra",
		["taxinode_ulduar"] = "Ulduar, die Sturmgipfel",
		["taxinode_undercity"] = "Unterstadt, Tirisfal",
		["taxinode_unupe"] = "Unu'pe, Boreanische Tundra",
		["taxinode_valgardeport"] = "Hafen von Valgarde, Heulender Fjord",
		["taxinode_valiancekeep"] = "Valianzfeste, Boreanische Tundra",
		["taxinode_valiancelandingcamp"] = "Valianzlager, Tausendwinter",
		["taxinode_valormok"] = "Valormok, Azshara",
		["taxinode_vengeancelanding"] = "Hafen der Vergeltung, Heulender Fjord",
		["taxinode_venomspite"] = "Gallgrimm, Drachenöde",
		["taxinode_warsongcamp"] = "Kriegshymnenlager, Tausendwinter",
		["taxinode_warsonghold"] = "Kriegshymnenfeste, Boreanische Tundra",
		["taxinode_westfallbrigade"] = "Westfallbrigade, Grizzlyhügel",
		["taxinode_westguardkeep"] = "Westwacht, Heulender Fjord",
		["taxinode_wildhammerstronghold"] = "Wildhammerfeste, Schattenmondtal",
		["taxinode_windrunnersoverlook"] = "Windläufers Warte, Kristallsangwald",
		["taxinode_wintergardekeep"] = "Feste Wintergarde, Drachenöde",
		["taxinode_wyrmresttemple"] = "Wyrmruhtempel, Drachenöde",
		["taxinode_zabrajin"] = "Zabra'jin, Zangarmarschen",
		["taxinode_zimtorga"] = "Zim'Torga, Zul'Drak",
		["taxinode_zoramgaroutpost"] = "Außenposten von Zoram'gar, Eschental",
		["taxinode_zulaman"] = "Zul'Aman, Geisterlande",
		["taxinode_continent_auberdine"] = "Schiff nach Auberdine",
		["taxinode_continent_bootybay"] = "Schiff nach Beutebucht",
		["taxinode_continent_brill"] = "Zeppelin nach Brill",
		["taxinode_continent_daggercapbay"] = "Schiff zur Dolchbucht",
		["taxinode_continent_durotar"] = "Zeppelin nach Durotar",
		["taxinode_continent_exodar"] = "Schiff zur Exodar",
		["taxinode_continent_gromgol"] = "Zeppelin nach Grom'gol",
		["taxinode_continent_kamagua"] = "Schiff nach Kamagua",
		["taxinode_continent_menethilharbor"] = "Schiff zum Hafen von Menethil",
		["taxinode_continent_moaki"] = "Schiff zum Hafen Moa'ki",
		["taxinode_continent_ratchet"] = "Schiff nach Ratschet",
		["taxinode_continent_stormwind"] = "Schiff nach Sturmwind",
		["taxinode_continent_teldrassil"] = "Schiff nach Teldrassil",
		["taxinode_continent_theramore"] = "Schiff nach Theramore",
		["taxinode_continent_thunderbluff"] = "Zeppelin nach Donnerfels",
		["taxinode_continent_unupe"] = "Schiff nach Unu'pe",
		["taxinode_continent_valiancekeep"] = "Schiff zur Valianzfeste",
		["taxinode_continent_vengeancelanding"] = "Zeppelin zum Hafen der Vergeltung",
		["taxinode_continent_warsonghold"] = "Zeppelin zur Kriegshymnenfeste",
	};

	local function eindeutschen()
		if ( GetLocale() ~= "deDE" or not LibStub ) then return; end
		local A = LibStub("AceAddon-3.0", true);
		local wdm = A and A:GetAddon("WDM", true);
		local dd = wdm and wdm:GetModule("DungeonData", true);
		if ( not dd or dd.silberwachtDeutsch ) then return; end
		dd.silberwachtDeutsch = true;
		-- englischer oder fehlender Text -> deutsch (Werte, die WDM schon beim Laden übernommen hat)
		local ersatz = {};
		local AL = LibStub("AceLocale-3.0", true);
		local L = AL and AL.apps and AL.apps["WDM"];
		for k, de in pairs(WDM_DE) do
			ersatz[k] = de;
			if ( L ) then
				local alt = rawget(L, k);
				if ( alt and alt ~= de ) then ersatz[alt] = de; end
				rawset(L, k, de);
			end
		end
		local liste = dd.GetListAtlasPOI;
		if ( type(liste) ~= "function" ) then return; end
		dd.GetListAtlasPOI = function(self, ...)
			local t = liste(self, ...);
			if ( type(t) == "table" ) then
				for _, p in ipairs(t) do
					if ( type(p) == "table" and p[4] and ersatz[p[4]] ) then p[4] = ersatz[p[4]]; end
				end
			end
			return t;
		end;
	end

	-- Silberwacht wird bei Bedarf geladen (LoadOnDemand, nach dem Einloggen): WDM ist dann meist schon da
	eindeutschen();
	local f = CreateFrame("Frame");
	f:RegisterEvent("ADDON_LOADED");
	f:RegisterEvent("PLAYER_LOGIN");
	f:SetScript("OnEvent", function(self, event, name)
		if ( event == "PLAYER_LOGIN" or name == "WDM" ) then eindeutschen(); end
	end);
end

-- Kapitel der Geschichte im Volks-Intro (Stand 14, 21.11.2026; Stand 16–21: goldene Überschriften als scharfe Bilder (Kapitel/*.tga), weicher Schleier, vorher „Willkommen“, danach Text im Chat).
-- Beim ersten Login eines neuen Charakters läuft die Kamerafahrt mit Erzähler (CinematicFrame). Der Server
-- (lua_scripts/SW_Kapitel.lua) schickt dann „SWN“ „KAPITEL1 <Akt>~<Nummer>~<Titel>~<Phase>~<Aktbild>“ (~ statt |, das der Client als
-- Steuerzeichen liest) und „KAPITEL2 <Satz>“ (zwei Nachrichten, je ≤ 255 Byte). Zu Beginn des Intros steht groß in
-- Gold „Prolog: Die Welt erwacht“, darunter das Kapitel und weiß der Satz – einige Sekunden, dann blendet es aus.
-- Schriftgröße: dieser Client deckelt SetFont bei etwa 15 (auch ZoneTextFont), darum SetTextHeight (skaliert den Text).
-- Kind von CinematicFrame: endet das Intro früher (Esc), verschwindet es mit. Ohne Intro (SkipCinematics, zweiter
-- Charakter) erscheint nichts. Gemerkt in SilberwachtDB.kapitel, falls die Nachricht vor dem Intro ankommt.
do
	if ( not CinematicFrame ) then return; end
	local TITEL, TEXT = "Fonts\\MORPHEUS.TTF", "Fonts\\FRIZQT__.TTF";
	local EIN, HALTEN, AUS = 1.5, 8, 2.5;          -- Sekunden: einblenden, stehen lassen, ausblenden

	local f = CreateFrame("Frame", nil, CinematicFrame);
	f:SetFrameStrata("FULLSCREEN_DIALOG");
	f:SetAllPoints(CinematicFrame);
	-- Zwei Karten nacheinander: erst „Willkommen auf Silberwacht“ mit ein paar Zeilen, dann das Kapitel
	local willkommen = CreateFrame("Frame", nil, f); willkommen:SetAllPoints(f);
	local karte = CreateFrame("Frame", nil, f); karte:SetAllPoints(f);
	local function schrift(eltern, datei, hoehe, r, g, b)
		local s = eltern:CreateFontString(nil, "OVERLAY");
		s:SetFont(datei, 15, "");
		if ( hoehe ~= 15 ) then s:SetTextHeight(hoehe); end   -- 15 = so groß, wie der Client scharf rastert
		s:SetTextColor(r, g, b);
		s:SetShadowColor(0, 0, 0, 1);
		s:SetShadowOffset(2, -2);
		return s;
	end
	-- weicher Schleier über die ganze Breite (oben und unten ausgeblendet, kein Kasten), damit Schrift auf Schnee lesbar bleibt
	local function schleier(oben)
		local t = f:CreateTexture(nil, "BACKGROUND");
		t:SetTexture(1, 1, 1, 1);
		t:SetPoint("LEFT", f, "LEFT"); t:SetPoint("RIGHT", f, "RIGHT"); t:SetHeight(170);
		if ( oben ) then t:SetPoint("BOTTOM", f, "CENTER", 0, 90); t:SetGradientAlpha("VERTICAL", 0, 0, 0, 0.6, 0, 0, 0, 0);
		else t:SetPoint("TOP", f, "CENTER", 0, 90); t:SetGradientAlpha("VERTICAL", 0, 0, 0, 0, 0, 0, 0, 0.6); end
	end
	schleier(true); schleier(false);

	-- Scharfe Überschriften als Bilder (tools/kapitel_bilder/bauen.sh → Kapitel/*.tga, 2048 breit); fehlt ein Bild,
	-- gibt SetTexture nil zurück und die Schrift von oben springt ein.
	local BILDER = "Interface\\AddOns\\Silberwacht\\Kapitel\\";
	local function bild(eltern, breite, hoehe)
		local t = eltern:CreateTexture(nil, "OVERLAY");
		t:SetWidth(breite); t:SetHeight(hoehe);
		return t;
	end
	local function setzen(tex, fs, datei, text)   -- Bild, sonst Schrift
		if ( datei and tex:SetTexture(BILDER .. datei) ) then tex:Show(); fs:SetText(""); fs:Hide(); return; end
		tex:Hide(); fs:SetText(text or ""); fs:Show();
	end

	local gruss = schrift(willkommen, TITEL, 76, 1, 0.84, 0.28);
	gruss:SetPoint("CENTER", f, "CENTER", 0, 140);
	local grussBild = bild(willkommen, 1024, 128);
	grussBild:SetPoint("CENTER", f, "CENTER", 0, 140);
	setzen(grussBild, gruss, "willkommen", "Willkommen auf Silberwacht");
	local flavor = schrift(willkommen, TEXT, 15, 1, 1, 1);
	flavor:SetPoint("TOP", f, "CENTER", 0, 84);
	flavor:SetWidth(760);
	flavor:SetText("Azeroth beginnt noch einmal von vorn. Hier wird die Geschichte Zeitalter für Zeitalter, Kapitel für Kapitel erzählt – und alles, was ihr erlebt, schreibt sie mit.");

	local akt = schrift(karte, TITEL, 76, 1, 0.84, 0.28);          -- „Prolog: Die Welt erwacht“
	akt:SetPoint("CENTER", f, "CENTER", 0, 150);
	local aktBild = bild(karte, 1024, 128);
	aktBild:SetPoint("CENTER", f, "CENTER", 0, 150);
	local titel = schrift(karte, TITEL, 42, 1, 0.80, 0.42);        -- „Kapitel 1 – Die Bruderschaft der Defias“
	titel:SetPoint("CENTER", f, "CENTER", 0, 84);
	local titelBild = bild(karte, 864, 54);
	titelBild:SetPoint("CENTER", f, "CENTER", 0, 84);
	local satz = schrift(karte, TEXT, 15, 1, 1, 1);                -- der Satz zum Kapitel (native Größe = scharf)
	satz:SetPoint("TOP", f, "CENTER", 0, 48);
	satz:SetWidth(760);
	f:Hide();

	local daten, gezeigt = {}, false
	local function texte()
		-- Server schickt „Prolog – Die Welt erwacht“ / „Akt II – …“; als Überschrift mit Doppelpunkt
		setzen(aktBild, akt, daten.bild, (gsub(daten.akt or "", " – ", ": ", 1)));
		setzen(titelBild, titel, daten.phase and ("kap_" .. daten.phase) or nil,
			(daten.nr and daten.nr ~= "" and ("Kapitel " .. daten.nr .. " – ") or "") .. (daten.titel or ""));
		satz:SetText(daten.satz or "");
	end
	local function zeigen()
		if ( gezeigt or not daten.titel or not CinematicFrame:IsShown() ) then return; end
		gezeigt = true;
		texte();
		f.t = 0; f:SetAlpha(0); f:Show();
	end
	-- Zeitplan: Willkommen (ein 1,2 s, stehen 5 s, aus 1,2 s), kurze Pause, dann das Kapitel (EIN, HALTEN, AUS)
	local VORLAUF = 3;                             -- das Intro meldet sich, bevor das Bild aus dem Schwarz kommt
	local W_EIN, W_HALTEN, W_AUS, PAUSE = 1.2, 5, 1.2, 0.4;
	local K_START = VORLAUF + W_EIN + W_HALTEN + W_AUS + PAUSE;
	local ENDE = K_START + EIN + HALTEN + AUS;
	local function kurve(t, ein, halten, aus)
		if ( t < 0 ) then return 0; elseif ( t < ein ) then return t / ein; elseif ( t < ein + halten ) then return 1;
		elseif ( t < ein + halten + aus ) then return 1 - (t - ein - halten) / aus; end
		return 0;
	end
	f:SetScript("OnUpdate", function(self, el)
		self.t = (self.t or 0) + el;
		local t = self.t;
		if ( t >= ENDE ) then self:Hide(); return; end
		willkommen:SetAlpha(kurve(t - VORLAUF, W_EIN, W_HALTEN, W_AUS));
		karte:SetAlpha(kurve(t - K_START, EIN, HALTEN, AUS));
		self:SetAlpha(math.max(0, math.min(1, (t - VORLAUF) / W_EIN, (ENDE - t) / AUS)));   -- Schleier ein- und ausblenden
	end);

	-- Nach dem Intro (oder ohne Intro, SkipCinematics) die Beschreibung einmal im Chat – nicht auf dem Bildschirm
	local imChat = false
	local function chat()
		if ( imChat or not daten.titel or not DEFAULT_CHAT_FRAME ) then return; end
		imChat = true;
		DEFAULT_CHAT_FRAME:AddMessage("|cffe2b04a" .. (gsub(daten.akt or "", " – ", ": ", 1)) .. "|r");
		DEFAULT_CHAT_FRAME:AddMessage("|cffffd27a" .. ((daten.nr and daten.nr ~= "") and ("Kapitel " .. daten.nr .. " – ") or "") .. daten.titel .. "|r");
		if ( daten.satz and daten.satz ~= "" ) then DEFAULT_CHAT_FRAME:AddMessage(daten.satz, 1, 1, 1); end
		DEFAULT_CHAT_FRAME:AddMessage("Die ganze Geschichte: |cff7fc4ff.kapitel|r");
	end
	local warte = CreateFrame("Frame"); warte:Hide();
	warte:SetScript("OnUpdate", function(self, el)
		self.t = (self.t or 0) + el;
		if ( self.t > 25 ) then self:Hide(); if ( not gezeigt ) then chat(); end end   -- kein Intro gekommen
	end);

	-- Intro zu Ende: CinematicFrame blendet sich aus (CINEMATIC_STOP kam im Test 21.11. nicht beim Addon an)
	CinematicFrame:HookScript("OnHide", function() if ( gezeigt ) then chat(); end end);

	local ev = CreateFrame("Frame");
	ev:RegisterEvent("CHAT_MSG_ADDON");
	ev:RegisterEvent("CINEMATIC_START");
	ev:RegisterEvent("CINEMATIC_STOP");
	ev:SetScript("OnEvent", function(self, event, prefix, text)
		if ( event == "CINEMATIC_STOP" ) then
			if ( gezeigt ) then chat(); end
			return;
		end
		if ( event == "CINEMATIC_START" ) then
			gezeigt = false;
			if ( not daten.titel and SilberwachtDB and SilberwachtDB.kapitel ) then daten = SilberwachtDB.kapitel; end
			zeigen();
			return;
		end
		if ( prefix ~= "SWN" or not text ) then return; end
		local cmd, rest = strmatch(text, "^(%S+) ?(.*)$");
		if ( cmd == "KAPITEL1" ) then
			local a, n, t, ph, b = strsplit("~", rest or "");
			daten = { akt = a, nr = n, titel = t, phase = ph, bild = b, satz = daten.satz };
		elseif ( cmd == "KAPITEL2" ) then
			daten.satz = rest;
		else
			return;
		end
		SilberwachtDB = SilberwachtDB or {};
		SilberwachtDB.kapitel = daten;
		if ( f:IsShown() ) then texte(); else zeigen(); end   -- der Satz kommt in der zweiten Nachricht
		if ( cmd == "KAPITEL2" and not imChat and not warte:IsShown() ) then warte.t = 0; warte:Show(); end
	end);
end
