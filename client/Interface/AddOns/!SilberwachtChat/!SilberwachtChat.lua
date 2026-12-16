--[[ Silberwacht – Chat (Arbeitsbrett SW-452: SW-455 Filterleiste, SW-456 Größe/Einklappen/Ausblenden)

Filterleiste im Tab „Allgemein“ im Stil der Kampflog-Schnellknöpfe:  Alles · Gespräche · Gruppe & Gilde · Welt & System
  - Jede Zeile von ChatFrame1 bekommt eine Art (aus dem Chat-Ereignis, über einen Nachrichtenfilter, der nichts filtert).
    Addon-Ausgaben ohne Ereignis zählen als System.
  - Die Zeilen liegen zusätzlich in einem eigenen Puffer: Beim Umschalten wird das Fenster geleert und neu gefüllt, so dass
    auch ältere Zeilen der gewählten Art wieder erscheinen. Die Chat-Einstellungen des Spielers (Nachrichtengruppen)
    bleiben unberührt – das Addon blendet nur aus.
  - Das „!“ im Namen lädt das Addon vor den anderen, damit auch deren Ladezeilen im Puffer landen.
Fenster (SW-456):
  - Ziehgriff oben rechts, sichtbar solange die Maus über dem Chat ist. Grenzen: Blizzards Mindestmaß (bzw. Breite der
    Filterleiste) bis halbe Bildschirmbreite/-höhe. Gespeichert wie beim Blizzard-Griff (FCF_SavePositionAndDimensions).
  - Doppelklick auf einen Tab klappt das Chatfenster ein (nur die Tabs bleiben), ein Klick auf einen Tab klappt es wieder auf.
    Eingeklappt blinkt der Tab bei Gruppe/Gilde, Flüstern klappt sofort auf.
  - Chat-Knopf über der Sprechblase (SW-511), Tastenbelegung (Optionen → Tastaturbelegung → Silberwacht – Chat) oder
    /chatfenster: ganz ausblenden samt Tabs – nur der Chat-Knopf bleibt. Die Eingabetaste blendet den Chat zum Schreiben
    kurz ein, nach dem Abschicken (oder Esc) ist er wieder weg. Knopf, Taste oder Flüstern holen ihn ganz zurück.
  - Gespeichert je Charakter: Filter, Leiste an/aus, eingeklappt bzw. ausgeblendet (seit SW-511 auch über den Login hinaus,
    der Knopf zeigt ja, wo der Chat ist).
]]

local CF = ChatFrame1
local DB

BINDING_HEADER_SILBERWACHTCHAT = "Silberwacht – Chat"
BINDING_NAME_SILBERWACHTCHAT_AUSBLENDEN = "Chatfenster ganz aus-/einblenden"
BINDING_NAME_SILBERWACHTCHAT_EINKLAPPEN = "Chatfenster ein-/ausklappen"

------------------------------------------------------------------------------------------------------------------------
-- Arten
------------------------------------------------------------------------------------------------------------------------
local GRUPPE_ART = {
  SAY = "sagen", YELL = "sagen", EMOTE = "sagen",
  WHISPER = "fluester", BN_WHISPER = "fluester", BN_CONVERSATION = "fluester",
  PARTY = "gruppe", PARTY_LEADER = "gruppe", RAID = "gruppe", RAID_LEADER = "gruppe", RAID_WARNING = "gruppe",
  BATTLEGROUND = "gruppe", BATTLEGROUND_LEADER = "gruppe",
  GUILD = "gilde", OFFICER = "gilde", GUILD_ACHIEVEMENT = "gilde",
  MONSTER_SAY = "npc", MONSTER_YELL = "npc", MONSTER_EMOTE = "npc", MONSTER_WHISPER = "npc",
  MONSTER_BOSS_EMOTE = "npc", MONSTER_BOSS_WHISPER = "npc",
  COMBAT_XP_GAIN = "beute", COMBAT_HONOR_GAIN = "beute", COMBAT_FACTION_CHANGE = "beute", SKILL = "beute",
  LOOT = "beute", MONEY = "beute", OPENING = "beute", TRADESKILLS = "beute", PET_INFO = "beute", COMBAT_MISC_INFO = "beute",
}
local VORRANG = { fluester = 6, gruppe = 5, gilde = 5, sagen = 4, npc = 3, beute = 2, system = 1 }  -- falls ein Ereignis in mehreren Gruppen steht

