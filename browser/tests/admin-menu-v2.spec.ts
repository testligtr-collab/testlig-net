import { expect, test } from '@playwright/test';
import { installVideoAbort, login, logoutFromShell, manifest, openAdminNavGroup, watch } from './support';

const MENU_VIEWPORTS = [
  { width: 1440, height: 768 },
  { width: 1280, height: 720 },
] as const;

const ACCORDION_GROUPS = [
  'people',
  'campus',
  'learning',
  'media',
  'qna',
  'site',
  'sales',
  'finance',
  'support',
  'system',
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

    for (const groupId of ACCORDION_GROUPS) {
      const group = page.locator(`#nav-group-${groupId}`);
      if ((await group.count()) === 0) {
        continue;
      }
      await openAdminNavGroup(page, groupId);
      await expect(page.locator('#panel-sidebar .panel-nav-group.is-open')).toHaveCount(1);
      await expect(group).toHaveClass(/is-open/);
      const metrics = await nav.evaluate((node) => ({
        scrollHeight: node.scrollHeight,
        clientHeight: node.clientHeight,
      }));
      expect(
        metrics.scrollHeight,
        `${viewport.width}x${viewport.height} ${groupId} scrollHeight`,
      ).toBeLessThanOrEqual(metrics.clientHeight + 1);
    }

    await openAdminNavGroup(page, 'learning');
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
  const cleared = await page.locator('#panel-sidebar .panel-sidebar__nav').evaluate((node) => ({
    scrollHeight: node.scrollHeight,
    clientHeight: node.clientHeight,
  }));
  expect(cleared.scrollHeight).toBeLessThanOrEqual(cleared.clientHeight + 1);

  await page.goto('/yonetim');
  await page.keyboard.press('Control+k');
  await expect(page.locator('#admin-nav-search')).toBeFocused();

  await logoutFromShell(page);
  await expect(page).toHaveURL(/\/(giris)?$/);
});
