import argparse
import logging
import os
import sys

from cli.py.dev.process_supervisor import ProcessSupervisor
from cli.py.dev.watchers import css, template_root
from cli.py.dev.watchers.file_watcher import FileWatcher
from cli.py.dev.watchers.schedule import schedule_twig, schedule_yaml
from cli.py.pipeline_cfg import PipelineCfg
from cli.py.util.log import Logger
from cli.py.util.run_helpers import run

logger = logging.getLogger(__name__)

ROOT_PATH = os.getcwd()
DEV_PIPELINE = "dev"
DEFAULT_PORT = 8080
HOST = "127.0.0.1"


def main():
    Logger("dev", level=logging.INFO)
    try:
        args = parse_args()
        root_path = resolve_root_path()
        os.chdir(root_path)

        ensure_initial_build(args, root_path)

        supervisor = ProcessSupervisor()
        supervisor.install_signal_handlers()

        start_php_server(root_path, supervisor, args.port)
        file_watcher = setup_watchers(
            supervisor,
            root_path
        )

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
            f"Port des PHP-Servers auf {HOST}"
            " (Vorgabe: %(default)s)."
        ),
    )
    return parser.parse_args(argv)


def resolve_root_path():
    return os.path.realpath(ROOT_PATH)


def ensure_initial_build(args, root_path):
    if args.build:
        run_cv_build(root_path)


def setup_watchers(supervisor, root_path):
    cfg = PipelineCfg("build")
    template = template_root.resolve(
        root_path, cfg.get("TEMPLATE_PATH")
    )
    start_css_watch(supervisor, template)
    file_watcher = FileWatcher()
    data_path = resolve_yaml_input(root_path, cfg)

    def build_fn(build_root):
        run_cv_build(build_root)

    schedule_yaml(
        file_watcher,
        root_path,
        data_path,
        build_fn
    )
    schedule_twig(file_watcher, root_path, template, build_fn)
    file_watcher.start()
    return file_watcher


def start_php_server(root_path, supervisor, port):
    cmd = [
        "php",
        "-S",
        f"{HOST}:{port}",
        "-t",
        "public",
        "scripts/php-dev-server-router.php",
    ]
    process = supervisor.start("php-server", cmd, cwd=root_path)
    print(f"[dev] Dev-Server: http://{HOST}:{port}/", flush=True)
    return process


def start_css_watch(supervisor, template):
    cmds = css.commands(template_root.css_entries(template))
    for index, cmd in enumerate(cmds, start=1):
        logger.info("CSS-Watch gestartet: %s", " ".join(cmd))
        supervisor.start(f"css-{index}", cmd)


def resolve_yaml_input(root_path, cfg: PipelineCfg):
    content_path = cfg.get("CONTENT_PATH")
    resolved = resolve_path(root_path, content_path)
    return os.path.join(resolved, "lebenslauf")


def resolve_path(root_path, value):
    if not value:
        return value
    if os.path.isabs(value):
        return value
    return os.path.join(root_path, value)


def run_cv_build(root_path):
    run(
        ["php", "bin/cli", "build", DEV_PIPELINE, "site"],
        cwd=root_path,
    )


if __name__ == "__main__":
    main()
