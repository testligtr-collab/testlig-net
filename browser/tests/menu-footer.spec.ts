import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot, VIDEO_HOSTS } from './support';

const MENU_VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const DEFAULT_NAV = [
  { label: 'Ana Sayfa', href: '/' },
  { label: 'Sınıflar', href: '/dersler' },
  { label: 'Haberler', href: '/haberler' },
] as const;

const PUBLIC_SHELLS = [
  { path: '/', name: 'home', current: '/' },
  { path: '/dersler', name: 'dersler', current: '/dersler' },
  { path: '/haberler', name: 'haberler', current: '/haberler' },
  { path: '/blog', name: 'blog', current: null },
  { path: '/soru-cevap', name: 'soru-cevap', current: null },
  { path: '/giris', name: 'giris', current: null },
  { path: '/gizlilik', name: 'gizlilik', current: null },
] as const;

async function assertNoHorizontalOverflow(page: Page, rootSelector: string): Promise<void> {
  const metrics = await page.evaluate((sel) => {
    const root = document.querySelector(sel);
    const view = document.documentElement.clientWidth;
    const wrappedIssues = Array.from(document.querySelectorAll(
      '.admin-menu-footer-row__title, .admin-menu-footer-row__tech, .admin-menu-footer-row__lock, footer a, .site-nav a, .mobile-drawer a',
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

/**
 * Request-correlated status watcher (#246 pattern): consumes only the single expected
 * HTTP status for the armed pathname and HTTP method. No fixed waits or global filter.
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

async function openSiteManagementMenu(page: Page): Promise<void> {
  const toggle = page.getByRole('button', { name: 'Menü', exact: true });
  if (await toggle.isVisible()) {
    await toggle.click();
  }
  const siteGroup = page.locator('#nav-group-site');
  if ((await siteGroup.getAttribute('open')) === null) {
    await siteGroup.locator('summary').click();
  }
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

test('M29-cms Menü ve Footer: SuperAdmin reorder/hide, anon desktop & mobile drawer sync, rejections, conflict, and restore at 390/1280', async ({ browser }, info: TestInfo) => {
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
    // 1. Before any DB customization, verify baseline public shells & contracts.
    await anonPage.setViewportSize({ width: 1280, height: 900 });
    for (const shell of PUBLIC_SHELLS) {
      const resp = await anonPage.goto(shell.path);
      expect(resp?.status(), shell.path).toBe(200);
      const navLinks = anonPage.locator('nav[aria-label="Ana menü"] a');
      await expect(navLinks).toHaveCount(DEFAULT_NAV.length);
      for (const [idx, item] of DEFAULT_NAV.entries()) {
        await expect(navLinks.nth(idx)).toHaveText(item.label);
        await expect(navLinks.nth(idx)).toHaveAttribute('href', item.href);
      }
      await expect(anonPage.locator('footer a[href="/blog"]')).toHaveCount(1);
      await expect(anonPage.locator('footer a[href="/gizlilik"]')).toHaveCount(1);
    }

    const anonRedirect = await anonPage.request.get('/yonetim/bolum/menu-footer', { maxRedirects: 0 });
    expect(anonRedirect.status()).toBe(302);
    expect(anonRedirect.headers().location ?? '').toContain('/giris');

    // Unauthorized regular Admin gets 403 and sees no menu link.
    await login(adminPage, data.users.admin);
    await adminPage.setViewportSize({ width: 1280, height: 900 });
    await adminPage.goto('/yonetim');
    await expect(adminPage.locator('a[href="/yonetim/bolum/menu-footer"]')).toHaveCount(0);
    adminWatcher.arm('/yonetim/bolum/menu-footer', 'GET', 403);
    const deniedGet = await adminPage.goto('/yonetim/bolum/menu-footer');
    expect(deniedGet?.status()).toBe(403);
    expect((await adminPage.request.post('/yonetim/bolum/menu-footer', {
      form: { _token: 'invalid', expected_version: '0' },
    })).status()).toBe(403);
    await assertClean(adminPage);

    // 2. SuperAdmin navigates via Site Yönetimi -> Menü ve footer, measures 390/1280, tests long label wrap & keyboard move.
    await login(saOnePage, data.users.superadmin);
    await saOnePage.setViewportSize({ width: 1280, height: 900 });
    await saOnePage.goto('/yonetim');
    await openSiteManagementMenu(saOnePage);
    await saOnePage.locator('#nav-group-site a[href="/yonetim/bolum/menu-footer"]').click();
    await saOnePage.waitForURL(/\/yonetim\/bolum\/menu-footer$/);
    await expect(saOnePage.getByRole('heading', { level: 1, name: 'Menü ve footer' })).toBeVisible();
    await expect(saOnePage.getByTestId('menu-footer-layout-state')).toContainText('Kod varsayılanı etkin');

    // Locked areas and mandatory items clearly indicated.
    await expect(saOnePage.locator('.admin-menu-footer-fixed')).toContainText('Marka logosu ve ana sayfaya dönüş');
    await expect(saOnePage.locator('.admin-menu-footer-fixed')).toContainText('Üst çubuk ve çekmece hesap eylemleri');
    await expect(saOnePage.getByTestId('menu-footer-row-header_home')).toContainText('Konum kilitli');
    await expect(saOnePage.getByTestId('menu-footer-row-footer_legal_privacy')).toContainText('Zorunlu görünür');

    for (const vp of MENU_VIEWPORTS) {
      await saOnePage.setViewportSize({ width: vp.width, height: vp.height });
      await saOnePage.goto('/yonetim/bolum/menu-footer');
      await assertLayout(saOnePage);
      await assertNoHorizontalOverflow(saOnePage, '.admin-menu-footer-page');

      // Long unbroken label must wrap cleanly inside row without widening viewport.
      const wrapOverflow = await saOnePage.evaluate(() => {
        const title = document.querySelector('.admin-menu-footer-row__title');
        if (!(title instanceof HTMLElement)) {
          return -1;
        }
        const original = title.textContent ?? '';
        title.textContent = `UzunKesintisizMenuEtiketi${'M'.repeat(70)}`;
        const overflow = Math.max(
          document.documentElement.scrollWidth - document.documentElement.clientWidth,
          title.scrollWidth - title.clientWidth,
        );
        title.textContent = original;
        return overflow;
      });
      expect(wrapOverflow, `long label wrap@${vp.name}`).toBeLessThanOrEqual(1);
      await shot(saOnePage, info, 'superadmin', 'menu-footer', vp.name);

      await saOnePage.goto('/yonetim/bolum/menu-footer/gorunum');
      await assertLayout(saOnePage);
      await assertNoHorizontalOverflow(saOnePage, '.admin-menu-footer-preview-page');
      await shot(saOnePage, info, 'superadmin', 'menu-footer-preview', vp.name);
    }

    // Second SuperAdmin session opens the same page concurrently at version 0.
    await login(saTwoPage, data.users.superadmin);
    await saTwoPage.setViewportSize({ width: 1280, height: 900 });
    await saTwoPage.goto('/yonetim/bolum/menu-footer');
    expect(await saTwoPage.locator('input[name="expected_version"]').inputValue()).toBe('0');

    // Missing CSRF rejected with 403 before making any valid edit.
    expect((await saOnePage.request.post('/yonetim/bolum/menu-footer', {
      form: { expected_version: '0' },
    })).status()).toBe(403);

    // Session 1 moves 'Haberler' up before 'Sınıflar' via keyboard Enter, hides 'Blog' in footer, and saves once.
    await saOnePage.setViewportSize({ width: 1280, height: 900 });
    await saOnePage.goto('/yonetim/bolum/menu-footer');
    const newsUpBtn = saOnePage.getByTestId('menu-footer-row-header_news').getByRole('button', { name: /yukarı taşı/i });
    await newsUpBtn.focus();
    await expect(newsUpBtn).toBeFocused();
    await saOnePage.keyboard.press('Enter');
    // When Haberler becomes the first reorderable header item, its Yukarı taşı disables and focus shifts cleanly to Aşağı taşı.
    const newsDownBtn = saOnePage.getByTestId('menu-footer-row-header_news').getByRole('button', { name: /aşağı taşı/i });
    await expect(newsDownBtn).toBeFocused();

    const headerOrderAfterMove = await saOnePage
      .locator('[data-testid="menu-footer-group-header"] input[name="groups[header][]"]')
      .evaluateAll((nodes) => nodes.map((n) => (n as HTMLInputElement).value));
    expect(headerOrderAfterMove).toEqual(['header_home', 'header_news', 'header_catalog']);

    await saOnePage.locator('#visibility-footer_blog').selectOption('0');

    layoutRestored = false;
    await saOnePage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await saOnePage.waitForURL(/\/yonetim\/bolum\/menu-footer$/);
    await expect(saOnePage.locator('.admin-flash--success')).toContainText('Menü ve alt bilgi düzeni kaydedildi.');
    await expect(saOnePage.getByTestId('menu-footer-version')).toHaveText('1');
    await expect(saOnePage.getByTestId('menu-footer-layout-state')).toContainText('Özel düzen etkin');

    // 3. Separate anonymous context sees updated order on desktop & mobile drawer, hidden Blog absent from footer DOM.
    const updatedNav = [
      { label: 'Ana Sayfa', href: '/' },
      { label: 'Haberler', href: '/haberler' },
      { label: 'Sınıflar', href: '/dersler' },
    ] as const;

    for (const vp of MENU_VIEWPORTS) {
      await anonPage.setViewportSize({ width: vp.width, height: vp.height });
      for (const shell of ['/', '/dersler', '/haberler', '/gizlilik']) {
        await anonPage.goto(shell);
        await assertLayout(anonPage);
        await assertNoHorizontalOverflow(anonPage, 'body');

        // Hidden Blog footer link must be absent from DOM.
        await expect(anonPage.locator('footer a[href="/blog"]')).toHaveCount(0);
        // Legal and account links remain present in footer.
        await expect(anonPage.locator('footer a[href="/gizlilik"]')).toHaveAttribute('href', '/gizlilik');
        await expect(anonPage.locator('footer a[href="/kullanim-kosullari"]')).toHaveAttribute('href', '/kullanim-kosullari');
        await expect(anonPage.locator('footer a[href="/giris"]')).toHaveAttribute('href', '/giris');
        await expect(anonPage.locator('footer a[href="/kayit"]')).toHaveAttribute('href', '/kayit');

        if (vp.width < 1024) {
          const smallFooterTargets = await anonPage.locator('footer a').evaluateAll((nodes) =>
            nodes
              .map((n) => {
                const r = n.getBoundingClientRect();
                return { text: n.textContent?.trim() ?? '', height: r.height };
              })
              .filter((item) => item.height > 0 && item.height < 43.5),
          );
          expect(smallFooterTargets, `footer tap targets@${vp.name} on ${shell}`).toEqual([]);
        }

        if (vp.width >= 1280) {
          const desktopLinks = anonPage.locator('nav[aria-label="Ana menü"] a');
          await expect(desktopLinks).toHaveCount(3);
          for (const [idx, item] of updatedNav.entries()) {
            await expect(desktopLinks.nth(idx)).toHaveText(item.label);
            await expect(desktopLinks.nth(idx)).toHaveAttribute('href', item.href);
          }
          if (shell === '/') {
            await shot(anonPage, info, 'anon', 'menu-footer-updated', vp.name);
          }
        } else {
          const { toggle, drawer } = await openMobileDrawer(anonPage);
          const mobileLinks = anonPage.locator('nav[aria-label="Mobil ana menü"] a');
          await expect(mobileLinks).toHaveCount(3);
          for (const [idx, item] of updatedNav.entries()) {
            await expect(mobileLinks.nth(idx)).toHaveText(item.label);
            await expect(mobileLinks.nth(idx)).toHaveAttribute('href', item.href);
            const box = await mobileLinks.nth(idx).boundingBox();
            expect(box?.height ?? 0).toBeGreaterThanOrEqual(44);
          }
          await assertNoHorizontalOverflow(anonPage, 'body');
          if (shell === '/') {
            await shot(anonPage, info, 'anon', 'menu-footer-drawer-open', vp.name);
          }
          await mobileLinks.nth(0).focus();
          await expect(mobileLinks.nth(0)).toBeFocused();
          await anonPage.keyboard.press('Escape');
          await expect(drawer).toBeHidden();
          await expect(toggle).toHaveAttribute('aria-expanded', 'false');
          await expect(toggle).toBeFocused();
        }
      }
    }

    // Verify reordered navigation & remaining footer links navigate cleanly to real pages & anchors.
    await anonPage.setViewportSize({ width: 1280, height: 900 });
    await anonPage.goto('/');
    expect(await anonPage.locator('main section[id]').evaluateAll((nodes) => nodes.map((n) => n.id))).toEqual([
      'siniflar',
      'seviyeler',
      'vitrin',
      'icerikler',
      'ogretmenler',
      'kurumlar',
      'her-ekran',
      'haberler',
    ]);
    await anonPage.locator('nav[aria-label="Ana menü"]').getByRole('link', { name: 'Haberler' }).click();
    await anonPage.waitForURL(/\/haberler$/);
    await expect(anonPage.getByRole('heading', { level: 1, name: 'Haberler' })).toBeVisible();
    await anonPage.locator('footer a[href="/#kurumlar"]').first().click();
    await anonPage.waitForURL((url) => url.pathname === '/' && url.hash === '#kurumlar');
    await expect(anonPage.locator('#kurumlar')).toBeVisible();
    await anonPage.locator('footer a[href="/gizlilik"]').first().click();
    await anonPage.waitForURL(/\/gizlilik$/);
    await expect(anonPage.getByRole('heading', { level: 1 })).toBeVisible();

    // 4. Stale Session 2 form (expected_version = 0) gets 409 Conflict and never overwrites Session 1's layout.
    await saTwoPage.locator('#visibility-footer_news').selectOption('0');
    saTwoWatcher.arm('/yonetim/bolum/menu-footer', 'POST', 409);
    const [conflictResponse] = await Promise.all([
      saTwoPage.waitForResponse((res) => new URL(res.url()).pathname === '/yonetim/bolum/menu-footer' && res.request().method() === 'POST'),
      saTwoPage.getByRole('button', { name: 'Düzeni kaydet' }).click(),
    ]);
    expect(conflictResponse.status()).toBe(409);
    await expect(saTwoPage.getByTestId('menu-footer-error')).toContainText('güncellendi');
    await expect(saTwoPage.getByTestId('menu-footer-version')).toHaveText('1');
    await assertClean(saTwoPage);

    // Confirm anonymous visitor still sees Session 1's updated layout.
    await anonPage.goto('/');
    await expect(anonPage.locator('nav[aria-label="Ana menü"] a').nth(1)).toHaveText('Haberler');
    await expect(anonPage.locator('footer a[href="/blog"]')).toHaveCount(0);

    // 5. SuperAdmin restores defaults and saves -> visitor shells return to exact defaults.
    await saOnePage.goto('/yonetim/bolum/menu-footer');
    await saOnePage.getByRole('button', { name: 'Varsayılan sırayı forma yükle' }).click();
    await saOnePage.getByRole('button', { name: 'Düzeni kaydet' }).click();
    await saOnePage.waitForURL(/\/yonetim\/bolum\/menu-footer$/);
    await expect(saOnePage.locator('.admin-flash--success')).toContainText('Menü ve alt bilgi düzeni kaydedildi.');
    layoutRestored = true;
    await expect(saOnePage.getByTestId('menu-footer-version')).toHaveText('2');
    await expect(saOnePage.getByTestId('menu-footer-layout-state')).toContainText('Kod varsayılanı etkin');
    await assertClean(saOnePage);

    for (const vp of MENU_VIEWPORTS) {
      await anonPage.setViewportSize({ width: vp.width, height: vp.height });
      await anonPage.goto('/');
      await assertLayout(anonPage);
      await assertNoHorizontalOverflow(anonPage, 'body');
      await expect(anonPage.locator('footer a[href="/blog"]')).toHaveCount(1);
      if (vp.width >= 1280) {
        const links = anonPage.locator('nav[aria-label="Ana menü"] a');
        for (const [idx, item] of DEFAULT_NAV.entries()) {
          await expect(links.nth(idx)).toHaveText(item.label);
        }
        await shot(anonPage, info, 'anon', 'menu-footer-restored', vp.name);
      } else {
        const { drawer } = await openMobileDrawer(anonPage);
        const mLinks = drawer.locator('nav[aria-label="Mobil ana menü"] a');
        for (const [idx, item] of DEFAULT_NAV.entries()) {
          await expect(mLinks.nth(idx)).toHaveText(item.label);
        }
        await anonPage.keyboard.press('Escape');
        await shot(anonPage, info, 'anon', 'menu-footer-restored', vp.name);
      }
    }
    await assertClean(anonPage);
  } finally {
    if (!layoutRestored && !saOnePage.isClosed()) {
      await saOnePage.goto('/yonetim/bolum/menu-footer').catch(() => {});
      const restoreBtn = saOnePage.getByRole('button', { name: 'Varsayılan sırayı forma yükle' });
      if (await restoreBtn.isVisible().catch(() => false)) {
        await restoreBtn.click().catch(() => {});
        await saOnePage.getByRole('button', { name: 'Düzeni kaydet' }).click().catch(() => {});
        await saOnePage.waitForURL(/\/yonetim\/bolum\/menu-footer$/).catch(() => {});
      }
    }
    await anonCtx.close().catch(() => {});
    await saOneCtx.close().catch(() => {});
    await saTwoCtx.close().catch(() => {});
    await adminCtx.close().catch(() => {});
  }
});
