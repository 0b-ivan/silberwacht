"""Stream abbilden: holt die Dateien des Client-Streams (daten/stream) aus der Hetzner Storage Box und prüft sie gegen das Manifest.

Befehle (Datei <id>.auftrag im Auftragsordner, befehl=):
  stream-holen     rsync aus der Box nach ZIEL, fortsetzbar; erst alles außer updates/manifest.txt, dann das Manifest in einen Zwischenordner, prüfen, erst dann an seinen Platz
  stream-pruefen   nur lesen: jede Datei des Manifests da, mit richtiger Größe (mit „voll“ in optionen auch md5)

Quelle (Werte aus daten/einstellungen/env, nie im Git): SW_STREAM_QUELLE `benutzer@host:` (Box-Unterkonto, nur lesen; das Wurzelverzeichnis
des Kontos ist der Stream-Ordner) oder ein lokaler Pfad (Test); SW_STREAM_PORT (Vorgabe 23), SW_STREAM_SCHLUESSEL (privater Schlüssel, Vorgabe
<einstellungen>/stream-box.key, Rechte 0600). Das Manifest kommt zuletzt, damit ein Client nie einen halben Stand sieht.
Manifest-Zeilen: `datei=<pfad>\\t<bytes>\\t<md5>`; die Datei selbst liegt unter updates/obj/<md5>.
Fortschritt wie bei den anderen Aufträgen: <id>.status, <id>.fortschritt, <id>.log.
"""
import hashlib
import os
import re
import shutil
import subprocess

import einrichtung as ei
from einrichtung import Abbruch

BEFEHLE = ('stream-holen', 'stream-pruefen')
MANIFEST = os.path.join('updates', 'manifest.txt')


def offener_auftrag(ordner: str):
    """Ältester Stream-Auftrag ohne Endstand (fertig/fehler); sonst None."""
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


QUELLE_RE = re.compile(r'^[A-Za-z0-9][A-Za-z0-9._-]*@[A-Za-z0-9][A-Za-z0-9.-]*:[A-Za-z0-9._/-]*$')   # kein führender „-“: keine rsync-Optionen
SCHLUESSEL_RE = re.compile(r'^-----BEGIN (OPENSSH|RSA|EC) PRIVATE KEY-----\n[A-Za-z0-9+/=\n]+-----END (OPENSSH|RSA|EC) PRIVATE KEY-----$')


def uebernehmen(k, aid: str) -> bool:
    """Übernimmt Quelle, Port und Schlüssel aus dem Auftrag des Assistenten (quelle=, port=, <id>.stream-schluessel) nach
    <einstellungen>/env und stream-box.key (0600); die Übergabedatei mit dem Schlüssel wird gelöscht. False: der Auftrag bringt nichts mit."""
    a = ei._kv(os.path.join(k.auftraege, aid + '.auftrag'))
    quelle, port = a.get('quelle', ''), a.get('port', '23') or '23'
    if not quelle:
        return False
    if not QUELLE_RE.match(quelle):
        raise Abbruch('Quelle ungültig (benutzer@host: erwartet).')
    if not (port.isdigit() and 1 <= int(port) <= 65535):
        raise Abbruch('Port ungültig.')
    uebergabe = os.path.join(k.auftraege, aid + '.stream-schluessel')
    if os.path.exists(uebergabe):
        try:
            with open(uebergabe, encoding='utf-8') as f:
                text = f.read(9000).strip()
        except OSError as e:
            raise Abbruch(f'Schlüsselübergabe nicht lesbar: {e}')
        if len(text) > 8192 or not SCHLUESSEL_RE.match(text):
            raise Abbruch('Der übergebene Schlüssel ist kein privater SSH-Schlüssel.')
        ziel = os.path.join(k.einstellungen, 'stream-box.key')
        os.makedirs(k.einstellungen, exist_ok=True)
        fd = os.open(ziel + '.neu', os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        with os.fdopen(fd, 'w', encoding='utf-8') as f:
            f.write(text + '\n')
        os.replace(ziel + '.neu', ziel)
        try:
            os.remove(uebergabe)
        except OSError:
            pass
    ei._umgebung_setzen(os.path.join(k.einstellungen, 'env'), {'SW_STREAM_QUELLE': quelle, 'SW_STREAM_PORT': port})
    return True


def einstellungen(k) -> dict:
    env = ei._umgebung_lesen(os.path.join(k.einstellungen, 'env'))
    return {
        'quelle': env.get('SW_STREAM_QUELLE', '').strip(),
        'port': env.get('SW_STREAM_PORT', '23').strip() or '23',
        'schluessel': env.get('SW_STREAM_SCHLUESSEL') or os.path.join(k.einstellungen, 'stream-box.key'),
        'bekannt': os.path.join(k.einstellungen, 'stream-box.known_hosts'),
    }


def rsync_befehl(cfg: dict, ziel: str, ausser: list) -> list:
    """rsync-Aufruf: aus der Box über SSH oder, ohne „@host:“ in der Quelle, aus einem lokalen Ordner (Test)."""
    quelle = cfg['quelle']
    cmd = ['rsync', '-rtv', '--partial', '--no-perms', '--no-owner', '--no-group']
    cmd += [f'--exclude={a}' for a in ausser]
    if ':' in quelle.split('/')[0]:
        ssh = (f"ssh -p {cfg['port']} -i {cfg['schluessel']} -o BatchMode=yes -o IdentitiesOnly=yes "
               f"-o StrictHostKeyChecking=accept-new -o UserKnownHostsFile={cfg['bekannt']} -o ConnectTimeout=30")
        cmd += ['-e', ssh]
    return cmd + [quelle.rstrip('/') + '/' if not quelle.endswith(':') else quelle, ziel.rstrip('/') + '/']


def _rsync(cmd: list, p, was: str) -> int:
    """Startet rsync, zählt übertragene Dateien für die Anzeige und gibt deren Zahl zurück."""
    n = 0
    proc = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, errors='replace')
    letzte = []
    for zeile in proc.stdout:
        z = zeile.rstrip()
        if z and not z.startswith(('sending', 'receiving', 'sent ', 'total size', 'building')) and not z.endswith('/'):
            n += 1
            if n % 20 == 0:
                p.detail(f'{was}: {n} Dateien, zuletzt {z[-70:]}')
        letzte = (letzte + [z])[-5:]
    if proc.wait() != 0:
        raise Abbruch(f'{was}: rsync endete mit Fehler {proc.returncode}: ' + ' | '.join(l for l in letzte if l)[:300])
    return n