local EREIGNIS_ART = {}
for gruppe, liste in pairs(ChatTypeGroup or {}) do
  local art = GRUPPE_ART[gruppe] or "system"
  for _, ev in pairs(liste) do
    local alt = EREIGNIS_ART[ev]
    if not alt or VORRANG[art] > VORRANG[alt] then EREIGNIS_ART[ev] = art end
  end
end
EREIGNIS_ART.CHAT_MSG_CHANNEL = "kanal"   -- Kanäle (Allgemein, Handel …) stehen nicht in ChatTypeGroup

local FILTER = {
  { key = "alles",      text = "Alles",          tip = "Alle Meldungen" },
  { key = "gespraeche", text = "Gespräche",      tip = "Sagen, Schreien, Emotes, Kanäle und Flüstern",
    art = { sagen = true, kanal = true, fluester = true } },
  { key = "gruppe",     text = "Gruppe & Gilde", tip = "Gruppe, Schlachtzug, Schlachtfeld, Gilde und Flüstern",
    art = { gruppe = true, gilde = true, fluester = true } },
  { key = "welt",       text = "Welt & System",  tip = "Systemmeldungen, NPCs, Beute, Erfahrung, Ruf und Addons",
    art = { system = true, npc = true, beute = true } },
}
local aktiv = FILTER[1]
local function zeigt(art) return not aktiv.art or aktiv.art[art] end

------------------------------------------------------------------------------------------------------------------------
-- Puffer und Anzeige
------------------------------------------------------------------------------------------------------------------------
local PUFFER_MAX = 500
local puffer = {}
local naechsteArt

local function artMerken(self, event)
  if self == CF then naechsteArt = EREIGNIS_ART[event] or "system" end
  return false
end
for ev in pairs(EREIGNIS_ART) do ChatFrame_AddMessageEventFilter(ev, artMerken) end

