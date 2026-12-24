"""Compose-Aufruf von cli ci: Paket-Dateien, Projektwurzel, path-Repos.

Alle Tests prüfen nur die erzeugten Argumente, ohne Docker.
"""

import importlib.util
import json
import os
import re
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import yaml

REPO_ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(REPO_ROOT / "src"))

from cli.py.ci import runner  # noqa: E402
from cli.py.util import compose_runner  # noqa: E402

RELATIVE = "src/resources/ci/docker-compose.ci.yml"
PACKAGE_NAME = "vendor-x/paket"


def write_manifest(root: Path, repositories) -> None:
    (root / "composer.json").write_text(
        json.dumps({"repositories": repositories}), encoding="utf-8"
    )


class ComposeArgsBase(unittest.TestCase):
    def setUp(self):
        compose_runner._overrides.clear()
        self.addCleanup(compose_runner._overrides.clear)
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.base = Path(self.tmp.name).resolve()

    def folder(self, name: str) -> Path:
        path = self.base / name
        path.mkdir(parents=True)
        return path

    def use_roots(self, package: Path, project: Path):
        manifest = package / "composer.json"
        if not manifest.exists():
            manifest.write_text(
                json.dumps({"name": PACKAGE_NAME}), encoding="utf-8"
            )
        for target, value in (
            ("package_root", package),
            ("project_root", project),
        ):
            patcher = patch.object(
                compose_runner, target, return_value=value
            )
            patcher.start()
            self.addCleanup(patcher.stop)


class GeruestRepoTest(ComposeArgsBase):
    def setUp(self):
        super().setUp()
        self.use_roots(REPO_ROOT, REPO_ROOT)

    def test_gleiche_wurzel_im_geruest_repo(self):
        cmd = compose_runner.compose_cmd("up", "dev-smoke")
        env = compose_runner.compose_env({})

        self.assertEqual(
            str(REPO_ROOT / RELATIVE),
            cmd[cmd.index("-f") + 1],
        )
        self.assertEqual(["up", "dev-smoke"], cmd[-2:])
        self.assertEqual(
            str(REPO_ROOT), env[compose_runner.PROJECT_ROOT_VAR]
        )
        self.assertEqual("/repo/bin/ci", env["CI_DEV_SCRIPT"])
        self.assertTrue((REPO_ROOT / RELATIVE).is_file())

    def test_ci_dev_ruft_compose_mit_paketdatei(self):
        calls = []

        def fake_run(cmd, **kwargs):
            calls.append((cmd, kwargs["env"]))
            return type("R", (), {"returncode": 0})()

        with patch.object(
            compose_runner.subprocess, "run", side_effect=fake_run
        ):
            self.assertEqual(0, runner.run_dev())

        self.assertEqual(3, len(calls))
        for cmd, env in calls:
            self.assertEqual(["docker", "compose"], cmd[:2])
            self.assertIn(str(REPO_ROOT / RELATIVE), cmd)
            self.assertEqual(str(REPO_ROOT), env["CI_PROJECT_ROOT"])


class ProjektnameTest(ComposeArgsBase):
    def setUp(self):
        super().setUp()
        self.package = self.folder("paket")

    def name_of(self, project: Path) -> str:
        self.use_roots(self.package, project)
        cmd = compose_runner.compose_cmd("ps")
        return cmd[cmd.index("-p") + 1]

    def test_name_aus_ordner_und_hash(self):
        project = self.folder("Mein Projekt_1")

        name = self.name_of(project)

        self.assertRegex(name, r"^mein-projekt-1-[0-9a-f]{8}$")

    def test_gleicher_ordnername_anderer_pfad(self):
        first = self.folder("a/site")
        second = self.folder("b/site")

        self.assertNotEqual(
            self.name_of(first), self.name_of(second)
        )

    def test_name_ist_gueltig_und_stabil(self):
        project = self.folder("--Äö--")

        name = self.name_of(project)

        self.assertRegex(name, r"^[a-z0-9][a-z0-9-]*$")
        self.assertEqual(name, self.name_of(project))


