import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot } from './support';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '1280', width: 1280, height: 900 },
] as const;

const TICKET_PATH = /^\/destek\/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const BODY = 'Sentetik destek talebi metni: deneme sinavi sonucu sayfasi bos geliyor.';
const REPLY = 'Sentetik destek yaniti: sonuc sayfasi duzeltildi, tekrar deneyebilirsin.';
const STALE_REPLY = 'Ikinci sekmeden gelen eski yanit metni kaydedilmemeli.';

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

test('M26-support destek talebi: anon login -> create -> isolation -> SA reply once -> owner reads', async ({ browser }, info: TestInfo) => {
  test.setTimeout(300_000);
  const data = manifest();
  const subject = `Tarayici destek talebi ${Date.now()}`;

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

    const anonCreate = await studentPage.goto('/destek/yeni');
    expect(anonCreate?.status()).toBeLessThan(400);
    expect(new URL(studentPage.url()).pathname).toBe('/giris');
    await shot(studentPage, info, 'anonymous', 'support-login-required', '1280');

    await login(studentPage, data.users.student);
    expect(new URL(studentPage.url()).pathname).toBe('/destek/yeni');
    await expect(studentPage.getByTestId('support-warning')).toHaveText('Parola, ödeme bilgisi veya başka kişilere ait özel bilgileri yazmayın.');
    await assertClean(studentPage);
    await shotBoth(studentPage, info, 'student', 'support-new');

    await studentPage.getByLabel('Konu', { exact: true }).fill(subject);
    await studentPage.getByLabel('Mesaj', { exact: true }).fill(BODY);
    studentWatcher.arm('/destek/yeni', 'POST', 303);
    await studentPage.getByRole('button', { name: 'Talebi gönder' }).click();
    await expect(studentPage).toHaveURL(/\/destek\/[0-9a-f-]{36}$/);
    studentWatcher.assertIdle();
    const ticketPath = new URL(studentPage.url()).pathname;
    expect(ticketPath).toMatch(TICKET_PATH);
    const adminTicketPath = `/yonetim/bolum/destek/${ticketPath.split('/').pop()}`;
    await expect(studentPage.getByTestId('support-subject')).toHaveText(subject);
    await expect(studentPage.getByTestId('support-status')).toHaveText('Yanıt bekliyor');
    await expect(studentPage.getByTestId('support-reply-empty')).toBeVisible();
    await shotBoth(studentPage, info, 'student', 'support-awaiting');

    await studentPage.goto('/destek');
    await expect(studentPage.locator(`[data-testid="support-row"]:has(a[href="${ticketPath}"])`)).toHaveAttribute('data-status', 'awaiting');
    await shotBoth(studentPage, info, 'student', 'support-list');

    await login(otherPage, data.users.otherStudent);
    const otherResponse = await otherPage.goto(ticketPath);
    expect(otherResponse?.status()).toBe(404);
    await otherPage.goto('/destek');
    await expect(otherPage.locator(`a[href="${ticketPath}"]`)).toHaveCount(0);

    await login(adminPage, data.users.admin);
    const adminList = await adminPage.goto('/yonetim/bolum/destek');
    expect(adminList?.status()).toBe(403);
    const adminDetail = await adminPage.goto(adminTicketPath);
    expect(adminDetail?.status()).toBe(403);

    await login(saPage, data.users.superadmin);
    await saPage.setViewportSize({ width: 1280, height: 900 });
    await saPage.goto('/yonetim');
    await expect(saPage.locator('#panel-sidebar a[href="/yonetim/bolum/destek"]')).toHaveCount(1);
    await saPage.goto('/yonetim/bolum/destek?status=awaiting');
    await expect(saPage.locator(`[data-testid="admin-support-row"]:has(a[href="${adminTicketPath}"])`)).toHaveAttribute('data-status', 'awaiting');
    await shotBoth(saPage, info, 'superadmin', 'support-queue');

    await saPage.goto(adminTicketPath);
    await expect(saPage.getByTestId('admin-support-status')).toContainText('Yanıt bekliyor');
    await expect(saPage.getByTestId('admin-support-owner-email')).toHaveText(data.users.student);
    await staleTab.setViewportSize({ width: 390, height: 844 });
    await staleTab.goto(adminTicketPath);
    await expect(staleTab.getByTestId('admin-support-reply-form')).toBeVisible();
    await shotBoth(saPage, info, 'superadmin', 'support-detail-awaiting');

    await saPage.getByLabel('Yanıt metni', { exact: true }).fill(REPLY);
    saWatcher.arm(`${adminTicketPath}/yanitla`, 'POST', 303);
    await saPage.getByRole('button', { name: 'Yanıtı kaydet' }).click();
    await expect(saPage.getByTestId('admin-support-status')).toContainText('Yanıtlandı');
    saWatcher.assertIdle();
    await expect(saPage.getByTestId('admin-support-reply')).toContainText(REPLY);
    await expect(saPage.getByTestId('admin-support-reply-form')).toHaveCount(0);
    await assertClean(saPage);
    await shotBoth(saPage, info, 'superadmin', 'support-detail-answered');

    await staleTab.getByLabel('Yanıt metni', { exact: true }).fill(STALE_REPLY);
    staleWatcher.arm(`${adminTicketPath}/yanitla`, 'POST', 409);
    await staleTab.getByRole('button', { name: 'Yanıtı kaydet' }).click();
    await expect(staleTab.getByTestId('admin-support-error')).toBeVisible();
    staleWatcher.assertIdle();
    await expect(staleTab.getByTestId('admin-support-reply')).toContainText(REPLY);
    await expect(staleTab.getByText(STALE_REPLY)).toHaveCount(0);
    await assertLayout(staleTab);
    await shot(staleTab, info, 'superadmin', 'support-stale-reply', '390');

    await studentPage.goto('/bildirimler?durum=okunmamis');
    const supportNotification = studentPage.locator('[data-testid="notification-row"][data-type="support_replied"]').first();
    await expect(supportNotification).toContainText('Destek talebin yanıtlandı');
    await expect(supportNotification.getByRole('link', { name: 'Destek talebin yanıtlandı' })).toHaveAttribute('href', ticketPath);
    await supportNotification.getByRole('link', { name: 'Destek talebin yanıtlandı' }).click();
    await expect(studentPage).toHaveURL(new RegExp(`${ticketPath}$`));
    await expect(studentPage.getByTestId('support-status')).toHaveText('Yanıtlandı');
    await expect(studentPage.getByTestId('support-reply')).toContainText(REPLY);
    await expect(studentPage.getByText(STALE_REPLY)).toHaveCount(0);
    await assertClean(studentPage);
    await shotBoth(studentPage, info, 'student', 'support-answered');
  } finally {
    await saCtx.close();
    await adminCtx.close();
    await otherCtx.close();
    await studentCtx.close();
  }
});
