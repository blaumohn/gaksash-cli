import contextlib
import importlib.util
import io
import json
import stat
import sys
import tempfile
import textwrap
import types
import unittest
from pathlib import Path
from unittest.mock import patch

REPO_ROOT = Path(__file__).resolve().parents[2]
TOKEN_SMOKE_PATH = REPO_ROOT / "tests" / "ci" / "token_smoke.py"
sys.path.insert(0, str(REPO_ROOT / "src"))
sys.path.insert(0, str(REPO_ROOT / "tests" / "ci"))
sys.modules.setdefault("paramiko", types.SimpleNamespace(RejectPolicy=object, SSHClient=object))


def load_token_smoke_module():
    spec = importlib.util.spec_from_file_location(
        "token_smoke",
        TOKEN_SMOKE_PATH,
    )
    module = importlib.util.module_from_spec(spec)
    assert spec.loader is not None
    spec.loader.exec_module(module)
    return module


token_smoke = load_token_smoke_module()


class TokenSmokeTest(unittest.TestCase):
    def test_extracts_single_token(self):
        token = "a" * 32

        self.assertEqual(token, token_smoke.extract_token(f"\n{token}\n"))

    def test_rejects_missing_token(self):
        with self.assertRaisesRegex(RuntimeError, "genau einen Token"):
            token_smoke.extract_token("kein token")

    def test_rejects_multiple_tokens(self):
        body = "\n".join(["a" * 32, "b" * 32])

        with self.assertRaisesRegex(RuntimeError, "genau einen Token"):
            token_smoke.extract_token(body)

    def test_accepts_token_task_subject(self):
        token_smoke.assert_token_subject(
            "[App/Task] Task abgeschlossen: 20260626T000000Z-token_add"
        )

    def test_rejects_unexpected_subject(self):
        with self.assertRaisesRegex(RuntimeError, "Unerwartetes Mail-Subjekt"):
            token_smoke.assert_token_subject("[App/Contact] Kontakt")

    def test_rejects_other_task_subject(self):
        subject = "[App/Task] Task abgeschlossen: 20260626T000000Z-x"
        with self.assertRaisesRegex(RuntimeError, "Mail-Subjekt"):
            token_smoke.assert_token_subject(subject)



class TokenSmokeProfileTest(unittest.TestCase):
    """Profile aus den privaten Artefakten des HTML-Caches."""

    PATTERN = "cv-private-{profile}.{lang}.html"
    # Cache einer Karriere-Site mit den Fixtures (Profil demo).
    CACHE = [
        "cv-private-demo.de.html",
        "cv-private-demo.es.html",
        "cv-public.de.html",
        "error-token-invalid.de.html",
        "home/de/index.html",
    ]

    def test_fixture_profile_demo(self):
        self.assertEqual(
            ["demo"],
            token_smoke.profiles_from_artifacts(
                self.PATTERN, self.CACHE
            ),
        )

    def test_profiles_sorted_and_unique(self):
        paths = [
            "cv-private-zeta.de.html",
            "cv-private-a.b.de.html",
            "cv-private-zeta.es.html",
        ]
        self.assertEqual(
            ["a.b", "zeta"],
            token_smoke.profiles_from_artifacts(self.PATTERN, paths),
        )

    def test_pattern_with_directory(self):
        paths = ["privat/demo/de/index.html", "privat/x/index.html"]
        self.assertEqual(
            ["demo"],
            token_smoke.profiles_from_artifacts(
                "privat/{profile}/{lang}/index.html", paths
            ),
        )

    def test_without_environment_profiles_from_cache(self):
        profiles = token_smoke.smoke_profiles(
            self.PATTERN, {}, lambda: self.CACHE
        )
        self.assertEqual(["demo"], profiles)

    def test_environment_overrides_cache(self):
        def no_cache():
            raise AssertionError("Cache nicht gelesen erwartet")

        environ = {"CI_TOKEN_PROFILE": "anders"}
        self.assertEqual(
            ["anders"],
            token_smoke.smoke_profiles(self.PATTERN, environ, no_cache),
        )

    def test_empty_environment_value_reads_cache(self):
        environ = {"CI_TOKEN_PROFILE": ""}
        self.assertEqual(
            ["demo"],
            token_smoke.smoke_profiles(
                self.PATTERN, environ, lambda: self.CACHE
            ),
        )

    def test_no_private_artifact_fails(self):
        cache = ["cv-public.de.html", "home/de/index.html"]
        with self.assertRaisesRegex(RuntimeError, "privates Artefakt"):
            token_smoke.smoke_profiles(self.PATTERN, {}, lambda: cache)

    def test_walk_files_relative_paths(self):
        tree = {
            "c": ["a.html", "home/"],
            "c/home": ["de/"],
            "c/home/de": ["index.html"],
        }

        class Client:
            def listdir_attr(self, path):
                return [
                    types.SimpleNamespace(
                        filename=name.rstrip("/"),
                        st_mode=(
                            stat.S_IFDIR if name.endswith("/")
                            else stat.S_IFREG
                        ),
                    )
                    for name in tree[path]
                ]

        self.assertEqual(
            ["a.html", "home/de/index.html"],
            list(token_smoke.walk_files(Client(), "c")),
        )


