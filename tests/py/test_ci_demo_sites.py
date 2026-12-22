"""Demo-Sites der CI: Liste, site_cli, Dev-Ablauf, Testfall test-site.

Die Shell-Funktionen aus scripts/pipeline_lib.sh und bin/ci laufen mit
Platzhaltern für run_step, cli und Python; kein echter CI-Lauf. Der
CI-Runner (src/cli/py/ci/runner.py) liest Liste und Site-Ordner
relativ zur Projektwurzel.
"""

import hashlib
import os
import subprocess
import sys
import tempfile
import textwrap
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
# Standardort der Liste relativ zur Projektwurzel.
LIST = "pipeline-config/demo-sites.txt"
# Site-Ordner, den nur das Paket (dieses Repo) hat, nicht das Projekt.
PACKAGE_SITE = "tests/py/fixtures/site-wahl"
# site_cli ruft scripts/site.py des Pakets (PACKAGE_ROOT) mit
# vollem Pfad.
SITE_PY = ROOT / "scripts/site.py"

sys.path.insert(0, str(ROOT / "src"))

from cli.py.ci import runner  # noqa: E402


def bash(script, env=None, cwd=ROOT):
    return subprocess.run(
        ["bash", "-c", textwrap.dedent(script)],
        cwd=cwd,
        env={"PATH": "/usr/bin:/bin", **(env or {})},
        capture_output=True,
        text=True,
        check=False,
    )


LIB = r"""
set -euo pipefail
. scripts/shell_env.sh
. scripts/pipeline_lib.sh
"""


