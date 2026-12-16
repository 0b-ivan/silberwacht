#!/usr/bin/env python3
"""SW-600 Wissensindex für „Fragt Cain“ (Epic SW-599) – ein Korpus aus allen Wissensquellen mit Kapitel-Metadaten.

Suche = zwei Wege, zusammengeführt per Reciprocal Rank Fusion (RRF):
  Stichwörter  SQLite FTS5 mit BM25 (Titel und Namen ×3) über gestemmte Wörter
  Namen        Titel, Zweitnamen (server/i18n/deDE/wissen_zweitnamen.tsv), englische Namen; Wortgruppen der Frage exakt,
               einzelne Wörter mit Tippfehler-Toleranz (1 Zeichen, ab 8 Buchstaben 2)
Danach harter Filter: Kapitel (kapitel_ab ≤ Phase ≤ kapitel_bis) und Fraktion. Nennt die Frage etwas aus der
Sperrliste der Phase (server/i18n/deDE/weltwissen.tsv), gibt es gar keine Treffer, sondern „gesperrt“.

Quellen (alle nur gelesen):
  Almanach   acore_world.sw_wdb_seite (Quests, Gegenstände) + sw_wdb_web (Gegner, Gebiete, Instanzen …),
             dazu die Tipps aus acore_characters.sw_wdb_tipp (an die Seite gehängt)
  Kodex      acore_world.sw_wissen Quelle 1/2 (mod_lore_codex), Dienste (4), Reisewege (5)
             – Quests (3) nicht doppelt, nur Fraktion/Gebiet für die Almanach-Questseiten
  Artikel    server/lua_scripts/Wissensdatenbank/Artikel.lua (Server-Hilfe, ohne Sperrliste: nennt Späteres als Ausblick)
  Kapitel    server/lua_scripts/Wissensdatenbank/Kapitel.lua (Lore je Kapitel, ab dem eigenen Kapitel)

Kapitel je Stück (Index in PHASEN, 0 = immer) = das Späteste aus:
  - Almanach-Spalte ab bzw. sw_wissen min_state/min_stufe
  - Dungeons/Schlachtzüge (weltwissen.tsv): Instanzseite nach Name; Gegner nach Fundorten (links, „m:<Karte>“),
    ohne Fundort nach im Text genannten Instanzen; Gegenstände nach Beutequellen (fakten.quellen → Gegner/Orte);
    Quests nach im Text genannten Instanzen (die Handsperren aus SW-236 kennt die Spalte ab nicht)
  - Sperrliste (ohne die allgemeinen Wörter Raid/Schlachtzug): erste Phase, deren Liste nichts mehr findet –
    bei Kodex, Diensten, Reisewegen im ganzen Stück; im Almanach nur im Titel, denn dort bekommt jede Zeile, die
    Späteres nennt („Drop: … – Immersangwald“), ihre eigene Phase als Marke \x01<idx>\x01 und erscheint erst dann
    (sichtbar()). Sonst wäre „Erfrischendes Quellwasser“ wegen einer Drop-Zeile in Immersangwald bis TBC gesperrt.
    Tipps hängen als Zeilen an ihrer Seite und werden genauso markiert.
Die Herleitung steht in der Spalte grund (Befehl zeige). Bauen ≈1 min und ≈1 GB Speicher (wow-01, nice 19), Index ≈93 MB,
Suche ≈10 ms. Messung 08.12. (Phase 1_19, 53 Goldfragen): Treffer@8 89 %, Treffer@3 78 %, MRR 0,74, alle Fallen dicht;
die heutige Bot-Suche (wissen_rag) kam auf 54 %.

Aufrufe (Datenbank-Container per SW_WISSEN_DB, auf wow-01 sw-db; Index-Datei per --datei oder SW_WISSEN_DATEI):
  sw_wissen_index.py bauen [--datei D]
  sw_wissen_index.py suche "Frage" [--phase 1_19] [--fraktion 1|2] [-n 8] [--datei D]
  sw_wissen_index.py probe [--gold werkzeuge/sw_wissen_goldfragen.json] [--phase 1_19] [--datei D] [-v]
  sw_wissen_index.py zeige q:12 | i:5191 | n:3654 [--datei D]
Ohne --phase gilt die Phase der laufenden Welt (Zeile phase= in einrichtung.stand).
"""
import argparse
import collections
import hashlib
import json
import math
import os
import re
import sqlite3
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))   # auch mit python3 -I
import wissen_rag as wr  # noqa: E402  (db, PHASE_STATE, STOPP, ENDUNGEN, Phasen-TSV)
from weltwissen import APOSTROPHE, treffer  # noqa: E402  (Sperrlisten-Vergleich wie im Server)

REPO = wr.REPO
DATEI = os.environ.get('SW_WISSEN_DATEI', '/srv/sw/sw-wissen/sw_wissen.sqlite')
GOLD = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'sw_wissen_goldfragen.json')
VERSION = 1
RRF_K = 60
MISCHEN_AUS = 50     # aus so vielen Kandidaten mischt die Ausgabe
MISCHEN_FEST = 5     # so viele Plätze gehen streng nach Wertung, der Rest sichert je Quellgruppe das beste Stück
GRUPPE = {'artikel': 'hilfe', 'kodex': 'lore', 'kapitel': 'lore', 'dienst': 'ort', 'reise': 'ort', 'almanach': 'almanach'}


