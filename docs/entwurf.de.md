# Entwurf: Schichten und Verträge

Diese Doku beschreibt den Ist-Stand der Trennung von Gerüst, Vorlage und
Instanz (Epic app-844). Sie nennt nur, was Code oder Test belegen; Offenes
ist als offen gekennzeichnet. Das Zielbild steht in der README-Einleitung
und im Epic. Vorläufer sind KEP-Lite-0012 und ADR-0006 im Docs-Repo; deren
Stufe 1a (Blog als zweiter Inhaltstyp) ist umgesetzt.

Pfade in Backticks sind relativ zur Repo-Wurzel und eingecheckt.
`tests/py/test_entwurf_doc.py` prüft sie. Erzeugte oder lokale Ziele stehen
ohne Backticks. Ausnahme ist die HTTP-Laufzeit (Namensraum App\Http): Sie
kommt als Composer-Paket blaumohn/gaksash-runtime und liegt nicht im Repo.
Pfade unter src/Http/ und die Schemas site, contact-form und
contact-messages unter src/resources/schemas/ sind relativ zur Paketwurzel
dieses Pakets.

## Schichten

### Gerüst

Inhaltsunabhängige Technik: Konfiguration, HTTP-Laufzeit, Build-Ablauf,
Deploy und Aufgabenkanal. Beispiele: `src/resources/pipeline-config/manifest.yaml`,
`src/Http/SiteHtmlCache.php`, `src/Http/Routes.php`,
`src/cli/php/Site/SiteBuildService.php`, `src/cli/py/deploy/`,
`src/Http/Task/TaskRunner.php`, `src/Http/TemplateRoot.php`
(Pfade unter src/Http/ im Paket blaumohn/gaksash-runtime). Die
Renderer-Liste steht in der Vorlage-Datei `vorlagen/karriere/build/build-plan.yaml`. Die
Seiten stehen in der Vorlage-Datei `vorlagen/karriere/build/site.yaml`.
`src/Http/Routes.php` registriert daraus die Seiten und den Kontakt-Weg
(Eintrag modules, bei der Karriere-Vorlage /contact); fest bleiben nur
/captcha.png und /tasks/dispatch. Das ausführbare Gerüst nennt keine
konkrete Vorlage und keinen Kontakt-Pfad;
`tests/py/test_template_boundary.py` prüft beides.

### Vorlage

Eine Vorlage bringt mit, was eine Art von Website ausmacht: Builder,
Seiten, Schemas, Beschriftungen, Assets und Demo-Inhalte. Alle Teile
liegen unter einer Wurzel, die TEMPLATE_PATH wählt. Mitgeliefert sind
zwei Vorlagen:

- `vorlagen/karriere/` mit Lebenslauf, Blog, Startseite und Kontakt
  baut mit PHP-Renderern und Twig, z. B.
  `vorlagen/karriere/php/Site/CvContentRenderer.php`,
  `vorlagen/karriere/php/Site/BlogPostRenderer.php` und
  `vorlagen/karriere/templates/`.
- `vorlagen/handwerk/` mit Startseite, Leistungen, Werkstücken und
  Kontakt eines erfundenen Schuh-Studios baut alle Seiten mit einem
  Befehls-Builder (command) ohne Twig: `vorlagen/handwerk/build.mjs`
  ruft Astro auf.

Gemeinsame Teile jeder Vorlage, relativ zur Vorlagenwurzel:

- build/build-plan.yaml: Builder mit Ausgaben, public, schemas und
  watch (V4)
- build/site.yaml: Seiten, modules und views (V4)
- build/assets/css/entries.json: CSS-Eingänge
- build/assets/static.json: öffentliche statische Dateien
- optional build/contact-form.yaml mit contact/contact.yaml: Felder,
  Meldungen und Mail des Kontakt-Moduls (V4)
- build/schemas/: Inhaltsschemas (V3)
- fixtures/: Demo-Inhalt für CONTENT_PATH
- optional package.json mit package-lock.json: Node-Abhängigkeiten der
  Vorlage, die das Einrichten mit npm ci installiert

Beispiele: `vorlagen/handwerk/build/build-plan.yaml`,
`vorlagen/handwerk/build/site.yaml`,
`vorlagen/handwerk/build/contact-form.yaml`,
`vorlagen/handwerk/build/schemas/`, `vorlagen/handwerk/fixtures/`,
`vorlagen/handwerk/package.json`, `vorlagen/handwerk/package-lock.json`.
Die Karriere-Vorlage hat keine package.json; sie bringt zusätzlich
Beschriftungen in `vorlagen/karriere/build/labels.json` mit, ihr
Demo-Inhalt liegt in `vorlagen/karriere/fixtures/`. Die folgenden
Einzelheiten der Karriere-Vorlage stehen als Beispiel.

Der Einstieg `vorlagen/karriere/autoload.php` registriert den Namensraum
Vorlage\Karriere für den PHP-Baum der Vorlage; der Build-Plan bindet ihn
vor der Prüfung der Renderer-Klassen ein. CSS-Eingänge stehen als
input/output-Liste in `vorlagen/karriere/build/assets/css/entries.json`, öffentliche
statische Dateien in `vorlagen/karriere/build/assets/static.json`; build site kopiert
nur diese Dateien nach public/. Ein Eintrag der Liste trägt optional source:
template (Standard, Eingang relativ zur Vorlagenwurzel) oder scaffold
(Eingang relativ zum Asset-Ordner des Gerüsts `src/resources/assets/`). So
bindet die Karriere-Vorlage das Gerüst-Skript
`src/resources/assets/js/contact-keep.js` ein, ohne es zu kopieren. Das
Skript bewahrt die Eingaben des Kontaktformulars beim Neuladen im
sessionStorage des Tabs: Es liest die Feldnamen aus data-contact-fields am
form[data-contact-form] (vom Gerüst gesetzt, ohne CAPTCHA-Felder) und
löscht den Eintrag auf einer Bestätigungsseite mit data-contact-done. Ohne
JavaScript zeigt das Formular einen Hinweis in noscript.

### Instanz

Alles, was eine konkrete Website ausmacht und nicht im Checkout liegt: die
Inhaltsdaten unter CONTENT_PATH, die lokale Konfiguration .local/<pipeline>.yaml,
die CI-Geheimnisse und das Deploy-Ziel.

## Verträge

### V1 Konfiguration

