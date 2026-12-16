--
-- German Unity Core: Ereignis-Feed für die Weltkarte (Playermap 2.0, Website /karte/ und Dashboard "Live Map").
-- Sammelt, was in der Welt passiert, und schreibt es alle FLUSH_MS gebündelt in die Tabelle sw_livemap_feed
-- (InnoDB, überlebt Neustarts, wird auf KEEP_SECONDS gekürzt). Namen von Kreaturen und Quests löst die Website
-- deutsch aus der Welt-DB auf; hier stehen nur deren IDs.
--
-- Bei 400 Bots wäre "alles" zu viel; gefiltert wird so:
--   für alle:            Stufenaufstieg, seltene Gegner und Bosse getötet, PvP-Siege, Duelle, Erfolge
--   nur echte Spieler:   Elite getötet, Tod durch Kreaturen, Quest abgeschlossen, An- und Abmelden
--   Bots zusätzlich:     Niederlagen gegen Bosse und seltene Gegner ("defeat")
--
local FEED_ENABLED = true
local FLUSH_MS     = 5000
local MAX_PER_FLUSH = 40          -- mehr landet nicht in der DB (Schutz vor Fluten)
local KEEP_SECONDS = 24 * 3600
local TABLE        = "sw_livemap_feed"

if not FEED_ENABLED then return end

CharDBExecute([[CREATE TABLE IF NOT EXISTS ]] .. TABLE .. [[ (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ts INT UNSIGNED NOT NULL,
  type VARCHAR(16) NOT NULL,
  guid INT UNSIGNED NOT NULL,
  name VARCHAR(12) NOT NULL,
  is_bot TINYINT UNSIGNED NOT NULL,
  class TINYINT UNSIGNED NOT NULL,
  level TINYINT UNSIGNED NOT NULL,
  map SMALLINT UNSIGNED NOT NULL,
  zone INT UNSIGNED NOT NULL,
  x FLOAT NOT NULL, y FLOAT NOT NULL,
  target_entry INT UNSIGNED NOT NULL DEFAULT 0,
  target_guid INT UNSIGNED NOT NULL DEFAULT 0,
  target_name VARCHAR(80) NOT NULL DEFAULT '',
  target_bot TINYINT UNSIGNED NOT NULL DEFAULT 0,
  value INT NOT NULL DEFAULT 0,
  KEY ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])

local queue, dropped = {}, 0

local function q(s)
    return "'" .. tostring(s or ""):gsub("\\", "\\\\"):gsub("'", "''") .. "'"
end

local function isBot(p)
    return (SW_IsBot and SW_IsBot(p)) and 1 or 0
end

-- type, Spieler, Zusatzfelder {entry, tguid, tname, tbot, value}
local function push(kind, p, t)
    if SW_IsGeist and SW_IsGeist(p) then return end   -- Nachtspuk-Geister: keine Quests/Stufen/Tode im Feed
    if #queue >= MAX_PER_FLUSH then dropped = dropped + 1; return end
    t = t or {}
    local ok, row = pcall(function()
        return "(" .. table.concat({
            os.time(), q(kind), p:GetGUIDLow(), q(p:GetName()), isBot(p), p:GetClass(), p:GetLevel(),
            p:GetMapId(), p:GetZoneId(), string.format("%.1f", p:GetX()), string.format("%.1f", p:GetY()),
            t.entry or 0, t.tguid or 0, q(t.tname), t.tbot or 0, t.value or 0,
        }, ",") .. ")"
    end)
    if ok then queue[#queue + 1] = row end
end

local COLS = "(ts,type,guid,name,is_bot,class,level,map,zone,x,y,target_entry,target_guid,target_name,target_bot,value)"
local lastPrune = 0

local function flush()
    if #queue > 0 then
        CharDBExecute("INSERT INTO " .. TABLE .. " " .. COLS .. " VALUES " .. table.concat(queue, ","))
        queue = {}
    end
    local now = os.time()
    if now - lastPrune > 300 then
        CharDBExecute("DELETE FROM " .. TABLE .. " WHERE ts < " .. (now - KEEP_SECONDS))
        lastPrune = now
    end
end

-- 13: Stufe geändert
RegisterPlayerEvent(13, function(_, p, oldLevel)
    if p:GetLevel() > (oldLevel or 0) then push("level", p, { value = p:GetLevel() }) end
end)

-- 7: Kreatur getötet (Rang: 1 Elite, 2 seltene Elite, 3 Boss, 4 selten)
RegisterPlayerEvent(7, function(_, p, c)
    if not c then return end
    local rank = c:GetRank() or 0
    local boss = rank == 3 or c:IsDungeonBoss() or c:IsWorldBoss()
    local kind
    if boss then kind = "boss"
    elseif rank == 2 or rank == 4 then kind = "rare"
    elseif rank == 1 and isBot(p) == 0 then kind = "elite"
    end
    if kind then push(kind, p, { entry = c:GetEntry(), value = c:GetLevel() }) end
end)

-- 6: Spieler getötet (PvP)
RegisterPlayerEvent(6, function(_, killer, killed)
    -- Der Server meldet auch Tode durch sich selbst (Sturz, eigene Zauber) als "Spieler tötet Spieler"
    if not killed or not killer or killed:GetGUIDLow() == killer:GetGUIDLow() then return end
    push("pvp", killer, { tguid = killed:GetGUIDLow(), tname = killed:GetName(), tbot = isBot(killed), value = killed:GetLevel() })
end)

-- 8: von einer Kreatur getötet – echte Spieler immer; Bots nur gegen Bosse und seltene Gegner (Niederlagen)
RegisterPlayerEvent(8, function(_, c, p)
    if not p then return end
    if isBot(p) == 0 then
        push("death", p, { entry = c and c:GetEntry() or 0, value = c and c:GetLevel() or 0 })
        return
    end
    if not c then return end
    local rank = c:GetRank() or 0
    if rank >= 2 or c:IsDungeonBoss() or c:IsWorldBoss() then
        push("defeat", p, { entry = c:GetEntry(), value = c:GetLevel() })
    end
end)

-- 11: Duell beendet
RegisterPlayerEvent(11, function(_, winner, loser, kind)
    if not winner or not loser then return end
    push("duel", winner, { tguid = loser:GetGUIDLow(), tname = loser:GetName(), tbot = isBot(loser), value = kind or 0 })
end)

-- 45: Erfolg errungen
RegisterPlayerEvent(45, function(_, p, a)
    if not a then return end
    local name = a:GetName(3)
    if not name or name == "" then name = a:GetName() end
    push("achievement", p, { entry = a:GetId(), tname = name })
end)

-- 54: Quest abgeschlossen – nur echte Spieler
RegisterPlayerEvent(54, function(_, p, quest)
    if isBot(p) == 1 or not quest then return end
    push("quest", p, { entry = quest:GetId() })
end)

-- 3/4: An- und Abmelden – nur echte Spieler
RegisterPlayerEvent(3, function(_, p) if isBot(p) == 0 then push("login", p) end end)
RegisterPlayerEvent(4, function(_, p) if isBot(p) == 0 then push("logout", p) end end)

CreateLuaEvent(flush, FLUSH_MS, 0)
print(">>>Skript: LivemapFeed (Ereignisse für die Weltkarte) aktiv")
