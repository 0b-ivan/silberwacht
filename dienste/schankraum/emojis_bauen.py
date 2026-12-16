#!/usr/bin/env python3
"""SW-828: WoW-Emojis der Schankraum-Halle aus den lokalen Symbolen (daten/zam-lokal) erzeugen.

Statische Emojis: Symbol beschnitten (Rand weg), 64×64, runde Ecken → PNG.
Animierte Emojis: dieselben Symbole mit selbst gebauter Bewegung (hüpfen, wackeln, drehen, pulsieren,
leuchten) als GIF, 80×80, 1 s Schleife – nur ffmpeg, keine Python-Pakete.

  python3 -I dienste/schankraum/emojis_bauen.py            # fehlende erzeugen
  python3 -I dienste/schankraum/emojis_bauen.py --neu      # alle neu erzeugen

Danach Namen in dienste/schankraum/grundgeruest.json → emojis.namen eintragen (macht das Skript selbst) und in der Halle
anlegen: python3 dienste/schankraum/grundgeruest.py --emojis (im Abgleich-Container; legt nur fehlende an).
"""
import json
import pathlib
import re
import subprocess
import sys

REPO = pathlib.Path(__file__).resolve().parent.parent.parent
SYMBOLE = REPO / "daten/zam-lokal/images/wow/icons/large"
ZIEL = REPO / "dienste/schankraum/emojis"

# Name in der Halle (:name:, im Spiel „(Name)“) → Symbol
STATISCH = {
    "ruhestein": "inv_misc_rune_01", "gold": "inv_misc_coin_01", "totenkopf": "inv_misc_bone_humanskull_01",
    "murloc": "inv_misc_head_murloc_01", "bier": "inv_misc_beer_01", "allianz": "inv_bannerpvp_02",
    "horde": "inv_bannerpvp_01", "schwert": "inv_sword_04", "schild": "inv_shield_06", "hammer": "inv_hammer_01",
    "feuer": "spell_fire_fire", "frost": "spell_frost_frostbolt02", "blitz": "spell_nature_lightning",
    "heilung": "spell_holy_heal", "trank": "inv_potion_54", "auferstehung": "spell_holy_resurrection",
    "schaf": "spell_nature_polymorph", "huhn": "spell_magic_polymorphchicken", "schwein": "spell_magic_polymorphpig",
    "geschenk": "inv_misc_gift_01", "frage": "inv_misc_questionmark", "drache": "inv_misc_head_dragon_01",
    "brief": "inv_letter_15", "karte": "inv_misc_map02", "geist": "achievement_halloween_ghost_01",
    "fisch": "inv_misc_fish_02", "angel": "inv_fishingpole_02", "brot": "inv_misc_food_11", "tasche": "inv_misc_bag_07",
    "helm": "inv_helmet_03", "beute": "inv_crate_01", "schlaf": "spell_nature_sleep", "auge": "inv_misc_eye_01",
    "kraut": "inv_misc_herb_01", "erz": "inv_ore_copper_01", "edelstein": "inv_misc_gem_diamond_01",
    "frostgram": "achievement_dungeon_icecrown_frostmourne", "arthas": "achievement_boss_lichking",
    "wuerfel": "inv_misc_dice_01", "laterne": "inv_misc_lantern_01", "trommel": "inv_misc_drum_01",
    "horn": "inv_misc_horn_01", "kampfruf": "ability_warrior_battleshout", "sprint": "ability_rogue_sprint",
    "liebe": "inv_valentinescard01",
}

# Name → (Symbol, Bewegung)
ANIMIERT = {
    "ding": ("spell_holy_surgeoflight", "ding"),        # Stufenaufstieg: pulsiert und blitzt golden
    "mrgl": ("inv_misc_head_murloc_01", "huepfen"),      # Murloc hüpft
    "wipe": ("inv_misc_bone_humanskull_01", "zittern"),  # Gruppe tot – Totenkopf zittert
    "maeh": ("spell_nature_polymorph", "wackeln"),       # Schaf wackelt
    "hs": ("inv_misc_rune_01", "leuchten"),             # Ruhestein glüht („bin mal HS“)
    "taler": ("inv_misc_coin_01", "drehen"),            # Goldmünze dreht sich
    "flamme": ("spell_fire_fire", "flackern"),          # Feuer flackert
    "herzschlag": ("inv_valentinescard01", "herz"),     # Herz schlägt
    "zap": ("spell_nature_lightning", "blitzen"),       # Blitz zuckt
}

S = 64       # Kantenlänge des Symbols
L = 80       # Leinwand der animierten Emojis
R = 9        # Eckenradius
RUND = (f"format=rgba,geq=r='r(X,Y)':g='g(X,Y)':b='b(X,Y)':"
        f"a='if(gt(hypot(max(0,abs(X-W/2+0.5)-(W/2-{R})),max(0,abs(Y-H/2+0.5)-(H/2-{R}))),{R}),0,alpha(X,Y))'")
VORBEREITEN = f"crop=iw-6:ih-6,scale={S}:{S}:flags=lanczos"