- Regelt: Welche Variablen es gibt, in welcher Phase (setup, build, runtime,
  deploy) sie gelten und welche Pipeline (dev, preview, prod) sie braucht.
  Das Gerüst-Paket liefert nur das Manifest mit Standardwerten für reine
  Mechanik (CAPTCHA_TTL_SECONDS 600, CAPTCHA_MAX_GET 10, CONTACT_MAX_POST
  5, RATE_LIMIT_WINDOW_SECONDS 600); alle übrigen Werte nennt die Instanz
  in pipeline-config/<pipeline>.yaml der Projektwurzel (versioniert) und
  in .local/<pipeline>.yaml (Geheimnisse, überschreibt die Pipeline-Datei).
  Fehlt ein Pflichtwert, endet der Befehl mit „Fehlende Pflicht-Variable“
  und dem Namen. Bis zum Schnitt ist das Repo selbst die Karriere-Instanz.
  TEMPLATE_PATH wählt für setup, build und runtime die Vorlagenwurzel:
  relativer Verzeichnispfad im App-Root außerhalb von public/, ohne
  Standardwert; dev, preview und prod wählen die mitgelieferte Vorlage
  explizit. CONTENT_PATH bleibt die eigenständige Wahl der Instanzdaten.
  Liegt in der Vorlagenwurzel eine package.json, installiert cli setup nach
  den Node-Abhängigkeiten des App-Roots deren Abhängigkeiten mit npm ci aus
  der package-lock.json in der Vorlagenwurzel; fehlt die Lockdatei, bricht
  setup vor dem ersten Installationsschritt ab.
  Zuletzt führt setup das npm-Skript qa:a11y:ensure-browser aus, wenn die
  package.json der Projektwurzel es nennt. Nennt sie es nicht oder fehlt
  sie, schreibt setup eine Hinweiszeile mit dem Namen des Skripts und
  endet mit 0. Ist sie kein gültiges JSON, bricht setup vor dem ersten
  Installationsschritt mit Exit 1 und einer Meldung ab, die die Datei
  nennt.
  SITE_NAME (Gruppe site) ist der Anzeigename der Site, den Vorlagen zeigen;
  die Karriere-Vorlage setzt ihn in die Kopfzeile, name_kurz bleibt Inhalt
  der Vorlage für Lebenslauf, Fußzeile und Markdown. SITE_NAME gilt nur in
  der Phase build und hat keinen Standardwert. Ein Befehls-Builder (V4)
  erhält SITE_NAME als Umgebungsvariable BUILD_SITE_NAME. dev und preview
  tragen den Demo-Wert „Alex B.“ in den Pipeline-Dateien; prod hat im Repo
  keinen Wert, der Mensch setzt ihn in .local/prod.yaml, per CLI oder als
  GitHub-Variable SITE_NAME der Umgebung (deploy.yml reicht sie in der
  Gruppe site an bin/cd weiter). Fehlt der prod-Wert, bricht der Deploy im
  ersten Schritt „Setup (prod)“ mit „Fehlende Pflicht-Variable: SITE_NAME“
  ab, weil die Bibliothek den Snapshot aller Phasen prüft. Bei einer
  bestehenden .local/prod.yaml bricht cli config prod init ab und lässt sie
  unverändert; cli config prod lint meldet dann den fehlenden Wert, und der
  Mensch ergänzt SITE_NAME selbst.
  Zweite Site im selben Repo (nur Stufe 2): Eine Site unterscheidet sich
  von einer anderen nur in Werten wie TEMPLATE_PATH, SITE_NAME und
  CONTENT_PATH. Der Wrapper scripts/site.py (Aufruf mit dem Python aus
  .venv: site.py ORDNER BEFEHL PIPELINE [ARGUMENTE]) liest die
  versionierte Site-Datei ORDNER/<pipeline>.yaml und ruft bin/cli BEFEHL PIPELINE mit diesen
  Werten als --overrides auf; Gerüst, Manifest und Bibliothek bleiben
  unverändert. Die Site-Datei ist eine flache YAML-Zuordnung KEY: WERT
  ohne Gruppen, nur mit Variablen des Manifests und nur mit Werten vom
  Typ Zeichenkette oder Zahl (Zahlen gehen als Zeichenkette an bin/cli);
  bool (auch yes, no, on, off), null, Liste, Zuordnung, Datum, eine leere
  Datei oder eine Datei ohne Zuordnung lehnt der Wrapper mit Exit 1 ab,
  ohne bin/cli zu starten. Sie enthält keine Geheimnisse. Die Site-Werte
  kommen als Quelle cli und gewinnen daher über die Pipeline-Datei und
  die lokale Schicht (cli > local > file); Schlüssel, die die Site-Datei
  nicht setzt, kommen weiter aus der Pipeline-Datei und aus
  .local/<pipeline>.yaml des App-Roots. Die lokale Schicht ist für alle
  Sites eines App-Roots gemeinsam. Ein im Aufruf angegebenes --overrides
  (flaches JSON-Objekt mit Zeichenketten- oder Zahlwerten) führt der
  Wrapper mit den Site-Werten zusammen, dessen Werte gewinnen; so kommen
  Geheimnisse und Deploy-Werte aus dem Aufruf oder aus .local. bin/cli
  erhält genau ein --overrides; Exit-Code, stdout und stderr stammen von
  bin/cli. Die Ausgaben bleiben gemeinsam: var/config/config.json,
  var/cache/html und public/ gehören zum App-Root, ein Build über den
  Wrapper ersetzt die Ausgaben des vorigen Builds, je App-Root ist eine
  Site zur Zeit gebaut. start lehnt der Wrapper ab, weil dev.py bei
  Änderungen ohne Site-Werte neu baut (Durchreichen in app-844.4.6).
  Quelle der Bibliothek pipeline-config-spec/lib (Entwicklerwerkzeug):
  `scripts/set-config-spec-repo.py` patcht im Ordner der composer.json
  require (je Paket gemischt) und repositories (ersetzt) aus einem
  Eintrag einer JSON-Liste von Quellen, etwa ein lokaler Worktree über
  ein path-Repository oder GitHub über vcs. Ein Eintrag darf mehrere
  Pakete setzen, etwa Bibliothek und Laufzeit blaumohn/gaksash-runtime
  über zwei path-Repositories. Die Liste liegt außerhalb
  des Repos unter
  $XDG_CONFIG_HOME/shared-hosting-site-toolkit/config-spec-repos.json;
  ist XDG_CONFIG_HOME nicht gesetzt, leer oder relativ, gilt
  ~/.config/shared-hosting-site-toolkit/config-spec-repos.json.
  Ein Pfad als Argument hat Vorrang. Im Repo
  liegt nur das Beispiel `scripts/config-spec-repos.example.json` ohne
  Rechnerpfade. --entry N wählt den N-ten Eintrag ohne Rückfrage, sonst
  fragt das Skript nach der Nummer. Danach läuft composer update für alle
  Pakete des Eintrags, mit --no-install nur für composer.lock, mit --no-update gar
  nicht. Fehlt die Liste oder ist der Eintrag ungültig, endet das
  Skript mit Exit 1 und lässt composer.json unverändert.
