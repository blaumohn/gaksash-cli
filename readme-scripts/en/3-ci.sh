# ## Run CI
#
# `cli ci <pipeline>` runs the project's CI pipeline: it clones the
# project into a work folder, installs, builds, and checks there. It
# does not deploy to a real target; `cli deploy` handles preview and
# prod deploys (see below).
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
#
# ## Deploy from GitHub
#
# `cli deploy <pipeline>` deploys the project's `preview` or `prod`
# pipeline: it starts the package's `bin/cd` in the project root. The
# pipeline values come from stdin (group and name, as in
# `.local/<pipeline>.yaml`), `LAST_DEPLOY_COMMIT` and `PIPELINE_RUN_ID`
# from the environment. If nothing has changed since
# `LAST_DEPLOY_COMMIT`, the command ends with exit 0 and "Kein Deploy";
# otherwise it installs the dependencies, builds the artifact, checks it
# and deploys it by SFTP. The exit code is that of `bin/cd`. The `dev`
# pipeline has no deploy target; the command rejects it.
#
# A workflow template for GitHub Actions ships with the package. The
# project copies it to `.github/workflows/deploy.yml`; it starts on a
# push to the `preview` and `prod` branches and by hand, and calls
# `vendor/bin/cli deploy` with the branch name. A start by hand counts
# as the first deploy.
#
# ```bash
mkdir -p .github/workflows
cp vendor/blaumohn/gaksash-cli/src/resources/github/deploy.yml \
  .github/workflows/deploy.yml
# ```
#
# The values live in the GitHub environment named after the branch,
# `preview` and `prod`. As variables (Vars) the workflow needs
# `APP_ROOT_URL` and `SITE_NAME`; further values of the groups `app`,
# `content`, `captcha`, `contact`, `mail`, `rate_limit`, `smtp` and
# `sftp` are listed in the template's value block. As secrets it needs
# `SMTP_PASS`, `SFTP_PASS`, `SFTP_HOST`, `SFTP_USER` and
# `SSH_KNOWN_HOST_LINE` (host and user may also be variables). If a
# value the pipeline requires is missing, the deploy stops in the setup
# step and names it.
#
# State under `var/state`: A follow-up deploy switches the app folder
# and first carries over all files from the subfolders of `var/state`
# (including deeper levels), such as `tokens` and the markers of
# custom modules; a template does not need to declare anything. The
# deploy log names the number of files per folder. Not carried over
# are `var/state/locks`, files directly under `var/state`, symbolic
# links and unfinished files (`.tmp`). An error while carrying over
# aborts the deploy before the switch. A change between the carry-over
# and the switch can be lost.
