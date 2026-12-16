-- SWPetBattle – Haustierbuch: Sammlung, Team und Fähigkeiten (/haustiere).

local GPB = GPB
local W = GPB.W

local J = W.Window("SWPetBattleJournal", 580, 440, "Haustierbuch")
J:SetPoint("CENTER", -120, 40)
GPB.Journal = J

local ROWS, ROW_H = 10, 30
local selected

-- ---- Team ----------------------------------------------------------------------------------

local teamLabel = W.Text(J, "GameFontNormal")
teamLabel:SetPoint("TOPLEFT", 20, -44)
teamLabel:SetText("Team")
local teamButtons = {}
for i = 1, 3 do
	local b = W.IconButton(J, 38)
	b:SetPoint("TOPLEFT", 20 + (i - 1) * 48, -62)
	b.corner:SetText(tostring(i))
	b.slot = i
	b:RegisterForClicks("LeftButtonUp", "RightButtonUp")
	b:SetScript("OnClick", function(self, button)
		if button == "RightButton" then
			GPB.SetTeam(self.slot, 0)
		elseif selected then
			GPB.SetTeam(self.slot, selected)
		elseif GPB.team[self.slot] and GPB.team[self.slot] > 0 then
			selected = GPB.team[self.slot]
			J.Refresh()
		end
	end)
	teamButtons[i] = b
end
local teamHint = W.Text(J, "GameFontHighlightSmall")
teamHint:SetPoint("TOPLEFT", 20, -106)
teamHint:SetWidth(220)
teamHint:SetText("Haustier wählen, dann auf einen Platz klicken. Rechtsklick leert den Platz.")

-- ---- Liste ---------------------------------------------------------------------------------

local listBox = W.Box(J, 230, ROWS * ROW_H + 12)
listBox:SetPoint("TOPLEFT", 16, -132)
local scroll = CreateFrame("ScrollFrame", "SWPetBattleJournalScroll", listBox, "FauxScrollFrameTemplate")
scroll:SetPoint("TOPLEFT", 4, -6)
scroll:SetPoint("BOTTOMRIGHT", -26, 6)

local rows = {}
for i = 1, ROWS do
	local r = CreateFrame("Button", nil, listBox)
	r:SetSize(200, ROW_H - 2)
	r:SetPoint("TOPLEFT", 6, -6 - (i - 1) * ROW_H)
	r:SetHighlightTexture("Interface\\QuestFrame\\UI-QuestTitleHighlight", "ADD")
	r.sel = r:CreateTexture(nil, "BACKGROUND")
	r.sel:SetAllPoints()
	r.sel:SetTexture(0.3, 0.5, 1, 0.25)
	r.icon = r:CreateTexture(nil, "ARTWORK")
	r.icon:SetSize(24, 24)
	r.icon:SetPoint("LEFT", 2, 0)
	r.name = W.Text(r, "GameFontHighlightSmall")
	r.name:SetPoint("TOPLEFT", r.icon, "TOPRIGHT", 6, -1)
	r.name:SetWidth(160)
	r.sub = W.Text(r, "GameFontDisableSmall")
	r.sub:SetPoint("TOPLEFT", r.name, "BOTTOMLEFT", 0, -1)
	r:SetScript("OnClick", function(self)
		selected = self.petId
		J.Refresh()
	end)
	rows[i] = r
end

-- ---- Details -------------------------------------------------------------------------------

local detail = W.Box(J, 300, 360)
detail:SetPoint("TOPRIGHT", -16, -44)
local dIcon = detail:CreateTexture(nil, "ARTWORK")
dIcon:SetSize(48, 48)
dIcon:SetPoint("TOPLEFT", 12, -12)
local dName = W.Text(detail, "GameFontNormalLarge")
dName:SetPoint("TOPLEFT", dIcon, "TOPRIGHT", 10, -2)
dName:SetWidth(220)
local dInfo = W.Text(detail, "GameFontHighlight")
dInfo:SetPoint("TOPLEFT", dName, "BOTTOMLEFT", 0, -4)
local dXp = W.Bar(detail, 270, 14, 0.6, 0.3, 0.9)
dXp:SetPoint("TOPLEFT", 14, -72)
local dStats = W.Text(detail, "GameFontHighlight")
dStats:SetPoint("TOPLEFT", dXp, "BOTTOMLEFT", 0, -8)
dStats:SetWidth(272)
local dPassive = W.Text(detail, "GameFontHighlightSmall")
dPassive:SetPoint("TOPLEFT", dStats, "BOTTOMLEFT", 0, -6)
dPassive:SetWidth(272)

