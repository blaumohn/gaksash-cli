import argparse
import sys

from cli.py.mail.smtp_lib import verify_auth
from cli.py.pipeline_cfg import PipelineCfg
from cli.py.util.roots import package_root

TAG = "[smtp-credentials-check]"
CI_CA_FILE = str(package_root() / "tests/ci/ca.crt")


def main():
    args = parse_args()
    cafile = CI_CA_FILE if args.ci_ca_cert else None
    try:
        cfg = PipelineCfg("runtime")
        verify_auth(cfg, cafile)
        print(f"{TAG} OK: Anmeldedaten gültig")
    except RuntimeError as exc:
        print(str(exc), file=sys.stderr)
        sys.exit(1)


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser()
    parser.add_argument("--ci-ca-cert", action="store_true", default=False)
    return parser.parse_args()


if __name__ == "__main__":
    main()
