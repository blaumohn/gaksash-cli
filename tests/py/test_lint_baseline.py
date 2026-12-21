import contextlib
import importlib.util
import io
import json
import re
import shutil
import subprocess
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory
from types import SimpleNamespace
from unittest import mock

REPO_ROOT = Path(__file__).resolve().parents[2]


def load_module(name: str, path: Path):
    spec = importlib.util.spec_from_file_location(name, path)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"Kann Modul nicht laden: {path}")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


lint_baseline = load_module(
    "lint_baseline",
    REPO_ROOT / "tools" / "lint-baseline.py",
)


QUEUE_LINE = "Creating file list... DONE (4 files in queue)\n"


def findings_of(*entries):
    findings = lint_baseline.Findings()
    for path, rule, message in entries:
        findings.add(path, rule, message)
    return findings


def completed(stdout="", returncode=0):
    return SimpleNamespace(
        stdout=stdout,
        stderr="",
        returncode=returncode,
    )


class LintBaselineRunTest(unittest.TestCase):
    def setUp(self):
        self.tmp = TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.baseline = Path(self.tmp.name) / "liste.json"

    def write_baseline(self, data):
        text = json.dumps(data)
        self.baseline.write_text(text, encoding="utf-8")

    def run_main(self, collected, strict=("grün", "ok")):
        collectors = {}
        for tool in lint_baseline.COLLECTORS:
            found = collected.get(tool, findings_of())
            if isinstance(found, Exception):
                collectors[tool] = mock.Mock(side_effect=found)
            else:
                collectors[tool] = mock.Mock(return_value=found)
        out = io.StringIO()
        with (
            mock.patch.object(lint_baseline, "COLLECTORS", collectors),
            mock.patch.object(
                lint_baseline,
                "run_strict",
                return_value=strict,
            ) as run_strict,
            contextlib.redirect_stdout(out),
        ):
            code = lint_baseline.main(
                ["--baseline", str(self.baseline)]
            )
        return code, out.getvalue(), run_strict, collectors

    def test_extra_finding_is_red_with_details(self):
        self.write_baseline({"src/a.php": {"PSR12.X": 1}})
        found = findings_of(
            ("src/a.php", "PSR12.X", "3: alt"),
            ("src/a.php", "PSR12.X", "9: neu"),
        )

        code, out, _, _ = self.run_main({"phpcs": found})

        self.assertEqual(code, 1)
        self.assertIn("src/a.php", out)
        self.assertIn("PSR12.X", out)
        self.assertIn("vorher 1, jetzt 2", out)
        self.assertIn("9: neu", out)

    def test_new_file_and_rule_is_red(self):
        self.write_baseline({})
        found = findings_of(("a.py", "ruff E501", "1: lang"))

        code, out, _, _ = self.run_main({"ruff": found})

        self.assertEqual(code, 1)
        self.assertIn("a.py: ruff E501: vorher 0, jetzt 1", out)

    def test_same_findings_are_green(self):
        self.write_baseline({"src/a.php": {"PSR12.X": 1}})
        found = findings_of(("src/a.php", "PSR12.X", "3: alt"))

        code, out, _, _ = self.run_main({"phpcs": found})

        self.assertEqual(code, 0)
        self.assertIn("lint:neu: grün", out)

    def test_fewer_findings_hint_update(self):
        self.write_baseline({"src/a.php": {"PSR12.X": 3}})
        found = findings_of(("src/a.php", "PSR12.X", "3: alt"))

        code, out, _, _ = self.run_main({"phpcs": found})

        self.assertEqual(code, 0)
        self.assertIn("--update", out)

    def test_removed_rule_counts_as_fewer(self):
        self.write_baseline({"src/a.php": {"phpstan x": 2}})

        code, out, _, _ = self.run_main({})

        self.assertEqual(code, 0)
        self.assertIn("--update", out)

    def test_red_strict_step_others_run(self):
        self.write_baseline({})

        code, out, run_strict, collectors = self.run_main(
            {},
            strict=("rot", "Exitcode 1"),
        )

        self.assertEqual(code, 1)
        steps = [call.args[0] for call in run_strict.call_args_list]
        self.assertEqual(steps, lint_baseline.STRICT_STEPS)
        for collect in collectors.values():
            collect.assert_called_once()
        for step in lint_baseline.STRICT_STEPS:
            self.assertIn(f"{step}: rot", out)
        self.assertIn("lint:phpcs: grün", out)

    def test_strict_exit_code_all_steps_run(self):
        self.write_baseline({})
        commands = []

        def fake_run_tool(tool, command, env=None):
            commands.append(command)
            code = 3 if tool == "lint:js" else 0
            return completed(returncode=code)

        collectors = {
            tool: mock.Mock(return_value=findings_of())
            for tool in lint_baseline.COLLECTORS
        }
        out = io.StringIO()
        with (
            mock.patch.object(lint_baseline, "COLLECTORS", collectors),
            mock.patch.object(
                lint_baseline,
                "run_tool",
                side_effect=fake_run_tool,
            ),
            contextlib.redirect_stdout(out),
        ):
            code = lint_baseline.main(
                ["--baseline", str(self.baseline)]
            )

        steps = [command[-1] for command in commands]
        self.assertEqual(steps, lint_baseline.STRICT_STEPS)
        self.assertEqual(code, 1)
        self.assertIn("lint:js: rot (Exitcode 3)", out.getvalue())
        self.assertIn("lint:css: grün", out.getvalue())
        for collect in collectors.values():
            collect.assert_called_once()

    def test_phpstan_without_identifier_is_red(self):
        self.write_baseline({})
        data = {
            "totals": {},
            "errors": [],
            "files": {
                "src/a.php": {
                    "messages": [{"message": "m", "line": 4}]
                }
            },
        }
        with mock.patch.object(
            lint_baseline,
            "run_tool",
            return_value=completed(json.dumps(data), 1),
        ):
            found = lint_baseline.phpstan_findings()

        code, out, _, _ = self.run_main({"phpstan": found})

        self.assertEqual(code, 1)
        self.assertIn("src/a.php", out)
        self.assertIn(lint_baseline.NO_IDENTIFIER, out)
        self.assertIn("vorher 0, jetzt 1", out)

    def test_summary_names_every_step(self):
        self.write_baseline({})

        _, out, _, _ = self.run_main({})

        for step in lint_baseline.STRICT_STEPS:
            self.assertIn(f"{step}: grün", out)
        for tool in lint_baseline.COLLECTORS:
            self.assertIn(f"lint:{tool}: grün", out)

    def test_failed_tool_named_others_run(self):
        self.write_baseline({})
        error = lint_baseline.ToolError("ruff", "weg")

        code, out, _, collectors = self.run_main({"ruff": error})

        self.assertEqual(code, 1)
        self.assertIn("ruff: weg", out)
        collectors["pylint"].assert_called_once()

    def test_missing_baseline_is_error(self):
        code, out, _, _ = self.run_main({})

        self.assertEqual(code, 1)
        self.assertIn("--update", out)

    def test_update_writes_sorted_list(self):
        collected = {
            "phpcs": findings_of(
                ("b.php", "Z.Rule", "1: x"),
                ("a.php", "Z.Rule", "1: x"),
                ("a.php", "A.Rule", "2: y"),
                ("a.php", "A.Rule", "3: y"),
            ),
        }
        empty = findings_of()
        collectors = {
            tool: mock.Mock(return_value=collected.get(tool, empty))
            for tool in lint_baseline.COLLECTORS
        }

        with (
            mock.patch.object(lint_baseline, "COLLECTORS", collectors),
            contextlib.redirect_stdout(io.StringIO()),
        ):
            code = lint_baseline.main(
                ["--update", "--baseline", str(self.baseline)]
            )

        data = json.loads(self.baseline.read_text(encoding="utf-8"))
        self.assertEqual(code, 0)
        self.assertEqual(list(data), ["a.php", "b.php"])
        self.assertEqual(list(data["a.php"]), ["A.Rule", "Z.Rule"])
        self.assertEqual(data["a.php"]["A.Rule"], 2)

    def test_update_with_failed_tool_keeps_list(self):
        self.write_baseline({"a.php": {"X": 1}})
        before = self.baseline.read_text(encoding="utf-8")
        collectors = {
            "phpcs": mock.Mock(
                side_effect=lint_baseline.ToolError("phpcs", "weg"),
            ),
        }

        with (
            mock.patch.object(lint_baseline, "COLLECTORS", collectors),
            contextlib.redirect_stdout(io.StringIO()),
        ):
            code = lint_baseline.main(
                ["--update", "--baseline", str(self.baseline)]
            )

        self.assertEqual(code, 1)
        text = self.baseline.read_text(encoding="utf-8")
        self.assertEqual(text, before)


