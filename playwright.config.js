import net from 'node:net';
import process from 'node:process';

import { defineConfig, devices } from '@playwright/test';

import { A11yQa } from './tests/ci/a11y.mjs';

const DEV_PORT_ENV = 'PLAYWRIGHT_DEV_PORT';

function freePort() {
  return new Promise((resolve, reject) => {
    const server = net.createServer();
    server.once('error', reject);
    server.listen(0, '127.0.0.1', () => {
      const { port } = server.address();
      server.close(() => resolve(port));
    });
  });
}

// Playwright lädt die Konfiguration auch in den Worker-Prozessen. Der
// einmal gewählte Port liegt deshalb in der Umgebung, damit Hauptprozess
// und Worker dieselbe baseURL nutzen.
async function devPort() {
  if (!process.env[DEV_PORT_ENV]) {
    process.env[DEV_PORT_ENV] = String(await freePort());
  }
  return process.env[DEV_PORT_ENV];
}

const externalBaseURL = process.env.PLAYWRIGHT_BASE_URL;
const port = externalBaseURL ? null : await devPort();
const baseURL = externalBaseURL ?? `http://127.0.0.1:${port}`;
if (!externalBaseURL) {
  console.warn(`[playwright.config] baseURL: ${baseURL} (eigener Dev-Server — PLAYWRIGHT_BASE_URL nicht gesetzt)`);
}
const webServer = externalBaseURL
  ? undefined
  : {
      command: `node tests/ci/a11y.web-server.mjs --port ${port}`,
      url: baseURL,
      reuseExistingServer: false,
      timeout: 10_000
    };

export default defineConfig({
  testDir: '.',
  timeout: 30_000,
  expect: {
    timeout: 5_000
  },
  use: {
    baseURL,
    trace: 'on-first-retry',
    launchOptions: A11yQa.launchOptions()
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] }
    }
  ],
  webServer
});