def mischen(kand, n):
    """Die besten MISCHEN_FEST nach Wertung, dann je noch fehlender Quellgruppe ihr bestes Stück, dann wieder nach Wertung.
    Sonst verdrängen viele ähnliche NPC-Seiten („Auktionator …“) den einen Hilfe-Artikel, der die Frage beantwortet."""
    aus = kand[:min(n, MISCHEN_FEST)]
    da = {GRUPPE.get(k['quelle'], k['quelle']) for k in aus}
    for k in kand[MISCHEN_FEST:]:
        g = GRUPPE.get(k['quelle'], k['quelle'])
        if g not in da and len(aus) < n:
            aus.append(k)
            da.add(g)
    for k in kand:
        if len(aus) >= n:
            break
        if k not in aus:
            aus.append(k)
    return sorted(aus, key=lambda k: (-k['wert'], k['id']))


# ------------------------------------------------------------------ Phasen

def phasen_lesen():
    """Zeilen aus weltwissen.tsv; Index 0 = „0“ (immer), danach in der Reihenfolge der Datei (wie BRACKETS in wdb_seiten)."""
    zeilen = []
    for z in open(wr.TSV, encoding='utf-8'):
        if z.startswith('#') or not z.strip():
            continue
        f = z.rstrip('\n').split('\t')
        zeilen.append({'phase': f[0], 'stufe': int(f[2]), 'dungeons': [x for x in f[4].split('|') if x],
                       'raids': [x for x in f[6].split('|') if x], 'sperr': [x for x in f[7].split('|') if x]})
    return zeilen


PH = phasen_lesen()
PHASEN = ['0'] + [p['phase'] for p in PH]
IDX = {p: i for i, p in enumerate(PHASEN)}
LETZTE = len(PHASEN) - 1


# Allgemeine Wörter der Sperrliste: richtig für den Bot-Chat und für Fragen („Wie geht ein Raid?“ in 1_19), aber auf
# Stückebene sperren sie zu viel – „Schlachtzug“ im Text einer Instanzseite hielt die Höhlen des Wehklagens bis 60_1_2 zurück.
ALLGEMEIN = {'raid', 'schlachtzug'}
for _p in PH:
    _p['sperr_stueck'] = [x for x in _p['sperr'] if x.lower() not in ALLGEMEIN]


def sperr(i):
    return PH[max(i, 1) - 1]['sperr']


# Schnelle Form von weltwissen.normal (gleiches Ergebnis): ASCII und Ä/Ö/Ü klein, Apostrophe weg, Leerraum zu einem Leerzeichen.
_NORMAL = {**{c: c + 32 for c in range(65, 91)}, ord('Ä'): 'ä', ord('Ö'): 'ö', ord('Ü'): 'ü', **{ord(a): None for a in APOSTROPHE}}
_WORTANFANG = r'(?<![0-9A-Za-z\u00c0-\u017f])'   # wie weltwissen.wortanfang


def normal_schnell(s):
    return re.sub(r'\s+', ' ', s.translate(_NORMAL))


def _frei_ab(listen):
    """Wort → erste Phase, in der es in keiner Liste mehr steht (Listen werden mit den Phasen kürzer)."""
    frei = {}
    for i, liste in enumerate(listen, 1):
        for x in liste:
            frei[normal_schnell(x)] = min(i + 1, LETZTE)
    return frei


def _muster(woerter):
    return re.compile(_WORTANFANG + '(?:' + '|'.join(re.escape(w) for w in sorted(woerter, key=len, reverse=True)) + ')')


SPERR_FREI = _frei_ab([p['sperr_stueck'] for p in PH])
SPERR_RX = _muster(SPERR_FREI)


def ab_sperre(text):
    """Erste Phase, deren Sperrliste (ohne ALLGEMEIN) im Text nichts mehr findet (0 = schon die erste nichts).
    Ein Durchlauf über den Text statt einer Suche je Phase; gleiches Ergebnis wie treffer() Phase für Phase."""
    ab = 0
    for m in SPERR_RX.finditer(normal_schnell(text)):
        ab = max(ab, SPERR_FREI[m.group(0)])
    return ab


ZEILE = re.compile(r'^\x01(\d+)\x01')


def zeilen_markieren(text, ab):
    """Almanach: Zeilen, die Späteres nennen als die Seite selbst, bekommen ihre Phase vorn als \\x01<idx>\\x01.
    So bleibt „Erfrischendes Quellwasser“ in 1_19 sichtbar, nur die Händlerzeile in Silbermond erst ab TBC."""
    if ab_sperre(text) <= ab:
        return text, 0
    aus, n = [], 0
    for z in text.split('\n'):
        a = ab_sperre(z) if z.strip() else 0
        if a > ab:
            z = '\x01%d\x01%s' % (a, z)
            n += 1
        aus.append(z)
    return '\n'.join(aus), n


