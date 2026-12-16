--[[ Die Totenpforte – eigener Inhalt (2026-11-11)
  Verwalter Caice (2307) in Todesend erzählt vom Mausoleum, gibt ab Stufe 10 die Quest 92300
  und öffnet die „Totenpforte“: Teleport in die Grüfte von Karazhan, Phase 2, Caice (92300)
  begleitet den Spieler. Ablauf unten: Hinterhalt → Grab → 3 Särge (Registerseiten) → Hedda.
  Datenbank: sql/world/2026-11-11-totenpforte.sql (IDs 92300–92303, Texte 923000–923011).
  Orte stehen in acore_world.sw_totenpforte_punkt und lassen sich im Spiel einmessen:
    .totenpforte liste | .totenpforte punkt <name> | .totenpforte test | .totenpforte raus
--]]
print(">>>Skript: Lade Totenpforte (Verwalter Caice)...")

-- Schalter: false = Caice in Todesend bleibt stumm (kein Dialog, keine Pforte). Die Quest ist dann
-- zusätzlich über die Tabelle disables gesperrt (sql/world/2026-11-11-totenpforte.sql).
-- Sicherheitsnetze (Login/Tod/Ausgang in der Gruft) und der GM-Befehl .totenpforte bleiben aktiv.
local AKTIV = false
if not AKTIV then print("[Totenpforte] abgeschaltet (AKTIV = false)") end

local CAICE        = 2307
local BEGLEITER    = 92300
local GEBEINE      = 92301
local FLUECHTLING  = 92302
local HEDDA        = 92303
local SARG         = 92300
local SEITE        = 92300
local QUEST        = 92300
local MINDESTSTUFE = 10
local PHASE        = 2
local MAP          = 0

local TXT = { hallo = 923000, mausoleum = 923001, seuche = 923002, zuGruen = 923003,
              bereit = 923004, erledigt = 923005, kratzen = 923006,
              unten = 923010, heimweg = 923011 }

-- Quest-Status (AzerothCore): 0 none, 1 complete, 3 incomplete, 5 failed, 6 rewarded
local Q_COMPLETE, Q_INCOMPLETE, Q_REWARDED = 1, 3, 6

-- --------------------------------------------------------------------- Orte
local P = {
  ankunft    = { -11251.3, -1525.8, 3.2, 0 },
  hinterhalt = { -11213.0, -1524.0, 3.2, 0 },
  grab       = { -11200.2, -1546.5, 3.2, 0 },
  sarg1      = { -11248.5, -1569.4, 3.2, 0 },
  sarg2      = { -11188.7, -1562.6, 3.2, 0 },
  sarg3      = { -11201.6, -1521.3, 3.2, 0 },
  kammer     = { -11238.6, -1547.1, 3.2, 0 },
  rueckkehr  = {   1702.0,  1556.0, 124.0, 3.14 },
}

local function PunkteLaden()
  local q = WorldDBQuery("SELECT name, x, y, z, o FROM sw_totenpforte_punkt")
  if not q then return end
  repeat
    P[q:GetString(0)] = { q:GetFloat(1), q:GetFloat(2), q:GetFloat(3), q:GetFloat(4) }
  until not q:NextRow()
end
PunkteLaden()

local function InGruft(obj)
  if obj:GetMapId() ~= MAP then return false end
  local x, y, z = obj:GetX(), obj:GetY(), obj:GetZ()
  return x > -11330 and x < -10950 and y > -2100 and y < -1380 and z < 30
end

-- Umgebung der Grüfte im Gebirgspass (Treppe aus dem „Keller des Meisters“ hinauf zum Turm).
-- Wer in Phase 2 hier außerhalb der Gruft steht, ist zu Fuß hinausgegangen.
local function NaheGruft(obj)
  if obj:GetMapId() ~= MAP then return false end
  local x, y = obj:GetX(), obj:GetY()
  return x > -11500 and x < -10700 and y > -2400 and y < -1300
end

