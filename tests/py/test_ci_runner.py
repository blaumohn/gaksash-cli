import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

REPO_ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(REPO_ROOT / "src"))

from cli.py.ci import runner  # noqa: E402
from cli.py.util import compose_runner  # noqa: E402


class CiRunnerTest(unittest.TestCase):
    def test_rejects_missing_pipeline(self):
        self.assertIsNone(runner.resolve_pipeline([]))

    def test_rejects_extra_args(self):
        self.assertIsNone(runner.resolve_pipeline(["preview", "extra"]))

    def test_main_rejects_extra_args(self):
        with patch.object(
            sys, "argv", ["runner.py", "preview", "extra"]
        ):
            self.assertEqual(runner.main(), 1)

    def test_build_ci_run_id_contains_test_case(self):
        run_id = runner.build_ci_run_id("test-push-deploy")

        self.assertRegex(run_id, r"^ci-test-push-deploy-[0-9a-f]{32}$")

    def test_runner_env_sets_run_id_with_prefix(self):
        env = compose_runner.runner_env("local-deploy")

        self.assertRegex(
            env["PIPELINE_RUN_ID"], r"^local-deploy-[0-9a-f]{32}$"
        )

    def test_pipeline_test_env_sets_new_run_id(self):
        first = runner.pipeline_test_env("preview", "test-push-deploy")
        second = runner.pipeline_test_env("preview", "test-push-deploy")

        self.assertIn("PIPELINE_RUN_ID", first)
        self.assertNotEqual(
            first["PIPELINE_RUN_ID"], second["PIPELINE_RUN_ID"]
        )

    def test_pipeline_test_env_log_format_fuer_typen_unterdrückung(
        self,
    ):
        env = runner.pipeline_test_env("preview", "test-rollback")

        self.assertEqual(env["LOG_FORMAT"], "json")

    def test_pipeline_test_env_kein_log_format_ohne_unterdrückung(self):
        env = runner.pipeline_test_env("preview", "test-push-deploy")

        self.assertNotIn("LOG_FORMAT", env)

    def test_pipeline_test_env_neutralisiert_content_path(self):
        env = runner.pipeline_test_env("preview", "test-admin-deploy")

        self.assertEqual("", env["CI_CONTENT_PATH"])

    def test_content_relativ_setzt_content_path(self):
        with (
            patch.object(runner, "run_test_prepare") as prepare,
            patch.object(runner, "_run_content_test") as run_test,
        ):
            runner.run_content_sftp_relative_test("preview")

        prepare.assert_called_once_with("preview", ".local/content")
        test_case, env, vol_args = run_test.call_args.args
        self.assertEqual("content-relativ", test_case)
        self.assertEqual(".local/content", env["CI_CONTENT_PATH"])
        self.assertEqual([], vol_args)

    def test_content_absolut_setzt_content_path_ohne_mount(self):
        with (
            patch.object(
                runner, "build_ci_run_id", return_value="ci-content-abc"
            ),
            patch.object(runner, "run_test_prepare") as prepare,
            patch.object(runner, "_run_content_test") as run_test,
        ):
            runner.run_content_sftp_absolute_test("preview")

        expected_path = "/tmp/ci-content-abc"
        prepare.assert_called_once_with("preview", expected_path)
        test_case, env, vol_args = run_test.call_args.args
        self.assertEqual("content-absolut", test_case)
        self.assertEqual(expected_path, env["CI_CONTENT_PATH"])
        self.assertEqual([], vol_args)