def sichtbar(text, p):
    """Text für Phase p: Zeilen mit späterer Phase fallen weg, Marken verschwinden."""
    aus = []
    for z in text.split('\n'):
        m = ZEILE.match(z)
        if m:
            if int(m.group(1)) > p:
                continue
            z = z[m.end():]
        aus.append(z)
    return '\n'.join(aus)


def ab_state(min_state):
    for i in range(1, len(PHASEN)):
        if wr.PHASE_STATE[PHASEN[i]] >= min_state:
            return i if min_state > 0 else 0
    return LETZTE


def bis_state(max_state):
    if max_state >= 255:
        return LETZTE
    bis = 0
    for i in range(1, len(PHASEN)):
        if wr.PHASE_STATE[PHASEN[i]] <= max_state:
            bis = i
    return bis


def ab_stufe(stufe):
    if stufe <= 1:
        return 0
    for k, p in enumerate(PH):
        if p['stufe'] >= stufe:
            return k + 1
    return LETZTE


# ------------------------------------------------------------------ Wörter und Namen

STOPP = wr.STOPP | set('wo wer was wie ist der die das und ich mit von den dem des ein eine für gibt hier auf aus zum '
                       'zur nach in im'.split())
ARTIKEL_WOERTER = {'die', 'der', 'das', 'den', 'dem', 'des', 'the', 'ein', 'eine'}


def schreibweisen_lesen():
    """server/i18n/deDE/wissen_schreibweisen.tsv: Spielerwort → Wort im Spiel (ork → orcs, ini → instanz …)."""
    aus = {}
    pfad = os.path.join(REPO, 'server/i18n/deDE/wissen_schreibweisen.tsv')
    if os.path.exists(pfad):
        for z in open(pfad, encoding='utf-8'):
            if z.startswith('#') or '\t' not in z:
                continue
            a, b = z.rstrip('\n').split('\t', 1)
            if a.strip() and b.strip():
                aus[a.strip().lower()] = b.strip().lower()
    return aus


SCHREIBWEISEN = schreibweisen_lesen()


def stamm(w):
    for e in wr.ENDUNGEN:
        if len(w) - len(e) >= 4 and w.endswith(e):
            return w[:-len(e)]
    return w


def woerter(text):
    """Suchwörter: klein, ohne Apostroph, ab 3 Zeichen, ohne Füllwörter, Endung abgeschnitten (wie wissen_rag)."""
    text = text.lower().replace("'", '').replace('’', '')
    woerter_ = [SCHREIBWEISEN.get(w, w) for w in re.findall(r'[a-zäöüß0-9]+', text)]
    return [stamm(w) for w in woerter_ if len(w) >= 3 and w not in STOPP]


def namen_norm(t):
    t = t.lower().replace("'", '').replace('’', '')
    w = [SCHREIBWEISEN.get(x, x) for x in re.findall(r'[a-zäöüß0-9]+', t)]
    while w and w[0] in ARTIKEL_WOERTER:
        w = w[1:]
    return ' '.join(w)


def titel_norm(t):
    t = re.sub(r'[„“"«»]', '', t.lower().replace('’', "'"))
    return re.sub(r'\s+', ' ', t).strip()


def lev(a, b, grenze):
    if abs(len(a) - len(b)) > grenze:
        return grenze + 1
    vor = list(range(len(b) + 1))
    for i, ca in enumerate(a, 1):
        jetzt = [i]
        for j, cb in enumerate(b, 1):
            jetzt.append(min(vor[j] + 1, jetzt[j - 1] + 1, vor[j - 1] + (ca != cb)))
        if min(jetzt) > grenze:
            return grenze + 1
        vor = jetzt
    return vor[-1]


def sauber(text):
    text = re.sub(r'\{[a-z]:(?:[^:}]*:)*([^}]*)\}', r'\1', text)   # {i:5191:3:Name} → Name
    text = re.sub(r'\|c[0-9a-fA-F]{8}|\|r|\$[nNcCrRbB]', ' ', text)
    text = re.sub(r'[ \t]+', ' ', text)
    return re.sub(r'\n{3,}', '\n\n', text).strip()


# ------------------------------------------------------------------ Dungeons

DUNGEON_AB = {}
for _k, _p in enumerate(PH):
    for _n in _p['dungeons'] + _p['raids']:
        DUNGEON_AB.setdefault(namen_norm(_n), _k + 1)
DUNGEON_FREI = {}
for _n, _a in DUNGEON_AB.items():
    _k = normal_schnell(_n)
    DUNGEON_FREI[_k] = max(DUNGEON_FREI.get(_k, 0), _a)
DUNGEON_RX = _muster(DUNGEON_FREI)


def dungeons_im_text(text):
    """Späteste Phase aller im Text genannten Dungeons/Schlachtzüge (0 = keiner)."""
    ab = 0
    for m in DUNGEON_RX.finditer(normal_schnell(text)):
        ab = max(ab, DUNGEON_FREI[m.group(0)])
    return ab


