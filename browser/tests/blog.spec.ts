import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, openAdminNavGroup, shot, VIDEO_HOSTS, watch } from './support';

const BLOG_VIEWPORTS = [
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
      // Compare the root to its own box (not the viewport): a content column narrower
      // than the viewport must still not grow a horizontal scrollport of its own.
      rootOverflow: root instanceof HTMLElement ? root.scrollWidth - root.clientWidth : -1,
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

test('M27-news Blog real 5-step editorial workflow, dual-admin SoD, News isolation, and 390/1280 layout', async ({ browser }, info: TestInfo) => {
  test.setTimeout(180_000);
  const data = manifest();
  const unbrokenToken = 'uzunblogkesintisizsozcuk'.repeat(6);
  const blogTitle = `Sentetik Blog Yazisi ${data.paths.blogLongTitle}`;
  const blogSummary = `Sentetik ozet: ogrenciler icin odakli tekrar yontemleri ${unbrokenToken}`;
  const blogBody = `Ilk paragraf: duzenli tekrar kalici ogrenmeyi guclendirir.\n\nIkinci paragraf: ${unbrokenToken} kesintisiz kelime tasmadan sarilmalidir.`;

  // Unauthorized roles cannot open admin Blog routes or see Blog link in workspace navigation.
  for (const deniedEmail of [data.users.teacher, data.users.student]) {
    const ctx = await browser.newContext();
    const p = await ctx.newPage();
    await login(p, deniedEmail);
    expect((await p.request.get('/yonetim/blog')).status()).toBe(403);
    expect((await p.request.get('/yonetim/blog/yeni')).status()).toBe(403);
    expect((await p.request.post('/yonetim/blog/kategoriler', { form: { name: 'Yetkisiz' } })).status()).toBe(403);
    await p.goto('/calisma-alani');
    await expect(p.locator('#panel-sidebar a[href="/yonetim/blog"]')).toHaveCount(0);
    await ctx.close();
  }

  // Anonymous visitor starts on homepage -> Blog link -> /blog empty state, and is redirected off admin Blog routes.
  const anonCtx = await browser.newContext();
  const anonPage = await anonCtx.newPage();
  installVideoAbort(anonPage);
  const anonWatcher = await watchExpectedHttpStatus(anonPage);
  await anonPage.setViewportSize({ width: 1280, height: 900 });

  const anonAdminRedirect = await anonPage.request.get('/yonetim/blog', { maxRedirects: 0 });
  expect(anonAdminRedirect.status()).toBe(302);
  expect(anonAdminRedirect.headers().location ?? '').toContain('/giris');

  await anonPage.goto('/');
  await expect(anonPage.locator('#soru-cevap a[href="/soru-cevap"]')).toBeVisible();
  const homeBlogLink = anonPage.locator('#haberler a[href="/blog"]');
  await expect(homeBlogLink).toBeVisible();
  await homeBlogLink.click();
  await expect(anonPage).toHaveURL(/\/blog$/);
  await expect(anonPage.locator('[data-testid="public-blog-empty"]')).toContainText('Henüz yayımlanmış blog yazısı yok.');

  // Ensure at least one published News item exists so bidirectional News <-> Blog isolation is verified even standalone.
  const authorCtx = await browser.newContext();
  const authorPage = await authorCtx.newPage();
  installVideoAbort(authorPage);
  const authorWatcher = await watchExpectedHttpStatus(authorPage);
  await login(authorPage, data.users.admin);
  await authorPage.setViewportSize({ width: 1280, height: 900 });

  const publisherCtx = await browser.newContext();
  const publisherPage = await publisherCtx.newPage();
  installVideoAbort(publisherPage);
  await watch(publisherPage);
  await login(publisherPage, data.users.secondAdmin);
  await publisherPage.setViewportSize({ width: 1280, height: 900 });

  await anonPage.goto('/haberler');
  let isolatedNewsTitle = 'Ornek platform haberi';
  let isolatedNewsPath = '/haberler/ornek-platform-haberi';
  const existingNewsCard = anonPage.locator('a[href="/haberler/ornek-platform-haberi"]');
  if ((await existingNewsCard.count()) === 0) {
    isolatedNewsTitle = 'Blog Izolasyon Haberi';
    isolatedNewsPath = '/haberler/blog-izolasyon-haberi';
    await authorPage.goto('/yonetim/haberler');
    await authorPage.locator('#news-category-name').fill('Izolasyon Haber Kategorisi');
    await authorPage.getByRole('button', { name: 'Kategori ekle' }).click();
    await authorPage.waitForURL('/yonetim/haberler');
    await authorPage.goto('/yonetim/haberler/yeni');
    await authorPage.locator('input[name="title"]').fill(isolatedNewsTitle);
    await authorPage.locator('input[name="summary"]').fill('Bu haber blog listesine hicbir zaman dusmemelidir.');
    await authorPage.locator('textarea[name="body"]').fill('Haber metni yalniz haberler alaninda yer alir.');
    await authorPage.locator('select[name="category_id"]').selectOption({ label: 'Izolasyon Haber Kategorisi' });
    await authorPage.getByRole('button', { name: 'Taslağı kaydet' }).click();
    await authorPage.getByRole('button', { name: 'İncelemeye gönder' }).click();
    const newsDetailPath = new URL(authorPage.url()).pathname;
    await publisherPage.goto(newsDetailPath);
    await publisherPage.getByRole('button', { name: 'Yayımla' }).click();
  }

  // Step 1: Author navigates via Site Yönetimi -> Blog, creates category and draft (checking labels, focus & 422 HTML guard).
  await authorPage.goto('/yonetim');
  await openAdminNavGroup(authorPage, 'site');
  const siteGroup = authorPage.locator('#nav-group-site');
  const blogNavLink = siteGroup.getByRole('link', { name: 'Blog' });
  await blogNavLink.focus();
  await expect(blogNavLink).toBeFocused();
  await blogNavLink.click();
  await expect(authorPage).toHaveURL(/\/yonetim\/blog$/);
  await expect(authorPage.locator('#panel-sidebar a[href="/yonetim/blog"]')).toHaveAttribute('aria-current', 'page');

  const categoryInput = authorPage.getByLabel('Kategori adı', { exact: true });
  await expect(categoryInput).toHaveAttribute('id', 'blog-category-name');
  await categoryInput.fill(data.paths.blogLongCategory);
  await authorPage.getByRole('button', { name: 'Kategori ekle' }).click();
  await expect(authorPage.locator('.aui-blog-categories__list')).toContainText(data.paths.blogLongCategory);

  await authorPage.getByRole('link', { name: /Yeni yazı/ }).click();
  await expect(authorPage).toHaveURL(/\/yonetim\/blog\/yeni$/);

  const titleInput = authorPage.getByLabel('Başlık', { exact: true });
  await expect(titleInput).toHaveAttribute('id', 'blog-title');
  await titleInput.focus();
  await expect(titleInput).toBeFocused();
  await expect(authorPage.getByLabel('Kısa özet', { exact: true })).toHaveAttribute('id', 'blog-summary');
  await expect(authorPage.getByLabel('Kategori', { exact: true })).toHaveAttribute('id', 'blog-category');
  await expect(authorPage.getByLabel('Yazı metni', { exact: true })).toHaveAttribute('id', 'blog-body');

  // HTML tag validation check (422) before valid draft creation.
  await titleInput.fill('Gecersiz HTML Denemesi');
  await authorPage.getByLabel('Kısa özet', { exact: true }).fill('Normal ozet metni burada yer alir.');
  await authorPage.getByLabel('Yazı metni', { exact: true }).fill('Normal govde <script>alert(1)</script> icerdigi icin reddedilir.');
  authorWatcher.arm('/yonetim/blog', 'POST', 422);
  await authorPage.getByRole('button', { name: 'Taslağı kaydet' }).click();
  await expect(authorPage.locator('[role="alert"]')).toContainText('HTML etiketi veya < > karakteri içeremez.');

  for (const vp of BLOG_VIEWPORTS) {
    await authorPage.setViewportSize(vp);
    await assertLayout(authorPage);
    await assertNoHorizontalOverflow(authorPage, '.aui-blog-form');
    await shot(authorPage, info, 'blog-admin', 'form', vp.name);
  }
  await authorPage.setViewportSize({ width: 1280, height: 900 });

  await authorPage.getByLabel('Başlık', { exact: true }).fill(blogTitle);
  await authorPage.getByLabel('Kısa özet', { exact: true }).fill(blogSummary);
  await authorPage.getByLabel('Kategori', { exact: true }).selectOption({ label: data.paths.blogLongCategory });
  await authorPage.getByLabel('Yazı metni', { exact: true }).fill(blogBody);
  await authorPage.getByRole('button', { name: 'Taslağı kaydet' }).click();
  await expect(authorPage).toHaveURL(/\/yonetim\/blog\/[0-9a-f-]+$/);
  await expect(authorPage.locator('[data-testid="blog-status-badge"]')).toHaveText('Taslak');

  const adminDetailPath = new URL(authorPage.url()).pathname;
  const blogId = adminDetailPath.split('/').pop() ?? '';
  expect(blogId).toMatch(/^[0-9a-f-]+$/);
  const slugText = ((await authorPage.locator('code', { hasText: '/blog/' }).first().textContent()) ?? '').trim();
  expect(slugText).toMatch(/^\/blog\/[a-z0-9-]+$/);

  // Step 2: Author opens preview (/yonetim/blog/{id}/gorunum); anon cannot view list, direct slug (404), or preview (302).
  await authorPage.getByRole('link', { name: 'Önizleme', exact: true }).click();
  await expect(authorPage).toHaveURL(new RegExp(`/yonetim/blog/${blogId}/gorunum$`));
  await expect(authorPage.locator('[data-testid="public-blog-detail"]')).toContainText('Sentetik Blog Yazisi');
  await expect(authorPage.locator('[data-testid="public-blog-body"]')).toContainText('Ilk paragraf');
  await authorPage.getByRole('link', { name: 'Yazıya dön' }).click();
  await expect(authorPage).toHaveURL(new RegExp(`${adminDetailPath}$`));

  const anonPreviewResp = await anonPage.request.get(`/yonetim/blog/${blogId}/gorunum`, { maxRedirects: 0 });
  expect(anonPreviewResp.status()).toBe(302);
  expect(anonPreviewResp.headers().location ?? '').toContain('/giris');

  await anonPage.goto('/blog');
  await expect(anonPage.locator('body')).not.toContainText('Sentetik Blog Yazisi');
  anonWatcher.arm(slugText, 'GET', 404);
  const draftPublicResp = await anonPage.goto(slugText);
  expect(draftPublicResp?.status()).toBe(404);

  // Step 3: Author UI blocks self-publish and direct POST self-publish returns HTTP 403; Second Admin publishes.
  await expect(authorPage.locator('[data-testid="blog-publish-form"] button')).toBeDisabled();
  await expect(authorPage.locator('[data-testid="blog-sod-note"]')).toBeVisible();
  const authorPublishToken = await authorPage.locator('#blog-publish-token').inputValue();
  const selfPublishResp = await authorPage.request.post(`/yonetim/blog/${blogId}/yayimla`, {
    form: {
      _token: authorPublishToken,
      expected_version: '0',
      expected_status: 'draft',
    },
  });
  expect(selfPublishResp.status()).toBe(403);

  await publisherPage.goto(adminDetailPath);
  const publishBtn = publisherPage.locator('[data-testid="blog-publish-form"] button');
  await expect(publishBtn).toBeEnabled();
  await publishBtn.click();
  await expect(publisherPage).toHaveURL(new RegExp(`${adminDetailPath}$`));
  await expect(publisherPage.locator('[data-testid="blog-status-badge"]')).toHaveText('Yayında');

  for (const vp of BLOG_VIEWPORTS) {
    await publisherPage.setViewportSize(vp);
    await publisherPage.goto('/yonetim/blog?durum=yayinda');
    await assertLayout(publisherPage);
    await assertNoHorizontalOverflow(publisherPage, '.aui-blog');
    await shot(publisherPage, info, 'blog-admin', 'liste', vp.name);

    await publisherPage.goto(adminDetailPath);
    await assertLayout(publisherPage);
    await assertNoHorizontalOverflow(publisherPage, '.aui-blog-show');
    await shot(publisherPage, info, 'blog-admin', 'detay', vp.name);
  }
  await publisherPage.setViewportSize({ width: 1280, height: 900 });

  // Step 4: Visitor clicks Blog from homepage -> /blog -> /blog/{slug}; verifies News <-> Blog isolation.
  await anonPage.goto('/');
  await expect(anonPage.locator('body')).not.toContainText('Sentetik Blog Yazisi');
  await anonPage.locator('#haberler a[href="/blog"]').click();
  await expect(anonPage).toHaveURL(/\/blog$/);
  await expect(anonPage.locator('[data-testid="public-blog-list"]')).toContainText('Sentetik Blog Yazisi');
  await expect(anonPage.locator('body')).not.toContainText(isolatedNewsTitle);

  for (const vp of BLOG_VIEWPORTS) {
    await anonPage.setViewportSize(vp);
    await anonPage.goto('/blog');
    await assertLayout(anonPage);
    await assertNoHorizontalOverflow(anonPage, '.public-blog-page');
    await shot(anonPage, info, 'blog-public', 'liste', vp.name);
  }
  await anonPage.setViewportSize({ width: 1280, height: 900 });

  await anonPage.locator('.public-blog-card__link', { hasText: 'Sentetik Blog Yazisi' }).click();
  await expect(anonPage).toHaveURL(new RegExp(`${slugText}$`));
  await expect(anonPage.getByRole('heading', { level: 1 })).toContainText('Sentetik Blog Yazisi');
  await expect(anonPage.locator('[data-testid="public-blog-detail"]')).toContainText(data.paths.blogLongCategory);
  await expect(anonPage.locator('[data-testid="public-blog-detail"]')).toContainText('Sentetik ozet:');
  await expect(anonPage.locator('[data-testid="public-blog-body"]')).toContainText(unbrokenToken);

  for (const vp of BLOG_VIEWPORTS) {
    await anonPage.setViewportSize(vp);
    await assertLayout(anonPage);
    await assertNoHorizontalOverflow(anonPage, '.public-blog-page');
    await shot(anonPage, info, 'blog-public', 'detay', vp.name);
  }
  await anonPage.setViewportSize({ width: 1280, height: 900 });

  // Bidirectional News isolation check.
  await anonPage.goto('/haberler');
  await expect(anonPage.locator('body')).toContainText(isolatedNewsTitle);
  await expect(anonPage.locator('body')).not.toContainText('Sentetik Blog Yazisi');
  const blogAsNewsSlugPath = slugText.replace(/^\/blog\//, '/haberler/');
  anonWatcher.arm(blogAsNewsSlugPath, 'GET', 404);
  expect((await anonPage.goto(blogAsNewsSlugPath))?.status()).toBe(404);

  const newsAsBlogSlugPath = isolatedNewsPath.replace(/^\/haberler\//, '/blog/');
  anonWatcher.arm(newsAsBlogSlugPath, 'GET', 404);
  expect((await anonPage.goto(newsAsBlogSlugPath))?.status()).toBe(404);

  // Step 5: Unpublish closes visitor list and detail (404).
  await publisherPage.goto(adminDetailPath);
  await publisherPage.getByRole('button', { name: 'Yayından kaldır' }).click();
  await expect(publisherPage.locator('[data-testid="blog-status-badge"]')).toHaveText('Yayından kaldırıldı');

  await anonPage.goto('/blog');
  await expect(anonPage.locator('body')).not.toContainText('Sentetik Blog Yazisi');
  await expect(anonPage.locator('[data-testid="public-blog-empty"]')).toContainText('Henüz yayımlanmış blog yazısı yok.');
  anonWatcher.arm(slugText, 'GET', 404);
  const afterUnpublishResp = await anonPage.goto(slugText);
  expect(afterUnpublishResp?.status()).toBe(404);

  await assertClean(anonPage);
  await assertClean(authorPage);
  await assertClean(publisherPage);
  await anonCtx.close();
  await authorCtx.close();
  await publisherCtx.close();
});