class DiensteTest(unittest.TestCase):
    def test_repo_services_gleich_compose(self):
        path = REPO_ROOT / RELATIVE
        data = yaml.safe_load(path.read_text(encoding="utf-8"))
        mounting = {
            name
            for name, service in data["services"].items()
            if any(
                re.search(r":/repo(:|$)", str(v))
                for v in service.get("volumes", [])
            )
        }

        self.assertEqual(
            mounting, set(compose_runner.REPO_SERVICES)
        )


class PaketAnderswoTest(ComposeArgsBase):
    def test_paket_und_projekt_getrennt(self):
        package = self.folder("vendor/paket")
        project = self.folder("projekt")
        self.use_roots(package, project)

        cmd = compose_runner.compose_cmd("build")
        env = compose_runner.runner_env("ci-x")

        self.assertEqual(
            str(package / RELATIVE), cmd[cmd.index("-f") + 1]
        )
        self.assertEqual(
            str(package),
            cmd[cmd.index("--project-directory") + 1],
        )
        self.assertEqual(str(project), env["CI_PROJECT_ROOT"])
        self.assertNotIn(str(project / RELATIVE), cmd)

    def test_compose_setzt_projektwurzel(self):
        package = self.folder("paket")
        project = self.folder("projekt")
        self.use_roots(package, project)
        seen = {}

        def fake_run(cmd, **kwargs):
            seen.update(kwargs["env"])
            return type("R", (), {"returncode": 0})()

        with patch.object(
            compose_runner.subprocess, "run", side_effect=fake_run
        ):
            compose_runner.compose("ps", env={"A": "b"})

        self.assertEqual(str(project), seen["CI_PROJECT_ROOT"])
        self.assertEqual("b", seen["A"])


class PathRepositoryTest(ComposeArgsBase):
    def override_of(self, cmd) -> dict:
        files = [
            cmd[i + 1] for i, a in enumerate(cmd) if a == "-f"
        ]
        self.assertEqual(2, len(files))
        return json.loads(Path(files[1]).read_text(encoding="utf-8"))

    def test_path_repo_lesend_am_selben_pfad(self):
        package = self.folder("paket")
        project = self.folder("projekt")
        lib = self.folder("bib")
        write_manifest(
            project,
            [
                {"type": "path", "url": "../bib"},
                {"type": "vcs", "url": "https://example.invalid/x"},
            ],
        )
        self.use_roots(package, project)

        cmd = compose_runner.compose_cmd("up")
        data = self.override_of(cmd)

        mount = {
            "type": "bind",
            "source": str(lib),
            "target": str(lib),
            "read_only": True,
        }
        self.assertEqual(
            {"dev-smoke", "apache-test", "ci-driver"},
            set(data["services"]),
        )
        for service in data["services"].values():
            self.assertEqual([mount], service["volumes"])

    def test_absoluter_pfad_und_platzhalter(self):
        package = self.folder("paket")
        project = self.folder("projekt")
        first = self.folder("pakete/a")
        second = self.folder("pakete/b")
        absolute = self.folder("fern")
        write_manifest(
            project,
            {
                "eins": {"type": "path", "url": "../pakete/*"},
                "zwei": {"type": "path", "url": str(absolute)},
            },
        )
        self.use_roots(package, project)

        data = self.override_of(compose_runner.compose_cmd("up"))

        sources = [
            v["source"]
            for v in data["services"]["ci-driver"]["volumes"]
        ]
        self.assertEqual(
            [str(first), str(second), str(absolute)], sources
        )

    def test_fehlender_ordner_entfaellt(self):
        package = self.folder("paket")
        project = self.folder("projekt")
        write_manifest(
            project, [{"type": "path", "url": "../gibtsnicht"}]
        )
        self.use_roots(package, project)

        with self.assertLogs(compose_runner.logger, "WARNING"):
            cmd = compose_runner.compose_cmd("up")

        self.assertEqual(1, cmd.count("-f"))

    def test_ohne_path_repo_kein_override(self):
        package = self.folder("paket")
        project = self.folder("projekt")
        write_manifest(project, [{"type": "vcs", "url": "x"}])
        self.use_roots(package, project)

        cmd = compose_runner.compose_cmd("up")

        self.assertEqual(1, cmd.count("-f"))

    def test_ohne_composer_json_kein_override(self):
        package = self.folder("paket")
        project = self.folder("projekt")
        self.use_roots(package, project)

        self.assertEqual(
            1, compose_runner.compose_cmd("up").count("-f")
        )

    def test_kaputte_composer_json_fehler(self):
        package = self.folder("paket")
        project = self.folder("projekt")
        (project / "composer.json").write_text("{", encoding="utf-8")
        self.use_roots(package, project)

        with self.assertRaises(RuntimeError):
            compose_runner.compose_cmd("up")

    def test_main_kaputte_composer_json_exit_1(self):
        package = self.folder("paket")
        project = self.folder("projekt")
        (project / "composer.json").write_text("{", encoding="utf-8")
        self.use_roots(package, project)

        with patch.object(
            sys, "argv", ["runner.py", "dev"]
        ), self.assertLogs(runner.logger, "ERROR"):
            self.assertEqual(1, runner.main())


