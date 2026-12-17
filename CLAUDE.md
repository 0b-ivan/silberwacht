# Silberwacht – Arbeitsregeln für Claude

Dieses Projekt ist die saubere Installationsfassung des Servers: `docker compose up` auf jedem System. Dies ist die Quelle der
Wahrheit, nicht das Staging unter `/Volumes/Offline/_staging`. Dort nichts ändern, nichts starten, keine gleichnamigen Images bauen.

## Immer (zuerst lesen, diese Regeln gelten ohne Ausnahme)

1. **Immer Deutsch**: Antworten, Berichte, Kommentare, Commit-Texte. Auch nach einer Kontext-Zusammenfassung.
2. **Sparsam arbeiten (der User zahlt Tokens):**
   - Unklar? Sofort kurz fragen, nicht lange suchen. Den Aufwand an der Größe der Aufgabe messen.
   - Nur lesen, was die Aufgabe braucht: gezielt `grep`/`offset`/`limit`, keine ganzen großen Dateien, keine Verzeichnisbäume „zur Sicherheit“.
   - Docs unter `.claude/docs/` nur bei Bedarf lesen, nie vorab alle. Nie `@`-importieren.
   - Helfer/Sub-Agents mit der kleinsten Modellklasse, die reicht: Haiku lesen/suchen, Sonnet umsetzen, Opus nur Konzepte.
   - Nichts zweimal prüfen und nichts neu herleiten, was schon feststeht. Empfehlung geben statt Optionen aufzählen.
3. **Bauen bündeln:** Erst offline vorprüfen (Syntax, `docker compose config`, Tests), dann in einem Bau zusammenfassen und vorher ansagen
   („Neubau Server, ~30–70 min“). Kleine Dienste einzeln bauen, den Server nur bei Änderungen in `server/`.
4. **Nur das tun, was verlangt ist.** Nichts committen, pushen oder löschen ohne Auftrag. Vor Löschen/Überschreiben das Ziel ansehen.
5. **Keine Geheimnisse:** `.env` nie lesen oder ausgeben, keine Passwörter/Schlüssel in Antworten, Logs oder Dateien im Repo.
6. **Ehrlich berichten:** Was geprüft ist, sagen. Was nicht geprüft ist, auch sagen. Fehlschläge mit Ausgabe nennen.
7. **Clean bleiben:** Keine README, keine Doku-Dateien im Stamm, bis das GitHub-Repo läuft. Das Ticketboard (Arbeitsbrett in `dienste/cms`, Client `werkzeuge/aufgaben.py`)
   bleibt Teil des Projekts; das GitHub-Board kommt ergänzend dazu, es ersetzt nichts. Neue Tickets erst, wenn das Brett im neuen Stack läuft. Docs für Claude nur in `.claude/docs/`.
8. **Pragmatisch vor fancy:** Funktion vor Eleganz. Lösungen sind einfach, solide und auch ohne KI wartbar: wenige Abhängigkeiten
   (Standardbibliothek vor Zusatzpaket), lesbarer Code mit klaren Namen, ein Weg für eine Aufgabe, Fehler mit verständlicher Meldung statt
   stillem Scheitern. Keine Abstraktion auf Vorrat, kein neues Framework ohne klaren Gewinn. Im Zweifel die langweilige Lösung.
9. **Keine Insellösungen:** Jede Funktion hat genau einen Ort, in dem Dienst, dem sie gehört. Vor neuem Code suchen, ob es das schon gibt
   (`grep`), und wiederverwenden statt kopieren. Keine losen Skript-Sammelordner, keine zweite Fassung derselben Logik an anderer Stelle
   (z. B. SOAP nur über `soap-api`). Findest du eine Doppelung, zusammenführen und die alte Stelle löschen.
10. **Nichts läuft unbemerkt:** Alles, was von selbst läuft (Zeitplaner, Nachtläufe, Aufräumen, Hintergrundschleifen), steht im Zeitplan des Dienstes
    `verwalter`, hat einen Schalter und schreibt eine Logzeile je Lauf. Kein Hintergrundprozess in einem Entrypoint ohne Benennung dort, keine
    Schleife mit `|| true`. Geplante Aufgaben mit KI-Kosten sind nach einer frischen Installation aus, bis sie ausdrücklich eingeschaltet werden.
    Eingriffe beim Start (DB, Konfiguration) sind SQL-Dateien in `server/sql/` oder schreiben eine Logzeile.

