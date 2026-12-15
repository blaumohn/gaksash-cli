"""Ausführbares Gerüst nennt weder eine Vorlagen-Wurzel unter
vorlagen/ noch den Ordner einer Demo-Site noch abgelöste Quellorte.

Geprüft werden PHP, Python, Shell, JS (auch unter public/) und
Befehle in Paketdateien, auch wenn ein Pfad aus Segmenten
zusammengesetzt ist ('src', 'resources', 'templates' oder
'src' . '/resources'). Zulässig sind Konfiguration, Vorlage, Doku
und Tests. Die öffentliche JS-Ausgabe ist keine Quellreferenz.

Welche Demo-Sites die CI baut, steht in pipeline-config/demo-sites.txt;
der Listenname ist zulässig, der Ordnername demo-site nicht.

Den Kontakt-Pfad erklärt die Vorlage in ihrer Site-Definition; das
Gerüst nennt ihn nicht als Zeichenkette. Der Modulname contact bleibt
zulässig.
"""

import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]

# Jede Wurzel unter vorlagen/, ohne Namen einer bestimmten Vorlage.
TEMPLATE_ROOT = r"vorlagen/[A-Za-z0-9_.-]+"
# Beispielwurzel für die Proben des Musters.
SAMPLE_ROOT = "vorlagen/beispiel"
# Ordnername einer Demo-Site, nicht der Listenname demo-sites.txt.
DEMO_SITE = r"demo-site(?:[^s]|$)"
REPLACED_SOURCES = [
    "src/resources/build/build-plan.yaml",
    "src/resources/build/site.yaml",
    "src/resources/build/schemas",
    "src/resources/build/labels.json",
    "src/resources/build/assets",
    "src/resources/templates",
    "src/resources/nav.yaml",
    "src/resources/contact",
    "src/resources/error",
    "src/resources/lang-select",
    "src/resources/fixtures",
    *(
        f"src/cli/php/Site/{name}.php"
        for name in [
            "BlogIndexRenderer",
            "BlogPostRenderer",
            "BlogRendererBase",
            "ContactContentRenderer",
            "CvContentRenderer",
            "ErrorRenderer",
            "HomeContentRenderer",
            "LangSelectRenderer",
            "SiteFooterRenderer",
            "SiteHeaderRenderer",
        ]
    ),
    "src/Http/Cv/CvContent.php",
    "src/Http/Cv/CvViewModelBuilder.php",
    "src/Http/Contact/ContactContent.php",
]
EXECUTABLE_SUFFIXES = (".php", ".py", ".sh", ".js", ".cjs", ".mjs")
PACKAGE_FILES = ("package.json", "composer.json")
END = r"""(?=[/"'\s]|$)"""
# Kontakt-Pfad als Zeichenkettenbeginn, nicht der Modulname contact.
CONTACT_PATH = re.compile(r"""["']/contact(?=["'/?\s]|$)""")


def boundary_pattern():
    parts = [TEMPLATE_ROOT, DEMO_SITE]
    for source in REPLACED_SOURCES:
        # Ohne führendes src/: auch 'resources', 'templates' trifft.
        tail = source.split("/", 1)[1]
        parts.append(re.escape(tail) + END)
    return re.compile("|".join(parts))


def joined_segments(text):
    flat = text.replace("\n", " ")
    flat = re.sub(r"""["']\s*[,/]\s*["']""", "/", flat)
    return re.sub(r"""["']\s*\.\s*["']""", "", flat)


def scaffold_files():
    listed = subprocess.run(
        [
            "git",
            "ls-files",
            "--cached",
            "--others",
            "--exclude-standard",
        ],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=True,
    ).stdout.split()
    for rel in sorted(set(listed)):
        top = rel.split("/", 1)[0]
        if rel in PACKAGE_FILES:
            yield rel
            continue
        if top not in ("src", "scripts", "bin", "tools", "public"):
            continue
        if rel.startswith("src/resources/pipeline-config/"):
            continue
        if top in ("bin", "scripts") or rel.endswith(
            EXECUTABLE_SUFFIXES
        ):
            yield rel


def first_match(pattern, text):
    """Treffer im Text oder in seinen zusammengesetzten Segmenten."""
    for candidate in (text, joined_segments(text)):
        match = pattern.search(candidate)
        if match:
            return match
    return None


class ScaffoldBoundaryTest(unittest.TestCase):
    def test_pattern_finds_literal_and_joined(self):
        pattern = boundary_pattern()
        samples = [
            "cp -r " + SAMPLE_ROOT + "/fixtures .",
            "Path::join($r, 'src', 'resources', 'templates')",
            "$r . '/src' . '/resources/nav.yaml'",
            'os.path.join(root, "src", "resources", "build", "assets")',
            "use src/Http/Cv/CvContent.php",
        ]
        for sample in samples:
            with self.subTest(sample=sample):
                self.assertTrue(pattern.search(joined_segments(sample)))
        self.assertIsNone(pattern.search("public/js/cv/tag-breite.js"))

    def test_pattern_finds_template_root_and_demo_site_folder(self):
        pattern = boundary_pattern()
        samples = [
            f"site.py {SAMPLE_ROOT}/demo-site build dev",
            "os.path.join(root, 'vorlagen', 'beispiel')",
            "SITE=demo-site",
            "cd demo-site/",
        ]
        for sample in samples:
            with self.subTest(sample=sample):
                self.assertTrue(first_match(pattern, sample))
        self.assertIsNone(
            first_match(
                pattern, 'list="pipeline-config/demo-sites.txt"'
            )
        )
        self.assertIsNone(
            pattern.search(joined_segments("'resources', 'schemas'"))
        )

    def test_contact_pattern_finds_path_not_module_name(self):
        samples = [
            "$app->group('/contact', function ($group) {",
            '$url = "/contact?lang=de";',
            "$path = '/contact/';",
        ]
        for sample in samples:
            with self.subTest(sample=sample):
                self.assertTrue(first_match(CONTACT_PATH, sample))
        allowed = [
            '"@generated/contact/{$lang}.twig"',
            "->setName('contact.form')",
            "'contact_post_' . $ipHash",
            "'contact.schema.json'",
        ]
        for sample in allowed:
            with self.subTest(sample=sample):
                self.assertIsNone(first_match(CONTACT_PATH, sample))

    def test_scaffold_names_no_contact_path(self):
        findings = []
        for rel in scaffold_files():
            path = ROOT / rel
            if not path.is_file():
                continue
            text = path.read_text(encoding="utf-8", errors="replace")
            match = first_match(CONTACT_PATH, text)
            if match:
                findings.append(f"{rel}: {match.group(0)}")
        self.assertEqual([], findings)

    def test_public_entry_point_is_scanned(self):
        self.assertIn(
            "src/resources/project-public/index.php",
            list(scaffold_files()),
        )

    def test_scaffold_names_no_template_paths(self):
        pattern = boundary_pattern()
        findings = []
        count = 0
        for rel in scaffold_files():
            path = ROOT / rel
            if not path.is_file():
                continue
            count += 1
            text = path.read_text(encoding="utf-8", errors="replace")
            match = first_match(pattern, text)
            if match:
                findings.append(f"{rel}: {match.group(0)}")
        self.assertGreater(count, 50)
        self.assertEqual([], findings)


if __name__ == "__main__":
    unittest.main()
