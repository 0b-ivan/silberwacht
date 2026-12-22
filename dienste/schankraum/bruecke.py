#!/usr/bin/env python3
"""Schankraum (SW-704, Stufe C5a; C5b SW-745): Brücke zwischen Spiel (Redis-Bus) und Chat – Gildenchat, Weltkanal,
Flüstern (Direktnachricht ↔ .sr) und Anwesenheit (Chat-Status „Im Spiel“).

Vertrag: docs/schankraum-bruecke.md. Die Welt spricht nie direkt mit dem Chat, nur über sw-redis:
  sw:schankraum:aus   Welt → Brücke (JSON je Zeile, LPOP bis 50 je Sekunde)  → Nachricht im Chat (Masquerade)
  sw:schankraum:ein   Brücke → Welt  (Tab-getrennt, RPUSH + LTRIM -500 -1)   ← neue Chat-Nachrichten (alle 2 s abgefragt)

Aufrufe:
  python3 -u dienste/schankraum/bruecke.py            Dauerlauf (Dienst schankraum-bruecke in compose.schankraum.yaml)
  python3 dienste/schankraum/bruecke.py --probe       einmal prüfen (Redis, Chat-Zugang, Kanäle, Verlauf) und Ergebnis drucken, schreibt nichts
  Besser im Dienst-Container: docker exec -i stg-schankraum-bruecke python3 /werk/dienste/schankraum/bruecke.py --probe

Verlaufsstrom (unabhängig vom Spiegel): sw:schankraum:verlauf (Redis-Stream, XADD MAXLEN ~ 5000) mit allen neuen Nachrichten
aller Text-Kanäle der Haupthalle für die Website (Hüter-KIs C6, Bildprüfung C9); Felder siehe docs/schankraum-bruecke.md.
Schalter "verlauf": true in einstellungen.json (Vorgabe false, weil KI-Kosten), "verlauf_ohne": [Kanal-ID, Kanalname oder Kategorietitel, …]
(Vorgabe ["Spielleitung"]). Abfrage alle 3 s reihum; Kanäle, die der Spiegel ohnehin abfragt, teilen sich die Antwort.

Umgebung: SW_REDIS_HOST (Vorgabe redis), SW_REDIS_PORT (6379), SW_SCHANKRAUM_TOR (Tor-Schlüssel, wie der Abgleich),
SW_WEBSITE_OEFFENTLICH (öffentliche Basis-URL der Website für das Rassenbild; leer = Masquerade ohne Bild).

Dateien in daten/schankraum/:
  einstellungen.json   "verlauf": true schaltet den Verlaufsstrom ein (auch ohne "bruecke");
                       "bruecke": Vorgabe true (Spielchat ⇄ Schankraum); false schaltet aus (dann alle 10 s erneut prüfen, nichts tun);
                       "kanaele": {"Welt": {"0": "Allianz", "1": "Horde"}} Spielkanal → Chat-Kanalname je Fraktion;
                       "bruecke_fluestern": true  Direktnachrichten an Spieler im Spiel → Flüstern; .sr <Name> <Text> → Direktnachricht
                       "bruecke_anwesenheit": true Chat-Status „⚔ Im Spiel: <Charakter> (<Stufe>)“ (beide über die Sitzung des Spielers)
                       "bruecke_befehle": true     /wer, /status, /bug, /hilfe in allen Kanälen → gelöscht, Antwort als DM (SW-746)
                       "bruecke_spielersitzung": true = unter dem Konto des Spielers senden (Vorgabe false: Systemnutzer
                       mit Masquerade; Spieler-Weg ungeprüft – Anmeldung setzt Rollen neu, und Spielerrollen brauchten das Recht Masquerade)
  zustand.json         Abgleich liefert gilden[{id,name,echte,sprache,kanal}], halle.id, gesperrt_ids
  bruecke.json         gemerkte Sitzungs-Token der Spieler (geheim, nie ausgeben)
  bruecke-zustand.json Stand der Brücke (Zähler, Fehler, letzte Nachrichten-IDs) für die Verwaltung

Spieler-Sitzung: Der Anmelde-Weg gleicht Haupthallen-Rollen bei JEDER Anmeldung an die Köpfe ab (Backend-Patch 0002/0004).
Darum schickt die Brücke Name, Rolle, Fraktion und Gilden so, wie sie der Spieler im Chat schon hat (Ist-Zustand aus
Mitglied und Halle), und die Sitzung wird gemerkt – sonst würde eine Anmeldung ohne Köpfe dem Spieler seine Rollen nehmen.
Schlägt das Ermitteln fehl, sendet die Brücke als Systemnutzer.
"""
import collections
import datetime
import json
import os
import re
import socket
import sys
import time
import traceback
import urllib.parse
import uuid

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import grundgeruest as G  # noqa: E402  (Api, anfrage, mit_tor, systemsitzung, lesen, schreiben, Pfade)

REDIS_HOST = os.environ.get("SW_REDIS_HOST", "redis")
REDIS_PORT = int(os.environ.get("SW_REDIS_PORT", "6379"))
OEFFENTLICH = os.environ.get("SW_WEBSITE_OEFFENTLICH", "").rstrip("/")
SCHLUESSEL_AUS = "sw:schankraum:aus"
SCHLUESSEL_EIN = "sw:schankraum:ein"
SCHLUESSEL_VERLAUF = "sw:schankraum:verlauf"
CAIN_RE = re.compile(r"cain", re.I)   # SW-767: Nachricht nennt Cain → Website anstoßen (sie prüft selbst, ob er gemeint ist)
VERLAUF_MAXLEN = 5000       # Einträge (ungefähr, MAXLEN ~)
VERLAUF_TAKT = 3.0          # s: ein Durchgang über alle Verlaufskanäle
VERLAUF_OHNE = ["Spielleitung"]   # Vorgabe für "verlauf_ohne" (Kanal-ID, Kanalname oder Kategorietitel)
ABRUF_TTL = 2.5             # s: eine Kanalantwort darf Spiegel und Verlauf gemeinsam dienen
ULID_ZEICHEN = "0123456789ABCDEFGHJKMNPQRSTVWXYZ"
BRUECKE_DATEI = G.ORDNER / "bruecke.json"           # Sitzungs-Token der Spieler (geheim)
STAND_DATEI = G.ORDNER / "bruecke-zustand.json"
AUS_JE_LAUF = 50            # Einträge je LPOP
AUS_TAKT = 1.0              # s: Spiel → Chat
EIN_TAKT = 2.0              # s: Chat → Spiel
AUS_PAUSE = 10.0            # s: Prüfung des Schalters, solange aus
NUTZER_ABSTAND = 2.0        # s: höchstens 1 Nachricht je Chat-Nutzer in Richtung Spiel
TEXT_BYTES = 240            # Bytes (UTF-8) je Text in Richtung Spiel
STUMM_S = 30                # s: Stummschaltung (.mute) je Chat-Nutzer gemerkt
CACHE_S = 600               # s: Zuordnungen (Konto → Website-ID → Chat-Nutzer)
VORGABE = {"bruecke": True, "verlauf": True}   # ab Werk an (User 17.12.: Bot-Spieler antworten, Hüter-KIs); false in einstellungen.json schaltet ab
KANAL_NEU_S = 300           # s: Kanalnamen erneut suchen, wenn einer fehlt
REDIS_PAUSE = 5.0           # s: Wiederverbinden
LEERE_ID = "0" * 26         # ULID vor allem anderen (leerer Kanal)
# C5b (SW-745): Flüstern und Anwesenheit, Schalter "bruecke_fluestern" / "bruecke_anwesenheit" in einstellungen.json
STATUS_VOR = "⚔ Im Spiel: "  # Chat-Status, solange ein Charakter des Kontos im Spiel ist
ANWESEND_S = 150            # s: ohne Meldung (Welt schickt alle 60 s die Liste) gilt das Konto als abgemeldet
DM_TAKT = 2.0               # s: Direktnachrichten der Spieler im Spiel abfragen
FLUESTER_ABSTAND = 2.0      # s: höchstens ein .sr je Spielkonto
# SW-746: Befehle im Chat, Schalter "bruecke_befehle"; Antwort vom CMS (sw/v1/schankraum-befehl) als Direktnachricht
BEFEHLE = {"wer", "status", "bug", "hilfe"}
# SW-759 Gebietskanäle: Strom je Fraktion und Gebiet fürs Chatfenster (CMS liest), Handel aller Städte in einem Strom
SCHLUESSEL_GEBIET = "sw:schankraum:gebiet:{fr}:{ort}"     # ort = Zonen-ID oder "handel"
GEBIET_MAXLEN = 150
GEBIET_TTL = 86400
GEBIET_RAEUME = {"handel": "Handel"}   # Vorgabe für "gebiete_raeume"; „Allgemein – <Gebiet>“ hat eigene Kanäle (zustand.json "gebiete")
GEBIET_BOTS_JE_MIN = 6      # Vorgabe "gebiete_bots_je_min": Bot-Zeilen je Raum und Minute in den Chat (Spieler immer)
# SW-758 Flüstern an Bots: Antworten je Website-Konto (CMS liest), Zuordnung Hauptcharakter → Website-ID legt das CMS an
SCHLUESSEL_BF = "sw:schankraum:bf:{wp}"
SCHLUESSEL_BF_ZIEL = "sw:schankraum:bfziel:{guid}"
BF_MAX = 60
BEFEHL_TAKT = 3.0           # s: alle Textkanäle der Haupthalle + Direktnachrichten an „Silberwacht“ abfragen
BEFEHL_ABSTAND = 2.0        # s: höchstens ein Befehl je Chat-Nutzer


