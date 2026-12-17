#!/usr/bin/env python3
"""Torwache: der einzige Dienst mit Zugriff auf Docker. Kein Netz, keine Shell, feste Befehlsliste.
Eingang: signierte Auftragsdateien <id>.auftrag in /torwache/auftraege (schreibt nur der Verwalter).
Ausgang: <id>.ergebnis (JSON), /torwache/zustand.json (alle 10 s) und je Ausführung eine Zeile in /torwache/protokoll.log.
Container werden nur über die Compose-Labels des eigenen Projekts gefunden, nie über Namen.
Plan und Grenzen: .claude/docs/host-helfer.md."""
import hashlib, hmac, http.client, json, os, socket, sys, time, urllib.parse
from datetime import datetime, timezone

ORDNER = os.environ.get("SW_TORWACHE_DIR", "/torwache")
AUFTRAEGE = os.path.join(ORDNER, "auftraege")
SOCKEL = os.environ.get("SW_DOCKER_SOCK", "/var/run/docker.sock")
SCHLUESSEL = os.environ.get("SW_TORWACHE_KEY", "")
TAKT = 2              # Sekunden zwischen zwei Blicken in den Auftragsordner
ZUSTAND_TAKT = 10     # Sekunden zwischen zwei zustand.json
HOECHSTALTER = 300    # ältere Aufträge gelten als abgelaufen (kein Wiedereinspielen)

# Die feste Liste: Befehl -> erlaubte Dienste. Alles andere wird abgewiesen.
DIENSTE = {"world", "auth", "cms", "web", "dashboard", "map", "register", "soap-api", "schankraum-api"}
ERLAUBT = {
    "neustarten": DIENSTE,
    "stoppen":    DIENSTE | {"db"},   # db nur für die kalte Sicherung (Nullpunkt)
    "starten":    DIENSTE | {"db"},
}
WARTEN = {"neustarten": 60, "stoppen": 180}   # Sekunden zum sauberen Beenden; stoppen = stop_grace_period der Welt (3 min)

def log(text):
    zeile = f"{datetime.now().strftime('%F %T')} {text}"
    print(zeile, flush=True)
    with open(os.path.join(ORDNER, "protokoll.log"), "a", encoding="utf-8") as f: f.write(zeile + "\n")

def signatur(schluessel, befehl, dienst, zeit, kennung):
    return hmac.new(schluessel.encode(), f"{befehl}|{dienst}|{zeit}|{kennung}".encode(), hashlib.sha256).hexdigest()

# ---- Docker-Engine-API über den Socket (nur Standardbibliothek) ----------------------------------------------------------
class _Sockel(http.client.HTTPConnection):
    def __init__(self, pfad, timeout): super().__init__("localhost", timeout=timeout); self.pfad = pfad
    def connect(self):
        self.sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM); self.sock.settimeout(self.timeout); self.sock.connect(self.pfad)

def docker(methode, pfad, timeout=30):
    c = _Sockel(SOCKEL, timeout)
    try:
        c.request(methode, pfad); r = c.getresponse(); inhalt = r.read()
        if r.status >= 400: raise RuntimeError(f"Docker {methode} {pfad.split('?')[0]}: {r.status} {inhalt[:200].decode(errors='replace')}")
        return json.loads(inhalt) if inhalt else None
    finally: c.close()

def eigenes_projekt():
    """Projektname aus den Labels des eigenen Containers (Hostname = Container-ID)."""
    return docker("GET", f"/containers/{socket.gethostname()}/json")["Config"]["Labels"]["com.docker.compose.project"]

def container(projekt, dienst=None):
    labels = [f"com.docker.compose.project={projekt}"] + ([f"com.docker.compose.service={dienst}"] if dienst else [])
    return docker("GET", "/containers/json?all=1&filters=" + urllib.parse.quote(json.dumps({"label": labels})))

# ---- Aufträge ----------------------------------------------------------------------------------------------------------
def lies_auftrag(pfad):
    d = {}
    with open(pfad, encoding="utf-8") as f:
        for zeile in f:
            if "=" in zeile: k, _, w = zeile.strip().partition("="); d[k] = w
    return d

def pruefe(kennung, a, jetzt):
    """Gibt (befehl, dienst) zurück oder wirft ValueError mit verständlichem Grund."""
    befehl, dienst, zeit = a.get("befehl", ""), a.get("dienst", ""), a.get("zeit", "")
    if not SCHLUESSEL: raise ValueError("kein Schlüssel eingerichtet (SW_TORWACHE_KEY)")
    if not zeit.isdigit(): raise ValueError("zeit fehlt")
    if not hmac.compare_digest(a.get("sig", ""), signatur(SCHLUESSEL, befehl, dienst, zeit, kennung)): raise ValueError("Signatur falsch")
    if abs(jetzt - int(zeit)) > HOECHSTALTER: raise ValueError("Auftrag abgelaufen")
    if befehl not in ERLAUBT: raise ValueError(f"Befehl nicht erlaubt: {befehl}")
    if dienst not in ERLAUBT[befehl]: raise ValueError(f"Dienst nicht erlaubt für {befehl}: {dienst}")
    return befehl, dienst

