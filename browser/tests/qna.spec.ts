import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot, VIDEO_HOSTS, watch } from './support';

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

function clearExpectedStatusNotes(page: Page, status: number): void {
  const notes = (page as Page & { __notes?: string[] }).__notes;
  if (!notes) {
    return;
  }
  expect(notes.every((n) => n.includes(`status of ${status}`))).toBe(true);
  notes.length = 0;
}

async function watchStalePostPage(page: Page, expectedPostPath: string): Promise<{ armExpectedPost403: () => void }> {
  const notes: string[] = [];
  let armedExpectedPost403 = false;
  let consumedExpectedPost403Console = false;

  page.on('pageerror', (error) => notes.push(`pageerror: ${error.message}`));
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
      armedExpectedPost403
      && !consumedExpectedPost403Console
      && locationPathname === expectedPostPath
      && text.includes('status of 403')
    ) {
      consumedExpectedPost403Console = true;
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
    armExpectedPost403: () => {
      armedExpectedPost403 = true;
    },
  };
}

test('Q&A real end-to-end flow: SuperAdmin assigns subject, student asks, expert answers, student sees answer, revoke closes access at 390/1280', async ({ browser }, info: TestInfo) => {
  test.setTimeout(180_000);
  const data = manifest();
  const unbrokenToken = 'uzunkesintisizsorumetni'.repeat(6);
  const unbrokenAnswerToken = 'uzunkesintisizyanitmetni'.repeat(6);
  const questionText = `<script>window.__qnaXss = true;</script> Toplama islemi sorusu ${unbrokenToken}`;
  const answerText = `Birler basamagindan baslayip onlugu elde ekleyebilirsin. <script>window.__qnaAnsXss = true;</script> ${unbrokenAnswerToken}`;

  // Pre-check: Admin, Teacher, Moderator, and Expert are denied assignment routes; Expert starts fail-closed.
  const adminCtx = await browser.newContext();
  const adminPage = await adminCtx.newPage();
  await login(adminPage, data.users.admin);
  expect((await adminPage.request.get('/yonetim/bolum/soru-cevap')).status()).toBe(403);
  expect((await adminPage.request.get('/yonetim/bolum/soru-cevap/uzman-atamalari')).status()).toBe(403);
  expect((await adminPage.request.post('/yonetim/bolum/soru-cevap/uzman-atamalari', { form: { expert_id: '', subject_id: '' } })).status()).toBe(403);
  await adminCtx.close();

  for (const deniedEmail of [data.users.teacher, data.users.moderator]) {
    const ctx = await browser.newContext();
    const p = await ctx.newPage();
    await login(p, deniedEmail);
    expect((await p.request.get('/calisma-alani/soru-cevap')).status()).toBe(403);
    expect((await p.request.get('/yonetim/bolum/soru-cevap/uzman-atamalari')).status()).toBe(403);
    await ctx.close();
  }

  const expertCtx = await browser.newContext();
  const expertPage = await expertCtx.newPage();
  installVideoAbort(expertPage);
  await watch(expertPage);
  await login(expertPage, data.users.expert);
  await expertPage.setViewportSize({ width: 1280, height: 900 });
  await expertPage.locator('#panel-sidebar').getByRole('link', { name: 'Soru-Cevap' }).click();
  await expect(expertPage).toHaveURL(/\/calisma-alani\/soru-cevap$/);
  await expect(expertPage.getByText('Kapsamınızda görüntülenecek soru yok')).toBeVisible();
  expect((await expertPage.request.get('/yonetim/bolum/soru-cevap/uzman-atamalari')).status()).toBe(403);
  expect((await expertPage.request.post('/yonetim/bolum/soru-cevap/uzman-atamalari', { form: { expert_id: '', subject_id: '' } })).status()).toBe(403);

  // Step 1: SuperAdmin navigates via Etkileşimli Eğitim -> Soru-cevap -> Uzman ders atamaları, assigns Matematik to Deneme Uzman.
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
  await saPage.getByRole('link', { name: 'Uzman ders atamaları' }).click();
  await expect(saPage).toHaveURL(/\/yonetim\/bolum\/soru-cevap\/uzman-atamalari$/);
  await expect(saPage.getByRole('heading', { level: 1, name: 'Uzman ders atamaları' })).toBeVisible();

  // Empty assignment validation (422).
  await saPage.getByRole('button', { name: 'Atamayı kaydet' }).click();
  await expect(saPage.locator('[role="alert"]')).toContainText('Lütfen geçerli bir uzman öğretmen ve platform dersi seçin.');
  clearExpectedStatusNotes(saPage, 422);

  // Select Matematik-mapped subject & Deneme Uzman via real UI form.
  await saPage.getByLabel('Uzman öğretmen').selectOption({ label: `Deneme Uzman (${data.users.expert})` });
  await saPage.getByLabel('Platform dersi').selectOption({ label: 'Tarayici dersi — Matematik (1. sınıf)' });
  await saPage.getByRole('button', { name: 'Atamayı kaydet' }).click();
  await expect(saPage.getByText('Uzman ders ataması kaydedildi.')).toBeVisible();
  await expect(saPage.locator('[data-qna-assignment-row]')).toHaveCount(1);
  await expect(saPage.locator('.admin-qna-assignments-page__table')).toContainText(data.users.expert);
  await expect(saPage.locator('.admin-qna-assignments-page__table')).toContainText('Matematik');

  // Duplicate assign submit does not multiply active rows.
  await saPage.getByLabel('Uzman öğretmen').selectOption({ label: `Deneme Uzman (${data.users.expert})` });
  await saPage.getByLabel('Platform dersi').selectOption({ label: 'Tarayici dersi — Matematik (1. sınıf)' });
  await saPage.getByRole('button', { name: 'Atamayı kaydet' }).click();
  await expect(saPage.getByText('Bu uzman seçilen platform dersine zaten atanmış.')).toBeVisible();
  await expect(saPage.locator('[data-qna-assignment-row]')).toHaveCount(1);

  for (const vp of QNA_VIEWPORTS) {
    await saPage.setViewportSize(vp);
    await saPage.goto('/yonetim/bolum/soru-cevap/uzman-atamalari');
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-qna-assignments-page');
    await shot(saPage, info, 'qna-admin', 'atamalar', vp.name);
  }
  await saPage.setViewportSize({ width: 1280, height: 900 });

  // Step 2: Student navigates to published Matematik topic and submits Question 1 (+ Question 2 for stale-form revoke test).
  const otherCtx = await browser.newContext();
  const otherPage = await otherCtx.newPage();
  await watch(otherPage);
  await login(otherPage, data.users.otherStudent);
  await otherPage.goto('/ogrenci/soru-cevap');
  await expect(otherPage.getByText('Henüz gönderdiğin bir soru yok.')).toBeVisible();

  const studentCtx = await browser.newContext();
  const studentPage = await studentCtx.newPage();
  installVideoAbort(studentPage);
  await watch(studentPage);
  await login(studentPage, data.users.student);
  await studentPage.setViewportSize({ width: 1280, height: 900 });

  await studentPage.locator('.student-header .site-nav').getByRole('link', { name: 'Soru-Cevap' }).click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap$/);
  await studentPage.goto(data.paths.topic);
  await studentPage.getByRole('link', { name: 'Bu konu hakkında soru sor' }).click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap\/yeni\?ders=/);

  for (const vp of QNA_VIEWPORTS) {
    await studentPage.setViewportSize(vp);
    await assertLayout(studentPage);
    await assertNoHorizontalOverflow(studentPage, '.sqna-page');
  }
  await studentPage.setViewportSize({ width: 1280, height: 900 });

  const textarea = studentPage.getByLabel('Sorun');
  await textarea.focus();
  await expect(textarea).toBeFocused();
  await studentPage.getByRole('button', { name: 'Soruyu gönder' }).click();
  await expect(studentPage.locator('[role="alert"]')).toContainText('boş olamaz');
  clearExpectedStatusNotes(studentPage, 422);

  await textarea.fill(questionText);
  await studentPage.getByRole('button', { name: 'Soruyu gönder' }).click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap\/[0-9a-f-]+$/);
  const questionDetailUrl = studentPage.url();
  const questionId = questionDetailUrl.split('/').pop() ?? '';

  await expect(studentPage.locator('[data-testid="sqna-question-body"]')).toContainText('<script>window.__qnaXss = true;</script>');
  await expect(studentPage.getByText('Yanıt bekliyor').first()).toBeVisible();
  expect(await studentPage.evaluate(() => Boolean((window as unknown as { __qnaXss?: boolean }).__qnaXss))).toBe(false);

  // Submit 2nd question on same Matematik topic so we can keep an open pre-revoke form for Step 5.
  await studentPage.goto(data.paths.topic);
  await studentPage.getByRole('link', { name: 'Bu konu hakkında soru sor' }).click();
  await studentPage.getByLabel('Sorun').fill('Eldeli toplama ornegi icin ikinci bekleyen soru');
  await studentPage.getByRole('button', { name: 'Soruyu gönder' }).click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap\/[0-9a-f-]+$/);
  const secondQuestionId = studentPage.url().split('/').pop() ?? '';
  expect(secondQuestionId).not.toBe(questionId);

  // Student isolation checks.
  expect((await otherPage.request.get(`/ogrenci/soru-cevap/${questionId}`)).status()).toBe(404);
  await otherPage.goto('/ogrenci/soru-cevap');
  await expect(otherPage.getByText('Toplama islemi sorusu')).toHaveCount(0);
  await assertClean(otherPage);
  await otherCtx.close();

  // Unassigned second expert stays fail-closed and denied on Matematik questions.
  const otherExpertCtx = await browser.newContext();
  const otherExpertPage = await otherExpertCtx.newPage();
  await watch(otherExpertPage);
  await login(otherExpertPage, data.users.otherExpert);
  await otherExpertPage.goto('/calisma-alani/soru-cevap');
  await expect(otherExpertPage.getByText('Kapsamınızda görüntülenecek soru yok')).toBeVisible();
  await expect(otherExpertPage.getByText('Toplama islemi sorusu')).toHaveCount(0);
  expect((await otherExpertPage.request.get(`/calisma-alani/soru-cevap/${questionId}`)).status()).toBe(403);
  expect((await otherExpertPage.request.post(`/calisma-alani/soru-cevap/${questionId}/yanitla`, { form: { answer_text: 'Yetkisiz ders' } })).status()).toBe(403);
  await assertClean(otherExpertPage);
  await otherExpertCtx.close();

  // Step 3: Assigned Expert opens queue, checks 390/1280 layout, opens Question 1 & submits answer.
  // Also opens staleExpertPage on Question 2 BEFORE revocation to keep a pre-rendered HTML form ready for Step 5.
  const stalePostPath = `/calisma-alani/soru-cevap/${secondQuestionId}/yanitla`;
  const staleExpertPage = await expertCtx.newPage();
  installVideoAbort(staleExpertPage);
  const staleWatcher = await watchStalePostPage(staleExpertPage, stalePostPath);
  await staleExpertPage.goto(`/calisma-alani/soru-cevap/${secondQuestionId}`);
  await expect(staleExpertPage.getByLabel('Yanıt metni')).toBeVisible();

  for (const vp of QNA_VIEWPORTS) {
    await expertPage.setViewportSize(vp);
    await expertPage.goto('/calisma-alani/soru-cevap');
    await assertLayout(expertPage);
    await assertNoHorizontalOverflow(expertPage, '.ws-qna-page');
    await shot(expertPage, info, 'qna-expert', 'kuyruk', vp.name);
  }
  await expertPage.setViewportSize({ width: 1280, height: 900 });
  await expect(expertPage.getByText('Tarayici dersi')).toBeVisible();
  await expect(expertPage.getByText('Yanıt bekliyor (2)')).toBeVisible();
  await expect(expertPage.getByText('Toplama islemi sorusu')).toBeVisible();

  const q1Card = expertPage.locator('.ws-qna-card', { hasText: 'Toplama islemi sorusu' });
  await q1Card.getByRole('link', { name: 'Soruyu aç ve yanıtla' }).click();
  await expect(expertPage).toHaveURL(new RegExp(`/calisma-alani/soru-cevap/${questionId}$`));
  await expect(expertPage.getByText(unbrokenToken)).toBeVisible();

  for (const vp of QNA_VIEWPORTS) {
    await expertPage.setViewportSize(vp);
    await assertLayout(expertPage);
    await assertNoHorizontalOverflow(expertPage, '.ws-qna-page');
    await shot(expertPage, info, 'qna-expert', 'yanitla', vp.name);
  }
  await expertPage.setViewportSize({ width: 1280, height: 900 });

  // Empty answer validation (422) then real answer submission.
  const answerInput = expertPage.getByLabel('Yanıt metni');
  await answerInput.focus();
  await expect(answerInput).toBeFocused();
  await expertPage.getByRole('button', { name: 'Yanıtı gönder' }).click();
  await expect(expertPage.locator('[role="alert"]')).toContainText('boş olamaz');
  clearExpectedStatusNotes(expertPage, 422);

  await answerInput.fill(answerText);
  await expertPage.getByRole('button', { name: 'Yanıtı gönder' }).click();
  await expect(expertPage).toHaveURL(new RegExp(`/calisma-alani/soru-cevap/${questionId}$`));
  await expect(expertPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(expertPage.getByText('Birler basamagindan baslayip onlugu elde ekleyebilirsin.')).toBeVisible();
  await expect(expertPage.locator('form.ws-qna-form')).toHaveCount(0);

  await expertPage.goto('/calisma-alani/soru-cevap?durum=yanitlanan');
  await expect(expertPage.getByText('Yanıtlandı (1)')).toBeVisible();
  await expect(expertPage.getByText('Toplama islemi sorusu')).toBeVisible();

  // Step 4: Student reloads same question detail -> sees Yanıtlandı + expert answer, 390/1280 screenshots clean.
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
  await studentPage.goto(questionDetailUrl);
  await expect(studentPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(studentPage.getByText('Birler basamagindan baslayip onlugu elde ekleyebilirsin.')).toBeVisible();
  await expect(studentPage.getByText('<script>window.__qnaAnsXss = true;</script>')).toBeVisible();
  expect(await studentPage.evaluate(() => Boolean((window as unknown as { __qnaAnsXss?: boolean }).__qnaAnsXss))).toBe(false);

  // Admin summary shows updated counts without exposing student identity, question body, or answer text.
  for (const vp of QNA_VIEWPORTS) {
    await saPage.setViewportSize(vp);
    await saPage.goto('/yonetim/bolum/soru-cevap');
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-qna-overview-page');
    await shot(saPage, info, 'qna-admin', 'ozet', vp.name);
  }
  await saPage.setViewportSize({ width: 1280, height: 900 });
  await expect(saPage.locator('[data-metric="answered"]')).toContainText('1');
  const saHtml = await saPage.content();
  expect(saHtml).not.toContain(data.users.student);
  expect(saHtml).not.toContain('Deneme Ogrenci');
  expect(saHtml).not.toContain('Toplama islemi sorusu');
  expect(saHtml).not.toContain(unbrokenToken);
  expect(saHtml).not.toContain('Birler basamagindan baslayip');
  expect(saHtml).not.toContain(unbrokenAnswerToken);
  await expect(saPage.locator('textarea')).toHaveCount(0);

  // Step 5: SuperAdmin revokes Deneme Uzman's assignment; expert queue, direct detail, and stale form fail; student retains answer.
  await saPage.goto('/yonetim/bolum/soru-cevap/uzman-atamalari');
  const expertRow = saPage.locator('[data-qna-assignment-row]', { hasText: data.users.expert });
  await expect(expertRow).toHaveCount(1);
  await expertRow.getByRole('button', { name: 'Atamayı kaldır' }).click();
  await expect(saPage.getByText('Uzman ders ataması kaldırıldı.')).toBeVisible();
  await expect(saPage.locator('[data-qna-assignment-row]', { hasText: data.users.expert })).toHaveCount(0);
  await assertClean(saPage);
  await saCtx.close();

  await expertPage.goto('/calisma-alani/soru-cevap');
  await expect(expertPage.getByText('Kapsamınızda görüntülenecek soru yok')).toBeVisible();
  await expect(expertPage.getByText('Toplama islemi sorusu')).toHaveCount(0);
  expect((await expertPage.request.get(`/calisma-alani/soru-cevap/${questionId}`)).status()).toBe(403);
  expect((await expertPage.request.get(`/calisma-alani/soru-cevap/${secondQuestionId}`)).status()).toBe(403);
  await assertClean(expertPage);

  // Submit the pre-rendered HTML form on staleExpertPage -> server rejects POST with 403.
  await staleExpertPage.getByLabel('Yanıt metni').fill('Iptal sonrasi eski form yanit denemesi');
  await assertClean(staleExpertPage);
  staleWatcher.armExpectedPost403();
  const [staleResp] = await Promise.all([
    staleExpertPage.waitForResponse((res) => {
      try {
        return new URL(res.url()).pathname === stalePostPath && res.request().method() === 'POST';
      } catch {
        return false;
      }
    }),
    staleExpertPage.getByRole('button', { name: 'Yanıtı gönder' }).click(),
  ]);
  expect(staleResp.request().method()).toBe('POST');
  expect(new URL(staleResp.url()).pathname).toBe(stalePostPath);
  expect(staleResp.status()).toBe(403);
  await staleExpertPage.waitForLoadState('domcontentloaded');
  expect(new URL(staleExpertPage.url()).pathname).toBe(stalePostPath);
  await assertClean(staleExpertPage);
  await expertCtx.close();

  // Second question remains unanswered (stale 403 POST wrote nothing), and Question 1 keeps its recorded answer.
  await studentPage.goto(`/ogrenci/soru-cevap/${secondQuestionId}`);
  await expect(studentPage.getByText('Yanıt bekliyor').first()).toBeVisible();
  await expect(studentPage.locator('body')).not.toContainText('Iptal sonrasi eski form yanit denemesi');

  await studentPage.goto(questionDetailUrl);
  await expect(studentPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(studentPage.getByText('Birler basamagindan baslayip onlugu elde ekleyebilirsin.')).toBeVisible();
  await assertClean(studentPage);
  await studentCtx.close();
});