## Aufbau (der Stamm bleibt bei diesen Einträgen)

| Ordner | Inhalt |
|---|---|
| `compose.yaml`, `.env.example` | Start: `docker compose up`; echte `.env` bleibt lokal und nie im Git |
| `server/` | alles, woraus der Spielserver entsteht: `sw`, `sw-pb`, Patches, Module, `sql/`, `lua_scripts/`, `konfig/`, `Dockerfile`, `entrypoint.sh`, `lib.sh` |
| `dienste/` | je Ordner ein Container: `cms`, `web`, `dashboard`, `livemap`, `playermap`, `register`, `datenbank`, `ki-weiche`, `soap-api`, `verwalter` |
| (`client/`) | liegt seit 16.12. im eigenen Repo `Projekte/silberwacht-client` (Addons, Wappen); Schnittstelle: README dort, Abschnitt „Vertrag mit dem Server“ |
| `werkzeuge/` | Entwickler-Werkzeuge ohne Docker-Eingriff (git-pruefen, seitenpruefung, aufgaben.py …); Docker-Skripte wandern in Verwalter + Torwache |
| `daten/` | alles, was nicht aus Git kommt (Welt-Daten, Sicherungen, Protokolle …); nie ins Repo, nie ungefragt löschen |

Regel dazu: Was nicht aus Git kommt, liegt in `daten/`. Alles andere ist Code.

## Technik-Regeln

- **Namen:** Neu und umbenannt heißt `sw`/`Sw`/`SW`, nie `guc` (Tabellen `sw_*`, Variablen `SW_*`, Klassen `Sw*`). Ausnahme: die Cache-IDs
  `guc-ccache` und `guc-quellen` im Dockerfile (geteilter Compiler-Cache mit dem Staging, bewusst).
- **Docker:** Images heißen `silberwacht-*`, nie `guc-*` (das sind die Images des Staging, ein Bau mit gleichem Tag überschreibt sie).
  Keine festen `container_name`. Dienste sprechen im Stack über Dienstnamen und Container-Ports (`db:3306`, `world:7878`),
  nie über Host-Ports. Host-Ports nur veröffentlichen, wo ein Mensch oder der Spiel-Client sie braucht, und immer per Variable.
- **Compose nur aus diesem Ordner** starten (`docker compose …` im Projektordner), sonst falscher Projektname.
- **SOAP:** Befehle an die Welt laufen über den Dienst `soap-api` (REST/JSON), in PHP über `sw_soap()`. Nur dieser Dienst kennt
  das SOAP-Passwort. Neue Befehle: dort freigeben, nicht im Aufrufer.
- **Keine Blizzard-Inhalte im Git:** Die Welt-Daten (`daten/welt/…`: DBC, Maps, vmaps, mmaps, Cameras) liegen lokal im Projekt, sind aber per `.gitignore`
  ausgeschlossen und dürfen nie committet werden (vor jedem Commit `git status` prüfen). Sonst gilt: keine Karten-/UI-Bilder aus dem Spiel, keine `.mpq`, `.dll`, `.exe`, keine DBC/Maps/vmaps/mmaps,
  keine geänderten Blizzard-Dateien (z. B. GlueXML). Eigene Addons, Bilder und Texte sind erlaubt.
- **Datenbank:** Änderungen nur als SQL-Datei in `server/sql/…`, nie per Hand in einer laufenden DB. Welt-Daten kommen später (Phase 3).
- **Shell:** Skripte mit `set -euo pipefail`; am Ende von Funktionen `if …; then …; fi` statt `[ … ] && …` (sonst bricht `set -e` still ab).
  Auf dem Mac läuft zsh: in Befehlszeilen `${n}:latest` schreiben, nie `$n:latest` (zsh-Modifikator `:l`).
- **Python-Werkzeuge:** mit `python3 -I` starten; eigene Tests laden das Modul über einen `sys.path`-Eintrag.
- **Prüfen:** Jedes Testziel einzeln mit eigenem Merkmal. „Läuft“ erst sagen, wenn das Merkmal gesehen wurde (Container `healthy`, Antwortcode,
  Testausgabe). Mounts, die auf `/Volumes` zeigen, können in Docker Desktop scheitern: frische Installationen nehmen benannte Volumes.

## Nur bei Bedarf lesen (nicht vorab, nicht per `@`)

