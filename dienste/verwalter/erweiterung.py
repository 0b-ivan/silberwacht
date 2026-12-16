"""Zeitalterwechsel: arbeitet die Aufträge der Seite „Erweiterungswechsel“ (dienste/cms/features/erweiterung.php) ab.

Befehle (Datei <id>.auftrag im Auftragsordner, befehl=/name=/optionen=):
  erweiterung-pruefen <ziel>     nur lesen: Ziel gültig und später als jetzt, Platte, Welt erreichbar
  erweiterung-sichern <vor-…>    Sicherung aller Datenbanken (mit ganzer acore_world) nach daten/nullpunkt/<name>/
  erweiterung-wechseln <ziel>    Countdown, Sicherung, Phase setzen, Konten anheben, Vorhut, Neustart, Kontrolle, Ansage
  erweiterung-zurueck <name>     Welt anhalten, Sicherung einspielen, alte Phase setzen, Welt starten

Ohne Docker: Die Phase steht in /einstellungen/env (SW_PHASE), die Welt beendet sich über soap-api und Docker startet sie neu
(der Entrypoint liest die Phase beim Start). Zum Einspielen bleibt sie aus, solange /auftraege/welt.halt liegt.
Das Progressions-SQL landet beim Start in acore_world und lässt sich nicht zurücknehmen; der Rückweg geht nur über die Sicherung.
Fortschritt wie beim Einrichtungsassistenten: <id>.status (zustand=…), <id>.fortschritt, <id>.log.
"""
import os
import re
import time

import einrichtung as ei
from einrichtung import Abbruch

BEFEHLE = ('erweiterung-pruefen', 'erweiterung-sichern', 'erweiterung-wechseln', 'erweiterung-zurueck')
BRACKETS = [b for b in ei.BRACKETS.split() if b != '0']
NAME_RE = re.compile(r'^[A-Za-z0-9._-]{1,64}$')
PLATTE_MIN = 3 * 1024 ** 3       # so viel muss vor einer Sicherung frei sein
ALLIANZ, HORDE = '1,3,4,7,11', '2,5,6,8,10'


def offener_auftrag(ordner: str):
    """Ältester Erweiterungs-Auftrag ohne Endstand (fertig/fehler); sonst None."""
    try:
        namen = sorted(n for n in os.listdir(ordner) if n.endswith('.auftrag'))
    except OSError:
        return None
    for n in namen:
        aid = n[:-len('.auftrag')]
        if ei._kv(os.path.join(ordner, n)).get('befehl') not in BEFEHLE:
            continue
        if ei._kv(os.path.join(ordner, aid + '.status')).get('zustand') in ('fertig', 'fehler'):
            continue
        return aid
    return None


def optionen(text: str) -> dict:
    """„countdown5 vorhut120 konten30“ → {'countdown': 5, …}; Vorgaben wie im alten werkzeuge/sw-erweiterung.sh."""
    erg = {'countdown': 15, 'vorhut': 120, 'konten': 30}
    for o in text.split():
        m = re.fullmatch(r'(countdown|vorhut|konten)(\d{1,4})', o)
        if m:
            erg[m.group(1)] = int(m.group(2))
        elif o == 'ohne-vorhut':
            erg['vorhut'] = 0
    return erg


def aktuelle_phase(k) -> str:
    return ei._umgebung_lesen(os.path.join(k.einstellungen, 'env')).get('SW_PHASE', 'off')


