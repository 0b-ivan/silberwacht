# Offene Punkte und Entscheidungen

## Entschieden (15.12.2026)
- Struktur: `server/ dienste/ client/ werkzeuge/ daten/`, deutsche Namen. Projekt bleibt clean bis GitHub läuft; Board dort, Tickets dann aufnehmen.
- SOAP-Wrapper in Python, REST/JSON (kein GraphQL), Aufrufer schrittweise.
- `guc` → `sw` überall (Ausnahme Cache-IDs). Eine Namenskollision aufgelöst: `guc_gv_ctx` → `sw_gv_kontext`.
- Keine Blizzard-Inhalte; Welt-Daten kommen in Phase 3.
- Bilder (Betreiber, 16.12.): alles ins Git, also `client/**/*.tga` (Kapitel in morpheus.ttf, Glut, Wissensdatenbank), `dienste/cms/shop-images`
  (KI-Bild + MPQ-Symbol als Plakette, `tools/shop_art.py`), Kartensymbole der Livemap, `theme-sw/assets` samt Wappen „WoW“ und Fraktionsbannern.
  Der Scan vor dem Commit darf diese Dateien nicht als Blizzard-Inhalt melden. Schriften Fira/Vollkorn (OFL): Lizenzdatei beilegen.
- `daten/wowhead` (1,5 GB, 64k Dateien) nicht ins Git, sondern als Release-Paket (tar.zst, GitHub-Release); der Verwalter lädt es vor dem ersten
  Almanach-Lauf (offen, Phase 2). `wdb-lore`/`wdb-wiki` (8 MB) bleiben im Git.

## Phase 2 (Stand 16.12.)
- Git lokal angelegt, erster Commit 4129f40, kein Push. Repo wird öffentlich (ARM-Runner gratis, ghcr ohne Anmeldung); Besitzer/Name offen.
- Vor jedem Commit `werkzeuge/git-pruefen.sh` (CI: `--alle`). `.gitattributes`: `*.patch -text` (CRLF in Upstream-Patches bleibt).
- `.github/workflows/images.yml`: 8 Dienste per QEMU, Server + Schankraum nativ je Architektur, dann zusammenführen. Ungetestet (kein Repo).
- Erst wenn die Images in ghcr liegen: `compose.yaml` auf `ghcr.io/<besitzer>/…` (mit `build:` als Rückfall), Schankraum-Profil entfernen,
  Schankraum-Dienste warten auf ein Flag in `daten/einstellungen` (Assistent). Vorher würde ein frisches `up` an fehlenden Images scheitern.

## Offen
- Dashboard-Image ist neu gebaut (16.12., mit `soap-vermittler.js`); Laufzeittest der Seiten steht aus.
- `daten/wartung`: init setzt 0777 bei jedem Lauf (16.12., Test grün); auf Linux-Host noch nicht probiert.
- Ergebnis des Server-Baus nach der Umbenennung (Patches anwendbar? Kompiliert?).
- SOAP-Umstellung (alle Aufrufer, siehe soap-api.md): 16.12. gegen laufende Welt geprüft: Dashboard-Modul und `sw_soap()` im CMS liefern `server info`/`event activelist`/`ticket list`, `server shutdown` wird abgelehnt. Dashboard-Routen kurzstatus/ereignisse/console per Token im Container geprüft; Oberfläche im Browser und Tickets über die Verwaltung nicht. Kurzstatus las `phase.json` am falschen Ort (jetzt `/srv/einstellungen`, behoben).
- Einrichtung (init, willkommen, Verwalter-Container), Host-Skripte umstellen.
- Client: passt die Client-DLL zu `SW_Editor` und Co.? Lore-/Wissenstexte auf Blizzard-Inhalt prüfen. Staging-Dumps passen nicht mehr (Tabellen `sw_*`).

