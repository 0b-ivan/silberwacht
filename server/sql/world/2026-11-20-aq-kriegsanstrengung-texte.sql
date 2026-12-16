SET NAMES utf8mb4;
-- Kriegsanstrengung von Ahn'Qiraj (Feldmarschall Schneefall 15701 / Kriegsfürst Gorchuk 15700), gefunden beim
-- Spieltest TBC mit echtem Client (20.11.2026):
--  - „Die Allianz braucht Euch!“ (8795–8797, 10501) hat seit 2026-11-20-quests-ohne-abgabe.sql einen Abnehmer,
--    aber keinen Abgabetext → leeres Fenster. Text nach dem Horde-Gegenstück (8792).
--  - Deutsche Fassungen fehlten ganz: Abgabetexte 8792–8797/10500/10501, Fortschritts- und Abgabetexte der
--    Abzeichen-Tauschquests 8846–8855, die fünf Gossip-Fragen beider Kommandanten (Menüs 61050/61051).

-- Allianz-Abgabetext (enUS) – bisher leer
INSERT INTO quest_offer_reward (ID, RewardText, VerifiedBuild)
SELECT q.ID, 'Well met, $c! Good to see so many of the Alliance, such as yourself, $N, coming out to lend your support in laying the groundwork for the upcoming Ahn''Qiraj War. The effort here will ensure that we are victorious against the Silithid and their evil masters hidden away inside Ahn''Qiraj.$b$bSo now that you are here, be sure to speak with the various collectors and offer your assistance in gathering those materials that you are suited to.', 0
FROM quest_template q WHERE q.ID IN (8795, 8796, 8797, 10501)
ON DUPLICATE KEY UPDATE RewardText = IF(RewardText IS NULL OR RewardText = '', VALUES(RewardText), RewardText);

INSERT INTO quest_offer_reward_locale (ID, locale, RewardText, VerifiedBuild)
SELECT q.ID, 'deDE', 'Throm''ka, $c! Schön zu sehen, dass so viele von der Horde wie Ihr, $N, gekommen sind, um bei den Vorbereitungen für den bevorstehenden Krieg um Ahn''Qiraj zu helfen. Diese Anstrengungen werden dafür sorgen, dass wir über die Silithiden und ihre finsteren Meister siegen, die sich in Ahn''Qiraj verbergen.$b$bNun, da Ihr hier seid, sprecht mit den verschiedenen Sammlern und bietet ihnen Eure Hilfe beim Beschaffen der Materialien an, für die Ihr Euch am besten eignet.', 0
FROM quest_template q WHERE q.ID IN (8792, 8793, 8794, 10500)
ON DUPLICATE KEY UPDATE RewardText = VALUES(RewardText);

INSERT INTO quest_offer_reward_locale (ID, locale, RewardText, VerifiedBuild)
SELECT q.ID, 'deDE', 'Seid gegrüßt, $c! Schön zu sehen, dass so viele von der Allianz wie Ihr, $N, gekommen sind, um bei den Vorbereitungen für den bevorstehenden Krieg um Ahn''Qiraj zu helfen. Diese Anstrengungen werden dafür sorgen, dass wir über die Silithiden und ihre finsteren Meister siegen, die sich in Ahn''Qiraj verbergen.$b$bNun, da Ihr hier seid, sprecht mit den verschiedenen Sammlern und bietet ihnen Eure Hilfe beim Beschaffen der Materialien an, für die Ihr Euch am besten eignet.', 0
FROM quest_template q WHERE q.ID IN (8795, 8796, 8797, 10501)
ON DUPLICATE KEY UPDATE RewardText = VALUES(RewardText);

-- Abzeichen gegen Kriegsmaterial tauschen (Allianz 8846–8850, Horde 8851–8855)
INSERT INTO quest_request_items_locale (ID, locale, CompletionText, VerifiedBuild)
SELECT q.ID, 'deDE', 'Ah, Ihr wollt zusätzlichen Nachschub für Euch selbst? Nun, den Bedarf an zusätzlichem Kriegsmaterial kann ich durchaus verstehen... seht Euch nur um, falls Ihr einen Beweis braucht.$B$BIch gebe Euch zusätzlichen Nachschub, aber dafür müsst Ihr mir eine angemessene Zahl Belobigungsabzeichen aushändigen. Für diesen Tausch erhaltet Ihr keine Anerkennung, aber vielleicht findet Ihr etwas Nützliches, das Euch am Leben hält, wenn die Schlacht endlich über uns hereinbricht.', 0
FROM quest_template q WHERE q.ID BETWEEN 8846 AND 8855
ON DUPLICATE KEY UPDATE CompletionText = VALUES(CompletionText);

INSERT INTO quest_offer_reward_locale (ID, locale, RewardText, VerifiedBuild)
SELECT q.ID, 'deDE', 'Nun denn, abgemacht. Hier ist Euer Nachschub, $C. Wenn Ihr noch einmal tauschen wollt, bin ich bereit, es zu genehmigen. Sagt mir einfach Bescheid, und ich kümmere mich darum.$B$BMacht weiter so, $N. Wir brauchen alles Kriegsmaterial, das wir aufbringen können, wenn wir diesen Krieg gewinnen wollen. Wenn jeder seinen Teil beiträgt, wird der Sieg unser sein!', 0
FROM quest_template q WHERE q.ID BETWEEN 8846 AND 8855
ON DUPLICATE KEY UPDATE RewardText = VALUES(RewardText);

-- Gossip-Fragen nach dem Sammelstand (Horde 61050, Allianz 61051)
INSERT INTO gossip_menu_option_locale (MenuID, OptionID, Locale, OptionText, BoxText) VALUES
  (61050, 0, 'deDE', 'Wie viele Metallbarren hat die Horde bisher gesammelt?', ''),
  (61050, 1, 'deDE', 'Wie viele Kräuter hat die Horde bisher gesammelt?', ''),
  (61050, 2, 'deDE', 'Wie viel Leder hat die Horde bisher gesammelt?', ''),
  (61050, 3, 'deDE', 'Wie viele Verbände hat die Horde bisher gesammelt?', ''),
  (61050, 4, 'deDE', 'Wie viele Speisen hat die Horde bisher gesammelt?', ''),
  (61051, 0, 'deDE', 'Wie viele Metallbarren hat die Allianz bisher gesammelt?', ''),
  (61051, 1, 'deDE', 'Wie viele Kräuter hat die Allianz bisher gesammelt?', ''),
  (61051, 2, 'deDE', 'Wie viel Leder hat die Allianz bisher gesammelt?', ''),
  (61051, 3, 'deDE', 'Wie viele Verbände hat die Allianz bisher gesammelt?', ''),
  (61051, 4, 'deDE', 'Wie viele Speisen hat die Allianz bisher gesammelt?', '')
ON DUPLICATE KEY UPDATE OptionText = VALUES(OptionText);