| Aufgabe | Datei |
|---|---|
| Aufbau, wer redet mit wem, Ports | `.claude/docs/struktur.md` |
| Bauen, Neustarten, Prüfen, Fallen beim Bau | `.claude/docs/bauen.md` |
| SOAP-Vermittler, Endpunkte, Umstellung der Aufrufer | `.claude/docs/soap-api.md` |
| Einrichtungsassistent, Schlüssel, Phasenplan (lokal → GitHub → Hetzner) | `.claude/docs/einrichtung.md` |
| Offene Punkte und Entscheidungen | `.claude/docs/offen.md` |
| Torwache (Host-Helfer), Umzug der Docker-Skripte | `.claude/docs/host-helfer.md` |

Ändert sich etwas Dauerhaftes (Regel, Falle, Entscheidung), dort nachtragen, nicht hier. Diese Datei bleibt unter 200 Zeilen (Verweise zählen nicht).

## Projektthemen

### Phasenplan
1. **Lokal, ohne GitHub** (jetzt): sauberer Ordner, `docker compose up` baut und startet alles, Welt-Daten fehlen noch.
2. **GitHub + ghcr:** Images aus ghcr statt Bau, noch ohne Welt-Daten.
3. **Welt-Daten von Hetzner:** Asset-Server prüft den Einladungsschlüssel, der auch den Einrichtungsassistenten freischaltet.

### SOAP-Wrapper (läuft Schritt für Schritt)
Dienst `dienste/soap-api` fertig und getestet. Aufrufer-Umstellung in dieser Reihenfolge, je Schritt einzeln prüfen:
`serverstatus.php` (Code fertig, Test gegen Vermittler offen) → `tickets.php` → `botpost.php` → `erweiterung.php`/`aufgaben.php` →
`sw-zeitung`/`sw-register` → Dashboard zuletzt. Ohne `SW_SOAP_API_KEY` bleibt der alte Weg über acore-cms aktiv.

### Verwalter (Anfang gebaut, getestet)
Dienst `dienste/verwalter` (Python, REST/JSON, kein Host-Port, Schlüssel `SW_VERWALTER_KEY`): Zeitplan mit Schalter und Protokoll je Lauf
(`GET /zeitplan`, `POST /zeitplan/<name>`, `GET /lauf`), Aufbewahrung alter Sicherungen/Nullpunkte, Plattenwarnung, Client-Neustart
(`POST /clients/neustart`). Neue Aufgaben nur dort in `JOBS` eintragen. Docker-Aufräumen bleibt manuell (kein Selbstläufer). Die Docker-
Skripte aus `werkzeuge/` ziehen wir schrittweise hinein (Plan: `.claude/docs/host-helfer.md`); übrig bleiben nur Entwickler-Werkzeuge.
Schon drin: `erweiterung` (Zeitalterwechsel ohne Docker, siehe `.claude/docs/offen.md`), `charnews` (holt /charnews → `daten/einstellungen/version.html`, die Welt verweist beim Start darauf; Verwalter steht dafür in `front` und `back`).
Container-Eingriffe (stoppen/starten/neustarten) macht nur der Container `torwache` (kein Netz, feste Liste, signierte Aufträge); der Verwalter ruft `torwache(befehl, dienst, absender)` bzw. `POST /dienste/<dienst>/<befehl>`. Neue Befehle nur in `ERLAUBT` der Torwache.
`cms-takt` (stößt jede Minute den WP-Cron der Website an, statt Schleife in `cms/init.sh`; 502/503 beim Start sind kein Fehler). `erweiterung` (Zeitalterwechsel: Countdown läuft ohne Zeitplan-Sperre, ab der Sicherung hält der Wechsel sie; neue TBC-Bot-Konten über `SW_BOT_KONTEN_PLUS` in `daten/einstellungen/env`, die Welt hebt `RandomBotAccountCount` einmal je `SW_PHASE_SEIT` an – `server/sw: setup_konten_plus`). `sicherung` (täglich, Datenbanken über das Netz nach `daten/sicherungen/db-<Zeit>/`, eine .sql.gz je Datenbank, ~20 MB; nicht enthalten: Welt-Grunddaten, Volumes der Website/KI-Begleiter; Aufbewahrung räumt nach 14 Tagen auf). `almanach` (erzeugt Quest-/Gegenstands-/Gegner-/Gebietsseiten aus Welt-DB + Rohdaten `daten/wowhead|wdb-lore|wdb-wiki` nach `sw_wdb_seite`/`sw_wdb_web`; Skript `dienste/verwalter/almanach/wdb_seiten.py`, höchstens alle 7 Tage; danach zieht `wissen-index` nach; ~1 min). `wissen-index` (baut täglich den Index für „Fragt Cain“ aus der Welt-DB, prüft ihn mit Goldfragen, ersetzt den alten erst nach bestandener Probe; Skripte in `dienste/verwalter/wissen/`, Ergebnis `daten/wissen/`). Mit Almanach liegt Treffer@8 bei ~89 % (ohne ~78 %).

