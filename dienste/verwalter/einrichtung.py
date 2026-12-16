#!/usr/bin/env python3
"""Helfer für den Einrichtungsassistenten (SW-2), aufgerufen von werkzeuge/sw-stunde-null.sh.

  zeitalter --brackets "0 1_19 …" --kapitel server/lua_scripts/Wissensdatenbank/Kapitel.lua [--verlauf …/erweiterung-verlauf.tsv]
            [--mmaps 000=531,001=779,530=499,571=434] [--portal client/portal]
      Welche Zeitalter sind bereit, was bringt jedes mit sich (JSON nach stdout). Bereit = Kapiteltext da, Wegenetz aller
      nötigen Kontinente da (ohne --mmaps nicht geprüft), Portal-Datei für den Client da. „erprobt“ = zuletzt erfolgreich
      erreicht laut Wechselverlauf (nur Hinweis).
  einstellungen <datei> --zeitalter <zeitalter.json>
      Einstellungen der Website (k=v je Zeile) streng prüfen und bereinigt als k=v ausgeben. Unbekanntes wird ignoriert,
      Ungültiges bricht mit Meldung ab (Rückgabe 1).
  env-setzen <.env> SCHLUESSEL WERT
      Eine Zeile der .env ersetzen oder anhängen (andere Zeilen bleiben unberührt, nichts wird ausgegeben).
"""
import argparse
import json
import os
import re
import sys

ERWEITERUNG = ['Classic', 'The Burning Crusade', 'Wrath of the Lich King']
KONTINENTE = [('000', 'Östliche Königreiche'), ('001', 'Kalimdor'), ('530', 'Scherbenwelt'), ('571', 'Nordend')]


def cap(ph: str) -> int:  # wie cap() in werkzeuge/sw-erweiterung.sh
    a, _, r = ph.partition('_')
    return int(a) if a in ('60', '70', '80') else int(r.split('_')[0])


def erw(ph: str) -> int:
    c = cap(ph)
    return 0 if c <= 60 else (1 if c <= 70 else 2)


def kapitel(pfad: str) -> dict:
    """phase → {titel, satz, neu[]} aus Kapitel.lua (Einträge beginnen mit „phase = "…"“)."""
    try:
        text = open(pfad, encoding='utf-8').read()
    except OSError:
        return {}
    erg = {}
    teile = re.split(r'(?=phase = ")', text)
    for t in teile[1:]:
        m = re.match(r'phase = "([0-9_]+)"', t)
        if not m:
            continue
        titel = re.search(r'titel = "([^"]*)"', t)
        satz = re.search(r'satz = "([^"]*)"', t)
        neu = re.search(r'neu = \{(.*?)\}', t, re.S)
        erg[m.group(1)] = {
            'titel': titel.group(1) if titel else '',
            'satz': satz.group(1) if satz else '',
            'neu': re.findall(r'"([^"]*)"', neu.group(1)) if neu else [],
        }
    return erg


def verlauf(pfad: str) -> dict:
    """phase → Zeitpunkt, zu dem sie zuletzt erfolgreich erreicht wurde (Wechsel „fertig“ oder Neubeginn)."""
    erg = {}
    try:
        zeilen = open(pfad, encoding='utf-8').read().splitlines()
    except OSError:
        return erg
    for z in zeilen:
        f = z.split('\t')
        if len(f) >= 5 and f[4] in ('fertig', 'neubeginn'):
            erg[f[2]] = f[0]
    return erg


