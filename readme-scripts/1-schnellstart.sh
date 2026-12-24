# ## Schnellstart
#
# Lokal die Testvorlage des Gerüsts zeigen.
#
# ```bash
git clone "$REPLACE_WITH_REPOSITORY_URL" shared-hosting-site-toolkit
cd shared-hosting-site-toolkit
PATH="$PWD/bin:$PATH"  # Hinweis: alternativ `php bin/cli ...` verwenden.
composer install
cli setup dev
cli build dev
cli start dev > /tmp/gaksash-dev-server.log 2>&1 &
# ```
#
# Die Testvorlage läuft danach auf <http://127.0.0.1:8080/>.
