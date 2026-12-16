#!/usr/bin/env bash
# Prepares the production server: SSH with keys only (ssh-hanya-kunci.sh), the HTTPS proxy (project "koki-proxy"),
# Odoo 20 (project "koki-odoo"), the app's .env, and the daily backup. Safe to run again: it updates the compose
# files and the resto_bridge module, never overwrites an existing .env, and never touches a database that is already
# set up.
#
#   APP_HOST=resto.contoh.id ODOO_HOST=odoo.contoh.id deploy/produksi/pasang-server.sh root@<ip-server>   # first time
#   deploy/produksi/pasang-server.sh root@<ip-server>                                                     # later
#
# Before the first run: Ubuntu with Docker on the server, this laptop's SSH key installed (password login is turned
# off on the first run; the browser terminal in hPanel stays as the way back in), and both host names
# pointing to the server's IP (the proxy asks Let's Encrypt for certificates as soon as it starts).
# Passwords are made on the server and stay there (/opt/koki-odoo/.env, /opt/koki-resto/.env, both readable by root
# only). Only committed files are sent (git archive), as with deploy.sh.
# The first run takes several minutes: Odoo creates its database and installs the modules. Next steps: README.md.
set -euo pipefail

TARGET="${1:-${KOKI_DEPLOY_TARGET:-}}"
APP_HOST="${APP_HOST:-}"
ODOO_HOST="${ODOO_HOST:-}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
PATHS=(deploy/produksi/proxy deploy/produksi/odoo deploy/produksi/app/.env.example deploy/produksi/cadangan.sh
       deploy/produksi/ssh-hanya-kunci.sh deploy/odoo-staging/addons)

if [ -z "$TARGET" ]; then
    echo "Pakai: [APP_HOST=... ODOO_HOST=...] $0 user@host" >&2
    exit 1
fi
for host in "$APP_HOST" "$ODOO_HOST"; do
    if [ -n "$host" ] && ! [[ "$host" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]]; then
        echo "Nama host tidak benar: $host (huruf kecil, angka, titik, dan tanda hubung saja)" >&2
        exit 1
    fi
done
if [ -n "$APP_HOST" ] && [ "$APP_HOST" = "$ODOO_HOST" ]; then
    echo "APP_HOST dan ODOO_HOST harus dua nama yang berbeda." >&2
    exit 1
fi
if [ -n "$(git -C "$ROOT" status --porcelain -- "${PATHS[@]}")" ]; then
    echo "Ada perubahan yang belum di-commit di folder deploy. Commit dulu agar server sama dengan satu commit." >&2
    exit 1
fi

REV="$(git -C "$ROOT" rev-parse --short HEAD)"
echo "Menyiapkan $TARGET dari commit $REV"

git -C "$ROOT" archive --format=tar HEAD "${PATHS[@]}" | ssh "$TARGET" "set -e
    rm -rf /opt/koki-pasang && mkdir -p /opt/koki-pasang
    tar -x -C /opt/koki-pasang"

ssh "$TARGET" "APP_HOST='$APP_HOST' ODOO_HOST='$ODOO_HOST' bash -s" <<'REMOTE'
set -euo pipefail
SRC=/opt/koki-pasang/deploy

if ! docker compose version >/dev/null 2>&1; then
    echo "Docker dengan plugin compose belum terpasang di server ini (pilih template Ubuntu + Docker, atau pasang Docker Engine)." >&2
    exit 1
fi

bash "$SRC/produksi/ssh-hanya-kunci.sh"

need_hosts() {
    if [ -z "$APP_HOST" ] || [ -z "$ODOO_HOST" ]; then
        echo "Pertama kali: jalankan dengan APP_HOST=... ODOO_HOST=... di depan perintah." >&2
        exit 1
    fi
}
random() { openssl rand -hex "$1"; }

mkdir -p /opt/koki-proxy /opt/koki-odoo/addons /opt/koki-resto /var/backups/koki
chmod 700 /var/backups/koki

# Secrets are written once, readable by root only, and never overwritten.
if [ ! -f /opt/koki-proxy/.env ]; then
    need_hosts
    (umask 077; printf 'APP_HOST=%s\nODOO_HOST=%s\n' "$APP_HOST" "$ODOO_HOST" > /opt/koki-proxy/.env)
    echo ".env proxy dibuat"