def lies_manifest(ziel: str, pfad: str = '') -> list:
    """[(pfad, bytes, md5)] aus updates/manifest.txt (oder aus `pfad`)."""
    pfad = pfad or os.path.join(ziel, MANIFEST)
    try:
        zeilen = open(pfad, encoding='utf-8').read().splitlines()
    except OSError:
        raise Abbruch(f'Manifest fehlt: {pfad}')
    erg = []
    for z in zeilen:
        if not z.startswith('datei='):
            continue
        teile = z[len('datei='):].split('\t')
        if len(teile) != 3 or not teile[1].isdigit() or len(teile[2]) != 32:
            raise Abbruch(f'Manifest-Zeile unlesbar: {z[:100]}')
        erg.append((teile[0], int(teile[1]), teile[2]))
    if not erg:
        raise Abbruch('Manifest enthält keine Dateien')
    return erg


def _md5(pfad: str) -> str:
    h = hashlib.md5()
    with open(pfad, 'rb') as f:
        for block in iter(lambda: f.read(1 << 20), b''):
            h.update(block)
    return h.hexdigest()


def pruefen(ziel: str, voll: bool = False, manifest: str = '') -> list:
    """Fehlerliste (leer = in Ordnung): Datei unter updates/obj/<md5> vorhanden, richtige Größe, mit voll auch md5."""
    fehler = []
    for pfad, groesse, md5 in lies_manifest(ziel, manifest):
        f = os.path.join(ziel, 'updates', 'obj', md5)
        if not os.path.isfile(f):
            fehler.append(f'fehlt: {pfad} (obj/{md5})')
        elif os.path.getsize(f) != groesse:
            fehler.append(f'Größe falsch: {pfad} ({os.path.getsize(f)} statt {groesse})')
        elif voll and _md5(f) != md5:
            fehler.append(f'md5 falsch: {pfad}')
    return fehler


def holen(k, cfg: dict, ziel: str, p) -> str:
    if not cfg['quelle']:
        raise Abbruch('SW_STREAM_QUELLE ist nicht gesetzt (Assistent oder daten/einstellungen/env).')
    if ':' in cfg['quelle'].split('/')[0] and not os.path.isfile(cfg['schluessel']):
        raise Abbruch(f"Schlüssel fehlt: {cfg['schluessel']}")
    os.makedirs(ziel, exist_ok=True)
    os.makedirs(os.path.join(ziel, 'updates'), exist_ok=True)
    p.schritt('Phase 1/3: Dateien holen (ohne Manifest)')
    n = _rsync(rsync_befehl(cfg, ziel, [MANIFEST, 'updates/phase.txt', 'updates/bracket.txt', '.ssh']), p, 'Dateien')
    p.schritt(f'{n} Dateien übertragen')
    p.schritt('Phase 2/3: Manifest holen und prüfen')
    # Das neue Manifest kommt erst in einen Zwischenordner: ein Client sieht nie ein Manifest, dessen Dateien fehlen.
    zwischen = os.path.join(ziel, '.manifest-neu')
    shutil.rmtree(zwischen, ignore_errors=True)
    os.makedirs(zwischen)
    cmd = rsync_befehl(cfg, zwischen, [])
    cmd[-2:-2] = ['--include=updates/', f'--include={MANIFEST}', '--exclude=*']
    try:
        _rsync(cmd, p, 'Manifest')
        neu = os.path.join(zwischen, MANIFEST)
        fehler = pruefen(ziel, manifest=neu)
        if fehler:
            raise Abbruch(f'{len(fehler)} Abweichungen, zuerst: ' + '; '.join(fehler[:3]))
        anzahl = len(lies_manifest(ziel, neu))
        p.schritt('Phase 3/3: Manifest an seinen Platz legen')
        os.replace(neu, os.path.join(ziel, MANIFEST))
    finally:
        shutil.rmtree(zwischen, ignore_errors=True)
    return f"Stream vollständig: {anzahl} Dateien laut Manifest"


def ausfuehren(aid: str, k) -> str:
    a = ei._kv(os.path.join(k.auftraege, aid + '.auftrag'))
    befehl, voll = a.get('befehl', ''), 'voll' in a.get('optionen', '').split()
    p = ei.Protokoll(k.auftraege, aid)
    p.status('laeuft')
    try:
        ziel = os.environ.get('SW_STREAM_ZIEL', '/daten/stream')
        if befehl == 'stream-holen':
            if uebernehmen(k, aid):
                p.schritt('Quelle und Schlüssel aus dem Assistenten übernommen')
            text = holen(k, einstellungen(k), ziel, p)
        elif befehl == 'stream-pruefen':
            fehler = pruefen(ziel, voll)
            if fehler:
                raise Abbruch(f'{len(fehler)} Abweichungen, zuerst: ' + '; '.join(fehler[:3]))
            text = f"Stream in Ordnung ({len(lies_manifest(ziel))} Dateien{', md5 geprüft' if voll else ''})"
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
