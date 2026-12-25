"""Pre-Push-Hook prüft den gepushten Stand in einem temporären Klon.

Echter git push in ein bare-Repo im Temp-Ordner; composer und php
sind Stubs im PATH, die Ordner, Commit und Argumente protokollieren.
Kein Docker, kein Netz.
"""

import json
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HOOK = ROOT / "scripts/hooks/pre-push"
PRUEFEN = ROOT / "scripts/push-pruefen.sh"

STUB = """#!/bin/sh
printf '%s\\t%s\\t%s %s\\n' "$(pwd -P)" "$(git rev-parse HEAD)" \\
    "$(basename "$0")" "$*" >> "$STUB_LOG"
[ "${STUB_FAIL:-}" = "$*" ] && exit 7
exit 0
"""

STEPS = [
    "composer install",
    "php {clone}/bin/cli setup dev",
    "composer run lint:neu",
    "composer run ci:dev",
    "composer run ci:preview",
]


def git(cwd, *args, env=None, check=True):
    return subprocess.run(
        ["git", *args],
        cwd=cwd,
        env=env,
        check=check,
        capture_output=True,
        text=True,
    )


class PrePushHookTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp()).resolve()
        self.addCleanup(shutil.rmtree, self.tmp, True)
        self.work_tmp = self.tmp / "tmpdir"
        self.work_tmp.mkdir()
        self.log = self.tmp / "stub.log"
        self.log.touch()
        self.env = self.make_env()
        self.make_repos()
        self.git_dir = self.main / ".git"

    def make_env(self):
        stubs = self.tmp / "stubs"
        stubs.mkdir()
        for name in ("composer", "php"):
            stub = stubs / name
            stub.write_text(STUB, encoding="utf-8")
            stub.chmod(0o755)
        env = {
            k: v
            for k, v in os.environ.items()
            if not k.startswith("GIT_")
        }
        env.update(
            PATH=f"{stubs}{os.pathsep}{env['PATH']}",
            TMPDIR=str(self.work_tmp),
            STUB_LOG=str(self.log),
            GIT_AUTHOR_NAME="T",
            GIT_AUTHOR_EMAIL="t@test.invalid",
            GIT_COMMITTER_NAME="T",
            GIT_COMMITTER_EMAIL="t@test.invalid",
            GIT_CONFIG_GLOBAL="/dev/null",
            GIT_CONFIG_SYSTEM="/dev/null",
        )
        env.pop("STUB_FAIL", None)
        return env

    def git(self, cwd, *args, check=True):
        return git(cwd, *args, env=self.env, check=check)

    def make_repos(self):
        self.remote = self.tmp / "remote.git"
        self.main = self.tmp / "haupt"
        self.git(self.tmp, "init", "--bare", "-q", str(self.remote))
        self.git(self.tmp, "init", "-q", "-b", "a", str(self.main))
        self.git(self.main, "remote", "add", "origin", str(self.remote))
        self.commits = {"a": self.commit(self.main, "a")}
        self.git(self.main, "checkout", "-q", "-b", "b")
        self.commits["b"] = self.commit(self.main, "b")
        self.git(self.main, "checkout", "-q", "a")
        hook = self.main / ".git/hooks/pre-push"
        hook.symlink_to(HOOK)

    def commit(self, repo, name):
        (repo / f"{name}.txt").write_text(name, encoding="utf-8")
        self.git(repo, "add", "-A")
        self.git(repo, "commit", "-q", "-m", name)
        return self.git(repo, "rev-parse", "HEAD").stdout.strip()

    def push(self, cwd, *refspecs, **extra):
        env = dict(self.env, **extra)
        return subprocess.run(
            ["git", "push", "origin", *refspecs],
            cwd=cwd,
            env=env,
            capture_output=True,
            text=True,
        )

    def calls(self):
        text = self.log.read_text(encoding="utf-8")
        return [line.split("\t") for line in text.splitlines()]

    def remote_refs(self):
        out = self.git(
            self.remote, "for-each-ref", "--format=%(refname)"
        )
        return out.stdout.split()

    def state(self, repo):
        return (
            self.git(repo, "rev-parse", "HEAD").stdout,
            self.git(repo, "status", "--porcelain").stdout,
            self.git(repo, "ls-files", "-s").stdout,
            self.git(repo, "write-tree").stdout,
        )

    def assert_runs_on(self, commit):
        rows = self.calls()
        self.assertEqual(len(STEPS), len(rows), rows)
        clone = Path(rows[0][0])
        self.assertNotIn(clone, (self.main, self.tmp / "wt"))
        self.assertEqual(self.git_dir, clone.parent.parent)
        for (cwd, head, call), step in zip(rows, STEPS, strict=True):
            self.assertEqual(clone, Path(cwd))
            self.assertEqual(commit, head)
            self.assertEqual(step.format(clone=clone), call)

    def test_hauptordner_pusht_anderen_zweig(self):
        result = self.push(self.main, "b")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_runs_on(self.commits["b"])
        self.assertIn(self.commits["b"], result.stderr)
        self.assertIn("refs/heads/b", result.stderr)
        self.assertEqual(["refs/heads/b"], self.remote_refs())

    def test_push_aus_anderem_arbeitsbaum(self):
        wt = self.tmp / "wt"
        self.git(self.main, "worktree", "add", "-q", "-b", "c", str(wt))
        self.git(wt, "rev-parse", "HEAD")

        result = self.push(wt, "b")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_runs_on(self.commits["b"])
        self.assertEqual(["refs/heads/b"], self.remote_refs())

    def test_reihenfolge_der_befehle(self):
        self.push(self.main, "b")

        clone = Path(self.calls()[0][0])
        self.assertEqual(
            [step.format(clone=clone) for step in STEPS],
            [row[2] for row in self.calls()],
        )

    def test_lint_neu_scheitert_pusht_nicht(self):
        result = self.push(self.main, "b", STUB_FAIL="run lint:neu")

        self.assertNotEqual(0, result.returncode)
        names = [row[2] for row in self.calls()]
        self.assertEqual(3, len(names), names)
        self.assertEqual("composer run lint:neu", names[-1])
        self.assertEqual([], self.remote_refs())
        self.assert_clone_removed()

    def test_klon_weg_quelle_unveraendert(self):
        (self.main / "lose.txt").write_text("x", encoding="utf-8")
        before = self.state(self.main)

        ok = self.push(self.main, "b")
        self.assertEqual(0, ok.returncode, ok.stderr)
        self.assert_clone_removed()
        failed = self.push(
            self.main, "a:neu", STUB_FAIL="run ci:dev"
        )
        self.assertNotEqual(0, failed.returncode)
        self.assert_clone_removed()

        self.assertEqual(before, self.state(self.main))
        self.assertTrue((self.main / "lose.txt").exists())

    def assert_clone_removed(self):
        self.assertEqual([], list(self.work_tmp.iterdir()))
        self.assertEqual([], list(self.git_dir.glob("pre-push-*")))

    def test_klon_liegt_unter_git_verzeichnis(self):
        result = self.push(self.main, "b")

        self.assertEqual(0, result.returncode, result.stderr)
        clone = Path(self.calls()[0][0])
        self.assertTrue(clone.is_relative_to(self.git_dir), clone)
        self.assertFalse(clone.is_relative_to(self.work_tmp), clone)
        self.assert_clone_removed()

    def test_klon_weg_nach_gescheiterter_pruefung(self):
        result = self.push(self.main, "b", STUB_FAIL="run ci:dev")

        self.assertNotEqual(0, result.returncode)
        self.assert_clone_removed()

    def test_zwei_refs_ein_durchgang(self):
        result = self.push(self.main, "b:x", "b:y")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_runs_on(self.commits["b"])
        self.assertEqual(
            ["refs/heads/x", "refs/heads/y"], self.remote_refs()
        )

    def test_loeschen_eines_refs_ohne_durchgang(self):
        self.push(self.main, "b:x")
        self.log.write_text("", encoding="utf-8")

        result = self.push(self.main, ":x")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([], self.calls())
        self.assertEqual([], self.remote_refs())

    def pruefen(self, cwd, *args, **extra):
        env = dict(self.env, **extra)
        return subprocess.run(
            ["sh", str(PRUEFEN), *args],
            cwd=cwd,
            env=env,
            capture_output=True,
            text=True,
        )

    def marker(self, commit):
        return self.git_dir / "push-geprueft" / commit

    def markers(self):
        folder = self.git_dir / "push-geprueft"
        return sorted(p.name for p in folder.glob("*"))

    def test_hook_vermerk_zweiter_push(self):
        first = self.push(self.main, "b")

        self.assertEqual(0, first.returncode, first.stderr)
        self.assert_runs_on(self.commits["b"])
        self.assertTrue(self.marker(self.commits["b"]).is_file())
        size = self.marker(self.commits["b"]).stat().st_size
        self.assertEqual(0, size)
        self.assertIn("git push wiederholen", first.stderr)
        self.log.write_text("", encoding="utf-8")

        second = self.push(self.main, "b:y")

        self.assertEqual(0, second.returncode, second.stderr)
        self.assertEqual([], self.calls())
        self.assertNotIn("git push wiederholen", second.stderr)
        self.assertEqual(
            ["refs/heads/b", "refs/heads/y"], self.remote_refs()
        )

    def test_befehl_head_dann_push(self):
        self.git(self.main, "checkout", "-q", "b")

        result = self.pruefen(self.main)

        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_runs_on(self.commits["b"])
        self.assertEqual([self.commits["b"]], self.markers())
        self.assertEqual([], self.remote_refs())
        self.assert_clone_removed()
        self.log.write_text("", encoding="utf-8")

        pushed = self.push(self.main, "b")

        self.assertEqual(0, pushed.returncode, pushed.stderr)
        self.assertEqual([], self.calls())
        self.assertEqual(["refs/heads/b"], self.remote_refs())

    def test_befehl_mit_ref(self):
        result = self.pruefen(self.main, "b")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_runs_on(self.commits["b"])
        self.assertEqual([self.commits["b"]], self.markers())

    def test_befehl_arbeitsbaum_vermerk(self):
        wt = self.tmp / "wt"
        self.git(self.main, "worktree", "add", "-q", "-b", "c", str(wt))

        result = self.pruefen(wt, "b")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([self.commits["b"]], self.markers())
        self.log.write_text("", encoding="utf-8")
        again = self.pruefen(self.main, "b")
        self.assertEqual(0, again.returncode, again.stderr)
        self.assertEqual([], self.calls())
        status = self.git(wt, "status", "--porcelain")
        self.assertEqual("", status.stdout)

    def test_hook_scheitert_ohne_vermerk(self):
        failed = self.push(self.main, "b", STUB_FAIL="run ci:dev")

        self.assertNotEqual(0, failed.returncode)
        self.assertFalse(self.marker(self.commits["b"]).exists())
        self.assertNotIn("git push wiederholen", failed.stderr)
        self.log.write_text("", encoding="utf-8")

        retry = self.push(self.main, "b")

        self.assertEqual(0, retry.returncode, retry.stderr)
        self.assert_runs_on(self.commits["b"])

    def test_befehl_scheitert_ohne_vermerk(self):
        result = self.pruefen(self.main, "b", STUB_FAIL="run ci:dev")

        self.assertNotEqual(0, result.returncode)
        self.assertEqual([], self.markers_or_empty())
        self.assert_clone_removed()
        self.log.write_text("", encoding="utf-8")

        retry = self.push(self.main, "b")

        self.assertEqual(0, retry.returncode, retry.stderr)
        self.assert_runs_on(self.commits["b"])

    def markers_or_empty(self):
        if not (self.git_dir / "push-geprueft").exists():
            return []
        return self.markers()

    def test_unbekannter_ref(self):
        for ref in ("gibt-es-nicht", "-x", ""):
            with self.subTest(ref=ref):
                result = self.pruefen(self.main, ref)

                self.assertNotEqual(0, result.returncode)
                self.assertIn("unbekannter REF", result.stderr)
                self.assertEqual([], self.calls())
                self.assertEqual([], self.markers_or_empty())
                self.assert_clone_removed()

    def test_anderer_commit_trotz_vermerk(self):
        self.pruefen(self.main, "a")
        self.log.write_text("", encoding="utf-8")

        result = self.push(self.main, "b")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_runs_on(self.commits["b"])
        self.assertEqual(
            sorted(self.commits.values()), self.markers()
        )

    def test_mehrere_refs_ohne_vermerk(self):
        self.pruefen(self.main, "b")
        self.log.write_text("", encoding="utf-8")

        result = self.push(self.main, "b:x", "a:z")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_runs_on(self.commits["a"])
        self.assertEqual(
            ["refs/heads/x", "refs/heads/z"], self.remote_refs()
        )

    def test_composer_eintrag_ohne_zeitgrenze(self):
        text = (ROOT / "composer.json").read_text(encoding="utf-8")
        entry = json.loads(text)["scripts"]["push:pruefen"]

        self.assertEqual(
            [
                "Composer\\Config::disableProcessTimeout",
                "sh scripts/push-pruefen.sh",
            ],
            entry,
        )

    def test_composer_run_mit_ref(self):
        composer = shutil.which("composer", path=os.environ["PATH"])
        php = shutil.which("php", path=os.environ["PATH"])
        if composer is None or php is None:
            self.skipTest("composer oder php nicht installiert")
        text = (ROOT / "composer.json").read_text(encoding="utf-8")
        entry = json.loads(text)["scripts"]["push:pruefen"]
        entry[-1] = entry[-1].replace(
            "scripts/push-pruefen.sh", str(PRUEFEN)
        )
        (self.main / "composer.json").write_text(
            json.dumps({"scripts": {"push:pruefen": entry}}),
            encoding="utf-8",
        )

        result = subprocess.run(
            [php, composer, "run", "push:pruefen", "--", "b"],
            cwd=self.main,
            env=dict(self.env, COMPOSER_HOME=str(self.tmp / "ch")),
            capture_output=True,
            text=True,
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assert_runs_on(self.commits["b"])
        self.assertEqual([self.commits["b"]], self.markers())


if __name__ == "__main__":
    unittest.main()