local abilityLabel = W.Text(detail, "GameFontNormal")
abilityLabel:SetPoint("TOPLEFT", 14, -170)
abilityLabel:SetText("Fähigkeiten (je Platz eine wählen)")
local abilityButtons = {}
for slot = 1, 3 do
	for variant = 0, 1 do
		local idx = slot + variant * 3 -- Reihenfolge wie auf dem Server: 1a 2a 3a 1b 2b 3b
		local b = W.IconButton(detail, 36)
		b:SetPoint("TOPLEFT", 14 + (slot - 1) * 96 + variant * 42, -192)
		b.slot, b.variant, b.idx = slot, variant, idx
		b:SetScript("OnClick", function(self)
			local p = selected and GPB.pets[selected]
			if not p or p.level < GPB.UNLOCK[self.idx] then return end
			local bits = p.choice or 0
			local mask = 2 ^ (self.slot - 1)
			local has = math.floor(bits / mask) % 2 == 1
			if self.variant == 1 and not has then bits = bits + mask
			elseif self.variant == 0 and has then bits = bits - mask end
			GPB.SetChoice(p.id, bits)
		end)
		abilityButtons[idx] = b
	end
end
local slotLabels = {}
for slot = 1, 3 do
	local t = W.Text(detail, "GameFontDisableSmall", "CENTER")
	t:SetPoint("TOPLEFT", 14 + (slot - 1) * 96, -232)
	t:SetWidth(78)
	t:SetText("Platz " .. slot)
	slotLabels[slot] = t
end

local addLabel = W.Text(detail, "GameFontNormal")
addLabel:SetPoint("TOPLEFT", 14, -262)
addLabel:SetText("Ins Team:")
for i = 1, 3 do
	local b = CreateFrame("Button", nil, detail, "UIPanelButtonTemplate")
	b:SetSize(70, 22)
	b:SetPoint("TOPLEFT", 14 + (i - 1) * 76, -282)
	b:SetText("Platz " .. i)
	b:SetScript("OnClick", function() if selected then GPB.SetTeam(i, selected) end end)
end
local empty = W.Text(detail, "GameFontHighlight", "CENTER")
empty:SetPoint("CENTER")
empty:SetWidth(260)

local countText = W.Text(J, "GameFontHighlightSmall")
countText:SetPoint("BOTTOMLEFT", 20, 18)

-- ---- Aktualisieren -------------------------------------------------------------------------

local function PetName(p)
	return "|c" .. GPB.QualityColor(p.quality) .. p.name .. "|r"
end

local function AbilityTooltip(id, p, idx)
	return function(tt)
		local a = GPB.defs.abilities[id]
		if not a then tt:AddLine("?") return end
		tt:AddLine(a.name, 1, 1, 1)
		tt:AddLine(GPB.FamilyName(a.family) .. (a.cooldown > 0 and string.format("   Abklingzeit: %d Runden", a.cooldown) or ""))
		tt:AddLine(GPB.AbilityText(id, p.power), 1, 0.82, 0, true)
		if p.level < GPB.UNLOCK[idx] then
			tt:AddLine(string.format("Ab Stufe %d", GPB.UNLOCK[idx]), 1, 0.3, 0.3)
		end
	end
end

