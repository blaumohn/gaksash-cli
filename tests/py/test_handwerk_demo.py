"""Handwerk-Vorlage: echter Build der Demo-Site über scripts/site.py.

Startseite und Leistungsseite je Sprache, Preise je Sprache formatiert,
Öffnungszeiten in der Fußzeile; Fehlerfälle mit Kopien des Demo-Inhalts.

Der Wrapper läuft aus <app>/scripts/site.py mit cwd = app gegen das
echte bin/cli; die Vorlage liegt im temporären App-Root als Kopie ohne
node_modules, node_modules ist ein Symlink auf die Installation im
Repo (cli setup, npm ci in vorlagen/handwerk).
"""

import html as html_lib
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
TAG = re.compile(r"<[^>]+>")
CLOSED = {"de": "geschlossen", "en": "closed"}
DAY_NAMES = {
    "de": {
        "mo": "Montag",
        "di": "Dienstag",
        "mi": "Mittwoch",
        "do": "Donnerstag",
        "fr": "Freitag",
        "sa": "Samstag",
        "so": "Sonntag",
    },
    "en": {
        "mo": "Monday",
        "di": "Tuesday",
        "mi": "Wednesday",
        "do": "Thursday",
        "fr": "Friday",
        "sa": "Saturday",
        "so": "Sunday",
    },
}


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


def visible_text(html):
    """Text ohne Tags, Entitäten aufgelöst, Leerraum zusammengefasst."""
    text = html_lib.unescape(TAG.sub(" ", html))
    text = text.replace("\u00a0", " ").replace("\u202f", " ")
    return " ".join(text.split())


def price(cents, lang):
    """Erwarteter Preis: de „1.234,50 €“, en „€1,234.50“."""
    amount = f"{cents / 100:,.2f}"
    if lang == "de":
        swapped = amount.replace(",", "_").replace(".", ",")
        return swapped.replace("_", ".") + " €"
    return "€" + amount


