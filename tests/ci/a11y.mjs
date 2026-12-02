import { constants, accessSync } from 'node:fs';
import process from 'node:process';
import { $, which } from 'zx';

export class A11yQa {
  static langs() {
    const raw = process.env.CONTENT_LANGS;
    if (!raw) {
      throw new Error('CONTENT_LANGS muss explizit gesetzt sein');
    }
    return raw.split(',').map(l => l.trim()).filter(Boolean);
  }

  // Wege der gebauten Site: JSON aus scripts/site-paths.py in SMOKE_SITE
  // ({"pages": [...], "contact": WEG oder null}).
  static site() {
    const raw = process.env.SMOKE_SITE;
    if (!raw) {
      throw new Error('SMOKE_SITE muss explizit gesetzt sein');
    }
    const site = JSON.parse(raw);
    if (!Array.isArray(site.pages) || site.pages.length === 0) {
      throw new Error('SMOKE_SITE ohne Wege in pages');
    }
    return { pages: site.pages, contact: site.contact ?? null };
  }

  static pages() {
    const site = this.site();
    const pages = site.pages.map(path => ({ path, name: `page ${path}` }));
    if (site.contact) {
      pages.push({ path: site.contact, name: `contact form ${site.contact}` });
    }
    return pages;
  }

  static launchOptions() {
    const executablePath = this.resolveBrowser();
    return executablePath ? { executablePath } : undefined;
  }

  static async ensureBrowser() {
    const executablePath = this.resolveBrowser();
    if (executablePath) {
      process.stdout.write(`Playwright nutzt Systembrowser: ${executablePath}\n`);
      return;
    }

    await $`playwright install chromium`;
  }

  static resolveBrowser() {
    for (const command of this.browserCommands()) {
      const executable = this.resolveCommand(command);
      if (executable) {
        return executable;
      }
    }

    for (const candidate of this.browserPaths()) {
      if (this.isExecutable(candidate)) {
        return candidate;
      }
    }

    return null;
  }

  static browserCommands() {
    return [
      'chromium-browser',
      'chromium',
      'google-chrome',
      'google-chrome-stable'
    ];
  }

  static browserPaths() {
    return [
      '/usr/bin/chromium-browser',
      '/usr/bin/chromium',
      '/usr/bin/google-chrome',
      '/usr/bin/google-chrome-stable',
      '/Applications/Chromium.app/Contents/MacOS/Chromium',
      '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'
    ];
  }

  static resolveCommand(command) {
    const executable = which.sync(command, { nothrow: true });

    return executable && this.isExecutable(executable)
      ? executable
      : null;
  }

  static isExecutable(path) {
    try {
      accessSync(path, constants.X_OK);
      return true;
    } catch {
      return false;
    }
  }
}
