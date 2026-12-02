import { expect, test } from '@playwright/test';

import { A11yQa } from './a11y.mjs';

// Wege aus der Site-Definition der gebauten Vorlage (SMOKE_SITE, Ausgabe von
// scripts/site-paths.py): pages ohne Platzhalter und der Kontaktweg.
const langs = A11yQa.langs();
const site = A11yQa.site();

for (const lang of langs) {
  test.describe(`Smoke [${lang}]`, () => {
    test.use({ locale: lang });

    for (const path of site.pages) {
      test(`page ${path}`, async ({ page }) => {
        const response = await page.goto(`${path}?lang=${lang}`);
        expect(response.status()).toBe(200);
        expect(response.headers()['x-content-type-options']).toBe('nosniff');
        expect(response.headers()['content-type']).toContain('text/html');
        await expect(page.locator('html')).toHaveAttribute('lang', lang);
      });
    }

    if (site.contact) {
      test(`contact ${site.contact}`, async ({ page }) => {
        const response = await page.goto(`${site.contact}?lang=${lang}`);
        expect(response.status()).toBe(200);
        await expect(page.locator('form').first()).toBeVisible();
      });
    }
  });
}
