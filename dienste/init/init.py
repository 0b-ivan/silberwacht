#!/usr/bin/env python3
"""init: erzeugt beim ersten Start alle Geheimnisse der Installation und verteilt sie dienstweise.
Speicher: /geheim/geheimnisse.json (je Geheimnis „aktuell“, „vorher“, „seit“ – Grundlage für spätere Rotation).
Verteilung: /geheim/<dienst>/env enthält nur die Variablen dieses Dienstes; jeder Dienst bindet nur seinen Ordner ein
(compose: volume subpath) und lädt die Datei in seinem Entrypoint.
Regeln: Vorhandenes wird nie überschrieben (ein zweiter Lauf ändert nichts). Ein Wert aus der Umgebung (.env) wird nur
bei der Erstellung übernommen. Werte erscheinen nie im Log, nur der Einrichtungsschlüssel (der ist zum Ablesen gedacht)."""
import base64, hashlib, json, os, re, secrets, subprocess, sys, tempfile, time

GEHEIM = os.environ.get("SW_GEHEIM", "/geheim")
AUFTRAEGE = os.environ.get("SW_AUFTRAEGE", "/auftraege")   # gemeinsamer Ordner mit CMS, Verwalter, Welt: einrichtung.offen / einrichtung.fertig
WARTUNG = os.environ.get("SW_WARTUNG_DIR", "/wartung")   # daten/wartung: stand.json/modus.json, schreiben Verwalter (nobody) und Werkzeuge
SCHANKRAUM = os.environ.get("SW_SCHANKRAUM_DIR", "/schankraum")   # daten/schankraum: je Dienst eine Datei mit nur dessen Geheimnissen (env_file in compose.yaml)
STARTPHASE = os.environ.get("SW_STARTPHASE", "1_19")        # Startzeitalter, das der Assistent zuerst anbietet
SPEICHER = os.path.join(GEHEIM, "geheimnisse.json")
LANG = 32                                   # Zeichen je Geheimnis (nur a–z, A–Z, 0–9: sicher in Shell, SQL und URLs)
ALPHABET = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789"
SCHLUESSEL_ALPHABET = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789"   # ohne 0/O/1/I: gut abzulesen

# Abweichende Länge: AzerothCore prüft Spielkonto-Passwörter nur bis 16 Zeichen (AccountMgr::CheckPassword, MAX_PASS_STR)
LAENGE = {"SW_SOAP_PASS": 16}

# Geheimnis -> wird einmal erzeugt
GEHEIMNISSE = ["SW_DB_PASS", "PLAYERMAP_DB_PASS", "REGISTER_DB_PASS", "DASHBOARD_DB_PASS", "CMS_DB_PASS", "SW_SOAP_PASS",
               "SW_SOAP_API_KEY", "SW_VERWALTER_KEY", "SW_TORWACHE_KEY", "DASHBOARD_JWT_SECRET", "DASHBOARD_AGENT_SECRET", "CMS_ADMIN_PASS"]

