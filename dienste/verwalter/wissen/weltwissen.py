#!/usr/bin/env python3
"""Weltwissen der Bots je Kapitel (SW-1): was es in der Welt schon gibt und welche Namen noch niemand kennt.

Quellen:  lua_scripts/Wissensdatenbank/Kapitel.lua (Feld „neu“ je Phase: Höchststufe, Dungeons, Schlachtzüge …)
          i18n/deDE/weltwissen_namen.tsv            (Namen, die erst mit ihrem Kapitel bekannt werden)
Ziel:     i18n/deDE/weltwissen.tsv – eine Zeile je Phase, liest guc beim Start (setup_weltwissen):
          phase  zeitalter  höchststufe  titel  dungeons(|)  neueste_dungeons(|)  schlachtzüge(|)  sperrliste(|)
          weltstand  epoche
          weltstand → OllamaChat.SystemPrompt und die pbc-Prompts (Main.system, Chronicle.system)
          sperrliste → OllamaChat.WorldState.BlockedTerms und PBC.BlockedTerms (Antwort mit Treffer wird verworfen)

    python3 tools/weltwissen.py                    Ziel neu schreiben (nach Änderungen an Kapitel.lua oder der Namensliste)
    python3 tools/weltwissen.py --pruefen          Rückgabe 1, wenn das Ziel veraltet ist
    python3 tools/weltwissen.py zeige 1_19         Weltstand und Sperrliste einer Phase
    python3 tools/weltwissen.py text 1_19 "…"      welcher gesperrte Name im Text steckt (gleiche Regeln wie im Server)
    python3 tools/weltwissen.py karten DIR [--phase 1_19] [--fix]
                                                   Charakterkarten mit gesperrten Namen; --fix streicht die Sätze
    python3 tools/weltwissen.py zeilen 1_19 < id<TAB>text …
                                                   gibt die ids aus, deren Text einen gesperrten Namen enthält
"""
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import wartung_kapitel  # noqa: E402  (Lua-Leser für Kapitel.lua)

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
NAMEN = os.path.join(REPO, 'i18n', 'deDE', 'weltwissen_namen.tsv')
ZIEL = os.path.join(REPO, 'i18n', 'deDE', 'weltwissen.tsv')

EPOCHE = {
    'Classic': 'Du bist ein Charakter in Azeroth, einige Jahre nach dem Dritten Krieg: Die Geißel hält die Pestländer, '
               'die Horde hat in Kalimdor eine neue Heimat gefunden, und Sturmwind steht wieder.',
    'The Burning Crusade': 'Du bist ein Charakter in Azeroth zu der Zeit, als das Dunkle Portal wieder offen steht und '
                           'Helden in die Scherbenwelt ziehen, um gegen die Brennende Legion und Illidans Diener zu kämpfen.',
    'Wrath of the Lich King': 'Du bist ein Charakter in Azeroth, der während der Zeit des Krieges gegen den Lichkönig lebt.',
}
FERNE = {
    'Classic': 'Jenseits des Dunklen Portals und in Nordend war noch kein Held.',
    'The Burning Crusade': 'In Nordend war noch kein Held.',
    'Wrath of the Lich King': '',
}
ALTE_WELT = {
    'The Burning Crusade': 'In Azeroth gibt es alle Dungeons und Schlachtzüge bis Stufe 60.',
    'Wrath of the Lich King': 'In Azeroth und in der Scherbenwelt gibt es alle Dungeons und Schlachtzüge bis Stufe 70.',
}


# ------------------------------------------------------------------ Vergleich (wie WorldState_FindBlockedTerm im Server)

APOSTROPHE = ("'", '`', '´', '’', '‘')


def normal(s):
    """Klein (ASCII + Ä/Ö/Ü), ohne Apostrophe, Leerraum zu einem Leerzeichen."""
    s = s.replace('Ä', 'ä').replace('Ö', 'ö').replace('Ü', 'ü')
    s = ''.join(c.lower() if c < '\x80' else c for c in s)
    for a in APOSTROPHE:
        s = s.replace(a, '')
    return re.sub(r'\s+', ' ', s)


def wortanfang(s, i):
    """Vor i steht kein Buchstabe und keine Ziffer („Kern“ ja, „Raid“ in „Paraid“ nein) – wie im Server."""
    if i == 0:
        return True
    c = s[i - 1]
    if c.isascii():
        return not c.isalnum()
    return not ('\u00c0' <= c <= '\u017f')   # lateinische Buchstaben (UTF-8 C3..C5); „ “ – » zählen als Satzzeichen


def treffer(text, sperrliste):
    t = normal(text)
    for name in sperrliste:
        n = normal(name)
        i = t.find(n)
        while i >= 0:
            if wortanfang(t, i):
                return name
            i = t.find(n, i + 1)
    return ''


# ------------------------------------------------------------------ Daten