# ------------------------------------------------------------------ Quellen lesen

def j(s):
    try:
        return json.loads(s) if s and s != 'NULL' else {}
    except ValueError:
        return {}


def artikel_lesen():
    src = open(os.path.join(REPO, 'server/lua_scripts/Wissensdatenbank/Artikel.lua'), encoding='utf-8').read()
    for m in re.finditer(r'titel = "([^"]*)",(.*?)text = \[\[(.*?)\]\]', src, re.S):
        sw = re.search(r'stichworte = "([^"]*)"', m.group(2))
        yield m.group(1), (sw.group(1) if sw else ''), m.group(3).strip()


def kapitel_lesen():
    src = open(os.path.join(REPO, 'server/lua_scripts/Wissensdatenbank/Kapitel.lua'), encoding='utf-8').read()
    for m in re.finditer(r'phase = "([^"]+)".*?titel = "([^"]*)",\s*satz = "([^"]*)",\s*lore = \[\[(.*?)\]\]', src, re.S):
        yield m.group(1), m.group(2), m.group(3), m.group(4).strip()


def zweitnamen():
    z = collections.defaultdict(list)
    for zeile in open(os.path.join(REPO, 'server/i18n/deDE/wissen_zweitnamen.tsv'), encoding='utf-8'):
        if zeile.startswith('#') or '\t' not in zeile:
            continue
        titel, liste = zeile.rstrip('\n').split('\t', 1)
        z[titel] += [x for x in liste.split('|') if len(x) > 3]
    return z


def englisch():
    e = {}
    for r in wr.db('SELECT entry, name FROM creature_template'):
        e[('n', r[0])] = r[1]
    for r in wr.db('SELECT entry, name FROM item_template'):
        e[('i', r[0])] = r[1]
    for r in wr.db('SELECT ID, LogTitle FROM quest_template'):
        e[('q', r[0])] = re.sub(r'\s+', ' ', r[1])
    return e


# ------------------------------------------------------------------ Bauen

def stueck(quelle, typ, ref, titel, text, ab, grund, namen=(), schlagworte='', fraktion=0, zone=0, stufe=0, bis=None):
    return {'quelle': quelle, 'typ': typ, 'ref': str(ref), 'titel': titel, 'text': text, 'ab': ab, 'bis': LETZTE if bis is None else bis,
            'grund': grund, 'namen': [n for n in namen if n], 'schlagworte': schlagworte, 'fraktion': fraktion,
            'zone': zone, 'stufe': stufe}


