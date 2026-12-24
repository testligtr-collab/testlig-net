import { expect, test } from '@playwright/test';
import { assertClean, assertLayout, login, manifest, watch } from './support';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

test('student catalog player ignores a forged result message', async ({ page }) => {
  test.setTimeout(240_000);
  await watch(page);
  const data = manifest();
  await login(page, data.users.student);

  for (const viewport of VIEWPORTS) {
    await page.setViewportSize(viewport);
    await page.goto('/ogrenci/oyunlar');
    await assertLayout(page);
    await expect(page.getByRole('heading', { level: 1, name: 'Oyunlar' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Başla' }).first()).toBeVisible();
    await page.goto('/ogrenci/simulasyonlar');
    await assertLayout(page);
    await expect(page.getByRole('heading', { level: 1, name: 'Simülasyonlar' })).toBeVisible();
  }

  await page.setViewportSize({ width: 1280, height: 900 });
  const playResponse = page.waitForResponse((response) => response.url().includes(`${data.paths.interactiveGame}/oynat`) && response.ok());
  await page.goto(data.paths.interactiveGame);
  await assertLayout(page);
  const frame = page.locator('[data-interactive-frame]');
  await expect(frame).toHaveAttribute('sandbox', 'allow-scripts allow-top-navigation-by-user-activation');
  await expect(frame).not.toHaveAttribute('sandbox', /allow-same-origin/);
  const play = await playResponse;
  expect(play.headers()['content-security-policy'] ?? '').toContain('sandbox allow-scripts');
  expect(play.headers()['x-content-type-options'] ?? '').toBe('nosniff');

  await page.evaluate(() => {
    window.postMessage({
      type: 'testlig:game-result',
      game: 'balon',
      score: 99,
      correct: 9,
      wrong: 0,
      durationSec: 12,
      bestStreak: 4,
    }, '*');
  });
  await page.waitForTimeout(400);
  await expect(page.locator('[data-interactive-status]')).toBeHidden();

  await page.goto('/ogrenci/oyunlar');
  await expect(page.getByText('Henüz kayıtlı sonuç yok.')).toBeVisible();
  await expect(page.getByText('99 puan')).toHaveCount(0);
  await assertClean(page);
});

test('admin games list keeps a sandbox preview without same-origin', async ({ page }) => {
  await watch(page);
  const data = manifest();
  await login(page, data.users.superadmin);
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/yonetim/bolum/oyunlar');
  await assertLayout(page);
  await expect(page.getByRole('heading', { level: 1, name: 'Oyunlar' })).toBeVisible();
  const preview = page.locator('iframe.aui-interactive-preview').first();
  await expect(preview).toHaveAttribute('sandbox', 'allow-scripts allow-top-navigation-by-user-activation');
  await expect(preview).not.toHaveAttribute('sandbox', /allow-same-origin/);
  await assertClean(page);
});

test('guest can open the published guest catalog without saving', async ({ page }) => {
  await watch(page);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/oyunlar');
  await assertLayout(page);
  await expect(page.getByRole('heading', { level: 1, name: 'Oyunlar' })).toBeVisible();
  await expect(page.getByText('Sonuçlar kaydedilmez')).toBeVisible();
  await assertClean(page);
});
