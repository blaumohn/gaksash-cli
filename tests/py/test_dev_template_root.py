"""Dev-Werkzeuge folgen der gewählten Vorlagenwurzel (TEMPLATE_PATH)."""

import json
import os
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time
import unittest
import urllib.error
import urllib.request
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "src"))

import yaml  # noqa: E402

from cli.py.dev import dev  # noqa: E402
from cli.py.dev.watchers import template_root, watch_paths  # noqa: E402
from tests.py.ports import free_port  # noqa: E402
from tests.py.template_app import (  # noqa: E402
    PROBE_NAME,
    PROBE_TEXT,
    error_cases,
    make_app,
    make_project,
    template_root_error,
)
from tests.py.template_deps import require_template_deps  # noqa: E402

TEMPLATE = "vorlagen/andere"
HANDWERK = "vorlagen/handwerk"
DEMO = f"{HANDWERK}/demo-site"
NODE_MODULES = ROOT / HANDWERK / "node_modules"
HANDWERK_SETUP = f".venv/bin/python scripts/site.py {DEMO} setup dev"
# Zeile von build site je Lauf des Handwerk-Befehls.
BUILD_LINE = "Befehl node:"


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
        (css_dir / "entries.json").write_text(
            json.dumps(
                {
                    "entries": [
                        {
                            "input": "build/assets/css/a.css",
                            "output": "public/css/a.css",
                        }
                    ],
                }
            )
        )
        (self.app / "public/css").mkdir(parents=True)
        (self.app / "node_modules").symlink_to(ROOT / "node_modules")
        shutil.copy2(ROOT / "postcss.config.cjs", self.app)


class DevRootsTest(unittest.TestCase):
    """dev.py: Projektwurzel für Daten, Paketwurzel für Code."""

    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.project = os.path.realpath(base.name)

    def test_root_path_is_project_root(self):
        with patch.dict(os.environ, {"APP_PROJECT_ROOT": self.project}):
            self.assertEqual(self.project, dev.resolve_root_path())

    def test_php_server_serves_project_public_with_package_router(self):
        cmd = dev.php_server_command(self.project, 8099)

        self.assertEqual(
            [
                "php",
                "-S",
                "127.0.0.1:8099",
                "-t",
                os.path.join(self.project, "public"),
                str(ROOT / "scripts/php-dev-server-router.php"),
            ],
            cmd,
        )

    def test_server_starts_in_project_root(self):
        calls = []

        class Supervisor:
            def start(self, name, cmd, cwd=None):
                calls.append((name, cmd, cwd))

        dev.start_php_server(self.project, Supervisor(), 8099)

        self.assertEqual(
            [
                (
                    "php-server",
                    dev.php_server_command(self.project, 8099),
                    self.project,
                )
            ],
            calls,
        )

    def test_build_uses_package_cli_in_project_root(self):
        with patch.object(dev, "run") as run:
            dev.run_cv_build(self.project, "{}")

        run.assert_called_once_with(
            [
                "php",
                str(ROOT / "bin/cli"),
                "build",
                "dev",
                "site",
                "--overrides={}",
            ],
            cwd=self.project,
            env={**os.environ, "APP_PROJECT_ROOT": self.project},
        )