def zeitalter(a) -> int:

    kap = kapitel(a.kapitel)
    zuletzt = verlauf(a.verlauf) if a.verlauf else {}
    kacheln = {}
    for teil in filter(None, a.mmaps.split(',')):
        k, _, n = teil.partition('=')
        kacheln[k] = int(n or 0)

    liste = []
    for ph in a.brackets.split():
        if ph in ('0', 'off'):
            continue
        e = erw(ph)
        noetig = KONTINENTE[:2 + e]
        gruende = []
        if not kap.get(ph, {}).get('titel'):
            gruende.append('Kein Kapiteltext (Chronik, Questhilfe, Zeitung)')
        fehlt = [n for k, n in noetig if kacheln.get(k, 0) <= 0] if kacheln else []
        if fehlt:
            gruende.append('Wegenetz fehlt: ' + ', '.join(fehlt))
        # Client-Patchdatei nur prüfen, wo der Server sie ausliefert (sonst gehört sie nicht zur Bereitschaft des Servers)
        portal = os.path.join(a.portal, 'patch-p-%s.mpq' % ('classic' if e == 0 else 'offen'))
        if a.portal and os.path.isdir(a.portal) and not os.path.isfile(portal):
            gruende.append('Client-Datei fehlt: ' + portal)
        voelker = ['Draenei', 'Blutelfen'] if e >= 1 else []
        liste.append({
            'phase': ph,
            'bereit': not gruende,
            'gruende': gruende,
            'erprobt': zuletzt.get(ph, ''),
            'erweiterung': ERWEITERUNG[e],
            'hoechststufe': cap(ph),
            'kontinente': [n for _, n in noetig],
            'neue_voelker': voelker,
            'todesritter': e >= 2,
            'berufe': (['Juwelierskunst'] if e >= 1 else []) + (['Inschriftenkunde'] if e >= 2 else []),
            'titel': kap.get(ph, {}).get('titel', ''),
            'satz': kap.get(ph, {}).get('satz', ''),
            'neu': kap.get(ph, {}).get('neu', []),
        })
    json.dump({'zeitalter': liste, 'wegenetz_geprueft': bool(kacheln)}, sys.stdout, ensure_ascii=False, indent=1)
    print()
    return 0


# Die Phasen (Kapitel) des Servers in Reihenfolge; eine Quelle für Assistent und Zeitalterwechsel
BRACKETS = ('0 1_19 20_29 30_39 40_49 50_59_1 50_59_2 60_1_1 60_1_2 60_2_1 60_2_2 60_3_1 60_3_2 60_3_3 61_64 65_69 '
            '70_1_1 70_1_2 70_2_1 70_2_2 70_2_3 70_3_1 70_3_2 70_4_1 70_4_2 70_5 70_6_1 70_6_2 70_6_3 71_74 75_79 '
            '80_1_1 80_1_2 80_1_3 80_2 80_3 80_4_1 80_4_2')

REALM_TYPEN = {'0': 'PvE', '1': 'PvP', '6': 'RP', '8': 'RP-PvP'}
NAME_RE = re.compile(r"^[0-9A-Za-zÄÖÜäöüß][0-9A-Za-zÄÖÜäöüß .'-]{0,31}$")
ADRESSE_RE = re.compile(r'^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$')


