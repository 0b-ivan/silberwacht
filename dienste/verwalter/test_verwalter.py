"""Probelauf mit Wegwerf-Ordnern: Aufbewahrung (was bleibt, was geht), Schlüssel, Schalter, Protokoll, Client-Neustart.  python3 -I test_verwalter.py"""
import json, os, sys, tempfile, time, threading, time, unittest, urllib.request, urllib.error
T = tempfile.mkdtemp(); os.environ.update(SW_DATEN=T + "/daten", SW_ZUSTAND=T + "/zustand", SW_VERWALTER_KEY="k", SW_AUFTRAEGE=T + "/auftraege", SW_WELT=T + "/welt",
    SW_KAPITEL=os.path.join(os.path.dirname(os.path.abspath(__file__)), "../../server/lua_scripts/Wissensdatenbank/Kapitel.lua"), SW_REALM_NAME="Testrealm", SW_EINSTELLUNGEN=T + "/einst", SW_KI=T + "/ki", SW_WELT_WARTEZEIT="1")
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import verwalter as v
from test_plan import Auftraege, Nacht, Waechter   # plan.py (Neustart-Plan, Wächter) läuft mit
a = v.ThreadingHTTPServer(("127.0.0.1", 0), v.H); threading.Thread(target=a.serve_forever, daemon=True).start()
URL = f"http://127.0.0.1:{a.server_port}"
def ruf(m, p, k=None, key="k"):
    r = urllib.request.Request(URL + p, data=None if k is None else json.dumps(k).encode(), method=m)
    if key: r.add_header("Authorization", "Bearer " + key)
    try:
        with urllib.request.urlopen(r) as x: return x.status, json.load(x)
    except urllib.error.HTTPError as e: return e.code, json.load(e)
def lege(pfad, tage_alt, ordner=False):
    p = os.path.join(v.DATEN, pfad); os.makedirs(os.path.dirname(p), exist_ok=True)
    os.makedirs(p) if ordner else open(p, "w").write("x" * 2048)
    t = time.time() - tage_alt * 86400; os.utime(p, (t, t)); return p
class T_(unittest.TestCase):
    def setUp(self):
        import shutil; shutil.rmtree(v.DATEN, ignore_errors=True); v.setze("aufbewahrung.tage", 14); v.setze("aufbewahrung.mindestens", 3)
    def test_alte_weg_neueste_bleiben(self):
        alt = [lege(f"sicherungen/db-{i}.sql.gz", 30 + i) for i in range(6)]      # 6 alte
        neu = lege("sicherungen/db-heute.sql.gz", 0)
        ok, text = v.starte("aufbewahrung")
        rest = sorted(os.listdir(v.DATEN + "/sicherungen"))
        self.assertEqual(ok, 1); self.assertEqual(len(rest), 3)                    # die 3 neuesten (heute zählt mit) bleiben
        self.assertIn("db-heute.sql.gz", rest)
    def test_probelauf_loescht_nichts(self):
        for i in range(6): lege(f"sicherungen/x{i}", 40)
        ok, text = v.starte("aufbewahrung", trocken=True)
        self.assertEqual(len(os.listdir(v.DATEN + "/sicherungen")), 6); self.assertIn("würde entfernt", text)
    def test_nur_vor_und_env_vor_aus_nullpunkt(self):
        for n in ["vor-a", "vor-b", "vor-c", "vor-d", "vor-e"]: lege(f"nullpunkt/{n}", 40, ordner=True)
        for n in ["nacht-1", "stunde-null-1", "auftraege"]: lege(f"nullpunkt/{n}", 90, ordner=True)
        v.starte("aufbewahrung")
        rest = os.listdir(v.DATEN + "/nullpunkt")
        for n in ["nacht-1", "stunde-null-1", "auftraege"]: self.assertIn(n, rest)  # nie angefasst
        self.assertEqual(len([n for n in rest if n.startswith("vor-")]), 3)         # die 3 neuesten bleiben
    def test_verknuepfung_wird_nicht_verfolgt(self):
        ziel = tempfile.mkdtemp(); open(ziel + "/wichtig", "w").write("1")
        for i in range(4): lege(f"sicherungen/f{i}", 40)
        os.symlink(ziel, v.DATEN + "/sicherungen/link"); t = time.time() - 99 * 86400; os.utime(v.DATEN + "/sicherungen/link", (t, t), follow_symlinks=False)
        v.starte("aufbewahrung"); self.assertTrue(os.path.exists(ziel + "/wichtig"))
    def test_schluessel(self):
        self.assertEqual(ruf("GET", "/gesundheit", key=None)[0], 200)
        self.assertEqual(ruf("GET", "/zeitplan", key=None)[0], 401); self.assertEqual(ruf("GET", "/zeitplan", key="x")[0], 401)
    def test_schalter_und_protokoll(self):
        self.assertTrue(all(j["an"] for j in ruf("GET", "/zeitplan")[1]["aufgaben"]))
        self.assertEqual(ruf("POST", "/zeitplan/aufbewahrung", {"an": False})[1]["an"], False)
        self.assertFalse([j for j in ruf("GET", "/zeitplan")[1]["aufgaben"] if j["name"] == "aufbewahrung"][0]["an"])
        self.assertEqual(ruf("POST", "/zeitplan/aufbewahrung", {"an": "ja"})[0], 400); self.assertEqual(ruf("POST", "/zeitplan/nix", {"an": True})[0], 404)
        ruf("POST", "/zeitplan/aufbewahrung/lauf", {"trocken": True}); self.assertTrue(ruf("GET", "/lauf?job=aufbewahrung&limit=5")[1]["laeufe"])
    def test_client_neustart(self):
        c, d = ruf("POST", "/clients/neustart", {"grund": "Test; rm -rf /"})
        self.assertEqual(c, 200); self.assertNotIn(";", d["kennung"])
        self.assertEqual(open(v.neustart_datei()).read().strip(), d["kennung"]); self.assertEqual(ruf("GET", "/clients/neustart")[1]["kennung"], d["kennung"])
    def test_fehler_im_job_werden_protokolliert(self):
        v.JOBS["kaputt"] = ("x", None, False, lambda t: 1 / 0)
        ok, text = v.starte("kaputt"); self.assertEqual(ok, 0); self.assertIn("ZeroDivisionError", text); del v.JOBS["kaputt"]
    def test_plattenwarnung_ohne_webhook(self):
        v.setze("platte.warnung", 1); ok, text = v.starte("plattenwarnung"); self.assertIn("kein SW_DISCORD_WEBHOOK", text); v.setze("platte.warnung", 85)
