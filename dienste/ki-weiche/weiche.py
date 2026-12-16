#!/usr/bin/env python3
"""KI-Weiche: steht zwischen Silberwacht und OpenRouter, damit der Server auch ohne OpenRouter weiterlebt.

Alle KI-Wege im Betrieb (mod-ollama-chat, mod-ollama-director, mod-pbc, Website) sprechen eine
OpenAI-kompatible Adresse an (SW_OPENROUTER_BASE). Zeigt die auf die Weiche, gilt:

  * Normalfall: Anfrage geht unverändert an KI_UPSTREAM (OpenRouter), Antwort unverändert zurück.
    Antworten auf Bot-Gerede, Ereignisse und Emotes werden als Beispiel gespeichert (nur der Bot-Satz und
    Merkmale wie Persönlichkeit und Thema – keine Spielernachrichten, keine Schlüssel).
  * OpenRouter weg (keine Verbindung, Zeitüberschreitung, 5xx), kein Guthaben (402), Schlüssel ungültig
    (401/403) oder gedrosselt (429): Die Weiche antwortet selbst –
        Gerede/Ereignis/Emote   ein echter, früher gesammelter Satz passender Persönlichkeit/Thema/Ereignis,
                                Name, Ort und Gebiet werden auf den jetzigen Bot umgeschrieben
        Antwort an Spieler,     ein kurzer neutraler Satz (die Weiche kann nicht wirklich antworten)
        Begleiter-Gespräch
        Stimmungsbewertung      NEUTRAL
        alles andere            503 wie ein OpenRouter-Ausfall (Director, Gedächtnis, Website versuchen es später)
    Danach ist OpenRouter für eine Weile gesperrt (keine Wartezeit für die Spieler); die nächste Anfrage nach
    Ablauf der Sperre probiert es wieder.

Nur Standardbibliothek. Einstellungen über Umgebungsvariablen (siehe EINSTELLUNGEN unten).
  GET /status   Zustand als JSON (Upstream ok/gesperrt, Zähler, Pool-Größe, Last heute)

Lastaufzeichnung (SW-547, 7.12.2026): je Chat-Anfrage eine Zeile in /daten/last/JJJJ-MM-TT.jsonl mit Zeit, Art,
Absender (X-Title), Modell, Tokens ein/aus, Dauer, Status und Weg – keine Prompts, keine Antworten, keine Schlüssel.
Grundlage für die Bemessung eines eigenen KI-Rechners (SW-545).
"""
import collections
import datetime
import hashlib
import http.server
import json
import os
import random
import re
import socketserver
import sys
import threading
import time
import urllib.error
import urllib.request
import uuid

E = os.environ.get
EINSTELLUNGEN = {
    "KI_PORT": "8088",
    "KI_UPSTREAM": "https://openrouter.ai/api/v1",   # ohne /chat/completions
    "KI_MODUS": "auto",            # auto | lokal (nie Upstream, zum Testen) | durchreichen (nie selbst antworten)
    "KI_DATEN": "/daten",          # Beispiele (beispiele/JJJJ-MM-TT.jsonl)
    "KI_TIMEOUT": "25",            # Sekunden; mod-pbc wartet 30 s
    "KI_TIMEOUT_BILD": "240",      # Sekunden für Bildaufrufe (modalities: image) – Porträts brauchen oft 30–90 s
    "KI_TIMEOUT_HINTERGRUND": "240",  # Sekunden für Hintergrund-Aufrufe (Kopf X-SW-Hintergrund: 1), z. B. Spieler-Karten, Besinnung
    "KI_SPERRE": "120",            # Sekunden ohne Upstream nach Netz-/Serverfehler (verdoppelt sich bis KI_SPERRE_MAX)
    "KI_SPERRE_MAX": "900",
    "KI_SPERRE_KREDIT": "900",     # nach 402/401/403
    "KI_SPERRE_429": "30",
    "KI_POOL_JE_FACH": "300",      # so viele Sätze je Fach im Speicher (neueste)
    "KI_POOL_TAGE": "60",          # Beispiele der letzten n Tage beim Start laden
    "KI_TAGESGRENZE": "0",         # US-$ je Tag für den Upstream (SW-2, Einrichtungsassistent); 0 = keine Grenze
}
CFG = {k: E(k, v) for k, v in EINSTELLUNGEN.items()}
PORT, UPSTREAM, MODUS = int(CFG["KI_PORT"]), CFG["KI_UPSTREAM"].rstrip("/"), CFG["KI_MODUS"]
DATEN = CFG["KI_DATEN"]
TIMEOUT = float(CFG["KI_TIMEOUT"])
TIMEOUT_BILD = float(CFG["KI_TIMEOUT_BILD"])
TIMEOUT_HINTERGRUND = float(CFG["KI_TIMEOUT_HINTERGRUND"])
SPERRE, SPERRE_MAX = float(CFG["KI_SPERRE"]), float(CFG["KI_SPERRE_MAX"])
SPERRE_KREDIT, SPERRE_429 = float(CFG["KI_SPERRE_KREDIT"]), float(CFG["KI_SPERRE_429"])
POOL_JE_FACH, POOL_TAGE = int(CFG["KI_POOL_JE_FACH"]), int(CFG["KI_POOL_TAGE"])
try:
    TAGESGRENZE = max(0.0, float(CFG["KI_TAGESGRENZE"] or 0))
