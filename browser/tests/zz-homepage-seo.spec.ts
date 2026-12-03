import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot } from './support';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const DEFAULT_TITLE = 'Testlig — Öğrenmek için ihtiyacın olan her şey burada';
const CUSTOM_TITLE = 'Ozel arama basligi burada yer alir';
const CUSTOM_DESCRIPTION = 'Ozel meta aciklamasi: dersler ve testler tek alanda.';
const SOCIAL_TITLE = 'Paylasim icin ozel baslik burada';
const LONG_DESCRIPTION = 'Cok uzun bir meta aciklama metni olarak tasarlanmis kapsamli duyuru burada yer alir ve dar ekranda da tasmasiz sarilir.';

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

async function resetSeoIfNeeded(page: Page, watcher: ReturnType<typeof watchExpectedHttpStatus>): Promise<void> {
  await page.goto('/yonetim/bolum/seo');
  const resetButton = page.getByRole('button', { name: 'Varsayılanlara dön' });
  if (await resetButton.count() === 0) {
    return;
  }
  watcher.arm('/yonetim/bolum/seo/sifirla', 'POST', 303);
  await resetButton.click();
  await page.getByRole('dialog', { name: 'İşlemi onayla' }).getByRole('button', { name: 'Onayla' }).click();
  await expect(page.locator('.admin-flash--success')).toBeVisible();
  watcher.assertIdle();
  await expect(page.getByTestId('seo-settings-state')).toContainText('Kod varsayılanı etkin');
  await expect(page.getByTestId('seo-version')).toHaveText('0');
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
      ogTitleCount: document.querySelectorAll('meta[property="og:title"]').length,
      ogDescription: content('meta[property="og:description"]'),
      ogImage: content('meta[property="og:image"]'),
      ogImageCount: document.querySelectorAll('meta[property="og:image"]').length,
      twitterCard: content('meta[name="twitter:card"]'),
      heroH1: document.querySelector('section.hp-hero h1')?.textContent?.trim() ?? null,
    };
  });
}