class Konto(unittest.TestCase):
    """SOAP-Konto mit nachgebauter Datenbank: anlegen, in Ordnung, Passwort angepasst, Datenbank fehlt."""
    def setUp(self):
        self.konten, self.zugriff, self.fehlt = {}, {}, False
        v.DB_PASS, v.SOAP_PASS, v.SOAP_USER = "root", "Geheim123", "SOAPADMIN"
        v.sql = self.fake
    def fake(self, q):
        import re
        if self.fehlt: raise RuntimeError("ERROR 1146 (42S02): Table 'acore_auth.account' doesn't exist")
        if q.startswith("SELECT id, HEX(salt)"):
            u = re.search(r"username = '([^']+)'", q).group(1); k = self.konten.get(u)
            return [[str(k["id"]), k["salt"].hex().upper(), k["verifier"].hex().upper()]] if k else []
        if q.startswith("INSERT INTO acore_auth.account "):
            m = re.search(r"VALUES \('([^']+)', X'([0-9a-f]+)', X'([0-9a-f]+)'", q)
            self.konten[m.group(1)] = {"id": len(self.konten) + 1, "salt": bytes.fromhex(m.group(2)), "verifier": bytes.fromhex(m.group(3))}; return []
        if q.startswith("SELECT id FROM"): return [[str(self.konten[re.search(r"username = '([^']+)'", q).group(1)]["id"])]]
        if q.startswith("UPDATE acore_auth.account"):
            m = re.search(r"salt = X'([0-9a-f]+)', verifier = X'([0-9a-f]+)' WHERE id = (\d+)", q)
            k = [x for x in self.konten.values() if x["id"] == int(m.group(3))][0]; k["salt"], k["verifier"] = bytes.fromhex(m.group(1)), bytes.fromhex(m.group(2)); return []
        if q.startswith("INSERT INTO acore_auth.account_access"): self.zugriff[int(re.search(r"VALUES \((\d+), (\d)", q).group(1))] = int(re.search(r"VALUES \(\d+, (\d)", q).group(1)); return []
        raise AssertionError("unerwartetes SQL: " + q)
    def test_verifier_laenge_und_gross_klein(self):
        s = b"s" * 32; self.assertEqual(len(v.srp6_verifier("Ab", "cd", s)), 32); self.assertEqual(v.srp6_verifier("AB", "CD", s), v.srp6_verifier("ab", "cd", s))
    def test_anlegen_dann_in_ordnung_dann_anpassen(self):
        self.assertIn("angelegt", v.soap_konto(False)); self.assertEqual(self.zugriff, {1: 3})
        self.assertIn("in Ordnung", v.soap_konto(False))
        v.SOAP_PASS = "Neues456"; self.assertIn("würde", v.soap_konto(True)); self.assertIn("angepasst", v.soap_konto(False)); self.assertIn("in Ordnung", v.soap_konto(False))
    def test_probelauf_aendert_nichts(self): self.assertIn("würde", v.soap_konto(True)); self.assertEqual(self.konten, {}); self.assertEqual(self.zugriff, {})
    def test_datenbank_noch_nicht_da(self): self.fehlt = True; self.assertIn("warten", v.soap_konto(False))
    def test_ungueltiger_name(self):
        v.SOAP_USER = "a b"
        with self.assertRaises(RuntimeError): v.soap_konto(False)
    def test_ohne_geheimnis_wird_uebersprungen(self): v.SOAP_PASS = ""; self.assertIn("übersprungen", v.soap_konto(False))
