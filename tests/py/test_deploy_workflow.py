"""Workflow-Vorlage src/resources/github/deploy.yml.

Die Vorlage gehört in .github/workflows/ eines Projekts, das das
Gerüst über Composer einbindet. Geprüft wird die Datei, ihr Werteblock
gegen das Manifest und der Shell-Text mit eingesetzten Werten (ohne
Netz und ohne GitHub).
"""

import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / "src/resources/github/deploy.yml"
MANIFEST = ROOT / "src/resources/pipeline-config/manifest.yaml"
LOCK = "vendor/blaumohn/gaksash-cli/package-lock.json"
LOCAL = {"local", "cli"}
EXPRESSION = re.compile(r"\$\{\{\s*(.*?)\s*\}\}")
HEREDOC = re.compile(r"<< 'EOF'\n(.*?)\n\s*EOF", re.DOTALL)
FIRST_DEPLOY = re.compile(
    r"\$\{\{ github\.event\.before \|\| '(0{40})' \}\}"
)


def workflow():
    text = WORKFLOW.read_text(encoding="utf-8")
    return yaml.safe_load(text)


def steps():
    return workflow()["jobs"]["deploy"]["steps"]


def deploy_step():
    (step,) = [
        step
        for step in steps()
        if "vendor/bin/cli deploy" in step.get("run", "")
    ]
    return step


def block_template():
    """Text des Werteblocks mit den Ausdrücken der Vorlage."""
    match = HEREDOC.search(deploy_step()["run"])
    assert match, "Werteblock << 'EOF' fehlt"
    return match.group(1)


def block_groups():
    text = EXPRESSION.sub("x", block_template())
    return yaml.safe_load(text)


def block_names():
    groups = block_groups().values()
    return {name for values in groups for name in values}


def manifest_groups():
    text = MANIFEST.read_text(encoding="utf-8")
    return yaml.safe_load(text)["variable-groups"]


def local_only_names():
    """Variablen des Manifests, die nur aus local oder cli kommen."""
    specs = {
        name: spec or {}
        for variables in manifest_groups().values()
        for name, spec in variables.items()
    }
    return {
        name
        for name, spec in specs.items()
        if spec.get("sources") and set(spec["sources"]) <= LOCAL
    }


