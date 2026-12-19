import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertLayout, installVideoAbort, login, manifest, shot } from './support';

async function assertNoHorizontalOverflow(page: Page, rootSelector: string): Promise<void> {
  const metrics = await page.evaluate((sel) => {
    const root = document.querySelector(sel);
    const view = document.documentElement.clientWidth;
    const wrappedIssues = Array.from(document.querySelectorAll(
      '.aui-menu-footer-row__title, .aui-menu-footer-group__legend, .aui-menu-footer-group__desc, footer a',
    ))
      .filter((node) => node instanceof HTMLElement && node.scrollWidth > node.clientWidth + 1)
      .map((node) => node.textContent?.slice(0, 40) ?? '');

    return {
      ok: root instanceof HTMLElement,
      docOverflow: document.documentElement.scrollWidth - view,
      rootOverflow: root instanceof HTMLElement ? root.scrollWidth - view : -1,
      wrappedIssues,
    };
  }, rootSelector);

  expect(metrics.ok, `${rootSelector} missing`).toBe(true);
  expect(metrics.docOverflow, `${rootSelector} document scrollWidth`).toBeLessThanOrEqual(1);
  expect(metrics.rootOverflow, `${rootSelector} root scrollWidth`).toBeLessThanOrEqual(1);
  expect(metrics.wrappedIssues, `${rootSelector} wrapped text overflow`).toEqual([]);
}

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const ABOUT_TITLE = 'Sentetik Footer Hakkimizda';
const ABOUT_SLUG = 'sentetik-footer-hakkimizda';
const HELP_TITLE = 'Sentetik Footer Yardim';
const HELP_SLUG = 'sentetik-footer-yardim';
const SUPPORT_EMAIL = 'sentetik.footer.yardim@example.com';
const SUPPORT_DESCRIPTION = 'Sentetik footer yardim destek aciklamasi.';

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

async function resetContactIfNeeded(page: Page, watcher: ReturnType<typeof watchExpectedHttpStatus>): Promise<void> {
  await page.goto('/yonetim/bolum/iletisim');
  const resetButton = page.getByRole('button', { name: 'Varsayılana dön' });
  if ((await resetButton.count()) === 0) {
    return;
  }
  watcher.arm('/yonetim/bolum/iletisim/sifirla', 'POST', 303);
  await resetButton.click();
  await page.getByRole('dialog', { name: 'İşlemi onayla' }).getByRole('button', { name: 'Onayla' }).click();
  await expect(page.locator('.aui-notice--success')).toBeVisible();
  watcher.assertIdle();
}

async function resetMenuFooterIfNeeded(page: Page, watcher: ReturnType<typeof watchExpectedHttpStatus>): Promise<void> {
  await page.goto('/yonetim/bolum/menu-footer');
  const state = (await page.getByTestId('menu-footer-layout-state').textContent()) ?? '';
  const aboutValue = await page.getByTestId('menu-footer-about-page').inputValue();
  if (state.includes('Varsayılan düzen etkin') && aboutValue === '') {
    return;
  }
  await page.getByRole('button', { name: 'Varsayılan sırayı forma yükle' }).click();
  await expect(page.getByTestId('menu-footer-about-page')).toHaveValue('');
  watcher.arm('/yonetim/bolum/menu-footer', 'POST', 303);
  await page.getByRole('button', { name: 'Düzeni kaydet' }).click();
  await expect(page.locator('.aui-notice--success')).toBeVisible();
  watcher.assertIdle();
  await expect(page.getByTestId('menu-footer-layout-state')).toContainText('Varsayılan düzen etkin');
  await expect(page.getByTestId('menu-footer-about-page')).toHaveValue('');
}

