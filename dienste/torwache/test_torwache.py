#!/usr/bin/env python3
"""Tests ohne Docker: Signatur, feste Liste, Ablauf, ungültige IDs. Aufruf: python3 -I test_torwache.py"""
import json, os, sys, tempfile, unittest
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
os.environ["SW_TORWACHE_DIR"] = tempfile.mkdtemp(); os.environ["SW_TORWACHE_KEY"] = "k"
import torwache as t

class Torwache(unittest.TestCase):
    def setUp(self):
        os.makedirs(t.AUFTRAEGE, exist_ok=True)
        for n in os.listdir(t.AUFTRAEGE): os.remove(os.path.join(t.AUFTRAEGE, n))
        self.aufrufe = []; t.ausfuehren = lambda p, b, d: self.aufrufe.append((b, d)) or f"{b} {d}: 1 Container"
    def lege(self, kennung, befehl, dienst, zeit=1000, sig=None):
        sig = sig or t.signatur("k", befehl, dienst, str(zeit), kennung)
        open(os.path.join(t.AUFTRAEGE, kennung + ".auftrag"), "w").write(f"befehl={befehl}\ndienst={dienst}\nzeit={zeit}\nabsender=test\nsig={sig}\n")
    def ergebnis(self, kennung): return json.load(open(os.path.join(t.AUFTRAEGE, kennung + ".ergebnis")))
    def test_gueltig_wird_ausgefuehrt_und_entfernt(self):
        self.lege("a1", "neustarten", "world"); t.bearbeite("p", jetzt=1000)
        self.assertEqual(self.aufrufe, [("neustarten", "world")]); self.assertTrue(self.ergebnis("a1")["ok"])
        self.assertFalse(os.path.exists(os.path.join(t.AUFTRAEGE, "a1.auftrag")))
    def test_signatur_falsch(self):
        self.lege("a2", "neustarten", "world", sig="0" * 64); t.bearbeite("p", jetzt=1000)
        self.assertEqual(self.aufrufe, []); self.assertIn("Signatur", self.ergebnis("a2")["text"])
    def test_dienst_nicht_auf_der_liste(self):
        self.lege("a3", "neustarten", "db"); self.lege("a4", "neustarten", "init"); t.bearbeite("p", jetzt=1000)
        self.assertEqual(self.aufrufe, []); self.assertIn("nicht erlaubt", self.ergebnis("a3")["text"])
    def test_befehl_nicht_auf_der_liste(self):
        self.lege("a5", "entfernen", "world"); t.bearbeite("p", jetzt=1000)
        self.assertEqual(self.aufrufe, []); self.assertIn("Befehl nicht erlaubt", self.ergebnis("a5")["text"])
    def test_db_nur_stoppen_und_starten(self):
        self.lege("a6", "stoppen", "db"); t.bearbeite("p", jetzt=1000); self.assertEqual(self.aufrufe, [("stoppen", "db")])
    def test_abgelaufen(self):
        self.lege("a7", "neustarten", "world", zeit=1000); t.bearbeite("p", jetzt=1000 + t.HOECHSTALTER + 1)
        self.assertEqual(self.aufrufe, []); self.assertIn("abgelaufen", self.ergebnis("a7")["text"])
    def test_signatur_bindet_den_dienst(self):
        sig = t.signatur("k", "neustarten", "world", "1000", "a8"); self.lege("a8", "neustarten", "cms", sig=sig); t.bearbeite("p", jetzt=1000)
        self.assertEqual(self.aufrufe, [])
    def test_ungueltige_id(self):
        self.lege("a.b", "neustarten", "world"); t.bearbeite("p", jetzt=1000)
        self.assertEqual(self.aufrufe, []); self.assertEqual(os.listdir(t.AUFTRAEGE), [])
    def test_dockerzeit(self):
        self.assertEqual(t.epoche("0001-01-01T00:00:00Z"), 0); self.assertEqual(t.epoche("1970-01-01T00:01:40.123456789Z"), 100)
    def test_ohne_schluessel(self):
        alt = t.SCHLUESSEL; t.SCHLUESSEL = ""
        try: self.lege("a9", "neustarten", "world"); t.bearbeite("p", jetzt=1000); self.assertEqual(self.aufrufe, [])
        finally: t.SCHLUESSEL = alt

if __name__ == "__main__": unittest.main(verbosity=1)
