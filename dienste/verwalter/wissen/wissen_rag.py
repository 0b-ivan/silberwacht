#!/usr/bin/env python3
"""Nachschlagen statt fester Prompts (SW-8, Prototyp): passendes Wissen je Bot-Gespräch aus MySQL-FULLTEXT.

Die Tabelle acore_world.sw_wissen baut sql/world/…-wissen.sql bei jedem Weltstart (Kodex + Quests).
Dieses Werkzeug sucht darin so, wie es der Server je Gespräch tun würde, und zeigt den Block, der in den Prompt käme:

    python3 tools/wissen_rag.py suche --phase 1_19 --zone 40 [--fraktion 1] [--ort "Späherkuppe"] "Wer sind die Defias?"
    python3 tools/wissen_rag.py bot Hulrin [--mit Lantin] [--phase 1_19] "Was ist mit Todesend los?"
                                       Ort, Fraktion, offene Quests und Beziehung des Bots aus acore_characters
    python3 tools/wissen_rag.py probe [--phase 1_19] [--json]
                                       Messlauf: feste Prüfsätze, Treffer, Sperrlisten-Verwürfe, Zeit je Suche (p50/p95)

Kapitel-Filter: min_state ≤ Zustand der Phase ≤ max_state (PHASE_STATE), Quests nur bis zur Höchststufe, dazu die
Sperrliste der Phase aus i18n/deDE/weltwissen.tsv auf jeden Treffer (gleiche Regeln wie WorldState_FindBlockedTerm).
Datenbank: Dienst db (SW_DB_HOST, SW_DB_PASS).
"""
import argparse
import json
import os
import re
import shutil
import statistics
import subprocess
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from weltwissen import treffer  # noqa: E402  (Sperrlisten-Vergleich wie im Server; nur lesen)

REPO = os.environ.get('SW_REPO', '/')   # Wurzel, unter der server/i18n/… und server/lua_scripts/… liegen (im Verwalter: eingebundenes ./server als /server)
TSV = os.environ.get('SW_WISSEN_TSV', '/server/i18n/deDE/weltwissen.tsv')
DB_HOST = os.environ.get('SW_DB_HOST', 'db')   # Datenbank über das Netz (Dienst db), Anmeldung wie der Verwalter

# Phase → Zustand im Sinne von mod-individual-progression (wie mod_lore_codex_entry.RequiredState).
# Zustand N heißt: Inhalte mit RequiredState ≤ N sind bekannt. Feiner als das schneidet die Sperrliste.
PHASE_STATE = {
    '1_19': 0, '20_29': 0, '30_39': 0, '40_49': 0, '50_59_1': 0, '50_59_2': 0,
    '60_1_1': 0, '60_1_2': 0, '60_2_1': 0, '60_2_2': 1, '60_3_1': 3, '60_3_2': 4, '60_3_3': 7,
    '61_64': 8, '65_69': 8, '70_1_1': 8, '70_1_2': 8, '70_2_1': 8, '70_2_2': 8, '70_2_3': 8,
    '70_3_1': 9, '70_3_2': 9, '70_4_1': 10, '70_4_2': 10, '70_5': 12, '70_6_1': 12, '70_6_2': 12, '70_6_3': 12,
    '71_74': 13, '75_79': 13, '80_1_1': 13, '80_1_2': 13, '80_1_3': 13,
    '80_2': 14, '80_3': 15, '80_4_1': 16, '80_4_2': 17,
}

ALLIANZ = {1, 3, 4, 7, 11}      # Rassen-IDs (Mensch, Zwerg, Nachtelf, Gnom, Draenei)

