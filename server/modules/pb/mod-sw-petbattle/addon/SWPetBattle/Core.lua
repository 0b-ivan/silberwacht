-- SWPetBattle – Kern: Verbindung zum Server, Definitionen, Sammlung und Kampfzustand.
-- Server und Addon sprechen über Addon-Whisper an sich selbst (Präfix GPB, Felder mit ^).

GPB = GPB or {}
local GPB = GPB

GPB.PREFIX = "GPB"
GPB.PROTOCOL = 1

GPB.EV = {
	ROUND = 1, ABILITY = 2, DAMAGE = 3, HEAL = 4, MISS = 5, AURA = 6, AURA_FADE = 7, DEATH = 8, REVIVE = 9,
	SWAP = 10, WEATHER = 11, STUNNED = 12, BLOCKED = 13, ABSORBED = 14, PASSIVE = 15, END = 16, DODGE = 17,
}
GPB.HIT = { CRIT = 1, STRONG = 2, WEAK = 4, TICK = 8 }
GPB.ACT = { ABILITY = 1, SWAP = 2, PASS = 3, FORFEIT = 4 }

GPB.QUALITY = {
	[0] = { "Schlecht", "ff9d9d9d" }, [1] = { "Gewöhnlich", "ffffffff" }, [2] = { "Selten", "ff0070dd" },
	[3] = { "Episch", "ffa335ee" }, [4] = { "Legendär", "ffff8000" },
}
GPB.FAMILY_COLOR = {
	[0] = "ff3fa7ff", [1] = "ffb072ff", [2] = "ffe8e04a", [3] = "ff9b6fb2", [4] = "ffc09a6b",
	[5] = "ffd56be0", [6] = "ffff7a3d", [7] = "ffd8343a", [8] = "ff3fd8d8", [9] = "ffb0b0b0",
}
GPB.UNLOCK = { 1, 2, 4, 10, 15, 20 }
GPB.DEFAULT_ICON = "Interface\\Icons\\INV_Box_PetCarrier_01"

GPB.defs = { families = {}, abilities = {}, auras = {}, version = 0 }
GPB.pets = {}       -- [petId] = Haustier der Sammlung
GPB.petOrder = {}   -- Reihenfolge wie vom Server
GPB.team = { 0, 0, 0 }
GPB.battle = nil    -- laufender Kampf
GPB.connected = false

local listeners = {}
function GPB.On(event, fn)
	listeners[event] = listeners[event] or {}
	table.insert(listeners[event], fn)
end
function GPB.Fire(event, ...)
	for _, fn in ipairs(listeners[event] or {}) do
		local ok, err = pcall(fn, ...)
		if not ok then
			DEFAULT_CHAT_FRAME:AddMessage("|cffff5555SWPetBattle:|r " .. tostring(err))
		end
	end
end

function GPB.Send(text)
	SendAddonMessage(GPB.PREFIX, text, "WHISPER", UnitName("player"))
end

function GPB.Print(text)
	DEFAULT_CHAT_FRAME:AddMessage("|cff66ccffHaustierkampf:|r " .. text)
end

local function split(msg)
	local out, start = {}, 1
	while true do
		local pos = string.find(msg, "^", start, true)
		if not pos then
			table.insert(out, string.sub(msg, start))
			break
		end
		table.insert(out, string.sub(msg, start, pos - 1))
		start = pos + 1
	end
	return out
end

local function list(s, sep)
	local out = {}
	if not s or s == "" then return out end
	for part in string.gmatch(s, "[^" .. sep .. "]+") do
		table.insert(out, part)
	end
	return out
end

local function num(v) return tonumber(v) or 0 end

-- Werte in Beschreibungen: {N} und {tN}; "20s" wird mit der Kraft skaliert, "25r" bleibt roh
function GPB.AbilityText(abilityId, power)
	local a = GPB.defs.abilities[abilityId]
	if not a then return "" end
	local function value(token)
		if not token then return "?" end
		local n, kind = string.match(token, "^(%-?%d+)(%a)$")
		n = tonumber(n) or 0
		if kind == "s" then
			return tostring(math.floor(n * (1 + (power or 0) / 20) + 0.5))
		end
		return tostring(n)
	end
	local text = a.desc or ""
	text = string.gsub(text, "{t(%d+)}", function(i) return value(a.ticks[tonumber(i) + 1]) end)
	text = string.gsub(text, "{(%d+)}", function(i) return value(a.values[tonumber(i) + 1]) end)
	return text
end

function GPB.SpellIcon(spellId)
	if spellId and spellId > 0 then
		local _, _, icon = GetSpellInfo(spellId)
		if icon then return icon end
	end
	return GPB.DEFAULT_ICON
end

function GPB.AbilityIcon(abilityId)
	local a = GPB.defs.abilities[abilityId]
	return GPB.SpellIcon(a and a.visual)
end

function GPB.FamilyName(f)
	local fam = GPB.defs.families[f]
	local name = fam and fam.name or "?"
	return "|c" .. (GPB.FAMILY_COLOR[f] or "ffffffff") .. name .. "|r"
end

