import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot } from './support';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const SUPPORT_EMAIL = 'sentetik.destek@example.com';
const SUPPORT_DESCRIPTION = 'Sentetik destek aciklamasi: yardim icin e-posta kullanin.';
const LONG_EMAIL = 'cok.uzun.sentetik.destek.adresi.burada.yer.alir@example.com';
const HELP_TITLE = 'Sentetik Iletisim Yardim Sayfasi';
const HELP_SLUG = 'sentetik-iletisim-yardim';
const HELP_SUMMARY = 'Iletisim yardim sayfasi icin sentetik ozet.';
const HELP_BODY = 'Iletisim yardim sayfasi icin sentetik govde metni burada yer alir.';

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
  await expect(page.locator('.admin-flash--success')).toBeVisible();
  watcher.assertIdle();
  await expect(page.getByTestId('contact-settings-state')).toContainText('Kayıt yok');
  await expect(page.getByTestId('contact-version')).toHaveText('0');
}

async function ensureHelpPage(page: Page, watcher: ReturnType<typeof watchExpectedHttpStatus>): Promise<string> {
  await page.goto('/yonetim/bolum/sayfalar/yeni');
  await page.getByLabel('Başlık', { exact: true }).fill(HELP_TITLE);
  await page.getByLabel('Sayfa adresi', { exact: true }).fill(HELP_SLUG);
  await page.getByLabel('Kısa özet', { exact: true }).fill(HELP_SUMMARY);
  await page.getByLabel('Sayfa metni', { exact: true }).fill(HELP_BODY);

  watcher.arm('/yonetim/bolum/sayfalar', 'POST', 303);
  await page.getByRole('button', { name: 'Taslağı kaydet' }).click();
  await expect(page).toHaveURL(/\/yonetim\/bolum\/sayfalar\/[0-9a-f-]+$/);
  watcher.assertIdle();

  const showPath = new URL(page.url()).pathname;
  await expect(page.getByTestId('page-status-badge')).toHaveText('Taslak');

  watcher.arm(`${showPath}/yayimla`, 'POST', 303);
  await page.getByRole('button', { name: 'Yayımla', exact: true }).click();
  await expect(page.getByTestId('page-status-badge')).toHaveText('Yayında');
  watcher.assertIdle();

  return showPath;
}

async function unpublishHelpPage(page: Page, showPath: string, watcher: ReturnType<typeof watchExpectedHttpStatus>): Promise<void> {
  await page.goto(showPath);
  const unpublish = page.getByRole('button', { name: 'Yayından kaldır', exact: true });
  if ((await unpublish.count()) === 0) {
    return;
  }
  watcher.arm(`${showPath}/kaldir`, 'POST', 303);
  await unpublish.click();
  await expect(page.getByTestId('page-status-badge')).toContainText('Yayından kaldırıldı');
  watcher.assertIdle();
}