# Dienst -> {Variable im Dienst: Geheimnis}. Nur was hier steht, bekommt der Dienst. Namen wie die Dienste sie lesen.
DIENSTE = {
    "db":         {"MYSQL_ROOT_PASSWORD": "SW_DB_PASS"},
    "db-users":   {"SW_DB_PASS": "SW_DB_PASS", "PLAYERMAP_DB_PASS": "PLAYERMAP_DB_PASS", "REGISTER_DB_PASS": "REGISTER_DB_PASS",
                   "DASHBOARD_DB_PASS": "DASHBOARD_DB_PASS", "CMS_DB_PASS": "CMS_DB_PASS"},
    "db-setup":   {"SW_DB_PASS": "SW_DB_PASS"},
    "auth":       {"SW_DB_PASS": "SW_DB_PASS"},
    "world":      {"SW_DB_PASS": "SW_DB_PASS"},
    "map":        {"PLAYERMAP_DB_PASS": "PLAYERMAP_DB_PASS"},
    "register":   {"REGISTER_DB_PASS": "REGISTER_DB_PASS"},
    "dashboard":  {"DB_PASSWORD": "DASHBOARD_DB_PASS", "JWT_SECRET": "DASHBOARD_JWT_SECRET", "AGENT_SECRET": "DASHBOARD_AGENT_SECRET",
                   "SOAP_PASS": "SW_SOAP_PASS", "SW_SOAP_API_KEY": "SW_SOAP_API_KEY"},
    "cms":        {"WORDPRESS_DB_PASSWORD": "CMS_DB_PASS", "CMS_SOAP_PASS": "SW_SOAP_PASS", "SW_SOAP_API_KEY": "SW_SOAP_API_KEY",
                   "CMS_ADMIN_PASS": "CMS_ADMIN_PASS"},   # Start-Admin; der Einrichtungsassistent ersetzt ihn
    "soap-api":   {"SOAP_PASS": "SW_SOAP_PASS", "SW_API_KEY": "SW_SOAP_API_KEY"},
    "verwalter":  {"SW_VERWALTER_KEY": "SW_VERWALTER_KEY", "SW_DB_PASS": "SW_DB_PASS", "SW_SOAP_PASS": "SW_SOAP_PASS", "SW_SOAP_API_KEY": "SW_SOAP_API_KEY",
                   "SW_TORWACHE_KEY": "SW_TORWACHE_KEY"},
    "torwache":   {"SW_TORWACHE_KEY": "SW_TORWACHE_KEY"},   # signiert die Aufträge des Verwalters an die Torwache
    "willkommen": {"SW_EINRICHTUNGSSCHLUESSEL": "SW_EINRICHTUNGSSCHLUESSEL"},
    "ki":         {},   # nur der Ordner: der Verwalter legt hier den OpenRouter-Schlüssel aus dem Assistenten ab, Welt und CMS lesen ihn
}
# Die offiziellen Images (mysql, wordpress) lesen <VAR>_FILE und dulden <VAR> daneben nicht: für sie gibt es nur die Einzeldatei, keine env-Zeile.
BESCHREIBBAR = {"ki"}   # Unterordner, in den der Verwalter schreiben darf (OpenRouter-Schlüssel aus dem Assistenten)
NUR_DATEI = {("db", "MYSQL_ROOT_PASSWORD"), ("cms", "WORDPRESS_DB_PASSWORD")}

def b64url(roh): return base64.b64encode(roh).decode().replace("/", "_").replace("+", "-").rstrip("=")

def vapid():
    """Push-Schlüsselpaar (P-256) für den Schankraum: privat = PEM als base64url, öffentlich = die letzten 65 Byte der DER-Fassung."""
    with tempfile.TemporaryDirectory() as t:
        pem = os.path.join(t, "v.pem")
        subprocess.run(["openssl", "ecparam", "-name", "prime256v1", "-genkey", "-noout", "-out", pem], check=True, capture_output=True)
        der = subprocess.run(["openssl", "ec", "-in", pem, "-outform", "DER"], check=True, capture_output=True).stdout
        return b64url(open(pem, "rb").read()), b64url(der[-65:])

# Schankraum-Geheimnisse mit eigener Erzeugung (Name -> Funktion); das Schlüsselpaar kommt aus vapid()
SCHANKRAUM_ERZEUGER = {
    "SW_SCHANKRAUM_RABBIT_PASS": lambda: secrets.token_hex(24), "SW_SCHANKRAUM_S3_PASS": lambda: secrets.token_hex(24),
    "SW_SCHANKRAUM_LK_SECRET": lambda: secrets.token_hex(24), "SW_SCHANKRAUM_TOR": lambda: secrets.token_hex(32),
    "SW_SCHANKRAUM_FILES_KEY": lambda: base64.b64encode(os.urandom(32)).decode(),   # verschlüsselt die Uploads: nie ändern
}
# Datei in daten/schankraum -> {Variable: Geheimnis}; eine Zeile je Variable (env_file von compose)
SCHANKRAUM_DATEIEN = {
    "geheim-backend.env": {"REVOLT__RABBIT__PASSWORD": "SW_SCHANKRAUM_RABBIT_PASS", "REVOLT__FILES__S3__SECRET_ACCESS_KEY": "SW_SCHANKRAUM_S3_PASS",
        "REVOLT__FILES__ENCRYPTION_KEY": "SW_SCHANKRAUM_FILES_KEY", "REVOLT__API__LIVEKIT__NODES__WORLDWIDE__SECRET": "SW_SCHANKRAUM_LK_SECRET",
        "REVOLT__PUSHD__VAPID__PRIVATE_KEY": "SW_SCHANKRAUM_VAPID_PRIV", "REVOLT__PUSHD__VAPID__PUBLIC_KEY": "SW_SCHANKRAUM_VAPID_PUB", "SW_SCHANKRAUM_TOR": "SW_SCHANKRAUM_TOR"},
    "geheim-rabbit.env": {"RABBITMQ_DEFAULT_PASS": "SW_SCHANKRAUM_RABBIT_PASS"},
    "geheim-s3.env": {"MINIO_ROOT_PASSWORD": "SW_SCHANKRAUM_S3_PASS"},
    "geheim-livekit.env": {"LIVEKIT_KEYS": ("schankraum: ", "SW_SCHANKRAUM_LK_SECRET")},
    "geheim-tor.env": {"SW_SCHANKRAUM_TOR": "SW_SCHANKRAUM_TOR"},
}

