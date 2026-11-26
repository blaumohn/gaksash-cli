# Entwurf: Schichten und Verträge

Diese Doku beschreibt den Ist-Stand der Trennung von Gerüst, Vorlage und
Instanz (Epic app-844). Sie nennt nur, was Code oder Test belegen; Offenes
ist als offen gekennzeichnet. Das Zielbild steht in der README-Einleitung
und im Epic. Vorläufer sind KEP-Lite-0012 und ADR-0006 im Docs-Repo; deren
Stufe 1a (Blog als zweiter Inhaltstyp) ist umgesetzt.

Pfade in Backticks sind relativ zur Repo-Wurzel und eingecheckt.
`tests/py/test_entwurf_doc.py` prüft sie. Erzeugte oder lokale Ziele stehen
ohne Backticks.

## Schichten

### Gerüst

Inhaltsunabhängige Technik: Konfiguration, HTTP-Laufzeit, Build-Ablauf,
Deploy und Aufgabenkanal. Beispiele: `src/resources/pipeline-config/manifest.yaml`,
`src/Http/SiteHtmlCache.php`, `src/Http/Routes.php`,
`src/cli/php/Site/SiteBuildService.php`, `src/cli/py/deploy/`,
`src/Http/Task/TaskRunner.php`. Die Renderer-Liste steht in der
Vorlage-Datei `src/resources/build/build-plan.yaml`; die Routen enthalten noch
die Seitentypen der Vorlage (V4).

### Vorlage

Die Website-Vorlage mit Lebenslauf, Blog, Startseite und Kontakt: Renderer,
Twig-Vorlagen, Schemas, Beschriftungen und Assets. Beispiele:
`src/cli/php/Site/CvContentRenderer.php`, `src/cli/php/Site/BlogPostRenderer.php`,
`src/resources/templates/`, `src/resources/build/schemas/`,
`src/resources/build/labels.json`.

### Instanz

Alles, was eine konkrete Website ausmacht und nicht im Checkout liegt: die
Inhaltsdaten unter CONTENT_PATH, die lokale Konfiguration .local/<pipeline>.yaml,
die CI-Geheimnisse und das Deploy-Ziel.

## Verträge

### V1 Konfiguration

- Regelt: Welche Variablen es gibt, in welcher Phase (setup, build, runtime,
  deploy) sie gelten und welche Pipeline (dev, preview, prod) sie braucht.
- Stand: gebaut
- Beleg:
  - Code: `src/resources/pipeline-config/manifest.yaml`,
    `src/resources/pipeline-config/dev.yaml`,
    `src/resources/pipeline-config/preview.yaml`,
    `src/resources/pipeline-config/prod.yaml`; Paket pipeline-config-spec/lib
    in `composer.json`.
  - Test: `tests/php/ConfigCompiledTest.php`, `tests/php/ConfigCommandTest.php`,
    `tests/php/PipelineCommandConfigTest.php`

### V2 Build → Runtime

- Regelt: build site schreibt die Artefakte, die die Runtime ausliefert.
  Artefakt-Arten und Orte:
  - ganze Seite: var/cache/html, z. B. home/<lang>/index.html,
    blog/<lang>/<slug>.html, cv-public.<lang>.html.
  - Bruchstück: var/cache/html, z. B. site-header.<lang>.html,
    error-<key>.<lang>.html, lang-select-*.
  - halb-statische Vorlage: var/cache/templates/contact/<lang>.twig, zur
    Laufzeit von Twig gerendert.
  - Asset: CSS unter public/css; entsteht über build css bzw. build:css in
    `package.json`, nicht über build site, und ist deshalb nicht Teil der
    Liste.
- Stand: gebaut; Ablage und Leser teilen Pfade, die Liste der Artefakte ist
  festgehalten und geprüft.
- Beleg:
  - Code (Schreiber): `src/cli/php/Site/BaseContentRenderer.php`,
    `src/cli/php/Site/BlogRendererBase.php`,
    `src/cli/php/Site/HomeContentRenderer.php`; Kontaktvorlage über
    `src/cli/php/Site/ContactContentRenderer.php`; CSS über das Skript
    build:css in `package.json`, im Dev-Betrieb `src/cli/py/dev/watchers/css.py`.
  - Code (Leser): `src/Http/SiteHtmlCache.php`, eingebunden in
    `src/Http/AppContext.php`, ausgeliefert in `src/Http/Actions/`. Twig
    rendert zur Laufzeit nur in `src/Http/ErrorHandler.php`,
    `src/Http/Middleware/LangMiddleware.php`,
    `src/Http/Actions/ContactFormAction.php` und
    `src/Http/Actions/ContactSubmitAction.php`.
  - Außerhalb des Builds schreibt nur
    `src/Http/Task/Cv/CvPublishTaskHandler.php` nach var/cache/html.
    `src/cli/php/Token/LocalTokenCli.php` liest nur: Es reicht SiteHtmlCache
    an CvTokenSubjectResolver::hasPrivate weiter.
  - Test: `tests/php/Feature/BuildArtifactContractFeatureTest.php` baut die
    Demo-Inhalte mit build site und vergleicht die Dateien unter
    var/cache/html und var/cache/templates mit der Liste
    `tests/php/Feature/expected/build-artifacts.txt`.
    `tests/php/SiteHtmlCacheTest.php` prüft nur den Cache. Ende-zu-Ende-Belege:
    `tests/php/Feature/CvFeatureTest.php`, `tests/php/Feature/HomeFeatureTest.php`,
    `tests/php/Feature/BlogFeatureTest.php`.

