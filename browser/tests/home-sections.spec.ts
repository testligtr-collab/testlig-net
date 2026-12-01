import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot, VIDEO_HOSTS } from './support';

const HOME_SECTION_VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const DEFAULT_SECTION_IDS = [
  'siniflar',
  'seviyeler',
  'vitrin',
  'icerikler',
  'ogretmenler',
  'kurumlar',
  'her-ekran',
  'haberler',
];

async function assertNoHorizontalOverflow(page: Page, rootSelector: string): Promise<void> {
  const metrics = await page.evaluate((sel) => {
    const root = document.querySelector(sel);
    const view = document.documentElement.clientWidth;
    const rowTitleOverflow = Array.from(document.querySelectorAll('.admin-home-section-row__title, .admin-home-section-row__desc, .admin-home-section-row__lock'))
      .filter((node) => node instanceof HTMLElement && node.scrollWidth > node.clientWidth + 1)
      .map((node) => node.textContent?.slice(0, 40) ?? '');

    return {
      ok: root instanceof HTMLElement,
      docOverflow: document.documentElement.scrollWidth - view,
      rootOverflow: root instanceof HTMLElement ? root.scrollWidth - view : -1,
      rowTitleOverflow,
    };
  }, rootSelector);

  expect(metrics.ok, `${rootSelector} missing`).toBe(true);
  expect(metrics.docOverflow, `${rootSelector} document scrollWidth`).toBeLessThanOrEqual(1);
  expect(metrics.rootOverflow, `${rootSelector} root scrollWidth`).toBeLessThanOrEqual(1);
  expect(metrics.rowTitleOverflow, `${rootSelector} wrapped text overflow`).toEqual([]);
}

/**
 * Request-correlated status watcher (#246 pattern): consumes only the single expected
 * HTTP status for the armed pathname and method. No fixed waits, global filter, or broad 403 exception.
 */
async function watchExpectedHttpStatus(
  page: Page,
): Promise<{ arm: (expectedPath: string, expectedMethod: 'GET' | 'POST', status: number) => void }> {
  const notes: string[] = [];
  let pending: { path: string; method: 'GET' | 'POST'; status: number } | null = null;
  let lastMatchedRequest: { path: string; method: string; status: number } | null = null;

  page.on('pageerror', (error) => notes.push(`pageerror: ${error.message}`));
  page.on('response', (response) => {
    if (!pending) {
      return;
    }
    try {
      const pathname = new URL(response.url()).pathname;
      if (
        pathname === pending.path
        && response.request().method() === pending.method
        && response.status() === pending.status
      ) {
        lastMatchedRequest = { path: pathname, method: response.request().method(), status: response.status() };
      }
    } catch {
      // Ignore malformed URLs.
    }
  });
  page.on('console', (message) => {
    if (message.type() !== 'error') {
      return;
    }
    const text = message.text();
    if (text.includes('net::ERR_') || VIDEO_HOSTS.some((host) => text.includes(host.replace('https://', '')))) {
      return;
    }
    let locationPathname = '';
    try {
      locationPathname = new URL(message.location().url).pathname;
    } catch {
      locationPathname = '';
    }
    if (pending && locationPathname === pending.path && text.includes(`status of ${pending.status}`)) {
      pending = null;
      lastMatchedRequest = null;
      return;
    }
    if (
      pending
      && lastMatchedRequest
      && lastMatchedRequest.path === pending.path
      && lastMatchedRequest.method === pending.method
      && lastMatchedRequest.status === pending.status
      && text.includes(`status of ${pending.status}`)
    ) {
      pending = null;
      lastMatchedRequest = null;
      return;
    }
    notes.push(`console: ${text}`);
  });
  page.on('requestfailed', (request) => {
    const url = request.url();
    const failure = request.failure()?.errorText ?? '';
    if (VIDEO_HOSTS.some((host) => url.startsWith(host)) || failure.includes('ERR_ABORTED')) {
      return;
    }
    notes.push(`failed: ${url} ${failure}`);
  });
  page.on('request', (request) => {
    const url = request.url();
    if (!url.startsWith('http')) {
      return;
    }
    const origin = new URL(url).origin;
    const allowed = new URL(process.env.BROWSER_BASE_URL ?? 'http://127.0.0.1:8080').origin;
    if (origin === allowed || VIDEO_HOSTS.some((host) => url.startsWith(host))) {
      return;
    }
    notes.push(`external: ${url}`);
  });
  await page.addInitScript(() => {
    const issues: string[] = [];
    document.addEventListener('securitypolicyviolation', (event) => {
      issues.push(`${event.violatedDirective} ${event.blockedURI}`);
    });
    Object.defineProperty(window, '__cspViolations', { value: issues });
  });
  (page as Page & { __notes?: string[] }).__notes = notes;

  return {
    arm: (expectedPath: string, expectedMethod: 'GET' | 'POST', status: number) => {
      pending = { path: expectedPath, method: expectedMethod, status };
      lastMatchedRequest = null;
    },
  };
}

