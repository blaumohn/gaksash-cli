"""Port des Dev-Servers und der lokalen HTTP-Prüfschritte.

Für Nutzer bleibt 127.0.0.1:8080 die Vorgabe. Tests binden 8080 nie,
sondern wählen einen freien Port. Einzige Prüfung auf 8080 bleibt der
README-Ablauf tests/ci/readme-dev-user-flow.sh, mit Vorprüfung.

Diese Datei enthält als einzige unter tests/py den Wert 8080: als
Erwartung der Vorgabe-Prüfung und im Quelltexttest.
"""

import json
import os
import re
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import textwrap
import time
import unittest
import urllib.request
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "src"))

from cli.py.dev import dev  # noqa: E402
from tests.py.ports import free_port  # noqa: E402

README_FLOW = ROOT / "tests/ci/readme-dev-user-flow.sh"
WEB_SERVER = ROOT / "tests/ci/a11y.web-server.mjs"
DEFAULT_PORT = 8080


class RecordingSupervisor:
    def __init__(self):
        self.started = []

    def start(self, name, cmd, cwd=None):
        self.started.append((name, cmd, cwd))


def php_bind_address(port):
    supervisor = RecordingSupervisor()
    with patch("builtins.print"):
        dev.start_php_server("/app", supervisor, port)
    [(name, cmd, cwd)] = supervisor.started
    assert name == "php-server" and cwd == "/app"
    return cmd[cmd.index("-S") + 1]


class DevServerPortArgumentTest(unittest.TestCase):
    """Vorgabe und --port ohne Bindung eines Ports."""

    def test_default_port_is_8080(self):
        self.assertEqual(DEFAULT_PORT, dev.parse_args([]).port)

    def test_php_server_binds_default_address(self):
        port = dev.parse_args([]).port
        self.assertEqual("127.0.0.1:8080", php_bind_address(port))

    def test_php_server_binds_chosen_port(self):
        port = dev.parse_args(["--port", "18123"]).port
        self.assertEqual("127.0.0.1:18123", php_bind_address(port))

    def test_log_names_address_of_chosen_port(self):
        with patch("builtins.print") as printed:
            dev.start_php_server("/app", RecordingSupervisor(), 18124)
        lines = [" ".join(map(str, c.args)) for c in
                 printed.call_args_list]
        self.assertTrue(
            any("http://127.0.0.1:18124/" in line for line in lines),
            lines,
        )

    def test_invalid_port_is_rejected(self):
        for raw in ["abc", "0", "65536", "-1"]:
            with self.subTest(raw=raw):
                result = subprocess.run(
                    [sys.executable, "src/cli/py/dev/dev.py",
                     "--port", raw],
                    cwd=ROOT, capture_output=True, text=True,
                    env={**os.environ, "PYTHONPATH": str(ROOT / "src")},
                    check=False,
                )
                self.assertNotEqual(0, result.returncode)
                self.assertIn("--port", result.stderr)
                self.assertIn(repr(raw), result.stderr)

    def test_main_stops_before_supervisor(self):
        argv = ["dev.py", "--port", "abc"]
        with (
            patch.object(sys, "argv", argv),
            patch.object(dev, "Logger"),
            patch.object(dev, "ProcessSupervisor") as supervisor,
            patch.object(dev, "ensure_initial_build") as build,
            patch("sys.stderr"),
            self.assertRaises(SystemExit) as raised,
        ):
            dev.main()
        self.assertNotEqual(0, raised.exception.code)
        supervisor.assert_not_called()
        build.assert_not_called()


