"""lint:neu: nur neue Lint-Befunde sind rot.

Zählt Befunde je Datei und Regel (phpcs, PHPStan, ruff, pylint,
tools/lint-line-length.py) und vergleicht sie mit der versionierten
Liste tools/lint-baseline.json. Rot ist nur, wenn eine Datei von einer
Regel mehr Befunde hat als in der Liste. Die übrigen Prüfungen gelten
streng (Exitcode).

Aufruf im Projektordner:
  python tools/lint-baseline.py            prüfen
  python tools/lint-baseline.py --update   Liste neu schreiben
"""

import argparse
import collections
import json
import os
import re
import subprocess
import sys
from pathlib import Path

BASELINE = Path("tools") / "lint-baseline.json"
PYTHON_PATHS = ["src/cli/py", "scripts", "tests/py"]
STRICT_STEPS = [
    "lint:shell",
    "lint:structured",
    "lint:js",
    "lint:css",
    "lint:readme",
]
LINE_RULE = "Zeile über 72 Zeichen"
NO_IDENTIFIER = "phpstan ohne-identifier"
PHPCS_REPORT = Path(".local") / "cache" / "lint-neu-phpcs.json"
PYLINT_ABORT = 1 | 32
PREFIXES = {
    "phpstan": "phpstan ",
    "ruff": "ruff ",
    "pylint": "pylint ",
}
LONG_LINE = re.compile(r"^(.+):\d+: \d+ > \d+$")
QUEUE = re.compile(r"\((\d+) files in queue\)")


class ToolError(Exception):
    """Ein Werkzeug ist abgebrochen oder lieferte nichts Brauchbares."""

    def __init__(self, tool: str, message: str):
        super().__init__(f"{tool}: {message}")
        self.tool = tool


class Findings:
    """Befunde je (Datei, Regel) mit Zähler und Meldungen."""

    def __init__(self):
        self.counts = collections.Counter()
        self.messages = collections.defaultdict(list)

    def add(self, path: str, rule: str, message: str) -> None:
        self.counts[path, rule] += 1
        self.messages[path, rule].append(message)


def relative(name: str) -> str:
    path = Path(name)
    if not path.is_absolute():
        return path.as_posix()
    try:
        return path.relative_to(Path.cwd().resolve()).as_posix()
    except ValueError:
        return path.as_posix()


def run_tool(tool: str, command: list[str], env=None):
    try:
        return subprocess.run(
            command,
            check=False,
            capture_output=True,
            text=True,
            env=env,
        )
    except OSError as error:
        raise ToolError(tool, f"nicht startbar: {error}") from error


def require_exit(tool: str, code: int, allowed=(0, 1)) -> None:
    """Abbruch eines Werkzeugs ist nie „keine Befunde“."""
    if code not in allowed:
        raise ToolError(tool, f"Abbruch (Exitcode {code})")


def parse_json(tool: str, text: str):
    try:
        return json.loads(text)
    except ValueError:
        pass
    starts = [text.find(mark) for mark in "{["]
    starts = [start for start in starts if start >= 0]
    if not starts:
        raise ToolError(tool, "Ausgabe ohne JSON")
    try:
        return json.JSONDecoder().raw_decode(text[min(starts):])[0]
    except ValueError as error:
        raise ToolError(tool, "Ausgabe ohne gültiges JSON") from error


def phpcs_findings() -> Findings:
    tool = "phpcs"
    report = PHPCS_REPORT
    report.parent.mkdir(parents=True, exist_ok=True)
    report.unlink(missing_ok=True)
    result = run_tool(
        tool,
        [
            "vendor/bin/phpcs",
            "--no-colors",
            "-v",
            "--report=json",
            f"--report-file={report}",
        ],
    )
    queue = QUEUE.search(result.stdout)
    if queue is None or int(queue.group(1)) == 0:
        raise ToolError(tool, "keine Datei geprüft")
    require_exit(tool, result.returncode, (0, 1, 2))
    if not report.exists():
        raise ToolError(tool, "Bericht fehlt")
    data = parse_json(tool, report.read_text(encoding="utf-8"))
    if not isinstance(data, dict):
        raise ToolError(tool, "unerwartete Ausgabe")
    findings = Findings()
    for name, entry in data.get("files", {}).items():
        for item in entry["messages"]:
            path = relative(name)
            line = f"{path}:{item['line']}: {item['message']}"
            findings.add(path, item["source"], line)
    return findings


