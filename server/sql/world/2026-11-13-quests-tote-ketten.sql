SET NAMES utf8mb4;
-- Quests, die Spieler in eine Sackgasse führen (gefunden vom Nachtspuk, e2e TestQuest_Daten, 2026-11-13)
--
-- 1) Todespirscher (Untote Schurken, Stufe 10): Mit 3.3 hat Blizzard die Kette 1886 → 1898 → 1899 → 1978 durch
--    14420 → 14419 → 14421 → 14418 ersetzt (alle mit Gebern und Abnehmern, Mennet Carkad 6467 u. a.).
--    Die Einstiegsquest 1885 „Mennet Carkad“ zeigt aber noch auf die alte 1886, die niemand abnimmt (auch im
--    AzerothCore-Original kein creature_questender). Wer 1885 abgibt, bekommt die tote 1886 angeboten und hängt fest.
--    → 1885 führt auf 14420, die alte Kette wird abgeschaltet.
UPDATE quest_template SET RewardNextQuest = 14420 WHERE ID = 1885 AND RewardNextQuest = 1886;
-- 2) Operation Gnomeregan (Ereignis aus 3.3.5): Nach „Basic Orders“ (25199) wird „In and Out“ (25285) angeboten; die
--    Kampfsequenz 25285 → 25289 → 25295 hat keine Abnehmer (auch im AzerothCore-Original nicht). Abschalten, damit
--    „Basic Orders“ nicht in die Sackgasse führt. „Basic Orders“ selbst bleibt (hat Geber und Abnehmer).
DELETE FROM disables WHERE sourceType = 1 AND entry IN (1886, 1898, 1899, 1978, 25285, 25289, 25295);
INSERT INTO disables (sourceType, entry, flags, params_0, params_1, comment) VALUES
  (1, 1886, 0, '', '', 'Silberwacht: alte Todespirscher-Kette, ersetzt durch 14420-14418'),
  (1, 1898, 0, '', '', 'Silberwacht: alte Todespirscher-Kette, ersetzt durch 14420-14418'),
  (1, 1899, 0, '', '', 'Silberwacht: alte Todespirscher-Kette, ersetzt durch 14420-14418'),
  (1, 1978, 0, '', '', 'Silberwacht: alte Todespirscher-Kette, ersetzt durch 14420-14418'),
  (1, 25285, 0, '', '', 'Silberwacht: Operation Gnomeregan ohne Abnehmer'),
  (1, 25289, 0, '', '', 'Silberwacht: Operation Gnomeregan ohne Abnehmer'),
  (1, 25295, 0, '', '', 'Silberwacht: Operation Gnomeregan ohne Abnehmer');
