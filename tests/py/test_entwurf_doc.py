import re
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
DOC_PATH = REPO_ROOT / "docs" / "entwurf.de.md"

CONTRACT_IDS = ("V1", "V2", "V3", "V4", "V5", "V6")
ALLOWED_STATES = ("gebaut", "implizit", "fehlt")
EXCLUDED_PREFIXES = (
    "vendor/",
    "var/",
    ".venv/",
    "node_modules/",
    ".local/",
)
# Ordner außerhalb des Gerüsts: Pfade darunter prüft der Test nur,
# wenn der Ordner im Repo liegt (Monorepo); sonst gehören sie nicht
# zur Gerüst-Suite.
EXTERNAL_PREFIXES = ("vorlagen/",)
# Laufzeit als Composer-Paket: Ein im Repo fehlender Pfad gilt, wenn er
# im Paket unter demselben Pfad liegt.
LAUFZEIT_PAKET_DIR = "vendor/blaumohn/gaksash-runtime"
PATH_SUFFIXES = (".php", ".py", ".yaml", ".json", ".md")

HEADING_RE = re.compile(r"^(#{2,3}) (.+?)\s*$", re.MULTILINE)
CODE_SPAN_RE = re.compile(r"`([^`\n]+)`")
STATE_RE = re.compile(r"^\s*-\s*Stand:\s*([^\s,;.]*)", re.MULTILINE)
BELEG_RE = re.compile(r"^\s*-\s*Beleg:", re.MULTILINE)


def split_sections(text):
    """Return (heading, body) pairs for every ## and ### heading."""
    matches = list(HEADING_RE.finditer(text))
    sections = []
    for index, match in enumerate(matches):
        end = (
            matches[index + 1].start()
            if index + 1 < len(matches)
            else len(text)
        )
        sections.append((match.group(2), text[match.end() : end]))
    return sections


def parse_contracts(text):
    """Return {contract_id: [body, ...]} for every ### Vn heading."""
    contracts = {}
    for heading, body in split_sections(text):
        match = re.match(r"(V\d+)\b", heading)
        if match:
            contracts.setdefault(match.group(1), []).append(body)
    return contracts


def is_path(token):
    return "/" in token or token.endswith(PATH_SUFFIXES)


def extract_paths(text):
    return [
        token for token in CODE_SPAN_RE.findall(text) if is_path(token)
    ]


def section_body(text, title):
    for heading, body in split_sections(text):
        if heading == title:
            return body
    return None


def contract_problems(text):
    problems = []
    contracts = parse_contracts(text)
    for contract_id in CONTRACT_IDS:
        bodies = contracts.get(contract_id, [])
        if len(bodies) != 1:
            problems.append(
                f"{contract_id}: Abschnitt {len(bodies)}-mal statt "
                "genau einmal"
            )
            continue
        body = bodies[0]
        states = STATE_RE.findall(body)
        if len(states) != 1 or states[0] not in ALLOWED_STATES:
            problems.append(
                f"{contract_id}: Stand fehlt oder ungültig ({states}), "
                f"erlaubt: {ALLOWED_STATES}"
            )
        if not BELEG_RE.search(body):
            problems.append(f"{contract_id}: Beleg fehlt")
    return problems


def open_section_problems(text):
    open_body = section_body(text, "Offen")
    if open_body is None:
        return ["Abschnitt ## Offen fehlt"]
    problems = []
    for contract_id, bodies in parse_contracts(text).items():
        body = "".join(bodies)
        states = STATE_RE.findall(body)
        needs_entry = "Test: offen" in body or "fehlt" in states
        listed = re.search(rf"\b{contract_id}\b", open_body)
        if needs_entry and not listed:
            problems.append(
                f"{contract_id}: Test offen oder Stand fehlt, "
                "aber nicht unter ## Offen"
            )
    return problems


def path_problems(text, root):
    first = HEADING_RE.search(text)
    intro = text[: first.start()] if first else text
    problems = []
    sections = [("(Einleitung)", intro)] + split_sections(text)
    for heading, body in sections:
        for path in extract_paths(body):
            problems.extend(check_path(path, heading, root))
    return problems


def check_path(path, heading, root):
    if path.startswith(EXCLUDED_PREFIXES):
        return [
            f"{heading}: Pfad {path} liegt unter einem "
            f"ausgeschlossenen Präfix {EXCLUDED_PREFIXES}"
        ]
    target = root / path
    external = next(
        (p for p in EXTERNAL_PREFIXES if path.startswith(p)), None
    )
    if external and not (root / external).is_dir():
        return []
    package = root / LAUFZEIT_PAKET_DIR / path
    if path.endswith("/"):
        if not (target.is_dir() or package.is_dir()):
            return [f"{heading}: Verzeichnis {path} existiert nicht"]
    elif not (target.is_file() or package.is_file()):
        return [f"{heading}: Datei {path} existiert nicht"]
    return []


def all_problems(text, root):
    return (
        contract_problems(text)
        + open_section_problems(text)
        + path_problems(text, root)
    )


