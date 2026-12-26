# ## Vor dem Push prüfen
#
# Der Pre-Push-Hook (`sh scripts/install-hooks.sh` richtet ihn ein)
# prüft den Stand in einem Klon: `lint:neu`, `ci:dev` und `ci:preview`.
# Das dauert 20 bis 30 Minuten. Git öffnet die Verbindung zu GitHub vor
# dem Hook; in der Wartezeit kann sie abbrechen, und der Push scheitert
# trotz grüner Prüfung.
#
# Deshalb lässt sich die Prüfung vom Push trennen: `push:pruefen` führt
# dieselben Schritte aus wie der Hook, ohne Verbindung zu GitHub. `REF`
# ist optional (Vorgabe `HEAD`); es gilt der Commit dieses Refs.
#
# ```bash
composer run push:pruefen
composer run push:pruefen -- REF
# ```
#
# Nach grüner Prüfung liegt im gemeinsamen Git-Verzeichnis der Vermerk
# `push-geprueft/<Commit>` (eine leere Datei; Hauptordner und
# Arbeitsbäume teilen ihn). Ein `git push` dieses Commits prüft nicht
# erneut und ist sofort fertig. Ohne Vermerk prüft der Hook wie bisher
# und legt ihn danach an; bricht die Verbindung dann ab, genügt es, `git
# push` zu wiederholen. Scheitert ein Schritt, entsteht kein Vermerk.
# Ein unbekannter `REF` endet mit Fehlermeldung, ohne Prüfung. Zum
# Überspringen gibt es keinen Schalter.
#
# Nach dem Push auf `dev` und bei Pull Requests laufen dieselben
# Prüfungen auch auf GitHub (`.github/workflows/tests.yml`): `lint:neu`,
# `ci:dev` und `ci:preview` als drei getrennte Jobs. Die lokale
# Prüfung bleibt der erste Schritt; auf GitHub scheitern dann kaum
# noch Läufe.
