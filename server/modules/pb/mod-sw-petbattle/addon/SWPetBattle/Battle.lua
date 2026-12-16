-- SWPetBattle – Kampffenster.

local GPB = GPB
local W = GPB.W
local EV, HIT, ACT = GPB.EV, GPB.HIT, GPB.ACT

local F = W.Window("SWPetBattleFrame", 620, 330, "Haustierkampf")
F:SetPoint("TOP", UIParent, "TOP", 0, -90)
GPB.BattleFrame = F

-- ---- Seiten (0 = eigenes Team links, 1 = Gegner rechts) ------------------------------------

local sides = {}

local function BuildSide(side)
	local s = {}
	local box = W.Box(F, 230, 118)
	if side == 0 then box:SetPoint("TOPLEFT", 16, -40) else box:SetPoint("TOPRIGHT", -16, -40) end
	s.box = box

	s.icon = box:CreateTexture(nil, "ARTWORK")
	s.icon:SetSize(46, 46)
	s.name = W.Text(box, "GameFontNormal")
	s.info = W.Text(box, "GameFontHighlightSmall")
	s.hp = W.Bar(box, 150, 16)
	if side == 0 then
		s.icon:SetPoint("TOPLEFT", 10, -10)
		s.name:SetPoint("TOPLEFT", s.icon, "TOPRIGHT", 8, -2)
		s.info:SetPoint("TOPLEFT", s.name, "BOTTOMLEFT", 0, -3)
		s.hp:SetPoint("TOPLEFT", s.icon, "BOTTOMLEFT", 0, -6)
	else
		s.icon:SetPoint("TOPRIGHT", -10, -10)
		s.name:SetPoint("TOPRIGHT", s.icon, "TOPLEFT", -8, -2)
		s.name:SetJustifyH("RIGHT")
		s.info:SetPoint("TOPRIGHT", s.name, "BOTTOMRIGHT", 0, -3)
		s.info:SetJustifyH("RIGHT")
		s.hp:SetPoint("TOPRIGHT", s.icon, "BOTTOMRIGHT", 0, -6)
	end
	s.speed = W.Text(box, "GameFontHighlightSmall")
	if side == 0 then s.speed:SetPoint("LEFT", s.hp, "RIGHT", 6, 0) else s.speed:SetPoint("RIGHT", s.hp, "LEFT", -6, 0) end

	s.auras = {}
	for i = 1, 6 do
		local a = W.IconButton(box, 20)
		if side == 0 then
			a:SetPoint("TOPLEFT", s.hp, "BOTTOMLEFT", (i - 1) * 23, -6)
		else
			a:SetPoint("TOPRIGHT", s.hp, "BOTTOMRIGHT", -(i - 1) * 23, -6)
		end
		a:Hide()
		s.auras[i] = a
	end

	s.floater = W.Floater(box)

	-- Team (3 kleine Symbole unter dem Kasten)
	s.team = {}
	for i = 0, 2 do
		local b = W.IconButton(F, 32)
		if side == 0 then
			b:SetPoint("TOPLEFT", box, "BOTTOMLEFT", 6 + i * 74, -6)
		else
			b:SetPoint("TOPRIGHT", box, "BOTTOMRIGHT", -6 - i * 74, -6)
		end
		b.bar = W.Bar(F, 36, 6)
		b.bar.text:Hide()
		b.bar:SetPoint("LEFT", b, "RIGHT", 3, 0)
		b.slot = i
		if side == 0 then
			b:SetScript("OnClick", function(self)
				local bt = GPB.battle
				if not bt or bt.waiting or bt.finished then return end
				if (bt.mode == 0 or bt.mode == 1) and self.canSwap then
					GPB.Act(ACT.SWAP, self.slot)
				end
			end)
		end
		s.team[i] = b
	end
	sides[side] = s
end
BuildSide(0)
BuildSide(1)

-- ---- Mitte ---------------------------------------------------------------------------------

