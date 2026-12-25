import errno
import importlib.util
import json
import stat
import subprocess
import sys
import tempfile
import types
import unittest
from pathlib import Path
from unittest.mock import MagicMock, patch

import requests.exceptions

REPO_ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(REPO_ROOT / "src"))

from cli.py.deploy.machine import DeployMachine  # noqa: E402
from cli.py.deploy.slot_store import (  # noqa: E402
    HtaccessSlotFile,
    SlotStore,
)
from cli.py.deploy.slot_switch import (  # noqa: E402
    SlotPublisher,
    SlotSwitchDispatcher,
)
from cli.py.deploy.slots import SlotMap  # noqa: E402
from cli.py.deploy.token_migrator import (  # noqa: E402
    RuntimeTokenMigrator,
)
from cli.py.deploy.sftp_deploy_uploader import SftpDeployUploader  # noqa: E402
from cli.py.util.roots import package_root, project_root  # noqa: E402

class FakeLogger:
    def __call__(self, _): pass
    def error(self, _): pass


CHECKSUM = "abc123def456abcd"
VENDOR_META = f"[vendor]\nchecksum = {CHECKSUM}\n\n"
STATE_FILE = ".htaccess"
ACTIVE_HTACCESS = HtaccessSlotFile.generate("a")
ACTIVE_BOOTSTRAP = (
    "$vendorDir  = dirname(__DIR__, 2) . '/vendor-a';\n"
)
VENDOR_INJECT_LINE = "$vendorDir  = $appSlot . '/vendor';"


def load_sftp_deploy_module():
    sys.modules.setdefault("paramiko", fake_paramiko_module())
    path = REPO_ROOT / "scripts" / "sftp-deploy.py"
    spec = importlib.util.spec_from_file_location(
        "sftp_deploy_script",
        path,
    )
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def fake_paramiko_module():
    return types.SimpleNamespace(
        RejectPolicy=object,
        SSHClient=object,
    )


class FakeClient:
    def __init__(self):
        self.texts = {}
        self.files = []
        self.removed_dirs = []
        self._file_contents = {}
        self._file_exists_set = set()

    def set_file(self, path, content):
        self._file_contents[path] = content
        self._file_exists_set.add(path)

    def read_file(self, path):
        return self._file_contents.get(path, "")

    def put_text(self, path, content):
        self.texts[path] = content
        self._file_contents[path] = content
        self._file_exists_set.add(path)

    def put_file(self, local_path, path):
        self.files.append((str(local_path), path))

    def put_bytes(self, path, data):
        self.texts[path] = data

    def append_line(self, path, line):
        existing = self.texts.get(path, b"")
        if isinstance(existing, bytes):
            existing = existing.decode()
        self.texts[path] = existing + line + "\n"

    def file_exists(self, path):
        return path in self._file_exists_set

    def dir_exists(self, _path):
        return False

    def ensure_dir(self, _path):
        pass

    def remove_dir(self, path):
        self.removed_dirs.append(path)

    def mkdir_p(self, _path):
        return False

    def listdir_attr(self, _path):
        raise OSError(errno.ENOENT, "leer")


class FakeTokenFile:
    def __init__(self, data):
        self._data = data

    def __enter__(self):
        return self

    def __exit__(self, *_):
        return False

    def read(self):
        return self._data


class FakeDispatch:
    submitted = []

    def __init__(self, cfg, logger=None):
        _ = logger
        self.cfg = cfg

    def http_reachable(self):
        return True

    def submit(self, task):
        FakeDispatch.submitted.append(task)


class FakeDispatchUnreachable:
    def __init__(self, cfg, logger=None):
        pass

    def http_reachable(self):
        return False

    def submit(self, _task):
        raise AssertionError(
            "submit darf bei nicht-erreichbar nicht laufen"
        )


class FakeDispatchHttpError:
    def __init__(self, cfg, logger=None):
        pass

    def http_reachable(self):
        return True

    def submit(self, _task):
        raise requests.exceptions.HTTPError(response=None)


def write_staging_bootstrap(staging_dir):
    path = Path(staging_dir) / "public" / "index.php"
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(VENDOR_INJECT_LINE, encoding="utf-8")


def make_uploader(client, staging_dir, run_id="run-1"):
    return SftpDeployUploader(
        client,
        Path(staging_dir),
        run_id,
        lambda: CHECKSUM,
        lambda _: None,
    )


