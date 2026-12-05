"""Temporärer App-Root mit der echten Karriere-Vorlage.

Die Vorlage liegt nur unter einer abweichenden Wurzel.

Hilfsmodul für Tests, die echte Befehle (bin/cli, pipeline_lib.sh,
Dev-Server) gegen eine per TEMPLATE_PATH gewählte Wurzel ausführen.
"""

import shutil
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
APP_COPY = [
    "src",
    "pipeline-config",
    "bin",
    "scripts",
    "public",
    "composer.json",
    "package.json",
    "postcss.config.cjs",
    "stylelint.config.cjs",
]
LINKS = ["vendor", "node_modules", ".venv"]
PROJECT_LINKS = ["node_modules", ".venv"]
PROBE_NAME = "dev-probe.txt"
PROBE_TEXT = "Probe aus der Projektwurzel\n"
VAR_DIRS = [
    "cache/html",
    "cache/templates",
    "config",
    "log",
    "state/locks",
    "state/tokens",
    "tmp/captcha",
    "tmp/ratelimit",
]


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
            _copy_dir(name, app)
        else:
            shutil.copy2(source, target)
    for name in LINKS:
        (app / name).symlink_to(ROOT / name)
    _add_data(app, template)
    if local_yaml is not None:
        _add_local_yaml(app, local_yaml)
    return app


def make_project(base, template, local_yaml):
    """Projektwurzel ohne Code unter base/projekt.

    Nur Daten und Werkzeug: Vorlage unter template, var-Ordner,
    pipeline-config/ des Repos, .local/dev.yaml, public/ mit
    Probedatei, postcss.config.cjs und Symlinks auf .venv und
    node_modules des Repos.
    """
    project = Path(base) / "projekt"
    project.mkdir()
    _copy_dir("public", project)
    _copy_dir("pipeline-config", project)
    probe = project / "public" / PROBE_NAME
    probe.write_text(PROBE_TEXT, encoding="utf-8")
    shutil.copy2(ROOT / "postcss.config.cjs", project)
    for name in PROJECT_LINKS:
        (project / name).symlink_to(ROOT / name)
    _add_data(project, template)
    _add_local_yaml(project, local_yaml)
    return project


def _copy_dir(name, root):
    """Ordner name des Repos nach root kopieren.

    css/js nur in public/ auslassen (Build-Ausgabe); das
    Gerüst-Skript unter src/resources/assets/js bleibt.
    """
    skipped = ("css", "js") if name == "public" else ()
    shutil.copytree(
        ROOT / name,
        root / name,
        symlinks=True,
        ignore=shutil.ignore_patterns("__pycache__", *skipped),
    )


def _add_data(root, template):
    """Karriere-Vorlage unter template und die var-Ordner."""
    shutil.copytree(ROOT / "vorlagen" / "karriere", root / template)
    for sub in VAR_DIRS:
        (root / "var" / sub).mkdir(parents=True, exist_ok=True)


def _add_local_yaml(root, local_yaml):
    (root / ".local").mkdir()
    local = root / ".local" / "dev.yaml"
    local.write_text(local_yaml, encoding="utf-8")


TEMPLATE_ROOT_ERROR = r"""
require $argv[1];
try {
    App\Http\TemplateRoot::resolve($argv[2], $argv[3]);
} catch (RuntimeException $e) {
    echo $e->getMessage();
    exit(0);
}
fwrite(STDERR, "TemplateRoot nimmt den Wert an: {$argv[3]}\n");
exit(1);
"""


def template_root_error(app, value):
    """Meldung von App\\Http\\TemplateRoot::resolve für value."""
    return subprocess.run(
        [
            "php",
            "-r",
            TEMPLATE_ROOT_ERROR,
            str(ROOT / "vendor" / "autoload.php"),
            str(app),
            value,
        ],
        capture_output=True,
        text=True,
        check=True,
    ).stdout


def error_cases(app, template):
    """Die sechs Fehlerfälle für TEMPLATE_PATH als (Name, Wert).

    Legt dafür einen relativen Symlink auf ein Verzeichnis außerhalb
    des App-Roots und ein Verzeichnis unter public/ an.
    """
    app = Path(app)
    outside = app.parent / "aussen"
    outside.mkdir(exist_ok=True)
    link = app / "vorlagen" / "link-aussen"
    if not link.is_symlink():
        link.symlink_to(Path("..") / ".." / "aussen")
    (app / "public" / "vorlage").mkdir(exist_ok=True)
    return [
        ("leer", ""),
        ("absolut", str(app / template)),
        ("punktpunkt", f"vorlagen/../{template}"),
        ("symlink-aussen", "vorlagen/link-aussen"),
        ("public", "public/vorlage"),
        ("fehlt", "vorlagen/fehlt"),
    ]
