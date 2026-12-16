<?php
/*
 * Funktion „Wochenaufgaben“ ([sw_wochenaufgaben], Seite /wochenaufgaben/).
 * Jede Woche (Mo 00:00 – So 23:59, Europe/Berlin) Aufgaben aus SW_WA_POOL. Bis KW 49/2026 drei im Spiel und eine bzw. zwei auf der Website
 * (sw_wa_tasks_alt(), Reihenfolge aus md5(Woche:Aufgabe)). Ab KW 50/2026 (SW_WA_V2_AB, SW-331) sechs Aufgaben aus dem großen Katalog:
 * im Spiel leicht/mittel/mittel/schwer, auf der Website leicht/mittel – gewichtet gezogen, ohne Aufgaben der Vorwoche, je Gruppe eine,
 * Dungeons nur, wenn sie im Kapitel offen sind (sw_wa_draw()). Der Plan wird gemerkt (Option sw_wa_plan), die nächste Woche schon
 * für den Ausblick. Aufgaben mit 'ab' werden erst ab dieser Woche gezogen, damit sich eine laufende Woche nie ändert.
 * Nachweis pro Charakter (nur Konten, die mit einem Website-Nutzer verbunden sind – Login = Account-Name wie in sw-ruhm.php):
 *   level, rare, boss, quest, tage  sw_livemap_feed (is_bot = 0) – alle 5 Minuten nach wp_sw_wa_feed kopiert (der Feed hält nur 24 h)
 *   elite, pvp, duell, dungeonboss,  ebenso; Kämpfe zählen auch für Gruppenmitglieder in der Nähe (wp_sw_wa_kredit, sw_wa_collect_gruppe())
 *   endboss, gebiete, gruppenquest   Quest-Gebiet/-Art aus acore_world.quest_template
 *   bg, bgsieg                      pvpstats_players + pvpstats_battlegrounds.date
 *   wandern                         sw_laufstrecke_tag.fuss_m
 *   schiff, flug, beruf, nebenberuf Stand jetzt − Stand zu Wochenbeginn (wp_sw_wa_stand aus sw_laufstrecke bzw. character_skills)
 *   auktion, kodex, questtipp       sw_ah_verkauf (Käufer oder Verkäufer), mod_lore_codex_discovered.time, sw_wdb_tipp (quelle spieler)
 *   erwaehnung, raetselvoll         Website: Taverne mit „@“, Rätsel mit allen Antworten richtig (Nutzer-Meta sw_rt_<Woche>)
 *   erfolg                          character_achievement.date
 *   erzfeind                        character_nemesis_monthly_kills.last_kill_at
 *   belagerung                      während einer Belagerung (sw_livemap_events) im Stadtgebiet (sw_livemap, eigene Fraktion) –
 *                                   gesammelt in wp_sw_wa_siege – und sw_livemap_siege_history meldet „gehalten“
 *   raetsel, taverne                Website: Nutzer-Meta sw_rt_<Woche> bzw. eigene Themen/Antworten in der Taverne
 *   bild, tipp, brief               Website: aufgenommene Einsendung im Bildarchiv (Anhang, _sw_ba quelle upload), Tipp im Tippspiel,
 *                                   Brief an einen Bot (wp_sw_tipp.created bzw. wp_sw_botpost.created)
 *   umfrage                         Website: Stimme in einer Umfrage (wp_sw_umfrage_stimme.created) – nur gezogen, wenn zu Wochenbeginn eine läuft
 *   arena                           gewerteter Arenakampf (log_arena_memberstats + log_arena_fights.time) oder Anmeldung eines Teams zum
 *                                   Wochenturnier (sw_turnier_team.angemeldet, mitglieder) – nur gezogen, wenn ein Spieler Höchststufe hat
 * Erledigtes trägt der Takt (alle 5 Minuten) in wp_sw_wa_done ein (Woche, Aufgabe, Nutzer; Aufgabe 99 = alle geschafft).
 * Ausgewertet wird die laufende Woche; die Vorwoche noch bis Montag 24 Uhr (z. B. Belagerung über Mitternacht).
 * Ruhm gibt es erst beim Abholen: Knopf auf der Seite → REST POST /wp-json/sw-wa/v1/abholen (Nonce wp_rest + sw_wa_abholen),
 * ohne JavaScript dasselbe als Formular. sw_wa_claim() prüft Anmeldung, Schalter „an“, Frist und den eigenen Eintrag,
 * sperrt über wp_sw_wa_done.belohnt (0 → Betrag) und bucht über sw_ruhm_give() (myCred sw_wochenaufgabe,
 * ref_id = Woche*100 + Aufgabe; Bonus sw_wochenheld, ref_id = Woche). Abholbar: laufende Woche und Vorwoche, danach verfallen.
 * Früher automatisch gebuchte Belohnungen gelten über ihre myCred-Buchung als abgeholt.
 * Von Hand: wp sw-wochenaufgaben takt [--trocken]  ·  wp sw-wochenaufgaben aufgaben [--wochen=4]
 */
defined('ABSPATH') || exit;