# Wörter, die nichts über das Thema sagen (Fragewörter, Füllwörter, Anrede). Alles unter 4 Zeichen fällt ohnehin weg.
STOPP = set('''
aber alle allem allen aller alles also anders auch bald bist bitte dann darf dass davon dein deine deinen deiner dem den
denn der des dich dies diese diesem diesen dieser dieses doch dort drei dran durch eben eher euch euer eure eurem euren
eurer etwas ganz gehen geht gerade gerne gern gibt gibts gibt's grad habe haben habt hallo hast hatte heute hier hört ihnen
ihre ihrem ihren ihrer immer jetzt jemand jemanden kann kannst keine keinen kennst kennt komm komme kommen kommt könnt
könnte lass lasst leute lieber mach mache machen macht mal manche mehr mein meine meinem meinen meiner mich mir mit
morgen muss musst nach nein nicht nichts noch oder ohne schon sehr sein seid seine seinem seinen seiner selbst sich
sicher sind sollen soll sollte sonst sowas super uns unser unsere unter viel viele vielleicht von vom wann warum warst
weil weiß weißt welche welchem welchen welcher welches wenn werde werden wieder wird wirklich wisst wohin woher wollt
wollen worden wurde würde zwar zwei über eigentlich euren gesehen sagen sagt erzähl erzählt erzähle hey moin servus
grüß gruß danke freund freunde leute heute gestern zusammen jemals niemand irgendwo irgendwer irgendwas
warte warten wartet okay alles klar genau stimmt echt lust runde abend nacht
finde finden findet suche suchen sucht komme kommen einen einer eine einem eines lerne lernen lernt bekomme bekommen kriege
kriegen brauche brauchen
denen reden redet redest steckt stecken steckst wissen wisst sieht sehen siehst gehört hören hört weiss frage fragen fragt sagen sagst gesagt einfach wohl ziemlich irgendwie
abenteuer abenteuern abenteurer abenteurerin abenteurern erlebt erlebnis erlebnisse nächste nächsten nächster nächstes wieso weshalb schön toll
später spät läuft meinst meint glaubst glaube
'''.split())

# SW-60: Alltagswörter mit 2–3 Buchstaben sind keine Kürzel (sonst kzwer, kzdie als Ballast).
KURZ_STOPP = set('''
ab ach am an auf aus bei bin bis da das dem den der des die du ein er es gar gg gut gz hab hat hey hm ich ihm ihn ihr im in ist ja je jo lol man mal mir mit na nah nen nie nix nu nun nur ob oh ok so um und uns vom von vor war was weg wem wen wer wie wir wo xd zu zum zur
'''.split())

ENDUNGEN = ('ern', 'en', 'er', 'es', 'em', 'e', 's', 'n')


def db(sql, datenbank='acore_world'):
    """Führt SQL als root auf dem DB-Dienst aus. Eine Tabelle, die es (noch) nicht gibt, zählt als leer (Almanach-Daten fehlen bei frischer Installation)."""
    client = shutil.which('mariadb') or shutil.which('mysql') or sys.exit('kein MySQL-Client')
    r = subprocess.run([client, '-h', DB_HOST, '-uroot', '--skip-ssl-verify-server-cert', '-N', '-B', '--default-character-set=utf8mb4', datenbank],
                       input=sql.encode('utf-8'), capture_output=True, env={**os.environ, 'MYSQL_PWD': os.environ.get('SW_DB_PASS', '')})
    if r.returncode:
        fehler = r.stderr.decode('utf-8', 'replace')
        if "doesn't exist" in fehler: return []
        raise RuntimeError(fehler.strip().splitlines()[-1] if fehler.strip() else 'mysql Exit %d' % r.returncode)
    zeilen = []
    for line in r.stdout.decode('utf-8', 'replace').split('\n'):
        if line:
            zeilen.append([re.sub(r'\\(.)', lambda m: {'n': '\n', 't': '\t', '0': '', '\\': '\\'}.get(m.group(1), m.group(1)), f)
                           for f in line.split('\t')])
    return zeilen


def s(v):
    return "'" + str(v).replace('\\', '\\\\').replace("'", "''") + "'"


def phase_lesen(phase):
    for line in open(TSV, encoding='utf-8'):
        if line.startswith('#'):
            continue
        f = line.rstrip('\n').split('\t')
        if f[0] == phase:
            return {'phase': f[0], 'zeitalter': f[1], 'stufe': int(f[2]), 'titel': f[3],
                    'neueste': [x for x in f[5].split('|') if x], 'sperr': [x for x in f[7].split('|') if x]}
    raise SystemExit('Phase %s steht nicht in %s' % (phase, TSV))


