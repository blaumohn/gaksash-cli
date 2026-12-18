"""verify_artifact aus scripts/pipeline_lib.sh gegen ein gepacktes Artefakt.

Eigener App-Root und eigenes Artefakt im tmp-Ordner; der geteilte Zustand
anderer Tests bleibt unberührt.
"""

import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
TEMPLATE = "vorlagen/probe"
MESSAGE = "[verify] public/ im Artefakt unvollständig"

APP_FILES = {
    "public/index.php": "<?php\n",
    "public/.htaccess": "RewriteEngine On\n",
    "public/_astro/index.abc123.css": "body{}\n",
    "public/media/werk/a.svg": "<svg></svg>\n",
    "public/favicon.svg": "<svg id=\"f\"></svg>\n",
    "var/cache/html/home/de/index.html": "<p>Start</p>\n",
    f"{TEMPLATE}/build/site.yaml": "pages: []\n",
}
BOOTSTRAP = "vendor/blaumohn/gaksash-runtime/src/Http/bootstrap.php"
CLI_PACKAGE = "probe/cli"
SLOT_FILES = [
    BOOTSTRAP,
    "var/.htaccess",
    f"{TEMPLATE}/.htaccess",
]


def write(path, body):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(body, encoding="utf-8")


class VerifyArtifactPublicTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="verify-84415-"))
        self.app = self.tmp / "app"
        self.slot = self.tmp / "deploy" / "app-a"
        self.lib = "scripts/pipeline_lib.sh"
        self.app.mkdir(parents=True)
        (self.app / "scripts").symlink_to(ROOT / "scripts")
        for rel, body in APP_FILES.items():
            write(self.app / rel, body)
        config = json.dumps({"values": {"TEMPLATE_PATH": TEMPLATE}})
        write(self.app / "var/config/config.json", config)
        for rel in ["public", "var/cache/html", f"{TEMPLATE}/build"]:
            shutil.copytree(self.app / rel, self.slot / rel)
        write(self.slot / "var/config/config.json", config)
        for rel in SLOT_FILES:
            write(self.slot / rel, "x\n")

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def verify(self):
        return subprocess.run(
            ["bash", "-c", '. "$2"; verify_artifact "$1"',
             "_", str(self.slot), self.lib],
            cwd=self.app, capture_output=True, text=True, check=False,
        )

    def test_vollstaendiges_artefakt_besteht(self):
        result = self.verify()

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertNotIn(MESSAGE, result.stderr)

    def test_fehlende_public_datei_meldet_unvollstaendig(self):
        (self.slot / "public/media/werk/a.svg").unlink()

        result = self.verify()

        self.assertNotEqual(0, result.returncode)
        self.assertIn(MESSAGE, result.stderr)

    def test_fehlender_public_ordner_meldet_unvollstaendig(self):
        shutil.rmtree(self.slot / "public/_astro")

        result = self.verify()

        self.assertNotEqual(0, result.returncode)
        self.assertIn(MESSAGE, result.stderr)

    def test_fehlender_bootstrap_der_laufzeit_scheitert(self):
        (self.slot / BOOTSTRAP).unlink()

        result = self.verify()

        self.assertNotEqual(0, result.returncode)
        self.assertIn(
            f"[verify] Artefakt fehlt: {BOOTSTRAP}", result.stderr
        )

    def add_cli_package(self, section):
        """Projekt mit dem CLI-Paket unter section, auch im Bündel."""
        cli = self.tmp / "paket"
        shutil.copytree(ROOT / "scripts", cli / "scripts")
        write(cli / "composer.json", json.dumps({"name": CLI_PACKAGE}))
        write(
            self.app / "composer.json",
            json.dumps({section: {CLI_PACKAGE: "*"}}),
        )
        write(self.slot / "vendor" / CLI_PACKAGE / "bin/cli", "x\n")
        self.lib = str(cli / "scripts/pipeline_lib.sh")

    def test_dev_cli_im_artefakt_scheitert(self):
        self.add_cli_package("require-dev")

        result = self.verify()

        self.assertNotEqual(0, result.returncode)
        self.assertIn(
            f"[verify] Dev-Paket im Artefakt: vendor/{CLI_PACKAGE}",
            result.stderr,
        )

    def test_artefakt_ohne_dev_cli_besteht(self):
        self.add_cli_package("require-dev")
        shutil.rmtree(self.slot / "vendor" / CLI_PACKAGE)

        result = self.verify()

        self.assertEqual(0, result.returncode, result.stderr)

    def test_cli_unter_require_besteht(self):
        self.add_cli_package("require")

        result = self.verify()

        self.assertEqual(0, result.returncode, result.stderr)


if __name__ == "__main__":
    unittest.main()