const SW_WA_DB = 2;   // 2: Feed mit Karte, Gruppenanteil (kredit), Wochenstand (stand) – SW-331
const SW_WA_SPIEL = 3;   // Aufgaben im Spiel pro Woche
const SW_WA_WEB = 1;     // Aufgaben auf der Website pro Woche
const SW_WA_BONUS = 20;  // alle Aufgaben einer Woche geschafft
const SW_WA_ALLE = 99;   // Aufgaben-Nummer für den Bonus
const SW_WA_CITY_ZONES = [0 => 1519, 1 => 1537, 2 => 1657, 3 => 3557, 4 => 1637, 5 => 1497, 6 => 1638, 7 => 3487];
// Nummer => Aufgabe. Die Nummern sind Teil der myCred-ref_id – nie umnummerieren, nur anhängen.
const SW_WA_POOL = [
    1 => ['stufe' => 'leicht', 'gruppe' => 'alltag', 'art' => 'level', 'ziel' => 1, 'ruhm' => 15, 'icon' => 'achievement_level_10', 'titel' => 'Steig eine Stufe auf',
        'text' => 'Bring einen deiner Charaktere eine Stufe weiter – ein frischer Charakter zählt genauso.'],
    2 => ['stufe' => 'leicht', 'gruppe' => 'entdecken', 'art' => 'erfolg', 'ziel' => 3, 'ruhm' => 15, 'icon' => 'achievement_general', 'titel' => 'Erringe drei Erfolge',
        'text' => 'Drei neue Erfolge, ganz gleich welche und mit welchem Charakter.'],
    3 => ['stufe' => 'mittel', 'gruppe' => 'kampf', 'art' => 'rare', 'ziel' => 1, 'ruhm' => 20, 'icon' => 'ability_hunter_markedfordeath', 'titel' => 'Erlege einen seltenen Gegner',
        'text' => 'Seltene Gegner zeigen sich nur ab und zu. Im Bestiarium steht, wo die Jäger zuletzt welche gesehen haben.', 'link' => 'bestiarium'],
    4 => ['stufe' => 'mittel', 'gruppe' => 'dungeon', 'art' => 'boss', 'ziel' => 1, 'ruhm' => 20, 'icon' => 'achievement_boss_edwinvancleef', 'titel' => 'Besiege einen Boss',
        'text' => 'Ein Boss in einem Dungeon oder ein Weltboss unter freiem Himmel.'],
    5 => ['stufe' => 'leicht', 'gruppe' => 'quest', 'art' => 'quest', 'ziel' => 10, 'ruhm' => 15, 'icon' => 'achievement_quests_completed_06', 'titel' => 'Schließe zehn Quests ab',
        'text' => 'Zehn erledigte Quests, auch verteilt auf mehrere Charaktere.'],
    6 => ['stufe' => 'schwer', 'gruppe' => 'kampf', 'gewicht' => 8, 'art' => 'erzfeind', 'ziel' => 1, 'ruhm' => 30, 'icon' => 'spell_shadow_deathcoil', 'titel' => 'Bring einen Erzfeind zur Strecke',
        'text' => 'Die Steckbriefe hängen am Kopfgeldbrett. Das Kopfgeld bekommst du obendrein.', 'link' => 'kopfgeld'],
    7 => ['stufe' => 'schwer', 'gruppe' => 'krieg', 'gewicht' => 6, 'art' => 'belagerung', 'ziel' => 1, 'ruhm' => 30, 'icon' => 'achievement_bg_defendxtowers_av', 'titel' => 'Wehre eine Belagerung ab',
        'text' => 'Sei in einer Hauptstadt deiner Fraktion, während sie belagert wird – und sie muss standhalten.', 'link' => 'stadtwache'],
    8 => ['stufe' => 'leicht', 'gruppe' => 'alltag', 'art' => 'tage', 'ziel' => 3, 'ruhm' => 15, 'icon' => 'spell_holy_borrowedtime', 'titel' => 'Sei an drei Tagen im Spiel',
        'text' => 'Schau an drei verschiedenen Tagen dieser Woche in Azeroth vorbei.'],
    9 => ['stufe' => 'leicht', 'gruppe' => 'raetsel', 'art' => 'raetsel', 'ziel' => 1, 'ruhm' => 10, 'web' => 'raetsel', 'icon' => 'inv_misc_book_11', 'titel' => 'Mach beim Rätsel der Woche mit',
        'text' => 'Fünf Fragen über Azeroth. Hier zählt das Mitmachen, nicht das Ergebnis.', 'link' => 'raetsel'],
    10 => ['stufe' => 'leicht', 'gruppe' => 'taverne', 'art' => 'taverne', 'ziel' => 1, 'ruhm' => 10, 'web' => 'taverne', 'icon' => 'inv_drink_05', 'titel' => 'Schreib in der Taverne',
        'text' => 'Häng ein Thema ans Schwarze Brett oder antworte auf eines.', 'link' => 'taverne'],
    // ab KW 48/2026 ('ab' = erste Woche, in der die Aufgabe gezogen werden kann – so ändert sich keine laufende Woche)
    11 => ['stufe' => 'leicht', 'gruppe' => 'bild', 'art' => 'bild', 'ziel' => 1, 'ruhm' => 10, 'web' => 'bildhochladen', 'ab' => 202648, 'icon' => 'inv_misc_spyglass_02', 'titel' => 'Schick ein Bild ins Bildarchiv',
        'text' => 'Ein Screenshot, eine Zeichnung, Fan-Kunst – Hauptsache Azeroth. Es zählt jedes Bild, das ins Archiv aufgenommen wird.', 'link' => 'bildarchiv'],
    12 => ['stufe' => 'leicht', 'gruppe' => 'tipp', 'art' => 'tipp', 'ziel' => 1, 'ruhm' => 10, 'web' => 'tippspiel', 'ab' => 202648, 'icon' => 'inv_misc_dice_01', 'titel' => 'Gib einen Tipp ab',
        'text' => 'Hält die nächste belagerte Stadt stand? Setz ein paar Ruhmespunkte darauf – ob du richtig liegst, ist egal.', 'link' => 'tippspiel'],
    13 => ['stufe' => 'leicht', 'gruppe' => 'post', 'art' => 'brief', 'ziel' => 1, 'ruhm' => 10, 'web' => 'botpost', 'ab' => 202648, 'icon' => 'inv_letter_15', 'titel' => 'Schreib einem Bot einen Brief',
        'text' => 'Die Antwort kommt nach ein paar Minuten per Spielpost – im Ton des Bots.', 'link' => 'brief-an-einen-bot'],
    // 'wenn' = nur ziehen, wenn die Bedingung zu Wochenbeginn erfüllt ist (sw_wa_wenn(), einmal je Woche gemerkt)
    14 => ['stufe' => 'leicht', 'gruppe' => 'umfrage', 'art' => 'umfrage', 'ziel' => 1, 'ruhm' => 10, 'web' => 'umfragen', 'ab' => 202648, 'wenn' => 'umfrage', 'icon' => 'inv_misc_note_02',
        'titel' => 'Stimm bei der Umfrage ab', 'text' => 'Gerade läuft eine Umfrage – sag uns deine Meinung. Eine Stimme genügt.', 'link' => 'umfragen'],
    15 => ['stufe' => 'mittel', 'gruppe' => 'krieg', 'art' => 'arena', 'ziel' => 1, 'ruhm' => 20, 'ab' => 202648, 'wenn' => 'hoechststufe', 'icon' => 'achievement_arena_3v3_1',
        'titel' => 'Kämpf in der Arena', 'text' => 'Bestreite einen gewerteten Arenakampf – oder melde dein Team zum Wochenturnier an. Beides geht ab Höchststufe.', 'link' => 'arena'],

    // ---- großer Katalog ab KW 50/2026 (SW-331): 'stufe' leicht/mittel/schwer, 'gruppe' = höchstens eine Aufgabe je Gruppe und Woche,
    // 'gewicht' (Standard 10) für die Ziehung, 'karte' = nur wenn der Dungeon im laufenden Kapitel offen ist (acore_world.disables),
    // 'teilt' = die Gruppe teilt sich ihr Gewicht (viele Dungeons verdrängen sonst alles andere), 'einheit'/'teiler' für die Anzeige.
    16 => ['stufe' => 'mittel', 'gruppe' => 'kampf', 'art' => 'elite', 'ziel' => 5, 'ruhm' => 20, 'ab' => 202650, 'icon' => 'ability_warrior_innerrage',
        'titel' => 'Besiege fünf Elitegegner', 'text' => 'Gegner mit dem goldenen Drachen am Bild halten einiges aus – draußen in der Welt wie in Dungeons.'],
    17 => ['stufe' => 'mittel', 'gruppe' => 'krieg', 'art' => 'pvp', 'ziel' => 3, 'ruhm' => 25, 'ab' => 202650, 'icon' => 'achievement_pvp_a_01',
        'titel' => 'Besiege drei Gegner im PvP', 'text' => 'Im Schlachtfeld oder draußen in der Welt: Jeder Spieler und jeder Bot zählt, den du im Kampf besiegst.'],
    18 => ['stufe' => 'leicht', 'gruppe' => 'krieg', 'gewicht' => 6, 'art' => 'duell', 'ziel' => 1, 'ruhm' => 10, 'ab' => 202650, 'icon' => 'ability_dualwield',
        'titel' => 'Gewinne ein Duell', 'text' => 'Fordere jemanden heraus – einen Freund, einen Fremden oder einen Bot – und geh als Sieger vom Platz.'],
    19 => ['stufe' => 'mittel', 'gruppe' => 'krieg', 'art' => 'bg', 'ziel' => 1, 'ruhm' => 20, 'ab' => 202650, 'wenn' => 'stufe10', 'icon' => 'achievement_pvp_a_02',
        'titel' => 'Kämpf in einem Schlachtfeld', 'text' => 'Melde dich bei einem Kampfmeister an. Ab Stufe 10 wartet die Kriegshymnenschlucht – gewinnen musst du nicht.'],
    20 => ['stufe' => 'schwer', 'gruppe' => 'krieg', 'art' => 'bgsieg', 'ziel' => 1, 'ruhm' => 30, 'ab' => 202650, 'wenn' => 'stufe10', 'icon' => 'achievement_bg_win_wsg_x_times',
        'titel' => 'Gewinne ein Schlachtfeld', 'text' => 'Diesmal zählt nur der Sieg: Deine Seite muss das Schlachtfeld für sich entscheiden.'],
    21 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'gewicht' => 8, 'art' => 'dungeonboss', 'ziel' => 3, 'ruhm' => 35, 'ab' => 202650, 'icon' => 'achievement_dungeon_classicdungeonmaster',
        'titel' => 'Besiege drei Dungeonbosse', 'text' => 'Ganz gleich in welchem Dungeon – drei Bosse, gern auch an mehreren Abenden.'],
    22 => ['stufe' => 'mittel', 'gruppe' => 'quest', 'art' => 'gebiete', 'ziel' => 3, 'ruhm' => 20, 'ab' => 202650, 'icon' => 'inv_misc_map_01',
        'titel' => 'Erledige Quests in drei Gebieten', 'text' => 'Mindestens eine abgeschlossene Quest in drei verschiedenen Gebieten. Raus aus dem Heimatwald!'],
    23 => ['stufe' => 'mittel', 'gruppe' => 'quest', 'art' => 'gruppenquest', 'ziel' => 1, 'ruhm' => 25, 'ab' => 202650, 'icon' => 'inv_misc_groupneedmore',
        'titel' => 'Schließ eine Gruppenquest ab', 'text' => 'Eine Gruppen- oder Dungeonquest – allein kaum zu schaffen, mit Gefährten oder Bots an deiner Seite schon.'],
    24 => ['stufe' => 'schwer', 'gruppe' => 'quest', 'art' => 'quest', 'ziel' => 25, 'ruhm' => 30, 'ab' => 202650, 'icon' => 'achievement_quests_completed_08',
        'titel' => 'Schließ 25 Quests ab', 'text' => 'Eine ordentliche Questwoche – auch verteilt auf mehrere Charaktere.'],
    25 => ['stufe' => 'mittel', 'gruppe' => 'alltag', 'art' => 'level', 'ziel' => 3, 'ruhm' => 25, 'ab' => 202650, 'icon' => 'achievement_level_20',
        'titel' => 'Steig drei Stufen auf', 'text' => 'Drei Stufenaufstiege, gern mit verschiedenen Charakteren. Ein frischer Charakter kommt schnell voran.'],
    26 => ['stufe' => 'mittel', 'gruppe' => 'alltag', 'art' => 'tage', 'ziel' => 5, 'ruhm' => 20, 'ab' => 202650, 'icon' => 'inv_misc_pocketwatch_01',
        'titel' => 'Sei an fünf Tagen im Spiel', 'text' => 'Fünf verschiedene Tage in dieser Woche – ein kurzer Besuch genügt jeweils.'],
    27 => ['stufe' => 'leicht', 'gruppe' => 'reise', 'art' => 'wandern', 'ziel' => 15000, 'ruhm' => 15, 'ab' => 202650, 'icon' => 'inv_boots_05',
        'einheit' => 'km', 'teiler' => 1000, 'titel' => 'Leg 15 Kilometer zu Fuß zurück', 'text' => 'Jeder Schritt zählt, solange du läufst – Reittier, Schiff und Greif nicht.'],
    28 => ['stufe' => 'leicht', 'gruppe' => 'reise', 'art' => 'schiff', 'ziel' => 1000, 'ruhm' => 15, 'ab' => 202650, 'icon' => 'achievement_dungeon_hordeairship',
        'einheit' => 'km', 'teiler' => 1000, 'titel' => 'Reise mit Schiff, Zeppelin oder Tiefenbahn', 'text' => 'Ein Kilometer an Bord genügt – das ist etwa eine Überfahrt. Wo gerade welches Schiff fährt, zeigt die Weltkarte.', 'link' => 'karte'],
    29 => ['stufe' => 'leicht', 'gruppe' => 'reise', 'art' => 'flug', 'ziel' => 2000, 'ruhm' => 10, 'ab' => 202650, 'icon' => 'ability_mount_gryphon_01',
        'einheit' => 'km', 'teiler' => 1000, 'titel' => 'Flieg mit Greif oder Windreiter', 'text' => 'Zwei Kilometer auf einer Flugroute. Den Flugmeister findest du in fast jeder Stadt.'],
    30 => ['stufe' => 'mittel', 'gruppe' => 'handwerk', 'art' => 'beruf', 'ziel' => 15, 'ruhm' => 20, 'ab' => 202650, 'icon' => 'trade_blacksmithing',
        'titel' => 'Steigere deine Berufe um 15 Punkte', 'text' => 'Schmieden, Kräuterkunde, Bergbau und alle anderen Hauptberufe – die Punkte aller Charaktere zählen zusammen.'],
    31 => ['stufe' => 'leicht', 'gruppe' => 'handwerk', 'art' => 'nebenberuf', 'ziel' => 10, 'ruhm' => 15, 'ab' => 202650, 'icon' => 'inv_misc_food_15',
        'titel' => 'Koch, angle oder verbinde Wunden', 'text' => 'Zehn Punkte in Kochkunst, Angeln oder Erster Hilfe, zusammengezählt.'],
    32 => ['stufe' => 'leicht', 'gruppe' => 'handel', 'art' => 'auktion', 'ziel' => 1, 'ruhm' => 15, 'ab' => 202650, 'icon' => 'inv_misc_coin_02',
        'titel' => 'Handle im Auktionshaus', 'text' => 'Kauf etwas im Auktionshaus oder verkauf dort etwas. Was gerade gefragt ist, zeigt die Börse.', 'link' => 'boerse'],
    33 => ['stufe' => 'leicht', 'gruppe' => 'entdecken', 'art' => 'kodex', 'ziel' => 1, 'ruhm' => 15, 'ab' => 202650, 'icon' => 'inv_misc_book_09',
        'titel' => 'Entdecke etwas für den Kodex', 'text' => 'Alte Schriften, Orte und Gestalten mit Geschichte – jede neue Entdeckung im Kodex zählt.', 'link' => 'kodex'],
    34 => ['stufe' => 'leicht', 'gruppe' => 'entdecken', 'gewicht' => 4, 'art' => 'questtipp', 'ziel' => 1, 'ruhm' => 10, 'ab' => 202650, 'icon' => 'inv_misc_note_01',
        'titel' => 'Hinterlass einen Tipp in der Quest-Hilfe', 'text' => 'Im Hilfe-Fenster im Spiel kannst du zu jeder Quest einen Tipp für alle anderen schreiben.'],
    35 => ['stufe' => 'leicht', 'gruppe' => 'taverne', 'art' => 'erwaehnung', 'ziel' => 1, 'ruhm' => 10, 'web' => 'taverne', 'ab' => 202650, 'icon' => 'inv_drink_08',
        'titel' => 'Ruf einen Bot in die Taverne', 'text' => 'Erwähne in einem Beitrag oder einer Antwort einen Bot mit @Name – er antwortet dir.', 'link' => 'taverne'],
    36 => ['stufe' => 'mittel', 'gruppe' => 'taverne', 'art' => 'taverne', 'ziel' => 3, 'ruhm' => 20, 'web' => 'taverne', 'ab' => 202650, 'icon' => 'inv_drink_05',
        'titel' => 'Schreib drei Beiträge in der Taverne', 'text' => 'Neue Themen und Antworten zählen beide.', 'link' => 'taverne'],
    37 => ['stufe' => 'mittel', 'gruppe' => 'post', 'art' => 'brief', 'ziel' => 3, 'ruhm' => 20, 'web' => 'botpost', 'ab' => 202650, 'icon' => 'inv_letter_15',
        'titel' => 'Schreib Bots drei Briefe', 'text' => 'Drei Briefe – an einen Bot oder an drei verschiedene. Die Antworten kommen per Spielpost.', 'link' => 'brief-an-einen-bot'],
    38 => ['stufe' => 'mittel', 'gruppe' => 'raetsel', 'art' => 'raetselvoll', 'ziel' => 1, 'ruhm' => 20, 'web' => 'raetsel', 'ab' => 202650, 'icon' => 'inv_misc_book_11',
        'titel' => 'Lös das Rätsel der Woche fehlerfrei', 'text' => 'Alle Fragen richtig – du hast nur einen Versuch. Das Bestiarium und der Kodex helfen.', 'link' => 'raetsel'],
    // Dungeons: Endboss besiegen (Eintrag = creature_template, Karte = Dungeon); nur, wenn der Dungeon im Kapitel offen ist
    39 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 639, 'karte' => 36, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_edwinvancleef', 'titel' => 'Bezwinge Edwin van Cleef', 'text' => 'Tief in den Todesminen unter Mondbruch baut der Anführer der Defias an seinem Schiff. Halte ihn auf.'],
    40 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 11520, 'karte' => 389, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'spell_shadow_summonfelhunter', 'titel' => 'Bezwinge Taragaman den Hungerleider', 'text' => 'Unter Orgrimmar, im Flammenschlund, sammelt sich die Brennende Klinge. Ihr Dämon wartet am Ende der Höhle.'],
    41 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 3654, 'karte' => 43, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_mutanus_the_devourer', 'titel' => 'Bezwinge Mutanus den Verschlinger', 'text' => 'In den Höhlen des Wehklagens erwacht der Albtraum, wenn Naralex geweckt wird.'],
    42 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 4275, 'karte' => 33, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_dungeon_classicdungeonmaster', 'titel' => 'Bezwinge Erzmagier Arugal', 'text' => 'Oben in der Burg Schattenfang hält Arugal seine Worgen zusammen.'],
    43 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 4829, 'karte' => 48, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_bazil_akumai', 'titel' => 'Bezwinge Aku\'mai', 'text' => 'Ganz unten in der Tiefschwarzen Grotte ruht das Schoßtier der Alten Götter.'],
    44 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 1716, 'karte' => 34, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_bazil_thredd', 'titel' => 'Bezwinge Bazil Thredd', 'text' => 'Im Verlies von Sturmwind hat der Defias-Anführer einen Aufstand angezettelt.'],
    45 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 7800, 'karte' => 90, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_mekgineer_thermaplugg-', 'titel' => 'Bezwinge Robogenieur Thermadraht', 'text' => 'Gnomeregan ist verseucht, und der Verräter sitzt mitten in seiner Maschinenhalle.'],
    46 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 4421, 'karte' => 47, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_charlgarazorflank', 'titel' => 'Bezwinge Charlga Klingenflanke', 'text' => 'Die Kral der Klingenhauer ist ein Dornengewirr – die Herrin der Stachelebern wohnt ganz hinten.'],
    47 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 3977, 'karte' => 189, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_dungeon_classicdungeonmaster', 'titel' => 'Bezwinge Hochinquisitorin Weißsträhne', 'text' => 'In der Kathedrale des Scharlachroten Klosters wacht sie über ihren Kommandanten.'],
    48 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 7358, 'karte' => 129, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_amnennar_the_coldbringer', 'titel' => 'Bezwinge Amnennar den Kältebringer', 'text' => 'Auf den Hügeln der Klingenhauer sammelt ein Lich die Toten um sich.'],
    49 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 2748, 'karte' => 70, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_archaedas', 'titel' => 'Bezwinge Archaedas', 'text' => 'Im Herzen von Uldaman erwacht der Steinwächter der Titanen.'],
    50 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 7267, 'karte' => 209, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_chiefukorzsandscalp', 'titel' => 'Bezwinge Häuptling Ukorz Sandskalp', 'text' => 'Zul\'Farrak, die Trollstadt in der Wüste – der Häuptling thront über der Treppe.'],
    51 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 12201, 'karte' => 349, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_princesstheradras', 'titel' => 'Bezwinge Prinzessin Theradras', 'text' => 'Tief in Maraudon lauert die Elementarprinzessin am Grund der Höhlen.'],
    52 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 5709, 'karte' => 109, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_shadeoferanikus', 'titel' => 'Bezwinge Eranikus\' Schemen', 'text' => 'Im Versunkenen Tempel spukt der Schatten des grünen Drachen.'],
    53 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 9019, 'karte' => 230, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_boss_emperordagranthaurissan', 'titel' => 'Bezwinge Imperator Dagran Thaurissan', 'text' => 'In den Schwarzfelstiefen herrscht der Dunkeleisenkaiser über seine Stadt.'],
    54 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 9568, 'karte' => 229, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_dungeon_classicdungeonmaster', 'titel' => 'Bezwinge Oberanführer Wyrmthalak', 'text' => 'In der Unteren Schwarzfelsspitze befehligt er die Orcs des Schwarzfelsclans.'],
    55 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 11501, 'karte' => 429, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_dungeon_classicdungeonmaster', 'titel' => 'Bezwinge König Gordok', 'text' => 'Im Norden von Düsterbruch sitzt der Ogerkönig auf seinem Thron – noch.'],
    56 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 10440, 'karte' => 329, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_dungeon_classicdungeonmaster', 'titel' => 'Bezwinge Baron Totenschwur', 'text' => 'Im toten Teil von Stratholme wartet der Baron – und die Uhr läuft.'],
    57 => ['stufe' => 'schwer', 'gruppe' => 'dungeon', 'teilt' => 1, 'gewicht' => 14, 'art' => 'endboss', 'entry' => 1853, 'karte' => 289, 'ziel' => 1, 'ruhm' => 35, 'ab' => 202650,
        'icon' => 'achievement_dungeon_classicdungeonmaster', 'titel' => 'Bezwinge Dunkelmeister Gandling', 'text' => 'In der Scholomance lehrt der Dunkelmeister die Nekromantie – sein Unterricht endet heute.'],    // Website: Bilder zur Wissensdatenbank, Fest-Aktion, Wachdienst
    58 => ['stufe' => 'mittel', 'gruppe' => 'bild', 'art' => 'wdbbild', 'ziel' => 1, 'ruhm' => 20, 'web' => 'bildhochladen', 'ab' => 202650, 'icon' => 'inv_misc_book_06',
        'titel' => 'Bebildere einen Artikel der Wissensdatenbank', 'text' => 'Lade unter einem Artikel ein Bild hoch, das zeigt, worum es geht – eine Figur, einen Ort, ein Wesen. Es zählt, sobald es aufgenommen ist.', 'link' => 'wissen'],
    59 => ['stufe' => 'mittel', 'gruppe' => 'bild', 'gewicht' => 6, 'art' => 'wdbbilderst', 'ziel' => 1, 'ruhm' => 25, 'web' => 'bildhochladen', 'ab' => 202650, 'icon' => 'inv_misc_spyglass_03',
        'titel' => 'Schenk einem Artikel sein erstes Bild', 'text' => 'Such dir in der Wissensdatenbank einen Artikel, zu dem es noch kein Bild gibt, und lade das erste hoch.', 'link' => 'wissen'],
    60 => ['stufe' => 'mittel', 'gruppe' => 'bild', 'art' => 'bild', 'ziel' => 3, 'ruhm' => 20, 'web' => 'bildhochladen', 'ab' => 202650, 'icon' => 'inv_misc_spyglass_02',
        'titel' => 'Schick drei Bilder ins Bildarchiv', 'text' => 'In die Galerie oder unter Artikel der Wissensdatenbank – jedes aufgenommene Bild zählt.', 'link' => 'bildarchiv'],
    61 => ['stufe' => 'leicht', 'gruppe' => 'fest', 'gewicht' => 14, 'art' => 'festaktion', 'ziel' => 1, 'ruhm' => 10, 'web' => 'festaktionen', 'wenn' => 'fest', 'ab' => 202650,
        'icon' => 'inv_misc_gift_03', 'titel' => 'Mach bei der Fest-Aktion mit', 'text' => 'Adventstürchen, Glücksrad, Eiersuche oder Süßes oder Saures – was das Fest gerade bietet. Auch eine Niete zählt.', 'link' => 'festaktion'],
    62 => ['stufe' => 'mittel', 'gruppe' => 'wache', 'art' => 'wachsold', 'ziel' => 1, 'ruhm' => 20, 'web' => 'wachdienst', 'ab' => 202650, 'icon' => 'ability_townwatch',
        'titel' => 'Halte einen Wachdienst bis zum Ende durch', 'text' => 'Stell dein Wachkommando auf und bring die zwölf Stunden ohne Fehl zu Ende – dann gibt es den Sold.', 'link' => 'stadtwache'],
];
const SW_WA_WEB2_AB = 202648; // ab dieser Woche zwei Aufgaben auf der Website (vorher SW_WA_WEB)
// Ab dieser Woche: großer Katalog, sechs Aufgaben (Plätze nach Schwierigkeit), keine Wiederholung aus der Vorwoche, Bonus 25 (SW-331)
const SW_WA_V2_AB = 202650;
const SW_WA_V2_BONUS = 25;
const SW_WA_V2_SLOTS = [['spiel', 'leicht'], ['spiel', 'mittel'], ['spiel', 'mittel'], ['spiel', 'schwer'], ['web', 'leicht'], ['web', 'mittel']];
const SW_WA_STUFEN = ['leicht' => 1, 'mittel' => 2, 'schwer' => 3];
const SW_WA_GRUPPEN = ['kampf' => 'Kampf', 'dungeon' => 'Dungeon', 'krieg' => 'Krieg', 'quest' => 'Quests', 'reise' => 'Reisen', 'handwerk' => 'Handwerk',
    'handel' => 'Handel', 'entdecken' => 'Entdecken', 'alltag' => 'Abenteuer', 'raetsel' => 'Rätsel', 'taverne' => 'Taverne', 'bild' => 'Bildarchiv',
    'tipp' => 'Tippspiel', 'post' => 'Spielpost', 'umfrage' => 'Umfrage', 'fest' => 'Fest', 'wache' => 'Stadtwache'];
const SW_WA_HAUPTBERUFE = [164, 165, 171, 182, 186, 197, 202, 333, 393, 755, 773];
const SW_WA_NEBENBERUFE = [129, 185, 356];
const SW_WA_STAND_ARTEN = ['schiff', 'flug', 'beruf', 'nebenberuf']; // Fortschritt = Wert jetzt − Wert zu Wochenbeginn (wp_sw_wa_stand)
const SW_WA_WELTKARTEN = [0, 1, 530, 571, 609]; // Kontinente – alles andere ist eine Instanz

function sw_wa_t(string $name): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_wa_' . $name;
}