def footer_text(html):
    footer = re.search(r"<footer\b.*?</footer>", html, re.S)
    return visible_text(footer.group(0)) if footer else ""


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
        cls.services = read_yaml(template / "fixtures/leistungen.yaml")[
            "leistungen"
        ]
        cls.hours = read_yaml(
            template / "fixtures/oeffnungszeiten.yaml"
        )
        pages = read_yaml(template / "build/site.yaml")["pages"]
        cls.paths = {page["path"] for page in pages}

    @classmethod
    def tearDownClass(cls):
        cls._base.cleanup()

    def build(self, **values):
        result = run_build(self.app, **values)
        output = result.stdout + result.stderr
        return result.returncode, output

    def page(self, folder, lang):
        return self.app / HTML / folder / lang / "index.html"

    def assert_built(self, folder="home", **values):
        code, output = self.build(**values)
        self.assertEqual(0, code, output)
        return {
            lang: self.page(folder, lang).read_text(encoding="utf-8")
            for lang in LANGS
        }

    def content_copy(self, name, file, change):
        """Kopie des Demo-Inhalts im App-Root; change ändert die Daten
        von file in place. Liefert Ordner und geänderte Datei."""
        content = self.app / name
        shutil.rmtree(content, ignore_errors=True)
        shutil.copytree(self.app / HANDWERK / "fixtures", content)
        target = content / file
        data = read_yaml(target)
        change(data)
        target.write_text(
            yaml.safe_dump(data, allow_unicode=True), encoding="utf-8"
        )
        return content, target

    def assert_schema_stop(self, content, target, schema, folder):
        page = self.page(folder, "de")
        page.unlink(missing_ok=True)
        code, output = self.build(CONTENT_PATH=str(content))
        self.assertEqual(1, code, output)
        self.assertIn(schema, output)
        self.assertIn(str(target), output)
        self.assertNotIn("Befehl node", output)
        self.assertFalse(page.exists())
        return output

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
        def change(data):
            data["hero"]["titel"] = {"de": 7}

        content, start = self.content_copy(
            "inhalt-schemaverstoss", "start.yaml", change
        )
        self.assert_schema_stop(
            content, start, "start.schema.json", "home"
        )

    def test_demo_site_builds_services_page_per_language(self):
        pages = self.assert_built("leistungen")
        self.assertIn("/leistungen", self.paths)
        self.assertGreaterEqual(len(self.services), 4)
        for lang, html in pages.items():
            with self.subTest(lang=lang):
                self.assertRegex(html, rf'<html[^>]*\slang="{lang}"')
                title = re.search(r"<title>(.*?)</title>", html, re.S)
                self.assertIsNotNone(title)
                self.assertIn(self.site["SITE_NAME"], title.group(1))
                main = re.search(r"<main\b.*?</main>", html, re.S)
                self.assertIsNotNone(main)
                text = visible_text(main.group(0))
                for item in self.services:
                    self.assertIn(item["titel"][lang], text)
                    self.assertIn(item["text"][lang], text)
                    self.assertIn(price(item["preis_cent"], lang), text)

    def test_prices_are_formatted_per_language(self):
        pages = self.assert_built("leistungen")
        self.assertIn("25,00 €", visible_text(pages["de"]))
        self.assertIn("€25.00", visible_text(pages["en"]))
        self.assertNotIn("€25.00", visible_text(pages["de"]))
        self.assertNotIn("25,00 €", visible_text(pages["en"]))

    def test_footer_shows_opening_hours_on_every_page(self):
        days = self.hours["tage"]
        closed = sum(1 for day in days if day.get("geschlossen"))
        self.assertGreaterEqual(closed, 1)
        built = {
            folder: self.assert_built(folder)
            for folder in ("home", "leistungen")
        }
        for folder, pages in built.items():
            for lang, html in pages.items():
                with self.subTest(page=folder, lang=lang):
                    footer = footer_text(html)
                    for day in days:
                        name = DAY_NAMES[lang][day["tag"]]
                        if day.get("geschlossen"):
                            entry = f"{name} {CLOSED[lang]}"
                        else:
                            entry = (
                                f"{name} {day['von']} – {day['bis']}"
                            )
                        self.assertIn(entry, footer)
                    self.assertEqual(closed, footer.count(CLOSED[lang]))
                    self.assertIn(self.hours["hinweis"][lang], footer)

    def test_home_links_services_page_with_base_path(self):
        pages = self.assert_built(APP_BASE_PATH="/unter/")
        for lang, html in pages.items():
            with self.subTest(lang=lang):
                main = re.search(r"<main\b.*?</main>", html, re.S)
                self.assertIsNotNone(main)
                self.assertIn('href="/unter/leistungen"', main.group(0))
                text = visible_text(main.group(0))
                for item in self.services:
                    shown = item["titel"][lang] in text
                    self.assertEqual(
                        item.get("hervorgehoben", False), shown
                    )

    def test_negative_price_stops_before_build_script(self):
        def change(data):
            data["leistungen"][1]["preis_cent"] = -100

        content, target = self.content_copy(
            "inhalt-preis-negativ", "leistungen.yaml", change
        )
        output = self.assert_schema_stop(
            content, target, "leistungen.schema.json", "leistungen"
        )
        self.assertIn("/leistungen/1/preis_cent", output)

    def test_unknown_field_in_opening_hours_stops_before_build_script(
        self,
    ):
        def change(data):
            data["tage"][1]["pause"] = "12:00"

        content, target = self.content_copy(
            "inhalt-feld-unbekannt", "oeffnungszeiten.yaml", change
        )
        output = self.assert_schema_stop(
            content, target, "oeffnungszeiten.schema.json", "leistungen"
        )
        self.assertIn("pause", output)

    def test_service_without_english_text_fails_build(self):
        def change(data):
            del data["leistungen"][0]["text"]["en"]

        content, _ = self.content_copy(
            "inhalt-ohne-en", "leistungen.yaml", change
        )
        code, output = self.build(CONTENT_PATH=str(content))
        self.assertNotEqual(0, code, output)
        self.assertIn("leistungen.yaml", output)
        self.assertRegex(output, r"Sprache en\b")

    def test_duplicate_day_fails_build(self):
        def change(data):
            data["tage"].append({"tag": "di", "geschlossen": True})

        content, _ = self.content_copy(
            "inhalt-tag-doppelt", "oeffnungszeiten.yaml", change
        )
        code, output = self.build(CONTENT_PATH=str(content))
        self.assertNotEqual(0, code, output)
        self.assertIn("oeffnungszeiten.yaml", output)
        self.assertRegex(output, r"\btag di\b")


if __name__ == "__main__":
    unittest.main()
