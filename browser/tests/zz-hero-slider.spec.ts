import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot } from './support';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const SLIDE_ONE_TITLE = 'Vitrin birinci slayt basligi burada';
const SLIDE_TWO_TITLE = 'Vitrin ikinci slayt basligi burada';
const LONG_TITLE = 'Cok uzun bir vitrin basligi olarak tasarlanmis kapsamli duyuru metni burada yer alir';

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

async function resetHeroIfNeeded(page: Page, watcher: ReturnType<typeof watchExpectedHttpStatus>): Promise<void> {
  await page.goto('/yonetim/bolum/vitrin');
  const resetButton = page.getByRole('button', { name: 'Varsayılan Hero\'ya dön' });
  if (await resetButton.count() === 0) {
    return;
  }
  watcher.arm('/yonetim/bolum/vitrin/sifirla', 'POST', 303);
  await resetButton.click();
  await page.getByRole('dialog', { name: 'İşlemi onayla' }).getByRole('button', { name: 'Onayla' }).click();
  await expect(page.locator('.admin-flash--success')).toBeVisible();
  watcher.assertIdle();
  await expect(page.getByTestId('hero-slider-layout-state')).toContainText('Kod varsayılanı etkin');
  await expect(page.getByTestId('hero-slider-version')).toHaveText('0');
}

