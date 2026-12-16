import { expect, test, type Page } from '@playwright/test';
import { assertClean, assertLayout, login, manifest, watch } from './support';

async function gotoOk(page: Page, path: string): Promise<void> {
  const response = await page.goto(path);
  expect(response?.status(), path).toBe(200);
}

test('M25 notifications: assignment, evaluation, inbox target, and SA overview', async ({ browser }) => {
  test.setTimeout(300_000);
  const data = manifest();
  const title = `Bildirim zinciri ${Date.now()}`;

  const teacherContext = await browser.newContext();
  const teacher = await teacherContext.newPage();
  await watch(teacher);
  await login(teacher, data.users.evaluateTeacher);
  await gotoOk(teacher, data.paths.homeworkNew);
  await teacher.getByLabel('Ödev başlığı').fill(title);
  await teacher.getByLabel('Ödev açıklaması').fill('Bildirim kabul zinciri için genel ödev açıklaması.');
  const classroom = teacher.locator('#hw-classroom');
  const classroomValue = await classroom.locator('option', { hasText: 'Odev Degerlendirme Sinifi' }).getAttribute('value');
  expect(classroomValue).toBeTruthy();
  await classroom.selectOption(classroomValue!);
  await teacher.getByLabel('Son teslim tarihi').fill('2099-12-01');
  await teacher.getByLabel('Son teslim saati').fill('12:00');
  await teacher.getByRole('button', { name: 'Taslak kaydet' }).click();
  await expect(teacher).toHaveURL(/\/ogretmen\/odevler\/[0-9a-f-]{36}$/i);
  await expect(teacher.getByRole('heading', { level: 1, name: title })).toBeVisible();
  await teacher.getByRole('link', { name: 'Sınıfa ata' }).click();
  await teacher.getByLabel(/Bu ödevi sınıfa atamayı onaylıyorum/).check();
  await teacher.getByRole('button', { name: 'Atamayı onayla' }).click();
  await expect(teacher.locator('.hw-badge--assigned', { hasText: 'Atandı' })).toBeVisible();
  await teacherContext.close();

  const studentContext = await browser.newContext();
  const student = await studentContext.newPage();
  await watch(student);
  await login(student, data.users.evaluateStudentDraft);
  await gotoOk(student, '/bildirimler?durum=okunmamis');
  const assigned = student.locator('[data-testid="notification-row"][data-type="homework_assigned"]').first();
  await expect(assigned).toContainText('Yeni ödev');
  await assigned.getByRole('link', { name: 'Yeni ödev' }).click();
  await expect(student.getByRole('heading', { level: 1, name: title })).toBeVisible();
  await student.locator('#shw-body').fill('Bildirim zinciri için öğrenci teslim metni.');
  await student.getByRole('button', { name: 'Taslak kaydet' }).click();
  await student.locator('input[name="confirm_submit"]').check();
  await student.getByRole('button', { name: 'Ödevi gönder' }).click();
  await expect(student.locator('#main-content header .shw-pill--submitted', { hasText: 'Gönderildi' })).toBeVisible();
  await studentContext.close();

  const evaluationContext = await browser.newContext();
  const evaluation = await evaluationContext.newPage();
  await watch(evaluation);
  await login(evaluation, data.users.evaluateTeacher);
  await gotoOk(evaluation, data.paths.homeworkList);
  await evaluation.getByRole('link', { name: `İncele: ${title}` }).click();
  await evaluation.getByRole('link', { name: /^İncele:/ }).first().click();
  await evaluation.getByRole('radio', { name: 'İncelendi' }).check();
  await evaluation.getByRole('button', { name: 'Kaydet', exact: true }).click();
  await evaluationContext.close();

  const studentAfterContext = await browser.newContext();
  const studentAfter = await studentAfterContext.newPage();
  await watch(studentAfter);
  await login(studentAfter, data.users.evaluateStudentDraft);
  await gotoOk(studentAfter, '/bildirimler?durum=okunmamis');
  const evaluated = studentAfter.locator('[data-testid="notification-row"][data-type="homework_evaluated"]').first();
  await expect(evaluated).toContainText('Ödevin incelendi');
  await evaluated.getByRole('link', { name: 'Ödevin incelendi' }).click();
  await expect(studentAfter.getByText('İncelendi').first()).toBeVisible();
  await assertLayout(studentAfter);
  await assertClean(studentAfter);
  await studentAfterContext.close();

  const saContext = await browser.newContext();
  const sa = await saContext.newPage();
  await login(sa, data.users.superadmin);
  await gotoOk(sa, '/yonetim/bolum/bildirimler');
  await expect(sa.locator('[data-testid="admin-notifications-overview"]')).toBeVisible();
  await expect(sa.locator('[data-testid="admin-notification-total"]')).toHaveText(/[1-9]\d*/);
  await expect(sa.locator('[data-testid="admin-notification-unread"]')).toHaveText(/[1-9]\d*/);
  await expect(sa.locator('[data-testid="admin-notification-row"]').first()).toBeVisible();
  await expect(sa.getByText(data.users.evaluateStudentDraft)).toHaveCount(0);
  await saContext.close();

  for (const user of [data.users.admin, data.users.teacher]) {
    const deniedContext = await browser.newContext();
    const denied = await deniedContext.newPage();
    await login(denied, user);
    const response = await denied.goto('/yonetim/bolum/bildirimler');
    expect(response?.status()).toBe(403);
    await deniedContext.close();
  }
});