function sw_wa_install(): void {
    if ((int) get_option('sw_wa_db') >= SW_WA_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $cs = $wpdb->get_charset_collate();
    dbDelta('CREATE TABLE ' . sw_wa_t('feed') . " (
  feed_id bigint(20) unsigned NOT NULL,
  ts int(10) unsigned NOT NULL DEFAULT 0,
  tag int(10) unsigned NOT NULL DEFAULT 0,
  art varchar(12) NOT NULL DEFAULT '',
  guid int(10) unsigned NOT NULL DEFAULT 0,
  account int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  entry int(10) unsigned NOT NULL DEFAULT 0,
  wert int(11) NOT NULL DEFAULT 0,
  bestie tinyint(1) NOT NULL DEFAULT 0,
  map smallint(5) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (feed_id),
  KEY account (account,art,ts)
) $cs;");
    // Gruppenanteil: Boss, seltener Gegner oder Elite, den ein Gruppenmitglied (auch ein Bot) in der Nähe erlegt hat
    dbDelta('CREATE TABLE ' . sw_wa_t('kredit') . " (
  feed_id bigint(20) unsigned NOT NULL,
  guid int(10) unsigned NOT NULL,
  account int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  ts int(10) unsigned NOT NULL DEFAULT 0,
  art varchar(12) NOT NULL DEFAULT '',
  entry int(10) unsigned NOT NULL DEFAULT 0,
  map smallint(5) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (feed_id,guid),
  KEY account (account,art,ts)
) $cs;");
    // Wochenstand: Zählerstand je Charakter beim ersten Takt der Woche (Schiff-/Flugstrecke, Berufspunkte)
    dbDelta('CREATE TABLE ' . sw_wa_t('stand') . " (
  woche int(10) unsigned NOT NULL,
  guid int(10) unsigned NOT NULL,
  art varchar(12) NOT NULL,
  wert bigint(20) NOT NULL DEFAULT 0,
  account int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  PRIMARY KEY  (woche,guid,art)
) $cs;");
    dbDelta('CREATE TABLE ' . sw_wa_t('siege') . " (
  started int(10) unsigned NOT NULL,
  city tinyint(3) unsigned NOT NULL,
  guid int(10) unsigned NOT NULL,
  account int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  race tinyint(3) unsigned NOT NULL DEFAULT 0,
  erst int(10) unsigned NOT NULL DEFAULT 0,
  zuletzt int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (started,city,guid),
  KEY account (account)
) $cs;");
    dbDelta('CREATE TABLE ' . sw_wa_t('done') . " (
  woche int(10) unsigned NOT NULL,
  aufgabe smallint(5) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  guid int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  ts int(10) unsigned NOT NULL DEFAULT 0,
  ruhm smallint(5) unsigned NOT NULL DEFAULT 0,
  belohnt smallint(5) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (woche,aufgabe,user_id),
  KEY user_id (user_id)
) $cs;");
    update_option('sw_wa_db', SW_WA_DB, false);
}

// ---------------------------------------------------------------- Woche & Auswahl
/** Woche mit Versatz: ['key' => 202645, 'kw' => 45, 'von' => Mo 00:00, 'bis' => nächster Mo 00:00] (Europe/Berlin). */
function sw_wa_week(int $offset = 0): array {
    $tz = new DateTimeZone('Europe/Berlin');
    $mon = (new DateTimeImmutable('now', $tz))->modify('monday this week')->setTime(0, 0);
    if ($offset) $mon = $mon->modify(($offset > 0 ? '+' : '') . (7 * $offset) . ' days');
    return ['key' => (int) $mon->format('oW'), 'kw' => (int) $mon->format('W'), 'von' => $mon->getTimestamp(),
        'bis' => $mon->modify('+7 days')->getTimestamp()];
}

/** Woche zu einem Schlüssel (JJJJWW), gleicher Aufbau wie sw_wa_week(). */
function sw_wa_week_of(int $key): array {
    $mon = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->setISODate(intdiv($key, 100), $key % 100, 1)->setTime(0, 0);
    return ['key' => (int) $mon->format('oW'), 'kw' => (int) $mon->format('W'), 'von' => $mon->getTimestamp(),
        'bis' => $mon->modify('+7 days')->getTimestamp()];
}

/** Schlüssel der Woche $n Wochen vor bzw. nach $key. */
function sw_wa_key_add(int $key, int $n): int {
    return (int) (new DateTimeImmutable('@' . (sw_wa_week_of($key)['von'] + 7 * DAY_IN_SECONDS * $n + 3 * DAY_IN_SECONDS)))
        ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('oW');
}

/** Tag (JJJJMMTT, Europe/Berlin) eines Zeitpunkts. */
function sw_wa_tag(int $ts): int {
    return (int) (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Ymd');
}

/** Die Aufgaben einer Woche: [Nummer => Aufgabe + ['nr' => Nummer]]. Ab SW_WA_V2_AB aus dem Wochenplan (sw_wa_plan()). */
function sw_wa_tasks(array $w): array {
    if ((int) $w['key'] >= SW_WA_V2_AB) {
        $out = [];
        foreach (sw_wa_plan((int) $w['key']) as $nr) {
            if (isset(SW_WA_POOL[$nr])) $out[$nr] = SW_WA_POOL[$nr] + ['nr' => $nr];
        }
    } else {
        $out = sw_wa_tasks_alt($w);
    }
    // SW-2: Belagerungen aus → die Aufgabe ist nicht zu schaffen und verschwindet (auch aus schon gezogenen Wochen)
    if (!(!function_exists('sw_system_an') || sw_system_an('belagerung'))) $out = array_filter($out, fn($t) => ($t['art'] ?? '') !== 'belagerung');
    return $out;
}

/** Auswahl bis KW 49/2026: drei im Spiel, eine bzw. zwei auf der Website, gemischt über md5(Woche:Aufgabe). Unverändert lassen. */
function sw_wa_tasks_alt(array $w): array {
    $game = [];
    $web = [];
    foreach (SW_WA_POOL as $nr => $t) {
        if (!empty($t['ab']) && (int) $w['key'] < (int) $t['ab']) continue;
        if ((int) ($t['ab'] ?? 0) >= SW_WA_V2_AB) continue; // großer Katalog nur im neuen Plan
        if (!empty($t['wenn']) && !sw_wa_wenn($w, (string) $t['wenn'])) continue;
        if (empty($t['web'])) {
            $game[] = $nr;
        } elseif (!function_exists('sw_sw_state') || sw_sw_state($t['web']) !== 'aus') {
            $web[] = $nr;
        }
    }
    $nWeb = (int) $w['key'] >= SW_WA_WEB2_AB ? 2 : SW_WA_WEB;
    $mix = function (array $list) use ($w) {
        $h = fn($nr) => hexdec(substr(md5('sw-wa:' . $w['key'] . ':' . $nr), 0, 8)); // gut gemischt, aber jede Woche gleich
        usort($list, fn($a, $b) => $h($a) <=> $h($b));
        return $list;
    };
    $out = [];
    foreach (array_merge(array_slice($mix($game), 0, SW_WA_SPIEL), array_slice($mix($web), 0, $nWeb)) as $nr) {
        $out[$nr] = SW_WA_POOL[$nr] + ['nr' => $nr];
    }
    return $out;
}

/**
 * Wochenplan ab SW_WA_V2_AB: einmal gezogen und in der Option sw_wa_plan gemerkt (laufende und nächste Woche), damit sich eine Woche
 * nie ändert – auch nicht, wenn mittendrin ein Kapitel wechselt oder eine Umfrage startet. Die nächste Woche wird für den Ausblick schon
 * vorher gezogen und steht damit fest. Ohne gemerkten Plan (Vorschau weiter voraus, alte Wochen) wird nur gerechnet, nicht gespeichert.
 */
function sw_wa_plan(int $key, int $tiefe = 8): array {
    static $memo = [];
    if (isset($memo[$key])) return $memo[$key];
    $plans = get_option('sw_wa_plan', []);
    if (is_array($plans) && isset($plans[$key]) && is_array($plans[$key])) return $memo[$key] = array_map('intval', $plans[$key]);
    $prev = sw_wa_key_add($key, -1);
    if ($prev < SW_WA_V2_AB) $avoid = array_keys(sw_wa_tasks_alt(sw_wa_week_of($prev)));
    else $avoid = $tiefe > 0 ? sw_wa_plan($prev, $tiefe - 1) : [];
    $nrs = sw_wa_draw(sw_wa_week_of($key), $avoid);
    if ($nrs && in_array($key, [(int) sw_wa_week()['key'], (int) sw_wa_week(1)['key']], true)) {
        $plans = get_option('sw_wa_plan', []);
        $plans = is_array($plans) ? $plans : [];
        if (!isset($plans[$key])) { // ein gleichzeitiger Aufruf war schneller: dessen Plan gilt
            $plans[$key] = $nrs;
            ksort($plans);
            update_option('sw_wa_plan', array_slice($plans, -60, null, true), false);
        } else {
            $nrs = array_map('intval', $plans[$key]);
        }
    }
    return $memo[$key] = $nrs;
}

/** Ist ein Dungeon im laufenden Kapitel offen (nicht in acore_world.disables, sourceType 2)? Eine Stunde gemerkt. */
function sw_wa_karte_offen(int $map): bool {
    static $zu = null;
    if ($zu === null) {
        $zu = get_transient('sw_wa_karten_zu');
        if (!is_array($zu)) {
            $zu = false;
            if (function_exists('sw_lm_connect') && function_exists('sw_lm_db_names') && ($db = sw_lm_connect())) {
                $n = sw_lm_db_names();
                $res = @mysqli_query($db, "SELECT entry FROM {$n['world']}.disables WHERE sourceType = 2");
                if ($res) {
                    $zu = [];
                    while ($r = mysqli_fetch_row($res)) $zu[] = (int) $r[0];
                    set_transient('sw_wa_karten_zu', $zu, HOUR_IN_SECONDS);
                }
                mysqli_close($db);
            }
        }
    }
    return is_array($zu) && !in_array($map, $zu, true); // ohne Datenbank lieber keinen Dungeon ziehen
}

/** Kann eine Aufgabe in Woche $w gezogen werden (Start, Bedingung, Website-Funktion, Dungeon offen)? */
function sw_wa_ziehbar(array $t, array $w): bool {
    if (empty($t['stufe'])) return false;
    if (!empty($t['ab']) && (int) $w['key'] < (int) $t['ab']) return false;
    if (!empty($t['web']) && function_exists('sw_sw_state') && sw_sw_state((string) $t['web']) !== 'an') return false; // Vorschau sehen nur Admins
    if (!empty($t['karte']) && !sw_wa_karte_offen((int) $t['karte'])) return false;
    if (($t['art'] ?? '') === 'belagerung' && !(!function_exists('sw_system_an') || sw_system_an('belagerung'))) return false;   // SW-2
    if (!empty($t['wenn']) && !sw_wa_wenn($w, (string) $t['wenn'])) return false;
    return true;
}

/**
 * Ziehung für eine Woche: je Platz (SW_WA_V2_SLOTS: Spiel leicht/mittel/mittel/schwer, Website leicht/mittel) eine Aufgabe, gewichtet
 * (Efraimidis–Spirakis mit md5 als Zufall: jede Woche anders, aber immer gleich gerechnet). Nicht gezogen wird, was in der Vorwoche dran war,
 * und je Gruppe höchstens eine Aufgabe. Fehlt für einen Platz etwas, werden die Regeln Schritt für Schritt gelockert.
 */
function sw_wa_draw(array $w, array $avoid): array {
    $key = (int) $w['key'];
    $cand = [];
    $teilt = [];
    foreach (SW_WA_POOL as $nr => $t) {
        if (!sw_wa_ziehbar($t, $w)) continue;
        $cand[$nr] = $t;
        if (!empty($t['teilt'])) $teilt[$t['gruppe']] = ($teilt[$t['gruppe']] ?? 0) + 1;
    }
    $avoid = array_flip(array_map('intval', $avoid));
    $chosen = [];
    $groups = [];
    foreach (SW_WA_V2_SLOTS as $i => [$ort, $stufe]) {
        $tests = [
            fn($nr, $t) => $t['stufe'] === $stufe && !isset($avoid[$nr]) && !isset($groups[$t['gruppe'] ?? '']),
            fn($nr, $t) => $t['stufe'] === $stufe && !isset($avoid[$nr]),
            fn($nr, $t) => $t['stufe'] === $stufe,
            fn($nr, $t) => !isset($avoid[$nr]),
            fn($nr, $t) => true,
        ];
        foreach ($tests as $ok) {
            $best = null;
            $bestScore = INF;
            foreach ($cand as $nr => $t) {
                if (isset($chosen[$nr]) || (empty($t['web']) !== ($ort === 'spiel')) || !$ok($nr, $t)) continue;
                $g = max(0.1, (float) ($t['gewicht'] ?? 10)) / (!empty($t['teilt']) ? max(1, $teilt[$t['gruppe']] ?? 1) : 1);
                $u = (hexdec(substr(md5('sw-wa2:' . $key . ':' . $i . ':' . $nr), 0, 12)) + 1) / (16 ** 12 + 1);
                $score = -log($u) / $g;
                if ($score < $bestScore) { $bestScore = $score; $best = $nr; }
            }
            if ($best !== null) {
                $chosen[$best] = true;
                $groups[$cand[$best]['gruppe'] ?? ''] = true;
                break;
            }
        }
    }
    return array_keys($chosen);
}

/** Ruhm für „alle geschafft“ in Woche $key. */
function sw_wa_bonus_ruhm(int $key): int {
    return $key >= SW_WA_V2_AB ? SW_WA_V2_BONUS : SW_WA_BONUS;
}

/**
 * Bedingte Aufgaben ('wenn'): Ob die Bedingung gilt, wird in der laufenden Woche einmal geprüft und gemerkt (Option sw_wa_wenn),
 * damit sich die Aufgaben einer Woche nicht ändern, wenn mittwochs eine Umfrage startet. Vergangene Wochen ohne Eintrag und
 * künftige Wochen gelten als „nein“ (die Vorschau im wp-cli zeigt sie dann ohne die bedingten Aufgaben).
 *   umfrage       eine Umfrage läuft und noch mindestens zwei Tage (aber nie länger als bis Wochenende nötig)
 *   hoechststufe  mindestens ein Charakter eines verbundenen Spielkontos hat die Höchststufe der Phase (Arena, Turnier)
 *   stufe<N>      mindestens ein Charakter eines verbundenen Spielkontos hat Stufe N (Schlachtfeld ab 10)
 * Die nächste Woche wird für den Ausblick schon vorher geprüft (Umfrage: läuft dann noch mindestens zwei Tage).
 */
function sw_wa_wenn(array $w, string $was): bool {
    $key = (int) $w['key'];
    $memo = get_option('sw_wa_wenn', []);
    $memo = is_array($memo) ? $memo : [];
    if (isset($memo[$key][$was])) return (bool) $memo[$key][$was];
    if ($key !== (int) sw_wa_week()['key'] && $key !== (int) sw_wa_week(1)['key']) return false; // nächste Woche: für den Ausblick
    $w = sw_wa_week_of($key);
    $ok = false;
    global $wpdb;
    if ($was === 'umfrage' && function_exists('sw_uf_t')) {
        $now = time();
        $ok = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . sw_uf_t() . ' WHERE created <= %d AND ende > %d',
            $now, min(max($now, (int) $w['von']) + 2 * DAY_IN_SECONDS, (int) $w['bis']))) > 0;
    } elseif ($was === 'fest') {
        // Fest-Aktion: Adventskalender (1.–24. Dezember) oder ein laufendes Fest – jeweils noch mindestens zwei Tage in der Woche
        $ab = max(time(), (int) $w['von']);
        $bis = min($ab + 2 * DAY_IN_SECONDS, (int) $w['bis']);
        $tz = wp_timezone();
        $d = (new DateTimeImmutable('@' . ($bis - 1)))->setTimezone($tz);
        $ok = (int) $d->format('n') === 12 && (int) $d->format('j') <= 24;
        if (!$ok && function_exists('sw_fa_real_fest')) {
            $f = sw_fa_real_fest();
            $ok = $f && ((int) ($f['to'] ?? 0) === 0 || (int) $f['to'] >= $bis);
        }
    } elseif (($was === 'hoechststufe' || str_starts_with($was, 'stufe')) && function_exists('sw_lm_connect') && function_exists('sw_lm_db_names')) {
        $db = sw_lm_connect();
        if (!$db) return false; // nicht merken, beim nächsten Mal erneut versuchen
        $acc = sw_wa_accounts($db);
        $max = function_exists('sw_gs_stand') ? (int) (sw_gs_stand()['stufe'] ?? 60) : 60;
        if ($was !== 'hoechststufe') $max = (int) substr($was, 5); // stufe10 = ein Charakter mit mindestens Stufe 10
        if ($acc) {
            $n = sw_lm_db_names();
            $ids = implode(',', array_map('intval', array_keys($acc)));
            $r = sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.characters WHERE account IN ($ids) AND level >= " . max(10, $max));
            $ok = (int) ($r[0]['n'] ?? 0) > 0;
        }
        mysqli_close($db);
    }
    $memo[$key][$was] = $ok;
    $memo = array_slice($memo, -12, null, true); // ein Vierteljahr reicht
    update_option('sw_wa_wenn', $memo, false);
    return $ok;
}

function sw_wa_icon(string $name, string $size = 'large'): string {
    return home_url('/zam/images/wow/icons/' . $size . '/' . rawurlencode($name) . '.jpg');
}

// ---------------------------------------------------------------- myCred-Referenzen, Takt
add_filter('mycred_all_references', fn($r) => $r + ['sw_wochenaufgabe' => 'Wochenaufgabe', 'sw_wochenheld' => 'Wochenaufgaben: alle geschafft']);
add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_wa_takt')) wp_schedule_event(time() + 150, 'sw_5min', 'sw_wa_takt');
});
add_action('sw_wa_takt', fn() => sw_wa_takt(false));