function GPB.QualityColor(q)
	return (GPB.QUALITY[q] or GPB.QUALITY[1])[2]
end

-- ---- Nachrichten vom Server ---------------------------------------------------------------

local handlers = {}

handlers.OK = function(f)
	GPB.connected = true
	GPB.serverVersion = num(f[3])
	GPB.Fire("CONNECTED")
end

handlers.OFF = function()
	GPB.connected = false
	GPB.Print("Haustierkämpfe sind auf diesem Server abgeschaltet.")
end

handlers.F = function(f)
	GPB.defs.families[num(f[2])] = { name = f[3], strong = num(f[4]), weak = num(f[5]), passive = f[6] }
end

handlers.A = function(f)
	local id = num(f[2])
	local a = GPB.defs.abilities[id] or {}
	a.id, a.name, a.family, a.cooldown, a.priority, a.visual = id, f[3], num(f[4]), num(f[5]), f[6] == "1", num(f[7])
	a.values, a.ticks = list(f[8], ","), list(f[9], ",")
	GPB.defs.abilities[id] = a
end

handlers.AD = function(f)
	local id = num(f[2])
	GPB.defs.abilities[id] = GPB.defs.abilities[id] or { id = id, values = {}, ticks = {} }
	GPB.defs.abilities[id].desc = f[3]
end

handlers.N = function(f)
	GPB.defs.auras[num(f[2])] = { name = f[3], icon = num(f[4]), desc = f[5] }
end

handlers.DE = function(f)
	GPB.defs.version = num(f[2])
	SWPetBattleDB.defs = GPB.defs
	GPB.Fire("DEFS")
end

handlers.J = function()
	GPB.incoming = {}
	GPB.incomingOrder = {}
end

handlers.Q = function(f)
	local p = {
		id = num(f[2]), species = num(f[3]), name = f[4], family = num(f[5]), level = num(f[6]), xp = num(f[7]),
		xpNext = num(f[8]), quality = num(f[9]), breed = f[10], health = num(f[11]), power = num(f[12]),
		speed = num(f[13]), choice = num(f[14]), spell = num(f[15]), entry = num(f[16]), abilities = {},
	}
	for i, v in ipairs(list(f[17], "~")) do p.abilities[i] = tonumber(v) or 0 end
	GPB.incoming = GPB.incoming or {}
	GPB.incomingOrder = GPB.incomingOrder or {}
	GPB.incoming[p.id] = p
	table.insert(GPB.incomingOrder, p.id)
end

handlers.T = function(f)
	GPB.team = { num(f[2]), num(f[3]), num(f[4]) }
end

handlers.JE = function()
	if GPB.incoming then
		GPB.pets, GPB.petOrder = GPB.incoming, GPB.incomingOrder
		GPB.incoming, GPB.incomingOrder = nil, nil
	end
	GPB.Fire("JOURNAL")
end

handlers.ERR = function(f)
	UIErrorsFrame:AddMessage(f[2] or "Fehler", 1, 0.3, 0.3)
end

-- Kampf
handlers.B = function(f)
	local b = GPB.battle
	if not b or b.id ~= num(f[2]) then
		b = { id = num(f[2]), pets = { [0] = {}, [1] = {} }, active = { [0] = 0, [1] = 0 }, log = {} }
		GPB.battle = b
	end
	b.opponent = f[3]
	b.round = num(f[4])
	b.finished = false
	GPB.Fire("BATTLE_START")
end

handlers.P = function(f)
	local b = GPB.battle
	if not b then return end
	local side, slot = num(f[2]), num(f[3])
	local p = {
		species = num(f[4]), name = f[5], family = num(f[6]), level = num(f[7]), quality = num(f[8]),
		health = num(f[9]), maxHealth = num(f[10]), power = num(f[11]), speed = num(f[12]), spell = num(f[13]),
		entry = num(f[14]), abilities = {}, cooldowns = { 0, 0, 0 }, auras = {}, petId = num(f[16]),
	}
	for i, v in ipairs(list(f[15], "~")) do p.abilities[i] = tonumber(v) or 0 end
	b.pets[side][slot] = p
	GPB.Fire("BATTLE_PETS")
end

handlers.U = function(f)
	local b = GPB.battle
	if not b then return end
	local side, slot = num(f[2]), num(f[3])
	local p = b.pets[side][slot]
	if not p then return end
	p.health, p.maxHealth = num(f[4]), num(f[5])
	local cds = list(f[6], "~")
	p.cooldowns = { tonumber(cds[1]) or 0, tonumber(cds[2]) or 0, tonumber(cds[3]) or 0 }
	p.auras = {}
	for _, a in ipairs(list(f[7], ",")) do
		local id, dur, stacks = string.match(a, "^(%d+):(%-?%d+):(%d+)$")
		if id then table.insert(p.auras, { id = tonumber(id), left = tonumber(dur), stacks = tonumber(stacks) }) end
	end
	b.active[side] = num(f[8])
	p.speedNow = num(f[9])
	GPB.Fire("BATTLE_STATE")
end