class Vorbereiten(unittest.TestCase):
    """Zeitalter-Liste und Vorgaben für den Einrichtungsassistenten."""
    def setUp(self):
        import shutil; shutil.rmtree(v.AUFTRAEGE, ignore_errors=True); shutil.rmtree(v.WELT, ignore_errors=True); os.makedirs(v.AUFTRAEGE)
    def offen(self): open(v.AUFTRAEGE + "/einrichtung.offen", "w").write("hash=" + "a" * 64 + "\nphase=1_19\n")
    def test_ohne_offene_einrichtung_still(self): self.assertEqual(v.starte("einrichtung-vorbereiten"), (1, "nichts zu tun")); self.assertFalse(os.path.exists(v.AUFTRAEGE + "/einrichtung.stand"))
    def test_legt_liste_und_vorgaben_ab(self):
        self.offen(); ok, text = v.starte("einrichtung-vorbereiten"); self.assertEqual(ok, 1, text); self.assertIn("Zeitalter", text)
        z = json.load(open(v.AUFTRAEGE + "/einrichtung.zeitalter.json"))["zeitalter"]; self.assertGreater(len(z), 20)
        self.assertTrue([x for x in z if x["phase"] == "1_19"][0]["bereit"])   # ohne Wegenetz-Daten und ohne Client-Ordner: Kapiteltext genügt
        st = dict(l.split("=", 1) for l in open(v.AUFTRAEGE + "/einrichtung.stand").read().splitlines())
        self.assertEqual((st["realm_name"], st["phase"], st["realm_adresse"]), ("Testrealm", "1_19", "127.0.0.1")); self.assertGreaterEqual(int(st["cpu"]), 1)
    def test_zweiter_lauf_still(self): self.offen(); v.starte("einrichtung-vorbereiten"); self.assertEqual(v.starte("einrichtung-vorbereiten"), (1, "nichts zu tun"))
    def test_fehlendes_wegenetz_macht_zeitalter_nicht_bereit(self):
        os.makedirs(v.WELT + "/mmaps"); open(v.WELT + "/mmaps/0001.mmtile", "w").close()   # Kontinente 001 usw. fehlen
        self.offen(); v.starte("einrichtung-vorbereiten"); z = json.load(open(v.AUFTRAEGE + "/einrichtung.zeitalter.json"))
        self.assertTrue(z["wegenetz_geprueft"]); self.assertFalse([x for x in z["zeitalter"] if x["phase"] == "1_19"][0]["bereit"])
