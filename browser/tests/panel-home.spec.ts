import { expect, test, type Browser, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, matchesHomePlaceholder, shot, watch } from './support';

const HOME_VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

test('home placeholder matcher ignores Turkish taken words but catches real tokens', () => {
  expect(matchesHomePlaceholder('Toplam: NaN')).toBe(true);
  expect(matchesHomePlaceholder('Son değer: null')).toBe(true);
  expect(matchesHomePlaceholder('state is undefined here')).toBe(true);
  expect(matchesHomePlaceholder('lorem ipsum dolor')).toBe(true);
  expect(matchesHomePlaceholder('örnek veri kartı')).toBe(true);
  expect(matchesHomePlaceholder('alınan içerik')).toBe(false);
  expect(matchesHomePlaceholder('Son 7 günde yayına alınan içerikleriniz.')).toBe(false);
  expect(matchesHomePlaceholder('nanotech lab')).toBe(false);
});

async function openAs(browser: Browser, email: string): Promise<{ page: Page; close: () => Promise<void> }> {
  const context = await browser.newContext();
  const page = await context.newPage();
  installVideoAbort(page);
  await watch(page);
  await login(page, email);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  return { page, close: () => context.close() };
}

async function checkHome(page: Page, info: TestInfo, role: string, path: string): Promise<void> {
  for (const viewport of HOME_VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    const response = await page.goto(path);
    expect(response?.status()).toBe(200);
    await assertLayout(page);
    expect(matchesHomePlaceholder(await page.getByRole('main').innerText())).toBe(false);
    await shot(page, info, role, 'ana-sayfa', viewport.name);
  }
}

test('teacher home puts own classroom work above content and hides unauthorized views', async ({ browser }, info) => {
  const data = manifest();
  const session = await openAs(browser, data.users.evaluateTeacher);
  const page = session.page;
  await checkHome(page, info, 'teacher-home', '/calisma-alani');

  const teacher = page.locator('[data-section="teacher"]');
  await expect(teacher).toBeVisible();
  await expect(teacher.getByRole('heading', { level: 2, name: 'Sınıflarım' })).toBeVisible();
  await expect(teacher.locator(`a[href="${data.paths.evaluateSubmissionWait}"]`)).toHaveCount(1);
  await expect(teacher.locator(`a[href="${data.paths.evaluateSubmissionReviewed}"]`)).toHaveCount(0);
  await expect(teacher.locator(`a[href="${data.paths.evaluateSubmissionRework}"]`)).toHaveCount(0);
  await expect(teacher.getByRole('link', { name: '+ Ödev ver' })).toHaveCount(0);
  await expect(page.locator('.pui-page-head__actions a.v3-btn--solid[href="/ogretmen/odevler/yeni"]')).toHaveCount(1);
  await expect(teacher.getByRole('link', { name: 'Hepsini gör' })).toHaveAttribute('href', '/ogretmen/odevler');
  await expect(page.getByRole('navigation', { name: 'Çalışma alanı görünümü' })).toHaveCount(0);
  const summary = page.getByRole('heading', { level: 2, name: 'Bugün' });
  if (await summary.count() > 0) {
    const teacherBox = await teacher.boundingBox();
    const summaryBox = await summary.boundingBox();
    expect(teacherBox!.y).toBeLessThan(summaryBox!.y);
  }

  const tabs = page.getByRole('navigation', { name: 'Çalışma alanı görünümü' });
  await expect(tabs.getByRole('link', { name: 'İnceleme' })).toHaveCount(0);
  await expect(tabs.getByRole('link', { name: 'Soru-cevap' })).toHaveCount(0);
  for (const view of ['inceleme', 'soru-cevap']) {
    expect((await page.request.get(`/calisma-alani?gorunum=${view}`)).status()).toBe(404);
  }
  await assertClean(page);
  await session.close();
});

test('moderator and expert see only the workspace views their role opens', async ({ browser }, info) => {
  const data = manifest();
  const moderator = await openAs(browser, data.users.moderator);
  await moderator.page.setViewportSize({ width: 1280, height: 900 });
  await moderator.page.goto('/calisma-alani');
  const modTabs = moderator.page.getByRole('navigation', { name: 'Çalışma alanı görünümü' });
  await expect(modTabs.getByRole('link', { name: 'Hepsi' })).toHaveAttribute('aria-current', 'page');
  // Moderatör kısıtlı yöneticidir: rol bölümleri açıkken üretir (31.12.2026).
  await expect(modTabs.getByRole('link', { name: 'Üretim' })).toHaveCount(1);
  await expect(modTabs.getByRole('link', { name: 'Soru-cevap' })).toHaveCount(0);
  await modTabs.getByRole('link', { name: 'İnceleme' }).focus();
  await moderator.page.keyboard.press('Enter');
  await moderator.page.waitForURL(/\?gorunum=inceleme$/);
  await expect(modTabs.getByRole('link', { name: 'İnceleme' })).toHaveAttribute('aria-current', 'page');
  await expect(moderator.page.locator('#review-queue')).toBeVisible();
  await expect(moderator.page.locator('[data-flow="draft"]')).toHaveCount(0);
  await expect(moderator.page.getByText(data.paths.foreignTitle)).toHaveCount(0);
  await assertLayout(moderator.page);
  await shot(moderator.page, info, 'moderator', 'calisma-alani-inceleme', '1280');
  for (const view of ['uretim', 'soru-cevap']) {
    expect((await moderator.page.request.get(`/calisma-alani?gorunum=${view}`)).status()).toBe(404);
  }
  await assertClean(moderator.page);
  await moderator.close();

  const expert = await openAs(browser, data.users.expert);
  await checkHome(expert.page, info, 'expert-home', '/calisma-alani');
  const expertTabs = expert.page.getByRole('navigation', { name: 'Çalışma alanı görünümü' });
  await expect(expertTabs.getByRole('link', { name: 'Soru-cevap' })).toBeVisible();
  await expect(expert.page.locator('[data-metric="qna_pending"] .v3-stat__value')).toHaveText(/^\d+$/);
  await expertTabs.getByRole('link', { name: 'Soru-cevap' }).click();
  await expect(expert.page).toHaveURL(/\?gorunum=soru-cevap$/);
  await expect(expert.page.getByRole('heading', { level: 2, name: 'Yanıt bekleyen sorular' })).toBeVisible();
  await expect(expert.page.locator('[data-flow]')).toHaveCount(0);
  await assertClean(expert.page);
  await expert.close();
});

