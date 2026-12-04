#!/bin/sh
set -eu

if [ "$#" -lt 1 ]; then
    printf '%s\n' 'Использование: sudo sh deploy/install-ca.sh ROOT.cer [SUB.cer ...]' >&2
    exit 2
fi
if [ "$(id -u)" -ne 0 ]; then
    printf '%s\n' 'Для установки требуется root.' >&2
    exit 2
fi

directory=/etc/glpi-max-inventory
install -d -m 0755 "$directory"
bundle=$(mktemp "$directory/.ca-bundle.XXXXXX")
trap 'rm -f "$bundle"' EXIT
cat /etc/ssl/certs/ca-certificates.crt > "$bundle"
for certificate do
    if ! openssl x509 -in "$certificate" -outform PEM >> "$bundle"; then
        openssl x509 -inform DER -in "$certificate" -outform PEM >> "$bundle"
    fi
done
chmod 0644 "$bundle"
mv -f "$bundle" "$directory/ca-bundle.pem"
