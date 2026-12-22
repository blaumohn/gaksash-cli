import logging
import os
import sys
from pathlib import Path

from cli.py.ci import log_filter
from cli.py.util.compose_runner import (
    build_run_id,
    compose,
    compose_cmd,
    geruest_is_root,
    require_dev_script,
    run,
    runner_env,
)
from cli.py.util.log import Logger
from cli.py.util.roots import project_root

CI_SERVICE_DRIVER = "ci-driver"
USAGE = "Usage: runner.py <pipeline>"
logger = logging.getLogger(__name__)

CI_TEST_CASES = (
    ("test-admin-deploy", None),
    ("test-push-deploy", None),
    ("test-composer-lock-changed", None),
    ("test-rollback", '{"APP_ROOT_URL":"http://smoke-unreachable"}'),
)

# Demo-Sites der CI: versionierte Liste außerhalb des Gerüsts (je
# Zeile ein Site-Ordner relativ zur Projektwurzel, # und Leerzeilen
# zählen nicht); je Eintrag ein Testfall CI_SITE_TEST_CASE mit
# CI_SITE=<Eintrag>. Eine relative Liste gilt ebenfalls relativ zur
# Projektwurzel.
DEMO_SITES_FILE = "pipeline-config/demo-sites.txt"
DEMO_SITES_ENV = "CI_DEMO_SITES_FILE"
CI_SITE_TEST_CASE = "test-site"

SUPPRESS_ERROR_TYPES: dict[str, set[str]] = {
    "test-rollback": {"ConnectionError", "RuntimeError"},
}


def main() -> int:
    Logger("ci")
    pipeline = resolve_pipeline(sys.argv[1:])
    if pipeline is None:
        logger.error(USAGE)
        return 1
    try:
        if pipeline == "dev":
            return run_dev()
        return run_pipeline(pipeline)
    except RuntimeError as exc:
        logger.error(str(exc))
        return 1


def resolve_pipeline(args) -> str | None:
    if len(args) != 1:
        return None
    pipeline = args[0].strip()
    if not pipeline:
        return None
    return pipeline


CI_SERVICE_DEV = "dev-smoke"
CI_SERVICE_APACHE = "apache-test"
CI_README_DEV_UX_SCRIPT = "tests/ci/readme-dev-user-flow.sh"


def run_dev() -> int:
    """dev-smoke, dann apache-test, dann README-Ablauf.

    Das Skript des Pakets muss im Projekt liegen. apache-test (Tests
    des Gerüsts) läuft nur im Gerüst-Repo, der README-Ablauf nur, wenn
    das Projekt tests/ci/readme-dev-user-flow.sh hat. Der erste Schritt
    mit Fehler beendet den Lauf mit seinem Exit-Code.
    """
    require_dev_script()
    rc = compose(
        "up",
        "--remove-orphans",
        "--build",
        "--exit-code-from",
        CI_SERVICE_DEV,
        CI_SERVICE_DEV,
        check=False,
    ).returncode
    if rc != 0:
        return rc
    if geruest_is_root():
        rc = compose(
            "up",
            "--build",
            "--exit-code-from",
            CI_SERVICE_APACHE,
            CI_SERVICE_APACHE,
            check=False,
        ).returncode
        if rc != 0:
            return rc
    if not (project_root() / CI_README_DEV_UX_SCRIPT).is_file():
        return 0
    return compose(
        "run",
        "--rm",
        "--no-deps",
        CI_SERVICE_DEV,
        "bash",
        f"/repo/{CI_README_DEV_UX_SCRIPT}",
        check=False,
    ).returncode


def run_pipeline(pipeline: str) -> int:
    try:
        sites = demo_sites(pipeline)
    except RuntimeError as exc:
        logger.error(str(exc))
        return 1
    try:
        build_image()
        reset_deploy()
        start_helpers()
        run_content_sftp_relative_test(pipeline)
        run_content_sftp_absolute_test(pipeline)
        run_tests(pipeline, sites)
        return 0
    except RuntimeError as exc:
        logger.error(str(exc))
        dump_diagnostics()
        return 1
    finally:
        down_stack()


def build_image() -> None:
    compose("build", label="Image-Build")


def reset_deploy() -> None:
    compose("down", "--remove-orphans", label="Stack-Reset")
    run(["docker", "volume", "rm", "ci_deploy"], check=False)


def start_helpers() -> None:
    compose(
        "up",
        "-d",
        "--wait",
        "sftp-server",
        "ci-web",
        "mailpit",
        label="Hilfsdienste",
    )


def demo_sites_file() -> Path:
    path = Path(os.environ.get(DEMO_SITES_ENV) or DEMO_SITES_FILE)
    return path if path.is_absolute() else project_root() / path


def demo_sites(pipeline: str) -> list[str]:
    """Einträge der Demo-Site-Liste mit Ordner und Site-Datei."""
    path = demo_sites_file()
    if not path.is_file():
        logger.info(
            "[runner] Hinweis: Demo-Site-Liste fehlt (%s)",
            path,
        )
        return []
    root = project_root()
    sites = []
    for raw in path.read_text(encoding="utf-8").splitlines():
        site = raw.strip()
        if not site or site.startswith("#"):
            continue
        folder = root / site
        if not folder.is_dir():
            raise RuntimeError(
                f"[runner] {path}: Site-Ordner fehlt: {site}"
            )
        if not (folder / f"{pipeline}.yaml").is_file():
            raise RuntimeError(
                f"[runner] {path}: Site-Datei fehlt: "
                f"{site}/{pipeline}.yaml"
            )
        sites.append(site)
    return sites


