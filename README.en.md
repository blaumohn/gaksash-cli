<p align="right"><a href="README.md">Deutsch</a> | English</p>

---

# Shared Hosting Site Toolkit

Build, runtime, and deploy scaffold for small PHP shared-hosting sites
([why shared hosting and PHP](https://ysdani.com/blog/warum-php-shared-hosting)).
This repository is the scaffold for **template authors**: it holds the
`cli` (build, setup, dev server, CI, deploy) and ships no template for
end users. The PHP runtime ships as its own Composer package
`blaumohn/gaksash-runtime` and brings reusable modules such as token
management, security (rate limiting, CAPTCHA), and task dispatching.

Target picture: template repos import the scaffold via Composer — for
small, lightly dynamic websites such as profile pages or small-business
catalogues without e-commerce. A new site then only needs configuration,
content, templates and CSS, with no change to the scaffold.

Finished templates live in their own repositories:

- [gaksash-career-template](https://github.com/blaumohn/gaksash-career-template)
- [gaksash-craft-template](https://github.com/blaumohn/gaksash-craft-template)

Project shape of a template (and of every instance): `vorlage/` with
templates, build plan and sample content in `fixtures/`, plus
`pipeline-config/` with the values per pipeline (`dev`, `preview`,
`prod`) and the instance content. The scaffold itself only ships a test
template under `tests/vorlage`, which its CI runs against.

Division of labour in the code: PHP owns the public `cli` (the HTTP
runtime lives in the package `blaumohn/gaksash-runtime`), Python owns
build and deploy automation; Bash runs only inside CI containers.

**What can it do?**

- [Schnellstart](#schnellstart)
- [Set up private view](#set-up-private-view)
- [Run CI](#run-ci)
- [Deploy from GitHub](#deploy-from-github)
- [Check before pushing](#check-before-pushing)

---

## Schnellstart
<small>*Executed in [tests/ci/readme-dev-user-flow.sh](https://github.com/blaumohn/shared-hosting-site-toolkit/blob/dev/tests/ci/readme-dev-user-flow.sh)*</small>

Show the scaffold test template locally.

```bash
git clone "$REPLACE_WITH_REPOSITORY_URL" shared-hosting-site-toolkit
cd shared-hosting-site-toolkit
PATH="$PWD/bin:$PATH"  # Note: alternatively use `php bin/cli ...`.
composer install
cli setup dev
cli build dev
cli start dev > /tmp/gaksash-dev-server.log 2>&1 &
```

The test template then runs on <http://127.0.0.1:8080/>.

[back to top](#shared-hosting-site-toolkit)

---

## Set up private view
<small>*Executed in [tests/ci/readme-dev-user-flow.sh](https://github.com/blaumohn/shared-hosting-site-toolkit/blob/dev/tests/ci/readme-dev-user-flow.sh)*</small>

The test template's private page `privat-demo` opens via a URL
token, without login; the contact page is public.

```bash
token="$(cli token dev add demo)"
curl --fail --silent --show-error "http://127.0.0.1:8080/privat?token=${token}" \
  | grep -q '</html>'
curl --fail --silent --show-error "http://127.0.0.1:8080/kontakt" \
  | grep -q '</html>'
```

[back to top](#shared-hosting-site-toolkit)

---

## Run CI

`cli ci <pipeline>` runs the project's CI pipeline: it clones the
project into a work folder, installs, builds, and checks there. It
does not deploy to a real target; `cli deploy` handles preview and
prod deploys (see below).

Template repositories check the public/internal boundary of the
runtime with
`php vendor/blaumohn/gaksash-cli/scripts/grenze-pruefen.php
--wurzel=. --lage=vorlage`
(optionally `--laufzeit=ORDNER`).

```bash
cli ci dev
```

## Deploy from GitHub

`cli deploy <pipeline>` deploys the project's `preview` or `prod`
pipeline: it starts the package's `bin/cd` in the project root. The
pipeline values come from stdin (group and name, as in
`.local/<pipeline>.yaml`), `LAST_DEPLOY_COMMIT` and `PIPELINE_RUN_ID`
from the environment. If nothing has changed since
`LAST_DEPLOY_COMMIT`, the command ends with exit 0 and "Kein Deploy";
otherwise it installs the dependencies, builds the artifact, checks it
and deploys it by SFTP. The exit code is that of `bin/cd`. The `dev`
pipeline has no deploy target; the command rejects it.

A workflow template for GitHub Actions ships with the package. The
project copies it to `.github/workflows/deploy.yml`; it starts on a
push to the `preview` and `prod` branches and by hand, and calls
`vendor/bin/cli deploy` with the branch name. A start by hand counts
as the first deploy.

```bash
mkdir -p .github/workflows
cp vendor/blaumohn/gaksash-cli/src/resources/github/deploy.yml \
  .github/workflows/deploy.yml
```

The values live in the GitHub environment named after the branch,
`preview` and `prod`. As variables (Vars) the workflow needs
`APP_ROOT_URL` and `SITE_NAME`; further values of the groups `app`,
`content`, `captcha`, `contact`, `mail`, `rate_limit`, `smtp` and
`sftp` are listed in the template's value block. As secrets it needs
`SMTP_PASS`, `SFTP_PASS`, `SFTP_HOST`, `SFTP_USER` and
`SSH_KNOWN_HOST_LINE` (host and user may also be variables). If a
value the pipeline requires is missing, the deploy stops in the setup
step and names it.

State under `var/state`: A follow-up deploy switches the app folder
and first carries over all files from the subfolders of `var/state`
(including deeper levels), such as `tokens` and the markers of
custom modules; a template does not need to declare anything. The
deploy log names the number of files per folder. Not carried over
are `var/state/locks`, files directly under `var/state`, symbolic
links and unfinished files (`.tmp`). An error while carrying over
aborts the deploy before the switch. A change between the carry-over
and the switch can be lost.

[back to top](#shared-hosting-site-toolkit)

---

## Check before pushing

The pre-push hook (`sh scripts/install-hooks.sh` sets it up) checks
the state in a clone: `lint:neu`, `ci:dev` and `ci:preview`. This
takes 20 to 30 minutes. Git opens the connection to GitHub before the
hook runs; it can drop while waiting, and the push fails although the
checks passed.

So the checks can be separated from the push: `push:pruefen` runs the
same steps as the hook, without a connection to GitHub. `REF` is
optional (default `HEAD`); the commit of that ref is checked.

```bash
composer run push:pruefen
composer run push:pruefen -- REF
```

After a green check, the shared Git directory holds the marker
`push-geprueft/<commit>` (an empty file; the main folder and
worktrees share it). A `git push` of that commit does not check again
and finishes at once. Without a marker the hook checks as before and
creates it afterwards; if the connection drops then, repeating `git
push` is enough. If a step fails, no marker is created. An unknown
`REF` ends with an error message and no check. There is no switch to
skip the checks.

After a push to `dev` and for pull requests, the same checks also run
on GitHub (`.github/workflows/tests.yml`): `lint:neu`, `ci:dev` and
`ci:preview` as three separate jobs. The local check stays the first
step; then hardly any runs fail on GitHub.

[back to top](#shared-hosting-site-toolkit)
