--[[ Cains Brief „Was geschah, während Ihr fort wart“ (Arbeitsbrett SW-333, Epic SW-328 „Deckard Cain – Hüter der Welt“)

Kommt ein echter Spieler nach mindestens TAGE Tagen (je Konto gerechnet) wieder in die Welt, schreibt ihm Deckard Cain einen
Brief mit dem Wichtigsten seit dem letzten Besuch: Kapitelwechsel, Belagerungen, Erste, Wendepunkte, das jüngste Tagebuch –
und am Ende, wie es heute steht (Kapitel, Waage der Chronik).
  - Sätze: acore_characters.sw_cain_ereignis, alle 5 Minuten von der Website geschrieben (docker/cms/features/_cain.php),
    dort schon durch den Lore-Wächter gegangen (kein Bot, kein Server, keine Technik).
  - Letzter Besuch: sw_cain_gesehen (beim Ein- und Ausloggen), beim ersten Mal ersatzweise characters.logout_time des Kontos.
  - Einmal je Abwesenheit, nur für den ersten Charakter, der danach einloggt. Nie an Bots und Nachtspuk-Geister, nie an
    brandneue Konten (noch kein Besuch bekannt). Ohne Ereignisse seit dem letzten Besuch kein Brief.
Tabellen: sql/characters/2026-12-03-cain-brief.sql.
]]

local CAIN = 9520001      -- Deckard Cain (sql/world/2026-12-02-chronik.sql), Absender der Briefe
local TAGE = 3            -- ab so langer Abwesenheit schreibt Cain
local MAX_SAETZE = 5      -- Ereignisse je Brief (je Art höchstens JE_ART)
local JE_ART = 2
local ENDE = "|r"
local ARCHIV = "|cffe2b04a"  -- Goldton wie „Kapitel der Geschichte:“ (SW_Kapitel.lua); User 6.12.: „Cains Archiv:“ statt „Deckard Cain sagt:“

-- Tabellen wie sql/characters/2026-12-03-cain-brief.sql, falls das Skript vor dem nächsten Weltstart per .reload ale kommt
CharDBExecute("CREATE TABLE IF NOT EXISTS sw_cain_ereignis (id int unsigned NOT NULL AUTO_INCREMENT, ts int unsigned NOT NULL DEFAULT 0, "
  .. "art varchar(16) NOT NULL, gewicht tinyint unsigned NOT NULL DEFAULT 1, satz varchar(1000) NOT NULL, PRIMARY KEY (id), KEY ts (ts)) "
  .. "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")
CharDBExecute("CREATE TABLE IF NOT EXISTS sw_cain_gesehen (konto int unsigned NOT NULL, zuletzt int unsigned NOT NULL DEFAULT 0, "
  .. "brief int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (konto)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")

local function echt(p)
  return p and not (SW_IsBot and SW_IsBot(p)) and not (SW_IsGeist and SW_IsGeist(p))
end

-- Letzter Besuch des Kontos vor diesem Login (0 = unbekannt) und wann der letzte Brief kam. Maßgeblich ist sw_cain_gesehen;
-- nur ohne Eintrag zählt die Abmeldezeit der ANDEREN Charaktere – ein frisch angelegter Charakter trägt „jetzt“ ein und
-- hätte sonst jede Abwesenheit verdeckt (Test 03.12.).
local function vorher(konto, guid)
  local q = CharDBQuery("SELECT zuletzt, brief FROM sw_cain_gesehen WHERE konto = " .. konto)
  if q then return q:GetUInt32(0), q:GetUInt32(1) end
  local l = CharDBQuery("SELECT MAX(logout_time) FROM characters WHERE account = " .. konto .. " AND guid <> " .. guid)
  return l and l:GetUInt32(0) or 0, 0
end

-- Besuch merken, mit brief = Zeit des Briefs in derselben Anweisung (asynchron, Reihenfolge egal)
local function merken(konto, jetzt, brief)
  if brief then
    CharDBExecute(string.format("INSERT INTO sw_cain_gesehen (konto, zuletzt, brief) VALUES (%d, %d, %d) ON DUPLICATE KEY UPDATE zuletzt = VALUES(zuletzt), brief = VALUES(brief)", konto, jetzt, brief))
  else
    CharDBExecute(string.format("INSERT INTO sw_cain_gesehen (konto, zuletzt) VALUES (%d, %d) ON DUPLICATE KEY UPDATE zuletzt = VALUES(zuletzt)", konto, jetzt))
  end
end