class CiRunnerDemoSitesTest(unittest.TestCase):
    """Je Eintrag der Demo-Site-Liste ein Testfall test-site."""

    def list_file(self, text):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        path = Path(base.name) / "sites.txt"
        path.write_text(text, encoding="utf-8")
        return path

    def site_dir(self, name, pipelines=("preview",)):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        folder = Path(base.name) / name
        folder.mkdir()
        for pipeline in pipelines:
            (folder / f"{pipeline}.yaml").write_text(
                "SITE_NAME: Probe\n"
            )
        return str(folder)

    def run_tests_with(self, path):
        calls = []

        def fake_compose(*args, env=None, **kwargs):
            calls.append((args, dict(env or {})))
            return subprocess.CompletedProcess(args, 0)

        with patch.dict(os.environ, {runner.DEMO_SITES_ENV: str(path)}):
            sites = runner.demo_sites("preview")
            with (
                patch.object(runner, "run_test_prepare"),
                patch.object(
                    runner, "compose", side_effect=fake_compose
                ),
                patch.object(
                    runner, "_run_filtered_test", return_value=0
                ),
            ):
                runner.run_tests("preview", sites)
        return [
            env["CI_SITE"]
            for args, env in calls
            if f"CI_TEST_CASE={runner.CI_SITE_TEST_CASE}" in args
        ]

    def test_versionierte_liste_ergibt_testfall_test_site(self):
        sites = self.run_tests_with(runner.demo_sites_file())
        expected = [
            line.strip()
            for line in runner.demo_sites_file()
            .read_text()
            .splitlines()
            if line.strip() and not line.startswith("#")
        ]

        self.assertTrue(expected)
        self.assertEqual(expected, sites)

    def test_zwei_eintraege_ergeben_zwei_testfaelle(self):
        first = self.site_dir("eins")
        second = self.site_dir("zwei")
        path = self.list_file(
            f"# Kopf\n\n{first}\n  \n# {second}x\n{second}\n"
        )

        self.assertEqual([first, second], self.run_tests_with(path))

    def test_bestehende_testfaelle_ohne_ci_site(self):
        env = runner.pipeline_test_env("preview", "test-admin-deploy")

        self.assertEqual("", env["CI_SITE"])

    def test_eintrag_ohne_site_ordner_nennt_pfad(self):
        path = self.list_file("vorlagen/gibt-es-nicht/site\n")

        with (
            patch.dict(os.environ, {runner.DEMO_SITES_ENV: str(path)}),
            self.assertRaisesRegex(
                RuntimeError, "vorlagen/gibt-es-nicht/site"
            ),
        ):
            runner.demo_sites("preview")

    def test_eintrag_ohne_site_datei_der_pipeline_bricht_ab(self):
        folder = self.site_dir("nur-dev", pipelines=("dev",))
        path = self.list_file(f"{folder}\n")

        with (
            patch.dict(os.environ, {runner.DEMO_SITES_ENV: str(path)}),
            self.assertRaisesRegex(RuntimeError, "preview.yaml"),
        ):
            runner.demo_sites("preview")

    def test_fehlerhafte_liste_startet_keinen_stack(self):
        path = self.list_file("vorlagen/gibt-es-nicht/site\n")

        with (
            patch.dict(os.environ, {runner.DEMO_SITES_ENV: str(path)}),
            patch.object(runner, "build_image") as build,
            patch.object(runner, "down_stack"),
        ):
            self.assertEqual(1, runner.run_pipeline("preview"))
        build.assert_not_called()

    def test_fehlende_liste_ergibt_keine_demo_sites(self):
        with patch.dict(
            os.environ, {runner.DEMO_SITES_ENV: "/gibt-es-nicht.txt"}
        ):
            self.assertEqual([], runner.demo_sites("preview"))


if __name__ == "__main__":
    unittest.main()


class CiRunnerDevTest(unittest.TestCase):
    """ci dev: dev-smoke, dann apache-test, dann README-Ablauf."""

    def run_dev_with(self, codes):
        calls = []

        def fake_compose(*args, **kwargs):
            service = next(
                (
                    name
                    for name in (
                        runner.CI_SERVICE_DEV,
                        runner.CI_SERVICE_APACHE,
                    )
                    if name in args
                ),
                None,
            )
            step = service
            if args[0] == "run":
                step = "readme"
            calls.append(step)
            return subprocess.CompletedProcess(args, codes.get(step, 0))

        with patch.object(runner, "compose", side_effect=fake_compose):
            rc = runner.run_dev()
        return rc, calls

    def test_reihenfolge_dev_apache_readme(self):
        rc, calls = self.run_dev_with({})

        self.assertEqual(0, rc)
        self.assertEqual(["dev-smoke", "apache-test", "readme"], calls)

    def test_apache_fehler_ohne_readme(self):
        rc, calls = self.run_dev_with({"apache-test": 3})

        self.assertEqual(3, rc)
        self.assertEqual(["dev-smoke", "apache-test"], calls)

    def test_dev_fehler_ohne_apache_test(self):
        rc, calls = self.run_dev_with({"dev-smoke": 2})

        self.assertEqual(2, rc)
        self.assertEqual(["dev-smoke"], calls)

    def test_readme_fehler_bestimmt_exit_code(self):
        rc, calls = self.run_dev_with({"readme": 4})

        self.assertEqual(4, rc)
        self.assertEqual(["dev-smoke", "apache-test", "readme"], calls)
