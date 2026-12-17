#!/usr/bin/env python3
"""Verwalter: der eine Ort für alles, was im Stack von selbst oder auf Knopfdruck läuft (Zeitplan, Aufbewahrung, Client-Neustart,
Plattenwarnung). Jeder Lauf steht im Protokoll (GET /lauf), jede Aufgabe hat einen Schalter (POST /zeitplan/<name>).
REST/JSON wie soap-api, nur Standardbibliothek, kein Host-Port. Schlüssel: Header Authorization: Bearer <SW_VERWALTER_KEY>."""
import hashlib, hmac, json, os, re, shutil, socket, sqlite3, subprocess, sys, threading, time, urllib.error, urllib.request
from contextlib import nullcontext
from datetime import datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))   # -I schaltet den Skriptordner ab; einrichtung.py liegt daneben
import einrichtung
import erweiterung
import stream
import bildarchiv
import plan

DATEN = os.environ.get("SW_DATEN", "/daten")          # eingebundene Ordner: sicherungen, nullpunkt, stream
ZUSTAND = os.environ.get("SW_ZUSTAND", "/zustand")    # eigener Zustand (Einstellungen, Protokoll)
SCHLUESSEL = os.environ.get("SW_VERWALTER_KEY", "")
WEBHOOK = os.environ.get("SW_DISCORD_WEBHOOK", "")
ANSCHLUSS = int(os.environ.get("SW_API_PORT", "8080"))
TAKT = int(os.environ.get("SW_TAKT", "10"))           # Sekunden zwischen den Prüfungen des Zeitplans (Wächter und Countdowns brauchen 10 s)

DB_HOST = os.environ.get("SW_DB_HOST", "db")
DB_PASS = os.environ.get("SW_DB_PASS", "")
SOAP_USER = os.environ.get("SW_SOAP_USER", "SOAPADMIN")
SOAP_PASS = os.environ.get("SW_SOAP_PASS", "")
AUFTRAEGE = os.environ.get("SW_AUFTRAEGE", "/auftraege")   # Aufträge und Zustand des Einrichtungsassistenten (gemeinsam mit CMS, init, Welt)
WELT = os.environ.get("SW_WELT", "/welt")                   # Welt-Daten (nur lesen: Wegenetz zählen)
KAPITEL = os.environ.get("SW_KAPITEL", "/wissen/Kapitel.lua")
EINSTELLUNGEN = os.environ.get("SW_EINSTELLUNGEN", "/einstellungen")   # daten/einstellungen: Werte aus dem Assistenten, die Dienste beim Start laden
KI = os.environ.get("SW_KI", "/ki")                                    # Volumen-Unterordner ki: OpenRouter-Schlüssel (nur Verwalter schreibt, Welt und CMS lesen)
SOAP_API = os.environ.get("SW_SOAP_API_URL", "http://soap-api:8080")
SOAP_API_KEY = os.environ.get("SW_SOAP_API_KEY", "")
REDIS_HOST = os.environ.get("SW_REDIS_HOST", "redis")   # Objekt-Cache der Website (Präfix cms:), nach dem Einspielen von acore_cms leeren   # Neustart/Ansagen beim Zeitalterwechsel
INDEX = os.environ.get("SW_INDEX_DIR", "/index")                      # daten/wissen: Wissensindex „Fragt Cain“ (das CMS liest ihn)
SKRIPTE = os.environ.get("SW_WISSEN_SKRIPTE", os.path.join(os.path.dirname(os.path.abspath(__file__)), "wissen"))
ALMANACH_TAGE = int(os.environ.get("SW_ALMANACH_TAGE", "7"))               # Almanach-Seiten höchstens so alt (Auktionshaus-Waren ändern sich)
WISSEN_SCHWELLE = int(os.environ.get("SW_WISSEN_SCHWELLE", "80"))      # Treffer@8 in Prozent
CRON_URL = os.environ.get("SW_CRON_URL", "http://web/wp-cron.php?doing_wp_cron")   # WP-Cron der Website (Ruhm, Zeitung, Zeitalter-Abschluss …)
CHARNEWS_URL = os.environ.get("SW_CHARNEWS_URL", "http://web/charnews")   # Nachrichten der Charakterauswahl (dienste/cms/features/werkstatt.php)
WARTEZEIT = float(os.environ.get("SW_WELT_WARTEZEIT", "600"))          # so lange wartet der Abschluss auf die Welt
TORWACHE = os.environ.get("SW_TORWACHE_DIR", "/torwache")            # daten/torwache: Aufträge an die Torwache, ihr Zustand
TORWACHE_KEY = os.environ.get("SW_TORWACHE_KEY", "")
WARTUNG = os.environ.get("SW_WARTUNG_DIR", "/wartung")             # daten/wartung: stand.json/modus.json der Wartungsseite (Caddy liest)
SCHANKRAUM = os.environ.get("SW_SCHANKRAUM_DIR", "/schankraum")   # daten/schankraum (nur lesen): sind die Schankraum-Geheimnisse da?

def jetzt(): return int(time.time())
def log(text): print(datetime.now().strftime("%F %T"), text, flush=True)

class Fehler(Exception):
    def __init__(s, code, text): super().__init__(text); s.code, s.text = code, text

# ---- Zustand (SQLite): Einstellungen und Protokoll -------------------------------------------------------------------
_sperre = threading.Lock()
def db():
    os.makedirs(ZUSTAND, exist_ok=True)
    c = sqlite3.connect(os.path.join(ZUSTAND, "verwalter.db"), timeout=10)
    c.execute("CREATE TABLE IF NOT EXISTS einstellung (name TEXT PRIMARY KEY, wert TEXT NOT NULL)")
    c.execute("CREATE TABLE IF NOT EXISTS lauf (id INTEGER PRIMARY KEY, job TEXT, start INTEGER, ende INTEGER, ok INTEGER, text TEXT, trocken INTEGER)")
    return c
def einstellung(name, vorgabe):
    with db() as c:
        z = c.execute("SELECT wert FROM einstellung WHERE name=?", (name,)).fetchone()
    return z[0] if z else str(vorgabe)
def setze(name, wert):
    with db() as c: c.execute("INSERT INTO einstellung VALUES (?,?) ON CONFLICT(name) DO UPDATE SET wert=excluded.wert", (name, str(wert)))

# ---- Aufgaben ---------------------------------------------------------------------------------------------------------
def sicherung(trocken):
    """Sichert die Datenbanken über das Netz (kein Docker nötig): ein Ordner daten/sicherungen/db-<Zeit>/ mit einer .sql.gz je Datenbank.
    Gesichert wird alles, was sich im Spiel ändert (acore_auth, acore_characters, acore_playerbots, acore_cms, acore_dashboard, guc_spieler,
    sw_spieler) und in acore_world nur die eigenen Tabellen sw_* ohne die neu erzeugbaren (Almanach, Wissen). Die Welt-Grunddaten kommen bei
    Bedarf aus dbimport zurück. NICHT enthalten: die Volumes der Website (Uploads) und der KI-Begleiter. Die Aufbewahrung räumt alte Sicherungen weg."""
    dbs = [d[0] for d in sql("SHOW DATABASES") if d[0] in SPIEL_DBS]
    welt = [t[0] for t in sql("SELECT table_name FROM information_schema.tables WHERE table_schema='acore_world' AND table_name LIKE 'sw\\_%' "
                              "AND table_name NOT LIKE 'sw\\_wdb\\_%' AND table_name NOT LIKE 'sw\\_wissen%'")]
    if not dbs: return "warten: Datenbanken noch nicht angelegt"
    if trocken: return f"würde {len(dbs)} Datenbanken und {len(welt)} Tabellen aus acore_world sichern"
    ziel = os.path.join(DATEN, "sicherungen", "db-" + time.strftime("%Y%m%d-%H%M"))
    return dumpen(ziel, [(d, [d]) for d in dbs] + ([("acore_world-sw", ["acore_world"] + welt)] if welt else []))