-- Begleiter (SW-453, User 6.12.): die Login-Zeile des Servers nennt sie schon („… · Begleiter: Josa (19), Vanora (19)“).
-- Ihre Freundesliste-Meldungen „[Josa] ist jetzt online/offline.“ – beim Einloggen eine je Begleiter – fallen weg.
-- Echte Freunde melden sich weiter.
local begleiter = {}
local ONLINE = (ERR_FRIEND_ONLINE_SS or ""):match("|h([^|]*)$")   -- „ ist jetzt online.“ (nach dem letzten |h)
local OFFLINE = (ERR_FRIEND_OFFLINE_S or ""):match("^%%s(.-)$")  -- „ ist jetzt offline.“
ChatFrame_AddMessageEventFilter("CHAT_MSG_SYSTEM", function(self, event, msg)
  if type(msg) ~= "string" then return false end
  local liste = msg:match("Begleiter:|r%s*(.+)$")
  if liste then
    for name in liste:gmatch("([^,%s(|]+)%s*%(%d+%)") do begleiter[name] = true end
    return false
  end
  local name
  if ONLINE and msg:sub(-#ONLINE) == ONLINE then name = msg:match("|Hplayer:([^|:]+)")
  elseif OFFLINE and msg:sub(-#OFFLINE) == OFFLINE then name = msg:sub(1, -#OFFLINE - 1) end
  if name and begleiter[name] then
    if self == CF then naechsteArt = nil end
    return true
  end
  return false
end)

local meldungKam   -- unten (Einklappen)
local original = CF.AddMessage
CF.AddMessage = function(self, text, r, g, b, id, ...)
  local art = naechsteArt or "system"
  naechsteArt = nil
  puffer[#puffer + 1] = { text, r, g, b, id, art }
  if #puffer > PUFFER_MAX then table.remove(puffer, 1) end
  if meldungKam then meldungKam(art) end
  if zeigt(art) then return original(self, text, r, g, b, id, ...) end
end

local knoepfe = {}
local function knoepfeFaerben()
  for _, k in ipairs(knoepfe) do
    if k.filter == aktiv then k.schrift:SetTextColor(1, 1, 1) else k.schrift:SetTextColor(0.6, 0.6, 0.6) end
  end
end

local function filterSetzen(f)
  aktiv = f
  if DB then DB.filter = f.key end
  CF:Clear()
  for _, z in ipairs(puffer) do
    if zeigt(z[6]) then original(CF, z[1], z[2], z[3], z[4], z[5]) end
  end
  knoepfeFaerben()
end

------------------------------------------------------------------------------------------------------------------------
-- Filterleiste (wie CombatLogQuickButtonFrame, liegt oben im Fenster)
------------------------------------------------------------------------------------------------------------------------
local LEISTE_H = 24
local leiste = CreateFrame("Frame", "SilberwachtChatLeiste", CF)
leiste:SetHeight(LEISTE_H)
leiste:SetPoint("TOPLEFT", CF, "TOPLEFT", 0, 0)
leiste:SetPoint("TOPRIGHT", CF, "TOPRIGHT", 0, 0)
leiste:SetFrameLevel(CF:GetFrameLevel() + 4)
leiste:EnableMouse(true)
local hg = leiste:CreateTexture(nil, "BACKGROUND")
hg:SetAllPoints()
hg:SetTexture(0, 0, 0, 0.8)

local x = 10
for _, f in ipairs(FILTER) do
  local b = CreateFrame("Button", nil, leiste)
  b:SetHeight(LEISTE_H)
  local s = b:CreateFontString(nil, "ARTWORK", "GameFontHighlight")
  s:SetPoint("LEFT", b, "LEFT", 0, 0)
  s:SetText(f.text)
  local w = math.ceil(s:GetStringWidth()) + 2
  b:SetWidth(w)
  b:SetPoint("LEFT", leiste, "LEFT", x, 0)
  x = x + w + 18
  b.schrift, b.filter = s, f
  b:SetScript("OnClick", function() filterSetzen(f) PlaySound("UChatScrollButton") end)
  b:SetScript("OnEnter", function(self)
    if f ~= aktiv then s:SetTextColor(0.9, 0.9, 0.9) end
    GameTooltip:SetOwner(self, "ANCHOR_TOP")
    GameTooltip:SetText(f.text, 1, 1, 1)
    GameTooltip:AddLine(f.tip, nil, nil, nil, true)
    GameTooltip:Show()
  end)
  b:SetScript("OnLeave", function() GameTooltip:Hide() knoepfeFaerben() end)
  knoepfe[#knoepfe + 1] = b
end
local LEISTE_BREITE = x
knoepfeFaerben()

local function leisteSetzen(an)
  if DB then DB.leiste = an end
  if an then leiste:Show() else leiste:Hide() end
end

------------------------------------------------------------------------------------------------------------------------
-- Ziehgriff oben rechts (der Chat hängt unten links, also wächst er nach oben/rechts)
------------------------------------------------------------------------------------------------------------------------
local griff = CreateFrame("Button", "SilberwachtChatGriff", CF)
griff:SetWidth(16)
griff:SetHeight(16)
griff:SetPoint("TOPRIGHT", CF, "TOPRIGHT", 2, 3)
griff:SetFrameLevel(CF:GetFrameLevel() + 8)
griff:SetNormalTexture("Interface\\ChatFrame\\UI-ChatIM-SizeGrabber-Up")
griff:SetHighlightTexture("Interface\\ChatFrame\\UI-ChatIM-SizeGrabber-Highlight")
griff:SetPushedTexture("Interface\\ChatFrame\\UI-ChatIM-SizeGrabber-Down")
for _, t in ipairs({ griff:GetNormalTexture(), griff:GetHighlightTexture(), griff:GetPushedTexture() }) do
  t:SetTexCoord(0, 1, 1, 0)   -- Blizzard-Griff zeigt nach unten rechts, hier oben rechts
end
griff:Hide()

local function grenzenSetzen()
  local minB = math.max(CHAT_FRAME_MIN_WIDTH or 296, leiste:IsShown() and (LEISTE_BREITE + 20) or 0)
  local minH = CHAT_FRAME_NORMAL_MIN_HEIGHT or 120
  local maxB = math.max(608, math.floor(UIParent:GetWidth() * 0.5))
  local maxH = math.max(400, math.floor(UIParent:GetHeight() * 0.5))
  CF:SetMinResize(minB, minH)
  CF:SetMaxResize(maxB, maxH)
end

griff:SetScript("OnMouseDown", function(self, knopf)
  if knopf ~= "LeftButton" then return end
  grenzenSetzen()
  self:SetButtonState("PUSHED", true)
  SetCursor("UI-Cursor-Size")
  self:GetHighlightTexture():Hide()
  CF:StartSizing("TOPRIGHT")
end)
griff:SetScript("OnMouseUp", function(self)
  self:SetButtonState("NORMAL", false)
  SetCursor(nil)
  self:GetHighlightTexture():Show()
  CF:StopMovingOrSizing()
  FCF_SavePositionAndDimensions(CF)
end)
griff:SetScript("OnEnter", function(self)
  GameTooltip:SetOwner(self, "ANCHOR_TOP")
  GameTooltip:SetText("Größe ändern", 1, 1, 1)
  GameTooltip:AddLine("Ziehen, um das Chatfenster größer oder kleiner zu machen.", nil, nil, nil, true)
  GameTooltip:Show()
end)
griff:SetScript("OnLeave", function() GameTooltip:Hide() end)

hooksecurefunc("FCF_FadeInChatFrame", function(f) if f == CF then griff:Show() end end)
hooksecurefunc("FCF_FadeOutChatFrame", function(f)
  if f == CF and griff:GetButtonState() ~= "PUSHED" then griff:Hide() end
end)

------------------------------------------------------------------------------------------------------------------------
-- Einklappen / ganz ausblenden
------------------------------------------------------------------------------------------------------------------------
local zustand = "offen"     -- offen | zu (nur Tabs) | weg (nur der Chat-Knopf) | kurz (weg, aber zum Schreiben eingeblendet)
local verborgen = {}        -- Chatfenster, die wir versteckt haben
local nebenbei = {}         -- Knöpfe neben dem Chat, die wir versteckt haben
local gehakt = {}
local aufgeklapptUm = 0
local knopfAktualisieren    -- unten
local umhaengen = false     -- zeigen() hängt Eingabezeilen zurück; deren OnHide ist dann kein Abschicken

local function tabVon(f) return _G[f:GetName() .. "Tab"] end

local umgehaengt = {}       -- Eingabezeile → ihr Chatfenster, solange sie an UIParent hängt

local function verbergen(f)
  local eb = f.editBox
  if eb and eb:GetParent() ~= UIParent then          -- Eingabezeile bleibt nutzbar (sie hängt sonst am Fenster)
    umgehaengt[eb] = f
    eb:SetParent(UIParent)
  end
  verborgen[f] = true
  f:Hide()
end

-- Eingabezeilen zurück an ihr Fenster. Nie die gerade aktive: SetParent nimmt ihr in 3.3.5 den Fokus, und Blizzard
-- deaktiviert sie dann (Spieltest SW-511) – die kommt nach dem Abschicken dran (ChatEdit_DeactivateChat unten).
local function eingabenZurueck()
  umhaengen = true
  for eb, f in pairs(umgehaengt) do
    if eb ~= ACTIVE_CHAT_EDIT_BOX then
      eb:SetParent(f)
      umgehaengt[eb] = nil
    end
  end
  umhaengen = false
end

-- Ganz ausgeblendet: auch die blasse Eingabezeile des Chatstils „im“ verschwinden lassen – die Eingabetaste holt sie zurück
local function eingabenVerstecken()
  for eb in pairs(umgehaengt) do
    if eb ~= ACTIVE_CHAT_EDIT_BOX and eb:IsShown() then eb:Hide() end
  end
end

local function haken(f)
  if gehakt[f] then return end
  gehakt[f] = true
  f:HookScript("OnShow", function(self) if zustand == "zu" or zustand == "weg" then verbergen(self) end end)
  local tab = tabVon(f)
  if tab then tab:HookScript("OnShow", function(self) if zustand == "weg" then self:Hide() end end) end
  if f.editBox then
    -- Chatstil „klassisch“ versteckt die Eingabezeile nach dem Abschicken, statt sie zu deaktivieren
    f.editBox:HookScript("OnHide", function() if zustand == "kurz" and not umhaengen then SilberwachtChat_Weg() end end)
  end
end

local function tabsSichtbar()
  for _, name in ipairs(CHAT_FRAMES) do
    local f, tab = _G[name], _G[name .. "Tab"]
    if f and tab and f.isDocked then
      UIFrameFadeRemoveFrame(tab)
      tab:SetAlpha(f == SELECTED_DOCK_FRAME and 1 or 0.6)
    end
  end
end

local NEBEN = { "ChatFrameMenuButton", "FriendsMicroButton" }

local function zuklappen(ganz)
  zustand = ganz and "weg" or "zu"
  for _, name in ipairs(CHAT_FRAMES) do
    local f = _G[name]
    if f then
      haken(f)
      if f:IsShown() then verbergen(f) end
      if ganz and tabVon(f) then tabVon(f):Hide() end
    end
  end
  if ganz then
    for _, n in ipairs(NEBEN) do
      local k = _G[n]
      if k and k:IsShown() then nebenbei[k] = true k:Hide() end
    end
    if GENERAL_CHAT_DOCK and GENERAL_CHAT_DOCK.overflowButton then GENERAL_CHAT_DOCK.overflowButton:Hide() end
    eingabenVerstecken()
  else
    tabsSichtbar()
  end
  if DB then DB.zu = not ganz DB.weg = ganz end
  knopfAktualisieren()
end

-- Fenster, Tabs und Knöpfe wieder zeigen (ohne die gespeicherte Einstellung zu ändern; Eingabezeilen bleiben, wo sie sind)
local function zeigen()
  aufgeklapptUm = GetTime()
  for f in pairs(verborgen) do
    if not f.isDocked then f:Show() end
    verborgen[f] = nil
  end
  for k in pairs(nebenbei) do k:Show() nebenbei[k] = nil end
  FCF_DockUpdate()
  FCFDock_UpdateTabs(GENERAL_CHAT_DOCK, true)
  local eb = LAST_ACTIVE_CHAT_EDIT_BOX
  if eb and GetCVar("chatStyle") == "im" and not eb:IsShown() then eb:Show() end   -- blasse Eingabezeile zurück
  local flash = _G[CF:GetName() .. "TabFlash"]
  if flash then UIFrameFlashRemoveFrame(flash) flash:Hide() end
end

local function aufklappen()
  if zustand == "offen" then return end
  zustand = "offen"
  zeigen()
  eingabenZurueck()
  if DB then DB.zu = false DB.weg = false end
  knopfAktualisieren()
end

-- Eingabetaste bei ganz ausgeblendetem Chat: Chat kurz zeigen, nach dem Abschicken (oder Esc) wieder ausblenden
local function kurzZeigen()
  if zustand ~= "weg" then return end
  zustand = "kurz"
  zeigen()
  knopfAktualisieren()
end

function SilberwachtChat_Weg()
  if zustand ~= "kurz" then return end
  zuklappen(true)
end

hooksecurefunc("ChatEdit_ActivateChat", function() if zustand == "weg" then kurzZeigen() end end)
hooksecurefunc("ChatEdit_DeactivateChat", function()
  if zustand == "kurz" then SilberwachtChat_Weg()
  elseif zustand == "weg" then eingabenVerstecken()
  elseif zustand == "offen" then eingabenZurueck() end
end)

meldungKam = function(art)
  if zustand == "offen" then return end
  if art == "fluester" then
    aufklappen()
  elseif zustand == "zu" and (art == "gruppe" or art == "gilde") then
    local flash = _G[CF:GetName() .. "TabFlash"]
    if flash and not UIFrameIsFlashing(flash) then
      flash:Show()
      UIFrameFlash(flash, 0.25, 0.25, 60, nil, 0.5, 0.5)
    end
  end
end

function SilberwachtChat_Einklappen()
  if zustand == "offen" then zuklappen(false) else aufklappen() end
end

function SilberwachtChat_Ausblenden()
  if zustand == "weg" or zustand == "kurz" then aufklappen() else
    if zustand == "zu" then aufklappen() end
    zuklappen(true)
  end
end

------------------------------------------------------------------------------------------------------------------------
-- Chat-Knopf (SW-511): offen oben in der Knopfspalte links vom Chat („Chat ausblenden“). Ausgeblendet ist er das Einzige,
-- was vom Chat bleibt (Sprechblase unten links) – ein Klick holt den Chat ganz normal zurück.
------------------------------------------------------------------------------------------------------------------------
local knopf = CreateFrame("Button", "SilberwachtChatKnopf", UIParent)
knopf:SetWidth(32)
knopf:SetHeight(32)
knopf:SetFrameStrata("MEDIUM")   -- über den Scroll-Knöpfen, solange der Chat nur kurz eingeblendet ist
knopf:SetHighlightTexture("Interface\\Buttons\\UI-Common-MouseHilight", "ADD")
knopf:RegisterForClicks("LeftButtonUp")

knopfAktualisieren = function()
  local weg = zustand == "weg" or zustand == "kurz"
  local name = weg and "Chat" or "Minimize"
  -- Offen: oben über dem Freunde-Knopf (dazwischen ist bei kleinem Chat kein Platz). Ausgeblendet: unten links, wo der
  -- Chat war (Platz des „Nach unten“-Knopfs) – dort sucht man ihn.
  knopf:ClearAllPoints()
  if weg then
    knopf:SetPoint("BOTTOM", ChatFrame1ButtonFrameBottomButton or ChatFrameMenuButton, "BOTTOM", 0, 0)
  else
    knopf:SetPoint("BOTTOM", FriendsMicroButton, "TOP", 0, 0)
  end
  knopf:SetNormalTexture("Interface\\ChatFrame\\UI-ChatIcon-" .. name .. "-Up")
  knopf:SetPushedTexture("Interface\\ChatFrame\\UI-ChatIcon-" .. name .. "-Down")
  if GameTooltip:IsOwned(knopf) then knopf:GetScript("OnEnter")(knopf) end
end

knopf:SetScript("OnClick", function()
  if zustand == "offen" or zustand == "zu" then
    if zustand == "zu" then aufklappen() end
    zuklappen(true)
  else
    aufklappen()
  end
end)
knopf:SetScript("OnEnter", function(self)
  GameTooltip:SetOwner(self, "ANCHOR_RIGHT")
  if zustand == "weg" or zustand == "kurz" then
    GameTooltip:SetText("Chat einblenden", 1, 1, 1)
    GameTooltip:AddLine("Zum Schreiben reicht die Eingabetaste – danach verschwindet der Chat wieder.", nil, nil, nil, true)
  else
    GameTooltip:SetText("Chat ausblenden", 1, 1, 1)
    GameTooltip:AddLine("Nur dieser Knopf bleibt. Eingabetaste blendet den Chat zum Schreiben kurz ein.", nil, nil, nil, true)
  end
  GameTooltip:Show()
end)
knopf:SetScript("OnLeave", function() GameTooltip:Hide() end)
knopfAktualisieren()

-- Klick auf einen Tab klappt auf; Doppelklick (zweiter Klick) klappt zu – außer der erste Klick hat gerade aufgeklappt
hooksecurefunc("FCF_Tab_OnClick", function(self, knopf)
  if knopf ~= "RightButton" and zustand == "zu" then aufklappen() end
end)
for i = 1, NUM_CHAT_WINDOWS do
  local tab = _G["ChatFrame" .. i .. "Tab"]
  if tab then
    tab:HookScript("OnDoubleClick", function(self, knopf)
      if knopf == "RightButton" then return end
      local f = _G["ChatFrame" .. self:GetID()]
      if not (f and f.isDocked) then return end          -- lose Fenster: Blizzard minimiert selbst
      if zustand == "offen" and GetTime() - aufgeklapptUm > 0.5 then zuklappen(false) end
    end)
  end
end

------------------------------------------------------------------------------------------------------------------------
-- Befehle und Start
------------------------------------------------------------------------------------------------------------------------
SLASH_SILBERWACHTCHAT1 = "/chatfenster"
SlashCmdList.SILBERWACHTCHAT = function(arg)
  arg = strlower(strtrim(arg or ""))
  if arg == "" or arg == "aus" or arg == "ein" then SilberwachtChat_Ausblenden()
  elseif arg == "klein" or arg == "zu" or arg == "auf" then SilberwachtChat_Einklappen()
  elseif arg == "leiste" then leisteSetzen(not leiste:IsShown())
  else
    DEFAULT_CHAT_FRAME:AddMessage("|cff60a9e4/chatfenster|r – ganz aus-/einblenden · |cff60a9e4/chatfenster klein|r – "
      .. "ein-/ausklappen · |cff60a9e4/chatfenster leiste|r – Filterleiste an/aus. Doppelklick auf einen Tab klappt ein.")
  end
end

local start = CreateFrame("Frame")
start:RegisterEvent("ADDON_LOADED")
start:RegisterEvent("PLAYER_ENTERING_WORLD")
start:RegisterEvent("CHAT_MSG_WHISPER")      -- auch wenn das Flüstern in einem eigenen Fenster landet
start:RegisterEvent("CHAT_MSG_BN_WHISPER")
start:SetScript("OnEvent", function(self, event, name)
  if event == "CHAT_MSG_WHISPER" or event == "CHAT_MSG_BN_WHISPER" then
    aufklappen()
  elseif event == "ADDON_LOADED" and name == "!SilberwachtChat" then
    SilberwachtChatDB = SilberwachtChatDB or {}
    DB = SilberwachtChatDB
    if DB.leiste == nil then DB.leiste = true end
    leisteSetzen(DB.leiste)
  elseif event == "PLAYER_ENTERING_WORLD" then
    self:UnregisterEvent("PLAYER_ENTERING_WORLD")
    for _, f in ipairs(FILTER) do
      if DB and f.key == DB.filter and f ~= aktiv then filterSetzen(f) end
    end
    if DB and DB.weg then zuklappen(true) elseif DB and DB.zu then zuklappen(false) end
  end
end)
