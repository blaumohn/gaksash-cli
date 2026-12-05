"""tests/ci/publish_smoke.py: Startseite aus der Site-Definition."""

import importlib.util
import io
import json
import os
import sys
import tempfile
import types
import unittest
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path
from unittest.mock import MagicMock, patch

REPO_ROOT = Path(__file__).resolve().parents[2]
SMOKE_PATH = REPO_ROOT / "tests" / "ci" / "publish_smoke.py"
sys.path.insert(0, str(REPO_ROOT / "src"))
sys.modules.setdefault(
    "paramiko",
    types.SimpleNamespace(RejectPolicy=object, SSHClient=object),
)


def load_module():
    spec = importlib.util.spec_from_file_location(
        "publish_smoke", SMOKE_PATH
    )
    module = importlib.util.module_from_spec(spec)
    assert spec.loader is not None
    spec.loader.exec_module(module)
    return module


publish_smoke = load_module()

SITE_YAML = """\
pages:
  - path: /seite
    artifact: seite/{lang}/index.html
  - path: /
    artifact: start/{lang}/index.html
"""
VALUE = "ci-publish-probe"


def response(status=200, text=""):
    resp = MagicMock()
    resp.status_code = status
    resp.text = text
    return resp


class PublishSmokeTest(unittest.TestCase):
    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.base = Path(base.name).resolve()
        cwd = os.getcwd()
        self.addCleanup(os.chdir, cwd)
        os.chdir(self.base)
        template = self.base / "vorlage"
        (template / "build").mkdir(parents=True)
        (template / "build/site.yaml").write_text(
            SITE_YAML, encoding="utf-8"
        )
        self.config = self.base / "var/config/config.json"
        self.config.parent.mkdir(parents=True)
        self.config.write_text(
            json.dumps({"values": {"TEMPLATE_PATH": str(template)}}),
            encoding="utf-8",
        )

    def write_home(self, lang, text):
        path = self.base / "var/cache/html/start" / lang / "index.html"
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text, encoding="utf-8")

    def run_main(self, remote=None):
        cfgs = {
            "runtime": {"CONTENT_LANGS": "es, de"},
            "deploy": {"APP_ROOT_URL": "https://host.test/"},
        }
        get = MagicMock(return_value=remote or response())
        err = io.StringIO()
        with (
            patch.object(
                publish_smoke,
                "PipelineCfg",
                side_effect=lambda p: cfgs[p],
            ),
            patch.object(publish_smoke.requests, "get", get),
            redirect_stderr(err),
            redirect_stdout(io.StringIO()),
        ):
            code = publish_smoke.main([str(self.config), VALUE])
        return code, err.getvalue(), get

    def test_besteht_wenn_lokal_und_entfernt_vorhanden(self):
        self.write_home("es", f"<title>{VALUE}</title>")

        code, err, get = self.run_main(
            response(200, f"<h1>{VALUE}</h1>")
        )

        self.assertEqual(0, code, err)
        self.assertEqual(
            "https://host.test/?lang=es", get.call_args.args[0]
        )

    def test_lokal_ohne_wert_meldet_site_name_auf_start(self):
        self.write_home("es", "<title>Anderer Name</title>")

        code, err, get = self.run_main()

        self.assertEqual(1, code)
        self.assertIn("Die Vorlage muss SITE_NAME auf / zeigen", err)
        get.assert_not_called()

    def test_ohne_lokales_artefakt_meldet_site_name_auf_start(self):
        code, err, _ = self.run_main()

        self.assertEqual(1, code)
        self.assertIn("SITE_NAME auf / zeigen", err)

    def test_entfernt_ohne_wert_scheitert(self):
        self.write_home("es", VALUE)

        code, err, _ = self.run_main(response(200, "alt"))

        self.assertEqual(1, code)
        self.assertIn("Inhalt fehlt", err)

    def test_entfernt_nicht_200_scheitert(self):
        self.write_home("es", VALUE)

        code, err, _ = self.run_main(response(503, VALUE))

        self.assertEqual(1, code)
        self.assertIn("HTTP 503", err)

    def test_ohne_startseite_scheitert(self):
        site = self.base / "vorlage/build/site.yaml"
        site.write_text(
            "pages:\n  - path: /seite\n    artifact: s.html\n",
            encoding="utf-8",
        )

        code, err, _ = self.run_main()

        self.assertEqual(1, code)
        self.assertIn("keine Seite /", err)

    def test_falscher_aufruf(self):
        with redirect_stderr(io.StringIO()):
            self.assertEqual(1, publish_smoke.main([]))

    def test_nennt_keinen_blog_und_keinen_inhaltstyp(self):
        text = SMOKE_PATH.read_text(encoding="utf-8").lower()
        self.assertNotRegex(text, r"blog|slug|content_path")


if __name__ == "__main__":
    unittest.main()