except ValueError:
    TAGESGRENZE = 0.0
WEITERGEREICHTE_KOEPFE = ("authorization", "content-type", "http-referer", "x-title", "accept")


def log(*a):
    print(time.strftime("%Y-%m-%d %H:%M:%S"), *a, flush=True)


# ------------------------------------------------------------------ Erkennen, was eine Anfrage ist
# Die Muster stammen aus den deutschen Vorlagen (i18n/deDE/mod_ollama_chat.conf, mod-pbc prompts/deDE).
ARTEN = [
    ("stimmung", re.compile(r"Bewerte die Stimmung dieser Nachricht")),
    ("emote", re.compile(r"hat dir gegenüber gerade das Emote '")),
    ("ereignis", re.compile(r"Ereignis: .*Reagiere auf genau dieses Ereignis", re.S)),
    ("antwort", re.compile(r"Du bist ein WoW-Spieler, der das Spiel .*sagte: '", re.S)),
    ("gerede", re.compile(r"Du bist ein Spieler in World of Warcraft\. Name: ")),
    ("begleiter", re.compile(r"Deine Aufgabe ist es, als dein Charakter auf CURRENT EVENT zu reagieren")),
]
SELBST = {"gerede", "ereignis", "emote", "antwort", "begleiter", "stimmung"}   # darauf antwortet die Weiche im Notfall
LERNEN = {"gerede", "ereignis", "emote"}                                       # davon sammelt sie Beispiele


def text_der_anfrage(body):
    teile = []
    for m in body.get("messages") or []:
        c = m.get("content")
        if isinstance(c, str):
            teile.append(c)
        elif isinstance(c, list):  # OpenAI-Teile [{type:text,text:…}]
            teile += [p.get("text", "") for p in c if isinstance(p, dict)]
    if isinstance(body.get("prompt"), str):
        teile.append(body["prompt"])
    return "\n".join(teile)


def art_der_anfrage(text, koepfe):
    if "director" in koepfe.get("x-title", "").lower():
        return "director"
    for name, muster in ARTEN:
        if muster.search(text):
            return name
    return "sonst"


def feld(muster, text):
    m = re.search(muster, text, re.S)
    return m.group(1).strip() if m else ""


THEMA_RE = re.compile(r"((?:Beschwer|Mach|Sag|Kommentiere|Erwähne|Sprich|Frag)\b[^.?!]{3,120}[.?!])")


def merkmale(art, text):
    """Was den Satz bestimmt (Fach) und was nach dem Einsetzen anders heißen muss (Platzhalter)."""
    m = {
        "pers": feld(r"PERSÖNLICHKEIT: ([^:.]{1,40}):", text) or feld(r"Persönlichkeit: ([^:.]{1,40}):", text),
        "name": feld(r"Name: ([^,]{1,24}),", text) or feld(r"Du bist ([^,]{1,24}), ein", text),
        "ort": feld(r"(?:Ort|Du bist gerade in): ?([^,]{1,60}), Gebiet", text),
        "gebiet": feld(r"Gebiet: ([^,]{1,60}), Kontinent", text),
        "kontinent": feld(r"Kontinent: ([^.]{1,40})\.", text),
    }
    if art == "gerede":
        # die Themen-Variation steht hinter der Vorlage; erster passender Satz nach „Schreib locker“ oder davor
        kandidaten = [t for t in THEMA_RE.findall(text) if not t.startswith("Schreib")]
        m["thema"] = kandidaten[-1] if kandidaten else ""
    elif art == "ereignis":
        m["akteur"] = feld(r"Ereignis: (\S+)", text)
        m["thema"] = feld(r"Ereignis: \S+ ([^.]{1,60}?)(?: \S+)?\. Reagiere", text) or feld(r"Ereignis: \S+ (\S+(?: \S+)?)", text)
    elif art == "emote":
        m["thema"] = feld(r"das Emote '([^']{1,30})'", text)
        m["spieler"] = feld(r"\. ([^,.]{1,24}), ein [^,]{1,40} hat dir gegenüber", text)
    return m