SPIEL_DBS = ("acore_auth", "acore_characters", "acore_playerbots", "acore_cms", "acore_dashboard", "sw_spieler")
def dumpen(ziel, arbeit):
    """Schreibt je Eintrag (Dateiname, mysqldump-Argumente) eine .sql.gz nach <ziel>/ (erst .tmp, dann umbenennen)."""
    dump = shutil.which("mariadb-dump") or shutil.which("mysqldump") or sys.exit("kein Dump-Programm im Image")
    tmp = ziel + ".tmp"
    shutil.rmtree(tmp, ignore_errors=True); os.makedirs(tmp)
    gesamt = 0
    for name, argumente in arbeit:
        datei = os.path.join(tmp, name + ".sql.gz")
        with open(datei, "wb") as f:
            d = subprocess.Popen([dump, "-h", DB_HOST, "-uroot", "--skip-ssl-verify-server-cert", "--single-transaction", "--routines", "--events",
                                  "--default-character-set=utf8mb4", *argumente], stdout=subprocess.PIPE, stderr=subprocess.PIPE, env={**os.environ, "MYSQL_PWD": DB_PASS})
            g = subprocess.Popen(["gzip", "-c"], stdin=d.stdout, stdout=f); d.stdout.close(); g.wait(); fehler = d.stderr.read().decode("utf-8", "replace"); d.wait()
        if d.returncode or g.returncode:
            shutil.rmtree(tmp, ignore_errors=True); raise RuntimeError(f"{name}: Dump fehlgeschlagen: " + (fehler.strip().splitlines() or ["?"])[-1])
        gesamt += os.path.getsize(datei)
    os.rename(tmp, ziel)
    return f"{len(arbeit)} Dateien nach {os.path.basename(ziel)} ({gesamt // 1048576} MB)"

def vollsicherung(ziel):
    """Für den Zeitalterwechsel: alle Spiel-Datenbanken und die ganze acore_world (das Progressions-SQL landet dort)."""
    dbs = [d[0] for d in sql("SHOW DATABASES") if d[0] in SPIEL_DBS + ("acore_world",)]
    return dumpen(ziel, [(d, [d]) for d in dbs])

def einspielen(ordner):
    """Spielt jede <db>.sql.gz aus <ordner> neu ein (Datenbank leeren, Zeichensatz behalten). Nur bei angehaltener Welt."""
    client = shutil.which("mariadb") or shutil.which("mysql") or sys.exit("kein MySQL-Client im Image")
    dateien = sorted(n for n in os.listdir(ordner) if n.endswith(".sql.gz") and n[:-7] in SPIEL_DBS + ("acore_world",))
    if not dateien: raise RuntimeError(f"keine Datenbanken in {os.path.basename(ordner)}")
    for n in dateien:
        name = n[:-7]
        zs = sql(f"SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '{name}'")
        zs = zs[0] if zs else ["utf8mb4", "utf8mb4_unicode_ci"]
        sql(f"DROP DATABASE IF EXISTS `{name}`; CREATE DATABASE `{name}` DEFAULT CHARACTER SET {zs[0]} COLLATE {zs[1]}")
        with open(os.path.join(ordner, n), "rb") as f:
            g = subprocess.Popen(["gzip", "-dc"], stdin=f, stdout=subprocess.PIPE)
            m = subprocess.run([client, "-h", DB_HOST, "-uroot", "--skip-ssl-verify-server-cert", name], stdin=g.stdout,
                               env={**os.environ, "MYSQL_PWD": DB_PASS}, capture_output=True, text=True)
            g.stdout.close(); g.wait()
        if m.returncode or g.returncode:
            raise RuntimeError(f"{name}: Einspielen fehlgeschlagen: " + ((m.stderr or "").strip().splitlines() or ["?"])[-1])
    text = f"{len(dateien)} Datenbanken eingespielt ({', '.join(d[:-7] for d in dateien)})"
    if "acore_cms.sql.gz" in dateien: text += "; " + cms_cache_leeren()
    return text

def cms_cache_leeren():
    """Löscht die Website-Schlüssel (cms:*) im gemeinsamen Redis – sonst zeigt die Website nach dem Einspielen alte Werte.
    Welt und Brücke behalten ihre Schlüssel. Ein Befehl (EVAL) über das Redis-Protokoll, ohne Zusatzpaket."""
    skript = "local n=0 for _,k in ipairs(redis.call('KEYS', ARGV[1])) do redis.call('UNLINK', k) n=n+1 end return n"
    teile = ["EVAL", skript, "0", "cms:*"]
    befehl = f"*{len(teile)}\r\n" + "".join(f"${len(t.encode())}\r\n{t}\r\n" for t in teile)
    try:
        with socket.create_connection((REDIS_HOST, 6379), timeout=10) as c:
            c.sendall(befehl.encode()); antwort = c.recv(200).decode("utf-8", "replace").strip()
    except OSError as e: return f"Website-Cache nicht geleert (Redis: {e}) – im Zweifel: docker compose restart cms"
    return f"Website-Cache geleert ({antwort.lstrip(':')} Einträge)" if antwort.startswith(":") else f"Website-Cache nicht geleert ({antwort})"

def aufbewahrung(trocken):
    """Löscht Sicherungen und von Hand angelegte Nullpunkte, die älter als <tage> sind – die neuesten <mindestens> je Gruppe bleiben immer.
    Nie angefasst: nullpunkt/nacht-*, stunde-null-*, auftraege (eigene Rotation bzw. Betriebsdaten)."""
    tage, mind = int(einstellung("aufbewahrung.tage", 14)), int(einstellung("aufbewahrung.mindestens", 3))
    grenze = jetzt() - tage * 86400
    gruppen = [("sicherungen", lambda n: not n.startswith(".")), ("nullpunkt", lambda n: n.startswith("vor-")),
               ("nullpunkt", lambda n: n.startswith("env-vor-"))]
    zeilen = []
    for ordner, passt in gruppen:
        basis = os.path.realpath(os.path.join(DATEN, ordner))
        if not os.path.isdir(basis): continue
        eintraege = sorted((os.path.join(basis, n) for n in os.listdir(basis) if passt(n)), key=lambda p: os.lstat(p).st_mtime, reverse=True)
        for p in eintraege[mind:]:
            if os.lstat(p).st_mtime >= grenze: continue
            if os.path.dirname(os.path.realpath(p)) != basis and not os.path.islink(p): continue   # nur direkte Kinder
            groesse = sum(f.stat().st_size for f in os.scandir(p)) if os.path.isdir(p) and not os.path.islink(p) else os.lstat(p).st_size
            zeilen.append(f"{'würde entfernt' if trocken else 'entfernt'}: {ordner}/{os.path.basename(p)} ({groesse // 1024} KB)")
            if not trocken:
                if os.path.isdir(p) and not os.path.islink(p): shutil.rmtree(p)
                else: os.remove(p)
    return "\n".join(zeilen) or f"nichts zu tun (älter als {tage} Tage, mindestens {mind} bleiben)"

