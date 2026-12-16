-- Almanach (früher Quest- und Item-Hilfe): eigenes Fenster mit Seiten vom Server (lua_scripts/Wissensdatenbank/QuestHilfe.lua),
-- KI-Tipps und Tipps von Spielern. Dieselben Seiten wie auf der Website (/wissen/): Quests, Gegenstände, Gegner/NPCs,
-- Gebiete und Instanzen; Gegner, Gebiete und Koordinaten im Text sind anklickbar, „Karte“ zeigt die Punkte im Atlas
-- (Weltkarte, Atlas.lua). Aufruf:
--   Questlog → Knopf "Almanach"             /almanach, /alm, /qh [Name | ID | Quest-Link]   (ohne Angabe: ausgewählte Quest)
--   Alt-Klick auf ein Item (Taschen, Chat …) /ih [Name | ID | Item-Link]
--   /wdb <Suchbegriff>                       Suche über den ganzen Almanach
--   /atlas [Gebiet]                          Gebiete und Instanzen suchen (ohne Angabe: Weltkarte)
--   Hilfe-Fenster: Suche zeigt Almanach-Treffer mit an (Wissensdatenbank.lua)

local PREFIX = "WDBQ";
local ZEITLIMIT = 6;
local BREITE, HOEHE = 640, 540;   -- seit SW-377 größer: Annahme und Abgabe stehen nebeneinander
local INHALT_BREITE = BREITE - 76;
local TIPP_MAX = 300;

local GOLD, GRAU, NPC, OBJEKT, KOORD, BEFEHL, GEBIET = "|cffffd100", "|cff9d9d9d", "|cff66ff66", "|cffe6c87a",
	"|cff66ccff", "|cff66ccff", "|cffffb84d";
-- Website-Adresse = Realmlist des Clients (Domain: https, IP/localhost: http)
local function WebBasis()
	local host = tostring(GetCVar("realmList") or ""):match("^%s*([^%s:,]+)") or "127.0.0.1";
	local lokal = host:match("^%d+%.%d+%.%d+%.%d+$") or host == "localhost";
	return (lokal and "http://" or "https://") .. host .. "/wissen/?";
end
local WEB = WebBasis();
local WEB_PARAM = { q = "quest", i = "item", n = "npc", g = "gebiet", m = "instanz" };
local ART = { q = "Quest", i = "Gegenstand", n = "Gegner", g = "Gebiet", m = "Instanz" };
local BEFEHL_TYP = { q = "Q", i = "I", n = "N", g = "G", m = "M" };
local QUALI_FARBE = { [0] = "|cff9d9d9d", "|cffffffff", "|cff1eff00", "|cff0070dd", "|cffa335ee", "|cffff8000",
	"|cffe6cc80", "|cffe6cc80" };

WDB_QuestHilfe = WDB_QuestHilfe or {};
local QH = WDB_QuestHilfe;

local nr, offen, fensterNr, nachLaden = 0, {}, nil, nil;   -- offen[nr] = { zeit, stuecke, art, cb }
local verlauf, aktuell = {}, nil;   -- aktuell = { art = "q"|"i"|"n"|"g"|"m"|"s", id = …, text = … }
local seiteDaten;                   -- zuletzt im Fenster gezeigte Seite (für Karte/Link)

QH.ART, QH.WEB_PARAM = ART, WEB_PARAM;
function QH.WebLink(typ, id)
	return WEB .. (WEB_PARAM[typ] or "item") .. "=" .. id;
end

-- ---------------------------------------------------------------- Text → HTML
local function Html(text)
	return (gsub(gsub(gsub(text or "", "&", "&amp;"), "<", "&lt;"), ">", "&gt;"));
end

local function Ersetzen(text)
	local name = UnitName("player") or "Abenteurer";
	local klasse = UnitClass("player") or "";
	local volk = UnitRace("player") or "";
	local weiblich = UnitSex("player") == 3;
	text = gsub(text, "%$[Nn]", name);
	text = gsub(text, "%$[Cc]", klasse);
	text = gsub(text, "%$[Rr]", volk);
	text = gsub(text, "%$[Gg]%s*([^:;]*):([^;]*);", function(m, w) return weiblich and w or m; end);
	return text;
end

-- Gebietsnamen im Text (ganze Wörter, außerhalb von {…}) → Marke {g:id:Name} bzw. {m:id:Name}, lange Namen zuerst
local function Wortgrenze(z)
	return z == "" or not strfind(z, "[%w\128-\255]");
end

local function WortErsetzen(text, z)
	local teile, i = {}, 1;
	while true do
		local a, b = strfind(text, z.name, i, true);
		if ( not a ) then
			tinsert(teile, strsub(text, i));
			break;
		end
		if ( Wortgrenze(strsub(text, a - 1, a - 1)) and Wortgrenze(strsub(text, b + 1, b + 1)) ) then
			tinsert(teile, strsub(text, i, a - 1));
			tinsert(teile, "{" .. z.typ .. ":" .. z.id .. ":" .. z.name .. "}");
		else
			tinsert(teile, strsub(text, i, b));
		end
		i = b + 1;
	end
	return table.concat(teile);
end

