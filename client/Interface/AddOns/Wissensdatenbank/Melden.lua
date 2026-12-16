-- Wissensdatenbank: „Fehler melden“ und „Idee einreichen“ im Hilfe-Fenster, dazu /bug und /idee.
-- Eigenes Fenster mit Art, Bereich, Titel und langem Text (bis 4000 Zeichen – GM-Tickets kappt der Client bei 500).
-- Die Meldung geht per Addon-Nachricht an den Server (lua_scripts/SW_Meldung.lua) und landet auf dem Arbeitsbrett der
-- Spielleitung (/aufgaben/ auf der Website). Mitgeschickt wird die Lage beim Melden (Ort, Gruppe, Ziel), nicht die IP.

local PREFIX = "SWM";
local MAX_TITEL, MAX_TEXT = 160, 4000;
local STUECK = 200;          -- Bytes je Nachricht (Addon-Nachrichten: höchstens 255 inkl. Präfix)
local PRO_SEKUNDE = 20;      -- Nachrichten je Sekunde (Chat-Flutschutz des Servers)
local ZEITLIMIT = 12;

local ARTEN = { { "fehler", "Fehler" }, { "idee", "Idee" }, { "frage", "Frage" } };
local BEREICHE = {
	{ "", "– weiß nicht –" }, { "bots", "Bots" }, { "welt", "Welt & Kreaturen" }, { "quests", "Quests" },
	{ "gegenstaende", "Gegenstände & Beute" }, { "klassen", "Klassen & Kampf" }, { "wirtschaft", "Wirtschaft & Auktionen" },
	{ "zeitalter", "Zeitalter & Kapitel" }, { "client", "Client & Addons" }, { "radio", "Radio & Sprache" },
	{ "website", "Website" }, { "server", "Server & Technik" }, { "sonstiges", "Sonstiges" },
};
local HINWEIS = {
	fehler = "Was ist passiert, wo, und was hättest du erwartet? Schritte zum Nachstellen helfen sehr.",
	idee = "Was wünschst du dir, und warum würde es das Spiel besser machen?",
	frage = "Was möchtest du wissen? Die Antwort kommt von der Spielleitung.",
};

local f, art, bereich = nil, "fehler", "";
local nr, warteSeit, sendeListe, sendeZeit = 0, nil, nil, 0;

-- ---------------------------------------------------------------- Senden
local function Maskieren(s)
	s = gsub(s, "~", "~~");
	return (gsub(s, "\n", "~n"));
end

