// SW-806: Themen der Seite „Schalter & Baumeister“. Je Thema stehen zusammen:
//   systeme    – Bot-Systeme der Website (SW_SYSTEME in dienste/cms/sw-features.php, schalten Website + sw_bot_einstellung)
//   schalter   – Funktionen aus/beta/an (acore_auth.sw_schalter, Texte in schalter-texte.js)
//   funktionen – Website-Funktionen aus/vorschau/an (SW_SW_FEATURES)
//   fein       – Seite der Verwaltung mit den Feineinstellungen des Themas
// Ein Schalter, der hier fehlt, landet oben unter „Ohne Thema“ – dann hier eintragen (docs/schalter.md, Schritt 1).
// Website-Funktionen ohne Thema stehen weiter unten nach ihren Gruppen.
module.exports = [
  {
    key: 'lebensglut', titel: 'Lebensglut & Kriminalität',
    text: 'Hunger, Schlaf, Armut, Gasthaus, Trunksucht, Diebstahl und Haft – für Bots und Spieler.',
    systeme: ['lebensglut'],
    schalter: ['glut-essen', 'glut-schwaeche', 'trunksucht', 'gasthaus-laut', 'zeitung-gassen'],
    funktionen: ['lebensglut'],
    fein: { seite: 'botwirtschaft', titel: 'Bot-Wirtschaft → Lebensglut' },
  },
  {
    key: 'seelenfaden', titel: 'Seelenfaden, Hüter & Gerüchte',
    text: 'Gefühle, Wünsche und Ziele der Bots, die Menschen hinter den Bot-Konten und der Nachrichtenbus der Gerüchte.',
    systeme: ['seelenfaden', 'hueter'],
    schalter: [],
    funktionen: ['seelenfaden', 'spieler'],
    fein: { seite: 'botwirtschaft', titel: 'Bot-Wirtschaft → Seelenfaden' },
  },
  {
    key: 'belagerung', titel: 'Belagerungen & Karawanen',
    text: 'Angriffe auf Hauptstädte, Handelsfahrten mit Söldnern und Überfällen, Tippspiel und Wachdienst.',
    systeme: ['belagerung'],
    schalter: [],
    funktionen: ['tippspiel', 'wachdienst'],
    fein: null,
  },
  {
    key: 'wirtschaft', titel: 'Wirtschaft & Börse',
    text: 'Auktionshaus-Preise der Bots, Vorräte, Essen und Kredite.',
    systeme: [],
    schalter: ['boerse-klinke', 'boerse-einkauf', 'boerse-lage', 'boerse-horten'],
    funktionen: ['boerse'],
    fein: { seite: 'botwirtschaft', titel: 'Bot-Wirtschaft → Essen, Vorräte, Kredit' },
  },
  {
    key: 'bewegung', titel: 'Bewegung & Wege',
    text: 'Wie Bots laufen, Ziele wählen, fallen und sich Wege merken.',
    systeme: [],
    schalter: ['bots-weiterlaufen', 'halt-diagnose', 'navi-lernen', 'schwerkraft-fallruhe', 'rpg-erreichbar'],
    funktionen: [],
    fein: null,
  },
  {
    key: 'ki', titel: 'KI: Chat, Stimme & Bilder',
    text: 'Wie Bots chatten und sich an Zusagen erinnern, der KI-Ratgeber Cain und die Bilderkennung des Archivs.',
    systeme: [],
    schalter: ['echt-chat', 'echt-stimme', 'feste-feiern', 'verbindlichkeiten', 'fragt-cain', 'stich-erkennung'],
    funktionen: ['fragt_cain', 'bildarchiv'],
    fein: null,
  },
  {
    key: 'gilden', titel: 'Gilden',
    text: 'Bot-Gilden gründen und wachsen lassen.',
    systeme: [],
    schalter: ['gilden'],
    funktionen: ['gildenverwaltung'],
    fein: null,
  },
];
