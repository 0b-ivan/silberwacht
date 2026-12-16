#!/usr/bin/env python3
"""Silberwacht SW-768 (Epic SW-698): Avatare für die Profilbild-Auswahl einlesen.

Nimmt die gemalten Avatare aus dem Lieferordner, schneidet sie quadratisch auf 256 px (JPEG, der Schankraum lädt das Bild
als `sw-avatar-<schlüssel>.jpg` hoch) und schreibt die Liste avatare.json für features/schankraum-avatare.php.

Gruppen (Entscheidung 12.12.): „Völker“ = avatar-*.png, „Schänke“ = exec-*.png ohne die fast gleichen Doppelten.
Die Schlüssel sind fest (sie stehen im User-Meta sw_avatar). Neue Bilder bekommen neue Schlüssel, alte nie umbenennen.
Volk und Geschlecht (MERKMALE, SW-775) steuern die automatische Erstwahl nach dem Hauptcharakter.

Aufruf:
  dienste/schankraum/avatare.py                      liest /Volumes/Offline/_staging/Avatare, schreibt nach theme-sw/assets/schankraum/avatare/
  dienste/schankraum/avatare.py --quelle DIR         anderer Lieferordner
  dienste/schankraum/avatare.py --trocken            nur zeigen, was entstünde

Braucht ffmpeg (Homebrew). 64 Bilder ≈ 1,3 MB.
"""
import argparse
import json
import os
import subprocess
import sys

HIER = os.path.dirname(os.path.abspath(__file__))
ZIEL = os.path.join(HIER, '..', 'cms', 'theme-sw', 'assets', 'schankraum', 'avatare')
GROESSE = 256

# Datei → (Schlüssel, Anzeigename). Reihenfolge = Reihenfolge in der Auswahl.
VOELKER = [
    ('avatar-01-verlassene.png', 'verlassene', 'Verlassene'),
    ('avatar-02-untoter.png', 'untoter', 'Untoter'),
    ('avatar-03-apothekerin.png', 'apothekerin', 'Apothekerin'),
    ('avatar-04-grabwaechter.png', 'grabwaechter', 'Grabwächter'),
    ('avatar-05-schattenpriesterin.png', 'schattenpriesterin', 'Schattenpriesterin'),
    ('avatar-06-pestwanderer.png', 'pestwanderer', 'Pestwanderer'),
    ('avatar-07-knochenjaegerin.png', 'knochenjaegerin', 'Knochenjägerin'),
    ('avatar-08-todesritter.png', 'untoter-ritter', 'Untoter Ritter'),   # Dateiname: kein Todesritter zu sehen
    ('avatar-13-todesritterin.png', 'draenei-kriegerin', 'Draenei-Kriegerin'),   # Dateiname: kein Todesritter zu sehen
    ('avatar-14-todesritter.png', 'ritter', 'Ritter'),   # Dateiname: Mensch in Rüstung, kein Todesritter
    ('avatar-03-trollin.png', 'trollin', 'Trollin'),
    ('avatar-04-troll.png', 'troll', 'Troll'),
    ('avatar-09-trollin.png', 'trollin-dunkelspeer', 'Trollin der Dunkelspeere'),
    ('avatar-10-troll.png', 'troll-dunkelspeer', 'Troll der Dunkelspeere'),
    ('avatar-11-trollschamanin.png', 'trollschamanin', 'Trollschamanin'),
    ('avatar-12-trollschamane.png', 'trollschamane-alt', 'Alter Trollschamane'),
    ('avatar-16-trollschamane.png', 'trollschamane', 'Trollschamane'),
    ('avatar-13-trolljaegerin.png', 'trolljaegerin', 'Trolljägerin'),
    ('avatar-14-trollkrieger.png', 'trollkrieger', 'Trollkrieger'),
    ('avatar-15-trollpriesterin.png', 'trollpriesterin', 'Trollpriesterin'),
    ('avatar-16-trollspaeher.png', 'trollspaeher', 'Trollspäher'),
    ('avatar-21-orkin.png', 'orkin', 'Orkin'),
    ('avatar-20-hornwaechter.png', 'hornwaechter', 'Hornwächter'),
    ('avatar-09-blutelfin.png', 'blutelfin', 'Blutelfin'),
    ('avatar-10-blutelf.png', 'blutelf', 'Blutelf'),
    ('avatar-22-nachtelf.png', 'nachtelf', 'Nachtelf'),
    ('avatar-19-elfenheilerin.png', 'elfenheilerin', 'Elfenheilerin'),
    ('avatar-15-untotenjaegerin.png', 'elfenjaegerin', 'Elfenjägerin'),   # Dateiname passt nicht zum Bild
    ('avatar-11-draenei.png', 'draenei', 'Draenei'),
    ('avatar-12-draeneimann.png', 'draeneimann', 'Draenei-Mann'),
    ('avatar-07-zwergin.png', 'zwergin', 'Zwergin'),
    ('avatar-08-zwerg.png', 'zwerg', 'Zwerg'),
    ('avatar-18-zwergenkrieger.png', 'zwergenkrieger', 'Zwergenkrieger'),
    ('avatar-24-grabritter.png', 'zwergenveteran', 'Zwergenveteran'),   # Dateiname passt nicht zum Bild
    ('avatar-05-gnomin.png', 'gnomin', 'Gnomin'),
    ('avatar-06-gnom.png', 'gnom', 'Gnom'),
    ('avatar-17-gnomenmagierin.png', 'gnomenmagierin', 'Gnomenmagierin'),
    ('avatar-23-halblingin.png', 'halblingin', 'Halblingin'),
    ('avatar-01-untote.png', 'kapuzentraegerin', 'Kapuzenträgerin'),   # Dateiname passt nicht zum Bild
]

