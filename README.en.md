<p align="right"><a href="README.md">Deutsch</a> | English</p>

---

# Shared Hosting Site Toolkit

Build, runtime, and deploy scaffold for small PHP shared-hosting sites
([why shared hosting and PHP](https://ysdani.com/blog/warum-php-shared-hosting)).
The template layer (renderers, schemas) carries multilingual content; the
PHP runtime ships as its own Composer package `blaumohn/gaksash-runtime`
and brings reusable modules such as token management, security
(rate limiting, CAPTCHA), and task dispatching. The current career-profile
template — **home page, resume, contact, blog** — is the first concrete
application on top of it.

Target picture: template repos import the scaffold via Composer — for
small, lightly dynamic websites such as career profiles or small-business
catalogues without e-commerce. A new site should then only need
configuration, content, templates and CSS. For now, scaffold and reference
template still live in one repository; the roadmap holds the extraction as
a versioned Composer package and optional modules — a site loads only what
it needs, keeping the vendor tree small.

Division of labour in the code: PHP owns the public `cli` (the HTTP
runtime lives in the package `blaumohn/gaksash-runtime`), Python owns
build and deploy automation; Bash runs only inside CI containers.

[ysdani.com](https://ysdani.com) runs this template in production — selected
operations and architecture decisions behind it are documented on the
[blog](https://ysdani.com/blog), each entry linked to the code.
[preview.ysdani.com](https://preview.ysdani.com) is its preview deploy.

**What can it do?**

- [Quickstart](#quickstart)
- [Set up private view](#set-up-private-view)
- [Preview deploy](#preview-deploy)
- [Prod deploy: before the push](#prod-deploy-before-the-push)
- [Prod deploy: after the push](#prod-deploy-after-the-push)
- [Publish content](#publish-content)

---

## Quickstart
<small>*Executed in [tests/ci/readme-dev-user-flow.sh](https://github.com/blaumohn/shared-hosting-site-toolkit/blob/dev/tests/ci/readme-dev-user-flow.sh)*</small>

Show the career-profile template demo locally.

```bash
git clone "$REPLACE_WITH_REPOSITORY_URL" shared-hosting-site-toolkit
cd shared-hosting-site-toolkit
PATH="$PWD/bin:$PATH"  # Note: alternatively use `php bin/cli ...`.
composer install
cli setup dev --with-sample-content
cli build dev
cli start dev > /tmp/lebenslauf-dev-server.log 2>&1 &
```

The demo then runs on <http://127.0.0.1:8080/>.

[back to top](#shared-hosting-site-toolkit)

---

## Set up private view
<small>*Executed in [tests/ci/readme-dev-user-flow.sh](https://github.com/blaumohn/shared-hosting-site-toolkit/blob/dev/tests/ci/readme-dev-user-flow.sh)*</small>

The private full view opens via a URL token, without login.

```bash
token="$(cli token dev add demo)"
curl --fail --silent --show-error "http://127.0.0.1:8080/cv?token=${token}" \
  | grep -q '</html>'
```

[back to top](#shared-hosting-site-toolkit)

---

## Preview deploy

*(Flow not yet anchored in CI.)*

<!-- TODO(Part 1b): anchor pre-deploy in runner.py; set aside .local/preview.yaml
     in the prep wrapper (-> .local/preview.benutzer-config.yaml) so that
     `cli config` reports the real missing vars. -->

Prerequisite: shared PHP hosting with SFTP and an SMTP account (e.g. Mailtrap).

Inspect one phase's configuration values — instructive: variables are bound
to pipeline phases:

```bash
cli config preview show --phase deploy
```

Underneath sits [pipeline-config-spec](https://github.com/blaumohn/pipeline-config-spec-php):
layered resolution, secrets bound to allowed sources — background in the
[blog post](https://ysdani.com/blog/pipeline-spec-in-action).

Generate a commented template of all still-open values:

```bash
cli config preview init
```

The generated `.local/preview.yaml` doubles as a checklist: set the values —
SMTP, SFTP, `app_url`, among others — as secrets/parameters in the GitHub
repo; descriptions sit as comments in the template.

Trigger a deploy: a push to `preview` uses fixtures, no content upload:

```bash
git push <preview>
```

[back to top](#shared-hosting-site-toolkit)

---

## Prod deploy: before the push

*(Flow not yet anchored in CI.)*

<!-- TODO(Part 1b): pre-deploy against sftp-server; verify the exact
     content-sftp-upload call syntax. Harness must mock a visible content
     change (sentinel value) before the upload — "after the push" (5)
     checks exactly this sentinel as proof of a successful deploy.
     The `.local` move trick (handoff section 6) runs in the wrapper,
     BEFORE sourcing this script: set aside `.local/prod.yaml`
     (`.local/prod.benutzer-config.yaml`) so that `cli config prod init`
     below generates the template as on a first run; copy it back
     afterwards. The `mv` stays a pure harness concern (no real first-time
     user has a file to move) — `cli config prod init` below is real user
     guidance and stays visible in the readme script. -->

Unlike the preview deploy, `prod` needs the real credentials not only as
GitHub secrets, but also locally in `.local/prod.yaml` — `content-sftp-upload`
reads the pipeline config from the executing machine. (Acknowledged project
weak point: prod credentials therefore exist twice, locally and in GitHub.)

Generate the template with all still-open values and fill it in:

```bash
cli config prod init
```

The generated `.local/prod.yaml` carries a description and an example per
variable as comments ([background](https://ysdani.com/blog/pipeline-spec-in-action)).

Among them is `SITE_NAME` (group `site`), the display name of the site in the
header. The repo holds no value for `prod`: you set it yourself, in
`.local/prod.yaml` or as the GitHub variable `SITE_NAME` of the `prod`
environment. Without it the deploy already stops in the step "Setup (prod)".
Existing installations with a `.local/prod.yaml` add the value themselves,
because `cli config prod init` stops there and leaves the file unchanged;
`cli config prod lint` reports the missing value.

After that: with real content instead of fixtures.

The content is already local: `cli setup … --with-sample-content` (from the
quickstart) copies the demo content to `CONTENT_PATH`; deviate from that as
needed. Upload the content to the server so the deploy uses it:

```bash
cli python prod --phase deploy --phase build scripts/content-sftp-upload.py
```

`content-sftp-upload.py` reads both `deploy` (SFTP credentials) and `build`
(`CONTENT_PATH`) — both phases must be passed.

Trigger the deploy:

```bash
git push <prod>
```

[back to top](#shared-hosting-site-toolkit)

---

## Prod deploy: after the push

*(Flow not yet anchored in CI.)*

<!-- TODO(Part 1b): post-deploy — rework the existing smoke/QA from bin/ci
     so its check command lives here. Checks the content sentinel mocked in
     section 4 (proof that the push actually delivered the prepared
     content). -->

After the push, GitHub Actions deploys automatically (two-tree slot switch —
[why two fixed trees](https://ysdani.com/blog/zwei-baeume-statt-symlink-flip),
[atomic switch](https://ysdani.com/blog/atomarer-htaccess-switch)).
The content uploaded in "before the push" appears on the prod site — check:

```bash
curl --fail --silent "https://<prod-domain>/" | grep -q '<inhalt-marker>'
```

[back to top](#shared-hosting-site-toolkit)

---

## Publish content

*(Flow not yet anchored in CI.)*

<!-- TODO(Part 1b): post-deploy — mock content change + cli publish + assert
     publish success + smoke test that the change appears on prod. -->

After the prod deploy, change a piece of content in `CONTENT_PATH` and
publish the update — without a full redeploy:

```bash
cli publish prod
```

[back to top](#shared-hosting-site-toolkit)