class DevSkriptTest(ComposeArgsBase):
    """Dev-Lauf: Skript des Pakets, Arbeitskopie, Schritte."""

    def setUp(self):
        super().setUp()
        self.package = self.folder("paket")
        self.project = self.folder("projekt")
        self.use_roots(self.package, self.project)
        patcher = patch.object(
            runner, "project_root", return_value=self.project
        )
        patcher.start()
        self.addCleanup(patcher.stop)

    def installed_script(self) -> Path:
        script = self.project / "vendor" / PACKAGE_NAME / "bin/ci"
        script.parent.mkdir(parents=True)
        script.write_text("", encoding="utf-8")
        return script

    def run_dev(self):
        calls = []

        def fake_run(cmd, **kwargs):
            calls.append(cmd)
            return type("R", (), {"returncode": 0})()

        with patch.object(
            compose_runner.subprocess, "run", side_effect=fake_run
        ):
            rc = runner.run_dev()
        return rc, calls

    def test_skript_aus_vendor_des_projekts(self):
        self.installed_script()

        env = compose_runner.compose_env({})

        self.assertEqual(
            f"/repo/vendor/{PACKAGE_NAME}/bin/ci", env["CI_DEV_SCRIPT"]
        )

    def test_skript_symlink_ausserhalb(self):
        # Composer legt path-Repositories als relativen Symlink an; im
        # Container wäre das Ziel unter /repo leer. Der Pfad ist der
        # echte Pfad auf dem Rechner (dort eingebunden).
        script = self.package / "bin/ci"
        script.parent.mkdir(parents=True)
        script.write_text("", encoding="utf-8")
        link = self.project / "vendor" / PACKAGE_NAME
        link.parent.mkdir(parents=True)
        link.symlink_to(
            os.path.relpath(self.package, link.parent),
            target_is_directory=True,
        )

        env = compose_runner.compose_env({})

        self.assertEqual(
            str(self.package / "bin/ci"), env["CI_DEV_SCRIPT"]
        )
        self.assertEqual(
            str(self.package / "bin/ci"),
            compose_runner.require_dev_script(),
        )

    def test_skript_symlink_innerhalb(self):
        real = self.project / "pakete/paket/bin/ci"
        real.parent.mkdir(parents=True)
        real.write_text("", encoding="utf-8")
        link = self.project / "vendor" / PACKAGE_NAME
        link.parent.mkdir(parents=True)
        link.symlink_to(
            os.path.relpath(self.project / "pakete/paket", link.parent),
            target_is_directory=True,
        )

        self.assertEqual(
            "/repo/pakete/paket/bin/ci",
            compose_runner.dev_script(),
        )

    def test_fehlendes_skript_exit_1_mit_pfad(self):
        expected = self.project / "vendor" / PACKAGE_NAME / "bin/ci"

        with patch.object(
            sys, "argv", ["runner.py", "dev"]
        ), patch.object(
            compose_runner.subprocess, "run"
        ) as called, self.assertLogs(runner.logger, "ERROR") as logs:
            self.assertEqual(1, runner.main())

        self.assertIn(str(expected), "\n".join(logs.output))
        called.assert_not_called()

    def test_ohne_gerueststuecke_nur_dev_smoke(self):
        self.installed_script()

        rc, calls = self.run_dev()

        self.assertEqual(0, rc)
        self.assertEqual(1, len(calls))
        self.assertIn("dev-smoke", calls[0])
        self.assertNotIn("apache-test", calls[0])

    def test_readme_ablauf_wenn_projekt_ihn_hat(self):
        self.installed_script()
        flow = self.project / "tests/ci/readme-dev-user-flow.sh"
        flow.parent.mkdir(parents=True)
        flow.write_text("", encoding="utf-8")

        rc, calls = self.run_dev()

        self.assertEqual(0, rc)
        self.assertEqual(2, len(calls))
        self.assertEqual(
            ["bash", "/repo/tests/ci/readme-dev-user-flow.sh"],
            calls[1][-2:],
        )

    def test_dev_smoke_arbeitskopie_projektpfad(self):
        path = REPO_ROOT / RELATIVE
        data = yaml.safe_load(path.read_text(encoding="utf-8"))
        service = data["services"]["dev-smoke"]

        self.assertEqual("/repo", service["working_dir"])
        self.assertIn(
            "${CI_PROJECT_ROOT:?}:exec,mode=1777", service["tmpfs"]
        )
        self.assertIn("/tmp:exec,mode=1777", service["tmpfs"])
        self.assertEqual(
            "${CI_PROJECT_ROOT:?}",
            service["environment"]["CI_WORK_REPO_DIR"],
        )
        self.assertIn("${CI_DEV_SCRIPT", service["command"])


