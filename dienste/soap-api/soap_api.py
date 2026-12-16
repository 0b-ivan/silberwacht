#!/usr/bin/env python3
"""REST-Vermittler (JSON) vor dem SOAP-Anschluss der Welt. Nur diesen Dienst kennen Benutzer und Passwort der Welt;
die anderen Dienste sprechen http://soap-api:8080 mit einem eigenen Schlüssel. Nur Standardbibliothek."""
import base64, hmac, http.client, json, os, re, sys, urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

WELT = (os.environ.get("SOAP_HOST", "world"), int(os.environ.get("SOAP_PORT", "7878")))
BENUTZER, PASSWORT = os.environ.get("SOAP_USER", ""), os.environ.get("SOAP_PASS", "")
SCHLUESSEL = os.environ.get("SW_API_KEY", "")
ZEIT = float(os.environ.get("SOAP_TIMEOUT", "10"))
ANSCHLUSS = int(os.environ.get("SW_API_PORT", "8080"))

# Freie Befehle nur mit diesen Anfangswörtern (GM-Konsole, kein Zugriff auf account, shutdown, server set …)
ERLAUBT = ("server info", "event", "worldstate", "wareffort", "kapitel", "reload", "ticket", "announce", "notify", "neustart", "arena season", "send mail")
NACHLADEN = re.compile(r"^[a-z_]{3,40}$")
STEUER = re.compile(r"[\x00-\x1f\x7f]")
NAME = re.compile(r"^[A-Za-z0-9]{2,16}$")

class Fehler(Exception):
    def __init__(s, code, text): super().__init__(text); s.code, s.text = code, text

def sauber(wert, was, laenge=1000):
    if not isinstance(wert, str) or not wert.strip(): raise Fehler(400, f"{was} fehlt")
    if STEUER.search(wert): raise Fehler(400, f"{was} enthält Steuerzeichen")
    if len(wert) > laenge: raise Fehler(400, f"{was} ist zu lang")
    return wert.strip()

