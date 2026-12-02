# Herkunft der Handwerk-Vorlage

Diese Vorlage ist aus der Astro-Vorlage ScrewFast abgeleitet.

- Repo: https://github.com/mearashadowfax/ScrewFast
- Commit: b17aca41b1d2b3aa51647fbf56301efb51345b16
- Übernommen am: 2. Dezember 2026
- Lizenz: MIT, Lizenztext unverändert in `LICENSE`

## Übernommene Pfade

Unverändert übernommen:

- `LICENSE`
- `src/assets/scripts/lenisSmoothScroll.js`
- `src/assets/styles/lenis.css`
- `src/components/ThemeIcon.astro`
- `src/components/ui/buttons/NavbarToggle.astro`
- `src/components/ui/icons/Icon.astro`
- `src/components/ui/links/NavLink.astro`

Gekürzt oder angepasst übernommen:

- `src/assets/styles/global.css`: ohne die Plugins
  `@tailwindcss/forms` und `@tailwindcss/typography`.
- `src/components/ui/icons/icons.ts`: nur die Zeichen `menu`, `close`,
  `moon` und `sun`.
- `src/components/sections/navbar&footer/Navbar.astro`: Anzeigename aus
  `BUILD_SITE_NAME` statt Logo, Links auf Startseite, Leistungsseite,
  Werkstückseite und Kontakt unter `BUILD_BASE_PATH`; ohne Anmeldung,
  Sprachauswahl und Mega-Menü.
- `src/components/sections/navbar&footer/FooterSection.astro`:
  Öffnungszeiten aus `oeffnungszeiten.yaml`, Anzeigename und
  Copyright-Zeile; ohne Linklisten, Newsletter-Formular, Social-Links und
  Autorenhinweis.
- `src/components/sections/pricing/PricingSection.astro` als
  `src/components/sections/services/ServicesSection.astro`: Karten mit
  Name, Beschreibung und Preis je Leistung aus `leistungen.yaml`; ohne
  Abrechnungszeitraum, Merkmalliste, Kaufknöpfe und dritte Option.
- `src/components/sections/features/FeaturesGeneral.astro` mit
  `src/components/ui/blocks/IconBlock.astro` als
  `src/components/sections/services/HighlightsSection.astro`: Auswahl der
  hervorgehobenen Leistungen mit Preis und Link auf die Leistungsseite;
  ohne Bild und Zeichen.
- Kartenraster aus `src/components/sections/pricing/PricingSection.astro`
  als `src/components/sections/work/WorkSection.astro`: je Werkstück
  Bild, Titel, Beschreibung und Link auf die Leistung aus
  `werkstuecke/*.yaml`.
- `src/components/sections/landing/HeroSection.astro`: Titel und Text als
  reiner Text; ohne Bild, Bewertungsblock und Schaltflächen.
- `src/components/Meta.astro`: Titel, Beschreibung und Open-Graph-Grundwerte;
  ohne Favicons, Manifest, Sitemap, JSON-LD und Vorschaubild.
- `src/layouts/MainLayout.astro`: Sprache und Beschriftungen aus
  `Astro.locals`, Titel aus `BUILD_SITE_NAME`.
- `src/middleware.ts`, `src/env.d.ts`, `src/copy/`: Sprache aus dem
  Seitenparameter `lang` (Seiten ohne `lang` wie die Sprachauswahl
  bekommen keine), Beschriftungen für `de` und `en` statt `en` und `fr`.
- `astro.config.mjs`, `tsconfig.json`, `package.json`: siehe unten.

Neu in dieser Vorlage: `build.mjs`, `src/pages/[lang]/index.astro`,
`src/pages/[lang]/leistungen.astro`, `src/pages/[lang]/werkstuecke.astro`,
das Kontaktformular `src/pages/[lang]/kontakt/index.astro` mit der
Bestätigung `src/pages/[lang]/kontakt/gesendet.astro`, die Fehlerseite
`src/pages/[lang]/fehler.astro`, die 404-Seite
`src/pages/[lang]/nicht-gefunden.astro` und die Sprachauswahl
`src/pages/sprachauswahl.astro` (eigene Seiten mit den Tailwind-Klassen
der Vorlage, nicht die Kontakt- und 404-Seite von ScrewFast),
`src/lib/format.ts`, `build/`, `contact/`, `fixtures/`, `demo-site/`,
`.gitignore`, `package-lock.json` und diese Datei.

## Art der Änderungen

- Entfallen: Starlight und `src/content/docs`, Blog, Produkte, Insights,
  `fr`-Seiten, Authentifizierung, Mega-Menü, Kontakt- und 404-Seite,
  sitemap, mdx, `astro check`, `process-html.mjs`, `vercel.json`,
  `pnpm-lock.yaml`, `pnpm-workspace.yaml`, das Feld `packageManager`,
  `AI_GUIDE.md`, `CONTEXT.md`, `CODE_OF_CONDUCT.md`, die Unsplash-Domains
  und alle Fotos und Logos von ScrewFast.
- Paketverwaltung npm statt pnpm: `package-lock.json` (lockfileVersion 3)
  mit `npm install` in der Vorlagenwurzel erzeugt; installiert wird mit
  `npm ci` (`bin/cli setup`).
- Abhängigkeiten aus ScrewFast mit deren Versionsangaben, gekürzt auf
  `astro`, `@tailwindcss/vite`, `tailwindcss`, `preline` und `lenis`
  (aufgelöst auf die Versionen der pnpm-Lockdatei am Commit). Neu ist
  `yaml` für das Lesen des Inhalts in `build.mjs`; das Paket liegt bereits
  als Abhängigkeit von Astro im Baum.
- Keine Bildoptimierung im Build: `passthroughImageService`, `sharp` und
  `sharp-ico` entfallen als Abhängigkeiten (`sharp` bleibt nur als
  optionale Abhängigkeit von Astro in der Lockdatei und wird nicht
  genutzt).
- Seiten entstehen über `build.mjs` (Astro-Programm-API) statt
  `astro build`; Texte der Startseite kommen aus `start.yaml`,
  Leistungen und Preise aus `leistungen.yaml`, Öffnungszeiten aus
  `oeffnungszeiten.yaml` unter `BUILD_CONTENT_PATH`, geprüft gegen die
  Schemas unter `build/schemas/`. Preise stehen als Cent-Betrag (EUR) im
  Inhalt und werden je Sprache formatiert. Werkstücke stehen je Datei
  unter `werkstuecke/`; `build.mjs` kopiert ihre Bilder aus
  `werkstuecke/bilder/` byte-gleich nach
  `BUILD_PUBLIC_DIR/media/werkstuecke/` (public-Ausgabe `media/`), ohne
  Bildbearbeitung.

## Demo-Bilder

Die Bilder der Demo-Werkstücke unter `fixtures/werkstuecke/bilder/`
(`halbschuh-absatz.svg`, `sneaker-sohle.svg`,
`stiefel-reissverschluss.svg`) sind für diese Vorlage selbst erzeugte
SVG-Zeichnungen: je ein Schuh vor und nach der Reparatur. Sie zeigen
keinen echten Betrieb, enthalten keine Fotos und nichts aus ScrewFast.

- Lizenz: CC0 1.0 (Public Domain Dedication),
  https://creativecommons.org/publicdomain/zero/1.0/
