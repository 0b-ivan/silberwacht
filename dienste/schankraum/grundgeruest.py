#!/usr/bin/env python3
"""Schankraum (SW-701/717): Haupthalle „Silberwacht“ nach dienste/schankraum/grundgeruest.json anlegen und abgleichen.

Aufrufe:
  python3 dienste/schankraum/grundgeruest.py                        Vorlage ganz anwenden (vom Mac, über docker compose exec)
  python3 dienste/schankraum/grundgeruest.py --abgleich            Nur Gilden, Sperren und Zustand
  python3 /werk/schankraum_grundgeruest.py --dienst               Dauerlauf im Container schankraum-abgleich

- Besitzer der Halle ist der Systemnutzer „Silberwacht“ (Website-ID 0). Seine Sitzung holt das Werkzeug über die
  Anmelde-Route mit dem Tor-Geheimnis (SW_SCHANKRAUM_TOR) – im Dienst aus der Umgebung, vom Mac aus im Caddy-Container.
  Nichts davon wird ausgegeben.
- Vorlage: legt Fehlendes an (Rollen, Kanäle, Kategorien), setzt Farben, Ränge und Rechte. Löscht nichts, außer dem
  Stoat-Startkanal einer gerade neu angelegten Halle. Join-/Leave-Meldungen der Halle werden abgeschaltet.
- Abgleich: Gildenrollen/-kanäle für Gilden mit echten Spielern (Sprache ab „gilde_sprache_ab“ echten Konten),
  Sitzungen gesperrter Spieler beenden, Zustand nach daten/schankraum/zustand.json (Seite „Schankraum“ der Verwaltung).
- Gebietskanäle (Schalter "bruecke_gebiete" in einstellungen.json): je Fraktion ein Textkanal pro Gebiet in den Kategorien
  Allianz/Horde. Sehen und schreiben darf nur die Rolle des Gebiets („A: Dun Morogh“) und die Spielleitung. Der Dienst gibt
  und nimmt diese Rollen alle GEBIET_TAKT Sekunden danach, wo die Charaktere stehen. Gelöscht wird nichts.
- Dienst: Abgleich alle „takt_min“ Minuten; Aufträge der Verwaltung (daten/schankraum/auftrag.json: abgleich, vorlage,
  abmelden) sofort. Einstellungen der Verwaltung (daten/schankraum/einstellungen.json) gehen vor die Vorlage.
- Die ID der Halle steht in daten/schankraum/schankraum.env (SW_SCHANKRAUM_HAUPTHALLE); compose.yaml (Profil schankraum) gibt sie der API.
"""
import datetime
import json
import os
import pathlib
import subprocess
import sys
import time
import traceback
import urllib.error
import urllib.request

REPO = pathlib.Path(os.environ.get("SW_REPO") or pathlib.Path(__file__).resolve().parent.parent.parent)
VORLAGE = REPO / "dienste" / "schankraum" / "grundgeruest.json"
ENVDATEI = REPO / "daten" / "schankraum" / "schankraum.env"
VORLAGE_FERTIG = ENVDATEI.parent / "vorlage-fertig"   # Marke: die Vorlage ist einmal vollständig durchgelaufen
ORDNER = REPO / "daten" / "schankraum"
ZUSTAND, EINSTELLUNGEN, AUFTRAG = ORDNER / "zustand.json", ORDNER / "einstellungen.json", ORDNER / "auftrag.json"

# Im Container (Docker-Netz, Geheimnis in der Umgebung) direkt, vom Mac über Caddy bzw. docker exec
TOR = os.environ.get("SW_SCHANKRAUM_TOR", "")
DIENST = len(TOR) >= 16
API = "http://schankraum-api:14702" if DIENST else "http://127.0.0.1/schankraum/api"
AUTUMN = "http://schankraum-autumn:14704" if DIENST else "http://127.0.0.1/schankraum/autumn"
WEBSITE = "http://web" if DIENST else "http://127.0.0.1"