def zufall(n=LANG, alphabet=ALPHABET): return "".join(secrets.choice(alphabet) for _ in range(n))
def einrichtungsschluessel(): return "-".join(zufall(4, SCHLUESSEL_ALPHABET) for _ in range(4))

def lade():
    try:
        with open(SPEICHER, encoding="utf-8") as f: d = json.load(f)
    except FileNotFoundError: return {"version": 1, "geheimnisse": {}}
    except ValueError: sys.exit(f"FEHLER: {SPEICHER} ist beschädigt – nichts überschrieben. Bitte prüfen, nicht löschen (die Datenbank kennt diese Passwörter).")
    if d.get("version") != 1: sys.exit(f"FEHLER: unbekannte Version {d.get('version')} in {SPEICHER}")
    return d

def speichere(d):
    os.makedirs(GEHEIM, exist_ok=True)
    tmp = SPEICHER + ".neu"
    with open(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), "w", encoding="utf-8") as f: json.dump(d, f, indent=1)
    os.replace(tmp, SPEICHER)

def ergaenze(d):
    """Legt fehlende Geheimnisse an. Gibt die Namen der neu angelegten zurück."""
    neu = []
    for name in GEHEIMNISSE + ["SW_EINRICHTUNGSSCHLUESSEL"]:
        if name in d["geheimnisse"]: continue
        wert = os.environ.get(name) or (einrichtungsschluessel() if name == "SW_EINRICHTUNGSSCHLUESSEL" else zufall(LAENGE.get(name, LANG)))
        d["geheimnisse"][name] = {"aktuell": wert, "vorher": None, "seit": int(time.time()), "aus_env": bool(os.environ.get(name))}
        neu.append(name)
    for name, erzeuger in SCHANKRAUM_ERZEUGER.items():
        if name not in d["geheimnisse"]:
            d["geheimnisse"][name] = {"aktuell": os.environ.get(name) or erzeuger(), "vorher": None, "seit": int(time.time()), "aus_env": bool(os.environ.get(name))}; neu.append(name)
    if "SW_SCHANKRAUM_VAPID_PRIV" not in d["geheimnisse"]:
        priv, pub = vapid()
        for name, wert in (("SW_SCHANKRAUM_VAPID_PRIV", priv), ("SW_SCHANKRAUM_VAPID_PUB", pub)):
            d["geheimnisse"][name] = {"aktuell": wert, "vorher": None, "seit": int(time.time()), "aus_env": False}; neu.append(name)
    return neu

def schreibe_schankraum(d):
    """Schreibt daten/schankraum/geheim-*.env (nur lesbar für den Besitzer des Ordners, damit `docker compose` sie als dieser Benutzer lesen kann)."""
    os.makedirs(SCHANKRAUM, exist_ok=True)
    st = os.stat(SCHANKRAUM)
    for datei, variablen in SCHANKRAUM_DATEIEN.items():
        zeilen = []
        for var, quelle in variablen.items():
            vor, name = quelle if isinstance(quelle, tuple) else ("", quelle)
            wert = vor + d["geheimnisse"][name]["aktuell"]
            zeilen.append(f"{var}={wert}")   # roh bis zum Zeilenende, auch mit Leerzeichen; Anführungszeichen würden mit im Wert landen
        pfad = os.path.join(SCHANKRAUM, datei); tmp = pfad + ".neu"
        with open(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), "w", encoding="utf-8") as f: f.write("\n".join(zeilen) + "\n")
        try: os.chown(tmp, st.st_uid, st.st_gid)
        except OSError: pass
        os.replace(tmp, pfad)

def pruefsumme(code):
    """Wie der Assistent im CMS (sw_ei_norm + sha256): nur Buchstaben und Ziffern, groß."""
    return hashlib.sha256(re.sub(r"[^A-Z0-9]", "", code.upper()).encode()).hexdigest()

def wartung_beschreibbar():
    """Der Verwalter läuft als nobody: ohne offene Rechte kann er auf Linux-Hosts die Wartungsseite nicht schreiben."""
    try: os.makedirs(WARTUNG, exist_ok=True); os.chmod(WARTUNG, 0o777)
    except OSError: pass