local function Dist(obj, p)
  local dx, dy, dz = obj:GetX() - p[1], obj:GetY() - p[2], obj:GetZ() - p[3]
  return math.sqrt(dx * dx + dy * dy + dz * dz)
end

-- --------------------------------------------------------------------- Zustand pro Spieler
-- S[guidLow] = { stufe, caice = guid, gegner = {guid...}, seiten, boss = guid }
local S = {}
local BOSS_ZU_SPIELER = {}

local function Sag(c, text)  if c then c:SendUnitSay(text, 0) end end
local function Ruf(c, text)  if c then c:SendUnitYell(text, 0) end end

local function Begleiter(player)
  local st = S[player:GetGUIDLow()]
  if not st or not st.caice then return nil end
  return player:GetMap():GetWorldObject(st.caice)
end

local function AlleTot(player, liste)
  local map = player:GetMap()
  for _, g in ipairs(liste or {}) do
    local c = map:GetWorldObject(g)
    if c and c:IsAlive() then return false end
  end
  return true
end

local function Aufraeumen(player)
  local st = S[player:GetGUIDLow()]
  if st then
    local map = player:GetMap()
    if st.caice then local c = map:GetWorldObject(st.caice); if c then c:DespawnOrUnsummon(0) end end
    for _, g in ipairs(st.gegner or {}) do
      local c = map:GetWorldObject(g); if c then c:DespawnOrUnsummon(0) end
    end
    if st.boss then
      BOSS_ZU_SPIELER[st.boss] = nil
      local c = map:GetWorldObject(st.boss); if c then c:DespawnOrUnsummon(0) end
    end
  end
  S[player:GetGUIDLow()] = nil
end

local function NachHause(player)
  Aufraeumen(player)
  player:SetPhaseMask(1, true)
  local r = P.rueckkehr
  player:Teleport(MAP, r[1], r[2], r[3], r[4])
end

local function Gegner(player, entry, p, n, radius)
  local st = S[player:GetGUIDLow()]
  for i = 1, n do
    local a = (i / n) * 2 * math.pi
    local c = player:SpawnCreature(entry, p[1] + math.cos(a) * radius, p[2] + math.sin(a) * radius,
                                   p[3] + 0.5, a + math.pi, 2, 600000)
    if c then
      table.insert(st.gegner, c:GetGUID())
      c:AttackStart(player)
    end
  end
end

-- --------------------------------------------------------------------- Ablauf (1-s-Takt am Begleiter)
local SEITEN_SATZ = {
  [1] = "Das ist meine Handschrift! „Ostwald, Müller. Mit Frau Grete und den Kindern Jan und Lieschen.“",
  [2] = "„Pater Lindhorst, der die Totenglocke läutete.“ Ich höre sie noch, diese Glocke ...",
  [3] = "„Hedda Brandt. Fürchtet die Dunkelheit.“ ... Nein. Bitte nicht sie.",
}

