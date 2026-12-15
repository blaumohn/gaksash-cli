"""Wurzeln der Shell-Skripte: Paket (PACKAGE_ROOT) und Arbeitsordner.

Skripte und Ressourcen kommen aus der Paketwurzel
(scripts/package_root.sh, Ort der Skripte), Daten aus dem
Arbeitsordner. Die Tests kopieren bin/ und scripts/ in einen
Paket-Ordner außerhalb des Arbeitsordners, wie unter
vendor/<cli-paket>/ eines Projekts; ohne Docker und ohne echten
CI-Lauf.
"""

import json
import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]

# Shell-Skripte unter bin/ und scripts/ (Prüfumfang von Kriterium 2).
SHELL_SCRIPTS = sorted(
    [ROOT / "bin/ci", ROOT / "bin/cd", ROOT / "bin/content-vorbereiten"]
    + list((ROOT / "scripts").glob("*.sh"))
    + list((ROOT / "scripts/hooks").iterdir())
)

# Paketpfad relativ zum Arbeitsordner: scripts/, bin/, src/ oder tests/
# ohne vorangestellten Ordner oder Variable.
REL = r"""["']?(?:\./)?(?:scripts|bin|src|tests)/"""
# Laden per . oder source, Aufruf per Interpreter oder site_python, und
# jede Nennung einer Skript-Datei des Pakets als eigenes Wort.
FORBIDDEN = [
    re.compile(r"(?:^|[\s;&|(])(?:\.|source)\s+" + REL),
    re.compile(
        r"(?:^|[\s;&|(])(?:\S*/)?(?:sh|bash|python3?|php|node)\s+" + REL
    ),
    re.compile(r"site_python\)\"?\s+" + REL),
    re.compile(
        r"(?:^|\s)" + REL + r"[\w./-]*\.(?:sh|py|php|mjs)\b"
    ),
]
# Paketrelativ und damit zulässig: bin/cli python löst den Skriptpfad
# gegen seine eigene Paketwurzel auf (PythonRunner), package_file und
# require_package_file gegen PACKAGE_ROOT.
PACKAGE_RELATIVE = re.compile(
    r"cli\s+python\b|\bsite_cli\s+\S+\s+python\b"
    r"|\b(?:require_)?package_file\s"
)


def logical_lines(text):
    """Zeilen ohne Kommentare, Fortsetzungen mit \\ zusammengefügt."""
    lines, pending = [], ""
    for raw in text.splitlines():
        line = raw.strip()
        if not pending and (not line or line.startswith("#")):
            continue
        if line.endswith("\\"):
            pending += line[:-1] + " "
            continue
        lines.append(pending + line)
        pending = ""
    if pending:
        lines.append(pending)
    return lines


def offending_lines(text):
    """Logische Zeilen, die ein Paket-Skript relativ zum Arbeitsordner
    laden oder aufrufen."""
    found = []
    for line in logical_lines(text):
        if line.startswith(("echo ", "printf ")):
            continue
        if PACKAGE_RELATIVE.search(line):
            continue
        if any(pattern.search(line) for pattern in FORBIDDEN):
            found.append(line)
    return found


def make_package(base):
    """Kopie von bin/ und scripts/ als Paket-Ordner, mit eigener
    Slot-.htaccess und eigenen Daten, die nicht gelesen werden
    dürfen."""
    package = base / "vendor/probe/cli-paket"
    package.parent.mkdir(parents=True)
    ignore = shutil.ignore_patterns("__pycache__")
    shutil.copytree(
        ROOT / "scripts", package / "scripts", ignore=ignore
    )
    shutil.copytree(ROOT / "bin", package / "bin")
    slot = package / "src/resources/deploy-root/app-slot/var"
    slot.mkdir(parents=True)
    write(slot / ".htaccess", "paket-htaccess\n")
    write_config(package, "aus-dem-paket")
    lists = package / "pipeline-config"
    lists.mkdir()
    write(lists / "demo-sites.txt", "paket/site\n")
    return package


def make_project(base):
    """Arbeitsordner eines Projekts ohne bin/ und scripts/."""
    project = base / "projekt"
    write_config(project, "vorlagen/probe")
    site = project / "vorlagen/probe/site"
    site.mkdir(parents=True)
    write(site / "dev.yaml", "SITE_NAME: Probe\n")
    lists = project / "pipeline-config"
    lists.mkdir()
    write(lists / "demo-sites.txt", "# Probe\nvorlagen/probe/site\n")
    return project