- Stand: gebaut
- Beleg:
  - Code: Manifest mit Standardwerten im Paket
    `src/resources/pipeline-config/manifest.yaml`; Werte der Instanz in
    `pipeline-config/dev.yaml`, `pipeline-config/preview.yaml`,
    `pipeline-config/prod.yaml` (Projektwurzel), Geheimnisse in
    .local/<pipeline>.yaml; Paket pipeline-config-spec/lib
    in `composer.json`.
    Auflösung der Vorlagenwurzel in `src/Http/TemplateRoot.php` (Paket
    blaumohn/gaksash-runtime),
    Node-Abhängigkeiten der Vorlage in
    `src/cli/php/Setup/TemplateNodeDependencies.php`.
    Kopfzeile aus SITE_NAME in
    `vorlagen/karriere/php/Site/SiteHeaderRenderer.php`, Weitergabe im Deploy
    in `.github/workflows/deploy.yml`.
    Wahl einer zweiten Site in `scripts/site.py`.
    Quelle der Bibliothek in `scripts/set-config-spec-repo.py` mit
    dem Beispiel `scripts/config-spec-repos.example.json`.
  - Test: `tests/php/ConfigCompiledTest.php`, `tests/php/ConfigCommandTest.php`,
    `tests/php/PipelineCommandConfigTest.php`, `tests/php/TemplateRootTest.php`,
    `tests/php/Feature/TemplateRootFeatureTest.php`,
    `vorlagen/karriere/tests/SiteHeaderRendererTest.php`,
    `tests/php/Setup/TemplateNodeDependenciesTest.php`,
    `tests/php/Feature/SetupTemplateNodeFeatureTest.php`,
    `tests/py/test_site_wrapper.py` mit der Test-Site
    `tests/py/fixtures/site-wahl/preview.yaml`,
    `tests/py/test_set_config_spec_repo.py`

### V2 Build → Runtime

- Regelt: build site schreibt die Artefakte, die die Runtime ausliefert.
  Artefakt-Arten und Orte:
  - ganze Seite: var/cache/html, z. B. home/<lang>/index.html,
    blog/<lang>/<slug>.html, cv-public.<lang>.html.
  - Bruchstück: var/cache/html, z. B. site-header.<lang>.html,
    error-<key>.<lang>.html, lang-select-*.
  - halb-statische Vorlage: var/cache/templates/contact/<lang>.twig, zur
    Laufzeit von Twig gerendert.
  - Formular-HTML mit Markierungen: var/cache/html/<form bzw. sent aus
    modules der Site-Definition>, je Sprache eine ganze Seite aus einem
    beliebigen Generator. Das Gerüst füllt sie zur Laufzeit ohne Twig über
    die DOM-API: das Formular form[data-contact-form] (genau einmal), darin
    je Schemafeld ein Eingabeelement über name (input bei text und email,
    textarea bei textarea) sowie captcha_id und captcha_answer; im Dokument
    das CAPTCHA-Bild img[data-contact-captcha] und die Meldungsstelle
    [data-contact-error]. Die Bestätigung trägt beliebig viele Stellen
    [data-contact-sent="<feld>"]. Das action-Attribut setzt das Gerüst auf
    den Modulpfad mit APP_BASE_PATH.
  - Laufzeitseite mit Markierungen: var/cache/html/<lang_select bzw. error
    aus views der Site-Definition>, eine ganze Seite aus einem beliebigen
    Generator, ohne Kopf- und Fußfragmente des Gerüsts. Die Sprachauswahl
    (Status 300) ist eine Datei für alle Sprachen und trägt je Sprache aus
    CONTENT_LANGS genau einen Link a[data-lang-select="<lang>"]; ein Wert
    außerhalb von CONTENT_LANGS ist ein Fehler. Das Gerüst setzt dessen
    href per setAttribute auf ?<übrige Query ohne lang>&lang=<lang> (über
    App\Http\Url\QueryString), den Linktext schreibt der Generator. Die
    Fehlerseite liegt je Sprache vor und dient für 500 und die 429-Seite
    des Kontakt-Moduls; sie trägt genau ein [data-error-title] und genau
    ein [data-error-message], deren textContent das Gerüst setzt (500:
    Titel und Meldung aus der Texttabelle des Gerüsts in der Sprache der
    Anfrage, 429: rate_limited_title und rate_limited_text der
    Kontakt-Meldungen). Die Texttabelle App\Http\Lang\ErrorTexts hält je
    Sprache (de, en, es, pt) Titel, allgemeine Meldung und
    Speicher-Meldung, dazu not_found_title und not_found für 404 ohne
    erkannte Sprache; Vorlagen ergänzen nichts. Regel: keine erkannte
    Sprache, dann alle aus CONTENT_LANGS. Erkennt der ErrorHandler weder
    über das Anfrage-Attribut lang noch über lang=<lang> oder
    Accept-Language eine unterstützte Sprache, zeigt die Fehlerseite (404
    mit not_found_title und not_found, sonst 500 mit Titel und
    allgemeiner bzw. Speicher-Meldung) Titel und Meldung in jeder Sprache
    aus CONTENT_LANGS, in deren Reihenfolge; eine erste Sprache als Ersatz
    gibt es nicht. Die Seitenansicht liefert sie über
    RuntimePageView::allLangsError: html mit lang="mul", je Sprache ein
    section mit lang, h1 (Titel) und p (Meldung), mit Fehlerdetails beim
    500 danach genau ein p[data-error-detail] mit dem Text der Ausnahme.
    Im HTML-Modus mit views.error_all_langs liest sie die Datei
    var/cache/html/<error_all_langs> (Handwerk:
    `vorlagen/handwerk/src/pages/fehler.astro`, gebaut zu fehler.html):
    html mit lang="mul", je Sprache aus CONTENT_LANGS genau ein
    [data-error-lang="<lang>"], darin genau ein [data-error-title] und
    genau ein [data-error-message]; auf der Seite genau ein
    [data-error-detail]. Das Gerüst setzt lang und Text (nie HTML) je
    Block in der Reihenfolge von CONTENT_LANGS, entfernt Blöcke anderer
    Sprachen und ohne Detail das Detail-Element
    (`src/Http/View/RuntimePageMarkers.php`).
    Im Twig-Weg rendert die Vorlagendatei
    templates/error-all-langs.html.twig (Karriere:
    `vorlagen/karriere/templates/error-all-langs.html.twig`) im
    Grundgerüst der Vorlage, ohne Kopf- und Fußfragment; der Titel der
    Seite verbindet die Titel aller Sprachen mit „ / “. Der HTML-Modus
    erklärt diese Seite noch nicht und nimmt die Minimalseite. Mit
    erkannter Sprache bleibt die 404-Seite die der Vorlage in dieser
    Sprache und die 500-Seite die Fehlerseite in dieser Sprache. Nennt CONTENT_LANGS eine
    Sprache ohne Eintrag, bricht der Start der App (AppBuilder::build) mit
    einer Meldung ab, die diese Sprache nennt; eine Ersatzsprache gibt es
    nicht, und der Build prüft das nicht. Wie beim Formular-HTML gelten
    die Grenzen von libxml (HTML 4, nicht byte-gleich, UTF-8 ausdrücklich
    gesetzt). Für lang am html-Element gilt (auch im Twig-Weg): Eine
    Seite in einer Sprache trägt genau diese Sprache, eine Seite für
    alle Sprachen wie die Sprachauswahl trägt dort lang="mul"
    (BCP 47: mehrere Sprachen; die Abschnitte je Sprache tragen ihr
    eigenes lang); einen Standardwert wie de gibt es nicht.
  - Asset: CSS unter public/css; entsteht über bin/cli build <PIPELINE> css
    (Einstiege build:css in `package.json`, css:build in `composer.json`)
    aus `vorlagen/karriere/build/assets/css/entries.json` (allgemein
    build/assets/css/entries.json der Vorlagenwurzel), nicht über build
    site, und ist deshalb nicht Teil der Liste. bin/cli löst TEMPLATE_PATH
    der Pipeline mit App\Http\TemplateRoot auf und übergibt die
    kanonische Wurzel als Argument an `scripts/template-css.mjs`; das
    Skript löst selbst keine Konfiguration auf. stylelint läuft über
    bin/cli template <PIPELINE> lint-css (Einstiege lint:css) auf
    demselben Weg. Statische Dateien unter public/js kopiert build site
    aus `vorlagen/karriere/build/assets/static.json`;
    sie liegen ebenfalls außerhalb der Liste.
  - Asset aus einem Befehl: Ein command-Eintrag des Build-Plans erklärt mit
    dem Schlüssel public Dateien und Ordner (abschließendes /), die das
    Programm unter BUILD_PUBLIC_DIR (var/cache/public) schreibt, etwa
    Generator-CSS und -JS mit Hash-Namen oder Bilder aus dem Inhalt. Das
    Gerüst leert den Bereitstellungsordner vor jedem Lauf, entfernt die
    alten Ziele unter public/ und kopiert danach nur die erklärten Einträge
    byte-gleich an denselben relativen Pfad unter public/; fehlt ein
    erklärter Eintrag oder ist ein erklärter Ordner ohne Datei, bricht
    build site ab (Eintrag, Befehl, Pfad). public/ ist ganz Ausgabe
    (.gitignore): index.php und .htaccess schreiben setup und build aus
    src/resources/project-public, den Rest der Build. Es liegt ganz im
    Artefakt; verify_artifact vergleicht es mit dem Arbeitsbaum.
