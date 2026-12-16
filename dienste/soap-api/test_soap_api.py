"""Probelauf ohne Welt: eine falsche SOAP-Gegenstelle prüft Befehle, Schlüssel, Sperrliste und Fehlerwege.  python3 -I test_soap_api.py"""
import json, os, threading, unittest, urllib.request, urllib.error
from http.server import BaseHTTPRequestHandler, HTTPServer
gesehen = []
class Welt(BaseHTTPRequestHandler):
    def log_message(s, *a): pass
    def do_POST(s):
        d = s.rfile.read(int(s.headers["Content-Length"])).decode(); gesehen.append((s.headers.get("Authorization"), d))
        s.send_response(200); s.end_headers(); s.wfile.write(b"<result>OK &lt;3&amp;</result>")
w = HTTPServer(("127.0.0.1", 0), Welt); threading.Thread(target=w.serve_forever, daemon=True).start()
os.environ.update(SOAP_HOST="127.0.0.1", SOAP_PORT=str(w.server_port), SOAP_USER="u", SOAP_PASS="p", SW_API_KEY="geheim")
import sys; sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import soap_api
a = soap_api.ThreadingHTTPServer(("127.0.0.1", 0), soap_api.H); threading.Thread(target=a.serve_forever, daemon=True).start()
URL = f"http://127.0.0.1:{a.server_port}"
def ruf(m, p, k=None, key="geheim"):
    r = urllib.request.Request(URL + p, data=None if k is None else json.dumps(k).encode(), method=m)
    if key: r.add_header("Authorization", "Bearer " + key)
    try:
        with urllib.request.urlopen(r) as x: return x.status, json.load(x)
    except urllib.error.HTTPError as e: return e.code, json.load(e)
class T(unittest.TestCase):
    def test_gesundheit_ohne_schluessel(self): self.assertEqual(ruf("GET", "/gesundheit", key=None)[1], {"ok": True, "welt": True})
    def test_ohne_schluessel_gesperrt(self): self.assertEqual(ruf("GET", "/server", key=None)[0], 401)
    def test_falscher_schluessel(self): self.assertEqual(ruf("GET", "/server", key="x")[0], 401)
    def test_server_und_entschluesselung(self):
        c, d = ruf("GET", "/server"); self.assertEqual((c, d["ausgabe"]), (200, "OK <3&"))
    def test_ankuendigung(self):
        ruf("POST", "/ankuendigung", {"text": "Hallo <Welt>"}); self.assertIn("announce Hallo &lt;Welt&gt;", gesehen[-1][1])
    def test_zugangsdaten_an_welt(self): ruf("GET", "/server"); self.assertTrue(gesehen[-1][0].startswith("Basic "))
    def test_konto_pruefung(self):
        self.assertEqual(ruf("POST", "/konten", {"name": "a b", "passwort": "x"})[0], 400)
        self.assertEqual(ruf("POST", "/konten", {"name": "Tester", "passwort": "pw"})[0], 200)
    def test_freier_befehl_gesperrt(self):
        self.assertEqual(ruf("POST", "/befehl", {"befehl": "server shutdown 1"})[0], 403)
        self.assertEqual(ruf("POST", "/befehl", {"befehl": "account set gmlevel x 3 -1"})[0], 403)
        self.assertEqual(ruf("POST", "/befehl", {"befehl": "event activelist"})[0], 200)
        self.assertEqual(ruf("POST", "/befehl", {"befehl": "arena season start 3"})[0], 200)
    def test_neustart_halt_speichern(self):
        ruf("POST", "/neustart", {"sekunden": 30}); self.assertIn("server restart 30", gesehen[-1][1])
        ruf("POST", "/halt", {}); self.assertIn("server shutdown 10", gesehen[-1][1])
        ruf("POST", "/speichern", {}); self.assertIn("saveall", gesehen[-1][1])
        self.assertEqual(ruf("POST", "/neustart", {"sekunden": "5; x"})[0], 400)
        self.assertEqual(ruf("POST", "/neustart", {"sekunden": 0})[0], 400)
    def test_steuerzeichen(self): self.assertEqual(ruf("POST", "/ankuendigung", {"text": "a\nserver shutdown 1"})[0], 400)
    def test_post_anfuehrungszeichen(self):
        ruf("POST", "/post", {"empfaenger": "Bob", "betreff": 'a"b', "text": 'c"d'}); self.assertIn('"a\'b" "c\'d"', gesehen[-1][1])
    def test_unbekannt(self): self.assertEqual(ruf("GET", "/nix")[0], 404)
    def test_welt_aus(self):
        soap_api.WELT = ("127.0.0.1", 1); c, d = ruf("GET", "/server"); self.assertEqual(c, 503); soap_api.WELT = ("127.0.0.1", w.server_port)
if __name__ == "__main__": unittest.main()
