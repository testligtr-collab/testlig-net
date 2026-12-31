import path from 'node:path';
import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, openAdminNavGroup, openMobile, watch } from './support';

const PATH = '/yonetim/okul-listesi';

async function capture(page: Page, info: TestInfo, name: string): Promise<void> {
  const height = await page.evaluate(() => document.documentElement.scrollHeight);
  const width = page.viewportSize()?.width ?? 1440;
  await page.setViewportSize({ width, height: Math.max(width < 500 ? 844 : 900, Math.min(height, 2600)) });
  const file = path.join('artifacts', 'screenshots', name);
  await page.screenshot({ path: file, fullPage: false });
  await info.attach(name, { path: file, contentType: 'image/png' });
  await page.setViewportSize({ width, height: width < 500 ? 844 : 900 });
}

test('Görev 78 school list: super admin page, suggestions, form and upload', async ({ page }, info) => {
  const data = manifest();
  installVideoAbort(page);
  await watch(page);
  await login(page, data.users.superadmin);
  await page.emulateMedia({ reducedMotion: 'reduce' });

  for (const viewport of [{ name: '1440', width: 1440, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await page.goto(PATH);
    await expect(page.getByRole('heading', { level: 1, name: 'Okul listesi' })).toBeVisible();
    const menuLink = page.locator('a[href="/yonetim/okul-listesi"]').filter({ hasText: 'Okul listesi' }).first();
    if (viewport.width < 500) {
      await expect(menuLink).toBeAttached();
      await openMobile(page);
      await openAdminNavGroup(page, 'system');
    }
    await expect(menuLink).toBeVisible();
    if (viewport.width < 500) {
      const toggle = page.getByRole('button', { name: 'Menüyü aç veya kapat' });
      const close = page.getByRole('button', { name: 'Menü penceresini kapat' });
      await expect(close).toBeVisible();
      await close.click();
      await expect(toggle).toHaveAttribute('aria-expanded', 'false');
      await expect(menuLink).toBeHidden();

      await openMobile(page);
      await page.keyboard.press('Escape');
      await expect(toggle).toHaveAttribute('aria-expanded', 'false');
      await expect(menuLink).toBeHidden();

      await openMobile(page);
      await page.locator('.admin-nav-backdrop').click({ position: { x: viewport.width - 12, y: 400 } });
      await expect(toggle).toHaveAttribute('aria-expanded', 'false');
      await expect(menuLink).toBeHidden();
      await expect(page.getByRole('heading', { level: 1, name: 'Okul listesi' })).toBeVisible();
    }
    await expect(page.getByTestId('school-suggestions')).toContainText('Onay bekleyen okul önerileri');
    await expect(page.getByRole('button', { name: 'Onayla ve ekle' }).first()).toBeVisible();
    await expect(page.getByText('Var olanla birleştir').first()).toBeVisible();
    await expect(page.getByRole('button', { name: 'Reddet' }).first()).toBeVisible();
    await expect(page.getByTestId('school-tree')).toContainText('İstanbul');
    await expect(page.locator('[data-testid="school-row"]', { hasText: 'Kadıköy Atatürk Ortaokulu' }).first()).toBeVisible();
    await expect(page.locator('.admin-school-match', { hasText: 'Bağlı kurum yok' }).first()).toBeVisible();
    await expect(page.getByRole('link', { name: 'Düzenle' }).first()).toBeVisible();
    await assertLayout(page);
    await capture(page, info, `gorev78-okul-listesi-${viewport.name}.png`);

    await page.goto(`${PATH}/yeni`);
    await expect(page.getByRole('heading', { level: 1, name: 'Okul ekle' })).toBeVisible();
    await expect(page.getByTestId('school-form').locator('input[name="_token"]')).toHaveCount(1);
    await assertLayout(page);
    await capture(page, info, `gorev78-okul-ekle-${viewport.name}.png`);

    await page.goto(`${PATH}/yukle`);
    await expect(page.getByRole('heading', { level: 1, name: 'Excel ile yükle' })).toBeVisible();
    await assertLayout(page);
    await capture(page, info, `gorev78-okul-yukle-${viewport.name}.png`);

    await page.goto('/yonetim/bolum/ayarlar?sekme=ozellikler');
    await expect(page.getByTestId('platform-feature-high_school')).toBeVisible();
    await expect(page.getByTestId('platform-feature-high_school')).not.toBeChecked();
    await expect(page.getByText('Lise (9–12, TYT/AYT)')).toBeVisible();
    await capture(page, info, `gorev78-lise-anahtari-${viewport.name}.png`);
  }

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`${PATH}?type=ozel`);
  await expect(page.locator('[data-testid="school-row"]', { hasText: 'Doğa Koleji Göztepe' }).first()).toBeVisible();
  await expect(page.locator('[data-testid="school-row"]', { hasText: 'Kadıköy Atatürk Ortaokulu' })).toHaveCount(0);

  const template = await page.request.get(`${PATH}/sablon?format=csv`);
  expect(template.status()).toBe(200);
  expect(await template.text()).toContain('İl;İlçe;Okul adı;Tür;Kademe;MEB kodu');

  await assertClean(page);
});

test('Görev 78 school list is closed to a non super admin', async ({ page }) => {
  const data = manifest();
  await login(page, data.users.student);
  const response = await page.goto(PATH);
  expect(response?.status()).toBe(403);
});