GEBIET_TAKT = 20        # s: Gebietsrollen nach dem Standort der Charaktere
GEBIET_JE_LAUF = 6      # neue Gebietskanäle je Lauf (die API erlaubt 5 Hallen-Anfragen je 10 s, die Brücke braucht auch welche)
GEBIET_PAUSE = 4        # s: Abstand zwischen zwei neuen Gebietskanälen

# Kanal-/Hallenrechte (crates/core/permissions/src/models/channel.rs)
RECHT = {
    "ManageChannel": 1 << 0, "ManageServer": 1 << 1, "ManagePermissions": 1 << 2, "ManageRole": 1 << 3,
    "ManageCustomisation": 1 << 4, "KickMembers": 1 << 6, "BanMembers": 1 << 7, "TimeoutMembers": 1 << 8,
    "AssignRoles": 1 << 9, "ChangeNickname": 1 << 10, "ManageNicknames": 1 << 11, "ChangeAvatar": 1 << 12,
    "RemoveAvatars": 1 << 13, "ViewChannel": 1 << 20, "ReadMessageHistory": 1 << 21, "SendMessage": 1 << 22,
    "ManageMessages": 1 << 23, "ManageWebhooks": 1 << 24, "InviteOthers": 1 << 25, "SendEmbeds": 1 << 26,
    "UploadFiles": 1 << 27, "Masquerade": 1 << 28, "React": 1 << 29, "Connect": 1 << 30, "Speak": 1 << 31,
    "Video": 1 << 32, "MuteMembers": 1 << 33, "DeafenMembers": 1 << 34, "MoveMembers": 1 << 35, "Listen": 1 << 36,
    "MentionEveryone": 1 << 37, "MentionRoles": 1 << 38, "BypassSlowmode": 1 << 39, "ViewAuditLogs": 1 << 40,
    "UseExternalEmojis": 1 << 41,
}
# Stoat-Vorgabe für Mitglieder einer Halle (DEFAULT_PERMISSION_SERVER)
STANDARD = sum(RECHT[n] for n in (
    "ViewChannel", "ReadMessageHistory", "SendMessage", "InviteOthers", "SendEmbeds", "UploadFiles", "Connect",
    "Speak", "Video", "Listen", "React", "ChangeNickname", "ChangeAvatar"))


class Fehler(Exception):
    pass


def bits(namen):
    return sum(RECHT[n] for n in namen)


def tor_aus_datei() -> str:
    """Tor-Geheimnis vom Mac aus: steht in daten/schankraum/geheim-tor.env (von `init`), nicht mehr in der Umgebung der Container."""
    datei = ORDNER / "geheim-tor.env"
    for zeile in datei.read_text().splitlines() if datei.exists() else []:
        if zeile.startswith("SW_SCHANKRAUM_TOR="):
            return zeile.split("=", 1)[1].strip()
    raise SystemExit(f"Tor-Geheimnis fehlt: {datei} (Stack mit `docker compose up` einmal gestartet?)")


def anfrage(url, methode="GET", daten=None, koepfe=None, roh=None):
    """HTTP mit JSON; wartet bei Ratenbegrenzung (429, retry_after in ms) und versucht es erneut."""
    koerper = roh if roh is not None else (None if daten is None else json.dumps(daten).encode())
    k = {"Content-Type": "application/json"} if roh is None else {}
    k.update(koepfe or {})
    req = urllib.request.Request(url, method=methode, data=koerper, headers=k)
    for _ in range(20):
        try:
            with urllib.request.urlopen(req, timeout=60) as r:
                text = r.read().decode()
                return json.loads(text) if text else None
        except urllib.error.HTTPError as e:
            inhalt = e.read().decode()
            if e.code == 429:
                time.sleep(json.loads(inhalt or "{}").get("retry_after", 1000) / 1000 + 0.2)
                continue
            raise Fehler(f"{methode} {url.split('//', 1)[-1].split('/', 1)[-1]}: HTTP {e.code} {inhalt[:200]}")
    raise Fehler(f"{methode} {url}: Ratenbegrenzung hält an")