local function GebieteVerlinken(zeile, zonen)
	for _, z in ipairs(zonen or {}) do
		if ( strfind(zeile, z.name, 1, true) ) then
			local teile, i = {}, 1;
			while i <= #zeile do
				local a = strfind(zeile, "{", i, true);
				tinsert(teile, WortErsetzen(strsub(zeile, i, (a or #zeile + 1) - 1), z));
				if ( not a ) then break; end
				local b = strfind(zeile, "}", a, true) or #zeile;
				tinsert(teile, strsub(zeile, a, b));
				i = b + 1;
			end
			zeile = table.concat(teile);
		end
	end
	return zeile;
end

local function Marken(zeile, v)
	zeile = GebieteVerlinken(zeile, v and v.zonen);
	zeile = gsub(zeile, "{i:(%d+):(%d+):([^}]*)}", function(id, q, name)
		return (QUALI_FARBE[tonumber(q)] or QUALI_FARBE[1]) .. "|Hitem:" .. id .. ":0:0:0:0:0:0:0:0|h[" .. name .. "]|h|r";
	end);
	zeile = gsub(zeile, "{q:(%d+):(%-?%d+):([^}]*)}", function(id, lvl, name)
		return "|cffffff00|Hquest:" .. id .. ":" .. lvl .. "|h[" .. name .. "]|h|r";
	end);
	zeile = gsub(zeile, "{n:([^}]*)}", function(name)
		local id = v and v.n[name];
		if ( id ) then return NPC .. "|Hwdbn:" .. id .. "|h" .. name .. "|h|r"; end
		return NPC .. name .. "|r";
	end);
	zeile = gsub(zeile, "{([gm]):(%d+):([^}]*)}", function(typ, id, name)
		return GEBIET .. "|Hwdb" .. typ .. ":" .. id .. "|h" .. name .. "|h|r";
	end);
	zeile = gsub(zeile, "{o:([^}]*)}", OBJEKT .. "%1|r");
	zeile = gsub(zeile, "{c:([^}]*)}", function(text)
		local c = v and v.c[text];
		if ( c ) then return KOORD .. "|Hwdbc:" .. c[1] .. ":" .. c[2] .. ":" .. c[3] .. "|h" .. text .. "|h|r"; end
		return KOORD .. text .. "|r";
	end);
	zeile = gsub(zeile, "`([^`]+)`", BEFEHL .. "%1|r");
	return zeile;
end

-- Seitentext (Zeilen mit "# Überschrift", "- Punkt", "   - Unterpunkt") → Blöcke {art, text}
local function Bloecke(text, v)
	local liste = {};
	for roh in gmatch((text or "") .. "\n", "(.-)\n") do
		local einzug, rest = strmatch(roh, "^(%s*)(.*)$");
		if ( strsub(rest, 1, 2) == "# " ) then
			tinsert(liste, { "h2", Marken(Html(strsub(rest, 3)), v) });
		elseif ( rest == "" ) then
			tinsert(liste, { "br" });
		elseif ( strsub(rest, 1, 2) == "- " ) then
			local zeichen = (#einzug > 0) and "        – " or "  • ";
			tinsert(liste, { "p", zeichen .. Marken(Html(strsub(rest, 3)), v) });
		else
			tinsert(liste, { "p", Marken(Html(rest), v) });
		end
	end
	return liste;
end

QH.Bloecke, QH.Ersetzen, QH.Html = Bloecke, Ersetzen, Html;

-- ---------------------------------------------------------------- Fenster
local f = CreateFrame("Frame", "WDBQuestHilfeFrame", UIParent);
f:SetSize(BREITE, HOEHE);
f:SetPoint("CENTER", 120, 40);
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
-- Der Dialoghintergrund ist halbdurchsichtig: vor Schnee oder Himmel verschwimmt die Schrift.
-- Darum innerhalb des Rahmens eine fast deckende dunkle Fläche unter den Inhalt legen (SW-365).
local grund = f:CreateTexture(nil, "BACKGROUND");
grund:SetTexture(0.05, 0.05, 0.07, 0.94);
grund:SetPoint("TOPLEFT", 11, -12);
grund:SetPoint("BOTTOMRIGHT", -12, 11);

-- Pergament wie im Questlog (SW-374): helle, ruhige Fläche hinter dem Inhalt, aus Farbe statt Textur.
-- Die Questlog-Texturen taugen nicht: UI-QuestLog-Empty-* ist das Bild „leeres Questlog“ (Spinnweben,
-- Ornament) und im HD-Paket dunkel – dunkle Schrift verschwand darauf.
-- Seit SW-376 ein gemaltes Blatt (Bilder\pergament.tga, freigestellt, gerissene Kanten); fehlt die Datei
-- (neue Dateien sieht der Client erst nach einem Neustart), bleibt die Farbfläche.
local PERGAMENT = true;
do
	local p = f:CreateTexture(nil, "BORDER");
	if ( p:SetTexture("Interface\\AddOns\\Wissensdatenbank\\Bilder\\pergament") ) then
		p:SetPoint("TOPLEFT", 12, -94);
		p:SetPoint("BOTTOMRIGHT", -36, 40);
	else
		p:SetTexture(1, 1, 1, 1);
		p:SetGradient("VERTICAL", 0.82, 0.71, 0.52, 0.94, 0.87, 0.71);   -- unten etwas dunkler als oben
		p:SetPoint("TOPLEFT", 18, -98);
		p:SetPoint("BOTTOMRIGHT", -42, 44);
	end
end

-- Rundbild oben links wie das Buch-Symbol im Questlog: der Wanderer und Deckard Cain über dem Almanach (SW-376).
local portraet = f:CreateTexture(nil, "OVERLAY");
local mitPortraet = portraet:SetTexture("Interface\\AddOns\\Wissensdatenbank\\Bilder\\portraet") and true or false;
portraet:SetWidth(84);
portraet:SetHeight(84);
portraet:SetPoint("TOPLEFT", 8, -6);
if ( not mitPortraet ) then portraet:Hide(); end

-- Auf Pergament braucht es dunkle Farben statt der hellen fürs dunkle Fenster (Tooltips und Chat behalten ihre).
local PERGAMENT_FARBE = {
	["ffd100"] = "6b3d00", ["9d9d9d"] = "5e5244", ["66ff66"] = "0d5c0d", ["e6c87a"] = "7a4a12",
	["66ccff"] = "1f3f8f", ["ffb84d"] = "8f3000", ["ffff00"] = "704b00", ["ffffff"] = "2e1f0f",
	["1eff00"] = "0a6b00", ["0070dd"] = "0050a8", ["a335ee"] = "6a1fa8", ["ff8000"] = "a84e00",
	["e6cc80"] = "806020",
};
local function Farben(text)
	if ( not PERGAMENT ) then return text; end
	return (gsub(text, "|c(%x%x)(%x%x%x%x%x%x)", function(a, rgb)
		return "|c" .. a .. (PERGAMENT_FARBE[strlower(rgb)] or rgb);
	end));
end
f:Hide();
tinsert(UISpecialFrames, "WDBQuestHilfeFrame");

-- Kopf (SW-377): kleine Zeile „ALMANACH · QUEST“, darunter groß der Name der Seite, rechts neben dem Rundbild
local LINKS = mitPortraet and 102 or 22;
local oben = f:CreateFontString(nil, "ARTWORK", "GameFontNormalSmall");
oben:SetPoint("TOPLEFT", LINKS, -18);
oben:SetTextColor(0.80, 0.72, 0.56);
oben:SetText("ALMANACH");
local titel = f:CreateFontString(nil, "ARTWORK", "GameFontNormalHuge");
titel:SetPoint("TOPLEFT", LINKS, -32);
titel:SetPoint("TOPRIGHT", -44, -32);
titel:SetHeight(26);
titel:SetJustifyH("LEFT");
titel:SetText("Almanach");

local function Kopf(text, art)
	oben:SetText(art and ("ALMANACH  ·  " .. string.upper(art)) or "ALMANACH");
	titel:SetText(text or "Almanach");
end

local schliessen = CreateFrame("Button", nil, f, "UIPanelCloseButton");
schliessen:SetPoint("TOPRIGHT", -6, -6);

local zurueck = CreateFrame("Button", "WDBQuestHilfeZurueck", f, "UIPanelButtonTemplate");
zurueck:SetSize(70, 22);
zurueck:SetPoint("TOPLEFT", LINKS, -64);
zurueck:SetText("Zurück");

local suchfeld = CreateFrame("EditBox", "WDBQuestHilfeSuche", f, "InputBoxTemplate");
suchfeld:SetHeight(20);
suchfeld:SetPoint("LEFT", zurueck, "RIGHT", 14, 0);
suchfeld:SetAutoFocus(false);
suchfeld:SetMaxLetters(60);

local suchen = CreateFrame("Button", "WDBQuestHilfeSuchen", f, "UIPanelButtonTemplate");
suchen:SetSize(80, 22);
suchen:SetPoint("TOPRIGHT", -22, -64);
suchen:SetText("Suchen");
suchfeld:SetPoint("RIGHT", suchen, "LEFT", -10, 0);

-- Hinweistext im leeren Suchfeld
local suchHinweis = suchfeld:CreateFontString(nil, "ARTWORK", "GameFontDisable");
suchHinweis:SetPoint("LEFT", 2, 0);
suchHinweis:SetText("Almanach durchsuchen …");
local suchFokus = false;
local function SuchHinweis()
	if ( suchFokus or suchfeld:GetText() ~= "" ) then suchHinweis:Hide(); else suchHinweis:Show(); end
end
suchfeld:HookScript("OnEditFocusGained", function() suchFokus = true; SuchHinweis(); end);
suchfeld:HookScript("OnEditFocusLost", function() suchFokus = false; SuchHinweis(); end);
suchfeld:HookScript("OnTextChanged", SuchHinweis);

local scroll = CreateFrame("ScrollFrame", "WDBQuestHilfeScroll", f, "UIPanelScrollFrameTemplate");
if ( PERGAMENT ) then
	scroll:SetPoint("TOPLEFT", 28, -108);
	scroll:SetPoint("BOTTOMRIGHT", -48, 52);
else
	scroll:SetPoint("TOPLEFT", 22, -104);
	scroll:SetPoint("BOTTOMRIGHT", -40, 48);
end

local html = CreateFrame("SimpleHTML", "WDBQuestHilfeHTML", scroll);
html:SetWidth(INHALT_BREITE);
html:SetHeight(10);
-- Auf Pergament: dieselben gut lesbaren Spielschriften wie im dunklen Fenster, nur dunkel und ohne Schatten
-- (Questtitel-Schrift Morpheus war schlecht lesbar, vgl. SW-336).
local SCHRIFT;
if ( PERGAMENT ) then
	local text = CreateFont("WDBQuestHilfeText");
	text:SetFont(GameFontHighlight:GetFont());
	text:SetTextColor(0.18, 0.12, 0.06);
	text:SetShadowOffset(0, 0);
	local kopf = CreateFont("WDBQuestHilfeKopf");
	kopf:SetFont(GameFontNormalLarge:GetFont());
	kopf:SetTextColor(0.36, 0.15, 0.02);
	kopf:SetShadowOffset(0, 0);
	SCHRIFT = { p = text, h2 = kopf, h1 = kopf };
else
	SCHRIFT = { p = GameFontHighlight, h2 = GameFontNormalLarge, h1 = GameFontNormalHuge };
end
for art, schrift in pairs(SCHRIFT) do html:SetFontObject(art, schrift); end
scroll:SetScrollChild(html);

local tippKnopf = CreateFrame("Button", "WDBQuestHilfeTipp", f, "UIPanelButtonTemplate");
tippKnopf:SetSize(130, 22);
tippKnopf:SetPoint("BOTTOMLEFT", 20, 18);
tippKnopf:SetText("Tipp ergänzen");

local linkKnopf = CreateFrame("Button", "WDBQuestHilfeLink", f, "UIPanelButtonTemplate");
linkKnopf:SetSize(60, 22);
linkKnopf:SetPoint("BOTTOMRIGHT", -20, 18);
linkKnopf:SetText("Link");

local kartenKnopf = CreateFrame("Button", "WDBQuestHilfeKarte", f, "UIPanelButtonTemplate");
kartenKnopf:SetSize(70, 22);
kartenKnopf:SetPoint("RIGHT", linkKnopf, "LEFT", -4, 0);
kartenKnopf:SetText("Karte");

local status = f:CreateFontString(nil, "ARTWORK", "GameFontHighlightSmall");
status:SetPoint("LEFT", tippKnopf, "RIGHT", 12, 0);
status:SetPoint("RIGHT", kartenKnopf, "LEFT", -8, 0);
status:SetJustifyH("LEFT");

-- Höhe der Seite schätzen (SimpleHTML kennt in 3.3.5 keine Inhaltshöhe): jede Zeile mit gleicher
-- Schrift und Breite in einem unsichtbaren FontString messen.
local mess = {};
for _, art in ipairs({ "p", "h2" }) do
	local fs = f:CreateFontString(nil, "ARTWORK");
	fs:SetFontObject(SCHRIFT[art]);
	fs:SetWidth(INHALT_BREITE);
	fs:SetJustifyH("LEFT");
	fs:SetNonSpaceWrap(true);
	fs:Hide();
	mess[art] = fs;
end

local questSeite;   -- eigener Aufbau der Questseite (SW-377), wird weiter unten angelegt

local function Zeigen(bloecke, kopf, art)
	if ( questSeite ) then questSeite:Hide(); end
	html:Show();
	scroll:SetScrollChild(html);
	local teile, hoehe = { "<html><body>" }, 0;
	for _, b in ipairs(bloecke) do
		if ( b[1] == "br" ) then
			tinsert(teile, "<br/>");
			hoehe = hoehe + 8;
		else
			b[2] = Farben(b[2]);
			tinsert(teile, "<" .. b[1] .. ">" .. b[2] .. "</" .. b[1] .. ">");
			local fs = mess[b[1]];
			fs:SetText(b[2]);
			hoehe = hoehe + (fs.GetStringHeight and fs:GetStringHeight() or fs:GetHeight()) + (b[1] == "h2" and 10 or 2);
		end
	end
	tinsert(teile, "</body></html>");
	Kopf(kopf, art);
	html:SetHeight(max(10, ceil(hoehe * 1.05) + 30));
	html:SetText(table.concat(teile, ""));
	scroll:UpdateScrollChildRect();
	scroll:SetVerticalScroll(0);
	f:Show();
end

local function Status(text)
	status:SetText(text or "");
end

-- ---------------------------------------------------------------- Netz
local function TeileUtf8(text, bytes)
	local liste, pos = {}, 1;
	while pos <= #text do
		local ende = min(pos + bytes - 1, #text);
		while ende < #text and ende > pos do
			local b = strbyte(text, ende + 1);
			if ( b < 128 or b >= 192 ) then break; end
			ende = ende - 1;
		end
		tinsert(liste, strsub(text, pos, ende));
		pos = ende + 1;
	end
	return liste;
end

local function Senden(befehl, rest, eintrag)
	nr = nr + 1;
	eintrag.zeit, eintrag.stuecke = 0, {};
	offen[nr] = eintrag;
	SendAddonMessage(PREFIX, befehl .. " " .. nr .. (rest and (" " .. rest) or ""), "WHISPER", UnitName("player"));
	return nr;
end

-- Anfrage für das Fenster: nur die jeweils letzte zählt
local function Anfrage(befehl, rest, art)
	if ( fensterNr ) then offen[fensterNr] = nil; end
	Status("Lade …");
	fensterNr = Senden(befehl, rest, { art = art });
end

-- Anfrage für andere Teile (Hilfe-Fenster): cb(daten) bzw. cb(nil) bei Zeitüberschreitung
function QH.Abfrage(befehl, rest, cb)
	return Senden(befehl, rest, { cb = cb });
end

function QH.Seite(typ, id, ohneVerlauf)
	id = tonumber(id);
	if ( not id or not BEFEHL_TYP[typ] ) then return; end
	if ( aktuell and not ohneVerlauf ) then tinsert(verlauf, aktuell); end
	aktuell = { art = typ, id = id };
	Anfrage(BEFEHL_TYP[typ], id, "seite");
end

-- Die gerade gezeigte Seite (für „Cain fragen“, FragtCain.lua): { typ, id, titel } oder nil
function QH.Aktuell()
	if ( not aktuell or aktuell.art == "s" or not seiteDaten or not seiteDaten.seite ) then return nil; end
	return { typ = aktuell.art, id = aktuell.id, titel = seiteDaten.seite.titel };
end

function QH.Quest(id, ohneVerlauf) QH.Seite("q", id, ohneVerlauf); end
function QH.Item(id, ohneVerlauf) QH.Seite("i", id, ohneVerlauf); end

function QH.Suche(text, ohneVerlauf, typen)
	text = strtrim(text or "");
	if ( text == "" ) then
		f:Show();
		return;
	end
	if ( aktuell and not ohneVerlauf ) then tinsert(verlauf, aktuell); end
	aktuell = { art = "s", text = text, typen = typen };
	suchfeld:SetText(text);
	Anfrage("S", (typen and ("@" .. typen .. " ") or "") .. text, "suche");
end

local function Neu()
	if ( not aktuell ) then return; end
	if ( aktuell.art == "s" ) then QH.Suche(aktuell.text, true, aktuell.typen);
	else QH.Seite(aktuell.art, aktuell.id, true); end
end

local function TippSenden(text)
	if ( not aktuell or (aktuell.art ~= "q" and aktuell.art ~= "i") ) then return; end
	text = strtrim(gsub(text or "", "[|{}]", ""));
	if ( text == "" ) then return; end
	if ( fensterNr ) then offen[fensterNr] = nil; end
	nr = nr + 1;
	fensterNr = nr;
	offen[nr] = { art = "tipp", zeit = 0, stuecke = {} };
	Status("Tipp wird gespeichert …");
	local teile = TeileUtf8(text, 190);
	for i, teil in ipairs(teile) do
		SendAddonMessage(PREFIX, "T " .. nr .. " " .. aktuell.art .. " " .. aktuell.id .. " " .. i .. " " .. #teile .. " " .. teil,
			"WHISPER", UnitName("player"));
	end
end

local function TippLoeschen(id)
	Anfrage("X", id, "tipp");
end

-- ---------------------------------------------------------------- Antworten
local ESCAPES = { ["\\"] = "\\", n = "\n", t = "~", c = "^", p = "|" };
local function Unescape(feld) return (gsub(feld, "\\(.)", ESCAPES)); end

local function Teilen(text, trenner)
	local liste = {};
	for teil in gmatch(text .. trenner, "(.-)%" .. trenner) do tinsert(liste, teil); end
	return liste;
end

local function Auswerten(daten)
	local d = { tipps = {}, treffer = {}, hinweise = {}, punkte = {}, wiki = nil,
		v = { n = {}, c = {}, zonen = {} } };
	for _, satz in ipairs(Teilen(daten, "^")) do
		local feld = Teilen(satz, "~");
		for i = 1, #feld do feld[i] = Unescape(feld[i]); end
		local a = feld[1];
		if ( a == "S" ) then
			d.seite = { typ = feld[2], id = tonumber(feld[3]), titel = feld[4], text = feld[5], icon = feld[7] };
		elseif ( a == "P" ) then
			tinsert(d.tipps, { id = feld[2], quelle = feld[3], autor = feld[4], zeit = tonumber(feld[5]) or 0,
				text = feld[6], loeschbar = feld[7] == "1" });
		elseif ( a == "R" ) then
			tinsert(d.treffer, { typ = feld[2], id = feld[3], stufe = feld[4], qual = feld[5], titel = feld[6], icon = feld[7] });
		elseif ( a == "V" ) then
			if ( feld[2] == "n" ) then
				d.v.n[Html(feld[3])] = feld[4];
			elseif ( feld[3] ~= "" ) then
				tinsert(d.v.zonen, { typ = feld[2], name = Html(feld[3]), id = feld[4] });
			end
		elseif ( a == "C" ) then
			d.v.c[Html(feld[2])] = { feld[3], feld[4], feld[5] };
		elseif ( a == "E" ) then
			tinsert(d.punkte, { tonumber(feld[2]), feld[3], tonumber(feld[4]) or 0, tonumber(feld[5]) or 0, feld[6],
				tonumber(feld[7]) or 0 });
		elseif ( a == "X" ) then
			d.wiki = feld[2];
		elseif ( a == "N" ) then
			tinsert(d.hinweise, feld[2]);
		end
	end
	sort(d.v.zonen, function(x, y) return #x.name > #y.name; end);
	return d;
end
QH.Auswerten = Auswerten;

-- Kartenpunkte einer Seite für den Atlas (Gebietsseiten: das Gebiet selbst, auch ohne Punkte)
function QH.KarteFuer(d)
	if ( not d or not d.seite or not WDB_Atlas ) then return nil; end
	local s = d.seite;
	local area = s.typ == "g" and s.id or nil;
	local punkte = d.punkte;
	if ( #punkte == 0 and not (area and WDB_Atlas.HatKarte(area)) ) then
		punkte = {};   -- keine Atlas-Punkte: wenigstens die Koordinaten aus dem Text
		for text, c in pairs(d.v.c) do
			tinsert(punkte, { tonumber(c[1]), "markierung", tonumber(c[2]), tonumber(c[3]), s.titel .. " (" .. text .. ")", 0 });
		end
	end
	local hat = area and WDB_Atlas.HatKarte(area);
	for _, p in ipairs(punkte) do
		if ( WDB_Atlas.HatKarte(p[1]) ) then hat = true; break; end
	end
	if ( not hat ) then return nil; end
	return { titel = (ART[s.typ] or "") .. ": " .. s.titel, area = area, punkte = punkte };
end

StaticPopupDialogs["WDB_ALMANACH_LINK"] = {
	text = "%s\n\nLink markiert – mit Strg+C kopieren und im Browser einfügen.",
	button1 = OKAY or "OK",
	hasEditBox = 1,
	hasWideEditBox = 1,
	maxLetters = 200,
	OnShow = function(self, data)
		local eb = self.wideEditBox or self.editBox;
		eb:SetText(data or "");
		eb:HighlightText();
		eb:SetFocus();
	end,
	EditBoxOnEnterPressed = function(self) self:GetParent():Hide(); end,
	EditBoxOnEscapePressed = function(self) self:GetParent():Hide(); end,
	timeout = 0,
	whileDead = 1,
	hideOnEscape = 1,
};

-- Link zur Seite auf der Website (und, falls vorhanden, zum Warcraft Wiki) zum Kopieren anzeigen
function QH.LinkZeigen(typ, id, titel, wiki)
	local dlg = StaticPopup_Show("WDB_ALMANACH_LINK", (titel or "") .. " auf der Website", nil, QH.WebLink(typ, id));
	if ( dlg ) then
		dlg.data = QH.WebLink(typ, id);
		local eb = dlg.wideEditBox or dlg.editBox;
		eb:SetText(dlg.data);
		eb:HighlightText();
	end
	if ( wiki ) then
		DEFAULT_CHAT_FRAME:AddMessage(GOLD .. "Almanach:|r Mehr zur Geschichte im Warcraft Wiki: " .. wiki);
	end
end

local QuestAufbau;      -- function(d, tippZeilen, webZeile) → true, wird weiter unten festgelegt
local questFehler;      -- erster Fehler im Questaufbau, einmal im Chat gemeldet

local function SeiteZeigen(d)
	local seite, tipps = d.seite, d.tipps;
	local bloecke = Bloecke(Ersetzen(seite.text), d.v);
	local mitTipps = seite.typ == "q" or seite.typ == "i";
	local tippZeilen = {};
	if ( mitTipps and #tipps == 0 ) then
		tinsert(tippZeilen, GRAU .. "Noch keine Tipps – schreib den ersten über \"Tipp ergänzen\".|r");
	end
	for _, t in ipairs(tipps) do
		local text = Html(gsub(t.text, "[{}]", ""));
		local kopf;
		if ( t.quelle == "ki" ) then
			kopf = GRAU .. "KI-Tipp:|r ";
		else
			kopf = GOLD .. Html(t.autor) .. "|r " .. GRAU .. "(" .. date("%d.%m.%Y", t.zeit) .. "):|r ";
		end
		local loeschen = t.loeschbar and (" " .. GRAU .. "|Hwdbx:" .. t.id .. "|h[löschen]|h|r") or "";
		tinsert(tippZeilen, kopf .. text .. loeschen);
	end
	local webZeile = GRAU .. "Auch auf der Website: " .. Html(QH.WebLink(seite.typ, seite.id)) .. "|r";
	seiteDaten = d;
	local fertig = false;
	if ( seite.typ == "q" and PERGAMENT and QuestAufbau ) then
		local ok, fehler = pcall(QuestAufbau, d, tippZeilen, webZeile);
		fertig = ok;
		if ( not ok and not questFehler ) then
			questFehler = fehler;
			DEFAULT_CHAT_FRAME:AddMessage(GOLD .. "Almanach:|r Questseite im einfachen Aufbau (" .. tostring(fehler) .. ")");
		end
	end
	if ( not fertig ) then
		if ( mitTipps ) then tinsert(bloecke, { "h2", "Tipps" }); end
		for _, z in ipairs(tippZeilen) do tinsert(bloecke, { "p", "  • " .. z }); end
		tinsert(bloecke, { "br" });
		tinsert(bloecke, { "p", webZeile });
		Zeigen(bloecke, Html(seite.titel), ART[seite.typ]);
	end
	if ( mitTipps ) then tippKnopf:Enable(); else tippKnopf:Disable(); end
	if ( QH.KarteFuer(d) ) then kartenKnopf:Enable(); else kartenKnopf:Disable(); end
	linkKnopf:Enable();
end

-- Ein Suchtreffer als Zeile mit Marke (für das Fenster) bzw. als Klartext (für das Hilfe-Fenster)
local function Symbol(icon)
	return (icon and icon ~= "") and ("|TInterface\\Icons\\" .. icon .. ":16|t ") or "";
end
QH.Symbol = Symbol;

function QH.TrefferZusatz(t)
	local stufe = tonumber(t.stufe) or 0;
	if ( t.typ == "q" ) then return stufe > 0 and ("Stufe " .. stufe) or "";
	elseif ( t.typ == "i" ) then return stufe > 0 and ("ab Stufe " .. stufe) or "";
	elseif ( t.typ == "n" ) then return stufe > 0 and ("Stufe " .. stufe) or "";
	end
	return "";
end

local GRUPPEN = { { "g", "Gebiete" }, { "m", "Instanzen" }, { "q", "Quests" }, { "n", "Gegner und NPCs" }, { "i", "Gegenstände" } };

local function TrefferZeigen(treffer, suchtext)
	local nachTyp = {};
	for _, t in ipairs(treffer) do
		local titel = gsub(t.titel, "[{}]", "");
		local zeile;
		if ( t.typ == "q" ) then
			zeile = "{q:" .. t.id .. ":" .. t.stufe .. ":" .. titel .. "}";
		elseif ( t.typ == "i" ) then
			zeile = Symbol(t.icon) .. "{i:" .. t.id .. ":" .. t.qual .. ":" .. titel .. "}";
		elseif ( t.typ == "n" ) then
			zeile = Symbol(t.icon) .. "{n:" .. titel .. "}";
		else
			zeile = Symbol(t.icon) .. "{" .. t.typ .. ":" .. t.id .. ":" .. titel .. "}";
		end
		local zusatz = QH.TrefferZusatz(t);
		if ( zusatz ~= "" ) then zeile = zeile .. " " .. GRAU .. "(" .. zusatz .. ")|r"; end
		nachTyp[t.typ] = nachTyp[t.typ] or {};
		tinsert(nachTyp[t.typ], "- " .. zeile);
	end
	-- Gegner-Namen brauchen ihre ID als Verweis
	local v = { n = {}, c = {}, zonen = {} };
	for _, t in ipairs(treffer) do
		if ( t.typ == "n" ) then v.n[Html(gsub(t.titel, "[{}]", ""))] = t.id; end
	end
	local text = "";
	for _, g in ipairs(GRUPPEN) do
		if ( nachTyp[g[1]] ) then text = text .. "# " .. g[2] .. "\n" .. table.concat(nachTyp[g[1]], "\n") .. "\n"; end
	end
	if ( #treffer >= 100 ) then text = text .. "\nNur die ersten 100 Treffer – genauer suchen für mehr.\n"; end
	seiteDaten = nil;
	Zeigen(Bloecke(text, v), "Suche: " .. Html(suchtext), "Suche");
	tippKnopf:Disable();
	kartenKnopf:Disable();
	linkKnopf:Disable();
end

local function Fertig(eintrag, d)
	local meldung = table.concat(d.hinweise, " ");
	if ( eintrag.art == "tipp" ) then
		Neu(); -- Seite mit dem neuen Stand der Tipps neu laden, die Meldung danach wieder zeigen
		nachLaden = meldung;
		Status(meldung);
		return;
	end
	Status(nachLaden or meldung);
	nachLaden = nil;
	if ( d.seite ) then
		SeiteZeigen(d);
	elseif ( eintrag.art == "suche" and aktuell and aktuell.art == "s" ) then
		TrefferZeigen(d.treffer, aktuell.text);
	else
		f:Show();
	end
end

local empfaenger = CreateFrame("Frame");
empfaenger:RegisterEvent("CHAT_MSG_ADDON");
empfaenger:SetScript("OnEvent", function(self, event, prefix, nachricht)
	if ( prefix ~= PREFIX ) then return; end
	local n, stueck, anzahl, inhalt = strmatch(nachricht, "^(%d+) (%d+) (%d+) ?(.*)$");
	n = tonumber(n);
	local eintrag = n and offen[n];
	if ( not eintrag ) then return; end
	eintrag.stuecke[tonumber(stueck)] = inhalt;
	eintrag.zeit = 0; -- Daten kommen noch, Zeitlimit neu starten
	anzahl = tonumber(anzahl);
	for i = 1, anzahl do
		if ( not eintrag.stuecke[i] ) then return; end
	end
	offen[n] = nil;
	if ( n == fensterNr ) then fensterNr = nil; end
	local d = Auswerten(table.concat(eintrag.stuecke, "", 1, anzahl));
	if ( eintrag.cb ) then
		eintrag.cb(d);
	else
		Fertig(eintrag, d);
	end
end);
empfaenger:SetScript("OnUpdate", function(self, vergangen)
	for n, eintrag in pairs(offen) do
		eintrag.zeit = eintrag.zeit + vergangen;
		if ( eintrag.zeit >= ZEITLIMIT ) then
			offen[n] = nil;
			if ( eintrag.cb ) then
				eintrag.cb(nil);
			elseif ( n == fensterNr ) then
				fensterNr = nil;
				Status("Keine Antwort vom Server. Läuft lua_scripts/Wissensdatenbank/QuestHilfe.lua?");
				f:Show();
			end
		end
	end
end);

-- ---------------------------------------------------------------- Bedienung
zurueck:SetScript("OnClick", function()
	local alt = tremove(verlauf);
	if ( not alt ) then return; end
	aktuell = alt;
	Neu();
end);

local function SucheStarten()
	suchfeld:ClearFocus();
	QH.Suche(suchfeld:GetText());
end
suchen:SetScript("OnClick", SucheStarten);
suchfeld:SetScript("OnEnterPressed", SucheStarten);
suchfeld:SetScript("OnEscapePressed", function(self) self:ClearFocus(); end);

local function LinkKlick(self, link, text, knopf)
	local art, id = strmatch(link, "^(%a+):(%d+)");
	if ( art == "wdbx" ) then
		TippLoeschen(id);
	elseif ( art == "wdbn" ) then
		QH.Seite("n", id);
	elseif ( art == "wdbg" and IsControlKeyDown() and WDB_Atlas ) then
		WDB_Atlas.Gebiet(tonumber(id));
	elseif ( art == "wdbg" or art == "wdbm" ) then
		QH.Seite(strsub(art, 4), id);
	elseif ( art == "wdbc" and WDB_Atlas ) then
		local area, x, y = strmatch(link, "^wdbc:(%d+):([%d%.]+):([%d%.]+)");
		local titel = seiteDaten and seiteDaten.seite and seiteDaten.seite.titel or "";
		WDB_Atlas.Zeigen({ titel = titel, punkte = { { tonumber(area), "markierung", tonumber(x), tonumber(y),
			gsub(gsub(text, "|c%x%x%x%x%x%x%x%x", ""), "|r", ""), 0 } } });
	elseif ( IsModifiedClick("CHATLINK") and (art == "item" or art == "quest") ) then
		ChatEdit_InsertLink(text);
	elseif ( art == "item" ) then
		QH.Item(id);
	elseif ( art == "quest" ) then
		QH.Quest(id);
	end
end
html:SetScript("OnHyperlinkClick", LinkKlick);
local LINK_HILFE = {
	wdbn = { "Gegner / NPC", "Klicken: Seite im Almanach" },
	wdbg = { "Gebiet", "Klicken: Seite im Almanach · Strg-Klick: Weltkarte" },
	wdbm = { "Instanz", "Klicken: Seite im Almanach" },
	wdbc = { "Koordinate", "Klicken: auf der Weltkarte zeigen" },
};
local function LinkEnter(self, link, text)
	if ( strmatch(link, "^item:") or strmatch(link, "^quest:") ) then
		GameTooltip:SetOwner(self, "ANCHOR_CURSOR");
		GameTooltip:SetHyperlink(link);
		GameTooltip:Show();
		return;
	end
	local h = LINK_HILFE[strmatch(link, "^(%a+)") or ""];
	if ( h ) then
		GameTooltip:SetOwner(self, "ANCHOR_CURSOR");
		GameTooltip:SetText(text or h[1]);
		GameTooltip:AddLine(h[1], 1, 0.82, 0);
		GameTooltip:AddLine(h[2], 0.4, 0.8, 1);
		GameTooltip:Show();
	end
end
local function LinkLeave() GameTooltip:Hide(); end
html:SetScript("OnHyperlinkEnter", LinkEnter);
html:SetScript("OnHyperlinkLeave", LinkLeave);

-- ---------------------------------------------------------------- Questseite im eigenen Aufbau (SW-377)
-- SimpleHTML kann keine Spalten und Kästen. Darum besteht die Questseite aus mehreren kleinen SimpleHTML-Blöcken
-- (Links bleiben anklickbar), Symbolen und Linien auf einem eigenen Rahmen. Grundlage ist derselbe Seitentext vom
-- Server („# Überblick“, „# Annahme“ …); Fehler fallen auf den einfachen Aufbau zurück (pcall in SeiteZeigen).
questSeite = CreateFrame("Frame", "WDBQuestHilfeQuestSeite", scroll);
questSeite:SetWidth(INHALT_BREITE);
questSeite:SetHeight(10);
questSeite:Hide();

local QS = {
	info = CreateFont("WDBQuestHilfeInfo"), klein = CreateFont("WDBQuestHilfeKlein"),
	ort = CreateFont("WDBQuestHilfeOrt"), kasten = CreateFont("WDBQuestHilfeKastenKopf"),
};
QS.info:SetFont(GameFontNormalLarge:GetFont());
QS.info:SetTextColor(0.20, 0.13, 0.06);
QS.info:SetShadowOffset(0, 0);
QS.klein:SetFont(GameFontHighlightSmall:GetFont());
QS.klein:SetTextColor(0.40, 0.29, 0.16);
QS.klein:SetShadowOffset(0, 0);
QS.ort:SetFont(GameFontHighlight:GetFont());
QS.ort:SetTextColor(0.56, 0.19, 0.0);
QS.ort:SetShadowOffset(0, 0);
QS.kasten:SetFont(GameFontNormal:GetFont());
QS.kasten:SetTextColor(0.36, 0.15, 0.02);
QS.kasten:SetShadowOffset(0, 0);
-- Elemente der Blöcke: p = Text, h1 = Infozeile, h2 = Überschrift, h3 = klein (Orte), h4 = Gebiet, h5 = Kastenkopf
local QS_SCHRIFT = { p = SCHRIFT.p, h1 = QS.info, h2 = SCHRIFT.h2, h3 = QS.klein, h4 = QS.ort, h5 = QS.kasten };
local QS_ABSTAND = { p = 2, h1 = 4, h2 = 6, h3 = 1, h4 = 2, h5 = 2 };

local qsMess = {};
local function QSHoehe(art, breite, text)
	local fs = qsMess[art];
	if ( not fs ) then
		fs = questSeite:CreateFontString(nil, "ARTWORK");
		fs:SetFontObject(QS_SCHRIFT[art]);
		fs:SetJustifyH("LEFT");
		fs:SetNonSpaceWrap(true);
		fs:Hide();
		qsMess[art] = fs;
	end
	fs:SetWidth(breite);
	fs:SetText(text);
	return fs:GetStringHeight(), fs;
end
local function QSBreite(art, text)
	local _, fs = QSHoehe(art, 2000, text);
	return fs:GetStringWidth();
end

local qsPool = { html = {}, tex = {}, fs = {}, nh = 0, nt = 0, nf = 0 };
local function QSLeeren()
	for _, liste in pairs({ qsPool.html, qsPool.tex, qsPool.fs }) do
		for _, e in ipairs(liste) do e:Hide(); end
	end
	qsPool.nh, qsPool.nt, qsPool.nf = 0, 0, 0;
end

-- Textblock an (x, y) mit Breite; zeilen = { { "p", html }, … }; gibt die Höhe zurück
local function QSText(x, y, breite, zeilen)
	qsPool.nh = qsPool.nh + 1;
	local h = qsPool.html[qsPool.nh];
	if ( not h ) then
		h = CreateFrame("SimpleHTML", nil, questSeite);
		for art, schrift in pairs(QS_SCHRIFT) do h:SetFontObject(art, schrift); end
		h:SetScript("OnHyperlinkClick", LinkKlick);
		h:SetScript("OnHyperlinkEnter", LinkEnter);
		h:SetScript("OnHyperlinkLeave", LinkLeave);
		qsPool.html[qsPool.nh] = h;
	end
	local teile, hoehe = { "<html><body>" }, 0;
	for _, z in ipairs(zeilen) do
		local t = Farben(z[2]);
		tinsert(teile, "<" .. z[1] .. ">" .. t .. "</" .. z[1] .. ">");
		hoehe = hoehe + QSHoehe(z[1], breite, t) + QS_ABSTAND[z[1]];
	end
	tinsert(teile, "</body></html>");
	h:ClearAllPoints();
	h:SetPoint("TOPLEFT", questSeite, "TOPLEFT", x, -y);
	h:SetWidth(breite);
	h:SetHeight(max(1, hoehe));
	h:SetText(table.concat(teile, ""));
	h:Show();
	return hoehe;
end

local function QSTextur(datei, x, y, b, h, ebene)
	qsPool.nt = qsPool.nt + 1;
	local t = qsPool.tex[qsPool.nt];
	if ( not t ) then
		t = questSeite:CreateTexture(nil, "ARTWORK");
		qsPool.tex[qsPool.nt] = t;
	end
	t:SetDrawLayer(ebene or "ARTWORK");
	t:SetTexCoord(0, 1, 0, 1);
	local ok;
	if ( type(datei) == "table" ) then
		ok = t:SetTexture(datei[1], datei[2], datei[3], datei[4]);
	else
		ok = t:SetTexture(datei);
		if ( not ok ) then t:SetTexture("Interface\\Icons\\INV_Misc_QuestionMark"); end
	end
	t:ClearAllPoints();
	t:SetPoint("TOPLEFT", questSeite, "TOPLEFT", x, -y);
	t:SetWidth(b);
	t:SetHeight(h);
	t:Show();
	return t;
end

local function QSSchrift(text, schrift, x, y, b, h)
	qsPool.nf = qsPool.nf + 1;
	local fs = qsPool.fs[qsPool.nf];
	if ( not fs ) then
		fs = questSeite:CreateFontString(nil, "OVERLAY");
		qsPool.fs[qsPool.nf] = fs;
	end
	fs:SetFontObject(schrift);
	fs:ClearAllPoints();
	fs:SetPoint("TOPLEFT", questSeite, "TOPLEFT", x, -y);
	fs:SetWidth(b);
	fs:SetHeight(h);
	fs:SetJustifyH("CENTER");
	fs:SetText(text);
	fs:Show();
	return fs;
end

local LINIE = { 0.36, 0.22, 0.10, 0.55 };
local function QSLinie(y, breite)
	QSTextur(LINIE, 0, y, breite, 1);
end

-- Seitentext in Abschnitte zerlegen: { kopf = "Annahme", zeilen = { … } } in Reihenfolge
local function QSAbschnitte(text)
	local liste, nachKopf, aktuell = {}, {}, nil;
	for roh in gmatch((text or "") .. "\n", "(.-)\n") do
		local kopf = strmatch(roh, "^# (.+)$");
		if ( kopf ) then
			aktuell = { kopf = kopf, zeilen = {} };
			tinsert(liste, aktuell);
			nachKopf[kopf] = aktuell;
		else
			if ( not aktuell ) then
				aktuell = { kopf = "", zeilen = {} };
				tinsert(liste, aktuell);
			end
			tinsert(aktuell.zeilen, roh);
		end
	end
	return liste, nachKopf;
end
QH.QSAbschnitte = QSAbschnitte;

local function Punkt(z)
	local einzug, rest = strmatch(z, "^(%s*)%- (.*)$");
	return rest, einzug and #einzug or 0;
end

-- Überblick → Infozeile (Stufe • Ab Stufe • Art • Fraktion …) und Gebiet
local function QSUeberblick(zeilen)
	local info, gebiet = {}, nil;
	for _, z in ipairs(zeilen) do
		local s = Punkt(z) or z;
		if ( strmatch(s, "%S") ) then
			local st, ab = strmatch(s, "^Stufe (.-) %(annehmbar ab Stufe (%d+)%)$");
			local fraktion = strmatch(s, "^Nur für die (.+)$");
			if ( st ) then
				tinsert(info, "Stufe " .. st);
				tinsert(info, "Ab Stufe " .. ab);
			elseif ( strmatch(s, "^Gebiet: ") ) then
				gebiet = strmatch(s, "^Gebiet: (.*)$");
			elseif ( fraktion ) then
				tinsert(info, fraktion);
			else
				tinsert(info, s);
			end
		end
	end
	return info, gebiet;
end
QH.QSUeberblick = QSUeberblick;

-- Annahme/Abgabe → { { name = …, ort = …, mehr = { … } } }
local function QSPersonen(zeilen)
	local liste = {};
	for _, z in ipairs(zeilen) do
		local s, einzug = Punkt(z);
		if ( s and einzug == 0 ) then
			local name, ort = strmatch(s, "^(.-) – (.*)$");
			tinsert(liste, { name = name or s, ort = ort });
		elseif ( strmatch(z, "%S") and liste[#liste] ) then
			local e = liste[#liste];
			e.mehr = e.mehr or {};
			tinsert(e.mehr, (gsub(z, "^%s*%-?%s*", "")));
		end
	end
	return liste;
end
QH.QSPersonen = QSPersonen;

local MUENZE = { G = { "Gold", "Interface\\Icons\\INV_Misc_Coin_01" }, S = { "Silber", "Interface\\Icons\\INV_Misc_Coin_03" },
	K = { "Kupfer", "Interface\\Icons\\INV_Misc_Coin_05" } };

-- Gegenstände in einer Zeile: { { id, q, name, menge } }
local function QSGegenstaende(s)
	local liste, pos = {}, 1;
	while true do
		local a, b, id, q, name = strfind(s, "{i:(%d+):(%d+):([^}]*)}", pos);
		if ( not a ) then break; end
		local menge = strmatch(strsub(s, pos, a - 1), "(%d+)× $");
		tinsert(liste, { id = tonumber(id), q = q, name = name, menge = tonumber(menge) });
		pos = b + 1;
	end
	return liste;
end

-- Belohnung → kleine Einträge (EP, Geld, Ruf, Text) und Gegenstände (mit Überschrift „Zur Auswahl“)
local function QSBelohnung(zeilen)
	local klein, gruppen = {}, {};
	for _, z in ipairs(zeilen) do
		local s = Punkt(z) or z;
		local xp = strmatch(s, "^(%d+) Erfahrung");
		if ( xp ) then
			tinsert(klein, { art = "ep", text = xp .. " EP" });
		elseif ( strmatch(s, "^%d+ [GSK]") and not strmatch(s, "[^%dGSK ]") ) then
			local teile, hoechste = {}, nil;
			for zahl, m in gmatch(s, "(%d+) ([GSK])") do
				tinsert(teile, zahl .. " " .. MUENZE[m][1]);
				hoechste = hoechste or m;
			end
			tinsert(klein, { art = "geld", text = table.concat(teile, " "), bild = MUENZE[hoechste or "K"][2] });
		elseif ( strmatch(s, "^Du bekommst: ") or strmatch(s, "^Zur Auswahl: ") ) then
			tinsert(gruppen, { titel = strmatch(s, "^Zur Auswahl") and "Zur Auswahl (eins davon)" or nil,
				gegenstaende = QSGegenstaende(s) });
		elseif ( strmatch(s, " Ruf bei ") ) then
			tinsert(klein, { art = "ruf", text = s });
		elseif ( strmatch(s, "%S") ) then
			tinsert(klein, { art = "text", text = s });
		end
	end
	return klein, gruppen;
end
QH.QSBelohnung = QSBelohnung;

local function Zeilen(zeilen, v)
	local liste = {};
	for _, b in ipairs(Bloecke(table.concat(zeilen, "\n"), v)) do
		if ( b[1] ~= "br" or #liste > 0 ) then tinsert(liste, b[1] == "br" and { "h3", " " } or b); end
	end
	while ( liste[#liste] and liste[#liste][2] == " " ) do tremove(liste); end
	return liste;
end

QuestAufbau = function(d, tippZeilen, webZeile)
	local seite, v = d.seite, d.v;
	local B = INHALT_BREITE - 6;
	local liste, nachKopf = QSAbschnitte(Ersetzen(seite.text));
	local M = function(t) return Marken(Html(t), v); end
	QSLeeren();
	local y = 4;

	-- Infozeile und Gebiet
	local ue = nachKopf["Überblick"];
	if ( ue ) then
		local info, gebiet = QSUeberblick(ue.zeilen);
		local z = {};
		if ( #info > 0 ) then
			local teile = {};
			for _, t in ipairs(info) do tinsert(teile, M(t)); end
			tinsert(z, { "h1", table.concat(teile, "   •   ") });
		end
		if ( gebiet ) then tinsert(z, { "h4", M(gebiet) }); end
		if ( #z > 0 ) then y = y + QSText(4, y, B - 4, z) + 8; end
	end

	-- Annahme und Abgabe nebeneinander
	local annahme, abgabe = nachKopf["Annahme"], nachKopf["Abgabe"];
	if ( annahme or abgabe ) then
		local spalte = floor((B - 20) / 2);
		local hoechste = 0;
		for i, a in ipairs({ { annahme, "Annahme", "Interface\\GossipFrame\\AvailableQuestIcon" },
				{ abgabe, "Abgabe", "Interface\\GossipFrame\\ActiveQuestIcon" } }) do
			if ( a[1] ) then
				local x = (i - 1) * (spalte + 20);
				local yy = y + QSText(x + 4, y, spalte - 4, { { "h2", a[2] } });
				for _, e in ipairs(QSPersonen(a[1].zeilen)) do
					QSTextur(a[3], x + 6, yy + 1, 16, 16);
					local z = { { "p", M(e.name) } };
					if ( e.ort ) then tinsert(z, { "h3", M(e.ort) }); end
					for _, m in ipairs(e.mehr or {}) do tinsert(z, { "h3", M(m) }); end
					yy = yy + QSText(x + 28, yy, spalte - 28, z) + 6;
				end
				hoechste = max(hoechste, yy - y);
			end
		end
		y = y + hoechste + 6;
		QSLinie(y, B);
		y = y + 10;
	end

	-- Ziele
	local ziele = nachKopf["Ziele"];
	if ( ziele ) then
		y = y + QSText(4, y, B - 4, { { "h2", "Ziele" } });
		y = y + QSText(6, y, B - 6, Zeilen(ziele.zeilen, v)) + 10;
	end

	-- Belohnungen mit Symbolen
	local bel = nachKopf["Belohnung"];
	if ( bel ) then
		local klein, gruppen = QSBelohnung(bel.zeilen);
		y = y + QSText(4, y, B - 4, { { "h2", "Belohnungen" } }) + 2;
		local x = 8;
		for _, e in ipairs(klein) do
			local text = M(e.text);
			local breite = min(B - 40, ceil(QSBreite("p", Farben(text))) + 8);
			if ( x > 8 and x + 30 + breite > B ) then x = 8; y = y + 30; end
			if ( e.art == "ep" ) then
				local t = QSTextur({ 0.30, 0.14, 0.48, 1 }, x, y, 24, 24);
				QSTextur({ 0.62, 0.46, 0.20, 1 }, x - 1, y - 1, 26, 26, "BORDER");
				QSSchrift("EP", GameFontNormalSmall, x, y + 6, 24, 12);
			elseif ( e.art == "geld" ) then
				QSTextur(e.bild, x, y, 24, 24);
			elseif ( e.art == "ruf" ) then
				QSTextur("Interface\\Icons\\Achievement_Reputation_01", x, y, 24, 24);
			end
			local tx = e.art == "text" and x or x + 30;
			QSText(tx, y + 5, breite, { { "p", text } });
			x = tx + breite + 22;
		end
		if ( #klein > 0 ) then y = y + 32; end
		for _, g in ipairs(gruppen) do
			if ( g.titel ) then y = y + QSText(8, y, B - 8, { { "h3", g.titel } }) + 2; end
			x = 8;
			for _, it in ipairs(g.gegenstaende) do
				local text = (it.menge and (it.menge .. "× ") or "") .. M("{i:" .. it.id .. ":" .. it.q .. ":" .. it.name .. "}");
				local breite = min(B - 40, ceil(QSBreite("p", Farben(text))) + 8);
				if ( x > 8 and x + 30 + breite > B ) then x = 8; y = y + 30; end
				QSTextur(GetItemIcon(it.id) or "Interface\\Icons\\INV_Misc_QuestionMark", x, y, 24, 24);
				QSText(x + 30, y + 5, breite, { { "p", text } });
				x = x + 30 + breite + 22;
			end
			y = y + 32;
		end
		y = y + 4;
	end

	-- Questreihe und übrige Abschnitte (außer Beschreibung) in Serverreihenfolge
	for _, a in ipairs(liste) do
		local k = a.kopf;
		if ( k ~= "Überblick" and k ~= "Annahme" and k ~= "Abgabe" and k ~= "Ziele" and k ~= "Belohnung"
				and k ~= "Beschreibung" ) then
			local z = Zeilen(a.zeilen, v);
			if ( #z > 0 or k ~= "" ) then
				if ( k ~= "" ) then y = y + QSText(4, y, B - 4, { { "h2", Html(k) } }); end
				y = y + QSText(6, y, B - 6, z) + 10;
			end
		end
	end

	-- Beschreibung
	local besch = nachKopf["Beschreibung"];
	if ( besch ) then
		QSLinie(y, B);
		y = y + 10;
		y = y + QSText(4, y, B - 4, { { "h2", "Beschreibung" } });
		y = y + QSText(6, y, B - 6, Zeilen(besch.zeilen, v)) + 12;
	end

	-- Tipps im Kasten
	if ( #tippZeilen > 0 ) then
		local z = { { "h5", "Tipps" } };
		for _, t in ipairs(tippZeilen) do tinsert(z, { "p", t }); end
		local start = y;
		local hoehe = QSText(18, y + 8, B - 32, z) + 16;
		QSTextur({ 0.45, 0.30, 0.12, 0.13 }, 4, start, B - 4, hoehe, "BACKGROUND");
		QSTextur(LINIE, 4, start, B - 4, 1);
		QSTextur(LINIE, 4, start + hoehe - 1, B - 4, 1);
		QSTextur(LINIE, 4, start, 1, hoehe);
		QSTextur(LINIE, B - 1, start, 1, hoehe);
		y = y + hoehe + 12;
	end

	y = y + QSText(4, y, B - 4, { { "h3", webZeile } }) + 10;

	Kopf(Html(seite.titel), ART[seite.typ]);
	html:Hide();
	questSeite:SetHeight(max(10, ceil(y * 1.04) + 20));
	scroll:SetScrollChild(questSeite);
	questSeite:Show();
	scroll:UpdateScrollChildRect();
	scroll:SetVerticalScroll(0);
	f:Show();
	return true;
end

StaticPopupDialogs["WDB_QUESTHILFE_TIPP"] = {
	text = "Dein Tipp für alle Spieler (höchstens " .. TIPP_MAX .. " Zeichen).\nKeine Beleidigungen, keine Spoiler ohne Vorwarnung.",
	button1 = "Speichern",
	button2 = "Abbrechen",
	hasEditBox = 1,
	hasWideEditBox = 1,
	maxLetters = TIPP_MAX,
	OnShow = function(self)
		local eb = self.wideEditBox or self.editBox;
		eb:SetText("");
		eb:SetFocus();
	end,
	OnAccept = function(self)
		local eb = self.wideEditBox or self.editBox;
		TippSenden(eb:GetText());
	end,
	EditBoxOnEnterPressed = function(self)
		TippSenden(self:GetText());
		self:GetParent():Hide();
	end,
	EditBoxOnEscapePressed = function(self) self:GetParent():Hide(); end,
	timeout = 0,
	whileDead = 1,
	hideOnEscape = 1,
};
tippKnopf:SetScript("OnClick", function()
	if ( aktuell and (aktuell.art == "q" or aktuell.art == "i") ) then StaticPopup_Show("WDB_QUESTHILFE_TIPP"); end
end);
kartenKnopf:SetScript("OnClick", function()
	local satz = QH.KarteFuer(seiteDaten);
	if ( satz ) then WDB_Atlas.Zeigen(satz); end
end);
kartenKnopf:SetScript("OnEnter", function(self)
	GameTooltip:SetOwner(self, "ANCHOR_TOP");
	GameTooltip:SetText("Atlas");
	GameTooltip:AddLine("Fundorte, Questgeber, Eingänge … auf der Weltkarte zeigen", 1, 1, 1, 1);
	GameTooltip:Show();
end);
kartenKnopf:SetScript("OnLeave", function() GameTooltip:Hide(); end);
linkKnopf:SetScript("OnClick", function()
	local s = seiteDaten and seiteDaten.seite;
	if ( s ) then QH.LinkZeigen(s.typ, s.id, s.titel, seiteDaten.wiki); end
end);

-- ---------------------------------------------------------------- Einstiege
local function QuestAusLog()
	local index = GetQuestLogSelection and GetQuestLogSelection();
	local link = index and index > 0 and GetQuestLink(index);
	return link and strmatch(link, "quest:(%d+)");
end

-- Questlog: Knopf links neben "Schließen"
if ( QuestLogFrame ) then
	local knopf = CreateFrame("Button", "WDBQuestLogHilfeKnopf", QuestLogFrame, "UIPanelButtonTemplate");
	knopf:SetSize(100, 22);
	if ( QuestLogFrameCancelButton ) then
		knopf:SetPoint("RIGHT", QuestLogFrameCancelButton, "LEFT", -4, 0);
	else
		knopf:SetPoint("BOTTOMRIGHT", QuestLogFrame, "BOTTOMRIGHT", -120, 14);
	end
	knopf:SetText("Almanach");
	knopf:SetScript("OnClick", function()
		local id = QuestAusLog();
		if ( id ) then QH.Quest(id); else QH.Suche(""); end
	end);
end

-- Alt-Klick auf Items (Taschen, Beute, Händler, Chat-Links) und Quest-Links im Chat
local letzterLink, letzteZeit = nil, 0;
local function AltKlick(link)
	if ( type(link) ~= "string" or not IsAltKeyDown() or IsShiftKeyDown() or IsControlKeyDown() ) then return; end
	local item = strmatch(link, "item:(%d+)");
	local quest = strmatch(link, "quest:(%d+)");
	local key = item and ("i" .. item) or quest and ("q" .. quest);
	if ( not key ) then return; end
	-- SetItemRef ruft bei Chat-Links selbst HandleModifiedItemClick auf: nur einmal öffnen
	if ( key == letzterLink and GetTime() - letzteZeit < 0.5 ) then return; end
	letzterLink, letzteZeit = key, GetTime();
	if ( item ) then QH.Item(item); else QH.Quest(quest); end
end
if ( HandleModifiedItemClick ) then hooksecurefunc("HandleModifiedItemClick", AltKlick); end
hooksecurefunc("SetItemRef", function(link) AltKlick(link); end);

GameTooltip:HookScript("OnTooltipSetItem", function(self)
	self:AddLine(GRAU .. "Alt-Klick: im Almanach nachschlagen|r");
	self:Show();
end);

-- Befehle
local function Argument(text, art)
	text = strtrim(text or "");
	local id = strmatch(text, art .. ":(%d+)") or strmatch(text, "^#?(%d+)$");
	return id, text;
end

SLASH_WDBQUESTHILFE1, SLASH_WDBQUESTHILFE2, SLASH_WDBQUESTHILFE3, SLASH_WDBQUESTHILFE4 = "/almanach", "/alm", "/qh", "/questhilfe";
SlashCmdList["WDBQUESTHILFE"] = function(text)
	local id, rest = Argument(text, "quest");
	if ( id ) then return QH.Quest(id); end
	if ( rest ~= "" ) then return QH.Suche(rest); end
	if ( QuestFrame and QuestFrame:IsShown() and GetQuestID and GetQuestID() and GetQuestID() > 0 ) then
		return QH.Quest(GetQuestID());
	end
	local log = QuestAusLog();
	if ( log ) then return QH.Quest(log); end
	DEFAULT_CHAT_FRAME:AddMessage(GOLD .. "Almanach:|r Quest im Questlog auswählen oder /almanach <Name>");
end;

SLASH_WDBITEMHILFE1, SLASH_WDBITEMHILFE2 = "/ih", "/itemhilfe";
SlashCmdList["WDBITEMHILFE"] = function(text)
	local id, rest = Argument(text, "item");
	if ( id ) then return QH.Item(id); end
	if ( rest ~= "" ) then return QH.Suche(rest); end
	DEFAULT_CHAT_FRAME:AddMessage(GOLD .. "Almanach:|r /ih <Name oder Item-Link> oder Alt-Klick auf ein Item");
end;

SLASH_WDBATLAS1 = "/atlas";
SlashCmdList["WDBATLAS"] = function(text)
	text = strtrim(text or "");
	if ( text == "" ) then
		ToggleFrame(WorldMapFrame);
	else
		QH.Suche(text, nil, "gm");
	end
end;

SLASH_WDBSUCHE1 = "/wdb";
SlashCmdList["WDBSUCHE"] = function(text)
	if ( strtrim(text or "") == "" ) then
		f:Show();
		suchfeld:SetFocus();
	else
		QH.Suche(text);
	end
end;
