-- Fragt Cain (Epic SW-599, Addon SW-603): Deckard Cain beantwortet Fragen zu Quests, Gegenständen, Orten und Lore.
-- Fenster im Stil des Almanachs (gemaltes Pergament, Tinte statt Chatfarben): Verlauf als Einträge – die Frage des Helden,
-- „Cain blättert …“ (verschwindet, sobald die Antwort da ist), Cains Antwort mit Verweisen in seine Bücher (öffnen den Almanach),
-- „Genauer nachschlagen“ (Datenblatt: Fundorte, Beute, Herkunft – kommt mit der Antwort), „In Chat übernehmen“ für Befehle und „Hilfreich“ / „Korrigieren“.
-- Öffnen: /cain, /frag, Knopf „Fragt Cain“ im Hilfe-Fenster, „Cain fragen“ im Almanach. Der Server
-- (lua_scripts/Wissensdatenbank/FragtCain.lua) sagt beim Einloggen, ob Cain für dieses Konto da ist (Schalter „fragt-cain“).
--
-- Protokoll (Präfix „SWFC“, Flüstern an sich selbst): siehe Kopf von lua_scripts/Wissensdatenbank/FragtCain.lua.

WDB_FragtCain = WDB_FragtCain or {};
local FC = WDB_FragtCain;

local PREFIX = "SWFC";
local MAX_ZEICHEN = 300;
local STUECK = 200;          -- Byte je Teil
local WARTEN = 90;           -- Sekunden, dann gibt das Fenster auf
local MAX_EINTRAEGE = 40;    -- so viele Einträge behält der Verlauf
local BREITE, HOEHE = 900, 600;
local SEITE = 230;            -- Breite der linken Leiste (Archiv, Gespräche)
local ALMANACH = { q = true, i = true, n = true, g = true, m = true };

-- Helle Schrift auf dunklem Grund (SW-841, Mockup 13.12.): Gold für Namen, Blau für Verweise
local TINTE, NAME, LEISE, VERWEIS, GRUEN, ROST, ZART = "|cffe8dcc0", "|cffe6c87a", "|cff9a8f7a", "|cff7fb0ff", "|cff6fd06f", "|cffff8a4a",
	"|cff6b6355";

local aktiv = nil;                -- nil = unbekannt (Server hat noch nicht geantwortet)
local nr = 0;
local wartend = {};               -- [nr] = { seit, frage }
local zuNr = {};                  -- [frageId] = nr
local eingang = {};               -- [frageId] = { teile = {}, n }
local antworten = {};             -- [frageId] = { datenblatt = {…}, genauer = bool, gezeigt = bool, bewertet = bool }
local eintraege = {};             -- Verlauf: { art = frage|warten|antwort|hinweis, … }
local gespraech = { eintraege = eintraege };   -- das Gespräch, das gerade offen ist; gespeichert wird es mit der ersten Frage (SW-841 Stufe 4)
local MAX_GESPRAECHE = 8;
local MAX_MERKLISTE = 60;
local ansicht = "g";               -- g = Gespräch, m = Merkliste
local Liste;                      -- Liste „Kürzliche Gespräche“ neu zeichnen (weiter unten)

-- ---------------------------------------------------------------- Fenster
local f = CreateFrame("Frame", "WDBFragtCainFrame", UIParent);
f:SetSize(BREITE, HOEHE);
f:SetPoint("CENTER", -180, 20);
f:SetFrameStrata("HIGH");
f:SetToplevel(true);
f:EnableMouse(true);
f:SetMovable(true);
f:SetClampedToScreen(true);
f:RegisterForDrag("LeftButton");
f:SetScript("OnDragStart", f.StartMoving);
f:SetScript("OnDragStop", f.StopMovingOrSizing);
f:SetBackdrop({
	bgFile = "Interface\\DialogFrame\\UI-DialogBox-Background",
	edgeFile = "Interface\\DialogFrame\\UI-DialogBox-Border",
	tile = true, tileSize = 32, edgeSize = 32,
	insets = { left = 11, right = 12, top = 12, bottom = 11 },
});
f:Hide();
tinsert(UISpecialFrames, "WDBFragtCainFrame");   -- Esc schließt

do
	local grund = f:CreateTexture(nil, "BACKGROUND");   -- dunkler Grund
	grund:SetTexture(0.05, 0.05, 0.07, 0.96);
	grund:SetPoint("TOPLEFT", 11, -12);
	grund:SetPoint("BOTTOMRIGHT", -12, 11);
	local leiste = f:CreateTexture(nil, "BORDER");      -- linke Leiste
	leiste:SetTexture(0.09, 0.08, 0.07, 0.95);
	leiste:SetPoint("TOPLEFT", 14, -96);
	leiste:SetPoint("BOTTOMLEFT", 14, 14);
	leiste:SetWidth(SEITE);
	local inhalt = f:CreateTexture(nil, "BORDER");      -- Gesprächsfläche
	inhalt:SetTexture(0.03, 0.03, 0.04, 0.9);
	inhalt:SetPoint("TOPLEFT", SEITE + 20, -134);
	inhalt:SetPoint("BOTTOMRIGHT", -16, 84);
	local trenner = f:CreateTexture(nil, "ARTWORK");
	trenner:SetTexture(0.55, 0.42, 0.15, 0.8);
	trenner:SetHeight(1);
	trenner:SetPoint("TOPLEFT", 14, -96);
	trenner:SetPoint("TOPRIGHT", -14, -96);
end

local bild = f:CreateTexture(nil, "OVERLAY");
if ( bild:SetTexture("Interface\\AddOns\\Wissensdatenbank\\Bilder\\portraet") ) then
	bild:SetWidth(84);
	bild:SetHeight(84);
	bild:SetPoint("TOPLEFT", 8, -6);
