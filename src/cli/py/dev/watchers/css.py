import logging
import os
import shutil
import subprocess

logger = logging.getLogger(__name__)

CSS_DIR = os.path.join("build", "assets", "css")


def resolve_postcss_cmd():
    local = os.path.join(os.getcwd(), "node_modules", ".bin", "postcss")
    if os.path.exists(local):
        return [local]
    if shutil.which("postcss"):
        return ["postcss"]
    return ["npx", "postcss"]


def commands(entries):
    """postcss-Watch-Befehle je Eintrag der CSS-Eingangsliste."""
    postcss = resolve_postcss_cmd()
    return [
        postcss + [source, "-o", target, "--watch"]
        for source, target in entries
    ]


def start(cmds):
    processes = []
    for cmd in cmds:
        logger.info("css watch started: %s", " ".join(cmd))
        processes.append(subprocess.Popen(cmd))
    return processes


def files_fn(template_root):
    def _files():
        css_root = os.path.join(template_root, CSS_DIR)
        files = []
        for root, _dirs, filenames in os.walk(css_root):
            for name in filenames:
                if name.endswith(".css"):
                    files.append(os.path.join(root, name))
        return files

    return _files