PREPARE = "bin/content-vorbereiten"


def recorded_prepare_env() -> dict:
    """Umgebung des Compose-Aufrufs von run_test_prepare."""
    seen = []

    def fake_run(cmd, **kwargs):
        seen.append(kwargs["env"])
        return type("R", (), {"returncode": 0})()

    with patch.object(
        compose_runner.subprocess, "run", side_effect=fake_run
    ):
        runner.run_test_prepare("preview")
    assert len(seen) == 1
    return seen[0]


class PreviewSkriptGeruestTest(ComposeArgsBase):
    """Preview-Lauf im Gerüst-Repo: Skripte unter /repo/bin."""

    def setUp(self):
        super().setUp()
        self.use_roots(REPO_ROOT, REPO_ROOT)
        patcher = patch.object(
            runner, "project_root", return_value=REPO_ROOT
        )
        patcher.start()
        self.addCleanup(patcher.stop)

    def test_vorbereitung_und_testfaelle(self):
        env = recorded_prepare_env()

        self.assertEqual(
            "/repo/bin/content-vorbereiten",
            env["CI_CONTENT_PREPARE_SCRIPT"],
        )
        self.assertEqual("/repo/bin/ci", env["CI_DEV_SCRIPT"])
        # Testfälle setzen kein Vorbereitungsskript: Compose nimmt
        # CI_DEV_SCRIPT.
        test_env = runner.pipeline_test_env("preview", "test-rollback")
        self.assertNotIn("CI_CONTENT_PREPARE_SCRIPT", test_env)
        self.assertEqual(
            "/repo/bin/ci",
            compose_runner.compose_env(test_env)["CI_DEV_SCRIPT"],
        )

    def test_compose_command_nutzt_variablen(self):
        data = yaml.safe_load(
            (REPO_ROOT / RELATIVE).read_text(encoding="utf-8")
        )
        command = "\n".join(data["services"]["ci-driver"]["command"])

        self.assertIn(
            "exec bash ${CI_CONTENT_PREPARE_SCRIPT:-"
            "${CI_DEV_SCRIPT:-/repo/bin/ci}}",
            command,
        )
        self.assertNotIn("/repo/${", command)


