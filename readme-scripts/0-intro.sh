# # Shared Hosting Site Toolkit
#
# Build-, Runtime- und Deploy-Gerüst für kleine PHP-Shared-Hosting-Seiten
# ([warum Shared Hosting und PHP](https://ysdani.com/blog/warum-php-shared-hosting)).
# Dieses Repository ist das Gerüst für **Vorlagen-Autoren**: Es enthält die
# `cli` (Build, Setup, Dev-Server, CI, Deploy) und trägt keine Vorlage für
# Nutzer. Die PHP-Runtime kommt als eigenes Composer-Paket
# `blaumohn/gaksash-runtime` und bringt wiederverwendbare Module wie
# Token-Verwaltung, Security (Rate-Limiting, CAPTCHA) und Task-Dispatching mit.
#
# Zielbild: Vorlage-Repos importieren das Gerüst per Composer — für kleine,
# leicht dynamische Websites wie Profilseiten oder Kataloge kleiner
# Unternehmen ohne E-Commerce. Eine neue Site braucht dann nur noch
# Konfiguration, Inhalt, Templates und CSS, keine Änderung am Gerüst.
#
# Fertige Vorlagen liegen in eigenen Repositories:
#
# - [gaksash-career-template](https://github.com/blaumohn/gaksash-career-template)
# - [gaksash-craft-template](https://github.com/blaumohn/gaksash-craft-template)
#
# Projektform einer Vorlage (und jeder Instanz): `vorlage/` mit Templates,
# Build-Plan und Beispielinhalt in `fixtures/`, dazu `pipeline-config/` mit
# den Werten je Pipeline (`dev`, `preview`, `prod`) und der Inhalt der
# Instanz. Das Gerüst selbst bringt nur eine Testvorlage unter
# `tests/vorlage` mit, an der seine CI läuft.
#
# Arbeitsteilung im Code: PHP besitzt die öffentliche `cli` (die
# HTTP-Runtime liegt im Paket `blaumohn/gaksash-runtime`), Python die
# Build- und Deploy-Automatisierung; Bash läuft nur in CI-Containern.
#
# **Was kann es?**
#
# <!-- TOC -->
