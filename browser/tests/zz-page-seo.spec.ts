import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot } from './support';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const PAGE_TITLE = 'Sentetik SEO Sayfasi denemesi';
const PAGE_SLUG = 'sentetik-seo-sayfasi';
const PAGE_SUMMARY = 'Sayfa bazli SEO zinciri icin sentetik ozet metni.';
const VISITOR_PATH = `/sayfalar/${PAGE_SLUG}`;
const CUSTOM_SEO_TITLE = 'Ozel arama basligi sayfa icin burada';
const CUSTOM_SEO_DESCRIPTION = 'Ozel meta aciklamasi bu sayfa icin burada yer alir.';

function watchExpectedHttpStatus(page: Page) {
  let pending: { path: string; method: string; status: number } | null = null;
  page.on('response', (response) => {
    if (!pending) return;
    const url = new URL(response.url());
    if (url.pathname === pending.path && response.request().method() === pending.method) {
      expect(response.status(), `${pending.method} ${pending.path}`).toBe(pending.status);
      pending = null;
    }
  });

  return {
    arm: (expectedPath: string, expectedMethod: 'GET' | 'POST', status: number) => {
      pending = { path: expectedPath, method: expectedMethod, status };
    },
    assertIdle: () => expect(pending, 'armed expected HTTP status must have been observed').toBeNull(),
  };
}

async function headMeta(page: Page) {
  return page.evaluate(() => {
    const content = (selector: string) => document.querySelector(selector)?.getAttribute('content') ?? null;
    return {
      title: document.title,
      titleCount: document.querySelectorAll('title').length,
      description: content('meta[name="description"]'),
      descriptionCount: document.querySelectorAll('meta[name="description"]').length,
      ogTitle: content('meta[property="og:title"]'),
      ogDescription: content('meta[property="og:description"]'),
      h1: document.querySelector('h1')?.textContent?.trim() ?? null,
    };
  });
}

