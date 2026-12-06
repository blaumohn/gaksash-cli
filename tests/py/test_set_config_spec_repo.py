"""scripts/set-config-spec-repo.py: Quelle der Bibliothek wählen.

Das echte Skript läuft als Unterprozess mit cwd in einem Temp-Ordner
mit eigener composer.json. HOME und XDG_CONFIG_HOME setzt jeder Test
selbst; Composer ersetzt ein Skript vorn im PATH, das seine Argumente
protokolliert. Kein Netz, kein echtes Composer, die composer.json des
Repos wird nie geöffnet.
"""

import json
import os
import re
import subprocess
import sys
from dataclasses import dataclass
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "scripts/set-config-spec-repo.py"
EXAMPLE = ROOT / "scripts/config-spec-repos.example.json"
PACKAGE = "pipeline-config-spec/lib"
RUNTIME = "blaumohn/gaksash-runtime"
LIST_REL = Path("shared-hosting-site-toolkit/config-spec-repos.json")

SOURCES = {
    "entry": [
        {
            "desc": "Lokal",
            "composer": {
                "require": {PACKAGE: "@dev"},
                "repositories": [{"type": "path", "url": "../lib"}],
            },
        },
        {
            "desc": "Fern",
            "composer": {
                "require": {PACKAGE: "dev-x@dev"},
                "repositories": [
                    {"type": "vcs", "url": "https://example.org/x"}
                ],
            },
        },
    ]
}
TWO_PACKAGES = {
    "entry": [
        {
            "desc": "Bibliothek und Laufzeit",
            "composer": {
                "require": {PACKAGE: "@dev", RUNTIME: "@dev"},
                "repositories": [
                    {"type": "path", "url": "../lib"},
                    {"type": "path", "url": "../runtime"},
                ],
            },
        }
    ]
}
COMPOSER = {
    "name": "test/app",
    "require": {"php": "^8.2", PACKAGE: "dev-main@dev"},
    "repositories": [{"type": "vcs", "url": "https://example.org/alt"}],
}
FAKE_COMPOSER = """#!/bin/sh
echo "$@" >> "$FAKE_COMPOSER_LOG"
exit "${FAKE_COMPOSER_EXIT:-0}"
"""


@dataclass
class Sandbox:
    root: Path
    home: Path
    xdg: Path
    project: Path
    env: dict

    @property
    def composer_json(self):
        return self.project / "composer.json"

    @property
    def log(self):
        return self.root / "composer.log"

    def write_sources(self, path, data=None):
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(json.dumps(data or SOURCES), encoding="utf-8")
        return path

    def run(self, *args, stdin=None):
        return subprocess.run(
            [sys.executable, str(SCRIPT), *map(str, args)],
            cwd=self.project,
            env=self.env,
            input=stdin,
            capture_output=True,
            text=True,
            timeout=60,
            check=False,
        )

    def composer_data(self):
        return json.loads(
            self.composer_json.read_text(encoding="utf-8")
        )

    def composer_calls(self):
        if not self.log.exists():
            return []
        return self.log.read_text(encoding="utf-8").splitlines()


@pytest.fixture(name="box")
def fixture_box(tmp_path):
    home = tmp_path / "home"
    project = tmp_path / "project"
    fake_bin = tmp_path / "bin"
    for folder in (home, project, fake_bin):
        folder.mkdir()
    (project / "composer.json").write_text(
        json.dumps(COMPOSER, indent=2) + "\n", encoding="utf-8"
    )
    fake = fake_bin / "composer"
    fake.write_text(FAKE_COMPOSER, encoding="utf-8")
    fake.chmod(0o755)
    env = {
        key: value
        for key, value in os.environ.items()
        if key != "XDG_CONFIG_HOME"
    }
    env["HOME"] = str(home)
    env["PATH"] = f"{fake_bin}{os.pathsep}{env.get('PATH', '')}"
    env["FAKE_COMPOSER_LOG"] = str(tmp_path / "composer.log")
    env["XDG_CONFIG_HOME"] = str(tmp_path / "xdg")
    return Sandbox(tmp_path, home, tmp_path / "xdg", project, env)


def xdg_list(box):
    return box.write_sources(box.xdg / LIST_REL)


def assert_untouched(box, result):
    assert result.returncode == 1
    assert result.stderr.strip()
    assert "Traceback" not in result.stderr
    assert box.composer_data() == COMPOSER
    assert box.composer_calls() == []


