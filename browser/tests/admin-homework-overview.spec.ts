import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, login, manifest, shot, watch } from './support';

const VIEWPORTS = [
  { name: '1280', width: 1280, height: 900 },
  { name: '390', width: 390, height: 844 },
] as const;

async function gotoOk(page: Page, path: string): Promise<void> {
  const response = await page.goto(path);
  expect(response?.status(), path).toBe(200);
}

async function openAdminSidebar(page: Page): Promise<void> {
  const sidebar = page.locator('#panel-sidebar');
  if (await sidebar.isVisible()) {
    return;
  }
  await page.getByRole('button', { name: 'Menü' }).click();
  await expect(sidebar).toBeVisible();
}

async function openHomeworkOverviewViaNav(page: Page): Promise<void> {
  await gotoOk(page, '/yonetim');
  await openAdminSidebar(page);
  const learning = page.locator('#panel-sidebar #nav-group-learning');
  if ((await learning.getAttribute('open')) === null) {
    await learning.locator('summary').click();
  }
  await page.locator('#panel-sidebar a[href="/yonetim/bolum/odevler"]').click();
  await expect(page).toHaveURL(/\/yonetim\/bolum\/odevler$/);
}

async function assertNoPrivateLeak(page: Page): Promise<void> {
  await expect(page.getByText('SECRET_BODY')).toHaveCount(0);
  await expect(page.getByText('SECRET_FEEDBACK')).toHaveCount(0);
  await expect(page.getByText('browser-student@example.test')).toHaveCount(0);
  await expect(page.getByText('Agacta kus gordum')).toHaveCount(0);
  await expect(page.getByText('Duzenli ve dogru bir calisma')).toHaveCount(0);
  await expect(page.locator('a[href*="/ogretmen/odevler/teslim/"]')).toHaveCount(0);
  await expect(page.locator('a[href*="/ogrenci/odevler/"]')).toHaveCount(0);
}

async function capture(page: Page, info: TestInfo, route: string, viewport: string): Promise<void> {
  await assertLayout(page);
  await assertClean(page);
  await assertNoPrivateLeak(page);
  await shot(page, info, 'admin-homework-overview', route, viewport);
}

