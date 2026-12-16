// Seite "Bot-Wirtschaft": Anzahl der Bots (Patch 0092, SW-203), Essen, Kredit und Gasthaus (Patch 0038), Lebensglut (0100), Seelenfaden (0138–0141) einstellen.
// Die Werte stehen in acore_characters.sw_bot_einstellung und gehen playerbots.conf vor; der Worldserver liest sie
// höchstens einmal je Minute nach – kein Neustart, kein .reload config. „Zurücksetzen“ löscht den Eintrag, dann gilt
// wieder die Datei (Grundwert server/konfig/modules/playerbots.conf, darüber overrides/pb/playerbots.conf).
// Dazu die Tageszahlen aus sw_bot_essen und die offenen Kredite aus sw_bot_kredit.
const express = require('express');
const fs = require('fs');
const { charPool } = require('../db');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');

const router = express.Router();
const BASIS = process.env.SW_PB_CONF || '/configs/modules/playerbots.conf';
const OVERRIDE = process.env.SW_PB_OVERRIDE || '/srv/overrides/playerbots.conf';
// Schutz für die Hardware: mehr Bots lassen sich hier nicht einstellen (wow-01: 4 Kerne, 14 GB – siehe SW-202)
const BOTS_GRENZE = Number(process.env.SW_BOTS_MAX_GRENZE) || 1500;
const PB_DB = process.env.PB_DB || 'acore_playerbots';
const AUTH_DB = process.env.AUTH_DB || 'acore_auth';

