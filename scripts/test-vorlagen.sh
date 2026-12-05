#!/bin/sh
# Test-Suiten jeder Vorlage: PHPUnit (vorlagen/<name>/tests/phpunit.xml)
# und, falls vorhanden, Python (vorlagen/<name>/tests/test_*.py).
# Ohne Vorlagen-Ordner gibt es nichts zu tun.
set -eu

for tests in vorlagen/*/tests; do
    [ -d "$tests" ] || continue
    if [ -f "$tests/phpunit.xml" ]; then
        vendor/bin/phpunit -c "$tests/phpunit.xml"
    fi
    if ls "$tests"/test_*.py >/dev/null 2>&1; then
        .venv/bin/python -m pytest -q -p no:cacheprovider "$tests"
    fi
done
