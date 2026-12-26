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
- [Deploy von GitHub](#deploy-von-github)
- [Vor dem Push prüfen](#vor-dem-push-prüfen)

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
`cli ci` deployt nichts auf ein echtes Ziel; Preview- und Prod-Deploy
übernimmt `cli deploy` (siehe unten).

Vorlage-Repos prüfen die Grenze öffentlich/intern der Laufzeit mit
`php vendor/blaumohn/gaksash-cli/scripts/grenze-pruefen.php
--wurzel=. --lage=vorlage`
(optional `--laufzeit=ORDNER`).

```bash
cli ci dev
```

## Deploy von GitHub

`cli deploy <pipeline>` deployt `preview` oder `prod` des Projekts: Es
startet `bin/cd` des Pakets in der Projektwurzel. Die Werte der
Pipeline kommen von stdin (Gruppe und Name, wie in
`.local/<pipeline>.yaml`), `LAST_DEPLOY_COMMIT` und `PIPELINE_RUN_ID`
aus der Umgebung. Gibt es seit `LAST_DEPLOY_COMMIT` keine Änderungen,
endet der Befehl mit Exit 0 und „Kein Deploy“; sonst installiert er
die Abhängigkeiten, baut das Artefakt, prüft es und deployt per SFTP.
Der Exit-Code ist der von `bin/cd`. Die Pipeline `dev` hat kein
Deploy-Ziel; der Befehl lehnt sie ab.

Eine Workflow-Vorlage für GitHub Actions liegt im Paket. Das Projekt
kopiert sie nach `.github/workflows/deploy.yml`; sie startet bei Push
auf die Zweige `preview` und `prod` und von Hand und ruft
`vendor/bin/cli deploy` mit dem Zweignamen auf. Ein Start von Hand
gilt als erster Deploy.

```bash
mkdir -p .github/workflows
cp vendor/blaumohn/gaksash-cli/src/resources/github/deploy.yml \
  .github/workflows/deploy.yml
```

Die Werte liegen in der GitHub-Umgebung (Environment) mit dem Namen
des Zweigs, `preview` und `prod`. Als Variable (Vars) braucht der
Workflow `APP_ROOT_URL` und `SITE_NAME`; weitere Werte der Gruppen
`app`, `content`, `captcha`, `contact`, `mail`, `rate_limit`, `smtp`
und `sftp` stehen im Werteblock der Vorlage. Als Secret braucht er
`SMTP_PASS`, `SFTP_PASS`, `SFTP_HOST`, `SFTP_USER` und
`SSH_KNOWN_HOST_LINE` (Host und Benutzer auch als Variable möglich).
Fehlt ein Wert, den die Pipeline verlangt, bricht der Deploy im
Schritt Setup ab und nennt ihn.

Zustand unter `var/state`: Ein Folge-Deploy wechselt den App-Ordner
und übernimmt vorher alle Dateien aus den Unterordnern von
`var/state` (auch aus tieferen Ebenen), etwa `tokens` und die
Vermerke eigener Module; eine Vorlage muss dafür nichts erklären. Das
Deploy-Log nennt je Ordner die Zahl der Dateien. Nicht übernommen
werden `var/state/locks`, Dateien direkt unter `var/state`,
symbolische Links und halbfertige Dateien (`.tmp`). Ein Fehler beim
Übernehmen bricht den Deploy vor dem Wechsel ab. Eine Änderung
zwischen Übernahme und Wechsel kann verloren gehen.

[nach oben](#shared-hosting-site-toolkit)

---

## Vor dem Push prüfen

Der Pre-Push-Hook (`sh scripts/install-hooks.sh` richtet ihn ein)
prüft den Stand in einem Klon: `lint:neu`, `ci:dev` und `ci:preview`.
Das dauert 20 bis 30 Minuten. Git öffnet die Verbindung zu GitHub vor
dem Hook; in der Wartezeit kann sie abbrechen, und der Push scheitert
trotz grüner Prüfung.

Deshalb lässt sich die Prüfung vom Push trennen: `push:pruefen` führt
dieselben Schritte aus wie der Hook, ohne Verbindung zu GitHub. `REF`
ist optional (Vorgabe `HEAD`); es gilt der Commit dieses Refs.

```bash
composer run push:pruefen
composer run push:pruefen -- REF
```

Nach grüner Prüfung liegt im gemeinsamen Git-Verzeichnis der Vermerk
`push-geprueft/<Commit>` (eine leere Datei; Hauptordner und
Arbeitsbäume teilen ihn). Ein `git push` dieses Commits prüft nicht
erneut und ist sofort fertig. Ohne Vermerk prüft der Hook wie bisher
und legt ihn danach an; bricht die Verbindung dann ab, genügt es, `git
push` zu wiederholen. Scheitert ein Schritt, entsteht kein Vermerk.
Ein unbekannter `REF` endet mit Fehlermeldung, ohne Prüfung. Zum
Überspringen gibt es keinen Schalter.

Nach dem Push auf `dev` und bei Pull Requests laufen dieselben
Prüfungen auch auf GitHub (`.github/workflows/tests.yml`): `lint:neu`,
`ci:dev` und `ci:preview` als drei getrennte Jobs. Die lokale
Prüfung bleibt der erste Schritt; auf GitHub scheitern dann kaum
noch Läufe.

[nach oben](#shared-hosting-site-toolkit)