def korpus_bauen(log=print):
    t0 = time.time()
    seiten = wr.db('SELECT typ, id, titel, stufe, ab, text, fakten, links FROM sw_wdb_seite')
    web = wr.db('SELECT typ, id, titel, stufe, ab, text, fakten, links FROM sw_wdb_web')
    tipps = {(r[0], r[1]): r[2] for r in wr.db(
        "SET SESSION group_concat_max_len = 20000; "
        "SELECT typ, ziel, GROUP_CONCAT(text SEPARATOR ' | ') FROM sw_wdb_tipp WHERE status = 1 GROUP BY typ, ziel",
        'acore_characters') if len(r) >= 3}
    wissen = wr.db('SELECT quelle, ref, art, zone, fraktion, min_state, max_state, min_stufe, titel, namen, text FROM sw_wissen')
    eng = englisch()
    zn = zweitnamen()
    log('gelesen: %d Almanach-Seiten, %d Gegner/Gebiete, %d Tipp-Ziele, %d Wissenskarten, %d englische Namen (%.0f s)'
        % (len(seiten), len(web), len(tipps), len(wissen), len(eng), time.time() - t0))

    roh = {}   # (typ, id) → dict(titel, stufe, ab, text, fakten, links)
    for r in seiten + web:
        if len(r) < 8:
            continue
        roh[(r[0], r[1])] = {'titel': r[2], 'stufe': int(r[3] or 0), 'ab': int(r[4] or 0), 'text': r[5],
                             'fakten': j(r[6]), 'links': j(r[7])}

    # 1. Instanzen und Gebiete nach Name
    ort_ab = {}
    for (typ, id_), s in roh.items():
        if typ in 'mg':
            d = DUNGEON_AB.get(namen_norm(s['titel']), 0)
            ort_ab['%s:%s' % (typ, id_)] = (max(s['ab'], d), 'ort %s' % PHASEN[d] if d > s['ab'] else '')
    # 2. Gegner nach Fundorten, ohne Fundort nach genannten Instanzen
    npc_ab = {}
    for (typ, id_), s in roh.items():
        if typ != 'n':
            continue
        orte = set((s['links'].get('g') or {}).values())
        for k in s['links'].get('karten') or []:
            if k.get('g'):
                orte.add('g:%s' % k['g'])
        orte = [o for o in orte if isinstance(o, str) and o in ort_ab]
        if orte:
            a = min(ort_ab[o][0] for o in orte)
            grund = 'fundorte %s' % PHASEN[a] if a > s['ab'] else ''
        else:
            a = dungeons_im_text(s['titel'] + ' ' + s['text'])
            grund = 'text nennt Instanz %s' % PHASEN[a] if a > s['ab'] else ''
        npc_ab[id_] = (max(s['ab'], a), grund)

    # 3. Fraktion/Gebiet der Quests aus sw_wissen
    quest_info = {}
    for r in wissen:
        if r[0] == '3':
            quest_info[r[1]] = (int(r[4]), int(r[3]))

    docs = []
    zaehler = collections.Counter()
    for (typ, id_), s in roh.items():
        if s['titel'].startswith('<UNUSED>') or s['titel'].startswith('<NYI>'):
            continue
        ab, gruende = s['ab'], ['almanach ab %s' % PHASEN[min(s['ab'], LETZTE)]]
        if typ in 'mg':
            a, g = ort_ab['%s:%s' % (typ, id_)]
        elif typ == 'n':
            a, g = npc_ab[id_]
        elif typ == 'i':
            quellen = (s['fakten'] or {}).get('quellen') or []
            namen_n = (s['links'].get('n') or {})
            werte = []
            for q in quellen:
                if q.get('drop'):
                    nid = str(namen_n.get(q['drop'], ''))
                    orte = [DUNGEON_AB.get(namen_norm(o.get('zone', '')), 0) for o in q.get('orte') or []]
                    if orte:
                        werte.append(min(orte))
                    elif nid in npc_ab:
                        werte.append(npc_ab[nid][0])
                    else:
                        werte.append(0)
                else:
                    werte.append(0)
            a = min(werte) if werte else 0
            g = 'beutequellen %s' % PHASEN[a] if a > s['ab'] else ''
        elif typ == 'q':
            a = dungeons_im_text(s['titel'] + ' ' + s['text'])
            g = 'text nennt Instanz %s' % PHASEN[a] if a > s['ab'] else ''
        else:
            a, g = 0, ''
        if g:
            gruende.append(g)
        ab = max(ab, a)
        sp = ab_sperre(s['titel'])                      # die Seite selbst sperrt nur ihr Titel …
        if sp > ab:
            gruende.append('sperrliste (titel) %s' % PHASEN[sp])
            ab = sp
        text = sauber(s['text'])
        tipp = [sauber(t) for t in tipps.get((typ, id_), '').split(' | ') if t.strip()]
        if tipp:
            text += '\n# Tipps\n' + '\n'.join('- ' + t[:400] for t in tipp[:6])
        text, spaeter = zeilen_markieren(text, ab)      # … Zeilen mit Späterem erscheinen erst in ihrer Phase
        if spaeter:
            gruende.append('%d zeile(n) erst später' % spaeter)
            zaehler['seiten mit späteren zeilen'] += 1
        fr, zone = quest_info.get(id_, (0, 0)) if typ == 'q' else (0, 0)
        namen = [s['titel']] + zn.get(s['titel'], []) + [eng.get((typ, id_), '')]
        docs.append(stueck('almanach', typ, id_, s['titel'], text, min(ab, LETZTE), '; '.join(gruende), namen,
                           fraktion=fr, zone=zone, stufe=s['stufe']))
        zaehler['almanach-' + typ] += 1

    for quelle, ref, art, zone, fr, mins, maxs, minstufe, titel, namen, text in (r for r in wissen if len(r) >= 11):
        if quelle == '3' or titel.startswith('<UNUSED>'):
            continue
        ab = max(ab_state(int(mins)), ab_stufe(int(minstufe)))
        gruende = ['min_state %s → %s' % (mins, PHASEN[ab])]
        sp = ab_sperre(titel + ' ' + text)
        if sp > ab:
            gruende.append('sperrliste %s' % PHASEN[sp])
            ab = sp
        typ = {'1': 'k', '2': 'k', '4': 'd', '5': 'w'}.get(quelle, 'x')
        w = [x for x in re.findall(r"[A-Za-z']+", namen) if not x.startswith('kz')]
        eng_namen = [x for x in w if len(x) >= 5] + [' '.join(w[k:k + 2]) for k in range(len(w) - 1)]
        docs.append(stueck('kodex' if typ == 'k' else {'d': 'dienst', 'w': 'reise'}.get(typ, 'wissen'), typ, ref, titel,
                           text, ab, '; '.join(gruende), [titel] + zn.get(titel, []) + eng_namen, schlagworte=namen,
                           fraktion=int(fr), zone=int(zone), bis=bis_state(int(maxs))))
        zaehler['wissen-' + typ] += 1

    for titel, sw, text in artikel_lesen():
        slug = re.sub(r'[^a-z0-9]+', '-', titel.lower().replace('ä', 'ae').replace('ö', 'oe').replace('ü', 'ue')
                      .replace('ß', 'ss')).strip('-')
        docs.append(stueck('artikel', 'a', slug, titel, text, 0, 'artikel (ohne Sperrliste)', [titel], schlagworte=sw))
        zaehler['artikel'] += 1

    for phase, titel, satz, lore in kapitel_lesen():
        if phase not in IDX:
            continue
        docs.append(stueck('kapitel', 'c', phase, 'Kapitel: ' + titel, satz + '\n' + lore, IDX[phase],
                           'kapitel %s' % phase, [titel]))
        zaehler['kapitel'] += 1
    log('Korpus: %d Stücke (%s), %.0f s' % (len(docs), ', '.join('%s %d' % kv for kv in sorted(zaehler.items())),
                                           time.time() - t0))
    return docs


