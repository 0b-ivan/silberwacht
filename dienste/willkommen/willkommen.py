#!/usr/bin/env python3
"""willkommen: eine einzige Seite für den Anfang. Solange die Einrichtung offen ist, zeigt sie den Einrichtungsschlüssel und den Weg zur Website.
Danach zeigt sie nichts Geheimes mehr. Nur Standardbibliothek. Compose veröffentlicht den Port ausschließlich auf 127.0.0.1 des Rechners;
zusätzlich antwortet der Dienst nur auf die Host-Namen localhost/127.0.0.1/[::1] (Schutz vor DNS-Umleitung)."""
import html, os, re, sys, threading, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

GEHEIM_ENV = os.environ.get("SW_GEHEIM_ENV", "/geheim/env")
OFFEN = os.environ.get("SW_OFFEN", "/auftraege/einrichtung.offen")
WEB_PORT = os.environ.get("SW_WEB_PORT", "80")
ANSCHLUSS = int(os.environ.get("SW_API_PORT", "8080"))
ERLAUBT = {"localhost", "127.0.0.1", "[::1]"}

def schluessel():
    try: t = open(GEHEIM_ENV, encoding="utf-8").read()
    except OSError: return None
    m = re.search(r"SW_EINRICHTUNGSSCHLUESSEL='([A-Z2-9-]+)'", t)
    return m.group(1) if m else None

def offen(): return os.path.exists(OFFEN)

def seite():
    web = f"http://127.0.0.1{'' if WEB_PORT == '80' else ':' + WEB_PORT}/"
    if offen() and (k := schluessel()):
        inhalt = f"""<h1>Willkommen bei Silberwacht</h1>
<p>Der Server ist bereit und wartet auf seine Einrichtung. So geht es weiter:</p>
<ol><li>Öffne die Website: <a href="{html.escape(web)}">{html.escape(web)}</a></li>
<li>Gib dort diesen Einrichtungsschlüssel ein:</li></ol>
<p class="schluessel">{html.escape(k)}</p>
<p class="klein">Dieser Schlüssel ist nur auf diesem Rechner sichtbar. Die Welt bleibt aus (keine Bots, keine Anmeldung), bis du die Einrichtung abschließt.
Auf einem entfernten Rechner: <code>docker compose run --rm --no-deps init schluessel</code></p>"""
    elif offen():
        inhalt = "<h1>Einrichtung offen</h1><p>Der Schlüssel konnte nicht gelesen werden. Hat der Dienst <code>init</code> gelaufen? (<code>docker compose logs init</code>)</p>"
    else:
        inhalt = f'<h1>Die Einrichtung ist abgeschlossen</h1><p>Zur Website: <a href="{html.escape(web)}">{html.escape(web)}</a></p>'
    return f"""<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Silberwacht Willkommen</title><style>
:root{{--bg:#f6f4ee;--fg:#1d1b16;--akzent:#7a5a14;--feld:#fff}}
@media (prefers-color-scheme:dark){{:root{{--bg:#16140f;--fg:#ece7da;--akzent:#e0b84e;--feld:#221f17}}}}
body{{background:var(--bg);color:var(--fg);font:18px/1.5 system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1rem}}
a{{color:var(--akzent)}}h1{{font-size:1.6rem}}.schluessel{{font:700 2rem/1.2 ui-monospace,monospace;letter-spacing:.08em;background:var(--feld);
border:2px solid var(--akzent);border-radius:.5rem;padding:1rem;text-align:center;user-select:all}}.klein{{font-size:.9rem;opacity:.8}}code{{background:var(--feld);padding:0 .3em}}
</style></head><body>{inhalt}</body></html>"""

class H(BaseHTTPRequestHandler):
    server_version = "sw-willkommen"
    def log_message(self, f, *a): pass
    def senden(self, code, typ, koerper):
        k = koerper.encode()
        self.send_response(code); self.send_header("Content-Type", typ); self.send_header("Content-Length", str(len(k)))
        self.send_header("Cache-Control", "no-store"); self.send_header("X-Frame-Options", "DENY"); self.send_header("Referrer-Policy", "no-referrer")
        self.end_headers(); self.wfile.write(k)
    def do_GET(self):
        if self.path == "/gesundheit": return self.senden(200, "text/plain", "ok")
        host = re.sub(r":\d+$", "", self.headers.get("Host", "")).lower()
        if host not in ERLAUBT: return self.senden(403, "text/plain; charset=utf-8", "Nur über localhost erreichbar.")
        if self.path.split("?")[0] != "/": return self.senden(404, "text/plain; charset=utf-8", "Nicht gefunden.")
        self.senden(200, "text/html; charset=utf-8", seite())

def beobachten(server):
    """Nach der Einrichtung gibt es nichts mehr zu zeigen: Der Dienst beendet sich (Exit 0, Compose startet ihn wegen restart: on-failure nicht neu)."""
    while offen(): time.sleep(5)
    print("Einrichtung abgeschlossen – Willkommensseite beendet sich.", flush=True)
    server.shutdown()

if __name__ == "__main__":
    if not offen():   # z. B. bei jedem späteren `docker compose up`: gar nicht erst starten
        print("Einrichtung ist abgeschlossen – nichts zu zeigen, beende mich.", flush=True); sys.exit(0)
    s = ThreadingHTTPServer(("0.0.0.0", ANSCHLUSS), H)
    threading.Thread(target=beobachten, args=(s,), daemon=True).start()
    s.serve_forever()
