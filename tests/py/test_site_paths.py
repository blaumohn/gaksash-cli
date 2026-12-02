"""scripts/site-paths.py: TEMPLATE_PATH relativ zur Projektwurzel."""

import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "scripts/site-paths.py"

SITE_YAML = """\
pages:
  - path: /
  - path: /eigene
  - path: /eintrag/{slug}
modules:
  - module: contact
    path: /schreiben
"""


class SitePathsProjectRootTest(unittest.TestCase):
    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.base = Path(base.name).resolve()
        self.project = self.base / "projekt"
        build = self.project / "vorlagen/probe/build"
        build.mkdir(parents=True)
        (build / "site.yaml").write_text(SITE_YAML, encoding="utf-8")
        self.config = self.base / "config.json"
        self.config.write_text(
            json.dumps({"values": {"TEMPLATE_PATH": "vorlagen/probe"}}),
            encoding="utf-8",
        )

    def run_script(self, project_root):
        env = dict(os.environ)
        env["APP_PROJECT_ROOT"] = str(project_root)
        return subprocess.run(
            [sys.executable, str(SCRIPT), str(self.config)],
            cwd=self.base,
            env=env,
            capture_output=True,
            text=True,
            check=False,
        )

    def test_relative_template_path_uses_project_root(self):
        result = self.run_script(self.project)

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            {"pages": ["/", "/eigene"], "contact": "/schreiben"},
            json.loads(result.stdout),
        )

    def test_project_root_that_is_no_folder_names_path(self):
        missing = self.base / "gibt-es-nicht"

        result = self.run_script(missing)

        self.assertEqual(1, result.returncode)
        self.assertEqual("", result.stdout)
        self.assertIn(str(missing), result.stderr)


if __name__ == "__main__":
    unittest.main()