/** Spielkonten der Website-Nutzer (account id → ['user' => id, …]), ohne Bot-Konten. */
function sw_wa_accounts($db): array {
    if (!function_exists('sw_ruhm_accounts')) return [];
    $out = [];
    foreach (sw_ruhm_accounts($db) as $aid => $a) {
        $u = get_userdata((int) $a['user']);
        if ($u && stripos($u->user_login, 'rndbot') !== 0) $out[(int) $aid] = $a;
    }
    return $out;
}

/** Kopiert neue Feed-Ereignisse und Belagerungs-Anwesenheit der verbundenen Konten in eigene Tabellen. */
function sw_wa_collect($db, array $acc): array {
    global $wpdb;
    $sum = ['feed' => 0, 'gruppe' => 0, 'belagerung' => 0];
    $n = sw_lm_db_names();
    $res = @mysqli_query($db, "SELECT MAX(id) AS m FROM {$n['char']}.sw_livemap_feed");
    if (!$res) return $sum;
    $max = (int) (mysqli_fetch_assoc($res)['m'] ?? 0);
    $last = (int) get_option('sw_wa_feed_id', 0);
    if ($max < $last) $last = 0; // Feed wurde neu angelegt
    if (!$acc) {
        update_option('sw_wa_feed_id', $max, false);
        return $sum;
    }
    $ids = implode(',', array_map('intval', array_keys($acc)));
    if ($max > $last) {
        $res = @mysqli_query($db, "SELECT f.id, f.ts, f.type, f.guid, f.name, f.target_entry, f.value, f.map, c.account,
                IF(f.type = 'rare' AND t.entry IS NOT NULL AND (t.type_flags & 1) AND t.family > 0, 1, 0) AS bestie
            FROM {$n['char']}.sw_livemap_feed f JOIN {$n['char']}.characters c ON c.guid = f.guid
            LEFT JOIN {$n['world']}.creature_template t ON t.entry = f.target_entry AND f.type = 'rare'
            WHERE f.id > $last AND f.id <= $max AND f.is_bot = 0 AND f.type IN ('level','rare','boss','elite','quest','pvp','duel','login','logout')
              AND c.account IN ($ids)");
        if (!$res) return $sum; // Zeiger nicht weiterschieben, nächster Takt versucht es wieder
        $t = sw_wa_t('feed');
        while ($r = mysqli_fetch_assoc($res)) {
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $t (feed_id,ts,tag,art,guid,account,name,entry,wert,bestie,map) VALUES (%d,%d,%d,%s,%d,%d,%s,%d,%d,%d,%d)",
                (int) $r['id'], (int) $r['ts'], sw_wa_tag((int) $r['ts']), (string) $r['type'], (int) $r['guid'], (int) $r['account'],
                (string) $r['name'], (int) $r['target_entry'], (int) $r['value'], (int) $r['bestie'], (int) $r['map']));
            $sum['feed']++;
        }
        $sum['gruppe'] = sw_wa_collect_gruppe($db, $ids, $last, $max);
        update_option('sw_wa_feed_id', $max, false);
    }
    // Wer steht gerade in einer belagerten Hauptstadt?
    $now = time();
    $t = sw_wa_t('siege');
    foreach (sw_lm_rows($db, "SELECT city, started FROM {$n['char']}.sw_livemap_events
            WHERE type = 'siege' AND active = 1 AND cinematic = 0 AND upd >= UNIX_TIMESTAMP() - 15") as $s) {
        $zone = SW_WA_CITY_ZONES[(int) $s['city']] ?? 0;
        if (!$zone) continue;
        foreach (sw_lm_rows($db, "SELECT l.guid, l.name, l.race, c.account FROM {$n['char']}.sw_livemap l
                JOIN {$n['char']}.characters c ON c.guid = l.guid
                WHERE l.is_bot = 0 AND l.zone = $zone AND l.upd >= UNIX_TIMESTAMP() - 30 AND c.account IN ($ids)") as $p) {
            $wpdb->query($wpdb->prepare("INSERT INTO $t (started,city,guid,account,name,race,erst,zuletzt) VALUES (%d,%d,%d,%d,%s,%d,%d,%d)
                ON DUPLICATE KEY UPDATE zuletzt = VALUES(zuletzt)", (int) $s['started'], (int) $s['city'], (int) $p['guid'],
                (int) $p['account'], (string) $p['name'], (int) $p['race'], $now, $now));
            $sum['belagerung']++;
        }
    }
    // Aufräumen (einmal am Tag): An-/Abmeldungen 40 Tage, der Rest gut ein Jahr (für Abzeichen)
    if (get_transient('sw_wa_prune') === false) {
        $f = sw_wa_t('feed');
        $wpdb->query($wpdb->prepare("DELETE FROM $f WHERE art IN ('login','logout') AND ts < %d", $now - 40 * DAY_IN_SECONDS));
        $wpdb->query($wpdb->prepare("DELETE FROM $f WHERE ts < %d", $now - 400 * DAY_IN_SECONDS));
        $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE started < %d", $now - 400 * DAY_IN_SECONDS));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . sw_wa_t('kredit') . ' WHERE ts < %d', $now - 400 * DAY_IN_SECONDS));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . sw_wa_t('stand') . ' WHERE woche < %d', sw_wa_key_add((int) sw_wa_week()['key'], -3)));
        set_transient('sw_wa_prune', 1, DAY_IN_SECONDS);
    }
    return $sum;
}

/**
 * Gruppenanteil: Den tödlichen Schlag setzt in einer Gruppe oft ein anderer – gerade mit Bots. Erlegt ein Gruppenmitglied (Spieler oder Bot)
 * einen Boss, seltenen Gegner oder Elitegegner, zählt das auch für die Charaktere der verbundenen Konten in derselben Gruppe, die dabei
 * auf derselben Karte waren (in Instanzen genügt das, draußen höchstens 150 Meter entfernt). Gruppe und Ort stammen aus group_member und
 * sw_livemap zum Zeitpunkt des Takts – höchstens fünf Minuten nach dem Kampf.
 */
function sw_wa_collect_gruppe($db, string $ids, int $last, int $max): int {
    global $wpdb;
    if ($ids === '' || $max <= $last) return 0;
    $n = sw_lm_db_names();
    $rows = sw_lm_rows($db, "SELECT f.id, f.ts, f.type, f.target_entry, f.map, f.x, f.y, m.memberGuid AS guid, c.account, c.name,
            l.map AS lmap, l.x AS lx, l.y AS ly, l.upd
        FROM {$n['char']}.sw_livemap_feed f
        JOIN {$n['char']}.group_member g ON g.memberGuid = f.guid
        JOIN {$n['char']}.group_member m ON m.guid = g.guid AND m.memberGuid <> f.guid
        JOIN {$n['char']}.characters c ON c.guid = m.memberGuid AND c.account IN ($ids)
        JOIN {$n['char']}.sw_livemap l ON l.guid = m.memberGuid
        WHERE f.id > $last AND f.id <= $max AND f.type IN ('boss','rare','elite')");
    $t = sw_wa_t('kredit');
    $cnt = 0;
    foreach ($rows as $r) {
        if ((int) $r['lmap'] !== (int) $r['map'] || (int) $r['upd'] < (int) $r['ts'] - 600) continue;
        if (in_array((int) $r['map'], SW_WA_WELTKARTEN, true) && hypot((float) $r['lx'] - (float) $r['x'], (float) $r['ly'] - (float) $r['y']) > 150) continue;
        $cnt += (int) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $t (feed_id,guid,account,name,ts,art,entry,map) VALUES (%d,%d,%d,%s,%d,%s,%d,%d)",
            (int) $r['id'], (int) $r['guid'], (int) $r['account'], (string) $r['name'], (int) $r['ts'], (string) $r['type'], (int) $r['target_entry'], (int) $r['map']));
    }
    return $cnt;
}

/**
 * Wochenstand sichern: Für jeden Charakter der verbundenen Konten den Zählerstand (SW_WA_STAND_ARTEN) – nur der erste Eintrag einer Woche
 * bleibt (INSERT IGNORE). Läuft jeden Takt; wer erst mitten in der Woche dazukommt, startet bei seinem Stand von dann.
 */
function sw_wa_stand_jetzt($db, string $ids): array {
    static $cache = [];
    if ($ids === '') return [];
    if (isset($cache[$ids])) return $cache[$ids];
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT c.guid, c.account, c.name, COALESCE(l.schiff_m, 0) AS schiff, COALESCE(l.flug_m, 0) AS flug
            FROM {$n['char']}.characters c LEFT JOIN {$n['char']}.sw_laufstrecke l ON l.guid = c.guid WHERE c.account IN ($ids)") as $r) {
        $out[(int) $r['guid']] = ['account' => (int) $r['account'], 'name' => (string) $r['name'], 'schiff' => (int) round((float) $r['schiff']),
            'flug' => (int) round((float) $r['flug']), 'beruf' => 0, 'nebenberuf' => 0];
    }
    if ($out) {
        $haupt = implode(',', SW_WA_HAUPTBERUFE);
        $neben = implode(',', SW_WA_NEBENBERUFE);
        foreach (sw_lm_rows($db, "SELECT s.guid, SUM(IF(s.skill IN ($haupt), s.value, 0)) AS beruf, SUM(IF(s.skill IN ($neben), s.value, 0)) AS nebenberuf
                FROM {$n['char']}.character_skills s JOIN {$n['char']}.characters c ON c.guid = s.guid
                WHERE c.account IN ($ids) AND s.skill IN ($haupt,$neben) GROUP BY s.guid") as $r) {
            if (!isset($out[(int) $r['guid']])) continue;
            $out[(int) $r['guid']]['beruf'] = (int) $r['beruf'];
            $out[(int) $r['guid']]['nebenberuf'] = (int) $r['nebenberuf'];
        }
    }
    return $cache[$ids] = $out;
}

function sw_wa_stand_sichern($db, string $ids, int $key): void {
    global $wpdb;
    $t = sw_wa_t('stand');
    $vals = [];
    foreach (sw_wa_stand_jetzt($db, $ids) as $guid => $c) {
        foreach (SW_WA_STAND_ARTEN as $art) {
            $vals[] = $wpdb->prepare('(%d,%d,%s,%d,%d,%s)', $key, $guid, $art, (int) $c[$art], $c['account'], $c['name']);
        }
    }
    foreach (array_chunk($vals, 200) as $chunk) {
        $wpdb->query("INSERT IGNORE INTO $t (woche,guid,art,wert,account,name) VALUES " . implode(',', $chunk));
    }
}

/**
 * Fortschritt einer Woche: [Nutzer => [Aufgabe => ['n' => Anzahl, 'chars' => [Name => Anzahl], 'guid' => erster Charakter]]].
 * $acc = verbundene Spielkonten (account id → ['user' => Nutzer]).
 */
