"""Paketwurzel und Projektwurzel des Gerüsts.

Die Paketwurzel ist der Ort des Codes und der mitgelieferten
Ressourcen. Die Projektwurzel ist der Ort der Daten eines Projekts
(var, public, .local, .venv, TEMPLATE_PATH, CONTENT_PATH). Sie kommt aus
APP_PROJECT_ROOT; ohne Wert gilt die Paketwurzel.
"""

import os
from pathlib import Path

PROJECT_ROOT_ENV = "APP_PROJECT_ROOT"


def package_root():
    """Paketwurzel aus der Lage dieser Datei (src/cli/py/util)."""
    return Path(__file__).resolve().parents[4]


def project_root():
    """APP_PROJECT_ROOT, sonst die Paketwurzel.

    Ein gesetzter Wert, der kein Ordner ist, ergibt einen RuntimeError
    mit dem Pfad.
    """
    value = os.environ.get(PROJECT_ROOT_ENV)
    if not value:
        return package_root()
    path = Path(value)
    if not path.is_dir():
        raise RuntimeError(
            f"{PROJECT_ROOT_ENV} ist kein Ordner: {value}"
        )
    return path.resolve()