def befehl_aus(text) -> tuple:
    """„/wer“, „/bug Text“ … → ("wer", ""), ("bug", "Text"); sonst ("", "")."""
    t = (text or "").strip()
    if not t.startswith("/"):
        return "", ""
    kopf, _, rest = t[1:].partition(" ")
    kopf = kopf.lower()
    return (kopf, rest.strip()) if kopf in BEFEHLE else ("", "")
RASSEN = {1: "human", 2: "orc", 3: "dwarf", 4: "nightelf", 5: "scourge", 6: "tauren", 7: "gnome", 8: "troll",
          10: "bloodelf", 11: "draenei"}     # wie sw/v1/schankraum-bild in features/schankraum.php


# ------------------------------------------------------------------------------------------------ Textwandler
def spiel_zu_chat(text: str) -> str:
    """WoW-Text → Chat: Gegenstandslinks werden `[Name]`, Farbcodes und Linkreste verschwinden, `||` wird `|`."""
    t = str(text).replace("||", "\x00")
    t = re.sub(r"\|H[^|]*\|h(.*?)\|h", r"\1", t)                 # |Hitem:…|h[Name]|h → [Name]
    t = re.sub(r"\|T[^|]*\|t", "", t)                           # Texturen
    t = re.sub(r"\|c[0-9a-fA-F]{8}", "", t)                     # Farbe an
    t = t.replace("|r", "").replace("|n", " ").replace("|h", "")
    t = re.sub(r"\|[A-Za-z]", "", t)                            # übrige Steuercodes
    t = t.replace("\x00", "|")
    t = re.sub(r"[\x00-\x08\x0b-\x1f\x7f]", "", t)
    t = t.replace("<@", "<​@")                              # keine Erwähnungen aus dem Spiel heraus auslösen
    return t.strip()[:2000]


def _kuerzen(text: str, grenze: int) -> str:
    """Auf höchstens `grenze` UTF-8-Bytes kürzen (an Zeichengrenze, `|` zählt doppelt wegen der Verdopplung), „...“ dran."""
    def laenge(s):
        return len(s.encode()) + s.count("|")
    if laenge(text) <= grenze:
        return text
    aus, n = "", 0
    for z in text:
        k = len(z.encode()) + (1 if z == "|" else 0)
        if n + k > grenze - 3:
            break
        aus, n = aus + z, n + k
    return aus.rstrip() + "..."


# SW-736: Die Spielschrift kennt keine Emoji-Zeichen. Bekannte Emojis (Kürzel oder Unicode) werden zu Text-Smileys,
# unbekannte Kürzel bleiben als „:name:“ lesbar stehen, unbekannte Unicode-Bildzeichen fallen weg (zeigte das Spiel leer).
EMOJI_TEXT = {
    ":)": ("smile", "slight_smile", "smiley", "blush", "relaxed", "\U0001F642", "\U0001F603", "\U0001F60A", "\u263A"),
    ":D": ("grin", "grinning", "smile_cat", "\U0001F600", "\U0001F601", "\U0001F604", "\U0001F604"),
    "XD": ("laughing", "satisfied", "joy", "rofl", "rolling_on_the_floor_laughing", "sweat_smile",
           "\U0001F606", "\U0001F602", "\U0001F923", "\U0001F605"),
    ";)": ("wink", "\U0001F609"),
    ":P": ("stuck_out_tongue", "stuck_out_tongue_winking_eye", "yum", "\U0001F61B", "\U0001F61C", "\U0001F60B"),
    ":(": ("frowning", "slight_frown", "slightly_frowning_face", "disappointed", "pensive", "worried",
           "\U0001F641", "\U0001F61E", "\U0001F614", "\U0001F61F", "\u2639"),
    ":'(": ("cry", "sob", "\U0001F622", "\U0001F62D"),
    ":O": ("open_mouth", "astonished", "scream", "\U0001F62E", "\U0001F632", "\U0001F631"),
    ">:(": ("angry", "rage", "\U0001F620", "\U0001F621"),
    "B)": ("sunglasses", "\U0001F60E"),
    ":|": ("neutral_face", "expressionless", "\U0001F610", "\U0001F611"),
    ":/": ("confused", "thinking", "\U0001F615", "\U0001F914"),
    "<3": ("heart", "red_heart", "hearts", "heart_eyes", "\u2764", "\U0001F60D", "\U0001F495", "\U0001F496"),
    "</3": ("broken_heart", "\U0001F494"),
    "(y)": ("thumbsup", "+1", "thumbs_up", "\U0001F44D"),
    "(n)": ("thumbsdown", "-1", "thumbs_down", "\U0001F44E"),
    "*klatscht*": ("clap", "\U0001F44F"),
    "*winkt*": ("wave", "\U0001F44B"),
    "*Feuer*": ("fire", "\U0001F525"),
    "*Prost*": ("beer", "beers", "clinking_glasses", "\U0001F37A", "\U0001F37B", "\U0001F942"),
    "(ok)": ("ok_hand", "\U0001F44C"),
    "*Zzz*": ("sleeping", "zzz", "\U0001F634", "\U0001F4A4"),
}
_EMOJI_KURZ = {k: smiley for smiley, namen in EMOJI_TEXT.items() for k in namen if len(k) > 1}
_EMOJI_UNI = {k: smiley for smiley, namen in EMOJI_TEXT.items() for k in namen if len(k) == 1}
# Bildzeichen-Bereiche (Emoji, Symbole, Flaggen, Varianten-/Hautfarben-Wähler, Verbinder)
_EMOJI_REST = re.compile("[\U0001F000-\U0001FAFF\u2600-\u27BF\u2B00-\u2BFF\uFE0E\uFE0F\u200D\U0001F3FB-\U0001F3FF]")


# SW-821: eigene Emojis der Halle (ID → Name, z. B. „krieger“), von der Brücke alle 10 min aufgefrischt
EIGENE_EMOJIS: dict = {}


# SW-828: Namen der Halle-Emojis, die im Spiel anders heißen sollen (Umlaute, Rufe)
EMOJI_IM_SPIEL = {"jaeger": "Jäger", "wuerfel": "Würfel", "maeh": "Mäh!", "mrgl": "Mrrgl!", "ding": "Ding!", "hs": "Ruhestein",
                  "wipe": "Wipe", "zap": "Zap!", "arthas": "Arthas"}


def eigenes_emoji(eid: str) -> str:
    """`:ID:` eines Emojis der Halle → „(Krieger)“ im Spiel; unbekannte fallen weg."""
    n = EIGENE_EMOJIS.get(eid)
    return f" ({EMOJI_IM_SPIEL.get(n) or n.capitalize()}) " if n else ""


def emojis_zu_text(t: str) -> str:
    """`:smile:`/😀 → „:)“, unbekanntes `:name:` bleibt, unbekannte Bildzeichen fallen weg."""
    t = re.sub(r":([A-Za-z0-9_+-]{2,}):", lambda m: f" {_EMOJI_KURZ[m.group(1).lower()]} "
               if m.group(1).lower() in _EMOJI_KURZ else m.group(0), t)
    t = "".join(f" {_EMOJI_UNI[z]} " if z in _EMOJI_UNI else z for z in t)   # Leerzeichen räumt chat_zu_spiel auf
    return _EMOJI_REST.sub("", t)


def chat_zu_spiel(text: str, namen=None, anhaenge=None, grenze: int = TEXT_BYTES) -> str:
    """Chat-Text → Spiel: Markdown grob entfernen, Erwähnungen/Emojis/Anhänge wandeln, einzeilig, `|` → `||`, kürzen."""
    namen = namen or {}
    t = str(text or "")
    t = re.sub(r"```[A-Za-z0-9_+-]*\n?(.*?)```", r"\1", t, flags=re.S)
    t = re.sub(r"`([^`]*)`", r"\1", t)
    t = re.sub(r"<@([0-9A-Za-z]{26})>", lambda m: "@" + namen.get(m.group(1), "Jemand"), t)
    t = re.sub(r"<#[0-9A-Za-z]{26}>", "#Kanal", t)
    t = re.sub(r"<%[0-9A-Za-z]{26}>", "", t)
    t = re.sub(r"!\[[^\]]*\]\([^)]*\)", "[Bild]", t)
    t = re.sub(r"\[([^\]]+)\]\((?:https?://)[^)\s]*\)", r"\1", t)  # [Text](URL) → Text
    t = re.sub(r":([0-9A-Z]{26}):", lambda m: eigenes_emoji(m.group(1)), t)   # eigene Emojis des Chats (ID), SW-821
    t = re.sub(r"\*\*(.+?)\*\*|__(.+?)__", lambda m: m.group(1) or m.group(2), t, flags=re.S)
    t = re.sub(r"(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])", r"\1", t, flags=re.S)
    t = re.sub(r"(?<![\w_])_(?!\s)(.+?)(?<!\s)_(?![\w_])", r"\1", t, flags=re.S)
    t = re.sub(r"~~(.+?)~~|!!(.+?)!!", lambda m: m.group(1) or m.group(2), t, flags=re.S)
    t = re.sub(r"^\s{0,3}(?:#{1,6}\s+|>\s?)", "", t, flags=re.M)  # Überschrift, Zitat
    t = emojis_zu_text(t)                                      # nach dem Markdown: „*winkt*“ soll bleiben
    for a in anhaenge or []:
        art = ((a.get("metadata") or {}).get("type") or "").lower()
        t += " [Bild]" if art == "image" else " [Datei]"
    t = re.sub(r"[\t\r\n\x0b\x0c]+", " ", t)
    t = re.sub(r"[\x00-\x1f\x7f]", "", t)
    t = re.sub(r" {2,}", " ", t).strip()
    return _kuerzen(t, grenze).replace("|", "||")


