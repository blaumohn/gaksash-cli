# ## Schnellstart
#
# Show the scaffold test template locally.
#
# ```bash
git clone "$REPLACE_WITH_REPOSITORY_URL" shared-hosting-site-toolkit
cd shared-hosting-site-toolkit
PATH="$PWD/bin:$PATH"  # Note: alternatively use `php bin/cli ...`.
composer install
cli setup dev
cli build dev
cli start dev > /tmp/gaksash-dev-server.log 2>&1 &
# ```
#
# The test template then runs on <http://127.0.0.1:8080/>.
