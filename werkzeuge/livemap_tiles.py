#!/usr/bin/env python3
"""Kacheln für die Weltkarte (Playermap 2.0) aus den Minimap-Texturen des eigenen WoW-Clients.

Jede Minimap-Textur deckt genau eine ADT-Kachel des Welt-Rasters ab (64 × 64 Felder à 533⅓ Yards). Daraus wird
eine Leaflet-Kachelpyramide (CRS.Simple, 256 px): Zoom 6 = eine ADT pro Kachel, Zoom 0 = ganzer Kontinent.
Spielkoordinaten → Pixel auf Zoom 6:  px = (32 - y / 533.333) * 256,  py = (32 - x / 533.333) * 256.

Zusätzlich meta.json: Kontinente, Zonen (Mittelpunkt/Grenzen aus WorldMapArea.dbc) und alle Gebietsnamen
(AreaTable.dbc, deutsch aus den Sprach-Archiven).

Aufruf (Pillow mit WebP nötig):
  python3 werkzeuge/livemap_tiles.py --client /Volumes/Offline/Games/wow_Client_3.3.5 --out daten/karten-kacheln
"""
import argparse, io, json, os, re, struct, sys, time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from shop_icons import open_mpqs  # noqa: E402  (MPQ-Reihenfolge: Patches vor Basis, Sprach-Archive dazu)
from PIL import Image  # noqa: E402

ADT = 1600.0 / 3.0  # 533.333 Yards
MAXZ = 6            # 64 ADTs = 2^6 Kacheln
CONTINENTS = [      # Kartennummer, Verzeichnis der Minimaps, Name
    (0, 'Azeroth', 'Östliche Königreiche'),
    (1, 'Kalimdor', 'Kalimdor'),
    (530, 'Expansion01', 'Scherbenwelt'),
    (571, 'Northrend', 'Nordend'),
]
SEA = (2, 28, 40)  # Hintergrund außerhalb der Minimaps (Meer)


def read_first(mpqs, name):
    for m in mpqs:
        try:
            d = m.read(name)
        except Exception:
            d = None
        if d:
            return d
    return None


def dbc_rows(data):
    magic, nrec, nfield, rsize, ssize = struct.unpack('<4s4I', data[:20])
    assert magic == b'WDBC', magic
    strings = data[20 + nrec * rsize:]

    def s(off):
        return strings[off:strings.index(b'\0', off)].decode('utf-8', 'replace') if 0 < off < len(strings) else ''
    for i in range(nrec):
        yield data[20 + i * rsize: 20 + (i + 1) * rsize], s


def area_names(mpqs):
    data = read_first(mpqs, 'DBFilesClient\\AreaTable.dbc')
    names, parent, cont = {}, {}, {}
    for rec, s in dbc_rows(data):
        u = struct.unpack_from('<11I', rec, 0)
        texts = [s(o) for o in struct.unpack_from('<16I', rec, 11 * 4)]
        name = next((t for t in [texts[3]] + texts if t), '')  # deDE-Slot zuerst (patch-Z hat beide Sprachen)
        names[u[0]], cont[u[0]], parent[u[0]] = name, u[1], u[2]
    return names, parent, cont


def zones(mpqs, names):
    data = read_first(mpqs, 'DBFilesClient\\WorldMapArea.dbc')
    out = []
    conts = {c[0] for c in CONTINENTS}
    for rec, s in dbc_rows(data):
        wid, mapid, area = struct.unpack_from('<3I', rec, 0)
        left, right, top, bottom = struct.unpack_from('<4f', rec, 4 * 4)
        if mapid in conts and area and names.get(area):
            out.append({'map': mapid, 'area': area, 'name': names[area],
                        'x': round((top + bottom) / 2, 1), 'y': round((left + right) / 2, 1),
                        'bounds': [round(v, 1) for v in (left, right, top, bottom)]})
    return out


def map_names(mpqs):
    """Map.dbc: Kartennummer → (deutscher) Name, für Charaktere in Instanzen und Schlachtfeldern."""
    out = {}
    for rec, s in dbc_rows(read_first(mpqs, 'DBFilesClient\\Map.dbc')):
        mid = struct.unpack_from('<I', rec, 0)[0]
        texts = [s(o) for o in struct.unpack_from('<16I', rec, 5 * 4)]
        name = next((t for t in [texts[3]] + texts if t), '')
        if name:
            out[str(mid)] = name
    return out


