#!/usr/bin/env python3
"""Quest- und Item-Hilfe für die Wissensdatenbank: erzeugt aus acore_world eine Seite pro Quest und pro Item
(wie bei Wowhead, aber mit genau den Daten dieses Servers) und schreibt sie nach acore_world.sw_wdb_seite.

Der Server-Teil (lua_scripts/Wissensdatenbank/QuestHilfe.lua) liest daraus und schickt die Seiten an das Client-Addon.
Zusätzlich landen die Fakten jeder Seite als JSON in der Spalte `fakten` – daraus schreibt tools/wdb_ki_tipps.py die KI-Tipps.

Quellen: quest_template(+_addon, _locale deDE), creature/gameobject (Spawns), creature_queststarter/-ender,
gameobject_queststarter/-ender, Loot-Tabellen (mit Referenzen und Gruppen), npc_vendor, item_template(+_locale).
Koordinaten: Spawn-Position → Prozent auf der Zonenkarte über WorldMapArea.dbc (wie die Weltkarte des Clients).
Gebietsnamen: i18n/deDE/wow_area_ids_deDE.json, Karten/Fraktionen: i18n/deDE/wow_names_deDE.json.

Items: alle mit einer Quelle oder ab Qualität „Selten“, dazu alles, worauf die Website verlinkt (verlinkte_items(): Shop,
Auktionshaus, angelegte Ausrüstung) – darum ab und zu neu laufen lassen, wenn neue Waren im Auktionshaus auftauchen.

Nach DB-Änderungen einfach neu laufen lassen (dauert ca. 1–2 Minuten, die Tabelle wird am Ende atomar getauscht):
  python3 -I tools/wdb_seiten.py                # alles erzeugen und schreiben
  python3 -I tools/wdb_seiten.py --zeige q:33   # nur eine Seite ausgeben (nichts schreiben)
"""
import argparse
import json
import math
import os
import re
import struct
import subprocess
import sys
import time
from collections import defaultdict

HIER = os.path.dirname(os.path.abspath(__file__))
# Eingänge (im Verwalter eingebunden, siehe compose.yaml): Wörterlisten aus server/i18n, Rohdaten aus daten/, Shop-Katalog des CMS
I18N = os.environ.get("SW_I18N", "/server/i18n/deDE")
DATEN = os.environ.get("SW_ALMANACH_DATEN", "/daten")
SHOP = os.environ.get("SW_SHOP_KATALOG", "/almanach/shop-catalog.json")
DB_HOST = os.environ.get("SW_DB_HOST", "db")   # Datenbank über das Netz (Dienst db); Anmeldung wie der Verwalter (SW_DB_PASS)
DB_ENV = {**os.environ, "MYSQL_PWD": os.environ.get("SW_DB_PASS", "")}
DB_CMD = ["mariadb", "-h", DB_HOST, "-uroot", "--skip-ssl-verify-server-cert", "-N", "-B", "--default-character-set=utf8mb4"]
TABLE = "sw_wdb_seite"
TABLE_WEB = "sw_wdb_web"  # Gegner- und Gebietsseiten, nur Website (das Spiel-Fenster kennt nur Quests und Items)

KLASSEN = {1: "Krieger", 2: "Paladin", 3: "Jäger", 4: "Schurke", 5: "Priester", 6: "Todesritter", 7: "Schamane",
           8: "Magier", 9: "Hexenmeister", 11: "Druide"}
VOELKER = {1: "Mensch", 2: "Orc", 3: "Zwerg", 4: "Nachtelf", 5: "Untoter", 6: "Tauren", 7: "Gnom", 8: "Troll",
           10: "Blutelf", 11: "Draenei"}
ALLIANZ, HORDE = 1101, 690  # Rassen-Masken
BERUFE = {129: "Erste Hilfe", 164: "Schmiedekunst", 165: "Lederverarbeitung", 171: "Alchemie", 182: "Kräuterkunde",
          185: "Kochkunst", 186: "Bergbau", 197: "Schneiderei", 202: "Ingenieurskunst", 333: "Verzauberkunst",
          356: "Angeln", 393: "Kürschnerei", 755: "Juwelierskunst", 773: "Inschriftenkunde", 762: "Reiten"}
QUEST_ART = {1: "Gruppenquest", 21: "Leben", 41: "PvP", 62: "Schlachtzug", 81: "Dungeon", 82: "Weltereignis",
             83: "Legendär", 84: "Eskorte", 85: "Heroisch", 88: "Schlachtzug (10)", 89: "Schlachtzug (25)"}
RANG = {1: "Elite", 2: "Rar-Elite", 3: "Boss", 4: "Rar"}
QUALITAET = ["Schlecht", "Verbreitet", "Selten", "Rar", "Episch", "Legendär", "Artefakt", "Erbstück"]
ITEM_KLASSE = {0: "Verbrauchbar", 1: "Behälter", 2: "Waffe", 3: "Edelstein", 4: "Rüstung", 5: "Reagenz",
               6: "Projektil", 7: "Handwerkswaren", 9: "Rezept", 11: "Köcher", 12: "Questgegenstand", 13: "Schlüssel",
               15: "Verschiedenes", 16: "Glyphe"}
WAFFE = {0: "Einhandaxt", 1: "Zweihandaxt", 2: "Bogen", 3: "Schusswaffe", 4: "Einhandstreitkolben",
         5: "Zweihandstreitkolben", 6: "Stangenwaffe", 7: "Einhandschwert", 8: "Zweihandschwert", 10: "Stab",
         13: "Faustwaffe", 15: "Dolch", 16: "Wurfwaffe", 18: "Armbrust", 19: "Zauberstab", 20: "Angelrute"}
RUESTUNG = {1: "Stoff", 2: "Leder", 3: "Schwere Rüstung", 4: "Platte", 6: "Schild", 7: "Buchband", 8: "Götze",
            9: "Totem", 10: "Siegel"}
PLATZ = {1: "Kopf", 2: "Hals", 3: "Schulter", 4: "Hemd", 5: "Brust", 6: "Taille", 7: "Beine", 8: "Füße",
         9: "Handgelenke", 10: "Hände", 11: "Finger", 12: "Schmuck", 13: "Einhand", 14: "Schildhand", 15: "Distanz",
         16: "Rücken", 17: "Zweihand", 18: "Tasche", 19: "Wappenrock", 20: "Brust", 21: "Waffenhand",
         22: "Schildhand", 23: "Schildhand", 25: "Wurfwaffe", 26: "Distanz", 28: "Relikt"}
WELTDROP_AB = 25        # ab so vielen Gegnern über eine Referenz: als "Weltdrop" zusammenfassen
MAX_LISTE = 8           # so viele Einträge pro Liste, der Rest als "und N weitere"
MAX_ZUSAETZE = 20       # zufällige Zusätze („… des Affen“) auf einer Gegenstandsseite
MUELL = re.compile(r"^(monster -|\[ph\]|\[dnd\]|test|old |deprecated|zzold|zz|unused|<unused>|placeholder)", re.I)
# Übersetzungs-Audit 21.11.2026: interne Platzhalter, die irgendwo im Namen stehen („Ring of Uber Resists (TEST)“, „NPC Equip 23074“,
# „The Written Word“ mit LogTitle REUSE, „FLAG - OFF THE RAILS“, „Quest 10215“) – keine eigene Seite
MUELL_IRGENDWO = re.compile(r"\(test\)|\bnpc equip\b|\breuse\b|^flag -|^quest \d+$|\bunused\b|\bdeprecated\b", re.I)


# ---------------------------------------------------------------- Datenbank
def db_query(sql):
    out = subprocess.run(DB_CMD, input=sql.encode("utf-8"), capture_output=True, check=True, env=DB_ENV).stdout
    rows = []
    for line in out.decode("utf-8", "replace").split("\n"):
        if line == "":
            continue
        rows.append([None if f == "NULL" else _unesc(f) for f in line.split("\t")])
    return rows


_ESC = {"n": "\n", "t": "\t", "0": "\0", "\\": "\\"}


def _unesc(f):
    return re.sub(r"\\(.)", lambda m: _ESC.get(m.group(1), m.group(1)), f) if "\\" in f else f


def sql_str(s):
    return "'" + str(s).replace("\\", "\\\\").replace("'", "''").replace("\0", "") + "'"


def i(v):
    try:
        return int(float(v))
    except (TypeError, ValueError):
        return 0


def f(v):
    try:
        return float(v)
    except (TypeError, ValueError):
        return 0.0


# ---------------------------------------------------------------- DBC
def dbc(name):
    with open(os.path.join(ARGS.dbc, name + ".dbc"), "rb") as fh:
        data = fh.read()
    _, n, fields, size, _ = struct.unpack("<4s4I", data[:20])
    recs, strs = data[20:20 + n * size], data[20 + n * size:]

    def s(o):
        return strs[o:strs.find(b"\0", o)].decode("utf-8", "replace") if o < len(strs) else ""
    return [(recs[k * size:(k + 1) * size], s) for k in range(n)], fields


def lade_dbc():
    global ZONEN, BOX, KARTEN, GEBIET, ELTERN, OBERSTE, FRAKTION, QUEST_XP, RUF
    de_area = json.load(open(os.path.join(I18N, "wow_area_ids_deDE.json"), encoding="utf-8"))
    de_namen = json.load(open(os.path.join(I18N, "wow_names_deDE.json"), encoding="utf-8"))
    rows, _ = dbc("AreaTable")
    GEBIET, ELTERN, OBERSTE = {}, {}, {}  # OBERSTE: map → Gebiete ohne Eltern (für Instanzen)
    for rec, s in rows:
        u = struct.unpack_from("<12I", rec)
        GEBIET[u[0]] = de_area.get(str(u[0])) or de_namen.get(s(u[11])) or s(u[11])
        ELTERN[u[0]] = u[2]
        GEBIET_KARTE[u[0]] = u[1]
        if not u[2]:
            OBERSTE.setdefault(u[1], []).append(u[0])
    rows, _ = dbc("Map")
    KARTEN = {}
    for rec, s in rows:
        u = struct.unpack_from("<23I", rec)
        # Erweiterung der Karte (Map.dbc Feld 63); Naxxramas läuft in der Classic-Phase als 40er-Schlachtzug
        KARTE_ERW[u[0]] = 0 if u[0] in KARTE_ERW_FEST else struct.unpack_from("<64I", rec)[63]
        en = s(u[5])
        # Map.dbc AreaTableID ist bei vielen Instanzen leer (Todesminen, Stratholme) → oberstes Gebiet der Karte
        area = u[22] or (OBERSTE.get(u[0], [0])[0] if u[2] != 0 else 0)
        KARTEN[u[0]] = {"name": de_namen.get(en, en), "instanz": u[2] != 0, "area": area}
    rows, _ = dbc("WorldMapArea")
    ZONEN = defaultdict(list)  # map -> [(fläche, area, left, right, top, bottom)]
    BOX = {}                   # (map, zone) -> (left, right, top, bottom)
    for rec, s in rows:
        wid, mapid, area = struct.unpack_from("<3I", rec)
        left, right, top, bottom = struct.unpack_from("<4f", rec, 16)
        if area and left != right and top != bottom:
            ZONEN[mapid].append((abs((left - right) * (top - bottom)), area, left, right, top, bottom))
            BOX[(mapid, area)] = (left, right, top, bottom)
    for z in ZONEN.values():
        z.sort()
    rows, _ = dbc("Faction")
    FRAKTION = {}
    for rec, s in rows:
        u = struct.unpack_from("<24I", rec)
        FRAKTION[u[0]] = de_namen.get(s(u[23]), s(u[23]))
        FRAKTION_ELTERN[u[0]] = u[18]
    QUEST_XP = {}
    rows, _ = dbc("QuestXP")
    for rec, s in rows:
        u = struct.unpack_from("<11I", rec)
        QUEST_XP[u[0]] = u[1:]
    global SYMBOL, FAMILIE_SYMBOL
    FAMILIE_SYMBOL = {}
    rows, nf = dbc("CreatureFamily")
    for rec, s in rows:
        u = struct.unpack_from(f"<{nf}I", rec)
        ico = s(u[nf - 1]).replace("/", "\\").split("\\")[-1].lower()
        if ico:
            FAMILIE_SYMBOL[u[0]] = ico
    SYMBOL = {}
    rows, _ = dbc("ItemDisplayInfo")
    for rec, s in rows:
        did, = struct.unpack_from("<I", rec)
        name = s(struct.unpack_from("<I", rec, 5 * 4)[0])  # InventoryIcon_1
        if name:
            SYMBOL[did] = name.lower()
    RUF = {}
    rows, _ = dbc("QuestFactionReward")
    for rec, s in rows:
        u = struct.unpack_from("<11i", rec)
        RUF[u[0]] = u[1:]


GRID = 533.33333
_GRIDS = {}


def gebiet_an(mapid, x, y):
    """Gebiets-ID an einer Stelle aus den Server-Kartendateien (maps/MMMXXYY.map, 16 × 16 Felder pro Kachel)."""
    fx, fy = 32 - x / GRID, 32 - y / GRID
    gx, gy = int(fx), int(fy)
    key = (mapid, gx, gy)
    if key not in _GRIDS:
        try:
            with open(os.path.join(ARGS.maps, f"{mapid:03d}{gx:02d}{gy:02d}.map"), "rb") as fh:
                kopf = fh.read(44)
                off = struct.unpack_from("<I", kopf, 12)[0]
                fh.seek(off)
                _, flags, gesamt = struct.unpack("<IHH", fh.read(8))
                _GRIDS[key] = gesamt if flags & 1 else struct.unpack("<256H", fh.read(512))
        except (OSError, struct.error):
            _GRIDS[key] = 0
    g = _GRIDS[key]
    if isinstance(g, int):
        return g
    return g[(int(fx * 16) & 15) * 16 + (int(fy * 16) & 15)]


def zone_von(area):
    for _ in range(5):
        p = ELTERN.get(area, 0)
        if not p:
            return area
        area = p
    return area


def ort(mapid, x, y):
    """Spielkoordinaten → (Schlüssel, Zonenname, x %, y %, Teilgebiet); Instanzen ohne Koordinaten."""
    k = KARTEN.get(mapid, {"name": f"Karte {mapid}", "instanz": True})
    if k["instanz"]:
        return (("map", mapid), k["name"], None, None, None)
    area = gebiet_an(mapid, x, y)
    zone = zone_von(area) if area else 0
    box = BOX.get((mapid, zone))
    if box:
        left, right, top, bottom = box
        px = (left - y) / (left - right) * 100
        py = (top - x) / (top - bottom) * 100
        if -2 <= px <= 102 and -2 <= py <= 102:
            teil = GEBIET.get(area) if area != zone else None
            return (("area", zone), GEBIET.get(zone, f"Gebiet {zone}"),
                    min(100, max(0, px)), min(100, max(0, py)), teil)
    return ort_rechteck(mapid, x, y, k)


def ort_rechteck(mapid, x, y, k):
    # Die Kartenrechtecke überlappen sich. Kleinste Zone gewinnt, außer der Punkt liegt dort ganz am Rand
    # (dann gehört er meist zur Nachbarzone); notfalls die Zone, in der er am weitesten innen liegt.
    best, best_rand = None, -1
    for _, area, left, right, top, bottom in ZONEN.get(mapid, ()):
        px = (left - y) / (left - right) * 100
        py = (top - x) / (top - bottom) * 100
        if 0 <= px <= 100 and 0 <= py <= 100:
            rand = min(px, 100 - px, py, 100 - py)
            if rand >= 5:
                return (("area", area), GEBIET.get(area, f"Gebiet {area}"), px, py, None)
            if rand > best_rand:
                best, best_rand = (("area", area), GEBIET.get(area, f"Gebiet {area}"), px, py, None), rand
    return best or (("map", mapid), k["name"], None, None, None)


def gruppieren(spawns, max_orte=3):
    """Spawns [(map, x, y)] → [{zone, x, y, n}] (höchstens max_orte Schwerpunkte, die größten zuerst) + Zahl der Orte.
    Dazu je Schwerpunkt key (("area", zone) / ("map", map)), map und gx/gy = mittlere Spielkoordinaten (für Kartenlinks)."""
    proZone = defaultdict(list)
    for m, x, y in spawns:
        key, name, px, py, teil = ort(m, x, y)
        proZone[(key, name)].append((px, py, teil, m, x, y))
    haufen = []
    for (key, name), pts in proZone.items():
        if pts[0][0] is None:
            haufen.append({"zone": name, "x": None, "y": None, "n": len(pts), "teil": None, "key": key,
                           "map": pts[0][3], "gx": None, "gy": None})
            continue
        cl = []  # [sx, sy, n, {teil: anzahl}, map, gx-summe, gy-summe]
        for px, py, teil, m, x, y in pts:
            for c in cl:
                if math.hypot(c[0] / c[2] - px, c[1] / c[2] - py) < 9:
                    c[0] += px; c[1] += py; c[2] += 1; c[5] += x; c[6] += y
                    break
            else:
                c = [px, py, 1, defaultdict(int), m, x, y]
                cl.append(c)
            if teil:
                c[3][teil] += 1
        for sx, sy, n, teile, m, gx, gy in cl:
            teil = max(teile, key=teile.get) if teile else None
            haufen.append({"zone": name, "x": round(sx / n, 1), "y": round(sy / n, 1), "n": n, "teil": teil,
                           "key": key, "map": m, "gx": round(gx / n, 1), "gy": round(gy / n, 1)})
    haufen.sort(key=lambda h: -h["n"])
    return haufen[:max_orte], len(haufen)


