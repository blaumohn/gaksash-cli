// CSS-Einstiege einer Vorlage (build/assets/css/entries.json).
// Aufruf: node scripts/template-css.mjs build|lint WURZEL
// WURZEL ist die kanonische Vorlagenwurzel, die der aufrufende
// PHP-Befehl (bin/cli build <PIPELINE> css, bin/cli template
// <PIPELINE> lint-css) mit Gaksash\Runtime\TemplateRoot aus
// TEMPLATE_PATH der Pipeline aufgelöst hat.
// Das Skript löst selbst keine Konfiguration auf und startet kein PHP.
// Werkzeuge (postcss, stylelint) und ihre Konfiguration kommen aus der
// Paketwurzel (Ordner über scripts/); Eingaben liegen in der Vorlage,
// Ausgaben gelten relativ zum Arbeitsordner (Projektwurzel).
import { spawnSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const USAGE = 'Aufruf: node scripts/template-css.mjs build|lint WURZEL';
const CSS_DIR = path.join('build', 'assets', 'css');
const ENTRIES_FILE = path.join(CSS_DIR, 'entries.json');
const PACKAGE_ROOT = path.dirname(
  path.dirname(fileURLToPath(import.meta.url))
);

function readEntries(templateRoot) {
  const file = path.join(templateRoot, ENTRIES_FILE);
  if (!existsSync(file)) {
    throw new Error(`CSS-Eingangsliste fehlt: ${file}`);
  }
  const data = JSON.parse(readFileSync(file, 'utf8'));
  if (!Array.isArray(data.entries)) {
    throw new Error(`CSS-Eingangsliste ohne entries: ${file}`);
  }
  return data.entries.map((entry) => ({
    input: path.join(templateRoot, entry.input),
    output: entry.output,
  }));
}

function bin(name) {
  return path.join(PACKAGE_ROOT, 'node_modules', '.bin', name);
}

function run(command, args) {
  const result = spawnSync(command, args, { stdio: 'inherit' });
  if (result.error) {
    throw result.error;
  }
  return result.status ?? 1;
}

function build(templateRoot) {
  for (const entry of readEntries(templateRoot)) {
    const status = run(
      bin('postcss'),
      [entry.input, '-o', entry.output, '--config', PACKAGE_ROOT]
    );
    if (status !== 0) {
      return status;
    }
  }
  return 0;
}

function lint(templateRoot) {
  const glob = path.join(templateRoot, CSS_DIR, '**', '*.css');
  const config = path.join(PACKAGE_ROOT, 'stylelint.config.cjs');
  return run(bin('stylelint'), [glob, '--config', config]);
}

const tasks = { build, lint };
const args = process.argv.slice(2);
const name = args[0] ?? '';
const task = Object.hasOwn(tasks, name) ? tasks[name] : undefined;
if (!task || args.length !== 2 || args[1] === '') {
  console.error(USAGE);
  process.exit(2);
}
try {
  process.exit(task(args[1]));
} catch (error) {
  console.error(error.message);
  process.exit(1);
}
