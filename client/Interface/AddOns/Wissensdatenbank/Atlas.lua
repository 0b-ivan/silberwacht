-- Atlas im Spiel: zeigt die Kartenpunkte einer Almanach-Seite (Fundorte, Questgeber, Eingänge, Händler …)
-- als Markierungen auf der Weltkarte – dieselben Punkte wie der Azeroth-Atlas auf der Website (/wissen/?atlas).
-- Punkte kommen in Prozent der Zonenkarte vom Server (Spalte `links` aus tools/wdb_seiten.py), Gebiet = AreaTable-ID.
--   WDB_Atlas.Zeigen({ titel = "…", area = 130, punkte = { { area, art, x, y, beschriftung, npc }, … } })
--   WDB_Atlas.Gebiet(areaId)   nur die Gebietskarte öffnen

WDB_Atlas = WDB_Atlas or {};
local A = WDB_Atlas;

-- AreaTable-ID → Kartendatei (GetMapInfo), aus WorldMapArea.dbc des Servers erzeugt
local ZONEN = {
	[1]="DunMorogh", [3]="Badlands", [4]="BlastedLands", [8]="SwampOfSorrows", [10]="Duskwood",
	[11]="Wetlands", [12]="Elwynn", [14]="Durotar", [15]="Dustwallow", [16]="Aszhara",
	[17]="Barrens", [28]="WesternPlaguelands", [33]="Stranglethorn", [36]="Alterac", [38]="LochModan",
	[40]="Westfall", [41]="DeadwindPass", [44]="Redridge", [45]="Arathi", [46]="BurningSteppes",
	[47]="Hinterlands", [51]="SearingGorge", [65]="Dragonblight", [66]="ZulDrak", [67]="TheStormPeaks",
	[85]="Tirisfal", [130]="Silverpine", [139]="EasternPlaguelands", [141]="Teldrassil", [148]="Darkshore",
	[206]="UtgardeKeep", [210]="IcecrownGlacier", [215]="Mulgore", [267]="Hilsbrad", [331]="Ashenvale",
	[357]="Feralas", [361]="Felwood", [394]="GrizzlyHills", [400]="ThousandNeedles", [405]="Desolace",
	[406]="StonetalonMountains", [440]="Tanaris", [490]="UngoroCrater", [493]="Moonglade", [495]="HowlingFjord",
	[618]="Winterspring", [1196]="UtgardePinnacle", [1377]="Silithus", [1497]="Undercity", [1519]="Stormwind",
	[1537]="Ironforge", [1637]="Ogrimmar", [1638]="ThunderBluff", [1657]="Darnassis", [2597]="AlteracValley",
	[2817]="CrystalsongForest", [3277]="WarsongGulch", [3358]="ArathiBasin", [3430]="EversongWoods", [3433]="Ghostlands",
	[3456]="Naxxramas", [3483]="Hellfire", [3487]="SilvermoonCity", [3518]="Nagrand", [3519]="TerokkarForest",
	[3520]="ShadowmoonValley", [3521]="Zangarmarsh", [3522]="BladesEdgeMountains", [3523]="Netherstorm", [3524]="AzuremystIsle",
	[3525]="BloodmystIsle", [3537]="BoreanTundra", [3557]="TheExodar", [3703]="ShattrathCity", [3711]="SholazarBasin",
	[3820]="NetherstormArena", [4080]="Sunwell", [4100]="CoTStratholme", [4196]="DrakTharonKeep", [4197]="LakeWintergrasp",
	[4228]="Nexus80", [4264]="Ulduar77", [4265]="TheNexus", [4272]="HallsofLightning", [4273]="Ulduar",
	[4277]="AzjolNerub", [4298]="ScarletEnclave", [4384]="StrandoftheAncients", [4395]="Dalaran", [4415]="VioletHold",
	[4416]="Gundrak", [4493]="TheObsidianSanctum", [4494]="Ahnkahet", [4500]="TheEyeofEternity", [4603]="VaultofArchavon",
	[4710]="IsleofConquest", [4722]="TheArgentColiseum", [4723]="TheArgentColiseum", [4742]="HrothgarsLanding", [4809]="TheForgeofSouls",
	[4812]="IcecrownCitadel", [4813]="PitofSaron", [4820]="HallsofReflection", [4987]="TheRubySanctum",
};
A.ZONEN = ZONEN;

