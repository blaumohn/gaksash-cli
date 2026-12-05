// PHP-Server für Playwright ohne PLAYWRIGHT_BASE_URL.
// Aufruf: node tests/ci/a11y.web-server.mjs [--port N]
// Ohne --port wird ein freier Port gewählt. Die Adresse steht auf stdout.
// public und var/config liegen in APP_PROJECT_ROOT, ohne Wert in der
// Paketwurzel; der Router kommt aus der Paketwurzel.
import net from 'node:net';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';
import { $, fs } from 'zx';

const PACKAGE_ROOT = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  '..',
  '..'
);
const PROJECT_ROOT = process.env.APP_PROJECT_ROOT || PACKAGE_ROOT;
const ROUTER = path.join(
  PACKAGE_ROOT,
  'scripts',
  'php-dev-server-router.php'
);
const CONFIG = path.join(PROJECT_ROOT, 'var', 'config', 'config.json');

const HOST = '127.0.0.1';
const missingBuildMessage =
  'A11y-QA braucht einen Build: zuerst cli build dev ausführen.';

function portArgument(argv) {
  const index = argv.indexOf('--port');
  if (index === -1) {
    return null;
  }
  const raw = argv[index + 1] ?? '';
  const port = Number(raw);
  if (!/^\d+$/.test(raw) || port < 1 || port > 65535) {
    process.stderr.write(`--port: ungültiger Port '${raw}'\n`);
    process.exit(2);
  }
  return port;
}

function freePort() {
  return new Promise((resolve, reject) => {
    const server = net.createServer();
    server.once('error', reject);
    server.listen(0, HOST, () => {
      const { port } = server.address();
      server.close(() => resolve(port));
    });
  });
}

if (!fs.existsSync(CONFIG)) {
  process.stderr.write(`${missingBuildMessage}\n`);
  process.exit(1);
}

const port = portArgument(process.argv.slice(2)) ?? (await freePort());
process.stdout.write(`http://${HOST}:${port}/\n`);
const address = `${HOST}:${port}`;
await $({ cwd: PROJECT_ROOT })`php -S ${address} -t public ${ROUTER}`;
