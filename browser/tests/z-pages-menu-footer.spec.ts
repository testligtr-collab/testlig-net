import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot } from './support';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

async function assertNoHorizontalOverflow(page: Page, rootSelector: string): Promise<void> {
  const metrics = await page.evaluate((sel) => {
    const root = document.querySelector(sel);
    const view = document.documentElement.clientWidth;
    const wrappedIssues = Array.from(document.querySelectorAll(`${sel} a, ${sel} h3, ${sel} code`))
      .filter((node): node is HTMLElement => node instanceof HTMLElement)
      .map((node) => ({ text: node.textContent?.trim().slice(0, 40) ?? '', overflow: node.scrollWidth - node.clientWidth }))
      .filter((item) => item.overflow > 1);

    return {
      rootOverflow: root instanceof HTMLElement ? root.scrollWidth - view : 0,
      docOverflow: document.documentElement.scrollWidth - view,
      wrappedIssues,
    };
  }, rootSelector);
  expect(metrics.docOverflow, 'document overflow').toBeLessThanOrEqual(1);
  expect(metrics.rootOverflow, `root overflow ${rootSelector}`).toBeLessThanOrEqual(1);
  expect(metrics.wrappedIssues, `wrapped text overflow ${rootSelector}`).toEqual([]);
}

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

async function openMobileDrawer(page: Page) {
  const toggle = page.getByRole('button', { name: 'Menüyü aç veya kapat' });
  await expect(toggle).toBeVisible();
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await toggle.click();
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
  const drawer = page.locator('.mobile-drawer');
  await expect(drawer).toBeVisible();

  return { toggle, drawer };
}