def mit_tor(pfad, daten=None, koepfe=None):
    """POST an die API mit dem Tor-Geheimnis (Anmelde- und Sperr-Route, Backend-Patches 0001/0004)."""
    if DIENST:
        return anfrage(API + pfad, "POST", daten if daten is not None else None,
                       {"X-Sw-Schluessel": TOR, **(koepfe or {})}, roh=None if daten is not None else b"")
    kopf = " ".join(f'--header "{k}: {v}"' for k, v in (koepfe or {}).items())
    post = f"--post-data='{json.dumps(daten)}' --header 'Content-Type: application/json'" if daten is not None else "--post-data="
    befehl = (f'IFS= read -r SW_SCHANKRAUM_TOR; wget -q -O- {post} --header "X-Sw-Schluessel: $SW_SCHANKRAUM_TOR" {kopf} '
              f"http://schankraum-api:14702{pfad}")
    aus = subprocess.run(["docker", "compose", "exec", "-T", "web", "sh", "-c", befehl],
                         input=tor_aus_datei() + "\n", cwd=REPO, capture_output=True, text=True, check=True)
    return json.loads(aus.stdout or "null")


def systemsitzung() -> str:
    """Sitzung des Systemnutzers „Silberwacht“ (Website-ID 0)."""
    antwort = mit_tor("/auth/session/silberwacht", koepfe={"X-Sw-Nutzer": "0", "X-Sw-Name": "Silberwacht"})
    if (antwort or {}).get("result") != "Success":
        raise Fehler(f"Systemnutzer nicht angemeldet: {(antwort or {}).get('result')}")
    return antwort["token"]


def website() -> dict:
    """Gilden mit echten Spielern und gesperrte Website-IDs (sw_sr_abgleich() in features/schankraum.php)."""
    if DIENST:
        return anfrage(WEBSITE + "/wp-json/sw/v1/schankraum-abgleich", koepfe={"X-Sw-Schluessel": TOR})
    aus = subprocess.run(["docker", "compose", "exec", "-T", "cms", "wp", "--allow-root", "--path=/var/www/html", "eval",
                          "echo json_encode(sw_sr_abgleich());"], cwd=REPO, capture_output=True, text=True, check=True)
    return json.loads(aus.stdout.strip().splitlines()[-1])


def abmelden(nutzer) -> int:
    """Alle Sitzungen dieser Website-IDs beenden (gesperrte Spieler, Knopf in der Verwaltung)."""
    return int(mit_tor("/auth/session/silberwacht/sperren", {"nutzer": [int(n) for n in nutzer]}) or 0) if nutzer else 0


class Api:
    def __init__(self, token):
        self.token = token

    def __call__(self, methode, pfad, daten=None):
        return anfrage(API + pfad, methode, daten, {"x-session-token": self.token})

    def hochladen(self, ablage, datei) -> str:
        """Datei an den Datei-Dienst (autumn), liefert die Datei-ID."""
        grenze = "swgrenze7f3a"
        koerper = (f"--{grenze}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{datei.name}\"\r\n"
                   f"Content-Type: {'image/gif' if datei.suffix == '.gif' else 'image/png'}\r\n\r\n").encode() + datei.read_bytes() + f"\r\n--{grenze}--\r\n".encode()
        # Der Datei-Dienst startet nach dem Anlegen der Ablage und braucht beim ersten Start etwas länger als die API: bis zu 2 Minuten erneut versuchen
        for versuch in range(24):
            try:
                return anfrage(f"{AUTUMN}/{ablage}", "POST", koepfe={
                    "x-session-token": self.token, "Content-Type": f"multipart/form-data; boundary={grenze}"}, roh=koerper)["id"]
            except urllib.error.URLError as e:
                if versuch == 23 or not isinstance(getattr(e, "reason", None), OSError): raise
                time.sleep(5)


def haupthalle_id():
    if ENVDATEI.exists():
        for zeile in ENVDATEI.read_text().splitlines():
            if zeile.startswith("SW_SCHANKRAUM_HAUPTHALLE="):
                return zeile.split("=", 1)[1].strip()
    return ""