function sw_wa_progress($db, array $acc, array $w, array $tasks): array {
    global $wpdb;
    $n = sw_lm_db_names();
    $out = [];
    $add = function (int $uid, int $nr, int $cnt, string $name = '', int $guid = 0) use (&$out) {
        if ($uid <= 0 || $cnt <= 0) return;
        $e = $out[$uid][$nr] ?? ['n' => 0, 'chars' => [], 'guid' => 0];
        $e['n'] += $cnt;
        if ($name !== '') $e['chars'][$name] = ($e['chars'][$name] ?? 0) + $cnt;
        if (!$e['guid'] && $guid) $e['guid'] = $guid;
        $out[$uid][$nr] = $e;
    };
    $user = fn($account) => (int) ($acc[(int) $account]['user'] ?? 0);
    $ids = $acc ? implode(',', array_map('intval', array_keys($acc))) : '';
    $von = (int) $w['von'];
    $bis = (int) $w['bis'];
    $feed = sw_wa_t('feed');
    foreach ($tasks as $nr => $t) {
        switch ($t['art']) {
            case 'level':
            case 'quest':
            case 'pvp':
            case 'duell':
                if ($ids === '') break;
                foreach ($wpdb->get_results($wpdb->prepare("SELECT account, guid, name, COUNT(*) AS n FROM $feed
                        WHERE art = %s AND ts >= %d AND ts < %d AND account IN ($ids) GROUP BY account, guid, name",
                        $t['art'] === 'duell' ? 'duel' : $t['art'], $von, $bis), ARRAY_A) as $r) {
                    $add($user($r['account']), $nr, (int) $r['n'], (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'rare':
            case 'boss':
            case 'elite':
            case 'dungeonboss':
            case 'endboss':
                // eigener tödlicher Schlag (feed) oder Gruppenanteil (kredit) – jeder Kampf zählt je Charakter einmal
                if ($ids === '') break;
                if ($t['art'] === 'dungeonboss') $where = "art = 'boss' AND map NOT IN (" . implode(',', SW_WA_WELTKARTEN) . ')';
                elseif ($t['art'] === 'endboss') $where = $wpdb->prepare("art IN ('boss','elite','rare') AND entry = %d", (int) $t['entry']);
                else $where = $wpdb->prepare('art = %s', $t['art']);
                $kredit = sw_wa_t('kredit');
                foreach ($wpdb->get_results($wpdb->prepare("SELECT account, guid, name, COUNT(*) AS n FROM (
                        SELECT account, guid, name, feed_id FROM $feed WHERE $where AND ts >= %d AND ts < %d AND account IN ($ids)
                        UNION SELECT account, guid, name, feed_id FROM $kredit WHERE $where AND ts >= %d AND ts < %d AND account IN ($ids)
                    ) x GROUP BY account, guid, name", $von, $bis, $von, $bis), ARRAY_A) as $r) {
                    $add($user($r['account']), $nr, (int) $r['n'], (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'gebiete':
            case 'gruppenquest':
                // Quests aus dem Feed, Gebiet bzw. Art aus acore_world.quest_template (QuestSortID > 0 = Gebiet; QuestInfoID 1 Gruppe, 81 Dungeon)
                if ($ids === '') break;
                $qs = $wpdb->get_results($wpdb->prepare("SELECT account, guid, name, entry FROM $feed WHERE art = 'quest' AND ts >= %d AND ts < %d AND account IN ($ids)",
                    $von, $bis), ARRAY_A);
                if (!$qs) break;
                $info = [];
                $qids = implode(',', array_unique(array_map(fn($q) => (int) $q['entry'], $qs)));
                foreach (sw_lm_rows($db, "SELECT ID, QuestSortID, QuestInfoID FROM {$n['world']}.quest_template WHERE ID IN ($qids)") as $q) $info[(int) $q['ID']] = $q;
                $zonen = [];
                foreach ($qs as $q) {
                    $i = $info[(int) $q['entry']] ?? null;
                    if (!$i) continue;
                    $uid = $user($q['account']);
                    if ($t['art'] === 'gruppenquest') {
                        if (in_array((int) $i['QuestInfoID'], [1, 81], true)) $add($uid, $nr, 1, (string) $q['name'], (int) $q['guid']);
                    } elseif ((int) $i['QuestSortID'] > 0 && !isset($zonen[$uid][(int) $i['QuestSortID']])) {
                        $zonen[$uid][(int) $i['QuestSortID']] = true;
                        $add($uid, $nr, 1, (string) $q['name'], (int) $q['guid']);
                    }
                }
                break;
            case 'bg':
            case 'bgsieg':
                if ($ids === '') break;
                // pvpstats_battlegrounds.date ist Ortszeit des Weltservers (wie log_arena_fights)
                $a = wp_date('Y-m-d H:i:s', $von);
                $b = wp_date('Y-m-d H:i:s', $bis);
                foreach (sw_lm_rows($db, "SELECT c.account, c.guid, c.name, COUNT(*) AS n FROM {$n['char']}.pvpstats_players p
                        JOIN {$n['char']}.pvpstats_battlegrounds g ON g.id = p.battleground_id JOIN {$n['char']}.characters c ON c.guid = p.character_guid
                        WHERE c.account IN ($ids) AND g.date >= '$a' AND g.date < '$b'" . ($t['art'] === 'bgsieg' ? ' AND p.winner = 1' : '')
                        . ' GROUP BY c.account, c.guid, c.name') as $r) {
                    $add($user($r['account']), $nr, (int) $r['n'], (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'wandern':
                if ($ids === '') break;
                $a = wp_date('Y-m-d', $von);
                $b = wp_date('Y-m-d', $bis);
                foreach (sw_lm_rows($db, "SELECT c.account, c.guid, c.name, SUM(l.fuss_m) AS m FROM {$n['char']}.sw_laufstrecke_tag l
                        JOIN {$n['char']}.characters c ON c.guid = l.guid WHERE c.account IN ($ids) AND l.tag >= '$a' AND l.tag < '$b'
                        GROUP BY c.account, c.guid, c.name") as $r) {
                    $add($user($r['account']), $nr, (int) round((float) $r['m']), (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'schiff':
            case 'flug':
            case 'beruf':
            case 'nebenberuf':
                // Stand jetzt (bzw. zu Beginn der Folgewoche) minus Stand zu Wochenbeginn
                if ($ids === '') break;
                $st = sw_wa_t('stand');
                $base = [];
                foreach ($wpdb->get_results($wpdb->prepare("SELECT guid, wert FROM $st WHERE woche = %d AND art = %s", $w['key'], $t['art']), ARRAY_A) as $r) {
                    $base[(int) $r['guid']] = (int) $r['wert'];
                }
                if (!$base) break;
                $end = [];
                if ((int) $w['key'] !== (int) sw_wa_week()['key']) {
                    foreach ($wpdb->get_results($wpdb->prepare("SELECT guid, wert FROM $st WHERE woche = %d AND art = %s", sw_wa_key_add((int) $w['key'], 1), $t['art']), ARRAY_A) as $r) {
                        $end[(int) $r['guid']] = (int) $r['wert'];
                    }
                }
                foreach (sw_wa_stand_jetzt($db, $ids) as $guid => $c) {
                    if (!isset($base[$guid])) continue;
                    $d = ($end[$guid] ?? (int) $c[$t['art']]) - $base[$guid];
                    if ($d > 0) $add($user($c['account']), $nr, $d, $c['name'], $guid);
                }
                break;
            case 'auktion':
                if ($ids === '') break;
                $seen = [];
                foreach (sw_lm_rows($db, "SELECT v.auktion, c.account, c.guid, c.name FROM {$n['char']}.sw_ah_verkauf v
                        JOIN {$n['char']}.characters c ON c.guid IN (v.verkaeufer, v.kaeufer)
                        WHERE c.account IN ($ids) AND v.zeit >= $von AND v.zeit < $bis") as $r) {
                    $uid = $user($r['account']);
                    if (isset($seen[$uid][(int) $r['auktion']])) continue;
                    $seen[$uid][(int) $r['auktion']] = true;
                    $add($uid, $nr, 1, (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'kodex':
                if ($ids === '') break;
                foreach (sw_lm_rows($db, "SELECT c.account, c.guid, c.name, COUNT(*) AS n FROM {$n['char']}.mod_lore_codex_discovered d
                        JOIN {$n['char']}.characters c ON c.guid = d.guid WHERE c.account IN ($ids) AND d.time >= $von AND d.time < $bis
                        GROUP BY c.account, c.guid, c.name") as $r) {
                    $add($user($r['account']), $nr, (int) $r['n'], (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'questtipp':
                if ($ids === '') break;
                foreach (sw_lm_rows($db, "SELECT c.account, c.guid, c.name, COUNT(*) AS n FROM {$n['char']}.sw_wdb_tipp p
                        JOIN {$n['char']}.characters c ON c.guid = p.guid WHERE p.quelle = 'spieler' AND p.status = 1 AND c.account IN ($ids)
                        AND p.ts >= $von AND p.ts < $bis GROUP BY c.account, c.guid, c.name") as $r) {
                    $add($user($r['account']), $nr, (int) $r['n'], (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'erwaehnung':
                $a = gmdate('Y-m-d H:i:s', $von);
                $b = gmdate('Y-m-d H:i:s', $bis);
                foreach ($wpdb->get_results($wpdb->prepare("SELECT post_author AS u, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = 'sw_taverne'
                        AND post_status = 'publish' AND post_author > 0 AND post_content LIKE %s AND post_date_gmt >= %s AND post_date_gmt < %s GROUP BY post_author",
                        '%@%', $a, $b), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                foreach ($wpdb->get_results($wpdb->prepare("SELECT c.user_id AS u, COUNT(*) AS n FROM {$wpdb->comments} c
                        JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE p.post_type = 'sw_taverne' AND c.comment_approved = '1'
                        AND c.user_id > 0 AND c.comment_content LIKE %s AND c.comment_date_gmt >= %s AND c.comment_date_gmt < %s GROUP BY c.user_id",
                        '%@%', $a, $b), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                break;
            case 'raetselvoll':
                foreach ($wpdb->get_results($wpdb->prepare("SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", 'sw_rt_' . $w['key']), ARRAY_A) as $r) {
                    $v = json_decode((string) $r['meta_value'], true);
                    $alle = is_array($v) && is_array($v['a'] ?? null) ? count($v['a']) : 5;
                    if (is_array($v) && $alle > 0 && (int) ($v['r'] ?? 0) >= $alle) $add((int) $r['user_id'], $nr, 1);
                }
                break;
            case 'tage':
                if ($ids === '') break;
                $days = [];
                foreach ($wpdb->get_results($wpdb->prepare("SELECT DISTINCT account, tag, guid, name FROM $feed
                        WHERE art IN ('login','logout') AND ts >= %d AND ts < %d AND account IN ($ids)", $von, $bis), ARRAY_A) as $r) {
                    $uid = $user($r['account']);
                    if (!$uid) continue;
                    $days[$uid][(int) $r['tag']] = true;
                    $out[$uid][$nr]['chars'][(string) $r['name']] = 1;
                    if (empty($out[$uid][$nr]['guid'])) $out[$uid][$nr]['guid'] = (int) $r['guid'];
                }
                foreach ($days as $uid => $d) $out[$uid][$nr]['n'] = count($d);
                break;
            case 'erfolg':
                if ($ids === '') break;
                foreach (sw_lm_rows($db, "SELECT c.account, c.guid, c.name, COUNT(*) AS n FROM {$n['char']}.character_achievement ca
                        JOIN {$n['char']}.characters c ON c.guid = ca.guid
                        WHERE c.account IN ($ids) AND ca.date >= $von AND ca.date < $bis GROUP BY c.account, c.guid, c.name") as $r) {
                    $add($user($r['account']), $nr, (int) $r['n'], (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'erzfeind':
                if ($ids === '') break;
                foreach (sw_lm_rows($db, "SELECT c.account, c.guid, c.name FROM {$n['char']}.character_nemesis_monthly_kills m
                        JOIN {$n['char']}.characters c ON c.guid = m.character_guid
                        WHERE c.account IN ($ids) AND m.last_kill_at >= $von AND m.last_kill_at < $bis") as $r) {
                    $add($user($r['account']), $nr, 1, (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'belagerung':
                if ($ids === '') break;
                $seen = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . sw_wa_t('siege') . " WHERE account IN ($ids) AND started >= %d AND started < %d",
                    $von - 6 * HOUR_IN_SECONDS, $bis), ARRAY_A);
                if (!$seen) break;
                $hist = [];
                $starts = implode(',', array_unique(array_map(fn($s) => (int) $s['started'], $seen)));
                foreach (sw_lm_rows($db, "SELECT city, started, ended, outcome FROM {$n['char']}.sw_livemap_siege_history WHERE started IN ($starts)") as $h) {
                    $hist[(int) $h['started'] . ':' . (int) $h['city']] = $h;
                }
                $allyRaces = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
                $allyCities = defined('SW_EV_ALLIANCE') ? SW_EV_ALLIANCE : [0, 1, 2, 3];
                $counted = [];
                foreach ($seen as $s) {
                    $h = $hist[(int) $s['started'] . ':' . (int) $s['city']] ?? null;
                    if (!$h || $h['outcome'] !== 'gehalten' || (int) $h['ended'] < $von || (int) $h['ended'] >= $bis) continue;
                    if (in_array((int) $s['race'], $allyRaces, true) !== in_array((int) $s['city'], $allyCities, true)) continue; // nur Verteidiger
                    $uid = $user($s['account']);
                    $key = $uid . ':' . (int) $s['started'] . ':' . (int) $s['city'];
                    if (isset($counted[$key])) continue; // eine Belagerung zählt einmal, auch mit zwei Charakteren
                    $counted[$key] = true;
                    $add($uid, $nr, 1, (string) $s['name'], (int) $s['guid']);
                }
                break;
            case 'raetsel':
                foreach ($wpdb->get_col($wpdb->prepare("SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", 'sw_rt_' . $w['key'])) as $uid) {
                    $add((int) $uid, $nr, 1);
                }
                break;
            case 'taverne':
                $a = gmdate('Y-m-d H:i:s', $von);
                $b = gmdate('Y-m-d H:i:s', $bis);
                foreach ($wpdb->get_results($wpdb->prepare("SELECT post_author AS u, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = 'sw_taverne'
                        AND post_status = 'publish' AND post_author > 0 AND post_date_gmt >= %s AND post_date_gmt < %s GROUP BY post_author", $a, $b), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                foreach ($wpdb->get_results($wpdb->prepare("SELECT c.user_id AS u, COUNT(*) AS n FROM {$wpdb->comments} c
                        JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE p.post_type = 'sw_taverne' AND c.comment_approved = '1'
                        AND c.user_id > 0 AND c.comment_date_gmt >= %s AND c.comment_date_gmt < %s GROUP BY c.user_id", $a, $b), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                break;
            case 'bild':
                // ins Archiv aufgenommene Einsendungen (bildhochladen.php: Anhang des Nutzers, _sw_ba quelle = upload); Verworfenes wird nie gespeichert
                foreach ($wpdb->get_results($wpdb->prepare("SELECT p.post_author AS u, COUNT(*) AS n FROM {$wpdb->posts} p
                        JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sw_ba' AND m.meta_value LIKE %s
                        WHERE p.post_type = 'attachment' AND p.post_author > 0 AND p.post_date_gmt >= %s AND p.post_date_gmt < %s GROUP BY p.post_author",
                        '%' . $wpdb->esc_like('"upload"') . '%', gmdate('Y-m-d H:i:s', $von), gmdate('Y-m-d H:i:s', $bis)), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                break;
            case 'wdbbild':
            case 'wdbbilderst':
                // Einsendungen unter einem Artikel der Wissensdatenbank (bildhochladen.php merkt kontext und erstes in _sw_ba, serialisiert)
                $like = $t['art'] === 'wdbbild' ? '"kontext";s:' : '"erstes";i:1;';
                foreach ($wpdb->get_results($wpdb->prepare("SELECT p.post_author AS u, COUNT(*) AS n FROM {$wpdb->posts} p
                        JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sw_ba' AND m.meta_value LIKE %s
                        WHERE p.post_type = 'attachment' AND p.post_author > 0 AND p.post_date_gmt >= %s AND p.post_date_gmt < %s GROUP BY p.post_author",
                        '%' . $wpdb->esc_like($like) . '%', gmdate('Y-m-d H:i:s', $von), gmdate('Y-m-d H:i:s', $bis)), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                break;
            case 'festaktion':
                // gebuchter Ruhm (sw_fa_*) und Nieten/Saures, die festaktionen.php nur als Nutzer-Meta sw_fa_rad_/sw_fa_sos_<JJJJMMTT> merkt
                if (function_exists('mycred')) {
                    foreach ($wpdb->get_results($wpdb->prepare('SELECT user_id AS u, COUNT(*) AS n FROM ' . mycred()->log_table
                            . " WHERE ref LIKE 'sw\\_fa\\_%%' AND time >= %d AND time < %d GROUP BY user_id", $von, $bis), ARRAY_A) as $r) {
                        $add((int) $r['u'], $nr, (int) $r['n']);
                    }
                }
                foreach ($wpdb->get_results($wpdb->prepare("SELECT user_id AS u, COUNT(*) AS n FROM {$wpdb->usermeta}
                        WHERE (meta_key BETWEEN %s AND %s OR meta_key BETWEEN %s AND %s) AND meta_value IN ('0', 'saures') GROUP BY user_id",
                        'sw_fa_rad_' . wp_date('Ymd', $von), 'sw_fa_rad_' . wp_date('Ymd', $bis - 1),
                        'sw_fa_sos_' . wp_date('Ymd', $von), 'sw_fa_sos_' . wp_date('Ymd', $bis - 1)), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                break;
            case 'wachsold':
                if (!function_exists('mycred')) break;
                foreach ($wpdb->get_results($wpdb->prepare('SELECT user_id AS u, COUNT(*) AS n FROM ' . mycred()->log_table
                        . " WHERE ref = 'sw_wache_sold' AND time >= %d AND time < %d GROUP BY user_id", $von, $bis), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                break;
            case 'tipp':
                $tp = $wpdb->prefix . 'sw_tipp';
                if (!function_exists('sw_tp_table') && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tp)) !== $tp) break;
                foreach ($wpdb->get_results($wpdb->prepare('SELECT user_id AS u, COUNT(*) AS n FROM ' . (function_exists('sw_tp_table') ? sw_tp_table() : $tp)
                        . ' WHERE created >= %d AND created < %d GROUP BY user_id', $von, $bis), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                break;
            case 'umfrage':
                if (!function_exists('sw_uf_t')) break;
                foreach ($wpdb->get_results($wpdb->prepare('SELECT user_id AS u, COUNT(*) AS n FROM ' . sw_uf_t('stimme')
                        . ' WHERE created >= %d AND created < %d GROUP BY user_id', $von, $bis), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n']);
                }
                break;
            case 'arena':
                if ($ids === '') break;
                // log_arena_fights.time ist Ortszeit des Weltservers (Europe/Berlin, wie in sw-redaktion.php)
                $a = wp_date('Y-m-d H:i:s', $von);
                $b = wp_date('Y-m-d H:i:s', $bis);
                $counted = [];
                foreach (sw_lm_rows($db, "SELECT c.account, c.guid, c.name, COUNT(DISTINCT m.fight_id) AS n FROM {$n['char']}.log_arena_memberstats m
                        JOIN {$n['char']}.log_arena_fights f ON f.fight_id = m.fight_id JOIN {$n['char']}.characters c ON c.guid = m.guid
                        WHERE c.account IN ($ids) AND f.time >= '$a' AND f.time < '$b' GROUP BY c.account, c.guid, c.name") as $r) {
                    $add($user($r['account']), $nr, (int) $r['n'], (string) $r['name'], (int) $r['guid']);
                }
                // Turnier-Anmeldung: jedes Mitglied eines angemeldeten Spieler-Teams zählt
                foreach (sw_lm_rows($db, "SELECT c.account, c.guid, c.name FROM {$n['char']}.sw_turnier_team t
                        JOIN {$n['char']}.characters c ON FIND_IN_SET(c.guid, t.mitglieder) OR c.guid = t.kapitaen
                        WHERE t.art = 'spieler' AND t.angemeldet >= $von AND t.angemeldet < $bis AND c.account IN ($ids)") as $r) {
                    $k = (int) $r['guid'];
                    if (isset($counted[$k])) continue;
                    $counted[$k] = true;
                    $add($user($r['account']), $nr, 1, (string) $r['name'], (int) $r['guid']);
                }
                break;
            case 'brief':
                $bp = $wpdb->prefix . 'sw_botpost';
                if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $bp)) !== $bp) break;
                foreach ($wpdb->get_results($wpdb->prepare("SELECT user_id AS u, MAX(char_guid) AS g, MAX(char_name) AS c, COUNT(*) AS n FROM $bp
                        WHERE created >= %d AND created < %d GROUP BY user_id", $von, $bis), ARRAY_A) as $r) {
                    $add((int) $r['u'], $nr, (int) $r['n'], (string) $r['c'], (int) $r['g']);
                }
                break;
        }
    }
    return $out;
}

/** Erledigte Aufgaben einer Woche aus der Tabelle: [Nutzer => [Aufgabe => Zeile]]. */
function sw_wa_done_rows(int $key, int $uid = 0): array {
    global $wpdb;
    $t = sw_wa_t('done');
    $rows = $uid ? $wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE woche = %d AND user_id = %d", $key, $uid), ARRAY_A)
        : $wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE woche = %d", $key), ARRAY_A);
    $out = [];
    foreach ((array) $rows as $r) $out[(int) $r['user_id']][(int) $r['aufgabe']] = $r;
    return $out;
}

/**
 * Takt: sammeln, auswerten, Erledigtes eintragen. Gutgeschrieben wird hier nichts mehr – das geschieht beim Abholen (sw_wa_claim()).
 * $trocken: nichts eintragen – nur melden, was neu erledigt wäre.
 */
function sw_wa_takt(bool $trocken = false): array {
    $sum = ['konten' => 0, 'gesammelt' => [], 'wochen' => [], 'belohnung' => []];
    if (!function_exists('sw_lm_connect') || !function_exists('sw_lm_db_names')) return $sum;
    sw_wa_install();
    $db = sw_lm_connect();
    if (!$db) return $sum;
    global $wpdb;
    $acc = sw_wa_accounts($db);
    $sum['konten'] = count($acc);
    $sum['gesammelt'] = sw_wa_collect($db, $acc);
    $now = time();
    if (!$trocken) {
        update_option('sw_wa_konten', array_values(array_unique(array_map(fn($a) => (int) $a['user'], $acc))), false);
    }
    $weeks = [sw_wa_week()];
    if ($now < $weeks[0]['von'] + DAY_IN_SECONDS) $weeks[] = sw_wa_week(-1);
    if (!$trocken && $acc) sw_wa_stand_sichern($db, implode(',', array_map('intval', array_keys($acc))), (int) $weeks[0]['key']);
    $doneT = sw_wa_t('done');
    foreach ($weeks as $i => $w) {
        $tasks = sw_wa_tasks($w);
        $prog = sw_wa_progress($db, $acc, $w, $tasks);
        if ($i === 0 && !$trocken) update_option('sw_wa_prog', ['woche' => $w['key'], 'u' => $prog], false); // ohne Zeitstempel: unverändert = kein Schreibzugriff
        $have = sw_wa_done_rows($w['key']);
        $neu = 0;
        foreach (array_unique(array_merge(array_keys($prog), array_keys($have))) as $uid) {
            $uid = (int) $uid;
            $all = (bool) $tasks;
            foreach ($tasks as $nr => $t) {
                $p = $prog[$uid][$nr] ?? null;
                $ok = isset($have[$uid][$nr]) || ($p && $p['n'] >= $t['ziel']);
                if (!$ok) { $all = false; continue; }
                if (isset($have[$uid][$nr])) continue;
                $name = !empty($p['chars']) ? (string) array_key_first($p['chars']) : '';
                $have[$uid][$nr] = ['woche' => $w['key'], 'aufgabe' => $nr, 'user_id' => $uid, 'guid' => (int) $p['guid'], 'name' => $name,
                    'ts' => $now, 'ruhm' => (int) $t['ruhm'], 'belohnt' => 0, 'neu' => 1];
                $neu++;
            }
            if ($all && !isset($have[$uid][SW_WA_ALLE])) {
                $have[$uid][SW_WA_ALLE] = ['woche' => $w['key'], 'aufgabe' => SW_WA_ALLE, 'user_id' => $uid, 'guid' => 0, 'name' => '',
                    'ts' => $now, 'ruhm' => sw_wa_bonus_ruhm((int) $w['key']), 'belohnt' => 0, 'neu' => 1];
                $neu++;
            }
        }
        // Eintragen – den Ruhm holt sich jeder selbst ab (sw_wa_claim())
        foreach ($have as $uid => $rows) {
            foreach ($rows as $nr => $r) {
                if (empty($r['neu'])) continue;
                if (!$trocken) {
                    $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $doneT (woche,aufgabe,user_id,guid,name,ts,ruhm) VALUES (%d,%d,%d,%d,%s,%d,%d)",
                        $w['key'], $nr, $uid, (int) $r['guid'], (string) $r['name'], (int) $r['ts'], (int) $r['ruhm']));
                }
                $sum['belohnung'][] = ['woche' => $w['key'], 'user' => $uid, 'aufgabe' => $nr, 'ruhm' => (int) $r['ruhm'],
                    'charakter' => (string) $r['name'], 'status' => $trocken ? 'würde eingetragen' : 'eingetragen – wartet aufs Abholen'];
            }
        }
        $sum['wochen'][] = ['woche' => $w['key'], 'aufgaben' => array_keys($tasks), 'nutzer_mit_fortschritt' => count($prog), 'neu_erledigt' => $neu];
    }
    mysqli_close($db);
    return $sum;
}

// ---------------------------------------------------------------- Abholen
const SW_WA_COIN = 'achievement_guildperk_honorablemention'; // Ruhm-Symbol (wie SW_WG_RUHM_ICON), nicht mit Gold verwechselbar
const SW_WA_MSG = [
    'ok' => 'Abgeholt! Der Ruhm ist auf deinem Konto.',
    'schon' => 'Diese Belohnung hast du schon abgeholt.',
    'offen' => 'Diese Aufgabe ist für dich noch nicht erledigt.',
    'verfallen' => 'Diese Belohnung ist verfallen. Abholen ging nur bis zum Sonntag der folgenden Woche, 23:59 Uhr.',
    'aus' => 'Ruhm gibt es erst ab dem offiziellen Start der Wochenaufgaben.',
    'nonce' => 'Die Seite war zu lange offen. Lad sie bitte neu und versuch es noch einmal.',
    'login' => 'Bitte melde dich zuerst an.',
    'fehler' => 'Das Abholen hat gerade nicht geklappt. Versuch es bitte gleich noch einmal.',
];

/** myCred-Referenz, ref_id und Buchungstext einer Belohnung (dieselben wie früher beim automatischen Buchen). */
function sw_wa_ref(int $key, int $nr, string $name = ''): array {
    $kw = $key % 100;
    if ($nr === SW_WA_ALLE) return ['sw_wochenheld', $key, sprintf('Wochenaufgaben KW %d: alle geschafft', $kw)];
    return ['sw_wochenaufgabe', $key * 100 + $nr,
        sprintf('Wochenaufgabe KW %d: %s', $kw, SW_WA_POOL[$nr]['titel'] ?? 'Aufgabe') . ($name !== '' ? ' (' . $name . ')' : '')];
}

/** Darf diese Woche noch abgeholt werden? Laufende Woche und Vorwoche (also bis Sonntag 23:59 der Folgewoche). */
function sw_wa_frist_ok(int $key): bool {
    return $key === sw_wa_week()['key'] || $key === sw_wa_week(-1)['key'];
}

/** Schon abgeholt? belohnt in wp_sw_wa_done – oder eine myCred-Buchung (auch die automatischen von vor dem Abholen-Knopf). */
function sw_wa_is_claimed(int $uid, int $key, int $nr, ?array $row): bool {
    if ($row && (int) $row['belohnt'] > 0) return true;
    if (!function_exists('mycred')) return false;
    [$ref, $refId] = sw_wa_ref($key, $nr);
    return (bool) mycred()->has_entry($ref, $refId, $uid);
}

/** Eintrag für den Bonus, falls der Takt ihn noch nicht geschrieben hat: alle Aufgaben der Woche stehen in wp_sw_wa_done. */
function sw_wa_bonus_row(int $key, array $rows): ?array {
    if (isset($rows[SW_WA_ALLE])) return $rows[SW_WA_ALLE];
    $tasks = sw_wa_tasks(['key' => $key]);
    if (!$tasks || array_diff_key($tasks, $rows)) return null;
    return ['woche' => $key, 'aufgabe' => SW_WA_ALLE, 'guid' => 0, 'name' => '', 'ts' => time(), 'ruhm' => sw_wa_bonus_ruhm($key), 'belohnt' => 0, 'neu' => 1];
}

/** Antwort fürs Abholen: ['ok', 'code', 'text', …]. */
function sw_wa_result(string $code, array $x = []): array {
    $text = SW_WA_MSG[$code] ?? SW_WA_MSG['fehler'];
    if ($code === 'ok' && !empty($x['ruhm'])) $text = sprintf('Abgeholt! +%d Ruhm sind jetzt auf deinem Konto.', (int) $x['ruhm']);
    return ['ok' => in_array($code, ['ok', 'schon'], true), 'code' => $code, 'text' => $text] + $x;
}

/** Guthaben nach dem Abholen (für die Kopfzeile). */
function sw_wa_stand(int $uid): array {
    if (!function_exists('mycred_get_users_balance')) return [];
    $n = (int) mycred_get_users_balance($uid);
    return ['stand' => mycred()->format_creds($n), 'stand_n' => $n];
}

/**
 * Belohnung einer erledigten Aufgabe ($nr) oder des Bonus (SW_WA_ALLE) für Woche $key abholen.
 * Geprüft wird alles hier auf dem Server: Schalter „an“, Frist, eigener Eintrag in wp_sw_wa_done, noch nicht abgeholt.
 */
function sw_wa_claim(int $uid, int $key, int $nr): array {
    $x = ['woche' => $key, 'aufgabe' => $nr];
    if ($uid <= 0) return sw_wa_result('login', $x);
    if (!function_exists('sw_sw_state') || sw_sw_state('wochenaufgaben') !== 'an') return sw_wa_result('aus', $x);
    if (!function_exists('sw_ruhm_give') || !function_exists('mycred')) return sw_wa_result('fehler', $x);
    if ($nr !== SW_WA_ALLE && !isset(SW_WA_POOL[$nr])) return sw_wa_result('offen', $x);
    if (!sw_wa_frist_ok($key)) return sw_wa_result($key > 0 && $key < sw_wa_week(-1)['key'] ? 'verfallen' : 'offen', $x);
    sw_wa_install();
    global $wpdb;
    $t = sw_wa_t('done');
    $rows = sw_wa_done_rows($key, $uid)[$uid] ?? [];
    $row = $rows[$nr] ?? null;
    if (!$row && $nr === SW_WA_ALLE && sw_wa_bonus_row($key, $rows)) {
        // Alle Aufgaben stehen schon drin, nur der Bonus noch nicht (der Takt läuft alle 5 Minuten) – gleiche Regel wie dort
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $t (woche,aufgabe,user_id,guid,name,ts,ruhm) VALUES (%d,%d,%d,0,'',%d,%d)",
            $key, SW_WA_ALLE, $uid, time(), sw_wa_bonus_ruhm($key)));
        $row = sw_wa_done_rows($key, $uid)[$uid][SW_WA_ALLE] ?? null;
    }
    if (!$row) return sw_wa_result('offen', $x);
    $amount = (int) $row['ruhm'] ?: ($nr === SW_WA_ALLE ? sw_wa_bonus_ruhm($key) : (int) SW_WA_POOL[$nr]['ruhm']);
    $x['ruhm'] = $amount;
    $where = ['woche' => $key, 'aufgabe' => $nr, 'user_id' => $uid];
    if ((int) $row['belohnt'] > 0) return sw_wa_result('schon', ['ruhm' => (int) $row['belohnt']] + $x);
    [$ref, $refId, $text] = sw_wa_ref($key, $nr, (string) $row['name']);
    if (mycred()->has_entry($ref, $refId, $uid)) { // früher automatisch gebucht
        $wpdb->update($t, ['belohnt' => $amount], $where);
        return sw_wa_result('schon', $x);
    }
    // Sperre: nur wer belohnt von 0 auf den Betrag setzt, bucht – zwei Klicks gleichzeitig ergeben eine Buchung
    $n = $wpdb->query($wpdb->prepare("UPDATE $t SET belohnt = %d WHERE woche = %d AND aufgabe = %d AND user_id = %d AND belohnt = 0",
        $amount, $key, $nr, $uid));
    if ((int) $n !== 1) return sw_wa_result('schon', $x);
    if (!sw_ruhm_give($ref, $uid, $amount, $text, $refId)) {
        if (mycred()->has_entry($ref, $refId, $uid)) return sw_wa_result('schon', $x);
        $wpdb->update($t, ['belohnt' => 0], $where);
        return sw_wa_result('fehler', $x);
    }
    return sw_wa_result('ok', $x + sw_wa_stand($uid));
}

add_action('rest_api_init', function () {
    register_rest_route('sw-wa/v1', '/abholen', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => function (WP_REST_Request $r) {
        $uid = get_current_user_id();
        $key = (int) $r->get_param('woche');
        $nr = (int) $r->get_param('aufgabe');
        $status = 200;
        if (!$uid) {
            $res = sw_wa_result('login');
            $status = 401;
        } elseif (!wp_verify_nonce((string) $r->get_param('_sw_wa'), 'sw_wa_abholen')) {
            $res = sw_wa_result('nonce', ['woche' => $key, 'aufgabe' => $nr]);
            $status = 403;
        } else {
            $res = sw_wa_claim($uid, $key, $nr);
        }
        $resp = new WP_REST_Response($res, $status);
        $resp->header('Cache-Control', 'no-store, private');
        return $resp;
    }]);
});

// Ohne JavaScript: normales Formular → zurück auf die Seite, Meldung für 2 Minuten
add_action('template_redirect', function () {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_POST['sw_wa_abholen']) || !is_page('wochenaufgaben')) return;
    if (!function_exists('sw_sw_on') || !sw_sw_on('wochenaufgaben')) return;
    $back = get_permalink() ?: home_url('/wochenaufgaben/');
    $uid = get_current_user_id();
    if (!$uid) {
        wp_safe_redirect(wp_login_url($back), 303);
        exit;
    }
    $key = (int) ($_POST['woche'] ?? 0);
    $nr = (int) ($_POST['aufgabe'] ?? 0);
    $res = wp_verify_nonce((string) wp_unslash($_POST['_sw_wa'] ?? ''), 'sw_wa_abholen')
        ? sw_wa_claim($uid, $key, $nr) : sw_wa_result('nonce', ['woche' => $key, 'aufgabe' => $nr]);
    set_transient('sw_wa_msg_' . $uid, $res, 2 * MINUTE_IN_SECONDS);
    wp_safe_redirect($back . '#wa-' . $key . '-' . $nr, 303);
    exit;
}, 5);

// ---------------------------------------------------------------- Helfer für andere Funktionen (z. B. Abzeichen)
/** Anzahl Wochen, in denen ein Nutzer alle Aufgaben geschafft hat: [Nutzer => Anzahl]. */
function sw_wa_heldenwochen(): array {
    global $wpdb;
    sw_wa_install();
    $out = [];
    foreach ($wpdb->get_results($wpdb->prepare('SELECT user_id, COUNT(*) AS n FROM ' . sw_wa_t('done') . ' WHERE aufgabe = %d GROUP BY user_id', SW_WA_ALLE), ARRAY_A) as $r) {
        $out[(int) $r['user_id']] = (int) $r['n'];
    }
    return $out;
}

/** Anwesenheit bei Belagerungen: Liste von [started, city, guid, account, name, race]. */
function sw_wa_siege_rows(): array {
    global $wpdb;
    sw_wa_install();
    return (array) $wpdb->get_results('SELECT started, city, guid, account, name, race FROM ' . sw_wa_t('siege'), ARRAY_A);
}

/** Feed-IDs je Spielkonto für eine Art ('rare', 'boss', …), wahlweise nur zähmbare Bestien: [account => [feed_id, …]]. */
function sw_wa_feed_ids(string $art, bool $nurBestie = false): array {
    global $wpdb;
    sw_wa_install();
    $out = [];
    foreach ($wpdb->get_results($wpdb->prepare('SELECT account, feed_id FROM ' . sw_wa_t('feed') . ' WHERE art = %s' . ($nurBestie ? ' AND bestie = 1' : ''), $art), ARRAY_A) as $r) {
        $out[(int) $r['account']][] = (int) $r['feed_id'];
    }
    return $out;
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-wochenaufgaben', new class {
        /**
         * Sammelt Spieldaten, wertet die Woche aus und trägt Erledigtes ein. Ruhm bucht erst das Abholen auf der Seite.
         *
         * [--trocken]
         * : Nichts eintragen, nur zeigen, was neu erledigt wäre.
         */
        public function takt($args, $assoc) {
            $r = sw_wa_takt(!empty($assoc['trocken']));
            WP_CLI::log('Konten: ' . $r['konten'] . ' · gesammelt: ' . wp_json_encode($r['gesammelt']));
            foreach ($r['wochen'] as $w) WP_CLI::log('Woche ' . $w['woche'] . ': Aufgaben ' . implode(', ', $w['aufgaben']) . ' · Nutzer mit Fortschritt ' . $w['nutzer_mit_fortschritt'] . ' · neu erledigt ' . $w['neu_erledigt']);
            if (!$r['belohnung']) { WP_CLI::log('Niemand hat etwas Neues geschafft.'); return; }
            $rows = array_map(function ($b) {
                $u = get_userdata($b['user']);
                $t = $b['aufgabe'] === SW_WA_ALLE ? 'Bonus: alle geschafft' : (SW_WA_POOL[$b['aufgabe']]['titel'] ?? $b['aufgabe']);
                return ['woche' => $b['woche'], 'nutzer' => $b['user'] . ($u ? ' (' . $u->display_name . ')' : ''), 'aufgabe' => $t,
                    'charakter' => $b['charakter'], 'ruhm' => $b['ruhm'], 'status' => $b['status']];
            }, $r['belohnung']);
            WP_CLI\Utils\format_items('table', $rows, ['woche', 'nutzer', 'aufgabe', 'charakter', 'ruhm', 'status']);
        }

        /**
         * Zeigt die Aufgaben dieser und der nächsten Wochen.
         *
         * [--wochen=<n>]
         * : Wie viele Wochen (Standard 4).
         */
        public function aufgaben($args, $assoc) {
            $n = max(1, min(52, (int) ($assoc['wochen'] ?? 4)));
            for ($i = 0; $i < $n; $i++) {
                $w = sw_wa_week($i);
                $tasks = sw_wa_tasks($w);
                $sumR = array_sum(array_column($tasks, 'ruhm')) + sw_wa_bonus_ruhm((int) $w['key']);
                WP_CLI::log(sprintf('KW %d (%s): %s – höchstens %d Ruhm', $w['kw'], wp_date('j.n.', $w['von']),
                    implode(' · ', array_map(fn($t) => '#' . $t['nr'] . ' ' . $t['titel'] . ' (' . ($t['stufe'] ?? '?') . ', ' . $t['ruhm'] . ')', $tasks)), $sumR));
            }
        }
    });
}

// ---------------------------------------------------------------- Seite /wochenaufgaben/
add_action('wp_enqueue_scripts', function () {
    if (!is_page('wochenaufgaben') || !function_exists('sw_sw_on') || !sw_sw_on('wochenaufgaben')) return;
    wp_enqueue_style('sw-wochenaufgaben', sw_sw_asset('wochenaufgaben.css'), [], null);
    // Filter für alle, Abholen ohne Neuladen nur für Angemeldete (das Skript prüft data-rest)
    wp_enqueue_script('sw-wochenaufgaben', sw_sw_asset('wochenaufgaben.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
});

/** Restzeit in Worten: „2 Tage und 5 Stunden“. */
function sw_wa_rest(int $sec): string {
    $sec = max(0, $sec);
    $d = intdiv($sec, 86400);
    $h = intdiv($sec % 86400, 3600);
    $m = intdiv($sec % 3600, 60);
    $p = fn(int $x, string $one, string $many) => $x . ' ' . ($x === 1 ? $one : $many);
    if ($d) return $p($d, 'Tag', 'Tage') . ($h ? ' und ' . $p($h, 'Stunde', 'Stunden') : '');
    if ($h) return $p($h, 'Stunde', 'Stunden') . ($m ? ' und ' . $p($m, 'Minute', 'Minuten') : '');
    return $p(max(1, $m), 'Minute', 'Minuten');
}

/** Restzeit nach „in“: „9 Tagen und 3 Stunden“, „einer Stunde“. */
function sw_wa_rest_in(int $sec): string {
    $sec = max(0, $sec);
    $d = intdiv($sec, 86400);
    $h = intdiv($sec % 86400, 3600);
    $m = intdiv($sec % 3600, 60);
    $p = fn(int $x, string $one, string $many) => $x === 1 ? $one : $x . ' ' . $many;
    if ($d) return $p($d, 'einem Tag', 'Tagen') . ($h ? ' und ' . $p($h, 'einer Stunde', 'Stunden') : '');
    if ($h) return $p($h, 'einer Stunde', 'Stunden') . ($m ? ' und ' . $p($m, 'einer Minute', 'Minuten') : '');
    return $p(max(1, $m), 'einer Minute', 'Minuten');
}

/** Wie viele Abenteurer (Website-Konten) haben welche Aufgabe einer Woche geschafft: [Aufgabe => Anzahl]. */
function sw_wa_counts(int $key): array {
    global $wpdb;
    $out = [];
    foreach ($wpdb->get_results($wpdb->prepare('SELECT aufgabe, COUNT(*) AS n FROM ' . sw_wa_t('done') . ' WHERE woche = %d GROUP BY aufgabe', $key), ARRAY_A) as $r) {
        $out[(int) $r['aufgabe']] = (int) $r['n'];
    }
    return $out;
}

/** Ist die Welt erst vor Kurzem neu entstanden (Stunde null, Option sw_weltbeginn)? Dann klingt „noch niemand“ nach Aufbruch statt nach Leere. */
function sw_wa_neue_welt(): bool {
    $wb = (int) get_option('sw_weltbeginn', 0);
    return $wb > 0 && $wb >= time() - 10 * DAY_IN_SECONDS;
}

function sw_wa_count_text(int $n, string $what = 'diese Aufgabe'): string {
    if (!$n && sw_wa_neue_welt()) {
        return $what === 'diese Aufgabe' ? 'Neue Welt, neue Aufträge – sei als Erster dabei!' : 'Neue Welt, neue Aufträge – die erste Heldenwoche ist noch zu haben.';
    }
    if (!$n) return 'Noch hat niemand ' . $what . ' geschafft.';
    return $n === 1 ? "1 Abenteurer hat $what geschafft." : "$n Abenteurer haben $what geschafft.";
}

function sw_wa_link(array $t): string {
    $slug = (string) ($t['link'] ?? '');
    if ($slug === '') return '';
    if ($slug === 'wissen' && function_exists('sw_wdb_page_slug')) $slug = sw_wdb_page_slug();
    $feat = function_exists('sw_sw_feature_of_page') ? sw_sw_feature_of_page($slug) : '';
    if ($feat !== '' && !sw_sw_on($feat)) return '';
    $label = ['bestiarium' => 'Zum Bestiarium', 'kopfgeld' => 'Zum Kopfgeldbrett', 'stadtwache' => 'Zur Stadtwache',
        'raetsel' => 'Zum Rätsel', 'taverne' => 'Zur Taverne', 'bildarchiv' => 'Zum Bildarchiv', 'tippspiel' => 'Zum Tippspiel',
        'brief-an-einen-bot' => 'Brief schreiben', 'umfragen' => 'Zur Umfrage', 'arena' => 'Zur Arena', 'boerse' => 'Zur Börse',
        'kodex' => 'Zum Kodex', 'karte' => 'Zur Weltkarte', 'wissen' => 'Zur Wissensdatenbank', 'festaktion' => 'Zur Fest-Aktion'][(string) $t['link']] ?? 'Mehr';
    return ' <a class="sw-wa-go" href="' . esc_url(home_url('/' . $slug . '/')) . '">' . esc_html($label) . ' →</a>';
}

/** Ende der Abholfrist einer Woche: Sonntag der Folgewoche, 23:59 Uhr (Montag 0 Uhr danach). */
function sw_wa_frist_ts(int $key): int {
    return sw_wa_week_of($key)['bis'] + 7 * DAY_IN_SECONDS;
}

/** „Verfällt in 9 Tagen · bis Sonntag, 13. Dezember, 23:59 Uhr“ – unter 48 Stunden als Warnung. */
function sw_wa_frist_html(int $key, bool $kurz = false): string {
    $ts = sw_wa_frist_ts($key);
    $left = $ts - time();
    $knapp = $left < 2 * DAY_IN_SECONDS;
    return '<p class="sw-wa-due' . ($knapp ? ' is-knapp' : '') . '">' . ($knapp ? '<span aria-hidden="true">⚠ </span>' : '')
        . 'Verfällt in <strong>' . esc_html(sw_wa_rest_in($left)) . '</strong>'
        . ($kurz ? '' : '<span class="sw-wa-due-d"> · bis ' . esc_html(wp_date('l, j. F', $ts - 1)) . ', 23:59 Uhr</span>') . '</p>';
}

/** Schwierigkeit als drei Punkte mit Wort. */
function sw_wa_stufe_html(array $t): string {
    $s = (string) ($t['stufe'] ?? '');
    if (!isset(SW_WA_STUFEN[$s])) return '';
    $n = SW_WA_STUFEN[$s];
    return '<span class="sw-wa-stufe is-' . $s . '" title="Schwierigkeit: ' . $s . '"><span class="sw-wa-pkt" aria-hidden="true">'
        . str_repeat('<i></i>', $n) . str_repeat('<i class="is-leer"></i>', 3 - $n) . '</span>' . $s . '</span>';
}

/** Ort und Gruppe: „Im Spiel · Reisen“. */
function sw_wa_wo(array $t): string {
    $g = SW_WA_GRUPPEN[$t['gruppe'] ?? ''] ?? '';
    return (!empty($t['web']) ? 'Auf der Website' : 'Im Spiel') . ($g !== '' && empty($t['web']) ? ' · ' . $g : '');
}

/** Menge in der Einheit der Aufgabe (Meter → „4,2“ km). */
function sw_wa_menge(array $t, int $n): string {
    $tl = (int) ($t['teiler'] ?? 0);
    if ($tl > 1) {
        $v = $n / $tl;
        return number_format_i18n($v, ($v < 10 && abs($v - round($v)) > 0.05) ? 1 : 0);
    }
    return number_format_i18n($n);
}

/** Zustand einer Belohnung: warten (noch nicht eingetragen), abgeholt, verfallen, probe (Schalter nicht „an“) oder abholbar. */
function sw_wa_reward_state(int $uid, int $key, int $nr, ?array $row, bool $an): string {
    if (!$row) return 'warten';
    if (sw_wa_is_claimed($uid, $key, $nr, $row)) return 'abgeholt';
    if (!sw_wa_frist_ok($key)) return 'verfallen';
    return $an ? 'abholbar' : 'probe';
}

/**
 * Abhol-Bereich einer erledigten Aufgabe: Knopf mit Frist (Formular, das wochenaufgaben.js abfängt), „Abgeholt“ oder „verfallen“.
 * $msg = Meldung nach dem Abholen ohne JavaScript, wenn sie zu diesem Eintrag gehört.
 */
function sw_wa_reward_html(string $st, int $key, int $nr, ?array $row, int $ruhm, ?array $msg, bool $klein = false): string {
    static $nonce = null;
    $ruhm = ($row ? (int) $row['ruhm'] : 0) ?: $ruhm;
    $out = '';
    switch ($st) {
        case 'warten':
            $out = '<p class="sw-wa-got is-wait">Wird gerade eingetragen – gleich kannst du die Belohnung abholen.</p>';
            break;
        case 'abgeholt':
            $out = '<p class="sw-wa-got">✔ Abgeholt · +' . (((int) ($row['belohnt'] ?? 0)) ?: $ruhm) . ' Ruhm</p>';
            break;
        case 'verfallen':
            $out = '<p class="sw-wa-got is-lost">Verfallen · ' . $ruhm . ' Ruhm nicht abgeholt</p>';
            break;
        case 'abholbar':
            $nonce ??= wp_create_nonce('sw_wa_abholen');
            $out = '<form class="sw-wa-claim" method="post" action="' . esc_url(get_permalink() ?: home_url('/wochenaufgaben/')) . '">'
                . '<input type="hidden" name="sw_wa_abholen" value="1"><input type="hidden" name="woche" value="' . $key . '">'
                . '<input type="hidden" name="aufgabe" value="' . $nr . '"><input type="hidden" name="_sw_wa" value="' . esc_attr($nonce) . '">'
                . '<button type="submit" class="sw-wa-claim-btn' . ($klein ? ' is-small' : '') . '">'
                . '<img src="' . esc_url(sw_wa_icon(SW_WA_COIN, 'medium')) . '" alt="" width="22" height="22">'
                . '<span>Belohnung abholen <b>(+' . $ruhm . ' Ruhm)</b></span></button>'
                . sw_wa_frist_html($key, $klein) . '</form>';
            break;
    }
    if ($st !== 'abholbar' && !$msg) return $out;
    $mc = $msg ? (empty($msg['ok']) ? ' is-bad' : (($msg['code'] ?? '') === 'ok' ? ' is-sr' : '')) : ''; // Erfolg zeigt schon „✔ Abgeholt“
    return $out . '<p class="sw-wa-msg' . $mc . '" role="status" aria-live="polite">'
        . esc_html($msg ? (string) $msg['text'] : '') . '</p>';
}

add_shortcode('sw_wochenaufgaben', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('wochenaufgaben')) return '';
    sw_wa_install();
    $w = sw_wa_week();
    $tasks = sw_wa_tasks($w);
    $uid = get_current_user_id();
    $an = sw_sw_state('wochenaufgaben') === 'an';
    $counts = sw_wa_counts($w['key']);
    $prog = get_option('sw_wa_prog');
    $mine = (is_array($prog) && (int) ($prog['woche'] ?? 0) === $w['key']) ? (array) ($prog['u'][$uid] ?? []) : [];
    $done = $uid ? (sw_wa_done_rows($w['key'], $uid)[$uid] ?? []) : [];
    $konten = get_option('sw_wa_konten');
    $linked = !$uid || !is_array($konten) || in_array($uid, array_map('intval', $konten), true);
    $bonusRuhm = sw_wa_bonus_ruhm($w['key']);
    $max = array_sum(array_column($tasks, 'ruhm')) + $bonusRuhm;
    $v2 = $w['key'] >= SW_WA_V2_AB;

    // Meldung nach dem Abholen ohne JavaScript – erscheint bei der passenden Aufgabe, sonst oben
    $msg = null;
    if ($uid) {
        $m = get_transient('sw_wa_msg_' . $uid);
        if (is_array($m)) {
            $msg = $m;
            delete_transient('sw_wa_msg_' . $uid);
        }
    }
    $msgFor = function (int $key, int $nr) use (&$msg): ?array {
        if (!$msg || (int) ($msg['woche'] ?? 0) !== $key || (int) ($msg['aufgabe'] ?? 0) !== $nr) return null;
        $m = $msg;
        $msg = null;
        return $m;
    };
    $cls = function (string $st, ?array $m): string {
        return ($st === 'abholbar' ? ' is-claimable' : '') . ($st === 'abgeholt' ? ' is-claimed' : '') . ($st === 'verfallen' ? ' is-lost' : '')
            . ($m && ($m['code'] ?? '') === 'ok' ? ' is-fresh' : '');
    };

    // Aufgaben dieser Woche
    $list = '<ul class="sw-wa-list">';
    $allDone = (bool) $tasks;
    $nOrt = ['spiel' => 0, 'web' => 0];
    $stat = ['geschafft' => 0, 'abgeholt' => 0, 'offen' => 0];
    $pips = '';
    foreach ($tasks as $nr => $t) {
        $web = !empty($t['web']);
        $ort = $web ? 'web' : 'spiel';
        $nOrt[$ort]++;
        $p = $mine[$nr] ?? ['n' => 0, 'chars' => []];
        $d = $done[$nr] ?? null;
        $ok = $d || (int) $p['n'] >= (int) $t['ziel'];
        if (!$ok) $allDone = false;
        $show = $uid && ($linked || $web || $d); // erledigt eingetragen = immer abholbar, auch wenn das Spielkonto inzwischen getrennt ist
        $st = $show && $ok ? sw_wa_reward_state($uid, $w['key'], $nr, $d, $an) : '';
        $m = $st !== '' ? $msgFor($w['key'], $nr) : null;
        $id = 'wa-' . $w['key'] . '-' . $nr;
        if ($show && $ok) $stat['geschafft']++;
        if ($st === 'abgeholt') $stat['abgeholt'] += ((int) ($d['belohnt'] ?? 0)) ?: (int) $t['ruhm'];
        if ($st === 'abholbar') $stat['offen'] += ((int) ($d['ruhm'] ?? 0)) ?: (int) $t['ruhm'];
        $pips .= '<li class="' . ($st === 'abgeholt' ? 'is-claimed' : ($show && $ok ? 'is-done' : 'is-open')) . '" data-pip="' . $id . '"><span class="screen-reader-text">'
            . esc_html($t['titel']) . '</span></li>';
        $list .= '<li id="' . $id . '" class="sw-wa-task' . ($uid && $ok ? ' is-done' : '') . $cls($st, $m) . '" data-wa data-ort="' . $ort . '">'
            . '<img class="sw-wa-icon" src="' . esc_url(sw_wa_icon($t['icon'])) . '" alt="" width="56" height="56" loading="lazy">'
            . '<div class="sw-wa-body"><p class="sw-wa-where">' . esc_html(sw_wa_wo($t)) . '</p>'
            . '<h3>' . esc_html($t['titel']) . '</h3>'
            . '<div class="sw-wa-meta">' . sw_wa_stufe_html($t) . '<p class="sw-wa-reward"><strong>' . (int) $t['ruhm'] . '</strong> Ruhm</p></div>'
            . '<p class="sw-wa-desc">' . esc_html($t['text']) . sw_wa_link($t) . '</p>';
        if ($show) {
            $ziel = (int) $t['ziel'];
            $cur = $ok ? $ziel : min((int) $p['n'], $ziel);
            $pct = (int) round(100 * $cur / max(1, $ziel));
            $chars = array_keys((array) $p['chars']);
            if (!$chars && $d && $d['name'] !== '') $chars = [$d['name']];
            $with = $chars ? ' mit ' . implode(', ', array_map('esc_html', array_slice($chars, 0, 3))) : '';
            $list .= '<div class="sw-wa-bar" role="progressbar" aria-valuemin="0" aria-valuemax="' . $ziel . '" aria-valuenow="' . $cur . '"><span style="width:' . $pct . '%"></span></div>';
            if ($ok) {
                $list .= '<p class="sw-wa-me is-done">✔ Erledigt' . ($web ? ' auf der Website' : $with) . '</p>'
                    . sw_wa_reward_html($st, $w['key'], $nr, $d, (int) $t['ruhm'], $m);
            } else {
                $einheit = !empty($t['einheit']) ? ' ' . $t['einheit'] : '';
                $list .= '<p class="sw-wa-me">' . ($ziel > 1 ? sw_wa_menge($t, $cur) . ' von ' . sw_wa_menge($t, $ziel) . $einheit : 'Noch offen') . ($cur ? $with : '') . '</p>';
            }
        } elseif ((int) $t['ziel'] > 1) {
            $list .= '<p class="sw-wa-me sw-muted">Ziel: ' . sw_wa_menge($t, (int) $t['ziel']) . (!empty($t['einheit']) ? ' ' . $t['einheit'] : '') . '</p>';
        }
        $list .= '<p class="sw-wa-count sw-muted">' . esc_html(sw_wa_count_text($counts[$nr] ?? 0)) . '</p></div></li>';
    }
    $list .= '</ul>';

    // Bonus: alle geschafft
    $bonusDone = $uid && ($allDone || isset($done[SW_WA_ALLE]));
    $brow = sw_wa_bonus_row($w['key'], $done);
    $bst = $bonusDone ? sw_wa_reward_state($uid, $w['key'], SW_WA_ALLE, $brow, $an) : '';
    $bm = $bst !== '' ? $msgFor($w['key'], SW_WA_ALLE) : null;
    if ($bst === 'abgeholt') $stat['abgeholt'] += ((int) ($brow['belohnt'] ?? 0)) ?: $bonusRuhm;
    if ($bst === 'abholbar') $stat['offen'] += $bonusRuhm;
    $bid = 'wa-' . $w['key'] . '-' . SW_WA_ALLE;
    $pips .= '<li class="is-bonus ' . ($bst === 'abgeholt' ? 'is-claimed' : ($bonusDone ? 'is-done' : 'is-open')) . '" data-pip="' . $bid . '"><span class="screen-reader-text">Bonus</span></li>';
    $badge = function_exists('sw_sw_on') && sw_sw_on('abzeichen')
        ? ' Jede geschaffte Woche zählt außerdem fürs Abzeichen <a href="' . esc_url(home_url('/abzeichen/')) . '">Wochenheld</a> – ob abgeholt oder nicht.' : '';
    $bonus = '<div id="' . $bid . '" class="sw-wa-bonus' . ($bonusDone ? ' is-done' : '') . $cls($bst, $bm) . '" data-wa>'
        . '<img class="sw-wa-icon" src="' . esc_url(sw_wa_icon('achievement_reputation_argentchampion'))
        . '" alt="" width="56" height="56" loading="lazy"><div class="sw-wa-body"><h3>Alle ' . count($tasks) . ' geschafft?</h3><p>Dann gibt es <strong>' . $bonusRuhm
        . ' Ruhm</strong> obendrauf – zusammen also bis zu <strong>' . $max . ' Ruhm</strong> in dieser Woche.' . $badge . '</p>'
        . ($bonusDone ? '<p class="sw-wa-me is-done">✔ Diese Woche hast du alles geschafft!</p>'
            . sw_wa_reward_html($bst, $w['key'], SW_WA_ALLE, $brow, $bonusRuhm, $bm) : '')
        . '<p class="sw-wa-count sw-muted">' . esc_html(sw_wa_count_text($counts[SW_WA_ALLE] ?? 0, 'alle Aufgaben dieser Woche')) . '</p></div></div>';

    // Vorwoche: Rückblick, und was noch abzuholen ist (bis Sonntag 23:59)
    $pw = sw_wa_week(-1);
    $pt = sw_wa_tasks($pw);
    $pc = sw_wa_counts($pw['key']);
    $pd = $uid ? (sw_wa_done_rows($pw['key'], $uid)[$uid] ?? []) : [];
    $past = '';
    $pastOpen = 0;
    if ($pt) {
        $rows = [];
        foreach ($pt as $nr => $t) $rows[$nr] = [$t['titel'], $t['icon'], (int) $t['ruhm'], $pd[$nr] ?? null, !empty($t['web']) ? 'web' : 'spiel'];
        $pb = $uid ? sw_wa_bonus_row($pw['key'], $pd) : null;
        $rows[SW_WA_ALLE] = ['Bonus: alle geschafft', 'achievement_reputation_argentchampion', sw_wa_bonus_ruhm($pw['key']), $pb, ''];
        $items = '';
        foreach ($rows as $nr => [$titel, $icon, $ruhm, $row, $ort]) {
            $st = $uid && $row ? sw_wa_reward_state($uid, $pw['key'], $nr, $row, $an) : '';
            if ($st === 'abholbar') $pastOpen += ((int) $row['ruhm'] ?: $ruhm);
            $m = $st !== '' ? $msgFor($pw['key'], $nr) : null;
            $mark = $uid ? ($row ? '<span class="sw-wa-yes" title="Geschafft">✔</span>' : '<span class="sw-wa-no" title="Nicht geschafft">–</span>') : '';
            $right = $st !== '' && $st !== 'probe' ? sw_wa_reward_html($st, $pw['key'], $nr, $row, $ruhm, $m, true)
                : ($uid && !$row ? '<p class="sw-wa-got is-miss">nicht geschafft</p>' : '');
            $items .= '<li id="wa-' . $pw['key'] . '-' . $nr . '" class="' . trim($cls($st, $m)) . '" data-wa' . ($ort !== '' ? ' data-ort="' . $ort . '"' : '') . '>' . $mark
                . '<img src="' . esc_url(sw_wa_icon($icon, 'medium')) . '" alt="" width="28" height="28" loading="lazy">'
                . '<span class="sw-wa-past-t">' . esc_html($titel) . ' <span class="sw-muted">· ' . $ruhm . ' Ruhm</span></span>'
                . '<span class="sw-muted sw-wa-past-n">' . (int) ($pc[$nr] ?? 0) . ' geschafft</span>'
                . ($right !== '' ? '<div class="sw-wa-past-r">' . $right . '</div>' : '') . '</li>';
        }
        $past = '<section class="sw-wa-sec" aria-labelledby="wa-letzte"><h2 id="wa-letzte">Letzte Woche <span class="sw-muted">KW ' . (int) $pw['kw'] . '</span></h2>'
            . ($pastOpen ? sw_wa_frist_html($pw['key']) : '')
            . '<ul class="sw-wa-past">' . $items . '</ul></section>';
    }

    // Ältere Wochen (angemeldet): was abgeholt wurde und was verfallen ist
    $alt = '';
    if ($uid) {
        for ($i = 2; $i <= 5; $i++) {
            $ow = sw_wa_week(-$i);
            $rows = sw_wa_done_rows($ow['key'], $uid)[$uid] ?? [];
            if (!$rows) continue;
            $geschafft = count(array_diff_key($rows, [SW_WA_ALLE => 1]));
            $ab = 0;
            $verf = 0;
            foreach ($rows as $nr => $r) {
                if (sw_wa_is_claimed($uid, $ow['key'], (int) $nr, $r)) $ab += ((int) $r['belohnt']) ?: (int) $r['ruhm'];
                else $verf += (int) $r['ruhm'];
            }
            $alt .= '<li><span class="sw-wa-old-kw">KW ' . (int) $ow['kw'] . '</span><span>' . $geschafft . ' geschafft' . (isset($rows[SW_WA_ALLE]) ? ' · alle' : '') . '</span>'
                . ($ab ? '<span class="sw-wa-old-ab">+' . $ab . ' Ruhm abgeholt</span>' : '')
                . ($verf ? '<span class="sw-wa-old-lost">' . $verf . ' Ruhm verfallen</span>' : '<span class="sw-muted">nichts verfallen</span>') . '</li>';
        }
        if ($alt !== '') $alt = '<h3 class="sw-wa-old-h">Davor</h3><ul class="sw-wa-old">' . $alt . '</ul>';
    }

    // Ausblick: die nächste Woche steht schon fest
    $nw = sw_wa_week(1);
    $nt = sw_wa_tasks($nw);
    $next = '';
    if ($nt) {
        $items = '';
        foreach ($nt as $t) {
            $items .= '<li class="sw-wa-next-item" data-ort="' . (!empty($t['web']) ? 'web' : 'spiel') . '">'
                . '<img src="' . esc_url(sw_wa_icon($t['icon'], 'medium')) . '" alt="" width="36" height="36" loading="lazy">'
                . '<div><p class="sw-wa-where">' . esc_html(sw_wa_wo($t)) . '</p><h3>' . esc_html($t['titel']) . '</h3>'
                . '<p class="sw-wa-next-r">' . sw_wa_stufe_html($t) . '<span><strong>' . (int) $t['ruhm'] . '</strong> Ruhm</span></p></div></li>';
        }
        $nmax = array_sum(array_column($nt, 'ruhm')) + sw_wa_bonus_ruhm($nw['key']);
        $next = '<section class="sw-wa-sec sw-wa-next" aria-labelledby="wa-ausblick"><h2 id="wa-ausblick">Ausblick <span class="sw-muted">KW ' . (int) $nw['kw']
            . ' · ab ' . esc_html(wp_date('l, j. F', $nw['von'])) . '</span></h2>'
            . '<p class="sw-wa-sub">Diese Aufträge hängt der Hauptmann am Montag aus – sie stehen schon fest. Gezählt wird erst ab Montag, 0 Uhr. '
            . 'Zusammen mit dem Bonus gibt es bis zu <strong>' . $nmax . ' Ruhm</strong>.</p><ul class="sw-wa-next-list">' . $items . '</ul></section>';
    }

    // Regeln
    $heldTxt = function_exists('sw_sw_on') && sw_sw_on('abzeichen') ? ' und eine Woche fürs Abzeichen Wochenheld' : '';
    $regeln = '<section class="sw-wa-sec sw-wa-regeln" aria-labelledby="wa-regeln"><h2 id="wa-regeln">So funktioniert’s</h2><dl>'
        . '<div><dt>Neue Aufträge</dt><dd>' . ($v2 ? 'Jeden' : 'Ab KW ' . (SW_WA_V2_AB % 100) . ' jeden') . ' Montag um 0 Uhr sechs Stück: vier im Spiel – einer leicht, zwei mittel, '
        . 'einer schwer – und zwei hier auf der Website. Was letzte Woche dran war, kommt nicht gleich wieder.</dd></div>'
        . '<div><dt>Zählen</dt><dd>Alle fünf Minuten von selbst, über alle Charaktere deines Spielkontos. Annehmen musst du nichts.</dd></div>'
        . '<div><dt>Abholen</dt><dd>Ist eine Aufgabe geschafft, holst du dir den Ruhm hier mit einem Klick ab.</dd></div>'
        . '<div class="is-wichtig"><dt>Verfall</dt><dd><strong>Abholen geht bis Sonntag der folgenden Woche, 23:59 Uhr.</strong> Was bis dahin nicht abgeholt ist, '
        . 'verfällt – auch der Bonus. Auf jeder Karte steht, wie lange noch.</dd></div>'
        . '<div><dt>Bonus</dt><dd>Wer alle Aufgaben einer Woche schafft, bekommt ' . SW_WA_V2_BONUS . ' Ruhm obendrauf' . $heldTxt . '.'
        . ($v2 ? '' : ' In dieser Woche sind es noch ' . $bonusRuhm . ' Ruhm.') . '</dd></div>'
        . '</dl></section>';

    // Katalog: alles, woraus der Hauptmann zieht
    $kat = ['spiel' => '', 'web' => ''];
    $nKat = 0;
    $pool = array_filter(SW_WA_POOL, fn($t) => !empty($t['stufe']));
    uasort($pool, fn($a, $b) => [SW_WA_STUFEN[$a['stufe']], $a['titel']] <=> [SW_WA_STUFEN[$b['stufe']], $b['titel']]);
    $wennTxt = ['umfrage' => 'nur wenn eine Umfrage läuft', 'hoechststufe' => 'ab Höchststufe', 'stufe10' => 'ab Stufe 10',
        'fest' => 'im Advent und während eines Festes'];
    foreach ($pool as $t) {
        if (!empty($t['web']) && function_exists('sw_sw_state') && sw_sw_state((string) $t['web']) !== 'an') continue;
        if (($t['art'] ?? '') === 'belagerung' && !(!function_exists('sw_system_an') || sw_system_an('belagerung'))) continue;   // SW-2
        $nKat++;
        $zu = !empty($t['karte']) && !sw_wa_karte_offen((int) $t['karte']);
        $hint = $zu ? 'in einem späteren Kapitel' : ($wennTxt[$t['wenn'] ?? ''] ?? '');
        $kat[!empty($t['web']) ? 'web' : 'spiel'] .= '<li class="' . ($zu ? 'is-zu' : '') . '"><img src="' . esc_url(sw_wa_icon($t['icon'], 'medium')) . '" alt="" width="28" height="28" loading="lazy">'
            . '<span class="sw-wa-kat-t">' . esc_html($t['titel']) . ($hint !== '' ? ' <span class="sw-muted">(' . esc_html($hint) . ')</span>' : '') . '</span>'
            . sw_wa_stufe_html($t) . '<span class="sw-wa-kat-r">' . (int) $t['ruhm'] . '</span></li>';
    }
    $katalog = '<details class="sw-wa-katalog"><summary>Alle Aufträge im Katalog <span class="sw-muted">(' . $nKat . ')</span></summary>'
        . '<p class="sw-wa-sub">Daraus zieht der Hauptmann jede Woche. Grau: in diesem Kapitel noch nicht möglich. Die Zahl rechts ist der Ruhm.</p>'
        . '<div class="sw-wa-kat"><div><h3>Im Spiel</h3><ul>' . $kat['spiel'] . '</ul></div><div><h3>Auf der Website</h3><ul>' . $kat['web'] . '</ul></div></div></details>';

    // Zusammenbau
    $h = '<div class="sw-wa" data-f="alle"' . ($uid ? ' data-rest="' . esc_url(rest_url('sw-wa/v1/abholen')) . '" data-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '"' : '') . '>';
    $h .= '<p class="sw-lead">Jede Woche hängt der Hauptmann der Silberwacht neue Aufträge aus. Erledige sie im Spiel oder hier auf der Website – '
        . 'gezählt wird von selbst, du musst nichts annehmen. Ist eine Aufgabe geschafft, holst du dir hier mit einem Klick deinen Ruhm ab – '
        . '<strong>bis Sonntag der Woche danach, sonst verfällt er</strong>. Wer alle schafft, bekommt noch etwas obendrauf.</p>';
    if (!$an) {
        $h .= '<p class="sw-notice">Die Wochenaufgaben laufen gerade zur Probe: Der Fortschritt wird schon gezählt, <strong>Ruhm gibt es erst ab dem offiziellen Start</strong>.</p>';
    }
    $h .= '<div class="sw-wa-head"><h2>Kalenderwoche ' . (int) $w['kw'] . ' <span class="sw-muted">'
        . esc_html(wp_date('j. M', $w['von']) . ' – ' . wp_date('j. M', $w['bis'] - 1)) . '</span></h2>'
        . '<p class="sw-wa-rest">Noch <strong>' . esc_html(sw_wa_rest($w['bis'] - time())) . '</strong> bis zu neuen Aufgaben</p></div>';
    if ($msg) { // gehört zu keiner Aufgabe auf der Seite (z. B. inzwischen verfallen)
        $h .= '<p class="sw-notice sw-wa-note" role="status">' . esc_html((string) $msg['text']) . '</p>';
    }

    // Dein Stand
    $h .= '<div class="sw-wa-stand"><ol class="sw-wa-pips">' . $pips . '</ol><p class="sw-wa-stand-t">';
    if ($uid) {
        $h .= '<strong>' . $stat['geschafft'] . ' von ' . count($tasks) . '</strong> geschafft · <strong data-wa-ab="' . $stat['abgeholt'] . '">' . $stat['abgeholt'] . ' Ruhm</strong> abgeholt'
            . '<span class="sw-wa-offen"' . ($stat['offen'] ? '' : ' hidden') . '> · <strong data-wa-offen="' . $stat['offen'] . '">' . $stat['offen'] . ' Ruhm</strong> warten aufs Abholen</span>';
    } else {
        $h .= '<strong>' . count($tasks) . ' Aufgaben</strong> · bis zu <strong>' . $max . ' Ruhm</strong> in dieser Woche';
    }
    $h .= '</p></div>';
    if ($pastOpen) {
        $h .= '<p class="sw-notice sw-wa-wait" data-ruhm="' . $pastOpen . '">Aus der letzten Woche wartet noch <strong>+' . $pastOpen . ' Ruhm</strong> auf dich – '
            . '<a href="#wa-letzte">abholen bis Sonntag, 23:59 Uhr</a>, danach verfällt er.</p>';
    }
    if (!$uid) {
        $h .= '<p class="sw-notice"><a href="' . esc_url(wp_login_url(get_permalink() ?: home_url('/wochenaufgaben/'))) . '">Melde dich an</a> – mit deinem Spielkonto –, '
            . 'dann siehst du hier deinen Fortschritt und kannst deinen Ruhm abholen.</p>';
    } elseif (!$linked) {
        $h .= '<p class="sw-notice">Mit deinem Website-Konto ist kein Spielkonto verbunden. Aufgaben im Spiel können deshalb nicht gezählt werden – nur die auf der Website.</p>';
    }

    // Filter (ohne JavaScript ausgeblendet)
    $chip = fn(string $f, string $label, int $n) => '<button type="button" class="sw-chip" data-wa-f="' . $f . '" aria-pressed="' . ($f === 'alle' ? 'true' : 'false') . '">'
        . esc_html($label) . ' <span class="sw-wa-chip-n">' . $n . '</span></button>';
    $h .= '<div class="sw-chips sw-wa-filter" role="group" aria-label="Aufgaben zeigen" hidden>' . $chip('alle', 'Alle', count($tasks))
        . $chip('spiel', 'Im Spiel', $nOrt['spiel']) . $chip('web', 'Auf der Website', $nOrt['web']) . '</div>';

    $h .= $list . $bonus . $next . $past . $alt . $regeln . $katalog;
    $h .= '<p class="sw-muted sw-wa-foot">Geprüft wird alle fünf Minuten anhand der Spieldaten deiner Charaktere. Bei Gegnern und Bossen zählt der Charakter, '
        . 'der den tödlichen Schlag setzt – und jeder deiner Charaktere in seiner Gruppe, der dabei in der Nähe war (auch wenn ein Bot zuschlägt). '
        . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'Eine Belagerung zählt, wenn du in der Stadt deiner Fraktion warst, während sie angegriffen wurde, und sie gehalten hat. ' : '')
        . 'Reisen und Berufe zählen ab dem Stand vom Montag. In der Arena zählt jeder gewertete Kampf, ebenso die Anmeldung deines Teams zum Wochenturnier. '
        . 'Was am Sonntag knapp vor Schluss passiert, wird noch bis Montag nachgetragen. Öffentlich zu sehen sind nur Zahlen, keine Namen.</p>';
    return $h . '</div>';
});