local function Takt(eventId, delay, repeats, caice)
  local pg = caice:GetData("tp_spieler")
  local player = pg and GetPlayerByGUID(pg)
  if player and player:IsInWorld() and not player:IsAlive() then return end -- Tod: Rückholung abwarten
  if player and player:IsInWorld() and not InGruft(player) and NaheGruft(player)
     and player:GetPhaseMask() == PHASE then
    player:SendAreaTriggerMessage("Die Totenpforte bringt Euch zurück nach Todesend.")
    NachHause(player)
    return
  end
  if not player or not player:IsInWorld() or player:GetMapId() ~= MAP or not InGruft(player) then
    if player and S[player:GetGUIDLow()] then
      S[player:GetGUIDLow()] = nil
      player:SetPhaseMask(1, true)
    end
    caice:DespawnOrUnsummon(0)
    return
  end
  local st = S[player:GetGUIDLow()]
  if not st then caice:DespawnOrUnsummon(0); return end

  -- im Kampf helfen
  if player:IsInCombat() and player:GetVictim() and player:GetVictim():IsAlive() then
    if not caice:IsInCombat() then caice:AttackStart(player:GetVictim()) end
    return
  end
  if caice:IsInCombat() then return end

  -- hinterherlaufen, außer wenn er gerade am Grab kniet; hängt er fest (kein Navmesh), holt er auf
  local d = caice:GetDistance(player)
  if d > 25 then
    caice:NearTeleport(player:GetX() + 1.5, player:GetY() + 1.5, player:GetZ(), player:GetO())
    caice:MoveFollow(player, 2.5, math.pi * 0.75)
  elseif st.stufe ~= "grab" and d > 7 then
    caice:MoveFollow(player, 2.5, math.pi * 0.75)
  end

  local seiten = player:GetItemCount(SEITE)

  if st.stufe == "ankunft" then
    if Dist(player, P.hinterhalt) < 14 then
      st.stufe = "hinterhalt"
      Ruf(caice, "Klappernde Gebeine! Das sind nicht meine Leute – die hat der Turm hier unten vergessen!")
      Gegner(player, GEBEINE, P.hinterhalt, 3, 3)
    end

  elseif st.stufe == "hinterhalt" then
    if AlleTot(player, st.gegner) then
      st.stufe = "grab"; st.gegner = {}
      Sag(caice, "Kommt. Hier drüben hat Lady Morvanne gelegen.")
      caice:MoveTo(1, P.grab[1], P.grab[2], P.grab[3], true)
      st.warte = 6
    end

  elseif st.stufe == "grab" then
    st.warte = st.warte - 1
    if st.warte == 0 then
      caice:SetStandState(8) -- knien
      Sag(caice, "Der Sarg ist offen ... und leer. Jemand hat sie fortgeschafft.")
    elseif st.warte == -4 then
      caice:SetStandState(0)
      Sag(caice, "Durchsucht die alten Särge. Meine Registerseiten müssen hier unten irgendwo sein.")
      for i = 1, 3 - math.min(seiten, 3) do
        local p = P["sarg" .. i]
        player:SummonGameObject(SARG, p[1], p[2], p[3], p[4], 1800)
      end
      st.seiten = seiten
      st.stufe = "suche"
    end

  elseif st.stufe == "suche" then
    if seiten > (st.seiten or 0) then
      for i = (st.seiten or 0) + 1, math.min(seiten, 3) do Sag(caice, SEITEN_SATZ[i]) end
      st.seiten = seiten
    end
    if seiten >= 3 then
      st.stufe = "abstieg"
      Sag(caice, "Hört Ihr das? Das Kratzen. Es kommt von unten, vom alten Brunnen ... Gehen wir hinunter.")
    end

  elseif st.stufe == "abstieg" then
    if Dist(player, P.kammer) < 18 then
      st.stufe = "vor_hedda"; st.warte = 3
      Sag(caice, "Hier. Die Wand ... sie ist frisch vermauert.")
    end

  elseif st.stufe == "vor_hedda" then
    st.warte = st.warte - 1
    if st.warte == 0 then
      local k = P.kammer
      local b = player:SpawnCreature(HEDDA, k[1], k[2], k[3] + 0.5, k[4], 2, 900000)
      if b then
        st.boss = b:GetGUID()
        BOSS_ZU_SPIELER[b:GetGUID()] = player:GetGUID()
        Ruf(b, "CAICE! Du hast den Schlüssel umgedreht. Ich habe es gehört. Jeden Tag habe ich es gehört!")
        b:AttackStart(player)
      end
      Ruf(caice, "Hedda! Ich wollte euch retten!")
      st.stufe = "hedda"
    end

  elseif st.stufe == "hedda" then
    local b = st.boss and player:GetMap():GetWorldObject(st.boss)
    if not b or not b:IsAlive() then
      st.stufe = "danach"; st.warte = 3
    end

  elseif st.stufe == "danach" then
    st.warte = st.warte - 1
    if st.warte == 2 then
      Sag(caice, "Ostwald. Grete. Jan und Lieschen. Pater Lindhorst. Hedda.")
    elseif st.warte == 0 then
      Sag(caice, "Ich sage euch eure Namen. Ihr dürft jetzt schlafen.")
      st.stufe = "fertig"
    end
  end