def merken(hid):
    ENVDATEI.parent.mkdir(exist_ok=True)
    ENVDATEI.write_text(f"# dienste/schankraum/grundgeruest.py – ID der Haupthalle (nicht geheim)\nSW_SCHANKRAUM_HAUPTHALLE={hid}\n")


def lesen(datei, vorgabe):
    try:
        return json.loads(datei.read_text())
    except (OSError, ValueError):
        return vorgabe


def schreiben(datei, daten):
    ORDNER.mkdir(parents=True, exist_ok=True)
    tmp = datei.with_suffix(".tmp")
    tmp.write_text(json.dumps(daten, ensure_ascii=False, indent=1))
    tmp.replace(datei)


def einstellungen() -> dict:
    """Vorlage + Einstellungen der Verwaltung (gehen vor)."""
    v = json.loads(VORLAGE.read_text())
    e = lesen(EINSTELLUNGEN, {})
    v["gilde_sprache_ab"] = int(e.get("gilde_sprache_ab", v.get("gilde_sprache_ab", 5)))
    v["takt_min"] = max(1, int(e.get("takt_min", v.get("takt_min", 10))))
    return v


def vorlage(api, v):
    """Halle, Rollen und feste Kanäle nach der Vorlage; danach der Abgleich."""
    hid = haupthalle_id()
    neu = False
    halle = None
    if hid:
        try:
            halle = api("GET", f"/servers/{hid}")
        except Fehler:
            hid = ""
    if not hid:
        erg = api("POST", "/servers/create", {"name": v["halle"], "description": v["beschreibung"]})
        halle, hid, neu = erg["server"], erg["server"]["_id"], True
        print(f"Halle angelegt: {hid}")
        merken(hid)
    else:
        print(f"Halle vorhanden: {hid}")

    # Halle: Name, Beschreibung, Symbol (Wappen der Website, SW-702), keine Join-/Leave-Meldungen
    halle_neu = {"name": v["halle"], "description": v["beschreibung"], "remove": ["SystemMessages"]}
    if not (halle.get("icon") or {}).get("_id") and v.get("symbol"):
        halle_neu["icon"] = api.hochladen("icons", REPO / v["symbol"])
        print("  Symbol gesetzt")
    api("PATCH", f"/servers/{hid}", halle_neu)
    api("PUT", f"/servers/{hid}/permissions/default", {"permissions": STANDARD & ~bits(v["standard_verbieten"])})

    # Rollen
    halle = api("GET", f"/servers/{hid}")
    rollen = {r["name"]: rid for rid, r in (halle.get("roles") or {}).items()}
    for r in v["rollen"]:
        if r["name"] not in rollen:
            rollen[r["name"]] = api("POST", f"/servers/{hid}/roles", {"name": r["name"], "rank": r["rang"]})["id"]
            print(f"  Rolle angelegt: {r['name']}")
        rid = rollen[r["name"]]
        api("PATCH", f"/servers/{hid}/roles/{rid}", {"colour": r["farbe"], "hoist": r["oben"]})
        api("PUT", f"/servers/{hid}/permissions/{rid}", {"permissions": {"allow": bits(r["rechte"]), "deny": 0}})

    # Kanäle je Kategorie (Zuordnung über Kategorie + Name + Art, Kanäle anderer Herkunft bleiben unberührt)
    startkanaele = list(halle.get("channels") or [])
    vorhanden = kanaele(api, halle)
    kategorien = []
    for i, kat in enumerate(v["kategorien"]):
        ids = []
        for k in kat["kanaele"]:
            cid = vorhanden.get((kat["titel"], k["name"], k["art"]))
            if not cid and k.get("alt") and vorhanden.get((kat["titel"], k["alt"], k["art"])):   # SW-774: umbenannt (Verlauf bleibt)
                cid = vorhanden[(kat["titel"], k["alt"], k["art"])]
                api("PATCH", f"/channels/{cid}", {"name": k["name"], "description": k.get("beschreibung", "")})
                print(f"  Kanal umbenannt: {kat['titel']} / {k['alt']} → {k['name']}")
            if not cid:
                cid = api("POST", f"/servers/{hid}/channels",
                          {"type": k["art"], "name": k["name"], "description": k.get("beschreibung", "")})["_id"]
                print(f"  Kanal angelegt: {kat['titel']} / {k['name']}")
            ids.append(cid)
            if k["art"] == "Voice":   # SW-706: höchstens N gleichzeitig (Upload von wow-01 ~27 Mbit/s, Video verteilt LiveKit an jeden)
                api("PATCH", f"/channels/{cid}", {"voice": {"max_users": k.get("max", v.get("sprache_max", 8))}})
            # Sichtbarkeit: „nur“ = nur diese Rollen sehen den Kanal; „nur_lesen“ = schreiben nur Spielleitung
            verbot = (RECHT["ViewChannel"] if kat.get("nur") else 0) | (RECHT["SendMessage"] if k.get("nur_lesen") else 0)
            api("PUT", f"/channels/{cid}/permissions/default", {"permissions": {"allow": 0, "deny": verbot}})
            for rname in kat.get("nur", []):
                api("PUT", f"/channels/{cid}/permissions/{rollen[rname]}",
                    {"permissions": {"allow": RECHT["ViewChannel"], "deny": 0}})
            if k.get("nur_lesen"):
                api("PUT", f"/channels/{cid}/permissions/{rollen['Spielleitung']}",
                    {"permissions": {"allow": RECHT["SendMessage"], "deny": 0}})
        # Kanäle anderer Herkunft (Gebietskanäle, von Hand angelegte) bleiben in ihrer Kategorie
        ids += [c for k in halle.get("categories") or [] if k["title"] == kat["titel"] for c in k["channels"] if c not in ids]
        kategorien.append({"id": f"sw{i:02d}", "title": kat["titel"], "channels": ids})
    gilden = next((k for k in halle.get("categories") or [] if k["title"] == v["gilden_kategorie"]), None)
    api("PATCH", f"/servers/{hid}", {"categories": kategorien + ([gilden] if gilden else [])})

    # Stoat-Startkanal („General“) nur bei einer gerade angelegten Halle entfernen
    if neu:
        eigene = {c for kat in kategorien for c in kat["channels"]}
        for cid in startkanaele:
            if cid not in eigene:
                api("DELETE", f"/channels/{cid}")
    emojis(api, v, hid)
    merken(hid)
    return abgleich(api, v, voll=True)


