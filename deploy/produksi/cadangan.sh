#!/usr/bin/env bash
# Daily backup on the production server: both databases (the app's and Odoo's), Odoo's filestore, and the app's
# photos. Installed as /usr/local/bin/koki-cadangan and run by the systemd timer koki-cadangan (03.30 WIB) that
# pasang-server.sh sets up. Safe to run by hand at any time; nothing is stopped.
#
#   koki-cadangan                              # now
#   journalctl -u koki-cadangan -n 50          # the last runs
#
# Each run is a folder /var/backups/koki/<date-time>/; folders older than 14 days are removed, but only after a
# run that fully succeeded. These copies live on the same server: they protect against mistakes and bad deploys,
# not against losing the server. Keep the provider's server backups on, and copy a folder elsewhere now and then.
# Restoring: ../README.md.
set -euo pipefail
umask 077

DIR="${KOKI_CADANGAN_DIR:-/var/backups/koki}"
KEEP_DAYS="${KOKI_CADANGAN_HARI:-14}"
OUT="$DIR/$(date +%F-%H%M)"
mkdir -p "$OUT"
failed=0

running() { docker ps --format '{{.Names}}' | grep -qx "$1"; }

# Writes the output of a command to a file; an empty or failed result counts as a failed backup.
save() {
    local file="$1"
    shift
    if "$@" > "$OUT/$file" && [ -s "$OUT/$file" ]; then
        echo "  $file $(du -h "$OUT/$file" | cut -f1)"
    else
        echo "  GAGAL: $file" >&2
        failed=1
    fi
}

echo "Cadangan $OUT"
if running koki-odoo-db; then
    odoo_db="$(sed -n 's/^ODOO_DB=//p' /opt/koki-odoo/.env)"
    save "odoo-$odoo_db.dump" docker exec koki-odoo-db pg_dump -U odoo -Fc "$odoo_db"
    if running koki-odoo; then
        save odoo-filestore.tgz docker exec koki-odoo tar -czf - -C /var/lib/odoo filestore
    else
        echo "  GAGAL: koki-odoo tidak berjalan, filestore tidak dicadangkan" >&2
        failed=1
    fi
else
    echo "  koki-odoo-db tidak berjalan: Odoo dilewati" >&2
    failed=1
fi

if running koki-app-db; then
    save app.dump docker exec koki-app-db sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"'
    if running koki-app; then
        save app-foto.tgz docker exec koki-app tar -czf - -C /var/www/html/storage app
    else
        echo "  GAGAL: koki-app tidak berjalan, foto tidak dicadangkan" >&2
        failed=1
    fi
else
    echo "  koki-app-db tidak berjalan: aplikasi dilewati" >&2
    failed=1
fi

if [ "$failed" -ne 0 ]; then
    echo "Cadangan TIDAK lengkap; cadangan lama tidak dihapus." >&2
    exit 1
fi

find "$DIR" -mindepth 1 -maxdepth 1 -type d -mtime +"$KEEP_DAYS" -exec rm -rf {} +
echo "Selesai. Tersimpan: $(find "$DIR" -mindepth 1 -maxdepth 1 -type d | wc -l) hari, $(du -sh "$DIR" | cut -f1)."
