"""Veröffentlicht den gebauten Inhalt einer Vorlage ohne Deploy.

Aufruf über bin/cli publish; Argumente sind die public-Ziele des
Build-Plans relativ zu public/ (Datei oder Ordner). Lädt
var/cache/html nach <app>/var/tmp/publish/html und jedes public-Ziel
nach <app>/var/tmp/publish/public/<ziel> und sendet den Task publish.
"""

import os
import re
import subprocess
import sys
from pathlib import Path

import requests
import requests.exceptions

from cli.py.deploy.sftp_lib import SftpClient
from cli.py.deploy.site_paths import site_paths_json
from cli.py.deploy.slot_store import SlotStore
from cli.py.deploy.tree_uploader import SftpTreeUploader
from cli.py.pipeline_cfg import PipelineCfg
from cli.py.task.dispatch import TaskDispatch
from cli.py.task.task import Task
from cli.py.util.log import Logger
from cli.py.util.roots import (
    PROJECT_ROOT_ENV,
    package_root,
    project_root,
)

_LOCAL_HTML_PATH = Path("var/cache/html")
_LOCAL_PUBLIC_PATH = Path("public")
_STAGING_SUBPATH = "var/tmp/publish"
PUBLISH_TASK = "publish"
# Kompilierte Konfiguration des Builds unter der Projektwurzel (cwd
# des Python-Runners); aus ihr stammt TEMPLATE_PATH der
# veröffentlichten Site.
_BUILD_CONFIG_PATH = Path("var/config/config.json")


def main(argv=None) -> None:
    public_targets = sys.argv[1:] if argv is None else list(argv)
    log = Logger("publish")
    cfg = PipelineCfg("deploy")
    smoke_cfg = PipelineCfg("runtime")
    log(f"Verbinde zu {_format_target(cfg)}")
    _html_quality_check(log)
    _upload_and_dispatch(cfg, log, public_targets)
    _smoke_check(cfg, smoke_cfg, log)
    _accessibility_check(cfg, smoke_cfg, log)


def _npm_run(script, env=None) -> None:
    """npm-Skript des Gerüsts aus der Paketwurzel.

    Die Projektwurzel geht über APP_PROJECT_ROOT an das Skript.
    """
    env = dict(os.environ if env is None else env)
    env[PROJECT_ROOT_ENV] = str(project_root())
    subprocess.run(
        ["npm", "--prefix", str(package_root()), "run", script],
        check=True,
        env=env,
    )


def _html_quality_check(log) -> None:
    log("Prüfe lokalen HTML-Cache")
    _npm_run("qa:html")


def _upload_and_dispatch(cfg, log, public_targets=()) -> None:
    sources = _public_sources(public_targets)
    with SftpClient(cfg) as client:
        slot = SlotStore(client).current_slot_map()
        if slot is None:
            raise RuntimeError("Kein aktiver Slot — publish nicht möglich")
        staging = f"{slot.app.dir}/{_STAGING_SUBPATH}"
        uploader = SftpTreeUploader(client, log)
        log(f"Lade HTML-Cache nach {staging}/html")
        uploader.upload_dir(_LOCAL_HTML_PATH, f"{staging}/html")
        for target, source in sources:
            remote = f"{staging}/public/{target}"
            log(f"Lade public-Ziel {target} nach {remote}")
            if source.is_dir():
                uploader.upload_dir(source, remote)
            else:
                uploader.upload_file(source, remote)
        TaskDispatch(cfg, log).submit(Task(PUBLISH_TASK, {}))


def _public_sources(public_targets) -> list[tuple[str, Path]]:
    """(Ziel ohne abschließendes /, lokaler Pfad unter public/).

    Ein fehlendes Ziel ist ein Fehler, bevor etwas hochgeladen wird.
    """
    sources = []
    for raw in public_targets:
        target = raw.strip("/")
        source = _LOCAL_PUBLIC_PATH / target
        if not target or not source.exists():
            raise RuntimeError(
                f"public-Ziel des Build-Plans fehlt lokal: {source}"
            )
        sources.append((target, source))
    return sources


_HTML_RE = re.compile(r"<html", re.IGNORECASE)
_TITLE_RE = re.compile(
    r"<title[^>]*>(.*?)</title\s*>", re.IGNORECASE | re.DOTALL
)


def _smoke_check(cfg, smoke_cfg, log) -> None:
    url = cfg.get("APP_ROOT_URL", "")
    if not url:
        log("Warnung: APP_ROOT_URL nicht konfiguriert — Smoke übersprungen")
        return
    lang = smoke_cfg["CONTENT_LANGS"].split(",")[0].strip()
    resp = requests.get(url, timeout=10, allow_redirects=True,
                        headers={"Accept-Language": lang})
    if resp.status_code != 200:
        raise RuntimeError(f"Smoke fehlgeschlagen: HTTP {resp.status_code} — {url}")
    if not _HTML_RE.search(resp.text):
        raise RuntimeError(
            f"Smoke: <html fehlt — {url}"
        )
    title = _TITLE_RE.search(resp.text)
    if title is None or not title.group(1).strip():
        raise RuntimeError(
            f"Smoke: <title> fehlt oder ist leer — {url}"
        )
    log(f"Smoke bestanden: {url}")


def _accessibility_check(cfg, smoke_cfg, log) -> None:
    url = cfg.get("APP_ROOT_URL", "")
    if not url:
        log("Warnung: APP_ROOT_URL nicht konfiguriert — A11y-QA übersprungen")
        return
    env = os.environ.copy()
    env["PLAYWRIGHT_BASE_URL"] = url.rstrip("/")
    env["CONTENT_LANGS"] = smoke_cfg["CONTENT_LANGS"]
    try:
        env["SMOKE_SITE"] = site_paths_json(_BUILD_CONFIG_PATH)
    except RuntimeError as exc:
        raise RuntimeError(f"A11y-QA fehlgeschlagen — {exc}") from exc
    log(f"Prüfe A11y: {env['PLAYWRIGHT_BASE_URL']}")
    _npm_run("qa:a11y:ensure-browser", env)
    _npm_run("qa:a11y", env)


def _format_target(cfg) -> str:
    return f"{cfg['SFTP_HOST']}:{cfg['SFTP_PORT']}{cfg['SFTP_SERVER_DIR']}"


if __name__ == "__main__":
    main()
