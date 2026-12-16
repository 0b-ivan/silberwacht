-- SWPetBattle – kleine Bausteine für die Fenster (ohne XML, nur 3.3.5-API).

local GPB = GPB
local W = {}
GPB.W = W

-- SetShown/SetSize gibt es in 3.3.5 nicht überall: für alle genutzten Widget-Arten nachrüsten
do
	local function setShown(self, show) if show then self:Show() else self:Hide() end end
	local function setSize(self, w, h) self:SetWidth(w) self:SetHeight(h or w) end
	local function patch(obj)
		local mt = getmetatable(obj)
		local index = mt and mt.__index
		if type(index) == "table" then
			if not index.SetShown then index.SetShown = setShown end
			if not index.SetSize then index.SetSize = setSize end
		end
	end
	for _, kind in ipairs({ "Frame", "Button", "StatusBar", "ScrollFrame", "PlayerModel", "CheckButton" }) do
		patch(CreateFrame(kind))
	end
	patch(UIParent:CreateTexture())
	patch(UIParent:CreateFontString())
end


local BACKDROP = {
	bgFile = "Interface\\DialogFrame\\UI-DialogBox-Background",
	edgeFile = "Interface\\DialogFrame\\UI-DialogBox-Border",
	tile = true, tileSize = 32, edgeSize = 24,
	insets = { left = 6, right = 6, top = 6, bottom = 6 },
}
local THIN = {
	bgFile = "Interface\\Tooltips\\UI-Tooltip-Background",
	edgeFile = "Interface\\Tooltips\\UI-Tooltip-Border",
	tile = true, tileSize = 16, edgeSize = 12,
	insets = { left = 3, right = 3, top = 3, bottom = 3 },
}

function W.Window(name, width, height, title)
	local f = CreateFrame("Frame", name, UIParent)
	f:SetSize(width, height)
	f:SetBackdrop(BACKDROP)
	f:SetBackdropColor(0, 0, 0, 0.92)
	f:SetMovable(true)
	f:EnableMouse(true)
	f:SetClampedToScreen(true)
	f:RegisterForDrag("LeftButton")
	f:SetScript("OnDragStart", f.StartMoving)
	f:SetScript("OnDragStop", f.StopMovingOrSizing)
	f:SetFrameStrata("HIGH")
	f.title = f:CreateFontString(nil, "OVERLAY", "GameFontNormalLarge")
	f.title:SetPoint("TOP", 0, -14)
	f.title:SetText(title or "")
	local close = CreateFrame("Button", nil, f, "UIPanelCloseButton")
	close:SetPoint("TOPRIGHT", -4, -4)
	f.close = close
	tinsert(UISpecialFrames, name)
	f:Hide()
	return f
end

function W.Box(parent, width, height)
	local f = CreateFrame("Frame", nil, parent)
	f:SetSize(width, height)
	f:SetBackdrop(THIN)
	f:SetBackdropColor(0.08, 0.08, 0.1, 0.9)
	f:SetBackdropBorderColor(0.5, 0.5, 0.55, 1)
	return f
end

function W.Text(parent, font, justify)
	local t = parent:CreateFontString(nil, "OVERLAY", font or "GameFontHighlight")
	t:SetJustifyH(justify or "LEFT")
	return t
end

function W.Bar(parent, width, height, r, g, b)
	local bar = CreateFrame("StatusBar", nil, parent)
	bar:SetSize(width, height)
	bar:SetStatusBarTexture("Interface\\TargetingFrame\\UI-StatusBar")
	bar:SetStatusBarColor(r or 0.1, g or 0.8, b or 0.1)
	bar:SetMinMaxValues(0, 1)
	bar:SetValue(1)
	local bg = bar:CreateTexture(nil, "BACKGROUND")
	bg:SetAllPoints()
	bg:SetTexture(0, 0, 0, 0.6)
	bar.text = bar:CreateFontString(nil, "OVERLAY", "GameFontHighlightSmall")
	bar.text:SetPoint("CENTER")
	function bar:Set(cur, max)
		max = math.max(1, max or 1)
		self:SetMinMaxValues(0, max)
		self:SetValue(math.max(0, cur or 0))
		self.text:SetText(string.format("%d / %d", math.max(0, cur or 0), max))
		local pct = (cur or 0) / max
		if pct > 0.5 then
			self:SetStatusBarColor(0.1, 0.8, 0.1)
		elseif pct > 0.25 then
			self:SetStatusBarColor(0.9, 0.75, 0.1)
		else
			self:SetStatusBarColor(0.85, 0.15, 0.1)
		end
	end
	return bar
