# SOAP-Vermittler (`dienste/soap-api`)

Python, nur Standardbibliothek, im Stack unter `http://soap-api:8080`, kein Host-Port. Spricht SOAP mit `world:7878` (Benutzer/Passwort aus `SW_SOAP_USER`/`SW_SOAP_PASS`).
Aufrufer authentisieren sich mit `Authorization: Bearer <SW_SOAP_API_KEY>`; ohne gesetzten Schlüssel ist alles außer `/gesundheit` und `/` gesperrt.

| Endpunkt | Wirkung |
|---|---|
| `GET /gesundheit` | lebt der Vermittler, antwortet die Welt (ohne Schlüssel) |
| `GET /` | Liste der Endpunkte |
| `GET /server` | `server info` |
| `POST /ankuendigung` `{text}` | `announce` |
| `POST /post` `{empfaenger,betreff,text}` | `send mail` (Anführungszeichen entschärft) |
| `POST /neustart` `{sekunden}` | `server restart N` (1–3600, Vorgabe 10); Docker startet die Welt neu, der Entrypoint liest die Phase |
| `POST /halt` `{sekunden}` | `server shutdown N`; nur zusammen mit `/auftraege/welt.halt` sinnvoll (sonst startet Docker sie sofort neu) |
| `POST /speichern` | `saveall` |
| `POST /konten` `{name,passwort}` | `account create` (Name 2–16 Zeichen, kein GM-Recht) |
| `POST /nachladen` `{tabelle}` | `reload <tabelle>` |
| `POST /befehl` `{befehl}` | frei, nur Anfangswörter: `server info`, `event`, `worldstate`, `wareffort`, `kapitel`, `reload`, `ticket`, `announce`, `send mail` |

Abgelehnt: Steuerzeichen/Zeilenumbrüche im Befehl, `server shutdown`, `account set gmlevel` u. a. Fehler als JSON `{ok:false,fehler}`: 401 Schlüssel, 403 nicht freigegeben,
400 Eingabe, 503 Welt nicht erreichbar, 502 Welt meldet Fehler.

## PHP-Seite
`dienste/cms/sw-soap.php` stellt `sw_soap(string $befehl): string` bereit (wirft `RuntimeException`). Mit Option `sw_soap_api_key` (aus `SW_SOAP_API_KEY`, gesetzt von `init.sh`)
läuft der Befehl über `/befehl`; ohne Schlüssel wie bisher über acore-cms (`getServerSoap()->executeCommand`).

## Umstellung der Aufrufer
Alle PHP-Aufrufer gehen über `sw_soap()`: `serverstatus.php`, `tickets.php` (`sw_tk_soap`, dadurch auch `aufgaben.php`, `erweiterung.php`), `botpost.php` (`sw_bp_send`).
`sw-zeitung.php`/`sw-register.php` enthalten keinen eigenen SOAP-Aufruf mehr. Alle Umstellungen sind nur per `php -l` geprüft, ein Test gegen den laufenden Vermittler fehlt noch.
Dashboard: `serverplan/kurzstatus.js` und `ereignisse.js` nutzen `serverplan/soap-vermittler.js`, sobald `SW_SOAP_API_KEY` in `/geheim/env` steht (sonst alter Weg). Image muss neu gebaut werden, ungetestet.
`docker-agent.js` (Konsole, Stopp): mit `SW_SOAP_API_KEY` geht die erste Welt über den Vermittler (`/befehl`, Stopp über `/halt`, mindestens 1 s). Folge: die Konsole nimmt nur die erlaubten Anfangswörter, freie Befehle sind gesperrt. Weitere Welten und der Fall ohne Schlüssel bleiben beim direkten SOAP. `apply.js` hat keinen SOAP-Aufruf.
Neue freie Befehle in `soap_api.py` (`ERLAUBT`) eintragen und in `test_soap_api.py` absichern.
