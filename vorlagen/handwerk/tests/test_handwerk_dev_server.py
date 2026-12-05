"""Dev-Server der Handwerk-Demo über scripts/site.py start dev.

Neubau bei Änderungen an Inhalt, Quellen unter src/ und Unterordnern
von CONTENT_PATH; echter Build mit node_modules der Vorlage.
"""

import shutil
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
# Testhelfer des Gerüsts (tests/py) aus der Wurzel des Monorepos.
sys.path.insert(0, str(ROOT))

from tests.py.ports import free_port  # noqa: E402
from tests.py.template_app import make_app  # noqa: E402
from tests.py.template_deps import require_template_deps  # noqa: E402
from tests.py.test_dev_template_root import (  # noqa: E402
    Running,
    app_env,
    contains,
    port_open,
    read,
    wait_for,
)

HANDWERK = "vorlagen/handwerk"
DEMO = f"{HANDWERK}/demo-site"
NODE_MODULES = ROOT / HANDWERK / "node_modules"
HANDWERK_SETUP = f".venv/bin/python scripts/site.py {DEMO} setup dev"
# Zeile von build site je Lauf des Handwerk-Befehls.
BUILD_LINE = "Befehl node:"


class HandwerkDevServerTest(unittest.TestCase):
    """Dev-Server der Handwerk-Demo über scripts/site.py start dev."""

    def setUp(self):
        require_template_deps(
            NODE_MODULES,
            f"{HANDWERK}/node_modules",
            f"einmal vorab: {HANDWERK_SETUP}",
        )
        self._base = tempfile.TemporaryDirectory()
        self.addCleanup(self._base.cleanup)
        self.app = make_app(self._base.name, "vorlage")
        self.template = self.app / HANDWERK
        shutil.copytree(
            ROOT / HANDWERK,
            self.template,
            ignore=shutil.ignore_patterns("node_modules", ".astro"),
        )
        (self.template / "node_modules").symlink_to(NODE_MODULES)
        self.log = Path(self._base.name) / "dev.log"
        self.home = self.app / "var/cache/html/home/de/index.html"

    def site(self, *args):
        return [sys.executable, "scripts/site.py", DEMO, *args]

    def builds(self):
        return read(self.log).count(BUILD_LINE)

    def change(self, relative, old, new):
        path = self.template / relative
        text = path.read_text(encoding="utf-8")
        self.assertIn(old, text)
        path.write_text(text.replace(old, new, 1), encoding="utf-8")

    def assert_rebuild_with(self, marker):
        self.assertTrue(
            wait_for(lambda: contains(self.home, marker), 120),
            read(self.log),
        )

    def test_rebuilds_on_content_and_source_changes(self):
        built = subprocess.run(
            self.site("build", "dev"),
            cwd=self.app,
            env=app_env(self.app),
            capture_output=True,
            text=True,
            timeout=300,
            check=False,
        )
        self.assertEqual(
            0, built.returncode, built.stdout + built.stderr
        )
        self.assertFalse(contains(self.home, "DEV-MARKER-84461"))
        port = free_port()
        server = Running(
            self.site("start", "dev", "--port", str(port)),
            self.app,
            self.log,
        )
        try:
            self.assertTrue(
                wait_for(
                    lambda: (
                        read(self.log).count("Vorlage-Watch aktiv") == 4
                    ),
                    60,
                ),
                read(self.log),
            )
            for name in [
                "src",
                "build",
                "build.mjs",
                "astro.config.mjs",
            ]:
                self.assertIn(
                    "Vorlage-Watch aktiv: "
                    f"{self.template.resolve() / name}",
                    read(self.log),
                )
            self.assertTrue(wait_for(lambda: port_open(port), 30))
            time.sleep(1)

            # Inhalt: Neubau mit den Site-Werten der Demo, danach Ruhe.
            before = self.builds()
            self.change(
                "fixtures/start.yaml",
                "Neue Sohlen für alte Lieblingsschuhe",
                "Neue Sohlen für alte Lieblingsschuhe DEV-MARKER-84461",
            )
            self.assert_rebuild_with("DEV-MARKER-84461")
            self.assertIn("Sohle und Naht Demo", read(self.home))
            self.assertNotIn("Testinstanz", read(self.home))
            self.assertTrue(
                wait_for(lambda: self.builds() > before, 30),
                read(self.log),
            )
            after = self.builds()
            time.sleep(10)
            self.assertEqual(after, self.builds(), read(self.log))

            # Quelle der Vorlage unter src/.
            self.change(
                "src/copy/de.ts",
                "Alle Rechte vorbehalten.",
                "Alle Rechte vorbehalten. SRC-MARKER-84461",
            )
            self.assert_rebuild_with("SRC-MARKER-84461")

            # Unterordner von CONTENT_PATH.
            self.assertTrue(
                wait_for(lambda: self.builds() > after, 30),
                read(self.log),
            )
            before = self.builds()
            work = (
                self.template
                / "fixtures/werkstuecke/sneaker-sohle.yaml"
            )
            work.write_text(
                work.read_text(encoding="utf-8") + "\n",
                encoding="utf-8",
            )
            self.assertTrue(
                wait_for(lambda: self.builds() > before, 120),
                read(self.log),
            )
        finally:
            server.stop()


if __name__ == "__main__":
    unittest.main()