function J.Refresh()
	local order = GPB.petOrder or {}
	countText:SetText(string.format("%d Kampfhaustiere", #order))
	FauxScrollFrame_Update(scroll, #order, ROWS, ROW_H)
	local offset = FauxScrollFrame_GetOffset(scroll)
	for i = 1, ROWS do
		local r = rows[i]
		local p = GPB.pets[order[i + offset]]
		if p then
			r.petId = p.id
			r.icon:SetTexture(GPB.SpellIcon(p.spell))
			local inTeam = (GPB.team[1] == p.id or GPB.team[2] == p.id or GPB.team[3] == p.id)
			r.name:SetText((inTeam and "|cffffd100•|r " or "") .. PetName(p))
			r.sub:SetText(string.format("Stufe %d  %s", p.level, GPB.FamilyName(p.family)))
			r.sel:SetShown(p.id == selected)
			r:Show()
		else
			r:Hide()
		end
	end

	for i = 1, 3 do
		local b = teamButtons[i]
		local p = GPB.pets[GPB.team[i] or 0]
		if p then
			b.icon:SetTexture(GPB.SpellIcon(p.spell))
			b.tooltip = function(tt)
				tt:AddLine(PetName(p))
				tt:AddLine(string.format("Stufe %d %s", p.level, GPB.FamilyName(p.family)))
				tt:AddLine("Rechtsklick: Platz leeren", 0.7, 0.7, 0.7)
			end
		else
			b.icon:SetTexture("Interface\\PaperDoll\\UI-Backpack-EmptySlot")
			b.tooltip = function(tt) tt:AddLine("Leerer Platz") end
		end
	end

	local p = selected and GPB.pets[selected]
	local show = p ~= nil
	for _, region in ipairs({ dIcon, dName, dInfo, dXp, dStats, dPassive, abilityLabel, addLabel }) do
		region:SetShown(show)
	end
	for _, b in pairs(abilityButtons) do b:SetShown(show) end
	for _, t in ipairs(slotLabels) do t:SetShown(show) end
	if not show then
		empty:SetText(#order == 0 and "Du hast noch keine Kampfhaustiere.\n\nLerne ein Haustier (Haustier-Gegenstand benutzen) – es kann dann sofort kämpfen. Haustiertrainer findest du in Goldhain, Klingenhügel, Sturmwind und Orgrimmar."
			or "Wähle links ein Haustier.")
		return
	end
	empty:SetText("")
	dIcon:SetTexture(GPB.SpellIcon(p.spell))
	dName:SetText(PetName(p))
	local q = GPB.QUALITY[p.quality] or GPB.QUALITY[1]
	dInfo:SetText(string.format("Stufe %d  %s  ·  %s", p.level, GPB.FamilyName(p.family), q[1]))
	if p.xpNext > 0 then
		dXp:Set(p.xp, p.xpNext)
		dXp.text:SetText(string.format("EP %d / %d", p.xp, p.xpNext))
	else
		dXp:Set(1, 1)
		dXp.text:SetText("Höchststufe")
	end
	dXp:SetStatusBarColor(0.6, 0.3, 0.9)
	dStats:SetText(string.format("Gesundheit %d   Kraft %d   Tempo %d\nZucht: %s", p.health, p.power, p.speed, p.breed or "?"))
	local fam = GPB.defs.families[p.family]
	dPassive:SetText(fam and ("|cffbbbbbbPassiv: " .. (fam.passive or "") .. "|r") or "")

	for idx = 1, 6 do
		local b = abilityButtons[idx]
		local id = p.abilities[idx] or 0
		if id > 0 then
			b.icon:SetTexture(GPB.AbilityIcon(id))
			local unlocked = p.level >= GPB.UNLOCK[idx]
			local mask = 2 ^ (b.slot - 1)
			local chosenB = math.floor((p.choice or 0) / mask) % 2 == 1
			local chosen = (b.variant == 1) == chosenB
			b:SetUsable(unlocked, nil)
			b.border:SetShown(unlocked and chosen)
			b.tooltip = AbilityTooltip(id, p, idx)
			b:Show()
		else
			b:Hide()
		end
	end
end

scroll:SetScript("OnVerticalScroll", function(self, offset)
	FauxScrollFrame_OnVerticalScroll(self, offset, ROW_H, J.Refresh)
end)

J:SetScript("OnShow", function()
	GPB.Send("J")
	J.Refresh()
end)

GPB.On("JOURNAL", function() if J:IsShown() then J.Refresh() end end)
GPB.On("DEFS", function() if J:IsShown() then J.Refresh() end end)
GPB.On("TOGGLE_JOURNAL", function()
	if J:IsShown() then J:Hide() else J:Show() end
end)
GPB.On("CONNECTED", function()
	if not GPB.greeted then
		GPB.greeted = true
		GPB.Print("bereit – /haustiere öffnet dein Haustierbuch.")
	end
end)