def namen_lesen():
    namen = {}
    with open(NAMEN, encoding='utf-8') as f:
        for z in f:
            z = z.rstrip('\n')
            if not z.strip() or z.startswith('#'):
                continue
            phase, liste = z.split('\t', 1)
            namen.setdefault(phase, []).extend(n.strip() for n in liste.split('|') if n.strip())
    return namen


def liste_aus(text):
    """„Gnomeregan, Kral der Klingenhauer, das Verlies“ → Namen; Klammern (Spielerzahl) fallen weg."""
    text = re.sub(r'\s*\([^)]*\)', '', text)
    text = re.split(r' – ', text)[0]
    teile = [t.strip() for t in text.split(',')]
    aus = []
    for t in teile:
        # „Gruuls Unterschlupf und Magtheridons Kammer“ – zwei Namen; „Untere und Obere Schwarzfelsspitze“ bleibt einer
        if ' und ' in t and t.split(' und ')[0][:1].isupper() and len(t.split(' und ')[0].split()) > 1:
            aus.extend(x.strip() for x in t.split(' und '))
        elif t:
            aus.append(t)
    return [a for a in aus if a]


def zerlegen(neu):
    stufe, dungeons, raids, sonst = None, [], [], []
    for z in neu:
        m = re.match(r'Höchststufe (\d+)', z)
        if m:
            stufe = int(m.group(1))
            continue
        m = re.match(r'(?:Alle normalen )?Dungeons?: (.*)', z)
        if m:
            dungeons += liste_aus(m.group(1))
            continue
        m = re.match(r'Schlachtz(?:ug|üge):? (.*)', z)
        if m:
            raids += liste_aus(m.group(1))
            continue
        sonst.append(z)
    return stufe, dungeons, raids, sonst


def aufzaehlen(namen, und='und'):
    namen = list(namen)
    if len(namen) <= 1:
        return ''.join(namen)
    return ', '.join(namen[:-1]) + ' %s ' % und + namen[-1]


def berechnen():
    kapitel = wartung_kapitel.lesen()['kapitel']
    namen = namen_lesen()
    phasen = [k['phase'] for k in kapitel]
    unbekannt = sorted(set(namen) - set(phasen))
    if unbekannt:
        raise SystemExit('weltwissen_namen.tsv: Phase(n) nicht in Kapitel.lua: %s' % ', '.join(unbekannt))
    zeilen = []
    stufe = 0
    for i, k in enumerate(kapitel):
        za = k['zeitalter']
        dungeons, raids = [], []
        for vor in kapitel[:i + 1]:
            s, d, r, _ = zerlegen(vor['neu'])
            if vor is k and s:
                stufe = s
            if vor['zeitalter'] == za:
                dungeons += d
                raids += r
        if not stufe:
            stufe = max([zerlegen(v['neu'])[0] or 0 for v in kapitel[:i + 1]])
        _, d_neu, _, sonst = zerlegen(k['neu'])
        neueste = (d_neu or dungeons)[-3:]
        sperr = []
        for spaeter in phasen[i + 1:]:
            sperr += namen.get(spaeter, [])
        # was in diesem oder früheren Kapiteln frei wurde, ist nie gesperrt (doppelte Einträge in der Namensliste)
        frei = {normal(n) for p in phasen[:i + 1] for n in namen.get(p, [])}
        sperr = [n for n in dict.fromkeys(sperr) if normal(n) not in frei]

        teile = ['WELTSTAND – so weit ist die Welt gerade (%s, %s „%s“).' % (
            za, k['akt'] + ', Kapitel' if k['akt'] else 'Kapitel', k['titel'])]
        teile.append('Kein Held ist weiter als Stufe %d.' % stufe)
        if za in ALTE_WELT:
            teile.append(ALTE_WELT[za])
        if dungeons:
            teile.append('Dungeons, die es %sgibt: %s.' % ('dazu ' if za in ALTE_WELT else '', aufzaehlen(dungeons)))
        if raids:
            teile.append('Schlachtzüge, die es %sgibt: %s.' % ('dazu ' if za in ALTE_WELT else '', aufzaehlen(raids)))
        elif za == 'Classic':
            teile.append('Schlachtzüge gibt es noch keine.')
        if sonst:
            teile.append('Neu in diesem Kapitel: %s.' % '; '.join(s.rstrip('.') for s in sonst))
        if FERNE.get(za):
            teile.append(FERNE[za])
        teile.append('Sprich nur über Orte, Dungeons, Gegner und Ereignisse, die es bis jetzt gibt. Was später kommt, '
                     'kennt hier niemand – erfinde es nicht, kündige es nicht an und frag nicht danach.')
        weltstand = ' '.join(teile)
        for feld in (weltstand, EPOCHE.get(za, '')):
            if '\t' in feld or '\n' in feld or '"' in feld or '\\' in feld:
                raise SystemExit('Weltstand %s: Tab, Zeilenumbruch, " oder \\ sind nicht erlaubt' % k['phase'])
        zeilen.append([k['phase'], za, str(stufe), k['titel'], '|'.join(dungeons), '|'.join(neueste),
                       '|'.join(raids), '|'.join(sperr), weltstand, EPOCHE.get(za, '')])
    return zeilen


