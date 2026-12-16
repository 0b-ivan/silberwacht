#!/usr/bin/env python3
"""aufgaben.py – das Arbeitsbrett (/aufgaben/, dienste/cms/features/aufgaben.php) von der Kommandozeile aus bedienen.

Gedacht für Claude und Skripte: lesen, anlegen, verschieben, kommentieren, Anhänge hoch- und herunterladen.
Standard ist Staging (http://127.0.0.1); --live spricht wow-01 an (http://172.22.2.50, Schlüssel per ssh wow-01).

  aufgaben.py liste [--status geplant,arbeit] [--art fehler] [--bereich bots] [--wer Claude|-] [--eltern SW-38|-] [--suche TEXT] [--alle] [--json]
  aufgaben.py zeige SW-12 [--dateien ORDNER] [--json]       Details mit Eltern-Pfad und Kindern; --dateien lädt die Anhänge herunter
  aufgaben.py neu "Titel" [--text T|-] [--art fehler] [--bereich bots] [--prio 2] [--status eingang] [--wer Claude] [--eltern SW-38]
  aufgaben.py setze SW-12 [--status S] [--art A] [--bereich B] [--prio N] [--wer NAME|-] [--titel T] [--text T|-]
                          [--eltern SW-38|-] [--commit HASH …] [--kommentar TEXT|-] [--pruefen ja|nein] [--schalter NAME|-]
                          --pruefen ja = „Nachprüfung offen“: bleibt auf Live, keine Automatik nach 7 Tagen (SW-246)
  aufgaben.py status SW-12 arbeit [--kommentar TEXT|-]     Kurzform für setze --status
  aufgaben.py kommentar SW-12 TEXT|-                       (- = von stdin)
  aufgaben.py datei SW-12 PFAD …                           Screenshots/Logs anhängen
  aufgaben.py aufteilen SW-12 teile.json|- [--kinder]      [{"titel": …, "text": …, "art": …, "bereich": …} oder "Titel", …]
                                                           ohne --kinder ersetzt Teil 1 die Aufgabe; mit --kinder bleibt sie und
                                                           jeder Teil wird ihr Kind (Aufgabe im Epic bzw. Unteraufgabe)
  aufgaben.py import                                       neue Spiel-Tickets jetzt übernehmen

Status: eingang geplant arbeit test live erledigt verworfen · Art: fehler idee aufgabe frage epic
Hierarchie: Epic → Aufgabe → Unteraufgabe (--eltern). Ein Epic hat kein Eltern-Ticket, eine Unteraufgabe keine Kinder.
Bereich: bots welt quests gegenstaende klassen wirtschaft zeitalter client radio website server sonstiges

Umgebung: SW_AG_URL (Basis bis …/sw-ag/v1/), SW_AG_TOKEN oder SW_AG_TOKEN_DATEI, SW_AG_WER (Name im Verlauf, Vorgabe Claude).
"""
import argparse
import json
import mimetypes
import os
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
import uuid

HIER = os.path.dirname(os.path.abspath(__file__))
STAGING_URL = 'http://127.0.0.1/wp-json/sw-ag/v1/'
STAGING_TOKEN = os.path.normpath(os.path.join(HIER, '..', '..', 'nullpunkt', 'auftraege', '.aufgaben-token'))
LIVE_URL = 'http://172.22.2.50/wp-json/sw-ag/v1/'
LIVE_TOKEN = '/srv/sw/nullpunkt/auftraege/.aufgaben-token'
STATUS = ['eingang', 'geplant', 'arbeit', 'test', 'live', 'erledigt', 'verworfen']
STATUS_NAME = {'eingang': 'Eingang', 'geplant': 'Geplant', 'arbeit': 'In Arbeit', 'test': 'Test Staging', 'live': 'Live',
               'erledigt': 'Erledigt', 'verworfen': 'Verworfen'}


