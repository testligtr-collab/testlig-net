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

async function watchStalePostPage(page: Page, expectedPostPath: string): Promise<{ armExpectedPost403: () => void; armExpectedPost404: () => void }> {
  const notes: string[] = [];
  let armedExpectedPostStatus: 403 | 404 | null = null;
  let consumedExpectedPostConsole = false;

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
      armedExpectedPostStatus !== null
      && !consumedExpectedPostConsole
      && locationPathname === expectedPostPath
      && text.includes(`status of ${armedExpectedPostStatus}`)
    ) {
      consumedExpectedPostConsole = true;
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
      armedExpectedPostStatus = 403;
    },
    armExpectedPost404: () => {
      armedExpectedPostStatus = 404;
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
  const interactiveNav = saPage.locator('#nav-group-qna');
  if ((await interactiveNav.getAttribute('open')) === null) {
    await interactiveNav.locator('summary').click();
  }
  await interactiveNav.getByRole('link', { name: 'Gelen sorular', exact: true }).click();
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

  await studentPage.getByRole('navigation', { name: 'Öğrenci menüsü', exact: true }).getByRole('link', { name: 'Soru-Cevap' }).click();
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
  expect((await otherExpertPage.request.get(`/calisma-alani/soru-cevap/${questionId}`)).status()).toBe(404);
  expect((await otherExpertPage.request.post(`/calisma-alani/soru-cevap/${questionId}/yanitla`, { form: { answer_text: 'Yetkisiz ders' } })).status()).toBe(404);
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
  await studentPage.goto('/bildirimler?durum=okunmamis');
  const qnaNotification = studentPage.locator('[data-testid="notification-row"][data-type="qna_answered"]').first();
  await expect(qnaNotification).toContainText('Sorun yanıtlandı');
  await expect(qnaNotification.getByRole('link', { name: 'Sorun yanıtlandı' })).toHaveAttribute('href', `/ogrenci/soru-cevap/${questionId}`);
  await qnaNotification.getByRole('link', { name: 'Sorun yanıtlandı' }).click();
  await expect(studentPage).toHaveURL(new RegExp(`/ogrenci/soru-cevap/${questionId}$`));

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
  expect((await expertPage.request.get(`/calisma-alani/soru-cevap/${questionId}`)).status()).toBe(404);
  expect((await expertPage.request.get(`/calisma-alani/soru-cevap/${secondQuestionId}`)).status()).toBe(404);
  await assertClean(expertPage);

  // Submit the pre-rendered HTML form on staleExpertPage -> server rejects POST with opaque 404.
  await staleExpertPage.getByLabel('Yanıt metni').fill('Iptal sonrasi eski form yanit denemesi');
  await assertClean(staleExpertPage);
  staleWatcher.armExpectedPost404();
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
  expect(staleResp.status()).toBe(404);
  await staleExpertPage.waitForLoadState('domcontentloaded');
  expect(new URL(staleExpertPage.url()).pathname).toBe(stalePostPath);
  await assertClean(staleExpertPage);
  await expertCtx.close();

  // Second question remains unanswered (stale 404 POST wrote nothing), and Question 1 keeps its recorded answer.
  await studentPage.goto(`/ogrenci/soru-cevap/${secondQuestionId}`);
  await expect(studentPage.getByText('Yanıt bekliyor').first()).toBeVisible();
  await expect(studentPage.locator('body')).not.toContainText('Iptal sonrasi eski form yanit denemesi');

  await studentPage.goto(questionDetailUrl);
  await expect(studentPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(studentPage.getByText('Birler basamagindan baslayip onlugu elde ekleyebilirsin.')).toBeVisible();
  await assertClean(studentPage);
  await studentCtx.close();
});

async function watchExpectedStatusOnPage(page: Page): Promise<{ arm: (postPath: string, status: number) => void }> {
  const notes: string[] = [];
  let expected: { path: string; status: number } | null = null;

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
    if (expected && locationPathname === expected.path && text.includes(`status of ${expected.status}`)) {
      expected = null;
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
    arm: (postPath: string, status: number) => {
      expected = { path: postPath, status };
    },
  };
}

