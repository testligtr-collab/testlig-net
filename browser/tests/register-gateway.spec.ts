import { expect, test, type Page } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, watch } from './support';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '768', width: 768, height: 1024 },
  { name: '1024', width: 1024, height: 768 },
  { name: '1440', width: 1440, height: 900 },
] as const;

const FLOW_HREFS = ['/kayit/ogrenci', '/kayit/veli', '/kayit/ogretmen', '/kayit/kurum'] as const;

test.beforeEach(async ({ page }) => {
  installVideoAbort(page);
  await watch(page);
});

async function assertNoOverflow(page: Page, label: string): Promise<void> {
  const { scrollWidth, clientWidth } = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
  }));
  expect(scrollWidth - clientWidth, `${label} horizontal overflow`).toBeLessThanOrEqual(1);
}

test('register chooser cards, links and responsive grid', async ({ page }) => {
  for (const viewport of VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    const response = await page.goto('/kayit');
    expect(response?.status()).toBe(200);
    await assertLayout(page);
    await assertClean(page);

    await expect(page.getByTestId('register-gateway-choose')).toBeVisible();
    const cards = page.locator('[data-testid^="register-card-"]');
    await expect(cards).toHaveCount(4);

    for (const href of FLOW_HREFS) {
      await expect(page.locator(`a.rg-card__cta[href="${href}"]`)).toHaveCount(1);
    }

    await assertNoOverflow(page, viewport.name);
  }
});

test('login password toggle and reduced motion', async ({ page }) => {
  await page.goto('/giris');
  await assertClean(page);
  const password = page.locator('#password');
  const toggle = page.getByTestId('login-password-toggle');
  await expect(password).toHaveAttribute('type', 'password');
  await toggle.click();
  await expect(password).toHaveAttribute('type', 'text');
  await expect(toggle).toHaveAttribute('aria-pressed', 'true');
  await expect(toggle).toHaveAttribute('aria-label', 'Şifreyi gizle');
  await expect(toggle).toHaveAttribute('aria-controls', 'password');
  await toggle.click();
  await expect(toggle).toHaveAttribute('aria-label', 'Şifreyi göster');
  await expect(password).toHaveAttribute('type', 'password');

  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.goto('/kayit');
  const animationName = await page.locator('.rg-card').first().evaluate((node) => getComputedStyle(node).animationName);
  expect(animationName === 'none' || animationName === '').toBe(true);
});

test('register flow shows password toggles', async ({ page }) => {
  await page.goto('/kayit/ogrenci');
  await assertClean(page);
  await expect(page.getByTestId('register-gateway-shell')).toBeVisible();
  const toggles = page.locator('.rg-password-field__toggle');
  await expect(toggles).toHaveCount(2);
  const firstPassword = page.locator('input[data-password-visibility-target="input"]').first();
  await expect(toggles.first()).toHaveAttribute('aria-label', 'Şifreyi göster');
  await toggles.first().click();
  await expect(firstPassword).toHaveAttribute('type', 'text');
  await expect(toggles.first()).toHaveAttribute('aria-label', 'Şifreyi gizle');
  await expect(page.getByLabel('Parola', { exact: true })).toHaveCount(1);
});