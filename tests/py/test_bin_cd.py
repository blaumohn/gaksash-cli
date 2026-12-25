"""bin/cd im Projekt: Deploy ohne das composer-Skript install:ci.

Die Tests kopieren bin/cd und scripts/ in einen Paket-Ordner außerhalb
des Arbeitsordners (wie vendor/<cli-paket>/ eines Projekts). Composer,
cli und die Schritte von run_pipeline sind Ersatz; ohne Netz, ohne
Docker und ohne echten Deploy.
"""

import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
VALUES = 'app:\n  APP_ROOT_URL: "https://example.invalid"\n'
GIT = [
    "git",
    "-c",
    "user.name=Test",
    "-c",
    "user.email=t@example.invalid",
]

# Ersatz am Ende von pipeline_lib.sh: run_pipeline und die Link-Prüfung
# hinterlassen eine Zeile im Protokoll.
STUBS = """
run_pipeline() {
  echo "run_pipeline PIPELINE=$PIPELINE ARGS=$*" >> "$LOG"
  return "${PIPELINE_RC:-0}"
}
run_external_link_check() { echo "link-check $*" >> "$LOG"; }
"""


def run(command, cwd, **kwargs):
    return subprocess.run(
        command,
        cwd=cwd,
        capture_output=True,
        text=True,
        check=True,
        **kwargs,
    )


class BinCdTest(unittest.TestCase):
    def setUp(self):
        base = Path(tempfile.mkdtemp(prefix="bin-cd-")).resolve()
        self.addCleanup(shutil.rmtree, base, ignore_errors=True)
        self.base = base
        self.log = base / "protokoll"
        self.package = base / "paket"
        self.project = base / "projekt"
        self.make_package()
        self.make_project()

    def make_package(self):
        (self.package / "bin").mkdir(parents=True)
        shutil.copy(ROOT / "bin/cd", self.package / "bin/cd")
        scripts = self.package / "scripts"
        scripts.mkdir()
        for script in (ROOT / "scripts").glob("*.sh"):
            shutil.copy(script, scripts / script.name)
        with (scripts / "pipeline_lib.sh").open("a") as lib:
            lib.write(STUBS)
        cli = self.package / "bin/cli"
        # bin/cli startet die Shell-Funktion cli mit php.
        cli.write_text(
            "<?php\n"
            "file_put_contents(getenv('LOG'), 'cli ' . "
            "implode(' ', array_slice($argv, 1)) . \"\\n\", "
            "FILE_APPEND);\n"
            "echo \"https://example.invalid\\n\";\n",
            encoding="utf-8",
        )
        # composer: Aufruf und stdin ins Protokoll.
        stubs = self.base / "ersatz"
        stubs.mkdir()
        composer = stubs / "composer"
        composer.write_text(
            "#!/bin/sh\n"
            'echo "composer $* stdin=$(cat | wc -c)" >> "$LOG"\n'
            'exit "${COMPOSER_RC:-0}"\n',
            encoding="utf-8",
        )
        composer.chmod(0o755)
        self.stubs = stubs

    def make_project(self):
        self.project.mkdir()
        (self.project / "composer.json").write_text(
            '{"name": "local/projekt"}', encoding="utf-8"
        )
        run([*GIT, "init", "-q"], self.project)
        run([*GIT, "add", "-A"], self.project)
        run([*GIT, "commit", "-q", "-m", "eins"], self.project)
        self.first = self.head()
        (self.project / "neu.txt").write_text("neu", encoding="utf-8")
        run([*GIT, "add", "-A"], self.project)
        run([*GIT, "commit", "-q", "-m", "zwei"], self.project)

    def head(self):
        head = run(["git", "rev-parse", "HEAD"], self.project)
        return head.stdout.strip()

    def deploy(self, last, **extra):
        env = {
            key: value
            for key, value in os.environ.items()
            if key not in ("APP_PROJECT_ROOT", "GITHUB_STEP_SUMMARY")
        }
        env.update(
            PATH=f"{self.stubs}:{os.environ['PATH']}",
            PIPELINE="preview",
            LOG=str(self.log),
            **extra,
        )
        if last is not None:
            env["LAST_DEPLOY_COMMIT"] = last
        else:
            env.pop("LAST_DEPLOY_COMMIT", None)
        return subprocess.run(
            ["bash", str(self.package / "bin/cd")],
            cwd=self.project,
            env=env,
            input=VALUES,
            capture_output=True,
            text=True,
            check=False,
        )

    def protocol(self):
        if not self.log.exists():
            return []
        return self.log.read_text(encoding="utf-8").splitlines()

    def test_ohne_aenderungen_kein_deploy(self):
        result = self.deploy(self.head())

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("Kein Deploy", result.stdout + result.stderr)
        self.assertEqual([], self.protocol())
        self.assertEqual(
            VALUES,
            (self.project / ".local/preview.yaml").read_text("utf-8"),
        )

    def test_mit_aenderungen_ohne_install_ci(self):
        result = self.deploy(self.first)

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            [
                "composer install --optimize-autoloader "
                "--no-interaction -q stdin=0",
                "run_pipeline PIPELINE=preview ARGS=var/deploy",
                "cli config preview get APP_ROOT_URL --phase deploy",
                "link-check https://example.invalid",
            ],
            self.protocol(),
        )
        self.assertNotIn("install:ci", self.log.read_text("utf-8"))

    def test_erster_deploy_ohne_vergleich(self):
        result = self.deploy("0" * 40)

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn(
            "run_pipeline PIPELINE=preview ARGS=var/deploy",
            self.protocol(),
        )

    def test_exit_code_der_pipeline(self):
        result = self.deploy(self.first, PIPELINE_RC="3")

        self.assertEqual(3, result.returncode, result.stderr)
        self.assertNotIn("link-check", " ".join(self.protocol()))

    def test_composer_fehler_vor_der_pipeline(self):
        result = self.deploy(self.first, COMPOSER_RC="5")

        self.assertNotEqual(0, result.returncode)
        self.assertNotIn("run_pipeline", " ".join(self.protocol()))

    def test_last_deploy_commit_fehlt(self):
        result = self.deploy(None)

        self.assertNotEqual(0, result.returncode)
        self.assertIn("LAST_DEPLOY_COMMIT", result.stderr)
        self.assertEqual([], self.protocol())


if __name__ == "__main__":
    unittest.main()