def schreiben(docs, datei, log=print):
    os.makedirs(os.path.dirname(os.path.abspath(datei)), exist_ok=True)
    tmp = datei + '.neu'
    if os.path.exists(tmp):
        os.remove(tmp)
    c = sqlite3.connect(tmp)
    c.executescript('''
        PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF;
        CREATE TABLE meta (k TEXT PRIMARY KEY, v TEXT);
        CREATE TABLE stueck (id INTEGER PRIMARY KEY, quelle TEXT, typ TEXT, ref TEXT, titel TEXT, text TEXT,
            fraktion INTEGER, zone INTEGER, stufe INTEGER, kapitel_ab INTEGER, kapitel_bis INTEGER, grund TEXT, hash TEXT);
        CREATE INDEX stueck_ref ON stueck (typ, ref);
        CREATE VIRTUAL TABLE stueck_fts USING fts5 (titel, namen, text, content='',
            tokenize = 'unicode61 remove_diacritics 0');
        CREATE TABLE name (schluessel TEXT, stueck INTEGER, woerter INTEGER);
        CREATE TABLE name_einzeln (schluessel TEXT PRIMARY KEY, erster TEXT, laenge INTEGER) WITHOUT ROWID;
    ''')
    einzeln = set()
    for i, d in enumerate(docs, 1):
        h = hashlib.sha1((d['titel'] + '\n' + d['text']).encode('utf-8')).hexdigest()[:16]
        klar = sichtbar(d['text'], LETZTE)   # Marken raus, alle Zeilen in den Volltext
        c.execute('INSERT INTO stueck VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                  (i, d['quelle'], d['typ'], d['ref'], d['titel'], d['text'], d['fraktion'], d['zone'], d['stufe'],
                   d['ab'], d['bis'], d['grund'], h))
        c.execute('INSERT INTO stueck_fts (rowid, titel, namen, text) VALUES (?,?,?,?)',
                  (i, ' '.join(woerter(d['titel'])), ' '.join(woerter(' '.join(d['namen'][1:]) + ' ' + d['schlagworte'])),
                   ' '.join(woerter(klar))))
        for n in dict.fromkeys(namen_norm(x) for x in d['namen']):
            if len(n) >= 4 and n not in STOPP:
                c.execute('INSERT INTO name VALUES (?,?,?)', (n, i, n.count(' ') + 1))
                if ' ' not in n:
                    einzeln.add(n)
    c.executemany('INSERT INTO name_einzeln VALUES (?,?,?)', ((n, n[0], len(n)) for n in einzeln))
    c.executescript('''
        CREATE INDEX name_schluessel ON name (schluessel);
        CREATE INDEX name_einzeln_l ON name_einzeln (erster, laenge);
        INSERT INTO stueck_fts (stueck_fts) VALUES ('optimize');
    ''')
    meta = {'version': VERSION, 'stand': time.strftime('%Y-%m-%d %H:%M:%S'), 'phasen': PHASEN, 'stuecke': len(docs),
            'quellen': collections.Counter(d['quelle'] + '-' + d['typ'] for d in docs),
            # Regeln für andere Sprachen (PHP in features/fragt_cain.php): eine Quelle, hier
            'regeln': {'stopp': sorted(STOPP), 'endungen': list(wr.ENDUNGEN), 'artikel': sorted(ARTIKEL_WOERTER),
                       'apostrophe': list(APOSTROPHE), 'rrf_k': RRF_K, 'mischen_aus': MISCHEN_AUS,
                       'mischen_fest': MISCHEN_FEST, 'gruppe': GRUPPE, 'titelgewicht': [3.0, 3.0, 1.0],
                       'sperr': {PHASEN[i]: sperr(i) for i in range(1, len(PHASEN))},
                       'schreibweisen': SCHREIBWEISEN},
            'kapitel': {ph: titel for ph, titel, _satz, _lore in kapitel_lesen()}}
    c.executemany('INSERT INTO meta VALUES (?,?)', ((k, json.dumps(v, ensure_ascii=False)) for k, v in meta.items()))
    c.commit()
    c.execute('VACUUM')
    c.close()
    os.replace(tmp, datei)
    log('geschrieben: %s (%.1f MB)' % (datei, os.path.getsize(datei) / 1e6))


# ------------------------------------------------------------------ Suchen