- Stand: gebaut; Ablage und Leser teilen Pfade, die Liste der Artefakte ist
  festgehalten und geprüft.
- Beleg:
  - Code (Schreiber): `src/cli/php/Site/BaseContentRenderer.php`,
    `vorlagen/karriere/php/Site/BlogRendererBase.php`,
    `vorlagen/karriere/php/Site/HomeContentRenderer.php`; Kontaktvorlage über
    `vorlagen/karriere/php/Site/ContactContentRenderer.php`; statische Dateien über
    `src/cli/php/Site/StaticAssetCopier.php`; public-Ausgaben eines Befehls
    über `src/cli/php/Site/CommandBuilder.php`; CSS über
    `src/cli/php/Command/BuildCommand.php` und
    `src/cli/php/Util/TemplateCssScript.php` (`scripts/template-css.mjs`
    mit übergebener Wurzel), Lint über template <PIPELINE> lint-css in
    `src/cli/php/Command/TemplateCommand.php`, im Dev-Betrieb
    `src/cli/py/dev/watchers/css.py`.
  - Code (Leser, Pfade unter src/Http/ im Paket
    blaumohn/gaksash-runtime): `src/Http/SiteHtmlCache.php`, eingebunden in
    `src/Http/AppContext.php`, ausgeliefert in `src/Http/Actions/`. Twig
    rendert zur Laufzeit nur, wenn die Vorlage templates/ hat: ohne views
    Sprachauswahl, 500 und 429 sowie die Fehlerseite ohne Sprache
    (`vorlagen/karriere/templates/error-all-langs.html.twig`) in
    `src/Http/View/TwigRuntimePageView.php` und im Twig-Modus Formular und
    Bestätigung in `src/Http/Contact/TwigContactView.php`.
    `src/Http/Middleware/LangMiddleware.php`, `src/Http/ErrorHandler.php`,
    `src/Http/Actions/ContactFormAction.php` und
    `src/Http/Actions/ContactSubmitAction.php` rufen nur die beim Start
    gewählte Darstellung `src/Http/View/RuntimePageView.php`. Die
    Laufzeitseiten mit Markierungen liest
    `src/Http/View/HtmlRuntimePageView.php` und füllt
    `src/Http/View/RuntimePageMarkers.php`. Die Fehlertexte je Sprache
    stehen in `src/Http/Lang/ErrorTexts.php`, den Start prüft
    `src/Http/AppBuilder.php`. Das Formular-HTML mit
    Markierungen liest `src/Http/Contact/HtmlContactView.php` und füllt
    `src/Http/Contact/ContactHtmlMarkers.php`. Laden und Speichern über
    libxml teilen beide Marker-Klassen in `src/Http/View/HtmlDom.php`.
  - Außerhalb des Builds schreibt nur
    `src/Http/Task/Publish/PublishTaskHandler.php` nach var/cache/html.
    `src/cli/php/Token/LocalTokenCli.php` liest nur: SiteTokenSubjectResolver
    prüft die privaten Artefakte der Token-Seiten (private_artifact).
  - Test: `tests/php/Feature/BuildArtifactContractFeatureTest.php` baut die
    Demo-Inhalte mit build site und vergleicht die Dateien unter
    var/cache/html und var/cache/templates mit der Liste
    `tests/php/Feature/expected/build-artifacts.txt`. Der zweite Fall baut
    eine Test-Vorlage im HTML-Modus mit einem Befehl aus
    `tests/php/Feature/fixtures/contact-html/` und erwartet je Sprache genau
    das erklärte Formular- und Bestätigungs-HTML, ohne Kontakt-Twig. Der
    dritte Fall baut eine Test-Vorlage ohne templates/ mit views aus
    `tests/php/Feature/fixtures/runtime-html/` und erwartet genau die
    erklärten Sprachauswahl- und Fehlerdateien (neben Startseite und
    Kontakt-HTML), ohne var/cache/templates. Die Markierungen prüft
    `tests/php/RuntimePageMarkersTest.php`, die Laufzeit ohne Twig
    `tests/php/Feature/RuntimeHtmlFeatureTest.php`. Die Fehlertexte prüft
    `tests/php/Lang/ErrorTextsTest.php`, den Startabbruch und die
    Fehlerseite ohne Sprache
    `tests/php/Feature/ErrorHandlerFeatureTest.php`.
    public-Ausgaben eines Befehls prüft
    `tests/php/Feature/CommandBuilderFeatureTest.php`, ihr Vorliegen im
    Artefakt `tests/py/test_verify_artifact.py`.
    `tests/php/SiteHtmlCacheTest.php` prüft nur den Cache. Ende-zu-Ende-Belege:
    `vorlagen/karriere/tests/Feature/CvFeatureTest.php`,
    `vorlagen/karriere/tests/Feature/HomeFeatureTest.php`,
    `vorlagen/karriere/tests/Feature/BlogFeatureTest.php`.

### V3 Inhalt

- Regelt: Inhaltsdaten der Instanz werden vor dem Rendern gegen die Schemas
  der Vorlage geprüft; ein Verstoß bricht den Build ab. Die Prüfung macht
  das Gerüst, nicht der Generator. Renderer-Klassen nennen ihre Schemas
  selbst; ein Befehls-Builder (V4) bindet sie mit dem Schlüssel schemas
  seines command-Eintrags an Inhaltsdateien unter CONTENT_PATH. Diese
  Dateien prüft build site vor dem ersten Builder, ein Verstoß startet kein
  Programm. Jedes Schema unter build/schemas der Vorlage (außer
  common.schema.json) braucht eine Bindung, sonst scheitert die Prüfung mit
  „Schema ohne Validator-Bindung“.
