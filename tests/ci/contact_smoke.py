import json
import subprocess
import sys
from html.parser import HTMLParser
from pathlib import Path

import requests
from mailpit import MailpitClient, message_subject, message_to_address

from cli.py.deploy.exceptions import DeployConflictError
from cli.py.deploy.sftp_lib import SftpClient
from cli.py.deploy.slot_store import SlotStore
from cli.py.pipeline_cfg import PipelineCfg

APP_ROOT = Path(__file__).resolve().parents[2]
SITE_PATHS = APP_ROOT / "scripts" / "site-paths.py"
USAGE = (
    "Aufruf: contact_smoke.py CONFIG_JSON "
    "(kompilierte Konfiguration des Artefakts)"
)


class CaptchaParser(HTMLParser):
    def __init__(self):
        super().__init__()
        self.captcha_id = ""

    def handle_starttag(self, tag, attrs):
        if tag != "input":
            return
        values = dict(attrs)
        if values.get("name") == "captcha_id":
            self.captcha_id = values.get("value", "")


def main() -> int:
    if len(sys.argv) != 2:
        print(f"[contact-smoke] {USAGE}", file=sys.stderr)
        return 1
    try:
        contact_path = site_contact_path(sys.argv[1])
        deploy_cfg = PipelineCfg("deploy")
        runtime_cfg = PipelineCfg("runtime")
        smoke = ContactSmoke(deploy_cfg, runtime_cfg, contact_path)
        smoke.run()
        return 0
    except (
        KeyError,
        RuntimeError,
        requests.exceptions.RequestException,
    ) as exc:
        print(str(exc), file=sys.stderr)
        return 1


def site_contact_path(config: str) -> str:
    """Kontaktweg aus der Site-Definition zur Konfiguration."""
    result = subprocess.run(
        [sys.executable, str(SITE_PATHS), config],
        capture_output=True,
        text=True,
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError(
            "[contact-smoke] Site-Definition nicht lesbar: "
            f"{result.stderr.strip()}"
        )
    contact = json.loads(result.stdout).get("contact")
    if not contact:
        raise RuntimeError(
            f"[contact-smoke] Site-Definition zu {config} "
            "ohne Modul contact"
        )
    return contact


class ContactSmoke:
    def __init__(self, deploy_cfg, runtime_cfg, contact_path):
        self.deploy_cfg = deploy_cfg
        self.runtime_cfg = runtime_cfg
        self.mailpit = MailpitClient()
        self.root_url = deploy_cfg["APP_ROOT_URL"].rstrip("/")
        if not self.root_url:
            raise RuntimeError("[contact-smoke] APP_ROOT_URL fehlt")
        self.contact_url = self.root_url + contact_path
        self.lang = runtime_cfg["CONTENT_LANGS"].split(",")[0]

    def run(self) -> None:
        with SftpClient(self.deploy_cfg) as sftp:
            captcha_id = self.fetch_captcha_id()
            app_slot = self.read_active_app_slot(sftp)
            solution = self.read_captcha_solution(
                sftp, app_slot, captcha_id
            )
            total_before = self.mailpit_message_total()
            self.submit_contact_form(captcha_id, solution)
            total_after = self.mailpit_message_total()

        self.assert_mail_received(total_before, total_after)
        self.assert_contact_mail_content()
        print("[contact-smoke] OK: Formular-Mail empfangen")

    def fetch_captcha_id(self) -> str:
        response = requests.get(
            self.contact_url,
            headers={"Accept-Language": self.lang},
            timeout=10,
        )
        response.raise_for_status()
        captcha_id = extract_captcha_id(response.text)
        if not captcha_id:
            raise RuntimeError(
                "[contact-smoke] Captcha-ID nicht gefunden"
            )
        return captcha_id

    def read_active_app_slot(self, sftp) -> str:
        try:
            slot_map = SlotStore(sftp).current_slot_map()
        except DeployConflictError as e:
            raise RuntimeError(
                f"[contact-smoke] Aktiver App-Slot fehlt: {e}"
            ) from e
        if slot_map is None:
            raise RuntimeError("[contact-smoke] Aktiver App-Slot fehlt")
        return slot_map.app.label

    def read_captcha_solution(
        self, sftp, app_slot: str, captcha_id: str
    ) -> str:
        path = f"app-{app_slot}/var/tmp/captcha/{captcha_id}.json"
        raw = sftp.read_file(path)
        if not raw:
            raise RuntimeError(
                "[contact-smoke] Captcha-State fehlt: "
                f"{captcha_id} ({path})"
            )
        data = json.loads(raw)
        solution = str(data.get("solution_text", ""))
        if not solution:
            raise RuntimeError(
                f"[contact-smoke] Captcha-Lösung fehlt: {captcha_id}"
            )
        return solution

    def submit_contact_form(
        self, captcha_id: str, solution: str
    ) -> None:
        response = requests.post(
            self.contact_url,
            headers={"Accept-Language": self.lang},
            data={
                "name": "CI Test",
                "email": "ci@ci.invalid",
                "message": "Testformular aus CI",
                "captcha_id": captcha_id,
                "captcha_answer": solution,
            },
            timeout=10,
        )
        if response.status_code != 200:
            raise RuntimeError(
                f"[contact-smoke] Formular-POST fehlgeschlagen "
                f"(HTTP {response.status_code})"
            )

    def mailpit_message_total(self) -> int:
        return self.mailpit.message_total()

    def assert_mail_received(
        self, total_before: int, total_after: int
    ) -> None:
        if total_after > total_before:
            return
        raise RuntimeError(
            "[contact-smoke] Keine neue Mail nach Formular-Submit"
        )

    def assert_contact_mail_content(self) -> None:
        subject, to_address = self.latest_mail_subject_and_to()
        expected_to = self.runtime_cfg["MAIL_TO_EMAIL"]
        if "/Contact]" not in subject:
            raise RuntimeError(
                "[contact-smoke] Unerwartetes Mail-Subjekt: "
                f"{subject!r}"
            )
        if to_address != expected_to:
            raise RuntimeError(
                "[contact-smoke] Unerwarteter Empfänger: "
                f"{to_address!r}"
            )

    def latest_mail_subject_and_to(self) -> tuple[str, str]:
        message = self.mailpit.latest_message()
        return message_subject(message), message_to_address(message)


def extract_captcha_id(html: str) -> str:
    parser = CaptchaParser()
    parser.feed(html)
    return parser.captcha_id


if __name__ == "__main__":
    sys.exit(main())