else
	bild:Hide();
end
local titel = f:CreateFontString(nil, "ARTWORK", "GameFontNormalHuge");
titel:SetPoint("TOPLEFT", 104, -22);
titel:SetText("Fragt Cain");
local untertitel = f:CreateFontString(nil, "ARTWORK", "GameFontHighlight");
untertitel:SetPoint("TOPLEFT", titel, "BOTTOMLEFT", 0, -6);
untertitel:SetText("Der Chronist der Höhlen der Zeit beantwortet Eure Fragen.");
local zu = CreateFrame("Button", nil, f, "UIPanelCloseButton");
zu:SetPoint("TOPRIGHT", -6, -6);

-- Reiter: Gespräch (dieses Fenster), Almanach (öffnet das Almanach-Fenster), Merkliste (folgt)
local reiter = {};
local function ReiterKnopf(nr, text, x, fertig, klick)
	local k = CreateFrame("Button", nil, f);
	k:SetSize(130, 26);
	k:SetPoint("TOPLEFT", SEITE + 20 + x, -102);
	local t = k:CreateFontString(nil, "ARTWORK", "GameFontNormal");
	t:SetPoint("CENTER");
	t:SetText(text);
	local u = k:CreateTexture(nil, "ARTWORK");   -- Strich unter dem aktiven Reiter
	u:SetTexture(0.9, 0.75, 0.3, 1);
	u:SetHeight(2);
	u:SetPoint("BOTTOMLEFT"); u:SetPoint("BOTTOMRIGHT");
	k.unter = u;
	if ( not fertig ) then t:SetTextColor(0.45, 0.42, 0.36); end
	k:SetScript("OnClick", klick);
	if ( nr ~= 1 ) then u:Hide(); end
	reiter[nr] = k;
	return k;
end
ReiterKnopf(1, "Gespräch", 0, true, function() FC.Ansicht("g"); end);
ReiterKnopf(2, "Almanach", 136, true, function()
	if ( WDBQuestHilfeFrame ) then WDBQuestHilfeFrame:Show(); WDBQuestHilfeFrame:Raise(); end
end);
ReiterKnopf(3, "Merkliste", 272, true, function() FC.Ansicht("m"); end);

-- Schrift: gut lesbare Spielschrift (Morpheus war schlecht lesbar, SW-336)
local schrift = CreateFont("WDBFragtCainSchrift");
schrift:SetFont(GameFontHighlight:GetFont());
schrift:SetTextColor(0.91, 0.86, 0.75);
schrift:SetShadowOffset(0, 0);

-- Gespräch als Karten (SW-841 Stufe 3): Scrollfläche, je Eintrag eine Karte aus einem Pool
local KW = BREITE - SEITE - 24 - 36;   -- Breite der Karten
local scroll = CreateFrame("ScrollFrame", "WDBFragtCainScroll", f, "UIPanelScrollFrameTemplate");
scroll:SetPoint("TOPLEFT", SEITE + 24, -140);
scroll:SetPoint("BOTTOMRIGHT", -34, 90);
local inhalt = CreateFrame("Frame", nil, scroll);
inhalt:SetSize(KW, 10);
scroll:SetScrollChild(inhalt);
scroll:EnableMouseWheel(true);
scroll:SetScript("OnMouseWheel", function(self, d)
	local balken = _G["WDBFragtCainScrollScrollBar"];
	if ( balken ) then balken:SetValue(balken:GetValue() - d * 50); end
end);
local nachUnten = false;
local scrollHelfer = CreateFrame("Frame");
scrollHelfer:SetScript("OnUpdate", function()
	if ( nachUnten ) then
		nachUnten = false;
		scroll:UpdateScrollChildRect();
		scroll:SetVerticalScroll(scroll:GetVerticalScrollRange());
	end
end);

-- Antwortart (SW-841 Stufe 2): „Nur Hinweise“ (Vorgabe) oder „Genaue Lösung“ (Orte und Zahlen gleich)
local genau = false;
local hinweisKnopf = CreateFrame("CheckButton", "WDBFragtCainHinweise", f, "UIRadioButtonTemplate");
local genauKnopf = CreateFrame("CheckButton", "WDBFragtCainGenau", f, "UIRadioButtonTemplate");
hinweisKnopf:SetPoint("BOTTOMLEFT", SEITE + 26, 14);
_G["WDBFragtCainHinweiseText"]:SetText("Nur Hinweise");
genauKnopf:SetPoint("LEFT", _G["WDBFragtCainHinweiseText"], "RIGHT", 24, 0);
_G["WDBFragtCainGenauText"]:SetText("Genaue Lösung");
local function Modus(g)
	genau = g;
	hinweisKnopf:SetChecked(not g);
	genauKnopf:SetChecked(g);
end
hinweisKnopf:SetScript("OnClick", function() Modus(false); end);
genauKnopf:SetScript("OnClick", function() Modus(true); end);
Modus(false);
local function ModusTipp(self, titel, text)
	GameTooltip:SetOwner(self, "ANCHOR_TOP");
	GameTooltip:SetText(titel, 1, 1, 1);
	GameTooltip:AddLine(text, nil, nil, nil, true);
	GameTooltip:Show();
