"""Handwerk-Vorlage: echter Build der Demo-Site über scripts/site.py.

Der Wrapper läuft aus <app>/scripts/site.py mit cwd = app gegen das
echte bin/cli; die Vorlage liegt im temporären App-Root als Kopie ohne
node_modules, node_modules ist ein Symlink auf die Installation im
Repo (cli setup, npm ci in vorlagen/handwerk).
"""

import json
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

import yaml

from tests.py.template_app import make_app
from tests.py.test_site_wrapper import PREVIEW

ROOT = Path(__file__).resolve().parents[2]
HANDWERK = "vorlagen/handwerk"
DEMO = f"{HANDWERK}/demo-site"
NODE_MODULES = ROOT / HANDWERK / "node_modules"
HTML = Path("var/cache/html")
LANGS = ("de", "en")
SETUP = (
    f".venv/bin/python scripts/site.py {DEMO} setup preview "
    "--overrides '<Pflichtwerte wie PREVIEW>'"
)
URL = re.compile(r'\b(?:src|href)="([^"]*)"')


def run_build(app, **values):
    return subprocess.run(
        [
            sys.executable,
            str(app / "scripts/site.py"),
            DEMO,
            "build",
            "preview",
            "--overrides",
            json.dumps({**PREVIEW, **values}),
        ],
        cwd=app,
        capture_output=True,
        text=True,
        check=False,
    )


def read_yaml(path):
    return yaml.safe_load(path.read_text(encoding="utf-8"))


def local_urls(html):
    """Lokale src- und href-URLs (Pfad ohne Anfrage und Anker)."""
    urls = []
    for raw in URL.findall(html):
        if raw.startswith("/") and not raw.startswith("//"):
            urls.append(re.split(r"[?#]", raw)[0])
    return urls


class HandwerkDemoTest(unittest.TestCase):
    """Demo-Site der Handwerk-Vorlage in einem temporären App-Root."""

    @classmethod
    def setUpClass(cls):
        if not NODE_MODULES.is_dir():
            raise unittest.SkipTest(
                f"{HANDWERK}/node_modules fehlt; einmal vorab: {SETUP}"
            )
        cls._base = tempfile.TemporaryDirectory()
        cls.app = make_app(cls._base.name, "vorlagen/karriere")
        template = cls.app / HANDWERK
        shutil.copytree(
            ROOT / HANDWERK,
            template,
            ignore=shutil.ignore_patterns("node_modules", ".astro"),
        )
        (template / "node_modules").symlink_to(NODE_MODULES)
        cls.site = read_yaml(template / "demo-site/preview.yaml")
        cls.start = read_yaml(template / "fixtures/start.yaml")
        pages = read_yaml(template / "build/site.yaml")["pages"]
        cls.paths = {page["path"] for page in pages}

    @classmethod
    def tearDownClass(cls):
        cls._base.cleanup()

    def build(self, **values):
        result = run_build(self.app, **values)
        output = result.stdout + result.stderr
        return result.returncode, output

    def assert_built(self, **values):
        code, output = self.build(**values)
        self.assertEqual(0, code, output)
        return {
            lang: (
                self.app / HTML / "home" / lang / "index.html"
            ).read_text(encoding="utf-8")
            for lang in LANGS
        }

    def test_demo_site_builds_home_page_per_language(self):
        pages = self.assert_built()
        name = self.site["SITE_NAME"]
        hero = self.start["hero"]
        self.assertTrue((self.app / "public/_astro").is_dir())
        for lang, html in pages.items():
            with self.subTest(lang=lang):
                title = re.search(r"<title>(.*?)</title>", html, re.S)
                header = re.search(r"<header\b.*?</header>", html, re.S)
                self.assertIsNotNone(title)
                self.assertIn(name, title.group(1))
                self.assertIsNotNone(header)
                self.assertIn(name, header.group(0))
                self.assertRegex(html, rf'<html[^>]*\slang="{lang}"')
                self.assertIn(hero["titel"][lang], html)
                self.assertIn(hero["text"][lang], html)
                self.assertNotIn("screwfast", html.lower())
                urls = local_urls(html)
                self.assertTrue(any("/_astro/" in u for u in urls))
                for url in urls:
                    if url in self.paths:
                        continue
                    target = self.app / "public" / url.lstrip("/")
                    self.assertTrue(target.is_file(), url)

    def test_base_path_prefixes_asset_urls(self):
        pages = self.assert_built(APP_BASE_PATH="/unter/")
        for lang, html in pages.items():
            with self.subTest(lang=lang):
                assets = [u for u in local_urls(html) if "_astro" in u]
                self.assertTrue(assets)
                for url in assets:
                    self.assertTrue(
                        url.startswith("/unter/_astro/"), url
                    )
                    target = self.app / "public" / url[len("/unter/") :]
                    self.assertTrue(target.is_file(), url)

    def test_missing_language_text_fails_build(self):
        code, output = self.build(CONTENT_LANGS="de,en,fr")
        self.assertNotEqual(0, code, output)
        self.assertIn("start.yaml", output)
        self.assertRegex(output, r"Sprache fr\b")

    def test_schema_violation_stops_before_build_script(self):
        content = self.app / "inhalt-schemaverstoss"
        content.mkdir(exist_ok=True)
        broken = dict(self.start)
        broken["hero"] = {**self.start["hero"], "titel": {"de": 7}}
        start = content / "start.yaml"
        start.write_text(yaml.safe_dump(broken), encoding="utf-8")
        page = self.app / HTML / "home/de/index.html"
        page.unlink(missing_ok=True)
        code, output = self.build(CONTENT_PATH=str(content))
        self.assertEqual(1, code, output)
        self.assertIn("start.schema.json", output)
        self.assertIn(str(start), output)
        self.assertNotIn("Befehl node", output)
        self.assertFalse(page.exists())


if __name__ == "__main__":
    unittest.main()