## Zeitalterwechsel (Verwalter-Aufgabe `erweiterung`, gebaut und getestet 16.12.)
- Wartungsseite: `erweiterung.py` schreibt `stand.json`/`modus.json` (art `erweiterung`/`ruecksprung`, quelle `erweiterung`, der Wächter hält still) ab der Sicherung und löscht sie am Ende, auch bei Fehlern. Nur in Tests geprüft.
- Ablauf in `dienste/verwalter/erweiterung.py`: Aufträge `erweiterung-pruefen/-sichern/-wechseln/-zurueck` der Seite Erweiterungswechsel, ohne docker.sock.
  Phase in `daten/einstellungen/env` (`SW_PHASE`), Neustart über `soap-api` `/neustart`, Rücksprung: `/auftraege/welt.halt` hält die Welt im Entrypoint, `/halt`, Einspielen, Redis `cms:*` leeren.
- Website/Client lesen die Phase aus `daten/einstellungen/{phase.txt,bracket.txt,phase.json}` (schreibt `einrichtung.phase_dateien`, Caddy liefert aus). `SW_PHASE` in `.env` gilt nicht mehr.
- Sicherungen des Wechsels: `daten/nullpunkt/vor-<ziel>-<zeit>/` (alle DBs mit ganzer `acore_world`, ~105 MB, „heiß“ mit saveall statt kalt) + `erweiterung.vorher`.
- Offen: `Playerbots.RandomBotAccountCount` beim Wechsel nach TBC (Override liegt in `server/`, der Verwalter schreibt dort nicht); `portal_datei`/`manifest.txt` des Streaming-Clients;
  ein Wechsel mit Countdown hält die Zeitplan-Sperre (andere Aufgaben warten); Redis-Passwort → `cms_cache_leeren` braucht dann AUTH.


## Aufteilung Server / Client (16.12.)
- `client/` ist abgetrennt (git filter-repo, Verlauf erhalten): `Projekte/silberwacht-client`, lokal, noch ohne Remote. Der Server hängt zur Laufzeit nicht am Client.
- Ordner `silberwacht` bleibt so heißen (Compose-Projektname `silberwacht_*`: Netzwerk und Volumes hängen daran).
- Noch nicht im Client-Repo: `accel` (DLL), Mac-Launcher (Fork liegt in `_staging/mac-launcher-src`), `mkupdate.py`/`mkpieces.py` (Streaming-Manifest). Bis dahin verweisen Kommentare im Caddyfile dorthin.
- Remote und Namen auf GitHub offen (zwei Repos). `images.yml` baut nur den Server; der Client braucht keine Images.
- Download: `sw-download.php` nimmt mit Option `sw_dl_repo` / `SW_CLIENT_REPO` (`besitzer/name`) die neuesten Client-Releases (`silberwacht-win.zip`, `-mac.dmg`, `-linux.tar.gz`); Vorrang: eingetragene Adresse, GitHub, lokales Paket. Feld in der Verwaltungsseite fehlt noch (REST kennt `repo`), CMS-Image nicht neu gebaut, nicht getestet. Entscheidung 16.12.: Releases nur mit Eigenem (Launcher, dinput8.dll, Addons); der Launcher lädt die Spieldaten selbst aus dem Stream des Servers (manifest + MPQ-Cache). Entschieden: `Wow.exe` liefert der Stream (Manifest); ein gemeinsamer Launcher für mac/win/linux holt den Minimal-Client und streamt danach wie bisher. Konzept: `silberwacht-client/docs/launcher.md` (Technik offen).

## GitHub und CI (16.12.)
- Repo `0b-ivan/silberwacht` öffentlich, erster Push 16.12. 17:38. `images.yml` läuft bei jedem Push auf main (baut amd64 + arm64; Server und Schankraum nativ je Architektur).
- Erster Lauf: 8 von 9 Diensten grün, `dashboard` scheiterte an `apt-get update` (Mirror). Abhilfe: `Acquire::Retries 5` vor jedem `apt-get update` in allen Dockerfiles.
- Offen: Ergebnis des Serverbaus (Patches nach `guc` → `sw`, Dauer), Schankraum-Bau, ob `compose.yaml` auf `ghcr.io/0b-ivan/…` zeigt (mit `build:` als Rückfall).