def run_tests(pipeline: str, sites: list[str]) -> None:
    for test_case, overrides in CI_TEST_CASES:
        run_test_prepare(pipeline)
        run_test_case(pipeline, test_case, overrides)
    for site in sites:
        run_test_prepare(pipeline)
        run_test_case(pipeline, CI_SITE_TEST_CASE, None, site)


def run_test_prepare(
    pipeline: str, content_path: str | None = None
) -> None:
    env = pipeline_test_env(pipeline, "test-prepare")
    env["CI_CONTENT_PREPARE_SCRIPT"] = "bin/content-vorbereiten"
    if content_path is not None:
        env["CI_CONTENT_PATH"] = content_path
    result = compose(
        "run",
        "--rm",
        "--no-deps",
        CI_SERVICE_DRIVER,
        env=env,
        label="Test-Vorbereitung",
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError(
            f"[runner] Test-Vorbereitung fehlgeschlagen "
            f"(Exit-Code: {result.returncode})"
        )


def run_test_case(
    pipeline: str, test_case: str, overrides: str | None, site: str = ""
) -> None:
    suppress_types = SUPPRESS_ERROR_TYPES.get(test_case, set())
    label = f"{test_case} ({site})" if site else test_case
    print(f"[runner] Testfall: {label}", flush=True)
    if suppress_types:
        returncode = _run_filtered_test(
            pipeline, test_case, overrides, suppress_types
        )
    else:
        returncode = _compose_test(
            pipeline, test_case, overrides, site
        ).returncode
    if returncode != 0:
        raise RuntimeError(
            f"[runner] Fehlgeschlagen: Testfall: {label} "
            f"(Exit-Code: {returncode})"
        )
    print(f"[runner] Testfall OK: {label}", flush=True)


def _run_filtered_test(
    pipeline: str,
    test_case: str,
    overrides: str | None,
    suppress_types: set[str],
) -> int:
    env = pipeline_test_env(pipeline, test_case, overrides)
    cmd = compose_cmd(
        "run",
        "--rm",
        "--no-deps",
        "-e",
        f"CI_TEST_CASE={test_case}",
        CI_SERVICE_DRIVER,
    )
    return log_filter.run_filtered(cmd, env, suppress_types)


def _compose_test(
    pipeline: str, test_case: str, overrides: str | None, site: str = ""
):
    env = pipeline_test_env(pipeline, test_case, overrides, site)
    return compose(
        "run",
        "--rm",
        "--no-deps",
        "-e",
        f"CI_TEST_CASE={test_case}",
        CI_SERVICE_DRIVER,
        env=env,
        label=f"Testfall: {test_case}",
        check=False,
    )


def run_content_sftp_relative_test(pipeline: str) -> None:
    content_path = ".local/content"
    run_test_prepare(pipeline, content_path)
    env = pipeline_test_env(pipeline, "content-relativ")
    env["CI_CONTENT_PATH"] = content_path
    _run_content_test("content-relativ", env, [])


def run_content_sftp_absolute_test(pipeline: str) -> None:
    content_path = f"/tmp/{build_ci_run_id('content')}"
    run_test_prepare(pipeline, content_path)
    env = pipeline_test_env(pipeline, "content-absolut")
    env["CI_CONTENT_PATH"] = content_path
    _run_content_test("content-absolut", env, [])


def _run_content_test(
    test_case: str, env: dict, vol_args: list[str]
) -> None:
    print(f"[runner] Testfall: {test_case}", flush=True)
    result = compose(
        "run",
        "--rm",
        "--no-deps",
        "-e",
        "CI_TEST_CASE=",
        *vol_args,
        CI_SERVICE_DRIVER,
        env=env,
        label=f"Testfall: {test_case}",
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError(
            f"[runner] Fehlgeschlagen: Testfall: {test_case} "
            f"(Exit-Code: {result.returncode})"
        )
    print(f"[runner] Testfall OK: {test_case}", flush=True)


def pipeline_test_env(
    pipeline: str,
    test_case: str,
    overrides: str | None = None,
    site: str = "",
) -> dict[str, str]:
    env = runner_env(f"ci-{test_case}")
    env["PIPELINE"] = pipeline
    env["CI_CONTENT_PATH"] = ""
    env["CI_SITE"] = site
    if overrides is not None:
        env["SFTP_DEPLOY_OVERRIDES"] = overrides
    if test_case in SUPPRESS_ERROR_TYPES:
        env["LOG_FORMAT"] = "json"
    return env


def build_ci_run_id(test_case: str) -> str:
    return build_run_id(f"ci-{test_case}")


def dump_diagnostics() -> None:
    for service in ("ci-web", "sftp-server", "mailpit"):
        print(f"\n[runner] === Logs: {service} ===", flush=True)
        compose("logs", "--no-color", "--tail=50", service, check=False)
    print("\n[runner] === Stack-Status ===", flush=True)
    compose("ps", check=False)


def down_stack() -> None:
    compose("down", "--remove-orphans", check=False)


if __name__ == "__main__":
    sys.exit(main())
