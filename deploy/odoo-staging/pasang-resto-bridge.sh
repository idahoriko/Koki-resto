#!/usr/bin/env bash
# Pasang atau perbarui modul resto_bridge (tampilan kasir Obonk) di Odoo staging. Aman diulang.
#
#   deploy/odoo-staging/pasang-resto-bridge.sh root@<vps>
#
# Modul disalin ke /mnt/extra-addons di container koki-odoo (volume Docker yang sudah ada, tanpa mengubah compose di
# hPanel), lalu dipasang (-i) atau diperbarui (-u), dan Odoo dimulai ulang. Kasir memuat ulang layar untuk memakainya.
# Bila container dibuat ulang dengan volume baru, jalankan skrip ini lagi.
set -euo pipefail

TARGET="${1:?Pakai: $0 user@host}"
DIR="$(cd "$(dirname "$0")" && pwd)/addons"

tar -C "$DIR" -czf - resto_bridge | ssh "$TARGET" '
  set -e
  rm -rf /tmp/resto_bridge && mkdir -p /tmp/resto_bridge && tar -C /tmp/resto_bridge -xzf -
  docker exec -u 0 koki-odoo rm -rf /mnt/extra-addons/resto_bridge
  docker cp /tmp/resto_bridge/resto_bridge koki-odoo:/mnt/extra-addons/resto_bridge
  docker exec -u 0 koki-odoo chown -R odoo:odoo /mnt/extra-addons/resto_bridge
  if docker exec koki-odoo-db psql -U odoo -d koki_staging -tAc "SELECT 1 FROM ir_module_module WHERE name = '"'"'resto_bridge'"'"' AND state = '"'"'installed'"'"'" | grep -q 1; then
    FLAG=-u
  else
    FLAG=-i
  fi
  echo "resto_bridge: odoo $FLAG"
  docker exec koki-odoo odoo -d koki_staging $FLAG resto_bridge --stop-after-init --no-http 2>&1 | grep -E "ERROR|resto_bridge|Modules loaded" || true
  docker restart koki-odoo >/dev/null
  echo "Selesai. Muat ulang layar kasir."
'
