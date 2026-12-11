import { expect, test } from '@playwright/test';
import { installVideoAbort, login, manifest, watch } from './support';

const MENU_VIEWPORTS = [
  { width: 1440, height: 768 },
  { width: 1280, height: 720 },
] as const;

test('admin menu v2 accordion fits viewport and account menu logs out', async ({ page }) => {
  test.setTimeout(120_000);
  const data = manifest();
  installVideoAbort(page);
  await watch(page);
  await login(page, data.users.superadmin);

  for (const viewport of MENU_VIEWPORTS) {
    await page.setViewportSize(viewport);
    await page.goto('/yonetim/bolum/sayfalar');
    const nav = page.locator('#panel-sidebar .panel-sidebar__nav');
    await expect(nav).toBeVisible();
    const metrics = await nav.evaluate((node) => ({
      scrollHeight: node.scrollHeight,
      clientHeight: node.clientHeight,
    }));
    expect(metrics.scrollHeight).toBeLessThanOrEqual(metrics.clientHeight + 1);

    const openGroups = page.locator('#panel-sidebar .panel-nav-group.is-open');
    await expect(openGroups).toHaveCount(1);
    await expect(openGroups).toHaveAttribute('id', 'nav-group-site');

    const learningToggle = page.locator('#nav-group-learning [data-admin-nav-target="toggle"]');
    await learningToggle.click();
    await expect(page.locator('#nav-group-learning')).toHaveClass(/is-open/);
    await expect(page.locator('#nav-group-site')).not.toHaveClass(/is-open/);
  }

  await page.setViewportSize({ width: 1440, height: 768 });
  await page.goto('/yonetim/bolum/sayfalar');
  const search = page.locator('#admin-nav-search');
  await search.fill('a');
  const lastVisible = page.locator('#panel-sidebar [data-admin-nav-target="link"]:visible').last();
  await lastVisible.scrollIntoViewIfNeeded();
  await expect(lastVisible).toBeInViewport();
  await search.fill('');
  await expect(page.locator('#panel-sidebar .panel-nav-group.is-open')).toHaveCount(1);
  const navAfterClear = page.locator('#panel-sidebar .panel-sidebar__nav');
  const cleared = await navAfterClear.evaluate((node) => ({
    scrollHeight: node.scrollHeight,
    clientHeight: node.clientHeight,
  }));
  expect(cleared.scrollHeight).toBeLessThanOrEqual(cleared.clientHeight + 1);

  await page.goto('/yonetim');
  await page.keyboard.press('Control+k');
  await expect(page.locator('#admin-nav-search')).toBeFocused();

  await page.locator('.admin-topbar-avatar').click();
  await expect(page.locator('.admin-topbar-menu')).toBeVisible();
  await page.locator('.admin-topbar-menu button[type="submit"]').click();
  await expect(page).toHaveURL(/\/giris/);
});