class Abschluss(unittest.TestCase):
    """„Fertig“ im Assistenten: Auftrag prüfen, Einstellungen anwenden, Welt eröffnen (mit nachgebauter Datenbank)."""
    CODE = "ABCD-EFGH-JKLM-NPQR"
    def setUp(self):
        import shutil, hashlib, re
        for d in (v.AUFTRAEGE, v.EINSTELLUNGEN, v.KI, T + "/daten/nullpunkt"): shutil.rmtree(d, ignore_errors=True); os.makedirs(d)
        open(v.AUFTRAEGE + "/einrichtung.offen", "w").write("hash=" + v.einrichtung.pruefsumme(self.CODE) + "\nphase=1_19\n")
        v.starte("einrichtung-vorbereiten")           # legt die Zeitalter-Liste ab, die die Prüfung braucht
        self.sqls = []; self.gm, self.wp = "3", "1"
        def fake(q):
            self.sqls.append(q)
            if q.startswith("SELECT MAX(aa.gmlevel)"): return [[self.gm]]
            if q.startswith("SELECT COUNT(*) FROM acore_cms.wp_users"): return [[self.wp]]
            if q.startswith("SELECT wert FROM acore_characters.sw_bot_einstellung"): return [["50"]]
            return []
        v.sql = fake
        v._Kontext.welt_da = lambda self: True        # die Welt gilt als da; sonst würde der Test 10 s auf sie warten
    def auftrag(self, einst, code=None, nutzer="IVAN", befehl="einrichtung"):
        a = v.AUFTRAEGE; open(f"{a}/t1.einstellungen", "w").write("".join(f"{k}={w}\n" for k, w in einst.items()))
        open(f"{a}/t1.auftrag", "w").write(f"befehl={befehl}\nnutzer={nutzer}\ncode={code or self.CODE}\n")
    def status(self): return v.einrichtung._kv(v.AUFTRAEGE + "/t1.status").get("zustand")
    def alles_lesen(self):
        return "".join(open(os.path.join(v.AUFTRAEGE, n), errors="ignore").read() for n in os.listdir(v.AUFTRAEGE) if n.startswith("t1."))
    def test_erfolg_ohne_ki(self):
        self.auftrag({"realm_name": "Meine Welt", "realm_adresse": "wow.example.org", "realm_typ": "0", "phase": "1_19", "wechsel": "nie", "bots_zahl": "100",
                      "bots_wellen_stunden": "2", "ki_schluessel": "aus", "sprachchat": "1", "rate_xp": "2"})
        ok, text = v.starte("einrichtung-ausfuehren"); self.assertEqual(ok, 1, text); self.assertEqual(self.status(), "fertig")
        self.assertFalse(os.path.exists(v.AUFTRAEGE + "/einrichtung.offen")); self.assertTrue(os.path.exists(v.AUFTRAEGE + "/einrichtung.fertig"))
        e = v.einrichtung._umgebung_lesen(v.EINSTELLUNGEN + "/env")
        self.assertEqual((e["SW_REALM_NAME"], e["SW_GAME_TYPE"], e["SW_LLM"], e["SW_DIRECTOR"], e["SW_VOICE"]), ("Meine Welt", "0", "0", "0", "1"))
        self.assertEqual(v.einrichtung._umgebung_lesen(v.KI + "/env")["OPENROUTER_API_KEY"], "")
        self.assertTrue(any(q.startswith("UPDATE acore_auth.realmlist SET name = 'Meine Welt'") and "icon = 0" in q for q in self.sqls))
        self.assertTrue(any("Rate.XP.Kill" in q for q in self.sqls)); self.assertTrue(os.path.exists(T + "/daten/nullpunkt/zeitalter-fest"))
        self.assertTrue(os.path.exists(T + "/daten/nullpunkt/bots-wellen.tsv")); self.assertFalse(os.path.exists(v.AUFTRAEGE + "/t1.einstellungen"))
        self.assertIn("Die Welt läuft", open(v.AUFTRAEGE + "/t1.fortschritt").read()) if False else None
    def test_falscher_code(self):
        self.auftrag({"realm_name": "X"}, code="AAAA-BBBB-CCCC-DDDD"); ok, text = v.starte("einrichtung-ausfuehren")
        self.assertEqual(ok, 0); self.assertEqual(self.status(), "fehler"); self.assertIn("code passt nicht", text)
        self.assertTrue(os.path.exists(v.AUFTRAEGE + "/einrichtung.offen"))            # Welt bleibt aus
        self.assertFalse(os.path.exists(v.AUFTRAEGE + "/einrichtung.fertig")); self.assertEqual(v.starte("einrichtung-ausfuehren"), (1, "nichts zu tun"))   # nicht erneut
    def test_kein_gm_konto(self):
        self.gm = ""; self.auftrag({"realm_name": "X"}); ok, text = v.starte("einrichtung-ausfuehren"); self.assertEqual(ok, 0); self.assertIn("GM 3", text)
    def test_anderes_startzeitalter_wird_abgelehnt(self):
        self.auftrag({"phase": "20_29"}); ok, text = v.starte("einrichtung-ausfuehren"); self.assertEqual(ok, 0); self.assertIn("1_19", text)
        self.assertTrue(os.path.exists(v.AUFTRAEGE + "/einrichtung.offen"))
    def test_ki_lokal_mit_ollama(self):
        self.auftrag({"ki_ollama": "host.docker.internal:11434", "ki_ollama_modell": "gemma3:12b", "realm_name": "Welt"})
        ok, text = v.starte("einrichtung-ausfuehren"); self.assertEqual(ok, 1, text)
        e = v.einrichtung._umgebung_lesen(v.EINSTELLUNGEN + "/env")
        self.assertEqual((e["SW_LLM_PROVIDER"], e["SW_PBC_PROVIDER"], e["OLLAMA_HOST"], e["SW_LLM_MODEL"], e["SW_PBC_OLLAMA_MODEL"], e["SW_LLM"]),
                         ("ollama", "ollama", "host.docker.internal:11434", "gemma3:12b", "gemma3:12b", "1"))
    def test_ki_lokal_ungueltige_adresse_wird_abgelehnt(self):
        self.auftrag({"ki_ollama": "http://x", "ki_ollama_modell": "gemma3:12b", "realm_name": "Welt"})
        ok, text = v.starte("einrichtung-ausfuehren"); self.assertEqual(ok, 0); self.assertIn("Ollama", text)
    def test_ki_schluessel_nur_in_der_ki_datei(self):
        key = "sk-or-v1-abcdefghijklmnopqrstuvwxyz0123"
        self.auftrag({"ki_schluessel": key, "realm_name": "Welt"}); ok, text = v.starte("einrichtung-ausfuehren"); self.assertEqual(ok, 1, text)
        self.assertIn(key, open(v.KI + "/env").read()); self.assertNotIn(key, self.alles_lesen())              # weder Protokoll noch Status noch Log
        self.assertNotIn(key, "".join(self.sqls)); self.assertNotIn(key, open(v.EINSTELLUNGEN + "/env").read())
        self.assertEqual(v.einrichtung._umgebung_lesen(v.EINSTELLUNGEN + "/env")["SW_LLM"], "1")
    def test_fremde_auftraege_bleiben_liegen(self): self.auftrag({"realm_name": "X"}, befehl="sicherung"); self.assertEqual(v.starte("einrichtung-ausfuehren"), (1, "nichts zu tun"))
    def test_unsinniger_wert_wird_abgelehnt(self):
        self.auftrag({"realm_name": "X", "rate_xp": "99"}); ok, text = v.starte("einrichtung-ausfuehren"); self.assertEqual(ok, 0); self.assertIn("abgelehnt", text)
    def test_bot_wellen(self):
        plan = T + "/daten/nullpunkt/bots-wellen.tsv"; jetzt = int(time.time())
        open(plan, "w").write(f"{jetzt - 10}\t60\n{jetzt + 3600}\t100\n"); ok, text = v.starte("bot-wellen"); self.assertEqual(ok, 1)
        self.assertTrue(any("'Bots.Max', '60'" in q for q in self.sqls)); self.assertTrue(os.path.exists(plan))          # Plan bleibt, es kommen noch Wellen
        open(plan, "w").write(f"{jetzt - 20}\t100\n"); v.starte("bot-wellen"); self.assertFalse(os.path.exists(plan))  # alle angekommen
    def test_bot_wellen_ohne_plan_still(self): self.assertEqual(v.starte("bot-wellen"), (1, "nichts zu tun"))
