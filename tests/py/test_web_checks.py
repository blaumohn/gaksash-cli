import json
import subprocess
import tempfile
import textwrap
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]


def run_web_check(
    script: str, *args: str
) -> subprocess.CompletedProcess:
    return subprocess.run(
        ["bash", "-c", textwrap.dedent(script), "web-check", *args],
        cwd=REPO_ROOT,
        capture_output=True,
        text=True,
    )


def write_template(base, name, pages, contact):
    """Vorlage unter base/name mit Seiten und Kontaktweg in der
    Site-Definition; liefert den Pfad."""
    template = Path(base) / name
    (template / "build").mkdir(parents=True)
    lines = ["modules:", "  - module: contact", f"    path: {contact}"]
    lines.append("pages:")
    for number, page in enumerate(pages):
        lines += [f"  - path: {page}", f"    artifact: s{number}.html"]
    (template / "build/site.yaml").write_text("\n".join(lines) + "\n")
    return str(template)


class WebChecksTest(unittest.TestCase):
    def template(self, name, pages, contact):
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        return write_template(base.name, name, pages, contact)

    def config(self, template=None, langs="de,en"):
        if template is None:
            template = self.template(
                "vorlage", ["/", "/leistungen"], "/kontakt"
            )
        base = tempfile.TemporaryDirectory()
        self.addCleanup(base.cleanup)
        path = Path(base.name) / "config.json"
        values = {"TEMPLATE_PATH": template, "CONTENT_LANGS": langs}
        path.write_text(json.dumps({"values": values}))
        return str(path)

    def env_lines(self, stdout):
        return dict(
            line.split("=", 1) for line in stdout.strip().splitlines()
        )

    def test_smoke_checks_setzt_playwright_base_url(self):
        result = run_web_check(
            r"""
            . scripts/web_checks.sh
            PIPELINE=dev
            npm() {
              printf 'PLAYWRIGHT_BASE_URL=%s\n' "$PLAYWRIGHT_BASE_URL"
            }
            run_smoke_checks "$1" http://example.test/
            """,
            self.config(),
        )

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn(
            "PLAYWRIGHT_BASE_URL=http://example.test", result.stdout
        )

    def test_smoke_checks_lesen_site_und_sprachen_aus_config(self):
        for name, pages, contact in [
            ("erste", ["/", "/leistungen", "/werkstuecke"], "/kontakt"),
            ("zweite", ["/", "/cv", "/blog"], "/contact"),
        ]:
            template = self.template(name, pages, contact)
            with self.subTest(template=name):
                result = run_web_check(
                    r"""
                    . scripts/web_checks.sh
                    PIPELINE=dev
                    CONTENT_LANGS=xx
                    npm() {
                      printf 'SMOKE_SITE=%s\n' "$SMOKE_SITE"
                      printf 'CONTENT_LANGS=%s\n' "$CONTENT_LANGS"
                      printf 'SCRIPT=%s\n' "$*"
                    }
                    cli() { printf 'cli aufgerufen\n' >&2; return 9; }
                    run_smoke_checks "$1" http://example.test
                    """,
                    self.config(template, "de,es"),
                )

                self.assertEqual(0, result.returncode, result.stderr)
                env = self.env_lines(result.stdout)
                site = json.loads(env["SMOKE_SITE"])
                self.assertEqual(pages, site["pages"])
                self.assertEqual(contact, site["contact"])
                self.assertEqual("de,es", env["CONTENT_LANGS"])
                self.assertEqual(
                    f"--prefix {REPO_ROOT} run qa:smoke", env["SCRIPT"]
                )
                self.assertNotIn("cli aufgerufen", result.stderr)

    def test_a11y_checks_lesen_site_aus_kompilierter_config(self):
        result = run_web_check(
            r"""
            . scripts/web_checks.sh
            npm() {
              printf 'SMOKE_SITE=%s\n' "$SMOKE_SITE"
              printf 'CONTENT_LANGS=%s\n' "$CONTENT_LANGS"
              printf 'SCRIPT=%s\n' "$*"
            }
            run_accessibility_checks "$1" http://example.test
            """,
            self.config(langs="de"),
        )

        self.assertEqual(0, result.returncode, result.stderr)
        env = self.env_lines(result.stdout)
        self.assertEqual(
            "/kontakt", json.loads(env["SMOKE_SITE"])["contact"]
        )
        self.assertEqual("de", env["CONTENT_LANGS"])
        self.assertEqual(
            f"--prefix {REPO_ROOT} run qa:a11y", env["SCRIPT"]
        )

    def test_smoke_checks_ohne_site_definition_bricht_ab(self):
        result = run_web_check(
            r"""
            . scripts/web_checks.sh
            npm() { printf 'npm aufgerufen\n'; }
            run_smoke_checks "$1" http://example.test
            """,
            self.config("vorlagen/gibt-es-nicht"),
        )

        self.assertNotEqual(0, result.returncode)
        self.assertNotIn("npm aufgerufen", result.stdout)
        self.assertIn("vorlagen/gibt-es-nicht", result.stderr)

    def test_smoke_checks_gibt_npm_fehlercode_zurueck(self):
        result = run_web_check(
            r"""
            . scripts/web_checks.sh
            PIPELINE=dev
            npm() { return 1; }
            run_smoke_checks "$1" http://example.test
            """,
            self.config(),
        )

        self.assertNotEqual(0, result.returncode)

    def test_a11y_artefakt_test_nutzt_bestehende_runtime_config(self):
        result = run_web_check(
            r"""
            . scripts/web_checks.sh
            PIPELINE=preview
            calls=()
            cli() { calls+=("$*"); }
            cp() { calls+=("cp $*"); }
            with_dev_server() { calls+=("server $*"); }
            run_html_quality_checks() { calls+=("html $*"); }
            run_artifact_html_accessibility_checks /tmp/deploy
            printf '%s\n' "${calls[@]}"
            """
        )

        self.assertEqual(0, result.returncode)
        self.assertEqual(
            [
                "html /tmp/deploy/var/cache/html",
                "server /tmp/deploy/public run_accessibility_checks"
                " /tmp/deploy/var/config/config.json",
            ],
            result.stdout.strip().splitlines(),
        )

    def test_sftp_upload_importiert_deploy_und_runtime_config(self):
        result = run_web_check(
            r"""
            . scripts/pipeline_lib.sh
            PIPELINE=preview
            cli() { printf '%s\n' "$*"; }
            sftp_upload
            """
        )

        self.assertEqual(0, result.returncode)
        self.assertEqual(
            "python preview --phase deploy --phase runtime "
            "scripts/sftp-deploy.py",
            result.stdout.strip(),
        )

    def test_a11y_artefakt_test_gibt_server_fehler_zurueck(self):
        result = run_web_check(
            r"""
            . scripts/web_checks.sh
            PIPELINE=preview
            calls=()
            cli() { calls+=("$*"); }
            cp() { calls+=("cp $*"); }
            with_dev_server() { calls+=("server $*"); return 7; }
            run_html_quality_checks() { calls+=("html $*"); }
            run_artifact_html_accessibility_checks /tmp/deploy
            status=$?
            printf '%s\n' "${calls[@]}"
            exit "$status"
            """
        )

        self.assertEqual(7, result.returncode)
        self.assertEqual(
            [
                "html /tmp/deploy/var/cache/html",
                "server /tmp/deploy/public run_accessibility_checks"
                " /tmp/deploy/var/config/config.json",
            ],
            result.stdout.strip().splitlines(),
        )


if __name__ == "__main__":
    unittest.main()
