-- Weltkanal „Welt“ (mod-sw-schankraum, SwSchankraum.Beitritt): Alle Spieler treten beim Anmelden bei. Ohne diese Rechte würde
-- der erste Spieler Besitzer des Kanals und könnte andere hinauswerfen oder ein Passwort setzen.
-- 245 = keine Beitrittsmeldungen (1) + kein Besitzer (4) + kein Bann (16) + kein Rauswurf (32) + kein Stummschalten durch
-- Kanalrechte (64) + kein Passwort (128). Stummschalten durch die Spielleitung (.mute) wirkt weiter.
-- Name klein geschrieben (so sucht ChannelMgr); eine eigene Einstellung der Spielleitung bleibt stehen.
INSERT IGNORE INTO `channels_rights` (`name`, `flags`, `speakdelay`, `joinmessage`, `delaymessage`, `moderators`)
VALUES ('welt', 245, 0, '', '', '');