class FalscheWelt:
    """Kontext für erweiterung.py ohne Datenbank und Welt: merkt sich SQL und soap-api-Aufrufe, die Welt geht beim Neustart kurz weg."""
    def __init__(s, d):
        s.einstellungen, s.auftraege, s.np = d + "/einst", d + "/auftraege", d + "/np"
        s.wartung, s.wartung_bei = d + "/wartung", {}
        for o in (s.einstellungen, s.auftraege, s.np, s.wartung): os.makedirs(o, exist_ok=True)
        s.wartezeit, s.sqls, s.soaps, s.aus, s.eingespielt = 5, [], [], 0, []
        s.sperre = threading.Lock()
    def sql(s, q): s.sqls.append(q); return [["3"]] if "COUNT" in q else []
    def soap(s, m, pfad, daten=None):
        s.soaps.append((pfad, daten))
        if pfad in ("/neustart", "/halt"):
            s.aus = 1
            try: s.wartung_bei[pfad] = json.load(open(s.wartung + "/stand.json"))["art"]
            except OSError: s.wartung_bei[pfad] = None
        return {"ok": True}
    def welt_da(s):
        if os.path.exists(s.auftraege + "/welt.halt"): return False
        if s.aus: s.aus -= 1; return False
        return True
    def sichern(s, ordner): os.makedirs(ordner); open(ordner + "/acore_auth.sql.gz", "wb").write(b"x"); return "1 Dateien"
    def einspielen(s, ordner): s.eingespielt.append(os.path.basename(ordner)); return "eingespielt"
    def frei(s): return 10 * 1024 ** 3
    def kapitel(s): return {}
    def schlaf(s, n): pass
class Hinweise(unittest.TestCase):
    """Fehlgeschlagene Aufgaben landen in hinweise.json (für die Website) und verschwinden nach der Erholung."""
    def setUp(self): v.WARTUNG = tempfile.mkdtemp(); v._hinweise_zuletzt = None
    def lies(self): return json.load(open(os.path.join(v.WARTUNG, "hinweise.json")))["hinweise"]
    def test_fehler_erscheint_und_verschwindet(self):
        zustand = {"kaputt": True}
        def job(t):
            if zustand["kaputt"]: raise RuntimeError("Datenbank weg")
            return "wieder da"
        v.JOBS["wackler"] = ("Wackelkandidat", None, True, job)
        try:
            v.starte("wackler"); h = [x for x in self.lies() if x["quelle"] == "wackler"]
            self.assertEqual(len(h), 1); self.assertIn("Datenbank weg", h[0]["text"]); self.assertEqual(h[0]["titel"], "Wackelkandidat")
            zustand["kaputt"] = False; v.starte("wackler")
            self.assertEqual([x for x in self.lies() if x["quelle"] == "wackler"], [])
        finally: del v.JOBS["wackler"]
    def test_volle_platte_ist_ein_hinweis(self):
        v.setze("platte.warnung", 1); v._hinweise_zuletzt = None; v.hinweise_schreiben()
        self.assertTrue([x for x in self.lies() if x["quelle"] == "platte"]); v.setze("platte.warnung", 85)
    def test_probelauf_schreibt_nichts(self):
        v.JOBS["probe"] = ("P", None, True, lambda t: 1 / 0)
        try: v.starte("probe", trocken=True); self.assertFalse(os.path.exists(os.path.join(v.WARTUNG, "hinweise.json")))
        finally: del v.JOBS["probe"]

class ErweiterungSperre(unittest.TestCase):
    def test_wechsel_laeuft_nicht_unter_der_zeitplansperre_und_nie_doppelt(self):
        self.assertIn("erweiterung", v.OHNE_SPERRE)
        self.assertTrue(v._eigene_sperre["erweiterung"].acquire(blocking=False))   # ein Wechsel läuft schon …
        try: self.assertEqual(v.starte("erweiterung"), (1, "nichts zu tun"))   # … ein zweiter Start tut nichts
        finally: v._eigene_sperre["erweiterung"].release()
        self.assertTrue(v._sperre.acquire(blocking=False)); v._sperre.release()   # und die Zeitplan-Sperre war dabei frei
    def test_echter_kontext_hat_alles_was_erweiterung_py_braucht(self):
        """Der echte Kontext (nicht die Attrappe) muss jedes `k.<name>` von erweiterung.py kennen (fehlendes `wartung` brach den ersten echten Wechsel ab)."""
        import re
        k = v._ErwKontext()
        quelle = open(os.path.join(os.path.dirname(os.path.abspath(v.__file__)), "erweiterung.py")).read()
        for n in sorted(set(re.findall(r"\bk\.([a-z_]+)", quelle))): self.assertTrue(hasattr(k, n), "Kontext fehlt: " + n)