def fach(art, pers, thema):
    t = hashlib.sha1(thema.encode()).hexdigest()[:10] if thema else "-"
    return f"{art}|{pers or '-'}|{t}"


PLATZHALTER = ("name", "ort", "gebiet", "kontinent", "akteur", "spieler")


def verallgemeinern(satz, m):
    """Namen des konkreten Bots/Orts durch Platzhalter ersetzen (längste zuerst)."""
    werte = sorted(((k, m.get(k, "")) for k in PLATZHALTER if len(m.get(k, "")) >= 3), key=lambda kv: -len(kv[1]))
    for k, v in werte:
        satz = re.sub(r"(?<!\w)" + re.escape(v) + r"(?!\w)", "{" + k + "}", satz)
    return satz


def einsetzen(satz, m):
    def ersatz(mo):
        return m.get(mo.group(1)) or {"name": "ich", "spieler": "du", "akteur": "jemand"}.get(mo.group(1), "hier")
    return re.sub(r"\{(" + "|".join(PLATZHALTER) + r")\}", ersatz, satz)


def brauchbar(satz):
    return 3 <= len(satz) <= 400 and "\n\n" not in satz and not satz.lstrip().startswith(("{", "[", "<", "#"))


# ------------------------------------------------------------------ Satz-Pool
NOTFALL = {
    "antwort": ["Moment, gleich.", "Hm, lass mich kurz überlegen.", "Später, ich bin gerade beschäftigt.",
                "Gute Frage, weiß ich grad nicht.", "Mal sehen.", "Kann sein, keine Ahnung.", "Ja, vielleicht."],
    "begleiter": ["Einen Moment, mir fehlen gerade die Worte.", "Lass uns erst weiterziehen, dann reden wir.",
                  "Hm. Darüber muss ich nachdenken.", "Später. Ich behalte lieber die Umgebung im Blick.",
                  "Ich höre dich. Gib mir einen Augenblick.", "Nicht jetzt – irgendetwas stimmt hier nicht."],
    "gerede": ["Hat jemand Lust auf eine Gruppe?", "Ganz schön viel los heute.", "Ich brauch dringend mehr Gold.",
               "Wer kennt sich hier gut aus?", "Endlich wieder ein Stück weiter.", "Hier ist es ruhig heute."],
    "ereignis": ["Nicht schlecht!", "Glückwunsch!", "Das ging ja schnell.", "Weiter so!", "Na also."],
    "emote": ["Hallo auch!", "Na du?", "Haha.", "Was denn?", "Ganz meinerseits."],
}


