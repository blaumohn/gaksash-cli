"""Compose-Aufruf von cli ci: Paket-Dateien, Projektwurzel, path-Repos.

Alle Tests prüfen nur die erzeugten Argumente, ohne Docker.
"""

import json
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


if __name__ == "__main__":
    unittest.main()