def emojis(api, v, hid=None):
    """SW-821: eigene Emojis der Halle (Klassensymbole) – legt nur fehlende an, ändert und löscht nichts."""
    e = v.get("emojis") or {}
    hid = hid or haupthalle_id()
    if not e.get("namen") or not hid:
        return
    da = {x.get("name") for x in api("GET", f"/servers/{hid}/emojis") or []}
    for name in e["namen"]:
        if name in da:
            continue
        datei = REPO / e["ordner"] / f"{name}.png"
        if not datei.exists():   # SW-828: animierte Emojis als GIF
            datei = datei.with_suffix(".gif")
        fid = api.hochladen("emojis", datei)
        api("PUT", f"/custom/emoji/{fid}", {"name": name, "parent": {"type": "Server", "id": hid}})
        print(f"  Emoji angelegt: :{name}:")


def kanaele(api, halle, nur_titel=None):
    """(Kategorie, Name, Art) → Kanal-ID der Kanäle in Kategorien."""
    aus = {}
    for kat in halle.get("categories") or []:
        if nur_titel and kat["title"] != nur_titel:
            continue
        for cid in kat["channels"]:
            k = api("GET", f"/channels/{cid}")
            aus[(kat["title"], k.get("name"), "Voice" if "voice" in k else "Text")] = cid
    return aus