local round = W.Text(F, "GameFontNormalLarge", "CENTER")
round:SetPoint("TOP", 0, -48)
local timer = W.Text(F, "GameFontHighlight", "CENTER")
timer:SetPoint("TOP", round, "BOTTOM", 0, -6)
local status = W.Text(F, "GameFontHighlightSmall", "CENTER")
status:SetPoint("TOP", timer, "BOTTOM", 0, -6)
status:SetWidth(120)
local weather = W.IconButton(F, 28)
weather:SetPoint("TOP", status, "BOTTOM", 0, -8)
weather:Hide()
local weatherText = W.Text(F, "GameFontHighlightSmall", "CENTER")
weatherText:SetPoint("TOP", weather, "BOTTOM", 0, -2)

-- ---- Aktionen ------------------------------------------------------------------------------

local abilityButtons = {}
for i = 1, 3 do
	local b = W.IconButton(F, 44)
	b:SetPoint("TOPLEFT", F, "TOPLEFT", 150 + (i - 1) * 54, -205)
	b.corner:SetText(tostring(i))
	b.index = i
	b:SetScript("OnClick", function(self)
		local bt = GPB.battle
		if not bt or bt.waiting or bt.finished or bt.mode ~= 0 or not self.usable then return end
		GPB.Act(ACT.ABILITY, self.index - 1)
	end)
	abilityButtons[i] = b
end

local function TextButton(label, width, onClick)
	local b = CreateFrame("Button", nil, F, "UIPanelButtonTemplate")
	b:SetSize(width, 24)
	b:SetText(label)
	b:SetScript("OnClick", onClick)
	return b
end
local passButton = TextButton("Passen", 90, function() GPB.Act(ACT.PASS, 0) end)
passButton:SetPoint("TOPLEFT", F, "TOPLEFT", 330, -205)
local forfeitButton = TextButton("Aufgeben", 90, function()
	StaticPopup_Show("SWPETBATTLE_FORFEIT")
end)
forfeitButton:SetPoint("TOPLEFT", passButton, "BOTTOMLEFT", 0, -4)
local hint = W.Text(F, "GameFontHighlightSmall", "LEFT")
hint:SetPoint("TOPLEFT", passButton, "TOPRIGHT", 10, -2)
hint:SetWidth(150)
hint:SetText("Wechseln: klicke unten links auf ein Haustier.")

StaticPopupDialogs["SWPETBATTLE_FORFEIT"] = {
	text = "Den Haustierkampf wirklich aufgeben?",
	button1 = YES, button2 = NO, timeout = 0, whileDead = true, hideOnEscape = true,
	OnAccept = function() GPB.Act(ACT.FORFEIT, 0) end,
}

-- ---- Protokoll -----------------------------------------------------------------------------

local log = CreateFrame("ScrollingMessageFrame", nil, F)
log:SetPoint("BOTTOMLEFT", 16, 14)
log:SetPoint("BOTTOMRIGHT", -16, 14)
log:SetHeight(50)
log:SetFontObject(GameFontHighlightSmall)
log:SetJustifyH("LEFT")
log:SetMaxLines(200)
log:SetFading(false)
log:EnableMouseWheel(true)
log:SetScript("OnMouseWheel", function(self, d) if d > 0 then self:ScrollUp() else self:ScrollDown() end end)

-- ---- Ergebnis ------------------------------------------------------------------------------

local result = W.Box(F, 360, 150)
result:SetPoint("CENTER", 0, 10)
result:SetFrameLevel(F:GetFrameLevel() + 20)
result:SetBackdropColor(0, 0, 0, 0.96)
result.title = W.Text(result, "GameFontNormalHuge", "CENTER")
result.title:SetPoint("TOP", 0, -14)
result.body = W.Text(result, "GameFontHighlight", "CENTER")
result.body:SetPoint("TOP", result.title, "BOTTOM", 0, -10)
result.body:SetWidth(330)
local resultClose = CreateFrame("Button", nil, result, "UIPanelButtonTemplate")
resultClose:SetSize(100, 24)
resultClose:SetPoint("BOTTOM", 0, 12)
resultClose:SetText("Schließen")
resultClose:SetScript("OnClick", function()
	result:Hide()
	F:Hide()
	GPB.battle = nil
end)
result:Hide()

