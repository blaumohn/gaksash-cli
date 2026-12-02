"""Node-Abhängigkeiten einer Vorlage für Tests mit echtem Build.

Fehlt der Ordner, überspringt der Test mit Grund. Mit
CI_REQUIRE_TEMPLATE_DEPS=1 (Dev-Lauf der CI nach dem Einrichten der
Demo-Sites) schlägt er stattdessen fehl; die Meldung nennt den Ordner.
"""

import os
import unittest

ENV = "CI_REQUIRE_TEMPLATE_DEPS"


class TemplateDepsMissing(AssertionError):
    """Pflicht-Abhängigkeiten der Vorlage fehlen."""


def require_template_deps(path, label, hint):
    """Prüft den Ordner path; label nennt ihn in der Meldung."""
    if path.is_dir():
        return
    message = f"{label} fehlt; {hint}"
    if os.environ.get(ENV) == "1":
        raise TemplateDepsMissing(f"{ENV}=1: {message}")
    raise unittest.SkipTest(message)