def abgleich(api, v, voll=False):
    """Gilden (Rollen + Kanäle), gesperrte Spieler abmelden, Zustand schreiben. voll = Rechte auch alter Kanäle setzen."""
    hid = haupthalle_id()
    if not hid:
        raise Fehler("Keine Haupthalle – erst die Vorlage anwenden")
    halle = api("GET", f"/servers/{hid}")
    rollen = {r["name"]: rid for rid, r in (halle.get("roles") or {}).items()}
    gk = v["gilden_kategorie"]
    vorhanden = kanaele(api, halle, gk)
    ids = list(vorhanden.values())     # aufgelöste Gilden bleiben, nichts wird gelöscht
    stand = website()
    neu = []
    for g in stand["gilden"]:
        rname = ("Gilde " + g["name"])[:32]
        if rname not in rollen:
            rollen[rname] = api("POST", f"/servers/{hid}/roles", {"name": rname})["id"]
            neu.append(rname)
        arten = ["Text"] + (["Voice"] if g["echte"] >= v["gilde_sprache_ab"] else [])
        for art in arten:
            cid = vorhanden.get((gk, g["name"][:32], art))
            frisch = not cid
            if frisch:
                cid = api("POST", f"/servers/{hid}/channels",
                          {"type": art, "name": g["name"][:32], "description": f"Nur für die Gilde {g['name']}."})["_id"]
                vorhanden[(gk, g["name"][:32], art)] = cid
                ids.append(cid)
                neu.append(f"{gk} / {g['name']} ({art})")
            if art == "Voice" and (frisch or voll):   # SW-706: Obergrenze wie in der Haupthalle
                api("PATCH", f"/channels/{cid}", {"voice": {"max_users": v.get("sprache_max", 8)}})
            if frisch or voll:
                api("PUT", f"/channels/{cid}/permissions/default", {"permissions": {"allow": 0, "deny": RECHT["ViewChannel"]}})
                api("PUT", f"/channels/{cid}/permissions/{rollen[rname]}",
                    {"permissions": {"allow": RECHT["ViewChannel"], "deny": 0}})
    kats = [k for k in halle.get("categories") or [] if k["title"] != gk]
    alt = next((k["channels"] for k in halle.get("categories") or [] if k["title"] == gk), [])
    if ids and ids != alt:
        api("PATCH", f"/servers/{hid}", {"categories": kats + [{"id": "swgl", "title": gk, "channels": ids}]})
    for n in neu:
        print(f"  angelegt: {n}")

    # Gesperrte Spieler: Sitzungen beenden (neue verhindert schon das Website-Tor)
    beendet = abmelden(stand["gesperrt"])

    # Zustand für die Verwaltung
    mitglieder = api("GET", f"/servers/{hid}/members?exclude_offline=false") or {}
    nutzer = [u for u in mitglieder.get("users", []) if u.get("username") != "Silberwacht"]
    z = {
        "zeit": datetime.datetime.now().astimezone().isoformat(timespec="seconds"),
        "halle": {"id": hid, "name": halle.get("name"), "kanaele": len(halle.get("channels") or []),
                  "rollen": len(halle.get("roles") or {})},
        "mitglieder": len(nutzer),
        "online": sum(1 for u in nutzer if u.get("online")),
        # SW-704: Gilden-ID ↔ Chat-Kanal für die Brücke (dienste/schankraum/bruecke.py)
        "gilden": [{"id": g.get("id"), "name": g["name"], "echte": g["echte"],
                    "sprache": g["echte"] >= v["gilde_sprache_ab"],
                    "kanal": vorhanden.get((gk, g["name"][:32], "Text"), "")} for g in stand["gilden"]],
        "gesperrt": len(stand["gesperrt"]),
        "gesperrt_ids": [int(n) for n in stand["gesperrt"]],
        "abgemeldet": beendet,
        "neu": neu,
        "einstellungen": {"gilde_sprache_ab": v["gilde_sprache_ab"], "takt_min": v["takt_min"]},
        "fehler": "",
    }
    if ORDNER.exists() or DIENST:
        schreiben(ZUSTAND, {**lesen(ZUSTAND, {}), **z})
    print(f"Abgleich: {z['mitglieder']} Mitglieder ({z['online']} online), {len(z['gilden'])} Gilden, "
          f"{beendet} Sitzungen gesperrter Spieler beendet")
    return z


