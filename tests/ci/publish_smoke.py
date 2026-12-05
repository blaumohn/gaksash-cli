"""Publish-Smoke der CI, vorlagenneutral.

Aufruf nach bin/cli publish mit --overrides {"SITE_NAME": WERT}:

    publish_smoke.py CONFIG_JSON WERT

CONFIG_JSON ist die von publish kompilierte Konfiguration
(var/config/config.json). Die Startseite ist die Seite mit Weg / der
Site-Definition, Sprache die erste aus CONTENT_LANGS. Zuerst muss das
lokale Artefakt der Startseite WERT enthalten (sonst zeigt die Vorlage
SITE_NAME nicht auf /), danach die entfernte Startseite.
"""

import importlib.util
import sys
from pathlib import Path

import requests

from cli.py.pipeline_cfg import PipelineCfg

APP_ROOT = Path(__file__).resolve().parents[2]
SITE_PATHS = APP_ROOT / "scripts" / "site-paths.py"
LOCAL_HTML = Path("var/cache/html")
HOME_PATH = "/"
USAGE = "Aufruf: publish_smoke.py CONFIG_JSON WERT"


def main(argv=None) -> int:
    argv = sys.argv[1:] if argv is None else argv
    if len(argv) != 2:
        print(f"[publish-smoke] {USAGE}", file=sys.stderr)
        return 1
    config, value = argv
    try:
        lang = first_lang(PipelineCfg("runtime")["CONTENT_LANGS"])
        artifact = home_artifact(config, lang)
        check_local(LOCAL_HTML / artifact, value)
        root_url = PipelineCfg("deploy")["APP_ROOT_URL"]
        check_remote(home_url(root_url, lang), value)
        return 0
    except (
        KeyError,
        RuntimeError,
        requests.exceptions.RequestException,
    ) as exc:
        print(str(exc), file=sys.stderr)
        return 1


def load_site_paths():
    spec = importlib.util.spec_from_file_location(
        "site_paths", SITE_PATHS
    )
    module = importlib.util.module_from_spec(spec)
    assert spec.loader is not None
    spec.loader.exec_module(module)
    return module


def first_lang(content_langs: str) -> str:
    lang = content_langs.split(",")[0].strip()
    if not lang:
        raise RuntimeError("[publish-smoke] CONTENT_LANGS ist leer")
    return lang


def home_artifact(config: str, lang: str) -> str:
    """Artefakt der Seite / mit {lang} = lang, relativ zu html."""
    site_paths = load_site_paths()
    try:
        data = site_paths.site_definition(
            site_paths.template_path(Path(config))
        )
    except site_paths.SitePathsError as error:
        raise RuntimeError(
            f"[publish-smoke] Site-Definition nicht lesbar: {error}"
        ) from None
    for page in site_paths.entries(data, "pages"):
        artifact = page.get("artifact")
        if page.get("path") == HOME_PATH and isinstance(artifact, str):
            return artifact.replace("{lang}", lang)
    raise RuntimeError(
        f"[publish-smoke] Site-Definition hat keine Seite {HOME_PATH}"
    )


def check_local(path: Path, value: str) -> None:
    text = path.read_text(encoding="utf-8") if path.is_file() else ""
    if value not in text:
        raise RuntimeError(
            f"[publish-smoke] Lokales Artefakt der Startseite ({path}) "
            f"enthält {value} nicht: Die Vorlage muss SITE_NAME auf "
            f"{HOME_PATH} zeigen."
        )
    print(f"[publish-smoke] lokal gefunden: {value} in {path}")


def home_url(root_url: str, lang: str) -> str:
    return f"{root_url.rstrip('/')}{HOME_PATH}?lang={lang}"


def check_remote(url: str, value: str) -> None:
    resp = requests.get(url, timeout=10)
    if resp.status_code != 200:
        raise RuntimeError(
            f"[publish-smoke] HTTP {resp.status_code}: {url}"
        )
    if value not in resp.text:
        raise RuntimeError(
            f"[publish-smoke] Inhalt fehlt: {value} in {url}"
        )
    print(f"[publish-smoke] veröffentlicht: {value} in {url}")


if __name__ == "__main__":
    sys.exit(main())
