# ## CI ausführen
#
# `cli ci <pipeline>` führt die CI-Pipeline des Projekts aus: Es klont
# das Projekt in einen Arbeitsordner, installiert, baut und prüft dort.
# `cli ci` deployt nichts auf ein echtes Ziel; Preview- und Prod-Deploy
# übernimmt `cli deploy` (siehe unten).
#
# Vorlage-Repos prüfen die Grenze öffentlich/intern der Laufzeit mit
# `php vendor/blaumohn/gaksash-cli/scripts/grenze-pruefen.php
# --wurzel=. --lage=vorlage`
# (optional `--laufzeit=ORDNER`).
#
# ```bash
cli ci dev
# ```
#
# ## Deploy von GitHub
#
# `cli deploy <pipeline>` deployt `preview` oder `prod` des Projekts: Es
# startet `bin/cd` des Pakets in der Projektwurzel. Die Werte der
# Pipeline kommen von stdin (Gruppe und Name, wie in
# `.local/<pipeline>.yaml`), `LAST_DEPLOY_COMMIT` und `PIPELINE_RUN_ID`
# aus der Umgebung. Gibt es seit `LAST_DEPLOY_COMMIT` keine Änderungen,
# endet der Befehl mit Exit 0 und „Kein Deploy“; sonst installiert er
# die Abhängigkeiten, baut das Artefakt, prüft es und deployt per SFTP.
# Der Exit-Code ist der von `bin/cd`. Die Pipeline `dev` hat kein
# Deploy-Ziel; der Befehl lehnt sie ab.
#
# Eine Workflow-Vorlage für GitHub Actions liegt im Paket. Das Projekt
# kopiert sie nach `.github/workflows/deploy.yml`; sie startet bei Push
# auf die Zweige `preview` und `prod` und von Hand und ruft
# `vendor/bin/cli deploy` mit dem Zweignamen auf. Ein Start von Hand
# gilt als erster Deploy.
#
# ```bash
mkdir -p .github/workflows
cp vendor/blaumohn/gaksash-cli/src/resources/github/deploy.yml \
  .github/workflows/deploy.yml
# ```
#
# Die Werte liegen in der GitHub-Umgebung (Environment) mit dem Namen
# des Zweigs, `preview` und `prod`. Als Variable (Vars) braucht der
# Workflow `APP_ROOT_URL` und `SITE_NAME`; weitere Werte der Gruppen
# `app`, `content`, `captcha`, `contact`, `mail`, `rate_limit`, `smtp`
# und `sftp` stehen im Werteblock der Vorlage. Als Secret braucht er
# `SMTP_PASS`, `SFTP_PASS`, `SFTP_HOST`, `SFTP_USER` und
# `SSH_KNOWN_HOST_LINE` (Host und Benutzer auch als Variable möglich).
# Fehlt ein Wert, den die Pipeline verlangt, bricht der Deploy im
# Schritt Setup ab und nennt ihn.
#
# Zustand unter `var/state`: Ein Folge-Deploy wechselt den App-Ordner
# und übernimmt vorher alle Dateien aus den Unterordnern von
# `var/state` (auch aus tieferen Ebenen), etwa `tokens` und die
# Vermerke eigener Module; eine Vorlage muss dafür nichts erklären. Das
# Deploy-Log nennt je Ordner die Zahl der Dateien. Nicht übernommen
# werden `var/state/locks`, Dateien direkt unter `var/state`,
# symbolische Links und halbfertige Dateien (`.tmp`). Ein Fehler beim
# Übernehmen bricht den Deploy vor dem Wechsel ab. Eine Änderung
# zwischen Übernahme und Wechsel kann verloren gehen.
