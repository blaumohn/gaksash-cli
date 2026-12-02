"""Vorlagenwahl (TEMPLATE_PATH) für Dev-Server und Watcher."""

import json
import os
import subprocess

ENTRIES_FILE = os.path.join("build", "assets", "css", "entries.json")


def _root_command(value):
    """php bin/cli template dev root [-- WERT] mit der Wertherkunft.

    Ein übergebener Wert (auch leer) geht vor, sonst die gesetzte
    Umgebungsvariable TEMPLATE_PATH (auch leer). Ohne beide prüft
    der Befehl den Wert der Pipeline-Konfiguration. Der Wert steht
    nach --, damit ein Wert mit führendem - kein Optionsname wird.
    """
    cmd = ["php", "bin/cli", "template", "dev", "root"]
    if value is None:
        value = os.environ.get("TEMPLATE_PATH")
    if value is not None:
        cmd += ["--", value]
    return cmd


def command_error(cmd, result):
    """Meldung zu einem Exit-Code ungleich 0: stderr, sonst Befehl."""
    message = result.stderr.strip()
    if message:
        return message
    return (
        f"{' '.join(cmd)} endete mit Exit-Code {result.returncode} "
        "ohne Meldung auf stderr"
    )


def resolve(root_path, value=None):
    """Kanonische Vorlagenwurzel nach App\\Http\\TemplateRoot.

    Wirft RuntimeError mit der Meldung von TemplateRoot (stderr), bei
    leerem stderr mit Befehl und Exit-Code, und wenn die Ausgabe nicht
    genau eine nicht leere Zeile ist, mit dieser Ausgabe.
    """
    cmd = _root_command(value)
    result = subprocess.run(
        cmd,
        cwd=root_path,
        capture_output=True,
        text=True,
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError(command_error(cmd, result))
    lines = result.stdout.splitlines()
    if len(lines) != 1 or not lines[0].strip():
        raise RuntimeError(
            f"{' '.join(cmd)}: erwartet genau eine nicht leere Zeile, "
            f"Ausgabe: {result.stdout!r}"
        )
    return lines[0].strip()


def css_entries(template_root):
    """input/output-Paare aus build/assets/css/entries.json."""
    path = os.path.join(template_root, ENTRIES_FILE)
    with open(path, encoding="utf-8") as handle:
        data = json.load(handle)
    return [
        (os.path.join(template_root, entry["input"]), entry["output"])
        for entry in data["entries"]
    ]
