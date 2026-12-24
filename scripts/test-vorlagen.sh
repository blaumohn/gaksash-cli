#!/bin/sh
# Test-Suiten jeder Vorlage: PHPUnit (vorlagen/<name>/tests/phpunit.xml)
# und, falls vorhanden, Python (vorlagen/<name>/tests/test_*.py).
# Ohne Vorlagen-Ordner gibt es nichts zu tun.
set -eu

for tests in vorlagen/*/tests; do
    [ -d "$tests" ] || continue
    # Die CI setzt CI_REQUIRE_TEMPLATE_DEPS=1: Node-Abhängigkeiten der
    # Vorlage (echte Builds in den Tests) vorab installieren, statt dass
    # die Tests ohne sie fehlschlagen. Lokal werden sie mit Grund
    # übersprungen.
    template="${tests%/tests}"
    if [ "${CI_REQUIRE_TEMPLATE_DEPS:-}" = 1 ] \
        && [ -f "$template/package-lock.json" ] \
        && [ ! -d "$template/node_modules" ]; then
        npm --prefix "$template" ci
    fi
    if [ -f "$tests/phpunit.xml" ]; then
        vendor/bin/phpunit -c "$tests/phpunit.xml"
    fi
    if ls "$tests"/test_*.py >/dev/null 2>&1; then
        .venv/bin/python -m pytest -q -p no:cacheprovider "$tests"
    fi
done