# Rohbilder ohne sprechende Namen; weggelassen (Doppelte): 3a9e, ac22, d4ba, eb06
SCHAENKE = [
    ('exec-0643ecbd-f3f6-4664-a419-8af330bf8588.png', 'weiser', 'Weiser mit Mondlicht'),
    ('exec-127b9013-81ae-484a-9f22-76959ab54f71.png', 'zwergenschmied', 'Zwergenschmied'),
    ('exec-17b87f1c-1e15-4406-9979-aea22c74e21b.png', 'tueftlerin', 'Tüftlerin'),
    ('exec-21a9e615-469a-4201-9d3e-93f5397a83ce.png', 'vermummte', 'Vermummte'),
    ('exec-339dbce7-394b-45bd-983f-ab424fb31115.png', 'kraeuterkundige', 'Kräuterkundige'),
    ('exec-8db826a0-7724-4c82-b23c-61635e4077b5.png', 'kraeuterweib', 'Altes Kräuterweib'),
    ('exec-9a8a95a3-527c-46d4-a986-b9920c23c160.png', 'laternentraegerin', 'Laternenträgerin'),
    ('exec-58ddf69b-7dbb-4504-b8ed-aa44ceb73a66.png', 'wanderer', 'Wanderer'),
    ('exec-ac0be6d7-0dbe-4475-87b9-16c17a40595a.png', 'orkkrieger', 'Orkkrieger'),
    ('exec-b87aa79c-b090-4f7b-9a5c-cf8214b086ff.png', 'schankmaid', 'Schankmaid'),
    ('exec-b9f6d8dd-2de7-4f8d-bbc4-8a608dc192bb.png', 'veteran', 'Veteran'),
    ('exec-bd5fd957-21b9-4fa4-9f2c-4a895e240435.png', 'waldlaeuferin', 'Waldläuferin'),
    ('exec-d26bdb82-0612-40a6-95a8-bd5ccb7feb43.png', 'soeldnerin', 'Söldnerin'),
    ('exec-dce66ed9-b542-4f02-932a-764a781bcb7a.png', 'barde', 'Barde'),
    ('exec-4b96a09e-599d-4c62-870b-afd43c4305e5.png', 'katze', 'Schwarze Katze'),
    ('exec-68aa3a9c-ec5f-46ba-9fab-1d9694cc48bc.png', 'baer', 'Bär'),
    ('exec-6de7aed7-6422-4d42-a4c3-507d842f11d5.png', 'eule', 'Eule'),
    ('exec-a42eea05-63f4-4487-b9ba-23466e90762c.png', 'fuchs', 'Fuchs'),
    ('exec-a8b05358-fe2d-466d-a726-2ca19df454dc.png', 'wolf', 'Wolf'),
    ('exec-e4d2a7a8-0ff9-4e76-bc9a-3f0475f49f5b.png', 'wolf-mantel', 'Wolf im Mantel'),
    ('exec-e6642fea-b37a-4eb0-a74b-7b347ffc5008.png', 'rabe', 'Rabe'),
    ('exec-38464738-72f8-43ff-8dca-923b0729b45b.png', 'wuerfel', 'Würfel'),
    ('exec-6b6a86a0-216f-42ce-b409-e4d9d3c7665c.png', 'laterne', 'Laterne'),
    ('exec-870fa20b-101a-471b-a06d-588e56b8e784.png', 'schwert', 'Schwert im Stein'),
    ('exec-c8c76adb-8467-43c0-acd1-f67597f1b9d3.png', 'krug', 'Bierkrug'),
]