def einstellungen(a) -> int:
    roh = {}
    for z in open(a.datei, encoding='utf-8').read().splitlines():
        k, sep, v = z.partition('=')
        if sep:
            roh[k.strip()] = v.strip()
    bereit = {z['phase'] for z in json.load(open(a.zeitalter, encoding='utf-8'))['zeitalter'] if z['bereit']}
    aus = {}
    if 'realm_name' in roh:
        if not NAME_RE.match(roh['realm_name']):
            print('Realm-Name ungültig (1–32 Zeichen: Buchstaben, Ziffern, Leerzeichen, . \' -)', file=sys.stderr)
            return 1
        aus['realm_name'] = roh['realm_name']
    if 'realm_adresse' in roh:
        if not ADRESSE_RE.match(roh['realm_adresse']):
            print('Spiel-Adresse ungültig (Domain oder IP, ohne http:// und Port)', file=sys.stderr)
            return 1
        aus['realm_adresse'] = roh['realm_adresse']
    if 'website_url' in roh:
        if not re.match(r'^https?://[a-z0-9.-]+(:[0-9]{1,5})?$', roh['website_url']):
            print('Website-Adresse ungültig (z. B. https://wow.example.org, ohne Pfad)', file=sys.stderr)
            return 1
        aus['website_url'] = roh['website_url']
    if 'realm_typ' in roh:
        if roh['realm_typ'] not in REALM_TYPEN:
            print('Realm-Typ ungültig: ' + roh['realm_typ'], file=sys.stderr)
            return 1
        aus['realm_typ'] = roh['realm_typ']
    if 'phase' in roh:
        if roh['phase'] not in bereit:
            print('Startzeitalter nicht bereit oder unbekannt: ' + roh['phase'], file=sys.stderr)
            return 1
        aus['phase'] = roh['phase']
    if 'wechsel' in roh:
        if roh['wechsel'] not in ('auto', 'hand', 'nie'):
            print('Wechselplan ungültig: ' + roh['wechsel'], file=sys.stderr)
            return 1
        aus['wechsel'] = roh['wechsel']
    # Stufe 3: Bots, Wirtschaft, Dienste – Zahlen in Grenzen, Schalter 0/1
    grenze = a.bots_grenze or 5000
    for k, v in roh.items():
        if k in ZAHLEN:
            lo, hi, ganz = ZAHLEN[k]
            if k == 'bots_zahl':
                hi = min(hi, grenze)
            try:
                x = float(v)
            except ValueError:
                x = None
            if x is None or not (lo <= x <= hi) or (ganz and x != int(x)):
                print(f'{k}: {v} liegt nicht zwischen {lo} und {hi}', file=sys.stderr)
                return 1
            aus[k] = str(int(x)) if ganz else ('%g' % x)
        elif k in SCHALTER:
            if v not in ('0', '1'):
                print(f'{k}: nur 0 oder 1', file=sys.stderr)
                return 1
            aus[k] = v
        elif k == 'ki_schluessel':
            if v not in ('', 'aus') and not re.match(r'^sk-or-[A-Za-z0-9_-]{16,200}$', v):
                print('KI-Schlüssel hat nicht die Form eines OpenRouter-Schlüssels (sk-or-…)', file=sys.stderr)
                return 1
            if v:
                aus[k] = 'neu' if v != 'aus' else 'aus'   # nie den Schlüssel ausgeben – der Host liest ihn aus der Datei
    if 'ki_ollama' in roh:   # lokales Ollama statt OpenRouter: Adresse host:port (vom Docker-Host aus erreichbar) und Modellname
        if not re.match(r'^[A-Za-z0-9.-]{1,120}:[0-9]{2,5}$', roh['ki_ollama']):
            print('Ollama-Adresse: Rechner:Port, z. B. host.docker.internal:11434', file=sys.stderr)
            return 1
        if not re.match(r'^[A-Za-z0-9][A-Za-z0-9._:/-]{0,79}$', roh.get('ki_ollama_modell', '')):
            print('Ollama-Modell: Name wie gemma3:12b', file=sys.stderr)
            return 1
        aus['ki_ollama'] = roh['ki_ollama']; aus['ki_ollama_modell'] = roh['ki_ollama_modell']
    for k, v in aus.items():
        print(f'{k}={v}')
    return 0


# Stufe 3 (SW-2): Wertebereiche (von, bis, ganzzahlig) und Schalter des Assistenten
ZAHLEN = {
    'bots_zahl': (0, 5000, True), 'bots_wellen_stunden': (0, 48, True), 'bots_horde': (10, 90, True),
    'rate_xp': (0.25, 5, False), 'rate_gold': (0.25, 5, False), 'rate_beute': (0.25, 5, False), 'rate_ruf': (0.25, 5, False),
    'rate_reparatur': (0, 5, False), 'ah_einlage': (0, 5, False), 'ah_anteil': (0, 5, False),
    'startgold': (0, 1000000, True), 'verbaende': (0, 40, True), 'aufschlag': (0, 200, True),
    'ki_tagesgrenze': (0, 1000, False),
}
SCHALTER = {'sys_lebensglut', 'sys_seelenfaden', 'sys_belagerung', 'sys_hueter', 'haendler', 'echte_nachfrage',
            'verzaubern', 'herstellen', 'respawn_nachfrage', 'vorraete', 'sprachchat', 'schankraum'}