class DispatchSwitchTest(unittest.TestCase):
    ACTIVE = SlotMap.from_labels(app="a", vendor="a")
    TARGET = SlotMap.from_labels(app="b", vendor="a")

    def setUp(self):
        FakeDispatch.submitted = []

    def _dispatcher(self, dispatch_cls, client):
        publisher = SlotPublisher(SlotStore(client), lambda _: None)
        module = load_sftp_deploy_module()
        return SlotSwitchDispatcher(
            {},
            "run-42",
            client,
            lambda _: None,
            dispatch_cls,
            module.Task,
            publisher,
        )

    def test_submits_task_when_system_valid(self):
        client = FakeClient()
        client.set_file("app-a/.deploy-run", "run-prev")
        dispatcher = self._dispatcher(FakeDispatch, client)

        dispatcher.dispatch(self.TARGET, self.ACTIVE)

        self.assertEqual(len(FakeDispatch.submitted), 1)
        task = FakeDispatch.submitted[0]
        self.assertEqual(task.type, "deploy_switch")
        self.assertEqual(task.params["app"], "b")
        self.assertEqual(task.params["vendor"], "a")
        self.assertEqual(task.params["pipeline_run_id"], "run-42")
        self.assertNotIn(STATE_FILE, client.texts)

    def test_falls_back_to_sftp_when_http_unreachable(self):
        client = FakeClient()
        client.set_file("app-a/.deploy-run", "run-prev")
        dispatcher = self._dispatcher(FakeDispatchUnreachable, client)

        dispatcher.dispatch(self.TARGET, self.ACTIVE)

        self.assertIn(STATE_FILE, client.texts)
        self.assertEqual(len(FakeDispatch.submitted), 0)

    def test_raises_on_http_error_from_submit(self):
        client = FakeClient()
        client.set_file("app-a/.deploy-run", "run-prev")
        dispatcher = self._dispatcher(FakeDispatchHttpError, client)

        with self.assertRaises(requests.exceptions.HTTPError):
            dispatcher.dispatch(self.TARGET, self.ACTIVE)


class UploadSentinelTest(unittest.TestCase):
    def test_vendor_sentinel_written_on_success(self):
        client = FakeClient()
        with tempfile.TemporaryDirectory() as tmp:
            vendor_dir = Path(tmp) / "vendor"
            vendor_dir.mkdir()
            make_uploader(client, tmp).upload_vendor_dir("vendor-b")

        self.assertEqual(
            client.texts.get("vendor-b/.meta"),
            VENDOR_META,
        )

    def test_vendor_sentinel_absent_on_failure(self):
        client = FakeClient()
        with tempfile.TemporaryDirectory() as tmp:
            vendor_dir = Path(tmp) / "vendor"
            vendor_dir.mkdir()
            (vendor_dir / "autoload.php").write_text("<?php")
            uploader = make_uploader(client, tmp)
            with patch.object(
                uploader._tree,
                "upload_file",
                side_effect=OSError("fail"),
            ), self.assertRaises(OSError):
                uploader.upload_vendor_dir("vendor-b")

        self.assertNotIn("vendor-b/.meta", client.texts)

    def test_app_sentinel_written_on_success(self):
        client = FakeClient()
        with tempfile.TemporaryDirectory() as tmp:
            write_staging_bootstrap(tmp)
            make_uploader(client, tmp).upload_app_tree(
                "app-b",
                "vendor-a",
            )

        self.assertEqual(client.texts.get("app-b/.deploy-run"), "run-1")

    def test_app_sentinel_absent_on_failure(self):
        client = FakeClient()
        with tempfile.TemporaryDirectory() as tmp:
            write_staging_bootstrap(tmp)
            (Path(tmp) / "index.php").write_text("<?php")
            uploader = make_uploader(client, tmp)
            with patch.object(
                uploader._tree,
                "upload_file",
                side_effect=OSError("fail"),
            ), self.assertRaises(OSError):
                uploader.upload_app_tree("app-b", "vendor-a")

        self.assertNotIn("app-b/.deploy-run", client.texts)


class PrepareSlotTest(unittest.TestCase):
    def test_app_slot_removed_before_upload(self):
        client = FakeClient()
        with tempfile.TemporaryDirectory() as tmp:
            make_uploader(client, tmp).prepare_app_slot("app-b")

        self.assertIn("app-b", client.removed_dirs)

    def test_vendor_slot_removed_before_upload(self):
        client = FakeClient()
        with tempfile.TemporaryDirectory() as tmp:
            vendor_dir = Path(tmp) / "vendor"
            vendor_dir.mkdir()
            make_uploader(client, tmp).upload_vendor_dir("vendor-b")

        self.assertIn("vendor-b", client.removed_dirs)