// Schlüssel (ohne „Playerbots.BotAuction.“), Art, Grenzen, Beschriftung
const FELDER = [
  { k: 'Bots.Max', conf: 'MaxRandomBots', art: 'int', min: 0, max: BOTS_GRENZE, gruppe: 'Anzahl der Bots', name: 'Höchstzahl Zufallsbots', hilfe: `Mit Tagesablauf: Ziel = Höchstzahl × Tageskurve. Mehr Bots kommen mit bis zu 60 je Durchlauf, weniger machen nach und nach Feierabend. Obergrenze hier ${BOTS_GRENZE}.` },
  { k: 'Bots.Min', conf: 'MinRandomBots', art: 'int', min: 0, max: BOTS_GRENZE, gruppe: 'Anzahl der Bots', name: 'Mindestzahl Zufallsbots', hilfe: 'So viele bleiben auch nachts online. Höher als die Höchstzahl wird auf die Höchstzahl gekürzt.' },
  { k: 'Bots.ActiveAlone', conf: 'BotActiveAlone', art: 'int', min: 1, max: 100, gruppe: 'Anzahl der Bots', name: 'Aktive Bots fern von Spielern (%)', hilfe: 'Anteil der Bots, die ohne Spieler in der Nähe handeln. Weniger spart Rechenzeit – der wichtigste Hebel für mehr Bots.' },
  // SW-806: Hauptschalter Lebensglut, Seelenfaden und Hüter stehen nur auf „Schalter & Baumeister“ (Bot-Systeme), damit Website
  // (sw_systeme) und Welt nicht auseinanderlaufen. Vorräte (Patch 0059) war bisher nirgends schaltbar.
  { k: 'Supplies.Enable', art: 'bool', gruppe: 'Vorräte', name: 'Bots kaufen Tränke, Verbände und Munition', hilfe: 'Patch 0059: keine geschenkten Tränke und Munition mehr; Bots kaufen im Auktionshaus und beim Händler, Gekauftes übersteht das Auffrischen. Aus: Playerbots schenkt sie bei jedem Auffrischen (alter Stand).' },
  { k: 'Food.Enable', art: 'bool', gruppe: 'Essen', name: 'Bots bezahlen ihr Essen', hilfe: 'Aus: Bots bekommen Essen und Trinken geschenkt (alter Stand).' },
  { k: 'Food.PreisFaktor', art: 'int', min: 1, max: 10, gruppe: 'Essen', name: 'Preisfaktor', hilfe: '× Händlerpreis. Der Aufschlag verschwindet als Goldsenke. Ziel: Essen ≈ 25–30 % des Einkommens.' },
  { k: 'Food.Stock', art: 'int', min: 2, max: 60, gruppe: 'Essen', name: 'Vorrat je Sorte', hilfe: 'Nachgekauft wird, sobald weniger als die Hälfte da ist.' },
  { k: 'Food.StockTrinken', art: 'int', min: 2, max: 80, gruppe: 'Essen', name: 'Getränkevorrat (Manaklassen)', hilfe: 'Eigener Vorrat für Getränke. Wer weniger Getränke als Essen übrig hat, kauft zuerst Getränke (SW-413).' },
  { k: 'Food.MaxSpendPercent', art: 'int', min: 5, max: 100, gruppe: 'Essen', name: 'Höchstens % des Golds je Einkauf', hilfe: 'Reicht das nicht, ist der Bot „pleite“ (betteln oder Kredit).' },
  { k: 'Food.EmergencyRation', art: 'bool', gruppe: 'Essen', name: 'Notration ohne Vorrat', hilfe: 'Ein Bot ohne Essen bekommt eine kleine Ration, statt nie mehr zu rasten. Mit Lebensglut gilt nur noch Munition – Essen entfällt.' },
  { k: 'Food.Beg', art: 'bool', gruppe: 'Essen', name: 'Betteln in der Stadt', hilfe: 'Pleite in der Stadt: erst reiche Bots in der Nähe anbetteln.' },
  { k: 'Food.Say', art: 'bool', gruppe: 'Essen', name: 'Hunger-Sätze', hilfe: 'Bots reden über Hunger, Betteln und Kredite.' },
  { k: 'Food.SayChance', art: 'int', min: 0, max: 100, gruppe: 'Essen', name: 'Hunger-Sätze: Chance in %' },
  { k: 'Kredit.Enable', art: 'bool', gruppe: 'Kredit beim Dampfdruckkartell', name: 'Kredite vergeben' },
  { k: 'Kredit.Faktor', art: 'int', min: 1, max: 10, gruppe: 'Kredit beim Dampfdruckkartell', name: 'Kredit = Bedarf ×' },
  { k: 'Kredit.Zins', art: 'int', min: 0, max: 200, gruppe: 'Kredit beim Dampfdruckkartell', name: 'Zins in %' },
  { k: 'Kredit.MaxSchuldProStufe', art: 'int', min: 0, max: 10000, gruppe: 'Kredit beim Dampfdruckkartell', name: 'Höchstschuld je Stufe (Silber)' },
  { k: 'Kredit.TilgungPercent', art: 'int', min: 1, max: 100, gruppe: 'Kredit beim Dampfdruckkartell', name: 'Tilgung: % des Golds je Gelegenheit', hilfe: 'Getilgt wird in der Stadt, beim Auffrischen und vor dem Zimmer im Gasthaus.' },
  { k: 'Inn.Enable', art: 'bool', gruppe: 'Gasthaus', name: 'Feierabend im Gasthaus', hilfe: 'Bots gehen vor dem Ausloggen ins nächste Gasthaus und mieten ein Zimmer.' },
  { k: 'Inn.ZimmerPercent', art: 'int', min: 0, max: 50, gruppe: 'Gasthaus', name: 'Zimmerpreis: % des Golds' },
  { k: 'Inn.ZimmerMaxSilberProStufe', art: 'int', min: 0, max: 1000, gruppe: 'Gasthaus', name: 'Zimmerpreis höchstens (Silber je Stufe)' },
  { k: 'Lebensglut.TaktSekunden', art: 'int', min: 10, max: 600, gruppe: 'Lebensglut', name: 'Takt (Sekunden)', hilfe: 'So oft rechnet der Welt-Thread alle Bots durch.' },
  { k: 'Lebensglut.Mahlzeit.Punkte', art: 'int', min: 5, max: 100, gruppe: 'Lebensglut', name: 'Glut der ersten Mahlzeit', hilfe: 'Jede weitere wirkt schwächer (60/35/20/10 %), bis sie verdaut ist oder der Bot schläft.' },
  { k: 'Lebensglut.Mahlzeit.VerdauenMinuten', art: 'int', min: 0, max: 600, gruppe: 'Lebensglut', name: 'Verdauen (Minuten je Stufe)', hilfe: 'So lange ohne Mahlzeit, dann wirkt die nächste eine Stufe stärker. 0 = erst nach dem Ausloggen (SW-413).' },
  { k: 'Lebensglut.Nickerchen.Enable', art: 'bool', gruppe: 'Lebensglut', name: 'Nickerchen bei Rast', hilfe: 'Am Ende einer Tagwerk-Rast: etwas Glut und eine Stufe weniger satt (SW-413).' },
  { k: 'Lebensglut.Nickerchen.Punkte', art: 'int', min: 0, max: 50, gruppe: 'Lebensglut', name: 'Nickerchen in Gasthaus/Stadt (Glut)' },
  { k: 'Lebensglut.Nickerchen.PunkteDraussen', art: 'int', min: 0, max: 50, gruppe: 'Lebensglut', name: 'Nickerchen draußen (Glut)' },
  { k: 'Lebensglut.Nickerchen.AbstandMinuten', art: 'int', min: 5, max: 600, gruppe: 'Lebensglut', name: 'Nickerchen höchstens alle (Minuten)' },
  { k: 'Lebensglut.DraussenErholungProzent', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut', name: 'Erholung beim Ausloggen draußen (%)' },
  { k: 'Lebensglut.TagesbedarfProStufe', art: 'int', min: 1, max: 1000, gruppe: 'Lebensglut', name: 'Tagesbedarf je Stufe (Kupfer)', hilfe: 'Maß für die Lebenslage: pleite unter 1×, knapp unter KnappTage×, wohlhabend ab WohlhabendTage× Tagesbedarf.' },
  { k: 'Lebensglut.KnappTage', art: 'int', min: 1, max: 100, gruppe: 'Lebensglut', name: 'Knapp unter … Tagesbedarfen' },
  { k: 'Lebensglut.WohlhabendTage', art: 'int', min: 2, max: 1000, gruppe: 'Lebensglut', name: 'Wohlhabend ab … Tagesbedarfen' },
  { k: 'Lebensglut.Gedaechtnis', art: 'bool', gruppe: 'Lebensglut', name: 'Erinnerungen für den Bot-Chat', hilfe: 'Spenden echter Spieler und der Gang auf die Straße landen im Gedächtnis (mod_pbc_memories).' },
  { k: 'Lebensglut.Tagwerk.Enable', art: 'bool', gruppe: 'Lebensglut: Tagwerk', name: 'Tagwerk', hilfe: 'Glutlose Bots questen und jagen nicht mehr, sondern handwerken, sammeln, handeln, sitzen beisammen oder ruhen (Patch 0102).' },
  { k: 'Lebensglut.Tagwerk.GlutUnter', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Tagwerk', name: 'Tagwerk ab Glut unter' },
  { k: 'Lebensglut.Tagwerk.GlutBis', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Tagwerk', name: 'Zurück ins Abenteuer ab Glut', hilfe: 'Höher als „Tagwerk ab“, sonst springen Bots hin und her.' },
  { k: 'Lebensglut.Tagwerk.MahlzeitMinuten', art: 'int', min: 5, max: 240, gruppe: 'Lebensglut: Tagwerk', name: 'Mahlzeit alle … Minuten', hilfe: 'Aus der Tasche, sonst in Stadt oder Gasthaus bezahlt (nicht pleite).' },
  { k: 'Lebensglut.Tagwerk.MahlzeitKupferProStufe', art: 'int', min: 1, max: 1000, gruppe: 'Lebensglut: Tagwerk', name: 'Warme Mahlzeit je Stufe (Kupfer)', hilfe: 'Knapp bei Kasse: halber Preis.' },
  { k: 'Lebensglut.Tagwerk.CraftChance', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Tagwerk', name: 'Handwerker stellen her (%)', hilfe: 'Je Schritt im Stadtaufenthalt; sonst Händler besuchen oder rasten.' },
  { k: 'Lebensglut.Tagwerk.RestChance', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Tagwerk', name: 'Gesellige setzen sich zu anderen (%)' },
  { k: 'Lebensglut.Tagwerk.RastSekunden', art: 'int', min: 30, max: 1800, gruppe: 'Lebensglut: Tagwerk', name: 'Rast im Tagwerk (Sekunden)' },
  { k: 'Lebensglut.Tagwerk.StadtFaktor', art: 'int', min: 1, max: 10, gruppe: 'Lebensglut: Tagwerk', name: 'Mehr Stadtplätze im Tagwerk (×)', hilfe: 'Vielfaches der Stadtleben-Plätze je Hauptstadt für Bots im Tagwerk.' },
  { k: 'Lebensglut.Tagwerk.Feierabend', art: 'bool', gruppe: 'Lebensglut: Tagwerk', name: 'Müdeste gehen zuerst ins Bett', hilfe: 'Beim Ausloggen über den Tagesablauf kommen glutlose Bots zuerst dran.' },
  { k: 'Lebensglut.Spieler.Enable', art: 'bool', gruppe: 'Lebensglut: Spieler', name: 'Glut für echte Spieler', hilfe: 'Kleiner Erfahrungsbonus bei voller Glut, keine Strafe (Patch 0103). Befehl .glut zeigt den Stand.' },
  { k: 'Lebensglut.Spieler.BonusAb', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Spieler', name: 'Bonus ab Glut' },
  { k: 'Lebensglut.Spieler.BonusProzent', art: 'int', min: 0, max: 50, gruppe: 'Lebensglut: Spieler', name: 'Erfahrungsbonus (%)' },
  { k: 'Lebensglut.Spieler.VerbrauchProzent', art: 'int', min: 0, max: 200, gruppe: 'Lebensglut: Spieler', name: 'Verbrauch gegenüber Bots (%)', hilfe: '100 = so schnell wie bei Bots.' },
  { k: 'Lebensglut.Spieler.SchlafStunden', art: 'int', min: 1, max: 24, gruppe: 'Lebensglut: Spieler', name: 'Voller Schlaf nach … Stunden offline', hilfe: 'Kürzere Pausen erholen anteilig.' },
  { k: 'Lebensglut.Spieler.Meldungen', art: 'bool', gruppe: 'Lebensglut: Spieler', name: 'Meldungen im Chat', hilfe: 'Beim Einloggen, nach Mahlzeiten und an der Bonusgrenze.' },
  { k: 'Lebensglut.Spieler.Nickerchen.Enable', art: 'bool', gruppe: 'Lebensglut: Spieler', name: 'Nickerchen im Sitzen', hilfe: 'In Gasthaus/Hauptstadt sitzen gibt etwas Glut (Werte wie bei Bots), SW-414.' },
  { k: 'Lebensglut.Spieler.Nickerchen.SitzenSekunden', art: 'int', min: 30, max: 1800, gruppe: 'Lebensglut: Spieler', name: 'Nickerchen nach … Sekunden Sitzen' },
  { k: 'Lebensglut.Spieler.Addon', art: 'bool', gruppe: 'Lebensglut: Spieler', name: 'Glut-Leiste im Addon', hilfe: 'Schickt den Glut-Stand an das Silberwacht-Addon (Leiste am Spielerrahmen).' },
  { k: 'Lebensglut.Handel.Enable', art: 'bool', gruppe: 'Lebensglut: Handel', name: 'Handel unter Bots', hilfe: 'Mangel und Überschuss, laut ausgehandelt oder über den Handelskanal (Patch 0104).' },
  { k: 'Lebensglut.Handel.PruefMinuten', art: 'int', min: 1, max: 120, gruppe: 'Lebensglut: Handel', name: 'Bedarf prüfen alle … Minuten' },
  { k: 'Lebensglut.Handel.NahUmkreis', art: 'int', min: 5, max: 100, gruppe: 'Lebensglut: Handel', name: 'Nahhandel im Umkreis (m)' },
  { k: 'Lebensglut.Handel.UeberschussAb', art: 'int', min: 1, max: 200, gruppe: 'Lebensglut: Handel', name: 'Überschuss ab … Stück', hilfe: 'Der eigene Beruf behält das Doppelte.' },
  { k: 'Lebensglut.Handel.BudgetProzent', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Handel', name: 'Höchstens … % des Goldes ausgeben' },
  { k: 'Lebensglut.Handel.Fern', art: 'bool', gruppe: 'Lebensglut: Handel', name: 'Fernhandel über den Handelskanal', hilfe: 'Ruf in der Hauptstadt, Antwort per Flüstern, Ware per Post.' },
  { k: 'Lebensglut.Handel.KanalMinuten', art: 'int', min: 1, max: 60, gruppe: 'Lebensglut: Handel', name: 'Ruf im Handelskanal höchstens alle … Minuten', hilfe: 'Je Fraktion und Stadt.' },
  { k: 'Lebensglut.Handel.PostMinuten', art: 'int', min: 0, max: 60, gruppe: 'Lebensglut: Handel', name: 'Post braucht … Minuten' },
  { k: 'Lebensglut.Handel.MaxGleichzeitig', art: 'int', min: 1, max: 200, gruppe: 'Lebensglut: Handel', name: 'Gleichzeitige Geschäfte höchstens' },
  { k: 'Lebensglut.Stadt.Enable', art: 'bool', gruppe: 'Lebensglut: Stadtgespräch', name: 'Stadtgespräch ohne LLM', hilfe: 'Bots unterhalten sich im Allgemein- und Handelskanal, nur wo ein echter Spieler zuhört (Patch 0105).' },
  { k: 'Lebensglut.Stadt.ProStundeStadt', art: 'int', min: 0, max: 200, gruppe: 'Lebensglut: Stadtgespräch', name: 'Gespräche je Stunde in Hauptstädten', hilfe: 'Allgemein-Kanal, abends; mehr Bots vor Ort = etwas mehr.' },
  { k: 'Lebensglut.Stadt.ProStundeZone', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Stadtgespräch', name: 'Gespräche je Stunde draußen' },
  { k: 'Lebensglut.Stadt.ProStundeHandel', art: 'int', min: 0, max: 200, gruppe: 'Lebensglut: Stadtgespräch', name: 'Gespräche je Stunde im Handelskanal' },
  { k: 'Lebensglut.Stadt.Nachtruhe', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Stadtgespräch', name: 'Nachts (2–7 Uhr) noch … %' },
  { k: 'Lebensglut.Stadt.Gruppensuche', art: 'bool', gruppe: 'Lebensglut: Stadtgespräch', name: 'Gruppensuche (LFG/LFM)' },
  { k: 'Lebensglut.Stadt.Schreibstil', art: 'bool', gruppe: 'Lebensglut: Stadtgespräch', name: 'Schreibstil je Spieler', hilfe: 'Klein, Abkürzungen, Smileys, Tippfehler aus der Spielerkarte (SW-77).' },
  { k: 'Lebensglut.Stadt.MaxFaeden', art: 'int', min: 1, max: 10, gruppe: 'Lebensglut: Stadtgespräch', name: 'Gleichzeitige Gespräche je Ort' },
  { k: 'Lebensglut.Betteln.Enable', art: 'bool', gruppe: 'Lebensglut: Armut', name: 'Betteln' },
  { k: 'Lebensglut.Betteln.EchteSpieler', art: 'bool', gruppe: 'Lebensglut: Armut', name: 'Echte Spieler anbetteln', hilfe: 'Höchstens 1× am Tag je Spieler, nur in Städten.' },
  { k: 'Lebensglut.Betteln.Umkreis', art: 'int', min: 20, max: 120, gruppe: 'Lebensglut: Armut', name: 'Bettler gehen hin bis (m)', hilfe: 'Wer weiter als 20 m weg ist, zu dem geht der Bettler erst hin.' },
  { k: 'Lebensglut.Almosen.Chance', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Armut', name: 'Almosen unter Bots: Chance %' },
  { k: 'Lebensglut.Pfand.Enable', art: 'bool', gruppe: 'Lebensglut: Armut', name: 'Pfandleihe beim Goblin' },
  { k: 'Lebensglut.Pfand.Auktionshaus', art: 'bool', gruppe: 'Lebensglut: Armut', name: 'Verfallene Pfänder ins Auktionshaus', hilfe: 'Neutrales Auktionshaus, ohne Besitzer – der Erlös verschwindet als Goldsenke.' },
  { k: 'Lebensglut.Inkasso.Enable', art: 'bool', gruppe: 'Lebensglut: Armut', name: 'Inkasso bei Verschuldeten' },
  { k: 'Lebensglut.Schuldarbeit.Enable', art: 'bool', gruppe: 'Lebensglut: Armut', name: 'Schuldarbeit (Kills/Quests tilgen)' },
  { k: 'Lebensglut.Landstreicher.Enable', art: 'bool', gruppe: 'Lebensglut: Armut', name: 'Landstreicher' },
  { k: 'Lebensglut.Landstreicher.Stunden', art: 'int', min: 1, max: 240, gruppe: 'Lebensglut: Armut', name: 'Landstreicher nach … Stunden pleite' },
  { k: 'Lebensglut.Landstreicher.GlutUnter', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Armut', name: '… und Glut unter' },
  { k: 'Lebensglut.Landstreicher.Lumpen', art: 'bool', gruppe: 'Lebensglut: Armut', name: 'Landstreicher in Lumpen', hilfe: 'Nur das Aussehen: drei graue Lumpen-Sätze, die echte Ausrüstung bleibt (Patch 0106).' },
  { k: 'Lebensglut.Gesindel.Nackt', art: 'bool', gruppe: 'Lebensglut: Armut', name: 'Gesindel nackt', hilfe: 'Nur das Aussehen: keine sichtbare Kleidung, Waffen bleiben (Patch 0106).' },
  { k: 'Lebensglut.Krimi.Enable', art: 'bool', gruppe: 'Lebensglut: Kriminalität', name: 'Kriminalität', hilfe: 'Taschendiebstahl, Wegelagerei, Stadtwache, Kopfgeld – nur aus Not (Patch 0107).' },
  { k: 'Lebensglut.Krimi.PruefMinuten', art: 'int', min: 2, max: 120, gruppe: 'Lebensglut: Kriminalität', name: 'Gelegenheit prüfen alle … Minuten' },
  { k: 'Lebensglut.Krimi.DiebstahlProzent', art: 'int', min: 0, max: 500, gruppe: 'Lebensglut: Kriminalität', name: 'Häufigkeit der Taten (%)', hilfe: '100 = Landstreicher ~6 %, Gesindel ~10 %, pleite ~1,5 % je Prüfung. Vorgabe seit SW-411: 300.' },
  { k: 'Lebensglut.Krimi.Umkreis', art: 'int', min: 10, max: 60, gruppe: 'Lebensglut: Kriminalität', name: 'Opfer im Umkreis (m)' },
  { k: 'Lebensglut.Krimi.InDenOrt', art: 'bool', gruppe: 'Lebensglut: Kriminalität', name: 'Diebe gehen in den Ort', hilfe: 'Findet ein Dieb draußen kein Opfer, geht er zum nächsten Gastwirt und sucht dort.' },
  { k: 'Lebensglut.Krimi.OrtUmkreis', art: 'int', min: 50, max: 1500, gruppe: 'Lebensglut: Kriminalität', name: 'Weg in den Ort höchstens (m)' },
  { k: 'Lebensglut.Krimi.OrtMinuten', art: 'int', min: 2, max: 60, gruppe: 'Lebensglut: Kriminalität', name: 'Weg in den Ort: aufgeben nach (min)' },
  { k: 'Lebensglut.Krimi.Echt', art: 'bool', gruppe: 'Lebensglut: Kriminalität', name: 'Auch echte Spieler bestehlen', hilfe: 'Nur in Städten/Orten, höchstens 1×/Tag je Spieler, mit Meldung und .stellen.' },
  { k: 'Lebensglut.Krimi.EchtMaxSilber', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Kriminalität', name: 'Bei echten Spielern höchstens … Silber' },
  { k: 'Lebensglut.Krimi.ErwischtProzent', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Kriminalität', name: 'Erwischt ohne Wache (%)' },
  { k: 'Lebensglut.Krimi.WacheProzent', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Kriminalität', name: 'Erwischt mit Wache in der Nähe (%)' },
  { k: 'Lebensglut.Krimi.KopfgeldProzent', art: 'int', min: 0, max: 200, gruppe: 'Lebensglut: Kriminalität', name: 'Kopfgeld der Opfer (% der Beute)', hilfe: 'Zahlt das Bot-Opfer aus eigener Tasche; bekommt, wer den Dieb stellt.' },
  { k: 'Lebensglut.Krimi.ArrestMinuten', art: 'int', min: 1, max: 120, gruppe: 'Lebensglut: Kriminalität', name: 'Arrest (Minuten)', hilfe: 'Je Festnahme länger, höchstens × Haft-Höchstfaktor.' },
  { k: 'Lebensglut.Krimi.Abfuehren', art: 'bool', gruppe: 'Lebensglut: Kriminalität', name: 'Abführen in den Kerker', hilfe: 'Zwei Wachen der nächsten Hauptstadt führen den Dieb in Ketten ab; sonst Haft an Ort und Stelle.' },
  { k: 'Lebensglut.Krimi.AbfuehrMinuten', art: 'int', min: 1, max: 15, gruppe: 'Lebensglut: Kriminalität', name: 'Abführen zu Fuß (min)', hilfe: 'Danach bringt ein Gefangenentransport den Dieb in die Zelle.' },
  { k: 'Lebensglut.Krimi.KetteLinks', art: 'int', min: 0, max: 100000, gruppe: 'Lebensglut: Kriminalität', name: 'Kette linke Hand (Zauber)', hilfe: '58203 Iron Chain; 0 = keine Kette.' },
  { k: 'Lebensglut.Krimi.KetteRechts', art: 'int', min: 0, max: 100000, gruppe: 'Lebensglut: Kriminalität', name: 'Kette rechte Hand (Zauber)', hilfe: '58203 Iron Chain; 0 = keine Kette.' },
  { k: 'Lebensglut.Krimi.Fesselzauber', art: 'int', min: 0, max: 100000, gruppe: 'Lebensglut: Kriminalität', name: 'Fessel am Dieb (Zauber)', hilfe: '45854 „Gefangener im Schlepptau“: halbes Tempo; 0 = aus.' },
  { k: 'Lebensglut.Krimi.EskorteAbstand', art: 'int', min: 5, max: 50, gruppe: 'Lebensglut: Kriminalität', name: 'Wachen: Abstand zum Dieb (dm)', hilfe: '12 = 1,2 m.' },
  { k: 'Lebensglut.Krimi.EskorteWinkel', art: 'int', min: 0, max: 120, gruppe: 'Lebensglut: Kriminalität', name: 'Wachen: Winkel schräg vorn (Grad)', hilfe: '0 = direkt vorn, 90 = seitlich.' },
  { k: 'Lebensglut.Krimi.OhneWasser', art: 'bool', gruppe: 'Lebensglut: Kriminalität', name: 'Abführen: Landweg ohne Wasser', hilfe: 'Über Brücken statt durch Kanäle.' },
  { k: 'Lebensglut.Krimi.WegVoraus', art: 'int', min: 15, max: 200, gruppe: 'Lebensglut: Kriminalität', name: 'Abführen: Etappe (m)', hilfe: '100; länger als 10 s Weg, sonst hält der Trupp zwischen den Etappen.' },
  { k: 'Lebensglut.Krimi.HaftMaxFaktor', art: 'int', min: 1, max: 10, gruppe: 'Lebensglut: Kriminalität', name: 'Haft-Höchstfaktor' },
  { k: 'Lebensglut.Krimi.FalschKupfer', art: 'int', min: 0, max: 10000, gruppe: 'Lebensglut: Kriminalität', name: 'Falsche Beschuldigung: Entschädigung (Kupfer)', hilfe: 'Mal Zahl der Fehlgriffe heute; geht an den Beschuldigten.' },
  { k: 'Lebensglut.Krimi.FalschSperreMinuten', art: 'int', min: 1, max: 120, gruppe: 'Lebensglut: Kriminalität', name: 'Falsche Beschuldigung: Sperre (min)' },
  { k: 'Lebensglut.Krimi.ZeugeProzent', art: 'int', min: 0, max: 100, gruppe: 'Lebensglut: Kriminalität', name: 'Augenzeuge nennt den Namen (%)' },
  { k: 'Lebensglut.Krimi.Wegelagerei', art: 'bool', gruppe: 'Lebensglut: Kriminalität', name: 'Wegelagerei', hilfe: 'Gesindel fordert draußen Wegezoll von Bots, nie von echten Spielern.' },
  { k: 'Lebensglut.Gesindel.Taten', art: 'int', min: 1, max: 20, gruppe: 'Lebensglut: Kriminalität', name: 'Gesindel ab … offenen Taten' },
  { k: 'Lebensglut.Gesindel.Tage', art: 'int', min: 1, max: 30, gruppe: 'Lebensglut: Kriminalität', name: 'Ruf Gesindel hält … Tage' },
  { k: 'Lebensglut.Gesindel.AufschlagProzent', art: 'int', min: 0, max: 400, gruppe: 'Lebensglut: Kriminalität', name: 'Gesindel zahlt mehr fürs Essen (%)' },
  { k: 'Seelenfaden.TaktSekunden', art: 'int', min: 10, max: 600, gruppe: 'Seelenfaden', name: 'Takt (Sekunden)', hilfe: 'So oft rechnet der Welt-Thread Wesen und Gemüt durch.' },
  { k: 'Seelenfaden.WesenJeTakt', art: 'int', min: 1, max: 2000, gruppe: 'Seelenfaden', name: 'Neue Wesen je Takt', hilfe: 'So viele Bots ohne Wesen bekommen je Takt eines.' },
  { k: 'Seelenfaden.SchreibenSekunden', art: 'int', min: 60, max: 3600, gruppe: 'Seelenfaden', name: 'Gemüt speichern alle (Sekunden)' },
  { k: 'Seelenfaden.Langeweile.Minuten', art: 'int', min: 1, max: 240, gruppe: 'Seelenfaden', name: 'Langeweile nach (Minuten)', hilfe: 'So lange dasselbe Gebiet und dieselbe Tätigkeit, dann sinkt der Spaß.' },
  { k: 'Seelenfaden.Emote.Enable', art: 'bool', gruppe: 'Seelenfaden', name: 'Gefühle als Geste' },
  { k: 'Seelenfaden.Emote.Chance', art: 'int', min: 0, max: 100, gruppe: 'Seelenfaden', name: 'Geste bei starkem Gefühl (% je Takt)' },
  { k: 'Seelenfaden.Erlebnis.Enable', art: 'bool', gruppe: 'Seelenfaden: Erlebnisse', name: 'Erlebnisse merken', hilfe: 'sw_bot_erlebnis und sw_bot_zaehler (Grundlage für Lebensziele und Tagebuch).' },
  { k: 'Seelenfaden.Erlebnis.MinWichtig', art: 'int', min: 1, max: 9, gruppe: 'Seelenfaden: Erlebnisse', name: 'Erst ab Wichtigkeit' },
  { k: 'Seelenfaden.Erlebnis.JeBot', art: 'int', min: 20, max: 2000, gruppe: 'Seelenfaden: Erlebnisse', name: 'Höchstens … Erlebnisse je Bot', hilfe: 'Ältere und unwichtige fallen zuerst heraus.' },
  { k: 'Seelenfaden.Erlebnis.AuktionAbGold', art: 'int', min: 1, max: 10000, gruppe: 'Seelenfaden: Erlebnisse', name: 'Auktion ist ein Erlebnis ab (Gold)' },
  { k: 'Seelenfaden.Ziel.Enable', art: 'bool', gruppe: 'Seelenfaden: Ziele', name: 'Lebens- und Wochenziele' },
  { k: 'Seelenfaden.Ziel.TaktSekunden', art: 'int', min: 30, max: 3600, gruppe: 'Seelenfaden: Ziele', name: 'Takt (Sekunden)' },
  { k: 'Seelenfaden.Ziel.ZuteilenJeTakt', art: 'int', min: 1, max: 1000, gruppe: 'Seelenfaden: Ziele', name: 'Neue Lebensziele je Takt', hilfe: 'Ohne KI: aus den drei passendsten gewürfelt.' },
  { k: 'Seelenfaden.Ziel.PauseTage', art: 'int', min: 0, max: 60, gruppe: 'Seelenfaden: Ziele', name: 'Pause nach einem Lebensziel (Tage)' },
  { k: 'Seelenfaden.Ziel.AufgebenTage', art: 'int', min: 1, max: 365, gruppe: 'Seelenfaden: Ziele', name: 'Aufgeben nach … Tagen ohne Fortschritt' },
  { k: 'Seelenfaden.Ziel.Zufall', art: 'int', min: 0, max: 20, gruppe: 'Seelenfaden: Ziele', name: 'Zufall bei der Zuteilung' },
  { k: 'Seelenfaden.Ziel.CodexAnzahl', art: 'int', min: 1, max: 1000, gruppe: 'Seelenfaden: Ziele', name: 'Codex-Ziel: Einträge' },
  { k: 'Seelenfaden.Ziel.Log', art: 'bool', gruppe: 'Seelenfaden: Ziele', name: 'Ziele ins Log' },
  { k: 'Seelenfaden.Wille.Enable', art: 'bool', gruppe: 'Seelenfaden: Wille', name: 'Der Wille entscheidet', hilfe: 'Punktevergleich statt Zufall, wenn ein Bot nichts zu tun hat. Aus: alter Ablauf.' },
  { k: 'Seelenfaden.Wille.TaktSekunden', art: 'int', min: 10, max: 600, gruppe: 'Seelenfaden: Wille', name: 'Neu entscheiden frühestens alle (Sekunden)' },
  { k: 'Seelenfaden.Wille.Zufall', art: 'int', min: 0, max: 20, gruppe: 'Seelenfaden: Wille', name: 'Zufall im Punktevergleich' },
  { k: 'Seelenfaden.Wille.HaengerMinuten', art: 'int', min: 10, max: 600, gruppe: 'Seelenfaden: Wille', name: 'Schritt gilt als hängend nach (Minuten)', hilfe: 'Dann bricht der Wille ab, sperrt den Schritt und meldet es im Log.' },
  { k: 'Seelenfaden.Wille.SperreMinuten', art: 'int', min: 10, max: 10080, gruppe: 'Seelenfaden: Wille', name: 'Gescheiterter Schritt gesperrt (Minuten)' },
  { k: 'Seelenfaden.Wille.SchreibSekunden', art: 'int', min: 10, max: 3600, gruppe: 'Seelenfaden: Wille', name: 'Absichten speichern alle (Sekunden)', hilfe: 'sw_bot_absicht für Website und Chat.' },
  { k: 'Seelenfaden.Wille.Log', art: 'bool', gruppe: 'Seelenfaden: Wille', name: 'Entscheidungen ins Log' },
  { k: 'Seelenfaden.Hueter.NurEiner', art: 'bool', gruppe: 'Seelenfaden: Hüter', name: 'Nur der Charakter des Tages loggt ein', hilfe: 'An: je Konto höchstens ein Charakter am Tag – senkt die Bot-Zahl auf die Zahl der Konten.' },
  { k: 'Seelenfaden.Hueter.AnderePct', art: 'int', min: 0, max: 100, gruppe: 'Seelenfaden: Hüter', name: 'Andere Charaktere des Kontos (%)', hilfe: 'Anteil der übrigen Charaktere, die trotzdem einloggen dürfen (fest je Tag).' },
  { k: 'Seelenfaden.Hueter.KurzPct', art: 'int', min: 10, max: 100, gruppe: 'Seelenfaden: Hüter', name: 'Kurze Runde: Sitzungslänge (%)' },
  { k: 'Seelenfaden.Hueter.LangPct', art: 'int', min: 100, max: 400, gruppe: 'Seelenfaden: Hüter', name: 'Langer Tag: Sitzungslänge (%)' },
  { k: 'Seelenfaden.Lernen.Enable', art: 'bool', gruppe: 'Seelenfaden: Lernen', name: 'Bots lernen aus Erfahrung', hilfe: 'Angst vor Gebieten, in denen sie oft starben, Lieblingsplätze und was sich gelohnt hat, verschieben den Willen. Ohne KI.' },
  { k: 'Seelenfaden.Lernen.AngstJeTod', art: 'int', min: 0, max: 10, gruppe: 'Seelenfaden: Lernen', name: 'Angst je Tod im Gebiet', hilfe: 'Höchstwert 20; ab etwa 6 meidet ein durchschnittlich mutiger Bot das Gebiet spürbar.' },
  { k: 'Seelenfaden.Lernen.AngstHalbTage', art: 'int', min: 1, max: 60, gruppe: 'Seelenfaden: Lernen', name: 'Angst verblasst (Halbwertszeit, Tage)' },
  { k: 'Seelenfaden.Lernen.GernHalbTage', art: 'int', min: 1, max: 90, gruppe: 'Seelenfaden: Lernen', name: 'Lieblingsplatz verblasst (Halbwertszeit, Tage)' },
  { k: 'Seelenfaden.Geruecht.Enable', art: 'bool', gruppe: 'Seelenfaden: Gerüchteküche', name: 'Bots tauschen Gerüchte', hilfe: 'Gefahr, Marktpreise und Gesuche wandern als Daten von Bot zu Bot – an Rastorten, über Schwarze Bretter und in der Gilde. Ohne KI.' },
  { k: 'Seelenfaden.Geruecht.GildeProzent', art: 'int', min: 0, max: 50, gruppe: 'Seelenfaden: Gerüchteküche', name: 'Gilde erzählt weiter (% je Minute)' },
  { k: 'Seelenfaden.Geruecht.BrettProzent', art: 'int', min: 0, max: 100, gruppe: 'Seelenfaden: Gerüchteküche', name: 'Schwarzes Brett lesen/schreiben (% je Minute)' },
  { k: 'Seelenfaden.Geruecht.GefahrAb', art: 'int', min: 1, max: 20, gruppe: 'Seelenfaden: Gerüchteküche', name: 'Gefahr weitererzählen ab Angst', hilfe: 'Eigene Angst im Gebiet (0–20), ab der ein Bot davor warnt.' },
  { k: 'Seelenfaden.Geruecht.AnschlussProzent', art: 'int', min: 0, max: 100, gruppe: 'Seelenfaden: Gerüchteküche', name: 'Gesuch: Grundchance, sich anzuschließen', hilfe: 'Dazu Geselligkeit und Mut des Hörers. Die Gruppe hält Geruecht.GruppeMinuten.' },
  { k: 'Seelenfaden.Geruecht.GruppeMinuten', art: 'int', min: 10, max: 240, gruppe: 'Seelenfaden: Gerüchteküche', name: 'Gesuch: Gruppe hält (Minuten)' },
  { k: 'Seelenfaden.Geruecht.Log', art: 'bool', gruppe: 'Seelenfaden: Gerüchteküche', name: 'In der Konsole mitlesen', hilfe: 'Jedes Weitererzählen, jeder Aushang und jede Nachprüfung als Zeile unter „Gerüchte“ (SW-560).' },
];
const NACH_K = Object.fromEntries(FELDER.map((f) => [f.k, f]));

function dateiWerte() {
  const w = {};
  for (const datei of [BASIS, OVERRIDE]) {   // Override gewinnt
    let t = '';
    try { t = fs.readFileSync(datei, 'utf8'); } catch { continue; }
    for (const m of t.matchAll(/^Playerbots\.BotAuction\.((?:Food|Kredit|Inn)\.[A-Za-z]+|Lebensglut\.[A-Za-z.]+|Seelenfaden\.[A-Za-z0-9.]+)\s*=\s*"?([^"\r\n#]*)"?/gm)) w[m[1]] = m[2].trim();
    for (const f of FELDER.filter((x) => x.conf)) {
      const m = t.match(new RegExp(`^Playerbots\\.${f.conf}\\s*=\\s*"?([^"\\r\\n#]*)"?`, 'm'));
      if (m) w[f.k] = m[1].trim();
    }
  }
  return w;
}

async function tabelle() {
  await charPool.query(`CREATE TABLE IF NOT EXISTS sw_bot_einstellung (schluessel VARCHAR(80) NOT NULL PRIMARY KEY,
    wert VARCHAR(40) NOT NULL, von VARCHAR(40) NOT NULL DEFAULT '',
    geaendert TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)`);
}

// GET /api/botwirtschaft – Felder mit Datei- und eingestelltem Wert, Tageszahlen, Kredite
router.get('/', requireGMLevel(3), async (req, res) => {
  try {
    await tabelle();
    const datei = dateiWerte();
    const [rows] = await charPool.query('SELECT schluessel, wert, von, UNIX_TIMESTAMP(geaendert) AS ts FROM sw_bot_einstellung');
    const db = Object.fromEntries(rows.map((r) => [r.schluessel, r]));
    const felder = FELDER.map((f) => ({ ...f, datei: datei[f.k] ?? '', wert: db[f.k]?.wert ?? null, von: db[f.k]?.von || '', ts: db[f.k]?.ts || 0 }));
    let tage = [], kredit = null, gold = null;
    try {
      [tage] = await charPool.query(`SELECT DATE_FORMAT(tag, '%Y-%m-%d') AS tag, art, anzahl, kupfer FROM sw_bot_essen
        WHERE tag >= CURDATE() - INTERVAL 2 DAY ORDER BY tag DESC, art`);
      [[kredit]] = await charPool.query('SELECT COUNT(*) AS schuldner, COALESCE(SUM(schuld), 0) AS schuld, COALESCE(SUM(getilgt), 0) AS getilgt FROM sw_bot_kredit WHERE schuld > 0');
      [[gold]] = await charPool.query(`SELECT COALESCE(SUM(c.money), 0) AS kupfer FROM characters c
        JOIN ${process.env.AUTH_DB || 'acore_auth'}.account a ON a.id = c.account WHERE a.username LIKE 'RNDBOT%'`);
    } catch { /* Tabellen gibt es erst, wenn Essen einmal lief */ }
    // Bots: online, Ziel des Servers (Ereignis bot_count) und wie viele Bot-Charaktere es gibt (neue Konten nur beim Start)
    const bots = { grenze: BOTS_GRENZE, online: null, charaktere: null, ziel: null };
    try {
      [[{ online: bots.online, charaktere: bots.charaktere }]] = await charPool.query(`SELECT SUM(c.online = 1) AS online, COUNT(*) AS charaktere
        FROM characters c JOIN ${AUTH_DB}.account a ON a.id = c.account WHERE a.username LIKE 'RNDBOT%'`);
      const [[z]] = await charPool.query(`SELECT value FROM ${PB_DB}.playerbots_random_bots WHERE bot = 0 AND event = 'bot_count'`);
      bots.ziel = z ? z.value : null;
    } catch { /* ohne Rechte auf die Playerbots-Datenbank fehlt nur das Ziel */ }
    res.json({ felder, tage, kredit, gold, bots });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// PUT /api/botwirtschaft { schluessel, wert }  – wert null/'' = zurück auf die Datei
router.put('/', requireGMLevel(3), async (req, res) => {
  const { schluessel, wert } = req.body || {};
  const f = NACH_K[schluessel];
  if (!f) return res.status(400).json({ error: 'Unbekannte Einstellung' });
  try {
    await tabelle();
    if (wert === null || wert === '') {
      await charPool.query('DELETE FROM sw_bot_einstellung WHERE schluessel = ?', [schluessel]);
      audit(req, 'botwirtschaft.zuruecksetzen', schluessel);
      return res.json({ success: true });
    }
    let v;
    if (f.art === 'bool') v = (wert === true || wert === 1 || wert === '1' || wert === 'true') ? '1' : '0';
    else {
      const n = Number(wert);
      if (!Number.isInteger(n) || n < f.min || n > f.max) return res.status(400).json({ error: `${f.name}: ganze Zahl von ${f.min} bis ${f.max}` });
      v = String(n);
    }
    await charPool.query(`INSERT INTO sw_bot_einstellung (schluessel, wert, von) VALUES (?, ?, ?)
      ON DUPLICATE KEY UPDATE wert = VALUES(wert), von = VALUES(von)`, [schluessel, v, req.user?.username || '']);
    audit(req, 'botwirtschaft.setzen', `${schluessel}=${v}`);
    res.json({ success: true, wert: v });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

module.exports = router;
