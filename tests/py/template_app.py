"""Temporärer App-Root mit der echten Karriere-Vorlage.

Die Vorlage liegt nur unter einer abweichenden Wurzel.

Hilfsmodul für Tests, die echte Befehle (bin/cli, pipeline_lib.sh,
Dev-Server) gegen eine per TEMPLATE_PATH gewählte Wurzel ausführen.
"""

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
APP_COPY = ["src", "bin", "scripts", "public", "composer.json",
            "package.json", "postcss.config.cjs"]
LINKS = ["vendor", "node_modules", ".venv"]


def make_app(base, template, local_yaml=None):
    """App-Root unter base/app; Vorlage liegt nur unter template.

    local_yaml: Inhalt für .local/dev.yaml (lokale Pipeline-Datei).
    """
    app = Path(base) / "app"
    app.mkdir()
    for name in APP_COPY:
        source = ROOT / name
        target = app / name
        if source.is_dir():
            shutil.copytree(
                source, target, symlinks=True,
                ignore=shutil.ignore_patterns(
                    "__pycache__", "css", "js"
                ),
            )
        else:
            shutil.copy2(source, target)
    for name in LINKS:
        (app / name).symlink_to(ROOT / name)
    shutil.copytree(ROOT / "vorlagen" / "karriere", app / template)
    for sub in ["cache/html", "cache/templates", "config", "log",
                "state/locks", "state/tokens", "tmp/captcha",
                "tmp/ratelimit"]:
        (app / "var" / sub).mkdir(parents=True, exist_ok=True)
    if local_yaml is not None:
        (app / ".local").mkdir()
        local = app / ".local" / "dev.yaml"
        local.write_text(local_yaml, encoding="utf-8")
    return app