handlers.W = function(f)
	local b = GPB.battle
	if not b then return end
	b.weather, b.weatherLeft, b.round = num(f[2]), num(f[3]), num(f[4])
	GPB.Fire("BATTLE_STATE")
end

handlers.I = function(f)
	local b = GPB.battle
	if not b then return end
	b.seq, b.mode, b.timeLeft = num(f[2]), num(f[3]), num(f[4])
	b.active[0], b.active[1] = num(f[5]), num(f[6])
	b.waiting = false
	GPB.Fire("BATTLE_INPUT")
end

handlers.E = function(f)
	local b = GPB.battle
	if not b then return end
	local e = {
		type = num(f[2]), side = num(f[3]), slot = num(f[4]), value = num(f[5]), id = num(f[6]), flags = num(f[7]),
		tside = num(f[8]), tslot = num(f[9]),
	}
	local p = b.pets[e.side] and b.pets[e.side][e.slot]
	if e.type == GPB.EV.DAMAGE and p then
		p.health = math.max(0, p.health - e.value)
	elseif e.type == GPB.EV.HEAL and p then
		p.health = math.min(p.maxHealth, p.health + e.value)
	elseif e.type == GPB.EV.REVIVE and p then
		p.health = e.value
	elseif e.type == GPB.EV.DEATH and p then
		p.health = 0
	elseif e.type == GPB.EV.SWAP then
		b.active[e.side] = e.slot
	elseif e.type == GPB.EV.WEATHER then
		b.weather, b.weatherLeft = e.id, e.value
	elseif e.type == GPB.EV.ROUND then
		b.round = e.value
		b.waiting = true
	end
	GPB.Fire("BATTLE_EVENT", e)
end

handlers.X = function(f)
	local b = GPB.battle
	if not b then return end
	b.finished = true
	b.result = { code = num(f[2]), money = num(f[3]), item = num(f[4]), xp = {}, reason = f[6] }
	for _, entry in ipairs(list(f[5], ",")) do
		local id, species, old, new, xp, nextXp = string.match(entry, "^(%d+):(%d+):(%d+):(%d+):(%d+):(%d+)$")
		if id then
			table.insert(b.result.xp, { id = tonumber(id), species = tonumber(species), old = tonumber(old),
				new = tonumber(new), xp = tonumber(xp), next = tonumber(nextXp) })
		end
	end
	GPB.Fire("BATTLE_END", b.result)
end

-- ---- Aktionen -----------------------------------------------------------------------------

function GPB.Act(actType, value)
	local b = GPB.battle
	if not b or b.finished then return end
	b.waiting = true
	GPB.Send(string.format("ACT^%d^%d^%d", b.seq or 0, actType, value or 0))
	GPB.Fire("BATTLE_INPUT_SENT")
end

function GPB.SetTeam(slot, petId)
	GPB.Send(string.format("TEAM^%d^%d", slot - 1, petId or 0))
end

function GPB.SetChoice(petId, bits)
	GPB.Send(string.format("CHOICE^%d^%d", petId, bits))
end

function GPB.Hello()
	local v = (SWPetBattleDB.defs and SWPetBattleDB.defs.version) or 0
	GPB.Send(string.format("HELLO^%d^%d", GPB.PROTOCOL, v))
end

-- ---- Ereignisse ---------------------------------------------------------------------------

local frame = CreateFrame("Frame")
frame:RegisterEvent("ADDON_LOADED")
frame:RegisterEvent("PLAYER_LOGIN")
frame:RegisterEvent("CHAT_MSG_ADDON")
local helloDelay
frame:SetScript("OnEvent", function(_, event, a1, a2, a3, a4)
	if event == "ADDON_LOADED" and a1 == "SWPetBattle" then
		SWPetBattleDB = SWPetBattleDB or {}
		if SWPetBattleDB.defs and SWPetBattleDB.defs.abilities then
			GPB.defs = SWPetBattleDB.defs
		end
	elseif event == "PLAYER_LOGIN" then
		helloDelay = 3
	elseif event == "CHAT_MSG_ADDON" and a1 == GPB.PREFIX and a3 == "WHISPER" and a4 == UnitName("player") then
		local f = split(a2)
		local h = handlers[f[1]]
		if h then h(f) end
	end
end)
frame:SetScript("OnUpdate", function(_, elapsed)
	if helloDelay then
		helloDelay = helloDelay - elapsed
		if helloDelay <= 0 then
			helloDelay = nil
			GPB.Hello()
		end
	end
	if GPB.battle and GPB.battle.timeLeft and not GPB.battle.waiting and GPB.battle.timeLeft > 0 then
		GPB.battle.timeLeft = GPB.battle.timeLeft - elapsed
	end
end)

SLASH_SWPETBATTLE1 = "/haustiere"
SLASH_SWPETBATTLE2 = "/petbattle"
SlashCmdList.SWPETBATTLE = function(msg)
	msg = string.lower(msg or "")
	if msg == "kampf" or msg == "battle" then
		GPB.Fire("TOGGLE_BATTLE")
	elseif msg == "sync" then
		GPB.Hello()
	else
		GPB.Fire("TOGGLE_JOURNAL")
	end
end
