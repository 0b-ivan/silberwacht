--
-- German Unity Core: Live-Positionen für die Weltkarte (Playermap 2.0, Seite /karte/ der Website).
-- Die Charaktertabelle kennt Positionen nur nach dem Speichern (PlayerSaveInterval, 15 Minuten). Dieses Skript
-- schreibt alle LIVEMAP_INTERVAL ms alle Online-Charaktere (Spieler und Bots) gebündelt in eine MEMORY-Tabelle,
-- die die Website liest. Abschalten: LIVEMAP_ENABLED = false.
--
-- SW-444: Das Skript läuft im Weltthread und hält dort jeden Takt auf. Echte Spieler kommen weiter in jedem Takt
-- (alle 2 s) dran, Bots gestaffelt: in jedem Takt nur jeder BOT_STAFFEL-te (GUID-Rest), also jeder Bot alle
-- BOT_STAFFEL * LIVEMAP_INTERVAL ms. Vorher baute jeder Takt für ~1 200 Charaktere eine Zeile (8–12 ms + Lua-Müll).
-- Website und Dashboard lesen Zeilen mit upd >= jetzt - 15 s; ein Bot ist höchstens ~12 s alt.
--
local LIVEMAP_ENABLED  = true
local LIVEMAP_INTERVAL = 2000   -- ms
local BOT_STAFFEL      = 5      -- Bots: 1/5 je Takt = jeder Bot alle 10 s
local TABLE            = "sw_livemap"
local BATCH            = 200    -- Zeilen pro REPLACE

if not LIVEMAP_ENABLED then return end

CharDBExecute([[CREATE TABLE IF NOT EXISTS ]] .. TABLE .. [[ (
  guid INT UNSIGNED NOT NULL PRIMARY KEY,
  name VARCHAR(12) NOT NULL,
  is_bot TINYINT UNSIGNED NOT NULL,
  map SMALLINT UNSIGNED NOT NULL,
  zone INT UNSIGNED NOT NULL,
  area INT UNSIGNED NOT NULL,
  x FLOAT NOT NULL, y FLOAT NOT NULL, z FLOAT NOT NULL, o FLOAT NOT NULL,
  level TINYINT UNSIGNED NOT NULL, class TINYINT UNSIGNED NOT NULL,
  race TINYINT UNSIGNED NOT NULL, gender TINYINT UNSIGNED NOT NULL,
  hp TINYINT UNSIGNED NOT NULL, combat TINYINT UNSIGNED NOT NULL, dead TINYINT UNSIGNED NOT NULL,
  leader INT UNSIGNED NOT NULL,
  guild VARCHAR(48) NOT NULL,
  upd INT UNSIGNED NOT NULL,
  KEY upd (upd)
) ENGINE=MEMORY DEFAULT CHARSET=utf8mb4]])
CharDBExecute("TRUNCATE TABLE " .. TABLE)

local function q(s)
    return "'" .. tostring(s or ""):gsub("\\", "\\\\"):gsub("'", "''") .. "'"
end

local function n(v)
    return string.format("%.1f", v or 0)
end

local function row(p, now)
    local leader = 0
    local group = p:GetGroup()
    if group then
        local lg = group:GetLeaderGUID()
        leader = lg and GetGUIDLow(lg) or 0
    end
    -- 1 = Bot, 2 = Nachtspuk-Geist (Weltkarte zeigt ihn als Geist), 0 = Spieler
    local bot = (SW_IsBot and SW_IsBot(p)) and 1 or ((SW_IsGeist and SW_IsGeist(p)) and 2 or 0)
    return "(" .. table.concat({
        p:GetGUIDLow(), q(p:GetName()), bot, p:GetMapId(), p:GetZoneId(), p:GetAreaId(),
        n(p:GetX()), n(p:GetY()), n(p:GetZ()), string.format("%.2f", p:GetO() or 0),
        p:GetLevel(), p:GetClass(), p:GetRace(), p:GetGender(),
        math.floor(p:GetHealthPct() or 0), p:IsInCombat() and 1 or 0, p:IsDead() and 1 or 0,
        leader, q(p:GetGuildName()), now,
    }, ",") .. ")"
end

local COLS = "(guid,name,is_bot,map,zone,area,x,y,z,o,level,class,race,gender,hp,combat,dead,leader,guild,upd)"

local phase = 0

local function tick()
    local now = os.time()
    local rows = {}
    phase = (phase + 1) % BOT_STAFFEL
    for _, p in ipairs(GetPlayersInWorld() or {}) do
        -- Bots nur in ihrem Takt (SW_IsBot ist je GUID zwischengespeichert)
        if not (SW_IsBot and SW_IsBot(p)) or p:GetGUIDLow() % BOT_STAFFEL == phase then
            local ok, r = pcall(row, p, now)
            if ok then rows[#rows + 1] = r end
        end
    end
    for i = 1, #rows, BATCH do
        CharDBExecute("REPLACE INTO " .. TABLE .. " " .. COLS .. " VALUES " ..
            table.concat(rows, ",", i, math.min(i + BATCH - 1, #rows)))
    end
    -- Wer ausgeloggt ist, fällt nach ein paar Takten heraus (Bots werden nur alle 10 s erneuert → 20 s Luft)
    CharDBExecute("DELETE FROM " .. TABLE .. " WHERE upd < " .. (now - 2 * BOT_STAFFEL * LIVEMAP_INTERVAL / 1000))
end

CreateLuaEvent(tick, LIVEMAP_INTERVAL, 0)
print(">>>Skript: Livemap (Weltkarte) aktiv, alle " .. LIVEMAP_INTERVAL .. " ms")