test('M29-cms Sayfa bağlantıları: publish -> place in header/footer -> unpublish hides -> republish restores -> remove/reset', async ({ browser }, info: TestInfo) => {
  test.setTimeout(240_000);
  const data = manifest();
  const unbrokenToken = 'kesintisizbaglantietiketi'.repeat(3);
  const pageTitle = `Sentetik Menu Sayfasi ${unbrokenToken}`;
  const pageSlug = 'sentetik-menu-sayfasi';
  const visitorPath = `/sayfalar/${pageSlug}`;

  const anonCtx = await browser.newContext();
  const anonPage = await anonCtx.newPage();
  installVideoAbort(anonPage);
  const anonWatcher = watchExpectedHttpStatus(anonPage);

  const saCtx = await browser.newContext();
  const saPage = await saCtx.newPage();
  installVideoAbort(saPage);
  const saWatcher = watchExpectedHttpStatus(saPage);

  const adminCtx = await browser.newContext();
  const adminPage = await adminCtx.newPage();
  installVideoAbort(adminPage);
  const adminWatcher = watchExpectedHttpStatus(adminPage);

  let restored = false;

  try {
    await login(saPage, data.users.superadmin);
    await saPage.setViewportSize({ width: 1280, height: 900 });

    // A clean starting point regardless of suite order: load defaults into the form and save.
    await saPage.goto('/yonetim/bolum/menu-footer');
    await saPage.getByRole('button', { name: 'Varsayılan sırayı forma yükle' }).click();
    await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    await expect(saPage.getByTestId('menu-footer-layout-state')).toContainText('Kod varsayılanı etkin');

    // Step 1: Create the CMS page as a draft through the real Sayfalar form.
    await saPage.goto('/yonetim/bolum/sayfalar/yeni');
    await saPage.getByLabel('Başlık', { exact: true }).fill(pageTitle);
    await saPage.getByLabel('Sayfa adresi', { exact: true }).fill(pageSlug);
    await saPage.getByLabel('Kısa özet', { exact: true }).fill('Menu baglanti zinciri icin sentetik ozet metni.');
    await saPage.getByLabel('Sayfa metni', { exact: true }).fill('Menu ve alt bilgi baglantisi bu sentetik sayfaya isaret eder.');
    await saPage.getByRole('button', { name: 'Taslağı kaydet' }).click();
    await expect(saPage).toHaveURL(/\/yonetim\/bolum\/sayfalar\/[0-9a-f-]+$/);
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Taslak');
    const adminDetailPath = new URL(saPage.url()).pathname;

    // The draft is absent from every menu/footer picker and 404s for anonymous visitors.
    await saPage.goto('/yonetim/bolum/menu-footer');
    await expect(saPage.locator('[data-testid="menu-footer-page-add-header"] option', { hasText: pageTitle })).toHaveCount(0);
    await expect(saPage.getByTestId('menu-footer-page-note')).toContainText('yeniden yayımlanırsa bağlantı önceki konumunda');
    anonWatcher.arm(visitorPath, 'GET', 404);
    expect((await anonPage.goto(visitorPath))?.status()).toBe(404);
    anonWatcher.assertIdle();

    // Step 2: Publish, then place the page into the header (above Sınıflar) and footer explore.
    await saPage.goto(adminDetailPath);
    await saPage.getByRole('button', { name: 'Yayımla', exact: true }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayında');

    await saPage.goto('/yonetim/bolum/menu-footer');
    const headerPicker = saPage.locator('[data-testid="menu-footer-page-add-header"] select');
    const pageKey = await headerPicker.locator('option', { hasText: pageTitle }).getAttribute('value');
    expect(pageKey).toMatch(/^page:[0-9a-f-]+$/);
    await headerPicker.selectOption(pageKey!);
    await saPage.locator('[data-testid="menu-footer-page-add-header"]').getByRole('button', { name: 'Sayfayı ekle' }).click();

    const headerRow = saPage.getByTestId(`menu-footer-row-${pageKey}`);
    await expect(headerRow).toBeVisible();
    await expect(headerRow).toContainText('Sayfa bağlantısı');
    // The same page cannot be picked twice for the same group.
    await expect(headerPicker.locator(`option[value="${pageKey}"]`)).toBeDisabled();

    const moveUp = headerRow.getByRole('button', { name: /yukarı taşı/i });
    await moveUp.click();
    await moveUp.click();
    const headerOrder = await saPage
      .locator('[data-testid="menu-footer-group-header"] input[name="groups[header][]"]')
      .evaluateAll((nodes) => nodes.map((n) => (n as HTMLInputElement).value));
    expect(headerOrder).toEqual(['header_home', pageKey, 'header_catalog', 'header_news']);

    const explorePicker = saPage.locator('[data-testid="menu-footer-page-add-footer_explore"] select');
    await explorePicker.selectOption(pageKey!);
    await saPage.locator('[data-testid="menu-footer-page-add-footer_explore"]').getByRole('button', { name: 'Sayfayı ekle' }).click();
    await expect(saPage.getByTestId(`menu-footer-row-${pageKey}`)).toHaveCount(2);

    await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toContainText('Menü ve alt bilgi düzeni kaydedildi.');
    await assertClean(saPage);

    // Measure the saved screen the way the suite measures every admin screen: a fresh
    // navigation per viewport, so layout assertions start at the top of the page.
    for (const vp of VIEWPORTS) {
      await saPage.setViewportSize(vp);
      await saPage.goto('/yonetim/bolum/menu-footer');
      await expect(saPage.getByTestId(`menu-footer-row-${pageKey}`)).toHaveCount(2);
      await assertLayout(saPage);
      await assertNoHorizontalOverflow(saPage, '.admin-menu-footer-page');
      await shot(saPage, info, 'pages-menu-links', 'admin-menu-footer', vp.name);
    }
    await saPage.setViewportSize({ width: 1280, height: 900 });

    // Step 3: Anonymous follows the link from the desktop header, the footer, and the mobile drawer.
    await anonPage.setViewportSize({ width: 1280, height: 900 });
    await anonPage.goto('/');
    const desktopLinks = anonPage.locator('nav[aria-label="Ana menü"] a');
    await expect(desktopLinks).toHaveCount(4);
    await expect(desktopLinks.nth(1)).toHaveText(pageTitle);
    await expect(desktopLinks.nth(1)).toHaveAttribute('href', visitorPath);
    await expect(anonPage.locator(`footer a[href="${visitorPath}"]`)).toHaveCount(1);
    await shot(anonPage, info, 'anon', 'menu-link-desktop', '1280');
    await desktopLinks.nth(1).click();
    await expect(anonPage).toHaveURL(new RegExp(`${visitorPath}$`));
    await expect(anonPage.getByRole('heading', { level: 1 })).toContainText('Sentetik Menu Sayfasi');

    await anonPage.setViewportSize({ width: 390, height: 844 });
    await anonPage.goto('/');
    await assertLayout(anonPage);
    const { toggle, drawer } = await openMobileDrawer(anonPage);
    const mobileLinks = drawer.locator('nav[aria-label="Mobil ana menü"] a');
    await expect(mobileLinks).toHaveCount(4);
    await expect(mobileLinks.nth(1)).toHaveText(pageTitle);
    await expect(mobileLinks.nth(1)).toHaveAttribute('href', visitorPath);
    const mobileBox = await mobileLinks.nth(1).boundingBox();
    expect(mobileBox?.height ?? 0).toBeGreaterThanOrEqual(44);
    await shot(anonPage, info, 'anon', 'menu-link-drawer', '390');
    await mobileLinks.nth(1).focus();
    await expect(mobileLinks.nth(1)).toBeFocused();
    await anonPage.keyboard.press('Escape');
    await expect(drawer).toBeHidden();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(toggle).toBeFocused();
    await assertClean(anonPage);

    // Step 4: Unpublish hides both links on the next anonymous request; republish restores them.
    await saPage.goto(adminDetailPath);
    await saPage.getByRole('button', { name: 'Yayından kaldır', exact: true }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayından kaldırıldı');

    await saPage.goto('/yonetim/bolum/menu-footer');
    // The badge renders once per placement (header + footer group); both must flag it.
    const unpublishedBadges = saPage.getByTestId(`menu-footer-page-unpublished-${pageKey}`);
    await expect(unpublishedBadges).toHaveCount(2);
    await expect(unpublishedBadges.first()).toContainText('Yayında değil');

    await anonPage.setViewportSize({ width: 1280, height: 900 });
    await anonPage.goto('/');
    await expect(anonPage.locator(`nav[aria-label="Ana menü"] a[href="${visitorPath}"]`)).toHaveCount(0);
    await expect(anonPage.locator(`footer a[href="${visitorPath}"]`)).toHaveCount(0);
    anonWatcher.arm(visitorPath, 'GET', 404);
    expect((await anonPage.goto(visitorPath))?.status()).toBe(404);
    anonWatcher.assertIdle();

    await saPage.goto(adminDetailPath);
    await saPage.getByRole('button', { name: 'Yayımla', exact: true }).click();
    await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayında');

    await anonPage.goto('/');
    const restoredLinks = anonPage.locator('nav[aria-label="Ana menü"] a');
    await expect(restoredLinks).toHaveCount(4);
    await expect(restoredLinks.nth(1)).toHaveAttribute('href', visitorPath);
    await expect(anonPage.locator(`footer a[href="${visitorPath}"]`)).toHaveCount(1);
    expect((await anonPage.goto(visitorPath))?.status()).toBe(200);

    // Step 5: Remove the footer placement, save, then restore defaults entirely.
    await saPage.goto('/yonetim/bolum/menu-footer');
    const exploreRow = saPage.locator('[data-testid="menu-footer-group-footer_explore"]').getByTestId(`menu-footer-row-${pageKey}`);
    await exploreRow.getByRole('button', { name: /kaldır/i }).click();
    await expect(saPage.locator('[data-testid="menu-footer-group-footer_explore"]').getByTestId(`menu-footer-row-${pageKey}`)).toHaveCount(0);
    await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toContainText('Menü ve alt bilgi düzeni kaydedildi.');

    await anonPage.goto('/');
    await expect(anonPage.locator(`footer a[href="${visitorPath}"]`)).toHaveCount(0);
    await expect(anonPage.locator(`nav[aria-label="Ana menü"] a[href="${visitorPath}"]`)).toHaveCount(1);

    await saPage.goto('/yonetim/bolum/menu-footer');
    await saPage.getByRole('button', { name: 'Varsayılan sırayı forma yükle' }).click();
    await expect(saPage.getByTestId(`menu-footer-row-${pageKey}`)).toHaveCount(0);
    await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toContainText('Menü ve alt bilgi düzeni kaydedildi.');
    restored = true;
    await expect(saPage.getByTestId('menu-footer-layout-state')).toContainText('Kod varsayılanı etkin');
    await shot(saPage, info, 'pages-menu-links', 'admin-restored', '1280');

    for (const vp of VIEWPORTS) {
      await anonPage.setViewportSize(vp);
      await anonPage.goto('/');
      await assertLayout(anonPage);
      const links = anonPage.locator('nav[aria-label="Ana menü"] a');
      await expect(links).toHaveCount(3);
      await expect(anonPage.locator('footer a[href="/gizlilik"]')).toHaveCount(1);
      await expect(anonPage.locator('footer a[href="/kullanim-kosullari"]')).toHaveCount(1);
      await expect(anonPage.locator(`a[href="${visitorPath}"]`)).toHaveCount(0);
    }
    await assertClean(anonPage);

    // Unauthorized Admin cannot open the screen at all.
    await login(adminPage, data.users.admin);
    adminWatcher.arm('/yonetim/bolum/menu-footer', 'GET', 403);
    expect((await adminPage.goto('/yonetim/bolum/menu-footer'))?.status()).toBe(403);
    adminWatcher.assertIdle();
    await assertClean(adminPage);
  } finally {
    if (!restored && !saPage.isClosed()) {
      await saPage.goto('/yonetim/bolum/menu-footer').catch(() => {});
      const restoreBtn = saPage.getByRole('button', { name: 'Varsayılan sırayı forma yükle' });
      if (await restoreBtn.isVisible().catch(() => false)) {
        await restoreBtn.click().catch(() => {});
        await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click().catch(() => {});
      }
    }
    await anonCtx.close().catch(() => {});
    await saCtx.close().catch(() => {});
    await adminCtx.close().catch(() => {});
  }
});