# Wohin ein Wert geht: sw_bot_einstellung-Schlüssel. „Conf:<datei>:<Schlüssel>“ übernimmt server/entrypoint.sh beim
# Weltstart in die Konfiguration (nur beim Start gelesen); die anderen liest die Welt zur Laufzeit (Playerbots 0038/0092).
PB = 'Conf:playerbots.conf:Playerbots.'
WS = 'Conf:worldserver.conf:'
ZIELE = {
    'bots_horde': [PB + 'RandomBotHordeRatio'],
    'sys_lebensglut': ['Lebensglut.Enable'], 'sys_seelenfaden': ['Seelenfaden.Enable'],
    'sys_belagerung': ['Fernhandel.Enable', 'Conf:mod_city_siege.conf:CitySiege.Enabled'],
    'sys_hueter': ['Seelenfaden.Hueter.Enable'],
    'rate_xp': [WS + 'Rate.XP.Kill', WS + 'Rate.XP.Quest', WS + 'Rate.XP.Explore'],
    'rate_gold': [WS + 'Rate.Drop.Money'],
    'rate_beute': [WS + 'Rate.Drop.Item.' + q for q in ('Poor', 'Normal', 'Uncommon', 'Rare', 'Epic')],
    'rate_ruf': [WS + 'Rate.Reputation.Gain'],
    'rate_reparatur': [WS + 'Rate.RepairCost'], 'ah_einlage': [WS + 'Rate.Auction.Deposit'], 'ah_anteil': [WS + 'Rate.Auction.Cut'],
    'startgold': [WS + 'StartPlayerMoney'],
    'haendler': [PB + 'BotAuction.Trader.Enable'], 'echte_nachfrage': [PB + 'BotAuction.Trader.EchteNachfrage'],
    'verbaende': ['Supplies.BandageStock'], 'vorraete': ['Supplies.Enable'],
    'verzaubern': ['Enchant.Service'], 'aufschlag': ['Enchant.MarginPercent'], 'herstellen': [PB + 'BotAuction.Craft.Enable'],
    'respawn_nachfrage': [WS + 'Sw.Respawn.Nachfrage.Enable'],
}


