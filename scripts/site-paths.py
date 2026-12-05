"""Wege einer gebauten Site aus ihrer Site-Definition.

Aufruf (Python aus .venv, dort ist PyYAML installiert):

    .venv/bin/python scripts/site-paths.py CONFIG_JSON

CONFIG_JSON ist die kompilierte Konfiguration eines Builds oder eines
Deploy-Artefakts (var/config/config.json). Das Skript liest daraus
TEMPLATE_PATH, lädt <TEMPLATE_PATH>/build/site.yaml (ein relativer
Wert gilt relativ zur Projektwurzel: APP_PROJECT_ROOT, ohne Wert die
Paketwurzel) und gibt JSON auf stdout aus:

    {"pages": [...], "contact": WEG oder null}

pages enthält die Wege der Seiten in Dateireihenfolge ohne Wege mit
Platzhalter (ein Segment {…}); Seiten mit private_artifact bleiben,
weil sie ohne Token öffentlich antworten. contact ist der Weg des
Moduls contact.
Fehler: Exit 1, Meldung mit Pfad auf stderr.
"""

import json
import re
import sys
from pathlib import Path

import yaml

PACKAGE_ROOT = Path(__file__).resolve().parent.parent
if str(PACKAGE_ROOT / "src") not in sys.path:
    sys.path.insert(0, str(PACKAGE_ROOT / "src"))

from cli.py.util.roots import project_root  # noqa: E402

USAGE = "Aufruf: site-paths.py CONFIG_JSON"
PLACEHOLDER = re.compile(r"\{[^/]*\}")


class SitePathsError(Exception):
    """Fehler beim Lesen von Konfiguration oder Site-Definition."""


def template_path(config):
    """TEMPLATE_PATH aus der kompilierten Konfiguration."""
    if not config.is_file():
        raise SitePathsError(f"{config}: Konfiguration fehlt")
    try:
        data = json.loads(config.read_text(encoding="utf-8"))
    except json.JSONDecodeError as error:
        raise SitePathsError(
            f"{config}: kein gültiges JSON ({error})"
        ) from None
    values = data.get("values") if isinstance(data, dict) else None
    value = (
        values.get("TEMPLATE_PATH")
        if isinstance(values, dict)
        else None
    )
    if not isinstance(value, str) or not value:
        raise SitePathsError(f"{config}: TEMPLATE_PATH fehlt")
    return value


def site_definition(template):
    """Inhalt von <template>/build/site.yaml als dict."""
    path = Path(template) / "build/site.yaml"
    if not path.is_absolute():
        try:
            path = project_root() / path
        except RuntimeError as error:
            raise SitePathsError(str(error)) from None
    if not path.is_file():
        raise SitePathsError(f"{path}: Site-Definition fehlt")
    try:
        data = yaml.safe_load(path.read_text(encoding="utf-8"))
    except yaml.YAMLError as error:
        raise SitePathsError(
            f"{path}: kein gültiges YAML ({error})"
        ) from None
    if not isinstance(data, dict):
        raise SitePathsError(f"{path}: keine Zuordnung")
    return data


def entries(data, key):
    """Einträge der Liste key als dicts."""
    items = data.get(key) or []
    if not isinstance(items, list):
        return []
    return [item for item in items if isinstance(item, dict)]


def site_paths(data):
    """{"pages": [...], "contact": ...} aus der Site-Definition."""
    pages = [
        item["path"]
        for item in entries(data, "pages")
        if isinstance(item.get("path"), str)
        and not PLACEHOLDER.search(item["path"])
    ]
    contact = next(
        (
            item.get("path")
            for item in entries(data, "modules")
            if item.get("module") == "contact"
        ),
        None,
    )
    return {"pages": pages, "contact": contact}


def main(argv):
    if len(argv) != 1:
        print(f"site-paths.py: {USAGE}", file=sys.stderr)
        return 1
    try:
        data = site_definition(template_path(Path(argv[0])))
    except SitePathsError as error:
        print(f"site-paths.py: {error}", file=sys.stderr)
        return 1
    print(json.dumps(site_paths(data), ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