class PreviewSkriptVerbraucherTest(ComposeArgsBase):
    """Preview-Lauf im Verbraucher-Projekt: Skripte aus vendor."""

    def setUp(self):
        super().setUp()
        self.package = self.folder("paket")
        self.project = self.folder("projekt")
        self.use_roots(self.package, self.project)
        patcher = patch.object(
            runner, "project_root", return_value=self.project
        )
        patcher.start()
        self.addCleanup(patcher.stop)

    def install(self, *names: str) -> Path:
        """Pakete unter vendor des Projekts, Skripte je Name."""
        base = self.project / "vendor" / PACKAGE_NAME
        for name in names:
            script = base / name
            script.parent.mkdir(parents=True, exist_ok=True)
            script.write_text("", encoding="utf-8")
        return base

    def test_skripte_aus_vendor(self):
        self.install("bin/ci", PREPARE)

        env = recorded_prepare_env()

        self.assertEqual(
            f"/repo/vendor/{PACKAGE_NAME}/{PREPARE}",
            env["CI_CONTENT_PREPARE_SCRIPT"],
        )
        self.assertEqual(
            f"/repo/vendor/{PACKAGE_NAME}/bin/ci",
            env["CI_DEV_SCRIPT"],
        )

    def test_symlink_nach_aussen_echter_pfad(self):
        for name in ("bin/ci", PREPARE):
            script = self.package / name
            script.parent.mkdir(parents=True, exist_ok=True)
            script.write_text("", encoding="utf-8")
        link = self.project / "vendor" / PACKAGE_NAME
        link.parent.mkdir(parents=True)
        link.symlink_to(
            os.path.relpath(self.package, link.parent),
            target_is_directory=True,
        )

        env = recorded_prepare_env()

        self.assertEqual(
            str(self.package / PREPARE),
            env["CI_CONTENT_PREPARE_SCRIPT"],
        )
        self.assertEqual(
            str(self.package / "bin/ci"), env["CI_DEV_SCRIPT"]
        )

    def test_fehlende_vorbereitung_ohne_start(self):
        self.install("bin/ci")
        expected = self.project / "vendor" / PACKAGE_NAME / PREPARE

        with patch.object(
            sys, "argv", ["runner.py", "preview"]
        ), patch.object(
            compose_runner.subprocess, "run"
        ) as called, self.assertLogs(runner.logger, "ERROR") as logs:
            self.assertEqual(1, runner.main())

        self.assertIn(str(expected), "\n".join(logs.output))
        called.assert_not_called()

    def test_fehlendes_testskript_ohne_start(self):
        self.install(PREPARE)
        expected = self.project / "vendor" / PACKAGE_NAME / "bin/ci"

        with patch.object(
            sys, "argv", ["runner.py", "preview"]
        ), patch.object(
            compose_runner.subprocess, "run"
        ) as called, self.assertLogs(runner.logger, "ERROR") as logs:
            self.assertEqual(1, runner.main())

        self.assertIn(str(expected), "\n".join(logs.output))
        called.assert_not_called()


class CaDateiTest(unittest.TestCase):
    """Testzertifikat aus der Paketwurzel, nicht dem Arbeitsordner."""

    SCRIPTS = (
        REPO_ROOT / "scripts/smtp-credentials-check.py",
        REPO_ROOT / "tests/ci/smtp-smoke.py",
    )

    def load(self, path: Path):
        spec = importlib.util.spec_from_file_location(
            "ca_probe_" + path.stem.replace("-", "_"), path
        )
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def test_arbeitsordner_ist_anderes_projekt(self):
        other = tempfile.TemporaryDirectory()
        self.addCleanup(other.cleanup)
        previous = os.getcwd()
        self.addCleanup(os.chdir, previous)
        os.chdir(other.name)

        for path in self.SCRIPTS:
            with self.subTest(script=path.name):
                module = self.load(path)
                self.assertEqual(
                    str(REPO_ROOT / "tests/ci/ca.crt"),
                    module.CI_CA_FILE,
                )
                self.assertTrue(Path(module.CI_CA_FILE).is_file())


if __name__ == "__main__":
    unittest.main()
