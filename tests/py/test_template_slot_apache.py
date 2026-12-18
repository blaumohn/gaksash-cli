"""Gepackter App-Slot mit abweichender Vorlagenwurzel unter echtem Apache.

Baut die echte Karriere-Vorlage aus einer abweichenden TEMPLATE_PATH-Wurzel,
packt den Slot mit prepare_deploy_dir/verify_artifact aus
scripts/pipeline_lib.sh und startet Apache (mod_php, .htaccess aktiv):
ein VHost mit public/ als DocumentRoot für die Site, ein zweiter mit dem
App-Slot als DocumentRoot, damit die Sperrdatei der Vorlage selbst greift.
"""

import json
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import unittest
import urllib.error
import urllib.request
from pathlib import Path
from unittest.mock import MagicMock

import pytest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "src"))

from cli.py.deploy.sftp_deploy_uploader import (  # noqa: E402
    SftpDeployUploader,
)
from tests.py.ports import free_port  # noqa: E402
from tests.py.template_app import write_offline_composer  # noqa: E402

# Alle Tests des Moduls laufen in der CI im Dienst apache-test.
pytestmark = pytest.mark.apache

APACHE = Path("/usr/sbin/apache2")
MODULES = Path("/usr/lib/apache2/modules")
TEMPLATE = "vorlagen/zweite-wurzel"
PROBE = "probe-84448.txt"
PROBE_BYTES = b"Gegenprobe 84448: nicht gesperrt\n"
APP_COPY = [
    "src", "bin", "scripts", "public",
]
# Testvorlage und Testinstanz des Gerüsts.
TEST_TEMPLATE = ROOT / "tests" / "vorlage"
INSTANCE = ROOT / "tests" / "instanz"


def fetch(url):
    try:
        with urllib.request.urlopen(url, timeout=10) as response:
            return response.status, response.read()
    except urllib.error.HTTPError as error:
        return error.code, error.read()


def copy_app(app):
    """Gerüst ohne Vorlage in einen neuen App-Root, vendor verlinkt."""
    app.mkdir()
    for name in APP_COPY:
        source = ROOT / name
        target = app / name
        if source.is_dir():
            # css/js nur in public/ auslassen (Build-Ausgabe).
            skipped = ("css", "js") if name == "public" else ()
            shutil.copytree(
                source, target, symlinks=True,
                ignore=shutil.ignore_patterns("__pycache__", *skipped),
            )
        else:
            shutil.copy2(source, target)
    (app / "vendor").symlink_to(ROOT / "vendor")
    write_offline_composer(app)
    # Pipeline-Dateien der Testinstanz (TEMPLATE_PATH dort: vorlage).
    (app / "pipeline-config").mkdir()
    for pipeline in ("dev", "preview", "prod"):
        shutil.copy2(INSTANCE / f"{pipeline}.yaml", app / "pipeline-config")


def run(cmd, cwd):
    result = subprocess.run(
        cmd, cwd=cwd, capture_output=True, text=True, check=False
    )
    if result.returncode != 0:
        raise AssertionError(
            f"{cmd} scheiterte ({result.returncode}):\n"
            f"{result.stdout}\n{result.stderr}"
        )
    return result.stdout


class PackedSlotApacheTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if not APACHE.is_file():
            raise AssertionError(f"Apache fehlt: {APACHE}")
        cls.tmp = Path(tempfile.mkdtemp(prefix="slot-84442-"))
        cls.app = cls.tmp / "app"
        cls.slot = cls.tmp / "deploy" / "app-a"
        cls._prepare_app()
        cls._build_and_pack()
        cls._start_apache()

    @classmethod
    def tearDownClass(cls):
        pid = cls.tmp / "httpd.pid"
        if pid.is_file():
            subprocess.run(
                [str(APACHE), "-f", str(cls.tmp / "httpd.conf"), "-k",
                 "stop"],
                check=False,
                capture_output=True,
            )
            for _ in range(50):
                if not pid.exists():
                    break
                time.sleep(0.1)
        shutil.rmtree(cls.tmp, ignore_errors=True)

    @classmethod
    def _prepare_app(cls):
        copy_app(cls.app)
        shutil.copytree(TEST_TEMPLATE, cls.app / TEMPLATE)
        shutil.copytree(INSTANCE / "inhalt", cls.app / "inhalt")
        for sub in ["cache/html", "cache/templates", "config", "log"]:
            (cls.app / "var" / sub).mkdir(parents=True, exist_ok=True)

    @classmethod
    def _build_and_pack(cls):
        overrides = json.dumps({
            "TEMPLATE_PATH": TEMPLATE,
            "CONTENT_PATH": "inhalt",
        })
        run(["php", "bin/cli", "build", "dev", "site",
             "--overrides", overrides], cls.app)
        script = (
            'set -e; . scripts/pipeline_lib.sh; '
            'prepare_deploy_dir "$1"; verify_artifact "$1"'
        )
        run(["bash", "-c", script, "_", str(cls.slot)], cls.app)
        for sub in ["state/locks", "state/tokens", "tmp/captcha",
                    "tmp/ratelimit", "log"]:
            (cls.slot / "var" / sub).mkdir(parents=True, exist_ok=True)
        (cls.tmp / "deploy" / "log").mkdir(exist_ok=True)
        probe = cls.slot / Path(TEMPLATE).parent / PROBE
        probe.write_bytes(PROBE_BYTES)

    @classmethod
    def _start_apache(cls):
        cls.site_port = free_port()
        cls.slot_port = free_port()
        modules = {
            "mpm_prefork_module": "mod_mpm_prefork.so",
            "authz_core_module": "mod_authz_core.so",
            "dir_module": "mod_dir.so",
            "mime_module": "mod_mime.so",
            "rewrite_module": "mod_rewrite.so",
            "php_module": "libphp8.2.so",
        }
        loads = "\n".join(
            f"LoadModule {name} {MODULES / so}"
            for name, so in modules.items()
        )
        conf = f"""ServerRoot "{cls.tmp}"
ServerName 127.0.0.1
Listen 127.0.0.1:{cls.site_port}
Listen 127.0.0.1:{cls.slot_port}
{loads}
PidFile "{cls.tmp}/httpd.pid"
ErrorLog "{cls.tmp}/error.log"
TypesConfig /etc/mime.types
DirectoryIndex index.php
<FilesMatch "\\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
<Directory />
    AllowOverride All
    Require all granted
</Directory>
<VirtualHost 127.0.0.1:{cls.site_port}>
    DocumentRoot "{cls.slot}/public"
</VirtualHost>
<VirtualHost 127.0.0.1:{cls.slot_port}>
    DocumentRoot "{cls.slot}"
</VirtualHost>
"""
        (cls.tmp / "httpd.conf").write_text(conf, encoding="utf-8")
        run([str(APACHE), "-f", str(cls.tmp / "httpd.conf"), "-k", "start"],
            cls.tmp)
        for _ in range(100):
            try:
                with socket.create_connection(
                    ("127.0.0.1", cls.site_port), timeout=0.2
                ):
                    return
            except OSError:
                time.sleep(0.1)
        raise AssertionError("Apache startet nicht")

    def _site(self, path):
        return fetch(f"http://127.0.0.1:{self.site_port}{path}")

    def _slot(self, path):
        return fetch(f"http://127.0.0.1:{self.slot_port}{path}")

    def test_artifact_contains_template_sources_and_lock(self):
        lock = self.slot / TEMPLATE / ".htaccess"
        self.assertEqual("Require all denied", lock.read_text().strip())
        self.assertTrue((self.slot / TEMPLATE / "build/site.yaml").is_file())
        self.assertTrue(
            (self.slot / TEMPLATE / "templates/base.html.twig").is_file()
        )
        # Die Quellwurzel der Vorlage (tests/vorlage) und die Vorlage
        # der Pipeline-Datei (vorlage) kommen nicht mit.
        self.assertFalse(
            (self.slot / TEST_TEMPLATE.relative_to(ROOT)).exists()
        )
        self.assertFalse((self.slot / "vorlage").exists())
        self.assertTrue((self.slot / TEMPLATE / "templates").is_dir())
        self.assertTrue((self.slot / "var/cache/templates").is_dir())

    def test_artifact_contains_contact_module_files(self):
        for rel in ["build/contact-form.yaml", "contact/contact.yaml"]:
            with self.subTest(rel=rel):
                packed = self.slot / TEMPLATE / rel
                self.assertTrue(packed.is_file())
                source = self.app / TEMPLATE / rel
                self.assertEqual(
                    source.read_bytes(), packed.read_bytes()
                )

    def test_contact_form_is_served_from_packed_slot(self):
        status, body = self._site("/kontakt?lang=en")
        self.assertEqual(200, status, body[-2000:])
        self.assertIn(b"<title>Contact</title>", body)

    def test_site_route_is_served_from_packed_slot(self):
        status, body = self._site("/?lang=de")
        self.assertEqual(200, status, body[-2000:])
        expected = (self.app / "var/cache/html/start/de/index.html")
        self.assertEqual(expected.read_bytes(), body)

    def test_static_file_from_template_list_is_served(self):
        status, body = self._site("/robots.txt")
        self.assertEqual(200, status)
        source = self.app / TEMPLATE / "build/assets/static/robots.txt"
        self.assertEqual(source.read_bytes(), body)

    def test_template_files_are_denied_in_slot(self):
        for rel in ["build/site.yaml", "templates/base.html.twig",
                    "build/contact-form.yaml", "contact/contact.yaml"]:
            with self.subTest(rel=rel):
                self.assertTrue((self.slot / TEMPLATE / rel).is_file())
                status, _body = self._slot(f"/{TEMPLATE}/{rel}")
                self.assertEqual(403, status)

    def test_unlocked_template_parent_is_served(self):
        parent = Path(TEMPLATE).parent
        self.assertFalse((self.slot / parent / ".htaccess").exists())
        status, body = self._slot(f"/{parent}/{PROBE}")
        self.assertEqual(200, status, body[-2000:])
        self.assertEqual(PROBE_BYTES, body)


