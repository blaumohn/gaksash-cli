# Teilskripte und Ressourcen aus der Paketwurzel
# (scripts/package_root.sh), Daten aus dem Arbeitsordner.
# shellcheck source=scripts/package_root.sh
. "$(dirname "${BASH_SOURCE[0]}")/package_root.sh"
require_package_file scripts/pipeline_output.sh
# shellcheck source=scripts/pipeline_output.sh
. "$PACKAGE_ROOT/scripts/pipeline_output.sh"
require_package_file scripts/web_checks.sh
# shellcheck source=scripts/web_checks.sh
. "$PACKAGE_ROOT/scripts/web_checks.sh"

CONTENT_SFTP_FETCHED=0
DEMO_SITES=()

run_pipeline() {
  local deploy_dir='' is_dev='' site
  local -a ci_ca_cert_arg=()

  if [[ $PIPELINE == dev ]]; then
    is_dev=1
  else
    deploy_dir="${1:?deploy_dir fehlt}"
    [[ "${2:-}" == "--ci-ca-cert" ]] && ci_ca_cert_arg=("$2")
  fi

  require_nonempty PIPELINE

  write_pipeline_config_from_stdin

  if [[ $is_dev ]]; then
    load_demo_sites || exit 1
  fi

  pipeline_report_start
  run_step "Setup ($PIPELINE)" pipeline_setup "$is_dev"

  if [[ $is_dev ]]; then
    for site in "${DEMO_SITES[@]}"; do
      run_step "Setup $site ($PIPELINE)" site_cli "$site" setup "$PIPELINE"
    done
  else
    run_step "SMTP-Auth-Prüfung" run_smtp_credentials_check "${ci_ca_cert_arg[@]}"
    run_step "Content-Daten" prepare_content_data
  fi

  run_step "Build ($PIPELINE)" pipeline_build
  # run_step "Tests" run_unit_and_feature_tests

  if [[ $is_dev ]]; then
    run_dev_test_steps
    run_step "HTTP-Smoke lokal" with_dev_server "public" run_smoke_checks \
      var/config/config.json
    run_step "Link-Check lokal" with_dev_server "public" run_link_checks
    for site in "${DEMO_SITES[@]}"; do
      run_step "Build $site ($PIPELINE)" site_cli "$site" build "$PIPELINE"
      run_step "HTTP-Smoke $site" with_dev_server "public" run_smoke_checks \
        var/config/config.json
      run_step "Link-Check $site" with_dev_server "public" run_link_checks
    done
    return
  fi

  run_step "Deploy-Artefakt" prepare_deploy "$deploy_dir"
  run_step "Artefakt-HTTP-Smoke" with_dev_server "$deploy_dir/public" \
    run_smoke_checks "$deploy_dir/var/config/config.json"
  run_step "Artefakt-HTML/A11y-QA" run_artifact_html_accessibility_checks "$deploy_dir"
  run_step "Artefakt-Link-Check" with_dev_server "$deploy_dir/public" run_link_checks
  run_step "SFTP-Deploy"           deploy
  reset_content_sftp_if_used
}

# Tests des Dev-Laufs: Ist das Gerüst das Wurzelpaket, die Grenzprüfung
# (composer lint:grenze), seine Suite (PHP, Python), die Suiten der
# Vorlagen und der Verbraucher-Test; sonst die eigenen Tests des
# Projekts.
run_dev_test_steps() {
  if geruest_is_root_package; then
    run_geruest_suite
  else
    run_project_tests
  fi
}

# Das Gerüst ist das Wurzelpaket, wenn die Paketwurzel der
# Arbeitsordner ist (scripts/package_root.sh); unter vendor/ eines
# Projekts nicht.
geruest_is_root_package() {
  [[ "$PACKAGE_ROOT" == "$(pwd -P)" ]]
}

