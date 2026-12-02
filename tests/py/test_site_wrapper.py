"""Site-Wrapper scripts/site.py: Site-Werte als --overrides.

Der echte Wrapper läuft aus <app>/scripts/site.py mit cwd = app gegen
das echte bin/cli; die Karriere-Vorlage liegt im App-Root nur unter
vorlagen/andere-wurzel.
"""

import json
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

from tests.py.template_app import make_app

ROOT = Path(__file__).resolve().parents[2]
SITE = ROOT / "tests/py/fixtures/site-wahl"
TEMPLATE = "vorlagen/andere-wurzel"
CONFIG = Path("var/config/config.json")
HEADER = Path("var/cache/html/site-header.de.html")
SITE_FILE = (
    f"TEMPLATE_PATH: {TEMPLATE}\n"
    "SITE_NAME: Site-Wahl Demo\n"
    f"CONTENT_PATH: {TEMPLATE}/fixtures\n"
)
# Pflichtwerte von preview ohne Wert in der Site-Datei (Vorbild
# previewOverrides() in SiteHeaderPipelineFeatureTest.php).
PREVIEW = {
    "APP_ROOT_URL": "https://example.invalid",
    "MAIL_TO_EMAIL": "test@example.invalid",
    "SMTP_HOST": "smtp.example.invalid",
    "SMTP_USER": "testuser",
    "SMTP_PASS": "testpass",
    "SMTP_FROM_EMAIL": "from@example.invalid",
    "SFTP_SERVER_DIR": "/deploy/preview",
    "SFTP_HOST": "sftp.example.invalid",
    "SFTP_USER": "sftpuser",
    "SFTP_PASS": "sftppass",
    "SSH_KNOWN_HOST_LINE": "sftp.example.invalid ssh-rsa AAAA",
}
LOCAL_KEYS = ("APP_ROOT_URL", "MAIL_TO_EMAIL")
LOCAL_PREVIEW = """app:
  APP_ROOT_URL: "https://lokal.invalid"
site:
  SITE_NAME: "Lokaler Name"
mail:
  MAIL_TO_EMAIL: "lokal@example.invalid"
"""


def run_site(app, folder, *args):
    return subprocess.run(
        [
            sys.executable,
            str(app / "scripts/site.py"),
            str(folder),
            *args,
        ],
        cwd=app,
        capture_output=True,
        text=True,
        check=False,
    )


def overrides(values=None, **extra):
    return json.dumps(
        {**(PREVIEW if values is None else values), **extra}
    )


def write_site(folder, text):
    folder.mkdir(parents=True, exist_ok=True)
    (folder / "preview.yaml").write_text(text, encoding="utf-8")
    return folder


class AppCase(unittest.TestCase):
    """Ein App-Root aus make_app je Testklasse."""

    @classmethod
    def setUpClass(cls):
        cls._base = tempfile.TemporaryDirectory()
        cls.base = Path(cls._base.name)
        cls.app = make_app(cls.base, TEMPLATE)

    @classmethod
    def tearDownClass(cls):
        cls._base.cleanup()

    def setUp(self):
        (self.app / CONFIG).unlink(missing_ok=True)
        shutil.rmtree(self.app / ".local", ignore_errors=True)

    def get(self, folder, key, *args, phase="build"):
        """Wert von key in preview/phase über den Wrapper."""
        result = run_site(
            self.app,
            folder,
            "config",
            "preview",
            "get",
            key,
            "--phase",
            phase,
            *args,
        )
        self.assertEqual(
            0, result.returncode, result.stdout + result.stderr
        )
        return result.stdout

    def compiled(self):
        return json.loads(
            (self.app / CONFIG).read_text(encoding="utf-8")
        )["values"]


class SiteBuildTest(AppCase):
    """Echter Build über den Wrapper (Kriterien 4 und 5)."""

    def test_build_uses_site_values(self):
        site = self.app / "sites/site-wahl"
        shutil.copytree(SITE, site)
        result = run_site(
            self.app,
            "sites/site-wahl",
            "build",
            "preview",
            "site",
            "--overrides",
            overrides(),
        )
        self.assertEqual(
            0, result.returncode, result.stdout + result.stderr
        )
        self.assertEqual(TEMPLATE, self.compiled()["TEMPLATE_PATH"])
        header = (self.app / HEADER).read_text(encoding="utf-8")
        self.assertIn('class="site-name">Site-Wahl Demo<', header)
        self.assertNotIn("Alex B.", header)