def phpstan_findings() -> Findings:
    tool = "phpstan"
    result = run_tool(
        tool,
        [
            "vendor/bin/phpstan",
            "analyse",
            "--no-progress",
            "--memory-limit=512M",
            "--error-format=json",
        ],
    )
    require_exit(tool, result.returncode)
    data = parse_json(tool, result.stdout)
    if not isinstance(data, dict):
        raise ToolError(tool, "unerwartete Ausgabe")
    if data.get("errors"):
        raise ToolError(tool, f"Abbruch: {data['errors']}")
    findings = Findings()
    for name, entry in data.get("files", {}).items():
        for item in entry["messages"]:
            rule = item.get("identifier")
            rule = PREFIXES[tool] + rule if rule else NO_IDENTIFIER
            path = relative(name)
            line = f"{path}:{item.get('line')}: {item['message']}"
            findings.add(path, rule, line)
    return findings


def ruff_findings() -> Findings:
    tool = "ruff"
    result = run_tool(
        tool,
        [
            sys.executable,
            "-m",
            "ruff",
            "check",
            "--output-format=json",
            *PYTHON_PATHS,
        ],
    )
    require_exit(tool, result.returncode)
    data = parse_json(tool, result.stdout)
    if not isinstance(data, list):
        raise ToolError(tool, "unerwartete Ausgabe")
    findings = Findings()
    for item in data:
        rule = PREFIXES[tool] + str(item["code"] or "syntax-error")
        path = relative(item["filename"])
        row = item["location"]["row"]
        line = f"{path}:{row}: {item['message']}"
        findings.add(path, rule, line)
    return findings


def pylint_findings() -> Findings:
    tool = "pylint"
    cache_dir = Path(".local") / "cache" / "pylint"
    cache_dir.mkdir(parents=True, exist_ok=True)
    env = os.environ.copy()
    env["PYLINTHOME"] = str(cache_dir)
    result = run_tool(
        tool,
        [
            sys.executable,
            "-m",
            "pylint",
            "--output-format=json",
            *PYTHON_PATHS,
        ],
        env,
    )
    code = result.returncode
    if code < 0 or code & PYLINT_ABORT:
        raise ToolError(tool, f"Abbruch (Exitcode {code})")
    data = parse_json(tool, result.stdout)
    if not isinstance(data, list):
        raise ToolError(tool, "unerwartete Ausgabe")
    findings = Findings()
    for item in data:
        if item["type"] == "fatal":
            raise ToolError(tool, f"fatal: {item['message']}")
        rule = PREFIXES[tool] + item["symbol"]
        path = relative(item["path"])
        line = f"{path}:{item['line']}: {item['message']}"
        findings.add(path, rule, line)
    return findings


def line_length_findings() -> Findings:
    tool = "line-length"
    result = run_tool(
        tool,
        [sys.executable, "tools/lint-line-length.py"],
    )
    findings = Findings()
    for line in result.stdout.splitlines():
        match = LONG_LINE.match(line)
        if match:
            findings.add(match.group(1), LINE_RULE, line)
    require_exit(tool, result.returncode)
    if result.returncode == 1 and not findings.counts:
        raise ToolError(tool, "rot ohne Befund")
    return findings


COLLECTORS = {
    "phpcs": phpcs_findings,
    "phpstan": phpstan_findings,
    "ruff": ruff_findings,
    "pylint": pylint_findings,
    "line-length": line_length_findings,
}


def tool_of(rule: str) -> str:
    for tool, prefix in PREFIXES.items():
        if rule.startswith(prefix):
            return tool
    if rule == LINE_RULE:
        return "line-length"
    return "phpcs"


def load_baseline(path: Path) -> dict:
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as error:
        raise ToolError("Liste", f"{path}: {error}") from error
    counts = {}
    for name, rules in data.items():
        for rule, count in rules.items():
            counts[name, rule] = count
    return counts


