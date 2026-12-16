#!/usr/bin/env bash
# Schankraum (SW-698): Fork bauen = Upstream am festen Stand (dienste/schankraum/upstream.lock) + eigene Patch-Reihe
# (dienste/schankraum/patches/<teil>/NNNN-*.patch, in Namensreihenfolge per git apply) → Image sw-schankraum-<teil>:<tag>.
# Aufruf (aus repo/):  dienste/schankraum/bau.sh web|backend [tag]
#   backend: erst das Basis-Image mit allen Rust-Programmen (sw-schankraum-basis), dann je Dienst ein schlankes Image
#            (sw-schankraum-api, …). SW_SCHANKRAUM_JOBS = Rust-Jobs (Vorgabe 4). Gebaut wird nur, was wir patchen:
#            SW_SCHANKRAUM_PAKETE (Vorgabe "-p revolt-delta -p revolt-voice-ingress" = API und Voice, SW-706; leer = alle Dienste). Die übrigen Dienste laufen
#            mit den Upstream-Images desselben Stands (compose.schankraum.yaml).
# Quellen liegen unter daten/schankraum-src/<teil> (nicht im Git), werden bei jedem Bau frisch auf den Stand gesetzt.
set -euo pipefail
cd "$(dirname "$0")/../.."
TEIL=${1:?Teil angeben: web}
TAG=${2:-latest}
lock() { sed -n "s/^$1=\([^ ]*\).*/\1/p" dienste/schankraum/upstream.lock; }

case "$TEIL" in
  web)  REPO=https://github.com/stoatchat/for-web.git; STAND=$(lock web)
        BUILD_ARGS=(--build-arg BASE_PATH=/schankraum/) ;;
  backend) REPO=https://github.com/stoatchat/stoatchat.git; STAND=$(lock backend)
        BUILD_ARGS=(--build-arg CARGO_BUILD_JOBS="${SW_SCHANKRAUM_JOBS:-4}" --build-arg SW_PAKETE="${SW_SCHANKRAUM_PAKETE--p revolt-delta -p revolt-voice-ingress}") ;;
  *)    echo "unbekannter Teil: $TEIL" >&2; exit 1 ;;
esac

SRC=daten/schankraum-src/$TEIL
if [ ! -d "$SRC/.git" ]; then
  mkdir -p "$SRC"; git -C "$SRC" init -q; git -C "$SRC" remote add origin "$REPO"
fi
git -C "$SRC" fetch -q --depth 1 origin "$STAND"
git -C "$SRC" checkout -q -f FETCH_HEAD
git -C "$SRC" clean -qfdx
# Submodule (web: stoat.js-SDK, livekit-Komponenten; „assets“ hat update = none und bleibt leer wie bei Upstream)
git -C "$SRC" submodule update -q --init --depth 1 --force
for p in dienste/schankraum/patches/$TEIL/*.patch; do
  [ -e "$p" ] || continue
  echo "Patch $(basename "$p")"
  git -C "$SRC" apply --whitespace=nowarn "$PWD/$p"
done
if [ "$TEIL" = web ]; then
  echo "Baue sw-schankraum-web:$TAG aus $STAND"
  docker build "${BUILD_ARGS[@]}" -t "sw-schankraum-web:$TAG" "$SRC"
  exit 0
fi

# backend: Basis mit allen Programmen, dann je Dienst nur das Programm (FROM der Upstream-Dockerfiles umgebogen)
echo "Baue sw-schankraum-basis:$TAG aus $STAND"
docker build "${BUILD_ARGS[@]}" -t "sw-schankraum-basis:$TAG" "$SRC"
for paar in api:crates/delta:revolt-delta events:crates/bonfire:revolt-bonfire autumn:crates/services/autumn:revolt-autumn \
            january:crates/services/january:revolt-january crond:crates/daemons/crond:revolt-crond \
            pushd:crates/daemons/pushd:revolt-pushd voice:crates/daemons/voice-ingress:revolt-voice-ingress; do
  dienst=${paar%%:*}; rest=${paar#*:}; pfad=${rest%%:*}; paket=${rest#*:}
  pakete="${SW_SCHANKRAUM_PAKETE--p revolt-delta -p revolt-voice-ingress}"
  if [ -n "$pakete" ] && [[ " $pakete " != *" $paket "* ]]; then continue; fi
  echo "Baue sw-schankraum-$dienst:$TAG"
  sed "s#^FROM ghcr.io/stoatchat/base:latest#FROM sw-schankraum-basis:$TAG#" "$SRC/$pfad/Dockerfile" \
    | docker build -q -t "sw-schankraum-$dienst:$TAG" -f - "$SRC/$pfad" >/dev/null
done
echo "fertig: sw-schankraum-*:$TAG (${SW_SCHANKRAUM_PAKETE--p revolt-delta -p revolt-voice-ingress})"