-- In Stücke zu höchstens STUECK Bytes teilen, nie mitten in einem UTF-8-Zeichen
local function Teilen(s)
	local teile, pos = {}, 1;
	while ( pos <= #s ) do
		local ende = math.min(pos + STUECK - 1, #s);
		while ( ende < #s and ende > pos ) do
			local b = strbyte(s, ende + 1);
			if ( b < 0x80 or b >= 0xC0 ) then break; end
			ende = ende - 1;
		end
		tinsert(teile, strsub(s, pos, ende));
		pos = ende + 1;
	end
	return teile;
end

local function Status(text, r, g, b)
	f.status:SetText(text or "");
	f.status:SetTextColor(r or 1, g or 0.82, b or 0);
end

local function Sperren(an)
	if ( an ) then f.senden:Disable(); else f.senden:Enable(); end
	f.titel:EnableMouse(not an);
	f.text:EnableMouse(not an);
end

local mitSchuss = false;   -- hat diese Meldung einen Screenshot bekommen?
local schussZeit = 0;      -- time() beim Auslösen des Screenshots (SW-54: daran erkennt der Server die Datei)
local Senden;              -- weiter unten belegt (braucht den Screenshot-Ablauf), der Knopf entsteht vorher in Bauen()

local function SendenJetzt()
	local titel = strtrim(gsub(f.titel:GetText() or "", "|", "/"));
	local text = strtrim(gsub(f.text:GetText() or "", "|", "/"));
	local teile = Teilen(Maskieren(titel) .. "~t" .. Maskieren(text));
	nr = nr + 1;
	sendeListe = {};
	-- SW-54: Screenshot-Zeit vor der Meldung ankündigen; der Beschleuniger lädt das Bild dann selbst hoch
	if ( mitSchuss and schussZeit > 0 ) then tinsert(sendeListe, "S " .. nr .. " " .. schussZeit); end
	tinsert(sendeListe, "N " .. nr .. " " .. art .. " " .. (bereich ~= "" and bereich or "-") .. " " .. #teile);
	for i, t in ipairs(teile) do
		tinsert(sendeListe, "K " .. nr .. " " .. i .. " " .. t);
	end
	sendeZeit, warteSeit = 1, 0;
	Sperren(true);
	Status("Wird gesendet …");
end

local sender = CreateFrame("Frame");
sender:SetScript("OnUpdate", function(self, vergangen)
	if ( sendeListe and #sendeListe > 0 ) then
		sendeZeit = sendeZeit + vergangen;
		local n = math.floor(sendeZeit * PRO_SEKUNDE);
		if ( n < 1 ) then return; end
		sendeZeit = 0;
		for i = 1, math.min(n, #sendeListe) do
			SendAddonMessage(PREFIX, tremove(sendeListe, 1), "WHISPER", UnitName("player"));
		end
	end
	if ( warteSeit ) then
		warteSeit = warteSeit + vergangen;
		if ( warteSeit > ZEITLIMIT and (not sendeListe or #sendeListe == 0) ) then
			warteSeit = nil;
			Sperren(false);
			Status("Keine Antwort vom Server. Deine Meldung ist noch hier – bitte gleich noch einmal senden.", 1, 0.3, 0.3);
		end
	end
end);
sender:RegisterEvent("CHAT_MSG_ADDON");
sender:SetScript("OnEvent", function(self, event, prefix, nachricht)
	if ( prefix ~= PREFIX or not f ) then return; end
	local ok, onr, id = strmatch(nachricht, "^(OK) (%d+) (%d+)$");
	local fnr, grund = strmatch(nachricht, "^F (%d+) (.+)$");
	if ( ok and tonumber(onr) == nr ) then
		warteSeit = nil;
		Sperren(false);
		f.titel:SetText("");
		f.text:SetText("");
		Status("Danke! Deine Meldung M-" .. id .. " ist bei der Spielleitung angekommen." .. (mitSchuss
			and " Der Screenshot wird in der nächsten Minute automatisch angehängt. Fehlt er unter „Meine Meldungen“ auf der Website, häng ihn dort aus dem Ordner „Screenshots“ an."
			or " Den Stand siehst du auf der Website unter „Meine Meldungen“."), 0.3, 1, 0.3);
	elseif ( fnr and tonumber(fnr) == nr ) then
		warteSeit = nil;
		Sperren(false);
		Status(grund, 1, 0.3, 0.3);
	end
end);

-- ---------------------------------------------------------------- Fenster
local function ArtWaehlen(neu)
	art = neu;
	for _, k in ipairs(f.arten) do
		if ( k.wert == neu ) then k:LockHighlight(); else k:UnlockHighlight(); end
	end
	f.hinweis:SetText(HINWEIS[neu]);
	if ( f.schussHaken ) then f.schussHaken:SetChecked(neu == "fehler" and Screenshot ~= nil); end
	f.kopf:SetText(neu == "idee" and "Idee einreichen" or (neu == "frage" and "Frage an die Spielleitung" or "Fehler melden"));
end

local function BereichName(wert)
	for _, b in ipairs(BEREICHE) do if ( b[1] == wert ) then return b[2]; end end
	return BEREICHE[1][2];
end

local function Zeichen(s)
	local n = 0;
	for i = 1, #s do
		local b = strbyte(s, i);
		if ( b < 0x80 or b >= 0xC0 ) then n = n + 1; end
	end
	return n;
end

local function Zaehlen()
	f.zaehler:SetText(Zeichen(f.text:GetText() or "") .. " / " .. MAX_TEXT);
end

local function Bauen()
	f = CreateFrame("Frame", "WDBMeldenFrame", UIParent);
	f:SetSize(500, 460);
	f:SetPoint("CENTER", 0, 40);
	f:SetFrameStrata("DIALOG");
	f:SetToplevel(true);
	f:EnableMouse(true);
	f:SetMovable(true);
	f:RegisterForDrag("LeftButton");
	f:SetScript("OnDragStart", f.StartMoving);
	f:SetScript("OnDragStop", f.StopMovingOrSizing);
	f:SetBackdrop({ bgFile = "Interface\\DialogFrame\\UI-DialogBox-Background", edgeFile = "Interface\\DialogFrame\\UI-DialogBox-Border",
		tile = true, tileSize = 32, edgeSize = 32, insets = { left = 11, right = 12, top = 12, bottom = 11 } });
	f:Hide();
	tinsert(UISpecialFrames, "WDBMeldenFrame");

	f.kopf = f:CreateFontString(nil, "ARTWORK", "GameFontNormalLarge");
	f.kopf:SetPoint("TOP", 0, -20);
	local zu = CreateFrame("Button", nil, f, "UIPanelCloseButton");
	zu:SetPoint("TOPRIGHT", -6, -6);

	-- Art
	local l = f:CreateFontString(nil, "ARTWORK", "GameFontNormal");
	l:SetPoint("TOPLEFT", 24, -54);
	l:SetText("Art");
	f.arten = {};
	for i, a in ipairs(ARTEN) do
		local k = CreateFrame("Button", nil, f, "UIPanelButtonTemplate");
		k:SetSize(90, 22);
		k:SetPoint("TOPLEFT", 90 + (i - 1) * 96, -50);
		k:SetText(a[2]);
		k.wert = a[1];
		k:SetScript("OnClick", function() ArtWaehlen(a[1]); end);
		tinsert(f.arten, k);
	end

	-- Bereich
	l = f:CreateFontString(nil, "ARTWORK", "GameFontNormal");
	l:SetPoint("TOPLEFT", 24, -88);
	l:SetText("Bereich");
	local dd = CreateFrame("Frame", "WDBMeldenBereich", f, "UIDropDownMenuTemplate");
	dd:SetPoint("TOPLEFT", 72, -80);
	UIDropDownMenu_SetWidth(dd, 200);
	UIDropDownMenu_Initialize(dd, function()
		for _, b in ipairs(BEREICHE) do
			local info = UIDropDownMenu_CreateInfo();
			info.text, info.value, info.checked = b[2], b[1], (b[1] == bereich);
			info.func = function(self) bereich = self.value; UIDropDownMenu_SetText(dd, BereichName(bereich)); end;
			UIDropDownMenu_AddButton(info);
		end
	end);
	f.bereich = dd;

	-- Titel
	l = f:CreateFontString(nil, "ARTWORK", "GameFontNormal");
	l:SetPoint("TOPLEFT", 24, -124);
	l:SetText("Titel");
	local t = CreateFrame("EditBox", "WDBMeldenTitel", f, "InputBoxTemplate");
	t:SetSize(380, 20);
	t:SetPoint("TOPLEFT", 92, -120);
	t:SetAutoFocus(false);
	t:SetMaxLetters(MAX_TITEL);
	t:SetScript("OnEnterPressed", function() f.text:SetFocus(); end);
	t:SetScript("OnTabPressed", function() f.text:SetFocus(); end);
	t:SetScript("OnEscapePressed", function(self) self:ClearFocus(); end);
	f.titel = t;

	-- Text
	f.hinweis = f:CreateFontString(nil, "ARTWORK", "GameFontHighlightSmall");
	f.hinweis:SetPoint("TOPLEFT", 24, -150);
	f.hinweis:SetPoint("RIGHT", -24, 0);
	f.hinweis:SetJustifyH("LEFT");
	local box = CreateFrame("Frame", nil, f);
	box:SetPoint("TOPLEFT", 20, -168);
	box:SetPoint("BOTTOMRIGHT", -20, 104);
	box:SetBackdrop({ bgFile = "Interface\\Tooltips\\UI-Tooltip-Background", edgeFile = "Interface\\Tooltips\\UI-Tooltip-Border",
		tile = true, tileSize = 16, edgeSize = 16, insets = { left = 4, right = 4, top = 4, bottom = 4 } });
	box:SetBackdropColor(0, 0, 0, 0.75);
	local sf = CreateFrame("ScrollFrame", "WDBMeldenScroll", box, "UIPanelScrollFrameTemplate");
	sf:SetPoint("TOPLEFT", 8, -8);
	sf:SetPoint("BOTTOMRIGHT", -28, 8);
	local e = CreateFrame("EditBox", "WDBMeldenText", sf);
	e:SetMultiLine(true);
	e:SetAutoFocus(false);
	e:SetFontObject(ChatFontNormal);
	e:SetWidth(420);
	e:SetMaxLetters(MAX_TEXT);
	e:SetScript("OnEscapePressed", function(self) self:ClearFocus(); end);
	e:SetScript("OnTextChanged", function(self) if ( ScrollingEdit_OnTextChanged ) then ScrollingEdit_OnTextChanged(self, sf); end Zaehlen(); end);
	if ( ScrollingEdit_OnCursorChanged ) then e:SetScript("OnCursorChanged", ScrollingEdit_OnCursorChanged); end
	if ( ScrollingEdit_OnUpdate ) then e:SetScript("OnUpdate", function(self, el) ScrollingEdit_OnUpdate(self, el, sf); end); end
	sf:SetScrollChild(e);
	box:EnableMouse(true);
	box:SetScript("OnMouseDown", function() e:SetFocus(); end);
	f.text = e;

	f.zaehler = f:CreateFontString(nil, "ARTWORK", "GameFontDisableSmall");
	f.zaehler:SetPoint("TOPRIGHT", box, "BOTTOMRIGHT", -4, -4);

	local info = f:CreateFontString(nil, "ARTWORK", "GameFontDisableSmall");
	info:SetPoint("TOPLEFT", box, "BOTTOMLEFT", 4, -4);
	info:SetPoint("RIGHT", f.zaehler, "LEFT", -8, 0);
	info:SetJustifyH("LEFT");
	info:SetText("Mitgeschickt wird, wo du gerade bist und wie es um dich steht – nicht deine IP.");

	f.schussHaken = CreateFrame("CheckButton", "WDBMeldenSchuss", f, "UICheckButtonTemplate");
	f.schussHaken:SetSize(24, 24);
	f.schussHaken:SetPoint("BOTTOMLEFT", 20, 76);
	_G["WDBMeldenSchussText"]:SetText("Screenshot vom Spiel mitschicken (das Fenster verschwindet dafür kurz)");
	_G["WDBMeldenSchussText"]:SetFontObject(GameFontHighlightSmall);

	f.status = f:CreateFontString(nil, "ARTWORK", "GameFontNormal");
	f.status:SetPoint("BOTTOMLEFT", 24, 48);
	f.status:SetPoint("BOTTOMRIGHT", -24, 48);
	f.status:SetJustifyH("LEFT");
	f.status:SetHeight(28);

	f.senden = CreateFrame("Button", nil, f, "UIPanelButtonTemplate");
	f.senden:SetSize(130, 24);
	f.senden:SetPoint("BOTTOMRIGHT", -150, 20);
	f.senden:SetText("Senden");
	f.senden:SetScript("OnClick", function() Senden(); end);
	local ab = CreateFrame("Button", nil, f, "UIPanelButtonTemplate");
	ab:SetSize(110, 24);
	ab:SetPoint("BOTTOMRIGHT", -24, 20);
	ab:SetText(CLOSE or "Schließen");
	ab:SetScript("OnClick", function() f:Hide(); end);
end

local function Oeffnen()
	if ( not warteSeit ) then Status(""); end
	f:Show();
	f.titel:SetFocus();
end

-- SW-31: Der Screenshot beim Öffnen ließ das Spiel kurz hängen (volle Auflösung, auf Retina ~3000 px). Jetzt erst beim
-- Senden und nur mit Häkchen: Fenster einen Frame lang ausblenden, Screenshot in niedriger JPEG-Qualität, dann senden.
local SCHUSS_QUALITAET = "3";
local schuss = nil;   -- nil | -1 (Fenster ausblenden) | Sekunden seit dem Auslösen
local altQualitaet, altFormat;
local schussFrame = CreateFrame("Frame");
schussFrame:Hide();
local function SchussFertig(ok)
	schuss = nil;
	schussFrame:Hide();
	if ( altQualitaet ) then SetCVar("screenshotQuality", altQualitaet); altQualitaet = nil; end
	if ( altFormat ) then SetCVar("screenshotFormat", altFormat); altFormat = nil; end
	mitSchuss = ok;
	f:Show();
	SendenJetzt();
end
schussFrame:RegisterEvent("SCREENSHOT_SUCCEEDED");
schussFrame:RegisterEvent("SCREENSHOT_FAILED");
schussFrame:SetScript("OnEvent", function(self, event)
	if ( not schuss or schuss < 0 ) then return; end
	SchussFertig(event == "SCREENSHOT_SUCCEEDED");
end);
schussFrame:SetScript("OnUpdate", function(self, vergangen)
	if ( not schuss ) then self:Hide(); return; end
	if ( schuss < 0 ) then   -- erster Frame: das Meldefenster ist jetzt weg
		schuss = 0;
		altQualitaet = GetCVar and GetCVar("screenshotQuality");
		if ( altQualitaet ) then SetCVar("screenshotQuality", SCHUSS_QUALITAET); end
		-- SW-54: hochgeladen wird nur JPEG (TGA wäre viel zu groß)
		altFormat = GetCVar and GetCVar("screenshotFormat");
		if ( altFormat and altFormat ~= "jpeg" ) then SetCVar("screenshotFormat", "jpeg"); else altFormat = nil; end
		schussZeit = time and time() or 0;
		Screenshot();
		return;
	end
	schuss = schuss + vergangen;
	if ( schuss > 3 ) then SchussFertig(false); end
end);

Senden = function()
	local titel = strtrim(gsub(f.titel:GetText() or "", "|", "/"));
	if ( titel == "" ) then
		Status("Bitte gib einen kurzen Titel ein.", 1, 0.3, 0.3);
		f.titel:SetFocus();
		return;
	end
	mitSchuss = false;
	if ( f.schussHaken:GetChecked() and Screenshot and not schuss ) then
		f.titel:ClearFocus();
		f.text:ClearFocus();
		f:Hide();
		schuss = -1;
		schussFrame:Show();
		return;
	end
	SendenJetzt();
end;

function WDB_Melden(neueArt)
	if ( not f ) then Bauen(); end
	if ( HelpFrame and HelpFrame:IsShown() ) then HideUIPanel(HelpFrame); end
	ArtWaehlen(neueArt or "fehler");
	UIDropDownMenu_SetText(f.bereich, BereichName(bereich));
	Zaehlen();
	Oeffnen();
end

SLASH_WDBBUG1, SLASH_WDBBUG2 = "/bug", "/fehler";
SlashCmdList["WDBBUG"] = function() WDB_Melden("fehler"); end;
SLASH_WDBIDEE1 = "/idee";
SlashCmdList["WDBIDEE"] = function() WDB_Melden("idee"); end;

-- ---------------------------------------------------------------- Knöpfe im Hilfe-Fenster
-- Neben „Lag melden“ und „Feststecken“ ist Platz. Die Knöpfe des Originalfensters werden über ihren Text gefunden.
local function Suchen(rahmen, texte, tiefe)
	if ( not rahmen or tiefe > 4 ) then return; end
	for _, k in ipairs({ rahmen:GetChildren() }) do
		if ( k:IsObjectType("Button") and k.GetText and texte[k:GetText() or ""] ) then return k; end
		local x = Suchen(k, texte, tiefe + 1);
		if ( x ) then return x; end
	end
end

local function KnopfNeben(nachbar, text, neueArt)
	local k = CreateFrame("Button", nil, nachbar:GetParent(), "UIPanelButtonTemplate");
	k:SetSize(nachbar:GetWidth(), nachbar:GetHeight());
	k:SetPoint("LEFT", nachbar, "RIGHT", 14, 0);
	k:SetText(text);
	-- Schrift wie die Nachbarknöpfe (weiß statt Gold)
	if ( nachbar.GetNormalFontObject and nachbar:GetNormalFontObject() ) then k:SetNormalFontObject(nachbar:GetNormalFontObject()); end
	if ( nachbar.GetHighlightFontObject and nachbar:GetHighlightFontObject() ) then k:SetHighlightFontObject(nachbar:GetHighlightFontObject()); end
	k:SetScript("OnClick", function() WDB_Melden(neueArt); end);
	return k;
end

local start = CreateFrame("Frame");
start:RegisterEvent("PLAYER_LOGIN");
start:SetScript("OnEvent", function()
	-- Nur auf der Seite der Wissensdatenbank suchen: die Willkommensseite hat eigene Knöpfe mit gleichem Text
	local lag = KnowledgeBaseFrameLag or Suchen(KnowledgeBaseFrame, { ["Lag melden"] = true, ["Report Lag"] = true }, 0);
	local fest = KnowledgeBaseFrameStuck or Suchen(KnowledgeBaseFrame, { ["Feststecken"] = true, ["I'm Stuck"] = true, ["Character Stuck"] = true }, 0);
	if ( lag and fest ) then
		WDB_KnopfFehler = KnopfNeben(lag, "Fehler melden", "fehler");
		WDB_KnopfIdee = KnopfNeben(fest, "Idee einreichen", "idee");
	elseif ( KnowledgeBaseFrame ) then
		-- Rückfall: unten mittig im Fenster
		WDB_KnopfFehler = CreateFrame("Button", nil, KnowledgeBaseFrame, "UIPanelButtonTemplate");
		WDB_KnopfFehler:SetSize(150, 22);
		WDB_KnopfFehler:SetPoint("BOTTOM", KnowledgeBaseFrame, "BOTTOM", 60, 40);
		WDB_KnopfFehler:SetText("Fehler melden");
		WDB_KnopfFehler:SetScript("OnClick", function() WDB_Melden("fehler"); end);
		WDB_KnopfIdee = CreateFrame("Button", nil, KnowledgeBaseFrame, "UIPanelButtonTemplate");
		WDB_KnopfIdee:SetSize(150, 22);
		WDB_KnopfIdee:SetPoint("TOP", WDB_KnopfFehler, "BOTTOM", 0, -6);
		WDB_KnopfIdee:SetText("Idee einreichen");
		WDB_KnopfIdee:SetScript("OnClick", function() WDB_Melden("idee"); end);
	end
end);