def sql(a) -> int:
    """Geprüfte k=v-Zeilen (stdin) → SQL für acore_characters.sw_bot_einstellung (Bots.Max = erste Welle)."""
    werte = dict(z.split('=', 1) for z in sys.stdin.read().splitlines() if '=' in z)
    zeilen = []
    for k, ziele in ZIELE.items():
        if k in werte:
            zeilen += [(z, werte[k]) for z in ziele]
    if 'bots_zahl' in werte:
        n = int(werte['bots_zahl'])
        zeilen += [(PB + 'MaxRandomBots', str(n)), (PB + 'MinRandomBots', str(min(n, max(n // 4, 0)))),
                   ('Bots.Max', str(wellen_plan(n, int(werte.get('bots_wellen_stunden', '0')), 0)[0][1])),
                   ('Bots.Min', str(min(n, max(n // 4, 0))))]
    print("CREATE TABLE IF NOT EXISTS acore_characters.sw_bot_einstellung (schluessel VARCHAR(80) NOT NULL PRIMARY KEY, "
          "wert VARCHAR(40) NOT NULL, von VARCHAR(40) NOT NULL DEFAULT '', "
          "geaendert TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP);")
    for k, v in zeilen:
        assert re.match(r'^[A-Za-z0-9_.:-]+$', k) and re.match(r'^-?[0-9.]+$', v)
        print(f"INSERT INTO acore_characters.sw_bot_einstellung (schluessel, wert, von) VALUES ('{k}', '{v}', 'Einrichtung') "
              f"ON DUPLICATE KEY UPDATE wert = VALUES(wert), von = VALUES(von);")
    return 0


def wellen_plan(n: int, stunden: int, start: int) -> list:
    """Ankunft in Wellen: ein Viertel sofort, der Rest gleichmäßig über die Stunden (stündlich)."""
    if stunden <= 0 or n <= 0:
        return [(start, n)]
    erst = max(min(n, 20), n // 4)
    plan = [(start, erst)]
    for h in range(1, stunden + 1):
        plan.append((start + h * 3600, erst + round((n - erst) * h / stunden)))
    return plan


def wellen(a) -> int:
    for t, n in wellen_plan(a.zahl, a.stunden, a.start):
        print(f'{t}\t{n}')
    return 0


def env_setzen(a) -> int:
    if not re.match(r'^[A-Z][A-Z0-9_]*$', a.schluessel) or '\n' in a.wert:
        print('Schlüssel/Wert ungültig', file=sys.stderr)
        return 1
    try:
        zeilen = open(a.env, encoding='utf-8').read().splitlines()
    except FileNotFoundError:
        zeilen = []
    neu = f'{a.schluessel}={a.wert}'
    treffer = [i for i, z in enumerate(zeilen) if z.startswith(a.schluessel + '=')]
    if treffer:
        for i in treffer:
            zeilen[i] = neu
    else:
        zeilen.append(neu)
    tmp = a.env + '.einrichtung-tmp'
    with open(tmp, 'w', encoding='utf-8') as f:
        f.write('\n'.join(zeilen) + '\n')
    try:
        os.chmod(tmp, os.stat(a.env).st_mode & 0o7777)
    except FileNotFoundError:
        pass
    os.replace(tmp, a.env)
    return 0


# ---------------------------------------------------------------------------------------------------------------------
# Abschluss des Assistenten („Fertig“): Auftrag prüfen, Einstellungen anwenden, Welt eröffnen.
# Läuft im Verwalter (Aufgabe einrichtung-ausfuehren). Der Assistent im CMS legt <id>.auftrag und <id>.einstellungen im
# Auftragsordner ab und liest <id>.status / .fortschritt / .log zurück.
# ---------------------------------------------------------------------------------------------------------------------
import hashlib
import hmac
import subprocess
import time


class Abbruch(Exception):
    """Ein Schritt ist gescheitert: Text geht ins Protokoll und als Fehlerzustand an den Assistenten."""


def _kv(pfad: str) -> dict:
    erg = {}
    try:
        for z in open(pfad, encoding='utf-8').read().splitlines():
            k, sep, v = z.partition('=')
            if sep:
                erg[k.strip()] = v.strip()
    except OSError:
        pass
    return erg


def _schreibe(pfad: str, inhalt: str, modus: int = 0o664) -> None:
    tmp = pfad + '.neu'
    with open(tmp, 'w', encoding='utf-8') as f:
        f.write(inhalt)
    os.chmod(tmp, modus)
    os.replace(tmp, pfad)


def pruefsumme(code: str) -> str:
    """Wie init und der Assistent: nur Buchstaben und Ziffern, groß, sha256."""
    return hashlib.sha256(re.sub(r'[^A-Z0-9]', '', code.upper()).encode()).hexdigest()


class Protokoll:
    def __init__(self, ordner: str, aid: str):
        self.o, self.a = ordner, aid

    def _p(self, endung: str) -> str:
        return os.path.join(self.o, f'{self.a}.{endung}')

    def status(self, zustand: str) -> None:
        _schreibe(self._p('status'), f'zustand={zustand}\n')

    def schritt(self, text: str) -> None:
        with open(self._p('fortschritt'), 'a', encoding='utf-8') as f:
            f.write(f"{time.strftime('%H:%M:%S')}\t{text}\n")
        self.log(text)

    def detail(self, text: str) -> None:
        _schreibe(self._p('fortschritt.detail'), text + '\n')

    def log(self, text: str) -> None:
        with open(self._p('log'), 'a', encoding='utf-8') as f:
            f.write(f"{time.strftime('%F %T')} {text}\n")


def _umgebung_lesen(pfad: str) -> dict:
    erg = {}
    try:
        for z in open(pfad, encoding='utf-8').read().splitlines():
            m = re.match(r"export ([A-Z][A-Z0-9_]*)='([^']*)'$", z)
            if m:
                erg[m.group(1)] = m.group(2)
    except OSError:
        pass
    return erg


def _umgebung_setzen(pfad: str, werte: dict, modus: int = 0o644) -> None:
    """Fügt Werte in eine Datei mit „export NAME='wert'“-Zeilen ein (Dienste laden sie beim Start). Werte nur aus sicherem Zeichensatz."""
    alt = _umgebung_lesen(pfad)
    for k, v in werte.items():
        if not re.fullmatch(r'[A-Z][A-Z0-9_]*', k) or not re.fullmatch(r"[A-Za-z0-9 ÄÖÜäöüß._:/@+=,-]*", v) or "'" in v:
            raise Abbruch(f'Wert für {k} enthält nicht erlaubte Zeichen')
        alt[k] = v
    _schreibe(pfad, ''.join(f"export {k}='{v}'\n" for k, v in sorted(alt.items())), modus)


def client_phase(ph: str) -> str:
    """Der Beschleuniger des Clients kennt nur 60/70/80 am Anfang: die TBC-Vorstufen 61_64/65_69 (Portal offen) melden sich als 70_…,
    die WotLK-Vorstufen 71_74/75_79 (Nordend offen) als 80_… – sonst zeigte der Client das falsche Intro."""
    if re.fullmatch(r'6[1-9]_[0-9_]+', ph):
        return '70_' + ph
    if re.fullmatch(r'7[1-9]_[0-9_]+', ph):
        return '80_' + ph
    return ph


def phase_dateien(ordner: str, ph: str) -> bool:
    """phase.txt (für den Client) und bracket.txt (echte Phase, für die Website) in daten/einstellungen; Caddy liefert sie unter
    /stream/updates/ aus, phase.json unter /_wartung/ (Wartungsseite). Gibt True zurück, wenn sich etwas geändert hat."""
    geaendert = False
    for name, wert in (('phase.txt', client_phase(ph)), ('bracket.txt', ph), ('phase.json', json.dumps({'phase': ph}))):
        pfad = os.path.join(ordner, name)
        try:
            alt = open(pfad, encoding='utf-8').read().strip()
        except OSError:
            alt = None
        if alt != wert:
            _schreibe(pfad, wert, 0o644)
            geaendert = True
    return geaendert


def _selbst(*args: str, eingabe: str = '') -> tuple:
    r = subprocess.run([sys.executable, '-I', os.path.abspath(__file__), *args], input=eingabe, capture_output=True, text=True, timeout=60)
    return r.returncode, r.stdout, r.stderr.strip()


def abschliessen(aid: str, k) -> str:
    """k: Kontext mit sql(abfrage) -> Zeilen, welt_da() -> bool und den Ordnern auftraege, einstellungen, ki, np, brueckenzeit.
    Schreibt <id>.status/.fortschritt/.log. Gibt den Abschlusstext zurück; wirft Abbruch bei Fehlern (Status „fehler“ setzt der Aufrufer)."""
    p = Protokoll(k.auftraege, aid)
    p.status('laeuft')
    p.schritt('Auftrag lesen')
    auftrag = _kv(os.path.join(k.auftraege, f'{aid}.auftrag'))
    offen = _kv(os.path.join(k.auftraege, 'einrichtung.offen'))
    einst = os.path.join(k.auftraege, f'{aid}.einstellungen')
    if auftrag.get('befehl') != 'einrichtung' or not offen.get('hash'):
        raise Abbruch('Kein gültiger Auftrag oder die Einrichtung ist nicht (mehr) offen.')
    if not hmac.compare_digest(pruefsumme(auftrag.get('code', '')).encode(), offen['hash'].encode()):
        raise Abbruch('Einrichtungscode passt nicht – abgelehnt.')
    nutzer = auftrag.get('nutzer', '').upper()
    if not re.fullmatch(r'[A-Z0-9]{3,16}', nutzer):
        raise Abbruch(f'Admin-Konto fehlt oder ist ungültig: {nutzer or "(leer)"}')
    z = k.sql(f"SELECT MAX(aa.gmlevel) FROM acore_auth.account a JOIN acore_auth.account_access aa ON aa.id = a.id WHERE a.username = '{nutzer}'")
    if not z or z[0][0] != '3':
        raise Abbruch(f'Spielkonto {nutzer} fehlt oder ist kein GM 3 (der Assistent legt es vor dem Auftrag an).')
    if k.sql(f"SELECT COUNT(*) FROM acore_cms.wp_users WHERE user_login = '{nutzer.lower()}'")[0][0] != '1':
        raise Abbruch(f'Website-Nutzer {nutzer.lower()} fehlt.')

    p.schritt('Einstellungen prüfen')
    geprueft = {}
    if os.path.exists(einst):
        zj = os.path.join(k.auftraege, 'einrichtung.zeitalter.json')
        rc, aus, fehler = _selbst('einstellungen', einst, '--zeitalter', zj, '--bots-grenze', str(k.bots_grenze))
        if rc:
            raise Abbruch('Einstellungen abgelehnt: ' + (fehler or 'siehe Protokoll'))
        geprueft = dict(z.split('=', 1) for z in aus.splitlines() if '=' in z)
    startphase = offen.get('phase', '')
    if geprueft.get('phase') and startphase and geprueft['phase'] != startphase:
        raise Abbruch(f'Das Startzeitalter {geprueft["phase"]} lässt sich beim Einrichten noch nicht wechseln (vorbereitet ist {startphase}). '
                      f'Bitte im Schritt „Startzeitalter“ {startphase} wählen.')

    p.schritt('Einstellungen anwenden')
    env = {}
    ki_neu = ''
    # Startzeitalter: die Welt liest SW_PHASE beim Start (fehlt es, läuft sie ohne Progression = volles WotLK)
    phase = geprueft.get('phase') or startphase
    if phase:
        env.update({'SW_PHASE': phase, 'SW_PHASE_SEIT': str(int(time.time()))})
    if 'realm_name' in geprueft: env['SW_REALM_NAME'] = geprueft['realm_name']
    if 'realm_adresse' in geprueft: env['SW_REALM_PUBLIC_ADDRESS'] = geprueft['realm_adresse']
    if 'realm_typ' in geprueft: env['SW_GAME_TYPE'] = geprueft['realm_typ']
    if 'sprachchat' in geprueft: env['SW_VOICE'] = geprueft['sprachchat']
    if 'ki_tagesgrenze' in geprueft: env['KI_TAGESGRENZE'] = geprueft['ki_tagesgrenze']
    if geprueft.get('ki_schluessel') == 'aus':
        env.update({'SW_LLM': '0', 'SW_DIRECTOR': '0', 'SW_PBC': '0'})
        _umgebung_setzen(os.path.join(k.ki, 'env'), {'OPENROUTER_API_KEY': ''})
        p.schritt('Ohne KI: Bot-Gespräche, Lenkung und Begleiter bleiben aus')
    elif geprueft.get('ki_schluessel') == 'neu':
        ki_neu = _kv(einst).get('ki_schluessel', '')
        if not re.fullmatch(r'sk-or-[A-Za-z0-9_-]{16,200}', ki_neu):
            raise Abbruch('KI-Schlüssel ungültig.')
        _umgebung_setzen(os.path.join(k.ki, 'env'), {'OPENROUTER_API_KEY': ki_neu}, 0o644)
        env.update({'SW_LLM': '1', 'SW_DIRECTOR': '1', 'SW_PBC': '1'})
        p.schritt('KI-Schlüssel gespeichert (OpenRouter)')
    if 'ki_ollama' in geprueft:
        _umgebung_setzen(os.path.join(k.ki, 'env'), {'OPENROUTER_API_KEY': ''})
        env.update({'SW_LLM': '1', 'SW_DIRECTOR': '1', 'SW_PBC': '1', 'SW_LLM_PROVIDER': 'ollama', 'SW_PBC_PROVIDER': 'ollama',
                    'OLLAMA_HOST': geprueft['ki_ollama'], 'SW_LLM_MODEL': geprueft['ki_ollama_modell'], 'SW_PBC_OLLAMA_MODEL': geprueft['ki_ollama_modell']})
        p.schritt(f"KI lokal: Ollama {geprueft['ki_ollama']}, Modell {geprueft['ki_ollama_modell']} (Zeitung, Cain und Porträts der Website brauchen weiter OpenRouter)")
    if env:
        os.makedirs(k.einstellungen, exist_ok=True)
        _umgebung_setzen(os.path.join(k.einstellungen, 'env'), env)
        p.schritt('Einstellungen gespeichert: ' + ', '.join(sorted(env)))
    if phase:
        phase_dateien(k.einstellungen, phase)
    # Realm sofort in der Datenbank (db-setup setzt dasselbe bei jedem Start aus den gespeicherten Werten)
    if any(x in geprueft for x in ('realm_name', 'realm_adresse', 'realm_typ')):
        sets = []
        if 'realm_name' in geprueft: sets.append("name = '" + geprueft['realm_name'].replace("'", "''") + "'")
        if 'realm_adresse' in geprueft: sets.append("address = '" + geprueft['realm_adresse'] + "'")
        if 'realm_typ' in geprueft: sets.append("icon = " + str(int(geprueft['realm_typ'])))
        k.sql('UPDATE acore_auth.realmlist SET ' + ', '.join(sets) + ' WHERE id = 1')
        p.schritt('Realm eingetragen')
    if re.search(r'^(bots_|sys_|rate_|ah_|startgold|haendler|echte_nachfrage|verbaende|vorraete|verzaubern|aufschlag|herstellen|respawn_nachfrage)', '\n'.join(geprueft), re.M):
        rc, sqltext, fehler = _selbst('sql', eingabe=''.join(f'{a}={b}\n' for a, b in geprueft.items()))
        if rc:
            raise Abbruch('Bot- und Wirtschaftswerte nicht erzeugt: ' + fehler)
        k.sql(sqltext)
        p.schritt(f"Bots, Systeme und Wirtschaft gespeichert ({sqltext.count('INSERT')} Werte)")
        if 'bots_zahl' in geprueft:
            plan = wellen_plan(int(geprueft['bots_zahl']), int(geprueft.get('bots_wellen_stunden', '0') or 0), int(time.time()))
            _schreibe(os.path.join(k.np, 'bots-wellen.tsv'), ''.join(f'{t}\t{n}\n' for t, n in plan))
            p.schritt('Bots: ' + (f'{geprueft["bots_zahl"]}, alle sofort' if len(plan) == 1 else f'{geprueft["bots_zahl"]}, in Wellen über {len(plan) - 1} Stunden'))
    if geprueft.get('wechsel') == 'nie':
        _schreibe(os.path.join(k.np, 'zeitalter-fest'), time.strftime('%Y-%m-%dT%H:%M:%S%z') + '\n')
    elif geprueft.get('wechsel') in ('auto', 'hand'):
        try: os.remove(os.path.join(k.np, 'zeitalter-fest'))
        except OSError: pass
    if geprueft.get('website_url'):
        u = geprueft['website_url']
        k.sql(f"UPDATE acore_cms.wp_options SET option_value = '{u}' WHERE option_name IN ('home', 'siteurl')")
        p.schritt(f'Website-Adresse: {u}')

    p.schritt('Welt eröffnen')
    k.sql("DELETE FROM acore_cms.wp_options WHERE option_name = 'sw_einrichtung_entwurf'")
    for n in ('einrichtung.zeitalter.json', 'einrichtung.stand'):
        try: os.remove(os.path.join(k.auftraege, n))
        except OSError: pass
    _schreibe(os.path.join(k.auftraege, 'einrichtung.fertig'), time.strftime('%Y-%m-%dT%H:%M:%S%z') + '\n')
    os.remove(os.path.join(k.auftraege, 'einrichtung.offen'))   # ab hier startet die wartende Welt (Entrypoint prüft alle 10 s)
    p.schritt('Die Welt startet …')
    ende = time.time() + k.wartezeit
    while time.time() < ende:
        if k.welt_da():
            p.schritt('Die Welt läuft – Tag 1 beginnt.')
            return f'Eröffnet: Admin {nutzer}, Welt läuft'
        time.sleep(10)
    p.schritt(f'Die Welt hat sich nach {int(k.wartezeit // 60)} Minuten noch nicht gemeldet (Start läuft weiter, siehe docker compose logs world).')
    return f'Eröffnet: Admin {nutzer}; Welt meldet sich noch nicht'


def main() -> int:
    ap = argparse.ArgumentParser()
    sub = ap.add_subparsers(dest='befehl', required=True)
    z = sub.add_parser('zeitalter')
    z.add_argument('--brackets', default=BRACKETS)
    z.add_argument('--kapitel', required=True)
    z.add_argument('--verlauf', default='')
    z.add_argument('--mmaps', default='', help='karte=anzahl,… (Wegenetz-Kacheln)')
    z.add_argument('--portal', default='', help='Ordner mit patch-p-*.mpq; leer = nicht prüfen')
    e = sub.add_parser('einstellungen')
    e.add_argument('datei')
    e.add_argument('--zeitalter', required=True)
    e.add_argument('--bots-grenze', type=int, default=0)
    q = sub.add_parser('sql')
    w = sub.add_parser('wellen')
    w.add_argument('--zahl', type=int, required=True)
    w.add_argument('--stunden', type=int, required=True)
    w.add_argument('--start', type=int, required=True)
    v = sub.add_parser('env-setzen')
    v.add_argument('env')
    v.add_argument('schluessel')
    v.add_argument('wert')
    a = ap.parse_args()
    return {'zeitalter': zeitalter, 'einstellungen': einstellungen, 'env-setzen': env_setzen, 'sql': sql, 'wellen': wellen}[a.befehl](a)


if __name__ == '__main__':
    sys.exit(main())