def test_entry_no_install_patches(box):
    xdg_list(box)
    result = box.run("--entry", "2", "--no-install")
    assert result.returncode == 0, result.stderr
    data = box.composer_data()
    second = SOURCES["entry"][1]["composer"]
    assert data["require"][PACKAGE] == "dev-x@dev"
    assert data["repositories"] == second["repositories"]
    assert box.composer_calls() == [f"update --no-install {PACKAGE}"]
    assert "OK: " in result.stdout
    assert "Fern" in result.stdout


def test_patch_keeps_other_packages(box):
    xdg_list(box)
    result = box.run("--entry", "1", "--no-update")
    assert result.returncode == 0, result.stderr
    require = box.composer_data()["require"]
    assert require == {"php": "^8.2", PACKAGE: "@dev"}
    assert box.composer_json.read_text(encoding="utf-8").endswith("}\n")


def test_reads_list_from_xdg_config(box):
    xdg_list(box)
    box.write_sources(
        box.home / ".config" / LIST_REL,
        {"entry": [SOURCES["entry"][1]]},
    )
    result = box.run("--entry", "1", "--no-update")
    assert result.returncode == 0, result.stderr
    assert box.composer_data()["require"][PACKAGE] == "@dev"


@pytest.mark.parametrize("xdg", [None, "", "relativ/xdg"])
def test_falls_back_to_home_config(box, xdg):
    if xdg is None:
        del box.env["XDG_CONFIG_HOME"]
    else:
        box.env["XDG_CONFIG_HOME"] = xdg
    box.write_sources(box.home / ".config" / LIST_REL)
    result = box.run("--entry", "1", "--no-update")
    assert result.returncode == 0, result.stderr
    assert box.composer_data()["repositories"][0]["type"] == "path"


def test_list_argument_wins_over_xdg(box):
    xdg_list(box)
    own = box.write_sources(
        box.root / "eigene.json", {"entry": [SOURCES["entry"][1]]}
    )
    result = box.run(own, "--entry", "1", "--no-update")
    assert result.returncode == 0, result.stderr
    assert box.composer_data()["require"][PACKAGE] == "dev-x@dev"


def test_list_argument_expands_tilde(box):
    box.write_sources(box.home / "quellen.json")
    result = box.run("~/quellen.json", "--entry", "2", "--no-update")
    assert result.returncode == 0, result.stderr
    assert box.composer_data()["require"][PACKAGE] == "dev-x@dev"


def test_no_update_skips_composer(box):
    xdg_list(box)
    result = box.run("--entry", "2", "--no-update")
    assert result.returncode == 0, result.stderr
    assert box.composer_data()["require"][PACKAGE] == "dev-x@dev"
    assert box.composer_calls() == []


def test_default_runs_full_update(box):
    xdg_list(box)
    result = box.run("--entry", "1")
    assert result.returncode == 0, result.stderr
    assert box.composer_calls() == [f"update {PACKAGE}"]


def test_verbosity_is_passed_to_composer(box):
    xdg_list(box)
    result = box.run("--entry", "1", "--no-install", "-vv")
    assert result.returncode == 0, result.stderr
    assert box.composer_calls() == [
        f"update --no-install {PACKAGE} -vv"
    ]


def test_no_install_excludes_no_update(box):
    xdg_list(box)
    result = box.run("--entry", "1", "--no-install", "--no-update")
    assert result.returncode != 0
    assert box.composer_data() == COMPOSER
    assert box.composer_calls() == []


def test_choice_from_stdin(box):
    xdg_list(box)
    result = box.run("--no-update", stdin="2\n")
    assert result.returncode == 0, result.stderr
    assert "1) Lokal" in result.stdout
    assert "2) Fern" in result.stdout
    assert box.composer_data()["require"][PACKAGE] == "dev-x@dev"


def test_invalid_stdin_asks_again(box):
    xdg_list(box)
    result = box.run("--no-update", stdin="x\n9\n1\n")
    assert result.returncode == 0, result.stderr
    assert result.stdout.count("Ungültige Auswahl") == 2
    assert box.composer_data()["require"][PACKAGE] == "@dev"


def test_eof_on_stdin_fails_without_traceback(box):
    xdg_list(box)
    assert_untouched(box, box.run(stdin=""))


