import { expect, test, type Browser, type Page, type TestInfo } from '@playwright/test';
import { assertLayout, installVideoAbort, login, manifest, shot } from './support';

const BANNER_TEXT = 'Sentetik duyuru: cumartesi gecesi kisa bir bakim yapilacak.';
const MAINTENANCE_MESSAGE = 'Sentetik bakim mesaji: kisa sure sonra donuyoruz.';
const SETTINGS_PATH = '/yonetim/bolum/ayarlar';
// The settings page is tabbed; each interaction opens the tab that holds its fields.
const MAINTENANCE_TAB = `${SETTINGS_PATH}?sekme=bakim`;
const BANNER_TAB = `${SETTINGS_PATH}?sekme=duyuru`;

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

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

async function resetPlatformSettings(page: Page, watcher: ReturnType<typeof watchExpectedHttpStatus>): Promise<void> {
  await page.goto(SETTINGS_PATH);
  const resetButton = page.getByTestId('platform-settings-reset');
  if ((await resetButton.count()) === 0) {
    return;
  }
  watcher.arm(`${SETTINGS_PATH}/sifirla`, 'POST', 303);
  await resetButton.click();
  await page.getByRole('dialog', { name: 'İşlemi onayla' }).getByRole('button', { name: 'Onayla' }).click();
  await expect(page.locator('.admin-flash--success')).toBeVisible();
  watcher.assertIdle();
  await expect(page.getByTestId('platform-settings-version')).toHaveText('0');
}

/** Safety net: whatever happened in the test body, the site must not stay in maintenance. */
async function forceMaintenanceOff(browser: Browser): Promise<void> {
  const data = manifest();
  const context = await browser.newContext();
  try {
    const page = await context.newPage();
    installVideoAbort(page);
    await login(page, data.users.superadmin);
    await resetPlatformSettings(page, watchExpectedHttpStatus(page));
  } finally {
    await context.close();
  }
}

test.afterAll(async ({ browser }) => {
  await forceMaintenanceOff(browser);
});

