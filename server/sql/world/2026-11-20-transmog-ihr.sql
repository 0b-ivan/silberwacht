SET NAMES utf8mb4;
-- mod-transmog deDE: Anrede wie im übrigen Spiel („Ihr/Euer“) statt Du bzw. Sie (Spieltest TBC 20.11.2026:
-- „… wurde deiner Transmog-Sammlung hinzugefügt.“). Nur Texte, die Spieler sehen; idempotent.
UPDATE module_string_locale SET string = CASE id
    WHEN 7  THEN 'Ihr habt nicht genug Geld.'
    WHEN 8  THEN 'Ihr habt nicht genug Marken.'
    WHEN 9  THEN 'Alle Eure Transmogrifikationen wurden entfernt.'
    WHEN 12 THEN 'Transmogrifizierte Gegenstände werden angezeigt. Meldet Euch erneut an, um die Umgebung zu aktualisieren.'
    WHEN 13 THEN 'Transmogrifizierte Gegenstände werden ausgeblendet. Meldet Euch erneut an, um die Umgebung zu aktualisieren.'
    WHEN 31 THEN 'Möchtet Ihr wirklich löschen: '
    WHEN 42 THEN 'wurde Eurer Transmog-Sammlung hinzugefügt.'
    WHEN 82 THEN 'Ihr habt diesen Gegenstand nicht in Euren Taschen.'
    WHEN 86 THEN '{} neue(s) Aussehen aus Euren Taschen beansprucht.'
    WHEN 87 THEN 'Keine neuen Aussehen zum Beanspruchen in Euren Taschen.'
    WHEN 88 THEN 'Ihr habt dieses Aussehen bereits gesammelt.'
  END
WHERE module = 'mod-transmog' AND locale = 'deDE' AND id IN (7, 8, 9, 12, 13, 31, 42, 82, 86, 87, 88);

-- Rückfragen mit Zeilenumbrüchen: nur die Wörter tauschen, die Umbruch-Zeichen bleiben wie sie sind
UPDATE module_string_locale SET string =
  REPLACE(REPLACE(REPLACE(REPLACE(string,
    'Wenn du dieses Set', 'Wenn Ihr dieses Set'),
    'verwendest', 'verwendet'),
    'an dich gebunden', 'an Euch gebunden'),
    'Möchtest du fortfahren?', 'Möchtet Ihr fortfahren?')
WHERE module = 'mod-transmog' AND locale = 'deDE' AND id = 29;

UPDATE module_string_locale SET string =
  REPLACE(REPLACE(REPLACE(REPLACE(string,
    'Wenn du diesen Gegenstand', 'Wenn Ihr diesen Gegenstand'),
    'verwendest', 'verwendet'),
    'an dich gebunden', 'an Euch gebunden'),
    'Möchtest du fortfahren?', 'Möchtet Ihr fortfahren?')
WHERE module = 'mod-transmog' AND locale = 'deDE' AND id = 39;

UPDATE module_string_locale SET string =
  REPLACE(REPLACE(string,
    'Du versteckst das Item in diesem Slot.', 'Ihr verbergt den Gegenstand in diesem Platz.'),
    'Möchtest du fortfahren?', 'Möchtet Ihr fortfahren?')
WHERE module = 'mod-transmog' AND locale = 'deDE' AND id = 36;
