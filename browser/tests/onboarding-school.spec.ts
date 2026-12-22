import path from 'node:path';
import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, watch } from './support';

async function capture(page: Page, info: TestInfo, name: string): Promise<void> {
  const height = await page.evaluate(() => document.documentElement.scrollHeight);
  const width = page.viewportSize()?.width ?? 1440;
  await page.setViewportSize({ width, height: Math.max(width < 500 ? 844 : 900, Math.min(height, 2600)) });
  const file = path.join('artifacts', 'screenshots', name);
  await page.screenshot({ path: file, fullPage: false });
  await info.attach(name, { path: file, contentType: 'image/png' });
  await page.setViewportSize({ width, height: width < 500 ? 844 : 900 });
}

test('Görev 78 first login: student chooses grade and school', async ({ page }, info) => {
  const data = manifest();
  installVideoAbort(page);
  await watch(page);
  await login(page, data.users.studentFirst);
  await page.emulateMedia({ reducedMotion: 'reduce' });

  for (const viewport of [{ name: '1440', width: 1440, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await page.goto('/ogrenci');
    await expect(page).toHaveURL(/\/ogrenci\/kurulum$/);
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Hoş geldin Elif');
    await expect(page.locator('input[name="grade"][value="6"]')).toBeEnabled();
    await expect(page.locator('input[name="grade"][value="9"]')).toBeDisabled();
    await expect(page.getByTestId('student-onboarding-form').locator('input[name="_token"]')).toHaveCount(1);

    await page.locator('label.onboarding-chip', { hasText: '6. sınıf' }).click();
    await page.locator('#student-province').selectOption({ label: 'İstanbul' });
    await expect(page.locator('#student-district option', { hasText: 'Kadıköy' })).toHaveCount(1);
    await page.locator('#student-district').selectOption({ label: 'Kadıköy' });
    await page.locator('#student-search').fill('ata');
    await expect(page.locator('.school-picker__option[data-school-id]', { hasText: 'Kadıköy Atatürk Ortaokulu' })).toBeVisible();
    await expect(page.locator('.school-picker__option[data-school-id]', { hasText: 'Kadıköy Atatürk Ortaokulu' }).locator('.school-picker__badge')).toHaveText('Devlet');
    await expect(page.getByTestId('school-missing')).toBeVisible();
    await assertLayout(page);
    await capture(page, info, `gorev78-ogrenci-ilk-giris-${viewport.name}.png`);
  }

  await page.locator('.school-picker__option[data-school-id]', { hasText: 'Kadıköy Atatürk Ortaokulu' }).click();
  await expect(page.locator('[data-school-picker-target="selected"]')).toContainText('Kadıköy Atatürk Ortaokulu');

  const search = await page.request.get('/okullar/ara?q=a');
  expect(search.status()).toBe(200);
  const body = await search.json();
  expect(body.schools.length).toBeLessThanOrEqual(20);
  expect(body.limit).toBe(20);

  await page.getByRole('button', { name: /Devam et/ }).click();
  await expect(page).toHaveURL(/\/ogrenci$/);
  await page.goto('/ogrenci/kurulum');
  await expect(page).toHaveURL(/\/ogrenci$/);
  await assertClean(page);
});

test('Görev 78 first login: teacher chooses school, kind, subjects and grades', async ({ page }, info) => {
  const data = manifest();
  installVideoAbort(page);
  await watch(page);
  await login(page, data.users.teacherFirst);
  await page.emulateMedia({ reducedMotion: 'reduce' });

  for (const viewport of [{ name: '1440', width: 1440, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await page.goto('/calisma-alani');
    await expect(page).toHaveURL(/\/ogretmen\/profil$/);
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Hoş geldiniz Ayşe');
    await expect(page.getByText('Branş öğretmeni')).toBeVisible();
    await expect(page.locator('label.onboarding-kind__card', { hasText: 'Sınıf öğretmeni' })).toBeVisible();
    await expect(page.locator('input[name="exam_targets[]"][value="tyt"]')).toBeEnabled();
    await expect(page.getByText('Lise (9–12) ve TYT/AYT içerikleri yakında ekleniyor')).toBeVisible();

    await page.locator('#teacher-province').selectOption({ label: 'İstanbul' });
    await page.locator('#teacher-district').selectOption({ label: 'Kadıköy' });
    await page.locator('#teacher-search').fill('ata');
    await expect(page.locator('.school-picker__option[data-school-id]', { hasText: 'Kadıköy Atatürk Ortaokulu' })).toBeVisible();
    await assertLayout(page);
    await capture(page, info, `gorev78-ogretmen-ilk-giris-${viewport.name}.png`);
  }

  await page.locator('.school-picker__option[data-school-id]', { hasText: 'Kadıköy Atatürk Ortaokulu' }).click();
  const subject = page.locator('input[name="subjects[]"]').first();
  await subject.check({ force: true });
  await page.locator('input[name="grade_levels[]"][value="7"]:not([disabled])').check({ force: true });
  await page.locator('input[name="exam_targets[]"][value="lgs"]').check({ force: true });
  await page.getByRole('button', { name: /Devam et/ }).click();
  await expect(page).toHaveURL(/\/calisma-alani$/);
  await page.goto('/ogretmen/profil');
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Mesleki profil');
  await expect(page.getByTestId('school-picker')).toBeVisible();
  await assertClean(page);
});

test('Görev 78 school search requires a signed-in user', async ({ page }) => {
  const response = await page.request.get('/okullar/ara?q=ata', { maxRedirects: 0 });
  expect([302, 401, 403]).toContain(response.status());
});