test('M28-seo Ana sayfa SEO: default -> save -> visitor metadata -> invalid -> reset', async ({ browser }, info: TestInfo) => {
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

  let restored = false;

  try {
    await login(saPage, data.users.superadmin);
    await saPage.setViewportSize({ width: 1280, height: 900 });
    await resetSeoIfNeeded(saPage, saWatcher);

    // Anonymous route protection and role denial are bound to the exact URL.
    const anonResponse = await anonPage.goto('/yonetim/bolum/seo');
    expect(new URL(anonPage.url()).pathname).toBe('/giris');
    expect(anonResponse?.status()).toBeLessThan(400);

    await login(adminPage, data.users.admin);
    const adminResponse = await adminPage.goto('/yonetim/bolum/seo');
    expect(adminResponse?.status()).toBe(403);

    // Step 1: no record -> the visitor sees today's default metadata at both viewports.
    let catalogOgTitle: string | null = null;
    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.goto('/');
      const meta = await headMeta(anonPage);
      expect(meta.title).toBe(DEFAULT_TITLE);
      expect(meta.titleCount).toBe(1);
      expect(meta.descriptionCount).toBe(1);
      expect(meta.ogTitle).toBe(DEFAULT_TITLE);
      expect(meta.ogTitleCount).toBe(1);
      expect(meta.ogImage).toContain('/images/homepage-preview/hero-world-clean.png');
      expect(meta.ogImageCount).toBe(1);
      expect(meta.twitterCard).toBe('summary_large_image');
      expect(meta.heroH1).toContain('Öğrenmek için');

      const imageResponse = await anonPage.request.get(String(meta.ogImage));
      expect(imageResponse.status(), 'default social image must be publicly reachable').toBe(200);

      await assertLayout(anonPage);
    }
    await anonPage.goto('/dersler');
    catalogOgTitle = await anonPage.evaluate(
      () => document.querySelector('meta[property="og:title"]')?.getAttribute('content') ?? null,
    );
    expect(catalogOgTitle).toBeTruthy();

    // Step 2: SuperAdmin edits the search fields, picks a registered image, saves once.
    await saPage.goto('/yonetim');
    await expect(saPage.locator('#panel-sidebar a[href="/yonetim/bolum/seo"]')).toHaveCount(1);
    await saPage.goto('/yonetim/bolum/seo');
    await expect(saPage.getByTestId('seo-settings-state')).toContainText('Kod varsayılanı etkin');
    await expect(saPage.getByTestId('seo-version')).toHaveText('0');
    await expect(saPage.getByTestId('preview-search-title')).toHaveText(DEFAULT_TITLE);
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'seo-form-default', '1280');

    await saPage.locator('[name="seo_title"]').fill(CUSTOM_TITLE);
    await saPage.locator('[name="seo_description"]').fill(CUSTOM_DESCRIPTION);
    await saPage.locator('[name="seo_social_image"]').selectOption('hero-students');

    saWatcher.arm('/yonetim/bolum/seo', 'POST', 303);
    await saPage.getByRole('button', { name: 'SEO bilgilerini kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('seo-settings-state')).toContainText('Özel SEO bilgileri etkin');
    await expect(saPage.getByTestId('seo-version')).toHaveText('1');
    // Empty social fields resolve from the search fields in the live preview.
    await expect(saPage.getByTestId('preview-social-title')).toHaveText(CUSTOM_TITLE);
    await expect(saPage.getByTestId('preview-social-description')).toHaveText(CUSTOM_DESCRIPTION);
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'seo-form-saved', '1280');

    await saPage.setViewportSize({ width: 390, height: 844 });
    await saPage.goto('/yonetim/bolum/seo');
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'seo-form-saved', '390');
    await saPage.setViewportSize({ width: 1280, height: 900 });

    // Step 3: the anonymous visitor resolves the saved record; the social image
    // URL works and neither the hero H1 nor the catalog metadata moved.
    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.goto('/');
      const meta = await headMeta(anonPage);
      expect(meta.title).toBe(CUSTOM_TITLE);
      expect(meta.titleCount).toBe(1);
      expect(meta.description).toBe(CUSTOM_DESCRIPTION);
      expect(meta.descriptionCount).toBe(1);
      expect(meta.ogTitle).toBe(CUSTOM_TITLE);
      expect(meta.ogDescription).toBe(CUSTOM_DESCRIPTION);
      expect(meta.ogImage).toContain('/images/homepage-preview/hero-students.png');
      expect(meta.heroH1).toContain('Öğrenmek için');

      const imageResponse = await anonPage.request.get(String(meta.ogImage));
      expect(imageResponse.status(), 'saved social image must be publicly reachable').toBe(200);

      await assertLayout(anonPage);
      await shot(anonPage, info, 'anon', 'home-seo-custom', viewport.name);
    }
    await anonPage.goto('/dersler');
    const catalogAfter = await anonPage.evaluate(
      () => document.querySelector('meta[property="og:title"]')?.getAttribute('content') ?? null,
    );
    expect(catalogAfter).toBe(catalogOgTitle);

    // Step 4: a dedicated social title wins over the search fallback, and an
    // HTML-bearing field is rejected without touching the visitor output.
    await saPage.goto('/yonetim/bolum/seo');
    await saPage.locator('[name="seo_social_title"]').fill(SOCIAL_TITLE);
    await saPage.locator('[name="seo_description"]').fill(LONG_DESCRIPTION);

    saWatcher.arm('/yonetim/bolum/seo', 'POST', 303);
    await saPage.getByRole('button', { name: 'SEO bilgilerini kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('seo-version')).toHaveText('2');

    await anonPage.setViewportSize({ width: 1280, height: 900 });
    await anonPage.goto('/');
    const socialMeta = await headMeta(anonPage);
    expect(socialMeta.title).toBe(CUSTOM_TITLE);
    expect(socialMeta.ogTitle).toBe(SOCIAL_TITLE);
    expect(socialMeta.description).toBe(LONG_DESCRIPTION);
    expect(socialMeta.ogDescription).toBe(LONG_DESCRIPTION);

    await saPage.locator('[name="seo_description"]').fill('<script>alert(1)</script>');
    saWatcher.arm('/yonetim/bolum/seo', 'POST', 422);
    await saPage.getByRole('button', { name: 'SEO bilgilerini kaydet' }).click();
    await expect(saPage.getByTestId('seo-error')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('seo-version')).toHaveText('2');

    await anonPage.goto('/');
    const afterInvalid = await headMeta(anonPage);
    expect(afterInvalid.title).toBe(CUSTOM_TITLE);
    expect(afterInvalid.ogTitle).toBe(SOCIAL_TITLE);

    // Step 5: reset returns today's defaults for the next anonymous request.
    await resetSeoIfNeeded(saPage, saWatcher);
    restored = true;

    await anonPage.goto('/');
    const restoredMeta = await headMeta(anonPage);
    expect(restoredMeta.title).toBe(DEFAULT_TITLE);
    expect(restoredMeta.ogTitle).toBe(DEFAULT_TITLE);
    expect(restoredMeta.ogImage).toContain('/images/homepage-preview/hero-world-clean.png');
    expect(restoredMeta.heroH1).toContain('Öğrenmek için');
    await assertLayout(anonPage);
    await shot(anonPage, info, 'anon', 'home-seo-restored', '1280');

    await assertClean(anonPage);
    await assertClean(saPage);
  } finally {
    if (!restored) {
      try {
        await resetSeoIfNeeded(saPage, saWatcher);
      } catch {
        // Best-effort cleanup only; the failing assertion above stays primary.
      }
    }
    await anonCtx.close();
    await saCtx.close();
    await adminCtx.close();
  }
});
