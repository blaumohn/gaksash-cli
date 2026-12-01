// CSS-Einstiege der gewählten Vorlage (build/assets/css/entries.json).
// Aufruf: node scripts/template-css.mjs build|lint
// Vorlagenwurzel: `php bin/cli template dev root [WERT]` mit den Regeln von
// App\Http\TemplateRoot. Ist die Umgebungsvariable TEMPLATE_PATH gesetzt
// (auch leer), wird ihr Wert als WERT geprüft, sonst gilt die
// Pipeline-Konfiguration.
import { spawnSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import process from 'node:process';

const ENTRIES_FILE = path.join('build', 'assets', 'css', 'entries.json');

class TemplateRootError extends Error {}

function templateRoot() {
  const args = ['bin/cli', 'template', 'dev', 'root'];
  if (process.env.TEMPLATE_PATH !== undefined) {
    args.push(process.env.TEMPLATE_PATH);
  }
  const result = spawnSync('php', args, { encoding: 'utf8' });
  if (result.error) {
    throw result.error;
  }
  if (result.status !== 0) {
    throw new TemplateRootError(result.stderr);
  }
  const lines = result.stdout.split('\n').filter((line) => line.trim() !== '');
  if (lines.length !== 1) {
    throw new Error(`template root: unerwartete Ausgabe: ${result.stdout}`);
  }
  return lines[0].trim();
}

function readEntries(templateRoot) {
  const file = path.join(templateRoot, ENTRIES_FILE);
  if (!existsSync(file)) {
    throw new Error(`TEMPLATE_PATH: CSS-Eingangsliste fehlt: ${file}`);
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
  return path.join('node_modules', '.bin', name);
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
    const status = run(bin('postcss'), [entry.input, '-o', entry.output]);
    if (status !== 0) {
      return status;
    }
  }
  return 0;
}

function lint(templateRoot) {
  const glob = path.join(templateRoot, 'build', 'assets', 'css', '**', '*.css');
  return run(bin('stylelint'), [glob]);
}

const tasks = { build, lint };
const task = tasks[process.argv[2]];
if (!task) {
  console.error('Aufruf: node scripts/template-css.mjs build|lint');
  process.exit(2);
}
try {
  process.exit(task(templateRoot()));
} catch (error) {
  if (error instanceof TemplateRootError) {
    process.stderr.write(error.message);
  } else {
    console.error(error.message);
  }
  process.exit(1);
}
