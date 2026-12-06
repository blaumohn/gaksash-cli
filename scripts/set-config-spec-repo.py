#!/usr/bin/env python3
# Dateiname mit Bindestrich wie die übrigen Skripte in scripts/.
# pylint: disable=invalid-name
"""Quelle von pipeline-config-spec/lib in composer.json wählen.

Ein Eintrag darf mehrere Pakete setzen, etwa Bibliothek und Laufzeit
blaumohn/gaksash-runtime über path-Repositories.

Die Liste der Quellen liegt unter
$XDG_CONFIG_HOME/shared-hosting-site-toolkit/config-spec-repos.json
(Rückfall ~/.config, wenn XDG_CONFIG_HOME nicht gesetzt, leer oder
relativ ist). Ein Beispiel liegt in
scripts/config-spec-repos.example.json. Aufruf im Ordner der
composer.json.
"""

from __future__ import annotations

import argparse
import json
import os
import subprocess
import sys
from pathlib import Path
from typing import Any

APP_DIR = "shared-hosting-site-toolkit"
LIST_NAME = "config-spec-repos.json"
EXAMPLE = "scripts/config-spec-repos.example.json"
NO_DESC = "(ohne Beschreibung)"


def main() -> int:
    options = parse_options()
    config_path = resolve_config_path(options.config_path)
    entries = load_entries(config_path)
    choice = choose_entry(entries, options.entry)
    composer_patch = resolve_composer_patch(choice)
    package_names = resolve_package_names(composer_patch)

    composer_path = Path("composer.json").resolve()
    data = load_composer_json(composer_path)
    if apply_patch(data, composer_patch):
        dump_json(composer_path, data)

    print_summary(composer_path, choice, package_names)
    if options.update_mode != "skip":
        run_composer_update(
            package_names, options.update_mode, options.verbosity
        )
    return 0


def parse_options() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Quelle von pipeline-config-spec/lib wählen."
    )
    parser.add_argument(
        "config_path",
        nargs="?",
        default=None,
        help=(
            "Pfad zur JSON-Liste (Standard: $XDG_CONFIG_HOME/"
            f"{APP_DIR}/{LIST_NAME}, sonst ~/.config/{APP_DIR}/"
            f"{LIST_NAME})"
        ),
    )
    parser.add_argument(
        "--entry",
        metavar="N",
        default=None,
        help="N-ten Eintrag (ab 1) ohne Rückfrage wählen",
    )
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument(
        "--no-install",
        action="store_const",
        const="no-install",
        dest="update_mode",
        help="composer update --no-install (nur composer.lock)",
    )
    mode.add_argument(
        "--no-update",
        action="store_const",
        const="skip",
        dest="update_mode",
        help="nur composer.json patchen, kein Composer-Lauf",
    )
    parser.add_argument(
        "-v",
        action="count",
        default=0,
        dest="verbosity",
        help="Ausführliche Ausgabe von Composer (-v, -vv, -vvv)",
    )
    parser.set_defaults(update_mode="full")
    return parser.parse_args()


def resolve_config_path(raw: str | None) -> Path:
    if raw is not None:
        return Path(raw).expanduser().resolve()
    return default_config_dir() / APP_DIR / LIST_NAME


def default_config_dir() -> Path:
    xdg = os.environ.get("XDG_CONFIG_HOME", "")
    if xdg and Path(xdg).is_absolute():
        return Path(xdg)
    return Path.home() / ".config"


def load_entries(path: Path) -> list[Any]:
    data = load_config_json(path)
    if not isinstance(data, dict):
        raise SystemExit(f"JSON-Format in {path}: Objekt erwartet.")
    entries = data.get("entry")
    if entries is None:
        entries = []
    if not isinstance(entries, list):
        raise SystemExit(
            f"JSON-Format in {path}: 'entry' muss eine Liste sein."
        )
    if not entries:
        raise SystemExit(f"Keine Einträge in {path} gefunden.")
    return entries


def load_config_json(path: Path) -> Any:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except FileNotFoundError as exc:
        raise SystemExit(
            f"Liste der Quellen nicht gefunden: {path}\n"
            f"Vorlage: {EXAMPLE}"
        ) from exc
    except (OSError, UnicodeDecodeError) as exc:
        raise SystemExit(f"Liste nicht lesbar: {path}: {exc}") from exc
    except json.JSONDecodeError as exc:
        raise SystemExit(f"Ungültiges JSON in {path}: {exc}") from exc