### Geheimnisse (`init`, gebaut und getestet)
Der Einmal-Dienst `dienste/init` erzeugt beim ersten Start alle Passwörter und Schlüssel (Speicher `geheimnisse.json` im Volume `geheim`, je Geheimnis
`aktuell`/`vorher`/`seit` als Grundlage für spätere Rotation) und verteilt sie dienstweise: Jeder Dienst bindet nur seinen Unterordner ein
(`/geheim/env`, compose `subpath`) und lädt ihn im Entrypoint (`if [ -f /geheim/env ]; then set -a; . /geheim/env; set +a; fi`). Offizielle Images
(mysql, wordpress) lesen `*_FILE`. Neue Geheimnisse: in `init.py` unter `GEHEIMNISSE` und `DIENSTE` eintragen, nie in `.env` oder `compose.yaml`.
Ein Wert aus `.env` gilt nur bei der Erstellung; vorhandene Werte überschreibt `init` nie (die DB kennt sie). Einrichtungsschlüssel: `docker compose logs init`.
Rotation (optional, standardmäßig aus) kommt in den `verwalter`: neue Werte schreiben, Gegenstelle anpassen (`ALTER USER`), Dienste neu starten.

### Einrichtung (erste Hälfte gebaut und getestet)
Ablauf nach `docker compose up` auf frischem System: `init` erzeugt den Einrichtungsschlüssel und legt `daten/nullpunkt/auftraege/einrichtung.offen` an (nur die Prüfsumme);
die Website zeigt dann den Assistenten (`dienste/cms/sw-einrichtung.php`), die Welt wartet im Entrypoint („Die Welt wartet auf den Einrichtungsassistenten“, keine Bots),
und die Seite `http://127.0.0.1:8099` (`dienste/willkommen`, nur lokal) zeigt den Schlüssel. Auf einem entfernten Rechner: `docker compose run --rm --no-deps init schluessel`.
Der Assistent nimmt den Schlüssel an (getestet), ein falscher wird abgewiesen.
**Abschluss („Fertig“) gebaut:** Der Verwalter führt die Aufgabe `einrichtung-ausfuehren` aus (`dienste/verwalter/einrichtung.py`): Schlüssel prüfen, Einstellungen anwenden, `einrichtung.offen` entfernen und `einrichtung.fertig` anlegen (die Welt startet dann), Fortschritt in `<id>.status`. Verwalter-Tests grün (72 + 21 + 9, 16.12.). **Gesamtlauf auf frischem Stack mit Welt geprüft (16.12.: Assistent → Fertig → Welt startet).** Offen: Startzeitalter-Wechsel (`erweiterung`) ist ein eigenes Stück.

