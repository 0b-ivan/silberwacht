# Admin-UI: Kitzunu/Dashboard (Node, MIT). Backend + eigener Docker-Agent (statt serverAgent.js),
# das gebaute Frontend liefert der web-Container (Caddy) aus.
ARG DASH_SHA=6c28a5ba93407e88c8dc95634e271c85fb7ecc47

FROM node:22-bookworm-slim AS build
ARG DASH_SHA
RUN echo 'Acquire::Retries "5"; Acquire::http::Timeout "30";' > /etc/apt/apt.conf.d/80-wiederholen   # Mirror-Aussetzer in der CI
RUN apt-get update && apt-get install -y --no-install-recommends curl ca-certificates \
 && rm -rf /var/lib/apt/lists/*
WORKDIR /app
RUN curl -fsSL "https://github.com/Kitzunu/Dashboard/archive/$DASH_SHA.tar.gz" | tar xz --strip-components=1
# Seite "Live Map" (Weltkarte, Playermap 2.0) + Route /api/livemap
COPY livemap /tmp/livemap
RUN node /tmp/livemap/apply.js /app
# Silberwacht: Seiten Neustart-Plan und Sicherungen, Docker-Anpassungen (Details: serverplan/apply.js)
COPY serverplan /tmp/serverplan
RUN node /tmp/serverplan/apply.js /app
# Upstream-Seiten auf Deutsch (Wörterbuch, nur sichtbare Texte; SW-215)
COPY deutsch /tmp/deutsch
RUN node /tmp/deutsch/uebersetzen.js /app/frontend/src
# Frontend unter /verwaltung/ (Website hinter WordPress-Login und :8091/verwaltung/), API und Socket.IO über
# denselben Origin (Caddy leitet /verwaltung/api, /verwaltung/socket.io weiter) statt fest über <host>:3001.
COPY subpath.js /tmp/subpath.js
RUN node /tmp/subpath.js /app \
 && ! grep -n ':3001`' frontend/src/api.js frontend/src/socket.js \
 && cd frontend && npm ci --no-audit --no-fund && npm run build \
 && cp -r img dist/img \
 && cd ../backend && npm ci --omit=dev --no-audit --no-fund

# Laufzeit auf Ubuntu wegen MySQL-8-Client (mysqldump/mysql für Backups und Restore; Debian hat nur MariaDB)
FROM ubuntu:24.04
ARG DEBIAN_FRONTEND=noninteractive
RUN echo 'Acquire::Retries "5"; Acquire::http::Timeout "30";' > /etc/apt/apt.conf.d/80-wiederholen   # Mirror-Aussetzer in der CI
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates mysql-client tini \
 && rm -rf /var/lib/apt/lists/*
COPY --from=build /usr/local/bin/node /usr/local/bin/node
COPY --from=build /app/backend /app/backend
COPY --from=build /app/sql /app/sql
COPY --from=build /app/changelog.md /app/LICENSE /app/
COPY --from=build /app/frontend/dist /app/frontend/dist
COPY docker-agent.js /app/docker-agent.js
COPY --chmod=755 entrypoint.sh /usr/local/bin/dashboard-entrypoint
RUN node --version && node --check /app/docker-agent.js
WORKDIR /app
EXPOSE 3001
ENTRYPOINT ["tini", "--", "dashboard-entrypoint"]