class SiteValueTest(AppCase):
    """Vorrang und Zusammenführung der Werte (Kriterien 6 bis 9)."""

    def test_call_overrides_win_and_merge(self):
        values = {**PREVIEW, "SITE_NAME": "Aus dem Aufruf"}
        for form in ("split", "equals"):
            raw = json.dumps(values)
            args = (
                ["--overrides", raw]
                if form == "split"
                else [f"--overrides={raw}"]
            )
            with self.subTest(form=form):
                self.assertEqual(
                    "Aus dem Aufruf",
                    self.get(SITE, "SITE_NAME", *args),
                )
                self.assertEqual(
                    TEMPLATE, self.get(SITE, "TEMPLATE_PATH", *args)
                )

    def test_site_value_wins_over_local_layer(self):
        self.write_local()
        self.assertEqual(
            "Site-Wahl Demo",
            self.get(SITE, "SITE_NAME", "--overrides", self.rest()),
        )

    def test_missing_key_comes_from_local_layer(self):
        self.write_local()
        args = ("--overrides", self.rest())
        self.assertEqual(
            "https://lokal.invalid",
            self.get(SITE, "APP_ROOT_URL", *args, phase="deploy"),
        )
        self.assertEqual(
            "lokal@example.invalid",
            self.get(SITE, "MAIL_TO_EMAIL", *args, phase="runtime"),
        )
        self.assertEqual(
            TEMPLATE, self.get(SITE, "TEMPLATE_PATH", *args)
        )

    def test_numbers_reach_cli_as_strings(self):
        site = write_site(
            self.base / "zahlen",
            SITE_FILE + "TRUST_PROXY: 3\nCAPTCHA_MAX_GET: 7\n",
        )
        result = run_site(
            self.app,
            site,
            "config",
            "preview",
            "compile",
            "--phase",
            "runtime",
            "--overrides",
            overrides(),
        )
        self.assertEqual(
            0, result.returncode, result.stdout + result.stderr
        )
        values = self.compiled()
        self.assertEqual("3", values["TRUST_PROXY"])
        self.assertEqual("7", values["CAPTCHA_MAX_GET"])

    def write_local(self):
        (self.app / ".local").mkdir()
        (self.app / ".local/preview.yaml").write_text(
            LOCAL_PREVIEW, encoding="utf-8"
        )

    @staticmethod
    def rest():
        return json.dumps(
            {
                key: value
                for key, value in PREVIEW.items()
                if key not in LOCAL_KEYS
            }
        )