test('M28-seo Sayfa SEO: baseline -> menu label -> custom SEO -> invalid -> clear -> defaults', async ({ browser }, info: TestInfo) => {
  test.setTimeout(240_000);
  const data = manifest();

  const anonCtx = await browser.newContext();
  const anonPage = await anonCtx.newPage();
  installVideoAbort(anonPage);

  const saCtx = await browser.newContext();
  const saPage = await saCtx.newPage();
  installVideoAbort(saPage);
  const saWatcher = watchExpectedHttpStatus(saPage);

  const adminCtx = await browser.newContext();
  const adminPage = await adminCtx.newPage();
  installVideoAbort(adminPage);

  let adminDetailPath = '';

  try {
    await login(saPage, data.users.superadmin);
    await saPage.setViewportSize({ width: 1280, height: 900 });

    // Anonymous and non-SuperAdmin roles stay outside the Sayfalar screens.
    const anonResponse = await anonPage.goto('/yonetim/bolum/sayfalar');
    expect(new URL(anonPage.url()).pathname).toBe('/giris');
    expect(anonResponse?.status()).toBeLessThan(400);

    await login(adminPage, data.users.admin);
    const adminResponse = await adminPage.goto('/yonetim/bolum/sayfalar');
    expect(adminResponse?.status()).toBe(403);

    // Step 1: create a page with empty SEO fields and publish it.
    await saPage.goto('/yonetim/bolum/sayfalar/yeni');
    await saPage.getByLabel('Başlık', { exact: true }).fill(PAGE_TITLE);
    await saPage.getByLabel('Sayfa adresi', { exact: true }).fill(PAGE_SLUG);
    await saPage.getByLabel('Kısa özet', { exact: true }).fill(PAGE_SUMMARY);
    await saPage.getByLabel('Sayfa metni', { exact: true }).fill('Sayfa bazli SEO denemesi icin sentetik govde metni.');
    await expect(saPage.getByTestId('page-seo-title')).toHaveValue('');
    await expect(saPage.getByTestId('page-seo-description')).toHaveValue('');
    await expect(saPage.locator('#page-seo-title-help')).toContainText('Boş bırakılırsa sayfa başlığı kullanılır');

    saWatcher.arm('/yonetim/bolum/sayfalar', 'POST', 303);
    await saPage.getByRole('button', { name: 'Taslağı kaydet' }).click();
    await expect(saPage).toHaveURL(/\/yonetim\/bolum\/sayfalar\/[0-9a-f-]+$/);
    saWatcher.assertIdle();
    adminDetailPath = new URL(saPage.url()).pathname;
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Taslak');

    saWatcher.arm(`${adminDetailPath}/yayimla`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Yayımla', exact: true }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayında');
    saWatcher.assertIdle();

    // The anonymous visitor sees the baseline metadata (page title + summary).
    await anonPage.setViewportSize({ width: 1280, height: 900 });
    await anonPage.goto(VISITOR_PATH);
    const baseline = await headMeta(anonPage);
    expect(baseline.title).toBe(`${PAGE_TITLE} — Testlig`);
    expect(baseline.titleCount).toBe(1);
    expect(baseline.description).toBe(PAGE_SUMMARY);
    expect(baseline.descriptionCount).toBe(1);
    expect(baseline.ogTitle).toBe(`${PAGE_TITLE} — Testlig`);
    expect(baseline.ogDescription).toBe(PAGE_SUMMARY);
    expect(baseline.h1).toBe(PAGE_TITLE);
    await shot(anonPage, info, 'anon', 'page-seo-baseline', '1280');

    // Step 2: link the page into the header menu; the label comes from the page title.
    await saPage.goto('/yonetim/bolum/menu-footer');
    const headerPicker = saPage.locator('[data-testid="menu-footer-page-add-header"] select');
    const pageKey = await headerPicker.locator('option', { hasText: PAGE_TITLE }).getAttribute('value');
    expect(pageKey).toMatch(/^page:[0-9a-f-]+$/);
    await headerPicker.selectOption(pageKey!);
    await saPage.locator('[data-testid="menu-footer-page-add-header"]').getByRole('button', { name: 'Sayfayı ekle' }).click();
    await expect(saPage.getByTestId(`menu-footer-row-${pageKey}`)).toBeVisible();
    await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();

    await anonPage.goto('/');
    const menuLink = anonPage.locator(`header a[href="${VISITOR_PATH}"]`).first();
    await expect(menuLink).toHaveText(PAGE_TITLE);

    // Step 3: unpublish, set both SEO fields, republish under the same slug.
    await saPage.goto(adminDetailPath);
    saWatcher.arm(`${adminDetailPath}/kaldir`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Yayından kaldır' }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayından kaldırıldı');
    saWatcher.assertIdle();

    // Layout checks run before filling so the reload cannot discard the input.
    await saPage.setViewportSize({ width: 390, height: 844 });
    await saPage.goto(`${adminDetailPath}/duzenle`);
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'page-seo-form-empty', '390');
    await saPage.setViewportSize({ width: 1280, height: 900 });

    await saPage.goto(`${adminDetailPath}/duzenle`);
    await saPage.getByLabel('Arama başlığı', { exact: true }).fill(CUSTOM_SEO_TITLE);
    await saPage.getByLabel('Meta açıklaması', { exact: true }).fill(CUSTOM_SEO_DESCRIPTION);
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'page-seo-form-filled', '1280');

    saWatcher.arm(adminDetailPath, 'POST', 303);
    await saPage.getByRole('button', { name: 'Değişiklikleri kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();

    saWatcher.arm(`${adminDetailPath}/yayimla`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Yayımla', exact: true }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayında');
    saWatcher.assertIdle();

    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.goto(VISITOR_PATH);
      const meta = await headMeta(anonPage);
      expect(meta.title).toBe(CUSTOM_SEO_TITLE);
      expect(meta.titleCount).toBe(1);
      expect(meta.description).toBe(CUSTOM_SEO_DESCRIPTION);
      expect(meta.descriptionCount).toBe(1);
      expect(meta.h1).toBe(PAGE_TITLE);
      // Empty Open Graph fields fall back to the resolved search fields.
      expect(meta.ogTitle).toBe(CUSTOM_SEO_TITLE);
      expect(meta.ogDescription).toBe(CUSTOM_SEO_DESCRIPTION);
      await assertLayout(anonPage);
      await shot(anonPage, info, 'anon', 'page-seo-custom', viewport.name);
    }

    // The header menu label still shows the page title, not the SEO title.
    await anonPage.setViewportSize({ width: 1280, height: 900 });
    await anonPage.goto('/');
    await expect(anonPage.locator(`header a[href="${VISITOR_PATH}"]`).first()).toHaveText(PAGE_TITLE);

    // Step 4: an HTML-bearing SEO value is rejected and the visitor output is unchanged.
    await saPage.goto(adminDetailPath);
    saWatcher.arm(`${adminDetailPath}/kaldir`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Yayından kaldır' }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayından kaldırıldı');
    saWatcher.assertIdle();

    await saPage.goto(`${adminDetailPath}/duzenle`);
    await saPage.getByLabel('Arama başlığı', { exact: true }).fill('<b>deneme</b>');
    saWatcher.arm(adminDetailPath, 'POST', 422);
    await saPage.getByRole('button', { name: 'Değişiklikleri kaydet' }).click();
    await expect(saPage.locator('[role="alert"]')).toBeVisible();
    saWatcher.assertIdle();

    saPage.goto(adminDetailPath);
    saWatcher.arm(`${adminDetailPath}/yayimla`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Yayımla', exact: true }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayında');
    saWatcher.assertIdle();

    await anonPage.goto(VISITOR_PATH);
    const afterInvalid = await headMeta(anonPage);
    expect(afterInvalid.title).toBe(CUSTOM_SEO_TITLE);
    expect(afterInvalid.description).toBe(CUSTOM_SEO_DESCRIPTION);
    expect(afterInvalid.ogTitle).toBe(CUSTOM_SEO_TITLE);
    expect(afterInvalid.ogDescription).toBe(CUSTOM_SEO_DESCRIPTION);

    // Step 5: clearing both fields returns the baseline metadata at the same URL.
    await saPage.goto(adminDetailPath);
    saWatcher.arm(`${adminDetailPath}/kaldir`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Yayından kaldır' }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayından kaldırıldı');
    saWatcher.assertIdle();

    await saPage.goto(`${adminDetailPath}/duzenle`);
    await saPage.getByLabel('Arama başlığı', { exact: true }).fill('');
    await saPage.getByLabel('Meta açıklaması', { exact: true }).fill('');
    saWatcher.arm(adminDetailPath, 'POST', 303);
    await saPage.getByRole('button', { name: 'Değişiklikleri kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();

    saWatcher.arm(`${adminDetailPath}/yayimla`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Yayımla', exact: true }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayında');
    saWatcher.assertIdle();

    await anonPage.goto(VISITOR_PATH);
    const cleared = await headMeta(anonPage);
    expect(cleared.title).toBe(`${PAGE_TITLE} — Testlig`);
    expect(cleared.description).toBe(PAGE_SUMMARY);
    expect(cleared.ogTitle).toBe(`${PAGE_TITLE} — Testlig`);
    expect(cleared.ogDescription).toBe(PAGE_SUMMARY);
    expect(cleared.h1).toBe(PAGE_TITLE);

    await assertClean(anonPage);
    await assertClean(saPage);
  } finally {
    // Leave nothing public behind: unpublish the page and restore menu defaults.
    try {
      if ('' !== adminDetailPath) {
        await saPage.goto(adminDetailPath);
      }
      const badge = saPage.locator('[data-testid="page-status-badge"]');
      if ((await badge.count()) > 0 && (await badge.textContent())?.includes('Yayında')) {
        await saPage.getByRole('button', { name: 'Yayından kaldır' }).click();
        await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayından kaldırıldı');
      }
    } catch {
      // best-effort cleanup only
    }
    try {
      await saPage.goto('/yonetim/bolum/menu-footer');
      await saPage.getByRole('button', { name: 'Varsayılan sırayı forma yükle' }).click();
      await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
      await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    } catch {
      // best-effort cleanup only; the failing assertion above stays primary
    }
    await anonCtx.close();
    await saCtx.close();
    await adminCtx.close();
  }
});