### Schankraum (Chat aus Stoat, Profil `schankraum`, übernommen und teilgetestet)
17 Dienste in `compose.yaml` unter dem Profil `schankraum` (Mongo, Valkey, RabbitMQ, S3, LiveKit, API, Events, Autumn, January, Crond, Pushd, Voice, Web, Abgleich, Brücke, ClamAV), Quellen/Patches/Skripte in `dienste/schankraum/`,
Caddy-Wege in `dienste/web/schankraum.caddy`, Seiten im CMS (`features/schankraum-*.php`), Spielmodul `mod-sw-schankraum`. Geheimnisse erzeugt `init` (nie in `.env`): je Dienst eine Datei `daten/schankraum/geheim-*.env`
(`env_file`, ohne Anführungszeichen), weil die Stoat-Images keine Shell haben. Starten: nichts von Hand, siehe „Schankraum einschalten“ (Images `ghcr.io/0b-ivan/sw-schankraum-api/-voice/-web`, von der CI gebaut; eigener Bau mit `bau.sh web|backend` und `SW_SCHANKRAUM_API`/`_VOICE`/`_WEB_BILD` in `.env`).
Medien-Portbereich einstellbar (`SW_SCHANKRAUM_RTC_VON/BIS`, Vorgabe 51000–51100; auf dem Mac war 51014/udp belegt).
Geprüft (16.12., frischer Stack, Einrichtung bis „Fertig“, Port 18080): alle Dienste laufen, Caddy-Wege (API, WebSocket 101, Autumn, January, LiveKit), Anmeldung über die Website (Ausweis-Tor), Kanäle, Mitglieder und Chat, Abgleich (läuft nur mit `front` und `back`).
**Noch nicht geprüft:** Sprache/Video (UDP-Medienpfad), Upload über Autumn mit ClamAV, Brücke zum Spielchat (aus, bis `einstellungen.json` sie einschaltet; braucht Spielclient). Das Web-Image (Tag in `SW_SCHANKRAUM_WEB`, jetzt `c51`) nimmt die Adresse zur Laufzeit aus `SW_SCHANKRAUM_URL`; bei einem Port ≠ 80 rechnet der Client sie auf die Seitenadresse um (Patch 0030), die API meldet weiter `http://127.0.0.1/…`. Wer das Skript ändert: Browser-Cache leeren, der Dateiname bleibt gleich.
`grundgeruest.py` nutzt im Host-Modus `docker compose exec` (Tor-Geheimnis aus `daten/schankraum/geheim-tor.env`; der API-Teil vom Mac geht direkt an `127.0.0.1:80` und ist nur mit Port 80 geprüft/nutzbar). Offen: Autumn meldet harmlose OpenTelemetry-Fehler und beim Start einmal ClamAV-Ping-Wiederholungen.

### Version (zentral)
Die Silberwacht-Version steht nur in der Datei `VERSION` im Projektstamm (Format `2.0`). Compose bindet sie als `/VERSION` ein: Website (`sw_silberwacht_version()` in `dienste/cms/sw-download.php`,
Kopfzeile `Silberwacht {version}`, Charakterauswahl-Neuigkeiten), Spielserver (`BreakingNews.Title` und `version.html` setzt `server/entrypoint.sh` beim Start). Nie eine Versionsnummer fest in Texte schreiben,
nur `{version}` bzw. die Funktion nutzen. Changelog-Einträge sind Verlauf und bleiben. Offen: Der Arbeitsbrett-Knopf „Version festlegen“ (`features/aufgaben.php`, Option `sw_version`) greift nur, wenn `VERSION` fehlt.
Neue Version: `VERSION` ändern, `docker compose up -d` (CMS und Server lesen sie beim Start).

### Kartenkacheln
`daten/karten-kacheln` (aus dem Staging kopiert, 319 MB, wie die Welt-Daten aus Spielmaterial abgeleitet und nur lokal, nie im Git) füllt die Weltkarte; ohne sie ist der Kartengrund leer.

### Website prüfen (nicht raten)
`node werkzeuge/seitenpruefung.mjs [Adresse] [--max=40]` öffnet Seiten in echtem Chrome, folgt Links und meldet jede 404/Konsolenfehler (Gastsicht, Exit 1 bei Funden).
Angemeldet: `--cookie=NAME=WERT` (Cookie per `docker compose exec -T cms wp --allow-root eval` mit `WP_Session_Tokens` + `wp_generate_auth_cookie`), Bild: `--bild=datei.png --pfad=/seite/`,
Klick vorher: `--klick=SELEKTOR`. Vor „fertig“ melden: Gast- und Admin-Sicht prüfen und das Bild ansehen. Viele Seiten hintereinander lösen beim Chat HTTP 429 aus (alle Anfragen kommen von einer Docker-Adresse).
Nach `docker compose up -d --build <dienst>` erzeugt Compose den Container nicht immer neu: `docker compose up -d --force-recreate --no-deps <dienst>` und die Dateien im Container prüfen.
Caddyfile-Änderungen brauchen `docker compose restart web` (Admin-Schnittstelle ist aus, `caddy reload` geht nicht).