class SftpDeployScenarioTest(unittest.TestCase):
    def setUp(self):
        FakeDispatch.submitted = []

    def _make_deploy(self, module, active=False):
        deploy = module.SftpDeploy({}, {"CONTENT_LANGS": "de"}, "run-1", logger=FakeLogger())
        client = FakeClient()
        if active:
            client.set_file(".htaccess", ACTIVE_HTACCESS)
            client.set_file(
                "app-a/public/index.php",
                ACTIVE_BOOTSTRAP,
            )
            client.set_file("vendor-a/.meta", VENDOR_META)
            client.set_file("app-a/.deploy-run", "run-prev")
        deploy.client = client
        return deploy, client

    def test_deploy_fresh_writes_slots_and_uploads_vendor(self):
        module = load_sftp_deploy_module()
        deploy, client = self._make_deploy(module)
        uploader = MagicMock()
        deploy._tree_uploader = lambda: uploader

        with patch.object(
            module,
            "vendor_checksum",
            return_value=CHECKSUM,
        ):
            deploy.deploy()

        self.assertIn(STATE_FILE, client.texts)
        uploader.upload_vendor_dir.assert_called_once_with("vendor-a")

    def test_deploy_swap_dispatches_task_without_writing_slots(self):
        module = load_sftp_deploy_module()
        deploy, client = self._make_deploy(module, active=True)
        uploader = MagicMock()
        deploy._tree_uploader = lambda: uploader
        with (
            patch.object(module, "TaskDispatch", FakeDispatch),
            patch.object(
                module,
                "vendor_checksum",
                return_value=CHECKSUM,
            ),
        ):
            deploy.deploy()

        self.assertNotIn(STATE_FILE, client.texts)
        self.assertEqual(len(FakeDispatch.submitted), 1)
        uploader.upload_vendor_dir.assert_not_called()

    def test_deploy_swap_unreachable_app_writes_slots_directly(self):
        module = load_sftp_deploy_module()
        deploy, client = self._make_deploy(module, active=True)
        deploy._tree_uploader = lambda: MagicMock()
        with (
            patch.object(
                module,
                "TaskDispatch",
                FakeDispatchUnreachable,
            ),
            patch.object(
                module,
                "vendor_checksum",
                return_value=CHECKSUM,
            ),
        ):
            deploy.deploy()

        self.assertIn(STATE_FILE, client.texts)


SMOKE_SITE_YAML = """\
pages:
  - path: /
  - path: /leistungen
  - path: /eintrag/{slug}
modules:
  - module: contact
    path: /kontakt
"""