class Brett:
    def __init__(self, live):
        if live:
            self.url = os.environ.get('SW_AG_URL', LIVE_URL)
            tok = os.environ.get('SW_AG_TOKEN') or subprocess.run(
                ['ssh', 'wow-01', 'cat ' + LIVE_TOKEN], capture_output=True, text=True, timeout=20, stdin=subprocess.DEVNULL).stdout.strip()
        else:
            self.url = os.environ.get('SW_AG_URL', STAGING_URL)
            tok = os.environ.get('SW_AG_TOKEN', '')
            if not tok:
                f = os.environ.get('SW_AG_TOKEN_DATEI', STAGING_TOKEN)
                tok = open(f).read().strip() if os.path.isfile(f) else ''
        if not tok:
            sys.exit('Kein Schlüssel (.aufgaben-token) gefunden – läuft die Website, ist die Funktion „aufgaben“ an?')
        self.token = tok
        self.wer = os.environ.get('SW_AG_WER', 'Claude')

    def _req(self, method, path, data=None, ctype=None, raw=False):
        h = {'X-SW-Token': self.token, 'X-SW-Wer': self.wer, 'Accept': 'application/json'}
        if ctype:
            h['Content-Type'] = ctype
        r = urllib.request.Request(self.url + path, data=data, headers=h, method=method)
        try:
            with urllib.request.urlopen(r, timeout=60) as res:
                body = res.read()
        except urllib.error.HTTPError as e:
            body = e.read()
            try:
                msg = json.loads(body).get('message') or body[:300]
            except Exception:
                msg = body[:300]
            sys.exit(f'Fehler {e.code}: {msg}')
        except urllib.error.URLError as e:
            sys.exit(f'Nicht erreichbar ({self.url}): {e.reason}')
        return body if raw else json.loads(body or b'{}')

    def get(self, path, **q):
        q = {k: v for k, v in q.items() if v not in (None, '', False)}
        return self._req('GET', path + ('?' + urllib.parse.urlencode(q) if q else ''))

    def post(self, path, obj):
        return self._req('POST', path, json.dumps(obj).encode(), 'application/json')

    def upload(self, path, files):
        b = uuid.uuid4().hex
        parts = []
        for f in files:
            name = os.path.basename(f)
            mime = mimetypes.guess_type(name)[0] or 'application/octet-stream'
            with open(f, 'rb') as fh:
                data = fh.read()
            parts.append(f'--{b}\r\nContent-Disposition: form-data; name="datei[]"; filename="{name}"\r\nContent-Type: {mime}\r\n\r\n'.encode() + data + b'\r\n')
        body = b''.join(parts) + f'--{b}--\r\n'.encode()
        return self._req('POST', path, body, f'multipart/form-data; boundary={b}')

    def download(self, url):
        path = url.split('/sw-ag/v1/', 1)[1]
        return self._req('GET', path, raw=True)


def nr(s):
    s = str(s).strip().upper()
    if s.startswith('SW-'):
        s = s[3:]
    if not s.isdigit():
        sys.exit(f'Unbekannte Nummer „{s}“ (erwartet SW-12 oder 12)')
    return int(s)


def text_arg(v):
    return sys.stdin.read() if v == '-' else v


def fortschritt(f):
    return f"{f['fertig']}/{f['gesamt']} erledigt/live" if f and f.get('gesamt') else ''


def zeile(a):
    extra = []
    if a.get('eltern'):
        extra.append(('◆ ' if a.get('eltern_art') == 'epic' else '↑ ') + a['eltern_nr'])
    if a.get('fortschritt') and a['fortschritt'].get('gesamt'):
        extra.append(fortschritt(a['fortschritt']))
    elif a.get('art') == 'epic':
        extra.append('leer')
    if a.get('prio', 2) >= 3:
        extra.append({3: 'hoch', 4: 'KRITISCH'}[a['prio']])
    if a.get('bereich'):
        extra.append(a['bereich'])
    if a.get('zustaendig'):
        extra.append('→ ' + a['zustaendig'])
    if a.get('dateien'):
        extra.append(f"{a['dateien']} Anh.")
    if a.get('kommentare'):
        extra.append(f"{a['kommentare']} Komm.")
    if a.get('meldung'):
        extra.append(f"Meldung M-{a['meldung']} {a.get('spieler', '')}".strip())
    elif a.get('quelle') == 'spiel':
        extra.append(f"Ticket #{a['ticket']} {a.get('spieler', '')}".strip())
    return f"{a['nr']:>7}  {a['art']:<7} {a['titel']}" + (f"  [{' · '.join(extra)}]" if extra else '')


def cmd_liste(b, o):
    j = b.get('liste', status=o.status, art=o.art, bereich=o.bereich, zustaendig=o.wer, q=o.suche, alle=1 if o.alle else None,
              eltern=('-' if o.eltern == '-' else f'SW-{nr(o.eltern)}') if o.eltern else None)
    if o.json:
        return print(json.dumps(j['aufgaben'], ensure_ascii=False, indent=1))
    cur = None
    for a in j['aufgaben']:
        if a['status'] != cur:
            cur = a['status']
            print(f"\n== {STATUS_NAME.get(cur, cur)}")
        print(zeile(a))
    if not j['aufgaben']:
        print('Keine Aufgaben.')