async function visibleSectionIds(page: Page): Promise<string[]> {
  return page.locator('main section[id]').evaluateAll((nodes) => nodes.map((n) => n.id));
}

async function openSiteManagementMenu(page: Page): Promise<void> {
  const toggle = page.getByRole('button', { name: 'Menü', exact: true });
  if (await toggle.isVisible()) {
    await toggle.click();
  }
  const siteGroup = page.locator('#nav-group-site');
  const openAttr = await siteGroup.getAttribute('open');
  if (openAttr === null) {
    await siteGroup.locator('summary').click();
  }
}

test('M29-cms Ana Sayfa Bölümleri: SuperAdmin reorder/hide, anon visibility, unauthorized/CSRF/stale rejections, and restore at 390/1280', async ({ browser }, info: TestInfo) => {
  test.setTimeout(180_000);
  const data = manifest();

  const anonCtx = await browser.newContext();
  const anonPage = await anonCtx.newPage();
  installVideoAbort(anonPage);
  await watchExpectedHttpStatus(anonPage);

  const saOneCtx = await browser.newContext();
  const saOnePage = await saOneCtx.newPage();
  installVideoAbort(saOnePage);
  await watchExpectedHttpStatus(saOnePage);

  let layoutRestored = true;

  const saTwoCtx = await browser.newContext();
  const saTwoPage = await saTwoCtx.newPage();
  installVideoAbort(saTwoPage);
  const saTwoWatcher = await watchExpectedHttpStatus(saTwoPage);

  const adminCtx = await browser.newContext();
  const adminPage = await adminCtx.newPage();
  installVideoAbort(adminPage);
  const adminWatcher = await watchExpectedHttpStatus(adminPage);

  try {
    // 1. Anonymous visitor initially sees default section order and working core links (with no DB config row).
    for (const vp of HOME_SECTION_VIEWPORTS) {
      await anonPage.setViewportSize({ width: vp.width, height: vp.height });
      await anonPage.goto('/');
      await assertLayout(anonPage);
      await assertNoHorizontalOverflow(anonPage, 'main');
      expect(await visibleSectionIds(anonPage)).toEqual(DEFAULT_SECTION_IDS);
      await expect(anonPage.locator('#haberler a[href="/blog"]')).toBeVisible();
      await expect(anonPage.locator('#haberler a[href="/haberler"]')).toBeVisible();
      await expect(anonPage.locator('#vitrin #soru-cevap a[href="/soru-cevap"]')).toHaveAttribute('href', '/soru-cevap');
      await expect(anonPage.locator('#siniflar a[href="/dersler/1"]')).toHaveAttribute('href', '/dersler/1');
      await expect(anonPage.locator('#seviyeler a[href="/dersler/1"]')).toHaveAttribute('href', '/dersler/1');
    }
    const anonAdminRedirect = await anonPage.request.get('/yonetim/bolum/ana-sayfa', { maxRedirects: 0 });
    expect(anonAdminRedirect.status()).toBe(302);
    expect(anonAdminRedirect.headers().location ?? '').toContain('/giris');

    // Unauthorized role (regular Admin) cannot see menu entry and gets 403 on GET & POST.
    await login(adminPage, data.users.admin);
    await adminPage.setViewportSize({ width: 1280, height: 900 });
    await adminPage.goto('/yonetim');
    await expect(adminPage.locator('a[href="/yonetim/bolum/ana-sayfa"]')).toHaveCount(0);
    adminWatcher.arm('/yonetim/bolum/ana-sayfa', 'GET', 403);
    const adminDirectGet = await adminPage.goto('/yonetim/bolum/ana-sayfa');
    expect(adminDirectGet?.status()).toBe(403);
    expect((await adminPage.request.post('/yonetim/bolum/ana-sayfa', {
      form: { _token: 'invalid', expected_version: '0' },
    })).status()).toBe(403);
    await assertClean(adminPage);

    // 2. SuperAdmin navigates via Site Yönetimi -> Ana sayfa bölümleri, inspects 390/1280, tests keyboard move, reorders & hides.
    await login(saOnePage, data.users.superadmin);
    await saOnePage.setViewportSize({ width: 1280, height: 900 });
    await saOnePage.goto('/yonetim');
    await openSiteManagementMenu(saOnePage);
    await saOnePage.locator('#nav-group-site a[href="/yonetim/bolum/ana-sayfa"]').click();
    await saOnePage.waitForURL(/\/yonetim\/bolum\/ana-sayfa$/);
    await expect(saOnePage.getByRole('heading', { level: 1, name: 'Ana sayfa bölümleri' })).toBeVisible();
    await expect(saOnePage.getByTestId('home-sections-layout-state')).toContainText('Kod varsayılanı etkin');

    // Verify fixed areas & lock messages are clearly displayed on the panel.
    await expect(saOnePage.locator('.admin-home-sections-fixed')).toContainText('Üst menü ve hesap çubuğu');
    await expect(saOnePage.locator('.admin-home-sections-fixed')).toContainText('Alt bilgi (Footer) ve yasal bağlantılar');
    await expect(saOnePage.getByTestId('home-section-row-hero')).toContainText('Sabit ilk konum');
    await expect(saOnePage.getByTestId('home-section-row-closing')).toContainText('Sabit son konum');

    // Measure 390 and 1280 px admin screen layout, unbroken long title wrap, and capture screenshots.
    for (const vp of HOME_SECTION_VIEWPORTS) {
      await saOnePage.setViewportSize({ width: vp.width, height: vp.height });
      await saOnePage.goto('/yonetim/bolum/ana-sayfa');
      await assertLayout(saOnePage);
      await assertNoHorizontalOverflow(saOnePage, '.admin-home-sections-page');
      // Verify long unbroken section title wraps cleanly inside its container without widening viewport.
      const unbrokenWrapOverflow = await saOnePage.evaluate(() => {
        const title = document.querySelector('.admin-home-section-row__title');
        if (!(title instanceof HTMLElement)) {
          return -1;
        }
        const orig = title.textContent ?? '';
        title.textContent = `UzunKesintisizBolumAdi${'X'.repeat(80)}`;
        const overflow = Math.max(
          document.documentElement.scrollWidth - document.documentElement.clientWidth,
          title.scrollWidth - title.clientWidth,
        );
        title.textContent = orig;
        return overflow;
      });
      expect(unbrokenWrapOverflow, `unbroken long section name overflow@${vp.name}`).toBeLessThanOrEqual(1);
      await shot(saOnePage, info, 'superadmin', 'home-sections', vp.name);
    }

    // Open safe GET preview at 390 and 1280 and verify it stays read-only & single h1.
    for (const vp of HOME_SECTION_VIEWPORTS) {
      await saOnePage.setViewportSize({ width: vp.width, height: vp.height });
      await saOnePage.goto('/yonetim/bolum/ana-sayfa/onizleme');
      await assertLayout(saOnePage);
      await assertNoHorizontalOverflow(saOnePage, '.admin-home-sections-preview-page');
      await shot(saOnePage, info, 'superadmin', 'home-sections-preview', vp.name);
    }

    // Second SuperAdmin session opens the same page concurrently while version = 0 (for stale form test below).
    await login(saTwoPage, data.users.superadmin);
    await saTwoPage.setViewportSize({ width: 1280, height: 900 });
    await saTwoPage.goto('/yonetim/bolum/ana-sayfa');
    const staleVersionBefore = await saTwoPage.locator('input[name="expected_version"]').inputValue();
    expect(staleVersionBefore).toBe('0');

    // Back in Session 1 at 1280: test missing CSRF rejection via direct POST first (still version 0).
    const missingCsrfResponse = await saOnePage.request.post('/yonetim/bolum/ana-sayfa', {
      form: { expected_version: '0' },
    });
    expect(missingCsrfResponse.status()).toBe(403);

    // Session 1 navigates to editor, uses keyboard focus + Enter on move buttons to reorder, hides 'seviyeler', and saves once.
    await saOnePage.goto('/yonetim/bolum/ana-sayfa');
    const haberlerUpBtn = saOnePage.getByTestId('home-section-row-haberler').getByRole('button', { name: /yukarı taşı/i });
    await haberlerUpBtn.focus();
    await expect(haberlerUpBtn).toBeFocused();
    await saOnePage.keyboard.press('Enter');
    await expect(haberlerUpBtn).toBeFocused();

    // Verify 'haberler' moved directly above 'her-ekran' in the DOM form order.
    const formOrderAfterMove = await saOnePage.locator('input[name="order[]"]').evaluateAll((inputs) =>
      inputs.map((i) => (i as HTMLInputElement).value),
    );
    expect(formOrderAfterMove.indexOf('haberler')).toBeLessThan(formOrderAfterMove.indexOf('her-ekran'));

    // Hide 'seviyeler' via visibility selector.
    await saOnePage.locator('#visibility-seviyeler').selectOption('0');

    // Submit single save button -> PRG redirect + flash.
    layoutRestored = false;
    await saOnePage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await saOnePage.waitForURL(/\/yonetim\/bolum\/ana-sayfa$/);
    await expect(saOnePage.locator('.admin-flash--success')).toContainText('Ana sayfa bölüm düzeni kaydedildi.');
    await expect(saOnePage.getByTestId('home-sections-version')).toHaveText('1');

    // 3. Separate anonymous context visits / at 390 and 1280: sees new order, hidden section absent, working CTAs.
    const expectedAfterHide = ['siniflar', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'haberler', 'her-ekran'];
    for (const vp of HOME_SECTION_VIEWPORTS) {
      await anonPage.setViewportSize({ width: vp.width, height: vp.height });
      await anonPage.goto('/');
      await assertLayout(anonPage);
      await assertNoHorizontalOverflow(anonPage, 'main');
      expect(await visibleSectionIds(anonPage)).toEqual(expectedAfterHide);
      await expect(anonPage.locator('#seviyeler')).toHaveCount(0);
      await expect(anonPage.locator('#haberler a[href="/blog"]')).toBeVisible();
      await expect(anonPage.locator('#haberler a[href="/haberler"]')).toBeVisible();
      await expect(anonPage.locator('#vitrin #soru-cevap a[href="/soru-cevap"]')).toHaveAttribute('href', '/soru-cevap');
      await expect(anonPage.locator('#siniflar a[href="/dersler/1"]')).toHaveAttribute('href', '/dersler/1');
      await shot(anonPage, info, 'anon', 'home-updated', vp.name);
    }

    // 4. Session 2 attempts to submit its previously opened stale form (version 0) -> 409 Conflict, does not overwrite Session 1!
    await saTwoPage.locator('#visibility-haberler').selectOption('0');
    saTwoWatcher.arm('/yonetim/bolum/ana-sayfa', 'POST', 409);
    const [conflictResponse] = await Promise.all([
      saTwoPage.waitForResponse((res) => new URL(res.url()).pathname === '/yonetim/bolum/ana-sayfa' && res.request().method() === 'POST'),
      saTwoPage.getByRole('button', { name: 'Düzeni kaydet' }).click(),
    ]);
    expect(conflictResponse.status()).toBe(409);
    await expect(saTwoPage.getByTestId('home-sections-error')).toContainText('güncellendi');
    await expect(saTwoPage.getByTestId('home-sections-version')).toHaveText('1');
    await assertClean(saTwoPage);

    // Anonymous homepage must still reflect Session 1's layout (stale form did not overwrite it).
    await anonPage.goto('/');
    expect(await visibleSectionIds(anonPage)).toEqual(expectedAfterHide);

    // 5. SuperAdmin Session 1 restores default order & visibility, saves once, and anonymous homepage returns to defaults.
    await saOnePage.goto('/yonetim/bolum/ana-sayfa');
    await saOnePage.getByRole('button', { name: 'Varsayılan sırayı forma yükle' }).click();
    await saOnePage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await saOnePage.waitForURL(/\/yonetim\/bolum\/ana-sayfa$/);
    await expect(saOnePage.locator('.admin-flash--success')).toContainText('Ana sayfa bölüm düzeni kaydedildi.');
    layoutRestored = true;
    await expect(saOnePage.getByTestId('home-sections-version')).toHaveText('2');
    await assertClean(saOnePage);

    for (const vp of HOME_SECTION_VIEWPORTS) {
      await anonPage.setViewportSize({ width: vp.width, height: vp.height });
      await anonPage.goto('/');
      await assertLayout(anonPage);
      await assertNoHorizontalOverflow(anonPage, 'main');
      expect(await visibleSectionIds(anonPage)).toEqual(DEFAULT_SECTION_IDS);
      await expect(anonPage.locator('#haberler a[href="/blog"]')).toBeVisible();
      await expect(anonPage.locator('#haberler a[href="/haberler"]')).toBeVisible();
      await expect(anonPage.locator('#vitrin #soru-cevap a[href="/soru-cevap"]')).toHaveAttribute('href', '/soru-cevap');
      await expect(anonPage.locator('#siniflar a[href="/dersler/1"]')).toHaveAttribute('href', '/dersler/1');
      await expect(anonPage.locator('#seviyeler a[href="/dersler/1"]')).toHaveAttribute('href', '/dersler/1');
      await shot(anonPage, info, 'anon', 'home-restored', vp.name);
    }
    await assertClean(anonPage);
  } finally {
    // Safety net: if an earlier step threw while layout was mutated, restore defaults cleanly.
    if (!layoutRestored && !saOnePage.isClosed()) {
      await saOnePage.goto('/yonetim/bolum/ana-sayfa').catch(() => {});
      const restoreBtn = saOnePage.getByRole('button', { name: 'Varsayılan sırayı forma yükle' });
      if (await restoreBtn.isVisible().catch(() => false)) {
        await restoreBtn.click().catch(() => {});
        await saOnePage.getByRole('button', { name: 'Düzeni kaydet' }).click().catch(() => {});
        await saOnePage.waitForURL(/\/yonetim\/bolum\/ana-sayfa$/).catch(() => {});
      }
    }
    await anonCtx.close().catch(() => {});
    await saOneCtx.close().catch(() => {});
    await saTwoCtx.close().catch(() => {});
    await adminCtx.close().catch(() => {});
  }
});
