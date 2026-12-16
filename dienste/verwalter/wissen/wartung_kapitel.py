#!/usr/bin/env python3
"""Kapitel der Geschichte für die Wartungsseite: lua_scripts/Wissensdatenbank/Kapitel.lua → docker/web/wartung/kapitel.json.

Die Wartungsseite muss auch ohne CMS und Welt laufen, darum liest sie eine feste JSON-Datei. Sie nimmt daraus mit
phase.json das aktuelle und das nächste Kapitel (Tipps „Dieses Kapitel“, „Neu in diesem Kapitel“, „Als Nächstes“).

    python3 tools/wartung_kapitel.py           schreibt die Datei neu (nach jeder Änderung an Kapitel.lua)
    python3 tools/wartung_kapitel.py --pruefen  Rückgabe 1, wenn die Datei nicht zu Kapitel.lua passt
"""
import json
import os
import re
import sys

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
QUELLE = os.environ.get('SW_KAPITEL', os.path.join(REPO, 'lua_scripts', 'Wissensdatenbank', 'Kapitel.lua'))
ZIEL = os.path.join(REPO, 'docker', 'web', 'wartung', 'kapitel.json')
ROEMISCH = {1: 'I', 2: 'II', 3: 'III', 4: 'IV', 5: 'V', 6: 'VI'}   # Classic-Akte ohne label


class Lua:
    """Liest das schlichte Tabellenformat von Kapitel.lua: Texte, [[Langtexte]], Zahlen, Tabellen, -- Kommentare."""

    def __init__(self, text):
        self.t, self.i = text, 0

    def leer(self):
        while True:
            m = re.compile(r'\s+').match(self.t, self.i)
            if m:
                self.i = m.end()
            if self.t.startswith('--[[', self.i):
                self.i = self.t.index(']]', self.i) + 2
            elif self.t.startswith('--', self.i):
                n = self.t.find('\n', self.i)
                self.i = len(self.t) if n < 0 else n + 1
            else:
                return

    def wert(self):
        self.leer()
        c = self.t[self.i]
        if c == '{':
            return self.tabelle()
        if c == '"':
            m = re.compile(r'"((?:[^"\\]|\\.)*)"').match(self.t, self.i)
            self.i = m.end()
            return m.group(1).replace('\\"', '"').replace('\\n', '\n').replace('\\\\', '\\')
        if self.t.startswith('[[', self.i):
            e = self.t.index(']]', self.i)
            s = self.t[self.i + 2:e]
            self.i = e + 2
            return s[1:] if s.startswith('\n') else s
        m = re.compile(r'-?\d+(\.\d+)?|true|false|nil').match(self.t, self.i)
        if not m:
            raise ValueError('unbekannter Wert bei %d: %r' % (self.i, self.t[self.i:self.i + 30]))
        self.i = m.end()
        w = m.group(0)
        if w in ('true', 'false', 'nil'):
            return {'true': True, 'false': False, 'nil': None}[w]
        return float(w) if '.' in w else int(w)

    def tabelle(self):
        self.i += 1
        liste, felder = [], {}
        while True:
            self.leer()
            if self.t[self.i] == '}':
                self.i += 1
                if not felder:
                    return liste
                for n, v in enumerate(liste, 1):   # Lua: Listenteil zählt ab 1 neben benannten Feldern
                    felder.setdefault(n, v)
                return felder
            m = re.compile(r'\[(-?\d+)\]\s*=|([A-Za-z_]\w*)\s*=(?!=)').match(self.t, self.i)
            if m:
                self.i = m.end()
                felder[int(m.group(1)) if m.group(1) else m.group(2)] = self.wert()
            else:
                liste.append(self.wert())
            self.leer()
            if self.t[self.i] in ',;':
                self.i += 1


def lesen():
    with open(QUELLE, encoding='utf-8') as f:
        t = f.read()
    m = re.search(r'SW_KAPITEL_DATEN\s*=', t)
    daten = Lua(t[m.end():]).wert()
    akte_roh = daten['akte']
    akte = {}
    if isinstance(akte_roh, dict):   # [0] = Prolog plus Liste ab 1 – in Lua eine Tabelle mit beidem
        akte = {int(k): v for k, v in akte_roh.items()}
    kapitel = []
    for k in daten['kapitel']:
        a = akte.get(k.get('akt'), {})
        kapitel.append({
            'phase': k['phase'],
            'titel': k['titel'],
            'satz': k.get('satz', ''),
            'neu': k.get('neu', []),
            'akt': a.get('label') or ('Akt %s' % ROEMISCH[k['akt']] if k.get('akt') in ROEMISCH else ''),
            'aktname': a.get('name', ''),
            'zeitalter': a.get('zeitalter', ''),
        })
    return {'quelle': 'lua_scripts/Wissensdatenbank/Kapitel.lua (tools/wartung_kapitel.py)', 'kapitel': kapitel}


def main():
    neu = json.dumps(lesen(), ensure_ascii=False, indent=1) + '\n'
    alt = open(ZIEL, encoding='utf-8').read() if os.path.exists(ZIEL) else ''
    if '--pruefen' in sys.argv:
        print('kapitel.json passt zu Kapitel.lua' if neu == alt else 'kapitel.json ist veraltet – tools/wartung_kapitel.py ausführen')
        return 0 if neu == alt else 1
    if neu != alt:
        with open(ZIEL + '.tmp', 'w', encoding='utf-8') as f:
            f.write(neu)
        os.replace(ZIEL + '.tmp', ZIEL)
    print('%s: %d Kapitel' % (os.path.relpath(ZIEL, REPO), len(json.loads(neu)['kapitel'])))
    return 0


if __name__ == '__main__':
    sys.exit(main())
