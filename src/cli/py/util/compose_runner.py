import atexit
import glob
import hashlib
import json
import logging
import os
import re
import shutil
import subprocess
import tempfile
import uuid
from pathlib import Path

from cli.py.util.roots import package_root, project_root

COMPOSE_RELATIVE = "src/resources/ci/docker-compose.ci.yml"
PROJECT_ROOT_VAR = "CI_PROJECT_ROOT"
DEV_SCRIPT_VAR = "CI_DEV_SCRIPT"
# Skript des Dev-Laufs relativ zur Paketwurzel.
DEV_SCRIPT_IN_PACKAGE = "bin/ci"
# Dienste der Compose-Datei, die die Projektwurzel als /repo sehen.
REPO_SERVICES = ("dev-smoke", "apache-test", "ci-driver")
logger = logging.getLogger(__name__)
_overrides: dict[str, str | None] = {}


def compose_file() -> Path:
    """Compose-Datei aus dem Paket, nicht aus dem Arbeitsordner."""
    return package_root() / COMPOSE_RELATIVE


def _repository_urls(root: Path) -> list[str]:
    """url aller path-Einträge unter repositories der composer.json."""
    manifest = root / "composer.json"
    if not manifest.is_file():
        return []
    try:
        data = json.loads(manifest.read_text(encoding="utf-8"))
    except ValueError as exc:
        raise RuntimeError(f"[runner] {manifest}: {exc}") from exc
    repos = data.get("repositories", []) if isinstance(data, dict) else []
    if isinstance(repos, dict):
        repos = list(repos.values())
    return [
        repo["url"]
        for repo in repos
        if isinstance(repo, dict)
        and repo.get("type") == "path"
        and isinstance(repo.get("url"), str)
        and repo["url"]
    ]


def _expand(root: Path, url: str) -> list[str]:
    """Ordner zu einer url; relativ zur Projektwurzel, mit (*)."""
    pattern = os.path.expanduser(url)
    if not os.path.isabs(pattern):
        pattern = os.path.join(root, pattern)
    found = [m for m in sorted(glob.glob(pattern)) if os.path.isdir(m)]
    if not found:
        logger.warning("[runner] path-Repository fehlt: %s", url)
    return [os.path.realpath(m) for m in found]


def path_repositories(root: Path) -> list[str]:
    """Absolute Ordner der path-Repositories aus composer.json.

    Relative Angaben gelten relativ zur Projektwurzel. Fehlende
    Ordner entfallen mit Warnung.
    """
    found = [
        folder
        for url in _repository_urls(root)
        for folder in _expand(root, url)
    ]
    return list(dict.fromkeys(found))


def override_data(folders: list[str]) -> dict:
    """Override der Compose-Datei: Ordner lesend am selben Pfad."""
    volumes = [
        {
            "type": "bind",
            "source": folder,
            "target": folder,
            "read_only": True,
        }
        for folder in folders
    ]
    return {
        "services": {
            name: {"volumes": volumes} for name in REPO_SERVICES
        }
    }


def _remove(folder: str) -> None:
    shutil.rmtree(folder, ignore_errors=True)


def override_file(root: Path) -> str | None:
    """Erzeugte Override-Datei; None ohne path-Repositories."""
    key = str(root)
    if key not in _overrides:
        folders = path_repositories(root)
        if not folders:
            _overrides[key] = None
        else:
            work = tempfile.mkdtemp(prefix="ci-compose-")
            atexit.register(_remove, work)
            target = os.path.join(work, "docker-compose.override.json")
            with open(target, "w", encoding="utf-8") as handle:
                json.dump(override_data(folders), handle, indent=1)
            _overrides[key] = target
    return _overrides[key]


def package_name() -> str:
    """Name des Pakets aus der composer.json der Paketwurzel."""
    manifest = package_root() / "composer.json"
    try:
        data = json.loads(manifest.read_text(encoding="utf-8"))
        name = data["name"]
    except (OSError, ValueError, KeyError, TypeError) as exc:
        raise RuntimeError(f"[runner] {manifest}: {exc}") from exc
    if not isinstance(name, str) or not name:
        raise RuntimeError(f"[runner] {manifest}: name fehlt")
    return name