class DemoSitesListTest(unittest.TestCase):
    def list_file(self, text):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        path = Path(base.name) / "sites.txt"
        path.write_text(text, encoding="utf-8")
        return str(path)

    def test_kommentar_und_leerzeilen_zaehlen_nicht(self):
        path = self.list_file(
            "# Kopf\n\n  \nvorlagen/a/site\n# vorlagen/b/site\n"
            "  vorlagen/c/site  \nvorlagen/d/site"
        )

        result = bash(
            LIB + "demo_sites\n", {"CI_DEMO_SITES_FILE": path}
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            ["vorlagen/a/site", "vorlagen/c/site", "vorlagen/d/site"],
            result.stdout.splitlines(),
        )

    def test_fehlende_liste_ergibt_keine_demo_sites_mit_hinweis(self):
        result = bash(
            LIB + "demo_sites\n",
            {"CI_DEMO_SITES_FILE": "/gibt-es-nicht/sites.txt"},
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("", result.stdout)
        self.assertIn("/gibt-es-nicht/sites.txt", result.stderr)

    def test_eintrag_ohne_site_ordner_bricht_vor_setup_ab(self):
        path = self.list_file("# Probe\nvorlagen/gibt-es-nicht/site\n")

        result = bash(
            LIB
            + r"""
            PIPELINE=dev
            write_pipeline_config_from_stdin() { :; }
            run_step() { printf 'STEP %s\n' "$1"; }
            run_pipeline
            """,
            {"CI_DEMO_SITES_FILE": path},
        )

        self.assertEqual(1, result.returncode)
        self.assertIn("vorlagen/gibt-es-nicht/site", result.stderr)
        self.assertIn(path, result.stderr)
        self.assertNotIn("STEP", result.stdout)

    def test_eintrag_ohne_site_datei_der_pipeline_bricht_ab(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        site = Path(base.name) / "site"
        site.mkdir()
        (site / "preview.yaml").write_text("SITE_NAME: Probe\n")
        path = self.list_file(f"{site}\n")

        result = bash(
            LIB + "PIPELINE=dev\nload_demo_sites\n",
            {"CI_DEMO_SITES_FILE": path},
        )

        self.assertEqual(1, result.returncode)
        self.assertIn(f"{site}/dev.yaml", result.stderr)


def demo_site_list(case, pipeline="dev"):
    """Liste mit einem Site-Ordner (Site-Datei der Pipeline) in einem
    temporären Ordner; liefert (Liste, Site-Ordner)."""
    base = tempfile.TemporaryDirectory()
    case.addCleanup(base.cleanup)
    site = Path(base.name) / "demo/site"
    site.mkdir(parents=True)
    (site / f"{pipeline}.yaml").write_text("SITE_NAME: Probe\n")
    path = Path(base.name) / "sites.txt"
    path.write_text(f"# Probe\n{site}\n", encoding="utf-8")
    return str(path), str(site)


class DevPipelineTest(unittest.TestCase):
    def test_dev_lauf_richtet_ein_baut_und_prueft_jede_demo_site(self):
        path, site = demo_site_list(self)
        result = bash(
            LIB
            + r"""
            PIPELINE=dev
            write_pipeline_config_from_stdin() { :; }
            run_step() { printf '%s|%s\n' "$1" "${*:2}"; }
            run_pipeline
            """,
            env={"CI_DEMO_SITES_FILE": path},
        )

        self.assertEqual(0, result.returncode, result.stderr)
        steps = [
            line.split("|", 1) for line in result.stdout.splitlines()
        ]
        labels = [label for label, _ in steps]
        self.assertEqual(
            [
                "Setup (dev)",
                f"Setup {site} (dev)",
                "Build (dev)",
                "Grenzprüfung",
                "Tests Gerüst PHP",
                "Tests Gerüst Python",
                "Tests Vorlagen",
                "Verbraucher-Test",
                "QA-Tooling-Selbsttest",
                "HTTP-Smoke lokal",
                "Link-Check lokal",
                f"Build {site} (dev)",
                f"HTTP-Smoke {site}",
                f"Link-Check {site}",
            ],
            labels,
        )
        commands = dict(steps)
        self.assertEqual(
            f"site_cli {site} setup dev",
            commands[f"Setup {site} (dev)"],
        )
        self.assertEqual(
            f"site_cli {site} build dev",
            commands[f"Build {site} (dev)"],
        )
        self.assertEqual(
            "composer lint:grenze", commands["Grenzprüfung"]
        )
        self.assertEqual(
            "composer test:php", commands["Tests Gerüst PHP"]
        )
        self.assertEqual(
            "env CI_REQUIRE_TEMPLATE_DEPS=1 composer test:python",
            commands["Tests Gerüst Python"],
        )
        self.assertEqual(
            "env CI_REQUIRE_TEMPLATE_DEPS=1 composer test:vorlagen",
            commands["Tests Vorlagen"],
        )
        self.assertEqual(
            "composer test:consumer", commands["Verbraucher-Test"]
        )
        self.assertEqual(
            "with_dev_server public run_smoke_checks "
            "var/config/config.json",
            commands[f"HTTP-Smoke {site}"],
        )

    def test_roter_schritt_beendet_dev_lauf_rot(self):
        result = bash(
            "set -E\n"
            + LIB
            + r"""
            PIPELINE=dev
            write_pipeline_config_from_stdin() { :; }
            load_demo_sites() { :; }
            pipeline_setup() { :; }
            pipeline_build() { :; }
            env() { :; }
            npm() { printf 'nach dem Schritt\n'; }
            composer() { [[ "$*" != "test:consumer" ]] || return 7; }
            run_pipeline
            """
        )

        self.assertEqual(7, result.returncode, result.stderr)
        self.assertIn("Fehler: Verbraucher-Test", result.stdout)
        self.assertNotIn("nach dem Schritt", result.stdout)

    def test_preview_und_prod_ohne_dev_schritt(self):
        for pipeline in ("preview", "prod"):
            with self.subTest(pipeline):
                result = bash(
                    LIB
                    + f"PIPELINE={pipeline}\n"
                    + r"""
                    write_pipeline_config_from_stdin() { :; }
                    run_step() { printf '%s|%s\n' "$1" "${*:2}"; }
                    run_pipeline var/deploy
                    """
                )

                self.assertEqual(0, result.returncode, result.stderr)
                self.assertIn("SFTP-Deploy|", result.stdout)
                self.assertNotIn("Verbraucher-Test", result.stdout)
                self.assertNotIn("test:consumer", result.stdout)


class SiteCliTest(unittest.TestCase):
    def test_ohne_site_bin_cli(self):
        result = bash(
            LIB
            + r"""
            cli() { printf 'cli %s\n' "$*"; }
            site_cli "" build dev
            """
        )

        self.assertEqual("cli build dev", result.stdout.strip())

    def test_mit_site_scripts_site_py(self):
        result = bash(
            LIB
            + r"""
            cli() { printf 'cli %s\n' "$*"; }
            site_python() { printf 'echo\n'; }
            site_cli vorlagen/x/site setup dev
            """
        )

        self.assertEqual(
            f"{SITE_PY} vorlagen/x/site setup dev",
            result.stdout.strip(),
        )

    def test_python_ohne_venv_ist_python3(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)

        result = bash(
            f". {ROOT}/scripts/pipeline_lib.sh 2>/dev/null || true\n"
            "site_python\n",
            cwd=base.name,
        )

        self.assertEqual("python3", result.stdout.strip())

    def test_python_mit_venv(self):
        result = bash(LIB + "site_python\n")

        self.assertEqual(".venv/bin/python", result.stdout.strip())

    def test_ci_site_setup_build_und_konfiguration_ueber_site_py(self):
        result = bash(
            LIB
            + r"""
            PIPELINE=preview
            CI_SITE=vorlagen/x/site
            cli() { printf 'cli %s\n' "$*"; }
            site_python() { printf 'echo\n'; }
            pipeline_setup ""
            pipeline_build
            content_base_path
            template_base_path
            """
        )

        self.assertEqual(
            [
                f"{SITE_PY} vorlagen/x/site setup preview",
                f"{SITE_PY} vorlagen/x/site build preview",
                f"{SITE_PY} vorlagen/x/site config preview get "
                "CONTENT_PATH --phase build",
                f"{SITE_PY} vorlagen/x/site config preview get "
                "TEMPLATE_PATH --phase build",
            ],
            result.stdout.strip().splitlines(),
        )


class CiTestSiteTest(unittest.TestCase):
    """bin/ci ohne Aufruf von main: Testfall test-site und Smokes."""

    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        app = Path(base.name)
        (app / "bin").mkdir()
        text = (ROOT / "bin/ci").read_text(encoding="utf-8").rstrip()
        self.assertTrue(text.endswith('main "$@"'))
        (app / "bin/ci").write_text(text[: -len('main "$@"')])
        (app / "scripts").symlink_to(ROOT / "scripts")
        self.ci = app / "bin/ci"

    def run_ci(self, script, ci_site=""):
        return bash(
            f". {self.ci}\ncd {ROOT}\n. scripts/pipeline_lib.sh\n"
            + textwrap.dedent(script),
            {
                "PIPELINE": "preview",
                "CI_WORK_BASE": "/tmp",
                "PIPELINE_RUN_ID": "probe",
                "CI_SITE": ci_site,
            },
        )

    def post_deploy_steps(self, ci_site):
        result = self.run_ci(
            r"""
            run_step() { printf '%s\n' "$1"; }
            run_post_deploy_checks test-site var/deploy
            """,
            ci_site,
        )
        self.assertEqual(0, result.returncode, result.stderr)
        return result.stdout.split()

    def test_publish_smoke_fuer_jede_site(self):
        steps = [
            "SMTP-Smoke",
            "Contact-Smoke",
            "Token-Smoke",
            "Publish-Smoke",
        ]
        site = "vorlagen/x/site"
        self.assertEqual(steps, self.post_deploy_steps(site))
        self.assertEqual(steps, self.post_deploy_steps(""))

    def test_publish_smoke_mit_override_und_schluss(self):
        result = self.run_ci(
            r"""
            cli() { printf 'cli %s\n' "$*"; }
            site_python() { printf 'echo\n'; }
            run_publish_smoke
            """,
            "vorlagen/x/site",
        )

        self.assertEqual(0, result.returncode, result.stderr)
        value = "ci-" + hashlib.sha256(b"probe").hexdigest()[:8]
        self.assertEqual(
            [
                f"{SITE_PY} vorlagen/x/site publish preview "
                f'--overrides {{"SITE_NAME": "{value}"}}',
                f"{SITE_PY} vorlagen/x/site python preview "
                "--phase deploy --phase runtime "
                "tests/ci/publish_smoke.py var/config/config.json "
                f"{value}",
                f"{SITE_PY} vorlagen/x/site publish preview",
            ],
            result.stdout.strip().splitlines(),
        )

    def test_publish_smoke_ohne_blog_und_inhaltstyp(self):
        text = (ROOT / "bin/ci").read_text(encoding="utf-8")
        start = text.index("run_publish_smoke() {")
        begin = text.rindex("\n\n", 0, start)
        body = text[begin:text.index("\n}\n", start)].lower()
        self.assertNotRegex(body, r"blog|yaml|content_path|slug")

    def test_contact_smoke_mit_site_und_artefakt_konfiguration(self):
        result = self.run_ci(
            r"""
            cli() { printf 'cli %s\n' "$*"; }
            site_python() { printf 'echo\n'; }
            run_contact_smoke var/deploy
            """,
            "vorlagen/x/site",
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            f"{SITE_PY} vorlagen/x/site python preview "
            "--phase deploy --phase runtime tests/ci/contact_smoke.py "
            "var/deploy/var/config/config.json",
            result.stdout.strip(),
        )

    def test_token_smoke_mit_artefakt_config(self):
        result = self.run_ci(
            r"""
            cli() { printf 'cli %s\n' "$*"; }
            site_python() { printf 'echo\n'; }
            run_token_smoke var/deploy
            """,
            "vorlagen/x/site",
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            f"{SITE_PY} vorlagen/x/site python preview "
            "--phase deploy --phase runtime tests/ci/token_smoke.py "
            "var/deploy/var/config/config.json",
            result.stdout.strip(),
        )

    def test_testfall_test_site_verlangt_ci_site(self):
        result = self.run_ci("setup_deploy_test_case test-site\n")

        self.assertNotEqual(0, result.returncode)
        self.assertIn("CI_SITE", result.stderr)

    def test_testfall_test_site_mit_ci_site(self):
        result = self.run_ci(
            "setup_deploy_test_case test-site\n", "vorlagen/x/site"
        )

        self.assertEqual(0, result.returncode, result.stderr)

    def test_unbekannter_testfall_bricht_ab(self):
        result = self.run_ci(
            "setup_deploy_test_case test-gibt-es-nicht\n"
        )

        self.assertEqual(1, result.returncode)
        self.assertIn("unbekannter Testfall", result.stderr)


class RunnerProjectRootTest(unittest.TestCase):
    """Demo-Site-Liste und Site-Ordner relativ zu APP_PROJECT_ROOT."""

    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.project = Path(base.name).resolve()
        site = self.project / "vorlagen/probe/site"
        site.mkdir(parents=True)
        (site / "dev.yaml").write_text("SITE_NAME: Probe\n")
        lists = self.project / "pipeline-config"
        lists.mkdir(parents=True)
        (lists / "demo-sites.txt").write_text(
            "# Probe\nvorlagen/probe/site\n"
        )

    def env(self, **values):
        env = {
            key: value
            for key, value in os.environ.items()
            if key != runner.DEMO_SITES_ENV
        }
        env["APP_PROJECT_ROOT"] = str(self.project)
        env.update(values)
        return patch.dict(os.environ, env, clear=True)

    def test_liste_und_site_ordner_aus_der_projektwurzel(self):
        with self.env():
            self.assertEqual(
                self.project / LIST,
                runner.demo_sites_file(),
            )
            self.assertEqual(
                ["vorlagen/probe/site"], runner.demo_sites("dev")
            )

    def test_relative_liste_aus_der_umgebung(self):
        (self.project / "eigene.txt").write_text(
            "vorlagen/probe/site\n"
        )

        with self.env(**{runner.DEMO_SITES_ENV: "eigene.txt"}):
            self.assertEqual(
                self.project / "eigene.txt", runner.demo_sites_file()
            )
            self.assertEqual(
                ["vorlagen/probe/site"], runner.demo_sites("dev")
            )

    def test_site_ordner_nur_im_paket_fehlt_im_projekt(self):
        self.assertTrue((ROOT / PACKAGE_SITE).is_dir())
        (self.project / LIST).write_text(f"{PACKAGE_SITE}\n")

        with (
            self.env(),
            self.assertRaisesRegex(RuntimeError, "Site-Ordner fehlt"),
        ):
            runner.demo_sites("dev")


if __name__ == "__main__":
    unittest.main()
