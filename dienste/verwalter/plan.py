"""Neustart-Plan, Nachtneustart und Weltwächter (früher werkzeuge/sw-nachtneustart.sh und sw-weltwaechter.sh).

Geplant wird in der Verwaltung unter „Neustart-Plan“ (Dashboard, Tabellen sw_plan_* in acore_dashboard, legt das Dashboard an).
Ausgeführt wird hier, ohne Docker: Ansagen und Neustart über soap-api, Stoppen/Starten der Welt über die Torwache.
  - restart:  SOAP „server restart N“ (Countdown im Spiel), Docker startet die Welt danach selbst (unless-stopped).
  - shutdown: Ansage über SOAP, zum Zeitpunkt stoppt die Torwache die Welt (docker stop: bleibt aus, auch nach einem Docker-Neustart).
  - start:    Torwache startet die Welt.
Nachtneustart: höchstens einmal je Nacht im Fenster, nur ohne echte Spieler, bevorzugt bei wenigen Bots, nicht nach kurzer Laufzeit.
Wächter: ist die Welt weg, zeigt die Website die Wartungsseite mit Grund (daten/wartung/stand.json + modus.json, "quelle":"welt");
ist sie wieder da, nimmt er beides zurück. Fremde Wartungsanzeigen (Sicherung, Wechsel, von Hand) haben Vorrang. Abstürze startet
Docker selbst neu (restart: unless-stopped). Alles, was hier geschieht, steht in sw_plan_log (Seite „Neustart-Plan“).

Kontext k (aus verwalter.py, im Test nachgebaut): sql, soap, torwache, zustand, erreichbar, wartung, auftraege, einstellung, setze, jetzt, lokal."""
import json, os

DASH = "acore_dashboard"
BOTPREFIX = os.environ.get("SW_NEUSTART_BOTPREFIX", "RNDBOT")
STARTDAUER = 240   # Sekunden, bis die Welt nach einem Neustart wieder erreichbar ist, solange keine Messung vorliegt
VORGABEN = {"nacht_an": "1", "nacht_von": "02:30", "nacht_bis": "05:00", "nacht_max_bots": "150", "nacht_countdown": "60",
            "nacht_min_laufzeit": "6", "nacht_aussetzen": "", "nacht_letzte": ""}   # wie dienste/dashboard/serverplan/serverplan.js

def q(s): return "'" + str(s).replace("\\", "\\\\").replace("'", "''") + "'"

def plog(k, text):
    k.sql(f"INSERT INTO {DASH}.sw_plan_log (text) VALUES ({q(text[:500])})")
    return text

def einstellungen(k):
    s = dict(VORGABEN)
    for r in k.sql(f"SELECT k, v FROM {DASH}.sw_plan_settings"): s[r[0]] = r[1] if len(r) > 1 else ""
    return s

def setze_plan(k, name, wert):
    k.sql(f"INSERT INTO {DASH}.sw_plan_settings (k, v) VALUES ({q(name)}, {q(wert)}) ON DUPLICATE KEY UPDATE v = VALUES(v)")

def welt(k):
    """Zustand des world-Containers laut Torwache, None wenn die Torwache nichts Aktuelles meldet."""
    z = k.zustand()
    return z.get("dienste", {}).get("world") if z.get("ok") else None

def laeuft(w): return bool(w) and w.get("zustand") == "running"

# ---- Ansage: was der Wächter beim nächsten Ausfall anzeigen soll ---------------------------------------------------------
def _datei(k, name): return os.path.join(k.wartung, name)

def ansage(k, ab, grund, aus=False, bis=None):
    _schreibe(_datei(k, "ansage.json"), {"ab": int(ab), "grund": grund, "aus": aus, "bis": int(bis) if bis else None})

def ansage_weg(k):
    try: os.remove(_datei(k, "ansage.json"))
    except FileNotFoundError: pass

def _lies(pfad):
    try:
        with open(pfad, encoding="utf-8") as f: return json.load(f)
    except (OSError, ValueError): return None

def _schreibe(pfad, daten):
    with open(pfad + ".neu", "w", encoding="utf-8") as f: json.dump(daten, f, ensure_ascii=False)
    os.chmod(pfad + ".neu", 0o644); os.replace(pfad + ".neu", pfad)

def minuten_text(s):
    m = (s + 30) // 60
    return f"{m} Minute{'' if m == 1 else 'n'}" if m >= 1 else f"{s} Sekunden"

# ---- Wartungsaufträge (sw_plan_auftrag) ---------------------------------------------------------------------------------
def _status(k, aid, status, meldung):
    k.sql(f"UPDATE {DASH}.sw_plan_auftrag SET status = {q(status)}, meldung = {q(meldung[:255])}, "
          f"ausgefuehrt_am = COALESCE(ausgefuehrt_am, NOW()) WHERE id = {int(aid)}")