test('M29-cms İletişim ve Destek: empty -> save -> visitor -> unpublish help -> reset', async ({ browser }, info: TestInfo) => {
  test.setTimeout(300_000);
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

  let helpShowPath = '';

  try {
    await login(saPage, data.users.superadmin);
    await saPage.setViewportSize({ width: 1280, height: 900 });
    await resetContactIfNeeded(saPage, saWatcher);
    helpShowPath = await ensureHelpPage(saPage, saWatcher);

    const anonAdmin = await anonPage.goto('/yonetim/bolum/iletisim');
    expect(new URL(anonPage.url()).pathname).toBe('/giris');
    expect(anonAdmin?.status()).toBeLessThan(400);

    await login(adminPage, data.users.admin);
    const adminResponse = await adminPage.goto('/yonetim/bolum/iletisim');
    expect(adminResponse?.status()).toBe(403);

    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.goto('/iletisim');
      await expect(anonPage.getByTestId('contact-empty')).toBeVisible();
      await assertLayout(anonPage);
      await anonPage.goto('/');
      await expect(anonPage.getByTestId('footer-contact-link')).toHaveAttribute('href', '/iletisim');
      await assertLayout(anonPage);
    }
    await shot(anonPage, info, 'anonymous', 'contact-empty', '1280');

    await saPage.goto('/yonetim');
    await expect(saPage.locator('#panel-sidebar a[href="/yonetim/bolum/iletisim"]')).toHaveCount(1);
    await saPage.goto('/yonetim/bolum/iletisim');
    await expect(saPage.getByTestId('contact-settings-state')).toContainText('Kayıt yok');
    await expect(saPage.getByTestId('contact-version')).toHaveText('0');
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'contact-form-default', '1280');

    await saPage.setViewportSize({ width: 390, height: 844 });
    await saPage.goto('/yonetim/bolum/iletisim');
    await saPage.locator('[name="support_email"]').fill(LONG_EMAIL);
    await assertLayout(saPage);
    await shot(saPage, info, 'superadmin', 'contact-form-long-email', '390');
    await saPage.setViewportSize({ width: 1280, height: 900 });

    await saPage.goto('/yonetim/bolum/iletisim');
    await saPage.locator('[name="support_email"]').fill(SUPPORT_EMAIL);
    await saPage.locator('[name="support_description"]').fill(SUPPORT_DESCRIPTION);
    const helpOption = saPage.locator('[data-testid="contact-help-page"] option').filter({ hasText: HELP_TITLE });
    await expect(helpOption).toHaveCount(1);
    const helpValue = await helpOption.first().getAttribute('value');
    expect(helpValue).toBeTruthy();
    await saPage.locator('[data-testid="contact-help-page"]').selectOption(String(helpValue));

    saWatcher.arm('/yonetim/bolum/iletisim', 'POST', 303);
    await saPage.getByRole('button', { name: 'İletişim bilgilerini kaydet' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('contact-settings-state')).toContainText('Özel iletişim bilgileri etkin');
    await expect(saPage.getByTestId('contact-version')).toHaveText('1');
    await expect(saPage.getByTestId('contact-preview-email')).toHaveText(SUPPORT_EMAIL);
    await expect(saPage.getByTestId('contact-preview-help')).toContainText(HELP_TITLE);
    await shot(saPage, info, 'superadmin', 'contact-form-saved', '1280');

    await saPage.locator('[name="support_email"]').fill('a@example.com,b@example.com');
    saWatcher.arm('/yonetim/bolum/iletisim', 'POST', 422);
    await saPage.getByRole('button', { name: 'İletişim bilgilerini kaydet' }).click();
    await expect(saPage.getByTestId('contact-error')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('contact-version')).toHaveText('1');

    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.goto('/');
      await anonPage.getByTestId('footer-contact-link').click();
      await expect(anonPage).toHaveURL(/\/iletisim$/);
      await expect(anonPage.getByTestId('contact-email')).toHaveText(SUPPORT_EMAIL);
      await expect(anonPage.getByTestId('contact-email')).toHaveAttribute('href', `mailto:${SUPPORT_EMAIL}`);
      await expect(anonPage.getByTestId('contact-description')).toContainText(SUPPORT_DESCRIPTION);
      await expect(anonPage.getByTestId('contact-help-link')).toHaveAttribute('href', `/sayfalar/${HELP_SLUG}`);
      await assertLayout(anonPage);
      await assertClean(anonPage);
    }
    await shot(anonPage, info, 'anonymous', 'contact-saved', '1280');

    await anonPage.getByTestId('contact-help-link').click();
    await expect(anonPage).toHaveURL(new RegExp(`/sayfalar/${HELP_SLUG}$`));
    await expect(anonPage.getByRole('heading', { level: 1 })).toContainText(HELP_TITLE);

    await unpublishHelpPage(saPage, helpShowPath, saWatcher);
    await anonPage.goto('/iletisim');
    await expect(anonPage.getByTestId('contact-email')).toHaveText(SUPPORT_EMAIL);
    await expect(anonPage.getByTestId('contact-help-link')).toHaveCount(0);

    await saPage.goto('/yonetim/bolum/iletisim');
    saWatcher.arm('/yonetim/bolum/iletisim/sifirla', 'POST', 303);
    await saPage.getByRole('button', { name: 'Varsayılana dön' }).click();
    await saPage.getByRole('dialog', { name: 'İşlemi onayla' }).getByRole('button', { name: 'Onayla' }).click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('contact-settings-state')).toContainText('Kayıt yok');
    await expect(saPage.getByTestId('contact-version')).toHaveText('0');

    await anonPage.goto('/iletisim');
    await expect(anonPage.getByTestId('contact-empty')).toBeVisible();
    await expect(anonPage.getByTestId('contact-email')).toHaveCount(0);
    await anonPage.goto('/');
    await expect(anonPage.getByTestId('footer-contact-link')).toHaveAttribute('href', '/iletisim');
    await expect(anonPage.locator('a[href="/gizlilik"]')).toHaveCount(1);
    await expect(anonPage.locator('a[href="/blog"]').first()).toBeVisible();
    await shot(anonPage, info, 'anonymous', 'contact-reset', '1280');
  } finally {
    await adminCtx.close();
    await saCtx.close();
    await anonCtx.close();
  }
});