def gebiete(api) -> bool:
    """Gebietskanäle anlegen (höchstens GEBIET_JE_LAUF) und die Gebietsrollen nach dem Standort der Charaktere setzen.
    True, wenn noch Kanäle fehlen."""
    hid = haupthalle_id()
    stand = anfrage(WEBSITE + "/wp-json/sw/v1/schankraum-gebiete", koepfe={"X-Sw-Schluessel": TOR})
    da = {(g["fraktion"], g["zone"]): g for g in lesen(ZUSTAND, {}).get("gebiete") or []}
    fehlt = [g for g in stand["gebiete"] if (g["fraktion"], g["zone"]) not in da]
    if fehlt:
        halle = api("GET", f"/servers/{hid}?include_channels=true")
        rollen = {r["name"]: rid for rid, r in (halle.get("roles") or {}).items()}
        kats = halle.get("categories") or []
        texte = {k["_id"]: k["name"] for k in halle["channels"] if "voice" not in k and k.get("channel_type") == "TextChannel"}
        for nr, g in enumerate(fehlt[:GEBIET_JE_LAUF]):
            if nr:
                time.sleep(GEBIET_PAUSE)
            kat = next(k for k in kats if k["title"] == ("Allianz", "Horde")[g["fraktion"]])
            rname = f"{'AH'[g['fraktion']]}: {g['name']}"[:32]
            rid = rollen.get(rname) or api("POST", f"/servers/{hid}/roles", {"name": rname})["id"]
            text = f"Allgemein – {g['name']} ({kat['title']}): wie im Spiel für alle, die gerade dort sind."
            cid = next((k["_id"] for k in halle["channels"] if k.get("description") == text), "")   # schon da (Abbruch, zustand.json verloren)
            if not cid:
                cid = api("POST", f"/servers/{hid}/channels", {"type": "Text", "name": g["name"][:32], "description": text})["_id"]
            if cid not in kat["channels"]:
                kat["channels"].append(cid)
            texte[cid] = g["name"][:32]
            api("PUT", f"/channels/{cid}/permissions/default", {"permissions": {"allow": 0, "deny": RECHT["ViewChannel"]}})
            for r in (rid, rollen["Spielleitung"]):
                api("PUT", f"/channels/{cid}/permissions/{r}", {"permissions": {"allow": RECHT["ViewChannel"], "deny": 0}})
            da[(g["fraktion"], g["zone"])] = {**g, "kanal": cid, "rolle": rid}
            print(f"  Gebietskanal: {kat['title']} / {g['name']}")
        # feste Kanäle zuerst, Gebiete dahinter nach Namen
        gebiet_ids = {g["kanal"] for g in da.values()}
        for k in kats:
            k["channels"] = [c for c in k["channels"] if c not in gebiet_ids] + sorted(
                (c for c in k["channels"] if c in gebiet_ids), key=lambda c: texte.get(c, "").translate(str.maketrans("ÄÖÜäöü", "AOUaou")))
        api("PATCH", f"/servers/{hid}", {"categories": kats})
        schreiben(ZUSTAND, {**lesen(ZUSTAND, {}), "gebiete": list(da.values())})

    # Rollen: nur Gebietsrollen anfassen, alle anderen bleiben
    rolle = {f"{fr}:{zone}": g["rolle"] for (fr, zone), g in da.items()}
    alle = set(rolle.values())
    orte = stand["orte"] or {}
    chat = {}
    nutzer = [int(n) for n in orte]
    for i in range(0, len(nutzer), 200):
        chat.update((mit_tor("/auth/session/silberwacht/zuordnung", {"chat": [], "nutzer": nutzer[i:i + 200]}) or {}).get("nutzer") or {})
    soll = {chat[n]: {rolle[o] for o in liste if o in rolle} for n, liste in orte.items() if chat.get(n)}
    for m in (api("GET", f"/servers/{hid}/members") or {}).get("members", []):
        uid, hat = m["_id"]["user"], set(m.get("roles") or [])
        neu = hat - alle | soll.get(uid, set())
        if neu != hat:
            api("PATCH", f"/servers/{hid}/members/{uid}", {"roles": sorted(neu)})
    return len(fehlt) > GEBIET_JE_LAUF