def auftraege(k):
    w = welt(k)
    if w is None: return None   # ohne Zustand der Torwache keine Entscheidung (GET /dienste zeigt, warum)
    an, aus = laeuft(w), []
    # Laufende Aufträge weiterführen oder abschließen
    for aid, aktion, rest, seit, meldung in k.sql(f"SELECT id, aktion, TIMESTAMPDIFF(SECOND, NOW(), zeit), UNIX_TIMESTAMP(ausgefuehrt_am), meldung "
                                                 f"FROM {DASH}.sw_plan_auftrag WHERE status = 'laeuft'"):
        rest = int(rest)
        if aktion == "restart" and an and w.get("gestartet", 0) > int(float(seit)):
            _status(k, aid, "erledigt", "Welt neu gestartet"); aus.append(plog(k, f"Auftrag {aid}: Welt ist neu gestartet."))
        elif aktion == "shutdown" and not an:
            _status(k, aid, "erledigt", "Welt heruntergefahren"); aus.append(plog(k, f"Auftrag {aid}: Welt ist heruntergefahren und bleibt aus."))
        elif aktion == "shutdown" and rest <= 0:
            e = k.torwache("stoppen", "world")
            if not e.get("ok"): _status(k, aid, "fehler", e.get("text", "")); aus.append(plog(k, f"Auftrag {aid}: Stoppen fehlgeschlagen: {e.get('text')}"))
        elif aktion == "shutdown" and rest <= 60 and "1 min" not in meldung:
            k.soap("POST", "/ankuendigung", {"text": "Die Welt fährt in einer Minute herunter."})
            _status(k, aid, "laeuft", meldung + " (1 min angesagt)")
    # Fällige Aufträge: Countdown so, dass die Welt zum geplanten Zeitpunkt runtergeht
    for aid, aktion, countdown, rest, grund, von in k.sql(
            f"SELECT id, aktion, countdown, GREATEST(TIMESTAMPDIFF(SECOND, NOW(), zeit), 0), REPLACE(REPLACE(grund, CHAR(9), ' '), CHAR(10), ' '), erstellt_von "
            f"FROM {DASH}.sw_plan_auftrag WHERE status = 'geplant' AND zeit - INTERVAL countdown SECOND <= NOW() ORDER BY zeit, id"):
        rest = min(max(int(rest), 10), 3600); zusatz = f" – {grund}" if grund else ""
        if aktion == "start":
            if an: _status(k, aid, "erledigt", "Welt lief schon"); aus.append(plog(k, f"Auftrag {aid} (Welt starten, {von}): Welt lief schon.")); continue
            e = k.torwache("starten", "world")
            _status(k, aid, "erledigt" if e.get("ok") else "fehler", "gestartet" if e.get("ok") else e.get("text", ""))
            aus.append(plog(k, f"Auftrag {aid} ({von}): " + ("Welt wird gestartet." if e.get("ok") else f"Start fehlgeschlagen: {e.get('text')}")))
            continue
        if not an:
            _status(k, aid, "fehler", "Welt lief nicht"); aus.append(plog(k, f"Auftrag {aid} ({aktion}): Welt lief nicht – nichts getan.")); continue
        try:
            if aktion == "restart":
                ansage(k, k.jetzt() + rest, grund or "Geplanter Neustart")
                k.soap("POST", "/neustart", {"sekunden": rest})
            else:
                start = k.sql(f"SELECT UNIX_TIMESTAMP(zeit) FROM {DASH}.sw_plan_auftrag WHERE status = 'geplant' AND aktion = 'start' AND zeit > NOW() ORDER BY zeit LIMIT 1")
                ansage(k, k.jetzt() + rest, grund or "Geplante Wartung", aus=True, bis=int(float(start[0][0])) if start else None)
                k.soap("POST", "/ankuendigung", {"text": f"Die Welt fährt in {minuten_text(rest)} herunter{zusatz}."})
        except Exception as e:
            ansage_weg(k); _status(k, aid, "fehler", "soap-api nicht erreichbar")
            aus.append(plog(k, f"Auftrag {aid}: soap-api nicht erreichbar – nichts getan ({e})")); continue
        _status(k, aid, "laeuft", f"Countdown {rest} s")
        aus.append(plog(k, f"Auftrag {aid} von {von or '?'}: {'Neustart' if aktion == 'restart' else 'Herunterfahren'} in {rest} s{zusatz}"))
    return "\n".join(aus) or None

# ---- Nachtneustart ----------------------------------------------------------------------------------------------------
def _minuten(hhmm): h, m = hhmm.split(":"); return int(h) * 60 + int(m)

