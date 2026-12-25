# shellcheck shell=sh
# Prueft einen Commit wie der Pre-Push-Hook, ohne Verbindung zu
# GitHub, und legt danach den Vermerk an (push-geprueft/<Commit> im
# gemeinsamen Git-Verzeichnis). Ein spaeterer git push desselben
# Commits prueft nicht erneut.
# Aufruf: sh scripts/push-pruefen.sh [REF]   (Vorgabe: HEAD)
#         composer run push:pruefen [-- REF]
set -eu

SCRIPT_DIR=$(cd -- "$(dirname "$0")" && pwd)
HOOK="$SCRIPT_DIR/hooks/pre-push"
NULL_OID=0000000000000000000000000000000000000000

main() {
    if [ "$#" -gt 1 ]; then
        printf 'Aufruf: push-pruefen.sh [REF]\n' >&2
        exit 2
    fi
    ref="${1-HEAD}"
    commit=$(resolve_commit "$ref") || {
        printf 'Fehler: unbekannter REF: %s\n' "$ref" >&2
        exit 1
    }
    # Dieselbe Zeile, die git dem Hook auf stdin gibt:
    # <lokaler Ref> <lokaler Commit> <entfernter Ref>
    # <entfernter Commit>
    printf '%s %s %s %s\n' "$ref" "$commit" "$ref" "$NULL_OID" |
        sh "$HOOK"
}

resolve_commit() {
    ref="$1"
    case "$ref" in
        "" | -*) return 1 ;;
    esac
    git rev-parse --verify --quiet "$ref^{commit}"
}

main "$@"
