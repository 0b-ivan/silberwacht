"""Probelauf: Schlüssel nur bei offener Einrichtung, Host-Prüfung, kein Schlüssel nach Abschluss.  python3 -I test_willkommen.py"""
import http.client, os, sys, tempfile, threading, unittest
T = tempfile.mkdtemp()
os.environ.update(SW_GEHEIM_ENV=T + "/env", SW_OFFEN=T + "/offen", SW_WEB_PORT="8080")
open(T + "/env", "w").write("export SW_EINRICHTUNGSSCHLUESSEL='ABCD-EFGH-JKLM-NPQR'\n")
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import willkommen as w
s = w.ThreadingHTTPServer(("127.0.0.1", 0), w.H); threading.Thread(target=s.serve_forever, daemon=True).start()
def hole(pfad="/", host="localhost"):
    c = http.client.HTTPConnection("127.0.0.1", s.server_port); c.request("GET", pfad, headers={"Host": host + ":8099"}); r = c.getresponse(); return r.status, r.read().decode(), r.headers
class T_(unittest.TestCase):
    def setUp(self): open(T + "/env", "w").write("export SW_EINRICHTUNGSSCHLUESSEL='ABCD-EFGH-JKLM-NPQR'\n")
    def test_offen_zeigt_schluessel(self):
        open(T + "/offen", "w").write("hash=x\n"); c, t, h = hole(); self.assertEqual(c, 200); self.assertIn("ABCD-EFGH-JKLM-NPQR", t); self.assertIn("http://127.0.0.1:8080/", t)
        self.assertEqual(h["Cache-Control"], "no-store")
    def test_abgeschlossen_zeigt_nichts_geheimes(self):
        if os.path.exists(T + "/offen"): os.remove(T + "/offen")
        c, t, _ = hole(); self.assertEqual(c, 200); self.assertNotIn("ABCD", t); self.assertIn("abgeschlossen", t)
    def test_fremder_host_abgewiesen(self):
        open(T + "/offen", "w").write("hash=x\n"); c, t, _ = hole(host="boese.example"); self.assertEqual(c, 403); self.assertNotIn("ABCD", t)
    def test_nur_wurzel_und_gesundheit(self):
        self.assertEqual(hole("/geheim")[0], 404); self.assertEqual(hole("/gesundheit", host="egal")[0], 200)
    def test_html_maskiert(self):
        open(T + "/env", "w").write("export SW_EINRICHTUNGSSCHLUESSEL='<script>'\n"); open(T + "/offen", "w").write("x"); c, t, _ = hole(); self.assertNotIn("<script>", t)
class Beenden(unittest.TestCase):
    def test_beobachter_beendet_den_server_nach_der_einrichtung(self):
        open(T + "/offen", "w").write("x"); srv = w.ThreadingHTTPServer(("127.0.0.1", 0), w.H)
        t = threading.Thread(target=srv.serve_forever, daemon=True); t.start()
        w.time.sleep, orig = (lambda s: orig(0.05)), w.time.sleep
        try:
            b = threading.Thread(target=w.beobachten, args=(srv,), daemon=True); b.start(); orig(0.2); self.assertTrue(t.is_alive())   # offen: läuft
            os.remove(T + "/offen"); b.join(2); t.join(2); self.assertFalse(t.is_alive())                                              # fertig: beendet
        finally: w.time.sleep = orig
if __name__ == "__main__": unittest.main()
