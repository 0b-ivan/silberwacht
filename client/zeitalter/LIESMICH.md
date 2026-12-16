# Wappen des Zeitalters für Windows und Linux (SW-251)

Gegenstück zum Mac-Launcher (`client/mac`, Patch 0012, SW-243). Der Beschleuniger `client/accel/accel.c`
(`wappen_thread`) liest beim Start das Zeitalter aus `sw-phase.txt`:

| sw-phase.txt beginnt mit | Zeitalter | Datei |
|---|---|---|
| `70` | The Burning Crusade | `zeitalter-tbc` |
| `80` oder `off` | Wrath of the Lich King | `zeitalter-wotlk` |
| alles andere (`1_19`, `60…`) | Classic | `zeitalter-classic` |

- **Fenstericon (Windows und Wine):** `WM_SETICON` mit `Interface\Silberwacht\zeitalter-<z>.ico`. Unter Windows
  zeigen es Taskleiste und Alt-Tab, unter Wine Fensterleiste bzw. Dock. Ein Zeitalterwechsel startet den Client
  ohnehin neu, daher reicht es, das Icon je Start zu setzen. Fehlt die Datei, wartet der Faden, bis der Updater sie
  bringt.
- **Linux-Menüeintrag:** nur unter Wine auf Linux (`wine_get_host_version`) und nur im Linux-Paket (`silberwacht.sh`
  im Spielordner). Geschrieben wird `~/.local/share/applications/silberwacht.desktop`, mit `Exec` auf
  `silberwacht.sh` und `Icon` auf `zeitalter-<z>.png`. Die Datei wird nur neu geschrieben, wenn sie sich ändert.
- `Wow.exe` bleibt unverändert, weil ihre md5 im Updater-Manifest steht.

## Dateien

- `Interface/Silberwacht/zeitalter-{classic,tbc,wotlk}.ico`: 16, 24, 32, 48, 64, 128 (BMP) und 256 (PNG).
- `Interface/Silberwacht/zeitalter-{classic,tbc,wotlk}.png`: 256 px für den Linux-Menüeintrag.
- `ico.swift`: erzeugt beides aus `client/mac/icon/zeitalter/icon-<z>.png` (1024 px, freistehend):
  `swiftc -O -o ico ico.swift && ./ico ../mac/icon/zeitalter/icon-tbc.png Interface/Silberwacht/zeitalter-tbc`

Ausgeliefert wird über das Updater-Manifest (Pfade wie oben, relativ zum Spielordner). Neue Wappen heißt also:
Bilder tauschen, `ico.swift` laufen lassen, Dateien über `mkupdate.py` ins Manifest. Ein neuer Beschleuniger ist
dafür nicht nötig.
