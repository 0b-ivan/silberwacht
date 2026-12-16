# Playermap (Web-Karte der Online-Spieler), gleicher Stand wie bei ./sw-pb map
FROM php:8.3-cli
ARG PM_SHA=7faa67d2ab64fe85166451117d0043b9c207f831
RUN echo 'Acquire::Retries "5"; Acquire::http::Timeout "30";' > /etc/apt/apt.conf.d/80-wiederholen   # Mirror-Aussetzer in der CI
RUN apt-get update && apt-get install -y --no-install-recommends curl ca-certificates \
 && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-install mysqli \
 && mkdir /app \
 && curl -fsSL "https://github.com/azerothcore/playermap/archive/$PM_SHA.tar.gz" | tar xz --strip-components=1 -C /app
COPY --chmod=755 entrypoint.sh /usr/local/bin/playermap-entrypoint
WORKDIR /app
ENTRYPOINT ["playermap-entrypoint"]
