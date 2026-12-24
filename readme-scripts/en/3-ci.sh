# ## Run CI
#
# `cli ci <pipeline>` runs the project's CI pipeline: it clones the
# project into a work folder, installs, builds, and checks there. The
# scaffold does not deploy anything itself; preview and prod deploys
# belong to the template repositories (see above) and to the instances
# built on them.
#
# ```bash
cli ci dev
# ```