def vorhut_sql(alt_cap: int, neu_e: int, n: int) -> list:
    """Bots, die beim Start schon am Tor zur neuen Welt stehen (aus werkzeuge/sw-erweiterung.sh vorhut_sql)."""
    minimum = alt_cap - 2 if neu_e == 1 else 68
    basis = (f"FROM acore_characters.characters c JOIN acore_auth.account a ON a.id = c.account "
             f"WHERE a.username LIKE 'RNDBOT%' AND c.level >= {minimum} AND c.online = 0 "
             f"AND c.guid NOT IN (SELECT gm.memberGuid FROM acore_characters.group_member gm JOIN acore_characters.`groups` g ON g.guid = gm.guid "
             f"JOIN acore_characters.characters l ON l.guid = g.leaderGuid JOIN acore_auth.account la ON la.id = l.account WHERE la.username NOT LIKE 'RNDBOT%')")
    if neu_e == 1:   # vor dem Dunklen Portal (Verwüstete Lande), die Bots gehen selbst hindurch
        return [f"UPDATE acore_characters.characters SET map = 0, position_x = -11815.1 + (RAND() * 30 - 15), position_y = -3190.4 + (RAND() * 30 - 15), "
                f"position_z = -30.7, orientation = 3.0, zone = 4, instance_id = 0 "
                f"WHERE guid IN (SELECT guid FROM (SELECT c.guid {basis} ORDER BY RAND() LIMIT {n}) x)"]
    v = n // 4      # Nordend: je ein Viertel an den vier Häfen (Sturmwind, Menethil, Orgrimmar, Tirisfal)
    haefen = [(0, -8302.7, 1402.0, 5.6, 1519, ALLIANZ, v), (0, -3726.6, -576.8, 4.9, 11, ALLIANZ, v),
              (1, 1174.1, -4152.4, 52.0, 14, HORDE, v), (0, 2058.0, 357.8, 82.9, 85, HORDE, n - 3 * v)]
    return [f"UPDATE acore_characters.characters SET map = {m}, position_x = {x} + (RAND() * 6 - 3), position_y = {y} + (RAND() * 6 - 3), "
            f"position_z = {z}, orientation = 0, zone = {zone}, instance_id = 0 "
            f"WHERE guid IN (SELECT guid FROM (SELECT c.guid {basis} AND c.race IN ({rassen}) AND c.map NOT IN (571) ORDER BY RAND() LIMIT {anzahl}) x)"
            for m, x, y, z, zone, rassen, anzahl in haefen]


def _verlauf(k, von: str, nach: str, name: str, ergebnis: str) -> None:
    with open(os.path.join(k.np, 'erweiterung-verlauf.tsv'), 'a', encoding='utf-8') as f:
        f.write(f"{time.strftime('%Y-%m-%dT%H:%M:%S%z')}\t{von}\t{nach}\t{name}\t{ergebnis}\n")


def _wartung_an(k, art: str, ziel: str, grund: str) -> None:
    """Wartungsseite der Website (daten/wartung/stand.json + modus.json). quelle ≠ "welt": der Wächter lässt sie dann in Ruhe."""
    import plan
    seit = int(time.time())
    plan._schreibe(os.path.join(k.wartung, 'stand.json'), {'art': art, 'ziel': ziel, 'seit': seit, 'grund': grund, 'lage': '', 'quelle': 'erweiterung'})
    plan._schreibe(os.path.join(k.wartung, 'modus.json'), {'seit': seit, 'quelle': 'erweiterung'})


def _wartung_aus(k) -> None:
    for n in ('stand.json', 'modus.json'):
        try:
            os.remove(os.path.join(k.wartung, n))
        except FileNotFoundError:
            pass


def _ansage(k, text: str) -> None:
    try:
        k.soap('POST', '/ankuendigung', {'text': text})
    except Exception:   # eine verpasste Ansage hält den Wechsel nicht auf
        pass


def _warte_welt(k, da: bool, p, was: str) -> None:
    ende = time.time() + k.wartezeit
    while time.time() < ende:
        if k.welt_da() == da:
            return
        k.schlaf(5)
    raise Abbruch(f'{was}: Die Welt hat sich nach {int(k.wartezeit // 60)} Minuten nicht {"gemeldet" if da else "beendet"} (docker compose logs world).')


def pruefen(k, ziel: str, p, sichern: bool = True) -> tuple:
    """Gemeinsame Prüfung für pruefen und wechseln; gibt (aktuell, ziel) zurück."""
    alt = aktuelle_phase(k)
    p.schritt(f'Prüfen: jetzt {alt}, Ziel {ziel}')
    if ziel not in BRACKETS:
        raise Abbruch(f'Unbekanntes Zeitalter: {ziel}')
    if alt != 'off' and alt in BRACKETS and BRACKETS.index(ziel) <= BRACKETS.index(alt):
        raise Abbruch(f'{ziel} liegt nicht nach {alt}. Zurück geht es nur über „zurück“ auf eine Sicherung.')
    if os.path.exists(os.path.join(k.np, 'zeitalter-fest')):
        raise Abbruch('Das Zeitalter ist festgelegt (Einrichtung: „nie wechseln“, Datei zeitalter-fest).')
    frei = k.frei()
    if sichern and frei < PLATTE_MIN:
        raise Abbruch(f'Zu wenig Platz für die Sicherung: {frei // 1024 ** 3} GB frei, nötig 3 GB.')
    if not k.welt_da():
        raise Abbruch('Die Welt ist nicht erreichbar (soap-api /gesundheit).')
    p.schritt(f'Prüfung bestanden: Stufe {ei.cap(alt) if alt != "off" else "80 (ohne Progression)"} → {ei.cap(ziel)}, '
              f'{ei.ERWEITERUNG[ei.erw(ziel)]}, {frei // 1024 ** 3} GB frei, Welt erreichbar')
    return alt, ziel


