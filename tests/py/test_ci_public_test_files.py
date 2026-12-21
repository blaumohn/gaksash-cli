"""Vorbereitungen der CI-Testfälle test-push-deploy und test-rollback.

Belegt ohne Docker: Die Vorbereitungen aus bin/ci laufen in einem
Wegwerf-Repo mit der echten .gitignore durch (Exit 0), und die Testdatei
liegt danach unter public/ im Arbeitsbaum, von wo prepare_deploy_dir
(scripts/pipeline_lib.sh) sie per cp -a ins Deploy-Artefakt kopiert.
"""

import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
BIN_CI = REPO_ROOT / "bin" / "ci"
PIPELINE_LIB = REPO_ROOT / "scripts" / "pipeline_lib.sh"
GITIGNORE = REPO_ROOT / ".gitignore"

CASES = {
    "setup_push_deploy_test": (
        "public/ci-diff-test.html",
        "ci-diff-test",
    ),
    "setup_rollback_test": (
        "public/rollback-sentinel.html",
        "rollback-sentinel",
    ),
}


def shell_function(path: Path, name: str) -> str:
    text = path.read_text(encoding="utf-8")
    match = re.search(
        rf"^{re.escape(name)}\(\) \{{\n.*?^\}}\n", text, re.M | re.S
    )
    if match is None:
        raise AssertionError(f"{name} fehlt in {path}")
    return match.group(0)


def git(repo: Path, *args: str) -> str:
    result = subprocess.run(
        ["git", "-C", str(repo), *args],
        check=True,
        capture_output=True,
        text=True,
    )
    return result.stdout


class CiPublicTestFilesTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="ci-public-"))
        self.addCleanup(shutil.rmtree, self.tmp, True)
        self.repo = self.tmp / "repo"
        self.repo.mkdir()
        git(self.repo, "init", "-q")
        shutil.copy(GITIGNORE, self.repo / ".gitignore")
        public = self.repo / "public"
        public.mkdir()
        (public / "index.php").write_text("<?php\n", encoding="utf-8")
        (public / ".htaccess").write_text("# ci\n", encoding="utf-8")
        git(self.repo, "add", ".gitignore", "public")
        git(
            self.repo,
            "-c",
            "user.name=CI Test",
            "-c",
            "user.email=ci@test.invalid",
            "commit",
            "-q",
            "-m",
            "init",
        )

    def run_setup(self, name: str) -> subprocess.CompletedProcess:
        script = (
            "set -euo pipefail\n"
            + shell_function(BIN_CI, name)
            + f"{name}\n"
        )
        return subprocess.run(
            ["bash", "-c", script],
            cwd=self.repo,
            capture_output=True,
            text=True,
        )

    def copy_public_like_artifact(self) -> Path:
        deploy_dir = self.tmp / "deploy"
        deploy_dir.mkdir()
        subprocess.run(
            ["cp", "-a", "public", str(deploy_dir) + "/"],
            cwd=self.repo,
            check=True,
        )
        return deploy_dir

    def test_vorbereitungen_exit_0_und_datei_im_artefakt(self):
        for name, (rel_path, marker) in CASES.items():
            with self.subTest(name=name):
                result = self.run_setup(name)
                self.assertEqual(
                    result.returncode, 0, result.stdout + result.stderr
                )
                worktree_file = self.repo / rel_path
                self.assertTrue(worktree_file.is_file())
                self.assertIn(
                    marker, worktree_file.read_text(encoding="utf-8")
                )

        deploy_dir = self.copy_public_like_artifact()
        for rel_path, marker in CASES.values():
            artifact_file = deploy_dir / rel_path
            self.assertTrue(artifact_file.is_file(), rel_path)
            self.assertIn(
                marker, artifact_file.read_text(encoding="utf-8")
            )

    def test_setup_ohne_public_legt_ordner_an(self):
        for name, (rel_path, marker) in CASES.items():
            with self.subTest(name=name):
                shutil.rmtree(self.repo / "public", ignore_errors=True)
                self.assertFalse((self.repo / "public").exists())

                result = self.run_setup(name)

                self.assertEqual(
                    result.returncode, 0, result.stdout + result.stderr
                )
                self.assertIn(
                    marker,
                    (self.repo / rel_path).read_text(encoding="utf-8"),
                )

    def test_testdateien_bleiben_von_gitignore_ignoriert(self):
        for rel_path, _ in CASES.values():
            with self.subTest(path=rel_path):
                result = subprocess.run(
                    ["git", "-C", str(self.repo), "check-ignore",
                     rel_path],
                    capture_output=True,
                    text=True,
                )
                self.assertEqual(result.returncode, 0, rel_path)

    def test_gitignore_ignoriert_public_ganz(self):
        lines = GITIGNORE.read_text(encoding="utf-8").splitlines()
        public_rules = [
            line.strip()
            for line in lines
            if "public" in line and not line.lstrip().startswith("#")
        ]
        self.assertEqual(
            public_rules,
            ["/public/*"],
        )

    def test_artefakt_kopiert_public_aus_dem_arbeitsbaum(self):
        body = shell_function(PIPELINE_LIB, "prepare_deploy_dir")
        self.assertRegex(body, r"(?m)^\s*cp -a public\b")

    def test_bin_ci_fuegt_nichts_unter_public_zu_git_hinzu(self):
        text = BIN_CI.read_text(encoding="utf-8")
        self.assertIsNone(
            re.search(r"(?m)^\s*git add (-f )?public/", text)
        )
        for name in CASES:
            self.assertNotIn("git ", shell_function(BIN_CI, name))


if __name__ == "__main__":
    unittest.main()
