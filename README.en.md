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
project into a work folder, installs, builds, and checks there. The
scaffold does not deploy anything itself; preview and prod deploys
belong to the template repositories (see above) and to the instances
built on them.

Template repositories check the public/internal boundary of the
runtime with
`php vendor/blaumohn/gaksash-cli/scripts/grenze-pruefen.php
--wurzel=. --lage=vorlage`
(optionally `--laufzeit=ORDNER`).

```bash
cli ci dev
```

[back to top](#shared-hosting-site-toolkit)
