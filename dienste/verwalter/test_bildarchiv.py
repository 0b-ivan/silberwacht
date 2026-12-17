"""Probelauf für bildarchiv.py ohne Box: lokaler Ordner als Quelle.  python3 test_bildarchiv.py"""
import hashlib, json, os, shutil, sys, tempfile, unittest
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import einrichtung as ei
import bildarchiv
from einrichtung import Abbruch

def sha(b): return hashlib.sha256(b).hexdigest()

class K:
    def __init__(s, d):
        s.einstellungen, s.auftraege = d + "/einst", d + "/auftraege"
        os.makedirs(s.einstellungen); os.makedirs(s.auftraege)

class T(unittest.TestCase):
    def setUp(self):
        self.d = tempfile.mkdtemp(); self.k = K(self.d)
        self.q, self.z = self.d + "/quelle/bildarchiv", self.d + "/ziel"
        self.bilder = {"2026/11/a.jpg": b"a" * 900, "2026/12/b.jpg": b"bb" * 500}
        self.schreibe_quelle(self.bilder)
        ei._umgebung_setzen(self.k.einstellungen + "/env", {"SW_STREAM_QUELLE": self.d + "/quelle"})
    def tearDown(self): shutil.rmtree(self.d, ignore_errors=True)
    def schreibe_quelle(self, bilder, kaputt=None):
        shutil.rmtree(self.q, ignore_errors=True)
        eintraege = []
        for datei, inh in bilder.items():
            os.makedirs(os.path.dirname(f"{self.q}/{datei}"), exist_ok=True)
            open(f"{self.q}/{datei}", "wb").write(kaputt if kaputt and datei == next(iter(bilder)) else inh)
            eintraege.append({"datei": datei, "sha256": sha(inh), "bytes": len(inh), "titel": datei, "tags": ["x:y"], "meta": {"quelle": "kunst"}})
        json.dump({"format": 1, "anzahl": len(eintraege), "bilder": eintraege}, open(self.q + "/manifest.json", "w"))

    def test_quelle_aus_stream_quelle(self):
        self.assertEqual(bildarchiv.quelle(self.k), self.d + "/quelle/bildarchiv/")
        ei._umgebung_setzen(self.k.einstellungen + "/env", {"SW_STREAM_QUELLE": "u@box.example:"})
        self.assertEqual(bildarchiv.quelle(self.k), "u@box.example:bildarchiv/")
        ei._umgebung_setzen(self.k.einstellungen + "/env", {"SW_BILDARCHIV_QUELLE": "u@box.example:anders/"})
        self.assertEqual(bildarchiv.quelle(self.k), "u@box.example:anders/")

    def test_ohne_quelle_nichts(self):
        ei._umgebung_setzen(self.k.einstellungen + "/env", {"SW_STREAM_QUELLE": ""})
        self.assertIsNone(bildarchiv.lauf(self.k, self.z))
        self.assertFalse(os.path.exists(self.z + "/.fertig"))

    def test_erster_lauf_holt_prueft_und_setzt_marke(self):
        text = bildarchiv.lauf(self.k, self.z)
        self.assertIn("2 Bilder", text)
        for datei, inh in self.bilder.items(): self.assertEqual(open(f"{self.z}/{datei}", "rb").read(), inh)
        marke = json.load(open(self.z + "/.fertig"))
        self.assertEqual(marke["manifest_sha256"], bildarchiv._sha256(self.z + "/manifest.json"))
        self.assertFalse(os.path.exists(self.z + "/.manifest-neu"))

    def test_zweiter_lauf_ohne_aenderung_tut_nichts(self):
        bildarchiv.lauf(self.k, self.z)
        os.remove(self.z + "/2026/11/a.jpg")          # würde ein voller Lauf wieder holen
        self.assertIsNone(bildarchiv.lauf(self.k, self.z))
        self.assertFalse(os.path.exists(self.z + "/2026/11/a.jpg"))

    def test_trockenlauf_aendert_nichts(self):
        self.assertIn("würde", bildarchiv.lauf(self.k, self.z, trocken=True))
        self.assertFalse(os.path.exists(self.z + "/.fertig")); self.assertFalse(os.path.exists(self.z + "/manifest.json"))

    def test_neues_manifest_holt_neu(self):
        bildarchiv.lauf(self.k, self.z)
        self.schreibe_quelle({**self.bilder, "2026/12/c.jpg": b"c" * 300})
        self.assertIn("3 Bilder", bildarchiv.lauf(self.k, self.z))
        self.assertTrue(os.path.isfile(self.z + "/2026/12/c.jpg"))

    def test_beschaedigte_datei_wird_abgewiesen_ohne_marke_und_ohne_neues_manifest(self):
        self.schreibe_quelle(self.bilder, kaputt=b"x" * 900)     # gleiche Größe, falscher Inhalt
        with self.assertRaises(RuntimeError) as e: bildarchiv.lauf(self.k, self.z)
        self.assertIn("SHA-256 falsch", str(e.exception))
        self.assertFalse(os.path.exists(self.z + "/.fertig")); self.assertFalse(os.path.exists(self.z + "/manifest.json"))

    def test_alte_marke_bleibt_bei_fehler(self):
        bildarchiv.lauf(self.k, self.z); alt = open(self.z + "/.fertig").read()
        self.schreibe_quelle({"2026/11/a.jpg": b"neu" * 100}, kaputt=b"falsch")
        with self.assertRaises(RuntimeError): bildarchiv.lauf(self.k, self.z)
        self.assertEqual(open(self.z + "/.fertig").read(), alt)

    def test_manifest_fehlt_in_der_box(self):
        os.remove(self.q + "/manifest.json")
        with self.assertRaises(RuntimeError) as e: bildarchiv.lauf(self.k, self.z)
        self.assertIn("kein manifest.json", str(e.exception))

    def test_unsichere_pfade_im_manifest(self):
        for schlecht in ("../x.jpg", "/etc/passwd", "a/../../b.jpg"):
            json.dump({"format": 1, "bilder": [{"datei": schlecht, "sha256": "ab", "bytes": 1}]}, open(self.q + "/manifest.json", "w"))
            with self.assertRaises(RuntimeError): bildarchiv.lauf(self.k, self.z)

if __name__ == "__main__":
    unittest.main(verbosity=1)
