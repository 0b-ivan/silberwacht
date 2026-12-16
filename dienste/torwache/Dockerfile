# Torwache: einziger Dienst mit Docker-Socket. Läuft als root (die Gruppe des Sockets ist je System anders),
# dafür ohne Netz, ohne Fähigkeiten, mit schreibgeschütztem Dateisystem (compose.yaml).
FROM python:3.13-alpine
COPY torwache.py /
HEALTHCHECK --interval=15s --timeout=3s --start-period=20s CMD python3 -I -c "import os,sys,time; sys.exit(0 if time.time() - os.path.getmtime('/torwache/zustand.json') < 45 else 1)"
CMD ["sh", "-c", "if [ -f /geheim/env ]; then . /geheim/env; fi; exec python3 -u -I /torwache.py"]
