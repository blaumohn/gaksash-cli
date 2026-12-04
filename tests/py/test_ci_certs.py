"""Testzertifikate der CI bestehen die strenge X.509-Prüfung."""

import shutil
import socket
import ssl
import subprocess
import tempfile
import threading
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
CI_DIR = ROOT / "tests/ci"
SCRIPT = CI_DIR / "make-ci-certs.sh"
OLD_DIR = ROOT / "tests/py/fixtures/ci-certs-alt"
CERT_FILES = ("ca.key", "ca.crt", "mailpit.key", "mailpit.crt")


def handshake(cert_dir, hostname="mailpit"):
    """TLS-Handshake gegen einen lokalen Server mit mailpit.crt.

    Der Client prüft mit ca.crt als einziger Vertrauensbasis und
    setzt VERIFY_X509_STRICT ausdrücklich, unabhängig von der
    Python-Version.
    """
    server_ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    server_ctx.load_cert_chain(
        cert_dir / "mailpit.crt", cert_dir / "mailpit.key"
    )
    client_ctx = ssl.create_default_context(
        cafile=str(cert_dir / "ca.crt")
    )
    client_ctx.verify_flags |= ssl.VERIFY_X509_STRICT

    with socket.create_server(("127.0.0.1", 0)) as listener:
        listener.settimeout(10)
        port = listener.getsockname()[1]

        def serve():
            try:
                conn, _ = listener.accept()
                with server_ctx.wrap_socket(conn, server_side=True):
                    pass
            except (OSError, ssl.SSLError):
                pass

        thread = threading.Thread(target=serve, daemon=True)
        thread.start()
        try:
            with (
                socket.create_connection(
                    ("127.0.0.1", port), timeout=10
                ) as raw,
                client_ctx.wrap_socket(
                    raw, server_hostname=hostname
                ) as tls,
            ):
                return tls.version()
        finally:
            thread.join(timeout=10)


def extensions(cert):
    result = subprocess.run(
        ["openssl", "x509", "-in", str(cert), "-noout", "-text"],
        capture_output=True,
        text=True,
        check=True,
    )
    return result.stdout


class RepoCertsTest(unittest.TestCase):
    def test_handshake_with_strict_check(self):
        self.assertIsNotNone(handshake(CI_DIR))

    def test_other_hostname_fails(self):
        with self.assertRaises(ssl.SSLCertVerificationError) as ctx:
            handshake(CI_DIR, hostname="localhost")
        self.assertIn("CERTIFICATE_VERIFY_FAILED", str(ctx.exception))

    def test_old_pair_fails_strict_check(self):
        with self.assertRaises(ssl.SSLCertVerificationError) as ctx:
            handshake(OLD_DIR)
        self.assertIn("CERTIFICATE_VERIFY_FAILED", str(ctx.exception))

    def test_ca_extensions(self):
        text = extensions(CI_DIR / "ca.crt")
        self.assertIn("Version: 3", text)
        self.assertRegex(text, r"Basic Constraints: critical\s+CA:TRUE")
        self.assertRegex(
            text, r"Key Usage: critical\s+Certificate Sign, CRL Sign"
        )
        self.assertIn("Subject Key Identifier", text)

    def test_mailpit_extensions(self):
        text = extensions(CI_DIR / "mailpit.crt")
        self.assertRegex(text, r"Basic Constraints:\s+CA:FALSE")
        self.assertRegex(
            text, r"Extended Key Usage:\s+TLS Web Server Authentication"
        )
        self.assertRegex(
            text, r"(?m)Subject Alternative Name:\s+DNS:mailpit$"
        )
        self.assertIn("Subject Key Identifier", text)
        self.assertIn("Authority Key Identifier", text)


class ScriptCertsTest(unittest.TestCase):
    def test_script_writes_pair_to_given_dir(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp) / "certs"
            subprocess.run(
                ["sh", str(SCRIPT), str(out)],
                capture_output=True,
                check=True,
            )
            self.assertEqual(
                sorted(p.name for p in out.iterdir()),
                sorted(CERT_FILES),
            )
            self.assertIsNotNone(handshake(out))
            with self.assertRaises(ssl.SSLCertVerificationError):
                handshake(out, hostname="localhost")

    def test_script_without_dir_writes_next_to_script(self):
        """Ohne Ordner schreibt das Skript in seinen eigenen Ordner.

        Geprüft an einer Kopie, damit tests/ci unberührt bleibt.
        """
        with tempfile.TemporaryDirectory() as tmp:
            ci_dir = Path(tmp) / "ci"
            ci_dir.mkdir()
            script = ci_dir / SCRIPT.name
            shutil.copy2(SCRIPT, script)
            subprocess.run(
                ["sh", str(script)],
                cwd=tmp,
                capture_output=True,
                check=True,
            )
            self.assertEqual(
                sorted(p.name for p in ci_dir.iterdir()),
                sorted((*CERT_FILES, SCRIPT.name)),
            )
            self.assertEqual(
                sorted(p.name for p in Path(tmp).iterdir()), ["ci"]
            )
            self.assertIsNotNone(handshake(ci_dir))


if __name__ == "__main__":
    unittest.main()
