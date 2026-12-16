# Bauen, Starten, Prüfen

- **Vorprüfung ohne Bau:** `docker compose config -q`, `bash -n` für alle `*.sh`/`server/sw`, `python3 -I -m py_compile`, PHP mit
  `docker run --rm -v "$PWD/dienste:/d:ro" --entrypoint php silberwacht-cms:latest -l <datei>`, Tests z. B. `python3 -I dienste/soap-api/test_soap_api.py`.
- **Kleine Dienste:** `docker compose build cms dashboard register map soap-api` (Minuten, gecacht).
- **Server:** `docker compose build world` (auth teilt das Image). Der Bau holt Quellen per git, wendet `server/patches` an, kompiliert mit ccache.
  Dauer: mit Cache-Treffern wenige Minuten, nach Änderung zentraler Header bis ~70 min. Vorher ansagen.
- **BuildKit-Cache** (`guc-ccache`, `guc-quellen`) ist mit dem Staging geteilt; zwei Bauten gleichzeitig vermeiden (`sharing=locked`).
- **Images** heißen `silberwacht-*`. Ein Bau darf nie die Tags `guc-*` des Staging anfassen.
- **Zsh-Falle:** `docker tag $n:latest …` wird als Modifikator gelesen; immer `${n}:latest`.
- **Starten:** nur im Projektordner. Ohne Welt-Daten läuft `world` nicht; Test einzelner Dienste mit `docker compose up -d --no-deps <dienst>`, danach `docker compose down <dienst>`.