VALID_SAMPLE = """# Entwurf

## Verträge

### V1 Konfiguration

- Regelt: x
- Stand: gebaut
- Beleg:
  - Code: `tests/py/test_entwurf_doc.py`
  - Test: `tests/py/`

### V2 Build → Runtime

- Stand: implizit, kein Vertragstest
- Beleg:
  - Test: offen

### V3 Inhalt

- Stand: gebaut
- Beleg: `src/`

### V4 Site-Definition

- Stand: fehlt als Deklaration
- Beleg:
  - Test: offen

### V5 Deploy

- Stand: gebaut, inhaltsblind
- Beleg: `src/cli/py/deploy/`

### V6 Aufgabenkanal

- Stand: gebaut
- Beleg: `src/cli/py/task/dispatch.py`

## Offen

- V2 und V4
"""


class EntwurfDocTest(unittest.TestCase):
    def test_real_doc_has_no_problems(self):
        text = DOC_PATH.read_text(encoding="utf-8")
        self.assertEqual(all_problems(text, REPO_ROOT), [])

    def test_real_doc_names_paths(self):
        text = DOC_PATH.read_text(encoding="utf-8")
        for contract_id, bodies in parse_contracts(text).items():
            self.assertTrue(
                extract_paths(bodies[0]),
                f"{contract_id}: kein Belegpfad",
            )


class EntwurfDocCheckTest(unittest.TestCase):
    def test_valid_sample_passes(self):
        self.assertEqual(all_problems(VALID_SAMPLE, REPO_ROOT), [])

    def test_missing_path_names_path_and_section(self):
        text = VALID_SAMPLE.replace("`src/`", "`src/gibt-es-nicht.php`")
        problems = all_problems(text, REPO_ROOT)
        self.assertEqual(len(problems), 1)
        self.assertIn("src/gibt-es-nicht.php", problems[0])
        self.assertIn("V3 Inhalt", problems[0])

    def test_missing_directory_fails(self):
        text = VALID_SAMPLE.replace("`src/`", "`src/gibt-es-nicht/`")
        problems = all_problems(text, REPO_ROOT)
        self.assertEqual(len(problems), 1)
        self.assertIn("src/gibt-es-nicht/", problems[0])

    def test_path_only_in_runtime_package_passes(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            package = root / LAUFZEIT_PAKET_DIR
            (package / "src/Http").mkdir(parents=True)
            (package / "src/Http/Routes.php").write_text("<?php\n")

            self.assertEqual(
                check_path("src/Http/Routes.php", "V2", root), []
            )
            self.assertEqual(check_path("src/Http/", "V2", root), [])

    def test_path_in_neither_repo_nor_package_fails(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / LAUFZEIT_PAKET_DIR / "src/Http").mkdir(parents=True)

            for path in ["src/Http/Fehlt.php", "src/Http/Fehlt/"]:
                problems = check_path(path, "V2", root)

                self.assertEqual(len(problems), 1)
                self.assertIn(path, problems[0])

    def test_missing_contract_v4_fails(self):
        start = VALID_SAMPLE.index("### V4")
        end = VALID_SAMPLE.index("### V5")
        text = VALID_SAMPLE[:start] + VALID_SAMPLE[end:]
        problems = contract_problems(text)
        self.assertEqual(len(problems), 1)
        self.assertIn("V4", problems[0])

    def test_duplicate_contract_fails(self):
        text = (
            VALID_SAMPLE
            + "\n### V3 Inhalt\n\n- Stand: gebaut\n- Beleg: `src/`\n"
        )
        problems = contract_problems(text)
        self.assertTrue(
            any(problem.startswith("V3") for problem in problems)
        )

    def test_invalid_state_fails(self):
        text = VALID_SAMPLE.replace(
            "- Stand: gebaut, inhaltsblind", "- Stand: teilweise"
        )
        problems = contract_problems(text)
        self.assertEqual(len(problems), 1)
        self.assertIn("V5", problems[0])

    def test_missing_state_fails(self):
        text = VALID_SAMPLE.replace(
            "- Stand: gebaut, inhaltsblind\n", ""
        )
        problems = contract_problems(text)
        self.assertEqual(len(problems), 1)
        self.assertIn("V5", problems[0])

    def test_missing_beleg_fails(self):
        text = VALID_SAMPLE.replace("- Beleg: `src/cli/py/deploy/`", "")
        problems = contract_problems(text)
        self.assertEqual(len(problems), 1)
        self.assertIn("V5", problems[0])

    def test_excluded_prefixes_fail(self):
        for prefix in EXCLUDED_PREFIXES:
            with self.subTest(prefix=prefix):
                text = VALID_SAMPLE.replace(
                    "`src/`", f"`{prefix}x.php`"
                )
                problems = path_problems(text, REPO_ROOT)
                self.assertEqual(len(problems), 1)
                self.assertIn(f"{prefix}x.php", problems[0])
                self.assertIn("ausgeschlossen", problems[0])

    def test_open_contract_missing_in_offen_fails(self):
        text = VALID_SAMPLE.replace("- V2 und V4", "- V2")
        problems = open_section_problems(text)
        self.assertEqual(len(problems), 1)
        self.assertIn("V4", problems[0])

    def test_extract_paths_follows_path_rule(self):
        text = (
            "`create` `cv_token_*` `a/b` `x.php` `y.md` `dir/` "
            "`Klasse::methode`"
        )
        self.assertEqual(
            extract_paths(text), ["a/b", "x.php", "y.md", "dir/"]
        )


if __name__ == "__main__":
    unittest.main()