def tsv(zeilen):
    kopf = ('# erzeugt von tools/weltwissen.py aus Kapitel.lua und weltwissen_namen.tsv – nicht von Hand ändern\n'
            '# phase\tzeitalter\thoechststufe\ttitel\tdungeons\tneueste_dungeons\tschlachtzuege\tsperrliste\tweltstand\tepoche\n')
    return kopf + ''.join('\t'.join(z) + '\n' for z in zeilen)


def zeile(phase):
    for z in berechnen():
        if z[0] == phase:
            return z
    raise SystemExit('Phase %s steht nicht in Kapitel.lua' % phase)


# ------------------------------------------------------------------ Karten

SATZ = re.compile(r'(?<=[.!?…])\s+(?=[A-ZÄÖÜ„"*(])')


def karte_saeubern(text, sperr):
    """Streicht Sätze mit gesperrten Namen; Absätze bleiben, leere Absätze fallen weg."""
    absaetze, gestrichen = [], []
    for absatz in text.split('\n'):
        saetze = []
        for s in (SATZ.split(absatz) if absatz.strip() else [absatz]):
            # Satzzeichen in wörtlicher Rede trennen nicht: Teile zusammenhalten, bis jedes „ geschlossen ist
            if saetze and saetze[-1].count('„') > saetze[-1].count('“') + saetze[-1].count('"'):
                saetze[-1] += ' ' + s
            else:
                saetze.append(s)
        behalten = []
        for s in saetze:
            if s.strip() and treffer(s, sperr):
                gestrichen.append(s.strip())
            else:
                behalten.append(s)
        neu = ' '.join(behalten).rstrip()
        if absatz.strip() and not neu.strip():
            continue
        absaetze.append(neu)
    neu = re.sub(r'\n{3,}', '\n\n', '\n'.join(absaetze))
    return neu, gestrichen


def karten(ordner, phase, fix):
    sperr = zeile(phase)[7].split('|')
    n = 0
    for name in sorted(os.listdir(ordner)):
        if not name.endswith('.txt'):
            continue
        pfad = os.path.join(ordner, name)
        with open(pfad, encoding='utf-8') as f:
            alt = f.read()
        neu, weg = karte_saeubern(alt, sperr)
        if not weg:
            continue
        n += 1
        print('%s: %d Satz/Sätze' % (name, len(weg)))
        for s in weg:
            print('   – %s' % (s[:200] + ('…' if len(s) > 200 else '')))
        if fix and neu.strip():
            with open(pfad + '.tmp', 'w', encoding='utf-8') as f:
                f.write(neu if neu.endswith('\n') or not alt.endswith('\n') else neu + '\n')
            os.replace(pfad + '.tmp', pfad)
    print('%d Karte(n) mit gesperrten Namen%s' % (n, ' – bereinigt' if fix else ''))


def main(argv):
    if len(argv) >= 2 and argv[0] == 'zeige':
        z = zeile(argv[1])
        print(z[8])
        print('\nEpoche (pbc): %s' % z[9])
        print('\nSperrliste (%d): %s' % (len(z[7].split('|')) if z[7] else 0, z[7].replace('|', ', ')))
        return 0
    if len(argv) >= 3 and argv[0] == 'text':
        t = treffer(argv[2], zeile(argv[1])[7].split('|'))
        print(t or '(kein Treffer)')
        return 1 if t else 0
    if len(argv) >= 2 and argv[0] == 'karten':
        phase = argv[argv.index('--phase') + 1] if '--phase' in argv else '1_19'
        karten(argv[1], phase, '--fix' in argv)
        return 0
    if len(argv) >= 2 and argv[0] == 'zeilen':
        sperr = zeile(argv[1])[7].split('|')
        for z in sys.stdin:
            i, _, text = z.rstrip('\n').partition('\t')
            t = treffer(text.replace('\\n', ' '), sperr)
            if t:
                print('%s\t%s' % (i, t))
        return 0
    neu = tsv(berechnen())
    alt = open(ZIEL, encoding='utf-8').read() if os.path.exists(ZIEL) else ''
    if '--pruefen' in argv:
        print('weltwissen.tsv passt' if neu == alt else 'weltwissen.tsv ist veraltet – tools/weltwissen.py ausführen')
        return 0 if neu == alt else 1
    if neu != alt:
        with open(ZIEL + '.tmp', 'w', encoding='utf-8') as f:
            f.write(neu)
        os.replace(ZIEL + '.tmp', ZIEL)
    print('%s: %d Phasen' % (os.path.relpath(ZIEL, REPO), neu.count('\n') - 2))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
