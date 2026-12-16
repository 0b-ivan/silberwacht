--[[
SW_Flotte – Ansagen, wenn die Bots mit Schiff und Zeppelin nach Nordend übersetzen (21.11.2026)

mod-playerbots (Patch 0045) trägt jeden Bot, der an einem Kai in Nordend anlegt, in acore_characters.sw_bot_ankunft ein
(welt = 2, art = 1 – „art = 0“ heißt: stand schon dort). Dieses Skript schaut jede Minute nach und sagt in der ersten Zeit
nach dem Wechsel an:
  * den Ersten, der in Nordend anlegt,
  * Meilensteine (10, 25, 50, 100, 200, 400, 800 Helden).
Was schon angesagt wurde, steht in sw_expedition_stand unter flotte_* (überlebt Neustarts). Nach 3 Tagen ist Ruhe.
Gegenstück zu SW_Expedition.lua (Dunkles Portal, welt = 1).
]]

local TAG = "[SW Flotte]"
local MEILENSTEINE = { 10, 25, 50, 100, 200, 400, 800 }
local RUHE_NACH = 3 * 24 * 3600

CharDBExecute([[CREATE TABLE IF NOT EXISTS sw_expedition_stand (
  k VARCHAR(32) NOT NULL PRIMARY KEY, v VARCHAR(64) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])

local stand = nil   -- { flotte_erster = 0/1, flotte_meilenstein = n }

local function tabelleDa()
  local q = CharDBQuery("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'sw_bot_ankunft'")
  return q and q:GetUInt32(0) > 0
end

local function laden()
  stand = { flotte_erster = 0, flotte_meilenstein = 0 }
  local q = CharDBQuery("SELECT k, v FROM sw_expedition_stand WHERE k LIKE 'flotte_%'")
  if q then
    repeat stand[q:GetString(0)] = tonumber(q:GetString(1)) or 0 until not q:NextRow()
  end
end

local function merken(k, v)
  stand[k] = v
  CharDBExecute("REPLACE INTO sw_expedition_stand (k, v) VALUES ('" .. k .. "', '" .. tostring(v) .. "')")
end

local function ansage(text)
  SendWorldMessage("|cff8fd3ff[Nordend]|r " .. text)
end

local function Takt()
  local ok, err = pcall(function()
    if not tabelleDa() then return end
    if not stand then laden() end
    local q = CharDBQuery("SELECT COUNT(*), MIN(zeit) FROM sw_bot_ankunft WHERE welt = 2 AND art = 1")
    if not q then return end
    local n, erste = q:GetUInt32(0), q:GetUInt32(1)
    if n == 0 then return end
    if os.time() - erste > RUHE_NACH then return end
    if (stand.flotte_erster or 0) == 0 then
      local e = CharDBQuery("SELECT c.name FROM sw_bot_ankunft a JOIN characters c ON c.guid = a.guid WHERE a.welt = 2 AND a.art = 1 ORDER BY a.zeit, a.guid LIMIT 1")
      if e then
        ansage("Die erste Flotte hat angelegt: " .. e:GetString(0) .. " betritt als Erster den Boden Nordends!")
        print(TAG .. " Erster in Nordend: " .. e:GetString(0))
      end
      merken("flotte_erster", 1)
    end
    for _, m in ipairs(MEILENSTEINE) do
      if n >= m and (stand.flotte_meilenstein or 0) < m then
        ansage(m .. " Helden sind schon nach Nordend übergesetzt. Valianzfeste, Valgarde, Kriegshymnenfeste und Vengeance Landing füllen sich!")
        print(TAG .. " Meilenstein " .. m)
        merken("flotte_meilenstein", m)
      end
    end
  end)
  if not ok then print(TAG .. " Fehler: " .. tostring(err)) end
end

CreateLuaEvent(Takt, 60000, 0)
print(TAG .. " geladen – sagt die Überfahrt nach Nordend an (sw_bot_ankunft welt 2)")
