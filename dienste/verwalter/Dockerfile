# Debian statt Alpine: nur der Debian-MariaDB-Client bringt das Anmelde-Plugin von MySQL 8.4 (caching_sha2_password) mit.
FROM python:3.13-slim
RUN echo 'Acquire::Retries "5"; Acquire::http::Timeout "30";' > /etc/apt/apt.conf.d/80-wiederholen   # Mirror-Aussetzer in der CI
RUN apt-get update -qq && apt-get install -y -qq --no-install-recommends default-mysql-client tzdata rsync openssh-client \
 && rm -rf /var/lib/apt/lists/* && mkdir -p /zustand /daten && chmod 777 /zustand
COPY verwalter.py einrichtung.py erweiterung.py plan.py stream.py bildarchiv.py /
COPY wissen /skripte/wissen
COPY almanach /skripte/almanach
ENV SW_WISSEN_SKRIPTE=/skripte/wissen
USER nobody
HEALTHCHECK --interval=15s --timeout=3s --start-period=5s CMD python3 -I -c "import urllib.request,sys; sys.exit(0 if urllib.request.urlopen('http://127.0.0.1:8080/gesundheit', timeout=2).status == 200 else 1)"
CMD ["sh", "-c", ". /geheim/env && exec python3 -u -I /verwalter.py"]
