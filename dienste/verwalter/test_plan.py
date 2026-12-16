"""Tests für plan.py (Neustart-Plan, Nachtneustart, Weltwächter) mit nachgebautem Kontext: keine Datenbank, keine Welt, kein Docker.
Läuft mit test_verwalter.py (dort importiert) oder allein:  python3 -I test_plan.py"""
import json, os, re, sys, tempfile, unittest
from datetime import datetime
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import plan

class Kontext:
    """Spielt Datenbank (sw_plan_*), soap-api, Torwache und Uhr nach; merkt sich alle Aufrufe."""
    def __init__(self):
        self.wartung, self.auftraege = tempfile.mkdtemp(), tempfile.mkdtemp()
        self.uhr, self.lokal_zeit = 1_000_000, datetime(2026, 12, 17, 3, 0)
        self.welt = {"zustand": "running", "gestartet": self.uhr - 10 * 3600, "exit": 0}
        self.dienste = {"db": {"zustand": "running", "gesund": "gesund"}}
        self.erreichbar_ = {"world": True, "auth": True}
        self.einst, self.plan_einst, self.log, self.soap_aufrufe, self.wache = {}, {}, [], [], []
        self.plan_auftraege = {}   # id -> dict(aktion, zeit, countdown, status, meldung, grund, von, ausgefuehrt)
        self.spieler, self.bots, self.soap_kaputt = 0, 0, False
    # Kontext-Schnittstelle
    def jetzt(self): return self.uhr
    def lokal(self): return self.lokal_zeit
    def einstellung(self, n, v): return self.einst.get(n, v)
    def setze(self, n, v): self.einst[n] = v
    def zustand(self): return {"ok": True, "dienste": {**({"world": self.welt} if self.welt else {}), **self.dienste}}
    def erreichbar(self, host, port): return self.erreichbar_.get(host, False)
    def torwache(self, befehl, dienst):
        self.wache.append((befehl, dienst))
        if befehl == "stoppen": self.welt = {**self.welt, "zustand": "exited", "exit": 0}
        if befehl == "starten": self.welt = {**self.welt, "zustand": "running", "gestartet": self.uhr}
        return {"ok": True, "text": f"{befehl} {dienst}: 1 Container"}
    def soap(self, m, pfad, daten=None):
        if self.soap_kaputt: raise RuntimeError("soap-api weg")
        self.soap_aufrufe.append((pfad, daten))
        return {"ok": True, "ausgabe": f"Verbundene Spieler: {self.spieler}"} if pfad == "/server" else {"ok": True}
    def sql(self, a):
        a = " ".join(a.split())
        if a.startswith("INSERT INTO acore_dashboard.sw_plan_log"): self.log.append(re.search(r"VALUES \('(.*)'\)$", a).group(1)); return []
        if a.startswith("SELECT k, v FROM"): return [[k, v] for k, v in self.plan_einst.items()]
        if a.startswith("INSERT INTO acore_dashboard.sw_plan_settings"):
            k, v = re.search(r"VALUES \('([^']*)', '([^']*)'\)", a).groups(); self.plan_einst[k] = v; return []
        if a.startswith("UPDATE acore_dashboard.sw_plan_auftrag"):
            st, me, aid = re.search(r"status = '([^']*)', meldung = '((?:[^']|'')*)', .* WHERE id = (\d+)", a).groups()
            x = self.plan_auftraege[int(aid)]; x.update(status=st, meldung=me.replace("''", "'")); x.setdefault("ausgefuehrt", self.uhr); return []
        if "WHERE status = 'laeuft'" in a and a.startswith("SELECT id, aktion, TIMESTAMPDIFF"):
            return [[str(i), x["aktion"], str(x["zeit"] - self.uhr), str(x["ausgefuehrt"]), x["meldung"]] for i, x in self.plan_auftraege.items() if x["status"] == "laeuft"]
        if a.startswith("SELECT id, aktion, countdown, GREATEST"):
            return [[str(i), x["aktion"], str(x["countdown"]), str(max(x["zeit"] - self.uhr, 0)), x["grund"], x["von"]]
                    for i, x in sorted(self.plan_auftraege.items()) if x["status"] == "geplant" and x["zeit"] - x["countdown"] <= self.uhr]
        if a.startswith("SELECT UNIX_TIMESTAMP(zeit)"): return []
        if a.startswith("SELECT COUNT(*)"):
            return [[str(sum(1 for x in self.plan_auftraege.values() if x["status"] == "laeuft" or (x["status"] == "geplant" and x["zeit"] < self.uhr + 7200)))]]
        if a.startswith("SELECT COALESCE(SUM"): return [[str(self.spieler), str(self.bots)]]
        raise AssertionError("unerwartetes SQL: " + a[:120])
    # Hilfen
    def auftrag(self, aid, aktion, in_s, countdown=300, grund=""):
        self.plan_auftraege[aid] = {"aktion": aktion, "zeit": self.uhr + in_s, "countdown": countdown, "status": "geplant", "meldung": "", "grund": grund, "von": "admin"}
    def datei(self, n):
        try:
            with open(os.path.join(self.wartung, n)) as f: return json.load(f)
        except FileNotFoundError: return None