end

-- --------------------------------------------------------------------- Hinunter
local function Hinunter(player)
  Aufraeumen(player)
  local a = P.ankunft
  player:Teleport(MAP, a[1], a[2], a[3], a[4])
  local pg = player:GetGUID()
  CreateLuaEvent(function()
    local pl = GetPlayerByGUID(pg)
    if not pl or not InGruft(pl) then return end
    pl:SetPhaseMask(PHASE, true)
    local c = pl:SpawnCreature(BEGLEITER, pl:GetX() + 1.5, pl:GetY() + 1.5, pl:GetZ(), pl:GetO(), 8, 0)
    if not c then return end
    c:SetData("tp_spieler", pg)
    S[pl:GetGUIDLow()] = { stufe = "ankunft", caice = c:GetGUID(), gegner = {} }
    local qs = pl:GetQuestStatus(QUEST)
    if qs == Q_COMPLETE or qs == Q_REWARDED then
      S[pl:GetGUIDLow()].stufe = "fertig"
      Sag(c, "Es ist still hier unten. So still, wie es sein soll.")
    elseif pl:GetItemCount(SEITE) >= 3 then
      S[pl:GetGUIDLow()].stufe = "abstieg"
      Sag(c, "Die Seiten habt Ihr. Das Kratzen kommt von unten, vom alten Brunnen.")
    else
      Sag(c, "Riecht Ihr das? Kerzenwachs und Staub. Genau wie damals ... nur hat jemand die Kerzen ausgelöscht.")
    end
    c:MoveFollow(pl, 2.5, math.pi * 0.75)
    c:RegisterEvent(Takt, 1000, 0)
  end, 1500, 1)
end

-- --------------------------------------------------------------------- Gossip: Caice in Todesend
local function CaiceHallo(event, player, creature)
  player:GossipClearMenu()
  local qs = player:GetQuestStatus(QUEST)
  if player:GetLevel() >= MINDESTSTUFE then player:GossipAddQuests(creature) end
  player:GossipMenuAddItem(0, "Was hat es mit diesem Mausoleum auf sich?", 0, 1)
  player:GossipMenuAddItem(0, "Ich höre ein Kratzen hinter der Tür.", 0, 3)
  if qs == Q_INCOMPLETE then
    player:GossipMenuAddItem(0, "Öffnet die Totenpforte. Ich bin bereit.", 0, 10)
  end
  local text = TXT.hallo
  if qs == Q_REWARDED then text = TXT.erledigt end
  player:GossipSendMenu(text, creature)
end

local function CaiceWahl(event, player, creature, sender, intid, code)
  player:GossipClearMenu()
  if intid == 1 then
    player:GossipMenuAddItem(0, "Und was geschah, als die Seuche kam?", 0, 2)
    player:GossipSendMenu(TXT.mausoleum, creature)
  elseif intid == 2 then
    player:GossipMenuAddItem(0, "Ich höre ein Kratzen hinter der Tür.", 0, 3)
    player:GossipSendMenu(TXT.seuche, creature)
  elseif intid == 3 then
    if player:GetLevel() < MINDESTSTUFE then
      player:GossipSendMenu(TXT.zuGruen, creature)
    else
      player:GossipAddQuests(creature)
      local qs = player:GetQuestStatus(QUEST)
      if qs == Q_INCOMPLETE then
        player:GossipMenuAddItem(0, "Öffnet die Totenpforte. Ich bin bereit.", 0, 10)
      end
      player:GossipSendMenu(qs == Q_REWARDED and TXT.erledigt or TXT.kratzen, creature)
    end
  elseif intid == 10 then
    if player:GetQuestStatus(QUEST) ~= Q_INCOMPLETE or player:GetLevel() < MINDESTSTUFE then
      player:GossipComplete(); return
    end
    if player:IsInCombat() then
      player:SendAreaTriggerMessage("Im Kampf öffnet Caice die Pforte nicht.")
      player:GossipComplete(); return
    end
    player:GossipComplete()
    creature:SendUnitSay("Bleibt dicht bei mir. Was immer da unten ist – es kennt meinen Namen.", 0)
    creature:PerformEmote(16) -- knien/hantieren am Schloss
    Hinunter(player)
    return
  end
