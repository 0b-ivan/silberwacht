// SW-806: Erklärung je Bot-System für „Schalter & Baumeister“ (Klick auf den Namen). Die Systeme selbst stehen in
// dienste/cms/sw-features.php (SW_SYSTEME); gespeichert wird über die Website (Option sw_systeme) und in der Welt
// (acore_characters.sw_bot_einstellung). Quelle der Texte: Patch-Köpfe und SW_SYSTEME.
const WEBSITE_AUS = 'Website: die zugehörigen Funktionen gehen auf „aus“, ihre Seiten werden Entwürfe (404) und verschwinden aus dem Menü; '
  + 'andere Seiten, Neuigkeiten und die Werkstatt erwähnen das System nicht mehr.';

module.exports = {
  lebensglut: {
    was: 'Jeder Zufallsbot hat eine Glut von 0 bis 100: Kämpfe, Quests, Wege und Tode verbrauchen sie, echte Mahlzeiten und Schlaf '
      + 'im Gasthaus fachen sie an. Aus Gold, Tagesbedarf und Schulden ergibt sich die Lebenslage: knapp, pleite (Pfandleihe, '
      + 'Betteln), verschuldet (Inkasso, Schuldarbeit) bis zum Landstreicher. Dazu Tagwerk, Handel, Stadtgespräch und die '
      + 'Kriminalität mit Diebstahl, Haft, Steckbriefen und Abführen in Ketten. Die Website zeigt das auf der Seite Lebensglut, '
      + 'in den Steckbriefen und im Kurier.',
    aus: 'Im Spiel binnen einer Minute wie vorher: Notration statt Glut, Gasthaus für alle, keine Lebenslagen, kein Betteln, '
      + 'keine Pfandleihe, keine Kriminalität. ' + WEBSITE_AUS,
    an: 'Glut, Lebenslagen und Kriminalität laufen für alle Zufallsbots; Feineinstellungen auf „Bot-Wirtschaft → Lebensglut“.',
    teile: ['Welt', 'Bots', 'Website'],
    tickets: ['SW-392', 'SW-422', 'SW-2'],
    quelle: 'patches/pb/mod-playerbots/0100-lebensglut.patch ff. (0102–0121); Schlüssel Lebensglut.Enable',
  },
  seelenfaden: {
    was: 'Jeder Zufallsbot bekommt ein Wesen (Mut, Geselligkeit, Fleiß, Gier, Neugier und einen Wert wie Ehre oder Reichtum) und '
      + 'ein Gemüt (Laune, Zuversicht, Spaß, Geselligkeit), das auf Tod, Stufe, Quests, Siege und die Lebensglut reagiert. Daraus '
      + 'entstehen Erlebnisse, Lebensziele und der Wille, der entscheidet, was der Bot als Nächstes tut. Über die Gerüchteküche '
      + 'tragen Bots Neuigkeiten weiter.',
    aus: 'Im Spiel binnen einer Minute wie vorher: kein Gemüt, keine Erlebnisse, Ziele und Gerüchte; Bots handeln nach den '
      + 'alten Playerbots-Regeln. Die Hüter-KI geht mit aus, weil sie den Seelenfaden braucht. ' + WEBSITE_AUS,
    an: 'Wesen, Gemüt, Ziele, Wille und Gerüchte laufen; Feineinstellungen auf „Bot-Wirtschaft → Seelenfaden“.',
    teile: ['Welt', 'Bots', 'KI', 'Website'],
    tickets: ['SW-461', 'SW-548', 'SW-2'],
    quelle: 'patches/pb/mod-playerbots/0138–0141 Seelenfaden, 0149 Gerüchteküche; Schlüssel Seelenfaden.Enable',
  },
  hueter: {
    was: 'Hinter jedem Bot-Konto steht ein „Hüter“ – ein Mensch mit eigener Spieler-Karte, den die KI spielt. Er wählt jeden Tag '
      + 'den Charakter, mit dem er sich einloggt, wie lange er spielt und was er vorhat (leveln, farmen, Berufe, Instanz, PvP …), '
      + 'und schlägt Wochenziele vor. Die Website zeigt ihn auf der Seite „Spieler“.',
    aus: 'Im Spiel: Bots loggen sich ein wie bisher, ohne Tagesplan des Hüters. ' + WEBSITE_AUS,
    an: 'Die Hüter planen Einloggen und Vorhaben; Anteil anderer Charaktere unter „Bot-Wirtschaft → Seelenfaden: Hüter“.',
    teile: ['Welt', 'Bots', 'KI', 'Website'],
    tickets: ['SW-76', 'SW-470', 'SW-2'],
    quelle: 'patches/pb/mod-playerbots/0144-seelenfaden-hueter.patch; Schlüssel Seelenfaden.Hueter.Enable',
    hinweis: 'Braucht den Seelenfaden: Ist der aus, bleibt auch die Hüter-KI aus, egal was hier steht.',
  },
  belagerung: {
    was: 'Zwei Dinge in einem Schalter: Belagerungen – Angriffe auf Hauptstädte mit Heerlager und Portal, alle 12–24 Stunden – '
      + 'und Karawanen: Händler der Handelshäuser fahren mit Lasttier und angeheuerten Söldnern zu den neutralen Häfen, '
      + 'unterwegs drohen Überfälle. Auf der Website gehören Tippspiel, Wachdienst und die Stadtwache dazu.',
    aus: 'Karawanen: im Spiel binnen einer Minute keine neuen Handelsfahrten (Fernhandel.Enable). Belagerungen: erst ab dem '
      + 'nächsten Weltstart keine mehr (CitySiege.Enabled ist eine Startkonfiguration). ' + WEBSITE_AUS,
    an: 'Belagerungen und Karawanen laufen; Belagerungen nach dem nächsten Weltstart, wenn sie vorher aus waren.',
    teile: ['Welt', 'Bots', 'Website'],
    tickets: ['SW-38', 'SW-464', 'SW-2'],
    quelle: 'patches/pb/mod-playerbots/0069–0073 (Fernhandel, Karawanen); mod_city_siege; Schlüssel Fernhandel.Enable, CitySiege.Enabled',
  },
};