def bewegung(art):
    """Filterkette für [s] (vorbereitetes Symbol, Zeit t in s) und [c] (Leinwand) → [v]."""
    m = (L - S) // 2
    mitte = "x='(W-w)/2':y='(H-h)/2'"
    if art == "huepfen":
        return f"[s]{RUND}[r];[c][r]overlay=x={m}:y='{2 * m - 2}-{2 * m - 4}*abs(sin(2*PI*t))':eval=frame[v]"
    if art == "zittern":
        return f"[s]{RUND}[r];[c][r]overlay=x='{m}+5*sin(2*PI*t*7)':y='{m}+2*sin(2*PI*t*11)':eval=frame[v]"
    if art == "wackeln":
        return f"[s]{RUND},rotate=a='0.28*sin(2*PI*t*2)':c=none:ow={L}:oh={L}[r];[c][r]overlay=0:0[v]"
    if art == "drehen":
        return f"[s]{RUND},scale=w='max(2,{S}*abs(cos(PI*t)))':h={S}:eval=frame[r];[c][r]overlay={mitte}:eval=frame[v]"
    if art == "leuchten":
        return (f"[s]eq=brightness='0.22*(1+sin(2*PI*t))/2':saturation='1+0.4*(1+sin(2*PI*t))/2':eval=frame,{RUND},"
                f"scale=w='{S}*(1+0.06*sin(2*PI*t))':h=-1:eval=frame[r];[c][r]overlay={mitte}:eval=frame[v]")
    if art == "flackern":
        return (f"[s]eq=brightness='0.10*sin(2*PI*t*7)+0.07*sin(2*PI*t*13)':eval=frame,{RUND},"
                f"scale=w='{S}*(1+0.04*sin(2*PI*t*9))':h=-1:eval=frame[r];[c][r]overlay={mitte}:eval=frame[v]")
    if art == "herz":
        k = "(1+0.13*exp(-pow(t-0.10,2)/0.0015)+0.09*exp(-pow(t-0.32,2)/0.0015))"
        return f"[s]{RUND},scale=w='{S}*{k}':h=-1:eval=frame[r];[c][r]overlay={mitte}:eval=frame[v]"
    if art == "blitzen":
        return (f"[s]eq=brightness='0.35*gt(mod(t,0.5),0.38)+0.2*between(t,0.12,0.18)':eval=frame,{RUND}[r];"
                f"[c][r]overlay={m}:{m}[v]")
    if art == "ding":
        return (f"[s]eq=brightness='0.3*exp(-pow(t-0.15,2)/0.01)':saturation='1+0.6*exp(-pow(t-0.15,2)/0.01)':eval=frame,"
                f"{RUND},scale=w='{S}*(1+0.12*exp(-pow(t-0.15,2)/0.01))':h=-1:eval=frame[r];"
                f"[c][r]overlay={mitte}:eval=frame[v]")
    raise ValueError(art)


def ffmpeg(*args):
    subprocess.run(["ffmpeg", "-v", "error", "-y", *args], check=True)


def statisch(name, symbol):
    ffmpeg("-i", str(SYMBOLE / f"{symbol}.jpg"), "-vf", f"{VORBEREITEN},{RUND}", "-frames:v", "1",
           str(ZIEL / f"{name}.png"))


def animiert(name, symbol, art):
    graph = (f"color=c=black@0:s={L}x{L}:r=20:d=1,format=rgba[c];[0:v]{VORBEREITEN},format=rgba,setpts=N/20/TB[s];"
             f"{bewegung(art)};[v]split[a][b];[a]palettegen=reserve_transparent=1:stats_mode=full[p];"
             f"[b][p]paletteuse=alpha_threshold=128:dither=bayer:bayer_scale=3")
    ffmpeg("-loop", "1", "-framerate", "20", "-t", "1", "-i", str(SYMBOLE / f"{symbol}.jpg"),
           "-filter_complex", graph, "-loop", "0", str(ZIEL / f"{name}.gif"))


def main():
    neu = "--neu" in sys.argv
    ZIEL.mkdir(parents=True, exist_ok=True)
    for name, symbol in STATISCH.items():
        if neu or not (ZIEL / f"{name}.png").exists():
            statisch(name, symbol)
            print(f"  :{name}: ← {symbol}")
    for name, (symbol, art) in ANIMIERT.items():
        if neu or not (ZIEL / f"{name}.gif").exists():
            animiert(name, symbol, art)
            print(f"  :{name}: ← {symbol} ({art}, animiert)")
    # Namensliste der Vorlage ergänzen (Klassensymbole aus SW-821 bleiben vorne)
    # – nur die Zeile „"namen": [...]“ ersetzen, der Rest der Datei bleibt wie er ist
    p = REPO / "dienste/schankraum/grundgeruest.json"
    text = p.read_text(encoding="utf-8")
    namen = json.loads(text)["emojis"]["namen"]
    namen += [n for n in [*STATISCH, *ANIMIERT] if n not in namen]
    zeile = '"namen": ' + json.dumps(namen, ensure_ascii=False)
    text = re.sub(r'"namen": \[[^\]]*\]', lambda _: zeile, text, count=1)
    p.write_text(text, encoding="utf-8")
    print(f"{len(namen)} Emojis in grundgeruest.json")


if __name__ == "__main__":
    main()