# ---------------------------------------------------------------- Links (nur Website)
# Das Seitenformat bleibt fürs Spiel-Fenster unverändert ({n:Name}, Gebietsname als Text, {c:x / y}). Welche Seite bzw.
# welcher Kartenpunkt dahintersteht, merkt sich jede Seite in der Spalte `links` (JSON):
#   {"n": {Markentext: npc-entry}, "g": {Gebietsname: "g:<area>" | "m:<map>"}, "c": {"x / y": [map, x, y, Gebiet]}}
LINKS = {"n": {}, "g": {}, "c": {}}
NPC_REF = set()     # alle verlinkten NPC-Entries → bekommen eine Seite
GEBIET_REF = set()  # alle verlinkten Gebiete ("g:<area>" / "m:<map>")


def links_neu():
    global LINKS
    LINKS = {"n": {}, "g": {}, "c": {}}
    return LINKS


def gebiet_key(key):
    return f"g:{key[1]}" if key[0] == "area" else f"m:{key[1]}"


def gebiet_link(name, gk):
    LINKS["g"].setdefault(name, gk)
    GEBIET_REF.add(gk)


def haupt_npc(D, entries):
    """Von gleichnamigen Entries den mit den meisten Spawns (der bekommt die Seite)."""
    entries = [e for e in entries if e in D["npc"]] or list(entries)
    return max(entries, key=lambda e: (len(D["spawn_npc"].get(e, ())), -e))


MAX_PUNKTE = 300  # je Gebiet und Ebene


def karte_punkte(art, titel, spawns, label=None, ziel=0, nur=None):
    """Spawns [(map, x, y)] → Punkte für die Karte der Website (LINKS["karten"], nur Gebiete mit Prozentkoordinaten).
    art: Ebene (spawn, start, ende, ziel, drop, haendler, objekt, questgeber, lehrer, flug, gastwirt, selten);
    label/ziel: Name und NPC-Entry des Punkts (Link auf die NPC-Seite); nur: nur dieses Gebiet."""
    for m, x, y in spawns:
        key, name, px, py, _ = ort(m, x, y)
        if px is None or key[0] != "area" or (nur and key[1] != nur):
            continue
        k = LINKS.setdefault("karten", {}).setdefault(key[1], {"name": name, "ebenen": {}})
        eb = k["ebenen"].setdefault(art, {"titel": titel, "punkte": []})
        pkt = [round(px, 1), round(py, 1)] + ([label, ziel] if label else [])
        if len(eb["punkte"]) < MAX_PUNKTE and pkt not in eb["punkte"]:
            eb["punkte"].append(pkt)


def n_mark(D, entries, text=None):
    """{n:…}-Marke für einen oder mehrere (gleichnamige) NPCs; merkt sich das Ziel für die Website."""
    if isinstance(entries, int):
        entries = [entries]
    e = haupt_npc(D, entries)
    t = tok(text) if text else npc_name(D, e)
    if e in D["npc"]:
        LINKS["n"].setdefault(t, e)
        NPC_REF.add(e)
    return f"{{n:{t}}}"


def koord(h):
    if h["x"] is None:
        return h["zone"]
    return f"{h['zone']} {{c:{fmt_zahl(h['x'])} / {fmt_zahl(h['y'])}}}"


def fmt_zahl(v):
    return f"{v:.1f}".replace(".", ",")


def fmt_chance(p):
    p *= 100
    if p >= 99.5:
        return "immer"
    if p >= 10:
        return f"{p:.0f} %"
    if p >= 1:
        return fmt_zahl(p) + " %"
    return f"{p:.2f} %".replace(".", ",")


def fmt_geld(kupfer):
    g, s, k = kupfer // 10000, kupfer // 100 % 100, kupfer % 100
    teile = [f"{g} G"] if g else []
    if s:
        teile.append(f"{s} S")
    if k or not teile:
        teile.append(f"{k} K")
    return " ".join(teile)


def tok(text):
    """Text für das Seitenformat entschärfen: geschweifte Klammern sind Link-Marken."""
    return (text or "").replace("{", "(").replace("}", ")")


# ---------------------------------------------------------------- Daten laden
def laden():
    t0 = time.time()
    W = "acore_world."
    D = {}
    q_cols = ("ID,QuestLevel,MinLevel,QuestSortID,QuestInfoID,SuggestedGroupNum,RewardNextQuest,RewardXPDifficulty,"
              "RewardMoney,StartItem,Flags,AllowableRaces,LogTitle,LogDescription,QuestDescription,"
              + ",".join(f"RewardItem{n},RewardAmount{n}" for n in range(1, 5)) + ","
              + ",".join(f"RewardChoiceItemID{n},RewardChoiceItemQuantity{n}" for n in range(1, 7)) + ","
              + ",".join(f"RewardFactionID{n},RewardFactionValue{n},RewardFactionOverride{n}" for n in range(1, 6)) + ","
              + ",".join(f"RequiredNpcOrGo{n},RequiredNpcOrGoCount{n}" for n in range(1, 5)) + ","
              + ",".join(f"RequiredItemId{n},RequiredItemCount{n}" for n in range(1, 7)) + ","
              + ",".join(f"ItemDrop{n}" for n in range(1, 5)) + ","
              + ",".join(f"ObjectiveText{n}" for n in range(1, 5)) + ",RewardSpell,RewardDisplaySpell,TimeAllowed")
    names = q_cols.split(",")
    D["quest"] = {}
    for r in db_query(f"SELECT {q_cols} FROM {W}quest_template"):
        D["quest"][i(r[0])] = dict(zip(names, r))
    for r in db_query(f"SELECT ID,MaxLevel,AllowableClasses,PrevQuestID,NextQuestID,ExclusiveGroup,RequiredSkillID,"
                      f"RequiredSkillPoints,SpecialFlags,BreadcrumbForQuestId FROM {W}quest_template_addon"):
        q = D["quest"].get(i(r[0]))
        if q:
            q.update(zip(["_", "MaxLevel", "AllowableClasses", "PrevQuestID", "NextQuestID", "ExclusiveGroup",
                          "RequiredSkillID", "RequiredSkillPoints", "SpecialFlags", "Breadcrumb"], r))
    for r in db_query(f"SELECT ID,Title,Details,Objectives,ObjectiveText1,ObjectiveText2,ObjectiveText3,ObjectiveText4 "
                      f"FROM {W}quest_template_locale WHERE locale='deDE'"):
        q = D["quest"].get(i(r[0]))
        if q:
            q["de"] = {"titel": r[1], "text": r[2], "ziel": r[3], "ot": r[4:8]}

    D["npc"] = {}
    for r in db_query(f"SELECT entry,name,subname,minlevel,maxlevel,`rank`,lootid,pickpocketloot,skinloot,KillCredit1,"
                      f"KillCredit2,npcflag,faction,flags_extra,type,family FROM {W}creature_template"):
        D["npc"][i(r[0])] = {"name": r[1], "sub": r[2], "min": i(r[3]), "max": i(r[4]), "rang": i(r[5]),
                             "loot": i(r[6]), "pp": i(r[7]), "skin": i(r[8]), "kc": (i(r[9]), i(r[10])),
                             "npcflag": i(r[11]), "fx": i(r[13]), "typ": i(r[14]), "familie": i(r[15]), "modell": 0,
                             "en": r[1]}
    for r in db_query(f"SELECT CreatureID,CreatureDisplayID FROM {W}creature_template_model ORDER BY CreatureID,Idx"):
        n = D["npc"].get(i(r[0]))
        if n and not n["modell"]:
            n["modell"] = i(r[1])
    for r in db_query(f"SELECT entry,Name,Title FROM {W}creature_template_locale WHERE locale='deDE'"):
        n = D["npc"].get(i(r[0]))
        if n:
            if r[1]:
                n["name"] = r[1]
            if r[2]:
                n["sub"] = r[2]
    # Varianten ohne deDE-Zeile („Frostwolf Warrior (1)“, Schwierigkeits-/Alteractal-Stufen): deutscher Name der Grundform
    # (gleicher englischer Name ohne „ (n)“), sonst blieb der englische Name auf der Seite (Übersetzungs-Audit 21.11.2026)
    de_nach_en = {}
    for n in D["npc"].values():
        if n["name"] != n["en"] and n["en"]:
            de_nach_en.setdefault(n["en"], n["name"])
    for n in D["npc"].values():
        if n["name"] == n["en"]:
            m = re.match(r"^(.*?) \(\d+\)$", n["en"] or "")
            if m and m.group(1) in de_nach_en:
                n["name"] = de_nach_en[m.group(1)]
    D["go"] = {}
    for r in db_query(f"SELECT entry,type,name,Data1,Data0 FROM {W}gameobject_template"):
        D["go"][i(r[0])] = {"typ": i(r[1]), "name": r[2], "loot": i(r[3]) if i(r[1]) in (3, 25) else 0,
                            "lock": i(r[4]) if i(r[1]) == 3 else 0}
    D["eingang"] = []  # Dungeon-Eingänge: AreaTrigger (draußen) → Instanzkarte
    ziele = {i(r[0]): i(r[1]) for r in db_query(f"SELECT ID,target_map FROM {W}areatrigger_teleport")}
    rows, _ = dbc("AreaTrigger")
    for rec, _s in rows:
        tid, mapid = struct.unpack_from("<2I", rec)
        x, y = struct.unpack_from("<2f", rec, 8)
        if tid in ziele and KARTEN.get(ziele[tid], {}).get("instanz") and not KARTEN.get(mapid, {}).get("instanz"):
            D["eingang"].append((mapid, x, y, ziele[tid]))
    for r in db_query(f"SELECT entry,name FROM {W}gameobject_template_locale WHERE locale='deDE'"):
        g = D["go"].get(i(r[0]))
        if g and r[1]:
            g["name"] = r[1]

    D["item"] = {}
    zauber_sp = ",".join(f"spellid_{n},spelltrigger_{n},spellcooldown_{n},spellcategorycooldown_{n}" for n in range(1, 6))
    for r in db_query(f"SELECT entry,class,subclass,name,Quality,ItemLevel,RequiredLevel,BuyPrice,SellPrice,"
                      f"InventoryType,startquest,AllowableClass,displayid,RandomProperty,RandomSuffix,{zauber_sp} FROM {W}item_template"):
        D["item"][i(r[0])] = {"klasse": i(r[1]), "unter": i(r[2]), "name": r[3], "q": i(r[4]), "ilvl": i(r[5]),
                              "req": i(r[6]), "kauf": i(r[7]), "verkauf": i(r[8]), "platz": i(r[9]),
                              "startquest": i(r[10]), "icon": SYMBOL.get(i(r[12]), ""), "zufall": (i(r[13]), i(r[14])),
                              "zauber": [(i(r[k]), i(r[k + 1]), i(r[k + 2]), i(r[k + 3])) for k in range(15, 35, 4) if i(r[k]) > 0]}
    D["zufall"] = defaultdict(list)  # RandomProperty/RandomSuffix → [(ItemRandomProperties/-Suffix-ID, Chance %)]
    for r in db_query(f"SELECT entry,ench,chance FROM {W}item_enchantment_template"):
        D["zufall"][i(r[0])].append((i(r[1]), f(r[2])))
    for r in db_query(f"SELECT ID,Name FROM {W}item_template_locale WHERE locale='deDE'"):
        it = D["item"].get(i(r[0]))
        if it and r[1]:
            it["name"] = r[1]

    D["spawn_npc"] = defaultdict(list)
    for r in db_query(f"SELECT id,map,position_x,position_y FROM {W}creature"):
        D["spawn_npc"][i(r[0])].append((i(r[1]), f(r[2]), f(r[3])))
    D["spawn_go"] = defaultdict(list)
    for r in db_query(f"SELECT id,map,position_x,position_y FROM {W}gameobject"):
        D["spawn_go"][i(r[0])].append((i(r[1]), f(r[2]), f(r[3])))

    def rel(tab):
        m = defaultdict(list)
        for a, b in db_query(f"SELECT id,quest FROM {W}{tab}"):
            m[i(b)].append(i(a))
        return m
    D["start_npc"], D["ende_npc"] = rel("creature_queststarter"), rel("creature_questender")
    D["start_go"], D["ende_go"] = rel("gameobject_queststarter"), rel("gameobject_questender")

    D["loot"] = {}
    for tab in ("creature", "reference", "gameobject", "item", "skinning", "pickpocketing", "fishing"):
        t = defaultdict(list)
        for r in db_query(f"SELECT Entry,Item,Reference,Chance,QuestRequired,GroupId,MinCount,MaxCount "
                          f"FROM {W}{tab}_loot_template"):
            t[i(r[0])].append((i(r[1]), i(r[2]), f(r[3]), i(r[4]), i(r[5]), i(r[6]), i(r[7])))
        D["loot"][tab] = t
    D["vendor"] = defaultdict(list)
    for r in db_query(f"SELECT entry,item,maxcount,ExtendedCost FROM {W}npc_vendor"):
        D["vendor"][i(r[1])].append((i(r[0]), i(r[2]), i(r[3])))
    # Händler-Vorlagen: npc_vendor.item < 0 heißt "führt auch die Liste von Händler -item"
    liste = defaultdict(list)  # Händler -> [(item, maxcount, extcost)]
    for item, rows in D["vendor"].items():
        if item > 0:
            for e, mc, ec in rows:
                liste[e].append((item, mc, ec))
    for ref in [k for k in D["vendor"] if k < 0]:
        for vendor_npc, _, _ in D["vendor"].pop(ref):
            for item, mc, ec in liste.get(-ref, ()):
                D["vendor"][item].append((vendor_npc, mc, ec))
    D["start_item"] = defaultdict(list)
    for k, it in D["item"].items():
        if it["startquest"]:
            D["start_item"][it["startquest"]].append(k)
    D["nachfolger"] = defaultdict(set)
    for k, q in D["quest"].items():
        if i(q.get("PrevQuestID")) > 0:
            D["nachfolger"][i(q["PrevQuestID"])].add(k)
    print(f"Daten geladen in {time.time() - t0:.0f} s: {len(D['quest'])} Quests, {len(D['item'])} Items, "
          f"{len(D['npc'])} NPCs", file=sys.stderr)
    return D


# ---------------------------------------------------------------- Loot auflösen
def tabelle_aufloesen(D, tab, entry, tiefe=0, cache={}):
    """Eine Loot-Tabelle → {item: Chance 0..1} (Gruppen und Referenzen eingerechnet, Näherung)."""
    key = (tab, entry)
    if key in cache:
        return cache[key]
    rows = D["loot"][tab].get(entry, [])
    erg = {}
    gruppen = defaultdict(list)
    for row in rows:
        gruppen[row[4]].append(row)
    for gid, grows in gruppen.items():
        explizit = sum(abs(r[2]) for r in grows if r[2] != 0) if gid else 0
        null = [r for r in grows if r[2] == 0]
        anteil = max(0.0, 100 - explizit) / len(null) if (gid and null) else 0
        for item, ref, chance, questreq, _, mn, mx in grows:
            c = abs(chance) if chance != 0 else anteil
            p = min(1.0, c / 100)
            if p <= 0:
                continue
            if ref and tiefe < 4:
                n = max(1, mx)
                p_ref = 1 - (1 - p) ** n
                for it2, p2 in tabelle_aufloesen(D, "reference", ref, tiefe + 1).items():
                    _plus(erg, it2, p_ref * p2, ref)
            elif not ref:
                _plus(erg, item, p, None)
    erg = {k: v for k, v in erg.items()}
    cache[key] = erg
    return erg


def _plus(erg, item, p, ref):
    alt = erg.get(item)
    erg[item] = 1 - (1 - alt) * (1 - p) if alt else p


