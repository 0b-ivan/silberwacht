--[[
  Wachdienst – Wachsoldaten, die Spieler auf der Website (/stadtwache/, features/wachdienst.php) in eine Hauptstadt schicken.

  Website und Spiel reden über die Charakter-DB:
    sw_wache_trupp   eine Zeile je Wachsoldat eines Kommandanten (user + slot). Die Website schreibt NUR die soll_*-Spalten
                      (+ name, kommandant, dienst, bis), dieses Skript NUR die ist_*-Spalten, guid/entry, Position und Kills.
    sw_wache_posten  feste Posten je Stadt (nr 0 = Kaserne), schreibt dieses Skript beim Laden – mit Gebietsnamen aus dem Spiel.
    sw_wache_log     Wachbericht (ausgerückt, Posten bezogen, Gegner erschlagen, gefallen …) für die Website.

  Ablauf je Soldat: Kaserne → (läuft per Navmesh) → Posten. Sein „Zuhause“ ist der Posten: nach einem Kampf kehrt er dorthin
  zurück. Verlegung in eine andere Stadt = Abzug + neu Ausrücken aus deren Kaserne. Dienstende = zurück in die Kaserne, dann weg.
  Gefallene bleiben für den Rest des Dienstes tot. Verschwindet ein Soldat (Gitter entladen, Neustart), stellt der Takt ihn neu auf.

  Kreaturen: Vorlagen 9510000 + Stadt (sql/world/2026-11-15-wachsoldaten.sql, Stufe 60). Fehlen sie noch (erst nach
  Worldserver-Neustart geladen), wird ersatzweise die echte Stadtwache der Stadt beschworen.
  Neu laden: SOAP „reload ale“ (tools/soap.sh "reload ale").
]]

local TAKT_MS        = 3000
local MAX_PRO_STADT  = 60     -- Sicherheitsgrenze, die Website begrenzt selbst schon
local ANKUNFT_YD     = 5
local NEU_LAUFEN_S   = 20     -- hängt ein Soldat, Laufbefehl so oft erneuern
local ABZUG_MAX_S    = 150    -- spätestens dann verschwindet ein abziehender Soldat
local ENTRY_BASIS    = 9510000
local LOCALE_DE      = 3
local T_TRUPP, T_POSTEN, T_LOG = "sw_wache_trupp", "sw_wache_posten", "sw_wache_log"
local MAX_HEER_PRO_STADT = 30 -- Soldaten aller Kriegsherren gleichzeitig in einer Belagerung
local SW_HEER_ENTRY = { A = 9510010, H = 9510011 } -- Allianz-Stadt wird von Horde-Kriegern angegriffen und umgekehrt
local MELDUNG_VORLAGE = false
local SIEGE_FRAKTIONEN = { [83] = true, [84] = true }  -- mod-city-siege gibt Angreifern nach der Einleitung 83/84