def sichern(k, name: str, p) -> str:
    """Sicherung aller Datenbanken mit ganzer acore_world nach daten/nullpunkt/<name>/ und die Phase dazu (erweiterung.vorher)."""
    if not NAME_RE.match(name) or name.startswith('.'):
        raise Abbruch(f'Ungültiger Name für die Sicherung: {name}')
    ordner = os.path.join(k.np, name)
    if os.path.exists(ordner):
        raise Abbruch(f'Die Sicherung {name} gibt es schon.')
    try:
        k.soap('POST', '/speichern', {})
    except Exception as e:
        p.schritt(f'Hinweis: saveall nicht möglich ({e}) – gesichert wird der Stand der Datenbank')
    p.schritt(f'Sicherung {name} (alle Datenbanken, Welt läuft weiter) …')
    text = k.sichern(ordner)
    env = ei._umgebung_lesen(os.path.join(k.einstellungen, 'env'))
    ei._schreibe(os.path.join(ordner, 'erweiterung.vorher'),
                 f"SW_PHASE={env.get('SW_PHASE', 'off')}\nSW_PHASE_SEIT={env.get('SW_PHASE_SEIT', '0')}\n", 0o644)
    p.schritt(f'Sicherung fertig: {text}')
    liste(k)
    return name


def liste(k) -> None:
    """<auftraege>/liste für die Seite „Sicherungen“ (Name, Größe, erstellt, Konten, Charaktere, git, laufend)."""
    zeilen = ['#ablage=daten/nullpunkt']
    for n in sorted(os.listdir(k.np)):
        o = os.path.join(k.np, n)
        if not os.path.isfile(os.path.join(o, 'erweiterung.vorher')):
            continue
        groesse = sum(os.path.getsize(os.path.join(o, d)) for d in os.listdir(o))
        erstellt = time.strftime('%Y-%m-%d %H:%M', time.localtime(os.path.getmtime(os.path.join(o, 'erweiterung.vorher'))))
        zeilen.append(f'{n}\t{groesse // 1048576} MB\t{erstellt}\t\t\t\t')
    ei._schreibe(os.path.join(k.auftraege, 'liste'), '\n'.join(zeilen) + '\n', 0o644)


def wechseln(k, ziel: str, opt: dict, p) -> str:
    alt, ziel = pruefen(k, ziel, p)
    alt_e, neu_e = (ei.erw(alt) if alt != 'off' else 2), ei.erw(ziel)
    neues_zeitalter = neu_e > alt_e
    titel = (k.kapitel().get(ziel) or {}).get('titel', '')
    wechsel = 'Erweiterungswechsel' if neues_zeitalter else 'Kapitelwechsel' + (f' („{titel}“)' if titel else '')
    neustart = ' Danach bitte den Silberwacht-Client einmal ganz beenden und neu starten.' if neues_zeitalter else ''

    p.schritt(f"Phase 2/8: Countdown im Spiel ({opt['countdown']} min)")
    if neustart:
        try:
            k.soap('POST', '/befehl', {'befehl': f"neustart {opt['countdown'] * 60 + 10} {ziel}"})
        except Exception:
            pass
    for t in range(opt['countdown'], 0, -1):
        if t in (60, 30, 15, 10, 5, 3, 2, 1):
            _ansage(k, f"Der Server wird in {t} Minute{'' if t == 1 else 'n'} für den {wechsel} kurz heruntergefahren. "
                       f"Bitte begebt euch an einen sicheren Ort.{neustart}")
        p.detail(f'noch {t} min')
        k.schlaf(60)
    _ansage(k, f'Der Server wird jetzt heruntergefahren. Bis gleich!{neustart}')

    # Der Countdown läuft ohne Zeitplan-Sperre (andere Aufgaben arbeiten weiter); ab hier – Sicherung, Phase, Neustart – hält der Wechsel sie.
    with k.sperre:
        return _nach_countdown(k, ziel, opt, p, alt, neu_e, neues_zeitalter, neustart, titel)