local EBENE = {
	start      = { "Annahme",            "Interface\\GossipFrame\\AvailableQuestIcon", 16 },
	questgeber = { "Questgeber",         "Interface\\GossipFrame\\AvailableQuestIcon", 16 },
	ende       = { "Abgabe",             "Interface\\GossipFrame\\ActiveQuestIcon", 16 },
	ziel       = { "Questziel",          "Interface\\TargetingFrame\\UI-RaidTargetingIcon_7", 14 },
	eingang    = { "Eingang",            "Interface\\TargetingFrame\\UI-RaidTargetingIcon_3", 18 },
	selten     = { "Boss, Elite, Selten", "Interface\\TargetingFrame\\UI-RaidTargetingIcon_8", 14 },
	spawn      = { "Fundort",            "Interface\\TargetingFrame\\UI-RaidTargetingIcon_2", 12 },
	drop       = { "Beute von",          "Interface\\TargetingFrame\\UI-RaidTargetingIcon_6", 12 },
	objekt     = { "Objekt",             "Interface\\TargetingFrame\\UI-RaidTargetingIcon_3", 12 },
	haendler   = { "Händler",            "Interface\\GossipFrame\\VendorGossipIcon", 14 },
	lehrer     = { "Lehrer",             "Interface\\GossipFrame\\TrainerGossipIcon", 14 },
	flug       = { "Flugmeister",        "Interface\\GossipFrame\\TaxiGossipIcon", 14 },
	gastwirt   = { "Gasthaus",           "Interface\\GossipFrame\\BinderGossipIcon", 14 },
	bank       = { "Bank",               "Interface\\GossipFrame\\BankerGossipIcon", 14 },
	reparatur  = { "Reparatur",          "Interface\\Icons\\Trade_BlackSmithing", 14 },
	auktion    = { "Auktionshaus",       "Interface\\Icons\\INV_Misc_Coin_02", 14 },
	stall      = { "Stallmeister",       "Interface\\Icons\\Ability_Hunter_BeastTaming", 14 },
	kraeuter   = { "Kräuter",            "Interface\\Icons\\Trade_Herbalism", 12 },
	erz        = { "Erzvorkommen",       "Interface\\Icons\\Trade_Mining", 12 },
	markierung = { "Ort",                "Interface\\TargetingFrame\\UI-RaidTargetingIcon_1", 18 },
};
A.EBENE = EBENE;

local aktiv;            -- angezeigter Satz { titel, area, punkte }
local index, namen;     -- Kartendatei → { Kontinent, Zone } bzw. deutscher Zonenname
local baut = false;

local function Index()
	if ( index ) then return index; end
	index, namen = {}, {};
	baut = true;
	for c = 1, select("#", GetMapContinents()) do
		local zonen = { GetMapZones(c) };
		SetMapZoom(c);
		local datei = GetMapInfo();
		if ( datei ) then index[datei] = { c }; end
		for z = 1, #zonen do
			SetMapZoom(c, z);
			datei = GetMapInfo();
			if ( datei ) then
				index[datei] = { c, z };
				namen[datei] = zonen[z];
			end
		end
	end
	baut = false;
	return index;
end

function A.GebietName(area)
	Index();
	return namen[ZONEN[area or 0] or ""];
end

function A.HatKarte(area)
	return ZONEN[area or 0] ~= nil;
end

-- ---------------------------------------------------------------- Markierungen
local pins = {};
local banner = WorldMapButton:CreateFontString(nil, "OVERLAY", "GameFontNormal");
banner:SetPoint("TOP", WorldMapButton, "TOP", 0, -8);
banner:SetJustifyH("CENTER");
banner:Hide();

local function PinEnter(self)
	local e = EBENE[self.art] or EBENE.markierung;
	GameTooltip:SetOwner(self, "ANCHOR_RIGHT");
	GameTooltip:SetText(self.beschriftung ~= "" and self.beschriftung or e[1], 1, 1, 1);
	GameTooltip:AddLine(e[1] .. "  |cff9d9d9d" .. gsub(format("%.1f / %.1f", self.x, self.y), "%.", ",") .. "|r", 1, 0.82, 0);
	if ( aktiv and aktiv.titel ) then GameTooltip:AddLine("Almanach: " .. aktiv.titel, 0.6, 0.6, 0.6); end
	if ( (self.npc or 0) > 0 ) then GameTooltip:AddLine("Klicken: Seite im Almanach öffnen", 0.4, 0.8, 1); end
	GameTooltip:Show();