end

-- Symbolknopf mit Abklingzeit-Text und Tooltip-Funktion
function W.IconButton(parent, size)
	local b = CreateFrame("Button", nil, parent)
	b:SetSize(size, size)
	b.icon = b:CreateTexture(nil, "ARTWORK")
	b.icon:SetAllPoints()
	b.icon:SetTexture(GPB.DEFAULT_ICON)
	b:SetHighlightTexture("Interface\\Buttons\\ButtonHilight-Square", "ADD")
	b.border = b:CreateTexture(nil, "OVERLAY")
	b.border:SetTexture("Interface\\Buttons\\UI-ActionButton-Border")
	b.border:SetBlendMode("ADD")
	b.border:SetPoint("CENTER")
	b.border:SetSize(size * 1.8, size * 1.8)
	b.border:Hide()
	b.shade = b:CreateTexture(nil, "OVERLAY")
	b.shade:SetAllPoints()
	b.shade:SetTexture(0, 0, 0, 0.65)
	b.shade:Hide()
	b.count = b:CreateFontString(nil, "OVERLAY", "NumberFontNormalLarge")
	b.count:SetPoint("CENTER")
	b.corner = b:CreateFontString(nil, "OVERLAY", "NumberFontNormalSmall")
	b.corner:SetPoint("BOTTOMRIGHT", -1, 1)
	b:SetScript("OnEnter", function(self)
		if self.tooltip then
			GameTooltip:SetOwner(self, "ANCHOR_RIGHT")
			self.tooltip(GameTooltip)
			GameTooltip:Show()
		end
	end)
	b:SetScript("OnLeave", function() GameTooltip:Hide() end)
	function b:SetUsable(usable, cooldown)
		self.shade:SetShown(not usable)
		self.count:SetText(cooldown and cooldown > 0 and tostring(cooldown) or "")
		if usable then self.icon:SetVertexColor(1, 1, 1) else self.icon:SetVertexColor(0.5, 0.5, 0.5) end
		self:EnableMouse(true)
		self.usable = usable
	end
	return b
end

-- Aufsteigende Zahl (Schaden/Heilung) über einem Rahmen
function W.Floater(parent)
	local f = CreateFrame("Frame", nil, parent)
	f:SetAllPoints(parent)
	f:SetFrameLevel(parent:GetFrameLevel() + 5)
	f.pool = {}
	function f:Show(text, r, g, b, big)
		local fs
		for _, s in ipairs(self.pool) do
			if not s.active then fs = s break end
		end
		if not fs then
			fs = self:CreateFontString(nil, "OVERLAY", "GameFontNormalHuge")
			table.insert(self.pool, fs)
		end
		fs:SetFont("Fonts\\FRIZQT__.TTF", big and 22 or 16, "OUTLINE")
		fs:SetText(text)
		fs:SetTextColor(r, g, b)
		fs:ClearAllPoints()
		fs:SetPoint("CENTER", self, "CENTER", math.random(-12, 12), 0)
		fs:SetAlpha(1)
		fs:Show()
		fs.active, fs.t = true, 0
	end
	f:SetScript("OnUpdate", function(self, elapsed)
		for _, fs in ipairs(self.pool) do
			if fs.active then
				fs.t = fs.t + elapsed
				local _, _, _, x, y = fs:GetPoint()
				fs:SetPoint("CENTER", self, "CENTER", x or 0, (y or 0) + elapsed * 30)
				fs:SetAlpha(math.max(0, 1 - fs.t / 1.4))
				if fs.t > 1.4 then
					fs.active = false
					fs:Hide()
				end
			end
		end
	end)
	return f
end

