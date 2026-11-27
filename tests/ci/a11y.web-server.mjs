// PHP-Server für Playwright ohne PLAYWRIGHT_BASE_URL.
// Aufruf: node tests/ci/a11y.web-server.mjs [--port N]
// Ohne --port wird ein freier Port gewählt. Die Adresse steht auf stdout.
import net from 'node:net';
import process from 'node:process';
import { $, fs } from 'zx';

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

if (!fs.existsSync('var/config/config.json')) {
  process.stderr.write(`${missingBuildMessage}\n`);
  process.exit(1);
}

const port = portArgument(process.argv.slice(2)) ?? (await freePort());
process.stdout.write(`http://${HOST}:${port}/\n`);
await $`php -S ${`${HOST}:${port}`} -t public scripts/php-dev-server-router.php`;