- Stand: gebaut
- Beleg:
  - Code: `src/cli/php/Site/SiteValidateService.php`,
    `src/cli/php/Site/BaseSchemaValidator.php`, `vorlagen/karriere/build/schemas/`;
    für Befehle `src/cli/php/Site/CommandContentValidator.php`,
    `src/cli/php/Site/ContentBinding.php`,
    `src/cli/php/Site/CommandBuilder.php` und
    `src/cli/php/Site/BuildPlan.php`; Aufrufer
    `src/cli/php/Command/BuildCommand.php`.
  - Test: `tests/php/SchemaValidatorTest.php`,
    `tests/php/BaseSchemaValidatorTest.php`,
    `vorlagen/karriere/tests/LabelsValidatorTest.php`,
    `vorlagen/karriere/tests/Feature/CommandContentFeatureTest.php`

### V4 Site-Definition

- Regelt: Welche Renderer und Seiten eine Site hat und welche Dev-Beobachter
  je Seitentyp laufen. Die Site-Definition legt für jede Seite Pfad,
  Artefakt und optional `private_artifact` fest. Eine Seite mit
  `private_artifact` (Muster mit {profile} und {lang}, ohne {slug}) ist
  eine Token-Seite; `token_view` ist entfallen und bricht das Laden ab.
  Der optionale Eintrag modules
  erklärt, unter welchem Pfad ein Modul des Gerüsts erreichbar ist
  (bekannt ist nur contact); fehlt er, hat die Site keinen Kontakt-Weg.
  Unbekannte oder doppelte Module, doppelte Pfade und Pfade auf den festen
  Gerüst-Wegen /captcha.png und /tasks/dispatch brechen das Laden ab.
  Der Build-Plan kennt zwei Builder-Arten: renderer
  (PHP-Renderer-Klasse) und command (externes Programm mit argv und
  outputs). In argv steht {template} für die aufgelöste Vorlagenwurzel
  (absoluter Pfad); ersetzt wird jedes Vorkommen in jedem Element, z. B.
  argv: [node, "{template}/build.mjs"]. Elemente ohne {template} bleiben
  unverändert. So baut eine Vorlage in jedem Ordner, unabhängig vom Namen.
  Ein command-Eintrag startet ohne Shell im App-Root; die einzige
  Übergabe an das Programm sind die Umgebungsvariablen BUILD_CONTENT_PATH,
  BUILD_LANGS, BUILD_BASE_PATH, BUILD_OUT_DIR, BUILD_PUBLIC_DIR und
  BUILD_SITE_NAME (Wert von SITE_NAME aus V1). Die erklärten Ausgaben
  (relativ zu BUILD_OUT_DIR, Platzhalter {lang}) werden vor dem Start
  entfernt und nach dem Lauf geprüft; Exit-Code ungleich 0 oder eine
  fehlende Ausgabe bricht den Build ab.
  Der optionale Schlüssel public eines command-Eintrags listet Dateien und
  Ordner (abschließendes /) relativ zu BUILD_PUBLIC_DIR, die nach public/
  gehen (V2); ohne public baut ein Befehl wie bisher, BUILD_PUBLIC_DIR ist
  trotzdem gesetzt. Beim Laden ungültig sind absolute Pfade (auch Laufwerk
  oder Schema), leere Segmente und die Segmente . und ... Reserviert sind
  index.php und .htaccess als erstes Segment und die festen Gerüst-Wege
  /captcha.png und /tasks/dispatch; vor dem ersten Builder sind außerdem
  alle Wege der Site-Definition (Seiten und Module) reserviert. Ein Ziel
  verdeckt einen Weg, wenn seine Segmente ein Anfang des Wegs sind oder ihm
  gleichen ({slug} passt auf jedes Segment), z. B. contact, blog/ oder
  blog/x bei /blog/{slug}; blog-media/ bleibt frei. Zwei public-Ziele, die
  gleich sind oder ineinander liegen, und public-Ziele, die sich mit einem
  output aus build/assets/static.json oder build/assets/css/entries.json
  der Vorlage überschneiden (gleich, darin oder darüber), brechen build
  site vor dem ersten Builder ab; die Meldung nennt Eintrag, Pfad und den
  anderen Eintrag bzw. die Datei. Die Prüfungen gegen die Site-Definition,
  static.json und entries.json laufen nur, wenn mindestens ein Befehl
  public-Einträge erklärt. Alle Vergleiche gelten ohne Rücksicht auf
  Groß- und Kleinschreibung (INDEX.PHP ist wie index.php reserviert).
  Der optionale Schlüssel schemas eines command-Eintrags bindet
  Inhaltsschemas der Vorlage an Inhaltsdateien der Instanz (V3). Jedes
  Element hat genau die Felder schema und content. schema ist ein reiner
  Dateiname unter build/schemas der Vorlage, content ein Pfad relativ zu
  CONTENT_PATH (BUILD_CONTENT_PATH): ohne abschließendes / eine Datei, mit
  / ein Ordner, dessen Dateien *.yaml direkt darin (nicht rekursiv,
  sortiert) gelten. Beim Laden brechen ab: ein Element mit fehlendem oder
  zusätzlichem Feld („Build-Plan ungültig“), ein schema mit / oder \
  oder gleich . bzw. .. („Schemaname ungültig“), eine fehlende
  Schemadatei („Schema fehlt“) und ein content, der absolut ist (auch
  Laufwerk oder Schema), ein leeres Segment oder die Segmente . und ..
  enthält („Inhaltspfad ungültig“); die Meldung nennt den Eintrag. Vor
  dem ersten Builder muss jede gebundene Datei vorliegen, YAML mit einem
  Mapping auf oberster Ebene sein und ihr Schema erfüllen; ein erklärter
  Ordner braucht mindestens eine Datei *.yaml. Die Meldung nennt Eintrag,
  Schema und Pfad; alle Bindungen werden geprüft. Zwei Einträge dürfen
  dasselbe Schema binden; ohne schemas prüft ein Befehl keinen Inhalt.
  Der optionale Schlüssel watch eines command-Eintrags listet Quellen der
  Vorlage, die der Dev-Server zusätzlich beobachtet: Pfade relativ zur
  Vorlagenwurzel, mit abschließendem / ein Ordner (rekursiv), sonst eine
  Datei, z. B. watch: ["src/", "build/", "build.mjs"]. Beim Laden
  ungültig sind wie bei public absolute Pfade (auch Laufwerk oder
  Schema), leere Segmente und die Segmente . und ..; die Meldung nennt
  Eintrag und Pfad. Die Existenz prüft der Build nicht.
  php bin/cli template <PIPELINE> watch [--overrides JSON] gibt je Zeile
  einen absoluten Pfad aus (Einträge, dann Pfade in erklärter
  Reihenfolge, Ordner ohne /); ohne watch gibt er nichts aus (Exit 0),
  ein fehlender Pfad endet mit Exit 1 und einer Meldung auf stderr, die
  Eintrag und Pfad nennt. Den Build-Plan wertet nur PHP aus.
  Der Dev-Server (bin/cli start, src/cli/py/dev/dev.py) beobachtet den
  ganzen Ordner CONTENT_PATH rekursiv (jede Datei), templates/ der
  Vorlage (*.twig), falls vorhanden, die CSS-Eingänge aus
  build/assets/css/entries.json und jeden Pfad aus template dev watch;
  jede Änderung baut mit build dev site neu. Ein fehlender watch-Pfad
  beendet dev.py vor dem Start des PHP-Servers mit Exit 1 und der
  Meldung. Ein --overrides von bin/cli start geht an dev.py und an jeden
  seiner Aufrufe von bin/cli, so dass Neubauten dieselben Site-Werte
  verwenden wie der Start; scripts/site.py ORDNER start dev startet so
  eine zweite Site. Lese-Ereignisse lösen keinen Neubau aus, und ein
  Build schreibt nichts unter die beobachteten Pfade.
  Das Kontakt-Modul liest Felder und Regeln aus dem Formularschema der
  Vorlage (je Feld Name, Art text, email oder textarea, Pflicht). Die
  CAPTCHA-Felder captcha_id und captcha_answer gehören dem Gerüst und
  stehen nicht im Schema; unbekannte Felder im POST fallen weg. Meldungen
  und Seitentitel des Moduls stehen je Sprache im Block messages, Betreff
  und Feldbeschriftungen der Mail an den Betreiber im Block mail der
  Kontakt-Datei der Vorlage. Ein fehlendes oder ungültiges
  Formularschema, ein fehlender Text für eine Sprache aus CONTENT_LANGS,
  ein fehlendes Mail-Label oder ein unbekannter Platzhalter im Betreff
  bricht build site in der Prüfung und den Start der App ab; die Meldung
  nennt Datei und Grund.
  Ein Modul-Eintrag wählt mit view die Darstellung: twig (Standard) oder
  html. Bei view html nennen form und sent je einen relativen Pfad auf
  .html unter var/cache/html mit Pflicht-Platzhalter {lang} (ohne {slug},
  ohne .., ohne Laufwerk oder Schema); ohne view html sind form und sent
  verboten. Nach den Buildern prüft build site je Sprache aus
  CONTENT_LANGS, dass beide Dateien vorliegen und die Markierungen aus V2
  stimmen; ein Verstoß bricht den Build ab, die Meldung nennt Datei und
  Feld bzw. Markierung. Fehlt ein Artefakt zur Laufzeit, antwortet die
  Kontaktseite mit 500.
  Der optionale Block views erklärt die Laufzeitseiten mit Markierungen
  (V2): lang_select (Sprachauswahl, ohne jeden Platzhalter) und error
  (Fehlerseite für 500 und 429, Pflicht-Platzhalter {lang}, ohne {slug}),
  optional error_all_langs (Fehlerseite ohne erkannte Sprache für 404
  und 500, ohne jeden Platzhalter). lang_select und error sind im Block
  Pflicht, weitere Schlüssel verboten; alle Pfade sind relativ unter var/cache/html, enden auf .html und haben kein ..,
  kein Laufwerk und kein Schema. Ist views erklärt, prüft build site nach
  den Buildern, dass die Sprachauswahl und je Sprache aus CONTENT_LANGS
  die Fehlerseite vorliegen und die Markierungen data-lang-select,
  data-error-title und data-error-message stimmen, mit error_all_langs
  auch dessen Datei mit data-error-lang je Sprache aus CONTENT_LANGS
  (fehlend, doppelt, unbekannt), je Block data-error-title und
  data-error-message, genau einem data-error-detail und html mit lang="mul";
  ein Verstoß bricht
  den Build ab, die Meldung nennt Datei und Markierung bzw. „fehlt“.
  Twig-Regel: Die Runtime baut Twig nur, wenn die Vorlagenwurzel
  templates/ hat, und hängt nur dann var/cache/templates als @generated
  an. Mit views kommen Sprachauswahl, 500 und 429 aus den Artefakten,
  auch wenn templates/ existiert; ohne views gilt der Twig-Weg.
  Startabbruch: Fehlt templates/ und braucht die Site Twig (views fehlt
  oder das Kontakt-Modul hat den Modus twig, ausdrücklich oder als
  Standard), bricht der Start der App (AppBuilder::build) mit einer
  Meldung ab, die Vorlagenwurzel und Grund nennt. Fehlt zur Laufzeit die
  Fehlerseite oder eine ihrer Markierungen, antwortet der ErrorHandler
  mit 500 und einer Minimalseite des Gerüsts (Titel aus der Texttabelle
  in der Sprache der Anfrage, diese Sprache im Attribut lang; V2) und
  protokolliert den Grund. Ohne erkannte Sprache gilt die Regel „keine
  erkannte Sprache, dann alle aus CONTENT_LANGS“: Kann die Seitenansicht
  die Seite ohne Sprache nicht darstellen (Vorlage ohne
  error-all-langs.html.twig, HTML-Modus ohne error_all_langs
  oder mit fehlerhafter Datei), zeigt die Minimalseite ohne
  Twig und Artefakt Titel und Meldung jeder Sprache (html mit lang="mul", je
  Sprache ein section mit lang, Detail wie in V2), mit dem Status der
  Seite (404 oder 500); fehlt die Sprachauswahl oder die Fehlerseite
  für 429, antwortet die Runtime über den ErrorHandler mit 500. Die
  Paketierung kopiert templates/ der Vorlage und var/cache/templates nur,
  wenn vorhanden.
