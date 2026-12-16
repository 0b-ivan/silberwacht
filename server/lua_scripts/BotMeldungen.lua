--
-- Silberwacht: Bots melden unangemessenes Verhalten echter Spieler an die Spielleitung.
-- Dieses Skript sammelt nur Verdachtsfälle; ob daraus ein GM-Ticket wird, entscheidet die Website
-- (features/tickets.php: KI-Prüfung bei Beleidigungen, Regeln bei Spam/Griefing, Bündeln, Tageslimit).
--
--   beleidigung  Nachricht eines echten Spielers, die ein Bot hört (Flüstern an ihn, Sagen/Schreien in der Nähe,
--                Gruppe, Gilde, Kanal) und ein Signalwort enthält – grob vorsortiert, damit nicht jeder Satz
--                gespeichert und geprüft wird
--   spam         dieselbe Nachricht mindestens SPAM_COUNT-mal in SPAM_WINDOW Sekunden (öffentlich)
--   griefing     mindestens GRIEF_COUNT getötete Bots mit GRIEF_LEVELS Stufen Abstand in GRIEF_WINDOW Sekunden
--                (nicht in Schlachtfeld/Arena)
--
-- Ablage: acore_characters.sw_bot_meldung. Bots selbst werden nie gemeldet. Neu laden: Worldserver-Neustart.
--
local ENABLED      = true
local TABLE        = "sw_bot_meldung"
local SPAM_COUNT   = 4
local SPAM_WINDOW  = 60
local GRIEF_COUNT  = 3
local GRIEF_LEVELS = 8
local GRIEF_WINDOW = 15 * 60
local PER_PLAYER_MAX = 10          -- höchstens so viele Verdachtsfälle je Spieler in 10 Minuten
local CONTEXT_LINES  = 6

if not ENABLED then return end