class Pool:
    def __init__(self, ordner):
        self.ordner = ordner
        self.lock = threading.Lock()
        self.faecher = collections.defaultdict(lambda: collections.deque(maxlen=POOL_JE_FACH))
        self.zuletzt = collections.defaultdict(lambda: collections.deque(maxlen=8))
        self.geladen = 0

    def laden(self):
        d = os.path.join(self.ordner, "beispiele")
        if not os.path.isdir(d):
            return
        grenze = (datetime.date.today() - datetime.timedelta(days=POOL_TAGE)).isoformat()
        for datei in sorted(os.listdir(d)):
            if not datei.endswith(".jsonl") or datei[:10] < grenze:
                continue
            with open(os.path.join(d, datei), encoding="utf-8") as fh:
                for zeile in fh:
                    try:
                        b = json.loads(zeile)
                        self._rein(b["art"], b.get("pers", ""), b.get("thema", ""), b["satz"])
                    except (ValueError, KeyError):
                        continue

    def _rein(self, art, pers, thema, satz):
        """False, wenn der Satz in seinem Fach schon liegt (OpenRouter wiederholt sich gelegentlich)."""
        genau = fach(art, pers, thema)
        if satz in self.faecher[genau]:
            return False
        for f in {genau, fach(art, pers, ""), fach(art, "", "")}:
            if satz not in self.faecher[f]:
                self.faecher[f].append(satz)
        self.geladen += 1
        return True

    def merken(self, art, m, satz):
        satz = satz.strip().strip('"').strip()
        if not brauchbar(satz):
            return
        allgemein = verallgemeinern(satz, m)
        eintrag = {"zeit": int(time.time()), "art": art, "pers": m.get("pers", ""), "thema": m.get("thema", ""),
                   "satz": allgemein}
        with self.lock:
            if not self._rein(art, eintrag["pers"], eintrag["thema"], allgemein):
                return
            d = os.path.join(self.ordner, "beispiele")
            try:
                os.makedirs(d, exist_ok=True)
                with open(os.path.join(d, datetime.date.today().isoformat() + ".jsonl"), "a", encoding="utf-8") as fh:
                    fh.write(json.dumps(eintrag, ensure_ascii=False) + "\n")
            except OSError as e:
                log("[!] Beispiel nicht gespeichert:", e)

    def ziehen(self, art, m):
        with self.lock:
            for f in (fach(art, m.get("pers", ""), m.get("thema", "")), fach(art, m.get("pers", ""), ""), fach(art, "", "")):
                saetze = self.faecher.get(f)
                if saetze:
                    frisch = [s for s in saetze if s not in self.zuletzt[f]] or list(saetze)
                    s = random.choice(frisch)
                    self.zuletzt[f].append(s)
                    return einsetzen(s, m), "pool"
        return random.choice(NOTFALL.get(art, NOTFALL["gerede"])), "notfall"

    def groesse(self):
        with self.lock:
            return {a: len(self.faecher.get(fach(a, "", ""), ())) for a in sorted(LERNEN)}


# ------------------------------------------------------------------ Zustand von OpenRouter
class Zustand:
    def __init__(self):
        self.lock = threading.Lock()
        self.gesperrt_bis = 0.0
        self.grund = ""
        self.fehler_folge = 0
        self.zaehler = collections.Counter()
        self.seit = time.time()

    def gesperrt(self):
        with self.lock:
            return time.time() < self.gesperrt_bis

    def sperren(self, grund, sekunden=None):
        with self.lock:
            self.fehler_folge += 1
            dauer = sekunden if sekunden is not None else min(SPERRE * 2 ** (self.fehler_folge - 1), SPERRE_MAX)
            neu = time.time() + dauer
            if neu > self.gesperrt_bis:
                self.gesperrt_bis = neu
            if grund != self.grund:
                log(f"[!] OpenRouter gesperrt für {int(dauer)} s: {grund}")
            self.grund = grund

    def ok(self):
        with self.lock:
            if self.grund:
                log("OpenRouter wieder erreichbar")
            self.fehler_folge, self.grund, self.gesperrt_bis = 0, "", 0.0

    def zaehlen(self, *schluessel):
        with self.lock:
            for s in schluessel:
                self.zaehler[s] += 1

    def bericht(self):
        with self.lock:
            return {"modus": MODUS, "upstream": UPSTREAM, "gesperrt": time.time() < self.gesperrt_bis,
                    "gesperrt_noch_s": max(0, int(self.gesperrt_bis - time.time())), "grund": self.grund,
                    "seit": datetime.datetime.fromtimestamp(self.seit).isoformat(timespec="seconds"),
                    "zaehler": dict(sorted(self.zaehler.items()))}


class Last:
    """Lastaufzeichnung je Anfrage (Datei je Tag) und Tagessummen je Art/Absender im Speicher."""

    def __init__(self, ordner):
        self.ordner = os.path.join(ordner, "last")
        self.lock = threading.Lock()
        self.tag = ""
        self.summe = {}

    def notieren(self, zeile):
        tag = time.strftime("%Y-%m-%d")
        schluessel = zeile["art"] + (" | " + zeile["titel"] if zeile.get("titel") else "")
        with self.lock:
            if tag != self.tag:
                self.tag, self.summe = tag, {}
            s = self.summe.setdefault(schluessel, {"n": 0, "ein": 0, "aus": 0, "ms": 0})
            s["n"] += 1
            s["ein"] += zeile.get("ein", 0)
            s["aus"] += zeile.get("aus", 0)
            s["ms"] += zeile.get("ms", 0)
            try:
                os.makedirs(self.ordner, exist_ok=True)
                with open(os.path.join(self.ordner, tag + ".jsonl"), "a", encoding="utf-8") as f:
                    f.write(json.dumps(zeile, ensure_ascii=False) + "\n")
            except OSError:
                pass

    def bericht(self):
        with self.lock:
            return {"tag": self.tag, "je_art": dict(sorted(self.summe.items()))}