class LintBaselineToolErrorTest(unittest.TestCase):
    def collect(self, collector, **result):
        with mock.patch.object(
            lint_baseline,
            "run_tool",
            return_value=completed(**result),
        ):
            return collector()

    def assert_tool_error(self, tool, collector, **result):
        with self.assertRaises(lint_baseline.ToolError) as caught:
            self.collect(collector, **result)
        self.assertEqual(caught.exception.tool, tool)
        self.assertIn(tool, str(caught.exception))

    def test_tools_without_json_are_errors(self):
        cases = {
            "phpstan": lint_baseline.phpstan_findings,
            "ruff": lint_baseline.ruff_findings,
            "pylint": lint_baseline.pylint_findings,
        }
        for tool, collector in cases.items():
            with self.subTest(tool=tool):
                self.assert_tool_error(
                    tool,
                    collector,
                    stdout="Fatal error",
                    returncode=255,
                )

    def test_aborting_exit_codes_are_errors(self):
        cases = [
            ("ruff", lint_baseline.ruff_findings, "[]", 2),
            ("ruff", lint_baseline.ruff_findings, "[]", -9),
            ("pylint", lint_baseline.pylint_findings, "[]", 32),
            ("pylint", lint_baseline.pylint_findings, "[]", 1),
            ("pylint", lint_baseline.pylint_findings, "[]", 33),
            (
                "phpstan",
                lint_baseline.phpstan_findings,
                '{"totals": {}, "files": {}, "errors": []}',
                255,
            ),
        ]
        for tool, collector, out, code in cases:
            with self.subTest(tool=tool, code=code):
                self.assert_tool_error(
                    tool,
                    collector,
                    stdout=out,
                    returncode=code,
                )

    def test_pylint_message_exit_codes_are_fine(self):
        for code in (0, 2, 4, 8, 16, 30):
            with self.subTest(code=code):
                found = self.collect(
                    lint_baseline.pylint_findings,
                    stdout="[]",
                    returncode=code,
                )
                self.assertEqual(found.counts, {})

    def test_phpstan_general_errors_are_errors(self):
        data = {"totals": {}, "files": {}, "errors": ["kaputt"]}

        self.assert_tool_error(
            "phpstan",
            lint_baseline.phpstan_findings,
            stdout=json.dumps(data),
            returncode=1,
        )

    def test_pylint_fatal_is_error(self):
        data = [{"type": "fatal", "message": "x", "path": "a.py"}]

        self.assert_tool_error(
            "pylint",
            lint_baseline.pylint_findings,
            stdout=json.dumps(data),
            returncode=1,
        )

    def test_phpcs_without_checked_file_is_error(self):
        out = "Creating file list... DONE (0 files in queue)\n"

        self.assert_tool_error(
            "phpcs",
            lint_baseline.phpcs_findings,
            stdout=out,
        )

    def test_phpcs_without_queue_line_is_error(self):
        self.assert_tool_error(
            "phpcs",
            lint_baseline.phpcs_findings,
            stdout="ERROR: broken",
            returncode=3,
        )

    def phpcs_with_report(self, report_text, **result):
        result.setdefault("stdout", QUEUE_LINE)
        with TemporaryDirectory() as tmp:
            report = Path(tmp) / "bericht.json"

            def fake_run_tool(_tool, _command, _env=None):
                if report_text is not None:
                    report.write_text(report_text, encoding="utf-8")
                return completed(**result)

            with (
                mock.patch.object(
                    lint_baseline,
                    "PHPCS_REPORT",
                    report,
                ),
                mock.patch.object(
                    lint_baseline,
                    "run_tool",
                    side_effect=fake_run_tool,
                ),
            ):
                return lint_baseline.phpcs_findings()

    def test_phpcs_without_report_is_error(self):
        with self.assertRaises(lint_baseline.ToolError) as caught:
            self.phpcs_with_report(None, returncode=1)
        self.assertEqual(caught.exception.tool, "phpcs")

    def test_phpcs_report_without_json_is_error(self):
        with self.assertRaises(lint_baseline.ToolError) as caught:
            self.phpcs_with_report("kein json", returncode=1)
        self.assertEqual(caught.exception.tool, "phpcs")

    def test_phpcs_abort_with_queue_is_error(self):
        report = json.dumps({"totals": {}, "files": {}})

        with self.assertRaises(lint_baseline.ToolError) as caught:
            self.phpcs_with_report(report, returncode=3)

        self.assertEqual(caught.exception.tool, "phpcs")
        self.assertIn("3", str(caught.exception))

    @staticmethod
    def message(line, text, source):
        return {"line": line, "message": text, "source": source}

    def test_phpcs_parses_report(self):
        report = json.dumps(
            {
                "totals": {},
                "files": {
                    "src/a.php": {
                        "messages": [
                            self.message(3, "x", "R.A"),
                            self.message(8, "y", "R.A"),
                            self.message(9, "z", "R.B"),
                        ]
                    }
                },
            }
        )

        found = self.phpcs_with_report(report, returncode=2)

        self.assertEqual(
            dict(found.counts),
            {("src/a.php", "R.A"): 2, ("src/a.php", "R.B"): 1},
        )
        self.assertIn(
            "src/a.php:3: x",
            found.messages["src/a.php", "R.A"],
        )

    def test_line_length_crash_is_error(self):
        self.assert_tool_error(
            "line-length",
            lint_baseline.line_length_findings,
            stdout="",
            returncode=2,
        )

    def test_line_length_red_no_lines(self):
        self.assert_tool_error(
            "line-length",
            lint_baseline.line_length_findings,
            stdout="seltsam",
            returncode=1,
        )

    def test_missing_binary_is_error(self):
        with (
            mock.patch.object(
                subprocess,
                "run",
                side_effect=FileNotFoundError("weg"),
            ),
            self.assertRaises(lint_baseline.ToolError) as caught,
        ):
            lint_baseline.run_tool("ruff", ["gibtsnicht"])
        self.assertEqual(caught.exception.tool, "ruff")

    def test_parses_findings_of_tools(self):
        stan = {
            "totals": {},
            "errors": [],
            "files": {
                "src/a.php": {
                    "messages": [
                        {
                            "message": "m",
                            "line": 4,
                            "identifier": "x.y",
                        }
                    ]
                }
            },
        }
        ruff = [
            {
                "code": "E501",
                "message": "zu lang",
                "filename": "a.py",
                "location": {"row": 2},
            }
        ]
        pylint = [
            {
                "type": "convention",
                "symbol": "invalid-name",
                "message": "n",
                "path": "b.py",
                "line": 7,
            }
        ]
        cases = [
            (lint_baseline.phpstan_findings, stan,
             ("src/a.php", "phpstan x.y")),
            (lint_baseline.ruff_findings, ruff, ("a.py", "ruff E501")),
            (lint_baseline.pylint_findings, pylint,
             ("b.py", "pylint invalid-name")),
        ]
        for collector, data, key in cases:
            with self.subTest(key=key):
                found = self.collect(
                    collector,
                    stdout=json.dumps(data),
                    returncode=16 if "pylint" in key[1] else 1,
                )
                self.assertEqual(dict(found.counts), {key: 1})

    def test_parses_line_length_output(self):
        out = (
            "Zeilen sind länger als 72 Zeichen:\n"
            "src/a.py:3: 80 > 72\n"
            "src/a.py:9: 90 > 72\n"
        )

        found = self.collect(
            lint_baseline.line_length_findings,
            stdout=out,
            returncode=1,
        )

        key = ("src/a.py", lint_baseline.LINE_RULE)
        self.assertEqual(dict(found.counts), {key: 2})