end
hinweisKnopf:SetScript("OnEnter", function(self) ModusTipp(self, "Nur Hinweise", "Cain gibt zuerst nur einen Hinweis – das Genaue (Koordinaten, Dropchancen) steht dann hinter „Genauer nachschlagen“."); end);
genauKnopf:SetScript("OnEnter", function(self) ModusTipp(self, "Genaue Lösung", "Cain nennt gleich Orte und Zahlen."); end);
hinweisKnopf:SetScript("OnLeave", function() GameTooltip:Hide(); end);
genauKnopf:SetScript("OnLeave", function() GameTooltip:Hide(); end);
local fuss = f:CreateFontString(nil, "ARTWORK", "GameFontDisableSmall");
fuss:SetPoint("BOTTOMRIGHT", -24, 20);
fuss:SetText("Classic · Silberwacht");

local eingabe = CreateFrame("EditBox", "WDBFragtCainEingabe", f, "InputBoxTemplate");
eingabe:SetHeight(22);
eingabe:SetPoint("BOTTOMLEFT", SEITE + 32, 46);
eingabe:SetPoint("BOTTOMRIGHT", -126, 46);
eingabe:SetAutoFocus(false);
eingabe:SetMaxLetters(MAX_ZEICHEN);
local platzhalter = eingabe:CreateFontString(nil, "ARTWORK", "GameFontDisableSmall");
platzhalter:SetPoint("LEFT", 4, 0);
platzhalter:SetText("Was möchtet Ihr wissen?");
local fokus = false;   -- selbst gemerkt: EditBox:HasFocus() gibt es nicht in jedem 3.3.5-Client
local function Platzhalter()
	if ( eingabe:GetText() == "" and not fokus ) then platzhalter:Show(); else platzhalter:Hide(); end
end
eingabe:SetScript("OnTextChanged", Platzhalter);
eingabe:SetScript("OnEditFocusGained", function() fokus = true; platzhalter:Hide(); end);
eingabe:SetScript("OnEditFocusLost", function() fokus = false; Platzhalter(); end);

local fragenKnopf = CreateFrame("Button", "WDBFragtCainFragen", f, "UIPanelButtonTemplate");
fragenKnopf:SetSize(100, 24);
fragenKnopf:SetPoint("LEFT", eingabe, "RIGHT", 8, 0);
fragenKnopf:SetText("Fragen");

-- ---------------------------------------------------------------- Verlauf zeichnen
local Klick;   -- weiter unten
local punkte = 0;
local HILFE = { s = "Diese Seite im Almanach aufschlagen (dort auch Karte und Tipps)",
	g = "Fundorte, Beute, Herkunft – das Genaue aus Cains Büchern", b = "Sagt Cain, ob seine Antwort geholfen hat",
	c = "Befehl ins Chatfenster setzen (nicht abgeschickt)" };
local SYM_IHR, SYM_CAIN = "Interface\\Icons\\INV_Misc_Note_01", "Interface\\Icons\\INV_Misc_Book_09";
local FARBEN = { gold = { 0.9, 0.78, 0.48 }, blau = { 0.5, 0.69, 1 }, gruen = { 0.44, 0.82, 0.44 }, rost = { 1, 0.54, 0.29 }, grau = { 0.6, 0.56, 0.48 } };
local karten = {};

-- Pool: kleine Teile einer Karte wiederverwenden (Frames lassen sich nicht löschen)
local function Teil(k, art, machen)
	local n = (k["n" .. art] or 0) + 1;
	k["n" .. art] = n;
	local t = k[art][n];
	if ( not t ) then t = machen(k); k[art][n] = t; end
	t:Show();
	return t;
end
local function MacheFs(k) local t = k:CreateFontString(nil, "ARTWORK"); t:SetFontObject(schrift); t:SetJustifyH("LEFT"); t:SetJustifyV("TOP"); return t; end
local function MacheTx(k) return k:CreateTexture(nil, "BORDER"); end
local function MacheTk(k)   -- Textknopf (Verweis)
	local b = CreateFrame("Button", nil, k);
	b.t = b:CreateFontString(nil, "ARTWORK", "GameFontHighlight");
	b.t:SetPoint("LEFT");
	b:SetScript("OnEnter", function(self)
		if ( self.hilfe ) then GameTooltip:SetOwner(self, "ANCHOR_TOP"); GameTooltip:SetText(self.hilfe, 1, 1, 1, 1, true); GameTooltip:Show(); end
	end);
	b:SetScript("OnLeave", function() GameTooltip:Hide(); end);
	b:SetScript("OnClick", function(self) if ( self.art ) then Klick(self.art, self.daten); end end);
	return b;
end
local function MacheRk(k)   -- roter Knopf
	local b = CreateFrame("Button", nil, k, "UIPanelButtonTemplate");
	b:SetSize(140, 22);
	b:SetScript("OnClick", function(self) if ( self.art ) then Klick(self.art, self.daten); end end);
	return b;
end

local function Karte(i)
	local k = karten[i];
	if ( k ) then return k; end
	k = CreateFrame("Frame", nil, inhalt);
	k:SetWidth(KW);
	k.fs, k.tx, k.tk, k.rk = {}, {}, {}, {};
	k.bg = k:CreateTexture(nil, "BACKGROUND");
	k.bg:SetAllPoints();
	k.sym = k:CreateTexture(nil, "ARTWORK");
	k.sym:SetSize(30, 30);
	k.sym:SetPoint("TOPLEFT", 10, -9);
	k.name = k:CreateFontString(nil, "ARTWORK", "GameFontNormalLarge");
	k.name:SetPoint("TOPLEFT", 50, -9);
	k.zeit = k:CreateFontString(nil, "ARTWORK", "GameFontDisableSmall");
	k.zeit:SetPoint("TOPRIGHT", -12, -12);
	k.text = MacheFs(k);
	k.text:SetPoint("TOPLEFT", 50, -32);
	k.text:SetWidth(KW - 66);
	karten[i] = k;
	return k;