# SW-775: Volk (Rassen-IDs) und Geschlecht je Avatar für die automatische Erstwahl nach dem Main. Nach dem Bild beurteilt,
# nicht nach dem Dateinamen. Fehlt ein Eintrag (Tiere, Dinge, unklare Bilder), wird der Avatar nie automatisch vergeben.
# 1 Mensch, 2 Ork, 3 Zwerg, 4 Nachtelf, 5 Untote, 6 Tauren (kein passendes Bild), 7 Gnom, 8 Troll, 10 Blutelf, 11 Draenei
MERKMALE = {
    'verlassene': ([5], 'w'), 'untoter': ([5], 'm'), 'apothekerin': ([5], 'w'), 'grabwaechter': ([5], 'm'),
    'schattenpriesterin': ([5], 'w'), 'pestwanderer': ([5], 'm'), 'knochenjaegerin': ([5], 'w'),
    'untoter-ritter': ([5], 'm'),
    'trollin': ([8], 'w'), 'troll': ([8], 'm'), 'trollin-dunkelspeer': ([8], 'w'), 'troll-dunkelspeer': ([8], 'm'),
    'trollschamanin': ([8], 'w'), 'trollschamane-alt': ([8], 'm'), 'trollschamane': ([8], 'm'), 'trolljaegerin': ([8], 'w'),
    'trollkrieger': ([8], 'm'), 'trollpriesterin': ([8], 'w'), 'trollspaeher': ([8], 'm'),
    'orkin': ([2], 'w'), 'orkkrieger': ([2], 'm'),
    'blutelfin': ([10], 'w'), 'blutelf': ([10], 'm'), 'elfenheilerin': ([10], 'w'), 'elfenjaegerin': ([10, 4], 'w'),
    'waldlaeuferin': ([10, 4], 'w'), 'nachtelf': ([4], 'm'),
    'draenei': ([11], 'w'), 'draeneimann': ([11], 'm'), 'hornwaechter': ([11], 'm'), 'draenei-kriegerin': ([11], 'w'),
    'zwergin': ([3], 'w'), 'zwerg': ([3], 'm'), 'zwergenkrieger': ([3], 'm'), 'zwergenveteran': ([3], 'm'),
    'zwergenschmied': ([3], 'm'),
    'gnomin': ([7], 'w'), 'gnom': ([7], 'm'), 'gnomenmagierin': ([7], 'w'), 'tueftlerin': ([7], 'w'),
    'ritter': ([1], 'm'), 'kapuzentraegerin': ([1], 'w'), 'halblingin': ([1], 'w'), 'weiser': ([1], 'm'),
    'kraeuterkundige': ([1], 'w'), 'kraeuterweib': ([1], 'w'), 'vermummte': ([1], 'w'), 'wanderer': ([1], 'm'),
    'schankmaid': ([1], 'w'), 'veteran': ([1], 'm'), 'soeldnerin': ([1], 'w'), 'barde': ([1], 'm'),
}

def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--quelle', default='/Volumes/Offline/_staging/Avatare')
    ap.add_argument('--trocken', action='store_true')
    o = ap.parse_args()

    liste, schluessel = [], set()
    for gruppe, eintraege in (('Völker', VOELKER), ('Schänke', SCHAENKE)):
        for datei, k, name in eintraege:
            if k in schluessel:
                sys.exit(f'Schlüssel doppelt: {k}')
            schluessel.add(k)
            quelle = os.path.join(o.quelle, datei)
            if not os.path.isfile(quelle):
                sys.exit(f'fehlt: {quelle}')
            eintrag = {'k': k, 'name': name, 'gruppe': gruppe}
            if k in MERKMALE:
                eintrag['volk'], eintrag['g'] = MERKMALE[k]
            liste.append(eintrag)
            if o.trocken:
                print(f'{gruppe:8} {k:26} ← {datei}')
                continue
            os.makedirs(ZIEL, exist_ok=True)
            # mittig quadratisch zuschneiden (die Bilder sind schon quadratisch), dann verkleinern
            subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-i', quelle, '-vf',
                            f"crop='min(iw,ih)':'min(iw,ih)',scale={GROESSE}:{GROESSE}:flags=lanczos",
                            '-q:v', '3', os.path.join(ZIEL, k + '.jpg')], check=True)
    fremd = set(MERKMALE) - schluessel
    if fremd:
        sys.exit(f'MERKMALE ohne Avatar: {sorted(fremd)}')
    if not o.trocken:
        with open(os.path.join(ZIEL, 'avatare.json'), 'w', encoding='utf-8') as f:
            json.dump(liste, f, ensure_ascii=False, indent=1)
            f.write('\n')
    print(f'{len(liste)} Avatare' + ('' if o.trocken else f' → {os.path.normpath(ZIEL)}'))


if __name__ == '__main__':
    main()
