-- mod-sw-turnier, SW-714: Siegelbrief des Turnierherolds (Anhang der Einladung, Schalter turnier-siegel)
-- und die Texte der Meldeliste. Nur Hinzufügen; ohne Schalter bekommt niemand das Siegel.
-- Symbol 3020 = INV_Letter_15 (Brief mit rotem Wachssiegel, wie Cains Brief 952001 – im Client vorhanden).
-- Zauber 18282 „Dummyzauber“ (sofort, auf sich selbst, ohne Wirkung und Beschreibung): nur damit der Client den
-- Rechtsklick schickt; das ItemScript item_sw_turnier_siegel fängt ihn ab.
SET NAMES utf8mb4;

DELETE FROM `item_template` WHERE `entry` = 93101;
INSERT INTO `item_template` (`entry`, `class`, `subclass`, `name`, `displayid`, `Quality`, `Flags`, `BuyPrice`, `SellPrice`,
  `InventoryType`, `AllowableClass`, `AllowableRace`, `ItemLevel`, `RequiredLevel`, `maxcount`, `stackable`, `bonding`,
  `spellid_1`, `spelltrigger_1`, `spellcharges_1`, `spellcooldown_1`, `spellcategorycooldown_1`,
  `description`, `Material`, `sheath`, `ScriptName`) VALUES
 (93101, 15, 0, 'Siegelbrief des Turnierherolds', 3020, 1, 0, 0, 0,
  0, -1, -1, 1, 0, 0, 1, 1,
  18282, 0, 0, -1, -1,
  'Rotes Wachs mit dem Wappen der Arena von Silberwacht. Brecht es, um dem Herold Euer Banner zu nennen.', 7, 0, 'item_sw_turnier_siegel');

DELETE FROM `item_template_locale` WHERE `ID` = 93101;
INSERT INTO `item_template_locale` (`ID`, `locale`, `Name`, `Description`) VALUES
 (93101, 'deDE', 'Siegelbrief des Turnierherolds', 'Rotes Wachs mit dem Wappen der Arena von Silberwacht. Brecht es, um dem Herold Euer Banner zu nennen.');

DELETE FROM `npc_text` WHERE `ID` BETWEEN 93101 AND 93104;
INSERT INTO `npc_text` (`ID`, `text0_0`, `text0_1`, `lang0`, `Probability0`, `em0_0`) VALUES
 (93101,
  '[Das rote Wachs bricht mit einem trockenen Knacken. Unter dem Wappen der Arena entrollt sich die Meldeliste des Herolds.]$B$BHört, Kämpe! Die Schranken von Silberwacht stehen offen. Wollt Ihr reiten, so nennt dem Herold Euer Banner – als Anführer Eurer Gruppe aus drei Kämpen.$B$BIst Eure Gruppe noch nicht beisammen, so sammelt erst Eure Gefährten. Das Siegel bleibt Euch, bis Euer Banner in den Listen steht.',
  '[Das rote Wachs bricht mit einem trockenen Knacken. Unter dem Wappen der Arena entrollt sich die Meldeliste des Herolds.]$B$BHört, Kämpe! Die Schranken von Silberwacht stehen offen. Wollt Ihr reiten, so nennt dem Herold Euer Banner – als Anführerin Eurer Gruppe aus drei Kämpen.$B$BIst Eure Gruppe noch nicht beisammen, so sammelt erst Eure Gefährten. Das Siegel bleibt Euch, bis Euer Banner in den Listen steht.',
  0, 1, 0),
 (93102,
  '[Auf der Meldeliste prangt Euer Banner, mit der Feder des Herolds sauber eingetragen.]$B$BEure Mannschaft steht in den Listen. Seid zur Qualifikation pünktlich zur Stelle, und zwar in eben dieser Gruppe – der Herold ruft Euch beim Namen.',
  '[Auf der Meldeliste prangt Euer Banner, mit der Feder des Herolds sauber eingetragen.]$B$BEure Mannschaft steht in den Listen. Seid zur Qualifikation pünktlich zur Stelle, und zwar in eben dieser Gruppe – der Herold ruft Euch beim Namen.',
  0, 1, 0),
 (93103,
  '[Das Wachs bröckelt. Die Meldeliste darunter trägt bereits das Schlusszeichen des Herolds.]$B$BDie Listen für dieses Turnier sind geschlossen. Der Herold ruft wieder, wenn die Schranken sich das nächste Mal öffnen.',
  '[Das Wachs bröckelt. Die Meldeliste darunter trägt bereits das Schlusszeichen des Herolds.]$B$BDie Listen für dieses Turnier sind geschlossen. Der Herold ruft wieder, wenn die Schranken sich das nächste Mal öffnen.',
  0, 1, 0),
 (93104,
  'Drei Kämpen bilden eine Mannschaft, und alle drei müssen die Turnierstufe haben.$B$BEure eigenen Söldner und Begleiter dürfen mit Euch reiten, fremde Klingen nicht. Der Herold nimmt das Banner nur aus der Hand des Anführers, und jeder Kämpe reitet nur unter einem Banner.$B$BKommt vollzählig und pünktlich in die Arena, denn der Herold wartet nicht lange.',
  'Drei Kämpen bilden eine Mannschaft, und alle drei müssen die Turnierstufe haben.$B$BEure eigenen Söldner und Begleiter dürfen mit Euch reiten, fremde Klingen nicht. Der Herold nimmt das Banner nur aus der Hand des Anführers, und jeder Kämpe reitet nur unter einem Banner.$B$BKommt vollzählig und pünktlich in die Arena, denn der Herold wartet nicht lange.',
  0, 1, 0);