def _nach_countdown(k, ziel, opt, p, alt, neu_e, neues_zeitalter, neustart, titel) -> str:
    _wartung_an(k, 'erweiterung', ziel, '')
    try:
        return _wechsel_arbeit(k, ziel, opt, p, alt, neu_e, neues_zeitalter, neustart, titel)
    finally:
        _wartung_aus(k)   # auch bei Fehlern: die Wartungsseite soll nicht stehen bleiben


def _wechsel_arbeit(k, ziel, opt, p, alt, neu_e, neues_zeitalter, neustart, titel) -> str:
    p.schritt('Phase 3/8: Sicherung')
    name = sichern(k, f"vor-{ziel}-{time.strftime('%Y%m%d-%H%M')}", p)

    p.schritt('Phase 4/8: Phase setzen')
    werte = {'SW_PHASE': ziel}
    if neues_zeitalter:
        werte['SW_PHASE_SEIT'] = str(int(time.time()))
        # neue Völker (TBC): zusätzliche Bot-Konten; die Welt übernimmt den Wert beim Start einmal je Wechsel (server/sw: setup_konten_plus)
        werte['SW_BOT_KONTEN_PLUS'] = str(opt['konten'] if neu_e == 1 else 0)
    ei._umgebung_setzen(os.path.join(k.einstellungen, 'env'), werte)
    p.schritt('SW_PHASE=' + ziel + (' (SW_PHASE_SEIT neu)' if neues_zeitalter else ''))

    p.schritt('Phase 5/8: Konten anheben, Vorhut')
    stufe = min(neu_e, 2)
    n = k.sql(f'UPDATE acore_auth.account SET expansion = {stufe} WHERE expansion < {stufe}; SELECT ROW_COUNT()')
    p.schritt(f'Konten auf Erweiterung {stufe} angehoben: {n[0][0] if n else "?"}')
    # Kaltwetterflug (54197) gab Playerbots früher jedem Zufallsbot – Bots kaufen ihn erst ab 77
    n = k.sql("DELETE FROM acore_characters.character_spell WHERE spell = 54197 AND guid IN (SELECT c.guid FROM acore_characters.characters c "
              "JOIN acore_auth.account a ON a.id = c.account WHERE c.level < 77 AND a.username LIKE 'RNDBOT%'); SELECT ROW_COUNT()")
    p.schritt(f'Kaltwetterflug entzogen (Bots unter 77): {n[0][0] if n else "?"}')
    if neues_zeitalter and opt['vorhut'] > 0:
        for q in vorhut_sql(ei.cap(alt) if alt != 'off' else 80, neu_e, opt['vorhut']):
            k.sql(q)
        p.schritt(f"Vorhut: bis zu {opt['vorhut']} Bots stehen beim Start "
                  + ('vor dem Dunklen Portal' if neu_e == 1 else 'an den Häfen von Sturmwind, Menethil, Orgrimmar und Tirisfal'))
    if neues_zeitalter and neu_e == 1:
        p.schritt(f"Bot-Konten für die TBC-Völker: +{opt['konten']} (die Welt legt sie beim Start an)")

    p.schritt('Phase 6/8: Neustart der Welt')
    k.sql('UPDATE acore_auth.realmlist SET flag = flag | 2 WHERE id = 1')   # Realm „offline“, solange die Welt neu startet
    try:
        k.soap('POST', '/neustart', {'sekunden': 5})
        _warte_welt(k, False, p, 'Neustart')
        p.schritt('Welt beendet, Docker startet sie mit der neuen Phase …')
        _warte_welt(k, True, p, 'Neustart')
    finally:
        k.sql('UPDATE acore_auth.realmlist SET flag = flag & ~2 WHERE id = 1')
    p.schritt('Welt läuft wieder')

    p.schritt('Phase 7/8: Kontrolle')
    ei.phase_dateien(k.einstellungen, ziel)
    n = k.sql("SELECT COUNT(*) FROM acore_world.updates WHERE name LIKE '%progression%'")
    p.schritt(f"Website/Client-Phase: {ei.client_phase(ziel)} · Progressions-Updates in acore_world: {n[0][0] if n else '?'}")

    p.schritt('Phase 8/8: Ansage')
    cap = ei.cap(ziel)
    hinweis = ' Wichtig: Startet euren Silberwacht-Client jetzt einmal ganz neu.' if neustart else ''
    if ziel == '61_64':
        _ansage(k, f'Das Dunkle Portal ist offen! Die Scherbenwelt erwartet euch – Höchststufe jetzt {cap}.{hinweis}')
    elif neues_zeitalter:
        _ansage(k, f'Eine neue Zeit beginnt: {ei.ERWEITERUNG[neu_e]}, Höchststufe jetzt {cap}.{hinweis}')
    elif titel:
        _ansage(k, f'Ein neues Kapitel beginnt: {titel}. Mit .kapitel erfahrt ihr die Geschichte.')
    else:
        _ansage(k, f'Neue Phase freigeschaltet – Höchststufe jetzt {cap}.')
    _verlauf(k, alt, ziel, name, 'fertig')
    return f'Wechsel {alt} → {ziel} fertig (Sicherung {name})'


