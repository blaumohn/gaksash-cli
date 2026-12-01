"""CSS-Build und -Lint über bin/cli mit aufgelöster Vorlagenwurzel.

bin/cli build <PIPELINE> css und bin/cli template <PIPELINE> lint-css
lösen TEMPLATE_PATH der Pipeline mit App\\Http\\TemplateRoot auf und
übergeben die Wurzel als Argument an scripts/template-css.mjs. Ein
JS-Testrahmen fehlt; alles läuft echt als Subprozess in einer Temp-App,
deren Vorlage nur unter vorlagen/andere liegt.
"""

import json
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

from tests.py.template_app import (
    error_cases,
    make_app,
    template_root_error,
)

TEMPLATE = "vorlagen/andere"
USAGE = "Aufruf: node scripts/template-css.mjs build|lint WURZEL"
MARKER = "abweichende-wurzel-84420"
LOCAL_OTHER = f"app:\n  TEMPLATE_PATH: {TEMPLATE}\n"
# Pflichtwerte der Pipeline preview ohne Quelle file; Platzhalter, die
# der CSS-Build nicht benutzt.
LOCAL_PREVIEW = f"""app:
  TEMPLATE_PATH: {TEMPLATE}
  APP_ROOT_URL: "https://preview.invalid"
mail:
  MAIL_TO_EMAIL: "x@example.invalid"
smtp:
  SMTP_HOST: "smtp.invalid"
  SMTP_USER: "u"
  SMTP_PASS: "p"
  SMTP_FROM_EMAIL: "x@example.invalid"
sftp:
  SFTP_SERVER_DIR: "/srv"
  SFTP_HOST: "sftp.invalid"
  SFTP_USER: "u"
  SFTP_PASS: "p"
  SSH_KNOWN_HOST_LINE: "sftp.invalid ssh-ed25519 AAAA"
"""


def run(app, args, extra_env=None):
    env = dict(os.environ)
    env.pop("TEMPLATE_PATH", None)
    env.update(extra_env or {})
    return subprocess.run(
        args, cwd=app, env=env, capture_output=True, text=True,
        check=False,
    )


def cli(app, *args, extra_env=None):
    return run(app, ["php", "bin/cli", *args], extra_env)


def overrides(value):
    return ["--overrides", json.dumps({"TEMPLATE_PATH": value})]


def script(app, *args, extra_env=None):
    return run(
        app, ["node", "scripts/template-css.mjs", *args], extra_env
    )


def entries(app, template=TEMPLATE):
    return json.loads(
        (Path(app) / template / "build/assets/css/entries.json")
        .read_text()
    )["entries"]


def mark_entries(app, template=TEMPLATE):
    """Hängt an jede Eingangsdatei der Vorlage einen Marker an."""
    root = Path(app) / template
    for entry in entries(app, template):
        source = root / entry["input"]
        source.write_text(
            source.read_text() + f".{MARKER} {{ color: red; }}\n"
        )


class CssTestCase(unittest.TestCase):
    def assert_marked_entries_built(self, app):
        built = entries(app)
        self.assertTrue(built)
        for entry in built:
            with self.subTest(entry["output"]):
                self.assertIn(
                    MARKER, (Path(app) / entry["output"]).read_text()
                )

    def assert_entries_built(self, app):
        built = entries(app)
        self.assertTrue(built)
        for entry in built:
            with self.subTest(entry["output"]):
                self.assertTrue((Path(app) / entry["output"]).is_file())


