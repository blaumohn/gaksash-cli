import { expect, test } from '@playwright/test';

// Vorlagenneutral: Weg der Token-Seite und Profil kommen aus
// tests/ci/token_smoke.py (Site-Definition, private Artefakte).
const token = process.env.CI_TOKEN;
const tokenPath = process.env.CI_TOKEN_PATH;
const profile = process.env.CI_TOKEN_PROFILE;
const lang = process.env.CONTENT_LANGS.split(',')[0];

if (!token) throw new Error('CI_TOKEN muss gesetzt sein');
if (!tokenPath) throw new Error('CI_TOKEN_PATH muss gesetzt sein');
if (!profile) throw new Error('CI_TOKEN_PROFILE muss gesetzt sein');

const invalidToken = '0'.repeat(32);

function tokenUrl(value) {
  return `${tokenPath}?token=${value}&profile=${profile}`;
}

async function tokenInvalidBody(page) {
  const response = await page.goto(tokenUrl(invalidToken));
  expect(response.status()).toBe(403);
  return (await response.text()).trim();
}

test.use({ locale: lang });

test('gültiger Token: private Seite', async ({ page }) => {
  const invalid = await tokenInvalidBody(page);
  const response = await page.goto(tokenUrl(token));

  expect(response.status()).toBe(200);
  await expect(page.locator('html')).toHaveAttribute('lang', /\S/);
  expect(invalid).not.toBe('');
  expect(await response.text()).not.toContain(invalid);
});

test('ohne Token antwortet die öffentliche Seite', async ({ page }) => {
  const response = await page.goto(tokenPath);

  expect(response.status()).toBe(200);
  await expect(page.locator('html')).toHaveAttribute('lang', /\S/);
});

test('ungültiger Token ergibt 403', async ({ page }) => {
  await tokenInvalidBody(page);
});
