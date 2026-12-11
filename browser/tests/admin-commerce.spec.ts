import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, watch } from './support';

const VIEWPORTS = [
  { name: '1440', width: 1440, height: 900 },
  { name: '390', width: 390, height: 844 },
] as const;

test('admin commerce packages and orders lists render without horizontal overflow', async ({ page }, info) => {
  test.setTimeout(180_000);
  const data = manifest();

  installVideoAbort(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await watch(page);
  await login(page, data.users.superadmin);

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/yonetim');
  await expect(page.locator('#nav-group-commerce')).toBeVisible();
  const commerceLinks = page.locator('#nav-group-commerce a.panel-nav-link');
  await expect(commerceLinks).toHaveCount(8);
  await expect(commerceLinks.nth(0)).toHaveAttribute('href', '/yonetim/paketler');
  await expect(commerceLinks.nth(1)).toHaveAttribute('href', '/yonetim/teklifler');
  await expect(commerceLinks.nth(2)).toHaveAttribute('href', '/yonetim/siparisler');
  await expect(commerceLinks.nth(3)).toHaveAttribute('href', '/yonetim/abonelikler');
  await expect(commerceLinks.nth(4)).toHaveAttribute('href', '/yonetim/lisanslar');
  await expect(commerceLinks.nth(5)).toHaveAttribute('href', '/yonetim/odemeler');
  await expect(commerceLinks.nth(6)).toHaveAttribute('href', '/yonetim/webhook');
  await expect(commerceLinks.nth(7)).toHaveAttribute('href', '/yonetim/uzlastirma');

  for (const viewport of VIEWPORTS) {
    await page.setViewportSize(viewport);
    await page.goto('/yonetim/paketler');
    await expect(page.getByRole('heading', { level: 1, name: 'Paketler' })).toBeVisible();
    await expect(page.getByText('Erişim paketlerini salt okunur izleyin')).toBeVisible();
    await expect(page.locator('body')).not.toContainText('sk_live');
    await assertNoHorizontalOverflow(page);
    await assertLayout(page);
    await capture(page, info, `admin-paketler-${viewport.name}.png`);

    await page.goto('/yonetim/siparisler');
    await expect(page.getByRole('heading', { level: 1, name: 'Siparişler' })).toBeVisible();
    await expect(page.getByText('Siparişleri salt okunur izleyin. Alıcı e-postası maskelenir.')).toBeVisible();
    await assertNoHorizontalOverflow(page);
    await assertLayout(page);
    await capture(page, info, `admin-siparisler-${viewport.name}.png`);
  }

  await assertClean(page);
});

async function assertNoHorizontalOverflow(page: Page): Promise<void> {
  const overflow = await page.evaluate(() => {
    const doc = document.documentElement;
    return doc.scrollWidth > doc.clientWidth + 1;
  });
  expect(overflow).toBeFalsy();
}

async function capture(page: Page, info: TestInfo, name: string): Promise<void> {
  const shot = await page.screenshot({ fullPage: true });
  await info.attach(name, { body: shot, contentType: 'image/png' });
}