### Beschlüsse aus dem Architektur-Review (15.12.)
- **Verwalter und Docker:** jetzt kein `docker.sock`; Dateiaufträge, später Socket-Proxy mit Freigabeliste (Start/Stop/Restart). Rohes Socket nie.
- **Ein Einrichtungscode:** nur der `init`-Schlüssel. Nie ins Log, nur auf der lokalen Willkommensseite (127.0.0.1) und per `exec`. Der Host-Code entfällt.
- **Zwei Netze:** öffentlich (web, cms, register, map, dashboard) und intern (db, world, auth, redis, verwalter, soap-api); Redis mit von `init` erzeugtem Passwort.
- **Sicherheits-Block nach dem ersten Welt-Start:** `env_file` aus `x-server` entfernen, Spielserver nicht als MySQL-root, `db-users` mit Exit ≠ 0 bei Fehler,
  Schlüssel nicht loggen, Web-Ports Vorgabe 127.0.0.1, automatische Sicherungs-Löschung standardmäßig aus, Hintergrundschleifen (CMS-Zeitplaner, Dashboard-Agent) in den Verwalter,
  `init` verweigert Neuerzeugung, wenn das DB-Volume existiert, der Speicher aber fehlt.

### Stand: erster Welt-Start gelungen (15.12.)
`docker compose up` auf leerer Datenbank: `init` → `db` → `db-setup` (offizielles `dbimport`, danach unsere SQL-Korrekturen und der Realm-Eintrag) → `db-users` → `auth` → `world`.
Ergebnis: Realm „Silberwacht“ auf 8085, 97 Bots aktiv, SOAP-Befehl über `soap-api` an die echte Welt geprüft. Der Verwalter legt das SOAP-Spielkonto an (Aufgabe `soap-konto`).
Fallen, die der erste Start aufgedeckt hat (nicht wieder einbauen):
- Vorbereitungs-SQL darf nie Tabellen in einer leeren Spiel-Datenbank anlegen, bevor `dbimport` lief (der Server hält sie sonst für „nicht leer“).
- Modul-SQL wird nach Dateinamen angewendet: Basisdateien brauchen ein führendes Datum (`2026_01_01_00_…`), sonst laufen Updates davor. Unsere Module liefern ihre Tabellen als `data/sql/db-*/base/…` mit, Lua und andere Module lesen sie früher, als `OnStartup` sie anlegt.
- Spielkonto-Passwörter höchstens 16 Zeichen (AzerothCore lehnt längere bei der Prüfung ab); `init` begrenzt `SW_SOAP_PASS` darauf.
- Der Staging-Export per `git archive` verlor Dateien unter `data/` (dort ignoriert). Neue Quellen nur aus dem Arbeitsbaum prüfen, nicht aus HEAD.
- MariaDB-Alpine-Client kann MySQL 8.4 nicht anmelden (kein `caching_sha2_password`); der Verwalter nutzt `python:3.13-slim` mit dem Debian-Client.

### Frische Installation testen (ohne den laufenden Stack anzufassen)
Kopie ohne `daten/` in einen Nachbarordner (`rsync -a --exclude=/daten/ ./ ../_test-frisch/`), dort `.env` mit `COMPOSE_PROJECT_NAME=swtest` und eigenen Ports (`SW_WEB_PORT`, `SW_AUTH_PORT`, `SW_WORLD_PORT`, `SW_VOICE_PORT`, `SW_WILLKOMMEN_PORT`, …), `docker compose up -d`, Schlüssel mit `docker compose run --rm --no-deps init schluessel` (4 Blöcke), danach den Assistenten durchspielen; zum Schluss `docker compose down -v`. Ohne `daten/` fehlen Icons, Kacheln und zam3d (404 sind dort erwartet). Zwischen zwei Läufen die Ordner `daten/einstellungen` und `daten/nullpunkt` mit `rm -rf` + `mkdir -p` neu anlegen (nicht einzelne Dateien löschen: Docker Desktop hält sonst veraltete Einträge, db-setup bricht mit „No such file“ ab).

### Wissensdatenbank-Artikel (eigene Fassung)
Die Git-Fassung `server/lua_scripts/Wissensdatenbank/Artikel.lua` ist nur lesbar eingebunden. Die Website bearbeitet ihre Kopie in `daten/wissen-artikel/Artikel.lua` (beim ersten Zugriff aus der Git-Fassung angelegt); das Spiel nimmt sie, wenn vorhanden (`Wissensdatenbank.lua`, Pfad `/sw/wdb-artikel`). Neue Standard-Artikel aus einem Update kommen erst mit `docker compose exec cms wp sw-wissen standard` an (ersetzt die eigene Fassung, die alte liegt in `uploads/sw-wissen`). `server/konfig` ist für das Dashboard nur lesbar.