class TokenSmokeSiteTest(unittest.TestCase):
    """Weg der Token-Seite aus der Site-Definition des Artefakts."""

    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.base = Path(base.name)

    def config(self, site_yaml: str) -> str:
        template = self.base / "vorlage"
        (template / "build").mkdir(parents=True)
        (template / "build/site.yaml").write_text(
            textwrap.dedent(site_yaml), encoding="utf-8"
        )
        config = self.base / "deploy/var/config/config.json"
        config.parent.mkdir(parents=True)
        config.write_text(
            json.dumps({"values": {"TEMPLATE_PATH": str(template)}}),
            encoding="utf-8",
        )
        return str(config)

    def test_token_path_from_site_definition(self):
        config = self.config(
            """\
            pages:
              - path: /
                artifact: home/{lang}/index.html
              - path: /profil
                artifact: profil.{lang}.html
                private_artifact: profil-{profile}.{lang}.html
            """
        )

        self.assertEqual(
            {
                "path": "/profil",
                "private_artifact": "profil-{profile}.{lang}.html",
            },
            token_smoke.site_token_page(config),
        )

    def test_first_page_with_private_artifact(self):
        config = self.config(
            """\
            pages:
              - path: /mappe
                artifact: mappe.{lang}.html
                private_artifact: mappe-{profile}.{lang}.html
              - path: /cv
                artifact: cv-public.{lang}.html
                private_artifact: cv-private-{profile}.{lang}.html
            """
        )

        page = token_smoke.site_token_page(config)
        self.assertEqual("/mappe", page["path"])

    def test_site_without_token_page(self):
        config = self.config(
            """\
            pages:
              - path: /
                artifact: home/{lang}/index.html
            """
        )

        self.assertIsNone(token_smoke.site_token_page(config))

    def test_missing_site_definition_fails(self):
        config = self.base / "config.json"
        config.write_text(
            json.dumps(
                {"values": {"TEMPLATE_PATH": str(self.base / "x")}}
            ),
            encoding="utf-8",
        )

        with self.assertRaisesRegex(
            RuntimeError, "Site-Definition fehlt"
        ):
            token_smoke.site_token_page(str(config))

    def test_main_ohne_token_seite(self):
        config = self.config(
            """\
            pages:
              - path: /leistungen
                artifact: leistungen/{lang}/index.html
            """
        )
        stdout = io.StringIO()

        with (
            patch.object(token_smoke, "TokenSmoke") as smoke,
            contextlib.redirect_stdout(stdout),
        ):
            code = token_smoke.main([config])

        self.assertEqual(0, code)
        self.assertIn("keine Token-Seite", stdout.getvalue())
        smoke.assert_not_called()

    def test_main_mit_token_seite(self):
        config = self.config(
            """\
            pages:
              - path: /profil
                artifact: profil.{lang}.html
                private_artifact: profil-{profile}.{lang}.html
            """
        )

        with (
            patch.object(token_smoke, "TokenSmoke") as smoke,
            patch.object(token_smoke, "PipelineCfg"),
            patch.object(token_smoke, "MailpitClient"),
        ):
            code = token_smoke.main([config])

        self.assertEqual(0, code)
        kwargs = smoke.call_args.kwargs
        self.assertEqual("/profil", kwargs["token_path"])
        self.assertEqual(
            "profil-{profile}.{lang}.html", kwargs["private_artifact"]
        )
        smoke.return_value.run.assert_called_once_with(
            token_smoke.os.environ
        )

    def test_run_prueft_profil_aus_dem_cache(self):
        smoke = token_smoke.TokenSmoke(
            deploy_cfg={},
            runtime_cfg={},
            mailpit=None,
            token_path="/profil",
            private_artifact="profil-{profile}.{lang}.html",
        )
        cache = ["profil-demo.de.html", "home/de/index.html"]

        with (
            patch.object(smoke, "cache_paths", return_value=cache),
            patch.object(
                smoke, "rotate_and_read_token", return_value="a" * 32
            ) as rotate,
            patch.object(smoke, "run_playwright") as playwright,
            contextlib.redirect_stderr(io.StringIO()),
        ):
            smoke.run({})

        rotate.assert_called_once_with("demo")
        playwright.assert_called_once_with("demo", "a" * 32)

    def test_main_requires_config_argument(self):
        with contextlib.redirect_stderr(io.StringIO()):
            self.assertEqual(1, token_smoke.main([]))


if __name__ == "__main__":
    unittest.main()