test.describe('Admin homework overview', () => {
  test('superadmin opens Eğitim → Ödev ve projeler and reads seeded assignment totals', async ({ page }, info) => {
    const data = manifest();
    await watch(page);
    await login(page, data.users.superadmin);

    for (const viewport of VIEWPORTS) {
      await page.setViewportSize(viewport);
      await openHomeworkOverviewViaNav(page);
      await expect(page.getByRole('heading', { level: 1, name: 'Ödev ve projeler' })).toBeVisible();
      await expect(page.locator('[data-testid="admin-homework-overview"]')).toBeVisible();
      await expect(page.getByText('Henüz atanmış ödev yok.')).toHaveCount(0);
      await expect(page.locator('[data-testid="admin-homework-row"]').first()).toBeVisible();
      await expect(page.getByText(data.paths.studentHomeworkSubmittedTitle)).toBeVisible();
      await expect(page.getByText(data.paths.homeworkAssignedTitle)).toBeVisible();
      await expect(page.getByText(data.paths.evaluateTitle)).toBeVisible();

      const submittedRow = page.locator('[data-testid="admin-homework-row"]', {
        hasText: data.paths.studentHomeworkSubmittedTitle,
      });
      await expect(submittedRow.locator('[data-testid="admin-homework-submissions"]')).toHaveText('1');

      const assignedRow = page.locator('[data-testid="admin-homework-row"]', {
        hasText: data.paths.homeworkAssignedTitle,
      });
      await expect(assignedRow.locator('[data-testid="admin-homework-submissions"]')).toHaveText('0');

      const evaluateRow = page.locator('[data-testid="admin-homework-row"]', {
        hasText: data.paths.evaluateTitle,
      });
      // Three submitted recipients; the draft-only recipient is excluded.
      await expect(evaluateRow.locator('[data-testid="admin-homework-submissions"]')).toHaveText('3');
      await expect(evaluateRow.getByText('Odev Degerlendirme Sinifi')).toBeVisible();

      const wrap = page.locator('.admin-homework-overview .admin-table-wrap');
      await expect(wrap).toBeVisible();
      await expect(wrap).toHaveAttribute('tabindex', '0');
      const overflow = await page.evaluate(() => {
        const root = document.querySelector('.admin-homework-overview');
        if (!(root instanceof HTMLElement)) {
          return { ok: false as const };
        }

        return {
          ok: true as const,
          pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        };
      });
      expect(overflow.ok).toBe(true);
      if (overflow.ok) {
        expect(overflow.pageOverflow).toBeLessThanOrEqual(1);
      }
      await capture(page, info, 'liste', viewport.name);
    }
  });

  test('teacher assigns, student submits, evaluation does not inflate admin totals', async ({ page }, info) => {
    const data = manifest();
    const uniqueTitle = `Yonetim ozeti ${Date.now()}`;
    // Use the evaluate-slice teacher/student so browser-teacher list counters stay stable.
    await watch(page);

    await login(page, data.users.evaluateTeacher);
    await gotoOk(page, data.paths.homeworkNew);
    await page.getByLabel('Ödev başlığı').fill(uniqueTitle);
    await page.getByLabel('Ödev açıklaması').fill('Yonetim paneli kabul zinciri icin sentetik odev.');
    const classroom = page.locator('#hw-classroom');
    const classroomValue = await classroom.locator('option', { hasText: 'Odev Degerlendirme Sinifi' }).getAttribute('value');
    expect(classroomValue).toBeTruthy();
    await classroom.selectOption(classroomValue!);
    await page.getByLabel('Son teslim tarihi').fill('2099-09-01');
    await page.getByLabel('Son teslim saati').fill('12:00');
    await page.getByRole('button', { name: 'Taslak kaydet' }).click();
    await expect(page).toHaveURL(/\/ogretmen\/odevler\/[0-9a-f-]{36}$/i);
    await expect(page.getByRole('heading', { level: 1, name: uniqueTitle })).toBeVisible();
    await page.getByRole('link', { name: 'Sınıfa ata' }).click();
    await page.getByLabel(/Bu ödevi sınıfa atamayı onaylıyorum/).check();
    await page.getByRole('button', { name: 'Atamayı onayla' }).click();
    await expect(page.locator('.hw-badge--assigned', { hasText: 'Atandı' })).toBeVisible();

    await login(page, data.users.evaluateStudentDraft);
    await gotoOk(page, data.paths.studentHomeworkList);
    await page.getByRole('link', { name: uniqueTitle }).click();
    await page.locator('#shw-body').fill('Sentetik teslim SECRET_BODY_PLAY');
    await page.getByRole('button', { name: 'Taslak kaydet' }).click();
    await page.locator('input[name="confirm_submit"]').check();
    await page.getByRole('button', { name: 'Ödevi gönder' }).click();
    await expect(page.locator('.shw-pill--submitted', { hasText: 'Gönderildi' })).toBeVisible();

    await login(page, data.users.superadmin);
    await gotoOk(page, '/yonetim/bolum/odevler');
    const row = page.locator('[data-testid="admin-homework-row"]', { hasText: uniqueTitle });
    await expect(row).toBeVisible();
    await expect(row.locator('[data-testid="admin-homework-submissions"]')).toHaveText('1');
    await expect(page.getByText('SECRET_BODY_PLAY')).toHaveCount(0);
    await capture(page, info, 'zincir', '1280');

    await login(page, data.users.evaluateTeacher);
    await gotoOk(page, data.paths.homeworkList);
    await page.getByRole('link', { name: uniqueTitle }).click();
    await page.getByRole('link', { name: /^İncele:/ }).first().click();
    await page.getByRole('radio', { name: 'İncelendi' }).check();
    await page.getByLabel('Geri bildirim').fill('Sentetik feedback SECRET_FEEDBACK_PLAY');
    await page.getByRole('button', { name: 'Kaydet', exact: true }).click();
    await expect(page.getByText('İncelendi').first()).toBeVisible();

    await login(page, data.users.superadmin);
    await gotoOk(page, '/yonetim/bolum/odevler');
    const after = page.locator('[data-testid="admin-homework-row"]', { hasText: uniqueTitle });
    await expect(after.locator('[data-testid="admin-homework-submissions"]')).toHaveText('1');
    await expect(page.getByText('SECRET_FEEDBACK_PLAY')).toHaveCount(0);
  });

  test('admin and teacher are denied while teacher and student keep their own routes', async ({ browser }) => {
    const data = manifest();

    const adminCtx = await browser.newContext();
    const adminPage = await adminCtx.newPage();
    await watch(adminPage);
    await login(adminPage, data.users.admin);
    const adminResponse = await adminPage.goto('/yonetim/bolum/odevler');
    expect(adminResponse?.status()).toBe(403);
    await adminCtx.close();

    const teacherCtx = await browser.newContext();
    const teacherPage = await teacherCtx.newPage();
    await watch(teacherPage);
    await login(teacherPage, data.users.teacher);
    const teacherAdmin = await teacherPage.goto('/yonetim/bolum/odevler');
    expect(teacherAdmin?.status()).toBe(403);
    await gotoOk(teacherPage, data.paths.homeworkList);
    await expect(teacherPage.getByRole('heading', { name: 'Ödevlerim' })).toBeVisible();
    await teacherCtx.close();

    const studentCtx = await browser.newContext();
    const studentPage = await studentCtx.newPage();
    await watch(studentPage);
    await login(studentPage, data.users.student);
    await gotoOk(studentPage, data.paths.studentHomeworkList);
    await expect(studentPage.getByRole('heading', { name: 'Ödevlerim' })).toBeVisible();
    await studentCtx.close();
  });

  test('anonymous request follows the login gate', async ({ page }) => {
    const response = await page.goto('/yonetim/bolum/odevler');
    expect(response?.status()).toBe(200);
    await expect(page).toHaveURL(/\/giris/);
  });
});