def write_baseline(path: Path, findings: Findings) -> None:
    data = {}
    for (name, rule), count in findings.counts.items():
        data.setdefault(name, {})[rule] = count
    data = {
        name: dict(sorted(rules.items()))
        for name, rules in sorted(data.items())
    }
    text = json.dumps(data, ensure_ascii=False, indent=1)
    path.write_text(text + "\n", encoding="utf-8")


def compare(known: dict, findings: Findings, tool: str):
    """Liefert (schlechter, besser) als Listen von Schlüsseln."""
    keys = set(findings.counts)
    keys |= {key for key in known if tool_of(key[1]) == tool}
    worse, better = [], []
    for key in sorted(keys):
        if tool_of(key[1]) != tool:
            continue
        before = known.get(key, 0)
        now = findings.counts.get(key, 0)
        if now > before:
            worse.append(key)
        elif now < before:
            better.append(key)
    return worse, better


def report_worse(known: dict, findings: Findings, worse) -> None:
    for name, rule in worse:
        before = known.get((name, rule), 0)
        now = findings.counts[name, rule]
        print(f"NEU {name}: {rule}: vorher {before}, jetzt {now}")
        for message in findings.messages[name, rule]:
            print(f"  {message}")


def check_tool(tool: str, known: dict, collect) -> tuple[str, str]:
    """Prüft ein Werkzeug gegen die Liste, liefert (Ergebnis, Text)."""
    try:
        findings = collect()
    except ToolError as error:
        print(f"FEHLER {error}")
        return "Fehler", str(error)
    worse, better = compare(known, findings, tool)
    if worse:
        report_worse(known, findings, worse)
        return "rot", f"{len(worse)} Datei/Regel mit neuen Befunden"
    if better:
        print(
            f"Hinweis {tool}: weniger Befunde als in der Liste "
            f"({len(better)} Datei/Regel); --update schreibt sie neu."
        )
        return "grün", f"{len(better)} weniger, --update möglich"
    return "grün", "keine neuen Befunde"


def run_strict(step: str) -> tuple[str, str]:
    command = ["composer", "run-script", "--no-interaction", step]
    try:
        result = run_tool(step, command)
    except ToolError as error:
        print(f"FEHLER {error}")
        return "Fehler", str(error)
    if result.returncode == 0:
        return "grün", "Exitcode 0"
    print(result.stdout + result.stderr, end="")
    return "rot", f"Exitcode {result.returncode}"


def summarize(results: list) -> int:
    print("\nlint:neu Ergebnis:")
    for name, status, text in results:
        print(f"  {name}: {status} ({text})")
    red = [name for name, status, _ in results if status != "grün"]
    if red:
        print("lint:neu: rot: " + ", ".join(red))
        return 1
    print("lint:neu: grün")
    return 0


def run_checks(baseline: Path) -> int:
    results = []
    for step in STRICT_STEPS:
        status, text = run_strict(step)
        results.append((step, status, text))
    try:
        known = load_baseline(baseline)
    except ToolError as error:
        print(f"FEHLER {error}; --update schreibt die Liste.")
        known = None
        results.append(("Liste", "Fehler", str(error)))
    for tool, collect in COLLECTORS.items():
        if known is None:
            break
        status, text = check_tool(tool, known, collect)
        results.append((f"lint:{tool}", status, text))
    return summarize(results)


def update(baseline: Path) -> int:
    findings = Findings()
    for tool, collect in COLLECTORS.items():
        try:
            part = collect()
        except ToolError as error:
            print(f"FEHLER {error}; Liste nicht geschrieben.")
            return 1
        findings.counts.update(part.counts)
        print(f"{tool}: {sum(part.counts.values())} Befunde")
    write_baseline(baseline, findings)
    total = sum(findings.counts.values())
    print(f"Liste {baseline} geschrieben: {total} Befunde")
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--update", action="store_true")
    parser.add_argument("--baseline", type=Path, default=BASELINE)
    args = parser.parse_args(argv)
    if args.update:
        return update(args.baseline)
    return run_checks(args.baseline)


if __name__ == "__main__":
    raise SystemExit(main())
