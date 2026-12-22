"""Dienst apache-test der Docker-CI und Aufteilung der Python-Tests."""

import os
import re
import shlex
import subprocess
import sys
import unittest
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[2]
CI_DIR = ROOT / "src/resources/ci"
COMPOSE = CI_DIR / "docker-compose.ci.yml"
DOCKERFILE = CI_DIR / "Dockerfile.ci-apache"
REPO_VOLUME = "${CI_PROJECT_ROOT:?}:/repo:ro"
SCRIPT = ROOT / "tests/ci/apache-tests.sh"
APACHE_MODULE = "tests/py/test_template_slot_apache.py"


def services():
    data = yaml.safe_load(COMPOSE.read_text(encoding="utf-8"))
    return data["services"], data["volumes"]


def collect(*marker_args):
    """Knoten-IDs aus pytest --collect-only, ohne PYTEST_ADDOPTS."""
    env = {k: v for k, v in os.environ.items() if k != "PYTEST_ADDOPTS"}
    result = subprocess.run(
        [
            sys.executable, "-m", "pytest", "-q", "--collect-only",
            "-p", "no:cacheprovider", "--strict-markers",
            *marker_args, "tests/py",
        ],
        cwd=ROOT, env=env, capture_output=True, text=True, check=False,
    )
    if result.returncode != 0:
        raise AssertionError(
            f"Sammlung scheiterte ({result.returncode}):\n"
            f"{result.stdout}\n{result.stderr}"
        )
    return {
        line for line in result.stdout.splitlines() if "::" in line
    }


class ApacheServiceTest(unittest.TestCase):
    def setUp(self):
        self.services, self.volumes = services()
        self.service = self.services["apache-test"]

    def test_baut_aus_eigenem_dockerfile(self):
        build = self.service["build"]
        self.assertEqual(
            "src/resources/ci/Dockerfile.ci-apache", build["dockerfile"]
        )
        self.assertEqual(".", build["context"])
        self.assertTrue(DOCKERFILE.is_file())

    def test_read_only_mit_tmpfs_tmp(self):
        self.assertIs(True, self.service["read_only"])
        tmpfs = self.service["tmpfs"]
        mounts = [entry.split(":")[0] for entry in tmpfs]
        self.assertIn("/tmp", mounts)

    def test_repo_nur_lesend_unter_repo(self):
        self.assertIn(REPO_VOLUME, self.service["volumes"])
        repo = [
            v for v in self.service["volumes"] if ":/repo" in v
        ]
        self.assertEqual([REPO_VOLUME], repo)

    def test_eigene_cache_volumes(self):
        def named(service):
            return {
                v.split(":")[0]: v.split(":")[1]
                for v in service["volumes"]
                if not v.startswith("$")
            }

        own = named(self.service)
        dev = named(self.services["dev-smoke"])
        self.assertEqual(
            {"/home/ci/.composer", "/home/ci/.npm"}, set(own.values())
        )
        self.assertFalse(set(own) & set(dev))
        for name in own:
            self.assertIn(name, self.volumes)

    def test_startet_skript_aus_repo(self):
        self.assertEqual(
            "bash /repo/tests/ci/apache-tests.sh",
            self.service["command"],
        )
        self.assertTrue(SCRIPT.is_file())

    def test_skript_nur_marker_apache(self):
        text = SCRIPT.read_text(encoding="utf-8")
        self.assertIn("scripts/ci_clone_lib.sh", text)
        self.assertIn("prepare_repo_dir", text)
        self.assertIn("composer install:ci", text)
        self.assertIn("-r requirements.txt", text)
        self.assertIn("npm install", text)
        self.assertRegex(text, r"pytest[^\n]*(\\\n[^\n]*)*-m apache ")

    def test_ci_image_bleibt_ohne_apache_dienst(self):
        build = self.services["dev-smoke"]["build"]
        self.assertEqual(
            "src/resources/ci/Dockerfile.ci", build["dockerfile"]
        )


class ApacheDockerfileTest(unittest.TestCase):
    def setUp(self):
        self.text = DOCKERFILE.read_text(encoding="utf-8")

    def test_basis_node_22_bookworm(self):
        self.assertRegex(self.text, r"(?m)^FROM node:22-bookworm-slim$")

    def test_pakete(self):
        packages = [
            "apache2", "libapache2-mod-php8.2", "php-cli", "php-gd",
            "php-mbstring", "php-xml", "php-curl", "php-zip", "python3",
            "python3-venv", "git",
        ]
        for package in packages:
            with self.subTest(package=package):
                self.assertRegex(
                    self.text, rf"(?m)^\s+{re.escape(package)}( \\)?$"
                )
        self.assertIn("COPY --from=composer:2", self.text)

    def test_nutzer_ci_mit_uid_1000(self):
        self.assertIn("useradd -m -u 1000 ci", self.text)
        self.assertRegex(self.text, r"(?m)^USER ci$")


class PythonTestSplitTest(unittest.TestCase):
    """dev-smoke ohne, apache-test genau mit Marker apache."""

    def test_dev_smoke_ohne_marker_apache(self):
        env = services()[0]["dev-smoke"]["environment"]
        self.assertEqual(
            ["-m", "not apache"], shlex.split(env["PYTEST_ADDOPTS"])
        )

    def test_ci_driver_ohne_pytest_filter(self):
        env = services()[0]["ci-driver"]["environment"]
        self.assertNotIn("PYTEST_ADDOPTS", env)

    def test_jeder_test_genau_einmal(self):
        everything = collect()
        apache = collect("-m", "apache")
        rest = collect("-m", "not apache")

        self.assertTrue(apache)
        self.assertFalse(apache & rest)
        self.assertEqual(everything, apache | rest)
        self.assertEqual(
            {n for n in everything if n.startswith(APACHE_MODULE)},
            apache,
        )


if __name__ == "__main__":
    unittest.main()