def aktuelle_phase():
    """Phase der laufenden Welt: Zeile phase=… in einrichtung.stand (vom Verwalter geschrieben)."""
    try:
        for z in open(os.environ.get('SW_WISSEN_STAND', '/auftraege/einrichtung.stand'), encoding='utf-8'):
            if z.startswith('phase=') and z.strip()[6:] in PHASE_STATE: return z.strip()[6:]
    except OSError: pass
    raise SystemExit('Phase der Welt unbekannt – --phase angeben')


def suchwoerter(text):
    """Wörter der Nachricht → BOOLEAN-MODE-Ausdruck. Deutsch ohne Stemmer: Endung abschneiden, Präfixsuche (Wort*)."""
    woerter, kurz = [], []
    for w in re.findall(r"[A-Za-zÄÖÜäöüß'’-]+", text):
        w = w.strip("'’-")
        k = w.lower().replace('’', "'")
        if re.fullmatch(r'[a-z]{2,3}', k) and k not in KURZ_STOPP:
            if 'kz' + k not in kurz and len(kurz) < 6:
                kurz.append('kz' + k)   # Kürzel (VC, BSF): stehen in sw_wissen.namen als kz<kürzel>
            continue
        if len(k) < 4 or k in STOPP:
            continue
        stamm = k.replace("'", '')   # Apostrophe trennt der Volltext ohnehin, Zul'Gurub → zul gurub
        for e in ENDUNGEN:
            if len(stamm) - len(e) >= 4 and stamm.endswith(e):
                stamm = stamm[:-len(e)]
                break
        stamm = re.sub(r'[^0-9a-zäöüß]', '', stamm)
        if len(stamm) >= 3 and stamm not in woerter:
            woerter.append(stamm)
    return woerter[:8] + kurz


def filter_sql(st, stufe, fraktion):
    return ('min_state <= %d AND max_state >= %d AND min_stufe <= %d AND fraktion IN (0, %d)'
            % (st, st, stufe, fraktion))


def kuerzen(text, n=300):
    text = re.sub(r'\s+', ' ', text.replace('$B', ' ')).strip()
    text = re.sub(r'\$[nNcCrR]', 'Abenteurer', text)
    text = re.sub(r'\$[gG]([^:;]*):([^;]*);', r'\1', text)
    if len(text) <= n:
        return text
    cut = text[:n]
    p = max(cut.rfind('. '), cut.rfind('! '), cut.rfind('? '))
    return (cut[:p + 1] if p > n * 0.5 else cut[:cut.rfind(' ')] + ' …')


SCHWELLE = 0.6   # Treffer ab diesem Anteil der besten Wertung (gedämpfte Skala, SW-21)

_KARTE = {}


def karte_von(zone):
    """Kontinent der Zone aus sw_wissen_zonen (der Server nimmt die Karte, auf der der Bot steht)."""
    if zone not in _KARTE:
        r = db('SELECT karte FROM sw_wissen_zonen WHERE zone = %d' % zone)
        _KARTE[zone] = int(r[0][0]) if r else 65534
    return _KARTE[zone]