class SiteErrorTest(AppCase):
    """Fehler vor dem Start von bin/cli (Kriterien 10 bis 15)."""

    def assert_rejected(self, folder, *args, text=None, extra=None):
        # Mit allen Pflichtwerten schriebe ein gestartetes bin/cli
        # var/config/config.json.
        if extra is None:
            extra = ("--overrides", overrides())
        result = run_site(
            self.app,
            folder,
            *(args or ("build", "preview", "site")),
            *extra,
        )
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertEqual("", result.stdout)
        self.assertIn("site.py:", result.stderr)
        self.assertNotIn("Traceback", result.stderr)
        if text is not None:
            self.assertIn(text, result.stderr)
        self.assertFalse((self.app / CONFIG).exists())
        return result

    def test_missing_arguments(self):
        self.assert_rejected(SITE, "build", extra=())

    def test_missing_site_file(self):
        folder = self.base / "ohne-datei"
        folder.mkdir(exist_ok=True)
        self.assert_rejected(folder, text=str(folder / "preview.yaml"))

    def test_unknown_key(self):
        site = write_site(
            self.base / "unbekannt",
            SITE_FILE + "NICHT_IM_MANIFEST: x\n",
        )
        self.assert_rejected(site, text="NICHT_IM_MANIFEST")

    def test_value_types(self):
        values = [
            "yes",
            "no",
            "on",
            "off",
            "true",
            "false",
            "~",
            "null",
            "",
            "[a, b]",
            "{a: 1}",
            "2026-12-02",
        ]
        for value in values:
            with self.subTest(value=value):
                site = write_site(
                    self.base / "typ",
                    SITE_FILE + f"CONTENT_LANGS: {value}\n",
                )
                self.assert_rejected(site, text="CONTENT_LANGS")

    def test_file_not_a_mapping(self):
        for name, text in [
            ("leer", ""),
            ("kommentar", "# nur\n"),
            ("liste", "- a\n- b\n"),
            ("skalar", "Site-Wahl\n"),
        ]:
            with self.subTest(name=name):
                site = write_site(self.base / name, text)
                self.assert_rejected(
                    site, text=str(site / "preview.yaml")
                )

    def test_invalid_call_overrides(self):
        for raw in [
            "{",
            "[1]",
            '"text"',
            '{"A":{"b":1}}',
            '{"A":[1]}',
            '{"A":true}',
            '{"A":null}',
        ]:
            for args in (["--overrides", raw], [f"--overrides={raw}"]):
                with self.subTest(args=args):
                    self.assert_rejected(
                        SITE, text="--overrides", extra=args
                    )

    def test_overrides_without_value(self):
        self.assert_rejected(
            SITE, text="--overrides", extra=["--overrides"]
        )


# Ersatz für bin/cli: gibt die Argumente als JSON aus.
FAKE_CLI = "<?php echo json_encode(array_slice($argv, 1));\n"


class SiteStartTest(unittest.TestCase):
    """start ist ein normaler Befehl: Site-Werte als --overrides."""

    def test_start_passes_site_values_as_overrides(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            (app / "bin/cli").write_text(FAKE_CLI, encoding="utf-8")
            site = Path(base) / "site"
            site.mkdir()
            (site / "dev.yaml").write_text(SITE_FILE, encoding="utf-8")
            result = run_site(
                app,
                site,
                "start",
                "dev",
                "--port",
                "18091",
                "--overrides",
                '{"SITE_NAME": "Aufruf"}',
            )
            self.assertEqual(
                0, result.returncode, result.stdout + result.stderr
            )
            values = {
                "TEMPLATE_PATH": TEMPLATE,
                "SITE_NAME": "Aufruf",
                "CONTENT_PATH": f"{TEMPLATE}/fixtures",
            }
            self.assertEqual(
                [
                    "start",
                    "dev",
                    "--port",
                    "18091",
                    "--overrides="
                    + json.dumps(values, ensure_ascii=False),
                ],
                json.loads(result.stdout),
            )


class SiteExitCodeTest(AppCase):
    """Exit-Code und Meldung von bin/cli (Kriterium 16)."""

    def test_cli_failure_is_passed_through(self):
        missing = "vorlagen/fehlt"
        site = write_site(
            self.base / "fehlt",
            f"TEMPLATE_PATH: {missing}\nSITE_NAME: Site-Wahl Demo\n",
        )
        # template root meldet den fehlenden Vorlagenordner auf stderr.
        wrapper = run_site(
            self.app,
            site,
            "template",
            "preview",
            "root",
            "--overrides",
            overrides(),
        )
        direct = subprocess.run(
            [
                "php",
                str(self.app / "bin/cli"),
                "template",
                "preview",
                "root",
                "--overrides",
                overrides(
                    TEMPLATE_PATH=missing, SITE_NAME="Site-Wahl Demo"
                ),
            ],
            cwd=self.app,
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertNotEqual(0, direct.returncode)
        self.assertEqual(direct.returncode, wrapper.returncode)
        self.assertIn(
            f"Vorlagenwurzel fehlt: {self.app / missing}", direct.stderr
        )
        self.assertEqual(direct.stderr, wrapper.stderr)
        self.assertEqual(direct.stdout, wrapper.stdout)
        self.assertNotIn("site.py:", wrapper.stderr)
        self.assertNotIn("Traceback", wrapper.stderr)


if __name__ == "__main__":
    unittest.main()