class WebChecksDevServerPortTest(unittest.TestCase):
    def test_with_dev_server_uses_free_port(self):
        script = textwrap.dedent(
            r"""
            . scripts/web_checks.sh
            start_php_server() { echo "start $1 $2" >&2; echo 0; }
            wait_for_http_server() { echo "wait $1" >&2; }
            kill() { :; }
            check() { echo "url $1" >&2; }
            with_dev_server /docroot check
            """
        )
        result = subprocess.run(
            ["bash", "-c", script], cwd=ROOT,
            capture_output=True, text=True, check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)
        lines = result.stderr.splitlines()
        start = re.fullmatch(r"start (\d+) /docroot", lines[0])
        self.assertIsNotNone(start, lines)
        port = int(start.group(1))
        self.assertNotEqual(DEFAULT_PORT, port)
        self.assertEqual(
            [f"wait {port}", f"url http://127.0.0.1:{port}"],
            lines[1:],
        )

    def test_free_local_port_can_be_bound(self):
        result = subprocess.run(
            ["bash", "-c", ". scripts/web_checks.sh; free_local_port"],
            cwd=ROOT, capture_output=True, text=True, check=True,
        )
        port = int(result.stdout.strip())
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", port))


class A11yWebServerTest(unittest.TestCase):
    """tests/ci/a11y.web-server.mjs startet php -S auf dem Port."""

    def _start(self, base, args):
        docroot = Path(base)
        (docroot / "var/config").mkdir(parents=True)
        (docroot / "var/config/config.json").write_text("{}")
        (docroot / "public").mkdir()
        (docroot / "public/probe.txt").write_text("probe-84448\n")
        (docroot / "scripts").mkdir()
        shutil.copy2(ROOT / "scripts/php-dev-server-router.php",
                     docroot / "scripts")
        # var/config und public gelten gegen APP_PROJECT_ROOT.
        env = {**os.environ, "APP_PROJECT_ROOT": str(docroot)}
        proc = subprocess.Popen(
            ["node", str(WEB_SERVER), *args], cwd=docroot, env=env,
            stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True,
            start_new_session=True,
        )
        self.addCleanup(self._stop, proc)
        return proc

    @staticmethod
    def _stop(proc):
        if proc.poll() is None:
            os.killpg(proc.pid, signal.SIGTERM)
            try:
                proc.wait(timeout=10)
            except subprocess.TimeoutExpired:
                os.killpg(proc.pid, signal.SIGKILL)
                proc.wait(timeout=10)
        proc.stdout.close()
        proc.stderr.close()

    def _assert_serves(self, url):
        deadline = time.monotonic() + 15
        while True:
            try:
                with urllib.request.urlopen(
                    url + "probe.txt", timeout=2
                ) as response:
                    self.assertEqual(200, response.status)
                    self.assertEqual(b"probe-84448\n", response.read())
                    return
            except OSError:
                if time.monotonic() > deadline:
                    raise
                time.sleep(0.1)

    def test_without_port_prints_free_address(self):
        with tempfile.TemporaryDirectory() as base:
            proc = self._start(base, [])
            url = proc.stdout.readline().strip()
            match = re.fullmatch(r"http://127\.0\.0\.1:(\d+)/", url)
            self.assertIsNotNone(match, url)
            self.assertNotEqual(DEFAULT_PORT, int(match.group(1)))
            self._assert_serves(url)

    def test_with_port_binds_given_port(self):
        port = free_port()
        with tempfile.TemporaryDirectory() as base:
            proc = self._start(base, ["--port", str(port)])
            url = proc.stdout.readline().strip()
            self.assertEqual(f"http://127.0.0.1:{port}/", url)
            self._assert_serves(url)


def playwright_settings(extra_env):
    env = {k: v for k, v in os.environ.items()
           if k not in ("PLAYWRIGHT_BASE_URL", "PLAYWRIGHT_DEV_PORT")}
    env.update(extra_env)
    code = (
        "const c = (await import('./playwright.config.js')).default;"
        "console.log(JSON.stringify({base: c.use.baseURL,"
        " server: c.webServer}));"
    )
    result = subprocess.run(
        ["node", "--input-type=module", "-e", code], cwd=ROOT,
        env=env, capture_output=True, text=True, check=True,
    )
    return json.loads(result.stdout.strip().splitlines()[-1])