def suche(phase, zone, fraktion, nachricht, ort='', n=3):
    """Gibt (treffer, verworfen, ms) zurück. treffer: Liste von dict(quelle, ref, titel, text, score, grund)."""
    ph = phase_lesen(phase)
    st = PHASE_STATE[phase]
    f = filter_sql(st, ph['stufe'], fraktion)
    t0 = time.perf_counter()
    kand = []
    unbekannt = treffer(nachricht, ph['sperr'])
    woerter = [] if unbekannt else suchwoerter(nachricht)
    if woerter:
        q = ' '.join(w + '*' for w in woerter)
        # Wertung (SW-21): Volltext gedämpft (LN), Ort als Faktor. Sonst schlägt die Häufigkeit eines Worts den Ort –
        # drei Gastwirte im Brachland vor Gastwirtin Gryshka in Orgrimmar, weil „Gastwirtin“ per Präfix schwächer wertet.
        # Faktor: eigene Zone ×2, überall gültig (Zone 0, nicht bei Quests: dort heißt 0 Fest/Klasse/Beruf) oder derselbe
        # Kontinent ×1,3; NPC-Karten außerhalb der
        # eigenen Zone ×0,8 (ein Dienst woanders hilft weniger als ein Kodex-Eintrag zum Thema).
        sql = ("SELECT quelle, ref, art, zone, titel, text, "
               "(1 + LN(1 + (MATCH(titel, namen) AGAINST(%(q)s IN BOOLEAN MODE) * 3 + MATCH(titel, namen, text) AGAINST(%(q)s IN BOOLEAN MODE)) "
               "* IF(quelle = 3, 0.5, 1))) "                                         # Kodex vor Quests gleichen Namens
               "* IF(zone = %(z)d, 2, IF((zone = 0 AND quelle <> 3) OR karte = %(k)d, 1.3, 1) * IF(quelle = 4, 0.8, 1)) AS score "
               "FROM sw_wissen WHERE MATCH(titel, namen, text) AGAINST(%(q)s IN BOOLEAN MODE) AND %(f)s "
               "AND (quelle <> 3 OR MATCH(titel, namen) AGAINST(%(q)s IN BOOLEAN MODE)) "   # Quests nur über den Titel
               "ORDER BY score DESC LIMIT 15" % {'q': s(q), 'z': zone, 'f': f, 'k': karte_von(zone)})
        for r in db(sql):
            kand.append({'quelle': int(r[0]), 'ref': int(r[1]), 'art': int(r[2]), 'zone': int(r[3]), 'titel': r[4],
                         'text': r[5], 'score': float(r[6]), 'grund': 'frage'})
    # Ort: Gebietseintrag der Zone, Ortseintrag des Teilgebiets (Schlüssel, kein Volltext)
    sql = ("SELECT quelle, ref, art, zone, titel, text, IF(titel = %s, 2, 1) FROM sw_wissen "
           "WHERE quelle = 1 AND zone = %d AND (art = 0 OR titel = %s) AND %s ORDER BY 7 DESC LIMIT 2"
           % (s(ort), zone, s(ort), f))
    orte = [{'quelle': int(r[0]), 'ref': int(r[1]), 'art': int(r[2]), 'zone': int(r[3]), 'titel': r[4], 'text': r[5],
             'score': 0.0, 'grund': 'ort'} for r in db(sql)]
    ms = (time.perf_counter() - t0) * 1000

    verworfen, aus, gesehen = [], [], set()
    beste = max([k['score'] for k in kand], default=0)
    for k in kand + orte:
        key = ('kodex', k['ref']) if k['quelle'] < 3 else ('quest', k['titel'])
        if key in gesehen or ('titel', k['titel']) in gesehen:
            continue
        if k['grund'] == 'frage' and k['score'] < beste * SCHWELLE:
            continue
        name = treffer(k['titel'] + ' ' + k['text'], ph['sperr'])
        if name:
            verworfen.append((k['titel'], name))
            continue
        gesehen.add(key)
        gesehen.add(('titel', k['titel']))
        aus.append(k)
    frage = [k for k in aus if k['grund'] == 'frage'][:n]
    # Höchstens eine Ortskarte, nur in einen freien Platz und nur, wenn die Frage etwas traf (SW-21): Smalltalk bekommt keinen Block,
    # den Ort kennt der Bot ohnehin aus dem Kontext.
    ortw = [k for k in aus if k['grund'] == 'ort'][:min(1, n - len(frage))] if frage else []
    if unbekannt:
        frage = [{'quelle': 0, 'ref': 0, 'titel': unbekannt, 'text': '', 'score': 0.0, 'grund': 'unbekannt'}]
    return frage + ortw, verworfen, ms