class SmokeCheckTest(unittest.TestCase):
    def setUp(self):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        self.base = Path(base.name).resolve()
        template = self.base / "vorlage"
        (template / "build").mkdir(parents=True)
        (template / "build/site.yaml").write_text(
            SMOKE_SITE_YAML, encoding="utf-8"
        )
        self.config = self.base / "deploy/var/config/config.json"
        self.config.parent.mkdir(parents=True)
        self.config.write_text(
            json.dumps({"values": {"TEMPLATE_PATH": str(template)}}),
            encoding="utf-8",
        )
        self.module = load_sftp_deploy_module()

    def run_smoke(self, cfg, smoke_cfg, npm_returncode=0, config=None):
        """smoke_check mit echtem site-paths.py und gemocktem npm."""
        real_run = subprocess.run
        npm_calls = self.npm_calls = []

        def fake_run(args, **kwargs):
            if args[0] == "npm":
                npm_calls.append((args, kwargs))
                return MagicMock(returncode=npm_returncode)
            return real_run(args, **kwargs)

        with patch.object(
            self.module.subprocess, "run", side_effect=fake_run
        ):
            self.module.smoke_check(
                cfg,
                smoke_cfg,
                FakeLogger(),
                self.config if config is None else config,
            )
        return npm_calls

    def test_ueberspringt_wenn_url_fehlt(self):
        messages = []
        with patch.object(self.module.subprocess, "run") as mock_run:
            self.module.smoke_check(
                {}, {}, messages.append, self.config
            )
        mock_run.assert_not_called()
        self.assertTrue(
            any("Smoke übersprungen" in m for m in messages), messages
        )

    def test_setzt_content_langs_explizit(self):
        npm_calls = self.run_smoke(
            {"APP_ROOT_URL": "http://example.com/"},
            {"CONTENT_LANGS": "de,es"},
        )

        self.assertEqual(len(npm_calls), 1)
        args, kwargs = npm_calls[0]
        self.assertEqual(
            args,
            ["npm", "--prefix", str(package_root()), "run", "qa:smoke"],
        )
        env = kwargs["env"]
        self.assertEqual(env["APP_PROJECT_ROOT"], str(project_root()))
        self.assertEqual(
            env["PLAYWRIGHT_BASE_URL"], "http://example.com"
        )
        self.assertEqual(env["CONTENT_LANGS"], "de,es")
        self.assertEqual(
            json.loads(env["SMOKE_SITE"]),
            {"pages": ["/", "/leistungen"], "contact": "/kontakt"},
        )

    def test_nutzt_config_des_artefakts(self):
        deploy = self.module.SftpDeploy(
            {"APP_ROOT_URL": "http://example.com"},
            {"CONTENT_LANGS": "de"},
            "run-1",
            logger=FakeLogger(),
        )
        deploy.client = FakeClient()
        deploy._history = MagicMock()
        with patch.object(self.module, "smoke_check") as mock_smoke, \
                patch.object(self.module, "SftpDeployOps") as mock_ops:
            deploy._build_ops()
            mock_ops.call_args.kwargs["smoke_check"]({"x": 1}, print)

        args = mock_smoke.call_args.args
        self.assertEqual(
            args[3], Path("var/deploy/var/config/config.json")
        )

    def test_wirft_ohne_wege_ohne_npm(self):
        with self.assertRaisesRegex(
            RuntimeError, "Konfiguration fehlt"
        ):
            self.run_smoke(
                {"APP_ROOT_URL": "http://example.com/"},
                {"CONTENT_LANGS": "de"},
                config=self.base / "fehlt/config.json",
            )
        self.assertEqual(self.npm_calls, [])
        with patch.object(self.module.subprocess, "run") as mock_run:
            mock_run.return_value = MagicMock(
                returncode=1, stdout="", stderr="kaputt"
            )
            with self.assertRaisesRegex(RuntimeError, "kaputt"):
                self.module.smoke_check(
                    {"APP_ROOT_URL": "http://example.com/"},
                    {"CONTENT_LANGS": "de"},
                    FakeLogger(),
                    self.config,
                )
        self.assertEqual(mock_run.call_count, 1)
        self.assertNotEqual(mock_run.call_args.args[0][0], "npm")

    def test_teilt_wege_funktion_mit_publish(self):
        from cli.py.deploy import site_paths

        self.assertIs(
            self.module.site_paths_json, site_paths.site_paths_json
        )

    def test_wirft_fehler_wenn_content_langs_fehlt(self):
        with patch.object(self.module.subprocess, "run") as mock_run:
            with self.assertRaises(KeyError):
                self.module.smoke_check(
                    {"APP_ROOT_URL": "http://example.com/"},
                    {},
                    FakeLogger(),
                    self.config,
                )
        mock_run.assert_not_called()