test('parent switches children with the keyboard and foreign references stay closed', async ({ browser }, info) => {
  const data = manifest();
  const session = await openAs(browser, data.users.parentMulti);
  const page = session.page;
  await checkHome(page, info, 'parent-home', '/veli');

  const selector = page.getByRole('navigation', { name: 'Çocuk seçimi' });
  const pills = selector.getByRole('link');
  await expect(pills).toHaveCount(2);
  expect((await selector.locator('.pui-child-pill__name').allInnerTexts()).map((name) => name.trim()).sort()).toEqual([data.paths.parentChildOne, data.paths.parentChildTwo].sort());
  const current = selector.locator('a[aria-current="page"]');
  await expect(current).toHaveCount(1);
  const currentName = (await current.locator('.pui-child-pill__name').innerText()).trim();
  await expect(page.locator('[data-child-card] h2')).toHaveText(currentName);

  const next = selector.locator('a:not([aria-current="page"])');
  const nextName = (await next.locator('.pui-child-pill__name').innerText()).trim();
  await current.focus();
  await page.keyboard.press('Tab');
  await expect(next).toBeFocused();
  await page.keyboard.press('Enter');
  await page.waitForURL(/\/veli\?cocuk=[0-9a-f]{20}$/);
  await expect(selector.locator('a[aria-current="page"] .pui-child-pill__name')).toHaveText(nextName);
  await expect(page.locator('[data-child-card] h2')).toHaveText(nextName);
  await expect(page.locator('[data-child-card]')).toHaveCount(1);

  expect((await page.request.get(`/veli?cocuk=${'a'.repeat(20)}`)).status()).toBe(404);
  expect((await page.request.get('/veli?cocuk=abc')).status()).toBe(404);
  await assertClean(page);
  await session.close();

  const single = await openAs(browser, data.users.parent);
  await single.page.goto('/veli');
  await expect(single.page.getByRole('navigation', { name: 'Çocuk seçimi' })).toHaveCount(0);
  await single.close();
});

test('student home lists open homework and keeps the continue card', async ({ browser }, info) => {
  const data = manifest();
  const session = await openAs(browser, data.users.student);
  const page = session.page;
  await checkHome(page, info, 'student-home', '/ogrenci');

  await expect(page.getByRole('heading', { level: 2, name: 'Kaldığın yerden devam et' })).toBeVisible();
  const homework = page.locator('[data-section="pending-homework"]');
  await expect(homework).toBeVisible();
  await expect(homework.locator(`a[href="${data.paths.studentHomeworkNone}"]`)).toHaveCount(1);
  await expect(homework.locator(`a[href="${data.paths.studentHomeworkDraft}"]`)).toHaveCount(1);
  await expect(homework.locator(`a[href="${data.paths.studentHomeworkSubmitted}"]`)).toHaveCount(0);
  await expect(homework.locator(`a[href="${data.paths.studentHomeworkOverdue}"]`)).toHaveCount(0);
  await assertClean(page);
  await session.close();
});

test('institution home shows a real to-do card', async ({ browser }, info) => {
  const data = manifest();
  const session = await openAs(browser, data.users.owner);
  const page = session.page;
  await checkHome(page, info, 'institution-home', '/kurum');
  const todo = page.locator('[data-section="todo"]');
  await expect(todo.getByRole('heading', { level: 2, name: 'Yapılacaklar' })).toBeVisible();
  await expect(todo).toContainText(/Bekleyen kurulum işi yok\.|\d+ sınıfta öğretmen yok|\d+ öğretmen daveti bekliyor/);
  await assertClean(page);
  await session.close();
});

test('superadmin workspace keeps admin shell and loads panel-ui styles', async ({ browser }, info) => {
  const data = manifest();
  const session = await openAs(browser, data.users.superadmin);
  const page = session.page;
  await page.setViewportSize({ width: 1440, height: 900 });
  const response = await page.goto('/calisma-alani');
  expect(response?.status()).toBe(200);
  await expect(page.locator('.panel-shell')).toBeVisible();
  await expect(page.locator('.pui-page')).toBeVisible();
  await expect(page.locator('.pui-shell')).toHaveCount(0);
  const hrefs = await page.locator('link[rel="stylesheet"]').evaluateAll((nodes) =>
    nodes.map((node) => (node as HTMLLinkElement).href),
  );
  expect(hrefs.some((href) => href.includes('panel-ui'))).toBe(true);
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
  await assertLayout(page);
  await shot(page, info, 'superadmin', 'calisma-alani', '1440');
  await assertClean(page);
  await session.close();
});