end

local function Textknopf(k, text, farbe, x, y, art, daten)
	local b = Teil(k, "tk", MacheTk);
	local c = FARBEN[farbe];
	b.t:SetTextColor(c[1], c[2], c[3]);
	b.t:SetText(text);
	b:SetSize(b.t:GetStringWidth() + 4, 18);
	b:ClearAllPoints();
	b:SetPoint("TOPLEFT", k, "TOPLEFT", x, y);
	b.art, b.daten, b.hilfe = art, daten, art and HILFE[art];
	return b;
end
local function Zeile(k, text, x, y, breite)
	local t = Teil(k, "fs", MacheFs);
	t:ClearAllPoints();
	t:SetPoint("TOPLEFT", k, "TOPLEFT", x, y);
	t:SetWidth(breite);
	t:SetText(text);
	return t;
end

-- Eine Karte füllen, Höhe zurückgeben
local function Fuellen(k, e, nr)
	for _, a in ipairs({ "fs", "tx", "tk", "rk" }) do
		k["n" .. a] = 0;
		for _, t in ipairs(k[a]) do t:Hide(); end
	end
	local ihr = e.art == "frage";
	k.bg:SetTexture(ihr and 0.1 or 0.13, ihr and 0.1 or 0.11, ihr and 0.12 or 0.09, 0.9);
	k.sym:SetTexture(ihr and SYM_IHR or SYM_CAIN);
	k.name:SetText(ihr and "Ihr" or "Cain");
	k.zeit:SetText(e.zeit and ((not e.tag or e.tag == date("%d.%m.") and "Heute" or e.tag) .. ", " .. e.zeit) or "");
	local text = e.text or "";
	if ( e.art == "warten" ) then text = ZART .. "blättert in seinen Büchern" .. strrep(".", 1 + punkte % 3) .. "|r"; end
	k.text:SetText(text);
	local y = -32 - k.text:GetStringHeight() - 10;
	if ( e.art ~= "antwort" ) then return -y + 6; end
	local a = antworten[e.id];
	if ( a and a.gezeigt ) then
		for _, d in ipairs(a.datenblatt) do
			local z = Zeile(k, GRUEN .. d[1] .. ":|r " .. TINTE .. d[2] .. "|r", 50, y, KW - 66);
			y = y - z:GetStringHeight() - 3;
		end
		y = y - 5;
	end
	for _, b in ipairs(e.befehle or {}) do   -- Befehlskasten
		local kasten = Teil(k, "tx", MacheTx);
		kasten:SetTexture(0.03, 0.03, 0.04, 0.95);
		kasten:ClearAllPoints();
		kasten:SetPoint("TOPLEFT", k, "TOPLEFT", 50, y);
		kasten:SetSize(KW - 66 - 150, 28);
		local z = Zeile(k, GRUEN .. b .. "|r", 60, y - 7, KW - 66 - 170);
		local r = Teil(k, "rk", MacheRk);
		r:ClearAllPoints();
		r:SetPoint("TOPLEFT", k, "TOPLEFT", KW - 16 - 140, y - 3);
		r:SetText("In Chat übernehmen");
		r.art, r.daten = "c", b;
		y = y - 36;
	end
	if ( #e.quellen > 0 ) then   -- Quelle: Verweise in den Almanach
		local q = Zeile(k, LEISE .. "Quelle:|r", 50, y - 2, 60);
		local x = 50 + q:GetStringWidth() + 8;
		for _, b in ipairs(e.quellen) do
			if ( b.typ ) then
				local t = Textknopf(k, b.titel, "blau", x, y, "s", b.typ .. ":" .. b.id);
				x = x + t:GetWidth() + 10;
			else
				local z = Zeile(k, LEISE .. "„" .. (b.titel or "?") .. "“|r", x, y - 2, 200);
				x = x + min(z:GetStringWidth(), 200) + 10;
			end
		end
		y = y - 24;
	end
	local x = 50;   -- Aktionen
	if ( a and #a.datenblatt > 0 and not a.gezeigt ) then
		local t = Textknopf(k, "Genauer nachschlagen", "gruen", x, y, "g", tostring(e.id));
		x = x + t:GetWidth() + 16;
	end
	if ( e.merk ) then
		Textknopf(k, "Aus der Merkliste entfernen", "rost", x, y, "m", tostring(e.id));
		return -y + 24;
	end
	if ( a and e.bewertbar and not a.bewertet ) then
		local t = Textknopf(k, "Hilfreich", "gruen", x, y, "b", e.id .. ":1");
		x = x + t:GetWidth() + 16;
		Textknopf(k, "Korrigieren", "rost", x, y, "b", e.id .. ":-1");
	elseif ( a and a.bewertet ) then
		local z = Zeile(k, LEISE .. a.bewertet .. "|r", x, y - 2, 300);
		x = x + min(z:GetStringWidth(), 300) + 16;
	end
	if ( a ) then
		local t = Textknopf(k, e.gemerkt and "Gemerkt" or "Merken", e.gemerkt and "gold" or "grau", KW - 90, y, "m", tostring(e.id));
	end
	return -y + 24;
end

local function Merkeintraege()
	local aus = {};
	for _, m in ipairs(WDBFragtCainDB and WDBFragtCainDB.m or {}) do
		tinsert(aus, { art = "antwort", merk = true, id = m.id, text = LEISE .. "Frage: " .. (m.frage or "?") .. "|r\n" .. TINTE .. (m.text or "") .. "|r",
			quellen = m.quellen or {}, befehle = m.befehle or {}, zeit = m.zeit, tag = m.tag });
	end
	return aus;
end

local leereMerk = f:CreateFontString(nil, "ARTWORK", "GameFontDisable");
leereMerk:SetPoint("TOP", scroll, "TOP", 0, -40);
leereMerk:SetWidth(KW - 100);
leereMerk:SetText("Noch nichts gemerkt. Auf einer Antwort von Cain könnt Ihr „Merken“ wählen.");

local function Zeichnen(bleibe)
	local y = -4;
	local liste = ansicht == "m" and Merkeintraege() or eintraege;
	if ( ansicht == "m" and #liste == 0 ) then leereMerk:Show(); else leereMerk:Hide(); end
	for i, e in ipairs(liste) do
		local k = Karte(i);
		local h = Fuellen(k, e, i);
		k:ClearAllPoints();
		k:SetPoint("TOPLEFT", inhalt, "TOPLEFT", 0, y);
		k:SetHeight(h);
		k:Show();
		y = y - h - 8;
	end
	for i = #liste + 1, #karten do karten[i]:Hide(); end
	inhalt:SetHeight(max(-y + 4, 10));
	if ( not bleibe ) then nachUnten = true; end
end

local function Merken()
	if ( not WDBFragtCainDB or gespraech.gemerkt or #gespraech.eintraege == 0 ) then return; end
	for _, e in ipairs(gespraech.eintraege) do
		if ( e.art == "frage" ) then
			gespraech.titel = strsub(e.text, 1, 60);
			break;
		end
	end
	if ( not gespraech.titel ) then return; end
	gespraech.gemerkt = true;
	gespraech.t = time();
	tinsert(WDBFragtCainDB.g, 1, gespraech);
	while ( #WDBFragtCainDB.g > MAX_GESPRAECHE ) do tremove(WDBFragtCainDB.g); end
end

local function Eintrag(e)
	e.zeit = e.zeit or date("%H:%M");
	e.tag = e.tag or date("%d.%m.");
	tinsert(eintraege, e);
	while ( #eintraege > MAX_EINTRAEGE ) do tremove(eintraege, 1); end
	Zeichnen();
	Merken();
	if ( Liste ) then Liste(); end
end

local function Hinweis(text)
	Eintrag({ art = "hinweis", text = text });
end

-- „Cain blättert …“ der Frage nr durch etwas anderes ersetzen (nr unbekannt: das letzte „blättert …“)
local function WartenErsetzen(n, neu)
	for i = #eintraege, 1, -1 do
		if ( eintraege[i].art == "warten" and (n == nil or eintraege[i].nr == n) ) then
			if ( neu ) then neu.zeit = neu.zeit or date("%H:%M"); neu.tag = neu.tag or date("%d.%m."); eintraege[i] = neu; else tremove(eintraege, i); end
			Zeichnen();
			return;
		end
	end
	if ( neu ) then Eintrag(neu); end
end

-- ---------------------------------------------------------------- Linke Leiste (SW-841 Stufe 1: Neues Gespräch; Archiv und Verlauf folgen)
local neuKnopf = CreateFrame("Button", "WDBFragtCainNeu", f, "UIPanelButtonTemplate");
neuKnopf:SetSize(SEITE - 20, 28);
neuKnopf:SetPoint("TOPLEFT", 24, -108);
neuKnopf:SetText("Neues Gespräch");
neuKnopf:SetScript("OnClick", function()
	for _ in pairs(wartend) do return; end   -- während Cain noch blättert, nicht verwerfen
	gespraech = { eintraege = {} };
	eintraege = gespraech.eintraege;
	if ( ansicht ~= "g" ) then FC.Ansicht("g"); end
	Zeichnen();
	if ( FC.Begruessung ) then FC.Begruessung(); end
	if ( Liste ) then Liste(); end
	eingabe:SetFocus();
end);
local archiv = f:CreateFontString(nil, "ARTWORK", "GameFontNormalLarge");
archiv:SetPoint("TOPLEFT", 26, -156);
archiv:SetText("Wissensarchiv");
local archivHinweis = f:CreateFontString(nil, "ARTWORK", "GameFontDisableSmall");
archivHinweis:SetPoint("TOPLEFT", archiv, "BOTTOMLEFT", 0, -6);
archivHinweis:SetWidth(SEITE - 24);
archivHinweis:SetJustifyH("LEFT");
archivHinweis:SetText("Quests, Befehle & Bots, Welt & Reisen, Berufe, Serverwissen – folgt.");
local kuerzlich = f:CreateFontString(nil, "ARTWORK", "GameFontNormalLarge");
kuerzlich:SetPoint("TOPLEFT", 26, -262);
kuerzlich:SetText("Kürzliche Gespräche");
local kuerzlichHinweis = f:CreateFontString(nil, "ARTWORK", "GameFontDisableSmall");
kuerzlichHinweis:SetPoint("TOPLEFT", kuerzlich, "BOTTOMLEFT", 0, -6);
kuerzlichHinweis:SetWidth(SEITE - 24);
kuerzlichHinweis:SetJustifyH("LEFT");
kuerzlichHinweis:SetText("Eure Fragen an Cain erscheinen hier.");

local zeilen = {};
local function Datum(t)
	return (date("%d.%m.%Y", t) == date("%d.%m.%Y")) and "Heute" or date("%d.%m.", t);
end
Liste = function()
	local db = WDBFragtCainDB and WDBFragtCainDB.g or {};
	if ( #db == 0 ) then kuerzlichHinweis:Show(); else kuerzlichHinweis:Hide(); end
	for i = 1, MAX_GESPRAECHE do
		local g = db[i];
		local z = zeilen[i];
		if ( g and not z ) then
			z = CreateFrame("Button", nil, f);
			z:SetSize(SEITE - 16, 24);
			z:SetPoint("TOPLEFT", 20, -284 - (i - 1) * 26);
			z.bg = z:CreateTexture(nil, "BACKGROUND");
			z.bg:SetAllPoints();
			z.bg:SetTexture(0.8, 0.6, 0.2, 0.18);
			z.name = z:CreateFontString(nil, "ARTWORK", "GameFontHighlightSmall");
			z.name:SetPoint("LEFT", 6, 0);
			z.name:SetWidth(SEITE - 76);
			z.name:SetJustifyH("LEFT");
			z.datum = z:CreateFontString(nil, "ARTWORK", "GameFontDisableSmall");
			z.datum:SetPoint("RIGHT", -4, 0);
			z.mark = z:CreateTexture(nil, "HIGHLIGHT");
			z.mark:SetAllPoints();
			z.mark:SetTexture(1, 1, 1, 0.08);
			z:SetScript("OnClick", function(self)
				for _ in pairs(wartend) do return; end   -- Cain blättert noch
				local g2 = WDBFragtCainDB.g[self.nr];
				if ( not g2 ) then return; end
				for n = #g2.eintraege, 1, -1 do
					if ( g2.eintraege[n].art == "warten" ) then tremove(g2.eintraege, n); end
				end
				gespraech = g2;
				eintraege = g2.eintraege;
				if ( ansicht ~= "g" ) then FC.Ansicht("g"); end
				Zeichnen();
				Liste();
			end);
			zeilen[i] = z;
		end
		if ( z ) then
			if ( g ) then
				z.nr = i;
				z.name:SetText(g.titel or "…");
				z.datum:SetText(Datum(g.t or time()));
				if ( g == gespraech ) then z.bg:Show(); else z.bg:Hide(); end
				z:Show();
			else
				z:Hide();
			end
		end
	end
end

-- ---------------------------------------------------------------- Senden
local function TeileUtf8(text)
	local aus, i = {}, 1;
	while ( i <= #text ) do
		local e = min(i + STUECK - 1, #text);
		while ( e < #text and e > i ) do
			local b = strbyte(text, e + 1);
			if ( b < 128 or b >= 192 ) then break; end
			e = e - 1;
		end
		tinsert(aus, strsub(text, i, e));
		i = e + 1;
	end
	return aus;
end

local function Senden(text)
	SendAddonMessage(PREFIX, text, "WHISPER", UnitName("player"));
end

function FC.Fragen(text)
	text = strtrim(gsub(text or "", "|", "/"));
	if ( text == "" ) then return; end
	if ( not aktiv ) then
		Hinweis("Ich bin noch nicht in dieser Welt angekommen, mein Freund. Habt ein wenig Geduld.");
		return;
	end
	for _ in pairs(wartend) do
		Hinweis("Gemach, gemach – ich bin noch über meinen Büchern. Eine Frage nach der anderen.");
		return;
	end
	if ( ansicht ~= "g" ) then FC.Ansicht("g"); end
	nr = nr + 1;
	local teile = TeileUtf8(text);
	wartend[nr] = { seit = GetTime(), frage = text };
	Eintrag({ art = "frage", text = text });
	Eintrag({ art = "warten", nr = nr });
	Senden("N " .. nr .. " " .. (genau and "g" or "h") .. " " .. #teile);
	for i, s in ipairs(teile) do Senden("K " .. nr .. " " .. i .. " " .. s); end
end

local function Abschicken()
	local text = eingabe:GetText();
	eingabe:SetText("");
	eingabe:ClearFocus();
	Platzhalter();
	FC.Fragen(text);
end
eingabe:SetScript("OnEnterPressed", Abschicken);
eingabe:SetScript("OnEscapePressed", function(self) self:ClearFocus(); end);
fragenKnopf:SetScript("OnClick", Abschicken);

-- ---------------------------------------------------------------- Empfangen
local ESCAPES = { ["\\"] = "\\", n = "\n", t = "~", c = "^", p = "/" };
local function Unescape(feld) return (gsub(feld, "\\(.)", ESCAPES)); end
local function Teilen(text, trenner)
	local aus, start = {}, 1;
	while ( true ) do
		local i = strfind(text, trenner, start, true);
		if ( not i ) then tinsert(aus, strsub(text, start)); break; end
		tinsert(aus, strsub(text, start, i - 1));
		start = i + 1;
	end
	return aus;
end

local function Antwort(frageId, paket)
	local text, belege, datenblatt, genauer, fandNichts = "", {}, {}, false, false;
	for _, satz in ipairs(Teilen(paket, "^")) do
		local feld = Teilen(satz, "~");
		for i = 1, #feld do feld[i] = Unescape(feld[i]); end
		if ( feld[1] == "T" ) then text = feld[2] or "";
		elseif ( feld[1] == "B" ) then tinsert(belege, { verweis = feld[2], titel = feld[3], art = feld[4] });
		elseif ( feld[1] == "D" ) then tinsert(datenblatt, { feld[2] or "", feld[3] or "" });
		elseif ( feld[1] == "M" ) then genauer = feld[2] == "1"; fandNichts = feld[3] == "1"; end
	end
	antworten[frageId] = { datenblatt = datenblatt, genauer = genauer };
	local liste = {};
	for _, b in ipairs(belege) do
		local typ, id = strmatch(b.verweis or "", "^(%a):(.+)$");
		if ( typ == "d" ) then typ = "n"; end   -- Dienst → Seite der Person
		if ( typ and ALMANACH[typ] and tonumber(id) ) then
			tinsert(liste, { typ = typ, id = id, titel = b.titel or "?" });
		else
			tinsert(liste, { titel = b.titel });
		end
	end
	local befehle = {};
	for b in gmatch(" " .. text, "%s(/%a[%w_]*[ ]?<?[%w_%-]*>?)") do
		b = strtrim(b);
		if ( #b > 1 and #befehle < 3 ) then tinsert(befehle, b); end
	end
	local e = { art = "antwort", id = frageId, text = gsub(text, "\n", " "), quellen = liste, befehle = befehle, bewertbar = not fandNichts or #liste > 0 };
	local n = zuNr[frageId];
	if ( n ) then wartend[n] = nil; end
	WartenErsetzen(n, e);
end

function FC.Ansicht(a)
	ansicht = a;
	if ( a == "g" ) then reiter[1].unter:Show(); else reiter[1].unter:Hide(); end
	if ( a == "m" ) then reiter[3].unter:Show(); else reiter[3].unter:Hide(); end
	Zeichnen();
end

-- Antwort merken oder wieder aus der Merkliste nehmen
function FC.Merken(id)
	if ( not id or not WDBFragtCainDB ) then return; end
	WDBFragtCainDB.m = WDBFragtCainDB.m or {};
	local m = WDBFragtCainDB.m;
	for i, x in ipairs(m) do
		if ( x.id == id ) then
			tremove(m, i);
			for _, e in ipairs(eintraege) do if ( e.id == id ) then e.gemerkt = nil; end end
			Zeichnen(true);
			return;
		end
	end
	local frage;
	for i, e in ipairs(eintraege) do
		if ( e.art == "frage" ) then frage = e.text; end
		if ( e.art == "antwort" and e.id == id ) then
			tinsert(m, 1, { id = id, frage = frage, text = e.text, quellen = e.quellen, befehle = e.befehle, zeit = e.zeit, tag = e.tag });
			while ( #m > MAX_MERKLISTE ) do tremove(m); end
			e.gemerkt = true;
			break;
		end
	end
	Zeichnen(true);
end

Klick = function(art, daten)
	if ( art == "s" ) then
		local typ, id = strmatch(daten, "^(%a):(%d+)$");
		if ( typ and WDB_QuestHilfe and WDB_QuestHilfe.Seite ) then WDB_QuestHilfe.Seite(typ, id); end
	elseif ( art == "m" ) then
		FC.Merken(tonumber(daten));
	elseif ( art == "c" ) then
		if ( ChatFrame_OpenChat ) then ChatFrame_OpenChat(daten .. " "); end
	elseif ( art == "g" ) then
		local a = antworten[tonumber(daten)];
		if ( a ) then a.gezeigt = true; Zeichnen(true); end
	elseif ( art == "b" ) then
		local id, wert = strmatch(daten, "^(%d+):(%-?1)$");
		local a = id and antworten[tonumber(id)];
		if ( a and not a.bewertet ) then
			a.bewertet = (wert == "1") and "Es freut mich, wenn meine Bücher Euch dienen." or "Ich werde die Stelle noch einmal prüfen.";
			Senden("B " .. id .. " " .. wert);
			Zeichnen(true);
		end
	end
end

-- Wartende Punkte wandern lassen; Zeitüberschreitung
f:SetScript("OnUpdate", function(self, el)
	self.t = (self.t or 0) + el;
	if ( self.t < 0.5 ) then return; end
	self.t = 0;
	local jetzt, warten = GetTime(), false;
	for n, w in pairs(wartend) do
		if ( jetzt - w.seit > WARTEN ) then
			wartend[n] = nil;
			WartenErsetzen(n, { art = "hinweis", text = "Verzeiht, ich finde die rechte Seite nicht. Fragt mich gleich noch einmal, mein Freund." });
		else
			warten = true;
		end
	end
	if ( warten ) then punkte = punkte + 1; Zeichnen(true); end
end);

local empfaenger = CreateFrame("Frame");
empfaenger:RegisterEvent("CHAT_MSG_ADDON");
empfaenger:SetScript("OnEvent", function(self, event, prefix, nachricht)
	if ( prefix ~= PREFIX ) then return; end
	local befehl, rest = strmatch(nachricht, "^(%a) (.*)$");
	if ( befehl == "H" ) then
		local stand = strmatch(rest, "^%d+ (%a+)");
		aktiv = stand == "an";
		FC.Knoepfe();
	elseif ( befehl == "W" ) then
		local n, id = strmatch(rest, "^(%d+) (%d+)$");
		if ( n and wartend[tonumber(n)] ) then zuNr[tonumber(id)] = tonumber(n); end
	elseif ( befehl == "F" ) then
		local n, grund = strmatch(rest, "^(%d+) (.*)$");
		n = tonumber(n);
		if ( n and wartend[n] ) then
			wartend[n] = nil;
			WartenErsetzen(n, { art = "hinweis", text = grund or "" });
		end
	elseif ( befehl == "X" ) then
		local id = tonumber(rest);
		local n = id and zuNr[id];
		if ( n and wartend[n] ) then
			wartend[n] = nil;
			WartenErsetzen(n, { art = "hinweis", text = "Verzeiht, meine Augen sind müde. Fragt mich ein andermal, mein Freund." });
		end
	elseif ( befehl == "A" ) then
		local id, i, anzahl, stueck = strmatch(rest, "^(%d+) (%d+) (%d+) (.*)$");
		id, i, anzahl = tonumber(id), tonumber(i), tonumber(anzahl);
		if ( not id ) then return; end
		local e = eingang[id] or { teile = {}, n = 0 };
		eingang[id] = e;
		if ( not e.teile[i] ) then e.teile[i] = stueck; e.n = e.n + 1; end
		if ( e.n < anzahl ) then return; end
		eingang[id] = nil;
		Antwort(id, table.concat(e.teile));
		if ( not f:IsShown() ) then f:Show(); end
		if ( ansicht ~= "g" ) then FC.Ansicht("g"); end
	end
end);

-- ---------------------------------------------------------------- Öffnen
function FC.Begruessung()
	if ( #eintraege == 0 ) then
		Hinweis("Bleibt eine Weile und hört zu … Was möchtet Ihr wissen? Fragt nach Orten, Gegnern, Schätzen, Aufträgen oder der Geschichte Azeroths.");
	end
end

function FC.Oeffnen(vorgabe)
	if ( not aktiv ) then
		DEFAULT_CHAT_FRAME:AddMessage("|cffe6c87aFragt Cain:|r Cain ist noch nicht in dieser Welt angekommen.");
		return;
	end
	f:Show();
	FC.Begruessung();
	if ( vorgabe and vorgabe ~= "" ) then
		eingabe:SetText(vorgabe);
		eingabe:SetFocus();
		eingabe:HighlightText();
	else
		eingabe:SetFocus();
	end
	Platzhalter();
end

-- Frage passend zur gerade gezeigten Almanach-Seite vorschlagen
local VORLAGE = { q = "Wie erledige ich die Quest „%s“?", i = "Wo bekomme ich „%s“?", n = "Wo finde ich %s?", g = "Was ist %s für ein Gebiet?",
	m = "Was erwartet mich in %s?" };
function FC.ZurSeite()
	local s = WDB_QuestHilfe and WDB_QuestHilfe.Aktuell and WDB_QuestHilfe.Aktuell();
	FC.Oeffnen(s and s.titel and format(VORLAGE[s.typ] or "%s", s.titel) or nil);
end

local hilfeKnopf, almanachKnopf;
function FC.KnopfSuchen(rahmen, texte, tiefe)
	if ( not rahmen or tiefe > 4 ) then return; end
	for _, k in ipairs({ rahmen:GetChildren() }) do
		if ( k:IsObjectType("Button") and k.GetText and texte[k:GetText() or ""] ) then return k; end
		local x = FC.KnopfSuchen(k, texte, tiefe + 1);
		if ( x ) then return x; end
	end
end
function FC.Knoepfe()
	if ( not hilfeKnopf and KnowledgeBaseFrame ) then
		hilfeKnopf = CreateFrame("Button", "WDBFragtCainHilfe", KnowledgeBaseFrame, "UIPanelButtonTemplate");
		hilfeKnopf:SetSize(150, 22);
		-- Obere Leiste: links neben „Oft gefragt“ ist Platz (SW-840); Fallback oben im Fenster
		local oft = FC.KnopfSuchen(KnowledgeBaseFrame, { ["Oft gefragt"] = true, ["Top Issues"] = true }, 0);
		if ( oft ) then
			hilfeKnopf:SetPoint("RIGHT", oft, "LEFT", -8, 0);
		else
			hilfeKnopf:SetPoint("TOP", KnowledgeBaseFrame, "TOP", 50, -38);
		end
		hilfeKnopf:SetText("Fragt Cain");
		hilfeKnopf:SetScript("OnClick", function() FC.Oeffnen(); end);
	end
	if ( not almanachKnopf and WDBQuestHilfeSuchen ) then
		almanachKnopf = CreateFrame("Button", "WDBFragtCainAlmanach", WDBQuestHilfeSuchen:GetParent(), "UIPanelButtonTemplate");
		almanachKnopf:SetSize(100, 22);
		almanachKnopf:SetPoint("LEFT", WDBQuestHilfeSuchen, "RIGHT", 6, 0);
		almanachKnopf:SetText("Cain fragen");
		almanachKnopf:SetScript("OnClick", FC.ZurSeite);
	end
	for _, k in ipairs({ hilfeKnopf, almanachKnopf }) do
		if ( k ) then if ( aktiv ) then k:Show(); else k:Hide(); end end
	end
end

SLASH_WDBFRAGTCAIN1 = "/cain";
SLASH_WDBFRAGTCAIN2 = "/frag";
SlashCmdList["WDBFRAGTCAIN"] = function(text)
	text = strtrim(text or "");
	if ( text ~= "" and aktiv ) then
		f:Show();
		FC.Fragen(text);
	else
		FC.Oeffnen();
	end
end;

-- Beim Einloggen fragen, ob Cain für dieses Konto da ist (kurz warten: Addon-Nachrichten direkt nach dem Login gehen gern verloren)
local lader = CreateFrame("Frame");
lader:RegisterEvent("ADDON_LOADED");
lader:SetScript("OnEvent", function(self, event, name)
	if ( name ~= "Wissensdatenbank" ) then return; end
	WDBFragtCainDB = WDBFragtCainDB or {};
	WDBFragtCainDB.g = WDBFragtCainDB.g or {};
	WDBFragtCainDB.m = WDBFragtCainDB.m or {};
	Liste();
end);

local start = CreateFrame("Frame");
start:RegisterEvent("PLAYER_ENTERING_WORLD");
start:SetScript("OnEvent", function(self)
	self:UnregisterEvent("PLAYER_ENTERING_WORLD");
	local warte, versuche = 5, 0;
	self:SetScript("OnUpdate", function(s, el)
		warte = warte - el;
		if ( warte > 0 ) then return; end
		if ( aktiv ~= nil or versuche >= 3 ) then
			s:SetScript("OnUpdate", nil);
			FC.Knoepfe();
			return;
		end
		versuche = versuche + 1;
		warte = 10;
		nr = nr + 1;
		Senden("H " .. nr);
	end);
end);