def quellen_index(D):
    """item → Quellen: Drops (NPC), Objekte, Behälter-Items, Kürschnern, Taschendiebstahl, Angeln, Händler, Quests."""
    Q = defaultdict(lambda: defaultdict(list))
    loot_npc = defaultdict(list)
    skin_npc = defaultdict(list)
    pp_npc = defaultdict(list)
    for e, n in D["npc"].items():
        if n["loot"]:
            loot_npc[n["loot"]].append(e)
        if n["skin"]:
            skin_npc[n["skin"]].append(e)
        if n["pp"]:
            pp_npc[n["pp"]].append(e)
    # Welche Items kommen nur über weit verbreitete Referenzen (Weltdrops)? Pro Referenz zählen, wie viele NPCs sie haben.
    for tab, owners, art in (("creature", loot_npc, "drop"), ("skinning", skin_npc, "kuerschnern"),
                             ("pickpocketing", pp_npc, "taschendieb")):
        for lid, npcs in owners.items():
            for item, p in tabelle_aufloesen(D, tab, lid).items():
                for e in npcs:
                    Q[item][art].append((e, p))
    loot_go = defaultdict(list)
    for e, g in D["go"].items():
        if g["loot"]:
            loot_go[g["loot"]].append(e)
    for lid, gos in loot_go.items():
        for item, p in tabelle_aufloesen(D, "gameobject", lid).items():
            for e in gos:
                Q[item]["objekt"].append((e, p))
    for cont in D["loot"]["item"]:
        for item, p in tabelle_aufloesen(D, "item", cont).items():
            Q[item]["behaelter"].append((cont, p))
    for area in D["loot"]["fishing"]:
        for item, p in tabelle_aufloesen(D, "fishing", area).items():
            Q[item]["angeln"].append((area, p))
    for item, rows in D["vendor"].items():
        for npc, mc, ec in rows:
            Q[item]["haendler"].append((npc, mc, ec))
    for qid, q in D["quest"].items():
        for n in range(1, 5):
            if i(q[f"RewardItem{n}"]):
                Q[i(q[f"RewardItem{n}"])]["belohnung"].append(qid)
        for n in range(1, 7):
            if i(q[f"RewardChoiceItemID{n}"]):
                Q[i(q[f"RewardChoiceItemID{n}"])]["belohnung"].append(qid)
        for n in range(1, 7):
            if i(q[f"RequiredItemId{n}"]):
                Q[i(q[f"RequiredItemId{n}"])]["benoetigt"].append(qid)
        if i(q["StartItem"]):
            Q[i(q["StartItem"])]["bekommt"].append(qid)
    return Q


# ---------------------------------------------------------------- Bausteine
def q_titel(D, qid):
    q = D["quest"].get(qid)
    if not q:
        return f"Quest {qid}"
    return (q.get("de") or {}).get("titel") or q["LogTitle"] or f"Quest {qid}"


def q_link(D, qid):
    q = D["quest"].get(qid)
    lvl = i(q["QuestLevel"]) if q else 0
    return f"{{q:{qid}:{lvl}:{tok(q_titel(D, qid))}}}"


def i_link(D, iid, menge=1):
    it = D["item"].get(iid)
    if not it:
        return f"Item {iid}"
    s = f"{{i:{iid}:{it['q']}:{tok(it['name'])}}}"
    return f"{menge}× {s}" if menge and menge > 1 else s


def npc_name(D, e):
    n = D["npc"].get(e)
    return tok(n["name"]) if n else f"NPC {e}"


def npc_stufe(n):
    if not n:
        return ""
    s = str(n["min"]) if n["min"] == n["max"] else f"{n['min']}–{n['max']}"
    r = RANG.get(n["rang"])
    return f"Stufe {s}" + (f", {r}" if r else "")


_ORTE = {}


def _orte(D, art, entries):
    key = (art, tuple(entries))
    if key not in _ORTE:
        pts = []
        for e in entries:
            pts.extend(D[art].get(e, ()))
        _ORTE[key] = gruppieren(pts) if pts else ([], 0)
    return _ORTE[key]


def npc_orte(D, entries):
    return _orte(D, "spawn_npc", entries)


def go_orte(D, entries):
    return _orte(D, "spawn_go", entries)


def orte_text(orte, gesamt):
    if not orte:
        return "Ort unbekannt"
    proZone = {}
    for h in orte:
        proZone.setdefault(h["zone"], []).append(h)
    teile = []
    for zone, hs in proZone.items():
        orte_merken(hs)
        pkt = [f"{{c:{fmt_zahl(h['x'])} / {fmt_zahl(h['y'])}}}" for h in hs if h["x"] is not None]
        teile.append(tok(zone) + (" " + " und ".join(pkt) if pkt else ""))
    s = ", ".join(teile)
    if gesamt > len(orte):
        s += f" (+{gesamt - len(orte)} weitere Orte)"
    return s


def orte_merken(hs):
    """Gebietsname und Koordinaten dieser Schwerpunkte für die Website-Links merken."""
    for h in hs:
        key = h.get("key")
        if key and (key[0] == "area" or KARTEN.get(key[1], {}).get("instanz")):
            gebiet_link(tok(h["zone"]), gebiet_key(key))
        if h["x"] is not None and h.get("gx") is not None:
            LINKS["c"].setdefault(f"{fmt_zahl(h['x'])} / {fmt_zahl(h['y'])}", [h["map"], h["gx"], h["gy"], h["zone"]])


def orte_fakten(orte):
    return [{k: v for k, v in (("zone", h["zone"]), ("teilgebiet", h["teil"]), ("x", h["x"]), ("y", h["y"]),
                                ("anzahl", h["n"])) if v is not None} for h in orte]


def seite_text(D, txt):
    """Questtext: $B → Zeilenumbruch; $N/$C/$R/$G ersetzt der Client."""
    txt = (txt or "").replace("$B", "\n").replace("$b", "\n")
    txt = re.sub(r"\n{3,}", "\n\n", txt)
    return tok(txt.strip())


def kreditgeber(D, e):
    """Gegner, die für den Zielbegriff e (KillCredit) zählen, inkl. e selbst."""
    if not hasattr(kreditgeber, "idx"):
        idx = defaultdict(set)
        for k, n in D["npc"].items():
            for kc in n["kc"]:
                if kc:
                    idx[kc].add(k)
        kreditgeber.idx = idx
    return sorted({e} | kreditgeber.idx.get(e, set()))


