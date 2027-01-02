// SW-802 (Epic SW-592): Erklärung je Schalter für die Seite „Schalter & Baumeister“.
// Abgeleitet aus den Patch-Köpfen, dem Code und docs/schalter.md – nichts dazuerfunden. Fehlt ein Schalter hier, zeigt die
// Seite „noch nicht beschrieben“ (offen). Neuer Schalter = neuer Eintrag hier im selben Commit wie der Code.
//
// Felder: kurz (eine Zeile in der Tabelle), was (genaue Erklärung), aus / beta / an (was bei der Stufe passiert),
// teile (betroffene Teile), tickets, quelle (Datei im Repo), hinweis (optional, z. B. Messwerte oder Besonderheiten).
//
// Allgemeine Regel für „beta“ (Kern-Patch azerothcore 0015, SwSchalter::Gilt): Für einen echten Spieler gilt der Schalter,
// wenn sein Konto Baumeister ist; für einen Zufallsbot, wenn GUID % 100 < Bot-Anteil (Spalte „Bots bei beta“, fest je Bot).
// Die Notbremse (SwSchalter.Notbremse = 1) macht jeden Schalter zu „aus“.

const BETA_BOT = 'Nur Zufallsbots im Bot-Anteil (Spalte „Bots bei beta“, fest nach GUID) bekommen das Neue, alle anderen den alten Weg.';
const BETA_SPIELER = 'Nur Baumeister (Beta-Spieler) bekommen das Neue, alle anderen den alten Weg.';