class Index:
    def __init__(self, datei):
        if not os.path.exists(datei):
            raise SystemExit('Index fehlt: %s – erst „bauen“' % datei)
        self.c = sqlite3.connect('file:%s?mode=ro' % datei, uri=True)
        self.meta = {k: json.loads(v) for k, v in self.c.execute('SELECT k, v FROM meta')}
        if self.meta.get('phasen') != PHASEN:
            print('Achtung: Phasenliste im Index weicht von weltwissen.tsv ab – neu bauen', file=sys.stderr)

    def stichwort(self, frage, p, fraktion, n=200):
        w = list(dict.fromkeys(woerter(frage)))
        if not w:
            return []
        q = ' OR '.join('"%s"' % x for x in w)
        return self.c.execute(
            'SELECT stueck_fts.rowid, bm25(stueck_fts, 3.0, 3.0, 1.0) FROM stueck_fts JOIN stueck s ON s.id = stueck_fts.rowid '
            'WHERE stueck_fts MATCH ? AND s.kapitel_ab <= ? AND s.kapitel_bis >= ? AND s.fraktion IN (0, ?) '
            'ORDER BY 2, 1 LIMIT ?', (q, p, p, fraktion, n)).fetchall()

    def namen(self, frage, p, fraktion):
        w = namen_norm(frage).split()
        kand = {}
        for n in range(min(5, len(w)), 0, -1):
            for s in range(len(w) - n + 1):
                kand.setdefault(' '.join(w[s:s + n]), (n, range(s, s + n)))
        kand = {k: v for k, v in kand.items() if len(k) >= 4 and k not in STOPP}
        punkte, getroffen = collections.defaultdict(float), set()
        if kand:
            zahl = dict(self.c.execute('SELECT schluessel, COUNT(*) FROM name WHERE schluessel IN (%s) GROUP BY schluessel'
                                       % ','.join('?' * len(kand)), list(kand)).fetchall())
            for k, z in zahl.items():
                getroffen.update(kand[k][1])
                self._punkte(punkte, k, kand[k][0] / math.log(2 + z), p, fraktion)
        for s, wort in enumerate(w):
            if s in getroffen or len(wort) < 5 or wort in STOPP:
                continue
            grenze = 1 if len(wort) < 8 else 2
            for (k,) in self.c.execute('SELECT schluessel FROM name_einzeln WHERE erster = ? AND laenge BETWEEN ? AND ?',
                                       (wort[0], len(wort) - grenze, len(wort) + grenze)):
                if k != wort and lev(wort, k, grenze) <= grenze:
                    z = self.c.execute('SELECT COUNT(*) FROM name WHERE schluessel = ?', (k,)).fetchone()[0]
                    self._punkte(punkte, k, 0.5 / math.log(2 + z), p, fraktion)
        return sorted(punkte.items(), key=lambda x: (-x[1], x[0]))

    def _punkte(self, punkte, schluessel, gewicht, p, fraktion):
        for (i,) in self.c.execute('SELECT n.stueck FROM name n JOIN stueck s ON s.id = n.stueck WHERE n.schluessel = ? '
                                   'AND s.kapitel_ab <= ? AND s.kapitel_bis >= ? AND s.fraktion IN (0, ?)',
                                   (schluessel, p, p, fraktion)):
            punkte[i] = max(punkte[i], gewicht)

    def suche(self, frage, phase, fraktion=0, n=8):
        """→ {'gesperrt': Name} oder {'treffer': [dict(id, quelle, typ, ref, titel, text, kapitel_ab, wert)]}"""
        p = IDX[phase]
        name = treffer(frage, sperr(p))
        if name:
            return {'gesperrt': name}
        s = collections.defaultdict(float)
        for liste in (self.stichwort(frage, p, fraktion), self.namen(frage, p, fraktion)):
            for rang, (i, _x) in enumerate(liste[:200]):
                s[i] += 1 / (RRF_K + rang + 1)
        kand, gesehen = [], set()
        for i, wert in sorted(s.items(), key=lambda x: (-x[1], x[0])):
            r = self.c.execute('SELECT id, quelle, typ, ref, titel, text, kapitel_ab FROM stueck WHERE id = ?', (i,)).fetchone()
            t = titel_norm(r[4])
            if t in gesehen:
                continue
            gesehen.add(t)
            kand.append({'id': r[0], 'quelle': r[1], 'typ': r[2], 'ref': r[3], 'titel': r[4], 'text': sichtbar(r[5], p),
                         'kapitel_ab': PHASEN[r[6]], 'wert': wert})   # ungerundet: PHP sortiert gleich
            if len(kand) >= MISCHEN_AUS:
                break
        return {'treffer': mischen(kand, n)}


# ------------------------------------------------------------------ Befehle

def phase_von(args):
    if args.phase:
        if args.phase not in IDX:
            raise SystemExit('Phase %s unbekannt' % args.phase)
        return args.phase
    return wr.aktuelle_phase()


def cmd_bauen(args):
    t0 = time.time()
    schreiben(korpus_bauen(), args.datei)
    print('fertig in %.0f s' % (time.time() - t0))