## Stream aus der Storage Box (Befund wow-01, 16.12.)
- Original: `wow-01:/srv/guc/repo/data/stream`, 31 GB, 4172 Dateien: `base` 22 GB (Streaming-Teilstücke), `deDE` 2,1 GB, `updates` 834 MB (`manifest.txt` mit 281 Zeilen, `obj/<md5>`), `cinematics` 534 MB, `downloads` 5,0 GB (alte Komplettpakete, mit Launcher-Konzept überflüssig), `launcher` 496 MB (geht nach GitHub-Releases), `tiles*`/`sets*` klein.
- Für die Box nötig: `base`, `deDE`, `updates`, `cinematics`, `tiles*`, `sets*` ≈ 25,5 GB. Nicht: `downloads`, `launcher`.
- Zugang: schreibgeschütztes Unterkonto, nur Ordner `silberwacht-stream`; Hochladen über zweites Unterkonto mit Schreibrecht. Unterkonto `u435995-sub1` (nur lesen, SSH, extern), Schlüssel `~/.ssh/silberwacht-box` (Mac des Betreibers, öffentlich in der Box, privat nie ins Git); Anmeldung und `rsync --list-only` geprüft, Box noch leer.
- Verwalter-Aufgabe `stream` (`stream.py`, Aufträge `stream-holen`/`stream-pruefen`): rsync über SSH Port 23, Manifest erst in Zwischenordner, prüfen (Größe, mit „voll“ md5), dann an den Platz. Werte `SW_STREAM_QUELLE`, `SW_STREAM_PORT`, `SW_STREAM_SCHLUESSEL` in `daten/einstellungen/env`, Schlüssel `daten/einstellungen/stream-box.key`. Tests grün (6 + 93), Image (rsync, openssh-client) noch nicht gebaut. Assistent-Schritt „Spieldaten“ (nach „Dienste“, vor „Zusammenfassung“) gebaut: Quelle/Port/privater Schlüssel eingeben, Auftrag `stream-holen`, Fortschritt mit Neuladen, „ohne Spieldaten weiter“; „Fertig“ verlangt den Schritt. Verwalter übernimmt Quelle und Schlüssel (`stream.uebernehmen`, Schlüssel 0600, Übergabedatei gelöscht). Tests grün (Python 9, PHP-Validierung 11 Fälle), Seite selbst nicht im Browser geprüft, CMS- und Verwalter-Image nicht neu gebaut. Offen: Knopf „Nachholen/Prüfen“ in der Verwaltung, Upload nach der Box, Test echt gegen die Box.
- Fehler behoben (16.12.): Der Assistent schrieb `<id>.einstellungen` mit umask 077 als www-data (uid 33); der Verwalter (nobody, 65534) las sie nicht, `_kv` schluckt den Fehler → Einstellungen des Assistenten wären auf Linux ignoriert worden (auf Docker Desktop für Mac nicht aufgefallen, dort werden Rechte abgeflacht). Jetzt 0644; der Verwalter sollte die Datei nach dem Lauf löschen (nicht geprüft).
- CI-Geschwindigkeit (16.12.): Der erste Lauf baute alles kalt (Server ohne Cache, ccache-Mount auf frischen Runnern leer, über 70 min je Architektur). Jetzt: Job `aenderungen` baut bei Push auf main nur Geändertes (Dienste je Ordner, `server/**`, `dienste/schankraum/**`); Tags, Dispatch und Änderung von `VERSION`/`images.yml` bauen alles. Server mit Layer-Cache in ghcr (`silberwacht-cache:server-<arch>`, mode=max). Nur bei Änderung in `server/` hilft das nicht beim Neukompilieren (ccache-Mount wird nicht exportiert) → eigener Runner mit dauerhaftem Cache wäre der nächste Schritt. Schankraum: nur Pfadfilter, kein Registry-Cache (bau.sh baut mehrere lokale Images aufeinander). Zusammenführen jetzt in zwei Jobs (Server, Schankraum).