async function createPublishedPage(
  page: Page,
  watcher: ReturnType<typeof watchExpectedHttpStatus>,
  title: string,
  slug: string,
): Promise<string> {
  await page.goto('/yonetim/bolum/sayfalar/yeni');
  await page.getByLabel('Başlık', { exact: true }).fill(title);
  await page.getByLabel('Sayfa adresi', { exact: true }).fill(slug);
  await page.getByLabel('Kısa özet', { exact: true }).fill(`${title} ozeti.`);
  await page.getByLabel('Sayfa metni', { exact: true }).fill(`${title} govde metni burada yer alir.`);

  watcher.arm('/yonetim/bolum/sayfalar', 'POST', 303);
  await page.getByRole('button', { name: 'Taslağı kaydet' }).click();
  await expect(page).toHaveURL(/\/yonetim\/bolum\/sayfalar\/[0-9a-f-]+$/);
  watcher.assertIdle();

  const showPath = new URL(page.url()).pathname;
  watcher.arm(`${showPath}/yayimla`, 'POST', 303);
  await page.getByRole('button', { name: 'Yayımla', exact: true }).click();
  await expect(page.getByTestId('page-status-badge')).toHaveText('Yayında');
  watcher.assertIdle();

  return showPath;
}

async function setPublication(
  page: Page,
  showPath: string,
  publish: boolean,
  watcher: ReturnType<typeof watchExpectedHttpStatus>,
): Promise<void> {
  await page.goto(showPath);
  if (publish) {
    const publishBtn = page.getByRole('button', { name: 'Yayımla', exact: true });
    if ((await publishBtn.count()) === 0) {
      return;
    }
    watcher.arm(`${showPath}/yayimla`, 'POST', 303);
    await publishBtn.click();
    await expect(page.getByTestId('page-status-badge')).toHaveText('Yayında');
    watcher.assertIdle();
    return;
  }

  const unpublish = page.getByRole('button', { name: 'Yayından kaldır', exact: true });
  if ((await unpublish.count()) === 0) {
    return;
  }
  watcher.arm(`${showPath}/kaldir`, 'POST', 303);
  await unpublish.click();
  await expect(page.getByTestId('page-status-badge')).toContainText('Yayından kaldırıldı');
  watcher.assertIdle();
}