test('M29-cms Hero vitrini: default -> two slides reorder/save -> visitor slider -> single slide -> reset', async ({ browser }, info: TestInfo) => {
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
    await resetHeroIfNeeded(saPage, saWatcher);

    // Anonymous route protection and role denial are bound to the exact URL.
    const anonResponse = await anonPage.goto('/yonetim/bolum/vitrin');
    expect(new URL(anonPage.url()).pathname).toBe('/giris');
    expect(anonResponse?.status()).toBeLessThan(400);

    await login(adminPage, data.users.admin);
    const adminResponse = await adminPage.goto('/yonetim/bolum/vitrin');
    expect(adminResponse?.status()).toBe(403);

    // Step 1: no record -> the visitor sees the code default hero at both viewports.
    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.goto('/');
      await expect(anonPage.locator('section.hp-hero')).toHaveCount(1);
      await expect(anonPage.locator('.hp-hero--slides')).toHaveCount(0);
      await expect(anonPage.locator('section.hp-hero h1')).toContainText('Öğrenmek için');
      await expect(anonPage.locator('section.hp-hero a[href="/kayit"]')).toHaveCount(1);
      await expect(anonPage.locator('section.hp-hero a[href="#icerikler"]')).toHaveCount(1);
      await assertLayout(anonPage);
    }
    await shot(anonPage, info, 'anon', 'home-default-hero', '1280');

    // Step 2: SuperAdmin prepares two slides, reorders them, and saves once.
    await saPage.goto('/yonetim/bolum/vitrin');
    await expect(saPage.getByTestId('hero-slider-layout-state')).toContainText('Kod varsayılanı etkin');
    await expect(saPage.getByTestId('hero-slider-version')).toHaveText('0');
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'hero-slider-form-empty', '1280');

    const rows = saPage.locator('[data-testid^="hero-slide-row-"], .admin-hero-slider-list > li');
    await expect(rows).toHaveCount(1);

    const firstRow = rows.nth(0);
    await firstRow.locator('[data-field="title"]').fill(SLIDE_ONE_TITLE);
    await firstRow.locator('[data-field="lead"]').fill('Birinci slayt aciklama metni.');
    await firstRow.locator('[data-field="image"]').selectOption('hero-students');
    await firstRow.locator('[data-field="button_target"]').selectOption('register');

    await saPage.getByRole('button', { name: 'Slayt ekle' }).click();
    await expect(rows).toHaveCount(2);
    const secondRow = rows.nth(1);
    await secondRow.locator('[data-field="title"]').fill(SLIDE_TWO_TITLE);
    await secondRow.locator('[data-field="lead"]').fill('Ikinci slayt aciklama metni.');
    await secondRow.locator('[data-field="image"]').selectOption('hero-world-clean');
    await secondRow.locator('[data-field="button_target"]').selectOption('anchor-icerikler');
    await secondRow.locator('[data-field="button_label"]').fill('İçeriğe göz at');

    // Reorder before the single save: the second slide becomes the opener.
    await secondRow.getByRole('button', { name: 'Yukarı taşı' }).click();
    await expect(rows.nth(0).locator('[data-field="title"]')).toHaveValue(SLIDE_TWO_TITLE);

    saWatcher.arm('/yonetim/bolum/vitrin', 'POST', 303);
    await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('hero-slider-layout-state')).toContainText('Özel vitrin etkin');
    await expect(saPage.getByTestId('hero-slider-version')).toHaveText('1');
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'hero-slider-form-saved', '1280');

    await saPage.setViewportSize({ width: 390, height: 844 });
    await saPage.goto('/yonetim/bolum/vitrin');
    await expect(saPage.locator('.admin-hero-slider-list > li')).toHaveCount(2);
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'hero-slider-form-saved', '390');
    await saPage.setViewportSize({ width: 1280, height: 900 });

    // Step 3: the anonymous visitor gets the saved order and can switch slides.
    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.goto('/');

      const slides = anonPage.locator('.hp-hero--slides .hp-hero__slide');
      await expect(slides).toHaveCount(2);
      await expect(slides.nth(0)).toBeVisible();
      await expect(slides.nth(0)).toContainText(SLIDE_TWO_TITLE);
      await expect(slides.nth(1)).toBeHidden();
      await expect(anonPage.locator('.hp-hero__position')).toHaveText('Slayt 1 / 2');

      const firstCta = slides.nth(0).locator('a');
      await expect(firstCta).toHaveAttribute('href', '#icerikler');
      await expect(firstCta).toHaveText(/İçeriğe göz at/);

      // Hidden slide links must stay out of the tab order.
      const hiddenFocus = await anonPage.evaluate(() => {
        const hiddenSlide = document.querySelectorAll('.hp-hero__slide')[1];
        const link = hiddenSlide?.querySelector('a');
        if (!(link instanceof HTMLElement)) return 'missing';
        link.focus();
        return document.activeElement === link ? 'focused' : 'not-focused';
      });
      expect(hiddenFocus).toBe('not-focused');

      // Switching keeps keyboard focus on the control that was used.
      const nextButton = anonPage.getByRole('button', { name: 'Sonraki slayt' });
      await nextButton.focus();
      await anonPage.keyboard.press('Enter');
      await expect(slides.nth(1)).toBeVisible();
      await expect(slides.nth(0)).toBeHidden();
      await expect(anonPage.locator('.hp-hero__position')).toHaveText('Slayt 2 / 2');
      await expect(nextButton).toBeFocused();
      await expect(slides.nth(1).locator('a')).toHaveAttribute('href', '/kayit');

      await anonPage.getByRole('button', { name: '1. slayda git' }).click();
      await expect(slides.nth(0)).toBeVisible();
      await expect(anonPage.locator('.hp-hero__position')).toHaveText('Slayt 1 / 2');

      await assertLayout(anonPage);
      await shot(anonPage, info, 'anon', 'home-hero-slider', viewport.name);
    }

    // Step 4: with JavaScript disabled the first slide and its button still work.
    const noJsCtx = await browser.newContext({ javaScriptEnabled: false });
    const noJsPage = await noJsCtx.newPage();
    await noJsPage.setViewportSize({ width: 390, height: 844 });
    await noJsPage.goto('/');
    const noJsSlides = noJsPage.locator('.hp-hero--slides .hp-hero__slide');
    await expect(noJsSlides).toHaveCount(2);
    await expect(noJsSlides.nth(0)).toBeVisible();
    await expect(noJsSlides.nth(0)).toContainText(SLIDE_TWO_TITLE);
    await expect(noJsSlides.nth(0).locator('a')).toHaveAttribute('href', '#icerikler');
    await expect(noJsPage.locator('.hp-hero__controls')).toBeHidden();
    await noJsCtx.close();

    // Step 5: a single slide renders without controls, and a long title wraps at 390px.
    await saPage.goto('/yonetim/bolum/vitrin');
    const editRows = saPage.locator('.admin-hero-slider-list > li');
    await expect(editRows).toHaveCount(2);
    await editRows.nth(0).locator('[data-field="title"]').fill(LONG_TITLE);
    await editRows.nth(1).getByRole('button', { name: 'Kaldır' }).click();
    await expect(editRows).toHaveCount(1);

    saWatcher.arm('/yonetim/bolum/vitrin', 'POST', 303);
    await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('hero-slider-version')).toHaveText('2');

    await anonPage.setViewportSize({ width: 390, height: 844 });
    await anonPage.goto('/');
    await expect(anonPage.locator('.hp-hero--slides .hp-hero__slide')).toHaveCount(1);
    await expect(anonPage.locator('.hp-hero__controls')).toHaveCount(0);
    await expect(anonPage.locator('.hp-hero--slides h1')).toContainText('Cok uzun bir vitrin basligi');
    await assertLayout(anonPage);
    await shot(anonPage, info, 'anon', 'home-hero-single', '390');

    // Step 6: reset returns the default hero for the next anonymous request.
    await resetHeroIfNeeded(saPage, saWatcher);
    restored = true;

    await anonPage.setViewportSize({ width: 1280, height: 900 });
    await anonPage.goto('/');
    await expect(anonPage.locator('.hp-hero--slides')).toHaveCount(0);
    await expect(anonPage.locator('section.hp-hero h1')).toContainText('Öğrenmek için');
    await expect(anonPage.locator('section.hp-hero img[src="/images/homepage-preview/hero-world-clean.png"]')).toHaveCount(1);
    await assertLayout(anonPage);
    await shot(anonPage, info, 'anon', 'home-default-hero-restored', '1280');

    await assertClean(anonPage);
    await assertClean(saPage);
  } finally {
    if (!restored) {
      try {
        await resetHeroIfNeeded(saPage, saWatcher);
      } catch {
        // Best-effort cleanup only; the failing assertion above stays primary.
      }
    }
    await anonCtx.close();
    await saCtx.close();
    await adminCtx.close();
  }
});
