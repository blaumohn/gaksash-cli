# ## Run CI
#
# `cli ci <pipeline>` runs the project's CI pipeline: it clones the
# project into a work folder, installs, builds, and checks there. The
# scaffold does not deploy anything itself; preview and prod deploys
# belong to the template repositories (see above) and to the instances
# built on them.
#
# Template repositories check the public/internal boundary of the
# runtime with
# `php vendor/blaumohn/gaksash-cli/scripts/grenze-pruefen.php
# --wurzel=. --lage=vorlage`
# (optionally `--laufzeit=ORDNER`).
#
# ```bash
cli ci dev
# ```