def plattenwarnung(trocken):
    """Meldet, wenn die Platte unter DATEN fast voll ist. Ein Alarm je Tag über den Discord-Webhook (falls gesetzt)."""
    grenze = int(einstellung("platte.warnung", 85))
    d = shutil.disk_usage(DATEN if os.path.isdir(DATEN) else "/")
    prozent = round(100 * d.used / d.total)
    text = f"Platte {prozent} % belegt, {d.free // 2**30} GB frei (Warnung ab {grenze} %)"
    if prozent < grenze: return text
    if not WEBHOOK: return text + " – WARNUNG, aber kein SW_DISCORD_WEBHOOK gesetzt"
    heute = datetime.now().strftime("%F")
    if einstellung("platte.alarm", "") == heute: return text + " – Alarm heute schon gesendet"
    if not trocken:
        r = urllib.request.Request(WEBHOOK, json.dumps({"content": "Silberwacht: " + text}).encode(), {"Content-Type": "application/json"})
        urllib.request.urlopen(r, timeout=10).read(); setze("platte.alarm", heute)
    return text + (" – Alarm gesendet" if not trocken else " – Alarm würde gesendet")

# ---- Dienste prüfen ---------------------------------------------------------------------------------------------------
# Rust-Dienste des Schankraums haben keine Shell im Image, dort geht kein Docker-Healthcheck: der Verwalter prüft sie über das Netz.
PROBEN = [("world", 8085), ("auth", 3724), ("schankraum-api", 14702), ("schankraum-events", 14703), ("schankraum-autumn", 14704),
          ("schankraum-january", 14705), ("schankraum-voice", 8500), ("schankraum-livekit", 7880), ("schankraum-web", 5000)]

def dienste_pruefung(trocken):
    """Verbindet sich mit den Diensten (Name:Port im Stack). Dienste, die es in dieser Installation nicht gibt (Profil aus), zählen nicht;
    die Welt zählt erst nach der Einrichtung. Still, solange sich nichts ändert; ein Ausfall steht als Fehler im Protokoll (und im Discord,
    wenn ein Webhook gesetzt ist), die Rückkehr als Meldung."""
    wartet = os.path.exists(os.path.join(AUFTRAEGE, "einrichtung.offen"))
    jetzt_stand = {}
    for name, port in PROBEN:
        if name == "world" and wartet: continue
        try: socket.gethostbyname(name)
        except OSError: continue
        try:
            with socket.create_connection((name, port), timeout=3): jetzt_stand[name] = True
        except OSError: jetzt_stand[name] = False
    try: alt = json.loads(einstellung("dienste.stand", "{}"))
    except ValueError: alt = {}
    aus = [f"{n} (Port {dict(PROBEN)[n]})" for n, ok in jetzt_stand.items() if not ok and alt.get(n, True)]
    zurueck = [n for n, ok in jetzt_stand.items() if ok and not alt.get(n, True)]
    if trocken: return "Stand: " + ", ".join(f"{n} {'ok' if ok else 'AUS'}" for n, ok in jetzt_stand.items())
    setze("dienste.stand", json.dumps(jetzt_stand))
    if aus:
        text = "nicht erreichbar: " + ", ".join(aus)
        if WEBHOOK:
            try:
                r = urllib.request.Request(WEBHOOK, json.dumps({"content": "Silberwacht: " + text}).encode(), {"Content-Type": "application/json"})
                urllib.request.urlopen(r, timeout=10).read()
            except Exception: pass
        raise RuntimeError(text)
    return ("wieder erreichbar: " + ", ".join(zurueck)) if zurueck else None

# ---- Spielkonto für SOAP ---------------------------------------------------------------------------------------------
def sql(abfrage):
    """Führt SQL als root auf dem DB-Dienst aus, Ergebnis als Liste von Zeilen (Tab getrennt)."""
    client = shutil.which("mariadb") or shutil.which("mysql") or sys.exit("kein MySQL-Client im Image")
    r = subprocess.run([client, "-h", DB_HOST, "-uroot", "--skip-ssl-verify-server-cert", "--batch", "--skip-column-names", "--connect-timeout=10", "-e", abfrage],
                       env={**os.environ, "MYSQL_PWD": DB_PASS}, capture_output=True, text=True, timeout=30)
    if r.returncode: raise RuntimeError(r.stderr.strip().splitlines()[-1] if r.stderr.strip() else f"mysql Exit {r.returncode}")
    return [z.split("\t") for z in r.stdout.splitlines() if z]

_N = 0x894B645E89E1535BBDAD5B8B290650530801B18EBFBF5E8FAB3C82872A3E9BB7   # SRP6 wie AzerothCore (g = 7)
def srp6_verifier(benutzer, passwort, salt):
    h1 = hashlib.sha1(f"{benutzer.upper()}:{passwort.upper()}".encode()).digest()
    x = int.from_bytes(hashlib.sha1(salt + h1).digest(), "little")
    return pow(7, x, _N).to_bytes(32, "little")

def soap_konto(trocken):
    """Stellt sicher, dass das Spielkonto für SOAP (GM-Stufe 3) existiert und zum Passwort aus /geheim passt. Wartet, bis die Tabellen da sind."""
    if not DB_PASS or not SOAP_PASS: return "übersprungen: SW_DB_PASS oder SW_SOAP_PASS fehlt (init gelaufen?)"
    if not re.fullmatch(r"[A-Za-z0-9]{2,16}", SOAP_USER): raise RuntimeError("SW_SOAP_USER ungültig (2–16 Buchstaben/Ziffern)")
    try: z = sql(f"SELECT id, HEX(salt), HEX(verifier) FROM acore_auth.account WHERE username = '{SOAP_USER.upper()}'")
    except RuntimeError as e:
        if "doesn't exist" in str(e) or "Unknown database" in str(e): return "warten: Spiel-Datenbank ist noch nicht angelegt"
        raise
    if z:
        kid, salt, verifier = z[0][0], bytes.fromhex(z[0][1]), z[0][2]
        if srp6_verifier(SOAP_USER, SOAP_PASS, salt).hex().upper() != verifier.upper():
            if trocken: return f"würde das Passwort von {SOAP_USER} anpassen"
            neu = os.urandom(32)
            sql(f"UPDATE acore_auth.account SET salt = X'{neu.hex()}', verifier = X'{srp6_verifier(SOAP_USER, SOAP_PASS, neu).hex()}' WHERE id = {int(kid)}")
            text = f"Konto {SOAP_USER}: Passwort angepasst"
        else: text = f"Konto {SOAP_USER}: in Ordnung"
    else:
        if trocken: return f"würde Konto {SOAP_USER} (GM 3) anlegen"
        salt = os.urandom(32)
        sql(f"INSERT INTO acore_auth.account (username, salt, verifier, email, reg_mail, expansion) VALUES "
            f"('{SOAP_USER.upper()}', X'{salt.hex()}', X'{srp6_verifier(SOAP_USER, SOAP_PASS, salt).hex()}', '', '', 2)")
        kid = sql(f"SELECT id FROM acore_auth.account WHERE username = '{SOAP_USER.upper()}'")[0][0]
        text = f"Konto {SOAP_USER} angelegt"
    if not trocken: sql(f"INSERT INTO acore_auth.account_access (id, gmlevel, RealmID) VALUES ({int(kid)}, 3, -1) ON DUPLICATE KEY UPDATE gmlevel = 3")
    return text

# ---- Einrichtungsassistent vorbereiten ----------------------------------------------------------------------------------
def _datei(pfad, inhalt):
    tmp = pfad + ".neu"
    with open(tmp, "w", encoding="utf-8") as f: f.write(inhalt)
    os.chmod(tmp, 0o664); os.replace(tmp, pfad)