# ---------------------------------------------------------------- Quest-Seite
def quest_seite(D, Q, qid):
    q = D["quest"][qid]
    de = q.get("de") or {}
    titel = q_titel(D, qid)
    lvl, minlvl = i(q["QuestLevel"]), i(q["MinLevel"])
    L, F = [], {"art": "quest", "id": qid, "titel": titel, "stufe": lvl, "mindeststufe": minlvl}

    # Überblick
    L.append("# Überblick")
    zeile = f"Stufe {lvl if lvl > 0 else 'passend zu dir'}"
    if minlvl:
        zeile += f" (annehmbar ab Stufe {minlvl})"
    L.append("- " + zeile)
    sort = i(q["QuestSortID"])
    if sort > 0:
        F["gebiet"] = GEBIET.get(sort)
        if sort in GEBIET:
            gebiet_link(tok(GEBIET[sort]), f"g:{sort}")
        L.append(f"- Gebiet: {tok(GEBIET.get(sort, '?'))}")
    art = QUEST_ART.get(i(q["QuestInfoID"]))
    grp = i(q["SuggestedGroupNum"])
    if art or grp > 1:
        t = art or "Gruppenquest"
        if grp > 1:
            t += f" (empfohlen: {grp} Spieler)"
        F["art_text"] = t
        L.append(f"- {t}")
    races = i(q["AllowableRaces"]) & (ALLIANZ | HORDE)
    if races and races != ALLIANZ | HORDE:
        if races & HORDE == 0:
            F["fraktion"] = "Allianz"
        elif races & ALLIANZ == 0:
            F["fraktion"] = "Horde"
        if races in (ALLIANZ, HORDE):
            L.append(f"- Nur für die {F['fraktion']}")
        else:
            F["voelker"] = [v for k, v in VOELKER.items() if races & (1 << (k - 1))]
            L.append("- Nur für: " + ", ".join(F["voelker"]))
    klassen = i(q.get("AllowableClasses"))
    if klassen:
        F["klassen"] = [v for k, v in KLASSEN.items() if klassen & (1 << (k - 1))]
        L.append("- Klasse: " + ", ".join(F["klassen"]))
    skill = i(q.get("RequiredSkillID"))
    if skill:
        F["beruf"] = BERUFE.get(skill, f"Fertigkeit {skill}")
        pts = i(q.get("RequiredSkillPoints"))
        L.append(f"- Beruf: {F['beruf']}" + (f" ({pts})" if pts else ""))
    flags, special = i(q["Flags"]), i(q.get("SpecialFlags"))
    if flags & 0x1000:
        L.append("- Tägliche Quest"); F["taeglich"] = True
    elif flags & 0x8000:
        L.append("- Wöchentliche Quest"); F["woechentlich"] = True
    elif special & 1:
        L.append("- Wiederholbar"); F["wiederholbar"] = True
    if i(q["TimeAllowed"]):
        F["zeitlimit_min"] = i(q["TimeAllowed"]) // 60
        L.append(f"- Zeitlimit: {i(q['TimeAllowed']) // 60} Minuten")

    # Annahme / Abgabe
    def personen(npcs, gos, art, titel):
        eintraege = []
        for e in npcs:
            n = D["npc"].get(e)
            karte_punkte(art, titel, D["spawn_npc"].get(e, ())[:20], npc_name(D, e), e if npc_ok(D, e) else 0)
            orte, ges = npc_orte(D, [e])
            sub = f" <{tok(n['sub'])}>" if n and n.get("sub") else ""
            L.append(f"- {n_mark(D, e)}{sub} – {orte_text(orte, ges)}")
            eintraege.append({"name": n["name"] if n else str(e), "titel": n.get("sub") if n else None,
                              "orte": orte_fakten(orte)})
        for e in gos:
            g = D["go"].get(e)
            orte, ges = go_orte(D, [e])
            karte_punkte(art, titel, D["spawn_go"].get(e, ())[:20], tok(g["name"]) if g else str(e))
            L.append(f"- {{o:{tok(g['name']) if g else e}}} – {orte_text(orte, ges)}")
            eintraege.append({"name": g["name"] if g else str(e), "objekt": True, "orte": orte_fakten(orte)})
        return eintraege

    start_items = D["start_item"].get(qid, [])
    if D["start_npc"].get(qid) or D["start_go"].get(qid) or start_items:
        L.append("# Annahme")
        F["questgeber"] = personen(D["start_npc"].get(qid, [])[:4], D["start_go"].get(qid, [])[:2], "start", "Annahme")
        for k in start_items[:3]:
            L.append(f"- Beginnt mit dem Gegenstand {i_link(D, k)}")
            F["questgeber"].append({"name": D["item"][k]["name"], "gegenstand": True, "quellen": item_kurz(D, Q, k)})
            for z in item_quellen_zeilen(D, Q, k, kurz=True):
                L.append("  " + z)
    if D["ende_npc"].get(qid) or D["ende_go"].get(qid):
        L.append("# Abgabe")
        F["abgabe"] = personen(D["ende_npc"].get(qid, [])[:4], D["ende_go"].get(qid, [])[:2], "ende", "Abgabe")

    # Ziele
    ziele_L, ziele_F = [], []
    if de.get("ziel") or q["LogDescription"]:
        ziele_L.append(seite_text(D, de.get("ziel") or q["LogDescription"]))
        F["ziel_text"] = de.get("ziel") or q["LogDescription"]
    ot_de = de.get("ot") or [None] * 4
    for n in range(1, 5):
        e, cnt = i(q[f"RequiredNpcOrGo{n}"]), i(q[f"RequiredNpcOrGoCount{n}"])
        if not e:
            continue
        ot = ot_de[n - 1] or q[f"ObjectiveText{n}"]
        if e > 0:
            gegner = kreditgeber(D, e)
            echte = [g for g in gegner if D["spawn_npc"].get(g)] or gegner
            orte, ges = npc_orte(D, echte)
            n0 = D["npc"].get(echte[0])
            name = ot or None
            for g in echte[:6]:
                karte_punkte("ziel", "Questziel", D["spawn_npc"].get(g, ()), npc_name(D, g), g if npc_ok(D, g) else 0)
            ziele_L.append(f"- {cnt}× {n_mark(D, echte, name)}" + (f" ({npc_stufe(n0)})" if n0 and not ot else "")
                           + f" – {orte_text(orte, ges)}")
            ziele_F.append({"typ": "npc", "anzahl": cnt, "name": ot or (n0["name"] if n0 else str(e)),
                            "stufe": npc_stufe(n0) if n0 else None, "orte": orte_fakten(orte)})
        else:
            g = D["go"].get(-e)
            orte, ges = go_orte(D, [-e])
            name = tok(ot) if ot else (tok(g["name"]) if g else str(-e))
            karte_punkte("ziel", "Questziel", D["spawn_go"].get(-e, ()), name)
            ziele_L.append(f"- {cnt}× {{o:{name}}} benutzen – {orte_text(orte, ges)}")
            ziele_F.append({"typ": "objekt", "anzahl": cnt, "name": ot or (g["name"] if g else str(-e)),
                            "orte": orte_fakten(orte)})
    mitgegeben = {i(q["StartItem"])} | {i(q[f"ItemDrop{n}"]) for n in range(1, 5)}
    for n in range(1, 7):
        item, cnt = i(q[f"RequiredItemId{n}"]), i(q[f"RequiredItemCount{n}"])
        if not item:
            continue
        ziele_L.append(f"- {i_link(D, item, cnt)} besorgen")
        if item in mitgegeben:
            ziele_L.append("   bekommst du bei der Quest (oder aus einem mitgegebenen Gegenstand)")
            ziele_F.append({"typ": "item", "anzahl": cnt, "name": D["item"].get(item, {}).get("name"),
                            "mitgegeben": True})
            continue
        zeilen = item_quellen_zeilen(D, Q, item, kurz=True)
        quellen_karte(D, Q, item, 3, "ziel", "Questziel")
        ziele_L.extend("   " + z for z in zeilen)
        ziele_F.append({"typ": "item", "anzahl": cnt, "name": D["item"].get(item, {}).get("name"),
                        "quellen": item_kurz(D, Q, item)})
    if ziele_L:
        L.append("# Ziele")
        L.extend(ziele_L)
    if ziele_F:
        F["ziele"] = ziele_F

    # Belohnung
    bel = []
    if i(q["RewardXPDifficulty"]) and lvl > 0 and lvl in QUEST_XP:
        xp = QUEST_XP[lvl][min(9, i(q["RewardXPDifficulty"]))]
        xp = (5 * ((xp + 2) // 5) if xp <= 100 else 10 * ((xp + 5) // 10) if xp <= 500
              else 25 * ((xp + 12) // 25) if xp <= 1000 else 50 * ((xp + 25) // 50))
        if xp:
            bel.append(f"- {xp} Erfahrung (bei passender Stufe)")
            F["xp"] = xp
    geld = i(q["RewardMoney"])
    if geld > 0:
        bel.append(f"- {fmt_geld(geld)}")
        F["geld_kupfer"] = geld
    feste = [(i(q[f"RewardItem{n}"]), i(q[f"RewardAmount{n}"])) for n in range(1, 5) if i(q[f"RewardItem{n}"])]
    if feste:
        bel.append("- Du bekommst: " + ", ".join(i_link(D, a, b) for a, b in feste))
        F["belohnung_items"] = [D["item"].get(a, {}).get("name") for a, _ in feste]
    wahl = [(i(q[f"RewardChoiceItemID{n}"]), i(q[f"RewardChoiceItemQuantity{n}"])) for n in range(1, 7)
            if i(q[f"RewardChoiceItemID{n}"])]
    if wahl:
        bel.append("- Zur Auswahl: " + ", ".join(i_link(D, a, b) for a, b in wahl))
        F["auswahl_items"] = [D["item"].get(a, {}).get("name") for a, _ in wahl]
    for n in range(1, 6):
        fr, val, ov = i(q[f"RewardFactionID{n}"]), i(q[f"RewardFactionValue{n}"]), i(q[f"RewardFactionOverride{n}"])
        if not fr:
            continue
        menge = ov // 100 if ov else (RUF.get(1 if val > 0 else 2, [0] * 10)[min(9, abs(val))] if val else 0)
        if val < 0 and not ov:
            menge = -abs(menge)
        if menge:
            bel.append(f"- {'+' if menge > 0 else ''}{menge} Ruf bei {tok(FRAKTION.get(fr, str(fr)))}")
            F.setdefault("ruf", []).append({"fraktion": FRAKTION.get(fr), "menge": menge})
    if bel:
        L.append("# Belohnung")
        L.extend(bel)

    # Questreihe
    reihe = []
    prev = i(q.get("PrevQuestID"))
    if prev > 0 and prev in D["quest"]:
        reihe.append(f"- Vorher abschließen: {q_link(D, prev)}")
        F["vorher"] = q_titel(D, prev)
    elif prev < 0 and -prev in D["quest"]:
        reihe.append(f"- Nur während {q_link(D, -prev)} aktiv ist")
    nach = set()
    for k in (i(q.get("NextQuestID")), i(q["RewardNextQuest"])):
        if k > 0 and k in D["quest"]:
            nach.add(k)
    nach.update(D["nachfolger"].get(qid, ()))
    if nach:
        nach = sorted(nach)[:MAX_LISTE]
        reihe.append("- Danach: " + ", ".join(q_link(D, k) for k in nach))
        F["danach"] = [q_titel(D, k) for k in nach]
    bc = i(q.get("Breadcrumb"))
    if bc and bc in D["quest"]:
        reihe.append(f"- Führt zu: {q_link(D, bc)}")
    if reihe:
        L.append("# Questreihe")
        L.extend(reihe)

    text = de.get("text") or q["QuestDescription"]
    if text:
        L.append("# Beschreibung")
        L.append(seite_text(D, text))
        F["beschreibung"] = re.sub(r"\$[Bb]", " ", text or "")[:700]
    return titel, lvl, 0, "\n".join(L), F


def quest_symbol(q):
    art = i(q["QuestInfoID"])
    if art in (62, 88, 89):
        return "inv_misc_head_dragon_01"
    if art in (81, 85):
        return "inv_misc_key_10"
    if art == 41:
        return "inv_bannerpvp_02"
    flags = i(q["Flags"])
    if flags & 0x1000 or flags & 0x8000:
        return "inv_misc_note_02"
    return "inv_misc_note_01"


# ---------------------------------------------------------------- Effekte und zufällige Zusätze (Waffen/Rüstungen)
# Effekttexte: i18n/deDE/item_zauber_deDE.json (tools/wdb_zaubertexte.py), Zahlen aus der Server-Spell.dbc.
# Zusätze („… des Affen“): item_enchantment_template + dbc/deDE/ItemRandomProperties, ItemRandomSuffix, SpellItemEnchantment.
ZT = None
AUSLOESER = {0: "Benutzen", 1: "Anlegen", 2: "Chance bei Treffer"}


def zauber_daten():
    global ZT
    if ZT is not None:
        return ZT
    ZT = {"text": {}, "spell": {}, "dauer": {}, "radius": {}, "irp": {}, "irs": {}, "ench": {}, "rpp": {}}
    try:
        ZT["text"] = {int(k): v for k, v in json.load(open(os.path.join(I18N, "item_zauber_deDE.json"),
                                                            encoding="utf-8")).items()}
    except (OSError, ValueError):
        print("Hinweis: i18n/deDE/item_zauber_deDE.json fehlt – Effekte ohne Text (tools/wdb_zaubertexte.py)", file=sys.stderr)
    with open(os.path.join(ARGS.dbc, "Spell.dbc"), "rb") as fh:
        data = fh.read()
    _, n, _, size, _ = struct.unpack("<4s4I", data[:20])
    ZT["spell"] = {struct.unpack_from("<I", data, 20 + k * size)[0]: (data, 20 + k * size) for k in range(n)}
    for rec, _s in dbc("SpellDuration")[0]:
        d, ms = struct.unpack_from("<2i", rec)
        ZT["dauer"][d] = ms
    for rec, _s in dbc("SpellRadius")[0]:
        rid, = struct.unpack_from("<I", rec)
        ZT["radius"][rid], = struct.unpack_from("<f", rec, 4)
    for rec, _s in dbc("RandPropPoints")[0]:
        u = struct.unpack_from("<16I", rec)
        ZT["rpp"][u[0]] = {4: u[1:6], 3: u[6:11], 2: u[11:16]}
    try:
        for rec, s in dbc("deDE/ItemRandomProperties")[0]:
            u = struct.unpack_from("<11I", rec)
            ZT["irp"][u[0]] = (s(u[10]), [e for e in u[2:7] if e])
        for rec, s in dbc("deDE/ItemRandomSuffix")[0]:
            u = struct.unpack_from("<29I", rec)
            ZT["irs"][u[0]] = (s(u[4]), [(e, p) for e, p in zip(u[19:24], u[24:29]) if e])
        for rec, s in dbc("deDE/SpellItemEnchantment")[0]:
            u = struct.unpack_from("<18I", rec)
            ZT["ench"][u[0]] = s(u[17])
    except OSError:
        print("Hinweis: dbc/deDE fehlt – keine zufälligen Zusätze (tools/dbc_deDE/gen.py)", file=sys.stderr)
    return ZT


def _sp(sid, feld, typ="i"):
    data, o = zauber_daten()["spell"].get(sid, (None, 0))
    return struct.unpack_from("<" + typ, data, o + feld * 4)[0] if data else None


def _zahl(x):
    return fmt_zahl(round(x, 1)) if abs(x - round(x)) > 1e-6 else str(int(round(x)))


def _dauer_text(ms):
    if ms is None or ms <= 0:
        return None
    for teil, name in ((3600000, "Std."), (60000, "Min."), (1000, "Sek.")):
        if ms >= teil and ms % teil == 0 or teil == 1000:
            return f"{_zahl(ms / teil)} {name}"


def _wert(sid, art, idx):
    """Ein Platzhalter $<art><idx> von Zauber sid → (Zahl, Text) oder None."""
    if _sp(sid, 0) is None:
        return None
    e = max(0, idx - 1)
    bp, die = _sp(sid, 80 + e), _sp(sid, 74 + e)
    lo, hi = bp + (1 if die else 0), bp + max(die, 1 if die else 0)
    if art in "sS":
        return (abs(lo), _zahl(abs(lo)) if abs(hi) == abs(lo) else f"{_zahl(min(abs(lo), abs(hi)))} bis {_zahl(max(abs(lo), abs(hi)))}")
    if art == "m":
        return abs(lo), _zahl(abs(lo))
    if art == "M":
        return abs(hi), _zahl(abs(hi))
    if art == "d":
        ms = zauber_daten()["dauer"].get(_sp(sid, 40))
        t = _dauer_text(ms)
        return (ms / 1000, t) if t else None
    if art == "o":
        ms, amp = zauber_daten()["dauer"].get(_sp(sid, 40)), _sp(sid, 98 + e)
        if not ms or ms <= 0 or not amp:
            return None
        v = abs(lo) * (ms // amp)
        return v, _zahl(v)
    if art == "t":
        amp = _sp(sid, 98 + e)
        return (amp / 1000, _zahl(amp / 1000)) if amp else None
    if art == "h":
        v = _sp(sid, 35)
        return (v, str(v)) if v and v <= 100 else None
    if art == "u":
        v = _sp(sid, 49)
        return (v, str(v)) if v else None
    if art == "n":
        v = _sp(sid, 36)
        return (v, str(v)) if v else None
    if art == "x":
        v = _sp(sid, 104 + e)
        return (v, str(v)) if v else None
    if art == "a":
        v = zauber_daten()["radius"].get(_sp(sid, 92 + e))
        return (v, _zahl(v)) if v else None
    return None


TOKEN = re.compile(r"\$(\d*)([sSmMdotuhnxa])([1-3]?)")


def zauber_text(sid):
    """Deutscher Effekttext mit eingesetzten Zahlen, oder None (fehlt / Platzhalter unbekannt)."""
    roh = zauber_daten()["text"].get(sid)
    if not roh:
        return None
    t = roh.replace("\r", "")

    def token(m, nur_zahl=False):
        w = _wert(int(m.group(1)) if m.group(1) else sid, m.group(2), int(m.group(3) or 1))
        if w is None:
            raise ValueError(m.group(0))
        return repr(float(w[0])) if nur_zahl else w[1]
    try:
        # ${$m2/5*30}: Rechnung mit Platzhaltern
        def rechnung(m):
            ausdruck = TOKEN.sub(lambda x: token(x, True), m.group(1))
            if not re.fullmatch(r"[\d.\s+\-*/()]+", ausdruck):
                raise ValueError(m.group(0))
            return _zahl(abs(eval(ausdruck, {"__builtins__": {}})))  # nur Zahlen und + - * / ( )
        t = re.sub(r"\$\{([^}]*)\}(?:\.\d)?", rechnung, t)
        # $/1000;s1 und $*2;s1: Platzhalter geteilt/mal
        t = re.sub(r"\$([/*])(\d+);(\d*)([sSmMdotuhnxa])([1-3]?)", lambda m: _zahl(
            float(token(re.match(TOKEN, f"${m.group(3)}{m.group(4)}{m.group(5)}"), True)) / int(m.group(2)) if m.group(1) == "/"
            else float(token(re.match(TOKEN, f"${m.group(3)}{m.group(4)}{m.group(5)}"), True)) * int(m.group(2))), t)
        t = TOKEN.sub(token, t)
    except (ValueError, ZeroDivisionError, SyntaxError, TypeError):
        return None
    # $lPunkt:Punkte; nach der letzten Zahl davor („1 Krankheits$leffekt:effekte;“), $gEr:Sie; → erste Form
    while (m := re.search(r"\$[lL]([^:;]*):([^;]*);", t)):
        zahlen = re.findall(r"\d+(?:,\d+)?", t[:m.start()])
        t = t[:m.start()] + (m.group(1) if zahlen and zahlen[-1] == "1" else m.group(2)) + t[m.end():]
    t = re.sub(r"\$[gG]([^:;]*):([^;]*);", r"\1", t)
    if "$" in t:
        return None
    return re.sub(r"\s+", " ", t).strip()


def item_effekte(it):
    """[„Anlegen: Erhöht …“, …] und Anzahl der Effekte ohne lesbaren Text."""
    zeilen, offen = [], 0
    for sid, ausl, cd, kcd in it.get("zauber", []):
        if ausl not in AUSLOESER:
            continue
        text = zauber_text(sid)
        if not text:
            offen += 1
            continue
        if ausl == 0:
            ms = cd if cd > 0 else kcd if kcd > 0 else max(_sp(sid, 29) or 0, _sp(sid, 30) or 0)
            if ms and ms > 0 and (d := _dauer_text(ms)):
                text += f" ({d} Abklingzeit)"
        zeilen.append(f"{AUSLOESER[ausl]}: {text}")
    return zeilen, offen


def _spannen(namen_listen):
    """[["+8 Beweglichkeit", "+8 Ausdauer"], ["+9 Beweglichkeit", "+9 Ausdauer"]] → "+8–9 Beweglichkeit, +8–9 Ausdauer"."""
    teile = []
    for spalte in zip(*namen_listen):
        zahlen = [list(map(int, re.findall(r"\d+", n))) for n in spalte]
        muster = re.sub(r"\d+", "{}", spalte[0])   # gleiche Zahlenzahl reicht: die DBC schreibt mal „Verteidigungwertung“
        if all(len(z) == len(zahlen[0]) for z in zahlen) and (zahlen[0] or len(set(spalte)) == 1):
            werte = [f"{min(z)}–{max(z)}" if min(z) != max(z) else str(z[0]) for z in zip(*zahlen)]
            teile.append(muster.format(*werte))
        else:
            teile.append(" / ".join(dict.fromkeys(spalte)))
    return ", ".join(teile)


RPP_SPALTE = {1: 0, 4: 0, 5: 0, 7: 0, 17: 0, 20: 0, 3: 1, 6: 1, 8: 1, 10: 1, 12: 1, 2: 2, 9: 2, 11: 2, 14: 2, 16: 2, 23: 2,
              13: 3, 21: 3, 22: 3, 15: 4, 25: 4, 26: 4, 28: 4}


def item_zusaetze(D, it):
    """Mögliche zufällige Zusätze: [(Name, Chance %, Werte)], häufigste zuerst – gleiche Namen zusammengefasst (Spannen)."""
    Z = zauber_daten()
    rp, rs = it.get("zufall", (0, 0))
    gruppen = {}
    if rp:
        for e, p in D["zufall"].get(rp, []):
            name, ench = Z["irp"].get(e, ("", []))
            namen = [Z["ench"].get(x, "") for x in ench]
            if not name or not all(namen):
                continue
            g = gruppen.setdefault((name, len(namen)), [name, 0.0, []])
            g[1] += p
            g[2].append(namen)
    elif rs:
        punkte = Z["rpp"].get(it["ilvl"], {}).get(min(4, max(2, it["q"])))
        spalte = RPP_SPALTE.get(it["platz"])
        if not punkte or spalte is None:
            return []
        for e, p in D["zufall"].get(rs, []):
            name, ench = Z["irs"].get(e, ("", []))
            # gerundet wie im Tooltip des Clients (Wowhead: 0,7 → +1); was auf 0 fällt, zeigt der Client gar nicht
            werte = [(x, int(punkte[spalte] * pct / 10000 + 0.5)) for x, pct in ench]
            namen = [Z["ench"].get(x, "").replace("$i", str(w)) for x, w in werte if w > 0]
            if not name or not namen or not all(namen):
                continue
            g = gruppen.setdefault((name, tuple(namen)), [name, 0.0, []])
            g[1] += p
            g[2].append(namen)
    aus = [(name, chance, _spannen(listen)) for name, chance, listen in gruppen.values() if chance > 0]
    return sorted(aus, key=lambda z: -z[1])


# ---------------------------------------------------------------- Item-Seite
def item_kurz(D, Q, iid):
    """Die wichtigsten Quellen eines Items als Fakten (für KI-Tipps und Questziele)."""
    s = Q.get(iid, {})
    out = []
    drops = beste_drops(D, s.get("drop", []))
    if drops[0] == "welt":
        out.append({"weltdrop": True, "gegner": drops[1], "stufen": drops[2]})
    else:
        for es, p in drops[1][:4]:
            orte, _ = npc_orte(D, es)
            out.append({"drop": D["npc"][es[0]]["name"], "stufe": npc_stufe(D["npc"][es[0]]),
                        "chance_prozent": round(p * 100, 1), "orte": orte_fakten(orte[:2])})
    for es, p in nach_namen(objekt_chancen(D, s), lambda e: D["go"][e]["name"], D["spawn_go"])[:3]:
        orte, _ = go_orte(D, es)
        out.append({"objekt": D["go"][es[0]]["name"], "chance_prozent": round(p * 100, 1),
                    "orte": orte_fakten(orte[:2])})
    for npc, _, ec in s.get("haendler", [])[:2]:
        orte, _ = npc_orte(D, [npc])
        out.append({"haendler": D["npc"].get(npc, {}).get("name"), "orte": orte_fakten(orte[:1])})
    return out


def objekt_chancen(D, s):
    out = {}
    for e, p in s.get("objekt", []):
        if e in D["go"]:
            out[e] = max(p, out.get(e, 0))
    return out


def beste_drops(D, drops):
    """Drops zusammenfassen: echte Spawns zuerst, nach Chance. Weit verbreitete Kleinst-Chancen → Weltdrop."""
    gesehen = {}
    for e, p in drops:
        if e in D["npc"]:
            gesehen[e] = max(p, gesehen.get(e, 0))
    if not gesehen:
        return ("liste", [])
    if len(gesehen) >= WELTDROP_AB and max(gesehen.values()) < 0.02:
        lv = [D["npc"][e]["min"] for e in gesehen] + [D["npc"][e]["max"] for e in gesehen]
        return ("welt", len(gesehen), f"{min(lv)}–{max(lv)}", max(gesehen.values()))
    return ("liste", nach_namen(gesehen, lambda e: D["npc"][e]["name"], D["spawn_npc"]))


def nach_namen(chancen, name, spawns):
    """{entry: chance} → [(entries, chance)]: gleichnamige zusammen; mit Spawns zuerst, dann nach Chance."""
    gruppe = {}
    for e, p in chancen.items():
        g = gruppe.setdefault(name(e), [[], 0.0])
        g[0].append(e)
        g[1] = max(g[1], p)
    lst = [(tuple(sorted(es)), p) for es, p in gruppe.values()]
    lst.sort(key=lambda t: (not any(spawns.get(e) for e in t[0]), -t[1]))
    if any(spawns.get(e) for es, _ in lst for e in es):
        lst = [t for t in lst if any(spawns.get(e) for e in t[0])]
    return lst


def item_quellen_zeilen(D, Q, iid, kurz=False):
    """Quellen eines Items als Aufzählung. kurz: weniger Einträge (für Questziele)."""
    s = Q.get(iid, {})
    L = []
    limit = 3 if kurz else MAX_LISTE
    drops = beste_drops(D, s.get("drop", []))
    if drops[0] == "welt":
        L.append(f"- Weltdrop: {drops[1]} Gegner der Stufen {drops[2]} (höchstens {fmt_chance(drops[3])})")
    elif drops[1]:
        for es, p in drops[1][:limit]:
            n = D["npc"][es[0]]
            orte, ges = npc_orte(D, es)
            L.append(f"- Drop: {n_mark(D, es)} ({npc_stufe(n)}) – {fmt_chance(p)} – "
                     f"{orte_text(orte[:2], ges)}")
        if len(drops[1]) > limit:
            L.append(f"- und {len(drops[1]) - limit} weitere Gegner")
    objekte = nach_namen(objekt_chancen(D, s), lambda e: D["go"][e]["name"], D["spawn_go"])
    if objekte:
        for es, p in objekte[:limit]:
            orte, ges = go_orte(D, es)
            L.append(f"- In {{o:{tok(D['go'][es[0]]['name'])}}} – {fmt_chance(p)} – {orte_text(orte[:2], ges)}")
        if len(objekte) > limit:
            L.append(f"- und {len(objekte) - limit} weitere Objekte")
    for art, titel in (("kuerschnern", "Kürschnern"), ("taschendieb", "Taschendiebstahl")):
        lst = sorted({e: p for e, p in s.get(art, []) if e in D["npc"]}.items(), key=lambda t: -t[1])
        if lst:
            namen = ", ".join(f"{n_mark(D, e)} ({fmt_chance(p)})" for e, p in lst[:limit])
            mehr = f" und {len(lst) - limit} weitere" if len(lst) > limit else ""
            L.append(f"- {titel}: {namen}{mehr}")
    if s.get("behaelter"):
        lst = sorted(s["behaelter"], key=lambda t: -t[1])[:limit]
        L.append("- Steckt in: " + ", ".join(f"{i_link(D, c)} ({fmt_chance(p)})" for c, p in lst if c in D["item"]))
    if s.get("angeln"):
        lst = sorted(s["angeln"], key=lambda t: -t[1])[:limit]
        L.append("- Angeln: " + ", ".join(f"{tok(GEBIET.get(a, str(a)))} ({fmt_chance(p)})" for a, p in lst))
    if s.get("haendler"):
        haendler = {}
        for npc, mc, ec in s["haendler"]:
            if npc in D["npc"] and npc not in haendler:
                haendler[npc] = (mc, ec)
        kauf = D["item"].get(iid, {}).get("kauf", 0)
        for npc, (mc, ec) in list(haendler.items())[:limit]:
            orte, ges = npc_orte(D, [npc])
            preis = "Sonderwährung" if ec else (fmt_geld(kauf) if kauf else "")
            extra = ", begrenzter Vorrat" if mc else ""
            L.append(f"- Händler: {n_mark(D, npc)} – {orte_text(orte[:1], ges)}"
                     + (f" – {preis}{extra}" if preis or extra else ""))
        if len(haendler) > limit:
            L.append(f"- und {len(haendler) - limit} weitere Händler")
    if s.get("belohnung"):
        lst = sorted(set(s["belohnung"]))
        mehr = f" und {len(lst) - limit} weitere" if len(lst) > limit else ""
        L.append("- Questbelohnung: " + ", ".join(q_link(D, k) for k in lst[:limit]) + mehr)
    if not L:
        L.append("- Keine Quelle in der Datenbank (evtl. hergestellt, Ereignis oder nicht erhältlich)")
    return L


def quellen_karte(D, Q, iid, limit, art_drop="drop", titel_drop="Beute von"):
    """Fundorte der wichtigsten Quellen eines Items als Kartenpunkte (Gegner, Objekte, Händler)."""
    s = Q.get(iid, {})
    drops = beste_drops(D, s.get("drop", []))
    if drops[0] != "welt":
        for es, _ in drops[1][:limit]:
            for e in es:
                karte_punkte(art_drop, titel_drop, D["spawn_npc"].get(e, ()), npc_name(D, e), haupt_npc(D, es))
    for es, _ in nach_namen(objekt_chancen(D, s), lambda e: D["go"][e]["name"], D["spawn_go"])[:limit]:
        for e in es:
            karte_punkte("objekt" if art_drop == "drop" else art_drop, "Objekte" if art_drop == "drop" else titel_drop,
                         D["spawn_go"].get(e, ()), tok(D["go"][e]["name"]))
    if art_drop == "drop":
        for npc, _, _ in s.get("haendler", [])[:limit]:
            if npc in D["npc"]:
                karte_punkte("haendler", "Händler", D["spawn_npc"].get(npc, ())[:5], npc_name(D, npc), npc)


def item_seite(D, Q, iid):
    it = D["item"][iid]
    L = ["# Überblick"]
    F = {"art": "item", "id": iid, "titel": it["name"], "qualitaet": QUALITAET[min(7, it["q"])]}
    typ = ITEM_KLASSE.get(it["klasse"], "Gegenstand")
    if it["klasse"] == 2:
        typ = WAFFE.get(it["unter"], "Waffe")
    elif it["klasse"] == 4 and it["unter"] in RUESTUNG:
        typ = RUESTUNG[it["unter"]]
    platz = PLATZ.get(it["platz"])
    F["typ"] = typ + (f" ({platz})" if platz and platz != typ else "")
    L.append(f"- {i_link(D, iid)} – {QUALITAET[min(7, it['q'])]}, {F['typ']}")
    zeile = []
    if it["ilvl"] and it["klasse"] in (2, 4):
        zeile.append(f"Gegenstandsstufe {it['ilvl']}")
    if it["req"]:
        zeile.append(f"benötigt Stufe {it['req']}")
        F["benoetigt_stufe"] = it["req"]
    if it["verkauf"]:
        zeile.append(f"Verkaufspreis {fmt_geld(it['verkauf'])}")
    if zeile:
        L.append("- " + ", ".join(zeile))
    L.append("- Werte: Maus über den Link halten")
    s = Q.get(iid, {})
    if it["startquest"] and it["startquest"] in D["quest"]:
        L.append(f"- Beginnt die Quest {q_link(D, it['startquest'])}")
        F["startet_quest"] = q_titel(D, it["startquest"])
    if it["klasse"] in (2, 4):
        effekte, offen = item_effekte(it)
        if effekte or offen:   # nur Website (Kasten „Werte“); im Spiel steht das im Tooltip
            LINKS["werte"] = {"effekte": effekte, "offen": offen}
            F["effekte"] = effekte
        zusaetze = item_zusaetze(D, it)
        if zusaetze:   # im Spiel zeigt der Tooltip nur „<Zufällige Verzauberung>“
            L.append("# Mögliche Zusätze")
            L.append("- Die Zusatzwerte werden beim Fund ausgewürfelt:")
            for name, chance, werte in zusaetze[:MAX_ZUSAETZE]:
                L.append(f"  - … {name} ({fmt_zahl(round(chance, 1))} %): {werte}")
            if len(zusaetze) > MAX_ZUSAETZE:
                L.append(f"  - und {len(zusaetze) - MAX_ZUSAETZE} seltenere")
            F["zusaetze"] = [f"… {z[0]}: {z[2]}" for z in zusaetze[:5]]
    L.append("# Woher?")
    quellen_karte(D, Q, iid, MAX_LISTE)
    quellen = item_quellen_zeilen(D, Q, iid)
    if iid in D.get("shop", ()):
        quellen = [z for z in quellen if not z.startswith("- Keine Quelle")] + ["- Im Shop der Website für Ruhmespunkte (/shop/)"]
    L.extend(quellen)
    F["quellen"] = item_kurz(D, Q, iid)
    if s.get("benoetigt"):
        lst = sorted(set(s["benoetigt"]))
        L.append("# Gebraucht für")
        L.extend(f"- {q_link(D, k)}" for k in lst[:MAX_LISTE])
        if len(lst) > MAX_LISTE:
            L.append(f"- und {len(lst) - MAX_LISTE} weitere Quests")
        F["gebraucht_fuer"] = [q_titel(D, k) for k in lst[:MAX_LISTE]]
    if s.get("bekommt"):
        F["mitgegeben_von"] = [q_titel(D, k) for k in s["bekommt"][:3]]
    L += wiki_abschnitt(f"i:{iid}", "Wissenswertes")
    return it["name"], it["req"], it["q"], "\n".join(L), F


# ---------------------------------------------------------------- NPC- und Gebietsseiten (nur Website)
ROLLEN = ((0x2, "Questgeber"), (0x80, "Händler"), (0x10, "Lehrer"), (0x2000, "Flugmeister"), (0x10000, "Gastwirt"),
          (0x20000, "Bankier"), (0x200000, "Auktionator"), (0x400000, "Stallmeister"), (0x1000, "Reparaturen"),
          (0x80000, "Wappenrock- und Gildenmeister"), (0x100000, "Kampfmeister"))
NPC_MUELL = re.compile(r"trigger|bunny|\bdummy\b|\(dnd\)|\[|invisible|credit|\bnpc\b|\bspell\b|\bvisual\b", re.I)
MAX_NPC_LISTE = 15


def npc_ok(D, e):
    n = D["npc"].get(e)
    if not n or not n["name"] or MUELL.match(n["name"]) or NPC_MUELL.search(n["name"]) or n["fx"] & 0x80:
        return False
    return True


def npc_index(D, Q):
    """Rückwärts-Indizes: NPC → Quests (Annahme, Abgabe, Ziel), verkaufte Items; Gebiet → Quests."""
    R = {"start": defaultdict(set), "ende": defaultdict(set), "ziel": defaultdict(set), "verkauft": defaultdict(dict),
         "gebiet_quests": defaultdict(set)}
    for qid, npcs in D["start_npc"].items():
        for e in npcs:
            R["start"][e].add(qid)
    for qid, npcs in D["ende_npc"].items():
        for e in npcs:
            R["ende"][e].add(qid)
    for qid, q in D["quest"].items():
        if not quest_ok(D, qid):
            continue
        sort = i(q["QuestSortID"])
        if sort > 0:
            R["gebiet_quests"][sort].add(qid)
        for n in range(1, 5):
            e = i(q[f"RequiredNpcOrGo{n}"])
            if e > 0:
                for g in kreditgeber(D, e):
                    R["ziel"][g].add(qid)
    for item, rows in D["vendor"].items():
        if item in D["item"]:
            for npc, mc, ec in rows:
                R["verkauft"][npc].setdefault(item, ec)
    return R


def q_liste(D, qids):
    return sorted(qids, key=lambda k: (max(0, i(D["quest"][k]["QuestLevel"])), q_titel(D, k)))


# Symbol einer Gegnerseite: Jägertier-Familie → Modellordner (Spinne, Elementar, Drache …) → bei Humanoiden Volk und
# Geschlecht des Modells → Kreaturtyp. Alle Namen gegen /zam/images/wow/icons/ geprüft (16.11.2026).
MODELL_SYMBOL = (
    ("spider tarantula giantspider minespider crawler nerubianspiderling", "ability_hunter_pet_spider"),
    ("cryptfiend cryptlord nerubian", "achievement_boss_anubarak"),
    ("wolf worg", "ability_hunter_pet_wolf"), ("tiger lion sabre druidcat panther lynx", "ability_hunter_pet_cat"),
    ("bear", "ability_hunter_pet_bear"), ("boar", "ability_hunter_pet_boar"),
    ("crocodile crocolisk threshadon diemetradon", "ability_hunter_pet_crocolisk"),
    ("carrionbird vulture", "ability_hunter_pet_vulture"), ("crab", "ability_hunter_pet_crab"),
    ("gorilla", "ability_hunter_pet_gorilla"), ("raptor", "ability_hunter_pet_raptor"),
    ("mechastrider", "inv_misc_gear_01"), ("tallstrider", "ability_hunter_pet_tallstrider"),
    ("scorpion scorpid", "ability_hunter_pet_scorpid"), ("turtle", "ability_hunter_pet_turtle"),
    ("felbat", "ability_hunter_pet_bat"), ("dragonhawk", "ability_hunter_pet_dragonhawk"),
    ("hyena", "ability_hunter_pet_hyena"), ("owl eagle parrot hawk", "ability_hunter_pet_owl"),
    ("windserpent", "ability_hunter_pet_windserpent"), ("ravager", "ability_hunter_pet_ravager"),
    ("warpstalker", "ability_hunter_pet_warpstalker"), ("sporebat", "ability_hunter_pet_sporebat"),
    ("netherray", "ability_hunter_pet_netherray"), ("serpent snake", "spell_nature_guardianward"),
    ("moth", "ability_hunter_pet_moth"), ("chimera", "ability_hunter_pet_chimera"),
    ("devilsaur trex", "ability_hunter_pet_devilsaur"), ("silithid quiraj", "ability_hunter_pet_silithid"),
    ("worm jormungar", "ability_hunter_pet_worm"), ("rhino", "ability_hunter_pet_rhino"),
    ("wasp", "ability_hunter_pet_wasp"), ("corehound", "ability_hunter_pet_corehound"),
    ("kodo", "ability_mount_kodo_01"), ("gryphon", "ability_mount_gryphon_01"), ("wyvern", "ability_mount_wyvern_01"),
    ("horse", "ability_mount_ridinghorse"), ("ram", "ability_mount_mountainram"), ("elekk", "ability_mount_ridingelekk"),
    ("mammoth", "ability_mount_mammoth_brown"), ("rabbit", "spell_magic_polymorphrabbit"),
    ("bat", "ability_hunter_pet_bat"),
    ("murloc", "inv_misc_head_murloc_01"), ("kobold", "inv_misc_head_kobold_01"), ("gnoll", "inv_misc_head_gnoll_01"),
    ("quillboar", "inv_misc_head_quillboar_01"), ("centaur", "inv_misc_head_centaur_01"),
    ("ogre", "achievement_reputation_ogre"), ("goblin", "achievement_goblinhead"),
    ("broken", "achievement_character_draenei_male"), ("felorc", "achievement_character_orc_male"),
    ("irondwarf earthendwarf", "achievement_character_dwarf_male"), ("humanfemale", "achievement_character_human_female"),
    ("humanmale", "achievement_character_human_male"), ("taunka", "achievement_character_tauren_male"),
    ("tuskarr", "achievement_reputation_tuskarr"), ("wolvar", "achievement_reputation_wolvar"),
    ("naga", "achievement_boss_ladyvashj"), ("vrykul", "achievement_dungeon_utgardekeep"),
    ("etherial", "achievement_boss_nexus_prince_shaffar"), ("furbolg", "achievement_reputation_timbermaw"),
    ("arakkoa", "achievement_boss_talonkingikiss"), ("troll", "inv_misc_head_troll_01"),
    ("protodragon dragon drake whelp", "inv_misc_head_dragon_01"),
    ("infernal", "spell_shadow_summoninfernal"), ("imp", "spell_shadow_summonimp"),
    ("felhound felhunter darkhound", "spell_shadow_summonfelhunter"), ("succubus", "spell_shadow_summonsuccubus"),
    ("voidwalker voidlord voidterror", "spell_shadow_summonvoidwalker"),
    ("felguard wrathguard moarg doomguard pitlord", "spell_shadow_summonfelguard"),
    ("waterelemental revenantwater", "spell_frost_summonwaterelemental"),
    ("fireelemental revenantfire", "spell_fire_elemental_totem"),
    ("airelemental revenantair", "spell_nature_cyclone"),
    ("elementalearth revenantearth golemstone", "spell_nature_earthelemental_totem"),
    ("ent ancient", "ability_druid_forceofnature"), ("lasher bogbeast fungal", "spell_nature_stranglevines"),
    ("slime ooze", "inv_misc_slime_01"),
    ("skeleton", "inv_misc_bone_humanskull_01"), ("ghoul zombie", "spell_shadow_raisedead"),
    ("fleshgolem abomination bonegolem fleshgiant", "spell_shadow_animatedead"),
    ("ghost banshee shade wraith geist wight", "spell_shadow_ghostkey"),
    ("lich", "achievement_boss_amnennar_the_coldbringer"),
    ("giant", "spell_nature_earthquake"), ("golem clockwork gnomespidertank tank", "inv_misc_gear_01"),
)
TYP_SYMBOL = {1: "ability_hunter_beasttaming", 2: "inv_misc_head_dragon_01", 3: "spell_shadow_summonfelguard",
              4: "spell_fire_elemental_totem", 5: "spell_nature_earthquake", 6: "spell_shadow_raisedead",
              7: "inv_misc_head_human_01", 8: "spell_magic_polymorphchicken", 9: "inv_misc_gear_01",
              11: "spell_nature_stoneskintotem"}
VOLK_SYMBOL = {1: "human", 2: "orc", 3: "dwarf", 4: "nightelf", 5: "undead", 6: "tauren", 7: "gnome", 8: "troll",
               10: "bloodelf", 11: "draenei"}
_MODELLE = None


def modelle():
    """displayid → (Modellordner klein, Volk, Geschlecht) aus CreatureDisplayInfo/-Extra und CreatureModelData."""
    global _MODELLE
    if _MODELLE is None:
        pfad = {}
        rows, _ = dbc("CreatureModelData")
        for rec, s in rows:
            mid, _, p = struct.unpack_from("<3I", rec)
            teile = s(p).replace("/", "\\").split("\\")
            pfad[mid] = teile[1].lower() if len(teile) > 2 else ""
        extra = {}
        rows, _ = dbc("CreatureDisplayInfoExtra")
        for rec, s in rows:
            xid, volk, sex = struct.unpack_from("<3I", rec)
            extra[xid] = (volk, sex)
        _MODELLE = {}
        rows, _ = dbc("CreatureDisplayInfo")
        for rec, s in rows:
            did, mid, _, xid = struct.unpack_from("<4I", rec)
            volk, sex = extra.get(xid, (0, 0))
            _MODELLE[did] = (pfad.get(mid, ""), volk, sex)
    return _MODELLE


_NAMENS_SYMBOLE = None
NAMENS_FAMILIEN = ("achievement_boss_", "achievement_leader_", "inv_pet_", "ability_hunter_pet_", "ability_mount_",
                   "achievement_reputation_", "inv_misc_head_", "achievement_character_")


def namens_symbole():
    """Wowhead-Symbole, die genau nach einer Kreatur heißen (achievement_boss_onyxia, inv_pet_cockroach …):
    englischer Name ohne Sonderzeichen → Symbol. Liste aus data/wowhead/icons.json (tools/wowhead_holen.py --icons);
    fehlt die Datei, gibt es diesen Schritt nicht."""
    global _NAMENS_SYMBOLE
    if _NAMENS_SYMBOLE is None:
        _NAMENS_SYMBOLE = {}
        try:
            with open(os.path.join(DATEN, "wowhead", "icons.json"), encoding="utf-8") as fh:
                namen = json.load(fh)
        except (OSError, ValueError):
            namen = {}
        for name in sorted(namen):
            for pre in NAMENS_FAMILIEN:
                if name.startswith(pre):
                    _NAMENS_SYMBOLE.setdefault(re.sub(r"[^a-z0-9]", "", name[len(pre):]), name)
    return _NAMENS_SYMBOLE


def npc_symbol(D, e):
    n = D["npc"][e]
    schluessel = re.sub(r"[^a-z0-9]", "", (n.get("en") or "").lower())
    if len(schluessel) >= 4 and schluessel in namens_symbole():
        return namens_symbole()[schluessel]
    fam = FAMILIE_SYMBOL.get(n["familie"])
    if fam:
        return fam
    ordner, volk, sex = modelle().get(n["modell"], ("", 0, 0))
    if volk in VOLK_SYMBOL:
        return f"achievement_character_{VOLK_SYMBOL[volk]}_{'female' if sex == 1 else 'male'}"
    if ordner:
        for woerter, sym in MODELL_SYMBOL:
            if any(ordner.startswith(w) or (len(w) >= 5 and w in ordner) for w in woerter.split()):
                return sym
    return TYP_SYMBOL.get(n["typ"], "inv_misc_questionmark")


def npc_seite(D, R, e):
    n = D["npc"][e]
    L = ["# Überblick"]
    sub = f" <{tok(n['sub'])}>" if n.get("sub") else ""
    L.append(f"- {tok(n['name'])}{sub} – {npc_stufe(n)}")
    rollen = [t for bit, t in ROLLEN if n["npcflag"] & bit]
    if rollen:
        L.append("- " + ", ".join(rollen))
    lo = npc_lore().get(str(e), {})
    if lo.get("text"):
        L += ["# Hintergrund", tok(lo["text"]),
              "> Frei übertragen aus dem Warcraft Wiki (englisch), Lizenz CC BY-SA 3.0" if lo.get("quelle") == "wiki"
              else "> Almanach-Notiz – aus Spieldaten zusammengestellt, keine überlieferte Geschichte"]
        if lo.get("wiki"):
            LINKS["wiki"] = lo["wiki"]
    L += wiki_abschnitt(f"n:{e}", "Taktik", "Taktik frei übertragen")
    zit = []
    for z in lo.get("zitate", ()):
        t = tok(z["text"])
        if z["art"] == "quest":
            if quest_ok(D, z["q"]):
                zit.append(f"Aus {q_link(D, z['q'])}: „{t}“")
        elif z["art"] == "emote":
            zit.append(t)
        elif z["art"] == "gespräch":
            zit.append(f"Beim Ansprechen: „{t}“")
        else:
            zit.append(f"{z['art'].capitalize()}: „{t}“")
    if zit:
        L.append("# Stimmen aus der Welt")
        L.extend(f"- {z}" for z in zit[:8])
    orte, ges = gruppieren(D["spawn_npc"].get(e, ()), max_orte=8)
    karte_punkte("spawn", "Fundorte", D["spawn_npc"].get(e, ()))
    L.append("# Fundorte")
    if orte:
        for h in orte:
            orte_merken([h])
            wo = tok(h["zone"]) + (f" {{c:{fmt_zahl(h['x'])} / {fmt_zahl(h['y'])}}}" if h["x"] is not None else "")
            if h.get("teil") and h["teil"] != h["zone"]:
                wo += f" ({tok(h['teil'])})"
            L.append(f"- {wo}" + (f" – {h['n']}×" if h["n"] > 1 else ""))
        if ges > len(orte):
            L.append(f"- und {ges - len(orte)} weitere Orte")
    else:
        L.append("- Steht nicht fest in der Welt (wird beschworen, erscheint bei Ereignissen oder Skripten)")
    for titel, art in (("Gibt Quests", "start"), ("Nimmt Quests an", "ende"), ("Questziel in", "ziel")):
        qs = [k for k in R[art].get(e, ()) if quest_ok(D, k)]
        if qs:
            L.append(f"# {titel}")
            lst = q_liste(D, qs)
            L.extend(f"- {q_link(D, k)}" for k in lst[:MAX_LISTE * 2])
            if len(lst) > MAX_LISTE * 2:
                L.append(f"- und {len(lst) - MAX_LISTE * 2} weitere Quests")
    if n["loot"]:
        beute = [(it, p) for it, p in tabelle_aufloesen(D, "creature", n["loot"]).items()
                 if it in D["item"] and not MUELL.match(D["item"][it]["name"] or "")]
        beute.sort(key=lambda t: (-t[1], -D["item"][t[0]]["q"]))
        if beute:
            L.append("# Beute")
            L.extend(f"- {i_link(D, it)} – {fmt_chance(p)}" for it, p in beute[:MAX_NPC_LISTE])
            if len(beute) > MAX_NPC_LISTE:
                L.append(f"- und {len(beute) - MAX_NPC_LISTE} weitere, seltenere Funde")
    for art, titel in (("skin", "Kürschnern"), ("pp", "Taschendiebstahl")):
        tab = "skinning" if art == "skin" else "pickpocketing"
        if n[art]:
            lst = sorted(((it, p) for it, p in tabelle_aufloesen(D, tab, n[art]).items() if it in D["item"]),
                         key=lambda t: -t[1])
            if lst:
                L.append(f"- {titel}: " + ", ".join(f"{i_link(D, it)} ({fmt_chance(p)})" for it, p in lst[:6]))
    ware = R["verkauft"].get(e)
    if ware:
        L.append("# Verkauft")
        lst = sorted(ware, key=lambda it: (D["item"][it]["klasse"], -D["item"][it]["q"], D["item"][it]["name"]))
        for it in lst[:MAX_LISTE * 3]:
            kauf = D["item"][it]["kauf"]
            preis = "Sonderwährung" if ware[it] else (fmt_geld(kauf) if kauf else "")
            L.append(f"- {i_link(D, it)}" + (f" – {preis}" if preis else ""))
        if len(lst) > MAX_LISTE * 3:
            L.append(f"- und {len(lst) - MAX_LISTE * 3} weitere Waren")
    return n["name"], n["max"], n["rang"], "\n".join(L)


# ---------------------------------------------------------------- Wiki-Nachschub (tools/wdb_wiki.py → data/wdb-wiki/wiki.json)
_WIKI = None
W = "acore_world."   # wie in laden()

# ---------------------------------------------------------------- Epoche je Seite (0 Classic, 1 TBC, 2 WotLK)
# Die Website zeigt nur Seiten bis zur Epoche der aktuellen Phase (wissen.php guc_wdb_epoche, Spalte erw).
KARTE_ERW, GEBIET_KARTE = {}, {}
KARTE_ERW_FEST = {533}   # Naxxramas: in der Classic-Phase der 40er-Schlachtzug


def erw_stufe(lvl):
    return 2 if lvl > 70 else 1 if lvl > 60 else 0


def erw_npc(D, e, cache={}):
    if e not in cache:
        sp = D["spawn_npc"].get(e)
        n = D["npc"].get(e)
        # ohne festen Fundort (beschworene Bosse): Stufe – Classic-Bosse haben 63, TBC-Bosse 73
        cache[e] = (min(KARTE_ERW.get(m, 0) for m, _, _ in sp) if sp
                    else (2 if n["min"] > 73 else 1 if n["min"] > 63 else 0) if n else 0)
    return cache[e]


def erw_npc_stufe(D, e):
    n = D["npc"].get(e)
    return (2 if n["min"] > 73 else 1 if n["min"] > 63 else 0) if n else 0


def erw_go(D, e):
    sp = D["spawn_go"].get(e)
    return min(KARTE_ERW.get(m, 0) for m, _, _ in sp) if sp else 0


def erw_quest(D, qid, cache={}):
    if qid not in cache:
        q = D["quest"].get(qid)
        if not q:
            return 0
        e = erw_stufe(max(i(q.get("MinLevel")), i(q.get("QuestLevel"))))
        zone = i(q.get("QuestSortID"))
        if zone > 0:
            e = max(e, KARTE_ERW.get(GEBIET_KARTE.get(zone, 0), 0))
        cache[qid] = e
    return cache[qid]


def erw_item(D, Q, iid):
    it = D["item"][iid]
    e = erw_stufe(it["req"])
    s = Q.get(iid, {})
    # Beute/Questbelohnung/Angeln zählen vor der Stufe (Razzashiraptor: Mandokir, aber RequiredLevel 70 in der DB);
    # nur Händler: Stufe zählt mit (PvP-Händler in Sturmwind verkaufen auch Stufe-80-Ausrüstung)
    beute = []
    for art in ("drop", "kuerschnern", "taschendieb"):   # Ort und Stufe des Gegners (Stufe-80-Wachen in Sturmwind)
        beute += [max(erw_npc(D, x[0]), erw_npc_stufe(D, x[0])) for x in s.get(art, ())]
    beute += [erw_go(D, x[0]) for x in s.get("objekt", ())]
    beute += [erw_quest(D, q) for q in list(s.get("belohnung", ())) + list(s.get("bekommt", ()))]
    beute += [KARTE_ERW.get(GEBIET_KARTE.get(a, 0), 0) for a, _ in s.get("angeln", ())]
    if beute:   # Stufe zählt mit – außer bei Reittieren (Razzashiraptor/Qiraji-Kristall: RequiredLevel 70 in der DB)
        return min(beute) if (it["klasse"], it["unter"]) == (15, 5) else max(e, min(beute))
    haendler = [erw_npc(D, x[0]) for x in s.get("haendler", ())]
    if haendler:
        return max(e, min(haendler))
    # ohne bekannte Quelle (Hergestelltes, Edelsteine …): Gegenstandsstufe über Naxxramas oder Nummernbereich
    # (Naxxramas-40 endet bei ~23660; TBC-Gegenstände ab ~23700, WotLK ab ~35000)
    return max(e, 2 if iid >= 35000 else 1 if iid >= 23700 or it["ilvl"] > 92 else 0)


def erw_seite(D, Q, typ, id_, qual=0, w=None):
    if typ == "i":
        return erw_item(D, Q, id_)
    if typ == "q":
        return erw_quest(D, id_)
    if typ == "n":
        return erw_npc(D, id_)
    if typ == "g":
        return KARTE_ERW.get(GEBIET_KARTE.get(id_, 0), 0)
    if typ == "m":
        return KARTE_ERW.get(id_, 0)
    if typ == "f":
        return qual
    if typ == "r":
        qs = [q for lst in (w or {}).get("quests", {}).values() for q in lst]
        return min((erw_quest(D, q) for q in qs), default=0)
    return 0
# ---------------------------------------------------------------- Phase je Seite (Spalte ab, 21.11.2026)
# Index in BRACKETS (wie GUC_ERW_BRACKETS in features/erweiterung.php): ab welchem Kapitel es die Seite im Spiel gibt.
# Instanzen und Quests aus mod-progression-system (tools/wdb_phasen.py → wdb_phasen_daten.py), sonst über die Stufe
# (Höchststufe der Phase) und nie früher als das Zeitalter (erw). Die Website kündigt spätere Seiten an statt sie zu zeigen.
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))   # auch mit python3 -I (ohne Skriptordner im Pfad)
from wdb_phasen_daten import PHASE_KARTE, PHASE_QUEST
BRACKETS = ["0", "1_19", "20_29", "30_39", "40_49", "50_59_1", "50_59_2", "60_1_1", "60_1_2", "60_2_1", "60_2_2", "60_3_1",
            "60_3_2", "60_3_3", "61_64", "65_69", "70_1_1", "70_1_2", "70_2_1", "70_2_2", "70_2_3", "70_3_1", "70_3_2", "70_4_1",
            "70_4_2", "70_5", "70_6_1", "70_6_2", "70_6_3", "71_74", "75_79", "80_1_1", "80_1_2", "80_1_3", "80_2", "80_3",
            "80_4_1", "80_4_2"]
AB_IDX = {b: n for n, b in enumerate(BRACKETS)}
ERW_AB = {0: 0, 1: AB_IDX["61_64"], 2: AB_IDX["71_74"]}   # erste Phase eines Zeitalters


def _cap(b):
    t = b.split("_")
    return int(t[0]) if t[0] in ("60", "70", "80") else int(t[1]) if len(t) > 1 else 0


AB_CAPS = [(_cap(b), n) for n, b in enumerate(BRACKETS) if n]


def ab_stufe(lvl):
    """erste Phase, deren Höchststufe lvl erreicht (Stufe 0/1 → 0)."""
    if lvl <= 1:
        return 0
    for cap, n in AB_CAPS:
        if cap >= lvl:
            return n
    return len(BRACKETS) - 1


def ab_karte(m):
    return AB_IDX[PHASE_KARTE[m]] if m in PHASE_KARTE else ERW_AB.get(KARTE_ERW.get(m, 0), 0)


def ab_npc(D, e, cache={}):
    if e not in cache:
        sp = D["spawn_npc"].get(e)
        cache[e] = min(ab_karte(m) for m, _, _ in sp) if sp else ERW_AB[erw_npc_stufe(D, e)]
    return cache[e]


def ab_go(D, e):
    sp = D["spawn_go"].get(e)
    return min(ab_karte(m) for m, _, _ in sp) if sp else 0


def ab_quest(D, qid, cache={}):
    if qid not in cache:
        q = D["quest"].get(qid)
        if not q:
            return 0
        a = ab_stufe(max(i(q.get("MinLevel")), i(q.get("QuestLevel"))))
        zone = i(q.get("QuestSortID"))
        if zone > 0:
            a = max(a, ab_karte(GEBIET_KARTE.get(zone, 0)))
        if qid in PHASE_QUEST:
            a = max(a, AB_IDX[PHASE_QUEST[qid]])
        cache[qid] = a
    return cache[qid]


def ab_item(D, Q, iid):
    it = D["item"][iid]
    a = ab_stufe(it["req"])
    s = Q.get(iid, {})
    beute = []
    for art in ("drop", "kuerschnern", "taschendieb"):
        beute += [ab_npc(D, x[0]) for x in s.get(art, ())]
    beute += [ab_go(D, x[0]) for x in s.get("objekt", ())]
    beute += [ab_quest(D, q) for q in list(s.get("belohnung", ())) + list(s.get("bekommt", ()))]
    beute += [ab_karte(GEBIET_KARTE.get(a_, 0)) for a_, _ in s.get("angeln", ())]
    if beute:   # wie erw_item: Reittiere ohne Stufe (Razzashiraptor)
        return min(beute) if (it["klasse"], it["unter"]) == (15, 5) else max(a, min(beute))
    haendler = [ab_npc(D, x[0]) for x in s.get("haendler", ())]
    return max(a, min(haendler)) if haendler else a


def ab_seite(D, Q, typ, id_, qual=0, w=None):
    if typ == "i":
        a = ab_item(D, Q, id_)
    elif typ == "q":
        a = ab_quest(D, id_)
    elif typ == "n":
        a = ab_npc(D, id_)
    elif typ == "g":
        a = ab_karte(GEBIET_KARTE.get(id_, 0))
    elif typ == "m":
        a = ab_karte(id_)
    elif typ == "f":
        a = ERW_AB.get(qual, 0)
    elif typ == "r":
        qs = [q for lst in (w or {}).get("quests", {}).values() for q in lst]
        a = min((ab_quest(D, q) for q in qs), default=0)
    else:
        a = 0
    return max(a, ERW_AB.get(ERW.get((typ, id_), 0), 0))


AB = {}
FRAKTION_ELTERN = {}
# Überschriften der Ruf-Liste (keine eigene Fraktion): Allianz, Horde, Classic, TBC, WotLK, Shattrath, Sholazar …
FRAKTION_KOPF = {67, 469, 891, 892, 948, 949, 980, 1097, 1117, 1118, 169, 936}


def fraktion_erweiterung(fid):
    """0 = Azeroth (Classic), 1 = Burning Crusade, 2 = Wrath of the Lich King – über die Elternkette in Faction.dbc."""
    seen = set()
    while fid and fid not in seen:
        seen.add(fid)
        if fid == 980:
            return 1
        if fid == 1097:
            return 2
        fid = FRAKTION_ELTERN.get(fid, 0)
    return 0
ERW = {}
TESTQUEST = re.compile(r"DESTROY|\(\d+\)\s*aa\b|\bTEST\b|deprecated|\[PH\]|Pattymack", re.I)
RUF_STUFE = {0: "Hasserfüllt", 1: "Feindselig", 2: "Unfreundlich", 3: "Neutral", 4: "Freundlich", 5: "Wohlwollend",
             6: "Respektvoll", 7: "Ehrfürchtig"}
WIKI_SYMBOL = {"f": "achievement_reputation_08", "r": "inv_misc_book_09", "e": "inv_misc_gift_01"}
FEST_SYMBOL = {327: "achievement_worldevent_lunar", 341: "inv_summerfest_symbol_high", 324: "achievement_halloween_witch_01",
               141: "achievement_worldevent_littlehelper", 201: "achievement_worldevent_childrensweek"}


def wiki_nachschub():
    global _WIKI
    if _WIKI is None:
        try:
            with open(os.path.join(DATEN, "wdb-wiki", "wiki.json"), encoding="utf-8") as fh:
                _WIKI = json.load(fh)
        except (OSError, ValueError):
            _WIKI = {}
        _WIKI.setdefault("seiten", {})
        _WIKI.setdefault("feiertage", {})
    return _WIKI


def wiki_abschnitt(key, titel, wie="Frei übertragen"):
    """Abschnitt aus dem Wiki-Nachschub: Überschrift, Text (Absätze/Punkte), Quellzeile mit Lizenz."""
    w = wiki_nachschub()["seiten"].get(key)
    if not w or not w.get("text"):
        return []
    LINKS.setdefault("wiki", w["wiki"])
    seite = "" if LINKS["wiki"] == w["wiki"] else f", Seite „{tok(w['titel_en'])}“"
    text = tok(w["text"])
    selbst = key.split(":")
    for de, art in sorted(w.get("namen", ()), key=lambda x: -len(x[0])):
        ziel = wiki_ziel(de, art, selbst)
        if not ziel:
            continue
        rx = re.compile(r"(?<![\w{:])" + re.escape(tok(de)) + r"(?![\w}])")
        m = rx.search(text)
        if not m or "{" in text[max(0, text.rfind("{", 0, m.start())):m.start()].split("}")[-1]:
            continue   # nicht gefunden oder schon innerhalb einer Marke
        text = text[:m.start()] + ziel + text[m.end():]
    return ([f"# {titel}"] + text.split("\n") +
            [f"> {wie} aus dem Warcraft Wiki (englisch{seite}, Stand Patch 3.3.5), Lizenz CC BY-SA 3.0"])


_NAMEN_INDEX = None


def wiki_ziel(de, art, selbst=("", "0")):
    """Deutscher Name aus dem Wiki-Text → Almanach-Marke (nur Gegner mit Seite, Gegenstände, Quests)."""
    global _NAMEN_INDEX
    D = _D_AKTUELL
    if _NAMEN_INDEX is None:
        idx = {"npc": defaultdict(list), "item": {}, "quest": {}}
        for e, n in D["npc"].items():
            idx["npc"][n["name"]].append(e)
        for iid, it in D["item"].items():
            idx["item"].setdefault(it["name"], iid)
        for qid in D["quest"]:
            idx["quest"].setdefault(q_titel(D, qid), qid)
        _NAMEN_INDEX = idx
    eigen = int(selbst[1]) if len(selbst) > 1 and selbst[1].isdigit() else 0
    if art == "npc" and _NAMEN_INDEX["npc"].get(de):
        ents = [e for e in _NAMEN_INDEX["npc"][de] if npc_ok(D, e)]
        if not ents or (selbst[0] == "n" and eigen in ents):
            return None   # keine Seite oder die eigene
        # Einwort-Namen („Feuerlord“ als Beiname) nur für Bosse und seltene Gegner
        if " " not in de and not any(D["npc"][e].get("rang") in (2, 3, 4) for e in ents):
            return None
        return n_mark(D, ents)
    if art == "item" and de in _NAMEN_INDEX["item"]:
        if selbst[0] == "i" and _NAMEN_INDEX["item"][de] == eigen:
            return None
        return i_link(D, _NAMEN_INDEX["item"][de])
    if art == "quest" and de in _NAMEN_INDEX["quest"] and quest_ok(D, _NAMEN_INDEX["quest"][de]):
        return q_link(D, _NAMEN_INDEX["quest"][de])
    return None


_D_AKTUELL = None


def fraktion_seite(D, R, fid, w):
    L = wiki_abschnitt(f"f:{fid}", "Überblick")
    nach = defaultdict(list)
    for e, rang in db_query(f"SELECT entry, RequiredReputationRank FROM {W}item_template "
                            f"WHERE RequiredReputationFaction = {int(fid)}"):
        e = i(e)
        if e in D["item"] and not MUELL.match(D["item"][e]["name"] or ""):
            nach[i(rang)].append(e)
    if nach:
        L.append("# Belohnungen nach Ruf")
        for rang in sorted(nach):
            its = sorted(nach[rang], key=lambda x: (-D["item"][x]["q"], D["item"][x]["name"]))
            L.append(f"- {RUF_STUFE.get(rang, rang)}: " + ", ".join(i_link(D, x) for x in its[:MAX_LISTE])
                     + (f" und {len(its) - MAX_LISTE} weitere" if len(its) > MAX_LISTE else ""))
        alle = {x for lst in nach.values() for x in lst}
        haendler = sorted(v for v, ware in R["verkauft"].items() if v in D["npc"] and alle & set(ware))
        if haendler:
            L.append("# Quartiermeister")
            L.extend(f"- {n_mark(D, v)}" for v in haendler[:MAX_LISTE])
    qs = [i(r[0]) for r in db_query(f"SELECT ID FROM {W}quest_template WHERE {int(fid)} IN "
                                    f"(RewardFactionID1, RewardFactionID2, RewardFactionID3, RewardFactionID4, RewardFactionID5)")]
    qs = q_liste(D, [q for q in qs if quest_ok(D, q) and not TESTQUEST.search(q_titel(D, q))])
    if qs:
        L.append("# Quests mit Ruf")
        L.extend(f"- {q_link(D, k)}" for k in qs[:MAX_LISTE * 2])
        if len(qs) > MAX_LISTE * 2:
            L.append(f"- und {len(qs) - MAX_LISTE * 2} weitere Quests")
    return FRAKTION.get(fid, f"Fraktion {fid}"), 0, fraktion_erweiterung(fid), "\n".join(L)


def reihe_seite(D, R, qid, w):
    gruppen = {s: [q for q in lst if quest_ok(D, q)] for s, lst in w.get("quests", {}).items()}
    gruppen = {s: lst for s, lst in gruppen.items() if lst}
    alle = [q for lst in gruppen.values() for q in lst]
    en = re.sub(r"\s+quest\s*(chain|line)$", "", w.get("titel_en", ""), flags=re.I)
    kopf = next((q for q in alle if D["quest"][q]["LogTitle"] == en), alle[0] if alle else qid)
    L = wiki_abschnitt(f"r:{qid}", "Worum es geht")
    L.append("# Die Quests der Reihe")
    for seite, lst in gruppen.items():
        if len(gruppen) > 1:
            L.append(f"- {seite or 'Für beide Fraktionen'}:")
            L.extend(f"   - {q_link(D, k)}" for k in lst)
        else:
            if seite:
                L.append(f"- Nur für die {seite}")
            L.extend(f"- {q_link(D, k)}" for k in lst)
    stufe = min((i(D["quest"][q].get("MinLevel")) or i(D["quest"][q]["QuestLevel"]) for q in alle), default=0)
    return f"{q_titel(D, kopf)} (Questreihe)", max(0, stufe), 0, "\n".join(L)


def ereignis_seite(D, R, eid, w):
    ev = db_query(f"SELECT holiday, description FROM {W}game_event WHERE eventEntry = {int(eid)}")
    holiday = i(ev[0][0]) if ev else 0
    name = wiki_nachschub()["feiertage"].get(str(holiday), {}).get("de") or (ev[0][1] if ev else f"Ereignis {eid}")
    L = wiki_abschnitt(f"e:{eid}", "Überblick")
    qs = {i(r[0]) for r in db_query(f"SELECT questId FROM {W}game_event_seasonal_questrelation WHERE eventEntry = {int(eid)}")}
    qs |= {i(r[0]) for r in db_query(f"SELECT quest FROM {W}game_event_creature_quest WHERE eventEntry = {int(eid)}")}
    qs = q_liste(D, [q for q in qs if quest_ok(D, q) and not TESTQUEST.search(q_titel(D, q))])
    if qs:
        L.append("# Quests zum Fest")
        L.extend(f"- {q_link(D, k)}" for k in qs[:MAX_LISTE * 3])
        if len(qs) > MAX_LISTE * 3:
            L.append(f"- und {len(qs) - MAX_LISTE * 3} weitere Quests")
    leute = [i(r[0]) for r in db_query(f"SELECT DISTINCT c.id FROM {W}creature c JOIN {W}game_event_creature g "
                                       f"ON g.guid = c.guid WHERE g.eventEntry = {int(eid)}")]
    leute = sorted({e for e in leute if e in D["npc"] and npc_ok(D, e) and D["npc"][e]["npcflag"] & (0x2 | 0x80)},
                   key=lambda e: npc_name(D, e))
    if leute:
        L.append("# Wer dabei ist")
        L.extend(f"- {n_mark(D, e)}" for e in leute[:MAX_NPC_LISTE])
        if len(leute) > MAX_NPC_LISTE:
            L.append(f"- und {len(leute) - MAX_NPC_LISTE} weitere")
    return name, 0, holiday, "\n".join(L)


def wiki_seiten(D, R):
    """Fraktionen, Questreihen, Feste aus dem Wiki-Nachschub → [typ, id, titel, stufe, qual, text, None, icon, links]."""
    erg, fehler = [], 0
    for key, w in sorted(wiki_nachschub()["seiten"].items()):
        art, kid = key.split(":", 1)
        if art not in ("f", "r", "e") or (art == "f" and int(kid) in FRAKTION_KOPF):
            continue
        try:
            links = links_neu()
            titel, stufe, qual, text = {"f": fraktion_seite, "r": reihe_seite, "e": ereignis_seite}[art](D, R, int(kid), w)
            icon = FEST_SYMBOL.get(qual, WIKI_SYMBOL[art]) if art == "e" else WIKI_SYMBOL[art]
            erg.append([art, int(kid), titel, stufe, 0 if art == "e" else qual, text, None, icon, links])   # f: qual = Erweiterung
        except Exception as ex:
            fehler += 1
            print(f"Wiki-Seite {key}: {ex!r}", file=sys.stderr)
    return erg, fehler


def npc_heimat(D, e):
    """Gebiet mit den meisten Spawns dieses NPCs ("g:<area>" / "m:<map>") oder None."""
    zaehl = defaultdict(int)
    for m, x, y in D["spawn_npc"].get(e, ()):
        key = ort(m, x, y)[0]
        if key[0] == "area" or KARTEN.get(key[1], {}).get("instanz"):
            zaehl[gebiet_key(key)] += 1
    return max(zaehl, key=zaehl.get) if zaehl else None


_LORE = None


def npc_lore():
    """Hintergrund und Spieltexte je Gegner aus tools/wdb_lore.py (data/wdb-lore/lore.json)."""
    global _LORE
    if _LORE is None:
        try:
            with open(os.path.join(DATEN, "wdb-lore", "lore.json"), encoding="utf-8") as fh:
                _LORE = json.load(fh)
        except (OSError, ValueError):
            _LORE = {}
    return _LORE


_RESSOURCEN = None


def ressourcen(D):
    """Kräuter und Erzvorkommen je Gebiet: {zone: [(kraeuter|erz, Name, map, x, y)]} (Objekte mit Schloss Kräuterkunde/Bergbau)."""
    global _RESSOURCEN
    if _RESSOURCEN is None:
        art_lock = {}
        rows, _ = dbc("Lock")
        for rec, _s in rows:
            u = struct.unpack_from("<17I", rec)
            for k in range(8):
                if u[1 + k] == 2 and u[9 + k] in (2, 3):  # LOCK_KEY_SKILL: 2 Kräuterkunde, 3 Bergbau
                    art_lock[u[0]] = "kraeuter" if u[9 + k] == 2 else "erz"
        _RESSOURCEN = defaultdict(list)
        for e, g in D["go"].items():
            res = art_lock.get(g.get("lock"))
            if not res:
                continue
            for m, x, y in D["spawn_go"].get(e, ()):
                key, _, px, _, _ = ort(m, x, y)
                if px is not None and key[0] == "area":
                    _RESSOURCEN[key[1]].append((res, g["name"], m, x, y))
    return _RESSOURCEN


def stufen_band(lvl):
    if lvl <= 0:
        return "ohne Stufe"
    a = (lvl - 1) // 5 * 5 + 1
    return f"Stufe {a}–{a + 4}"


_TEXTE = None


def gebiet_texte():
    """Eigene deutsche Gebietsbeschreibungen (tools/atlas/gebiete_texte.json: [{typ, id, text, wiki}])."""
    global _TEXTE
    if _TEXTE is None:
        try:
            with open(os.path.join(HIER, "gebiete_texte.json"), encoding="utf-8") as fh:
                _TEXTE = {(e["typ"], int(e["id"])): e for e in json.load(fh) if e.get("text")}
        except (OSError, ValueError):
            _TEXTE = {}
    return _TEXTE


def gebiet_seite(D, R, gk, bewohner):
    art, gid = gk.split(":")
    gid = int(gid)
    L = []
    lore = gebiet_texte().get((art, gid))
    if lore:
        L += ["# Über das Gebiet" if art == "g" else "# Über die Instanz", tok(lore["text"].strip())]
        if lore.get("wiki"):
            LINKS["wiki"] = lore["wiki"]
    L.append("# Überblick")
    if art == "g":
        name = GEBIET.get(gid, f"Gebiet {gid}")
        box = [(m, b) for (m, a), b in BOX.items() if a == gid]
        if box:
            m, (left, right, top, bottom) = box[0]
            L.append(f"- Gebiet auf {tok(KARTEN.get(m, {}).get('name', '?'))}")
            if not KARTEN.get(m, {}).get("instanz"):
                LINKS["karte"] = [m, round((top + bottom) / 2, 1), round((left + right) / 2, 1), name]
        oben = ELTERN.get(gid, 0)
        if oben and oben in GEBIET:
            L.append(f"- Teil von {tok(GEBIET[oben])}")
            gebiet_link(tok(GEBIET[oben]), f"g:{zone_von(oben)}")
        quest_ids = R["gebiet_quests"].get(gid, set())
    else:
        k = KARTEN.get(gid, {})
        name = k.get("name", f"Karte {gid}")
        L.append("- Instanz (Dungeon oder Schlachtzug)")
        quest_ids = set()  # Quests der Instanz: QuestSortID = eines der obersten Gebiete der Karte
        for aid in set(OBERSTE.get(gid, [])) | ({k["area"]} if k.get("area") else set()):
            quest_ids |= R["gebiet_quests"].get(aid, set())
    stufen = [i(D["quest"][q]["QuestLevel"]) for q in quest_ids if i(D["quest"][q]["QuestLevel"]) > 0]
    lv = [D["npc"][e]["max"] for e in bewohner if D["npc"][e]["rang"] == 0 and not D["npc"][e]["npcflag"]]
    if lv:
        lv.sort()
        a, b = lv[len(lv) // 10], lv[len(lv) * 3 // 4]  # typische Stufen, ohne einzelne Ausreißer
        L.append(f"- Gegner meist Stufe {a}" + (f"–{b}" if b != a else ""))
    if stufen:
        L.append(f"- {len(quest_ids)} Quests, Stufe {min(stufen)}–{max(stufen)}")
    if quest_ids:
        L.append("# Quests")
        lst = q_liste(D, quest_ids)
        for k in lst[:200]:
            lvl = i(D["quest"][k]["QuestLevel"])
            L.append(f"- {q_link(D, k)}" + (f" (Stufe {lvl})" if lvl > 0 else ""))
        if len(lst) > 200:
            L.append(f"- und {len(lst) - 200} weitere Quests")
    besondere = sorted((e for e in bewohner if D["npc"][e]["rang"]), key=lambda e: (D["npc"][e]["max"], D["npc"][e]["name"]))
    if besondere:
        L.append("# Bosse, Elite und Seltene")
        for e in besondere[:60]:
            L.append(f"- {n_mark(D, e)} ({npc_stufe(D['npc'][e])})")
        if len(besondere) > 60:
            L.append(f"- und {len(besondere) - 60} weitere")
    leute = sorted({e for e in bewohner if D["npc"][e]["npcflag"] & (0x2 | 0x80 | 0x10 | 0x2000 | 0x10000 | 0x20000 | 0x200000)
                    and not D["npc"][e]["rang"]}, key=lambda e: D["npc"][e]["name"])
    if leute:
        L.append("# Questgeber, Händler und Lehrer")
        for e in leute[:80]:
            n = D["npc"][e]
            rollen = [t for bit, t in ROLLEN if n["npcflag"] & bit and bit != 0x1000]
            sub = f" <{tok(n['sub'])}>" if n.get("sub") else ""
            L.append(f"- {n_mark(D, e)}{sub}" + (f" – {', '.join(rollen)}" if rollen else ""))
        if len(leute) > 80:
            L.append(f"- und {len(leute) - 80} weitere")
    gegner = [e for e in bewohner if not D["npc"][e]["rang"] and not D["npc"][e]["npcflag"]]
    if gegner:
        L.append("# Gegner und Bewohner")
        baender = defaultdict(list)
        for e in sorted(gegner, key=lambda e: (D["npc"][e]["max"], D["npc"][e]["name"])):
            baender[stufen_band(D["npc"][e]["max"])].append(e)
        for band, es in baender.items():
            namen, gesehen = [], set()
            for e in es:
                if D["npc"][e]["name"] not in gesehen:
                    gesehen.add(D["npc"][e]["name"])
                    namen.append(n_mark(D, e))
            mehr = f" und {len(namen) - 40} weitere" if len(namen) > 40 else ""
            L.append(f"- {band}: " + ", ".join(namen[:40]) + mehr)
    if art == "g":
        for em, ex, ey, ziel in D["eingang"]:
            karte_punkte("eingang", "Dungeon-Eingänge", [(em, ex, ey)], tok(KARTEN[ziel]["name"]), f"m:{ziel}", nur=gid)
        for res, rname, rm, rx, ry in ressourcen(D).get(gid, ()):
            karte_punkte(res, "Kräuter" if res == "kraeuter" else "Erzvorkommen", [(rm, rx, ry)], tok(rname), nur=gid)
        if any(a2 == gid for (_, a2) in BOX):  # Karte auch ohne Punkte zeigen
            LINKS.setdefault("karten", {}).setdefault(gid, {"name": name, "ebenen": {}})
        for e in bewohner:
            n = D["npc"][e]
            sp = D["spawn_npc"].get(e, ())
            for bit, ebene, titel in ((0x2000, "flug", "Flugmeister"), (0x10000, "gastwirt", "Gasthaus"), (0x2, "questgeber", "Questgeber"),
                                      (0x10, "lehrer", "Lehrer"), (0x80, "haendler", "Händler")):
                if n["npcflag"] & bit:
                    karte_punkte(ebene, titel, sp[:3], npc_name(D, e), e, nur=gid)
                    break
            for bit, ebene, titel in ((0x1000, "reparatur", "Reparatur"), (0x20000, "bank", "Bank"),
                                      (0x200000, "auktion", "Auktionshaus"), (0x400000, "stall", "Stallmeister")):
                if n["npcflag"] & bit:
                    karte_punkte(ebene, titel, sp[:3], npc_name(D, e), e, nur=gid)
            if n["rang"]:
                karte_punkte("selten", "Bosse, Elite und Seltene", sp[:5], npc_name(D, e), e, nur=gid)
        LINKS["meta"] = {"zone": not ELTERN.get(gid, 0), "quests": len(quest_ids),
                         "stufen": [min(stufen), max(stufen)] if stufen else None,
                         "gegner": [a, b] if lv else None,
                         "map": next((m for (m, a2) in BOX if a2 == gid), None)}
    else:
        for em, ex, ey, ziel in D["eingang"]:  # wo der Eingang draußen liegt
            if ziel == gid:
                karte_punkte("eingang", "Eingang", [(em, ex, ey)], tok(name))
        LINKS["meta"] = {"instanz": True, "quests": len(quest_ids), "stufen": [min(stufen), max(stufen)] if stufen else None,
                         "area": KARTEN.get(gid, {}).get("area") or None}
    return name, 0, 0, "\n".join(L)


def links_fertig(links, npc_ok_ids, gebiete):
    """Nur Links auf Seiten, die es gibt; leere Teile weglassen."""
    out = {}
    n = {t: e for t, e in links.get("n", {}).items() if e in npc_ok_ids}
    g = {t: k for t, k in links.get("g", {}).items() if k in gebiete}
    if n:
        out["n"] = n
    if g:
        out["g"] = g
    if links.get("c"):
        out["c"] = links["c"]
    if links.get("karte"):
        out["karte"] = links["karte"]
    if links.get("karten"):  # {area: {name, ebenen: {art: {titel, punkte}}}} → Liste, Gebiet mit den meisten Punkten zuerst
        lst = [{"g": a, "name": k["name"], "ebenen": [dict(art=art, **eb) for art, eb in k["ebenen"].items()]}
               for a, k in links["karten"].items()]
        lst.sort(key=lambda k: -sum(len(eb["punkte"]) for eb in k["ebenen"]))
        out["karten"] = lst[:6]
    if links.get("meta"):
        out["meta"] = links["meta"]
    if links.get("wiki"):
        out["wiki"] = links["wiki"]
    if links.get("werte"):
        out["werte"] = links["werte"]
    return out


# ---------------------------------------------------------------- Auswahl und Schreiben
def quest_ok(D, qid):
    t = q_titel(D, qid)
    en = D["quest"][qid].get("LogTitle") or ""
    return (t and not MUELL.match(t) and not MUELL_IRGENDWO.search(t) and not MUELL_IRGENDWO.search(en)
            and not t.startswith("<") and "[" not in t[:1])


def item_ok(D, Q, iid):
    it = D["item"][iid]
    if MUELL.match(it["name"] or "") or not it["name"] or MUELL_IRGENDWO.search(it["name"]):
        return False
    return bool(Q.get(iid)) or it["q"] >= 2 or iid in D.get("verlinkt", ())


def shop_items():
    """Gegenstände aus dem Ruhm-Shop der Website (SKU itemsend_<entry> in docker/cms/shop-catalog.json)."""
    try:
        with open(SHOP, encoding="utf-8") as fh:
            return {int(x) for x in re.findall(r"itemsend_(\d+)", fh.read())}
    except OSError as e:
        print(f"Shop-Katalog nicht lesbar: {e}", file=sys.stderr)
        return set()


def verlinkte_items():
    """Gegenstände, auf die die Website verlinkt – auch ohne Quelle und in schlichter Qualität bekommen sie eine Seite:
    Shop-Artikel (SKU itemsend_<entry> in docker/cms/shop-catalog.json), was gerade im Auktionshaus liegt (Börse,
    Auktionshaus-Suche) und was Charaktere angelegt haben (Ausrüstung auf Charakterseiten und der Weltkarte)."""
    ids = set(shop_items())
    C = "acore_characters."
    for r in db_query(f"SELECT DISTINCT ii.itemEntry FROM {C}auctionhouse ah JOIN {C}item_instance ii ON ii.guid = ah.itemguid"):
        ids.add(i(r[0]))
    for r in db_query(f"SELECT DISTINCT ii.itemEntry FROM {C}character_inventory ci JOIN {C}item_instance ii ON ii.guid = ci.item "
                      f"WHERE ci.bag = 0 AND ci.slot < 19"):
        ids.add(i(r[0]))
    return ids


def schreiben(seiten, TABLE=TABLE):
    stand = int(time.time())
    neu = TABLE + "_neu"
    kopf = (f"DROP TABLE IF EXISTS acore_world.{neu};\n"
            f"CREATE TABLE acore_world.{neu} (\n"
            "  typ CHAR(1) NOT NULL, id INT UNSIGNED NOT NULL, titel VARCHAR(255) NOT NULL,\n"
            "  stufe SMALLINT NOT NULL DEFAULT 0, qual TINYINT NOT NULL DEFAULT 0, icon VARCHAR(64) NOT NULL DEFAULT '',\n"
            "  text MEDIUMTEXT NOT NULL, fakten MEDIUMTEXT NULL, links MEDIUMTEXT NULL, stand INT UNSIGNED NOT NULL,\n"
            "  erw TINYINT NOT NULL DEFAULT 0, ab TINYINT NOT NULL DEFAULT 0,\n"
            "  PRIMARY KEY (typ, id), KEY titel (titel)\n"
            ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n")
    teile = [kopf]
    batch = []
    for typ, id_, titel, stufe, qual, text, fakten, symbol, links in seiten:
        js = lambda o: "NULL" if o is None else sql_str(json.dumps(o, ensure_ascii=False, separators=(',', ':')))
        batch.append(f"({sql_str(typ)},{id_},{sql_str(titel[:255])},{stufe},{qual},{sql_str(symbol[:64])},{sql_str(text)},"
                     f"{js(fakten)},{js(links or None)},{stand},{ERW.get((typ, id_), 0)},{AB.get((typ, id_), 0)})")
        if len(batch) >= 300:
            teile.append(f"INSERT INTO acore_world.{neu} VALUES " + ",".join(batch) + ";\n")
            batch = []
    if batch:
        teile.append(f"INSERT INTO acore_world.{neu} VALUES " + ",".join(batch) + ";\n")
    teile.append(f"CREATE TABLE IF NOT EXISTS acore_world.{TABLE} LIKE acore_world.{neu};\n"
                 f"RENAME TABLE acore_world.{TABLE} TO acore_world.{TABLE}_alt, acore_world.{neu} TO acore_world.{TABLE};\n"
                 f"DROP TABLE acore_world.{TABLE}_alt;\n")
    sql = "".join(teile)
    r = subprocess.run(DB_CMD, input=sql.encode("utf-8"), capture_output=True, env=DB_ENV)
    if r.returncode != 0:
        sys.exit("Schreiben fehlgeschlagen: " + r.stderr.decode("utf-8", "replace")[-2000:])


def main():
    global ARGS
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--dbc", default="/welt/dbc", help="Ordner mit den Server-DBCs")
    ap.add_argument("--maps", default="/welt/maps", help="Ordner mit den Server-Kartendateien (*.map)")
    ap.add_argument("--zeige", help="nur diese Seite(n) ausgeben, z. B. q:33,i:750 – schreibt nichts")
    ap.add_argument("--nur-phase", action="store_true", help="mit --zeige: nur Titel, Zeitalter (erw) und Phase (ab)")
    ARGS = ap.parse_args()
    global _D_AKTUELL
    lade_dbc()
    D = laden()
    _D_AKTUELL = D
    t0 = time.time()
    Q = quellen_index(D)
    D["shop"] = shop_items()
    print(f"Quellen-Index in {time.time() - t0:.0f} s", file=sys.stderr)
    R = npc_index(D, Q)
    if ARGS.zeige:
        for teil in ARGS.zeige.split(","):
            typ, id_ = teil.split(":", 1)
            links_neu()
            if typ == "q":
                titel, stufe, qual, text, fakten = quest_seite(D, Q, int(id_))
            elif typ == "i":
                titel, stufe, qual, text, fakten = item_seite(D, Q, int(id_))
            elif typ == "n":
                (titel, stufe, qual, text), fakten = npc_seite(D, R, int(id_)), None
            elif typ in ("f", "r", "e"):
                w = wiki_nachschub()["seiten"].get(teil, {})
                fn = {"f": fraktion_seite, "r": reihe_seite, "e": ereignis_seite}[typ]
                (titel, stufe, qual, text), fakten = fn(D, R, int(id_), w), None
            else:  # g:<area> oder m:<map>
                bewohner = [e for e in D["spawn_npc"] if npc_ok(D, e) and npc_heimat(D, e) == teil]
                (titel, stufe, qual, text), fakten = gebiet_seite(D, R, teil, bewohner), None
            w = wiki_nachschub()["seiten"].get(teil) if typ == "r" else None
            ERW[(typ, int(id_))] = erw_seite(D, Q, typ, int(id_), qual, w)
            a_ = ab_seite(D, Q, typ, int(id_), qual, w)
            print(f"=== {teil} {titel}  (erw {ERW[(typ, int(id_))]}, ab {a_} = {BRACKETS[a_]})")
            if ARGS.nur_phase:
                continue
            print(f"{text}\n--- Links\n{json.dumps(LINKS, ensure_ascii=False)}")
            if fakten:
                print(f"--- Fakten\n{json.dumps(fakten, ensure_ascii=False, indent=1)}")
            print()
        return
    seiten, fehler = [], 0
    for qid in sorted(D["quest"]):
        if not quest_ok(D, qid):
            continue
        try:
            links = links_neu()
            titel, stufe, qual, text, fakten = quest_seite(D, Q, qid)
            seiten.append(["q", qid, titel, stufe, qual, text, fakten, quest_symbol(D["quest"][qid]), links])
        except Exception as e:  # eine kaputte Quest soll nicht alles aufhalten
            fehler += 1
            print(f"Quest {qid}: {e!r}", file=sys.stderr)
    nq = len(seiten)
    D["verlinkt"] = verlinkte_items()
    for iid in sorted(D["item"]):
        if not item_ok(D, Q, iid):
            continue
        try:
            links = links_neu()
            titel, stufe, qual, text, fakten = item_seite(D, Q, iid)
            seiten.append(["i", iid, titel, stufe, qual, text, fakten, D["item"][iid]["icon"], links])
        except Exception as e:
            fehler += 1
            print(f"Item {iid}: {e!r}", file=sys.stderr)
    print(f"{nq} Quest-Seiten, {len(seiten) - nq} Item-Seiten, {fehler} Fehler", file=sys.stderr)

    # Gegner: alle verlinkten und alle, die fest in der Welt stehen; Gebiete: alle verlinkten und alle mit Bewohnern
    t0 = time.time()
    npcs = sorted(e for e in (NPC_REF | set(D["spawn_npc"])) if npc_ok(D, e))
    heimat = defaultdict(list)
    for e in npcs:
        h = npc_heimat(D, e)
        if h:
            heimat[h].append(e)
            GEBIET_REF.add(h)
    web = []
    for e in npcs:
        try:
            links = links_neu()
            titel, stufe, qual, text = npc_seite(D, R, e)
            web.append(["n", e, titel, stufe, qual, text, None, npc_symbol(D, e), links])
        except Exception as ex:
            fehler += 1
            print(f"NPC {e}: {ex!r}", file=sys.stderr)
    gebiete = set()
    for gk in sorted(GEBIET_REF):
        art, gid = gk.split(":")
        if art == "g" and int(gid) not in GEBIET or art == "m" and int(gid) not in KARTEN:
            continue
        try:
            links = links_neu()
            titel, stufe, qual, text = gebiet_seite(D, R, gk, heimat.get(gk, []))
            web.append([art, int(gid), titel, stufe, qual, text, None, "inv_misc_map_01", links])
            gebiete.add(gk)
        except Exception as ex:
            fehler += 1
            print(f"Gebiet {gk}: {ex!r}", file=sys.stderr)
    neu, f2 = wiki_seiten(D, R)
    wiki = wiki_nachschub()["seiten"]
    for s_ in seiten + web + neu:
        w = wiki.get(f"r:{s_[1]}") if s_[0] == "r" else None
        ERW[(s_[0], s_[1])] = erw_seite(D, Q, s_[0], s_[1], s_[4], w)
        AB[(s_[0], s_[1])] = ab_seite(D, Q, s_[0], s_[1], s_[4], w)
    web += neu
    fehler += f2
    npc_ids = set(npcs)   # Händler und Fest-NPCs stehen in der Welt und haben damit eigene Seiten
    for s in seiten + web:
        s[8] = links_fertig(s[8], npc_ids, gebiete)
    print(f"{len(npcs)} NPC-Seiten, {len(gebiete)} Gebietsseiten in {time.time() - t0:.0f} s, {fehler} Fehler – schreibe …",
          file=sys.stderr)
    schreiben(seiten)
    schreiben(web, TABLE_WEB)
    print(f"Fertig: acore_world.{TABLE}, acore_world.{TABLE_WEB}", file=sys.stderr)


if __name__ == "__main__":
    main()
