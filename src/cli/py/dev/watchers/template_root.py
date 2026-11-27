"""Vorlagenwahl (TEMPLATE_PATH) für Dev-Server und Watcher."""

import json
import os
import subprocess

ENTRIES_FILE = os.path.join("build", "assets", "css", "entries.json")


def _root_command(value):
    """php bin/cli template dev root [WERT] mit der Wertherkunft.

    Ein übergebener Wert (auch leer) geht vor, sonst die gesetzte
    Umgebungsvariable TEMPLATE_PATH (auch leer). Ohne beide prüft
    der Befehl den Wert der Pipeline-Konfiguration.
    """
    cmd = ["php", "bin/cli", "template", "dev", "root"]
    if value is None:
        value = os.environ.get("TEMPLATE_PATH")
    if value is not None:
        cmd.append(value)
    return cmd


def resolve(root_path, value=None):
    """Kanonische Vorlagenwurzel nach App\\Http\\TemplateRoot.

    Wirft RuntimeError mit der Meldung von TemplateRoot.
    """
    result = subprocess.run(
        _root_command(value),
        cwd=root_path,
        capture_output=True,
        text=True,
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError(
            result.stderr.strip() or result.stdout.strip()
        )
    return result.stdout.strip()


def css_entries(template_root):
    """input/output-Paare aus build/assets/css/entries.json."""
    path = os.path.join(template_root, ENTRIES_FILE)
    with open(path, encoding="utf-8") as handle:
        data = json.load(handle)
    return [
        (os.path.join(template_root, entry["input"]), entry["output"])
        for entry in data["entries"]
    ]
