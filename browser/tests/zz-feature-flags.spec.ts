import { expect, test, type Browser, type Page } from '@playwright/test';
import { installVideoAbort, login, manifest } from './support';

const SETTINGS_PATH = '/yonetim/bolum/ayarlar?sekme=ozellikler';

/** Leaves every feature flag open: whatever the test body did, later specs must see the normal site. */
async function openEveryFlag(page: Page): Promise<void> {
  await page.goto(SETTINGS_PATH);
  const boxes = page.locator('input[name="features[]"]');
  const count = await boxes.count();
  let changed = false;
  for (let index = 0; index < count; index += 1) {
    const box = boxes.nth(index);
    if (['bot_protection', 'high_school'].includes((await box.getAttribute('value')) ?? '')) {
      continue;
    }
    if (!(await box.isChecked())) {
      await box.check();
      changed = true;
    }
  }
  if (changed) {
    await page.getByTestId('platform-settings-save').click();
    await expect(page.locator('.admin-flash--success')).toBeVisible();
  }
}

async function safetyNet(browser: Browser): Promise<void> {
  const context = await browser.newContext();
  try {
    const page = await context.newPage();
    installVideoAbort(page);
    await login(page, manifest().users.superadmin);
    await openEveryFlag(page);
  } finally {
    await context.close();
  }
}

test.afterAll(async ({ browser }) => {
  await safetyNet(browser);
});

test('M32 Özellik bayrakları: haberler kapanır -> 404 ve menüde yok -> tekrar açılır', async ({ browser }) => {
  test.setTimeout(180_000);
  const data = manifest();

  const saCtx = await browser.newContext();
  const saPage = await saCtx.newPage();
  installVideoAbort(saPage);
  const anonCtx = await browser.newContext();
  const anonPage = await anonCtx.newPage();
  installVideoAbort(anonPage);

  try {
    await login(saPage, data.users.superadmin);
    await saPage.setViewportSize({ width: 1280, height: 900 });
    await openEveryFlag(saPage);

    // Open: the page and the menu entry exist.
    const open = await anonPage.goto('/haberler');
    expect(open?.status()).toBe(200);
    await anonPage.goto('/');
    await expect(anonPage.locator('header a[href="/haberler"]').first()).toBeVisible();

    // Close "news" in the settings screen.
    await saPage.goto(SETTINGS_PATH);
    await expect(saPage.getByTestId('platform-features-card')).toBeVisible();
    await saPage.getByTestId('platform-feature-news').uncheck();
    await saPage.getByTestId('platform-settings-save').click();
    await expect(saPage.locator('.admin-flash--success')).toBeVisible();
    await expect(saPage.getByTestId('platform-feature-news')).not.toBeChecked();

    // Visitors: 404 and no news links in the shell.
    const closedList = await anonPage.goto('/haberler');
    expect(closedList?.status()).toBe(404);
    const closedBlog = await anonPage.goto('/blog');
    expect(closedBlog?.status()).toBe(404);
    await anonPage.goto('/');
    await expect(anonPage.locator('a[href="/haberler"]')).toHaveCount(0);
    await expect(anonPage.locator('a[href="/blog"]')).toHaveCount(0);

    // Admin screens are not affected.
    const adminNews = await saPage.goto('/yonetim/haberler');
    expect(adminNews?.status()).toBe(200);

    // Open it again.
    await openEveryFlag(saPage);
    const reopened = await anonPage.goto('/haberler');
    expect(reopened?.status()).toBe(200);
  } finally {
    await safetyNet(browser).catch(() => undefined);
    await saCtx.close();
    await anonCtx.close();
  }
});
