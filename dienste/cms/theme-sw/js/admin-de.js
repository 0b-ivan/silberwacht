/*
 * Deutsche Texte für die Spielerseiten von acore-cms (Charaktere, Befreien, Post, Sicherheit).
 * acore-cms hat dafür keine Übersetzungsdatei und baut vieles erst per Skript zusammen; deshalb wird
 * der Text auf der Seite ersetzt – beim Laden und bei jeder späteren Änderung (MutationObserver).
 */
(function () {
  'use strict';
  if (!/page=acore-|page=mycred|\/index\.php|\/wp-admin\/?$|profile\.php/.test(location.href)) return;

  var EXACT = {
    // Charaktere
    'Order Character Screen': 'Reihenfolge der Charakterauswahl',
    'Change the order in which your characters appear in the in-game selection screen by dragging them into your preferred position.':
      'Zieh deine Charaktere in die gewünschte Reihenfolge – so erscheinen sie dann im Spiel in der Charakterauswahl.',
    'Save Order': 'Reihenfolge speichern', 'Reset Order': 'Zurücksetzen', 'Export All': 'Alle exportieren', 'Export': 'Exportieren',
    'Confirm': 'Bestätigen', 'Cancel': 'Abbrechen', 'Banned': 'Gesperrt', 'Ban': 'Sperre', 'Starts upon login': 'Beginnt beim Einloggen',
    'DD-MM-YYYY at HH:MM': 'TT-MM-JJJJ um HH:MM', '⚠️ Character Export (PDUMP)': '⚠️ Charakter exportieren (PDUMP)',
    // Befreien
    'Unstuck': 'Charakter befreien',
    'Unstuck your characters and teleport them to the hearthstone location':
      'Steckt ein Charakter fest? Hier bringst du ihn zum Ort seines Ruhesteins zurück.',
    'Unstuck is on cooldown': 'Erst nach Ablauf der Wartezeit wieder möglich',
    // Post
    'Mail Return': 'Post zurückholen', 'Select Character:': 'Charakter wählen:', 'Unread Sent Mails': 'Ungelesene gesendete Post',
    'You can return sent mails that have not yet been read by the recipient in this page. Select the character, the sent mail and hit return.':
      'Hier holst du Briefe zurück, die der Empfänger noch nicht gelesen hat: Charakter wählen, Brief wählen, „Zurückholen“.',
    'No unread sent mails found for this character.': 'Dieser Charakter hat keine ungelesene gesendete Post.',
    'Loading...': 'Lädt …', 'Return': 'Zurückholen', 'Returning...': 'Wird zurückgeholt …', 'Failed to load mails.': 'Post konnte nicht geladen werden.',
    // Sicherheit
    'Scroll of Resurrection': 'Rückkehr-Bonus', 'Overview': 'Überblick', 'How It Works': 'So funktioniert es', 'Eligibility': 'Anspruch',
    'Scroll Status': 'Status', 'Your Account Status': 'Dein Konto', 'Eligible': 'Berechtigt', 'Not Eligible': 'Noch nicht berechtigt',
    'Enrolled': 'Aktiv', 'Not Enrolled': 'Nicht aktiv', 'Bonus Expires': 'Bonus endet', 'Last Character Logout': 'Zuletzt ausgeloggt',
    'Player Commands': 'Befehle im Spiel', 'Command': 'Befehl', 'Description': 'Beschreibung', 'No characters found': 'Keine Charaktere gefunden',
    'Unable to retrieve account information.': 'Kontodaten konnten nicht geladen werden.',
    'If you have been away for long enough, your account becomes eligible for the bonus.': 'Warst du lange genug weg (30 Tage), bekommst du bei der Rückkehr einen Bonus.',
    'When you log in, the system checks how long your account has been inactive.': 'Beim Einloggen prüft der Server, wie lange dein Konto nicht aktiv war.',
    'The bonus lasts for a set number of days from your first eligible login.': 'Der Bonus gilt 14 Tage ab deinem ersten Login nach der Pause.',
    'Once the duration expires, the bonus stops automatically.': 'Danach endet er von selbst.',
    'Toggle the rested XP bonus on or off for your character (already earned XP is kept)': 'Bonus für deinen Charakter ein- oder ausschalten (schon erhaltene Erfahrung bleibt)',
    'View your scroll eligibility status, last logout date, and bonus expiration': 'Zeigt, ob du berechtigt bist, wann du zuletzt da warst und wann der Bonus endet',
    'Item Restoration': 'Gegenstände wiederherstellen', 'Deleted Items': 'Gelöschte Gegenstände', 'Select Character:': 'Charakter wählen:',
    'Select a character to view their deleted items. Restored items are sent to the mailbox.':
        'Wähle einen Charakter, um seine verkauften oder zerstörten Gegenstände (ab „selten“, bis 30 Tage) zu sehen. Wiederhergestellte Gegenstände kommen per Post.',
    'There are no items to recover for the selected character.': 'Für diesen Charakter gibt es nichts wiederherzustellen.',
    'No characters found.': 'Keine Charaktere gefunden.', 'Restore': 'Wiederherstellen',
    'Security': 'Sicherheit', 'Password': 'Passwort', 'Password last updated:': 'Passwort zuletzt geändert:', 'Never': 'Noch nie',
    'Set New Password': 'Neues Passwort festlegen', 'Current Password': 'Aktuelles Passwort', 'New Password': 'Neues Passwort',
    'Maximum 16 characters.': 'Höchstens 16 Zeichen (Grenze des Spielservers).', 'Confirm New Password': 'Neues Passwort bestätigen',
    'Save Password': 'Passwort speichern', 'Two-Factor Authentication': 'Zwei-Faktor-Anmeldung',
    'Two-Factor Authentication plugin is not active.': 'Für die Website ist die Zwei-Faktor-Anmeldung nicht eingerichtet.',
    'Website': 'Website', 'In-game': 'Im Spiel', 'Disabled': 'Aus', 'Enabled': 'An', 'Type:': 'Art:', 'Digits:': 'Stellen:',
    'Algorithm:': 'Verfahren:', 'Interval:': 'Intervall:', '30 seconds': '30 Sekunden', 'Time-based (TOTP)': 'zeitbasiert (TOTP)',
    'Your 2FA key': 'Dein 2FA-Schlüssel', 'Enable In-game 2FA': 'Zwei-Faktor-Anmeldung im Spiel einschalten',
    'Disable In-game 2FA': 'Zwei-Faktor-Anmeldung im Spiel ausschalten',
    'Scan this QR code with your authenticator app - or add the key by hand - then enter the 6-digit code it gives you.':
      'Scanne den QR-Code mit deiner Authenticator-App (oder gib den Schlüssel von Hand ein) und trag dann den 6-stelligen Code ein.',
    'Adding it by hand? Time-based (TOTP), 6 digits, SHA1, 30 seconds.': 'Von Hand? Zeitbasiert (TOTP), 6 Stellen, SHA1, 30 Sekunden.',
    'If your app asks for these settings when you add the key manually, use:': 'Fragt deine App beim Eintragen von Hand nach Einstellungen, nimm diese:',
    'Recent Connections': 'Letzte Verbindungen', 'No connections recorded yet.': 'Noch keine Verbindungen aufgezeichnet.',
    'Go to Security page to re-enable →': 'Zur Sicherheitsseite, um sie wieder einzuschalten →',
    // myCred (Ruhmespunkte-Verlauf; für myCred gibt es kein deutsches Sprachpaket)
    'All': 'Alle', 'Today': 'Heute', 'Yesterday': 'Gestern', 'This Week': 'Diese Woche', 'This Month': 'Dieser Monat',
    'Bulk Actions': 'Mehrfachaktionen', 'Apply': 'Übernehmen', 'Show all references': 'Alle Arten', 'Descending': 'Neueste zuerst',
    'Ascending': 'Älteste zuerst', 'Filter': 'Filtern', 'search log entries...': 'Einträge durchsuchen …', 'Search Log': 'Suchen',
    'Reference': 'Art', 'Date': 'Datum', 'Entry': 'Eintrag', 'Website Registration': 'Registrierung auf der Website',
    'Logging in': 'Tägliche Anmeldung', 'Website Visit': 'Besuch der Website', 'WooCommerce Purchase': 'Einkauf im Shop',
    'Store Purchase': 'Einkauf im Shop', 'WooCommerce Refund': 'Erstattung', 'No entries found': 'Keine Einträge gefunden',
    'Delete': 'Löschen', 'Export': 'Exportieren',
    // allgemein
    'Dashboard': 'Übersicht', 'Balances': 'Guthaben', 'Characters': 'Charaktere', 'Character': 'Charakter', 'Online': 'Online', 'Offline': 'Offline', 'Save': 'Speichern',
  };
  var RACE = { 'Human': 'Mensch', 'Orc': 'Orc', 'Dwarf': 'Zwerg', 'Night Elf': 'Nachtelf', 'Undead': 'Untoter', 'Tauren': 'Tauren',
    'Gnome': 'Gnom', 'Troll': 'Troll', 'Blood Elf': 'Blutelf', 'Draenei': 'Draenei' };
  var CLS = { 'Warrior': 'Krieger', 'Paladin': 'Paladin', 'Hunter': 'Jäger', 'Rogue': 'Schurke', 'Priest': 'Priester',
    'Death Knight': 'Todesritter', 'Shaman': 'Schamane', 'Mage': 'Magier', 'Warlock': 'Hexenmeister', 'Druid': 'Druide' };
  var PATTERNS = [
    [/^Level (\d+)$/i, 'Stufe $1'],
    [/^Banned for: (.+)$/, 'Gesperrt für: $1'],
    [/^Muted for:? (.+)$/, 'Stummgeschaltet für: $1'],
    [/^Ends: (.+) at (.+)$/, 'Endet: $1 um $2'],
    [/^Your IPv4: (.+)$/, 'Deine IPv4-Adresse: $1'],
    [/^Your IPv6: (.+)$/, 'Deine IPv6-Adresse: $1'],
    [/^Failed to return mail: (.*)$/, 'Zurückholen fehlgeschlagen: $1'],
    [/^· Delivers in (.+)$/, '· Zustellung in $1'],
    [/^(\d+) hour\(s\) and (\d+) minute\(s\)$/, '$1 Std. $2 Min.'],
    [/^(\d+) minute\(s\)$/, '$1 Min.'],
    [/^My (.+) History$/, '$1-Verlauf'],
    [/^(\d+) entry$/, '$1 Eintrag'],
    [/^(\d+) entries$/, '$1 Einträge'],
  ];

  // Absätze aus Text, Links und Hervorhebungen: als Ganzes ersetzen (erkannt am Anfang des Textes)
  var BLOCKS = [
    ['You will need an authenticator app', 'Du brauchst eine Authenticator-App für <strong>zeitbasierte (TOTP)</strong> Schlüssel. '
      + 'Wir empfehlen <a href="https://freeotp.github.io/" target="_blank" rel="noopener noreferrer">FreeOTP</a> (frei und quelloffen), '
      + 'aber jede andere geht auch (Google Authenticator, Aegis …). Es gibt <strong>zwei getrennte Einrichtungen</strong>: '
      + 'eine nur für die Anmeldung auf der Website und eine für die Anmeldung im Spiel – jede mit eigenem Code.'],
    ['Your app will show a 6-digit code', 'Deine App zeigt einen 6-stelligen Code, der sich alle 30 Sekunden ändert. '
      + 'Läuft der eingetippte gerade ab, warte auf den nächsten. Lieber im Spiel? Tippe <code>.account 2fa setup 1</code> '
      + 'und folge den Anweisungen – das Spiel vergibt dann einen eigenen Schlüssel, und der obige gilt nicht mehr.'],
  ];
  function blocks(root) {
    if (root.nodeType !== 1) return;
    var els = root.matches && root.matches('p, span, div') ? [root] : [];
    els = els.concat([].slice.call(root.querySelectorAll ? root.querySelectorAll('p, span') : []));
    els.forEach(function (el) {
      var t = el.textContent.replace(/\s+/g, ' ').trim();
      for (var i = 0; i < BLOCKS.length; i++) {
        if (t.indexOf(BLOCKS[i][0]) === 0 && el.querySelectorAll('p, div').length === 0) { el.innerHTML = BLOCKS[i][1]; break; }
      }
    });
  }

  function tr(s) {
    var t = s.trim();
    if (!t) return null;
    var out = EXACT[t] || RACE[t] || CLS[t];
    if (!out) {
      for (var i = 0; i < PATTERNS.length; i++) {
        if (PATTERNS[i][0].test(t)) { out = t.replace(PATTERNS[i][0], PATTERNS[i][1]); break; }
      }
    }
    return out ? s.replace(t, out) : null;
  }

  function walk(root) {
    if (root.nodeType === 3) {
      var r = tr(root.nodeValue);
      if (r !== null && r !== root.nodeValue) root.nodeValue = r;
      return;
    }
    if (root.nodeType !== 1 || /^(SCRIPT|STYLE|TEXTAREA|PRE|CODE)$/.test(root.tagName)) return;
    ['title', 'alt', 'placeholder', 'aria-label'].forEach(function (a) {
      if (root.hasAttribute && root.hasAttribute(a)) {
        var v = tr(root.getAttribute(a));
        if (v !== null) root.setAttribute(a, v);
      }
    });
    if (root.tagName === 'INPUT' && /^(submit|button)$/i.test(root.type)) {
      var b = tr(root.value);
      if (b !== null) root.value = b;
    }
    for (var c = root.firstChild; c; c = c.nextSibling) walk(c);
  }

  var area = document.getElementById('wpbody-content') || document.body;
  blocks(area);
  walk(area);
  new MutationObserver(function (list) {
    list.forEach(function (m) {
      if (m.type === 'characterData') walk(m.target);
      m.addedNodes && m.addedNodes.forEach(function (n) { blocks(n); walk(n); });
    });
  }).observe(area, { childList: true, subtree: true, characterData: true });
})();