def block(eintraege, laenge=300):
    if not eintraege:
        return ''
    zeilen = ['WISSEN – was du darüber weißt (nur nutzen, wenn es zum Gespräch passt, nicht vorlesen):']
    for e in eintraege:
        if e['grund'] == 'unbekannt':
            zeilen.append('- „%s“: davon hast du noch nie gehört. Sag das ehrlich, rate nicht und erfinde nichts dazu.'
                          % e['titel'])
    eintraege = [e for e in eintraege if e['grund'] != 'unbekannt']
    for e in eintraege:
        art = 'Quest' if e['quelle'] == 3 else ''
        zeilen.append('- %s%s: %s' % (e['titel'], ' (%s)' % art if art else '', kuerzen(e['text'], laenge)))
    return '\n'.join(zeilen) + '\n'


# ------------------------------------------------------------------ Bot-Lage aus acore_characters

def bot_lage(name, mit=''):
    r = db("SELECT guid, race, level, zone FROM characters WHERE name = %s" % s(name), 'acore_characters')
    if not r:
        raise SystemExit('Charakter %s nicht gefunden' % name)
    guid, rasse, stufe, zone = (int(x) for x in r[0])
    lage = {'guid': guid, 'stufe': stufe, 'zone': zone, 'fraktion': 1 if rasse in ALLIANZ else 2}
    lage['quests'] = [int(x[0]) for x in db("SELECT quest FROM character_queststatus WHERE guid = %d AND status = 3 "
                                              "LIMIT 25" % guid, 'acore_characters')]
    lage['beziehung'] = ''
    if mit:
        b = db("SELECT relationship_text FROM mod_pbc_relationships WHERE bot_guid = %d AND target_name = %s"
               % (guid, s(mit)), 'acore_characters')
        if not b:
            b = db("SELECT description FROM mod_ollama_chat_relationships WHERE bot_guid = %d AND other_name = %s"
                   % (guid, s(mit)), 'acore_characters')
        lage['beziehung'] = b[0][0] if b else ''
    k = db("SELECT title, chapter_text FROM mod_pbc_chronicle WHERE bot_guid = %d ORDER BY chapter DESC LIMIT 1"
           % guid, 'acore_characters')
    lage['tagebuch'] = (k[0][0], k[0][1]) if k else None
    return lage


def bot_quests(lage, phase, nachricht, n=2):
    """Offene Quests des Bots, passend zur Nachricht zuerst (Volltext nur über diese IDs)."""
    if not lage['quests']:
        return []
    ph = phase_lesen(phase)
    ids = ','.join(str(q) for q in lage['quests'])
    woerter = suchwoerter(nachricht)
    sc = ("MATCH(titel, namen, text) AGAINST(%s IN BOOLEAN MODE)" % s(' '.join(w + '*' for w in woerter))) if woerter else '0'
    # SW-60: nur eine Quest der eigenen Zone oder eine, um die es geht (Bots tragen alte Startquests mit);
    # bei Gleichstand die neueste (höchste Stufe), nicht die kleinste ID – wie mod-pbc 0012 und mod-ollama-chat 0010.
    rows = db("SELECT titel, text, %s AS sc, zone FROM sw_wissen WHERE quelle = 3 AND ref IN (%s) AND %s "
              "HAVING sc > 0 OR zone = %d ORDER BY 3 DESC, zone = %d DESC, min_stufe DESC, ref LIMIT %d"
              % (sc, ids, filter_sql(PHASE_STATE[phase], ph['stufe'], lage['fraktion']), lage['zone'], lage['zone'], n))
    return [{'quelle': 3, 'ref': 0, 'titel': r[0], 'text': r[1], 'score': float(r[2]), 'grund': 'eigene Quest'}
            for r in rows if not treffer(r[0] + ' ' + r[1], ph['sperr'])]


# ------------------------------------------------------------------ Messlauf

