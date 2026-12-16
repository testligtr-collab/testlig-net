import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot } from './support';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const FEEDBACK_PATH = /^\/geri-bildirim\/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const QUEUE = '/yonetim/bolum/destek/geri-bildirim';
const BODY = 'Sentetik geri bildirim metni: konu anlatiminda arama kutusu olsa iyi olur.';
const TICKET_BODY = 'Sentetik destek talebi metni: geri bildirimden ayri ilerlemeli.';
const TICKET_REPLY = 'Sentetik destek yaniti: talebin geri bildirim kuyrugundan bagimsiz yanitlandi.';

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

async function shotBoth(page: Page, info: TestInfo, role: string, route: string): Promise<void> {
  for (const viewport of VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await assertLayout(page);
    await shot(page, info, role, route, viewport.name);
  }
  await page.setViewportSize({ width: 1280, height: 900 });
}

function adminRow(page: Page, adminPath: string) {
  return page.locator(`[data-testid="admin-feedback-row"]:has(a[href="${adminPath}"])`);
}

test('M26-support geri bildirim: student sends -> isolation -> SA review/spam/restore -> support ticket unaffected', async ({ browser }, info: TestInfo) => {
  test.setTimeout(300_000);
  const data = manifest();
  const stamp = Date.now();
  const subject = `Tarayici geri bildirim ${stamp}`;
  const ticketSubject = `Tarayici destek ayrimi ${stamp}`;

  const studentCtx = await browser.newContext();
  const studentPage = await studentCtx.newPage();
  installVideoAbort(studentPage);
  const studentWatcher = watchExpectedHttpStatus(studentPage);

  const otherCtx = await browser.newContext();
  const otherPage = await otherCtx.newPage();
  installVideoAbort(otherPage);

  const adminCtx = await browser.newContext();
  const adminPage = await adminCtx.newPage();
  installVideoAbort(adminPage);

  const saCtx = await browser.newContext();
  const saPage = await saCtx.newPage();
  installVideoAbort(saPage);
  const saWatcher = watchExpectedHttpStatus(saPage);
  const staleTab = await saCtx.newPage();
  installVideoAbort(staleTab);
  const staleWatcher = watchExpectedHttpStatus(staleTab);

  try {
    await studentPage.setViewportSize({ width: 1280, height: 900 });
    await studentPage.goto('/iletisim');
    await expect(studentPage.getByTestId('contact-support-ticket-link')).toHaveAttribute('href', '/destek/yeni');
    await expect(studentPage.getByTestId('contact-feedback-link')).toHaveAttribute('href', '/geri-bildirim/yeni');

    await studentPage.goto('/geri-bildirim/yeni');
    expect(new URL(studentPage.url()).pathname).toBe('/giris');
    await login(studentPage, data.users.student);
    expect(new URL(studentPage.url()).pathname).toBe('/geri-bildirim/yeni');
    await expect(studentPage.getByTestId('feedback-warning')).toHaveText('Parola, ödeme bilgisi veya başka kişilere ait özel bilgileri yazmayın.');
    await expect(studentPage.getByTestId('feedback-support-link')).toHaveAttribute('href', '/destek/yeni');
    await assertClean(studentPage);
    await shotBoth(studentPage, info, 'student', 'feedback-new');

    await studentPage.getByLabel('Tür', { exact: true }).selectOption('suggestion');
    await studentPage.getByLabel('Konu', { exact: true }).fill(subject);
    await studentPage.getByLabel('Mesaj', { exact: true }).fill(BODY);
    studentWatcher.arm('/geri-bildirim/yeni', 'POST', 303);
    await studentPage.getByRole('button', { name: 'Geri bildirimi gönder' }).click();
    await expect(studentPage).toHaveURL(/\/geri-bildirim\/[0-9a-f-]{36}$/);
    studentWatcher.assertIdle();
    const feedbackPath = new URL(studentPage.url()).pathname;
    expect(feedbackPath).toMatch(FEEDBACK_PATH);
    const adminPath = `${QUEUE}/${feedbackPath.split('/').pop()}`;
    await expect(studentPage.getByTestId('feedback-subject')).toHaveText(subject);
    await expect(studentPage.getByTestId('feedback-kind')).toHaveText('Geri bildirim · Öneri');
    await expect(studentPage.getByTestId('feedback-status')).toHaveText('Alındı');
    await shotBoth(studentPage, info, 'student', 'feedback-received');

    await studentPage.goto('/geri-bildirim');
    await expect(studentPage.locator(`[data-testid="feedback-row"]:has(a[href="${feedbackPath}"])`)).toHaveAttribute('data-status', 'received');
    await shotBoth(studentPage, info, 'student', 'feedback-list');
    await studentPage.goto('/destek');
    await expect(studentPage.locator(`a[href="${feedbackPath}"]`)).toHaveCount(0);

    await login(otherPage, data.users.otherStudent);
    const otherResponse = await otherPage.goto(feedbackPath);
    expect(otherResponse?.status()).toBe(404);
    await otherPage.goto('/geri-bildirim');
    await expect(otherPage.locator(`a[href="${feedbackPath}"]`)).toHaveCount(0);

    await login(adminPage, data.users.admin);
    expect((await adminPage.goto(QUEUE))?.status()).toBe(403);
    expect((await adminPage.goto(adminPath))?.status()).toBe(403);

    await login(saPage, data.users.superadmin);
    await saPage.setViewportSize({ width: 1280, height: 900 });
    await saPage.goto('/yonetim/bolum/destek');
    await expect(saPage.locator(`#panel-sidebar a[href^="${QUEUE}"]`)).toHaveCount(0);
    await saPage.getByTestId('admin-support-feedback-link').click();
    await expect(saPage).toHaveURL(new RegExp(`${QUEUE}$`));
    await expect(saPage.getByTestId('admin-feedback-filter-new')).toHaveAttribute('aria-current', 'page');
    await expect(adminRow(saPage, adminPath)).toHaveAttribute('data-status', 'new');
    await shotBoth(saPage, info, 'superadmin', 'feedback-queue-new');

    await saPage.goto(adminPath);
    await expect(saPage.getByTestId('admin-feedback-status')).toContainText('Yeni');
    await expect(saPage.getByTestId('admin-feedback-owner-email')).toHaveText(data.users.student);
    await staleTab.setViewportSize({ width: 390, height: 844 });
    await staleTab.goto(adminPath);
    await expect(staleTab.getByTestId('admin-feedback-review-form')).toBeVisible();
    await shotBoth(saPage, info, 'superadmin', 'feedback-detail-new');

    saWatcher.arm(`${adminPath}/durum`, 'POST', 303);
    await saPage.getByRole('button', { name: 'İncelendi olarak işaretle' }).click();
    await expect(saPage.getByTestId('admin-feedback-status')).toContainText('İncelendi');
    saWatcher.assertIdle();

    saWatcher.arm(`${adminPath}/durum`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Spam olarak işaretle' }).click();
    await expect(saPage.getByTestId('admin-feedback-status')).toContainText('Spam');
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('admin-feedback-restore-form')).toBeVisible();
    await assertClean(saPage);
    await shotBoth(saPage, info, 'superadmin', 'feedback-detail-spam');

    staleWatcher.arm(`${adminPath}/durum`, 'POST', 409);
    await staleTab.getByRole('button', { name: 'İncelendi olarak işaretle' }).click();
    await expect(staleTab.getByTestId('admin-feedback-error')).toBeVisible();
    staleWatcher.assertIdle();
    await expect(staleTab.getByTestId('admin-feedback-status')).toContainText('Spam');
    await assertLayout(staleTab);
    await shot(staleTab, info, 'superadmin', 'feedback-stale-conflict', '390');

    await saPage.goto(QUEUE);
    await expect(adminRow(saPage, adminPath)).toHaveCount(0);
    await saPage.goto(`${QUEUE}?status=all`);
    await expect(adminRow(saPage, adminPath)).toHaveCount(0);
    await saPage.goto(`${QUEUE}?status=spam`);
    await expect(adminRow(saPage, adminPath)).toHaveAttribute('data-status', 'spam');
    await shotBoth(saPage, info, 'superadmin', 'feedback-queue-spam');

    await studentPage.goto(feedbackPath);
    await expect(studentPage.getByTestId('feedback-status')).toHaveText('İncelendi');
    await expect(studentPage.getByTestId('feedback-page')).not.toContainText(/spam/i);
    await studentPage.goto('/geri-bildirim');
    await expect(studentPage.locator(`[data-testid="feedback-row"]:has(a[href="${feedbackPath}"])`)).toHaveAttribute('data-status', 'reviewed');
    await expect(studentPage.getByTestId('feedback-page')).not.toContainText(/spam/i);

    await saPage.goto(adminPath);
    saWatcher.arm(`${adminPath}/durum`, 'POST', 303);
    await saPage.getByRole('button', { name: /Spamdan geri al/ }).click();
    await expect(saPage.getByTestId('admin-feedback-status')).toContainText('İncelendi');
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('admin-feedback-spam-form')).toBeVisible();
    await shotBoth(saPage, info, 'superadmin', 'feedback-detail-restored');

    await saPage.goto(`${QUEUE}?status=reviewed`);
    await expect(adminRow(saPage, adminPath)).toHaveAttribute('data-status', 'reviewed');
    await saPage.goto(`${QUEUE}?status=spam`);
    await expect(adminRow(saPage, adminPath)).toHaveCount(0);

    // Support ticket chain stays separate: create + reply works and never enters the feedback queue.
    await studentPage.goto('/destek/yeni');
    await studentPage.getByLabel('Konu', { exact: true }).fill(ticketSubject);
    await studentPage.getByLabel('Mesaj', { exact: true }).fill(TICKET_BODY);
    studentWatcher.arm('/destek/yeni', 'POST', 303);
    await studentPage.getByRole('button', { name: 'Talebi gönder' }).click();
    await expect(studentPage).toHaveURL(/\/destek\/[0-9a-f-]{36}$/);
    studentWatcher.assertIdle();
    const ticketPath = new URL(studentPage.url()).pathname;
    const adminTicketPath = `/yonetim/bolum/destek/${ticketPath.split('/').pop()}`;
    await expect(studentPage.getByTestId('support-status')).toHaveText('Yanıt bekliyor');

    await saPage.goto('/yonetim/bolum/destek?status=awaiting');
    await expect(saPage.locator(`[data-testid="admin-support-row"]:has(a[href="${adminTicketPath}"])`)).toHaveAttribute('data-status', 'awaiting');
    for (const filter of ['', '?status=all', '?status=reviewed', '?status=spam']) {
      await saPage.goto(`${QUEUE}${filter}`);
      await expect(saPage.locator(`a[href="${adminTicketPath}"]`)).toHaveCount(0);
      await expect(saPage.getByText(ticketSubject)).toHaveCount(0);
    }

    await saPage.goto(adminTicketPath);
    await saPage.getByLabel('Yanıt metni', { exact: true }).fill(TICKET_REPLY);
    saWatcher.arm(`${adminTicketPath}/yanitla`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Yanıtı kaydet' }).click();
    await expect(saPage.getByTestId('admin-support-status')).toContainText('Yanıtlandı');
    saWatcher.assertIdle();

    await studentPage.goto(ticketPath);
    await expect(studentPage.getByTestId('support-status')).toHaveText('Yanıtlandı');
    await expect(studentPage.getByTestId('support-reply')).toContainText(TICKET_REPLY);
    await studentPage.goto('/geri-bildirim');
    await expect(studentPage.locator(`a[href="${ticketPath}"]`)).toHaveCount(0);
    await assertClean(studentPage);
  } finally {
    await saCtx.close();
    await adminCtx.close();
    await otherCtx.close();
    await studentCtx.close();
  }
});
