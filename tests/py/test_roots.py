"""Paketwurzel und Projektwurzel (src/cli/py/util/roots.py)."""

import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "src"))

from cli.py.util import roots  # noqa: E402


class RootsTest(unittest.TestCase):
    def test_package_root_is_repo_root(self):
        self.assertEqual(ROOT, roots.package_root())

    def test_project_root_from_environment(self):
        with (
            tempfile.TemporaryDirectory() as base,
            patch.dict(os.environ, {"APP_PROJECT_ROOT": base}),
        ):
            self.assertEqual(Path(base).resolve(), roots.project_root())

    def test_project_root_without_environment_is_package_root(self):
        env = {
            key: value
            for key, value in os.environ.items()
            if key != "APP_PROJECT_ROOT"
        }
        with patch.dict(os.environ, env, clear=True):
            self.assertEqual(roots.package_root(), roots.project_root())

    def test_empty_environment_value_is_package_root(self):
        with patch.dict(os.environ, {"APP_PROJECT_ROOT": ""}):
            self.assertEqual(roots.package_root(), roots.project_root())

    def test_missing_folder_names_path(self):
        with tempfile.TemporaryDirectory() as base:
            missing = str(Path(base) / "gibt-es-nicht")
            with (
                patch.dict(os.environ, {"APP_PROJECT_ROOT": missing}),
                self.assertRaises(RuntimeError) as raised,
            ):
                roots.project_root()

        self.assertIn(missing, str(raised.exception))


if __name__ == "__main__":
    unittest.main()
