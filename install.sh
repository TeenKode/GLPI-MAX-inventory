#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $EUID -eq 0 ]] || { echo 'Run as root' >&2; exit 1; }
src=$(cd -- "$(dirname -- "$0")" && pwd)
root=${GLPI_ROOT:-/opt/glpi}
cd "$root"
[[ -f bin/console && -d plugins/mobilescan && -d plugins/fields && -f "$src/mobilescan/setup.php" ]]
(cd "$src/mobilescan" && sha256sum -c SHA256SUMS >/dev/null)
console(){ runuser -u www-data -- php bin/console "$@"; }
backup=$(mktemp -d /root/glpi-inventory-083-backup-XXXXXXXX)
unit=glpi-max-inventory.service
override=/etc/systemd/system/$unit.d/90-inventory-merged.conf
trap 'echo "UPDATE FAILED. Backup: $backup. Do not remove it; review errors before restarting." >&2' ERR
printf '%s\n' "Backup: $backup"
mariadb-dump --single-transaction --quick "${GLPI_DB:-glpi_db}" > "$backup/glpi_db.sql"
cp -a plugins/mobilescan "$backup/mobilescan"
if [[ -d plugins/maxinventory ]]; then cp -a plugins/maxinventory "$backup/maxinventory"; fi
if [[ -f "$override" ]]; then cp -a "$override" "$backup/90-inventory-merged.conf"; fi
if [[ -d /etc/glpi-max-inventory ]]; then cp -a /etc/glpi-max-inventory "$backup/max-config"; fi
has_service=0; was_active=0
if [[ $(systemctl show -p LoadState --value "$unit") == loaded ]]; then
 has_service=1
 if systemctl is-active --quiet "$unit"; then was_active=1; fi
 systemctl stop "$unit"
 if [[ -d /var/lib/glpi-max-inventory ]]; then cp -a /var/lib/glpi-max-inventory "$backup/max-state"; fi
fi
# The old plugin must be deactivated, never uninstalled: legacy encrypted settings stay in GLPI.
if [[ -d plugins/maxinventory ]]; then console plugin:deactivate maxinventory; fi
console plugin:deactivate mobilescan
mv plugins/mobilescan "$backup/mobilescan-original"
if [[ -d plugins/maxinventory ]]; then mv plugins/maxinventory "$backup/maxinventory-original"; fi
cp -a "$src/mobilescan" plugins/mobilescan
chown -R root:root plugins/mobilescan
chmod -R a+rX plugins/mobilescan
console plugin:install --force --username=glpi mobilescan
console plugin:activate mobilescan
if ((has_service)); then
 install -d -m 0755 "$(dirname "$override")"
 cat > "$override" <<EOF
[Service]
RuntimeDirectory=glpi-max-inventory
RuntimeDirectoryMode=0700
RuntimeDirectoryPreserve=no
ExecStart=
ExecStart=/usr/bin/php -d memory_limit=128M $root/plugins/mobilescan/bin/worker.php /etc/glpi-max-inventory/config.json
EOF
 systemctl daemon-reload
fi
systemctl reload apache2
if ((was_active)); then systemctl start "$unit"; fi
printf '%s\n' "UPDATE COMPLETE. Backup: $backup" "MAX settings: /plugins/mobilescan/front/config.php"
if ((was_active)); then systemctl --no-pager status "$unit" || true; fi
