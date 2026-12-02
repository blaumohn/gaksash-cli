// Build der Handwerk-Vorlage für den command-Eintrag im Build-Plan.
//
// Aufruf durch das Gerüst (cwd = App-Root): node vorlagen/handwerk/build.mjs
// Liest nur BUILD_CONTENT_PATH, BUILD_LANGS, BUILD_BASE_PATH, BUILD_OUT_DIR,
// BUILD_PUBLIC_DIR und BUILD_SITE_NAME. Liest start.yaml, leistungen.yaml
// und oeffnungszeiten.yaml unter BUILD_CONTENT_PATH (Schemas prüft das
// Gerüst vorher; hier: Text je Sprache, jeder tag höchstens einmal). Baut
// mit Astro (Programm-API, base = BUILD_BASE_PATH) je Sprache
// BUILD_OUT_DIR/home/<lang>/index.html und
// BUILD_OUT_DIR/leistungen/<lang>/index.html und legt die Assets unter
// BUILD_PUBLIC_DIR/_astro/ ab. Astro schreibt Ausgabe und Cache in einen
// temporären Ordner unter var/ des App-Roots.
// Fehler: Exit-Code 1 und Meldung auf stderr.

import { existsSync } from 'node:fs';
import {
  cp,
  mkdir,
  mkdtemp,
  readFile,
  rm,
  symlink,
} from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from 'yaml';

const ROOT = dirname(fileURLToPath(import.meta.url));
const VIRTUAL_ID = 'virtual:handwerk/site';
const ASSETS = '_astro';
const START_FILE = 'start.yaml';
const LEISTUNGEN_FILE = 'leistungen.yaml';
const OEFFNUNGSZEITEN_FILE = 'oeffnungszeiten.yaml';
/** Seiten der Vorlage: Ordner unter Astros dist/<lang>/ → Ordner in BUILD_OUT_DIR. */
const PAGES = [
  ['', 'home'],
  ['leistungen', 'leistungen'],
];

class BuildError extends Error {}

function env(name) {
  const value = process.env[name];
  if (value === undefined || value.trim() === '') {
    throw new BuildError(`Umgebungsvariable ${name} fehlt oder ist leer`);
  }
  return value;
}

function parseLangs(raw) {
  const langs = [];
  for (const part of raw.split(',')) {
    const lang = part.trim().toLowerCase();
    if (lang !== '' && !langs.includes(lang)) {
      langs.push(lang);
    }
  }
  if (langs.length === 0) {
    throw new BuildError('BUILD_LANGS enthält keine Sprache');
  }
  return langs;
}

async function readContent(contentPath, name) {
  const file = join(contentPath, name);
  let text;
  try {
    text = await readFile(file, 'utf8');
  } catch (error) {
    throw new BuildError(`${file}: nicht lesbar (${error.message})`);
  }
  let data;
  try {
    data = parse(text);
  } catch (error) {
    throw new BuildError(`${file}: kein gültiges YAML (${error.message})`);
  }
  if (data === null || typeof data !== 'object' || Array.isArray(data)) {
    throw new BuildError(`${file}: kein Mapping auf oberster Ebene`);
  }
  return { file, data };
}

/**
 * Jeder übersetzbare Text braucht einen Text je Sprache aus BUILD_LANGS.
 * fields: Liste aus [Feldname für die Meldung, Zuordnung Sprache → Text].
 */
function checkTexts(file, fields, langs) {
  for (const [name, texts] of fields) {
    if (texts === null || typeof texts !== 'object') {
      throw new BuildError(`${file}: Feld ${name} fehlt`);
    }
    for (const lang of langs) {
      const value = texts[lang];
      if (typeof value !== 'string' || value.trim() === '') {
        throw new BuildError(
          `${file}: Feld ${name}: kein Text für Sprache ${lang}`
        );
      }
    }
  }
}

function listOf({ file, data }, key) {
  const list = data[key];
  if (!Array.isArray(list)) {
    throw new BuildError(`${file}: Feld ${key} ist keine Liste`);
  }
  return list;
}

function checkStart(start, langs) {
  const hero = start.data.hero ?? {};
  checkTexts(
    start.file,
    [
      ['hero.titel', hero.titel],
      ['hero.text', hero.text],
    ],
    langs
  );
}

function checkLeistungen(leistungen, langs) {
  const fields = listOf(leistungen, 'leistungen').flatMap((item, index) => {
    const name = `leistungen[${item?.id ?? index}]`;
    return [
      [`${name}.titel`, item?.titel],
      [`${name}.text`, item?.text],
    ];
  });
  checkTexts(leistungen.file, fields, langs);
}

