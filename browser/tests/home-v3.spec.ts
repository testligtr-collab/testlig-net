import { expect, test, type Page } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, watch } from './support';

test.beforeEach(async ({ page }) => {
  installVideoAbort(page);
  await watch(page);
});

async function overflow(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
}

async function selectGrade(page: Page, grade: number): Promise<void> {
  const tab = page.locator(`#tab-${grade}`);
  await expect(async () => {
    await tab.click();
    await expect(tab).toHaveAttribute('aria-selected', 'true', { timeout: 1000 });
  }).toPass({ timeout: 15_000 });
}

test('grade shelf shows catalog counts for a ready grade and Hazırlanıyor for an empty grade', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  const response = await page.goto('/');
  expect(response?.status()).toBe(200);
  await assertLayout(page);
  await assertClean(page);

  await selectGrade(page, 1);
  const ready = page.locator('#grade-panel-1');
  await expect(ready.locator('[data-testid="grade-detail"]')).toBeVisible();
  await expect(ready).toContainText('ders');
  await expect(ready).toContainText('ünite');
  await expect(ready.getByRole('link', { name: '1. sınıf derslerini gör' })).toHaveAttribute('href', '/dersler/1');

  await selectGrade(page, 4);
  const empty = page.locator('#grade-panel-4');
  await expect(empty.getByRole('status')).toHaveText('Hazırlanıyor');
  await expect(empty.locator('.hp-grade-soon')).toContainText('Yayımlandığında burada ders, ünite ve konu sayıları görünecek.');
  await expect(empty.locator('.hp-grade-type')).toHaveCount(0);
  await expect(page.locator('#tab-4')).toHaveAttribute('aria-selected', 'true');
});

async function revealImages(page: Page): Promise<void> {
  await page.evaluate(async () => {
    const step = Math.max(320, Math.floor(window.innerHeight * 0.8));
    for (let y = 0; y < document.body.scrollHeight; y += step) {
      window.scrollTo(0, y);
      await new Promise((resolve) => window.setTimeout(resolve, 80));
    }
  });
  await page.waitForFunction(
    () => [...document.images].every((image) => image.complete && image.naturalWidth > 0),
    null,
    { timeout: 20_000 },
  );
}

test('homepage images load with a positive natural width', async ({ page }) => {
  const response = await page.goto('/');
  expect(response?.status()).toBe(200);
  await revealImages(page);
  const broken = await page.locator('img').evaluateAll((images) => images
    .filter((image) => image instanceof HTMLImageElement && image.naturalWidth === 0)
    .map((image) => image.getAttribute('src') ?? ''));
  expect(broken).toEqual([]);

  await page.goto('/kayit');
  await revealImages(page);
  const registerBroken = await page.locator('.reg-role img').evaluateAll((images) => images
    .filter((image) => image instanceof HTMLImageElement && image.naturalWidth === 0)
    .map((image) => image.getAttribute('src') ?? ''));
  expect(registerBroken).toEqual([]);
});

test('homepage and registration stay within 390, 768, 1024 and 1440 without horizontal overflow', async ({ page }) => {
  for (const viewport of [
    { width: 390, height: 844 },
    { width: 768, height: 1024 },
    { width: 1024, height: 900 },
    { width: 1440, height: 900 },
  ]) {
    await page.setViewportSize(viewport);
    for (const path of ['/', '/kayit', '/kayit/ogrenci', '/kayit/ogretmen', '/giris', '/sifremi-unuttum', '/sifremi-unuttum/eposta-kontrol', '/kayit/dogrulama-yeniden', '/kayit/eposta-kontrol']) {
      const response = await page.goto(path);
      expect(response?.status(), path).toBe(200);
      await assertLayout(page);
      expect(await overflow(page), `${path} @ ${viewport.width}`).toBeLessThanOrEqual(1);
    }
  }
});

test('role card buttons share one baseline at 1440, 1024 and 768', async ({ page }) => {
  for (const width of [1440, 1024, 768]) {
    await page.setViewportSize({ width, height: 900 });
    for (const path of ['/kayit', '/']) {
      await page.goto(path);
      const buttons = path === '/kayit' ? page.locator('.reg-role__cta') : page.locator('#ogretmenler .hp-role__cta');
      await expect(buttons).toHaveCount(4);
      const bottoms = await buttons.evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().bottom)));
      const columns = width >= 1024 ? 4 : 2;
      for (let index = 0; index < bottoms.length; index += columns) {
        const row = bottoms.slice(index, index + columns);
        expect(Math.max(...row) - Math.min(...row), `${path} @ ${width} row ${index / columns}`).toBeLessThanOrEqual(2);
      }
    }
  }
});

test('register chooser shows four role cards and the matching registration links', async ({ page }) => {
  await page.goto('/kayit');
  await expect(page.getByRole('heading', { level: 1, name: "Testlig'e hoş geldin!" })).toBeVisible();
  await expect(page.locator('.reg-role')).toHaveCount(4);
  await expect(page.locator('.reg-role a[href="/kayit/ogrenci"]')).toHaveText('Kayıt ol');
  await expect(page.locator('.reg-role a[href="/kayit/ogretmen"]')).toHaveText('Kayıt ol');
  await expect(page.locator('.reg-role a[href="/kayit/veli"]')).toHaveText('Kayıt ol');
  await expect(page.locator('.reg-role a[href="/kayit/kurum"]')).toHaveText('Kayıt ol');
});
