"""Dev-Lauf der CI je Projekt: Schritte und Arbeitskopie, ohne Docker.

Die Shell-Funktionen aus scripts/pipeline_lib.sh und
scripts/ci_clone_lib.sh laufen mit Platzhaltern für run_step und
composer. Die Arbeitskopie-Tests nutzen echtes git und composer.
"""

import json
import os
import shutil
import subprocess
import sys
import tempfile
import textwrap
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PACKAGE = "blaumohn/gaksash-cli"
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

        labels = (
            "Grenzprüfung",
            "Tests Gerüst",
            "Verbraucher-Test",
        )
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
                "SCHRITT Grenzprüfung",
                "SCHRITT Tests Gerüst PHP",
                "SCHRITT Tests Gerüst Python",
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


# Git soll jeden Ordner als fremd ansehen (Eigentümer-Prüfung ohne
# zweiten Benutzer nachgestellt, wie im Container mit tmpfs).
FOREIGN_OWNER = {
    "GIT_TEST_ASSUME_DIFFERENT_OWNER": "1",
    "GIT_CONFIG_GLOBAL": os.devnull,
}


@unittest.skipUnless(
    all(shutil.which(tool) for tool in ("git", "php")),
    "git und php nötig",
)
class WorkCopyTrustTest(TempTestCase):
    """Arbeitskopie in fremdem Ordner und Test-Commits mit Hooks."""

    def source(self) -> Path:
        source = self.folder("quelle")
        (source / "composer.json").write_text(
            json.dumps({"name": "local/verbraucher"}), encoding="utf-8"
        )
        (source / "composer.lock").write_text("{}\n", encoding="utf-8")
        subprocess.run(["git", "init", "-q"], cwd=source, check=True)
        subprocess.run(["git", "add", "-A"], cwd=source, check=True)
        subprocess.run(
            [*GIT, "commit", "-q", "-m", "x"], cwd=source, check=True
        )
        return source

    def source_copy(self, name: str) -> Path:
        other = self.folder(name)
        subprocess.run(["git", "init", "-q"], cwd=other, check=True)
        return other

    def lib(
        self,
        source: Path,
        body: str,
        env=None,
        foreign=True,
        trust_source=True,
    ):
        """foreign: alle Ordner fremd, nur die Quelle vertraut.

        trust_source=False: auch die Quelle ist fremd."""
        if foreign:
            # Systemkonfiguration: erreicht auch den Kindprozess des
            # lokalen Klons (GIT_CONFIG_COUNT erreicht ihn nicht).
            system = self.base / "gitconfig-system"
            trusted = (
                f"[safe]\n\tdirectory = {source}\n"
                f"\tdirectory = {source}/.git\n"
            )
            system.write_text(
                trusted if trust_source else "", encoding="utf-8"
            )
            env = {
                **FOREIGN_OWNER,
                "GIT_CONFIG_SYSTEM": str(system),
                **(env or {}),
            }
        return bash(
            f"""
            set -euo pipefail
            . {ROOT}/scripts/ci_clone_lib.sh
            SOURCE_REPO_DIR={source}
            CI_WORK_BASE={self.base}
            {body}
            """,
            source,
            {"GIT_CONFIG_GLOBAL": os.devnull, **(env or {})},
        )

    def test_arbeitskopie_ohne_dubious_ownership(self):
        source = self.source()
        target = self.base / "container" / "projekt"

        result = self.lib(
            source,
            f"""
            prepare_work_repo ci {target}
            git -C "$WORK_REPO_DIR" ls-files
            """,
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertNotIn("dubious ownership", result.stderr)
        self.assertIn("composer.json", result.stdout)

    def test_fremder_ordner_scheitert(self):
        # Gegenprobe: Ohne safe.directory gilt der Ordner als fremd.
        source = self.source()
        other = self.source_copy("fremd")

        result = self.lib(source, f"git -C {other} ls-files")

        self.assertNotEqual(0, result.returncode)
        self.assertIn("dubious ownership", result.stderr)

    def test_vertrauen_gilt_nur_fuer_arbeitskopie(self):
        source = self.source()
        other = self.source_copy("fremd")
        target = self.base / "container" / "projekt"

        result = self.lib(
            source,
            f"""
            prepare_work_repo ci {target}
            git -C {other} ls-files
            """,
        )

        self.assertNotEqual(0, result.returncode)
        self.assertIn("dubious ownership", result.stderr)

    def test_klon_fremder_quelle(self):
        source = self.source()
        other = self.source_copy("fremd")
        target = self.base / "container" / "projekt"

        result = self.lib(
            source,
            f"""
            prepare_work_repo ci {target}
            git -C "$WORK_REPO_DIR" ls-files
            echo "ENV:${{GIT_CONFIG_COUNT:-0}}"
            git -C {other} ls-files
            """,
            trust_source=False,
        )

        # Der Klon gelingt; der dritte Ordner bleibt fremd.
        self.assertIn("composer.json", result.stdout)
        self.assertIn("ENV:1", result.stdout)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("dubious ownership", result.stderr)

    def test_klon_ohne_vertrauen(self):
        # Gegenprobe: Der Test oben belegt wirklich die Quelle.
        source = self.source()
        target = self.base / "container" / "projekt"

        result = self.lib(
            source,
            f"git -c safe.directory= clone --local {source} {target}",
            trust_source=False,
        )

        self.assertNotEqual(0, result.returncode)
        self.assertIn("dubious ownership", result.stderr)

    def test_git_umgebung_zaehlt_weiter(self):
        source = self.source()
        target = self.base / "container" / "projekt"

        result = self.lib(
            source,
            f"""
            prepare_work_repo ci {target}
            printf '%s %s %s %s\\n' "$GIT_CONFIG_COUNT" \\
              "$GIT_CONFIG_KEY_0" "$GIT_CONFIG_KEY_1" \\
              "$GIT_CONFIG_VALUE_1"
            """,
            {
                "GIT_CONFIG_COUNT": "1",
                "GIT_CONFIG_KEY_0": "url.x.insteadOf",
                "GIT_CONFIG_VALUE_0": "y",
            },
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            f"2 url.x.insteadOf safe.directory {target}",
            result.stdout.strip(),
        )

    def hooked_work_copy(self) -> Path:
        """Arbeitskopie, deren pre-commit-Hook ohne .venv scheitert."""
        work = self.source()
        hook = work / ".git/hooks/pre-commit"
        hook.write_text(
            "#!/bin/sh\n.venv/bin/python scripts/gen-readme.py\n",
            encoding="utf-8",
        )
        hook.chmod(0o755)
        return work

    def test_commit_laeuft_trotz_hook(self):
        work = self.hooked_work_copy()
        (work / "composer.lock").write_text("{\"a\": 1}\n")

        plain = bash(
            f"git -C {work} commit -q -am y",
            work,
            {"GIT_CONFIG_GLOBAL": os.devnull, "HOME": str(self.base)},
        )
        self.assertNotEqual(0, plain.returncode)

        result = self.lib(
            work,
            f"""
            cd {work}
            git add composer.lock
            commit_test_case test-composer-lock-changed msg
            """,
            foreign=False,
        )

        self.assertEqual(0, result.returncode, result.stderr)
        log = subprocess.run(
            ["git", "log", "-1", "--format=%s"],
            cwd=work,
            capture_output=True,
            text=True,
            check=True,
        )
        self.assertEqual("msg", log.stdout.strip())

    def test_hooks_des_menschen_bleiben_wirksam(self):
        work = self.hooked_work_copy()
        self.lib(work, "true", foreign=False)
        (work / "composer.lock").write_text("{\"a\": 1}\n")
        subprocess.run(["git", "add", "-A"], cwd=work, check=True)

        plain = subprocess.run(
            [*GIT, "commit", "-q", "-m", "z"],
            cwd=work,
            capture_output=True,
            text=True,
            check=False,
        )

        self.assertNotEqual(0, plain.returncode)
        self.assertIn(".venv/bin/python: not found", plain.stderr)
        config = subprocess.run(
            ["git", "config", "--get", "core.hooksPath"],
            cwd=work,
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertEqual("", config.stdout)

    def test_fehler_nennt_testfall(self):
        work = self.source()

        result = self.lib(
            work,
            f"""
            cd {work}
            commit_test_case test-composer-lock-changed msg
            echo nicht-erreicht
            """,
            foreign=False,
        )

        self.assertNotEqual(0, result.returncode)
        self.assertNotIn("nicht-erreicht", result.stdout)
        self.assertIn("test-composer-lock-changed", result.stderr)


@unittest.skipUnless(
    all(shutil.which(tool) for tool in ("git", "php")),
    "git und php nötig",
)
class CiTestCaseSetupTest(TempTestCase):
    """setup_*-Testfälle aus bin/ci in einer Arbeitskopie mit Hook."""

    def setUp(self):
        super().setUp()
        app = self.folder("app")
        (app / "bin").mkdir()
        text = (ROOT / "bin/ci").read_text(encoding="utf-8").rstrip()
        self.assertTrue(text.endswith('main "$@"'))
        (app / "bin/ci").write_text(text[: -len('main "$@"')])
        (app / "scripts").symlink_to(ROOT / "scripts")
        self.ci = app / "bin/ci"
        self.work = self.folder("arbeitskopie")
        (self.work / "composer.lock").write_text("{}\n")
        subprocess.run(["git", "init", "-q"], cwd=self.work, check=True)
        subprocess.run(["git", "add", "-A"], cwd=self.work, check=True)
        subprocess.run(
            [*GIT, "commit", "-q", "-m", "x"], cwd=self.work, check=True
        )
        hook = self.work / ".git/hooks/pre-commit"
        hook.write_text("#!/bin/sh\n.venv/bin/python x.py\n")
        hook.chmod(0o755)

    def env(self):
        return {
            "PIPELINE": "preview",
            "CI_WORK_BASE": str(self.base),
            "PIPELINE_RUN_ID": "probe",
            "GIT_CONFIG_GLOBAL": os.devnull,
        }

    def run_setup(self, test_case: str):
        return bash(
            f"""
            . {self.ci}
            cd {self.work}
            setup_{test_case}
            """,
            self.work,
            self.env(),
        )

    def test_composer_lock_commit_trotz_hook(self):
        result = self.run_setup("composer_lock_test")

        self.assertEqual(0, result.returncode, result.stderr)
        log = subprocess.run(
            ["git", "log", "-1", "--format=%s"],
            cwd=self.work,
            capture_output=True,
            text=True,
            check=True,
        )
        self.assertIn("composer-lock-changed", log.stdout)

    def test_push_deploy_und_rollback_trotz_hook(self):
        for name in ("push_deploy_test", "rollback_test"):
            result = self.run_setup(name)

            self.assertEqual(0, result.returncode, result.stderr)

    def test_fehler_im_setup_nennt_testfall(self):
        result = bash(
            f"""
            . {self.ci}
            cd {self.work}
            git() {{
              case " $* " in
                *" commit "*) return 1 ;;
              esac
              command git "$@"
            }}
            setup_composer_lock_test
            echo nicht-erreicht
            """,
            self.work,
            self.env(),
        )

        self.assertNotEqual(0, result.returncode)
        self.assertNotIn("nicht-erreicht", result.stdout)
        self.assertIn("test-composer-lock-changed", result.stderr)


if __name__ == "__main__":
    unittest.main()


class PreviewLaufTest(TempTestCase):
    """Preview-Lauf: Smoke-Schritte an der Testvorlage, ohne Docker."""

    SMOKE_STEPS = [
        "SMTP-Smoke",
        "Contact-Smoke",
        "Token-Smoke",
        "Publish-Smoke",
    ]

    def preview_werte(self) -> dict:
        import yaml

        path = ROOT / "pipeline-config/preview.yaml"
        return yaml.safe_load(path.read_text(encoding="utf-8"))

    def site_wege(self) -> dict:
        werte = self.preview_werte()
        config = self.base / "config.json"
        vorlage = werte["app"]["TEMPLATE_PATH"]
        config.write_text(
            json.dumps({"values": {"TEMPLATE_PATH": vorlage}}),
            encoding="utf-8",
        )
        result = subprocess.run(
            [
                sys.executable,
                str(ROOT / "scripts/site-paths.py"),
                str(config),
            ],
            env={**os.environ, "APP_PROJECT_ROOT": str(ROOT)},
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)
        return json.loads(result.stdout)

    def test_preview_werte_der_testinstanz(self):
        werte = self.preview_werte()

        self.assertEqual("tests/vorlage", werte["app"]["TEMPLATE_PATH"])
        self.assertEqual(
            "tests/vorlage/fixtures", werte["content"]["CONTENT_PATH"]
        )

    def test_preview_smoke_schritte(self):
        app = self.folder("app")
        (app / "bin").mkdir()
        text = (ROOT / "bin/ci").read_text(encoding="utf-8").rstrip()
        self.assertTrue(text.endswith('main "$@"'))
        (app / "bin/ci").write_text(text[: -len('main "$@"')])
        (app / "scripts").symlink_to(ROOT / "scripts")

        result = bash(
            f"""
            set -euo pipefail
            . {app}/bin/ci
            run_step() {{ printf 'SCHRITT %s\\n' "$1"; }}
            run_deploy_test_case_checks() {{ :; }}
            run_post_deploy_checks "" var/deploy
            """,
            self.base,
            {
                "PIPELINE": "preview",
                "CI_WORK_BASE": str(self.base),
                "PIPELINE_RUN_ID": "probe",
            },
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            [f"SCHRITT {name}" for name in self.SMOKE_STEPS],
            result.stdout.splitlines(),
        )

    def test_testvorlage_kontakt_und_token(self):
        wege = self.site_wege()

        self.assertEqual("/kontakt", wege["contact"])
        self.assertIn("/", wege["pages"])
        site = ROOT / "tests/vorlage/build/site.yaml"
        text = site.read_text(encoding="utf-8")
        self.assertIn("private_artifact:", text)
