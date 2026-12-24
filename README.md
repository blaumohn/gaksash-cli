<p align="right">Deutsch | <a href="README.en.md">English</a></p>

---

# Shared Hosting Site Toolkit

Build-, Runtime- und Deploy-Gerüst für kleine PHP-Shared-Hosting-Seiten
([warum Shared Hosting und PHP](https://ysdani.com/blog/warum-php-shared-hosting)).
Dieses Repository ist das Gerüst für **Vorlagen-Autoren**: Es enthält die
`cli` (Build, Setup, Dev-Server, CI, Deploy) und trägt keine Vorlage für
Nutzer. Die PHP-Runtime kommt als eigenes Composer-Paket
`blaumohn/gaksash-runtime` und bringt wiederverwendbare Module wie
Token-Verwaltung, Security (Rate-Limiting, CAPTCHA) und Task-Dispatching mit.

Zielbild: Vorlage-Repos importieren das Gerüst per Composer — für kleine,
leicht dynamische Websites wie Profilseiten oder Kataloge kleiner
Unternehmen ohne E-Commerce. Eine neue Site braucht dann nur noch
Konfiguration, Inhalt, Templates und CSS, keine Änderung am Gerüst.

Fertige Vorlagen liegen in eigenen Repositories:

- [gaksash-career-template](https://github.com/blaumohn/gaksash-career-template)
- [gaksash-craft-template](https://github.com/blaumohn/gaksash-craft-template)

Projektform einer Vorlage (und jeder Instanz): `vorlage/` mit Templates,
Build-Plan und Beispielinhalt in `fixtures/`, dazu `pipeline-config/` mit
den Werten je Pipeline (`dev`, `preview`, `prod`) und der Inhalt der
Instanz. Das Gerüst selbst bringt nur eine Testvorlage unter
`tests/vorlage` mit, an der seine CI läuft.

Arbeitsteilung im Code: PHP besitzt die öffentliche `cli` (die
HTTP-Runtime liegt im Paket `blaumohn/gaksash-runtime`), Python die
Build- und Deploy-Automatisierung; Bash läuft nur in CI-Containern.

**Was kann es?**

- [Schnellstart](#schnellstart)
- [Private Ansicht einrichten](#private-ansicht-einrichten)
- [CI ausführen](#ci-ausführen)

---

## Schnellstart
<small>*Ausgeführt in [tests/ci/readme-dev-user-flow.sh](https://github.com/blaumohn/shared-hosting-site-toolkit/blob/dev/tests/ci/readme-dev-user-flow.sh)*</small>

Lokal die Testvorlage des Gerüsts zeigen.

```bash
git clone "$REPLACE_WITH_REPOSITORY_URL" shared-hosting-site-toolkit
cd shared-hosting-site-toolkit
PATH="$PWD/bin:$PATH"  # Hinweis: alternativ `php bin/cli ...` verwenden.
composer install
cli setup dev
cli build dev
cli start dev > /tmp/gaksash-dev-server.log 2>&1 &
```

Die Testvorlage läuft danach auf <http://127.0.0.1:8080/>.

[nach oben](#shared-hosting-site-toolkit)

---

## Private Ansicht einrichten
<small>*Ausgeführt in [tests/ci/readme-dev-user-flow.sh](https://github.com/blaumohn/shared-hosting-site-toolkit/blob/dev/tests/ci/readme-dev-user-flow.sh)*</small>

Die private Seite `privat-demo` der Testvorlage öffnet sich per
URL-Token, ohne Login; die Kontaktseite ist öffentlich.

```bash
token="$(cli token dev add demo)"
curl --fail --silent --show-error "http://127.0.0.1:8080/privat?token=${token}" \
  | grep -q '</html>'
curl --fail --silent --show-error "http://127.0.0.1:8080/kontakt" \
  | grep -q '</html>'
```

[nach oben](#shared-hosting-site-toolkit)

---

## CI ausführen

`cli ci <pipeline>` führt die CI-Pipeline des Projekts aus: Es klont
das Projekt in einen Arbeitsordner, installiert, baut und prüft dort.
Das Gerüst deployt nichts selbst; Preview- und Prod-Deploy gehören den
Vorlage-Repos (siehe oben) und den Instanzen, die auf ihnen aufbauen.

Vorlage-Repos prüfen die Grenze öffentlich/intern der Laufzeit mit
`php vendor/blaumohn/gaksash-cli/scripts/grenze-pruefen.php
--wurzel=. --lage=vorlage`
(optional `--laufzeit=ORDNER`).

```bash
cli ci dev
```

[nach oben](#shared-hosting-site-toolkit)
