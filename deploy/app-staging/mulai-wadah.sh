#!/usr/bin/env bash
# Builds and starts the app's containers, run on the server in the compose folder (deploy.sh sends it over ssh).
#
# Docker sometimes fails to recreate one container during `up` ("removal of container … is already in progress",
# "No such container"; 18 Dec 2026 on staging and production at once): the other containers start, the missing one
# does not (production lost its web container until `up` ran again), and it may come back under a temporary name
# (<id>_koki-app) that the backups and the README do not know. So `up` is repeated until every service runs, such a
# name is given back, and the deploy fails loudly unless every container is running and healthy.
#
# Tests: tests/Feature/Deploy/StartContainersTest.php (with a fake docker).
set -euo pipefail
export LC_ALL=C

TRIES="${KOKI_UP_TRIES:-5}"
WAIT="${KOKI_HEALTH_SECONDS:-180}"
PAUSE="${KOKI_PAUSE_SECONDS:-5}"

want="$(docker compose config --services | sort)"
# Services without a running container, on one line.
missing() {
    comm -23 <(printf '%s\n' "$want") <(docker compose ps --services --status running | sort) | tr '\n' ' '
}

docker compose build --pull

for try in $(seq 1 "$TRIES"); do
    docker compose up -d --remove-orphans || echo "docker compose up gagal (percobaan $try dari $TRIES)." >&2
    gone="$(missing)"
    [ -z "$gone" ] && break
    echo "Belum jalan: $gone- docker compose up diulang." >&2
    sleep "$PAUSE"
done

{ docker compose ps -a --format '{{.Name}}' | grep -E '^[0-9a-f]{12}_' || true; } | while read -r name; do
    base="${name#*_}"
    if docker inspect "$base" >/dev/null 2>&1; then
        echo "Wadah $name tertinggal di samping $base; dibiarkan, periksa dengan docker ps -a." >&2
    else
        docker rename "$name" "$base"
        echo "Nama wadah dipulihkan: $name -> $base"
    fi
done

deadline=$((SECONDS + WAIT))
while :; do
    gone="$(missing)"
    sick="$(docker compose ps -a --format '{{.Service}} {{.State}} {{.Health}}' \
        | awk '$2 != "running" || ($3 != "" && $3 != "healthy") { printf "%s (%s%s) ", $1, $2, ($3 != "" ? ", " $3 : "") }')"
    [ -z "$gone$sick" ] && break
    if [ "$SECONDS" -ge "$deadline" ]; then
        docker compose ps -a >&2
        [ -n "$gone" ] && echo "GAGAL: tidak jalan: $gone" >&2
        [ -n "$sick" ] && echo "GAGAL: belum sehat setelah $WAIT detik: $sick" >&2
        exit 1
    fi
    sleep "$PAUSE"
done

docker compose ps
