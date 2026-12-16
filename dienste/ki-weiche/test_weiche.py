#!/usr/bin/env python3
"""Probe der KI-Weiche gegen einen nachgebauten OpenRouter (nur Standardbibliothek).

    python3 dienste/ki-weiche/test_weiche.py

Startet einen falschen Upstream und die Weiche (Unterprozess, freie Ports, Temp-Datenordner) und prüft:
Durchreichen + Lernen, 402 → selbst antworten + Sperre, Ablauf der Sperre, Netzfehler, Begleiter/Stimmung,
Director/Website → 503, GET-Durchreichen, Pool nach Neustart.
"""
import http.server
import json
import os
import socket
import socketserver
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.request

HIER = os.path.dirname(os.path.abspath(__file__))


def frei():
    s = socket.socket()
    s.bind(("127.0.0.1", 0))
    p = s.getsockname()[1]
    s.close()
    return p


class Upstream(http.server.BaseHTTPRequestHandler):
    modus = {"status": 200, "antwort": "Ey, Brachland ist echt zu heiß, ich will nach Orgrimmar zurück."}
    treffer = []

    def log_message(self, *a):
        pass

    def antworten(self, status, body):
        roh = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(roh)))
        self.end_headers()
        self.wfile.write(roh)

    def do_GET(self):
        Upstream.treffer.append(("GET", self.path, self.headers.get("Authorization")))
        self.antworten(200, {"data": [{"id": "deepseek/deepseek-v4-flash"}]})

    def do_POST(self):
        n = int(self.headers.get("Content-Length") or 0)
        body = json.loads(self.rfile.read(n))
        Upstream.treffer.append(("POST", self.path, self.headers.get("Authorization")))
        Upstream.letzter = body
        st = Upstream.modus["status"]
        if st == "langsam":
            time.sleep(3)
            st = 200
        if st != 200:
            return self.antworten(st, {"error": {"message": "test", "code": st}})
        self.antworten(200, {"id": "x", "object": "chat.completion", "model": body.get("model"),
                             "choices": [{"index": 0, "message": {"role": "assistant", "content": Upstream.modus["antwort"]},
                                          "finish_reason": "stop"}],
                             **({"usage": {"prompt_tokens": 10, "completion_tokens": 5, "cost": Upstream.modus["kosten"]}}
                                if "kosten" in Upstream.modus else {})})


class S(socketserver.ThreadingMixIn, http.server.HTTPServer):
    daemon_threads = True


SYSTEM = ("Du bist ein Spieler in World of Warcraft 3.3.5 auf einem deutschen Server. Antworte IMMER auf Deutsch, "
          "locker und kurz wie im Spielchat (höchstens 2 Sätze).")


def gerede(name, ort, gebiet, pers="GRUMPY", thema="Beschwer dich über Reparaturkosten oder Goldmangel."):
    u = (f"Du bist ein Spieler in World of Warcraft. Name: {name}, Stufe 23 Krieger, Orc männlich, Rolle: Tank, "
         f"Fraktion: Horde. Ort: {ort}, Gebiet: {gebiet}, Kontinent: Kalimdor. ANTWORTE UNBEDINGT IM SINNE DEINER "
         f"PERSÖNLICHKEIT: {pers}: Du bist mürrisch. Es ist Nachmittag. Schreib locker und in weniger als 15 Wörtern, "
         f"auf Deutsch, wie im Spielchat. {thema}")
    return {"model": "deepseek/deepseek-v4-flash", "stream": False,
            "messages": [{"role": "system", "content": SYSTEM}, {"role": "user", "content": u}]}


def anfrage(port, body=None, pfad="/v1/chat/completions", koepfe=None):
    h = {"Content-Type": "application/json", "Authorization": "Bearer sk-test"}
    h.update(koepfe or {})
    r = urllib.request.Request(f"http://127.0.0.1:{port}{pfad}", data=None if body is None else json.dumps(body).encode(),
                               headers=h, method="GET" if body is None else "POST")
    try:
        with urllib.request.urlopen(r, timeout=10) as a:
            return a.status, a.headers.get("X-KI-Weiche"), json.loads(a.read())
    except urllib.error.HTTPError as e:
        return e.code, e.headers.get("X-KI-Weiche"), json.loads(e.read() or b"{}")


def inhalt(j):
    return j["choices"][0]["message"]["content"]


