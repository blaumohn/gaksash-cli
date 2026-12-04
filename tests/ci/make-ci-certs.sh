#!/bin/sh
# Erzeugt Test-CA und Mailpit-Zertifikat der CI neu (reine
# Testschlüssel). Beide bestehen die strenge X.509-Prüfung
# (VERIFY_X509_STRICT).
#
# Aufruf: sh tests/ci/make-ci-certs.sh [ZIELORDNER]
# Ohne Zielordner schreibt das Skript nach tests/ci.
set -eu

script_dir=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
out_dir=${1:-$script_dir}
days=3650

mkdir -p -- "$out_dir"
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT HUP INT TERM

cat >"$work/openssl.cnf" <<'EOF'
[req]
distinguished_name = req_dn
prompt = no

[req_dn]

[ca_ext]
basicConstraints = critical, CA:TRUE
keyUsage = critical, keyCertSign, cRLSign
subjectKeyIdentifier = hash

[mailpit_ext]
basicConstraints = CA:FALSE
keyUsage = digitalSignature, keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = DNS:mailpit
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid
EOF

serial() {
  printf '0x%s' "$(openssl rand -hex 8)"
}

openssl req -config "$work/openssl.cnf" -x509 -new \
  -newkey rsa:2048 -nodes -sha256 -days "$days" \
  -subj '/CN=CI-Mail-CA' -extensions ca_ext -set_serial "$(serial)" \
  -keyout "$work/ca.key" -out "$work/ca.crt"

openssl req -config "$work/openssl.cnf" -new \
  -newkey rsa:2048 -nodes -sha256 -subj '/CN=mailpit' \
  -keyout "$work/mailpit.key" -out "$work/mailpit.csr"

openssl x509 -req -in "$work/mailpit.csr" -sha256 -days "$days" \
  -CA "$work/ca.crt" -CAkey "$work/ca.key" -set_serial "$(serial)" \
  -extfile "$work/openssl.cnf" -extensions mailpit_ext \
  -out "$work/mailpit.crt"

for name in ca.key ca.crt mailpit.key mailpit.crt; do
  cp -- "$work/$name" "$out_dir/$name"
done
