#!/usr/bin/env python3
"""mod-pbc-Charakterkarten für alle Random-Bots erzeugen (aufgerufen von './sw-pb cards').

Jeder Bot ohne Karte bekommt eine – passend zu Rasse, Klasse, Geschlecht, Stufe und seiner
mod-ollama-chat-Persönlichkeit. Bots ohne Persönlichkeit bekommen vorher zufällig eine (wie es
mod-ollama-chat sonst beim ersten Sprechen täte), damit Gerede und Karte zusammenpassen.
Vorhandene Karten bleiben unangetastet (außer mit --force). LLM: OpenRouter, Key aus pbc/openrouter.key.

Kartenpool (server/pbc/pool, siehe unten): Jede vorhandene Karte wird dort nach Rasse/Klasse/Geschlecht/Persönlichkeit
abgelegt; neue Bots bekommen zuerst eine freie Karte aus dem Pool, das LLM schreibt nur, was fehlt.
  --einlagern  nur einlagern (Stunde null, bevor die alten Bots gelöscht werden)
  --nur-pool   ganz ohne LLM; fehlt etwas, wird eine Karte zum zweiten Mal vergeben
"""
import argparse
import concurrent.futures
import hashlib
import json
import os
import random
import re
import subprocess
import sys
import urllib.error
import urllib.request

RACES = {
    1: ("Mensch", "Menschen", "Allianz", "Wald von Elwynn und Sturmwind"),
    2: ("Orc", "Orcs", "Horde", "Durotar und Orgrimmar"),
    3: ("Zwerg", "Zwergen", "Allianz", "Dun Morogh und Eisenschmiede"),
    4: ("Nachtelf", "Nachtelfen", "Allianz", "Teldrassil und Darnassus"),
    5: ("Untoter", "Verlassenen", "Horde", "Tirisfal und Unterstadt"),
    6: ("Tauren", "Tauren", "Horde", "Mulgore und Donnerfels"),
    7: ("Gnom", "Gnomen", "Allianz", "Dun Morogh und dem verlorenen Gnomeregan"),
    8: ("Troll", "Trolle vom Stamm der Dunkelspeere", "Horde", "den Echoinseln und Durotar"),
    10: ("Blutelf", "Blutelfen", "Horde", "dem Immersangwald und Silbermond"),
    11: ("Draenei", "Draenei", "Allianz", "der Azurmythosinsel und der Exodar"),
}
CLASSES = {1: "Krieger", 2: "Paladin", 3: "Jäger", 4: "Schurke", 5: "Priester", 6: "Todesritter",
           7: "Schamane", 8: "Magier", 9: "Hexenmeister", 11: "Druide"}

SYSTEM = (
    "Du schreibst Charakterkarten für Begleiter in World of Warcraft. Eine Karte beschreibt eine Figur in der "
    "zweiten Person (\"du\", \"dein\") und wird später einem Sprachmodell als Rollenbeschreibung gegeben. "
    "Schreibe auf Deutsch, lebendig und konkret, lore-treu zur Classic-Zeit (keine Scherbenwelt, kein Nordend, "
    "kein Lichkönig-Feldzug). Aufbau: 3 bis 4 kurze Absätze, zusammen 130 bis 220 Wörter: Herkunft und ein prägendes "
    "Erlebnis, warum du jetzt als Abenteurer unterwegs bist, Charakterzüge (Stärken, Schwächen, Eigenheiten), und "
    "zum Schluss ein Satz dazu, wie du sprichst. Stil: kurze, klare Sätze, konkrete und überraschende Details statt "
    "Pathos, ein Hauch Humor. Vermeide abgenutzte Motive wie Narben, Sammelleidenschaften oder 'Erwachen in einer Gruft', "
    "außer sie passen wirklich zu genau dieser Figur. Erfinde keine festen Gefährten oder Gruppenmitglieder. "
    "Kein Markdown, keine Überschriften, kein Name als Titel, keine Einleitung, nur der Kartentext."
)

CLASS_LORE = {
    6: "Todesritter sind einst von der Geißel erschaffene Untote, die sich vom Lichkönig losgesagt haben und nun auf "
       "Seiten ihres früheren Volkes kämpfen; das darfst du knapp erwähnen, ohne Nordend-Details.",
}


def level_hint(level):
    if level < 10:
        return "gerade erst aufgebrochen, noch unerfahren"
    if level < 30:
        return "schon einige Abenteuer erlebt"
    if level < 50:
        return "erfahren und kampferprobt"
    return "ein Veteran mit großer Erfahrung"


def mysql(args, sql):
    out = subprocess.run([args.mysql, f"--defaults-extra-file={args.cnf}", "-N", "-B", "-e", sql],
                         check=True, capture_output=True, text=True).stdout
    return [line.split("\t") for line in out.splitlines() if line]