def nachtfenster(s, lokal):
    """(im_fenster, rest_minuten, nacht) – „Nacht“ = Datum des Fensterbeginns, wie in der Verwaltung."""
    from datetime import timedelta
    j, von, bis = lokal.hour * 60 + lokal.minute, _minuten(s["nacht_von"]), _minuten(s["nacht_bis"])
    if von <= bis: im, rest = von <= j < bis, bis - j
    else: im, rest = (j >= von or j < bis), (bis - j + 1440) % 1440
    tag = lokal.date()
    if von > bis and j < bis: tag -= timedelta(days=1)
    elif von <= bis and j >= bis: tag += timedelta(days=1)
    return im, rest, tag.isoformat()

def zahlen(k):
    """(echte Spieler, Bots, Text) – Spieler = Maximum aus Datenbank (online, kein Bot-Konto) und SOAP „Verbundene Spieler“."""
    p = q(BOTPREFIX)
    r = k.sql(f"SELECT COALESCE(SUM(UPPER(a.username) NOT LIKE CONCAT(UPPER({p}), '%')), 0), COALESCE(SUM(UPPER(a.username) LIKE CONCAT(UPPER({p}), '%')), 0) "
              f"FROM acore_characters.characters c JOIN acore_auth.account a ON a.id = c.account WHERE c.online = 1")
    db_spieler, bots = (int(r[0][0]), int(r[0][1])) if r else (0, 0)
    verbunden = None
    try:
        for zeile in k.soap("GET", "/server").get("ausgabe", "").splitlines():
            for vorn in ("Verbundene Spieler:", "Connected players:"):
                if zeile.strip().startswith(vorn): verbunden = int(zeile.split(":", 1)[1].split()[0])
    except Exception: pass   # nur Zusatz: die Datenbank zählt schon
    return max(db_spieler, verbunden or 0), bots, f"Spieler {max(db_spieler, verbunden or 0)} (verbunden {verbunden if verbunden is not None else '?'}, DB {db_spieler}), Bots {bots}"

def _halbstuendlich(k, text):
    """Wartemeldungen höchstens einmal je halbe Stunde ins Protokoll."""
    lokal = k.lokal(); schluessel = f"{lokal:%F %H}:{lokal.minute // 30}"
    if k.einstellung("plan.wartemeldung", "") == schluessel: return None
    k.setze("plan.wartemeldung", schluessel); return plog(k, text)

def nachtneustart(k):
    s = einstellungen(k)
    if s["nacht_an"] == "0": return None
    im, rest_min, nacht = nachtfenster(s, k.lokal())
    if not im or s["nacht_letzte"] == nacht: return None
    if s["nacht_aussetzen"] == nacht: setze_plan(k, "nacht_letzte", nacht); return plog(k, "Nachtneustart: diese Nacht ausgesetzt.")
    w = welt(k)
    if not laeuft(w): return None
    if int(k.sql(f"SELECT COUNT(*) FROM {DASH}.sw_plan_auftrag WHERE status = 'laeuft' OR (status = 'geplant' AND zeit < NOW() + INTERVAL 2 HOUR)")[0][0]):
        return None   # keine Doppelung mit einem laufenden oder bald fälligen Auftrag
    laufzeit = (k.jetzt() - w.get("gestartet", k.jetzt())) // 3600
    if laufzeit < int(s["nacht_min_laufzeit"]):
        setze_plan(k, "nacht_letzte", nacht)
        return plog(k, f"Nachtneustart: Welt läuft erst {laufzeit} h (< {s['nacht_min_laufzeit']} h) – diese Nacht nicht nötig.")
    spieler, bots, lage = zahlen(k); lage += f", Laufzeit {laufzeit} h"
    if spieler > 0:
        if rest_min <= 1:
            setze_plan(k, "nacht_letzte", nacht); return plog(k, "Nachtneustart fällt diese Nacht aus – bis zum Fensterende war ein Spieler online.")
        return _halbstuendlich(k, f"Nachtneustart wartet: {lage}")
    if bots > int(s["nacht_max_bots"]) and rest_min > 30:
        return _halbstuendlich(k, f"Nachtneustart wartet auf weniger Bots (> {s['nacht_max_bots']}): {lage}")
    setze_plan(k, "nacht_letzte", nacht)
    countdown = min(max(int(s["nacht_countdown"]), 10), 3600)
    ansage(k, k.jetzt() + countdown, "Nächtlicher Routine-Neustart")
    try:
        k.soap("POST", "/neustart", {"sekunden": countdown})
        return plog(k, f"Nachtneustart in {countdown} s: {lage}")
    except Exception as e:
        ansage(k, k.jetzt(), "Nächtlicher Routine-Neustart")
        k.torwache("neustarten", "world")
        return plog(k, f"Nachtneustart: soap-api nicht erreichbar ({e}) – Torwache startet die Welt neu ({lage})")