def soap(befehl):
    """Schickt einen GM-Befehl an die Welt und gibt die Ausgabe zurück."""
    xml = ('<?xml version="1.0" encoding="utf-8"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" '
           'xmlns:ns1="urn:AC"><SOAP-ENV:Body><ns1:executeCommand><command>%s</command></ns1:executeCommand></SOAP-ENV:Body></SOAP-ENV:Envelope>'
           % befehl.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;"))
    kopf = {"Content-Type": "text/xml", "Authorization": "Basic " + base64.b64encode(f"{BENUTZER}:{PASSWORT}".encode()).decode()}
    try:
        c = http.client.HTTPConnection(*WELT, timeout=ZEIT); c.request("POST", "/", xml.encode(), kopf)
        r = c.getresponse(); d = r.read().decode("utf-8", "replace"); c.close()
    except (OSError, http.client.HTTPException) as e:
        raise Fehler(503, "Welt nicht erreichbar (aus, im Start oder SOAP aus): " + str(e))
    m = re.search(r"<result>([\s\S]*?)</result>", d)
    if m: return entschluesseln(m.group(1))
    f = re.search(r"<faultstring>([\s\S]*?)</faultstring>", d)
    raise Fehler(401 if r.status == 401 else 502, entschluesseln(f.group(1)) if f else f"unerwartete Antwort der Welt (HTTP {r.status})")

def entschluesseln(t):
    return t.replace("&#xD;", "").replace("&lt;", "<").replace("&gt;", ">").replace("&quot;", '"').replace("&amp;", "&").strip()

def freier_befehl(b):
    b = sauber(b.get("befehl"), "befehl", 500)
    if not any(b == v or b.startswith(v + " ") for v in ERLAUBT): raise Fehler(403, "Befehl nicht freigegeben")
    return b

# Benannte Endpunkte: (Methode, Pfad) -> Funktion(Körper) -> Befehl
def e_server(b): return "server info"
def e_ankuendigung(b): return "announce " + sauber(b.get("text"), "text", 255)
def e_post(b):
    ziel = sauber(b.get("empfaenger"), "empfaenger", 12)
    if not NAME.match(ziel): raise Fehler(400, "empfaenger ist kein gültiger Name")
    betreff = sauber(b.get("betreff"), "betreff", 100).replace('"', "'"); text = sauber(b.get("text"), "text", 1000).replace('"', "'")
    return f'send mail {ziel} "{betreff}" "{text}"'
def e_konto(b):
    n, p = sauber(b.get("name"), "name", 16), sauber(b.get("passwort"), "passwort", 16)
    if not NAME.match(n): raise Fehler(400, "name: nur Buchstaben und Ziffern, 2–16 Zeichen")
    if " " in p: raise Fehler(400, "passwort darf keine Leerzeichen enthalten")
    return f"account create {n} {p}"
def e_nachladen(b):
    t = sauber(b.get("tabelle"), "tabelle", 40)
    if not NACHLADEN.match(t): raise Fehler(400, "tabelle ungültig")
    return "reload " + t
def _sekunden(b):
    s = b.get("sekunden", 10)
    if not isinstance(s, int) or isinstance(s, bool) or not 1 <= s <= 3600: raise Fehler(400, "sekunden: ganze Zahl 1–3600")
    return s
# Neustart/Halt für den Zeitalterwechsel (Verwalter): Die Welt beendet sich, Docker startet den Container neu, der Entrypoint liest die
# neue Phase bzw. wartet, solange /auftraege/welt.halt liegt.
def e_neustart(b): return f"server restart {_sekunden(b)}"
def e_halt(b): return f"server shutdown {_sekunden(b)}"
def e_speichern(b): return "saveall"
PFADE = {("GET", "/server"): e_server, ("POST", "/ankuendigung"): e_ankuendigung, ("POST", "/post"): e_post,
         ("POST", "/konten"): e_konto, ("POST", "/nachladen"): e_nachladen, ("POST", "/befehl"): freier_befehl,
         ("POST", "/neustart"): e_neustart, ("POST", "/halt"): e_halt, ("POST", "/speichern"): e_speichern}
BESCHREIBUNG = {"GET /gesundheit": "lebt der Vermittler, ist die Welt erreichbar (ohne Schlüssel)",
  "GET /server": "Welt-Zustand (server info)", "POST /ankuendigung": {"text": "…"},
  "POST /post": {"empfaenger": "Name", "betreff": "…", "text": "…"}, "POST /konten": {"name": "…", "passwort": "…"},
  "POST /nachladen": {"tabelle": "gm_tickets"},
  "POST /neustart": {"sekunden": 10}, "POST /halt": {"sekunden": 10}, "POST /speichern": {}, "POST /befehl": {"befehl": "event activelist"},
  "Schlüssel": "Header Authorization: Bearer <SW_API_KEY>"}

class H(BaseHTTPRequestHandler):
    server_version = "sw-soap-api"
    def log_message(self, f, *a): pass
    def antwort(self, code, daten):
        k = json.dumps(daten, ensure_ascii=False).encode()
        self.send_response(code); self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(k))); self.end_headers(); self.wfile.write(k)
    def bearbeiten(self, methode):
        pfad = urllib.parse.urlparse(self.path).path.rstrip("/") or "/"
        try:
            if methode == "GET" and pfad == "/gesundheit":
                try: soap("server info"); welt = True
                except Fehler as e: welt = e.code == 401 or e.code == 502   # Welt antwortet, aber Zugang/Fehler
                return self.antwort(200, {"ok": True, "welt": welt})
            if methode == "GET" and pfad == "/": return self.antwort(200, BESCHREIBUNG)
            if not SCHLUESSEL: raise Fehler(503, "kein Schlüssel eingerichtet (SW_API_KEY)")
            gegeben = self.headers.get("Authorization", "").removeprefix("Bearer ").strip()
            if not hmac.compare_digest(gegeben.encode(), SCHLUESSEL.encode()): raise Fehler(401, "Schlüssel falsch")
            fn = PFADE.get((methode, pfad))
            if not fn: raise Fehler(404, "unbekannter Endpunkt (GET / zeigt die Liste)")
            n = int(self.headers.get("Content-Length") or 0)
            if n > 16384: raise Fehler(413, "Anfrage zu groß")
            try: koerper = json.loads(self.rfile.read(n) or b"{}")
            except ValueError: raise Fehler(400, "Körper ist kein JSON")
            if not isinstance(koerper, dict): raise Fehler(400, "Körper muss ein Objekt sein")
            befehl = fn(koerper)
            print(f"{methode} {pfad} → {befehl.split(' ')[0]} {befehl.split(' ')[1] if ' ' in befehl and pfad != '/konten' else ''}".strip(), flush=True)
            self.antwort(200, {"ok": True, "ausgabe": soap(befehl)})
        except Fehler as e: self.antwort(e.code, {"ok": False, "fehler": e.text})
        except Exception as e: self.antwort(500, {"ok": False, "fehler": "interner Fehler: " + type(e).__name__})
    def do_GET(self): self.bearbeiten("GET")
    def do_POST(self): self.bearbeiten("POST")

if __name__ == "__main__":
    if not SCHLUESSEL: print("WARNUNG: SW_API_KEY ist leer – alle Endpunkte außer /gesundheit sind gesperrt.", file=sys.stderr, flush=True)
    ThreadingHTTPServer(("0.0.0.0", ANSCHLUSS), H).serve_forever()