module.exports = {
  'bots-weiterlaufen': {
    kurz: 'Bots bleiben am Ende eines Laufwegs nicht mehr 1–3 s stehen.',
    was: 'Außerhalb des Kampfs denkt die Bot-KI nur alle 1–3 s nach. Endete ein Lauf dazwischen, stand der Bot bis zum nächsten Nachdenken still. '
      + 'Mit dem Schalter weckt die Welt die KI sofort, wenn ein Lauf auf einem gezielten Weg endet (Navi-Reise; RPG: Grindplatz, Lager, Quest, Sammeln, Flug); '
      + 'bis 4 s danach schläft sie höchstens 300 ms. Schlendern, Rast, Leerlauf und Kampf bleiben unverändert.',
    aus: 'Bots warten wie bisher bis zum nächsten Nachdenken (1–3 s Stillstand am Wegpunkt).',
    beta: BETA_BOT,
    an: 'Alle Zufallsbots laufen auf gezielten Wegen ohne Halt weiter.',
    teile: ['Welt', 'Bots'],
    tickets: ['SW-692'],
    quelle: 'patches/pb/mod-playerbots/0166-sw-bots-weiterlaufen.patch',
    hinweis: 'Messung 11.12. (beta 50 %): Halts ≥ 0,7 s auf gezielten Wegen 6,1 → 2,3 je Bot, Stillstand je Bot 24 → 14 s.',
  },
  'halt-diagnose': {
    kurz: 'Messung: schreibt jeden kurzen Halt laufender Bots in eine CSV-Datei (nur zur Fehlersuche).',
    was: 'Reines Messwerkzeug: Für jeden Halt eines Bots zwischen zwei Läufen schreibt die Welt eine Zeile nach <LogsDir>/halt-diagnose.csv – Dauer, '
      + 'Zustände während des Halts (Navi, RPG, Bewegungserzeuger, KI-Wartezeit), die letzten Aktionen davor und die Aktionen währenddessen. '
      + 'Halts über 60 s werden einmal als „lang“ markiert. Daraus entstand „bots-weiterlaufen“. Am Spiel ändert sich nichts.',
    aus: 'Keine Messung, keine Datei (Normalzustand).',
    beta: 'Gemessen werden nur Zufallsbots im Bot-Anteil.',
    an: 'Gemessen werden alle Zufallsbots – die Datei wächst schnell.',
    teile: ['Welt', 'Bots', 'Logs'],
    tickets: ['SW-692'],
    quelle: 'patches/pb/mod-playerbots/0165-sw-halt-diagnose.patch',
    hinweis: 'Nur für Messungen einschalten und danach wieder auf „aus“. Laut Patch soll die Messung später entfernt werden.',
  },
  'navi-lernen': {
    kurz: 'Navi-Gedächtnis: Bots merken sich Hänger und echte Reisezeiten je Fußweg.',
    was: 'Bots merken sich je Fußweg des Wegenetzes, wie es dort lief: Durchgänge, Hänger und die echte gegen die geschätzte Reisezeit. '
      + 'Wo es oft hängt oder deutlich länger dauert, rechnet das Navi den Weg teurer (nie billiger) und plant künftig drumherum. '
      + 'Die Erfahrung verblasst mit einer Halbwertszeit, damit behobene Stellen wieder freikommen. Gespeichert in acore_characters.sw_navi_kante.',
    aus: 'Nichts wird gelernt oder gespeichert, das Navi plant nur nach dem Wegenetz.',
    beta: BETA_BOT,
    an: 'Alle Zufallsbots lernen und planen mit der gesammelten Erfahrung.',
    teile: ['Welt', 'Bots', 'DB (Charaktere)'],
    tickets: ['SW-611'],
    quelle: 'patches/pb/mod-playerbots/0153-sw-navi-gedaechtnis.patch',
  },
  'feste-feiern': {
    kurz: 'Bots kennen laufende Feste, reden darüber, feiern mit und machen Fest-Quests.',
    was: 'Läuft ein Weltereignis wie Winterhauch oder der Dunkelmond-Jahrmarkt, steht es mit Ende und Ort im Jetzt-Blatt der Bots (beide Chats) '
      + 'und kommt im Stadtgespräch vor, ohne zusätzliche KI-Anfragen. Freie Bots besuchen Festplätze ihrer Fraktion und Stufe (höchstens 80 zugleich, '
      + '20 je Ort), schauen sich um, tanzen und treiben das passende Festspiel: Schneebälle, Feuerwerk, Blüten, Kostüme. Sie nehmen Fest-Quests an, '
      + 'bei denen man hingeht, redet oder Mitgegebenes abliefert, und werfen den Gutschein vom Jahrmarkt nicht mehr weg. Nicht dabei: Sammel-, '
      + 'Kampf- und Geschicklichkeits-Quests der Feste. Stellschrauben: Lebensglut.Fest.*.',
    aus: 'Bots wissen nichts von laufenden Festen, besuchen sie nicht und lehnen Fest-Quests ab.',
    beta: BETA_BOT,
    an: 'Alle Zufallsbots feiern mit.',
    teile: ['Welt', 'Bots', 'KI-Chat'],
    tickets: ['SW-902'],
    quelle: 'patches/pb/mod-playerbots/0175-sw-feste-feiern.patch',
  },
  'rpg-erreichbar': {
    kurz: 'Bots wählen beim Umherziehen und bei Questgebern nur Ziele, zu denen ein Weg führt.',
    was: 'Bots wählten beim Umherziehen und bei Questgebern auch NPCs ohne Weg (z. B. eine Wache auf dem Dach in Dolanaar), liefen bis ans Ende '
      + 'des Teilwegs und blieben dort stehen – Gruppen standen dann bis zu 15 min. Mit dem Schalter nimmt der Bot nur Ziele, zu denen das '
      + 'Wegenetz einen vollständigen Weg findet (von bis zu 4 zufälligen Kandidaten der erste erreichbare). Sicherheitsnetz: Wer ein Ziel zu '
      + 'lange nicht erreicht, lässt es fallen; das Ziel bleibt für diesen Bot eine Weile gesperrt.',
    aus: 'Alter Weg: Ziele werden ohne Wegprüfung gewählt.',
    beta: BETA_BOT,
    an: 'Alle Zufallsbots prüfen die Erreichbarkeit.',
    teile: ['Welt', 'Bots'],
    tickets: ['SW-626'],
    quelle: 'patches/pb/mod-playerbots/0155-sw-rpg-erreichbar.patch',
  },
  'schwerkraft-fallruhe': {
    kurz: 'Ein Sturz wird zu Ende gefallen: die Bot-KI ruht während der Fallzeit.',
    was: 'Beginnt ein Bot zu fallen, ruht seine KI für die berechnete Fallzeit + 150 ms. Vorher brach die KI den Sturz oft sofort ab, und der '
      + 'nächste Lauf startete mitten in der Luft (Bots „hingen“ sichtbar über dem Boden). Der Rest des Patches (fremde Läufe in der Spur, '
      + 'Meldung „Fremdlauf endet in der Luft“) hängt nicht an diesem Schalter, sondern an Playerbots.SwSchwerkraft.Fremdlauf.',
    aus: 'Der Fallruhe-Teil läuft nicht; die KI darf einen Sturz wie bisher abbrechen.',
    beta: BETA_BOT + ' Der Echtheitswächter vergleicht Beta-Bots mit dem Rest.',
    an: 'Alle Zufallsbots fallen zu Ende.',
    teile: ['Welt', 'Bots'],
    tickets: ['SW-664'],
    quelle: 'patches/pb/mod-playerbots/0164-sw-schwerkraft-fremdlauf.patch',
  },
  'glut-essen': {
    kurz: 'Lebensglut für Spieler: Glut steigt laufend beim Essen/Trinken, Wert nach Güte, Alkohol im Gasthaus.',
    was: 'Neue Essensregel der Lebensglut für echte Spieler: Beim Essen/Trinken steigt die Glut jede Sekunde, solange die Aura liegt '
      + '(wer früher aufsteht, bekommt den Teil bis dahin). Essen und Trinken laufen getrennt und gleichzeitig, ohne 10-Minuten-Sperre. '
      + 'Glut je Mahlzeit nach Gegenstandsstufe (15 bis 40 Punkte), „Wohlgenährt“-Essen +50 %, Trinken 70 %; Abnahme je Mahlzeit seit dem '
      + 'Schlaf 100/80/60/40/25 %. Alkohol gibt nur im Gasthaus oder in der Hauptstadt 5 Punkte (höchstens alle 5 min). '
      + 'Meldungen zu Beginn und Ende der Mahlzeit, das Addon zeigt den Anstieg, .glut erklärt die Regel.',
    aus: 'Alte Regel: jede Mahlzeit binnen 10 min nach der letzten wird still verworfen (Essen wirkte für Spieler oft gar nicht).',
    beta: BETA_SPIELER,
    an: 'Alle Spieler essen nach der neuen Regel.',
    teile: ['Welt', 'Spieler', 'Addon'],
    tickets: ['SW-628', 'SW-630'],
    quelle: 'patches/pb/mod-playerbots/0156-sw-glut-essen-laufend.patch, 0157-sw-glut-guete-schwaeche.patch',
  },
  'glut-schwaeche': {
    kurz: 'Lebensglut für Spieler: bei erloschener Glut langsamer zu Fuß und weniger Erfahrung.',
    was: 'Sinkt die Glut eines Spielers auf 0, gilt er als erloschen: zu Fuß 15 % langsamer (sichtbarer Debuff „Abkühlen“), 25 % weniger '
      + 'Erfahrung, kein Glut-Bonus. Frei erst ab Glut 10. Beritten, auf Flugrouten, in Fahrzeugen und tot keine Bremse. Meldungen beim '
      + 'Erlöschen und Erholen, .glut zeigt die Erschöpfung. Beim Ausloggen und beim Umschalten auf „aus“ wird die Schwäche abgenommen.',
    aus: 'Keine Strafe bei Glut 0 (ursprüngliche Entscheidung vom 04.12.).',
    beta: BETA_SPIELER,
    an: 'Alle Spieler werden bei Glut 0 geschwächt.',
    teile: ['Welt', 'Spieler'],
    tickets: ['SW-630'],
    quelle: 'patches/pb/mod-playerbots/0157-sw-glut-guete-schwaeche.patch',
    hinweis: 'Die Schwäche ist eine Entscheidung des Users vom 09.12. (vorher „keine Strafe“).',
  },
  'trunksucht': {
    kurz: 'Zufallsbots können trunksüchtig werden: gefährdet → Trinker → Penner → Ruhestand.',
    was: 'Arme Bots mit anfälligem Gemüt können abrutschen (Chance je Heimatstadt nach Elend, Marktlage und Belagerung): gefährdet (72 Std.) → '
      + 'Trinker (96 Std., zieht in die Stadt) → Penner (168 Std., kein Questen/Jagen, sitzt in Lumpen, bettelt, pöbelt echte Spieler in 8 m '
      + 'an, höchstens 1×/Tag je Spieler) → Endstadium: der Bot geht in den Ruhestand und Neulinge füllen nach. Selten werden Bots trocken '
      + '(Spende eines echten Spielers, Gilde, Priester), Entzug 72 Std., danach 14 Tage geschützt. Ereignisse stehen in der Chronik, Tabelle '
      + 'acore_characters.sw_bot_sucht, Konsole .trunksucht.',
    aus: 'Kein Tagesablauf, keine Sucht; alle Haken (Gasthaus, RPG, Lumpen, Login) sind wirkungslos.',
    beta: 'Der Tagesablauf läuft (sofern die Lebensglut an ist), aber nur Zufallsbots im Bot-Anteil können süchtig werden.',
    an: 'Alle Zufallsbots können süchtig werden.',
    teile: ['Welt', 'Bots', 'DB (Charaktere)', 'Chronik'],
    tickets: ['SW-631'],
    quelle: 'patches/pb/mod-playerbots/0158-sw-trunksucht.patch',
    hinweis: 'Endstadium nimmt Bots dauerhaft aus dem Pool (sw_bot_abgeschaltet, Grund „trunk“).',
  },
  'gasthaus-laut': {
    kurz: 'Wirtshauslärm: Ist ein echter Spieler im Gasthaus, reden die Bots dort hörbar.',
    was: 'Steht ein echter Spieler in einer Gaststube, führen die Bots dort Gespräche mit 2–4 Beteiligten, rufen nach dem Wirt, stoßen im Chor an, '
      + 'erzählen Witze, würfeln, klagen; spät Lieder und Lallen, nachts Schnarchen; Begrüßung beim Hereinkommen; Neuigkeiten aus Belagerung, '
      + 'Markt, Kopfgeld, Taschendieben und Pennern. Takt je nach Tageszeit (Tag 40–80 s, Abend 20–40 s, spät 15–35 s, Nacht 2–5 min). '
      + 'Nur Worte und Gesten, Umkreis 25 m.',
    aus: 'Bots im Gasthaus bleiben still wie bisher.',
    beta: 'Nur wenn ein Baumeister im Gasthaus steht, wird es laut.',
    an: 'Für jeden echten Spieler im Gasthaus.',
    teile: ['Welt', 'Bots', 'Spieler'],
    tickets: ['SW-658'],
    quelle: 'patches/pb/mod-playerbots/0161-sw-wirtshauslaerm.patch',
  },
  'echt-chat': {
    kurz: 'Bots chatten menschlicher: Antwortquote, Tippzeit, kurze Sätze, eigener Schreibstil.',
    was: 'Bots antworteten so schnell, wie das Modell rechnet, fast immer und in langen, fehlerfreien Sätzen. Mit dem Schalter: Antwortquote auf '
      + 'direkte Ansprache, Rederecht (nicht alle Bots antworten auf dieselbe Nachricht), Lese- und Tippzeit nach Zeichenzahl, Längenbudget '
      + '35/55/80 Zeichen, Schreibstil je Spielerkarte (Kleinschrift, wenig Satzzeichen, Abkürzungen, seltene Tippfehler), keine *Sternchen*, '
      + 'Sperre für wiederholte Wendungen. Gilt für mod-ollama-chat und pbc. Stellschrauben „EchtChat.*“ in sw_bot_einstellung.',
    aus: 'Alter Chat: sofortige, fast immer gegebene Antworten in vollen Sätzen.',
    beta: 'Gilt, wenn der beteiligte echte Spieler Baumeister ist; ohne Spieler (Bot unter Bots) für Bots im Bot-Anteil.',
    an: 'Für alle Gespräche.',
    teile: ['Welt', 'Bots', 'Chat-KI'],
    tickets: ['SW-650', 'SW-647'],
    quelle: 'patches/pb/mod-ollama-chat/0012-sw-echt-chat.patch, patches/pb/mod-pbc/0024-sw-echt-chat.patch',
    hinweis: 'Die Frage „seid ihr Bots?“ wird immer beantwortet (KI-VO Art. 50) – nie durch Quote, Rederecht oder Sperre unterdrückt.',
  },
  'echt-stimme': {
    kurz: 'Eine Stimme: Jetzt-Blatt je Bot – die Chat-KI weiß, wo der Bot ist, was er tut und was er zugesagt hat.',
    was: 'Die Welt bündelt alle 20 s je Bot ein „Jetzt-Blatt“: Ort, Tätigkeit samt Grund, Laune, offene Zusage/Termin, Tagesziel, Gruppe, die '
      + 'letzten wichtigen Erlebnisse, Lebensglut und zuletzt Gesagtes. Daraus bekommt die Chat-KI (pbc und ollama-chat) einen kurzen [JETZT]-Block, '
      + 'damit Chat und Körper zusammenpassen. Sagt ein Bot „bin gleich in IF“, reist er auch wirklich hin; schafft er es nicht, sagt er das ehrlich. '
      + 'Tabelle acore_characters.sw_bot_jetzt, Konsole „.playerbots rndbot jetzt …“.',
    aus: 'Kein Blatt, kein Block, kein Wort-Folgen, keine Tabelle – nur ein Flag wird einmal je Minute geprüft.',
    beta: 'Für Bots im Bot-Anteil oder wenn ein Baumeister der Gesprächspartner ist.',
    an: 'Für alle Zufallsbots.',
    teile: ['Welt', 'Bots', 'Chat-KI', 'DB (Charaktere)'],
    tickets: ['SW-651', 'SW-647'],
    quelle: 'patches/pb/mod-playerbots/0163-sw-echt-stimme-jetzt-blatt.patch, patches/pb/mod-pbc/0025-sw-echt-stimme-jetzt.patch',
  },
  'verbindlichkeiten': {
    kurz: 'Bots halten ihr Wort: Zusagen im Chat werden geprüft, eingehalten oder ehrlich abgesagt.',
    was: 'Die Chat-KI bekommt vor der Antwort die Lage des Bots (Ort, Reisezeit zum Spieler und zu Treffpunkten, Hindernisse, laufende Zusage). '
      + 'Zusagen („ich komme“, „ich helfe“, Duell, Treffen, Termin mit Uhrzeit, Dungeon) werden hart geprüft: zu weit oder unmöglich → ehrliche '
      + 'Absage mit Ort. Gehalten wird echt: Anreise per Navi, Einladung, Führung; zum Termin loggt der Bot rechtzeitig ein und hält sich frei. '
      + 'Jede Zusage steht in acore_characters.sw_verbindlichkeit (offen/unterwegs/gehalten/gebrochen/versetzt/abgesagt/verfallen).',
    aus: 'Bots sagen im Chat zu wie bisher, ohne Prüfung und ohne Folgen.',
    beta: 'Gilt nach dem beteiligten echten Spieler: nur wenn er Baumeister ist.',
    an: 'Für alle Spieler.',
    teile: ['Welt', 'Bots', 'Chat-KI', 'DB (Charaktere)'],
    tickets: ['SW-585', 'SW-597', 'SW-587'],
    quelle: 'modules/pb/mod-sw-verbindlichkeiten/README.md',
  },
  'fragt-cain': {
    kurz: '„Fragt Cain“: KI-Ratgeber im Spiel – Fragen aus dem Addon-Fenster, Antwort von der Website.',
    was: 'Im Addon-Fenster „Fragt Cain“ stellen Spieler Fragen zu Spiel, Quests und Lore. Die Frage landet in acore_characters.sw_cain_frage, '
      + 'die Website beantwortet sie (Wissensdatenbank, bei Bedarf KI; Tagesgrenze für KI-Antworten) und die Welt schickt die Antwort ins '
      + 'Fenster zurück. Daumen hoch/runter je Antwort.',
    aus: 'Das Skript nimmt keine Fragen an; das Addon-Fenster bekommt „aus“ zurück.',
    beta: BETA_SPIELER,
    an: 'Alle Spieler können Cain fragen.',
    teile: ['Welt (Lua)', 'Website', 'Addon', 'KI'],
    tickets: ['SW-599', 'SW-602'],
    quelle: 'lua_scripts/Wissensdatenbank/FragtCain.lua, dienste/cms/features/fragt_cain.php',
  },
  'gilden': {
    kurz: 'Bot-Gilden entstehen nach und nach per Urkunde (Mindeststufe, Tagesgrenze, langsames Wachstum).',
    was: 'Bots gründen Gilden selbst: Sie gehen zum Gildenmeister, kaufen die Urkunde, sammeln Unterschriften und reichen sie ein. Erst ab Stufe 10, '
      + 'weltweit höchstens 3 Urkunden in 24 Std. (offene Bot-Urkunden zählen mit), kein geschenktes Gold fürs Wappen (ohne 10 g bleibt die Gilde '
      + 'ohne Wappen). Bot-Gilden laden höchstens bis zur Höchstgröße ein, je Gilde eine Einladung alle 60 min. Gilden echter Spieler wie bisher.',
    aus: 'Playerbots-Weg ohne Bremsen: Gründen ab Stufe 1, Einladen ohne Grenze, Gold fürs Wappen wird dazugelegt.',
    beta: BETA_BOT,
    an: 'Für alle Zufallsbots; die Einladungsbremse gilt dann für jeden einladenden Bot einer Bot-Gilde.',
    teile: ['Welt', 'Bots'],
    tickets: ['SW-740'],
    quelle: 'patches/pb/mod-playerbots/0168-sw-gilden-gruenden.patch, 0170-sw-gilden-gildenmeister.patch, 0172-sw-gilden-bremse.patch',
    hinweis: 'Unabhängig vom Schalter (Konfiguration): keine 20 Startgilden mehr beim Weltstart, Bots gründen selbst (Strategie +guild).',
  },
  'boerse-klinke': {
    kurz: 'Börse: Preise dürfen auch steigen – unterboten wird erst bei echtem Überangebot.',
    was: 'Bisher unterbot jeder Bot-Verkäufer schon bei ausgeglichenem Markt, der Preis kannte nur eine Richtung und blieb am eingebauten Boden '
      + '(35 % des Grundwerts) liegen. Mit dem Schalter hält ein ausgeglichener Markt den Preis, unterboten wird erst unter 95 % Nachfrage, '
      + 'und Preiserhöhungen runden auf (mindestens 1 Kupfer).',
    aus: 'Alter Weg der Börse.',
    beta: BETA_BOT,
    an: 'Für alle Bot-Verkäufer.',
    teile: ['Welt', 'Bots', 'Auktionshaus'],
    tickets: ['SW-640'],
    quelle: 'patches/pb/mod-playerbots/0160-sw-boerse-markt.patch',
  },
  'boerse-einkauf': {
    kurz: 'Börse: Einkaufsliste der Bots nach Preis/Wert statt Gegenstandsstufe, Kurs gedeckelt.',
    was: 'Bots kaufen nach Preis und Wert statt nach Gegenstandsstufe ein, mit Deckel; der Kurs je Ware wird auf höchstens 250 % des Grundwerts '
      + 'geklemmt (Anlass: die Leder-Blase am 05.12.).',
    aus: 'Alter Weg der Börse.',
    beta: BETA_BOT + ' Der Kurs-Deckel je Haus gilt schon ab „beta“ für alle Abschlüsse (dort gibt es keinen einzelnen Bot).',
    an: 'Für alle Bots.',
    teile: ['Welt', 'Bots', 'Auktionshaus'],
    tickets: ['SW-640'],
    quelle: 'patches/pb/mod-playerbots/0160-sw-boerse-markt.patch',
  },
  'boerse-lage': {
    kurz: 'Börse: Ereignisse wirken auf die Menge (Kriegsvorrat) und auf Hersteller.',
    was: 'Die Lage wirkt auf Mengen statt nur auf die Warenwahl: Im Krieg wollen Bots mehr Verbände und Tränke im Gepäck (Kriegsvorrat, '
      + 'vorher verwarf der Vorratsfilter solche Käufe). Hersteller unterbieten gefragte Ware (Verbände, Tränke) nicht mehr, und in der Panik '
      + 'stellen Handwerker weniger her und kaufen weniger Zutaten.',
    aus: 'Alter Weg der Börse.',
    beta: BETA_BOT,
    an: 'Für alle Bots.',
    teile: ['Welt', 'Bots', 'Auktionshaus'],
    tickets: ['SW-640'],
    quelle: 'patches/pb/mod-playerbots/0160-sw-boerse-markt.patch',
  },
  'boerse-horten': {
    kurz: 'Börse: Selbst behaltener Vorrat zählt nicht als Handelsposition, Händlerware nie über Händlerpreis.',
    was: 'Selbst hergestellte Waren, die ein Bot als Vorrat behält (z. B. Verbände), gelten nicht mehr als offene Handelsposition '
      + '(Live 09.12.: 811 Sanitäter-Positionen, Nachtspuk „Bots horten“). Ware, die auch beim Händler zu haben ist, kostet nie mehr als dort.',
    aus: 'Alter Weg der Börse.',
    beta: BETA_BOT,
    an: 'Für alle Bots.',
    teile: ['Welt', 'Bots', 'Auktionshaus'],
    tickets: ['SW-640', 'SW-380'],
    quelle: 'patches/pb/mod-playerbots/0160-sw-boerse-markt.patch',
  },
  'stich-erkennung': {
    kurz: 'Bildarchiv: Zeitungsstiche nachts durch die Bilderkennung schicken (Schlagworte + Titel).',
    was: 'Zeitungsstiche kommen nur mit internen Schlagworten ins Bildarchiv. Die Bilderkennung (wie bei eingesandten Bildern) ergänzt sichtbare '
      + 'Schlagworte (Erweiterung, Volk, Klasse, Ort, Motiv) und einen deutschen Titel. Nachts höchstens 30 Bilder; von Hand jederzeit mit '
      + '„wp sw-bildarchiv erkennen“.',
    aus: 'Keine nächtliche Erkennung.',
    beta: 'Wie „an“: ein Nachtlauf hat keinen Spieler, für den Beta gelten könnte.',
    an: 'Nächtliche Erkennung läuft.',
    teile: ['Website', 'KI'],
    tickets: ['SW-760'],
    quelle: 'dienste/cms/sw-bildarchiv.php',
    hinweis: 'Kostet KI-Aufrufe (Bilderkennung).',
  },
  'zeitung-gassen': {
    kurz: 'Zeitung: Festtafel und Polizeibericht der Stadtwache im Azeroth-Build und am Sonntag, dazu Taschendieb-Geschichten.',
    was: 'Seit der tägliche Kurier ruht, erschienen „Gassen und Gasthäuser“ nirgends mehr. Mit dem Schalter bekommt der Build (Mo–Sa) '
      + 'die Tafel „Feste und Turniere“ und den „Polizeibericht der Stadtwache“ (24 h), der Sonntag den „Polizeibericht der Woche“; '
      + 'dazu die Geschichte „Taschendiebe“ bzw. „Stadtwache greift durch“ in der Themenmischung. Alles ohne KI aus den Daten der Lebensglut.',
    aus: 'Keine Festtafel, kein Polizeibericht, keine Taschendieb-Geschichten.',
    beta: 'Nur in Entwürfen (wp sw-build … --entwurf) – zum Gegenlesen vor der Ausgabe.',
    an: 'In allen Ausgaben. Schon gedruckte Ausgaben behalten ihre Kästen, auch wenn der Schalter später wieder aus ist.',
    teile: ['Website', 'Zeitung'],
    tickets: ['SW-632'],
    quelle: 'dienste/cms/features/lebensglut.php (Abschnitt D)',
    hinweis: 'Echte Spieler als Opfer bleiben namenlos, Täter sind immer Bots.',
  },
};