def neustart_plan(k):
    """Verwalter-Aufgabe „neustart-plan“: erst Aufträge, dann Nachtneustart."""
    teile = [t for t in (auftraege(k), nachtneustart(k)) if t]
    return "\n".join(teile) or None

# ---- Weltwächter ------------------------------------------------------------------------------------------------------
def _eigen(pfad):
    d = _lies(pfad)
    return bool(d) and d.get("quelle") == "welt"

def startdauer(k):
    werte = sorted(json.loads(k.einstellung("waechter.startdauern", "[]")))
    return werte[len(werte) // 2] if werte else STARTDAUER

def waechter(k):
    """Verwalter-Aufgabe „waechter“: Wartungsseite bei Ausfall von Welt, Datenbank oder Anmeldung. Gibt nur bei Wechseln Text zurück."""
    if any(os.path.exists(os.path.join(k.auftraege, n)) for n in ("einrichtung.offen", "welt.halt")): return None   # Assistent / Zeitalterwechsel
    z = k.zustand()
    if not z.get("ok"): return None
    d = z.get("dienste", {}); w = d.get("world") or {}
    stand, modus = _datei(k, "stand.json"), _datei(k, "modus.json")
    st = json.loads(k.einstellung("waechter.zustand", "{}")); jetzt = k.jetzt()
    erreichbar = laeuft(w) and k.erreichbar("world", 8085)
    stoerung = ""
    if erreichbar:
        db = d.get("db") or {}
        if db.get("zustand") != "running" or db.get("gesund") == "krank": stoerung = "Die Datenbank antwortet nicht"
        elif not k.erreichbar("auth", 3724): stoerung = "Die Anmeldung ist nicht erreichbar"

    if erreichbar and not stoerung:   # alles gut
        if not st: return None
        k.setze("waechter.zustand", "{}"); ansage_weg(k)
        for f in (stand, modus):
            if _eigen(f): os.remove(f)
        if not st.get("aktiv"): return None
        dauer = jetzt - st.get("seit", jetzt)
        if st.get("art") in ("neustart", "absturz"):
            werte = (json.loads(k.einstellung("waechter.startdauern", "[]")) + [dauer])[-5:]
            k.setze("waechter.startdauern", json.dumps(werte))
        return plog(k, f"Weltwächter: Welt wieder erreichbar nach {minuten_text(dauer)}, Wartungsseite zurückgenommen.")

    fremd = (os.path.exists(stand) and not _eigen(stand)) or (os.path.exists(modus) and not _eigen(modus))
    if fremd or st.get("abgeschaltet"): return None   # Sicherung, Wechsel oder Admin haben Vorrang
    if st.get("aktiv"):
        if not os.path.exists(modus):   # ein Admin hat den Wartungsmodus abgeschaltet: für diesen Ausfall stillhalten
            if _eigen(stand): os.remove(stand)
            k.setze("waechter.zustand", json.dumps({**st, "aktiv": False, "abgeschaltet": True}))
            return plog(k, "Weltwächter: Wartungsmodus von Hand abgeschaltet – bis die Welt wieder da ist, halte ich still.")
        if not stoerung or st.get("art") == "stoerung": return None   # Anzeige steht schon
    # Was ist los?
    a = _lies(_datei(k, "ansage.json"))
    if a and not (a["ab"] - 60 <= jetzt <= a["ab"] + 1800): a = None   # nicht für diesen Ausfall
    if stoerung: art, grund, bis = "stoerung", stoerung, None
    elif a: art, grund, bis = ("wartung" if a.get("aus") else "neustart"), a.get("grund", ""), a.get("bis") or (None if a.get("aus") else jetzt + startdauer(k))
    elif not w: art, grund, bis = "wartung", "Der Weltserver ist nicht gestartet", None
    elif w.get("zustand") != "running" and (w.get("speicher_voll") or w.get("exit") not in (0, 2)):
        art, bis = "absturz", None
        grund = "Der Weltserver hatte keinen Speicher mehr" if w.get("speicher_voll") else f"Unerwarteter Ausfall des Weltservers (Exit {w.get('exit')})"
    elif w.get("zustand") == "exited" and w.get("exit") == 0: art, grund, bis = "wartung", "Der Weltserver ist abgeschaltet", None
    else: art, grund, bis = "neustart", "Die Welt startet neu", jetzt + startdauer(k)
    seit = st.get("seit", jetzt)
    _schreibe(stand, {"art": art, "ziel": "", "seit": seit, **({"bis": bis} if bis else {}), "grund": grund, "lage": "", "quelle": "welt"})
    _schreibe(modus, {"seit": seit, **({"bis": bis} if bis else {}), "quelle": "welt"})
    k.setze("waechter.zustand", json.dumps({"aktiv": True, "seit": seit, "art": art}))
    return plog(k, f"Weltwächter: Wartungsseite an ({art}): {grund}")