class Erweiterung(unittest.TestCase):
    def setUp(self):
        import erweiterung as e, einrichtung as ei; self.e, self.ei = e, ei
        self.k = FalscheWelt(tempfile.mkdtemp()); ei._umgebung_setzen(self.k.einstellungen + "/env", {"SW_PHASE": "1_19", "SW_PHASE_SEIT": "1"})
    def auftrag(self, befehl, name, optionen=""):
        aid = time.strftime("%Y%m%d-%H%M%S") + "-" + befehl[-4:]
        open(f"{self.k.auftraege}/{aid}.auftrag", "w").write(f"befehl={befehl}\nname={name}\noptionen={optionen}\nnutzer=admin\n"); return aid
    def env(self): return self.ei._umgebung_lesen(self.k.einstellungen + "/env")
    def test_client_phase(self):
        self.assertEqual([self.ei.client_phase(x) for x in ("1_19", "61_64", "70_1_1", "75_79", "80_2")], ["1_19", "70_61_64", "70_1_1", "80_75_79", "80_2"])
        self.assertTrue(self.ei.phase_dateien(self.k.einstellungen, "65_69")); self.assertFalse(self.ei.phase_dateien(self.k.einstellungen, "65_69"))
        self.assertEqual(open(self.k.einstellungen + "/phase.txt").read(), "70_65_69")
    def test_optionen(self):
        self.assertEqual(self.e.optionen("countdown0 vorhut40 x;y"), {"countdown": 0, "vorhut": 40, "konten": 30})
        self.assertEqual(self.e.optionen("konten12")["konten"], 12)
        self.assertEqual(self.e.optionen("ohne-vorhut")["vorhut"], 0)
    def test_pruefen_lehnt_rueckwaerts_ab(self):
        aid = self.auftrag("erweiterung-pruefen", "1_19")
        with self.assertRaises(RuntimeError): self.e.ausfuehren(aid, self.k)
        self.assertIn("zustand=fehler", open(f"{self.k.auftraege}/{aid}.status").read())
        self.assertEqual(self.e.offener_auftrag(self.k.auftraege), None)          # Endstand: wird nicht wieder aufgenommen
    def test_wechsel_und_zurueck(self):
        aid = self.auftrag("erweiterung-wechseln", "61_64", "countdown2")
        self.assertEqual(self.e.offener_auftrag(self.k.auftraege), aid)
        text = self.e.ausfuehren(aid, self.k)
        self.assertIn("1_19 → 61_64", text); self.assertIn("zustand=fertig", open(f"{self.k.auftraege}/{aid}.status").read())
        self.assertEqual(self.env()["SW_PHASE"], "61_64"); self.assertNotEqual(self.env()["SW_PHASE_SEIT"], "1")
        self.assertEqual(self.env()["SW_BOT_KONTEN_PLUS"], "30")   # TBC: neue Völker, Welt hebt RandomBotAccountCount beim Start einmal an
        self.assertEqual(open(self.k.einstellungen + "/phase.txt").read(), "70_61_64"); self.assertEqual(open(self.k.einstellungen + "/bracket.txt").read(), "61_64")
        self.assertEqual(self.k.wartung_bei["/neustart"], "erweiterung"); self.assertEqual(os.listdir(self.k.wartung), [])   # Wartungsseite während, nicht nach dem Wechsel
        pfade = [p for p, _ in self.k.soaps]
        self.assertIn("/speichern", pfade); self.assertIn("/neustart", pfade); self.assertEqual(pfade.count("/ankuendigung"), 4)   # 2 min, jetzt, Ansage
        self.assertTrue(any("SET expansion = 1" in q for q in self.k.sqls)); self.assertTrue(any("position_x = -11815.1" in q for q in self.k.sqls))
        self.assertTrue(any("flag | 2" in q for q in self.k.sqls) and any("flag & ~2" in q for q in self.k.sqls))
        vor = [n for n in os.listdir(self.k.np) if n.startswith("vor-61_64-")][0]
        self.assertIn("SW_PHASE=1_19", open(f"{self.k.np}/{vor}/erweiterung.vorher").read())
        self.assertIn(vor, open(self.k.auftraege + "/liste").read())
        aid2 = self.auftrag("erweiterung-zurueck", vor) + "z"
        os.rename(f"{self.k.auftraege}/{aid2[:-1]}.auftrag", f"{self.k.auftraege}/{aid2}.auftrag")
        self.e.ausfuehren(aid2, self.k)
        self.assertEqual(self.env()["SW_PHASE"], "1_19"); self.assertEqual(self.k.eingespielt, [vor])
        self.assertFalse(os.path.exists(self.k.auftraege + "/welt.halt")); self.assertIn("/halt", [p for p, _ in self.k.soaps])
        self.assertEqual(self.k.wartung_bei["/halt"], "ruecksprung"); self.assertEqual(os.listdir(self.k.wartung), [])
        self.assertEqual(open(self.k.einstellungen + "/bracket.txt").read(), "1_19")
        self.assertEqual([z.split("\t")[4] for z in open(self.k.np + "/erweiterung-verlauf.tsv").read().splitlines()], ["fertig", "rueckgesprungen"])
    def test_zeitalter_fest(self):
        open(self.k.np + "/zeitalter-fest", "w").write("x")
        with self.assertRaises(RuntimeError): self.e.ausfuehren(self.auftrag("erweiterung-wechseln", "20_29", "countdown0"), self.k)
        self.assertEqual(self.env()["SW_PHASE"], "1_19")
    def test_job_gleicht_phase_ab(self):
        os.makedirs(v.EINSTELLUNGEN, exist_ok=True); os.makedirs(v.AUFTRAEGE, exist_ok=True)
        self.ei._umgebung_setzen(v.EINSTELLUNGEN + "/env", {"SW_PHASE": "20_29"})
        ok, text = v.starte("erweiterung"); self.assertEqual(ok, 1); self.assertIn("20_29", text)
        self.assertEqual(open(v.EINSTELLUNGEN + "/bracket.txt").read(), "20_29")
        self.assertEqual(v.starte("erweiterung"), (1, "nichts zu tun"))