def show(a):
    for p in a.get('pfad', []):
        print(f"{'Epic' if p['art'] == 'epic' else 'Aufgabe'} {p['nr']} {p['titel']} ({STATUS_NAME.get(p['status'], p['status'])}) ›")
    art = 'unteraufgabe' if a.get('ebene') == 'unteraufgabe' else a['art']
    print(f"{a['nr']} · {STATUS_NAME.get(a['status'], a['status'])} · {art} · Prio {a['prio']}"
          + (f" · {a['bereich']}" if a['bereich'] else '') + (f" · zuständig {a['zustaendig']}" if a['zustaendig'] else ''))
    print(a['titel'])
    print('-' * min(80, max(20, len(a['titel']))))
    if a['text']:
        print(a['text'])
    print()
    src = {'spiel': f"Meldung M-{a['meldung']} von {a['spieler']}" if a.get('meldung') else f"Spiel-Ticket #{a['ticket']} von {a['spieler']}", 'website': 'Website', 'werkzeug': 'Werkzeug'}.get(a['quelle'], a['quelle'])
    print(f"Herkunft: {src} · angelegt von {a['von']}" + (f" · Kapitel {a['kapitel']}" if a['kapitel'] else ''))
    if a.get('commits'):
        print('Commits: ' + a['commits'])
    if a.get('schalter'):
        print(f"Schalter: {a['schalter']} ({a.get('schalter_stufe') or 'neu'})")
    kinder = a.get('kinder_liste', [])
    if kinder:
        wort = 'Aufgaben im Epic' if a['art'] == 'epic' else 'Unteraufgaben'
        print(f"\n{wort}: {fortschritt(a.get('fortschritt')) or str(len(kinder))}")
        for k in kinder:
            sub = f"  [{fortschritt(k['fortschritt'])}]" if k.get('fortschritt') and k['fortschritt'].get('gesamt') else ''
            print(f"  {k['nr']:>7}  {STATUS_NAME.get(k['status'], k['status']):<12} {k['titel']}" + (f"  → {k['zustaendig']}" if k.get('zustaendig') else '') + sub)
        print()
    elif a['art'] == 'epic':
        print('Aufgaben im Epic: noch keine\n')
    for v in a.get('verwandt', []):
        print(f"Gehört zu: {v['nr']} {v['titel']} ({STATUS_NAME.get(v['status'], v['status'])})")
    if a.get('kontext'):
        print('\nLage beim Melden:')
        for k, v in a['kontext']:
            print(f'  {k}: {v}')
    if a.get('chat'):
        n = a['chat'].count('\n') + 1
        print(f'  Chatverlauf: {n} Zeilen (mit --json vollständig)')
    for d in a.get('dateien_liste', []):
        print(f"Anhang #{d['id']}: {d['name']} ({d['mime']}, {d['bytes'] // 1024} KB" + (f", {d['breite']}×{d['hoehe']}" if d['breite'] else '') + f") von {d['wer']}")
    for k in a.get('kommentare_liste', []):
        print(f"\n[{k['wer']}] {k['text']}")


def cmd_zeige(b, o):
    a = b.get(f'aufgabe/{nr(o.nr)}')
    if o.dateien:
        os.makedirs(o.dateien, exist_ok=True)
        for d in a.get('dateien_liste', []):
            p = os.path.join(o.dateien, f"{a['nr']}-{d['id']}-{os.path.basename(d['name'])}")
            with open(p, 'wb') as fh:
                fh.write(b.download(d['url']))
            d['lokal'] = p
    if o.json:
        return print(json.dumps(a, ensure_ascii=False, indent=1))
    show(a)
    for d in a.get('dateien_liste', []):
        if d.get('lokal'):
            print('→ ' + d['lokal'])


def felder(o):
    f = {}
    for k, attr in (('status', 'status'), ('art', 'art'), ('bereich', 'bereich'), ('prio', 'prio'), ('titel', 'titel')):
        v = getattr(o, attr, None)
        if v is not None:
            f[k] = v
    if getattr(o, 'wer', None) is not None:
        f['zustaendig'] = '' if o.wer == '-' else o.wer
    if getattr(o, 'text', None) is not None:
        f['text'] = text_arg(o.text)
    if getattr(o, 'eltern', None) is not None:
        f['eltern'] = '' if o.eltern == '-' else f'SW-{nr(o.eltern)}'
    if getattr(o, 'schalter', None) is not None:
        f['schalter'] = '' if o.schalter == '-' else o.schalter
    return f


def cmd_neu(b, o):
    f = felder(o)
    f['titel'] = o.titel
    j = b.post('aufgabe', f)
    print(j['meldung'])
    print(zeile(j['aufgabe']))