PROBE = [  # (Zone, Fraktion, Ort, Nachricht, erwartet: Teilstring im Titel eines Treffers oder '' = egal, '-' = nichts)
    (40, 1, 'Späherkuppe', 'Wer sind eigentlich diese Defias?', 'Defias'),
    (40, 1, '', 'Was ist mit Westfall passiert, warum sind die Felder so leer?', 'Westfall'),
    (12, 1, 'Goldhain', 'Kennt jemand Marschall Dughan?', 'Dughan'),
    (12, 1, '', 'Hat jemand Hogger gesehen? Der Gnoll nervt.', 'Hogger'),
    (1, 1, 'Kharanos', 'Wo finde ich in Dun Morogh Troggs?', ''),
    (14, 2, '', 'Was weißt du über Thrall und die Horde?', 'Thrall'),
    (85, 2, 'Todesend', 'Wer ist Sylvanas eigentlich?', 'Sylvanas'),
    (141, 1, '', 'Ist Teldrassil wirklich ein Baum?', 'Teldrassil'),
    (215, 2, '', 'Warum heißen die Tauren Mulgore Heimat?', 'Mulgore'),
    (1497, 2, '', 'Wo geht es zu den Todesminen?', 'Todesminen'),
    (12, 1, '', 'Lust auf den Geschmolzenen Kern heute Abend?', '-'),
    (12, 1, '', 'Was weißt du über Illidan und die Scherbenwelt?', '-'),
    (12, 1, '', 'Habt ihr schon von Arthas gehört?', ''),
    (40, 1, '', 'Lust auf eine Runde Todesminen?', 'Todesminen'),
    (17, 2, 'Wegekreuz', 'Wo kann ich in Wegekreuz meinen Ruhestein binden?', ''),
    (148, 1, '', 'Was ist in der Dunkelküste los, warum ist Auberdine so leer?', ''),
    # Wissenskarten (NPC-Dienste, Reisewege, Kürzel)
    (12, 1, '', 'Wo kann ich hier ein Reittier kaufen?', 'Waidmann'),
    (1497, 2, '', 'Wo kann ich hier ein Reittier kaufen?', 'Pferde'),
    (12, 1, '', 'Wo finde ich einen Flugmeister?', 'Flugmeister'),
    (12, 1, '', 'Wo lerne ich Kochen?', 'Koch'),
    (1537, 1, '', 'Wo lerne ich Bergbau?', 'Bergbaulehrer'),
    (1497, 2, '', 'Wo ist hier ein Gastwirt?', 'Gastwirt'),
    (1519, 1, '', 'Wo ist hier die Bank?', 'Bankier'),
    (14, 2, '', 'Wie komme ich nach Unterstadt?', 'Zeppelin'),
    (11, 1, '', 'Wie komme ich nach Kalimdor rüber?', 'Schiff'),
    (12, 1, '', 'Wer kommt mit in die VC?', 'Todesminen'),
    (130, 2, '', 'Kennt ihr BSF?', 'Schattenfang'),
    (12, 1, '', 'hallo zusammen', '-'),
    # SW-21: Ort vor Worthäufigkeit, Smalltalk ohne Block
    (1637, 2, '', 'Wo ist der nächste Gastwirt?', 'Gryshka'),
    (1637, 2, '', 'Wo finde ich einen Flugmeister?', 'Doras'),
    (85, 2, '', 'Wo finde ich einen Flugmeister?', 'Fledermaus'),
    (1497, 2, '', 'Wo kann ich hier Kochen lernen?', 'Koch'),
    (1657, 1, '', 'Erzähl mir von deinen Abenteuern', '-'),
    (1497, 2, '', 'Hallo, wie geht es dir?', '-'),
    (12, 1, '', 'Wie komme ich nach Kalimdor?', 'Schiff'),
    (12, 1, '', 'lol', '-'),
]