-- ---- Anzeige -------------------------------------------------------------------------------

local function PetOf(side, slot)
	local b = GPB.battle
	return b and b.pets[side] and b.pets[side][slot]
end

local function AuraTooltip(id, left, stacks)
	return function(tt)
		local a = GPB.defs.auras[id]
		tt:AddLine(a and a.name or "?", 1, 1, 1)
		if a and a.desc and a.desc ~= "" then tt:AddLine(a.desc, nil, nil, nil, true) end
		if left and left > 0 then tt:AddLine(string.format("Noch %d Runde(n)", left), 0.7, 0.7, 0.7) end
		if stacks and stacks > 1 then tt:AddLine(string.format("%d-mal gestapelt", stacks), 0.7, 0.7, 0.7) end
	end
end

local function AbilityTooltip(abilityId, pet, cooldown)
	return function(tt)
		local a = GPB.defs.abilities[abilityId]
		if not a then tt:AddLine("?") return end
		tt:AddLine(a.name, 1, 1, 1)
		tt:AddLine(GPB.FamilyName(a.family) .. (a.cooldown > 0 and string.format("   Abklingzeit: %d Runden", a.cooldown) or ""))
		tt:AddLine(GPB.AbilityText(abilityId, pet and pet.power or 0), 1, 0.82, 0, true)
		if cooldown and cooldown > 0 then tt:AddLine(string.format("Bereit in %d Runde(n)", cooldown), 1, 0.3, 0.3) end
		local enemy = PetOf(1, GPB.battle and GPB.battle.active[1] or 0)
		local fam = GPB.defs.families[a.family]
		if enemy and fam then
			if fam.strong == enemy.family then tt:AddLine("Sehr effektiv gegen den Gegner", 0.3, 1, 0.3)
			elseif fam.weak == enemy.family then tt:AddLine("Wenig effektiv gegen den Gegner", 1, 0.4, 0.4) end
		end
	end
end

local function PetTooltip(pet)
	return function(tt)
		if not pet then return end
		tt:AddLine("|c" .. GPB.QualityColor(pet.quality) .. pet.name .. "|r")
		tt:AddLine(string.format("Stufe %d %s", pet.level, GPB.FamilyName(pet.family)))
		tt:AddLine(string.format("Gesundheit %d / %d   Kraft %d   Tempo %d", pet.health, pet.maxHealth, pet.power, pet.speed), 1, 1, 1)
		local fam = GPB.defs.families[pet.family]
		if fam and fam.passive then tt:AddLine(fam.passive, 0.7, 0.7, 0.7, true) end
	end
end

