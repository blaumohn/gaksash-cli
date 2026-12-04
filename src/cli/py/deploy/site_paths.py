"""SMOKE_SITE für qa:smoke und qa:a11y aus der Site-Definition.

Gemeinsame Stelle für scripts/sftp-deploy.py und scripts/publish.py.
Die Wege-Logik liegt allein in scripts/site-paths.py; diese Funktion
ruft das Skript als Unterprozess für eine kompilierte Konfiguration
(var/config/config.json eines Builds oder Deploy-Artefakts) auf.
"""

import subprocess
import sys
from pathlib import Path

from cli.py.util.roots import package_root

SITE_PATHS_SCRIPT = package_root() / "scripts" / "site-paths.py"


def site_paths_json(config: Path) -> str:
    """Wege der Site als JSON aus scripts/site-paths.py für config.

    Scheitert das Skript, folgt ein RuntimeError mit dessen Meldung.
    """
    result = subprocess.run(
        [sys.executable, str(SITE_PATHS_SCRIPT), str(config)],
        capture_output=True,
        text=True,
        check=False,
    )
    if result.returncode != 0:
        detail = result.stderr.strip() or f"Exit {result.returncode}"
        raise RuntimeError(f"Wege der Site nicht bestimmbar: {detail}")
    return result.stdout.strip()
