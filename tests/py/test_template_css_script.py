"""node scripts/template-css.mjs build mit den Regeln von TemplateRoot.

Ein JS-Testrahmen fehlt; das Skript läuft echt als Subprozess in einer
Temp-App mit abweichender Vorlagenwurzel.
"""

import json
import os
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


def build_css(app, template_path, extra_env=None):
    env = dict(os.environ)
    env["TEMPLATE_PATH"] = template_path
    env.update(extra_env or {})
    return subprocess.run(
        ["node", "scripts/template-css.mjs", "build"],
        cwd=app, env=env, capture_output=True, text=True,
        check=False,
    )


class TemplateCssScriptTest(unittest.TestCase):
    def test_error_cases_fail_with_message(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            css_dir = app / "public" / "css"
            for name, value in error_cases(app, TEMPLATE):
                with self.subTest(name):
                    self.assertFalse(css_dir.exists())
                    result = build_css(app, value)
                    self.assertEqual(1, result.returncode)
                    self.assertEqual(
                        template_root_error(app, value) + "\n",
                        result.stderr,
                    )
                    self.assertFalse(css_dir.exists())

    def test_valid_root_builds_its_entries(self):
        with tempfile.TemporaryDirectory() as base:
            app = make_app(base, TEMPLATE)
            root = app / TEMPLATE
            entries = json.loads(
                (root / "build/assets/css/entries.json").read_text()
            )["entries"]
            marker = ".abweichende-wurzel-84448 { color: red; }\n"
            for entry in entries:
                source = root / entry["input"]
                source.write_text(source.read_text() + marker)

            result = build_css(app, TEMPLATE)

            self.assertEqual(0, result.returncode, result.stderr)
            self.assertTrue(entries)
            for entry in entries:
                with self.subTest(entry["output"]):
                    output = Path(app) / entry["output"]
                    self.assertIn(
                        "abweichende-wurzel-84448", output.read_text()
                    )

    def test_php_message_during_inner_cli_keeps_build_green(self):
        """Eine PHP-Meldung im inneren bin/cli-Aufruf bricht nichts ab.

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
                ": void {\n    trigger_error('template-css-84419 Meldung',"
                " E_USER_DEPRECATED);\n});\n"
            )
            (ini_dir / "melde.ini").write_text(
                f"auto_prepend_file={melde}\nerror_reporting=E_ALL\n"
                "display_errors=On\nlog_errors=Off\n"
            )
            entries = json.loads(
                (app / TEMPLATE / "build/assets/css/entries.json")
                .read_text()
            )["entries"]

            result = build_css(
                app, TEMPLATE, {"PHP_INI_SCAN_DIR": f":{ini_dir}"}
            )

            self.assertEqual(0, result.returncode, result.stderr)
            self.assertTrue(entries)
            for entry in entries:
                with self.subTest(entry["output"]):
                    self.assertTrue((app / entry["output"]).is_file())


if __name__ == "__main__":
    unittest.main()
