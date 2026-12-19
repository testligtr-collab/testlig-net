import { expect, test, type Page, type TestInfo } from '@playwright/test';
import path from 'node:path';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot, watch } from './support';

const VIEWPORTS = [
  { name: '1440', width: 1440, height: 900 },
  { name: '390', width: 390, height: 844 },
] as const;

const FORBIDDEN_VISIBLE_TEXT = [
  'salt okunur',
  'envanter',
  'kayıt durumu',
  'platform kapsamı',
  'kod varsayılanı',
  'sürüm 0',
  'UTC',
  '503',
  'migration',
  'yer tutucu',
  'bu ekranda yoktur',
  'depoya bağlanmaz',
];

async function assertNoHorizontalOverflow(page: Page, label: string): Promise<void> {
  const overflow = await page.evaluate(() => {
    const doc = document.documentElement;
    return { scroll: Math.max(doc.scrollWidth, document.body.scrollWidth), client: doc.clientWidth };
  });
  expect(overflow.scroll, `${label}: horizontal overflow`).toBeLessThanOrEqual(overflow.client + 1);
}

function assertForbiddenText(text: string, label: string): void {
  for (const word of FORBIDDEN_VISIBLE_TEXT) {
    // Fixture slugs like br_pay_live_5034 must not trip the HTTP 503 page check.
    if (word === '503') {
      expect(text, `${label}: forbidden visible text "${word}"`).not.toMatch(/\b503\b/);
      continue;
    }
    expect(text, `${label}: forbidden visible text "${word}"`).not.toContain(word);
  }
}

async function assertPlainText(page: Page, label: string): Promise<void> {
  const text = await page.locator('.panel-content').innerText();
  assertForbiddenText(text, label);
}

async function fullPageShot(page: Page, info: TestInfo, name: string): Promise<void> {
  const file = path.join('artifacts', 'screenshots', name);
  await page.screenshot({ path: file, fullPage: true });
  await info.attach(name, { path: file, contentType: 'image/png' });
}

test('admin UI kit: paket listesi, paket ayrıntısı ve platform ayarları temiz görünür', async ({ page }, info) => {
  test.setTimeout(240_000);
  const data = manifest();

  installVideoAbort(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await watch(page);
  await login(page, data.users.superadmin);

  for (const viewport of VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });

    // 1) Paketler listesi
    await page.goto('/yonetim/paketler');
    await expect(page.getByRole('heading', { level: 1, name: 'Paketler' })).toBeVisible();
    await expect(page.locator('.panel-topbar nav.aui-crumb')).toBeVisible();
    await expect(page.locator('.panel-content .aui-crumb')).toHaveCount(0);
    await expect(page.getByTestId('packages-stat-total')).toBeVisible();
    await expect(page.locator('.aui-btn--create')).toHaveCount(1);
    await expect(page.locator('.aui-btn--create')).toHaveText('+ Yeni paket');
    await assertPlainText(page, `paketler ${viewport.name}`);
    await assertNoHorizontalOverflow(page, `paketler ${viewport.name}`);
    await assertLayout(page);
    await shot(page, info, 'superadmin', 'admin-ui-kit-paketler', viewport.name);
    await fullPageShot(page, info, `superadmin-admin-ui-kit-paketler-full-${viewport.name}.png`);

    // 2) Paket ayrıntısı
    const href = await page.locator('a.aui-table__title[href^="/yonetim/paketler/"]').first().getAttribute('href');
    expect(href, 'seeded package detail link').not.toBeNull();
    await page.goto(href ?? '/yonetim/paketler');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(page.locator('a.aui-back[href="/yonetim/paketler"]')).toBeVisible();
    await expect(page.locator('details.aui-tech')).not.toHaveAttribute('open', /.*/);
    await assertPlainText(page, `paket ayrıntısı ${viewport.name}`);
    await assertNoHorizontalOverflow(page, `paket ayrıntısı ${viewport.name}`);
    await assertLayout(page);
    await shot(page, info, 'superadmin', 'admin-ui-kit-paket-detay', viewport.name);
    await fullPageShot(page, info, `superadmin-admin-ui-kit-paket-detay-full-${viewport.name}.png`);

    // 3) Platform ayarları (beş sekme)
    for (const tab of ['bakim', 'duyuru', 'ozellikler', 'depolama', 'guvenlik'] as const) {
      await page.goto(`/yonetim/bolum/ayarlar?sekme=${tab}`);
      await expect(page.getByRole('heading', { level: 1, name: 'Platform ayarları' })).toBeVisible();
      await expect(page.locator(`#aui-tab-${tab}`)).toHaveAttribute('aria-current', 'page');
      await expect(page.locator('.aui-tabs a[aria-current="page"]')).toHaveCount(1);
      await expect(page.locator('form.aui-split__main form')).toHaveCount(0);
      if (tab === 'depolama') {
        await expect(page.getByRole('heading', { name: 'Yeni dosyalar nereye kaydedilsin?' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Kayıtlı dosyalar' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Bunny.net bağlantı bilgileri' })).toBeVisible();
        await expect(page.locator('input[name="access_key"]')).toHaveValue('');
        await expect(page.locator('input[name="secret_access_key"]')).toHaveValue('');
        await expect(page.getByRole('button', { name: 'Bağlantıyı test et' })).toHaveCount(3);
      }
      if (tab === 'guvenlik') {
        await expect(page.getByRole('heading', { name: 'Robot doğrulaması (Cloudflare Turnstile)' })).toBeVisible();
        await expect(page.locator('input[name="secret_key"]')).toHaveValue('');
      }
      await assertPlainText(page, `ayarlar ${tab} ${viewport.name}`);
      await assertNoHorizontalOverflow(page, `ayarlar ${tab} ${viewport.name}`);
      await assertLayout(page);
      await shot(page, info, 'superadmin', `admin-ui-kit-ayarlar-${tab}`, viewport.name);
    }
    await fullPageShot(page, info, `superadmin-admin-ui-kit-ayarlar-full-${viewport.name}.png`);
  }

  // Sekme bağlantısı sayfayı yeniden yüklemeden geçiş yapar ve tek form korunur.
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/yonetim/bolum/ayarlar?sekme=bakim');
  await page.locator('#aui-tab-ozellikler').click();
  await expect(page.locator('#ayar-ozellikler')).toBeVisible();
  await expect(page.locator('#ayar-bakim')).toBeHidden();
  await expect(page.locator('#aui-tab-ozellikler')).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('form.aui-split__main')).toHaveCount(1);

  await assertClean(page);
});
