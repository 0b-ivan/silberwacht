# Einrichtung und Phasenplan

## Zielbild
Ordner holen → `docker compose up` (Bau oder Pull) → Browser auf `http://127.0.0.1:<Port>` zeigt den Einrichtungsschlüssel (nur lokal; auf entfernten Rechnern steht er im Log) →
mit dem Schlüssel den Assistenten durchlaufen → „Fertig“ startet die Welt (Tag 1).

## Bestand (aus dem Staging übernommen)
- Assistent: `dienste/cms/sw-einrichtung.php` (Tor, solange eine Datei `einrichtung.offen` liegt; Website kennt nur die Prüfsumme des Codes).
- Host-Seite: `werkzeuge/sw-stunde-null.sh` (`werkzeuge/sw-tabularasa.sh` nimmt Aufträge aus `daten/nullpunkt/auftraege`), `werkzeuge/einrichtung.py`.
- Bis „Fertig“ ist der Weltserver aus (keine Bots, keine Spielzeit, keine Logins).

## Zu bauen
1. Dienst `init`: erzeugt `.env`-Werte (Passwörter, `SW_SOAP_API_KEY`, Einrichtungsschlüssel).
2. Dienst `willkommen`: Seite auf 127.0.0.1 mit dem Schlüssel; verschwindet, sobald der Assistent begonnen hat. (Ein reines `compose up` kann keinen Browser öffnen: URL im Log, optional ein Startskript mit `open`.)
3. Verwalter-Container statt Host-Skripten (braucht `docker.sock`, klein halten, kein Netz nach außen).
4. Host-Skripte von festen Container-Namen auf `docker compose exec <dienst>` umstellen.

## Phasen
1. Lokal, ohne GitHub. 2. GitHub + ghcr (amd64 + arm64, Bau-Cache in der Registry, private Images, `docker login ghcr.io`). 3. Welt-Daten von Hetzner:
Manifest mit SHA-256, fortsetzbarer Download, Asset-Server prüft den Einladungsschlüssel (HMAC), Storage Box nur lesend; Ablage im benannten Volume.
