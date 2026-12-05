"""Handwerk-Vorlage: echter Build der Demo-Site über scripts/site.py.

Startseite, Leistungsseite und Werkstückseite je Sprache, Preise je
Sprache formatiert, Öffnungszeiten in der Fußzeile, Bilder der
Werkstücke byte-gleich unter public/media/werkstuecke/; Kontaktformular
mit Bestätigung, Fehlerseite und 404-Seite je Sprache, Sprachauswahl
und das Neuladen-Skript des Gerüsts unter public/js/; Fehlerfälle mit
Kopien des Demo-Inhalts und der Kontakt-Meldungen.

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
from html.parser import HTMLParser
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[3]
# Testhelfer des Gerüsts (tests/py) aus der Wurzel des Monorepos.
sys.path.insert(0, str(ROOT))

from tests.py.template_app import make_app  # noqa: E402
from tests.py.template_deps import require_template_deps  # noqa: E402
from tests.py.test_site_wrapper import PREVIEW  # noqa: E402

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
IMG = re.compile(r"<img\b[^>]*>")
ATTR = re.compile(r'\s(src|alt)="([^"]*)"')
MEDIA = "media/werkstuecke/"
KEEP_JS = "js/contact-keep.js"
CONTACT_YAML = "contact/contact.yaml"
LANG_SELECT = "sprachauswahl.html"
# Artefakte je Sprache unter var/cache/html (Kontakt, Fehlerseite, 404).
RUNTIME_ARTIFACTS = (
    "kontakt/{lang}/index.html",
    "kontakt/{lang}/gesendet.html",
    "fehler/{lang}.html",
    "error-not-found.{lang}.html",
)
# Artefakte mit Navigation: alle außer der Sprachauswahl.
NAV_ARTIFACTS = (
    "home/{lang}/index.html",
    "leistungen/{lang}/index.html",
    "werkstuecke/{lang}/index.html",
    *RUNTIME_ARTIFACTS,
)
TAG = re.compile(r"<[^>]+>")
CLOSED = {"de": "geschlossen", "en": "closed"}
# Titel der Sprachauswahl aus src/copy/<lang>.ts.
LANG_SELECT_TITLES = {"de": "Sprache wählen", "en": "Choose a language"}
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


class PageHead(HTMLParser):
    """Attribute jedes html-Elements und Text des title per Parser."""

    def __init__(self):
        super().__init__()
        self.html_attrs = []
        self.title = ""
        self._in_title = False

    def handle_starttag(self, tag, attrs):
        if tag == "html":
            self.html_attrs.append(dict(attrs))
        self._in_title = tag == "title"

    def handle_endtag(self, tag):
        if tag == "title":
            self._in_title = False

    def handle_data(self, data):
        if self._in_title:
            self.title += data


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


def images(html):
    """img-Elemente als Liste von (src, alt), alt mit aufgelösten
    Entitäten; fehlt ein Attribut, ist der Wert None."""
    found = []
    for tag in IMG.findall(html):
        attrs = dict(ATTR.findall(tag))
        alt = attrs.get("alt")
        found.append(
            (
                attrs.get("src"),
                None if alt is None else html_lib.unescape(alt),
            )
        )
    return found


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
        require_template_deps(
            NODE_MODULES,
            f"{HANDWERK}/node_modules",
            f"einmal vorab: {SETUP}",
        )
        cls._base = tempfile.TemporaryDirectory()
        cls.app = make_app(cls._base.name, "vorlage")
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
        cls.works = {
            path.name: read_yaml(path)
            for path in sorted(
                (template / "fixtures/werkstuecke").glob("*.yaml")
            )
        }
        cls.pictures = template / "fixtures/werkstuecke/bilder"
        site = read_yaml(template / "build/site.yaml")
        cls.paths = {page["path"] for page in site["pages"]}
        cls.paths |= {module["path"] for module in site["modules"]}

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

    def assert_work_build_fails(self, name, file, change, remove=None):
        """Build mit geänderter Kopie eines Werkstücks (remove: Datei,
        die in der Kopie entfällt); Exit ungleich 0, keine
        Werkstückseite. Liefert geänderte Datei und Ausgabe."""
        content, target = self.content_copy(name, file, change)
        if remove is not None:
            (content / remove).unlink()
        page = self.page("werkstuecke", "de")
        page.unlink(missing_ok=True)
        code, output = self.build(CONTENT_PATH=str(content))
        self.assertNotEqual(0, code, output)
        self.assertFalse(page.exists())
        return target, output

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

    def artifact(self, rel):
        return (self.app / HTML / rel).read_text(encoding="utf-8")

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

    def test_demo_site_builds_work_page_per_language(self):
        self.assertIn("/werkstuecke", self.paths)
        self.assertGreaterEqual(len(self.works), 3)
        pages = self.assert_built(
            "werkstuecke", APP_BASE_PATH="/unter/"
        )
        for lang, html in pages.items():
            with self.subTest(lang=lang):
                self.assertRegex(html, rf'<html[^>]*\slang="{lang}"')
                main = re.search(r"<main\b.*?</main>", html, re.S)
                self.assertIsNotNone(main)
                text = visible_text(main.group(0))
                shown = dict(images(main.group(0)))
                for name, work in self.works.items():
                    self.assertIn(work["titel"][lang], text, name)
                    self.assertIn(
                        work["beschreibung"][lang], text, name
                    )
                    url = f"/unter/{MEDIA}{work['bild']}"
                    self.assertIn(url, shown, name)
                    self.assertEqual(work["bild_alt"][lang], shown[url])

    def test_work_images_are_published_unchanged(self):
        pages = self.assert_built(
            "werkstuecke", APP_BASE_PATH="/unter/"
        )
        for lang, html in pages.items():
            with self.subTest(lang=lang):
                urls = [src for src, _ in images(html) if src]
                self.assertEqual(len(self.works), len(urls))
                for url in urls:
                    self.assertTrue(
                        url.startswith(f"/unter/{MEDIA}"), url
                    )
                    target = self.app / "public" / url[len("/unter/") :]
                    source = self.pictures / Path(url).name
                    self.assertTrue(target.is_file(), url)
                    self.assertEqual(
                        source.read_bytes(), target.read_bytes()
                    )

    def test_navigation_links_work_page_on_every_page(self):
        for folder in ("home", "leistungen", "werkstuecke"):
            pages = self.assert_built(folder, APP_BASE_PATH="/unter/")
            for lang, html in pages.items():
                with self.subTest(page=folder, lang=lang):
                    header = re.search(
                        r"<header\b.*?</header>", html, re.S
                    )
                    self.assertIsNotNone(header)
                    self.assertIn(
                        'href="/unter/werkstuecke"', header.group(0)
                    )

    def test_missing_work_image_fails_build(self):
        name, work = next(iter(self.works.items()))
        target, output = self.assert_work_build_fails(
            "inhalt-bild-fehlt",
            f"werkstuecke/{name}",
            lambda _: None,
            remove=f"werkstuecke/bilder/{work['bild']}",
        )
        self.assertIn(str(target), output)
        self.assertIn(work["bild"], output)

    def test_image_with_wrong_extension_stops_before_build_script(self):
        name = next(iter(self.works))

        def change(data):
            data["bild"] = "schuh.gif"

        content, target = self.content_copy(
            "inhalt-bild-endung", f"werkstuecke/{name}", change
        )
        self.assert_schema_stop(
            content, target, "werkstueck.schema.json", "werkstuecke"
        )

    def test_unknown_service_in_work_fails_build(self):
        name = next(iter(self.works))

        def change(data):
            data["leistung"] = "schuhe-faerben"

        target, output = self.assert_work_build_fails(
            "inhalt-leistung-unbekannt", f"werkstuecke/{name}", change
        )
        self.assertIn(str(target), output)
        self.assertIn("schuhe-faerben", output)

    def test_work_without_english_alt_text_fails_build(self):
        name = next(iter(self.works))

        def change(data):
            del data["bild_alt"]["en"]

        target, output = self.assert_work_build_fails(
            "inhalt-alt-ohne-en", f"werkstuecke/{name}", change
        )
        self.assertIn(str(target), output)
        self.assertRegex(
            output, r"bild_alt: kein Text für Sprache en\b"
        )

    def test_build_writes_contact_and_runtime_artifacts_per_language(
        self,
    ):
        code, output = self.build()
        self.assertEqual(0, code, output)
        self.assertIn("Kontakt-HTML: OK", output)
        self.assertIn("Laufzeitseiten: OK", output)
        self.assertTrue((self.app / HTML / LANG_SELECT).is_file())
        for lang in LANGS:
            for rel in RUNTIME_ARTIFACTS:
                path = self.app / HTML / rel.format(lang=lang)
                with self.subTest(artifact=str(path)):
                    self.assertTrue(path.is_file())
                    self.assertRegex(
                        path.read_text(encoding="utf-8"),
                        rf'<html[^>]*\slang="{lang}"',
                    )

    def test_lang_select_has_one_link_per_language(self):
        code, output = self.build()
        self.assertEqual(0, code, output)
        html = self.artifact(LANG_SELECT)
        self.assertNotIn("<nav", html)
        links = re.findall(r'data-lang-select="([^"]*)"', html)
        self.assertEqual(sorted(LANGS), sorted(links))

    def test_lang_select_no_lang_all_titles(self):
        code, output = self.build()
        self.assertEqual(0, code, output)
        page = PageHead()
        page.feed(self.artifact(LANG_SELECT))
        self.assertEqual(1, len(page.html_attrs))
        self.assertEqual("mul", page.html_attrs[0].get("lang"))
        for lang in LANGS:
            with self.subTest(lang=lang):
                self.assertIn(LANG_SELECT_TITLES[lang], page.title)
        self.assertIn(self.site["SITE_NAME"], page.title)

    def test_contact_keep_script_is_published(self):
        code, output = self.build()
        self.assertEqual(0, code, output)
        target = self.app / "public" / KEEP_JS
        source = ROOT / "src/resources/assets" / KEEP_JS
        self.assertTrue(target.is_file())
        self.assertEqual(source.read_bytes(), target.read_bytes())

    def test_contact_form_loads_script_with_base_path_and_noscript(
        self,
    ):
        code, output = self.build(APP_BASE_PATH="/unter/")
        self.assertEqual(0, code, output)
        for lang in LANGS:
            with self.subTest(lang=lang):
                html = self.artifact(f"kontakt/{lang}/index.html")
                scripts = re.findall(
                    rf'<script\b[^>]*\bsrc="/unter/{KEEP_JS}"[^>]*>',
                    html,
                )
                self.assertEqual(1, len(scripts))
                self.assertRegex(scripts[0], r"\sdefer\b")
                form = re.search(
                    r"<form\b[^>]*data-contact-form.*?</form>",
                    html,
                    re.S,
                )
                self.assertIsNotNone(form)
                noscript = form.group(0).find("<noscript")
                button = form.group(0).find('type="submit"')
                self.assertGreaterEqual(noscript, 0)
                self.assertLess(noscript, button)

    def test_contact_captcha_has_data_uri_placeholder(self):
        code, output = self.build()
        self.assertEqual(0, code, output)
        for lang in LANGS:
            with self.subTest(lang=lang):
                html = self.artifact(f"kontakt/{lang}/index.html")
                imgs = re.findall(
                    r"<img\b[^>]*\bdata-contact-captcha\b[^>]*>", html
                )
                self.assertEqual(1, len(imgs))
                src = re.search(r'\ssrc="([^"]*)"', imgs[0])
                self.assertIsNotNone(src)
                self.assertRegex(src.group(1), r"^data:")

    def test_navigation_links_contact_on_every_page(self):
        code, output = self.build(APP_BASE_PATH="/unter/")
        self.assertEqual(0, code, output)
        for lang in LANGS:
            for rel in NAV_ARTIFACTS:
                with self.subTest(artifact=rel.format(lang=lang)):
                    html = self.artifact(rel.format(lang=lang))
                    header = re.search(
                        r"<header\b.*?</header>", html, re.S
                    )
                    self.assertIsNotNone(header)
                    self.assertIn(
                        'href="/unter/kontakt"', header.group(0)
                    )

    def test_contact_messages_without_english_text_fail_build(self):
        target = self.app / HANDWERK / CONTACT_YAML
        original = target.read_bytes()
        self.addCleanup(target.write_bytes, original)
        data = read_yaml(target)
        del data["messages"]["rate_limited_title"]["en"]
        target.write_text(
            yaml.safe_dump(data, allow_unicode=True), encoding="utf-8"
        )
        code, output = self.build()
        self.assertNotEqual(0, code, output)
        self.assertIn(str(target), output)
        self.assertIn("rate_limited_title", output)
        self.assertRegex(output, r"Sprache en\b")


if __name__ == "__main__":
    unittest.main()
