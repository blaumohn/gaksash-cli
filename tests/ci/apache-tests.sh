#!/usr/bin/env bash
# Python-Tests mit Marker apache (echter Apache mit mod_php) im Dienst
# apache-test: Klon des Arbeitsstands wie bin/ci, Abhängigkeiten wie im
# Dev-Lauf, dann nur pytest -m apache. Die übrigen Python-Tests laufen
# im Dienst dev-smoke.
set -euo pipefail
set -E
trap 'echo "[apache-tests] Fehler in Zeile $LINENO: $BASH_COMMAND" >&2' ERR

SOURCE_REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
. "$SOURCE_REPO_DIR/scripts/shell_env.sh"
. "$SOURCE_REPO_DIR/scripts/ci_clone_lib.sh"
. "$SOURCE_REPO_DIR/scripts/pipeline_output.sh"

require_nonempty CI_WORK_BASE

main() {
  local work_dir

  work_dir="$(prepare_repo_dir apache)"
  cd "$work_dir"

  run_step "Abhängigkeiten installieren" composer install:ci
  run_step "Python-Venv" python3 -m venv .venv
  run_step "Python-Pakete" .venv/bin/python -m pip install -q \
    -r requirements.txt
  run_step "Node-Pakete" npm install --loglevel=error
  run_step "Apache-Tests" .venv/bin/python -m pytest -q \
    -p no:cacheprovider --strict-markers -m apache tests/py
}

main "$@"