test('M32 Platform ayarları: banner -> dismiss -> bakım onayı -> bakım sayfası -> kapat', async ({ browser }, info: TestInfo) => {
  test.setTimeout(300_000);
  const data = manifest();

  const saCtx = await browser.newContext();
  const saPage = await saCtx.newPage();
  installVideoAbort(saPage);
  const saWatcher = watchExpectedHttpStatus(saPage);

  const adminCtx = await browser.newContext();
  const adminPage = await adminCtx.newPage();
  installVideoAbort(adminPage);

  const anonCtx = await browser.newContext();
  const anonPage = await anonCtx.newPage();
  installVideoAbort(anonPage);

  try {
    await login(saPage, data.users.superadmin);
    await saPage.setViewportSize({ width: 1280, height: 900 });
    await resetPlatformSettings(saPage, saWatcher);

    // Access: admin without the SuperAdmin role is refused, anonymous goes to login.
    await anonPage.goto(SETTINGS_PATH);
    expect(new URL(anonPage.url()).pathname).toBe('/giris');
    await login(adminPage, data.users.admin);
    const adminResponse = await adminPage.goto(SETTINGS_PATH);
    expect(adminResponse?.status()).toBe(403);

    // Menu entry lives in the system group.
    await saPage.goto('/yonetim');
    await expect(saPage.locator('#panel-sidebar a[href="/yonetim/bolum/ayarlar"]')).toHaveCount(1);

    // Nothing is shown before any record exists.
    await anonPage.goto('/');
    await expect(anonPage.getByTestId('platform-banner')).toHaveCount(0);

    // 1) Open the banner.
    await saPage.goto(BANNER_TAB);
    await expect(saPage.getByTestId('platform-settings-version')).toHaveText('0');
    await assertLayout(saPage);
    await saPage.getByTestId('platform-banner-enabled').check();
    await saPage.getByTestId('platform-banner-text').fill(BANNER_TEXT);
    await saPage.getByTestId('platform-banner-tone').selectOption('warning');
    await expect(saPage.getByTestId('platform-banner-preview')).toContainText(BANNER_TEXT);
    await expect(saPage.getByTestId('platform-banner-preview')).toHaveClass(/platform-banner--warning/);
    await shot(saPage, info, 'superadmin', 'platform-settings-banner', '1280');

    saWatcher.arm(SETTINGS_PATH, 'POST', 303);
    await saPage.getByTestId('platform-settings-save').click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('platform-settings-version')).toHaveText('1');
    // The admin shell never renders the public banner, only the preview.
    await expect(saPage.getByTestId('platform-banner')).toHaveCount(0);

    // 2) Visitors see it at both widths and can dismiss it.
    for (const viewport of VIEWPORTS) {
      await anonPage.setViewportSize({ width: viewport.width, height: viewport.height });
      await anonPage.evaluate(() => window.localStorage.clear()).catch(() => undefined);
      await anonPage.goto('/');
      const banner = anonPage.getByTestId('platform-banner');
      await expect(banner).toBeVisible();
      await expect(banner).toContainText(BANNER_TEXT);
      await expect(banner).toHaveAttribute('role', 'region');
      await expect(banner).toHaveAttribute('aria-label', 'Duyuru');
      const box = await banner.boundingBox();
      expect(box).not.toBeNull();
      expect((box?.x ?? -1) + (box?.width ?? 0)).toBeLessThanOrEqual(viewport.width + 1);
      await assertLayout(anonPage);
      await shot(anonPage, info, 'anonymous', 'platform-banner', viewport.name);
    }

    await anonPage.getByRole('button', { name: 'Duyuruyu kapat' }).click();
    await expect(anonPage.getByTestId('platform-banner')).toBeHidden();
    await anonPage.reload();
    await expect(anonPage.getByTestId('platform-banner')).toBeHidden();

    // 3) Opening maintenance without the confirmation is refused.
    await saPage.goto(MAINTENANCE_TAB);
    await saPage.getByTestId('platform-maintenance-enabled').check();
    await saPage.getByTestId('platform-maintenance-message').fill(MAINTENANCE_MESSAGE);
    saWatcher.arm(SETTINGS_PATH, 'POST', 422);
    await saPage.getByTestId('platform-settings-save').click();
    await expect(saPage.getByTestId('platform-settings-error')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('platform-settings-version')).toHaveText('1');
    await expect(saPage.getByTestId('platform-maintenance-state')).toContainText('Kapalı');

    const stillOpen = await anonPage.goto('/');
    expect(stillOpen?.status()).toBe(200);

    // 4) Confirmed maintenance: a fresh anonymous visitor gets the maintenance page.
    await saPage.getByTestId('platform-maintenance-enabled').check();
    await saPage.getByTestId('platform-maintenance-confirm').check();
    saWatcher.arm(SETTINGS_PATH, 'POST', 303);
    await saPage.getByTestId('platform-settings-save').click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('platform-settings-version')).toHaveText('2');
    await expect(saPage.getByTestId('platform-maintenance-state')).toContainText('Açık');
    await expect(saPage.getByTestId('platform-maintenance-strip')).toBeVisible();
    await shot(saPage, info, 'superadmin', 'platform-settings-maintenance', '1280');

    const freshCtx = await browser.newContext();
    try {
      const freshPage = await freshCtx.newPage();
      installVideoAbort(freshPage);
      for (const viewport of VIEWPORTS) {
        await freshPage.setViewportSize({ width: viewport.width, height: viewport.height });
        const response = await freshPage.goto('/');
        expect(response?.status()).toBe(503);
        expect(response?.headers()['retry-after']).toBe('600');
        await expect(freshPage.getByTestId('maintenance-message')).toContainText(MAINTENANCE_MESSAGE);
        await expect(freshPage.getByTestId('platform-banner')).toHaveCount(0);
        await shot(freshPage, info, 'anonymous', 'maintenance-page', viewport.name);
      }

      const login503 = await freshPage.goto('/giris');
      expect(login503?.status()).toBe(200);
      await expect(freshPage.getByLabel('E-posta')).toBeVisible();
    } finally {
      await freshCtx.close();
    }

    // The SuperAdmin keeps seeing the whole site while maintenance is on.
    const saHome = await saPage.goto('/');
    expect(saHome?.status()).toBe(200);
    await expect(saPage.getByTestId('platform-maintenance-strip')).toBeVisible();

    // 5) Turn maintenance off again (closing never needs the confirmation).
    await saPage.goto(MAINTENANCE_TAB);
    await saPage.getByTestId('platform-maintenance-enabled').uncheck();
    saWatcher.arm(SETTINGS_PATH, 'POST', 303);
    await saPage.getByTestId('platform-settings-save').click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('platform-settings-version')).toHaveText('3');
    await expect(saPage.getByTestId('platform-maintenance-state')).toContainText('Kapalı');

    const reopened = await anonPage.goto('/');
    expect(reopened?.status()).toBe(200);

    // 6) Back to defaults.
    await resetPlatformSettings(saPage, saWatcher);
  } finally {
    await forceMaintenanceOff(browser).catch(() => undefined);
    await saCtx.close();
    await adminCtx.close();
    await anonCtx.close();
  }
});