test('M29-cms footer Hakkımızda/Yardım: empty -> assign -> visitor -> unpublish -> clear', async ({ browser }, info: TestInfo) => {
  test.setTimeout(360_000);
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

  let aboutShowPath = '';
  let helpShowPath = '';

  try {
    await login(saPage, data.users.superadmin);
    await saPage.setViewportSize({ width: 1280, height: 900 });
    await resetContactIfNeeded(saPage, saWatcher);
    await resetMenuFooterIfNeeded(saPage, saWatcher);

    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.goto('/');
      await expect(anonPage.getByTestId('footer-about-placeholder')).toContainText('Hakkımızda · Hazırlanıyor');
      await expect(anonPage.getByTestId('footer-help-placeholder')).toContainText('Yardım · Hazırlanıyor');
      await expect(anonPage.getByTestId('footer-contact-link')).toHaveAttribute('href', '/iletisim');
      await expect(anonPage.getByTestId('footer-about-link')).toHaveCount(0);
      await expect(anonPage.getByTestId('footer-help-link')).toHaveCount(0);
      await assertLayout(anonPage);
    }
    await shot(anonPage, info, 'anonymous', 'footer-yakinda-empty', '1280');

    const anonAdmin = await anonPage.goto('/yonetim/bolum/menu-footer');
    expect(new URL(anonPage.url()).pathname).toBe('/giris');
    expect(anonAdmin?.status()).toBeLessThan(400);

    await login(adminPage, data.users.admin);
    const adminResponse = await adminPage.goto('/yonetim/bolum/menu-footer');
    expect(adminResponse?.status()).toBe(403);

    aboutShowPath = await createPublishedPage(saPage, saWatcher, ABOUT_TITLE, ABOUT_SLUG);
    helpShowPath = await createPublishedPage(saPage, saWatcher, HELP_TITLE, HELP_SLUG);

    await saPage.goto('/yonetim/bolum/menu-footer');
    await expect(saPage.getByTestId('menu-footer-help-source-note')).toContainText('İletişim ve Destek');
    await expect(saPage.getByTestId('menu-footer-about-page')).toBeVisible();
    const aboutOption = saPage.locator('[data-testid="menu-footer-about-page"] option').filter({ hasText: ABOUT_TITLE });
    await expect(aboutOption).toHaveCount(1);
    const aboutValue = await aboutOption.first().getAttribute('value');
    expect(aboutValue).toBeTruthy();
    await saPage.getByTestId('menu-footer-about-page').selectOption(String(aboutValue));
    await assertNoHorizontalOverflow(saPage, '.aui-menu-footer');
    await shot(saPage, info, 'superadmin', 'menu-footer-about-selected', '1280');

    await saPage.setViewportSize({ width: 390, height: 844 });
    await saPage.goto('/yonetim/bolum/menu-footer');
    await saPage.getByTestId('menu-footer-about-page').selectOption(String(aboutValue));
    await assertNoHorizontalOverflow(saPage, '.aui-menu-footer');
    await shot(saPage, info, 'superadmin', 'menu-footer-about-390', '390');
    await saPage.setViewportSize({ width: 1280, height: 900 });
    await expect(saPage.getByTestId('menu-footer-about-page')).toHaveValue(String(aboutValue));

    saWatcher.arm('/yonetim/bolum/menu-footer', 'POST', 303);
    await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await expect(saPage.locator('.aui-notice--success')).toBeVisible();
    saWatcher.assertIdle();

    await saPage.goto('/yonetim/bolum/iletisim');
    await saPage.locator('[name="support_email"]').fill(SUPPORT_EMAIL);
    await saPage.locator('[name="support_description"]').fill(SUPPORT_DESCRIPTION);
    const helpOption = saPage.locator('[data-testid="contact-help-page"] option').filter({ hasText: HELP_TITLE });
    await expect(helpOption).toHaveCount(1);
    const helpValue = await helpOption.first().getAttribute('value');
    expect(helpValue).toBeTruthy();
    await saPage.getByTestId('contact-help-page').selectOption(String(helpValue));
    saWatcher.arm('/yonetim/bolum/iletisim', 'POST', 303);
    await saPage.getByRole('button', { name: 'İletişim bilgilerini kaydet' }).click();
    await expect(saPage.locator('.aui-notice--success')).toBeVisible();
    saWatcher.assertIdle();

    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.goto('/');
      const aboutLink = anonPage.getByTestId('footer-about-link');
      const helpLink = anonPage.getByTestId('footer-help-link');
      await expect(aboutLink).toHaveText('Hakkımızda');
      await expect(helpLink).toHaveText('Yardım');
      await expect(aboutLink).toHaveAttribute('href', `/sayfalar/${ABOUT_SLUG}`);
      await expect(helpLink).toHaveAttribute('href', `/sayfalar/${HELP_SLUG}`);
      await expect(anonPage.getByTestId('footer-contact-link')).toHaveAttribute('href', '/iletisim');
      await assertLayout(anonPage);

      await aboutLink.focus();
      await expect(aboutLink).toBeFocused();
      await anonPage.keyboard.press('Enter');
      await expect(anonPage).toHaveURL(new RegExp(`/sayfalar/${ABOUT_SLUG}$`));
      await expect(anonPage.getByRole('heading', { level: 1 })).toContainText(ABOUT_TITLE);

      await anonPage.goto('/');
      await helpLink.focus();
      await anonPage.keyboard.press('Enter');
      await expect(anonPage).toHaveURL(new RegExp(`/sayfalar/${HELP_SLUG}$`));
      await expect(anonPage.getByRole('heading', { level: 1 })).toContainText(HELP_TITLE);

      await anonPage.goto('/iletisim');
      await expect(anonPage.getByTestId('contact-help-link')).toHaveAttribute('href', `/sayfalar/${HELP_SLUG}`);
      await anonPage.getByTestId('contact-help-link').click();
      await expect(anonPage).toHaveURL(new RegExp(`/sayfalar/${HELP_SLUG}$`));

      await anonPage.goto('/dersler');
      await expect(anonPage.getByTestId('footer-about-link')).toHaveAttribute('href', `/sayfalar/${ABOUT_SLUG}`);
      await expect(anonPage.getByTestId('footer-help-link')).toHaveAttribute('href', `/sayfalar/${HELP_SLUG}`);
    }
    await shot(anonPage, info, 'anonymous', 'footer-yakinda-linked', '1280');

    await setPublication(saPage, helpShowPath, false, saWatcher);
    await anonPage.goto('/');
    await expect(anonPage.getByTestId('footer-help-link')).toHaveCount(0);
    await expect(anonPage.getByTestId('footer-help-placeholder')).toContainText('Yardım · Hazırlanıyor');
    await expect(anonPage.getByTestId('footer-about-link')).toHaveAttribute('href', `/sayfalar/${ABOUT_SLUG}`);
    await anonPage.goto('/iletisim');
    await expect(anonPage.getByTestId('contact-help-link')).toHaveCount(0);
    await expect(anonPage.getByTestId('contact-email')).toHaveText(SUPPORT_EMAIL);

    const missingHelp = await anonPage.goto(`/sayfalar/${HELP_SLUG}`);
    expect(missingHelp?.status()).toBe(404);

    await setPublication(saPage, helpShowPath, true, saWatcher);
    await anonPage.goto('/');
    await expect(anonPage.getByTestId('footer-help-link')).toHaveAttribute('href', `/sayfalar/${HELP_SLUG}`);
    await anonPage.goto('/iletisim');
    await expect(anonPage.getByTestId('contact-help-link')).toHaveAttribute('href', `/sayfalar/${HELP_SLUG}`);

    await saPage.goto('/yonetim/bolum/menu-footer');
    await saPage.getByTestId('menu-footer-about-page').selectOption('');
    saWatcher.arm('/yonetim/bolum/menu-footer', 'POST', 303);
    await saPage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await expect(saPage.locator('.aui-notice--success')).toBeVisible();
    saWatcher.assertIdle();

    await anonPage.goto('/');
    await expect(anonPage.getByTestId('footer-about-placeholder')).toContainText('Hakkımızda · Hazırlanıyor');
    await expect(anonPage.getByTestId('footer-help-link')).toHaveAttribute('href', `/sayfalar/${HELP_SLUG}`);
    await expect(anonPage.getByTestId('footer-contact-link')).toHaveAttribute('href', '/iletisim');
    await expect(anonPage.locator('a[href="/gizlilik"]')).toHaveCount(1);
    await shot(anonPage, info, 'anonymous', 'footer-about-cleared', '1280');

    await anonPage.goto('/iletisim');
    await expect(anonPage.getByTestId('contact-email')).toHaveText(SUPPORT_EMAIL);
    await expect(anonPage.getByTestId('contact-help-link')).toHaveAttribute('href', `/sayfalar/${HELP_SLUG}`);
  } finally {
    try {
      if (helpShowPath) {
        await setPublication(saPage, helpShowPath, false, saWatcher).catch(() => undefined);
      }
      if (aboutShowPath) {
        await setPublication(saPage, aboutShowPath, false, saWatcher).catch(() => undefined);
      }
      await resetContactIfNeeded(saPage, saWatcher).catch(() => undefined);
      await resetMenuFooterIfNeeded(saPage, saWatcher).catch(() => undefined);
    } catch {
      // cleanup best-effort for shared CI DB
    }
    await adminCtx.close();
    await saCtx.close();
    await anonCtx.close();
  }
});
