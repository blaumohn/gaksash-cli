# shellcheck shell=bash
# Paketwurzel (Ordner über scripts/) aus dem Ort dieser Datei, bei jedem
# Laden neu: Skripte und Ressourcen des Pakets kommen von dort, Daten
# (public, var, Vorlage, .local, composer.json) aus dem Arbeitsordner.
# Im Gerüst-Repo sind beide gleich; unter vendor/ eines Projekts nicht.
PACKAGE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"

# Bricht ab, wenn die Paket-Datei REL unter PACKAGE_ROOT fehlt; die
# Meldung nennt den vollen Pfad. Auch beim Laden ohne set -e.
require_package_file() {
  local path="$PACKAGE_ROOT/${1:?Paket-Pfad fehlt}"

  if [[ ! -e "$path" ]]; then
    echo "Paket-Datei fehlt: $path" >&2
    exit 1
  fi
}

# Pfad der Paket-Datei REL; fehlt sie, Meldung mit Pfad und Exit 1.
package_file() {
  require_package_file "${1:?Paket-Pfad fehlt}"
  printf '%s\n' "$PACKAGE_ROOT/$1"
}