def auftrag_ausfuehren(api, v, a):
    art = a.get("art")
    if art == "vorlage":
        vorlage(api, v)
    elif art == "abgleich":
        abgleich(api, v)
    elif art == "abmelden":
        n = abmelden(a.get("nutzer") or [])
        print(f"Abgemeldet: {n} Konten")
        schreiben(ZUSTAND, {**lesen(ZUSTAND, {}), "letzter_auftrag": {**a, "ergebnis": f"{n} Konten abgemeldet"}})
        return
    else:
        raise Fehler(f"Unbekannter Auftrag {art!r}")
    schreiben(ZUSTAND, {**lesen(ZUSTAND, {}), "letzter_auftrag": {**a, "ergebnis": "erledigt"}})


def dienst():
    """Dauerlauf: Abgleich im Takt, Aufträge der Verwaltung sofort. Fehler landen im Zustand, der Dienst läuft weiter."""
    print("schankraum-abgleich läuft", flush=True)
    naechster = naechste_gebiete = 0.0
    gebiet_fehler = ""
    api = None
    while True:
        a = lesen(AUFTRAG, None) if AUFTRAG.exists() else None
        if a is not None:
            AUFTRAG.unlink(missing_ok=True)
        if a is not None or time.time() >= naechster:
            v = einstellungen()
            fehler = False
            try:
                api = api or Api(systemsitzung())
                if a is not None:
                    print(f"Auftrag: {a.get('art')} von {a.get('von', '?')}", flush=True)
                    auftrag_ausfuehren(api, v, a)
                else:
                    if not haupthalle_id() or not VORLAGE_FERTIG.exists():   # frische Installation: Haupthalle mit Kanälen, Rollen und Emojis; bei Abbruch (API startet neu) wiederholen
                        print("Haupthalle unvollständig – wende die Vorlage an", flush=True)
                        vorlage(api, v)
                        VORLAGE_FERTIG.write_text(datetime.datetime.now().astimezone().isoformat(timespec="seconds") + "\n")
                        print("Haupthalle fertig. Der Verwalter startet die API einmal neu, damit sie die ID übernimmt.", flush=True)
                    abgleich(api, v)
            except Exception as e:  # Sitzung weg, API/Website kurz aus …: im Zustand zeigen, nächster Takt versucht es neu
                api = None; fehler = True
                meldung = str(e) if isinstance(e, Fehler) else traceback.format_exc(limit=3)
                print(f"Fehler: {meldung}", flush=True)
                schreiben(ZUSTAND, {**lesen(ZUSTAND, {}), "fehler": meldung[:500],
                                    "fehler_zeit": datetime.datetime.now().astimezone().isoformat(timespec="seconds")})
            sys.stdout.flush()
            # Nach einem Fehler (API startet noch) schon in 30 Sekunden wieder, sonst im Takt
            naechster = time.time() + (30 if fehler else v["takt_min"] * 60)
        if VORLAGE_FERTIG.exists() and time.time() >= naechste_gebiete and lesen(EINSTELLUNGEN, {}).get("bruecke_gebiete"):
            naechste_gebiete = time.time() + GEBIET_TAKT
            try:
                api = api or Api(systemsitzung())
                if gebiete(api):
                    naechste_gebiete = 0.0
                gebiet_fehler = ""
            except Exception as e:
                api = None
                meldung = str(e) if isinstance(e, Fehler) else traceback.format_exc(limit=3)
                if meldung != gebiet_fehler:      # derselbe Fehler nur einmal ins Protokoll
                    print(f"Fehler (Gebiete): {meldung}", flush=True)
                gebiet_fehler = meldung
            sys.stdout.flush()
        time.sleep(5)


def main():
    if "--dienst" in sys.argv:
        return dienst()
    try:
        v = einstellungen()
        api = Api(systemsitzung())
        if "--abgleich" in sys.argv:
            abgleich(api, v)
        elif "--emojis" in sys.argv:
            emojis(api, v)
        else:
            vorlage(api, v)
    except Fehler as e:
        sys.exit(str(e))


if __name__ == "__main__":
    main()
