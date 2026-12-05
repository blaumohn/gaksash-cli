"""SITE_NAME-Wert des Publish-Smokes in bin/ci.

Belegt ohne Docker: publish_smoke_site_name leitet aus der Lauf-ID einen
Wert von höchstens 12 Zeichen ab (ci- plus 8 Hex-Zeichen von sha256),
zwei Lauf-IDs ergeben verschiedene Werte, und run_publish_smoke übergibt
genau diesen Wert an den publish-Override und an die Prüfung der
Startseite (tests/ci/publish_smoke.py).
"""

import hashlib
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
BIN_CI = REPO_ROOT / "bin" / "ci"

RUN_IDS = (
    "ci-content-absolut-b4d2a9526c0a464fa3c200b67410c557",
    "ci-content-absolut-0f1e2d3c4b5a69788796a5b4c3d2e1f0",
)


def shell_function(path: Path, name: str) -> str:
    text = path.read_text(encoding="utf-8")
    match = re.search(
        rf"^{re.escape(name)}\(\) \{{\n.*?^\}}\n", text, re.M | re.S
    )
    if match is None:
        raise AssertionError(f"{name} fehlt in {path}")
    return match.group(0)


def bash(script: str, *args: str) -> subprocess.CompletedProcess:
    return subprocess.run(
        ["bash", "-c", script, "bash", *args],
        capture_output=True,
        text=True,
    )


class PublishSmokeSiteNameTest(unittest.TestCase):
    def site_name(self, run_id: str) -> str:
        script = (
            "set -euo pipefail\n"
            + shell_function(BIN_CI, "publish_smoke_site_name")
            + 'publish_smoke_site_name "$1"\n'
        )
        result = bash(script, run_id)
        self.assertEqual(result.returncode, 0, result.stderr)
        return result.stdout.rstrip("\n")

    def test_kurz_und_aus_lauf_id_abgeleitet(self):
        for run_id in RUN_IDS:
            with self.subTest(run_id=run_id):
                value = self.site_name(run_id)
                self.assertLessEqual(len(value), 12)
                self.assertRegex(value, r"^ci-[0-9a-f]{8}$")
                digest = hashlib.sha256(run_id.encode()).hexdigest()
                self.assertEqual(value, f"ci-{digest[:8]}")
                self.assertEqual(value, self.site_name(run_id))

    def test_verschiedene_lauf_ids_verschiedene_werte(self):
        first, second = (self.site_name(run_id) for run_id in RUN_IDS)
        self.assertNotEqual(first, second)

    def test_ohne_lauf_id_fehler(self):
        script = (
            "set -euo pipefail\n"
            + shell_function(BIN_CI, "publish_smoke_site_name")
            + 'publish_smoke_site_name ""\n'
        )
        self.assertNotEqual(bash(script).returncode, 0)


class RunPublishSmokeTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="ci-publish-name-"))
        self.addCleanup(shutil.rmtree, self.tmp, True)

    def test_override_und_pruefung_nutzen_denselben_wert(self):
        log = self.tmp / "calls"
        script = (
            "set -euo pipefail\n"
            + shell_function(BIN_CI, "publish_smoke_site_name")
            + shell_function(BIN_CI, "run_publish_smoke")
            + 'pipeline_cli() { printf "%s\\n" "$*" >> "$LOG"; }\n'
            + "run_publish_smoke\n"
        )
        result = subprocess.run(
            ["bash", "-c", script],
            capture_output=True,
            text=True,
            env={
                "PATH": "/usr/bin:/bin",
                "LOG": str(log),
                "PIPELINE": "test",
                "PIPELINE_RUN_ID": RUN_IDS[0],
            },
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        digest = hashlib.sha256(RUN_IDS[0].encode()).hexdigest()
        value = f"ci-{digest[:8]}"
        calls = log.read_text(encoding="utf-8").splitlines()
        self.assertEqual(
            calls,
            [
                f'publish test --overrides {{"SITE_NAME": "{value}"}}',
                "python test --phase deploy --phase runtime "
                "tests/ci/publish_smoke.py var/config/config.json "
                f"{value}",
                "publish test",
            ],
        )


if __name__ == "__main__":
    unittest.main()
