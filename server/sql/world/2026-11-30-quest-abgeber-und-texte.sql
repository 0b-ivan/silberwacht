SET NAMES utf8mb4;
-- Arbeitsbrett SW-231/SW-232 (Meldungen M-2/M-3, 30.11.2026): „Die Todespirscher“ in Unterstadt.
--
-- 1) Abgabe-NPCs, die SW-113 zu Unrecht ausblendet. sw_zeitalter_npc (2026-11-29-zeitalter-npcs.sql, läuft vorher)
--    setzt NPCs späterer Zeitalter bis dahin in Phase 16384. Manche davon beenden aber Classic-Quests, weil Patch 3.3
--    die Quest umgebaut hat und die Classic-Fassung in der WotLK-Datenbank keinen Abgeber mehr hat. Ergebnis: Die Quest
--    lässt sich annehmen, aber nicht abgeben.
--    a) Ohne Classic-Ersatz in der Welt (Varimathras 2425 hat keinen Spawn): diese NPCs bleiben in jedem Zeitalter
--       sichtbar. phase_sql läuft nach sql/world und stellt ihre alte Phase aus sw_zeitalter_ruhe wieder her.
--         36517 Aleric Hawkins   – 14418 „Die Todespirscher“ (Classic: 1978 bei Varimathras)
--         36273 Bragor Blutfaust – 6144 „Der Befehl“ (Classic: Varimathras), 14351/14352 Hügelland
DELETE FROM sw_zeitalter_npc WHERE entry IN (36517, 36273);
--    b) Mit Classic-Abgeber in der Welt: dessen Questzuordnung zurückgeben (laut Wowhead-Classic). Der WotLK-NPC behält
--       seine Zeilen und übernimmt in seinem Zeitalter, sichtbar ist immer nur einer der beiden.
--         König Varian Wrynn 29611 → Hochlord Bolvar Fordragon 1748 (Spawn 9510100 bis TBC, SW-135):
--           6186 „Der Pestrufer kommt“ (Ende), 6187 „Ordnung muss wiederhergestellt werden“ (Anfang+Ende),
--           7781 „Der Herrscher des Schwarzfels“ (Ende)
--         Xerash Feuerklinge 36208 → Neeru Feuerklinge 3216 (Orgrimmar): 3121 „Eine seltsame Bitte“ (Ende), 3122 (Anfang)
--         Leutnant Aden 23951 → Hauptmann Garran Mumm 4944 (Theramore): 1219 „Der Orcbericht“ (Ende; der Classic-Abgeber
--           Leutnant von Theramore 4947 hat keinen Spawn mehr)
INSERT IGNORE INTO creature_queststarter (id, quest) VALUES (1748, 6187), (3216, 3122);
INSERT IGNORE INTO creature_questender (id, quest) VALUES (1748, 6186), (1748, 6187), (1748, 7781), (3216, 3121), (4944, 1219);

-- 2) Deutsche Abgabe- und Belohnungstexte von wortgleichen Zwillingen übernehmen. Patch 3.3 hat Classic-Ketten unter
--    neuer ID kopiert (Todespirscher 1886/1898/1899/1978 → 14420/14419/14421/14418), die deDE-Zeilen aber nicht.
--    Für jede Quest ohne deDE nimmt das die Übersetzung der Quest mit dem gleichen englischen Text (kleinste ID).
--    Rund 210 Belohnungs- und 230 Abgabetexte. Vorhandene deDE-Zeilen bleiben unberührt.
INSERT IGNORE INTO quest_offer_reward_locale (ID, locale, RewardText, VerifiedBuild)
SELECT o.ID, 'deDE', (SELECT l2.RewardText FROM quest_offer_reward o2
    JOIN quest_offer_reward_locale l2 ON l2.ID = o2.ID AND l2.locale = 'deDE' AND l2.RewardText <> ''
    WHERE o2.RewardText = o.RewardText AND o2.ID <> o.ID ORDER BY o2.ID LIMIT 1), 0
FROM quest_offer_reward o
LEFT JOIN quest_offer_reward_locale l ON l.ID = o.ID AND l.locale = 'deDE'
WHERE l.ID IS NULL AND o.RewardText <> ''
  AND EXISTS (SELECT 1 FROM quest_offer_reward o2
    JOIN quest_offer_reward_locale l2 ON l2.ID = o2.ID AND l2.locale = 'deDE' AND l2.RewardText <> ''
    WHERE o2.RewardText = o.RewardText AND o2.ID <> o.ID);

INSERT IGNORE INTO quest_request_items_locale (ID, locale, CompletionText, VerifiedBuild)
SELECT o.ID, 'deDE', (SELECT l2.CompletionText FROM quest_request_items o2
    JOIN quest_request_items_locale l2 ON l2.ID = o2.ID AND l2.locale = 'deDE' AND l2.CompletionText <> ''
    WHERE o2.CompletionText = o.CompletionText AND o2.ID <> o.ID ORDER BY o2.ID LIMIT 1), 0
FROM quest_request_items o
LEFT JOIN quest_request_items_locale l ON l.ID = o.ID AND l.locale = 'deDE'
WHERE l.ID IS NULL AND o.CompletionText <> ''
  AND EXISTS (SELECT 1 FROM quest_request_items o2
    JOIN quest_request_items_locale l2 ON l2.ID = o2.ID AND l2.locale = 'deDE' AND l2.CompletionText <> ''
    WHERE o2.CompletionText = o.CompletionText AND o2.ID <> o.ID);