def ask(key, model, prompt):
    body = json.dumps({
        "model": model,
        "temperature": 0.9,
        "max_tokens": 900,
        "reasoning": {"enabled": False},
        "messages": [{"role": "system", "content": SYSTEM}, {"role": "user", "content": prompt}],
    }).encode()
    req = urllib.request.Request("https://openrouter.ai/api/v1/chat/completions", data=body, headers={
        "Authorization": f"Bearer {key}", "Content-Type": "application/json",
        "X-Title": "Silberwacht pbc cards"})
    with urllib.request.urlopen(req, timeout=90) as res:
        data = json.load(res)
    return data["choices"][0]["message"]["content"].strip()


def build_prompt(bot):
    race = RACES.get(bot["race"], ("Abenteurer", "Abenteurer", "", "Azeroth"))
    gender = "weiblich" if bot["gender"] == 1 else "männlich"
    return (
        f"Schreibe die Charakterkarte für {bot['name']}: {race[0]}, {gender}, {CLASSES.get(bot['cls'], 'Abenteurer')}, "
        f"Stufe {bot['level']} ({level_hint(bot['level'])}), {race[2]}, Volk der {race[1]}, Heimat: {race[3]}.\n"
        f"Grundzug der Persönlichkeit (aus dem Spiel, daran musst du dich halten): {bot['pkey']} – {bot['pprompt']}\n"
        "Setze diesen Grundzug glaubwürdig für diese Figur um, nicht als Karikatur, und lass ihn im Sprechstil deutlich werden.\n"
        + CLASS_LORE.get(bot["cls"], "")
    )


# ------------------------------------------------------------------ Kartenpool
# Eine Karte hängt nur an Rasse, Klasse, Geschlecht und Persönlichkeit (der Stufenhinweis ist eine Momentaufnahme),
# nicht am Namen. Deshalb werden Karten in einem Pool aufbewahrt – ein Fach je <rasse>-<klasse>-<geschlecht>-<persönlichkeit>
# – und neue Bots bekommen zuerst eine freie Karte aus ihrem Fach. Nur was der Pool nicht hat, schreibt das LLM.
# Nennt eine Karte den Namen ihres alten Bots, wird er beim Vergeben gegen den neuen getauscht.

def fach_teil(pkey):
    return re.sub(r'[^A-Za-z0-9_]+', '_', pkey)


def fach(race, cls, gender, pkey):
    return f"{race}-{cls}-{gender}-{fach_teil(pkey)}"


def fach_pkey(f):
    return f.split("-", 3)[3]


def grundfach(f):  # ohne Persönlichkeit: <rasse>-<klasse>-<geschlecht>
    return f.split("-", 3)[:3]


def name_re(name):  # „Aaren“ und „Aarens“, nicht „Saaren“
    return re.compile(r"(?<!\w)" + re.escape(name) + r"(?=s?(?!\w))")


def fingerabdruck(text, name):
    return hashlib.sha1(name_re(name).sub("\x00", text.strip()).encode()).hexdigest()


class Pool:
    def __init__(self, ordner):
        self.ordner = ordner
        self.faecher = {}   # fach → [{"path", "name", "fp"}]
        self.fps = set()
        if os.path.isdir(ordner):
            for f in sorted(os.listdir(ordner)):
                d = os.path.join(ordner, f)
                if not os.path.isdir(d):
                    continue
                for datei in sorted(os.listdir(d)):
                    if not datei.endswith(".card.txt"):
                        continue
                    p = os.path.join(d, datei)
                    name = datei.split(".", 1)[0]
                    with open(p, encoding="utf-8") as fh:
                        fp = fingerabdruck(fh.read(), name)
                    self.faecher.setdefault(f, []).append({"path": p, "name": name, "fp": fp})
                    self.fps.add(fp)

    def einlagern(self, f, name, text):
        fp = fingerabdruck(text, name)
        if fp in self.fps:
            return False
        d = os.path.join(self.ordner, f)
        os.makedirs(d, exist_ok=True)
        p = os.path.join(d, f"{name}.card.txt")
        if os.path.exists(p):
            p = os.path.join(d, f"{name}.{fp[:8]}.card.txt")
        tmp = p + ".tmp"
        with open(tmp, "w", encoding="utf-8") as fh:
            fh.write(text.strip() + "\n")
        os.replace(tmp, p)
        self.faecher.setdefault(f, []).append({"path": p, "name": name, "fp": fp})
        self.fps.add(fp)
        return True

    def frei(self, faecher, benutzt):
        return [(f, e) for f in faecher for e in self.faecher.get(f, []) if e["fp"] not in benutzt]

    def alle(self, faecher):
        return [(f, e) for f in faecher for e in self.faecher.get(f, [])]

    def faecher_wie(self, f):  # die anderen Fächer mit gleicher Rasse/Klasse/Geschlecht
        g = grundfach(f)
        return [x for x in self.faecher if x != f and grundfach(x) == g]

    def groesse(self):
        return sum(len(v) for v in self.faecher.values())