- Stand: fehlt als vollständige Deklaration: Renderer-Liste, Seiten und
  Beobachtungspfade (watch) deklariert; Navigationspfade noch verstreut.
- Beleg:
  - Code: Renderer-Liste in `vorlagen/karriere/build/build-plan.yaml` mit Schema
    `src/resources/schemas/build-plan.schema.json`, geladen von
    `src/cli/php/Site/BuildPlan.php`; Befehle in
    `src/cli/php/Site/CommandBuilder.php`; Form und Reservierung der
    public-Ausgaben in `src/cli/php/Site/PublicOutput.php` und
    `src/cli/php/Site/BuildPlan.php`, Inhaltsbindungen (schemas) in
    `src/cli/php/Site/BuildPlan.php` und
    `src/cli/php/Site/CommandContentValidator.php`, Wege der Site-Definition und
    Überschneidung mit static.json und entries.json in
    `src/cli/php/Site/SiteBuildService.php` (Ziele aus
    `src/cli/php/Site/StaticAssetCopier.php` und
    `src/cli/php/Site/CssEntryTargets.php`). Pfade unter src/Http/ und die
    Schemas site, contact-form und contact-messages liegen im Paket
    blaumohn/gaksash-runtime. `src/Http/SiteDefinition.php` lädt
    `vorlagen/karriere/build/site.yaml` mit Seiten und modules und prüft
    sie gegen `src/resources/schemas/site.schema.json`;
    `src/Http/Routes.php` registriert daraus die Kontakt-Wege vor den
    Seiten.
    Formularschema `vorlagen/karriere/build/contact-form.yaml` mit Schema
    `src/resources/schemas/contact-form.schema.json`, geladen von
    `src/Http/Contact/ContactForm.php`; Blöcke messages und mail in
    `vorlagen/karriere/contact/contact.yaml` mit Schema
    `src/resources/schemas/contact-messages.schema.json`, geladen von
    `src/Http/Contact/ContactMessages.php`; beide liest Routes nur mit
    Kontakt-Eintrag. Im Build prüft sie
    `src/cli/php/Site/ContactModuleValidator.php`, angehängt in
    `src/cli/php/Site/SiteValidateService.php`. Die Darstellung wählt
    `src/Http/Routes.php` über SiteDefinition::moduleHtml:
    `src/Http/Contact/TwigContactView.php` oder
    `src/Http/Contact/HtmlContactView.php`; das Formular-HTML prüft im Build
    `src/cli/php/Site/ContactHtmlCheck.php`, aufgerufen in
    `src/cli/php/Site/SiteBuildService.php`. Den Block views liefert
    SiteDefinition::views; `src/Http/AppContext.php` baut Twig nur mit
    templates/, wählt daraus `src/Http/View/HtmlRuntimePageView.php` oder
    `src/Http/View/TwigRuntimePageView.php` und bricht den Start ohne
    beides ab; `src/Http/Routes.php` nutzt die Site-Definition aus dem
    AppContext und bricht ab, wenn der Kontakt im Modus twig ohne Twig
    erklärt ist. Die Laufzeitseiten prüft im Build
    `src/cli/php/Site/RuntimeViewsCheck.php`, aufgerufen in
    `src/cli/php/Site/SiteBuildService.php`.
    Die Auslieferung übernehmen `src/Http/Actions/PageAction.php` und
    `src/Http/Middleware/TokenViewMiddleware.php`.
    Beobachter in `src/cli/py/dev/dev.py` (setup_watchers) und
    `src/cli/py/dev/watchers/` für die gewählte Vorlagenwurzel, watch-Pfade
    aus `src/cli/php/Site/BuildPlan.php` über template watch in
    `src/cli/php/Command/TemplateCommand.php`; Paketierung der Site-Definition und, falls
    vorhanden, der Twig-Quellen in den App-Slot in `scripts/pipeline_lib.sh`.
  - Test: `tests/php/Feature/BuildPlanFeatureTest.php`,
    `tests/php/Feature/BuildPlanWatchFeatureTest.php`,
    `tests/php/Feature/CommandBuilderFeatureTest.php`,
    `vorlagen/karriere/tests/Feature/CommandContentFeatureTest.php`,
    `tests/php/Feature/SiteDefinitionFeatureTest.php`,
    `tests/php/Feature/PageDeliveryFeatureTest.php`,
    `tests/php/Feature/ContactRouteFeatureTest.php`,
    `tests/php/Contact/ContactFormTest.php`,
    `tests/php/Contact/ContactMessagesTest.php`,
    `tests/php/Feature/ContactFeatureTest.php`,
    `tests/php/Feature/ContactFormSchemaFeatureTest.php`,
    `tests/php/Feature/ContactBuildFeatureTest.php`,
    `tests/php/Contact/ContactHtmlMarkersTest.php`,
    `tests/php/Feature/ContactHtmlFeatureTest.php`,
    `tests/php/Feature/ContactHtmlBuildFeatureTest.php`,
    `tests/php/RuntimePageMarkersTest.php`,
    `tests/php/Feature/RuntimeHtmlFeatureTest.php`,
    `tests/php/Feature/RuntimeHtmlBuildFeatureTest.php`,
    `tests/py/test_template_boundary.py`,
    `tests/py/test_template_slot_apache.py`, `tests/py/test_dev_template_root.py`,
    `tests/py/test_site_wrapper.py`, `tests/py/test_verify_artifact.py`

