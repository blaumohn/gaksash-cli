"""Workflow .github/workflows/tests.yml gegen den Pre-Push-Hook.

Die Prüfungen des Workflows (Matrix) und die des Hooks (run_checks)
müssen dieselben sein, mit denselben Vorbereitungsschritten. Ohne Netz
und ohne GitHub.
"""

import re
import unittest
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / ".github/workflows/tests.yml"
HOOK = ROOT / "scripts/hooks/pre-push"
RUN_CHECKS = re.compile(
    r"^run_checks\(\) \{\n(.*?)^\}", re.DOTALL | re.MULTILINE
)
MATRIX_RUN = "composer run ${{ matrix.pruefung }}"


def load(text):
    return yaml.safe_load(text)


def workflow_text():
    return WORKFLOW.read_text(encoding="utf-8")


def hook_text():
    return HOOK.read_text(encoding="utf-8")


def job(text):
    return load(text)["jobs"]["pruefen"]


def hook_commands(text):
    """Befehle von run_checks, ohne den Klon-Pfad und ohne || return."""
    match = RUN_CHECKS.search(text)
    assert match, "run_checks fehlt im Hook"
    commands = []
    for line in match.group(1).splitlines():
        line = line.strip().removesuffix("|| return $?").strip()
        if line.startswith(("clone=", "#")) or not line:
            continue
        commands.append(line.replace('"$clone/bin/cli"', "bin/cli"))
    return commands


def workflow_commands(text):
    """Befehle der run-Schritte, die Matrix einzeln ausgeschrieben."""
    steps = job(text)["steps"]
    runs = [step["run"] for step in steps if "run" in step]
    checks = job(text)["strategy"]["matrix"]["pruefung"]
    commands = []
    for run in runs:
        if run == MATRIX_RUN:
            commands += [f"composer run {name}" for name in checks]
        else:
            commands.append(run)
    return commands


def vorbereitung(commands):
    return [c for c in commands if not c.startswith("composer run")]


def pruefungen(commands):
    return [c for c in commands if c.startswith("composer run")]


class WorkflowFileTest(unittest.TestCase):
    """Kriterien 1, 2, 4 und 5: Auslöser, Jobs, Abbruch, Rechte."""

    def test_ausloeser(self):
        # PyYAML liest den Schlüssel on als True.
        data = load(workflow_text())
        triggers = data.get("on", data.get(True))

        self.assertEqual(
            {"push", "pull_request", "workflow_dispatch"}, set(triggers)
        )
        self.assertEqual(["dev"], triggers["push"]["branches"])
        self.assertNotIn("pull_request_target", triggers)

    def test_drei_getrennte_jobs_mit_zeitgrenze(self):
        pruef_job = job(workflow_text())

        self.assertFalse(pruef_job["strategy"]["fail-fast"])
        self.assertEqual(
            ["lint:neu", "ci:dev", "ci:preview"],
            pruef_job["strategy"]["matrix"]["pruefung"],
        )
        self.assertEqual(45, pruef_job["timeout-minutes"])

    def test_neuer_push_bricht_aelteren_lauf_ab(self):
        concurrency = load(workflow_text())["concurrency"]

        self.assertTrue(concurrency["cancel-in-progress"])
        group = concurrency["group"]
        self.assertIn("github.event.pull_request.number", group)
        self.assertIn("github.ref", group)

    def test_keine_secrets_und_keine_zugangsdaten(self):
        text = workflow_text()
        data = load(text)

        self.assertEqual({"contents": "read"}, data["permissions"])
        self.assertNotRegex(text, r"secrets\.|vars\.|environment:")
        (checkout,) = [
            step
            for step in job(text)["steps"]
            if step.get("uses", "").startswith("actions/checkout@")
        ]
        self.assertIs(False, checkout["with"]["persist-credentials"])


class OhneAusnahmenTest(unittest.TestCase):
    """Kein Job und kein Schritt wird übersprungen oder toleriert."""

    def test_kein_if_und_kein_continue_on_error(self):
        data = load(workflow_text())
        for name, spec in data["jobs"].items():
            for node in [spec, *spec["steps"]]:
                with self.subTest(job=name, node=node.get("name")):
                    self.assertNotIn("if", node)
                    self.assertNotIn("continue-on-error", node)

    def test_gegenprobe_if_wird_erkannt(self):
        text = workflow_text().replace(
            "    timeout-minutes: 45\n",
            "    timeout-minutes: 45\n    if: always()\n",
        )

        self.assertNotEqual(workflow_text(), text)
        self.assertIn("if", job(text))


class HookGleichheitTest(unittest.TestCase):
    """Kriterien 3 und 6: Hook und Workflow laufen nicht auseinander."""

    def test_hook_liefert_befehle(self):
        self.assertEqual(
            [
                "composer install",
                "php bin/cli setup dev",
                "composer run lint:neu",
                "composer run ci:dev",
                "composer run ci:preview",
            ],
            hook_commands(hook_text()),
        )

    def test_gleiche_befehle_in_hook_und_flow(self):
        hook = hook_commands(hook_text())
        flow = workflow_commands(workflow_text())

        self.assertEqual(vorbereitung(hook), vorbereitung(flow))
        self.assertEqual(pruefungen(hook), pruefungen(flow))

    def test_gegenprobe_pruefung_nur_im_hook(self):
        text = hook_text().replace(
            "    composer run ci:preview\n",
            "    composer run ci:preview || return $?\n"
            "    composer run lint:extra\n",
        )

        self.assertNotEqual(hook_text(), text)
        self.assertNotEqual(
            pruefungen(hook_commands(text)),
            pruefungen(workflow_commands(workflow_text())),
        )

    def test_gegenprobe_pruefung_nur_im_workflow(self):
        text = workflow_text().replace(
            "          - ci:preview\n",
            "          - ci:preview\n          - lint:extra\n",
        )

        self.assertNotEqual(workflow_text(), text)
        self.assertNotEqual(
            pruefungen(hook_commands(hook_text())),
            pruefungen(workflow_commands(text)),
        )

    def test_gegenprobe_vorbereitung_geaendert(self):
        text = workflow_text().replace(
            "php bin/cli setup dev", "php bin/cli setup preview"
        )

        self.assertNotEqual(workflow_text(), text)
        self.assertNotEqual(
            vorbereitung(hook_commands(hook_text())),
            vorbereitung(workflow_commands(text)),
        )

    def test_gegenprobe_pruefung_umbenannt(self):
        text = workflow_text().replace("- ci:dev\n", "- ci:devel\n")

        self.assertNotEqual(workflow_text(), text)
        self.assertNotEqual(
            pruefungen(hook_commands(hook_text())),
            pruefungen(workflow_commands(text)),
        )


if __name__ == "__main__":
    unittest.main()