def write(path, text):
    path.write_text(text, encoding="utf-8")


def write_config(root, template_path):
    config = root / "var/config/config.json"
    config.parent.mkdir(parents=True)
    config.write_text(
        json.dumps({"values": {"TEMPLATE_PATH": template_path}}),
        encoding="utf-8",
    )


def bash(script, cwd, *args, env=None):
    base_env = {
        key: value
        for key, value in os.environ.items()
        if key not in ("APP_PROJECT_ROOT", "PACKAGE_ROOT", "PIPELINE")
    }
    return subprocess.run(
        ["bash", "-c", script, "_", *args],
        cwd=cwd,
        env={**base_env, **(env or {})},
        capture_output=True,
        text=True,
        check=False,
    )


class TempDirs(unittest.TestCase):
    def setUp(self):
        base = Path(tempfile.mkdtemp(prefix="paketwurzel-")).resolve()
        self.addCleanup(shutil.rmtree, base, ignore_errors=True)
        self.base = base
        self.package = make_package(base)
        self.project = make_project(base)
        self.lib = self.package / "scripts/pipeline_lib.sh"


class PackageElsewhereTest(TempDirs):
    """Kriterium 1: pipeline_lib.sh lädt alle Teilskripte aus dem Paket
    und liest Daten aus dem Arbeitsordner."""

    def test_teilskripte_aus_dem_paket(self):
        result = bash(
            'set -euo pipefail; . "$1"\n'
            'printf "root=%s\\n" "$PACKAGE_ROOT"\n'
            "declare -F run_step pipeline_report_start package_npm "
            "with_dev_server require_package_file\n",
            self.project,
            str(self.lib),
        )

        self.assertEqual(0, result.returncode, result.stderr)
        lines = result.stdout.splitlines()
        self.assertEqual(f"root={self.package}", lines[0])
        self.assertEqual(
            [
                "run_step",
                "pipeline_report_start",
                "package_npm",
                "with_dev_server",
                "require_package_file",
            ],
            lines[1:],
        )

    def test_daten_aus_dem_arbeitsordner(self):
        result = bash(
            'set -euo pipefail; . "$1"\n'
            "compiled_template_path; echo\n"
            "demo_sites\n"
            "PIPELINE=dev load_demo_sites\n"
            'printf "%s\\n" "${DEMO_SITES[@]}"\n',
            self.project,
            str(self.lib),
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            [
                "vorlagen/probe",
                "vorlagen/probe/site",
                "vorlagen/probe/site",
            ],
            result.stdout.splitlines(),
        )

    def test_ressource_aus_dem_paket(self):
        result = bash(
            'set -euo pipefail; . "$1"\n'
            "copy_slot_htaccess var slot.htaccess\n",
            self.project,
            str(self.lib),
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            "paket-htaccess\n",
            (self.project / "slot.htaccess").read_text(
                encoding="utf-8"
            ),
        )

    def test_site_py_und_cli_des_pakets(self):
        fake = self.base / "fake-bin"
        fake.mkdir()
        php = fake / "php"
        write(
            php,
            "#!/bin/sh\n"
            'printf "php %s|%s\\n" "$APP_PROJECT_ROOT" "$*"\n',
        )
        php.chmod(0o755)

        result = bash(
            'set -euo pipefail; . "$1"\n'
            "site_python() { printf 'echo\\n'; }\n"
            "site_cli vorlagen/probe/site build dev\n"
            'PATH="$2:$PATH" site_cli "" build dev\n',
            self.project,
            str(self.lib),
            str(fake),
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            [
                f"{self.package}/scripts/site.py vorlagen/probe/site "
                "build dev",
                f"php {self.project}|{self.package}/bin/cli build dev",
            ],
            result.stdout.splitlines(),
        )

    def test_bin_cd_laedt_aus_dem_paket(self):
        # Ohne PIPELINE endet bin/cd nach dem Laden bei
        # require_nonempty.
        result = bash(
            'bash "$1" < /dev/null',
            self.project,
            str(self.package / "bin/cd"),
        )

        self.assertEqual(1, result.returncode)
        self.assertIn("PIPELINE leer oder nicht gesetzt", result.stderr)
        self.assertNotIn("fehlt", result.stderr.replace("leer", ""))