class TemplateRootResolveTest(unittest.TestCase):
    """resolve nutzt die Regeln und Meldungen von TemplateRoot."""

    def test_value_wins_over_environment(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            with patch.dict(os.environ, {"TEMPLATE_PATH": "fehlt"}):
                self.assertEqual(
                    os.path.realpath(app / TEMPLATE),
                    template_root.resolve(str(app), TEMPLATE),
                )

    def test_environment_is_used_without_value(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            with patch.dict(os.environ, {"TEMPLATE_PATH": TEMPLATE}):
                self.assertEqual(
                    os.path.realpath(app / TEMPLATE),
                    template_root.resolve(str(app)),
                )

    def test_empty_environment_value_is_checked(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            with (
                patch.dict(os.environ, {"TEMPLATE_PATH": ""}),
                self.assertRaises(RuntimeError) as raised,
            ):
                template_root.resolve(str(app))
            self.assertEqual(
                template_root_error(app, ""), str(raised.exception)
            )

    def test_error_cases_raise_message(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            for name, value in error_cases(app, TEMPLATE):
                with (
                    self.subTest(name),
                    self.assertRaises(RuntimeError) as raised,
                ):
                    template_root.resolve(str(app), value)
                self.assertEqual(
                    template_root_error(app, value),
                    str(raised.exception),
                )

    def test_value_with_leading_dash_is_a_value(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            with self.assertRaises(RuntimeError) as raised:
                template_root.resolve(str(app), "-x")
            self.assertEqual(
                template_root_error(app, "-x"), str(raised.exception)
            )

    def test_css_entries_point_into_selected_root(self):
        with tempfile.TemporaryDirectory() as base:
            app = TemplateApp(base)
            entries = template_root.css_entries(str(app.template))
            self.assertEqual(
                [
                    (
                        str(app.template / "build/assets/css/a.css"),
                        "public/css/a.css",
                    )
                ],
                entries,
            )


def fake_cli(base, stdout="", stderr="", code=0):
    """Paketwurzel, deren bin/cli nur die gegebene Ausgabe liefert."""
    return write_fake_cli(
        base,
        f"fwrite(STDOUT, {json.dumps(stdout)});\n"
        f"fwrite(STDERR, {json.dumps(stderr)});\n"
        f"exit({code});\n",
    )


def write_fake_cli(base, php):
    """Paketwurzel unter base, deren bin/cli den PHP-Code ausführt."""
    package = Path(base) / "fake"
    (package / "bin").mkdir(parents=True)
    (package / "bin/cli").write_text(f"<?php\n{php}", encoding="utf-8")
    return str(package)


class FakeCliTest(unittest.TestCase):
    """Beide Resolver starten das bin/cli der Paketwurzel."""

    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.base = Path(os.path.realpath(base.name))
        # Projektwurzel ohne bin/, getrennt von der Fake-Paketwurzel.
        self.project = self.base / "projekt"
        self.project.mkdir()

    def resolve(self, package, module, *args):
        with patch.object(
            template_root, "package_root", return_value=Path(package)
        ):
            return module.resolve(str(self.project), *args)

    def resolve_error(self, module, *args, **output):
        """Meldung des Resolvers und Pfad des gestarteten bin/cli."""
        with tempfile.TemporaryDirectory() as base:
            package = fake_cli(base, **output)
            with self.assertRaises(RuntimeError) as raised:
                self.resolve(package, module, *args)
        return str(raised.exception), os.path.join(package, "bin/cli")

    def test_root_requires_exactly_one_line(self):
        for stdout in ["a\nb\n", "", "\n", "  \n"]:
            with self.subTest(stdout=stdout):
                message, _ = self.resolve_error(
                    template_root, "x", stdout=stdout
                )
                self.assertIn("genau eine nicht leere Zeile", message)
                self.assertIn(repr(stdout), message)

    def test_root_failure_names_stderr(self):
        message, _ = self.resolve_error(
            template_root, "x", stdout="aus", stderr="Grund\n", code=1
        )
        self.assertEqual("Grund", message)

    def test_root_failure_without_stderr_names_command(self):
        message, cli = self.resolve_error(
            template_root, "-x", stdout="nur stdout", code=3
        )
        self.assertEqual(
            f"php {cli} template dev root -- -x endete mit "
            "Exit-Code 3 ohne Meldung auf stderr",
            message,
        )

    def test_watch_failure_prefers_stderr_then_stdout(self):
        cases = [
            ({"stdout": "aus", "stderr": "Grund\n"}, "Grund"),
            ({"stdout": "Konfiguration\n"}, "Konfiguration"),
            (
                {},
                "php {cli} template dev watch --overrides={{}} endete "
                "mit Exit-Code 1 ohne Meldung auf stderr",
            ),
        ]
        for output, expected in cases:
            with self.subTest(output=output):
                message, cli = self.resolve_error(
                    watch_paths, "dev", "{}", code=1, **output
                )
                self.assertEqual(expected.format(cli=cli), message)

    def test_watch_lists_lines(self):
        package = fake_cli(self.base, stdout="/a/src\n/a/build.mjs\n")
        self.assertEqual(
            ["/a/src", "/a/build.mjs"],
            self.resolve(package, watch_paths, "dev"),
        )

    def test_cli_gets_project_root_as_cwd_and_env(self):
        other = self.base / "anders"
        other.mkdir()
        package = write_fake_cli(
            self.base,
            "echo getcwd().'|'.getenv('APP_PROJECT_ROOT').PHP_EOL;\n",
        )
        expected = f"{self.project}|{self.project}"
        with patch.dict(os.environ, {"APP_PROJECT_ROOT": str(other)}):
            self.assertEqual(
                expected, self.resolve(package, template_root, "x")
            )
            self.assertEqual(
                [expected], self.resolve(package, watch_paths, "dev")
            )


LOCAL_YAML = (
    "app:\n"
    f"  TEMPLATE_PATH: {TEMPLATE}\n"
    "content:\n"
    "  CONTENT_PATH: {content}\n"
)


def append_command(template, **command):
    """Befehl an den Build-Plan hängen; Nummer des Eintrags."""
    path = template / "build/build-plan.yaml"
    plan = yaml.safe_load(path.read_text(encoding="utf-8"))
    plan["builders"].append({"command": command})
    path.write_text(yaml.safe_dump(plan), encoding="utf-8")
    return len(plan["builders"])


class SeparateRootsWatchersTest(unittest.TestCase):
    """Echtes bin/cli des Repos, Projektwurzel ohne Code."""

    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.project = make_project(
            base.name,
            TEMPLATE,
            LOCAL_YAML.format(content=f"{TEMPLATE}/fixtures"),
        )
        environment = patch.dict(os.environ)
        environment.start()
        self.addCleanup(environment.stop)
        for name in ["TEMPLATE_PATH", "APP_PROJECT_ROOT"]:
            os.environ.pop(name, None)

    def test_template_lies_in_project_root(self):
        self.assertEqual(
            os.path.realpath(self.project / TEMPLATE),
            template_root.resolve(str(self.project), TEMPLATE),
        )

    def test_watch_paths_lie_in_project_root(self):
        append_command(
            self.project / TEMPLATE,
            argv=["node", "build.mjs"],
            outputs=["x.html"],
            watch=["build/", "nav.yaml"],
        )
        self.assertEqual(
            [
                os.path.realpath(self.project / TEMPLATE / name)
                for name in ["build", "nav.yaml"]
            ],
            watch_paths.resolve(str(self.project), "dev"),
        )

    def test_invalid_value_raises_message(self):
        value = "vorlagen/fehlt"
        with self.assertRaises(RuntimeError) as raised:
            template_root.resolve(str(self.project), value)
        self.assertEqual(
            template_root_error(self.project, value),
            str(raised.exception),
        )


def app_env(app):
    env = dict(os.environ)
    env["PATH"] = f"{app / 'bin'}:{env.get('PATH', '')}"
    env["PYTHONPATH"] = str(app / "src")
    env.pop("TEMPLATE_PATH", None)
    return env


def project_env(project, **extra):
    """Umgebung mit getrennten Wurzeln; Code nur aus dem Paket."""
    env = dict(os.environ)
    for name in ["TEMPLATE_PATH", "PYTHONPATH"]:
        env.pop(name, None)
    return {**env, "APP_PROJECT_ROOT": str(project), **extra}


class Running:
    """Startet einen Befehl in eigener Prozessgruppe und beendet sie.

    Ohne env gilt app_env(cwd).
    """

    def __init__(self, cmd, cwd, log, env=None):
        # Schließt stop(); die Datei lebt so lange wie der Prozess.
        self._log = open(log, "w", encoding="utf-8")  # noqa: SIM115
        self.proc = subprocess.Popen(
            cmd,
            cwd=cwd,
            env=app_env(Path(cwd)) if env is None else env,
            stdout=self._log,
            stderr=subprocess.STDOUT,
            start_new_session=True,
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


def read(path):
    """Inhalt von path; leer, solange ein Build die Datei ersetzt."""
    try:
        return path.read_text(encoding="utf-8")
    except FileNotFoundError:
        return ""


def contains(path, text):
    return text in read(path)


def rewrite_until(path, text, done, every=3.0):
    """done(); sonst path alle every Sekunden mit text neu schreiben."""
    if done():
        return True
    now = time.monotonic()
    if now - _REWRITTEN.get(path, 0.0) >= every:
        path.write_text(text, encoding="utf-8")
        _REWRITTEN[path] = now
    return False


_REWRITTEN = {}


def http_status(url):
    """Status von GET url; Accept-Language vermeidet die Sprachwahl."""
    request = urllib.request.Request(
        url, headers={"Accept-Language": "de"}
    )
    try:
        with urllib.request.urlopen(request, timeout=2) as response:
            return response.status
    except urllib.error.HTTPError as error:
        return error.code
    except OSError:
        return None


class DevServerTest(unittest.TestCase):
    """Gestarteter Dev-Server mit Vorlagenwahl aus .local/dev.yaml."""

    def test_running_dev_server_rebuilds_site_and_css(self):
        with tempfile.TemporaryDirectory() as base:
            content = f"{TEMPLATE}/fixtures"
            app = make_app(
                base, TEMPLATE, LOCAL_YAML.format(content=content)
            )
            log = Path(base) / "dev.log"
            port = free_port()
            url = f"http://127.0.0.1:{port}/"
            server = Running(
                [
                    "php",
                    "bin/cli",
                    "python",
                    "dev",
                    "--phase",
                    "build",
                    "src/cli/py/dev/dev.py",
                    "--",
                    "--build",
                    "--port",
                    str(port),
                ],
                app,
                log,
            )
            try:
                self.assertTrue(
                    wait_for(lambda: http_status(url) == 200, 60),
                    f"{url}: {http_status(url)}\n{log.read_text()}",
                )
                self.assertTrue(
                    wait_for(lambda: contains(log, url), 10),
                    log.read_text(),
                )
                home = app / "var/cache/html/home/de/index.html"
                css_out = app / "public/css/site.css"
                self.assertTrue(
                    wait_for(
                        lambda: contains(log, "Twig-Watch aktiv"), 60
                    ),
                    log.read_text(),
                )
                self.assertTrue(wait_for(css_out.is_file, 30))
                self.assertFalse(contains(home, "TWIG-MARKER-84442"))

                twig = app / TEMPLATE / "templates/base.html.twig"
                twig.write_text(
                    twig.read_text() + "<!-- TWIG-MARKER-84442 -->\n"
                )
                self.assertTrue(
                    wait_for(
                        lambda: contains(home, "TWIG-MARKER-84442"), 60
                    ),
                    log.read_text(),
                )

                css_in = app / TEMPLATE / "build/assets/css/site.css"
                css_in.write_text(
                    css_in.read_text()
                    + ".css-marker-84442 { color: red; }\n"
                )
                self.assertTrue(
                    wait_for(
                        lambda: contains(css_out, "css-marker-84442"),
                        30,
                    ),
                    log.read_text(),
                )
            finally:
                server.stop()


def port_open(port):
    try:
        with socket.create_connection(("127.0.0.1", port), 1):
            return True
    except OSError:
        return False


class DevWatchMissingTest(unittest.TestCase):
    """Ein fehlender watch-Pfad beendet dev.py vor dem PHP-Server."""

    def test_missing_watch_path_stops_before_server(self):
        with tempfile.TemporaryDirectory() as base:
            content = f"{TEMPLATE}/fixtures"
            app = make_app(
                base, TEMPLATE, LOCAL_YAML.format(content=content)
            )
            number = append_command(
                app / TEMPLATE,
                argv=["node", "fehlt.mjs"],
                outputs=["fehlt.html"],
                watch=["build/", "fehlt.mjs"],
            )
            port = free_port()
            result = subprocess.run(
                ["php", "bin/cli", "start", "dev", "--port", str(port)],
                cwd=app,
                env=app_env(app),
                capture_output=True,
                text=True,
                timeout=120,
                check=False,
            )
            output = result.stdout + result.stderr
            self.assertEqual(1, result.returncode, output)
            self.assertIn(
                f"Build-Plan, Eintrag {number}: "
                "watch-Pfad fehlt.mjs fehlt",
                output,
            )
            self.assertNotIn("Dev-Server:", output)
            self.assertFalse(port_open(port))


class HandwerkDevServerTest(unittest.TestCase):
    """Dev-Server der Handwerk-Demo über scripts/site.py start dev."""

    def setUp(self):
        require_template_deps(
            NODE_MODULES,
            f"{HANDWERK}/node_modules",
            f"einmal vorab: {HANDWERK_SETUP}",
        )
        self._base = tempfile.TemporaryDirectory()
        self.addCleanup(self._base.cleanup)
        self.app = make_app(self._base.name, "vorlagen/karriere")
        self.template = self.app / HANDWERK
        shutil.copytree(
            ROOT / HANDWERK,
            self.template,
            ignore=shutil.ignore_patterns("node_modules", ".astro"),
        )
        (self.template / "node_modules").symlink_to(NODE_MODULES)
        self.log = Path(self._base.name) / "dev.log"
        self.home = self.app / "var/cache/html/home/de/index.html"

    def site(self, *args):
        return [sys.executable, "scripts/site.py", DEMO, *args]

    def builds(self):
        return read(self.log).count(BUILD_LINE)

    def change(self, relative, old, new):
        path = self.template / relative
        text = path.read_text(encoding="utf-8")
        self.assertIn(old, text)
        path.write_text(text.replace(old, new, 1), encoding="utf-8")

    def assert_rebuild_with(self, marker):
        self.assertTrue(
            wait_for(lambda: contains(self.home, marker), 120),
            read(self.log),
        )

    def test_rebuilds_on_content_and_source_changes(self):
        built = subprocess.run(
            self.site("build", "dev"),
            cwd=self.app,
            env=app_env(self.app),
            capture_output=True,
            text=True,
            timeout=300,
            check=False,
        )
        self.assertEqual(
            0, built.returncode, built.stdout + built.stderr
        )
        self.assertFalse(contains(self.home, "DEV-MARKER-84461"))
        port = free_port()
        server = Running(
            self.site("start", "dev", "--port", str(port)),
            self.app,
            self.log,
        )
        try:
            self.assertTrue(
                wait_for(
                    lambda: (
                        read(self.log).count("Vorlage-Watch aktiv") == 4
                    ),
                    60,
                ),
                read(self.log),
            )
            for name in [
                "src",
                "build",
                "build.mjs",
                "astro.config.mjs",
            ]:
                self.assertIn(
                    "Vorlage-Watch aktiv: "
                    f"{self.template.resolve() / name}",
                    read(self.log),
                )
            self.assertTrue(wait_for(lambda: port_open(port), 30))
            time.sleep(1)

            # Inhalt: Neubau mit den Site-Werten der Demo, danach Ruhe.
            before = self.builds()
            self.change(
                "fixtures/start.yaml",
                "Neue Sohlen für alte Lieblingsschuhe",
                "Neue Sohlen für alte Lieblingsschuhe DEV-MARKER-84461",
            )
            self.assert_rebuild_with("DEV-MARKER-84461")
            self.assertIn("Sohle und Naht Demo", read(self.home))
            self.assertNotIn("Alex B.", read(self.home))
            self.assertTrue(
                wait_for(lambda: self.builds() > before, 30),
                read(self.log),
            )
            after = self.builds()
            time.sleep(10)
            self.assertEqual(after, self.builds(), read(self.log))

            # Quelle der Vorlage unter src/.
            self.change(
                "src/copy/de.ts",
                "Alle Rechte vorbehalten.",
                "Alle Rechte vorbehalten. SRC-MARKER-84461",
            )
            self.assert_rebuild_with("SRC-MARKER-84461")

            # Unterordner von CONTENT_PATH.
            self.assertTrue(
                wait_for(lambda: self.builds() > after, 30),
                read(self.log),
            )
            before = self.builds()
            work = (
                self.template
                / "fixtures/werkstuecke/sneaker-sohle.yaml"
            )
            work.write_text(
                work.read_text(encoding="utf-8") + "\n",
                encoding="utf-8",
            )
            self.assertTrue(
                wait_for(lambda: self.builds() > before, 120),
                read(self.log),
            )
        finally:
            server.stop()


class CssWatchScriptTest(unittest.TestCase):
    """npm run css:watch folgt der Vorlagenwahl der Konfiguration."""

    def test_css_watch_updates_outputs_of_selected_template(self):
        with tempfile.TemporaryDirectory() as base:
            content = f"{TEMPLATE}/fixtures"
            app = make_app(
                base, TEMPLATE, LOCAL_YAML.format(content=content)
            )
            log = Path(base) / "css.log"
            watcher = Running(
                ["npm", "run", "-s", "css:watch"], app, log
            )
            try:
                css_out = app / "public/css/cv.css"
                self.assertTrue(
                    wait_for(css_out.is_file, 30), log.read_text()
                )
                css_in = app / TEMPLATE / "build/assets/css/cv/base.css"
                changed = (
                    css_in.read_text()
                    + ".cv-marker-84442 { color: red; }\n"
                )
                # postcss --watch registriert den Beobachter erst nach
                # dem ersten Build; eine Änderung davor geht verloren.
                # Deshalb die Änderung bis zur Übernahme wiederholen.
                self.assertTrue(
                    wait_for(
                        lambda: rewrite_until(
                            css_in,
                            changed,
                            lambda: contains(
                                css_out, "cv-marker-84442"
                            ),
                        ),
                        60,
                    ),
                    log.read_text(),
                )
            finally:
                watcher.stop()


def http_text(url):
    """(Status, Inhalt) von GET url; (None, None) ohne Server."""
    try:
        with urllib.request.urlopen(url, timeout=2) as response:
            return response.status, response.read().decode("utf-8")
    except urllib.error.HTTPError as error:
        return error.code, None
    except OSError:
        return None, None


def file_times(folder):
    """Dateien unter folder mit Zeitstempel; leer, wenn er fehlt."""
    return {
        str(path.relative_to(folder)): path.stat().st_mtime_ns
        for path in folder.rglob("*")
        if path.is_file()
    }


def group_ended(pgid):
    """Kein Prozess der Gruppe lebt mehr."""
    try:
        os.killpg(pgid, 0)
    except OSError:
        return True
    return False


class SeparateRootsDevServerTest(unittest.TestCase):
    """dev.py als Prozess: Code aus dem Repo, Daten im Projekt."""

    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.base = Path(os.path.realpath(base.name))
        self.port = free_port()

    def make_project(self, template=TEMPLATE):
        local_yaml = LOCAL_YAML.format(content=f"{TEMPLATE}/fixtures")
        return make_project(
            self.base,
            TEMPLATE,
            local_yaml.replace(
                f"TEMPLATE_PATH: {TEMPLATE}\n",
                f"TEMPLATE_PATH: {template}\n",
            ),
        )

    def command(self, *args):
        return [
            "php",
            str(ROOT / "bin/cli"),
            "python",
            "dev",
            "--phase",
            "build",
            "src/cli/py/dev/dev.py",
            "--",
            *args,
            "--port",
            str(self.port),
        ]

    def test_server_serves_and_builds_project(self):
        project = self.make_project()
        for name in ["bin", "src", "scripts"]:
            self.assertFalse((project / name).exists(), name)
        package_html = ROOT / "var/cache/html"
        before = file_times(package_html)
        log = self.base / "dev.log"
        server = Running(
            self.command("--build"),
            project,
            log,
            project_env(project),
        )
        try:
            self.check_running(project, log)
        finally:
            server.stop()
        # Auch ein noch laufender Neubau muss zu Ende sein.
        self.assertTrue(
            wait_for(lambda: group_ended(server.proc.pid), 30),
            read(log),
        )
        self.assertFalse((project / "bin").exists())
        self.assertEqual(before, file_times(package_html))

    def check_running(self, project, log):
        url = f"http://127.0.0.1:{self.port}/{PROBE_NAME}"
        self.assertTrue(
            wait_for(lambda: http_text(url)[0] == 200, 120),
            read(log),
        )
        self.assertEqual((200, PROBE_TEXT), http_text(url))
        home = project / "var/cache/html/home/de/index.html"
        self.assertTrue(wait_for(home.is_file, 60), read(log))
        self.assertTrue(
            wait_for(lambda: contains(log, "Twig-Watch aktiv"), 60),
            read(log),
        )
        marker = "TWIG-MARKER-84511"
        self.assertFalse(contains(home, marker))
        twig = project / TEMPLATE / "templates/base.html.twig"
        changed = read(twig) + f"<!-- {marker} -->\n"
        # Die Log-Zeile erscheint vor dem Start des Beobachters; eine
        # Änderung dazwischen geht verloren. Deshalb wiederholen.
        self.assertTrue(
            wait_for(
                lambda: rewrite_until(
                    twig, changed, lambda: contains(home, marker)
                ),
                120,
            ),
            read(log),
        )

    def test_missing_template_stops_before_server(self):
        value = "vorlagen/fehlt"
        project = self.make_project(value)
        result = subprocess.run(
            self.command(),
            cwd=project,
            env=project_env(project),
            capture_output=True,
            text=True,
            timeout=120,
            check=False,
        )
        output = result.stdout + result.stderr
        self.assertEqual(1, result.returncode, output)
        message = template_root_error(project, value)
        self.assertIn(str(project / value), message)
        self.assertIn(message, output)
        self.assertNotIn("Dev-Server:", output)
        self.assertFalse(port_open(self.port))


class SeparateRootsCssWatchTest(unittest.TestCase):
    """css-watch.py als Prozess: Code aus dem Repo, CSS im Projekt."""

    def test_css_watch_updates_outputs_of_project(self):
        with tempfile.TemporaryDirectory() as base:
            base = Path(os.path.realpath(base))
            project = make_project(
                base,
                TEMPLATE,
                LOCAL_YAML.format(content=f"{TEMPLATE}/fixtures"),
            )
            self.assertFalse((project / "bin/cli").exists())
            log = base / "css.log"
            watcher = Running(
                [
                    sys.executable,
                    str(ROOT / "src/cli/py/dev/css-watch.py"),
                ],
                project,
                log,
                project_env(
                    project,
                    PYTHONPATH=str(ROOT / "src"),
                    TEMPLATE_PATH=TEMPLATE,
                ),
            )
            try:
                css_out = project / "public/css/cv.css"
                self.assertTrue(
                    wait_for(css_out.is_file, 60), read(log)
                )
                marker = "cv-marker-84511"
                css_in = (
                    project / TEMPLATE / "build/assets/css/cv/base.css"
                )
                changed = (
                    read(css_in) + f".{marker} {{ color: red; }}\n"
                )
                # postcss --watch setzt den Beobachter erst nach dem
                # ersten Build.
                self.assertTrue(
                    wait_for(
                        lambda: rewrite_until(
                            css_in,
                            changed,
                            lambda: contains(css_out, marker),
                        ),
                        60,
                    ),
                    read(log),
                )
            finally:
                watcher.stop()


class ContentPreparationTest(unittest.TestCase):
    """bin/content-vorbereiten: ensure_content_path (echte Konfig)."""

    def test_empty_content_path_is_filled_from_selected_template(self):
        script = (ROOT / "bin/content-vorbereiten").read_text()
        start = script.index("ensure_content_path() {")
        end = script.index("\n}\n", start) + 3
        function = script[start:end]
        with tempfile.TemporaryDirectory() as base:
            app = make_app(
                base, TEMPLATE, LOCAL_YAML.format(content="inhalt")
            )
            subprocess.run(
                [
                    "bash",
                    "-c",
                    "set -euo pipefail\nPIPELINE=dev\n"
                    ". scripts/pipeline_lib.sh\n"
                    + function
                    + "ensure_content_path\n"
                    + 'test "$CONTENT_PATH_CREATED" = 1\n',
                ],
                cwd=app,
                env=app_env(app),
                check=True,
            )
            self.assertEqual(
                (
                    app
                    / TEMPLATE
                    / "fixtures/lebenslauf/daten-demo.yaml"
                ).read_bytes(),
                (
                    app / "inhalt/lebenslauf/daten-demo.yaml"
                ).read_bytes(),
            )


if __name__ == "__main__":
    unittest.main()
