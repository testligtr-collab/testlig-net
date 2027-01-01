import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { assertClean, assertLayout, installVideoAbort, shot, watch } from './support';

// M29-cms: full draft grids; unpublished cards keep Yakında badge/CTA (no section strip).

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1440', width: 1440, height: 900 },
] as const;

const measurements: string[] = [];

test.beforeEach(async ({ page }) => {
  installVideoAbort(page);
  await watch(page);
});

test.afterAll(() => {
  if (measurements.length === 0) {
    return;
  }
  const dir = path.join('artifacts', 'screenshots');
  mkdirSync(dir, { recursive: true });
  writeFileSync(path.join(dir, 'home-brand-harmony-metrics.txt'), `${measurements.join('\n')}\n`);
});

async function metrics(page: Page, label: string): Promise<void> {
  const values = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
    scrollHeight: document.documentElement.scrollHeight,
  }));
  const overflow = values.scrollWidth - values.clientWidth;
  measurements.push(
    `${label}: scrollWidth=${values.scrollWidth} clientWidth=${values.clientWidth} overflow=${overflow} scrollHeight=${values.scrollHeight}`,
  );
  expect(overflow, `${label} horizontal overflow`).toBeLessThanOrEqual(1);
}

test('homepage brand tokens, full grids and Yakında card badges stay honest', async ({ page }, info: TestInfo) => {
  for (const viewport of VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    const response = await page.goto('/');
    expect(response?.status()).toBe(200);
    await assertLayout(page);
    await assertClean(page);

    const titleFont = await page.locator('#hp-hero-title').evaluate((node) => getComputedStyle(node).fontFamily.toLowerCase());
    expect(titleFont.includes('georgia') || titleFont.includes('times')).toBe(false);
    expect(titleFont.includes('nunito')).toBe(true);

    const cta = page.locator('.hp-hero a.btn--cta').first();
    await expect(cta).toBeVisible();
    const ctaBg = await cta.evaluate((node) => getComputedStyle(node).backgroundColor);
    expect(ctaBg.replace(/\s+/g, '')).toBe('rgb(249,115,22)');

    await expect(page.locator('#seviyeler article.hp-vcard')).toHaveCount(3);
    await expect(page.locator('#vitrin article.hp-vcard')).toHaveCount(6);
    await expect(page.getByTestId('levels-soon')).toHaveCount(0);
    await expect(page.getByTestId('showcase-soon')).toHaveCount(0);

    await expect(page.locator('#soru-cevap a.hp-vcard__action')).toHaveAttribute('href', '/soru-cevap');
    // Hazır kartlar gerçek sayfaya gider (31.12 ana sayfa denetimi): Testler her zaman, oyun/simülasyon katalog açıkken.
    await expect(page.locator('#testler a.hp-vcard__action')).toHaveAttribute('href', '/dersler');
    for (const [id, href] of [['simulasyonlar', '/simulasyonlar'], ['oyunlar', '/oyunlar']]) {
      const links = await page.locator(`article#${id} a.hp-vcard__action`).count();
      if (links > 0) {
        await expect(page.locator(`article#${id} a.hp-vcard__action`)).toHaveAttribute('href', href);
      } else {
        await expect(page.locator(`article#${id} .hp-vcard__soon-cta`)).toHaveText('Yakında');
      }
    }
    for (const id of ['dokumanlar', 'videolar']) {
      const card = page.locator(`article#${id}`);
      await expect(card).toHaveCount(1);
      await expect(card.locator('.hp-vcard__soon-badge')).toHaveCount(1);
      await expect(card.locator('a[href]')).toHaveCount(0);
      await expect(card.locator('.hp-vcard__soon-cta')).toHaveText('Yakında');
    }

    await page.locator('#siniflar').evaluate((node) => node.scrollIntoView({ block: 'start' }));
    await expect(page.locator('#grade-panel-1 [data-testid="grade-detail"]')).toBeVisible();
    await expect(page.locator('#grade-panel-1 .hp-grade-type__icon .admin-icon').first()).toBeVisible();
    await expect(page.locator('#grade-panel-1')).toContainText('ders');
    await expect(page.locator('#grade-panel-1')).toContainText('ünite');

    await expect(page.locator('#ogretmenler a[href="/kayit/ogretmen"]')).toHaveText('Keşfet');
    await expect(page.locator('#ogretmenler a[href="/kayit/veli"]')).toHaveText('Keşfet');
    await expect(page.getByRole('link', { name: 'Kurum başvurusu yap' })).toHaveAttribute('href', '/kayit/kurum');

    await metrics(page, `home-brand-${viewport.name}`);
    await shot(page, info, `home-brand-harmony-${viewport.name}.png`);
  }
});