run_geruest_suite() {
  run_step "Grenzprüfung" composer lint:grenze
  run_step "Tests Gerüst PHP" composer test:php
  run_step "Tests Gerüst Python" \
    env CI_REQUIRE_TEMPLATE_DEPS=1 composer test:python
  run_step "Tests Vorlagen" \
    env CI_REQUIRE_TEMPLATE_DEPS=1 composer test:vorlagen
  run_step "Verbraucher-Test" composer test:consumer
  run_step "QA-Tooling-Selbsttest" package_npm run qa:tooling
}

# Eigene Tests des Projekts: das composer-Skript test, wenn es die
# composer.json des Arbeitsordners führt, sonst Hinweis und weiter.
run_project_tests() {
  if ! project_has_composer_script test; then
    ci_note "Hinweis: composer-Skript test fehlt," \
      "Schritt Tests Projekt übersprungen" >&2
    return 0
  fi
  run_step "Tests Projekt" \
    env COMPOSER_PROCESS_TIMEOUT=0 composer run-script test
}

# Führt die composer.json des Arbeitsordners das Skript NAME?
project_has_composer_script() {
  local name="${1:?name fehlt}"
  [[ -f composer.json ]] || return 1
  # PHP-Code: $-Variablen gehören PHP, nicht der Shell.
  # shellcheck disable=SC2016
  php -d display_errors=stderr -r '
    $data = json_decode(
        (string) file_get_contents("composer.json"),
        true,
        flags: JSON_THROW_ON_ERROR
    );
    $scripts = is_array($data) ? ($data["scripts"] ?? null) : null;
    exit(is_array($scripts) && isset($scripts[$argv[1]]) ? 0 : 1);
  ' "$name"
}

# Demo-Sites der CI: versionierte Liste außerhalb des Gerüsts, je Zeile
# ein Site-Ordner relativ zum App-Root; Leerzeilen und Zeilen mit # am
# Anfang zählen nicht. Pfad über CI_DEMO_SITES_FILE.
demo_sites_file() {
  printf '%s\n' "${CI_DEMO_SITES_FILE:-pipeline-config/demo-sites.txt}"
}

