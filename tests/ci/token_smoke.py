import importlib.util
import os
import re
import stat
import sys
from pathlib import Path

import requests
from plumbum import FG, local

from cli.py.deploy.sftp_lib import SftpClient
from cli.py.deploy.slot_store import SlotStore
from cli.py.pipeline_cfg import PipelineCfg
from cli.py.task.dispatch import TaskDispatch
from cli.py.task.task import Task
from mailpit import MailpitClient, message_subject

APP_ROOT = Path(__file__).resolve().parents[2]
SITE_PATHS = APP_ROOT / "scripts" / "site-paths.py"
TOKEN_RE = re.compile(r"^[0-9a-f]{32}$")
TOKEN_TASK = "token_add"
PROFILE_ENV = "CI_TOKEN_PROFILE"
PLACEHOLDER_RE = re.compile(r"\{(profile|lang)\}")
USAGE = (
    "Aufruf: token_smoke.py CONFIG_JSON "
    "(kompilierte Konfiguration des Artefakts)"
)


def main(argv=None) -> int:
    argv = sys.argv[1:] if argv is None else argv
    if len(argv) != 1:
        print(f"[token-smoke] {USAGE}", file=sys.stderr)
        return 1
    try:
        page = site_token_page(argv[0])
        if page is None:
            print("[token-smoke] keine Token-Seite")
            return 0
        smoke = TokenSmoke(
            deploy_cfg=PipelineCfg("deploy"),
            runtime_cfg=PipelineCfg("runtime"),
            mailpit=MailpitClient(),
            token_path=page["path"],
            private_artifact=page["private_artifact"],
        )
        smoke.run(os.environ)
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


def site_token_page(config: str) -> dict | None:
    """Erste Seite mit private_artifact (path, private_artifact)."""
    site_paths = load_site_paths()
    try:
        data = site_paths.site_definition(
            site_paths.template_path(Path(config))
        )
    except site_paths.SitePathsError as error:
        raise RuntimeError(
            f"[token-smoke] Site-Definition nicht lesbar: {error}"
        ) from None
    return next(
        (
            {
                "path": page["path"],
                "private_artifact": page["private_artifact"],
            }
            for page in site_paths.entries(data, "pages")
            if isinstance(page.get("private_artifact"), str)
            and isinstance(page.get("path"), str)
        ),
        None,
    )


def private_artifact_re(pattern: str) -> re.Pattern:
    """Regex zum Muster private_artifact; Gruppe profile."""
    parts = []
    profile_seen = False
    pos = 0
    for match in PLACEHOLDER_RE.finditer(pattern):
        parts.append(re.escape(pattern[pos:match.start()]))
        if match.group(1) == "lang":
            parts.append(r"[^/.]+")
        elif profile_seen:
            parts.append(r"(?P=profile)")
        else:
            parts.append(r"(?P<profile>[A-Za-z0-9_.-]+)")
            profile_seen = True
        pos = match.end()
    parts.append(re.escape(pattern[pos:]))
    return re.compile("".join(parts))


def profiles_from_artifacts(pattern: str, paths) -> list[str]:
    """Profile der privaten Artefakte (Pfade relativ zum Cache)."""
    regex = private_artifact_re(pattern)
    profiles = set()
    for path in paths:
        match = regex.fullmatch(str(path))
        if match:
            profiles.add(match.group("profile"))
    return sorted(profiles)


def smoke_profiles(pattern: str, environ, cache_paths) -> list[str]:
    """CI_TOKEN_PROFILE übersteuert; sonst Profile aus dem Cache.

    cache_paths wird nur ohne CI_TOKEN_PROFILE aufgerufen.
    """
    profile = environ.get(PROFILE_ENV)
    if profile:
        return [profile]
    profiles = profiles_from_artifacts(pattern, cache_paths())
    if not profiles:
        raise RuntimeError(
            "[token-smoke] Kein privates Artefakt zum Muster "
            f"{pattern} im HTML-Cache"
        )
    return profiles


def walk_files(client, root: str, prefix: str = ""):
    """Dateipfade unter root, relativ zu root."""
    for entry in client.listdir_attr(f"{root}/{prefix}".rstrip("/")):
        rel = f"{prefix}{entry.filename}"
        if stat.S_ISDIR(entry.st_mode or 0):
            yield from walk_files(client, root, f"{rel}/")
        else:
            yield rel


class TokenSmoke:
    def __init__(
        self,
        deploy_cfg,
        runtime_cfg,
        mailpit: MailpitClient,
        token_path: str,
        private_artifact: str,
    ):
        self.deploy_cfg = deploy_cfg
        self.runtime_cfg = runtime_cfg
        self.mailpit = mailpit
        self.token_path = token_path
        self.private_artifact = private_artifact

    def run(self, environ) -> None:
        profiles = smoke_profiles(
            self.private_artifact, environ, self.cache_paths
        )
        for profile in profiles:
            token = self.rotate_and_read_token(profile)
            print(
                f"[token-smoke] Token aus Task-Mail gelesen: {token}",
                file=sys.stderr,
            )
            self.run_playwright(profile, token)

    def cache_paths(self) -> list[str]:
        with SftpClient(self.deploy_cfg) as client:
            slot_map = SlotStore(client).require_current_slot_map()
            cache_dir = f"{slot_map.app.dir}/var/cache/html"
            return list(walk_files(client, cache_dir))

    def rotate_and_read_token(self, profile: str) -> str:
        total_before = self.mailpit.message_total()
        TaskDispatch(self.deploy_cfg).submit(
            Task(TOKEN_TASK, {"profile": profile})
        )
        message = self.mailpit.wait_for_new_message(total_before)
        subject = message_subject(message)
        assert_token_subject(subject)
        return extract_token(self.mailpit.message_body(message))

    def run_playwright(self, profile: str, token: str) -> None:
        env = {
            **os.environ,
            "PLAYWRIGHT_BASE_URL": self.deploy_cfg["APP_ROOT_URL"],
            "CI_TOKEN": token,
            "CI_TOKEN_PATH": self.token_path,
            "CI_TOKEN_PROFILE": profile,
            "CONTENT_LANGS": self.runtime_cfg["CONTENT_LANGS"],
        }
        # npm-Skript des Gerüsts aus der Paketwurzel (APP_ROOT).
        env.setdefault("APP_PROJECT_ROOT", os.getcwd())
        npm = local["npm"].with_env(**env)
        npm["--prefix", str(APP_ROOT), "run", "qa:smoke:token"] & FG


def assert_token_subject(subject: str) -> None:
    if (
        "/Task]" not in subject
        or "Task abgeschlossen" not in subject
        or TOKEN_TASK not in subject
    ):
        raise RuntimeError(f"[token-smoke] Unerwartetes Mail-Subjekt: {subject!r}")


def extract_token(body: str) -> str:
    tokens = [line.strip() for line in body.splitlines() if TOKEN_RE.match(line.strip())]
    if len(tokens) != 1:
        raise RuntimeError(f"[token-smoke] Erwartet genau einen Token, gefunden: {len(tokens)}")
    return tokens[0]


if __name__ == "__main__":
    sys.exit(main())
