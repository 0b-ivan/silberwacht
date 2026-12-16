-- Wissensdatenbank: ersetzt die KB*-Funktionen des Clients, die früher Blizzards
-- Knowledge-Base-Webdienst abgefragt haben. Die Artikel kommen vom Spielserver
-- (lua_scripts/Wissensdatenbank) per Addon-Nachricht; das Original-UI
-- (FrameXML/KnowledgeBaseFrame) bleibt unverändert, wir liefern nur Daten und lösen
-- die Ereignisse aus, auf die es wartet.
--
-- Die Suche zeigt neben den Artikeln auch Treffer aus dem Almanach (dieselben Seiten wie /wissen/ auf der Website:
-- Gebiete, Instanzen, Quests, Gegner/NPCs, Gegenstände). Ein Klick zeigt die Seite hier im Hilfe-Fenster, mit Knöpfen
-- „Im Almanach“ (Fenster mit anklickbaren Verweisen und Tipps), „Auf der Karte“ (Atlas auf der Weltkarte) und „Link“.

local PREFIX = "WDB";
local ZEITLIMIT = 5;

KBASE_ERROR_LOAD_FAILURE = "Die Wissensdatenbank konnte nicht vom Server geladen werden. Läuft das Server-Skript lua_scripts/Wissensdatenbank? Über die Buttons unten erreichst du trotzdem einen GM.";
local LADE_TEXT = "Wissensdatenbank wird vom Server geladen …";

local daten = { kategorien = {}, artikel = {} };
local geladen = false;
local alleArtikel = {};   -- sortiert: "oft gefragt" zuerst, sonst Reihenfolge des Servers
local artikelNachId = {};
local setupSeite, setupGesamt = {}, 0;
local suchSeite, suchGesamt = {}, 0;
local aktuellerArtikel;

local SUCHE_ID = 900001;  -- Platzhalter-Artikel "Alle Treffer im Almanach-Fenster"
local letzteSuche, letzteTypen = "", nil;

-- Almanach-Treffer bekommen eigene Artikel-Nummern: Typ-Basis + ID
local BASIS = { q = 10000000, i = 20000000, n = 30000000, g = 40000000, m = 50000000 };
local TYP_VON = { [1] = "q", [2] = "i", [3] = "n", [4] = "g", [5] = "m" };
local ALMANACH_KAT = { name = "Almanach & Atlas", unter = { "Gebiete & Instanzen", "Quests", "Gegner & NPCs", "Gegenstände" } };
local UNTER_TYPEN = { "gm", "q", "n", "i" };
local GRAU = "|cff9d9d9d";
local QUALI = { [0] = "|cff9d9d9d", "|cffffffff", "|cff1eff00", "|cff0070dd", "|cffa335ee", "|cffff8000", "|cffe6cc80", "|cffe6cc80" };
local suchNr = 0;           -- jede neue Suche verwirft die Antwort der vorigen
local suchCache = {};       -- { schluessel, treffer } für das Blättern
local almanachZiel;         -- angezeigte Almanach-Seite { typ, id, daten }

