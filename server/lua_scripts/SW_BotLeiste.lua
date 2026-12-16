-- Bot-Leiste (UnBot im Client): Das Addon fragt bei jeder Gruppenänderung, ob Bots in der Gruppe sind.
-- Der Client kann Bots nicht von Spielern unterscheiden, der Server schon (SW_IsBot aus extensions/SW_BotFilter.ext).
--   Client -> Server: Addon-Nachricht „UBOT“ „?“ (WHISPER an sich selbst)
--   Server -> Client: „UBOT“ „N <Anzahl Bots in der Gruppe>“
local PREFIX = "UBOT"

local function botsInGruppe(p)
    local g = p:GetGroup()
    if not g or not SW_IsBot then return 0 end
    local n = 0
    for _, m in ipairs(g:GetMembers() or {}) do
        if m ~= p and SW_IsBot(m) then n = n + 1 end
    end
    return n
end

local function OnAddonMessage(event, sender, typ, prefix, nachricht)
    if prefix ~= PREFIX then return end
    if not sender or nachricht ~= "?" then return false end
    local ok, n = pcall(botsInGruppe, sender)
    if not ok then
        print("[Bot-Leiste] Fehler: " .. tostring(n))
        return false
    end
    sender:SendAddonMessage(PREFIX, "N " .. n, 7, sender)
    return false -- nicht als normales Flüstern zustellen
end

RegisterServerEvent(30, OnAddonMessage) -- ADDON_EVENT_ON_MESSAGE