local function Refresh()
	local b = GPB.battle
	if not b then return end
	F.title:SetText("Haustierkampf gegen " .. (b.opponent or "?"))
	for side = 0, 1 do
		local s = sides[side]
		local active = b.active[side] or 0
		local p = PetOf(side, active)
		if p then
			s.icon:SetTexture(GPB.SpellIcon(p.spell))
			s.name:SetText("|c" .. GPB.QualityColor(p.quality) .. p.name .. "|r")
			s.info:SetText(string.format("Stufe %d  %s", p.level, GPB.FamilyName(p.family)))
			s.hp:Set(p.health, p.maxHealth)
			s.speed:SetText(string.format("|cffbbbbbbKraft %d · Tempo %d|r", p.power, p.speedNow or p.speed))
			for i = 1, 6 do
				local a = p.auras[i]
				local btn = s.auras[i]
				if a then
					local def = GPB.defs.auras[a.id]
					btn.icon:SetTexture(GPB.SpellIcon(def and def.icon))
					btn.corner:SetText(a.left and a.left > 0 and tostring(a.left) or "")
					btn.tooltip = AuraTooltip(a.id, a.left, a.stacks)
					btn:Show()
				else
					btn:Hide()
				end
			end
		end
		for i = 0, 2 do
			local tb = s.team[i]
			local tp = PetOf(side, i)
			if tp then
				tb.icon:SetTexture(GPB.SpellIcon(tp.spell))
				tb.bar:Set(tp.health, tp.maxHealth)
				tb.border:SetShown(i == active)
				local alive = tp.health > 0
				tb.canSwap = side == 0 and alive and i ~= active
				tb:SetUsable(alive, nil)
				tb.tooltip = PetTooltip(tp)
				tb:Show()
				tb.bar:Show()
			else
				tb:Hide()
				tb.bar:Hide()
			end
		end
	end

	-- Fähigkeiten des eigenen aktiven Haustiers
	local mine = PetOf(0, b.active[0] or 0)
	for i = 1, 3 do
		local btn = abilityButtons[i]
		local id = mine and mine.abilities[i] or 0
		if id and id > 0 then
			local cd = mine.cooldowns[i] or 0
			btn.icon:SetTexture(GPB.AbilityIcon(id))
			btn:SetUsable(not b.waiting and b.mode == 0 and cd == 0 and mine.health > 0, cd)
			btn.tooltip = AbilityTooltip(id, mine, cd)
			btn:Show()
		else
			btn:Hide()
		end
	end
	local canAct = not b.waiting and not b.finished
	passButton:SetEnabled(canAct and b.mode == 0)
	forfeitButton:SetEnabled(not b.finished)

	round:SetText(string.format("Runde %d", b.round or 1))
	if b.finished then
		status:SetText("")
	elseif b.waiting then
		status:SetText("|cffaaaaaa…|r")
	elseif b.mode == 1 then
		status:SetText("|cffffd100Wähle dein nächstes Haustier (unten links)|r")
	elseif b.mode == 2 then
		status:SetText("Der Gegner wechselt …")
	elseif b.mode == 3 then
		status:SetText("Fähigkeit läuft weiter …")
	else
		status:SetText("|cff66ff66Du bist dran|r")
	end
	if b.weather and b.weather > 0 then
		local def = GPB.defs.auras[b.weather]
		weather.icon:SetTexture(GPB.SpellIcon(def and def.icon))
		weather.tooltip = AuraTooltip(b.weather, b.weatherLeft, 1)
		weather:Show()
		weatherText:SetText((def and def.name or "Wetter") .. (b.weatherLeft and b.weatherLeft > 0 and string.format(" (%d)", b.weatherLeft) or ""))
	else
		weather:Hide()
		weatherText:SetText("")
	end
end

-- SetEnabled gibt es in 3.3.5 nicht
for _, btn in ipairs({ passButton, forfeitButton }) do
	if not btn.SetEnabled then
		function btn:SetEnabled(on) if on then self:Enable() else self:Disable() end end
	end
end

F:SetScript("OnUpdate", function(_, elapsed)
	local b = GPB.battle
	if b and not b.waiting and not b.finished and b.timeLeft then
		timer:SetText(string.format("%d s", math.max(0, math.ceil(b.timeLeft))))
	else
		timer:SetText("")
	end
end)

local function Name(side, slot)
	local p = PetOf(side, slot)
	local color = side == 0 and "|cff88ff88" or "|cffff8888"
	return color .. (p and p.name or "?") .. "|r"
end

