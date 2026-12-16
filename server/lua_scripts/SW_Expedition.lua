--[[
SW_Expedition – Ansagen, wenn die Bots durchs Dunkle Portal ziehen (18.11.2026)

mod-playerbots (Patch 0021) trägt jeden Bot, der durchs Portal in die Scherbenwelt kommt, in
acore_characters.sw_bot_ankunft ein (welt = 1, art = 1 – „art = 0“ heißt: stand schon dort). Dieses Skript schaut jede
Minute nach und sagt in der ersten Zeit nach der Öffnung an:
  * den Ersten, der hindurchgeht,
  * Meilensteine (10, 25, 50, 100, 200, 400, 800 Helden).
Was schon angesagt wurde, steht in sw_expedition_stand (überlebt Neustarts). Nur Bots stehen in der Tabelle; Namen
von Bots dürfen genannt werden (wie im Zeitstrahl). Nach 3 Tagen ist Ruhe.
]]

local TAG = "[SW Expedition]"
local MEILENSTEINE = { 10, 25, 50, 100, 200, 400, 800 }
local RUHE_NACH = 3 * 24 * 3600

CharDBExecute([[CREATE TABLE IF NOT EXISTS sw_expedition_stand (
  k VARCHAR(32) NOT NULL PRIMARY KEY, v VARCHAR(64) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])

local stand = nil   -- { erster = 0/1, meilenstein = n, beginn = Unix-Zeit des ersten Durchgangs }

local function tabelleDa()
  local q = CharDBQuery("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'sw_bot_ankunft'")
  return q and q:GetUInt32(0) > 0
end

local function laden()
  stand = { erster = 0, meilenstein = 0, beginn = 0 }
  local q = CharDBQuery("SELECT k, v FROM sw_expedition_stand")
  if q then
    repeat stand[q:GetString(0)] = tonumber(q:GetString(1)) or 0 until not q:NextRow()
  end
end

local function merken(k, v)
  stand[k] = v
  CharDBExecute("REPLACE INTO sw_expedition_stand (k, v) VALUES ('" .. k .. "', '" .. tostring(v) .. "')")
end

local function ansage(text)
  SendWorldMessage("|cff9be25a[Expedition]|r " .. text)
end

local function Takt()
  local ok, err = pcall(function()
    if not tabelleDa() then return end
    if not stand then laden() end
    local q = CharDBQuery("SELECT COUNT(*), MIN(zeit) FROM sw_bot_ankunft WHERE welt = 1 AND art = 1")
    if not q then return end
    local n, erste = q:GetUInt32(0), q:GetUInt32(1)
    if n == 0 then return end
    if os.time() - erste > RUHE_NACH then return end
    if stand.erster == 0 then
      local e = CharDBQuery("SELECT c.name FROM sw_bot_ankunft a JOIN characters c ON c.guid = a.guid WHERE a.welt = 1 AND a.art = 1 ORDER BY a.zeit, a.guid LIMIT 1")
      if e then
        ansage(e:GetString(0) .. " ist als Erster durch das Dunkle Portal gezogen – die Expedition in die Scherbenwelt hat begonnen!")
        print(TAG .. " Erster durchs Portal: " .. e:GetString(0))
      end
      merken("erster", 1)
      merken("beginn", erste)
    end
    for _, m in ipairs(MEILENSTEINE) do
      if n >= m and (stand.meilenstein or 0) < m then
        ansage(m .. " Helden sind schon durch das Dunkle Portal gezogen. Ehrenfeste und Thrallmar füllen sich!")
        print(TAG .. " Meilenstein " .. m)
        merken("meilenstein", m)
      end
    end
  end)
  if not ok then print(TAG .. " Fehler: " .. tostring(err)) end
end

CreateLuaEvent(Takt, 60000, 0)
print(TAG .. " geladen – sagt den Zug durchs Dunkle Portal an (sw_bot_ankunft)")