def machine_fake_ops():
    path = Path(__file__).with_name("test_deploy_machine.py")
    spec = importlib.util.spec_from_file_location("machine_fakes", path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module.FakeOps()


class FileClient:
    """Kleiner Datei-Client über einem Dict.

    Pfad -> bytes oder "link"; Ordner stehen in dirs.
    """

    def __init__(self, files, dirs=(), fail=None):
        self.files = dict(files)
        self.dirs = set(dirs)
        self.fail = fail or {}
        self.written = {}
        self.ensured = []

    def _fail(self, op, path):
        exc = self.fail.get((op, path))
        if exc is not None:
            raise exc

    def listdir_attr(self, path):
        self._fail("list", path)
        if path not in self.dirs:
            raise OSError(errno.ENOENT, "No such file")
        names = {}
        for name, value in self.files.items():
            parent, _, leaf = name.rpartition("/")
            if parent == path:
                names[leaf] = (
                    stat.S_IFLNK if value == "link" else stat.S_IFREG
                )
        for name in self.dirs:
            parent, _, leaf = name.rpartition("/")
            if parent == path:
                names[leaf] = stat.S_IFDIR
        result = []
        for leaf, mode in names.items():
            entry = MagicMock()
            entry.filename = leaf
            entry.st_mode = mode
            result.append(entry)
        return result

    def open(self, path, _mode="r"):
        self._fail("open", path)
        if path not in self.files:
            raise OSError(errno.ENOENT, "No such file")
        return FakeTokenFile(self.files[path])

    def ensure_dir(self, path):
        self.ensured.append(path)

    def put_bytes(self, path, data):
        self._fail("put", path)
        self.written[path] = data


class TokenMigrationTest(unittest.TestCase):
    def migrate(self, client):
        logs = []
        RuntimeTokenMigrator(client, logs.append).migrate("a", "b")
        return logs

    def test_copies_state_subfolders_nested(self):
        client = FileClient(
            {
                "a/var/state/tokens/demo.json": b"t",
                "a/var/state/angebote/kundin.angenommen": b"x",
                "a/var/state/angebote/2026/q1.angenommen": b"y",
            },
            dirs={
                "a/var/state",
                "a/var/state/tokens",
                "a/var/state/angebote",
                "a/var/state/angebote/2026",
            },
        )
        logs = self.migrate(client)
        self.assertEqual(
            client.written,
            {
                "b/var/state/tokens/demo.json": b"t",
                "b/var/state/angebote/kundin.angenommen": b"x",
                "b/var/state/angebote/2026/q1.angenommen": b"y",
            },
        )
        self.assertIn("b/var/state/angebote/2026", client.ensured)
        self.assertIn("Zustand migriert: tokens: 1 Dateien", logs)
        self.assertIn("Zustand migriert: angebote: 2 Dateien", logs)

    def test_skips_locks_links_tmp_top_files(self):
        client = FileClient(
            {
                "a/var/state/ip_salt.state.json": b"s",
                "a/var/state/locks/x.lock": b"l",
                "a/var/state/m/ok": b"1",
                "a/var/state/m/link": "link",
                "a/var/state/m/f.tmp": b"2",
                "a/var/state/m/f.tmp.123": b"3",
            },
            dirs={"a/var/state", "a/var/state/locks", "a/var/state/m"},
        )
        self.migrate(client)
        self.assertEqual(client.written, {"b/var/state/m/ok": b"1"})

    def test_empty_subfolder_is_no_error(self):
        dirs = {"a/var/state", "a/var/state/leer"}
        client = FileClient({}, dirs=dirs)
        logs = self.migrate(client)
        self.assertEqual(client.written, {})
        self.assertEqual(logs, ["Zustand migriert: leer: 0 Dateien"])

    def test_skips_link_directly_under_state(self):
        client = FileClient(
            {"a/var/state/link": "link"}, dirs={"a/var/state"}
        )
        logs = self.migrate(client)
        self.assertEqual(client.written, {})
        self.assertEqual(logs, [])

    def test_enoent_on_write_aborts(self):
        client = FileClient(
            {"a/var/state/m/f": b"1"},
            {"a/var/state", "a/var/state/m"},
            fail={
                ("put", "b/var/state/m/f"): OSError(errno.ENOENT, "weg")
            },
        )
        with self.assertRaises(OSError):
            self.migrate(client)

    def test_skips_missing_state_directory(self):
        client = MagicMock()
        client.listdir_attr.side_effect = OSError(
            errno.ENOENT, "No such directory"
        )

        RuntimeTokenMigrator(client, lambda _: None).migrate(
            "app-a",
            "app-b",
        )

        client.put_bytes.assert_not_called()

    def test_vanished_file_is_skipped(self):
        client = FileClient(
            {"a/var/state/m/gone": b"1", "a/var/state/m/ok": b"2"},
            dirs={"a/var/state", "a/var/state/m"},
            fail={
                ("open", "a/var/state/m/gone"): OSError(
                    errno.ENOENT, "weg"
                )
            },
        )
        self.migrate(client)
        self.assertEqual(client.written, {"b/var/state/m/ok": b"2"})

    def test_other_errors_abort(self):
        files = {"a/var/state/m/f": b"1"}
        dirs = {"a/var/state", "a/var/state/m"}
        cases = [
            ("list", "a/var/state"),
            ("list", "a/var/state/m"),
            ("open", "a/var/state/m/f"),
            ("put", "b/var/state/m/f"),
        ]
        for op, path in cases:
            with self.subTest(op=op, path=path):
                client = FileClient(
                    files,
                    dirs,
                    fail={(op, path): OSError(errno.EACCES, "denied")},
                )
                with self.assertRaises(OSError):
                    self.migrate(client)

    def test_error_aborts_deploy_before_switch(self):
        client = FileClient(
            {},
            {"a/var/state"},
            fail={("list", "a/var/state"): OSError(errno.EIO, "io")},
        )
        migrator = RuntimeTokenMigrator(client, lambda _: None)
        ops = machine_fake_ops()
        ops.migrate_tokens = lambda _plan: migrator.migrate("a", "b")
        machine = DeployMachine(ops)
        machine.run()
        self.assertEqual(
            machine.current_state, DeployMachine.deploy_failed
        )
        self.assertNotIn("switch_swap", ops.called)
        self.assertNotIn("switch_fresh", ops.called)


if __name__ == "__main__":
    unittest.main()
