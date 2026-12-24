"""Temporärer App-Root mit der Testvorlage des Gerüsts.

Testvorlage (tests/vorlage) nur unter einer abweichenden Wurzel,
Inhalte der Testvorlage (tests/vorlage/fixtures) unter inhalt/ und die
Pipeline-Dateien der Testinstanz unter pipeline-config/
(TEMPLATE_PATH dort: vorlage).

Hilfsmodul für Tests, die echte Befehle (bin/cli, pipeline_lib.sh,
Dev-Server) gegen eine per TEMPLATE_PATH gewählte Wurzel ausführen.
"""

import json
import shutil
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
TEST_TEMPLATE = ROOT / "tests" / "vorlage"
INSTANCE = ROOT / "tests" / "instanz"
CONTENT = "inhalt"
PIPELINES = ("dev", "preview", "prod")
APP_COPY = [
    "src",
    "bin",
    "scripts",
    "composer.json",
    "package.json",
    "postcss.config.cjs",
    "stylelint.config.cjs",
]
LINKS = ["vendor", "node_modules", ".venv"]
# vendor: der Notizen-Befehl der Testvorlage lädt vendor/autoload.php
# der Projektwurzel (wie in tests/php/Feature/SeparateRootsFeatureTest).
PROJECT_LINKS = ["vendor", "node_modules", ".venv"]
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
    write_public(app)
    for name in LINKS:
        (app / name).symlink_to(ROOT / name)
    _add_data(app, template)
    if local_yaml is not None:
        _add_local_yaml(app, local_yaml)
    return app


def make_project(base, template, local_yaml):
    """Projektwurzel ohne Code unter base/projekt.

    Nur Daten und Werkzeug: Vorlage unter template, var-Ordner,
    Inhalte der Testvorlage, pipeline-config/ der Testinstanz,
    .local/dev.yaml,
    public/ mit Probedatei, postcss.config.cjs und Symlinks auf
    vendor, .venv und node_modules des Repos.
    """
    project = Path(base) / "projekt"
    project.mkdir()
    write_public(project)
    probe = project / "public" / PROBE_NAME
    probe.write_text(PROBE_TEXT, encoding="utf-8")
    shutil.copy2(ROOT / "postcss.config.cjs", project)
    for name in PROJECT_LINKS:
        (project / name).symlink_to(ROOT / name)
    _add_data(project, template)
    _add_local_yaml(project, local_yaml)
    return project


def _copy_dir(name, root):
    """Ordner name des Repos nach root kopieren."""
    shutil.copytree(
        ROOT / name,
        root / name,
        symlinks=True,
        ignore=shutil.ignore_patterns("__pycache__"),
    )


def write_public(root):
    """public/ unter root mit index.php und .htaccess.

    Das Repo versioniert public/ nicht; setup und build erzeugen es
    mit ProjectPublicFiles. Die Hilfe ruft dieselbe Klasse auf, also
    gleicher Inhalt samt eingesetztem Laufzeit-Paket.
    """
    result = subprocess.run(
        [
            "php",
            "-r",
            PUBLIC_PHP,
            str(ROOT / "vendor" / "autoload.php"),
            str(ROOT),
            str(root),
        ],
        capture_output=True,
        text=True,
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError(
            f"public/ unter {root} nicht erzeugt "
            f"({result.returncode}):\n{result.stdout}\n{result.stderr}"
        )


def _add_data(root, template):
    """Testvorlage unter template, Inhalte und Pipeline-Dateien der
    Testinstanz und die var-Ordner."""
    shutil.copytree(TEST_TEMPLATE, root / template)
    shutil.copytree(TEST_TEMPLATE / "fixtures", root / CONTENT)
    config = root / "pipeline-config"
    config.mkdir()
    for pipeline in PIPELINES:
        shutil.copy2(INSTANCE / f"{pipeline}.yaml", config)
    for sub in VAR_DIRS:
        (root / "var" / sub).mkdir(parents=True, exist_ok=True)


def _add_local_yaml(root, local_yaml):
    (root / ".local").mkdir()
    local = root / ".local" / "dev.yaml"
    local.write_text(local_yaml, encoding="utf-8")


def write_offline_composer(app):
    """composer.json und composer.lock des Repos für prepare_deploy_dir.

    Die Pakete der lock kommen als Kopie aus dem vendor des Repos, so
    installiert Composer ohne Netz und ohne Cache.
    """
    app = Path(app)
    shutil.copy2(ROOT / "composer.json", app / "composer.json")
    base = ROOT / "vendor" / "composer"
    installed = json.loads((base / "installed.json").read_text("utf-8"))
    paths = {
        package["name"]: package["install-path"]
        for package in installed["packages"]
    }
    lock = json.loads((ROOT / "composer.lock").read_text("utf-8"))
    for package in lock["packages"]:
        package.pop("source", None)
        source = (base / paths[package["name"]]).resolve(strict=True)
        package["dist"] = {"type": "path", "url": str(source)}
        package["transport-options"] = {"symlink": False}
    (app / "composer.lock").write_text(json.dumps(lock), "utf-8")


PUBLIC_PHP = r"""
require $argv[1];
(new App\Cli\Setup\ProjectPublicFiles($argv[2], $argv[3]))->write();
"""

TEMPLATE_ROOT_ERROR = r"""
require $argv[1];
try {
    Gaksash\Runtime\TemplateRoot::resolve($argv[2], $argv[3]);
} catch (RuntimeException $e) {
    echo $e->getMessage();
    exit(0);
}
fwrite(STDERR, "TemplateRoot nimmt den Wert an: {$argv[3]}\n");
exit(1);
"""


def template_root_error(app, value):
    """Meldung von Gaksash\\Runtime\\TemplateRoot::resolve für value."""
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