def weiche_starten(port, up_port, daten, **env):
    e = dict(os.environ, KI_PORT=str(port), KI_UPSTREAM=f"http://127.0.0.1:{up_port}/api/v1", KI_DATEN=daten,
             KI_SPERRE="2", KI_SPERRE_KREDIT="2", KI_TIMEOUT="1", KI_TIMEOUT_HINTERGRUND="10", **env)
    p = subprocess.Popen([sys.executable, "-I", os.path.join(HIER, "weiche.py")], env=e,
                         stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    for _ in range(50):
        try:
            socket.create_connection(("127.0.0.1", port), timeout=0.2).close()
            return p
        except OSError:
            time.sleep(0.1)
    raise SystemExit("Weiche startet nicht:\n" + p.stdout.read())


fehler = []


def pruefe(bed, text):
    print(("  ok   " if bed else "  FEHL ") + text)
    if not bed:
        fehler.append(text)


def main():
    up_port, port = frei(), frei()
    up = S(("127.0.0.1", up_port), Upstream)
    threading.Thread(target=up.serve_forever, daemon=True).start()
    daten = tempfile.mkdtemp(prefix="ki-weiche-test-")
    w = weiche_starten(port, up_port, daten)
    try:
        print("1. Durchreichen und Lernen")
        st, q, j = anfrage(port, gerede("Grokk", "Crossroads", "Brachland"))
        pruefe(st == 200 and q == "upstream" and inhalt(j).startswith("Ey"), f"Antwort vom Upstream ({st}, {q})")
        pruefe(Upstream.treffer[-1] == ("POST", "/api/v1/chat/completions", "Bearer sk-test"), "Pfad und Schlüssel durchgereicht")
        Upstream.modus["antwort"] = "Grokk hier, Reparatur kostet schon wieder ein Vermögen in Crossroads."
        anfrage(port, gerede("Grokk", "Crossroads", "Brachland"))
        gespeichert = open(os.path.join(daten, "beispiele", time.strftime("%Y-%m-%d") + ".jsonl"), encoding="utf-8").read()
        pruefe("{name} hier" in gespeichert and "{ort}" in gespeichert and "{gebiet}" in gespeichert and "sk-test" not in gespeichert,
               "Beispiel gespeichert, Name/Ort/Gebiet als Platzhalter, kein Schlüssel")

        print("2. Kein Guthaben (402) → selbst antworten, Sperre")
        Upstream.modus["status"] = 402
        n = len(Upstream.treffer)
        st, q, j = anfrage(port, gerede("Mara", "Die Brücke", "Steinkrallengebirge"))
        pruefe(st == 200 and q == "selbst-pool", f"Weiche antwortet selbst ({st}, {q})")
        t = inhalt(j)
        pruefe(("Mara" in t or "Die Brücke" in t or "Steinkrallengebirge" in t or t.startswith("Ey")) and "{" not in t,
               f"Satz auf den neuen Bot umgeschrieben: {t!r}")
        st, q, _ = anfrage(port, gerede("Mara", "Die Brücke", "Steinkrallengebirge"))
        pruefe(len(Upstream.treffer) == n + 1 and q == "selbst-pool", "während der Sperre kein Upstream-Aufruf")
        s = anfrage(port, pfad="/status")[2]
        pruefe(s["gesperrt"] and "402" in s["grund"], f"Status zeigt Sperre: {s['grund']}")

        print("3. Andere Arten während der Sperre")
        st, q, j = anfrage(port, {"model": "m", "messages": [{"role": "user", "content": "Bewerte die Stimmung dieser Nachricht: 'du noob'. Antworte nur …"}]})
        pruefe(st == 200 and inhalt(j) == "NEUTRAL", "Stimmung → NEUTRAL")
        st, q, j = anfrage(port, {"model": "m", "messages": [{"role": "system", "content": "… Deine Aufgabe ist es, als dein Charakter auf CURRENT EVENT zu reagieren. …"},
                                                             {"role": "user", "content": "Wie geht's?"}]})
        pruefe(st == 200 and q == "selbst-notfall" and len(inhalt(j)) > 3, f"Begleiter bekommt neutralen Satz: {inhalt(j)!r}")
        st, q, _ = anfrage(port, {"model": "m", "messages": [{"role": "user", "content": "Lenke die Gruppe"}]},
                           koepfe={"X-Title": "GermanUnityCore mod-ollama-director"})
        pruefe(st == 503, f"Director → 503 ({st})")
        st, q, _ = anfrage(port, {"model": "anthropic/claude-sonnet-5.5", "messages": [{"role": "user", "content": "Schreibe die Zeitung"}]})
        pruefe(st == 503, f"Website-Text → 503 ({st})")

        print("4. Sperre läuft ab, Upstream wieder da")
        Upstream.modus["status"] = 200
        time.sleep(2.2)
        st, q, _ = anfrage(port, gerede("Mara", "Die Brücke", "Steinkrallengebirge"))
        s = anfrage(port, pfad="/status")[2]
        pruefe(q == "upstream" and not s["gesperrt"], "nach Ablauf wieder Upstream, Sperre aufgehoben")

        print("5. Zeitüberschreitung und Netzfehler")
        Upstream.modus["status"] = "langsam"
        st, q, j = anfrage(port, {"model": "deepseek/deepseek-v4-pro", "messages": [{"role": "user", "content": "Schreibe eine Spieler-Karte"}]},
                           koepfe={"X-SW-Hintergrund": "1"})
        s = anfrage(port, pfad="/status")[2]
        pruefe(st == 200 and q == "upstream" and not s["gesperrt"], f"Hintergrund-Aufruf wartet länger und sperrt nicht ({st}, {q}, gesperrt={s['gesperrt']})")
        st, q, _ = anfrage(port, gerede("Tok", "Orgrimmar", "Durotar"))
        pruefe(st == 200 and q.startswith("selbst"), f"Zeitüberschreitung → selbst ({q})")
        Upstream.modus["status"] = 200
        time.sleep(2.2)
        up.shutdown(); up.server_close()
        time.sleep(0.2)
        st, q, j = anfrage(port, gerede("Tok", "Orgrimmar", "Durotar", pers="UNBEKANNT", thema="Frag nach Lieblingsdungeons."))
        pruefe(st == 200 and q.startswith("selbst"), f"Upstream aus → selbst, fremde Persönlichkeit fällt aufs Fach „gerede“ zurück ({q}: {inhalt(j)!r})")
    finally:
        w.terminate()
        ausgabe = w.communicate(timeout=5)[0]

    print("6. Neustart lädt den Pool")
    w = weiche_starten(port, frei(), daten, KI_MODUS="lokal")
    try:
        st, q, j = anfrage(port, gerede("Zuli", "Sen'jin", "Durotar"))
        pruefe(q == "selbst-pool" and "{" not in inhalt(j), f"nach Neustart aus dem Pool: {inhalt(j)!r}")
        s = anfrage(port, pfad="/status")[2]
        pruefe(s["pool"]["gerede"] >= 2, f"Pool-Größe {s['pool']}")
    finally:
        w.terminate()
        ausgabe += w.communicate(timeout=5)[0]
    print("7. Tagesgrenze (SW-2): Kosten zählen, ab der Grenze selbst antworten")
    up2_port = frei()
    up2 = S(("127.0.0.1", up2_port), Upstream)
    threading.Thread(target=up2.serve_forever, daemon=True).start()
    Upstream.modus.update(status=200, antwort="Grokk hier, alles teuer.", kosten=0.6)
    daten2 = tempfile.mkdtemp(prefix="ki-weiche-test-")
    w = weiche_starten(port, up2_port, daten2, KI_TAGESGRENZE="1")
    try:
        st, q, j = anfrage(port, gerede("Grokk", "Crossroads", "Brachland"))
        pruefe(q == "upstream" and Upstream.letzter.get("usage") == {"include": True}, f"1. Aufruf über Upstream, usage.include gesetzt ({q})")
        anfrage(port, gerede("Grokk", "Crossroads", "Brachland"))
        st, q, j = anfrage(port, gerede("Grokk", "Crossroads", "Brachland"))
        pruefe(st == 200 and q.startswith("selbst"), f"nach 1,20 $ (Grenze 1 $) selbst ({q})")
        pruefe(abs(float(open(os.path.join(daten2, "kosten", time.strftime("%Y-%m-%d") + ".txt")).read()) - 1.2) < 1e-6, "Tageskosten gespeichert")
    finally:
        w.terminate()
        ausgabe += w.communicate(timeout=5)[0]
        up2.shutdown(); up2.server_close()
    print("\nLog der Weiche:\n" + "\n".join("    " + z for z in ausgabe.splitlines()))
    print(f"\n{'ALLES OK' if not fehler else str(len(fehler)) + ' FEHLER'}")
    sys.exit(1 if fehler else 0)


if __name__ == "__main__":
    main()
