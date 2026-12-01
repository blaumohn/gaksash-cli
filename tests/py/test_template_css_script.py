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


def build_css(app, template_path):
    env = dict(os.environ)
    env["TEMPLATE_PATH"] = template_path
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


if __name__ == "__main__":
    unittest.main()