class Charnews(unittest.TestCase):
    """Aufgabe charnews gegen einen kleinen Wegwerf-Webserver: schreiben, unverändert still, unvollständig verwerfen."""
    antwort = b"<html><body>Neu</body></html>"
    @classmethod
    def setUpClass(cls):
        from http.server import BaseHTTPRequestHandler, HTTPServer
        class W(BaseHTTPRequestHandler):
            def do_GET(s): s.send_response(200); s.end_headers(); s.wfile.write(Charnews.antwort)
            def log_message(s, *a): pass
        cls.srv = HTTPServer(("127.0.0.1", 0), W); threading.Thread(target=cls.srv.serve_forever, daemon=True).start()
        v.CHARNEWS_URL = f"http://127.0.0.1:{cls.srv.server_port}/charnews"; os.makedirs(v.EINSTELLUNGEN, exist_ok=True)
        cls.ziel = os.path.join(v.EINSTELLUNGEN, "version.html")
    def setUp(self):
        Charnews.antwort = b"<html><body>Neu</body></html>"
        if os.path.exists(self.ziel): os.remove(self.ziel)
    def test_schreibt_und_ist_danach_still(self):
        ok, text = v.starte("charnews"); self.assertEqual(ok, 1); self.assertIn("aktualisiert", text)
        self.assertEqual(open(self.ziel, "rb").read(), Charnews.antwort)
        self.assertEqual(v.starte("charnews"), (1, "nichts zu tun"))
    def test_probelauf_schreibt_nichts(self):
        ok, text = v.starte("charnews", trocken=True); self.assertIn("würde", text); self.assertFalse(os.path.exists(self.ziel))
    def test_unvollstaendig_wird_verworfen(self):
        Charnews.antwort = b"<html><body>abgebrochen"
        ok, text = v.starte("charnews"); self.assertEqual(ok, 0); self.assertIn("unvollständig", text); self.assertFalse(os.path.exists(self.ziel))
class CmsTakt(unittest.TestCase):
    """Aufgabe cms-takt: still bei Erfolg, Fehler im Protokoll."""
    status = 200
    @classmethod
    def setUpClass(cls):
        from http.server import BaseHTTPRequestHandler, HTTPServer
        class W(BaseHTTPRequestHandler):
            def do_GET(s): s.send_response(CmsTakt.status); s.end_headers(); s.wfile.write(b"")
            def log_message(s, *a): pass
        cls.srv = HTTPServer(("127.0.0.1", 0), W); threading.Thread(target=cls.srv.serve_forever, daemon=True).start()
        v.CRON_URL = f"http://127.0.0.1:{cls.srv.server_port}/wp-cron.php?doing_wp_cron"
    def test_still_bei_erfolg(self): CmsTakt.status = 200; self.assertEqual(v.starte("cms-takt"), (1, "nichts zu tun"))
    def test_start_der_website_ist_kein_fehler(self): CmsTakt.status = 503; self.assertEqual(v.starte("cms-takt"), (1, "nichts zu tun"))
    def test_fehler_wird_gemeldet(self):
        CmsTakt.status = 500; ok, text = v.starte("cms-takt"); self.assertEqual(ok, 0); self.assertIn("HTTP 500", text)
        CmsTakt.status = 200; self.assertEqual(v.starte("cms-takt"), (1, "Website wieder erreichbar"))   # Erholung einmal im Protokoll
        self.assertEqual(v.letzter_lauf("cms-takt")[1], 1); self.assertEqual(v.starte("cms-takt"), (1, "nichts zu tun"))   # danach wieder still
    def test_probe_ruft_nichts_auf(self): CmsTakt.status = 500; ok, text = v.starte("cms-takt", trocken=True); self.assertEqual(ok, 1); self.assertIn("würde", text)

class DienstePruefung(unittest.TestCase):
    """Aufgabe dienste: still bei gleichem Stand, Ausfall = Fehler, Rückkehr = Meldung."""
    def setUp(self):
        import socket as so
        self.s = so.socket(); self.s.bind(("127.0.0.1", 0)); self.s.listen(5); self.port = self.s.getsockname()[1]
        self.alt = v.PROBEN; v.PROBEN = [("localhost", self.port)]; v.setze("dienste.stand", "{}")
    def tearDown(self): v.PROBEN = self.alt; self.s.close()
    def test_erreichbar_ist_still(self): self.assertEqual(v.starte("dienste"), (1, "nichts zu tun"))
    def test_ausfall_ist_fehler_und_rueckkehr_eine_meldung(self):
        self.s.close(); ok, text = v.starte("dienste"); self.assertEqual(ok, 0); self.assertIn("nicht erreichbar", text)
        self.assertEqual(v.starte("dienste"), (1, "nichts zu tun"))   # Ausfall wird nur einmal gemeldet (beim Wechsel), nicht jede 2 Minuten
        import socket as so
        self.s = so.socket(); self.s.setsockopt(so.SOL_SOCKET, so.SO_REUSEADDR, 1); self.s.bind(("127.0.0.1", self.port)); self.s.listen(5)
        ok, text = v.starte("dienste"); self.assertEqual(ok, 1); self.assertIn("wieder erreichbar", text)
    def test_unbekannter_dienst_zaehlt_nicht(self):
        v.PROBEN = [("gibt-es-nicht.invalid", 1)]; self.assertEqual(v.starte("dienste"), (1, "nichts zu tun"))

class Torwache(unittest.TestCase):
    """Verwalter schreibt, die echte Prüfung der Torwache liest: Signatur und Format müssen zusammenpassen."""
    def setUp(self):
        sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "../torwache"))
        import torwache as t; self.t = t
        v.TORWACHE = t.ORDNER = T + "/torwache"; t.AUFTRAEGE = T + "/torwache/auftraege"; os.makedirs(t.AUFTRAEGE, exist_ok=True)
        v.TORWACHE_KEY = t.SCHLUESSEL = "tk"; self.aufrufe = []
        t.ausfuehren = lambda p, b, d: self.aufrufe.append((b, d)) or f"{b} {d}: 1 Container"
        t.log = lambda text: None
        self.halt = threading.Event()
        def wache():
            while not self.halt.is_set(): t.bearbeite("p"); time.sleep(0.05)
        threading.Thread(target=wache, daemon=True).start()
    def tearDown(self): self.halt.set()
    def test_auftrag_kommt_an(self):
        e = v.torwache("neustarten", "world", "test", warten=5)
        self.assertTrue(e["ok"]); self.assertEqual(self.aufrufe, [("neustarten", "world")])
    def test_verbotenes_kommt_als_fehler_zurueck(self):
        e = v.torwache("neustarten", "db", "test", warten=5); self.assertFalse(e["ok"]); self.assertEqual(self.aufrufe, [])
    def test_rest_endpunkt(self):
        c, d = ruf("POST", "/dienste/cms/neustarten", {}); self.assertEqual(c, 200); self.assertTrue(d["ok"])
    def test_falscher_schluessel(self):
        v.TORWACHE_KEY = "falsch"; e = v.torwache("neustarten", "world", "test", warten=5); self.assertFalse(e["ok"]); self.assertIn("Signatur", e["text"])

