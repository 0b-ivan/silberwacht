# syntax=docker/dockerfile:1.7
# German Unity Core – auth- und worldserver in einem Image.
# Variante pb (Standard): modules.playerbots.lock + patches/ + modules/pb/
# Quellen holt dieselbe Funktion wie bei ./sw-pb build (cmd_sources).

FROM ubuntu:24.04 AS build
ARG DEBIAN_FRONTEND=noninteractive
RUN echo 'Acquire::Retries "5"; Acquire::http::Timeout "30";' > /etc/apt/apt.conf.d/80-wiederholen   # Mirror-Aussetzer in der CI
RUN apt-get update && apt-get install -y --no-install-recommends \
      git ca-certificates rsync cmake ninja-build ccache clang lld llvm \
      libboost-all-dev libmysqlclient-dev libssl-dev libreadline-dev zlib1g-dev libbz2-dev \
      libzmq3-dev \
 && rm -rf /var/lib/apt/lists/*

ARG SW_VARIANT=pb
ARG SW_LOCK=modules.playerbots.lock
ENV SW_VARIANT=${SW_VARIANT} SW_HOME=/sw SW_NO_ENV=1 SW_LIB_ONLY=1
WORKDIR /sw/repo
COPY sw ${SW_LOCK} ./
COPY patches ./patches
COPY modules ./modules
# Quellen-Cache (19.11.): die geklonten Repos liegen in einem festen BuildKit-Cache. Geholt wird nur, was im Lock neu ist –
# ändern sich nur patches/ oder modules/, braucht der Bau kein Internet (vorher: jedes Mal ~15 min Download).
# git_pin setzt jeden Baum per checkout --force + clean zurück und wendet die Patches neu an; ins Image kommt eine Kopie.
RUN --mount=type=cache,id=guc-quellen,target=/sw/quellen,sharing=locked \
    bash -c 'set -e; mkdir -p /sw/quellen/src; ln -sfn /sw/quellen/src /sw/src; . ./sw && cmd_sources; \
             rm /sw/src; cp -a /sw/quellen/src /sw/src'

ARG JOBS=6
ARG BUILD_TYPE=RelWithDebInfo
# SW-448: Bau-Schalter (A/B auf Staging messen, Live erst nach Freigabe)
#   SW_LTO=thin   ThinLTO – Optimierung über Dateigrenzen beim Linken (lld, llvm-ar). Leer = aus (bisheriger Bau).
#   SW_MARCH=…    Ziel-CPU, z. B. x86-64-v3 für wow-01 (AVX2/BMI2/FMA vorhanden, geprüft 5.12.). Leer = generisch.
#                  Achtung: ein so gebautes Image startet auf CPUs ohne diese Befehle nicht (SIGILL) – nur für wow-01.
ARG SW_LTO=
ARG SW_MARCH=
# Compiler-Cache (17.11.): vorher blieb er leer (0 Treffer) – jeder Bau übersetzte alle ~2100 Dateien neu (~70 min).
# Feste Cache-ID, Toleranz für frisch ausgecheckte Quellen (Dateizeiten) und Zeit-Makros, keine vorkompilierten
# Header (mit PCH trifft ccache unter clang nicht); Statistik am Ende des Baus im Log („ccache-Statistik“).
ENV CCACHE_DIR=/root/.ccache CCACHE_MAXSIZE=8G CCACHE_COMPILERCHECK=content \
    CCACHE_SLOPPINESS=pch_defines,time_macros,include_file_mtime,include_file_ctime,locale
RUN --mount=type=cache,id=guc-ccache,target=/root/.ccache,sharing=locked \
    ccache -z >/dev/null \
 && OPT="${SW_MARCH:+-march=$SW_MARCH}${SW_LTO:+ -flto=$SW_LTO}" \
# ThinLTO-Cache im ccache-Mount: beim nächsten Bau optimiert der Linker nur geänderte Teile neu
 && LNK="${SW_LTO:+-fuse-ld=lld -flto=$SW_LTO -Wl,--thinlto-jobs=$JOBS -Wl,--thinlto-cache-dir=/root/.ccache/thinlto -Wl,--thinlto-cache-policy=cache_size_bytes=4g}" \
 && echo "Bau-Schalter: BUILD_TYPE=$BUILD_TYPE OPT='$OPT' LNK='$LNK'" \
 && cmake -S /sw/src/azerothcore -B /sw/build -G Ninja \
      -DCMAKE_BUILD_TYPE="$BUILD_TYPE" \
      -DCMAKE_C_FLAGS="$OPT" -DCMAKE_CXX_FLAGS="$OPT" \
      -DCMAKE_EXE_LINKER_FLAGS="$LNK" -DCMAKE_SHARED_LINKER_FLAGS="$LNK" \
      ${SW_LTO:+-DCMAKE_AR=/usr/bin/llvm-ar -DCMAKE_RANLIB=/usr/bin/llvm-ranlib} \
      -DCMAKE_INSTALL_PREFIX=/sw/dist \
      -DCONF_DIR=configs \
      -DAPPS_BUILD=all -DTOOLS_BUILD=db-only \
      -DSCRIPTS=static -DMODULES=static \
      -DWITH_WARNINGS=0 -DBUILD_TESTING=0 \
      -DCMAKE_POLICY_VERSION_MINIMUM=3.5 \
      -DCMAKE_C_COMPILER=clang -DCMAKE_CXX_COMPILER=clang++ \
      -DCMAKE_C_COMPILER_LAUNCHER=ccache -DCMAKE_CXX_COMPILER_LAUNCHER=ccache \
      -DNOPCH=1 -DUSE_COREPCH=0 -DUSE_SCRIPTPCH=0 \
 && cmake --build /sw/build --parallel "$JOBS" \
 && echo "ccache-Statistik:" && ccache -s \
 && cmake --install /sw/build >/dev/null \
 && rm -rf /sw/build \
 && find /sw/src -name .git -prune -exec rm -rf {} + \
 && rm -rf /sw/src/azerothcore/modules/mod-pbc/frontend/dist \
 && mkdir -p /sw/src/azerothcore/modules/mod-pbc/frontend

# mod-pbc-Weboberfläche aus den gepatchten Quellen neu bauen (das mitgelieferte dist kennt z. B. die Chronik nicht)
FROM node:22-slim AS frontend
WORKDIR /fe
COPY --from=build /sw/src/azerothcore/modules/mod-pbc/frontend/ ./
# Auch unter /begleiter/ der Website lauffähig (WordPress-Login, docker/cms/sw-apps.php): relative Pfade + Präfix
COPY pbc-web/apply.js /tmp/pbc-web-apply.js
RUN if [ -f package.json ]; then node /tmp/pbc-web-apply.js . && npm ci --no-audit --no-fund && npm run build -- --base=./ \
      && ! grep -q "url(/fonts" dist/assets/*.css; else mkdir -p dist; fi

FROM ubuntu:24.04
ARG DEBIAN_FRONTEND=noninteractive
RUN echo 'Acquire::Retries "5"; Acquire::http::Timeout "30";' > /etc/apt/apt.conf.d/80-wiederholen   # Mirror-Aussetzer in der CI
RUN apt-get update && apt-get install -y --no-install-recommends \
      ca-certificates openssl mysql-client libmysqlclient21 libssl3t64 libreadline8t64 libncurses6 zlib1g libbz2-1.0 \
      libboost-atomic1.83.0 \
      libboost-filesystem1.83.0 libboost-program-options1.83.0 libboost-iostreams1.83.0 \
      libboost-regex1.83.0 libboost-locale1.83.0 libboost-thread1.83.0 libboost-system1.83.0 tzdata \
      libzmq5 \
 && rm -rf /var/lib/apt/lists/*
# Serverzeit = deutsche Zeit (Tagesresets, Logs, Playerbots.DailyPopulation). Ohne TZ liefe alles in UTC.
ENV TZ=Europe/Berlin

# SourceDirectory für die DB-Updates, mod-pbc-Prompts/Weboberfläche, Progression-Brackets
COPY --from=build /sw/src /sw/src
COPY --from=frontend /fe/dist /sw/src/azerothcore/modules/mod-pbc/frontend/dist
COPY --from=build /sw/dist /sw/dist
RUN missing="$(ldd /sw/dist/bin/worldserver /sw/dist/bin/authserver | grep 'not found' || true)"; \
    [ -z "$missing" ] || { echo "$missing"; exit 1; }

COPY --chmod=755 entrypoint.sh /usr/local/bin/sw-entrypoint
# Das Repo selbst (sw, overrides, konfig, lua_scripts) wird zur Laufzeit nach /sw/repo gemountet.
ENTRYPOINT ["sw-entrypoint"]
CMD ["world"]