class MissingPackageFileTest(TempDirs):
    """Kriterium 5: Fehlt eine Paket-Datei unter PACKAGE_ROOT, endet das
    Skript mit Exit ungleich 0 und nennt den Pfad."""

    def assert_missing(self, result, path):
        self.assertNotEqual(0, result.returncode)
        self.assertIn(str(path), result.stderr)
        self.assertNotIn("weiter", result.stdout)

    def test_teilskript_fehlt_beim_laden(self):
        for name in ["pipeline_output.sh", "web_checks.sh"]:
            for prefix in ["", "set -e; "]:
                with self.subTest(name=name, prefix=prefix):
                    missing = self.package / "scripts" / name
                    saved = missing.read_bytes()
                    missing.unlink()
                    self.addCleanup(missing.write_bytes, saved)

                    result = bash(
                        prefix + '. "$1"; echo weiter\n',
                        self.project,
                        str(self.lib),
                    )

                    self.assert_missing(result, missing)
                    missing.write_bytes(saved)

    def test_site_py_fehlt(self):
        missing = self.package / "scripts/site.py"
        missing.unlink()

        result = bash(
            '. "$1"\n'
            "site_python() { printf 'echo\\n'; }\n"
            "site_cli vorlagen/probe/site build dev || exit\n"
            "echo weiter\n",
            self.project,
            str(self.lib),
        )

        self.assert_missing(result, missing)

    def test_slot_htaccess_fehlt(self):
        missing = (
            self.package
            / "src/resources/deploy-root/app-slot/var/.htaccess"
        )
        missing.unlink()

        result = bash(
            '. "$1"; copy_slot_htaccess var slot.htaccess || exit\n'
            "echo weiter\n",
            self.project,
            str(self.lib),
        )

        self.assert_missing(result, missing)
        self.assertFalse((self.project / "slot.htaccess").exists())

    def test_bin_cd_ohne_pipeline_lib(self):
        missing = self.package / "scripts/pipeline_lib.sh"
        missing.unlink()

        result = bash(
            'bash "$1" < /dev/null; echo "rc=$?"',
            self.project,
            str(self.package / "bin/cd"),
            env={"PIPELINE": "dev"},
        )

        self.assertIn(str(missing), result.stderr)
        self.assertEqual("rc=1", result.stdout.strip())


class NoWorkdirRelativeLoadTest(unittest.TestCase):
    """Kriterium 2: Kein Skript unter bin/ und scripts/ lädt ein anderes
    Skript des Pakets über einen Pfad relativ zum Arbeitsordner."""

    def test_skripte_ohne_relative_paketpfade(self):
        self.assertIn(ROOT / "scripts/pipeline_lib.sh", SHELL_SCRIPTS)
        found = {
            str(path.relative_to(ROOT)): offending_lines(
                path.read_text(encoding="utf-8")
            )
            for path in SHELL_SCRIPTS
        }

        self.assertEqual({}, {k: v for k, v in found.items() if v})

    def test_suche_erkennt_relative_ladewege(self):
        samples = [
            ". scripts/pipeline_output.sh",
            "source scripts/web_checks.sh",
            "  . ./scripts/x.sh",
            '.venv/bin/python scripts/site-paths.py "$1"',
            '"$(site_python)" scripts/site.py "$site" "$@"',
            'sh scripts/validate-commit-msg.sh "$1"',
            'php -S "0.0.0.0:${port}" \\\n  -t "$docroot" \\\n'
            "  scripts/php-dev-server-router.php \\\n  > log &",
            "node scripts/template-css.mjs build x",
        ]
        for sample in samples:
            with self.subTest(sample=sample):
                self.assertNotEqual([], offending_lines(sample))

    def test_suche_laesst_paketwege_zu(self):
        samples = [
            '. "$PACKAGE_ROOT/scripts/pipeline_output.sh"',
            '. "$(dirname "${BASH_SOURCE[0]}")/package_root.sh"',
            'pipeline_cli python "$PIPELINE" --phase deploy '
            "scripts/sftp-deploy.py",
            'cli python "$PIPELINE" --phase runtime -- \\\n'
            "  tests/ci/smtp-smoke.py --ci-ca-cert",
            'echo "bin/ci: unbekannter Testfall" >&2',
            "# . scripts/kommentar.sh",
            "require_package_file scripts/web_checks.sh",
            'site_py="$(package_file scripts/site.py)" || return 1',
            'cp -a "$template_path/build/site.yaml" "$deploy_dir/"',
        ]
        for sample in samples:
            with self.subTest(sample=sample):
                self.assertEqual([], offending_lines(sample))


if __name__ == "__main__":
    unittest.main()
