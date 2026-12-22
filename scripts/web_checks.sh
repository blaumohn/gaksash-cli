# Paketwurzel (scripts/package_root.sh): Jeder npm-Aufruf des Gerüsts
# läuft mit --prefix dorthin; die Projektwurzel geht über
# APP_PROJECT_ROOT an die Skripte, ohne Wert der Arbeitsordner.
# shellcheck source=scripts/package_root.sh
. "$(dirname "${BASH_SOURCE[0]}")/package_root.sh"

package_npm() {
  APP_PROJECT_ROOT="${APP_PROJECT_ROOT:-$PWD}" \
    npm --prefix "$PACKAGE_ROOT" "$@"
}

smoke_http_page_contains() {
  local url="$1" needle="$2" body

  echo "[smoke] HTTP-Abruf: ${url}" >&2
  if ! body="$(curl --fail-with-body --silent --show-error "$url")"; then
    echo "[smoke] HTTP-Abruf fehlgeschlagen: ${url}" >&2
    if [[ -n "$body" ]]; then
      echo "[smoke] Antwort-Body:" >&2
      printf '%s\n' "$body" >&2
    fi
    return 1
  fi
  if ! printf '%s' "$body" | grep -q "$needle"; then
    echo "[smoke] Inhalt fehlt: ${needle} in ${url}" >&2
    return 1
  fi
}

# Smoke-Prüfung gegen BASE für die Site aus CONFIG (kompilierte
# Konfiguration des Builds oder Artefakts): Wege aus der Site-Definition
# (SMOKE_SITE) und Sprachen aus derselben Konfiguration.
run_smoke_checks() {
  local config="${1:?config fehlt}" base="${2%/}" site content_langs

  site="$(site_paths_json "$config")" || return 1
  content_langs="$(compiled_config_value CONTENT_LANGS "$config")" || return 1
  PLAYWRIGHT_BASE_URL="$base" SMOKE_SITE="$site" \
    CONTENT_LANGS="$content_langs" package_npm run qa:smoke
}

run_artifact_html_accessibility_checks() {
  local deploy_dir="${1:?deploy_dir fehlt}"

  run_html_quality_checks "$deploy_dir/var/cache/html"
  with_dev_server "$deploy_dir/public" run_accessibility_checks \
    "$deploy_dir/var/config/config.json"
}

run_html_quality_checks() {
  local html_dir="${1:?html_dir fehlt}"

  html_dir="$(cd "$html_dir" && pwd)" || return 1
  package_npm exec -- html-validate --config \
    "$PACKAGE_ROOT/htmlvalidate.config.cjs" "$html_dir"
}

run_accessibility_checks() {
  local config="${1:?config fehlt}" base="${2%/}" site content_langs

  site="$(site_paths_json "$config")" || return 1
  content_langs="$(compiled_config_value CONTENT_LANGS "$config")" || return 1
  PLAYWRIGHT_BASE_URL="$base" SMOKE_SITE="$site" \
    CONTENT_LANGS="$content_langs" package_npm run qa:a11y
}

# Wege der Site als JSON (scripts/site-paths.py).
# Python aus der .venv des Arbeitsordners, Skript aus dem Paket.
site_paths_json() {
  local config="${1:?config fehlt}" script
  script="$(package_file scripts/site-paths.py)" || return 1
  APP_PROJECT_ROOT="${APP_PROJECT_ROOT:-$PWD}" \
    .venv/bin/python "$script" "$config"
}

# Wert KEY aus den values einer kompilierten Konfiguration.
compiled_config_value() {
  local key="${1:?key fehlt}" config="${2:?config fehlt}"

  # PHP-Code in einfachen Anführungszeichen: $ gehört PHP, nicht der Shell.
  # shellcheck disable=SC2016
  php -d display_errors=stderr -r '
    $data = json_decode((string) file_get_contents($argv[1]), true);
    $value = $data["values"][$argv[2]] ?? "";
    if (!is_scalar($value) || (string) $value === "") {
        fwrite(STDERR, "{$argv[2]} fehlt in {$argv[1]}\n");
        exit(1);
    }
    echo $value;
  ' "$config" "$key"
}

run_link_checks() {
  local base="${1%/}"

  PLAYWRIGHT_BASE_URL="$base" package_npm run qa:links
}

run_external_link_check() {
  local base="${1%/}"

  PLAYWRIGHT_BASE_URL="$base" package_npm run qa:links:external
}

with_dev_server() {
  local docroot="$1" dev_server_port pid

  shift
  dev_server_port="$(free_local_port)"
  pid="$(start_php_server "$dev_server_port" "$docroot" \
    "/tmp/ci-http-${dev_server_port}.log")" || return 1
  trap 'kill '"$pid"' 2>/dev/null || true' EXIT
  wait_for_http_server "$dev_server_port"
  "$@" "http://127.0.0.1:${dev_server_port}"
  kill "$pid"
  trap - EXIT
}

free_local_port() {
  # PHP-Code: $-Variablen gehören PHP, nicht der Shell.
  # shellcheck disable=SC2016
  php -d display_errors=stderr -r '
    $s = stream_socket_server("tcp://127.0.0.1:0");
    $n = stream_socket_get_name($s, false);
    fclose($s);
    echo substr($n, strrpos($n, ":") + 1), "\n";
  '
}

start_php_server() {
  local port="$1" docroot="$2" log_file="$3" router

  router="$(package_file scripts/php-dev-server-router.php)" || return 1
  php -S "0.0.0.0:${port}" \
    -t "$docroot" \
    "$router" \
    > "$log_file" 2>&1 &
  echo "$!"
}

wait_for_http_server() {
  local port="$1"

  for _ in $(seq 1 10); do
    if curl --silent --show-error "http://127.0.0.1:${port}/" \
      > /dev/null 2>&1
    then
      return 0
    fi
    sleep 1
  done
  echo "HTTP-Server auf Port ${port} antwortet nicht rechtzeitig" >&2
  exit 1
}
