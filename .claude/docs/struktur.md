# Aufbau und Verbindungen

## Dienste (compose.yaml, Projektname `silberwacht`)
| Dienst | Aufgabe | Adresse im Stack | Host-Port (Variable, Vorgabe) |
|---|---|---|---|
| `db` | MySQL 8.4 (acore_auth, acore_characters, acore_world, acore_playerbots, acore_cms) | `db:3306` | `127.0.0.1:${SW_DB_PORT_HOST:-3307}` |
| `db-users` | Einmal-Dienst: legt DB-Benutzer an (`dienste/datenbank/db-users.sh`) | – | – |
| `auth` | Login-Server | `auth:3724` | `${SW_AUTH_PORT:-3724}` |
| `world` | Weltserver, SOAP `7878`, Begleiter-Web `8501` (nur im Netz) | `world:8085` | `${SW_WORLD_PORT:-8085}`, Sprache UDP `${SW_VOICE_PORT:-3724}` |
| `soap-api` | REST-Vermittler vor SOAP | `soap-api:8080` | keiner |
| `cms` | WordPress (PHP-FPM) | `cms:9000` | über `web` |
| `web` | Caddy, einziger Web-Eingang | `web:80` | `${SW_WEB_PORT:-80}`, 8092 Registrierung, 8090 Karte, 8091 Verwaltung (je per Variable) |
| `dashboard` | Verwaltungsoberfläche | `dashboard:3001` | über `web` (8091) |
| `map`, `register`, `redis`, `otel`, `ki` | Karte, Registrierung, Objekt-Cache, Protokollsammler, KI-Weiche (Profil `ki-weiche`) | Dienstname | über `web` |


## Was in den Server-Container gemountet wird
`./server` → `/sw/repo` (siehe `server/entrypoint.sh`); Welt-Daten aus `daten/welt/{dbc,maps,Cameras,vmaps,mmaps}`.
Der Server baut sich aus Quellen (`server/Dockerfile`, Quelle: `server/modules*.lock`, `server/patches`, `server/modules`).

## Ablauf Einstieg
`docker compose up` → db → db-users → auth → world (bricht ohne Welt-Daten ab und startet neu, gewollt bis Phase 3) → web.