local function LogEvent(e)
	local text
	if e.type == EV.ROUND then
		text = string.format("|cffffd100— Runde %d —|r", e.value)
	elseif e.type == EV.ABILITY then
		local a = GPB.defs.abilities[e.id]
		text = string.format("%s nutzt %s.", Name(e.side, e.slot), a and a.name or "?")
	elseif e.type == EV.DAMAGE then
		local extra = ""
		if bit.band(e.flags, HIT.CRIT) > 0 then extra = extra .. " (kritisch)" end
		if bit.band(e.flags, HIT.STRONG) > 0 then extra = extra .. " |cff66ff66sehr effektiv|r" end
		if bit.band(e.flags, HIT.WEAK) > 0 then extra = extra .. " |cffff6666wenig effektiv|r" end
		text = string.format("   %s erleidet %d Schaden%s.", Name(e.side, e.slot), e.value, extra)
	elseif e.type == EV.HEAL then
		text = string.format("   %s heilt %d.", Name(e.side, e.slot), e.value)
	elseif e.type == EV.MISS then
		text = "   Verfehlt."
	elseif e.type == EV.AURA then
		local a = GPB.defs.auras[e.id]
		text = string.format("   %s: %s.", Name(e.side, e.slot), a and a.name or "?")
	elseif e.type == EV.DEATH then
		text = string.format("%s ist besiegt!", Name(e.side, e.slot))
	elseif e.type == EV.REVIVE then
		text = string.format("%s steht wieder auf!", Name(e.side, e.slot))
	elseif e.type == EV.SWAP then
		text = string.format("%s kommt in den Kampf.", Name(e.side, e.slot))
	elseif e.type == EV.WEATHER then
		local a = GPB.defs.auras[e.id]
		text = e.id > 0 and ("Wetter: " .. (a and a.name or "?")) or "Das Wetter klart auf."
	elseif e.type == EV.STUNNED then
		text = string.format("%s ist betäubt.", Name(e.side, e.slot))
	elseif e.type == EV.BLOCKED then
		text = string.format("   %s wehrt ab.", Name(e.side, e.slot))
	elseif e.type == EV.ABSORBED then
		text = string.format("   Schild fängt %d ab.", e.value)
	elseif e.type == EV.PASSIVE then
		local fam = GPB.defs.families[e.id]
		text = string.format("   %s: Passiv (%s)", Name(e.side, e.slot), fam and fam.name or "?")
	end
	if text then log:AddMessage(text) end
end

GPB.On("BATTLE_START", function()
	log:Clear()
	result:Hide()
	F:Show()
	Refresh()
end)
GPB.On("BATTLE_PETS", Refresh)
GPB.On("BATTLE_STATE", Refresh)
GPB.On("BATTLE_INPUT", function()
	F:Show()
	Refresh()
	if GPB.battle and GPB.battle.mode == 0 then PlaySound("igMainMenuOptionCheckBoxOn") end
end)
GPB.On("BATTLE_INPUT_SENT", Refresh)
GPB.On("BATTLE_EVENT", function(e)
	LogEvent(e)
	if e.type == EV.DAMAGE or e.type == EV.HEAL then
		local b = GPB.battle
		if b and e.slot == b.active[e.side] then
			local s = sides[e.side]
			if e.type == EV.DAMAGE then
				local crit = bit.band(e.flags, HIT.CRIT) > 0
				s.floater:Show("-" .. e.value, 1, crit and 0.9 or 0.25, 0.2, crit)
			else
				s.floater:Show("+" .. e.value, 0.3, 1, 0.3)
			end
		end
	end
	Refresh()
end)
GPB.On("BATTLE_END", function(res)
	Refresh()
	local titles = { [0] = "|cff66ff66Sieg!|r", [1] = "|cffff6666Niederlage|r", [2] = "Unentschieden", [3] = "Abgebrochen" }
	result.title:SetText(titles[res.code] or "")
	local lines = {}
	if res.reason and res.reason ~= "" then table.insert(lines, res.reason) end
	for _, x in ipairs(res.xp) do
		local p
		for _, bp in pairs(GPB.battle.pets[0]) do if bp.petId == x.id then p = bp end end
		local name = p and p.name or "Haustier"
		if x.new > x.old then
			table.insert(lines, string.format("%s: +%d EP – |cffffd100Stufe %d!|r", name, x.xp, x.new))
		else
			table.insert(lines, string.format("%s: +%d EP", name, x.xp))
		end
	end
	if res.money and res.money > 0 then
		table.insert(lines, "Belohnung: " .. GetCoinTextureString(res.money))
	end
	if res.item and res.item > 0 then
		local name = GetItemInfo(res.item)
		table.insert(lines, "Gegenstand: " .. (name or ("#" .. res.item)))
	end
	result.body:SetText(table.concat(lines, "\n"))
	result:Show()
	F:Show()
end)
GPB.On("TOGGLE_BATTLE", function()
	if F:IsShown() then F:Hide() elseif GPB.battle then F:Show() Refresh() end
end)