BILDARCHIV = os.environ.get("SW_BILDARCHIV_DIR", "/bildarchiv")   # daten/bildarchiv: Bilderpaket, legt der Verwalter (nobody) ab

def bildarchiv_beschreibbar():
    try: os.makedirs(BILDARCHIV, exist_ok=True); os.chmod(BILDARCHIV, 0o777)
    except OSError: pass

def schankraum_signal_ordner():
    """Der Verwalter (nobody) legt dort das Signal ab, auf das die Schankraum-Container warten; die Geheimnisse daneben bleiben unberührt."""
    ordner = os.path.join(SCHANKRAUM, "signal")
    try: os.makedirs(ordner, exist_ok=True); os.chmod(ordner, 0o777)
    except OSError: pass

def oeffne_einrichtung(d, neu):
    """Legt beim allerersten Start einrichtung.offen an: die Website zeigt dann den Assistenten und die Welt wartet.
    Nur wenn der Schlüssel eben erst erzeugt wurde und die Einrichtung nicht schon abgeschlossen ist. Die Website kennt nur die Prüfsumme."""
    offen, fertig = os.path.join(AUFTRAEGE, "einrichtung.offen"), os.path.join(AUFTRAEGE, "einrichtung.fertig")
    if "SW_EINRICHTUNGSSCHLUESSEL" not in neu or os.path.exists(offen) or os.path.exists(fertig): return False
    os.makedirs(AUFTRAEGE, exist_ok=True)
    try: os.chmod(AUFTRAEGE, 0o777)   # CMS (www-data) und Verwalter (nobody) legen hier Aufträge ab bzw. räumen sie weg
    except OSError: pass
    schluessel = d["geheimnisse"]["SW_EINRICHTUNGSSCHLUESSEL"]["aktuell"]
    schreibe(offen, f"hash={pruefsumme(schluessel)}\nphase={STARTPHASE}\nseit={time.strftime('%Y-%m-%dT%H:%M:%S%z')}\n")
    os.chmod(offen, 0o666)
    return True

def schreibe(pfad, inhalt):
    tmp = pfad + ".neu"
    with open(tmp, "w", encoding="utf-8") as f: f.write(inhalt)
    os.chmod(tmp, 0o644); os.replace(tmp, pfad)

def schreibe_dienste(d):
    """Schreibt /geheim/<dienst>/env und je Variable eine Einzeldatei neu (aus dem Speicher). Jeder Dienst bindet nur seinen Ordner ein."""
    for dienst, variablen in DIENSTE.items():
        ordner = os.path.join(GEHEIM, dienst); os.makedirs(ordner, exist_ok=True)
        wert = lambda name: d["geheimnisse"][name]["aktuell"]
        schreibe(os.path.join(ordner, "env"), "".join(f"export {var}='{wert(n)}'\n" for var, n in variablen.items() if (dienst, var) not in NUR_DATEI))
        for var, n in variablen.items(): schreibe(os.path.join(ordner, var), wert(n))   # roher Wert ohne Zeilenumbruch (…_FILE)
        if dienst in BESCHREIBBAR:   # der Verwalter (läuft als nobody) legt hier später selbst Werte ab
            os.chmod(ordner, 0o777); os.chmod(os.path.join(ordner, "env"), 0o666)

if __name__ == "__main__":
    if sys.argv[1:] == ["schluessel"]:   # docker compose run --rm --no-deps init schluessel
        print(lade()["geheimnisse"].get("SW_EINRICHTUNGSSCHLUESSEL", {}).get("aktuell", "noch keiner erzeugt")); sys.exit(0)
    d = lade(); neu = ergaenze(d); speichere(d); schreibe_dienste(d); schreibe_schankraum(d); wartung_beschreibbar(); bildarchiv_beschreibbar(); schankraum_signal_ordner(); geoeffnet = oeffne_einrichtung(d, neu)
    print(f"[init] {len(d['geheimnisse'])} Geheimnisse, {len(neu)} neu angelegt" + (f": {', '.join(neu)}" if neu else " (nichts geändert)"), flush=True)
    print(f"[init] Dienste versorgt: {', '.join(DIENSTE)}", flush=True)
    if geoeffnet: print(f"[init] Einrichtung geöffnet: Website zeigt den Assistenten, die Welt wartet. Schlüssel: http://127.0.0.1:{os.environ.get('SW_WILLKOMMEN_PORT', '8099')} oder  docker compose run --rm --no-deps init schluessel", flush=True)