### Netze und Ports
- Zwei Netze in `compose.yaml`: `front` (Webdienst + alles, was Caddy anspricht), `back` (DB, Redis, Welt, intern). Jeder Dienst braucht eine Zeile `networks:` – sonst landet er im Standardnetz und findet seine Partner nicht (so blieb `schankraum-buckets` hängen).
- Von außen offen: Web 80/8090 (Playermap)/8092 (Registrierung), Welt 8085, Auth 3724. Die Admin-Oberfläche (8091) bindet standardmäßig nur an 127.0.0.1 (`SW_ADMIN_BIND=0.0.0.0` fürs LAN). Registrierung (8092) und Playermap (8090) binden ebenfalls nur lokal (`SW_REGISTER_BIND`, `SW_MAP_BIND`). Healthchecks in Docker: cms, web, register, map, dashboard, auth, soap-api, verwalter, db, redis, world (gesund, solange sie auf den Assistenten wartet), Schankraum: db, rabbit, clamav, valkey, livekit, web. Die Rust-Dienste des Schankraums haben keine Shell im Image: die Verwalter-Aufgabe `dienste` prüft sie (und Welt/Auth) über das Netz und meldet nur Wechsel.
- **Schankraum einschalten (ohne Handgriff):** Kein Profil mehr: `docker compose up` legt alle Schankraum-Dienste an (Images aus ghcr). Sie warten im Leerlauf in `dienste/schankraum/lade-env.sh` auf das Signal `daten/schankraum/signal/an` (Mongo, RabbitMQ, S3, ClamAV und die Rust-Dienste; Valkey und die Web-App laufen immer). Die Verwalter-Aufgabe `schankraum` (jede Minute, mit Schalter) legt es an, sobald die Einrichtung fertig ist, die Geheimnisse da sind und der Schalter der Website (Option `sw_sw_state`, Eintrag `schankraum`) nicht „aus“ steht; im Assistenten ist das das Häkchen „Schankraum“. Ausschalten entfernt das Signal, laufende Container bleiben bis zum nächsten Start an. Die Gesundheitsprüfungen von Mongo, RabbitMQ und ClamAV bestehen im Wartezustand (sonst blockiert `up`). Von Hand: `touch daten/schankraum/signal/an`. Die Geheimnisse lesen die Dienste beim START aus `daten/schankraum/` (`lade-env.sh`, wartet bis zu 2 Minuten auf die Datei von `init`; Rust-Dienste ohne Shell bekommen ein statisches busybox aus dem Volume `schankraum-werkzeug`), CMS und Dashboard lesen sie bei Bedarf (`sw_sr_env()`, `envLesen()`), `env_file` gibt es dafür nirgends mehr. `werkzeuge/zuruecksetzen.sh` legt `daten/schankraum` samt Signal beiseite.
- Noch offen: Redis-Passwort (braucht Welt-Neubau, mit dem nächsten gebündelten Bau).

- Docker-Skripte in `werkzeuge/` auf Verwalter + Torwache umstellen (Plan und Etappen: `.claude/docs/host-helfer.md`); sie lesen das DB-Passwort noch aus `.env`.
- Host-Skripte mit festen Container-Namen umstellen (`vm-import`, `db-import`, `mac-export`, `sw-wissen-bauen`, `sw-nachtneustart`, …); sie lesen das DB-Passwort noch aus `.env`.
- Die Welt startet sofort mit Bots; laut Einrichtungsplan soll sie bis „Fertig“ aus bleiben (Entscheidung zum Mechanismus steht aus).
- Aus dem Staging fehlend: `tools/roads/roads.txt` (Navi läuft ohne Straßennetz), Welt-NPCs 700001–700004 für die „Der Wanderer“-Lua-Skripte, AHBot-Konto/-Charaktere.
- Client-Kompatibilität nach der Umbenennung (Addon-Namen `SW_Editor` usw. gegen die Client-DLL) prüfen.
- Staging-Dumps passen wegen `sw_*`-Tabellen nicht mehr; der Werkzustand muss umbenannt neu erzeugt werden.
- Lore-/Wissenstexte (`server/i18n`, `sql/world/*wissen-karten*`) auf Blizzard-Inhalt prüfen lassen.