demo_sites() {
  local list line
  list="$(demo_sites_file)"
  if [[ ! -f "$list" ]]; then
    ci_note "Hinweis: Demo-Site-Liste fehlt ($list), keine Demo-Sites" >&2
    return 0
  fi
  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    line="${line#"${line%%[![:space:]]*}"}"
    line="${line%"${line##*[![:space:]]}"}"
    [[ -z "$line" || "$line" == \#* ]] && continue
    printf '%s\n' "$line"
  done < "$list"
}

# Liest die Liste nach DEMO_SITES und prüft je Eintrag Ordner und
# Site-Datei der Pipeline; Fehler vor dem ersten Setup.
load_demo_sites() {
  local list site missing=0
  list="$(demo_sites_file)"
  mapfile -t DEMO_SITES < <(demo_sites)
  for site in "${DEMO_SITES[@]}"; do
    if [[ ! -d "$site" ]]; then
      echo "[ci] Fehler: $list: Site-Ordner fehlt: $site" >&2
      missing=1
    elif [[ ! -f "$site/$PIPELINE.yaml" ]]; then
      echo "[ci] Fehler: $list: Site-Datei fehlt: $site/$PIPELINE.yaml" >&2
      missing=1
    fi
  done
  return "$missing"
}

# bin/cli des Pakets; Projektwurzel ist der Arbeitsordner, sofern
# APP_PROJECT_ROOT nichts anderes sagt.
cli() {
  local cli_path
  cli_path="$(package_file bin/cli)" || return 1
  APP_PROJECT_ROOT="${APP_PROJECT_ROOT:-$PWD}" php "$cli_path" "$@"
}

# bin/cli mit den Site-Werten aus SITE/<PIPELINE>.yaml (scripts/site.py
# des Pakets); ohne SITE bin/cli direkt.
site_cli() {
  local site="$1" site_py
  shift
  if [[ -z "$site" ]]; then
    cli "$@"
    return
  fi
  site_py="$(package_file scripts/site.py)" || return 1
  APP_PROJECT_ROOT="${APP_PROJECT_ROOT:-$PWD}" \
    "$(site_python)" "$site_py" "$site" "$@"
}

# Python mit PyYAML: .venv nach dem Setup, vorher das System-Python.
site_python() {
  if [[ -x .venv/bin/python ]]; then
    printf '%s\n' .venv/bin/python
    return
  fi
  printf '%s\n' python3
}

# bin/cli für die Site des Laufs: CI_SITE (Preview-Testfall test-site)
# oder, leer, die Instanz.
pipeline_cli() {
  site_cli "${CI_SITE:-}" "$@"
}

pipeline_setup() {
  local is_dev="$1"

  pipeline_cli setup "$PIPELINE" ${is_dev:+--with-sample-content}
}

pipeline_build() {
  pipeline_cli build "$PIPELINE"
}

write_pipeline_config_from_stdin() {
  local config_file=".local/${PIPELINE}.yaml"
  [[ -f "$config_file" ]] && return
  [[ -t 0 ]] && return
  mkdir -p .local
  filter_empty_yaml_values > "$config_file"
}

filter_empty_yaml_values() {
  awk '
    /^[a-zA-Z]/ { pending=$0; next }
    /: ""$/      { next }
    { if (pending) { print pending; pending="" }; print }
  '
}

run_unit_and_feature_tests() {
  if [ ! -x vendor/bin/phpunit ]; then
    echo "PHPUnit nicht installiert; PHP-Tests werden übersprungen."
    composer test:python
    return
  fi

  composer test
}

prepare_deploy() {
  local deploy_dir="${1:?deploy_dir fehlt}"
  prepare_deploy_dir "$deploy_dir"
  verify_artifact "$deploy_dir"
}

prepare_deploy_dir() {
  local deploy_dir="${1:?deploy_dir fehlt}"
  rm -rf "$deploy_dir"
  mkdir -p "$deploy_dir/var/cache"
  cp -a public "$deploy_dir/"
  install_bundle_vendor "$deploy_dir" || return 1
  cp -a var/cache/html "$deploy_dir/var/cache/"
  # Twig-Zwischenstufe nur, wenn die Vorlage Twig nutzt.
  if [[ -d var/cache/templates ]]; then
    cp -a var/cache/templates "$deploy_dir/var/cache/"
  fi
  mkdir -p "$deploy_dir/var/config"
  cp -a var/config/config.json "$deploy_dir/var/config/config.json"
  copy_slot_htaccess "var" "$deploy_dir/var/.htaccess"
  copy_template_runtime "$deploy_dir"
}

# vendor des Bündels: eigene Installation ohne Dev-Pakete aus
# composer.json und composer.lock des Arbeitsordners; dessen vendor
# bleibt unberührt. Composer schreibt den Abstand zur Projektwurzel in
# die Autoload-Dateien, deshalb entsteht der Ordner neben vendor und
# zieht danach um. Läuft als Subshell: Der EXIT-Trap räumt auf, den
# Fehler meldet der Aufrufer.
install_bundle_vendor() (
  trap - ERR
  deploy_dir="${1:?deploy_dir fehlt}"
  stage="$PWD/.vendor-buendel-$$"
  trap 'rm -rf "$stage" "$stage.json" "$stage.lock"' EXIT
  rm -rf "$stage" || exit 1
  write_bundle_composer_files "$stage" || exit 1
  COMPOSER="$stage.json" \
    COMPOSER_VENDOR_DIR="$stage" \
    COMPOSER_BIN_DIR="$stage/bin" \
    COMPOSER_MIRROR_PATH_REPOS=1 \
    composer install --no-dev --no-scripts --optimize-autoloader \
    --no-interaction --no-progress || exit 1
  mv "$stage" "$deploy_dir/vendor"
)

# composer.json und composer.lock als STAGE.json und STAGE.lock. Ein
# ausdrückliches symlink: true eines path-Pakets hat bei Composer
# Vorrang vor COMPOSER_MIRROR_PATH_REPOS; die lock-Kopie hebt es auf.
write_bundle_composer_files() {
  local stage="${1:?stage fehlt}" file
  for file in composer.json composer.lock; do
    if [[ ! -f "$file" ]]; then
      echo "[deploy] Fehler: $file fehlt in $PWD" >&2
      return 1
    fi
  done
  cp composer.json "$stage.json" || return 1
  # PHP-Code: $-Variablen gehören PHP, nicht der Shell.
  # shellcheck disable=SC2016
  php -d display_errors=stderr -r '
    $lock = json_decode(
        (string) file_get_contents("composer.lock"),
        flags: JSON_THROW_ON_ERROR
    );
    foreach ($lock->packages as $package) {
        $options = $package->{"transport-options"} ?? null;
        if (($options->symlink ?? null) === true) {
            $options->symlink = false;
        }
    }
    echo json_encode($lock, JSON_THROW_ON_ERROR);
  ' > "$stage.lock"
}

# Formulardateien der Vorlage, relativ zu ihr: je Schema
# build/NAME-form.yaml das Schema selbst und die Meldungsdatei NAME.yaml
# in einem Nachbarordner (Pfad ergibt sich aus der Vorlage, nicht fest).
template_form_files() {
  local template_path="${1:?template_path fehlt}" schema name file
  for schema in "$template_path"/build/*-form.yaml; do
    [[ -f "$schema" ]] || continue
    name="$(basename "$schema" -form.yaml)"
    echo "build/$name-form.yaml"
    for file in "$template_path"/*/"$name.yaml"; do
      [[ -f "$file" && "$file" != "$template_path/build/"* ]] || continue
      echo "${file#"$template_path"/}"
    done
  done
}

# Vorlage aus der vom Build kompilierten Runtime-Konfiguration: Site-
# Definition und, falls vorhanden, Twig-Quellen unter demselben relativen
# Pfad, gesperrt per .htaccess wie src/ und var/.
copy_template_runtime() {
  local deploy_dir="${1:?deploy_dir fehlt}" template_path
  template_path="$(compiled_template_path)" || return 1
  mkdir -p "$deploy_dir/$template_path/build"
  cp -a "$template_path/build/site.yaml" "$deploy_dir/$template_path/build/"
  # Formulare der Laufzeit-Module mit ihren Meldungen, soweit die
  # Vorlage sie hat.
  local rel
  while IFS= read -r rel; do
    mkdir -p "$deploy_dir/$template_path/$(dirname "$rel")"
    cp -a "$template_path/$rel" "$deploy_dir/$template_path/$rel"
  done < <(template_form_files "$template_path")
  # Twig-Quellen nur, wenn die Vorlage welche hat (Twig ist optional).
  if [[ -d "$template_path/templates" ]]; then
    cp -a "$template_path/templates" "$deploy_dir/$template_path/"
  fi
  copy_template_php "$deploy_dir" "$template_path" || return 1
  copy_slot_htaccess "src" "$deploy_dir/$template_path/.htaccess"
}

# Laufzeit-PHP der Vorlage, wenn site.yaml runtime_php erklärt (Pflicht,
# sobald modules eine Klasse nennt; SiteDefinition): der Einstieg
# autoload.php und der Ordner runtime_php. Anderes PHP der Vorlage
# (Build-Renderer, Befehle) bleibt draußen.
copy_template_php() {
  local deploy_dir="${1:?deploy_dir fehlt}" template_path="${2:?}" runtime
  runtime="$(template_runtime_php "$template_path")" || return 1
  [[ -n "$runtime" ]] || return 0
  cp -a "$template_path/autoload.php" "$deploy_dir/$template_path/" \
    || return 1
  mkdir -p "$(dirname "$deploy_dir/$template_path/$runtime")"
  cp -a "$template_path/$runtime" \
    "$deploy_dir/$template_path/$(dirname "$runtime")/" || return 1
}

# runtime_php aus build/site.yaml der Vorlage oder leer. Liest mit dem
# YAML-Parser aus vendor/; ohne Schlüssel in der Datei ohne PHP.
template_runtime_php() {
  local template_path="${1:?template_path fehlt}" site
  site="$template_path/build/site.yaml"
  grep -q '^runtime_php:' "$site" 2>/dev/null || return 0
  # PHP-Code: $-Variablen gehören PHP, nicht der Shell.
  # shellcheck disable=SC2016
  php -d display_errors=stderr -r '
    require "vendor/autoload.php";
    $data = Symfony\Component\Yaml\Yaml::parseFile($argv[1]);
    $value = is_array($data) ? ($data["runtime_php"] ?? null) : null;
    $valid = is_string($value)
        && preg_match("~^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$~D", $value)
        && !str_contains($value, "..");
    if (!$valid) {
        fwrite(STDERR, "runtime_php ungültig in {$argv[1]}\n");
        exit(1);
    }
    echo $value;
  ' "$site"
}

compiled_template_path() {
  local config="${1:-var/config/config.json}"
  # PHP-Code: $-Variablen gehören PHP, nicht der Shell.
  # shellcheck disable=SC2016
  php -d display_errors=stderr -r '
    $data = json_decode((string) file_get_contents($argv[1]), true);
    $value = $data["values"]["TEMPLATE_PATH"] ?? "";
    if (!is_string($value) || $value === "") {
        fwrite(STDERR, "TEMPLATE_PATH fehlt in {$argv[1]}\n");
        exit(1);
    }
    echo $value;
  ' "$config"
}

template_base_path() {
  pipeline_cli config "$PIPELINE" get TEMPLATE_PATH --phase "${1:-build}"
}

# .htaccess des Slots aus den Ressourcen des Pakets.
copy_slot_htaccess() {
  local sub="$1" target="$2" htaccess
  htaccess="$(package_file \
    "src/resources/deploy-root/app-slot${sub:+/$sub}/.htaccess")" \
    || return 1
  cp "$htaccess" "$target"
}

verify_artifact() {
  local deploy_dir="${1:?deploy_dir fehlt}" missing=0 template_path
  template_path="$(compiled_template_path "$deploy_dir/var/config/config.json")" \
    || return 1
  local files=(
    "$deploy_dir/public/index.php"
    "$deploy_dir/public/.htaccess"
    "$deploy_dir/vendor/autoload.php"
    "$deploy_dir/var/config/config.json"
    "$deploy_dir/var/.htaccess"
    "$deploy_dir/$template_path/.htaccess"
    "$deploy_dir/$template_path/build/site.yaml"
  )
  # Formulare der Laufzeit-Module: Schema und Meldungen, wenn die
  # Vorlage sie hat.
  local rel
  while IFS= read -r rel; do
    files+=("$deploy_dir/$template_path/$rel")
  done < <(template_form_files "$template_path")
  # Laufzeit-PHP der Vorlage, wenn site.yaml runtime_php erklärt.
  local runtime
  runtime="$(template_runtime_php "$template_path")" || return 1
  if [[ -n "$runtime" ]]; then
    files+=("$deploy_dir/$template_path/autoload.php")
    if ! diff -rq "$template_path/$runtime" \
      "$deploy_dir/$template_path/$runtime" > /dev/null 2>&1; then
      echo "[verify] $runtime der Vorlage im Artefakt unvollständig" >&2
      missing=1
    fi
  fi
  for f in "${files[@]}"; do
    if [[ ! -f "$f" ]]; then
      echo "[verify] Artefakt fehlt: ${f#"$deploy_dir/"}" >&2
      missing=1
    fi
  done
  verify_bundle_without_cli "$deploy_dir" || missing=1
  if ! diff -rq var/cache/html "$deploy_dir/var/cache/html" > /dev/null 2>&1; then
    echo "[verify] HTML-Cache im Artefakt unvollständig" >&2
    missing=1
  fi
  if ! diff -rq public "$deploy_dir/public" > /dev/null 2>&1; then
    echo "[verify] public/ im Artefakt unvollständig" >&2
    missing=1
  fi
  return "$missing"
}

# Führt das Projekt das CLI-Paket (composer.json der Paketwurzel) unter
# require-dev, darf es nicht im vendor des Bündels liegen. Ist die CLI
# selbst das Wurzelpaket, gibt es nichts zu prüfen.
verify_bundle_without_cli() {
  local deploy_dir="${1:?deploy_dir fehlt}" cli_package
  [[ -f composer.json ]] || return 0
  cli_package="$(dev_cli_package)" || return 1
  [[ -n "$cli_package" ]] || return 0
  if [[ -e "$deploy_dir/vendor/$cli_package" ]]; then
    echo "[verify] Dev-Paket im Artefakt: vendor/$cli_package" >&2
    return 1
  fi
}

# Name des CLI-Pakets, wenn composer.json des Arbeitsordners es unter
# require-dev führt, sonst leer.
dev_cli_package() {
  local package_json
  package_json="$(package_file composer.json)" || return 1
  # PHP-Code: $-Variablen gehören PHP, nicht der Shell.
  # shellcheck disable=SC2016
  php -d display_errors=stderr -r '
    $read = fn (string $file): array => json_decode(
        (string) file_get_contents($file),
        true,
        flags: JSON_THROW_ON_ERROR
    );
    $name = $read($argv[1])["name"];
    $dev = $read("composer.json")["require-dev"] ?? [];
    echo isset($dev[$name]) ? $name : "";
  ' "$package_json"
}

no_changes_since_deploy() {
  local last_deploy_commit="${1:?last_deploy_commit fehlt}"
  is_first_deploy_commit "$last_deploy_commit" && return 1
  diff=$(git diff --name-only "$last_deploy_commit" HEAD) || return 1
  [ -z "$diff" ]
}

is_first_deploy_commit() {
  local zero_sha
  zero_sha="$(printf '%040d' 0)"
  [[ "$1" == "$zero_sha" ]]
}

content_path_has_data() {
  find "$(content_base_path)" -mindepth 1 -type d -print -quit 2>/dev/null | grep -q .
}

prepare_content_data() {
  if content_path_has_data; then
    CONTENT_SFTP_FETCHED=0
    return 0
  fi
  fetch_content
  CONTENT_SFTP_FETCHED=1
}

content_base_path() {
  pipeline_cli config "$PIPELINE" get CONTENT_PATH --phase build
}

fetch_content() {
  pipeline_cli python "$PIPELINE" --phase build --phase deploy scripts/content-sftp-fetch.py
}

reset_content_sftp_if_used() {
  [[ "$CONTENT_SFTP_FETCHED" == "1" ]] || return 0
  run_step "Content-SFTP-Reset" loeschen_content_sftp
}

loeschen_content_sftp() {
  pipeline_cli python "$PIPELINE" --phase deploy scripts/content-sftp-reset.py
}

# SMTP-Werte brauchen keine Site-Werte; site.py hängt --overrides hinten
# an und gäbe es nach -- an das Skript weiter, deshalb bin/cli direkt.
run_smtp_credentials_check() {
  cli python "$PIPELINE" --phase runtime -- scripts/smtp-credentials-check.py "$@"
}

deploy() {
  sftp_upload
}

sftp_upload() {
  local overrides_arg=()
  [[ -n "${SFTP_DEPLOY_OVERRIDES:-}" ]] \
    && overrides_arg=(--overrides "$SFTP_DEPLOY_OVERRIDES")
  pipeline_cli python "$PIPELINE" --phase deploy --phase runtime "${overrides_arg[@]}" scripts/sftp-deploy.py
}