ZUSTAND = Zustand()
POOL = Pool(DATEN)
LAST = Last(DATEN)


class Minute:
    """SW-562: eine Sammelzeile je Minute fürs Log (Verwaltungskonsole „Dienste“) – Aufrufe, Wege, Dauer, Token, Fehler."""

    def __init__(self):
        self.lock = threading.Lock()
        self.neu()

    def neu(self):
        self.n, self.ms, self.ein, self.aus, self.fehler = 0, 0, 0, 0, 0
        self.wege, self.arten = collections.Counter(), collections.Counter()

    def notieren(self, e):
        with self.lock:
            self.n += 1
            self.ms += e["ms"]
            self.ein += e["ein"]
            self.aus += e["aus"]
            self.fehler += e["status"] >= 400
            self.wege[e["weg"] or "?"] += 1
            self.arten["Hintergrund" if e["hg"] else e["art"]] += 1

    def zeile(self):
        with self.lock:
            if not self.n:
                return None
            arten = ", ".join(f"{n} {a}" for a, n in self.arten.most_common(4))
            wege = ", ".join(f"{w} {n}" for w, n in self.wege.most_common())
            z = (f"Letzte Minute: {self.n} Aufruf{'' if self.n == 1 else 'e'} ({arten}) · Wege: {wege}"
                 f" · Ø {format(self.ms / self.n / 1000, '.1f').replace('.', ',')} s"
                 f" · {self.ein} → {self.aus} Token" + (f" · {self.fehler} Fehler" if self.fehler else ""))
            self.neu()
            return z


MINUTE = Minute()


def minuten_takt():
    while True:
        time.sleep(60 - time.time() % 60)
        z = MINUTE.zeile()
        if z:
            log(("[!] " if "Fehler" in z else "") + z)


def sperrgrund(status):
    """None = Fehler des Aufrufers (durchreichen); sonst (Grund, Sperrdauer oder None für Standard)."""
    if status == 402:
        return "kein Guthaben (402)", SPERRE_KREDIT
    if status in (401, 403):
        return f"Schlüssel abgelehnt ({status})", SPERRE_KREDIT
    if status == 429:
        return "gedrosselt (429)", SPERRE_429
    if status >= 500:
        return f"Serverfehler ({status})", None
    return None


def selbst_antwort(body, text):
    return json.dumps({
        "id": "ki-weiche-" + uuid.uuid4().hex[:16], "object": "chat.completion", "created": int(time.time()),
        "model": body.get("model", "ki-weiche"),
        "choices": [{"index": 0, "message": {"role": "assistant", "content": text}, "finish_reason": "stop"}],
        "usage": {"prompt_tokens": 0, "completion_tokens": 0, "total_tokens": 0},
    }, ensure_ascii=False).encode()


def inhalt_der_antwort(roh):
    try:
        j = json.loads(roh)
        c = j["choices"][0]["message"]["content"]
        return c if isinstance(c, str) else ""
    except (ValueError, KeyError, IndexError, TypeError):
        return ""


# ------------------------------------------------------------------ Kostengrenze (SW-2)
class Kosten:
    """Upstream-Kosten des Tages (OpenRouter usage.cost, US-$), überlebt Neustarts in DATEN/kosten/JJJJ-MM-TT.txt.
    Ist die Tagesgrenze erreicht, gilt der Upstream bis Mitternacht als gesperrt: die Weiche antwortet selbst
    (wie bei fehlendem Guthaben), Bild- und Hintergrund-Aufrufe werden abgelehnt."""

    def __init__(self):
        self.lock = threading.Lock()
        self.tag, self.summe = "", 0.0

    def _datei(self, tag):
        return os.path.join(DATEN, "kosten", tag + ".txt")

    def _laden(self):
        tag = datetime.date.today().isoformat()
        if tag != self.tag:
            self.tag, self.summe = tag, 0.0
            try:
                self.summe = float(open(self._datei(tag)).read().strip() or 0)
            except (OSError, ValueError):
                pass

    def erreicht(self):
        if TAGESGRENZE <= 0:
            return False
        with self.lock:
            self._laden()
            return self.summe >= TAGESGRENZE

    def buchen(self, betrag):
        if TAGESGRENZE <= 0 or betrag <= 0:
            return
        with self.lock:
            self._laden()
            vorher = self.summe
            self.summe += betrag
            try:
                os.makedirs(os.path.join(DATEN, "kosten"), exist_ok=True)
                with open(self._datei(self.tag), "w") as f:
                    f.write(f"{self.summe:.6f}")
            except OSError:
                pass
            if vorher < TAGESGRENZE <= self.summe:
                log(f"[!] KI-Tagesgrenze erreicht: {self.summe:.2f} von {TAGESGRENZE:.2f} US-$ – bis Mitternacht ohne Upstream")