/** Jeder tag höchstens einmal; ein Hinweis braucht jede Sprache. */
function checkOeffnungszeiten(oeffnungszeiten, langs) {
  const seen = new Set();
  for (const item of listOf(oeffnungszeiten, 'tage')) {
    const tag = item?.tag;
    if (seen.has(tag)) {
      throw new BuildError(
        `${oeffnungszeiten.file}: tag ${tag} kommt mehrfach vor`
      );
    }
    seen.add(tag);
  }
  if (oeffnungszeiten.data.hinweis !== undefined) {
    checkTexts(
      oeffnungszeiten.file,
      [['hinweis', oeffnungszeiten.data.hinweis]],
      langs
    );
  }
}

function checkCopy(langs) {
  for (const lang of langs) {
    if (!existsSync(join(ROOT, 'src', 'copy', `${lang}.ts`))) {
      throw new BuildError(
        `Vorlage ohne Beschriftungen für Sprache ${lang} (src/copy/${lang}.ts)`
      );
    }
  }
}

/** Vite-Plugin: stellt Name, Sprachen und Inhalt als Modul bereit. */
function sitePlugin(site) {
  const resolved = `\0${VIRTUAL_ID}`;
  return {
    name: 'handwerk-site',
    resolveId(id) {
      return id === VIRTUAL_ID ? resolved : undefined;
    },
    load(id) {
      return id === resolved
        ? `export default ${JSON.stringify(site)};`
        : undefined;
    },
  };
}

async function main() {
  const contentPath = env('BUILD_CONTENT_PATH');
  const langs = parseLangs(env('BUILD_LANGS'));
  const basePath = env('BUILD_BASE_PATH');
  const outDir = env('BUILD_OUT_DIR');
  const publicDir = env('BUILD_PUBLIC_DIR');
  const siteName = env('BUILD_SITE_NAME');

  const start = await readContent(contentPath, START_FILE);
  const leistungen = await readContent(contentPath, LEISTUNGEN_FILE);
  const oeffnungszeiten = await readContent(contentPath, OEFFNUNGSZEITEN_FILE);
  checkStart(start, langs);
  checkLeistungen(leistungen, langs);
  checkOeffnungszeiten(oeffnungszeiten, langs);
  checkCopy(langs);
  const site = {
    name: siteName,
    langs,
    start: start.data,
    leistungen: leistungen.data.leistungen,
    oeffnungszeiten: oeffnungszeiten.data,
  };

  // Astro verschiebt Dateien aus einem Ordner unter dem Arbeitsordner in
  // outDir (rename, gleiches Dateisystem) und legt ihn unter <cwd>/.astro
  // an, wenn outDir nicht unter dem Arbeitsordner liegt. Arbeitsordner und
  // outDir liegen daher in einem temporären Ordner neben BUILD_PUBLIC_DIR
  // (var/cache des App-Roots), der danach entfernt wird.
  const workBase = dirname(publicDir);
  await mkdir(workBase, { recursive: true });
  const work = await mkdtemp(join(workBase, 'handwerk-astro-'));
  const dist = join(work, 'dist');
  try {
    // Das Prerender-Bundle in outDir importiert Pakete der Vorlage; Node
    // findet sie über node_modules im Elternordner.
    await symlink(join(ROOT, 'node_modules'), join(work, 'node_modules'), 'dir');
    process.chdir(work);
    process.env.ASTRO_TELEMETRY_DISABLED = '1';
    const { build } = await import('astro');
    await build({
      root: ROOT,
      base: basePath,
      outDir: dist,
      cacheDir: join(work, 'cache'),
      logLevel: 'warn',
      vite: {
        plugins: [sitePlugin(site)],
      },
    });

    for (const [source, folder] of PAGES) {
      for (const lang of langs) {
        const rel = join(lang, source, 'index.html');
        const page = join(dist, rel);
        if (!existsSync(page)) {
          throw new BuildError(`Astro hat ${rel} nicht erzeugt`);
        }
        const target = join(outDir, folder, lang, 'index.html');
        await mkdir(dirname(target), { recursive: true });
        await cp(page, target);
      }
    }
    const assets = join(dist, ASSETS);
    if (!existsSync(assets)) {
      throw new BuildError(`Astro hat keine Assets unter ${ASSETS}/ erzeugt`);
    }
    await cp(assets, join(publicDir, ASSETS), { recursive: true });
  } finally {
    await rm(work, { recursive: true, force: true });
  }
}

try {
  await main();
  process.exit(0);
} catch (error) {
  const message =
    error instanceof BuildError
      ? error.message
      : `Astro-Build fehlgeschlagen: ${error?.stack ?? error}`;
  process.stderr.write(`build.mjs: ${message}\n`);
  process.exit(1);
}