class LintBaselineConfigTest(unittest.TestCase):
    """phpcs und PHPStan laufen auch unter einem Pfad mit /var/."""

    def project(self, tmp: str, config: str) -> Path:
        root = Path(tmp) / "var" / "klon"
        (root / "src").mkdir(parents=True)
        shutil.copy(REPO_ROOT / config, root / config)
        return root

    def tool(self, name: str) -> Path:
        path = REPO_ROOT / "vendor" / "bin" / name
        if not path.exists():
            self.skipTest(f"{name} nicht installiert")
        return path

    def test_phpcs_checks_files_below_var_path(self):
        phpcs = self.tool("phpcs")
        with TemporaryDirectory() as tmp:
            root = self.project(tmp, "phpcs.xml")
            for name in re.findall(
                r"<file>(.*?)</file>",
                (root / "phpcs.xml").read_text(encoding="utf-8"),
            ):
                (root / name).mkdir(parents=True, exist_ok=True)
            (root / "src" / "a.php").write_text("<?php\n")

            result = subprocess.run(
                [str(phpcs), "-v", "--report=json"],
                cwd=root,
                check=False,
                capture_output=True,
                text=True,
            )

        queue = re.search(r"\((\d+) files in queue\)", result.stdout)
        self.assertIsNotNone(queue, result.stdout + result.stderr)
        self.assertGreater(int(queue.group(1)), 0)

    def test_phpstan_runs_without_var_folder(self):
        phpstan = self.tool("phpstan")
        with TemporaryDirectory() as tmp:
            root = self.project(tmp, "phpstan.neon")
            text = (root / "phpstan.neon").read_text(encoding="utf-8")
            for name in re.findall(r"^\s+- (\S+\.php)$", text, re.M):
                target = root / name
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_text("<?php\n")
            (root / "tests" / "php").mkdir(parents=True)
            (root / "src" / "a.php").write_text("<?php\n")
            self.assertFalse((root / "var").exists())

            result = subprocess.run(
                [
                    str(phpstan),
                    "analyse",
                    "--no-progress",
                    "--error-format=json",
                ],
                cwd=root,
                check=False,
                capture_output=True,
                text=True,
            )

        data = json.loads(result.stdout)
        self.assertEqual(data["errors"], [], result.stderr)


if __name__ == "__main__":
    unittest.main()
