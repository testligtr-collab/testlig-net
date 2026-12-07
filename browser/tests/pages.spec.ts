import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot, VIDEO_HOSTS, watch } from './support';

const PAGE_VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

async function assertNoHorizontalOverflow(page: Page, selector: string): Promise<void> {
  const metrics = await page.evaluate((sel) => {
    const root = document.querySelector(sel);
    const view = document.documentElement.clientWidth;
    return {
      ok: root instanceof HTMLElement,
      docOverflow: document.documentElement.scrollWidth - view,
      rootOverflow: root instanceof HTMLElement ? root.scrollWidth - view : -1,
    };
  }, selector);
  expect(metrics.ok, `${selector} missing`).toBe(true);
  expect(metrics.docOverflow, `${selector} document scrollWidth`).toBeLessThanOrEqual(1);
  expect(metrics.rootOverflow, `${selector} root scrollWidth`).toBeLessThanOrEqual(1);
}

/**
 * Request-correlated status watcher (#246 pattern): ignores only the single expected
 * 403/404/422 console log for the armed pathname and HTTP method. No global filter
 * or broad 403 exception.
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
    if (
      pending
      && locationPathname === pending.path
      && text.includes(`status of ${pending.status}`)
    ) {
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

test('M29-cms Sayfalar SuperAdmin lifecycle, visitor route, slug lock, and 390/1280 layout', async ({ browser }, info: TestInfo) => {
  test.setTimeout(180_000);
  const data = manifest();
  const unbrokenToken = 'uzunsayfakesintisizsozcuk'.repeat(4);
  const pageTitle = `Sentetik Bilgilendirme Sayfasi ${unbrokenToken}`;
  const pageSlug = 'sentetik-bilgilendirme';
  const visitorPath = `/sayfalar/${pageSlug}`;
  const pageSummary = `Sentetik ozet: bu sayfa yalnizca tarayici kabulunde kullanilir ${unbrokenToken}`;
  const pageBody = `Ilk paragraf: sentetik sayfa govdesi burada baslar.\n\nIkinci paragraf: ${unbrokenToken} kesintisiz kelime tasmadan sarilmalidir.`;
  const updatedBody = 'Guncellenmis govde: ayni adreste yeniden yayimlanan sentetik metin.';

  // Only the SuperAdmin gate opens Sayfalar: normal Admin, Teacher and Student get 403 everywhere.
  for (const deniedEmail of [data.users.admin, data.users.teacher, data.users.student]) {
    const ctx = await browser.newContext();
    const p = await ctx.newPage();
    await login(p, deniedEmail);
    expect((await p.request.get('/yonetim/bolum/sayfalar')).status()).toBe(403);
    expect((await p.request.get('/yonetim/bolum/sayfalar/yeni')).status()).toBe(403);
    expect((await p.request.post('/yonetim/bolum/sayfalar', { form: { title: 'Yetkisiz' } })).status()).toBe(403);
    await p.goto('/yonetim');
    await expect(p.locator('#panel-sidebar a[href="/yonetim/bolum/sayfalar"]')).toHaveCount(0);
    await ctx.close();
  }

  // Anonymous: admin routes redirect to login; unknown visitor slug is a controlled 404; legal pages stay put.
  const anonCtx = await browser.newContext();
  const anonPage = await anonCtx.newPage();
  installVideoAbort(anonPage);
  const anonWatcher = await watchExpectedHttpStatus(anonPage);
  await anonPage.setViewportSize({ width: 1280, height: 900 });

  const anonAdminRedirect = await anonPage.request.get('/yonetim/bolum/sayfalar', { maxRedirects: 0 });
  expect(anonAdminRedirect.status()).toBe(302);
  expect(anonAdminRedirect.headers().location ?? '').toContain('/giris');

  anonWatcher.arm('/sayfalar/boyle-bir-sayfa-yok', 'GET', 404);
  expect((await anonPage.goto('/sayfalar/boyle-bir-sayfa-yok'))?.status()).toBe(404);

  await anonPage.goto('/gizlilik');
  await expect(anonPage.getByRole('heading', { level: 1 })).toContainText('Gizlilik');

  // Step 1: SuperAdmin navigates Site Yönetimi -> Sayfalar and creates a draft through the real form.
  const saCtx = await browser.newContext();
  const saPage = await saCtx.newPage();
  installVideoAbort(saPage);
  const saWatcher = await watchExpectedHttpStatus(saPage);
  await login(saPage, data.users.superadmin);
  await saPage.setViewportSize({ width: 1280, height: 900 });

  await saPage.goto('/yonetim');
  const siteGroup = saPage.locator('#nav-group-site');
  if ((await siteGroup.getAttribute('open')) === null) {
    await siteGroup.locator('summary').click();
  }
  const pagesNavLink = siteGroup.getByRole('link', { name: 'Sayfalar' });
  await pagesNavLink.focus();
  await expect(pagesNavLink).toBeFocused();
  await pagesNavLink.click();
  await expect(saPage).toHaveURL(/\/yonetim\/bolum\/sayfalar$/);
  await expect(saPage.locator('#panel-sidebar a[href="/yonetim/bolum/sayfalar"]')).toHaveAttribute('aria-current', 'page');
  await expect(saPage.locator('.admin-pages-list')).toContainText('Henüz sayfa yok');

  await saPage.getByRole('link', { name: /Yeni sayfa/ }).click();
  await expect(saPage).toHaveURL(/\/yonetim\/bolum\/sayfalar\/yeni$/);

  const titleInput = saPage.getByLabel('Başlık', { exact: true });
  await expect(titleInput).toHaveAttribute('id', 'page-title');
  await titleInput.focus();
  await expect(titleInput).toBeFocused();
  await expect(saPage.getByLabel('Sayfa adresi', { exact: true })).toHaveAttribute('id', 'page-slug');
  await expect(saPage.getByLabel('Kısa özet', { exact: true })).toHaveAttribute('id', 'page-summary');
  await expect(saPage.getByLabel('Sayfa metni', { exact: true })).toHaveAttribute('id', 'page-body');

  // HTML tag validation check (422) before valid draft creation.
  await titleInput.fill('Gecersiz HTML Denemesi');
  await saPage.getByLabel('Sayfa adresi', { exact: true }).fill('gecersiz-html');
  await saPage.getByLabel('Kısa özet', { exact: true }).fill('Normal ozet metni burada yer alir.');
  await saPage.getByLabel('Sayfa metni', { exact: true }).fill('Normal govde <script>alert(1)</script> icerdigi icin reddedilir.');
  saWatcher.arm('/yonetim/bolum/sayfalar', 'POST', 422);
  await saPage.getByRole('button', { name: 'Taslağı kaydet' }).click();
  await expect(saPage.locator('[role="alert"]')).toContainText('HTML etiketi veya < > karakteri içeremez.');

  for (const vp of PAGE_VIEWPORTS) {
    await saPage.setViewportSize(vp);
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-pages-form-page');
    await shot(saPage, info, 'pages-admin', 'form', vp.name);
  }
  await saPage.setViewportSize({ width: 1280, height: 900 });

  await saPage.getByLabel('Başlık', { exact: true }).fill(pageTitle);
  await saPage.getByLabel('Sayfa adresi', { exact: true }).fill(pageSlug);
  await saPage.getByLabel('Kısa özet', { exact: true }).fill(pageSummary);
  await saPage.getByLabel('Sayfa metni', { exact: true }).fill(pageBody);
  await saPage.getByRole('button', { name: 'Taslağı kaydet' }).click();
  await expect(saPage).toHaveURL(/\/yonetim\/bolum\/sayfalar\/[0-9a-f-]+$/);
  await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Taslak');

  const adminDetailPath = new URL(saPage.url()).pathname;
  const pageId = adminDetailPath.split('/').pop() ?? '';
  expect(pageId).toMatch(/^[0-9a-f-]+$/);
  const shownVisitorPath = ((await saPage.locator('.admin-pages-show-public code').first().textContent()) ?? '').trim();
  expect(shownVisitorPath).toBe(visitorPath);

  // Step 2: Authorized preview renders the visitor template; anonymous is kept out and the draft URL 404s.
  await saPage.getByRole('link', { name: 'Önizleme', exact: true }).click();
  await expect(saPage).toHaveURL(new RegExp(`/yonetim/bolum/sayfalar/${pageId}/gorunum$`));
  await expect(saPage.locator('[data-testid="public-page-detail"]')).toContainText('Sentetik Bilgilendirme Sayfasi');
  await expect(saPage.locator('[data-testid="public-page-body"]')).toContainText('Ilk paragraf');

  for (const vp of PAGE_VIEWPORTS) {
    await saPage.setViewportSize(vp);
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-pages-preview-surface');
    await shot(saPage, info, 'pages-admin', 'onizleme', vp.name);
  }
  await saPage.setViewportSize({ width: 1280, height: 900 });
  await saPage.getByRole('link', { name: 'Sayfaya dön' }).click();
  await expect(saPage).toHaveURL(new RegExp(`${adminDetailPath}$`));

  const anonPreviewResp = await anonPage.request.get(`/yonetim/bolum/sayfalar/${pageId}/gorunum`, { maxRedirects: 0 });
  expect(anonPreviewResp.status()).toBe(302);
  expect(anonPreviewResp.headers().location ?? '').toContain('/giris');

  anonWatcher.arm(visitorPath, 'GET', 404);
  expect((await anonPage.goto(visitorPath))?.status()).toBe(404);
  expect(await (await anonPage.request.get('/sitemap.xml')).text()).not.toContain(visitorPath);

  // Missing CSRF on a write is rejected with 403 and changes nothing.
  expect((await saPage.request.post(`${adminDetailPath}/yayimla`, {
    form: { expected_version: '0', expected_status: 'draft' },
  })).status()).toBe(403);
  await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Taslak');

  // Conflicting slug is a clear 422 form error.
  await saPage.goto('/yonetim/bolum/sayfalar/yeni');
  await saPage.getByLabel('Başlık', { exact: true }).fill('Cakisan Adres Denemesi');
  await saPage.getByLabel('Sayfa adresi', { exact: true }).fill(pageSlug);
  await saPage.getByLabel('Kısa özet', { exact: true }).fill('Ayni adres ikinci kez kullanilamaz.');
  await saPage.getByLabel('Sayfa metni', { exact: true }).fill('Cakisan adres sunucu tarafinda reddedilmelidir.');
  saWatcher.arm('/yonetim/bolum/sayfalar', 'POST', 422);
  await saPage.getByRole('button', { name: 'Taslağı kaydet' }).click();
  await expect(saPage.locator('[role="alert"]')).toContainText('başka bir sayfada kullanılıyor');

  // Step 3: Publish from the detail screen; the anonymous visitor opens the exact URL shown in admin.
  await saPage.goto(adminDetailPath);
  await saPage.getByRole('button', { name: 'Yayımla' }).click();
  await expect(saPage).toHaveURL(new RegExp(`${adminDetailPath}$`));
  await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayında');
  await expect(saPage.locator(`a[href="${visitorPath}"]`)).toBeVisible();
  await expect(saPage.locator('[data-testid="page-edit-locked-note"]')).toContainText('önce yayından kaldırın');

  for (const vp of PAGE_VIEWPORTS) {
    await saPage.setViewportSize(vp);
    await saPage.goto('/yonetim/bolum/sayfalar?durum=yayinda');
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-pages-page');
    await shot(saPage, info, 'pages-admin', 'liste', vp.name);

    await saPage.goto(adminDetailPath);
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-pages-show-page');
    await shot(saPage, info, 'pages-admin', 'detay', vp.name);
  }
  await saPage.setViewportSize({ width: 1280, height: 900 });

  await anonPage.goto(visitorPath);
  await expect(anonPage.getByRole('heading', { level: 1 })).toContainText('Sentetik Bilgilendirme Sayfasi');
  await expect(anonPage.locator('[data-testid="public-page-detail"]')).toContainText('Sentetik ozet:');
  await expect(anonPage.locator('[data-testid="public-page-body"]')).toContainText(unbrokenToken);
  expect(await (await anonPage.request.get('/sitemap.xml')).text()).toContain(visitorPath);

  for (const vp of PAGE_VIEWPORTS) {
    await anonPage.setViewportSize(vp);
    await assertLayout(anonPage);
    await assertNoHorizontalOverflow(anonPage, '.public-page-wrap');
    await shot(anonPage, info, 'pages-public', 'detay', vp.name);
  }
  await anonPage.setViewportSize({ width: 1280, height: 900 });

  // Step 5: Unpublish closes the URL; edit keeps the locked slug; republish serves updated content at the same URL.
  await saPage.goto(adminDetailPath);
  await saPage.getByRole('button', { name: 'Yayından kaldır' }).click();
  await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayından kaldırıldı');

  anonWatcher.arm(visitorPath, 'GET', 404);
  expect((await anonPage.goto(visitorPath))?.status()).toBe(404);
  expect(await (await anonPage.request.get('/sitemap.xml')).text()).not.toContain(visitorPath);

  await saPage.getByRole('link', { name: 'Sayfayı düzenle' }).click();
  await expect(saPage).toHaveURL(new RegExp(`${adminDetailPath}/duzenle$`));
  await expect(saPage.getByLabel('Sayfa adresi', { exact: true })).toBeDisabled();
  await saPage.getByLabel('Başlık', { exact: true }).fill('Guncellenmis Sentetik Sayfa');
  await saPage.getByLabel('Sayfa metni', { exact: true }).fill(updatedBody);
  await saPage.getByRole('button', { name: 'Değişiklikleri kaydet' }).click();
  await expect(saPage).toHaveURL(new RegExp(`${adminDetailPath}$`));
  await expect(saPage.locator('body')).toContainText(visitorPath);

  await saPage.getByRole('button', { name: 'Yayımla' }).click();
  await expect(saPage.locator('[data-testid="page-status-badge"]')).toHaveText('Yayında');

  await anonPage.goto(visitorPath);
  await expect(anonPage.getByRole('heading', { level: 1 })).toContainText('Guncellenmis Sentetik Sayfa');
  await expect(anonPage.locator('[data-testid="public-page-body"]')).toContainText('Guncellenmis govde:');

  await assertClean(anonPage);
  await assertClean(saPage);
  await anonCtx.close();
  await saCtx.close();
});
