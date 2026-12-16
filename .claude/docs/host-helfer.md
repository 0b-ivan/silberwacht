# Konzept: Host-Helfer „Torwache“ (entschieden 16.12.: Container, Umsetzung offen)

## Ziel
`werkzeuge/` verliert alle Docker-Skripte. Was Container starten/stoppen muss, läuft über einen winzigen Helfer mit fester Befehlsliste.
Die Logik (wann, was vorher, was danach) bleibt im Verwalter, der weiter kein `docker.sock` hat.

## Grundidee: dumme Wache, kluger Verwalter
- **Torwache** = eigener Container im Stack (startet mit `docker compose up`, auf Mac/Linux/Windows gleich, nichts auf dem Host zu installieren).
  Python-Standardbibliothek, spricht die Docker-Engine-API über den Socket (kein Docker-CLI, kein Compose im Container).
- **Kein Netz** (`network_mode: none`): Sie ist von nirgends erreichbar. Einziger Eingang: Auftragsdateien in `daten/torwache/auftraege/`.
- **Feste Befehlsliste im Code**, keine freien Argumente:
  | Befehl | Erlaubt für |
  |---|---|
  | `stoppen`, `starten`, `neustarten` | world, auth, cms, web, dashboard, map, register, db (db nur stoppen/starten für kalte Sicherung) |
  | `wp <rezept>` | nur benannte WP-CLI-Rezepte im Code (z. B. `cache-leeren`, `adresse-setzen`), nie freie Befehle |
  Container werden nur über die Labels `com.docker.compose.project=<eigenes Projekt>` + `service=<name>` gefunden, nie über Namen
  (damit sind `sw-cms`, `stg-*`, `wow-01` erledigt). Fremde Projekte (Staging) sind unerreichbar.
- **Zustand nach außen:** alle 10 s `daten/torwache/zustand.json` (je Dienst: läuft/gesund/Neustarts). Nur lesen, kein Eingriff.
- **Protokoll:** jede Ausführung eine Zeile in `daten/torwache/protokoll.log` (Zeit, Auftrags-ID, Absender, Befehl, Ergebnis) plus `<id>.ergebnis`.
- **Signatur:** jeder Auftrag trägt eine HMAC mit einem von `init` erzeugten Schlüssel, den nur Verwalter und Torwache kennen. Ungültig → verworfen + Logzeile.

## Was wohin wandert
| Heute (`werkzeuge/`) | Künftig |
|---|---|
| `sw-weltwaechter.sh` (Schleife 5 s) | Neustart bei Absturz macht Docker selbst (`restart: unless-stopped`). Wartungsseite bei Ausfall + Neustart bei „unhealthy“ = Verwalter-Aufgabe `waechter` (liest `zustand.json`, schickt `neustarten`), mit Schalter |
| `sw-nachtneustart.sh` | Verwalter-Aufgabe `nachtneustart`: Ansage über soap-api → Sicherung (gibt es) → `neustarten world` |
| `sw-nullpunkt.sh` | Verwalter `nullpunkt sichern/zurück`: DB über das Netz (wie `sicherung`), Volumes cms/pbc im Verwalter eingebunden, dazwischen `stoppen`/`starten` |
| `sw-stunde-null.sh`, `sw-tabularasa.sh` | Verwalter: DB-Arbeit über das Netz, Dateien in eingebundenen Volumes, WP über `wp <rezept>`. Der Auftragsläufer entfällt, der Verwalter liest die Website-Aufträge ohnehin |
| `sw-erweiterung.sh` | schon im Verwalter (`erweiterung`); Rest (`neubeginn`) dorthin |
| `sw-wartung.sh` | Verwalter (Caddy-Zustandsdateien liegen in `daten/`), CMS-Neustart über `neustarten cms` |
| `soap.sh` | entfällt (soap-api) |
| `sw-client-neustart.sh` | entfällt (Verwalter `POST /clients/neustart` gibt es) |
| `sw-weltwissen-altlasten.sh` | Verwalter-Aufgabe, ohne Zeitplan (nur auf Knopfdruck) |
| `sw-images-aufraeumen.sh` | bleibt manuell (Beschluss), ohne festen Namen; braucht keinen Helfer |
| `mac-export.sh`, `vm-import.sh`, `db-import.sh`, `staging-auftraege.sh` | gelöscht 16.12. (Umzug künftig über Nullpunkt sichern/zurück) |

## Ehrliche Grenzen
- Wer die Torwache übernimmt, hat das Socket (= root auf dem Host). Abgesichert durch: kein Netz, kein Shell-Aufruf, feste Liste,
  Signatur, nur eigenes Projekt. Ein fertiger Socket-Proxy (z. B. Tecnativa) wäre nicht enger: dessen Freigaben erlauben auch `create`.
- `wp <rezept>` braucht `exec` in den CMS-Container; das ist der breiteste Befehl, deshalb nur feste Rezepte.

## Umsetzung in Etappen (je einzeln testbar in einer Testkopie)
1. **Erledigt 16.12.** Torwache (`dienste/torwache`, Tests `test_torwache.py`) mit `zustand.json` + `neustarten/stoppen/starten`, Verwalter
   `torwache()` + `GET /dienste`, `POST /dienste/<dienst>/<befehl>`, Schlüssel `SW_TORWACHE_KEY` aus `init`. In Testkopie geprüft (echter
   Neustart, db/torwache abgewiesen). Falle: `soap-api` reagiert nicht auf SIGTERM, Neustart wartet die vollen 60 s.
2. **Erledigt 16.12.** `dienste/verwalter/plan.py`, Aufgaben `neustart-plan` und `waechter` (alle 10 s, eigener Faden und eigene Sperre;
   derselbe Fehler steht nur einmal im Protokoll). Herunterfahren = Ansage über soap-api, dann `stoppen world` (bleibt aus), Start = `starten world`.
   Wartungszustand in `daten/wartung` (Caddy `/srv/wartung-zustand`), Tabellen `sw_plan_*` legt `db-users` an (`dienste/datenbank/dashboard.sql`).
   Mit echter Welt geprüft: geplanter Neustart, Herunterfahren + Start, Wartungsseite an und aus. Absturz-Fall nur im Unittest.
   Nicht übernommen: Nachtsicherung per Nullpunkt (kommt mit Etappe 3), Nachtspuk (Staging-Testwerkzeug).
3. Nullpunkt sichern/zurück, dann Stunde null + Einrichtungs-Abschluss, dann Tabula rasa/Wartung.
4. Restliche Skripte nach Entscheidung.