### V5 Deploy

- Regelt: Der Deploy überträgt den gebauten Stand per SFTP in Slots auf das
  Ziel und schaltet um, ohne die Inhaltstypen zu kennen. Der vendor des
  Artefakts ist eine eigene Installation ohne Dev-Pakete aus
  composer.json und composer.lock des Projekts, path-Pakete als Kopie:
  Steht die CLI unter require-dev, erreicht sie den Host nicht.
- Stand: gebaut, inhaltsblind
- Beleg:
  - Code: `src/cli/py/deploy/`, `scripts/pipeline_lib.sh`
  - Test: `tests/consumer/ConsumerDeployBundleTest.php`,
    `tests/py/test_template_runtime_bundle.py`,
    `tests/py/test_deploy_machine.py`, `tests/py/test_sftp_deploy.py`,
    `tests/py/test_content_tree.py`, `tests/php/TaskDeployTest.php`

### V6 Aufgabenkanal

- Regelt: Die CLI legt Aufgaben per SFTP unter var/tasks auf dem Ziel ab und
  löst sie per HTTP aus; die Runtime führt sie über Handler aus und legt das
  Ergebnis unter var/tasks/results ab.
- Stand: gebaut; Token-Aufgaben token_add, token_list und
  token_revoke; publish übernimmt var/tmp/publish/html nach
  var/cache/html und var/tmp/publish/public nach public.
- Beleg:
  - Code: `src/Http/Task/`, `src/Http/Actions/TaskAction.php` (Paket
    blaumohn/gaksash-runtime),
    `src/cli/py/task/dispatch.py`
  - Test: `tests/py/test_task_dispatch.py`,
    `tests/php/Task/PublishTaskHandlerTest.php`,
    `tests/php/Task/TokenTaskHandlerTest.php`

## Ablauf je Vorlage

Jede Vorlage durchläuft denselben Ablauf: Einrichten, Bauen, lokale
Vorschau, Tests, CI und Deploy. Die Karriere-Site ist die Instanz des
Repos; ihre Befehle laufen direkt über bin/cli mit den Werten der
Pipeline (TEMPLATE_PATH ist dort vorlagen/karriere) und aus
.local/<pipeline>.yaml. Eine Demo-Site im selben Repo wählt eine zweite
Vorlage über versionierte Site-Werte (Stufe 2): Der Ordner
`vorlagen/handwerk/demo-site/` enthält je Pipeline eine Datei
<PIPELINE>.yaml mit TEMPLATE_PATH, SITE_NAME, CONTENT_PATH und
CONTENT_LANGS (`vorlagen/handwerk/demo-site/dev.yaml`,
`vorlagen/handwerk/demo-site/preview.yaml`). `scripts/site.py` reicht
diese Werte als --overrides an bin/cli weiter; Exit-Code und Ausgaben
stammen von bin/cli. Die Aufrufe von scripts/site.py unten laufen aus
der Repo-Wurzel mit .venv/bin/python davor (PyYAML), also nach dem
Einrichten der Karriere-Site. Getrennte Repos je Site (Stufe 3) sind nur
ein Ausblick.

### Einrichten

- Karriere: php bin/cli setup dev
- Demo-Site: scripts/site.py vorlagen/handwerk/demo-site setup dev
- Das Einrichten legt .venv an, installiert die Abhängigkeiten des
  Gerüsts und, wenn die Vorlage eine package.json hat, ihre
  Node-Abhängigkeiten mit npm ci in der Vorlagenwurzel (bei der
  Handwerk-Vorlage nach vorlagen/handwerk/node_modules). Fehlt dann
  package-lock.json, bricht das Einrichten mit einer Meldung ab, die
  die Datei nennt.
