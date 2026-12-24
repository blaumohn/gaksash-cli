"""Die Skripte unter readme-scripts nennen nur Pfade und Seiten der
Testvorlage des Gerüsts (tests/vorlage), keine Seiten einer
Nutzer-Vorlage."""

import re
import unittest
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[2]
SCRIPT_DIRS = (ROOT / "readme-scripts", ROOT / "readme-scripts" / "en")
SITE = ROOT / "tests" / "vorlage" / "build" / "site.yaml"
URL = re.compile(r"https?://127\.0\.0\.1:\d+(/[^\s\"'?#)>`]*)")
# Alte Namen stückweise geschrieben, damit die Prüfung der alten Namen
# (s1b.sh) diese Datei nicht selbst trifft.
OLD_NAMES = re.compile(
    "|".join(
        ("kar" + "riere", "hand" + "werk", "leben" + "slauf",
         "vorlagen/", "/c" + r"v\b")
    ),
    re.IGNORECASE,
)


def allowed_paths():
    """Seitenwege und Modulwege der Testvorlage als Muster."""
    site = yaml.safe_load(SITE.read_text(encoding="utf-8"))
    paths = [page["path"] for page in site["pages"]]
    paths += [module["path"] for module in site["modules"]]
    patterns = [re.compile(r"/")]
    for path in paths:
        regex = re.sub(
            r"\\\{[a-z]+\\\}", r"[^/]+", re.escape(path)
        )
        patterns.append(re.compile(regex + r"(/.*)?"))
    return patterns


class ReadmeScriptsTest(unittest.TestCase):
    def scripts(self):
        found = []
        for folder in SCRIPT_DIRS:
            found += folder.glob("*.sh")
        self.assertTrue(found)
        return found

    def test_urls_nur_seiten_der_testvorlage(self):
        patterns = allowed_paths()
        for script in self.scripts():
            text = script.read_text(encoding="utf-8")
            for path in URL.findall(text):
                with self.subTest(script=str(script), path=path):
                    self.assertTrue(
                        any(p.fullmatch(path) for p in patterns),
                        f"{path} nicht in {SITE.relative_to(ROOT)}",
                    )

    def test_private_ansicht_und_kontakt(self):
        for folder in SCRIPT_DIRS:
            text = (folder / "2-private-ansicht.sh").read_text(
                encoding="utf-8"
            )
            self.assertIn("/privat?token=", text)
            self.assertIn("/kontakt", text)

    def test_keine_namen_einer_nutzer_vorlage(self):
        for script in self.scripts():
            text = script.read_text(encoding="utf-8")
            with self.subTest(script=str(script)):
                self.assertIsNone(OLD_NAMES.search(text))


if __name__ == "__main__":
    unittest.main()
