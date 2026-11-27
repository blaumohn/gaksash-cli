"""Vorlagenwahl (TEMPLATE_PATH) für Dev-Server und Watcher."""

import json
import os
import subprocess

ENTRIES_FILE = os.path.join("build", "assets", "css", "entries.json")


def template_path(value=None):
    """Konfigurierten Wert liefern.

    Reihenfolge: übergebener Wert, Umgebungsvariable TEMPLATE_PATH,
    sonst `php bin/cli config dev get TEMPLATE_PATH --phase build`.
    """
    for candidate in (value, os.environ.get("TEMPLATE_PATH")):
        if candidate and candidate.strip():
            return candidate.strip()
    out = subprocess.run(
        ["php", "bin/cli", "config", "dev", "get", "TEMPLATE_PATH",
         "--phase", "build"],
        check=True,
        capture_output=True,
        text=True,
    ).stdout
    lines = [line.strip() for line in out.splitlines() if line.strip()]
    if not lines:
        raise RuntimeError(
            "TEMPLATE_PATH: kein Wert aus der Konfiguration"
        )
    return lines[-1]


def resolve(root_path, value=None):
    """Absolute Vorlagenwurzel; fehlende Wurzel ist ein Fehler."""
    configured = template_path(value)
    resolved = os.path.join(root_path, configured)
    if not os.path.isdir(resolved):
        raise RuntimeError(
            f"TEMPLATE_PATH: Vorlagenwurzel fehlt: {resolved}"
        )
    return resolved


def css_entries(template_root):
    """input/output-Paare aus build/assets/css/entries.json."""
    path = os.path.join(template_root, ENTRIES_FILE)
    with open(path, encoding="utf-8") as handle:
        data = json.load(handle)
    return [
        (os.path.join(template_root, entry["input"]), entry["output"])
        for entry in data["entries"]
    ]
