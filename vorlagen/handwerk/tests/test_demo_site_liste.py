"""Versionierte Demo-Site-Liste des Monorepos nennt die Handwerk-Demo.

Die Liste (pipeline-config/demo-sites.txt) gehört zur CI des Monorepos,
nicht zur Gerüst-Suite: Dev-Lauf (scripts/pipeline_lib.sh) und
CI-Runner (src/cli/py/ci/runner.py) lesen sie am Standardort.
"""

import os
import subprocess
import sys
import textwrap
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[3]
LIST = ROOT / "pipeline-config/demo-sites.txt"
HANDWERK_DEMO = "vorlagen/handwerk/demo-site"

sys.path.insert(0, str(ROOT / "src"))

from cli.py.ci import runner  # noqa: E402


def entries():
    """Einträge der Liste ohne Kommentare und Leerzeilen."""
    return [
        line.strip()
        for line in LIST.read_text(encoding="utf-8").splitlines()
        if line.strip() and not line.startswith("#")
    ]


class DemoSiteListTest(unittest.TestCase):
    def test_versionierte_liste_nennt_handwerk_demo(self):
        result = subprocess.run(
            [
                "bash",
                "-c",
                textwrap.dedent(
                    """
                    set -euo pipefail
                    . scripts/shell_env.sh
                    . scripts/pipeline_lib.sh
                    demo_sites
                    """
                ),
            ],
            cwd=ROOT,
            env={"PATH": "/usr/bin:/bin"},
            capture_output=True,
            text=True,
            check=False,
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn(HANDWERK_DEMO, result.stdout.splitlines())
        self.assertTrue(LIST.is_file())

    def test_versionierte_liste_ergibt_testfall_test_site(self):
        calls = []

        def fake_compose(*args, env=None, **_kwargs):
            calls.append((args, dict(env or {})))
            return subprocess.CompletedProcess(args, 0)

        environment = {
            key: value
            for key, value in os.environ.items()
            if key != runner.DEMO_SITES_ENV
        }
        environment["APP_PROJECT_ROOT"] = str(ROOT)
        with patch.dict(os.environ, environment, clear=True):
            self.assertEqual(LIST, runner.demo_sites_file())
            sites = runner.demo_sites("preview")
            with (
                patch.object(runner, "run_test_prepare"),
                patch.object(
                    runner, "compose", side_effect=fake_compose
                ),
                patch.object(
                    runner, "_run_filtered_test", return_value=0
                ),
            ):
                runner.run_tests("preview", sites)
        tested = [
            env["CI_SITE"]
            for args, env in calls
            if f"CI_TEST_CASE={runner.CI_SITE_TEST_CASE}" in args
        ]

        self.assertIn(HANDWERK_DEMO, entries())
        self.assertEqual(entries(), tested)


if __name__ == "__main__":
    unittest.main()