class PlaywrightPortTest(unittest.TestCase):
    def _assert_same_port(self, settings):
        base = settings["base"]
        match = re.fullmatch(r"http://127\.0\.0\.1:(\d+)", base)
        self.assertIsNotNone(match, base)
        port = match.group(1)
        server = settings["server"]
        self.assertEqual(base, server["url"])
        self.assertEqual(
            f"node tests/ci/a11y.web-server.mjs --port {port}",
            server["command"],
        )
        self.assertIs(False, server["reuseExistingServer"])
        return int(port)

    def test_without_base_url_uses_one_free_port(self):
        port = self._assert_same_port(playwright_settings({}))
        self.assertNotEqual(DEFAULT_PORT, port)

    def test_port_from_environment_is_kept(self):
        port = free_port()
        settings = playwright_settings(
            {"PLAYWRIGHT_DEV_PORT": str(port)}
        )
        self.assertEqual(port, self._assert_same_port(settings))


def shell_function(path, name):
    script = path.read_text(encoding="utf-8")
    start = script.index(f"{name}() {{")
    end = script.index("\n}\n", start) + 3
    return script[start:end]


class ReadmeFlowPortCheckTest(unittest.TestCase):
    """Vorprüfung ensure_port_free des README-Ablaufs."""

    def _ensure_port_free(self, port):
        function = shell_function(README_FLOW, "ensure_port_free")
        return subprocess.run(
            ["bash", "-c",
             function + f"ensure_port_free {port}\n"],
            capture_output=True, text=True, check=False,
        )

    def test_occupied_port_fails_with_message(self):
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            sock.listen()
            port = sock.getsockname()[1]
            result = self._ensure_port_free(port)
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(
            f"Port {port} belegt, README-Ablauf nicht prüfbar\n",
            result.stderr,
        )

    def test_free_port_passes(self):
        result = self._ensure_port_free(free_port())
        self.assertEqual(0, result.returncode, result.stderr)

    def test_main_checks_8080_before_quickstart(self):
        main = shell_function(README_FLOW, "main")
        check = main.index("ensure_port_free 8080")
        quickstart = main.index("README-Dev-UX: Schnellstart")
        self.assertLess(check, quickstart)


SCANNED = ["tests/py", "tests/ci", "scripts/web_checks.sh",
           "playwright.config.js"]
ALLOWED = {
    "tests/ci/readme-dev-user-flow.sh",
    "tests/py/test_dev_port.py",
}
SOURCE_SUFFIXES = {
    ".py", ".sh", ".js", ".mjs", ".cjs", ".json", ".yaml", ".yml",
    ".txt", "",
}
PORT_8080 = re.compile(r"(?<![0-9A-Za-z])8080(?![0-9])")


def scanned_files():
    for entry in SCANNED:
        path = ROOT / entry
        files = [path] if path.is_file() else sorted(path.rglob("*"))
        yield from (
            (file.relative_to(ROOT).as_posix(), file)
            for file in files
            if "__pycache__" not in file.parts
            and file.is_file()
            and file.suffix in SOURCE_SUFFIXES
        )


def port_8080_lines(rel, file):
    text = file.read_text(encoding="utf-8", errors="replace")
    return [
        f"{rel}:{number}: {line.strip()}"
        for number, line in enumerate(text.splitlines(), 1)
        if PORT_8080.search(line)
    ]


class NoOtherPort8080Test(unittest.TestCase):
    def test_only_readme_flow_binds_8080(self):
        findings = []
        count = 0
        for rel, file in scanned_files():
            count += 1
            if rel not in ALLOWED:
                findings.extend(port_8080_lines(rel, file))
        self.assertGreater(count, 20)
        self.assertEqual([], findings)

    def test_readme_flow_still_targets_8080(self):
        text = README_FLOW.read_text(encoding="utf-8")
        self.assertIn("http://127.0.0.1:8080/", text)


if __name__ == "__main__":
    unittest.main()