class BuildCssTest(CssTestCase):
    def test_invalid_path_fails_with_root_message(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            css_dir = app / "public" / "css"
            for name, value in error_cases(app, TEMPLATE):
                if value == "":
                    continue
                with self.subTest(name):
                    result = cli(app, "build", "dev", "css",
                                 *overrides(value))
                    self.assertEqual(1, result.returncode)
                    self.assertIn(
                        template_root_error(app, value),
                        result.stdout + result.stderr,
                    )
                    self.assertFalse(css_dir.exists())

    def test_empty_template_path_fails_before_css(self):
        """Leerer Wert: die Config-Validierung lehnt ihn vorher ab.

        Weder --overrides noch .local/dev.yaml erreichen mit "" die
        Auflösung; der Build endet trotzdem mit 1 ohne CSS.
        """
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            result = cli(app, "build", "dev", "css", *overrides(""))

            self.assertEqual(1, result.returncode)
            self.assertIn(
                "Leerer Wert nicht erlaubt: TEMPLATE_PATH",
                result.stdout + result.stderr,
            )
            self.assertFalse((app / "public" / "css").exists())

    def test_valid_root_builds_its_entries(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            mark_entries(app)

            result = cli(app, "build", "dev", "css",
                         *overrides(TEMPLATE))

            self.assertEqual(0, result.returncode, result.stdout)
            self.assert_marked_entries_built(app)

    def test_preview_uses_its_own_template_path(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            (app / ".local").mkdir()
            (app / ".local" / "preview.yaml").write_text(LOCAL_PREVIEW)
            mark_entries(app)

            preview = cli(app, "build", "preview", "css")
            self.assertEqual(0, preview.returncode, preview.stdout)
            self.assert_marked_entries_built(app)

            shutil.rmtree(app / "public" / "css")
            dev = cli(app, "build", "dev", "css")
            self.assertEqual(1, dev.returncode)
            self.assertIn(
                template_root_error(app, "vorlagen/karriere"),
                dev.stdout + dev.stderr,
            )
            self.assertFalse((app / "public" / "css").exists())

    def test_environment_path_has_no_effect(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE, local_yaml=LOCAL_OTHER)
            mark_entries(app)

            result = cli(app, "build", "dev", "css",
                         extra_env={"TEMPLATE_PATH": "vorlagen/fehlt"})

            self.assertEqual(0, result.returncode, result.stdout)
            self.assert_marked_entries_built(app)

    def test_php_message_keeps_build_green(self):
        """Eine PHP-Meldung während bin/cli build bricht nichts ab.

        PHP_INI_SCAN_DIR hängt eine ini an, die per auto_prepend_file
        eine Shutdown-Funktion mit E_USER_DEPRECATED registriert und
        display_errors einschaltet (wie Homebrew-PHP auf dem Host).
        """
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            ini_dir = Path(base) / "ini"
            ini_dir.mkdir()
            melde = ini_dir / "melde.php"
            melde.write_text(
                "<?php\nregister_shutdown_function(static function ()"
                ": void {\n    trigger_error("
                "'template-css-84420 Meldung', E_USER_DEPRECATED);"
                "\n});\n"
            )
            (ini_dir / "melde.ini").write_text(
                f"auto_prepend_file={melde}\nerror_reporting=E_ALL\n"
                "display_errors=On\nlog_errors=Off\n"
            )

            result = cli(
                app, "build", "dev", "css", *overrides(TEMPLATE),
                extra_env={"PHP_INI_SCAN_DIR": f":{ini_dir}"},
            )

            self.assertEqual(0, result.returncode, result.stdout)
            self.assert_entries_built(app)


class TemplateCssScriptTest(CssTestCase):
    def test_invalid_calls_exit_2_with_usage(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            root = str((app / TEMPLATE).resolve())
            calls = {
                "ohne-argumente": [],
                "unbekannte-aufgabe": ["bauen", root],
                "ohne-wurzel": ["build"],
                "weiteres-argument": ["build", root, "x"],
            }
            for name, args in calls.items():
                with self.subTest(name):
                    result = script(app, *args)
                    self.assertEqual(2, result.returncode)
                    self.assertIn(USAGE, result.stderr)
                    self.assertFalse((app / "public" / "css").exists())

    def test_root_without_entries_file_exits_1(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            root = app / "vorlagen" / "leer"
            root.mkdir()
            missing = root / "build" / "assets" / "css" / "entries.json"

            result = script(app, "build", str(root))

            self.assertEqual(1, result.returncode)
            self.assertIn(
                f"CSS-Eingangsliste fehlt: {missing}", result.stderr
            )
            self.assertFalse((app / "public" / "css").exists())

    def test_builds_root_without_php_or_env(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            shutil.rmtree(app / "bin")
            mark_entries(app)

            result = script(
                app, "build", str((app / TEMPLATE).resolve()),
                extra_env={"TEMPLATE_PATH": "vorlagen/fehlt"},
            )

            self.assertEqual(0, result.returncode, result.stderr)
            self.assert_marked_entries_built(app)


class LintCssTest(unittest.TestCase):
    def test_lint_css_checks_resolved_root(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE, local_yaml=LOCAL_OTHER)
            # Die kopierte Karriere-Vorlage verstößt selbst gegen
            # stylelint (layer-name-pattern, no-duplicate-selectors);
            # für den sauberen Fall gilt eigenes CSS.
            css_dir = app / TEMPLATE / "build/assets/css"
            for css in css_dir.rglob("*.css"):
                css.write_text("a { color: red; }\n")

            clean = cli(app, "template", "dev", "lint-css")
            self.assertEqual(0, clean.returncode,
                             clean.stdout + clean.stderr)

            bad = css_dir / "lint-84420.css"
            bad.write_text("a { colr: red; }\n")
            dirty = cli(app, "template", "dev", "lint-css")
            self.assertNotEqual(0, dirty.returncode)
            self.assertIn("lint-84420.css", dirty.stdout + dirty.stderr)

    def test_lint_css_rejects_invalid_path(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            value = "vorlagen/fehlt"

            result = cli(app, "template", "dev", "lint-css",
                         *overrides(value))

            self.assertEqual(1, result.returncode)
            self.assertIn(
                template_root_error(app, value),
                result.stdout + result.stderr,
            )


if __name__ == "__main__":
    unittest.main()
