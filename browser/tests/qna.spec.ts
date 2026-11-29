import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot, watch } from './support';

const QNA_VIEWPORTS = [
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

test('Q&A V1 student create/list/detail, fail-closed expert queue, and read-only admin summary at 390/1280', async ({ browser }, info: TestInfo) => {
  const data = manifest();
  const unbrokenToken = 'uzunkesintisizsorumetni'.repeat(8);
  const questionText = `<script>window.__qnaXss = true;</script> Toplama islemi sorusu ${unbrokenToken}`;

  // 1. Student: empty state check on otherStudent first, then real flow on main student.
  const otherCtx = await browser.newContext();
  const otherPage = await otherCtx.newPage();
  await watch(otherPage);
  await login(otherPage, data.users.otherStudent);
  await otherPage.goto('/ogrenci/soru-cevap');
  await expect(otherPage.getByRole('heading', { level: 1, name: 'Soru-Cevap' })).toBeVisible();
  await expect(otherPage.getByText('Henüz gönderdiğin bir soru yok.')).toBeVisible();
  await assertClean(otherPage);

  const studentCtx = await browser.newContext();
  const studentPage = await studentCtx.newPage();
  installVideoAbort(studentPage);
  await watch(studentPage);
  await login(studentPage, data.users.student);
  await studentPage.setViewportSize({ width: 1280, height: 900 });

  // Navigate via student header -> Dersler -> Matematik -> Sayilar -> Toplama -> Bu konu hakkında soru sor.
  await studentPage.locator('.student-header .site-nav').getByRole('link', { name: 'Soru-Cevap' }).click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap$/);
  await studentPage.goto(data.paths.topic);
  const askLink = studentPage.getByRole('link', { name: 'Bu konu hakkında soru sor' });
  await expect(askLink).toBeVisible();
  await askLink.click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap\/yeni\?ders=/);

  // Check accessible form labels, keyboard focus, empty validation, and 390/1280 layout.
  for (const vp of QNA_VIEWPORTS) {
    await studentPage.setViewportSize(vp);
    await assertLayout(studentPage);
    await assertNoHorizontalOverflow(studentPage, '.sqna-page');
  }
  await studentPage.setViewportSize({ width: 1280, height: 900 });
  const topicSelect = studentPage.getByLabel('Konu');
  const textarea = studentPage.getByLabel('Sorun');
  await expect(topicSelect).toBeVisible();
  await expect(textarea).toBeVisible();
  await textarea.focus();
  await expect(textarea).toBeFocused();
  await studentPage.getByRole('button', { name: 'Soruyu gönder' }).click();
  await expect(studentPage.locator('[role="alert"]')).toContainText('boş olamaz');
  // Intentional 422 validation response is expected above; verify no unexpected notes and reset before clean check.
  const studentNotes = (studentPage as Page & { __notes?: string[] }).__notes;
  if (studentNotes) {
    expect(studentNotes.every((n) => n.includes('status of 422'))).toBe(true);
    studentNotes.length = 0;
  }

  // Submit real question with XSS payload + long unbroken word -> PRG redirect.
  await textarea.fill(questionText);
  await studentPage.getByRole('button', { name: 'Soruyu gönder' }).click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap\/[0-9a-f-]+$/);
  const questionDetailUrl = studentPage.url();
  const questionId = questionDetailUrl.split('/').pop() ?? '';

  await expect(studentPage.locator('[data-testid="sqna-question-body"]')).toContainText('<script>window.__qnaXss = true;</script>');
  await expect(studentPage.getByText('Yanıt bekliyor').first()).toBeVisible();
  const xssExecuted = await studentPage.evaluate(() => Boolean((window as unknown as { __qnaXss?: boolean }).__qnaXss));
  expect(xssExecuted).toBe(false);

  // Measure 390 and 1280 px on student detail & list with screenshots.
  for (const vp of QNA_VIEWPORTS) {
    await studentPage.setViewportSize(vp);
    await studentPage.goto(questionDetailUrl);
    await assertLayout(studentPage);
    await assertNoHorizontalOverflow(studentPage, '.sqna-page');
    await shot(studentPage, info, 'qna-student', 'detay', vp.name);

    await studentPage.goto('/ogrenci/soru-cevap');
    await assertLayout(studentPage);
    await assertNoHorizontalOverflow(studentPage, '.sqna-page');
    await shot(studentPage, info, 'qna-student', 'liste', vp.name);
  }
  await assertClean(studentPage);

  // Other student cannot open student's question detail (404) and does not see it in list.
  const foreignRes = await otherPage.request.get(`/ogrenci/soru-cevap/${questionId}`);
  expect(foreignRes.status()).toBe(404);
  await otherPage.goto('/ogrenci/soru-cevap');
  await expect(otherPage.getByText(unbrokenToken)).toHaveCount(0);
  await otherCtx.close();
  await studentCtx.close();

  // 2. Unauthorized teacher & moderator denied 403 on workspace Q&A.
  for (const deniedEmail of [data.users.teacher, data.users.moderator]) {
    const ctx = await browser.newContext();
    const p = await ctx.newPage();
    await login(p, deniedEmail);
    expect((await p.request.get('/calisma-alani/soru-cevap')).status()).toBe(403);
    expect((await p.request.get(`/calisma-alani/soru-cevap/${questionId}`)).status()).toBe(403);
    expect((await p.request.post(`/calisma-alani/soru-cevap/${questionId}/yanitla`, { form: { answer_text: 'Yetkisiz' } })).status()).toBe(403);
    await ctx.close();
  }

  // 3. ExpertTeacher opens workspace Q&A: sees nav link, fail-closed empty queue, 403 on direct detail/POST.
  const expertCtx = await browser.newContext();
  const expertPage = await expertCtx.newPage();
  installVideoAbort(expertPage);
  await watch(expertPage);
  await login(expertPage, data.users.expert);
  await expertPage.setViewportSize({ width: 1280, height: 900 });
  await expertPage.locator('#panel-sidebar').getByRole('link', { name: 'Soru-Cevap' }).click();
  await expect(expertPage).toHaveURL(/\/calisma-alani\/soru-cevap$/);
  await expect(expertPage.getByRole('heading', { level: 1, name: 'Soru-Cevap kuyruğu' })).toBeVisible();
  await expect(expertPage.getByText('Kapsamınızda görüntülenecek soru yok')).toBeVisible();
  await expect(expertPage.getByText(unbrokenToken)).toHaveCount(0);

  for (const vp of QNA_VIEWPORTS) {
    await expertPage.setViewportSize(vp);
    await expertPage.goto('/calisma-alani/soru-cevap');
    await assertLayout(expertPage);
    await assertNoHorizontalOverflow(expertPage, '.ws-qna-page');
    await shot(expertPage, info, 'qna-expert', 'kuyruk', vp.name);
  }
  expect((await expertPage.request.get(`/calisma-alani/soru-cevap/${questionId}`)).status()).toBe(403);
  await assertClean(expertPage);
  await expertCtx.close();

  // 4. ROLE_ADMIN denied on /yonetim/bolum/soru-cevap.
  const adminCtx = await browser.newContext();
  const adminPage = await adminCtx.newPage();
  await login(adminPage, data.users.admin);
  expect((await adminPage.request.get('/yonetim/bolum/soru-cevap')).status()).toBe(403);
  await adminCtx.close();

  // 5. SuperAdmin opens /yonetim/bolum/soru-cevap via Etkileşimli Eğitim card; sees status + context only.
  const saCtx = await browser.newContext();
  const saPage = await saCtx.newPage();
  installVideoAbort(saPage);
  await watch(saPage);
  await login(saPage, data.users.superadmin);
  await saPage.setViewportSize({ width: 1280, height: 900 });
  await saPage.goto('/yonetim');
  const interactiveNav = saPage.locator('#nav-group-interactive');
  if ((await interactiveNav.getAttribute('open')) === null) {
    await interactiveNav.locator('summary').click();
  }
  await interactiveNav.getByRole('link', { name: 'Soru-cevap' }).click();
  await expect(saPage).toHaveURL(/\/yonetim\/bolum\/soru-cevap$/);
  await expect(saPage.getByRole('heading', { level: 1, name: 'Soru-cevap' })).toBeVisible();
  await expect(saPage.locator('.admin-qna-overview-page__table')).toContainText('1. sınıf · Matematik · Sayilar · Toplama');
  await expect(saPage.locator('.admin-qna-overview-page__table')).toContainText('Yanıt bekliyor');

  // Privacy guard: student email/name, question text, and write controls are never shown on admin summary.
  const saHtml = await saPage.content();
  expect(saHtml).not.toContain(data.users.student);
  expect(saHtml).not.toContain('Deneme Ogrenci');
  expect(saHtml).not.toContain(unbrokenToken);
  expect(saHtml).not.toContain('__qnaXss');
  await expect(saPage.locator('textarea')).toHaveCount(0);

  for (const vp of QNA_VIEWPORTS) {
    await saPage.setViewportSize(vp);
    await saPage.goto('/yonetim/bolum/soru-cevap');
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-qna-overview-page');
    await shot(saPage, info, 'qna-admin', 'ozet', vp.name);
  }
  await assertClean(saPage);
  await saCtx.close();
});
