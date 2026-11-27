"""Dev-Werkzeuge folgen der gewählten Vorlagenwurzel (TEMPLATE_PATH)."""

import json
import os
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "src"))

from cli.py.dev.watchers import template_root  # noqa: E402
from tests.py.template_app import make_app  # noqa: E402

TEMPLATE = "vorlagen/andere"


def wait_for(predicate, timeout=15.0):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if predicate():
            return True
        time.sleep(0.1)
    return False


class TemplateApp:
    """Temporärer App-Root mit einer Vorlage unter TEMPLATE."""

    def __init__(self, base):
        self.app = Path(base) / "app"
        self.template = self.app / TEMPLATE
        css_dir = self.template / "build/assets/css"
        css_dir.mkdir(parents=True)
        (self.template / "templates").mkdir()
        (self.template / "templates/base.html.twig").write_text("alt")
        (css_dir / "a.css").write_text(".a { color: red; }\n")
        (css_dir / "entries.json").write_text(json.dumps({
            "entries": [{
                "input": "build/assets/css/a.css",
                "output": "public/css/a.css",
            }],
        }))
        (self.app / "public/css").mkdir(parents=True)
        (self.app / "node_modules").symlink_to(ROOT / "node_modules")
        shutil.copy2(ROOT / "postcss.config.cjs", self.app)


class TemplateRootResolveTest(unittest.TestCase):
    def test_value_wins_over_environment(self):
        with tempfile.TemporaryDirectory() as base:
            app = TemplateApp(base)
            with patch.dict(os.environ, {"TEMPLATE_PATH": "fehlt"}):
                self.assertEqual(
                    str(app.template),
                    template_root.resolve(str(app.app), TEMPLATE),
                )

    def test_missing_root_names_template_path(self):
        with tempfile.TemporaryDirectory() as base:
            with self.assertRaisesRegex(RuntimeError, "TEMPLATE_PATH"):
                template_root.resolve(base, "vorlagen/fehlt")

    def test_css_entries_point_into_selected_root(self):
        with tempfile.TemporaryDirectory() as base:
            app = TemplateApp(base)
            entries = template_root.css_entries(str(app.template))
            self.assertEqual(
                [(str(app.template / "build/assets/css/a.css"),
                  "public/css/a.css")],
                entries,
            )


LOCAL_YAML = (
    "app:\n"
    f"  TEMPLATE_PATH: {TEMPLATE}\n"
    "content:\n"
    "  CONTENT_PATH: {content}\n"
)


def app_env(app):
    env = dict(os.environ)
    env["PATH"] = f"{app / 'bin'}:{env.get('PATH', '')}"
    env["PYTHONPATH"] = str(app / "src")
    env.pop("TEMPLATE_PATH", None)
    return env


class Running:
    """Startet einen Befehl in eigener Prozessgruppe und beendet sie."""

    def __init__(self, cmd, cwd, log):
        self._log = open(log, "w", encoding="utf-8")
        self.proc = subprocess.Popen(
            cmd, cwd=cwd, env=app_env(Path(cwd)), stdout=self._log,
            stderr=subprocess.STDOUT, start_new_session=True,
        )

    def stop(self):
        if self.proc.poll() is None:
            os.killpg(self.proc.pid, signal.SIGTERM)
            try:
                self.proc.wait(timeout=10)
            except subprocess.TimeoutExpired:
                os.killpg(self.proc.pid, signal.SIGKILL)
                self.proc.wait(timeout=10)
        self._log.close()


def contains(path, text):
    return path.is_file() and text in path.read_text(encoding="utf-8")


class DevServerTest(unittest.TestCase):
    """Gestarteter Dev-Server mit Vorlagenwahl aus .local/dev.yaml."""

    def test_running_dev_server_rebuilds_site_and_css(self):
        with tempfile.TemporaryDirectory() as base:
            content = f"{TEMPLATE}/fixtures"
            app = make_app(base, TEMPLATE, LOCAL_YAML.format(content=content))
            log = Path(base) / "dev.log"
            server = Running(
                ["php", "bin/cli", "python", "dev", "--phase", "build",
                 "src/cli/py/dev/dev.py", "--", "--build"],
                app, log,
            )
            try:
                home = app / "var/cache/html/home/de/index.html"
                css_out = app / "public/css/site.css"
                self.assertTrue(
                    wait_for(lambda: contains(log, "Twig-Watch aktiv"), 60),
                    log.read_text(),
                )
                self.assertTrue(wait_for(css_out.is_file, 30))
                self.assertFalse(contains(home, "TWIG-MARKER-84442"))

                twig = app / TEMPLATE / "templates/base.html.twig"
                twig.write_text(
                    twig.read_text() + "<!-- TWIG-MARKER-84442 -->\n"
                )
                self.assertTrue(
                    wait_for(lambda: contains(home, "TWIG-MARKER-84442"), 60),
                    log.read_text(),
                )

                css_in = app / TEMPLATE / "build/assets/css/site.css"
                css_in.write_text(
                    css_in.read_text() + ".css-marker-84442 { color: red; }\n"
                )
                self.assertTrue(
                    wait_for(lambda: contains(css_out, "css-marker-84442"), 30),
                    log.read_text(),
                )
            finally:
                server.stop()


class CssWatchScriptTest(unittest.TestCase):
    """npm run css:watch folgt der Vorlagenwahl der Pipeline-Konfiguration."""

    def test_css_watch_updates_outputs_of_selected_template(self):
        with tempfile.TemporaryDirectory() as base:
            content = f"{TEMPLATE}/fixtures"
            app = make_app(base, TEMPLATE, LOCAL_YAML.format(content=content))
            log = Path(base) / "css.log"
            watcher = Running(["npm", "run", "-s", "css:watch"], app, log)
            try:
                css_out = app / "public/css/cv.css"
                self.assertTrue(wait_for(css_out.is_file, 30), log.read_text())
                css_in = app / TEMPLATE / "build/assets/css/cv/base.css"
                css_in.write_text(
                    css_in.read_text() + ".cv-marker-84442 { color: red; }\n"
                )
                self.assertTrue(
                    wait_for(lambda: contains(css_out, "cv-marker-84442"), 30),
                    log.read_text(),
                )
            finally:
                watcher.stop()


class ContentPreparationTest(unittest.TestCase):
    """bin/content-vorbereiten: ensure_content_path mit echter Konfiguration."""

    def test_empty_content_path_is_filled_from_selected_template(self):
        script = (ROOT / "bin/content-vorbereiten").read_text()
        start = script.index("ensure_content_path() {")
        end = script.index("\n}\n", start) + 3
        function = script[start:end]
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE, LOCAL_YAML.format(content="inhalt"))
            subprocess.run(
                ["bash", "-c",
                 "set -euo pipefail\nPIPELINE=dev\n"
                 ". scripts/pipeline_lib.sh\n" + function
                 + "ensure_content_path\n"
                 + 'test "$CONTENT_PATH_CREATED" = 1\n'],
                cwd=app, env=app_env(app), check=True,
            )
            self.assertEqual(
                (app / TEMPLATE / "fixtures/lebenslauf/daten-demo.yaml")
                .read_bytes(),
                (app / "inhalt/lebenslauf/daten-demo.yaml").read_bytes(),
            )


if __name__ == "__main__":
    unittest.main()
