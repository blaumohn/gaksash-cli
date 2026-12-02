"""Wählt eine zweite Site im selben Repo über versionierte Site-Werte.

Aufruf (Python aus .venv, dort ist PyYAML installiert):

    .venv/bin/python scripts/site.py ORDNER BEFEHL PIPELINE [ARGUMENTE]

ORDNER/PIPELINE.yaml ist eine flache YAML-Zuordnung KEY: WERT mit
Variablen des Manifests und Werten vom Typ str, int oder float. Der
Wrapper reicht die Werte als --overrides (Quelle cli) an bin/cli;
ein im Aufruf angegebenes --overrides wird zusammengeführt, dessen
Werte gewinnen. Exit-Code, stdout und stderr stammen von bin/cli.

Jeder Befehl von bin/cli ist zulässig, auch start: der Dev-Server
erhält die Site-Werte als --overrides und baut damit auch bei
Änderungen neu (weitere Argumente wie --port gehen unverändert mit).

    .venv/bin/python scripts/site.py ORDNER start dev --port 8090

Nur Stufe 2: Gerüst, Manifest und Bibliothek bleiben unverändert.
"""

import json
import subprocess
import sys
from pathlib import Path

import yaml

PACKAGE_ROOT = Path(__file__).resolve().parent.parent
MANIFEST = PACKAGE_ROOT / "src/resources/pipeline-config/manifest.yaml"
USAGE = "Aufruf: site.py ORDNER BEFEHL PIPELINE [ARGUMENTE]"
OPTION = "--overrides"


class SiteError(Exception):
    """Fehler vor dem Start von bin/cli."""


def manifest_keys():
    """Alle Variablennamen unter variable-groups im Manifest."""
    data = yaml.safe_load(MANIFEST.read_text(encoding="utf-8"))
    groups = data.get("variable-groups") or {}
    return {name for group in groups.values() for name in group or {}}


def scalar_text(value):
    """Zeichenkette für str, int und float, sonst None."""
    if isinstance(value, bool):
        return None
    if isinstance(value, (str, int, float)):
        return str(value)
    return None


def site_values(path, allowed):
    """Werte der Site-Datei als dict[str, str]."""
    if not path.is_file():
        raise SiteError(f"{path}: Site-Datei fehlt")
    try:
        data = yaml.safe_load(path.read_text(encoding="utf-8"))
    except yaml.YAMLError as error:
        raise SiteError(
            f"{path}: kein gültiges YAML ({error})"
        ) from None
    if not isinstance(data, dict) or not data:
        raise SiteError(
            f"{path}: Site-Datei ist leer oder keine Zuordnung"
        )
    values = {}
    for key, value in data.items():
        if key not in allowed:
            raise SiteError(
                f"{path}: Schlüssel {key!r} steht nicht im Manifest"
            )
        text = scalar_text(value)
        if text is None:
            kind = type(value).__name__
            raise SiteError(
                f"{path}: Schlüssel {key}: Wert vom Typ {kind} "
                "unzulässig (erlaubt: Zeichenkette oder Zahl)"
            )
        values[key] = text
    return values


def call_overrides(raw):
    """Werte eines im Aufruf angegebenen --overrides."""
    try:
        data = json.loads(raw)
    except json.JSONDecodeError as error:
        raise SiteError(
            f"{OPTION}: ungültiges JSON ({error})"
        ) from None
    if not isinstance(data, dict):
        raise SiteError(f"{OPTION}: kein JSON-Objekt")
    values = {}
    for key, value in data.items():
        text = scalar_text(value)
        if text is None:
            kind = type(value).__name__
            raise SiteError(
                f"{OPTION}: Schlüssel {key}: Wert vom Typ {kind} "
                "unzulässig (erlaubt: Zeichenkette oder Zahl)"
            )
        values[key] = text
    return values


def option_value(arg, items):
    """Wert von --overrides für arg, sonst None."""
    if arg == OPTION:
        raw = next(items, None)
        if raw is None:
            raise SiteError(f"{OPTION}: Wert fehlt")
        return raw
    if arg.startswith(OPTION + "="):
        return arg[len(OPTION) + 1 :]
    return None


def split_overrides(args):
    """Trennt --overrides aus args: (übrige Argumente, Werte)."""
    rest = []
    values = {}
    items = iter(args)
    for arg in items:
        raw = option_value(arg, items)
        if raw is None:
            rest.append(arg)
        else:
            values.update(call_overrides(raw))
    return rest, values


def command_line(argv):
    """Aufruf von bin/cli für argv (ohne Programmnamen)."""
    if len(argv) < 3:
        raise SiteError(USAGE)
    folder, command, pipeline, *extra = argv
    values = site_values(
        Path(folder) / f"{pipeline}.yaml", manifest_keys()
    )
    rest, given = split_overrides(extra)
    values.update(given)
    return [
        "php",
        str(PACKAGE_ROOT / "bin/cli"),
        command,
        pipeline,
        *rest,
        f"{OPTION}={json.dumps(values, ensure_ascii=False)}",
    ]


def main(argv):
    try:
        cmd = command_line(argv)
    except SiteError as error:
        print(f"site.py: {error}", file=sys.stderr)
        return 1
    code = subprocess.run(cmd, check=False).returncode
    return code if code >= 0 else 128 - code


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
