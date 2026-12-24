import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import types
import unittest
from pathlib import Path
from unittest.mock import MagicMock, patch

REPO_ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(REPO_ROOT / "src"))
sys.modules.setdefault("paramiko", types.SimpleNamespace(RejectPolicy=object, SSHClient=object))


def load_module():
    path = REPO_ROOT / "scripts" / "publish.py"
    spec = importlib.util.spec_from_file_location("publish", path)
    module = importlib.util.module_from_spec(spec)
    assert spec.loader is not None
    spec.loader.exec_module(module)
    return module


publish = load_module()

from cli.py.deploy import site_paths  # noqa: E402
from cli.py.task.dispatch import TASK_SCHEMAS  # noqa: E402
from cli.py.util.roots import package_root, project_root  # noqa: E402

SITE_YAML = """\
pages:
  - path: /
  - path: /blog
  - path: /blog/{slug}
modules:
  - module: contact
    path: /kontakt
"""


def _make_slot(app_dir="app-a"):
    slot = MagicMock()
    slot.app.dir = app_dir
    return slot


def _make_sftp_ctx():
    ctx = MagicMock()
    ctx.__enter__.return_value = ctx
    return ctx


def _ok_response():
    resp = MagicMock()
    resp.status_code = 200
    resp.text = (
        "<html><head><title>Titel</title></head><body>" + "x" * 600
    )
    return resp


def _response(status_code=200, text=""):
    resp = MagicMock()
    resp.status_code = status_code
    resp.text = text
    return resp


STAGING = "app-a/var/tmp/publish"


class FakeSftpClient:
    """Nachgestellter SFTP-Client: hält Zielpfade der Uploads fest."""

    def __init__(self):
        self.files = {}
        self.dirs = []

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False

    def mkdir_p(self, path):
        self.dirs.append(path)
        return True

    def ensure_dir(self, path):
        self.dirs.append(path)

    def put_file(self, local_path, remote_path):
        self.files[remote_path] = Path(local_path).read_bytes()