def anzeige_name(name: str) -> str:
    """Name im Bus: einzeilig, ohne Tab, `|` doppelt, höchstens 32 Zeichen."""
    return re.sub(r"[\t\r\n\x00-\x1f\x7f]+", " ", str(name or "")).strip()[:32].replace("|", "||") or "Jemand"


# ------------------------------------------------------------------------------------------------ Verlauf (Feldaufbereitung)
def ulid_ms(ulid: str) -> int:
    """Zeitstempel (ms seit 1970) aus den ersten 10 Zeichen einer ULID; 0, wenn ungültig."""
    n = 0
    for z in str(ulid or "")[:10].upper():
        i = ULID_ZEICHEN.find(z)
        if i < 0:
            return 0
        n = n * 32 + i
    return n


def verlauf_felder(m: dict, kanal: str, kanalname: str, kategorie: str, autor_name: str, bot: bool, wp) -> list:
    """Feldliste (Name, Wert; alles Zeichenketten) für XADD sw:schankraum:verlauf aus einer Stoat-Nachricht."""
    anhaenge = []
    for a in m.get("attachments") or []:
        md = a.get("metadata") or {}
        anhaenge.append({"id": a.get("_id", ""), "tag": a.get("tag", ""), "filename": a.get("filename", ""),
                         "content_type": a.get("content_type", ""), "size": a.get("size", 0),
                         "breite": md.get("width"), "hoehe": md.get("height"), "typ": md.get("type", "")})
    return [("kanal", kanal), ("kanalname", kanalname or ""), ("kategorie", kategorie or ""),
            ("nachricht", m.get("_id", "")), ("autor", m.get("author", "") or ""), ("autor_name", autor_name or ""),
            ("bot", "1" if bot else "0"), ("wp", str(wp) if wp else ""),
            ("maske", str((m.get("masquerade") or {}).get("name") or "")),
            ("text", str(m.get("content") or "")),
            ("erwaehnt", ",".join(str(x) for x in m.get("mentions") or [])),
            ("antwort_auf", ",".join(str(x) for x in m.get("replies") or [])),
            ("anhaenge", json.dumps(anhaenge, ensure_ascii=False, separators=(",", ":"))),
            ("zeit", str(ulid_ms(m.get("_id", ""))))]


# ------------------------------------------------------------------------------------------------ Redis (RESP)
class RedisFehler(Exception):
    pass


class Redis:
    """Minimaler RESP2-Client: ein Socket, Befehle als Liste; verbindet bei Bedarf neu."""

    def __init__(self, host=REDIS_HOST, port=REDIS_PORT):
        self.host, self.port, self.sock, self.puffer = host, port, None, b""

    def schliessen(self):
        if self.sock:
            try:
                self.sock.close()
            except OSError:
                pass
        self.sock, self.puffer = None, b""

    def _zeile(self) -> bytes:
        while b"\r\n" not in self.puffer:
            teil = self.sock.recv(65536)
            if not teil:
                raise RedisFehler("Verbindung geschlossen")
            self.puffer += teil
        zeile, self.puffer = self.puffer.split(b"\r\n", 1)
        return zeile

    def _bytes(self, n: int) -> bytes:
        while len(self.puffer) < n + 2:
            teil = self.sock.recv(65536)
            if not teil:
                raise RedisFehler("Verbindung geschlossen")
            self.puffer += teil
        daten, self.puffer = self.puffer[:n], self.puffer[n + 2:]
        return daten

    def _lesen(self):
        z = self._zeile()
        art, rest = z[:1], z[1:]
        if art == b"+":
            return rest.decode()
        if art == b"-":
            raise RedisFehler(rest.decode())
        if art == b":":
            return int(rest)
        if art == b"$":
            n = int(rest)
            return None if n < 0 else self._bytes(n).decode("utf-8", "replace")
        if art == b"*":
            n = int(rest)
            return None if n < 0 else [self._lesen() for _ in range(n)]
        raise RedisFehler(f"unbekannte Antwort {z[:20]!r}")

    def __call__(self, *args):
        daten = f"*{len(args)}\r\n".encode()
        for a in args:
            b = a if isinstance(a, bytes) else str(a).encode()
            daten += f"${len(b)}\r\n".encode() + b + b"\r\n"
        try:
            if not self.sock:
                self.sock = socket.create_connection((self.host, self.port), timeout=5)
                self.sock.settimeout(10)
                self.puffer = b""
            self.sock.sendall(daten)
            return self._lesen()
        except RedisFehler:
            raise
        except (OSError, ValueError) as e:
            self.schliessen()
            raise RedisFehler(f"{type(e).__name__}: {e}")


# ------------------------------------------------------------------------------------------------ Brücke
def jetzt() -> str:
    return datetime.datetime.now().astimezone().isoformat(timespec="seconds")


def log(text: str):
    print(f"{datetime.datetime.now():%H:%M:%S} {text}", flush=True)