def einrichtung_vorbereiten(trocken):
    """Solange die Einrichtung offen ist: legt für den Assistenten die Zeitalter-Liste (was der Server kann) und die Vorgaben
    (Realm, Hardware, Bot-Obergrenze) ab. Ohne offene Einrichtung oder wenn schon alles da ist: None = nichts zu protokollieren."""
    offen = os.path.join(AUFTRAEGE, "einrichtung.offen")
    if not os.path.exists(offen): return None
    zj, stand = (os.path.join(AUFTRAEGE, n) for n in ("einrichtung.zeitalter.json", "einrichtung.stand"))
    if os.path.exists(zj) and os.path.exists(stand): return None
    if trocken: return "würde die Zeitalter-Liste und die Vorgaben für den Assistenten ablegen"
    phase = (re.search(r"^phase=(\S+)", open(offen, encoding="utf-8").read(), re.M) or [None, "1_19"])[1]
    try: namen = os.listdir(os.path.join(WELT, "mmaps"))
    except OSError: namen = []
    args = [sys.executable, "-I", os.path.join(os.path.dirname(os.path.abspath(__file__)), "einrichtung.py"), "zeitalter", "--kapitel", KAPITEL]
    if namen: args += ["--mmaps", ",".join(f"{k}={sum(1 for n in namen if n.startswith(k))}" for k in ("000", "001", "530", "571"))]
    r = subprocess.run(args, capture_output=True, text=True, timeout=60)
    if r.returncode: raise RuntimeError("Zeitalter-Prüfung: " + (r.stderr.strip().splitlines() or ["Fehler"])[-1])
    z = json.loads(r.stdout)["zeitalter"]
    _datei(zj, r.stdout)
    try: ram = int(re.search(r"MemTotal:\s+(\d+)", open("/proc/meminfo").read()).group(1)) // 1024
    except (OSError, AttributeError): ram = 0
    e = os.environ.get
    werte = {"realm_name": e("SW_REALM_NAME") or "Silberwacht", "realm_adresse": e("SW_REALM_PUBLIC_ADDRESS") or e("SW_REALM_ADDRESS") or "127.0.0.1",
             "realm_typ": e("SW_GAME_TYPE") or "1", "phase": phase, "cpu": os.cpu_count() or 1, "ram_mb": ram, "bots_grenze": e("SW_BOTS_MAX_GRENZE") or "1500",
             "ki_schluessel_da": 1 if e("SW_KI_DA") == "1" else 0, "sprachchat": e("SW_VOICE") or "", "sprachchat_port": e("SW_VOICE_PORT") or "",
             "schankraum_da": 1 if os.path.exists(os.path.join(SCHANKRAUM, "geheim-backend.env")) else 0, "fernhandel_ab": 30}
    _datei(stand, "".join(f"{k}={str(v).replace(chr(10), ' ')}\n" for k, v in werte.items()))
    return f"Assistent vorbereitet: {len(z)} Zeitalter ({sum(1 for x in z if x['bereit'])} bereit), Vorgaben abgelegt"

# ---- Abschluss des Einrichtungsassistenten ----------------------------------------------------------------------------
class _Kontext:
    """Was einrichtung.abschliessen braucht (gebündelt, damit der Abschluss ohne Datenbank und Welt testbar bleibt)."""
    def __init__(self):
        self.sql, self.auftraege, self.einstellungen, self.ki = sql, AUFTRAEGE, EINSTELLUNGEN, KI
        self.np, self.wartezeit, self.bots_grenze = os.path.join(DATEN, "nullpunkt"), WARTEZEIT, os.environ.get("SW_BOTS_MAX_GRENZE") or 1500
    def welt_da(self):
        try:
            with urllib.request.urlopen(SOAP_API + "/gesundheit", timeout=5) as r: return bool(json.load(r).get("welt"))
        except (OSError, ValueError): return False

def _offener_auftrag():
    """Ältester Auftrag des Assistenten, der noch keinen Endstand (fertig/fehler) hat; sonst None."""
    try: namen = sorted(n for n in os.listdir(AUFTRAEGE) if n.endswith(".auftrag"))
    except OSError: return None
    for n in namen:
        aid = n[:-len(".auftrag")]
        if einrichtung._kv(os.path.join(AUFTRAEGE, n)).get("befehl") != "einrichtung": continue   # andere Aufträge gehören nicht hierher
        if einrichtung._kv(os.path.join(AUFTRAEGE, aid + ".status")).get("zustand") in ("fertig", "fehler"): continue
        return aid
    return None

def einrichtung_ausfuehren(trocken):
    """Arbeitet den Auftrag ab, den der Assistent bei „Fertig“ ablegt (Schlüssel prüfen, Einstellungen anwenden, Welt eröffnen)."""
    aid = _offener_auftrag()
    if aid is None: return None
    if trocken: return f"würde Auftrag {aid} abarbeiten"
    p = einrichtung.Protokoll(AUFTRAEGE, aid)
    try:
        text = einrichtung.abschliessen(aid, _Kontext())
        p.status("fertig"); return text
    except Exception as e:
        meldung = str(e) if isinstance(e, einrichtung.Abbruch) else f"{type(e).__name__}: {e}"
        p.schritt("FEHLER: " + meldung); p.status("fehler")
        raise RuntimeError(meldung)
    finally:
        try: os.remove(os.path.join(AUFTRAEGE, aid + ".einstellungen"))   # kann den KI-Schlüssel enthalten: nie liegen lassen
        except OSError: pass