def probe(phase, als_json=False):
    ph = phase_lesen(phase)
    ergebnisse, zeiten = [], []
    for zone, fr, ort, text, erwartet in PROBE:
        ein, verw, ms = suche(phase, zone, fr, text, ort)
        zeiten.append(ms)
        frage = [e for e in ein if e['grund'] == 'frage']
        titel = [e['titel'] for e in frage] + ['unbekannt: ' + e['titel'] for e in ein if e['grund'] == 'unbekannt']
        if erwartet == '-':
            ok = all(e['grund'] == 'unbekannt' for e in ein)   # kein Block (oder nur „nie gehört“)
        elif erwartet:
            ok = any(erwartet.lower() in (e['titel'] + ' ' + e['text'][:300]).lower() for e in frage)
        else:
            ok = None
        ergebnisse.append({'nachricht': text, 'zone': zone, 'treffer': titel,
                           'ort': [e['titel'] for e in ein if e['grund'] == 'ort'],
                           'verworfen': verw, 'ms': round(ms, 1), 'ok': ok,
                           'zeichen': len(block(ein))})
    if als_json:
        print(json.dumps({'phase': phase, 'ergebnisse': ergebnisse}, ensure_ascii=False, indent=1))
        return 0
    print('Phase %s (%s, Zustand %d, Höchststufe %d, %d gesperrte Namen)\n'
          % (phase, ph['titel'], PHASE_STATE[phase], ph['stufe'], len(ph['sperr'])))
    for e in ergebnisse:
        mark = {True: 'ok ', False: 'NEIN', None: ' ·  '}[e['ok']]
        print('%s %5.1f ms  %4d Z.  %s' % (mark, e['ms'], e['zeichen'], e['nachricht']))
        print('            Frage: %s | Ort: %s%s' % (', '.join(e['treffer']) or '–', ', '.join(e['ort']) or '–',
              (' | verworfen: ' + ', '.join('%s (%s)' % v for v in e['verworfen'])) if e['verworfen'] else ''))
    bewertet = [e for e in ergebnisse if e['ok'] is not None]
    print('\n%d/%d Erwartungen erfüllt; Suche (2 Abfragen): p50 %.0f ms, p95 %.0f ms, max %.0f ms'
          % (sum(1 for e in bewertet if e['ok']), len(bewertet), statistics.median(zeiten),
             sorted(zeiten)[int(len(zeiten) * 0.95) - 1], max(zeiten)))
    print('Block im Prompt: Ø %.0f Zeichen (≈ %.0f Token)' % (statistics.mean(e['zeichen'] for e in ergebnisse),
                                                         statistics.mean(e['zeichen'] for e in ergebnisse) / 3.5))
    return 0


def main(argv):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest='befehl', required=True)
    a = sub.add_parser('suche')
    a.add_argument('--phase')
    a.add_argument('--zone', type=int, required=True)
    a.add_argument('--fraktion', type=int, default=1)
    a.add_argument('--ort', default='')
    a.add_argument('-n', type=int, default=3)
    a.add_argument('nachricht')
    b = sub.add_parser('bot')
    b.add_argument('name')
    b.add_argument('--mit', default='')
    b.add_argument('--phase')
    b.add_argument('nachricht')
    p = sub.add_parser('probe')
    p.add_argument('--phase')
    p.add_argument('--json', action='store_true')
    o = ap.parse_args(argv)
    phase = o.phase or aktuelle_phase()

    if o.befehl == 'probe':
        return probe(phase, o.json)
    if o.befehl == 'suche':
        ein, verw, ms = suche(phase, o.zone, o.fraktion, o.nachricht, o.ort, o.n)
        sys.stdout.write(block(ein))
        print('\n(%.1f ms, Suchwörter: %s%s)' % (ms, ' '.join(suchwoerter(o.nachricht)) or '–',
              '; verworfen: ' + ', '.join('%s (%s)' % v for v in verw) if verw else ''))
        return 0
    lage = bot_lage(o.name, o.mit)
    ein, verw, ms = suche(phase, lage['zone'], lage['fraktion'], o.nachricht)
    ein = bot_quests(lage, phase, o.nachricht) + ein
    sys.stdout.write(block(ein[:4]))
    if lage['beziehung']:
        print('BEZIEHUNG zu %s: %s' % (o.mit, lage['beziehung']))
    if lage['tagebuch']:
        print('ERINNERUNG (Tagebuch „%s“): %s' % (lage['tagebuch'][0], kuerzen(lage['tagebuch'][1], 240)))
    print('\n(Zone %d, Stufe %d, %d offene Quests, %.1f ms; verworfen: %s)'
          % (lage['zone'], lage['stufe'], len(lage['quests']), ms, ', '.join('%s (%s)' % v for v in verw) or '–'))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