class UploadAndDispatchTest(unittest.TestCase):
    def in_tmp_project(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        cwd = os.getcwd()
        self.addCleanup(os.chdir, cwd)
        os.chdir(base.name)
        return Path(base.name)

    def write(self, root, rel, content=b"x"):
        path = root / rel
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(content)

    def upload(self, public_targets, client=None):
        client = client or FakeSftpClient()
        task_dispatch = MagicMock()
        with patch.object(publish, "SftpClient", return_value=client), \
             patch.object(publish, "SlotStore") as MockSlot, \
             patch.object(publish, "TaskDispatch", return_value=task_dispatch):
            MockSlot.return_value.current_slot_map.return_value = _make_slot()
            publish._upload_and_dispatch(
                {}, lambda _: None, public_targets
            )
        return client, task_dispatch

    def test_laedt_html_und_public_ziele_in_staging_hoch(self):
        root = self.in_tmp_project()
        self.write(root, "var/cache/html/home/de/index.html", b"<a/>")
        self.write(root, "public/_astro/app.abc.js", b"js")
        self.write(root, "public/media/bild.png", b"\x89PNG")
        self.write(root, "public/favicon.svg", b"<svg/>")
        self.write(root, "public/nicht-erklaert.html", b"alt")
        self.write(root, "public/index.php", b"<?php")

        client, _ = self.upload(["_astro/", "media/", "favicon.svg"])

        self.assertEqual(
            {
                f"{STAGING}/html/home/de/index.html": b"<a/>",
                f"{STAGING}/public/_astro/app.abc.js": b"js",
                f"{STAGING}/public/media/bild.png": b"\x89PNG",
                f"{STAGING}/public/favicon.svg": b"<svg/>",
            },
            client.files,
        )

    def test_ohne_public_ziele_nur_html(self):
        root = self.in_tmp_project()
        self.write(root, "var/cache/html/index.html", b"<html/>")
        self.write(root, "public/a.css", b"a")

        client, _ = self.upload([])

        self.assertEqual(
            [f"{STAGING}/html/index.html"], list(client.files)
        )

    def test_fehlendes_public_ziel_bricht_vor_upload_ab(self):
        root = self.in_tmp_project()
        self.write(root, "var/cache/html/index.html", b"<html/>")
        client = FakeSftpClient()

        with self.assertRaisesRegex(RuntimeError, "public/_astro"):
            self.upload(["_astro/"], client)
        self.assertEqual({}, client.files)

    def test_reicht_publish_task_ein(self):
        root = self.in_tmp_project()
        self.write(root, "var/cache/html/index.html", b"<html/>")

        _, task_dispatch = self.upload([])

        submitted = task_dispatch.submit.call_args.args[0]
        self.assertEqual(submitted.type, "publish")
        self.assertIn("publish", TASK_SCHEMAS)

    def test_wirft_fehler_wenn_kein_aktiver_slot(self):
        with patch.object(publish, "SftpClient", return_value=_make_sftp_ctx()), \
             patch.object(publish, "SlotStore") as MockSlot:
            MockSlot.return_value.current_slot_map.return_value = None
            with self.assertRaises(RuntimeError):
                publish._upload_and_dispatch({}, lambda m: None)


class SmokeCheckTest(unittest.TestCase):
    def test_ueberspringt_wenn_url_fehlt(self):
        logs = []
        with patch.object(publish.requests, "get") as mock_get:
            publish._smoke_check({}, {}, logs.append)
        mock_get.assert_not_called()
        self.assertEqual(len(logs), 1)
        self.assertIn("APP_ROOT_URL nicht konfiguriert", logs[0])
        self.assertIn("Warnung", logs[0])

    def test_ueberspringt_wenn_url_leer(self):
        with patch.object(publish.requests, "get") as mock_get:
            publish._smoke_check({"APP_ROOT_URL": ""}, {}, lambda m: None)
        mock_get.assert_not_called()

    def test_besteht_bei_gueltigem_inhalt(self):
        with patch.object(publish.requests, "get", return_value=_ok_response()) as mock_get:
            publish._smoke_check(
                {"APP_ROOT_URL": "http://example.com"},
                {"CONTENT_LANGS": "es,de"},
                lambda m: None,
            )
        self.assertEqual(
            mock_get.call_args.kwargs["headers"],
            {"Accept-Language": "es"},
        )

    def test_wirft_fehler_wenn_content_langs_fehlt(self):
        with self.assertRaises(KeyError):
            publish._smoke_check({"APP_ROOT_URL": "http://example.com"}, {}, lambda m: None)

    def test_besteht_bei_kurzer_gueltiger_seite(self):
        text = "<html><head><title>Hallo</title></head></html>"
        self.assertLess(len(text), 500)
        logs = []
        resp = _response(200, text)
        with patch.object(publish.requests, "get", return_value=resp):
            publish._smoke_check(
                {"APP_ROOT_URL": "http://example.com"},
                {"CONTENT_LANGS": "de"},
                logs.append,
            )
        self.assertEqual(logs, ["Smoke bestanden: http://example.com"])

    def _assert_scheitert(self, resp, teil):
        with patch.object(publish.requests, "get", return_value=resp):
            with self.assertRaises(RuntimeError) as ctx:
                publish._smoke_check(
                    {"APP_ROOT_URL": "http://example.com"},
                    {"CONTENT_LANGS": "de"},
                    lambda m: None,
                )
        self.assertIn("http://example.com", str(ctx.exception))
        self.assertIn(teil, str(ctx.exception))

    def test_wirft_fehler_bei_nicht_200(self):
        self._assert_scheitert(
            _response(500, "<html><title>x</title>"), "HTTP 500"
        )
        self._assert_scheitert(_response(503), "HTTP 503")

    def test_wirft_fehler_bei_fehlendem_html_tag(self):
        self._assert_scheitert(
            _response(200, "<title>x</title>" + "x" * 600), "<html"
        )

    def test_wirft_fehler_bei_leerem_title(self):
        text = "<html><head><title> </title></head></html>"
        self._assert_scheitert(_response(200, text), "<title>")

    def test_wirft_fehler_bei_fehlendem_title(self):
        self._assert_scheitert(
            _response(200, "<html><body>x</body></html>"), "<title>"
        )


def npm_args(script):
    return ["npm", "--prefix", str(package_root()), "run", script]


class QualityCheckTest(unittest.TestCase):
    def test_html_qa_prueft_lokalen_cache(self):
        with patch.object(publish.subprocess, "run") as mock_run:
            publish._html_quality_check(lambda m: None)
        mock_run.assert_called_once()
        args, kwargs = mock_run.call_args
        self.assertEqual(args[0], npm_args("qa:html"))
        self.assertTrue(kwargs["check"])
        self.assertEqual(
            kwargs["env"]["APP_PROJECT_ROOT"], str(project_root())
        )

    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.base = Path(base.name).resolve()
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

    def run_a11y(self, cfg, smoke_cfg, config=None):
        """_accessibility_check mit echtem site-paths.py.

        npm ist gemockt.
        """
        real_run = subprocess.run
        npm_calls = self.npm_calls = []

        def fake_run(args, **kwargs):
            if args[0] == "npm":
                npm_calls.append((args, kwargs))
                return MagicMock(returncode=0)
            return real_run(args, **kwargs)

        config = self.config if config is None else config
        with patch.object(
            publish.subprocess, "run", side_effect=fake_run
        ), patch.object(publish, "_BUILD_CONFIG_PATH", config):
            publish._accessibility_check(cfg, smoke_cfg, lambda _: None)
        return npm_calls

    def test_a11y_ueberspringt_wenn_url_fehlt(self):
        with patch.object(publish.subprocess, "run") as mock_run:
            publish._accessibility_check({}, {}, lambda m: None)
        mock_run.assert_not_called()

    def test_a11y_prueft_veroeffentlichte_web_ansicht(self):
        npm_calls = self.run_a11y(
            {"APP_ROOT_URL": "http://example.com/"},
            {"CONTENT_LANGS": "de,es"},
        )
        args, kwargs = npm_calls[-1]
        self.assertEqual(args, npm_args("qa:a11y"))
        self.assertTrue(kwargs["check"])
        self.assertEqual(
            kwargs["env"]["PLAYWRIGHT_BASE_URL"], "http://example.com"
        )
        self.assertEqual(kwargs["env"]["CONTENT_LANGS"], "de,es")

    def test_a11y_setzt_smoke_site_aus_config(self):
        npm_calls = self.run_a11y(
            {"APP_ROOT_URL": "http://example.com/"},
            {"CONTENT_LANGS": "de"},
        )
        args, kwargs = npm_calls[-1]
        self.assertEqual(args, npm_args("qa:a11y"))
        self.assertEqual(
            json.loads(kwargs["env"]["SMOKE_SITE"]),
            {"pages": ["/", "/blog"], "contact": "/kontakt"},
        )

    def test_a11y_nutzt_config_des_builds(self):
        """Ohne Patch: config.json unter dem cwd (Projektwurzel)."""
        self.assertEqual(
            publish._BUILD_CONFIG_PATH, Path("var/config/config.json")
        )
        cwd = os.getcwd()
        self.addCleanup(os.chdir, cwd)
        os.chdir(self.base)
        npm_calls = self.run_a11y(
            {"APP_ROOT_URL": "http://example.com/"},
            {"CONTENT_LANGS": "de"},
            config=publish._BUILD_CONFIG_PATH,
        )
        self.assertEqual(
            json.loads(npm_calls[-1][1]["env"]["SMOKE_SITE"]),
            {"pages": ["/", "/blog"], "contact": "/kontakt"},
        )

    def test_a11y_wirft_ohne_wege_ohne_npm(self):
        with self.assertRaisesRegex(
            RuntimeError, "A11y-QA fehlgeschlagen"
        ):
            self.run_a11y(
                {"APP_ROOT_URL": "http://example.com/"},
                {"CONTENT_LANGS": "de"},
                config=self.base / "fehlt/config.json",
            )
        self.assertEqual(self.npm_calls, [])

    def test_a11y_wirft_bei_site_paths_fehler(self):
        with patch.object(publish.subprocess, "run") as mock_run:
            mock_run.return_value = MagicMock(
                returncode=1, stdout="", stderr="kaputt"
            )
            with self.assertRaisesRegex(RuntimeError, "kaputt"):
                publish._accessibility_check(
                    {"APP_ROOT_URL": "http://example.com/"},
                    {"CONTENT_LANGS": "de"},
                    lambda m: None,
                )
        self.assertEqual(mock_run.call_count, 1)
        self.assertNotEqual(mock_run.call_args.args[0][0], "npm")

    def test_a11y_wirft_fehler_wenn_content_langs_fehlt(self):
        with patch.object(publish.subprocess, "run") as mock_run:
            with self.assertRaises(KeyError):
                publish._accessibility_check(
                    {"APP_ROOT_URL": "http://example.com/"},
                    {},
                    lambda m: None,
                )
        mock_run.assert_not_called()

    def test_nutzt_gemeinsame_funktion_mit_deploy(self):
        self.assertIs(
            publish.site_paths_json, site_paths.site_paths_json
        )


class MainTest(unittest.TestCase):
    def test_ruft_quality_upload_smoke_a11y_in_reihenfolge(self):
        order = []
        with patch.object(publish, "PipelineCfg", side_effect=[MagicMock(), MagicMock()]), \
             patch.object(publish, "Logger", return_value=lambda msg: None), \
             patch.object(publish, "_html_quality_check", side_effect=lambda *a: order.append("html")), \
             patch.object(publish, "_upload_and_dispatch", side_effect=lambda *a: order.append("upload")), \
             patch.object(publish, "_smoke_check", side_effect=lambda *a: order.append("smoke")), \
             patch.object(publish, "_accessibility_check", side_effect=lambda *a: order.append("a11y")):
            publish.main([])
        self.assertEqual(order, ["html", "upload", "smoke", "a11y"])

    def test_reicht_argumente_als_public_ziele_weiter(self):
        upload = MagicMock()
        cfgs = [MagicMock(), MagicMock()]
        targets = ["_astro/", "media/"]
        with patch.object(publish, "PipelineCfg", side_effect=cfgs), \
             patch.object(publish, "Logger", return_value=print), \
             patch.object(publish, "_html_quality_check"), \
             patch.object(publish, "_upload_and_dispatch", upload), \
             patch.object(publish, "_smoke_check"), \
             patch.object(publish, "_accessibility_check"):
            publish.main(targets)
        self.assertEqual(targets, upload.call_args.args[2])


if __name__ == "__main__":
    unittest.main()