# ---- Zeitalterwechsel (Aufträge der Seite „Erweiterungswechsel“, Ablauf in erweiterung.py) -----------------------------
def soap_api(methode, pfad, daten=None):
    """Ruft einen Endpunkt von soap-api auf (JSON); Fehler mit der Meldung des Vermittlers."""
    r = urllib.request.Request(SOAP_API + pfad, data=None if daten is None else json.dumps(daten).encode(), method=methode,
                               headers={"Authorization": "Bearer " + SOAP_API_KEY, "Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(r, timeout=20) as x: return json.load(x)
    except urllib.error.HTTPError as e:
        try: text = json.load(e).get("fehler", "")
        except ValueError: text = ""
        raise RuntimeError(f"soap-api {pfad}: HTTP {e.code} {text}".strip())

class _ErwKontext(_Kontext):
    """Was erweiterung.py braucht (Datenbank, soap-api, Pfade), gebündelt wie beim Einrichtungsabschluss."""
    def __init__(self):
        super().__init__()
        self.soap, self.sichern, self.einspielen, self.schlaf = soap_api, vollsicherung, einspielen, time.sleep
        self.sperre = _sperre   # Zeitplan-Sperre: der Wechsel hält sie erst nach dem Countdown
        self.wartung = WARTUNG  # Wartungsseite (stand.json/modus.json) schreibt erweiterung.py ab der Sicherung
    def frei(self): return shutil.disk_usage(self.np).free
    def kapitel(self):
        try: return einrichtung.kapitel(KAPITEL)
        except OSError: return {}

def erweiterung_ausfuehren(trocken):
    """Gleicht die Phasendateien der Website ab (aus /einstellungen/env) und arbeitet Aufträge der Seite „Erweiterungswechsel“ ab."""
    phase = einrichtung._umgebung_lesen(os.path.join(EINSTELLUNGEN, "env")).get("SW_PHASE")
    abgleich = bool(phase) and not trocken and einrichtung.phase_dateien(EINSTELLUNGEN, phase)
    aid = erweiterung.offener_auftrag(AUFTRAEGE)
    if aid is None: return f"Phase für Website und Client: {phase}" if abgleich else None
    if trocken: return f"würde Auftrag {aid} abarbeiten"
    return f"Auftrag {aid}: " + erweiterung.ausfuehren(aid, _ErwKontext())

def stream_ausfuehren(trocken):
    """Stream aus der Storage Box holen oder prüfen (Aufträge stream-holen / stream-pruefen, Ablauf in stream.py)."""
    aid = stream.offener_auftrag(AUFTRAEGE)
    if aid is None: return None
    if trocken: return f"würde Auftrag {aid} abarbeiten"
    return f"Auftrag {aid}: " + stream.ausfuehren(aid, _Kontext())

def bildarchiv_ausfuehren(trocken):
    """Bilderpaket aus der Storage Box holen, wenn sich dort etwas geändert hat (Ablauf in bildarchiv.py); die Website spielt es ein."""
    return bildarchiv.lauf(_Kontext(), os.environ.get("SW_BILDARCHIV_ZIEL", os.path.join(DATEN, "bildarchiv")), trocken)

SCHANKRAUM_SIGNAL = os.environ.get("SW_SCHANKRAUM_SIGNAL", "/schankraum-signal")       # daten/schankraum/signal (init macht ihn beschreibbar)
SCHANKRAUM_GEHEIM = os.environ.get("SW_SCHANKRAUM_GEHEIM", "/schankraum/geheim-backend.env")   # da, sobald init die Schankraum-Geheimnisse erzeugt hat

def schankraum_soll(abfrage=None):
    """Soll der Schankraum laufen? Einrichtung fertig, Geheimnisse da und der Schalter der Website (Option sw_sw_state, Eintrag schankraum) nicht „aus“.
    Ohne Eintrag gilt die Vorgabe der Website (Vorschau), der Chat läuft dann für Admins. Gibt (soll, Grund) zurück."""
    if not os.path.exists(os.path.join(AUFTRAEGE, "einrichtung.fertig")): return False, "Einrichtung noch nicht fertig"
    if not os.path.exists(SCHANKRAUM_GEHEIM): return False, "Schankraum-Geheimnisse fehlen (init)"
    zeilen = (abfrage or sql)("SELECT option_value FROM acore_cms.wp_options WHERE option_name = 'sw_sw_state'")
    m = re.search(r'"schankraum";s:\d+:"([a-z]+)"', zeilen[0][0] if zeilen and zeilen[0] else "")
    stand = m.group(1) if m else "vorschau"
    return stand != "aus", f"Schalter der Website: {stand}"

def schankraum_api_neu():
    """Die API liest die ID der Haupthalle (daten/schankraum/schankraum.env, schreibt der Abgleich) nur beim Start. Ändert sie sich, startet die Torwache
    die API einmal neu; gemerkt in signal/halle-gesehen."""
    env = os.path.join(os.path.dirname(SCHANKRAUM_GEHEIM), "schankraum.env"); marke = os.path.join(SCHANKRAUM_SIGNAL, "halle-gesehen")
    if not os.path.exists(env): return None
    with open(env, encoding="utf-8") as f: neu = f.read()
    alt = open(marke, encoding="utf-8").read() if os.path.exists(marke) else None
    if alt == neu: return None
    if alt is None and "SW_SCHANKRAUM_HAUPTHALLE=" not in neu: return None
    e = torwache("neustarten", "schankraum-api", "schankraum")
    if not e.get("ok"): raise RuntimeError(f"API-Neustart fehlgeschlagen: {e.get('text')}")
    with open(marke, "w", encoding="utf-8") as f: f.write(neu)
    return "Haupthalle angelegt oder geändert: Schankraum-API neu gestartet"

def schankraum_signal(trocken):
    """Schaltet die wartenden Schankraum-Container frei (Datei signal/an) oder wieder zurück; läuft er schon, bleibt er bis zum nächsten Neustart an.
    Eine Logzeile nur bei einem Wechsel."""
    soll, grund = schankraum_soll()
    pfad = os.path.join(SCHANKRAUM_SIGNAL, "an")
    ist = os.path.exists(pfad)
    if soll and ist and not trocken:
        return schankraum_api_neu()
    if soll == ist: return None
    if trocken: return f"würde das Signal {'setzen' if soll else 'entfernen'} ({grund})"
    if soll:
        with open(pfad, "w") as f: f.write(time.strftime("%Y-%m-%dT%H:%M:%S%z") + "\n")
        return f"Schankraum eingeschaltet: Signal gesetzt, die Container starten ({grund})"
    os.remove(pfad)
    return f"Schankraum ausgeschaltet: Signal entfernt, wirkt beim nächsten Start der Container ({grund})"

def bot_wellen(trocken):
    """Bots kommen in Wellen an (Plan aus dem Assistenten): hebt Bots.Max zur Zeit auf den nächsten Wert. Ohne Plan: None."""
    plan = os.path.join(DATEN, "nullpunkt", "bots-wellen.tsv")
    if not os.path.exists(plan): return None
    jetzt_s, soll, letzte = jetzt(), None, 0
    for z in open(plan, encoding="utf-8").read().splitlines():
        t, _, n = z.partition("\t")
        if t.isdigit() and n.isdigit():
            letzte = int(t)
            if int(t) <= jetzt_s: soll = n
    if soll is None: return None
    ist = (sql("SELECT wert FROM acore_characters.sw_bot_einstellung WHERE schluessel = 'Bots.Max'") or [[""]])[0][0]
    text = None
    if ist != soll:
        if trocken: return f"würde Bots.Max {ist} → {soll} setzen"
        sql(f"INSERT INTO acore_characters.sw_bot_einstellung (schluessel, wert, von) VALUES ('Bots.Max', '{int(soll)}', 'Einrichtung Welle') ON DUPLICATE KEY UPDATE wert = VALUES(wert), von = VALUES(von)")
        text = f"Bots.Max {ist or '?'} → {soll}"
    if letzte <= jetzt_s and not trocken:
        os.remove(plan); text = (text + "; " if text else "") + f"alle Wellen angekommen ({soll})"
    return text

# name -> (Titel, Intervall in Sekunden oder None = nur auf Knopfdruck, Vorgabe an?, Funktion)
def almanach(trocken):
    """Erzeugt die Almanach-Seiten (Quests, Gegenstände, Gegner, Gebiete) aus der Welt-Datenbank und den Rohdaten in daten/ und schreibt sie
    nach acore_world.sw_wdb_seite / sw_wdb_web (Tabellen werden am Ende atomar getauscht). Läuft, wenn die Seiten fehlen oder älter als
    ALMANACH_TAGE sind; vorher muss die Welt-Datenbank eingespielt sein."""
    try: z = sql("SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='acore_world' AND table_name='sw_wissen'),"
                 " IFNULL((SELECT TABLE_ROWS FROM information_schema.tables WHERE table_schema='acore_world' AND table_name='sw_wdb_seite'), 0)")[0]
    except RuntimeError: return "warten: Datenbank noch nicht erreichbar"
    if z[0] == "0": return "warten: Welt-Datenbank noch nicht eingespielt"
    letzter = int(einstellung("almanach.letzter", 0))
    if int(z[1]) > 0 and jetzt() - letzter < ALMANACH_TAGE * 86400: return None
    if trocken: return "würde die Almanach-Seiten neu erzeugen"
    r = subprocess.run([sys.executable, "-I", os.path.join(os.path.dirname(SKRIPTE), "almanach", "wdb_seiten.py")], capture_output=True, text=True, timeout=3600)
    if r.returncode: raise RuntimeError("Erzeugen fehlgeschlagen: " + ((r.stderr or r.stdout).strip().splitlines() or [""])[-1][:300])
    setze("almanach.letzter", jetzt())
    return "Almanach erzeugt: " + (r.stdout.strip().splitlines() or ["(keine Ausgabe)"])[-1][:300]

def wissen_index(trocken):
    """Baut den Wissensindex für „Fragt Cain“ aus der Welt-Datenbank (nur lesend), prüft ihn mit den Goldfragen und ersetzt die alte Datei
    erst, wenn die Probe besteht (keine Spoiler-Lücke, Treffer@8 über der Schwelle). Läuft höchstens einmal am Tag; fehlt der Index, stündlich."""
    ziel = os.path.join(INDEX, "sw_wissen.sqlite"); probe = ziel + ".probe"
    neu_seiten = os.path.exists(ziel) and int(einstellung("almanach.letzter", 0)) > os.path.getmtime(ziel)   # Almanach frisch erzeugt: Index nachziehen
    if os.path.exists(ziel) and not neu_seiten and time.time() - os.path.getmtime(ziel) < 86400 - 3600: return None
    if trocken: return "würde den Wissensindex neu bauen und prüfen"
    skript = os.path.join(SKRIPTE, "sw_wissen_index.py")
    try: tabellen = sql("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'acore_world' AND table_name = 'sw_wissen'")[0][0]
    except RuntimeError: return "warten: Datenbank noch nicht erreichbar"
    if tabellen == "0": return "warten: Welt-Datenbank noch nicht eingespielt (sw_wissen fehlt)"
    os.makedirs(INDEX, exist_ok=True)
    env = {**os.environ, "SW_WISSEN_DATEI": probe}
    b = subprocess.run(["nice", "-n", "19", sys.executable, "-I", skript, "--datei", probe, "bauen"], capture_output=True, text=True, env=env, timeout=1800)
    if b.returncode: raise RuntimeError("Bau fehlgeschlagen: " + (b.stderr.strip().splitlines() or [""])[-1])
    p = subprocess.run([sys.executable, "-I", skript, "--datei", probe, "probe", "--phase", "1_19"], capture_output=True, text=True, env=env, timeout=600)
    m = re.search(r"Treffer@8 \d+/\d+ \((\d+) %\)", p.stdout); prozent = int(m.group(1)) if m else 0
    erst = not os.path.exists(ziel)   # ohne bisherigen Index genügt „Fallen dicht“: besser ein knapper Index als keiner
    if p.returncode or (not erst and prozent < WISSEN_SCHWELLE):
        if os.path.exists(probe): os.remove(probe)
        raise RuntimeError(f"Probe nicht bestanden (Fallen dicht: {'ja' if not p.returncode else 'nein'}, Treffer@8 {prozent} %, Schwelle {WISSEN_SCHWELLE} %) – alter Index bleibt")
    os.replace(probe, ziel); shutil.copy(os.path.join(SKRIPTE, "sw_wissen_goldfragen.json"), os.path.join(INDEX, "sw_wissen_goldfragen.json"))
    return f"Index übernommen ({os.path.getsize(ziel) // 1024} KB, Treffer@8 {prozent} %{', unter der Schwelle – erster Index, Almanach-Daten fehlen vermutlich' if erst and prozent < WISSEN_SCHWELLE else ''})"

def cms_takt(trocken):
    """Stößt den WP-Cron der Website an (vorher eine Schleife in dienste/cms/init.sh): arbeitet fällige Ereignisse ab – Ruhmespunkte, Zeitung,
    Abschluss eines Zeitalterwechsels. Still, solange die Website antwortet; Fehler stehen im Protokoll."""
    if trocken: return f"würde {CRON_URL} aufrufen"
    try:
        with urllib.request.urlopen(CRON_URL, timeout=120) as r:
            if r.status >= 400: raise RuntimeError(f"HTTP {r.status}")
    except urllib.error.HTTPError as e:
        if e.code in (502, 503, 504): return None   # Website startet oder ist in der Einrichtung (503 ist dort Absicht): kein Fehler
        raise RuntimeError(f"Website antwortet mit HTTP {e.code} ({CRON_URL})")
    except Exception as e: raise RuntimeError(f"Website nicht erreichbar ({CRON_URL}): {e}")
    letzter = letzter_lauf("cms-takt")
    return "Website wieder erreichbar" if letzter and letzter[1] == 0 else None   # nach einem Fehler einmal melden, sonst zeigt der Zeitplan ewig den alten Fehler

def charnews(trocken):
    """Holt die Nachrichten der Charakterauswahl von der Website und legt sie als version.html in /einstellungen ab; die Welt verweist
    darauf (server/entrypoint.sh), mod-breaking-news liest die Datei bei jeder Charakterliste. Unvollständige Antworten werden verworfen."""
    try:
        with urllib.request.urlopen(CHARNEWS_URL, timeout=20) as r: neu = r.read()
    except Exception as e: raise RuntimeError(f"Abruf fehlgeschlagen ({CHARNEWS_URL}): {e}")
    t = neu.decode("utf-8", "replace")
    if "<html>" not in t or "</html>" not in t: raise RuntimeError("Antwort unvollständig (kein <html>…</html>)")
    ziel = os.path.join(EINSTELLUNGEN, "version.html")
    try:
        if open(ziel, "rb").read() == neu: return None   # unverändert: kein Protokolleintrag
    except FileNotFoundError: pass
    if trocken: return f"würde {ziel} neu schreiben ({len(neu)} Bytes)"
    tmp = ziel + ".neu"
    with open(tmp, "wb") as f: f.write(neu)
    os.chmod(tmp, 0o644); os.replace(tmp, ziel)
    return f"version.html aktualisiert ({len(neu)} Bytes)"

# ---- Neustart-Plan und Weltwächter (Ablauf in plan.py) -----------------------------------------------------------------
class _PlanKontext:
    def __init__(self):
        self.sql, self.soap, self.zustand, self.wartung, self.auftraege = sql, soap_api, torwache_zustand, WARTUNG, AUFTRAEGE
        self.einstellung, self.setze, self.jetzt, self.lokal = einstellung, setze, jetzt, datetime.now
    def torwache(self, befehl, dienst): return torwache(befehl, dienst, "neustart-plan")
    def erreichbar(self, host, port):
        try:
            with socket.create_connection((host, port), timeout=3): return True
        except OSError: return False

_letzter_fehler = {}
def _fehler_einmal(name, f):
    """Läuft alle 10 s: derselbe Fehler (z. B. Datenbank während einer kalten Sicherung weg) steht nur einmal im Protokoll."""
    try: erg = f()
    except Exception as e:
        text = f"{type(e).__name__}: {e}"
        if _letzter_fehler.get(name) == text: return None
        _letzter_fehler[name] = text; raise
    if _letzter_fehler.pop(name, None) and erg is None: return "wieder in Ordnung"
    return erg

def neustart_plan(trocken):
    if trocken: return "Probe: würde Plan und Nachtfenster prüfen"
    return _fehler_einmal("neustart-plan", lambda: plan.neustart_plan(_PlanKontext()))
def waechter(trocken):
    if trocken: return "Probe: würde Welt, Datenbank und Anmeldung prüfen"
    return _fehler_einmal("waechter", lambda: plan.waechter(_PlanKontext()))

JOBS = {
    "sicherung":      ("Datenbanken sichern (Ordner in daten/sicherungen)", 86400, True, sicherung),
    "aufbewahrung":   ("Alte Sicherungen und Nullpunkte entfernen", 86400, True, aufbewahrung),
    "plattenwarnung": ("Platte fast voll melden", 3600, True, plattenwarnung),
    "soap-konto":     ("Spielkonto für SOAP anlegen und abgleichen", 300, True, soap_konto),
    "einrichtung-vorbereiten": ("Einrichtungsassistent vorbereiten (Zeitalter-Liste, Vorgaben)", 60, True, einrichtung_vorbereiten),
    "einrichtung-ausfuehren": ("Einrichtung abschließen (Fertig im Assistenten)", 30, True, einrichtung_ausfuehren),
    "bot-wellen": ("Bots in Wellen ankommen lassen", 60, True, bot_wellen),
    "erweiterung": ("Zeitalterwechsel: Aufträge der Seite „Erweiterungswechsel“, Phase für Website/Client", 30, True, erweiterung_ausfuehren),
    "stream": ("Stream aus der Storage Box holen oder prüfen (Manifest als Maßstab)", 30, True, stream_ausfuehren),
    "schankraum": ("Schankraum freigeben, wenn die Einrichtung fertig und der Schalter der Website nicht „aus“ ist", 60, True, schankraum_signal),
    "bildarchiv": ("Bildarchiv (Bilderpaket) aus der Storage Box holen, wenn es sich geändert hat", 3600, True, bildarchiv_ausfuehren),
    "almanach": ("Almanach-Seiten (Quests, Gegenstände, Gegner, Gebiete) erzeugen", 3600, True, almanach),
    "wissen-index": ("Wissensindex für „Fragt Cain“ bauen und prüfen", 3600, True, wissen_index),
    "dienste": ("Dienste über das Netz prüfen (Welt, Auth, Schankraum)", 120, True, dienste_pruefung),
    "cms-takt": ("WP-Cron der Website anstoßen (fällige Ereignisse)", 60, True, cms_takt),
    "charnews": ("Nachrichten der Charakterauswahl von der Website holen", 300, True, charnews),
    "neustart-plan": ("Neustart-Plan der Verwaltung: Wartungsaufträge und Nachtneustart", 10, True, neustart_plan),
    "waechter": ("Weltwächter: Wartungsseite, solange Welt, Datenbank oder Anmeldung weg sind", 10, True, waechter),
}

# Diese Aufgaben laufen nicht unter der Zeitplan-Sperre und in eigenem Faden: der Zeitalterwechsel (Countdown) und alles, was
# auch während einer langen Sicherung oder des Almanachs reagieren muss. Jede hat eine eigene Sperre: nie doppelt.
OHNE_SPERRE = {"erweiterung", "neustart-plan", "waechter", "stream", "bildarchiv", "schankraum"}
_eigene_sperre = {n: threading.Lock() for n in OHNE_SPERRE}

def starte(name, trocken=False):
    if name not in JOBS: raise Fehler(404, "unbekannte Aufgabe")
    if name in OHNE_SPERRE and not _eigene_sperre[name].acquire(blocking=False): return 1, "nichts zu tun"   # läuft schon
    try: return _starte(name, trocken)
    finally:
        if name in OHNE_SPERRE: _eigene_sperre[name].release()

def _starte(name, trocken):
    with (nullcontext() if name in OHNE_SPERRE else _sperre):
        t0 = jetzt()
        try:
            erg = JOBS[name][3](trocken)
            if erg is None: return 1, "nichts zu tun"   # still: kein Protokolleintrag (Aufgaben, die oft nachsehen und meist nichts tun)
            ok, text = 1, str(erg)
        except Exception as e: ok, text = 0, f"FEHLER {type(e).__name__}: {e}"
        with db() as c: c.execute("INSERT INTO lauf (job,start,ende,ok,text,trocken) VALUES (?,?,?,?,?,?)", (name, t0, jetzt(), ok, text[:4000], int(trocken)))
    log(f"{name}{' (Probe)' if trocken else ''}: {'ok' if ok else 'FEHLGESCHLAGEN'} – {text.splitlines()[0] if text else ''}")
    if not trocken: hinweise_schreiben()
    return ok, text

_hinweise_zuletzt = None
def hinweise_schreiben():
    """Alles, was gerade nicht in Ordnung ist, für die Website: Aufgaben, deren letzter Lauf fehlschlug, und eine fast volle Platte.
    Ziel: WARTUNG/hinweise.json (die Website zeigt es Administratoren als Hinweis, sw-hinweise.php). Nie werfend, schreibt nur bei Änderung."""
    global _hinweise_zuletzt
    try:
        liste = []
        for name, (titel, _, _, _) in JOBS.items():
            if not ist_an(name): continue
            l = letzter_lauf(name)
            if l and l[1] == 0: liste.append({"quelle": name, "titel": titel, "seit": l[0], "text": (l[2] or "").strip().splitlines()[0][:300] if (l[2] or "").strip() else ""})
        d = shutil.disk_usage(DATEN if os.path.isdir(DATEN) else "/")
        prozent, grenze = round(100 * d.used / d.total), int(einstellung("platte.warnung", 85))
        if prozent >= grenze: liste.append({"quelle": "platte", "titel": "Platte fast voll", "seit": jetzt(), "text": f"Platte {prozent} % belegt, {d.free // 2**30} GB frei (Warnung ab {grenze} %)"})
        if liste != _hinweise_zuletzt or not os.path.exists(os.path.join(WARTUNG, "hinweise.json")):
            plan._schreibe(os.path.join(WARTUNG, "hinweise.json"), {"zeit": jetzt(), "hinweise": liste}); _hinweise_zuletzt = liste
    except Exception as e: log(f"Hinweise: {type(e).__name__}: {e}")   # nie still, aber nie ein Grund, eine Aufgabe zu stören

def ist_an(name): return einstellung(f"job.{name}.an", int(JOBS[name][2])) == "1"
def letzter_lauf(name):
    with db() as c: return c.execute("SELECT start, ok, text FROM lauf WHERE job=? AND trocken=0 ORDER BY id DESC LIMIT 1", (name,)).fetchone()

def zeitplaner():
    while True:
        time.sleep(TAKT)
        for name, (_, intervall, _, _) in JOBS.items():
            try:
                if intervall and ist_an(name):
                    l = letzter_lauf(name)
                    if l and jetzt() - l[0] < intervall: continue
                    if name in OHNE_SPERRE: threading.Thread(target=starte, args=(name,), daemon=True).start()
                    else: starte(name)
            except Exception as e: log(f"Zeitplaner {name}: {type(e).__name__}: {e}")   # nie still: im Log

# ---- Client-Neustart --------------------------------------------------------------------------------------------------
def neustart_datei(): return os.path.join(DATEN, "stream", "updates", "neustart.txt")
def clients_neustart(grund):
    g = re.sub(r"[^A-Za-z0-9äöüÄÖÜß ._-]", "", grund or "Neustart")[:60].strip() or "Neustart"
    f = neustart_datei(); os.makedirs(os.path.dirname(f), exist_ok=True)
    kennung = f"{datetime.now().strftime('%Y%m%d-%H%M%S')} {g}"
    with open(f + ".neu", "w", encoding="utf-8") as o: o.write(kennung + "\n")
    os.replace(f + ".neu", f)
    log(f"Clients neu starten: {kennung}")
    return kennung

# ---- Torwache (einziger Weg zu Docker: dienste/torwache) ---------------------------------------------------------------
def torwache(befehl, dienst, absender, warten=240):
    """Schickt einen signierten Auftrag an die Torwache und wartet auf ihr Ergebnis. Was erlaubt ist, entscheidet sie."""
    if not TORWACHE_KEY: raise Fehler(503, "kein Torwachen-Schlüssel eingerichtet (SW_TORWACHE_KEY)")
    kennung = f"{datetime.now().strftime('%Y%m%d-%H%M%S')}-{os.urandom(3).hex()}"; zeit = str(jetzt())
    sig = hmac.new(TORWACHE_KEY.encode(), f"{befehl}|{dienst}|{zeit}|{kennung}".encode(), hashlib.sha256).hexdigest()
    ordner = os.path.join(TORWACHE, "auftraege"); ziel = os.path.join(ordner, kennung + ".auftrag")
    with open(ziel + ".neu", "w", encoding="utf-8") as f: f.write(f"befehl={befehl}\ndienst={dienst}\nzeit={zeit}\nabsender={absender}\nsig={sig}\n")
    os.replace(ziel + ".neu", ziel)
    log(f"Torwache: {befehl} {dienst} ({absender}, Auftrag {kennung})")
    ergebnis = os.path.join(ordner, kennung + ".ergebnis"); ende = time.time() + warten
    while time.time() < ende:
        if os.path.exists(ergebnis):
            with open(ergebnis, encoding="utf-8") as f: e = json.load(f)
            log(f"Torwache: {kennung} -> {'ok' if e.get('ok') else 'FEHLER'}: {e.get('text')}")
            return e
        time.sleep(1)
    raise Fehler(504, f"Torwache antwortet nicht ({kennung}); läuft der Dienst torwache?")

def torwache_zustand():
    try:
        with open(os.path.join(TORWACHE, "zustand.json"), encoding="utf-8") as f: z = json.load(f)
    except (OSError, ValueError): return {"ok": False, "fehler": "kein Zustand der Torwache"}
    z["alter_s"] = jetzt() - int(z.get("zeit", 0)); z["ok"] = z["alter_s"] < 60
    return z

# ---- REST ---------------------------------------------------------------------------------------------------------------
BESCHREIBUNG = {"GET /gesundheit": "lebt der Verwalter (ohne Schlüssel)", "GET /status": "Platte und Zeitplan auf einen Blick",
  "GET /zeitplan": "alle Aufgaben: Intervall, Schalter, letzter Lauf", "POST /zeitplan/<name>": {"an": True},
  "POST /zeitplan/<name>/lauf": {"trocken": True}, "GET /lauf": "Protokoll (?job=…&limit=50)",
  "GET /clients/neustart": "aktuelle Kennung", "POST /clients/neustart": {"grund": "…"},
  "GET /dienste": "Zustand aller Container (von der Torwache)", "POST /dienste/<dienst>/<neustarten|stoppen|starten>": "über die Torwache",
  "Schlüssel": "Header Authorization: Bearer <SW_VERWALTER_KEY>"}

def zeitplan():
    aus = []
    for n, (titel, iv, _, _) in JOBS.items():
        l = letzter_lauf(n)
        aus.append({"name": n, "titel": titel, "intervall_s": iv, "an": ist_an(n),
                    "letzter_lauf": l[0] if l else None, "ok": bool(l[1]) if l else None, "ergebnis": (l[2].splitlines() or [""])[0] if l else None})
    return aus

class H(BaseHTTPRequestHandler):
    server_version = "sw-verwalter"
    def log_message(self, f, *a): pass
    def antwort(self, code, daten):
        k = json.dumps(daten, ensure_ascii=False).encode()
        self.send_response(code); self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(k))); self.end_headers(); self.wfile.write(k)
    def koerper(self):
        n = int(self.headers.get("Content-Length") or 0)
        if n > 16384: raise Fehler(413, "Anfrage zu groß")
        try: d = json.loads(self.rfile.read(n) or b"{}")
        except ValueError: raise Fehler(400, "Körper ist kein JSON")
        if not isinstance(d, dict): raise Fehler(400, "Körper muss ein Objekt sein")
        return d
    def bearbeiten(self, m):
        pfad, _, abfrage = self.path.partition("?"); pfad = pfad.rstrip("/") or "/"
        try:
            if m == "GET" and pfad == "/gesundheit": return self.antwort(200, {"ok": True})
            if m == "GET" and pfad == "/": return self.antwort(200, BESCHREIBUNG)
            if not SCHLUESSEL: raise Fehler(503, "kein Schlüssel eingerichtet (SW_VERWALTER_KEY)")
            if not hmac.compare_digest(self.headers.get("Authorization", "").removeprefix("Bearer ").strip().encode(), SCHLUESSEL.encode()):
                raise Fehler(401, "Schlüssel falsch")
            teile = pfad.strip("/").split("/")
            if m == "GET" and pfad == "/status":
                d = shutil.disk_usage(DATEN if os.path.isdir(DATEN) else "/")
                return self.antwort(200, {"ok": True, "platte_prozent": round(100 * d.used / d.total), "frei_gb": d.free // 2**30, "zeitplan": zeitplan()})
            if m == "GET" and pfad == "/zeitplan": return self.antwort(200, {"ok": True, "aufgaben": zeitplan()})
            if m == "POST" and len(teile) == 2 and teile[0] == "zeitplan":
                if teile[1] not in JOBS: raise Fehler(404, "unbekannte Aufgabe")
                an = self.koerper().get("an")
                if not isinstance(an, bool): raise Fehler(400, "an muss true oder false sein")
                setze(f"job.{teile[1]}.an", int(an)); log(f"Schalter {teile[1]}: {'an' if an else 'aus'}")
                return self.antwort(200, {"ok": True, "an": an})
            if m == "POST" and len(teile) == 3 and teile[0] == "zeitplan" and teile[2] == "lauf":
                ok, text = starte(teile[1], bool(self.koerper().get("trocken", False)))
                return self.antwort(200 if ok else 500, {"ok": bool(ok), "ausgabe": text})
            if m == "GET" and pfad == "/lauf":
                q = dict(p.split("=", 1) for p in abfrage.split("&") if "=" in p)
                with db() as c:
                    z = c.execute("SELECT id,job,start,ok,trocken,text FROM lauf WHERE (?='' OR job=?) ORDER BY id DESC LIMIT ?",
                                  (q.get("job", ""), q.get("job", ""), min(int(q.get("limit", 50)), 500))).fetchall()
                return self.antwort(200, {"ok": True, "laeufe": [dict(zip(("id", "job", "start", "ok", "trocken", "text"), r)) for r in z]})
            if pfad == "/clients/neustart":
                if m == "GET":
                    try: k = open(neustart_datei(), encoding="utf-8").read().strip()
                    except OSError: k = None
                    return self.antwort(200, {"ok": True, "kennung": k})
                return self.antwort(200, {"ok": True, "kennung": clients_neustart(str(self.koerper().get("grund", "")))})
            if m == "GET" and pfad == "/dienste": return self.antwort(200, torwache_zustand())
            if m == "POST" and len(teile) == 3 and teile[0] == "dienste":
                e = torwache(teile[2], teile[1], "rest")
                return self.antwort(200 if e.get("ok") else 400, {"ok": bool(e.get("ok")), "ausgabe": e.get("text")})
            raise Fehler(404, "unbekannter Endpunkt (GET / zeigt die Liste)")
        except Fehler as e: self.antwort(e.code, {"ok": False, "fehler": e.text})
        except Exception as e:
            log(f"{m} {pfad}: {type(e).__name__}: {e}"); self.antwort(500, {"ok": False, "fehler": "interner Fehler: " + type(e).__name__})
    def do_GET(self): self.bearbeiten("GET")
    def do_POST(self): self.bearbeiten("POST")

if __name__ == "__main__":
    if not SCHLUESSEL: log("WARNUNG: SW_VERWALTER_KEY ist leer – alle Endpunkte außer /gesundheit sind gesperrt.")
    log("Zeitplan: " + ", ".join(f"{n} ({'an' if ist_an(n) else 'aus'}, alle " + (f"{iv // 3600} h" if iv >= 3600 else f"{iv // 60} min" if iv >= 60 else f"{iv} s") + ")" for n, (_, iv, _, _) in JOBS.items()))
    threading.Thread(target=zeitplaner, daemon=True).start()
    ThreadingHTTPServer(("0.0.0.0", ANSCHLUSS), H).serve_forever()
