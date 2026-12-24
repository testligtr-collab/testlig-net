import { expect, test } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, watch } from './support';

test('tigi widget opens, answers, navigates, hides, and stays off solve screens', async ({ page }) => {
  test.setTimeout(300_000);
  const data = manifest();

  await page.setViewportSize({ width: 1280, height: 900 });
  installVideoAbort(page);
  await watch(page);
  await page.goto('/');
  await expect(page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' })).toBeVisible();
  await page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' }).click();
  await expect(page.getByRole('dialog', { name: 'Tigi’ye sor' })).toBeVisible();
  await expect(page.getByText('Merhaba, ben Tigi!')).toBeVisible();
  await page.getByRole('button', { name: 'Testlig nedir?' }).click();
  await expect(page.locator('.tg-bot').last()).toContainText('Testlig');
  await page.locator('.tg-win .tg-btns a').first().click();
  await expect(page).toHaveURL(/\/kayit/);
  await assertClean(page);

  await page.goto('/');
  await page.getByRole('button', { name: 'Yardım düğmelerini gizle' }).click();
  await expect(page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Yardım düğmelerini göster' })).toBeVisible();
  await page.reload();
  await expect(page.getByRole('button', { name: 'Yardım düğmelerini göster' })).toBeVisible();
  await page.getByRole('button', { name: 'Yardım düğmelerini göster' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' })).toBeVisible();
  await page.getByRole('button', { name: 'Yardım düğmelerini gizle' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Yardım düğmelerini göster' })).toBeVisible();
  await page.keyboard.press('Enter');
  await page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' }).click();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog', { name: 'Tigi’ye sor' })).toBeHidden();

  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/giris');
  const fab = page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' });
  await expect(fab).toBeVisible();
  const fabBox = await fab.boundingBox();
  const submitBox = await page.getByRole('button', { name: 'Giriş yap' }).boundingBox();
  expect(fabBox).toBeTruthy();
  expect(submitBox).toBeTruthy();
  if (fabBox && submitBox) {
    const overlap = !(fabBox.x + fabBox.width < submitBox.x || submitBox.x + submitBox.width < fabBox.x || fabBox.y + fabBox.height < submitBox.y || submitBox.y + submitBox.height < fabBox.y);
    expect(overlap).toBe(false);
    expect(fabBox.width).toBeGreaterThanOrEqual(44);
    expect(fabBox.height).toBeGreaterThanOrEqual(44);
  }
  await page.goto('/');
  await page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' }).click();
  await expect(page.getByRole('dialog', { name: 'Tigi’ye sor' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog', { name: 'Tigi’ye sor' })).toBeHidden();
  await assertLayout(page);

  await login(page, data.users.student);
  await page.goto(`/ogrenci/testler/${data.paths.testCode}`);
  const start = page.getByRole('button', { name: 'Teste başla' });
  if (await start.count()) {
    await start.click();
  } else if (await page.getByRole('link', { name: 'Devam et' }).count()) {
    await page.getByRole('link', { name: 'Devam et' }).click();
  } else {
    await page.goto(`/ogrenci/testler/${data.paths.testCode}/coz`);
  }
  if (page.url().includes('/coz')) {
    await expect(page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' })).toHaveCount(0);
  }
  await page.goto(data.paths.interactiveGame);
  await expect(page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' })).toHaveCount(0);

  await page.context().clearCookies();
  await page.setViewportSize({ width: 1280, height: 900 });
  await login(page, data.users.superadmin);
  await page.goto('/yonetim/tigi?sekme=ayarlar');
  const toggle = page.getByLabel('Tigi açık');
  if (await toggle.isChecked()) {
    await toggle.uncheck();
  }
  await page.getByRole('button', { name: 'Ayarları kaydet' }).click();
  await page.goto('/');
  await expect(page.getByRole('button', { name: 'Tigi’ye sor: yardım penceresini aç' })).toHaveCount(0);

  await page.goto('/yonetim/tigi?sekme=ayarlar');
  await page.getByLabel('Tigi açık').check();
  await page.getByRole('button', { name: 'Ayarları kaydet' }).click();
});