KOSTEN = Kosten()


# ------------------------------------------------------------------ HTTP
class Weiche(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    server_version = "ki-weiche/1"

    def log_message(self, *a):  # kein Zugriffslog (enthält nichts Nützliches, aber Pfade)
        pass

    def senden(self, status, roh, typ="application/json", quelle=""):
        mess = getattr(self, "_mess", None)
        if mess is not None:
            self._mess = None
            ein = aus = 0
            modell = mess["modell"]
            if quelle == "upstream" and status == 200:
                try:
                    j = json.loads(roh)
                    u = j.get("usage") or {}
                    ein, aus = int(u.get("prompt_tokens") or 0), int(u.get("completion_tokens") or 0)
                    modell = j.get("model") or modell
                except (ValueError, TypeError, AttributeError):
                    pass
            e = {"ts": int(time.time()), "art": mess["art"], "titel": mess["titel"], "modell": modell,
                 "ein": ein, "aus": aus, "ms": int((time.time() - mess["t0"]) * 1000), "status": status,
                 "weg": quelle, "hg": mess["hg"]}
            LAST.notieren(e)
            MINUTE.notieren(e)
            if status >= 400 and quelle != "fehler":   # eigene Absagen zählt die Minutenzeile
                log(f"[!] {mess['titel'] or mess['art']}: Status {status} über {quelle or '?'} nach {e['ms']} ms")
        self.send_response(status)
        self.send_header("Content-Type", typ)
        self.send_header("Content-Length", str(len(roh)))
        if quelle:
            self.send_header("X-KI-Weiche", quelle)
        self.end_headers()
        self.wfile.write(roh)

    def fehler(self, status, text):
        self.senden(status, json.dumps({"error": {"message": text, "code": status}}, ensure_ascii=False).encode(),
                    quelle="fehler")

    def do_GET(self):
        if self.path.rstrip("/") in ("/status", "/v1/status"):
            b = ZUSTAND.bericht()
            b["pool"] = POOL.groesse()
            b["last"] = LAST.bericht()
            return self.senden(200, json.dumps(b, ensure_ascii=False, indent=1).encode(), quelle="status")
        self.weiterleiten(None)

    def do_POST(self):
        n = int(self.headers.get("Content-Length") or 0)
        roh = self.rfile.read(n) if n else b""
        self.weiterleiten(roh)

    def weiterleiten(self, roh):
        koepfe = {k.lower(): v for k, v in self.headers.items()}
        ist_chat = self.path.rstrip("/").endswith("/chat/completions") and roh is not None
        body, art, m = {}, "sonst", {}
        if ist_chat:
            try:
                body = json.loads(roh or b"{}")
            except ValueError:
                body = {}
            text = text_der_anfrage(body)
            art = art_der_anfrage(text, koepfe)
            if art in SELBST:
                m = merkmale(art, text)

        # Bildaufrufe (24.11.2026): eigenes, langes Zeitlimit; ihr Scheitern sperrt OpenRouter nicht für den Bot-Chat,
        # und selbst antworten kann die Weiche darauf nicht (kein Bild) – also immer durchreichen
        bild = ist_chat and isinstance(body, dict) and "image" in (body.get("modalities") or [])
        # Hintergrund-Aufrufe (27.11.2026, SW-77): Spieler hinter den Bots (Karten, Besinnung, Zeitung lesen) warten gern länger;
        # wie Bilder: eigenes Zeitlimit, immer durchreichen, ihr Scheitern sperrt den Upstream NICHT für den Bot-Chat
        hintergrund = koepfe.get("x-sw-hintergrund") == "1"
        lang = bild or hintergrund
        if ist_chat:
            self._mess = {"t0": time.time(), "art": "bild" if bild else art, "titel": koepfe.get("x-title", "").encode("latin-1", "replace").decode("utf-8", "replace")[:60],
                          "modell": body.get("model", "") if isinstance(body, dict) else "", "hg": hintergrund}
        if not lang and (MODUS == "lokal" or (MODUS == "auto" and ZUSTAND.gesperrt())):
            return self.notfall(art, body, m, ZUSTAND.grund or "Modus lokal")
        if ist_chat and KOSTEN.erreicht():
            if lang:
                return self.fehler(503, "KI-Tagesgrenze erreicht")
            return self.notfall(art, body, m, "Tagesgrenze erreicht")
        if ist_chat and TAGESGRENZE > 0 and isinstance(body, dict) and "usage" not in body:
            body["usage"] = {"include": True}   # OpenRouter: Kosten in der Antwort (usage.cost)
            roh = json.dumps(body).encode()

        ziel = UPSTREAM + re.sub(r"^/v1(?=/|$)", "", self.path)
        anfrage = urllib.request.Request(ziel, data=roh, method=self.command,
                                         headers={k: v for k, v in self.headers.items() if k.lower() in WEITERGEREICHTE_KOEPFE})
        try:
            with urllib.request.urlopen(anfrage, timeout=TIMEOUT_BILD if bild else (TIMEOUT_HINTERGRUND if hintergrund else TIMEOUT)) as r:
                antwort, status, typ = r.read(), r.status, r.headers.get("Content-Type", "application/json")
        except urllib.error.HTTPError as e:
            antwort, status, typ = e.read(), e.code, e.headers.get("Content-Type", "application/json")
            grund = sperrgrund(status)
            if grund and MODUS == "auto" and not lang:
                ZUSTAND.sperren(*grund)
                return self.notfall(art, body, m, grund[0])
            ZUSTAND.zaehlen("upstream:" + str(status))
            return self.senden(status, antwort, typ, "upstream")
        except Exception as e:  # Netz, DNS, Zeitüberschreitung, abgebrochene Verbindung
            if lang:
                log(f"[!] {'Bildaufruf' if bild else 'Hintergrund-Aufruf'} gescheitert: {type(e).__name__}")
                return self.fehler(502, f"Upstream nicht erreichbar: {type(e).__name__}")
            if MODUS == "auto":
                ZUSTAND.sperren(f"nicht erreichbar ({type(e).__name__})")
                return self.notfall(art, body, m, "nicht erreichbar")
            return self.fehler(502, f"Upstream nicht erreichbar: {type(e).__name__}")

        ZUSTAND.ok()
        ZUSTAND.zaehlen("upstream:" + art)
        if TAGESGRENZE > 0 and status == 200:
            try:
                KOSTEN.buchen(float((json.loads(antwort).get("usage") or {}).get("cost") or 0))
            except (ValueError, TypeError, AttributeError):
                pass
        if art in LERNEN and status == 200:
            satz = inhalt_der_antwort(antwort)
            if satz:
                POOL.merken(art, m, satz)
        self.senden(status, antwort, typ, "upstream")

    def notfall(self, art, body, m, grund):
        if art not in SELBST or MODUS == "durchreichen":
            ZUSTAND.zaehlen("abgelehnt:" + art)
            return self.fehler(503, f"KI vorübergehend nicht verfügbar ({grund})")
        if art == "stimmung":
            text, quelle = "NEUTRAL", "regel"
        elif art in ("antwort", "begleiter"):
            text, quelle = random.choice(NOTFALL[art]), "notfall"
        else:
            text, quelle = POOL.ziehen(art, m)
        ZUSTAND.zaehlen(f"selbst:{art}:{quelle}")
        self.senden(200, selbst_antwort(body, text), quelle="selbst-" + quelle)


class Server(socketserver.ThreadingMixIn, http.server.HTTPServer):
    daemon_threads = True
    allow_reuse_address = True


def main():
    POOL.laden()
    log(f"KI-Weiche auf :{PORT} → {UPSTREAM} (Modus {MODUS}), {POOL.geladen} Beispiele geladen aus {DATEN}")
    threading.Thread(target=minuten_takt, daemon=True).start()
    Server(("0.0.0.0", PORT), Weiche).serve_forever()


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        sys.exit(0)
