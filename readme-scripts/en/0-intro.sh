# # Shared Hosting Site Toolkit
#
# Build, runtime, and deploy scaffold for small PHP shared-hosting sites
# ([why shared hosting and PHP](https://ysdani.com/blog/warum-php-shared-hosting)).
# This repository is the scaffold for **template authors**: it holds the
# `cli` (build, setup, dev server, CI, deploy) and ships no template for
# end users. The PHP runtime ships as its own Composer package
# `blaumohn/gaksash-runtime` and brings reusable modules such as token
# management, security (rate limiting, CAPTCHA), and task dispatching.
#
# Target picture: template repos import the scaffold via Composer — for
# small, lightly dynamic websites such as profile pages or small-business
# catalogues without e-commerce. A new site then only needs configuration,
# content, templates and CSS, with no change to the scaffold.
#
# Finished templates live in their own repositories:
#
# - [gaksash-career-template](https://github.com/blaumohn/gaksash-career-template)
# - [gaksash-craft-template](https://github.com/blaumohn/gaksash-craft-template)
#
# Project shape of a template (and of every instance): `vorlage/` with
# templates, build plan and sample content in `fixtures/`, plus
# `pipeline-config/` with the values per pipeline (`dev`, `preview`,
# `prod`) and the instance content. The scaffold itself only ships a test
# template under `tests/vorlage`, which its CI runs against.
#
# Division of labour in the code: PHP owns the public `cli` (the HTTP
# runtime lives in the package `blaumohn/gaksash-runtime`), Python owns
# build and deploy automation; Bash runs only inside CI containers.
#
# **What can it do?**
#
# <!-- TOC -->