CharDBExecute([[CREATE TABLE IF NOT EXISTS ]] .. TABLE .. [[ (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ts INT UNSIGNED NOT NULL,
  art VARCHAR(16) NOT NULL,
  quelle VARCHAR(24) NOT NULL,
  taeter_guid INT UNSIGNED NOT NULL,
  taeter_name VARCHAR(12) NOT NULL,
  zeuge_guid INT UNSIGNED NOT NULL DEFAULT 0,
  text TEXT NOT NULL,
  kontext TEXT NULL,
  map SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  zone INT UNSIGNED NOT NULL DEFAULT 0,
  x FLOAT NOT NULL DEFAULT 0, y FLOAT NOT NULL DEFAULT 0, z FLOAT NOT NULL DEFAULT 0,
  status VARCHAR(12) NOT NULL DEFAULT 'neu',
  ticket INT UNSIGNED NOT NULL DEFAULT 0,
  urteil TEXT NULL,
  KEY status (status),
  KEY taeter (taeter_guid, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])

-- Signalwörter (klein geschrieben; Umlaute in beiden Schreibweisen, weil string.lower sie nicht kennt).
-- Bewusst großzügig: Die KI auf der Website entscheidet, ob es wirklich beleidigend ist.
local SIGNALE = {
    "arschloch", "wichser", "hurensohn", "huren", "%f[%a]hure%f[%A]", "fotze", "missgeburt", "spast", "behindert", "mongo",
    "idiot", "trottel", "penner", "schlampe", "bastard", "drecks", "fick", "verpiss", "fresse", "halt.?s.?maul",
    "maul halten", "stirb", "verreck", "krepier", "bring dich um", "häng dich", "hÄng dich", "haeng dich", "kanake", "neger", "nigg",
    "schwuchtel", "opfer%f[%A]", "vollpfosten", "untermensch", "vergewalt", "titten", "nackt",
    "blas mir", "lutsch", "ich finde dich", "wo du wohnst", "deine adresse", "deine mutter", "deine mudda", "ur mom",
    "%f[%a]kys%f[%A]", "kill yourself", "%f[%a]stfu", "fuck", "%f[%a]f+ u+%f[%A]", "retard", "bitch", "whore",
    "cunt", "faggot", "%f[%a]fag%f[%A]", "slut", "asshole", "moron", "%f[%a]rape", "nazi", "heil hitler", "sieg heil",
}

local function q(s)
    return "'" .. tostring(s or ""):gsub("\\", "\\\\"):gsub("'", "''") .. "'"
end

local function isBot(p)
    return (SW_IsBot and SW_IsBot(p)) and true or false
end

local function hasSignal(msg)
    local low = " " .. msg:lower() .. " "
    for _, pat in ipairs(SIGNALE) do
        if low:find(pat) then return true end
    end
    return false
end

-- ---------------------------------------------------------------- Gedächtnis je Spieler (nur im Speicher)
local recent = {}   -- guid → { lines = {{ts, quelle, text}}, sent = {ts…}, spam = {norm → {ts…}}, kills = {ts…}, lastSpam, lastGrief }

local function mem(p)
    local g = p:GetGUIDLow()
    local m = recent[g]
    if not m then
        m = { lines = {}, sent = {}, spam = {}, kills = {}, lastSpam = 0, lastGrief = 0 }
        recent[g] = m
    end
    return m
end

local function remember(m, quelle, text)
    table.insert(m.lines, { os.time(), quelle, text })
    while #m.lines > CONTEXT_LINES do table.remove(m.lines, 1) end
end

local function contextText(m)
    local out = {}
    for _, l in ipairs(m.lines) do
        out[#out + 1] = os.date("%H:%M:%S", l[1]) .. " [" .. l[2] .. "] " .. l[3]
    end
    return table.concat(out, "\n")
end

local function allowed(m)
    local now, keep = os.time(), {}
    for _, t in ipairs(m.sent) do if now - t < 600 then keep[#keep + 1] = t end end
    m.sent = keep
    if #keep >= PER_PLAYER_MAX then return false end
    table.insert(m.sent, now)
    return true
end

local function store(art, quelle, p, zeuge, text, kontext)
    local zg = 0
    if zeuge then zg = zeuge:GetGUIDLow() or 0 end
    CharDBExecute("INSERT INTO " .. TABLE .. " (ts, art, quelle, taeter_guid, taeter_name, zeuge_guid, text, kontext, map, zone, x, y, z) VALUES ("
        .. table.concat({ os.time(), q(art), q(quelle), p:GetGUIDLow(), q(p:GetName()), zg, q(text:sub(1, 1000)),
            q((kontext or ""):sub(1, 4000)), p:GetMapId(), p:GetZoneId(),
            string.format("%.2f", p:GetX()), string.format("%.2f", p:GetY()), string.format("%.2f", p:GetZ()) }, ",") .. ")")
end

-- Nächster Bot um den Spieler (oder nil)
local function nearestBot(p, range)
    local best, bestD
    for _, o in ipairs(p:GetPlayersInRange(range) or {}) do
        if isBot(o) then
            local d = p:GetDistance(o)
            if not bestD or d < bestD then best, bestD = o, d end
        end
    end
    return best
end

local function firstBot(list, except)
    for _, o in ipairs(list or {}) do
        if isBot(o) and o:GetGUIDLow() ~= except then return o end
    end
    return nil
end

-- ---------------------------------------------------------------- Chat
local CHAT_TYPES = { [1] = "sagen", [6] = "schreien", [10] = "emote" } -- CHAT_MSG_SAY 0x01, _YELL 0x06, _EMOTE 0x0A (SharedDefines.h)

local function onMessage(p, msg, quelle, zeuge, public)
    if isBot(p) or type(msg) ~= "string" or msg == "" then return end
    local m = mem(p)
    remember(m, quelle, msg)

    if hasSignal(msg) and zeuge and allowed(m) then
        store("beleidigung", quelle, p, zeuge, msg, contextText(m))
    end

    if public then
        local norm = msg:lower():gsub("%s+", " ")
        local now = os.time()
        local hits = m.spam[norm] or {}
        local keep = {}
        for _, t in ipairs(hits) do if now - t <= SPAM_WINDOW then keep[#keep + 1] = t end end
        keep[#keep + 1] = now
        m.spam[norm] = keep
        if #keep >= SPAM_COUNT and now - m.lastSpam > 600 and allowed(m) then
            m.lastSpam = now
            store("spam", quelle, p, zeuge or nearestBot(p, 100), msg, #keep .. " Mal in " .. SPAM_WINDOW .. " s\n" .. contextText(m))
        end
        -- Speicher klein halten
        local n = 0
        for _ in pairs(m.spam) do n = n + 1 end
        if n > 30 then m.spam = { [norm] = keep } end
    end
end

local function guarded(f)
    return function(...)
        local ok, err = pcall(f, ...)
        if not ok then print("[BotMeldungen] Fehler: " .. tostring(err)) end
        -- nichts zurückgeben: Nachricht bleibt unverändert
    end
end

RegisterPlayerEvent(18, guarded(function(_, p, msg, typ)
    local quelle = CHAT_TYPES[typ]
    if not quelle then return end
    onMessage(p, msg, quelle, nearestBot(p, typ == 6 and 100 or 25), true)
end))

RegisterPlayerEvent(19, guarded(function(_, p, msg, _, _, receiver)
    if receiver and isBot(receiver) then onMessage(p, msg, "flüstern", receiver, false) end
end))

RegisterPlayerEvent(20, guarded(function(_, p, msg, _, _, group)
    if group then onMessage(p, msg, "gruppe", firstBot(group:GetMembers(), p:GetGUIDLow()), false) end
end))

RegisterPlayerEvent(21, guarded(function(_, p, msg, _, _, guild)
    if guild then onMessage(p, msg, "gilde", firstBot(guild:GetMembers(), p:GetGUIDLow()), false) end
end))

RegisterPlayerEvent(22, guarded(function(_, p, msg, _, _, channel)
    onMessage(p, msg, "kanal " .. tostring(channel), nearestBot(p, 100), true)
end))

-- ---------------------------------------------------------------- Griefing: wiederholt deutlich schwächere Bots töten
RegisterPlayerEvent(6, guarded(function(_, killer, killed)
    if not killer or not killed or isBot(killer) or not isBot(killed) then return end
    if killer:InBattleground() or killer:InArena() then return end
    if killer:GetLevel() - killed:GetLevel() < GRIEF_LEVELS then return end
    local m = mem(killer)
    local now, keep = os.time(), {}
    for _, k in ipairs(m.kills) do if now - k[1] <= GRIEF_WINDOW then keep[#keep + 1] = k end end
    keep[#keep + 1] = { now, killed:GetName(), killed:GetLevel() }
    m.kills = keep
    if #keep >= GRIEF_COUNT and now - m.lastGrief > 30 * 60 and allowed(m) then
        m.lastGrief = now
        local names = {}
        for _, k in ipairs(keep) do names[#names + 1] = os.date("%H:%M", k[1]) .. " " .. k[2] .. " (Stufe " .. k[3] .. ")" end
        store("griefing", "kampf", killer, killed,
            #keep .. " Bots mit mindestens " .. GRIEF_LEVELS .. " Stufen Abstand in " .. math.floor(GRIEF_WINDOW / 60) .. " Minuten getötet",
            "Täter Stufe " .. killer:GetLevel() .. "\n" .. table.concat(names, "\n"))
    end
end))

-- Verlassene Einträge aufräumen
RegisterPlayerEvent(4, function(_, p)
    pcall(function() recent[p:GetGUIDLow()] = nil end)
end)