fi
if [ ! -f /opt/koki-odoo/.env ]; then
    (umask 077; sed -e "s|^ODOO_DB_PASSWORD=.*|ODOO_DB_PASSWORD=$(random 24)|" \
        -e "s|^ODOO_MASTER_PASSWORD=.*|ODOO_MASTER_PASSWORD=$(random 24)|" \
        -e "s|^ODOO_ADMIN_PASSWORD=.*|ODOO_ADMIN_PASSWORD=$(random 12)|" \
        "$SRC/produksi/odoo/.env.example" > /opt/koki-odoo/.env)
    # The defaults are for a 16 GB server; a smaller one gets the smaller profile from .env.example.
    if [ "$(awk '/MemTotal/ {print int($2 / 1024)}' /proc/meminfo)" -lt 12000 ]; then
        sed -i -e 's|^ODOO_WORKERS=.*|ODOO_WORKERS=2|' -e 's|^ODOO_MEM=.*|ODOO_MEM=3g|' \
            -e 's|^ODOO_DB_MEM=.*|ODOO_DB_MEM=1500m|' -e 's|^ODOO_DB_SHARED_BUFFERS=.*|ODOO_DB_SHARED_BUFFERS=384MB|' /opt/koki-odoo/.env
        echo "Server di bawah 12 GB: Odoo memakai profil kecil (2 worker)"
    fi
    echo ".env Odoo dibuat (password admin Odoo: ODOO_ADMIN_PASSWORD di /opt/koki-odoo/.env)"
fi
if [ ! -f /opt/koki-resto/.env ]; then
    need_hosts
    (umask 077; sed -e "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" \
        -e "s|^APP_HOST=.*|APP_HOST=$APP_HOST|" -e "s|^APP_URL=.*|APP_URL=https://$APP_HOST|" \
        -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$(random 24)|" \
        -e "s|^ODOO_URL=.*|ODOO_URL=https://$ODOO_HOST|" -e "s|^ODOO_API_KEY=.*|ODOO_API_KEY=|" \
        "$SRC/produksi/app/.env.example" > /opt/koki-resto/.env)
    echo ".env aplikasi dibuat (ODOO_API_KEY masih kosong: isi setelah user-integrasi.py)"
fi

cp "$SRC/produksi/proxy/docker-compose.yml" /opt/koki-proxy/docker-compose.yml
cp "$SRC/produksi/odoo/docker-compose.yml" /opt/koki-odoo/docker-compose.yml
# Custom Odoo modules, read-only inside the container. Installing or updating one in the database is a separate,
# deliberate step (README.md).
rm -rf /opt/koki-odoo/addons/resto_bridge
cp -r "$SRC/odoo-staging/addons/resto_bridge" /opt/koki-odoo/addons/resto_bridge
chmod -R a+rX /opt/koki-odoo/addons

install -m 755 "$SRC/produksi/cadangan.sh" /usr/local/bin/koki-cadangan
cat > /etc/systemd/system/koki-cadangan.service <<'UNIT'
[Unit]
Description=Cadangan harian KOKI Resto dan Odoo

[Service]
Type=oneshot
ExecStart=/usr/local/bin/koki-cadangan
UNIT
cat > /etc/systemd/system/koki-cadangan.timer <<'UNIT'
[Unit]
Description=Cadangan harian KOKI Resto dan Odoo (03.30 WIB)

[Timer]
OnCalendar=*-*-* 03:30:00 Asia/Jakarta
Persistent=true

[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now koki-cadangan.timer >/dev/null

echo "Menjalankan proxy..."
(cd /opt/koki-proxy && docker compose up -d)
echo "Menjalankan Odoo (pertama kali beberapa menit: database dan modul dipasang)..."
(cd /opt/koki-odoo && docker compose up -d)
(cd /opt/koki-odoo && docker compose ps -a --format 'table {{.Name}}\t{{.Status}}')
rm -rf /opt/koki-pasang
REMOTE

echo "Selesai. Berikutnya: perusahaan, user integrasi, dan kasir di Odoo, lalu deploy aplikasi (deploy/produksi/README.md)."