end

local function CaiceQuestAngenommen(event, player, creature, quest)
  if quest:GetId() == QUEST then
    creature:SendUnitSay("Danke. Sagt mir, wenn Ihr bereit seid. Ich schließe dann auf.", 0)
  end
end

if AKTIV then
  RegisterCreatureGossipEvent(CAICE, 1, CaiceHallo)
  RegisterCreatureGossipEvent(CAICE, 2, CaiceWahl)
  RegisterCreatureEvent(CAICE, 31, CaiceQuestAngenommen)
end

-- --------------------------------------------------------------------- Gossip: Caice in der Gruft
local function BegleiterHallo(event, player, creature)
  player:GossipClearMenu()
  player:GossipMenuAddItem(0, "Bringt mich zurück nach Todesend.", 0, 1)
  local st = S[player:GetGUIDLow()]
  player:GossipSendMenu((st and st.stufe == "fertig") and TXT.heimweg or TXT.unten, creature)
end

local function BegleiterWahl(event, player, creature, sender, intid, code)
  player:GossipComplete()
  if intid == 1 then
    if player:IsInCombat() then
      player:SendAreaTriggerMessage("Nicht mitten im Kampf!")
      return
    end
    NachHause(player)
  end
end

-- Neue Kreaturen kennt der Weltserver erst nach einem Neustart; vorher nicht abbrechen.
local function Sicher(f, ...)
  local ok, err = pcall(f, ...)
  if not ok then print("[Totenpforte] " .. tostring(err) .. " (Weltserver-Neustart nötig)") end
end

Sicher(RegisterCreatureGossipEvent, BEGLEITER, 1, BegleiterHallo)
Sicher(RegisterCreatureGossipEvent, BEGLEITER, 2, BegleiterWahl)

-- --------------------------------------------------------------------- Hedda Brandt
local function HeddaSchattenblitz(eventId, delay, repeats, b)
  if not b:IsInCombat() then return end
  local v = b:GetVictim()
  if v then b:CastSpell(v, 705, false) end -- Schattenblitz Rang 2
end

local function HeddaKampf(event, b, target)
  b:SetData("tp_klage", 0)
  b:RegisterEvent(HeddaSchattenblitz, 7000, 0)
end

local function HeddaSchaden(event, b, attacker, damage)
  if b:GetData("tp_klage") == 0 and b:GetHealthPct() < 50 then
    b:SetData("tp_klage", 1)
    b:SendUnitYell("Wir haben an die Tür geklopft, bis unsere Finger brachen!", 0)
    for i = 1, 2 do
      local a = i * math.pi
      local c = b:SpawnCreature(FLUECHTLING, b:GetX() + math.cos(a) * 5, b:GetY() + math.sin(a) * 5,
                                b:GetZ() + 0.5, 0, 2, 300000)
      if c and attacker then c:AttackStart(attacker) end
    end
  end
end

local function HeddaRuecksetzen(event, b)
  b:RemoveEvents()
  b:SetData("tp_klage", 0)
end

local function HeddaTot(event, b, killer)
  b:RemoveEvents()
  b:SendUnitSay("Er ... hat uns ... nicht vergessen ...?", 0)
  local pg = BOSS_ZU_SPIELER[b:GetGUID()]
  BOSS_ZU_SPIELER[b:GetGUID()] = nil
  local player = pg and GetPlayerByGUID(pg)
  if player then
    -- Gutschrift auch, falls der Begleiter den letzten Schlag hatte
    if player:GetQuestStatus(QUEST) == Q_INCOMPLETE then player:KilledMonsterCredit(HEDDA) end
    local c = Begleiter(player)
    if c then c:SendUnitSay("Nie, Hedda. Nie.", 0) end
  end
end

