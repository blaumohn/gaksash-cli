// CSS-Einstiege der gewählten Vorlage (build/assets/css/entries.json).
// Aufruf: node scripts/template-css.mjs build|lint
// Vorlagenwahl: Umgebungsvariable TEMPLATE_PATH (von Pipeline-Kommandos
// weitergegeben), sonst `php bin/cli config dev get TEMPLATE_PATH --phase build`.
import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';

const ENTRIES_FILE = path.join('build', 'assets', 'css', 'entries.json');

function templatePath() {
  const fromEnv = (process.env.TEMPLATE_PATH ?? '').trim();
  if (fromEnv !== '') {
    return fromEnv;
  }
  const out = execFileSync(
    'php',
    ['bin/cli', 'config', 'dev', 'get', 'TEMPLATE_PATH', '--phase', 'build'],
    { encoding: 'utf8' },
  );
  const value = out.trim().split('\n').pop()?.trim() ?? '';
  if (value === '') {
    throw new Error('TEMPLATE_PATH: kein Wert aus der Pipeline-Konfiguration');
  }
  return value;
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
  process.exit(task(templatePath()));
} catch (error) {
  console.error(error.message);
  process.exit(1);
}
