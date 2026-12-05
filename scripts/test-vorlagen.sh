#!/bin/sh
# PHPUnit-Suite jeder Vorlage (vorlagen/<name>/tests/phpunit.xml).
# Ohne Vorlagen-Ordner gibt es nichts zu tun.
set -eu

for config in vorlagen/*/tests/phpunit.xml; do
    [ -f "$config" ] || continue
    vendor/bin/phpunit -c "$config"
done