class PackedSlotWithoutTwigTest(unittest.TestCase):
    """Slot einer Vorlage ohne templates/, die views erklärt.

    Die Vorlagenwurzel entsteht aus
    tests/php/Feature/fixtures/runtime-html/:
    Site-Definition mit views, Build-Plan mit dem Befehl
    write-runtime-html.php, Formularschema und Meldungen der Testvorlage.
    """

    TEMPLATE = "vorlagen/ohne-twig"
    FIXTURES = "tests/php/Feature/fixtures"

    @classmethod
    def setUpClass(cls):
        cls.tmp = Path(tempfile.mkdtemp(prefix="slot-84423-"))
        cls.app = cls.tmp / "app"
        cls.slot = cls.tmp / "deploy" / "app-a"
        copy_app(cls.app)
        cls._create_template()
        for sub in ["cache/html", "config", "log"]:
            (cls.app / "var" / sub).mkdir(parents=True, exist_ok=True)
        overrides = json.dumps({
            "TEMPLATE_PATH": cls.TEMPLATE,
            "CONTENT_PATH": f"{cls.TEMPLATE}/inhalt",
            # Sprachen der Fixture runtime-html.
            "CONTENT_LANGS": "de,es",
        })
        run(["php", "bin/cli", "build", "dev", "site",
             "--overrides", overrides], cls.app)
        script = (
            'set -e; . scripts/pipeline_lib.sh; '
            'prepare_deploy_dir "$1"; verify_artifact "$1"'
        )
        run(["bash", "-c", script, "_", str(cls.slot)], cls.app)

    @classmethod
    def tearDownClass(cls):
        shutil.rmtree(cls.tmp, ignore_errors=True)

    @classmethod
    def _create_template(cls):
        for name in ["runtime-html", "contact-html"]:
            shutil.copytree(
                ROOT / cls.FIXTURES / name,
                cls.app / cls.FIXTURES / name,
            )
        root = cls.app / cls.TEMPLATE
        for rel in ["build/contact-form.yaml", "contact/contact.yaml"]:
            (root / rel).parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(TEST_TEMPLATE / rel, root / rel)
        (root / "inhalt").mkdir()
        runtime = f"{cls.FIXTURES}/runtime-html"
        site = {
            "pages": [
                {"path": "/", "artifact": "home/{lang}/index.html"},
            ],
            "modules": [{
                "module": "contact",
                "path": "/kontakt",
                "view": "html",
                "form": "contact/{lang}/form.html",
                "sent": "contact/{lang}/sent.html",
            }],
            "views": {
                "lang_select": "lang-select.html",
                "error": "error/{lang}.html",
            },
        }
        plan = {"builders": [{"command": {
            "argv": [
                shutil.which("php") or "php",
                f"{runtime}/write-runtime-html.php",
                runtime,
                f"{cls.FIXTURES}/contact-html",
            ],
            "outputs": [
                "lang-select.html",
                "error/{lang}.html",
                "home/{lang}/index.html",
                "contact/{lang}/form.html",
                "contact/{lang}/sent.html",
            ],
        }}]}
        # JSON ist gültiges YAML.
        (root / "build/site.yaml").write_text(
            json.dumps(site, indent=2), encoding="utf-8"
        )
        (root / "build/build-plan.yaml").write_text(
            json.dumps(plan, indent=2), encoding="utf-8"
        )

    def test_template_has_no_twig_sources(self):
        template = self.app / self.TEMPLATE
        self.assertFalse((template / "templates").exists())

    def test_slot_lacks_templates_and_twig_cache(self):
        template = self.slot / self.TEMPLATE
        self.assertFalse((template / "templates").exists())
        self.assertFalse((self.slot / "var/cache/templates").exists())

    def test_slot_contains_site_definition_and_runtime_pages(self):
        packed = self.slot / self.TEMPLATE / "build/site.yaml"
        self.assertTrue(packed.is_file())
        self.assertEqual(
            (self.app / self.TEMPLATE / "build/site.yaml").read_bytes(),
            packed.read_bytes(),
        )
        pages = ["lang-select.html", "error/de.html", "error/es.html"]
        for rel in pages:
            with self.subTest(rel=rel):
                self.assertTrue(
                    (self.slot / "var/cache/html" / rel).is_file()
                )


class SlotUploaderTemplateLockTest(unittest.TestCase):
    def test_uploads_template_lock_with_staging_tree(self):
        with tempfile.TemporaryDirectory() as staging:
            staging_dir = Path(staging)
            index = staging_dir / "public" / "index.php"
            index.parent.mkdir(parents=True)
            index.write_text(
                "$vendorDir  = $appSlot . '/vendor';\n", encoding="utf-8"
            )
            lock = staging_dir / TEMPLATE / ".htaccess"
            lock.parent.mkdir(parents=True)
            lock.write_text("Require all denied\n", encoding="utf-8")
            client = MagicMock()
            client.mkdir_p.return_value = True
            uploader = SftpDeployUploader(
                client, staging_dir, "run-1", lambda: "x", lambda _: None
            )

            uploader.upload_app_tree("app-b", "vendor-a")

            remote = [call.args[1] for call in client.put_file.call_args_list]
            self.assertIn(f"app-b/{TEMPLATE}/.htaccess", remote)


if __name__ == "__main__":
    unittest.main()