local STAEDTE = {
  [0] = { fraktion = 'A', map = 0, basis = 68, kaserne = {-8689.3, 323.2, 109.5},
    posten = {
      {-9070.56, 429.37, 94.06},
      {-8830.57, 624.65, 94.91},
      {-8869.63, 760.62, 98.50},
      {-8817.26, 956.38, 101.51},
      {-8760.37, 892.38, 102.60},
      {-8620.92, 777.78, 97.65},
      {-8400.78, 671.10, 95.90},
      {-8547.18, 466.92, 105.53},
    } },
  [1] = { fraktion = 'A', map = 0, basis = 5595, kaserne = {-5044.9, -1243.1, 507.8},
    posten = {
      {-5170.32, -653.19, 401.08},
      {-5166.93, -724.53, 450.22},
      {-5089.20, -754.40, 474.16},
      {-5027.60, -823.47, 496.04},
      {-4949.33, -874.67, 502.22},
      {-4876.93, -927.07, 502.07},
      {-4828.00, -1013.60, 502.75},
      {-4840.71, -1051.02, 502.75},
    } },
  [2] = { fraktion = 'A', map = 1, basis = 4262, kaserne = {9988.8, 2314.6, 1330.9},
    posten = {
      {9910.04, 1897.92, 1325.49},
      {9906.40, 2023.47, 1354.28},
      {9831.33, 2148.67, 1324.55},
      {9780.40, 2288.80, 1328.31},
      {9714.10, 2376.00, 1327.79},
      {9699.73, 2496.80, 1336.23},
      {9595.73, 2511.47, 1335.37},
      {9666.40, 2504.00, 1359.70},
    } },
  [3] = { fraktion = 'A', map = 530, basis = 16733, kaserne = {-4204.0, -11668.4, -98.8},
    posten = {
      {-4060.44, -12152.89, -0.36},
      {-3883.20, -12092.00, -0.76},
      {-3965.87, -11924.98, -0.11},
      {-4033.87, -11757.67, 4.05},
      {-4093.76, -11613.65, 15.43},
      {-4075.73, -11510.67, -10.63},
      {-4100.00, -11414.93, -104.76},
      {-4030.04, -11394.13, -132.69},
    } },
  [4] = { fraktion = 'H', map = 1, basis = 3296, kaserne = {1980.0, -4799.7, 56.1},
    posten = {
      {1426.18, -4364.05, 26.46},
      {1657.09, -4415.28, 17.77},
      {1728.06, -4477.64, 33.76},
      {1926.51, -4486.32, 24.88},
      {1844.84, -4411.77, 5.91},
      {1758.48, -4306.42, 7.81},
      {1890.68, -4285.49, 31.71},
      {1926.68, -4218.74, 42.17},
    } },
  [7] = { fraktion = 'H', map = 530, basis = 16222, kaserne = {9850.6, -7572.2, 19.3},
    posten = {
      {9258.67, -6997.33, 5.36},
      {9310.53, -7132.80, 17.54},
      {9382.58, -7245.51, 9.05},
      {9482.88, -7272.11, 14.96},
      {9694.93, -7301.87, 16.03},
      {9795.20, -7277.07, 26.96},
      {9885.33, -7168.00, 33.36},
      {9962.67, -7098.67, 48.30},
    } },
  [5] = { fraktion = 'H', map = 0, basis = 5624, kaserne = {1772.0, 414.0, -57.2},
    -- Aufzug 20655: Ziel auf der anderen Ebene -> Warteplatz vor der Tür, dort auf die andere Ebene (SW 16.11.)
    aufzug = { trenn = 7.1, unten = {1529.50, 240.80, -41.31}, oben = {1557.50, 240.80, 55.49} },
    posten = {
      {1929.80, 230.40, 48.41},
      {1749.33, 243.20, 62.39},
      {1630.67, 226.93, 63.19},
      {1555.47, 227.73, -42.41},
      {1527.60, 262.27, -61.43},
      {1455.73, 348.93, -61.45},
      {1380.27, 436.80, -52.28},
      {1306.01, 319.06, -59.22},
    } },
  [6] = { fraktion = 'H', map = 1, basis = 3084, kaserne = {-1452.0, -86.0, 159.1},
    -- Aufzug 4171: Ziel auf der anderen Ebene -> Warteplatz vor der Tür, dort auf die andere Ebene (SW 16.11.)
    aufzug = { trenn = 99.6, unten = {-1316.20, 180.80, 68.82}, oben = {-1308.40, 176.30, 130.39} },
    posten = {
      {-1518.13, 28.83, 15.00},
      {-1436.44, 96.00, 6.15},
      {-1393.78, 128.00, 20.50},
      {-1316.20, 180.80, 68.82},
      {-1290.00, 138.93, 131.40},
      {-1264.00, 53.87, 127.84},
      {-1273.16, 9.07, 130.02},
      {-1255.73, -73.47, 163.64},
    } },
}
-- Belagerungsroute je Stadt (mod-city-siege: Sammelplatz + Wegpunkte bis zum Stadtherrn) für die Soldaten der Kriegsherren
local ROUTE = {
  [0] = { sammel = {-9161.16, 353.37, 88.12}, wege = {
    {-9070.56, 429.37, 94.06},
    {-8883.58, 577.11, 93.98},
    {-8830.57, 624.65, 94.91},
    {-8846.97, 723.27, 98.11},
    {-8869.63, 760.62, 98.50},
    {-8824.29, 811.57, 99.70},
    {-8817.26, 956.38, 101.51},
    {-8760.37, 892.38, 102.60},
    {-8697.61, 865.26, 98.08},
    {-8620.92, 777.78, 97.65},
    {-8538.03, 688.95, 98.68},
    {-8400.78, 671.10, 95.90},
    {-8497.73, 542.96, 98.21},
    {-8547.18, 466.92, 105.53},
  } },
  [1] = { sammel = {-5174.09, -594.36, 397.85}, wege = {
    {-5170.32, -653.19, 401.08},
    {-5171.20, -687.73, 420.62},
    {-5166.93, -724.53, 450.22},
    {-5127.38, -747.73, 462.06},
    {-5089.20, -754.40, 474.16},
    {-5056.71, -780.44, 494.54},
    {-5027.60, -823.47, 496.04},
    {-4993.07, -863.73, 497.98},
    {-4949.33, -874.67, 502.22},
    {-4915.29, -884.71, 502.22},
    {-4876.93, -927.07, 502.07},
    {-4846.20, -961.80, 502.22},
    {-4828.00, -1013.60, 502.75},
    {-4814.13, -1047.73, 502.75},
    {-4840.71, -1051.02, 502.75},
  } },
  [2] = { sammel = {9887.36, 1856.49, 1317.14}, wege = {
    {9910.04, 1897.92, 1325.49},
    {9920.87, 1941.53, 1333.30},
    {9922.67, 1985.33, 1348.42},
    {9906.40, 2023.47, 1354.28},
    {9883.20, 2062.67, 1354.02},
    {9856.53, 2106.67, 1335.08},
    {9831.33, 2148.67, 1324.55},
    {9808.09, 2193.16, 1329.86},
    {9797.07, 2240.80, 1329.30},
    {9780.40, 2288.80, 1328.31},
    {9748.04, 2332.80, 1329.71},
    {9714.10, 2376.00, 1327.79},
    {9686.13, 2406.40, 1333.30},
    {9677.93, 2449.20, 1336.32},
    {9699.73, 2496.80, 1336.23},
    {9679.07, 2520.67, 1336.00},
    {9634.67, 2497.60, 1333.03},
    {9595.73, 2511.47, 1335.37},
    {9596.53, 2510.40, 1355.37},
    {9634.00, 2486.80, 1355.54},
    {9666.40, 2504.00, 1359.70},
  } },
  [3] = { sammel = {-4080.80, -12193.20, 1.71}, wege = {
    {-4060.44, -12152.89, -0.36},
    {-4014.40, -12134.40, 1.71},
    {-3957.96, -12128.36, 0.59},
    {-3913.07, -12118.53, -0.46},
    {-3883.20, -12092.00, -0.76},
    {-3891.60, -12040.33, -0.44},
    {-3904.00, -11989.33, 1.91},
    {-3928.00, -11957.87, -2.09},
    {-3965.87, -11924.98, -0.11},
    {-3989.33, -11890.13, 0.57},
    {-4003.53, -11844.73, 0.84},
    {-4019.20, -11804.27, 0.84},
    {-4033.87, -11757.67, 4.05},
    {-4045.87, -11703.47, 5.11},
    {-4058.40, -11658.13, 11.51},
    {-4093.76, -11613.65, 15.43},
    {-4124.44, -11569.78, 18.80},
    {-4142.53, -11525.87, 14.23},
    {-4111.91, -11510.49, 9.52},
    {-4075.73, -11510.67, -10.63},
    {-4043.02, -11482.49, -37.73},
    {-4032.00, -11445.33, -58.23},
    {-4064.80, -11418.93, -82.36},
    {-4100.00, -11414.93, -104.76},
    {-4141.33, -11429.87, -128.49},
    {-4125.60, -11394.40, -138.89},
    {-4086.13, -11396.40, -140.77},
    {-4030.04, -11394.13, -132.69},
  } },
  [4] = { sammel = {1250.33, -4412.59, 25.48}, wege = {
    {1426.18, -4364.05, 26.46},
    {1539.32, -4408.84, 12.25},
    {1657.09, -4415.28, 17.77},
    {1713.08, -4372.30, 28.90},
    {1728.06, -4477.64, 33.76},
    {1774.96, -4532.50, 25.69},
    {1926.51, -4486.32, 24.88},
    {1844.84, -4411.77, 5.91},
    {1802.93, -4304.78, -9.96},
    {1758.48, -4306.42, 7.81},
    {1780.20, -4234.99, 40.61},
    {1890.68, -4285.49, 31.71},
    {1931.49, -4285.40, 29.28},
    {1926.68, -4218.74, 42.17},
  } },
  [7] = { sammel = {9230.47, -6962.67, 5.00}, wege = {
    {9258.67, -6997.33, 5.36},
    {9273.87, -7049.33, 12.56},
    {9289.78, -7097.78, 15.91},
    {9310.53, -7132.80, 17.54},
    {9347.41, -7169.71, 14.26},
    {9384.53, -7204.27, 14.96},
    {9382.58, -7245.51, 9.05},
    {9412.27, -7271.20, 14.96},
    {9450.67, -7253.33, 16.03},
    {9482.88, -7272.11, 14.96},
    {9538.72, -7274.03, 14.70},
    {9593.69, -7278.49, 14.81},
    {9648.22, -7284.22, 14.91},
    {9694.93, -7301.87, 16.03},
    {9702.93, -7321.87, 12.30},
    {9745.78, -7306.13, 25.26},
    {9795.20, -7277.07, 26.96},
    {9821.87, -7237.96, 28.47},
    {9839.20, -7196.53, 32.30},
    {9885.33, -7168.00, 33.36},
    {9919.53, -7138.00, 48.83},
    {9955.73, -7100.80, 48.30},
    {9962.67, -7098.67, 48.30},
  } },
  [5] = { sammel = {1982.26, 226.67, 35.95}, wege = {
    {1929.80, 230.40, 48.41},
    {1877.33, 234.13, 61.32},
    {1835.07, 234.53, 60.86},
    {1795.20, 229.33, 61.32},
    {1749.33, 243.20, 62.39},
    {1710.93, 245.60, 63.19},
    {1668.80, 238.40, 63.19},
    {1630.67, 226.93, 63.19},
    {1586.40, 238.93, 60.79},
    {1557.50, 240.80, 55.49},
    {1529.50, 240.80, -41.31},
    {1555.47, 227.73, -42.41},
    {1588.53, 247.47, -51.48},
    {1569.87, 267.73, -59.01},
    {1527.60, 262.27, -61.43},
    {1494.80, 247.73, -61.61},
    {1466.40, 263.60, -61.61},
    {1473.33, 310.13, -56.54},
    {1455.73, 348.93, -61.45},
    {1450.67, 384.00, -58.14},
    {1423.07, 415.33, -55.78},
    {1380.27, 436.80, -52.28},
    {1340.53, 427.47, -55.48},
    {1312.53, 388.53, -63.66},
    {1307.47, 350.13, -63.74},
    {1306.01, 319.06, -59.22},
  } },
  [6] = { sammel = {-1558.61, -5.07, 5.38}, wege = {
    {-1518.13, 28.83, 15.00},
    {-1477.65, 62.73, 14.58},
    {-1436.44, 96.00, 6.15},
    {-1393.78, 128.00, 20.50},
    {-1354.67, 160.00, 44.32},
    {-1316.20, 180.80, 68.82},
    {-1308.40, 176.30, 130.39},
    {-1290.00, 138.93, 131.40},
    {-1275.20, 96.00, 129.17},
    {-1264.00, 53.87, 127.84},
    {-1273.16, 9.07, 130.02},
    {-1275.47, -35.20, 151.43},
    {-1255.73, -73.47, 163.64},
  } },
}

