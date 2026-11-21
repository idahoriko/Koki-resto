#!/usr/bin/env bash
# Sends one commit of KOKI Resto to the VPS, builds the image there, and restarts the app.
#
#   deploy/app-staging/deploy.sh root@<ip-vps>            # the current commit
#   deploy/app-staging/deploy.sh root@<ip-vps> <commit>   # an earlier commit, to roll back
#
# Only the committed tree leaves this machine (git archive): .env files, Odoo 12 exports, the local
# SQLite database and photos are never sent. The server keeps its own .env in $KOKI_DEPLOY_DIR.
set -euo pipefail

TARGET="${1:-${KOKI_DEPLOY_TARGET:-}}"
REF="${2:-HEAD}"
DIR="${KOKI_DEPLOY_DIR:-/opt/koki-resto}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"

if [ -z "$TARGET" ]; then
    echo "Pakai: $0 user@host [commit]   (atau isi KOKI_DEPLOY_TARGET)" >&2
    exit 1
fi
if [ "$REF" = "HEAD" ] && [ -n "$(git -C "$ROOT" status --porcelain)" ]; then
    echo "Ada perubahan yang belum di-commit. Commit dulu agar server sama persis dengan satu commit." >&2
    exit 1
fi

REV="$(git -C "$ROOT" rev-parse --short "$REF")"
echo "Mengirim $REV ke $TARGET:$DIR"

# The server's .env is the only state outside Docker volumes; refuse to start without it.
ssh "$TARGET" "test -f '$DIR/.env'" || {
    echo "Belum ada $DIR/.env di server. Salin deploy/app-staging/.env.example ke sana dan isi (lihat README.md)." >&2
    exit 1
}

git -C "$ROOT" archive --format=tar "$REF" | ssh "$TARGET" "set -e
    rm -rf '$DIR/src.new' && mkdir -p '$DIR/src.new'
    tar -x -C '$DIR/src.new'
    echo '$REV' > '$DIR/src.new/REVISION'
    rm -rf '$DIR/src.prev'
    if [ -d '$DIR/src' ]; then mv '$DIR/src' '$DIR/src.prev'; fi
    mv '$DIR/src.new' '$DIR/src'
    ln -sf '$DIR/.env' '$DIR/src/deploy/app-staging/.env'"

ssh "$TARGET" "set -e
    cd '$DIR/src/deploy/app-staging'
    docker compose build --pull
    docker compose up -d --remove-orphans
    docker compose ps"

echo "Selesai: $REV. Log web: ssh $TARGET 'cd $DIR/src/deploy/app-staging && docker compose logs -f koki-app'"