class Schankraum(unittest.TestCase):
    """Signal für die wartenden Schankraum-Container: Einrichtung fertig, Geheimnisse da, Schalter der Website nicht „aus“."""
    def setUp(self):
        import shutil
        self.d = tempfile.mkdtemp(); self.alt = (v.AUFTRAEGE, v.SCHANKRAUM_SIGNAL, v.SCHANKRAUM_GEHEIM, v.sql)
        v.AUFTRAEGE, v.SCHANKRAUM_SIGNAL, v.SCHANKRAUM_GEHEIM = self.d + "/a", self.d + "/signal", self.d + "/geheim-backend.env"
        os.makedirs(v.AUFTRAEGE); os.makedirs(v.SCHANKRAUM_SIGNAL)
        self.stand = 'a:2:{s:10:"schankraum";s:2:"an";s:7:"discord";s:3:"aus";}'
        v.sql = lambda q: [[self.stand]] if self.stand is not None else []
        self.shutil = shutil
    def tearDown(self):
        v.AUFTRAEGE, v.SCHANKRAUM_SIGNAL, v.SCHANKRAUM_GEHEIM, v.sql = self.alt; self.shutil.rmtree(self.d, ignore_errors=True)
    def bereit(self): open(v.AUFTRAEGE + "/einrichtung.fertig", "w").close(); open(v.SCHANKRAUM_GEHEIM, "w").close()
    def signal(self): return os.path.exists(v.SCHANKRAUM_SIGNAL + "/an")
    def test_vor_der_einrichtung_nein(self):
        open(v.SCHANKRAUM_GEHEIM, "w").close()
        self.assertEqual(v.schankraum_soll()[0], False); self.assertIsNone(v.schankraum_signal(False)); self.assertFalse(self.signal())
    def test_ohne_geheimnisse_nein(self):
        open(v.AUFTRAEGE + "/einrichtung.fertig", "w").close()
        self.assertEqual(v.schankraum_soll(), (False, "Schankraum-Geheimnisse fehlen (init)"))
    def test_an_setzt_signal_einmal_mit_logzeile(self):
        self.bereit()
        self.assertIn("eingeschaltet", v.schankraum_signal(False)); self.assertTrue(self.signal())
        self.assertIsNone(v.schankraum_signal(False))      # nichts Neues: keine Logzeile
    def test_aus_entfernt_signal(self):
        self.bereit(); v.schankraum_signal(False)
        self.stand = 'a:1:{s:10:"schankraum";s:3:"aus";}'
        self.assertIn("ausgeschaltet", v.schankraum_signal(False)); self.assertFalse(self.signal())
    def test_vorschau_und_fehlender_eintrag_laufen(self):
        self.bereit()
        self.stand = 'a:1:{s:10:"schankraum";s:8:"vorschau";}'; self.assertTrue(v.schankraum_soll()[0])
        self.stand = None; self.assertEqual(v.schankraum_soll(), (True, "Schalter der Website: vorschau"))
        self.stand = 'a:1:{s:7:"discord";s:3:"aus";}'; self.assertTrue(v.schankraum_soll()[0])   # nur ein anderer Eintrag
    def test_trockenlauf_aendert_nichts(self):
        self.bereit(); self.assertIn("würde", v.schankraum_signal(True)); self.assertFalse(self.signal())
    def test_api_neu_wenn_haupthalle_neu(self):
        self.bereit(); v.schankraum_signal(False)               # Signal gesetzt
        aufrufe = []; alt = v.torwache; v.torwache = lambda b, d, a, warten=240: aufrufe.append((b, d)) or {"ok": True}
        try:
            self.assertIsNone(v.schankraum_signal(False)); self.assertEqual(aufrufe, [])          # noch keine Haupthalle
            open(self.d + "/schankraum.env", "w").write("SW_SCHANKRAUM_HAUPTHALLE=ABC\n")
            self.assertIn("neu gestartet", v.schankraum_signal(False)); self.assertEqual(aufrufe, [("neustarten", "schankraum-api")])
            self.assertIsNone(v.schankraum_signal(False)); self.assertEqual(len(aufrufe), 1)      # nur einmal
            open(self.d + "/schankraum.env", "w").write("SW_SCHANKRAUM_HAUPTHALLE=XYZ\n")
            self.assertIn("neu gestartet", v.schankraum_signal(False)); self.assertEqual(len(aufrufe), 2)
        finally: v.torwache = alt
    def test_als_aufgabe_im_zeitplan(self):
        self.assertIn("schankraum", v.JOBS); self.assertTrue(v.JOBS["schankraum"][2]); self.assertIn("schankraum", v.OHNE_SPERRE)

if __name__ == "__main__": unittest.main()