def test_example_is_accepted(box):
    result = box.run(EXAMPLE, "--entry", "1", "--no-update")
    assert result.returncode == 0, result.stderr
    data = box.composer_data()
    assert data["require"] == {"php": "^8.2", PACKAGE: "@dev"}
    assert data["repositories"][0]["type"] == "path"


def test_example_has_no_machine_paths():
    text = EXAMPLE.read_text(encoding="utf-8")
    entries = json.loads(text)["entry"]
    repos = [
        repo
        for entry in entries
        for repo in entry["composer"]["repositories"]
    ]
    assert {repo["type"] for repo in repos} == {"path", "vcs"}
    assert "~" not in text
    assert not re.search(r"/(Users|home|root)/", text)
    for repo in repos:
        assert not repo["url"].startswith("/")


def test_entry_sets_several_packages(box):
    box.write_sources(box.xdg / LIST_REL, TWO_PACKAGES)
    result = box.run("--entry", "1", "--no-install")
    assert result.returncode == 0, result.stderr
    data = box.composer_data()
    patch = TWO_PACKAGES["entry"][0]["composer"]
    assert data["require"] == {
        "php": "^8.2",
        PACKAGE: "@dev",
        RUNTIME: "@dev",
    }
    assert data["repositories"] == patch["repositories"]
    assert box.composer_calls() == [
        f"update --no-install {PACKAGE} {RUNTIME}"
    ]
    assert f"Pakete: {PACKAGE}, {RUNTIME}" in result.stdout


def test_full_update_names_all_packages(box):
    box.write_sources(box.xdg / LIST_REL, TWO_PACKAGES)
    result = box.run("--entry", "1", "-v")
    assert result.returncode == 0, result.stderr
    assert box.composer_calls() == [f"update {PACKAGE} {RUNTIME} -v"]


def test_example_sets_lib_and_runtime(box):
    result = box.run(EXAMPLE, "--entry", "3", "--no-install")
    assert result.returncode == 0, result.stderr
    data = box.composer_data()
    assert data["require"] == {
        "php": "^8.2",
        PACKAGE: "@dev",
        RUNTIME: "@dev",
    }
    assert [repo["url"] for repo in data["repositories"]] == [
        "../pipeline-config-spec-php",
        "../gaksash-runtime",
    ]
    assert box.composer_calls() == [
        f"update --no-install {PACKAGE} {RUNTIME}"
    ]


def test_missing_list_names_path_and_example(box):
    result = box.run("--entry", "1")
    assert_untouched(box, result)
    assert str(box.xdg / LIST_REL) in result.stderr
    assert "config-spec-repos.example.json" in result.stderr


@pytest.mark.parametrize("entry", ["0", "3", "x", "-1"])
def test_entry_out_of_range_fails(box, entry):
    xdg_list(box)
    result = box.run(f"--entry={entry}", "--no-install")
    assert_untouched(box, result)
    assert "2 Einträge" in result.stderr


@pytest.mark.parametrize(
    "content",
    [
        "{kein json",
        "{}",
        '{"entry": []}',
        '{"entry": {"desc": "x"}}',
        '{"entry": [{"desc": "ohne composer"}]}',
        '{"entry": [{"composer": {"repositories": []}}]}',
    ],
)
def test_invalid_list_fails(box, content):
    path = box.xdg / LIST_REL
    path.parent.mkdir(parents=True)
    path.write_text(content, encoding="utf-8")
    assert_untouched(box, box.run("--entry", "1"))


def test_missing_composer_json_fails(box):
    xdg_list(box)
    box.composer_json.unlink()
    result = box.run("--entry", "1")
    assert result.returncode == 1
    assert str(box.composer_json) in result.stderr
    assert box.composer_calls() == []


def test_composer_failure_fails(box):
    xdg_list(box)
    box.env["FAKE_COMPOSER_EXIT"] = "3"
    result = box.run("--entry", "1")
    assert result.returncode == 1
    assert "composer update fehlgeschlagen" in result.stderr
    assert "Traceback" not in result.stderr
    assert box.composer_calls() == [f"update {PACKAGE}"]


def test_script_is_executable_stdlib_only():
    assert SCRIPT.read_text(encoding="utf-8").startswith(
        "#!/usr/bin/env python3\n"
    )
    assert os.access(SCRIPT, os.X_OK)
    imports = re.findall(
        r"^(?:from|import) (\w+)",
        SCRIPT.read_text(encoding="utf-8"),
        re.MULTILINE,
    )
    assert set(imports) <= set(sys.stdlib_module_names) | {"__future__"}