def karte_aus_pool(eintrag, neuer_name):
    with open(eintrag["path"], encoding="utf-8") as fh:
        text = fh.read()
    return name_re(eintrag["name"]).sub(neuer_name, text.strip()) + "\n"


def schreiben(path, text):
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(text)
    os.replace(tmp, path)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--home", required=True)
    ap.add_argument("--mysql", required=True)
    ap.add_argument("--cnf", required=True)
    ap.add_argument("--model", default="deepseek/deepseek-v4-flash")
    ap.add_argument("--jobs", type=int, default=6)
    ap.add_argument("--limit", type=int, default=0, help="höchstens so viele Karten neu schreiben lassen (0 = alle)")
    ap.add_argument("--names", default="", help="nur diese Bots (kommagetrennt)")
    ap.add_argument("--force", action="store_true", help="vorhandene Karten neu schreiben (LLM, ohne Pool)")
    ap.add_argument("--pool", default="", help="Kartenpool (Standard <home>/pbc/pool)")
    ap.add_argument("--ohne-pool", action="store_true", help="Pool weder füllen noch nutzen (altes Verhalten)")
    ap.add_argument("--einlagern", action="store_true", help="nur die Karten der jetzigen Bots in den Pool legen, nichts vergeben")
    ap.add_argument("--nur-pool", action="store_true",
                    help="kein LLM: ist das Fach leer, wird eine schon vergebene Karte desselben Fachs ein zweites Mal genutzt")
    ap.add_argument("--frei", action="store_true",
                    help="Persönlichkeit darf zur Karte passend gewechselt werden, auch wenn der Bot schon eine hat "
                         "(Stunde null: Bots sind frisch, der Weltbeginn löscht danach ihr Gedächtnis)")
    args = ap.parse_args()

    cards = os.path.join(args.home, "pbc", "characters")
    pool = None if args.ohne_pool else Pool(args.pool or os.path.join(args.home, "pbc", "pool"))

    templates = {k: p for k, p, manual in mysql(args, "SELECT `key`, prompt, manual_only FROM acore_characters."
                                                      "mod_ollama_chat_personality_templates") if manual == "0"}
    rows = mysql(args, """
        SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, IFNULL(p.personality, '')
        FROM acore_characters.characters c
        JOIN acore_auth.account a ON a.id = c.account
        LEFT JOIN acore_characters.mod_ollama_chat_personality p ON p.guid = c.guid
        WHERE a.username LIKE 'RNDBOT%' AND c.guid NOT IN (2, 3, 4)  -- 2/3/4: AH-Bot-Vorlagen
        ORDER BY c.guid""")
    wanted = {n.strip().lower() for n in args.names.split(",") if n.strip()}
    pkey_fuer = {fach_teil(k): k for k in templates}   # Fachname → Persönlichkeit (nur zufällig vergebbare)

    # 1. Vorhandene Karten: in den Pool legen (nur mit bekannter Persönlichkeit – sonst passt das Fach nicht) und als vergeben merken
    benutzt, alle_bots, eingelagert = set(), [], 0
    nutzung = {}   # Fingerabdruck → wie viele Bots diese Karte haben (für die Notlösung „zweites Mal“)
    for guid, name, race, cls, gender, level, pkey in rows:
        bot = {"guid": guid, "name": name, "race": int(race), "cls": int(cls), "gender": int(gender),
               "level": int(level), "pkey": pkey, "hatte": pkey in templates,
               "path": os.path.join(cards, f"{name}.card.txt")}
        alle_bots.append(bot)
        if os.path.exists(bot["path"]):
            with open(bot["path"], encoding="utf-8") as fh:
                text = fh.read()
            fp = fingerabdruck(text, name)
            benutzt.add(fp)
            nutzung[fp] = nutzung.get(fp, 0) + 1
            if pool is not None and bot["hatte"] and 400 <= len(text) <= 4000:
                eingelagert += pool.einlagern(fach(race, cls, gender, pkey), name, text)
    if pool is not None:
        print(f"Kartenpool {pool.ordner}: {pool.groesse()} Karten in {len(pool.faecher)} Fächern ({eingelagert} neu eingelagert)")
    if args.einlagern:
        return

    # 2. Wer braucht eine Karte? Bots ohne Persönlichkeit bekommen eine (wie mod-ollama-chat beim ersten Sprechen)
    bots, assign = [], {}
    for bot in alle_bots:
        if wanted and bot["name"].lower() not in wanted:
            continue
        if not bot["hatte"]:
            bot["pkey"] = random.choice(sorted(templates))
            assign[bot["guid"]] = bot["pkey"]
        if os.path.exists(bot["path"]) and not args.force:
            continue
        bots.append(bot)

    # 3. Aus dem Pool vergeben: erst das eigene Fach, dann (wenn die Persönlichkeit wechseln darf) ein Fach mit
    #    gleicher Rasse/Klasse/Geschlecht – die Persönlichkeit des Bots folgt dann der Karte
    llm, aus_pool, gewechselt, doppelt, ohne = [], 0, 0, 0, []
    for bot in bots:
        if pool is None or args.force:
            llm.append(bot)
            continue
        eigen = fach(bot["race"], bot["cls"], bot["gender"], bot["pkey"])
        darf = args.frei or not bot["hatte"]
        kandidaten = pool.frei([eigen], benutzt)
        verwandt = [f for f in pool.faecher_wie(eigen) if fach_pkey(f) in pkey_fuer] if darf else []
        if not kandidaten:
            kandidaten = pool.frei(verwandt, benutzt)
        if not kandidaten and args.nur_pool:  # Notlösung ohne LLM: eine Karte zum zweiten Mal vergeben
            kandidaten = pool.alle([eigen]) or pool.alle(verwandt)
            if kandidaten:  # die am seltensten vergebenen zuerst, damit sich Doppelte verteilen
                wenigste = min(nutzung.get(e["fp"], 0) for _, e in kandidaten)
                kandidaten = [(f, e) for f, e in kandidaten if nutzung.get(e["fp"], 0) == wenigste]
                doppelt += 1
        if not kandidaten:
            (ohne if args.nur_pool else llm).append(bot)
            continue
        f, e = random.choice(kandidaten)
        if f != eigen:
            bot["pkey"] = pkey_fuer[fach_pkey(f)]
            assign[bot["guid"]] = bot["pkey"]
            gewechselt += 1
        schreiben(bot["path"], karte_aus_pool(e, bot["name"]))
        benutzt.add(e["fp"])
        nutzung[e["fp"]] = nutzung.get(e["fp"], 0) + 1
        aus_pool += 1

    if assign:
        values = ",".join(f"({g},'{k}')" for g, k in assign.items())
        mysql(args, "INSERT INTO acore_characters.mod_ollama_chat_personality (guid, personality) VALUES "
                    f"{values} ON DUPLICATE KEY UPDATE personality = VALUES(personality)")
        print(f"Persönlichkeiten zugewiesen: {len(assign)} (davon {gewechselt} passend zur Pool-Karte gewechselt)")
    if pool is not None and not args.force:
        print(f"Aus dem Pool vergeben: {aus_pool} (davon {doppelt} ein zweites Mal genutzt)")
    if ohne:
        print(f"Ohne Karte geblieben (Fach leer, --nur-pool): {len(ohne)} – z. B. {', '.join(b['name'] for b in ohne[:5])}")
    if args.limit:
        llm = llm[:args.limit]
    if not llm:
        print("Karten über das LLM: keine nötig")
        sys.exit(0)

    keyfile = os.path.join(args.home, "pbc", "openrouter.key")
    key = open(keyfile).read().strip() if os.path.exists(keyfile) else ""
    if not key:
        sys.exit(f"OpenRouter-Key fehlt in pbc/openrouter.key – {len(llm)} Karten fehlen dem Pool (oder mit --nur-pool ohne LLM)")
    for bot in llm:
        bot["pprompt"] = templates[bot["pkey"]]
    print(f"Karten zu schreiben über das LLM: {len(llm)} (Modell {args.model}, {args.jobs} parallel)")

    def work(bot):
        last = ""
        for _ in range(3):
            try:
                text = ask(key, args.model, build_prompt(bot))
                if 400 <= len(text) <= 4000 and "#" not in text:
                    schreiben(bot["path"], text + "\n")
                    if pool is not None:
                        pool.einlagern(fach(bot["race"], bot["cls"], bot["gender"], bot["pkey"]), bot["name"], text)
                    return None
                last = f"unbrauchbare Länge/Form ({len(text)} Zeichen)"
            except urllib.error.HTTPError as e:
                last = f"HTTP {e.code}: {e.read()[:200].decode(errors='replace')}"
            except Exception as e:  # Netzwerk, Timeout, JSON
                last = str(e)[:200]
        return f"{bot['name']}: {last}"

    done = failed = 0
    with concurrent.futures.ThreadPoolExecutor(max_workers=args.jobs) as tp:
        for err in tp.map(work, llm):
            done += 1
            if err:
                failed += 1
                print("  Fehler", err)
            if done % 25 == 0 or done == len(llm):
                print(f"  {done}/{len(llm)} fertig")
    print(f"Fertig: {done - failed} Karten geschrieben, {failed} Fehler")
    sys.exit(1 if failed else 0)


if __name__ == "__main__":
    main()