def minimap_index(mpqs):
    trs = read_first(mpqs, 'textures\\Minimap\\md5translate.trs').decode('latin-1')
    idx = {}
    for line in trs.splitlines():
        m = re.match(r'^(\w+)\\map(\d+)_(\d+)\.blp\t(\S+)', line)
        if m:
            idx.setdefault(m.group(1).lower(), {})[(int(m.group(2)), int(m.group(3)))] = m.group(4)
    return idx


def save(img, path, quality):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    img.save(path, 'WEBP', quality=quality, method=4)


def build_continent(mpqs, tiles, outdir, quality):
    """tiles: {(col,row): hashed blp name}. Schreibt outdir/{z}/{x}/{y}.webp, gibt (Anzahl, Bereich) zurück."""
    level = {}
    for (col, row), h in sorted(tiles.items()):
        raw = read_first(mpqs, 'textures\\Minimap\\' + h)
        if not raw:
            continue
        img = Image.open(io.BytesIO(raw)).convert('RGB')
        if img.size != (256, 256):
            img = img.resize((256, 256), Image.LANCZOS)
        level[(col, row)] = img
        save(img, os.path.join(outdir, str(MAXZ), str(col), f'{row}.webp'), quality)
    count = len(level)
    cols = [c for c, _ in level] or [0]
    rows = [r for _, r in level] or [0]
    rng = [min(cols), min(rows), max(cols), max(rows)]
    for z in range(MAXZ - 1, -1, -1):
        nxt = {}
        for (cx, cy) in {(c // 2, r // 2) for c, r in level}:
            canvas = Image.new('RGB', (512, 512), SEA)
            for dx in (0, 1):
                for dy in (0, 1):
                    child = level.get((cx * 2 + dx, cy * 2 + dy))
                    if child:
                        canvas.paste(child, (dx * 256, dy * 256))
            img = canvas.resize((256, 256), Image.LANCZOS)
            nxt[(cx, cy)] = img
            save(img, os.path.join(outdir, str(z), str(cx), f'{cy}.webp'), quality)
        level = nxt
    return count, rng


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--client', required=True)
    ap.add_argument('--out', required=True)
    ap.add_argument('--quality', type=int, default=78)
    ap.add_argument('--only', help='nur diese Verzeichnisse, z. B. Azeroth,Kalimdor')
    ap.add_argument('--meta-only', action='store_true', help='nur meta.json neu schreiben, keine Kacheln')
    a = ap.parse_args()
    t0 = time.time()
    mpqs = open_mpqs(a.client)
    names, parent, cont = area_names(mpqs)
    idx = minimap_index(mpqs)
    meta = {'adt': ADT, 'maxZoom': MAXZ, 'tileSize': 256, 'sea': '#%02x%02x%02x' % SEA, 'continents': [],
            'zones': zones(mpqs, names), 'areas': {str(k): v for k, v in names.items() if v},
            'maps': map_names(mpqs)}
    only = {s.lower() for s in a.only.split(',')} if a.only else None
    for mapid, d, title in CONTINENTS:
        if only and d.lower() not in only:
            continue
        tiles = idx.get(d.lower(), {})
        if a.meta_only:
            cols = [c for c, _ in tiles] or [0]
            rows = [r for _, r in tiles] or [0]
            n, rng = len(tiles), [min(cols), min(rows), max(cols), max(rows)]
        else:
            n, rng = build_continent(mpqs, tiles, os.path.join(a.out, d), a.quality)
        meta['continents'].append({'map': mapid, 'dir': d, 'name': title, 'tiles': n, 'range': rng})
        print(f'{title}: {n} Minimap-Kacheln, Bereich {rng} ({time.time() - t0:.0f} s)', flush=True)
    with open(os.path.join(a.out, 'meta.json'), 'w', encoding='utf-8') as f:
        json.dump(meta, f, ensure_ascii=False, separators=(',', ':'))
    print(f'meta.json: {len(meta["zones"])} Zonen, {len(meta["areas"])} Gebietsnamen')


if __name__ == '__main__':
    main()