class Auftraege(unittest.TestCase):
    def setUp(self): self.k = Kontext()
    def test_neustart_mit_countdown_dann_erledigt(self):
        k = self.k; k.auftrag(1, "restart", 120, grund="Update")
        plan.auftraege(k)
        self.assertEqual(k.soap_aufrufe, [("/neustart", {"sekunden": 120})]); self.assertEqual(k.plan_auftraege[1]["status"], "laeuft")
        self.assertEqual(k.datei("ansage.json")["grund"], "Update")
        k.uhr += 200; k.welt["gestartet"] = k.uhr - 30; plan.auftraege(k)
        self.assertEqual(k.plan_auftraege[1]["status"], "erledigt")
    def test_noch_nicht_faellig(self):
        self.k.auftrag(1, "restart", 900); plan.auftraege(self.k); self.assertEqual(self.k.soap_aufrufe, [])
    def test_herunterfahren_ansage_stoppen_erledigt(self):
        k = self.k; k.auftrag(1, "shutdown", 300)
        plan.auftraege(k); self.assertEqual(k.soap_aufrufe[0][0], "/ankuendigung"); self.assertIn("5 Minuten", k.soap_aufrufe[0][1]["text"])
        self.assertTrue(k.datei("ansage.json")["aus"]); self.assertEqual(k.wache, [])
        k.uhr += 250; plan.auftraege(k); self.assertIn("einer Minute", k.soap_aufrufe[-1][1]["text"])
        k.uhr += 10; plan.auftraege(k); self.assertEqual(len(k.soap_aufrufe), 2)   # Minute nur einmal angesagt
        k.uhr += 60; plan.auftraege(k); self.assertEqual(k.wache, [("stoppen", "world")])
        plan.auftraege(k); self.assertEqual(k.plan_auftraege[1]["status"], "erledigt")
    def test_starten(self):
        k = self.k; k.welt["zustand"] = "exited"; k.auftrag(1, "start", 0, countdown=0)
        plan.auftraege(k); self.assertEqual(k.wache, [("starten", "world")]); self.assertEqual(k.plan_auftraege[1]["status"], "erledigt")
    def test_neustart_ohne_welt_ist_fehler(self):
        k = self.k; k.welt["zustand"] = "exited"; k.auftrag(1, "restart", 0)
        plan.auftraege(k); self.assertEqual(k.plan_auftraege[1]["status"], "fehler"); self.assertEqual(k.soap_aufrufe, [])
    def test_soap_weg_nimmt_ansage_zurueck(self):
        k = self.k; k.soap_kaputt = True; k.auftrag(1, "restart", 60)
        plan.auftraege(k); self.assertEqual(k.plan_auftraege[1]["status"], "fehler"); self.assertIsNone(k.datei("ansage.json"))

