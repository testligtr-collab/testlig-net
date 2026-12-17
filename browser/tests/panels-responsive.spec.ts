import { expect, test, type Locator, type Page } from '@playwright/test';
import { assertClean, installVideoAbort, login, manifest, shot, watch } from './support';

const PANEL_VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const ROLES = [
  { role: 'student', user: 'student', path: '/ogrenci', nav: 'Öğrenci menüsü', current: 'Panelim' },
  { role: 'parent', user: 'parent', path: '/veli', nav: 'Veli menüsü', current: 'Panelim' },
  { role: 'teacher', user: 'teacher', path: '/ogretmen/siniflarim', nav: 'Öğretmen menüsü', current: 'Sınıflarım' },
  { role: 'institution', user: 'owner', path: '/kurum', nav: 'Kurum menüsü', current: 'Genel bakış' },
] as const;

async function expectTouchTarget(target: Locator): Promise<void> {
  const box = await target.boundingBox();
  expect(box).not.toBeNull();
  expect(box!.width).toBeGreaterThanOrEqual(44);
  expect(box!.height).toBeGreaterThanOrEqual(44);
}

async function expectPanelBasics(page: Page): Promise<void> {
  const metrics = await page.evaluate(() => {
    const h1 = document.querySelector('h1');
    return {
      scroll: Math.max(document.documentElement.scrollWidth, document.body?.scrollWidth ?? 0),
      width: document.documentElement.clientWidth,
      font: h1 ? getComputedStyle(h1).fontFamily.toLowerCase() : '',
      bodyFont: getComputedStyle(document.body).fontFamily.toLowerCase(),
    };
  });
  expect(metrics.scroll, 'horizontal overflow').toBeLessThanOrEqual(metrics.width + 1);
  expect(metrics.font).not.toMatch(/times|georgia/);
  expect(metrics.bodyFont).toContain('inter');
  await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
}

for (const entry of ROLES) {
  test(`${entry.role} panel switches between bottom nav, rail and sidebar`, async ({ browser }, info) => {
    const data = manifest();
    const context = await browser.newContext();
    const page = await context.newPage();
    installVideoAbort(page);
    await watch(page);
    await login(page, data.users[entry.user]);
    await page.emulateMedia({ reducedMotion: 'reduce' });

    const shell = page.locator('.pnl-shell');
    const sidebar = page.locator('.pnl-sidebar');
    const bottomNav = page.locator('.pnl-bottom-nav');
    const railToggle = page.locator('.pnl-rail-toggle');
    const sideNav = page.getByRole('navigation', { name: entry.nav, exact: true });

    for (const viewport of PANEL_VIEWPORTS) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      const response = await page.goto(entry.path);
      expect(response?.status()).toBe(200);
      await expect(page.locator('body')).toHaveAttribute('data-panel-role', entry.role);
      await expect(shell).toHaveCount(1);
      await expectPanelBasics(page);

      if (viewport.width < 768) {
        await expect(bottomNav).toBeVisible();
        await expect(sidebar).toBeHidden();
        await expect(railToggle).toBeHidden();
        await expect(bottomNav.locator('a[aria-current="page"]', { hasText: entry.current })).toHaveCount(1);
        const tabs = bottomNav.locator('a, button');
        expect(await tabs.count()).toBeLessThanOrEqual(5);
        for (const tab of await tabs.all()) {
          await expectTouchTarget(tab);
        }
        const toggle = page.getByRole('button', { name: 'Menüyü aç veya kapat' });
        await expect(toggle).toBeVisible();
        await toggle.click();
        await expect(toggle).toHaveAttribute('aria-expanded', 'true');
        await expect(page.locator(`#${entry.role}-mobile-nav`)).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(toggle).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator(`#${entry.role}-mobile-nav`)).toBeHidden();
      } else if (viewport.width < 1200) {
        await expect(bottomNav).toBeHidden();
        await expect(sidebar).toBeVisible();
        const rail = await sidebar.boundingBox();
        expect(rail!.width).toBeLessThanOrEqual(96);
        await expect(sideNav.locator('a[aria-current="page"]')).toHaveCount(1);
        await expectTouchTarget(railToggle);
        for (const link of await sideNav.getByRole('link').all()) {
          await expectTouchTarget(link);
        }
        await railToggle.click();
        await expect(railToggle).toHaveAttribute('aria-expanded', 'true');
        const expanded = await sidebar.boundingBox();
        expect(expanded!.width).toBeGreaterThanOrEqual(200);
        await page.keyboard.press('Escape');
        await expect(railToggle).toHaveAttribute('aria-expanded', 'false');
      } else {
        await expect(bottomNav).toBeHidden();
        await expect(railToggle).toBeHidden();
        await expect(sidebar).toBeVisible();
        const side = await sidebar.boundingBox();
        expect(side!.width).toBeGreaterThanOrEqual(240);
        expect(side!.width).toBeLessThanOrEqual(260);
        await expect(sideNav.locator('a[aria-current="page"]', { hasText: entry.current })).toBeVisible();
        for (const link of await sideNav.getByRole('link').all()) {
          const box = await link.boundingBox();
          expect(box!.height).toBeGreaterThanOrEqual(44);
        }
      }
      await expectPanelBasics(page);
      await shot(page, info, `panel-${entry.role}`, 'shell', viewport.name);
    }

    await assertClean(page);
    await context.close();
  });
}