def cmd_suche(args):
    idx, phase = Index(args.datei), phase_von(args)
    t0 = time.perf_counter()
    e = idx.suche(args.frage, phase, args.fraktion, args.n)
    ms = (time.perf_counter() - t0) * 1000
    if 'gesperrt' in e:
        print('gesperrt in %s: „%s“ (%.0f ms)' % (phase, e['gesperrt'], ms))
        return
    for t in e['treffer']:
        print('%-8s %s:%-8s %-45s ab %-7s %.4f  %s' % (t['quelle'], t['typ'], t['ref'], t['titel'][:45], t['kapitel_ab'],
                                                      t['wert'], re.sub(r'\s+', ' ', t['text'])[:90]))
    print('(%d Treffer, %s, %.0f ms)' % (len(e['treffer']), phase, ms))


def cmd_probe(args):
    idx, phase = Index(args.datei), phase_von(args)
    fragen = json.load(open(args.gold, encoding='utf-8'))
    hit8 = hit3 = mrr = n = fok = fn = 0
    art = collections.defaultdict(lambda: [0, 0])
    zeilen, t0 = [], time.perf_counter()
    for f in fragen:
        e = idx.suche(f['frage'], phase, f.get('fraktion', 0), 8)
        titel = [t['titel'] for t in e.get('treffer', [])]
        nt = [titel_norm(t) for t in titel]
        zeig = ('gesperrt „%s“' % e['gesperrt']) if 'gesperrt' in e else ' | '.join(titel[:3])
        if f['art'] == 'falle':
            fn += 1
            ok = 'gesperrt' in e or not any(titel_norm(v) in nt for v in f['verboten'])
            fok += ok
            zeilen.append('%-3s %-12s %-4s %s → %s' % (f['nr'], 'falle', 'OK' if ok else 'LECK', f['frage'], zeig))
            continue
        n += 1
        ziele = {titel_norm(z) for z in f['ziele']}
        rang = next((k + 1 for k, t in enumerate(nt) if t in ziele), 0)
        hit8 += rang > 0
        hit3 += 0 < rang <= 3
        mrr += 1 / rang if rang else 0
        art[f['art']][0] += rang > 0
        art[f['art']][1] += 1
        zeilen.append('%-3s %-12s %-4s %s → %s' % (f['nr'], f['art'], ('#%d' % rang) if rang else '—', f['frage'], zeig))
    ms = (time.perf_counter() - t0) * 1000 / max(1, len(fragen))
    print('Index %s (Stand %s), Phase %s, %d Goldfragen' % (args.datei, idx.meta.get('stand'), phase, len(fragen)))
    print('Treffer@8 %d/%d (%.0f %%), Treffer@3 %d/%d, MRR %.2f, Fallen dicht %d/%d, %.0f ms je Frage'
          % (hit8, n, 100 * hit8 / max(1, n), hit3, n, mrr / max(1, n), fok, fn, ms))
    print('je Art: ' + ', '.join('%s %d/%d' % (a, v[0], v[1]) for a, v in sorted(art.items())))
    if args.v:
        print('\n'.join(zeilen))
    else:
        print('\n'.join(z for z in zeilen if ' — ' in z or 'LECK' in z))
    return 0 if fok == fn else 1


def cmd_zeige(args):
    idx = Index(args.datei)
    typ, _, ref = args.ziel.partition(':')
    rows = idx.c.execute('SELECT id, quelle, typ, ref, titel, fraktion, zone, kapitel_ab, kapitel_bis, grund, text FROM stueck '
                         'WHERE typ = ? AND ref = ?', (typ, ref)).fetchall()
    if not rows:
        print('nichts unter %s' % args.ziel)
    for r in rows:
        print('#%d %s %s:%s „%s“ Fraktion %d Zone %d – Kapitel %s bis %s' % (r[0], r[1], r[2], r[3], r[4], r[5], r[6],
                                                                            PHASEN[r[7]], PHASEN[r[8]]))
        print('  Herleitung: %s' % r[9])
        print('  ' + re.sub(r'\s+', ' ', r[10].replace('\x01', '¦'))[:300])
        namen = [x for (x,) in idx.c.execute('SELECT schluessel FROM name WHERE stueck = ?', (r[0],))]
        print('  Namen: %s' % ' | '.join(namen))


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split('\n')[0])
    ap.add_argument('--datei', default=DATEI, help='Index-Datei (Vorgabe %(default)s, Umgebung SW_WISSEN_DATEI)')
    sub = ap.add_subparsers(dest='cmd', required=True)
    sub.add_parser('bauen')
    s = sub.add_parser('suche')
    s.add_argument('frage')
    s.add_argument('--phase')
    s.add_argument('--fraktion', type=int, default=0)
    s.add_argument('-n', type=int, default=8)
    p = sub.add_parser('probe')
    p.add_argument('--gold', default=GOLD)
    p.add_argument('--phase')
    p.add_argument('-v', action='store_true', help='alle Fragen zeigen, nicht nur Fehlgriffe')
    z = sub.add_parser('zeige')
    z.add_argument('ziel', help='typ:ref, z. B. q:12, i:5191, n:3654, k:90000015, a:auktionshaus')
    args = ap.parse_args(argv)
    return {'bauen': cmd_bauen, 'suche': cmd_suche, 'probe': cmd_probe, 'zeige': cmd_zeige}[args.cmd](args) or 0


if __name__ == '__main__':
    sys.exit(main())
