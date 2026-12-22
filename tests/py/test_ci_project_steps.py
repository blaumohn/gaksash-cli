"""Dev-Lauf der CI je Projekt: Schritte und Arbeitskopie, ohne Docker.

Die Shell-Funktionen aus scripts/pipeline_lib.sh und
scripts/ci_clone_lib.sh laufen mit Platzhaltern für run_step und
composer. Die Arbeitskopie-Tests nutzen echtes git und composer.
"""

import json
import os
import shutil
import subprocess
import tempfile
import textwrap
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PACKAGE = "local/shared-hosting-site-toolkit"
GIT = ("git", "-c", "user.name=t", "-c", "user.email=t@t.invalid")


def bash(script, cwd, env=None):
    return subprocess.run(
        ["bash", "-c", textwrap.dedent(script)],
        cwd=cwd,
        env={"PATH": os.environ["PATH"], **(env or {})},
        capture_output=True,
        text=True,
        check=False,
    )


class TempTestCase(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.base = Path(tmp.name).resolve()

    def folder(self, name: str) -> Path:
        path = self.base / name
        path.mkdir(parents=True)
        return path


class ProjectStepsTest(TempTestCase):
    """run_dev_test_steps: Suite des Gerüsts oder Tests des Projekts."""

    def steps(self, cwd: Path):
        # Platzhalter: run_step nennt nur die Bezeichnung.
        return bash(
            f"""
            set -euo pipefail
            . {ROOT}/scripts/shell_env.sh
            . {ROOT}/scripts/pipeline_lib.sh
            run_step() {{ printf 'SCHRITT %s: %s\\n' "$1" "${{*:2}}"; }}
            run_dev_test_steps
            """,
            cwd,
        )

    def project(self, scripts) -> Path:
        project = self.folder("projekt")
        manifest = {"name": "local/verbraucher"}
        if scripts is not None:
            manifest["scripts"] = scripts
        (project / "composer.json").write_text(
            json.dumps(manifest), encoding="utf-8"
        )
        return project

    def test_composer_skript_test_laeuft(self):
        project = self.project({"test": "phpunit"})

        result = self.steps(project)

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn(
            "SCHRITT Tests Projekt: env COMPOSER_PROCESS_TIMEOUT=0 "
            "composer run-script test",
            result.stdout,
        )

    def test_ohne_skript_test_uebersprungen(self):
        project = self.project({"lint": "phpcs"})

        result = self.steps(project)

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertNotIn("SCHRITT", result.stdout)
        self.assertIn("test fehlt", result.stderr)

    def test_ohne_scripts_und_json_uebersprungen(self):
        for project in (self.project(None), self.folder("leer")):
            result = self.steps(project)

            self.assertEqual(0, result.returncode, result.stderr)
            self.assertNotIn("SCHRITT", result.stdout)

    def test_suite_des_geruests_nicht_im_projekt(self):
        project = self.project({"test": "phpunit"})

        result = self.steps(project)

        labels = ("Tests Gerüst", "Tests Vorlagen", "Verbraucher-Test")
        for label in labels:
            self.assertNotIn(label, result.stdout)
        self.assertNotIn("QA-Tooling", result.stdout)

    def test_geruest_als_wurzelpaket_fuehrt_suite(self):
        result = self.steps(ROOT)

        self.assertEqual(0, result.returncode, result.stderr)
        labels = [
            line.split(":")[0]
            for line in result.stdout.splitlines()
        ]
        self.assertEqual(
            [
                "SCHRITT Tests Gerüst PHP",
                "SCHRITT Tests Gerüst Python",
                "SCHRITT Tests Vorlagen",
                "SCHRITT Verbraucher-Test",
                "SCHRITT QA-Tooling-Selbsttest",
            ],
            labels,
        )


@unittest.skipUnless(
    all(shutil.which(tool) for tool in ("git", "composer", "php")),
    "git, composer und php nötig",
)
class WorkCopyTest(TempTestCase):
    """Arbeitskopie unter dem Pfad der Projektwurzel."""

    def make_project(self, parent: Path) -> Path:
        """Projekt mit path-Repository ../geruest in einem Git-Repo."""
        project = parent / "projekt"
        project.mkdir(parents=True)
        (project / "composer.json").write_text(
            json.dumps(
                {
                    "name": "local/verbraucher",
                    "repositories": [
                        {"type": "path", "url": "../geruest"},
                        {"packagist.org": False},
                    ],
                    "require": {PACKAGE: "*@dev"},
                }
            ),
            encoding="utf-8",
        )
        (project / ".gitignore").write_text(
            "/vendor\n", encoding="utf-8"
        )
        subprocess.run(["git", "init", "-q"], cwd=project, check=True)
        subprocess.run(["git", "add", "-A"], cwd=project, check=True)
        subprocess.run(
            [*GIT, "commit", "-q", "-m", "x"], cwd=project, check=True
        )
        return project

    def make_geruest(self, parent: Path) -> Path:
        geruest = parent / "geruest"
        geruest.mkdir(parents=True)
        (geruest / "composer.json").write_text(
            json.dumps({"name": PACKAGE, "version": "1.0.0"}),
            encoding="utf-8",
        )
        return geruest

    def clone(self, source: Path, target: str, prefix="ci"):
        return bash(
            f"""
            set -euo pipefail
            . {ROOT}/scripts/ci_clone_lib.sh
            SOURCE_REPO_DIR={source}
            CI_WORK_BASE={self.base}
            prepare_repo_dir {prefix} {target}
            """,
            source,
            {"GIT_CONFIG_GLOBAL": os.devnull},
        )

    def composer_install(self, cwd: Path):
        return subprocess.run(
            [
                "composer",
                "install",
                "--no-interaction",
                "--no-progress",
            ],
            cwd=cwd,
            env={
                **os.environ,
                "COMPOSER_DISABLE_NETWORK": "1",
                "COMPOSER_CACHE_DIR": str(self.base / "cache"),
                "COMPOSER_HOME": str(self.base / "composer-home"),
            },
            capture_output=True,
            text=True,
            check=False,
        )

    def test_klon_liegt_unter_angegebenem_pfad(self):
        source = self.make_project(self.base / "host")
        target = self.base / "container" / "projekt"
        target.mkdir(parents=True)

        result = self.clone(source, str(target))

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(str(target), result.stdout.strip())
        self.assertTrue((target / "composer.json").is_file())

    def test_ohne_pfad_unter_ci_work_base(self):
        source = self.make_project(self.base / "host")

        result = self.clone(source, "''")

        self.assertEqual(0, result.returncode, result.stderr)
        clone = Path(result.stdout.strip())
        self.assertEqual(self.base, clone.parent)
        self.assertTrue(clone.name.startswith("ci-"))

    def test_relative_url_ab_arbeitskopie(self):
        # ../geruest liegt nur neben der Arbeitskopie, nicht neben der
        # Quelle: Composer löst die url ab der Arbeitskopie auf.
        source = self.make_project(self.base / "host")
        geruest = self.make_geruest(self.base / "container")
        target = self.base / "container" / "projekt"
        target.mkdir(parents=True)
        self.assertFalse((source.parent / "geruest").exists())

        cloned = self.clone(source, str(target))
        self.assertEqual(0, cloned.returncode, cloned.stderr)
        install = self.composer_install(target)

        self.assertEqual(
            0, install.returncode, install.stdout + install.stderr
        )
        installed = target / "vendor" / PACKAGE
        self.assertEqual(geruest.resolve(), installed.resolve())

    def test_relative_url_scheitert_anderswo(self):
        # Gegenprobe: In einer Arbeitskopie an anderer Stelle (hier mit
        # ../geruest nur neben der Quelle) wäre die url nicht
        # auflösbar.
        source = self.make_project(self.base / "host")
        self.make_geruest(self.base / "container")
        other = self.base / "anderswo" / "projekt"
        other.mkdir(parents=True)

        cloned = self.clone(source, str(other))
        self.assertEqual(0, cloned.returncode, cloned.stderr)
        install = self.composer_install(other)

        self.assertNotEqual(0, install.returncode)

    def test_paketwurzel_im_klon(self):
        project = self.folder("projekt")
        (project / "composer.json").write_text(
            json.dumps({"name": "local/verbraucher"}), encoding="utf-8"
        )
        geruest = self.folder("geruest")
        (geruest / "composer.json").write_text(
            json.dumps({"name": PACKAGE}), encoding="utf-8"
        )

        result = bash(
            f"""
            set -euo pipefail
            . {ROOT}/scripts/ci_clone_lib.sh
            package_name {geruest}
            work_package_root {project} {PACKAGE}
            work_package_root {geruest} {PACKAGE}
            """,
            self.base,
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            [PACKAGE, f"{project}/vendor/{PACKAGE}", str(geruest)],
            result.stdout.splitlines(),
        )


if __name__ == "__main__":
    unittest.main()