local THRON = { [0] = "Burg Sturmwind", [2] = "Tempel des Mondes", [4] = "Grommash-Feste", [7] = "Sonnenzornturm", [5] = "Königsviertel", [6] = "Cairne Bluthufs Zelt" }
-- Gebietsnamen, die nur die umgebende Zone nennen – für Posten in der Stadt nichtssagend
local ZONEN = { ["Orgrimmar"] = true, ["Sturmwind"] = true, ["Azurmythosinsel"] = true, ["Immersangwald"] = true, ["Dun Morogh"] = true,
  ["Teldrassil"] = true, ["Unterstadt"] = true, ["Tirisfal"] = true, ["Donnerfels"] = true, ["Mulgore"] = true, ["Durotar"] = true, ["Wald von Elwynn"] = true, ["Eisenschmiede"] = true, ["Die Exodar"] = true }
local STADTNAME = { [0] = "Sturmwind", [1] = "Eisenschmiede", [2] = "Darnassus", [3] = "Die Exodar", [4] = "Orgrimmar", [5] = "Unterstadt", [6] = "Donnerfels", [7] = "Silbermond" }

CharDBExecute([[CREATE TABLE IF NOT EXISTS ]] .. T_TRUPP .. [[ (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user INT UNSIGNED NOT NULL, slot TINYINT UNSIGNED NOT NULL, rolle VARCHAR(6) NOT NULL DEFAULT 'wache',
  name VARCHAR(40) NOT NULL DEFAULT '', kommandant VARCHAR(16) NOT NULL DEFAULT '', kguid INT UNSIGNED NOT NULL DEFAULT 0,
  dienst INT UNSIGNED NOT NULL DEFAULT 0, bis INT UNSIGNED NOT NULL DEFAULT 0,
  soll_city TINYINT UNSIGNED NOT NULL DEFAULT 0, soll_post TINYINT UNSIGNED NOT NULL DEFAULT 1, soll_aktiv TINYINT UNSIGNED NOT NULL DEFAULT 0,
  gesendet INT UNSIGNED NOT NULL DEFAULT 0, ist_dienst INT UNSIGNED NOT NULL DEFAULT 0, ist_zustand VARCHAR(10) NOT NULL DEFAULT '',
  ist_city TINYINT UNSIGNED NOT NULL DEFAULT 255, ist_post TINYINT UNSIGNED NOT NULL DEFAULT 0, wp TINYINT UNSIGNED NOT NULL DEFAULT 0,
  guid INT UNSIGNED NOT NULL DEFAULT 0, entry INT UNSIGNED NOT NULL DEFAULT 0,
  x FLOAT NOT NULL DEFAULT 0, y FLOAT NOT NULL DEFAULT 0,
  kills SMALLINT UNSIGNED NOT NULL DEFAULT 0, kills_bel SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  upd INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY user_slot (user, slot), KEY aktiv (soll_aktiv, ist_zustand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])
CharDBExecute([[CREATE TABLE IF NOT EXISTS ]] .. T_POSTEN .. [[ (
  city TINYINT UNSIGNED NOT NULL, nr TINYINT UNSIGNED NOT NULL, art VARCHAR(8) NOT NULL,
  name VARCHAR(64) NOT NULL, map SMALLINT UNSIGNED NOT NULL, x FLOAT NOT NULL, y FLOAT NOT NULL, z FLOAT NOT NULL,
  PRIMARY KEY (city, nr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])
CharDBExecute([[CREATE TABLE IF NOT EXISTS ]] .. T_LOG .. [[ (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user INT UNSIGNED NOT NULL, slot TINYINT UNSIGNED NOT NULL, rolle VARCHAR(6) NOT NULL DEFAULT 'wache',
  city TINYINT UNSIGNED NOT NULL DEFAULT 255, kommandant VARCHAR(16) NOT NULL DEFAULT '', kguid INT UNSIGNED NOT NULL DEFAULT 0,
  dienst INT UNSIGNED NOT NULL DEFAULT 0, ts INT UNSIGNED NOT NULL,
  art VARCHAR(10) NOT NULL, text VARCHAR(200) NOT NULL, KEY user_ts (user, ts), KEY ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4]])

local function q(s) return "'" .. tostring(s):gsub("\\", "\\\\"):gsub("'", "''") .. "'" end

-- ---------------------------------------------------------------- Posten mit Gebietsnamen aus dem Spiel
local POSTNAME = {}
local function gebiet(map, x, y, z)
  local ok, name = pcall(function()
    local m = GetMapById(map)
    if not m then return nil end
    local area = m:GetAreaId(x, y, z)
    if not area or area == 0 then return nil end
    local n = GetAreaName(area, LOCALE_DE)
    if not n or n == "" then n = GetAreaName(area) end
    return n
  end)
  return ok and name or nil
end
do
  local werte = {}
  for city, s in pairs(STAEDTE) do
    POSTNAME[city] = {}
    local k = s.kaserne
    POSTNAME[city][0] = "Kaserne" .. (function() local g = gebiet(s.map, k[1], k[2], k[3]); return g and (" (" .. g .. ")") or "" end)()
    werte[#werte + 1] = string.format("(%d,0,'kaserne',%s,%d,%.2f,%.2f,%.2f)", city, q(POSTNAME[city][0]), s.map, k[1], k[2], k[3])
    -- Namen nach der Rolle auf der Belagerungsroute; das Teilgebiet aus dem Spiel nur, wenn es mehr sagt als der Stadtname
    local anzahl = #s.posten
    local sperre = 0
    for nr, p in ipairs(s.posten) do
      local g = gebiet(s.map, p[1], p[2], p[3])
      local zusatz = (g and g ~= STADTNAME[city] and not ZONEN[g]) and g or nil
      if nr == 1 then zusatz = g ~= STADTNAME[city] and g or nil end
      local name
      if nr == 1 then name = "Vorposten " .. (zusatz or "vor dem Tor")
      elseif nr == 2 then name = "Stadttor" .. (zusatz and (" (" .. zusatz .. ")") or "")
      elseif nr == anzahl then name = "Thronwache" .. (THRON[city] and (" (" .. THRON[city] .. ")") or "")
      elseif nr == anzahl - 1 then name = "Vorhof der Thronwache"
      else sperre = sperre + 1; name = "Straßensperre " .. sperre .. (zusatz and (" (" .. zusatz .. ")") or "") end
      POSTNAME[city][nr] = name
      werte[#werte + 1] = string.format("(%d,%d,'posten',%s,%d,%.2f,%.2f,%.2f)", city, nr, q(name), s.map, p[1], p[2], p[3])
    end
  end
  for city, r in pairs(ROUTE) do
    local p = r.sammel
    werte[#werte + 1] = string.format("(%d,9,'lager',%s,%d,%.2f,%.2f,%.2f)", city, q("Sammelplatz der Belagerer"), STAEDTE[city].map, p[1], p[2], p[3])
  end
  CharDBExecute("REPLACE INTO " .. T_POSTEN .. " (city,nr,art,name,map,x,y,z) VALUES " .. table.concat(werte, ","))
end

-- Wachbericht; Rolle, Stadt und Kommandant stehen mit drin, damit Build und Kurier daraus Geschichten machen (wachdienst.php)
local function logbuch(row, art, text)
  local city = row.city or ((row.ist_city and row.ist_city ~= 255) and row.ist_city or row.soll_city) or 255
  CharDBExecute(string.format("INSERT INTO %s (user,slot,rolle,city,kommandant,kguid,dienst,ts,art,text) VALUES (%d,%d,%s,%d,%s,%d,%d,%d,%s,%s)",
    T_LOG, row.user, row.slot, q(row.rolle or (row.heer and "heer") or "wache"), city or 255, q(row.kommandant or ""), row.kguid or 0, row.dienst or 0,
    os.time(), q(art), q(text)))
end

local function setze(id, felder)
  local t = {}
  for k, v in pairs(felder) do t[#t + 1] = k .. "=" .. (type(v) == "string" and q(v) or tostring(v)) end
  CharDBExecute("UPDATE " .. T_TRUPP .. " SET " .. table.concat(t, ",") .. " WHERE id=" .. id)
end

-- ---------------------------------------------------------------- Kreaturen finden und beschwören
local KREATUR = {}     -- row.id → ObjectGuid
local NACH_GUID = {}   -- guidLow → { id, user, slot, name, city, post }
local MERKER = {}      -- row.id → { lauf = os.time() letzter Laufbefehl, abzug = os.time() }

local function finde(row)
  local g = KREATUR[row.id]
  if not g and row.guid > 0 and row.entry > 0 then g = GetUnitGUID(row.guid, row.entry) end
  if not g then return nil end
  local s = STAEDTE[row.ist_city]
  local m = s and GetMapById(s.map)
  local c = m and m:GetWorldObject(g)
  if c then KREATUR[row.id] = g end
  return c
end

local function vergiss(row)
  if row.guid > 0 then NACH_GUID[row.guid] = nil end
  KREATUR[row.id] = nil
  MERKER[row.id] = nil
end

local function beschwoere(row, city, x, y, z, festEntry)
  local s = STAEDTE[city]
  local o = math.random() * 6.28
  local jx, jy = x + math.cos(o) * 1.5, y + math.sin(o) * 1.5
  local entry = festEntry or (ENTRY_BASIS + city)
  local c = PerformIngameSpawn(1, entry, s.map, 0, jx, jy, z, o, false, 0)
  if not c and festEntry then return nil end
  if not c then
    entry = s.basis
    c = PerformIngameSpawn(1, entry, s.map, 0, jx, jy, z, o, false, 0)
  end
  if not c then return nil end
  local low = c:GetGUIDLow()
  KREATUR[row.id] = c:GetGUID()
  NACH_GUID[low] = { id = row.id, user = row.user, slot = row.slot, name = row.name, city = city, post = row.soll_post, kommandant = row.kommandant,
    heer = row.rolle == "heer", rolle = row.rolle, kguid = row.kguid, dienst = row.dienst }
  return c, low, entry
end

-- SW (16.11.): Unterstadt/Donnerfels – liegt das Ziel auf der anderen Ebene, erst zum Warteplatz vor der Aufzugstür
-- (STAEDTE[city].aufzug), dort auf die andere Ebene versetzen. Gibt das Laufziel zurück.
local function ueberAufzug(c, city, p)
  local a = STAEDTE[city] and STAEDTE[city].aufzug
  if not a or not p then return p end
  local cUnten, pUnten = c:GetZ() < a.trenn, p[3] < a.trenn
  if cUnten == pUnten then return p end
  local von, nach = cUnten and a.unten or a.oben, cUnten and a.oben or a.unten
  local dx, dy, dz = c:GetX() - von[1], c:GetY() - von[2], c:GetZ() - von[3]
  if math.sqrt(dx * dx + dy * dy + dz * dz) <= 6 then
    local o = math.random() * 6.28
    c:NearTeleport(nach[1] + math.cos(o) * 1.5, nach[2] + math.sin(o) * 1.5, nach[3], c:GetO())
    return p
  end
  return von
end

-- steht ein Soldat am Warteplatz und muss auf die andere Ebene? (dann sofort weiterschicken statt NEU_LAUFEN_S zu warten)
local function amAufzug(c, city, p)
  local a = STAEDTE[city] and STAEDTE[city].aufzug
  if not a or not p or (c:GetZ() < a.trenn) == (p[3] < a.trenn) then return false end
  local von = c:GetZ() < a.trenn and a.unten or a.oben
  local dx, dy, dz = c:GetX() - von[1], c:GetY() - von[2], c:GetZ() - von[3]
  return math.sqrt(dx * dx + dy * dy + dz * dz) <= 6
end

local function marsch(c, row, city, post)
  local p = (post == 0) and STAEDTE[city].kaserne or STAEDTE[city].posten[post]
  if not p then return end
  c:SetHomePosition(p[1], p[2], p[3], c:GetO())
  if not c:IsInCombat() then
    local z = ueberAufzug(c, city, p)
    c:SetWalk(false)
    c:MoveTo(1, z[1], z[2], z[3], true)
  end
  MERKER[row.id] = MERKER[row.id] or {}
  MERKER[row.id].lauf = os.time()
end

local function abstand(c, city, post)
  local p = (post == 0) and STAEDTE[city].kaserne or STAEDTE[city].posten[post]
  if not p then return 9999 end
  local dx, dy, dz = c:GetX() - p[1], c:GetY() - p[2], c:GetZ() - p[3]
  return math.sqrt(dx * dx + dy * dy + dz * dz)
end


-- ---------------------------------------------------------------- Heer eines Kriegsherrn
-- Läuft nur in der Kampfphase einer echten Belagerung (sw_livemap_events, geschrieben von mod-sw-livemap).
local function belagerungen()
  local out = {}
  local r = CharDBQuery("SELECT city, started FROM sw_livemap_events WHERE type='siege' AND active=1 AND cinematic=0 AND upd >= UNIX_TIMESTAMP() - 20")
  if r then repeat out[r:GetUInt32(0)] = r:GetUInt32(1) until not r:NextRow() end
  return out
end

local function heerZiel(city, wp)
  local w = ROUTE[city] and ROUTE[city].wege
  if not w or #w == 0 then return nil end
  return w[math.min(math.max(wp, 1), #w)], wp >= #w
end

local function heerLauf(c, row, city, wp)
  local p = heerZiel(city, wp)
  if not p then return end
  c:SetHomePosition(p[1], p[2], p[3], c:GetO())
  if not c:IsInCombat() then
    local z = ueberAufzug(c, city, p)
    c:SetWalk(false)
    c:MoveTo(2, z[1], z[2], z[3], true)
  end
  MERKER[row.id] = MERKER[row.id] or {}
  MERKER[row.id].lauf = os.time()
end

local function heerTakt(row, c, jetzt, belagert, proHeer, pos)
  local city = row.soll_city
  -- Marschbefehl gilt nur für die Belagerung, während der er gegeben wurde (nicht automatisch für die nächste)
  local aktiv = row.soll_aktiv == 1 and jetzt < row.bis and row.gesendet > 0 and belagert[city] and row.gesendet >= belagert[city] and ROUTE[city]
  if aktiv and row.ist_dienst ~= row.dienst then
    if c then c:DespawnOrUnsummon(0) end
    vergiss(row)
    setze(row.id, { ist_dienst = row.dienst, ist_zustand = "", ist_city = 255, wp = 0, guid = 0, entry = 0, kills = 0, kills_bel = 0, upd = jetzt })
    return
  end
  if not aktiv then
    -- Belagerung vorbei, Dienst zu Ende oder nicht (mehr) losgeschickt: Überlebende ziehen sich ins Heerlager zurück
    if row.ist_zustand == "gefallen" or row.ist_zustand == "" or row.ist_zustand == "lager" then return end
    if c then
      c:SendUnitSay("Rückzug! Zurück ins Heerlager!", 0)
      c:DespawnOrUnsummon(1500)
      logbuch(row, "abzug", row.name .. " zieht sich aus " .. STADTNAME[row.ist_city] .. " ins Heerlager zurück.")
    end
    vergiss(row)
    setze(row.id, { ist_zustand = "lager", guid = 0, entry = 0, upd = jetzt })
    return
  end
  if row.ist_zustand == "gefallen" then return end
  if not c then
    local neu = row.ist_zustand == "" or row.ist_zustand == "lager" or row.ist_city ~= city
    if neu and (proHeer[city] or 0) >= MAX_HEER_PRO_STADT then return end
    local wp = neu and 1 or math.max(row.wp, 1)
    local p = neu and ROUTE[city].sammel or heerZiel(city, wp)
    local entry = SW_HEER_ENTRY[STAEDTE[city].fraktion]
    local nc, low = beschwoere(row, city, p[1], p[2], p[3], entry)
    if not nc then
      if not MELDUNG_VORLAGE then print("[Wachdienst] Vorlage " .. entry .. " fehlt – erst nach Worldserver-Neustart geladen"); MELDUNG_VORLAGE = true end
      return
    end
    heerLauf(nc, row, city, wp)
    if neu then
      proHeer[city] = (proHeer[city] or 0) + 1
      nc:SendUnitSay("Für " .. (STAEDTE[city].fraktion == "A" and "die Horde" or "die Allianz") .. "! Auf Befehl von Kriegsherr " .. row.kommandant .. "!", 0)
      logbuch(row, "aus", row.name .. " stürmt vom Sammelplatz gegen " .. STADTNAME[city] .. ".")
    end
    setze(row.id, { ist_zustand = "angriff", ist_city = city, wp = wp, guid = low, entry = entry, x = nc:GetX(), y = nc:GetY(), upd = jetzt })
    return
  end
  local m = MERKER[row.id] or {}
  MERKER[row.id] = m
  local kampf = c:IsInCombat()
  local zustand = kampf and "kampf" or "angriff"
  local wp = math.max(row.wp, 1)
  if not kampf then
    local p, letzter = heerZiel(city, wp)
    local dx, dy, dz = c:GetX() - p[1], c:GetY() - p[2], c:GetZ() - p[3]
    if not letzter and math.sqrt(dx * dx + dy * dy + dz * dz) <= ANKUNFT_YD + 2 then
      wp = wp + 1
      heerLauf(c, row, city, wp)
    elseif jetzt - (m.lauf or 0) >= NEU_LAUFEN_S or amAufzug(c, city, p) then
      heerLauf(c, row, city, wp)
    end
  end
  if zustand ~= row.ist_zustand or wp ~= row.wp then setze(row.id, { ist_zustand = zustand, wp = wp, upd = jetzt }) end
  pos[#pos + 1] = { row.id, c:GetX(), c:GetY() }
end

-- ---------------------------------------------------------------- Takt
local function zeilen()
  local out = {}
  local r = CharDBQuery("SELECT id,user,slot,name,kommandant,dienst,bis,soll_city,soll_post,soll_aktiv,ist_dienst,ist_zustand,ist_city,ist_post,guid,entry,rolle,gesendet,wp,kguid FROM "
    .. T_TRUPP .. " WHERE soll_aktiv=1 OR ist_zustand NOT IN ('','abgezogen','gefallen','lager')")
  if not r then return out end
  repeat
    out[#out + 1] = { id = r:GetUInt32(0), user = r:GetUInt32(1), slot = r:GetUInt32(2), name = r:GetString(3), kommandant = r:GetString(4),
      dienst = r:GetUInt32(5), bis = r:GetUInt32(6), soll_city = r:GetUInt32(7), soll_post = r:GetUInt32(8), soll_aktiv = r:GetUInt32(9),
      ist_dienst = r:GetUInt32(10), ist_zustand = r:GetString(11), ist_city = r:GetUInt32(12), ist_post = r:GetUInt32(13),
      guid = r:GetUInt32(14), entry = r:GetUInt32(15), rolle = r:GetString(16), gesendet = r:GetUInt32(17), wp = r:GetUInt32(18), kguid = r:GetUInt32(19) }
  until not r:NextRow()
  return out
end

local function takt()
  local jetzt = os.time()
  local rows = zeilen()
  local proStadt, proHeer, pos = {}, {}, {}
  local belagert = belagerungen()
  for _, row in ipairs(rows) do
    local lebt = row.ist_zustand ~= "" and row.ist_zustand ~= "gefallen" and row.ist_zustand ~= "abgezogen" and row.ist_zustand ~= "lager"
    if lebt and row.rolle == "heer" then proHeer[row.ist_city] = (proHeer[row.ist_city] or 0) + 1
    elseif lebt then proStadt[row.ist_city] = (proStadt[row.ist_city] or 0) + 1 end
  end
  for _, row in ipairs(rows) do
    local ok, err = pcall(function()
      if row.rolle == "heer" then
        local hc = finde(row)
        if hc and hc:IsDead() then hc = nil end
        return heerTakt(row, hc, jetzt, belagert, proHeer, pos)
      end
      local aktiv = row.soll_aktiv == 1 and jetzt < row.bis and STAEDTE[row.soll_city] and STAEDTE[row.soll_city].posten[row.soll_post]
      local c = finde(row)
      if c and c:IsDead() then c = nil end
      if aktiv and row.ist_dienst ~= row.dienst then
        -- neuer Dienst für diesen Platz: alter Soldat (falls noch da) geht, Zähler von vorn
        if c then c:DespawnOrUnsummon(0) end
        vergiss(row)
        setze(row.id, { ist_dienst = row.dienst, ist_zustand = "", ist_city = 255, ist_post = 0, guid = 0, entry = 0, kills = 0, kills_bel = 0, upd = jetzt })
        return
      end
      if aktiv then
        if row.ist_zustand == "gefallen" then return end
        if c and row.ist_city ~= row.soll_city then
          c:SendUnitSay("Befehl erhalten – wir verlegen nach " .. STADTNAME[row.soll_city] .. "!", 0)
          c:DespawnOrUnsummon(2000)
          vergiss(row)
          logbuch(row, "verlegt", row.name .. " bricht nach " .. STADTNAME[row.soll_city] .. " auf.")
          setze(row.id, { ist_zustand = "verlegt", guid = 0, entry = 0, upd = jetzt })
          return
        end
        if not c then
          if (proStadt[row.soll_city] or 0) >= MAX_PRO_STADT and row.ist_city ~= row.soll_city then return end
          local s = STAEDTE[row.soll_city]
          local neu = row.ist_zustand == "" or row.ist_zustand == "verlegt" or row.ist_city ~= row.soll_city
          local p = neu and s.kaserne or s.posten[row.soll_post]
          local nc, low, entry = beschwoere(row, row.soll_city, p[1], p[2], p[3])
          if not nc then return end
          marsch(nc, row, row.soll_city, row.soll_post)
          if neu then
            proStadt[row.soll_city] = (proStadt[row.soll_city] or 0) + 1
            logbuch(row, "aus", row.name .. " rückt aus der Kaserne von " .. STADTNAME[row.soll_city] .. " aus – Ziel: " .. POSTNAME[row.soll_city][row.soll_post] .. ".")
          end
          setze(row.id, { ist_zustand = neu and "marsch" or "posten", ist_city = row.soll_city, ist_post = row.soll_post, guid = low, entry = entry,
            x = nc:GetX(), y = nc:GetY(), upd = jetzt })
          return
        end
        local m = MERKER[row.id] or {}
        MERKER[row.id] = m
        if row.ist_post ~= row.soll_post then
          marsch(c, row, row.soll_city, row.soll_post)
          if NACH_GUID[row.guid] then NACH_GUID[row.guid].post = row.soll_post end
          logbuch(row, "um", row.name .. " wird nach " .. POSTNAME[row.soll_city][row.soll_post] .. " umgestellt.")
          setze(row.id, { ist_zustand = "marsch", ist_post = row.soll_post, upd = jetzt })
          return
        end
        local kampf = c:IsInCombat()
        local zustand = row.ist_zustand
        if zustand == "marsch" and not kampf then
          if abstand(c, row.soll_city, row.soll_post) <= ANKUNFT_YD then
            zustand = "posten"
            c:SendUnitSay(row.name .. " meldet: Posten " .. POSTNAME[row.soll_city][row.soll_post] .. " bezogen, Kommandant " .. row.kommandant .. "!", 0)
            logbuch(row, "posten", row.name .. " hat den Posten " .. POSTNAME[row.soll_city][row.soll_post] .. " bezogen.")
          elseif jetzt - (m.lauf or 0) >= NEU_LAUFEN_S or
              amAufzug(c, row.soll_city, (row.soll_post == 0) and STAEDTE[row.soll_city].kaserne or STAEDTE[row.soll_city].posten[row.soll_post]) then
            marsch(c, row, row.soll_city, row.soll_post)
          end
        elseif zustand == "posten" and kampf then
          zustand = "kampf"
        elseif zustand == "kampf" and not kampf then
          zustand = abstand(c, row.soll_city, row.soll_post) <= ANKUNFT_YD * 2 and "posten" or "marsch"
          if zustand == "marsch" then marsch(c, row, row.soll_city, row.soll_post) end
        elseif zustand == "posten" and abstand(c, row.soll_city, row.soll_post) > ANKUNFT_YD * 4 then
          zustand = "marsch"
          marsch(c, row, row.soll_city, row.soll_post)
        end
        if zustand ~= row.ist_zustand then setze(row.id, { ist_zustand = zustand, upd = jetzt }) end
        pos[#pos + 1] = { row.id, c:GetX(), c:GetY() }
      else
        -- Dienstende oder abgezogen: zurück in die Kaserne, dann weg
        if row.ist_zustand == "gefallen" or row.ist_zustand == "abgezogen" then return end
        if not c then
          vergiss(row)
          setze(row.id, { ist_zustand = "abgezogen", guid = 0, upd = jetzt })
          return
        end
        local m = MERKER[row.id] or {}
        MERKER[row.id] = m
        if row.ist_zustand ~= "abzug" then
          c:SendUnitSay("Wachablösung! Zurück in die Kaserne.", 0)
          marsch(c, row, row.ist_city, 0)
          m.abzug = jetzt
          logbuch(row, "abzug", row.name .. " kehrt in die Kaserne zurück.")
          setze(row.id, { ist_zustand = "abzug", upd = jetzt })
        elseif abstand(c, row.ist_city, 0) <= ANKUNFT_YD * 2 or jetzt - (m.abzug or jetzt) >= ABZUG_MAX_S or not m.abzug then
          c:DespawnOrUnsummon(0)
          vergiss(row)
          setze(row.id, { ist_zustand = "abgezogen", guid = 0, upd = jetzt })
        else
          if jetzt - (m.lauf or 0) >= NEU_LAUFEN_S then marsch(c, row, row.ist_city, 0) end
          pos[#pos + 1] = { row.id, c:GetX(), c:GetY() }
        end
      end
    end)
    if not ok then print("[Wachdienst] Fehler bei Soldat " .. row.id .. ": " .. tostring(err)) end
  end
  if #pos > 0 then
    local cx, cy, ids = {}, {}, {}
    for _, p in ipairs(pos) do
      cx[#cx + 1] = string.format("WHEN %d THEN %.1f", p[1], p[2])
      cy[#cy + 1] = string.format("WHEN %d THEN %.1f", p[1], p[3])
      ids[#ids + 1] = p[1]
    end
    CharDBExecute("UPDATE " .. T_TRUPP .. " SET x = CASE id " .. table.concat(cx, " ") .. " ELSE x END, y = CASE id " .. table.concat(cy, " ")
      .. " ELSE y END, upd = " .. jetzt .. " WHERE id IN (" .. table.concat(ids, ",") .. ")")
  end
end

-- ---------------------------------------------------------------- Tod und Kills
local function beimTod(event, c, killer)
  local w = NACH_GUID[c:GetGUIDLow()]
  if not w then return end
  local wer = killer and killer:GetName() or "unbekannter Hand"
  if w.heer then logbuch(w, "tot", w.name .. " ist im Sturm auf " .. STADTNAME[w.city] .. " gefallen – durch " .. wer .. ".")
  else logbuch(w, "tot", w.name .. " ist bei " .. (POSTNAME[w.city] and POSTNAME[w.city][w.post] or STADTNAME[w.city]) .. " gefallen – durch " .. wer .. ".") end
  setze(w.id, { ist_zustand = "gefallen", upd = os.time() })
  NACH_GUID[c:GetGUIDLow()] = nil
  KREATUR[w.id] = nil
  c:DespawnOrUnsummon(30000)
end

local function beimSieg(event, c, opfer)
  local w = NACH_GUID[c:GetGUIDLow()]
  if not w or not opfer then return end
  -- Wache: zählt erschlagene Belagerer; Heer: alles, was es in der belagerten Stadt erschlägt, sind Verteidiger
  local belagerer = w.heer or ((not opfer:IsPlayer()) and SIEGE_FRAKTIONEN[opfer:GetFaction()] or false)
  CharDBExecute("UPDATE " .. T_TRUPP .. " SET kills = kills + 1" .. (belagerer and ", kills_bel = kills_bel + 1" or "") .. " WHERE id = " .. w.id)
  local wo = w.heer and ("in " .. STADTNAME[w.city]) or ("bei " .. (POSTNAME[w.city] and POSTNAME[w.city][w.post] or STADTNAME[w.city]))
  logbuch(w, belagerer and "sieg" or "kampf", w.name .. " hat " .. opfer:GetName() .. " " .. wo .. " niedergestreckt.")
end

for city, s in pairs(STAEDTE) do
  for _, e in ipairs({ ENTRY_BASIS + city, s.basis, ENTRY_BASIS + 10, ENTRY_BASIS + 11 }) do
    pcall(RegisterCreatureEvent, e, 4, beimTod)
    pcall(RegisterCreatureEvent, e, 3, beimSieg)
  end
end

-- Nach „reload ale“: noch lebende Soldaten über ihre gespeicherte GUID wiederfinden
for _, row in ipairs(zeilen()) do
  if row.guid > 0 then
    NACH_GUID[row.guid] = { id = row.id, user = row.user, slot = row.slot, name = row.name, city = row.ist_city, post = row.ist_post, kommandant = row.kommandant,
      heer = row.rolle == "heer", rolle = row.rolle, kguid = row.kguid, dienst = row.dienst }
  end
end

CreateLuaEvent(function() local ok, err = pcall(takt); if not ok then print("[Wachdienst] Takt: " .. tostring(err)) end end, TAKT_MS, 0)
print("[Wachdienst] bereit: " .. (function() local n = 0; for _ in pairs(STAEDTE) do n = n + 1 end; return n end)() .. " Städte")