def zurueck(k, name: str, p) -> str:
    if not NAME_RE.match(name) or name.startswith('.'):
        raise Abbruch(f'Ungültiger Name: {name}')
    ordner = os.path.join(k.np, name)
    vorher = ei._kv(os.path.join(ordner, 'erweiterung.vorher'))
    if not vorher.get('SW_PHASE'):
        raise Abbruch(f'{name} ist keine Sicherung des Zeitalterwechsels (erweiterung.vorher fehlt).')
    alt = aktuelle_phase(k)
    p.schritt(f'Zurück auf {name}: Phase {alt} → {vorher["SW_PHASE"]}. Alles seit dieser Sicherung geht verloren.')
    _wartung_an(k, 'ruecksprung', '', '')
    try:
        return _zurueck_arbeit(k, name, p, ordner, vorher, alt)
    finally:
        _wartung_aus(k)


def _zurueck_arbeit(k, name, p, ordner, vorher, alt) -> str:
    schutz = sichern(k, 'vor-ruecksprung-' + time.strftime('%Y%m%d-%H%M'), p)

    _ansage(k, 'Der Server wird jetzt für eine Wiederherstellung heruntergefahren. Bis gleich!')
    halt = os.path.join(k.auftraege, 'welt.halt')
    laeuft = k.welt_da()
    ei._schreibe(halt, f'Wiederherstellung {name} (Verwalter)\n', 0o644)
    try:
        if laeuft:
            k.soap('POST', '/halt', {'sekunden': 5})
        _warte_welt(k, False, p, 'Anhalten')
        k.schlaf(20)     # Docker startet den Container neu, der Entrypoint wartet dann auf welt.halt
        p.schritt('Welt angehalten, spiele die Sicherung ein …')
        p.schritt(k.einspielen(ordner))
        ei._umgebung_setzen(os.path.join(k.einstellungen, 'env'),
                            {'SW_PHASE': vorher['SW_PHASE'], 'SW_PHASE_SEIT': vorher.get('SW_PHASE_SEIT', '0')})
        ei.phase_dateien(k.einstellungen, vorher['SW_PHASE'])
        p.schritt('SW_PHASE=' + vorher['SW_PHASE'])
    finally:
        os.remove(halt)   # auch bei Fehlern: die Welt soll nicht unbemerkt aus bleiben
    p.schritt('Welt startet …')
    _warte_welt(k, True, p, 'Start')
    p.schritt('Welt läuft wieder')
    _verlauf(k, alt, vorher['SW_PHASE'], name, 'rueckgesprungen')
    return f'Zurück auf {name} ({vorher["SW_PHASE"]}), Schutzsicherung {schutz}'


def ausfuehren(aid: str, k) -> str:
    a = ei._kv(os.path.join(k.auftraege, aid + '.auftrag'))
    befehl, name, opt = a.get('befehl', ''), a.get('name', ''), optionen(a.get('optionen', ''))
    p = ei.Protokoll(k.auftraege, aid)
    p.status('laeuft')
    try:
        if befehl == 'erweiterung-pruefen':
            alt, ziel = pruefen(k, name, p)
            text = f'Prüfung {alt} → {ziel} bestanden'
        elif befehl == 'erweiterung-sichern':
            text = 'Sicherung ' + sichern(k, name, p)
        elif befehl == 'erweiterung-wechseln':
            text = wechseln(k, name, opt, p)
        elif befehl == 'erweiterung-zurueck':
            with k.sperre:   # Wiederherstellung: keine andere Aufgabe darf währenddessen an die Datenbank
                text = zurueck(k, name, p)
        else:
            raise Abbruch('Unbekannter Befehl: ' + befehl)
        p.schritt(text)
        p.status('fertig')
        return text
    except Exception as e:
        meldung = str(e) if isinstance(e, Abbruch) else f'{type(e).__name__}: {e}'
        p.schritt('FEHLER: ' + meldung)
        p.status('fehler')
        raise RuntimeError(meldung)
