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
`src/Http/Task/TaskRunner.php`. Routen und Renderer-Liste enthalten noch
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

- Regelt: Der Build legt fertige Seiten und Bruchstücke unter var/cache/html
  ab, die Runtime liefert sie aus. Die halb-statische Kontaktvorlage liegt
  unter var/cache/templates, das CSS unter public/css.
- Stand: implizit, kein Vertragstest; Ablage und Leser teilen nur Pfade.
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
  - Test: offen (Vertragstest folgt in app-844.3.1).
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
  Dev-Beobachter je Typ.
- Stand: fehlt als Deklaration; die Angaben sind heute verstreut.
- Beleg:
  - Code: Renderer-Liste in `src/cli/php/Site/SiteBuildService.php` (create),
    Routen in `src/Http/Routes.php`, Beobachter in `src/cli/py/dev/dev.py`
    (setup_watchers).
  - Test: offen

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

- V2: Vertragstest für die Ablage zwischen Build und Runtime fehlt
  (app-844.3.1).
- V4: Site-Definition als eine Deklaration fehlt; ein Vertragstest fehlt.
- V6: Aufgabennamen und Handler tragen Lebenslauf-Namen statt
  inhaltsneutraler Namen.
