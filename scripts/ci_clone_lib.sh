# Klon von SOURCE_REPO_DIR mit dem Arbeitsstand. Ohne DIR ein neuer
# Ordner unter CI_WORK_BASE; mit DIR genau dort (fehlend oder leer).
prepare_repo_dir() {
  local prefix="${1:-ci}" dir="${2:-}"
  if [[ -z "$dir" ]]; then
    dir="$(mktemp -d "$CI_WORK_BASE/${prefix}-XXXXXX")"
  fi
  git clone --local --no-hardlinks "$SOURCE_REPO_DIR" "$dir"
  (cd "$dir" && apply_working_state && commit_working_state)
  echo "$dir"
}

apply_working_state() {
  apply_tracked_working_diff
  copy_untracked_working_files
}

commit_working_state() {
  [[ -z "$(git status --porcelain)" ]] && return 0
  git add -A
  git -c user.name="CI Test" -c user.email="ci@test.invalid" \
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
