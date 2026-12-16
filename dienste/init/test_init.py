"""Probelauf mit Wegwerf-Ordner: Erzeugen, Nichts-überschreiben, Umgebungswert, Rechte, Trennung der Dienste.  python3 -I test_init.py"""
import base64, json, os, stat, sys, tempfile, unittest
T = tempfile.mkdtemp(); os.environ["SW_GEHEIM"] = T
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import init
init.AUFTRAEGE = T + "/auftraege"; init.SCHANKRAUM = T + "/schankraum"; init.WARTUNG = T + "/wartung"
def lauf(): d = init.lade(); n = init.ergaenze(d); init.speichere(d); init.schreibe_dienste(d); init.schreibe_schankraum(d); init.oeffne_einrichtung(d, n); return d, n
class T_(unittest.TestCase):
    def test_1_erster_lauf(self):
        d, n = lauf(); self.assertEqual(len(n), len(init.GEHEIMNISSE) + 1 + len(init.SCHANKRAUM_ERZEUGER) + 2)   # + Einrichtungsschlüssel, Schankraum, VAPID-Paar
        for g in d["geheimnisse"].values(): self.assertIn("aktuell", g); self.assertIsNone(g["vorher"])
        self.assertTrue(all(len(d["geheimnisse"][x]["aktuell"]) == init.LAENGE.get(x, 32) for x in init.GEHEIMNISSE))
    def test_2_zweiter_lauf_aendert_nichts(self):
        a = json.load(open(init.SPEICHER)); d, n = lauf(); self.assertEqual(n, []); self.assertEqual(a, json.load(open(init.SPEICHER)))
    def test_3_dienst_sieht_nur_das_eigene(self):
        reg = open(T + "/register/env").read(); self.assertIn("REGISTER_DB_PASS", reg)
        for fremd in ["SW_DB_PASS", "CMS_DB_PASS", "JWT_SECRET", "MYSQL_ROOT"]: self.assertNotIn(fremd, reg)
        self.assertNotIn("JWT_SECRET", open(T + "/verwalter/env").read())   # der Verwalter braucht DB- und SOAP-Passwort, aber nicht die Dashboard-Schlüssel
    def test_4_gleiche_werte_wo_verabredet(self):
        d = json.load(open(init.SPEICHER))["geheimnisse"]; db = open(T + "/db/MYSQL_ROOT_PASSWORD").read(); w = open(T + "/world/env").read()
        self.assertIn(d["SW_DB_PASS"]["aktuell"], db); self.assertIn(d["SW_DB_PASS"]["aktuell"], w)   # Root-Passwort in db und world gleich
    def test_6_wartung_beschreibbar(self): init.wartung_beschreibbar(); self.assertEqual(stat.S_IMODE(os.stat(init.WARTUNG).st_mode), 0o777)
    def test_5_speicher_nur_fuer_besitzer(self): self.assertEqual(stat.S_IMODE(os.stat(init.SPEICHER).st_mode), 0o600)
    def test_6_env_aus_umgebung_nur_bei_erstellung(self):
        import shutil; shutil.rmtree(T); os.makedirs(T); os.environ["CMS_DB_PASS"] = "ausEnv123"
        d, _ = lauf(); self.assertEqual(d["geheimnisse"]["CMS_DB_PASS"]["aktuell"], "ausEnv123")
        os.environ["CMS_DB_PASS"] = "andere"; d, n = lauf(); self.assertEqual(d["geheimnisse"]["CMS_DB_PASS"]["aktuell"], "ausEnv123")
        del os.environ["CMS_DB_PASS"]
    def test_7_beschaedigter_speicher_wird_nicht_ueberschrieben(self):
        open(init.SPEICHER, "w").write("{kaputt"); 
        with self.assertRaises(SystemExit): init.lade()
        self.assertEqual(open(init.SPEICHER).read(), "{kaputt")
    def test_1c_einrichtung_geoeffnet(self):
        offen = open(T + "/auftraege/einrichtung.offen").read(); d = json.load(open(init.SPEICHER))["geheimnisse"]
        self.assertIn("hash=" + init.pruefsumme(d["SW_EINRICHTUNGSSCHLUESSEL"]["aktuell"]), offen); self.assertIn("phase=1_19", offen)
        self.assertEqual(init.pruefsumme("abcd-efgh-ijkl"), init.pruefsumme("ABCD EFGH IJKL"))      # wie sw_ei_norm im CMS
        self.assertEqual(stat.S_IMODE(os.stat(T + "/auftraege/einrichtung.offen").st_mode), 0o666)
    def test_1d_nicht_erneut_oeffnen(self):
        os.remove(T + "/auftraege/einrichtung.offen"); d, n = lauf(); self.assertFalse(init.oeffne_einrichtung(d, n)); self.assertFalse(os.path.exists(T + "/auftraege/einrichtung.offen"))
    def test_1e_schankraum_dateien(self):
        d = json.load(open(init.SPEICHER))["geheimnisse"]
        for datei in init.SCHANKRAUM_DATEIEN: self.assertEqual(stat.S_IMODE(os.stat(f"{T}/schankraum/{datei}").st_mode), 0o600)
        be = dict(z.split("=", 1) for z in open(T + "/schankraum/geheim-backend.env").read().splitlines())
        self.assertEqual(be["REVOLT__RABBIT__PASSWORD"], d["SW_SCHANKRAUM_RABBIT_PASS"]["aktuell"]); self.assertEqual(len(d["SW_SCHANKRAUM_TOR"]["aktuell"]), 64)
        self.assertRegex(be["REVOLT__FILES__ENCRYPTION_KEY"], r"^[A-Za-z0-9+/]{43}=$")
        self.assertRegex(be["REVOLT__PUSHD__VAPID__PUBLIC_KEY"], r"^[A-Za-z0-9_-]{87}$")         # 65 Byte base64url ohne Auffüllung
        self.assertTrue(base64.urlsafe_b64decode(be["REVOLT__PUSHD__VAPID__PRIVATE_KEY"] + "==").startswith(b"-----BEGIN EC PRIVATE KEY-----"))
        self.assertEqual(open(T + "/schankraum/geheim-livekit.env").read().strip(), "LIVEKIT_KEYS=schankraum: " + d["SW_SCHANKRAUM_LK_SECRET"]["aktuell"])   # ohne Anführungszeichen
        self.assertNotIn("RABBIT", open(T + "/schankraum/geheim-s3.env").read())             # jeder Dienst nur seine Werte
        self.assertEqual(open(T + "/schankraum/geheim-tor.env").read().strip(), "SW_SCHANKRAUM_TOR=" + d["SW_SCHANKRAUM_TOR"]["aktuell"])
    def test_1f_ki_ordner_beschreibbar(self):
        self.assertEqual(stat.S_IMODE(os.stat(T + "/ki").st_mode), 0o777); self.assertEqual(stat.S_IMODE(os.stat(T + "/ki/env").st_mode), 0o666)
        self.assertEqual(stat.S_IMODE(os.stat(T + "/db/env").st_mode) & 0o002, 0)   # alle anderen Dienste: nicht für alle schreibbar
    def test_1a_laengen(self):
        d = json.load(open(init.SPEICHER))["geheimnisse"]
        self.assertEqual(len(d["SW_SOAP_PASS"]["aktuell"]), 16)      # Spielkonto: AzerothCore lehnt längere Passwörter ab
        self.assertEqual(len(d["SW_DB_PASS"]["aktuell"]), 32)
    def test_1b_einzeldateien_und_nur_datei(self):
        d = json.load(open(init.SPEICHER))["geheimnisse"]
        self.assertEqual(open(T + "/db/MYSQL_ROOT_PASSWORD").read(), d["SW_DB_PASS"]["aktuell"])      # roh, ohne Zeilenumbruch
        self.assertNotIn("MYSQL_ROOT_PASSWORD", open(T + "/db/env").read())                          # nie zusammen mit _FILE
        self.assertEqual(open(T + "/cms/WORDPRESS_DB_PASSWORD").read(), d["CMS_DB_PASS"]["aktuell"])
        self.assertNotIn("WORDPRESS_DB_PASSWORD", open(T + "/cms/env").read()); self.assertIn("CMS_SOAP_PASS", open(T + "/cms/env").read())
    def test_8_schluesselformat(self): self.assertRegex(init.einrichtungsschluessel(), r"^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$")
    def test_9_shell_sicher(self):
        for dienst in init.DIENSTE: self.assertNotRegex(open(f"{T}/{dienst}/env").read().replace("export ", "").replace("'", ""), r"[;&|$`\\\"]") if os.path.exists(f"{T}/{dienst}/env") else None
if __name__ == "__main__": unittest.main()
