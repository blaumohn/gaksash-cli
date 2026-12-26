# Klon von SOURCE_REPO_DIR mit dem Arbeitsstand. Ohne DIR ein neuer
# Ordner unter CI_WORK_BASE; mit DIR genau dort (fehlend oder leer).
prepare_repo_dir() {
  local prefix="${1:-ci}" dir="${2:-}"
  if [[ -z "$dir" ]]; then
    dir="$(mktemp -d "$CI_WORK_BASE/${prefix}-XXXXXX")"
  fi
  mkdir -p "$dir"
  dir="$(cd "$dir" && pwd -P)"
  # Der Ordner kann im Container einem anderen Benutzer gehören
  # (tmpfs am Pfad der Projektwurzel): git braucht safe.directory.
  trust_work_repo "$dir"
  clone_source "$dir"
  (cd "$dir" && apply_working_state && commit_working_state)
  echo "$dir"
}

# Klon von SOURCE_REPO_DIR nach DIR. Die Quelle (/repo:ro) kann einem
# anderen Benutzer gehören (GitHub: runner, Container: ci); git prüft
# sie und ihr .git. Das Vertrauen gilt nur für diesen Klonbefehl und
# den upload-pack, den er startet (-c erreicht ihn nicht); nichts davon
# geht in die Umgebung.
clone_source() {
  local dir="${1:?dir fehlt}" src="$SOURCE_REPO_DIR" trust
  printf -v trust -- '-c safe.directory=%q -c safe.directory=%q' \
    "$src" "$src/.git"
  git -c safe.directory="$src" -c safe.directory="$src/.git" \
    clone --local --no-hardlinks \
    --upload-pack "git $trust upload-pack" "$src" "$dir"
}

# Arbeitskopie für die Schritte von bin/ci: Pfad in WORK_REPO_DIR,
# safe.directory für sie in der Umgebung (auch für Kindprozesse). Nicht
# in $(...) aufrufen, sonst geht die Umgebung verloren.
prepare_work_repo() {
  local dir
  dir="$(prepare_repo_dir "$@")"
  # Gelesen von bin/ci.
  # shellcheck disable=SC2034
  WORK_REPO_DIR="$dir"
  trust_work_repo "$dir"
}

# safe.directory nur für DIR, über GIT_CONFIG_COUNT/KEY/VALUE im
# Prozess und seinen Kindern. Vorhandene Werte zählen weiter; globale
# und Repo-Konfiguration des Menschen bleiben unberührt.
trust_work_repo() {
  local dir="${1:?dir fehlt}" count="${GIT_CONFIG_COUNT:-0}"
  export "GIT_CONFIG_KEY_${count}=safe.directory"
  export "GIT_CONFIG_VALUE_${count}=$dir"
  export GIT_CONFIG_COUNT=$((count + 1))
}

# Test-Commit in der Arbeitskopie ohne deren Hooks: Die Hooks (aus
# composer install) brauchen .venv, die setup erst später anlegt. Der
# Hook-Pfad gilt nur für diesen Aufruf; Hooks des Menschen bleiben.
# commit_test_case TESTFALL NACHRICHT: bei Fehler Exit 1 mit Testfall.
commit_test_case() {
  local test_case="${1:?testfall fehlt}" message="${2:?nachricht fehlt}"
  git -c core.hooksPath=/dev/null \
    -c user.name="CI Test" -c user.email="ci@test.invalid" \
    commit -q -m "$message" >&2 \
    || {
      echo "bin/ci: Testfall $test_case: Test-Commit gescheitert" >&2
      exit 1
    }
}

apply_working_state() {
  apply_tracked_working_diff
  copy_untracked_working_files
}

commit_working_state() {
  [[ -z "$(git status --porcelain)" ]] && return 0
  git add -A
  git -c core.hooksPath=/dev/null \
    -c user.name="CI Test" -c user.email="ci@test.invalid" \
    commit -m "tmp: lokaler Arbeitsstand" >&2
}

apply_tracked_working_diff() {
  local diff
  diff="$(git -C "$SOURCE_REPO_DIR" -c safe.directory="$SOURCE_REPO_DIR" diff --binary HEAD)"
  if [[ -z "$diff" ]]; then
    return 0
  fi
  echo "$diff" | git apply --whitespace=nowarn
}

copy_untracked_working_files() {
  git -C "$SOURCE_REPO_DIR" -c safe.directory="$SOURCE_REPO_DIR" ls-files --others --exclude-standard \
    | while IFS= read -r f; do
        copy_untracked_working_file "$f"
      done
}

copy_untracked_working_file() {
  local file="$1"
  mkdir -p "$(dirname "$file")"
  cp "$SOURCE_REPO_DIR/$file" "$file"
}

# Name des Pakets aus der composer.json in DIR.
package_name() {
  local dir="${1:?dir fehlt}"
  # PHP-Code: $-Variablen gehören PHP, nicht der Shell.
  # shellcheck disable=SC2016
  php -d display_errors=stderr -r '
    $data = json_decode(
        (string) file_get_contents($argv[1] . "/composer.json"),
        true,
        flags: JSON_THROW_ON_ERROR
    );
    echo ($data["name"] ?? ""), "\n";
  ' "$dir"
}

# Paketwurzel im Klon WORK: der Klon, wenn er das Paket NAME selbst ist
# (Gerüst-Repo), sonst WORK/vendor/NAME.
work_package_root() {
  local work="${1:?work fehlt}" name="${2:?name fehlt}"
  if [[ "$(package_name "$work")" == "$name" ]]; then
    printf '%s\n' "$work"
    return
  fi
  printf '%s\n' "$work/vendor/$name"
}