end

local function PinClick(self)
	if ( (self.npc or 0) > 0 and WDB_QuestHilfe and WDB_QuestHilfe.Seite ) then
		WDB_QuestHilfe.Seite("n", self.npc);
	end
end

local function Pin(i)
	local p = pins[i];
	if ( p ) then return p; end
	p = CreateFrame("Button", nil, WorldMapButton);
	p.icon = p:CreateTexture(nil, "OVERLAY");
	p.icon:SetAllPoints();
	p:SetScript("OnEnter", PinEnter);
	p:SetScript("OnLeave", function() GameTooltip:Hide(); end);
	p:SetScript("OnClick", PinClick);
	pins[i] = p;
	return p;
end

local function Leeren()
	for _, p in ipairs(pins) do p:Hide(); end
	banner:Hide();
end

function A.Aktualisieren()
	if ( baut ) then return; end
	Leeren();
	if ( not aktiv or not WorldMapFrame:IsShown() ) then return; end
	local datei = GetMapInfo();
	local breite, hoehe = WorldMapButton:GetWidth(), WorldMapButton:GetHeight();
	local ebene = WorldMapButton:GetFrameLevel() + 7;
	local n, anderswo, gesehen = 0, {}, {};
	for _, pt in ipairs(aktiv.punkte) do
		if ( ZONEN[pt[1]] == datei ) then
			n = n + 1;
			local e = EBENE[pt[2]] or EBENE.markierung;
			local p = Pin(n);
			p.art, p.x, p.y, p.beschriftung, p.npc = pt[2], pt[3], pt[4], pt[5] or "", pt[6];
			p.icon:SetTexture(e[2]);
			p:SetWidth(e[3]);
			p:SetHeight(e[3]);
			p:SetFrameLevel(ebene + (pt[2] == "markierung" and 2 or 0));
			p:ClearAllPoints();
			p:SetPoint("CENTER", WorldMapButton, "TOPLEFT", pt[3] / 100 * breite, -pt[4] / 100 * hoehe);
			p:Show();
		elseif ( ZONEN[pt[1]] and not gesehen[pt[1]] ) then
			gesehen[pt[1]] = true;
			tinsert(anderswo, A.GebietName(pt[1]) or "?");
		end
	end
	local text = "|cffffd100Almanach:|r " .. (aktiv.titel or "");
	if ( n > 0 ) then
		text = text .. "  |cffffffff– " .. n .. (n == 1 and " Punkt" or " Punkte") .. " auf dieser Karte|r";
	end
	if ( #anderswo > 0 ) then
		text = text .. "\n|cff9d9d9dAuch in: " .. table.concat(anderswo, ", ") .. "|r";
	end
	banner:SetText(text);
	banner:Show();
end

-- Satz anzeigen: Weltkarte öffnen und auf das wichtigste Gebiet stellen
function A.Zeigen(satz)
	if ( not satz ) then return; end
	satz.punkte = satz.punkte or {};
	local ziel = satz.area;
	if ( not ZONEN[ziel or 0] ) then
		ziel = nil;
		for _, pt in ipairs(satz.punkte) do
			if ( ZONEN[pt[1]] ) then ziel = pt[1]; break; end
		end
	end
	if ( not ziel ) then
		DEFAULT_CHAT_FRAME:AddMessage("|cffffd100Atlas:|r Für diese Seite gibt es keine Karte im Spiel (Instanzen haben keine Weltkarte).");
		return;
	end
	aktiv = satz;
	if ( not WorldMapFrame:IsShown() ) then
		ShowUIPanel(WorldMapFrame);
	end
	local wo = Index()[ZONEN[ziel]];
	if ( wo ) then
		SetMapZoom(wo[1], wo[2]);
	end
	A.Aktualisieren();
end

function A.Gebiet(area, titel)
	A.Zeigen({ titel = titel or A.GebietName(area), area = area, punkte = {} });
end

local f = CreateFrame("Frame");
f:RegisterEvent("WORLD_MAP_UPDATE");
f:SetScript("OnEvent", A.Aktualisieren);
WorldMapFrame:HookScript("OnHide", function()
	aktiv = nil;
	Leeren();
end);
