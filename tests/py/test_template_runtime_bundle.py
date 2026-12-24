"""Deploy-Bündel der Testvorlage mit Laufzeit-PHP (runtime_php).

Baut tests/vorlage mit den Werten aus tests/instanz in einem eigenen
App-Root, packt den Slot mit prepare_deploy_dir/verify_artifact aus
scripts/pipeline_lib.sh und startet ihn mit dem PHP-Server: Das Bündel
trägt autoload.php und php/Runtime der Vorlage, aber keinen
Build-Renderer, und beantwortet den Weg des Moduls. Sein vendor gleicht
dem aus composer install --no-dev.
"""

import filecmp
import json
import os
import shutil
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

from tests.py.template_app import write_offline_composer, write_public

ROOT = Path(__file__).resolve().parents[2]
TEMPLATE = "vorlage"
APP_COPY = [
    "src", "bin", "scripts",
    "postcss.config.cjs",
]
SLOT_VAR = [
    "state/locks", "state/tokens", "tmp/captcha", "tmp/ratelimit",
    "log", "tasks/results",
]


def run(cmd, cwd, env=None):
    result = subprocess.run(
        cmd, cwd=cwd, env=env, capture_output=True, text=True,
        check=False,
    )
    if result.returncode != 0:
        raise AssertionError(
            f"{cmd} scheiterte ({result.returncode}):\n"
            f"{result.stdout}\n{result.stderr}"
        )
    return result


def copy_app(app):
    """Gerüst samt Testvorlage und Testinstanz.

    vendor und node_modules sind verlinkt.
    """
    app.mkdir()
    for name in APP_COPY:
        source = ROOT / name
        if source.is_dir():
            shutil.copytree(
                source, app / name, symlinks=True,
                ignore=shutil.ignore_patterns("__pycache__"),
            )
        else:
            shutil.copy2(source, app / name)
    write_public(app)
    (app / "vendor").symlink_to(ROOT / "vendor")
    write_offline_composer(app)
    # Node-Werkzeug der Paketwurzel für den CSS-Build, ohne npm ci.
    (app / "node_modules").symlink_to(ROOT / "node_modules")
    shutil.copytree(ROOT / "tests/vorlage", app / TEMPLATE)
    shutil.copytree(ROOT / "tests/vorlage/fixtures", app / "inhalt")
    (app / "pipeline-config").mkdir()
    shutil.copy2(
        ROOT / "tests/instanz/dev.yaml",
        app / "pipeline-config/dev.yaml",
    )


def package_names(root):
    installed = root / "vendor/composer/installed.json"
    data = json.loads(installed.read_text("utf-8"))
    return [package["name"] for package in data["packages"]]


def tree(root):
    """Relative Pfade unter root, Ordner eingeschlossen."""
    return sorted(str(p.relative_to(root)) for p in root.rglob("*"))


def verify(app, slot):
    return subprocess.run(
        ["bash", "-c",
         '. scripts/pipeline_lib.sh; verify_artifact "$1"',
         "_", str(slot)],
        cwd=app, capture_output=True, text=True, check=False,
    )


def fetch(url, lang):
    request = urllib.request.Request(
        url, headers={"Accept-Language": lang}
    )
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


def post(url, fields):
    data = urllib.parse.urlencode(fields).encode()
    request = urllib.request.Request(
        url, data=data, headers={"Accept-Language": "de"}
    )
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


CHALLENGE = r"""
require $argv[1] . '/vendor/autoload.php';
use Gaksash\Runtime\AppContext;
use Gaksash\Runtime\ConfigCompiled;
$root = $argv[1];
$context = AppContext::fromConfig(
    new ConfigCompiled($root), $root, dirname($root), ''
);
$hash = $context->ipHashService->hashIp('127.0.0.1');
$captcha = $context->captchaService->createChallenge($hash);
echo json_encode([$captcha['captcha_id'], $captcha['solution_text']]);
"""


class TemplateRuntimeBundleTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = Path(tempfile.mkdtemp(prefix="bundle-84532-"))
        cls.app = cls.tmp / "app"
        cls.slot = cls.tmp / "deploy" / "app-a"
        cls.server = None
        env = {k: v for k, v in os.environ.items()
               if k != "APP_PROJECT_ROOT"}
        copy_app(cls.app)
        run(["php", "bin/cli", "build", "dev"], cls.app, env)
        script = (
            'set -e; . scripts/pipeline_lib.sh; '
            'prepare_deploy_dir "$1"; verify_artifact "$1"'
        )
        run(["bash", "-c", script, "_", str(cls.slot)], cls.app)
        for sub in SLOT_VAR:
            (cls.slot / "var" / sub).mkdir(parents=True, exist_ok=True)
        (cls.tmp / "deploy" / "log").mkdir(exist_ok=True)

    @classmethod
    def tearDownClass(cls):
        shutil.rmtree(cls.tmp, ignore_errors=True)

    def tearDown(self):
        if self.server is not None:
            self.server.terminate()
            self.server.wait(timeout=10)
            self.server.stderr.close()

    def test_bundle_has_runtime_php_only(self):
        template = self.slot / TEMPLATE
        self.assertTrue((template / "autoload.php").is_file())
        runtime = sorted(
            p.name for p in (template / "php/Runtime").iterdir()
        )
        self.assertEqual(
            ["AngebotModule.php", "AngebotTaskHandler.php"], runtime
        )
        self.assertEqual(["Runtime"],
                         [p.name for p in (template / "php").iterdir()])
        self.assertFalse((template / "php/SeitenRenderer.php").exists())
        self.assertFalse((template / "bin").exists())

    def test_bundle_has_no_src(self):
        """Laufzeit aus vendor, der App-Teil trägt kein src."""
        self.assertFalse((self.slot / "src").exists())
        self.assertTrue(
            (self.slot / "vendor/blaumohn/gaksash-runtime/src/Http"
             / "bootstrap.php").is_file()
        )

    def test_bundle_vendor_is_install_without_dev(self):
        """Pakete und Dateien wie nach composer install --no-dev."""
        plain = self.tmp / "ohne-dev"
        plain.mkdir()
        shutil.copytree(self.app / "src", plain / "src")
        write_offline_composer(plain)
        run(["composer", "install", "--no-dev", "--no-scripts",
             "--optimize-autoloader", "--no-interaction", "--quiet"],
            plain)

        names = package_names(self.slot)

        self.assertIn("blaumohn/gaksash-runtime", names)
        self.assertIn("symfony/console", names)
        self.assertNotIn("phpunit/phpunit", names)
        self.assertEqual(package_names(plain), names)
        expected = tree(plain / "vendor")
        self.assertEqual(expected, tree(self.slot / "vendor"))
        files = [
            rel for rel in expected
            if (plain / "vendor" / rel).is_file()
        ]
        _same, different, errors = filecmp.cmpfiles(
            plain / "vendor", self.slot / "vendor", files, shallow=False
        )
        self.assertEqual(([], []), (different, errors))

    def test_bundling_cleans_up_in_project(self):
        self.assertTrue((self.app / "vendor").is_symlink())
        self.assertEqual([], list(self.app.glob(".vendor-buendel-*")))

    def test_failed_install_stops_bundling(self):
        """Ohne lesbare composer.lock entsteht kein Bündel.

        Die Meldung steht auf stderr, auch wenn eine php.ini
        display_errors=1 setzt und das Log ausschaltet (PHP schriebe
        sie sonst auf stdout).
        """
        lock = self.app / "composer.lock"
        content = lock.read_bytes()
        self.addCleanup(lock.write_bytes, content)
        cases = {
            "fehlt": (None, "composer.lock fehlt"),
            "kaputt": (b"{", "Syntax error"),
        }
        for env_name, env in self._php_envs().items():
            for name, (body, message) in cases.items():
                with self.subTest(env=env_name, fall=name):
                    lock.unlink(missing_ok=True)
                    if body is not None:
                        lock.write_bytes(body)

                    result = self._prepare_deploy(env)

                    self.assertNotEqual(0, result.returncode)
                    self.assertNotIn("weiter", result.stdout)
                    self.assertIn(message, result.stderr)
                    self.assertEqual(
                        [], list(self.app.glob(".vendor-buendel-*"))
                    )

    def _php_envs(self):
        """Umgebung ohne Eingriff und mit display_errors=1."""
        ini_dir = self.tmp / "ini"
        ini_dir.mkdir(exist_ok=True)
        (ini_dir / "display.ini").write_text(
            "display_errors=1\nlog_errors=0\n", encoding="utf-8"
        )
        # Der Doppelpunkt behält die Standardordner.
        displaying = {**os.environ, "PHP_INI_SCAN_DIR": f":{ini_dir}"}
        return {"standard": None, "display_errors=1": displaying}

    def _prepare_deploy(self, env):
        return subprocess.run(
            ["bash", "-c",
             'set -e; . scripts/pipeline_lib.sh; '
             'prepare_deploy "$1"; echo weiter',
             "_", str(self.tmp / "abbruch")],
            cwd=self.app, env=env, capture_output=True,
            text=True, check=False,
        )

    def test_bundle_answers_home(self):
        port = self._start_server()

        for lang in ["de", "en"]:
            status, body = fetch(f"http://127.0.0.1:{port}/", lang)

            self.assertEqual(200, status, body)
            self.assertIn(f'<html lang="{lang}"', body)

    def test_bundle_guards_angebot(self):
        """Das Modul der Vorlage ist im Bündel registriert: Angebot
        ansehen verlangt ein Token (403, nicht 404 oder 500); Angebot
        annehmen kennt das mitgelieferte Formular angebot: falsche
        CAPTCHA-Antwort 400, gültige 200 mit den Formularfeldern."""
        port = self._start_server()
        base = f"http://127.0.0.1:{port}"

        for lang in ["de", "en"]:
            status, body = fetch(f"{base}/angebot", lang)

            self.assertEqual(403, status, body)

        fields = {"firma": "Muster GmbH", "umfang": "zehn Stück"}
        captcha_id, _ = self._challenge()
        status, body = post(f"{base}/angebot/annehmen", fields | {
            "captcha_id": captcha_id, "captcha_answer": "falsch",
        })
        self.assertEqual(400, status, body)

        captcha_id, solution = self._challenge()
        status, body = post(f"{base}/angebot/annehmen", fields | {
            "captcha_id": captcha_id, "captcha_answer": solution,
        })
        self.assertEqual(200, status, body)
        self.assertEqual(
            ["firma", "umfang", "rueckruf"], json.loads(body)["felder"]
        )

    def test_bundle_has_all_forms(self):
        template = self.slot / TEMPLATE
        for rel in ["build/contact-form.yaml",
                    "build/angebot-form.yaml",
                    "contact/contact.yaml"]:
            self.assertTrue((template / rel).is_file(), rel)

    def test_verify_reports_missing_runtime_php(self):
        for rel in ["autoload.php", "php/Runtime/AngebotModule.php"]:
            with self.subTest(rel=rel):
                copy = self.tmp / "verify" / rel.replace("/", "-")
                shutil.copytree(self.slot, copy, symlinks=True)
                (copy / TEMPLATE / rel).unlink()

                result = verify(self.app, copy)

                self.assertNotEqual(0, result.returncode)
                self.assertIn("[verify]", result.stderr)

    def _challenge(self):
        """Neue CAPTCHA-Aufgabe für 127.0.0.1, im Bündel erzeugt wie
        beim Server; Kennung und Lösung."""
        result = subprocess.run(
            ["php", "-r", CHALLENGE, str(self.slot)],
            cwd=self.tmp, capture_output=True, text=True, check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)
        return json.loads(result.stdout)

    def _start_server(self):
        # Port 0: das System wählt einen freien Port; der Server
        # nennt ihn.
        env = {k: v for k, v in os.environ.items()
               if k not in ("APP_PROJECT_ROOT",
                            "PHP_CLI_SERVER_WORKERS")}
        self.server = subprocess.Popen(
            ["php", "-S", "127.0.0.1:0", "-t",
             str(self.slot / "public")],
            cwd=self.tmp, env=env, stdout=subprocess.DEVNULL,
            stderr=subprocess.PIPE, text=True,
        )
        deadline = time.monotonic() + 20
        while time.monotonic() < deadline:
            line = self.server.stderr.readline()
            if "started" in line and "127.0.0.1:" in line:
                return int(line.split("127.0.0.1:")[1].split(")")[0])
        raise AssertionError("PHP-Server startet nicht")