class Bruecke:
    def __init__(self):
        self.redis = Redis()
        self.api = None                         # Systemsitzung
        self.system_id = ""
        self.letzte = {}                        # Chat-Kanal-ID → letzte gesehene Nachrichten-ID
        self.eigene = collections.deque(maxlen=1000)   # IDs eigener Spiegelungen
        self.nutzer = {}                        # Chat-Nutzer-ID → (Zeit, Anzeigename, bot)
        self.konten = {}                        # Spielkonto → (Zeit, Website-ID oder 0)
        self.chat_von_wp = {}                   # Website-ID → (Zeit, Chat-Nutzer-ID oder "")
        self.kanal_ids = {}                     # (Spielkanal-Name klein, Fraktion) → Chat-Kanal-ID
        self.kanal_gesucht = 0.0
        self.abrufe = {}                        # (Kanal-ID, after) → (Zeit, Liste): gemeinsame Antwort für Spiegel und Verlauf
        self.verlauf_kanaele = {}               # Kanal-ID → (Kanalname, Kategorietitel)
        self.verlauf_gesucht = 0.0
        self.verlauf_letzte = dict(G.lesen(STAND_DATEI, {}).get("verlauf_letzte") or {})   # getrennt vom Spiegel-Stand
        self.stumm_bis = {}                     # Chat-Nutzer-ID → (Zeit der Abfrage, stumm?)
        self.wp_von_chat = {}                   # Chat-Nutzer-ID → (Zeit, Website-ID oder 0)
        self.mit_figur = {}                     # SW-813: Chat-Nutzer-ID → (Zeit, hat Charakter = Fraktionsrolle)
        self.fraktion_rollen = (0.0, set())     # SW-813: IDs der Rollen Allianz/Horde, 10 min gemerkt
        self.zuletzt_von = {}                   # Chat-Nutzer-ID → Zeit der letzten Weitergabe
        self.sitzungen = G.lesen(BRUECKE_DATEI, {}).get("sitzungen", {})
        stand = G.lesen(STAND_DATEI, {})
        # C5b: Konten im Spiel (aus dem letzten Lauf übernommen, verfallen ohne neue Meldung nach ANWESEND_S → Status gelöst)
        self.im_spiel = {int(k): dict(v, zeit=time.time()) for k, v in (stand.get("im_spiel") or {}).items()}
        self.status_vorher = dict(stand.get("status_vorher") or {})   # Website-ID → eigener Status vor „Im Spiel“
        self.dm_letzte = {}                     # Direktnachrichten-Kanal → letzte gesehene ID
        self.namen, self.namen_zeit = {}, 0.0
        self.fluester_zeit = {}                 # Spielkonto → Zeit des letzten .sr
        self.befehl_kanaele, self.befehl_gesucht = {}, 0.0
        self.befehl_letzte = {}                 # Kanal-ID → letzte gesehene ID (Befehlsschleife)
        self.befehl_zeit = {}                   # Chat-Nutzer → Zeit des letzten Befehls
        self.befehle_seit_ms = int(time.time() * 1000)
        self.zaehler = collections.Counter()
        self.fehler, self.fehler_zeit = "", ""
        self.stand_zeit = 0.0
        self.letzter_lauf = 0.0
        self.gebiet_raeume, self.gebiet_gesucht = {}, 0.0     # Kanalart → Chat-Kanal-ID (Haupthalle)
        self.gebiet_takt = {}                   # Chat-Kanal-ID → Zeiten der letzten Bot-Zeilen im Chat (Drossel)

    # ---- Chat-Zugang
    def system(self, methode, pfad, daten=None):
        """Chat-API mit der Systemsitzung; bei 401 einmal neu anmelden."""
        for versuch in (0, 1):
            if self.api is None:
                self.api = G.Api(G.systemsitzung())
            try:
                return self.api(methode, pfad, daten)
            except G.Fehler as e:
                if "HTTP 401" in str(e) and versuch == 0:
                    self.api = None
                    continue
                raise

    def system_nutzer(self) -> str:
        if not self.system_id:
            self.system_id = (self.system("GET", "/users/@me") or {}).get("_id", "")
        return self.system_id

    def halle_id(self) -> str:
        z = G.lesen(G.ZUSTAND, {})
        return (z.get("halle") or {}).get("id") or G.haupthalle_id()

    def einstellungen(self) -> dict:
        return {**VORGABE, **G.lesen(G.EINSTELLUNGEN, {})}   # einstellungen.json geht vor die Vorgabe

    def nutzer_info(self, uid: str):
        """(Anzeigename, Bot?) eines Chat-Nutzers, 10 min gemerkt."""
        z = self.nutzer.get(uid)
        if z and time.time() - z[0] < CACHE_S:
            return z[1], z[2]
        try:
            u = self.system("GET", f"/users/{uid}") or {}
            name, bot = u.get("display_name") or u.get("username") or "Jemand", bool(u.get("bot"))
        except G.Fehler:
            name, bot = (z[1], z[2]) if z else ("Jemand", False)
        self.nutzer[uid] = (time.time(), name, bot)
        return name, bot

    # ---- Kanäle
    def kanaele_suchen(self, mit_meldung=False):
        """Spielkanal → Chat-Kanal-ID über den Namen in der Haupthalle (Textkanäle, ohne Gildenkanäle)."""
        hid = self.halle_id()
        karte = (self.einstellungen().get("kanaele") or {"Welt": {"0": "Allianz", "1": "Horde"}})
        gilden_kanaele = {g.get("kanal") for g in G.lesen(G.ZUSTAND, {}).get("gilden", [])}
        namen = {n for fr in karte.values() for n in fr.values()}
        gefunden = {}
        if hid:
            halle = self.system("GET", f"/servers/{hid}")
            for cid in halle.get("channels") or []:
                if cid in gilden_kanaele:
                    continue
                k = self.system("GET", f"/channels/{cid}")
                if "voice" in k or k.get("channel_type") == "VoiceChannel" or k.get("name") not in namen:
                    continue
                gefunden.setdefault(k["name"], cid)
        neu = {}
        for kanal, je in karte.items():
            for fr, cname in je.items():
                if cname in gefunden:
                    neu[(kanal.lower(), str(fr))] = gefunden[cname]
        self.kanal_ids, self.kanal_gesucht = neu, time.time()
        return neu

    def gilden_kanal(self, gilde_id) -> str:
        for g in G.lesen(G.ZUSTAND, {}).get("gilden", []):
            if str(g.get("id")) == str(gilde_id):
                return g.get("kanal") or ""
        return ""

    def ziel_kanal(self, e: dict) -> str:
        if e.get("art") == "gilde":
            return self.gilden_kanal(e.get("gilde"))
        if time.time() - self.kanal_gesucht > KANAL_NEU_S and not self.kanal_ids.get((str(e.get("kanal", "")).lower(), str(e.get("fraktion")))):
            self.kanaele_suchen()
        return self.kanal_ids.get((str(e.get("kanal", "")).lower(), str(e.get("fraktion")))) or ""

    def gespiegelt(self):
        """Chat-Kanal-ID → (art, gilde, kanal, fraktion) für alle Kanäle in Richtung Spiel."""
        aus = {}
        for g in G.lesen(G.ZUSTAND, {}).get("gilden", []):
            if g.get("kanal") and g.get("id") is not None:
                aus[g["kanal"]] = ("gilde", str(g["id"]), "", "")
        for (kanal, fr), cid in self.kanal_ids.items():
            aus[cid] = ("kanal", "0", self.kanal_name(kanal), fr)
        # SW-759: was Menschen im Raum Handel schreiben, geht in „Handel – Stadt“ beider Fraktionen
        if self.einstellungen().get("bruecke_gebiete"):
            raum = self.gebiet_raum("handel")
            if raum and raum not in aus:
                aus[raum] = ("gebiet", "0", "handel", "*")
            # „Allgemein – <Gebiet>“ je Fraktion: schreiben kann dort nur, wer die Gebietsrolle hat (grundgeruest.gebiete)
            for g in G.lesen(G.ZUSTAND, {}).get("gebiete") or []:
                aus[g["kanal"]] = ("gebiet", str(g["zone"]), "allgemein", str(g["fraktion"]))
        return aus

    def kanal_name(self, klein: str) -> str:
        for kanal in (self.einstellungen().get("kanaele") or {"Welt": {}}):
            if kanal.lower() == klein:
                return kanal
        return klein

    # ---- Absender
    def hat_figur(self, uid: str) -> bool:
        """SW-813: Hat das Chat-Konto einen Charakter? Der Abgleich gibt die Rolle Allianz/Horde nur mit Hauptcharakter.
        Im Zweifel (Fehler beim Nachsehen) ja – dann bleibt es beim alten Verhalten."""
        z = self.mit_figur.get(uid)
        if z and time.time() - z[0] < CACHE_S:
            return z[1]
        hid = self.halle_id()
        if not hid:
            return True
        try:
            if time.time() - self.fraktion_rollen[0] > CACHE_S:
                rollen = (self.system("GET", f"/servers/{hid}") or {}).get("roles") or {}
                self.fraktion_rollen = (time.time(), {rid for rid, r in rollen.items() if r.get("name") in ("Allianz", "Horde")})
            m = self.system("GET", f"/servers/{hid}/members/{uid}") or {}
            ja = bool(set(m.get("roles") or []) & self.fraktion_rollen[1])
        except G.Fehler as ex:
            self.melden(f"Figur {uid[-6:]}: {str(ex)[:120]}")
            return True
        self.mit_figur[uid] = (time.time(), ja)
        return ja

    def stumm(self, uid: str) -> bool:
        """Ist das Spielkonto des Chat-Nutzers stummgeschaltet (.mute)? Dann geht nichts von ihm ins Spiel.
        Antwortet die Website nicht, gilt der letzte bekannte Stand, sonst nicht stumm."""
        z = self.stumm_bis.get(uid)
        if z and time.time() - z[0] < STUMM_S:
            return z[1]
        wp = self.website_ids_chat([uid]).get(uid, 0)
        ja = z[1] if z else False
        if wp:
            try:
                a = G.anfrage(f"{G.WEBSITE}/wp-json/sw/v1/schankraum-stumm?nutzer={int(wp)}", koepfe={"X-Sw-Schluessel": G.TOR})
                ja = int((a or {}).get("stumm", 0)) > 0
            except (G.Fehler, OSError, ValueError) as ex:
                self.melden(f"Stummschaltung {uid[-6:]}: {str(ex)[:120]}")
        self.stumm_bis[uid] = (time.time(), ja)
        return ja

    def website_id(self, konto: int) -> int:
        z = self.konten.get(konto)
        if z and time.time() - z[0] < CACHE_S:
            return z[1]
        wp = 0
        if G.DIENST:
            try:
                a = G.anfrage(f"{G.WEBSITE}/wp-json/sw/v1/schankraum-konten?konten={int(konto)}",
                              koepfe={"X-Sw-Schluessel": G.TOR})
                wp = int(((a or {}).get("konten") or {}).get(str(int(konto)), 0))
            except (G.Fehler, ValueError) as e:
                self.melden(f"Konten-Abfrage: {str(e)[:150]}")
                return 0
        self.konten[konto] = (time.time(), wp)
        return wp

    def chat_nutzer(self, wp: int) -> str:
        z = self.chat_von_wp.get(wp)
        if z and time.time() - z[0] < CACHE_S:
            return z[1]
        cid = ""
        try:
            a = G.mit_tor("/auth/session/silberwacht/zuordnung", {"chat": [], "nutzer": [wp]})
            cid = str(((a or {}).get("nutzer") or {}).get(str(wp), ""))
        except (G.Fehler, OSError) as e:
            self.melden(f"Zuordnung: {str(e)[:150]}")
            return ""
        self.chat_von_wp[wp] = (time.time(), cid)
        return cid

    def spieler_kopfe(self, uid: str, wp: int) -> dict:
        """Köpfe für die Anmeldung so, dass die Rollen des Spielers unverändert bleiben (siehe Kopf der Datei)."""
        hid = self.halle_id()
        u = self.system("GET", f"/users/{uid}") or {}
        halle = self.system("GET", f"/servers/{hid}")
        mitglied = self.system("GET", f"/servers/{hid}/members/{uid}")
        rollen = {rid: (r.get("name") or "") for rid, r in (halle.get("roles") or {}).items()}
        meine = [rollen.get(r, "") for r in mitglied.get("roles") or []]
        rolle = "admin" if "Verwaltung" in meine else "spielleitung" if "Spielleitung" in meine else "spieler"
        fraktion = "allianz" if "Allianz" in meine else "horde" if "Horde" in meine else ""
        gilden = [n[len("Gilde "):] for n in meine if n.startswith("Gilde ")]
        q = lambda s: urllib.parse.quote(s, safe="")
        return {"X-Sw-Nutzer": str(wp), "X-Sw-Name": q(u.get("display_name") or u.get("username") or ""),
                "X-Sw-Rolle": rolle, "X-Sw-Fraktion": fraktion, "X-Sw-Gilden": q("|".join(gilden))}

    def spieler_api(self, uid: str, wp: int):
        """Sitzung des Spielers (gemerkt, bei 401 neu); None, wenn nicht möglich → dann Systemnutzer."""
        if not self.einstellungen().get("bruecke_spielersitzung", False):
            return None
        return self.spieler_sitzung(uid, wp)

    def spieler_sitzung(self, uid: str, wp: int):
        """Wie spieler_api, aber ohne den Schalter "bruecke_spielersitzung" (Flüstern und Status brauchen das Konto selbst)."""
        if wp in (G.lesen(G.ZUSTAND, {}).get("gesperrt_ids") or []):
            return None
        token = self.sitzungen.get(str(wp))
        if not token:
            try:
                a = G.mit_tor("/auth/session/silberwacht", koepfe=self.spieler_kopfe(uid, wp))
            except (G.Fehler, OSError) as e:
                self.melden(f"Spielersitzung {wp}: {str(e)[:150]}")
                return None
            if (a or {}).get("result") != "Success":
                return None
            token = self.sitzungen[str(wp)] = a["token"]
            G.schreiben(BRUECKE_DATEI, {"sitzungen": self.sitzungen})
        return G.Api(token)

    def avatar(self, e: dict) -> str:
        r = RASSEN.get(int(e.get("rasse") or 0))
        if not r:
            return ""
        # SW-827: relativ (Chat und Website auf demselben Host, Web 0044 lädt das ohne Proxy); OEFFENTLICH nur noch als Vorsatz
        url = f"{OEFFENTLICH}/zam/images/wow/icons/large/race_{r}_{'female' if int(e.get('geschlecht') or 0) == 1 else 'male'}.jpg"
        return url if len(url) <= 128 else ""

    # ---- Spiel → Chat
    def senden(self, e: dict):
        kanal = self.ziel_kanal(e)
        if not kanal:
            self.zaehler["aus_ohne_kanal"] += 1
            return
        text = spiel_zu_chat(e.get("text", ""))
        if not text:
            return
        maske = {"name": (str(e.get("name") or "Unbekannt").strip() or "Unbekannt")[:32]}
        bild = self.avatar(e)
        if bild:
            maske["avatar"] = bild
        koerper = {"content": text, "masquerade": maske}
        wp = self.website_id(int(e.get("konto") or 0)) if e.get("konto") else 0
        uid = self.chat_nutzer(wp) if wp else ""
        api = self.spieler_api(uid, wp) if uid else None
        kopf = {"Idempotency-Key": uuid.uuid4().hex}
        for versuch in (0, 1):
            try:
                if api is not None:
                    erg = G.anfrage(G.API + f"/channels/{kanal}/messages", "POST", koerper,
                                    {"x-session-token": api.token, **kopf})
                else:
                    erg = G.anfrage(G.API + f"/channels/{kanal}/messages", "POST", koerper,
                                    {"x-session-token": self.system_token(), **kopf})
                break
            except G.Fehler as ex:
                if "HTTP 401" in str(ex) and versuch == 0:
                    if api is not None:
                        self.sitzungen.pop(str(wp), None)
                        api = self.spieler_api(uid, wp)
                    else:
                        self.api = None
                    continue
                if api is not None and "HTTP 403" in str(ex):     # z. B. Recht Masquerade fehlt → als Systemnutzer
                    api = None
                    self.melden(f"Spieler {wp} darf nicht senden: {str(ex)[:120]}")
                    continue
                raise
        else:
            return
        if erg and erg.get("_id"):
            self.eigene.append(erg["_id"])
            self.letzte[kanal] = max(self.letzte.get(kanal, LEERE_ID), erg["_id"])
        self.zaehler["aus_gesendet"] += 1

    # ---- SW-759: Gebietskanäle (Allgemein – <Gebiet>, Handel – Stadt)
    def gebiet_raum(self, kanalart: str) -> str:
        """Chat-Raum der Kanalart (Name aus "gebiete_raeume") in der Haupthalle, 5 min gemerkt."""
        if time.time() - self.gebiet_gesucht > KANAL_NEU_S or kanalart not in self.gebiet_raeume:
            namen = dict(GEBIET_RAEUME, **(self.einstellungen().get("gebiete_raeume") or {}))
            gefunden = {}
            hid = self.halle_id()
            for cid in (self.system("GET", f"/servers/{hid}").get("channels") or []) if hid else []:
                k = self.system("GET", f"/channels/{cid}")
                if "voice" in k or k.get("channel_type") == "VoiceChannel":
                    continue
                for art, name in namen.items():
                    if k.get("name") == name:
                        gefunden.setdefault(art, cid)
            self.gebiet_raeume, self.gebiet_gesucht = gefunden, time.time()
        return self.gebiet_raeume.get(kanalart, "")

    def gebiet(self, e: dict):
        """Eine Zeile aus einem Gebietskanal: in den Strom fürs Chatfenster und (gedrosselt) in den Chat-Raum."""
        einst = self.einstellungen()
        if not einst.get("bruecke_gebiete"):
            return
        art = "handel" if e.get("kanalart") == "handel" else "allgemein"
        text = spiel_zu_chat(e.get("text", ""))
        if not text:
            return
        kanal = str(e.get("kanal") or "")
        ort_name = kanal.split(" - ", 1)[1].strip() if " - " in kanal else ""
        fr = 1 if int(e.get("fraktion") or 0) == 1 else 0
        schluessel = SCHLUESSEL_GEBIET.format(fr=fr, ort="handel" if art == "handel" else int(e.get("zone") or 0))
        self.redis("XADD", schluessel, "MAXLEN", "~", GEBIET_MAXLEN, "*",
                   "t", int(e.get("t") or time.time() * 1000), "name", str(e.get("name") or ""), "guid", int(e.get("guid") or 0),
                   "bot", int(e.get("bot") or 0), "klasse", int(e.get("klasse") or 0), "rasse", int(e.get("rasse") or 0),
                   "zone", int(e.get("zone") or 0), "ort", ort_name, "text", text)
        self.redis("EXPIRE", schluessel, GEBIET_TTL)
        self.zaehler["gebiet_strom"] += 1
        # In den Kanal des Gebiets (Allgemein) bzw. den Raum Handel: Spieler immer, Bots höchstens gebiete_bots_je_min je Raum und Minute
        if not einst.get("bruecke_gebiete_raeume", True):
            return
        zone = int(e.get("zone") or 0)
        raum = self.gebiet_raum(art) if art == "handel" else next(
            (g["kanal"] for g in G.lesen(G.ZUSTAND, {}).get("gebiete") or [] if (g["fraktion"], g["zone"]) == (fr, zone)), "")
        if not raum:
            self.zaehler["gebiet_ohne_raum"] += 1
            return
        if int(e.get("bot") or 0):
            je_min = int(einst.get("gebiete_bots_je_min", GEBIET_BOTS_JE_MIN))
            t = [z for z in self.gebiet_takt.get(raum, []) if time.time() - z < 60]
            if len(t) >= je_min:
                self.gebiet_takt[raum] = t
                self.zaehler["gebiet_gedrosselt"] += 1
                return
            t.append(time.time())
            self.gebiet_takt[raum] = t
        maske = {"name": (str(e.get("name") or "Unbekannt").strip() or "Unbekannt")[:32]}
        bild = self.avatar(e)
        if bild:
            maske["avatar"] = bild
        erg = G.anfrage(G.API + f"/channels/{raum}/messages", "POST", {"content": text[:2000], "masquerade": maske},
                        {"x-session-token": self.system_token(), "Idempotency-Key": uuid.uuid4().hex})
        if erg and erg.get("_id"):
            self.eigene.append(erg["_id"])
            self.letzte[raum] = max(self.letzte.get(raum, LEERE_ID), erg["_id"])
        self.zaehler["gebiet_chat"] += 1

    # ---- SW-758: Antwort eines Bots auf ein Flüstern von der Website
    def botantwort(self, e: dict):
        ziel = int(e.get("ziel") or 0)
        wp = self.redis("GET", SCHLUESSEL_BF_ZIEL.format(guid=ziel)) if ziel else None
        if not wp:
            self.zaehler["botantwort_ohne_ziel"] += 1
            return
        wp = int(wp)
        eintrag = json.dumps({"t": int(e.get("t") or time.time() * 1000), "von": "bot", "guid": int(e.get("guid") or 0),
                              "name": str(e.get("name") or ""), "klasse": int(e.get("klasse") or 0),
                              "hinweis": int(e.get("hinweis") or 0), "text": str(e.get("text") or "")[:500]},
                             ensure_ascii=False)
        k = SCHLUESSEL_BF.format(wp=wp)
        self.redis("RPUSH", k, eintrag)
        self.redis("LTRIM", k, -BF_MAX, -1)
        self.redis("EXPIRE", k, 7 * 86400)
        self.zaehler["botantwort"] += 1

    def system_token(self) -> str:
        if self.api is None:
            self.api = G.Api(G.systemsitzung())
        return self.api.token

    def spiel_zu_chat_lauf(self):
        zeilen = self.redis("LPOP", SCHLUESSEL_AUS, AUS_JE_LAUF)
        for roh in zeilen or []:
            try:
                e = json.loads(roh)
                art = e.get("art")
                if art == "anwesend":
                    self.anwesend(e)
                elif art == "fluestern":
                    self.fluestern_senden(e)
                elif art == "gebiet":
                    self.gebiet(e)
                elif art == "botantwort":
                    self.botantwort(e)
                else:
                    self.senden(e)
            except ValueError:
                self.zaehler["aus_ungueltig"] += 1
            except G.Fehler as ex:
                self.melden(f"Senden: {str(ex)[:200]}")
                self.zaehler["aus_fehler"] += 1

    # ---- Abfrage mit gemeinsamer Antwort
    def nachrichten_seit(self, cid: str, after: str) -> list:
        """GET …/messages?limit=50&after=…; dieselbe Anfrage (Kanal + Stand) wird ABRUF_TTL lang nur einmal gestellt."""
        jetzt_s = time.time()
        z = self.abrufe.get((cid, after))
        if z and jetzt_s - z[0] < ABRUF_TTL:
            self.zaehler["abruf_geteilt"] += 1
            return z[1]
        liste = self.system("GET", f"/channels/{cid}/messages?limit=50&after={after}") or []
        if len(self.abrufe) > 400:
            self.abrufe = {k: v for k, v in self.abrufe.items() if jetzt_s - v[0] < ABRUF_TTL}
        self.abrufe[(cid, after)] = (jetzt_s, liste)
        return liste

    # ---- Verlaufsstrom
    def verlauf_kanaele_suchen(self):
        """Alle Textkanäle der Haupthalle (Gildenkanäle eingeschlossen) außer Gebietskanälen und "verlauf_ohne"; Kanaltyp wird 5 min gemerkt."""
        hid = self.halle_id()
        ohne = self.einstellungen().get("verlauf_ohne")
        ohne = {str(x).lower() for x in (VERLAUF_OHNE if ohne is None else ohne)}
        if not hid:
            self.verlauf_gesucht = time.time()
            return {}
        halle = self.system("GET", f"/servers/{hid}")
        kat = halle.get("categories") or []
        kat = list(kat.values()) if isinstance(kat, dict) else kat
        kategorie = {c: (k.get("title") or "") for k in kat for c in k.get("channels") or []}
        neu = {}
        # Gebietskanäle nicht: ihre Zeilen (vor allem Bots) stehen schon in SCHLUESSEL_GEBIET und würden den Verlauf verdrängen
        gebiete = {g["kanal"] for g in G.lesen(G.ZUSTAND, {}).get("gebiete") or []}
        for cid in halle.get("channels") or []:
            if cid in gebiete:
                continue
            k = self.system("GET", f"/channels/{cid}") or {}
            if k.get("channel_type") != "TextChannel":
                continue
            name, kat_titel = k.get("name") or "", kategorie.get(cid, "")
            if {cid.lower(), name.lower(), kat_titel.lower()} & ohne:
                continue
            neu[cid] = (name, kat_titel)
        self.verlauf_kanaele, self.verlauf_gesucht = neu, time.time()
        return neu

    def website_ids_chat(self, uids) -> dict:
        """Chat-Nutzer-ID → Website-ID (0 = keine), 10 min gemerkt; ein Aufruf für alle unbekannten."""
        jetzt_s = time.time()
        fehlt = sorted({u for u in uids if u and not ((self.wp_von_chat.get(u) or (0,))[0] > jetzt_s - CACHE_S)})
        if fehlt:
            try:
                a = G.mit_tor("/auth/session/silberwacht/zuordnung", {"chat": fehlt, "nutzer": []})
                karte = (a or {}).get("chat") or {}
                for u in fehlt:
                    try:
                        wp = int(karte.get(u) or 0)
                    except (TypeError, ValueError):
                        wp = 0
                    self.wp_von_chat[u] = (jetzt_s, wp)
            except (G.Fehler, OSError) as e:
                self.melden(f"Verlauf-Zuordnung: {str(e)[:150]}")
        return {u: (self.wp_von_chat.get(u) or (0, 0))[1] for u in uids if u}

    def verlauf_lauf(self):
        if time.time() - self.verlauf_gesucht > KANAL_NEU_S or not self.verlauf_kanaele and time.time() - self.verlauf_gesucht > 30:
            try:
                self.verlauf_kanaele_suchen()
            except G.Fehler as ex:
                self.verlauf_gesucht = time.time() - KANAL_NEU_S + 30
                self.melden(f"Verlauf-Kanäle: {str(ex)[:150]}")
        for cid, (kname, kat) in list(self.verlauf_kanaele.items()):
            try:
                self.verlauf_kanal(cid, kname, kat)
            except G.Fehler as ex:
                self.zaehler["verlauf_fehler"] += 1
                self.melden(f"Verlauf {cid[-6:]}: {str(ex)[:150]}")
        for cid in [c for c in self.verlauf_letzte if c not in self.verlauf_kanaele]:
            del self.verlauf_letzte[cid]

    def verlauf_kanal(self, cid, kname, kat):
        if cid not in self.verlauf_letzte:                   # Startstand nur merken
            neueste = self.system("GET", f"/channels/{cid}/messages?limit=1") or []
            self.verlauf_letzte[cid] = max([m["_id"] for m in neueste] or [LEERE_ID])
            return
        liste = sorted(self.nachrichten_seit(cid, self.verlauf_letzte[cid]), key=lambda m: m["_id"])
        liste = [m for m in liste if m["_id"] > self.verlauf_letzte[cid]]
        befehle = bool(self.einstellungen().get("bruecke_befehle"))
        neu = [m for m in liste if not m.get("system") and not (befehle and befehl_aus(m.get("content"))[0])]
        wps = self.website_ids_chat({m.get("author") for m in neu}) if neu else {}
        cain = False
        for m in liste:
            if not m.get("system") and not (befehle and befehl_aus(m.get("content"))[0]):
                name, bot = self.nutzer_info(m.get("author", "")) if m.get("author") else ("", False)
                felder = verlauf_felder(m, cid, kname, kat, name, bot, wps.get(m.get("author"), 0))
                args = ["XADD", SCHLUESSEL_VERLAUF, "MAXLEN", "~", VERLAUF_MAXLEN, "*"]
                for k, v in felder:
                    args += [k, v]
                self.redis(*args)                            # bei RedisFehler bleibt der Stand stehen → später erneut
                self.zaehler["verlauf_gesendet"] += 1
                cain = cain or bool(CAIN_RE.search(m.get("content") or "") or m.get("replies"))
            self.verlauf_letzte[cid] = m["_id"]
        if cain:
            self.cain_anstossen()

    def cain_anstossen(self):
        """SW-767: Deckard Cain sofort antworten lassen statt erst im 60-s-Takt (Route antwortet gleich, arbeitet danach)."""
        if time.time() - getattr(self, "cain_zeit", 0) < 2:
            return
        self.cain_zeit = time.time()
        try:
            G.anfrage(f"{G.WEBSITE}/wp-json/sw/v1/schankraum-cain-anstoss", "POST", {})
            self.zaehler["cain_anstoss"] += 1
        except (G.Fehler, OSError) as ex:
            self.melden(f"Cain-Anstoß: {str(ex)[:150]}")

    # ---- Chat → Spiel
    def chat_zu_spiel_lauf(self):
        if time.time() - self.kanal_gesucht > KANAL_NEU_S:
            self.kanaele_suchen()
        for cid, (art, gilde, kanal, fr) in self.gespiegelt().items():
            try:
                self.kanal_abfragen(cid, art, gilde, kanal, fr)
            except G.Fehler as ex:
                self.melden(f"Abfrage {cid[-6:]}: {str(ex)[:150]}")

    def kanal_abfragen(self, cid, art, gilde, kanal, fr):
        erster = cid not in self.letzte
        if erster:                                           # Startstand nur merken
            neueste = self.system("GET", f"/channels/{cid}/messages?limit=1") or []
            self.letzte[cid] = max([m["_id"] for m in neueste] or [LEERE_ID])
            return
        liste = sorted(self.nachrichten_seit(cid, self.letzte[cid]), key=lambda m: m["_id"])
        for m in liste:
            self.letzte[cid] = max(self.letzte[cid], m["_id"])
            if m["_id"] in self.eigene or m.get("masquerade") or m.get("system") or m.get("author") == self.system_nutzer():
                continue
            if self.einstellungen().get("bruecke_befehle") and befehl_aus(m.get("content"))[0]:
                continue                                     # Befehl: beantwortet die Befehlsschleife, nicht ins Spiel
            name, bot = self.nutzer_info(m.get("author", ""))
            if bot:
                continue
            if not self.hat_figur(m["author"]):          # SW-813: ohne Charakter bleibt es im Web-Chat (das Fenster sagt es)
                self.zaehler["ein_ohne_figur"] += 1
                continue
            if self.stumm(m["author"]):                   # .mute im Spiel gilt auch für Zeilen aus dem Web
                self.zaehler["ein_stumm"] += 1
                log(f"verworfen (im Spiel stummgeschaltet): {name}")
                continue
            jetzt_s = time.time()
            if jetzt_s - self.zuletzt_von.get(m["author"], 0) < NUTZER_ABSTAND:
                self.zaehler["ein_verworfen"] += 1
                log(f"verworfen (Takt {NUTZER_ABSTAND:g} s): {name}")
                continue
            namen = {}
            self.emojis_auffrischen()
            for uid in re.findall(r"<@([0-9A-Za-z]{26})>", m.get("content") or ""):
                namen[uid] = self.nutzer_info(uid)[0]
            text = chat_zu_spiel(m.get("content"), namen, m.get("attachments"))
            if not text:
                continue
            self.zuletzt_von[m["author"]] = jetzt_s
            for f in (("0", "1") if fr == "*" else (fr,)):
                self.redis("RPUSH", SCHLUESSEL_EIN, "\t".join([art, gilde, kanal, f, anzeige_name(name), text]))
            self.redis("LTRIM", SCHLUESSEL_EIN, -500, -1)
            self.zaehler["ein_gesendet"] += 1

    # ---- C5b (SW-745): Anwesenheit
    def ein(self, *felder):
        self.redis("RPUSH", SCHLUESSEL_EIN, "\t".join(str(f) for f in felder))
        self.redis("LTRIM", SCHLUESSEL_EIN, -500, -1)

    def hinweis(self, konto: int, text: str):
        """Rückmeldung an einen Spieler im Spiel (rosa, wie Flüstern)."""
        self.ein("hinweis", int(konto), "", 0, "Schankraum", text)

    def spieler_anfrage(self, wp: int, uid: str, methode: str, pfad: str, daten=None):
        """Chat-API unter dem Konto des Spielers; bei 401 einmal neue Sitzung. None, wenn keine Sitzung möglich."""
        for versuch in (0, 1):
            api = self.spieler_sitzung(uid, wp)
            if api is None:
                return None
            koepfe = {"x-session-token": api.token}
            if methode == "POST":
                koepfe["Idempotency-Key"] = uuid.uuid4().hex
            try:
                return G.anfrage(G.API + pfad, methode, daten, koepfe)
            except G.Fehler as ex:
                if "HTTP 401" in str(ex) and versuch == 0:
                    self.sitzungen.pop(str(wp), None)
                    continue
                raise

    def anwesend(self, e: dict):
        einst = self.einstellungen()
        if not (einst.get("bruecke_anwesenheit") or einst.get("bruecke_fluestern")):
            return
        konto = int(e.get("konto") or 0)
        if not konto:
            return
        name = str(e.get("name") or "").strip()
        alt = self.im_spiel.get(konto)
        if not e.get("online"):
            if alt:
                self.im_spiel.pop(konto, None)
                self.status_loesen(alt)
            return
        stufe = int(e.get("stufe") or 0)
        if alt and alt.get("name") == name and alt.get("stufe", 0) == stufe:
            alt["zeit"] = time.time()
            return
        wp = self.website_id(konto)
        uid = self.chat_nutzer(wp) if wp else ""
        neu = {"name": name, "stufe": stufe, "wp": wp, "uid": uid, "zeit": time.time(),
               "seit_ms": (alt or {}).get("seit_ms") or int(time.time() * 1000)}
        self.im_spiel[konto] = neu
        if uid:
            self.status_setzen(neu)
        self.zaehler["anwesend_an"] += 1

    def anwesenheit_pruefen(self):
        grenze = time.time() - ANWESEND_S
        for konto, ent in list(self.im_spiel.items()):
            if ent.get("zeit", 0) < grenze:
                self.im_spiel.pop(konto, None)
                self.status_loesen(ent)

    def status_setzen(self, ent: dict):
        if not self.einstellungen().get("bruecke_anwesenheit") or not ent.get("uid"):
            return
        try:
            me = self.spieler_anfrage(ent["wp"], ent["uid"], "GET", "/users/@me") or {}
            st = me.get("status") or {}
            if not (st.get("text") or "").startswith(STATUS_VOR):
                self.status_vorher[str(ent["wp"])] = st.get("text") or ""
            neu = {"text": (STATUS_VOR + ent["name"] + (f" ({ent['stufe']})" if ent.get("stufe") else ""))[:128]}
            if st.get("presence"):
                neu["presence"] = st["presence"]
            self.spieler_anfrage(ent["wp"], ent["uid"], "PATCH", "/users/@me", {"status": neu})
            self.zaehler["status_gesetzt"] += 1
        except G.Fehler as ex:
            self.melden(f"Status setzen {ent.get('wp')}: {str(ex)[:150]}")

    def status_loesen(self, ent: dict):
        if not ent.get("uid"):
            return
        try:
            me = self.spieler_anfrage(ent["wp"], ent["uid"], "GET", "/users/@me") or {}
            st = me.get("status") or {}
            if not (st.get("text") or "").startswith(STATUS_VOR):
                return                                   # inzwischen selbst geändert: nichts anfassen
            vorher = self.status_vorher.pop(str(ent["wp"]), "")
            if vorher:
                neu = {"text": vorher}
                if st.get("presence"):
                    neu["presence"] = st["presence"]
                self.spieler_anfrage(ent["wp"], ent["uid"], "PATCH", "/users/@me", {"status": neu})
            else:
                self.spieler_anfrage(ent["wp"], ent["uid"], "PATCH", "/users/@me", {"remove": ["StatusText"]})
            self.zaehler["status_geloest"] += 1
        except G.Fehler as ex:
            self.melden(f"Status lösen {ent.get('wp')}: {str(ex)[:150]}")

    # ---- C5b (SW-745): Flüstern
    def emojis_auffrischen(self):
        """SW-821: Emojis der Haupthalle für chat_zu_spiel merken (10 min)."""
        if time.time() - getattr(self, "emoji_zeit", 0.0) < CACHE_S:
            return
        self.emoji_zeit = time.time()
        try:
            liste = self.system("GET", f"/servers/{self.halle_id()}/emojis") or []
            EIGENE_EMOJIS.clear()
            EIGENE_EMOJIS.update({e["_id"]: e.get("name", "") for e in liste if e.get("_id")})
        except G.Fehler as ex:
            self.melden(f"Emojis: {str(ex)[:150]}")

    def namen_halle(self) -> dict:
        """Name (klein) → (Chat-Nutzer-ID, Anzeigename) aller Mitglieder der Haupthalle, 10 min gemerkt."""
        if time.time() - self.namen_zeit < CACHE_S and self.namen:
            return self.namen
        a = self.system("GET", f"/servers/{self.halle_id()}/members") or {}
        namen = {}
        nick = {m["_id"]["user"]: m.get("nickname") for m in a.get("members") or [] if m.get("_id")}
        for u in a.get("users") or []:
            if u.get("bot"):
                continue
            anzeige = nick.get(u["_id"]) or u.get("display_name") or u.get("username") or ""
            for n in (nick.get(u["_id"]), u.get("display_name"), u.get("username")):
                if n:
                    namen.setdefault(n.strip().lower(), (u["_id"], anzeige))
        self.namen, self.namen_zeit = namen, time.time()
        return namen

    def empfaenger(self, text: str):
        """„<Name> <Text>“ → (Chat-Nutzer-ID, Anzeigename, Text); der längste passende Name gewinnt (Namen mit Leerzeichen)."""
        klein = text.lower()
        for n in sorted(self.namen_halle(), key=len, reverse=True):
            if klein.startswith(n + " "):
                uid, anzeige = self.namen[n]
                return uid, anzeige, text[len(n):].strip()
        return "", "", ""

    def fluestern_senden(self, e: dict):
        konto = int(e.get("konto") or 0)
        text = " ".join(str(e.get("text") or "").split())
        if not konto or not text:
            return
        if not self.einstellungen().get("bruecke_fluestern"):
            self.hinweis(konto, "Flüstern in den Schankraum ist gerade aus.")
            return
        if time.time() - self.fluester_zeit.get(konto, 0) < FLUESTER_ABSTAND:
            self.hinweis(konto, "Bitte etwas langsamer.")
            return
        self.fluester_zeit[konto] = time.time()
        wp = self.website_id(konto)
        uid = self.chat_nutzer(wp) if wp else ""
        if not uid:
            self.hinweis(konto, "Dein Konto ist noch nicht im Schankraum – öffne ihn einmal auf der Website.")
            return
        ziel, anzeige, rest = self.empfaenger(text)
        if not ziel or not rest:
            self.hinweis(konto, f"Niemand namens „{text.split()[0][:32]}“ im Schankraum. So geht's: .sr <Name> <Text>")
            return
        if ziel == uid:
            self.hinweis(konto, "Dir selbst kannst du nicht flüstern.")
            return
        try:
            dm = self.spieler_anfrage(wp, uid, "GET", f"/users/{ziel}/dm") or {}
            m = self.spieler_anfrage(wp, uid, "POST", f"/channels/{dm['_id']}/messages", {"content": spiel_zu_chat(rest)}) or {}
        except (G.Fehler, KeyError) as ex:
            self.melden(f"Flüstern {wp} → {ziel[-6:]}: {str(ex)[:150]}")
            self.hinweis(konto, f"Konnte {anzeige} nicht erreichen.")
            return
        if m.get("_id"):
            self.dm_letzte[dm["_id"]] = max(self.dm_letzte.get(dm["_id"], LEERE_ID), m["_id"])
        self.hinweis(konto, f"An {anzeige}: {_kuerzen(rest, 180)}")
        self.zaehler["fluestern_aus"] += 1

    def dm_lauf(self):
        """Neue Direktnachrichten an Spieler, die gerade im Spiel sind → als Flüstern ins Spiel."""
        for konto, ent in list(self.im_spiel.items()):
            if not ent.get("uid"):
                continue
            try:
                kanaele = self.spieler_anfrage(ent["wp"], ent["uid"], "GET", "/users/dms") or []
            except G.Fehler as ex:
                self.melden(f"Direktnachrichten {ent['wp']}: {str(ex)[:150]}")
                continue
            for k in kanaele:
                if k.get("channel_type") != "DirectMessage" or not k.get("last_message_id"):
                    continue
                cid, stand = k["_id"], self.dm_letzte.get(k["_id"], LEERE_ID)
                if k["last_message_id"] <= stand:
                    continue
                liste = self.spieler_anfrage(ent["wp"], ent["uid"], "GET",
                                             f"/channels/{cid}/messages?after={stand}&sort=Oldest&limit=20") or []
                if isinstance(liste, dict):
                    liste = liste.get("messages") or []
                for m in sorted(liste, key=lambda m: m["_id"]):
                    self.dm_letzte[cid] = max(self.dm_letzte.get(cid, LEERE_ID), m["_id"])
                    if m.get("author") == ent["uid"] or m.get("system") or ulid_ms(m["_id"]) < ent["seit_ms"]:
                        continue
                    if self.stumm(m.get("author", "")):
                        self.zaehler["ein_stumm"] += 1
                        continue
                    self.emojis_auffrischen()
                    namen = {u: self.nutzer_info(u)[0] for u in re.findall(r"<@([0-9A-Za-z]{26})>", m.get("content") or "")}
                    text = chat_zu_spiel(m.get("content"), namen, m.get("attachments"))
                    if text:
                        self.ein("fluestern", konto, "", 0, anzeige_name(self.nutzer_info(m.get("author", ""))[0]), text)
                        self.zaehler["fluestern_ein"] += 1
                self.dm_letzte[cid] = max(self.dm_letzte.get(cid, LEERE_ID), k["last_message_id"])

    # ---- SW-746: Befehle
    def textkanaele(self) -> dict:
        """Alle Textkanäle der Haupthalle (ohne Ausnahme), 5 min gemerkt: Kanal-ID → Name."""
        if self.befehl_kanaele and time.time() - self.befehl_gesucht < KANAL_NEU_S:
            return self.befehl_kanaele
        hid = self.halle_id()
        neu = {}
        for cid in (self.system("GET", f"/servers/{hid}") or {}).get("channels") or [] if hid else []:
            k = self.system("GET", f"/channels/{cid}") or {}
            if k.get("channel_type") == "TextChannel":
                neu[cid] = k.get("name") or ""
        self.befehl_kanaele, self.befehl_gesucht = neu, time.time()
        return neu

    def befehle_lauf(self):
        kanaele = [(cid, name, True) for cid, name in self.textkanaele().items()]
        for k in self.system("GET", "/users/dms") or []:         # Direktnachrichten an „Silberwacht“
            if k.get("channel_type") == "DirectMessage" and k.get("last_message_id", "") > self.befehl_letzte.get(k["_id"], ""):
                kanaele.append((k["_id"], "", False))
        for cid, name, loeschen in kanaele:
            if cid not in self.befehl_letzte:                     # Startstand nur merken
                neueste = self.system("GET", f"/channels/{cid}/messages?limit=1") or []
                self.befehl_letzte[cid] = max([m["_id"] for m in neueste] or [LEERE_ID]) if loeschen else LEERE_ID
                if loeschen:
                    continue
            for m in sorted(self.nachrichten_seit(cid, self.befehl_letzte[cid]), key=lambda m: m["_id"]):
                if m["_id"] <= self.befehl_letzte[cid]:
                    continue
                self.befehl_letzte[cid] = m["_id"]
                befehl, rest = befehl_aus(m.get("content"))
                if not befehl or m.get("system") or m.get("author") == self.system_nutzer():
                    continue
                if not loeschen and ulid_ms(m["_id"]) < self.befehle_seit_ms:
                    continue                                       # alte Direktnachrichten vor dem Start der Brücke
                self.befehl_ausfuehren(m, befehl, rest, cid, name, loeschen)

    def befehl_ausfuehren(self, m, befehl, rest, cid, kanalname, loeschen):
        uid = m.get("author", "")
        name, bot = self.nutzer_info(uid)
        if bot:
            return
        if loeschen:
            try:
                self.system("DELETE", f"/channels/{cid}/messages/{m['_id']}")
            except G.Fehler as ex:
                self.melden(f"Befehl löschen: {str(ex)[:120]}")
        if time.time() - self.befehl_zeit.get(uid, 0) < BEFEHL_ABSTAND:
            self.zaehler["befehl_verworfen"] += 1
            return
        self.befehl_zeit[uid] = time.time()
        wp = self.website_ids_chat([uid]).get(uid, 0)
        try:
            a = G.anfrage(f"{G.WEBSITE}/wp-json/sw/v1/schankraum-befehl", "POST",
                          {"befehl": befehl, "text": rest, "wp": wp, "name": name, "kanal": kanalname},
                          {"X-Sw-Schluessel": G.TOR})
            antwort = (a or {}).get("antwort") or "Darauf weiß ich gerade keine Antwort."
        except (G.Fehler, OSError) as ex:
            self.melden(f"Befehl /{befehl}: {str(ex)[:150]}")
            antwort = "Die Website antwortet gerade nicht – versuch es gleich noch einmal."
        dm = self.system("GET", f"/users/{uid}/dm") or {}
        if dm.get("_id"):
            erg = self.system("POST", f"/channels/{dm['_id']}/messages", {"content": antwort[:1900]}) or {}
            if erg.get("_id"):
                self.befehl_letzte[dm["_id"]] = max(self.befehl_letzte.get(dm["_id"], LEERE_ID), erg["_id"])
        self.zaehler[f"befehl_{befehl}"] += 1
        log(f"Befehl /{befehl} von {name}" + (f" in #{kanalname}" if kanalname else " (DM)"))

    # ---- Zustand und Lauf
    def melden(self, text: str):
        self.fehler, self.fehler_zeit = text, jetzt()
        self.zaehler["fehler"] += 1
        log(f"Fehler: {text}")

    def stand_schreiben(self, an: bool, redis_ok: bool, erzwingen=False):
        if not erzwingen and time.time() - self.stand_zeit < 10:
            return
        self.stand_zeit = time.time()
        G.schreiben(STAND_DATEI, {
            "zeit": jetzt(), "an": an, "redis": redis_ok, "zaehler": dict(self.zaehler),
            "kanaele": {cid: {"art": v[0], "gilde": v[1], "kanal": v[2], "fraktion": v[3], "letzte": self.letzte.get(cid, "")}
                        for cid, v in self.gespiegelt().items()},
            "verlauf_letzte": self.verlauf_letzte,
            "verlauf_kanaele": len(self.verlauf_kanaele),
            "im_spiel": {str(k): {"name": v.get("name"), "stufe": v.get("stufe", 0), "wp": v.get("wp"), "uid": v.get("uid"), "seit_ms": v.get("seit_ms")}
                         for k, v in self.im_spiel.items()},
            "status_vorher": self.status_vorher,
            "fehler": self.fehler, "fehler_zeit": self.fehler_zeit})

    def lauf(self):
        log("schankraum-bruecke läuft (Brücke an, außer einstellungen.json hat \"bruecke\": false; Verlauf aus, bis \"verlauf\": true)")
        nae_aus = nae_ein = nae_verlauf = nae_dm = nae_befehl = 0.0
        war = None
        while True:
            einst = self.einstellungen()
            an, verlauf = bool(einst.get("bruecke")), bool(einst.get("verlauf"))
            if (an, verlauf) != war:
                log("Brücke " + ("AN" if an else "aus") + ", Verlauf " + ("AN" if verlauf else "aus"))
                if not an and self.im_spiel:                 # ausgeschaltet: kein „Im Spiel“ stehen lassen
                    for ent in list(self.im_spiel.values()):
                        self.status_loesen(ent)
                    self.im_spiel.clear()
                war = (an, verlauf)
                self.stand_schreiben(an, False, True)
            if not an and not verlauf:
                time.sleep(AUS_PAUSE)
                continue
            jetzt_s = time.time()
            try:
                if an and jetzt_s >= nae_aus:
                    nae_aus = jetzt_s + AUS_TAKT
                    self.spiel_zu_chat_lauf()
                if an and jetzt_s >= nae_ein:
                    nae_ein = jetzt_s + EIN_TAKT
                    self.chat_zu_spiel_lauf()
                if an and self.im_spiel:
                    self.anwesenheit_pruefen()
                if an and einst.get("bruecke_befehle") and jetzt_s >= nae_befehl:
                    nae_befehl = jetzt_s + BEFEHL_TAKT
                    self.befehle_lauf()
                if an and einst.get("bruecke_fluestern") and jetzt_s >= nae_dm:
                    nae_dm = jetzt_s + DM_TAKT
                    self.dm_lauf()
                if verlauf and jetzt_s >= nae_verlauf:
                    nae_verlauf = jetzt_s + VERLAUF_TAKT
                    vorher = self.zaehler["verlauf_gesendet"]
                    self.verlauf_lauf()
                    if self.zaehler["verlauf_gesendet"] != vorher:
                        self.stand_schreiben(an, True, True)     # Verlaufsstand sofort sichern (keine Doppelmeldung nach Neustart)
                self.stand_schreiben(an, True)
            except RedisFehler as e:
                self.melden(f"Redis: {e}")
                self.stand_schreiben(an, False, True)
                time.sleep(REDIS_PAUSE)
            except Exception as e:           # Chat/Website kurz aus …: Fehler zeigen, weiterlaufen
                self.api = None
                self.melden(str(e) if isinstance(e, G.Fehler) else traceback.format_exc(limit=3)[-400:])
                time.sleep(2)
            time.sleep(0.2)

    def probe(self):
        """Einmal alles prüfen und drucken; schreibt nichts (außer lesenden Anfragen)."""
        try:
            print(f"Redis {REDIS_HOST}:{REDIS_PORT}: {self.redis('PING')}, aus={self.redis('LLEN', SCHLUESSEL_AUS)}, "
                  f"ein={self.redis('LLEN', SCHLUESSEL_EIN)}")
        except RedisFehler as e:
            print(f"Redis {REDIS_HOST}:{REDIS_PORT}: FEHLER {e}")
        print(f"Tor-Schlüssel: {'ja' if G.DIENST else 'nein (nicht im Dienst-Container: Chat-Zugang nur über docker exec)'}")
        e = self.einstellungen()
        print(f"Schalter bruecke: {bool(e.get('bruecke'))}, verlauf: {bool(e.get('verlauf'))}, Spielersitzung: {e.get('bruecke_spielersitzung', False)}, "
              f"Flüstern: {bool(e.get('bruecke_fluestern'))}, Anwesenheit: {bool(e.get('bruecke_anwesenheit'))}, "
              f"Befehle: {bool(e.get('bruecke_befehle'))}, im Spiel: {len(self.im_spiel)}, "
              f"Website öffentlich: {OEFFENTLICH or '(leer: kein Rassenbild)'}")
        try:
            print(f"Chat: Systemnutzer {self.system_nutzer()}, Haupthalle {self.halle_id()}")
            k = self.kanaele_suchen()
            print(f"Spielkanäle: {len(k)} gefunden " + ", ".join(f"{a}/{b}→{c[-6:]}" for (a, b), c in sorted(k.items())))
        except Exception as ex:
            print(f"Chat: FEHLER {str(ex)[:200]}")
        try:
            v = self.verlauf_kanaele_suchen()
            print(f"Verlaufskanäle: {len(v)} (Strom {SCHLUESSEL_VERLAUF}, Länge {self.redis('XLEN', SCHLUESSEL_VERLAUF)}, "
                  f"ohne: {e.get('verlauf_ohne', VERLAUF_OHNE)}) " + ", ".join(sorted({k for _, k in v.values() if k})))
        except Exception as ex:
            print(f"Verlaufskanäle: FEHLER {str(ex)[:200]}")
        gilden = G.lesen(G.ZUSTAND, {}).get("gilden", [])
        print(f"Gilden in zustand.json: {len(gilden)}, davon mit Kanal-ID und Gilden-ID: "
              f"{sum(1 for g in gilden if g.get('kanal') and g.get('id') is not None)}")
        print(f"Gesperrte (IDs): {len(G.lesen(G.ZUSTAND, {}).get('gesperrt_ids') or [])}")


def main():
    b = Bruecke()
    if "--probe" in sys.argv:
        return b.probe()
    b.lauf()


if __name__ == "__main__":
    main()