def cmd_setze(b, o):
    f = felder(o)
    if o.commit:
        cur = b.get(f'aufgabe/{nr(o.nr)}')['commits'].split()
        f['commits'] = ' '.join(cur + [c for c in o.commit if c not in cur])
    if o.kommentar:
        f['kommentar'] = text_arg(o.kommentar)
    if o.pruefen:
        f['pruefen'] = 1 if o.pruefen == 'ja' else 0
    if not f:
        sys.exit('Nichts zu ändern.')
    j = b.post(f'aufgabe/{nr(o.nr)}', f)
    print(j['meldung'] + ' ' + zeile(j['aufgabe']).strip() + f" ({STATUS_NAME[j['aufgabe']['status']]})")


def cmd_status(b, o):
    if o.neu not in STATUS:
        sys.exit('Status: ' + ' '.join(STATUS))
    f = {'status': o.neu}
    if o.kommentar:
        f['kommentar'] = text_arg(o.kommentar)
    j = b.post(f'aufgabe/{nr(o.nr)}', f)
    print(f"{j['aufgabe']['nr']} → {STATUS_NAME[j['aufgabe']['status']]}")


def cmd_kommentar(b, o):
    j = b.post(f'aufgabe/{nr(o.nr)}/kommentar', {'text': text_arg(o.text)})
    print(j['meldung'])


def cmd_datei(b, o):
    for p in o.pfade:
        if not os.path.isfile(p):
            sys.exit(f'Datei fehlt: {p}')
    j = b.upload(f'aufgabe/{nr(o.nr)}/datei', o.pfade)
    print(j['meldung'].strip())
    if not j.get('ok') or len(j.get('dateien', [])) < len(o.pfade):
        sys.exit(1)


def cmd_aufteilen(b, o):
    teile = json.loads(text_arg(o.datei) if o.datei == '-' else open(o.datei).read())
    teile = [{'titel': t} if isinstance(t, str) else t for t in teile]
    j = b.post(f'aufgabe/{nr(o.nr)}/aufteilen', {'teile': teile, 'kinder': bool(o.kinder)})
    print(j['meldung'])
    for a in j['aufgaben']:
        print(zeile(a))


def cmd_import(b, o):
    j = b.post('import', {})
    print('\n'.join(j['protokoll']) or 'Nichts Neues.')


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--live', action='store_true', help='Live (wow-01) statt Staging')
    sp = ap.add_subparsers(dest='cmd', required=True)

    p = sp.add_parser('liste')
    p.add_argument('--status'); p.add_argument('--art'); p.add_argument('--bereich'); p.add_argument('--wer')
    p.add_argument('--suche'); p.add_argument('--alle', action='store_true'); p.add_argument('--json', action='store_true')
    p.add_argument('--eltern', help='nur Kinder dieses Tickets (alle Status); „-“ = nur oberste Ebene')
    p.set_defaults(f=cmd_liste)

    p = sp.add_parser('zeige')
    p.add_argument('nr'); p.add_argument('--dateien'); p.add_argument('--json', action='store_true')
    p.set_defaults(f=cmd_zeige)

    def common(p):
        p.add_argument('--status', choices=STATUS); p.add_argument('--art'); p.add_argument('--bereich')
        p.add_argument('--prio', type=int, choices=[1, 2, 3, 4]); p.add_argument('--wer'); p.add_argument('--text')
        p.add_argument('--eltern', help='Eltern-Ticket (SW-38), bei setze „-“ = lösen')
        p.add_argument('--schalter', help='Schalter der Neuerung (SW-596, docs/schalter.md), „-“ = lösen')

    p = sp.add_parser('neu')
    p.add_argument('titel'); common(p)
    p.set_defaults(f=cmd_neu)

    p = sp.add_parser('setze')
    p.add_argument('nr'); common(p); p.add_argument('--titel'); p.add_argument('--commit', nargs='+'); p.add_argument('--kommentar')
    p.add_argument('--pruefen', choices=['ja', 'nein'], help='Nachprüfung offen (bleibt auf Live)')
    p.set_defaults(f=cmd_setze)

    p = sp.add_parser('status')
    p.add_argument('nr'); p.add_argument('neu'); p.add_argument('--kommentar')
    p.set_defaults(f=cmd_status)

    p = sp.add_parser('kommentar')
    p.add_argument('nr'); p.add_argument('text')
    p.set_defaults(f=cmd_kommentar)

    p = sp.add_parser('datei')
    p.add_argument('nr'); p.add_argument('pfade', nargs='+')
    p.set_defaults(f=cmd_datei)

    p = sp.add_parser('aufteilen')
    p.add_argument('nr'); p.add_argument('datei')
    p.add_argument('--kinder', action='store_true', help='Ticket bleibt, Teile werden seine Kinder')
    p.set_defaults(f=cmd_aufteilen)

    sp.add_parser('import').set_defaults(f=cmd_import)

    o = ap.parse_args()
    o.f(Brett(o.live), o)


if __name__ == '__main__':
    main()