- Beleg: `src/cli/php/Command/SetupCommand.php`,
  `src/cli/php/Setup/TemplateNodeDependencies.php`; Test:
  `tests/php/Setup/TemplateNodeDependenciesTest.php`,
  `tests/php/Feature/SetupTemplateNodeFeatureTest.php`

### Bauen

- Karriere: php bin/cli build dev
- Demo-Site: scripts/site.py vorlagen/handwerk/demo-site build dev
- Der Build liest den Build-Plan der gewählten Vorlage, prüft die
  Inhaltsbindungen, führt die Builder aus und kopiert die erklärten
  Dateien nach public/ (V2, V4).
- Beleg: `src/cli/php/Site/SiteBuildService.php`,
  `src/cli/php/Site/BuildPlan.php`,
  `src/cli/php/Site/CommandBuilder.php`; Test:
  `tests/php/Feature/BuildPlanFeatureTest.php`,
  `tests/py/test_site_wrapper.py`, `vorlagen/handwerk/tests/test_handwerk_demo.py`

### Lokale Vorschau

- Karriere: php bin/cli start dev
- Demo-Site: scripts/site.py vorlagen/handwerk/demo-site start dev,
  weitere Argumente wie --port 8090 gehen unverändert mit
- Der Dev-Server beobachtet den Ordner CONTENT_PATH rekursiv,
  templates/ der Vorlage (*.twig), falls vorhanden (Karriere), die
  CSS-Eingänge aus build/assets/css/entries.json und die Pfade aus
  watch im Build-Plan (php bin/cli template dev watch; Handwerk: src/,
  build/, build.mjs und astro.config.mjs). Jede Änderung baut neu; die
  Site-Werte der Demo-Site gelten auch für die Neubauten. Einzelheiten
  stehen in V4.
- Beleg: `src/cli/php/Command/StartCommand.php`,
  `src/cli/py/dev/dev.py`, `src/cli/py/dev/watchers/`,
  `src/cli/php/Command/TemplateCommand.php`; Test:
  `tests/py/test_dev_template_root.py`,
  `tests/py/test_dev_file_watcher.py`,
  `tests/php/Feature/BuildPlanWatchFeatureTest.php`

### Tests

- Karriere: composer test (PHPUnit und pytest)
- Demo-Site: dieselbe Suite composer test; sie prüft Gerüst und beide
  Vorlagen, ein eigener Testbefehl je Site entfällt.
- Die Tests der Handwerk-Vorlage mit echtem Build
  (`vorlagen/handwerk/tests/Feature/HandwerkRuntimeFeatureTest.php`,
  `vorlagen/handwerk/tests/test_handwerk_demo.py`) brauchen
  vorlagen/handwerk/node_modules aus dem Einrichten der Demo-Site.
  Fehlt der Ordner, werden sie lokal mit Grund übersprungen; mit
  CI_REQUIRE_TEMPLATE_DEPS=1, das der Dev-Lauf der CI setzt, schlagen
  sie stattdessen fehl.
- Beleg: `src/Testing/TemplateDeps.php`,
  `tests/py/template_deps.py`; Test: `tests/php/TemplateDepsTest.php`,
  `tests/py/test_template_deps.py`

### CI

- Karriere: php bin/cli ci dev bzw. php bin/cli ci preview; der Runner
  `src/cli/py/ci/runner.py` startet `bin/ci` im Container.
- Demo-Site: derselbe Lauf php bin/cli ci dev bzw. php bin/cli ci
  preview; die Demo-Site läuft mit, weil die Liste
  `pipeline-config/demo-sites.txt` ihren Site-Ordner
  vorlagen/handwerk/demo-site nennt. Eine neue Demo-Site wird nur dort
  eingetragen.
- Der Dev-Lauf richtet die Instanz und jede Demo-Site der Liste ein,
  baut die Instanz, prüft die Grenze öffentlich/intern der Laufzeit
  (composer lint:grenze), führt composer test und danach den
  Verbraucher-Test (composer test:consumer, ohne Netz) aus und prüft
  die Instanz mit HTTP-Smoke und Link-Prüfung; danach baut und prüft
  er jede Demo-Site ebenso über scripts/site.py. Smoke- und
  Link-Prüfung nehmen ihre Wege aus der Site-Definition der gebauten
  Site (build/site.yaml der Vorlage aus TEMPLATE_PATH in
  var/config/config.json): Seiten ohne Platzhalter und den Weg des
  Kontakt-Moduls.
- Der Preview-Lauf führt zusätzlich zu den Testfällen der Instanz je
  Listeneintrag einen Testfall test-site mit CI_SITE=<Eintrag> aus: Er
  baut das Artefakt, prüft es mit Smoke- und Link-Prüfung, deployt auf
  das Testziel der CI und prüft den Kontakt.
- Beleg: `scripts/pipeline_lib.sh`, `scripts/web_checks.sh`,
  `scripts/site-paths.py`, `tests/ci/smoke.spec.js`; Test:
  `tests/py/test_ci_demo_sites.py`, `tests/py/test_ci_runner.py`,
  `tests/py/test_web_checks.py`, `tests/py/test_contact_smoke.py`

### Deploy

- Karriere: `bin/cd` aus `.github/workflows/deploy.yml` beim Push auf
  preview oder prod; es baut das Artefakt, prüft es und deployt atomar
  per SFTP in Slots (V5).
- Demo-Site: kein Befehl, im selben Repo hat sie kein eigenes
  Deploy-Ziel; deployt wird sie nur im Testfall test-site des
  Preview-Laufs (php bin/cli ci preview) auf das Testziel der CI.
- Beleg: `bin/cd`, `.github/workflows/deploy.yml`,
  `src/cli/py/deploy/`; Test: `tests/py/test_deploy_machine.py`,
  `tests/py/test_sftp_deploy.py`

### Neue Vorlage

Damit der Ablauf für eine neue Vorlage greift, erklärt sie unter ihrer
Wurzel die gemeinsamen Teile aus Schichten/Vorlage:
build/build-plan.yaml (mit watch für die Quellen, die der Dev-Server
beobachten soll), build/site.yaml, build/assets/css/entries.json,
build/assets/static.json, bei Kontakt build/contact-form.yaml mit
contact/contact.yaml, ihre Schemas und Demo-Inhalt sowie bei
Node-Abhängigkeiten package.json mit package-lock.json. Für eine
Demo-Site kommen ein Site-Ordner mit <PIPELINE>.yaml je Pipeline (dev,
für die CI auch preview) und ein Eintrag in `pipeline-config/demo-sites.txt`
hinzu. Eine neue Vorlage ändert keine Datei des Gerüsts;
`tests/py/test_template_boundary.py` prüft, dass das Gerüst keine
konkrete Vorlage nennt.

## Offen

- V4: fest verdrahtete Navigationspfade in
  `vorlagen/karriere/php/Site/SiteHeaderRenderer.php` (`$routes`).
- V6: Aufgabennamen und Handler tragen Lebenslauf-Namen statt
  inhaltsneutraler Namen.