def geruest_is_root() -> bool:
    """Ist das Gerüst selbst die Projektwurzel (Gerüst-Repo)?"""
    return project_root() == package_root()


def _script_relative(script: str) -> str:
    """Pfad des Paket-Skripts relativ zur Projektwurzel."""
    if geruest_is_root():
        return script
    return f"vendor/{package_name()}/{script}"


def dev_script(script: str = DEV_SCRIPT_IN_PACKAGE) -> str:
    """Pfad eines Skripts des Pakets im Container (Standard: bin/ci).

    SCRIPT ist relativ zur Paketwurzel. Im Gerüst-Repo (Projekt ist das
    Paket) /repo/<SCRIPT>, sonst vendor/<Paket>/<SCRIPT> des Projekts.
    Composer legt path-Repositories als Symlink an; im Container wäre
    dessen Ziel leer. Deshalb zählt der echte Pfad: innerhalb der
    Projektwurzel /repo/<rel>, sonst der absolute Pfad auf dem Rechner
    (dort bindet override_file das Paket am realpath ein).
    """
    root = project_root()
    real = Path(os.path.realpath(root / _script_relative(script)))
    try:
        inside = real.relative_to(os.path.realpath(root))
    except ValueError:
        return str(real)
    return f"/repo/{inside.as_posix()}"


def require_dev_script(script: str = DEV_SCRIPT_IN_PACKAGE) -> str:
    """dev_script(SCRIPT); fehlt die Datei, RuntimeError mit Pfad."""
    expected = project_root() / _script_relative(script)
    if not expected.is_file():
        raise RuntimeError(
            f"[runner] Skript des Pakets fehlt: {expected} "
            "(composer install im Projekt ausführen)"
        )
    return dev_script(script)


def compose_env(env=None) -> dict[str, str]:
    """Umgebung mit Projektwurzel und Dev-Skript für Compose."""
    result = dict(os.environ if env is None else env)
    result[PROJECT_ROOT_VAR] = str(project_root())
    result[DEV_SCRIPT_VAR] = dev_script()
    return result


def project_name(root: Path) -> str:
    """Compose-Projektname: Ordnername klein plus Hash des Pfads."""
    base = re.sub(r"[^a-z0-9-]+", "-", root.name.lower()).strip("-")
    digest = hashlib.sha256(str(root).encode("utf-8")).hexdigest()
    return f"{base or 'projekt'}-{digest[:8]}"


def compose_prefix() -> list[str]:
    """docker compose mit Paket-Datei, Paketwurzel und Override."""
    cmd = [
        "docker",
        "compose",
        "-p",
        project_name(project_root()),
        "--project-directory",
        str(package_root()),
        "-f",
        str(compose_file()),
    ]
    override = override_file(project_root())
    if override is not None:
        cmd += ["-f", override]
    return cmd


def build_run_id(prefix: str) -> str:
    return f"{prefix}-{uuid.uuid4().hex}"


def runner_env(prefix: str) -> dict[str, str]:
    env = compose_env()
    env["PIPELINE_RUN_ID"] = build_run_id(prefix)
    return env


def compose_cmd(*args) -> list[str]:
    return [*compose_prefix(), *args]


def compose(*args, check=True, label: str = "", env=None, capture_output=False) -> subprocess.CompletedProcess:
    return run(
        compose_cmd(*args),
        check=check,
        label=label,
        env=compose_env(env),
        capture_output=capture_output,
    )


def run(cmd, check=True, label: str = "", env=None, capture_output=False) -> subprocess.CompletedProcess:
    result = subprocess.run(cmd, env=env, capture_output=capture_output, text=capture_output)
    if check and result.returncode != 0:
        context = label if label else " ".join(cmd)
        raise RuntimeError(f"[runner] Fehlgeschlagen: {context} (Exit-Code: {result.returncode})")
    return result