class WorkflowFileTest(unittest.TestCase):
    """Kriterium 6: gültiges YAML, Auslöser, Aufruf, erster Deploy."""

    def test_ausloeser(self):
        # PyYAML liest den Schlüssel on als True.
        triggers = workflow().get("on", workflow().get(True))

        self.assertEqual({"push", "workflow_dispatch"}, set(triggers))
        branches = triggers["push"]["branches"]
        self.assertEqual(["preview", "prod"], branches)

    def test_ruft_deploy_mit_zweignamen_auf(self):
        step = deploy_step()

        self.assertIn('vendor/bin/cli deploy "$PIPELINE"', step["run"])
        env = step["env"]
        self.assertEqual("${{ github.ref_name }}", env["PIPELINE"])

    def test_von_hand_gilt_als_erster_deploy(self):
        value = deploy_step()["env"]["LAST_DEPLOY_COMMIT"]
        match = FIRST_DEPLOY.fullmatch(value)
        self.assertIsNotNone(match, value)

        # Der Ersatzwert ist für die Shell der erste Deploy.
        result = subprocess.run(
            [
                "bash",
                "-c",
                '. "$1/scripts/pipeline_lib.sh"; '
                'is_first_deploy_commit "$2"',
                "_",
                str(ROOT),
                match.group(1),
            ],
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_composer_vor_node_und_lockdatei(self):
        names = [step["name"] for step in steps()]
        install = names.index("Abhängigkeiten installieren")
        node = names.index("Node einrichten")
        self.assertLess(names.index("PHP einrichten"), install)
        self.assertLess(install, node)
        self.assertIn("composer install", steps()[install]["run"])

        setup_node = steps()[node]["with"]
        self.assertEqual("24", setup_node["node-version"])
        self.assertEqual(LOCK, setup_node["cache-dependency-path"])
        cache = steps()[names.index("Playwright-Cache")]
        self.assertIn(f"hashFiles('{LOCK}')", cache["with"]["key"])
        self.assertNotIn("hashFiles('package-lock.json')", str(steps()))

    def test_nur_lesezugriff(self):
        permissions = workflow()["permissions"]
        self.assertEqual({"contents": "read"}, permissions)


class WorkflowValuesTest(unittest.TestCase):
    """Kriterium 7: Werteblock und Manifest."""

    def test_variablen_in_derselben_gruppe(self):
        manifest = manifest_groups()
        for group, values in block_groups().items():
            self.assertIn(group, manifest)
            missing = set(values) - set(manifest[group])
            self.assertEqual(set(), missing, group)

    def test_lokale_variablen_und_site_name(self):
        required = local_only_names() | {"SITE_NAME"}

        self.assertIn("APP_ROOT_URL", required)
        self.assertIn("SMTP_PASS", required)
        self.assertEqual(set(), required - block_names())
        self.assertIn("SITE_NAME", block_groups()["site"])


class WorkflowShellTest(unittest.TestCase):
    """Kriterium 8: Werte mit $ und Backtick kommen unverändert an."""

    SECRET = "pa$$w`rd$(touch eindringling)${HOME}"
    SITE = "Kopf `uname` $USER"

    def setUp(self):
        prefix = "deploy-workflow-"
        base = Path(tempfile.mkdtemp(prefix=prefix)).resolve()
        self.addCleanup(shutil.rmtree, base, ignore_errors=True)
        self.project = base
        cli = base / "vendor/bin/cli"
        cli.parent.mkdir(parents=True)
        # Ersatz für cli deploy: schreibt die Werte wie bin/cd.
        cli.write_text(
            "#!/usr/bin/env bash\n"
            "set -euo pipefail\n"
            f'. "{ROOT}/scripts/pipeline_lib.sh"\n'
            '[[ "$1" == deploy ]]\n'
            'PIPELINE="$2"\n'
            "write_pipeline_config_from_stdin\n",
            encoding="utf-8",
        )
        cli.chmod(0o755)

    def values(self):
        names = block_names()
        values = {name: f"wert-{name.lower()}" for name in names}
        values["SMTP_PASS"] = self.SECRET
        values["SITE_NAME"] = self.SITE
        return values

    def substitute(self, text):
        """Setzt die Ausdrücke wie GitHub ein: erster Wert gewinnt."""
        values = self.values()

        def value(match):
            names = [
                part.strip().partition(".")[2]
                for part in match.group(1).split("||")
            ]
            found = [values[name] for name in names if values.get(name)]
            return found[0] if found else ""

        return EXPRESSION.sub(value, text)

    def test_sonderzeichen_im_werteblock(self):
        script = self.substitute(deploy_step()["run"])
        env = {
            key: value
            for key, value in os.environ.items()
            if key not in ("APP_PROJECT_ROOT", "PIPELINE")
        }
        env["PIPELINE"] = "preview"

        result = subprocess.run(
            ["bash", "-c", script],
            cwd=self.project,
            env=env,
            capture_output=True,
            text=True,
            check=False,
        )

        self.assertEqual(0, result.returncode, result.stderr)
        file = self.project / ".local/preview.yaml"
        written = file.read_text("utf-8")
        data = yaml.safe_load(written)
        self.assertEqual(self.SECRET, data["smtp"]["SMTP_PASS"])
        self.assertEqual(self.SITE, data["site"]["SITE_NAME"])
        self.assertIn(f'SMTP_PASS: "{self.SECRET}"', written)
        self.assertFalse((self.project / "eindringling").exists())


if __name__ == "__main__":
    unittest.main()
