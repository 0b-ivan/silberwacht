"""Bildarchiv holen: das Bilderpaket (manifest.json + Bilder) aus der Hetzner Storage Box nach daten/bildarchiv, jedes Bild gegen SHA-256 geprüft.

Einspielen in die Medienbibliothek macht die Website (sw-bildarchiv.php, Paket-Abschnitt); sie liest nur, wenn die Marke `.fertig` da ist.
Aufgabe `bildarchiv` im Zeitplan: holt die Datei manifest.json aus der Box (klein) und vergleicht ihre Summe mit der Marke; nur bei Abweichung
(oder ohne Marke) wird das ganze Paket geholt (rsync, fortsetzbar), geprüft und erst dann Manifest und Marke an ihren Platz gelegt.
Neu holen erzwingen: Marke `daten/bildarchiv/.fertig` löschen.

Quelle: SW_BILDARCHIV_QUELLE (`benutzer@host:ordner/` oder lokaler Pfad, Test), sonst SW_STREAM_QUELLE + `bildarchiv/` (gleiches Box-Konto, gleicher
Schlüssel, Port wie beim Stream, siehe stream.py). Ohne Quelle (Einrichtung noch nicht durch) tut die Aufgabe nichts.
Manifest: {"format":1,"anzahl":n,"bilder":[{"datei":"2026/11/x.jpg","sha256":"…","bytes":n,"titel":…,"tags":[…],"meta":{…}}]}
"""
import hashlib
import json
import os
import shutil
import time

import einrichtung as ei
import stream
from einrichtung import Abbruch

MANIFEST = 'manifest.json'
MARKE = '.fertig'
ZWISCHEN = '.manifest-neu'


class _Stumm:
    """Anzeige-Ersatz für stream._rsync (die Aufgabe hat keinen Auftrag mit Fortschrittsdatei)."""
    def detail(self, _text): pass
    def schritt(self, _text): pass


def quelle(k) -> str:
    env = ei._umgebung_lesen(os.path.join(k.einstellungen, 'env'))
    q = env.get('SW_BILDARCHIV_QUELLE', '').strip()
    if q:
        return q
    s = stream.einstellungen(k)['quelle']
    if not s:
        return ''
    return s + 'bildarchiv/' if s.endswith(':') else s.rstrip('/') + '/bildarchiv/'


def _sha256(pfad: str) -> str:
    h = hashlib.sha256()
    with open(pfad, 'rb') as f:
        for block in iter(lambda: f.read(1 << 20), b''):
            h.update(block)
    return h.hexdigest()


def lies_manifest(pfad: str) -> list:
    try:
        with open(pfad, encoding='utf-8') as f:
            m = json.load(f)
    except (OSError, ValueError) as e:
        raise Abbruch(f'Manifest nicht lesbar: {pfad} ({e})')
    bilder = m.get('bilder') if isinstance(m, dict) else None
    if m.get('format') != 1 or not isinstance(bilder, list) or not bilder:
        raise Abbruch('Manifest hat kein bekanntes Format oder keine Bilder')
    for b in bilder:
        d = str(b.get('datei', ''))
        if not d or d.startswith('/') or '..' in d.split('/') or not str(b.get('sha256', '')).isalnum():
            raise Abbruch(f'Manifest-Eintrag ungültig: {d[:80]}')
    return bilder


def pruefen(ziel: str, manifest: str) -> list:
    """Fehlerliste (leer = in Ordnung): jede Datei des Manifests da, richtige Größe und SHA-256."""
    fehler = []
    for b in lies_manifest(manifest):
        f = os.path.join(ziel, b['datei'])
        if not os.path.isfile(f):
            fehler.append(f"fehlt: {b['datei']}")
        elif os.path.getsize(f) != int(b.get('bytes', -1)):
            fehler.append(f"Größe falsch: {b['datei']}")
        elif _sha256(f) != b['sha256']:
            fehler.append(f"SHA-256 falsch: {b['datei']}")
    return fehler


def _marke(ziel: str) -> dict:
    try:
        with open(os.path.join(ziel, MARKE), encoding='utf-8') as f:
            return json.load(f)
    except (OSError, ValueError):
        return {}


def _manifest_aus_box(cfg: dict, zwischen: str) -> str:
    """Holt nur manifest.json in den Zwischenordner und gibt dessen Pfad zurück."""
    shutil.rmtree(zwischen, ignore_errors=True)
    os.makedirs(zwischen)
    cmd = stream.rsync_befehl(cfg, zwischen, [])
    cmd[-2:-2] = [f'--include={MANIFEST}', '--exclude=*']
    stream._rsync(cmd, _Stumm(), 'Manifest')
    pfad = os.path.join(zwischen, MANIFEST)
    if not os.path.isfile(pfad):
        raise Abbruch('Die Box hat kein manifest.json im Ordner ' + cfg['quelle'])
    return pfad


def lauf(k, ziel: str, trocken: bool = False):
    """Eine Runde der Aufgabe. Gibt eine Logzeile zurück, wenn etwas passiert ist, sonst None."""
    cfg = dict(stream.einstellungen(k))
    cfg['quelle'] = quelle(k)
    if not cfg['quelle']:
        return None
    if ':' in cfg['quelle'].split('/')[0] and not os.path.isfile(cfg['schluessel']):
        return None   # Box noch nicht eingerichtet (Schlüssel fehlt)
    os.makedirs(ziel, exist_ok=True)
    zwischen = os.path.join(ziel, ZWISCHEN)
    try:
        neu = _manifest_aus_box(cfg, zwischen)
        summe = _sha256(neu)
        if _marke(ziel).get('manifest_sha256') == summe:
            return None
        if trocken:
            return 'würde das Bildarchiv holen'
        anzahl = len(lies_manifest(neu))
        # erst alles außer Manifest und Marke, dann prüfen, erst dann Manifest und Marke: die Website sieht nie einen halben Stand
        stream._rsync(stream.rsync_befehl(cfg, ziel, [MANIFEST, MARKE, ZWISCHEN]), _Stumm(), 'Bilder')
        fehler = pruefen(ziel, neu)
        if fehler:
            raise Abbruch(f'{len(fehler)} Abweichungen, zuerst: ' + '; '.join(fehler[:3]))
        os.replace(neu, os.path.join(ziel, MANIFEST))
        marke = {'manifest_sha256': summe, 'anzahl': anzahl, 'zeit': time.strftime('%Y-%m-%dT%H:%M:%S%z')}
        with open(os.path.join(ziel, MARKE + '.neu'), 'w', encoding='utf-8') as f:
            json.dump(marke, f)
        os.replace(os.path.join(ziel, MARKE + '.neu'), os.path.join(ziel, MARKE))
        return f'Bildarchiv vollständig: {anzahl} Bilder, SHA-256 geprüft'
    except Abbruch as e:
        raise RuntimeError(str(e))
    finally:
        shutil.rmtree(zwischen, ignore_errors=True)