### V3 Inhalt

- Regelt: Inhaltsdaten der Instanz werden vor dem Rendern gegen die Schemas
  der Vorlage geprüft; ein Verstoß bricht den Build ab.
- Stand: gebaut
- Beleg:
  - Code: `src/cli/php/Site/SiteValidateService.php`,
    `src/cli/php/Site/BaseSchemaValidator.php`, `src/resources/build/schemas/`;
    Aufrufer `src/cli/php/Command/BuildCommand.php`.
  - Test: `tests/php/SchemaValidatorTest.php`,
    `tests/php/BaseSchemaValidatorTest.php`, `tests/php/LabelsValidatorTest.php`

### V4 Site-Definition

- Regelt: Welche Seitentypen eine Site hat, mit Renderer, Route und
  Dev-Beobachter je Typ. Der Build-Plan kennt zwei Builder-Arten: renderer
  (PHP-Renderer-Klasse) und command (externes Programm mit argv und
  outputs). Ein command-Eintrag startet ohne Shell im App-Root; die einzige
  Übergabe an das Programm sind die Umgebungsvariablen BUILD_CONTENT_PATH,
  BUILD_LANGS, BUILD_BASE_PATH und BUILD_OUT_DIR. Die erklärten Ausgaben
  (relativ zu BUILD_OUT_DIR, Platzhalter {lang}) werden vor dem Start
  entfernt und nach dem Lauf geprüft; Exit-Code ungleich 0 oder eine
  fehlende Ausgabe bricht den Build ab.
- Stand: fehlt, Renderer-Liste deklariert; Routen und Dev-Beobachter noch
  verstreut.
- Beleg:
  - Code: Renderer-Liste in `src/resources/build/build-plan.yaml` mit Schema
    `src/resources/schemas/build-plan.schema.json`, geladen von
    `src/cli/php/Site/BuildPlan.php`; Befehle in
    `src/cli/php/Site/CommandBuilder.php`; Routen in `src/Http/Routes.php`,
    Beobachter in `src/cli/py/dev/dev.py` (setup_watchers).
  - Test: `tests/php/Feature/BuildPlanFeatureTest.php`,
    `tests/php/Feature/CommandBuilderFeatureTest.php`

### V5 Deploy

- Regelt: Der Deploy überträgt den gebauten Stand per SFTP in Slots auf das
  Ziel und schaltet um, ohne die Inhaltstypen zu kennen.
- Stand: gebaut, inhaltsblind
- Beleg:
  - Code: `src/cli/py/deploy/`
  - Test: `tests/py/test_deploy_machine.py`, `tests/py/test_sftp_deploy.py`,
    `tests/py/test_content_tree.py`, `tests/php/TaskDeployTest.php`

### V6 Aufgabenkanal

- Regelt: Die CLI legt Aufgaben per SFTP unter var/tasks auf dem Ziel ab und
  löst sie per HTTP aus; die Runtime führt sie über Handler aus und legt das
  Ergebnis unter var/tasks/results ab.
- Stand: gebaut, trägt noch Lebenslauf-Namen (cv_token_*, cv_publish in
  `src/cli/py/task/dispatch.py`; `src/Http/Task/Cv/`).
- Beleg:
  - Code: `src/Http/Task/`, `src/Http/Actions/TaskAction.php`,
    `src/cli/py/task/dispatch.py`
  - Test: `tests/py/test_task_dispatch.py`,
    `tests/php/Task/CvPublishTaskHandlerTest.php`,
    `tests/php/Task/TokenTaskHandlerTest.php`

## Offen

- V4: Renderer-Liste ist deklariert; Routen und Dev-Beobachter stehen noch
  nicht in einer Deklaration.
- V6: Aufgabennamen und Handler tragen Lebenslauf-Namen statt
  inhaltsneutraler Namen.
