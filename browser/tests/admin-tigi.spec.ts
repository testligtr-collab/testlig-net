import { expect, test } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, watch } from './support';

test('tigi admin list, preview, and access at 390', async ({ page, browser }) => {
  test.setTimeout(180_000);
  const data = manifest();

  const deniedContext = await browser.newContext();
  const denied = await deniedContext.newPage();
  installVideoAbort(denied);
  await watch(denied);
  // Moderatör “Tigi” bölümü açıkken Tigi'yi yönetir (Rol bölümleri, 31.12.2026); öğretmen giremez.
  await login(denied, data.users.teacher);
  const deniedResponse = await denied.goto('/yonetim/tigi');
  expect(deniedResponse?.status()).toBe(403);
  await deniedContext.close();

  await page.setViewportSize({ width: 390, height: 844 });
  installVideoAbort(page);
  await watch(page);
  await login(page, data.users.superadmin);
  await page.goto('/yonetim/tigi');
  await expect(page.getByRole('heading', { level: 1, name: 'Tigi' })).toBeVisible();
  await expect(page.getByText('Ücretli mi?')).toBeVisible();
  await page.getByLabel('Önizleme sorusu').fill('ücretli mi');
  await page.getByRole('button', { name: 'Hangi yanıt çıkar?' }).click();
  await expect(page.getByTestId('tigi-preview')).toContainText('ucret');
  await page.getByRole('link', { name: 'WhatsApp', exact: true }).click();
  await expect(page.getByText('Öğrencilerle WhatsApp üzerinden iletişim önerilmez.')).toBeVisible();
  await expect(page.getByText('WhatsApp Tigi için Meta doğrulaması gerekli')).toBeVisible();
  await expect(page.getByText('WhatsApp Tigi (Meta doğrulaması gerekli)')).toBeVisible();
  await assertLayout(page);
  await assertClean(page);
});
