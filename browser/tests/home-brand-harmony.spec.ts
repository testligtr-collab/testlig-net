import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { assertClean, assertLayout, installVideoAbort, shot, watch } from './support';

// M29-cms: public homepage shares panel brand tokens; unpublished vitrin/levels collapse into Yakında.

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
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

test('homepage brand tokens, Yakında strips and grade detail stay honest', async ({ page }, info: TestInfo) => {
  for (const viewport of VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    const response = await page.goto('/');
    expect(response?.status()).toBe(200);
    await assertLayout(page);
    await assertClean(page);

    const titleFont = await page.locator('#hp-hero-title').evaluate((node) => getComputedStyle(node).fontFamily.toLowerCase());
    expect(titleFont.includes('georgia') || titleFont.includes('times')).toBe(false);
    expect(titleFont.includes('space grotesk') || titleFont.includes('inter')).toBe(true);

    const cta = page.locator('.hp-hero a.btn--cta').first();
    await expect(cta).toBeVisible();
    const ctaBg = await cta.evaluate((node) => getComputedStyle(node).backgroundColor);
    expect(ctaBg.replace(/\s+/g, '')).toBe('rgb(53,80,230)');

    await expect(page.locator('#vitrin article.hp-vcard')).toHaveCount(1);
    await expect(page.locator('#soru-cevap')).toHaveCount(1);
    const showcaseSoon = page.getByTestId('showcase-soon');
    await expect(showcaseSoon).toContainText('Yakında:');
    for (const title of ['Dokümanlar', 'Videolar', 'Simülasyonlar', 'Testler', 'Eğitici Oyunlar']) {
      await expect(showcaseSoon).toContainText(title);
    }
    for (const id of ['dokumanlar', 'videolar', 'simulasyonlar', 'testler', 'oyunlar']) {
      await expect(page.locator(`article#${id}`)).toHaveCount(0);
      await expect(page.locator(`#${id}`)).toHaveCount(1);
    }

    await page.locator('#siniflar').evaluate((node) => node.scrollIntoView({ block: 'start' }));
    await expect(page.locator('#grade-panel-1 [data-testid="grade-detail"]')).toBeVisible();
    await expect(page.locator('#grade-panel-1 .hp-grade-type__icon .admin-icon').first()).toBeVisible();
    await expect(page.locator('#grade-panel-1')).toContainText('ders');
    await expect(page.locator('#grade-panel-1')).toContainText('ünite');

    await expect(page.getByRole('link', { name: 'Öğretmen başvurusu yap' })).toHaveAttribute('href', '/kayit/ogretmen');
    await expect(page.getByRole('link', { name: 'Veli hesabı oluştur' })).toHaveAttribute('href', '/kayit/veli');
    await expect(page.getByRole('link', { name: 'Kurum başvurusu yap' })).toHaveAttribute('href', '/kayit/kurum');

    await metrics(page, `${viewport.name} home`);
    await shot(page, info, 'home-brand', 'ana', viewport.name);
  }
});