test('Q&A moderation real end-to-end flow: SuperAdmin hides/unhides pending and answered questions at 390/1280', async ({ browser }, info: TestInfo) => {
  test.setTimeout(180_000);
  const data = manifest();
  const longReasonToken = 'uzunmoderasyongerekcesi'.repeat(5);
  const chainAQuestionToken = 'ZincirASecretBody91';
  const chainAQuestionText = `<script>window.__qnaModXssA = true;</script> Bekleyen moderasyon sorusu ${chainAQuestionToken} ${'uzunsorumetni'.repeat(5)}`;
  const chainAAnswerText = 'Zincir A geri acildiktan sonraki gercek uzman yaniti ZincirAYanit55';
  const chainAHideReason = `Icerik kontrolu icin gizlendi GizliGerekceA77 ${longReasonToken}`;
  const chainAUnhideReason = 'Kontrol tamamlandi bekleyen soru geri acildi';

  const chainBQuestionToken = 'ZincirBSecretQuestion82';
  const chainBAnswerToken = 'ZincirBSecretAnswer64';
  const chainBQuestionText = `Yanitlanmis moderasyon sorusu ${chainBQuestionToken}`;
  const chainBAnswerText = `<script>window.__qnaModAnsXssB = true;</script> Mevcut yanit metni ${chainBAnswerToken} ${'uzunyanitmetni'.repeat(5)}`;
  const chainBHideReason = 'Yanitli kayit moderasyon gerekcesi GizliGerekceB88';
  const chainBUnhideReason = 'Yanitli kayit inceleme sonrasi geri acildi';

  // Pre-check: Admin, Teacher, Moderator, and ExpertTeacher are denied moderation routes.
  for (const deniedEmail of [data.users.admin, data.users.teacher, data.users.moderator, data.users.expert]) {
    const ctx = await browser.newContext();
    const p = await ctx.newPage();
    await login(p, deniedEmail);
    expect((await p.request.get('/yonetim/bolum/soru-cevap/moderasyon')).status()).toBe(403);
    expect((await p.request.post('/yonetim/bolum/soru-cevap/moderasyon/01900000-0000-7000-8000-000000000001/gizle', {
      form: { moderation_reason: 'Yetkisiz deneme', expected_visibility: 'visible', expected_version: '0' },
    })).status()).toBe(403);
    if (deniedEmail === data.users.admin) {
      await p.goto('/yonetim');
      await expect(p.locator('#panel-sidebar a[href="/yonetim/bolum/soru-cevap/moderasyon"]')).toHaveCount(0);
    }
    await ctx.close();
  }

  // Context 1: SuperAdmin ensures Deneme Uzman assignment and opens Etkileşimli Eğitim -> Moderasyon.
  const saCtx = await browser.newContext();
  const saPage = await saCtx.newPage();
  installVideoAbort(saPage);
  const saWatcher = await watchExpectedStatusOnPage(saPage);
  await login(saPage, data.users.superadmin);
  await saPage.setViewportSize({ width: 1280, height: 900 });

  await saPage.goto('/yonetim/bolum/soru-cevap/uzman-atamalari');
  if (await saPage.locator('[data-qna-assignment-row]', { hasText: data.users.expert }).count() === 0) {
    await saPage.getByLabel('Uzman öğretmen').selectOption({ label: `Deneme Uzman (${data.users.expert})` });
    await saPage.getByLabel('Platform dersi').selectOption({ label: 'Tarayici dersi — Matematik (1. sınıf)' });
    await saPage.getByRole('button', { name: 'Atamayı kaydet' }).click();
    await expect(saPage.getByText('Uzman ders ataması kaydedildi.')).toBeVisible();
  }

  await saPage.goto('/yonetim');
  const interactiveNav = saPage.locator('#nav-group-qna');
  if ((await interactiveNav.getAttribute('open')) === null) {
    await interactiveNav.locator('summary').click();
  }
  const moderationNavLink = interactiveNav.getByRole('link', { name: 'Moderasyon' });
  await moderationNavLink.focus();
  await expect(moderationNavLink).toBeFocused();
  await moderationNavLink.click();
  await expect(saPage).toHaveURL(/\/yonetim\/bolum\/soru-cevap\/moderasyon$/);
  await expect(saPage.getByRole('heading', { level: 1, name: 'Soru-cevap moderasyonu' })).toBeVisible();
  await expect(saPage.locator('#panel-sidebar a[href="/yonetim/bolum/soru-cevap/moderasyon"]')).toHaveAttribute('aria-current', 'page');

  // Context 2: Student submits Chain A (pending) and Chain B (to be answered before moderation) questions.
  const studentCtx = await browser.newContext();
  const studentPage = await studentCtx.newPage();
  installVideoAbort(studentPage);
  await watch(studentPage);
  await login(studentPage, data.users.student);
  await studentPage.setViewportSize({ width: 1280, height: 900 });

  await studentPage.goto(data.paths.topic);
  await studentPage.getByRole('link', { name: 'Bu konu hakkında soru sor' }).click();
  await studentPage.getByLabel('Sorun').fill(chainAQuestionText);
  await studentPage.getByRole('button', { name: 'Soruyu gönder' }).click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap\/[0-9a-f-]+$/);
  const chainAId = studentPage.url().split('/').pop() ?? '';
  expect(chainAId).toMatch(/^[0-9a-f-]+$/);

  await studentPage.goto(data.paths.topic);
  await studentPage.getByRole('link', { name: 'Bu konu hakkında soru sor' }).click();
  await studentPage.getByLabel('Sorun').fill(chainBQuestionText);
  await studentPage.getByRole('button', { name: 'Soruyu gönder' }).click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap\/[0-9a-f-]+$/);
  const chainBId = studentPage.url().split('/').pop() ?? '';
  expect(chainBId).not.toBe(chainAId);

  // Context 3: Assigned Expert opens queue, sees Chain A, opens stale form tab on Chain A, and answers Chain B first.
  const expertCtx = await browser.newContext();
  const expertPage = await expertCtx.newPage();
  installVideoAbort(expertPage);
  await watch(expertPage);
  await login(expertPage, data.users.expert);
  await expertPage.setViewportSize({ width: 1280, height: 900 });

  await expertPage.goto('/calisma-alani/soru-cevap');
  await expect(expertPage.getByText(chainAQuestionToken)).toBeVisible();
  await expect(expertPage.getByText(chainBQuestionToken)).toBeVisible();

  // Expert answers Chain B so Chain B starts as Answered.
  await expertPage.goto(`/calisma-alani/soru-cevap/${chainBId}`);
  await expertPage.getByLabel('Yanıt metni').fill(chainBAnswerText);
  await expertPage.getByRole('button', { name: 'Yanıtı gönder' }).click();
  await expect(expertPage.getByText('Yanıtlandı').first()).toBeVisible();

  // Expert opens Chain A detail & keeps a stale pre-rendered answer form open before moderation hides Chain A.
  await expertPage.goto(`/calisma-alani/soru-cevap/${chainAId}`);
  await expect(expertPage.getByLabel('Yanıt metni')).toBeVisible();

  const staleExpertPostPath = `/calisma-alani/soru-cevap/${chainAId}/yanitla`;
  const staleExpertPage = await expertCtx.newPage();
  installVideoAbort(staleExpertPage);
  const staleWatcher = await watchStalePostPage(staleExpertPage, staleExpertPostPath);
  await staleExpertPage.goto(`/calisma-alani/soru-cevap/${chainAId}`);
  await expect(staleExpertPage.getByLabel('Yanıt metni')).toBeVisible();

  // Chain A Step 1: SuperAdmin filters by subject + visible, opens Chain A moderation detail, tests validation & hides with reason.
  await saPage.goto('/yonetim/bolum/soru-cevap/moderasyon');
  await saPage.getByLabel('Platform dersi', { exact: true }).selectOption({ label: 'Tarayici dersi' });
  await saPage.getByLabel('Görünürlük', { exact: true }).selectOption('gorunur');
  await saPage.getByRole('button', { name: 'Filtrele' }).click();
  await expect(saPage).toHaveURL(/\/yonetim\/bolum\/soru-cevap\/moderasyon\?.*gorunurluk=gorunur/);

  const chainADetailPath = `/yonetim/bolum/soru-cevap/moderasyon/${chainAId}`;
  const chainARow = saPage.locator('[data-qna-moderation-row]', { has: saPage.locator(`a[href="${chainADetailPath}"]`) });
  await expect(chainARow).toHaveCount(1);
  await chainARow.getByRole('link', { name: 'İncele' }).click();
  await expect(saPage).toHaveURL(new RegExp(`${chainADetailPath}$`));

  // XSS check & zero student/expert PII check on moderation detail.
  await expect(saPage.locator('[data-testid="mod-question-body"]')).toContainText('<script>window.__qnaModXssA = true;</script>');
  expect(await saPage.evaluate(() => Boolean((window as unknown as { __qnaModXssA?: boolean }).__qnaModXssA))).toBe(false);
  const modDetailHtmlA = await saPage.content();
  expect(modDetailHtmlA).not.toContain(data.users.student);
  expect(modDetailHtmlA).not.toContain(data.users.expert);

  // Label + keyboard focus + empty reason validation (422) via narrow request-correlated 422 watcher.
  const modReasonInput = saPage.getByLabel('Moderasyon gerekçesi', { exact: true });
  await expect(modReasonInput).toHaveAttribute('id', 'qna-mod-reason');
  await modReasonInput.focus();
  await expect(modReasonInput).toBeFocused();
  saWatcher.arm(`${chainADetailPath}/gizle`, 422);
  await saPage.getByRole('button', { name: 'Soruyu gizle' }).click();
  await expect(saPage.locator('[role="alert"]')).toContainText('Moderasyon gerekçesi boş olamaz.');

  // Valid hide POST -> PRG 303 -> Gizli + Yanıt bekliyor.
  await modReasonInput.fill(chainAHideReason);
  await saPage.getByRole('button', { name: 'Soruyu gizle' }).click();
  await expect(saPage).toHaveURL(new RegExp(`${chainADetailPath}$`));
  await expect(saPage.locator('[data-testid="mod-visibility-badge"]')).toHaveText('Gizli');
  await expect(saPage.locator('[data-testid="mod-answer-status-badge"]')).toHaveText('Yanıt bekliyor');
  await expect(saPage.locator('[data-testid="mod-last-reason"]')).toContainText(chainAHideReason);

  // Check Hidden filter & 390/1280 layout + screenshots for list & detail (synthetic data only).
  for (const vp of QNA_VIEWPORTS) {
    await saPage.setViewportSize(vp);
    await saPage.goto('/yonetim/bolum/soru-cevap/moderasyon?gorunurluk=gizli');
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-qna-moderation-page');
    await shot(saPage, info, 'qna-admin', 'moderasyon-liste', vp.name);

    await saPage.goto(chainADetailPath);
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-qna-moderation-detail-page');
    const vpReason = saPage.getByLabel('Moderasyon gerekçesi', { exact: true });
    await vpReason.focus();
    await expect(vpReason).toBeFocused();
    await shot(saPage, info, 'qna-admin', 'moderasyon-detay', vp.name);
  }
  await saPage.setViewportSize({ width: 1280, height: 900 });

  // Overview boundary still leaks zero question/answer/reason/student PII.
  await saPage.goto('/yonetim/bolum/soru-cevap');
  const overviewHtml = await saPage.content();
  expect(overviewHtml).not.toContain(chainAQuestionToken);
  expect(overviewHtml).not.toContain('GizliGerekceA77');
  expect(overviewHtml).not.toContain(data.users.student);

  // Chain A Step 2: Expert loses queue visibility; detail/POST are opaque 404 and write nothing.
  await expertPage.goto('/calisma-alani/soru-cevap');
  await expect(expertPage.locator('body')).not.toContainText(chainAQuestionToken);
  const directHiddenResp = await expertPage.request.get(`/calisma-alani/soru-cevap/${chainAId}`);
  expect(directHiddenResp.status()).toBe(404);
  const directHiddenBody = await directHiddenResp.text();
  expect(directHiddenBody).not.toContain(chainAQuestionToken);
  expect(directHiddenBody).not.toContain('GizliGerekceA77');

  await staleExpertPage.getByLabel('Yanıt metni').fill('Gizli soruya eski form yaniti');
  await assertClean(staleExpertPage);
  staleWatcher.armExpectedPost404();
  const [staleRespA] = await Promise.all([
    staleExpertPage.waitForResponse((res) => {
      try {
        return new URL(res.url()).pathname === staleExpertPostPath && res.request().method() === 'POST';
      } catch {
        return false;
      }
    }),
    staleExpertPage.getByRole('button', { name: 'Yanıtı gönder' }).click(),
  ]);
  expect(staleRespA.status()).toBe(404);
  await staleExpertPage.waitForLoadState('domcontentloaded');
  expect(await staleExpertPage.content()).not.toContain('GizliGerekceA77');
  await assertClean(staleExpertPage);
  await staleExpertPage.close();

  // Chain A Step 3: Student owner sees Moderasyona alındı without hidden question text or admin moderation reason.
  await studentPage.goto('/ogrenci/soru-cevap');
  await expect(studentPage.getByText('Moderasyona alındı').first()).toBeVisible();
  const stListHtmlA = await studentPage.content();
  expect(stListHtmlA).not.toContain(chainAQuestionToken);
  expect(stListHtmlA).not.toContain('GizliGerekceA77');

  await studentPage.goto(`/ogrenci/soru-cevap/${chainAId}`);
  await expect(studentPage.getByText('Moderasyona alındı').first()).toBeVisible();
  const stDetHtmlA = await studentPage.content();
  expect(stDetHtmlA).not.toContain(chainAQuestionToken);
  expect(stDetHtmlA).not.toContain('GizliGerekceA77');

  // Chain A Step 4: SuperAdmin unhides Chain A -> returns to assigned expert -> expert answers -> student reads answer.
  await saPage.goto(chainADetailPath);
  await saPage.getByLabel('Moderasyon gerekçesi').fill(chainAUnhideReason);
  await saPage.getByRole('button', { name: 'Soruyu geri aç' }).click();
  await expect(saPage.locator('[data-testid="mod-visibility-badge"]')).toHaveText('Görünür');
  await expect(saPage.locator('[data-testid="mod-answer-status-badge"]')).toHaveText('Yanıt bekliyor');

  await expertPage.goto('/calisma-alani/soru-cevap');
  await expect(expertPage.getByText(chainAQuestionToken)).toBeVisible();
  await expertPage.goto(`/calisma-alani/soru-cevap/${chainAId}`);
  await expect(expertPage.locator('body')).not.toContainText('Gizli soruya eski form yaniti');
  await expertPage.getByLabel('Yanıt metni').fill(chainAAnswerText);
  await expertPage.getByRole('button', { name: 'Yanıtı gönder' }).click();
  await expect(expertPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(expertPage.getByText('ZincirAYanit55')).toBeVisible();

  await studentPage.goto(`/ogrenci/soru-cevap/${chainAId}`);
  await expect(studentPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(studentPage.locator('[data-testid="sqna-answer-body"]')).toContainText('ZincirAYanit55');

  // Chain B: Hide answered question -> verify protected student & expert views hide question/answer/reason -> unhide restores exact answer & blocks 2nd answer.
  const chainBDetailPath = `/yonetim/bolum/soru-cevap/moderasyon/${chainBId}`;
  await saPage.goto(chainBDetailPath);
  await expect(saPage.locator('[data-testid="mod-visibility-badge"]')).toHaveText('Görünür');
  await expect(saPage.locator('[data-testid="mod-answer-status-badge"]')).toHaveText('Yanıtlandı');
  await saPage.getByLabel('Moderasyon gerekçesi').fill(chainBHideReason);
  await saPage.getByRole('button', { name: 'Soruyu gizle' }).click();
  await expect(saPage.locator('[data-testid="mod-visibility-badge"]')).toHaveText('Gizli');
  await expect(saPage.locator('[data-testid="mod-answer-status-badge"]')).toHaveText('Yanıtlandı');

  await studentPage.goto(`/ogrenci/soru-cevap/${chainBId}`);
  await expect(studentPage.getByText('Moderasyona alındı').first()).toBeVisible();
  const stDetHtmlB = await studentPage.content();
  expect(stDetHtmlB).not.toContain(chainBQuestionToken);
  expect(stDetHtmlB).not.toContain(chainBAnswerToken);
  expect(stDetHtmlB).not.toContain('GizliGerekceB88');

  await expertPage.goto('/calisma-alani/soru-cevap?durum=yanitlanan');
  await expect(expertPage.locator('body')).not.toContainText(chainBQuestionToken);
  const expertHiddenB = await expertPage.request.get(`/calisma-alani/soru-cevap/${chainBId}`);
  expect(expertHiddenB.status()).toBe(404);
  const expertHiddenBText = await expertHiddenB.text();
  expect(expertHiddenBText).not.toContain(chainBAnswerToken);
  expect(expertHiddenBText).not.toContain('GizliGerekceB88');

  await saPage.goto(chainBDetailPath);
  await saPage.getByLabel('Moderasyon gerekçesi').fill(chainBUnhideReason);
  await saPage.getByRole('button', { name: 'Soruyu geri aç' }).click();
  await expect(saPage.locator('[data-testid="mod-visibility-badge"]')).toHaveText('Görünür');
  await expect(saPage.locator('[data-testid="mod-answer-status-badge"]')).toHaveText('Yanıtlandı');

  await studentPage.goto(`/ogrenci/soru-cevap/${chainBId}`);
  await expect(studentPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(studentPage.locator('[data-testid="sqna-answer-body"]')).toContainText(chainBAnswerToken);
  await expect(studentPage.locator('[data-testid="sqna-answer-body"]')).toContainText('<script>window.__qnaModAnsXssB = true;</script>');
  expect(await studentPage.evaluate(() => Boolean((window as unknown as { __qnaModAnsXssB?: boolean }).__qnaModAnsXssB))).toBe(false);

  // Expert sees Chain B back in answered tab with no duplicate answer form.
  await expertPage.goto(`/calisma-alani/soru-cevap/${chainBId}`);
  await expect(expertPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(expertPage.getByText(chainBAnswerToken)).toBeVisible();
  await expect(expertPage.locator('form.ws-qna-form')).toHaveCount(0);

  await assertClean(saPage);
  await assertClean(expertPage);
  await assertClean(studentPage);
  await saCtx.close();
  await expertCtx.close();
  await studentCtx.close();
});

test('M23-qna public showcase & editorial workflow: 5-step end-to-end chain across SuperAdmin, Student, Expert, and anonymous visitor at 390/1280', async ({ browser }, info: TestInfo) => {
  test.setTimeout(180_000);
  const data = manifest();
  const unbrokenShowcaseToken = 'uzunvitrinkesintisizkelime'.repeat(6);
  const origQCanary = 'CANARY_E2E_ORIG_Q_91 Deneme Ogrenci ozel icerik';
  const origACanary = 'CANARY_E2E_ORIG_A_92 Deneme Uzman ozel yanit';
  const modReasonCanary = 'CANARY_E2E_MOD_REASON_97 ozel gizleme gerekcesi';
  const pubTitle = 'CANARY_E2E_PUB_TITLE_11 Kesirlerde Sıralama İpuçları <script>window.__qnaPubXss = true;</script>';
  const pubQuestion = `CANARY_E2E_PUB_Q_12 Paydaları eşit olmayan kesirler nasıl sıralanır? <script>window.__qnaPubQXss = true;</script> ${unbrokenShowcaseToken}`;
  const pubAnswer = `CANARY_E2E_PUB_A_13 Paydalar ortak katta eşitlenir ve paylar karşılaştırılır. <script>window.__qnaPubAXss = true;</script> ${unbrokenShowcaseToken}`;

  // Pre-check: non-SuperAdmin roles cannot access Vitrin yayınları routes or sidebar menu.
  for (const deniedEmail of [data.users.admin, data.users.moderator, data.users.teacher, data.users.expert, data.users.student]) {
    const ctx = await browser.newContext();
    const p = await ctx.newPage();
    await login(p, deniedEmail);
    expect((await p.request.get('/yonetim/bolum/soru-cevap/vitrin')).status()).toBe(403);
    expect((await p.request.get('/yonetim/bolum/soru-cevap/vitrin/yeni')).status()).toBe(403);
    expect((await p.request.get('/yonetim/bolum/soru-cevap/vitrin/01900000-0000-7000-8000-000000000001/vitrin-gorunumu')).status()).toBe(403);
    expect((await p.request.post('/yonetim/bolum/soru-cevap/vitrin/yeni', {
      form: { question_id: '01900000-0000-7000-8000-000000000001', public_title: 'Yetkisiz', public_question_text: 'Soru metni test', public_answer_text: 'Yanit metni test' },
    })).status()).toBe(403);
    if (deniedEmail === data.users.admin) {
      await p.goto('/yonetim');
      await expect(p.locator('#panel-sidebar a[href="/yonetim/bolum/soru-cevap/vitrin"]')).toHaveCount(0);
    }
    await ctx.close();
  }

  // Separate anonymous visitor context (no cookies/session): verifies homepage link & initial empty showcase.
  const anonCtx = await browser.newContext();
  const anonPage = await anonCtx.newPage();
  installVideoAbort(anonPage);
  const anonWatcher = await watchExpectedStatusOnPage(anonPage);
  await anonPage.setViewportSize({ width: 1280, height: 900 });
  await anonPage.goto('/');
  await expect(anonPage.locator('#soru-cevap a[href="/soru-cevap"]')).toBeVisible();
  await anonPage.locator('#soru-cevap a[href="/soru-cevap"]').click();
  await expect(anonPage).toHaveURL(/\/soru-cevap$/);
  await expect(anonPage.locator('[data-testid="public-qna-empty"]')).toContainText('Henüz yayımlanmış soru-cevap yok.');

  // Step 1: SuperAdmin ensures Deneme Uzman is assigned; Student asks & Expert answers; anonymous cannot see private Q&A.
  const saCtx = await browser.newContext();
  const saPage = await saCtx.newPage();
  installVideoAbort(saPage);
  const saWatcher = await watchExpectedStatusOnPage(saPage);
  await login(saPage, data.users.superadmin);
  await saPage.setViewportSize({ width: 1280, height: 900 });

  await saPage.goto('/yonetim/bolum/soru-cevap/uzman-atamalari');
  if (await saPage.locator('[data-qna-assignment-row]', { hasText: data.users.expert }).count() === 0) {
    await saPage.getByLabel('Uzman öğretmen').selectOption({ label: `Deneme Uzman (${data.users.expert})` });
    await saPage.getByLabel('Platform dersi').selectOption({ label: 'Tarayici dersi — Matematik (1. sınıf)' });
    await saPage.getByRole('button', { name: 'Atamayı kaydet' }).click();
    await expect(saPage.getByText('Uzman ders ataması kaydedildi.')).toBeVisible();
  }

  const studentCtx = await browser.newContext();
  const studentPage = await studentCtx.newPage();
  installVideoAbort(studentPage);
  await watch(studentPage);
  await login(studentPage, data.users.student);
  await studentPage.setViewportSize({ width: 1280, height: 900 });

  await studentPage.goto(data.paths.topic);
  await studentPage.getByRole('link', { name: 'Bu konu hakkında soru sor' }).click();
  await studentPage.getByLabel('Sorun').fill(origQCanary);
  await studentPage.getByRole('button', { name: 'Soruyu gönder' }).click();
  await expect(studentPage).toHaveURL(/\/ogrenci\/soru-cevap\/[0-9a-f-]+$/);
  const questionId = studentPage.url().split('/').pop() ?? '';
  expect(questionId).toMatch(/^[0-9a-f-]+$/);

  const expertCtx = await browser.newContext();
  const expertPage = await expertCtx.newPage();
  installVideoAbort(expertPage);
  await watch(expertPage);
  await login(expertPage, data.users.expert);
  await expertPage.setViewportSize({ width: 1280, height: 900 });

  await expertPage.goto(`/calisma-alani/soru-cevap/${questionId}`);
  await expertPage.getByLabel('Yanıt metni').fill(origACanary);
  await expertPage.getByRole('button', { name: 'Yanıtı gönder' }).click();
  await expect(expertPage.getByText('Yanıtlandı').first()).toBeVisible();

  await anonPage.goto('/soru-cevap');
  const anonInitialHtml = await anonPage.content();
  expect(anonInitialHtml).not.toContain(origQCanary);
  expect(anonInitialHtml).not.toContain(origACanary);
  expect(anonInitialHtml).not.toContain(questionId);

  // Step 2: SuperAdmin opens Etkileşimli Eğitim -> Soru-cevap -> Vitrin yayınları, prepares separate draft (blank inputs + warning).
  await saPage.goto('/yonetim');
  const interactiveNav = saPage.locator('#nav-group-qna');
  if ((await interactiveNav.getAttribute('open')) === null) {
    await interactiveNav.locator('summary').click();
  }
  const pubNavLink = interactiveNav.getByRole('link', { name: 'Vitrin yayınları' });
  await pubNavLink.focus();
  await expect(pubNavLink).toBeFocused();
  await pubNavLink.click();
  await expect(saPage).toHaveURL(/\/yonetim\/bolum\/soru-cevap\/vitrin$/);
  await expect(saPage.locator('#panel-sidebar a[href="/yonetim/bolum/soru-cevap/vitrin"]')).toHaveAttribute('aria-current', 'page');

  await saPage.goto(`/yonetim/bolum/soru-cevap/vitrin/yeni?soru=${questionId}`);
  await expect(saPage.locator('[data-testid="qna-pub-anonymize-warning"]')).toBeVisible();
  await expect(saPage.locator('#qna-pub-title')).toHaveValue('');
  await expect(saPage.locator('#qna-pub-question-text')).toHaveValue('');
  await expect(saPage.locator('#qna-pub-answer-text')).toHaveValue('');
  await expect(saPage.locator('[data-testid="source-ref-question"]')).toContainText(origQCanary);
  await expect(saPage.locator('[data-testid="source-ref-answer"]')).toContainText(origACanary);

  // Responsive & focus check on form, plus validation error on empty submit.
  const titleField = saPage.getByLabel('Vitrin başlığı', { exact: true });
  await titleField.focus();
  await expect(titleField).toBeFocused();
  saWatcher.arm('/yonetim/bolum/soru-cevap/vitrin/yeni', 422);
  await saPage.getByRole('button', { name: 'Taslak olarak kaydet' }).click();
  await expect(saPage.locator('[role="alert"]')).toContainText('Vitrin başlığı boş olamaz.');

  for (const vp of QNA_VIEWPORTS) {
    await saPage.setViewportSize(vp);
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-qna-publications-form-page');
    await shot(saPage, info, 'qna-admin', 'vitrin-form', vp.name);
  }
  await saPage.setViewportSize({ width: 1280, height: 900 });

  await saPage.getByLabel('Vitrin başlığı', { exact: true }).fill(pubTitle);
  await saPage.getByLabel('Yayımlanacak soru (anonimleştirilmiş)', { exact: true }).fill(pubQuestion);
  await saPage.getByLabel('Yayımlanacak yanıt (anonimleştirilmiş)', { exact: true }).fill(pubAnswer);
  await saPage.getByRole('button', { name: 'Taslak olarak kaydet' }).click();
  await expect(saPage).toHaveURL(/\/yonetim\/bolum\/soru-cevap\/vitrin\/[0-9a-f-]+$/);
  await expect(saPage.locator('[data-testid="pub-status-badge"]')).toHaveText('Taslak');

  const pubAdminUrl = saPage.url();
  const pubId = pubAdminUrl.split('/').pop() ?? '';
  const slugCodeText = (await saPage.locator('code', { hasText: '/soru-cevap/' }).first().innerText()).trim();
  const publicPath = slugCodeText.startsWith('/soru-cevap/') ? slugCodeText : '';
  expect(publicPath).toMatch(/^\/soru-cevap\/[a-z0-9-]+$/);

  // Draft & admin preview stay closed to anonymous visitors.
  const anonPreviewResp = await anonPage.request.get(`/yonetim/bolum/soru-cevap/vitrin/${pubId}/vitrin-gorunumu`, { maxRedirects: 0 });
  expect(anonPreviewResp.status()).toBe(302);
  anonWatcher.arm(publicPath, 404);
  const draftResp = await anonPage.goto(publicPath);
  expect(draftResp?.status()).toBe(404);

  // Step 3: SuperAdmin previews exact visitor text, then publishes; anonymous navigates from homepage -> list -> detail.
  await saPage.getByRole('link', { name: 'Ziyaretçi önizlemesi' }).click();
  await expect(saPage).toHaveURL(new RegExp(`/yonetim/bolum/soru-cevap/vitrin/${pubId}/vitrin-gorunumu$`));
  await expect(saPage.locator('[data-testid="public-qna-detail"]')).toContainText('CANARY_E2E_PUB_TITLE_11');
  await expect(saPage.locator('[data-testid="public-qna-question-text"]')).toContainText('CANARY_E2E_PUB_Q_12');
  await expect(saPage.locator('[data-testid="public-qna-answer-text"]')).toContainText('CANARY_E2E_PUB_A_13');

  await saPage.getByRole('link', { name: 'Düzenlemeye dön' }).click();
  await saPage.getByRole('button', { name: 'Vitrinde yayımla' }).click();
  await expect(saPage.locator('[data-testid="pub-status-badge"]')).toHaveText('Yayında');

  for (const vp of QNA_VIEWPORTS) {
    await saPage.setViewportSize(vp);
    await saPage.goto('/yonetim/bolum/soru-cevap/vitrin');
    await assertLayout(saPage);
    await assertNoHorizontalOverflow(saPage, '.admin-qna-publications-page');
    await shot(saPage, info, 'qna-admin', 'vitrin-liste', vp.name);
  }
  await saPage.setViewportSize({ width: 1280, height: 900 });

  await anonPage.goto('/');
  await anonPage.locator('#soru-cevap a[href="/soru-cevap"]').click();
  await expect(anonPage).toHaveURL(/\/soru-cevap$/);
  await expect(anonPage.locator('[data-testid="public-qna-list"]')).toContainText('CANARY_E2E_PUB_TITLE_11');

  for (const vp of QNA_VIEWPORTS) {
    await anonPage.setViewportSize(vp);
    await anonPage.goto('/soru-cevap');
    await assertLayout(anonPage);
    await assertNoHorizontalOverflow(anonPage, '.public-qna-page');
    await shot(anonPage, info, 'qna-public', 'vitrin-liste', vp.name);
  }
  await anonPage.setViewportSize({ width: 1280, height: 900 });

  await anonPage.locator('.public-qna-card__link', { hasText: 'CANARY_E2E_PUB_TITLE_11' }).click();
  await expect(anonPage).toHaveURL(new RegExp(`${publicPath}$`));
  await expect(anonPage.locator('[data-testid="public-qna-question-text"]')).toContainText('CANARY_E2E_PUB_Q_12');
  await expect(anonPage.locator('[data-testid="public-qna-answer-text"]')).toContainText('CANARY_E2E_PUB_A_13');
  await expect(anonPage.locator('[data-testid="public-qna-question-text"]')).toContainText('<script>window.__qnaPubQXss = true;</script>');
  expect(await anonPage.evaluate(() => Boolean((window as unknown as { __qnaPubXss?: boolean; __qnaPubQXss?: boolean; __qnaPubAXss?: boolean }).__qnaPubXss || (window as unknown as { __qnaPubQXss?: boolean }).__qnaPubQXss || (window as unknown as { __qnaPubAXss?: boolean }).__qnaPubAXss))).toBe(false);

  const publicDetailHtml = await anonPage.content();
  expect(publicDetailHtml).not.toContain('CANARY_E2E_ORIG_Q_91');
  expect(publicDetailHtml).not.toContain('CANARY_E2E_ORIG_A_92');
  expect(publicDetailHtml).not.toContain(questionId);
  expect(publicDetailHtml).not.toContain(data.users.student);
  expect(publicDetailHtml).not.toContain(data.users.expert);
  expect(publicDetailHtml).not.toContain('Deneme Ogrenci');
  expect(publicDetailHtml).not.toContain('Deneme Uzman');

  for (const vp of QNA_VIEWPORTS) {
    await anonPage.setViewportSize(vp);
    await assertLayout(anonPage);
    await assertNoHorizontalOverflow(anonPage, '.public-qna-page');
    await shot(anonPage, info, 'qna-public', 'vitrin-detay', vp.name);
  }
  await anonPage.setViewportSize({ width: 1280, height: 900 });

  // Step 4: SuperAdmin hides source in moderation -> showcase removed (404); unhide keeps showcase unpublished until explicit republish.
  await saPage.goto(`/yonetim/bolum/soru-cevap/moderasyon/${questionId}`);
  await saPage.getByLabel('Moderasyon gerekçesi', { exact: true }).fill(modReasonCanary);
  await saPage.getByRole('button', { name: 'Soruyu gizle' }).click();
  await expect(saPage.locator('[data-testid="mod-visibility-badge"]')).toHaveText('Gizli');

  await anonPage.goto('/soru-cevap');
  await expect(anonPage.locator('body')).not.toContainText('CANARY_E2E_PUB_TITLE_11');
  anonWatcher.arm(publicPath, 404);
  const hiddenPubResp = await anonPage.goto(publicPath);
  expect(hiddenPubResp?.status()).toBe(404);
  const hiddenErrHtml = await anonPage.content();
  expect(hiddenErrHtml).not.toContain('CANARY_E2E_MOD_REASON_97');
  expect(hiddenErrHtml).not.toContain(questionId);

  // Unhide source -> publication stays Yayından kaldırıldı & invisible to visitor.
  await saPage.goto(`/yonetim/bolum/soru-cevap/moderasyon/${questionId}`);
  await saPage.getByLabel('Moderasyon gerekçesi', { exact: true }).fill('Inceleme sonrasi kaynak geri acildi');
  await saPage.getByRole('button', { name: 'Soruyu geri aç' }).click();
  await expect(saPage.locator('[data-testid="mod-visibility-badge"]')).toHaveText('Görünür');

  await anonPage.goto('/soru-cevap');
  await expect(anonPage.locator('body')).not.toContainText('CANARY_E2E_PUB_TITLE_11');
  anonWatcher.arm(publicPath, 404);
  const afterUnhideResp = await anonPage.goto(publicPath);
  expect(afterUnhideResp?.status()).toBe(404);

  // Explicit republish -> same URL becomes live again.
  await saPage.goto(pubAdminUrl);
  await expect(saPage.locator('[data-testid="pub-status-badge"]')).toHaveText('Yayından kaldırıldı');
  await saPage.getByRole('button', { name: 'Vitrinde yayımla' }).click();
  await expect(saPage.locator('[data-testid="pub-status-badge"]')).toHaveText('Yayında');

  const republishedResp = await anonPage.goto(publicPath);
  expect(republishedResp?.status()).toBe(200);
  await expect(anonPage.locator('h1')).toContainText('CANARY_E2E_PUB_TITLE_11');

  // Step 5: Explicit unpublish -> visitor blocked again, while Student & Expert retain their private Q&A records & permissions.
  await saPage.goto(pubAdminUrl);
  await saPage.getByRole('button', { name: 'Yayından kaldır' }).click();
  await expect(saPage.locator('[data-testid="pub-status-badge"]')).toHaveText('Yayından kaldırıldı');

  await anonPage.goto('/soru-cevap');
  await expect(anonPage.locator('body')).not.toContainText('CANARY_E2E_PUB_TITLE_11');
  anonWatcher.arm(publicPath, 404);
  const finalUnpubResp = await anonPage.goto(publicPath);
  expect(finalUnpubResp?.status()).toBe(404);

  await studentPage.goto(`/ogrenci/soru-cevap/${questionId}`);
  await expect(studentPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(studentPage.locator('[data-testid="sqna-question-body"]')).toContainText(origQCanary);
  await expect(studentPage.locator('[data-testid="sqna-answer-body"]')).toContainText(origACanary);

  await expertPage.goto(`/calisma-alani/soru-cevap/${questionId}`);
  await expect(expertPage.getByText('Yanıtlandı').first()).toBeVisible();
  await expect(expertPage.locator('body')).toContainText(origACanary);

  await assertClean(anonPage);
  await assertClean(saPage);
  await assertClean(studentPage);
  await assertClean(expertPage);
  await anonCtx.close();
  await saCtx.close();
  await studentCtx.close();
  await expertCtx.close();
});
