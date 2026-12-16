#!/usr/bin/env bash
# SSH on the production server: log in with a key only, never with a password. Run on the server as root by
# pasang-server.sh; safe to run again. By hand:
#
#   ssh root@<ip-server> 'bash -s' < deploy/produksi/ssh-hanya-kunci.sh
#
# Why: the Hostinger Ubuntu image lets root log in with a password (/etc/ssh/sshd_config.d/50-cloud-init.conf and
# PermitRootLogin yes), and bots try it all day (about 870 failed tries in 24 hours on 17 Dec 2026). sshd keeps the
# first value it reads and Ubuntu reads sshd_config.d/*.conf in name order before sshd_config, so 00-koki.conf wins
# over both. A key that already works keeps working; lost the key: the browser terminal in hPanel still gets in.
set -euo pipefail

CONF=/etc/ssh/sshd_config.d/00-koki.conf

# Without a key this would lock everyone out at the next login.
if [ ! -s "$HOME/.ssh/authorized_keys" ]; then
    echo "SSH: tidak ada kunci di $HOME/.ssh/authorized_keys, login password TIDAK dimatikan." >&2
    exit 1
fi

mkdir -p /etc/ssh/sshd_config.d
printf '%s\n' '# Dibuat deploy/produksi/ssh-hanya-kunci.sh: masuk hanya dengan kunci SSH.' \
    'PasswordAuthentication no' 'KbdInteractiveAuthentication no' 'PermitRootLogin prohibit-password' > "$CONF"
chmod 644 "$CONF"

if ! sshd -t; then
    rm -f "$CONF"
    echo "SSH: konfigurasi ditolak sshd, $CONF dihapus dan SSH tidak diubah." >&2
    exit 1
fi
systemctl reload ssh

# awk reads all of sshd -T (grep -q would stop early, and pipefail would count sshd's broken pipe as a failure).
if [ "$(sshd -T | awk '$1 == "passwordauthentication" {print $2}')" = no ]; then
    echo "SSH: hanya kunci (password ditolak)"
else
    echo "SSH: PERINGATAN, password masih diterima. Cek urutan Include di /etc/ssh/sshd_config." >&2
    exit 1
fi
