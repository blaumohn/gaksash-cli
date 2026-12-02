import argparse
import logging
import os
import sys

from cli.py.dev.process_supervisor import ProcessSupervisor
from cli.py.dev.watchers import css, template_root, watch_paths
from cli.py.dev.watchers.file_watcher import FileWatcher
from cli.py.dev.watchers.schedule import (
    schedule_content,
    schedule_twig,
    schedule_watch_paths,
)
from cli.py.pipeline_cfg import PipelineCfg
from cli.py.util.log import Logger
from cli.py.util.roots import package_root, project_root
from cli.py.util.run_helpers import run

logger = logging.getLogger(__name__)

DEV_PIPELINE = "dev"
DEFAULT_PORT = 8080
HOST = "127.0.0.1"


def main():
    Logger("dev", level=logging.INFO)
    try:
        args = parse_args()
        root_path = resolve_root_path()
        os.chdir(root_path)

        # Vorlage und watch-Pfade vor Build und PHP-Server: ein
        # fehlender watch-Pfad beendet dev.py, bevor ein Server läuft.
        sources = WatchSources.resolve(root_path, args.overrides)

        ensure_initial_build(args, root_path)

        supervisor = ProcessSupervisor()
        supervisor.install_signal_handlers()

        start_php_server(root_path, supervisor, args.port)
        file_watcher = setup_watchers(supervisor, root_path, sources)

        exit_code = supervisor.run(file_watcher)
        sys.exit(exit_code)
    except RuntimeError as exc:
        logger.error(str(exc))
        sys.exit(1)


def port_value(raw):
    """Port 1 bis 65535, sonst Abbruch mit --port und dem Wert."""
    try:
        port = int(raw, 10)
    except ValueError:
        port = 0
    if not 1 <= port <= 65535:
        raise argparse.ArgumentTypeError(
            f"ungültiger Port {raw!r} (erlaubt: 1 bis 65535)"
        )
    return port


def parse_args(argv=None):
    parser = argparse.ArgumentParser(
        description="Dev-Server mit Watchern starten."
    )
    parser.add_argument(
        "--build",
        action="store_true",
        help="CV-Build vor dem Start ausfuehren.",
    )
    parser.add_argument(
        "--port",
        type=port_value,
        default=DEFAULT_PORT,
        help=(
            f"Port des PHP-Servers auf {HOST} (Vorgabe: %(default)s)."
        ),
    )
    parser.add_argument(
        "--overrides",
        default=None,
        help=(
            "Config-Overrides als JSON; geht an jeden Aufruf von"
            " bin/cli (build, template watch)."
        ),
    )
    return parser.parse_args(argv)


def resolve_root_path():
    """Projektwurzel (APP_PROJECT_ROOT, sonst die Paketwurzel)."""
    return os.path.realpath(project_root())


class WatchSources:
    """Beobachtete Quellen und Site-Werte der Neubauten."""

    def __init__(self, template, content_path, paths, overrides):
        self.template = template
        self.content_path = content_path
        self.paths = paths
        self.overrides = overrides

    @classmethod
    def resolve(cls, root_path, overrides=None):
        cfg = PipelineCfg("build")
        template = template_root.resolve(
            root_path, cfg.get("TEMPLATE_PATH")
        )
        paths = watch_paths.resolve(root_path, DEV_PIPELINE, overrides)
        content_path = resolve_path(root_path, cfg.get("CONTENT_PATH"))
        return cls(template, content_path, paths, overrides)


def ensure_initial_build(args, root_path):
    if args.build:
        run_cv_build(root_path, args.overrides)


def setup_watchers(supervisor, root_path, sources):
    start_css_watch(supervisor, sources.template)
    file_watcher = FileWatcher()

    def build_fn(build_root):
        # Ein gescheiterter Neubau (etwa halb gespeicherter Inhalt)
        # beendet die Beobachtung nicht; die nächste Änderung baut neu.
        try:
            run_cv_build(build_root, sources.overrides)
        except RuntimeError as exc:
            logger.error(str(exc))

    schedule_content(
        file_watcher, root_path, sources.content_path, build_fn
    )
    schedule_twig(file_watcher, root_path, sources.template, build_fn)
    schedule_watch_paths(
        file_watcher, root_path, sources.paths, build_fn
    )
    file_watcher.start()
    return file_watcher


def php_server_command(root_path, port):
    """PHP-Server: public/ der Projektwurzel, Router aus dem Paket."""
    return [
        "php",
        "-S",
        f"{HOST}:{port}",
        "-t",
        os.path.join(root_path, "public"),
        str(package_root() / "scripts/php-dev-server-router.php"),
    ]


def start_php_server(root_path, supervisor, port):
    cmd = php_server_command(root_path, port)
    process = supervisor.start("php-server", cmd, cwd=root_path)
    print(f"[dev] Dev-Server: http://{HOST}:{port}/", flush=True)
    return process


def start_css_watch(supervisor, template):
    cmds = css.commands(template_root.css_entries(template))
    for index, cmd in enumerate(cmds, start=1):
        logger.info("CSS-Watch gestartet: %s", " ".join(cmd))
        supervisor.start(f"css-{index}", cmd)


def resolve_path(root_path, value):
    if not value:
        return value
    if os.path.isabs(value):
        return value
    return os.path.join(root_path, value)


def run_cv_build(root_path, overrides=None):
    """bin/cli build des Pakets, cwd und Daten in der Projektwurzel."""
    run(
        [
            "php",
            str(package_root() / "bin/cli"),
            "build",
            DEV_PIPELINE,
            "site",
            *watch_paths.overrides_args(overrides),
        ],
        cwd=root_path,
        env=template_root.cli_env(root_path),
    )


if __name__ == "__main__":
    main()