def ausfuehren(projekt, befehl, dienst):
    liste = container(projekt, dienst)
    if not liste: raise ValueError(f"Dienst {dienst} hat keinen Container")
    for c in liste:
        if befehl == "neustarten": docker("POST", f"/containers/{c['Id']}/restart?t={WARTEN['neustarten']}", timeout=WARTEN["neustarten"] + 30)
        elif befehl == "stoppen": docker("POST", f"/containers/{c['Id']}/stop?t={WARTEN['stoppen']}", timeout=WARTEN["stoppen"] + 30)
        elif befehl == "starten": docker("POST", f"/containers/{c['Id']}/start")
    return f"{befehl} {dienst}: {len(liste)} Container"

def schreibe(pfad, daten):
    with open(pfad + ".neu", "w", encoding="utf-8") as f: json.dump(daten, f, ensure_ascii=False)
    os.chmod(pfad + ".neu", 0o644); os.replace(pfad + ".neu", pfad)

def bearbeite(projekt, jetzt=None):
    for name in sorted(os.listdir(AUFTRAEGE)):
        if not name.endswith(".auftrag"): continue
        kennung = name[:-len(".auftrag")]; pfad = os.path.join(AUFTRAEGE, name)
        try: a = lies_auftrag(pfad)
        except OSError: continue
        os.remove(pfad)   # jeder Auftrag genau einmal, auch wenn er scheitert
        ergebnis = {"id": kennung, "befehl": a.get("befehl"), "dienst": a.get("dienst"), "absender": a.get("absender", "?")}
        if not all(c.isalnum() or c in "-_" for c in kennung):
            log(f"abgewiesen: ungültige Auftrags-ID {kennung!r}"); continue
        try:
            befehl, dienst = pruefe(kennung, a, int(jetzt or time.time()))
            ergebnis.update(ok=True, text=ausfuehren(projekt, befehl, dienst))
        except Exception as e:
            ergebnis.update(ok=False, text=str(e))
        ergebnis["zeit"] = int(time.time())
        schreibe(os.path.join(AUFTRAEGE, kennung + ".ergebnis"), ergebnis)
        log(f"{kennung} von {ergebnis['absender']}: {ergebnis['befehl']} {ergebnis['dienst']} -> {'ok' if ergebnis['ok'] else 'FEHLER'}: {ergebnis['text']}")

def epoche(zeit):
    """Docker-Zeit (2026-12-16T14:21:23.7071Z) in Sekunden; 0 für „nie“ (0001-01-01…)."""
    if not zeit or zeit.startswith("0001-"): return 0
    return int(datetime.strptime(zeit[:19], "%Y-%m-%dT%H:%M:%S").replace(tzinfo=timezone.utc).timestamp())

def zustand(projekt):
    dienste = {}
    for c in container(projekt):
        l = c.get("Labels", {}); status = c.get("Status", "")
        gesund = "gesund" if "(healthy)" in status else "krank" if "(unhealthy)" in status else "startet" if "(health: starting)" in status else None
        s = docker("GET", f"/containers/{c['Id']}/json").get("State", {})
        dienste[l.get("com.docker.compose.service", "?")] = {"zustand": c.get("State"), "gesund": gesund, "status": status,
            "gestartet": epoche(s.get("StartedAt")), "beendet": epoche(s.get("FinishedAt")), "exit": s.get("ExitCode"),
            "speicher_voll": bool(s.get("OOMKilled")), "neustarts": c.get("RestartCount", 0)}
    schreibe(os.path.join(ORDNER, "zustand.json"), {"zeit": int(time.time()), "projekt": projekt, "dienste": dienste})

def aufraeumen(alter=86400):
    """Ergebnisse älter als einen Tag weg (der Verwalter hat sie längst gelesen)."""
    grenze = time.time() - alter
    for name in os.listdir(AUFTRAEGE):
        p = os.path.join(AUFTRAEGE, name)
        if name.endswith(".ergebnis") and os.path.getmtime(p) < grenze: os.remove(p)

if __name__ == "__main__":
    os.makedirs(AUFTRAEGE, exist_ok=True); os.chmod(AUFTRAEGE, 0o1777)   # der Verwalter läuft als nobody und legt hier Aufträge ab
    if not SCHLUESSEL: log("WARNUNG: SW_TORWACHE_KEY ist leer – alle Aufträge werden abgewiesen.")
    projekt = eigenes_projekt()
    log(f"Torwache bereit: Projekt {projekt}, Befehle {', '.join(f'{b} ({len(d)} Dienste)' for b, d in ERLAUBT.items())}")
    letzter_zustand = 0
    while True:
        try:
            bearbeite(projekt)
            if time.time() - letzter_zustand >= ZUSTAND_TAKT:
                zustand(projekt); aufraeumen(); letzter_zustand = time.time()
        except Exception as e:
            log(f"Fehler: {type(e).__name__}: {e}")   # nie still; nächster Takt versucht es wieder
        time.sleep(TAKT)