local function saetze(seit)
  local out = {}
  local q = CharDBQuery(string.format([[SELECT satz FROM (
      SELECT ts, satz, gewicht FROM (
        SELECT ts, satz, gewicht, ROW_NUMBER() OVER (PARTITION BY art ORDER BY ts DESC) AS nr
        FROM sw_cain_ereignis WHERE art <> 'stand' AND ts > %d) a
      WHERE nr <= %d ORDER BY gewicht DESC, ts DESC LIMIT %d) b
    ORDER BY ts]], seit, JE_ART, MAX_SAETZE))
  if q then repeat out[#out + 1] = q:GetString(0) until not q:NextRow() end
  return out
end

local function stand()
  local out = {}
  local q = CharDBQuery("SELECT satz FROM sw_cain_ereignis WHERE art = 'stand' ORDER BY id")
  if q then repeat out[#out + 1] = q:GetString(0) until not q:NextRow() end
  return out
end

-- Gruß beim Login (SW-454): höchstens beim ersten Besuch des Tages, nie für brandneue Konten. Bevorzugt das wichtigste
-- Ereignis seit dem letzten Besuch, sonst der Stand („Seit 14 Tagen schreibe ich am Kapitel …“).
local MONATE = { "Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember" }
local function datum(t) local d = os.date("*t", t) return d.day .. ". " .. MONATE[d.month] end

local function gruss(zuletzt, jetzt)
  if zuletzt == 0 or os.date("%Y-%m-%d", zuletzt) == os.date("%Y-%m-%d", jetzt) then return nil end
  local q = CharDBQuery(string.format("SELECT satz FROM sw_cain_ereignis WHERE art <> 'stand' AND ts > %d ORDER BY gewicht DESC, ts DESC LIMIT 1", zuletzt))
  local satz = q and q:GetString(0)
  if satz then   -- „Am 5. Dezember …“ → „Heute …“ / „Gestern …“
    local heute, gestern = "Am " .. datum(jetzt), "Am " .. datum(jetzt - 86400)
    if satz:sub(1, #heute + 1) == heute .. " " then satz = "Heute" .. satz:sub(#heute + 1)
    elseif satz:sub(1, #gestern + 1) == gestern .. " " then satz = "Gestern" .. satz:sub(#gestern + 1) end
  else
    satz = stand()[1]
  end
  return satz
end

local function sagt(text) return ARCHIV .. "Cains Archiv:" .. ENDE .. " " .. text end

-- Brief prüfen und den Satz für den Login-Chat liefern (nil = Cain schweigt). Aufgerufen von LoginInformation_DE_DerWanderer.lua,
-- damit die Reihenfolge im Chat fest ist; ohne dieses Skript grüßt Cain über den eigenen Login-Handler unten.
function SW_CainLogin(p)
  if not echt(p) then return nil end
  local konto, jetzt = p:GetAccountId(), os.time()
  local zuletzt, brief = vorher(konto, p:GetGUIDLow())
  local liste = (zuletzt > 0 and jetzt - zuletzt >= TAGE * 86400 and brief < zuletzt) and saetze(zuletzt) or {}
  if #liste == 0 then
    merken(konto, jetzt)
    local g = gruss(zuletzt, jetzt)
    return g and sagt(g)
  end
  local tage = math.floor((jetzt - zuletzt) / 86400)
  local text = "Seid gegrüßt, " .. p:GetName() .. ".\n\n"   -- ein Brief: Anrede statt „Bleib eine Weile und hör zu“
    .. "Ihr wart " .. tage .. " Tage fort. Das ist inzwischen geschehen:\n\n"
  local tag                                   -- „Am 30. November … Am selben Tag …“ statt dreimal dasselbe Datum
  for _, s in ipairs(liste) do
    local d = s:match("^Am %d+%. [^%s]+")
    if d and d == tag then s = "Am selben Tag" .. s:sub(#d + 1) else tag = d end
    text = text .. "– " .. s .. "\n\n"
  end
  local heute = stand()
  if #heute > 0 then text = text .. table.concat(heute, " ") .. "\n\n" end
  text = text .. "Mehr erzähle ich Euch in Sturmwind oder Orgrimmar.\n\nGebt auf Euch acht.\n– Deckard Cain"
  if SendCreatureMail then   -- patches/pb/mod-ale/0002: Absender „Deckard Cain“ statt „Unbekannt“ (SW-335)
    SendCreatureMail("Was geschah, während Ihr fort wart", text, p:GetGUIDLow(), CAIN, 41)
  else
    SendMail("Was geschah, während Ihr fort wart", text, p:GetGUIDLow(), 0, 41)
  end
  merken(konto, jetzt, jetzt)
  print("[SW Cain] Brief an " .. p:GetName() .. ": " .. #liste .. " Ereignisse nach " .. tage .. " Tagen Abwesenheit")
  return sagt("Während Eurer Abwesenheit ist viel geschehen – eine Abschrift liegt in Eurem Briefkasten.")
end

RegisterPlayerEvent(3, function(_, p)                                                         -- PLAYER_EVENT_ON_LOGIN
  if SW_LoginInfoAktiv then return end   -- LoginInformation_DE_DerWanderer.lua ruft SW_CainLogin selbst
  local t = SW_CainLogin(p)
  if t then p:SendBroadcastMessage(t) end
end)
RegisterPlayerEvent(4, function(_, p) if echt(p) then merken(p:GetAccountId(), os.time()) end end) -- PLAYER_EVENT_ON_LOGOUT