def load_composer_json(path: Path) -> dict[str, Any]:
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except FileNotFoundError as exc:
        raise SystemExit(f"Datei nicht gefunden: {path}") from exc
    except (OSError, UnicodeDecodeError) as exc:
        raise SystemExit(f"Datei nicht lesbar: {path}: {exc}") from exc
    except json.JSONDecodeError as exc:
        raise SystemExit(f"Ungültiges JSON in {path}: {exc}") from exc
    if not isinstance(data, dict):
        raise SystemExit(f"Ungültiges JSON in {path}: Objekt erwartet.")
    return data


def choose_entry(entries: list[Any], raw: str | None) -> Any:
    if raw is None:
        print_entries(entries)
        return entries[prompt_choice(len(entries))]
    index = parse_choice(raw.strip(), len(entries))
    if index is None:
        raise SystemExit(
            f"Ungültiger Eintrag --entry {raw}: erlaubt ist 1 bis "
            f"{len(entries)} ({len(entries)} Einträge)."
        )
    return entries[index]


def print_entries(entries: list[Any]) -> None:
    print("Wähle eine Konfiguration:")
    for index, entry in enumerate(entries, start=1):
        print(f"{index}) {describe(entry)}")


def describe(entry: Any) -> str:
    if isinstance(entry, dict):
        return str(entry.get("desc", NO_DESC))
    return NO_DESC


def prompt_choice(count: int) -> int:
    while True:
        try:
            raw = input("Nummer: ")
        except EOFError:
            print(file=sys.stderr)
            raise SystemExit(
                "Keine Auswahl: Eingabe beendet (EOF)."
            ) from None
        choice = parse_choice(raw.strip(), count)
        if choice is not None:
            return choice
        print(f"Ungültige Auswahl, erlaubt ist 1 bis {count}.")


def parse_choice(raw: str, count: int) -> int | None:
    if not raw.isascii() or not raw.isdigit():
        return None
    number = int(raw)
    if 1 <= number <= count:
        return number - 1
    return None


def resolve_composer_patch(entry: Any) -> dict[str, Any]:
    patch = entry.get("composer") if isinstance(entry, dict) else None
    if isinstance(patch, dict):
        return patch
    raise SystemExit(
        "Ungültiger Eintrag: composer fehlt oder ist kein Objekt."
    )


def resolve_package_names(patch: dict[str, Any]) -> list[str]:
    require = patch.get("require")
    if not isinstance(require, dict) or not require:
        raise SystemExit(
            "Ungültiger Eintrag: require fehlt, ist leer oder "
            "kein Objekt."
        )
    return list(require)


def apply_patch(data: dict[str, Any], patch: dict[str, Any]) -> bool:
    changed = False
    for key, value in patch.items():
        if key == "require":
            changed = merge_require(data, value) or changed
        elif data.get(key) != value:
            data[key] = value
            changed = True
    return changed


def merge_require(data: dict[str, Any], patch_value: Any) -> bool:
    require = data.get("require")
    if require is None:
        data["require"] = dict(patch_value)
        return True
    if not isinstance(require, dict):
        raise SystemExit('"require" in composer.json ist kein Objekt.')
    changed = False
    for key, value in patch_value.items():
        if require.get(key) != value:
            require[key] = value
            changed = True
    return changed


def dump_json(path: Path, data: dict[str, Any]) -> None:
    text = json.dumps(data, ensure_ascii=False, indent=2) + "\n"
    path.write_text(text, encoding="utf-8")


def print_summary(
    composer_path: Path, choice: Any, package_names: list[str]
) -> None:
    print(f"OK: {composer_path}")
    print(f"Ausgewählt: {describe(choice)}")
    label = "Paket" if len(package_names) == 1 else "Pakete"
    print(f"{label}: {', '.join(package_names)}")


def run_composer_update(
    package_names: list[str], mode: str, verbosity: int
) -> None:
    command = ["composer", "update"]
    if mode == "no-install":
        command.append("--no-install")
    command.extend(package_names)
    if verbosity > 0:
        command.append("-" + "v" * min(verbosity, 3))
    try:
        result = subprocess.run(command, check=False)
    except OSError as exc:
        raise SystemExit(f"composer nicht startbar: {exc}") from exc
    if result.returncode != 0:
        raise SystemExit(
            "composer update fehlgeschlagen "
            f"(Exit {result.returncode})."
        )


if __name__ == "__main__":
    raise SystemExit(main())