class Nacht(unittest.TestCase):
    def setUp(self): self.k = Kontext()
    def test_fenster(self):
        s = dict(plan.VORGABEN)
        self.assertEqual(plan.nachtfenster(s, datetime(2026, 12, 17, 3, 0)), (True, 120, "2026-12-17"))
        self.assertEqual(plan.nachtfenster(s, datetime(2026, 12, 17, 6, 0))[0], False)
        s.update(nacht_von="22:00", nacht_bis="02:00")
        self.assertEqual(plan.nachtfenster(s, datetime(2026, 12, 17, 1, 0)), (True, 60, "2026-12-16"))
    def test_ohne_spieler_neustart_einmal(self):
        k = self.k
        self.assertIn("Nachtneustart in 60 s", plan.nachtneustart(k)); self.assertEqual(k.soap_aufrufe[-1], ("/neustart", {"sekunden": 60}))
        self.assertEqual(k.plan_einst["nacht_letzte"], "2026-12-17"); self.assertIsNone(plan.nachtneustart(k))
    def test_spieler_online_wartet(self):
        k = self.k; k.spieler = 1
        self.assertIn("wartet", plan.nachtneustart(k)); self.assertIsNone(plan.nachtneustart(k))   # Wartemeldung nur einmal je halbe Stunde
        self.assertNotIn(("/neustart", {"sekunden": 60}), k.soap_aufrufe)
    def test_zu_viele_bots(self):
        self.k.bots = 500; self.assertIn("weniger Bots", plan.nachtneustart(self.k))
    def test_kurze_laufzeit(self):
        self.k.welt["gestartet"] = self.k.uhr - 3600; self.assertIn("nicht nötig", plan.nachtneustart(self.k))
    def test_aus_und_ausserhalb(self):
        self.k.lokal_zeit = datetime(2026, 12, 17, 12, 0); self.assertIsNone(plan.nachtneustart(self.k))
        self.k.plan_einst["nacht_an"] = "0"; self.k.lokal_zeit = datetime(2026, 12, 17, 3, 0); self.assertIsNone(plan.nachtneustart(self.k))
    def test_soap_weg_torwache_startet_neu(self):
        self.k.soap_kaputt = True; plan.nachtneustart(self.k); self.assertEqual(self.k.wache, [("neustarten", "world")])

class Waechter(unittest.TestCase):
    def setUp(self): self.k = Kontext()
    def test_alles_gut(self): self.assertIsNone(plan.waechter(self.k)); self.assertIsNone(self.k.datei("stand.json"))
    def test_angesagter_neustart_und_zurueck(self):
        k = self.k; plan.ansage(k, k.uhr, "Nächtlicher Routine-Neustart"); k.erreichbar_["world"] = False
        self.assertIn("neustart", plan.waechter(k))
        st = k.datei("stand.json"); self.assertEqual((st["art"], st["quelle"], st["bis"]), ("neustart", "welt", k.uhr + plan.STARTDAUER))
        self.assertEqual(k.datei("modus.json")["quelle"], "welt"); self.assertIsNone(plan.waechter(k))
        k.uhr += 90; k.erreichbar_["world"] = True
        self.assertIn("wieder erreichbar", plan.waechter(k))
        self.assertIsNone(k.datei("stand.json")); self.assertIsNone(k.datei("modus.json")); self.assertIsNone(k.datei("ansage.json"))
        self.assertEqual(plan.startdauer(k), 90)
    def test_absturz(self):
        k = self.k; k.welt.update(zustand="exited", exit=139)
        plan.waechter(k); self.assertEqual(k.datei("stand.json")["art"], "absturz"); self.assertNotIn("bis", k.datei("stand.json"))
    def test_ohne_weltcontainer_kein_absturz(self):
        k = self.k; k.welt = None; plan.waechter(k); self.assertEqual(k.datei("stand.json")["art"], "wartung")
    def test_fremde_anzeige_hat_vorrang(self):
        k = self.k; plan._schreibe(os.path.join(k.wartung, "stand.json"), {"art": "sicherung"}); k.erreichbar_["world"] = False
        self.assertIsNone(plan.waechter(k)); self.assertEqual(k.datei("stand.json")["art"], "sicherung"); self.assertIsNone(k.datei("modus.json"))
    def test_admin_schaltet_ab(self):
        k = self.k; k.erreichbar_["world"] = False; plan.waechter(k)
        os.remove(os.path.join(k.wartung, "modus.json"))
        self.assertIn("von Hand", plan.waechter(k)); self.assertIsNone(k.datei("stand.json")); self.assertIsNone(plan.waechter(k))
        self.assertIsNone(k.datei("modus.json"))
    def test_stoerung_anmeldung(self):
        k = self.k; k.erreichbar_["auth"] = False
        plan.waechter(k); self.assertEqual(k.datei("stand.json")["art"], "stoerung")
    def test_einrichtung_offen_haelt_still(self):
        k = self.k; open(os.path.join(k.auftraege, "einrichtung.offen"), "w").close(); k.erreichbar_["world"] = False
        self.assertIsNone(plan.waechter(k)); self.assertIsNone(k.datei("stand.json"))

if __name__ == "__main__": unittest.main()
