--
-- Silberwacht: Metadaten zu GM-Tickets.
-- Wenn ein Spieler im Spiel ein Ticket schreibt, hält dieses Skript fest, wie es in dem Moment um ihn stand:
-- Ort (Gebiet, Phase, Instanz), Zustand (tot, Kampf, fällt, Flugroute …), Ziel, Gruppe, Gilde, Gold, Spielzeit,
-- Latenz und den Chatverlauf, den der Client mit dem Ticket mitschickt (den speichert der Core selbst nicht).
-- Ablage: acore_characters.sw_ticket_meta (JSON + Chatverlauf), das Arbeitsbrett der Website (/aufgaben/, Kasten „Spiel-Ticket“) zeigt es an.
-- Die IP-Adresse wird bewusst nicht gespeichert. Neu laden: Worldserver-Neustart (ALE hat kein Reload).
--
local TABLE = "sw_ticket_meta"
local CHAT_MAX = 60000

CharDBExecute([[CREATE TABLE IF NOT EXISTS ]] .. TABLE .. [[ (
  ticket INT UNSIGNED NOT NULL PRIMARY KEY,
  guid INT UNSIGNED NOT NULL,
  ts INT UNSIGNED NOT NULL,
  meta MEDIUMTEXT NOT NULL,
  chatlog MEDIUMTEXT NULL,
  KEY guid (guid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])

-- ---------------------------------------------------------------- JSON (klein, reicht für Zahlen/Text/Wahrheitswerte/Tabellen)
local ESC = { ['"'] = '\\"', ['\\'] = '\\\\', ['\n'] = '\\n', ['\r'] = '\\r', ['\t'] = '\\t' }
local function jstr(s)
    return '"' .. tostring(s):gsub('[%c"\\]', function(c) return ESC[c] or string.format('\\u%04x', c:byte()) end) .. '"'
end
local function json(v)
    local t = type(v)
    if t == "nil" then return "null" end
    if t == "boolean" then return v and "true" or "false" end
    if t == "number" then
        if v ~= v or v == math.huge or v == -math.huge then return "0" end
        if v == math.floor(v) and math.abs(v) < 2^53 then return string.format("%d", v) end
        return string.format("%.2f", v)
    end
    if t == "table" then
        local out = {}
        if #v > 0 then
            for i = 1, #v do out[i] = json(v[i]) end
            return "[" .. table.concat(out, ",") .. "]"
        end
        for k, x in pairs(v) do out[#out + 1] = jstr(k) .. ":" .. json(x) end
        return "{" .. table.concat(out, ",") .. "}"
    end
    return jstr(v)
end

local function q(s)
    return "'" .. tostring(s or ""):gsub("\\", "\\\\"):gsub("'", "''") .. "'"
end

-- Ein Feld lesen, ohne dass ein fehlender oder fehlerhafter Aufruf das Ticket stört
local function safe(f, ...)
    local ok, v = pcall(f, ...)
    if ok then return v end
    return nil
end

local function isBot(p)
    return SW_IsBot and safe(SW_IsBot, p) and true or false
end

local function unitInfo(u, p)
    if not u then return nil end
    local info = {
        name = safe(u.GetName, u),
        stufe = safe(u.GetLevel, u),
        leben = safe(u.GetHealthPct, u),
        tot = safe(u.IsDead, u),
        abstand = safe(p.GetDistance, p, u),
    }
    if safe(u.IsPlayer, u) then
        info.typ = "spieler"
        info.guid = safe(u.GetGUIDLow, u)
        info.bot = isBot(u)
    else
        info.typ = "kreatur"
        info.entry = safe(u.GetEntry, u)
    end
    return info
end

local function snapshot(p, ticket)
    local m = { v = 1, zeit = os.time() }

    m.spieler = {
        name = safe(p.GetName, p), guid = safe(p.GetGUIDLow, p), stufe = safe(p.GetLevel, p),
        klasse = safe(p.GetClass, p), rasse = safe(p.GetRace, p), geschlecht = safe(p.GetGender, p),
        allianz = safe(p.IsAlliance, p), konto = safe(p.GetAccountId, p), gm_rang = safe(p.GetGMRank, p),
        gold = safe(p.GetCoinage, p), xp = safe(p.GetXP, p), erholt = safe(p.GetXPRestBonus, p),
        gespielt = safe(p.GetTotalPlayedTime, p), gespielt_stufe = safe(p.GetLevelPlayedTime, p),
        talente = safe(p.GetActiveSpec, p), latenz = safe(p.GetLatency, p), sprache = safe(p.GetDbLocaleIndex, p),
    }

    m.ort = {
        map = safe(p.GetMapId, p), zone = safe(p.GetZoneId, p), gebiet = safe(p.GetAreaId, p),
        x = safe(p.GetX, p), y = safe(p.GetY, p), z = safe(p.GetZ, p), o = safe(p.GetO, p),
        instanz = safe(p.GetInstanceId, p), schwierigkeit = safe(p.GetDifficulty, p), phase = safe(p.GetPhaseMask, p),
        schlachtfeld = safe(p.InBattleground, p), arena = safe(p.InArena, p),
    }

    local powerType = safe(p.GetPowerType, p)
    m.zustand = {
        leben = safe(p.GetHealthPct, p), kraft = powerType and safe(p.GetPowerPct, p, powerType) or nil,
        tot = safe(p.IsDead, p), geist = safe(p.HasAura, p, 8326), kampf = safe(p.IsInCombat, p),
        reittier = safe(p.IsMounted, p), fliegt = safe(p.IsFlying, p), faellt = safe(p.IsFalling, p),
        im_wasser = safe(p.IsInWater, p), unter_wasser = safe(p.IsUnderWater, p), flugroute = safe(p.IsTaxi, p),
        afk = safe(p.IsAFK, p), dnd = safe(p.IsDND, p), pvp = safe(p.IsPvPFlagged, p), ffa = safe(p.IsFFAPvP, p),
        gm_modus = safe(p.IsGM, p), betrunken = safe(p.GetDrunkValue, p),
        verwandelt = (safe(p.GetDisplayId, p) or 0) ~= (safe(p.GetNativeDisplayId, p) or 0),
    }

    m.ziel = unitInfo(safe(p.GetSelection, p), p)

    local g = safe(p.GetGroup, p)
    if g then
        local leader = safe(g.GetLeaderGUID, g)
        local members = {}
        for _, mem in ipairs(safe(g.GetMembers, g) or {}) do
            members[#members + 1] = {
                name = safe(mem.GetName, mem), stufe = safe(mem.GetLevel, mem), klasse = safe(mem.GetClass, mem),
                bot = isBot(mem), leiter = leader ~= nil and safe(mem.GetGUID, mem) == leader,
                abstand = mem ~= p and safe(p.GetDistance, p, mem) or nil,
            }
        end
        m.gruppe = { anzahl = safe(g.GetMembersCount, g), mitglieder = members }
    end

    local gname = safe(p.GetGuildName, p)
    if gname and gname ~= "" then m.gilde = { name = gname, rang = safe(p.GetGuildRank, p) } end

    -- Wer ist sonst in der Nähe (30 m)? Hilft bei Beschwerden über andere Spieler
    local near = {}
    for _, o in ipairs(safe(p.GetPlayersInRange, p, 30) or {}) do
        if #near >= 15 then break end
        near[#near + 1] = { name = safe(o.GetName, o), stufe = safe(o.GetLevel, o), bot = isBot(o),
            abstand = safe(p.GetDistance, p, o) }
    end
    if #near > 0 then m.in_der_naehe = near end

    local chat = ticket and safe(ticket.GetChatLog, ticket) or ""
    if #chat > CHAT_MAX then chat = chat:sub(-CHAT_MAX) end
    return m, chat
end

-- Für andere Skripte (SW_Meldung.lua): Lage eines Spielers als JSON, ohne Ticket und Chat
function SW_LageJson(p)
    local ok, m = pcall(snapshot, p, nil)
    if not ok then print("[TicketMeta] Lage: " .. tostring(m)); return nil end
    return json(m)
end

RegisterTicketEvent(1, function(_, ticket)
    local ok, err = pcall(function()
        local p = ticket:GetPlayer()
        if not p then return end
        local m, chat = snapshot(p, ticket)
        CharDBExecute("REPLACE INTO " .. TABLE .. " (ticket, guid, ts, meta, chatlog) VALUES ("
            .. ticket:GetId() .. "," .. (p:GetGUIDLow() or 0) .. "," .. os.time() .. "," .. q(json(m)) .. ","
            .. (chat ~= "" and q(chat) or "NULL") .. ")")
    end)
    if not ok then print("[TicketMeta] Fehler: " .. tostring(err)) end
end)