Sicher(RegisterCreatureEvent, HEDDA, 1, HeddaKampf)
Sicher(RegisterCreatureEvent, HEDDA, 9, HeddaSchaden)
Sicher(RegisterCreatureEvent, HEDDA, 2, HeddaRuecksetzen)
Sicher(RegisterCreatureEvent, HEDDA, 4, HeddaTot)

-- --------------------------------------------------------------------- Sicherheitsnetze
-- Wer in der Gruft einloggt (Absturz, Ausloggen unten), landet wieder bei Caice in Todesend.
RegisterPlayerEvent(3, function(event, player)
  if InGruft(player) then
    CreateLuaEvent(function()
      local pl = GetPlayerByGUID(player:GetGUID())
      if pl then pl:SetPhaseMask(1, true); local r = P.rueckkehr; pl:Teleport(MAP, r[1], r[2], r[3], r[4]) end
    end, 2000, 1)
  end
end)

RegisterPlayerEvent(4, function(event, player) Aufraeumen(player) end)

-- Wer die Gruft auf anderem Weg verlässt (Ruhestein, Teleport), kommt zurück in Phase 1.
RegisterPlayerEvent(27, function(event, player, newZone, newArea)
  if player:GetPhaseMask() == PHASE and player:IsAlive() and not InGruft(player) then
    if NaheGruft(player) then
      player:SendAreaTriggerMessage("Die Totenpforte bringt Euch zurück nach Todesend.")
      NachHause(player)
    else
      Aufraeumen(player)
      player:SetPhaseMask(1, true)
    end
  end
end)

-- Tod in der Gruft: Caice zieht einen zurück an den Eingang, statt auf den Friedhof im Gebirgspass.
RegisterPlayerEvent(8, function(event, killer, player)
  if not InGruft(player) or player:GetPhaseMask() ~= PHASE then return end
  local pg = player:GetGUID()
  CreateLuaEvent(function()
    local pl = GetPlayerByGUID(pg)
    if not pl or pl:IsAlive() then return end
    pl:ResurrectPlayer(50, false)
    local a = P.ankunft
    pl:Teleport(MAP, a[1], a[2], a[3], a[4])
    CreateLuaEvent(function()
      local p2 = GetPlayerByGUID(pg)
      if p2 then
        p2:SetPhaseMask(PHASE, true)
        local c = Begleiter(p2)
        if c then
          c:NearTeleport(a[1] + 1.5, a[2] + 1.5, a[3], a[4])
          c:SendUnitSay("Noch nicht. Die Gruft bekommt Euch nicht – nicht, solange ich den Schlüssel habe.", 0)
        end
      end
    end, 1500, 1)
  end, 4000, 1)
end)

-- --------------------------------------------------------------------- GM-Befehl
RegisterPlayerEvent(42, function(event, player, command)
  local cmd, rest = command:match("^(%S+)%s*(.*)$")
  if cmd ~= "totenpforte" then return end
  if not player then print("[Totenpforte] nur im Spiel"); return false end
  if player:GetGMRank() < 2 then return end
  local sub, name = rest:match("^(%S*)%s*(%S*)")
  if sub == "punkt" and name ~= "" then
    local x, y, z, o = player:GetX(), player:GetY(), player:GetZ(), player:GetO()
    WorldDBExecute(string.format(
      "REPLACE INTO sw_totenpforte_punkt (name,x,y,z,o) VALUES ('%s',%.2f,%.2f,%.2f,%.3f)",
      name:gsub("[^%w_]", ""), x, y, z, o))
    P[name] = { x, y, z, o }
    player:SendBroadcastMessage(string.format("Totenpforte: Punkt %s = %.1f %.1f %.1f", name, x, y, z))
  elseif sub == "test" then
    Hinunter(player)
  elseif sub == "raus" then
    NachHause(player)
  else
    for k, p in pairs(P) do
      player:SendBroadcastMessage(string.format("%s: %.1f %.1f %.1f %.2f", k, p[1], p[2], p[3], p[4]))
    end
    player:SendBroadcastMessage("Befehle: .totenpforte liste | punkt <name> | test | raus")
  end
  return false
end)
