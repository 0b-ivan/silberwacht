"""Probelauf für stream.py ohne Box: lokaler Ordner als Quelle.  PYTHONPATH=. python3 test_stream.py"""
import hashlib, os, shutil, sys, tempfile, unittest
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import einrichtung as ei
import stream
from einrichtung import Abbruch

def md5(b): return hashlib.md5(b).hexdigest()

class K:
    def __init__(s, d):
        s.einstellungen, s.auftraege = d + "/einst", d + "/auftraege"
        os.makedirs(s.einstellungen); os.makedirs(s.auftraege)

class T(unittest.TestCase):
    def setUp(self):
        self.d = tempfile.mkdtemp(); self.k = K(self.d)
        self.q, self.z = self.d + "/quelle", self.d + "/ziel"
        os.makedirs(self.q + "/base"); os.makedirs(self.q + "/updates/obj")
        self.dateien = {"Data/a.MPQ": b"a" * 1000, "Data/b.MPQ": b"bb" * 700}
        zeilen = ["# Test", "textstand=1"]
        for pfad, inh in self.dateien.items():
            open(f"{self.q}/updates/obj/{md5(inh)}", "wb").write(inh)
            zeilen.append(f"datei={pfad}\t{len(inh)}\t{md5(inh)}")
        open(self.q + "/updates/manifest.txt", "w").write("\n".join(zeilen) + "\n")
        open(self.q + "/base/stueck.bin", "wb").write(b"x" * 5000)
        ei._umgebung_setzen(self.k.einstellungen + "/env", {"SW_STREAM_QUELLE": self.q})
        os.environ["SW_STREAM_ZIEL"] = self.z
    def auftrag(self, befehl, opt=""):
        aid = "t" + befehl[-4:]
        open(f"{self.k.auftraege}/{aid}.auftrag", "w").write(f"befehl={befehl}\noptionen={opt}\n"); return aid
    def status(self, aid): return ei._kv(f"{self.k.auftraege}/{aid}.status").get("zustand")
    def test_holen_und_pruefen(self):
        aid = self.auftrag("stream-holen"); self.assertEqual(stream.offener_auftrag(self.k.auftraege), aid)
        self.assertIn("2 Dateien laut Manifest", stream.ausfuehren(aid, self.k)); self.assertEqual(self.status(aid), "fertig")
        self.assertEqual(open(self.z + "/base/stueck.bin", "rb").read(), b"x" * 5000)
        self.assertIsNone(stream.offener_auftrag(self.k.auftraege))
        a2 = self.auftrag("stream-pruefen", "voll"); self.assertIn("md5 geprüft", stream.ausfuehren(a2, self.k))
    def test_manifest_kommt_zuletzt(self):   # fehlt eine Datei der Quelle, bleibt kein Manifest im Ziel zurück, das einen halben Stand zeigt
        os.remove(f"{self.q}/updates/obj/{md5(self.dateien['Data/b.MPQ'])}")
        aid = self.auftrag("stream-holen")
        with self.assertRaises(RuntimeError) as c: stream.ausfuehren(aid, self.k)
        self.assertIn("Abweichungen", str(c.exception)); self.assertEqual(self.status(aid), "fehler")
        self.assertFalse(os.path.exists(self.z + "/updates/manifest.txt"))   # kein Manifest, das ins Leere zeigt
        self.assertFalse(os.path.exists(self.z + "/.manifest-neu"))
    def test_beschaedigte_datei(self):
        stream.ausfuehren(self.auftrag("stream-holen"), self.k)
        f = f"{self.z}/updates/obj/{md5(self.dateien['Data/a.MPQ'])}"; open(f, "wb").write(b"b" * 1000)   # gleiche Größe, anderer Inhalt
        self.assertEqual(stream.pruefen(self.z), [])                         # Größe allein erkennt es nicht
        self.assertEqual(len(stream.pruefen(self.z, voll=True)), 1)          # md5 schon
    def test_ohne_quelle_und_schluessel(self):
        ei._umgebung_setzen(self.k.einstellungen + "/env", {"SW_STREAM_QUELLE": ""})
        with self.assertRaises(RuntimeError) as c: stream.ausfuehren(self.auftrag("stream-holen"), self.k)
        self.assertIn("SW_STREAM_QUELLE", str(c.exception))
        ei._umgebung_setzen(self.k.einstellungen + "/env", {"SW_STREAM_QUELLE": "u1-sub1@box.example:"})
        with self.assertRaises(RuntimeError) as c: stream.ausfuehren(self.auftrag("stream-pruefen")[:-1] + "x" and self.auftrag("stream-holen"), self.k)
        self.assertIn("Schlüssel fehlt", str(c.exception))
    def test_rsync_befehl_fuer_die_box(self):
        cfg = stream.einstellungen(self.k); cfg.update(quelle="u1-sub1@box.example:", port="23", schluessel="/k")
        c = stream.rsync_befehl(cfg, "/ziel", ["x"])
        self.assertEqual(c[-2:], ["u1-sub1@box.example:", "/ziel/"]); self.assertIn("-e", c); self.assertIn("-p 23", c[c.index("-e") + 1])
    def test_uebernahme_aus_dem_assistenten(self):
        key = "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAA\n-----END OPENSSH PRIVATE KEY-----"
        aid = "ta1"
        open(f"{self.k.auftraege}/{aid}.auftrag", "w").write("befehl=stream-holen\nquelle=u1-sub1@box.example:\nport=2222\n")
        open(f"{self.k.auftraege}/{aid}.stream-schluessel", "w").write(key + "\n")
        self.assertTrue(stream.uebernehmen(self.k, aid))
        pfad = self.k.einstellungen + "/stream-box.key"
        self.assertEqual(oct(os.stat(pfad).st_mode & 0o777), "0o600"); self.assertEqual(open(pfad).read().strip(), key)
        self.assertFalse(os.path.exists(f"{self.k.auftraege}/{aid}.stream-schluessel"))     # Übergabedatei weg
        env = ei._umgebung_lesen(self.k.einstellungen + "/env")
        self.assertEqual((env["SW_STREAM_QUELLE"], env["SW_STREAM_PORT"]), ("u1-sub1@box.example:", "2222"))
    def test_uebernahme_lehnt_boeses_ab(self):
        for quelle in ("-e@x:", "u@h:;rm -rf /", "nur-ein-pfad", "u@h: x"):
            open(f"{self.k.auftraege}/tb.auftrag", "w").write(f"befehl=stream-holen\nquelle={quelle}\n")
            with self.assertRaises(Abbruch, msg=quelle): stream.uebernehmen(self.k, "tb")
        open(f"{self.k.auftraege}/tc.auftrag", "w").write("befehl=stream-holen\nquelle=u@h:\nport=99999\n")
        with self.assertRaises(Abbruch): stream.uebernehmen(self.k, "tc")
        open(f"{self.k.auftraege}/td.auftrag", "w").write("befehl=stream-holen\nquelle=u@h:\n")
        open(f"{self.k.auftraege}/td.stream-schluessel", "w").write("kein schluessel")
        with self.assertRaises(Abbruch): stream.uebernehmen(self.k, "td")
        self.assertFalse(os.path.exists(self.k.einstellungen + "/stream-box.key"))
    def test_auftrag_ohne_werte_aendert_nichts(self):
        open(f"{self.k.auftraege}/te.auftrag", "w").write("befehl=stream-holen\n"); self.assertFalse(stream.uebernehmen(self.k, "te"))
    def test_manifest_defekt(self):
        stream.ausfuehren(self.auftrag("stream-holen"), self.k)
        open(self.z + "/updates/manifest.txt", "a").write("datei=kaputt\t12\n")
        with self.assertRaises(Exception): stream.pruefen(self.z)

if __name__ == "__main__": unittest.main()