local function Almanach() return WDB_QuestHilfe and WDB_QuestHilfe.Abfrage and WDB_QuestHilfe; end
local function AlmanachKat() return Almanach() and (#daten.kategorien + 1) or nil; end

local anfrageNr = 0;
local wartet, warteZeit, wartendeSeite, stuecke = false, 0, nil, {};

local GOLD = "|cffffd100";
local BEFEHL = "|cff66ccff";

local function Formatieren(text)
	text = gsub(text, "^%s+", "");
	text = gsub(text, "%s+$", "");
	local zeilen = {};
	for roh in gmatch(text .. "\n", "(.-)\n") do
		local zeile = gsub(roh, "^%s+", "");
		if ( strsub(zeile, 1, 2) == "# " ) then
			zeile = GOLD .. strsub(zeile, 3) .. "|r";
		elseif ( strsub(zeile, 1, 2) == "- " ) then
			zeile = "   • " .. strsub(zeile, 3);
		end
		zeile = gsub(zeile, "`([^`]+)`", BEFEHL .. "%1|r");
		tinsert(zeilen, zeile);
	end
	return table.concat(zeilen, "\n");
end

-- strlower kennt keine UTF-8-Umlaute, darum von Hand angleichen
local function Normalisieren(text)
	text = strlower(text or "");
	text = gsub(text, "Ä", "ä");
	text = gsub(text, "Ö", "ö");
	text = gsub(text, "Ü", "ü");
	return text;
end

local ESCAPES = { ["\\"] = "\\", n = "\n", t = "~", c = "^", p = "|" };
local function Unescape(feld)
	return (gsub(feld, "\\(.)", ESCAPES));
end

local function Teilen(text, trenner)
	local teile = {};
	for teil in gmatch(text .. trenner, "(.-)%" .. trenner) do
		tinsert(teile, teil);
	end
	return teile;
end

-- Format siehe lua_scripts/Wissensdatenbank/Wissensdatenbank.lua
local function Uebernehmen(rohdaten)
	local neu = { kategorien = {}, artikel = {} };
	if ( rohdaten ~= "" ) then
		for _, satz in ipairs(Teilen(rohdaten, "^")) do
			local f = Teilen(satz, "~");
			for i = 1, #f do f[i] = Unescape(f[i]); end
			if ( f[1] == "M" ) then
				neu.motd = f[2];
			elseif ( f[1] == "H" ) then
				neu.hinweis = f[2];
			elseif ( f[1] == "K" ) then
				local unter = {};
				for i = 3, #f do tinsert(unter, f[i]); end
				tinsert(neu.kategorien, { name = f[2], unter = unter });
			elseif ( f[1] == "A" ) then
				tinsert(neu.artikel, {
					id = tonumber(f[2]), kat = tonumber(f[3]), unter = tonumber(f[4]),
					oft = f[5] == "1", neu = f[6] == "1",
					titel = f[7], stichworte = f[8], text = f[9],
				});
			end
		end
	end

	daten = neu;
	alleArtikel, artikelNachId = {}, {};
	for i, a in ipairs(daten.artikel) do
		a.reihenfolge = i;
		a.anzeigeText = Formatieren(a.text or "");
		a.suchText = Normalisieren((a.titel or "") .. " " .. (a.stichworte or "") .. " " .. (a.text or ""));
		artikelNachId[a.id] = a;
		tinsert(alleArtikel, a);
	end
	sort(alleArtikel, function(x, y)
		if ( (x.oft and 1 or 0) ~= (y.oft and 1 or 0) ) then
			return x.oft;
		end
		return x.reihenfolge < y.reihenfolge;
	end);
	geladen = true;
end

local function Seite(liste, proSeite, seite)
	local ergebnis = {};
	local start = (seite - 1) * proSeite + 1;
	for i = start, min(#liste, start + proSeite - 1) do
		tinsert(ergebnis, liste[i]);
	end
	return ergebnis;
end

local function Ausloesen(ereignis)
	local frame = KnowledgeBaseFrame;
	local handler = frame and frame:GetScript("OnEvent");
	if ( handler ) then
		handler(frame, ereignis);
	end
end

local function Kopfdaten(liste, index)
	local a = liste[index];
	if ( a ) then
		return a.id, a.titel, a.oft, a.neu;
	end
end

local function SetupFertig(proSeite, seite)
	setupSeite = Seite(alleArtikel, proSeite, seite);
	setupGesamt = #alleArtikel;
	if ( KnowledgeBaseArticleListFrameTitle and KBASE_TOP_ISSUES ) then
		KnowledgeBaseArticleListFrameTitle:SetText(KBASE_TOP_ISSUES);
	end
	Ausloesen("KNOWLEDGE_BASE_SETUP_LOAD_SUCCESS");
	Ausloesen("KNOWLEDGE_BASE_SYSTEM_MOTD_UPDATE");
	Ausloesen("KNOWLEDGE_BASE_SERVER_MESSAGE");
end

-- Setup / "Oft gefragt": Seite 1 (Fenster öffnen, "Oft gefragt") holt frische Daten
-- vom Server, beim Blättern genügen die vorhandenen.
function KBSetup_BeginLoading(proSeite, seite)
	if ( geladen and seite > 1 ) then
		SetupFertig(proSeite, seite);
		return;
	end
	anfrageNr = anfrageNr + 1;
	wartet, warteZeit, stuecke = true, 0, {};
	wartendeSeite = { proSeite, seite };
	if ( KnowledgeBaseErrorFrame_SetErrorMessage and not geladen ) then
		KnowledgeBaseErrorFrame_SetErrorMessage(LADE_TEXT);
		KnowledgeBaseFrame_ShowErrorFrame();
	end
	SendAddonMessage(PREFIX, "GET " .. anfrageNr, "WHISPER", UnitName("player"));
end

function KBSetup_IsLoaded() return geladen; end
function KBSetup_GetArticleHeaderCount() return #setupSeite; end
function KBSetup_GetTotalArticleCount() return setupGesamt; end
function KBSetup_GetArticleHeaderData(index) return Kopfdaten(setupSeite, index); end
function KBSetup_GetCategoryCount() return #daten.kategorien + (Almanach() and 1 or 0); end

local function Kategorie(index)
	if ( index == AlmanachKat() ) then return ALMANACH_KAT; end
	return daten.kategorien[index];
end

function KBSetup_GetCategoryData(index)
	local k = Kategorie(index);
	if ( k ) then
		return index, k.name;
	end
end

function KBSetup_GetSubCategoryCount(kategorie)
	local k = Kategorie(kategorie);
	return k and #k.unter or 0;
end

function KBSetup_GetSubCategoryData(kategorie, index)
	local k = Kategorie(kategorie);
	if ( k and k.unter[index] ) then
		return index, k.unter[index];
	end
end

-- Nutzung an den Server melden: daraus entstehen "Oft gefragt" und die Reihenfolge (Server: lua_scripts/Wissensdatenbank).
-- "V <id>" = Artikel geöffnet (je Sitzung einmal), "S <id> <text>" = Suche mit bestem Artikel-Treffer (0 = keiner).
-- Almanach-Seiten zählen hier nicht mit.
local gemeldet = {};
local function Melden(nachricht)
	SendAddonMessage(PREFIX, nachricht, "WHISPER", UnitName("player"));
end

-- Ein Almanach-Treffer als Zeile in der Trefferliste
local function TrefferEintrag(t)
	local QH = WDB_QuestHilfe;
	local titel = t.titel or "";
	if ( t.typ == "i" ) then titel = (QUALI[tonumber(t.qual) or 1] or QUALI[1]) .. titel .. "|r"; end
	local zusatz = QH.TrefferZusatz(t);
	return {
		id = BASIS[t.typ] + tonumber(t.id),
		titel = QH.Symbol(t.icon) .. titel .. "  " .. GRAU .. "– " .. (QH.ART[t.typ] or "") .. (zusatz ~= "" and (", " .. zusatz) or "") .. "|r",
		almanach = true,
	};
end

local function Zeichen(text)
	return #gsub(text or "", "[\128-\191]", "");
end

local function SucheFertig(treffer, proSeite, seite)
	suchSeite = Seite(treffer, proSeite, seite);
	suchGesamt = #treffer;
	Ausloesen("KNOWLEDGE_BASE_QUERY_LOAD_SUCCESS");
end

-- Suche: Artikel lokal, Almanach beim Server (QuestHilfe.lua). Beim Blättern bleibt die Trefferliste erhalten.
function KBQuery_BeginLoading(suchtext, kategorie, unterkategorie, proSeite, seite)
	suchtext = strtrim(suchtext or "");
	local schluessel = suchtext .. "|" .. kategorie .. "|" .. unterkategorie;
	if ( seite > 1 and suchCache.schluessel == schluessel ) then
		SucheFertig(suchCache.treffer, proSeite, seite);
		return;
	end

	local nurAlmanach = kategorie > 0 and kategorie == AlmanachKat();
	local begriffe = {};
	for wort in gmatch(Normalisieren(suchtext), "%S+") do
		tinsert(begriffe, wort);
	end

	local treffer = {};
	if ( not nurAlmanach ) then
		for _, a in ipairs(alleArtikel) do
			local passt = (kategorie <= 0 or a.kat == kategorie)
				and (kategorie <= 0 or unterkategorie <= 0 or a.unter == unterkategorie);
			for _, wort in ipairs(begriffe) do
				if ( passt and not strfind(a.suchText, wort, 1, true) ) then
					passt = false;
				end
			end
			if ( passt ) then
				tinsert(treffer, a);
			end
		end
	end

	letzteSuche = suchtext;
	letzteTypen = nurAlmanach and UNTER_TYPEN[unterkategorie] or nil;
	local meldeText = strsub(gsub(letzteSuche, "[%c|]", " "), 1, 120);
	if ( (seite or 1) <= 1 and strlen(meldeText) >= 2 ) then
		Melden("S " .. (treffer[1] and treffer[1].id or 0) .. " " .. meldeText);
	end
	local QH = Almanach();
	local fragen = QH and (kategorie <= 0 or nurAlmanach)
		and (Zeichen(suchtext) >= 3 or strmatch(suchtext, "^#?%d+$"));
	if ( not fragen ) then
		suchCache = { schluessel = schluessel, treffer = treffer };
		SucheFertig(treffer, proSeite, seite);
		return;
	end

	suchNr = suchNr + 1;
	local meineNr = suchNr;
	KnowledgeBaseErrorFrame_SetErrorMessage("Suche in Artikeln und im Almanach …");
	KnowledgeBaseFrame_ShowErrorFrame();
	QH.Abfrage("S", (letzteTypen and ("@" .. letzteTypen .. " ") or "") .. suchtext, function(d)
		if ( meineNr ~= suchNr ) then return; end
		local almanach = {};
		for _, t in ipairs(d and d.treffer or {}) do
			if ( BASIS[t.typ] and tonumber(t.id) ) then tinsert(almanach, TrefferEintrag(t)); end
		end
		if ( #almanach > 0 ) then
			-- erst die Artikel, dann der Sprung ins Almanach-Fenster, dann die einzelnen Treffer
			tinsert(treffer, { id = SUCHE_ID, titel = "» Alle " .. #almanach .. (#almanach >= 100 and "+" or "")
				.. " Almanach-Treffer zu „" .. suchtext .. "“ im Almanach-Fenster" });
			for _, e in ipairs(almanach) do tinsert(treffer, e); end
		end
		suchCache = { schluessel = schluessel, treffer = treffer };
		SucheFertig(treffer, proSeite, seite);
	end);
end

function KBQuery_IsLoaded() return true; end
function KBQuery_GetArticleHeaderCount() return #suchSeite; end
function KBQuery_GetTotalArticleCount() return suchGesamt; end
function KBQuery_GetArticleHeaderData(index) return Kopfdaten(suchSeite, index); end

-- ---------------------------------------------------------------- Almanach-Seiten im Hilfe-Fenster
local function Entity(text)
	return (gsub(gsub(gsub(text, "&lt;", "<"), "&gt;", ">"), "&amp;", "&"));
end

-- Seite als Klartext für das Textfeld des Hilfe-Fensters (Verweise farbig, angeklickt wird im Almanach-Fenster)
local function Klartext(d)
	local QH = WDB_QuestHilfe;
	local zeilen = {};
	for _, b in ipairs(QH.Bloecke(QH.Ersetzen(d.seite.text or ""), d.v)) do
		if ( b[1] == "h2" ) then
			tinsert(zeilen, "");
			tinsert(zeilen, GOLD .. Entity(b[2]) .. "|r");
		elseif ( b[1] == "p" and not strfind(b[2], "Werte: Maus über den Link halten", 1, true) ) then
			tinsert(zeilen, Entity(b[2]));
		end
	end
	if ( #d.tipps > 0 ) then
		tinsert(zeilen, "");
		tinsert(zeilen, GOLD .. "Tipps|r");
		for _, t in ipairs(d.tipps) do
			local kopf = t.quelle == "ki" and "KI-Tipp" or t.autor;
			tinsert(zeilen, "   • " .. GRAU .. kopf .. ":|r " .. gsub(t.text, "[{}|]", ""));
		end
	end
	local text = gsub(table.concat(zeilen, "\n"), "^\n+", "");
	return text;
end

local knoepfe;
local function Knoepfe()
	if ( knoepfe or not KnowledgeBaseArticleScrollChildFrame ) then return knoepfe; end
	local kind = KnowledgeBaseArticleScrollChildFrame;
	local function Knopf(name, text, breite, tipp)
		local b = CreateFrame("Button", name, kind, "UIPanelButtonTemplate");
		b:SetSize(breite, 22);
		b:SetText(text);
		b:SetScript("OnEnter", function(self)
			GameTooltip:SetOwner(self, "ANCHOR_TOP");
			GameTooltip:SetText(text);
			GameTooltip:AddLine(tipp, 1, 1, 1, 1);
			GameTooltip:Show();
		end);
		b:SetScript("OnLeave", function() GameTooltip:Hide(); end);
		b:Hide();
		return b;
	end
	knoepfe = {
		almanach = Knopf("WDBHilfeAlmanach", "Im Almanach öffnen", 150,
			"Seite im Almanach-Fenster: Gegner, Gebiete, Quests und Gegenstände anklicken, Tipps lesen und schreiben."),
		karte = Knopf("WDBHilfeKarte", "Auf der Karte", 120,
			"Atlas: Fundorte, Questgeber, Eingänge und mehr als Markierungen auf der Weltkarte."),
		link = Knopf("WDBHilfeLink", "Link", 70, "Adresse der Seite auf der Website zum Kopieren."),
	};
	knoepfe.almanach:SetPoint("TOPLEFT", KnowledgeBaseArticleScrollChildFrameTitle, "BOTTOMLEFT", 0, -8);
	knoepfe.karte:SetPoint("LEFT", knoepfe.almanach, "RIGHT", 6, 0);
	knoepfe.link:SetPoint("LEFT", knoepfe.karte, "RIGHT", 6, 0);
	knoepfe.almanach:SetScript("OnClick", function()
		if ( almanachZiel ) then WDB_QuestHilfe.Seite(almanachZiel.typ, almanachZiel.id); end
	end);
	knoepfe.karte:SetScript("OnClick", function()
		local satz = almanachZiel and WDB_QuestHilfe.KarteFuer(almanachZiel.daten);
		if ( satz ) then WDB_Atlas.Zeigen(satz); end
	end);
	knoepfe.link:SetScript("OnClick", function()
		if ( almanachZiel ) then
			WDB_QuestHilfe.LinkZeigen(almanachZiel.typ, almanachZiel.id, almanachZiel.daten.seite.titel, almanachZiel.daten.wiki);
		end
	end);
	return knoepfe;
end

-- Textfeld unter die Knöpfe schieben (Almanach-Seite) bzw. an seinen Platz zurück (Artikel)
local function KnoepfeZeigen(ziel)
	local k = Knoepfe();
	if ( not k ) then return 0; end
	local text = KnowledgeBaseArticleScrollChildFrameText;
	text:ClearAllPoints();
	if ( not ziel ) then
		for _, b in pairs(k) do b:Hide(); end
		text:SetPoint("TOPLEFT", KnowledgeBaseArticleScrollChildFrameTitle, "BOTTOMLEFT", 0, -12);
		return 0;
	end
	k.almanach:Show();
	k.link:Show();
	k.karte:Show();
	if ( WDB_QuestHilfe.KarteFuer(ziel.daten) ) then k.karte:Enable(); else k.karte:Disable(); end
	text:SetPoint("TOPLEFT", k.almanach, "BOTTOMLEFT", 0, -12);
	return 34;
end

local function ArtikelZeigen(extra)
	Ausloesen("KNOWLEDGE_BASE_ARTICLE_LOAD_SUCCESS");
	if ( almanachZiel and KnowledgeBaseArticleScrollChildFrameArticleId ) then
		KnowledgeBaseArticleScrollChildFrameArticleId:SetText(GRAU .. "Aus dem Almanach – auch auf der Website: "
			.. WDB_QuestHilfe.WebLink(almanachZiel.typ, almanachZiel.id) .. "|r");
	end
	-- Das Scroll-Kind hat im XML eine feste Höhe; für lange Artikel anpassen.
	local kind = KnowledgeBaseArticleScrollChildFrame;
	local hoehe = KnowledgeBaseArticleScrollChildFrameTitle:GetHeight()
		+ KnowledgeBaseArticleScrollChildFrameText:GetHeight() + 40 + (extra or 0);
	kind:SetHeight(max(334, hoehe));
	KnowledgeBaseArticleScrollFrame:UpdateScrollChildRect();
end

local artikelNr = 0;
local function AlmanachArtikel(id)
	local typ = TYP_VON[floor(id / 10000000)];
	local QH = Almanach();
	if ( not typ or not QH ) then
		Ausloesen("KNOWLEDGE_BASE_ARTICLE_LOAD_FAILURE");
		return;
	end
	local pid = id - BASIS[typ];
	artikelNr = artikelNr + 1;
	local meineNr = artikelNr;
	KnowledgeBaseErrorFrame_SetErrorMessage("Seite wird aus dem Almanach geladen …");
	KnowledgeBaseFrame_ShowErrorFrame();
	QH.Abfrage(({ q = "Q", i = "I", n = "N", g = "G", m = "M" })[typ], pid, function(d)
		if ( meineNr ~= artikelNr ) then return; end
		if ( not d or not d.seite ) then
			KnowledgeBaseErrorFrame_SetErrorMessage((d and d.hinweise[1]) or KBASE_ERROR_LOAD_FAILURE);
			KnowledgeBaseFrame_ShowErrorFrame();
			return;
		end
		almanachZiel = { typ = typ, id = pid, daten = d };
		aktuellerArtikel = { id = id, titel = (QH.ART[typ] or "") .. ": " .. d.seite.titel, anzeigeText = Klartext(d) };
		ArtikelZeigen(KnoepfeZeigen(almanachZiel));
	end);
end

-- Artikel
function KBArticle_BeginLoading(id)
	artikelNr = artikelNr + 1;   -- eine noch laufende Almanach-Anfrage verwerfen
	almanachZiel = nil;
	if ( id >= 10000000 ) then
		AlmanachArtikel(id);
		return;
	end
	aktuellerArtikel = artikelNachId[id];
	if ( id == SUCHE_ID and WDB_QuestHilfe ) then
		WDB_QuestHilfe.Suche(letzteSuche, nil, letzteTypen);
		aktuellerArtikel = { id = SUCHE_ID, titel = "Suche im Almanach",
			anzeigeText = "Die Treffer zu „" .. letzteSuche .. "“ stehen im Fenster „Almanach“.\n\n"
				.. "Dort kannst du Gebiete, Gegner, Quests und Gegenstände anklicken, mit der Maus darüberfahren und Tipps lesen oder ergänzen.\n\n"
				.. "Tipp: Jeder Almanach-Treffer hier in der Liste öffnet seine Seite auch direkt in diesem Fenster." };
	end
	if ( not aktuellerArtikel ) then
		Ausloesen("KNOWLEDGE_BASE_ARTICLE_LOAD_FAILURE");
		return;
	end
	if ( id ~= SUCHE_ID and not gemeldet[id] ) then
		gemeldet[id] = true;
		Melden("V " .. id);
	end
	KnoepfeZeigen(nil);
	ArtikelZeigen();
end

function KBArticle_IsLoaded() return aktuellerArtikel ~= nil; end

function KBArticle_GetData()
	local a = aktuellerArtikel;
	if ( a ) then
		return a.id, a.titel, "", a.anzeigeText, a.stichworte or "", 0, a.oft;
	end
end

-- System
function KBSystem_GetMOTD() return daten.motd; end
function KBSystem_GetServerNotice() return daten.hinweis; end
function KBSystem_GetServerStatus() return nil; end

-- Antworten des Servers einsammeln
local empfaenger = CreateFrame("Frame");
empfaenger:RegisterEvent("CHAT_MSG_ADDON");
empfaenger:SetScript("OnEvent", function(self, event, prefix, nachricht, kanal, absender)
	if ( prefix ~= PREFIX or not wartet ) then
		return;
	end
	local nr, stueck, anzahl, inhalt = strmatch(nachricht, "^(%d+) (%d+) (%d+) ?(.*)$");
	if ( tonumber(nr) ~= anfrageNr ) then
		return;
	end
	stuecke[tonumber(stueck)] = inhalt;
	anzahl = tonumber(anzahl);
	for i = 1, anzahl do
		if ( not stuecke[i] ) then
			warteZeit = 0; -- Daten kommen noch, Zeitlimit neu starten
			return;
		end
	end
	wartet = false;
	Uebernehmen(table.concat(stuecke, "", 1, anzahl));
	SetupFertig(wartendeSeite[1], wartendeSeite[2]);
end);
empfaenger:SetScript("OnUpdate", function(self, vergangen)
	if ( not wartet ) then
		return;
	end
	warteZeit = warteZeit + vergangen;
	if ( warteZeit < ZEITLIMIT ) then
		return;
	end
	wartet = false;
	if ( geladen ) then
		-- Server antwortet nicht mehr: mit dem letzten Stand weitermachen
		SetupFertig(wartendeSeite[1], wartendeSeite[2]);
	else
		Ausloesen("KNOWLEDGE_BASE_SETUP_LOAD_FAILURE");
	end
end);

-- Die echten Ladefehler des Clients ignorieren, sie kommen vom toten Blizzard-Dienst.
-- Unsere eigenen Fehler lösen wir direkt über den OnEvent-Handler aus.
if ( KnowledgeBaseFrame ) then
	KnowledgeBaseFrame:UnregisterEvent("KNOWLEDGE_BASE_SETUP_LOAD_FAILURE");
	KnowledgeBaseFrame:UnregisterEvent("KNOWLEDGE_BASE_QUERY_LOAD_FAILURE");
	KnowledgeBaseFrame:UnregisterEvent("KNOWLEDGE_BASE_ARTICLE_LOAD_FAILURE");
end
